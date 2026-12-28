<?php
require_once __DIR__ . '/../../php_scripts/contact_staging.php';

function fetchLeadRecordById(mysqli $link, int $leadId): ?array
{
    if ($leadId <= 0) {
        return null;
    }
    $stmt = mysqli_prepare($link, "SELECT l.*, COALESCE(NULLIF(TRIM(m.MAINDATABASE_COMPANY), ''), l.COMPANY_NAME) AS company_name FROM " . tn('TBL_LEADS') . " l LEFT JOIN " . tn('TBL_MAIN') . " m ON m.ID = l.cust_id WHERE l.lead_id = ? LIMIT 1");
    if (!$stmt) {
        return null;
    }
    mysqli_stmt_bind_param($stmt, 'i', $leadId);
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    $row = $res ? mysqli_fetch_assoc($res) : null;
    mysqli_stmt_close($stmt);
    return $row ?: null;
}

function addLeadAuditNote(mysqli $link, int $leadId, int $actorId, string $note): void
{
    $note = trim($note);
    if ($leadId <= 0 || $note === '') {
        return;
    }
    $stmt = mysqli_prepare(
        $link,
        "INSERT INTO " . tn('TBL_LEAD_NOTES') . " (lead_id, user_id, note, created_at) VALUES (?, ?, ?, NOW())"
    );
    if (!$stmt) {
        return;
    }
    mysqli_stmt_bind_param($stmt, 'iis', $leadId, $actorId, $note);
    mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);
}

function mapLegacyLeadStatusFromNew(string $leadStatusNew): string
{
    return match (strtoupper(trim($leadStatusNew))) {
        'DISBURSED' => 'Converted',
        'FOLLOWUP' => 'Follow_Up',
        'REJECT' => 'Lost',
        'LOGIN', 'BANK_UNDERWRITING', 'SANCTIONED' => 'In_Progress',
        default => 'New',
    };
}

function updateLeadSalesStage(mysqli $link, int $leadId, string $newStage, int $actorId, string $actorRole, string $note = ''): array
{
    $newStage = strtoupper(trim($newStage));
    if (!in_array($newStage, leadSalesStageOptions(), true)) {
        return ['ok' => false, 'code' => 400, 'message' => 'Invalid sales stage.'];
    }

    $lead = fetchLeadRecordById($link, $leadId);
    if (!$lead) {
        return ['ok' => false, 'code' => 404, 'message' => 'Lead not found.'];
    }

    if (isLeadLockedFinal($lead) && !canChangeFinalLeadStatus($actorRole, $lead)) {
        return ['ok' => false, 'code' => 403, 'message' => 'Lead is finalized and locked. Your role cannot edit this stage.'];
    }

    $prevStage = strtoupper(trim((string)($lead['lead_stage_new'] ?? 'NEW')));
    $stageDatesJson = $lead['stage_dates'] ?? null;
    $decodedDates = decodeLeadStageDates($stageDatesJson);
    if ($newStage !== $prevStage || empty($decodedDates[$newStage])) {
        $stageDatesJson = appendLeadStageDate($stageDatesJson, $newStage, $actorId);
    } elseif ($stageDatesJson === null) {
        $stageDatesJson = json_encode($decodedDates, JSON_UNESCAPED_UNICODE) ?: '{}';
    }

    $caseStatus = $lead['login_case_status'] ?? null;
    $leadStatusNew = syncLegacyLeadStatus($newStage, $caseStatus);
    $legacyStatus = mapLegacyLeadStatusFromNew($leadStatusNew);
    $isFinal = ($newStage === 'REJECT') || in_array(strtoupper((string)$caseStatus), ['DISBURSED', 'REJECT'], true);

    if ($isFinal) {
        $exec = execLeadStatement(
            $link,
            "UPDATE " . tn('TBL_LEADS') . "
             SET lead_stage_new = ?, lead_status_new = ?, lead_status = ?,
                 stage_dates = ?,
                 is_locked_final = 1, locked_at = COALESCE(locked_at, NOW()), locked_by = COALESCE(locked_by, ?),
                 updated_by = ?, updated_at = NOW()
             WHERE lead_id = ?",
            'ssssiii',
            [$newStage, $leadStatusNew, $legacyStatus, $stageDatesJson, $actorId, $actorId, $leadId]
        );
    } else {
        $exec = execLeadStatement(
            $link,
            "UPDATE " . tn('TBL_LEADS') . "
             SET lead_stage_new = ?, lead_status_new = ?, lead_status = ?,
                 stage_dates = ?,
                 is_locked_final = 0, locked_at = NULL, locked_by = NULL,
                 updated_by = ?, updated_at = NOW()
             WHERE lead_id = ?",
            'ssssii',
            [$newStage, $leadStatusNew, $legacyStatus, $stageDatesJson, $actorId, $leadId]
        );
    }

    if (!$exec['ok']) {
        return ['ok' => false, 'code' => 500, 'message' => 'Failed to update sales stage.'];
    }

    $auditText = "Sales stage updated to {$newStage}" . ($note !== '' ? " — {$note}" : '');
    addLeadAuditNote($link, $leadId, $actorId, $auditText);
    logActivity($link, $actorId, 'UPDATE', "Lead #{$leadId}: {$auditText}", (string)$leadId, tn('TBL_LEADS'));

    return [
        'ok' => true,
        'lead_id' => $leadId,
        'lead_stage_new' => $newStage,
        'lead_status_new' => $leadStatusNew,
        'is_locked_final' => $isFinal ? 1 : 0,
    ];
}

function pushLeadToLoginQueue(mysqli $link, int $leadId, int $actorId, string $actorRole, string $note = ''): array
{
    $lead = fetchLeadRecordById($link, $leadId);
    if (!$lead) {
        return ['ok' => false, 'code' => 404, 'message' => 'Lead not found.'];
    }

    if (isLeadLockedFinal($lead) && !canChangeFinalLeadStatus($actorRole, $lead)) {
        return ['ok' => false, 'code' => 403, 'message' => 'Lead is finalized and locked. Your role cannot edit this stage.'];
    }

    $currentCase = strtoupper(trim((string)($lead['login_case_status'] ?? '')));
    $currentSalesStage = strtoupper(trim((string)($lead['lead_stage_new'] ?? '')));
    if ($currentCase !== '' && !in_array($currentCase, ['LOGIN_QUEUE', 'REWORK'], true) && $currentSalesStage !== 'REWORK' && !canChangeFinalLeadStatus($actorRole, $lead)) {
        return ['ok' => false, 'code' => 400, 'message' => 'Lead can only be pushed to Login Queue from sales stage or Rework.'];
    }

    $salesStage = 'DOC_PICKUP';
    $caseStatus = 'LOGIN_QUEUE';
    $leadStatusNew = syncLegacyLeadStatus($salesStage, $caseStatus);
    $legacyStatus = mapLegacyLeadStatusFromNew($leadStatusNew);
    $stageDatesJson = $lead['stage_dates'] ?? null;
    $decodedDates = decodeLeadStageDates($stageDatesJson);
    if ($currentSalesStage !== 'DOC_PICKUP' && empty($decodedDates['DOC_PICKUP'])) {
        $stageDatesJson = appendLeadStageDate($stageDatesJson, 'DOC_PICKUP', $actorId);
    }
    if ($currentCase !== 'LOGIN_QUEUE' || empty($decodedDates['LOGIN_QUEUE'])) {
        $stageDatesJson = appendLeadStageDate($stageDatesJson, 'LOGIN_QUEUE', $actorId);
    }

    $exec = execLeadStatement(
        $link,
        "UPDATE " . tn('TBL_LEADS') . "
         SET lead_stage_new = ?, login_case_status = ?, lead_status_new = ?, lead_status = ?,
             stage_dates = ?,
             pushed_to_login_at = NOW(), pushed_to_login_by = ?,
             rework_flag = 0, rework_stage = NULL,
             is_locked_final = 0, locked_at = NULL, locked_by = NULL,
             updated_by = ?, updated_at = NOW()
         WHERE lead_id = ?",
        'sssssiii',
        [$salesStage, $caseStatus, $leadStatusNew, $legacyStatus, $stageDatesJson, $actorId, $actorId, $leadId]
    );
    if (!$exec['ok']) {
        $lastErr = (string)$exec['error'];
        error_log("pushLeadToLoginQueue failed for lead #{$leadId}: {$lastErr}");
        return ['ok' => false, 'code' => 500, 'message' => 'Failed to push lead to Login Queue' . ($lastErr !== '' ? ": {$lastErr}" : '.')];
    }

    $auditText = ($currentCase === 'REWORK' || $currentSalesStage === 'REWORK')
        ? "Re-pushed from Rework to Login Queue" . ($note !== '' ? " — {$note}" : '')
        : "Pushed to Login Queue" . ($note !== '' ? " — {$note}" : '');
    addLeadAuditNote($link, $leadId, $actorId, $auditText);
    logActivity($link, $actorId, 'UPDATE', "Lead #{$leadId}: {$auditText}", (string)$leadId, tn('TBL_LEADS'));

    return [
        'ok' => true,
        'lead_id' => $leadId,
        'lead_stage_new' => $salesStage,
        'login_case_status' => $caseStatus,
        'lead_status_new' => $leadStatusNew,
        'message' => 'Lead moved to Login Queue successfully.',
    ];
}

function sendLeadToRework(mysqli $link, int $leadId, int $actorId, string $actorRole, string $reworkReason): array
{
    $reworkReason = trim($reworkReason);
    if ($reworkReason === '') {
        return ['ok' => false, 'code' => 400, 'message' => 'Rework reason is required.'];
    }

    $lead = fetchLeadRecordById($link, $leadId);
    if (!$lead) {
        return ['ok' => false, 'code' => 404, 'message' => 'Lead not found.'];
    }

    if (isLeadLockedFinal($lead) && !canChangeFinalLeadStatus($actorRole, $lead)) {
        return ['ok' => false, 'code' => 403, 'message' => 'Lead is finalized and locked. Your role cannot edit this stage.'];
    }

    $currentCase = strtoupper(trim((string)($lead['login_case_status'] ?? '')));
    if ($currentCase === '' && !isRejectedLead($lead)) {
        return ['ok' => false, 'code' => 400, 'message' => 'Lead must be in Login Queue or post-login stage before sending to Rework.'];
    }

    $salesStage = 'REWORK';
    $leadStatusNew = syncLegacyLeadStatus($salesStage, null);
    $legacyStatus = mapLegacyLeadStatusFromNew($leadStatusNew);
    $reworkStage = in_array($currentCase, ['LOGIN', 'HOLD', 'PENDING', 'BANK_UNDERWRITING', 'SANCTIONED', 'REJECT'], true) ? 'BANK' : 'INTERNAL';
    $stageDatesJson = appendLeadStageDate($lead['stage_dates'] ?? null, 'REWORK', $actorId);

    $exec = execLeadStatement(
        $link,
        "UPDATE " . tn('TBL_LEADS') . "
         SET lead_stage_new = ?, login_case_status = NULL, lead_status_new = ?, lead_status = ?,
             stage_dates = ?,
             rework_flag = 1, rework_stage = ?, rework_reason = ?, rework_count = rework_count + 1,
             back_office_user_id = ?,
             is_locked_final = 0, locked_at = NULL, locked_by = NULL,
             updated_by = ?, updated_at = NOW()
         WHERE lead_id = ?",
        'ssssssiii',
        [$salesStage, $leadStatusNew, $legacyStatus, $stageDatesJson, $reworkStage, $reworkReason, $actorId, $actorId, $leadId]
    );
    if (!$exec['ok']) {
        return ['ok' => false, 'code' => 500, 'message' => 'Failed to send lead to Rework.'];
    }

    $auditText = "Sent to Pre-Login Rework ({$reworkStage}): {$reworkReason}";
    addLeadAuditNote($link, $leadId, $actorId, $auditText);
    logActivity($link, $actorId, 'UPDATE', "Lead #{$leadId}: {$auditText}", (string)$leadId, tn('TBL_LEADS'));

    return [
        'ok' => true,
        'lead_id' => $leadId,
        'lead_stage_new' => $salesStage,
        'login_case_status' => null,
        'lead_status_new' => $leadStatusNew,
        'rework_flag' => 1,
        'rework_reason' => $reworkReason,
    ];
}

function pushLeadToBankLogin(mysqli $link, int $leadId, int $actorId, string $actorRole, array $extra = []): array
{
    $lead = fetchLeadRecordById($link, $leadId);
    if (!$lead) {
        return ['ok' => false, 'code' => 404, 'message' => 'Lead not found.'];
    }

    if (isLeadLockedFinal($lead) && !canChangeFinalLeadStatus($actorRole, $lead)) {
        return ['ok' => false, 'code' => 403, 'message' => 'Lead is finalized and locked. Your role cannot edit this stage.'];
    }

    $currentCase = strtoupper(trim((string)($lead['login_case_status'] ?? '')));
    if ($currentCase !== 'LOGIN_QUEUE' && !canChangeFinalLeadStatus($actorRole, $lead)) {
        return ['ok' => false, 'code' => 400, 'message' => 'Lead must be in LOGIN_QUEUE before pushing to Bank Login.'];
    }

    $salesStage = 'DOC_PICKUP';
    $caseStatus = 'LOGIN';
    $leadStatusNew = syncLegacyLeadStatus($salesStage, $caseStatus);
    $legacyStatus = mapLegacyLeadStatusFromNew($leadStatusNew);
    $loginBankName = isset($extra['login_bank_name']) && trim((string)$extra['login_bank_name']) !== ''
        ? trim((string)$extra['login_bank_name'])
        : leadBankName($lead);
    $loanAppNo = isset($extra['loan_app_no']) && trim((string)$extra['loan_app_no']) !== ''
        ? trim((string)$extra['loan_app_no'])
        : ($lead['loan_app_no'] ?? null);
    $existingLoginMode = strtoupper(trim((string)($lead['login_mode'] ?? '')));
    $loginMode = isset($extra['login_mode']) && in_array(strtoupper(trim((string)$extra['login_mode'])), loginModeOptions(), true)
        ? strtoupper(trim((string)$extra['login_mode']))
        : (in_array($existingLoginMode, loginModeOptions(), true) ? $existingLoginMode : null);
    $bankRmName = trim((string)($extra['bank_rm_name'] ?? '')) ?: ($lead['bank_rm_name'] ?? null);
    if (($error = leadLoginDetailsError(['login_bank_name' => $loginBankName, 'loan_app_no' => $loanAppNo, 'login_mode' => $loginMode, 'bank_rm_name' => $bankRmName] + $lead)) !== null) {
        return ['ok' => false, 'code' => 422, 'message' => $error];
    }
    $stageDatesJson = appendLeadStageDate($lead['stage_dates'] ?? null, 'LOGIN', $actorId);
    $hasSubmittedCols = crmShowColumn($link, tn('TBL_LEADS'), 'login_submitted_by')
        && crmShowColumn($link, tn('TBL_LEADS'), 'login_submitted_at');
    $submittedSql = $hasSubmittedCols
        ? "login_submitted_by = ?, login_submitted_at = NOW(),"
        : '';
    $types = $hasSubmittedCols ? 'sssssiisssssii' : 'sssssisssssii';
    $params = $hasSubmittedCols
        ? [$salesStage, $caseStatus, $leadStatusNew, $legacyStatus, $stageDatesJson, $actorId, $actorId, $loginBankName, $loginBankName, $loanAppNo, $loginMode, $bankRmName, $actorId, $leadId]
        : [$salesStage, $caseStatus, $leadStatusNew, $legacyStatus, $stageDatesJson, $actorId, $loginBankName, $loginBankName, $loanAppNo, $loginMode, $bankRmName, $actorId, $leadId];

    $exec = execLeadStatement(
        $link,
        "UPDATE " . tn('TBL_LEADS') . "
         SET lead_stage_new = ?, login_case_status = ?, lead_status_new = ?, lead_status = ?,
             stage_dates = ?,
             login_status = 'SUCCESS', back_office_user_id = ?,
             {$submittedSql}
             bank_name = ?, login_bank_name = ?, loan_app_no = ?, login_mode = ?, bank_rm_name = ?,
             rework_flag = 0, rework_stage = NULL,
             is_locked_final = 0, locked_at = NULL, locked_by = NULL,
             updated_by = ?, updated_at = NOW()
         WHERE lead_id = ?",
        $types,
        $params
    );
    if (!$exec['ok']) {
        return ['ok' => false, 'code' => 500, 'message' => 'Failed to push lead to Bank Login.'];
    }

    $auditText = "Logged into Bank (LOGIN)" . (!empty($loginBankName) ? " — Bank: {$loginBankName}" : '');
    addLeadAuditNote($link, $leadId, $actorId, $auditText);
    logActivity($link, $actorId, 'UPDATE', "Lead #{$leadId}: {$auditText}", (string)$leadId, tn('TBL_LEADS'));

    return [
        'ok' => true,
        'lead_id' => $leadId,
        'login_case_status' => $caseStatus,
        'lead_status_new' => $leadStatusNew,
        'login_status' => 'SUCCESS',
        'back_office_user_id' => $actorId,
    ];
}

function updateLeadCaseStatus(mysqli $link, int $leadId, string $newCaseStatus, int $actorId, string $actorRole, array $extra = []): array
{
    $newCaseStatus = strtoupper(trim($newCaseStatus));
    if (!in_array($newCaseStatus, loginCaseStatusOptions(), true)) {
        return ['ok' => false, 'code' => 400, 'message' => 'Invalid login case status.'];
    }

    if ($newCaseStatus === 'REWORK') {
        return sendLeadToRework($link, $leadId, $actorId, $actorRole, (string)($extra['rework_reason'] ?? ''));
    }

    $lead = fetchLeadRecordById($link, $leadId);
    if (!$lead) {
        return ['ok' => false, 'code' => 404, 'message' => 'Lead not found.'];
    }

    if (isLeadLockedFinal($lead) && !canChangeFinalLeadStatus($actorRole, $lead)) {
        return ['ok' => false, 'code' => 403, 'message' => 'Lead is finalized and locked. Your role cannot edit this stage.'];
    }

    $salesStage = $lead['lead_stage_new'] ?: 'DOC_PICKUP';
    if ($salesStage === 'NEW' || $salesStage === 'FOLLOWUP') {
        $salesStage = 'DOC_PICKUP';
    }
    $leadStatusNew = syncLegacyLeadStatus($salesStage, $newCaseStatus);
    $legacyStatus = mapLegacyLeadStatusFromNew($leadStatusNew);
    $isFinal = in_array($newCaseStatus, ['DISBURSED', 'REJECT'], true);

    if ($newCaseStatus === 'LOGIN' && ($error = leadLoginDetailsError($lead)) !== null) {
        return ['ok' => false, 'code' => 422, 'message' => $error];
    }
    $existingLoginStatus = strtoupper(trim((string)($lead['login_status'] ?? '')));
    $loginStatus = in_array($existingLoginStatus, ['PENDING', 'SUCCESS', 'REWORK_PENDING', 'REJECTED'], true)
        ? $existingLoginStatus
        : null;
    if (in_array($newCaseStatus, ['LOGIN', 'HOLD', 'PENDING', 'BANK_UNDERWRITING', 'SANCTIONED', 'DISBURSED'], true) && empty($loginStatus)) {
        $loginStatus = 'SUCCESS';
    } elseif ($newCaseStatus === 'REJECT') {
        $loginStatus = 'REJECTED';
    }

    $reworkFlag = $newCaseStatus === 'REWORK' ? 1 : 0;
    $prevCase = strtoupper(trim((string)($lead['login_case_status'] ?? '')));
    $stageDatesJson = $lead['stage_dates'] ?? null;
    $decodedDates = decodeLeadStageDates($stageDatesJson);
    if ($newCaseStatus !== $prevCase || empty($decodedDates[$newCaseStatus])) {
        $stageDatesJson = appendLeadStageDate($stageDatesJson, $newCaseStatus, $actorId);
    } elseif ($stageDatesJson === null) {
        $stageDatesJson = json_encode($decodedDates, JSON_UNESCAPED_UNICODE) ?: '{}';
    }

    if ($isFinal) {
        $exec = execLeadStatement(
            $link,
            "UPDATE " . tn('TBL_LEADS') . "
             SET lead_stage_new = ?, login_case_status = ?, lead_status_new = ?, lead_status = ?,
                 stage_dates = ?,
                 login_status = ?, rework_flag = ?, rework_stage = NULL,
                 is_locked_final = 1, locked_at = NOW(), locked_by = ?,
                 updated_by = ?, updated_at = NOW()
             WHERE lead_id = ?",
            'ssssssiiii',
            [$salesStage, $newCaseStatus, $leadStatusNew, $legacyStatus, $stageDatesJson, $loginStatus, $reworkFlag, $actorId, $actorId, $leadId]
        );
    } else {
        $exec = execLeadStatement(
            $link,
            "UPDATE " . tn('TBL_LEADS') . "
             SET lead_stage_new = ?, login_case_status = ?, lead_status_new = ?, lead_status = ?,
                 stage_dates = ?,
                 login_status = ?, rework_flag = ?, rework_stage = NULL,
                 is_locked_final = 0, locked_at = NULL, locked_by = NULL,
                 updated_by = ?, updated_at = NOW()
             WHERE lead_id = ?",
            'ssssssiii',
            [$salesStage, $newCaseStatus, $leadStatusNew, $legacyStatus, $stageDatesJson, $loginStatus, $reworkFlag, $actorId, $leadId]
        );
    }

    if (!$exec['ok']) {
        return ['ok' => false, 'code' => 500, 'message' => 'Failed to update case status.'];
    }

    $note = trim((string)($extra['note'] ?? ''));
    $auditText = "Case status updated to {$newCaseStatus}" . ($note !== '' ? " — {$note}" : '');
    addLeadAuditNote($link, $leadId, $actorId, $auditText);
    logActivity($link, $actorId, 'UPDATE', "Lead #{$leadId}: {$auditText}", (string)$leadId, tn('TBL_LEADS'));

    return [
        'ok' => true,
        'lead_id' => $leadId,
        'login_case_status' => $newCaseStatus,
        'lead_status_new' => $leadStatusNew,
        'is_locked_final' => $isFinal ? 1 : 0,
        'message' => "Case status updated to {$newCaseStatus}.",
    ];
}

function cloneLeadToBank(mysqli $link, int $leadId, int $actorId, string $actorRole, array $overrides = []): array
{
    $lead = fetchLeadRecordById($link, $leadId);
    if (!$lead) {
        return ['ok' => false, 'code' => 404, 'message' => 'Lead not found.'];
    }

    $cloneTargetBank = trim((string)($overrides['login_bank_name'] ?? ''));
    $cloneTargetAppNo = trim((string)($overrides['loan_app_no'] ?? ''));
    if (function_exists('findDuplicateLeadForCustomer')) {
        $dupClone = findDuplicateLeadForCustomer(
            $link,
            (int)($lead['cust_id'] ?? 0),
            (string)($lead['MOBILE'] ?? ''),
            $cloneTargetBank,
            $cloneTargetBank,
            $cloneTargetAppNo
        );
        if (!empty($dupClone['conflict_lead'])) {
            return ['ok' => false, 'code' => 409, 'message' => (string)$dupClone['error']];
        }
    }

    $boTeamRes = mysqli_query($link, "SELECT ID FROM " . tn('TBL_TEAMS') . " WHERE NAME = 'back_office' LIMIT 1");
    $boTeam = $boTeamRes ? mysqli_fetch_assoc($boTeamRes) : null;
    $boTeamId = $boTeam ? (int)$boTeam['ID'] : (int)($lead['team_id'] ?? 0);
    $boUser = (int)($lead['assigned_to'] ?? $actorId);
    if ($boTeamId > 0) {
        $buRes = mysqli_query($link, "SELECT ID FROM " . tn('TBL_USERS') . " WHERE TEAM_ID = {$boTeamId} AND STATUS = 'Active' LIMIT 1");
        $bu = $buRes ? mysqli_fetch_assoc($buRes) : null;
        if ($bu) {
            $boUser = (int)$bu['ID'];
        }
    }

    $allowedColsResult = mysqli_query($link, "SHOW COLUMNS FROM " . tn('TBL_LEADS'));
    $allowedCols = [];
    if ($allowedColsResult) {
        while ($c = mysqli_fetch_assoc($allowedColsResult)) {
            $allowedCols[] = $c['Field'];
        }
    }

    $copyCols = [
        'cust_id', 'NAME', 'MOBILE', 'COMPANY_NAME', 'OTHER_INFO', 'other_info_2', 'CALL_STATUS', 'PIPELINE_STATUS', 'NOTE',
        'lead_status', 'lead_stage', 'priority', 'created_by', 'login_date', 'net_salary', 'salary_account',
        'bank_name', 'loan_amount', 'loan_tenure', 'ADDED_BY', 'promo_code', 'login_bank_name', 'login_mode',
        'loan_type', 'loan_app_no', 'login_location', 'bank_rm_name', 'bt_details', 'dsa_name', 'remarks',
        'lost_reason', 'converted_at',
    ];
    $copyCols = array_values(array_intersect($copyCols, $allowedCols));

    $overrideKeys = ['login_bank_name', 'loan_app_no', 'bank_rm_name', 'dsa_name', 'login_mode', 'remarks'];
    $overrideKeys = array_merge($overrideKeys, array_keys(leadCloneSupplementalFields()));
    $vals = [];
    foreach ($copyCols as $col) {
        if ($col === 'COMPANY_NAME') {
            $vals[] = trim((string)($overrides['company_name'] ?? '')) ?: $lead['company_name'];
        } elseif ($col === 'bank_name' || $col === 'login_bank_name') {
            $vals[] = leadBankName($overrides) ?: leadBankName($lead);
        } elseif ($col === 'lead_status') {
            $vals[] = 'In_Progress';
        } elseif ($col === 'converted_at' || $col === 'lost_reason') {
            $vals[] = null;
        } elseif ($col === 'created_by') {
            $vals[] = (string)$actorId;
        } elseif ($col === 'login_mode') {
            $rawVal = (array_key_exists($col, $overrides) && trim((string)$overrides[$col]) !== '')
                ? strtoupper(trim((string)$overrides[$col]))
                : strtoupper(trim((string)($lead[$col] ?? '')));
            $vals[] = ($rawVal !== '' && in_array($rawVal, loginModeOptions(), true)) ? $rawVal : null;
        } elseif ($col === 'login_date') {
            $rawDate = trim((string)($lead[$col] ?? ''));
            $vals[] = ($rawDate !== '' && $rawDate !== '0000-00-00') ? $rawDate : null;
        } elseif ($col === 'lead_stage') {
            $rawStage = trim((string)($lead[$col] ?? ''));
            $vals[] = in_array($rawStage, ['Hot', 'Warm', 'Cold'], true) ? $rawStage : 'Cold';
        } elseif ($col === 'priority') {
            $rawPrio = trim((string)($lead[$col] ?? ''));
            $vals[] = in_array($rawPrio, ['High', 'Medium', 'Low'], true) ? $rawPrio : 'Medium';
        } elseif (in_array($col, $overrideKeys, true) && array_key_exists($col, $overrides) && trim((string)$overrides[$col]) !== '') {
            $vals[] = trim((string)$overrides[$col]);
        } else {
            $vals[] = $lead[$col] ?? null;
        }
    }

    if (($error = leadLoginDetailsError(array_change_key_case(array_combine($copyCols, $vals), CASE_LOWER))) !== null) {
        return ['ok' => false, 'code' => 422, 'message' => $error];
    }
    $colList = '`' . implode('`,`', $copyCols) . '`';
    $placeholders = rtrim(str_repeat('?,', count($copyCols)), ',');

    $cloneStageDates = appendLeadStageDate(null, 'DOC_PICKUP', $actorId);
    $cloneStageDates = appendLeadStageDate($cloneStageDates, 'LOGIN', $actorId);

    $sql = "INSERT INTO " . tn('TBL_LEADS') . " (
                {$colList},
                lead_stage_new, login_case_status, lead_status_new, login_status,
                stage_dates,
                is_locked_final, locked_at, locked_by,
                rework_flag, rework_stage, rework_reason, rework_count,
                parent_lead_id, assigned_to, team_id, assigned_by, updated_by,
                pushed_to_login_at, pushed_to_login_by, created_at, updated_at
            ) VALUES (
                {$placeholders},
                'DOC_PICKUP', 'LOGIN', 'LOGIN', 'PENDING',
                ?,
                0, NULL, NULL,
                0, NULL, NULL, 0,
                ?, ?, ?, ?, ?,
                NOW(), ?, NOW(), NOW()
            )";

    $types = str_repeat('s', count($copyCols)) . 'siiiiii';
    $params = array_merge($vals, [$cloneStageDates, $leadId, $boUser, $boTeamId, $actorId, $actorId, $actorId]);

    $exec = execLeadStatement($link, $sql, $types, $params);
    if (!$exec['ok']) {
        $lastErr = (string)$exec['error'];
        error_log("cloneLeadToBank execute failed for lead #{$leadId}: {$lastErr}");
        return ['ok' => false, 'code' => 500, 'message' => 'Failed to clone lead for another bank' . ($lastErr !== '' ? ": {$lastErr}" : '.')];
    }
    $newId = (int)$exec['insert_id'];

    $bankLabel = trim((string)($overrides['login_bank_name'] ?? ''));
    $auditText = "Cloned lead #{$leadId} into new bank login #{$newId}" . ($bankLabel !== '' ? " ({$bankLabel})" : '');
    addLeadAuditNote($link, $newId, $actorId, $auditText);
    addLeadAuditNote($link, $leadId, $actorId, $auditText);
    logActivity($link, $actorId, 'INSERT', $auditText, (string)$newId, tn('TBL_LEADS'));

    return [
        'ok' => true,
        'new_lead_id' => $newId,
        'parent_lead_id' => $leadId,
        'lead_stage_new' => 'DOC_PICKUP',
        'login_case_status' => 'LOGIN',
        'lead_status_new' => 'LOGIN',
        'is_locked_final' => 0,
        'message' => "Lead cloned for another bank login (#{$newId})",
    ];
}

function createLeadFromPayload(mysqli $link, array $payload, int $actorId, string $actorRole): array
{
    $customerName = trim((string)($payload['customer_name'] ?? $payload['name'] ?? ''));
    $rawMobile = trim((string)($payload['mobile'] ?? ''));
    $companyName = trim((string)($payload['company_name'] ?? $payload['company'] ?? ''));
    $otherInfo = trim((string)($payload['other_info'] ?? ''));
    $otherInfo2 = trim((string)($payload['other_info_2'] ?? ''));

    if ($customerName === '' || $rawMobile === '') {
        return ['ok' => false, 'code' => 400, 'message' => 'Customer name and mobile number are required.'];
    }

    $cleanMobile = normalize_indian_phone($rawMobile);
    if ($cleanMobile === null) {
        return ['ok' => false, 'code' => 400, 'message' => 'Enter a valid 10-digit Indian mobile number (e.g. 9876543210 or +91 98765 43210).'];
    }

    $assignedTo = (int)($payload['assigned_to'] ?? $actorId);
    if ($assignedTo <= 0) {
        $assignedTo = $actorId;
    }

    $canMoveStage = canMoveLeadStage($actorRole);
    $canEditBank = canEditBankLoginFields($actorRole);
    $assignedIsConnector = function_exists('userNormalizedRole') && userNormalizedRole($link, $assignedTo) === 'Connector';
    $actorMaySetConnectorStage = $assignedIsConnector && function_exists('canViewConnector') && canViewConnector($link, $assignedTo, $actorId, $actorRole);

    $salesStage = strtoupper(trim((string)($payload['lead_stage_new'] ?? 'NEW')));
    if ((!$canMoveStage && !$actorMaySetConnectorStage) || !in_array($salesStage, leadSalesStageOptions(), true)) {
        $salesStage = 'NEW';
    }

    $caseStatus = null;
    if (($canEditBank || $actorMaySetConnectorStage) && isset($payload['login_case_status'])) {
        $postedCase = strtoupper(trim((string)$payload['login_case_status']));
        if ($postedCase !== '' && in_array($postedCase, loginCaseStatusOptions(), true)) {
            $caseStatus = $postedCase;
        }
    }

    $leadStatusNew = syncLegacyLeadStatus($salesStage, $caseStatus);
    $legacyStatus = mapLegacyLeadStatusFromNew($leadStatusNew);

    $loginDate = normalizeLeadDate($payload['login_date'] ?? null);
    $nextFollowupAt = normalizeFollowupDate($payload['next_followup_at'] ?? null);
    $netSalary = trim((string)($payload['net_salary'] ?? ''));
    $salaryAccount = trim((string)($payload['salary_account'] ?? ''));
    $bankName = leadBankName($payload);
    $loanAmount = trim((string)($payload['loan_amount'] ?? ''));
    $loanTenure = trim((string)($payload['loan_tenure'] ?? ''));
    $promoCode = trim((string)($payload['promo_code'] ?? ''));
    $loanType = trim((string)($payload['loan_type'] ?? ''));
    $activeTypes = array_column(getLeadConfiguredDropdowns($link, 'loan_type', true), 'option_value');
    $selectionError = leadProductSelectionError($loanType, $promoCode, $activeTypes);
    if ($selectionError !== null) {
        return ['ok' => false, 'code' => 422, 'message' => $selectionError];
    }
    $btDetails = trim((string)($payload['bt_details'] ?? ''));
    $remarks = trim((string)($payload['remarks'] ?? ''));

    if ($canEditBank) {
        $loginBankName = $bankName;
        $rawLoginMode = strtoupper(trim((string)($payload['login_mode'] ?? '')));
        $loginMode = ($rawLoginMode !== '' && in_array($rawLoginMode, loginModeOptions(), true)) ? $rawLoginMode : null;
        $loanAppNo = trim((string)($payload['loan_app_no'] ?? ''));
        $loginLocation = trim((string)($payload['login_location'] ?? ''));
        $bankRmName = trim((string)($payload['bank_rm_name'] ?? ''));
        $dsaName = trim((string)($payload['dsa_name'] ?? ''));
        $rawLoginStatus = strtoupper(trim((string)($payload['login_status'] ?? '')));
        $loginStatus = ($rawLoginStatus !== '' && in_array($rawLoginStatus, ['PENDING', 'SUCCESS', 'REWORK_PENDING', 'REJECTED'], true)) ? $rawLoginStatus : null;
    } else {
        $loginBankName = $bankName;
        $loginMode = null;
        $loanAppNo = '';
        $loginLocation = '';
        $bankRmName = '';
        $dsaName = '';
        $loginStatus = null;
    }

    if ($caseStatus === 'LOGIN' && ($error = leadLoginDetailsError(['login_bank_name' => $loginBankName, 'loan_app_no' => $loanAppNo, 'bank_rm_name' => $bankRmName, 'login_mode' => $loginMode, 'company_name' => $companyName, 'dsa_name' => $dsaName] + $payload)) !== null) {
        return ['ok' => false, 'code' => 422, 'message' => $error];
    }
    $isFinal = ($salesStage === 'REJECT') || in_array((string)$caseStatus, ['DISBURSED', 'REJECT'], true);
    $isLockedFinal = $isFinal ? 1 : 0;
    $lockedAt = $isFinal ? date('Y-m-d H:i:s') : null;
    $lockedBy = $isFinal ? $actorId : null;

    $rawCustomFields = is_array($payload['custom_fields'] ?? null) ? $payload['custom_fields'] : [];
    $effectiveStage = ($caseStatus ? 'login/' . $caseStatus : 'sales/' . $salesStage);
    $requiredError = leadRequiredSystemError($link, ['promo_code' => $promoCode, 'login_bank_name' => $bankName, 'assigned_to' => $assignedTo, 'customer_name' => $customerName, 'mobile' => $cleanMobile, 'company_name' => $companyName] + $payload, $effectiveStage, $actorRole);
    if ($requiredError !== null) return ['ok' => false, 'code' => 422, 'message' => $requiredError];
    $customRes = function_exists('extractSanitizedCustomFields')
        ? extractSanitizedCustomFields($link, $rawCustomFields, [], $actorRole, $effectiveStage)
        : ['ok' => true, 'json' => null];
    if (!($customRes['ok'] ?? true)) {
        return ['ok' => false, 'code' => 400, 'message' => (string)($customRes['message'] ?? 'Invalid custom fields.')];
    }
    $customFieldsJson = $customRes['json'] ?? null;

    $txStarted = false;
    try {
        if (function_exists('ensureActivityActorNameColumn')) {
            ensureActivityActorNameColumn($link);
        }
        $contactLock = stagingLock($link, $cleanMobile);
        mysqli_begin_transaction($link);
        $txStarted = true;

        $stmtDup = mysqli_prepare($link, "SELECT ID FROM " . tn('TBL_MAIN') . " WHERE MAINDATABASE_MOBILE = ? LIMIT 1");
        if (!$stmtDup) {
            throw new RuntimeException('The lead could not be saved. ' . mysqli_error($link));
        }
        mysqli_stmt_bind_param($stmtDup, 's', $cleanMobile);
        mysqli_stmt_execute($stmtDup);
        $existingMain = mysqli_stmt_get_result($stmtDup)->fetch_assoc();
        mysqli_stmt_close($stmtDup);

        if ($existingMain) {
            $custId = (int)$existingMain['ID'];
            $stmtMainUpd = mysqli_prepare(
                $link,
                "UPDATE " . tn('TBL_MAIN') . " SET MAINDATABASE_NAME = ?, MAINDATABASE_COMPANY = ?, MAINDATABASE_OTHER_INFO = ? WHERE ID = ?"
            );
            if (!$stmtMainUpd) {
                throw new RuntimeException('The lead could not be saved. ' . mysqli_error($link));
            }
            mysqli_stmt_bind_param($stmtMainUpd, 'sssi', $customerName, $companyName, $otherInfo, $custId);
            mysqli_stmt_execute($stmtMainUpd);
            mysqli_stmt_close($stmtMainUpd);
        } elseif (stagingCounts($link, $cleanMobile)['temporary']) {
            // Leads may be created directly from Temporary calling contacts.
            // Keep cust_id NULL until the contact is transferred to Main; the
            // lead's normalized MOBILE remains the stable matching key.
            $custId = 0;
        } else {
            $stmtMainIns = mysqli_prepare(
                $link,
                "INSERT INTO " . tn('TBL_MAIN') . " (MAINDATABASE_NAME, MAINDATABASE_MOBILE, MAINDATABASE_COMPANY, MAINDATABASE_OTHER_INFO, MAINDATABASE_UPLOAD_DATETIME) VALUES (?, ?, ?, ?, NOW())"
            );
            if (!$stmtMainIns) {
                throw new RuntimeException('The lead could not be saved. ' . mysqli_error($link));
            }
            mysqli_stmt_bind_param($stmtMainIns, 'ssss', $customerName, $cleanMobile, $companyName, $otherInfo);
            mysqli_stmt_execute($stmtMainIns);
            $custId = (int)mysqli_insert_id($link);
            mysqli_stmt_close($stmtMainIns);
        }

        $parentLeadId = null;
        if (function_exists('findDuplicateLeadForCustomer')) {
            $dupCheck = findDuplicateLeadForCustomer($link, $custId, $cleanMobile, $bankName, $loginBankName, $loanAppNo);
            if (!empty($dupCheck['conflict_lead'])) {
                mysqli_rollback($link);
                return [
                    'ok' => false,
                    'code' => 409,
                    'existing_lead_id' => (int)$dupCheck['conflict_lead']['lead_id'],
                    'message' => (string)$dupCheck['error'],
                ];
            }
            if (!empty($dupCheck['latest_lead'])) {
                $parentLeadId = (int)$dupCheck['latest_lead']['lead_id'];
            }
        }

        $teamId = 0;
        $tuStmt = mysqli_prepare($link, "SELECT TEAM_ID FROM " . tn('TBL_USERS') . " WHERE ID = ? LIMIT 1");
        if ($tuStmt) {
            mysqli_stmt_bind_param($tuStmt, 'i', $assignedTo);
            mysqli_stmt_execute($tuStmt);
            $tuRow = mysqli_stmt_get_result($tuStmt)->fetch_assoc();
            mysqli_stmt_close($tuStmt);
            if ($tuRow && !empty($tuRow['TEAM_ID'])) {
                $teamId = (int)$tuRow['TEAM_ID'];
            }
        }

        $createStageDates = appendLeadStageDate(null, $salesStage, $actorId);
        if ($caseStatus !== null && $caseStatus !== '' && $caseStatus !== $salesStage) {
            $createStageDates = appendLeadStageDate($createStageDates, $caseStatus, $actorId);
        }

        $stmtLead = mysqli_prepare(
            $link,
            "INSERT INTO " . tn('TBL_LEADS') . " (
                cust_id, parent_lead_id, assigned_to, team_id, assigned_by, lead_status, lead_stage, priority, created_by, updated_by,
                NAME, MOBILE, COMPANY_NAME,
                login_date, net_salary, salary_account, bank_name, loan_amount, loan_tenure, promo_code,
                login_bank_name, lead_stage_new, login_case_status, lead_status_new, login_mode, loan_type, loan_app_no, login_location,
                bank_rm_name, bt_details, remarks, dsa_name, other_info_2, next_followup_at, login_status,
                is_locked_final, locked_at, locked_by, custom_fields_json, stage_dates, created_at, updated_at
            ) VALUES (
                ?, ?, ?, ?, ?, ?, 'Cold', 'Medium', ?, ?,
                ?, ?, ?,
                ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?,
                ?, ?, ?, ?, ?, NOW(), NOW()
            )"
        );
        if (!$stmtLead) {
            throw new RuntimeException('The lead could not be saved. ' . mysqli_error($link));
        }
        mysqli_stmt_bind_param(
            $stmtLead,
            'iiiiisiisssssssssssssssssssssssssisiss',
            $custId,
            $parentLeadId,
            $assignedTo,
            $teamId,
            $actorId,
            $legacyStatus,
            $actorId,
            $actorId,
            $customerName,
            $cleanMobile,
            $companyName,
            $loginDate,
            $netSalary,
            $salaryAccount,
            $bankName,
            $loanAmount,
            $loanTenure,
            $promoCode,
            $loginBankName,
            $salesStage,
            $caseStatus,
            $leadStatusNew,
            $loginMode,
            $loanType,
            $loanAppNo,
            $loginLocation,
            $bankRmName,
            $btDetails,
            $remarks,
            $dsaName,
            $otherInfo2,
            $nextFollowupAt,
            $loginStatus,
            $isLockedFinal,
            $lockedAt,
            $lockedBy,
            $customFieldsJson,
            $createStageDates
        );
        if (!mysqli_stmt_execute($stmtLead)) {
            $insertError = mysqli_stmt_error($stmtLead) ?: mysqli_error($link);
            mysqli_stmt_close($stmtLead);
            throw new RuntimeException('Failed to insert lead. ' . $insertError);
        }
        $leadId = (int)mysqli_insert_id($link);
        mysqli_stmt_close($stmtLead);
        if ($leadId <= 0 && $custId > 0) {
            $idLookup = mysqli_prepare($link, "SELECT lead_id FROM " . tn('TBL_LEADS') . " WHERE cust_id = ? AND created_by = ? ORDER BY lead_id DESC LIMIT 1");
            if ($idLookup) {
                $creatorId = (int)$actorId;
                mysqli_stmt_bind_param($idLookup, 'ii', $custId, $creatorId);
                mysqli_stmt_execute($idLookup);
                $idRow = mysqli_stmt_get_result($idLookup)->fetch_assoc();
                mysqli_stmt_close($idLookup);
                $leadId = (int)($idRow['lead_id'] ?? 0);
            }
        }

        if ($leadId > 0 && $nextFollowupAt !== null && trim((string)$nextFollowupAt) !== '') {
            ensureOpenLeadFollowupIfDateProvided($link, $leadId, (int)($assignedTo ?: $actorId), $nextFollowupAt, (string)$remarks);
        }

        if ($leadId > 0 && trim((string)$remarks) !== '') {
            addLeadAuditNote($link, $leadId, $actorId, 'Initial remarks: ' . trim((string)$remarks));
        }

        if ($leadId <= 0) {
            throw new RuntimeException('Lead was not saved.');
        }

        if (!function_exists('withdrawPhoneFromCallingQueue')) {
            require_once __DIR__ . '/../../php_scripts/lead_distribution_engine.php';
        }
        if (function_exists('syncConnectorLeadOwner')) {
            syncConnectorLeadOwner($link, $leadId, (int)$assignedTo);
        }
        if (function_exists('saveConnectorLeadPayout') && function_exists('canEditConnectorPayout') && canEditConnectorPayout($actorRole, $actorId)) {
            $payoutError = saveConnectorLeadPayout($link, $leadId, $payload['connector_payout_percent'] ?? null);
            if ($payoutError !== null) {
                throw new RuntimeException($payoutError);
            }
        }

        withdrawPhoneFromCallingQueue($link, $cleanMobile);

        mysqli_commit($link);
        $txStarted = false;
        logActivity(
            $link,
            $actorId,
            'INSERT',
            "Created lead for {$customerName} ({$cleanMobile}) with status {$leadStatusNew}",
            (string)$leadId,
            tn('TBL_LEADS')
        );
        return [
            'ok' => true,
            'lead_id' => $leadId,
            'cust_id' => $custId,
            'lead_stage_new' => $salesStage,
            'login_case_status' => $caseStatus,
            'lead_status_new' => $leadStatusNew,
            'message' => 'Lead created successfully.',
        ];
    } catch (Throwable $e) {
        if ($txStarted) {
            mysqli_rollback($link);
        }
        return ['ok' => false, 'code' => 500, 'message' => $e->getMessage()];
    } finally {
        if (isset($contactLock)) {
            stagingUnlock($link, $contactLock);
        }
    }
}
