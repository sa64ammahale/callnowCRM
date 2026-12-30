<?php

require_once __DIR__ . '/lead_common.php';
require_once __DIR__ . '/lead_sheet_service.php';

function canUseLeadsReportDsa(): bool
{
    return isSuperAdmin() || isAdmin();
}

function buildLeadsReportWhere(mysqli $link, array $filters = [], string $alias = 'l'): array
{
    $joins = "
        FROM " . tn('TBL_LEADS') . " {$alias}
        LEFT JOIN " . tn('TBL_MAIN') . " m ON m.ID = {$alias}.cust_id
        LEFT JOIN " . tn('TBL_USERS') . " u ON u.ID = {$alias}.assigned_to
        LEFT JOIN " . tn('TBL_TEAMS') . " t ON t.ID = COALESCE(NULLIF({$alias}.team_id, 0), u.TEAM_ID)
        LEFT JOIN " . tn('TBL_USERS') . " sup ON sup.ID = t.SUPERVISOR_ID
        LEFT JOIN " . tn('TBL_USERS') . " mgr ON mgr.ID = COALESCE(NULLIF(u.manager_id, 0), t.MANAGER_ID)
    ";

    $whereClauses = ['1=1'];
    $types = '';
    $values = [];

    $accessCondition = getLeadAccessCondition($link, $alias);
    if ($accessCondition !== null && $accessCondition !== '') {
        $whereClauses[] = $accessCondition;
    }

    $range = trim((string)($filters['range'] ?? 'this_month'));
    $from = trim((string)($filters['from'] ?? ''));
    $to = trim((string)($filters['to'] ?? ''));
    $dateCfg = getLeadDateFilterConfig($range, $from, $to, $alias);
    if (!empty($dateCfg['sql']) && $dateCfg['sql'] !== '1=1') {
        $whereClauses[] = $dateCfg['sql'];
    }

    appendLeadMultiFilterClauses($whereClauses, $types, $values, $filters);

    $locations = parseLeadFilterMultiValues($filters['location'] ?? $filters['login_location'] ?? null);
    if (!empty($locations)) {
        $ph = implode(', ', array_fill(0, count($locations), '?'));
        $whereClauses[] = "{$alias}.login_location IN ({$ph})";
        $types .= str_repeat('s', count($locations));
        $values = array_merge($values, $locations);
    }

    $dsas = parseLeadFilterMultiValues($filters['dsa'] ?? $filters['dsa_name'] ?? null);
    if (!empty($dsas) && canUseLeadsReportDsa()) {
        $ph = implode(', ', array_fill(0, count($dsas), '?'));
        $whereClauses[] = "{$alias}.dsa_name IN ({$ph})";
        $types .= str_repeat('s', count($dsas));
        $values = array_merge($values, $dsas);
    }

    $managerIds = parseLeadFilterMultiValues($filters['manager_id'] ?? null, true);
    if (!empty($managerIds)) {
        if (!isSuperAdmin()) {
            $normRole = function_exists('getNormalizedRole') ? getNormalizedRole((string)USER_ROLE) : (string)USER_ROLE;
            $allowedManagers = [];
            if ($normRole === 'Admin' && function_exists('getAdminAssignedManagerIds')) {
                $allowedManagers = getAdminAssignedManagerIds($link, (int)USER_ID);
            } elseif ($normRole === 'Manager') {
                $allowedManagers = [(int)USER_ID];
            } elseif ($normRole === 'Back Office' && function_exists('getBackOfficeManagerIds')) {
                $allowedManagers = getBackOfficeManagerIds($link, (int)USER_ID);
            }
            $managerIds = array_values(array_intersect($managerIds, array_map('intval', $allowedManagers)));
            if (empty($managerIds)) {
                $whereClauses[] = '1 = 0';
            }
        }
        if (!empty($managerIds)) {
            $ph = implode(', ', array_fill(0, count($managerIds), '?'));
            $whereClauses[] = "COALESCE(NULLIF(u.manager_id, 0), t.MANAGER_ID) IN ({$ph})";
            $types .= str_repeat('i', count($managerIds));
            $values = array_merge($values, $managerIds);
        }
    }

    $q = trim((string)($filters['q'] ?? $filters['search'] ?? ''));
    if ($q !== '') {
        $like = '%' . $q . '%';
        $dsaSearch = canUseLeadsReportDsa() ? "OR COALESCE({$alias}.dsa_name, '') LIKE ?" : '';
        $whereClauses[] = "(
            COALESCE(NULLIF(m.MAINDATABASE_NAME, ''), {$alias}.NAME, '') LIKE ?
            OR COALESCE(NULLIF(m.MAINDATABASE_MOBILE, ''), {$alias}.MOBILE, '') LIKE ?
            OR COALESCE(NULLIF(m.MAINDATABASE_COMPANY, ''), {$alias}.COMPANY_NAME, '') LIKE ?
            OR COALESCE({$alias}.login_bank_name, '') LIKE ?
            OR COALESCE({$alias}.bank_name, '') LIKE ?
            OR COALESCE({$alias}.loan_app_no, '') LIKE ?
            OR COALESCE({$alias}.promo_code, '') LIKE ?
            {$dsaSearch}
            OR COALESCE({$alias}.bank_rm_name, '') LIKE ?
            OR COALESCE(u.NAME, '') LIKE ?
        )";
        $searchFields = $dsaSearch === '' ? 9 : 10;
        $types .= str_repeat('s', $searchFields);
        for ($i = 0; $i < $searchFields; $i++) {
            $values[] = $like;
        }
    }

    return [
        'joins' => $joins,
        'where' => 'WHERE ' . implode(' AND ', $whereClauses),
        'where_clauses' => $whereClauses,
        'types' => $types,
        'values' => $values,
        'dateFilter' => $dateCfg,
    ];
}

function resolveLeadsReportPreviousPeriodFilters(array $filters): array
{
    $prev = $filters;
    $range = trim((string)($filters['range'] ?? 'this_month'));

    if ($range === 'this_month' || $range === '') {
        $prev['range'] = 'last_month';
        $prev['from'] = '';
        $prev['to'] = '';
        return $prev;
    }

    if ($range === 'today') {
        $prev['range'] = 'yesterday';
        $prev['from'] = '';
        $prev['to'] = '';
        return $prev;
    }

    if ($range === 'yesterday') {
        $d = date('Y-m-d', strtotime('-2 days'));
        $prev['range'] = 'custom';
        $prev['from'] = $d;
        $prev['to'] = $d;
        return $prev;
    }

    if ($range === 'last7') {
        $prev['range'] = 'custom';
        $prev['from'] = date('Y-m-d', strtotime('-13 days'));
        $prev['to'] = date('Y-m-d', strtotime('-7 days'));
        return $prev;
    }

    if ($range === 'last30') {
        $prev['range'] = 'custom';
        $prev['from'] = date('Y-m-d', strtotime('-59 days'));
        $prev['to'] = date('Y-m-d', strtotime('-30 days'));
        return $prev;
    }

    if ($range === 'last_month') {
        $prev['range'] = 'custom';
        $prev['from'] = date('Y-m-01', strtotime('first day of -2 months'));
        $prev['to'] = date('Y-m-t', strtotime('last day of -2 months'));
        return $prev;
    }

    if ($range === 'custom') {
        $fromTs = !empty($filters['from']) ? strtotime((string)$filters['from']) : false;
        $toTs = !empty($filters['to']) ? strtotime((string)$filters['to']) : false;
        if ($fromTs !== false && $toTs !== false && $toTs >= $fromTs) {
            $days = (int)round(($toTs - $fromTs) / 86400) + 1;
            $prev['from'] = date('Y-m-d', strtotime("-{$days} days", $fromTs));
            $prev['to'] = date('Y-m-d', strtotime('-1 day', $fromTs));
            return $prev;
        }
    }

    $prev['range'] = 'last_month';
    return $prev;
}

function fetchLeadsReportKpiSnapshot(mysqli $link, array $filters): array
{
    $q = buildLeadsReportWhere($link, $filters, 'l');
    $amtExpr = "CAST(COALESCE(NULLIF(REPLACE(l.loan_amount, ',', ''), ''), '0') AS DECIMAL(18,2))";

    $sql = "
        SELECT
            COUNT(*) AS total,
            SUM(CASE WHEN l.login_case_status IS NOT NULL AND l.login_case_status <> '' THEN 1 ELSE 0 END) AS login_count,
            SUM(CASE WHEN l.login_case_status = 'SANCTIONED' OR l.lead_status_new = 'SANCTIONED' THEN 1 ELSE 0 END) AS sanctioned,
            SUM(CASE WHEN l.login_case_status = 'DISBURSED' OR l.lead_status_new = 'DISBURSED' THEN 1 ELSE 0 END) AS disbursed_count,
            SUM(CASE WHEN l.login_case_status = 'DISBURSED' OR l.lead_status_new = 'DISBURSED' THEN {$amtExpr} ELSE 0 END) AS disbursed_volume,
            SUM(CASE WHEN l.login_case_status = 'REJECT' OR l.lead_stage_new = 'REJECT' OR l.lead_status_new = 'REJECT' THEN 1 ELSE 0 END) AS rejected_count,
            SUM(CASE WHEN l.lead_stage_new = 'REWORK' OR l.login_case_status = 'REWORK' OR l.rework_flag = 1 THEN 1 ELSE 0 END) AS rework_count
        {$q['joins']}
        {$q['where']}
    ";

    $rows = executePreparedLeadSheetQuery($link, $sql, $q['types'], $q['values']);
    $r = $rows[0] ?? [];

    return [
        'total' => (int)($r['total'] ?? 0),
        'login' => (int)($r['login_count'] ?? 0),
        'sanctioned' => (int)($r['sanctioned'] ?? 0),
        'disbursed_count' => (int)($r['disbursed_count'] ?? 0),
        'disbursed_volume' => (float)($r['disbursed_volume'] ?? 0),
        'rejected_count' => (int)($r['rejected_count'] ?? 0),
        'rework_count' => (int)($r['rework_count'] ?? 0),
    ];
}

function fetchLeadsReportKpisAndGrowth(mysqli $link, array $filters = []): array
{
    $current = fetchLeadsReportKpiSnapshot($link, $filters);

    $range = trim((string)($filters['range'] ?? 'this_month'));
    if ($range === 'all') {
        $previous = [
            'total' => 0,
            'login' => 0,
            'sanctioned' => 0,
            'disbursed_count' => 0,
            'disbursed_volume' => 0.0,
            'rejected_count' => 0,
            'rework_count' => 0,
        ];
    } else {
        $prevFilters = resolveLeadsReportPreviousPeriodFilters($filters);
        $previous = fetchLeadsReportKpiSnapshot($link, $prevFilters);
    }

    $growth = [];
    foreach ($current as $key => $currVal) {
        $prevVal = $previous[$key] ?? 0;
        $delta = $currVal - $prevVal;
        if ($prevVal > 0) {
            $pct = round(($delta / $prevVal) * 100, 1);
        } elseif ($currVal > 0) {
            $pct = 100.0;
        } else {
            $pct = 0.0;
        }
        $growth[$key] = [
            'delta' => is_float($currVal) ? (float)$delta : (int)$delta,
            'pct' => $pct,
        ];
    }

    return [
        'current' => $current,
        'previous' => $previous,
        'growth' => $growth,
    ];
}

function fetchLeadsReportStageCards(mysqli $link, array $filters = []): array
{
    $q = buildLeadsReportWhere($link, $filters, 'l');
    $amtExpr = "CAST(COALESCE(NULLIF(REPLACE(l.loan_amount, ',', ''), ''), '0') AS DECIMAL(18,2))";

    $sql = "
        SELECT
            CASE WHEN l.login_case_status IS NOT NULL AND l.login_case_status <> '' THEN 'login' ELSE 'sales' END AS board,
            CASE WHEN l.login_case_status IS NOT NULL AND l.login_case_status <> '' THEN l.login_case_status ELSE COALESCE(NULLIF(l.lead_stage_new, ''), 'NEW') END AS stage_key,
            COUNT(*) AS cnt,
            SUM({$amtExpr}) AS amt
        {$q['joins']}
        {$q['where']}
        GROUP BY board, stage_key
    ";

    $rows = executePreparedLeadSheetQuery($link, $sql, $q['types'], $q['values']);
    $bucketMap = [];
    $totalCount = 0;
    foreach ($rows as $r) {
        $b = (string)($r['board'] ?? 'sales');
        $sk = strtoupper((string)($r['stage_key'] ?? ''));
        $cnt = (int)($r['cnt'] ?? 0);
        $amt = (float)($r['amt'] ?? 0);
        $bucketMap[$b . ':' . $sk] = ['count' => $cnt, 'amount' => $amt];
        $totalCount += $cnt;
    }

    $stages = function_exists('getLeadConfiguredStages')
        ? getLeadConfiguredStages($link, null, true)
        : [];

    $cards = [];
    foreach ($stages as $st) {
        $b = strtolower((string)($st['board'] ?? 'sales'));
        $sk = strtoupper((string)($st['stage_key'] ?? ''));
        $bucket = $bucketMap[$b . ':' . $sk] ?? ['count' => 0, 'amount' => 0.0];
        $cnt = $bucket['count'];
        $amt = $bucket['amount'];
        $cards[] = [
            'board' => $b,
            'stage_key' => $sk,
            'display_label' => (string)($st['display_label'] ?? $sk),
            'color_hex' => (string)($st['color_hex'] ?? '#64748B'),
            'badge_class' => (string)($st['badge_class'] ?? 'bg-secondary'),
            'icon' => (string)($st['icon'] ?? 'bi-circle'),
            'count' => $cnt,
            'pct' => $totalCount > 0 ? round(($cnt / $totalCount) * 100, 1) : 0.0,
            'amount' => $amt,
            'amount_formatted' => formatLeadInrExact($amt),
        ];
    }

    return $cards;
}

function fetchLeadsReportByDimension(mysqli $link, string $dim, array $filters = []): array
{
    $dim = strtolower(trim($dim));
    $dimConfig = match ($dim) {
        'role' => [
            'key' => "COALESCE(NULLIF(u.ROLE, ''), 'Unassigned')",
            'label' => "COALESCE(NULLIF(u.ROLE, ''), 'Unassigned')",
        ],
        'team' => [
            'key' => "COALESCE(t.ID, 0)",
            'label' => "COALESCE(NULLIF(t.NAME, ''), NULLIF(t.TEAM_NAME, ''), 'No Team')",
        ],
        'manager' => [
            'key' => "COALESCE(mgr.ID, 0)",
            'label' => "COALESCE(NULLIF(mgr.NAME, ''), 'Unassigned')",
        ],
        default => [
            'key' => "COALESCE(u.ID, 0)",
            'label' => "COALESCE(NULLIF(u.NAME, ''), 'Unassigned')",
        ],
    };

    $q = buildLeadsReportWhere($link, $filters, 'l');
    $amtExpr = "CAST(COALESCE(NULLIF(REPLACE(l.loan_amount, ',', ''), ''), '0') AS DECIMAL(18,2))";

    $sql = "
        SELECT
            {$dimConfig['key']} AS dim_key,
            {$dimConfig['label']} AS dim_label,
            COUNT(*) AS total,
            SUM(CASE WHEN l.login_case_status IS NULL OR l.login_case_status = '' OR l.login_case_status = 'REWORK' THEN 1 ELSE 0 END) AS sales_count,
            SUM(CASE WHEN l.login_case_status IS NOT NULL AND l.login_case_status <> '' THEN 1 ELSE 0 END) AS login_count,
            SUM(CASE WHEN l.login_case_status = 'SANCTIONED' OR l.lead_status_new = 'SANCTIONED' THEN 1 ELSE 0 END) AS sanctioned_count,
            SUM(CASE WHEN l.login_case_status = 'DISBURSED' OR l.lead_status_new = 'DISBURSED' THEN 1 ELSE 0 END) AS disbursed_count,
            SUM(CASE WHEN l.login_case_status = 'DISBURSED' OR l.lead_status_new = 'DISBURSED' THEN {$amtExpr} ELSE 0 END) AS disbursed_volume,
            SUM(CASE WHEN l.login_case_status = 'REJECT' OR l.lead_stage_new = 'REJECT' OR l.lead_status_new = 'REJECT' THEN 1 ELSE 0 END) AS rejected_count,
            SUM(CASE WHEN l.lead_stage_new = 'REWORK' OR l.login_case_status = 'REWORK' OR l.rework_flag = 1 THEN 1 ELSE 0 END) AS rework_count,
            SUM({$amtExpr}) AS total_amount
        {$q['joins']}
        {$q['where']}
        GROUP BY dim_key, dim_label
        ORDER BY disbursed_volume DESC, total DESC, dim_label ASC
    ";

    $rows = executePreparedLeadSheetQuery($link, $sql, $q['types'], $q['values']);
    $out = [];
    foreach ($rows as $r) {
        $total = (int)($r['total'] ?? 0);
        $disbCount = (int)($r['disbursed_count'] ?? 0);
        $out[] = [
            'key' => $r['dim_key'],
            'label' => (string)($r['dim_label'] ?? 'Unassigned'),
            'total' => $total,
            'sales_count' => (int)($r['sales_count'] ?? 0),
            'login_count' => (int)($r['login_count'] ?? 0),
            'sanctioned_count' => (int)($r['sanctioned_count'] ?? 0),
            'disbursed_count' => $disbCount,
            'disbursed_volume' => (float)($r['disbursed_volume'] ?? 0),
            'rejected_count' => (int)($r['rejected_count'] ?? 0),
            'rework_count' => (int)($r['rework_count'] ?? 0),
            'total_amount' => (float)($r['total_amount'] ?? 0),
            'conversion_pct' => $total > 0 ? round(($disbCount / $total) * 100, 1) : 0.0,
        ];
    }

    return $out;
}

function fetchLeadsReportPivot(mysqli $link, string $rowAxis, array $filters = []): array
{
    $stageColumns = ['LOGIN_QUEUE', 'REWORK', 'LOGIN', 'HOLD', 'PENDING', 'BANK_UNDERWRITING', 'SANCTIONED', 'DISBURSED', 'REJECT'];
    $rowAxis = strtolower(trim($rowAxis));
    if ($rowAxis === 'dsa' && !canUseLeadsReportDsa()) {
        $rowAxis = 'officer';
    }

    $axisConfig = match ($rowAxis) {
        'team' => [
            'key' => "COALESCE(t.ID, 0)",
            'label' => "COALESCE(NULLIF(t.NAME, ''), NULLIF(t.TEAM_NAME, ''), 'No Team')",
        ],
        'manager' => [
            'key' => "COALESCE(mgr.ID, 0)",
            'label' => "COALESCE(NULLIF(mgr.NAME, ''), 'Unassigned')",
        ],
        'bank' => [
            'key' => "COALESCE(NULLIF(l.login_bank_name, ''), NULLIF(l.bank_name, ''), 'Unspecified')",
            'label' => "COALESCE(NULLIF(l.login_bank_name, ''), NULLIF(l.bank_name, ''), 'Unspecified')",
        ],
        'loan_type' => [
            'key' => "COALESCE(NULLIF(l.loan_type, ''), 'Unspecified')",
            'label' => "COALESCE(NULLIF(l.loan_type, ''), 'Unspecified')",
        ],
        'location' => [
            'key' => "COALESCE(NULLIF(l.login_location, ''), 'Unspecified')",
            'label' => "COALESCE(NULLIF(l.login_location, ''), 'Unspecified')",
        ],
        'dsa' => [
            'key' => "COALESCE(NULLIF(l.dsa_name, ''), 'Direct / Unspecified')",
            'label' => "COALESCE(NULLIF(l.dsa_name, ''), 'Direct / Unspecified')",
        ],
        default => [
            'key' => "COALESCE(u.ID, 0)",
            'label' => "COALESCE(NULLIF(u.NAME, ''), 'Unassigned')",
        ],
    };

    $q = buildLeadsReportWhere($link, $filters, 'l');
    $stagePh = "'" . implode("','", $stageColumns) . "'";
    $whereSql = $q['where'] . " AND l.login_case_status IN ({$stagePh})";
    $amtExpr = "CAST(COALESCE(NULLIF(REPLACE(l.loan_amount, ',', ''), ''), '0') AS DECIMAL(18,2))";

    $sql = "
        SELECT
            {$axisConfig['key']} AS row_key,
            {$axisConfig['label']} AS row_label,
            l.login_case_status AS stage_col,
            COUNT(*) AS cnt,
            SUM({$amtExpr}) AS amt
        {$q['joins']}
        {$whereSql}
        GROUP BY row_key, row_label, stage_col
        ORDER BY row_label ASC
    ";

    $rawRows = executePreparedLeadSheetQuery($link, $sql, $q['types'], $q['values']);

    $emptyCells = [];
    foreach ($stageColumns as $col) {
        $emptyCells[$col] = ['count' => 0, 'amount' => 0.0];
    }

    $grouped = [];
    $grandCells = $emptyCells;
    $grandTotalCount = 0;
    $grandTotalAmount = 0.0;

    foreach ($rawRows as $r) {
        $rk = (string)$r['row_key'];
        $rl = (string)$r['row_label'];
        $sc = strtoupper((string)$r['stage_col']);
        if (!isset($emptyCells[$sc])) {
            continue;
        }

        if (!isset($grouped[$rk])) {
            $grouped[$rk] = [
                'key' => $r['row_key'],
                'label' => $rl,
                'cells' => $emptyCells,
                'total' => ['count' => 0, 'amount' => 0.0],
            ];
        }

        $cnt = (int)($r['cnt'] ?? 0);
        $amt = (float)($r['amt'] ?? 0);

        $grouped[$rk]['cells'][$sc]['count'] += $cnt;
        $grouped[$rk]['cells'][$sc]['amount'] += $amt;
        $grouped[$rk]['total']['count'] += $cnt;
        $grouped[$rk]['total']['amount'] += $amt;

        $grandCells[$sc]['count'] += $cnt;
        $grandCells[$sc]['amount'] += $amt;
        $grandTotalCount += $cnt;
        $grandTotalAmount += $amt;
    }

    $pivotRows = array_values($grouped);
    usort($pivotRows, static function (array $a, array $b): int {
        return $b['total']['amount'] <=> $a['total']['amount']
            ?: $b['total']['count'] <=> $a['total']['count']
            ?: strcmp($a['label'], $b['label']);
    });

    return [
        'columns' => $stageColumns,
        'rows' => $pivotRows,
        'grand_total' => [
            'cells' => $grandCells,
            'total' => [
                'count' => $grandTotalCount,
                'amount' => $grandTotalAmount,
            ],
        ],
    ];
}

function fetchConnectorLeadReport(mysqli $link, array $filters, ?array $onlyConnectorIds = null): array
{
    if (function_exists('ensureConnectorSchema')) {
        ensureConnectorSchema($link);
    }
    $allowed = null;
    if ($onlyConnectorIds !== null) {
        $allowed = array_values(array_unique(array_filter(array_map('intval', $onlyConnectorIds), static function (int $id): bool {
            return $id > 0;
        })));
        if ($allowed === []) {
            return ['connectors' => [], 'leads' => []];
        }
    }
    $byId = [];
    $accounts = function_exists('listConnectorAccounts') ? listConnectorAccounts($link) : [];
    foreach ($accounts as $account) {
        $id = (int)$account['user_id'];
        if ($allowed !== null && !in_array($id, $allowed, true)) {
            continue;
        }
        $byId[$id] = [
            'user_id' => $id,
            'name' => (string)$account['NAME'],
            'files' => 0,
            'open' => 0,
            'queue' => 0,
            'sanctioned' => 0,
            'disbursed' => 0,
            'rejected' => 0,
            'total_amount' => 0.0,
            'sanctioned_amount' => 0.0,
            'disbursed_amount' => 0.0,
        ];
    }
    $dateCfg = getLeadDateFilterConfig((string)($filters['range'] ?? 'this_month'), (string)($filters['from'] ?? ''), (string)($filters['to'] ?? ''), 'l');
    $where = ['l.connector_user_id IS NOT NULL', 'l.connector_user_id <> 0'];
    $types = '';
    $values = [];
    if ($allowed !== null) {
        $where[] = 'l.connector_user_id IN (' . implode(',', $allowed) . ')';
    }
    if (!empty($dateCfg['sql']) && $dateCfg['sql'] !== '1=1') {
        $where[] = $dateCfg['sql'];
    }
    if (function_exists('appendLeadMultiFilterClauses')) {
        appendLeadMultiFilterClauses($where, $types, $values, $filters);
    }
    $amtExpr = "CAST(COALESCE(NULLIF(REGEXP_REPLACE(COALESCE(l.loan_amount, ''), '[^0-9.]', ''), ''), '0') AS DECIMAL(18,2))";
    $sql = "SELECT l.lead_id, l.connector_user_id, l.NAME, l.MOBILE, l.lead_stage_new, l.lead_status_new, l.login_case_status, l.connector_payout_percent, {$amtExpr} AS loan_amount_num, u.NAME AS connector_name
            FROM " . tn('TBL_LEADS') . " l
            INNER JOIN " . tn('TBL_USERS') . " u ON u.ID = l.connector_user_id
            LEFT JOIN " . tn('TBL_USERS') . " asg ON asg.ID = l.assigned_to
            LEFT JOIN " . tn('TBL_TEAMS') . " t ON t.ID = COALESCE(NULLIF(l.team_id, 0), asg.TEAM_ID)
            WHERE " . implode(' AND ', $where) . "
            ORDER BY u.NAME, l.lead_id DESC";
    $rows = executePreparedLeadSheetQuery($link, $sql, $types, $values);
    $leads = [];
    $stageLabels = function_exists('connectorStageOptions') ? connectorStageOptions() : [];
    foreach ($rows as $row) {
        $cid = (int)$row['connector_user_id'];
        if (!isset($byId[$cid])) {
            $byId[$cid] = [
                'user_id' => $cid,
                'name' => (string)$row['connector_name'],
                'files' => 0,
                'open' => 0,
                'queue' => 0,
                'sanctioned' => 0,
                'disbursed' => 0,
                'rejected' => 0,
                'total_amount' => 0.0,
                'sanctioned_amount' => 0.0,
                'disbursed_amount' => 0.0,
            ];
        }
        $key = function_exists('connectorLeadStageKey') ? connectorLeadStageKey($row) : strtoupper((string)($row['lead_stage_new'] ?? 'NEW'));
        $caseStatus = strtoupper(trim((string)($row['login_case_status'] ?? '')));
        $newStatus = strtoupper(trim((string)($row['lead_status_new'] ?? '')));
        $salesStage = strtoupper(trim((string)($row['lead_stage_new'] ?? '')));
        $isDisbursed = ($caseStatus === 'DISBURSED' || $newStatus === 'DISBURSED');
        $isSanctioned = ($caseStatus === 'SANCTIONED' || $newStatus === 'SANCTIONED');
        $isRejected = ($caseStatus === 'REJECT' || $salesStage === 'REJECT' || $newStatus === 'REJECT');
        $amt = (float)($row['loan_amount_num'] ?? 0);

        $byId[$cid]['files']++;
        $byId[$cid]['total_amount'] += $amt;
        if ($isDisbursed) {
            $byId[$cid]['disbursed']++;
            $byId[$cid]['disbursed_amount'] += $amt;
        } elseif ($isRejected) {
            $byId[$cid]['rejected']++;
        } else {
            $byId[$cid]['open']++;
            if ($key === 'LOGIN_QUEUE') {
                $byId[$cid]['queue']++;
            }
            if ($isSanctioned) {
                $byId[$cid]['sanctioned']++;
                $byId[$cid]['sanctioned_amount'] += $amt;
            }
        }
        $leads[] = [
            'lead_id' => (int)$row['lead_id'],
            'connector_name' => (string)$row['connector_name'],
            'name' => (string)($row['NAME'] ?? ''),
            'mobile' => (string)($row['MOBILE'] ?? ''),
            'stage' => (string)($stageLabels[$key] ?? $key),
            'payout' => number_format((float)($row['connector_payout_percent'] ?? 0), 2),
        ];
    }
    $connectors = array_values($byId);
    usort($connectors, static function (array $a, array $b): int {
        return $b['disbursed_amount'] <=> $a['disbursed_amount']
            ?: $b['total_amount'] <=> $a['total_amount']
            ?: strcasecmp((string)$a['name'], (string)$b['name']);
    });
    return ['connectors' => $connectors, 'leads' => $leads];
}
