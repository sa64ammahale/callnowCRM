<?php
require_once __DIR__ . '/auth.php';
api_init();

header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'message' => 'Method not allowed']);
    exit;
}

$raw = file_get_contents('php://input');
$payload = json_decode($raw ?: '{}', true);
if (!is_array($payload)) {
    $payload = [];
}

$csrf = $_POST['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($payload['csrf_token'] ?? '');
if (!verifyCsrfToken($csrf)) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'message' => 'Invalid session token']);
    exit;
}

$allowedPages = [
    'data_management_main_filters',
    'data_management_temp_filters',
    'call_history_filters',
    'manage_activity_filters',
    'call_reports_filters',
    'leads_reports_filters',
];

$pageKey = trim((string)($payload['page_key'] ?? $_POST['page_key'] ?? ''));
if (!in_array($pageKey, $allowedPages, true)) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'message' => 'Unsupported page_key']);
    exit;
}

if (!empty($payload['clear'])) {
    $ok = clearUserPageFilterPreference($link, (int)USER_ID, $pageKey);
    echo json_encode(['ok' => $ok]);
    exit;
}

$state = $payload['state'] ?? [];
if (!is_array($state)) {
    $state = [];
}

$cleanState = [];
foreach ($state as $k => $v) {
    $cleanKey = preg_replace('/[^a-zA-Z0-9_]/', '', (string)$k);
    if ($cleanKey === '') {
        continue;
    }
    if (is_array($v)) {
        $arr = [];
        foreach ($v as $item) {
            $s = trim(substr((string)$item, 0, 120));
            if ($s !== '') {
                $arr[] = $s;
            }
        }
        $cleanState[$cleanKey] = array_values(array_unique($arr));
    } else {
        $cleanState[$cleanKey] = trim(substr((string)$v, 0, 200));
    }
}

$ok = saveUserPageFilterPreference($link, (int)USER_ID, $pageKey, $cleanState);
echo json_encode(['ok' => $ok]);
