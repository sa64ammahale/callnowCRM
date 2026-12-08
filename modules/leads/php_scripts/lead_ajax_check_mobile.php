<?php
require_once __DIR__ . '/../../../php_scripts/auth.php';
require_once __DIR__ . '/../lead_common.php';
api_init();
requirePermission('manage_leads');

ensureLeadModuleSchema($link);

header('Content-Type: application/json; charset=utf-8');

$mobile = trim((string)($_GET['mobile'] ?? ''));
if ($mobile === '') {
    echo json_encode(['exists' => false]);
    exit;
}

$contactScope = function_exists('getHierarchyContactFilterSQL')
    ? getHierarchyContactFilterSQL($link, (int)USER_ID, (string)USER_ROLE, 'm', defined('USER_TEAM_ID') ? (int)USER_TEAM_ID : null)
    : '1=1';

$stmt = mysqli_prepare(
    $link,
    "SELECT m.ID, m.MAINDATABASE_NAME, m.MAINDATABASE_MOBILE, m.MAINDATABASE_COMPANY, m.MAINDATABASE_OTHER_INFO,
            CASE WHEN ({$contactScope}) THEN 1 ELSE 0 END AS is_accessible
     FROM " . tn('TBL_MAIN') . " m
     WHERE m.MAINDATABASE_MOBILE = ?
     LIMIT 1"
);
mysqli_stmt_bind_param($stmt, 's', $mobile);
mysqli_stmt_execute($stmt);
$row = mysqli_stmt_get_result($stmt)->fetch_assoc();
mysqli_stmt_close($stmt);

$isAccessible = (bool)($row['is_accessible'] ?? false);
echo json_encode([
    'exists' => (bool)$row,
    'name' => $isAccessible ? ($row['MAINDATABASE_NAME'] ?? '') : '',
    'mobile' => $isAccessible ? ($row['MAINDATABASE_MOBILE'] ?? '') : '',
    'company' => $isAccessible ? ($row['MAINDATABASE_COMPANY'] ?? '') : '',
    'other_info' => $isAccessible ? ($row['MAINDATABASE_OTHER_INFO'] ?? '') : ''
]);
