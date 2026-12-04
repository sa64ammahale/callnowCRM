<?php
require_once __DIR__ . '/../../../php_scripts/auth.php';
require_once __DIR__ . '/../lead_common.php';
require_once __DIR__ . '/../../../php_scripts/phone_helper.php';
api_init();

header('Content-Type: application/json; charset=utf-8');

requirePermission('manage_leads');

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

ensureLeadModuleSchema($link);
mysqli_set_charset($link, 'utf8mb4');

$page = max(1, (int)($_POST['page'] ?? 1));
$perPage = max(1, min(100, (int)($_POST['perPage'] ?? 12)));
$offset = ($page - 1) * $perPage;

$search = trim((string)($_POST['search'] ?? ''));
$quickStatus = strtoupper(trim((string)($_POST['quickStatus'] ?? 'PIPELINE')));
$salesStageFilter = strtoupper(trim((string)($_POST['salesStage'] ?? '')));
$caseStatusFilter = strtoupper(trim((string)($_POST['caseStatus'] ?? '')));
$loginMonth = trim((string)($_POST['loginMonth'] ?? 'current_previous'));
$followupMonth = trim((string)($_POST['followupMonth'] ?? ''));
$quickLoginMode = strtoupper(trim((string)($_POST['quickLoginMode'] ?? '')));
$quickAssigned = trim((string)($_POST['quickAssigned'] ?? ''));
$quickLoanType = trim((string)($_POST['quickLoanType'] ?? ''));
$quickRework = strtoupper(trim((string)($_POST['quickRework'] ?? '')));

$currentMonth = date('Y-m');
$previousMonth = date('Y-m', strtotime('first day of last month'));
$pipelineStatuses = ['LEAD', 'FOLLOWUP', 'INTERNAL_UNDERWRITING', 'LOGIN', 'BANK_UNDERWRITING', 'SANCTIONED', 'DISBURSED', 'REJECT'];
$allowedStatuses = leadStatusOptions();
$salesStages = leadSalesStageOptions();
$caseStatuses = loginCaseStatusOptions();
$allowedLoginModes = loginModeOptions();

$baseFrom = "
    FROM " . tn('TBL_LEADS') . " l
    LEFT JOIN " . tn('TBL_MAIN') . " m ON m.ID = l.cust_id
    LEFT JOIN " . tn('TBL_USERS') . " u ON u.ID = l.assigned_to
";

$conditions = [];
$accessCondition = getLeadAccessCondition($link, 'l');
if ($accessCondition !== null) {
    $conditions[] = $accessCondition;
}

$range = trim((string)($_POST['range'] ?? $_GET['range'] ?? 'this_month'));
$from = trim((string)($_POST['from'] ?? $_GET['from'] ?? ''));
$to = trim((string)($_POST['to'] ?? $_GET['to'] ?? ''));
$dateCfg = getLeadDateFilterConfig($range, $from, $to, 'l');
if (!empty($dateCfg['sql']) && $dateCfg['sql'] !== '1=1') {
    $conditions[] = $dateCfg['sql'];
}

$effectiveLoginMonthExpr = "COALESCE(DATE_FORMAT(l.login_date, '%Y-%m'), DATE_FORMAT(l.next_followup_at, '%Y-%m'), DATE_FORMAT(l.created_at, '%Y-%m'))";
$followupMonthExpr = "DATE_FORMAT(l.next_followup_at, '%Y-%m')";

$queryParams = [];
$queryTypes = '';

$buildMonthCondition = static function (string $expr, string $value, string $currentMonth, string $previousMonth, array &$params, string &$types): ?string {
    if ($value === '') {
        return null;
    }
    if ($value === 'current_previous') {
        $params[] = $currentMonth;
        $params[] = $previousMonth;
        $types .= 'ss';
        return "({$expr} = ? OR {$expr} = ?)";
    }
    if ($value === 'current') {
        $params[] = $currentMonth;
        $types .= 's';
        return "{$expr} = ?";
    }
    if ($value === 'previous') {
        $params[] = $previousMonth;
        $types .= 's';
        return "{$expr} = ?";
    }
    if (preg_match('/^\d{4}-\d{2}$/', $value)) {
        $params[] = $value;
        $types .= 's';
        return "{$expr} = ?";
    }
    return null;
};

if ($quickStatus === 'PIPELINE') {
    $conditions[] = "(l.lead_status_new IN ('" . implode("','", $pipelineStatuses) . "') OR l.lead_stage_new IS NOT NULL OR l.login_case_status IS NOT NULL)";
} elseif (str_starts_with($quickStatus, 'SALES:')) {
    $stageVal = substr($quickStatus, 6);
    if (in_array($stageVal, $salesStages, true)) {
        $conditions[] = "COALESCE(NULLIF(l.lead_stage_new, ''), 'NEW') = ?";
        $queryParams[] = $stageVal;
        $queryTypes .= 's';
    }
} elseif (str_starts_with($quickStatus, 'CASE:')) {
    $caseVal = substr($quickStatus, 5);
    if (in_array($caseVal, $caseStatuses, true)) {
        $conditions[] = "l.login_case_status = ?";
        $queryParams[] = $caseVal;
        $queryTypes .= 's';
    }
} elseif ($quickStatus !== '') {
    if (in_array($quickStatus, $salesStages, true) && in_array($quickStatus, $caseStatuses, true)) {
        $conditions[] = "(l.lead_stage_new = ? OR l.login_case_status = ? OR l.lead_status_new = ?)";
        $queryParams[] = $quickStatus;
        $queryParams[] = $quickStatus;
        $queryParams[] = $quickStatus;
        $queryTypes .= 'sss';
    } elseif (in_array($quickStatus, $salesStages, true)) {
        $legacyFallback = syncLegacyLeadStatus($quickStatus, null);
        $conditions[] = "(l.lead_stage_new = ? OR (l.lead_stage_new IS NULL AND l.lead_status_new = ?))";
        $queryParams[] = $quickStatus;
        $queryParams[] = $legacyFallback;
        $queryTypes .= 'ss';
    } elseif (in_array($quickStatus, $caseStatuses, true)) {
        $legacyFallback = syncLegacyLeadStatus('DOC_PICKUP', $quickStatus);
        $conditions[] = "(l.login_case_status = ? OR (l.login_case_status IS NULL AND l.lead_status_new = ?))";
        $queryParams[] = $quickStatus;
        $queryParams[] = $legacyFallback;
        $queryTypes .= 'ss';
    } elseif (in_array($quickStatus, $allowedStatuses, true)) {
        $conditions[] = "l.lead_status_new = ?";
        $queryParams[] = $quickStatus;
        $queryTypes .= 's';
    }
}

if ($salesStageFilter !== '' && in_array($salesStageFilter, $salesStages, true)) {
    $conditions[] = "COALESCE(NULLIF(l.lead_stage_new, ''), 'NEW') = ?";
    $queryParams[] = $salesStageFilter;
    $queryTypes .= 's';
}
if ($caseStatusFilter !== '' && in_array($caseStatusFilter, $caseStatuses, true)) {
    $conditions[] = "l.login_case_status = ?";
    $queryParams[] = $caseStatusFilter;
    $queryTypes .= 's';
}

$loginMonthCondition = $buildMonthCondition($effectiveLoginMonthExpr, $loginMonth, $currentMonth, $previousMonth, $queryParams, $queryTypes);
if ($loginMonthCondition) {
    $conditions[] = $loginMonthCondition;
}

$followupMonthCondition = $buildMonthCondition($followupMonthExpr, $followupMonth, $currentMonth, $previousMonth, $queryParams, $queryTypes);
if ($followupMonthCondition) {
    $conditions[] = $followupMonthCondition;
}

if ($quickLoginMode !== '' && in_array($quickLoginMode, $allowedLoginModes, true)) {
    $conditions[] = "l.login_mode = ?";
    $queryParams[] = $quickLoginMode;
    $queryTypes .= 's';
}
if ($quickAssigned !== '') {
    $conditions[] = "COALESCE(u.NAME, 'Unassigned') = ?";
    $queryParams[] = $quickAssigned;
    $queryTypes .= 's';
}
if ($quickLoanType !== '') {
    $conditions[] = "COALESCE(l.loan_type, '') = ?";
    $queryParams[] = $quickLoanType;
    $queryTypes .= 's';
}
if ($quickRework === 'YES') {
    $conditions[] = "(l.rework_flag = 1 OR l.login_case_status = 'REWORK')";
} elseif ($quickRework === 'INTERNAL') {
    $conditions[] = "l.rework_flag = 1 AND l.rework_stage = 'INTERNAL'";
} elseif ($quickRework === 'BANK') {
    $conditions[] = "l.rework_flag = 1 AND l.rework_stage = 'BANK'";
}

if ($search !== '') {
    $like = '%' . $search . '%';
    $conditions[] = "("
        . "COALESCE(m.MAINDATABASE_NAME, '') LIKE ?"
        . " OR COALESCE(m.MAINDATABASE_MOBILE, '') LIKE ?"
        . " OR COALESCE(m.MAINDATABASE_COMPANY, '') LIKE ?"
        . " OR COALESCE(l.loan_type, '') LIKE ?"
        . " OR COALESCE(l.loan_app_no, '') LIKE ?"
        . " OR COALESCE(l.promo_code, '') LIKE ?"
        . " OR COALESCE(u.NAME, '') LIKE ?"
        . " OR COALESCE(l.login_bank_name, '') LIKE ?"
        . " OR COALESCE(l.remarks, '') LIKE ?"
        . " OR COALESCE(l.login_location, '') LIKE ?"
        . " OR COALESCE(l.dsa_name, '') LIKE ?"
        . ")";
    for ($i = 0; $i < 11; $i++) {
        $queryParams[] = $like;
        $queryTypes .= 's';
    }
}

$whereSql = $conditions ? (' WHERE ' . implode(' AND ', $conditions)) : '';
$totalSql = "SELECT COUNT(*) {$baseFrom} {$whereSql}";
$totalStmt = mysqli_prepare($link, $totalSql);
if ($queryTypes !== '') {
    mysqli_stmt_bind_param($totalStmt, $queryTypes, ...$queryParams);
}
mysqli_stmt_execute($totalStmt);
$totalRes = mysqli_stmt_get_result($totalStmt);
$totalRow = $totalRes ? mysqli_fetch_row($totalRes) : null;
mysqli_stmt_close($totalStmt);

$totalRecords = (int)($totalRow[0] ?? 0);
$totalPages = max(1, (int)ceil($totalRecords / $perPage));
if ($page > $totalPages) {
    $page = $totalPages;
    $offset = ($page - 1) * $perPage;
}

$dataSql = "
    SELECT
        l.lead_id,
        l.created_at,
        l.login_date,
        l.net_salary,
        l.salary_account,
        l.bank_name,
        l.loan_amount,
        l.loan_tenure,
        l.promo_code,
        l.login_bank_name,
        l.lead_status_new,
        l.lead_stage_new,
        l.login_case_status,
        l.is_locked_final,
        l.rework_reason,
        COALESCE(l.rework_count, 0) AS rework_count,
        l.other_info_2,
        l.login_mode,
        l.loan_type,
        l.loan_app_no,
        l.login_location,
        l.bank_rm_name,
        l.bt_details,
        l.remarks,
        l.dsa_name,
        l.next_followup_at,
        l.rework_flag,
        l.rework_stage,
        l.login_status,
        l.forwarded_flag,
        l.sent_backward_flag,
        l.parent_lead_id,
        COALESCE(NULLIF(m.MAINDATABASE_NAME, ''), NULLIF(l.NAME, ''), CONCAT('Lead #', l.lead_id)) AS customer_name,
        COALESCE(NULLIF(m.MAINDATABASE_MOBILE, ''), NULLIF(l.MOBILE, ''), 'N/A') AS mobile,
        COALESCE(NULLIF(m.MAINDATABASE_COMPANY, ''), NULLIF(l.COMPANY_NAME, ''), '') AS company_name,
        COALESCE(m.MAINDATABASE_OTHER_INFO, '') AS other_info,
        COALESCE(u.NAME, 'Unassigned') AS assigned_name
    {$baseFrom}
    {$whereSql}
    ORDER BY COALESCE(l.login_date, l.created_at) DESC, l.updated_at DESC, l.lead_id DESC
    LIMIT ?, ?
";
$dataStmt = mysqli_prepare($link, $dataSql);
$dataTypes = $queryTypes . 'ii';
$dataParams = array_merge($queryParams, [$offset, $perPage]);
mysqli_stmt_bind_param($dataStmt, $dataTypes, ...$dataParams);
mysqli_stmt_execute($dataStmt);
$result = mysqli_stmt_get_result($dataStmt);
$rows = $result ? mysqli_fetch_all($result, MYSQLI_ASSOC) : [];
mysqli_stmt_close($dataStmt);

$statusMeta = leadStatusMeta();
$salesStageMeta = leadSalesStageMeta();
$caseStatusMeta = loginCaseStatusMeta();
$canChangeFinal = canChangeFinalLeadStatus();
$cards = [];

$addField = static function (array &$bucket, string $label, string $value): void {
    $value = trim($value);
    if ($value !== '') {
        $bucket[] = ['label' => $label, 'value' => $value];
    }
};

foreach ($rows as $row) {
    $status = strtoupper((string)($row['lead_status_new'] ?: 'LEAD'));
    $meta = $statusMeta[$status] ?? ['label' => $status, 'icon' => 'bi-circle', 'description' => ''];

    $timeline = [];
    $identity = [];
    $financial = [];
    $banking = [];
    $source = [];

    $addField($timeline, 'Login Date', $row['login_date'] ? date('d M Y', strtotime($row['login_date'])) : '');
    $addField($timeline, 'Next Follow-up', $row['next_followup_at'] ? date('d M Y', strtotime($row['next_followup_at'])) : '');
    $addField($timeline, 'Location', (string)$row['login_location']);

    $addField($identity, 'Company', (string)$row['company_name']);
    $addField($identity, 'Loan Type', (string)$row['loan_type']);
    $addField($identity, 'Application', (string)$row['loan_app_no']);

    $addField($financial, 'Net Salary', (string)$row['net_salary']);
    $addField($financial, 'Salary A/C', (string)$row['salary_account']);
    $addField($financial, 'Loan Amount', (string)$row['loan_amount']);
    $addField($financial, 'Loan Tenure', (string)$row['loan_tenure']);

    $addField($banking, 'Bank', (string)$row['bank_name']);
    $addField($banking, 'Login Bank', (string)$row['login_bank_name']);
    $addField($banking, 'Bank RM', (string)$row['bank_rm_name']);
    $addField($banking, 'BT Details', (string)$row['bt_details']);

    $addField($source, 'Assigned To', (string)$row['assigned_name']);
    $addField($source, 'DSA', (string)$row['dsa_name']);
    $addField($source, 'Promo Code', (string)$row['promo_code']);
    $addField($source, 'Login Mode', (string)$row['login_mode']);

    $notes = [];
    $addField($notes, 'Remark', (string)$row['remarks']);
    $addField($notes, 'Other Info', (string)$row['other_info']);

    $nextFollowupDate = $row['next_followup_at'] ? date('Y-m-d', strtotime($row['next_followup_at'])) : '';
    $salesStage = strtoupper(trim((string)($row['lead_stage_new'] ?? '')));
    if ($salesStage === '') {
        $salesStage = 'NEW';
    }
    $caseStatusRaw = strtoupper(trim((string)($row['login_case_status'] ?? '')));
    $caseStatus = $caseStatusRaw !== '' ? $caseStatusRaw : null;
    $salesMeta = $salesStageMeta[$salesStage] ?? ['label' => $salesStage, 'icon' => 'bi-circle', 'badge_class' => 'bg-secondary'];
    $caseMeta = $caseStatus ? ($caseStatusMeta[$caseStatus] ?? ['label' => $caseStatus, 'icon' => 'bi-circle', 'badge_class' => 'bg-secondary']) : null;

    $cards[] = [
        'lead_id' => (int)$row['lead_id'],
        'customer_name' => $row['customer_name'] ?: 'Unknown',
        'mobile' => canViewFullPhone() ? $row['mobile'] : mask_phone($row['mobile']),
        'can_reveal_phone' => !canViewFullPhone() && !empty($row['mobile']),
        'status' => $status,
        'lead_stage_new' => $salesStage,
        'sales_stage_label' => $salesMeta['label'],
        'sales_stage_badge' => $salesMeta['badge_class'],
        'sales_stage_icon' => $salesMeta['icon'],
        'login_case_status' => $caseStatus,
        'case_status_label' => $caseMeta ? $caseMeta['label'] : null,
        'case_status_badge' => $caseMeta ? $caseMeta['badge_class'] : null,
        'case_status_icon' => $caseMeta ? $caseMeta['icon'] : null,
        'is_locked_final' => (int)($row['is_locked_final'] ?? 0),
        'can_change_final' => $canChangeFinal,
        'rework_reason' => (string)($row['rework_reason'] ?? ''),
        'rework_count' => (int)($row['rework_count'] ?? 0),
        'other_info_2' => (string)($row['other_info_2'] ?? ''),
        'status_label' => $meta['label'],
        'status_badge' => leadStatusBadgeClass($status),
        'status_icon' => $meta['icon'],
        'rework_flag' => (int)$row['rework_flag'],
        'rework_stage' => $row['rework_stage'],
        'login_status' => $row['login_status'],
        'forwarded_flag' => (int)$row['forwarded_flag'],
        'sent_backward_flag' => (int)$row['sent_backward_flag'],
        'parent_lead_id' => (int)$row['parent_lead_id'],
        'next_followup_raw' => $nextFollowupDate,
        'timeline' => $timeline,
        'identity' => $identity,
        'financial' => $financial,
        'banking' => $banking,
        'source' => $source,
        'notes' => $notes,
    ];
}

echo json_encode([
    'ok' => true,
    'cards' => $cards,
    'pagination' => [
        'page' => $page,
        'perPage' => $perPage,
        'totalRecords' => $totalRecords,
        'totalPages' => $totalPages,
        'from' => $totalRecords ? ($offset + 1) : 0,
        'to' => min($offset + $perPage, $totalRecords),
    ],
]);
