<?php

require_once __DIR__ . '/../../php_scripts/phone_helper.php';
require_once __DIR__ . '/lead_customizer_service.php';

function ensureLeadModuleSchema(mysqli $link): void
{
    static $done = false;
    if ($done) {
        return;
    }
    healLeadNullableColumns($link);
    ensureLeadCustomizerSchema($link);
    repairHiddenLeadPlacement($link);
    if (function_exists('crmSchemaMarked') && crmSchemaMarked($link, 'lead_module_schema_ready_20261209_nullable_heal')) {
        $done = true;
        return;
    }

    mysqli_set_charset($link, 'utf8mb4');

    // Ensure lead_notes table exists
    mysqli_query($link, "CREATE TABLE IF NOT EXISTS " . tn('TBL_LEAD_NOTES') . " (
        id int(11) NOT NULL AUTO_INCREMENT,
        lead_id int(11) NOT NULL,
        user_id int(11) DEFAULT NULL,
        note text NOT NULL,
        created_at datetime DEFAULT current_timestamp(),
        PRIMARY KEY (id),
        KEY idx_lead_id (lead_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");

    // Ensure lead_followups table exists
    mysqli_query($link, "CREATE TABLE IF NOT EXISTS " . tn('TBL_LEAD_FOLLOWUPS') . " (
        id int(11) NOT NULL AUTO_INCREMENT,
        lead_id int(11) NOT NULL,
        user_id int(11) DEFAULT NULL,
        followup_at datetime NOT NULL,
        note text DEFAULT NULL,
        status enum('OPEN','DONE','CANCELLED') NOT NULL DEFAULT 'OPEN',
        created_at datetime DEFAULT current_timestamp(),
        PRIMARY KEY (id),
        KEY idx_lead_id (lead_id),
        KEY idx_followup_at (followup_at),
        KEY idx_status (status)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");

    // Ensure lead_assignments table exists
    mysqli_query($link, "CREATE TABLE IF NOT EXISTS " . tn('TBL_LEAD_ASSIGNMENTS') . " (
        id int(11) NOT NULL AUTO_INCREMENT,
        lead_id int(11) NOT NULL,
        from_user_id int(11) DEFAULT NULL,
        to_user_id int(11) DEFAULT NULL,
        from_team_id int(11) DEFAULT NULL,
        to_team_id int(11) DEFAULT NULL,
        reason text DEFAULT NULL,
        created_at datetime DEFAULT current_timestamp(),
        PRIMARY KEY (id),
        KEY idx_lead_id (lead_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");

    $columns = [];
    $columnMeta = [];
    $result = mysqli_query($link, "SHOW COLUMNS FROM " . tn('TBL_LEADS'));
    while ($result && ($row = mysqli_fetch_assoc($result))) {
        $columns[$row['Field']] = $row['Type'];
        $columnMeta[$row['Field']] = $row;
    }

    $addColumn = static function (string $name, string $definition) use ($link, &$columns): void {
        if (isset($columns[$name])) {
            return;
        }
        mysqli_query($link, "ALTER TABLE " . tn('TBL_LEADS') . " ADD COLUMN {$name} {$definition}");
        $columns[$name] = $definition;
    };

    $addColumn('login_date', "DATE DEFAULT NULL AFTER updated_by");
    $addColumn('net_salary', "VARCHAR(50) DEFAULT NULL AFTER login_date");
    $addColumn('salary_account', "VARCHAR(100) DEFAULT NULL AFTER net_salary");
    $addColumn('bank_name', "VARCHAR(100) DEFAULT NULL AFTER salary_account");
    $addColumn('loan_amount', "VARCHAR(50) DEFAULT NULL AFTER bank_name");
    $addColumn('loan_tenure', "VARCHAR(50) DEFAULT NULL AFTER loan_amount");
    $addColumn('promo_code', "VARCHAR(100) DEFAULT NULL AFTER loan_tenure");
    $addColumn('login_bank_name', "VARCHAR(100) DEFAULT NULL AFTER promo_code");
    $addColumn(
        'lead_status_new',
        "ENUM('LEAD','FOLLOWUP','INTERNAL_UNDERWRITING','LOGIN','BANK_UNDERWRITING','SANCTIONED','DISBURSED','REJECT') NOT NULL DEFAULT 'LEAD' AFTER login_bank_name"
    );
    $addColumn('login_mode', "ENUM('ONLINE','MAIL','PHYSICALLY') DEFAULT NULL AFTER lead_status_new");
    $addColumn('loan_type', "VARCHAR(100) DEFAULT NULL AFTER login_mode");
    $addColumn('loan_app_no', "VARCHAR(100) DEFAULT NULL AFTER loan_type");
    $addColumn('login_location', "VARCHAR(100) DEFAULT NULL AFTER loan_app_no");
    $addColumn('bank_rm_name', "VARCHAR(100) DEFAULT NULL AFTER login_location");
    $addColumn('bt_details', "TEXT DEFAULT NULL AFTER bank_rm_name");
    $addColumn('dsa_name', "VARCHAR(100) DEFAULT NULL AFTER bt_details");

    // Phase 0 migration columns (self-heal on live without running SQL manually)
    $addColumn('team_id', "INT DEFAULT NULL AFTER dsa_name");
    $addColumn('rework_flag', "TINYINT(1) NOT NULL DEFAULT 0 AFTER team_id");
    $addColumn('rework_stage', "ENUM('INTERNAL','BANK') DEFAULT NULL AFTER rework_flag");
    $addColumn('login_status', "ENUM('PENDING','SUCCESS','REJECTED') DEFAULT NULL AFTER rework_stage");
    $addColumn('forwarded_flag', "TINYINT(1) NOT NULL DEFAULT 0 AFTER login_status");
    $addColumn('sent_backward_flag', "TINYINT(1) NOT NULL DEFAULT 0 AFTER forwarded_flag");
    $addColumn('parent_lead_id', "INT DEFAULT NULL AFTER sent_backward_flag");
    if (isset($columns['login_status']) && stripos($columns['login_status'], "'REWORK_PENDING'") === false) {
        mysqli_query($link, "ALTER TABLE " . tn('TBL_LEADS') . " MODIFY COLUMN login_status ENUM('','PENDING','SUCCESS','REWORK_PENDING','REJECTED') DEFAULT NULL");
    }

    $leadStageJustAdded = !isset($columns['lead_stage_new']);
    $addColumn(
        'lead_stage_new',
        "ENUM('NEW','FOLLOWUP','DOC_PICKUP','REWORK','REJECT') NOT NULL DEFAULT 'NEW' AFTER lead_status_new"
    );
    if (isset($columns['lead_stage_new']) && stripos($columns['lead_stage_new'], "'REWORK'") === false) {
        mysqli_query(
            $link,
            "ALTER TABLE " . tn('TBL_LEADS') . " MODIFY COLUMN lead_stage_new ENUM('NEW','FOLLOWUP','DOC_PICKUP','REWORK','REJECT') NOT NULL DEFAULT 'NEW'"
        );
        $columns['lead_stage_new'] = "ENUM('NEW','FOLLOWUP','DOC_PICKUP','REWORK','REJECT')";
    }
    $addColumn(
        'login_case_status',
        "ENUM('LOGIN_QUEUE','REWORK','LOGIN','HOLD','PENDING','BANK_UNDERWRITING','SANCTIONED','DISBURSED','REJECT') NULL DEFAULT NULL AFTER lead_stage_new"
    );
    $addColumn('pushed_to_login_at', "DATETIME NULL AFTER login_case_status");
    $addColumn('pushed_to_login_by', "INT NULL AFTER pushed_to_login_at");
    $addColumn('back_office_user_id', "INT NULL AFTER pushed_to_login_by");
    $addColumn('rework_reason', "TEXT NULL AFTER back_office_user_id");
    $addColumn('rework_count', "INT NOT NULL DEFAULT 0 AFTER rework_reason");
    $addColumn('is_locked_final', "TINYINT(1) NOT NULL DEFAULT 0 AFTER rework_count");
    $addColumn('locked_at', "DATETIME NULL AFTER is_locked_final");
    $addColumn('locked_by', "INT NULL AFTER locked_at");
    $addColumn('other_info_2', "VARCHAR(255) NULL AFTER locked_by");
    $addColumn('stage_dates', "LONGTEXT NULL");
    healLeadNullableColumns($link, $columnMeta);

    if (isset($columns['login_mode']) && stripos($columns['login_mode'], "'EXPRESS'") === false) {
        mysqli_query($link, "ALTER TABLE " . tn('TBL_LEADS') . " MODIFY COLUMN login_mode ENUM('ONLINE','MAIL','EXPRESS','PHYSICALLY') DEFAULT NULL");
        $columns['login_mode'] = "ENUM('ONLINE','MAIL','EXPRESS','PHYSICALLY')";
    }

    $requiredEnum = ["LEAD","FOLLOWUP","INTERNAL_UNDERWRITING","LOGIN","BANK_UNDERWRITING","SANCTIONED","DISBURSED","REJECT"];
    $hasAll = true;
    foreach ($requiredEnum as $v) {
        if (stripos((string)($columns['lead_status_new'] ?? ''), "'" . $v . "'") === false) {
            $hasAll = false;
            break;
        }
    }
    if (isset($columns['lead_status_new']) && !$hasAll) {
        mysqli_query(
            $link,
            "ALTER TABLE " . tn('TBL_LEADS') . "
             MODIFY COLUMN lead_status_new
             ENUM('LEAD','FOLLOWUP','INTERNAL_UNDERWRITING','LOGIN','BANK_UNDERWRITING','SANCTIONED','DISBURSED','REJECT')
             NOT NULL DEFAULT 'LEAD'"
        );
        $columns['lead_status_new'] = "ENUM('LEAD','FOLLOWUP','INTERNAL_UNDERWRITING','LOGIN','BANK_UNDERWRITING','SANCTIONED','DISBURSED','REJECT')";
    }

    if (isset($columns['salary_bank_name'])) {
        mysqli_query(
            $link,
            "UPDATE " . tn('TBL_LEADS') . " SET bank_name = COALESCE(NULLIF(bank_name, ''), salary_bank_name)
             WHERE salary_bank_name IS NOT NULL AND salary_bank_name <> ''"
        );
    }

    mysqli_query(
        $link,
        "UPDATE " . tn('TBL_LEADS') . "
         SET lead_status_new = CASE lead_status
             WHEN 'Follow_Up' THEN 'FOLLOWUP'
             WHEN 'In_Progress' THEN 'LOGIN'
             WHEN 'Converted' THEN 'DISBURSED'
             WHEN 'Lost' THEN 'REJECT'
             ELSE 'LEAD'
         END
         WHERE lead_status_new IS NULL
            OR lead_status_new = ''
            OR (lead_status_new = 'LEAD' AND lead_status IN ('Follow_Up', 'In_Progress', 'Converted', 'Lost'))"
    );

    $existingIndexes = [];
    $indexResult = mysqli_query($link, "SHOW INDEX FROM " . tn('TBL_LEADS'));
    while ($indexResult && ($row = mysqli_fetch_assoc($indexResult))) {
        $existingIndexes[$row['Key_name']] = true;
    }

    $addIndex = static function (string $indexName, string $sql) use ($link, $existingIndexes): void {
        if (isset($existingIndexes[$indexName])) {
            return;
        }
        mysqli_query($link, $sql);
    };

    $addIndex('idx_login_date', "ALTER TABLE " . tn('TBL_LEADS') . " ADD INDEX idx_login_date (login_date)");
    $addIndex('idx_lead_status_new', "ALTER TABLE " . tn('TBL_LEADS') . " ADD INDEX idx_lead_status_new (lead_status_new)");
    $addIndex('idx_login_bank_name', "ALTER TABLE " . tn('TBL_LEADS') . " ADD INDEX idx_login_bank_name (login_bank_name)");
    $addIndex('idx_loan_type', "ALTER TABLE " . tn('TBL_LEADS') . " ADD INDEX idx_loan_type (loan_type)");
    $addIndex('idx_lead_stage_new', "ALTER TABLE " . tn('TBL_LEADS') . " ADD INDEX idx_lead_stage_new (lead_stage_new)");
    $addIndex('idx_login_case_status', "ALTER TABLE " . tn('TBL_LEADS') . " ADD INDEX idx_login_case_status (login_case_status)");
    $addIndex('idx_is_locked_final', "ALTER TABLE " . tn('TBL_LEADS') . " ADD INDEX idx_is_locked_final (is_locked_final)");

    if ($leadStageJustAdded) {
        $rejectLoginCond = crmShowColumn($link, tn('TBL_LEADS'), 'login_submitted_at')
            ? 'login_submitted_at IS NOT NULL'
            : 'pushed_to_login_at IS NOT NULL';
        mysqli_query(
            $link,
            "UPDATE " . tn('TBL_LEADS') . "
             SET lead_stage_new = CASE lead_status_new
                 WHEN 'FOLLOWUP' THEN 'FOLLOWUP'
                 WHEN 'REJECT' THEN 'REJECT'
                 WHEN 'INTERNAL_UNDERWRITING' THEN 'DOC_PICKUP'
                 WHEN 'LOGIN' THEN 'DOC_PICKUP'
                 WHEN 'BANK_UNDERWRITING' THEN 'DOC_PICKUP'
                 WHEN 'SANCTIONED' THEN 'DOC_PICKUP'
                 WHEN 'DISBURSED' THEN 'DOC_PICKUP'
                 ELSE 'NEW'
             END,
             login_case_status = CASE
                 WHEN lead_status_new = 'INTERNAL_UNDERWRITING' AND rework_flag = 1 THEN 'REWORK'
                 WHEN lead_status_new = 'INTERNAL_UNDERWRITING' THEN 'LOGIN_QUEUE'
                 WHEN lead_status_new = 'LOGIN' THEN 'LOGIN'
                 WHEN lead_status_new = 'BANK_UNDERWRITING' THEN 'BANK_UNDERWRITING'
                 WHEN lead_status_new = 'SANCTIONED' THEN 'SANCTIONED'
                 WHEN lead_status_new = 'DISBURSED' THEN 'DISBURSED'
                 WHEN lead_status_new = 'REJECT' AND {$rejectLoginCond} THEN 'REJECT'
                 ELSE NULL
             END,
             is_locked_final = CASE
                 WHEN lead_status_new IN ('DISBURSED', 'REJECT') THEN 1
                 ELSE 0
             END"
        );
    }

    // Transition any legacy post-login REWORK cases into the Pre-Login REWORK stage
    mysqli_query(
        $link,
        "UPDATE " . tn('TBL_LEADS') . "
         SET lead_stage_new = 'REWORK',
             login_case_status = NULL,
             rework_flag = 1
         WHERE login_case_status = 'REWORK'"
    );

    $backfillRes = mysqli_query(
        $link,
        "SELECT lead_id, lead_stage_new, login_case_status, pushed_to_login_at, created_at, updated_at, created_by, pushed_to_login_by, updated_by
         FROM " . tn('TBL_LEADS') . "
         WHERE stage_dates IS NULL"
    );
    if ($backfillRes) {
        $updStmt = mysqli_prepare($link, "UPDATE " . tn('TBL_LEADS') . " SET stage_dates = ? WHERE lead_id = ?");
        while ($bRow = mysqli_fetch_assoc($backfillRes)) {
            $bLeadId = (int)($bRow['lead_id'] ?? 0);
            if ($bLeadId <= 0) {
                continue;
            }
            $json = null;
            $createdAt = trim((string)($bRow['created_at'] ?? ''));
            $pushedAt = trim((string)($bRow['pushed_to_login_at'] ?? ''));
            $updatedAt = trim((string)($bRow['updated_at'] ?? ''));
            $createdBy = !empty($bRow['created_by']) ? (int)$bRow['created_by'] : 0;
            $pushedBy = !empty($bRow['pushed_to_login_by']) ? (int)$bRow['pushed_to_login_by'] : 0;
            $updatedBy = !empty($bRow['updated_by']) ? (int)$bRow['updated_by'] : $createdBy;

            if ($createdAt !== '') {
                $json = appendLeadStageDate($json, 'NEW', $createdBy, $createdAt);
            }
            if ($pushedAt !== '') {
                $json = appendLeadStageDate($json, 'LOGIN_QUEUE', $pushedBy, $pushedAt);
            }
            $activeKey = resolveLeadActiveStageKey($bRow['lead_stage_new'] ?? 'NEW', $bRow['login_case_status'] ?? null);
            $decoded = decodeLeadStageDates($json);
            if (empty($decoded[$activeKey])) {
                $activeAt = $updatedAt !== '' ? $updatedAt : ($createdAt !== '' ? $createdAt : date('Y-m-d H:i:s'));
                $json = appendLeadStageDate($json, $activeKey, $updatedBy, $activeAt);
            }
            if ($json === null) {
                $json = '{}';
            }
            if ($updStmt) {
                mysqli_stmt_bind_param($updStmt, 'si', $json, $bLeadId);
                mysqli_stmt_execute($updStmt);
            }
        }
        if ($updStmt) {
            mysqli_stmt_close($updStmt);
        }
        mysqli_free_result($backfillRes);
    }

    if (function_exists('crmMarkSchema')) {
        crmMarkSchema($link, 'lead_module_schema_ready_20261209_nullable_heal');
    }
    $done = true;
}

function leadNullableColumnSpecs(): array
{
    if (!function_exists('crmLeadNullableColumnSpecs')) {
        require_once __DIR__ . '/../../php_scripts/schema_null_heal.php';
    }
    return crmLeadNullableColumnSpecs();
}

function healLeadNullableColumns(mysqli $link, ?array $columnMeta = null): bool
{
    unset($columnMeta);
    if (!function_exists('crmHealNullableColumns')) {
        require_once __DIR__ . '/../../php_scripts/schema_null_heal.php';
    }
    return crmHealNullableColumns($link, tn('TBL_LEADS'), leadNullableColumnSpecs());
}

function healLeadSchemaOnError(mysqli $link, string $errorMessage): bool
{
    if (!function_exists('crmHealFromStatementError')) {
        require_once __DIR__ . '/../../php_scripts/schema_null_heal.php';
    }
    return crmHealFromStatementError($link, tn('TBL_LEADS'), $errorMessage, leadNullableColumnSpecs());
}

function execLeadStatement(mysqli $link, string $sql, string $types, array $params): array
{
    if (!function_exists('crmExecPreparedHeal')) {
        require_once __DIR__ . '/../../php_scripts/schema_null_heal.php';
    }
    return crmExecPreparedHeal($link, tn('TBL_LEADS'), $sql, $types, $params, leadNullableColumnSpecs());
}

function resolveLeadActiveStageKey(?string $salesStage, ?string $caseStatus): string
{
    $cs = strtoupper(trim((string)($caseStatus ?? '')));
    if ($cs !== '') {
        return $cs;
    }
    $ss = strtoupper(trim((string)($salesStage ?? '')));
    return $ss !== '' ? $ss : 'NEW';
}

function decodeLeadStageDates(?string $json): array
{
    if ($json === null || trim($json) === '') {
        return [];
    }
    $decoded = json_decode($json, true);
    if (!is_array($decoded)) {
        return [];
    }
    $out = [];
    foreach ($decoded as $k => $entries) {
        $stageKey = strtoupper(trim((string)$k));
        if ($stageKey === '' || !is_array($entries)) {
            continue;
        }
        $list = [];
        foreach ($entries as $entry) {
            if (is_string($entry)) {
                $at = trim($entry);
                if ($at !== '') {
                    $list[] = ['at' => $at, 'by' => 0];
                }
            } elseif (is_array($entry)) {
                $at = trim((string)($entry['at'] ?? ''));
                if ($at !== '') {
                    $list[] = ['at' => $at, 'by' => (int)($entry['by'] ?? 0)];
                }
            }
        }
        if (!empty($list)) {
            $out[$stageKey] = $list;
        }
    }
    return $out;
}

function appendLeadStageDate(?string $existingJson, string $stageKey, ?int $userId = null, ?string $timestamp = null): string
{
    $key = strtoupper(trim($stageKey));
    $map = decodeLeadStageDates($existingJson);
    if ($key !== '') {
        $at = ($timestamp !== null && trim($timestamp) !== '') ? trim($timestamp) : date('Y-m-d H:i:s');
        if (!isset($map[$key])) {
            $map[$key] = [];
        }
        $map[$key][] = [
            'at' => $at,
            'by' => (int)($userId ?? 0),
        ];
    }
    $encoded = json_encode($map, JSON_UNESCAPED_UNICODE);
    return $encoded !== false ? $encoded : '{}';
}

function findDuplicateLeadForCustomer(mysqli $link, int $custId, string $mobile, string $bankName, string $loginBankName, string $loanAppNo = ''): array
{
    $table = tn('TBL_LEADS');
    $rows = [];
    if ($custId > 0 && $mobile !== '') {
        $stmt = mysqli_prepare($link, "SELECT lead_id, bank_name, login_bank_name, loan_app_no, assigned_to, lead_stage_new, login_case_status, is_locked_final, custom_fields_json FROM {$table} WHERE cust_id = ? OR MOBILE = ? ORDER BY lead_id DESC");
        if ($stmt) {
            mysqli_stmt_bind_param($stmt, 'is', $custId, $mobile);
            mysqli_stmt_execute($stmt);
            $res = mysqli_stmt_get_result($stmt);
            while ($res && ($r = mysqli_fetch_assoc($res))) {
                $rows[] = $r;
            }
            mysqli_stmt_close($stmt);
        }
    } elseif ($custId > 0) {
        $stmt = mysqli_prepare($link, "SELECT lead_id, bank_name, login_bank_name, loan_app_no, assigned_to, lead_stage_new, login_case_status, is_locked_final, custom_fields_json FROM {$table} WHERE cust_id = ? ORDER BY lead_id DESC");
        if ($stmt) {
            mysqli_stmt_bind_param($stmt, 'i', $custId);
            mysqli_stmt_execute($stmt);
            $res = mysqli_stmt_get_result($stmt);
            while ($res && ($r = mysqli_fetch_assoc($res))) {
                $rows[] = $r;
            }
            mysqli_stmt_close($stmt);
        }
    } elseif ($mobile !== '') {
        $stmt = mysqli_prepare($link, "SELECT lead_id, bank_name, login_bank_name, loan_app_no, assigned_to, lead_stage_new, login_case_status, is_locked_final, custom_fields_json FROM {$table} WHERE MOBILE = ? ORDER BY lead_id DESC");
        if ($stmt) {
            mysqli_stmt_bind_param($stmt, 's', $mobile);
            mysqli_stmt_execute($stmt);
            $res = mysqli_stmt_get_result($stmt);
            while ($res && ($r = mysqli_fetch_assoc($res))) {
                $rows[] = $r;
            }
            mysqli_stmt_close($stmt);
        }
    }

    if (empty($rows)) {
        return ['has_existing' => false, 'conflict_lead' => null, 'latest_lead' => null, 'error' => null];
    }

    $latestLead = $rows[0];
    $incomingBank = strtolower(trim($loginBankName !== '' ? $loginBankName : $bankName));
    $incomingAppNo = strtolower(trim($loanAppNo));

    if ($incomingBank === '') {
        return [
            'has_existing' => true,
            'conflict_lead' => $latestLead,
            'latest_lead' => $latestLead,
            'error' => 'A lead already exists for this customer. Please enter a different bank name to create a separate lead copy.',
        ];
    }

    foreach ($rows as $ex) {
        $exBank = strtolower(trim((string)(($ex['login_bank_name'] ?? '') !== '' ? $ex['login_bank_name'] : ($ex['bank_name'] ?? ''))));
        $exAppNo = strtolower(trim((string)($ex['loan_app_no'] ?? '')));
        if ($exBank === $incomingBank) {
            $sameApp = ($incomingAppNo !== '' && $exAppNo !== '' && $exAppNo === $incomingAppNo);
            return [
                'has_existing' => true,
                'conflict_lead' => $ex,
                'latest_lead' => $latestLead,
                'error' => $sameApp
                    ? 'A lead for this customer with the same bank name and application ID already exists.'
                    : 'A lead for this customer with the same bank name already exists. Please use a different bank name.',
            ];
        }
    }

    return ['has_existing' => true, 'conflict_lead' => null, 'latest_lead' => $latestLead, 'error' => null];
}

function leadStatusOptions(): array
{
    return ['LEAD', 'FOLLOWUP', 'INTERNAL_UNDERWRITING', 'LOGIN', 'BANK_UNDERWRITING', 'SANCTIONED', 'DISBURSED', 'REJECT'];
}

function leadStatusMeta(): array
{
    return [
        'LEAD' => [
            'label' => 'Lead',
            'icon' => 'bi-person-badge',
            'owner' => 'Telecaller',
            'description' => 'Fresh enquiry and qualification in progress.'
        ],
        'FOLLOWUP' => [
            'label' => 'Follow-up',
            'icon' => 'bi-arrow-repeat',
            'owner' => 'Telecaller',
            'description' => 'Waiting on customer response or next action.'
        ],
        'INTERNAL_UNDERWRITING' => [
            'label' => 'Internal Underwriting',
            'icon' => 'bi-building-check',
            'owner' => 'Back Office',
            'description' => 'Our Back Office checks documents and eligibility BEFORE bank login.'
        ],
        'LOGIN' => [
            'label' => 'Login',
            'icon' => 'bi-box-arrow-in-right',
            'owner' => 'Back Office',
            'description' => 'File logged into the bank / lending partner.'
        ],
        'BANK_UNDERWRITING' => [
            'label' => 'Bank Underwriting',
            'icon' => 'bi-bank',
            'owner' => 'Bank / Manager',
            'description' => 'Bank reviews the logged-in file for approval.'
        ],
        'SANCTIONED' => [
            'label' => 'Sanctioned',
            'icon' => 'bi-patch-check',
            'owner' => 'Manager',
            'description' => 'Loan approved and ready for release steps.'
        ],
        'DISBURSED' => [
            'label' => 'Disbursed',
            'icon' => 'bi-cash-stack',
            'owner' => 'Manager',
            'description' => 'Funds released successfully.'
        ],
        'REJECT' => [
            'label' => 'Reject',
            'icon' => 'bi-x-octagon',
            'owner' => 'Manager',
            'description' => 'Case closed or declined.'
        ],
    ];
}

function leadJourneySteps(): array
{
    return [
        ['key' => 'LEAD', 'label' => 'Qualification', 'icon' => 'bi-person-lines-fill'],
        ['key' => 'FOLLOWUP', 'label' => 'Follow-up', 'icon' => 'bi-arrow-repeat'],
        ['key' => 'INTERNAL_UNDERWRITING', 'label' => 'Internal Check', 'icon' => 'bi-building-check'],
        ['key' => 'LOGIN', 'label' => 'Bank Login', 'icon' => 'bi-box-arrow-in-right'],
        ['key' => 'BANK_UNDERWRITING', 'label' => 'Bank Underwriting', 'icon' => 'bi-bank'],
        ['key' => 'SANCTIONED', 'label' => 'Sanction', 'icon' => 'bi-patch-check'],
        ['key' => 'DISBURSED', 'label' => 'Disbursal', 'icon' => 'bi-cash-coin'],
    ];
}

function leadBankName(array $details): string
{
    $loginBank = trim((string)($details['login_bank_name'] ?? ''));
    return $loginBank !== '' ? $loginBank : trim((string)($details['bank_name'] ?? ''));
}

function leadLoginRequiredFields(): array
{
    return [
        'company_name' => 'company name',
        'net_salary' => 'net salary',
        'salary_account' => 'salary account',
        'dsa_name' => 'DSA name',
        'bt_details' => 'BT details',
        'loan_amount' => 'loan amount',
        'loan_tenure' => 'loan tenure',
        'loan_type' => 'loan type',
        'login_bank_name' => 'bank name',
        'loan_app_no' => 'application ID',
        'bank_rm_name' => 'RM name',
        'login_mode' => 'login mode',
    ];
}

function leadCloneSupplementalFields(): array
{
    return array_diff_key(leadLoginRequiredFields(), array_flip(['login_bank_name', 'loan_app_no', 'bank_rm_name', 'dsa_name', 'login_mode']));
}

function leadLoginDetailsError(array $details): ?string
{
    $details['login_bank_name'] = leadBankName($details);
    $missing = [];
    foreach (leadLoginRequiredFields() as $key => $label) {
        $value = trim((string)($details[$key] ?? ''));
        if ($value === '' || ($key === 'login_mode' && !in_array($value, loginModeOptions(), true))) {
            $missing[] = $label;
        }
    }
    return $missing ? 'Complete the following before bank login: ' . implode(', ', $missing) . '.' : null;
}

function loginModeOptions(): array
{
    $defaults = ['ONLINE', 'MAIL', 'EXPRESS', 'PHYSICALLY'];
    global $link;
    if (isset($link) && $link instanceof mysqli && function_exists('getLeadConfiguredDropdowns')) {
        $rows = getLeadConfiguredDropdowns($link, 'login_mode', true);
        if (!empty($rows)) {
            return array_values(array_map(static fn(array $r): string => (string)$r['option_value'], $rows));
        }
    }
    return $defaults;
}

function leadSalesStageOptions(): array
{
    return ['NEW', 'FOLLOWUP', 'DOC_PICKUP', 'REWORK', 'REJECT'];
}

function leadSalesStageMeta(): array
{
    $meta = [
        'NEW' => [
            'label' => 'New',
            'icon' => 'bi-person-badge',
            'badge_class' => 'bg-primary',
            'color_hex' => '#2563EB',
            'description' => 'Fresh lead in initial qualification.'
        ],
        'FOLLOWUP' => [
            'label' => 'Follow-up',
            'icon' => 'bi-arrow-repeat',
            'badge_class' => 'bg-info text-dark',
            'color_hex' => '#0EA5E9',
            'description' => 'Waiting on customer response or next follow-up.'
        ],
        'DOC_PICKUP' => [
            'label' => 'Doc Pickup',
            'icon' => 'bi-file-earmark-check',
            'badge_class' => 'bg-warning text-dark',
            'color_hex' => '#F59E0B',
            'description' => 'Documents collected and ready for login queue.'
        ],
        'REWORK' => [
            'label' => 'Rework',
            'icon' => 'bi-arrow-counterclockwise',
            'badge_class' => 'bg-warning text-dark',
            'color_hex' => '#EA580C',
            'description' => 'Returned by Back Office for missing or corrected documents.'
        ],
        'REJECT' => [
            'label' => 'Reject',
            'icon' => 'bi-x-octagon',
            'badge_class' => 'bg-danger',
            'color_hex' => '#DC2626',
            'description' => 'Lead rejected at sales stage.'
        ],
    ];

    global $link;
    if (isset($link) && $link instanceof mysqli && function_exists('getLeadConfiguredStages')) {
        $rows = getLeadConfiguredStages($link, 'sales');
        foreach ($rows as $row) {
            $key = strtoupper((string)($row['stage_key'] ?? ''));
            if ($key === '' || !isset($meta[$key])) {
                continue;
            }
            if ((string)($row['display_label'] ?? '') !== '') {
                $meta[$key]['label'] = (string)$row['display_label'];
            }
            if ((string)($row['color_hex'] ?? '') !== '') {
                $meta[$key]['color_hex'] = (string)$row['color_hex'];
            }
            if ((string)($row['badge_class'] ?? '') !== '') {
                $meta[$key]['badge_class'] = (string)$row['badge_class'];
            }
            if ((string)($row['icon'] ?? '') !== '') {
                $meta[$key]['icon'] = (string)$row['icon'];
            }
            if ((string)($row['description'] ?? '') !== '') {
                $meta[$key]['description'] = (string)$row['description'];
            }
        }
    }

    return $meta;
}

function loginCaseStatusOptions(): array
{
    return ['LOGIN_QUEUE', 'REWORK', 'LOGIN', 'HOLD', 'PENDING', 'BANK_UNDERWRITING', 'SANCTIONED', 'DISBURSED', 'REJECT'];
}

function loginCaseStatusMeta(): array
{
    $meta = [
        'LOGIN_QUEUE' => [
            'label' => 'Login Queue',
            'icon' => 'bi-inbox',
            'badge_class' => 'bg-secondary',
            'color_hex' => '#64748B',
            'description' => 'Queued for Back Office document verification and bank login.'
        ],
        'REWORK' => [
            'label' => 'Rework',
            'icon' => 'bi-arrow-counterclockwise',
            'badge_class' => 'bg-danger',
            'color_hex' => '#DC2626',
            'description' => 'Returned by Back Office for missing or corrected documents.'
        ],
        'LOGIN' => [
            'label' => 'Login',
            'icon' => 'bi-box-arrow-in-right',
            'badge_class' => 'bg-warning text-dark',
            'color_hex' => '#F59E0B',
            'description' => 'File logged into the bank or lending partner.'
        ],
        'HOLD' => [
            'label' => 'Hold (A.B.N.D.)',
            'icon' => 'bi-pause-circle',
            'badge_class' => 'bg-warning text-dark',
            'color_hex' => '#D97706',
            'description' => 'Case temporarily on hold pending clarification.'
        ],
        'PENDING' => [
            'label' => 'Pending',
            'icon' => 'bi-hourglass-split',
            'badge_class' => 'bg-info text-dark',
            'color_hex' => '#0EA5E9',
            'description' => 'Pending additional bank or customer action.'
        ],
        'BANK_UNDERWRITING' => [
            'label' => 'Bank Underwriting',
            'icon' => 'bi-bank',
            'badge_class' => 'bg-purple',
            'color_hex' => '#7C3AED',
            'description' => 'Under credit evaluation by the bank.'
        ],
        'SANCTIONED' => [
            'label' => 'Sanctioned',
            'icon' => 'bi-patch-check',
            'badge_class' => 'bg-success',
            'color_hex' => '#16A34A',
            'description' => 'Loan approved by the bank.'
        ],
        'DISBURSED' => [
            'label' => 'Disbursed',
            'icon' => 'bi-cash-stack',
            'badge_class' => 'bg-dark',
            'color_hex' => '#1E293B',
            'description' => 'Funds disbursed to customer.'
        ],
        'REJECT' => [
            'label' => 'Reject',
            'icon' => 'bi-x-octagon',
            'badge_class' => 'bg-danger',
            'color_hex' => '#DC2626',
            'description' => 'Case declined or closed.'
        ],
    ];

    global $link;
    if (isset($link) && $link instanceof mysqli && function_exists('getLeadConfiguredStages')) {
        $rows = getLeadConfiguredStages($link, 'login');
        foreach ($rows as $row) {
            $key = strtoupper((string)($row['stage_key'] ?? ''));
            if ($key === '' || !isset($meta[$key])) {
                continue;
            }
            if ((string)($row['display_label'] ?? '') !== '') {
                $meta[$key]['label'] = (string)$row['display_label'];
            }
            if ((string)($row['color_hex'] ?? '') !== '') {
                $meta[$key]['color_hex'] = (string)$row['color_hex'];
            }
            if ((string)($row['badge_class'] ?? '') !== '') {
                $meta[$key]['badge_class'] = (string)$row['badge_class'];
            }
            if ((string)($row['icon'] ?? '') !== '') {
                $meta[$key]['icon'] = (string)$row['icon'];
            }
            if ((string)($row['description'] ?? '') !== '') {
                $meta[$key]['description'] = (string)$row['description'];
            }
        }
    }

    return $meta;
}

function syncLegacyLeadStatus(string $salesStage, ?string $caseStatus = null): string
{
    $case = strtoupper(trim((string)$caseStatus));
    if ($case !== '') {
        return match ($case) {
            'LOGIN_QUEUE', 'REWORK' => 'INTERNAL_UNDERWRITING',
            'LOGIN' => 'LOGIN',
            'HOLD', 'PENDING', 'BANK_UNDERWRITING' => 'BANK_UNDERWRITING',
            'SANCTIONED' => 'SANCTIONED',
            'DISBURSED' => 'DISBURSED',
            'REJECT' => 'REJECT',
            default => 'INTERNAL_UNDERWRITING',
        };
    }

    return match (strtoupper(trim($salesStage))) {
        'FOLLOWUP' => 'FOLLOWUP',
        'DOC_PICKUP', 'REWORK' => 'INTERNAL_UNDERWRITING',
        'REJECT' => 'REJECT',
        default => 'LEAD',
    };
}

function isRejectedLead(array $lead): bool
{
    $case = strtoupper(trim((string)($lead['login_case_status'] ?? '')));
    return $case === 'REJECT' || ($case === '' && strtoupper(trim((string)($lead['lead_stage_new'] ?? ''))) === 'REJECT');
}

function canChangeFinalLeadStatus(?string $role = null, array $lead = []): bool
{
    if (isRejectedLead($lead) && canEditBankLoginFields($role)) {
        return true;
    }
    if ($role !== null) {
        return in_array(strtolower(trim($role)), ['super admin', 'admin'], true);
    }
    return isSuperAdmin() || isAdmin();
}

function isLeadLockedFinal(array $lead): bool
{
    if ((int)($lead['is_locked_final'] ?? 0) === 1) {
        return true;
    }
    $caseStatus = strtoupper(trim((string)($lead['login_case_status'] ?? '')));
    if (in_array($caseStatus, ['DISBURSED', 'REJECT'], true)) {
        return true;
    }
    $salesStage = strtoupper(trim((string)($lead['lead_stage_new'] ?? '')));
    return $salesStage === 'REJECT';
}

function canEditBankLoginFields(?string $role = null): bool
{
    if ($role !== null) {
        $normalized = function_exists('getNormalizedRole') ? getNormalizedRole($role) : trim($role);
        return in_array(strtolower($normalized), ['back office', 'supervisor', 'manager', 'admin', 'super admin'], true);
    }
    return isSuperAdmin() || isAdmin() || isManager() || isSupervisor() || (function_exists('isBackOffice') && isBackOffice());
}

function canEditLeadFields(array $lead, ?string $role = null): bool
{
    if (isLeadLockedFinal($lead)) {
        return canChangeFinalLeadStatus($role, $lead);
    }
    return true;
}

function leadPromoCodes(): array
{
    global $link;
    return array_column(getLeadConfiguredDropdowns($link, 'promo_code', true), 'option_value');
}

function leadSubmittedPromoCode(array $input): string
{
    $value = $input['promo_preset'] ?? '__custom__';
    if ($value === '__custom__') {
        return trim((string)($input['promo_code'] ?? ''));
    }
    return in_array($value, leadPromoCodes(), true) ? $value : '';
}

function leadProductSelectionError(string $loanType, string $promoCode, array $activeTypes, string $previousType = ''): ?string
{
    if ($loanType === '' || ($loanType !== $previousType && !in_array($loanType, $activeTypes, true))) {
        return 'Select an active loan type from Settings.';
    }
    if (trim($promoCode) === '') {
        return 'Select a promo code or enter a custom code.';
    }
    return null;
}

function loanTypeOptions(): array
{
    global $link;
    return array_column(getLeadConfiguredDropdowns($link, 'loan_type', true), 'option_value');
}

function indianBankOptions(): array
{
    require_once __DIR__ . '/../../php_scripts/banks_helper.php';
    global $link;
    if (isset($link) && $link instanceof mysqli) {
        return getActiveBankNames($link);
    }
    return defaultIndianBankNames();
}

function leadStatusBadgeClass(string $status): string
{
    return match (strtoupper($status)) {
        'FOLLOWUP' => 'bg-info text-dark',
        'LEAD' => 'bg-primary',
        'INTERNAL_UNDERWRITING' => 'bg-secondary',
        'LOGIN' => 'bg-warning text-dark',
        'BANK_UNDERWRITING' => 'bg-purple',
        'SANCTIONED' => 'bg-success',
        'DISBURSED' => 'bg-dark',
        'REJECT' => 'bg-danger',
        default => 'bg-light text-dark border'
    };
}

function loginStatusMeta(): array
{
    return [
        '' => ['label' => '—', 'class' => 'bg-light text-dark border'],
        'PENDING' => ['label' => 'Login Pending', 'class' => 'bg-warning text-dark'],
        'SUCCESS' => ['label' => 'Login Success', 'class' => 'bg-success'],
        'REWORK_PENDING' => ['label' => 'Rework Pending', 'class' => 'bg-danger'],
        'REJECTED' => ['label' => 'Login Rejected', 'class' => 'bg-dark'],
    ];
}

function loginStatusBadgeClass(string $status): string
{
    return loginStatusMeta()[$status]['class'] ?? 'bg-light text-dark border';
}

function loginStatusLabel(string $status): string
{
    return loginStatusMeta()[$status]['label'] ?? '—';
}

function parseLeadDateTime(?string $value): ?array
{
    $value = trim((string)$value);
    if ($value === '' || str_starts_with($value, '0000-00-00')) {
        return null;
    }
    $value = str_replace('T', ' ', $value);
    $value = preg_replace('/(\d{2}:\d{2}:\d{2})\.\d+/', '$1', $value) ?? $value;
    if (preg_match('/\d{1,2}:\d{2}/', $value)) {
        $value = preg_replace('/(?:Z|[+-]\d{2}:?\d{2})$/', '', $value) ?? $value;
    } elseif (str_ends_with($value, 'Z')) {
        $value = substr($value, 0, -1);
    }
    $value = trim($value);

    $year = 0;
    $month = 0;
    $day = 0;
    $time = '00:00:00';

    if (preg_match('/^(\d{4})-(\d{2})-(\d{2})(?:\s+(\d{2}):(\d{2})(?::(\d{2}))?)?$/', $value, $match)) {
        $year = (int)$match[1];
        $month = (int)$match[2];
        $day = (int)$match[3];
        if (isset($match[4]) && $match[4] !== '') {
            $time = sprintf('%02d:%02d:%02d', (int)$match[4], (int)$match[5], (int)($match[6] ?? 0));
        }
    } elseif (preg_match('/^(\d{1,2})[\/\-.](\d{1,2})[\/\-.](\d{4})(?:\s+(\d{1,2}):(\d{2})(?::(\d{2}))?(?:\s*([AaPp][Mm]))?)?$/', $value, $match)) {
        $day = (int)$match[1];
        $month = (int)$match[2];
        $year = (int)$match[3];
        if (isset($match[4]) && $match[4] !== '') {
            $hour = (int)$match[4];
            $minute = (int)$match[5];
            $second = (int)($match[6] ?? 0);
            $meridiem = strtoupper((string)($match[7] ?? ''));
            if ($meridiem === 'PM' && $hour < 12) {
                $hour += 12;
            }
            if ($meridiem === 'AM' && $hour === 12) {
                $hour = 0;
            }
            if ($hour > 23 || $minute > 59 || $second > 59) {
                return null;
            }
            $time = sprintf('%02d:%02d:%02d', $hour, $minute, $second);
        }
    } else {
        $timestamp = strtotime($value);
        if ($timestamp === false || $timestamp <= 0) {
            return null;
        }
        $date = date('Y-m-d', $timestamp);
        if ($date === '1970-01-01') {
            return null;
        }
        return [
            'date' => $date,
            'time' => date('H:i:s', $timestamp),
            'datetime' => date('Y-m-d H:i:s', $timestamp),
        ];
    }

    if ($year < 1970 || !checkdate($month, $day, $year)) {
        return null;
    }
    $date = sprintf('%04d-%02d-%02d', $year, $month, $day);
    return [
        'date' => $date,
        'time' => $time,
        'datetime' => $date . ' ' . $time,
    ];
}

function normalizeLeadDate(?string $value): ?string
{
    $parsed = parseLeadDateTime($value);
    return $parsed['date'] ?? null;
}

function normalizeFollowupDate(?string $value): ?string
{
    $parsed = parseLeadDateTime($value);
    return $parsed['datetime'] ?? null;
}

function getAllActiveNonSuperAdminUsers(mysqli $link): array
{
    $superAdminIds = function_exists('getSuperAdminUserIds') ? getSuperAdminUserIds($link) : [1];
    $whereParts = ["(STATUS = 'Active' OR STATUS = '1' OR STATUS = 1)", "ROLE != 'Super Admin'"];
    if (!empty($superAdminIds)) {
        $whereParts[] = 'ID NOT IN (' . implode(',', array_map('intval', $superAdminIds)) . ')';
    }
    if (isManager() || isSupervisor() || (function_exists('isBackOffice') && isBackOffice())) {
        $whereParts[] = "ROLE != 'Admin'";
    }
    $sql = "SELECT ID, NAME, LOGIN_ID, ROLE, TEAM_ID FROM " . tn('TBL_USERS') . " WHERE " . implode(' AND ', $whereParts) . " ORDER BY NAME";
    $result = mysqli_query($link, $sql);
    return $result ? mysqli_fetch_all($result, MYSQLI_ASSOC) : [];
}

function getLeadAssignableTBL_USERS(mysqli $link, bool $isCreateMode = false): array
{
    $accessibleUserIds = getAccessibleUserIds($link);
    if (function_exists('isBackOffice') && isBackOffice() && empty($accessibleUserIds)) {
        return [];
    }

    $superAdminIds = function_exists('getSuperAdminUserIds') ? getSuperAdminUserIds($link) : [1];
    $whereParts = ["(STATUS = 'Active' OR STATUS = '1' OR STATUS = 1)", "ROLE != 'Super Admin'"];
    if (!empty($superAdminIds)) {
        $whereParts[] = 'ID NOT IN (' . implode(',', array_map('intval', $superAdminIds)) . ')';
    }
    if (isManager() || isSupervisor() || (function_exists('isBackOffice') && isBackOffice())) {
        $whereParts[] = "ROLE != 'Admin'";
    }

    if (isOfficer()) {
        $whereParts[] = 'ID = ' . (int)USER_ID;
    } elseif (!isSuperAdmin()) {
        if (!empty($accessibleUserIds)) {
            $whereParts[] = 'ID IN (' . implode(',', array_map('intval', $accessibleUserIds)) . ')';
        } else {
            $whereParts[] = 'ID = ' . (int)USER_ID;
        }
    }

    $sql = "SELECT ID, NAME, LOGIN_ID, ROLE, TEAM_ID FROM " . tn('TBL_USERS') . " WHERE " . implode(' AND ', $whereParts) . " ORDER BY NAME";
    $result = mysqli_query($link, $sql);
    $users = $result ? mysqli_fetch_all($result, MYSQLI_ASSOC) : [];
    if (function_exists('connectorUserOptions') && defined('USER_ID') && defined('USER_ROLE')) {
        $known = [];
        foreach ($users as $user) {
            $known[(int)$user['ID']] = true;
        }
        foreach (connectorUserOptions($link, (int)USER_ID, (string)USER_ROLE) as $connector) {
            if (empty($known[(int)$connector['ID']])) {
                $users[] = $connector;
            }
        }
    }
    return $users;
}

function getLeadAssignableUsers(mysqli $link, bool $isCreateMode = false): array
{
    return getLeadAssignableTBL_USERS($link, $isCreateMode);
}

function canAssignLeadToUserId(mysqli $link, int $targetUserId, bool $isCreateMode = false): bool
{
    if ($targetUserId <= 0) {
        return false;
    }

    foreach (getLeadAssignableTBL_USERS($link, $isCreateMode) as $user) {
        if ((int)$user['ID'] === $targetUserId) {
            return true;
        }
    }

    return false;
}

function canEditLeadAssignment(bool $isCreateMode = false): bool
{
    if (function_exists('isBackOffice') && isBackOffice()) {
        return true;
    }
    return isAdmin() || isManager() || isSupervisor() || isSuperAdmin();
}

function canMoveLeadStage(?string $role = null): bool
{
    if ($role !== null) {
        return in_array(strtolower(trim($role)), ['super admin', 'admin', 'manager', 'supervisor', 'back office'], true);
    }
    return isSuperAdmin() || isAdmin() || isManager() || isSupervisor() || (function_exists('isBackOffice') && isBackOffice());
}

function getUserAdminBranchId(mysqli $link, int $userId): int
{
    static $cache = [];
    if ($userId <= 0) {
        return 0;
    }
    if (array_key_exists($userId, $cache)) {
        return $cache[$userId];
    }

    $stmt = mysqli_prepare($link, "SELECT admin_id FROM " . tn('TBL_USERS') . " WHERE ID = ? LIMIT 1");
    if (!$stmt) {
        $cache[$userId] = 0;
        return 0;
    }
    mysqli_stmt_bind_param($stmt, 'i', $userId);
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    $row = $res ? mysqli_fetch_assoc($res) : null;
    mysqli_stmt_close($stmt);

    $cache[$userId] = $row && !empty($row['admin_id']) ? (int)$row['admin_id'] : 0;
    return $cache[$userId];
}

function canBackOfficeAccessLead(mysqli $link, array $lead): bool
{
    return leadOwnedByActor($link, $lead);
}

function getLeadAuthorizedTeamOptions(mysqli $link): array
{
    $sqlBase = "SELECT ID, COALESCE(NULLIF(NAME, ''), NULLIF(TEAM_NAME, ''), '') AS TEAM_NAME FROM " . tn('TBL_TEAMS');
    if (isSuperAdmin()) {
        $res = mysqli_query($link, $sqlBase . " ORDER BY TEAM_NAME");
        return $res ? mysqli_fetch_all($res, MYSQLI_ASSOC) : [];
    }

    $teamIds = function_exists('getAuthorizedTeamIds')
        ? getAuthorizedTeamIds($link, (int)USER_ID, (string)USER_ROLE, defined('USER_TEAM_ID') ? (int)USER_TEAM_ID : null)
        : [];
    $teamIds = array_values(array_unique(array_filter(array_map('intval', $teamIds), static fn (int $id): bool => $id > 0)));
    if (empty($teamIds)) {
        return [];
    }

    $in = implode(',', $teamIds);
    $res = mysqli_query($link, $sqlBase . " WHERE ID IN ({$in}) ORDER BY TEAM_NAME");
    return $res ? mysqli_fetch_all($res, MYSQLI_ASSOC) : [];
}

function getLeadAuthorizedManagerOptions(mysqli $link): array
{
    if (isSuperAdmin()) {
        $res = mysqli_query($link, "SELECT ID, NAME FROM " . tn('TBL_USERS') . " WHERE ROLE = 'Manager' AND STATUS = 'Active' ORDER BY NAME");
        return $res ? mysqli_fetch_all($res, MYSQLI_ASSOC) : [];
    }
    if (isAdmin() && function_exists('getAdminAssignedManagerIds')) {
        $mgrIds = getAdminAssignedManagerIds($link, (int)USER_ID);
        $mgrIds = array_values(array_unique(array_filter(array_map('intval', $mgrIds), static fn (int $id): bool => $id > 0)));
        if (empty($mgrIds)) {
            return [];
        }
        $in = implode(',', $mgrIds);
        $res = mysqli_query($link, "SELECT ID, NAME FROM " . tn('TBL_USERS') . " WHERE ID IN ({$in}) AND STATUS = 'Active' ORDER BY NAME");
        return $res ? mysqli_fetch_all($res, MYSQLI_ASSOC) : [];
    }
    return [];
}

function getLeadAccessCondition(mysqli $link, string $alias = 'l'): ?string
{
    $scope = function_exists('companyLeadScopeSql') ? companyLeadScopeSql($alias) : '1=1';
    if (function_exists('isConnector') && isConnector()) {
        return '1=0';
    }
    if (isSuperAdmin()) {
        return $scope;
    }

    $normRole = function_exists('getNormalizedRole') ? getNormalizedRole((string)USER_ROLE) : (string)USER_ROLE;
    if ($normRole === 'Admin') {
        return $scope;
    }
    if ($normRole === 'Back Office' || (function_exists('isBackOffice') && isBackOffice())) {
        $accessibleUserIds = getAccessibleUserIds($link);
        $accessibleUserIds[] = defined('USER_ID') ? (int)USER_ID : 0;
        $accessibleUserIds = array_values(array_unique(array_filter(array_map('intval', $accessibleUserIds), static function (int $id): bool {
            return $id > 0;
        })));
        $mine = $accessibleUserIds === []
            ? '1 = 0'
            : leadAssigneeOrCreatorCondition($alias, $accessibleUserIds);
        return "({$mine}) AND {$scope}";
    }

    $accessibleUserIds = getAccessibleUserIds($link);
    if (empty($accessibleUserIds)) {
        return "({$alias}.assigned_to = " . (int)USER_ID . " OR {$alias}.created_by = " . (int)USER_ID . ") AND {$scope}";
    }

    return '(' . leadAssigneeOrCreatorCondition($alias, $accessibleUserIds) . ") AND {$scope}";
}

function getOperationalLeadAccessCondition(mysqli $link, string $alias = 'l', ?int $actorId = null, ?string $actorRole = null): string
{
    if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $alias)) {
        $alias = 'l';
    }
    $userId = $actorId !== null ? $actorId : (defined('USER_ID') ? (int)USER_ID : 0);
    $role = $actorRole !== null ? $actorRole : (defined('USER_ROLE') ? (string)USER_ROLE : '');
    $norm = function_exists('getNormalizedRole') ? getNormalizedRole($role) : $role;
    if ($userId === 1 || $norm === 'Super Admin' || $norm === 'Admin') {
        return '1=1';
    }
    if ($norm === 'Connector') {
        return '(' . $alias . '.connector_user_id = ' . $userId . ' OR ' . $alias . '.assigned_to = ' . $userId . ' OR ' . $alias . '.created_by = ' . $userId . ')';
    }
    $usingSession = $actorId === null && $actorRole === null && defined('USER_ID');
    if ($usingSession) {
        $company = getLeadAccessCondition($link, $alias);
        if ($company === null || $company === '') {
            $company = '1=1';
        }
    } else {
        $company = getHierarchyLeadFilterSQL($link, $userId, $role, $alias);
    }
    $ids = function_exists('visibleConnectorIds') ? visibleConnectorIds($link, $userId, $role) : [];
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static function (int $id): bool {
        return $id > 0;
    })));
    $own = "({$alias}.assigned_to = {$userId} OR {$alias}.created_by = {$userId})";
    $parts = ['(' . $company . ')', $own];
    if ($ids !== []) {
        $parts[] = $alias . '.connector_user_id IN (' . implode(',', $ids) . ')';
    }
    return '(' . implode(' OR ', $parts) . ')';
}

function leadAssigneeOrCreatorCondition(string $alias, array $userIds): string
{
    $in = implode(',', array_map('intval', $userIds));
    return "({$alias}.assigned_to IN ({$in}) OR {$alias}.created_by IN ({$in}))";
}

function leadOwnedByActor(mysqli $link, array $lead): bool
{
    $userId = defined('USER_ID') ? (int)USER_ID : 0;
    $assignedTo = (int)($lead['assigned_to'] ?? 0);
    $createdBy = (int)($lead['created_by'] ?? 0);
    $connectorId = (int)($lead['connector_user_id'] ?? 0);
    if ($userId > 0 && ($assignedTo === $userId || $createdBy === $userId || $connectorId === $userId)) {
        return true;
    }
    $accessibleUserIds = getAccessibleUserIds($link);
    if ($assignedTo > 0 && in_array($assignedTo, $accessibleUserIds, true)) {
        return true;
    }
    if ($createdBy > 0 && in_array($createdBy, $accessibleUserIds, true)) {
        return true;
    }
    return $link
        && function_exists('canModifyConnectorLead')
        && $connectorId > 0
        && canModifyConnectorLead($link, $lead, $userId, defined('USER_ROLE') ? (string)USER_ROLE : '');
}

function leadSalesSheetCaseSql(string $alias = 'l'): string
{
    return "({$alias}.login_case_status IS NULL OR {$alias}.login_case_status = '' OR {$alias}.login_case_status = 'REWORK')";
}

function leadLoginSheetCaseSql(string $alias = 'l'): string
{
    return "({$alias}.login_case_status IS NOT NULL AND {$alias}.login_case_status <> '' AND {$alias}.login_case_status <> 'REWORK')";
}

function leadSheetSide(?string $caseStatus): string
{
    $case = strtoupper(trim((string)$caseStatus));
    return ($case === '' || $case === 'REWORK') ? 'sales' : 'login';
}

function repairHiddenLeadPlacement(mysqli $link): void
{
    $table = tn('TBL_LEADS');
    mysqli_query(
        $link,
        "UPDATE {$table}
         SET lead_stage_new = 'REWORK',
             login_case_status = NULL,
             rework_flag = 1
         WHERE login_case_status = 'REWORK'"
    );
    mysqli_query(
        $link,
        "UPDATE {$table}
         SET lead_stage_new = 'DOC_PICKUP'
         WHERE lead_status_new = 'INTERNAL_UNDERWRITING'
           AND (login_case_status IS NULL OR login_case_status = '')
           AND (lead_stage_new IS NULL OR lead_stage_new = '' OR lead_stage_new NOT IN ('NEW','FOLLOWUP','DOC_PICKUP','REWORK','REJECT'))"
    );
    mysqli_query(
        $link,
        "UPDATE {$table}
         SET login_case_status = 'LOGIN_QUEUE',
             lead_stage_new = CASE
                 WHEN lead_stage_new IS NULL OR lead_stage_new = '' OR lead_stage_new NOT IN ('NEW','FOLLOWUP','DOC_PICKUP','REWORK','REJECT') THEN 'DOC_PICKUP'
                 ELSE lead_stage_new
             END
         WHERE login_case_status IS NOT NULL
           AND login_case_status <> ''
           AND login_case_status NOT IN ('LOGIN_QUEUE','LOGIN','HOLD','PENDING','BANK_UNDERWRITING','SANCTIONED','DISBURSED','REJECT','REWORK')"
    );
}

function logBackOfficeLeadAccess(mysqli $link, string $page): void
{
    static $logged = [];
    if (!(function_exists('isBackOffice') && isBackOffice()) || isset($logged[$page])) {
        return;
    }
    $logged[$page] = true;
    logActivity($link, (int)USER_ID, 'LEAD_ACCESS', 'Back Office accessed Leads: ' . $page);
}

/**
 * Tray / visibility helpers for the multi-stage lead workflow.
 * A lead is visible only to: its telecaller (assigned_to), their Supervisor,
 * their Manager, or a Super Admin. The Back Office team additionally sees leads
 * assigned to their team during internal underwriting / login.
 */

function getLeadTrayOwner(array $lead): array
{
    return [
        'assigned_to' => (int)($lead['assigned_to'] ?? 0),
        'team_id' => (int)($lead['team_id'] ?? 0),
    ];
}

function canDeleteLeadsByRole(?string $role = null): bool
{
    if (function_exists('isSuperAdmin') && isSuperAdmin()) {
        return true;
    }
    $usingSessionRole = $role === null;
    $role = $role ?? (defined('USER_ROLE') ? (string)USER_ROLE : '');
    if (function_exists('getNormalizedRole')) {
        $role = getNormalizedRole($role);
    }
    if ($usingSessionRole && function_exists('isBackOffice') && isBackOffice()) {
        return true;
    }
    return in_array($role, ['Super Admin', 'Admin', 'Manager', 'Supervisor', 'Back Office'], true);
}

function canEditLead(array $lead): bool
{
    if (isSuperAdmin()) {
        return true;
    }
    $normRole = function_exists('getNormalizedRole') ? getNormalizedRole((string)USER_ROLE) : (string)USER_ROLE;
    if ($normRole === 'Admin') {
        return true;
    }
    global $link;
    return $link ? leadOwnedByActor($link, $lead) : false;
}

function canViewLead(mysqli $link, array $lead): bool
{
    if (isSuperAdmin()) {
        return true;
    }
    $normRole = function_exists('getNormalizedRole') ? getNormalizedRole((string)USER_ROLE) : (string)USER_ROLE;
    if ($normRole === 'Admin') {
        return true;
    }
    return leadOwnedByActor($link, $lead);
}

function canPullToTray(array $lead): bool
{
    if (isAdmin() || isManager() || isSuperAdmin() || isSupervisor()) {
        return true;
    }

    return can('manage_leads');
}

function userBelongsToTeam(int $userId, int $teamId): bool
{
    if ($userId <= 0 || $teamId <= 0) {
        return false;
    }

    $link = $GLOBALS['link'] ?? null;
    if (!$link) {
        return false;
    }

    $stmt = mysqli_prepare($link, "SELECT 1 FROM " . tn('TBL_USERS') . " WHERE ID = ? AND TEAM_ID = ? LIMIT 1");
    if (!$stmt) {
        return false;
    }
    mysqli_stmt_bind_param($stmt, 'ii', $userId, $teamId);
    mysqli_stmt_execute($stmt);
    $result = mysqli_stmt_get_result($stmt);
    $ok = (bool)mysqli_fetch_assoc($result);
    mysqli_stmt_close($stmt);

    return $ok;
}

function inLeadManagerChain(mysqli $link, int $ownerUserId): bool
{
    if ($ownerUserId <= 0) {
        return false;
    }

    if (isSuperAdmin()) {
        return true;
    }

    $accessible = getAccessibleUserIds($link);
    if (empty($accessible)) {
        $normRole = function_exists('getNormalizedRole') ? getNormalizedRole((string)USER_ROLE) : (string)USER_ROLE;
        if ($normRole === 'Back Office' || (function_exists('isBackOffice') && isBackOffice())) {
            return false;
        }
        return $ownerUserId === (int)USER_ID;
    }
    return in_array($ownerUserId, $accessible, true);
}

function escapeLikeValue(mysqli $link, string $value): string
{
    return mysqli_real_escape_string(
        $link,
        str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value)
    );
}

if (!function_exists('ensureLeadFilterPreferenceSchema')) {
function ensureLeadFilterPreferenceSchema(mysqli $link): void
{
    if (function_exists('ensureUserPageFilterSchema')) {
        ensureUserPageFilterSchema($link);
    }
}
}

if (!function_exists('getUserPageFilterPreference')) {
function getUserPageFilterPreference(mysqli $link, int $userId, string $pageKey): array
{
    return [];
}
}

if (!function_exists('saveUserPageFilterPreference')) {
function saveUserPageFilterPreference(mysqli $link, int $userId, string $pageKey, array $state): bool
{
    return false;
}
}

function renderPipelineCard(array $lead, string $currentStage, bool $canMoveStage): string
{
    $leadId = (int)($lead['lead_id'] ?? 0);
    $statusKey = strtoupper(trim((string)($currentStage ?: ($lead['lead_status_new'] ?? 'LEAD'))));
    $customerName = htmlspecialchars($lead['customer_name'] ?? ('Lead #' . $leadId), ENT_QUOTES, 'UTF-8');
    $assignedName = htmlspecialchars($lead['assigned_name'] ?? 'Unassigned', ENT_QUOTES, 'UTF-8');
    $companyName = htmlspecialchars($lead['company_name'] ?? '', ENT_QUOTES, 'UTF-8');
    $mobile = htmlspecialchars($lead['mobile'] ?? 'N/A', ENT_QUOTES, 'UTF-8');
    $leadCanViewPhone = canViewFullPhone();
    if ($leadCanViewPhone || $mobile === 'N/A') {
        $phoneBadgeHtml = ($mobile !== 'N/A')
            ? '<a href="tel:' . $mobile . '" class="pl-badge-pill pl-badge-phone" title="Call customer"><i class="bi bi-telephone me-1"></i>' . $mobile . '</a>'
            : '';
    } else {
        $phoneBadgeHtml = '<span class="phone-masked pl-badge-pill pl-badge-phone" style="cursor:pointer;" data-record-id="' . $leadId . '" data-source="LEADS" data-table="' . tn('TBL_LEADS') . '" title="Click to reveal number">' . mask_phone($mobile) . '</span> <button type="button" class="btn btn-sm btn-outline-secondary phone-reveal-btn" data-record-id="' . $leadId . '" data-source="LEADS" data-table="' . tn('TBL_LEADS') . '" title="Reveal number"><i class="bi bi-eye"></i></button>';
    }
    $loanAmount = htmlspecialchars($lead['loan_amount'] ?? '', ENT_QUOTES, 'UTF-8');
    $loanType = htmlspecialchars($lead['loan_type'] ?? '', ENT_QUOTES, 'UTF-8');

    $daysInStage = !empty($lead['updated_at']) ? (int)floor((time() - strtotime($lead['updated_at'])) / 86400) : 0;
    $created = !empty($lead['created_at']) ? date('d M', strtotime($lead['created_at'])) : '—';
    $followup = !empty($lead['next_followup_at']) ? date('d M', strtotime($lead['next_followup_at'])) : '';
    $isOverdue = !empty($lead['next_followup_at']) && strtotime($lead['next_followup_at']) < time();
    $isToday = !empty($lead['next_followup_at']) && date('Y-m-d') === date('Y-m-d', strtotime($lead['next_followup_at']));

    $cardStatusClass = 'status-card-' . strtolower($statusKey);
    if (!empty($lead['rework_flag'])) {
        $cardStatusClass .= ' status-card-rework';
    }

    $viewUrl = url('modules/leads/lead_view.php?id=' . $leadId);
    $draggableAttr = $canMoveStage ? 'draggable="true"' : 'draggable="false"';

    $badgeDays = '';
    if ($daysInStage > 3) {
        $badgeClass = $daysInStage > 7 ? 'pl-aging-danger' : 'pl-aging-warning';
        $badgeDays = '<span class="pl-aging-badge ' . $badgeClass . ' ms-auto">' . $daysInStage . 'd in stage</span>';
    }

    $reworkBadge = '';
    if (!empty($lead['rework_flag'])) {
        $reworkBadge = '<span class="pl-badge-pill pl-badge-rework" title="Rework pending"><i class="bi bi-exclamation-triangle me-1"></i>Rework</span>';
    }

    $loanBadge = '';
    if ($loanAmount !== '') {
        $loanBadge = '<span class="pl-badge-pill pl-badge-loan" title="Loan Amount"><i class="bi bi-wallet2 me-1"></i>' . $loanAmount . '</span>';
    }

    $typeBadge = '';
    if ($loanType !== '') {
        $typeBadge = '<span class="pl-badge-pill pl-badge-type">' . $loanType . '</span>';
    }

    $followupBadge = '';
    if ($followup !== '') {
        $followClass = $isOverdue ? 'text-danger fw-semibold' : ($isToday ? 'text-warning fw-semibold' : 'text-muted');
        $followupBadge = '<span class="' . $followClass . '"><i class="bi bi-clock me-1"></i>' . $followup . '</span>';
    }

    $dragHandle = '';
    if ($canMoveStage) {
        $dragHandle = '<div class="pl-drag-handle" title="Drag to change stage"><i class="bi bi-grip-vertical"></i></div>';
    }

    $companyHtml = $companyName !== '' ? ' &bull; ' . $companyName : '';

    $drawerItems = [];
    if (!empty($lead['login_bank_name'])) {
        $drawerItems[] = '<div class="col-6"><span class="text-muted">Bank:</span> ' . htmlspecialchars($lead['login_bank_name'], ENT_QUOTES, 'UTF-8') . '</div>';
    }
    if (!empty($lead['net_salary'])) {
        $drawerItems[] = '<div class="col-6"><span class="text-muted">Salary:</span> ' . htmlspecialchars($lead['net_salary'], ENT_QUOTES, 'UTF-8') . '</div>';
    }
    if (!empty($lead['loan_tenure'])) {
        $drawerItems[] = '<div class="col-6"><span class="text-muted">Tenure:</span> ' . htmlspecialchars($lead['loan_tenure'], ENT_QUOTES, 'UTF-8') . '</div>';
    }
    if (!empty($lead['followup_count']) && (int)$lead['followup_count'] > 0) {
        $drawerItems[] = '<div class="col-6"><span class="text-muted">Follow-ups:</span> ' . (int)$lead['followup_count'] . '</div>';
    }

    $drawerHtml = '';
    if (!empty($drawerItems) || !empty($lead['remarks'])) {
        $drawerHtml .= '<div class="pl-card-detail"><div class="p-2 bg-light border-top small" style="font-size:0.6875rem;">';
        if (!empty($drawerItems)) {
            $drawerHtml .= '<div class="row g-1">' . implode('', $drawerItems) . '</div>';
        }
        if (!empty($lead['remarks'])) {
            $drawerHtml .= '<div class="mt-1 pt-1 border-top text-secondary"><i class="bi bi-chat-left-text me-1"></i>' . htmlspecialchars($lead['remarks'], ENT_QUOTES, 'UTF-8') . '</div>';
        }
        $drawerHtml .= '</div></div>';
    }

    return '<article class="pl-card ' . $cardStatusClass . '" id="lead-' . $leadId . '" data-lead-id="' . $leadId . '" data-stage="' . htmlspecialchars($statusKey, ENT_QUOTES, 'UTF-8') . '" ' . $draggableAttr . '>
        <div class="pl-card-main">
            <div class="d-flex align-items-start gap-1">
                ' . $dragHandle . '
                <div class="min-w-0 flex-grow-1">
                    <div class="d-flex align-items-center justify-content-between gap-1">
                        <a href="' . $viewUrl . '" class="pl-card-title text-truncate d-block">
                            ' . $customerName . '
                        </a>
                        ' . $badgeDays . '
                    </div>
                    <div class="pl-card-sub text-truncate">
                        <i class="bi bi-person me-1"></i>' . $assignedName . $companyHtml . '
                    </div>
                </div>
            </div>

            <div class="d-flex flex-wrap gap-1 my-2">
                ' . $phoneBadgeHtml . '
                ' . $loanBadge . '
                ' . $typeBadge . '
                ' . $reworkBadge . '
            </div>

            <div class="pl-card-footer">
                <div class="d-flex align-items-center gap-2">
                    ' . $followupBadge . '
                    <span class="pl-card-date" title="Lead created date"><i class="bi bi-calendar3 me-1"></i>' . $created . '</span>
                </div>
                <div class="pl-card-actions">
                    <a href="' . $viewUrl . '" class="pl-action-icon-btn" title="Manage Record">
                        <i class="bi bi-pencil-square"></i>
                    </a>
                    <button type="button" class="pl-action-icon-btn pl-expand-btn" title="Toggle Details">
                        <i class="bi bi-chevron-down"></i>
                    </button>
                </div>
            </div>
        </div>
        ' . $drawerHtml . '
    </article>';
}

function leadSheetDateExpression(string $alias): string
{
    if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $alias)) {
        $alias = 'l';
    }
    $queueAt = "CASE WHEN {$alias}.login_case_status = 'LOGIN_QUEUE' AND {$alias}.pushed_to_login_at > '1970-01-01' THEN {$alias}.pushed_to_login_at END";
    $loginAt = "IF({$alias}.login_date > '1970-01-01', CONCAT({$alias}.login_date, ' 00:00:00'), '1000-01-01 00:00:00')";
    $createdAt = "IF({$alias}.created_at > '1970-01-01', {$alias}.created_at, '1000-01-01 00:00:00')";
    $later = "NULLIF(GREATEST({$loginAt}, {$createdAt}), '1000-01-01 00:00:00')";
    return "COALESCE({$queueAt}, {$later}, {$alias}.created_at, {$alias}.updated_at)";
}

function getLeadDateFilterConfig(?string $range = null, ?string $from = null, ?string $to = null, string $tableAlias = 'l'): array
{
    $range = $range ?: ($_GET['range'] ?? 'this_month');
    $from = $from !== null ? trim($from) : trim((string)($_GET['from'] ?? ''));
    $to = $to !== null ? trim($to) : trim((string)($_GET['to'] ?? ''));

    $validRanges = ['this_month', 'today', 'yesterday', 'last7', 'last30', 'last_month', 'all', 'custom'];
    if (!in_array($range, $validRanges, true)) {
        $range = 'this_month';
    }

    $col = leadSheetDateExpression($tableAlias);
    $sql = "1=1";
    $label = "This Month";
    $startDate = null;
    $endDate = null;

    switch ($range) {
        case 'today':
            $startDate = date('Y-m-d 00:00:00');
            $endDate = date('Y-m-d 23:59:59');
            $sql = "{$col} >= '{$startDate}' AND {$col} <= '{$endDate}'";
            $label = "Today";
            break;

        case 'yesterday':
            $startDate = date('Y-m-d 00:00:00', strtotime('-1 day'));
            $endDate = date('Y-m-d 23:59:59', strtotime('-1 day'));
            $sql = "{$col} >= '{$startDate}' AND {$col} <= '{$endDate}'";
            $label = "Yesterday";
            break;

        case 'last7':
            $startDate = date('Y-m-d 00:00:00', strtotime('-6 days'));
            $endDate = date('Y-m-d 23:59:59');
            $sql = "{$col} >= '{$startDate}' AND {$col} <= '{$endDate}'";
            $label = "Last 7 Days";
            break;

        case 'last30':
            $startDate = date('Y-m-d 00:00:00', strtotime('-29 days'));
            $endDate = date('Y-m-d 23:59:59');
            $sql = "{$col} >= '{$startDate}' AND {$col} <= '{$endDate}'";
            $label = "Last 30 Days";
            break;

        case 'last_month':
            $startDate = date('Y-m-01 00:00:00', strtotime('first day of last month'));
            $endDate = date('Y-m-t 23:59:59', strtotime('last day of last month'));
            $sql = "{$col} >= '{$startDate}' AND {$col} <= '{$endDate}'";
            $label = date('F Y', strtotime('first day of last month'));
            break;

        case 'all':
            $sql = "1=1";
            $label = "All Time";
            break;

        case 'custom':
            $from = normalizeLeadDate($from) ?? '';
            $to = normalizeLeadDate($to) ?? '';
            if ($from && $to) {
                $startDate = $from . ' 00:00:00';
                $endDate = $to . ' 23:59:59';
                $sql = "{$col} >= '{$startDate}' AND {$col} <= '{$endDate}'";
                $label = date('d M Y', strtotime($startDate)) . ' - ' . date('d M Y', strtotime($endDate));
            } elseif ($from) {
                $startDate = $from . ' 00:00:00';
                $sql = "{$col} >= '{$startDate}'";
                $label = 'From ' . date('d M Y', strtotime($startDate));
            } elseif ($to) {
                $endDate = $to . ' 23:59:59';
                $sql = "{$col} <= '{$endDate}'";
                $label = 'Until ' . date('d M Y', strtotime($endDate));
            } else {
                $range = 'this_month';
                $startDate = date('Y-m-01 00:00:00');
                $endDate = date('Y-m-t 23:59:59');
                $sql = "{$col} >= '{$startDate}' AND {$col} <= '{$endDate}'";
                $label = "This Month (" . date('M Y') . ")";
            }
            break;

        case 'this_month':
        default:
            $range = 'this_month';
            $startDate = date('Y-m-01 00:00:00');
            $endDate = date('Y-m-t 23:59:59');
            $sql = "{$col} >= '{$startDate}' AND {$col} <= '{$endDate}'";
            $label = "This Month (" . date('M Y') . ")";
            break;
    }

    return [
        'range' => $range,
        'from' => $from,
        'to' => $to,
        'startDate' => $startDate,
        'endDate' => $endDate,
        'sql' => $sql,
        'label' => $label,
        'column' => $col,
    ];
}

function parseLeadFilterMultiValues($raw, bool $intOnly = false): array
{
    if ($raw === null || $raw === '') {
        return [];
    }
    $items = is_array($raw) ? $raw : [$raw];
    $result = [];
    foreach ($items as $item) {
        if (is_array($item) || is_object($item)) {
            continue;
        }
        foreach (explode(',', (string)$item) as $part) {
            $trimmed = trim($part);
            if ($trimmed === '') {
                continue;
            }
            if ($intOnly) {
                $intVal = (int)$trimmed;
                if ($intVal > 0) {
                    $result[] = $intVal;
                }
            } else {
                $result[] = $trimmed;
            }
        }
    }
    return array_values(array_unique($result));
}

function appendLeadMultiFilterClauses(array &$whereClauses, string &$types, array &$values, array $input, string $mode = 'all'): array
{
    $mode = strtolower(trim($mode));
    $banks = parseLeadFilterMultiValues($input['bank'] ?? null);
    if (!empty($banks)) {
        $ph = implode(', ', array_fill(0, count($banks), '?'));
        $whereClauses[] = "COALESCE(NULLIF(l.login_bank_name, ''), NULLIF(l.bank_name, ''), '') IN ({$ph})";
        $types .= str_repeat('s', count($banks));
        $values = array_merge($values, $banks);
    }

    $statuses = array_values(array_unique(array_map('strtoupper', parseLeadFilterMultiValues($input['status'] ?? null))));
    if (!empty($statuses)) {
        $ph = implode(', ', array_fill(0, count($statuses), '?'));
        if ($mode === 'sales') {
            $whereClauses[] = "COALESCE(NULLIF(l.lead_stage_new, ''), 'NEW') IN ({$ph})";
            $types .= str_repeat('s', count($statuses));
            $values = array_merge($values, $statuses);
        } elseif ($mode === 'login') {
            $whereClauses[] = "l.login_case_status IN ({$ph})";
            $types .= str_repeat('s', count($statuses));
            $values = array_merge($values, $statuses);
        } else {
            $whereClauses[] = "(l.login_case_status IN ({$ph}) OR ((l.login_case_status IS NULL OR l.login_case_status = '') AND COALESCE(NULLIF(l.lead_stage_new, ''), 'NEW') IN ({$ph})))";
            $types .= str_repeat('s', count($statuses) * 2);
            $values = array_merge($values, $statuses, $statuses);
        }
    }

    $officerIds = parseLeadFilterMultiValues($input['officer_id'] ?? $input['assigned_to'] ?? null, true);
    if (!empty($officerIds)) {
        $link = $GLOBALS['link'] ?? null;
        if ($link instanceof mysqli && !isSuperAdmin()) {
            $allowedOfficers = getAccessibleUserIds($link);
            $normRole = function_exists('getNormalizedRole') ? getNormalizedRole((string)USER_ROLE) : (string)USER_ROLE;
            if ($normRole !== 'Back Office' && !(function_exists('isBackOffice') && isBackOffice())) {
                $allowedOfficers[] = (int)USER_ID;
            }
            $allowedOfficers = array_values(array_unique(array_map('intval', $allowedOfficers)));
            $officerIds = array_values(array_intersect($officerIds, $allowedOfficers));
            if (empty($officerIds)) {
                $whereClauses[] = '1 = 0';
            }
        }
        if (!empty($officerIds)) {
            $ph = implode(', ', array_fill(0, count($officerIds), '?'));
            $whereClauses[] = "l.assigned_to IN ({$ph})";
            $types .= str_repeat('i', count($officerIds));
            $values = array_merge($values, $officerIds);
        }
    }

    $teamIds = parseLeadFilterMultiValues($input['team_id'] ?? null, true);
    if (!empty($teamIds)) {
        $link = $GLOBALS['link'] ?? null;
        if ($link instanceof mysqli && !isSuperAdmin() && function_exists('getAuthorizedTeamIds')) {
            $allowedTeams = getAuthorizedTeamIds($link, (int)USER_ID, (string)USER_ROLE, defined('USER_TEAM_ID') ? (int)USER_TEAM_ID : null);
            $allowedTeams = array_values(array_unique(array_map('intval', $allowedTeams)));
            $teamIds = array_values(array_intersect($teamIds, $allowedTeams));
            if (empty($teamIds)) {
                $whereClauses[] = '1 = 0';
            }
        }
        if (!empty($teamIds)) {
            $ph = implode(', ', array_fill(0, count($teamIds), '?'));
            $whereClauses[] = "COALESCE(NULLIF(l.team_id, 0), u.TEAM_ID) IN ({$ph})";
            $types .= str_repeat('i', count($teamIds));
            $values = array_merge($values, $teamIds);
        }
    }

    $loanTypes = parseLeadFilterMultiValues($input['loan_type'] ?? null);
    if (!empty($loanTypes)) {
        $ph = implode(', ', array_fill(0, count($loanTypes), '?'));
        $whereClauses[] = "l.loan_type IN ({$ph})";
        $types .= str_repeat('s', count($loanTypes));
        $values = array_merge($values, $loanTypes);
    }

    $connectorIds = parseLeadFilterMultiValues($input['connector_id'] ?? null, true);
    if (!empty($connectorIds)) {
        $link = $GLOBALS['link'] ?? null;
        if ($link instanceof mysqli && function_exists('visibleConnectorIds')) {
            $allowedConnectors = array_values(array_unique(array_map('intval', visibleConnectorIds($link, (int)USER_ID, (string)USER_ROLE))));
            $connectorIds = array_values(array_intersect($connectorIds, $allowedConnectors));
            if (empty($connectorIds)) {
                $whereClauses[] = '1 = 0';
            }
        }
        if (!empty($connectorIds)) {
            $ph = implode(', ', array_fill(0, count($connectorIds), '?'));
            $whereClauses[] = "l.connector_user_id IN ({$ph})";
            $types .= str_repeat('i', count($connectorIds));
            $values = array_merge($values, $connectorIds);
        }
    }

    return [
        'bank' => $banks,
        'status' => $statuses,
        'officer_id' => $officerIds,
        'team_id' => $teamIds,
        'connector_id' => $connectorIds,
        'loan_type' => $loanTypes,
    ];
}

function buildLeadPipelineFilterQuery(mysqli $link, string $board, array $input, ?string $stage = null): array
{
    $joins = "
        FROM " . tn('TBL_LEADS') . " l
        LEFT JOIN " . tn('TBL_MAIN') . " m ON m.ID = l.cust_id
        LEFT JOIN " . tn('TBL_USERS') . " u ON u.ID = l.assigned_to
        LEFT JOIN " . tn('TBL_TEAMS') . " t ON t.ID = COALESCE(NULLIF(l.team_id, 0), u.TEAM_ID)
        LEFT JOIN " . tn('TBL_USERS') . " sup ON sup.ID = t.SUPERVISOR_ID
    ";

    $whereClauses = [];
    $types = '';
    $values = [];

    $accessCond = getOperationalLeadAccessCondition($link, 'l');
    if ($accessCond !== null && $accessCond !== '') {
        $whereClauses[] = $accessCond;
    }

    if ($board === 'login') {
        $whereClauses[] = leadLoginSheetCaseSql('l');
    } else {
        $whereClauses[] = leadSalesSheetCaseSql('l');
    }

    if ($stage !== null && $stage !== '') {
        if ($board === 'login') {
            $whereClauses[] = "l.login_case_status = ?";
        } else {
            $whereClauses[] = "COALESCE(NULLIF(l.lead_stage_new, ''), 'NEW') = ?";
        }
        $types .= 's';
        $values[] = $stage;
    }

    $range = trim((string)($input['range'] ?? 'this_month'));
    $from = trim((string)($input['from'] ?? ''));
    $to = trim((string)($input['to'] ?? ''));
    $dateCfg = getLeadDateFilterConfig($range, $from, $to, 'l');
    if (!empty($dateCfg['sql']) && $dateCfg['sql'] !== '1=1') {
        $whereClauses[] = $dateCfg['sql'];
    }

    $multiFilters = appendLeadMultiFilterClauses($whereClauses, $types, $values, $input);

    $q = trim((string)($input['q'] ?? $input['search'] ?? ''));
    if ($q !== '') {
        $like = '%' . $q . '%';
        $whereClauses[] = "(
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
        $types .= str_repeat('s', 13);
        for ($i = 0; $i < 12; $i++) {
            $values[] = $like;
        }
        $values[] = $q;
    }

    return [
        'joins' => $joins,
        'where' => !empty($whereClauses) ? ('WHERE ' . implode(' AND ', $whereClauses)) : '',
        'types' => $types,
        'values' => $values,
        'dateFilter' => $dateCfg,
        'filters' => [
            'range' => $dateCfg['range'],
            'from' => $dateCfg['from'],
            'to' => $dateCfg['to'],
            'bank' => implode(',', $multiFilters['bank']),
            'status' => implode(',', $multiFilters['status']),
            'officer_id' => $multiFilters['officer_id'][0] ?? 0,
            'team_id' => $multiFilters['team_id'][0] ?? 0,
            'loan_type' => implode(',', $multiFilters['loan_type']),
            'q' => $q,
        ],
        'multi_filters' => $multiFilters,
    ];
}

function syncLeadNextFollowupMeta(mysqli $link, int $leadId, bool $touchLastContacted = false): void
{
    if ($leadId <= 0) {
        return;
    }
    $doneCnt = 0;
    $cntStmt = mysqli_prepare($link, "SELECT COUNT(*) FROM " . tn('TBL_LEAD_FOLLOWUPS') . " WHERE lead_id = ? AND status = 'DONE'");
    if ($cntStmt) {
        mysqli_stmt_bind_param($cntStmt, 'i', $leadId);
        mysqli_stmt_execute($cntStmt);
        mysqli_stmt_bind_result($cntStmt, $doneCnt);
        mysqli_stmt_fetch($cntStmt);
        mysqli_stmt_close($cntStmt);
    }

    $extra = $touchLastContacted ? ", last_contacted_at = NOW()" : "";
    $upd = mysqli_prepare(
        $link,
        "UPDATE " . tn('TBL_LEADS') . "
         SET followup_count = ?,
             next_followup_at = (SELECT MIN(followup_at) FROM " . tn('TBL_LEAD_FOLLOWUPS') . " WHERE lead_id = ? AND status = 'OPEN'){$extra},
             updated_at = NOW()
         WHERE lead_id = ?"
    );
    if ($upd) {
        mysqli_stmt_bind_param($upd, 'iii', $doneCnt, $leadId, $leadId);
        mysqli_stmt_execute($upd);
        mysqli_stmt_close($upd);
    }
}

function ensureOpenLeadFollowupIfDateProvided(mysqli $link, int $leadId, int $userId, ?string $followupAt, string $note = ''): void
{
    $clean = trim((string)$followupAt);
    if ($leadId <= 0 || $clean === '') {
        return;
    }
    $normalized = normalizeFollowupDate($clean);
    if ($normalized === null) {
        return;
    }

    $chk = mysqli_prepare($link, "SELECT id FROM " . tn('TBL_LEAD_FOLLOWUPS') . " WHERE lead_id = ? AND status = 'OPEN' AND followup_at = ? LIMIT 1");
    if ($chk) {
        mysqli_stmt_bind_param($chk, 'is', $leadId, $normalized);
        mysqli_stmt_execute($chk);
        $exists = mysqli_stmt_get_result($chk)->fetch_assoc();
        mysqli_stmt_close($chk);
        if ($exists) {
            return;
        }
    }

    $custId = 0;
    $cStmt = mysqli_prepare($link, "SELECT cust_id FROM " . tn('TBL_LEADS') . " WHERE lead_id = ? LIMIT 1");
    if ($cStmt) {
        mysqli_stmt_bind_param($cStmt, 'i', $leadId);
        mysqli_stmt_execute($cStmt);
        $cRow = mysqli_stmt_get_result($cStmt)->fetch_assoc();
        mysqli_stmt_close($cStmt);
        $custId = (int)($cRow['cust_id'] ?? 0);
    }

    $finalNote = trim($note) !== '' ? trim($note) : 'Scheduled follow-up';
    $ins = mysqli_prepare(
        $link,
        "INSERT INTO " . tn('TBL_LEAD_FOLLOWUPS') . " (lead_id, client_contact_id, contact_source, user_id, followup_at, note, status, created_at)
         VALUES (?, ?, 'MAIN', ?, ?, ?, 'OPEN', NOW())"
    );
    if ($ins) {
        mysqli_stmt_bind_param($ins, 'iiiss', $leadId, $custId, $userId, $normalized, $finalNote);
        mysqli_stmt_execute($ins);
        mysqli_stmt_close($ins);
    }
    syncLeadNextFollowupMeta($link, $leadId);
}

require_once __DIR__ . '/lead_queue_service.php';
