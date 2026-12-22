<?php
require_once __DIR__ . '/php_scripts/config.php';
require_once __DIR__ . '/php_scripts/auth.php';

startAppSession();
ensureCsrfToken();

// Logout only via POST with valid CSRF token
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['success' => false, 'error' => ['code' => 405, 'message' => 'Method not allowed']]);
    exit;
}

if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
    http_response_code(403);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['success' => false, 'error' => ['code' => 403, 'message' => 'Invalid session token']]);
    exit;
}

$userId = (int)($_SESSION['id'] ?? 0);

if ($userId > 0 && $link instanceof mysqli) {
    logActivity($link, $userId, 'LOGOUT', 'User logged out via web', (string)$userId, 'TBL_USERS');
}

$_SESSION = array();
session_destroy();

// Clear session cookie
$params = session_get_cookie_params();
setcookie(session_name(), '', time() - 3600, $params['path'], $params['domain'] ?? '', $params['secure'] ?? false, true);

// Clear tenant cookie
if (function_exists('clearTenantCookie')) {
    clearTenantCookie();
}

if (($_POST['return_to_login'] ?? '') === '1') {
    header('Location: ' . url('index.php'), true, 303);
    exit;
}

header('Content-Type: application/json; charset=utf-8');
echo json_encode(['success' => true, 'message' => 'Logged out successfully']);
exit;
