<?php
require_once __DIR__ . '/../../../php_scripts/auth.php';
require_once __DIR__ . '/../lead_common.php';
require_once __DIR__ . '/../lead_sheet_service.php';

api_init();
requirePermission('manage_leads');
ensureLeadModuleSchema($link);

$draw = (int)($_GET['draw'] ?? 1);
$start = max(0, (int)($_GET['start'] ?? 0));
$length = (int)($_GET['length'] ?? 25);
if ($length === 0) {
    $length = 25;
}

$search = '';
if (isset($_GET['search']['value'])) {
    $search = trim((string)$_GET['search']['value']);
} elseif (isset($_GET['q'])) {
    $search = trim((string)$_GET['q']);
}

$columnOrderMap = [
    0 => 'login_date',
    1 => 'customer_name',
    2 => 'mobile',
    3 => 'company_name',
    4 => 'net_salary',
    5 => 'salary_account',
    6 => 'loan_amount',
    7 => 'loan_tenure',
    8 => 'promo_code',
    9 => 'tsa_display',
    10 => 'bank_name',
    11 => 'status_label',
    12 => 'login_mode',
    13 => 'loan_type',
    14 => 'loan_app_no',
    15 => 'login_location',
    16 => 'bank_rm_name',
    17 => 'updated_at',
    18 => 'updated_at',
    19 => 'dsa_name',
    20 => 'updated_at',
];

$orderColIdx = (int)($_GET['order'][0]['column'] ?? 0);
$orderDir = strtoupper(trim((string)($_GET['order'][0]['dir'] ?? 'DESC'))) === 'ASC' ? 'ASC' : 'DESC';
$orderCol = $columnOrderMap[$orderColIdx] ?? 'updated_at';
if (!isset($_GET['order'][0]['column'])) {
    $orderCol = 'updated_at';
    $orderDir = 'DESC';
}

$dataset = fetchLeadSheetDataset($link, [
    'tab' => (string)($_GET['tab'] ?? 'all'),
    'search' => $search,
    'range' => (string)($_GET['range'] ?? 'all'),
    'from' => (string)($_GET['from'] ?? ''),
    'to' => (string)($_GET['to'] ?? ''),
    'bank' => (string)($_GET['bank'] ?? ''),
    'status' => (string)($_GET['status'] ?? ''),
    'assigned_to' => (int)($_GET['assigned_to'] ?? 0),
    'team_id' => (int)($_GET['team_id'] ?? 0),
    'loan_type' => (string)($_GET['loan_type'] ?? ''),
    'start' => $start,
    'length' => $length,
    'order_col' => $orderCol,
    'order_dir' => $orderDir,
]);

$canViewPhone = canViewFullPhone();
$canBackOfficeQueue = isSuperAdmin() || isAdmin() || isManager() || can('back_office_queue');
$canOverrideFinal = canChangeFinalLeadStatus();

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
    $row['can_override_final'] = $canOverrideFinal;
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
