<?php
require_once __DIR__ . '/../../../php_scripts/auth.php';
require_once __DIR__ . '/../lead_common.php';

header('Content-Type: application/json; charset=utf-8');

api_init();
if (!canDeleteLeadsByRole()) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'message' => 'Only Supervisor, Back Office, and above can delete leads.']);
    exit;
}
if (function_exists('ensureActivityActorNameColumn')) {
    ensureActivityActorNameColumn($link);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'message' => 'Method not allowed.']);
    exit;
}

if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'message' => 'Invalid session token.']);
    exit;
}

$leadId = (int)($_POST['lead_id'] ?? 0);
if ($leadId <= 0) {
    echo json_encode(['ok' => false, 'message' => 'Invalid lead ID.']);
    exit;
}

$stmt = mysqli_prepare($link, "SELECT lead_id, NAME, assigned_to, team_id, created_by, created_at, lead_stage_new, login_case_status FROM " . tn('TBL_LEADS') . " WHERE lead_id = ? LIMIT 1");
mysqli_stmt_bind_param($stmt, 'i', $leadId);
mysqli_stmt_execute($stmt);
$lead = mysqli_stmt_get_result($stmt)->fetch_assoc();
mysqli_stmt_close($stmt);

if (!$lead) {
    echo json_encode(['ok' => false, 'message' => 'Lead not found.']);
    exit;
}

$createdAtTs = !empty($lead['created_at']) ? strtotime($lead['created_at']) : 0;
if ($createdAtTs > 0 && (time() - $createdAtTs) < (3 * 86400)) {
    $canDeleteAfter = date('d M Y, h:i A', $createdAtTs + (3 * 86400));
    http_response_code(403);
    echo json_encode([
        'ok' => false,
        'message' => "Leads cannot be deleted within 3 days of creation. This lead was added on " . date('d M Y', $createdAtTs) . " and can only be deleted after {$canDeleteAfter}."
    ]);
    exit;
}

if (!canViewLead($link, $lead)) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'message' => 'Access denied.']);
    exit;
}

mysqli_begin_transaction($link);
try {
    foreach (['TBL_LEAD_NOTES', 'TBL_LEAD_FOLLOWUPS', 'TBL_LEAD_ASSIGNMENTS'] as $table) {
        $stmt = mysqli_prepare($link, 'DELETE FROM ' . tn($table) . ' WHERE lead_id = ?');
        mysqli_stmt_bind_param($stmt, 'i', $leadId);
        if (!mysqli_stmt_execute($stmt)) throw new RuntimeException('Unable to remove lead history');
        mysqli_stmt_close($stmt);
    }
    $stmt = mysqli_prepare($link, 'UPDATE ' . tn('TBL_LEADS') . ' SET parent_lead_id = NULL WHERE parent_lead_id = ?');
    mysqli_stmt_bind_param($stmt, 'i', $leadId);
    if (!mysqli_stmt_execute($stmt)) throw new RuntimeException('Unable to detach bank leads');
    mysqli_stmt_close($stmt);
    $stmt = mysqli_prepare($link, 'DELETE FROM ' . tn('TBL_LEADS') . ' WHERE lead_id = ?');
    mysqli_stmt_bind_param($stmt, 'i', $leadId);
    if (!mysqli_stmt_execute($stmt)) throw new RuntimeException('Unable to delete lead');
    mysqli_stmt_close($stmt);
    $customerName = trim((string)($lead['NAME'] ?? ''));
    $actorName = function_exists('resolveActivityActorName') ? resolveActivityActorName($link, (int)USER_ID) : '';
    $actorRole = defined('USER_ROLE') ? (string)USER_ROLE : '';
    $stage = trim((string)($lead['lead_stage_new'] ?? ''));
    $case = trim((string)($lead['login_case_status'] ?? ''));
    $logText = 'Deleted lead #' . $leadId;
    if ($customerName !== '') {
        $logText .= ' (' . $customerName . ')';
    }
    if ($stage !== '' || $case !== '') {
        $logText .= ' at ' . ($stage !== '' ? $stage : 'sales') . ($case !== '' ? '/' . $case : '');
    }
    if ($actorName !== '') {
        $logText .= ' by ' . $actorName . ($actorRole !== '' ? ' (' . $actorRole . ')' : '');
    }
    logActivity($link, USER_ID, 'DELETE', $logText, (string)$leadId, tn('TBL_LEADS'));
    mysqli_commit($link);
    $ok = true;
} catch (Throwable $e) {
    mysqli_rollback($link);
    api_error('Delete failed', 500);
}

echo json_encode(['ok' => (bool)$ok, 'message' => $ok ? 'Lead deleted successfully.' : 'Delete failed.']);
