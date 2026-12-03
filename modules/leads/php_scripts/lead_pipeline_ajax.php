<?php
require_once __DIR__ . '/../../../php_scripts/auth.php';
require_once __DIR__ . '/../lead_common.php';

api_init();
requirePermission('manage_leads');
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
$canOverrideFinal = canChangeFinalLeadStatus();

function getPipelineBoardCounts(mysqli $link, string $board, string $range, string $from, string $to): array
{
    $scopeWhereClauses = [];
    $accessCond = getLeadAccessCondition($link, 'l');
    if ($accessCond !== null && $accessCond !== '') {
        $scopeWhereClauses[] = $accessCond;
    }
    if ($board === 'login') {
        $scopeWhereClauses[] = 'l.login_case_status IS NOT NULL';
    }

    $dateCfg = getLeadDateFilterConfig($range, $from, $to, 'l');
    if (!empty($dateCfg['sql']) && $dateCfg['sql'] !== '1=1') {
        $scopeWhereClauses[] = $dateCfg['sql'];
    }

    $scopeWhere = !empty($scopeWhereClauses) ? ('WHERE ' . implode(' AND ', $scopeWhereClauses)) : '';
    $groupExpr = $board === 'login'
        ? "UPPER(l.login_case_status)"
        : "UPPER(COALESCE(NULLIF(l.lead_stage_new, ''), 'NEW'))";

    $cntRes = mysqli_query($link, "SELECT {$groupExpr} AS st, COUNT(*) AS cnt FROM " . tn('TBL_LEADS') . " l {$scopeWhere} GROUP BY st");
    $stageCounts = [];
    $totalActive = 0;
    $totalAll = 0;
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

    return [
        'counts' => $stageCounts,
        'total_active' => $totalActive,
        'total_all' => $totalAll,
    ];
}

if ($action === 'counts') {
    $range = trim((string)($_POST['range'] ?? $_GET['range'] ?? 'this_month'));
    $from = trim((string)($_POST['from'] ?? $_GET['from'] ?? ''));
    $to = trim((string)($_POST['to'] ?? $_GET['to'] ?? ''));
    $countData = getPipelineBoardCounts($link, $board, $range, $from, $to);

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

    $stmt = mysqli_prepare($link, "SELECT lead_id, assigned_to, team_id, lead_status_new, lead_stage_new, login_case_status, login_status, is_locked_final, rework_flag, rework_count FROM " . tn('TBL_LEADS') . " WHERE lead_id = ? LIMIT 1");
    mysqli_stmt_bind_param($stmt, 'i', $leadId);
    mysqli_stmt_execute($stmt);
    $lead = mysqli_stmt_get_result($stmt)->fetch_assoc();
    mysqli_stmt_close($stmt);

    if (!$lead || !canViewLead($link, $lead)) {
        api_error('Lead not found or access denied', 404);
    }
    if (!canEditLead($lead)) {
        api_error('This lead is not in your accessible tray', 403);
    }
    if (isLeadLockedFinal($lead) && !$canOverrideFinal) {
        api_error('This lead is finalized and locked. Only Admin or Super Admin can change its status.', 403);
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

            if ($isFinalNow === 1) {
                $upd = mysqli_prepare(
                    $link,
                    "UPDATE " . tn('TBL_LEADS') . "
                     SET lead_stage_new = ?, lead_status_new = ?,
                         is_locked_final = 1, locked_at = NOW(), locked_by = ?,
                         updated_by = ?, updated_at = NOW()
                     WHERE lead_id = ?"
                );
                mysqli_stmt_bind_param($upd, 'ssiii', $newSalesStage, $newLegacyStatus, $actorId, $actorId, $leadId);
            } else {
                $upd = mysqli_prepare(
                    $link,
                    "UPDATE " . tn('TBL_LEADS') . "
                     SET lead_stage_new = ?, lead_status_new = ?,
                         is_locked_final = 0, locked_at = NULL, locked_by = NULL,
                         updated_by = ?, updated_at = NOW()
                     WHERE lead_id = ?"
                );
                mysqli_stmt_bind_param($upd, 'ssii', $newSalesStage, $newLegacyStatus, $actorId, $leadId);
            }
            if (!mysqli_stmt_execute($upd)) {
                mysqli_stmt_close($upd);
                api_error('Failed to update sales stage', 500);
            }
            mysqli_stmt_close($upd);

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
                $upd = mysqli_prepare(
                    $link,
                    "UPDATE " . tn('TBL_LEADS') . "
                     SET lead_stage_new = ?, login_case_status = 'REWORK', lead_status_new = ?,
                         rework_flag = 1, rework_stage = ?, rework_reason = ?, rework_count = rework_count + 1,
                         is_locked_final = 0, locked_at = NULL, locked_by = NULL,
                         updated_by = ?, updated_at = NOW()
                     WHERE lead_id = ?"
                );
                mysqli_stmt_bind_param($upd, 'ssssii', $newSalesStage, $newLegacyStatus, $reworkStage, $reworkReason, $actorId, $leadId);
                if (!mysqli_stmt_execute($upd)) {
                    mysqli_stmt_close($upd);
                    api_error('Failed to move lead to Rework', 500);
                }
                mysqli_stmt_close($upd);
                $isFinalNow = 0;

                logActivity($link, USER_ID, 'UPDATE', "Moved lead #{$leadId} from {$prevStage} to REWORK ({$reworkReason}) via Login Pipeline", (string)$leadId, tn('TBL_LEADS'));
            } else {
                $isFinalNow = in_array($newCaseStatus, ['DISBURSED', 'REJECT'], true) ? 1 : 0;
                if ($isFinalNow === 1) {
                    $upd = mysqli_prepare(
                        $link,
                        "UPDATE " . tn('TBL_LEADS') . "
                         SET lead_stage_new = ?, login_case_status = ?, lead_status_new = ?,
                             rework_flag = 0, rework_stage = NULL,
                             is_locked_final = 1, locked_at = NOW(), locked_by = ?,
                             updated_by = ?, updated_at = NOW()
                         WHERE lead_id = ?"
                    );
                    mysqli_stmt_bind_param($upd, 'sssiii', $newSalesStage, $newCaseStatus, $newLegacyStatus, $actorId, $actorId, $leadId);
                } else {
                    $upd = mysqli_prepare(
                        $link,
                        "UPDATE " . tn('TBL_LEADS') . "
                         SET lead_stage_new = ?, login_case_status = ?, lead_status_new = ?,
                             rework_flag = 0, rework_stage = NULL,
                             is_locked_final = 0, locked_at = NULL, locked_by = NULL,
                             updated_by = ?, updated_at = NOW()
                         WHERE lead_id = ?"
                    );
                    mysqli_stmt_bind_param($upd, 'sssii', $newSalesStage, $newCaseStatus, $newLegacyStatus, $actorId, $leadId);
                }
                if (!mysqli_stmt_execute($upd)) {
                    mysqli_stmt_close($upd);
                    api_error('Failed to update login case status', 500);
                }
                mysqli_stmt_close($upd);

                logActivity($link, USER_ID, 'UPDATE', "Moved lead #{$leadId} from {$prevStage} to {$newStage} via Login Pipeline", (string)$leadId, tn('TBL_LEADS'));
            }
        } else {
            $isFinalNow = isLeadLockedFinal($lead) ? 1 : 0;
        }
    }

    $range = trim((string)($_POST['range'] ?? $_GET['range'] ?? 'this_month'));
    $from = trim((string)($_POST['from'] ?? $_GET['from'] ?? ''));
    $to = trim((string)($_POST['to'] ?? $_GET['to'] ?? ''));
    $countData = getPipelineBoardCounts($link, $board, $range, $from, $to);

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
    $search = trim((string)($_POST['search'] ?? $_GET['search'] ?? ''));

    $whereClauses = [];
    $types = 's';
    $params = [$stage];

    if ($board === 'login') {
        $whereClauses[] = "l.login_case_status = ?";
    } else {
        $whereClauses[] = "COALESCE(NULLIF(l.lead_stage_new, ''), 'NEW') = ?";
    }

    $accessCond = getLeadAccessCondition($link, 'l');
    if ($accessCond !== null && $accessCond !== '') {
        $whereClauses[] = $accessCond;
    }

    $range = trim((string)($_POST['range'] ?? $_GET['range'] ?? 'this_month'));
    $from = trim((string)($_POST['from'] ?? $_GET['from'] ?? ''));
    $to = trim((string)($_POST['to'] ?? $_GET['to'] ?? ''));
    $dateCfg = getLeadDateFilterConfig($range, $from, $to, 'l');
    if (!empty($dateCfg['sql']) && $dateCfg['sql'] !== '1=1') {
        $whereClauses[] = $dateCfg['sql'];
    }

    if ($search !== '') {
        $like = '%' . $search . '%';
        $whereClauses[] = "(m.MAINDATABASE_NAME LIKE ? OR l.NAME LIKE ? OR m.MAINDATABASE_MOBILE LIKE ? OR l.MOBILE LIKE ? OR m.MAINDATABASE_COMPANY LIKE ? OR l.COMPANY_NAME LIKE ? OR l.remarks LIKE ? OR CAST(l.lead_id AS CHAR) = ?)";
        $types .= 'ssssssss';
        $params[] = $like;
        $params[] = $like;
        $params[] = $like;
        $params[] = $like;
        $params[] = $like;
        $params[] = $like;
        $params[] = $like;
        $params[] = $search;
    }

    $whereSql = 'WHERE ' . implode(' AND ', $whereClauses);

    $countSql = "SELECT COUNT(*) FROM " . tn('TBL_LEADS') . " l LEFT JOIN " . tn('TBL_MAIN') . " m ON m.ID = l.cust_id {$whereSql}";
    $stmtCnt = mysqli_prepare($link, $countSql);
    mysqli_stmt_bind_param($stmtCnt, $types, ...$params);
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
        FROM " . tn('TBL_LEADS') . " l
        LEFT JOIN " . tn('TBL_MAIN') . " m ON m.ID = l.cust_id
        LEFT JOIN " . tn('TBL_USERS') . " u ON u.ID = l.assigned_to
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
        $cardCanMove = $canMoveStage && (!isLeadLockedFinal($row) || $canOverrideFinal);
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
