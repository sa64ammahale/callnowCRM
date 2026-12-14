<?php

function buildLeadSheetTabCondition(string $tab, string $mode = 'all'): string
{
    $tab = strtolower(trim($tab));
    $mode = strtolower(trim($mode));
    return match ($tab) {
        'sales_all' => "(l.login_case_status IS NULL OR l.login_case_status = '' OR l.login_case_status = 'REWORK')",
        'sales_new' => "(l.login_case_status IS NULL OR l.login_case_status = '') AND COALESCE(NULLIF(l.lead_stage_new,''),'NEW') = 'NEW'",
        'sales_followup' => "(l.login_case_status IS NULL OR l.login_case_status = '') AND l.lead_stage_new = 'FOLLOWUP'",
        'sales_doc_pickup' => "(l.login_case_status IS NULL OR l.login_case_status = '') AND l.lead_stage_new = 'DOC_PICKUP'",
        'sales_rejected' => "(l.login_case_status IS NULL OR l.login_case_status = '') AND l.lead_stage_new = 'REJECT'",
        'login_all' => "(l.login_case_status IS NOT NULL AND l.login_case_status <> '' AND l.login_case_status <> 'REWORK')",
        'login_queue' => "l.login_case_status = 'LOGIN_QUEUE'",
        'rework' => $mode === 'sales'
            ? "(l.login_case_status = 'REWORK' OR ((l.login_case_status IS NULL OR l.login_case_status = '') AND (l.lead_stage_new = 'REWORK' OR l.rework_flag = 1)))"
            : "(l.login_case_status = 'REWORK' OR (l.rework_flag = 1 AND (l.login_case_status IS NULL OR l.login_case_status NOT IN ('DISBURSED', 'REJECT'))))",
        'login_cases' => "l.login_case_status IN ('LOGIN', 'HOLD', 'PENDING', 'BANK_UNDERWRITING', 'SANCTIONED')",
        'disbursed' => "l.login_case_status = 'DISBURSED'",
        'rejected' => $mode === 'sales' ? "l.lead_stage_new = 'REJECT'" : "l.login_case_status = 'REJECT'",
        'sanctioned' => "l.login_case_status = 'SANCTIONED'",
        'hold_abnd' => "l.login_case_status = 'HOLD'",
        default => '1=1',
    };
}

function formatLeadTsaDisplay(?string $officerName, ?string $supervisorName, int $officerId = 0, int $supervisorId = 0): string
{
    $officer = trim((string)$officerName);
    $supervisor = trim((string)$supervisorName);
    if ($officer === '') {
        return 'Unassigned';
    }
    if ($supervisor !== '' && ($supervisorId <= 0 || $supervisorId !== $officerId)) {
        return $officer . ' (' . $supervisor . ')';
    }
    return $officer;
}

function resolveLeadSheetStatusDisplay(array $row): array
{
    $caseStatus = strtoupper(trim((string)($row['login_case_status'] ?? '')));
    $salesStage = strtoupper(trim((string)($row['lead_stage_new'] ?? 'NEW')));
    $legacyStatus = strtoupper(trim((string)($row['lead_status_new'] ?? 'LEAD')));

    if ($caseStatus !== '' && function_exists('loginCaseStatusMeta')) {
        $meta = loginCaseStatusMeta();
        if (isset($meta[$caseStatus])) {
            return [
                'key' => $caseStatus,
                'label' => $meta[$caseStatus]['label'],
                'badge_class' => $meta[$caseStatus]['badge_class'],
                'color_hex' => $meta[$caseStatus]['color_hex'] ?? '#64748B',
            ];
        }
    }

    $stageKey = $salesStage !== '' ? $salesStage : $legacyStatus;
    if (function_exists('leadSalesStageMeta')) {
        $salesMeta = leadSalesStageMeta();
        if (isset($salesMeta[$stageKey])) {
            return [
                'key' => $stageKey,
                'label' => $salesMeta[$stageKey]['label'],
                'badge_class' => $salesMeta[$stageKey]['badge_class'],
                'color_hex' => $salesMeta[$stageKey]['color_hex'] ?? '#2563EB',
            ];
        }
    }

    return [
        'key' => $legacyStatus,
        'label' => $legacyStatus,
        'badge_class' => leadStatusBadgeClass($legacyStatus),
        'color_hex' => '#64748B',
    ];
}

function formatLeadInrCompact(float $amount): string
{
    if ($amount >= 10000000) {
        return '₹' . number_format($amount / 10000000, 2) . ' Cr';
    }
    if ($amount >= 100000) {
        return '₹' . number_format($amount / 100000, 2) . ' L';
    }
    return '₹' . number_format($amount, 0);
}

function formatLeadInrExact(float $amount): string
{
    $isNegative = $amount < 0;
    $abs = abs($amount);
    $rounded = round($abs, 2);
    $whole = (int)floor($rounded + 1e-9);
    $paise = (int)round(($rounded - $whole) * 100);
    if ($paise >= 100) {
        $whole++;
        $paise -= 100;
    }

    $str = (string)$whole;
    if (strlen($str) > 3) {
        $last3 = substr($str, -3);
        $rest = substr($str, 0, -3);
        $rest = preg_replace('/\B(?=(\d{2})+(?!\d))/', ',', $rest);
        $formatted = $rest . ',' . $last3;
    } else {
        $formatted = $str;
    }

    if ($paise > 0) {
        $formatted .= '.' . str_pad((string)$paise, 2, '0', STR_PAD_LEFT);
    }

    return ($isNegative ? '-₹' : '₹') . $formatted;
}

function leadLoanAmountExpr(string $alias = 'l'): string
{
    $expr = "COALESCE({$alias}.loan_amount, '')";
    foreach (['₹', ',', ' ', 'Rs.', 'RS.', 'rs.', 'Rs', 'RS', 'INR', 'inr'] as $token) {
        $expr = "REPLACE({$expr}, '" . $token . "', '')";
    }
    return "COALESCE(CAST(NULLIF({$expr}, '') AS DECIMAL(18,2)), 0)";
}

function leadKpiWithVolumes(array $counts, array $row, array $volumeKeys): array
{
    foreach ($volumeKeys as $key) {
        $vol = (float)($row[$key] ?? 0);
        $counts[$key] = $vol;
        $counts[$key . '_formatted'] = formatLeadInrExact($vol);
    }
    return $counts;
}

function fetchLeadSheetKpiSummaryFromWhere(mysqli $link, string $joins, string $baseSqlWhere, string $baseTypes, array $baseValues, string $mode = 'all'): array
{
    $mode = strtolower(trim($mode));
    $amt = leadLoanAmountExpr('l');
    if ($mode === 'sales') {
        $condNew = buildLeadSheetTabCondition('sales_new', 'sales');
        $condFollowup = buildLeadSheetTabCondition('sales_followup', 'sales');
        $condDoc = buildLeadSheetTabCondition('sales_doc_pickup', 'sales');
        $condRework = buildLeadSheetTabCondition('rework', 'sales');
        $condRej = buildLeadSheetTabCondition('sales_rejected', 'sales');

        $rows = executePreparedLeadSheetQuery(
            $link,
            "SELECT
                COUNT(*) AS total_leads,
                SUM({$amt}) AS total_volume,
                SUM(CASE WHEN {$condNew} THEN 1 ELSE 0 END) AS sales_new,
                SUM(CASE WHEN {$condNew} THEN {$amt} ELSE 0 END) AS sales_new_volume,
                SUM(CASE WHEN {$condFollowup} THEN 1 ELSE 0 END) AS sales_followup,
                SUM(CASE WHEN {$condFollowup} THEN {$amt} ELSE 0 END) AS sales_followup_volume,
                SUM(CASE WHEN {$condDoc} THEN 1 ELSE 0 END) AS sales_doc_pickup,
                SUM(CASE WHEN {$condDoc} THEN {$amt} ELSE 0 END) AS sales_doc_pickup_volume,
                SUM(CASE WHEN {$condRework} THEN 1 ELSE 0 END) AS rework,
                SUM(CASE WHEN {$condRework} THEN {$amt} ELSE 0 END) AS rework_volume,
                SUM(CASE WHEN {$condRej} THEN 1 ELSE 0 END) AS sales_rejected,
                SUM(CASE WHEN {$condRej} THEN {$amt} ELSE 0 END) AS sales_rejected_volume
             {$joins}
             {$baseSqlWhere}",
            $baseTypes,
            $baseValues
        );
        $r = $rows[0] ?? [];
        return leadKpiWithVolumes([
            'total' => (int)($r['total_leads'] ?? 0),
            'sales_new' => (int)($r['sales_new'] ?? 0),
            'sales_followup' => (int)($r['sales_followup'] ?? 0),
            'sales_doc_pickup' => (int)($r['sales_doc_pickup'] ?? 0),
            'rework' => (int)($r['rework'] ?? 0),
            'sales_rejected' => (int)($r['sales_rejected'] ?? 0),
        ], $r, [
            'total_volume',
            'sales_new_volume',
            'sales_followup_volume',
            'sales_doc_pickup_volume',
            'rework_volume',
            'sales_rejected_volume',
        ]);
    }

    $tabCondQueue = buildLeadSheetTabCondition('login_queue', $mode);
    $tabCondRework = buildLeadSheetTabCondition('rework', $mode);
    $tabCondDisb = buildLeadSheetTabCondition('disbursed', $mode);
    $tabCondRej = buildLeadSheetTabCondition('rejected', $mode);
    $condUw = "l.login_case_status IN ('LOGIN', 'HOLD', 'PENDING', 'BANK_UNDERWRITING')";
    $condSanc = "l.login_case_status = 'SANCTIONED'";

    $rows = executePreparedLeadSheetQuery(
        $link,
        "SELECT
            COUNT(*) AS total_leads,
            SUM({$amt}) AS total_volume,
            SUM(CASE WHEN {$tabCondQueue} THEN 1 ELSE 0 END) AS login_queue,
            SUM(CASE WHEN {$tabCondQueue} THEN {$amt} ELSE 0 END) AS login_queue_volume,
            SUM(CASE WHEN {$tabCondRework} THEN 1 ELSE 0 END) AS rework,
            SUM(CASE WHEN {$tabCondRework} THEN {$amt} ELSE 0 END) AS rework_volume,
            SUM(CASE WHEN {$condUw} THEN 1 ELSE 0 END) AS in_login_uw,
            SUM(CASE WHEN {$condUw} THEN {$amt} ELSE 0 END) AS in_login_uw_volume,
            SUM(CASE WHEN {$condSanc} THEN 1 ELSE 0 END) AS sanctioned,
            SUM(CASE WHEN {$condSanc} THEN {$amt} ELSE 0 END) AS sanctioned_volume,
            SUM(CASE WHEN {$tabCondDisb} THEN 1 ELSE 0 END) AS disbursed,
            SUM(CASE WHEN {$tabCondDisb} THEN {$amt} ELSE 0 END) AS disbursed_volume,
            SUM(CASE WHEN {$tabCondRej} THEN 1 ELSE 0 END) AS rejected,
            SUM(CASE WHEN {$tabCondRej} THEN {$amt} ELSE 0 END) AS rejected_volume
         {$joins}
         {$baseSqlWhere}",
        $baseTypes,
        $baseValues
    );

    $r = $rows[0] ?? [];

    return leadKpiWithVolumes([
        'total' => (int)($r['total_leads'] ?? 0),
        'login_queue' => (int)($r['login_queue'] ?? 0),
        'rework' => (int)($r['rework'] ?? 0),
        'in_login_uw' => (int)($r['in_login_uw'] ?? 0),
        'sanctioned' => (int)($r['sanctioned'] ?? 0),
        'disbursed' => (int)($r['disbursed'] ?? 0),
        'rejected' => (int)($r['rejected'] ?? 0),
    ], $r, [
        'total_volume',
        'login_queue_volume',
        'rework_volume',
        'in_login_uw_volume',
        'sanctioned_volume',
        'disbursed_volume',
        'rejected_volume',
    ]);
}

function fetchLeadSheetKpiSummary(mysqli $link, string $range = 'all', string $from = '', string $to = ''): array
{
    $joins = "
        FROM " . tn('TBL_LEADS') . " l
        LEFT JOIN " . tn('TBL_MAIN') . " m ON m.ID = l.cust_id
        LEFT JOIN " . tn('TBL_USERS') . " u ON u.ID = l.assigned_to
    ";
    $baseWhere = ['1=1'];
    $accessCondition = getLeadAccessCondition($link, 'l');
    if ($accessCondition !== null && $accessCondition !== '') {
        $baseWhere[] = $accessCondition;
    }

    if ($mode === 'sales') {
        $baseWhere[] = "(l.login_case_status IS NULL OR l.login_case_status = '' OR l.login_case_status = 'REWORK')";
    } elseif ($mode === 'login') {
        $baseWhere[] = "(l.login_case_status IS NOT NULL AND l.login_case_status <> '' AND l.login_case_status <> 'REWORK')";
    }
    if ($range !== '' && $range !== 'all') {
        $dateConfig = getLeadDateFilterConfig($range, $from, $to, 'l');
        if (!empty($dateConfig['sql']) && $dateConfig['sql'] !== '1=1') {
            $baseWhere[] = $dateConfig['sql'];
        }
    }
    $baseSqlWhere = 'WHERE ' . implode(' AND ', $baseWhere);
    return fetchLeadSheetKpiSummaryFromWhere($link, $joins, $baseSqlWhere, '', []);
}

function executePreparedLeadSheetQuery(mysqli $link, string $sql, string $types, array $values): array
{
    $stmt = mysqli_prepare($link, $sql);
    if (!$stmt) {
        return [];
    }
    if ($types !== '' && !empty($values)) {
        mysqli_stmt_bind_param($stmt, $types, ...$values);
    }
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    $rows = $res ? mysqli_fetch_all($res, MYSQLI_ASSOC) : [];
    mysqli_stmt_close($stmt);
    return $rows;
}

function fetchLeadSheetDataset(mysqli $link, array $params): array
{
    $mode = strtolower(trim((string)($params['mode'] ?? 'all')));
    if (!in_array($mode, ['sales', 'login', 'all'], true)) {
        $mode = 'all';
    }
    $tab = strtolower(trim((string)($params['tab'] ?? 'all')));
    $search = trim((string)($params['search'] ?? ''));
    $range = trim((string)($params['range'] ?? 'this_month'));
    $from = trim((string)($params['from'] ?? ''));
    $to = trim((string)($params['to'] ?? ''));
    $start = max(0, (int)($params['start'] ?? 0));
    $length = (int)($params['length'] ?? 25);
    $orderCol = trim((string)($params['order_col'] ?? 'updated_at'));
    $orderDir = strtoupper(trim((string)($params['order_dir'] ?? 'DESC'))) === 'ASC' ? 'ASC' : 'DESC';

    $joins = "
        FROM " . tn('TBL_LEADS') . " l
        LEFT JOIN " . tn('TBL_MAIN') . " m ON m.ID = l.cust_id
        LEFT JOIN " . tn('TBL_USERS') . " u ON u.ID = l.assigned_to
        LEFT JOIN " . tn('TBL_TEAMS') . " t ON t.ID = COALESCE(NULLIF(l.team_id, 0), u.TEAM_ID)
        LEFT JOIN " . tn('TBL_USERS') . " sup ON sup.ID = t.SUPERVISOR_ID
    ";

    $baseWhere = ['1=1'];
    $baseTypes = '';
    $baseValues = [];

    $accessCondition = getLeadAccessCondition($link, 'l');
    if ($accessCondition !== null && $accessCondition !== '') {
        $baseWhere[] = $accessCondition;
    }

    if ($mode === 'sales') {
        $baseWhere[] = "(l.login_case_status IS NULL OR l.login_case_status = '' OR l.login_case_status = 'REWORK')";
    } elseif ($mode === 'login') {
        $baseWhere[] = "(l.login_case_status IS NOT NULL AND l.login_case_status <> '' AND l.login_case_status <> 'REWORK')";
    }

    if ($range !== '' && $range !== 'all') {
        $dateConfig = getLeadDateFilterConfig($range, $from, $to, 'l');
        if (!empty($dateConfig['sql']) && $dateConfig['sql'] !== '1=1') {
            $baseWhere[] = $dateConfig['sql'];
        }
    }

    $facetWhere = $baseWhere;
    $facetTypes = $baseTypes;
    $facetValues = $baseValues;

    appendLeadMultiFilterClauses($facetWhere, $facetTypes, $facetValues, $params, $mode);

    $countWhere = $facetWhere;
    $countTypes = $facetTypes;
    $countValues = $facetValues;

    if ($search !== '') {
        $like = '%' . $search . '%';
        $facetWhere[] = "(
            COALESCE(NULLIF(m.MAINDATABASE_NAME, ''), l.NAME, '') LIKE ?
            OR COALESCE(NULLIF(m.MAINDATABASE_MOBILE, ''), l.MOBILE, '') LIKE ?
            OR COALESCE(NULLIF(m.MAINDATABASE_COMPANY, ''), l.COMPANY_NAME, '') LIKE ?
            OR COALESCE(l.login_bank_name, '') LIKE ?
            OR COALESCE(l.bank_name, '') LIKE ?
            OR COALESCE(l.loan_app_no, '') LIKE ?
            OR COALESCE(l.promo_code, '') LIKE ?
            OR COALESCE(l.remarks, '') LIKE ?
            OR COALESCE(l.dsa_name, '') LIKE ?
            OR COALESCE(l.bank_rm_name, '') LIKE ?
            OR COALESCE(u.NAME, '') LIKE ?
            OR COALESCE(sup.NAME, '') LIKE ?
            OR CAST(l.lead_id AS CHAR) = ?
        )";
        $facetTypes .= str_repeat('s', 13);
        for ($i = 0; $i < 12; $i++) {
            $facetValues[] = $like;
        }
        $facetValues[] = $search;
    }

    $baseSqlWhere = 'WHERE ' . implode(' AND ', $baseWhere);
    $countSqlWhere = 'WHERE ' . implode(' AND ', $countWhere);
    $facetSqlWhere = 'WHERE ' . implode(' AND ', $facetWhere);

    $totalRows = executePreparedLeadSheetQuery(
        $link,
        "SELECT COUNT(*) AS cnt {$joins} {$baseSqlWhere}",
        $baseTypes,
        $baseValues
    );
    $recordsTotal = (int)($totalRows[0]['cnt'] ?? 0);

    if ($mode === 'sales') {
        $condSalesAll = buildLeadSheetTabCondition('sales_all', 'sales');
        $condSalesNew = buildLeadSheetTabCondition('sales_new', 'sales');
        $condSalesFollowup = buildLeadSheetTabCondition('sales_followup', 'sales');
        $condSalesDoc = buildLeadSheetTabCondition('sales_doc_pickup', 'sales');
        $condSalesRework = buildLeadSheetTabCondition('rework', 'sales');
        $condSalesRej = buildLeadSheetTabCondition('sales_rejected', 'sales');

        $tabCountRows = executePreparedLeadSheetQuery(
            $link,
            "SELECT
                SUM(CASE WHEN {$condSalesAll} THEN 1 ELSE 0 END) AS cnt_sales_all,
                SUM(CASE WHEN {$condSalesNew} THEN 1 ELSE 0 END) AS cnt_sales_new,
                SUM(CASE WHEN {$condSalesFollowup} THEN 1 ELSE 0 END) AS cnt_sales_followup,
                SUM(CASE WHEN {$condSalesDoc} THEN 1 ELSE 0 END) AS cnt_sales_doc_pickup,
                SUM(CASE WHEN {$condSalesRework} THEN 1 ELSE 0 END) AS cnt_rework,
                SUM(CASE WHEN {$condSalesRej} THEN 1 ELSE 0 END) AS cnt_sales_rejected
             {$joins}
             {$countSqlWhere}",
            $countTypes,
            $countValues
        );
        $tc = $tabCountRows[0] ?? [];
        $tabCounts = [
            'sales_all' => (int)($tc['cnt_sales_all'] ?? 0),
            'sales_new' => (int)($tc['cnt_sales_new'] ?? 0),
            'sales_followup' => (int)($tc['cnt_sales_followup'] ?? 0),
            'sales_doc_pickup' => (int)($tc['cnt_sales_doc_pickup'] ?? 0),
            'rework' => (int)($tc['cnt_rework'] ?? 0),
            'sales_rejected' => (int)($tc['cnt_sales_rejected'] ?? 0),
        ];
    } elseif ($mode === 'login') {
        $condLoginAll = buildLeadSheetTabCondition('login_all', 'login');
        $tabCondQueue = buildLeadSheetTabCondition('login_queue', 'login');
        $tabCondRework = buildLeadSheetTabCondition('rework', 'login');
        $tabCondCases = buildLeadSheetTabCondition('login_cases', 'login');
        $tabCondDisb = buildLeadSheetTabCondition('disbursed', 'login');
        $tabCondRej = buildLeadSheetTabCondition('rejected', 'login');
        $tabCondSanctioned = buildLeadSheetTabCondition('sanctioned', 'login');
        $tabCondHoldAbnd = buildLeadSheetTabCondition('hold_abnd', 'login');

        $tabCountRows = executePreparedLeadSheetQuery(
            $link,
            "SELECT
                SUM(CASE WHEN {$condLoginAll} THEN 1 ELSE 0 END) AS cnt_login_all,
                SUM(CASE WHEN {$tabCondQueue} THEN 1 ELSE 0 END) AS cnt_login_queue,
                SUM(CASE WHEN {$tabCondRework} THEN 1 ELSE 0 END) AS cnt_rework,
                SUM(CASE WHEN {$tabCondCases} THEN 1 ELSE 0 END) AS cnt_login_cases,
                SUM(CASE WHEN {$tabCondDisb} THEN 1 ELSE 0 END) AS cnt_disbursed,
                SUM(CASE WHEN {$tabCondRej} THEN 1 ELSE 0 END) AS cnt_rejected,
                SUM(CASE WHEN {$tabCondSanctioned} THEN 1 ELSE 0 END) AS cnt_sanctioned,
                SUM(CASE WHEN {$tabCondHoldAbnd} THEN 1 ELSE 0 END) AS cnt_hold_abnd
             {$joins}
             {$countSqlWhere}",
            $countTypes,
            $countValues
        );
        $tc = $tabCountRows[0] ?? [];
        $tabCounts = [
            'login_all' => (int)($tc['cnt_login_all'] ?? 0),
            'login_queue' => (int)($tc['cnt_login_queue'] ?? 0),
            'rework' => (int)($tc['cnt_rework'] ?? 0),
            'login_cases' => (int)($tc['cnt_login_cases'] ?? 0),
            'disbursed' => (int)($tc['cnt_disbursed'] ?? 0),
            'rejected' => (int)($tc['cnt_rejected'] ?? 0),
            'sanctioned' => (int)($tc['cnt_sanctioned'] ?? 0),
            'hold_abnd' => (int)($tc['cnt_hold_abnd'] ?? 0),
        ];
    } else {
        $tabCondQueue = buildLeadSheetTabCondition('login_queue', $mode);
        $tabCondRework = buildLeadSheetTabCondition('rework', $mode);
        $tabCondCases = buildLeadSheetTabCondition('login_cases', $mode);
        $tabCondDisb = buildLeadSheetTabCondition('disbursed', $mode);
        $tabCondRej = buildLeadSheetTabCondition('rejected', $mode);

        $tabCountRows = executePreparedLeadSheetQuery(
            $link,
            "SELECT
                COUNT(*) AS cnt_all,
                SUM(CASE WHEN {$tabCondQueue} THEN 1 ELSE 0 END) AS cnt_login_queue,
                SUM(CASE WHEN {$tabCondRework} THEN 1 ELSE 0 END) AS cnt_rework,
                SUM(CASE WHEN {$tabCondCases} THEN 1 ELSE 0 END) AS cnt_login_cases,
                SUM(CASE WHEN {$tabCondDisb} THEN 1 ELSE 0 END) AS cnt_disbursed,
                SUM(CASE WHEN {$tabCondRej} THEN 1 ELSE 0 END) AS cnt_rejected
             {$joins}
             {$countSqlWhere}",
            $countTypes,
            $countValues
        );
        $tc = $tabCountRows[0] ?? [];
        $tabCounts = [
            'all' => (int)($tc['cnt_all'] ?? 0),
            'login_queue' => (int)($tc['cnt_login_queue'] ?? 0),
            'rework' => (int)($tc['cnt_rework'] ?? 0),
            'login_cases' => (int)($tc['cnt_login_cases'] ?? 0),
            'disbursed' => (int)($tc['cnt_disbursed'] ?? 0),
            'rejected' => (int)($tc['cnt_rejected'] ?? 0),
        ];
    }

    $tabCondition = buildLeadSheetTabCondition($tab, $mode);
    $fullWhere = $facetWhere;
    if ($tabCondition !== '1=1') {
        $fullWhere[] = $tabCondition;
    }
    $fullSqlWhere = 'WHERE ' . implode(' AND ', $fullWhere);

    $filteredRows = executePreparedLeadSheetQuery(
        $link,
        "SELECT COUNT(*) AS cnt {$joins} {$fullSqlWhere}",
        $facetTypes,
        $facetValues
    );
    $recordsFiltered = (int)($filteredRows[0]['cnt'] ?? 0);

    $sheetDate = "DATE(" . leadSheetDateExpression('l') . ")";
    $orderMap = [
        'login_date' => $sheetDate,
        'customer_name' => "COALESCE(NULLIF(m.MAINDATABASE_NAME, ''), NULLIF(l.NAME, ''), '')",
        'mobile' => "COALESCE(NULLIF(m.MAINDATABASE_MOBILE, ''), NULLIF(l.MOBILE, ''), '')",
        'company_name' => "COALESCE(NULLIF(m.MAINDATABASE_COMPANY, ''), NULLIF(l.COMPANY_NAME, ''), '')",
        'net_salary' => 'l.net_salary',
        'salary_account' => 'l.salary_account',
        'loan_amount' => 'l.loan_amount',
        'loan_tenure' => 'l.loan_tenure',
        'promo_code' => 'l.promo_code',
        'tsa_display' => 'u.NAME',
        'bank_name' => "COALESCE(NULLIF(l.login_bank_name, ''), NULLIF(l.bank_name, ''), '')",
        'status_label' => "COALESCE(NULLIF(l.login_case_status, ''), NULLIF(l.lead_stage_new, ''), l.lead_status_new)",
        'login_mode' => 'l.login_mode',
        'loan_type' => 'l.loan_type',
        'loan_app_no' => 'l.loan_app_no',
        'login_location' => 'l.login_location',
        'bank_rm_name' => 'l.bank_rm_name',
        'dsa_name' => 'l.dsa_name',
        'updated_at' => 'l.updated_at',
        'lead_id' => 'l.lead_id',
    ];
    $orderExpr = $orderMap[$orderCol] ?? 'l.updated_at';

    $limitSql = '';
    $queryTypes = $facetTypes;
    $queryValues = $facetValues;
    if ($length > 0) {
        $limitSql = ' LIMIT ?, ?';
        $queryTypes .= 'ii';
        $queryValues[] = $start;
        $queryValues[] = $length;
    }

    $submittedAt = crmShowColumn($link, tn('TBL_LEADS'), 'login_submitted_at') ? 'l.login_submitted_at' : 'NULL';
    $selectSql = "
        SELECT
            l.lead_id,
            l.cust_id,
            l.assigned_to,
            COALESCE(NULLIF(l.team_id, 0), u.TEAM_ID, 0) AS team_id,
            {$sheetDate} AS sheet_date,
            l.login_date,
            COALESCE(NULLIF(m.MAINDATABASE_NAME, ''), NULLIF(l.NAME, ''), CONCAT('Lead #', l.lead_id)) AS customer_name,
            COALESCE(NULLIF(m.MAINDATABASE_MOBILE, ''), NULLIF(l.MOBILE, ''), '') AS mobile,
            COALESCE(NULLIF(m.MAINDATABASE_COMPANY, ''), NULLIF(l.COMPANY_NAME, ''), '') AS company_name,
            COALESCE(l.net_salary, '') AS net_salary,
            COALESCE(l.salary_account, '') AS salary_account,
            COALESCE(l.loan_amount, '') AS loan_amount,
            COALESCE(l.loan_tenure, '') AS loan_tenure,
            COALESCE(l.promo_code, '') AS promo_code,
            COALESCE(u.NAME, '') AS officer_name,
            COALESCE(sup.NAME, '') AS supervisor_name,
            COALESCE(sup.ID, 0) AS supervisor_id,
            COALESCE(NULLIF(t.NAME, ''), NULLIF(t.TEAM_NAME, ''), '') AS team_name,
            COALESCE(l.bank_name, '') AS target_bank_name,
            COALESCE(l.login_bank_name, '') AS login_bank_name,
            COALESCE(NULLIF(l.login_bank_name, ''), NULLIF(l.bank_name, ''), '') AS bank_name,
            l.lead_stage_new,
            l.login_case_status,
            l.lead_status_new,
            l.is_locked_final,
            l.rework_flag,
            COALESCE(l.rework_reason, '') AS rework_reason,
            COALESCE(l.rework_count, 0) AS rework_count,
            COALESCE(l.login_mode, '') AS login_mode,
            COALESCE(l.loan_type, '') AS loan_type,
            COALESCE(l.loan_app_no, '') AS loan_app_no,
            COALESCE(l.login_location, '') AS login_location,
            COALESCE(l.bank_rm_name, '') AS bank_rm_name,
            COALESCE(l.bt_details, '') AS bt_details,
            COALESCE(l.remarks, '') AS remarks,
            COALESCE(l.dsa_name, '') AS dsa_name,
            COALESCE(l.login_status, '') AS login_status,
            l.next_followup_at,
            COALESCE(m.MAINDATABASE_OTHER_INFO, '') AS other_info,
            COALESCE(l.other_info_2, '') AS other_info_2,
            l.custom_fields_json,
            l.stage_dates,
            l.pushed_to_login_at,
            {$submittedAt} AS login_submitted_at,
            l.locked_at,
            l.parent_lead_id,
            l.created_at,
            l.updated_at
        {$joins}
        {$fullSqlWhere}
        ORDER BY {$orderExpr} {$orderDir}, l.lead_id DESC
        {$limitSql}
    ";

    $rawRows = executePreparedLeadSheetQuery($link, $selectSql, $queryTypes, $queryValues);
    $customSheetCols = function_exists('getLeadConfiguredColumns')
        ? getLeadConfiguredColumns($link, ['is_active' => 1, 'is_system' => 0, 'show_in_sheet' => 1])
        : [];
    $rows = [];
    foreach ($rawRows as $r) {
        $statusDisplay = resolveLeadSheetStatusDisplay($r);
        $r['tsa_display'] = formatLeadTsaDisplay(
            $r['officer_name'],
            $r['supervisor_name'],
            (int)$r['assigned_to'],
            (int)$r['supervisor_id']
        );
        $r['status_key'] = $statusDisplay['key'];
        $r['status_label'] = $statusDisplay['label'];
        $r['status_badge_class'] = $statusDisplay['badge_class'];
        $r['status_color_hex'] = $statusDisplay['color_hex'] ?? '';
        $r['is_locked_final'] = (int)$r['is_locked_final'];
        $r['rework_flag'] = (int)$r['rework_flag'];
        $r['rework_count'] = (int)$r['rework_count'];

        $decodedCustom = json_decode((string)($r['custom_fields_json'] ?? ''), true);
        if (!is_array($decodedCustom)) {
            $decodedCustom = [];
        }
        $r['custom_fields'] = $decodedCustom;
        foreach ($customSheetCols as $cCol) {
            $cKey = (string)($cCol['column_key'] ?? '');
            if ($cKey !== '') {
                $r['custom_' . $cKey] = (string)($decodedCustom[$cKey] ?? '');
            }
        }
        unset($r['custom_fields_json']);

        $r['stage_dates'] = function_exists('decodeLeadStageDates')
            ? decodeLeadStageDates((string)($r['stage_dates'] ?? ''))
            : [];

        $rows[] = $r;
    }

    $kpiSummary = fetchLeadSheetKpiSummaryFromWhere($link, $joins, $countSqlWhere, $countTypes, $countValues, $mode);

    return [
        'recordsTotal' => $recordsTotal,
        'recordsFiltered' => $recordsFiltered,
        'tabCounts' => $tabCounts,
        'kpiSummary' => $kpiSummary,
        'rows' => $rows,
    ];
}
