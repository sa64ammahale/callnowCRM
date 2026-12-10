<?php
require_once __DIR__ . '/../../php_scripts/auth.php';
require_once __DIR__ . '/lead_common.php';
require_once __DIR__ . '/lead_sheet_service.php';

if (!isset($sheetMode)) {
    requirePermission('view_login_sheet');
    $sheetMode = 'login';
} else {
    $sheetMode = $sheetMode === 'sales' ? 'sales' : 'login';
    requirePermission($sheetMode === 'sales' ? 'view_sales_leads' : 'view_login_sheet');
}

ensureLeadModuleSchema($link);
mysqli_set_charset($link, 'utf8mb4');
logBackOfficeLeadAccess($link, $sheetMode === 'sales' ? 'Sales Leads' : 'Login Sheet');

$isSalesMode = ($sheetMode === 'sales');
$validTabs = $isSalesMode
    ? ['sales_all', 'sales_new', 'sales_followup', 'sales_doc_pickup', 'rework', 'sales_rejected']
    : ['login_all', 'login_queue', 'rework', 'login_cases', 'disbursed', 'rejected'];
$defaultTab = $isSalesMode ? 'sales_all' : 'login_all';
$activeTab = strtolower(trim((string)($_GET['tab'] ?? $defaultTab)));
if (!in_array($activeTab, $validTabs, true)) {
    $activeTab = $defaultTab;
}
$activeView = strtolower(trim((string)($_GET['view'] ?? 'sheet'))) === 'kanban' ? 'kanban' : 'sheet';

$filterPrefPageKey = 'lead_sheet_filters_' . $sheetMode;
$filterKeys = ['tab', 'range', 'from', 'to', 'bank', 'status', 'officer_id', 'assigned_to', 'team_id', 'loan_type', 'q'];
$hasExplicitFilters = false;
foreach ($filterKeys as $filterKey) {
    if (array_key_exists($filterKey, $_GET)) {
        $hasExplicitFilters = true;
        break;
    }
}
$savedFilterPref = $hasExplicitFilters ? [] : getUserPageFilterPreference($link, USER_ID, $filterPrefPageKey);
$filterValue = static function (string $key, $fallback = '') use ($savedFilterPref) {
    return $savedFilterPref[$key] ?? $fallback;
};
if (!array_key_exists('tab', $_GET) && !empty($savedFilterPref['tab'])) {
    $savedTab = strtolower(trim((string)$savedFilterPref['tab']));
    $allowedSavedTabs = $isSalesMode
        ? ['sales_all', 'sales_new', 'sales_followup', 'sales_doc_pickup', 'rework', 'sales_rejected']
        : ['login_all', 'login_queue', 'login_cases', 'hold_abnd', 'sanctioned', 'disbursed', 'rejected'];
    if (in_array($savedTab, $allowedSavedTabs, true)) {
        $activeTab = $savedTab;
    }
}

$prefillSearch = trim((string)($_GET['q'] ?? $filterValue('q')));
$prefillBanks = parseLeadFilterMultiValues($_GET['bank'] ?? $filterValue('bank', []));
$prefillStatuses = array_values(array_unique(array_map('strtoupper', parseLeadFilterMultiValues($_GET['status'] ?? $filterValue('status', [])))));
$prefillOfficerIds = parseLeadFilterMultiValues($_GET['officer_id'] ?? ($_GET['assigned_to'] ?? $filterValue('officer_id', [])), true);
$prefillTeamIds = parseLeadFilterMultiValues($_GET['team_id'] ?? $filterValue('team_id', []), true);
$prefillLoanTypes = parseLeadFilterMultiValues($_GET['loan_type'] ?? $filterValue('loan_type', []));

$leadDateFilter = getLeadDateFilterConfig($_GET['range'] ?? $filterValue('range', 'this_month'), $_GET['from'] ?? $filterValue('from'), $_GET['to'] ?? $filterValue('to'));
$viewParams = array_filter([
    'range' => $leadDateFilter['range'] !== 'this_month' && $leadDateFilter['range'] !== 'all' ? $leadDateFilter['range'] : null,
    'from' => $leadDateFilter['from'] ?: null,
    'to' => $leadDateFilter['to'] ?: null,
    'bank' => !empty($prefillBanks) ? implode(',', $prefillBanks) : null,
    'status' => !empty($prefillStatuses) ? implode(',', $prefillStatuses) : null,
    'officer_id' => !empty($prefillOfficerIds) ? implode(',', $prefillOfficerIds) : null,
    'team_id' => !empty($prefillTeamIds) ? implode(',', $prefillTeamIds) : null,
    'loan_type' => !empty($prefillLoanTypes) ? implode(',', $prefillLoanTypes) : null,
    'q' => $prefillSearch !== '' ? $prefillSearch : null,
]);
$viewQs = !empty($viewParams) ? ('?' . http_build_query($viewParams)) : '';
$sheetBaseUrl = url($isSalesMode ? 'modules/leads/sales_leads.php' : 'modules/leads/lead_sheet.php');
$sheetUrl = $sheetBaseUrl . $viewQs;
$initialDataset = fetchLeadSheetDataset($link, [
    'mode' => $sheetMode,
    'tab' => $activeTab,
    'range' => $leadDateFilter['range'],
    'from' => $leadDateFilter['from'],
    'to' => $leadDateFilter['to'],
    'start' => 0,
    'length' => 1,
]);
$kpiSummary = $initialDataset['kpiSummary'] ?? [];

$accessCondition = getLeadAccessCondition($link, 'l');
$accessWhere = $accessCondition ? ('WHERE ' . $accessCondition) : '';

$bankFilterOptions = indianBankOptions();

$officerOptions = getLeadAssignableUsers($link);
$teamOptions = getLeadAuthorizedTeamOptions($link);

$loanTypeFilterOptions = loanTypeOptions();

$salesStageOptions = leadSalesStageOptions();
$salesStageMeta = leadSalesStageMeta();
$caseStatusOptions = loginCaseStatusOptions();
$caseStatusMeta = loginCaseStatusMeta();
$loginModeOptions = loginModeOptions();
$sheetColumns = function_exists('getLeadConfiguredColumns')
    ? getLeadConfiguredColumns($link, ['is_active' => 1, 'show_in_sheet' => 1])
    : [];
$formCustomColumns = function_exists('getLeadConfiguredColumns')
    ? getLeadConfiguredColumns($link, ['is_active' => 1, 'is_system' => 0, 'show_in_form' => 1])
    : [];
$canEditBankFields = canEditBankLoginFields();
$canEditAssignment = canEditLeadAssignment(false);
$modalAssignableUsers = getLeadAssignableTBL_USERS($link, false);

$canExport = can('export_data');
$canViewFullPhone = canViewFullPhone();
$canOverrideFinal = canChangeFinalLeadStatus();
$canDeleteLeads = canDeleteLeadsByRole();
$canMoveStage = canMoveLeadStage() || ($sheetMode === 'login' && function_exists('isBackOffice') && isBackOffice());
$canBackOfficeQueue = isSuperAdmin() || isAdmin() || isManager() || can('back_office_queue');
$csrfToken = (string)($_SESSION['csrf_token'] ?? '');

$colPrefPageKey = 'lead_sheet_cols_' . $sheetMode;
$colPref = getUserPageFilterPreference($link, USER_ID, $colPrefPageKey);
$savedHiddenCols = (isset($colPref['hidden_cols']) && is_array($colPref['hidden_cols']))
    ? array_values(array_map('strval', $colPref['hidden_cols']))
    : [];

$kanbanStages = function_exists('getLeadConfiguredStages')
    ? getLeadConfiguredStages($link, $sheetMode, true)
    : [];
if (empty($kanbanStages)) {
    $fallbackKeys = $isSalesMode ? $salesStageOptions : $caseStatusOptions;
    $fallbackMeta = $isSalesMode ? $salesStageMeta : $caseStatusMeta;
    foreach ($fallbackKeys as $idx => $fk) {
        $fm = $fallbackMeta[$fk] ?? [];
        $kanbanStages[] = [
            'stage_key' => $fk,
            'display_label' => $fm['label'] ?? $fk,
            'color_hex' => '#6d45f9',
            'icon' => $fm['icon'] ?? 'bi-circle',
            'description' => $fm['description'] ?? '',
            'sort_order' => $idx + 1,
        ];
    }
}

$leadExpandSteps = [];
$salesStageMetaForExpand = leadSalesStageMeta();
if ($isSalesMode) {
    foreach (['NEW', 'FOLLOWUP', 'DOC_PICKUP'] as $salesStepKey) {
        if (!isset($salesStageMetaForExpand[$salesStepKey])) {
            continue;
        }
        $sm = $salesStageMetaForExpand[$salesStepKey];
        $leadExpandSteps[] = [
            'key' => $salesStepKey,
            'label' => (string)($sm['label'] ?? $salesStepKey),
            'icon' => (string)($sm['icon'] ?? 'bi-circle'),
        ];
    }
}
$salesExtraSteps = [];
foreach (['REWORK', 'REJECT'] as $extraStepKey) {
    if (!isset($salesStageMetaForExpand[$extraStepKey])) {
        continue;
    }
    $em = $salesStageMetaForExpand[$extraStepKey];
    $salesExtraSteps[$extraStepKey] = [
        'key' => $extraStepKey,
        'label' => (string)($em['label'] ?? $extraStepKey),
        'icon' => (string)($em['icon'] ?? 'bi-circle'),
    ];
}
if (!$isSalesMode) {
    $loginStageMetaForExpand = loginCaseStatusMeta();
    foreach (loginCaseStatusOptions() as $loginStepKey) {
        if (!isset($loginStageMetaForExpand[$loginStepKey])) {
            continue;
        }
        $lm = $loginStageMetaForExpand[$loginStepKey];
        $leadExpandSteps[] = [
            'key' => $loginStepKey,
            'label' => (string)($lm['label'] ?? $loginStepKey),
            'icon' => (string)($lm['icon'] ?? 'bi-circle'),
        ];
    }
}

$pageTitle = $isSalesMode ? 'Sales Leads' : 'Login Entry Sheet';
include __DIR__ . '/../../php_scripts/header.php';
?>
<link rel="stylesheet" href="<?= url('assets/css/pipeline-premium.css') ?>">
<link rel="stylesheet" href="<?= url('assets/css/leads-natural.css') ?>?v=<?= file_exists(__DIR__ . '/../../assets/css/leads-natural.css') ? filemtime(__DIR__ . '/../../assets/css/leads-natural.css') : '1' ?>">

<style>
.ls-kpi-head {
    display: flex;
    align-items: baseline;
    justify-content: space-between;
    gap: 0.5rem;
    margin: 0 0 0.4rem;
}
.ls-kpi-period {
    font-size: 0.72rem;
    font-weight: 650;
    color: #5c6578;
}
.ls-kpi-bar {
    display: grid;
    grid-template-columns: repeat(6, minmax(0, 1fr));
    gap: 0.55rem;
    margin-bottom: 0.65rem;
}
.ls-kpi-bar.ls-kpi-bar-6 {
    grid-template-columns: repeat(6, minmax(0, 1fr));
}
@media (max-width: 1199.98px) {
    .ls-kpi-bar,
    .ls-kpi-bar.ls-kpi-bar-6 {
        grid-template-columns: repeat(3, minmax(0, 1fr));
    }
}
@media (max-width: 575.98px) {
    .ls-kpi-bar,
    .ls-kpi-bar.ls-kpi-bar-6 {
        grid-template-columns: repeat(2, minmax(0, 1fr));
    }
}
.ls-kpi-bar .ls-kpi-card {
    background: #f7f6fb !important;
    border: 1px solid #e4e0ee !important;
    border-left: 3px solid #6d4aff !important;
    border-radius: 12px !important;
    padding: 0.62rem 0.72rem 0.55rem !important;
    display: flex;
    flex-direction: column;
    gap: 0.08rem;
    box-shadow: none !important;
    min-width: 0;
    container-type: inline-size;
}
.ls-kpi-bar .ls-kpi-card:nth-child(1) { background: #f4f1ff !important; border-color: #ddd6fe !important; border-left-color: #6d4aff !important; }
.ls-kpi-bar .ls-kpi-card:nth-child(2) { background: #f0f8ff !important; border-color: #cfe6f8 !important; border-left-color: #0284c7 !important; }
.ls-kpi-bar .ls-kpi-card:nth-child(3) { background: #f1faf4 !important; border-color: #c9e8d4 !important; border-left-color: #16a34a !important; }
.ls-kpi-bar .ls-kpi-card:nth-child(4) { background: #fff8ee !important; border-color: #f3ddb4 !important; border-left-color: #d97706 !important; }
.ls-kpi-bar .ls-kpi-card:nth-child(5) { background: #f4f7fb !important; border-color: #d7e0ea !important; border-left-color: #64748b !important; }
.ls-kpi-bar .ls-kpi-card:nth-child(6) { background: #fff4f5 !important; border-color: #f3cfd3 !important; border-left-color: #e11d48 !important; }
.ls-kpi-bar .ls-kpi-card:hover { transform: translateY(-1px); }
.ls-kpi-label {
    font-size: 0.64rem !important;
    font-weight: 700 !important;
    text-transform: uppercase;
    letter-spacing: 0.055em !important;
    color: #5c6578 !important;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}
.ls-kpi-amt {
    font-size: clamp(0.72rem, 15cqi, 1.05rem);
    font-weight: 800;
    letter-spacing: -0.03em;
    line-height: 1.15;
    color: #171422 !important;
    white-space: nowrap;
}
.ls-kpi-val {
    font-size: 0.74rem !important;
    font-weight: 650 !important;
    line-height: 1.2;
    color: #4b5568 !important;
}
[data-bs-theme="dark"] .ls-kpi-period { color: #94a3b8; }
[data-bs-theme="dark"] .ls-kpi-bar .ls-kpi-card:nth-child(1) { background: #241b3d !important; border-color: #3d3266 !important; border-left-color: #a78bfa !important; }
[data-bs-theme="dark"] .ls-kpi-bar .ls-kpi-card:nth-child(2) { background: #132433 !important; border-color: #1e3a52 !important; border-left-color: #38bdf8 !important; }
[data-bs-theme="dark"] .ls-kpi-bar .ls-kpi-card:nth-child(3) { background: #13261c !important; border-color: #1d3d2c !important; border-left-color: #4ade80 !important; }
[data-bs-theme="dark"] .ls-kpi-bar .ls-kpi-card:nth-child(4) { background: #2a2114 !important; border-color: #43331c !important; border-left-color: #fbbf24 !important; }
[data-bs-theme="dark"] .ls-kpi-bar .ls-kpi-card:nth-child(5) { background: #1a2130 !important; border-color: #2c384c !important; border-left-color: #94a3b8 !important; }
[data-bs-theme="dark"] .ls-kpi-bar .ls-kpi-card:nth-child(6) { background: #2a1720 !important; border-color: #4a2430 !important; border-left-color: #fb7185 !important; }
[data-bs-theme="dark"] .ls-kpi-label { color: #94a3b8 !important; }
[data-bs-theme="dark"] .ls-kpi-amt { color: #f8fafc !important; }
[data-bs-theme="dark"] .ls-kpi-val { color: #cbd5e1 !important; }
.ls-tabs-wrap {
    display: flex;
    flex-wrap: wrap;
    gap: 0.25rem;
    margin-bottom: 0.3rem;
}
.ls-tab-btn {
    display: inline-flex;
    align-items: center;
    gap: 0.25rem;
    padding: 0.16rem 0.52rem;
    border-radius: 999px;
    border: 1px solid var(--border-color, #e2e8f0);
    background: var(--surface, #fff);
    color: var(--text-secondary, #475569);
    font-size: 0.71rem;
    font-weight: 600;
    line-height: 1.25;
    cursor: pointer;
    transition: all 0.15s ease;
}
.ls-tab-btn:hover {
    border-color: var(--primary, #6d45f9);
    color: var(--primary, #6d45f9);
}
.ls-tab-btn.active {
    background: var(--primary, #6d45f9);
    border-color: var(--primary, #6d45f9);
    color: #fff;
    box-shadow: 0 1px 4px rgba(109, 69, 249, 0.25);
}
.ls-tab-badge {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    min-width: 15px;
    padding: 0 0.3rem;
    border-radius: 999px;
    font-size: 0.63rem;
    font-weight: 700;
    background: rgba(15, 23, 42, 0.08);
    color: inherit;
}
.ls-tab-btn.active .ls-tab-badge {
    background: rgba(255, 255, 255, 0.22);
    color: #fff;
}
.ls-filter-bar {
    padding: 0.32rem 0.5rem;
}
.ls-filter-card-v4 {
    background: var(--bg-surface, #ffffff);
    border: 1px solid var(--border, #e6e8f0);
    border-radius: 14px;
    padding: 0.7rem 0.85rem;
    margin-bottom: 0.85rem;
    box-shadow: none;
    display: flex;
    flex-direction: column;
    align-items: stretch;
    gap: 0.55rem;
}
[data-bs-theme="dark"] .ls-filter-card-v4 {
    background: #131824 !important;
    border-color: #273043 !important;
}
.ls-filter-art {
    display: none;
}
.ls-filter-art svg {
    width: 68px;
    height: 68px;
}
[data-bs-theme="dark"] .ls-filter-art {
    background: linear-gradient(145deg, #1b2033 0%, #232946 100%);
}
.ls-filter-center {
    flex: 1 1 auto;
    min-width: 0;
    display: flex;
    flex-direction: column;
    justify-content: center;
    gap: 0.45rem;
}
.ls-filter-row {
    display: flex;
    flex-wrap: wrap;
    align-items: flex-start;
    gap: 0.45rem;
}
.ls-filter-row-label {
    font-size: 0.68rem;
    font-weight: 700;
    letter-spacing: 0.04em;
    text-transform: uppercase;
    color: #64748b;
    margin-right: 0.15rem;
    min-width: 92px;
    flex-shrink: 0;
    white-space: nowrap;
    padding-top: 0.45rem;
}
[data-bs-theme="dark"] .ls-filter-row-label {
    color: #e2e8f0;
}
.ls-period-pills,
.ls-filter-card-v4 .ls-tabs-wrap {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 2px;
    min-width: 0;
    flex: 1 1 auto;
    padding: 3px;
    background: #eceaf1;
    border-radius: 10px;
}
.ls-period-pill,
.ls-filter-card-v4 .ls-tab-btn {
    border: 0 !important;
    background: transparent !important;
    color: #3f4756 !important;
    border-radius: 8px !important;
    min-height: 32px;
    padding: 0 0.72rem !important;
    font-size: 0.8rem !important;
    font-weight: 650 !important;
    line-height: 1.2 !important;
    display: inline-flex;
    align-items: center;
    gap: 0.35rem;
    cursor: pointer;
    box-shadow: none !important;
    white-space: nowrap;
}
.ls-period-pill > i.bi:not(.bi-chevron-down),
.ls-filter-card-v4 .ls-tab-btn > i.bi {
    display: none;
}
.ls-filter-card-v4 .ls-tab-badge {
    font-size: 0.68rem !important;
    font-weight: 700;
    min-width: 1.25rem;
    height: 1.25rem;
    padding: 0 0.35rem !important;
    background: #ffffff;
    color: #312e81;
    border-radius: 999px;
}
.ls-period-pill:hover,
.ls-filter-card-v4 .ls-tab-btn:hover {
    background: rgba(255, 255, 255, 0.72) !important;
    color: #241f33 !important;
}
.ls-period-pill.active,
.ls-filter-card-v4 .ls-tab-btn.active {
    background: #312e81 !important;
    color: #ffffff !important;
    box-shadow: none !important;
}
.ls-filter-card-v4 .ls-tab-btn.active .ls-tab-badge {
    background: rgba(255, 255, 255, 0.22);
    color: #fff;
}
.ls-date-input {
    width: 158px;
    height: 34px;
    min-height: 34px;
    font-size: 0.8rem;
    border-radius: 8px;
}
.ls-period-pill:focus-visible,
.ls-filter-card-v4 .ls-tab-btn:focus-visible,
.ls-ms-btn:focus-visible,
.ls-search-btn:focus-visible,
.ls-reset-btn:focus-visible {
    outline: 2px solid #312e81;
    outline-offset: 2px;
}
[data-bs-theme="dark"] .ls-period-pills,
[data-bs-theme="dark"] .ls-filter-card-v4 .ls-tabs-wrap {
    background: #121826;
}
[data-bs-theme="dark"] .ls-period-pill,
[data-bs-theme="dark"] .ls-filter-card-v4 .ls-tab-btn {
    background: transparent !important;
    color: #cbd5e1 !important;
}
[data-bs-theme="dark"] .ls-period-pill:hover,
[data-bs-theme="dark"] .ls-filter-card-v4 .ls-tab-btn:hover {
    background: #1e2638 !important;
    color: #f8fafc !important;
}
[data-bs-theme="dark"] .ls-period-pill.active,
[data-bs-theme="dark"] .ls-filter-card-v4 .ls-tab-btn.active {
    background: #4f46e5 !important;
    color: #ffffff !important;
}
.ls-filter-dropdowns-row {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 0.38rem;
}
.ls-filter-dropdowns-row .ls-ms-btn {
    height: 34px !important;
    min-height: 34px !important;
    line-height: 1 !important;
    border-radius: 8px !important;
    font-size: 0.8rem !important;
    font-weight: 600 !important;
    padding: 0 0.75rem !important;
    border: 1px solid #d5d1de !important;
    background: #ffffff !important;
    color: #241f33 !important;
    display: inline-flex !important;
    align-items: center !important;
    gap: 0.35rem !important;
    max-width: 210px;
}
.ls-filter-dropdowns-row .ls-ms-btn.active {
    background: #eef2ff !important;
    border-color: #4f46e5 !important;
    color: #312e81 !important;
}
[data-bs-theme="dark"] .ls-filter-dropdowns-row .ls-ms-btn {
    background: #1b2232 !important;
    border-color: #2f3850 !important;
    color: #cbd5e1 !important;
}
[data-bs-theme="dark"] .ls-filter-dropdowns-row .ls-ms-btn.active,
[data-bs-theme="dark"] .ls-ms-btn.active {
    background: #1e1b4b !important;
    border-color: #818cf8 !important;
    color: #e0e7ff !important;
}
.ls-inline-search-wrap {
    position: relative;
    flex: 1 1 180px;
    min-width: 150px;
    max-width: 260px;
}
.ls-inline-search-wrap i.bi-search {
    position: absolute;
    left: 0.7rem;
    top: 50%;
    transform: translateY(-50%);
    color: #94a3b8;
    font-size: 0.78rem;
    pointer-events: none;
}
.ls-inline-search-wrap .form-control {
    height: 34px;
    padding-left: 1.95rem;
    border-radius: 8px;
    font-size: 0.8rem;
    border-color: #d5d1de;
}
.ls-filter-actions {
    display: flex;
    flex-direction: row;
    justify-content: flex-end;
    align-items: center;
    gap: 0.4rem;
    margin-left: auto;
    padding: 0;
    border: 0;
}
[data-bs-theme="dark"] .ls-filter-actions {
    border-left-color: #273043;
}
.ls-search-btn {
    height: 34px;
    min-width: 96px;
    padding: 0 0.95rem;
    border-radius: 8px !important;
    font-size: 0.8rem;
    font-weight: 650;
    background: #312e81;
    border: none;
    color: #fff !important;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 0.35rem;
    white-space: nowrap;
    box-shadow: none;
}
.ls-search-btn:hover {
    background: #28256a;
    color: #fff !important;
}
.ls-reset-btn {
    height: 34px;
    min-width: 96px;
    padding: 0 0.85rem;
    border-radius: 8px !important;
    font-size: 0.8rem;
    font-weight: 650;
    border: 1px solid #d5d1de !important;
    background: #ffffff;
    color: #3f4756;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 0.35rem;
    white-space: nowrap;
}
.ls-reset-btn:hover {
    background: #f8fafc;
}
[data-bs-theme="dark"] .ls-reset-btn {
    background: #1b2232;
    border-color: #2f3850 !important;
    color: #cbd5e1;
}
@media (max-width: 991.98px) {
    .ls-filter-card-v4 {
        flex-direction: column;
        align-items: stretch;
        gap: 0.65rem;
    }
    .ls-filter-art {
        display: none;
    }
    .ls-filter-row {
        flex-wrap: wrap;
    }
    .ls-filter-actions {
        flex-direction: row;
        justify-content: flex-end;
        padding-left: 0;
        padding-top: 0.45rem;
        border-left: none;
        border-top: 1px solid #eceaf1;
    }
}
#leadSheetTableCard {
    background: transparent !important;
    border: none !important;
    box-shadow: none !important;
}
.ls-cards-toolbar {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 0.65rem;
    padding: 0.55rem 0.85rem;
    margin-bottom: 0.75rem;
    background: var(--bg-surface, #ffffff);
    border: 1px solid var(--border, #e2e8f0);
    border-radius: 12px;
    font-size: 0.8rem;
    color: var(--text-secondary, #475569);
}
[data-bs-theme="dark"] .ls-cards-toolbar {
    background: #131824;
    border-color: #273043;
    color: #cbd5e1;
}
.ls-cards-list {
    display: flex;
    flex-direction: column;
    gap: 0.7rem;
}
.ls-lead-card {
    --ls-card-base: #ffffff;
    --ls-card-base-2: #f8fafc;
    --ls-card-border: color-mix(in srgb, var(--ls-accent, #94a3b8) 14%, #e6eaf2);
    position: relative;
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 1.35rem;
    padding: 0.95rem 1.05rem 0.95rem 1.2rem;
    border-radius: 16px;
    border: 1px solid var(--ls-card-border);
    background: linear-gradient(
        118deg,
        var(--ls-card-base) 0%,
        color-mix(in srgb, var(--ls-accent, #6366f1) 4%, var(--ls-card-base-2)) 52%,
        color-mix(in srgb, var(--ls-accent, #6366f1) 7%, #ffffff) 100%
    );
    box-shadow:
        0 1px 2px rgba(15, 23, 42, 0.04),
        0 8px 22px rgba(15, 23, 42, 0.05);
    transition: border-color 0.18s ease, box-shadow 0.18s ease, transform 0.18s ease;
    overflow: visible;
}
.ls-lead-card.is-alt {
    --ls-card-base: #f3f6fb;
    --ls-card-base-2: #eef2f8;
    --ls-card-border: color-mix(in srgb, var(--ls-accent, #94a3b8) 18%, #d8dee8);
}
.ls-lead-card::before {
    content: "";
    position: absolute;
    left: 0;
    top: 12px;
    bottom: 12px;
    width: 4px;
    border-radius: 0 4px 4px 0;
    background: linear-gradient(180deg, var(--ls-accent, #94a3b8) 0%, color-mix(in srgb, var(--ls-accent, #94a3b8) 55%, #ffffff) 100%);
    box-shadow: 0 0 12px color-mix(in srgb, var(--ls-accent, #94a3b8) 35%, transparent);
}
.ls-lead-card::after {
    content: "";
    position: absolute;
    inset: 0;
    border-radius: inherit;
    pointer-events: none;
    background: radial-gradient(90% 120% at 100% 0%, color-mix(in srgb, var(--ls-accent, #6366f1) 10%, transparent), transparent 58%);
    opacity: 0.75;
}
.ls-lead-card > * {
    position: relative;
    z-index: 1;
}
.ls-lead-card:hover {
    border-color: color-mix(in srgb, var(--ls-accent, #6366f1) 28%, #d5d9e6);
    box-shadow:
        0 2px 6px rgba(15, 23, 42, 0.05),
        0 14px 34px rgba(15, 23, 42, 0.08);
    transform: translateY(-1px);
}
[data-bs-theme="dark"] .ls-lead-card {
    --ls-card-base: #151b28;
    --ls-card-base-2: #121824;
    --ls-card-border: color-mix(in srgb, var(--ls-accent, #94a3b8) 22%, #2a3348);
    box-shadow: 0 10px 28px rgba(0, 0, 0, 0.32);
}
[data-bs-theme="dark"] .ls-lead-card.is-alt {
    --ls-card-base: #121a27;
    --ls-card-base-2: #0f1520;
}
[data-bs-theme="dark"] .ls-lead-card:hover {
    border-color: color-mix(in srgb, var(--ls-accent, #94a3b8) 35%, #3b4666);
    transform: translateY(-1px);
}
.ls-card-identity {
    flex: 1.25 1 240px;
    min-width: 0;
}
.ls-card-top-badges {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 0.4rem;
    margin-bottom: 0.3rem;
}
.ls-card-id {
    font-family: 'JetBrains Mono', monospace;
    font-size: 0.73rem;
    font-weight: 700;
    color: var(--text-primary, #1e293b);
    letter-spacing: 0.02em;
}
.ls-card-status-pill {
    display: inline-flex;
    align-items: center;
    gap: 0.28rem;
    font-size: 0.7rem;
    font-weight: 700;
    padding: 0.2rem 0.55rem;
    border-radius: 999px;
    line-height: 1.2;
    letter-spacing: -0.01em;
}
.ls-card-status-pill i {
    font-size: 0.78rem;
}
.ls-card-type-pill {
    font-size: 0.68rem;
    font-weight: 700;
    padding: 0.18rem 0.55rem;
    border-radius: 999px;
    background: #efeaff;
    color: #6d45f9;
}
.ls-card-officer {
    font-size: 0.68rem;
    font-weight: 600;
    padding: 0.18rem 0.55rem;
    border-radius: 999px;
    background: #e2f3f0;
    color: #205e56;
    overflow-wrap: anywhere;
}
[data-bs-theme="dark"] .ls-card-officer {
    background: #193d39;
    color: #a8e3d9;
}
[data-bs-theme="dark"] .ls-card-type-pill {
    background: rgba(109, 69, 249, 0.22);
    color: #c4b5fd;
}
.ls-card-customer {
    font-size: 0.98rem;
    font-weight: 700;
    letter-spacing: -0.02em;
    color: #111827;
    text-decoration: none;
    display: inline-block;
    margin-bottom: 0.16rem;
}
.ls-card-customer:hover {
    color: var(--primary, #6d45f9);
    text-decoration: underline;
}
[data-bs-theme="dark"] .ls-card-customer,
[data-bs-theme="dark"] .ls-card-id {
    color: #f8fafc;
}
.ls-card-sub {
    font-size: 0.76rem;
    font-weight: 500;
    color: #64748b;
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 0.4rem;
}
.ls-card-sub a {
    color: #64748b;
    font-weight: 500;
}
.ls-card-sub a:hover {
    color: #4338ca;
}
.ls-card-place {
    display: flex;
    align-items: center;
    gap: 0.28rem;
    margin-top: 0.16rem;
    font-size: 0.73rem;
    font-weight: 500;
    color: #94a3b8;
}
.ls-card-place i {
    font-size: 0.78rem;
}
[data-bs-theme="dark"] .ls-card-customer {
    color: #f8fafc;
}
[data-bs-theme="dark"] .ls-card-sub,
[data-bs-theme="dark"] .ls-card-sub a,
[data-bs-theme="dark"] .ls-card-place {
    color: #94a3b8;
}
.ls-card-metrics {
    flex: 1.55 1 340px;
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 0.75rem;
    min-width: 0;
}
.ls-card-metric-item {
    min-width: 0;
}
.ls-card-metric-lbl {
    font-size: 0.68rem;
    font-weight: 600;
    color: #94a3b8;
    margin-bottom: 0.16rem;
    letter-spacing: -0.01em;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}
.ls-card-metric-val {
    font-size: 0.84rem;
    font-weight: 700;
    color: #1e293b;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}
.ls-card-metric-val.is-amount {
    font-size: 1.15rem;
    font-weight: 800;
    letter-spacing: -0.03em;
    color: #312e81;
}
.ls-card-bank {
    display: flex;
    align-items: center;
    gap: 0.35rem;
    min-width: 0;
    color: #4338ca;
    font-size: 0.86rem;
    font-weight: 700;
}
.ls-card-bank span {
    min-width: 0;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}
.ls-card-bank i {
    flex: 0 0 auto;
    font-size: 0.95rem;
}
.ls-mode-pill {
    display: inline-flex;
    align-items: center;
    margin-top: 0.28rem;
    padding: 0.08rem 0.38rem;
    border-radius: 6px;
    font-size: 0.62rem;
    font-weight: 800;
    letter-spacing: 0.04em;
    line-height: 1.4;
}
.ls-mode-pill.is-online {
    color: #15803d;
    background: #ecfdf3;
}
.ls-mode-pill.is-other {
    color: #475569;
    background: #f1f5f9;
}
.ls-card-metric-sub {
    font-size: 0.72rem;
    font-weight: 500;
    color: #94a3b8;
    margin-top: 0.12rem;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}
.ls-card-note summary {
    list-style: none;
    cursor: pointer;
}
.ls-card-note summary::-webkit-details-marker {
    display: none;
}
.ls-card-note-clip,
.ls-card-note-full {
    font-size: 0.78rem;
    font-weight: 600;
    color: #334155;
}
.ls-card-note-clip {
    display: block;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}
.ls-card-note[open] .ls-card-note-clip {
    display: none;
}
.ls-card-note-full {
    white-space: normal;
    line-height: 1.4;
}
.ls-card-note-toggle {
    display: inline-flex;
    align-items: center;
    gap: 0.15rem;
    margin-top: 0.12rem;
    font-size: 0.72rem;
    font-weight: 700;
    color: #4f46e5;
}
.ls-card-note[open] .ls-card-note-toggle {
    font-size: 0;
}
.ls-card-note[open] .ls-card-note-toggle::after {
    content: "View Less";
    font-size: 0.72rem;
}
[data-bs-theme="dark"] .ls-card-metric-val {
    color: #e2e8f0;
}
[data-bs-theme="dark"] .ls-card-metric-val.is-amount,
[data-bs-theme="dark"] .ls-card-bank,
[data-bs-theme="dark"] .ls-card-note-toggle {
    color: #c4b5fd;
}
[data-bs-theme="dark"] .ls-card-note-clip,
[data-bs-theme="dark"] .ls-card-note-full {
    color: #e2e8f0;
}
[data-bs-theme="dark"] .ls-mode-pill.is-online {
    color: #86efac;
    background: rgba(22, 163, 74, 0.18);
}
[data-bs-theme="dark"] .ls-mode-pill.is-other {
    color: #cbd5e1;
    background: #1e293b;
}
[data-bs-theme="dark"] .ls-card-type-pill {
    background: rgba(109, 69, 249, 0.22);
    color: #c4b5fd;
}
.ls-card-date {
    font-size: 0.68rem;
    font-weight: 700;
    color: #64748b;
    background: #f3f4f6;
    border: none;
    padding: 0.2rem 0.5rem;
    border-radius: 999px;
    display: inline-flex;
    align-items: center;
    gap: 0.25rem;
}
[data-bs-theme="dark"] .ls-card-date {
    background: #1e293b;
    border-color: #334155;
    color: #cbd5e1;
}
.ls-card-actions {
    flex: 0 0 auto;
    display: grid;
    grid-template-columns: repeat(3, 32px);
    gap: 0.35rem;
    align-items: center;
    justify-content: end;
}
.ls-lead-card.is-alt .ls-card-actions .btn {
    background: #f8fafc;
}
.ls-card-actions .btn {
    position: relative;
    width: 32px;
    height: 32px;
    padding: 0;
    background: rgba(255, 255, 255, 0.92);
    border: 1px solid #e6e8f0;
    color: #64748b;
    border-radius: 8px;
    font-size: 0.9rem;
    line-height: 1;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    box-shadow: none;
}
.ls-card-actions .btn:hover {
    background: #f8f7fc;
    border-color: #d9d6e8;
    color: #4338ca;
    z-index: 5;
}
[data-bs-theme="dark"] .ls-card-actions .btn {
    background: #1c2436;
    border-color: #334155;
    color: #cbd5e1;
}
.ls-card-actions .btn[data-tooltip]::after {
    content: attr(data-tooltip);
    position: absolute;
    bottom: calc(100% + 6px);
    right: 0;
    background: #0f172a;
    color: #f8fafc;
    font-size: 0.68rem;
    font-weight: 600;
    line-height: 1.2;
    padding: 0.26rem 0.5rem;
    border-radius: 6px;
    white-space: nowrap;
    pointer-events: none;
    opacity: 0;
    transform: translateY(3px);
    transition: opacity 0.14s ease, transform 0.14s ease;
    box-shadow: 0 4px 12px rgba(15, 23, 42, 0.22);
    z-index: 20;
}
.ls-card-actions .btn[data-tooltip]:hover::after,
.ls-card-actions .btn[data-tooltip]:focus-visible::after {
    opacity: 1;
    transform: translateY(0);
}
[data-bs-theme="dark"] .ls-card-actions .btn[data-tooltip]::after {
    background: #f8fafc;
    color: #0f172a;
}
.ls-lead-card-wrap {
    display: flex;
    flex-direction: column;
}
.ls-lead-card.is-expand-open {
    border-bottom-left-radius: 0;
    border-bottom-right-radius: 0;
    box-shadow: inset 0 0 0 1px var(--ls-accent, #6366f1);
}
.ls-lead-expand {
    background: #fff;
    border: 1px solid #e2e8f0;
    border-top: none;
    border-radius: 0 0 12px 12px;
    padding: 1rem 1.1rem 0.85rem;
    margin-bottom: 0.65rem;
    box-shadow: inset 0 3px 10px rgba(15, 23, 42, 0.04);
}
[data-bs-theme="dark"] .ls-lead-expand {
    background: #0f172a;
    border-color: #334155;
    box-shadow: inset 0 3px 10px rgba(0, 0, 0, 0.25);
}
.ls-stage-rail {
    overflow-x: auto;
    padding-bottom: 0.65rem;
    margin-bottom: 0.85rem;
    border-bottom: 1px solid #e2e8f0;
    -webkit-overflow-scrolling: touch;
}
[data-bs-theme="dark"] .ls-stage-rail {
    border-bottom-color: #334155;
}
.ls-stage-track {
    display: flex;
    align-items: flex-start;
    gap: 0;
    min-width: min-content;
    padding-bottom: 0.15rem;
}
.ls-stage-item {
    flex: 0 0 auto;
    display: flex;
    align-items: flex-start;
    gap: 0.45rem;
    width: 8.25rem;
}
.ls-stage-node {
    flex: 0 0 28px;
    width: 28px;
    height: 28px;
    border-radius: 999px;
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: 0.82rem;
    border: 2px solid #cbd5e1;
    background: #f8fafc;
    color: #94a3b8;
}
.ls-stage-item.is-done .ls-stage-node {
    border-color: #22c55e;
    background: #22c55e;
    color: #fff;
}
.ls-stage-item.is-active .ls-stage-node {
    border-color: #3b82f6;
    background: #eff6ff;
    color: #2563eb;
}
.ls-stage-item.is-closed .ls-stage-node {
    border-color: #ef4444;
    background: #fef2f2;
    color: #dc2626;
}
.ls-stage-connector {
    flex: 0 0 22px;
    height: 2px;
    background: #e2e8f0;
    margin-top: 14px;
}
.ls-stage-connector.is-filled {
    background: #22c55e;
}
.ls-stage-body {
    min-width: 0;
    flex: 1 1 auto;
}
.ls-stage-label {
    font-size: 0.72rem;
    font-weight: 700;
    color: #0f172a;
    line-height: 1.25;
}
[data-bs-theme="dark"] .ls-stage-label {
    color: #f1f5f9;
}
.ls-stage-cap {
    font-size: 0.62rem;
    color: #64748b;
    margin-top: 0.1rem;
}
.ls-stage-dates {
    display: flex;
    flex-direction: column;
    gap: 0.12rem;
    margin-top: 0.2rem;
}
.ls-stage-date {
    font-size: 0.6rem;
    color: #94a3b8;
    line-height: 1.2;
}
.ls-expand-grid {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 0.75rem 1.25rem;
}
.ls-expand-col {
    display: flex;
    flex-direction: column;
    gap: 0.55rem;
}
.ls-expand-lbl {
    font-size: 0.62rem;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.03em;
    color: #64748b;
}
.ls-expand-val {
    font-size: 0.8rem;
    color: #0f172a;
    word-break: break-word;
}
[data-bs-theme="dark"] .ls-expand-val {
    color: #e2e8f0;
}
.ls-expand-footer {
    margin-top: 0.85rem;
    padding-top: 0.65rem;
    border-top: 1px solid #e2e8f0;
    display: flex;
    flex-wrap: wrap;
    justify-content: flex-end;
    align-items: center;
    gap: 0.4rem;
}
[data-bs-theme="dark"] .ls-expand-footer {
    border-top-color: #334155;
}
.ls-qe-modal {
    border: none;
    border-radius: 14px;
    overflow: visible;
    box-shadow: 0 24px 48px rgba(15, 23, 42, 0.18);
}
.ls-qe-modal-header {
    background: linear-gradient(120deg, #4f46e5 0%, #6366f1 42%, #7c3aed 100%);
    color: #fff;
    border-bottom: none;
    padding: 0.9rem 1.1rem;
}
.ls-qe-modal-header .modal-title {
    color: #fff;
    font-size: 1.05rem;
    font-weight: 700;
    margin-bottom: 0.15rem;
}
.ls-qe-subtitle {
    font-size: 0.78rem;
    font-weight: 600;
    opacity: 0.95;
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 0.4rem;
}
.ls-qe-modal-header .btn-close {
    filter: brightness(0) invert(1);
    opacity: 0.85;
}
.ls-qe-modal-body {
    background: #f8fafc;
    padding: 0.85rem 1rem 1rem;
}
.ls-qe-tabs {
    border-bottom: 1px solid #e2e8f0;
    gap: 0.25rem;
    flex-wrap: nowrap;
    overflow-x: auto;
}
.ls-qe-tabs .nav-link {
    border: none;
    border-radius: 8px 8px 0 0;
    color: #64748b;
    font-size: 0.76rem;
    font-weight: 700;
    padding: 0.45rem 0.7rem;
    white-space: nowrap;
}
.ls-qe-tabs .nav-link.active {
    color: #4338ca;
    background: #fff;
    box-shadow: inset 0 -2px 0 #6366f1;
}
.ls-qe-pane {
    background: #fff;
    border: 1px solid #e2e8f0;
    border-radius: 10px;
    padding: 0.75rem;
}
.ls-qe-pane-title {
    font-size: 0.72rem;
    font-weight: 800;
    text-transform: uppercase;
    letter-spacing: 0.04em;
    color: #6366f1;
    margin-bottom: 0.55rem;
}
.ls-qe-modal .form-label {
    font-size: 0.72rem;
    font-weight: 600;
    color: #475569;
    margin-bottom: 0.2rem;
}
.ls-qe-modal-footer {
    background: #fff;
    border-top: 1px solid #e2e8f0;
    padding: 0.65rem 1rem;
}
.ls-qe-open-full {
    font-size: 0.75rem;
}
@media (max-width: 767.98px) {
    .ls-expand-grid {
        grid-template-columns: 1fr;
    }
}
@media (max-width: 991.98px) {
    .ls-lead-card {
        flex-direction: column;
        align-items: stretch;
        gap: 0.85rem;
    }
    .ls-card-metrics {
        flex: none;
        grid-template-columns: repeat(2, minmax(0, 1fr));
    }
    .ls-card-actions {
        grid-template-columns: none;
        grid-auto-flow: column;
        grid-auto-columns: 32px;
        justify-content: flex-end;
        padding-top: 0.55rem;
        border-top: 1px dashed var(--border, #e2e8f0);
    }
    .ls-card-actions .btn {
        width: 32px;
        height: 32px;
    }
}
@media (max-width: 767.98px) {
    .ls-filter-card-v4 {
        padding: 0.65rem 0.75rem;
    }
    .ls-filter-top-row {
        flex-wrap: wrap;
    }
    .ls-search-box {
        flex: 1 1 100%;
    }
    .ls-date-controls {
        width: 100%;
        justify-content: flex-end;
    }
    .ls-filter-row.ls-filter-row-scroll {
        flex-wrap: nowrap;
        overflow-x: auto;
        -webkit-overflow-scrolling: touch;
        scrollbar-width: none;
        padding-bottom: 0.15rem;
    }
    .ls-filter-row.ls-filter-row-scroll::-webkit-scrollbar {
        display: none;
    }
    .ls-period-pills,
    .ls-tabs-wrap {
        flex-wrap: nowrap !important;
        min-width: max-content;
    }
    .ls-filter-dropdowns-row {
        gap: 0.35rem;
    }
    .ls-filter-dropdowns-row .ls-ms-filter {
        flex: 1 1 calc(50% - 0.35rem);
    }
    .ls-filter-dropdowns-row .ls-ms-btn {
        width: 100%;
        justify-content: space-between;
        display: flex;
        align-items: center;
    }
    .ls-filter-actions {
        width: 100%;
        border-top: 0;
        padding-top: 0.15rem;
    }
    .ls-filter-actions .ls-search-btn,
    .ls-filter-actions .ls-reset-btn {
        flex: 1 1 0;
    }
    .ls-sort-select {
        width: 100%;
        margin-left: 0;
    }
    .ls-cards-toolbar,
    .ls-pagination-bar {
        padding: 0.5rem 0.7rem;
    }
}
@media (max-width: 575.98px) {
    .ls-card-metrics {
        grid-template-columns: 1fr;
    }
}
.ls-pagination-bar {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 0.65rem;
    padding: 0.7rem 0.95rem;
    margin-top: 0.85rem;
    background: var(--bg-surface, #ffffff);
    border: 1px solid var(--border, #e2e8f0);
    border-radius: 12px;
    font-size: 0.78rem;
}
[data-bs-theme="dark"] .ls-pagination-bar {
    background: #131824;
    border-color: #273043;
}
.ls-pagination-bar .pagination {
    margin-bottom: 0;
    gap: 0.25rem;
}
.ls-pagination-bar .page-link {
    border-radius: 8px;
    font-size: 0.76rem;
    font-weight: 600;
    color: var(--text-secondary, #475569);
    border-color: var(--border, #e2e8f0);
    padding: 0.3rem 0.65rem;
}
.ls-pagination-bar .page-item.active .page-link {
    background-color: var(--primary, #6d45f9);
    border-color: var(--primary, #6d45f9);
    color: #ffffff;
}
.ls-cards-empty,
.ls-cards-loading {
    text-align: center;
    padding: 2.5rem 1rem;
    background: var(--bg-surface, #ffffff);
    border: 1px dashed var(--border, #cbd5e1);
    border-radius: 12px;
    color: var(--text-muted, #64748b);
}
[data-bs-theme="dark"] .ls-cards-empty,
[data-bs-theme="dark"] .ls-cards-loading {
    background: #131824;
    border-color: #273043;
    color: #94a3b8;
}
.ls-inline-input {
    min-width: 95px;
    height: 26px;
    font-size: 0.74rem;
    padding: 0.12rem 0.35rem;
}
.ls-wrap-cell {
    max-width: 220px;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}
.ls-action-btns {
    display: inline-flex;
    align-items: center;
    gap: 0.25rem;
}
.bg-indigo-subtle {
    background-color: #eef2ff !important;
}
.ls-ms-filter {
    position: relative;
}
.ls-ms-btn {
    height: 34px;
    min-height: 34px;
    font-size: 0.8rem;
    padding: 0 0.7rem;
    background: var(--surface, #fff);
    border: 1px solid #d5d1de;
    color: #241f33;
    display: inline-flex;
    align-items: center;
    gap: 0.35rem;
    max-width: 210px;
    border-radius: 8px;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}
.ls-ms-btn:hover {
    border-color: #4f46e5;
}
.ls-ms-btn.active {
    background: #eef2ff;
    border-color: #4f46e5;
    color: #312e81;
    font-weight: 650;
}
.ls-ms-menu {
    min-width: 245px;
    max-width: 295px;
    z-index: 1060;
    background-color: #ffffff;
    border: 1px solid #cbd5e1;
    border-radius: 12px;
    padding: 0.55rem !important;
    color: #1e293b;
}
.ls-ms-menu .ls-ms-search {
    height: 30px !important;
    min-height: 30px !important;
    padding: 0.25rem 0.55rem !important;
    margin-bottom: 0.4rem !important;
    border-radius: 8px !important;
    font-size: 0.78rem !important;
    background-color: #f8fafc;
    border: 1px solid #cbd5e1;
    color: #0f172a;
    box-shadow: none !important;
}
.ls-ms-menu .ls-ms-search:focus {
    background-color: #ffffff;
    border-color: var(--primary, #6d45f9);
    box-shadow: 0 0 0 2px rgba(109, 69, 249, 0.14) !important;
}
.ls-ms-actions {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 0.5rem;
    padding: 0.1rem 0.15rem 0.38rem;
    margin-bottom: 0.32rem;
    border-bottom: 1px solid #eef2f6;
}
.ls-ms-actions .ls-ms-select-all,
.ls-ms-actions .ls-ms-clear {
    height: auto !important;
    min-height: 0 !important;
    padding: 0.16rem 0.45rem !important;
    margin: 0 !important;
    border: none !important;
    border-radius: 6px !important;
    box-shadow: none !important;
    font-size: 0.73rem !important;
    font-weight: 600 !important;
    line-height: 1.25 !important;
    display: inline-flex !important;
    align-items: center !important;
    text-decoration: none !important;
    background: transparent !important;
}
.ls-ms-actions .ls-ms-select-all {
    color: var(--primary, #6d45f9) !important;
}
.ls-ms-actions .ls-ms-select-all:hover {
    background: rgba(109, 69, 249, 0.08) !important;
}
.ls-ms-actions .ls-ms-clear {
    color: #dc2626 !important;
}
.ls-ms-actions .ls-ms-clear:hover {
    background: rgba(220, 38, 38, 0.08) !important;
}
.ls-ms-list {
    max-height: 220px;
    overflow-y: auto;
    font-size: 0.78rem;
    padding-right: 0.25rem;
    padding-bottom: 0.2rem;
}
.ls-ms-item {
    display: flex;
    align-items: center;
    gap: 0.45rem;
    padding: 0.3rem 0.42rem;
    border-radius: 6px;
    cursor: pointer;
    user-select: none;
    color: #1e293b;
    transition: background-color 0.12s ease;
}
.ls-ms-item:hover {
    background: rgba(109, 69, 249, 0.08);
}
.ls-ms-item:has(.ls-ms-cb:checked) {
    background: rgba(109, 69, 249, 0.09);
    font-weight: 600;
}
.ls-ms-item input[type="checkbox"] {
    margin: 0;
    cursor: pointer;
    flex-shrink: 0;
}
.ls-ms-empty {
    padding: 0.65rem 0.4rem;
    text-align: center;
    font-size: 0.74rem;
    color: #64748b;
}
.ls-ms-group-hdr {
    font-size: 0.66rem;
    font-weight: 700;
    text-transform: uppercase;
    color: #64748b;
    padding: 0.28rem 0.35rem 0.12rem;
}
[data-bs-theme="dark"] .ls-ms-menu {
    background-color: #1e293b;
    border-color: #334155;
    color: #f8fafc;
}
[data-bs-theme="dark"] .ls-ms-menu .ls-ms-search {
    background-color: #0f172a;
    border-color: #475569;
    color: #f8fafc;
}
[data-bs-theme="dark"] .ls-ms-actions {
    border-bottom-color: #334155;
}
[data-bs-theme="dark"] .ls-ms-actions .ls-ms-select-all {
    color: #a78bfa !important;
}
[data-bs-theme="dark"] .ls-ms-actions .ls-ms-clear {
    color: #f87171 !important;
}
[data-bs-theme="dark"] .ls-ms-item {
    color: #f8fafc;
}
[data-bs-theme="dark"] .ls-ms-item:hover {
    background: #334155;
}
[data-bs-theme="dark"] .ls-ms-item:has(.ls-ms-cb:checked) {
    background: rgba(109, 69, 249, 0.24);
}
[data-bs-theme="dark"] .ls-ms-empty {
    color: #94a3b8;
}
[data-bs-theme="dark"] .ls-ms-group-hdr {
    color: #94a3b8;
}
#lsColVisMenu {
    min-width: 230px;
    background-color: #ffffff;
    border: 1px solid #e2e8f0;
    color: #0f172a;
    box-shadow: 0 12px 32px rgba(15, 23, 42, 0.12);
    z-index: 1060;
}
.ls-colvis-list {
    max-height: 260px;
    overflow-y: auto;
    font-size: 0.76rem;
}
.ls-colvis-item {
    display: flex;
    align-items: center;
    gap: 0.4rem;
    padding: 0.22rem 0.35rem;
    border-radius: 4px;
    cursor: pointer;
    color: #e2e8f0;
}
.ls-colvis-item:hover {
    background-color: #212534;
}
#lsKanbanContainer {
    background-color: #101923;
    border: 1px solid #303e4e;
    border-radius: 0.5rem;
    padding: 0.75rem;
    color: #e2e8f0;
}
#lsKanbanContainer .pl-toolbar {
    background: #16212e;
    border: 1px solid #303e4e;
    margin-bottom: 0.65rem;
    color: #cbd5e1;
}
#lsKanbanContainer .pl-showing-text,
#lsKanbanContainer .pl-showing-count {
    color: #cbd5e1;
}
#lsKanbanContainer .pl-drag-instruction {
    background: #233347;
    color: #c6dbef;
    border: 1px solid #374b60;
}
#lsKanbanContainer .pl-col {
    --stage-accent: color-mix(in srgb, var(--stage-color) 48%, #b6c6d3);
    background: #16212e;
    border: 1px solid #303e4e;
}
#lsKanbanContainer .pl-col-head {
    background: #1b2938 !important;
    border-top-color: var(--stage-accent) !important;
    border-bottom: 1px solid #303e4e;
}
#lsKanbanContainer .pl-col-icon,
#lsKanbanContainer .pl-stage-count,
#lsKanbanContainer .pl-empty-bubble {
    color: var(--stage-accent);
    background: #243244 !important;
    border: 1px solid #354456 !important;
}
#lsKanbanContainer .pl-col-title {
    color: #f8fafc;
}
#lsKanbanContainer .pl-col-desc {
    color: #94a3b8;
}
#lsKanbanContainer .pl-col-body {
    background: #16212e;
}
#lsKanbanContainer .pl-col-body.is-drop-target {
    background: rgba(109, 69, 249, 0.12);
    outline: 2px dashed #8b5cf6;
}
#lsKanbanContainer .pl-card {
    background: #223041 !important;
    border: 1px solid #384859 !important;
    border-left: 3px solid var(--stage-accent) !important;
    box-shadow: 0 2px 5px rgb(0 0 0 / 14%) !important;
    color: #e2e8f0;
}
#lsKanbanContainer .pl-card:hover {
    background: #283849 !important;
    border-color: #5d7186 !important;
    border-left-color: var(--stage-accent) !important;
}
#lsKanbanContainer .pl-card-title,
#lsKanbanContainer .pl-card-title a {
    color: #f8fafc;
}
#lsKanbanContainer .pl-card-title:hover,
#lsKanbanContainer .pl-card-title a:hover {
    color: #c6dbef;
}
#lsKanbanContainer .pl-card-sub,
#lsKanbanContainer .pl-card-meta,
#lsKanbanContainer .pl-card-date,
#lsKanbanContainer .pl-empty-text {
    color: #94a3b8;
}
#lsKanbanContainer .pl-card-sub i,
#lsKanbanContainer .pl-action-icon-btn {
    color: #94a3b8;
}
#lsKanbanContainer .pl-action-icon-btn:hover {
    color: #f8fafc;
    background: #334155;
}
#lsKanbanContainer .pl-badge-phone {
    background-color: #334155;
    color: #f8fafc;
    border-color: #475569;
}
#lsKanbanContainer .pl-badge-loan {
    background: #243e41 !important;
    color: #b4e3d9 !important;
    border-color: #39595b !important;
}
#lsKanbanContainer .pl-badge-type {
    background-color: #334155;
    color: #cbd5e1;
    border-color: #475569;
}
#lsKanbanContainer .pl-badge-rework {
    background-color: #450a0a;
    color: #fca5a5;
    border-color: #b91c1c;
}
#lsKanbanContainer .pl-card-detail .bg-light {
    background-color: #16212e !important;
    color: #cbd5e1 !important;
    border-color: #2d3348 !important;
}
#lsKanbanContainer .pl-card .text-muted,
#lsKanbanContainer .pl-card .text-secondary {
    color: #94a3b8 !important;
}
#lsKanbanContainer .pl-card-footer {
    border-top-color: #2d3348;
    color: #94a3b8;
}
#lsKanbanContainer .pl-load-more-btn {
    color: #cbd5e1;
    border-color: #2d3348;
}
#lsKanbanContainer .pl-load-more-btn:hover {
    background: #2b3148;
    color: #fff;
}
</style>

<nav aria-label="breadcrumb">
    <ol class="breadcrumb mb-2">
        <li class="breadcrumb-item"><a href="<?= url('dashboard.php') ?>">Home</a></li>
        <li class="breadcrumb-item"><a href="<?= htmlspecialchars($sheetUrl, ENT_QUOTES, 'UTF-8') ?>">Leads</a></li>
        <li class="breadcrumb-item active" aria-current="page"><?= $isSalesMode ? 'Sales Leads' : 'Login Entry Sheet' ?></li>
    </ol>
</nav>

<div class="crm-module-header">
    <div>
        <div class="crm-module-header-title">
            <i class="bi <?= $isSalesMode ? 'bi-person-lines-fill' : 'bi-file-earmark-spreadsheet' ?> text-primary"></i>
            <h1><?= $isSalesMode ? 'Sales Leads Sheet' : 'Login Entry Sheet' ?></h1>
        </div>
        <p class="crm-module-header-desc"><?= $isSalesMode
            ? 'Active sales pipeline, follow-ups, doc pickup, rework loop, and login queue handoff'
            : '21-column operational sheet with live queue tabs, rework loop, multi-bank cloning, and finality lock' ?></p>
    </div>
    <div class="crm-module-header-actions">
        <div class="btn-group btn-group-sm" role="group" aria-label="Leads View Toggle">
            <button type="button" id="lsViewSheetBtn" class="btn <?= $activeView === 'sheet' ? 'btn-primary active' : 'btn-secondary' ?>">
                <i class="bi bi-file-earmark-spreadsheet"></i> <?= $isSalesMode ? 'Sales Sheet' : 'Login Entry Sheet' ?>
            </button>
            <button type="button" id="lsViewKanbanBtn" class="btn <?= $activeView === 'kanban' ? 'btn-primary active' : 'btn-secondary' ?>">
                <i class="bi bi-kanban"></i> Kanban Board
            </button>
        </div>
        <?php if ($canExport): ?>
        <button type="button" id="lsExportExcelBtn" class="btn btn-outline-success btn-sm" title="Export all filtered rows to Excel">
            <i class="bi bi-file-earmark-excel me-1"></i>Export Excel
        </button>
        <?php endif; ?>
        <?php if (can('manage_leads')): ?>
        <a href="<?= url('modules/leads/lead_view.php') ?>" class="btn btn-success btn-sm">
            <i class="bi bi-plus-lg"></i> + Add New Lead
        </a>
        <?php endif; ?>
    </div>
</div>

<?php
$lsUnit = static function (array $summary, string $key): string {
    return ((int)($summary[$key] ?? 0) === 1) ? 'lead' : 'leads';
};
?>
<div class="ls-kpi-head">
    <span class="ls-kpi-period" id="lsKpiPeriod">Amounts and lead counts · <?= htmlspecialchars((string)($leadDateFilter['label'] ?? 'This Month'), ENT_QUOTES, 'UTF-8') ?></span>
</div>
<?php if ($isSalesMode): ?>
<div class="ls-kpi-bar ls-kpi-bar-6" id="lsKpiBar">
    <div class="ls-kpi-card">
        <span class="ls-kpi-label">Total Sales</span>
        <span class="ls-kpi-amt" id="kpiTotalAmt"><?= htmlspecialchars((string)($kpiSummary['total_volume_formatted'] ?? '₹0'), ENT_QUOTES, 'UTF-8') ?></span>
        <span class="ls-kpi-val"><span id="kpiTotalLeads"><?= number_format((int)($kpiSummary['total'] ?? 0)) ?></span> <span class="ls-kpi-unit"><?= $lsUnit($kpiSummary, 'total') ?></span></span>
    </div>
    <div class="ls-kpi-card">
        <span class="ls-kpi-label"><?= htmlspecialchars($salesStageMeta['NEW']['label'] ?? 'New', ENT_QUOTES, 'UTF-8') ?></span>
        <span class="ls-kpi-amt" id="kpiSalesNewAmt"><?= htmlspecialchars((string)($kpiSummary['sales_new_volume_formatted'] ?? '₹0'), ENT_QUOTES, 'UTF-8') ?></span>
        <span class="ls-kpi-val"><span id="kpiSalesNew"><?= number_format((int)($kpiSummary['sales_new'] ?? 0)) ?></span> <span class="ls-kpi-unit"><?= $lsUnit($kpiSummary, 'sales_new') ?></span></span>
    </div>
    <div class="ls-kpi-card">
        <span class="ls-kpi-label"><?= htmlspecialchars($salesStageMeta['FOLLOWUP']['label'] ?? 'Follow-up', ENT_QUOTES, 'UTF-8') ?></span>
        <span class="ls-kpi-amt" id="kpiSalesFollowupAmt"><?= htmlspecialchars((string)($kpiSummary['sales_followup_volume_formatted'] ?? '₹0'), ENT_QUOTES, 'UTF-8') ?></span>
        <span class="ls-kpi-val"><span id="kpiSalesFollowup"><?= number_format((int)($kpiSummary['sales_followup'] ?? 0)) ?></span> <span class="ls-kpi-unit"><?= $lsUnit($kpiSummary, 'sales_followup') ?></span></span>
    </div>
    <div class="ls-kpi-card">
        <span class="ls-kpi-label"><?= htmlspecialchars($salesStageMeta['DOC_PICKUP']['label'] ?? 'Doc Pickup', ENT_QUOTES, 'UTF-8') ?></span>
        <span class="ls-kpi-amt" id="kpiSalesDocPickupAmt"><?= htmlspecialchars((string)($kpiSummary['sales_doc_pickup_volume_formatted'] ?? '₹0'), ENT_QUOTES, 'UTF-8') ?></span>
        <span class="ls-kpi-val"><span id="kpiSalesDocPickup"><?= number_format((int)($kpiSummary['sales_doc_pickup'] ?? 0)) ?></span> <span class="ls-kpi-unit"><?= $lsUnit($kpiSummary, 'sales_doc_pickup') ?></span></span>
    </div>
    <div class="ls-kpi-card">
        <span class="ls-kpi-label"><?= htmlspecialchars($salesStageMeta['REWORK']['label'] ?? 'Rework', ENT_QUOTES, 'UTF-8') ?></span>
        <span class="ls-kpi-amt" id="kpiReworkAmt"><?= htmlspecialchars((string)($kpiSummary['rework_volume_formatted'] ?? '₹0'), ENT_QUOTES, 'UTF-8') ?></span>
        <span class="ls-kpi-val"><span id="kpiRework"><?= number_format((int)($kpiSummary['rework'] ?? 0)) ?></span> <span class="ls-kpi-unit"><?= $lsUnit($kpiSummary, 'rework') ?></span></span>
    </div>
    <div class="ls-kpi-card">
        <span class="ls-kpi-label"><?= htmlspecialchars($salesStageMeta['REJECT']['label'] ?? 'Rejected', ENT_QUOTES, 'UTF-8') ?></span>
        <span class="ls-kpi-amt" id="kpiSalesRejectedAmt"><?= htmlspecialchars((string)($kpiSummary['sales_rejected_volume_formatted'] ?? '₹0'), ENT_QUOTES, 'UTF-8') ?></span>
        <span class="ls-kpi-val"><span id="kpiSalesRejected"><?= number_format((int)($kpiSummary['sales_rejected'] ?? 0)) ?></span> <span class="ls-kpi-unit"><?= $lsUnit($kpiSummary, 'sales_rejected') ?></span></span>
    </div>
</div>
<?php else: ?>
<div class="ls-kpi-bar ls-kpi-bar-6" id="lsKpiBar">
    <div class="ls-kpi-card">
        <span class="ls-kpi-label">Total Leads</span>
        <span class="ls-kpi-amt" id="kpiTotalAmt"><?= htmlspecialchars((string)($kpiSummary['total_volume_formatted'] ?? '₹0'), ENT_QUOTES, 'UTF-8') ?></span>
        <span class="ls-kpi-val"><span id="kpiTotalLeads"><?= number_format((int)($kpiSummary['total'] ?? 0)) ?></span> <span class="ls-kpi-unit"><?= $lsUnit($kpiSummary, 'total') ?></span></span>
    </div>
    <div class="ls-kpi-card">
        <span class="ls-kpi-label">Login Queue</span>
        <span class="ls-kpi-amt" id="kpiLoginQueueAmt"><?= htmlspecialchars((string)($kpiSummary['login_queue_volume_formatted'] ?? '₹0'), ENT_QUOTES, 'UTF-8') ?></span>
        <span class="ls-kpi-val"><span id="kpiLoginQueue"><?= number_format((int)($kpiSummary['login_queue'] ?? 0)) ?></span> <span class="ls-kpi-unit"><?= $lsUnit($kpiSummary, 'login_queue') ?></span></span>
    </div>
    <div class="ls-kpi-card">
        <span class="ls-kpi-label">In Login / Bank UW</span>
        <span class="ls-kpi-amt" id="kpiInLoginUwAmt"><?= htmlspecialchars((string)($kpiSummary['in_login_uw_volume_formatted'] ?? '₹0'), ENT_QUOTES, 'UTF-8') ?></span>
        <span class="ls-kpi-val"><span id="kpiInLoginUw"><?= number_format((int)($kpiSummary['in_login_uw'] ?? 0)) ?></span> <span class="ls-kpi-unit"><?= $lsUnit($kpiSummary, 'in_login_uw') ?></span></span>
    </div>
    <div class="ls-kpi-card">
        <span class="ls-kpi-label">Sanctioned</span>
        <span class="ls-kpi-amt" id="kpiSanctionedAmt"><?= htmlspecialchars((string)($kpiSummary['sanctioned_volume_formatted'] ?? '₹0'), ENT_QUOTES, 'UTF-8') ?></span>
        <span class="ls-kpi-val"><span id="kpiSanctioned"><?= number_format((int)($kpiSummary['sanctioned'] ?? 0)) ?></span> <span class="ls-kpi-unit"><?= $lsUnit($kpiSummary, 'sanctioned') ?></span></span>
    </div>
    <div class="ls-kpi-card">
        <span class="ls-kpi-label">Disbursed</span>
        <span class="ls-kpi-amt" id="kpiDisbursedAmt"><?= htmlspecialchars((string)($kpiSummary['disbursed_volume_formatted'] ?? '₹0'), ENT_QUOTES, 'UTF-8') ?></span>
        <span class="ls-kpi-val"><span id="kpiDisbursed"><?= number_format((int)($kpiSummary['disbursed'] ?? 0)) ?></span> <span class="ls-kpi-unit"><?= $lsUnit($kpiSummary, 'disbursed') ?></span></span>
    </div>
    <div class="ls-kpi-card">
        <span class="ls-kpi-label">Rejected</span>
        <span class="ls-kpi-amt" id="kpiRejectedAmt"><?= htmlspecialchars((string)($kpiSummary['rejected_volume_formatted'] ?? '₹0'), ENT_QUOTES, 'UTF-8') ?></span>
        <span class="ls-kpi-val"><span id="kpiRejected"><?= number_format((int)($kpiSummary['rejected'] ?? 0)) ?></span> <span class="ls-kpi-unit"><?= $lsUnit($kpiSummary, 'rejected') ?></span></span>
    </div>
</div>
<?php endif; ?>

<!-- Filter Card Matching Reference Design -->
<div class="ls-filter-card-v4 ls-filter-bar">
    <!-- Left Decorative Illustration -->
    <div class="ls-filter-art" aria-hidden="true">
        <svg width="86" height="86" viewBox="0 0 96 96" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path d="M16 74V62M28 74V52M40 74V44M52 74V36M64 74V28" stroke="#6D45F9" stroke-opacity="0.35" stroke-width="6" stroke-linecap="round"/>
            <path d="M16 42C28 34 40 24 62 16" stroke="#6D45F9" stroke-opacity="0.55" stroke-width="2.5" stroke-linecap="round"/>
            <path d="M55 15L63 16L60 23" stroke="#6D45F9" stroke-opacity="0.55" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"/>
            <circle cx="67" cy="40" r="11" fill="#DDD6FE" stroke="#6D45F9" stroke-opacity="0.7" stroke-width="2"/>
            <path d="M62 42L65 39L68 41L72 37" stroke="#5B37C9" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/>
        </svg>
    </div>

    <!-- Center 3-Row Filters -->
    <div class="ls-filter-center">
        <input type="hidden" id="lsFilterRange" value="<?= htmlspecialchars($leadDateFilter['range'], ENT_QUOTES, 'UTF-8') ?>">

        <!-- Row 1: Select Period -->
        <div class="ls-filter-row ls-filter-row-scroll">
            <span class="ls-filter-row-label">Select Period:</span>
            <div class="ls-period-pills" id="lsPeriodPills">
                <?php
                $periodOptions = [
                    'all' => ['label' => 'All Time', 'icon' => 'bi-clock'],
                    'this_month' => ['label' => 'This Month', 'icon' => 'bi-calendar3'],
                    'last_month' => ['label' => 'Last Month', 'icon' => 'bi-calendar3'],
                    'today' => ['label' => 'Today', 'icon' => 'bi-calendar-event'],
                    'yesterday' => ['label' => 'Yesterday', 'icon' => 'bi-calendar-event'],
                    'last7' => ['label' => 'Last 7 Days', 'icon' => 'bi-calendar-week'],
                    'last30' => ['label' => 'Last 30 Days', 'icon' => 'bi-calendar-month'],
                    'custom' => ['label' => 'Custom Range', 'icon' => 'bi-calendar-range'],
                ];
                foreach ($periodOptions as $pVal => $pCfg):
                    $pActive = ($leadDateFilter['range'] === $pVal) ? ' active' : '';
                ?>
                <button type="button" class="ls-period-pill<?= $pActive ?>" data-range="<?= htmlspecialchars($pVal, ENT_QUOTES, 'UTF-8') ?>">
                    <i class="bi <?= htmlspecialchars($pCfg['icon'], ENT_QUOTES, 'UTF-8') ?>"></i>
                    <span><?= htmlspecialchars($pCfg['label'], ENT_QUOTES, 'UTF-8') ?></span>
                    <?php if ($pVal === 'custom'): ?><i class="bi bi-chevron-down" style="font-size:0.65rem;"></i><?php endif; ?>
                </button>
                <?php endforeach; ?>
            </div>
            <div class="<?= $leadDateFilter['range'] === 'custom' ? 'd-inline-flex' : 'd-none' ?> align-items-center gap-1" id="lsCustomDateFromWrap">
                <input type="date" id="lsFilterFrom" class="form-control form-control-sm ls-date-input" value="<?= htmlspecialchars($leadDateFilter['from'], ENT_QUOTES, 'UTF-8') ?>" title="From Date">
            </div>
            <div class="<?= $leadDateFilter['range'] === 'custom' ? 'd-inline-flex' : 'd-none' ?> align-items-center gap-1" id="lsCustomDateToWrap">
                <input type="date" id="lsFilterTo" class="form-control form-control-sm ls-date-input" value="<?= htmlspecialchars($leadDateFilter['to'], ENT_QUOTES, 'UTF-8') ?>" title="To Date">
            </div>
        </div>

        <!-- Row 2: Select Queue -->
        <div class="ls-filter-row ls-filter-row-scroll">
            <span class="ls-filter-row-label">Select Queue:</span>
            <div class="ls-tabs-wrap mb-0" id="lsQueueTabs">
            <?php if ($isSalesMode): ?>
                <button type="button" class="ls-tab-btn <?= $activeTab === 'sales_all' ? 'active' : '' ?>" data-tab="sales_all">
                    <i class="bi bi-grid"></i> All Sales <span class="ls-tab-badge" id="tabCount_sales_all">0</span>
                </button>
                <button type="button" class="ls-tab-btn <?= $activeTab === 'sales_new' ? 'active' : '' ?>" data-tab="sales_new">
                    <i class="bi bi-person-badge"></i> <?= htmlspecialchars($salesStageMeta['NEW']['label'] ?? 'New', ENT_QUOTES, 'UTF-8') ?> <span class="ls-tab-badge" id="tabCount_sales_new">0</span>
                </button>
                <button type="button" class="ls-tab-btn <?= $activeTab === 'sales_followup' ? 'active' : '' ?>" data-tab="sales_followup">
                    <i class="bi bi-arrow-repeat"></i> <?= htmlspecialchars($salesStageMeta['FOLLOWUP']['label'] ?? 'Follow-up', ENT_QUOTES, 'UTF-8') ?> <span class="ls-tab-badge" id="tabCount_sales_followup">0</span>
                </button>
                <button type="button" class="ls-tab-btn <?= $activeTab === 'sales_doc_pickup' ? 'active' : '' ?>" data-tab="sales_doc_pickup">
                    <i class="bi bi-file-earmark-check"></i> <?= htmlspecialchars($salesStageMeta['DOC_PICKUP']['label'] ?? 'Doc Pickup', ENT_QUOTES, 'UTF-8') ?> <span class="ls-tab-badge" id="tabCount_sales_doc_pickup">0</span>
                </button>
                <button type="button" class="ls-tab-btn <?= $activeTab === 'rework' ? 'active' : '' ?>" data-tab="rework">
                    <i class="bi bi-arrow-counterclockwise"></i> <?= htmlspecialchars($salesStageMeta['REWORK']['label'] ?? 'Rework', ENT_QUOTES, 'UTF-8') ?> <span class="ls-tab-badge" id="tabCount_rework">0</span>
                </button>
                <button type="button" class="ls-tab-btn <?= $activeTab === 'sales_rejected' ? 'active' : '' ?>" data-tab="sales_rejected">
                    <i class="bi bi-x-circle"></i> <?= htmlspecialchars($salesStageMeta['REJECT']['label'] ?? 'Reject', ENT_QUOTES, 'UTF-8') ?> <span class="ls-tab-badge" id="tabCount_sales_rejected">0</span>
                </button>
            <?php else: ?>
                <button type="button" class="ls-tab-btn <?= $activeTab === 'login_all' ? 'active' : '' ?>" data-tab="login_all">
                    <i class="bi bi-grid"></i> All Cases <span class="ls-tab-badge" id="tabCount_login_all">0</span>
                </button>
                <button type="button" class="ls-tab-btn <?= $activeTab === 'login_queue' ? 'active' : '' ?>" data-tab="login_queue">
                    <i class="bi bi-inbox"></i> Login Queue <span class="ls-tab-badge" id="tabCount_login_queue">0</span>
                </button>
                <button type="button" class="ls-tab-btn <?= $activeTab === 'login_cases' ? 'active' : '' ?>" data-tab="login_cases">
                    <i class="bi bi-bank"></i> Login &amp; Cases <span class="ls-tab-badge" id="tabCount_login_cases">0</span>
                </button>
                <button type="button" class="ls-tab-btn <?= $activeTab === 'hold_abnd' ? 'active' : '' ?>" data-tab="hold_abnd">
                    <i class="bi bi-pause-circle"></i> Hold (A.B.N.D) <span class="ls-tab-badge" id="tabCount_hold_abnd">0</span>
                </button>
                <button type="button" class="ls-tab-btn <?= $activeTab === 'sanctioned' ? 'active' : '' ?>" data-tab="sanctioned">
                    <i class="bi bi-patch-check"></i> Sanctioned <span class="ls-tab-badge" id="tabCount_sanctioned">0</span>
                </button>
                <button type="button" class="ls-tab-btn <?= $activeTab === 'disbursed' ? 'active' : '' ?>" data-tab="disbursed">
                    <i class="bi bi-cash-coin"></i> Disbursed <span class="ls-tab-badge" id="tabCount_disbursed">0</span>
                </button>
                <button type="button" class="ls-tab-btn <?= $activeTab === 'rejected' ? 'active' : '' ?>" data-tab="rejected">
                    <i class="bi bi-x-circle"></i> Rejected <span class="ls-tab-badge" id="tabCount_rejected">0</span>
                </button>
            <?php endif; ?>
            </div>
        </div>

        <!-- Row 3: Dropdown Filters + Compact Search Input -->
        <div class="ls-filter-dropdowns-row">
            <?php
            $renderMsFilter = static function (string $key, string $defaultLabel, string $countLabel, array $items, array $selectedValues): void {
                $cnt = count($selectedValues);
                $btnLabel = $cnt > 0 ? ($countLabel . ' (' . $cnt . ')') : $defaultLabel;
                $activeCls = $cnt > 0 ? ' active' : '';
            ?>
            <div class="dropdown ls-ms-filter" data-filter-key="<?= htmlspecialchars($key, ENT_QUOTES, 'UTF-8') ?>" data-default-label="<?= htmlspecialchars($defaultLabel, ENT_QUOTES, 'UTF-8') ?>" data-count-label="<?= htmlspecialchars($countLabel, ENT_QUOTES, 'UTF-8') ?>">
                <button type="button" class="btn btn-sm dropdown-toggle ls-ms-btn<?= $activeCls ?>" data-bs-toggle="dropdown" data-bs-auto-close="outside" aria-expanded="false">
                    <?= htmlspecialchars($btnLabel, ENT_QUOTES, 'UTF-8') ?>
                </button>
                <div class="dropdown-menu ls-ms-menu shadow-lg">
                    <input type="text" class="form-control form-control-sm ls-ms-search" placeholder="Search...">
                    <div class="ls-ms-actions">
                        <button type="button" class="btn btn-link btn-sm ls-ms-select-all">Select All</button>
                        <button type="button" class="btn btn-link btn-sm ls-ms-clear">Clear</button>
                    </div>
                    <div class="ls-ms-list">
                        <?php foreach ($items as $item): ?>
                            <?php if (!empty($item['group'])): ?>
                                <div class="ls-ms-group-hdr"><?= htmlspecialchars((string)$item['group'], ENT_QUOTES, 'UTF-8') ?></div>
                                <?php continue; ?>
                            <?php endif; ?>
                            <?php
                            $val = (string)($item['value'] ?? '');
                            $lbl = (string)($item['label'] ?? $val);
                            $isChk = in_array($item['cmp'] ?? $val, $selectedValues, true);
                            ?>
                            <label class="ls-ms-item" data-search="<?= htmlspecialchars(strtolower($lbl), ENT_QUOTES, 'UTF-8') ?>">
                                <input type="checkbox" class="form-check-input ls-ms-cb" value="<?= htmlspecialchars($val, ENT_QUOTES, 'UTF-8') ?>"<?= $isChk ? ' checked' : '' ?>>
                                <span class="text-truncate"><?= htmlspecialchars($lbl, ENT_QUOTES, 'UTF-8') ?></span>
                            </label>
                        <?php endforeach; ?>
                        <div class="ls-ms-empty d-none">No matches found</div>
                    </div>
                </div>
            </div>
            <?php
            };

            $bankItems = array_map(static fn (string $bn): array => ['value' => $bn, 'label' => $bn], $bankFilterOptions);
            $renderMsFilter('bank', 'All Banks', 'Bank', $bankItems, $prefillBanks);

            $statusItems = [];
            if ($isSalesMode) {
                $statusItems[] = ['group' => 'Sales Stage'];
                foreach ($salesStageOptions as $sg) {
                    $statusItems[] = ['value' => $sg, 'cmp' => strtoupper($sg), 'label' => (string)($salesStageMeta[$sg]['label'] ?? $sg)];
                }
            } else {
                $statusItems[] = ['group' => 'Login / Case Status'];
                foreach ($caseStatusOptions as $st) {
                    $statusItems[] = ['value' => $st, 'cmp' => strtoupper($st), 'label' => (string)($caseStatusMeta[$st]['label'] ?? $st)];
                }
            }
            $renderMsFilter('status', 'All Statuses', 'Status', $statusItems, $prefillStatuses);

            $officerItems = array_map(static fn (array $u): array => ['value' => (string)(int)$u['ID'], 'cmp' => (int)$u['ID'], 'label' => (string)$u['NAME']], $officerOptions);
            $renderMsFilter('officer_id', 'All Officers', 'Officer', $officerItems, $prefillOfficerIds);

            $teamItems = array_map(static fn (array $tm): array => ['value' => (string)(int)$tm['ID'], 'cmp' => (int)$tm['ID'], 'label' => (string)$tm['TEAM_NAME']], $teamOptions);
            $renderMsFilter('team_id', 'All Teams', 'Team', $teamItems, $prefillTeamIds);

            $loanTypeItems = array_map(static fn (string $lt): array => ['value' => $lt, 'label' => $lt], $loanTypeFilterOptions);
            $renderMsFilter('loan_type', 'All Types', 'Type', $loanTypeItems, $prefillLoanTypes);
            ?>
            <div class="ls-inline-search-wrap">
                <i class="bi bi-search"></i>
                <input type="text" id="lsFilterSearch" class="form-control" value="<?= htmlspecialchars($prefillSearch, ENT_QUOTES, 'UTF-8') ?>" placeholder="Search name, mobile, ID...">
            </div>
            <div class="ls-filter-actions">
                <button type="button" id="lsSearchBtn" class="btn ls-search-btn">
                    <i class="bi bi-search"></i> Search
                </button>
                <button type="button" id="lsResetFiltersBtn" class="btn ls-reset-btn">
                    <i class="bi bi-arrow-clockwise"></i> Reset
                </button>
            </div>
        </div>
    </div>
</div>

<!-- Card-Based Lead List (Max 50 per page) -->
<div class="<?= $activeView === 'kanban' ? 'd-none' : '' ?>" id="leadSheetTableCard">
    <div class="ls-cards-toolbar" id="lsCardsToolbar">
        <div class="d-flex align-items-center gap-2">
            <span id="lsCardsSummaryText" class="fw-semibold">Loading leads...</span>
        </div>
        <div class="d-flex flex-wrap align-items-center gap-2">
            <select id="lsSortSelect" class="form-select form-select-sm" style="width:auto;min-width:155px;border-radius:8px;" title="Sort Leads">
                <option value="updated_desc">Sort: Latest Updated</option>
                <option value="date_desc">Sort: Login Date (Newest)</option>
                <option value="date_asc">Sort: Login Date (Oldest)</option>
                <option value="name_asc">Sort: Customer Name (A-Z)</option>
                <option value="amount_desc">Sort: Loan Amount (High-Low)</option>
            </select>
            <label for="lsPerPageSelect" class="small text-muted mb-0">Show</label>
            <select id="lsPerPageSelect" class="form-select form-select-sm" style="width:auto;min-width:70px;border-radius:8px;">
                <option value="10">10</option>
                <option value="25">25</option>
                <option value="50" selected>50</option>
            </select>
            <span class="small text-muted">per page</span>
        </div>
    </div>

    <div id="lsCardsLoading" class="ls-cards-loading d-none">
        <div class="spinner-border spinner-border-sm text-primary me-2" role="status"></div>
        <span>Loading leads...</span>
    </div>

    <div id="lsCardsEmpty" class="ls-cards-empty d-none">
        <i class="bi bi-inbox fs-3 d-block mb-2"></i>
        <div class="fw-semibold">No leads match the current filters</div>
        <div class="small mt-1">Try adjusting your search, period, or filter selections.</div>
    </div>

    <div id="leadCardsList" class="ls-cards-list"></div>

    <div class="ls-pagination-bar d-none" id="lsCardsPaginationWrap">
        <div id="lsPageInfoText" class="text-muted"></div>
        <nav aria-label="Leads pagination">
            <ul class="pagination pagination-sm" id="lsPaginationList"></ul>
        </nav>
    </div>
</div>

<!-- Embedded Dark Kanban Board -->
<div id="lsKanbanContainer" class="<?= $activeView === 'sheet' ? 'd-none' : '' ?>">
    <div class="pl-toolbar">
        <div class="pl-toolbar-left">
            <span class="pl-showing-text">
                Showing <span id="plVisibleCount" class="pl-showing-count">0</span> of <span id="plTotalAllCount" class="pl-showing-count">0</span> leads
            </span>
        </div>
        <div class="pl-toolbar-right">
            <?php if ($canMoveStage): ?>
                <span class="badge pl-drag-instruction">
                    <i class="bi bi-hand-index-thumb"></i>
                    <span>Drag cards between columns to change stage</span>
                </span>
            <?php else: ?>
                <span class="badge bg-secondary-subtle text-secondary border">
                    <i class="bi bi-lock me-1"></i>Stage movement view only
                </span>
            <?php endif; ?>
        </div>
    </div>
    <div class="pl-board-scroll">
        <div id="plBoard" class="pl-board">
            <?php foreach ($kanbanStages as $stRow): ?>
                <?php
                $stKey = strtoupper(trim((string)($stRow['stage_key'] ?? '')));
                if ($stKey === '') {
                    continue;
                }
                $stLabel = (string)($stRow['display_label'] ?? $stKey);
                $stColor = trim((string)($stRow['color_hex'] ?? '#6d45f9'));
                $stColor = preg_match('/^#[0-9a-f]{6}$/i', $stColor) ? $stColor : '#64748b';
                $stIcon = trim((string)($stRow['icon'] ?? 'bi-circle'));
                $stDesc = trim((string)($stRow['description'] ?? ''));
                ?>
                <section class="pl-col" style="--stage-color: <?= $stColor ?>;" data-status="<?= htmlspecialchars($stKey, ENT_QUOTES, 'UTF-8') ?>">
                    <div class="pl-col-head">
                        <div class="pl-col-head-top">
                            <div class="pl-col-title-wrap">
                                <span class="pl-col-icon">
                                    <i class="bi <?= htmlspecialchars($stIcon, ENT_QUOTES, 'UTF-8') ?>"></i>
                                </span>
                                <span class="pl-col-title"><?= htmlspecialchars($stLabel, ENT_QUOTES, 'UTF-8') ?></span>
                            </div>
                            <span class="pl-col-count-badge pl-stage-count" data-stage="<?= htmlspecialchars($stKey, ENT_QUOTES, 'UTF-8') ?>">
                                0
                            </span>
                        </div>
                        <?php if ($stDesc !== ''): ?>
                            <div class="pl-col-desc"><?= htmlspecialchars($stDesc, ENT_QUOTES, 'UTF-8') ?></div>
                        <?php endif; ?>
                    </div>
                    <div class="pl-col-body" data-stage="<?= htmlspecialchars($stKey, ENT_QUOTES, 'UTF-8') ?>">
                        <div class="pl-cards-container"></div>
                        <div class="pl-empty">
                            <div class="pl-empty-bubble">
                                <i class="bi <?= htmlspecialchars($stIcon, ENT_QUOTES, 'UTF-8') ?>"></i>
                            </div>
                            <div class="pl-empty-text">No leads in this stage</div>
                        </div>
                    </div>
                </section>
            <?php endforeach; ?>
        </div>
    </div>
</div>

<!-- Lead edit modal (sheet quick edit) -->
<div class="modal fade" id="sheetQuickEditModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-scrollable">
        <div class="modal-content ls-qe-modal">
            <div class="modal-header ls-qe-modal-header">
                <div class="me-3 min-w-0">
                    <h5 class="modal-title mb-0"><i class="bi bi-pencil-square me-2"></i>Edit lead #<span id="qeLeadIdLabel"></span></h5>
                    <div class="ls-qe-subtitle">
                        <span id="qeCustomerTitle" class="text-truncate">—</span>
                        <span id="qeStatusBadge" class="badge bg-light text-dark">—</span>
                    </div>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <form id="sheetQuickEditForm">
                <div class="modal-body ls-qe-modal-body">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                    <input type="hidden" name="lead_id" id="qeLeadId">
                    <input type="hidden" name="action" value="save_lead">
                    <input type="hidden" name="ajax" value="1">
                    <input type="hidden" name="keep_existing_mobile" id="qeKeepExistingMobile" value="0">
                    <input type="hidden" name="lead_status_new" id="qeLeadStatusNew" value="LEAD">
                    <?php if (!$canEditAssignment): ?>
                        <input type="hidden" name="assigned_to" id="qeAssignedToHidden">
                    <?php endif; ?>

                    <div id="qeReworkAlert" class="alert alert-warning d-none py-2 small mb-2">
                        <i class="bi bi-exclamation-triangle-fill me-1"></i>
                        <strong>Rework required:</strong> <span id="qeReworkReasonText"></span>
                    </div>
                    <div id="qeLockedAlert" class="alert alert-secondary d-none py-2 small mb-2">
                        <i class="bi bi-lock-fill me-1"></i>
                        <strong>Finalized &amp; locked:</strong> <span id="qeLockedStatusText"></span>. Only Admin or Super Admin can change status.
                    </div>

                    <ul class="nav nav-tabs ls-qe-tabs" id="qeTabNav" role="tablist">
                        <li class="nav-item" role="presentation">
                            <button class="nav-link active" type="button" data-bs-toggle="tab" data-bs-target="#qePaneStage" role="tab">Stage</button>
                        </li>
                        <li class="nav-item" role="presentation">
                            <button class="nav-link" type="button" data-bs-toggle="tab" data-bs-target="#qePaneCustomer" role="tab">Customer</button>
                        </li>
                        <li class="nav-item" role="presentation">
                            <button class="nav-link" type="button" data-bs-toggle="tab" data-bs-target="#qePaneBank" role="tab">Bank &amp; loan</button>
                        </li>
                        <li class="nav-item" role="presentation">
                            <button class="nav-link" type="button" data-bs-toggle="tab" data-bs-target="#qePaneNotes" role="tab">Notes</button>
                        </li>
                        <?php if (!empty($formCustomColumns)): ?>
                        <li class="nav-item" role="presentation">
                            <button class="nav-link" type="button" data-bs-toggle="tab" data-bs-target="#qePaneCustom" role="tab">Custom</button>
                        </li>
                        <?php endif; ?>
                    </ul>

                    <div class="tab-content pt-2">
                        <div class="tab-pane fade show active" id="qePaneStage" role="tabpanel">
                            <div class="ls-qe-pane">
                                <div class="ls-qe-pane-title">Workflow &amp; ownership</div>
                                <div class="row g-2">
                                    <?php if ($isSalesMode): ?>
                                        <div class="col-md-4">
                                            <label class="form-label">Sales stage</label>
                                            <select name="lead_stage_new" id="qeSalesStage" class="form-select form-select-sm">
                                                <?php foreach ($salesStageOptions as $sg): ?>
                                                    <option value="<?= htmlspecialchars($sg, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($salesStageMeta[$sg]['label'] ?? $sg, ENT_QUOTES, 'UTF-8') ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                        </div>
                                    <?php else: ?>
                                        <input type="hidden" name="lead_stage_new" id="qeSalesStageHidden" value="">
                                    <?php endif; ?>
                                    <?php if ($isSalesMode): ?>
                                        <input type="hidden" name="login_case_status" id="qeCaseStatusHidden" value="">
                                        <input type="hidden" name="login_status" id="qeLoginStatusHidden" value="">
                                    <?php else: ?>
                                        <div class="col-md-4">
                                            <label class="form-label">Login / case status</label>
                                            <select name="login_case_status" id="qeCaseStatus" class="form-select form-select-sm">
                                                <option value="">— (sales only)</option>
                                                <?php foreach ($caseStatusOptions as $st): ?>
                                                    <option value="<?= htmlspecialchars($st) ?>"><?= htmlspecialchars($caseStatusMeta[$st]['label'] ?? $st) ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                        </div>
                                        <div class="col-md-4 qe-bank-gated-wrap">
                                            <label class="form-label">Login status</label>
                                            <select name="login_status" id="qeLoginStatus" class="form-select form-select-sm qe-bank-gated">
                                                <option value="">—</option>
                                                <option value="PENDING">Login pending</option>
                                                <option value="SUCCESS">Login success</option>
                                                <option value="REWORK_PENDING">Rework pending</option>
                                                <option value="REJECTED">Login rejected</option>
                                            </select>
                                        </div>
                                    <?php endif; ?>
                                    <div class="col-md-4">
                                        <label class="form-label">Next follow-up</label>
                                        <input type="date" name="next_followup_at" id="qeNextFollowup" class="form-control form-control-sm">
                                    </div>
                                    <div class="col-md-8">
                                        <label class="form-label">Assigned agent</label>
                                        <?php if ($canEditAssignment): ?>
                                            <div class="input-group input-group-sm mb-1">
                                                <span class="input-group-text bg-light"><i class="bi bi-search"></i></span>
                                                <input type="text" id="qeAssignedSearch" class="form-control" placeholder="Search name, login, role…" autocomplete="off">
                                            </div>
                                            <select name="assigned_to" id="qeAssignedSelect" class="form-select form-select-sm">
                                                <?php foreach ($modalAssignableUsers as $user):
                                                    $uName = trim((string)($user['NAME'] ?? ''));
                                                    $uLogin = trim((string)($user['LOGIN_ID'] ?? ''));
                                                    $uRole = trim((string)($user['ROLE'] ?? ''));
                                                    $uDisplay = $uName;
                                                    if ($uLogin !== '') $uDisplay .= ' (@' . $uLogin . ')';
                                                    if ($uRole !== '') $uDisplay .= ' — ' . $uRole;
                                                    $uSearch = strtolower($uName . ' ' . $uLogin . ' ' . $uRole);
                                                ?>
                                                    <option value="<?= (int)$user['ID'] ?>" data-search="<?= htmlspecialchars($uSearch, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($uDisplay, ENT_QUOTES, 'UTF-8') ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                        <?php else: ?>
                                            <input type="text" id="qeAssignedReadonly" class="form-control form-control-sm bg-light" readonly value="">
                                        <?php endif; ?>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <div class="tab-pane fade" id="qePaneCustomer" role="tabpanel">
                            <div class="ls-qe-pane">
                                <div class="ls-qe-pane-title">Customer profile</div>
                                <div class="row g-2">
                                    <div class="col-md-4">
                                        <label class="form-label">Customer name <span class="text-danger">*</span></label>
                                        <input type="text" name="customer_name" id="qeCustomerName" class="form-control form-control-sm" required>
                                    </div>
                                    <div class="col-md-4">
                                        <label class="form-label">Mobile <span class="text-danger">*</span></label>
                                        <input type="text" name="mobile" id="qeMobile" class="form-control form-control-sm" required>
                                    </div>
                                    <div class="col-md-4">
                                        <label class="form-label">Company / employer</label>
                                        <input type="text" name="company_name" id="qeCompanyName" class="form-control form-control-sm">
                                    </div>
                                    <div class="col-md-3">
                                        <label class="form-label">Net salary</label>
                                        <input type="text" name="net_salary" id="qeNetSalary" class="form-control form-control-sm">
                                    </div>
                                    <div class="col-md-3">
                                        <label class="form-label">Salary account bank</label>
                                        <input type="text" name="salary_account" id="qeSalaryAccount" class="form-control form-control-sm">
                                    </div>
                                    <div class="col-md-3 qe-bank-gated-wrap">
                                        <label class="form-label">DSA partner</label>
                                        <input type="text" name="dsa_name" id="qeDsaName" class="form-control form-control-sm qe-bank-gated">
                                    </div>
                                    <div class="col-md-3">
                                        <label class="form-label">Other info 2</label>
                                        <input type="text" name="other_info_2" id="qeOtherInfo2" class="form-control form-control-sm">
                                    </div>
                                    <div class="col-md-6">
                                        <label class="form-label">Other customer information</label>
                                        <textarea name="other_info" id="qeOtherInfo" class="form-control form-control-sm" rows="2"></textarea>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <div class="tab-pane fade" id="qePaneBank" role="tabpanel">
                            <div class="ls-qe-pane">
                                <div class="ls-qe-pane-title">Bank login &amp; loan terms</div>
                                <div class="row g-2">
                                    <div class="col-md-3">
                                        <label class="form-label">Login / sheet date</label>
                                        <input type="date" name="login_date" id="qeLoginDate" class="form-control form-control-sm">
                                    </div>
                                    <div class="col-md-3 qe-bank-gated-wrap">
                                        <label class="form-label">Submission mode</label>
                                        <select name="login_mode" id="qeLoginMode" class="form-select form-select-sm qe-bank-gated">
                                            <option value="">Select mode</option>
                                            <?php foreach ($loginModeOptions as $m): ?>
                                                <option value="<?= htmlspecialchars($m) ?>"><?= htmlspecialchars($m) ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                    <div class="col-md-3">
                                        <label class="form-label">Target bank</label>
                                        <input type="text" name="bank_name" id="qeTargetBank" class="form-control form-control-sm" list="lsBankDatalist">
                                    </div>
                                    <div class="col-md-3 qe-bank-gated-wrap">
                                        <label class="form-label">Sanction / disbursed bank</label>
                                        <input type="text" name="login_bank_name" id="qeLoginBank" class="form-control form-control-sm qe-bank-gated" list="lsBankDatalist">
                                    </div>
                                    <div class="col-md-3 qe-bank-gated-wrap">
                                        <label class="form-label">Login location</label>
                                        <input type="text" name="login_location" id="qeLocation" class="form-control form-control-sm qe-bank-gated">
                                    </div>
                                    <div class="col-md-3 qe-bank-gated-wrap">
                                        <label class="form-label">Bank RM name</label>
                                        <input type="text" name="bank_rm_name" id="qeRmName" class="form-control form-control-sm qe-bank-gated">
                                    </div>
                                    <div class="col-md-3">
                                        <label class="form-label">Loan amount</label>
                                        <input type="text" name="loan_amount" id="qeLoanAmount" class="form-control form-control-sm">
                                    </div>
                                    <div class="col-md-3">
                                        <label class="form-label">Tenure</label>
                                        <input type="text" name="loan_tenure" id="qeLoanTenure" class="form-control form-control-sm">
                                    </div>
                                    <div class="col-md-3">
                                        <label class="form-label">Loan type</label>
                                        <input type="text" name="loan_type" id="qeLoanType" class="form-control form-control-sm" list="lsLoanTypeDatalist">
                                    </div>
                                    <div class="col-md-3 qe-bank-gated-wrap">
                                        <label class="form-label">Application no.</label>
                                        <input type="text" name="loan_app_no" id="qeLoanAppNo" class="form-control form-control-sm qe-bank-gated">
                                    </div>
                                    <div class="col-md-3">
                                        <label class="form-label">Promo / scheme</label>
                                        <input type="text" name="promo_code" id="qePromoCode" class="form-control form-control-sm">
                                    </div>
                                    <div class="col-12">
                                        <label class="form-label">Balance transfer (BT) details</label>
                                        <textarea name="bt_details" id="qeBtDetails" class="form-control form-control-sm" rows="2"></textarea>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <div class="tab-pane fade" id="qePaneNotes" role="tabpanel">
                            <div class="ls-qe-pane">
                                <div class="ls-qe-pane-title">Disposition &amp; remarks</div>
                                <label class="form-label">Remark / disposition notes</label>
                                <textarea name="remarks" id="qeRemarks" class="form-control form-control-sm" rows="4" placeholder="Lead status notes, calling outcome, next steps…"></textarea>
                            </div>
                        </div>

                        <?php if (!empty($formCustomColumns)): ?>
                        <div class="tab-pane fade" id="qePaneCustom" role="tabpanel">
                            <div class="ls-qe-pane">
                                <div class="ls-qe-pane-title">Custom fields</div>
                                <div class="row g-2">
                                    <?php foreach ($formCustomColumns as $fc):
                                        $fcKey = (string)($fc['column_key'] ?? '');
                                        $fcLabel = (string)($fc['display_label'] ?? $fcKey);
                                        $fcType = (string)($fc['field_type'] ?? 'text');
                                        $fcReq = ((int)($fc['is_required'] ?? 0) === 1);
                                        $fcGroup = (string)($fc['editable_group'] ?? 'all');
                                        $fcOpts = json_decode((string)($fc['options_json'] ?? '[]'), true);
                                        if (!is_array($fcOpts)) $fcOpts = [];
                                    ?>
                                        <div class="col-md-4">
                                            <label class="form-label">
                                                <?= htmlspecialchars($fcLabel, ENT_QUOTES, 'UTF-8') ?>
                                                <?php if ($fcReq): ?><span class="text-danger">*</span><?php endif; ?>
                                            </label>
                                            <?php if ($fcType === 'select'): ?>
                                                <select name="custom_fields[<?= htmlspecialchars($fcKey, ENT_QUOTES, 'UTF-8') ?>]" class="form-select form-select-sm qe-custom-field" data-custom-key="<?= htmlspecialchars($fcKey, ENT_QUOTES, 'UTF-8') ?>" data-editable-group="<?= htmlspecialchars($fcGroup, ENT_QUOTES, 'UTF-8') ?>" <?= $fcReq ? 'required' : '' ?>>
                                                    <option value="">Select</option>
                                                    <?php foreach ($fcOpts as $optVal): ?>
                                                        <option value="<?= htmlspecialchars((string)$optVal, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars((string)$optVal, ENT_QUOTES, 'UTF-8') ?></option>
                                                    <?php endforeach; ?>
                                                </select>
                                            <?php elseif ($fcType === 'textarea'): ?>
                                                <textarea name="custom_fields[<?= htmlspecialchars($fcKey, ENT_QUOTES, 'UTF-8') ?>]" class="form-control form-control-sm qe-custom-field" rows="2" data-custom-key="<?= htmlspecialchars($fcKey, ENT_QUOTES, 'UTF-8') ?>" data-editable-group="<?= htmlspecialchars($fcGroup, ENT_QUOTES, 'UTF-8') ?>" <?= $fcReq ? 'required' : '' ?>></textarea>
                                            <?php else:
                                                $htmlType = in_array($fcType, ['number', 'date', 'email'], true) ? $fcType : 'text';
                                            ?>
                                                <input type="<?= $htmlType ?>" name="custom_fields[<?= htmlspecialchars($fcKey, ENT_QUOTES, 'UTF-8') ?>]" class="form-control form-control-sm qe-custom-field" data-custom-key="<?= htmlspecialchars($fcKey, ENT_QUOTES, 'UTF-8') ?>" data-editable-group="<?= htmlspecialchars($fcGroup, ENT_QUOTES, 'UTF-8') ?>" <?= $fcReq ? 'required' : '' ?>>
                                            <?php endif; ?>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                            </div>
                        </div>
                        <?php endif; ?>
                    </div>
                </div>
                <div class="modal-footer ls-qe-modal-footer justify-content-between flex-wrap gap-2">
                    <div class="d-flex flex-wrap align-items-center gap-2">
                        <div class="d-flex flex-wrap gap-1" id="qeWorkflowButtons"></div>
                        <a href="#" class="ls-qe-open-full text-decoration-none" id="qeOpenFullLink" target="_blank" rel="noopener"><i class="bi bi-box-arrow-up-right me-1"></i>Open full record</a>
                    </div>
                    <div class="d-flex gap-2">
                        <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal">Close</button>
                        <button type="submit" class="btn btn-primary btn-sm" id="qeSaveBtn"><i class="bi bi-check2-circle me-1"></i>Save changes</button>
                    </div>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Rework Reason Modal -->
<div class="modal fade" id="sheetReworkModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title"><i class="bi bi-arrow-counterclockwise text-warning me-2"></i>Send Case to Rework</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <form id="sheetReworkForm">
                <div class="modal-body">
                    <input type="hidden" id="rwLeadId">
                    <p class="small text-muted mb-2">This case will be returned to the Sales Officer &amp; Team Leader queue with the rework reason below.</p>
                    <label class="form-label small fw-semibold">Rework Reason <span class="text-danger">*</span></label>
                    <textarea id="rwReasonInput" class="form-control" rows="3" placeholder="e.g., PAN card blurred, missing 3M payslip..." required></textarea>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-warning btn-sm"><i class="bi bi-send me-1"></i>Send to Rework</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Copy Same Case to Other Bank Row Modal -->
<div class="modal fade" id="sheetCloneBankModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title"><i class="bi bi-bank2 text-primary me-2"></i>Copy Case to Other Bank Row</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <form id="sheetCloneBankForm">
                <div class="modal-body">
                    <input type="hidden" id="cbLeadId">
                    <p class="small text-muted mb-3">Creates a linked bank login row for the same customer with independent Bank, App No, Status, and RM details.</p>
                    <div class="row g-2">
                        <div class="col-md-6">
                            <label class="form-label small fw-semibold">Target Bank Name <span class="text-danger">*</span></label>
                            <input type="text" id="cbBankName" class="form-control form-control-sm" list="lsBankDatalist" required>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-semibold">Application No</label>
                            <input type="text" id="cbAppNo" class="form-control form-control-sm">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-semibold">Bank RM Name</label>
                            <input type="text" id="cbRmName" class="form-control form-control-sm">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-semibold">DSA</label>
                            <input type="text" id="cbDsaName" class="form-control form-control-sm">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-semibold">Login Mode</label>
                            <select id="cbLoginMode" class="form-select form-select-sm">
                                <option value="">Keep Original</option>
                                <?php foreach ($loginModeOptions as $m): ?>
                                    <option value="<?= htmlspecialchars($m) ?>"><?= htmlspecialchars($m) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-12">
                            <label class="form-label small fw-semibold">Remark</label>
                            <textarea id="cbRemarks" class="form-control form-control-sm" rows="2"></textarea>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary btn-sm"><i class="bi bi-copy me-1"></i>Create Bank Row</button>
                </div>
            </form>
        </div>
    </div>
</div>

<div class="modal fade" id="sheetDeleteLeadModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-danger">
            <div class="modal-header bg-danger-subtle text-danger">
                <h5 class="modal-title"><i class="bi bi-trash me-2"></i>Delete lead</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <p class="mb-2">Delete <strong id="dlLeadLabel">this lead</strong> from the CRM?</p>
                <div class="alert alert-warning small mb-0">
                    This removes the lead, its notes, follow-ups, and assignment history. The deletion is written to the activity log.
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-danger btn-sm" id="dlConfirmDeleteBtn">Delete lead</button>
            </div>
        </div>
    </div>
</div>

<!-- Finality Confirmation Warning Modal -->
<div class="modal fade" id="sheetFinalityConfirmModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-danger">
            <div class="modal-header bg-danger-subtle text-danger">
                <h5 class="modal-title"><i class="bi bi-shield-exclamation me-2"></i>Confirm Final Status Lock</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <p class="mb-2">You are about to mark this case as <strong id="fcTargetStatusLabel"></strong>.</p>
                <div class="alert alert-warning small mb-0">
                    <i class="bi bi-lock-fill me-1"></i>
                    Once marked <strong>Disbursed</strong> or <strong>Reject</strong>, this lead will be <strong>permanently locked</strong> and only an <strong>Admin or Super Admin</strong> can change it later.
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-danger btn-sm" id="fcConfirmProceedBtn">Yes, Lock &amp; Save</button>
            </div>
        </div>
    </div>
</div>

<datalist id="lsBankDatalist">
    <?php foreach ($bankFilterOptions as $bn): ?>
        <option value="<?= htmlspecialchars($bn) ?>">
    <?php endforeach; ?>
</datalist>
<datalist id="lsLoanTypeDatalist">
    <?php foreach ($loanTypeFilterOptions as $lt): ?>
        <option value="<?= htmlspecialchars($lt) ?>">
    <?php endforeach; ?>
</datalist>

<script src="<?= vnd('dt/dataTables.min.js') ?>"></script>
<script src="<?= vnd('dt/dataTables.bootstrap5.min.js') ?>"></script>
<script src="<?= vnd('dt/buttons.min.js') ?>"></script>
<script src="<?= vnd('dt/buttons.bootstrap5.min.js') ?>"></script>
<script src="<?= vnd('dt/jszip.min.js') ?>"></script>
<script src="<?= vnd('dt/buttons.html5.min.js') ?>"></script>

<script>
(function () {
    var CSRF_TOKEN = <?= json_encode($csrfToken) ?>;
    var SHEET_MODE = <?= json_encode($sheetMode) ?>;
    var SHEET_BASE_URL = <?= json_encode($sheetBaseUrl) ?>;
    var PIPELINE_AJAX_URL = <?= json_encode(url('modules/leads/php_scripts/lead_pipeline_ajax.php')) ?>;
    var FILTER_STATE_URL = <?= json_encode(url('modules/leads/php_scripts/lead_list_filter_state.php')) ?>;
    var FILTER_PREF_PAGE_KEY = <?= json_encode($filterPrefPageKey) ?>;
    var COL_PREF_PAGE_KEY = <?= json_encode($colPrefPageKey) ?>;
    var SAVED_HIDDEN_COLS = <?= json_encode($savedHiddenCols) ?>;
    var DATA_URL = <?= json_encode(url('modules/leads/php_scripts/lead_sheet_data.php')) ?>;
    var EXPORT_URL = <?= json_encode(url('modules/leads/php_scripts/lead_sheet_export.php')) ?>;
    var QUEUE_ACTION_URL = <?= json_encode(url('modules/leads/php_scripts/lead_queue_action.php')) ?>;
    var CLONE_BANK_URL = <?= json_encode(url('modules/leads/php_scripts/lead_clone_bank.php')) ?>;
    var UPDATE_URL = <?= json_encode(url('modules/leads/lead_update.php')) ?>;
    var VIEW_BASE_URL = <?= json_encode(url('modules/leads/lead_view.php')) ?>;
    var REVEAL_URL = <?= json_encode(url('modules/leads/ajax/phone_reveal.php')) ?>;
    var CAN_EXPORT = <?= $canExport ? 'true' : 'false' ?>;
    var CAN_OVERRIDE_FINAL = <?= $canOverrideFinal ? 'true' : 'false' ?>;
    var CAN_DELETE_LEADS = <?= $canDeleteLeads ? 'true' : 'false' ?>;
    var DELETE_LEAD_URL = <?= json_encode(url('modules/leads/php_scripts/lead_delete.php')) ?>;
    var CAN_MOVE_STAGE = <?= $canMoveStage ? 'true' : 'false' ?>;
    var CAN_VIEW_FULL_PHONE = <?= $canViewFullPhone ? 'true' : 'false' ?>;
    var KANBAN_STAGES = <?= json_encode(array_values(array_filter(array_map(static fn ($r) => strtoupper(trim((string)($r['stage_key'] ?? ''))), $kanbanStages)))) ?>;
    var IS_SALES_MODE = <?= $isSalesMode ? 'true' : 'false' ?>;
    var LEAD_EXPAND_STEPS = <?= json_encode($leadExpandSteps, JSON_UNESCAPED_UNICODE) ?>;
    var SALES_EXTRA_STEPS = <?= json_encode($salesExtraSteps, JSON_UNESCAPED_UNICODE) ?>;

    var activeTab = <?= json_encode($activeTab) ?>;
    var activeView = <?= json_encode($activeView) ?>;
    var rowCache = {};
    var expandedLeadId = null;
    var pendingFinalCallback = null;
    var pendingReworkCallback = null;

    function esc(str) {
        if (str === null || str === undefined) return '';
        return String(str)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    }

    function extractApiError(j, fallback) {
        if (j && typeof j.error === 'string' && j.error) return j.error;
        if (j && j.message) return j.message;
        return fallback || 'Request failed';
    }

    function showToast(msg, ok) {
        if (typeof window.crmShowToast === 'function') {
            window.crmShowToast(msg, ok);
            return;
        }
        var id = 'lsToast_' + Date.now();
        var cls = ok ? 'bg-success text-white' : 'bg-danger text-white';
        var el = $('<div id="' + id + '" class="toast align-items-center ' + cls + ' border-0 position-fixed bottom-0 end-0 m-3" role="alert" style="z-index:1090;"><div class="d-flex"><div class="toast-body small fw-semibold">' + esc(msg) + '</div><button type="button" class="btn-close btn-close-white me-2 m-auto" data-bs-dismiss="toast"></button></div></div>');
        $('body').append(el);
        var t = new bootstrap.Toast(el[0], { delay: 3000 });
        t.show();
        el.on('hidden.bs.toast', function () { el.remove(); });
    }

    function updateTabBadges(counts) {
        if (!counts) return;
        Object.keys(counts).forEach(function (k) {
            if (counts[k] !== undefined) {
                $('#tabCount_' + k).text(Number(counts[k]).toLocaleString());
            }
        });
    }

    function updateKpiBar(kpi) {
        if (!kpi) return;
        var setCount = function (id, value) {
            if (value === undefined) return;
            var n = Number(value);
            var el = document.getElementById(id);
            if (!el) return;
            el.textContent = n.toLocaleString();
            var unit = el.parentElement ? el.parentElement.querySelector('.ls-kpi-unit') : null;
            if (unit) unit.textContent = (n === 1 ? 'lead' : 'leads');
        };
        var setAmt = function (id, value) {
            if (value !== undefined && value !== null && value !== '') $('#' + id).text(value);
        };
        setCount('kpiTotalLeads', kpi.total);
        setCount('kpiSalesNew', kpi.sales_new);
        setCount('kpiSalesFollowup', kpi.sales_followup);
        setCount('kpiSalesDocPickup', kpi.sales_doc_pickup);
        setCount('kpiSalesRejected', kpi.sales_rejected);
        setCount('kpiLoginQueue', kpi.login_queue);
        setCount('kpiRework', kpi.rework);
        setCount('kpiInLoginUw', kpi.in_login_uw);
        setCount('kpiSanctioned', kpi.sanctioned);
        setCount('kpiDisbursed', kpi.disbursed);
        setCount('kpiRejected', kpi.rejected);
        setAmt('kpiTotalAmt', kpi.total_volume_formatted);
        setAmt('kpiSalesNewAmt', kpi.sales_new_volume_formatted);
        setAmt('kpiSalesFollowupAmt', kpi.sales_followup_volume_formatted);
        setAmt('kpiSalesDocPickupAmt', kpi.sales_doc_pickup_volume_formatted);
        setAmt('kpiReworkAmt', kpi.rework_volume_formatted);
        setAmt('kpiSalesRejectedAmt', kpi.sales_rejected_volume_formatted);
        setAmt('kpiLoginQueueAmt', kpi.login_queue_volume_formatted);
        setAmt('kpiInLoginUwAmt', kpi.in_login_uw_volume_formatted);
        setAmt('kpiSanctionedAmt', kpi.sanctioned_volume_formatted);
        setAmt('kpiDisbursedAmt', kpi.disbursed_volume_formatted);
        setAmt('kpiRejectedAmt', kpi.rejected_volume_formatted);
        var periodLabel = $('#lsPeriodPills .ls-period-pill.active span').first().text().trim();
        if (($('#lsFilterRange').val() || '') === 'custom') {
            var from = $('#lsFilterFrom').val() || '';
            var to = $('#lsFilterTo').val() || '';
            if (from || to) periodLabel = (from || '…') + ' – ' + (to || '…');
        }
        if (periodLabel) $('#lsKpiPeriod').text('Amounts and lead counts · ' + periodLabel);
    }

    var dtButtons = [];
    if (CAN_EXPORT) {
        dtButtons.push(
            {
                extend: 'excelHtml5',
                text: '<i class="bi bi-file-earmark-excel me-1"></i>Excel',
                className: 'btn btn-outline-success btn-sm',
                exportOptions: { columns: ':not(:last-child)' }
            },
            {
                extend: 'csvHtml5',
                text: '<i class="bi bi-filetype-csv me-1"></i>CSV',
                className: 'btn btn-outline-secondary btn-sm',
                exportOptions: { columns: ':not(:last-child)' }
            }
        );
    }

    var CAN_EDIT_BANK_FIELDS = <?= $canEditBankFields ? 'true' : 'false' ?>;
    var CAN_EDIT_ASSIGNMENT = <?= $canEditAssignment ? 'true' : 'false' ?>;
    var SALES_STAGE_OPTIONS = <?= json_encode(array_map(static function (string $sg) use ($salesStageMeta): array {
        return ['value' => $sg, 'label' => (string)($salesStageMeta[$sg]['label'] ?? $sg)];
    }, $salesStageOptions), JSON_UNESCAPED_UNICODE) ?>;
    var CASE_STATUS_OPTIONS = <?= json_encode(array_map(static function (string $st) use ($caseStatusMeta): array {
        return ['value' => $st, 'label' => (string)($caseStatusMeta[$st]['label'] ?? $st)];
    }, $caseStatusOptions), JSON_UNESCAPED_UNICODE) ?>;
    var LOGIN_MODE_OPTIONS = <?= json_encode(array_values($loginModeOptions), JSON_UNESCAPED_UNICODE) ?>;
    var SHEET_COLUMN_CONFIG = <?= json_encode(array_map(static function (array $c): array {
        $opts = json_decode((string)($c['options_json'] ?? '[]'), true);
        return [
            'key' => (string)($c['column_key'] ?? ''),
            'label' => (string)($c['display_label'] ?? $c['column_key'] ?? ''),
            'is_system' => (int)($c['is_system'] ?? 0),
            'field_type' => (string)($c['field_type'] ?? 'text'),
            'editable_group' => (string)($c['editable_group'] ?? 'all'),
            'is_required' => (int)($c['is_required'] ?? 0),
            'options' => is_array($opts) ? array_values($opts) : [],
        ];
    }, $sheetColumns), JSON_UNESCAPED_UNICODE) ?>;

    var SYSTEM_COL_DEFS = {
        login_date: { data: 'sheet_date', className: 'ls-col-date', render: function (d) { return esc(d || '—'); } },
        customer_name: {
            data: 'customer_name',
            className: 'ls-sticky-col-1',
            render: function (d, t, row) {
                var badge = '';
                if (row.rework_flag) {
                    badge += ' <span class="badge bg-warning text-dark" title="' + esc(row.rework_reason || 'Rework') + '">RW</span>';
                }
                if (row.is_locked_final) {
                    badge += ' <i class="bi bi-lock-fill text-secondary" title="Finalized & Locked"></i>';
                }
                return '<a href="' + VIEW_BASE_URL + '?id=' + Number(row.lead_id) + '" class="fw-semibold text-decoration-none">' + esc(d) + '</a>' + badge;
            }
        },
        mobile: {
            data: 'mobile_display',
            render: function (d, t, row) {
                if (row.can_view_phone && row.mobile) {
                    return '<a href="tel:' + esc(row.mobile) + '" class="text-decoration-none font-monospace">' + esc(row.mobile) + '</a>';
                }
                if (!d || d === 'N/A') return 'N/A';
                return '<span class="phone-masked font-monospace">' + esc(d) + '</span> ' +
                    '<button type="button" class="btn btn-outline-secondary btn-sm py-0 px-1 phone-reveal-btn" data-record-id="' + Number(row.lead_id) + '" data-source="LEADS" data-table="' + esc(row.lead_table) + '" title="Reveal"><i class="bi bi-eye"></i></button>';
            }
        },
        company_name: { data: 'company_name', render: function (d) { return '<span class="ls-wrap-cell d-inline-block" title="' + esc(d) + '">' + esc(d || '—') + '</span>'; } },
        net_salary: { data: 'net_salary', render: function (d) { return esc(d || '—'); } },
        salary_account: { data: 'salary_account', render: function (d) { return esc(d || '—'); } },
        loan_amount: { data: 'loan_amount', render: function (d) { return esc(d || '—'); } },
        loan_tenure: { data: 'loan_tenure', render: function (d) { return esc(d || '—'); } },
        promo_code: { data: 'promo_code', render: function (d) { return esc(d || '—'); } },
        tsa: { data: 'tsa_display', render: function (d) { return esc(d || 'Unassigned'); } },
        login_bank_name: { data: 'bank_name', render: function (d) { return esc(d || '—'); } },
        status: {
            data: 'status_label',
            render: function (d, t, row) {
                var lock = row.is_locked_final ? ' <i class="bi bi-lock-fill ms-1"></i>' : '';
                if (row.status_color_hex) {
                    return '<span class="badge text-white" style="background-color:' + esc(row.status_color_hex) + '">' + esc(d) + lock + '</span>';
                }
                return '<span class="badge ' + esc(row.status_badge_class || 'bg-secondary') + '">' + esc(d) + lock + '</span>';
            }
        },
        login_mode: { data: 'login_mode', render: function (d) { return esc(d || '—'); } },
        loan_type: { data: 'loan_type', render: function (d) { return esc(d || '—'); } },
        loan_app_no: { data: 'loan_app_no', render: function (d) { return esc(d || '—'); } },
        login_location: { data: 'login_location', render: function (d) { return esc(d || '—'); } },
        bank_rm_name: { data: 'bank_rm_name', render: function (d) { return esc(d || '—'); } },
        bt_details: { data: 'bt_details', orderable: false, render: function (d) { return '<span class="ls-wrap-cell d-inline-block" title="' + esc(d) + '">' + esc(d || '—') + '</span>'; } },
        remarks: { data: 'remarks', orderable: false, render: function (d) { return '<span class="ls-wrap-cell d-inline-block" title="' + esc(d) + '">' + esc(d || '—') + '</span>'; } },
        dsa_name: { data: 'dsa_name', render: function (d) { return esc(d || '—'); } },
        other_info: {
            data: 'other_info',
            orderable: false,
            render: function (d, t, row) {
                var combined = [d, row.other_info_2].filter(Boolean).join(' | ');
                return '<span class="ls-wrap-cell d-inline-block" title="' + esc(combined) + '">' + esc(combined || '—') + '</span>';
            }
        }
    };

    var hiddenColSet = new Set(Array.isArray(SAVED_HIDDEN_COLS) ? SAVED_HIDDEN_COLS.map(String) : []);
    var dynamicColumns = [];
    var colMetaList = [];
    var editingLeadId = null;
    if (Array.isArray(SHEET_COLUMN_CONFIG) && SHEET_COLUMN_CONFIG.length > 0) {
        SHEET_COLUMN_CONFIG.forEach(function (cfg) {
            var isVis = !hiddenColSet.has(cfg.key);
            if (cfg.is_system === 1 && SYSTEM_COL_DEFS[cfg.key]) {
                var sysCol = Object.assign({}, SYSTEM_COL_DEFS[cfg.key], { visible: isVis });
                dynamicColumns.push(sysCol);
                colMetaList.push(cfg);
            } else {
                var fieldKey = 'custom_' + cfg.key;
                dynamicColumns.push({
                    data: fieldKey,
                    orderable: false,
                    visible: isVis,
                    render: function (d) { return esc(d || '—'); }
                });
                colMetaList.push(cfg);
            }
        });
    } else {
        Object.keys(SYSTEM_COL_DEFS).forEach(function (k) {
            var sysCol = Object.assign({}, SYSTEM_COL_DEFS[k], { visible: !hiddenColSet.has(k) });
            dynamicColumns.push(sysCol);
            colMetaList.push({ key: k, label: k.toUpperCase(), is_system: 1, field_type: 'text', editable_group: 'all', is_required: 0, options: [] });
        });
    }
    dynamicColumns.push({
        data: null,
        orderable: false,
        className: 'text-center ls-sticky-col-right',
        render: function (d, t, row) {
            var id = Number(row.lead_id);
            var cs = (row.login_case_status || '').toUpperCase();
            var locked = Boolean(row.is_locked_final);
            var canEdit = Boolean(row.can_edit);
            var canBO = Boolean(row.can_back_office_queue);
            var html = '<div class="ls-action-btns">';
            html += '<button type="button" class="btn btn-outline-primary btn-sm py-0 px-1 ls-btn-edit" data-id="' + id + '" title="Quick Edit"><i class="bi bi-pencil"></i></button>';
            if (canEdit && (!locked || CAN_OVERRIDE_FINAL)) {
                if (cs === '' || cs === 'REWORK') {
                    html += '<button type="button" class="btn btn-outline-info btn-sm py-0 px-1 ls-btn-push-queue" data-id="' + id + '" title="Push to Login Queue"><i class="bi bi-send-check"></i></button>';
                }
                if (canBO && cs === 'LOGIN_QUEUE') {
                    html += '<button type="button" class="btn btn-outline-success btn-sm py-0 px-1 ls-btn-push-login" data-id="' + id + '" title="Push for Login"><i class="bi bi-box-arrow-in-right"></i></button>';
                }
                if (canBO && ['LOGIN_QUEUE', 'LOGIN', 'HOLD', 'PENDING', 'BANK_UNDERWRITING', 'SANCTIONED'].indexOf(cs) !== -1) {
                    html += '<button type="button" class="btn btn-outline-warning btn-sm py-0 px-1 ls-btn-rework" data-id="' + id + '" title="Send to Rework"><i class="bi bi-arrow-counterclockwise"></i></button>';
                }
            }
            if (canEdit) {
                html += '<button type="button" class="btn btn-outline-secondary btn-sm py-0 px-1 ls-btn-clone" data-id="' + id + '" title="Copy to Other Bank"><i class="bi bi-bank2"></i></button>';
            }
            if (CAN_DELETE_LEADS) {
                html += '<button type="button" class="btn btn-outline-danger btn-sm py-0 px-1 ls-btn-delete" data-id="' + id + '" data-name="' + esc(row.customer_name || '') + '" title="Delete lead"><i class="bi bi-trash"></i></button>';
            }
            html += '</div>';
            return html;
        }
    });
    colMetaList.push({ key: '_actions', is_system: 1 });

    function getMultiFilterValues(key) {
        var vals = [];
        $('.ls-ms-filter[data-filter-key="' + key + '"] .ls-ms-cb:checked').each(function () {
            vals.push(String($(this).val()));
        });
        return vals;
    }

    var currentPage = 1;
    var pageSize = 50;
    var totalFilteredRecords = 0;
    var cardsDrawSeq = 0;

    function getSortParams() {
        var sortVal = $('#lsSortSelect').val() || 'updated_desc';
        var findColIdx = function (key, fallback) {
            for (var i = 0; i < colMetaList.length; i++) {
                if (colMetaList[i] && colMetaList[i].key === key) return i;
            }
            return fallback;
        };
        if (sortVal === 'date_desc') return { col: findColIdx('login_date', 0), dir: 'desc' };
        if (sortVal === 'date_asc') return { col: findColIdx('login_date', 0), dir: 'asc' };
        if (sortVal === 'name_asc') return { col: findColIdx('customer_name', 1), dir: 'asc' };
        if (sortVal === 'amount_desc') return { col: findColIdx('loan_amount', 6), dir: 'desc' };
        return null;
    }

    function leadSafeHex(hex) {
        return /^#[0-9a-fA-F]{3,8}$/.test(String(hex || '')) ? String(hex) : '#64748b';
    }

    function leadPastel(hex) {
        var h = leadSafeHex(hex).replace('#', '');
        if (h.length === 3) h = h[0] + h[0] + h[1] + h[1] + h[2] + h[2];
        if (h.length < 6) return 'rgba(100,116,139,0.14)';
        return 'rgba(' + parseInt(h.slice(0, 2), 16) + ',' + parseInt(h.slice(2, 4), 16) + ',' + parseInt(h.slice(4, 6), 16) + ',0.14)';
    }

    function leadStatusIcon(label) {
        var s = String(label || '').toLowerCase();
        if (s.indexOf('follow') !== -1) return 'bi-telephone-outbound';
        if (s.indexOf('interest') !== -1) return 'bi-check2-circle';
        if (s.indexOf('connect') !== -1) return 'bi-telephone-inbound';
        if (s.indexOf('unattempt') !== -1 || s.indexOf('new') !== -1 || s.indexOf('pending') !== -1 || s.indexOf('not called') !== -1) return 'bi-telephone';
        if (s.indexOf('reject') !== -1 || s.indexOf('lost') !== -1) return 'bi-x-circle';
        if (s.indexOf('sanction') !== -1 || s.indexOf('disburs') !== -1 || s.indexOf('login') !== -1) return 'bi-check2-circle';
        return 'bi-record-circle';
    }

    function formatLeadExpandDateTime(val) {
        if (!val) return '';
        var raw = String(val).trim();
        var d = new Date(raw.replace(' ', 'T'));
        if (isNaN(d.getTime())) return esc(raw);
        var pad = function (n) { return n < 10 ? '0' + n : String(n); };
        var hours = d.getHours();
        var h12 = hours % 12 || 12;
        var ampm = hours >= 12 ? 'PM' : 'AM';
        return pad(d.getDate()) + '-' + pad(d.getMonth() + 1) + '-' + d.getFullYear() + ' ' + pad(h12) + ':' + pad(d.getMinutes()) + ' ' + ampm;
    }

    function getActiveStageKey(row) {
        var cs = String(row.login_case_status || '').trim().toUpperCase();
        if (cs) return cs;
        var st = String(row.lead_stage_new || 'NEW').trim().toUpperCase();
        return st || 'NEW';
    }

    function getExpandStepsForRow(row) {
        if (!IS_SALES_MODE) {
            return LEAD_EXPAND_STEPS;
        }
        var steps = LEAD_EXPAND_STEPS.slice();
        var activeKey = getActiveStageKey(row);
        if ((activeKey === 'REWORK' || activeKey === 'REJECT') && SALES_EXTRA_STEPS[activeKey]) {
            steps.push(SALES_EXTRA_STEPS[activeKey]);
        }
        return steps;
    }

    function getActiveStageIndex(row, steps) {
        var key = getActiveStageKey(row);
        var list = Array.isArray(steps) ? steps : getExpandStepsForRow(row);
        for (var si = 0; si < list.length; si++) {
            if (list[si].key === key) return si;
        }
        return 0;
    }

    function leadExpandStepState(stepIndex, activeIndex, activeKey) {
        if (activeKey === 'DISBURSED') {
            return stepIndex <= activeIndex ? 'done' : 'pending';
        }
        if (activeKey === 'REJECT') {
            if (stepIndex < activeIndex) return 'done';
            if (stepIndex === activeIndex) return 'closed';
            return 'pending';
        }
        if (stepIndex < activeIndex) return 'done';
        if (stepIndex === activeIndex) return 'active';
        return 'pending';
    }

    function leadExpandStepCaption(state) {
        if (state === 'done') return 'Completed';
        if (state === 'active') return 'In progress';
        if (state === 'closed') return 'Closed';
        return 'Pending';
    }

    function renderExpandPhoneHtml(row) {
        var rid = Number(row.lead_id);
        if (row.can_view_phone && row.mobile) {
            return '<a href="tel:' + esc(row.mobile) + '" class="text-decoration-none">' + esc(row.mobile) + '</a>';
        }
        if (row.mobile_display && row.mobile_display !== 'N/A') {
            return '<span class="ls-card-phone-wrap"><span class="phone-masked">' + esc(row.mobile_display) + '</span> ' +
                '<button type="button" class="btn btn-outline-secondary btn-sm py-0 px-1 phone-reveal-btn" data-record-id="' + rid + '" data-source="LEADS" data-table="' + esc(row.lead_table) + '" title="Reveal"><i class="bi bi-eye"></i></button></span>';
        }
        return '—';
    }

    function renderExpandField(label, valueHtml) {
        return '<div class="ls-expand-field"><div class="ls-expand-lbl">' + esc(label) + '</div><div class="ls-expand-val">' + (valueHtml || '—') + '</div></div>';
    }

    function truncateExpandText(str, maxLen) {
        var s = String(str || '').trim();
        if (!s) return '—';
        if (s.length <= maxLen) return esc(s);
        return esc(s.slice(0, maxLen)) + '…';
    }

    function renderLeadExpandPanel(row) {
        var stepsForRow = getExpandStepsForRow(row);
        var activeKey = getActiveStageKey(row);
        var activeIndex = getActiveStageIndex(row, stepsForRow);
        var updatedFmt = formatLeadExpandDateTime(row.updated_at);
        var stageDatesMap = (row && row.stage_dates && typeof row.stage_dates === 'object') ? row.stage_dates : {};
        var railHtml = '<div class="ls-stage-rail"><div class="ls-stage-track" role="list">';
        stepsForRow.forEach(function (step, i) {
            var state = leadExpandStepState(i, activeIndex, activeKey);
            var iconCls = state === 'done' ? 'bi-check-lg' : String(step.icon || 'bi-circle');
            if (i > 0) {
                var prevState = leadExpandStepState(i - 1, activeIndex, activeKey);
                railHtml += '<span class="ls-stage-connector' + (prevState === 'done' ? ' is-filled' : '') + '" aria-hidden="true"></span>';
            }
            railHtml += '<div class="ls-stage-item is-' + state + '" role="listitem">';
            railHtml += '<div class="ls-stage-node"><i class="bi ' + esc(iconCls) + '"></i></div>';
            railHtml += '<div class="ls-stage-body">';
            railHtml += '<div class="ls-stage-label">' + esc(step.label) + '</div>';
            railHtml += '<div class="ls-stage-cap">' + leadExpandStepCaption(state) + '</div>';
            var stageEntries = Array.isArray(stageDatesMap[step.key]) ? stageDatesMap[step.key] : [];
            if (stageEntries.length > 0) {
                railHtml += '<div class="ls-stage-dates">';
                stageEntries.forEach(function (entry) {
                    var dtVal = (entry && typeof entry === 'object') ? entry.at : entry;
                    var dtFmt = formatLeadExpandDateTime(dtVal);
                    if (dtFmt) {
                        railHtml += '<div class="ls-stage-date">' + dtFmt + '</div>';
                    }
                });
                railHtml += '</div>';
            } else if (i === activeIndex && updatedFmt) {
                railHtml += '<div class="ls-stage-dates"><div class="ls-stage-date">' + updatedFmt + '</div></div>';
            }
            railHtml += '</div></div>';
        });
        railHtml += '</div></div>';

        var noteParts = [row.remarks, row.bt_details, row.other_info, row.other_info_2].filter(Boolean);
        var noteText = noteParts.join(' · ');
        var reworkVal = row.rework_flag ? (row.rework_reason || 'Rework flagged') : '—';

        var colA = '<div class="ls-expand-col">' +
            renderExpandField('Customer', esc(row.customer_name || '—')) +
            renderExpandField('Mobile', renderExpandPhoneHtml(row)) +
            renderExpandField('Company', esc(row.company_name || '—')) +
            renderExpandField('Location', esc(row.login_location || '—')) +
            renderExpandField('Login date', esc(row.login_date || '—')) +
            renderExpandField('Sheet date', esc(row.sheet_date || '—')) +
            '</div>';

        var colB = '<div class="ls-expand-col">' +
            renderExpandField('Loan amount', esc(row.loan_amount || '—')) +
            renderExpandField('Tenure', esc(row.loan_tenure || '—')) +
            renderExpandField('Net salary', esc(row.net_salary || '—')) +
            renderExpandField('Loan type', esc(row.loan_type || '—')) +
            renderExpandField('App no.', esc(row.loan_app_no || '—')) +
            renderExpandField('Promo', esc(row.promo_code || '—')) +
            renderExpandField('Remarks / notes', truncateExpandText(noteText, 160)) +
            '</div>';

        var colC = '<div class="ls-expand-col">' +
            renderExpandField('Bank', esc(row.bank_name || '—')) +
            renderExpandField('Login mode', esc(String(row.login_mode || '—'))) +
            renderExpandField('RM', esc(row.bank_rm_name || '—')) +
            renderExpandField('Assigned officer', esc(row.officer_name || '—')) +
            renderExpandField('Team', esc(row.team_name || '—')) +
            renderExpandField('TSA', esc(row.tsa_display || '—')) +
            renderExpandField('Rework', esc(reworkVal)) +
            '</div>';

        var editId = Number(row.lead_id);
        var salesStage = String(row.lead_stage_new || 'NEW').toUpperCase();
        var cs = String(row.login_case_status || '').toUpperCase();
        var canSendToLogin = Boolean(row.can_edit) && (!row.is_locked_final || CAN_OVERRIDE_FINAL) &&
            (cs === '' || cs === 'REWORK') && (salesStage === 'DOC_PICKUP' || salesStage === 'REWORK');
        var footerHtml = '<div class="ls-expand-footer">';
        if (canSendToLogin) {
            footerHtml += '<button type="button" class="btn btn-success btn-sm ls-btn-push-queue" data-id="' + editId + '"><i class="bi bi-send-check me-1"></i>Send to Login</button>';
        }
        footerHtml += '<button type="button" class="btn btn-primary btn-sm ls-btn-expand-edit" data-id="' + editId + '"><i class="bi bi-pencil-square me-1"></i>Edit</button>';
        if (CAN_DELETE_LEADS) {
            footerHtml += '<button type="button" class="btn btn-outline-danger btn-sm ls-btn-delete" data-id="' + editId + '" data-name="' + esc(row.customer_name || '') + '"><i class="bi bi-trash me-1"></i>Delete</button>';
        }
        footerHtml += '</div>';
        return railHtml +
            '<div class="ls-expand-grid">' + colA + colB + colC + '</div>' +
            footerHtml;
    }

    function setLeadExpandOpen(leadId, open) {
        var id = leadId ? Number(leadId) : null;
        $('#leadCardsList .ls-lead-card-wrap').each(function () {
            var $wrap = $(this);
            var wrapId = Number($wrap.data('lead-id'));
            var isTarget = Boolean(open && id && wrapId === id);
            var $panel = $wrap.find('.ls-lead-expand');
            var $card = $wrap.find('.ls-lead-card').first();
            $panel.toggleClass('d-none', !isTarget);
            $panel.attr('aria-hidden', isTarget ? 'false' : 'true');
            $card.toggleClass('is-expand-open', isTarget);
            $wrap.find('.ls-btn-view-details').attr('aria-expanded', isTarget ? 'true' : 'false');
        });
        expandedLeadId = open && id ? id : null;
    }

    function toggleLeadExpand(leadId) {
        var id = Number(leadId);
        var row = rowCache[id];
        if (!row) return;
        if (expandedLeadId === id) {
            setLeadExpandOpen(null, false);
            return;
        }
        var $wrap = $('#leadCardsList .ls-lead-card-wrap[data-lead-id="' + id + '"]');
        if (!$wrap.length) return;
        $wrap.find('.ls-lead-expand').html(renderLeadExpandPanel(row));
        setLeadExpandOpen(id, true);
        var panelEl = $wrap.find('.ls-lead-expand')[0];
        if (panelEl && panelEl.scrollIntoView) {
            panelEl.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
        }
    }

    function renderLeadCardActions(row) {
        var id = Number(row.lead_id);
        var cs = (row.login_case_status || '').toUpperCase();
        var locked = Boolean(row.is_locked_final);
        var canEdit = Boolean(row.can_edit);
        var canBO = Boolean(row.can_back_office_queue);
        var html = '<div class="ls-card-actions">';
        html += '<button type="button" class="btn btn-outline-secondary btn-sm ls-btn-view-details" data-id="' + id + '" data-tooltip="View Details" aria-label="View Details" aria-expanded="false"><i class="bi bi-eye"></i></button>';
        if (canEdit && (!locked || CAN_OVERRIDE_FINAL)) {
            if (cs === '' || cs === 'REWORK') {
                html += '<button type="button" class="btn btn-outline-info btn-sm ls-btn-push-queue" data-id="' + id + '" data-tooltip="Push to Login Queue" aria-label="Push to Login Queue"><i class="bi bi-send-check"></i></button>';
            }
            if (canBO && cs === 'LOGIN_QUEUE') {
                html += '<button type="button" class="btn btn-outline-success btn-sm ls-btn-push-login" data-id="' + id + '" data-tooltip="Push for Login" aria-label="Push for Login"><i class="bi bi-box-arrow-in-right"></i></button>';
            }
            if (canBO && ['LOGIN_QUEUE', 'LOGIN', 'HOLD', 'PENDING', 'BANK_UNDERWRITING', 'SANCTIONED'].indexOf(cs) !== -1) {
                html += '<button type="button" class="btn btn-outline-warning btn-sm ls-btn-rework" data-id="' + id + '" data-tooltip="Send to Rework" aria-label="Send to Rework"><i class="bi bi-arrow-counterclockwise"></i></button>';
            }
        }
        if (canEdit) {
            html += '<button type="button" class="btn btn-outline-secondary btn-sm ls-btn-clone" data-id="' + id + '" data-tooltip="Copy to Other Bank" aria-label="Copy to Other Bank"><i class="bi bi-copy"></i></button>';
        }
        if (CAN_DELETE_LEADS) {
            html += '<button type="button" class="btn btn-outline-danger btn-sm ls-btn-delete" data-id="' + id + '" data-name="' + esc(row.customer_name || '') + '" data-tooltip="Delete lead" aria-label="Delete lead"><i class="bi bi-trash"></i></button>';
        }
        html += '</div>';
        return html;
    }

    function renderLeadCard(row, cardIndex) {
        var id = Number(row.lead_id);
        var accent = leadSafeHex(row.status_color_hex);
        var lockIcon = row.is_locked_final ? ' <i class="bi bi-lock-fill" title="Finalized & Locked"></i>' : '';
        var rwBadge = row.rework_flag ? '<span class="ls-card-status-pill" style="background:#fff6df;color:#956000;" title="' + esc(row.rework_reason || 'Rework') + '">Rework</span>' : '';
        var typePill = row.loan_type ? '<span class="ls-card-type-pill">' + esc(row.loan_type) + '</span>' : '';
        var statusLabel = row.status_label || 'New';

        var mobileHtml = '<span><i class="bi bi-telephone"></i> N/A</span>';
        if (row.can_view_phone && row.mobile) {
            mobileHtml = '<a href="tel:' + esc(row.mobile) + '" class="text-decoration-none"><i class="bi bi-telephone"></i> ' + esc(row.mobile) + '</a>';
        } else if (row.mobile_display && row.mobile_display !== 'N/A') {
            mobileHtml = '<span class="ls-card-phone-wrap"><span class="phone-masked"><i class="bi bi-telephone"></i> ' + esc(row.mobile_display) + '</span> ' +
                '<button type="button" class="btn btn-outline-secondary btn-sm py-0 px-1 phone-reveal-btn" data-record-id="' + id + '" data-source="LEADS" data-table="' + esc(row.lead_table) + '" title="Reveal"><i class="bi bi-eye"></i></button></span>';
        }

        var datePill = row.sheet_date ? '<span class="ls-card-date"><i class="bi bi-calendar3"></i>' + esc(row.sheet_date) + '</span>' : '';
        var place = '';
        var placeIcon = 'bi-geo-alt';
        if (row.login_location) {
            place = row.login_location;
        } else if (row.company_name) {
            place = row.company_name;
            placeIcon = 'bi-building';
        } else if (row.tsa_display) {
            place = 'TSA: ' + row.tsa_display;
            placeIcon = 'bi-person';
        }
        var placeHtml = place ? '<div class="ls-card-place"><i class="bi ' + placeIcon + '"></i><span>' + esc(place) + '</span></div>' : '';

        var salarySub = [];
        if (row.net_salary) salarySub.push('Salary: ' + esc(row.net_salary));
        if (row.loan_tenure) salarySub.push('Tenure: ' + esc(row.loan_tenure));

        var modeUp = String(row.login_mode || '').toUpperCase();
        var modePill = modeUp ? '<span class="ls-mode-pill ' + (modeUp === 'ONLINE' ? 'is-online' : 'is-other') + '">' + esc(modeUp) + '</span>' : '';
        var rmLine = row.bank_rm_name ? ('RM: ' + esc(row.bank_rm_name)) : '';

        var noteText = [row.remarks, row.bt_details, row.other_info, row.other_info_2].filter(Boolean).join(' · ');
        var noteHtml = '<div class="ls-card-note-clip">—</div>';
        if (noteText) {
            if (noteText.length > 42) {
                noteHtml = '<details class="ls-card-note"><summary><span class="ls-card-note-clip">' + esc(noteText) + '</span><span class="ls-card-note-toggle">View More <i class="bi bi-chevron-down"></i></span></summary><div class="ls-card-note-full">' + esc(noteText) + '</div></details>';
            } else {
                noteHtml = '<div class="ls-card-note-clip">' + esc(noteText) + '</div>';
            }
        }

        var altClass = (Number(cardIndex) % 2 === 1) ? ' is-alt' : '';
        var html = '<div class="ls-lead-card-wrap" data-lead-id="' + id + '">';
        html += '<div class="ls-lead-card' + altClass + '" data-lead-id="' + id + '" style="--ls-accent:' + accent + ';">';
        html += '  <div class="ls-card-identity">';
        html += '    <div class="ls-card-top-badges">';
        html += '      <span class="ls-card-status-pill" style="background:' + leadPastel(accent) + ';color:' + accent + ';"><i class="bi ' + leadStatusIcon(statusLabel) + '"></i>' + esc(statusLabel) + lockIcon + '</span>';
        html +=        datePill + rwBadge + typePill;
        html += '      <span class="ls-card-officer">Sales officer: ' + esc(row.officer_name || 'Unassigned') + '</span>';
        html += '    </div>';
        html += '    <a href="' + VIEW_BASE_URL + '?id=' + id + (IS_SALES_MODE ? '&mode=sales' : '&mode=login') + '" class="ls-card-customer">' + esc(row.customer_name || 'Unnamed Lead') + '</a>';
        html += '    <div class="ls-card-sub">' + mobileHtml + (row.company_name && row.login_location ? ('<span>&bull; ' + esc(row.company_name) + '</span>') : '') + '</div>';
        html +=      placeHtml;
        html += '  </div>';

        html += '  <div class="ls-card-metrics">';
        html += '    <div class="ls-card-metric-item">';
        html += '      <div class="ls-card-metric-lbl">Loan Amount</div>';
        html += '      <div class="ls-card-metric-val is-amount">' + esc(row.loan_amount || '—') + '</div>';
        html += '      <div class="ls-card-metric-sub">' + (salarySub.length ? salarySub.join(' · ') : (row.salary_account ? ('A/C: ' + esc(row.salary_account)) : '—')) + '</div>';
        html += '    </div>';
        html += '    <div class="ls-card-metric-item">';
        html += '      <div class="ls-card-metric-lbl">Bank &amp; Channel</div>';
        html += '      <div class="ls-card-bank"><i class="bi bi-bank2"></i><span>' + esc(row.bank_name || '—') + '</span></div>';
        html +=        modePill;
        html += '      <div class="ls-card-metric-sub">' + (rmLine || (row.promo_code ? ('Promo: ' + esc(row.promo_code)) : '')) + '</div>';
        html += '    </div>';
        html += '    <div class="ls-card-metric-item">';
        html += '      <div class="ls-card-metric-lbl">Remarks &amp; Notes</div>';
        html +=        noteHtml;
        html += '    </div>';
        html += '  </div>';

        html += renderLeadCardActions(row);
        html += '</div>';
        html += '<div class="ls-lead-expand d-none" id="lsLeadExpand_' + id + '" aria-hidden="true"></div>';
        html += '</div>';
        return html;
    }

    function renderPagination() {
        var $wrap = $('#lsCardsPaginationWrap');
        var $list = $('#lsPaginationList');
        var $info = $('#lsPageInfoText');
        var totalPages = Math.max(1, Math.ceil(totalFilteredRecords / pageSize));
        if (totalFilteredRecords === 0) {
            $wrap.addClass('d-none');
            $('#lsCardsSummaryText').text('0 leads found');
            return;
        }
        var startNum = ((currentPage - 1) * pageSize) + 1;
        var endNum = Math.min(totalFilteredRecords, currentPage * pageSize);
        var summary = 'Showing ' + startNum.toLocaleString() + '–' + endNum.toLocaleString() + ' of ' + totalFilteredRecords.toLocaleString() + ' leads';
        $('#lsCardsSummaryText').text(summary);
        $info.text('Page ' + currentPage + ' of ' + totalPages + ' (' + summary + ')');

        if (totalPages <= 1) {
            $wrap.removeClass('d-none');
            $list.html('');
            return;
        }

        var pages = [];
        var addPage = function (p) { if (pages.indexOf(p) === -1) pages.push(p); };
        addPage(1);
        for (var p = Math.max(1, currentPage - 2); p <= Math.min(totalPages, currentPage + 2); p++) addPage(p);
        addPage(totalPages);
        pages.sort(function (a, b) { return a - b; });

        var html = '<li class="page-item' + (currentPage <= 1 ? ' disabled' : '') + '"><a class="page-link" href="#" data-page="' + (currentPage - 1) + '">&laquo; Prev</a></li>';
        var prevP = 0;
        pages.forEach(function (pg) {
            if (prevP && pg - prevP > 1) {
                html += '<li class="page-item disabled"><span class="page-link">...</span></li>';
            }
            html += '<li class="page-item' + (pg === currentPage ? ' active' : '') + '"><a class="page-link" href="#" data-page="' + pg + '">' + pg + '</a></li>';
            prevP = pg;
        });
        html += '<li class="page-item' + (currentPage >= totalPages ? ' disabled' : '') + '"><a class="page-link" href="#" data-page="' + (currentPage + 1) + '">Next &raquo;</a></li>';
        $list.html(html);
        $wrap.removeClass('d-none');
    }

    function loadLeadCards(resetPaging) {
        if (resetPaging) currentPage = 1;
        pageSize = Math.min(50, Math.max(10, Number($('#lsPerPageSelect').val() || 50)));
        var start = (currentPage - 1) * pageSize;
        var drawId = ++cardsDrawSeq;

        $('#lsCardsLoading').removeClass('d-none');
        $('#lsCardsEmpty').addClass('d-none');

        var params = {
            draw: drawId,
            start: start,
            length: pageSize,
            mode: SHEET_MODE,
            tab: activeTab,
            range: $('#lsFilterRange').val() || 'this_month',
            from: $('#lsFilterFrom').val() || '',
            to: $('#lsFilterTo').val() || '',
            bank: getMultiFilterValues('bank'),
            status: getMultiFilterValues('status'),
            assigned_to: getMultiFilterValues('officer_id'),
            team_id: getMultiFilterValues('team_id'),
            loan_type: getMultiFilterValues('loan_type'),
            q: ($('#lsFilterSearch').val() || '').trim()
        };
        var sortParams = getSortParams();
        if (sortParams) {
            params['order[0][column]'] = sortParams.col;
            params['order[0][dir]'] = sortParams.dir;
        }

        $.ajax({
            url: DATA_URL,
            type: 'GET',
            data: params,
            dataType: 'json'
        }).done(function (json) {
            if (drawId !== cardsDrawSeq) return;
            $('#lsCardsLoading').addClass('d-none');
            var prevExpandedLeadId = expandedLeadId;
            rowCache = {};
            if (json && json.tabCounts) updateTabBadges(json.tabCounts);
            if (json && json.kpiSummary) updateKpiBar(json.kpiSummary);
            totalFilteredRecords = Number((json && json.recordsFiltered !== undefined) ? json.recordsFiltered : 0);
            var rows = (json && Array.isArray(json.data)) ? json.data : [];
            if (!rows.length) {
                $('#leadCardsList').html('');
                expandedLeadId = null;
                $('#lsCardsEmpty').removeClass('d-none');
                renderPagination();
                return;
            }
            var cardsHtml = '';
            rows.forEach(function (r, idx) {
                rowCache[r.lead_id] = r;
                cardsHtml += renderLeadCard(r, idx);
            });
            $('#leadCardsList').html(cardsHtml);
            if (prevExpandedLeadId && rowCache[prevExpandedLeadId]) {
                var $openWrap = $('#leadCardsList .ls-lead-card-wrap[data-lead-id="' + prevExpandedLeadId + '"]');
                if ($openWrap.length) {
                    $openWrap.find('.ls-lead-expand').html(renderLeadExpandPanel(rowCache[prevExpandedLeadId]));
                    setLeadExpandOpen(prevExpandedLeadId, true);
                } else {
                    expandedLeadId = null;
                }
            } else {
                expandedLeadId = null;
            }
            renderPagination();
        }).fail(function () {
            if (drawId !== cardsDrawSeq) return;
            $('#lsCardsLoading').addClass('d-none');
            showToast('Failed to load leads. Please try again.', false);
        });
    }

    var table = {
        ajax: {
            reload: function (cb, resetPaging) {
                loadLeadCards(resetPaging !== false);
                if (typeof cb === 'function') cb();
            }
        }
    };

    $('#lsPaginationList').on('click', 'a.page-link', function (e) {
        e.preventDefault();
        var pg = Number($(this).data('page') || 0);
        var totalPages = Math.max(1, Math.ceil(totalFilteredRecords / pageSize));
        if (pg < 1 || pg > totalPages || pg === currentPage) return;
        currentPage = pg;
        loadLeadCards(false);
        window.scrollTo({ top: 0, behavior: 'smooth' });
    });

    $('#lsPerPageSelect').on('change', function () {
        loadLeadCards(true);
    });

    $('#lsSortSelect').on('change', function () {
        loadLeadCards(true);
    });

    if (activeView !== 'kanban') {
        loadLeadCards(true);
    }

    (function initColVisPicker() {
        var $dtButtons = $('#leadSheetTableCard .dt-buttons');
        if (!$dtButtons.length) return;
        var listHtml = '';
        colMetaList.forEach(function (meta, idx) {
            if (!meta || meta.key === '_actions') return;
            var checked = !hiddenColSet.has(meta.key) ? ' checked' : '';
            var lbl = meta.label || meta.key;
            listHtml += '<label class="ls-colvis-item"><input type="checkbox" class="form-check-input ls-colvis-cb" data-col-idx="' + idx + '" data-col-key="' + esc(meta.key) + '"' + checked + '><span class="text-truncate">' + esc(lbl) + '</span></label>';
        });
        var $wrap = $('<div class="dropdown d-inline-block ms-1" id="lsColVisWrap">' +
            '<button type="button" id="lsColVisBtn" class="btn btn-outline-secondary btn-sm dropdown-toggle" data-bs-toggle="dropdown" data-bs-auto-close="outside" aria-expanded="false">' +
            '<i class="bi bi-layout-three-columns me-1"></i>Columns</button>' +
            '<div class="dropdown-menu dropdown-menu-end shadow-lg p-2" id="lsColVisMenu">' +
            '<div class="d-flex justify-content-between align-items-center mb-1 px-1">' +
            '<button type="button" class="btn btn-link btn-sm p-0 text-decoration-none" id="lsColVisShowAll" style="font-size:0.72rem;">Show All</button>' +
            '<button type="button" class="btn btn-link btn-sm p-0 text-secondary text-decoration-none" id="lsColVisReset" style="font-size:0.72rem;">Reset</button>' +
            '</div>' +
            '<div class="ls-colvis-list">' + listHtml + '</div>' +
            '</div></div>');
        $dtButtons.append($wrap);

        function saveColVisPrefs() {
            var hiddenCols = [];
            $('#lsColVisMenu .ls-colvis-cb').each(function () {
                if (!$(this).is(':checked')) {
                    hiddenCols.push(String($(this).data('col-key')));
                }
            });
            fetch(FILTER_STATE_URL, {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: new URLSearchParams({
                    csrf_token: CSRF_TOKEN,
                    page_key: COL_PREF_PAGE_KEY,
                    state_json: JSON.stringify({ hidden_cols: hiddenCols })
                }).toString()
            });
        }

        $('#lsColVisMenu').on('change', '.ls-colvis-cb', function () {
            var idx = Number($(this).data('col-idx'));
            var checked = $(this).is(':checked');
            table.column(idx).visible(checked, false);
            table.columns.adjust().draw(false);
            saveColVisPrefs();
        });

        $('#lsColVisShowAll, #lsColVisReset').on('click', function () {
            $('#lsColVisMenu .ls-colvis-cb').each(function () {
                $(this).prop('checked', true);
                var idx = Number($(this).data('col-idx'));
                table.column(idx).visible(true, false);
            });
            table.columns.adjust().draw(false);
            saveColVisPrefs();
        });
    })();

    function buildInlineCellHtml(meta, row) {
        var key = meta.key;
        if (key === '_actions') {
            var id = Number(row.lead_id);
            return '<div class="ls-action-btns">' +
                '<button type="button" class="btn btn-success btn-sm py-0 px-1 ls-btn-inline-save" data-id="' + id + '" title="Save"><i class="bi bi-check-lg"></i></button>' +
                '<button type="button" class="btn btn-secondary btn-sm py-0 px-1 ls-btn-inline-cancel" data-id="' + id + '" title="Cancel"><i class="bi bi-x-lg"></i></button>' +
                '</div>';
        }
        if (meta.is_system !== 1) {
            var grp = meta.editable_group || 'all';
            var groupBlocked = (grp === 'bank_login' && !CAN_EDIT_BANK_FIELDS) || (grp === 'admin_only' && !CAN_OVERRIDE_FINAL);
            if (groupBlocked) return null;
            var customVals = (row.custom_fields && typeof row.custom_fields === 'object') ? row.custom_fields : {};
            var cVal = customVals[key] !== undefined ? customVals[key] : (row['custom_' + key] || '');
            if (meta.field_type === 'select') {
                var sHtml = '<select class="form-select form-select-sm ls-inline-input" data-custom-key="' + esc(key) + '"><option value="">Select</option>';
                (meta.options || []).forEach(function (optVal) {
                    var sel = String(cVal) === String(optVal) ? ' selected' : '';
                    sHtml += '<option value="' + esc(optVal) + '"' + sel + '>' + esc(optVal) + '</option>';
                });
                sHtml += '</select>';
                return sHtml;
            }
            var htmlType = ['number', 'date', 'email'].indexOf(meta.field_type) !== -1 ? meta.field_type : 'text';
            return '<input type="' + htmlType + '" class="form-control form-control-sm ls-inline-input" data-custom-key="' + esc(key) + '" value="' + esc(cVal) + '">';
        }
        if (key === 'login_date') {
            return '<input type="date" class="form-control form-control-sm ls-inline-input" data-field="login_date" value="' + esc(row.login_date || row.sheet_date || '') + '">';
        }
        if (key === 'customer_name') {
            return '<input type="text" class="form-control form-control-sm ls-inline-input" data-field="customer_name" value="' + esc(row.customer_name || '') + '" required>';
        }
        if (['company_name', 'net_salary', 'salary_account', 'loan_amount', 'loan_tenure', 'promo_code', 'bt_details', 'remarks', 'other_info'].indexOf(key) !== -1) {
            return '<input type="text" class="form-control form-control-sm ls-inline-input" data-field="' + esc(key) + '" value="' + esc(row[key] || '') + '">';
        }
        if (key === 'status') {
            var curCase = String(row.login_case_status || '');
            if (curCase !== '') {
                var csHtml = '<select class="form-select form-select-sm ls-inline-input" data-field="login_case_status">';
                CASE_STATUS_OPTIONS.forEach(function (opt) {
                    var sel = curCase.toUpperCase() === opt.value.toUpperCase() ? ' selected' : '';
                    csHtml += '<option value="' + esc(opt.value) + '"' + sel + '>' + esc(opt.label) + '</option>';
                });
                csHtml += '</select>';
                return csHtml;
            }
            var curStage = String(row.lead_stage_new || 'NEW');
            var sgHtml = '<select class="form-select form-select-sm ls-inline-input" data-field="lead_stage_new">';
            SALES_STAGE_OPTIONS.forEach(function (opt) {
                var sel = curStage.toUpperCase() === opt.value.toUpperCase() ? ' selected' : '';
                sgHtml += '<option value="' + esc(opt.value) + '"' + sel + '>' + esc(opt.label) + '</option>';
            });
            sgHtml += '</select>';
            return sgHtml;
        }
        if (CAN_EDIT_BANK_FIELDS) {
            if (key === 'login_bank_name') {
                return '<input type="text" class="form-control form-control-sm ls-inline-input" data-field="login_bank_name" list="lsBankDatalist" value="' + esc(row.login_bank_name || row.target_bank_name || row.bank_name || '') + '">';
            }
            if (key === 'login_mode') {
                var lmHtml = '<select class="form-select form-select-sm ls-inline-input" data-field="login_mode"><option value="">Select Mode</option>';
                LOGIN_MODE_OPTIONS.forEach(function (m) {
                    var sel = String(row.login_mode || '') === String(m) ? ' selected' : '';
                    lmHtml += '<option value="' + esc(m) + '"' + sel + '>' + esc(m) + '</option>';
                });
                lmHtml += '</select>';
                return lmHtml;
            }
            if (key === 'loan_type') {
                return '<input type="text" class="form-control form-control-sm ls-inline-input" data-field="loan_type" list="lsLoanTypeDatalist" value="' + esc(row.loan_type || '') + '">';
            }
            if (['loan_app_no', 'login_location', 'bank_rm_name', 'dsa_name'].indexOf(key) !== -1) {
                return '<input type="text" class="form-control form-control-sm ls-inline-input" data-field="' + esc(key) + '" value="' + esc(row[key] || '') + '">';
            }
        }
        return null;
    }

    function exitInlineEdit(leadId) {
        if (!leadId) return;
        var $tr = $('#leadSheetTable tbody tr[data-lead-id="' + leadId + '"]');
        $tr.removeClass('ls-row-editing');
        var row = rowCache[leadId];
        if (row && $tr.length) {
            var $tds = $tr.children('td');
            dynamicColumns.forEach(function (colDef, idx) {
                var val = colDef.data ? row[colDef.data] : null;
                $tds.eq(idx).html(colDef.render(val, 'display', row));
            });
        }
        if (editingLeadId === leadId) {
            editingLeadId = null;
        }
    }

    function enterInlineEdit(leadId) {
        var row = rowCache[leadId];
        if (!row || !row.can_edit || (row.is_locked_final && !CAN_OVERRIDE_FINAL)) return;
        if (editingLeadId !== null && editingLeadId !== leadId) {
            exitInlineEdit(editingLeadId);
        }
        var $tr = $('#leadSheetTable tbody tr[data-lead-id="' + leadId + '"]');
        if (!$tr.length) return;
        editingLeadId = leadId;
        $tr.addClass('ls-row-editing');
        var $tds = $tr.children('td');
        colMetaList.forEach(function (meta, idx) {
            var html = buildInlineCellHtml(meta, row);
            if (html !== null) {
                $tds.eq(idx).html(html);
            }
        });
        $tr.find('input.ls-inline-input').first().trigger('focus');
    }

    function submitInlineEdit(leadId) {
        var row = rowCache[leadId];
        var $tr = $('#leadSheetTable tbody tr[data-lead-id="' + leadId + '"]');
        if (!row || !$tr.length) return;

        var readField = function (name, fallback) {
            var $el = $tr.find('[data-field="' + name + '"]');
            return $el.length ? String($el.val() || '').trim() : String(fallback || '');
        };

        var customerName = readField('customer_name', row.customer_name || '');
        if (!customerName) {
            showToast('Customer name is required.', false);
            $tr.find('[data-field="customer_name"]').trigger('focus');
            return;
        }

        var params = new URLSearchParams();
        params.append('ajax', '1');
        params.append('action', 'save_lead');
        params.append('csrf_token', CSRF_TOKEN);
        params.append('lead_id', String(leadId));
        params.append('keep_existing_mobile', '1');
        params.append('assigned_to', String(row.assigned_to || 0));
        params.append('other_info_2', String(row.other_info_2 || ''));

        params.append('login_date', readField('login_date', row.login_date || row.sheet_date || ''));
        params.append('customer_name', customerName);
        params.append('company_name', readField('company_name', row.company_name || ''));
        params.append('net_salary', readField('net_salary', row.net_salary || ''));
        params.append('salary_account', readField('salary_account', row.salary_account || ''));
        params.append('loan_amount', readField('loan_amount', row.loan_amount || ''));
        params.append('loan_tenure', readField('loan_tenure', row.loan_tenure || ''));
        params.append('promo_code', readField('promo_code', row.promo_code || ''));
        params.append('bt_details', readField('bt_details', row.bt_details || ''));
        params.append('remarks', readField('remarks', row.remarks || ''));
        params.append('other_info', readField('other_info', row.other_info || ''));

        params.append('login_bank_name', readField('login_bank_name', row.login_bank_name || row.target_bank_name || row.bank_name || ''));
        params.append('login_mode', readField('login_mode', row.login_mode || ''));
        params.append('loan_type', readField('loan_type', row.loan_type || ''));
        params.append('loan_app_no', readField('loan_app_no', row.loan_app_no || ''));
        params.append('login_location', readField('login_location', row.login_location || ''));
        params.append('bank_rm_name', readField('bank_rm_name', row.bank_rm_name || ''));
        params.append('dsa_name', readField('dsa_name', row.dsa_name || ''));

        var $caseSel = $tr.find('[data-field="login_case_status"]');
        var $stageSel = $tr.find('[data-field="lead_stage_new"]');
        if ($caseSel.length) {
            params.append('login_case_status', String($caseSel.val() || ''));
            params.append('lead_stage_new', String(row.lead_stage_new || 'DOC_PICKUP'));
        } else if ($stageSel.length) {
            params.append('lead_stage_new', String($stageSel.val() || 'NEW'));
            params.append('login_case_status', '');
        } else {
            params.append('lead_stage_new', String(row.lead_stage_new || 'NEW'));
            params.append('login_case_status', String(row.login_case_status || ''));
        }

        var mergedCustom = {};
        if (row.custom_fields && typeof row.custom_fields === 'object') {
            Object.keys(row.custom_fields).forEach(function (k) {
                mergedCustom[k] = row.custom_fields[k];
            });
        }
        $tr.find('[data-custom-key]').each(function () {
            var ck = String($(this).data('custom-key') || '');
            if (ck !== '') {
                mergedCustom[ck] = String($(this).val() || '');
            }
        });
        Object.keys(mergedCustom).forEach(function (k) {
            params.append('custom_fields[' + k + ']', mergedCustom[k] !== null && mergedCustom[k] !== undefined ? String(mergedCustom[k]) : '');
        });

        var $saveBtn = $tr.find('.ls-btn-inline-save').prop('disabled', true);
        fetch(UPDATE_URL, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/x-www-form-urlencoded',
                'X-Requested-With': 'XMLHttpRequest'
            },
            body: params.toString()
        })
        .then(function (r) { return r.json(); })
        .then(function (j) {
            if (!j.success) {
                $saveBtn.prop('disabled', false);
                showToast(extractApiError(j, 'Update failed'), false);
                return;
            }
            editingLeadId = null;
            showToast(j.message || 'Lead updated successfully.', true);
            table.ajax.reload(null, false);
        })
        .catch(function () {
            $saveBtn.prop('disabled', false);
            showToast('Network error saving lead', false);
        });
    }

    function handleInlineSave(leadId) {
        var row = rowCache[leadId];
        var $tr = $('#leadSheetTable tbody tr[data-lead-id="' + leadId + '"]');
        if (!row || !$tr.length) return;

        var custName = String($tr.find('[data-field="customer_name"]').val() || '').trim();
        if ($tr.find('[data-field="customer_name"]').length && !custName) {
            showToast('Customer name is required.', false);
            $tr.find('[data-field="customer_name"]').trigger('focus');
            return;
        }

        var $caseSel = $tr.find('[data-field="login_case_status"]');
        var $stageSel = $tr.find('[data-field="lead_stage_new"]');
        var nextCase = ($caseSel.length ? String($caseSel.val() || '') : String(row.login_case_status || '')).toUpperCase();
        var nextStage = ($stageSel.length ? String($stageSel.val() || '') : String(row.lead_stage_new || '')).toUpperCase();

        if (!CAN_OVERRIDE_FINAL && (nextCase === 'DISBURSED' || nextCase === 'REJECT' || nextStage === 'REJECT')) {
            var lbl = (nextCase === 'DISBURSED' || nextCase === 'REJECT') ? nextCase : nextStage;
            openFinalityWarning(lbl, function () { submitInlineEdit(leadId); });
            return;
        }
        submitInlineEdit(leadId);
    }

    $('#leadSheetTable tbody').on('click', '.ls-btn-inline-cancel', function () {
        exitInlineEdit(Number($(this).data('id')));
    });

    $('#leadSheetTable tbody').on('click', '.ls-btn-inline-save', function () {
        handleInlineSave(Number($(this).data('id')));
    });

    $('#leadSheetTable tbody').on('click', 'tr', function (e) {
        if ($(e.target).closest('a, button, input, select, textarea').length) {
            return;
        }
        var id = Number($(this).attr('data-lead-id') || 0);
        if (!id || editingLeadId === id) return;
        var row = rowCache[id];
        if (!row || !row.can_edit || (row.is_locked_final && !CAN_OVERRIDE_FINAL)) {
            return;
        }
        enterInlineEdit(id);
    });

    $('#leadSheetTable tbody').on('keydown', '.ls-inline-input', function (e) {
        if (e.key === 'Escape') {
            e.preventDefault();
            exitInlineEdit(editingLeadId);
        } else if (e.key === 'Enter' && this.tagName === 'INPUT') {
            e.preventDefault();
            handleInlineSave(editingLeadId);
        }
    });

    function postQueueAction(payload, onSuccess) {
        payload.csrf_token = CSRF_TOKEN;
        fetch(QUEUE_ACTION_URL, {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body: new URLSearchParams(payload).toString()
        })
        .then(function (r) { return r.json(); })
        .then(function (j) {
            if (!j.success) {
                showToast(extractApiError(j, 'Action failed'), false);
                return;
            }
            showToast(j.message || 'Updated successfully', true);
            table.ajax.reload(null, false);
            if (onSuccess) onSuccess(j);
        })
        .catch(function () { showToast('Network error while performing action', false); });
    }

    function openFinalityWarning(statusLabel, onConfirm) {
        pendingFinalCallback = onConfirm;
        $('#fcTargetStatusLabel').text(statusLabel);
        bootstrap.Modal.getOrCreateInstance(document.getElementById('sheetFinalityConfirmModal')).show();
    }

    $('#fcConfirmProceedBtn').on('click', function () {
        var modal = bootstrap.Modal.getInstance(document.getElementById('sheetFinalityConfirmModal'));
        if (modal) modal.hide();
        if (typeof pendingFinalCallback === 'function') {
            var fn = pendingFinalCallback;
            pendingFinalCallback = null;
            fn();
        }
    });

    function updateMultiFilterButton($wrap) {
        var count = $wrap.find('.ls-ms-cb:checked').length;
        var defLabel = $wrap.data('default-label') || 'All';
        var cntLabel = $wrap.data('count-label') || 'Selected';
        var $btn = $wrap.find('.ls-ms-btn');
        if (count > 0) {
            $btn.text(cntLabel + ' (' + count + ')').addClass('active');
        } else {
            $btn.text(defLabel).removeClass('active');
        }
    }

    function getActiveFilterPayload() {
        return {
            tab: activeTab,
            range: $('#lsFilterRange').val() || 'this_month',
            from: $('#lsFilterFrom').val() || '',
            to: $('#lsFilterTo').val() || '',
            bank: getMultiFilterValues('bank'),
            status: getMultiFilterValues('status'),
            officer_id: getMultiFilterValues('officer_id'),
            team_id: getMultiFilterValues('team_id'),
            loan_type: getMultiFilterValues('loan_type'),
            q: ($('#lsFilterSearch').val() || '').trim()
        };
    }

    function saveActiveFilterPreferences() {
        var f = getActiveFilterPayload();
        fetch(FILTER_STATE_URL, {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body: new URLSearchParams({
                csrf_token: CSRF_TOKEN,
                page_key: FILTER_PREF_PAGE_KEY,
                state_json: JSON.stringify(f)
            }).toString()
        }).catch(function () {});
    }

    function getHiddenColKeys() {
        var $cbs = $('#lsColVisMenu .ls-colvis-cb');
        if ($cbs.length) {
            var hidden = [];
            $cbs.each(function () {
                if (!$(this).is(':checked')) {
                    hidden.push(String($(this).data('col-key')));
                }
            });
            return hidden;
        }
        return Array.from(hiddenColSet);
    }

    $('#lsExportExcelBtn').on('click', function () {
        if (!CAN_EXPORT) return;
        var f = getActiveFilterPayload();
        var params = new URLSearchParams();
        params.set('format', 'xls');
        params.set('mode', SHEET_MODE);
        params.set('tab', activeTab);
        params.set('range', f.range);
        if (f.from) params.set('from', f.from);
        if (f.to) params.set('to', f.to);
        if (f.q) params.set('q', f.q);
        f.bank.forEach(function (v) { params.append('bank[]', v); });
        f.status.forEach(function (v) { params.append('status[]', v); });
        f.officer_id.forEach(function (v) { params.append('officer_id[]', v); });
        f.team_id.forEach(function (v) { params.append('team_id[]', v); });
        f.loan_type.forEach(function (v) { params.append('loan_type[]', v); });
        getHiddenColKeys().forEach(function (v) { params.append('hidden_cols[]', v); });
        window.location.href = EXPORT_URL + '?' + params.toString();
    });

    function syncUrlState() {
        if (!window.history || !window.history.replaceState) return;
        var f = getActiveFilterPayload();
        var params = new URLSearchParams();
        if (activeView === 'kanban') params.set('view', 'kanban');
        if (f.range && f.range !== 'all') params.set('range', f.range);
        if (f.from) params.set('from', f.from);
        if (f.to) params.set('to', f.to);
        if (f.bank.length) params.set('bank', f.bank.join(','));
        if (f.status.length) params.set('status', f.status.join(','));
        if (f.officer_id.length) params.set('officer_id', f.officer_id.join(','));
        if (f.team_id.length) params.set('team_id', f.team_id.join(','));
        if (f.loan_type.length) params.set('loan_type', f.loan_type.join(','));
        if (f.q) params.set('q', f.q);
        var qs = params.toString();
        window.history.replaceState({}, '', SHEET_BASE_URL + (qs ? ('?' + qs) : ''));
    }

    function reloadActiveView(resetPaging) {
        syncUrlState();
        saveActiveFilterPreferences();
        if (activeView === 'kanban') {
            reloadKanbanBoard();
        } else {
            table.ajax.reload(null, resetPaging !== false);
        }
    }

    $('.ls-ms-filter').on('shown.bs.dropdown', function () {
        var $search = $(this).find('.ls-ms-search');
        if ($search.length) {
            $search.trigger('focus');
        }
    });

    $('.ls-ms-filter').on('input', '.ls-ms-search', function () {
        var term = String($(this).val() || '').trim().toLowerCase();
        var $list = $(this).closest('.ls-ms-menu').find('.ls-ms-list');
        var visibleCount = 0;
        $list.find('.ls-ms-item').each(function () {
            var hay = String($(this).data('search') || '');
            var match = term === '' || hay.indexOf(term) !== -1;
            $(this).toggleClass('d-none', !match);
            if (match) visibleCount++;
        });
        $list.find('.ls-ms-empty').toggleClass('d-none', visibleCount > 0);
    });

    $('.ls-ms-filter').on('change', '.ls-ms-cb', function () {
        updateMultiFilterButton($(this).closest('.ls-ms-filter'));
        reloadActiveView(true);
    });

    $('.ls-ms-filter').on('click', '.ls-ms-select-all', function () {
        var $wrap = $(this).closest('.ls-ms-filter');
        $wrap.find('.ls-ms-item:not(.d-none) .ls-ms-cb').prop('checked', true);
        updateMultiFilterButton($wrap);
        reloadActiveView(true);
    });

    $('.ls-ms-filter').on('click', '.ls-ms-clear', function () {
        var $wrap = $(this).closest('.ls-ms-filter');
        $wrap.find('.ls-ms-cb').prop('checked', false);
        updateMultiFilterButton($wrap);
        reloadActiveView(true);
    });

    // Queue Tabs
    $('#lsQueueTabs').on('click', '.ls-tab-btn', function () {
        $('#lsQueueTabs .ls-tab-btn').removeClass('active');
        $(this).addClass('active');
        activeTab = $(this).data('tab');
        saveActiveFilterPreferences();
        if (activeView === 'kanban') {
            setActiveView('sheet');
        } else {
            table.ajax.reload();
        }
    });

    // Filters
    function syncPeriodPills(rangeVal) {
        $('#lsPeriodPills .ls-period-pill').removeClass('active');
        $('#lsPeriodPills .ls-period-pill[data-range="' + rangeVal + '"]').addClass('active');
    }

    $('#lsPeriodPills').on('click', '.ls-period-pill', function () {
        var rVal = $(this).data('range') || 'this_month';
        $('#lsFilterRange').val(rVal).trigger('change');
    });

    $('#lsFilterRange').on('change', function () {
        var val = $(this).val() || 'this_month';
        syncPeriodPills(val);
        var isCustom = val === 'custom';
        $('#lsCustomDateFromWrap').toggleClass('d-none', !isCustom).toggleClass('d-inline-flex', isCustom);
        $('#lsCustomDateToWrap').toggleClass('d-none', !isCustom).toggleClass('d-inline-flex', isCustom);
        if (!isCustom) {
            reloadActiveView(true);
        } else {
            syncUrlState();
            saveActiveFilterPreferences();
        }
    });
    $('#lsFilterFrom, #lsFilterTo').on('change', function () {
        reloadActiveView(true);
    });
    var searchTimer = null;
    $('#lsFilterSearch').on('input', function () {
        clearTimeout(searchTimer);
        searchTimer = setTimeout(function () { reloadActiveView(true); }, 300);
    });
    $('#lsFilterSearch').on('keydown', function (e) {
        if (e.key === 'Enter') {
            e.preventDefault();
            clearTimeout(searchTimer);
            reloadActiveView(true);
        }
    });
    $('#lsSearchBtn').on('click', function () {
        clearTimeout(searchTimer);
        reloadActiveView(true);
    });
    $('#lsResetFiltersBtn').on('click', function () {
        $('#lsFilterRange').val('this_month');
        syncPeriodPills('this_month');
        $('#lsCustomDateFromWrap, #lsCustomDateToWrap').addClass('d-none').removeClass('d-inline-flex');
        $('#lsFilterFrom, #lsFilterTo, #lsFilterSearch').val('');
        $('#lsSortSelect').val('updated_desc');
        $('.ls-ms-filter').each(function () {
            $(this).find('.ls-ms-search').val('');
            $(this).find('.ls-ms-item').removeClass('d-none');
            $(this).find('.ls-ms-cb').prop('checked', false);
            updateMultiFilterButton($(this));
        });
        reloadActiveView(true);
    });

    // Embedded Dark Kanban Board
    var kanbanReloadSeq = 0;
    var kanbanCardsPerStage = 20;
    var draggedCard = null;
    var sourceColBody = null;
    var sourceStage = null;

    function appendKanbanFilters(fd, filters) {
        fd.append('range', filters.range || 'all');
        if (filters.from) fd.append('from', filters.from);
        if (filters.to) fd.append('to', filters.to);
        filters.bank.forEach(function (v) { fd.append('bank[]', v); });
        filters.status.forEach(function (v) { fd.append('status[]', v); });
        filters.officer_id.forEach(function (v) { fd.append('officer_id[]', v); });
        filters.team_id.forEach(function (v) { fd.append('team_id[]', v); });
        filters.loan_type.forEach(function (v) { fd.append('loan_type[]', v); });
        if (filters.q) fd.append('q', filters.q);
    }

    function updateKanbanVisibleCount() {
        var visible = 0;
        document.querySelectorAll('#lsKanbanContainer .pl-col').forEach(function (col) {
            if (col.style.display !== 'none') {
                visible += col.querySelectorAll('.pl-card').length;
            }
        });
        var visEl = document.getElementById('plVisibleCount');
        if (visEl) visEl.textContent = visible.toLocaleString();
    }

    function updateKanbanCountsUI(data) {
        if (!data || !data.counts) return;
        KANBAN_STAGES.forEach(function (st) {
            var cnt = Number(data.counts[st] || 0);
            var badge = document.querySelector('#lsKanbanContainer .pl-stage-count[data-stage="' + st + '"]');
            if (badge) badge.textContent = cnt.toLocaleString();
        });
        var totalAllEl = document.getElementById('plTotalAllCount');
        if (totalAllEl && data.total_all !== undefined) {
            totalAllEl.textContent = Number(data.total_all).toLocaleString();
        }
    }

    function initKanbanExpandButtons(scope) {
        var root = scope || document.getElementById('lsKanbanContainer');
        if (!root) return;
        root.querySelectorAll('.pl-expand-btn').forEach(function (btn) {
            if (btn.__bound) return;
            btn.__bound = true;
            btn.addEventListener('click', function (e) {
                e.stopPropagation();
                this.closest('.pl-card').classList.toggle('expanded');
            });
        });
    }

    function initKanbanDraggables(scope) {
        if (!CAN_MOVE_STAGE) return;
        var root = scope || document.getElementById('lsKanbanContainer');
        if (!root) return;
        root.querySelectorAll('.pl-card[draggable="true"]').forEach(function (card) {
            if (card.__dragBound) return;
            card.__dragBound = true;
            card.addEventListener('dragstart', function (e) {
                draggedCard = this;
                sourceColBody = this.closest('.pl-col-body');
                sourceStage = this.getAttribute('data-stage') || (sourceColBody ? sourceColBody.getAttribute('data-stage') : '');
                this.classList.add('is-dragging');
                e.dataTransfer.effectAllowed = 'move';
                e.dataTransfer.setData('text/plain', JSON.stringify({
                    leadId: this.getAttribute('data-lead-id'),
                    fromStage: sourceStage
                }));
            });
            card.addEventListener('dragend', function () {
                this.classList.remove('is-dragging');
                document.querySelectorAll('#lsKanbanContainer .pl-col-body').forEach(function (col) {
                    col.classList.remove('is-drop-target');
                });
                draggedCard = null;
                sourceColBody = null;
                sourceStage = null;
            });
        });
    }

    function executeKanbanMove(movingCard, origColBody, targetColBody, fromStage, targetStage, reworkReason) {
        if (!movingCard || !targetColBody) return;
        var cardLeadId = movingCard.getAttribute('data-lead-id');
        var cardsContainer = targetColBody.querySelector('.pl-cards-container');
        var targetEmpty = targetColBody.querySelector('.pl-empty');
        var origContainer = origColBody ? origColBody.querySelector('.pl-cards-container') : null;
        var origEmpty = origColBody ? origColBody.querySelector('.pl-empty') : null;

        cardsContainer.prepend(movingCard);
        movingCard.setAttribute('data-stage', targetStage);
        movingCard.className = movingCard.className.replace(/status-card-[a-z_]+/g, '').trim();
        movingCard.classList.add('status-card-' + targetStage.toLowerCase());
        if (targetEmpty) targetEmpty.style.display = 'none';
        if (origContainer && origContainer.children.length === 0 && origEmpty) {
            origEmpty.style.display = '';
        }

        var fd = new FormData();
        fd.append('action', 'move_stage');
        fd.append('board', SHEET_MODE);
        fd.append('lead_id', cardLeadId);
        fd.append('new_stage', targetStage);
        if (reworkReason) fd.append('rework_reason', reworkReason);
        appendKanbanFilters(fd, getActiveFilterPayload());
        fd.append('csrf_token', CSRF_TOKEN);

        fetch(PIPELINE_AJAX_URL, {
            method: 'POST',
            body: fd,
            headers: { 'X-Requested-With': 'XMLHttpRequest' }
        })
        .then(function (res) { return res.json(); })
        .then(function (data) {
            if (!data.success) {
                throw new Error(extractApiError(data, 'Failed to update stage'));
            }
            showToast(data.message || 'Lead moved successfully', true);
            if (data.is_locked_final === 1 && !CAN_OVERRIDE_FINAL) {
                movingCard.setAttribute('draggable', 'false');
                var handle = movingCard.querySelector('.pl-drag-handle');
                if (handle) handle.remove();
            }
            updateKanbanCountsUI(data);
        })
        .catch(function (err) {
            if (origContainer && movingCard) {
                origContainer.prepend(movingCard);
                movingCard.setAttribute('data-stage', fromStage);
                movingCard.className = movingCard.className.replace(/status-card-[a-z_]+/g, '').trim();
                movingCard.classList.add('status-card-' + fromStage.toLowerCase());
                if (origEmpty) origEmpty.style.display = 'none';
                if (cardsContainer.children.length === 0 && targetEmpty) {
                    targetEmpty.style.display = '';
                }
            }
            showToast(err.message || 'Error moving lead', false);
        });
    }

    document.querySelectorAll('#lsKanbanContainer .pl-col-body').forEach(function (colBody) {
        colBody.addEventListener('dragover', function (e) {
            if (!CAN_MOVE_STAGE || !draggedCard) return;
            e.preventDefault();
            e.dataTransfer.dropEffect = 'move';
            if (!this.classList.contains('is-drop-target')) {
                this.classList.add('is-drop-target');
            }
        });
        colBody.addEventListener('dragleave', function (e) {
            if (e.relatedTarget && this.contains(e.relatedTarget)) return;
            this.classList.remove('is-drop-target');
        });
        colBody.addEventListener('drop', function (e) {
            if (!CAN_MOVE_STAGE || !draggedCard) return;
            if (draggedCard.getAttribute('draggable') !== 'true') return;
            e.preventDefault();
            this.classList.remove('is-drop-target');

            var targetColBody = this;
            var targetStage = this.getAttribute('data-stage');
            var movingCard = draggedCard;
            var origColBody = sourceColBody;
            var fromStage = sourceStage;
            if (!targetStage || fromStage === targetStage) return;

            if (SHEET_MODE === 'login' && targetStage === 'REWORK') {
                pendingReworkCallback = function (reason) {
                    executeKanbanMove(movingCard, origColBody, targetColBody, fromStage, targetStage, reason);
                };
                $('#rwLeadId').val(movingCard.getAttribute('data-lead-id'));
                $('#rwReasonInput').val('');
                bootstrap.Modal.getOrCreateInstance(document.getElementById('sheetReworkModal')).show();
                return;
            }

            if (!CAN_OVERRIDE_FINAL && (targetStage === 'DISBURSED' || targetStage === 'REJECT')) {
                openFinalityWarning(targetStage, function () {
                    executeKanbanMove(movingCard, origColBody, targetColBody, fromStage, targetStage, '');
                });
                return;
            }

            executeKanbanMove(movingCard, origColBody, targetColBody, fromStage, targetStage, '');
        });
    });

    function attachKanbanLoadMore() {
        document.querySelectorAll('#lsKanbanContainer .pl-load-more-btn').forEach(function (btn) {
            if (btn.__bound) return;
            btn.__bound = true;
            btn.addEventListener('click', function () {
                var btnEl = this;
                var stage = btnEl.getAttribute('data-stage');
                var offset = parseInt(btnEl.getAttribute('data-offset'), 10) || 0;
                var limit = parseInt(btnEl.getAttribute('data-limit'), 10) || kanbanCardsPerStage;
                var origHtml = btnEl.innerHTML;
                btnEl.disabled = true;
                btnEl.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Loading...';

                var fd = new FormData();
                fd.append('action', 'load_more');
                fd.append('board', SHEET_MODE);
                fd.append('stage', stage);
                fd.append('offset', String(offset));
                fd.append('limit', String(limit));
                appendKanbanFilters(fd, getActiveFilterPayload());
                fd.append('csrf_token', CSRF_TOKEN);

                fetch(PIPELINE_AJAX_URL, {
                    method: 'POST',
                    body: fd,
                    headers: { 'X-Requested-With': 'XMLHttpRequest' }
                })
                .then(function (res) { return res.json(); })
                .then(function (data) {
                    btnEl.disabled = false;
                    btnEl.innerHTML = origHtml;
                    if (!data.success) {
                        showToast(extractApiError(data, 'Failed to load more leads'), false);
                        return;
                    }
                    var colBody = btnEl.closest('.pl-col-body');
                    var container = colBody.querySelector('.pl-cards-container');
                    if (container && data.html) {
                        var temp = document.createElement('div');
                        temp.innerHTML = data.html;
                        while (temp.firstChild) {
                            container.appendChild(temp.firstChild);
                        }
                        initKanbanExpandButtons(container);
                        initKanbanDraggables(container);
                    }
                    btnEl.setAttribute('data-offset', String(offset + data.count));
                    var remEl = btnEl.querySelector('.pl-remaining-count');
                    if (remEl) remEl.textContent = Number(data.remaining).toLocaleString();
                    if (data.remaining <= 0) btnEl.style.display = 'none';
                    updateKanbanVisibleCount();
                })
                .catch(function () {
                    btnEl.disabled = false;
                    btnEl.innerHTML = origHtml;
                    showToast('Network error loading cards', false);
                });
            });
        });
    }

    function reloadKanbanBoard() {
        var seq = ++kanbanReloadSeq;
        var filters = getActiveFilterPayload();

        var countFd = new FormData();
        countFd.append('action', 'counts');
        countFd.append('board', SHEET_MODE);
        appendKanbanFilters(countFd, filters);
        countFd.append('csrf_token', CSRF_TOKEN);

        fetch(PIPELINE_AJAX_URL, {
            method: 'POST',
            body: countFd,
            headers: { 'X-Requested-With': 'XMLHttpRequest' }
        })
        .then(function (res) { return res.json(); })
        .then(function (data) {
            if (seq !== kanbanReloadSeq || !data.success) return;
            updateKanbanCountsUI(data);
        });

        var activeStatusSet = filters.status.map(function (s) { return String(s).toUpperCase(); });
        var stagesToLoad = [];
        document.querySelectorAll('#lsKanbanContainer .pl-col').forEach(function (col) {
            var st = (col.getAttribute('data-status') || '').toUpperCase();
            if (activeStatusSet.length > 0 && activeStatusSet.indexOf(st) === -1) {
                col.style.display = 'none';
            } else {
                col.style.display = '';
                stagesToLoad.push({ col: col, stage: st });
            }
        });

        var colPromises = stagesToLoad.map(function (item) {
            var fd = new FormData();
            fd.append('action', 'load_column');
            fd.append('board', SHEET_MODE);
            fd.append('stage', item.stage);
            fd.append('offset', '0');
            fd.append('limit', String(kanbanCardsPerStage));
            appendKanbanFilters(fd, filters);
            fd.append('csrf_token', CSRF_TOKEN);

            return fetch(PIPELINE_AJAX_URL, {
                method: 'POST',
                body: fd,
                headers: { 'X-Requested-With': 'XMLHttpRequest' }
            })
            .then(function (res) { return res.json(); })
            .then(function (data) {
                if (seq !== kanbanReloadSeq || !data.success) return;
                var colBody = item.col.querySelector('.pl-col-body');
                if (!colBody) return;
                var container = colBody.querySelector('.pl-cards-container');
                var empty = colBody.querySelector('.pl-empty');
                if (container) {
                    container.innerHTML = data.html || '';
                    initKanbanExpandButtons(container);
                    initKanbanDraggables(container);
                }
                if (empty) {
                    empty.style.display = (data.count > 0) ? 'none' : '';
                }
                var loadMoreBtn = colBody.querySelector('.pl-load-more-btn');
                if (data.remaining > 0) {
                    if (!loadMoreBtn) {
                        loadMoreBtn = document.createElement('button');
                        loadMoreBtn.type = 'button';
                        loadMoreBtn.className = 'btn btn-sm btn-outline-secondary w-100 pl-load-more-btn mt-2';
                        loadMoreBtn.setAttribute('data-stage', item.stage);
                        loadMoreBtn.setAttribute('data-limit', String(kanbanCardsPerStage));
                        loadMoreBtn.innerHTML = '<i class="bi bi-chevron-double-down me-1"></i>Load More (<span class="pl-remaining-count"></span> left)';
                        colBody.appendChild(loadMoreBtn);
                        attachKanbanLoadMore();
                    }
                    loadMoreBtn.setAttribute('data-offset', String(data.count));
                    var remEl = loadMoreBtn.querySelector('.pl-remaining-count');
                    if (remEl) remEl.textContent = Number(data.remaining).toLocaleString();
                    loadMoreBtn.style.display = '';
                } else if (loadMoreBtn) {
                    loadMoreBtn.style.display = 'none';
                }
            });
        });

        Promise.all(colPromises).then(function () {
            if (seq === kanbanReloadSeq) {
                updateKanbanVisibleCount();
            }
        });
    }

    function setActiveView(view) {
        activeView = view === 'kanban' ? 'kanban' : 'sheet';
        $('#leadSheetTableCard').toggleClass('d-none', activeView === 'kanban');
        $('#lsKanbanContainer').toggleClass('d-none', activeView === 'sheet');
        $('#lsViewSheetBtn')
            .toggleClass('btn-primary active', activeView === 'sheet')
            .toggleClass('btn-secondary', activeView !== 'sheet');
        $('#lsViewKanbanBtn')
            .toggleClass('btn-primary active', activeView === 'kanban')
            .toggleClass('btn-secondary', activeView !== 'kanban');
        syncUrlState();
        if (activeView === 'kanban') {
            reloadKanbanBoard();
        } else {
            table.ajax.reload(null, false);
        }
    }

    $('#lsViewSheetBtn').on('click', function () {
        setActiveView('sheet');
    });

    $('#lsViewKanbanBtn').on('click', function () {
        setActiveView('kanban');
    });

    if (activeView === 'kanban') {
        reloadKanbanBoard();
    }

    function qeDateOnly(val) {
        if (!val) return '';
        var s = String(val).trim();
        return s.length >= 10 ? s.slice(0, 10) : s;
    }

    function filterQeAssignedOptions() {
        var term = String($('#qeAssignedSearch').val() || '').trim().toLowerCase();
        var visible = 0;
        $('#qeAssignedSelect option').each(function () {
            var hay = String($(this).data('search') || $(this).text() || '').toLowerCase();
            var show = term === '' || hay.indexOf(term) !== -1;
            $(this).toggle(show);
            if (show) visible++;
        });
    }

    // Quick Edit Modal
    function openQuickEdit(id) {
        var row = rowCache[id];
        if (!row) return;
        $('#qeLeadIdLabel').text(id);
        $('#qeLeadId').val(id);
        $('#qeCustomerTitle').text(row.customer_name || 'Unnamed lead');
        var badgeCls = row.status_badge_class ? String(row.status_badge_class) : 'bg-secondary';
        $('#qeStatusBadge').attr('class', 'badge ' + badgeCls).text(row.status_label || 'Lead');
        $('#qeOpenFullLink').attr('href', VIEW_BASE_URL + '?id=' + id);
        if (CAN_EDIT_ASSIGNMENT) {
            $('#qeAssignedSelect').val(String(row.assigned_to || 0));
            $('#qeAssignedSearch').val('');
            filterQeAssignedOptions();
        } else {
            $('#qeAssignedToHidden').val(row.assigned_to || 0);
            var officerLbl = row.officer_name ? String(row.officer_name) : ('User #' + (row.assigned_to || 0));
            $('#qeAssignedReadonly').val(officerLbl);
        }
        $('#qeLeadStatusNew').val(row.lead_status_new || 'LEAD');
        $('#qeLoginDate').val(qeDateOnly(row.login_date || row.sheet_date || ''));
        $('#qeNextFollowup').val(qeDateOnly(row.next_followup_at || ''));
        $('#qeLoginStatus').val(row.login_status || '');
        $('#qeLoginStatusHidden').val(row.login_status || '');
        $('#qeCustomerName').val(row.customer_name || '');
        if (CAN_VIEW_FULL_PHONE) {
            $('#qeMobile').val(row.mobile || '').prop('readonly', false);
            $('#qeKeepExistingMobile').val('0');
        } else {
            $('#qeMobile').val(row.mobile_display || '').prop('readonly', true);
            $('#qeKeepExistingMobile').val('1');
        }
        $('#qeCompanyName').val(row.company_name || '');
        $('#qeNetSalary').val(row.net_salary || '');
        $('#qeSalaryAccount').val(row.salary_account || '');
        $('#qeLoanAmount').val(row.loan_amount || '');
        $('#qeLoanTenure').val(row.loan_tenure || '');
        $('#qePromoCode').val(row.promo_code || '');
        $('#qeTargetBank').val(row.bank_name || row.target_bank_name || '');
        $('#qeLoginBank').val(row.login_bank_name || '');
        $('#qeSalesStage').val(row.lead_stage_new || 'NEW');
        $('#qeSalesStageHidden').val(row.lead_stage_new || 'DOC_PICKUP');
        $('#qeCaseStatus').val(row.login_case_status || '');
        $('#qeCaseStatusHidden').val(row.login_case_status || '');
        $('#qeLoginMode').val(row.login_mode || '');
        $('#qeLoanType').val(row.loan_type || '');
        $('#qeLoanAppNo').val(row.loan_app_no || '');
        $('#qeLocation').val(row.login_location || '');
        $('#qeRmName').val(row.bank_rm_name || '');
        $('#qeDsaName').val(row.dsa_name || '');
        $('#qeOtherInfo2').val(row.other_info_2 || '');
        $('#qeBtDetails').val(row.bt_details || '');
        $('#qeRemarks').val(row.remarks || '');
        $('#qeOtherInfo').val(row.other_info || '');

        var lockedForUser = Boolean(row.is_locked_final) && !CAN_OVERRIDE_FINAL;
        var bankLocked = lockedForUser || !CAN_EDIT_BANK_FIELDS;
        $('.qe-bank-gated').prop('disabled', bankLocked);
        if (!CAN_EDIT_BANK_FIELDS) {
            $('.qe-bank-gated-wrap').attr('title', 'Back Office / TL+ only');
        }

        if (row.rework_flag && row.rework_reason) {
            $('#qeReworkReasonText').text(row.rework_reason);
            $('#qeReworkAlert').removeClass('d-none');
        } else {
            $('#qeReworkAlert').addClass('d-none');
        }

        $('#qeSalesStage, #qeCaseStatus').prop('disabled', lockedForUser);
        if (lockedForUser) {
            $('#qeLockedStatusText').text(row.status_label || row.login_case_status || 'FINAL');
            $('#qeLockedAlert').removeClass('d-none');
        } else {
            $('#qeLockedAlert').addClass('d-none');
        }
        var customVals = (row.custom_fields && typeof row.custom_fields === 'object') ? row.custom_fields : {};
        $('.qe-custom-field').each(function () {
            var $el = $(this);
            var cKey = String($el.data('custom-key') || '');
            var grp = String($el.data('editable-group') || 'all');
            $el.val(customVals[cKey] !== undefined ? customVals[cKey] : '');
            var groupBlocked = (grp === 'bank_login' && !CAN_EDIT_BANK_FIELDS) || (grp === 'admin_only' && !CAN_OVERRIDE_FINAL);
            $el.prop('disabled', lockedForUser || groupBlocked || !row.can_edit);
        });
        $('#qeSaveBtn').prop('disabled', !row.can_edit);
        if (!row.can_edit) {
            $('#sheetQuickEditForm input, #sheetQuickEditForm select, #sheetQuickEditForm textarea').not('[name="csrf_token"],[name="lead_id"],[name="action"],[name="ajax"]').prop('disabled', true);
        } else {
            $('#sheetQuickEditForm input, #sheetQuickEditForm select, #sheetQuickEditForm textarea').prop('disabled', false);
            $('#qeSalesStage, #qeCaseStatus').prop('disabled', lockedForUser);
            $('.qe-bank-gated').prop('disabled', bankLocked);
            if (!CAN_VIEW_FULL_PHONE) $('#qeMobile').prop('readonly', true);
        }

        var firstTab = document.querySelector('#qeTabNav .nav-link');
        if (firstTab && window.bootstrap && bootstrap.Tab) {
            bootstrap.Tab.getOrCreateInstance(firstTab).show();
        }

        var wfHtml = '';
        var cs = (row.login_case_status || '').toUpperCase();
        var ss = (row.lead_stage_new || 'NEW').toUpperCase();
        if (row.can_edit && (!row.is_locked_final || CAN_OVERRIDE_FINAL)) {
            if (IS_SALES_MODE) {
                if ((cs === '' || cs === 'REWORK') && (ss === 'DOC_PICKUP' || ss === 'REWORK')) {
                    wfHtml += '<button type="button" class="btn btn-outline-success btn-sm ls-btn-push-queue" data-id="' + id + '"><i class="bi bi-send-check me-1"></i>Send to Login</button>';
                }
            } else {
                if (cs === '' || cs === 'REWORK') {
                    wfHtml += '<button type="button" class="btn btn-outline-info btn-sm ls-btn-push-queue" data-id="' + id + '"><i class="bi bi-send-check me-1"></i>Push to Login Queue</button>';
                }
                if (row.can_back_office_queue && cs === 'LOGIN_QUEUE') {
                    wfHtml += '<button type="button" class="btn btn-outline-success btn-sm ls-btn-push-login" data-id="' + id + '"><i class="bi bi-box-arrow-in-right me-1"></i>Push for Login</button>';
                }
                if (row.can_back_office_queue && ['LOGIN_QUEUE', 'LOGIN', 'HOLD', 'PENDING', 'BANK_UNDERWRITING', 'SANCTIONED'].indexOf(cs) !== -1) {
                    wfHtml += '<button type="button" class="btn btn-outline-warning btn-sm ls-btn-rework" data-id="' + id + '"><i class="bi bi-arrow-counterclockwise me-1"></i>Send to Rework</button>';
                }
            }
        }
        if (row.can_edit) {
            wfHtml += '<button type="button" class="btn btn-outline-secondary btn-sm ls-btn-clone" data-id="' + id + '"><i class="bi bi-bank2 me-1"></i>Copy to Other Bank</button>';
        }
        if (CAN_DELETE_LEADS) {
            wfHtml += '<button type="button" class="btn btn-outline-danger btn-sm ls-btn-delete" data-id="' + id + '" data-name="' + esc(row.customer_name || '') + '"><i class="bi bi-trash me-1"></i>Delete</button>';
        }
        $('#qeWorkflowButtons').html(wfHtml);

        bootstrap.Modal.getOrCreateInstance(document.getElementById('sheetQuickEditModal')).show();
    }

    function submitQuickEditForm() {
        var wasStageDisabled = $('#qeSalesStage').prop('disabled');
        var wasCaseDisabled = $('#qeCaseStatus').prop('disabled');
        $('#qeSalesStage, #qeCaseStatus').prop('disabled', false);
        var bodyStr = $('#sheetQuickEditForm').serialize();
        $('#qeSalesStage').prop('disabled', wasStageDisabled);
        $('#qeCaseStatus').prop('disabled', wasCaseDisabled);

        fetch(UPDATE_URL, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/x-www-form-urlencoded',
                'X-Requested-With': 'XMLHttpRequest'
            },
            body: bodyStr
        })
        .then(function (r) { return r.json(); })
        .then(function (j) {
            if (!j.success) {
                showToast(extractApiError(j, 'Update failed'), false);
                return;
            }
            var m = bootstrap.Modal.getInstance(document.getElementById('sheetQuickEditModal'));
            if (m) m.hide();
            showToast(j.message || 'Lead updated successfully.', true);
            table.ajax.reload(null, false);
        })
        .catch(function () { showToast('Network error saving lead', false); });
    }

    $('#sheetQuickEditForm').on('submit', function (e) {
        e.preventDefault();
        var nextCase = ((IS_SALES_MODE ? $('#qeCaseStatusHidden').val() : $('#qeCaseStatus').val()) || '').toUpperCase();
        var nextStage = ((IS_SALES_MODE ? $('#qeSalesStage').val() : $('#qeSalesStageHidden').val()) || '').toUpperCase();
        if (!CAN_OVERRIDE_FINAL && (nextCase === 'DISBURSED' || nextCase === 'REJECT' || nextStage === 'REJECT')) {
            var lbl = (nextCase === 'DISBURSED' || nextCase === 'REJECT') ? nextCase : nextStage;
            openFinalityWarning(lbl, submitQuickEditForm);
            return;
        }
        submitQuickEditForm();
    });

    // Row & Modal Action Delegations
    $(document).on('click', '#leadCardsList .ls-btn-view-details', function (e) {
        e.preventDefault();
        e.stopPropagation();
        toggleLeadExpand(Number($(this).data('id')));
    });

    $(document).on('click', '#leadCardsList .ls-btn-expand-edit', function (e) {
        e.preventDefault();
        e.stopPropagation();
        openQuickEdit(Number($(this).data('id')));
    });

    $(document).on('input', '#qeAssignedSearch', filterQeAssignedOptions);

    $(document).on('click', '.ls-btn-edit', function () {
        openQuickEdit(Number($(this).data('id')));
    });

    $(document).on('click', '.ls-btn-push-queue', function () {
        var id = Number($(this).data('id'));
        postQueueAction({ action: 'push_to_login_queue', lead_id: id }, function () {
            var m = bootstrap.Modal.getInstance(document.getElementById('sheetQuickEditModal'));
            if (m) m.hide();
        });
    });

    $(document).on('click', '.ls-btn-push-login', function () {
        var id = Number($(this).data('id'));
        postQueueAction({ action: 'back_office_push_login', lead_id: id }, function () {
            var m = bootstrap.Modal.getInstance(document.getElementById('sheetQuickEditModal'));
            if (m) m.hide();
        });
    });

    $(document).on('click', '.ls-btn-rework', function () {
        var id = Number($(this).data('id'));
        var qeModal = bootstrap.Modal.getInstance(document.getElementById('sheetQuickEditModal'));
        if (qeModal) qeModal.hide();
        pendingReworkCallback = null;
        $('#rwLeadId').val(id);
        $('#rwReasonInput').val('');
        bootstrap.Modal.getOrCreateInstance(document.getElementById('sheetReworkModal')).show();
    });

    $('#sheetReworkForm').on('submit', function (e) {
        e.preventDefault();
        var id = Number($('#rwLeadId').val());
        var reason = $('#rwReasonInput').val().trim();
        if (!reason) {
            showToast('Rework reason is required.', false);
            return;
        }
        if (typeof pendingReworkCallback === 'function') {
            var fn = pendingReworkCallback;
            pendingReworkCallback = null;
            var m = bootstrap.Modal.getInstance(document.getElementById('sheetReworkModal'));
            if (m) m.hide();
            fn(reason);
            return;
        }
        postQueueAction({ action: 'back_office_rework', lead_id: id, rework_reason: reason }, function () {
            var m = bootstrap.Modal.getInstance(document.getElementById('sheetReworkModal'));
            if (m) m.hide();
        });
    });

    var pendingDeleteLeadId = 0;
    function openDeleteLeadModal(id, name) {
        pendingDeleteLeadId = Number(id) || 0;
        var label = (name || 'this lead') + (pendingDeleteLeadId ? ' (#' + pendingDeleteLeadId + ')' : '');
        $('#dlLeadLabel').text(label);
        var qeModal = bootstrap.Modal.getInstance(document.getElementById('sheetQuickEditModal'));
        if (qeModal) qeModal.hide();
        bootstrap.Modal.getOrCreateInstance(document.getElementById('sheetDeleteLeadModal')).show();
    }

    $(document).on('click', '.ls-btn-delete', function (e) {
        e.preventDefault();
        e.stopPropagation();
        if (!CAN_DELETE_LEADS) return;
        var id = Number($(this).data('id'));
        var row = rowCache[id] || {};
        openDeleteLeadModal(id, $(this).data('name') || row.customer_name || '');
    });

    $('#dlConfirmDeleteBtn').on('click', function () {
        var id = pendingDeleteLeadId;
        if (!id) return;
        var $btn = $(this).prop('disabled', true);
        var body = new URLSearchParams();
        body.set('csrf_token', CSRF_TOKEN);
        body.set('lead_id', String(id));
        fetch(DELETE_LEAD_URL, {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body: body.toString()
        })
        .then(function (r) { return r.json(); })
        .then(function (j) {
            $btn.prop('disabled', false);
            if (!j || j.ok === false) {
                showToast((j && j.message) ? j.message : 'Delete failed', false);
                return;
            }
            var m = bootstrap.Modal.getInstance(document.getElementById('sheetDeleteLeadModal'));
            if (m) m.hide();
            showToast(j.message || 'Lead deleted.', true);
            if (expandedLeadId === id) {
                setLeadExpandOpen(null, false);
            }
            delete rowCache[id];
            if (typeof table !== 'undefined' && table && table.ajax) {
                table.ajax.reload(null, false);
            } else {
                window.location.reload();
            }
        })
        .catch(function () {
            $btn.prop('disabled', false);
            showToast('Network error deleting lead', false);
        });
    });

    $(document).on('click', '.ls-btn-clone', function () {
        var id = Number($(this).data('id'));
        var row = rowCache[id] || {};
        var qeModal = bootstrap.Modal.getInstance(document.getElementById('sheetQuickEditModal'));
        if (qeModal) qeModal.hide();
        $('#cbLeadId').val(id);
        $('#cbBankName').val('');
        $('#cbAppNo').val('');
        $('#cbRmName').val('');
        $('#cbDsaName').val(row.dsa_name || '');
        $('#cbLoginMode').val('');
        $('#cbRemarks').val('');
        bootstrap.Modal.getOrCreateInstance(document.getElementById('sheetCloneBankModal')).show();
    });

    $('#sheetCloneBankForm').on('submit', function (e) {
        e.preventDefault();
        var payload = {
            csrf_token: CSRF_TOKEN,
            lead_id: Number($('#cbLeadId').val()),
            login_bank_name: $('#cbBankName').val().trim(),
            loan_app_no: $('#cbAppNo').val().trim(),
            bank_rm_name: $('#cbRmName').val().trim(),
            dsa_name: $('#cbDsaName').val().trim(),
            login_mode: $('#cbLoginMode').val(),
            remarks: $('#cbRemarks').val().trim()
        };
        fetch(CLONE_BANK_URL, {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body: new URLSearchParams(payload).toString()
        })
        .then(function (r) { return r.json(); })
        .then(function (j) {
            if (!j.success) {
                showToast(extractApiError(j, 'Failed to copy case'), false);
                return;
            }
            var m = bootstrap.Modal.getInstance(document.getElementById('sheetCloneBankModal'));
            if (m) m.hide();
            showToast(j.message || 'Copied case to new bank row', true);
            table.ajax.reload(null, false);
        })
        .catch(function () { showToast('Network error copying case', false); });
    });

    // Phone Reveal
    $(document).on('click', '#leadCardsList .phone-reveal-btn', function () {
        var btn = $(this);
        var recordId = btn.data('record-id');
        var source = btn.data('source');
        var tbl = btn.data('table');
        btn.prop('disabled', true);
        $.post(REVEAL_URL, { record_id: recordId, source: source, table: tbl, csrf_token: CSRF_TOKEN }, function (resp) {
            if (resp.success && resp.mobile) {
                btn.closest('.ls-card-phone-wrap').html('<a href="tel:' + esc(resp.mobile) + '" class="text-decoration-none font-monospace"><i class="bi bi-telephone me-1"></i>' + esc(resp.mobile) + '</a>');
            } else {
                btn.prop('disabled', false);
                showToast(extractApiError(resp, 'Access denied'), false);
            }
        }, 'json').fail(function () {
            btn.prop('disabled', false);
            showToast('Failed to reveal phone number', false);
        });
    });

    $(document).on('click', '#lsKanbanContainer .phone-reveal-btn', function () {
        var btn = $(this);
        var recordId = btn.data('record-id');
        var source = btn.data('source');
        var tbl = btn.data('table');
        if (!recordId) return;
        btn.prop('disabled', true);
        $.post(REVEAL_URL, { record_id: recordId, source: source, table: tbl, csrf_token: CSRF_TOKEN }, function (resp) {
            if (resp.success && resp.mobile) {
                btn.closest('.pl-card').find('.phone-masked').replaceWith('<a href="tel:' + esc(resp.mobile) + '" class="pl-badge-pill pl-badge-phone"><i class="bi bi-telephone me-1"></i>' + esc(resp.mobile) + '</a>');
                btn.remove();
            } else {
                btn.prop('disabled', false);
                showToast(extractApiError(resp, 'Access denied'), false);
            }
        }, 'json').fail(function () {
            btn.prop('disabled', false);
            showToast('Failed to reveal phone number', false);
        });
    });
})();
</script>

<?php include __DIR__ . '/../../php_scripts/footer.php'; ?>
