<?php
require_once __DIR__ . '/../../../php_scripts/auth.php';
require_once __DIR__ . '/../lead_common.php';
api_init();

header('Content-Type: application/json; charset=utf-8');

requireAnyPermission(['view_sales_leads', 'view_login_sheet', 'manage_leads']);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'message' => 'Method not allowed.']);
    exit;
}

$rawInput = file_get_contents('php://input');
$payload = json_decode($rawInput ?: '{}', true);
if (!is_array($payload)) {
    $payload = [];
}

$csrf = $_POST['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($payload['csrf_token'] ?? '');
if (!verifyCsrfToken($csrf)) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'message' => 'Invalid session token.']);
    exit;
}

ensureLeadModuleSchema($link);
ensureLeadFilterPreferenceSchema($link);

$pageKey = trim((string)($_POST['page_key'] ?? $payload['page_key'] ?? ''));
if (in_array($pageKey, ['lead_sheet_cols_login', 'lead_sheet_cols_sales'], true)) {
    $rawState = $_POST['state_json'] ?? $payload['state_json'] ?? $payload['state'] ?? [];
    if (is_string($rawState)) {
        $decodedState = json_decode($rawState, true);
        $rawState = is_array($decodedState) ? $decodedState : [];
    }
    $hiddenCols = [];
    if (is_array($rawState) && isset($rawState['hidden_cols']) && is_array($rawState['hidden_cols'])) {
        foreach ($rawState['hidden_cols'] as $colKey) {
            $ck = preg_replace('/[^a-zA-Z0-9_]/', '', (string)$colKey);
            if ($ck !== '') {
                $hiddenCols[] = $ck;
            }
        }
        $hiddenCols = array_values(array_unique($hiddenCols));
    }
    $saved = saveUserPageFilterPreference($link, USER_ID, $pageKey, ['hidden_cols' => $hiddenCols]);
    echo json_encode([
        'ok' => $saved,
        'message' => $saved ? 'Saved' : 'Unable to save column preferences.',
    ]);
    exit;
}

if (in_array($pageKey, ['lead_sheet_filters_login', 'lead_sheet_filters_sales'], true)) {
    $rawState = $_POST['state_json'] ?? $payload['state_json'] ?? $payload['state'] ?? [];
    if (is_string($rawState)) {
        $decodedState = json_decode($rawState, true);
        $rawState = is_array($decodedState) ? $decodedState : [];
    }
    $sanitizeList = static function ($values, bool $numeric = false): array {
        $items = is_array($values) ? $values : [];
        $clean = [];
        foreach ($items as $value) {
            $item = trim(substr((string)$value, 0, 120));
            if ($numeric && !ctype_digit($item)) continue;
            if ($item !== '') $clean[] = $item;
        }
        return array_values(array_unique($clean));
    };
    $allowedRanges = ['all', 'today', 'yesterday', 'this_month', 'last_month', 'last7', 'last30', 'custom'];
    $range = strtolower(trim((string)($rawState['range'] ?? 'this_month')));
    $state = [
        'tab' => trim(substr((string)($rawState['tab'] ?? ''), 0, 50)),
        'range' => in_array($range, $allowedRanges, true) ? $range : 'this_month',
        'from' => trim(substr((string)($rawState['from'] ?? ''), 0, 10)),
        'to' => trim(substr((string)($rawState['to'] ?? ''), 0, 10)),
        'bank' => $sanitizeList($rawState['bank'] ?? []),
        'status' => $sanitizeList($rawState['status'] ?? []),
        'officer_id' => $sanitizeList($rawState['officer_id'] ?? [], true),
        'team_id' => $sanitizeList($rawState['team_id'] ?? [], true),
        'connector_id' => $sanitizeList($rawState['connector_id'] ?? [], true),
        'loan_type' => $sanitizeList($rawState['loan_type'] ?? []),
        'q' => trim(substr((string)($rawState['q'] ?? ''), 0, 200)),
    ];
    $saved = saveUserPageFilterPreference($link, USER_ID, $pageKey, $state);
    echo json_encode(['ok' => $saved, 'message' => $saved ? 'Saved' : 'Unable to save filter preferences.']);
    exit;
}

if (!can('manage_leads')) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'message' => 'Access denied.']);
    exit;
}

$sanitizeScalar = static function ($value): string {
    return trim(substr((string)$value, 0, 120));
};

$columnFilters = [];
if (isset($payload['columnFilters']) && is_array($payload['columnFilters'])) {
    foreach ($payload['columnFilters'] as $key => $value) {
        $columnFilters[(string)$key] = trim(substr((string)$value, 0, 200));
    }
}

$state = [
    'quickStatus' => $sanitizeScalar($payload['quickStatus'] ?? 'PIPELINE'),
    'loginMonth' => $sanitizeScalar($payload['loginMonth'] ?? 'current_previous'),
    'followupMonth' => $sanitizeScalar($payload['followupMonth'] ?? ''),
    'quickLoginMode' => $sanitizeScalar($payload['quickLoginMode'] ?? ''),
    'quickAssigned' => $sanitizeScalar($payload['quickAssigned'] ?? ''),
    'quickLoanType' => trim(substr((string)($payload['quickLoanType'] ?? ''), 0, 180)),
    'globalSearch' => trim(substr((string)($payload['globalSearch'] ?? ''), 0, 200)),
    'perPage' => (int)($payload['perPage'] ?? 12),
    'page' => (int)($payload['page'] ?? 1),
    'columnFilters' => $columnFilters,
];

$saved = saveUserPageFilterPreference($link, USER_ID, 'lead_list', $state);

echo json_encode([
    'ok' => $saved,
    'message' => $saved ? 'Saved' : 'Unable to save filter state.',
]);
