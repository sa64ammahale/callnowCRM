<?php
require_once __DIR__ . '/../../php_scripts/auth.php';
require_once __DIR__ . '/lead_common.php';

ensureLeadModuleSchema($link);
mysqli_set_charset($link, 'utf8mb4');

$canViewSalesBoard = can('view_sales_leads');
$canViewLoginBoard = can('view_login_sheet');
$defaultBoard = (function_exists('isBackOffice') && isBackOffice())
    ? 'login'
    : ((!$canViewSalesBoard && $canViewLoginBoard) ? 'login' : 'sales');
$board = strtolower(trim((string)($_GET['board'] ?? $defaultBoard)));
if (!in_array($board, ['sales', 'login'], true)) {
    $board = $defaultBoard;
}

if ($board === 'login') {
    requireAnyPermission(['view_login_sheet', 'manage_leads']);
} else {
    requireAnyPermission(['view_sales_leads', 'manage_leads']);
}

$canMoveStage = canMoveLeadStage() || ($board === 'login' && function_exists('isBackOffice') && isBackOffice());
$canOverrideFinal = canChangeFinalLeadStatus();

if ($board === 'login') {
    $statusMeta = loginCaseStatusMeta();
    $pipelineOrder = loginCaseStatusOptions();
    $stageColors = [
        'LOGIN_QUEUE' => ['bg' => '#4F6BFF', 'soft' => '#EEF2FF', 'border' => '#C7D2FE', 'accent' => '#4F6BFF'],
        'REWORK' => ['bg' => '#EF4444', 'soft' => '#FEF2F2', 'border' => '#FECACA', 'accent' => '#EF4444'],
        'LOGIN' => ['bg' => '#F59E0B', 'soft' => '#FFFBEB', 'border' => '#FDE68A', 'accent' => '#F59E0B'],
        'HOLD' => ['bg' => '#D97706', 'soft' => '#FFFBEB', 'border' => '#FDE68A', 'accent' => '#D97706'],
        'PENDING' => ['bg' => '#0EA5E9', 'soft' => '#F0F9FF', 'border' => '#BAE6FD', 'accent' => '#0EA5E9'],
        'BANK_UNDERWRITING' => ['bg' => '#8B5CF6', 'soft' => '#F5F3FF', 'border' => '#DDD6FE', 'accent' => '#8B5CF6'],
        'SANCTIONED' => ['bg' => '#10B981', 'soft' => '#ECFDF5', 'border' => '#A7F3D0', 'accent' => '#10B981'],
        'DISBURSED' => ['bg' => '#059669', 'soft' => '#ECFDF5', 'border' => '#6EE7B7', 'accent' => '#059669'],
        'REJECT' => ['bg' => '#F43F5E', 'soft' => '#FFF1F2', 'border' => '#FECDD3', 'accent' => '#F43F5E'],
    ];
    $emptyIcons = [
        'LOGIN_QUEUE' => 'bi-inbox',
        'REWORK' => 'bi-arrow-counterclockwise',
        'LOGIN' => 'bi-box-arrow-in-right',
        'HOLD' => 'bi-pause-circle',
        'PENDING' => 'bi-hourglass-split',
        'BANK_UNDERWRITING' => 'bi-bank',
        'SANCTIONED' => 'bi-shield-check',
        'DISBURSED' => 'bi-cash-stack',
        'REJECT' => 'bi-clipboard-x',
    ];
} else {
    $statusMeta = leadSalesStageMeta();
    $pipelineOrder = leadSalesStageOptions();
    $stageColors = [
        'NEW' => ['bg' => '#713BFF', 'soft' => '#F5F3FF', 'border' => '#DDD6FE', 'accent' => '#713BFF'],
        'FOLLOWUP' => ['bg' => '#0EA5E9', 'soft' => '#F0F9FF', 'border' => '#BAE6FD', 'accent' => '#0EA5E9'],
        'DOC_PICKUP' => ['bg' => '#F59E0B', 'soft' => '#FFFBEB', 'border' => '#FDE68A', 'accent' => '#F59E0B'],
        'REJECT' => ['bg' => '#F43F5E', 'soft' => '#FFF1F2', 'border' => '#FECDD3', 'accent' => '#F43F5E'],
    ];
    $emptyIcons = [
        'NEW' => 'bi-person-badge',
        'FOLLOWUP' => 'bi-arrow-repeat',
        'DOC_PICKUP' => 'bi-file-earmark-check',
        'REJECT' => 'bi-clipboard-x',
    ];
}

if (function_exists('getLeadConfiguredStages')) {
    $configuredStages = getLeadConfiguredStages($link, $board, true);
    if (!empty($configuredStages)) {
        $pipelineOrder = [];
        foreach ($configuredStages as $stRow) {
            $sk = strtoupper(trim((string)($stRow['stage_key'] ?? '')));
            if ($sk === '') {
                continue;
            }
            $pipelineOrder[] = $sk;
            $hex = trim((string)($stRow['color_hex'] ?? ''));
            if ($hex !== '') {
                $stageColors[$sk] = [
                    'bg' => $hex,
                    'soft' => $stageColors[$sk]['soft'] ?? '#F8FAFC',
                    'border' => $stageColors[$sk]['border'] ?? '#E2E8F0',
                    'accent' => $hex,
                ];
            }
            $ico = trim((string)($stRow['icon'] ?? ''));
            if ($ico !== '') {
                $emptyIcons[$sk] = $ico;
            }
        }
    }
}

$baseFilterQuery = buildLeadPipelineFilterQuery($link, $board, $_GET);
$leadDateFilter = $baseFilterQuery['dateFilter'];
$activeFilters = $baseFilterQuery['filters'];

$viewParams = array_filter([
    'range' => $activeFilters['range'] !== 'this_month' ? $activeFilters['range'] : null,
    'from' => $activeFilters['from'] ?: null,
    'to' => $activeFilters['to'] ?: null,
    'bank' => $activeFilters['bank'] ?: null,
    'status' => $activeFilters['status'] ?: null,
    'officer_id' => $activeFilters['officer_id'] > 0 ? $activeFilters['officer_id'] : null,
    'team_id' => $activeFilters['team_id'] > 0 ? $activeFilters['team_id'] : null,
    'loan_type' => $activeFilters['loan_type'] ?: null,
    'q' => $activeFilters['q'] ?: null,
], static fn ($v) => $v !== null && $v !== '');
$viewQs = !empty($viewParams) ? ('?' . http_build_query($viewParams)) : '';
$salesBoardUrl = url('modules/leads/lead_pipeline.php') . '?' . http_build_query(array_merge(['board' => 'sales'], $viewParams));
$loginBoardUrl = url('modules/leads/lead_pipeline.php') . '?' . http_build_query(array_merge(['board' => 'login'], $viewParams));
$sheetTargetPath = $board === 'sales' ? 'modules/leads/sales_leads.php' : 'modules/leads/lead_sheet.php';
$sheetLabel = $board === 'sales' ? 'Sales Sheet' : 'Login Sheet';
$sheetUrl = url($sheetTargetPath) . $viewQs;
$pipelineUrl = url('modules/leads/lead_pipeline.php') . '?' . http_build_query(array_merge(['board' => $board], $viewParams));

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

$groupExpr = $board === 'login'
    ? "UPPER(l.login_case_status)"
    : "UPPER(COALESCE(NULLIF(l.lead_stage_new, ''), 'NEW'))";
$countSql = "SELECT {$groupExpr} AS st, COUNT(*) AS cnt {$baseFilterQuery['joins']} {$baseFilterQuery['where']} GROUP BY st";
$stmtCnt = mysqli_prepare($link, $countSql);
$rawCounts = [];
if ($stmtCnt) {
    if ($baseFilterQuery['types'] !== '' && !empty($baseFilterQuery['values'])) {
        mysqli_stmt_bind_param($stmtCnt, $baseFilterQuery['types'], ...$baseFilterQuery['values']);
    }
    mysqli_stmt_execute($stmtCnt);
    $cntRes = mysqli_stmt_get_result($stmtCnt);
    if ($cntRes) {
        while ($cr = mysqli_fetch_assoc($cntRes)) {
            $rawCounts[strtoupper((string)$cr['st'])] = (int)$cr['cnt'];
        }
    }
    mysqli_stmt_close($stmtCnt);
}

$stageTotals = [];
$totalPipeline = 0;
$dbTotalAll = 0;
foreach ($pipelineOrder as $st) {
    $c = $rawCounts[$st] ?? 0;
    $stageTotals[$st] = $c;
    $dbTotalAll += $c;
    if ($st !== 'REJECT') {
        $totalPipeline += $c;
    }
}

$cardsPerStage = 20;
$columns = [];
$stageRemaining = [];
$initialLoadedTotal = 0;

foreach ($pipelineOrder as $st) {
    $stFq = buildLeadPipelineFilterQuery($link, $board, $_GET, $st);
    $sql = "
        SELECT
            l.lead_id, l.lead_status_new, l.lead_stage_new, l.login_case_status, l.is_locked_final,
            l.rework_reason, l.rework_count, l.login_mode, l.loan_type, l.loan_amount,
            l.loan_app_no, l.login_bank_name, l.login_date, l.net_salary, l.remarks,
            l.next_followup_at, l.created_at, l.updated_at, l.loan_tenure,
            l.salary_account, l.bank_name, l.bank_rm_name, l.bt_details, l.dsa_name,
            l.login_location, l.promo_code, l.followup_count, l.last_contacted_at,
            l.rework_flag, l.rework_stage, l.login_status,
            COALESCE(NULLIF(m.MAINDATABASE_NAME, ''), NULLIF(l.NAME, ''), CONCAT('Lead #', l.lead_id)) AS customer_name,
            COALESCE(NULLIF(m.MAINDATABASE_COMPANY, ''), NULLIF(l.COMPANY_NAME, ''), '') AS company_name,
            COALESCE(NULLIF(m.MAINDATABASE_MOBILE, ''), NULLIF(l.MOBILE, ''), 'N/A') AS mobile,
            COALESCE(u.NAME, 'Unassigned') AS assigned_name
        {$stFq['joins']}
        {$stFq['where']}
        ORDER BY l.updated_at DESC, l.lead_id DESC
        LIMIT {$cardsPerStage}
    ";
    $stmtCol = mysqli_prepare($link, $sql);
    $rows = [];
    if ($stmtCol) {
        if ($stFq['types'] !== '' && !empty($stFq['values'])) {
            mysqli_stmt_bind_param($stmtCol, $stFq['types'], ...$stFq['values']);
        }
        mysqli_stmt_execute($stmtCol);
        $result = mysqli_stmt_get_result($stmtCol);
        $rows = $result ? mysqli_fetch_all($result, MYSQLI_ASSOC) : [];
        mysqli_stmt_close($stmtCol);
    }
    $columns[$st] = $rows;
    $stageRemaining[$st] = max(0, $stageTotals[$st] - count($rows));
    $initialLoadedTotal += count($rows);
}
?>
<?php $pageTitle = 'Pipeline Board'; include __DIR__ . '/../../php_scripts/header.php'; ?>

<link rel="stylesheet" href="<?= (defined('APP_BASE') && APP_BASE !== '' ? APP_BASE . '/' : '') ?>assets/css/pipeline-premium.css?v=<?= file_exists(__DIR__ . '/../../assets/css/pipeline-premium.css') ? filemtime(__DIR__ . '/../../assets/css/pipeline-premium.css') : '1.0' ?>">
<style>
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
</style>

<!-- Breadcrumb -->
<div class="pl-breadcrumb">
    <a href="<?= url('dashboard.php') ?>">Home</a>
    <i class="bi bi-chevron-right pl-breadcrumb-divider"></i>
    <a href="<?= htmlspecialchars($sheetUrl, ENT_QUOTES, 'UTF-8') ?>">Leads</a>
    <i class="bi bi-chevron-right pl-breadcrumb-divider"></i>
    <span class="pl-breadcrumb-active">Pipeline Board</span>
</div>

<!-- Header Hero Banner -->
<div class="pl-hero-header">
    <div class="pl-header-left">
        <div class="pl-header-icon-box">
            <i class="bi bi-kanban"></i>
        </div>
        <div>
            <h1 class="pl-header-title"><?= $board === 'login' ? 'Login &amp; Case Pipeline' : 'Sales Pipeline Board' ?></h1>
            <p class="pl-header-subtitle">
                <span id="plActivePipelineCount"><?= number_format($totalPipeline) ?></span> active <?= $board === 'login' ? 'cases' : 'leads' ?> across <?= count($pipelineOrder) - 1 ?> pipeline stages
            </p>
        </div>
    </div>
    <div class="pl-header-actions">
        <a href="<?= htmlspecialchars($sheetUrl, ENT_QUOTES, 'UTF-8') ?>" id="plSheetToggleLink" class="pl-btn-secondary">
            <i class="bi bi-file-earmark-spreadsheet"></i>
            <span><?= htmlspecialchars($sheetLabel, ENT_QUOTES, 'UTF-8') ?></span>
        </a>
        <a href="<?= htmlspecialchars($pipelineUrl, ENT_QUOTES, 'UTF-8') ?>" class="pl-btn-secondary active" aria-current="page" style="background: rgba(255,255,255,0.28); border-color: rgba(255,255,255,0.65); font-weight: 700;">
            <i class="bi bi-kanban"></i>
            <span>Kanban Board</span>
        </a>
        <?php if (can('manage_leads')): ?>
        <a href="<?= url('modules/leads/lead_view.php') ?>" class="pl-btn-primary">
            <i class="bi bi-plus-lg"></i>
            <span>Add Lead</span>
        </a>
        <?php endif; ?>
    </div>
</div>

<!-- Two-Stage Pipeline Tabs -->
<div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
    <ul class="nav nav-pills bg-white p-1 rounded-3 shadow-sm border">
        <?php if ($canViewSalesBoard || (!$canViewSalesBoard && !$canViewLoginBoard)): ?>
        <li class="nav-item">
            <a id="plSalesTabLink" class="nav-link <?= $board === 'sales' ? 'active' : 'text-secondary' ?>" href="<?= htmlspecialchars($salesBoardUrl, ENT_QUOTES, 'UTF-8') ?>">
                <i class="bi bi-funnel me-1"></i>Sales Pipeline
            </a>
        </li>
        <?php endif; ?>
        <?php if ($canViewLoginBoard || (!$canViewSalesBoard && !$canViewLoginBoard)): ?>
        <li class="nav-item">
            <a id="plLoginTabLink" class="nav-link <?= $board === 'login' ? 'active' : 'text-secondary' ?>" href="<?= htmlspecialchars($loginBoardUrl, ENT_QUOTES, 'UTF-8') ?>">
                <i class="bi bi-bank me-1"></i>Login &amp; Case Pipeline
            </a>
        </li>
        <?php endif; ?>
    </ul>
    <div class="d-flex align-items-center gap-2">
        <span class="badge bg-purple-subtle text-primary border px-2 py-1 fs-xs">
            <i class="bi bi-clock-history me-1"></i>Window: <strong id="plWindowLabel"><?= htmlspecialchars($leadDateFilter['label'], ENT_QUOTES, 'UTF-8') ?></strong>
        </span>
    </div>
</div>

<!-- Single-Row Compact Filter Bar -->
<div class="card mb-2 shadow-sm">
    <div class="card-body ls-filter-bar">
        <div class="d-flex flex-wrap align-items-center gap-1">
            <select id="plFilterRange" class="form-select form-select-sm" title="Date Window">
                <option value="all" <?= $activeFilters['range'] === 'all' ? 'selected' : '' ?>>Date: All Time</option>
                <option value="this_month" <?= $activeFilters['range'] === 'this_month' ? 'selected' : '' ?>>This Month</option>
                <option value="today" <?= $activeFilters['range'] === 'today' ? 'selected' : '' ?>>Today</option>
                <option value="yesterday" <?= $activeFilters['range'] === 'yesterday' ? 'selected' : '' ?>>Yesterday</option>
                <option value="last7" <?= $activeFilters['range'] === 'last7' ? 'selected' : '' ?>>Last 7 Days</option>
                <option value="last30" <?= $activeFilters['range'] === 'last30' ? 'selected' : '' ?>>Last 30 Days</option>
                <option value="last_month" <?= $activeFilters['range'] === 'last_month' ? 'selected' : '' ?>>Last Month</option>
                <option value="custom" <?= $activeFilters['range'] === 'custom' ? 'selected' : '' ?>>Custom Range</option>
            </select>
            <div class="<?= $activeFilters['range'] === 'custom' ? '' : 'd-none' ?>" id="plCustomDateFromWrap">
                <input type="date" id="plFilterFrom" class="form-control form-control-sm" value="<?= htmlspecialchars($activeFilters['from'], ENT_QUOTES, 'UTF-8') ?>" title="From Date">
            </div>
            <div class="<?= $activeFilters['range'] === 'custom' ? '' : 'd-none' ?>" id="plCustomDateToWrap">
                <input type="date" id="plFilterTo" class="form-control form-control-sm" value="<?= htmlspecialchars($activeFilters['to'], ENT_QUOTES, 'UTF-8') ?>" title="To Date">
            </div>
            <select id="plFilterBank" class="form-select form-select-sm" title="Bank">
                <option value="">All Banks</option>
                <?php foreach ($bankFilterOptions as $bn): ?>
                    <option value="<?= htmlspecialchars($bn, ENT_QUOTES, 'UTF-8') ?>" <?= $activeFilters['bank'] === $bn ? 'selected' : '' ?>><?= htmlspecialchars($bn, ENT_QUOTES, 'UTF-8') ?></option>
                <?php endforeach; ?>
            </select>
            <select id="plFilterStatus" class="form-select form-select-sm" title="Status">
                <option value="">All Statuses</option>
                <?php foreach ($pipelineOrder as $st): ?>
                    <option value="<?= htmlspecialchars($st, ENT_QUOTES, 'UTF-8') ?>" <?= $activeFilters['status'] === $st ? 'selected' : '' ?>><?= htmlspecialchars($statusMeta[$st]['label'] ?? $st, ENT_QUOTES, 'UTF-8') ?></option>
                <?php endforeach; ?>
            </select>
            <select id="plFilterOfficer" class="form-select form-select-sm" title="TSA / Officer">
                <option value="0">All Officers</option>
                <?php foreach ($officerOptions as $u): ?>
                    <option value="<?= (int)$u['ID'] ?>" <?= $activeFilters['officer_id'] === (int)$u['ID'] ? 'selected' : '' ?>><?= htmlspecialchars($u['NAME'], ENT_QUOTES, 'UTF-8') ?></option>
                <?php endforeach; ?>
            </select>
            <select id="plFilterTeam" class="form-select form-select-sm" title="Team">
                <option value="0">All Teams</option>
                <?php foreach ($teamOptions as $tm): ?>
                    <option value="<?= (int)$tm['ID'] ?>" <?= $activeFilters['team_id'] === (int)$tm['ID'] ? 'selected' : '' ?>><?= htmlspecialchars($tm['TEAM_NAME'], ENT_QUOTES, 'UTF-8') ?></option>
                <?php endforeach; ?>
            </select>
            <select id="plFilterLoanType" class="form-select form-select-sm" title="Loan Type">
                <option value="">All Types</option>
                <?php foreach ($loanTypeFilterOptions as $lt): ?>
                    <option value="<?= htmlspecialchars($lt, ENT_QUOTES, 'UTF-8') ?>" <?= $activeFilters['loan_type'] === $lt ? 'selected' : '' ?>><?= htmlspecialchars($lt, ENT_QUOTES, 'UTF-8') ?></option>
                <?php endforeach; ?>
            </select>
            <div class="input-group input-group-sm ls-filter-search-wrap">
                <span class="input-group-text"><i class="bi bi-search"></i></span>
                <input type="text" id="plFilterSearch" class="form-control form-control-sm" value="<?= htmlspecialchars($activeFilters['q'], ENT_QUOTES, 'UTF-8') ?>" placeholder="Search customer, mobile, bank, app...">
            </div>
            <button type="button" id="plResetFiltersBtn" class="btn btn-outline-secondary btn-sm">
                <i class="bi bi-arrow-counterclockwise"></i> Reset
            </button>
        </div>
    </div>
</div>

<!-- Pipeline Summary Strip (8 Horizontal KPI Cards) -->
<div class="pl-summary-grid">
    <?php foreach ($pipelineOrder as $status): ?>
        <?php
        $cnt = $stageTotals[$status] ?? 0;
        $c = $stageColors[$status] ?? ['bg' => '#64748b', 'soft' => '#F8FAFC', 'border' => '#E2E8F0'];
        $meta = $statusMeta[$status] ?? ['label' => $status, 'icon' => 'bi-circle'];
        $pct = $dbTotalAll > 0 ? round(($cnt / $dbTotalAll) * 100) : 0;
        ?>
        <div class="pl-summary-card">
            <div class="pl-summary-icon-pill" style="background-color: <?= $c['soft'] ?>; color: <?= $c['bg'] ?>;">
                <i class="bi <?= htmlspecialchars($meta['icon'], ENT_QUOTES, 'UTF-8') ?>"></i>
            </div>
            <div class="pl-summary-content">
                <div class="pl-summary-label"><?= htmlspecialchars($meta['label'], ENT_QUOTES, 'UTF-8') ?></div>
                <div class="pl-summary-metric">
                    <span class="pl-summary-total stage-summary-total" data-stage="<?= htmlspecialchars($status, ENT_QUOTES, 'UTF-8') ?>"><?= number_format($cnt) ?></span>
                    <span class="pl-summary-pct stage-summary-pct" data-stage="<?= htmlspecialchars($status, ENT_QUOTES, 'UTF-8') ?>">(<?= $pct ?>%)</span>
                </div>
            </div>
        </div>
    <?php endforeach; ?>
</div>

<!-- Info & Controls Toolbar -->
<div class="pl-toolbar">
    <div class="pl-toolbar-left">
        <span class="pl-showing-text">
            Showing <span id="plVisibleCount" class="pl-showing-count"><?= number_format($initialLoadedTotal) ?></span> of <span id="plTotalAllCount" class="pl-showing-count"><?= number_format($dbTotalAll) ?></span> leads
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

<!-- Board Horizontal Scroll View -->
<div class="pl-board-scroll">
    <div class="pl-board">
        <?php foreach ($pipelineOrder as $status): ?>
            <?php
            $c = $stageColors[$status] ?? ['bg' => '#64748b', 'soft' => '#F8FAFC', 'border' => '#E2E8F0'];
            $meta = $statusMeta[$status] ?? ['label' => $status, 'description' => '', 'icon' => 'bi-circle'];
            $leads = $columns[$status] ?? [];
            $totalInStage = $stageTotals[$status] ?? 0;
            $remaining = $stageRemaining[$status] ?? 0;
            $emptyIcon = $emptyIcons[$status] ?? 'bi-inbox';
            $colHidden = ($activeFilters['status'] !== '' && $activeFilters['status'] !== $status) ? ' style="display:none;"' : '';
            ?>
            <section class="pl-col" data-status="<?= htmlspecialchars($status, ENT_QUOTES, 'UTF-8') ?>"<?= $colHidden ?>>
                <div class="pl-col-head" style="border-top-color: <?= $c['bg'] ?>;">
                    <div class="pl-col-head-top">
                        <div class="pl-col-title-wrap">
                            <span class="pl-col-icon" style="background-color: <?= $c['soft'] ?>; color: <?= $c['bg'] ?>;">
                                <i class="bi <?= htmlspecialchars($meta['icon'], ENT_QUOTES, 'UTF-8') ?>"></i>
                            </span>
                            <span class="pl-col-title"><?= htmlspecialchars($meta['label'], ENT_QUOTES, 'UTF-8') ?></span>
                        </div>
                        <span class="pl-col-count-badge pl-stage-count" data-stage="<?= htmlspecialchars($status, ENT_QUOTES, 'UTF-8') ?>" style="background-color: <?= $c['soft'] ?>; color: <?= $c['bg'] ?>; border: 1px solid <?= $c['border'] ?>;">
                            <?= number_format($totalInStage) ?>
                        </span>
                    </div>
                    <?php if (!empty($meta['description'])): ?>
                        <div class="pl-col-desc"><?= htmlspecialchars($meta['description'], ENT_QUOTES, 'UTF-8') ?></div>
                    <?php endif; ?>
                </div>

                <div class="pl-col-body" data-stage="<?= htmlspecialchars($status, ENT_QUOTES, 'UTF-8') ?>">
                    <div class="pl-cards-container">
                        <?php if (!empty($leads)): ?>
                            <?php foreach ($leads as $lead): ?>
                                <?php $cardCanMove = $canMoveStage && (!isLeadLockedFinal($lead) || $canOverrideFinal); ?>
                                <?= renderPipelineCard($lead, $status, $cardCanMove) ?>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </div>

                    <div class="pl-empty" style="<?= empty($leads) ? '' : 'display:none;' ?>">
                        <div class="pl-empty-bubble" style="background-color: <?= $c['soft'] ?>; color: <?= $c['bg'] ?>;">
                            <i class="bi <?= $emptyIcon ?>"></i>
                        </div>
                        <div class="pl-empty-text">No leads in this stage</div>
                    </div>

                    <?php if ($remaining > 0): ?>
                        <button type="button" class="btn btn-sm btn-outline-secondary w-100 pl-load-more-btn mt-2" data-stage="<?= htmlspecialchars($status, ENT_QUOTES, 'UTF-8') ?>" data-offset="<?= count($leads) ?>" data-limit="<?= $cardsPerStage ?>">
                            <i class="bi bi-chevron-double-down me-1"></i>Load More (<span class="pl-remaining-count"><?= number_format($remaining) ?></span> left)
                        </button>
                    <?php endif; ?>
                </div>
            </section>
        <?php endforeach; ?>
    </div>
</div>

<!-- Floating Toast Notification -->
<div class="toast-container position-fixed bottom-0 end-0 p-3" style="z-index: 9999;">
    <div id="plToast" class="toast align-items-center border-0 text-white shadow-lg" role="alert" aria-live="assertive" aria-atomic="true">
        <div class="d-flex">
            <div class="toast-body d-flex align-items-center gap-2">
                <i id="plToastIcon" class="bi bi-check-circle fs-5"></i>
                <span id="plToastMsg">Notification</span>
            </div>
            <button type="button" class="btn-close btn-close-white me-2 m-auto" data-bs-dismiss="toast" aria-label="Close"></button>
        </div>
    </div>
</div>

<?php include __DIR__ . '/../../php_scripts/footer.php'; ?>

<script>
document.addEventListener('DOMContentLoaded', function() {
    var csrfToken = '<?= htmlspecialchars($_SESSION['csrf_token'] ?? '', ENT_QUOTES, 'UTF-8') ?>';
    var ajaxUrl = '<?= url("modules/leads/php_scripts/lead_pipeline_ajax.php") ?>';
    var pipelineBaseUrl = '<?= url("modules/leads/lead_pipeline.php") ?>';
    var sheetBaseUrl = '<?= url($sheetTargetPath) ?>';
    var activeBoard = '<?= htmlspecialchars($board, ENT_QUOTES, 'UTF-8') ?>';
    var pipelineStages = <?= json_encode(array_values($pipelineOrder)) ?>;
    var cardsPerStage = <?= (int)$cardsPerStage ?>;
    var canMoveStage = <?= $canMoveStage ? 'true' : 'false' ?>;

    function getActiveFilters() {
        var rangeEl = document.getElementById('plFilterRange');
        var fromEl = document.getElementById('plFilterFrom');
        var toEl = document.getElementById('plFilterTo');
        var bankEl = document.getElementById('plFilterBank');
        var statusEl = document.getElementById('plFilterStatus');
        var officerEl = document.getElementById('plFilterOfficer');
        var teamEl = document.getElementById('plFilterTeam');
        var loanTypeEl = document.getElementById('plFilterLoanType');
        var searchEl = document.getElementById('plFilterSearch');
        return {
            range: rangeEl ? rangeEl.value : 'this_month',
            from: fromEl ? fromEl.value : '',
            to: toEl ? toEl.value : '',
            bank: bankEl ? bankEl.value : '',
            status: statusEl ? statusEl.value : '',
            officer_id: officerEl ? (parseInt(officerEl.value, 10) || 0) : 0,
            team_id: teamEl ? (parseInt(teamEl.value, 10) || 0) : 0,
            loan_type: loanTypeEl ? loanTypeEl.value : '',
            q: searchEl ? searchEl.value.trim() : ''
        };
    }

    function appendFiltersToFormData(formData, filters) {
        formData.append('range', filters.range || 'this_month');
        if (filters.from) formData.append('from', filters.from);
        if (filters.to) formData.append('to', filters.to);
        if (filters.bank) formData.append('bank', filters.bank);
        if (filters.status) formData.append('status', filters.status);
        if (filters.officer_id > 0) formData.append('officer_id', String(filters.officer_id));
        if (filters.team_id > 0) formData.append('team_id', String(filters.team_id));
        if (filters.loan_type) formData.append('loan_type', filters.loan_type);
        if (filters.q) formData.append('q', filters.q);
    }

    function buildFilterQueryParams(filters) {
        var params = new URLSearchParams();
        if (filters.range && filters.range !== 'this_month') params.set('range', filters.range);
        if (filters.from) params.set('from', filters.from);
        if (filters.to) params.set('to', filters.to);
        if (filters.bank) params.set('bank', filters.bank);
        if (filters.status) params.set('status', filters.status);
        if (filters.officer_id > 0) params.set('officer_id', String(filters.officer_id));
        if (filters.team_id > 0) params.set('team_id', String(filters.team_id));
        if (filters.loan_type) params.set('loan_type', filters.loan_type);
        if (filters.q) params.set('q', filters.q);
        return params;
    }

    function syncFilterLinks(filters) {
        var sharedParams = buildFilterQueryParams(filters);
        var sharedQs = sharedParams.toString();

        var sheetLink = document.getElementById('plSheetToggleLink');
        if (sheetLink) {
            sheetLink.href = sheetBaseUrl + (sharedQs ? ('?' + sharedQs) : '');
        }

        var salesTab = document.getElementById('plSalesTabLink');
        if (salesTab) {
            var sp = new URLSearchParams(sharedParams.toString());
            sp.set('board', 'sales');
            salesTab.href = pipelineBaseUrl + '?' + sp.toString();
        }

        var loginTab = document.getElementById('plLoginTabLink');
        if (loginTab) {
            var lp = new URLSearchParams(sharedParams.toString());
            lp.set('board', 'login');
            loginTab.href = pipelineBaseUrl + '?' + lp.toString();
        }

        if (window.history && window.history.replaceState) {
            var cur = new URLSearchParams(sharedParams.toString());
            cur.set('board', activeBoard);
            window.history.replaceState({}, '', pipelineBaseUrl + '?' + cur.toString());
        }
    }

    function updateBoardCountsUI(data) {
        if (!data || !data.counts) return;
        pipelineStages.forEach(function(st) {
            var cnt = Number(data.counts[st] || 0);
            var badge = document.querySelector('.pl-stage-count[data-stage="' + st + '"]');
            if (badge) badge.textContent = cnt.toLocaleString();

            var summaryTotal = document.querySelector('.stage-summary-total[data-stage="' + st + '"]');
            if (summaryTotal) summaryTotal.textContent = cnt.toLocaleString();

            var summaryPct = document.querySelector('.stage-summary-pct[data-stage="' + st + '"]');
            if (summaryPct) {
                var pct = data.total_all > 0 ? Math.round((cnt / data.total_all) * 100) : 0;
                summaryPct.textContent = '(' + pct + '%)';
            }
        });
        var activeHeader = document.getElementById('plActivePipelineCount');
        if (activeHeader && data.total_active !== undefined) {
            activeHeader.textContent = Number(data.total_active).toLocaleString();
        }
        var totalAllEl = document.getElementById('plTotalAllCount');
        if (totalAllEl && data.total_all !== undefined) {
            totalAllEl.textContent = Number(data.total_all).toLocaleString();
        }
    }

    function showToast(msg, isSuccess) {
        var toastEl = document.getElementById('plToast');
        var toastBody = document.getElementById('plToastMsg');
        var toastIcon = document.getElementById('plToastIcon');
        if (!toastEl) return;
        toastEl.className = 'toast align-items-center border-0 text-white shadow-lg ' + (isSuccess ? 'bg-success' : 'bg-danger');
        toastIcon.className = 'bi ' + (isSuccess ? 'bi-check-circle fs-5' : 'bi-exclamation-triangle fs-5');
        toastBody.textContent = msg;
        var bsToast = bootstrap.Toast.getOrCreateInstance(toastEl, { delay: 4000 });
        bsToast.show();
    }

    function initExpandButtons(scope) {
        var root = scope || document;
        root.querySelectorAll('.pl-expand-btn').forEach(function(btn) {
            if (btn.__bound) return;
            btn.__bound = true;
            btn.addEventListener('click', function(e) {
                e.stopPropagation();
                this.closest('.pl-card').classList.toggle('expanded');
            });
        });
    }
    initExpandButtons();

    var draggedCard = null;
    var sourceColBody = null;
    var sourceStage = null;

    function initDraggables(scope) {
        if (!canMoveStage) return;
        var root = scope || document;
        root.querySelectorAll('.pl-card[draggable="true"]').forEach(function(card) {
            if (card.__dragBound) return;
            card.__dragBound = true;

            card.addEventListener('dragstart', function(e) {
                draggedCard = this;
                sourceColBody = this.closest('.pl-col-body');
                sourceStage = this.getAttribute('data-stage') || sourceColBody.getAttribute('data-stage');
                this.classList.add('is-dragging');
                e.dataTransfer.effectAllowed = 'move';
                e.dataTransfer.setData('text/plain', JSON.stringify({
                    leadId: this.getAttribute('data-lead-id'),
                    fromStage: sourceStage
                }));
            });

            card.addEventListener('dragend', function() {
                this.classList.remove('is-dragging');
                document.querySelectorAll('.pl-col-body').forEach(function(col) {
                    col.classList.remove('is-drop-target');
                });
                draggedCard = null;
                sourceColBody = null;
                sourceStage = null;
            });
        });
    }
    initDraggables();

    document.querySelectorAll('.pl-col-body').forEach(function(colBody) {
        colBody.addEventListener('dragover', function(e) {
            if (!canMoveStage || !draggedCard) return;
            e.preventDefault();
            e.dataTransfer.dropEffect = 'move';
            if (!this.classList.contains('is-drop-target')) {
                this.classList.add('is-drop-target');
            }
        });

        colBody.addEventListener('dragleave', function(e) {
            if (e.relatedTarget && this.contains(e.relatedTarget)) return;
            this.classList.remove('is-drop-target');
        });

        colBody.addEventListener('drop', function(e) {
            if (!canMoveStage || !draggedCard) return;
            if (draggedCard.getAttribute('draggable') !== 'true') return;
            e.preventDefault();
            this.classList.remove('is-drop-target');

            var targetStage = this.getAttribute('data-stage');
            var cardLeadId = draggedCard.getAttribute('data-lead-id');
            var fromStage = sourceStage;
            var canOverrideFinal = <?= $canOverrideFinal ? 'true' : 'false' ?>;

            if (fromStage === targetStage) return;

            var reworkReason = '';
            if (activeBoard === 'login' && targetStage === 'REWORK') {
                reworkReason = prompt('Please enter the Rework reason (required):');
                if (reworkReason === null || reworkReason.trim() === '') {
                    showToast('Rework reason is required to move a lead to Rework.', false);
                    return;
                }
                reworkReason = reworkReason.trim();
            }

            if (!canOverrideFinal && (targetStage === 'DISBURSED' || targetStage === 'REJECT')) {
                if (!confirm('Warning: Once marked ' + targetStage + ', this lead will be locked and only Admin or Super Admin can change it later. Do you want to proceed?')) {
                    return;
                }
            }

            var movingCard = draggedCard;
            var cardsContainer = this.querySelector('.pl-cards-container');
            var targetEmpty = this.querySelector('.pl-empty');
            var origContainer = sourceColBody ? sourceColBody.querySelector('.pl-cards-container') : null;
            var origEmpty = sourceColBody ? sourceColBody.querySelector('.pl-empty') : null;

            cardsContainer.prepend(movingCard);
            movingCard.setAttribute('data-stage', targetStage);

            movingCard.className = movingCard.className.replace(/status-card-[a-z_]+/g, '').trim();
            movingCard.classList.add('status-card-' + targetStage.toLowerCase());

            if (targetEmpty) targetEmpty.style.display = 'none';
            if (origContainer && origContainer.children.length === 0 && origEmpty) {
                origEmpty.style.display = '';
            }

            var formData = new FormData();
            formData.append('action', 'move_stage');
            formData.append('board', activeBoard);
            formData.append('lead_id', cardLeadId);
            formData.append('new_stage', targetStage);
            if (reworkReason !== '') {
                formData.append('rework_reason', reworkReason);
            }
            appendFiltersToFormData(formData, getActiveFilters());
            formData.append('csrf_token', csrfToken);

            fetch(ajaxUrl, {
                method: 'POST',
                body: formData,
                headers: { 'X-Requested-With': 'XMLHttpRequest' }
            })
            .then(function(res) { return res.json(); })
            .then(function(data) {
                if (!data.success) {
                    throw new Error(data.error || 'Failed to update stage');
                }
                showToast(data.message || 'Lead moved successfully', true);

                if (data.is_locked_final === 1 && !canOverrideFinal && movingCard) {
                    movingCard.setAttribute('draggable', 'false');
                    var handle = movingCard.querySelector('.pl-drag-handle');
                    if (handle) handle.remove();
                }

                updateBoardCountsUI(data);
            })
            .catch(function(err) {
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
        });
    });

    function attachLoadMore() {
        document.querySelectorAll('.pl-load-more-btn').forEach(function(btn) {
            if (btn.__bound) return;
            btn.__bound = true;

            btn.addEventListener('click', function() {
                var btnEl = this;
                var stage = btnEl.getAttribute('data-stage');
                var offset = parseInt(btnEl.getAttribute('data-offset'), 10) || 0;
                var limit = parseInt(btnEl.getAttribute('data-limit'), 10) || cardsPerStage;

                var origHtml = btnEl.innerHTML;
                btnEl.disabled = true;
                btnEl.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Loading...';

                var formData = new FormData();
                formData.append('action', 'load_more');
                formData.append('board', activeBoard);
                formData.append('stage', stage);
                formData.append('offset', offset);
                formData.append('limit', limit);
                appendFiltersToFormData(formData, getActiveFilters());
                formData.append('csrf_token', csrfToken);

                fetch(ajaxUrl, {
                    method: 'POST',
                    body: formData,
                    headers: { 'X-Requested-With': 'XMLHttpRequest' }
                })
                .then(function(res) { return res.json(); })
                .then(function(data) {
                    btnEl.disabled = false;
                    btnEl.innerHTML = origHtml;

                    if (!data.success) {
                        showToast(data.error || 'Failed to load more leads', false);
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
                        initExpandButtons(container);
                        initDraggables(container);
                    }

                    var newOffset = offset + data.count;
                    btnEl.setAttribute('data-offset', newOffset);

                    var remEl = btnEl.querySelector('.pl-remaining-count');
                    if (remEl) remEl.textContent = Number(data.remaining).toLocaleString();

                    if (data.remaining <= 0) {
                        btnEl.style.display = 'none';
                    }

                    updateVisibleCount();
                })
                .catch(function() {
                    btnEl.disabled = false;
                    btnEl.innerHTML = origHtml;
                    showToast('Network error loading cards', false);
                });
            });
        });
    }
    attachLoadMore();

    function updateVisibleCount() {
        var visible = 0;
        document.querySelectorAll('.pl-col').forEach(function(col) {
            if (col.style.display !== 'none') {
                visible += col.querySelectorAll('.pl-card').length;
            }
        });
        var visEl = document.getElementById('plVisibleCount');
        if (visEl) visEl.textContent = visible.toLocaleString();
    }

    var reloadSeq = 0;
    function reloadPipelineBoard() {
        var seq = ++reloadSeq;
        var filters = getActiveFilters();
        syncFilterLinks(filters);

        var countFd = new FormData();
        countFd.append('action', 'counts');
        countFd.append('board', activeBoard);
        appendFiltersToFormData(countFd, filters);
        countFd.append('csrf_token', csrfToken);

        fetch(ajaxUrl, {
            method: 'POST',
            body: countFd,
            headers: { 'X-Requested-With': 'XMLHttpRequest' }
        })
        .then(function(res) { return res.json(); })
        .then(function(data) {
            if (seq !== reloadSeq || !data.success) return;
            updateBoardCountsUI(data);
        });

        var stagesToLoad = [];
        document.querySelectorAll('.pl-col').forEach(function(col) {
            var st = (col.getAttribute('data-status') || '').toUpperCase();
            if (filters.status && st !== filters.status) {
                col.style.display = 'none';
            } else {
                col.style.display = '';
                stagesToLoad.push({ col: col, stage: st });
            }
        });

        var colPromises = stagesToLoad.map(function(item) {
            var fd = new FormData();
            fd.append('action', 'load_column');
            fd.append('board', activeBoard);
            fd.append('stage', item.stage);
            fd.append('offset', '0');
            fd.append('limit', String(cardsPerStage));
            appendFiltersToFormData(fd, filters);
            fd.append('csrf_token', csrfToken);

            return fetch(ajaxUrl, {
                method: 'POST',
                body: fd,
                headers: { 'X-Requested-With': 'XMLHttpRequest' }
            })
            .then(function(res) { return res.json(); })
            .then(function(data) {
                if (seq !== reloadSeq || !data.success) return;
                var colBody = item.col.querySelector('.pl-col-body');
                if (!colBody) return;
                var container = colBody.querySelector('.pl-cards-container');
                var empty = colBody.querySelector('.pl-empty');
                if (container) {
                    container.innerHTML = data.html || '';
                    initExpandButtons(container);
                    initDraggables(container);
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
                        loadMoreBtn.setAttribute('data-limit', String(cardsPerStage));
                        loadMoreBtn.innerHTML = '<i class="bi bi-chevron-double-down me-1"></i>Load More (<span class="pl-remaining-count"></span> left)';
                        colBody.appendChild(loadMoreBtn);
                        attachLoadMore();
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

        Promise.all(colPromises).then(function() {
            if (seq === reloadSeq) {
                updateVisibleCount();
            }
        });
    }

    var rangeSelect = document.getElementById('plFilterRange');
    var customFromWrap = document.getElementById('plCustomDateFromWrap');
    var customToWrap = document.getElementById('plCustomDateToWrap');
    if (rangeSelect) {
        rangeSelect.addEventListener('change', function() {
            var isCustom = this.value === 'custom';
            if (customFromWrap) customFromWrap.classList.toggle('d-none', !isCustom);
            if (customToWrap) customToWrap.classList.toggle('d-none', !isCustom);
            if (!isCustom) {
                reloadPipelineBoard();
            }
        });
    }

    ['plFilterFrom', 'plFilterTo', 'plFilterBank', 'plFilterStatus', 'plFilterOfficer', 'plFilterTeam', 'plFilterLoanType'].forEach(function(id) {
        var el = document.getElementById(id);
        if (el) {
            el.addEventListener('change', reloadPipelineBoard);
        }
    });

    var searchTimer = null;
    var searchInput = document.getElementById('plFilterSearch');
    if (searchInput) {
        searchInput.addEventListener('input', function() {
            clearTimeout(searchTimer);
            searchTimer = setTimeout(reloadPipelineBoard, 280);
        });
    }

    var resetBtn = document.getElementById('plResetFiltersBtn');
    if (resetBtn) {
        resetBtn.addEventListener('click', function() {
            if (rangeSelect) rangeSelect.value = 'this_month';
            if (customFromWrap) customFromWrap.classList.add('d-none');
            if (customToWrap) customToWrap.classList.add('d-none');
            if (document.getElementById('plFilterFrom')) document.getElementById('plFilterFrom').value = '';
            if (document.getElementById('plFilterTo')) document.getElementById('plFilterTo').value = '';
            if (document.getElementById('plFilterBank')) document.getElementById('plFilterBank').value = '';
            if (document.getElementById('plFilterStatus')) document.getElementById('plFilterStatus').value = '';
            if (document.getElementById('plFilterOfficer')) document.getElementById('plFilterOfficer').value = '0';
            if (document.getElementById('plFilterTeam')) document.getElementById('plFilterTeam').value = '0';
            if (document.getElementById('plFilterLoanType')) document.getElementById('plFilterLoanType').value = '';
            if (searchInput) searchInput.value = '';
            reloadPipelineBoard();
        });
    }
});

// Phone reveal click handler for leads pipeline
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
            btn.closest('.pl-card').find('.phone-masked').replaceWith('<a href="tel:' + resp.mobile + '" class="badge bg-secondary text-decoration-none"><i class="bi bi-telephone me-1"></i>' + resp.mobile + '</a>');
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
