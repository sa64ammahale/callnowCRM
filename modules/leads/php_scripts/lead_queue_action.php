<?php
require_once __DIR__ . '/../../../php_scripts/auth.php';
require_once __DIR__ . '/../lead_common.php';

api_init();
requirePermission('manage_leads');
ensureLeadModuleSchema($link);

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    api_error('Method not allowed', 405);
}

$input = $_POST;
if (empty($input)) {
    $raw = file_get_contents('php://input');
    if (is_string($raw) && trim($raw) !== '') {
        $decoded = json_decode($raw, true);
        if (is_array($decoded)) {
            $input = $decoded;
        }
    }
}

$csrfToken = (string)($input['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
if (!verifyCsrfToken($csrfToken)) {
    api_error('Invalid session token', 403);
}

$leadId = (int)($input['lead_id'] ?? 0);
$action = trim((string)($input['action'] ?? ''));

if ($leadId <= 0 || $action === '') {
    api_error('Lead ID and action are required.', 400);
}

$lead = fetchLeadRecordById($link, $leadId);
if (!$lead || !canViewLead($link, $lead)) {
    api_error('Lead not found or access denied.', 404);
}
if (!canEditLead($lead)) {
    api_error('This lead is not in your accessible tray.', 403);
}

$actorId = (int)USER_ID;
$actorRole = defined('USER_ROLE') ? (string)USER_ROLE : '';

$requireBackOfficeQueue = static function (): void {
    if (!isSuperAdmin() && !isAdmin() && !isManager() && !can('back_office_queue')) {
        api_error('You do not have permission to perform Back Office queue actions.', 403);
    }
};

switch ($action) {
    case 'update_sales_stage':
        $newStage = (string)($input['lead_stage_new'] ?? $input['stage'] ?? '');
        $note = (string)($input['note'] ?? '');
        $res = updateLeadSalesStage($link, $leadId, $newStage, $actorId, $actorRole, $note);
        break;

    case 'push_to_login_queue':
        $note = (string)($input['note'] ?? '');
        $res = pushLeadToLoginQueue($link, $leadId, $actorId, $actorRole, $note);
        break;

    case 'back_office_rework':
        if (!isRejectedLead($lead) || !canChangeFinalLeadStatus($actorRole, $lead)) {
            $requireBackOfficeQueue();
        }
        $reason = (string)($input['rework_reason'] ?? '');
        $res = sendLeadToRework($link, $leadId, $actorId, $actorRole, $reason);
        break;

    case 'back_office_push_login':
        $requireBackOfficeQueue();
        $res = pushLeadToBankLogin($link, $leadId, $actorId, $actorRole, [
            'login_bank_name' => $input['login_bank_name'] ?? '',
            'loan_app_no' => $input['loan_app_no'] ?? '',
            'bank_rm_name' => $input['bank_rm_name'] ?? '',
            'login_mode' => $input['login_mode'] ?? '',
        ]);
        break;

    case 'update_case_status':
        $requireBackOfficeQueue();
        $newCaseStatus = (string)($input['login_case_status'] ?? $input['case_status'] ?? '');
        $res = updateLeadCaseStatus($link, $leadId, $newCaseStatus, $actorId, $actorRole, [
            'rework_reason' => $input['rework_reason'] ?? '',
            'note' => $input['note'] ?? '',
        ]);
        break;

    default:
        api_error('Unsupported workflow action.', 400);
}

if (!($res['ok'] ?? false)) {
    api_error((string)($res['message'] ?? 'Workflow action failed.'), (int)($res['code'] ?? 400));
}

api_send_json(array_merge(['success' => true], $res));
