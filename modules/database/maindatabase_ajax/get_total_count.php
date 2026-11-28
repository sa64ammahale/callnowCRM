<?php
header('Content-Type: application/json');

require_once __DIR__ . '/../../../php_scripts/auth.php';

requirePermission('manage_database');

try {
    if (!isset($link) || !$link) {
        echo json_encode(['error' => 'No database connection', 'count' => 0]);
        exit;
    }
    
    $contactScope = getHierarchyContactFilterSQL($link, (int)USER_ID, USER_ROLE, 'm', defined('USER_TEAM_ID') ? (int)USER_TEAM_ID : null);
    $result = mysqli_query($link, "SELECT COUNT(*) AS c FROM " . tn('TBL_MAIN') . " m WHERE $contactScope");
    if (!$result) {
        echo json_encode(['error' => 'Query failed: ' . mysqli_error($link), 'count' => 0]);
        exit;
    }
    
    $row = mysqli_fetch_assoc($result);
    $count = isset($row['c']) ? (int)$row['c'] : 0;
    echo json_encode(['error' => null, 'count' => $count]);
} catch (Exception $e) {
    echo json_encode(['error' => 'Exception: ' . $e->getMessage(), 'count' => 0]);
}
?>
