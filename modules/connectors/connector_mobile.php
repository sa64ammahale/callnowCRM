<?php
require_once __DIR__ . '/../../php_scripts/auth.php';

header('Content-Type: application/json; charset=UTF-8');

$viewerRole = (string)USER_ROLE;
$viewerId = (int)USER_ID;
if (!userCanManageConnectorAccounts($viewerRole, $viewerId)) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'message' => 'You do not have permission to view this mobile number.']);
    exit;
}
if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'message' => 'Invalid session token.']);
    exit;
}

$userId = (int)($_POST['user_id'] ?? 0);
$account = $userId > 0 ? connectorAccount($link, $userId) : null;
if (!$account) {
    http_response_code(404);
    echo json_encode(['ok' => false, 'message' => 'That connector was not found.']);
    exit;
}

$mobile = (string)$account['MOBILE'];
$name = (string)$account['NAME'];
if (function_exists('logActivity')) {
    logActivity($link, $viewerId, 'PHONE_VIEW', 'Viewed mobile ' . $mobile . ' for connector ' . $name . ' (#' . $userId . ')', (string)$userId, tn('TBL_USERS'));
}

echo json_encode(['ok' => true, 'mobile' => $mobile]);
