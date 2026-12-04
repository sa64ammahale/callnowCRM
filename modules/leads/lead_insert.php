<?php
require_once __DIR__ . '/../../php_scripts/auth.php';
require_once __DIR__ . '/../../php_scripts/team_auth.php';
require_once __DIR__ . '/lead_common.php';

requirePermission('manage_leads');

ensureLeadModuleSchema($link);
mysqli_set_charset($link, 'utf8mb4');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    header('Location: ' . url('modules/leads/lead_view.php'));
    exit;
}

if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
    $_SESSION['success_message'] = 'Invalid session token.';
    $_SESSION['flash_class'] = 'danger';
    header('Location: ' . url('modules/leads/lead_view.php'));
    exit;
}

$postPayload = $_POST;
if (!canEditLeadAssignment(true)) {
    $postPayload['assigned_to'] = (int)USER_ID;
} elseif (!canAssignLeadToUserId($link, (int)($postPayload['assigned_to'] ?? 0), true)) {
    $_SESSION['success_message'] = 'You do not have permission to assign this lead to the selected employee.';
    $_SESSION['flash_class'] = 'danger';
    header('Location: ' . url('modules/leads/lead_view.php'));
    exit;
}

$actorRole = defined('USER_ROLE') ? (string)USER_ROLE : 'Officer';
$res = createLeadFromPayload($link, $postPayload, (int)USER_ID, $actorRole);

if (!empty($res['ok']) && !empty($res['lead_id'])) {
    $_SESSION['success_message'] = 'Lead created successfully.';
    $_SESSION['flash_class'] = 'success';
    header('Location: ' . url('modules/leads/lead_view.php?id=' . (int)$res['lead_id']));
    exit;
}

$_SESSION['success_message'] = (string)($res['message'] ?? 'Failed to create lead.');
$_SESSION['flash_class'] = 'danger';
if (!empty($res['existing_lead_id'])) {
    header('Location: ' . url('modules/leads/lead_view.php?id=' . (int)$res['existing_lead_id']));
    exit;
}
header('Location: ' . url('modules/leads/lead_view.php'));
exit;
