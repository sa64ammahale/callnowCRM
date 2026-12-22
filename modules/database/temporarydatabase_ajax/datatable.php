<?php
require_once __DIR__ . '/../../../php_scripts/auth.php';
require_once __DIR__ . '/../../../php_scripts/phone_helper.php';

requirePermission('manage_database');

if (!function_exists('dt_fatal')) {
    function dt_fatal($msg) {
        while (ob_get_level()) ob_end_clean();
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['error' => 'Server Error', 'message' => $msg, 'data' => []]);
        exit;
    }
}
set_exception_handler(function ($e) {
    error_log($e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    dt_fatal('Server error');
});

header('Content-Type: application/json; charset=utf-8');
while (ob_get_level()) ob_end_clean();
if (!$link) {
    $error = 'Database connection failed';
    if (defined('APP_DEBUG') && APP_DEBUG) {
        $error = 'Database connection failed: ' . mysqli_connect_error();
    }
    dt_fatal($error);
}

$draw   = intval($_GET['draw'] ?? 0);
$start  = max(0, intval($_GET['start'] ?? 0));
$length = intval($_GET['length'] ?? 10);
$length = ($length <= 0) ? 250 : min($length, 2000);
$search   = trim($_GET['q'] ?? ($_GET['search']['value'] ?? ''));
$status   = trim($_GET['status'] ?? '');
$dateType = trim($_GET['date_type'] ?? 'upload');
$from     = trim($_GET['from'] ?? '');
$to       = trim($_GET['to'] ?? '');
$order  = $_GET['order'][0] ?? [];
$col    = (int)($order['column'] ?? 1);
$dir    = $order['dir'] ?? 'desc';

// Map DataTables column index → DB column (for TBL_TEMP)
$columns = [
    0 => 'ID',
    1 => 'ID',
    2 => 'CUST_MOBILE',
    3 => 'CUST_NAME',
    4 => 'CUST_COMPANY',
    5 => 'CUST_PACKAGE',
    6 => 'CALL_DIALED_STATUS',
    7 => 'TEMP_UPLOAD_DATETIME'
];

$scopeParts = ['1=1'];
$scopeParams = [];
$scopeTypes = '';

if (!isSuperAdmin()) {
    if (isOfficer()) {
        $scopeParts[] = 'CALL_DIALED_TELECALLER = ?';
        $scopeParams[] = (int)USER_ID;
        $scopeTypes .= 'i';
    } else {
        $accIds = getAccessibleUserIds($link);
        if (!empty($accIds)) {
            $inList = implode(',', array_map('intval', $accIds));
            $scopeParts[] = "(CALL_DIALED_TELECALLER IN ($inList) OR CALL_DIALED_TELECALLER IS NULL OR CALL_DIALED_TELECALLER = 0)";
        } else {
            $scopeParts[] = 'CALL_DIALED_TELECALLER = ?';
            $scopeParams[] = (int)USER_ID;
            $scopeTypes .= 'i';
        }
    }
}
$scopeWhere = 'WHERE ' . implode(' AND ', $scopeParts);

// ORDER BY
$orderby = $columns[$col] ?? 'TEMP_UPLOAD_DATETIME';
$orderby .= " " . ($dir === 'asc' ? 'ASC' : 'DESC');

// Total records within authorized scope
$totalCountQuery = "SELECT COUNT(*) AS c FROM " . tn('TBL_TEMP') . " $scopeWhere";
$tStmt = mysqli_prepare($link, $totalCountQuery);
if ($scopeTypes !== '') {
    mysqli_stmt_bind_param($tStmt, $scopeTypes, ...$scopeParams);
}
mysqli_stmt_execute($tStmt);
$totalRes = mysqli_stmt_get_result($tStmt);
$total = ($totalRes && $row = mysqli_fetch_assoc($totalRes)) ? (int)$row['c'] : 0;
mysqli_stmt_close($tStmt);

// Build Filtered WHERE
$whereParts = $scopeParts;
$params = $scopeParams;
$types = $scopeTypes;

if ($search !== '') {
    $whereParts[] = "(CUST_MOBILE LIKE ? 
                OR CUST_NAME LIKE ? 
                OR CUST_COMPANY LIKE ? 
                OR CUST_PACKAGE LIKE ? 
                OR CUST_OTHER_INFO LIKE ?)";
    $like = "%$search%";
    $params = array_merge($params, array_fill(0, 5, $like));
    $types .= 'sssss';
}
if ($status !== '') {
    $whereParts[] = "TRIM(CALL_DIALED_STATUS) = ?";
    $params[] = $status;
    $types .= 's';
}
$dateCol = ($dateType === 'dialed') ? 'LAST_DIALED_DATE_TIME' : 'TEMP_UPLOAD_DATETIME';
if ($from !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $from)) {
    $whereParts[] = "DATE($dateCol) >= ?";
    $params[] = $from;
    $types .= 's';
}
if ($to !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) {
    $whereParts[] = "DATE($dateCol) <= ?";
    $params[] = $to;
    $types .= 's';
}
$where = 'WHERE ' . implode(' AND ', $whereParts);

// Filtered records count
if ($search === '' && $status === '' && $from === '' && $to === '') {
    $filtered = $total;
} else {
    $countQuery = "SELECT COUNT(*) AS c FROM " . tn('TBL_TEMP') . " $where";
    $cStmt = mysqli_prepare($link, $countQuery);
    if ($types !== '') {
        mysqli_stmt_bind_param($cStmt, $types, ...$params);
    }
    mysqli_stmt_execute($cStmt);
    $filteredRes = mysqli_stmt_get_result($cStmt);
    $filtered = ($filteredRes && $row = mysqli_fetch_assoc($filteredRes)) ? (int)$row['c'] : 0;
    mysqli_stmt_close($cStmt);
}

// Data query
$sql = "SELECT ID, CUST_NAME, CUST_MOBILE, CUST_COMPANY, CUST_PACKAGE, 
               CUST_OTHER_INFO, TEMP_UPLOAD_DATETIME, CALL_DIALED_STATUS, 
               CALL_DIALED_TELECALLER, LAST_DIALED_DATE_TIME, LAST_CONNECTED_PERIOD
        FROM " . tn('TBL_TEMP') . " 
        $where
        ORDER BY $orderby
        LIMIT ?, ?";

$stmt = mysqli_prepare($link, $sql);
$dataParams = array_merge($params, [$start, $length]);
$dataTypes = $types . 'ii';
mysqli_stmt_bind_param($stmt, $dataTypes, ...$dataParams);
mysqli_stmt_execute($stmt);
$result = mysqli_stmt_get_result($stmt);

$data = [];
while ($row = mysqli_fetch_assoc($result)) {
    $nameEsc = htmlspecialchars($row['CUST_NAME'] ?? '', ENT_QUOTES, 'UTF-8');
    $compEsc = htmlspecialchars($row['CUST_COMPANY'] ?? '', ENT_QUOTES, 'UTF-8');
    $packEsc = htmlspecialchars($row['CUST_PACKAGE'] ?? '', ENT_QUOTES, 'UTF-8');
    $statEsc = htmlspecialchars($row['CALL_DIALED_STATUS'] ?? 'Not Called', ENT_QUOTES, 'UTF-8');

    $nameHtml = $nameEsc !== '' ? '<span class="d-inline-block text-truncate" style="max-width: 180px;" title="'.$nameEsc.'">'.$nameEsc.'</span>' : '-';
    $compHtml = $compEsc !== '' ? '<span class="d-inline-block text-truncate" style="max-width: 180px;" title="'.$compEsc.'">'.$compEsc.'</span>' : '-';

    $ttCanView = canViewFullPhone();
    $ttMobile = $row['CUST_MOBILE'] ?? '';
    $ttMobileHtml = '';
    if ($ttCanView || empty($ttMobile)) {
        $ttMobileHtml = !empty($ttMobile)
            ? '<a href="tel:' . htmlspecialchars($ttMobile, ENT_QUOTES, 'UTF-8') . '" class="text-decoration-none font-monospace">' . htmlspecialchars($ttMobile, ENT_QUOTES, 'UTF-8') . '</a>'
            : '<span class="text-muted font-monospace">—</span>';
    } else {
        $ttMobileHtml = '<span class="phone-masked d-inline-block font-monospace" style="cursor:pointer;" data-record-id="' . (int)$row['ID'] . '" data-source="TEMP" data-table="' . tn('TBL_TEMP') . '" title="Click to reveal number">' . mask_phone($ttMobile) . '</span> <button type="button" class="btn btn-sm btn-outline-secondary phone-reveal-btn" data-record-id="' . (int)$row['ID'] . '" data-source="TEMP" data-table="' . tn('TBL_TEMP') . '" title="Reveal number"><i class="bi bi-eye"></i></button>';
    }

    $data[] = [
        '<input type="checkbox" class="row-checkbox" value="'.$row['ID'].'">', // 0 – checkbox
        $row['ID'],                                                            // 1 – ID
        $ttMobileHtml,      // 2 – Mobile
        $nameHtml,                                                             // 3 – Name
        $compHtml,                                                             // 4 – Company
        $packEsc ?: '-',                                                       // 5 – Package
        $statEsc ?: 'Not Called',                                              // 6 – Status
        $row['TEMP_UPLOAD_DATETIME'] ?? '-',                                   // 7 – Uploaded
        ''                                                                     // 8 – Actions
    ];
}

while (ob_get_level()) ob_end_clean();
echo json_encode([
    "draw"            => $draw,
    "recordsTotal"    => $total,
    "recordsFiltered" => $filtered,
    "data"            => $data
]);
?>
