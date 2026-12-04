<?php
require_once __DIR__ . '/../../php_scripts/auth.php';
requirePermission('manage_leads');
require_once __DIR__ . '/lead_common.php';
logBackOfficeLeadAccess($link, 'Lead List');

$forwardParams = [];
foreach (['q', 'range', 'from', 'to'] as $param) {
    if (isset($_GET[$param]) && trim((string)$_GET[$param]) !== '') {
        $forwardParams[$param] = trim((string)$_GET[$param]);
    }
}

$target = url('modules/leads/lead_sheet.php');
if (!empty($forwardParams)) {
    $target .= '?' . http_build_query($forwardParams);
}

header('Location: ' . $target, true, 302);
exit;
