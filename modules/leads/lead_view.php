<?php
require_once __DIR__ . '/../../php_scripts/auth.php';
requirePermission('manage_leads');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require __DIR__ . '/lead_editor.php';
    return;
}
$mode = $_GET['mode'] ?? '';
$sheet = $mode === 'sales' || ($mode !== 'login' && can('view_sales_leads')) ? 'sales_leads.php' : 'lead_sheet.php';
$id = max(0, (int)($_GET['id'] ?? 0));
header('Location: ' . url('modules/leads/' . $sheet . '?editor=' . ($id ?: 'new') . '&editor_mode=' . ($mode === 'sales' || $mode === 'login' ? $mode : 'auto')));
exit;
