<?php
require_once __DIR__ . '/../../php_scripts/auth.php';
requirePermission('manage_database');
require_once __DIR__ . '/../../php_scripts/contact_staging.php';
require_once __DIR__ . '/../../php_scripts/hierarchy_engine.php';
require_once __DIR__ . '/../../php_scripts/lead_distribution_engine.php';

$DEFAULT_PER_PAGE = 1000;
$MAX_PER_PAGE = 1000;
$EXPORT_MAX = 20000;

function respond_json($data) {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data);
    exit;
}
function h($s){ return htmlspecialchars($s ?? '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }

$current_user_id = 0;
if (defined('USER_ID')) $current_user_id = USER_ID;
elseif (!empty($_SESSION['user_id'])) $current_user_id = intval($_SESSION['user_id']);
elseif (!empty($GLOBALS['USER_ID'])) $current_user_id = intval($GLOBALS['USER_ID']);

function valid_date($d) { return preg_match('/^\d{4}-\d{2}-\d{2}$/', $d); }

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        respond_json(['error' => 'Invalid CSRF token']);
    }
    $action = $_POST['action'];

    if ($action === 'view' && !empty($_POST['id'])) {
        $id = intval($_POST['id']);
        $stmt = mysqli_prepare($link, "SELECT * FROM " . tn('TBL_TEMP') . " WHERE ID = ? LIMIT 1");
        mysqli_stmt_bind_param($stmt, "i", $id);
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        $row = mysqli_fetch_assoc($res);
        mysqli_stmt_close($stmt);
        respond_json(['row' => $row]);
    }

    if ($action === 'update' && !empty($_POST['id'])) {
        if (!isAdmin() && !isSuperAdmin() && !isManager()) {
            respond_json(['error' => 'Admin or Manager access required']);
        }
        $id = intval($_POST['id']);
        $name = isset($_POST['CUST_NAME']) ? trim($_POST['CUST_NAME']) : null;
        $mobile = isset($_POST['CUST_MOBILE']) ? normalize_indian_phone((string)$_POST['CUST_MOBILE']) : null;
        $company = isset($_POST['CUST_COMPANY']) ? trim($_POST['CUST_COMPANY']) : null;
        $package = isset($_POST['CUST_PACKAGE']) ? trim($_POST['CUST_PACKAGE']) : null;
        $other = isset($_POST['CUST_OTHER_INFO']) ? trim($_POST['CUST_OTHER_INFO']) : null;
        $status = isset($_POST['CALL_DIALED_STATUS']) ? trim($_POST['CALL_DIALED_STATUS']) : null;
        $tele = isset($_POST['CALL_DIALED_TELECALLER']) && $_POST['CALL_DIALED_TELECALLER'] !== '' ? intval($_POST['CALL_DIALED_TELECALLER']) : null;
        $last_dialed = isset($_POST['LAST_DIALED_DATE_TIME']) && $_POST['LAST_DIALED_DATE_TIME'] !== '' ? $_POST['LAST_DIALED_DATE_TIME'] : null;
        $last_conn = isset($_POST['LAST_CONNECTED_PERIOD']) ? trim($_POST['LAST_CONNECTED_PERIOD']) : null;

        if ($mobile === null) {
            respond_json(['error' => 'Invalid mobile (Indian 10 digits required).']);
        }

        $phoneLock = stagingLock($link, $mobile);
        $existingTemp = stagingQuery($link, "SELECT ID, CUST_MOBILE FROM " . tn('TBL_TEMP') . " WHERE ID = ?",
            'i', [$id])->get_result()->fetch_assoc();
        if ($existingTemp && $existingTemp['CUST_MOBILE'] !== $mobile && stagingCounts($link, $mobile)['temporary']) {
            respond_json(['error' => 'This number already exists in Temporary. Use the upload confirmation to add a duplicate.']);
        }

        $dndChk = mysqli_prepare($link, "SELECT id FROM " . tn('TBL_DND_REGISTRY') . " WHERE phone_number = ? LIMIT 1");
        $isDndNum = false;
        if ($dndChk) {
            mysqli_stmt_bind_param($dndChk, "s", $mobile);
            mysqli_stmt_execute($dndChk);
            mysqli_stmt_store_result($dndChk);
            $isDndNum = (mysqli_stmt_num_rows($dndChk) > 0);
            mysqli_stmt_close($dndChk);
        }
        if ($isDndNum && strtolower((string)$status) !== 'do not call') {
            respond_json(['error' => 'This mobile number is permanently registered in Do-Not-Disturb (DND) and cannot be updated to callable status.']);
        }
        if (strtolower((string)$status) === 'do not call') {
            $insDnd = mysqli_prepare($link, "INSERT IGNORE INTO " . tn('TBL_DND_REGISTRY') . " (phone_number, reason, source, created_by, created_at) VALUES (?, 'Data Management DND', 'MANUAL_ENTRY', ?, NOW())");
            if ($insDnd) {
                mysqli_stmt_bind_param($insDnd, "si", $mobile, $current_user_id);
                mysqli_stmt_execute($insDnd);
                mysqli_stmt_close($insDnd);
            }
        }

        $sql = "UPDATE " . tn('TBL_TEMP') . " SET CUST_NAME = ?, CUST_MOBILE = ?, CUST_COMPANY = ?, CUST_PACKAGE = ?, CUST_OTHER_INFO = ?, CALL_DIALED_STATUS = ?, CALL_DIALED_TELECALLER = ?, LAST_DIALED_DATE_TIME = ?, LAST_CONNECTED_PERIOD = ? WHERE ID = ?";
        $stmt = mysqli_prepare($link, $sql);
        mysqli_stmt_bind_param($stmt, "ssssssissi", $name, $mobile, $company, $package, $other, $status, $tele, $last_dialed, $last_conn, $id);
        $ok = mysqli_stmt_execute($stmt);
        if ($ok) {
            logActivity($link, $current_user_id, 'UPDATE', "Updated row $id", (string)$id, tn('TBL_TEMP'));
            respond_json(['success' => true, 'message' => 'Row updated']);
        } else {
            respond_json(['error' => 'Update failed: ' . mysqli_stmt_error($stmt)]);
        }
    }

    if ($action === 'delete' && !empty($_POST['id'])) {
        if (!isAdmin() && !isSuperAdmin() && !isManager()) {
            respond_json(['error' => 'Admin or Manager access required']);
        }
        $id = intval($_POST['id']);
        $stmt = mysqli_prepare($link, "DELETE FROM " . tn('TBL_TEMP') . " WHERE ID = ?");
        mysqli_stmt_bind_param($stmt, "i", $id);
        $ok = mysqli_stmt_execute($stmt);
        if ($ok) {
            logActivity($link, $current_user_id, 'DELETE', "Deleted row $id", (string)$id, tn('TBL_TEMP'));
            respond_json(['success' => true]);
        } else {
            respond_json(['error' => 'Delete failed: ' . mysqli_stmt_error($stmt)]);
        }
    }

    if ($action === 'delete_selected' && !empty($_POST['ids']) && is_array($_POST['ids'])) {
        if (!isAdmin() && !isSuperAdmin() && !isManager()) {
            respond_json(['error' => 'Admin or Manager access required']);
        }
        $ids = array_map('intval', $_POST['ids']);
        if (!count($ids)) respond_json(['error' => 'No IDs provided']);
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $types = str_repeat('i', count($ids));
        $sql = "DELETE FROM " . tn('TBL_TEMP') . " WHERE ID IN ($placeholders)";
        $stmt = mysqli_prepare($link, $sql);
        if (!$stmt) {
            respond_json(['error' => 'Prepare failed: ' . mysqli_error($link)]);
        }
        $bind_names = array_merge([$types], $ids);
        $refs = [];
        foreach ($bind_names as $k => $v) $refs[$k] = &$bind_names[$k];
        call_user_func_array([$stmt, 'bind_param'], $refs);
        $ok = mysqli_stmt_execute($stmt);
        if ($ok) {
            logActivity($link, $current_user_id, 'BULK_DELETE', 'Deleted selected rows', implode(',', $ids), tn('TBL_TEMP'));
            respond_json(['success' => true, 'affected' => mysqli_stmt_affected_rows($stmt)]);
        } else {
            respond_json(['error' => 'Delete selected failed: ' . mysqli_stmt_error($stmt)]);
        }
    }

    if ($action === 'delete_all') {
        if (!isAdmin() && !isSuperAdmin()) {
            respond_json(['error' => 'Admin access required']);
        }
        $confirm = $_POST['confirm'] ?? '';
        if ($confirm !== 'YES_DELETE_ALL') respond_json(['error' => 'Operation not confirmed.']);
        $ok = mysqli_query($link, "DELETE FROM " . tn('TBL_TEMP'));
        if ($ok) {
            logActivity($link, $current_user_id, 'BULK_DELETE', 'Cleared TBL_TEMP', 'ALL', tn('TBL_TEMP'));
            respond_json(['success' => true]);
        } else respond_json(['error' => 'Truncate failed: ' . mysqli_error($link)]);
    }

    if (in_array($action, ['transfer_selected', 'transfer_all', 'transfer_check'], true)) {
        if (!isAdmin()) {
            http_response_code(403);
            respond_json(['error' => 'Admin access required']);
        }
        $tempTable = tn('TBL_TEMP');
        $transferId = $_POST['transfer_id'] ?? '';
        try {
            if ($action !== 'transfer_check') {
                ensureContactStagingSchema($link);
            }
            $queries = stagingTransferQueries($link);
        } catch (Throwable $e) {
            error_log('Temporary contact transfer setup: ' . $e->getMessage());
            respond_json(['status' => 'error', 'error' => 'Unable to prepare the transfer tables.']);
        }
        if ($action !== 'transfer_all' || $transferId === '') {
            $schemaError = stagingCheckTransferQueries($link, $queries);
            if ($schemaError !== null) {
                respond_json(['status' => 'error', 'error' => $schemaError]);
            }
        }
        if ($action === 'transfer_check') {
            $callTimestamp = crmShowColumn($link, tn('TBL_CALL_LOGS'), 'updated_at');
            respond_json([
                'status' => 'ready',
                'preserves_call_timestamp' => strcasecmp($callTimestamp['Field'] ?? '', 'updated_at') === 0,
            ]);
        }
        $counts = array_fill_keys(['created', 'linked', 'deferred', 'failed', 'missing'], 0);
        $failure = null;
        if ($action === 'transfer_selected') {
            $ids = $_POST['ids'] ?? [];
            if (is_string($ids)) {
                $ids = json_decode($ids);
            }
            $ids = is_array($ids) ? $ids : [];
            $ids = array_map(static function ($id) {
                return is_int($id) || is_string($id)
                    ? filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
                    : false;
            }, $ids);
            $ids = array_values(array_unique(array_filter($ids)));
            if (!$ids || count($ids) > $MAX_PER_PAGE) {
                respond_json(['error' => 'Select between 1 and ' . $MAX_PER_PAGE . ' records.']);
            }
        } elseif ($transferId === '') {
            $bounds = $link->query("SELECT COUNT(*) AS total, MAX(ID) AS upper_id FROM $tempTable")->fetch_assoc();
            if (!(int)$bounds['total']) {
                respond_json(['error' => 'Temporary database is empty']);
            }
            $transferId = bin2hex(random_bytes(16));
            $_SESSION['contact_transfer'] = [
                'id' => $transferId, 'upper_id' => (int)$bounds['upper_id'], 'total' => (int)$bounds['total'],
                'cursor' => 0, 'processed' => 0, 'counts' => $counts,
                'database' => $link->query('SELECT DATABASE()')->fetch_row()[0],
            ];
            respond_json(['transfer_id' => $transferId, 'total' => (int)$bounds['total'], 'status' => 'started']);
        } else {
            $progress = $_SESSION['contact_transfer'] ?? [];
            if (($progress['id'] ?? null) !== $transferId ||
                ($progress['database'] ?? null) !== $link->query('SELECT DATABASE()')->fetch_row()[0]) {
                respond_json(['status' => 'error', 'error' => 'Transfer session expired. Start a new transfer.']);
            }
            $result = stagingQuery($link, "SELECT ID FROM $tempTable WHERE ID > ? AND ID <= ? ORDER BY ID LIMIT 100",
                'ii', [$progress['cursor'], $progress['upper_id']])->get_result();
            $ids = array_column($result->fetch_all(MYSQLI_ASSOC), 'ID');
            $counts = $progress['counts'];
            $failure = $progress['failure'] ?? null;
        }

        foreach ($ids as $id) {
            $rowFailure = null;
            try {
                $outcome = transferStagedContact($link, (int)$id, $current_user_id, $queries, $rowFailure);
            } catch (Throwable $e) {
                error_log('Temporary contact transfer before completion: ' . $e->getMessage());
                $outcome = 'failed';
                $rowFailure = 'Unable to read or lock a staged contact.';
            }
            $counts[$outcome]++;
            $failure ??= $rowFailure;
        }

        $message = "New Main: {$counts['created']} | History linked: {$counts['linked']} | Deferred: {$counts['deferred']} | Failed: {$counts['failed']} | Missing: {$counts['missing']}";
        if ($failure !== null) {
            $message .= ' ' . $failure;
        }
        $result = ['success' => true, 'affected' => $counts['created'] + $counts['linked'], 'message' => $message] + $counts;
        if ($action === 'transfer_selected') {
            logActivity($link, $current_user_id, 'TRANSFER', $message, '', $tempTable);
            respond_json($result);
        }
        if (!$ids) {
            if (empty($progress['complete'])) {
                logActivity($link, $current_user_id, 'TRANSFER_ALL', $message, '', $tempTable);
                $_SESSION['contact_transfer']['complete'] = true;
            }
            respond_json(['status' => 'complete', 'percent' => 100, 'result' => $result]);
        }
        $progress['cursor'] = (int)end($ids);
        $progress['processed'] += count($ids);
        $progress['counts'] = $counts;
        $progress['failure'] = $failure;
        $_SESSION['contact_transfer'] = $progress;
        respond_json(['status' => 'running', 'percent' => min(99, (int)round(100 * $progress['processed'] / $progress['total'])),
            'message' => $message]);
    }

    if ($action === 'export_csv') {
        if (!canViewFullPhone()) {
            logActivity($link, USER_ID, 'EXPORT_BLOCKED', "Attempted to export Temporary Database CSV without admin privileges", (string)USER_ID, 'TBL_TEMP');
            respond_json(['error' => 'Export restricted to Admin / Super Admin']);
            exit;
        }
        $limit = min(intval($_POST['limit'] ?? $EXPORT_MAX), $EXPORT_MAX);

        $where = [];
        $types = '';
        $params = [];
        $q = trim($_POST['q'] ?? '');
        $status = trim($_POST['status'] ?? '');
        $dateType = trim($_POST['date_type'] ?? 'upload');
        $telecaller = isset($_POST['telecaller']) && $_POST['telecaller'] !== '' ? intval($_POST['telecaller']) : null;
        $from = $_POST['from'] ?? null;
        $to = $_POST['to'] ?? null;

        if ($q !== '') { $where[] = "(CUST_NAME LIKE CONCAT('%',?,'%') OR CUST_MOBILE LIKE CONCAT('%',?,'%') OR CUST_COMPANY LIKE CONCAT('%',?,'%'))"; $types .= 'sss'; $params = array_merge($params, [$q,$q,$q]); }
        if ($status !== '') { $where[] = "CALL_DIALED_STATUS = ?"; $types .= 's'; $params[] = $status; }
        if ($telecaller !== null) { $where[] = "CALL_DIALED_TELECALLER = ?"; $types .= 'i'; $params[] = $telecaller; }
        $dateCol = ($dateType === 'dialed') ? 'LAST_DIALED_DATE_TIME' : 'TEMP_UPLOAD_DATETIME';
        if (!empty($from) && valid_date($from)) { $where[] = "DATE($dateCol) >= ?"; $types .= 's'; $params[] = $from; }
        if (!empty($to) && valid_date($to)) { $where[] = "DATE($dateCol) <= ?"; $types .= 's'; $params[] = $to; }

        $where_sql = $where ? 'WHERE ' . implode(' AND ', $where) : '';
        $sql = "SELECT ID, CUST_NAME, CUST_MOBILE, CUST_COMPANY, CUST_PACKAGE, CUST_OTHER_INFO, TEMP_UPLOAD_DATETIME, CALL_DIALED_STATUS, CALL_DIALED_TELECALLER, LAST_DIALED_DATE_TIME, LAST_CONNECTED_PERIOD
                FROM " . tn('TBL_TEMP') . " $where_sql ORDER BY TEMP_UPLOAD_DATETIME DESC LIMIT ?";

        $stmt = mysqli_prepare($link, $sql);
        if (!$stmt) respond_json(['error' => 'Prepare failed: ' . mysqli_error($link)]);

        if ($types === '') mysqli_stmt_bind_param($stmt, "i", $limit);
        else {
            $full_types = $types . 'i';
            $bind_vals = array_merge($params, [$limit]);
            $bind_names = array_merge([$full_types], $bind_vals);
            $refs = [];
            foreach ($bind_names as $k => $v) $refs[$k] = &$bind_names[$k];
            call_user_func_array([$stmt, 'bind_param'], $refs);
        }
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);

        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="temporary_export_' . date('Ymd_His') . '.csv"');
        $out = fopen('php://output', 'w');
        fputcsv($out, ['ID','Name','Mobile','Company','Package','Other Info','Upload Time','Status','Telecaller','Last Dialed','Last Connected']);
        while ($r = mysqli_fetch_assoc($res)) {
            fputcsv($out, [
                $r['ID'], $r['CUST_NAME'], $r['CUST_MOBILE'], $r['CUST_COMPANY'], $r['CUST_PACKAGE'],
                $r['CUST_OTHER_INFO'], $r['TEMP_UPLOAD_DATETIME'], $r['CALL_DIALED_STATUS'],
                $r['CALL_DIALED_TELECALLER'], $r['LAST_DIALED_DATE_TIME'], $r['LAST_CONNECTED_PERIOD']
            ]);
        }
        fclose($out);
        exit;
    }

    if ($action === 'fetch_activity') {
        $res = mysqli_query($link, "SELECT LOG_ID, USER_ID, ACTION_TYPE, ACTION_DETAILS, AFFECTED_IDS, TARGET_TABLE, LOG_TIME, IP_ADDRESS FROM " . tn('TBL_ACTIVITY_LOG') . " ORDER BY LOG_TIME DESC LIMIT 200");
        $arr = [];
        while ($r = mysqli_fetch_assoc($res)) $arr[] = $r;
        respond_json(['activities' => $arr]);
    }

    respond_json(['error' => 'Unknown action']);
}

$tblTemp = tn('TBL_TEMP');
$tblCallLogs = tn('TBL_CALL_LOGS');
$totalCount = 0;
$tc = mysqli_query($link, "SELECT COUNT(*) FROM $tblTemp");
if ($tc) $totalCount = (int)mysqli_fetch_row($tc)[0];

$tempUserId = (int)USER_ID;
$tempUserRole = USER_ROLE;
$tempUserTeamId = defined('USER_TEAM_ID') ? (int)USER_TEAM_ID : null;
$normTempRole = getNormalizedRole($tempUserRole);
if ($normTempRole === 'Super Admin' || $tempUserId === 1) {
    $tempContactScope = "1=1";
} elseif ($normTempRole === 'Officer') {
    $tempContactScope = "t.CALL_DIALED_TELECALLER = " . $tempUserId;
} else {
    $tempAccessibleIds = getAuthorizedUserIds($link, $tempUserId, $tempUserRole, $tempUserTeamId);
    if (empty($tempAccessibleIds)) {
        $tempAccessibleIds = [$tempUserId];
    }
    $tempIdList = implode(',', array_map('intval', $tempAccessibleIds));
    if (in_array($normTempRole, ['Admin', 'Manager'], true)) {
        $tempContactScope = "(t.CALL_DIALED_TELECALLER IN ($tempIdList) OR t.CALL_DIALED_TELECALLER IS NULL OR t.CALL_DIALED_TELECALLER = 0)";
    } else {
        $tempContactScope = "t.CALL_DIALED_TELECALLER IN ($tempIdList)";
    }
}

$tempUnused = 0;
try {
    $tempFreshCondition = freshCallingContactSql($link, 'TEMP', 't');
    $tempFreshPhone = leadEnginePhoneSql($link, 'TEMP', 't');
    $freshTempStmt = $link->prepare("
        SELECT COUNT(*) as c
        FROM $tblTemp t
        WHERE $tempFreshCondition
          AND $tempFreshPhone REGEXP '^[6-9][0-9]{9}$'
          AND NOT EXISTS (SELECT 1 FROM $tblCallLogs cl WHERE cl.record_id = t.ID AND cl.source = 'TEMP')
          AND $tempContactScope
    ");
    if ($freshTempStmt) {
        $freshTempStmt->execute();
        $tempUnused = (int)($freshTempStmt->get_result()->fetch_assoc()['c'] ?? 0);
        $freshTempStmt->close();
    }
} catch (\Throwable $e) {
    $tempUnused = 0;
}
$statusCounts = [];
$sc = mysqli_query($link, "SELECT CALL_DIALED_STATUS, COUNT(*) as cnt FROM " . tn('TBL_TEMP') . " GROUP BY CALL_DIALED_STATUS ORDER BY cnt DESC");
if ($sc) while ($s = mysqli_fetch_assoc($sc)) $statusCounts[] = $s;
$statusOptions = [];
$so = mysqli_query($link, "SELECT DISTINCT TRIM(CALL_DIALED_STATUS) AS status FROM " . tn('TBL_TEMP') . " WHERE CALL_DIALED_STATUS IS NOT NULL AND TRIM(CALL_DIALED_STATUS) <> '' ORDER BY status ASC");
if ($so) while ($s = mysqli_fetch_assoc($so)) $statusOptions[] = $s['status'];

$savedTempFilters = getUserPageFilterPreference($link, (int)USER_ID, 'data_management_temp_filters');
$dmDateTypeRaw = (string)($savedTempFilters['dateType'] ?? 'upload');
$dmDateType = in_array($dmDateTypeRaw, ['upload', 'dialed'], true) ? $dmDateTypeRaw : 'upload';
$dmDateFrom = trim((string)($savedTempFilters['dateFrom'] ?? ''));
$dmDateTo   = trim((string)($savedTempFilters['dateTo'] ?? ''));
$dmSearchQ  = trim((string)($savedTempFilters['searchQ'] ?? ''));
$dmStatus   = trim((string)($savedTempFilters['status'] ?? ''));
$dmPerPageRaw = (int)($savedTempFilters['perPage'] ?? 1000);
$dmPerPage = in_array($dmPerPageRaw, [250, 500, 1000], true) ? $dmPerPageRaw : 1000;

$telecallers = [];
$accessibleUserIds = getAccessibleUserIds($link);
$userWhere = ["STATUS = 'Active'", "ROLE != 'Super Admin'"];
if (function_exists('getSuperAdminUserIds')) {
    $sAdminIds = getSuperAdminUserIds($link);
    if (!empty($sAdminIds)) {
        $userWhere[] = 'ID NOT IN (' . implode(',', array_map('intval', $sAdminIds)) . ')';
    }
}
if (isOfficer()) {
    $userWhere[] = 'ID = ' . (int)USER_ID;
} elseif (!isSuperAdmin()) {
    if (!empty($accessibleUserIds)) {
        $userWhere[] = 'ID IN (' . implode(',', array_map('intval', $accessibleUserIds)) . ')';
    } else {
        $userWhere[] = 'ID = ' . (int)USER_ID;
    }
}
$tu = mysqli_query($link, "SELECT ID, NAME FROM " . tn('TBL_USERS') . " WHERE " . implode(' AND ', $userWhere) . " ORDER BY NAME");
if ($tu) while ($u = mysqli_fetch_assoc($tu)) $telecallers[$u['ID']] = $u['NAME'];

$pageTitle = 'Temporary Database • CallNow CRM';
include __DIR__ . '/../../php_scripts/header.php';
?>

<div class="container-fluid px-3 py-3">
    <!-- Module Header -->
    <div class="module-header mb-3">
        <div>
            <nav aria-label="breadcrumb">
                <ol class="breadcrumb mb-1 fs-xs">
                    <li class="breadcrumb-item"><a href="<?= url('dashboard.php') ?>">Home</a></li>
                    <li class="breadcrumb-item"><a href="<?= url('modules/database/data_management_temporary.php') ?>">Data Management</a></li>
                    <li class="breadcrumb-item active" aria-current="page">Temporary Database</li>
                </ol>
            </nav>
            <h1 class="h4 fw-bold text-dark mb-0">Temporary Database (Staging)</h1>
            <div class="text-muted fs-xs">Isolated staging workbench for lead scrubs, validations, and bulk updates before committing to Main DB</div>
        </div>
        <div class="module-header-actions">
            <a href="<?= url('modules/database/data_management_main.php') ?>" class="btn btn-secondary btn-sm">
                <i class="bi bi-database me-1"></i> Main Database
            </a>
            <a href="<?= url('modules/database/upload_data.php') ?>" class="btn btn-primary btn-sm">
                <i class="bi bi-cloud-upload me-1"></i> Upload Staging CSV
            </a>
            <button id="activityBtn" class="btn btn-secondary btn-sm" data-bs-toggle="modal" data-bs-target="#activityModal">
                <i class="bi bi-clock-history me-1"></i> Staging Logs
            </button>
        </div>
    </div>

    <!-- Alert / Sandbox Banner -->
    <div class="alert alert-warning d-flex align-items-center mb-3 py-2 px-3 border" role="alert">
        <i class="bi bi-shield-check text-warning fs-5 me-2"></i>
        <div class="fs-xs">
            <strong>Staging Isolation:</strong> Records modified or dialed in this workspace do not update the Main Database until explicitly executed via <strong>Transfer Selected</strong> or <strong>Transfer All</strong>.
        </div>
    </div>

    <!-- Metric KPI Cards -->
    <div class="row g-2 mb-3">
        <div class="col-sm-6 col-md-3">
            <div class="metric-card">
                <div class="metric-card-title">Staged Records</div>
                <div class="metric-card-value text-primary"><?= number_format($totalCount) ?></div>
                <div class="metric-card-subtitle text-muted">Awaiting transfer</div>
            </div>
        </div>
        <div class="col-sm-6 col-md-3">
            <div class="metric-card">
                <div class="metric-card-title" title="Never-called Temporary Database contacts with valid 10-digit mobile and no call history. Matches Dashboard Fresh Pending (Temp).">Fresh / Not Called</div>
                <div class="metric-card-value text-info"><?= number_format($tempUnused) ?></div>
                <div class="metric-card-subtitle text-muted">Never called, valid mobile</div>
            </div>
        </div>
        <div class="col-sm-6 col-md-3">
            <div class="metric-card">
                <div class="metric-card-title"><?= htmlspecialchars($statusCounts[0]['CALL_DIALED_STATUS'] ?? 'Top Disposition') ?></div>
                <div class="metric-card-value text-dark"><?= number_format((int)($statusCounts[0]['cnt'] ?? 0)) ?></div>
                <div class="metric-card-subtitle text-muted">Staged disposition</div>
            </div>
        </div>
        <div class="col-sm-6 col-md-3">
            <div class="metric-card">
                <div class="metric-card-title">Status Classes</div>
                <div class="metric-card-value text-secondary"><?= count($statusCounts) ?></div>
                <div class="metric-card-subtitle text-muted">Unique statuses</div>
            </div>
        </div>
    </div>

    <!-- Action & Filter Toolbar -->
    <div class="crm-card dm-workbar mb-3">
        <div class="crm-card-body">
            <div class="dm-action-row">
                <div class="dm-actions">
                    <?php if (isAdmin()): ?>
                    <button id="transferSelected" class="btn btn-primary btn-sm" disabled>
                        <i class="bi bi-arrow-right-circle me-1"></i> Transfer Selected (<span id="selectedCount">0</span>)
                    </button>
                    <button id="transferAllBtn" class="btn btn-success btn-sm" <?= $totalCount > 0 ? '' : 'disabled' ?>>
                        <i class="bi bi-box-arrow-in-down-right me-1"></i> Transfer All to Main DB
                    </button>
                    <?php endif; ?>
                    <button id="deleteSelected" class="btn btn-outline-danger btn-sm" disabled>
                        <i class="bi bi-trash3 me-1"></i> Delete Selected
                    </button>
                    <button id="deleteAllBtn" class="btn btn-secondary btn-sm">
                        <i class="bi bi-x-circle me-1"></i> Wipe Staging Table
                    </button>
                </div>
                <div class="dm-tools">
                    <button id="refreshBtn" class="btn btn-secondary btn-sm">
                        <i class="bi bi-arrow-clockwise me-1"></i> Refresh
                    </button>
                    <button id="exportBtn" class="btn btn-secondary btn-sm">
                        <i class="bi bi-file-earmark-spreadsheet me-1"></i> Export Filtered
                    </button>
                    <?php if (can('export_db')): ?>
                    <button id="exportFullBtn" class="btn btn-secondary btn-sm">
                        <i class="bi bi-cloud-arrow-down me-1"></i> Export Full DB
                    </button>
                    <?php endif; ?>
                </div>
            </div>

            <div class="dm-filter-row">
                <div class="dm-date-cluster">
                    <select id="dateType" class="form-select form-select-sm dm-date-type" title="Date field to filter">
                        <option value="upload" <?= $dmDateType === 'upload' ? 'selected' : '' ?>>Uploaded Date</option>
                        <option value="dialed" <?= $dmDateType === 'dialed' ? 'selected' : '' ?>>Last Dialed Date</option>
                    </select>
                    <input type="date" id="from" class="form-control form-control-sm" value="<?= htmlspecialchars($dmDateFrom, ENT_QUOTES, 'UTF-8') ?>" title="Uploaded from">
                    <input type="date" id="to" class="form-control form-control-sm" value="<?= htmlspecialchars($dmDateTo, ENT_QUOTES, 'UTF-8') ?>" title="Uploaded to">
                </div>
                <div class="input-group input-group-sm dm-search">
                    <span class="input-group-text"><i class="bi bi-search"></i></span>
                    <input id="searchQ" class="form-control" value="<?= htmlspecialchars($dmSearchQ, ENT_QUOTES, 'UTF-8') ?>" placeholder="Search name, mobile, company, or package...">
                </div>
                <select id="status" class="form-select form-select-sm">
                    <option value="" <?= $dmStatus === '' ? 'selected' : '' ?>>All Statuses</option>
                    <?php foreach ($statusOptions as $statusOption): ?>
                        <option value="<?= htmlspecialchars($statusOption, ENT_QUOTES, 'UTF-8') ?>" <?= $dmStatus === $statusOption ? 'selected' : '' ?>><?= htmlspecialchars($statusOption, ENT_QUOTES, 'UTF-8') ?></option>
                    <?php endforeach; ?>
                </select>
                <select id="perPage" class="form-select form-select-sm" title="Rows per page">
                    <option value="250" <?= $dmPerPage === 250 ? 'selected' : '' ?>>250 per page</option>
                    <option value="500" <?= $dmPerPage === 500 ? 'selected' : '' ?>>500 per page</option>
                    <option value="1000" <?= $dmPerPage === 1000 ? 'selected' : '' ?>>1000 per page</option>
                </select>
                <button type="button" id="clearFiltersBtn" class="btn btn-outline-secondary btn-sm" title="Clear all filters">
                    <i class="bi bi-arrow-counterclockwise"></i> Reset
                </button>
            </div>
        </div>
    </div>

    <!-- Data Table Card -->
    <div class="crm-card">
        <div class="crm-card-body p-0">
            <div class="table-responsive">
                <table id="tempTable" class="table table-hover align-middle mb-0" style="width:100%;">
                    <thead>
                        <tr>
                            <th style="width:36px; text-align:center;"><input type="checkbox" id="selectAll" class="form-check-input"></th>
                            <th>ID</th>
                            <th>Mobile</th>
                            <th>Name</th>
                            <th>Company</th>
                            <th>Package</th>
                            <th>Status</th>
                            <th>Uploaded</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                </table>
            </div>
        </div>
    </div>
</div>

<!-- Notification Modal -->
<div class="modal fade" id="notificationModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-sm">
        <div class="modal-content">
            <div class="modal-body text-center py-4">
                <div id="notifIcon" class="mb-2" style="font-size:2rem;"></div>
                <h6 id="notifTitle" class="fw-bold mb-1"></h6>
                <p id="notifMessage" class="text-muted fs-xs mb-3"></p>
                <button type="button" class="btn btn-primary btn-sm px-4" data-bs-dismiss="modal">OK</button>
            </div>
        </div>
    </div>
</div>

<!-- Edit Modal -->
<div class="modal fade" id="editModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <form id="editForm" class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title fw-bold"><i class="bi bi-pencil-square text-primary me-2"></i>Edit Staged Record</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <input type="hidden" id="editId" name="id">
                
                <div class="p-2 mb-3 bg-light rounded border">
                    <div class="row g-2 fs-xs">
                        <div class="col-md-2 col-4"><span class="text-muted d-block">ID</span><strong id="infoId" class="text-dark">-</strong></div>
                        <div class="col-md-3 col-8"><span class="text-muted d-block">Upload Time</span><strong id="infoUpload" class="text-dark">-</strong></div>
                        <div class="col-md-3 col-6"><span class="text-muted d-block">Last Dialed</span><strong id="infoLastDialed" class="text-dark">-</strong></div>
                        <div class="col-md-2 col-6"><span class="text-muted d-block">Duration</span><strong id="infoLastConnected" class="text-dark">-</strong></div>
                        <div class="col-md-2 col-6"><span class="text-muted d-block">Source</span><strong id="infoSource" class="text-dark">-</strong></div>
                    </div>
                </div>

                <div class="row g-2">
                    <div class="col-md-6">
                        <label class="form-label" for="editName">Name</label>
                        <input class="form-control" name="CUST_NAME" id="editName" placeholder="Full name">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label" for="editMobile">Mobile Number</label>
                        <input class="form-control" name="CUST_MOBILE" id="editMobile" placeholder="10-digit mobile">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label" for="editCompany">Company</label>
                        <input class="form-control" name="CUST_COMPANY" id="editCompany" placeholder="Company name">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label" for="editPackage">Package / Salary</label>
                        <input class="form-control" name="CUST_PACKAGE" id="editPackage" placeholder="Package">
                    </div>
                    <div class="col-12">
                        <label class="form-label" for="editOther">Other Info</label>
                        <textarea class="form-control" name="CUST_OTHER_INFO" id="editOther" rows="2" placeholder="Additional notes"></textarea>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label" for="editStatus">Status / Disposition</label>
                        <select class="form-select" name="CALL_DIALED_STATUS" id="editStatus">
                            <option>Not Called</option>
                            <option>Dialed</option>
                            <option>Connected</option>
                            <option>Busy</option>
                            <option>No Answer</option>
                            <option>Do Not Call</option>
                            <option>Pending</option>
                        </select>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label" for="editTelecaller">Assigned Telecaller</label>
                        <select class="form-select" name="CALL_DIALED_TELECALLER" id="editTelecaller">
                            <option value="">-- Unassigned --</option>
                            <?php foreach($telecallers as $tid => $tname): ?>
                                <option value="<?= $tid ?>"><?= htmlspecialchars($tname) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>
                <div class="mt-2 text-danger fs-xs" id="editError" style="display:none"></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary btn-sm"><i class="bi bi-check-lg me-1"></i> Save Changes</button>
            </div>
        </form>
    </div>
</div>

<!-- Activity Log Modal -->
<div class="modal fade" id="activityModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title fw-bold"><i class="bi bi-list-check text-primary me-2"></i>Staging Activity Log (Latest 200)</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body p-3">
                <div id="activityList" style="max-height:60vh; overflow-y:auto;">Loading…</div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Close</button>
            </div>
        </div>
    </div>
</div>

<!-- Transfer Progress Modal -->
<div class="modal fade" id="transferProgressModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title fw-bold"><i class="bi bi-box-arrow-in-down-right text-primary me-2"></i>Transfer to Main Database</h5>
                <button type="button" class="btn-close close-modal-btn" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="d-flex justify-content-between mb-1">
                    <span class="fs-xs text-muted">Migration Progress</span>
                    <span id="transferPercent" class="fs-xs fw-semibold text-dark">0%</span>
                </div>
                <div class="progress mb-3" style="height: 16px;">
                    <div id="transferProgressBar" class="progress-bar progress-bar-striped progress-bar-animated bg-primary" role="progressbar" style="width: 0%"></div>
                </div>
                <p class="mb-2 fs-xs text-muted" id="transferMessage">Initializing transfer...</p>
                <div id="transferResult" class="mt-2 alert fs-xs" style="display:none"></div>
            </div>
        </div>
    </div>
</div>

<!-- Scripts -->
<script src="<?= vnd('dt/dataTables.min.js') ?>"></script>
<script src="<?= vnd('dt/dataTables.bootstrap5.min.js') ?>"></script>
<script src="<?= vnd('dt/buttons.min.js') ?>"></script>
<script src="<?= vnd('dt/buttons.bootstrap5.min.js') ?>"></script>
<script src="<?= vnd('dt/responsive.bootstrap5.min.js') ?>"></script>
<script src="<?= vnd('dt/jszip.min.js') ?>"></script>
<script src="<?= vnd('dt/pdfmake.min.js') ?>"></script>
<script src="<?= vnd('dt/vfs_fonts.js') ?>"></script>
<script src="<?= vnd('dt/buttons.html5.min.js') ?>"></script>
<script src="<?= vnd('dt/buttons.print.min.js') ?>"></script>

<script>
const APP_BASE = <?= json_encode(APP_BASE) ?>;
const TEMP_URL = APP_BASE + '/modules/database/temporarydatabase_ajax/datatable';
const CSRF_TOKEN = <?= json_encode($_SESSION['csrf_token'] ?? '') ?>;

$(document).ready(function() {
    const table = $('#tempTable').DataTable({
        processing: true,
        serverSide: true,
        responsive: true,
        destroy: true,
        ajax: {
            url: TEMP_URL,
            type: 'GET',
            data: function (data) {
                data.q = $('#searchQ').val().trim();
                data.status = $('#status').val();
                data.date_type = $('#dateType').val();
                data.from = $('#from').val();
                data.to = $('#to').val();
            },
            dataSrc: function (json) {
                if (json === null || typeof json !== 'object' || !json.data) {
                    console.error('DataTables: invalid response from server', json);
                    throw new Error('Invalid server response. Check that the API endpoint is reachable.');
                }
                return json.data;
            }
        },
        pageLength: 250,
        lengthMenu: [ 100, 250, 500, 1000 ],
        order: [[7, 'desc']],
        dom: '<"p-2 d-flex flex-wrap justify-content-between align-items-center gap-2 border-bottom"<"d-flex align-items-center gap-2"lB><"ms-auto"f>>rt<"p-2 d-flex flex-wrap justify-content-between align-items-center gap-2 border-top"ip>',
        buttons: [
            {
                text: '<i class="bi bi-download me-1"></i> Quick Export',
                className: 'btn btn-secondary btn-sm dropdown-toggle',
                extend: 'collection',
                buttons: [
                    { extend: 'copy', text: '<i class="bi bi-clipboard me-1"></i> Copy', className: 'btn btn-secondary btn-sm dropdown-item' },
                    { extend: 'csv', text: '<i class="bi bi-file-earmark-spreadsheet me-1"></i> CSV', className: 'btn btn-secondary btn-sm dropdown-item', title: 'TemporaryDatabase_Export_' + new Date().toISOString().slice(0,10) },
                    { extend: 'excel', text: '<i class="bi bi-file-excel me-1"></i> Excel', className: 'btn btn-secondary btn-sm dropdown-item' }
                ]
            }
        ],
        columnDefs: [
            { orderable: false, targets: 0, className: 'text-center' },
            { width: '70px', targets: 1 },
            { width: '120px', targets: 2 },
            {
                targets: 6,
                render: function(data) {
                    const badge = {
                        'Not Called': 'badge-secondary',
                        'Dialed': 'badge-info',
                        'Connected': 'badge-success',
                        'Busy': 'badge-warning',
                        'No Answer': 'badge-warning',
                        'Do Not Call': 'badge-danger',
                        'Pending': 'badge-primary'
                    }[data] || 'badge-secondary';
                    return `<span class="badge ${badge}">${data || 'Not Called'}</span>`;
                }
            },
            {
                orderable: false,
                searchable: false,
                targets: 8,
                className: 'text-nowrap text-center',
                render: function(data, type, row) {
                    const id = row[1];
                    return `<div class="d-inline-flex align-items-center gap-1">
                        <button type="button" class="btn btn-sm btn-outline-primary btn-edit" data-id="${id}" title="Edit Record"><i class="bi bi-pencil-square"></i></button>
                        <button type="button" class="btn btn-sm btn-outline-danger btn-del" data-id="${id}" title="Delete Record"><i class="bi bi-trash"></i></button>
                    </div>`;
                }
            }
        ],
        language: {
            processing: "<div class='spinner-border spinner-border-sm text-primary' role='status'></div> Processing...",
            lengthMenu: "Show _MENU_",
            info: "Showing _START_ to _END_ of _TOTAL_ entries",
            paginate: {
                next: '<i class="bi bi-chevron-right"></i>',
                previous: '<i class="bi bi-chevron-left"></i>'
            }
        }
    });

    $('#selectAll').on('click', function() {
        const checked = this.checked;
        table.rows({ page: 'current' }).nodes().to$().find('input[type="checkbox"]').prop('checked', checked);
        updateSelectedCount();
    });

    $('#tempTable tbody').on('change', 'input[type="checkbox"]', updateSelectedCount);

    function showNotification(title, message, type = 'success') {
        const iconMap = {
            success: '<i class="bi bi-check-circle-fill text-success"></i>',
            danger: '<i class="bi bi-x-circle-fill text-danger"></i>',
            warning: '<i class="bi bi-exclamation-triangle-fill text-warning"></i>',
            info: '<i class="bi bi-info-circle-fill text-info"></i>'
        };
        const icon = iconMap[type] || iconMap.info;
        $('#notifIcon').html(icon);
        $('#notifTitle').text(title);
        $('#notifMessage').text(message || '');
        new bootstrap.Modal(document.getElementById('notificationModal')).show();
    }

    function getSelectedCount() {
        return $('#tempTable tbody input[type="checkbox"]:checked').length;
    }

    function updateSelectedCount() {
        const count = getSelectedCount();
        $('#selectedCount').text(count);
        $('#deleteSelected, #transferSelected').prop('disabled', count === 0);
    }

    function getSelectedIds() {
        const ids = [];
        $('#tempTable tbody input[type="checkbox"]:checked').each(function() {
            ids.push($(this).val());
        });
        return ids;
    }

    function loadEditModal(id) {
        $.post(location.href, { action:'view', id: id, csrf_token: CSRF_TOKEN }, function(resp){
            if (!resp.row) return showNotification('Error', 'Record not found', 'danger');
            const r = resp.row;
            $('#editId').val(r.ID);
            $('#editName').val(r.CUST_NAME);
            $('#editMobile').val(r.CUST_MOBILE);
            $('#editCompany').val(r.CUST_COMPANY);
            $('#editPackage').val(r.CUST_PACKAGE);
            $('#editOther').val(r.CUST_OTHER_INFO);
            $('#editStatus').val(r.CALL_DIALED_STATUS);
            $('#editTelecaller').val(r.CALL_DIALED_TELECALLER);
            $('#infoId').text(r.ID);
            $('#infoUpload').text(r.TEMP_UPLOAD_DATETIME || '-');
            $('#infoLastDialed').text(r.LAST_DIALED_DATE_TIME || '-');
            $('#infoLastConnected').text(r.LAST_CONNECTED_PERIOD || '-');
            $('#infoSource').text(r.SOURCE || '-');
            $('#editError').hide().text('');
            new bootstrap.Modal(document.getElementById('editModal')).show();
        }, 'json');
    }

    $(document).on('click', '.btn-edit', function(){
        loadEditModal($(this).data('id'));
    });

    $('#tempTable tbody').on('click', 'td', function() {
        if ($(this).find('input[type="checkbox"]').length) return;
        if ($(this).find('.btn-edit, .btn-del').length) return;
        const row = table.row($(this).closest('tr')).data();
        if (row && row[1]) loadEditModal(row[1]);
    });

    $('#editForm').on('submit', function(e){
        e.preventDefault();
        const data = $(this).serializeArray();
        data.push({ name: 'action', value: 'update' });
        data.push({ name: 'csrf_token', value: CSRF_TOKEN });
        $.post(location.href, data, function(resp){
            if (resp.success) {
                bootstrap.Modal.getInstance(document.getElementById('editModal')).hide();
                table.ajax.reload();
                showNotification('Updated', 'Record saved successfully', 'success');
            } else {
                $('#editError').show().text(resp.error || 'Update failed');
            }
        }, 'json').fail(function(){ $('#editError').show().text('Server error occurred'); });
    });

    $(document).on('click', '.btn-del', function(){
        const id = $(this).data('id');
        if (!confirm('Delete row ' + id + '?')) return;
        $.post(location.href, { action:'delete', id: id, csrf_token: CSRF_TOKEN }, function(resp){
            if (resp.success) { table.ajax.reload(); showNotification('Deleted', 'Record removed', 'success'); }
            else showNotification('Error', resp.error || 'unknown', 'danger');
        }, 'json');
    });

    $('#deleteSelected').on('click', function(){
        const count = getSelectedCount();
        if (!confirm('Delete ' + count + ' selected records permanently?')) return;
        const btn = $(this);
        const originalText = btn.html();
        btn.prop('disabled', true).html('<span class="spinner-border spinner-border-sm me-1"></span> Deleting...');
        const ids = getSelectedIds();
        $.post(location.href, { action:'delete_selected', ids: ids, csrf_token: CSRF_TOKEN }, function(resp){
            if (resp.success) {
                showNotification('Deleted', 'Deleted ' + (resp.affected || count) + ' records', 'success');
                table.ajax.reload();
                $('#selectAll').prop('checked', false);
                updateSelectedCount();
            } else {
                showNotification('Error', resp.error || 'unknown', 'danger');
            }
        }, 'json').fail(function() {
            showNotification('Network Error', 'Please try again.', 'danger');
        }).always(function() {
            btn.prop('disabled', false).html(originalText);
        });
    });

    $('#transferSelected').on('click', function(){
        const count = getSelectedCount();
        if (count === 0) return showNotification('No Selection', 'Please select at least one record to transfer.', 'warning');
        if (!confirm('Transfer ' + count + ' selected rows to Main Database?')) return;
        const btn = $(this);
        const originalText = btn.html();
        btn.prop('disabled', true).html('<span class="spinner-border spinner-border-sm me-1"></span> Transferring...');
        const ids = getSelectedIds();
        $.post(location.href, { action:'transfer_selected', ids: JSON.stringify(ids), csrf_token: CSRF_TOKEN }, function(resp){
            if (resp.success) {
                showNotification('Transfer result', resp.message, resp.failed || resp.deferred ? 'warning' : 'success');
                table.ajax.reload();
                $('#selectAll').prop('checked', false);
                updateSelectedCount();
            } else {
                showNotification('Error', resp.error || 'unknown', 'danger');
            }
        }, 'json').fail(function() {
            showNotification('Network Error', 'Please try again.', 'danger');
        }).always(function() {
            btn.prop('disabled', false).html(originalText);
        });
    });

    const TOTAL_TEMP_COUNT = <?= (int)$totalCount ?>;
    $('#transferAllBtn').on('click', function(){
        if (TOTAL_TEMP_COUNT === 0) return showNotification('Empty', 'No records to transfer', 'warning');

        const modal = new bootstrap.Modal(document.getElementById('transferProgressModal'), { backdrop: 'static', keyboard: false });
        const modalEl = document.getElementById('transferProgressModal');
        const progressBar = $('#transferProgressBar');
        const percentText = $('#transferPercent');
        const messageText = $('#transferMessage');
        const resultDiv = $('#transferResult');

        const btn = $(this);
        const originalText = btn.html();

        $(modalEl).on('hidden.bs.modal', function() {
            resultDiv.hide().removeClass('alert-success alert-warning alert-danger').empty();
            progressBar.css('width', '0%').removeClass('bg-success bg-warning bg-danger').addClass('bg-primary');
            percentText.text('0%');
            messageText.text('Initializing transfer...');
            btn.prop('disabled', false).html(originalText);
        });

        modal.show();
        progressBar.css('width', '0%').removeClass('bg-success bg-warning bg-danger').addClass('bg-primary');
        percentText.text('0%');
        messageText.text('Initializing transfer...');
        resultDiv.hide();

        btn.prop('disabled', true).html('<span class="spinner-border spinner-border-sm me-1"></span> Transferring...');

        $.post(location.href, { action:'transfer_all', csrf_token: CSRF_TOKEN }, function(resp){
            if (!resp.transfer_id) {
                modal.hide();
                btn.prop('disabled', false).html(originalText);
                showNotification('Error', resp.error || 'Failed to start transfer', 'danger');
                return;
            }

            const transferId = resp.transfer_id;

            function processNextBatch() {
                $.post(location.href, {
                    action: 'transfer_all',
                    transfer_id: transferId,
                    csrf_token: CSRF_TOKEN
                }, function(resp){
                    if (resp.status === 'complete') {
                        const result = resp.result;
                        const hasPending = result?.failed || result?.deferred;
                        progressBar.css('width', '100%').removeClass('bg-primary bg-danger').addClass(hasPending ? 'bg-warning' : 'bg-success');
                        percentText.text('100%');
                        messageText.text(hasPending ? 'Some records remain in Temporary' : 'Transfer complete');
                        resultDiv.show().addClass(hasPending ? 'alert-warning' : 'alert-success')
                            .text(result?.message || 'Transfer complete.')
                            .append('<br><button class="btn btn-sm btn-secondary mt-2 close-modal-btn">Close</button>');
                        btn.prop('disabled', false).html(originalText);
                        table.ajax.reload();
                    } else if (resp.status === 'error' || resp.error) {
                        progressBar.removeClass('bg-primary bg-success').addClass('bg-danger');
                        messageText.text('Transfer failed');
                        resultDiv.show().addClass('alert-danger').text(resp.error || 'Unknown error')
                            .append('<br><button class="btn btn-sm btn-secondary mt-2 close-modal-btn">Close</button>');
                        btn.prop('disabled', false).html(originalText);
                    } else {
                        progressBar.css('width', resp.percent + '%').removeClass('bg-success bg-danger').addClass('bg-primary');
                        percentText.text(resp.percent + '%');
                        messageText.text(resp.message || 'Processing...');
                        setTimeout(processNextBatch, 10);
                    }
                }, 'json').fail(function(){
                    progressBar.addClass('bg-danger');
                    messageText.text('Network error');
                    resultDiv.show().addClass('alert-danger').html('<strong>Error:</strong> Network error during transfer.<br><button class="btn btn-sm btn-secondary mt-2 close-modal-btn">Close</button>');
                    btn.prop('disabled', false).html(originalText);
                });
            }

            processNextBatch();
        }, 'json').fail(function(){
            modal.hide();
            btn.prop('disabled', false).html(originalText);
            showNotification('Error', 'Failed to start transfer', 'danger');
        });
    });

    $(document).on('click', '.close-modal-btn', function() {
        bootstrap.Modal.getInstance(document.getElementById('transferProgressModal'))?.hide();
    });

    $('#deleteAllBtn').on('click', function(){
        if (!confirm('This will DELETE ALL rows in staging - are you sure?')) return;
        const token = prompt('Type YES_DELETE_ALL to confirm');
        if (token !== 'YES_DELETE_ALL') return showNotification('Cancelled', 'Operation not confirmed.', 'warning');
        const btn = $(this);
        const originalText = btn.html();
        btn.prop('disabled', true).html('<span class="spinner-border spinner-border-sm me-1"></span> Wiping...');
        $.post(location.href, { action:'delete_all', confirm: token, csrf_token: CSRF_TOKEN }, function(resp){
            if (resp.success) { showNotification('Deleted', 'All staging records removed', 'success'); table.ajax.reload(); }
            else showNotification('Error', resp.error || 'unknown', 'danger');
        }, 'json').fail(function() {
            showNotification('Network Error', 'Please try again.', 'danger');
        }).always(function() {
            btn.prop('disabled', false).html(originalText);
        });
    });

    $('#exportBtn').on('click', function(){
        const form = $('<form method="post" action="' + location.href + '"></form>');
        form.append('<input type="hidden" name="action" value="export_csv">');
        form.append('<input type="hidden" name="q" value="' + encodeURIComponent($('#searchQ').val().trim()) + '">');
        form.append('<input type="hidden" name="status" value="' + encodeURIComponent($('#status').val()) + '">');
        form.append('<input type="hidden" name="date_type" value="' + encodeURIComponent($('#dateType').val()) + '">');
        form.append('<input type="hidden" name="from" value="' + encodeURIComponent($('#from').val()) + '">');
        form.append('<input type="hidden" name="to" value="' + encodeURIComponent($('#to').val()) + '">');
        form.append('<input type="hidden" name="limit" value="20000">');
        form.append('<input type="hidden" name="csrf_token" value="' + CSRF_TOKEN + '">');
        form.appendTo('body').submit().remove();
    });

    <?php if (can('export_db')): ?>
    $('#exportFullBtn').on('click', function(){
        $.get(APP_BASE + '/modules/database/temporarydatabase_ajax/get_total_count', function (total) {
            total = parseInt(total);
            if (total === 0) return showNotification('Empty', 'No data found', 'info');

            if (total > 100000 && !confirm(`Warning: ${total.toLocaleString()} records!\nThis will download in multiple CSV parts.\n\nContinue?`)) {
                return;
            }

            const win = window.open(APP_BASE + '/modules/database/temporarydatabase_ajax/download_bach', '_blank');
            if (win) {
                showNotification('Export Started', `${total.toLocaleString()} records downloading`, 'success');
            } else {
                showNotification('Popup Blocked!', 'Please allow popups', 'danger');
            }
        });
    });
    <?php endif; ?>

    $('#activityModal').on('show.bs.modal', function(){
        $('#activityList').html('<div class="text-center py-3 text-muted fs-xs">Loading activity logs...</div>');
        $.post(location.href, { action:'fetch_activity', csrf_token: CSRF_TOKEN }, function(resp){
            if (resp.error) { $('#activityList').html('<div class="text-danger fs-xs">' + resp.error + '</div>'); return; }
            let out = '<div class="list-group list-group-flush">';
            for (const a of resp.activities || []) {
                out += `<div class="list-group-item px-2 py-2 fs-xs border-bottom">
                  <div class="d-flex justify-content-between"><strong>${escapeHtml(a.ACTION_TYPE)}</strong><span class="text-muted">${escapeHtml(a.LOG_TIME)}</span></div>
                  <div class="text-muted">User: ${escapeHtml(a.USER_ID)} | IP: ${escapeHtml(a.IP_ADDRESS)} | Target: ${escapeHtml(a.TARGET_TABLE)}</div>
                  <div class="text-dark mt-1">${escapeHtml(a.ACTION_DETAILS)} <span class="text-muted">[IDs: ${escapeHtml(a.AFFECTED_IDS||'')}]</span></div>
                </div>`;
            }
            out += '</div>';
            $('#activityList').html(out);
        }, 'json');
    });

    function escapeHtml(s){ if(s===null||s===undefined) return ''; return $('<div>').text(s).html(); }

    function saveDmFilterState(clearFlag) {
        fetch((typeof APP_BASE !== 'undefined' ? APP_BASE : '') + 'php_scripts/filter_state_ajax.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                csrf_token: (typeof APP_CSRF !== 'undefined' ? APP_CSRF : ''),
                page_key: 'data_management_temp_filters',
                clear: !!clearFlag,
                state: {
                    dateType: $('#dateType').val() || 'upload',
                    dateFrom: $('#from').val() || '',
                    dateTo: $('#to').val() || '',
                    searchQ: $('#searchQ').val() || '',
                    status: $('#status').val() || '',
                    perPage: $('#perPage').val() || '1000'
                }
            })
        }).catch(function () {});
    }

    let qTimer = null;
    $('#searchQ').on('input', function(){
        clearTimeout(qTimer);
        qTimer = setTimeout(function(){ saveDmFilterState(false); table.ajax.reload(); }, 300);
    });
    $('#status, #dateType, #from, #to').on('change', function(){
        saveDmFilterState(false);
        table.ajax.reload();
    });
    $('#clearFiltersBtn').on('click', function(){
        $('#searchQ').val('');
        $('#status').val('');
        $('#dateType').val('upload');
        $('#from').val('');
        $('#to').val('');
        saveDmFilterState(true);
        table.ajax.reload();
    });
    $('#perPage').on('change', function(){
        saveDmFilterState(false);
        table.page.len(parseInt($(this).val())).draw();
    });

    $('#refreshBtn').on('click', function() {
        table.ajax.reload();
        showNotification('Refreshed', 'Staging table reloaded', 'info');
    });
});

// Phone reveal click handler
$(document).on('click', '.phone-reveal-btn', function () {
    var btn = $(this);
    var recordId = btn.data('record-id');
    var source = btn.data('source');
    var table = btn.data('table');
    if (!recordId) return;
    btn.prop('disabled', true).find('i').toggleClass('bi-eye bi-hourglass-top');
    $.post('<?= (defined('APP_BASE') && APP_BASE !== '' ? APP_BASE . '/' : '') ?>modules/leads/ajax/phone_reveal.php', {
        record_id: recordId, source: source, table: table, csrf_token: '<?= $_SESSION['csrf_token'] ?? '' ?>'
    }, function (resp) {
        btn.prop('disabled', false).find('i').toggleClass('bi-hourglass-top bi-eye');
        if (resp.success && resp.mobile) {
            btn.closest('td').find('.phone-masked').replaceWith('<a href="tel:' + resp.mobile + '" class="text-decoration-none font-monospace fw-bold text-success"><i class="bi bi-telephone me-1"></i>' + resp.mobile + '</a>');
            btn.remove();
        } else {
            alert('Cannot reveal number: ' + (resp.error || 'Access denied'));
        }
    }, 'json').fail(function () {
        btn.prop('disabled', false).find('i').toggleClass('bi-hourglass-top bi-eye');
        alert('Server error while revealing number.');
    });
});
</script>
<?php include __DIR__ . '/../../php_scripts/footer.php'; ?>
