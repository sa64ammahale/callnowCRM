<?php
require_once __DIR__ . '/../../php_scripts/auth.php';
require_once __DIR__ . '/lead_common.php';

requirePermission('manage_leads');

ensureLeadModuleSchema($link);
mysqli_set_charset($link, 'utf8mb4');
logBackOfficeLeadAccess($link, 'Leads Dashboard');

$leadDateFilter = getLeadDateFilterConfig();
$whereClauses = [];
$accessCondition = getLeadAccessCondition($link, 'l');
if ($accessCondition !== null) {
    $whereClauses[] = $accessCondition;
}
if (!empty($leadDateFilter['sql']) && $leadDateFilter['sql'] !== '1=1') {
    $whereClauses[] = $leadDateFilter['sql'];
}
$where = !empty($whereClauses) ? ("WHERE " . implode(' AND ', $whereClauses)) : "";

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

$allStageKeys = ['NEW', 'FOLLOWUP', 'DOC_PICKUP', 'LOGIN_QUEUE', 'REWORK', 'LOGIN', 'HOLD', 'PENDING', 'BANK_UNDERWRITING', 'SANCTIONED', 'DISBURSED', 'REJECT'];
$statusCounts = array_fill_keys($allStageKeys, 0);

$countSql = "
    SELECT
        SUM(CASE WHEN (l.login_case_status IS NULL OR l.login_case_status = '') AND COALESCE(NULLIF(l.lead_stage_new, ''), 'NEW') = 'NEW' THEN 1 ELSE 0 END) AS cnt_NEW,
        SUM(CASE WHEN (l.login_case_status IS NULL OR l.login_case_status = '') AND l.lead_stage_new = 'FOLLOWUP' THEN 1 ELSE 0 END) AS cnt_FOLLOWUP,
        SUM(CASE WHEN (l.login_case_status IS NULL OR l.login_case_status = '') AND l.lead_stage_new = 'DOC_PICKUP' THEN 1 ELSE 0 END) AS cnt_DOC_PICKUP,
        SUM(CASE WHEN (l.login_case_status IS NULL OR l.login_case_status = '') AND l.lead_stage_new = 'REJECT' THEN 1 ELSE 0 END) AS cnt_SALES_REJECT,
        SUM(CASE WHEN l.login_case_status = 'LOGIN_QUEUE' THEN 1 ELSE 0 END) AS cnt_LOGIN_QUEUE,
        SUM(CASE WHEN l.login_case_status = 'REWORK' OR ((l.login_case_status IS NULL OR l.login_case_status = '') AND (l.lead_stage_new = 'REWORK' OR l.rework_flag = 1)) THEN 1 ELSE 0 END) AS cnt_REWORK,
        SUM(CASE WHEN l.login_case_status = 'LOGIN' THEN 1 ELSE 0 END) AS cnt_LOGIN,
        SUM(CASE WHEN l.login_case_status = 'HOLD' THEN 1 ELSE 0 END) AS cnt_HOLD,
        SUM(CASE WHEN l.login_case_status = 'PENDING' THEN 1 ELSE 0 END) AS cnt_PENDING,
        SUM(CASE WHEN l.login_case_status = 'BANK_UNDERWRITING' THEN 1 ELSE 0 END) AS cnt_BANK_UNDERWRITING,
        SUM(CASE WHEN l.login_case_status = 'SANCTIONED' THEN 1 ELSE 0 END) AS cnt_SANCTIONED,
        SUM(CASE WHEN l.login_case_status = 'DISBURSED' THEN 1 ELSE 0 END) AS cnt_DISBURSED,
        SUM(CASE WHEN l.login_case_status = 'REJECT' THEN 1 ELSE 0 END) AS cnt_CASE_REJECT,
        COUNT(*) AS total_all,
        SUM(CASE WHEN DATE(l.next_followup_at) = CURDATE() THEN 1 ELSE 0 END) AS cnt_today_followup,
        SUM(CASE WHEN DATE_FORMAT(l.login_date, '%Y-%m') = DATE_FORMAT(CURDATE(), '%Y-%m') THEN 1 ELSE 0 END) AS cnt_month_logins,
        SUM(CASE WHEN DATE(l.created_at) = CURDATE() THEN 1 ELSE 0 END) AS cnt_today_new,
        SUM(CASE WHEN l.rework_flag = 1 OR l.login_case_status = 'REWORK' THEN 1 ELSE 0 END) AS cnt_rework_all,
        SUM(CASE WHEN l.rework_flag = 1 AND l.rework_stage = 'INTERNAL' THEN 1 ELSE 0 END) AS cnt_rework_internal,
        SUM(CASE WHEN l.rework_flag = 1 AND l.rework_stage = 'BANK' THEN 1 ELSE 0 END) AS cnt_rework_bank,
        SUM(CASE WHEN l.login_status = 'PENDING' THEN 1 ELSE 0 END) AS cnt_login_pending,
        SUM(CASE WHEN l.login_status = 'SUCCESS' THEN 1 ELSE 0 END) AS cnt_login_success,
        SUM(CASE WHEN l.login_status = 'REJECTED' THEN 1 ELSE 0 END) AS cnt_login_rejected,
        SUM(CASE WHEN l.login_status NOT IN ('PENDING','SUCCESS','REJECTED') OR l.login_status IS NULL THEN 1 ELSE 0 END) AS cnt_login_none
    FROM " . tn('TBL_LEADS') . " l
    {$where}
";
$res = mysqli_query($link, $countSql);
$row = $res ? mysqli_fetch_assoc($res) : [];

$totalLeads = (int)($row['total_all'] ?? 0);
$todayFollowups = (int)($row['cnt_today_followup'] ?? 0);
$thisMonthLogins = (int)($row['cnt_month_logins'] ?? 0);
$todayNew = (int)($row['cnt_today_new'] ?? 0);
$reworkAll = (int)($row['cnt_rework_all'] ?? 0);
$reworkInternal = (int)($row['cnt_rework_internal'] ?? 0);
$reworkBank = (int)($row['cnt_rework_bank'] ?? 0);
$loginPending = (int)($row['cnt_login_pending'] ?? 0);
$loginSuccess = (int)($row['cnt_login_success'] ?? 0);
$loginRejected = (int)($row['cnt_login_rejected'] ?? 0);
$loginNone = (int)($row['cnt_login_none'] ?? 0);

foreach (['NEW', 'FOLLOWUP', 'DOC_PICKUP', 'LOGIN_QUEUE', 'REWORK', 'LOGIN', 'HOLD', 'PENDING', 'BANK_UNDERWRITING', 'SANCTIONED', 'DISBURSED'] as $k) {
    $statusCounts[$k] = (int)($row["cnt_$k"] ?? 0);
}
$statusCounts['REJECT'] = (int)($row['cnt_SALES_REJECT'] ?? 0) + (int)($row['cnt_CASE_REJECT'] ?? 0);

$activePipeline = $statusCounts['NEW'] + $statusCounts['FOLLOWUP'] + $statusCounts['DOC_PICKUP']
    + $statusCounts['LOGIN_QUEUE'] + $statusCounts['REWORK'] + $statusCounts['LOGIN']
    + $statusCounts['HOLD'] + $statusCounts['PENDING'] + $statusCounts['BANK_UNDERWRITING']
    + $statusCounts['SANCTIONED'];
$conversionBase = max(1, $statusCounts['DISBURSED'] + $activePipeline + $statusCounts['REJECT']);
$conversionRate = round(($statusCounts['DISBURSED'] / $conversionBase) * 100, 1);

/* Previous Period (Last Month) Comparison Metrics */
$prevStart = date('Y-m-01 00:00:00', strtotime('first day of last month'));
$prevEnd   = date('Y-m-t 23:59:59', strtotime('last day of last month'));
$prevWhere = "WHERE COALESCE(l.updated_at, l.created_at) >= '$prevStart' AND COALESCE(l.updated_at, l.created_at) <= '$prevEnd'";
$prevAccess = getLeadAccessCondition($link, 'l');
if ($prevAccess !== null && $prevAccess !== '') {
    $prevWhere .= ' AND ' . $prevAccess;
}

$prevCountSql = "
    SELECT
        COUNT(*) AS total_all,
        SUM(CASE WHEN l.lead_status_new = 'SANCTIONED' THEN 1 ELSE 0 END) AS cnt_SANCTIONED,
        SUM(CASE WHEN l.lead_status_new = 'DISBURSED' THEN 1 ELSE 0 END) AS cnt_DISBURSED,
        SUM(CASE WHEN l.lead_status_new = 'REJECT' THEN 1 ELSE 0 END) AS cnt_REJECT,
        SUM(CASE WHEN DATE_FORMAT(l.login_date, '%Y-%m') = DATE_FORMAT('$prevStart', '%Y-%m') THEN 1 ELSE 0 END) AS cnt_month_logins
    FROM " . tn('TBL_LEADS') . " l
    {$prevWhere}
";
$prevRes = mysqli_query($link, $prevCountSql);
$prevRow = $prevRes ? mysqli_fetch_assoc($prevRes) : [];

$prevTotalLeads   = (int)($prevRow['total_all'] ?? 0);
$prevSanctioned   = (int)($prevRow['cnt_SANCTIONED'] ?? 0);
$prevDisbursed    = (int)($prevRow['cnt_DISBURSED'] ?? 0);
$prevRejected     = (int)($prevRow['cnt_REJECT'] ?? 0);
$prevMonthLogins  = (int)($prevRow['cnt_month_logins'] ?? 0);

$deltaTotalLeads   = $totalLeads - $prevTotalLeads;
$deltaLogins       = $thisMonthLogins - $prevMonthLogins;
$deltaSanctioned   = $statusCounts['SANCTIONED'] - $prevSanctioned;
$deltaDisbursed    = $statusCounts['DISBURSED'] - $prevDisbursed;
$deltaRejected     = $statusCounts['REJECT'] - $prevRejected;

$growthTotalLeads   = $prevTotalLeads > 0 ? round(($deltaTotalLeads / $prevTotalLeads) * 100, 1) : ($totalLeads > 0 ? 100.0 : 0.0);
$growthLogins       = $prevMonthLogins > 0 ? round(($deltaLogins / $prevMonthLogins) * 100, 1) : ($thisMonthLogins > 0 ? 100.0 : 0.0);
$growthSanctioned   = $prevSanctioned > 0 ? round(($deltaSanctioned / $prevSanctioned) * 100, 1) : ($statusCounts['SANCTIONED'] > 0 ? 100.0 : 0.0);
$growthDisbursed    = $prevDisbursed > 0 ? round(($deltaDisbursed / $prevDisbursed) * 100, 1) : ($statusCounts['DISBURSED'] > 0 ? 100.0 : 0.0);
$growthRejected     = $prevRejected > 0 ? round(($deltaRejected / $prevRejected) * 100, 1) : ($statusCounts['REJECT'] > 0 ? 100.0 : 0.0);

$pipelineSteps = [
    ['key' => 'NEW',               'icon' => 'bi-person-plus',        'color' => '#6D45F9', 'label' => 'New'],
    ['key' => 'FOLLOWUP',          'icon' => 'bi-arrow-repeat',       'color' => '#0090DF', 'label' => 'Follow-up'],
    ['key' => 'DOC_PICKUP',        'icon' => 'bi-file-earmark-check', 'color' => '#F59E0B', 'label' => 'Doc Pickup'],
    ['key' => 'LOGIN_QUEUE',       'icon' => 'bi-inbox',              'color' => '#4D72E8', 'label' => 'Login Queue'],
    ['key' => 'REWORK',            'icon' => 'bi-arrow-counterclockwise', 'color' => '#EF4444', 'label' => 'Rework'],
    ['key' => 'LOGIN',             'icon' => 'bi-box-arrow-in-right', 'color' => '#D89012', 'label' => 'Login'],
    ['key' => 'HOLD',              'icon' => 'bi-pause-circle',       'color' => '#CA8A04', 'label' => 'Hold (A.B.N.D.)'],
    ['key' => 'PENDING',           'icon' => 'bi-hourglass-split',    'color' => '#0EA5E9', 'label' => 'Pending'],
    ['key' => 'BANK_UNDERWRITING', 'icon' => 'bi-bank',               'color' => '#8C72FF', 'label' => 'Bank UW'],
    ['key' => 'SANCTIONED',        'icon' => 'bi-check-circle',       'color' => '#16A66A', 'label' => 'Sanctioned'],
    ['key' => 'DISBURSED',         'icon' => 'bi-cash-coin',          'color' => '#087A4B', 'label' => 'Disbursed'],
    ['key' => 'REJECT',            'icon' => 'bi-x-octagon',          'color' => '#DC2626', 'label' => 'Reject'],
];
$pipelineMax = max(1, max(array_map(function($s) use ($statusCounts) { return $statusCounts[$s['key']] ?? 0; }, $pipelineSteps)));
$userName = $_SESSION['name'] ?? 'User';
?>
<?php $pageTitle = 'Leads Analytics'; include __DIR__ . '/../../php_scripts/header.php'; ?>
<link rel="stylesheet" href="<?= url('assets/css/leads-natural.css') ?>?v=<?= file_exists(__DIR__ . '/../../assets/css/leads-natural.css') ? filemtime(__DIR__ . '/../../assets/css/leads-natural.css') : '1' ?>">

<nav aria-label="breadcrumb">
    <ol class="breadcrumb mb-2">
        <li class="breadcrumb-item"><a href="<?= url('dashboard.php') ?>">Home</a></li>
        <li class="breadcrumb-item"><a href="<?= url('modules/leads/lead_pipeline.php') ?>">Leads</a></li>
        <li class="breadcrumb-item active" aria-current="page">Analytics &amp; Operations</li>
    </ol>
</nav>

<div class="crm-module-header">
    <div>
        <div class="crm-module-header-title">
            <i class="bi bi-bar-chart-line text-primary"></i>
            <h1>Leads Analytics & Operations</h1>
        </div>
        <p class="crm-module-header-desc">Pipeline velocity, conversion funnel, bank login performance and daily follow-up tracking</p>
    </div>
    <div class="crm-module-header-actions">
        <a href="<?= htmlspecialchars($pipelineUrl) ?>" class="btn btn-secondary btn-sm">
            <i class="bi bi-kanban me-1"></i> Pipeline Board
        </a>
        <a href="<?= htmlspecialchars($listUrl) ?>" class="btn btn-secondary btn-sm">
            <i class="bi bi-person-lines-fill me-1"></i> View Leads Register
        </a>
        <a href="<?= htmlspecialchars($sheetUrl) ?>" class="btn btn-secondary btn-sm">
            <i class="bi bi-file-earmark-spreadsheet me-1"></i> Login Sheet
        </a>
        <?php if (can('manage_leads')): ?>
        <a href="<?= url('modules/leads/lead_insert.php') ?>" class="btn btn-primary btn-sm">
            <i class="bi bi-plus-lg me-1"></i> Add Lead
        </a>
        <?php endif; ?>
    </div>
</div>

<!-- Date-wise Filter Toolbar (Defaults to Current Month) -->
<div class="crm-filter-card mb-3">
    <div class="d-flex flex-wrap align-items-center justify-content-between gap-2">
        <form method="GET" class="d-flex align-items-center flex-wrap gap-2 m-0" id="ldDateFilterForm">
            <div class="d-flex align-items-center gap-1 text-secondary small fw-bold">
                <i class="bi bi-calendar3 text-primary"></i>
                <span>Time Window:</span>
            </div>
            <select name="range" id="ldDateRangeSelect" class="form-select form-select-sm" style="width: auto; min-width: 170px;">
                <option value="this_month" <?= $leadDateFilter['range'] === 'this_month' ? 'selected' : '' ?>>This Month (<?= date('M Y') ?>)</option>
                <option value="today" <?= $leadDateFilter['range'] === 'today' ? 'selected' : '' ?>>Today</option>
                <option value="yesterday" <?= $leadDateFilter['range'] === 'yesterday' ? 'selected' : '' ?>>Yesterday</option>
                <option value="last7" <?= $leadDateFilter['range'] === 'last7' ? 'selected' : '' ?>>Last 7 Days</option>
                <option value="last30" <?= $leadDateFilter['range'] === 'last30' ? 'selected' : '' ?>>Last 30 Days</option>
                <option value="last_month" <?= $leadDateFilter['range'] === 'last_month' ? 'selected' : '' ?>>Last Month (<?= date('M Y', strtotime('first day of last month')) ?>)</option>
                <option value="all" <?= $leadDateFilter['range'] === 'all' ? 'selected' : '' ?>>All Time</option>
                <option value="custom" <?= $leadDateFilter['range'] === 'custom' ? 'selected' : '' ?>>Custom Range...</option>
            </select>
            <div id="ldCustomDateWrap" class="<?= $leadDateFilter['range'] === 'custom' ? 'd-flex' : 'd-none' ?> align-items-center gap-1">
                <input type="date" name="from" id="ldDateFrom" class="form-control form-control-sm" value="<?= htmlspecialchars($leadDateFilter['from']) ?>" placeholder="From">
                <span class="text-muted small">to</span>
                <input type="date" name="to" id="ldDateTo" class="form-control form-control-sm" value="<?= htmlspecialchars($leadDateFilter['to']) ?>" placeholder="To">
                <button type="submit" class="btn btn-primary btn-sm px-2"><i class="bi bi-funnel-fill me-1"></i>Apply</button>
            </div>
            <?php if ($leadDateFilter['range'] !== 'this_month'): ?>
                <a href="<?= url('modules/leads/leads_dashboard.php') ?>" class="btn btn-outline-secondary btn-sm" title="Reset to This Month" onclick="try{localStorage.removeItem('callnow_leads_date_filter');}catch(e){}">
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

<!-- Welcome / Scope Strip -->
<div class="welcome-strip mb-4">
    <div class="d-flex align-items-center gap-3">
        <div class="welcome-icon-box">
            <i class="bi bi-person-badge"></i>
        </div>
        <div>
            <h2 class="welcome-strip-title mb-1">Hello, <?= htmlspecialchars($userName) ?></h2>
            <p class="welcome-strip-desc text-secondary mb-0">Access Scope: <span class="badge bg-secondary"><?= htmlspecialchars(USER_ROLE) ?></span> &bull; <strong class="text-dark"><?= number_format($totalLeads) ?></strong> customer leads in your assigned portfolio.</p>
        </div>
    </div>
    <form method="get" action="<?= url('modules/leads/lead_list.php') ?>" class="d-flex align-items-center gap-2 m-0">
        <div class="input-group input-group-sm" style="width: 280px;">
            <span class="input-group-text bg-white border-end-0 text-muted"><i class="bi bi-search"></i></span>
            <input type="text" name="q" class="form-control form-control-sm border-start-0" placeholder="Search lead name, phone...">
        </div>
        <button type="submit" class="btn btn-primary btn-sm px-3">Search</button>
    </form>
</div>

<!-- KPI Summary Cards -->
<div class="row g-3 mb-4">
    <div class="col-xl col-lg-4 col-md-6 col-sm-6">
        <div class="metric-card metric-primary">
            <div class="metric-card-icon purple"><i class="bi bi-people-fill"></i></div>
            <div class="metric-card-body">
                <div class="metric-card-label">Total Leads</div>
                <div class="metric-card-value"><?= number_format($totalLeads) ?></div>
                <div class="metric-card-sub"><span class="badge bg-primary-subtle text-primary border me-1">+<?= number_format($todayNew) ?></span> created today</div>
            </div>
        </div>
    </div>
    <div class="col-xl col-lg-4 col-md-6 col-sm-6">
        <div class="metric-card metric-info">
            <div class="metric-card-icon info"><i class="bi bi-kanban"></i></div>
            <div class="metric-card-body">
                <div class="metric-card-label">Active Pipeline</div>
                <div class="metric-card-value"><?= number_format($activePipeline) ?></div>
                <div class="metric-card-sub"><span class="fw-semibold text-dark"><?= round(($activePipeline / max(1, $totalLeads)) * 100, 0) ?>%</span> active ratio</div>
            </div>
        </div>
    </div>
    <div class="col-xl col-lg-4 col-md-6 col-sm-6">
        <div class="metric-card <?= $todayFollowups > 0 ? 'metric-warning' : 'metric-neutral' ?>">
            <div class="metric-card-icon <?= $todayFollowups > 0 ? 'warning' : 'neutral' ?>"><i class="bi bi-clock-history"></i></div>
            <div class="metric-card-body">
                <div class="metric-card-label">Today's Follow-ups</div>
                <div class="metric-card-value"><?= number_format($todayFollowups) ?></div>
                <div class="metric-card-sub"><?= $todayFollowups > 0 ? '<span class="text-warning-emphasis fw-semibold">Action required today</span>' : 'All clear' ?></div>
            </div>
        </div>
    </div>
    <div class="col-xl col-lg-4 col-md-6 col-sm-6">
        <div class="metric-card metric-warning">
            <div class="metric-card-icon warning"><i class="bi bi-bank"></i></div>
            <div class="metric-card-body">
                <div class="metric-card-label">Monthly Logins</div>
                <div class="metric-card-value"><?= number_format($thisMonthLogins) ?></div>
                <div class="metric-card-sub">Bank submissions this month</div>
            </div>
        </div>
    </div>
    <div class="col-xl col-lg-4 col-md-6 col-sm-6">
        <div class="metric-card metric-success">
            <div class="metric-card-icon success"><i class="bi bi-check2-circle"></i></div>
            <div class="metric-card-body">
                <div class="metric-card-label">Conversion Rate</div>
                <div class="metric-card-value"><?= number_format($conversionRate, 1) ?>%</div>
                <div class="metric-card-sub"><span class="text-success fw-semibold"><?= number_format($statusCounts['DISBURSED']) ?></span> disbursed</div>
            </div>
        </div>
    </div>
</div>

<!-- Period-over-Period Comparison Card (Dark Theme) -->
<div class="card mb-4 border-0" style="background:#0F172A; border:1px solid #334155 !important;">
    <div class="card-header d-flex align-items-center justify-content-between" style="background:#0F172A !important; border-bottom:1px solid #334155 !important; color:#F8FAFC !important; padding:0.875rem 1.25rem;">
        <div class="d-flex align-items-center gap-2">
            <i class="bi bi-file-earmark-bar-graph text-primary"></i>
            <span class="fw-semibold" style="font-size:0.95rem;">Period-over-Period Comparison</span>
        </div>
        <span class="badge" style="background:#1E293B !important; color:#CBD5E1 !important; border:1px solid #334155 !important; font-size:0.75rem;">
            This Month (<?= date('M Y') ?>)
        </span>
    </div>
    <div class="card-body p-0" style="background:#0F172A !important;">
        <div class="table-responsive" style="background:#0F172A !important;">
            <table class="table table-dark mb-0" style="color:#F8FAFC !important; background:#0F172A !important;">
                <thead style="background:#1E293B !important;">
                    <tr>
                        <th class="text-start" style="color:#CBD5E1 !important; border-color:#334155 !important; font-size:0.75rem; text-transform:uppercase; font-weight:600;">Metric</th>
                        <th class="text-end" style="color:#CBD5E1 !important; border-color:#334155 !important; font-size:0.75rem; text-transform:uppercase; font-weight:600;">Current Period</th>
                        <th class="text-end" style="color:#CBD5E1 !important; border-color:#334155 !important; font-size:0.75rem; text-transform:uppercase; font-weight:600;">Previous Period</th>
                        <th class="text-end" style="color:#CBD5E1 !important; border-color:#334155 !important; font-size:0.75rem; text-transform:uppercase; font-weight:600;">Delta</th>
                        <th class="text-end" style="color:#CBD5E1 !important; border-color:#334155 !important; font-size:0.75rem; text-transform:uppercase; font-weight:600;">Growth %</th>
                    </tr>
                </thead>
                <tbody>
                    <tr style="border-bottom:1px solid #334155 !important;">
                        <td class="text-start" style="color:#F8FAFC !important; border-color:#334155 !important; font-size:0.875rem; font-weight:500; padding:0.875rem 1rem;">Total Leads</td>
                        <td class="text-end" style="color:#F8FAFC !important; border-color:#334155 !important; font-variant-numeric:tabular-nums; padding:0.875rem 1rem;"><span class="fw-bold"><?= number_format($totalLeads) ?></span></td>
                        <td class="text-end" style="color:#94A3B8 !important; border-color:#334155 !important; font-variant-numeric:tabular-nums; padding:0.875rem 1rem;"><?= number_format($prevTotalLeads) ?></td>
                        <td class="text-end" style="color:<?= $deltaTotalLeads >= 0 ? '#34D399' : '#F87171' ?> !important; border-color:#334155 !important; font-variant-numeric:tabular-nums; padding:0.875rem 1rem;"><span class="fw-bold"><?= $deltaTotalLeads >= 0 ? '+' : '' ?><?= number_format($deltaTotalLeads) ?></span></td>
                        <td class="text-end" style="color:<?= $growthTotalLeads >= 0 ? '#34D399' : '#F87171' ?> !important; border-color:#334155 !important; font-variant-numeric:tabular-nums; padding:0.875rem 1rem;"><span class="badge" style="background:<?= $growthTotalLeads >= 0 ? '#064E3B' : '#450A0A' ?> !important; color:<?= $growthTotalLeads >= 0 ? '#A7F3D0' : '#FCA5A5' ?> !important;"><?= $growthTotalLeads >= 0 ? '+' : '' ?><?= number_format($growthTotalLeads, 1) ?>%</span></td>
                    </tr>
                    <tr style="border-bottom:1px solid #334155 !important;">
                        <td class="text-start" style="color:#F8FAFC !important; border-color:#334155 !important; font-size:0.875rem; font-weight:500; padding:0.875rem 1rem;">Logins</td>
                        <td class="text-end" style="color:#F8FAFC !important; border-color:#334155 !important; font-variant-numeric:tabular-nums; padding:0.875rem 1rem;"><span class="fw-bold"><?= number_format($thisMonthLogins) ?></span></td>
                        <td class="text-end" style="color:#94A3B8 !important; border-color:#334155 !important; font-variant-numeric:tabular-nums; padding:0.875rem 1rem;"><?= number_format($prevMonthLogins) ?></td>
                        <td class="text-end" style="color:<?= $deltaLogins >= 0 ? '#34D399' : '#F87171' ?> !important; border-color:#334155 !important; font-variant-numeric:tabular-nums; padding:0.875rem 1rem;"><span class="fw-bold"><?= $deltaLogins >= 0 ? '+' : '' ?><?= number_format($deltaLogins) ?></span></td>
                        <td class="text-end" style="color:<?= $growthLogins >= 0 ? '#34D399' : '#F87171' ?> !important; border-color:#334155 !important; font-variant-numeric:tabular-nums; padding:0.875rem 1rem;"><span class="badge" style="background:<?= $growthLogins >= 0 ? '#064E3B' : '#450A0A' ?> !important; color:<?= $growthLogins >= 0 ? '#A7F3D0' : '#FCA5A5' ?> !important;"><?= $growthLogins >= 0 ? '+' : '' ?><?= number_format($growthLogins, 1) ?>%</span></td>
                    </tr>
                    <tr style="border-bottom:1px solid #334155 !important;">
                        <td class="text-start" style="color:#F8FAFC !important; border-color:#334155 !important; font-size:0.875rem; font-weight:500; padding:0.875rem 1rem;">Sanctioned</td>
                        <td class="text-end" style="color:#F8FAFC !important; border-color:#334155 !important; font-variant-numeric:tabular-nums; padding:0.875rem 1rem;"><span class="fw-bold"><?= number_format($statusCounts['SANCTIONED']) ?></span></td>
                        <td class="text-end" style="color:#94A3B8 !important; border-color:#334155 !important; font-variant-numeric:tabular-nums; padding:0.875rem 1rem;"><?= number_format($prevSanctioned) ?></td>
                        <td class="text-end" style="color:<?= $deltaSanctioned >= 0 ? '#34D399' : '#F87171' ?> !important; border-color:#334155 !important; font-variant-numeric:tabular-nums; padding:0.875rem 1rem;"><span class="fw-bold"><?= $deltaSanctioned >= 0 ? '+' : '' ?><?= number_format($deltaSanctioned) ?></span></td>
                        <td class="text-end" style="color:<?= $growthSanctioned >= 0 ? '#34D399' : '#F87171' ?> !important; border-color:#334155 !important; font-variant-numeric:tabular-nums; padding:0.875rem 1rem;"><span class="badge" style="background:<?= $growthSanctioned >= 0 ? '#064E3B' : '#450A0A' ?> !important; color:<?= $growthSanctioned >= 0 ? '#A7F3D0' : '#FCA5A5' ?> !important;"><?= $growthSanctioned >= 0 ? '+' : '' ?><?= number_format($growthSanctioned, 1) ?>%</span></td>
                    </tr>
                    <tr style="border-bottom:1px solid #334155 !important;">
                        <td class="text-start" style="color:#F8FAFC !important; border-color:#334155 !important; font-size:0.875rem; font-weight:500; padding:0.875rem 1rem;">Disbursed Count</td>
                        <td class="text-end" style="color:#F8FAFC !important; border-color:#334155 !important; font-variant-numeric:tabular-nums; padding:0.875rem 1rem;"><span class="fw-bold"><?= number_format($statusCounts['DISBURSED']) ?></span></td>
                        <td class="text-end" style="color:#94A3B8 !important; border-color:#334155 !important; font-variant-numeric:tabular-nums; padding:0.875rem 1rem;"><?= number_format($prevDisbursed) ?></td>
                        <td class="text-end" style="color:<?= $deltaDisbursed >= 0 ? '#34D399' : '#F87171' ?> !important; border-color:#334155 !important; font-variant-numeric:tabular-nums; padding:0.875rem 1rem;"><span class="fw-bold"><?= $deltaDisbursed >= 0 ? '+' : '' ?><?= number_format($deltaDisbursed) ?></span></td>
                        <td class="text-end" style="color:<?= $growthDisbursed >= 0 ? '#34D399' : '#F87171' ?> !important; border-color:#334155 !important; font-variant-numeric:tabular-nums; padding:0.875rem 1rem;"><span class="badge" style="background:<?= $growthDisbursed >= 0 ? '#064E3B' : '#450A0A' ?> !important; color:<?= $growthDisbursed >= 0 ? '#A7F3D0' : '#FCA5A5' ?> !important;"><?= $growthDisbursed >= 0 ? '+' : '' ?><?= number_format($growthDisbursed, 1) ?>%</span></td>
                    </tr>
                    <tr style="border-bottom:1px solid #334155 !important;">
                        <td class="text-start" style="color:#F8FAFC !important; border-color:#334155 !important; font-size:0.875rem; font-weight:500; padding:0.875rem 1rem;">Disbursed Volume ₹</td>
                        <td class="text-end" style="color:#F8FAFC !important; border-color:#334155 !important; font-variant-numeric:tabular-nums; padding:0.875rem 1rem;"><span class="fw-bold">₹<?= number_format($statusCounts['DISBURSED']) ?></span></td>
                        <td class="text-end" style="color:#94A3B8 !important; border-color:#334155 !important; font-variant-numeric:tabular-nums; padding:0.875rem 1rem;">₹<?= number_format($prevDisbursed) ?></td>
                        <td class="text-end" style="color:<?= $deltaDisbursed >= 0 ? '#34D399' : '#F87171' ?> !important; border-color:#334155 !important; font-variant-numeric:tabular-nums; padding:0.875rem 1rem;"><span class="fw-bold"><?= $deltaDisbursed >= 0 ? '+' : '' ?><?= number_format($deltaDisbursed) ?></span></td>
                        <td class="text-end" style="color:<?= $growthDisbursed >= 0 ? '#34D399' : '#F87171' ?> !important; border-color:#334155 !important; font-variant-numeric:tabular-nums; padding:0.875rem 1rem;"><span class="badge" style="background:<?= $growthDisbursed >= 0 ? '#064E3B' : '#450A0A' ?> !important; color:<?= $growthDisbursed >= 0 ? '#A7F3D0' : '#FCA5A5' ?> !important;"><?= $growthDisbursed >= 0 ? '+' : '' ?><?= number_format($growthDisbursed, 1) ?>%</span></td>
                    </tr>
                    <tr style="border-bottom:1px solid #334155 !important;">
                        <td class="text-start" style="color:#F8FAFC !important; border-color:#334155 !important; font-size:0.875rem; font-weight:500; padding:0.875rem 1rem;">Rejected</td>
                        <td class="text-end" style="color:#F8FAFC !important; border-color:#334155 !important; font-variant-numeric:tabular-nums; padding:0.875rem 1rem;"><span class="fw-bold"><?= number_format($statusCounts['REJECT']) ?></span></td>
                        <td class="text-end" style="color:#94A3B8 !important; border-color:#334155 !important; font-variant-numeric:tabular-nums; padding:0.875rem 1rem;"><?= number_format($prevRejected) ?></td>
                        <td class="text-end" style="color:<?= $deltaRejected >= 0 ? '#34D399' : '#F87171' ?> !important; border-color:#334155 !important; font-variant-numeric:tabular-nums; padding:0.875rem 1rem;"><span class="fw-bold"><?= $deltaRejected >= 0 ? '+' : '' ?><?= number_format($deltaRejected) ?></span></td>
                        <td class="text-end" style="color:<?= $growthRejected >= 0 ? '#34D399' : '#F87171' ?> !important; border-color:#334155 !important; font-variant-numeric:tabular-nums; padding:0.875rem 1rem;"><span class="badge" style="background:<?= $growthRejected >= 0 ? '#064E3B' : '#450A0A' ?> !important; color:<?= $growthRejected >= 0 ? '#A7F3D0' : '#FCA5A5' ?> !important;"><?= $growthRejected >= 0 ? '+' : '' ?><?= number_format($growthRejected, 1) ?>%</span></td>
                    </tr>
                </tbody>
            </table>
        </div>
    </div>
</div>

<!-- Pipeline Progression Funnel -->
<div class="card mb-4">
    <div class="card-header">
        <span><i class="bi bi-funnel text-primary me-2"></i>Pipeline Stage Progression</span>
        <a href="<?= url('modules/leads/lead_pipeline.php') ?>" class="btn btn-sm btn-ghost">Full Kanban Board <i class="bi bi-arrow-right ms-1"></i></a>
    </div>
    <div class="card-body p-3">
        <div class="row g-2 align-items-center">
            <?php foreach ($pipelineSteps as $step): ?>
                <?php
                $cnt = $statusCounts[$step['key']] ?? 0;
                $pct = $pipelineMax > 0 ? round(($cnt / $pipelineMax) * 100) : 0;
                ?>
                <div class="col-6 col-sm-4 col-md-3 col-xl-2">
                    <div class="p-2 border rounded bg-subtle text-center">
                        <div class="text-muted text-uppercase mb-1" style="font-size:0.625rem; font-weight:600;">
                            <i class="bi <?= $step['icon'] ?> me-1" style="color:<?= $step['color'] ?>"></i>
                            <?= htmlspecialchars($step['label']) ?>
                        </div>
                        <div class="fs-5 fw-bold text-dark"><?= number_format($cnt) ?></div>
                        <div class="progress mt-2" style="height: 4px;">
                            <div class="progress-bar" style="width:<?= max(10, $pct) ?>%; background-color:<?= $step['color'] ?>;"></div>
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    </div>
</div>

<!-- Bank Login & Rework Breakdown -->
<div class="card mb-4">
    <div class="card-header">
        <span><i class="bi bi-shield-check text-primary me-2"></i>Bank Underwriting & Rework Status</span>
        <a href="<?= url('modules/leads/lead_list.php') ?>?rework=yes" class="btn btn-sm btn-ghost">View Rework Queue</a>
    </div>
    <div class="card-body p-3">
        <div class="row g-3">
            <div class="col-sm-4 col-md-2">
                <div class="p-2 border rounded bg-subtle text-center">
                    <div class="text-muted text-uppercase small fw-semibold">Rework Pending</div>
                    <div class="fs-4 fw-bold text-danger"><?= number_format($reworkAll) ?></div>
                </div>
            </div>
            <div class="col-sm-4 col-md-2">
                <div class="p-2 border rounded bg-subtle text-center">
                    <div class="text-muted text-uppercase small fw-semibold">Internal Rework</div>
                    <div class="fs-4 fw-bold text-warning"><?= number_format($reworkInternal) ?></div>
                </div>
            </div>
            <div class="col-sm-4 col-md-2">
                <div class="p-2 border rounded bg-subtle text-center">
                    <div class="text-muted text-uppercase small fw-semibold">Bank Rework</div>
                    <div class="fs-4 fw-bold text-purple"><?= number_format($reworkBank) ?></div>
                </div>
            </div>
            <div class="col-sm-4 col-md-2">
                <div class="p-2 border rounded bg-subtle text-center">
                    <div class="text-muted text-uppercase small fw-semibold">Login Success</div>
                    <div class="fs-4 fw-bold text-success"><?= number_format($loginSuccess) ?></div>
                </div>
            </div>
            <div class="col-sm-4 col-md-2">
                <div class="p-2 border rounded bg-subtle text-center">
                    <div class="text-muted text-uppercase small fw-semibold">Login Pending</div>
                    <div class="fs-4 fw-bold text-primary"><?= number_format($loginPending) ?></div>
                </div>
            </div>
            <div class="col-sm-4 col-md-2">
                <div class="p-2 border rounded bg-subtle text-center">
                    <div class="text-muted text-uppercase small fw-semibold">Login Rejected</div>
                    <div class="fs-4 fw-bold text-danger"><?= number_format($loginRejected) ?></div>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Two-Column Operational Activity Lists -->
<div class="row g-3">
    <!-- Today's Follow-ups -->
    <div class="col-lg-6">
        <div class="card h-100 mb-0">
            <div class="card-header">
                <span><i class="bi bi-clock-history text-primary me-2"></i>Today's Scheduled Follow-ups</span>
                <a href="<?= url('modules/leads/lead_list.php') ?>?followup=today" class="btn btn-sm btn-ghost">View All</a>
            </div>
            <div class="card-body p-0" id="todayFollowupsList">
                <div class="p-4 text-center text-muted">
                    <div class="spinner-border spinner-border-sm text-primary me-2"></div> Loading scheduled follow-ups...
                </div>
            </div>
        </div>
    </div>

    <!-- Recent Leads -->
    <div class="col-lg-6">
        <div class="card h-100 mb-0">
            <div class="card-header">
                <span><i class="bi bi-person-lines-fill text-primary me-2"></i>Recent Leads Activity</span>
                <a href="<?= url('modules/leads/lead_list.php') ?>" class="btn btn-sm btn-ghost">View Register</a>
            </div>
            <div class="card-body p-0" id="recentLeadsList">
                <div class="p-4 text-center text-muted">
                    <div class="spinner-border spinner-border-sm text-primary me-2"></div> Loading recent leads...
                </div>
            </div>
        </div>
    </div>
</div>

<script>
const APP_BASE_URL = '<?= defined('APP_BASE') ? APP_BASE : '' ?>';
const CSRF_TOKEN = '<?= $_SESSION['csrf_token'] ?? '' ?>';
const LEAD_VIEW_URL = '<?= url('modules/leads/lead_view.php') ?>';
const LEAD_PIPELINE_URL = '<?= url('modules/leads/lead_pipeline.php') ?>';
const CAN_VIEW_FULL_PHONE = <?= canViewFullPhone() ? 'true' : 'false' ?>;

function escapeHtml(s) {
    return String(s ?? '').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;').replace(/'/g,'&#039;');
}

function leadStatusBadgeClass(status) {
    const cls = {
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
    return cls[String(status || '').toUpperCase()] || 'bg-secondary';
}

function resolveCardStage(l) {
    return l.login_case_status || l.lead_stage_new || l.status || l.lead_status_new || 'NEW';
}

function renderTodayFollowups(data) {
    const container = document.getElementById('todayFollowupsList');
    if (!data || !data.length) {
        container.innerHTML = '<div class="empty-state p-4 text-center text-muted"><i class="bi bi-check2-all fs-4 d-block mb-1"></i>No pending follow-ups for today.</div>';
        return;
    }
    container.innerHTML = '<div class="list-group list-group-flush">' + data.map(function(l) {
        var timeStr = l.next_followup_at ? new Date(l.next_followup_at).toLocaleString('en-GB', {day:'2-digit',month:'short',year:'numeric',hour:'2-digit',minute:'2-digit'}) : 'No time set';
        var stage = resolveCardStage(l);
        return '<div class="list-group-item px-3 py-2 border-bottom">'
            + '<div class="d-flex justify-content-between align-items-start gap-2">'
            + '<div>'
            + '<a href="' + LEAD_VIEW_URL + '?id=' + l.lead_id + '" class="fw-semibold text-dark small text-decoration-none">' + escapeHtml(l.customer_name) + '</a>'
            + '<div class="text-muted small" style="font-size:0.6875rem;">' + escapeHtml(l.assigned_name) + ' &bull; ' + timeStr + '</div>'
            + '</div>'
            + '<span class="badge ' + leadStatusBadgeClass(stage) + '">' + (Number(l.is_locked_final) === 1 ? '<i class="bi bi-lock-fill me-1"></i>' : '') + escapeHtml(stage) + '</span>'
            + '</div>'
            + '<div class="d-flex align-items-center justify-content-between mt-1">'
            + (window.canViewFullPhone || !l.mobile ? '<a href="tel:' + escapeHtml(l.mobile) + '" class="badge bg-secondary text-decoration-none"><i class="bi bi-telephone me-1"></i>' + escapeHtml(l.mobile || '—') + '</a>' : '<span class="phone-masked badge bg-secondary text-decoration-none" style="cursor:pointer;" data-record-id="' + l.lead_id + '" data-source="LEADS" data-table="" title="Click to reveal number">' + (l.mobile ? '••••••' + String(l.mobile).slice(-4) : '—') + '</span> <button type="button" class="btn btn-sm btn-outline-secondary phone-reveal-btn ms-1" data-record-id="' + l.lead_id + '" data-source="LEADS" data-table="" title="Reveal number"><i class="bi bi-eye"></i></button>')
            + '<a href="' + LEAD_VIEW_URL + '?id=' + l.lead_id + '" class="btn btn-sm btn-primary py-0 px-2" style="font-size:0.75rem;"><i class="bi bi-pencil-square me-1"></i>Open</a>'
            + '</div>'
            + '</div>';
    }).join('') + '</div>';
}

function renderRecentLeads(data) {
    var container = document.getElementById('recentLeadsList');
    if (!data || !data.length) {
        container.innerHTML = '<div class="empty-state p-4 text-center text-muted"><i class="bi bi-inbox fs-4 d-block mb-1"></i>No recent leads found.</div>';
        return;
    }
    container.innerHTML = '<div class="list-group list-group-flush">' + data.map(function(l) {
        var stage = resolveCardStage(l);
        return '<div class="list-group-item px-3 py-2 border-bottom">'
            + '<div class="d-flex justify-content-between align-items-start gap-2">'
            + '<div>'
            + '<a href="' + LEAD_VIEW_URL + '?id=' + l.lead_id + '" class="fw-semibold text-dark small text-decoration-none">' + escapeHtml(l.customer_name) + '</a>'
            + '<div class="text-muted small" style="font-size:0.6875rem;">' + escapeHtml(l.company_name || 'Individual') + ' &bull; ' + escapeHtml(l.assigned_name) + '</div>'
            + '</div>'
            + '<span class="badge ' + leadStatusBadgeClass(stage) + '">' + (Number(l.is_locked_final) === 1 ? '<i class="bi bi-lock-fill me-1"></i>' : '') + escapeHtml(stage) + '</span>'
            + '</div>'
            + '<div class="d-flex align-items-center justify-content-between mt-1">'
            + (CAN_VIEW_FULL_PHONE || !l.mobile ? '<a href="tel:' + escapeHtml(l.mobile) + '" class="badge bg-secondary text-decoration-none"><i class="bi bi-telephone me-1"></i>' + escapeHtml(l.mobile || '—') + '</a>' : '<span class="phone-masked badge bg-secondary text-decoration-none" style="cursor:pointer;" data-record-id="' + l.lead_id + '" data-source="LEADS" data-table="" title="Click to reveal number">' + (l.mobile ? '••••••' + String(l.mobile).slice(-4) : '—') + '</span> <button type="button" class="btn btn-sm btn-outline-secondary phone-reveal-btn ms-1" data-record-id="' + l.lead_id + '" data-source="LEADS" data-table="" title="Reveal number"><i class="bi bi-eye"></i></button>')
            + '<div class="d-flex gap-1">'
            + '<a href="' + LEAD_VIEW_URL + '?id=' + l.lead_id + '" class="btn btn-sm btn-secondary py-0 px-2" style="font-size:0.75rem;">Manage</a>'
            + '<a href="' + LEAD_PIPELINE_URL + '#lead-' + l.lead_id + '" class="btn btn-sm btn-ghost py-0 px-2" style="font-size:0.75rem;"><i class="bi bi-kanban"></i></a>'
            + '</div>'
            + '</div>'
            + '</div>';
    }).join('') + '</div>';
}

async function loadDashboardLists() {
    const base = APP_BASE_URL + '/modules/leads/php_scripts/';
    try {
        const [todayRes, recentRes] = await Promise.all([
            fetch(base + 'lead_cards_data.php', { method: 'POST', headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body: new URLSearchParams({ csrf_token: CSRF_TOKEN, quickStatus: 'PIPELINE', followupMonth: 'current', perPage: '6', page: '1' }) }),
            fetch(base + 'lead_cards_data.php', { method: 'POST', headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body: new URLSearchParams({ csrf_token: CSRF_TOKEN, perPage: '5', page: '1' }) })
        ]);
        const today = await todayRes.json();
        const recent = await recentRes.json();
        renderTodayFollowups(today.cards || []);
        renderRecentLeads(recent.cards || []);
    } catch (e) {
        document.getElementById('todayFollowupsList').innerHTML = '<div class="p-3 text-center text-danger small"><i class="bi bi-exclamation-triangle me-1"></i>Failed to load follow-ups</div>';
        document.getElementById('recentLeadsList').innerHTML = '<div class="p-3 text-center text-danger small"><i class="bi bi-exclamation-triangle me-1"></i>Failed to load leads</div>';
    }
}

document.addEventListener('DOMContentLoaded', function() {
    loadDashboardLists();

    var dateRangeSelect = document.getElementById('ldDateRangeSelect');
    var customDateWrap = document.getElementById('ldCustomDateWrap');
    var ldDateFilterForm = document.getElementById('ldDateFilterForm');
    var STORAGE_KEY = 'callnow_leads_date_filter';

    function saveFilterToStorage(range, from, to) {
        try {
            localStorage.setItem(STORAGE_KEY, JSON.stringify({ range: range, from: from, to: to }));
        } catch (e) {}
    }

    function loadFilterFromStorage() {
        try {
            var raw = localStorage.getItem(STORAGE_KEY);
            return raw ? JSON.parse(raw) : null;
        } catch (e) {
            return null;
        }
    }

    function hasUrlParam(param) {
        var urlParams = new URLSearchParams(window.location.search);
        return urlParams.has(param);
    }

    if (dateRangeSelect) {
        // Restore saved filter on load when no URL param is present
        if (!hasUrlParam('range')) {
            var saved = loadFilterFromStorage();
            if (saved && saved.range) {
                dateRangeSelect.value = saved.range;
                if (saved.range === 'custom') {
                    if (customDateWrap) {
                        customDateWrap.classList.remove('d-none');
                        customDateWrap.classList.add('d-flex');
                    }
                    var fromInput = document.getElementById('ldDateFrom');
                    var toInput = document.getElementById('ldDateTo');
                    if (fromInput && saved.from) fromInput.value = saved.from;
                    if (toInput && saved.to) toInput.value = saved.to;
                } else {
                    if (customDateWrap) {
                        customDateWrap.classList.add('d-none');
                        customDateWrap.classList.remove('d-flex');
                    }
                    ldDateFilterForm.submit();
                }
            }
        }

        dateRangeSelect.addEventListener('change', function() {
            var fromInput = document.getElementById('ldDateFrom');
            var toInput = document.getElementById('ldDateTo');
            saveFilterToStorage(this.value, fromInput ? fromInput.value : '', toInput ? toInput.value : '');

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

        // Save filter on form submit (custom date Apply button)
        ldDateFilterForm.addEventListener('submit', function() {
            var fromInput = document.getElementById('ldDateFrom');
            var toInput = document.getElementById('ldDateTo');
            saveFilterToStorage(dateRangeSelect.value, fromInput ? fromInput.value : '', toInput ? toInput.value : '');
        });
    }
});

// Phone reveal click handler for leads dashboard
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
            btn.closest('.list-group-item').find('.phone-masked').replaceWith('<a href="tel:' + resp.mobile + '" class="badge bg-secondary text-decoration-none"><i class="bi bi-telephone me-1"></i>' + resp.mobile + '</a>');
            btn.remove();
        } else {
            var errMsg = 'Cannot reveal number: ' + (resp.error || 'Access denied');
            if (typeof window.crmShowToast === 'function') { window.crmShowToast(errMsg, false); } else { alert(errMsg); }
        }
    }, 'json').fail(function () {
        btn.prop('disabled', false).find('i').toggleClass('bi-hourglass-top bi-eye');
        var failMsg = 'Server error while revealing number.';
        if (typeof window.crmShowToast === 'function') { window.crmShowToast(failMsg, false); } else { alert(failMsg); }
    });
});
</script>

<?php include __DIR__ . '/../../php_scripts/footer.php'; ?>
