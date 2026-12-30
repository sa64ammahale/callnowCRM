<?php
require_once __DIR__ . '/../../php_scripts/auth.php';
require_once __DIR__ . '/lead_common.php';
require_once __DIR__ . '/leads_reports_service.php';

requireAnyPermission(['view_leads_reports', 'view_reports']);
ensureLeadModuleSchema($link);
mysqli_set_charset($link, 'utf8mb4');
logBackOfficeLeadAccess($link, 'Leads Reports');

$persistedLr = resolvePersistedGetFilters(
    $link,
    (int)USER_ID,
    'leads_reports_filters',
    ['tab', 'range', 'from', 'to', 'bank', 'team_id', 'manager_id', 'officer_id', 'loan_type', 'pivot_axis', 'pivot_metric'],
    [
        'tab' => 'overview',
        'range' => 'this_month',
        'from' => '',
        'to' => '',
        'bank' => [],
        'team_id' => [],
        'manager_id' => [],
        'officer_id' => [],
        'loan_type' => [],
        'pivot_axis' => 'officer',
        'pivot_metric' => 'both',
    ]
);

$validTabs = ['overview', 'stages', 'users', 'teams', 'pivot', 'connectors'];
$activeTab = strtolower(trim((string)($persistedLr['tab'] ?? 'overview')));
if (!in_array($activeTab, $validTabs, true)) {
    $activeTab = 'overview';
}
$canSeeConnectorPayout = function_exists('viewerCanSeeAllConnectors') && viewerCanSeeAllConnectors((string)USER_ROLE, (int)USER_ID);
$canManageConnectorSection = function_exists('userCanManageConnectorAccounts') && userCanManageConnectorAccounts((string)USER_ROLE, (int)USER_ID);
$assignedConnectorIds = (!$canManageConnectorSection && function_exists('userManagesAssignedConnector') && userManagesAssignedConnector($link, (int)USER_ID, (string)USER_ROLE))
    ? visibleConnectorIds($link, (int)USER_ID, (string)USER_ROLE)
    : [];
$canSeeConnectorReport = $canManageConnectorSection || $assignedConnectorIds !== [];
if ($activeTab === 'connectors' && !$canSeeConnectorReport) {
    $activeTab = 'overview';
}

$validRanges = ['this_month', 'last_month', 'today', 'yesterday', 'last7', 'last30', 'all', 'custom'];
$range = strtolower(trim((string)($persistedLr['range'] ?? 'this_month')));
if (!in_array($range, $validRanges, true)) {
    $range = 'this_month';
}
$from = trim((string)($persistedLr['from'] ?? ''));
$to = trim((string)($persistedLr['to'] ?? ''));
$leadDateFilter = getLeadDateFilterConfig($range, $from, $to);

$selectedBanks = parseLeadFilterMultiValues($persistedLr['bank'] ?? null);
$selectedTeamIds = parseLeadFilterMultiValues($persistedLr['team_id'] ?? null, true);
$selectedManagerIds = parseLeadFilterMultiValues($persistedLr['manager_id'] ?? null, true);
$selectedOfficerIds = parseLeadFilterMultiValues($persistedLr['officer_id'] ?? null, true);
$selectedLoanTypes = parseLeadFilterMultiValues($persistedLr['loan_type'] ?? null);

$pivotAxisOptions = [
    'officer' => 'Officer / TSA',
    'team' => 'Team',
    'manager' => 'Manager',
    'bank' => 'Bank',
    'loan_type' => 'Loan Type',
    'location' => 'Location',
];
if (canUseLeadsReportDsa()) {
    $pivotAxisOptions['dsa'] = 'DSA';
}
$pivotAxis = strtolower(trim((string)($persistedLr['pivot_axis'] ?? 'officer')));
if (!array_key_exists($pivotAxis, $pivotAxisOptions)) {
    $pivotAxis = 'officer';
}

$pivotMetricOptions = [
    'count' => 'Count',
    'amount' => 'Amount ₹',
    'both' => 'Both',
];
$pivotMetric = strtolower(trim((string)($persistedLr['pivot_metric'] ?? 'both')));
if (!array_key_exists($pivotMetric, $pivotMetricOptions)) {
    $pivotMetric = 'both';
}

$filters = [
    'range' => $leadDateFilter['range'],
    'from' => $leadDateFilter['from'],
    'to' => $leadDateFilter['to'],
    'bank' => $selectedBanks,
    'team_id' => $selectedTeamIds,
    'manager_id' => $selectedManagerIds,
    'officer_id' => $selectedOfficerIds,
    'loan_type' => $selectedLoanTypes,
];

$canExport = can('export_data');
$connectorReport = ['connectors' => [], 'leads' => []];
if ($canSeeConnectorReport) {
    $connectorReport = fetchConnectorLeadReport($link, $filters, $canManageConnectorSection ? null : $assignedConnectorIds);
}
$caseStatusMeta = loginCaseStatusMeta();

$userRoleMap = [];
$userRoleRes = mysqli_query($link, "SELECT ID, ROLE FROM " . tn('TBL_USERS'));
while ($userRoleRes && ($ur = mysqli_fetch_assoc($userRoleRes))) {
    $userRoleMap[(int)$ur['ID']] = trim((string)($ur['ROLE'] ?? ''));
}

$buildUserPerformanceRows = static function (mysqli $link, array $filters, array $userRoleMap): array {
    $userRows = fetchLeadsReportByDimension($link, 'user', $filters);
    $officerPivot = fetchLeadsReportPivot($link, 'officer', $filters);
    $pivotByKey = [];
    foreach ($officerPivot['rows'] as $pr) {
        $pivotByKey[(string)$pr['key']] = $pr['cells'];
    }
    $out = [];
    foreach ($userRows as $row) {
        $uid = (int)$row['key'];
        $cells = $pivotByKey[(string)$row['key']] ?? [];
        $loginQueue = (int)($cells['LOGIN_QUEUE']['count'] ?? 0);
        $inLoginUw = (int)($cells['LOGIN']['count'] ?? 0)
            + (int)($cells['HOLD']['count'] ?? 0)
            + (int)($cells['PENDING']['count'] ?? 0)
            + (int)($cells['BANK_UNDERWRITING']['count'] ?? 0);
        $role = $uid > 0 ? ($userRoleMap[$uid] ?? 'Unassigned') : 'Unassigned';
        $row['role'] = $role !== '' ? $role : 'Unassigned';
        $row['login_queue'] = $loginQueue;
        $row['in_login_uw'] = $inLoginUw;
        $out[] = $row;
    }
    return $out;
};

if (isset($_GET['export'])) {
    if (!$canExport) {
        http_response_code(403);
        exit('Forbidden');
    }
    $exportFormat = strtolower(trim((string)$_GET['export']));
    if (!in_array($exportFormat, ['csv', 'xls'], true)) {
        $exportFormat = 'csv';
    }

    $exportTables = [];
    if ($activeTab === 'overview') {
        $kpiData = fetchLeadsReportKpisAndGrowth($link, $filters);
        $curr = $kpiData['current'];
        $prev = $kpiData['previous'];
        $growth = $kpiData['growth'];
        $metricLabels = [
            'total' => 'Total Leads',
            'login' => 'Logins',
            'sanctioned' => 'Sanctioned',
            'disbursed_count' => 'Disbursed Count',
            'disbursed_volume' => 'Disbursed Volume (INR)',
            'rejected_count' => 'Rejected',
            'rework_count' => 'Rework',
        ];
        $rows = [];
        foreach ($metricLabels as $mk => $ml) {
            $cVal = $curr[$mk] ?? 0;
            $pVal = $prev[$mk] ?? 0;
            $dVal = $growth[$mk]['delta'] ?? 0;
            $pct = $growth[$mk]['pct'] ?? 0.0;
            $rows[] = [
                $ml,
                $mk === 'disbursed_volume' ? number_format((float)$cVal, 2, '.', '') : (string)(int)$cVal,
                $mk === 'disbursed_volume' ? number_format((float)$pVal, 2, '.', '') : (string)(int)$pVal,
                $mk === 'disbursed_volume' ? number_format((float)$dVal, 2, '.', '') : (string)(int)$dVal,
                ($pct > 0 ? '+' : '') . number_format((float)$pct, 1) . '%',
            ];
        }
        $exportTables[] = [
            'title' => 'Overview & MoM Growth',
            'headers' => ['Metric', 'Current Period', 'Previous Period', 'Delta', 'Growth %'],
            'rows' => $rows,
        ];
    } elseif ($activeTab === 'stages') {
        $cards = fetchLeadsReportStageCards($link, $filters);
        $rows = [];
        foreach ($cards as $c) {
            $rows[] = [
                strtoupper($c['board']),
                $c['display_label'],
                (string)(int)$c['count'],
                number_format((float)$c['pct'], 1) . '%',
                number_format((float)$c['amount'], 2, '.', ''),
                $c['amount_formatted'],
            ];
        }
        $exportTables[] = [
            'title' => 'Kanban Stage Distribution',
            'headers' => ['Board', 'Stage', 'Count', 'Share %', 'Volume (INR)', 'Volume Compact'],
            'rows' => $rows,
        ];
    } elseif ($activeTab === 'users') {
        $userPerfRows = $buildUserPerformanceRows($link, $filters, $userRoleMap);
        $uRows = [];
        foreach ($userPerfRows as $r) {
            $uRows[] = [
                $r['label'],
                $r['role'],
                (string)(int)$r['total'],
                (string)(int)$r['login_queue'],
                (string)(int)$r['rework_count'],
                (string)(int)$r['in_login_uw'],
                (string)(int)$r['sanctioned_count'],
                (string)(int)$r['disbursed_count'],
                number_format((float)$r['disbursed_volume'], 2, '.', ''),
                (string)(int)$r['rejected_count'],
                number_format((float)$r['conversion_pct'], 1) . '%',
            ];
        }
        $exportTables[] = [
            'title' => 'User-Wise Performance',
            'headers' => ['User', 'Role', 'Total', 'Login Queue', 'Rework', 'In Login/UW', 'Sanctioned', 'Disbursed', 'Disbursed (INR)', 'Rejected', 'Conv %'],
            'rows' => $uRows,
        ];

        $roleRows = fetchLeadsReportByDimension($link, 'role', $filters);
        $rRows = [];
        foreach ($roleRows as $r) {
            $rRows[] = [
                $r['label'],
                (string)(int)$r['total'],
                (string)(int)$r['login_count'],
                (string)(int)$r['sanctioned_count'],
                (string)(int)$r['disbursed_count'],
                number_format((float)$r['disbursed_volume'], 2, '.', ''),
                (string)(int)$r['rejected_count'],
                (string)(int)$r['rework_count'],
                number_format((float)$r['conversion_pct'], 1) . '%',
            ];
        }
        $exportTables[] = [
            'title' => 'Role-Wise Summary',
            'headers' => ['Role', 'Total', 'Logins', 'Sanctioned', 'Disbursed', 'Disbursed (INR)', 'Rejected', 'Rework', 'Conv %'],
            'rows' => $rRows,
        ];
    } elseif ($activeTab === 'teams') {
        foreach (['team' => 'Team-Wise Rollup', 'manager' => 'Manager-Wise Rollup'] as $dimKey => $dimTitle) {
            $dimRows = fetchLeadsReportByDimension($link, $dimKey, $filters);
            $tRows = [];
            foreach ($dimRows as $r) {
                $tRows[] = [
                    $r['label'],
                    (string)(int)$r['total'],
                    (string)(int)$r['login_count'],
                    (string)(int)$r['sanctioned_count'],
                    (string)(int)$r['disbursed_count'],
                    number_format((float)$r['disbursed_volume'], 2, '.', ''),
                    (string)(int)$r['rejected_count'],
                    number_format((float)$r['conversion_pct'], 1) . '%',
                ];
            }
            $exportTables[] = [
                'title' => $dimTitle,
                'headers' => ['Name', 'Total', 'Logins', 'Sanctioned', 'Disbursed', 'Disbursed (INR)', 'Rejected', 'Disbursal %'],
                'rows' => $tRows,
            ];
        }
    } elseif ($activeTab === 'pivot') {
        $pivotData = fetchLeadsReportPivot($link, $pivotAxis, $filters);
        $stageCols = $pivotData['columns'];
        $headers = [$pivotAxisOptions[$pivotAxis]];
        foreach ($stageCols as $sc) {
            $headers[] = (string)($caseStatusMeta[$sc]['label'] ?? $sc);
        }
        $headers[] = 'Row Total';

        $formatPivotCellExport = static function (array $cell, string $metric): string {
            $cnt = (int)($cell['count'] ?? 0);
            $amt = (float)($cell['amount'] ?? 0);
            if ($metric === 'count') {
                return (string)$cnt;
            }
            if ($metric === 'amount') {
                return number_format($amt, 2, '.', '');
            }
            return formatLeadInrExact($amt) . ' (' . $cnt . ($cnt === 1 ? ' case)' : ' cases)');
        };

        $pRows = [];
        foreach ($pivotData['rows'] as $pr) {
            $line = [$pr['label']];
            foreach ($stageCols as $sc) {
                $line[] = $formatPivotCellExport($pr['cells'][$sc] ?? ['count' => 0, 'amount' => 0.0], $pivotMetric);
            }
            $line[] = $formatPivotCellExport($pr['total'], $pivotMetric);
            $pRows[] = $line;
        }
        $gtLine = ['Grand Total'];
        foreach ($stageCols as $sc) {
            $gtLine[] = $formatPivotCellExport($pivotData['grand_total']['cells'][$sc] ?? ['count' => 0, 'amount' => 0.0], $pivotMetric);
        }
        $gtLine[] = $formatPivotCellExport($pivotData['grand_total']['total'], $pivotMetric);
        $pRows[] = $gtLine;

        $exportTables[] = [
            'title' => 'Pivot Matrix (' . $pivotAxisOptions[$pivotAxis] . ')',
            'headers' => $headers,
            'rows' => $pRows,
        ];
    } elseif ($activeTab === 'connectors' && $canSeeConnectorReport) {
        $summaryRows = [];
        $totFiles = $totOpen = $totQueue = $totSanctioned = $totDisbursed = $totRejected = 0;
        $totDisbAmt = $totAmt = 0.0;
        foreach ($connectorReport['connectors'] as $connectorRow) {
            $totFiles += (int)$connectorRow['files'];
            $totOpen += (int)$connectorRow['open'];
            $totQueue += (int)$connectorRow['queue'];
            $totSanctioned += (int)($connectorRow['sanctioned'] ?? 0);
            $totDisbursed += (int)$connectorRow['disbursed'];
            $totRejected += (int)$connectorRow['rejected'];
            $totDisbAmt += (float)($connectorRow['disbursed_amount'] ?? 0);
            $totAmt += (float)($connectorRow['total_amount'] ?? 0);
            $summaryRows[] = [
                $connectorRow['name'],
                (string)(int)$connectorRow['files'],
                (string)(int)$connectorRow['open'],
                (string)(int)$connectorRow['queue'],
                (string)(int)($connectorRow['sanctioned'] ?? 0),
                (string)(int)$connectorRow['disbursed'],
                formatLeadInrExact((float)($connectorRow['disbursed_amount'] ?? 0)),
                formatLeadInrExact((float)($connectorRow['total_amount'] ?? 0)),
                (string)(int)$connectorRow['rejected'],
            ];
        }
        if ($summaryRows !== []) {
            $summaryRows[] = [
                'Grand Total',
                (string)$totFiles,
                (string)$totOpen,
                (string)$totQueue,
                (string)$totSanctioned,
                (string)$totDisbursed,
                formatLeadInrExact($totDisbAmt),
                formatLeadInrExact($totAmt),
                (string)$totRejected,
            ];
        }
        $exportTables[] = [
            'title' => 'Connector Summary',
            'headers' => ['Connector', 'Files', 'In progress', 'Login queue', 'Sanctioned', 'Disbursed', 'Disbursed ₹', 'Total ₹', 'Rejected'],
            'rows' => $summaryRows,
        ];
    }

    $filenameBase = 'leads_report_' . $activeTab . '_' . date('Ymd_His');
    if ($exportFormat === 'xls') {
        header('Content-Type: application/vnd.ms-excel; charset=UTF-8');
        header('Content-Disposition: attachment; filename="' . $filenameBase . '.xls"');
        header('Pragma: no-cache');
        header('Expires: 0');
        echo "<!DOCTYPE html><html><head><meta charset=\"UTF-8\"></head><body>";
        foreach ($exportTables as $tbl) {
            echo "<h3>" . htmlspecialchars($tbl['title'], ENT_QUOTES, 'UTF-8') . "</h3>";
            echo "<table border=\"1\" cellspacing=\"0\" cellpadding=\"4\"><thead><tr>";
            foreach ($tbl['headers'] as $h) {
                echo "<th style=\"background:#1e293b;color:#ffffff;font-weight:bold;\">" . htmlspecialchars((string)$h, ENT_QUOTES, 'UTF-8') . "</th>";
            }
            echo "</tr></thead><tbody>";
            foreach ($tbl['rows'] as $row) {
                echo "<tr>";
                foreach ($row as $cell) {
                    echo "<td>" . htmlspecialchars((string)$cell, ENT_QUOTES, 'UTF-8') . "</td>";
                }
                echo "</tr>";
            }
            echo "</tbody></table><br>";
        }
        echo "</body></html>";
        exit;
    }

    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $filenameBase . '.csv"');
    header('Pragma: no-cache');
    header('Expires: 0');
    $out = fopen('php://output', 'wb');
    fwrite($out, "\xEF\xBB\xBF");
    foreach ($exportTables as $idx => $tbl) {
        if ($idx > 0) {
            fputcsv($out, []);
        }
        fputcsv($out, [$tbl['title']]);
        fputcsv($out, $tbl['headers']);
        foreach ($tbl['rows'] as $row) {
            fputcsv($out, $row);
        }
    }
    fclose($out);
    exit;
}

$accessCondition = getLeadAccessCondition($link, 'l');
$accessWhere = $accessCondition ? ('WHERE ' . $accessCondition) : '';

$bankFilterOptions = indianBankOptions();

$officerOptions = getLeadAssignableUsers($link);
$teamOptions = getLeadAuthorizedTeamOptions($link);
$managerOptions = getLeadAuthorizedManagerOptions($link);

$loanTypeFilterOptions = loanTypeOptions();

$kpiData = fetchLeadsReportKpisAndGrowth($link, $filters);
$stageCards = fetchLeadsReportStageCards($link, $filters);
$userPerfRows = $buildUserPerformanceRows($link, $filters, $userRoleMap);
$roleRows = fetchLeadsReportByDimension($link, 'role', $filters);
$teamRows = fetchLeadsReportByDimension($link, 'team', $filters);
$managerRows = fetchLeadsReportByDimension($link, 'manager', $filters);
$pivotData = fetchLeadsReportPivot($link, $pivotAxis, $filters);

$baseExportParams = [];
$baseExportParams['range'] = $leadDateFilter['range'];
if ($leadDateFilter['from'] !== '') {
    $baseExportParams['from'] = $leadDateFilter['from'];
}
if ($leadDateFilter['to'] !== '') {
    $baseExportParams['to'] = $leadDateFilter['to'];
}
if (!empty($selectedBanks)) {
    $baseExportParams['bank'] = $selectedBanks;
}
if (!empty($selectedTeamIds)) {
    $baseExportParams['team_id'] = $selectedTeamIds;
}
if (!empty($selectedOfficerIds)) {
    $baseExportParams['officer_id'] = $selectedOfficerIds;
}
if (!empty($selectedLoanTypes)) {
    $baseExportParams['loan_type'] = $selectedLoanTypes;
}
$baseExportParams['tab'] = $activeTab;
$baseExportParams['pivot_axis'] = $pivotAxis;
$baseExportParams['pivot_metric'] = $pivotMetric;

$reportsBaseUrl = url('modules/leads/leads_reports.php');
$exportXlsUrl = $reportsBaseUrl . '?' . http_build_query(array_merge($baseExportParams, ['export' => 'xls']));
$exportCsvUrl = $reportsBaseUrl . '?' . http_build_query(array_merge($baseExportParams, ['export' => 'csv']));

$pageTitle = 'Leads Reports';
include __DIR__ . '/../../php_scripts/header.php';
?>
<link rel="stylesheet" href="<?= url('assets/css/pipeline-premium.css') ?>">
<link rel="stylesheet" href="<?= url('assets/css/leads-natural.css') ?>?v=<?= file_exists(__DIR__ . '/../../assets/css/leads-natural.css') ? filemtime(__DIR__ . '/../../assets/css/leads-natural.css') : '1' ?>">

<style>
.lr-kpi-grid {
    display: grid;
    grid-template-columns: repeat(7, minmax(0, 1fr));
    gap: 0.5rem;
    margin-bottom: 0.85rem;
}
@media (max-width: 1399.98px) {
    .lr-kpi-grid {
        grid-template-columns: repeat(4, minmax(0, 1fr));
    }
}
@media (max-width: 575.98px) {
    .lr-kpi-grid {
        grid-template-columns: repeat(2, minmax(0, 1fr));
    }
}
.lr-kpi-card {
    background: #f7f6fb;
    border: 1px solid #e4e0ee;
    border-left-width: 3px;
    border-radius: 12px;
    padding: 0.7rem 0.75rem 0.62rem;
    display: flex;
    flex-direction: column;
    gap: 0.16rem;
    box-shadow: none;
    transition: transform 0.16s ease;
}
.lr-kpi-card:hover {
    transform: translateY(-1px);
}
.lr-kpi-total { background: #f4f1ff; border-color: #ddd6fe; border-left-color: #6d4aff; }
.lr-kpi-login { background: #f0f8ff; border-color: #cfe6f8; border-left-color: #0284c7; }
.lr-kpi-sanctioned { background: #f1faf4; border-color: #c9e8d4; border-left-color: #16a34a; }
.lr-kpi-disbursed { background: #fff8ee; border-color: #f3ddb4; border-left-color: #d97706; }
.lr-kpi-volume { background: #f1faf6; border-color: #c9e6dc; border-left-color: #0f766e; }
.lr-kpi-rejected { background: #fff4f5; border-color: #f3cfd3; border-left-color: #e11d48; }
.lr-kpi-rework { background: #fff8ee; border-color: #f3ddb4; border-left-color: #d97706; }
.lr-kpi-card .lr-growth-flat {
    background: rgba(71, 85, 105, 0.1);
    color: #475569;
    border-color: rgba(71, 85, 105, 0.24);
}
.lr-kpi-top {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 0.35rem;
}
.lr-kpi-label {
    font-size: 0.68rem;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.04em;
    color: #475569;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}
.lr-kpi-val {
    font-size: 1.2rem;
    font-weight: 800;
    letter-spacing: -0.03em;
    line-height: 1.15;
    color: #171422;
}
.lr-kpi-prev {
    font-size: 0.69rem;
    color: #64748b;
}
[data-bs-theme="dark"] .lr-kpi-total { background: #241b3d; border-color: #3d3266; border-left-color: #a78bfa; }
[data-bs-theme="dark"] .lr-kpi-login { background: #132433; border-color: #1e3a52; border-left-color: #38bdf8; }
[data-bs-theme="dark"] .lr-kpi-sanctioned { background: #13261c; border-color: #1d3d2c; border-left-color: #4ade80; }
[data-bs-theme="dark"] .lr-kpi-disbursed,
[data-bs-theme="dark"] .lr-kpi-rework { background: #2a2114; border-color: #43331c; border-left-color: #fbbf24; }
[data-bs-theme="dark"] .lr-kpi-volume { background: #132924; border-color: #1d3d36; border-left-color: #2dd4bf; }
[data-bs-theme="dark"] .lr-kpi-rejected { background: #2a1720; border-color: #4a2430; border-left-color: #fb7185; }
[data-bs-theme="dark"] .lr-kpi-val { color: #f8fafc; }
[data-bs-theme="dark"] .lr-kpi-label,
[data-bs-theme="dark"] .lr-kpi-prev { color: #94a3b8; }
.lr-growth-badge {
    display: inline-flex;
    align-items: center;
    gap: 0.15rem;
    padding: 0.12rem 0.42rem;
    border-radius: 999px;
    font-size: 0.66rem;
    font-weight: 700;
    white-space: nowrap;
}
.lr-growth-up {
    background: #dcfce7;
    color: #15803d;
    border: 1px solid #bbf7d0;
}
.lr-growth-down {
    background: #fee2e2;
    color: #b91c1c;
    border: 1px solid #fecaca;
}
.lr-growth-flat {
    background: #f1f5f9;
    color: #475569;
    border: 1px solid #cbd5e1;
}
.ls-tabs-wrap {
    display: flex;
    flex-wrap: wrap;
    gap: 2px;
    margin: 0;
    padding: 3px;
    background: #eceaf1;
    border: none;
    border-radius: 10px;
}
.ls-tab-btn {
    display: inline-flex;
    align-items: center;
    gap: 0.35rem;
    min-height: 32px;
    padding: 0 0.75rem;
    border-radius: 8px;
    border: 0;
    background: transparent;
    color: #3f4756;
    font-size: 0.8rem;
    font-weight: 650;
    cursor: pointer;
    box-shadow: none;
}
.ls-tab-btn > i {
    display: none;
}
.ls-tab-btn:hover {
    background: rgba(255, 255, 255, 0.72);
    border-color: transparent;
    color: #241f33;
}
.ls-tab-btn.active {
    background: #312e81;
    border-color: transparent;
    color: #ffffff;
    box-shadow: none;
}
.ls-tab-btn:focus-visible,
.ls-ms-btn:focus-visible {
    outline: 2px solid #312e81;
    outline-offset: 2px;
}
.lr-filter-card {
    background: #ffffff;
    border: 1px solid #e2e8f0;
    border-radius: 0.65rem;
}
.lr-filter-card .crm-filter-shell {
    display: block;
}
.lr-report-toolbar {
    display: flex;
    flex-direction: column;
    gap: 0.5rem;
}
.lr-quick-options-row {
    display: flex;
    align-items: center;
    gap: 0.55rem;
    padding-bottom: 0.45rem;
    border-bottom: 1px solid #e8edf4;
    width: 100%;
}
.lr-quick-options-row > .crm-filter-section-hdr {
    flex: 0 0 auto;
    margin: 0;
    white-space: nowrap;
}
.lr-quick-options-row .ls-tabs-wrap {
    flex: 1 1 auto;
    min-width: 0;
    overflow-x: auto;
    -webkit-overflow-scrolling: touch;
    padding-bottom: 0.1rem;
}
.lr-quick-card {
    overflow: visible;
    margin-bottom: 0.45rem;
}
.lr-filter-open {
    position: relative;
    z-index: 40;
    overflow: visible;
    margin-bottom: 0.65rem;
    padding: 0 0.1rem;
}
.lr-filter-open .lr-filter-row {
    display: flex;
    flex-wrap: nowrap;
    align-items: center;
    gap: 0.3rem;
    width: 100%;
    overflow: visible;
    background: #f8fafc;
    border: 1px solid #e2e8f0;
    border-radius: 10px;
    padding: 0.32rem 0.4rem;
}
[data-bs-theme="dark"] .lr-filter-open .lr-filter-row {
    background: #0f172a;
    border-color: #334155;
}
.lr-filter-row {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 0.45rem;
    width: 100%;
}
.lr-filter-card .crm-filter-date-col,
.lr-filter-open .crm-filter-date-col {
    flex: 0 0 auto;
    flex-direction: row;
    flex-wrap: nowrap;
    align-items: center;
    width: auto;
    background: transparent;
    border: 0;
    padding: 0;
    gap: 0.4rem;
}
.lr-filter-card .crm-filter-date-col .crm-filter-section-hdr {
    margin: 0;
    white-space: nowrap;
}
.lr-filter-card .crm-filter-date-col .form-select,
.lr-filter-card .crm-filter-date-col .form-control,
.lr-filter-open .crm-filter-date-col .form-select,
.lr-filter-open .crm-filter-date-col .form-control {
    width: 112px !important;
    min-width: 0;
    max-width: 124px;
    height: 28px;
    min-height: 28px;
    font-size: 0.72rem;
    padding-top: 0.05rem;
    padding-bottom: 0.05rem;
}
.lr-filter-open .crm-filter-date-col .crm-filter-section-hdr {
    font-size: 0.68rem;
    gap: 0.2rem;
}
.lr-filter-fields {
    flex: 1 1 auto;
    min-width: 0;
    overflow: visible;
}
.lr-filter-fields .crm-filter-2x2 {
    display: flex;
    flex-wrap: nowrap;
    align-items: center;
    gap: 0.28rem;
    width: 100%;
    overflow: visible;
}
.lr-filter-card .crm-filter-2x2 .ls-ms-filter,
.lr-filter-card .crm-filter-2x2 .ls-ms-btn,
.lr-filter-open .crm-filter-2x2 .ls-ms-filter,
.lr-filter-open .crm-filter-2x2 .ls-ms-btn {
    flex: 0 1 auto;
    min-width: 0;
    max-width: 132px;
    height: 28px;
    min-height: 28px;
    font-size: 0.72rem;
    padding: 0 0.4rem;
    gap: 0.25rem;
    border-radius: 8px;
}
.lr-filter-open .ls-ms-filter {
    position: static;
}
.dropdown-menu.ls-ms-menu.lr-ms-menu-portal {
    position: fixed;
    display: block;
    margin: 0;
}
.lr-filter-actions {
    flex: 0 0 auto;
    display: inline-flex;
    flex-wrap: nowrap;
    align-items: center;
    justify-content: flex-end;
    gap: 0.25rem;
    margin-left: auto;
    padding-left: 0;
    background: transparent;
}
.lr-filter-card .lr-export-group,
.lr-filter-open .lr-export-group {
    display: inline-flex;
    align-items: center;
    gap: 0.25rem;
    flex-wrap: nowrap;
}
.lr-filter-open .lr-filter-actions .btn,
.lr-filter-card .lr-export-group .btn,
.lr-filter-open .lr-export-group .btn {
    height: 28px;
    min-height: 28px;
    font-size: 0.72rem;
    padding: 0 0.45rem;
    border-radius: 8px;
}
@media (max-width: 1199.98px) {
    .lr-filter-open .lr-filter-row,
    .lr-filter-fields .crm-filter-2x2 {
        flex-wrap: wrap;
    }
}
@media (max-width: 991.98px) {
    .lr-filter-open .lr-filter-actions,
    .lr-filter-actions {
        width: 100%;
        justify-content: flex-end;
        flex-wrap: wrap;
        margin-left: 0;
    }
}
@media (max-width: 767.98px) {
    .lr-quick-options-row {
        flex-direction: column;
        align-items: stretch;
    }
    .lr-filter-row {
        display: flex;
        flex-direction: column;
        align-items: stretch;
    }
    .lr-filter-card .crm-filter-date-col {
        flex-direction: column;
        align-items: stretch;
    }
    .lr-filter-fields .crm-filter-2x2 {
        display: flex;
        flex-wrap: wrap;
        width: 100%;
    }
    .lr-filter-card .crm-filter-date-col .form-select,
    .lr-filter-card .crm-filter-date-col .form-control {
        width: 100% !important;
        max-width: none;
    }
    .lr-filter-actions {
        justify-content: stretch;
    }
    .lr-filter-actions .btn,
    .lr-filter-card .lr-export-group {
        flex: 1 1 auto;
    }
    .lr-filter-card .lr-export-group .btn {
        flex: 1 1 0;
    }
}
.ls-filter-bar {
    padding: 0.5rem 0.65rem;
}
.ls-filter-bar .form-select-sm,
.ls-filter-bar .form-control-sm,
.ls-filter-bar .btn-sm {
    height: 34px;
    min-height: 34px;
    font-size: 0.8rem;
    border-radius: 8px;
}
.ls-filter-bar .form-select-sm,
.ls-filter-bar .form-control-sm {
    background-color: #ffffff !important;
    border-color: #cbd5e1 !important;
    color: #0f172a !important;
    color-scheme: light;
}
.ls-filter-bar .form-select-sm option {
    background-color: #ffffff;
    color: #0f172a;
}
.ls-filter-bar .form-select-sm:focus,
.ls-filter-bar .form-control-sm:focus {
    background-color: #ffffff !important;
    border-color: #6366f1 !important;
    box-shadow: 0 0 0 0.18rem rgba(99, 102, 241, 0.18);
}
.ls-filter-bar .form-select-sm {
    width: auto;
    min-width: 148px;
    max-width: 220px;
}
.ls-ms-filter {
    position: relative;
}
.ls-ms-btn {
    height: 34px;
    min-height: 34px;
    font-size: 0.8rem;
    padding: 0 0.7rem;
    background: #ffffff;
    border: 1px solid #d5d1de;
    border-radius: 8px;
    color: #241f33;
    display: inline-flex;
    align-items: center;
    gap: 0.35rem;
    max-width: 210px;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}
.ls-ms-btn:hover {
    border-color: #6366f1;
    background: #ffffff;
    color: #0f172a;
}
.ls-ms-btn.active {
    background: #eef2ff;
    border-color: #6366f1;
    color: #4338ca;
    font-weight: 600;
}
.ls-ms-btn-icon {
    font-size: 0.92rem;
    color: #64748b;
    flex-shrink: 0;
    line-height: 1;
}
.ls-ms-btn.active .ls-ms-btn-icon {
    color: #6366f1;
}
.ls-ms-btn-label {
    overflow: hidden;
    text-overflow: ellipsis;
    min-width: 0;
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
    border-color: #6366f1;
    box-shadow: 0 0 0 2px rgba(99, 102, 241, 0.14) !important;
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
    color: #4f46e5 !important;
}
.ls-ms-actions .ls-ms-select-all:hover {
    background: rgba(99, 102, 241, 0.08) !important;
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
    background: #f1f5f9;
}
.ls-ms-item:has(.ls-ms-cb:checked) {
    background: rgba(99, 102, 241, 0.09);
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
.lr-dark-card {
    background-color: #ffffff !important;
    border: 1px solid #e2e8f0 !important;
    color: #1e293b;
    border-radius: 0.65rem;
    overflow: hidden;
}
.lr-dark-card > .card-body {
    background-color: #ffffff !important;
    color: #1e293b;
}
.lr-dark-card-header {
    background-color: #f8fafc;
    border-bottom: 1px solid #e2e8f0;
    padding: 0.75rem 1rem;
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 0.5rem;
}
.lr-dark-card-title {
    font-size: 0.9rem;
    font-weight: 700;
    color: #0f172a;
    margin: 0;
    display: inline-flex;
    align-items: center;
    gap: 0.45rem;
}
.lr-dark-card .dt-length,
.lr-dark-card .dt-length label,
.lr-dark-card .dt-search,
.lr-dark-card .dt-search label,
.lr-dark-card .dt-info,
.lr-dark-card .dataTables_length label,
.lr-dark-card .dataTables_filter label,
.lr-dark-card .dataTables_info {
    color: #475569 !important;
    font-size: 0.78rem;
}
.lr-dark-card .dt-length select,
.lr-dark-card .dt-search input,
.lr-dark-card .dataTables_length select,
.lr-dark-card .dataTables_filter input {
    background-color: #ffffff !important;
    color: #0f172a !important;
    border: 1px solid #cbd5e1 !important;
}
.lr-dark-card .dt-paging .page-link,
.lr-dark-card .dataTables_paginate .page-link {
    background-color: #ffffff;
    border-color: #cbd5e1;
    color: #334155;
    font-size: 0.76rem;
}
.lr-dark-card .dt-paging .page-item.active .page-link,
.lr-dark-card .dataTables_paginate .page-item.active .page-link {
    background-color: #4f46e5;
    border-color: #4f46e5;
    color: #ffffff;
}
.lr-dark-card .dt-paging .page-item.disabled .page-link,
.lr-dark-card .dataTables_paginate .page-item.disabled .page-link {
    background-color: #f8fafc;
    color: #94a3b8;
}
.lr-dark-table {
    font-size: 0.8rem;
    border-collapse: separate;
    border-spacing: 0;
    width: 100% !important;
    background-color: #ffffff;
    color: #1e293b;
    --bs-table-bg: transparent;
    --bs-table-accent-bg: transparent;
    --bs-table-striped-bg: transparent;
    --bs-table-hover-bg: transparent;
}
.lr-dark-table thead th {
    white-space: nowrap;
    font-size: 0.71rem;
    font-weight: 700;
    letter-spacing: 0.03em;
    text-transform: uppercase;
    background-color: #f8fafc !important;
    color: #334155 !important;
    border-top: none;
    border-left: none;
    border-right: 1px solid #e2e8f0 !important;
    border-bottom: 2px solid #cbd5e1 !important;
    padding: 0.58rem 0.7rem;
    vertical-align: middle;
}
.lr-dark-table tbody td {
    white-space: nowrap;
    padding: 0.54rem 0.7rem;
    vertical-align: middle;
    color: #1e293b;
    border-top: none;
    border-left: none;
    border-right: 1px solid #f1f5f9 !important;
    border-bottom: 1px solid #e2e8f0;
    box-shadow: none !important;
}
.lr-dark-table tbody tr:nth-of-type(odd) > td {
    background-color: #ffffff !important;
}
.lr-dark-table tbody tr:nth-of-type(even) > td {
    background-color: #f8fafc !important;
}
.lr-dark-table tbody tr:hover > td {
    background-color: #eef2ff !important;
}
.lr-dark-table .text-secondary,
.lr-dark-table .text-muted,
.lr-dark-table .lr-pivot-zero {
    color: #64748b !important;
}
.lr-dark-table tfoot th,
.lr-dark-table tfoot td {
    white-space: nowrap;
    padding: 0.58rem 0.7rem;
    background-color: #f1f5f9 !important;
    color: #0f172a !important;
    font-weight: 700;
    border-top: 2px solid #cbd5e1 !important;
    border-right: 1px solid #e2e8f0 !important;
}
.lr-stage-grid {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(225px, 1fr));
    gap: 0.75rem;
}
.lr-stage-card {
    background: #ffffff;
    border: 1px solid #e2e8f0;
    border-radius: 0.65rem;
    padding: 0.85rem 0.95rem;
    display: flex;
    flex-direction: column;
    gap: 0.45rem;
    box-shadow: 0 1px 3px rgba(15, 23, 42, 0.04);
}
.lr-stage-head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 0.4rem;
}
.lr-stage-name {
    font-size: 0.82rem;
    font-weight: 700;
    color: #0f172a;
    display: inline-flex;
    align-items: center;
    gap: 0.35rem;
}
.lr-stage-board {
    font-size: 0.64rem;
    font-weight: 700;
    text-transform: uppercase;
    padding: 0.14rem 0.48rem;
    border-radius: 999px;
    background: #f1f5f9;
    color: #475569;
    border: 1px solid #e2e8f0;
}
.lr-stage-nums {
    display: flex;
    align-items: baseline;
    justify-content: space-between;
}
.lr-stage-count {
    font-size: 1.4rem;
    font-weight: 700;
    color: #0f172a;
}
.lr-stage-vol {
    font-size: 0.82rem;
    font-weight: 600;
    color: #059669;
}
.lr-stage-bar-wrap {
    height: 6px;
    border-radius: 999px;
    background: #e2e8f0;
    overflow: hidden;
}
.lr-stage-bar-fill {
    height: 100%;
    border-radius: 999px;
}
.lr-stage-pct {
    font-size: 0.72rem;
    color: #64748b;
}
.lr-pivot-scroll {
    width: 100%;
    overflow-x: auto;
    position: relative;
}
.lr-pivot-table th.lr-sticky-axis,
.lr-pivot-table td.lr-sticky-axis {
    position: sticky;
    left: 0;
    z-index: 3;
    min-width: 175px;
    max-width: 240px;
    overflow: hidden;
    text-overflow: ellipsis;
    box-shadow: 2px 0 8px -2px rgba(15, 23, 42, 0.08) !important;
}
.lr-pivot-table thead th.lr-sticky-axis,
.lr-pivot-table tfoot th.lr-sticky-axis {
    z-index: 5;
    background-color: #f8fafc !important;
}
.lr-pivot-table tbody tr:nth-of-type(odd) > td.lr-sticky-axis {
    background-color: #ffffff !important;
}
.lr-pivot-table tbody tr:nth-of-type(even) > td.lr-sticky-axis {
    background-color: #f8fafc !important;
}
.lr-pivot-table tbody tr:hover > td.lr-sticky-axis {
    background-color: #eef2ff !important;
}
.lr-pivot-cell {
    font-variant-numeric: tabular-nums;
    white-space: nowrap;
}
.lr-pivot-amt {
    display: block;
    font-weight: 700;
    line-height: 1.4;
}
.lr-pivot-cnt {
    display: block;
    margin-top: 0.125rem;
    font-size: 0.75rem;
    font-weight: 400;
    color: var(--bs-secondary-color);
}
.lr-pivot-cell:last-child {
    border-inline-start: 2px solid var(--bs-border-color);
}
</style>

<nav aria-label="breadcrumb">
    <ol class="breadcrumb mb-2">
        <li class="breadcrumb-item"><a href="<?= url('dashboard.php') ?>">Home</a></li>
        <li class="breadcrumb-item"><a href="<?= url('modules/leads/lead_sheet.php') ?>">Leads</a></li>
        <li class="breadcrumb-item active" aria-current="page">Leads Reports</li>
    </ol>
</nav>

<div class="crm-module-header">
    <div>
        <div class="crm-module-header-title">
            <i class="bi bi-bar-chart-line-fill text-primary"></i>
            <h1>Leads Analytics &amp; Reports</h1>
        </div>
        <p class="crm-module-header-desc">MoM growth, Kanban stage breakdown, user/role/team/manager rollups, and Excel-style pivot matrix</p>
    </div>
    <div class="crm-module-header-actions">
        <?php if (can('view_login_sheet')): ?>
        <a href="<?= url('modules/leads/lead_sheet.php') ?>" class="btn btn-outline-secondary btn-sm">
            <i class="bi bi-file-earmark-spreadsheet"></i> Login Sheet
        </a>
        <?php endif; ?>
        <?php if (can('view_sales_leads')): ?>
        <a href="<?= url('modules/leads/sales_leads.php') ?>" class="btn btn-outline-secondary btn-sm">
            <i class="bi bi-person-lines-fill"></i> Sales Leads
        </a>
        <?php endif; ?>
    </div>
</div>

<form method="get" action="<?= htmlspecialchars($reportsBaseUrl, ENT_QUOTES, 'UTF-8') ?>" id="lrFilterForm">
    <input type="hidden" name="tab" id="lrActiveTabInput" value="<?= htmlspecialchars($activeTab, ENT_QUOTES, 'UTF-8') ?>">
    <input type="hidden" name="pivot_axis" id="lrPivotAxisInput" value="<?= htmlspecialchars($pivotAxis, ENT_QUOTES, 'UTF-8') ?>">
    <input type="hidden" name="pivot_metric" id="lrPivotMetricInput" value="<?= htmlspecialchars($pivotMetric, ENT_QUOTES, 'UTF-8') ?>">

    <div class="crm-filter-card lr-quick-card ls-filter-bar">
        <div class="lr-quick-options-row">
            <span class="crm-filter-section-hdr"><i class="bi bi-lightning-charge-fill"></i> Quick Options</span>
            <div class="ls-tabs-wrap" id="lrReportTabs" role="tablist">
                        <button type="button" class="ls-tab-btn <?= $activeTab === 'overview' ? 'active' : '' ?>" data-tab="overview">
                            <i class="bi bi-graph-up-arrow"></i> Overview &amp; MoM Growth
                        </button>
                        <button type="button" class="ls-tab-btn <?= $activeTab === 'stages' ? 'active' : '' ?>" data-tab="stages">
                            <i class="bi bi-kanban"></i> Kanban Stage Cards
                        </button>
                        <button type="button" class="ls-tab-btn <?= $activeTab === 'users' ? 'active' : '' ?>" data-tab="users">
                            <i class="bi bi-people"></i> User-Wise &amp; Role-Based
                        </button>
                        <button type="button" class="ls-tab-btn <?= $activeTab === 'teams' ? 'active' : '' ?>" data-tab="teams">
                            <i class="bi bi-diagram-3"></i> Team &amp; Manager-Wise
                        </button>
                        <button type="button" class="ls-tab-btn <?= $activeTab === 'pivot' ? 'active' : '' ?>" data-tab="pivot">
                            <i class="bi bi-table"></i> Excel-Like Pivot Table
                        </button>
                        <?php if ($canSeeConnectorReport): ?>
                        <button type="button" class="ls-tab-btn <?= $activeTab === 'connectors' ? 'active' : '' ?>" data-tab="connectors">
                            <i class="bi bi-person-badge"></i> Connectors
                        </button>
                        <?php endif; ?>
            </div>
        </div>
    </div>

    <div class="lr-filter-open ls-filter-bar">
        <div class="lr-filter-row">
                    <div class="crm-filter-date-col">
                        <span class="crm-filter-section-hdr"><i class="bi bi-calendar3"></i> Date</span>
                        <select name="range" id="lrFilterRange" class="form-select form-select-sm" title="Date Window">
                            <option value="this_month" <?= $leadDateFilter['range'] === 'this_month' ? 'selected' : '' ?>>This Month</option>
                            <option value="last_month" <?= $leadDateFilter['range'] === 'last_month' ? 'selected' : '' ?>>Last Month</option>
                            <option value="today" <?= $leadDateFilter['range'] === 'today' ? 'selected' : '' ?>>Today</option>
                            <option value="last7" <?= $leadDateFilter['range'] === 'last7' ? 'selected' : '' ?>>Last 7 Days</option>
                            <option value="last30" <?= $leadDateFilter['range'] === 'last30' ? 'selected' : '' ?>>Last 30 Days</option>
                            <option value="all" <?= $leadDateFilter['range'] === 'all' ? 'selected' : '' ?>>All Time</option>
                            <option value="custom" <?= $leadDateFilter['range'] === 'custom' ? 'selected' : '' ?>>Custom Range</option>
                        </select>
                        <div class="<?= $leadDateFilter['range'] === 'custom' ? '' : 'd-none' ?>" id="lrCustomFromWrap">
                            <input type="date" name="from" id="lrFilterFrom" class="form-control form-control-sm" value="<?= htmlspecialchars($leadDateFilter['from'], ENT_QUOTES, 'UTF-8') ?>" title="From Date">
                        </div>
                        <div class="<?= $leadDateFilter['range'] === 'custom' ? '' : 'd-none' ?>" id="lrCustomToWrap">
                            <input type="date" name="to" id="lrFilterTo" class="form-control form-control-sm" value="<?= htmlspecialchars($leadDateFilter['to'], ENT_QUOTES, 'UTF-8') ?>" title="To Date">
                        </div>
                    </div>
                    <div class="lr-filter-fields">
                    <div class="crm-filter-2x2">
                        <?php
                        $renderMsFilter = static function (string $inputName, string $defaultLabel, string $countLabel, array $items, array $selectedValues, string $iconClass): void {
                            $cnt = count($selectedValues);
                            $btnLabel = $cnt > 0 ? ($countLabel . ' (' . $cnt . ')') : $defaultLabel;
                            $activeCls = $cnt > 0 ? ' active' : '';
                        ?>
                        <div class="dropdown ls-ms-filter" data-default-label="<?= htmlspecialchars($defaultLabel, ENT_QUOTES, 'UTF-8') ?>" data-count-label="<?= htmlspecialchars($countLabel, ENT_QUOTES, 'UTF-8') ?>">
                            <button type="button" class="btn btn-sm dropdown-toggle ls-ms-btn<?= $activeCls ?>" data-bs-toggle="dropdown" data-bs-auto-close="outside" aria-expanded="false">
                                <i class="bi <?= htmlspecialchars($iconClass, ENT_QUOTES, 'UTF-8') ?> ls-ms-btn-icon" aria-hidden="true"></i>
                                <span class="ls-ms-btn-label"><?= htmlspecialchars($btnLabel, ENT_QUOTES, 'UTF-8') ?></span>
                            </button>
                            <div class="dropdown-menu ls-ms-menu shadow-lg">
                                <input type="text" class="form-control form-control-sm ls-ms-search" placeholder="Search...">
                                <div class="ls-ms-actions">
                                    <button type="button" class="btn btn-link btn-sm ls-ms-select-all">Select All</button>
                                    <button type="button" class="btn btn-link btn-sm ls-ms-clear">Clear</button>
                                </div>
                                <div class="ls-ms-list">
                                    <?php foreach ($items as $item): ?>
                                        <?php
                                        $val = (string)($item['value'] ?? '');
                                        $lbl = (string)($item['label'] ?? $val);
                                        $isChk = in_array($item['cmp'] ?? $val, $selectedValues, true);
                                        ?>
                                        <label class="ls-ms-item" data-search="<?= htmlspecialchars(strtolower($lbl), ENT_QUOTES, 'UTF-8') ?>">
                                            <input type="checkbox" name="<?= htmlspecialchars($inputName, ENT_QUOTES, 'UTF-8') ?>[]" class="form-check-input ls-ms-cb" value="<?= htmlspecialchars($val, ENT_QUOTES, 'UTF-8') ?>"<?= $isChk ? ' checked' : '' ?>>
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
                        $renderMsFilter('bank', 'All Banks', 'Bank', $bankItems, $selectedBanks, 'bi-bank');

                        $teamItems = array_map(static fn (array $tm): array => ['value' => (string)(int)$tm['ID'], 'cmp' => (int)$tm['ID'], 'label' => (string)$tm['TEAM_NAME']], $teamOptions);
                        $renderMsFilter('team_id', 'All Teams', 'Team', $teamItems, $selectedTeamIds, 'bi-diagram-3');

                        if (!empty($managerOptions)) {
                            $managerItems = array_map(static fn (array $mg): array => ['value' => (string)(int)$mg['ID'], 'cmp' => (int)$mg['ID'], 'label' => (string)$mg['NAME']], $managerOptions);
                            $renderMsFilter('manager_id', 'All Managers', 'Manager', $managerItems, $selectedManagerIds, 'bi-person-workspace');
                        }

                        $officerItems = array_map(static fn (array $u): array => ['value' => (string)(int)$u['ID'], 'cmp' => (int)$u['ID'], 'label' => (string)$u['NAME']], $officerOptions);
                        $renderMsFilter('officer_id', 'All Officers', 'Officer', $officerItems, $selectedOfficerIds, 'bi-person-badge');

                        $loanTypeItems = array_map(static fn (string $lt): array => ['value' => $lt, 'label' => $lt], $loanTypeFilterOptions);
                        $renderMsFilter('loan_type', 'All Types', 'Type', $loanTypeItems, $selectedLoanTypes, 'bi-tags');
                        ?>
                    </div>
                    </div>
                    <div class="lr-filter-actions">
                        <button type="submit" class="btn btn-primary btn-sm">
                            <i class="bi bi-funnel"></i> Apply
                        </button>
                        <a href="<?= htmlspecialchars($reportsBaseUrl . '?reset_filters=1&tab=' . urlencode($activeTab), ENT_QUOTES, 'UTF-8') ?>" id="lrResetBtn" class="btn btn-outline-secondary btn-sm">
                            <i class="bi bi-arrow-counterclockwise"></i> Reset
                        </a>
                        <?php if ($canExport): ?>
                            <div class="lr-export-group">
                                <a href="<?= htmlspecialchars($exportXlsUrl, ENT_QUOTES, 'UTF-8') ?>" id="lrExportXlsBtn" class="btn btn-success btn-sm">
                                    <i class="bi bi-file-earmark-excel"></i> Excel
                                </a>
                                <a href="<?= htmlspecialchars($exportCsvUrl, ENT_QUOTES, 'UTF-8') ?>" id="lrExportCsvBtn" class="btn btn-outline-primary btn-sm">
                                    <i class="bi bi-filetype-csv"></i> CSV
                                </a>
                            </div>
                        <?php endif; ?>
                    </div>
        </div>
    </div>
</form>

<!-- Tab 1: Overview & MoM Growth -->
<div class="lr-tab-pane <?= $activeTab === 'overview' ? '' : 'd-none' ?>" id="lrPane_overview">
    <?php
    $curr = $kpiData['current'];
    $prev = $kpiData['previous'];
    $growth = $kpiData['growth'];
    $kpiCardsDef = [
        ['key' => 'total', 'label' => 'Total Leads', 'is_money' => false, 'tone' => 'total'],
        ['key' => 'login', 'label' => 'Logins', 'is_money' => false, 'tone' => 'login'],
        ['key' => 'sanctioned', 'label' => 'Sanctioned', 'is_money' => false, 'tone' => 'sanctioned'],
        ['key' => 'disbursed_count', 'label' => 'Disbursed Count', 'is_money' => false, 'tone' => 'disbursed'],
        ['key' => 'disbursed_volume', 'label' => 'Disbursed Volume ₹', 'is_money' => true, 'tone' => 'volume'],
        ['key' => 'rejected_count', 'label' => 'Rejected', 'is_money' => false, 'tone' => 'rejected'],
        ['key' => 'rework_count', 'label' => 'Rework', 'is_money' => false, 'tone' => 'rework'],
    ];
    ?>
    <div class="lr-kpi-grid">
        <?php foreach ($kpiCardsDef as $kd):
            $k = $kd['key'];
            $cVal = $curr[$k] ?? 0;
            $pVal = $prev[$k] ?? 0;
            $pct = (float)($growth[$k]['pct'] ?? 0);
            $badgeCls = $pct > 0 ? 'lr-growth-up' : ($pct < 0 ? 'lr-growth-down' : 'lr-growth-flat');
            $pctText = ($pct > 0 ? '+' : '') . number_format($pct, 1) . '%';
            $currDisplay = $kd['is_money'] ? formatLeadInrExact((float)$cVal) : number_format((int)$cVal);
            $prevDisplay = $kd['is_money'] ? formatLeadInrExact((float)$pVal) : number_format((int)$pVal);
        ?>
        <div class="lr-kpi-card lr-kpi-<?= htmlspecialchars($kd['tone'], ENT_QUOTES, 'UTF-8') ?>">
            <div class="lr-kpi-top">
                <span class="lr-kpi-label"><?= htmlspecialchars($kd['label'], ENT_QUOTES, 'UTF-8') ?></span>
                <span class="lr-growth-badge <?= $badgeCls ?>"><?= htmlspecialchars($pctText, ENT_QUOTES, 'UTF-8') ?></span>
            </div>
            <div class="lr-kpi-val"><?= htmlspecialchars($currDisplay, ENT_QUOTES, 'UTF-8') ?></div>
            <div class="lr-kpi-prev">Prev: <?= htmlspecialchars($prevDisplay, ENT_QUOTES, 'UTF-8') ?></div>
        </div>
        <?php endforeach; ?>
    </div>

    <div class="card shadow-sm lr-dark-card">
        <div class="lr-dark-card-header">
            <h2 class="lr-dark-card-title"><i class="bi bi-calendar2-range text-primary"></i> Period-over-Period Comparison</h2>
            <span class="badge bg-secondary"><?= htmlspecialchars($leadDateFilter['label'] ?? 'Selected Period', ENT_QUOTES, 'UTF-8') ?></span>
        </div>
        <div class="card-body p-2">
            <div class="table-responsive">
                <table class="table table-sm align-middle mb-0 lr-dark-table">
                    <thead>
                        <tr>
                            <th>Metric</th>
                            <th class="text-end">Current Period</th>
                            <th class="text-end">Previous Period</th>
                            <th class="text-end">Delta</th>
                            <th class="text-end">Growth %</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($kpiCardsDef as $kd):
                            $k = $kd['key'];
                            $cVal = $curr[$k] ?? 0;
                            $pVal = $prev[$k] ?? 0;
                            $dVal = $growth[$k]['delta'] ?? 0;
                            $pct = (float)($growth[$k]['pct'] ?? 0);
                            $badgeCls = $pct > 0 ? 'lr-growth-up' : ($pct < 0 ? 'lr-growth-down' : 'lr-growth-flat');
                            $pctText = ($pct > 0 ? '+' : '') . number_format($pct, 1) . '%';
                            $cStr = $kd['is_money'] ? formatLeadInrExact((float)$cVal) : number_format((int)$cVal);
                            $pStr = $kd['is_money'] ? formatLeadInrExact((float)$pVal) : number_format((int)$pVal);
                            $dPrefix = $dVal > 0 ? '+' : '';
                            $dStr = $kd['is_money']
                                ? ($dPrefix . formatLeadInrExact((float)$dVal))
                                : ($dPrefix . number_format((int)$dVal));
                        ?>
                        <tr>
                            <td class="fw-semibold"><?= htmlspecialchars($kd['label'], ENT_QUOTES, 'UTF-8') ?></td>
                            <td class="text-end fw-bold"><?= htmlspecialchars($cStr, ENT_QUOTES, 'UTF-8') ?></td>
                            <td class="text-end text-secondary"><?= htmlspecialchars($pStr, ENT_QUOTES, 'UTF-8') ?></td>
                            <td class="text-end"><?= htmlspecialchars($dStr, ENT_QUOTES, 'UTF-8') ?></td>
                            <td class="text-end"><span class="lr-growth-badge <?= $badgeCls ?>"><?= htmlspecialchars($pctText, ENT_QUOTES, 'UTF-8') ?></span></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<!-- Tab 2: Kanban Stage Cards -->
<div class="lr-tab-pane <?= $activeTab === 'stages' ? '' : 'd-none' ?>" id="lrPane_stages">
    <div class="card shadow-sm lr-dark-card">
        <div class="lr-dark-card-header">
            <h2 class="lr-dark-card-title"><i class="bi bi-kanban text-primary"></i> Pipeline Stage Distribution</h2>
            <span class="text-secondary" style="font-size:0.75rem;"><?= count($stageCards) ?> Configured Stages</span>
        </div>
        <div class="card-body p-3">
            <?php if (empty($stageCards)): ?>
                <div class="text-center text-secondary py-4">No configured stages found.</div>
            <?php else: ?>
                <div class="lr-stage-grid">
                    <?php foreach ($stageCards as $sc):
                        $colorHex = preg_match('/^#[0-9a-fA-F]{3,8}$/', (string)$sc['color_hex']) ? $sc['color_hex'] : '#64748B';
                        $pctWidth = max(0, min(100, (float)$sc['pct']));
                    ?>
                    <div class="lr-stage-card" style="border-top: 3px solid <?= htmlspecialchars($colorHex, ENT_QUOTES, 'UTF-8') ?>;">
                        <div class="lr-stage-head">
                            <span class="lr-stage-name">
                                <i class="bi <?= htmlspecialchars((string)$sc['icon'], ENT_QUOTES, 'UTF-8') ?>" style="color: <?= htmlspecialchars($colorHex, ENT_QUOTES, 'UTF-8') ?>;"></i>
                                <?= htmlspecialchars((string)$sc['display_label'], ENT_QUOTES, 'UTF-8') ?>
                            </span>
                            <span class="lr-stage-board"><?= htmlspecialchars(strtoupper((string)$sc['board']), ENT_QUOTES, 'UTF-8') ?></span>
                        </div>
                        <div class="lr-stage-nums">
                            <span class="lr-stage-count"><?= number_format((int)$sc['count']) ?></span>
                            <span class="lr-stage-vol"><?= htmlspecialchars((string)$sc['amount_formatted'], ENT_QUOTES, 'UTF-8') ?></span>
                        </div>
                        <div class="lr-stage-bar-wrap">
                            <div class="lr-stage-bar-fill" style="width: <?= $pctWidth ?>%; background: <?= htmlspecialchars($colorHex, ENT_QUOTES, 'UTF-8') ?>;"></div>
                        </div>
                        <div class="lr-stage-pct"><?= number_format((float)$sc['pct'], 1) ?>% of total leads</div>
                    </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<!-- Tab 3: User-Wise & Role-Based -->
<div class="lr-tab-pane <?= $activeTab === 'users' ? '' : 'd-none' ?>" id="lrPane_users">
    <div class="card shadow-sm lr-dark-card mb-3">
        <div class="lr-dark-card-header">
            <h2 class="lr-dark-card-title"><i class="bi bi-person-badge text-primary"></i> User-Wise Performance</h2>
        </div>
        <div class="card-body p-2">
            <div class="table-responsive">
                <table id="lrUserTable" class="table table-sm align-middle mb-0 lr-dark-table">
                    <thead>
                        <tr>
                            <th>User</th>
                            <th>Role</th>
                            <th class="text-end">Total</th>
                            <th class="text-end">Login Queue</th>
                            <th class="text-end">Rework</th>
                            <th class="text-end">In Login/UW</th>
                            <th class="text-end">Sanctioned</th>
                            <th class="text-end">Disbursed</th>
                            <th class="text-end">Disbursed ₹</th>
                            <th class="text-end">Rejected</th>
                            <th class="text-end">Conv %</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($userPerfRows as $ur): ?>
                        <tr>
                            <td class="fw-semibold"><?= htmlspecialchars($ur['label'], ENT_QUOTES, 'UTF-8') ?></td>
                            <td><span class="badge bg-light text-dark border"><?= htmlspecialchars($ur['role'], ENT_QUOTES, 'UTF-8') ?></span></td>
                            <td class="text-end"><?= number_format((int)$ur['total']) ?></td>
                            <td class="text-end"><?= number_format((int)$ur['login_queue']) ?></td>
                            <td class="text-end text-warning"><?= number_format((int)$ur['rework_count']) ?></td>
                            <td class="text-end text-info"><?= number_format((int)$ur['in_login_uw']) ?></td>
                            <td class="text-end text-primary"><?= number_format((int)$ur['sanctioned_count']) ?></td>
                            <td class="text-end text-success fw-bold"><?= number_format((int)$ur['disbursed_count']) ?></td>
                            <td class="text-end text-success fw-bold" data-order="<?= (float)$ur['disbursed_volume'] ?>"><?= htmlspecialchars(formatLeadInrExact((float)$ur['disbursed_volume']), ENT_QUOTES, 'UTF-8') ?></td>
                            <td class="text-end text-danger"><?= number_format((int)$ur['rejected_count']) ?></td>
                            <td class="text-end fw-semibold"><?= number_format((float)$ur['conversion_pct'], 1) ?>%</td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <div class="card shadow-sm lr-dark-card">
        <div class="lr-dark-card-header">
            <h2 class="lr-dark-card-title"><i class="bi bi-shield-check text-primary"></i> Role-Wise Summary</h2>
        </div>
        <div class="card-body p-2">
            <div class="table-responsive">
                <table id="lrRoleTable" class="table table-sm align-middle mb-0 lr-dark-table">
                    <thead>
                        <tr>
                            <th>Role</th>
                            <th class="text-end">Total</th>
                            <th class="text-end">Logins</th>
                            <th class="text-end">Sanctioned</th>
                            <th class="text-end">Disbursed</th>
                            <th class="text-end">Disbursed ₹</th>
                            <th class="text-end">Rejected</th>
                            <th class="text-end">Rework</th>
                            <th class="text-end">Conv %</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($roleRows as $rr): ?>
                        <tr>
                            <td class="fw-semibold"><?= htmlspecialchars($rr['label'], ENT_QUOTES, 'UTF-8') ?></td>
                            <td class="text-end"><?= number_format((int)$rr['total']) ?></td>
                            <td class="text-end"><?= number_format((int)$rr['login_count']) ?></td>
                            <td class="text-end text-primary"><?= number_format((int)$rr['sanctioned_count']) ?></td>
                            <td class="text-end text-success fw-bold"><?= number_format((int)$rr['disbursed_count']) ?></td>
                            <td class="text-end text-success fw-bold" data-order="<?= (float)$rr['disbursed_volume'] ?>"><?= htmlspecialchars(formatLeadInrExact((float)$rr['disbursed_volume']), ENT_QUOTES, 'UTF-8') ?></td>
                            <td class="text-end text-danger"><?= number_format((int)$rr['rejected_count']) ?></td>
                            <td class="text-end text-warning"><?= number_format((int)$rr['rework_count']) ?></td>
                            <td class="text-end fw-semibold"><?= number_format((float)$rr['conversion_pct'], 1) ?>%</td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<!-- Tab 4: Team & Manager-Wise -->
<div class="lr-tab-pane <?= $activeTab === 'teams' ? '' : 'd-none' ?>" id="lrPane_teams">
    <div class="card shadow-sm lr-dark-card mb-3">
        <div class="lr-dark-card-header">
            <h2 class="lr-dark-card-title"><i class="bi bi-people-fill text-primary"></i> Team-Wise Rollup</h2>
        </div>
        <div class="card-body p-2">
            <div class="table-responsive">
                <table id="lrTeamTable" class="table table-sm align-middle mb-0 lr-dark-table">
                    <thead>
                        <tr>
                            <th>Name</th>
                            <th class="text-end">Total</th>
                            <th class="text-end">Logins</th>
                            <th class="text-end">Sanctioned</th>
                            <th class="text-end">Disbursed</th>
                            <th class="text-end">Disbursed ₹</th>
                            <th class="text-end">Rejected</th>
                            <th class="text-end">Disbursal %</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($teamRows as $tr): ?>
                        <tr>
                            <td class="fw-semibold"><?= htmlspecialchars($tr['label'], ENT_QUOTES, 'UTF-8') ?></td>
                            <td class="text-end"><?= number_format((int)$tr['total']) ?></td>
                            <td class="text-end"><?= number_format((int)$tr['login_count']) ?></td>
                            <td class="text-end text-primary"><?= number_format((int)$tr['sanctioned_count']) ?></td>
                            <td class="text-end text-success fw-bold"><?= number_format((int)$tr['disbursed_count']) ?></td>
                            <td class="text-end text-success fw-bold" data-order="<?= (float)$tr['disbursed_volume'] ?>"><?= htmlspecialchars(formatLeadInrExact((float)$tr['disbursed_volume']), ENT_QUOTES, 'UTF-8') ?></td>
                            <td class="text-end text-danger"><?= number_format((int)$tr['rejected_count']) ?></td>
                            <td class="text-end fw-semibold"><?= number_format((float)$tr['conversion_pct'], 1) ?>%</td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <div class="card shadow-sm lr-dark-card">
        <div class="lr-dark-card-header">
            <h2 class="lr-dark-card-title"><i class="bi bi-person-workspace text-primary"></i> Manager-Wise Rollup</h2>
        </div>
        <div class="card-body p-2">
            <div class="table-responsive">
                <table id="lrManagerTable" class="table table-sm align-middle mb-0 lr-dark-table">
                    <thead>
                        <tr>
                            <th>Name</th>
                            <th class="text-end">Total</th>
                            <th class="text-end">Logins</th>
                            <th class="text-end">Sanctioned</th>
                            <th class="text-end">Disbursed</th>
                            <th class="text-end">Disbursed ₹</th>
                            <th class="text-end">Rejected</th>
                            <th class="text-end">Disbursal %</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($managerRows as $mr): ?>
                        <tr>
                            <td class="fw-semibold"><?= htmlspecialchars($mr['label'], ENT_QUOTES, 'UTF-8') ?></td>
                            <td class="text-end"><?= number_format((int)$mr['total']) ?></td>
                            <td class="text-end"><?= number_format((int)$mr['login_count']) ?></td>
                            <td class="text-end text-primary"><?= number_format((int)$mr['sanctioned_count']) ?></td>
                            <td class="text-end text-success fw-bold"><?= number_format((int)$mr['disbursed_count']) ?></td>
                            <td class="text-end text-success fw-bold" data-order="<?= (float)$mr['disbursed_volume'] ?>"><?= htmlspecialchars(formatLeadInrExact((float)$mr['disbursed_volume']), ENT_QUOTES, 'UTF-8') ?></td>
                            <td class="text-end text-danger"><?= number_format((int)$mr['rejected_count']) ?></td>
                            <td class="text-end fw-semibold"><?= number_format((float)$mr['conversion_pct'], 1) ?>%</td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<?php if ($canSeeConnectorReport): ?>
<?php
    $connTotFiles = $connTotOpen = $connTotQueue = $connTotSanctioned = $connTotDisbursed = $connTotRejected = 0;
    $connTotDisbAmt = $connTotAmt = 0.0;
    foreach ($connectorReport['connectors'] as $cr) {
        $connTotFiles += (int)$cr['files'];
        $connTotOpen += (int)$cr['open'];
        $connTotQueue += (int)$cr['queue'];
        $connTotSanctioned += (int)($cr['sanctioned'] ?? 0);
        $connTotDisbursed += (int)$cr['disbursed'];
        $connTotRejected += (int)$cr['rejected'];
        $connTotDisbAmt += (float)($cr['disbursed_amount'] ?? 0);
        $connTotAmt += (float)($cr['total_amount'] ?? 0);
    }
?>
<div class="lr-tab-pane <?= $activeTab === 'connectors' ? '' : 'd-none' ?>" id="lrPane_connectors">
    <div class="card shadow-sm mb-3">
        <div class="card-header bg-white py-2 px-3 border-bottom fw-semibold d-flex justify-content-between align-items-center">
            <span>Connector summary</span>
            <span class="text-muted small"><?= htmlspecialchars((string)$leadDateFilter['label'], ENT_QUOTES, 'UTF-8') ?></span>
        </div>
        <div class="card-body p-0">
            <?php if ($connectorReport['connectors'] === []): ?>
                <div class="text-center text-muted py-5">No connectors yet.</div>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="table crm-table align-middle mb-0">
                        <thead>
                            <tr>
                                <th>Connector</th>
                                <th class="text-end">Files</th>
                                <th class="text-end">In progress</th>
                                <th class="text-end">Login queue</th>
                                <th class="text-end">Sanctioned</th>
                                <th class="text-end">Disbursed</th>
                                <th class="text-end">Disbursed ₹</th>
                                <th class="text-end">Total ₹</th>
                                <th class="text-end">Rejected</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($connectorReport['connectors'] as $connectorRow): ?>
                            <tr>
                                <td class="fw-medium"><?= htmlspecialchars((string)$connectorRow['name'], ENT_QUOTES, 'UTF-8') ?></td>
                                <td class="text-end"><?= number_format((int)$connectorRow['files']) ?></td>
                                <td class="text-end"><?= number_format((int)$connectorRow['open']) ?></td>
                                <td class="text-end"><?= number_format((int)$connectorRow['queue']) ?></td>
                                <td class="text-end text-primary"><?= number_format((int)($connectorRow['sanctioned'] ?? 0)) ?></td>
                                <td class="text-end text-success"><?= number_format((int)$connectorRow['disbursed']) ?></td>
                                <td class="text-end text-success fw-semibold" data-order="<?= (float)($connectorRow['disbursed_amount'] ?? 0) ?>"><?= htmlspecialchars(formatLeadInrExact((float)($connectorRow['disbursed_amount'] ?? 0)), ENT_QUOTES, 'UTF-8') ?></td>
                                <td class="text-end fw-semibold" data-order="<?= (float)($connectorRow['total_amount'] ?? 0) ?>"><?= htmlspecialchars(formatLeadInrExact((float)($connectorRow['total_amount'] ?? 0)), ENT_QUOTES, 'UTF-8') ?></td>
                                <td class="text-end text-danger"><?= number_format((int)$connectorRow['rejected']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                        <tfoot>
                            <tr class="table-light fw-bold">
                                <td>Grand Total</td>
                                <td class="text-end"><?= number_format($connTotFiles) ?></td>
                                <td class="text-end"><?= number_format($connTotOpen) ?></td>
                                <td class="text-end"><?= number_format($connTotQueue) ?></td>
                                <td class="text-end text-primary"><?= number_format($connTotSanctioned) ?></td>
                                <td class="text-end text-success"><?= number_format($connTotDisbursed) ?></td>
                                <td class="text-end text-success"><?= htmlspecialchars(formatLeadInrExact($connTotDisbAmt), ENT_QUOTES, 'UTF-8') ?></td>
                                <td class="text-end"><?= htmlspecialchars(formatLeadInrExact($connTotAmt), ENT_QUOTES, 'UTF-8') ?></td>
                                <td class="text-end text-danger"><?= number_format($connTotRejected) ?></td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>
<?php endif; ?>

<!-- Tab 5: Excel-Like Pivot Table -->
<div class="lr-tab-pane <?= $activeTab === 'pivot' ? '' : 'd-none' ?>" id="lrPane_pivot">
    <div class="card shadow-sm lr-dark-card">
        <div class="lr-dark-card-header">
            <h2 class="lr-dark-card-title"><i class="bi bi-table text-primary"></i> Loan Amount and Cases by Login Stage</h2>
            <div class="d-flex flex-wrap align-items-center gap-2">
                <div class="d-flex align-items-center gap-1">
                    <label for="lrPivotAxisSelect" class="text-secondary mb-0" style="font-size:0.74rem;">Group by</label>
                    <select id="lrPivotAxisSelect" class="form-select form-select-sm" style="width:auto;font-size:0.78rem;">
                        <?php foreach ($pivotAxisOptions as $axKey => $axLbl): ?>
                            <option value="<?= htmlspecialchars($axKey, ENT_QUOTES, 'UTF-8') ?>" <?= $pivotAxis === $axKey ? 'selected' : '' ?>><?= htmlspecialchars($axLbl, ENT_QUOTES, 'UTF-8') ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>
        </div>
        <div class="card-body p-2">
            <?php
            $pivotCols = $pivotData['columns'];
            $pivotRows = $pivotData['rows'];
            $pivotGrand = $pivotData['grand_total'];
            $renderPivotCell = static function (array $cell): string {
                $cnt = (int)($cell['count'] ?? 0);
                $amt = (float)($cell['amount'] ?? 0);
                return '<strong class="lr-pivot-amt">' . htmlspecialchars(formatLeadInrExact($amt), ENT_QUOTES, 'UTF-8') . '</strong>'
                    . '<span class="lr-pivot-cnt">' . number_format($cnt) . ($cnt === 1 ? ' case' : ' cases') . '</span>';
            };
            ?>
            <div class="lr-pivot-scroll">
                <table class="table table-sm align-middle mb-0 lr-dark-table lr-pivot-table" id="lrPivotTable" data-metric="<?= htmlspecialchars($pivotMetric, ENT_QUOTES, 'UTF-8') ?>">
                    <thead>
                        <tr>
                            <th class="lr-sticky-axis"><?= htmlspecialchars($pivotAxisOptions[$pivotAxis], ENT_QUOTES, 'UTF-8') ?></th>
                            <?php foreach ($pivotCols as $sc): ?>
                                <th class="text-end"><?= htmlspecialchars((string)($caseStatusMeta[$sc]['label'] ?? $sc), ENT_QUOTES, 'UTF-8') ?></th>
                            <?php endforeach; ?>
                            <th class="text-end">Row Total</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($pivotRows)): ?>
                            <tr>
                                <td colspan="<?= count($pivotCols) + 2 ?>" class="text-center text-secondary py-4">No login cases found for the selected filters.</td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($pivotRows as $pr): ?>
                            <tr>
                                <td class="lr-sticky-axis fw-semibold" title="<?= htmlspecialchars($pr['label'], ENT_QUOTES, 'UTF-8') ?>">
                                    <?= htmlspecialchars($pr['label'], ENT_QUOTES, 'UTF-8') ?>
                                </td>
                                <?php foreach ($pivotCols as $sc): ?>
                                    <td class="text-end lr-pivot-cell"><?= $renderPivotCell($pr['cells'][$sc] ?? ['count' => 0, 'amount' => 0.0]) ?></td>
                                <?php endforeach; ?>
                                <td class="text-end lr-pivot-cell fw-bold"><?= $renderPivotCell($pr['total']) ?></td>
                            </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                    <tfoot>
                        <tr>
                            <th class="lr-sticky-axis">Grand Total</th>
                            <?php foreach ($pivotCols as $sc): ?>
                                <th class="text-end lr-pivot-cell"><?= $renderPivotCell($pivotGrand['cells'][$sc] ?? ['count' => 0, 'amount' => 0.0]) ?></th>
                            <?php endforeach; ?>
                            <th class="text-end lr-pivot-cell"><?= $renderPivotCell($pivotGrand['total']) ?></th>
                        </tr>
                    </tfoot>
                </table>
            </div>
        </div>
    </div>
</div>

<script src="<?= vnd('dt/dataTables.min.js') ?>"></script>
<script src="<?= vnd('dt/dataTables.bootstrap5.min.js') ?>"></script>
<script>
(function () {
    var $rangeSel = $('#lrFilterRange');
    function toggleCustomDates() {
        var isCustom = ($rangeSel.val() === 'custom');
        $('#lrCustomFromWrap, #lrCustomToWrap').toggleClass('d-none', !isCustom);
    }
    $rangeSel.on('change', function () {
        toggleCustomDates();
        if ($(this).val() !== 'custom') {
            $('#lrFilterForm').trigger('submit');
        }
    });
    toggleCustomDates();

    function updateMultiFilterButton($wrap) {
        var $menu = getLrMsMenu($wrap);
        var count = $menu.find('.ls-ms-cb:checked').length;
        var defLabel = $wrap.attr('data-default-label') || 'All';
        var cntLabel = $wrap.attr('data-count-label') || 'Selected';
        var $btn = $wrap.find('.ls-ms-btn');
        var $lbl = $btn.find('.ls-ms-btn-label');
        var text = count > 0 ? (cntLabel + ' (' + count + ')') : defLabel;
        if ($lbl.length) {
            $lbl.text(text);
        } else {
            $btn.text(text);
        }
        $btn.toggleClass('active', count > 0);
    }

    if (window.bootstrap && bootstrap.Dropdown) {
        document.querySelectorAll('.lr-filter-open .ls-ms-btn[data-bs-toggle="dropdown"]').forEach(function (btn) {
            bootstrap.Dropdown.getOrCreateInstance(btn, {
                popperConfig: function (cfg) {
                    cfg.strategy = 'fixed';
                    return cfg;
                }
            });
        });
    }

    function getLrMsMenu($filter) {
        var $local = $filter.find('.ls-ms-menu');
        if ($local.length) return $local;
        var key = String($filter.attr('data-portal-key') || '');
        if (!key) return $local;
        return $('body > .ls-ms-menu.lr-ms-menu-portal[data-portal-key="' + key + '"]');
    }

    function positionLrMsMenu($filter) {
        var $btn = $filter.find('.ls-ms-btn');
        var $menu = getLrMsMenu($filter);
        if (!$btn.length || !$menu.length) return;
        var rect = $btn[0].getBoundingClientRect();
        var menuW = $menu.outerWidth() || 260;
        var left = Math.min(rect.left, window.innerWidth - menuW - 8);
        left = Math.max(8, left);
        $menu.css({
            top: (rect.bottom + 6) + 'px',
            left: left + 'px',
            zIndex: 1080
        });
    }

    $('.lr-filter-open .ls-ms-filter').each(function (idx) {
        $(this).attr('data-portal-key', 'lr-ms-' + idx);
    });

    $('.lr-filter-open .ls-ms-filter').on('show.bs.dropdown', function () {
        var $filter = $(this);
        var $menu = $filter.find('.ls-ms-menu');
        if (!$menu.length) return;
        $menu.appendTo('body').addClass('lr-ms-menu-portal').attr('data-portal-key', $filter.attr('data-portal-key') || '');
    });

    $('.lr-filter-open .ls-ms-filter').on('shown.bs.dropdown', function () {
        var $filter = $(this);
        positionLrMsMenu($filter);
        var $search = getLrMsMenu($filter).find('.ls-ms-search');
        if ($search.length) {
            $search.trigger('focus');
        }
    });

    $('.lr-filter-open .ls-ms-filter').on('hidden.bs.dropdown', function () {
        var $filter = $(this);
        var key = String($filter.attr('data-portal-key') || '');
        var $menu = $('body > .ls-ms-menu.lr-ms-menu-portal[data-portal-key="' + key + '"]');
        if ($menu.length) {
            $menu.removeClass('lr-ms-menu-portal').removeAttr('data-portal-key').appendTo($filter);
        }
    });

    $(window).on('resize scroll', function () {
        $('.lr-filter-open .ls-ms-filter .ls-ms-btn[aria-expanded="true"]').each(function () {
            positionLrMsMenu($(this).closest('.ls-ms-filter'));
        });
    });

    $('.ls-ms-filter').on('shown.bs.dropdown', function () {
        if ($(this).closest('.lr-filter-open').length) return;
        var $search = $(this).find('.ls-ms-search');
        if ($search.length) {
            $search.trigger('focus');
        }
    });
    function lrFilterFromMenu($menu) {
        var key = String($menu.attr('data-portal-key') || '');
        if (key) {
            return $('.lr-filter-open .ls-ms-filter[data-portal-key="' + key + '"]');
        }
        return $menu.closest('.ls-ms-filter');
    }

    $(document).on('input', '.ls-ms-menu .ls-ms-search', function () {
        var term = ($(this).val() || '').toLowerCase().trim();
        var $list = $(this).closest('.ls-ms-menu').find('.ls-ms-list');
        var visibleCount = 0;
        $list.find('.ls-ms-item').each(function () {
            var txt = ($(this).attr('data-search') || '');
            var match = term === '' || txt.indexOf(term) !== -1;
            $(this).toggleClass('d-none', !match);
            if (match) visibleCount++;
        });
        $list.find('.ls-ms-empty').toggleClass('d-none', visibleCount > 0);
    });
    $(document).on('change', '.ls-ms-menu .ls-ms-cb', function () {
        updateMultiFilterButton(lrFilterFromMenu($(this).closest('.ls-ms-menu')));
    });
    $(document).on('click', '.ls-ms-menu .ls-ms-select-all', function () {
        var $menu = $(this).closest('.ls-ms-menu');
        $menu.find('.ls-ms-item:not(.d-none) .ls-ms-cb').prop('checked', true);
        updateMultiFilterButton(lrFilterFromMenu($menu));
    });
    $(document).on('click', '.ls-ms-menu .ls-ms-clear', function () {
        var $menu = $(this).closest('.ls-ms-menu');
        $menu.find('.ls-ms-cb').prop('checked', false);
        updateMultiFilterButton(lrFilterFromMenu($menu));
    });

    function syncExportAndResetLinks() {
        var tab = $('#lrActiveTabInput').val() || 'overview';
        var axis = $('#lrPivotAxisInput').val() || 'officer';
        var metric = $('#lrPivotMetricInput').val() || 'both';
        var baseUrl = <?= json_encode($reportsBaseUrl) ?>;
        $('#lrResetBtn').attr('href', baseUrl + '?tab=' + encodeURIComponent(tab));

        ['#lrExportXlsBtn', '#lrExportCsvBtn'].forEach(function (sel) {
            var $el = $(sel);
            if (!$el.length) return;
            var u = new URL($el.attr('href'), window.location.origin);
            u.searchParams.set('tab', tab);
            u.searchParams.set('pivot_axis', axis);
            u.searchParams.set('pivot_metric', metric);
            $el.attr('href', u.pathname + u.search);
        });
    }

    $('#lrReportTabs').on('click', '.ls-tab-btn', function () {
        var tab = $(this).attr('data-tab');
        if (!tab) return;
        $('#lrReportTabs .ls-tab-btn').removeClass('active');
        $(this).addClass('active');
        $('.lr-tab-pane').addClass('d-none');
        $('#lrPane_' + tab).removeClass('d-none');
        $('#lrActiveTabInput').val(tab);

        if (window.history && window.history.replaceState) {
            var u = new URL(window.location.href);
            u.searchParams.set('tab', tab);
            window.history.replaceState({}, '', u.pathname + u.search);
        }
        syncExportAndResetLinks();
        if ($.fn.dataTable) {
            $.fn.dataTable.tables({ visible: true, api: true }).columns.adjust();
        }
    });

    $('#lrPivotAxisSelect').on('change', function () {
        $('#lrPivotAxisInput').val($(this).val());
        $('#lrActiveTabInput').val('pivot');
        $('#lrFilterForm').trigger('submit');
    });

    if ($.fn.DataTable) {
        var dtOpts = {
            pageLength: 25,
            lengthMenu: [[10, 25, 50, 100, -1], [10, 25, 50, 100, 'All']],
            order: [],
            language: {
                search: '_INPUT_',
                searchPlaceholder: 'Filter rows...'
            }
        };
        ['#lrUserTable', '#lrRoleTable', '#lrTeamTable', '#lrManagerTable'].forEach(function (sel) {
            if ($(sel).length) {
                $(sel).DataTable(dtOpts);
            }
        });
    }
})();
</script>
<?php include __DIR__ . '/../../php_scripts/footer.php'; ?>
