<?php
require_once __DIR__ . '/../../../php_scripts/auth.php';
require_once __DIR__ . '/../lead_common.php';
require_once __DIR__ . '/../lead_sheet_service.php';

requirePermission('export_data');
requireAnyPermission(['view_sales_leads', 'view_login_sheet', 'manage_leads']);

$input = array_merge($_POST, $_GET);

$mode = strtolower(trim((string)($input['mode'] ?? 'all')));
if (!in_array($mode, ['sales', 'login', 'all'], true)) {
    $mode = 'all';
}
if ($mode === 'sales' && !can('view_sales_leads')) {
    if (!headers_sent()) {
        http_response_code(403);
    }
    echo 'Access denied: you do not have permission to view sales leads.';
    return;
}
if ($mode === 'login' && !can('view_login_sheet')) {
    if (!headers_sent()) {
        http_response_code(403);
    }
    echo 'Access denied: you do not have permission to view login sheet.';
    return;
}

ensureLeadModuleSchema($link);

$search = '';
if (isset($input['search']) && is_array($input['search']) && trim((string)($input['search']['value'] ?? '')) !== '') {
    $search = trim((string)$input['search']['value']);
} elseif (isset($input['search']) && is_string($input['search']) && trim($input['search']) !== '') {
    $search = trim($input['search']);
} elseif (isset($input['q'])) {
    $search = trim((string)$input['q']);
}

$orderCol = trim((string)($input['order_col'] ?? 'updated_at'));
$orderDir = strtoupper(trim((string)($input['order_dir'] ?? 'DESC'))) === 'ASC' ? 'ASC' : 'DESC';

$dataset = fetchLeadSheetDataset($link, [
    'mode' => $mode,
    'tab' => (string)($input['tab'] ?? 'all'),
    'search' => $search,
    'range' => (string)($input['range'] ?? 'this_month'),
    'from' => (string)($input['from'] ?? ''),
    'to' => (string)($input['to'] ?? ''),
    'bank' => $input['bank'] ?? '',
    'status' => $input['status'] ?? '',
    'assigned_to' => $input['assigned_to'] ?? $input['officer_id'] ?? '',
    'team_id' => $input['team_id'] ?? '',
    'connector_id' => $input['connector_id'] ?? '',
    'loan_type' => $input['loan_type'] ?? '',
    'include_loan_amount_numeric' => true,
    'start' => 0,
    'length' => -1,
    'order_col' => $orderCol,
    'order_dir' => $orderDir,
]);

$rawHidden = $input['hidden_cols'] ?? [];
$hiddenCols = [];
if (is_array($rawHidden)) {
    foreach ($rawHidden as $hc) {
        $hc = trim((string)$hc);
        if ($hc !== '') {
            $hiddenCols[$hc] = true;
        }
    }
} elseif (is_string($rawHidden) && trim($rawHidden) !== '') {
    foreach (explode(',', $rawHidden) as $hc) {
        $hc = trim($hc);
        if ($hc !== '') {
            $hiddenCols[$hc] = true;
        }
    }
}

$configuredCols = function_exists('getLeadConfiguredColumns')
    ? getLeadConfiguredColumns($link, ['is_active' => 1, 'show_in_sheet' => 1])
    : [];

$exportCols = [];
if (!empty($configuredCols)) {
    foreach ($configuredCols as $colCfg) {
        $colKey = (string)($colCfg['column_key'] ?? '');
        if ($colKey === '' || isset($hiddenCols[$colKey])) {
            continue;
        }
        $exportCols[] = [
            'key' => $colKey,
            'label' => (string)($colCfg['display_label'] ?? $colKey),
            'is_system' => (int)($colCfg['is_system'] ?? 1),
        ];
    }
} else {
    $fallbackCols = [
        'login_date' => 'Date',
        'customer_name' => 'Customer Name',
        'mobile' => 'Mobile',
        'company_name' => 'Company',
        'net_salary' => 'Net Salary',
        'salary_account' => 'Salary Account',
        'loan_amount' => 'Loan Amount',
        'loan_tenure' => 'Tenure',
        'promo_code' => 'Promo Code',
        'tsa' => 'TSA',
        'login_bank_name' => 'Bank',
        'status' => 'Status',
        'login_mode' => 'Login Mode',
        'loan_type' => 'Loan Type',
        'loan_app_no' => 'App No',
        'login_location' => 'Location',
        'bank_rm_name' => 'Bank RM',
        'bt_details' => 'BT Details',
        'remarks' => 'Remarks',
        'dsa_name' => 'DSA',
        'other_info' => 'Other Info',
    ];
    foreach ($fallbackCols as $k => $lbl) {
        if (!isset($hiddenCols[$k])) {
            $exportCols[] = ['key' => $k, 'label' => $lbl, 'is_system' => 1];
        }
    }
}

$canViewPhone = canViewFullPhone();
$rows = $dataset['rows'] ?? [];

$resolveCellValue = static function (array $row, array $col) use ($canViewPhone): string {
    $k = $col['key'];
    if ($col['is_system'] === 0) {
        return (string)($row['custom_' . $k] ?? '');
    }
    if ($k === 'mobile') {
        $raw = (string)($row['mobile'] ?? '');
        if ($raw === '') {
            return '';
        }
        return $canViewPhone ? $raw : mask_phone($raw);
    }
    $fieldMap = [
        'tsa' => 'tsa_display',
        'login_bank_name' => 'bank_name',
        'status' => 'status_label',
        'login_date' => 'sheet_date',
        'loan_amount' => 'loan_amount_numeric',
    ];
    $targetKey = $fieldMap[$k] ?? $k;
    return (string)($row[$targetKey] ?? '');
};

$format = strtolower(trim((string)($input['format'] ?? 'xls')));
if (!in_array($format, ['xls', 'csv'], true)) {
    $format = 'xls';
}

if (function_exists('logActivity')) {
    logActivity($link, 'EXPORT', "Exported " . count($rows) . " lead rows ({$mode}, {$format})");
}

$filenameBase = 'leads_export_' . date('Ymd_His');

if ($format === 'csv') {
    if (!headers_sent()) {
        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="' . $filenameBase . '.csv"');
        header('Pragma: no-cache');
        header('Expires: 0');
    }
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, array_map(static fn (array $c): string => $c['label'], $exportCols));
    foreach ($rows as $row) {
        $line = [];
        foreach ($exportCols as $col) {
            $line[] = $resolveCellValue($row, $col);
        }
        fputcsv($out, $line);
    }
    fclose($out);
    return;
}

if (!headers_sent()) {
    header('Content-Type: application/vnd.ms-excel; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $filenameBase . '.xls"');
    header('Pragma: no-cache');
    header('Expires: 0');
}

echo '<html xmlns:x="urn:schemas-microsoft-com:office:excel"><head><meta charset="UTF-8"></head><body><table border="1">';
echo '<thead><tr>';
foreach ($exportCols as $col) {
    echo '<th>' . htmlspecialchars($col['label'], ENT_QUOTES, 'UTF-8') . '</th>';
}
echo '</tr></thead><tbody>';
foreach ($rows as $row) {
    echo '<tr>';
    foreach ($exportCols as $col) {
        $value = htmlspecialchars($resolveCellValue($row, $col), ENT_QUOTES, 'UTF-8');
        $numberAttribute = $col['is_system'] === 1 && $col['key'] === 'loan_amount' && $value !== ''
            ? ' x:num="' . $value . '"'
            : '';
        echo '<td' . $numberAttribute . '>' . $value . '</td>';
    }
    echo '</tr>';
}
echo '</tbody></table></body></html>';
