<?php
require_once __DIR__ . '/../../php_scripts/auth.php';
requirePermission('view_sales_leads');
$sheetMode = 'sales';
require __DIR__ . '/lead_sheet.php';
