<?php
require_once __DIR__ . '/../../php_scripts/contact_staging.php';
require_once __DIR__ . '/../../php_scripts/auth.php';
require_once __DIR__ . '/../../php_scripts/team_auth.php';
require_once __DIR__ . '/lead_common.php';

requirePermission('manage_leads');

ensureLeadModuleSchema($link);

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST' || !isset($_POST['lead_id'])) {
    header("Location: " . url('modules/leads/lead_list.php'));
    exit;
}

$isAjaxRequest = (($_POST['ajax'] ?? '') === '1') || strtolower((string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest';

if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
    if ($isAjaxRequest) {
        api_error('Invalid session token. Please refresh the page.', 403);
    }
    $_SESSION['success_message'] = 'Invalid session token';
    $_SESSION['flash_class'] = 'danger';
    header("Location: " . url('modules/leads/lead_sheet.php'));
    exit;
}

$leadId = (int)$_POST['lead_id'];
$action = trim((string)($_POST['action'] ?? 'save_lead'));

$accessCondition = getOperationalLeadAccessCondition($link, 'l');
$accessWhere = $accessCondition ? (' AND ' . $accessCondition) : '';

$leadSql = "
    SELECT l.lead_id, l.cust_id, l.created_by, l.stage_dates, l.assigned_to, l.team_id, l.connector_user_id, l.lead_status_new, l.lead_stage_new, l.login_case_status,
           l.loan_type, l.bank_name, l.login_bank_name, l.login_mode, l.loan_app_no, l.login_location, l.bank_rm_name, l.dsa_name, l.login_status,
           l.is_locked_final, l.locked_at, l.locked_by, l.other_info_2, l.rework_flag, l.rework_stage, l.custom_fields_json, COALESCE(NULLIF(m.MAINDATABASE_MOBILE, ''), l.MOBILE) AS MAINDATABASE_MOBILE
    FROM " . tn('TBL_LEADS') . " l
    LEFT JOIN " . tn('TBL_MAIN') . " m ON m.ID = l.cust_id
    WHERE l.lead_id = ?{$accessWhere}
    LIMIT 1
";
$stmt = mysqli_prepare($link, $leadSql);
mysqli_stmt_bind_param($stmt, 'i', $leadId);
mysqli_stmt_execute($stmt);
$leadRow = mysqli_stmt_get_result($stmt)->fetch_assoc();
mysqli_stmt_close($stmt);

if (!$leadRow) {
    if ($isAjaxRequest) {
        api_error('Lead not found or access denied.', 404);
    }
    $_SESSION['success_message'] = 'Lead not found.';
    header("Location: " . url('modules/leads/lead_sheet.php'));
    exit;
}

$canEditConnectorStage = function_exists('canModifyConnectorLead')
    && (int)($leadRow['connector_user_id'] ?? 0) > 0
    && canModifyConnectorLead($link, $leadRow, (int)USER_ID, (string)USER_ROLE);

$accessibleUserIds = getAccessibleUserIds($link);
if (!canEditLead($leadRow)) {
    if ($isAjaxRequest) {
        api_error('This lead is not in your tray. Pull it into your tray first.', 403);
    }
    $_SESSION['success_message'] = 'This lead is not in your tray. Pull it into your tray first.';
    $_SESSION['flash_class'] = 'danger';
    header("Location: " . url('modules/leads/lead_editor.php?id=' . $leadId));
    exit;
}

if (!canEditLeadFields($leadRow) && !$canEditConnectorStage) {
    $lockMsg = 'This lead is finalized and locked. Your role cannot edit this stage.';
    if ($isAjaxRequest) {
        api_error($lockMsg, 403);
    }
    $_SESSION['success_message'] = $lockMsg;
    $_SESSION['flash_class'] = 'danger';
    header("Location: " . url('modules/leads/lead_editor.php?id=' . $leadId));
    exit;
}

$transactionStarted = false;

try {
    if ($action === 'add_remark') {
        $remarks = trim((string)($_POST['remarks'] ?? ''));
        if ($remarks !== '') {
            $stmt = mysqli_prepare(
                $link,
                "INSERT INTO " . tn('TBL_LEAD_NOTES') . " (lead_id, user_id, note, created_at) VALUES (?, ?, ?, NOW())"
            );
            $actorId = USER_ID;
            mysqli_stmt_bind_param($stmt, 'iis', $leadId, $actorId, $remarks);
            mysqli_stmt_execute($stmt);
            mysqli_stmt_close($stmt);
            logActivity($link, USER_ID, 'REMARK', "Added remark on lead {$leadId}", (string)$leadId, tn('TBL_LEADS'));
        }
        $_SESSION['success_message'] = 'Remark added successfully.';
        $_SESSION['flash_class'] = 'success';
        header("Location: " . url('modules/leads/lead_editor.php?id=' . $leadId));
        exit;
    }

    $statusOptions = leadStatusOptions();
    $salesStageOptions = leadSalesStageOptions();
    $caseStatusOptions = loginCaseStatusOptions();
    $loginModeOptions = loginModeOptions();

    $payload = [
        'login_date' => normalizeLeadDate($_POST['login_date'] ?? null),
        'customer_name' => trim((string)($_POST['customer_name'] ?? '')),
        'mobile' => trim((string)($_POST['mobile'] ?? '')),
        'company_name' => trim((string)($_POST['company_name'] ?? '')),
        'net_salary' => trim((string)($_POST['net_salary'] ?? '')),
        'salary_account' => trim((string)($_POST['salary_account'] ?? '')),
        'bank_name' => trim((string)($_POST['bank_name'] ?? '')),
        'loan_amount' => trim((string)($_POST['loan_amount'] ?? '')),
        'loan_tenure' => trim((string)($_POST['loan_tenure'] ?? '')),
        'promo_code' => leadSubmittedPromoCode($_POST),
        'assigned_to' => (int)($_POST['assigned_to'] ?? 0),
        'login_bank_name' => trim((string)($_POST['login_bank_name'] ?? '')),
        'lead_stage_new' => strtoupper(trim((string)($_POST['lead_stage_new'] ?? ($leadRow['lead_stage_new'] ?? 'NEW')))),
        'login_case_status' => strtoupper(trim((string)($_POST['login_case_status'] ?? ($leadRow['login_case_status'] ?? '')))),
        'lead_status_new' => strtoupper(trim((string)($_POST['lead_status_new'] ?? ($leadRow['lead_status_new'] ?? 'LEAD')))),
        'login_mode' => strtoupper(trim((string)($_POST['login_mode'] ?? ''))),
        'loan_type' => trim((string)($_POST['loan_type'] ?? '')),
        'loan_app_no' => trim((string)($_POST['loan_app_no'] ?? '')),
        'login_location' => trim((string)($_POST['login_location'] ?? '')),
        'bank_rm_name' => trim((string)($_POST['bank_rm_name'] ?? '')),
        'bt_details' => trim((string)($_POST['bt_details'] ?? '')),
        'remarks' => trim((string)($_POST['remarks'] ?? '')),
        'dsa_name' => trim((string)($_POST['dsa_name'] ?? '')),
        'other_info' => trim((string)($_POST['other_info'] ?? '')),
        'other_info_2' => trim((string)($_POST['other_info_2'] ?? ($leadRow['other_info_2'] ?? ''))),
        'next_followup_at' => array_key_exists('next_followup_at', $_POST)
            ? normalizeFollowupDate($_POST['next_followup_at'])
            : ($leadRow['next_followup_at'] ?? null),
        'login_status' => trim((string)($_POST['login_status'] ?? '')),
        'rework_flag' => (int)($_POST['rework_flag'] ?? $leadRow['rework_flag'] ?? 0),
        'rework_stage' => trim((string)($_POST['rework_stage'] ?? $leadRow['rework_stage'] ?? ''))
    ];

    $activeTypes = array_column(getLeadConfiguredDropdowns($link, 'loan_type', true), 'option_value');
    $selectionError = leadProductSelectionError($payload['loan_type'], $payload['promo_code'], $activeTypes, trim((string)($leadRow['loan_type'] ?? '')));
    if ($selectionError !== null) {
        throw new RuntimeException($selectionError);
    }
    $bank = isset($_POST['login_bank_name']) || isset($_POST['bank_name']) ? leadBankName($_POST) : leadBankName($leadRow);
    if (!canEditBankLoginFields() && !$canEditConnectorStage && !empty($leadRow['login_case_status'])) {
        $bank = leadBankName($leadRow);
    }
    $payload['bank_name'] = $bank;
    $payload['login_bank_name'] = $bank;
    $pushBankLogin = ($_POST['push_bank_login'] ?? '') === '1';
    if ($pushBankLogin) {
        if (!(isSuperAdmin() || isAdmin() || isManager() || can('back_office_queue')) || ($leadRow['login_case_status'] ?? '') !== 'LOGIN_QUEUE') {
            throw new RuntimeException('Bank login requires an authorized user and a queued lead.');
        }
        $payload['login_case_status'] = 'LOGIN_QUEUE';
    }
    if (!canEditBankLoginFields() && !$canEditConnectorStage) {
        $payload['login_case_status'] = (string)($leadRow['login_case_status'] ?? '');

        $payload['login_mode'] = (string)($leadRow['login_mode'] ?? '');
        $payload['loan_app_no'] = (string)($leadRow['loan_app_no'] ?? '');
        $payload['login_location'] = (string)($leadRow['login_location'] ?? '');
        $payload['bank_rm_name'] = (string)($leadRow['bank_rm_name'] ?? '');
        $payload['dsa_name'] = (string)($leadRow['dsa_name'] ?? '');
        $payload['login_status'] = (string)($leadRow['login_status'] ?? '');
    }

    if (($_POST['keep_existing_mobile'] ?? '') === '1' && !empty($leadRow['MAINDATABASE_MOBILE'])) {
        $payload['mobile'] = (string)$leadRow['MAINDATABASE_MOBILE'];
    }
    if ($payload['customer_name'] === '' || $payload['mobile'] === '') {
        throw new RuntimeException('Customer name and mobile number are required.');
    }
    $cleanMobile = normalize_indian_phone($payload['mobile']);
    if ($cleanMobile === null) {
        throw new RuntimeException('Enter a valid 10-digit Indian mobile number (e.g. 9876543210 or +91 98765 43210).');
    }
    $payload['mobile'] = $cleanMobile;
    $prevAssignedTo = (int)($leadRow['assigned_to'] ?? 0);
    $officerMayAssignConnector = function_exists('isOfficer') && isOfficer() && function_exists('connectorUserOptions') && connectorUserOptions($link, (int)USER_ID, (string)USER_ROLE) !== [];
    if (!canEditLeadAssignment() && !$officerMayAssignConnector) {
        $payload['assigned_to'] = $prevAssignedTo;
    } elseif ($payload['assigned_to'] !== $prevAssignedTo) {
        if ($payload['assigned_to'] <= 0) {
            throw new RuntimeException('Please select an assigned employee.');
        }
        if (!canAssignLeadToUserId($link, $payload['assigned_to'])) {
            throw new RuntimeException('You do not have permission to assign this lead to the selected employee.');
        }
    }

    $payload['team_id'] = 0;
    if ($payload['assigned_to'] > 0) {
        $tuStmt = mysqli_prepare($link, "SELECT TEAM_ID FROM " . tn('TBL_USERS') . " WHERE ID = ? LIMIT 1");
        if ($tuStmt) {
            mysqli_stmt_bind_param($tuStmt, 'i', $payload['assigned_to']);
            mysqli_stmt_execute($tuStmt);
            $tu = mysqli_stmt_get_result($tuStmt)->fetch_assoc();
            mysqli_stmt_close($tuStmt);
            if ($tu) {
                $payload['team_id'] = (int)$tu['TEAM_ID'];
            }
        }
    }

    if (!in_array($payload['lead_stage_new'], $salesStageOptions, true)) {
        $payload['lead_stage_new'] = (string)($leadRow['lead_stage_new'] ?? 'NEW');
    }
    if ($payload['login_case_status'] !== '' && !in_array($payload['login_case_status'], $caseStatusOptions, true)) {
        $payload['login_case_status'] = (string)($leadRow['login_case_status'] ?? '');
    }
    $loginCaseStatusVal = $payload['login_case_status'] !== '' ? $payload['login_case_status'] : null;

    $prevSalesStage = strtoupper(trim((string)($leadRow['lead_stage_new'] ?? 'NEW')));
    $prevCaseStatus = strtoupper(trim((string)($leadRow['login_case_status'] ?? '')));
    $statusChanged = ($payload['lead_stage_new'] !== $prevSalesStage) || (($loginCaseStatusVal ?? '') !== $prevCaseStatus);

    if (isLeadLockedFinal($leadRow) && !canChangeFinalLeadStatus(null, $leadRow) && !$canEditConnectorStage && $statusChanged) {
        throw new RuntimeException('This lead is finalized and locked. Your role cannot edit this stage.');
    }

    if (!in_array($payload['lead_status_new'], $statusOptions, true)) {
        $payload['lead_status_new'] = 'LEAD';
    }
    if ($payload['login_mode'] !== '' && !in_array($payload['login_mode'], $loginModeOptions, true)) {
        $payload['login_mode'] = '';
    }

    if (($pushBankLogin || ($loginCaseStatusVal === 'LOGIN' && ($prevCaseStatus !== 'LOGIN' || canEditBankLoginFields()))) && ($error = leadLoginDetailsError($payload)) !== null) {
        throw new RuntimeException($error);
    }
    $payload['lead_status_new'] = syncLegacyLeadStatus($payload['lead_stage_new'], $loginCaseStatusVal);

    $isFinalNow = in_array((string)$loginCaseStatusVal, ['DISBURSED', 'REJECT'], true) || $payload['lead_stage_new'] === 'REJECT';
    $isLockedFinalVal = $isFinalNow ? 1 : 0;
    $lockedAtVal = $isFinalNow ? ($leadRow['locked_at'] ?: date('Y-m-d H:i:s')) : null;
    $lockedByVal = $isFinalNow ? ($leadRow['locked_by'] ?: USER_ID) : null;
    // Validate login_status / rework_stage enums
    if ($payload['login_status'] !== '' && !in_array($payload['login_status'], ['PENDING', 'SUCCESS', 'REWORK_PENDING', 'REJECTED'], true)) {
        $payload['login_status'] = '';
    }
    if ($payload['rework_stage'] !== '' && !in_array($payload['rework_stage'], ['INTERNAL', 'BANK'], true)) {
        $payload['rework_stage'] = '';
    }
    if ($payload['rework_flag'] !== 1) {
        $payload['rework_flag'] = 0;
        $payload['rework_stage'] = '';
    }

    $existingCustom = json_decode((string)($leadRow['custom_fields_json'] ?? ''), true);
    if (!is_array($existingCustom)) {
        $existingCustom = [];
    }
    $rawCustom = is_array($_POST['custom_fields'] ?? null) ? $_POST['custom_fields'] : [];
    $actorRole = defined('USER_ROLE') ? (string)USER_ROLE : (string)($_SESSION['role'] ?? '');
    $effectiveStage = ($pushBankLogin ? 'login/LOGIN' : ($loginCaseStatusVal ? 'login/' . $loginCaseStatusVal : 'sales/' . $payload['lead_stage_new']));
    $requiredError = leadRequiredSystemError($link, $payload, $effectiveStage, $actorRole);
    if ($requiredError !== null) throw new RuntimeException($requiredError);
    $customRes = function_exists('extractSanitizedCustomFields')
        ? extractSanitizedCustomFields($link, $rawCustom, $existingCustom, $actorRole, $effectiveStage)
        : ['ok' => true, 'json' => ($leadRow['custom_fields_json'] ?? null)];
    if (!($customRes['ok'] ?? true)) {
        throw new RuntimeException((string)($customRes['message'] ?? 'Invalid custom fields.'));
    }
    $customFieldsJson = $customRes['json'] ?? null;

    $custIdExclude = (int)($leadRow['cust_id'] ?? 0);
    if ($custIdExclude > 0) {
        $stmtDup = mysqli_prepare($link, "SELECT ID FROM " . tn('TBL_MAIN') . " WHERE MAINDATABASE_MOBILE = ? AND ID <> ? LIMIT 1");
        mysqli_stmt_bind_param($stmtDup, "si", $payload['mobile'], $custIdExclude);
        mysqli_stmt_execute($stmtDup);
        $resDup = mysqli_stmt_get_result($stmtDup);
        $checkDuplicate = mysqli_fetch_assoc($resDup);
        mysqli_stmt_close($stmtDup);
        if ($checkDuplicate) {
            throw new RuntimeException('Another customer already uses this mobile number in the main database.');
        }
    }

    stagingLock($link, $payload['mobile']);
    mysqli_begin_transaction($link);
    $transactionStarted = true;

    $mainCustomerName = $payload['customer_name'];
    $mainMobile = $payload['mobile'];
    $mainCompany = $payload['company_name'];
    $mainOtherInfo = $payload['other_info'];
    $mainCustId = $custIdExclude;

    if ($mainCustId <= 0) {
        $stmtFind = mysqli_prepare($link, "SELECT ID FROM " . tn('TBL_MAIN') . " WHERE MAINDATABASE_MOBILE = ? LIMIT 1");
        if ($stmtFind) {
            mysqli_stmt_bind_param($stmtFind, 's', $mainMobile);
            mysqli_stmt_execute($stmtFind);
            $foundMain = mysqli_stmt_get_result($stmtFind)->fetch_assoc();
            mysqli_stmt_close($stmtFind);
            if ($foundMain && !empty($foundMain['ID'])) {
                $mainCustId = (int)$foundMain['ID'];
            }
        }
        if ($mainCustId <= 0 && !stagingCounts($link, $mainMobile)['temporary']) {
            $stmtInsMain = mysqli_prepare(
                $link,
                "INSERT INTO " . tn('TBL_MAIN') . " (MAINDATABASE_NAME, MAINDATABASE_MOBILE, MAINDATABASE_COMPANY, MAINDATABASE_OTHER_INFO, MAINDATABASE_UPLOAD_DATETIME)
                 VALUES (?, ?, ?, ?, NOW())"
            );
            if ($stmtInsMain) {
                mysqli_stmt_bind_param($stmtInsMain, 'ssss', $mainCustomerName, $mainMobile, $mainCompany, $mainOtherInfo);
                mysqli_stmt_execute($stmtInsMain);
                $mainCustId = (int)mysqli_insert_id($link);
                mysqli_stmt_close($stmtInsMain);
            }
        }
    }

    if ($mainCustId > 0) {
        $currentPhone = stagingQuery($link, 'SELECT MAINDATABASE_MOBILE FROM ' . tn('TBL_MAIN') . ' WHERE ID = ?',
            'i', [$mainCustId])->get_result()->fetch_assoc();
        if ($currentPhone && $currentPhone['MAINDATABASE_MOBILE'] !== $mainMobile && stagingCounts($link, $mainMobile)['temporary']) {
            throw new RuntimeException('This mobile is in Temporary. Use Transfer to add it to Main.');
        }
        $stmt = mysqli_prepare(
            $link,
            "UPDATE " . tn('TBL_MAIN') . "
             SET MAINDATABASE_NAME = ?, MAINDATABASE_MOBILE = ?, MAINDATABASE_COMPANY = ?, MAINDATABASE_OTHER_INFO = ?
             WHERE ID = ?"
        );
        mysqli_stmt_bind_param(
            $stmt,
            'ssssi',
            $mainCustomerName,
            $mainMobile,
            $mainCompany,
            $mainOtherInfo,
            $mainCustId
        );
        mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);
    }

    $legacyStatus = match ($payload['lead_status_new']) {
        'DISBURSED' => 'Converted',
        'FOLLOWUP' => 'Follow_Up',
        'REJECT' => 'Lost',
        default => 'New',
    };
    $prevActiveStage = resolveLeadActiveStageKey($leadRow['lead_stage_new'] ?? 'NEW', $leadRow['login_case_status'] ?? null);
    $newActiveStage = resolveLeadActiveStageKey($payload['lead_stage_new'], $payload['login_case_status']);
    $stageDatesJson = $leadRow['stage_dates'] ?? null;
    $decodedStageDates = decodeLeadStageDates($stageDatesJson);
    if ($newActiveStage !== $prevActiveStage || empty($decodedStageDates[$newActiveStage])) {
        $stageDatesJson = appendLeadStageDate($stageDatesJson, $newActiveStage, (int)USER_ID);
    } elseif ($stageDatesJson === null) {
        $stageDatesJson = json_encode($decodedStageDates, JSON_UNESCAPED_UNICODE) ?: '{}';
    }

    $stmt = mysqli_prepare(
        $link,
        "UPDATE " . tn('TBL_LEADS') . "
         SET cust_id = NULLIF(?, 0), assigned_to = ?, team_id = ?, login_date = ?, net_salary = ?, salary_account = ?, bank_name = ?,
              loan_amount = ?, loan_tenure = ?, promo_code = ?, login_bank_name = ?,
              lead_stage_new = ?, login_case_status = ?, lead_status_new = ?,
              login_mode = ?, loan_type = ?, loan_app_no = ?, login_location = ?, bank_rm_name = ?,
              bt_details = ?, remarks = ?, dsa_name = ?, other_info_2 = ?, next_followup_at = ?, lead_status = ?,
              login_status = ?, rework_flag = ?, rework_stage = ?,
              is_locked_final = ?, locked_at = ?, locked_by = ?, custom_fields_json = ?, stage_dates = ?,
              updated_by = ?, updated_at = NOW()
          WHERE lead_id = ?"
    );
    $assignedTo = $payload['assigned_to'];
    $teamId = $payload['team_id'];
    $loginDate = $payload['login_date'];
    $netSalary = $payload['net_salary'];
    $salaryAccount = $payload['salary_account'];
    $bankName = $payload['bank_name'];
    $loanAmount = $payload['loan_amount'];
    $loanTenure = $payload['loan_tenure'];
    $promoCode = $payload['promo_code'];
    $loginBankName = $payload['login_bank_name'];
    $leadStageNew = $payload['lead_stage_new'];
    $leadStatusNew = $payload['lead_status_new'];
    $loginMode = $payload['login_mode'] !== '' ? $payload['login_mode'] : null;
    $loanType = $payload['loan_type'];
    $loanAppNo = $payload['loan_app_no'];
    $loginLocation = $payload['login_location'];
    $bankRmName = $payload['bank_rm_name'];
    $btDetails = $payload['bt_details'];
    $remarks = $payload['remarks'];
    $dsaName = $payload['dsa_name'];
    $otherInfo2 = $payload['other_info_2'];
    $nextFollowupAt = $payload['next_followup_at'];
    $loginStatus = $payload['login_status'] !== '' ? $payload['login_status'] : null;
    $reworkFlag = $payload['rework_flag'];
    $reworkStage = $payload['rework_stage'] !== '' ? $payload['rework_stage'] : null;
    $updatedBy = USER_ID;
    mysqli_stmt_bind_param(
        $stmt,
        'iiisssssssssssssssssssssssisisissii',
        $mainCustId,
        $assignedTo,
        $teamId,
        $loginDate,
        $netSalary,
        $salaryAccount,
        $bankName,
        $loanAmount,
        $loanTenure,
        $promoCode,
        $loginBankName,
        $leadStageNew,
        $loginCaseStatusVal,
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
        $legacyStatus,
        $loginStatus,
        $reworkFlag,
        $reworkStage,
        $isLockedFinalVal,
        $lockedAtVal,
        $lockedByVal,
        $customFieldsJson,
        $stageDatesJson,
        $updatedBy,
        $leadId
    );
    mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);

    if ($nextFollowupAt !== null && trim((string)$nextFollowupAt) !== '') {
        ensureOpenLeadFollowupIfDateProvided($link, $leadId, (int)($assignedTo ?: USER_ID), $nextFollowupAt, (string)$remarks);
    }

    $prevRemarks = trim((string)($leadRow['remarks'] ?? ''));
    if ($remarks !== '' && $remarks !== $prevRemarks) {
        $noteStmt = mysqli_prepare($link, "INSERT INTO " . tn('TBL_LEAD_NOTES') . " (lead_id, user_id, note, created_at) VALUES (?, ?, ?, NOW())");
        if ($noteStmt) {
            $noteBody = 'Remark updated: ' . $remarks;
            $uidActor = (int)USER_ID;
            mysqli_stmt_bind_param($noteStmt, 'iis', $leadId, $uidActor, $noteBody);
            mysqli_stmt_execute($noteStmt);
            mysqli_stmt_close($noteStmt);
        }
    }

    $prevAssignedTo = (int)($leadRow['assigned_to'] ?? 0);
    $prevTeamId = (int)($leadRow['team_id'] ?? 0);
    if ($assignedTo > 0 && $assignedTo !== $prevAssignedTo) {
        $asgStmt = mysqli_prepare(
            $link,
            "INSERT INTO " . tn('TBL_LEAD_ASSIGNMENTS') . " (lead_id, from_user_id, to_user_id, from_team_id, to_team_id, reason, created_at) VALUES (?, ?, ?, ?, ?, 'Lead updated', NOW())"
        );
        if ($asgStmt) {
            $fromUserParam = $prevAssignedTo > 0 ? $prevAssignedTo : null;
            $fromTeamParam = $prevTeamId > 0 ? $prevTeamId : null;
            $toTeamParam = $teamId > 0 ? $teamId : null;
            mysqli_stmt_bind_param($asgStmt, 'iiiii', $leadId, $fromUserParam, $assignedTo, $fromTeamParam, $toTeamParam);
            mysqli_stmt_execute($asgStmt);
            mysqli_stmt_close($asgStmt);
        }
        $ownerNames = [];
        $ownerIds = array_values(array_filter([$prevAssignedTo, $assignedTo], static function (int $id): bool {
            return $id > 0;
        }));
        if ($ownerIds !== []) {
            $ownerIn = implode(',', array_map('intval', $ownerIds));
            $ownerRes = mysqli_query($link, 'SELECT ID, NAME FROM ' . tn('TBL_USERS') . " WHERE ID IN ({$ownerIn})");
            while ($ownerRes && ($ownerRow = mysqli_fetch_assoc($ownerRes))) {
                $ownerNames[(int)$ownerRow['ID']] = (string)$ownerRow['NAME'];
            }
        }
        $fromLabel = $ownerNames[$prevAssignedTo] ?? 'Unassigned';
        $toLabel = $ownerNames[$assignedTo] ?? 'Unassigned';
        if (function_exists('logActivity')) {
            logActivity($link, (int)USER_ID, 'ASSIGN', 'Transferred lead #' . $leadId . ' from ' . $fromLabel . ' to ' . $toLabel, (string)$leadId, tn('TBL_LEADS'));
        }
    }

    logActivity(
        $link,
        USER_ID,
        'UPDATE',
        "Updated lead {$leadId} with status {$payload['lead_status_new']}",
        (string)$leadId,
        tn('TBL_LEADS')
    );

    if (function_exists('syncConnectorLeadOwner')) {
        syncConnectorLeadOwner($link, $leadId, (int)$assignedTo);
    }
    if (function_exists('saveConnectorLeadPayout') && function_exists('canEditConnectorPayout') && canEditConnectorPayout((string)USER_ROLE, (int)USER_ID)) {
        $payoutError = saveConnectorLeadPayout($link, $leadId, $_POST['connector_payout_percent'] ?? null);
        if ($payoutError !== null) {
            throw new RuntimeException($payoutError);
        }
    }

    if ($pushBankLogin) {
        $result = pushLeadToBankLogin($link, $leadId, (int)USER_ID, (string)USER_ROLE);
        if (!$result['ok']) {
            throw new RuntimeException($result['message']);
        }
    }
    mysqli_commit($link);
    $transactionStarted = false;
    if ($isAjaxRequest) {
        api_send_json(['success' => true, 'message' => 'Lead updated successfully.', 'lead_id' => $leadId]);
    }
    $_SESSION['success_message'] = 'Lead updated successfully.';
    $_SESSION['flash_class'] = 'success';
} catch (Throwable $e) {
    if ($transactionStarted) {
        mysqli_rollback($link);
    }
    if ($isAjaxRequest) {
        api_error('Update failed: ' . $e->getMessage(), 400);
    }
    $_SESSION['success_message'] = 'Update failed: ' . $e->getMessage();
    $_SESSION['flash_class'] = 'danger';
}

$postedMode = trim((string)($_POST['mode'] ?? ''));
$redirectModeSuffix = in_array($postedMode, ['sales', 'login'], true) ? ('&mode=' . $postedMode) : '';
header("Location: " . url('modules/leads/lead_editor.php?id=' . $leadId . $redirectModeSuffix));
exit;
