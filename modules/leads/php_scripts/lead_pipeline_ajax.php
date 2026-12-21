<?php
require_once __DIR__ . '/../../../php_scripts/auth.php';
require_once __DIR__ . '/../lead_common.php';
require_once __DIR__ . '/../lead_queue_service.php';

api_init();
requireAnyPermission(['view_sales_leads', 'view_login_sheet', 'manage_leads']);
ensureLeadModuleSchema($link);

$action = trim((string)($_POST['action'] ?? $_GET['action'] ?? ''));
$csrfToken = $_POST['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !verifyCsrfToken($csrfToken)) {
    api_error('Invalid session token', 403);
}

$defaultBoard = (function_exists('isBackOffice') && isBackOffice()) ? 'login' : 'sales';
$board = strtolower(trim((string)($_POST['board'] ?? $_GET['board'] ?? $defaultBoard)));
if (!in_array($board, ['sales', 'login'], true)) {
    $board = $defaultBoard;
}

$pipelineStages = $board === 'login' ? loginCaseStatusOptions() : leadSalesStageOptions();
$statusMeta = $board === 'login' ? loginCaseStatusMeta() : leadSalesStageMeta();
$canMoveStage = canMoveLeadStage() || ($board === 'login' && function_exists('isBackOffice') && isBackOffice());

function getPipelineBoardCounts(mysqli $link, string $board, array $input): array
{
    $fq = buildLeadPipelineFilterQuery($link, $board, $input);
    $groupExpr = $board === 'login'
        ? "UPPER(l.login_case_status)"
        : "UPPER(COALESCE(NULLIF(l.lead_stage_new, ''), 'NEW'))";

    $sql = "SELECT {$groupExpr} AS st, COUNT(*) AS cnt {$fq['joins']} {$fq['where']} GROUP BY st";
    $stmt = mysqli_prepare($link, $sql);
    $stageCounts = [];
    $totalActive = 0;
    $totalAll = 0;
    if ($stmt) {
        if ($fq['types'] !== '' && !empty($fq['values'])) {
            mysqli_stmt_bind_param($stmt, $fq['types'], ...$fq['values']);
        }
        mysqli_stmt_execute($stmt);
        $cntRes = mysqli_stmt_get_result($stmt);
        if ($cntRes) {
            while ($r = mysqli_fetch_assoc($cntRes)) {
                $st = strtoupper((string)$r['st']);
                $c = (int)$r['cnt'];
                $stageCounts[$st] = $c;
                $totalAll += $c;
                if ($st !== 'REJECT') {
                    $totalActive += $c;
                }
            }
        }
        mysqli_stmt_close($stmt);
    }

    return [
        'counts' => $stageCounts,
        'total_active' => $totalActive,
        'total_all' => $totalAll,
    ];
}

$filterInput = array_merge($_GET, $_POST);

if ($action === 'counts') {
    $countData = getPipelineBoardCounts($link, $board, $filterInput);

    api_send_json(array_merge([
        'success' => true,
        'board' => $board,
    ], $countData));
}

if ($action === 'move_stage') {
    if (!$canMoveStage) {
        api_error('You do not have permission to move lead stages on this board.', 403);
    }

    $leadId = (int)($_POST['lead_id'] ?? 0);
    $newStage = strtoupper(trim((string)($_POST['new_stage'] ?? '')));

    if ($leadId <= 0 || !in_array($newStage, $pipelineStages, true)) {
        api_error('Invalid lead or target stage', 400);
    }

    $lead = fetchLeadRecordById($link, $leadId);

    if (!$lead || !canViewLead($link, $lead)) {
        api_error('Lead not found or access denied', 404);
    }
    if (!canEditLead($lead)) {
        api_error('This lead is not in your accessible tray', 403);
    }
    if (isLeadLockedFinal($lead) && !canChangeFinalLeadStatus(null, $lead)) {
        api_error('This lead is finalized and locked. Your role cannot edit this stage.', 403);
    }

    if ($board !== 'sales' && $newStage === 'LOGIN' && ($error = leadLoginDetailsError($lead)) !== null) {
        api_error($error, 422);
    }
    $actorId = (int)USER_ID;
    $isFinalNow = 0;
    $prevStage = '';

    if ($board === 'sales') {
        $prevStage = strtoupper(trim((string)($lead['lead_stage_new'] ?? 'NEW')));
        if ($prevStage === '') {
            $prevStage = 'NEW';
        }
        if ($prevStage !== $newStage) {
            $newSalesStage = $newStage;
            $newCaseStatus = $lead['login_case_status'] ?? null;
            $newLegacyStatus = syncLegacyLeadStatus($newSalesStage, $newCaseStatus);
            $isFinalNow = ($newSalesStage === 'REJECT' || in_array(strtoupper((string)$newCaseStatus), ['DISBURSED', 'REJECT'], true)) ? 1 : 0;
            $stageDatesJson = appendLeadStageDate($lead['stage_dates'] ?? null, $newSalesStage, $actorId);

            if ($isFinalNow === 1) {
                $exec = execLeadStatement(
                    $link,
                    "UPDATE " . tn('TBL_LEADS') . "
                     SET lead_stage_new = ?, lead_status_new = ?, stage_dates = ?,
                         is_locked_final = 1, locked_at = NOW(), locked_by = ?,
                         updated_by = ?, updated_at = NOW()
                     WHERE lead_id = ?",
                    'sssiii',
                    [$newSalesStage, $newLegacyStatus, $stageDatesJson, $actorId, $actorId, $leadId]
                );
            } else {
                $exec = execLeadStatement(
                    $link,
                    "UPDATE " . tn('TBL_LEADS') . "
                     SET lead_stage_new = ?, lead_status_new = ?, stage_dates = ?,
                         is_locked_final = 0, locked_at = NULL, locked_by = NULL,
                         updated_by = ?, updated_at = NOW()
                     WHERE lead_id = ?",
                    'sssii',
                    [$newSalesStage, $newLegacyStatus, $stageDatesJson, $actorId, $leadId]
                );
            }
            if (!$exec['ok']) {
                api_error('Failed to update sales stage', 500);
            }

            addLeadAuditNote($link, $leadId, $actorId, "Sales stage moved from {$prevStage} to {$newStage} via Sales Pipeline");
            logActivity($link, USER_ID, 'UPDATE', "Moved lead #{$leadId} from {$prevStage} to {$newStage} via Sales Pipeline", (string)$leadId, tn('TBL_LEADS'));
        } else {
            $isFinalNow = isLeadLockedFinal($lead) ? 1 : 0;
        }
    } else {
        $prevStage = strtoupper(trim((string)($lead['login_case_status'] ?? '')));
        if ($prevStage === '') {
            api_error('Lead has not been pushed to the Login & Case Pipeline yet.', 400);
        }
        if ($prevStage !== $newStage) {
            $newSalesStage = strtoupper(trim((string)($lead['lead_stage_new'] ?? 'DOC_PICKUP')));
            if ($newSalesStage === '' || in_array($newSalesStage, ['NEW', 'FOLLOWUP'], true)) {
                $newSalesStage = 'DOC_PICKUP';
            }
            $newCaseStatus = $newStage;
            $newLegacyStatus = syncLegacyLeadStatus($newSalesStage, $newCaseStatus);

            if ($newStage === 'REWORK') {
                $reworkReason = trim((string)($_POST['rework_reason'] ?? ''));
                if ($reworkReason === '') {
                    api_error('Rework reason is required when moving a lead to Rework.', 400);
                }
                $reworkStage = in_array($prevStage, ['LOGIN', 'HOLD', 'PENDING', 'BANK_UNDERWRITING', 'SANCTIONED'], true) ? 'BANK' : 'INTERNAL';
                $newSalesStage = 'REWORK';
                $newLegacyStatus = syncLegacyLeadStatus($newSalesStage, null);
                $stageDatesJson = appendLeadStageDate($lead['stage_dates'] ?? null, 'REWORK', $actorId);
                $exec = execLeadStatement(
                    $link,
                    "UPDATE " . tn('TBL_LEADS') . "
                     SET lead_stage_new = 'REWORK', login_case_status = NULL, lead_status_new = ?, stage_dates = ?,
                         rework_flag = 1, rework_stage = ?, rework_reason = ?, rework_count = rework_count + 1,
                         is_locked_final = 0, locked_at = NULL, locked_by = NULL,
                         updated_by = ?, updated_at = NOW()
                     WHERE lead_id = ?",
                    'ssssii',
                    [$newLegacyStatus, $stageDatesJson, $reworkStage, $reworkReason, $actorId, $leadId]
                );
                if (!$exec['ok']) {
                    api_error('Failed to move lead to Rework', 500);
                }
                $isFinalNow = 0;

                addLeadAuditNote($link, $leadId, $actorId, "Moved from {$prevStage} to Pre-Login REWORK ({$reworkReason}) via Login Pipeline");
                logActivity($link, USER_ID, 'UPDATE', "Moved lead #{$leadId} from {$prevStage} to Pre-Login REWORK ({$reworkReason}) via Login Pipeline", (string)$leadId, tn('TBL_LEADS'));
            } else {
                $isFinalNow = in_array($newCaseStatus, ['DISBURSED', 'REJECT'], true) ? 1 : 0;
                $stageDatesJson = appendLeadStageDate($lead['stage_dates'] ?? null, $newCaseStatus, $actorId);
                $legacyStatus = mapLegacyLeadStatusFromNew($newLegacyStatus);
                $existingLoginStatus = strtoupper(trim((string)($lead['login_status'] ?? '')));
                $loginStatus = in_array($existingLoginStatus, ['PENDING', 'SUCCESS', 'REWORK_PENDING', 'REJECTED'], true)
                    ? $existingLoginStatus
                    : null;
                if (in_array($newCaseStatus, ['LOGIN', 'HOLD', 'PENDING', 'BANK_UNDERWRITING', 'SANCTIONED', 'DISBURSED'], true) && empty($loginStatus)) {
                    $loginStatus = 'SUCCESS';
                } elseif ($newCaseStatus === 'REJECT') {
                    $loginStatus = 'REJECTED';
                }
                $hasSubmittedCols = crmShowColumn($link, tn('TBL_LEADS'), 'login_submitted_by')
                    && crmShowColumn($link, tn('TBL_LEADS'), 'login_submitted_at');
                $submittedSql = ($hasSubmittedCols && $newCaseStatus === 'LOGIN' && empty($lead['login_submitted_at']))
                    ? ", login_submitted_by = {$actorId}, login_submitted_at = NOW()"
                    : '';
                if ($isFinalNow === 1) {
                    $exec = execLeadStatement(
                        $link,
                        "UPDATE " . tn('TBL_LEADS') . "
                         SET lead_stage_new = ?, login_case_status = ?, lead_status_new = ?, lead_status = ?, stage_dates = ?,
                             login_status = ?, rework_flag = 0, rework_stage = NULL,
                             is_locked_final = 1, locked_at = NOW(), locked_by = ?,
                             updated_by = ?, updated_at = NOW(){$submittedSql}
                         WHERE lead_id = ?",
                        'ssssssiii',
                        [$newSalesStage, $newCaseStatus, $newLegacyStatus, $legacyStatus, $stageDatesJson, $loginStatus, $actorId, $actorId, $leadId]
                    );
                } else {
                    $exec = execLeadStatement(
                        $link,
                        "UPDATE " . tn('TBL_LEADS') . "
                         SET lead_stage_new = ?, login_case_status = ?, lead_status_new = ?, lead_status = ?, stage_dates = ?,
                             login_status = ?, rework_flag = 0, rework_stage = NULL,
                             is_locked_final = 0, locked_at = NULL, locked_by = NULL,
                             updated_by = ?, updated_at = NOW(){$submittedSql}
                         WHERE lead_id = ?",
                        'ssssssii',
                        [$newSalesStage, $newCaseStatus, $newLegacyStatus, $legacyStatus, $stageDatesJson, $loginStatus, $actorId, $leadId]
                    );
                }
                if (!$exec['ok']) {
                    api_error('Failed to update login case status', 500);
                }

                addLeadAuditNote($link, $leadId, $actorId, "Case status moved from {$prevStage} to {$newStage} via Login Pipeline");
                logActivity($link, USER_ID, 'UPDATE', "Moved lead #{$leadId} from {$prevStage} to {$newStage} via Login Pipeline", (string)$leadId, tn('TBL_LEADS'));
            }
        } else {
            $isFinalNow = isLeadLockedFinal($lead) ? 1 : 0;
        }
    }

    $countData = getPipelineBoardCounts($link, $board, $filterInput);

    api_send_json(array_merge([
        'success' => true,
        'board' => $board,
        'lead_id' => $leadId,
        'prev_stage' => $prevStage,
        'new_stage' => $newStage,
        'stage_label' => $statusMeta[$newStage]['label'] ?? $newStage,
        'is_locked_final' => $isFinalNow,
        'message' => "Lead #{$leadId} moved to " . ($statusMeta[$newStage]['label'] ?? $newStage),
    ], $countData));
}

if ($action === 'load_more' || $action === 'load_column') {
    $stage = strtoupper(trim((string)($_POST['stage'] ?? $_GET['stage'] ?? ($pipelineStages[0] ?? 'NEW'))));
    if (!in_array($stage, $pipelineStages, true)) {
        api_error('Invalid stage parameter', 400);
    }

    $offset = max(0, (int)($_POST['offset'] ?? $_GET['offset'] ?? 0));
    $limit = min(50, max(1, (int)($_POST['limit'] ?? $_GET['limit'] ?? 20)));

    $fq = buildLeadPipelineFilterQuery($link, $board, $filterInput, $stage);
    $whereSql = $fq['where'];
    $types = $fq['types'];
    $params = $fq['values'];

    $countSql = "SELECT COUNT(*) {$fq['joins']} {$whereSql}";
    $stmtCnt = mysqli_prepare($link, $countSql);
    if ($types !== '' && !empty($params)) {
        mysqli_stmt_bind_param($stmtCnt, $types, ...$params);
    }
    mysqli_stmt_execute($stmtCnt);
    $totalCount = (int)(mysqli_stmt_get_result($stmtCnt)->fetch_row()[0] ?? 0);
    mysqli_stmt_close($stmtCnt);

    $sql = "
        SELECT
            l.lead_id, l.lead_status_new, l.lead_stage_new, l.login_case_status, l.is_locked_final,
            l.rework_reason, l.rework_count, l.login_mode, l.loan_type, l.loan_amount,
            l.loan_app_no, l.login_bank_name, l.login_date, l.net_salary, l.remarks,
            l.next_followup_at, l.created_at, l.updated_at, l.loan_tenure,
            l.salary_account, l.bank_name, l.bank_rm_name, l.bt_details, l.dsa_name,
            l.login_location, l.promo_code, l.followup_count, l.last_contacted_at,
            l.rework_flag, l.rework_stage, l.login_status,
            COALESCE(NULLIF(m.MAINDATABASE_NAME, ''), NULLIF(l.NAME, ''), CONCAT('Lead #', l.lead_id)) AS customer_name,
            COALESCE(NULLIF(m.MAINDATABASE_COMPANY, ''), NULLIF(l.COMPANY_NAME, ''), '') AS company_name,
            COALESCE(NULLIF(m.MAINDATABASE_MOBILE, ''), NULLIF(l.MOBILE, ''), 'N/A') AS mobile,
            COALESCE(u.NAME, 'Unassigned') AS assigned_name
        {$fq['joins']}
        {$whereSql}
        ORDER BY l.updated_at DESC, l.lead_id DESC
        LIMIT ? OFFSET ?
    ";
    $typesWithPaging = $types . 'ii';
    $paramsWithPaging = array_merge($params, [$limit, $offset]);
    $stmtRows = mysqli_prepare($link, $sql);
    mysqli_stmt_bind_param($stmtRows, $typesWithPaging, ...$paramsWithPaging);
    mysqli_stmt_execute($stmtRows);
    $res = mysqli_stmt_get_result($stmtRows);
    $rows = $res ? mysqli_fetch_all($res, MYSQLI_ASSOC) : [];
    mysqli_stmt_close($stmtRows);

    $html = '';
    foreach ($rows as $row) {
        $cardCanMove = $canMoveStage && (!isLeadLockedFinal($row) || canChangeFinalLeadStatus(null, $row));
        $html .= renderPipelineCard($row, $stage, $cardCanMove);
    }

    $fetchedCount = count($rows);
    $remaining = max(0, $totalCount - ($offset + $fetchedCount));

    api_send_json([
        'success' => true,
        'board' => $board,
        'stage' => $stage,
        'html' => $html,
        'count' => $fetchedCount,
        'offset' => $offset,
        'limit' => $limit,
        'remaining' => $remaining,
        'total' => $totalCount
    ]);
}

api_error('Invalid action', 400);
