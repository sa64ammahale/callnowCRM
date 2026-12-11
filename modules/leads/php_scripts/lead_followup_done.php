<?php
require_once __DIR__ . '/../../../php_scripts/auth.php';
require_once __DIR__ . '/../lead_common.php';
api_init();
requirePermission('manage_leads');
ensureLeadModuleSchema($link);
$actorId = USER_ID;

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    api_error('Invalid request', 405);
}
if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
    api_error('Invalid session token', 403);
}

$id = (int)($_POST['id'] ?? 0);
$contextLeadId = (int)($_POST['lead_id'] ?? 0);
if ($id <= 0) {
    api_error('Follow-up id required', 422);
}

$stmt = mysqli_prepare($link, "SELECT f.id, f.lead_id, f.client_contact_id, l.assigned_to, l.team_id FROM " . tn('TBL_LEAD_FOLLOWUPS') . " f LEFT JOIN " . tn('TBL_LEADS') . " l ON l.lead_id = f.lead_id WHERE f.id = ? LIMIT 1");
mysqli_stmt_bind_param($stmt, 'i', $id);
mysqli_stmt_execute($stmt);
$fRow = mysqli_stmt_get_result($stmt)->fetch_assoc();
mysqli_stmt_close($stmt);
if (!$fRow) {
    api_error('Follow-up not found', 404);
}
$leadId = (int)($fRow['lead_id'] ?? 0);
if ($leadId <= 0 && $contextLeadId > 0) {
    $lStmt = mysqli_prepare($link, "SELECT lead_id, cust_id, assigned_to, team_id FROM " . tn('TBL_LEADS') . " WHERE lead_id = ? LIMIT 1");
    if ($lStmt) {
        mysqli_stmt_bind_param($lStmt, 'i', $contextLeadId);
        mysqli_stmt_execute($lStmt);
        $ctxLead = mysqli_stmt_get_result($lStmt)->fetch_assoc();
        mysqli_stmt_close($lStmt);
        if ($ctxLead && (int)($ctxLead['cust_id'] ?? 0) > 0 && (int)$ctxLead['cust_id'] === (int)($fRow['client_contact_id'] ?? 0)) {
            $leadId = (int)$ctxLead['lead_id'];
            $fRow['assigned_to'] = $ctxLead['assigned_to'];
            $fRow['team_id'] = $ctxLead['team_id'];
        }
    }
}
if ($leadId <= 0 || !canEditLead(['assigned_to' => $fRow['assigned_to'], 'team_id' => $fRow['team_id']])) {
    api_error('This lead is not in your tray', 403);
}

$upd = mysqli_prepare($link, "UPDATE " . tn('TBL_LEAD_FOLLOWUPS') . " SET status = 'DONE', completed_at = NOW(), completed_by = ? WHERE id = ?");
mysqli_stmt_bind_param($upd, 'ii', $actorId, $id);
mysqli_stmt_execute($upd);
mysqli_stmt_close($upd);

$cntStmt = mysqli_prepare($link, "SELECT COUNT(*) FROM " . tn('TBL_LEAD_FOLLOWUPS') . " WHERE lead_id = ? AND status = 'DONE'");
mysqli_stmt_bind_param($cntStmt, 'i', $leadId);
mysqli_stmt_execute($cntStmt);
$doneCount = (int)mysqli_fetch_row(mysqli_stmt_get_result($cntStmt))[0];
mysqli_stmt_close($cntStmt);

$leadUpd = mysqli_prepare($link, "UPDATE " . tn('TBL_LEADS') . " SET followup_count = ?, next_followup_at = (SELECT MIN(followup_at) FROM " . tn('TBL_LEAD_FOLLOWUPS') . " WHERE lead_id = ? AND status = 'OPEN'), last_contacted_at = NOW(), updated_at = NOW() WHERE lead_id = ?");
mysqli_stmt_bind_param($leadUpd, 'iii', $doneCount, $leadId, $leadId);
mysqli_stmt_execute($leadUpd);
mysqli_stmt_close($leadUpd);

logActivity($link, USER_ID, 'UPDATE', "Completed follow-up #$id on lead #{$leadId}", (string)$leadId, tn('TBL_LEADS'));
api_send_json(['success' => true, 'message' => 'Follow-up marked done']);
