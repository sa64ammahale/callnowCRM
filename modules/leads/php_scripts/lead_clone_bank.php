<?php
require_once __DIR__ . '/../../../php_scripts/auth.php';
require_once __DIR__ . '/../lead_common.php';
api_init();
requirePermission('manage_leads');
ensureLeadModuleSchema($link);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    api_error('Invalid request', 405);
}
if (!verifyCsrfToken($_POST['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '')) {
    api_error('Invalid session token', 403);
}

$leadId = (int)($_POST['lead_id'] ?? 0);
$lead = fetchLeadRecordById($link, $leadId);
if (!$lead || !canViewLead($link, $lead)) {
    api_error('Lead not found or access denied', 404);
}
if (!canEditLead($lead)) {
    api_error('This lead is not in your tray', 403);
}

$actorId = (int)USER_ID;
$actorRole = defined('USER_ROLE') ? (string)USER_ROLE : '';
$overrides = [
    'login_bank_name' => $_POST['login_bank_name'] ?? '',
    'loan_app_no' => $_POST['loan_app_no'] ?? '',
    'bank_rm_name' => $_POST['bank_rm_name'] ?? '',
    'dsa_name' => $_POST['dsa_name'] ?? '',
    'login_mode' => $_POST['login_mode'] ?? '',
    'remarks' => $_POST['remarks'] ?? '',
];

foreach (leadCloneSupplementalFields() as $key => $label) {
    $overrides[$key] = trim((string)($_POST[$key] ?? ''));
}

$res = cloneLeadToBank($link, $leadId, $actorId, $actorRole, $overrides);
if (!($res['ok'] ?? false)) {
    api_error((string)($res['message'] ?? 'Failed to clone lead for another bank'), (int)($res['code'] ?? 500));
}

api_send_json([
    'success' => true,
    'new_lead_id' => $res['new_lead_id'],
    'parent_lead_id' => $res['parent_lead_id'],
    'message' => $res['message'],
]);
