<?php
require_once __DIR__ . '/../../php_scripts/auth.php';
require_once __DIR__ . '/lead_common.php';

requirePermission('manage_leads');

ensureLeadModuleSchema($link);
ensureLeadFilterPreferenceSchema($link);
mysqli_set_charset($link, 'utf8mb4');

$prefillSearch = trim((string)($_GET['q'] ?? ''));
$defaultPipelineStatuses = ['LEAD', 'FOLLOWUP', 'INTERNAL_UNDERWRITING', 'LOGIN', 'BANK_UNDERWRITING', 'SANCTIONED', 'DISBURSED', 'REJECT'];
$currentMonthKey = date('Y-m');
$previousMonthKey = date('Y-m', strtotime('first day of last month'));

$leadDateFilter = getLeadDateFilterConfig();
$viewParams = array_filter([
    'range' => $leadDateFilter['range'] !== 'this_month' ? $leadDateFilter['range'] : null,
    'from' => $leadDateFilter['from'] ?: null,
    'to' => $leadDateFilter['to'] ?: null,
]);
$viewQs = !empty($viewParams) ? ('?' . http_build_query($viewParams)) : '';
$listUrl = url('modules/leads/lead_list.php') . $viewQs;
$pipelineUrl = url('modules/leads/lead_pipeline.php') . $viewQs;
$sheetUrl = url('modules/leads/lead_sheet.php') . $viewQs;
$dashUrl = url('modules/leads/leads_dashboard.php') . $viewQs;

$baseConditions = [];
$accessCondition = getLeadAccessCondition($link, 'l');
if ($accessCondition !== null) {
    $baseConditions[] = $accessCondition;
}
if (!empty($leadDateFilter['sql']) && $leadDateFilter['sql'] !== '1=1') {
    $baseConditions[] = $leadDateFilter['sql'];
}
$baseWhere = $baseConditions ? ('WHERE ' . implode(' AND ', $baseConditions)) : '';

$totRes = mysqli_query($link, "SELECT COUNT(*) FROM " . tn('TBL_LEADS') . " l {$baseWhere}");
$totRow = $totRes ? mysqli_fetch_row($totRes) : null;
$totalRecords = (int)($totRow[0] ?? 0);

$loginMonths = [];
$followupMonths = [];
$assignedOptions = [];
$loanTypeOptionsAvailable = [];

$loginMonthResult = mysqli_query(
    $link,
    "SELECT DISTINCT COALESCE(DATE_FORMAT(l.login_date, '%Y-%m'), DATE_FORMAT(l.next_followup_at, '%Y-%m'), DATE_FORMAT(l.created_at, '%Y-%m')) AS month_key
     FROM " . tn('TBL_LEADS') . " l
     {$baseWhere}
     HAVING month_key IS NOT NULL AND month_key <> ''
     ORDER BY month_key DESC"
);
while ($loginMonthResult && ($row = mysqli_fetch_assoc($loginMonthResult))) {
    $monthKey = (string)$row['month_key'];
    $loginMonths[$monthKey] = date('M Y', strtotime($monthKey . '-01'));
}

$followupMonthResult = mysqli_query(
    $link,
    "SELECT DISTINCT DATE_FORMAT(l.next_followup_at, '%Y-%m') AS month_key
     FROM " . tn('TBL_LEADS') . " l
     {$baseWhere}" . ($baseWhere ? ' AND ' : ' WHERE ') . "l.next_followup_at IS NOT NULL
     ORDER BY month_key DESC"
);
while ($followupMonthResult && ($row = mysqli_fetch_assoc($followupMonthResult))) {
    $monthKey = (string)$row['month_key'];
    $followupMonths[$monthKey] = date('M Y', strtotime($monthKey . '-01'));
}

$assignedResult = mysqli_query(
    $link,
    "SELECT DISTINCT COALESCE(u.NAME, 'Unassigned') AS assigned_name
     FROM " . tn('TBL_LEADS') . " l
     LEFT JOIN " . tn('TBL_USERS') . " u ON u.ID = l.assigned_to
     {$baseWhere}" . ($baseWhere ? ' AND ' : ' WHERE ') . "(u.ROLE != 'Super Admin' OR u.ROLE IS NULL)
     ORDER BY assigned_name"
);
while ($assignedResult && ($row = mysqli_fetch_assoc($assignedResult))) {
    $assignedOptions[(string)$row['assigned_name']] = (string)$row['assigned_name'];
}

$loanTypeResult = mysqli_query(
    $link,
    "SELECT DISTINCT l.loan_type
     FROM " . tn('TBL_LEADS') . " l
     {$baseWhere}" . ($baseWhere ? ' AND ' : ' WHERE ') . "l.loan_type IS NOT NULL AND l.loan_type <> ''
     ORDER BY l.loan_type"
);
while ($loanTypeResult && ($row = mysqli_fetch_assoc($loanTypeResult))) {
    $loanType = trim((string)$row['loan_type']);
    if ($loanType !== '') {
        $loanTypeOptionsAvailable[$loanType] = $loanType;
    }
}

krsort($loginMonths);
krsort($followupMonths);
ksort($assignedOptions, SORT_NATURAL | SORT_FLAG_CASE);
$loanTypeOptionsAvailable = array_replace(array_fill_keys(loanTypeOptions(), null), $loanTypeOptionsAvailable);
$loanTypeOptionsAvailable = array_keys(array_filter(
    $loanTypeOptionsAvailable,
    static fn ($key) => is_string($key),
    ARRAY_FILTER_USE_KEY
));

$savedFilterState = getUserPageFilterPreference($link, USER_ID, 'lead_list');
if (!is_array($savedFilterState)) {
    $savedFilterState = [];
}
if ($prefillSearch !== '') {
    $savedFilterState['globalSearch'] = $prefillSearch;
}
$reworkParam = strtoupper(trim((string)($_GET['rework'] ?? '')));
if ($reworkParam === 'YES' || $reworkParam === 'INTERNAL' || $reworkParam === 'BANK') {
    $savedFilterState['quickRework'] = $reworkParam;
}
if (trim((string)($_GET['followup'] ?? '')) === 'today') {
    $savedFilterState['followupMonth'] = date('Y-m');
}
?>
<?php $pageTitle = 'Leads Register'; include __DIR__ . '/../../php_scripts/header.php';
$canDelete = isAdmin() || isManager() || isSupervisor() || isSuperAdmin();
$canBackOfficeQueue = isSuperAdmin() || isAdmin() || isManager() || can('back_office_queue');
$canOverrideFinal = canChangeFinalLeadStatus();
$salesStageMeta = leadSalesStageMeta();
$caseStatusMeta = loginCaseStatusMeta();
$bankOptions = indianBankOptions();
$loginModeOpts = loginModeOptions();
?>

<nav aria-label="breadcrumb">
    <ol class="breadcrumb mb-2">
        <li class="breadcrumb-item"><a href="<?= url('dashboard.php') ?>">Home</a></li>
        <li class="breadcrumb-item"><a href="<?= url('modules/leads/leads_dashboard.php') ?>">Leads</a></li>
        <li class="breadcrumb-item active" aria-current="page">Lead Register</li>
    </ol>
</nav>

<div class="crm-module-header">
    <div>
        <div class="crm-module-header-title">
            <i class="bi bi-person-lines-fill text-primary"></i>
            <h1>Lead Register</h1>
        </div>
        <p class="crm-module-header-desc">Search, filter, inspect and manage converted and telecaller leads (<?= number_format($totalRecords) ?> total)</p>
    </div>
    <div class="crm-module-header-actions">
        <a href="<?= htmlspecialchars($pipelineUrl) ?>" class="btn btn-secondary btn-sm">
            <i class="bi bi-kanban"></i> Pipeline Board
        </a>
        <a href="<?= htmlspecialchars($sheetUrl) ?>" class="btn btn-secondary btn-sm">
            <i class="bi bi-file-earmark-spreadsheet"></i> Login Sheet
        </a>
        <a href="<?= htmlspecialchars($dashUrl) ?>" class="btn btn-secondary btn-sm">
            <i class="bi bi-bar-chart"></i> Analytics
        </a>
        <?php if (can('manage_leads')): ?>
        <a href="<?= url('modules/leads/lead_insert.php') ?>" class="btn btn-primary btn-sm">
            <i class="bi bi-plus-lg me-1"></i> Add Lead
        </a>
        <?php endif; ?>
    </div>
</div>

<!-- Date-wise Filter Toolbar (Defaults to Current Month) -->
<div class="card mb-3 shadow-sm border-0">
    <div class="card-body p-2 bg-white rounded-3 d-flex flex-wrap align-items-center justify-content-between gap-2 border">
        <form method="GET" class="d-flex align-items-center flex-wrap gap-2 m-0" id="llDateFilterForm">
            <div class="d-flex align-items-center gap-1 text-secondary small fw-bold">
                <i class="bi bi-calendar3 text-primary"></i>
                <span>Time Window:</span>
            </div>
            <select name="range" id="llDateRangeSelect" class="form-select form-select-sm" style="width: auto; min-width: 170px;">
                <option value="this_month" <?= $leadDateFilter['range'] === 'this_month' ? 'selected' : '' ?>>This Month (<?= date('M Y') ?>)</option>
                <option value="today" <?= $leadDateFilter['range'] === 'today' ? 'selected' : '' ?>>Today</option>
                <option value="yesterday" <?= $leadDateFilter['range'] === 'yesterday' ? 'selected' : '' ?>>Yesterday</option>
                <option value="last7" <?= $leadDateFilter['range'] === 'last7' ? 'selected' : '' ?>>Last 7 Days</option>
                <option value="last30" <?= $leadDateFilter['range'] === 'last30' ? 'selected' : '' ?>>Last 30 Days</option>
                <option value="last_month" <?= $leadDateFilter['range'] === 'last_month' ? 'selected' : '' ?>>Last Month (<?= date('M Y', strtotime('first day of last month')) ?>)</option>
                <option value="all" <?= $leadDateFilter['range'] === 'all' ? 'selected' : '' ?>>All Time</option>
                <option value="custom" <?= $leadDateFilter['range'] === 'custom' ? 'selected' : '' ?>>Custom Range...</option>
            </select>
            <div id="llCustomDateWrap" class="<?= $leadDateFilter['range'] === 'custom' ? 'd-flex' : 'd-none' ?> align-items-center gap-1">
                <input type="date" name="from" id="llDateFrom" class="form-control form-control-sm" value="<?= htmlspecialchars($leadDateFilter['from']) ?>" placeholder="From">
                <span class="text-muted small">to</span>
                <input type="date" name="to" id="llDateTo" class="form-control form-control-sm" value="<?= htmlspecialchars($leadDateFilter['to']) ?>" placeholder="To">
                <button type="submit" class="btn btn-primary btn-sm px-2"><i class="bi bi-funnel-fill me-1"></i>Apply</button>
            </div>
            <?php if ($leadDateFilter['range'] !== 'this_month'): ?>
                <a href="<?= url('modules/leads/lead_list.php') ?>" class="btn btn-outline-secondary btn-sm" title="Reset to This Month">
                    <i class="bi bi-arrow-counterclockwise me-1"></i>Reset to This Month
                </a>
            <?php endif; ?>
        </form>
        <div class="d-flex align-items-center gap-2">
            <span class="badge bg-purple-subtle text-primary border px-2 py-1 fs-xs">
                <i class="bi bi-clock-history me-1"></i>Activity Window: <strong><?= htmlspecialchars($leadDateFilter['label']) ?></strong>
            </span>
        </div>
    </div>
</div>

<!-- Search + Quick Controls Toolbar -->
<div class="crm-toolbar">
    <div class="crm-toolbar-left">
        <div class="input-group" style="width: 320px;">
            <span class="input-group-text"><i class="bi bi-search"></i></span>
            <input id="universalSearch" type="text" class="form-control" placeholder="Search customer, mobile, company, bank..." value="<?= htmlspecialchars($prefillSearch) ?>">
        </div>
        <span class="text-muted small">Visible: <b id="totalLeadsCount" class="text-dark"><?= number_format($totalRecords) ?></b> leads</span>
    </div>
    <div class="crm-toolbar-right">
        <div class="d-flex align-items-center gap-1">
            <span class="text-muted small">Show:</span>
            <select id="perPageSelect" class="form-select form-select-sm" style="width: 100px;">
                <option value="12">12 / page</option>
                <option value="24">24 / page</option>
                <option value="48">48 / page</option>
            </select>
        </div>
        <button type="button" id="resetFilters" class="btn btn-secondary btn-sm" title="Reset all filters">
            <i class="bi bi-arrow-counterclockwise"></i> Reset
        </button>
    </div>
</div>

<!-- Multi-condition Filter Bar -->
<div class="card mb-3">
    <div class="card-body p-2 bg-subtle">
        <div class="row g-2">
            <div class="col-xl col-md-3 col-sm-4 col-6">
                <label class="form-label mb-1" style="font-size:0.6875rem;"><i class="bi bi-funnel me-1"></i>Status</label>
                <select id="quickStatusFilter" class="form-select form-select-sm">
                    <option value="PIPELINE">Pipeline Cases</option>
                    <option value="">All Statuses</option>
                    <optgroup label="Sales Stages">
                        <?php foreach ($salesStageMeta as $sk => $sm): ?>
                            <option value="SALES:<?= htmlspecialchars($sk) ?>">Sales: <?= htmlspecialchars($sm['label']) ?></option>
                        <?php endforeach; ?>
                    </optgroup>
                    <optgroup label="Login / Case Stages">
                        <?php foreach ($caseStatusMeta as $ck => $cm): ?>
                            <option value="CASE:<?= htmlspecialchars($ck) ?>">Case: <?= htmlspecialchars($cm['label']) ?></option>
                        <?php endforeach; ?>
                    </optgroup>
                </select>
            </div>
            <div class="col-xl col-md-3 col-sm-4 col-6">
                <label class="form-label mb-1" style="font-size:0.6875rem;"><i class="bi bi-calendar2-check me-1"></i>Login Month</label>
                <select id="loginMonthFilter" class="form-select form-select-sm">
                    <option value="current_previous">Current + Prev</option>
                    <option value="">All Months</option>
                    <option value="current">Current Month</option>
                    <option value="previous">Previous Month</option>
                    <?php foreach ($loginMonths as $mv => $ml): ?>
                        <option value="<?= htmlspecialchars($mv) ?>"><?= htmlspecialchars($ml) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-xl col-md-3 col-sm-4 col-6">
                <label class="form-label mb-1" style="font-size:0.6875rem;"><i class="bi bi-clock-history me-1"></i>Follow-up</label>
                <select id="followupMonthFilter" class="form-select form-select-sm">
                    <option value="">All</option>
                    <option value="current">Current Month</option>
                    <option value="previous">Previous Month</option>
                    <option value="current_previous">Current + Prev</option>
                    <?php foreach ($followupMonths as $mv => $ml): ?>
                        <option value="<?= htmlspecialchars($mv) ?>"><?= htmlspecialchars($ml) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-xl col-md-3 col-sm-4 col-6">
                <label class="form-label mb-1" style="font-size:0.6875rem;"><i class="bi bi-send-check me-1"></i>Login Mode</label>
                <select id="quickLoginModeFilter" class="form-select form-select-sm">
                    <option value="">All Modes</option>
                    <?php foreach (loginModeOptions() as $mode): ?>
                        <option value="<?= htmlspecialchars($mode) ?>"><?= htmlspecialchars($mode) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-xl col-md-3 col-sm-4 col-6">
                <label class="form-label mb-1" style="font-size:0.6875rem;"><i class="bi bi-person-badge me-1"></i>Assigned</label>
                <select id="quickAssignedFilter" class="form-select form-select-sm">
                    <option value="">All Assignees</option>
                    <?php foreach ($assignedOptions as $al): ?>
                        <option value="<?= htmlspecialchars($al) ?>"><?= htmlspecialchars($al) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-xl col-md-3 col-sm-4 col-6">
                <label class="form-label mb-1" style="font-size:0.6875rem;"><i class="bi bi-briefcase me-1"></i>Loan</label>
                <select id="quickLoanTypeFilter" class="form-select form-select-sm">
                    <option value="">All</option>
                    <?php foreach ($loanTypeOptionsAvailable as $lt): ?>
                        <option value="<?= htmlspecialchars($lt) ?>"><?= htmlspecialchars($lt) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-xl col-md-3 col-sm-4 col-6">
                <label class="form-label mb-1" style="font-size:0.6875rem;"><i class="bi bi-exclamation-triangle me-1"></i>Rework</label>
                <select id="quickReworkFilter" class="form-select form-select-sm">
                    <option value="">All</option>
                    <option value="YES">Any</option>
                    <option value="INTERNAL">Internal</option>
                    <option value="BANK">Bank</option>
                </select>
            </div>
        </div>
        <div class="d-flex flex-wrap align-items-center gap-1 mt-2 pt-2 border-top" id="llStatusChips">
            <button type="button" class="btn btn-sm ll-status-chip active" data-status="PIPELINE">Pipeline</button>
            <button type="button" class="btn btn-sm ll-status-chip" data-status="">All</button>
            <span class="text-muted small mx-1">|</span>
            <?php foreach ($salesStageMeta as $sk => $sm): ?>
                <button type="button" class="btn btn-sm ll-status-chip" data-status="SALES:<?= htmlspecialchars($sk) ?>"><?= htmlspecialchars($sm['label']) ?></button>
            <?php endforeach; ?>
            <span class="text-muted small mx-1">|</span>
            <?php foreach ($caseStatusMeta as $ck => $cm): ?>
                <button type="button" class="btn btn-sm ll-status-chip" data-status="CASE:<?= htmlspecialchars($ck) ?>"><?= htmlspecialchars($cm['label']) ?></button>
            <?php endforeach; ?>
        </div>
    </div>
</div>

<!-- Active Summary State -->
<div class="d-flex justify-content-between align-items-center mb-2 px-1">
    <span id="cardsSummary" class="text-muted small">Loading leads…</span>
</div>

<!-- Leads Grid Container -->
<div id="leadCards" class="row g-3"></div>

<!-- Pagination Controls -->
<div id="leadPagination" class="d-flex justify-content-center align-items-center gap-1 mt-4"></div>

<div class="modal fade" id="llReworkModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <form id="llReworkForm">
                <div class="modal-header">
                    <h5 class="modal-title"><i class="bi bi-arrow-counterclockwise text-warning me-2"></i>Send Lead to Rework</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <input type="hidden" id="llReworkLeadId" value="">
                    <label for="llReworkReasonInput" class="form-label fw-semibold">Rework Reason <span class="text-danger">*</span></label>
                    <textarea id="llReworkReasonInput" class="form-control" rows="3" required placeholder="Specify missing documents or corrections needed..."></textarea>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-warning btn-sm"><i class="bi bi-send me-1"></i>Send to Rework</button>
                </div>
            </form>
        </div>
    </div>
</div>

<div class="modal fade" id="llCloneBankModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <form id="llCloneBankForm">
                <div class="modal-header">
                    <h5 class="modal-title"><i class="bi bi-files text-primary me-2"></i>Copy Lead to Other Bank</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <input type="hidden" id="llCbLeadId" value="">
                    <div class="row g-2">
                        <div class="col-md-6">
                            <label for="llCbBankName" class="form-label small fw-semibold">Login Bank</label>
                            <input type="text" id="llCbBankName" list="llCbBankList" class="form-control form-control-sm" placeholder="Select or type bank">
                            <datalist id="llCbBankList">
                                <?php foreach ($bankOptions as $bn): ?>
                                    <option value="<?= htmlspecialchars($bn) ?>"></option>
                                <?php endforeach; ?>
                            </datalist>
                        </div>
                        <div class="col-md-6">
                            <label for="llCbLoginMode" class="form-label small fw-semibold">Login Mode</label>
                            <select id="llCbLoginMode" class="form-select form-select-sm">
                                <option value="">Keep Original</option>
                                <?php foreach ($loginModeOpts as $lm): ?>
                                    <option value="<?= htmlspecialchars($lm) ?>"><?= htmlspecialchars($lm) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label for="llCbAppNo" class="form-label small fw-semibold">Application No</label>
                            <input type="text" id="llCbAppNo" class="form-control form-control-sm" placeholder="Optional">
                        </div>
                        <div class="col-md-6">
                            <label for="llCbRmName" class="form-label small fw-semibold">Bank RM Name</label>
                            <input type="text" id="llCbRmName" class="form-control form-control-sm" placeholder="Optional">
                        </div>
                        <div class="col-12">
                            <label for="llCbDsaName" class="form-label small fw-semibold">DSA Name</label>
                            <input type="text" id="llCbDsaName" class="form-control form-control-sm" placeholder="Optional">
                        </div>
                        <div class="col-12">
                            <label for="llCbRemarks" class="form-label small fw-semibold">Remarks</label>
                            <textarea id="llCbRemarks" class="form-control form-control-sm" rows="2" placeholder="Optional note for new bank file"></textarea>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary btn-sm"><i class="bi bi-files me-1"></i>Create Bank Copy</button>
                </div>
            </form>
        </div>
    </div>
</div>

<?php include __DIR__ . '/../../php_scripts/footer.php'; ?>

<style>
.crm-lead-card {
    background: #FFFFFF;
    border: 1px solid var(--border-default);
    border-radius: var(--radius-lg);
    box-shadow: var(--shadow-card);
    transition: transform 0.14s ease, box-shadow 0.14s ease, border-color 0.14s ease;
    height: 100%;
    display: flex;
    flex-direction: column;
    position: relative;
    overflow: hidden;
}
.crm-lead-card:hover {
    box-shadow: var(--shadow-card-hover);
    transform: translateY(-2px);
}
.crm-lead-card.status-card-lead {
    background: #FFFFFF;
    border-color: #E2E8F0;
}
.crm-lead-card.status-card-lead:hover {
    border-color: #C7D2FE;
    box-shadow: 0 4px 16px rgba(109, 69, 249, 0.12);
}
.crm-lead-card.status-card-reject {
    background: linear-gradient(180deg, #FEF2F2 0%, #FFFFFF 85%) !important;
    border-color: #FECDD3 !important;
}
.crm-lead-card.status-card-reject:hover {
    border-color: #F87171 !important;
    box-shadow: 0 4px 16px rgba(220, 38, 38, 0.14) !important;
}
.crm-lead-card.status-card-disbursed {
    background: linear-gradient(180deg, #F0FDF4 0%, #FFFFFF 85%) !important;
    border-color: #BBF7D0 !important;
}
.crm-lead-card.status-card-disbursed:hover {
    border-color: #4ADE80 !important;
    box-shadow: 0 4px 16px rgba(22, 163, 74, 0.14) !important;
}
.crm-lead-card.status-card-rework {
    background: linear-gradient(180deg, #FFFBEB 0%, #FFFFFF 85%) !important;
    border-color: #FDE68A !important;
}
.crm-lead-card.status-card-rework:hover {
    border-color: #F59E0B !important;
    box-shadow: 0 4px 16px rgba(217, 119, 6, 0.14) !important;
}
.crm-lead-card.status-card-followup {
    background: linear-gradient(180deg, #F0F9FF 0%, #FFFFFF 85%) !important;
    border-color: #BAE6FD !important;
}
.crm-lead-card.status-card-followup:hover {
    border-color: #38BDF8 !important;
    box-shadow: 0 4px 16px rgba(2, 132, 199, 0.12) !important;
}
.crm-lead-card.status-card-internal_underwriting {
    background: linear-gradient(180deg, #F8FAFC 0%, #FFFFFF 85%) !important;
    border-color: #CBD5E1 !important;
}
.crm-lead-card.status-card-internal_underwriting:hover {
    border-color: #94A3B8 !important;
    box-shadow: 0 4px 16px rgba(100, 116, 139, 0.12) !important;
}
.crm-lead-card.status-card-login {
    background: linear-gradient(180deg, #FFFDF0 0%, #FFFFFF 85%) !important;
    border-color: #FEF08A !important;
}
.crm-lead-card.status-card-login:hover {
    border-color: #FACC15 !important;
    box-shadow: 0 4px 16px rgba(202, 138, 4, 0.12) !important;
}
.crm-lead-card.status-card-bank_underwriting {
    background: linear-gradient(180deg, #FAF5FF 0%, #FFFFFF 85%) !important;
    border-color: #E9D5FF !important;
}
.crm-lead-card.status-card-bank_underwriting:hover {
    border-color: #C084FC !important;
    box-shadow: 0 4px 16px rgba(147, 51, 234, 0.12) !important;
}
.crm-lead-card.status-card-sanctioned {
    background: linear-gradient(180deg, #ECFDF5 0%, #FFFFFF 85%) !important;
    border-color: #99F6E4 !important;
}
.crm-lead-card.status-card-sanctioned:hover {
    border-color: #34D399 !important;
    box-shadow: 0 4px 16px rgba(5, 150, 105, 0.12) !important;
}
.crm-lead-card.status-card-new {
    background: #FFFFFF;
    border-color: #E2E8F0;
}
.crm-lead-card.status-card-doc_pickup,
.crm-lead-card.status-card-login_queue {
    background: linear-gradient(180deg, #F8FAFC 0%, #FFFFFF 85%) !important;
    border-color: #CBD5E1 !important;
}
.crm-lead-card.status-card-hold,
.crm-lead-card.status-card-pending {
    background: linear-gradient(180deg, #FFFDF0 0%, #FFFFFF 85%) !important;
    border-color: #FDE68A !important;
}
.ll-status-chip {
    font-size: 0.72rem;
    padding: 0.2rem 0.55rem;
    border: 1px solid #CBD5E1;
    background: #FFFFFF;
    color: #334155;
    border-radius: 999px;
}
.ll-status-chip:hover {
    background: #F1F5F9;
    color: #0F172A;
}
.ll-status-chip.active {
    background: #6D45F9;
    border-color: #6D45F9;
    color: #FFFFFF;
}
.crm-lead-card-header {
    padding: 0.75rem 0.875rem 0.5rem;
    display: flex;
    justify-content: space-between;
    align-items: flex-start;
    gap: 0.5rem;
}
.crm-lead-card-body {
    padding: 0 0.875rem 0.625rem;
    flex: 1;
}
.crm-lead-card-footer {
    padding: 0.5rem 0.875rem;
    border-top: 1px solid rgba(0, 0, 0, 0.06);
    background: rgba(255, 255, 255, 0.65);
    display: flex;
    justify-content: space-between;
    align-items: center;
    border-radius: 0 0 var(--radius-lg) var(--radius-lg);
}
.crm-lead-extras {
    max-height: 0;
    overflow: hidden;
    transition: max-height 0.2s ease;
    background: rgba(255, 255, 255, 0.75);
    border-top: 1px solid rgba(0, 0, 0, 0.06);
}
.crm-lead-card.expanded .crm-lead-extras {
    max-height: 300px;
}
.crm-lead-card.expanded .expand-toggle i {
    transform: rotate(180deg);
}
</style>

<script>
document.addEventListener('DOMContentLoaded', () => {
    const saveUrl = <?= json_encode(APP_BASE . '/modules/leads/php_scripts/lead_list_filter_state.php') ?>;
    const dataUrl = <?= json_encode(APP_BASE . '/modules/leads/php_scripts/lead_cards_data.php') ?>;
    const deleteUrl = <?= json_encode(APP_BASE . '/modules/leads/php_scripts/lead_delete.php') ?>;
    const queueActionUrl = <?= json_encode(APP_BASE . '/modules/leads/php_scripts/lead_queue_action.php') ?>;
    const cloneBankUrl = <?= json_encode(APP_BASE . '/modules/leads/php_scripts/lead_clone_bank.php') ?>;
    const canDelete = <?= $canDelete ? 'true' : 'false' ?>;
    const canBackOfficeQueue = <?= $canBackOfficeQueue ? 'true' : 'false' ?>;
    const canOverrideFinal = <?= $canOverrideFinal ? 'true' : 'false' ?>;
    const csrfToken = '<?= $_SESSION['csrf_token'] ?? '' ?>';
    const viewBase = <?= json_encode(APP_BASE . '/modules/leads') ?>;
    const localStorageKey = 'lead_list_filters_user_<?= (int)USER_ID ?>';
    const activeRange = <?= json_encode($leadDateFilter['range']) ?>;
    const activeFrom = <?= json_encode($leadDateFilter['from']) ?>;
    const activeTo = <?= json_encode($leadDateFilter['to']) ?>;
    const serverState = <?= json_encode($savedFilterState, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;
    const totalLeadsCount = document.getElementById('totalLeadsCount');
    const cardsSummary = document.getElementById('cardsSummary');
    const leadCards = document.getElementById('leadCards');
    const leadPagination = document.getElementById('leadPagination');
    const searchInput = document.getElementById('universalSearch');
    const perPageSelect = document.getElementById('perPageSelect');
    const filterIds = [
        'quickStatusFilter', 'loginMonthFilter', 'followupMonthFilter',
        'quickLoginModeFilter', 'quickAssignedFilter', 'quickLoanTypeFilter', 'quickReworkFilter'
    ];

    const defaultState = {
        quickStatus: 'PIPELINE', loginMonth: 'current_previous', followupMonth: '',
        quickLoginMode: '', quickAssigned: '', quickLoanType: '', quickRework: '',
        globalSearch: '', perPage: 12, page: 1, columnFilters: {}
    };

    let state = normalizeState(resolveInitialState());
    let fetchTimer = null;
    let saveTimer = null;

    function normalizeState(source) {
        const data = source && typeof source === 'object' ? source : {};
        return {
            ...defaultState,
            ...data,
            perPage: [12, 24, 48].includes(Number(data.perPage)) ? Number(data.perPage) : 12,
            page: Math.max(1, Number(data.page || 1))
        };
    }

    function resolveInitialState() {
        if (serverState && Object.keys(serverState).length > 0) return serverState;
        try {
            const local = JSON.parse(localStorage.getItem(localStorageKey) || 'null');
            return local && typeof local === 'object' ? local : defaultState;
        } catch (e) { return defaultState; }
    }

    function cacheState() { localStorage.setItem(localStorageKey, JSON.stringify(state)); }

    function persistState() {
        cacheState();
        clearTimeout(saveTimer);
        saveTimer = setTimeout(() => {
            fetch(saveUrl, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': csrfToken
                },
                body: JSON.stringify(Object.assign({}, state, { csrf_token: csrfToken }))
            }).catch(() => {});
        }, 250);
    }

    function syncChipsFromState() {
        var chipsWrap = document.getElementById('llStatusChips');
        if (!chipsWrap) return;
        chipsWrap.querySelectorAll('.ll-status-chip').forEach(function(chip) {
            chip.classList.toggle('active', (chip.getAttribute('data-status') || '') === (state.quickStatus || ''));
        });
    }

    function syncInputsFromState() {
        searchInput.value = state.globalSearch || '';
        perPageSelect.value = String(state.perPage);
        filterIds.forEach(function(id) {
            var el = document.getElementById(id);
            if (el) el.value = state[id.replace('Filter', '')] || '';
        });
        syncChipsFromState();
    }

    function escapeHtml(value) {
        return String(value ?? '').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;').replace(/'/g,'&#039;');
    }

    function statusBadgeClass(status) {
        var cls = {
            'NEW': 'bg-primary', 'LEAD': 'bg-primary',
            'FOLLOWUP': 'bg-info text-dark',
            'DOC_PICKUP': 'bg-warning text-dark',
            'INTERNAL_UNDERWRITING': 'bg-secondary',
            'LOGIN_QUEUE': 'bg-secondary',
            'REWORK': 'bg-danger',
            'LOGIN': 'bg-warning text-dark',
            'HOLD': 'bg-warning text-dark',
            'PENDING': 'bg-info text-dark',
            'BANK_UNDERWRITING': 'bg-purple',
            'SANCTIONED': 'bg-success',
            'DISBURSED': 'bg-dark',
            'REJECT': 'bg-danger'
        };
        return cls[status] || 'bg-secondary';
    }

    function postQueueAction(leadId, action, extraData, isLocked) {
        if (isLocked && canOverrideFinal) {
            if (!confirm('This lead is finalized and locked. Are you sure you want to modify its workflow status?')) {
                return;
            }
        }
        var params = new URLSearchParams(Object.assign({
            csrf_token: csrfToken,
            lead_id: String(leadId),
            action: action
        }, extraData || {}));
        fetch(queueActionUrl, {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
            body: params
        })
        .then(function(r) { return r.json(); })
        .then(function(resp) {
            if (resp && (resp.success || resp.ok)) {
                fetchCards();
            } else {
                alert((resp && (resp.error || resp.message)) || 'Workflow action failed.');
            }
        })
        .catch(function() {
            alert('Network error while updating lead workflow.');
        });
    }

    function renderCards(cards) {
        if (!cards || !cards.length) {
            leadCards.innerHTML = '<div class="col-12"><div class="empty-state p-5 bg-surface border rounded"><i class="bi bi-search text-muted fs-2 mb-2 d-block"></i><div class="fw-semibold text-dark">No leads found</div><div class="text-muted small">No customer records match your current filters.</div></div></div>';
            return;
        }
        leadCards.innerHTML = cards.map(function(card) {
            var statusClass = statusBadgeClass(card.status);
            var statusIcon = card.status_icon || 'bi-circle';
            var hasExpander = (card.timeline && card.timeline.length) || (card.financial && card.financial.length) || (card.banking && card.banking.length) || (card.source && card.source.length) || (card.notes && card.notes.length);

            function fieldList(arr) {
                if (!arr || !arr.length) return '';
                return arr.map(function(f) {
                    return '<div class="col-6 mb-1"><span class="text-muted" style="font-size:0.6875rem;">' + escapeHtml(f.label) + ':</span> <span class="fw-medium text-dark" style="font-size:0.75rem;">' + escapeHtml(f.value) + '</span></div>';
                }).join('');
            }

            var extras = '';
            if (hasExpander) {
                extras += '<div class="crm-lead-extras"><div class="p-2"><div class="row g-1">';
                extras += fieldList(card.timeline);
                extras += fieldList(card.financial);
                extras += fieldList(card.banking);
                extras += fieldList(card.source);
                extras += fieldList(card.notes);
                extras += '</div></div></div>';
            }

            var followupDate = '';
            var followupBadge = '';
            if (card.timeline) {
                var f = card.timeline.find(function(t) { return t.label === 'Next Follow-up'; });
                if (f) {
                    followupDate = f.value;
                    if (card.next_followup_raw) {
                        var todayStr = new Date().toISOString().slice(0,10);
                        if (card.next_followup_raw < todayStr) followupBadge = 'bg-danger';
                        else if (card.next_followup_raw === todayStr) followupBadge = 'bg-warning text-dark';
                        else followupBadge = 'bg-secondary';
                    }
                }
            }

            var effectiveStage = card.login_case_status || card.lead_stage_new || card.status || 'NEW';
            var statusLower = effectiveStage.toLowerCase();
            var cardStatusClass = 'status-card-' + statusLower;
            if (card.rework_flag || card.login_case_status === 'REWORK') {
                cardStatusClass += ' status-card-rework';
            }

            var isLocked = Number(card.is_locked_final) === 1;
            var canMutate = !isLocked || Boolean(card.can_change_final);
            var salesStage = (card.lead_stage_new || 'NEW').toUpperCase();
            var caseStatus = card.login_case_status ? String(card.login_case_status).toUpperCase() : '';
            var salesBadgeCls = card.sales_stage_badge || statusBadgeClass(salesStage);
            var salesIcon = card.sales_stage_icon || 'bi-circle';
            var salesLabel = card.sales_stage_label || salesStage;
            var caseBadgeCls = card.case_status_badge || statusBadgeClass(caseStatus);
            var caseIcon = card.case_status_icon || 'bi-circle';
            var caseLabel = card.case_status_label || caseStatus;

            var stageBadgesHtml = '<div class="d-flex flex-wrap justify-content-end gap-1">';
            stageBadgesHtml += '<span class="badge ' + salesBadgeCls + '" title="Sales Stage"><i class="bi ' + salesIcon + ' me-1"></i>' + escapeHtml(salesLabel) + '</span>';
            if (caseStatus) {
                stageBadgesHtml += '<span class="badge ' + caseBadgeCls + '" title="Login / Case Stage"><i class="bi ' + caseIcon + ' me-1"></i>' + escapeHtml(caseLabel) + '</span>';
            }
            if (isLocked) {
                stageBadgesHtml += '<span class="badge bg-dark" title="Finalized & Locked"><i class="bi bi-lock-fill me-1"></i>Locked</span>';
            }
            stageBadgesHtml += '</div>';

            var postLoginUnlocked = !isLocked && ['LOGIN', 'HOLD', 'PENDING', 'BANK_UNDERWRITING', 'SANCTIONED'].includes(caseStatus);
            var showPushQueue = canMutate && ((!caseStatus && salesStage !== 'REJECT') || caseStatus === 'REWORK');
            var showPushLogin = canBackOfficeQueue && canMutate && caseStatus === 'LOGIN_QUEUE';
            var showSendRework = canBackOfficeQueue && (caseStatus === 'LOGIN_QUEUE' || postLoginUnlocked);

            var quickActionsHtml = '<div class="d-flex flex-wrap gap-1 mt-2 pt-2 border-top">';
            if (showPushQueue) {
                quickActionsHtml += '<button type="button" class="btn btn-outline-primary btn-sm py-0 px-2 ll-push-queue-btn" data-id="' + card.lead_id + '" data-locked="' + (isLocked ? '1' : '0') + '" style="font-size:0.72rem;"><i class="bi bi-send-check me-1"></i>Push to Login Queue</button>';
            }
            if (showPushLogin) {
                quickActionsHtml += '<button type="button" class="btn btn-outline-success btn-sm py-0 px-2 ll-push-login-btn" data-id="' + card.lead_id + '" data-locked="' + (isLocked ? '1' : '0') + '" style="font-size:0.72rem;"><i class="bi bi-box-arrow-in-right me-1"></i>Push for Login</button>';
            }
            if (showSendRework) {
                quickActionsHtml += '<button type="button" class="btn btn-outline-warning btn-sm py-0 px-2 ll-send-rework-btn" data-id="' + card.lead_id + '" style="font-size:0.72rem;"><i class="bi bi-arrow-counterclockwise me-1"></i>Send to Rework</button>';
            }
            quickActionsHtml += '<button type="button" class="btn btn-outline-secondary btn-sm py-0 px-2 ll-clone-bank-btn" data-id="' + card.lead_id + '" style="font-size:0.72rem;"><i class="bi bi-files me-1"></i>Copy to Other Bank</button>';
            quickActionsHtml += '</div>';

            var reworkReasonHtml = '';
            if (card.rework_reason && (caseStatus === 'REWORK' || card.rework_flag)) {
                reworkReasonHtml = '<div class="small text-danger mt-1" style="font-size:0.72rem;"><i class="bi bi-exclamation-circle me-1"></i>' + escapeHtml(card.rework_reason) + '</div>';
            }

            return '<div class="col-xl-4 col-md-6">'
                + '<div class="crm-lead-card ' + cardStatusClass + '" data-id="' + card.lead_id + '">'
                + '<div class="crm-lead-card-header">'
                + '<div class="min-w-0">'
                + '<a href="' + viewBase + '/lead_view.php?id=' + card.lead_id + '" class="fw-semibold text-dark text-decoration-none d-block text-truncate">' + escapeHtml(card.customer_name) + '</a>'
                + '<div class="text-muted small" style="font-size:0.6875rem;"><i class="bi bi-person me-1"></i>'
                + escapeHtml((card.source || []).find(function(s) { return s.label === 'Assigned To'; })?.value || 'Unassigned')
                + (card.identity ? (card.identity.find(function(i) { return i.label === 'Company'; })?.value ? ' &bull; ' + escapeHtml(card.identity.find(function(i) { return i.label === 'Company'; }).value) : '') : '')
                + '</div>'
                + '</div>'
                + stageBadgesHtml
                + '</div>'
                + '<div class="crm-lead-card-body">'
                + '<div class="d-flex flex-wrap gap-1 mb-1">'
                + (<?= canViewFullPhone() ? 'true' : 'false' ?> || !card.mobile || card.mobile === 'N/A' ? (card.mobile && card.mobile !== 'N/A' ? '<a href="tel:' + escapeHtml(card.mobile) + '" class="badge bg-secondary text-decoration-none"><i class="bi bi-telephone me-1"></i>' + escapeHtml(card.mobile) + '</a>' : '') : '<span class="phone-masked badge bg-secondary text-decoration-none" style="cursor:pointer;" data-record-id="' + card.lead_id + '" data-source="LEADS" data-table="" title="Click to reveal number">' + (card.mobile && card.mobile !== 'N/A' ? '••••••' + String(card.mobile).slice(-4) : '—') + '</span> <button type="button" class="btn btn-sm btn-outline-secondary phone-reveal-btn ms-1" data-record-id="' + card.lead_id + '" data-source="LEADS" data-table="" title="Reveal number"><i class="bi bi-eye"></i></button>')
                + (card.identity ? card.identity.filter(function(i) { return i.label === 'Loan Type'; }).map(function(i) { return '<span class="badge bg-primary">' + escapeHtml(i.value) + '</span>'; }).join('') : '')
                + (followupDate ? '<span class="badge ' + (followupBadge || 'bg-secondary') + '"><i class="bi bi-alarm me-1"></i>' + escapeHtml(followupDate) + '</span>' : '')
                + (Number(card.rework_count) > 0 ? '<span class="badge bg-danger"><i class="bi bi-arrow-counterclockwise me-1"></i>Rework x' + Number(card.rework_count) + '</span>' : (card.rework_flag ? '<span class="badge bg-danger"><i class="bi bi-exclamation-triangle me-1"></i>Rework</span>' : ''))
                + (Number(card.parent_lead_id) > 0 ? '<span class="badge bg-light text-dark border"><i class="bi bi-diagram-2 me-1"></i>Copy of #' + Number(card.parent_lead_id) + '</span>' : '')
                + '</div>'
                + reworkReasonHtml
                + quickActionsHtml
                + '</div>'
                + '<div class="crm-lead-card-footer">'
                + '<div class="d-flex align-items-center gap-1">'
                + '<a href="' + viewBase + '/lead_view.php?id=' + card.lead_id + '" class="btn btn-primary btn-sm py-1 px-2" style="font-size:0.75rem;"><i class="bi bi-pencil-square me-1"></i>Manage</a>'
                + (hasExpander ? '<button type="button" class="btn btn-secondary btn-sm py-1 px-2 expand-toggle" style="font-size:0.75rem;"><i class="bi bi-chevron-down"></i> Details</button>' : '')
                + '</div>'
                + (canDelete ? '<button type="button" class="btn btn-ghost btn-sm text-danger p-1 delete-btn" data-id="' + card.lead_id + '" title="Delete lead"><i class="bi bi-trash3"></i></button>' : '')
                + '</div>'
                + extras
                + '</div>'
                + '</div>';
        }).join('');

        leadCards.querySelectorAll('.expand-toggle').forEach(function(btn) {
            btn.addEventListener('click', function() {
                this.closest('.crm-lead-card').classList.toggle('expanded');
            });
        });

        leadCards.querySelectorAll('.ll-push-queue-btn').forEach(function(btn) {
            btn.addEventListener('click', function() {
                var id = Number(this.getAttribute('data-id'));
                var locked = this.getAttribute('data-locked') === '1';
                postQueueAction(id, 'push_to_login_queue', {}, locked);
            });
        });

        leadCards.querySelectorAll('.ll-push-login-btn').forEach(function(btn) {
            btn.addEventListener('click', function() {
                var id = Number(this.getAttribute('data-id'));
                var locked = this.getAttribute('data-locked') === '1';
                postQueueAction(id, 'back_office_push_login', {}, locked);
            });
        });

        leadCards.querySelectorAll('.ll-send-rework-btn').forEach(function(btn) {
            btn.addEventListener('click', function() {
                document.getElementById('llReworkLeadId').value = this.getAttribute('data-id') || '';
                document.getElementById('llReworkReasonInput').value = '';
                bootstrap.Modal.getOrCreateInstance(document.getElementById('llReworkModal')).show();
            });
        });

        leadCards.querySelectorAll('.ll-clone-bank-btn').forEach(function(btn) {
            btn.addEventListener('click', function() {
                document.getElementById('llCbLeadId').value = this.getAttribute('data-id') || '';
                document.getElementById('llCloneBankForm').reset();
                document.getElementById('llCbLeadId').value = this.getAttribute('data-id') || '';
                bootstrap.Modal.getOrCreateInstance(document.getElementById('llCloneBankModal')).show();
            });
        });

        if (canDelete) {
            leadCards.querySelectorAll('.delete-btn').forEach(function(btn) {
                btn.addEventListener('click', function(e) {
                    var id = this.getAttribute('data-id');
                    if (!id) return;
                    if (!confirm('Are you sure you want to delete lead #' + id + '? This action cannot be undone.')) return;
                    var body = new URLSearchParams({ lead_id: id, csrf_token: csrfToken });
                    var card = this.closest('.crm-lead-card');
                    if (card) card.style.opacity = '0.4';
                    fetch(deleteUrl, { method: 'POST', headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' }, body: body })
                        .then(function(r) { return r.json(); })
                        .then(function(resp) {
                            if (resp.ok) {
                                if (card) card.parentElement.remove();
                                if (!leadCards.querySelector('.crm-lead-card')) {
                                    fetchCards();
                                }
                            } else {
                                alert('Delete failed: ' + (resp.message || 'Unknown error'));
                                if (card) card.style.opacity = '1';
                            }
                        })
                        .catch(function() {
                            alert('Network error while deleting.');
                            if (card) card.style.opacity = '1';
                        });
                });
            });
        }
    }

    function buildPageButton(label, page, isActive, isDisabled) {
        return '<button type="button" class="btn btn-sm ' + (isActive ? 'btn-primary' : 'btn-secondary') + (isDisabled ? ' disabled' : '') + '" data-page="' + page + '">' + label + '</button>';
    }

    function renderPagination(p) {
        if (!p || p.totalPages <= 1) { leadPagination.innerHTML = ''; return; }
        var buttons = [];
        buttons.push(buildPageButton('<i class="bi bi-chevron-left"></i>', p.page - 1, false, p.page <= 1));
        var start = Math.max(1, p.page - 2);
        var end = Math.min(p.totalPages, p.page + 2);
        if (start > 1) {
            buttons.push(buildPageButton('1', 1, p.page === 1));
            if (start > 2) buttons.push('<span class="btn btn-sm btn-secondary disabled">…</span>');
        }
        for (var i = start; i <= end; i++) buttons.push(buildPageButton(String(i), i, i === p.page));
        if (end < p.totalPages) {
            if (end < p.totalPages - 1) buttons.push('<span class="btn btn-sm btn-secondary disabled">…</span>');
            buttons.push(buildPageButton(String(p.totalPages), p.totalPages, p.page === p.totalPages));
        }
        buttons.push(buildPageButton('<i class="bi bi-chevron-right"></i>', p.page + 1, false, p.page >= p.totalPages));
        leadPagination.innerHTML = buttons.join('');
    }

    function updateSummary(p) {
        totalLeadsCount.textContent = new Intl.NumberFormat().format(p.totalRecords || 0);
        cardsSummary.textContent = p.totalRecords
            ? 'Showing ' + p.from + ' to ' + p.to + ' of ' + p.totalRecords + ' leads'
            : 'No leads found for the selected filters';
    }

    function fetchCards() {
        cardsSummary.textContent = 'Loading leads…';
        var body = new URLSearchParams({
            csrf_token: csrfToken,
            page: String(state.page), perPage: String(state.perPage),
            search: state.globalSearch, quickStatus: state.quickStatus,
            loginMonth: state.loginMonth, followupMonth: state.followupMonth,
            quickLoginMode: state.quickLoginMode, quickAssigned: state.quickAssigned,
            quickLoanType: state.quickLoanType, quickRework: state.quickRework,
            range: activeRange,
            from: activeFrom,
            to: activeTo
        });
        fetch(dataUrl, { method: 'POST', headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' }, body: body })
            .then(function(r) { return r.json(); })
            .then(function(payload) {
                if (!payload || payload.ok === false) throw new Error(payload && payload.message ? payload.message : 'Unable to load leads.');
                renderCards(payload.cards || []);
                renderPagination(payload.pagination || {});
                updateSummary(payload.pagination || {});
                persistState();
            })
            .catch(function(error) {
                leadCards.innerHTML = '<div class="col-12"><div class="empty-state p-4 text-center text-danger"><i class="bi bi-exclamation-circle fs-3 mb-2 d-block"></i>' + escapeHtml(error.message || 'Unable to load leads.') + '</div></div>';
                leadPagination.innerHTML = '';
                cardsSummary.textContent = 'Unable to load leads.';
            });
    }

    function queueFetch(resetPage) {
        if (resetPage) state.page = 1;
        clearTimeout(fetchTimer);
        fetchTimer = setTimeout(fetchCards, 220);
    }

    syncInputsFromState();
    fetchCards();

    var dateRangeSelect = document.getElementById('llDateRangeSelect');
    var customDateWrap = document.getElementById('llCustomDateWrap');
    if (dateRangeSelect) {
        dateRangeSelect.addEventListener('change', function() {
            if (this.value === 'custom') {
                if (customDateWrap) {
                    customDateWrap.classList.remove('d-none');
                    customDateWrap.classList.add('d-flex');
                }
            } else {
                if (customDateWrap) {
                    customDateWrap.classList.add('d-none');
                    customDateWrap.classList.remove('d-flex');
                }
                this.form.submit();
            }
        });
    }

    searchInput.addEventListener('input', function() { state.globalSearch = searchInput.value.trim(); queueFetch(true); });
    perPageSelect.addEventListener('change', function() { state.perPage = Number(perPageSelect.value) || 12; queueFetch(true); });
    filterIds.forEach(function(id) {
        var el = document.getElementById(id);
        el.addEventListener('change', function() {
            var key = id.replace('Filter', '');
            state[key] = el.value;
            if (id === 'quickStatusFilter') {
                syncChipsFromState();
            }
            queueFetch(true);
        });
    });

    var statusChips = document.getElementById('llStatusChips');
    if (statusChips) {
        statusChips.addEventListener('click', function(e) {
            var chip = e.target.closest('.ll-status-chip');
            if (!chip) return;
            var val = chip.getAttribute('data-status') || '';
            state.quickStatus = val;
            var sel = document.getElementById('quickStatusFilter');
            if (sel) sel.value = val;
            syncChipsFromState();
            queueFetch(true);
        });
    }

    var reworkForm = document.getElementById('llReworkForm');
    if (reworkForm) {
        reworkForm.addEventListener('submit', function(e) {
            e.preventDefault();
            var leadId = Number(document.getElementById('llReworkLeadId').value || 0);
            var reason = (document.getElementById('llReworkReasonInput').value || '').trim();
            if (!leadId || !reason) {
                alert('Rework reason is required.');
                return;
            }
            bootstrap.Modal.getOrCreateInstance(document.getElementById('llReworkModal')).hide();
            postQueueAction(leadId, 'back_office_rework', { rework_reason: reason }, false);
        });
    }

    var cloneBankForm = document.getElementById('llCloneBankForm');
    if (cloneBankForm) {
        cloneBankForm.addEventListener('submit', function(e) {
            e.preventDefault();
            var leadId = Number(document.getElementById('llCbLeadId').value || 0);
            if (!leadId) return;
            var params = new URLSearchParams({
                csrf_token: csrfToken,
                lead_id: String(leadId),
                login_bank_name: (document.getElementById('llCbBankName').value || '').trim(),
                loan_app_no: (document.getElementById('llCbAppNo').value || '').trim(),
                bank_rm_name: (document.getElementById('llCbRmName').value || '').trim(),
                dsa_name: (document.getElementById('llCbDsaName').value || '').trim(),
                login_mode: document.getElementById('llCbLoginMode').value || '',
                remarks: (document.getElementById('llCbRemarks').value || '').trim()
            });
            fetch(cloneBankUrl, {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
                body: params
            })
            .then(function(r) { return r.json(); })
            .then(function(resp) {
                if (resp && resp.success) {
                    bootstrap.Modal.getOrCreateInstance(document.getElementById('llCloneBankModal')).hide();
                    fetchCards();
                } else {
                    alert((resp && (resp.error || resp.message)) || 'Failed to clone lead.');
                }
            })
            .catch(function() {
                alert('Network error while copying lead to another bank.');
            });
        });
    }
    document.getElementById('resetFilters').addEventListener('click', function() {
        state = Object.assign({}, defaultState);
        syncInputsFromState();
        fetchCards();
        persistState();
    });
    leadPagination.addEventListener('click', function(e) {
        var btn = e.target.closest('[data-page]');
        if (!btn || btn.classList.contains('disabled')) return;
        var np = Number(btn.getAttribute('data-page'));
        if (!np || np === state.page) return;
        state.page = np;
        fetchCards();
    });
});

// Phone reveal click handler for lead register
$(document).on('click', '.phone-reveal-btn', function () {
    var btn = $(this);
    var recordId = btn.data('record-id');
    var source = btn.data('source');
    var table = btn.data('table');
    if (!recordId) return;
    btn.prop('disabled', true).find('i').toggleClass('bi-eye bi-hourglass-top');
    $.post('../../php_scripts/phone_reveal.php', {record_id: recordId, source: source, table: table, csrf_token: '<?= $_SESSION['csrf_token'] ?? '' ?>'}, function (resp) {
        btn.prop('disabled', false).find('i').toggleClass('bi-hourglass-top bi-eye');
        if (resp.success && resp.mobile) {
            btn.closest('.crm-lead-card-body, td, div').find('.phone-masked').replaceWith('<a href="tel:' + resp.mobile + '" class="badge bg-secondary text-decoration-none"><i class="bi bi-telephone me-1"></i>' + resp.mobile + '</a>');
            btn.remove();
        } else {
            alert('Cannot reveal number: ' + (resp.error || 'Access denied'));
        }
    }, 'json').fail(function () {
        btn.prop('disabled', false).find('i').toggleClass('bi-hourglass-top bi-eye');
        alert('Server error while revealing number.');
    });
});
</script>
