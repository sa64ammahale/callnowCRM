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

$isSalesMode = ($sheetMode === 'sales');
$validTabs = $isSalesMode
    ? ['sales_all', 'sales_new', 'sales_followup', 'sales_doc_pickup', 'rework', 'sales_rejected']
    : ['login_all', 'login_queue', 'rework', 'login_cases', 'disbursed', 'rejected'];
$defaultTab = $isSalesMode ? 'sales_all' : 'login_all';
$activeTab = strtolower(trim((string)($_GET['tab'] ?? $defaultTab)));
if (!in_array($activeTab, $validTabs, true)) {
    $activeTab = $defaultTab;
}

$prefillSearch = trim((string)($_GET['q'] ?? ''));
$prefillBank = trim((string)($_GET['bank'] ?? ''));
$prefillStatus = trim((string)($_GET['status'] ?? ''));
$prefillOfficerId = (int)($_GET['officer_id'] ?? ($_GET['assigned_to'] ?? 0));
$prefillTeamId = (int)($_GET['team_id'] ?? 0);
$prefillLoanType = trim((string)($_GET['loan_type'] ?? ''));

$leadDateFilter = getLeadDateFilterConfig($_GET['range'] ?? 'all', $_GET['from'] ?? '', $_GET['to'] ?? '');
$viewParams = array_filter([
    'range' => $leadDateFilter['range'] !== 'this_month' && $leadDateFilter['range'] !== 'all' ? $leadDateFilter['range'] : null,
    'from' => $leadDateFilter['from'] ?: null,
    'to' => $leadDateFilter['to'] ?: null,
    'bank' => $prefillBank !== '' ? $prefillBank : null,
    'status' => $prefillStatus !== '' ? $prefillStatus : null,
    'officer_id' => $prefillOfficerId > 0 ? $prefillOfficerId : null,
    'team_id' => $prefillTeamId > 0 ? $prefillTeamId : null,
    'loan_type' => $prefillLoanType !== '' ? $prefillLoanType : null,
    'q' => $prefillSearch !== '' ? $prefillSearch : null,
]);
$viewQs = !empty($viewParams) ? ('?' . http_build_query($viewParams)) : '';
$pipelineParams = array_merge(['board' => $sheetMode], $viewParams);
$pipelineQs = '?' . http_build_query($pipelineParams);

$pipelineBaseUrl = url('modules/leads/lead_pipeline.php');
$pipelineUrl = $pipelineBaseUrl . $pipelineQs;
$sheetUrl = url($isSalesMode ? 'modules/leads/sales_leads.php' : 'modules/leads/lead_sheet.php') . $viewQs;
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
$bankRes = mysqli_query(
    $link,
    "SELECT DISTINCT COALESCE(NULLIF(l.login_bank_name, ''), NULLIF(l.bank_name, '')) AS bname
     FROM " . tn('TBL_LEADS') . " l
     {$accessWhere}" . ($accessWhere ? ' AND ' : ' WHERE ') . "COALESCE(NULLIF(l.login_bank_name, ''), NULLIF(l.bank_name, '')) IS NOT NULL
     ORDER BY bname"
);
while ($bankRes && ($r = mysqli_fetch_assoc($bankRes))) {
    $bn = trim((string)$r['bname']);
    if ($bn !== '' && !in_array($bn, $bankFilterOptions, true)) {
        $bankFilterOptions[] = $bn;
    }
}
sort($bankFilterOptions, SORT_NATURAL | SORT_FLAG_CASE);

$officerOptions = getLeadAssignableUsers($link);

$teamOptions = [];
$teamRes = mysqli_query($link, "SELECT ID, TEAM_NAME FROM " . tn('TBL_TEAMS') . " ORDER BY TEAM_NAME");
while ($teamRes && ($r = mysqli_fetch_assoc($teamRes))) {
    $teamOptions[] = $r;
}

$loanTypeFilterOptions = loanTypeOptions();
$ltRes = mysqli_query(
    $link,
    "SELECT DISTINCT l.loan_type FROM " . tn('TBL_LEADS') . " l {$accessWhere}" . ($accessWhere ? ' AND ' : ' WHERE ') . "l.loan_type IS NOT NULL AND l.loan_type <> '' ORDER BY l.loan_type"
);
while ($ltRes && ($r = mysqli_fetch_assoc($ltRes))) {
    $lt = trim((string)$r['loan_type']);
    if ($lt !== '' && !in_array($lt, $loanTypeFilterOptions, true)) {
        $loanTypeFilterOptions[] = $lt;
    }
}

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

$canExport = can('export_data');
$canViewFullPhone = canViewFullPhone();
$canOverrideFinal = canChangeFinalLeadStatus();
$canBackOfficeQueue = isSuperAdmin() || isAdmin() || isManager() || can('back_office_queue');
$csrfToken = (string)($_SESSION['csrf_token'] ?? '');

$pageTitle = $isSalesMode ? 'Sales Leads' : 'Login Sheet';
include __DIR__ . '/../../php_scripts/header.php';
?>

<style>
.ls-kpi-bar {
    display: grid;
    grid-template-columns: repeat(7, minmax(0, 1fr));
    gap: 0.45rem;
    margin-bottom: 0.55rem;
}
.ls-kpi-bar.ls-kpi-bar-6 {
    grid-template-columns: repeat(6, minmax(0, 1fr));
}
@media (max-width: 1199.98px) {
    .ls-kpi-bar {
        grid-template-columns: repeat(4, minmax(0, 1fr));
    }
}
@media (max-width: 575.98px) {
    .ls-kpi-bar {
        grid-template-columns: repeat(2, minmax(0, 1fr));
    }
}
.ls-kpi-card {
    background: var(--surface, #fff);
    border: 1px solid var(--border-color, #e2e8f0);
    border-radius: 0.5rem;
    padding: 0.45rem 0.65rem;
    display: flex;
    flex-direction: column;
    gap: 0.1rem;
    box-shadow: 0 1px 2px rgba(15, 23, 42, 0.04);
}
.ls-kpi-label {
    font-size: 0.66rem;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.03em;
    color: var(--text-secondary, #64748b);
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}
.ls-kpi-val {
    font-size: 1.05rem;
    font-weight: 700;
    line-height: 1.15;
    color: var(--text-primary, #0f172a);
}
.ls-kpi-sub {
    font-size: 0.68rem;
    font-weight: 600;
    color: #059669;
}
.ls-tabs-wrap {
    display: flex;
    flex-wrap: wrap;
    gap: 0.35rem;
    margin-bottom: 0.45rem;
}
.ls-tab-btn {
    display: inline-flex;
    align-items: center;
    gap: 0.35rem;
    padding: 0.28rem 0.65rem;
    border-radius: 999px;
    border: 1px solid var(--border-color, #e2e8f0);
    background: var(--surface, #fff);
    color: var(--text-secondary, #475569);
    font-size: 0.74rem;
    font-weight: 600;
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
    box-shadow: 0 2px 6px rgba(109, 69, 249, 0.25);
}
.ls-tab-badge {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    min-width: 18px;
    padding: 0.05rem 0.38rem;
    border-radius: 999px;
    font-size: 0.66rem;
    font-weight: 700;
    background: rgba(15, 23, 42, 0.08);
    color: inherit;
}
.ls-tab-btn.active .ls-tab-badge {
    background: rgba(255, 255, 255, 0.22);
    color: #fff;
}
.ls-filter-bar {
    padding: 0.4rem 0.6rem;
}
.ls-filter-bar .form-select-sm,
.ls-filter-bar .form-control-sm,
.ls-filter-bar .btn-sm,
.ls-filter-bar .input-group-text {
    height: 28px;
    font-size: 0.75rem;
    padding-top: 0.15rem;
    padding-bottom: 0.15rem;
}
.ls-filter-bar .form-select-sm {
    width: auto;
    max-width: 150px;
}
.ls-filter-bar .ls-filter-search-wrap {
    flex: 1 1 180px;
    min-width: 160px;
    max-width: 260px;
}
.ls-table-scroll {
    width: 100%;
    overflow-x: auto;
    position: relative;
}
#leadSheetTableCard {
    background-color: #11131c !important;
    border-color: #262b3d !important;
    color: #cbd5e1;
}
#leadSheetTableCard .dt-length,
#leadSheetTableCard .dt-length label,
#leadSheetTableCard .dt-info {
    color: #cbd5e1 !important;
    font-size: 0.76rem;
}
#leadSheetTableCard .dt-length select {
    background-color: #171923 !important;
    color: #f8fafc !important;
    border-color: #2d3348 !important;
}
#leadSheetTableCard .dt-paging .page-link {
    background-color: #171923;
    border-color: #2d3348;
    color: #cbd5e1;
    font-size: 0.75rem;
}
#leadSheetTableCard .dt-paging .page-item.active .page-link {
    background-color: var(--primary, #6d45f9);
    border-color: var(--primary, #6d45f9);
    color: #fff;
}
#leadSheetTableCard .dt-paging .page-item.disabled .page-link {
    background-color: #11131c;
    color: #475569;
}
#leadSheetTableCard .dt-buttons .btn {
    background-color: #171923;
    border-color: #2d3348;
    color: #e2e8f0;
}
#leadSheetTableCard .dt-buttons .btn:hover {
    background-color: #212534;
    border-color: #475569;
}
#leadSheetTable {
    font-size: 0.76rem;
    border-collapse: separate;
    border-spacing: 0;
    width: 100% !important;
    background-color: #171923;
    color: #e2e8f0;
    --bs-table-bg: transparent;
    --bs-table-accent-bg: transparent;
    --bs-table-striped-bg: transparent;
    --bs-table-hover-bg: transparent;
}
#leadSheetTable thead th {
    white-space: nowrap;
    font-size: 0.68rem;
    font-weight: 700;
    letter-spacing: 0.03em;
    text-transform: uppercase;
    background-color: #0f111a !important;
    color: #f8fafc !important;
    border-top: none;
    border-left: none;
    border-right: 1px solid #2a3045 !important;
    border-bottom: 2px solid #2d3348 !important;
    padding: 0.45rem 0.45rem;
    vertical-align: middle;
}
#leadSheetTable thead th .dt-column-order {
    opacity: 1 !important;
}
#leadSheetTable thead th .dt-column-order::before,
#leadSheetTable thead th .dt-column-order::after,
#leadSheetTable thead th.sorting::before,
#leadSheetTable thead th.sorting::after {
    color: #94a3b8 !important;
    opacity: 0.55 !important;
}
#leadSheetTable thead th.dt-ordering-asc .dt-column-order::before,
#leadSheetTable thead th.dt-ordering-desc .dt-column-order::after,
#leadSheetTable thead th.sorting_asc::before,
#leadSheetTable thead th.sorting_desc::after {
    color: #a78bfa !important;
    opacity: 1 !important;
}
#leadSheetTable tbody td {
    white-space: nowrap;
    padding: 0.34rem 0.45rem;
    vertical-align: middle;
    max-width: 220px;
    overflow: hidden;
    text-overflow: ellipsis;
    color: #e2e8f0;
    border-top: none;
    border-left: none;
    border-right: 1px solid #282e42 !important;
    border-bottom: 1px solid #262b3d;
    box-shadow: none !important;
}
#leadSheetTable th.ls-col-date,
#leadSheetTable td.ls-col-date {
    width: 80px;
    min-width: 80px;
    max-width: 86px;
    font-size: 0.71rem;
    padding-left: 0.35rem;
    padding-right: 0.35rem;
}
#leadSheetTable tbody td a {
    color: #a5b4fc;
}
#leadSheetTable tbody td a:hover {
    color: #c4b5fd;
}
#leadSheetTable tbody tr:nth-of-type(odd) > td {
    background-color: #171923 !important;
}
#leadSheetTable tbody tr:nth-of-type(even) > td {
    background-color: #212534 !important;
}
#leadSheetTable tbody tr:hover > td {
    background-color: #2b3148 !important;
}
#leadSheetTable th.ls-sticky-col-1,
#leadSheetTable td.ls-sticky-col-1 {
    position: sticky;
    left: 0;
    z-index: 3;
    min-width: 148px;
    max-width: 185px;
    box-shadow: 1px 0 0 #2d3348 !important;
}
#leadSheetTable thead th.ls-sticky-col-1 {
    z-index: 5;
    background-color: #0f111a !important;
}
#leadSheetTable th.ls-sticky-col-2,
#leadSheetTable td.ls-sticky-col-2 {
    position: sticky;
    left: 148px;
    z-index: 3;
    min-width: 112px;
    box-shadow: 2px 0 8px -2px rgba(0, 0, 0, 0.45) !important;
}
#leadSheetTable thead th.ls-sticky-col-2 {
    z-index: 5;
    background-color: #0f111a !important;
}
#leadSheetTable th.ls-sticky-col-right,
#leadSheetTable td.ls-sticky-col-right {
    position: sticky;
    right: 0;
    z-index: 3;
    min-width: 155px;
    box-shadow: -2px 0 8px -2px rgba(0, 0, 0, 0.45) !important;
}
#leadSheetTable thead th.ls-sticky-col-right {
    z-index: 5;
    background-color: #0f111a !important;
}
#leadSheetTable tbody tr:nth-of-type(odd) > td.ls-sticky-col-1,
#leadSheetTable tbody tr:nth-of-type(odd) > td.ls-sticky-col-2,
#leadSheetTable tbody tr:nth-of-type(odd) > td.ls-sticky-col-right {
    background-color: #171923 !important;
}
#leadSheetTable tbody tr:nth-of-type(even) > td.ls-sticky-col-1,
#leadSheetTable tbody tr:nth-of-type(even) > td.ls-sticky-col-2,
#leadSheetTable tbody tr:nth-of-type(even) > td.ls-sticky-col-right {
    background-color: #212534 !important;
}
#leadSheetTable tbody tr:hover > td.ls-sticky-col-1,
#leadSheetTable tbody tr:hover > td.ls-sticky-col-2,
#leadSheetTable tbody tr:hover > td.ls-sticky-col-right {
    background-color: #2b3148 !important;
}
#leadSheetTable tbody tr.ls-row-editing > td,
#leadSheetTable tbody tr.ls-row-editing > td.ls-sticky-col-1,
#leadSheetTable tbody tr.ls-row-editing > td.ls-sticky-col-2,
#leadSheetTable tbody tr.ls-row-editing > td.ls-sticky-col-right {
    background-color: #2e3452 !important;
}
#leadSheetTable .ls-inline-input {
    background-color: #0f111a !important;
    color: #f8fafc !important;
    border: 1px solid #4c5678 !important;
    border-radius: 6px !important;
    font-size: 0.75rem !important;
    padding: 0.22rem 0.45rem !important;
    min-width: 90px;
    color-scheme: dark;
}
#leadSheetTable .ls-inline-input:focus {
    background-color: #161927 !important;
    color: #ffffff !important;
    border-color: #8b5cf6 !important;
    box-shadow: 0 0 0 2px rgba(139, 92, 246, 0.28) !important;
    outline: none !important;
}
#leadSheetTable .ls-inline-input::selection {
    background-color: #6d45f9 !important;
    color: #ffffff !important;
}
#leadSheetTable select.ls-inline-input option {
    background-color: #171923;
    color: #f8fafc;
}
.dt-container .dt-length,
.dataTables_wrapper .dataTables_length label {
    display: inline-flex !important;
    align-items: center;
    gap: 0.45rem;
    white-space: nowrap;
    margin-bottom: 0;
    font-size: 0.78rem;
}
.dt-container .dt-length select {
    width: auto !important;
    min-width: 64px;
}
.ls-action-btns {
    display: inline-flex;
    align-items: center;
    gap: 0.35rem;
}
.ls-action-btns .btn {
    width: 28px;
    height: 28px;
    padding: 0 !important;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    border-radius: 6px !important;
    font-size: 0.84rem;
    border-width: 1px;
}
#leadSheetTable .ls-action-btns .btn-outline-primary {
    color: #93c5fd;
    border-color: rgba(147, 197, 253, 0.45);
    background: rgba(59, 130, 246, 0.16);
}
#leadSheetTable .ls-action-btns .btn-outline-primary:hover {
    color: #fff;
    background: #3b82f6;
}
#leadSheetTable .ls-action-btns .btn-outline-secondary {
    color: #e2e8f0;
    border-color: rgba(226, 232, 240, 0.4);
    background: rgba(148, 163, 184, 0.18);
}
#leadSheetTable .ls-action-btns .btn-outline-secondary:hover {
    color: #0f111a;
    background: #e2e8f0;
}
#leadSheetTable .ls-action-btns .btn-outline-info {
    color: #67e8f9;
    border-color: rgba(103, 232, 249, 0.45);
    background: rgba(6, 182, 212, 0.16);
}
#leadSheetTable .ls-action-btns .btn-outline-info:hover {
    color: #0f111a;
    background: #22d3ee;
}
#leadSheetTable .ls-action-btns .btn-outline-success {
    color: #86efac;
    border-color: rgba(134, 239, 172, 0.45);
    background: rgba(34, 197, 94, 0.16);
}
#leadSheetTable .ls-action-btns .btn-outline-success:hover {
    color: #0f111a;
    background: #4ade80;
}
#leadSheetTable .ls-action-btns .btn-outline-warning {
    color: #fcd34d;
    border-color: rgba(252, 211, 77, 0.45);
    background: rgba(245, 158, 11, 0.18);
}
#leadSheetTable .ls-action-btns .btn-outline-warning:hover {
    color: #0f111a;
    background: #fbbf24;
}
#leadSheetTable .ls-action-btns .btn-outline-dark {
    color: #d8b4fe;
    border-color: rgba(216, 180, 254, 0.45);
    background: rgba(168, 85, 247, 0.18);
}
#leadSheetTable .ls-action-btns .btn-outline-dark:hover {
    color: #fff;
    background: #9333ea;
}
#leadSheetTable tbody tr.ls-row-editing > td {
    overflow: visible;
    max-width: none;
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
</style>

<nav aria-label="breadcrumb">
    <ol class="breadcrumb mb-2">
        <li class="breadcrumb-item"><a href="<?= url('dashboard.php') ?>">Home</a></li>
        <li class="breadcrumb-item"><a href="<?= htmlspecialchars($sheetUrl, ENT_QUOTES, 'UTF-8') ?>">Leads</a></li>
        <li class="breadcrumb-item active" aria-current="page"><?= $isSalesMode ? 'Sales Leads' : 'Login Sheet' ?></li>
    </ol>
</nav>

<div class="crm-module-header">
    <div>
        <div class="crm-module-header-title">
            <i class="bi <?= $isSalesMode ? 'bi-person-lines-fill' : 'bi-file-earmark-spreadsheet' ?> text-primary"></i>
            <h1><?= $isSalesMode ? 'Sales Leads Sheet' : 'Login &amp; Case Tracking Sheet' ?></h1>
        </div>
        <p class="crm-module-header-desc"><?= $isSalesMode
            ? 'Active sales pipeline, follow-ups, doc pickup, rework loop, and login queue handoff'
            : '21-column operational sheet with live queue tabs, rework loop, multi-bank cloning, and finality lock' ?></p>
    </div>
    <div class="crm-module-header-actions">
        <div class="btn-group btn-group-sm" role="group" aria-label="Leads View Toggle">
            <a href="<?= htmlspecialchars($sheetUrl, ENT_QUOTES, 'UTF-8') ?>" class="btn btn-primary active">
                <i class="bi bi-file-earmark-spreadsheet"></i> <?= $isSalesMode ? 'Sales Sheet' : 'Login Sheet' ?>
            </a>
            <a href="<?= htmlspecialchars($pipelineUrl, ENT_QUOTES, 'UTF-8') ?>" id="lsKanbanBoardBtn" class="btn btn-secondary">
                <i class="bi bi-kanban"></i> Kanban Board
            </a>
        </div>
        <?php if (can('manage_leads')): ?>
        <a href="<?= url('modules/leads/lead_view.php') ?>" class="btn btn-success btn-sm">
            <i class="bi bi-plus-lg"></i> + Add New Lead
        </a>
        <?php endif; ?>
    </div>
</div>

<!-- Compact KPI Summary Bar -->
<?php if ($isSalesMode): ?>
<div class="ls-kpi-bar ls-kpi-bar-6" id="lsKpiBar">
    <div class="ls-kpi-card">
        <span class="ls-kpi-label">Total Sales</span>
        <span class="ls-kpi-val" id="kpiTotalLeads"><?= number_format((int)($kpiSummary['total'] ?? 0)) ?></span>
    </div>
    <div class="ls-kpi-card">
        <span class="ls-kpi-label text-primary"><?= htmlspecialchars($salesStageMeta['NEW']['label'] ?? 'New', ENT_QUOTES, 'UTF-8') ?></span>
        <span class="ls-kpi-val text-primary" id="kpiSalesNew"><?= number_format((int)($kpiSummary['sales_new'] ?? 0)) ?></span>
    </div>
    <div class="ls-kpi-card">
        <span class="ls-kpi-label text-info"><?= htmlspecialchars($salesStageMeta['FOLLOWUP']['label'] ?? 'Follow-up', ENT_QUOTES, 'UTF-8') ?></span>
        <span class="ls-kpi-val text-info" id="kpiSalesFollowup"><?= number_format((int)($kpiSummary['sales_followup'] ?? 0)) ?></span>
    </div>
    <div class="ls-kpi-card">
        <span class="ls-kpi-label text-warning"><?= htmlspecialchars($salesStageMeta['DOC_PICKUP']['label'] ?? 'Doc Pickup', ENT_QUOTES, 'UTF-8') ?></span>
        <span class="ls-kpi-val text-warning" id="kpiSalesDocPickup"><?= number_format((int)($kpiSummary['sales_doc_pickup'] ?? 0)) ?></span>
    </div>
    <div class="ls-kpi-card">
        <span class="ls-kpi-label text-warning"><?= htmlspecialchars($caseStatusMeta['REWORK']['label'] ?? 'Rework', ENT_QUOTES, 'UTF-8') ?></span>
        <span class="ls-kpi-val text-warning" id="kpiRework"><?= number_format((int)($kpiSummary['rework'] ?? 0)) ?></span>
    </div>
    <div class="ls-kpi-card">
        <span class="ls-kpi-label text-danger"><?= htmlspecialchars($salesStageMeta['REJECT']['label'] ?? 'Rejected', ENT_QUOTES, 'UTF-8') ?></span>
        <span class="ls-kpi-val text-danger" id="kpiSalesRejected"><?= number_format((int)($kpiSummary['sales_rejected'] ?? 0)) ?></span>
    </div>
</div>
<?php else: ?>
<div class="ls-kpi-bar" id="lsKpiBar">
    <div class="ls-kpi-card">
        <span class="ls-kpi-label">Total Leads</span>
        <span class="ls-kpi-val" id="kpiTotalLeads"><?= number_format((int)($kpiSummary['total'] ?? 0)) ?></span>
    </div>
    <div class="ls-kpi-card">
        <span class="ls-kpi-label text-primary">Login Queue</span>
        <span class="ls-kpi-val text-primary" id="kpiLoginQueue"><?= number_format((int)($kpiSummary['login_queue'] ?? 0)) ?></span>
    </div>
    <div class="ls-kpi-card">
        <span class="ls-kpi-label text-warning">Rework</span>
        <span class="ls-kpi-val text-warning" id="kpiRework"><?= number_format((int)($kpiSummary['rework'] ?? 0)) ?></span>
    </div>
    <div class="ls-kpi-card">
        <span class="ls-kpi-label text-info">In Login / Bank UW</span>
        <span class="ls-kpi-val text-info" id="kpiInLoginUw"><?= number_format((int)($kpiSummary['in_login_uw'] ?? 0)) ?></span>
    </div>
    <div class="ls-kpi-card">
        <span class="ls-kpi-label text-success">Sanctioned</span>
        <span class="ls-kpi-val text-success" id="kpiSanctioned"><?= number_format((int)($kpiSummary['sanctioned'] ?? 0)) ?></span>
    </div>
    <div class="ls-kpi-card">
        <span class="ls-kpi-label text-success">Disbursed</span>
        <span class="ls-kpi-val text-success" id="kpiDisbursed"><?= number_format((int)($kpiSummary['disbursed'] ?? 0)) ?></span>
        <span class="ls-kpi-sub" id="kpiDisbursedVol"><?= htmlspecialchars((string)($kpiSummary['disbursed_volume_formatted'] ?? '₹0'), ENT_QUOTES, 'UTF-8') ?></span>
    </div>
    <div class="ls-kpi-card">
        <span class="ls-kpi-label text-danger">Rejected</span>
        <span class="ls-kpi-val text-danger" id="kpiRejected"><?= number_format((int)($kpiSummary['rejected'] ?? 0)) ?></span>
    </div>
</div>
<?php endif; ?>

<!-- Queue Tabs -->
<div class="ls-tabs-wrap" id="lsQueueTabs">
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
        <i class="bi bi-arrow-counterclockwise"></i> <?= htmlspecialchars($caseStatusMeta['REWORK']['label'] ?? 'Rework', ENT_QUOTES, 'UTF-8') ?> <span class="ls-tab-badge" id="tabCount_rework">0</span>
    </button>
    <button type="button" class="ls-tab-btn <?= $activeTab === 'sales_rejected' ? 'active' : '' ?>" data-tab="sales_rejected">
        <i class="bi bi-x-octagon"></i> <?= htmlspecialchars($salesStageMeta['REJECT']['label'] ?? 'Rejected', ENT_QUOTES, 'UTF-8') ?> <span class="ls-tab-badge" id="tabCount_sales_rejected">0</span>
    </button>
<?php else: ?>
    <button type="button" class="ls-tab-btn <?= $activeTab === 'login_all' ? 'active' : '' ?>" data-tab="login_all">
        <i class="bi bi-grid"></i> All Cases <span class="ls-tab-badge" id="tabCount_login_all">0</span>
    </button>
    <button type="button" class="ls-tab-btn <?= $activeTab === 'login_queue' ? 'active' : '' ?>" data-tab="login_queue">
        <i class="bi bi-inbox"></i> Login Queue <span class="ls-tab-badge" id="tabCount_login_queue">0</span>
    </button>
    <button type="button" class="ls-tab-btn <?= $activeTab === 'rework' ? 'active' : '' ?>" data-tab="rework">
        <i class="bi bi-arrow-counterclockwise"></i> Rework <span class="ls-tab-badge" id="tabCount_rework">0</span>
    </button>
    <button type="button" class="ls-tab-btn <?= $activeTab === 'login_cases' ? 'active' : '' ?>" data-tab="login_cases">
        <i class="bi bi-bank"></i> Login &amp; Cases <span class="ls-tab-badge" id="tabCount_login_cases">0</span>
    </button>
    <button type="button" class="ls-tab-btn <?= $activeTab === 'disbursed' ? 'active' : '' ?>" data-tab="disbursed">
        <i class="bi bi-cash-coin"></i> Disbursed <span class="ls-tab-badge" id="tabCount_disbursed">0</span>
    </button>
    <button type="button" class="ls-tab-btn <?= $activeTab === 'rejected' ? 'active' : '' ?>" data-tab="rejected">
        <i class="bi bi-x-octagon"></i> Rejected <span class="ls-tab-badge" id="tabCount_rejected">0</span>
    </button>
<?php endif; ?>
</div>

<!-- Single-Row Compact Filter Bar -->
<div class="card mb-2 shadow-sm">
    <div class="card-body ls-filter-bar">
        <div class="d-flex flex-wrap align-items-center gap-1">
            <select id="lsFilterRange" class="form-select form-select-sm" title="Date Window">
                <option value="all" <?= $leadDateFilter['range'] === 'all' ? 'selected' : '' ?>>Date: All Time</option>
                <option value="this_month" <?= $leadDateFilter['range'] === 'this_month' ? 'selected' : '' ?>>This Month</option>
                <option value="today" <?= $leadDateFilter['range'] === 'today' ? 'selected' : '' ?>>Today</option>
                <option value="yesterday" <?= $leadDateFilter['range'] === 'yesterday' ? 'selected' : '' ?>>Yesterday</option>
                <option value="last7" <?= $leadDateFilter['range'] === 'last7' ? 'selected' : '' ?>>Last 7 Days</option>
                <option value="last30" <?= $leadDateFilter['range'] === 'last30' ? 'selected' : '' ?>>Last 30 Days</option>
                <option value="last_month" <?= $leadDateFilter['range'] === 'last_month' ? 'selected' : '' ?>>Last Month</option>
                <option value="custom" <?= $leadDateFilter['range'] === 'custom' ? 'selected' : '' ?>>Custom Range</option>
            </select>
            <div class="<?= $leadDateFilter['range'] === 'custom' ? '' : 'd-none' ?>" id="lsCustomDateFromWrap">
                <input type="date" id="lsFilterFrom" class="form-control form-control-sm" value="<?= htmlspecialchars($leadDateFilter['from'], ENT_QUOTES, 'UTF-8') ?>" title="From Date">
            </div>
            <div class="<?= $leadDateFilter['range'] === 'custom' ? '' : 'd-none' ?>" id="lsCustomDateToWrap">
                <input type="date" id="lsFilterTo" class="form-control form-control-sm" value="<?= htmlspecialchars($leadDateFilter['to'], ENT_QUOTES, 'UTF-8') ?>" title="To Date">
            </div>
            <select id="lsFilterBank" class="form-select form-select-sm" title="Bank">
                <option value="">All Banks</option>
                <?php foreach ($bankFilterOptions as $bn): ?>
                    <option value="<?= htmlspecialchars($bn, ENT_QUOTES, 'UTF-8') ?>" <?= $prefillBank === $bn ? 'selected' : '' ?>><?= htmlspecialchars($bn, ENT_QUOTES, 'UTF-8') ?></option>
                <?php endforeach; ?>
            </select>
            <select id="lsFilterStatus" class="form-select form-select-sm" title="Status">
                <option value="">All Statuses</option>
                <?php if ($isSalesMode): ?>
                    <optgroup label="Sales Stage">
                        <?php foreach ($salesStageOptions as $sg): ?>
                            <option value="<?= htmlspecialchars($sg, ENT_QUOTES, 'UTF-8') ?>" <?= strtoupper($prefillStatus) === strtoupper($sg) ? 'selected' : '' ?>><?= htmlspecialchars($salesStageMeta[$sg]['label'] ?? $sg, ENT_QUOTES, 'UTF-8') ?></option>
                        <?php endforeach; ?>
                    </optgroup>
                    <optgroup label="Rework">
                        <option value="REWORK" <?= strtoupper($prefillStatus) === 'REWORK' ? 'selected' : '' ?>><?= htmlspecialchars($caseStatusMeta['REWORK']['label'] ?? 'Rework', ENT_QUOTES, 'UTF-8') ?></option>
                    </optgroup>
                <?php else: ?>
                    <optgroup label="Login / Case Status">
                        <?php foreach ($caseStatusOptions as $st): ?>
                            <option value="<?= htmlspecialchars($st, ENT_QUOTES, 'UTF-8') ?>" <?= strtoupper($prefillStatus) === strtoupper($st) ? 'selected' : '' ?>><?= htmlspecialchars($caseStatusMeta[$st]['label'] ?? $st, ENT_QUOTES, 'UTF-8') ?></option>
                        <?php endforeach; ?>
                    </optgroup>
                <?php endif; ?>
            </select>
            <select id="lsFilterOfficer" class="form-select form-select-sm" title="TSA / Officer">
                <option value="0">All Officers</option>
                <?php foreach ($officerOptions as $u): ?>
                    <option value="<?= (int)$u['ID'] ?>" <?= $prefillOfficerId === (int)$u['ID'] ? 'selected' : '' ?>><?= htmlspecialchars($u['NAME'], ENT_QUOTES, 'UTF-8') ?></option>
                <?php endforeach; ?>
            </select>
            <select id="lsFilterTeam" class="form-select form-select-sm" title="Team">
                <option value="0">All Teams</option>
                <?php foreach ($teamOptions as $tm): ?>
                    <option value="<?= (int)$tm['ID'] ?>" <?= $prefillTeamId === (int)$tm['ID'] ? 'selected' : '' ?>><?= htmlspecialchars($tm['TEAM_NAME'], ENT_QUOTES, 'UTF-8') ?></option>
                <?php endforeach; ?>
            </select>
            <select id="lsFilterLoanType" class="form-select form-select-sm" title="Loan Type">
                <option value="">All Types</option>
                <?php foreach ($loanTypeFilterOptions as $lt): ?>
                    <option value="<?= htmlspecialchars($lt, ENT_QUOTES, 'UTF-8') ?>" <?= $prefillLoanType === $lt ? 'selected' : '' ?>><?= htmlspecialchars($lt, ENT_QUOTES, 'UTF-8') ?></option>
                <?php endforeach; ?>
            </select>
            <div class="input-group input-group-sm ls-filter-search-wrap">
                <span class="input-group-text"><i class="bi bi-search"></i></span>
                <input type="text" id="lsFilterSearch" class="form-control form-control-sm" value="<?= htmlspecialchars($prefillSearch, ENT_QUOTES, 'UTF-8') ?>" placeholder="Search customer, mobile, bank, app...">
            </div>
            <button type="button" id="lsResetFiltersBtn" class="btn btn-outline-secondary btn-sm">
                <i class="bi bi-arrow-counterclockwise"></i> Reset
            </button>
        </div>
    </div>
</div>

<!-- Google Sheet DataTable -->
<div class="card shadow-sm" id="leadSheetTableCard">
    <div class="card-body p-2">
        <div class="ls-table-scroll">
            <table id="leadSheetTable" class="table table-striped table-hover table-sm align-middle mb-0">
                <thead>
                    <tr>
                        <?php if (!empty($sheetColumns)): ?>
                            <?php foreach ($sheetColumns as $sCol):
                                $ck = (string)($sCol['column_key'] ?? '');
                                $thClass = '';
                                if ($ck === 'customer_name') $thClass = 'ls-sticky-col-1';
                                elseif ($ck === 'mobile') $thClass = 'ls-sticky-col-2';
                            ?>
                                <th<?= $thClass !== '' ? ' class="' . $thClass . '"' : '' ?>><?= htmlspecialchars(strtoupper((string)($sCol['display_label'] ?? $ck)), ENT_QUOTES, 'UTF-8') ?></th>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <th>DATE</th>
                            <th class="ls-sticky-col-1">CUSTOMER NAME</th>
                            <th class="ls-sticky-col-2">MOBILE</th>
                            <th>COMPANY</th>
                            <th>SALARY</th>
                            <th>A/C</th>
                            <th>AMOUNT</th>
                            <th>TENURE</th>
                            <th>PROMO CODE</th>
                            <th>TSA</th>
                            <th>BANK NAME</th>
                            <th>STATUS</th>
                            <th>LOGIN MODE</th>
                            <th>TYPE</th>
                            <th>APPLICATION NO</th>
                            <th>LOCATION</th>
                            <th>RM NAME</th>
                            <th>BT DETAILS</th>
                            <th>REMARK</th>
                            <th>DSA</th>
                            <th>OTHER INFO</th>
                        <?php endif; ?>
                        <th class="text-center ls-sticky-col-right">ACTIONS</th>
                    </tr>
                </thead>
                <tbody></tbody>
            </table>
        </div>
    </div>
</div>

<!-- Quick Edit / Status Modal -->
<div class="modal fade" id="sheetQuickEditModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title"><i class="bi bi-pencil-square text-primary me-2"></i>Quick Edit Lead #<span id="qeLeadIdLabel"></span></h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <form id="sheetQuickEditForm">
                <div class="modal-body">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                    <input type="hidden" name="lead_id" id="qeLeadId">
                    <input type="hidden" name="assigned_to" id="qeAssignedTo">
                    <input type="hidden" name="action" value="save_lead">
                    <input type="hidden" name="ajax" value="1">
                    <input type="hidden" name="keep_existing_mobile" id="qeKeepExistingMobile" value="0">

                    <div id="qeReworkAlert" class="alert alert-warning d-none py-2 small mb-3">
                        <i class="bi bi-exclamation-triangle-fill me-1"></i>
                        <strong>Rework Required:</strong> <span id="qeReworkReasonText"></span>
                    </div>
                    <div id="qeLockedAlert" class="alert alert-secondary d-none py-2 small mb-3">
                        <i class="bi bi-lock-fill me-1"></i>
                        <strong>Finalized &amp; Locked:</strong> This case is marked <span id="qeLockedStatusText"></span>. Only Admin or Super Admin can change its status.
                    </div>

                    <div class="row g-2">
                        <div class="col-md-3">
                            <label class="form-label small fw-semibold">Login / Sheet Date</label>
                            <input type="date" name="login_date" id="qeLoginDate" class="form-control form-control-sm">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label small fw-semibold">Customer Name <span class="text-danger">*</span></label>
                            <input type="text" name="customer_name" id="qeCustomerName" class="form-control form-control-sm" required>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label small fw-semibold">Mobile <span class="text-danger">*</span></label>
                            <input type="text" name="mobile" id="qeMobile" class="form-control form-control-sm" required>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label small fw-semibold">Company</label>
                            <input type="text" name="company_name" id="qeCompanyName" class="form-control form-control-sm">
                        </div>

                        <div class="col-md-3">
                            <label class="form-label small fw-semibold">Net Salary</label>
                            <input type="text" name="net_salary" id="qeNetSalary" class="form-control form-control-sm">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label small fw-semibold">Salary A/C</label>
                            <input type="text" name="salary_account" id="qeSalaryAccount" class="form-control form-control-sm">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label small fw-semibold">Loan Amount</label>
                            <input type="text" name="loan_amount" id="qeLoanAmount" class="form-control form-control-sm">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label small fw-semibold">Tenure</label>
                            <input type="text" name="loan_tenure" id="qeLoanTenure" class="form-control form-control-sm">
                        </div>

                        <div class="col-md-3">
                            <label class="form-label small fw-semibold">Promo Code</label>
                            <input type="text" name="promo_code" id="qePromoCode" class="form-control form-control-sm">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label small fw-semibold">Bank Name</label>
                            <input type="text" name="login_bank_name" id="qeBankName" class="form-control form-control-sm" list="lsBankDatalist">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label small fw-semibold">Sales Stage</label>
                            <select name="lead_stage_new" id="qeSalesStage" class="form-select form-select-sm">
                                <?php foreach ($salesStageOptions as $sg): ?>
                                    <option value="<?= htmlspecialchars($sg, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($salesStageMeta[$sg]['label'] ?? $sg, ENT_QUOTES, 'UTF-8') ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label small fw-semibold">Login / Case Status</label>
                            <select name="login_case_status" id="qeCaseStatus" class="form-select form-select-sm">
                                <option value="">— (Sales Only)</option>
                                <?php foreach ($caseStatusOptions as $st): ?>
                                    <option value="<?= htmlspecialchars($st) ?>"><?= htmlspecialchars($caseStatusMeta[$st]['label'] ?? $st) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="col-md-3">
                            <label class="form-label small fw-semibold">Login Mode</label>
                            <select name="login_mode" id="qeLoginMode" class="form-select form-select-sm">
                                <option value="">Select Mode</option>
                                <?php foreach ($loginModeOptions as $m): ?>
                                    <option value="<?= htmlspecialchars($m) ?>"><?= htmlspecialchars($m) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label small fw-semibold">Loan Type</label>
                            <input type="text" name="loan_type" id="qeLoanType" class="form-control form-control-sm" list="lsLoanTypeDatalist">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label small fw-semibold">Application No</label>
                            <input type="text" name="loan_app_no" id="qeLoanAppNo" class="form-control form-control-sm">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label small fw-semibold">Location</label>
                            <input type="text" name="login_location" id="qeLocation" class="form-control form-control-sm">
                        </div>

                        <div class="col-md-4">
                            <label class="form-label small fw-semibold">RM Name</label>
                            <input type="text" name="bank_rm_name" id="qeRmName" class="form-control form-control-sm">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label small fw-semibold">DSA</label>
                            <input type="text" name="dsa_name" id="qeDsaName" class="form-control form-control-sm">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label small fw-semibold">Other Info 2</label>
                            <input type="text" name="other_info_2" id="qeOtherInfo2" class="form-control form-control-sm">
                        </div>

                        <div class="col-md-4">
                            <label class="form-label small fw-semibold">BT Details</label>
                            <textarea name="bt_details" id="qeBtDetails" class="form-control form-control-sm" rows="2"></textarea>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label small fw-semibold">Remark</label>
                            <textarea name="remarks" id="qeRemarks" class="form-control form-control-sm" rows="2"></textarea>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label small fw-semibold">Other Info</label>
                            <textarea name="other_info" id="qeOtherInfo" class="form-control form-control-sm" rows="2"></textarea>
                        </div>
                        <?php if (!empty($formCustomColumns)): ?>
                            <div class="col-12 mt-2">
                                <div class="border-top pt-2">
                                    <div class="small fw-bold text-primary mb-2"><i class="bi bi-sliders me-1"></i>Custom Fields</div>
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
                                                <label class="form-label small fw-semibold">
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
                <div class="modal-footer justify-content-between">
                    <div class="d-flex flex-wrap gap-1" id="qeWorkflowButtons"></div>
                    <div class="d-flex gap-2">
                        <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Close</button>
                        <button type="submit" class="btn btn-primary btn-sm" id="qeSaveBtn"><i class="bi bi-check2-circle me-1"></i>Save Changes</button>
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
    var PIPELINE_BASE_URL = <?= json_encode($pipelineBaseUrl) ?>;
    var DATA_URL = <?= json_encode(url('modules/leads/php_scripts/lead_sheet_data.php')) ?>;
    var QUEUE_ACTION_URL = <?= json_encode(url('modules/leads/php_scripts/lead_queue_action.php')) ?>;
    var CLONE_BANK_URL = <?= json_encode(url('modules/leads/php_scripts/lead_clone_bank.php')) ?>;
    var UPDATE_URL = <?= json_encode(url('modules/leads/lead_update.php')) ?>;
    var VIEW_BASE_URL = <?= json_encode(url('modules/leads/lead_view.php')) ?>;
    var REVEAL_URL = <?= json_encode(url('modules/leads/ajax/phone_reveal.php')) ?>;
    var CAN_EXPORT = <?= $canExport ? 'true' : 'false' ?>;
    var CAN_OVERRIDE_FINAL = <?= $canOverrideFinal ? 'true' : 'false' ?>;
    var CAN_VIEW_FULL_PHONE = <?= $canViewFullPhone ? 'true' : 'false' ?>;

    var activeTab = <?= json_encode($activeTab) ?>;
    var rowCache = {};
    var pendingFinalCallback = null;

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
        if (kpi.total !== undefined) $('#kpiTotalLeads').text(Number(kpi.total).toLocaleString());
        if (kpi.sales_new !== undefined) $('#kpiSalesNew').text(Number(kpi.sales_new).toLocaleString());
        if (kpi.sales_followup !== undefined) $('#kpiSalesFollowup').text(Number(kpi.sales_followup).toLocaleString());
        if (kpi.sales_doc_pickup !== undefined) $('#kpiSalesDocPickup').text(Number(kpi.sales_doc_pickup).toLocaleString());
        if (kpi.sales_rejected !== undefined) $('#kpiSalesRejected').text(Number(kpi.sales_rejected).toLocaleString());
        if (kpi.login_queue !== undefined) $('#kpiLoginQueue').text(Number(kpi.login_queue).toLocaleString());
        if (kpi.rework !== undefined) $('#kpiRework').text(Number(kpi.rework).toLocaleString());
        if (kpi.in_login_uw !== undefined) $('#kpiInLoginUw').text(Number(kpi.in_login_uw).toLocaleString());
        if (kpi.sanctioned !== undefined) $('#kpiSanctioned').text(Number(kpi.sanctioned).toLocaleString());
        if (kpi.disbursed !== undefined) $('#kpiDisbursed').text(Number(kpi.disbursed).toLocaleString());
        if (kpi.disbursed_volume_formatted !== undefined) $('#kpiDisbursedVol').text(kpi.disbursed_volume_formatted);
        if (kpi.rejected !== undefined) $('#kpiRejected').text(Number(kpi.rejected).toLocaleString());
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
            className: 'ls-sticky-col-2',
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

    var dynamicColumns = [];
    var colMetaList = [];
    var editingLeadId = null;
    if (Array.isArray(SHEET_COLUMN_CONFIG) && SHEET_COLUMN_CONFIG.length > 0) {
        SHEET_COLUMN_CONFIG.forEach(function (cfg) {
            if (cfg.is_system === 1 && SYSTEM_COL_DEFS[cfg.key]) {
                dynamicColumns.push(SYSTEM_COL_DEFS[cfg.key]);
                colMetaList.push(cfg);
            } else {
                var fieldKey = 'custom_' + cfg.key;
                dynamicColumns.push({
                    data: fieldKey,
                    orderable: false,
                    render: function (d) { return esc(d || '—'); }
                });
                colMetaList.push(cfg);
            }
        });
    } else {
        Object.keys(SYSTEM_COL_DEFS).forEach(function (k) {
            dynamicColumns.push(SYSTEM_COL_DEFS[k]);
            colMetaList.push({ key: k, is_system: 1, field_type: 'text', editable_group: 'all', is_required: 0, options: [] });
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
                html += '<button type="button" class="btn btn-outline-secondary btn-sm py-0 px-1 ls-btn-inline-edit" data-id="' + id + '" title="Inline Edit"><i class="bi bi-input-cursor-text"></i></button>';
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
            html += '</div>';
            return html;
        }
    });
    colMetaList.push({ key: '_actions', is_system: 1 });

    var table = $('#leadSheetTable').DataTable({
        processing: true,
        serverSide: true,
        searching: false,
        ordering: true,
        paging: true,
        pageLength: 25,
        lengthMenu: [[25, 50, 100, -1], [25, 50, 100, 'All']],
        order: [[0, 'desc']],
        language: {
            lengthMenu: '_MENU_ entries per page'
        },
        dom: CAN_EXPORT
            ? '<"d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2"lB>rt<"d-flex flex-wrap justify-content-between align-items-center gap-2 mt-2"ip>'
            : '<"d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2"l>rt<"d-flex flex-wrap justify-content-between align-items-center gap-2 mt-2"ip>',
        buttons: dtButtons,
        createdRow: function (tr, data) {
            if (data && data.lead_id) {
                $(tr).attr('data-lead-id', data.lead_id);
            }
        },
        ajax: {
            url: DATA_URL,
            type: 'GET',
            data: function (d) {
                d.mode = SHEET_MODE;
                d.tab = activeTab;
                d.range = $('#lsFilterRange').val();
                d.from = $('#lsFilterFrom').val();
                d.to = $('#lsFilterTo').val();
                d.bank = $('#lsFilterBank').val();
                d.status = $('#lsFilterStatus').val();
                d.assigned_to = $('#lsFilterOfficer').val();
                d.team_id = $('#lsFilterTeam').val();
                d.loan_type = $('#lsFilterLoanType').val();
                d.q = $('#lsFilterSearch').val().trim();
            },
            dataSrc: function (json) {
                editingLeadId = null;
                rowCache = {};
                if (json && json.tabCounts) {
                    updateTabBadges(json.tabCounts);
                }
                if (json && json.kpiSummary) {
                    updateKpiBar(json.kpiSummary);
                }
                var rows = (json && json.data) ? json.data : [];
                rows.forEach(function (r) {
                    rowCache[r.lead_id] = r;
                });
                return rows;
            }
        },
        columns: dynamicColumns
    });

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

    $('#leadSheetTable tbody').on('click', '.ls-btn-inline-edit', function () {
        enterInlineEdit(Number($(this).data('id')));
    });

    $('#leadSheetTable tbody').on('click', '.ls-btn-inline-cancel', function () {
        exitInlineEdit(Number($(this).data('id')));
    });

    $('#leadSheetTable tbody').on('click', '.ls-btn-inline-save', function () {
        handleInlineSave(Number($(this).data('id')));
    });

    $('#leadSheetTable tbody').on('dblclick', 'tr', function (e) {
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
                showToast(j.error || j.message || 'Action failed', false);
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

    // Queue Tabs
    $('#lsQueueTabs').on('click', '.ls-tab-btn', function () {
        $('#lsQueueTabs .ls-tab-btn').removeClass('active');
        $(this).addClass('active');
        activeTab = $(this).data('tab');
        table.ajax.reload();
    });

    // Filters
    $('#lsFilterRange').on('change', function () {
        var isCustom = $(this).val() === 'custom';
        $('#lsCustomDateFromWrap, #lsCustomDateToWrap').toggleClass('d-none', !isCustom);
        if (!isCustom) table.ajax.reload();
    });
    $('#lsFilterFrom, #lsFilterTo, #lsFilterBank, #lsFilterStatus, #lsFilterOfficer, #lsFilterTeam, #lsFilterLoanType').on('change', function () {
        table.ajax.reload();
    });
    var searchTimer = null;
    $('#lsFilterSearch').on('input', function () {
        clearTimeout(searchTimer);
        searchTimer = setTimeout(function () { table.ajax.reload(); }, 300);
    });
    $('#lsResetFiltersBtn').on('click', function () {
        $('#lsFilterRange').val('all');
        $('#lsCustomDateFromWrap, #lsCustomDateToWrap').addClass('d-none');
        $('#lsFilterFrom, #lsFilterTo, #lsFilterBank, #lsFilterStatus, #lsFilterLoanType, #lsFilterSearch').val('');
        $('#lsFilterOfficer, #lsFilterTeam').val('0');
        table.ajax.reload();
    });

    function buildKanbanFilterUrl() {
        var params = new URLSearchParams();
        params.set('board', SHEET_MODE);
        var range = $('#lsFilterRange').val() || 'all';
        if (range && range !== 'all') {
            params.set('range', range);
        }
        var from = $('#lsFilterFrom').val() || '';
        var to = $('#lsFilterTo').val() || '';
        if (from) params.set('from', from);
        if (to) params.set('to', to);
        var bank = $('#lsFilterBank').val() || '';
        if (bank) params.set('bank', bank);
        var status = $('#lsFilterStatus').val() || '';
        if (status) params.set('status', status);
        var officerId = $('#lsFilterOfficer').val() || '0';
        if (Number(officerId) > 0) params.set('officer_id', officerId);
        var teamId = $('#lsFilterTeam').val() || '0';
        if (Number(teamId) > 0) params.set('team_id', teamId);
        var loanType = $('#lsFilterLoanType').val() || '';
        if (loanType) params.set('loan_type', loanType);
        var q = ($('#lsFilterSearch').val() || '').trim();
        if (q) params.set('q', q);
        return PIPELINE_BASE_URL + '?' + params.toString();
    }

    $('#lsKanbanBoardBtn').on('click', function (e) {
        e.preventDefault();
        window.location.href = buildKanbanFilterUrl();
    });

    // Quick Edit Modal
    function openQuickEdit(id) {
        var row = rowCache[id];
        if (!row) return;
        $('#qeLeadIdLabel').text(id);
        $('#qeLeadId').val(id);
        $('#qeAssignedTo').val(row.assigned_to || 0);
        $('#qeLoginDate').val(row.login_date || row.sheet_date || '');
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
        $('#qeBankName').val(row.login_bank_name || row.target_bank_name || '');
        $('#qeSalesStage').val(row.lead_stage_new || 'NEW');
        $('#qeCaseStatus').val(row.login_case_status || '');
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

        if (row.rework_flag && row.rework_reason) {
            $('#qeReworkReasonText').text(row.rework_reason);
            $('#qeReworkAlert').removeClass('d-none');
        } else {
            $('#qeReworkAlert').addClass('d-none');
        }

        var lockedForUser = Boolean(row.is_locked_final) && !CAN_OVERRIDE_FINAL;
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

        var wfHtml = '';
        var cs = (row.login_case_status || '').toUpperCase();
        if (row.can_edit && (!row.is_locked_final || CAN_OVERRIDE_FINAL)) {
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
        if (row.can_edit) {
            wfHtml += '<button type="button" class="btn btn-outline-secondary btn-sm ls-btn-clone" data-id="' + id + '"><i class="bi bi-bank2 me-1"></i>Copy to Other Bank</button>';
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
        var nextCase = ($('#qeCaseStatus').val() || '').toUpperCase();
        var nextStage = ($('#qeSalesStage').val() || '').toUpperCase();
        if (!CAN_OVERRIDE_FINAL && (nextCase === 'DISBURSED' || nextCase === 'REJECT' || nextStage === 'REJECT')) {
            var lbl = (nextCase === 'DISBURSED' || nextCase === 'REJECT') ? nextCase : nextStage;
            openFinalityWarning(lbl, submitQuickEditForm);
            return;
        }
        submitQuickEditForm();
    });

    // Row & Modal Action Delegations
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
        postQueueAction({ action: 'back_office_rework', lead_id: id, rework_reason: reason }, function () {
            var m = bootstrap.Modal.getInstance(document.getElementById('sheetReworkModal'));
            if (m) m.hide();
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
    $(document).on('click', '#leadSheetTable .phone-reveal-btn', function () {
        var btn = $(this);
        var recordId = btn.data('record-id');
        var source = btn.data('source');
        var tbl = btn.data('table');
        btn.prop('disabled', true);
        $.post(REVEAL_URL, { record_id: recordId, source: source, table: tbl, csrf_token: CSRF_TOKEN }, function (resp) {
            if (resp.success && resp.mobile) {
                btn.closest('td').html('<a href="tel:' + esc(resp.mobile) + '" class="text-decoration-none font-monospace">' + esc(resp.mobile) + '</a>');
            } else {
                btn.prop('disabled', false);
                showToast(resp.error || 'Access denied', false);
            }
        }, 'json').fail(function () {
            btn.prop('disabled', false);
            showToast('Failed to reveal phone number', false);
        });
    });
})();
</script>

<?php include __DIR__ . '/../../php_scripts/footer.php'; ?>
