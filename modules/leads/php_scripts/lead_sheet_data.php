<?php
require_once __DIR__ . '/../../../php_scripts/auth.php';
require_once __DIR__ . '/../lead_common.php';
require_once __DIR__ . '/../lead_sheet_service.php';

api_init();
requireAnyPermission(['view_sales_leads', 'view_login_sheet', 'manage_leads']);
$mode = strtolower(trim((string)($_GET['mode'] ?? 'all')));
if (!in_array($mode, ['sales', 'login', 'all'], true)) {
    $mode = 'all';
}
if ($mode === 'sales' && !can('view_sales_leads')) {
    api_error('Access denied: you do not have permission to view sales leads.', 403);
}
if ($mode === 'login' && !can('view_login_sheet')) {
    api_error('Access denied: you do not have permission to view login sheet.', 403);
}
ensureLeadModuleSchema($link);

$draw = (int)($_GET['draw'] ?? 1);
$start = max(0, (int)($_GET['start'] ?? 0));
$length = (int)($_GET['length'] ?? 25);
if ($length === 0) {
    $length = 25;
}

$search = '';
if (isset($_GET['search']) && is_array($_GET['search']) && trim((string)($_GET['search']['value'] ?? '')) !== '') {
    $search = trim((string)$_GET['search']['value']);
} elseif (isset($_GET['q'])) {
    $search = trim((string)$_GET['q']);
}

$systemOrderKeyMap = [
    'login_date' => 'login_date',
    'customer_name' => 'customer_name',
    'mobile' => 'mobile',
    'company_name' => 'company_name',
    'net_salary' => 'net_salary',
    'salary_account' => 'salary_account',
    'loan_amount' => 'loan_amount',
    'loan_tenure' => 'loan_tenure',
    'promo_code' => 'promo_code',
    'tsa' => 'tsa_display',
    'login_bank_name' => 'bank_name',
    'status' => 'status_label',
    'login_mode' => 'login_mode',
    'loan_type' => 'loan_type',
    'loan_app_no' => 'loan_app_no',
    'login_location' => 'login_location',
    'bank_rm_name' => 'bank_rm_name',
    'bt_details' => 'updated_at',
    'remarks' => 'updated_at',
    'dsa_name' => 'dsa_name',
    'other_info' => 'updated_at',
];

$configuredSheetCols = function_exists('getLeadConfiguredColumns')
    ? getLeadConfiguredColumns($link, ['is_active' => 1, 'show_in_sheet' => 1])
    : [];

$columnOrderMap = [];
if (!empty($configuredSheetCols)) {
    foreach (array_values($configuredSheetCols) as $idx => $colCfg) {
        $ck = (string)($colCfg['column_key'] ?? '');
        $columnOrderMap[$idx] = $systemOrderKeyMap[$ck] ?? 'updated_at';
    }
} else {
    $columnOrderMap = array_values($systemOrderKeyMap);
}

$orderColIdx = (int)($_GET['order'][0]['column'] ?? 0);
$orderDir = strtoupper(trim((string)($_GET['order'][0]['dir'] ?? 'DESC'))) === 'ASC' ? 'ASC' : 'DESC';
$orderCol = $columnOrderMap[$orderColIdx] ?? 'updated_at';
if (!isset($_GET['order'][0]['column'])) {
    $orderCol = 'updated_at';
    $orderDir = 'DESC';
}

$dataset = fetchLeadSheetDataset($link, [
    'mode' => $mode,
    'tab' => (string)($_GET['tab'] ?? 'all'),
    'search' => $search,
    'range' => (string)($_GET['range'] ?? 'this_month'),
    'from' => (string)($_GET['from'] ?? ''),
    'to' => (string)($_GET['to'] ?? ''),
    'bank' => $_GET['bank'] ?? $_POST['bank'] ?? '',
    'status' => $_GET['status'] ?? $_POST['status'] ?? '',
    'assigned_to' => $_GET['assigned_to'] ?? $_POST['assigned_to'] ?? $_GET['officer_id'] ?? $_POST['officer_id'] ?? '',
    'team_id' => $_GET['team_id'] ?? $_POST['team_id'] ?? '',
    'connector_id' => $_GET['connector_id'] ?? $_POST['connector_id'] ?? '',
    'loan_type' => $_GET['loan_type'] ?? $_POST['loan_type'] ?? '',
    'start' => $start,
    'length' => $length,
    'order_col' => $orderCol,
    'order_dir' => $orderDir,
]);

$canViewPhone = canViewFullPhone();
$canBackOfficeQueue = isSuperAdmin() || isAdmin() || isManager() || can('back_office_queue');

$data = [];
foreach ($dataset['rows'] as $row) {
    $rawMobile = (string)($row['mobile'] ?? '');
    $maskedMobile = $rawMobile !== '' ? mask_phone($rawMobile) : 'N/A';
    $row['can_view_phone'] = $canViewPhone;
    $row['mobile_display'] = $canViewPhone ? ($rawMobile !== '' ? $rawMobile : 'N/A') : $maskedMobile;
    if (!$canViewPhone) {
        $row['mobile'] = $maskedMobile;
    }
    $row['can_edit'] = canEditLead($row);
    $row['can_back_office_queue'] = $canBackOfficeQueue;
    $row['can_override_final'] = canChangeFinalLeadStatus(null, $row);
    $row['can_rework_rejected'] = isRejectedLead($row) && $row['can_override_final'];
    $row['lead_table'] = tn('TBL_LEADS');
    $data[] = $row;
}

api_send_json([
    'draw' => $draw,
    'recordsTotal' => $dataset['recordsTotal'],
    'recordsFiltered' => $dataset['recordsFiltered'],
    'tabCounts' => $dataset['tabCounts'],
    'kpiSummary' => $dataset['kpiSummary'],
    'data' => $data,
]);
