<?php
require_once __DIR__ . '/../../php_scripts/auth.php';
require_once __DIR__ . '/lead_common.php';
logBackOfficeLeadAccess($link, 'Lead Pipeline');

$board = strtolower(trim((string)($_GET['board'] ?? '')));
$targetPath = $board === 'sales'
    ? 'modules/leads/sales_leads.php'
    : 'modules/leads/lead_sheet.php';

$allowedKeys = ['range', 'from', 'to', 'bank', 'status', 'officer_id', 'team_id', 'loan_type', 'q'];
$params = ['view' => 'kanban'];
foreach ($allowedKeys as $key) {
    if (isset($_GET[$key]) && $_GET[$key] !== '' && $_GET[$key] !== []) {
        $params[$key] = $_GET[$key];
    }
}

$targetUrl = url($targetPath) . '?' . http_build_query($params);
header('Location: ' . $targetUrl, true, 302);
exit;
