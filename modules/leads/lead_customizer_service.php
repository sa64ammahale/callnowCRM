<?php

function leadCustomizerTable(string $constName, string $defaultTable): string
{
    if (function_exists('tn')) {
        $resolved = tn($constName);
        if ($resolved !== '' && $resolved !== $constName) {
            return $resolved;
        }
    }
    return $defaultTable;
}

function clearLeadCustomizerCache(): void
{
    $GLOBALS['__lead_customizer_cache'] = [
        'columns' => null,
        'stages' => null,
        'dropdowns' => null,
    ];
}

function leadCustomizerDefaultColumns(): array
{
    return [
        ['column_key' => 'login_date', 'display_label' => 'Login Date', 'field_type' => 'date', 'sort_order' => 1],
        ['column_key' => 'customer_name', 'display_label' => 'Customer Name', 'field_type' => 'text', 'sort_order' => 2],
        ['column_key' => 'mobile', 'display_label' => 'Mobile', 'field_type' => 'phone', 'sort_order' => 3],
        ['column_key' => 'company_name', 'display_label' => 'Company Name', 'field_type' => 'text', 'sort_order' => 4],
        ['column_key' => 'net_salary', 'display_label' => 'Net Salary', 'field_type' => 'number', 'sort_order' => 5],
        ['column_key' => 'salary_account', 'display_label' => 'Salary Account', 'field_type' => 'text', 'sort_order' => 6],
        ['column_key' => 'loan_amount', 'display_label' => 'Loan Amount', 'field_type' => 'number', 'sort_order' => 7],
        ['column_key' => 'loan_tenure', 'display_label' => 'Loan Tenure', 'field_type' => 'text', 'sort_order' => 8],
        ['column_key' => 'promo_code', 'display_label' => 'Promo Code', 'field_type' => 'text', 'sort_order' => 9],
        ['column_key' => 'tsa', 'display_label' => 'TSA', 'field_type' => 'text', 'sort_order' => 10],
        ['column_key' => 'login_bank_name', 'display_label' => 'Login Bank', 'field_type' => 'text', 'sort_order' => 11],
        ['column_key' => 'status', 'display_label' => 'Status', 'field_type' => 'select', 'sort_order' => 12],
        ['column_key' => 'login_mode', 'display_label' => 'Login Mode', 'field_type' => 'select', 'sort_order' => 13],
        ['column_key' => 'loan_type', 'display_label' => 'Loan Type', 'field_type' => 'select', 'sort_order' => 14],
        ['column_key' => 'loan_app_no', 'display_label' => 'Loan App No', 'field_type' => 'text', 'sort_order' => 15],
        ['column_key' => 'login_location', 'display_label' => 'Login Location', 'field_type' => 'text', 'sort_order' => 16],
        ['column_key' => 'bank_rm_name', 'display_label' => 'Bank RM Name', 'field_type' => 'text', 'sort_order' => 17],
        ['column_key' => 'bt_details', 'display_label' => 'BT Details', 'field_type' => 'textarea', 'sort_order' => 18],
        ['column_key' => 'remarks', 'display_label' => 'Remarks', 'field_type' => 'textarea', 'sort_order' => 19],
        ['column_key' => 'dsa_name', 'display_label' => 'DSA Name', 'field_type' => 'text', 'sort_order' => 20],
        ['column_key' => 'other_info', 'display_label' => 'Other Info', 'field_type' => 'textarea', 'sort_order' => 21],
    ];
}

function leadCustomizerDefaultStages(): array
{
    return [
        [
            'board' => 'sales',
            'stage_key' => 'NEW',
            'display_label' => 'New',
            'color_hex' => '#2563EB',
            'badge_class' => 'bg-primary',
            'icon' => 'bi-person-badge',
            'description' => 'Fresh lead in initial qualification.',
            'sort_order' => 1,
        ],
        [
            'board' => 'sales',
            'stage_key' => 'FOLLOWUP',
            'display_label' => 'Follow-up',
            'color_hex' => '#0EA5E9',
            'badge_class' => 'bg-info text-dark',
            'icon' => 'bi-arrow-repeat',
            'description' => 'Waiting on customer response or next follow-up.',
            'sort_order' => 2,
        ],
        [
            'board' => 'sales',
            'stage_key' => 'DOC_PICKUP',
            'display_label' => 'Doc Pickup',
            'color_hex' => '#F59E0B',
            'badge_class' => 'bg-warning text-dark',
            'icon' => 'bi-file-earmark-check',
            'description' => 'Documents collected and ready for login queue.',
            'sort_order' => 3,
        ],
        [
            'board' => 'sales',
            'stage_key' => 'REWORK',
            'display_label' => 'Rework',
            'color_hex' => '#EA580C',
            'badge_class' => 'bg-warning text-dark',
            'icon' => 'bi-arrow-counterclockwise',
            'description' => 'Returned by Back Office for missing or corrected documents.',
            'sort_order' => 4,
        ],
        [
            'board' => 'sales',
            'stage_key' => 'REJECT',
            'display_label' => 'Reject',
            'color_hex' => '#DC2626',
            'badge_class' => 'bg-danger',
            'icon' => 'bi-x-octagon',
            'description' => 'Lead rejected at sales stage.',
            'sort_order' => 5,
        ],
        [
            'board' => 'login',
            'stage_key' => 'LOGIN_QUEUE',
            'display_label' => 'Login Queue',
            'color_hex' => '#64748B',
            'badge_class' => 'bg-secondary',
            'icon' => 'bi-inbox',
            'description' => 'Queued for Back Office document verification and bank login.',
            'sort_order' => 1,
        ],
        [
            'board' => 'login',
            'stage_key' => 'REWORK',
            'display_label' => 'Rework',
            'color_hex' => '#DC2626',
            'badge_class' => 'bg-danger',
            'icon' => 'bi-arrow-counterclockwise',
            'description' => 'Returned by Back Office for missing or corrected documents.',
            'sort_order' => 2,
        ],
        [
            'board' => 'login',
            'stage_key' => 'LOGIN',
            'display_label' => 'Login',
            'color_hex' => '#F59E0B',
            'badge_class' => 'bg-warning text-dark',
            'icon' => 'bi-box-arrow-in-right',
            'description' => 'File logged into the bank or lending partner.',
            'sort_order' => 3,
        ],
        [
            'board' => 'login',
            'stage_key' => 'HOLD',
            'display_label' => 'Hold (A.B.N.D.)',
            'color_hex' => '#D97706',
            'badge_class' => 'bg-warning text-dark',
            'icon' => 'bi-pause-circle',
            'description' => 'Case temporarily on hold pending clarification.',
            'sort_order' => 4,
        ],
        [
            'board' => 'login',
            'stage_key' => 'PENDING',
            'display_label' => 'Pending',
            'color_hex' => '#0EA5E9',
            'badge_class' => 'bg-info text-dark',
            'icon' => 'bi-hourglass-split',
            'description' => 'Pending additional bank or customer action.',
            'sort_order' => 5,
        ],
        [
            'board' => 'login',
            'stage_key' => 'BANK_UNDERWRITING',
            'display_label' => 'Bank Underwriting',
            'color_hex' => '#7C3AED',
            'badge_class' => 'bg-purple',
            'icon' => 'bi-bank',
            'description' => 'Under credit evaluation by the bank.',
            'sort_order' => 6,
        ],
        [
            'board' => 'login',
            'stage_key' => 'SANCTIONED',
            'display_label' => 'Sanctioned',
            'color_hex' => '#16A34A',
            'badge_class' => 'bg-success',
            'icon' => 'bi-patch-check',
            'description' => 'Loan approved by the bank.',
            'sort_order' => 7,
        ],
        [
            'board' => 'login',
            'stage_key' => 'DISBURSED',
            'display_label' => 'Disbursed',
            'color_hex' => '#1E293B',
            'badge_class' => 'bg-dark',
            'icon' => 'bi-cash-stack',
            'description' => 'Funds disbursed to customer.',
            'sort_order' => 8,
        ],
        [
            'board' => 'login',
            'stage_key' => 'REJECT',
            'display_label' => 'Reject',
            'color_hex' => '#DC2626',
            'badge_class' => 'bg-danger',
            'icon' => 'bi-x-octagon',
            'description' => 'Case declined or closed.',
            'sort_order' => 9,
        ],
    ];
}

function leadCustomizerDefaultDropdowns(): array
{
    $loanTypes = [
        'Personal Loan',
        'Home Loan',
        'Business Loan',
        'Education Loan',
        'Car Loan',
        'Loan Against Property',
        'Balance Transfer',
        'Credit Card',
        'Working Capital Loan',
        'Professional Loan',
    ];
    $loginModes = ['ONLINE', 'MAIL', 'EXPRESS', 'PHYSICALLY'];

    $rows = [];
    foreach ($loanTypes as $idx => $val) {
        $rows[] = [
            'dropdown_key' => 'loan_type',
            'option_value' => $val,
            'display_label' => $val,
            'sort_order' => $idx + 1,
        ];
    }
    foreach (['Normal', 'Fresh', 'Balance Transfer', 'Balance Transfer + Fresh', 'Parallel', 'Top Up', 'Other'] as $idx => $val) {
        $rows[] = ['dropdown_key' => 'promo_code', 'option_value' => $val, 'display_label' => $val, 'sort_order' => $idx + 1];
    }
    foreach ($loginModes as $idx => $val) {
        $rows[] = [
            'dropdown_key' => 'login_mode',
            'option_value' => $val,
            'display_label' => $val,
            'sort_order' => $idx + 1,
        ];
    }
    return $rows;
}

function seedLeadCustomizerDefaults(mysqli $link, bool $overwriteExisting = false): void
{
    $colTbl = leadCustomizerTable('TBL_LEAD_CUSTOM_COLUMNS', 'lead_custom_columns');
    $stageTbl = leadCustomizerTable('TBL_LEAD_PIPELINE_STAGES', 'lead_pipeline_stages');
    $dropTbl = leadCustomizerTable('TBL_LEAD_DROPDOWN_OPTIONS', 'lead_dropdown_options');

    $colSql = $overwriteExisting
        ? "INSERT INTO `{$colTbl}` (column_key, display_label, field_type, is_system, is_visible, show_in_sheet, show_in_form, is_required, sort_order)
           VALUES (?, ?, ?, 1, 1, 1, 1, 0, ?)
           ON DUPLICATE KEY UPDATE display_label = VALUES(display_label), field_type = VALUES(field_type), is_visible = 1, show_in_sheet = 1, show_in_form = 1, is_required = 0, sort_order = VALUES(sort_order)"
        : "INSERT IGNORE INTO `{$colTbl}` (column_key, display_label, field_type, is_system, is_visible, show_in_sheet, show_in_form, is_required, sort_order)
           VALUES (?, ?, ?, 1, 1, 1, 1, 0, ?)";
    $colStmt = $link->prepare($colSql);
    if ($colStmt) {
        foreach (leadCustomizerDefaultColumns() as $col) {
            $colStmt->bind_param('sssi', $col['column_key'], $col['display_label'], $col['field_type'], $col['sort_order']);
            $colStmt->execute();
        }
        $colStmt->close();
    }

    $stageSql = $overwriteExisting
        ? "INSERT INTO `{$stageTbl}` (board, stage_key, display_label, color_hex, badge_class, icon, description, sort_order, is_active)
           VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1)
           ON DUPLICATE KEY UPDATE display_label = VALUES(display_label), color_hex = VALUES(color_hex), badge_class = VALUES(badge_class), icon = VALUES(icon), description = VALUES(description), sort_order = VALUES(sort_order), is_active = 1"
        : "INSERT IGNORE INTO `{$stageTbl}` (board, stage_key, display_label, color_hex, badge_class, icon, description, sort_order, is_active)
           VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1)";
    $stageStmt = $link->prepare($stageSql);
    if ($stageStmt) {
        foreach (leadCustomizerDefaultStages() as $st) {
            $stageStmt->bind_param(
                'sssssssi',
                $st['board'],
                $st['stage_key'],
                $st['display_label'],
                $st['color_hex'],
                $st['badge_class'],
                $st['icon'],
                $st['description'],
                $st['sort_order']
            );
            $stageStmt->execute();
        }
        $stageStmt->close();
    }

    $dropSql = $overwriteExisting
        ? "INSERT INTO `{$dropTbl}` (dropdown_key, option_value, display_label, sort_order, is_active, is_system)
           VALUES (?, ?, ?, ?, 1, 1)
           ON DUPLICATE KEY UPDATE display_label = VALUES(display_label), sort_order = VALUES(sort_order), is_active = 1, is_system = 1"
        : "INSERT IGNORE INTO `{$dropTbl}` (dropdown_key, option_value, display_label, sort_order, is_active, is_system)
           VALUES (?, ?, ?, ?, 1, 1)";
    $dropStmt = $link->prepare($dropSql);
    if ($dropStmt) {
        foreach (leadCustomizerDefaultDropdowns() as $opt) {
            $dropStmt->bind_param('sssi', $opt['dropdown_key'], $opt['option_value'], $opt['display_label'], $opt['sort_order']);
            $dropStmt->execute();
        }
        $dropStmt->close();
    }
}

function ensureLeadCustomizerSchema(mysqli $link): void
{
    static $ready = false;
    if ($ready) return;
    ensureLeadCustomizerBaseSchema($link);
    if (!function_exists('crmSchemaMarked') || !crmSchemaMarked($link, 'lead_column_stage_rules_v1')) {
        $table = leadCustomizerTable('TBL_LEAD_CUSTOM_COLUMNS', 'lead_custom_columns');
        $column = $link->query("SHOW COLUMNS FROM `{$table}` LIKE 'required_stages'");
        if (!$column || (!$column->num_rows && !$link->query("ALTER TABLE `{$table}` ADD COLUMN required_stages VARCHAR(1000) NOT NULL DEFAULT ''") && $link->errno !== 1060)) {
            throw new RuntimeException('Cannot initialize lead column stage requirements.');
        }
        if (function_exists('crmMarkSchema')) crmMarkSchema($link, 'lead_column_stage_rules_v1');
    }
    $ready = true;
}

function ensureLeadCustomizerBaseSchema(mysqli $link): void
{
    static $done = false;
    if ($done) {
        return;
    }
    if (function_exists('crmSchemaMarked') && crmSchemaMarked($link, 'lead_customizer_schema_ready_20261210_product_lists')) {
        $done = true;
        return;
    }

    if (function_exists('crmSchemaMarked') && crmSchemaMarked($link, 'lead_customizer_schema_ready_20261208_hold_abnd')) {
        $table = leadCustomizerTable('TBL_LEAD_DROPDOWN_OPTIONS', 'lead_dropdown_options');
        $stmt = $link->prepare("INSERT IGNORE INTO `{$table}` (dropdown_key, option_value, display_label, sort_order, is_active, is_system) VALUES ('promo_code', ?, ?, ?, 1, 1)");
        foreach (leadCustomizerDefaultDropdowns() as $option) {
            if ($option['dropdown_key'] === 'promo_code') {
                $stmt->bind_param('ssi', $option['option_value'], $option['display_label'], $option['sort_order']);
                if (!$stmt->execute()) {
                    throw new RuntimeException('Unable to initialize promo codes.');
                }
            }
        }
        $stmt->close();
        crmMarkSchema($link, 'lead_customizer_schema_ready_20261210_product_lists');
        $done = true;
        return;
    }

    $colTbl = leadCustomizerTable('TBL_LEAD_CUSTOM_COLUMNS', 'lead_custom_columns');
    $stageTbl = leadCustomizerTable('TBL_LEAD_PIPELINE_STAGES', 'lead_pipeline_stages');
    $dropTbl = leadCustomizerTable('TBL_LEAD_DROPDOWN_OPTIONS', 'lead_dropdown_options');
    $leadsTbl = tn('TBL_LEADS');

    mysqli_query(
        $link,
        "CREATE TABLE IF NOT EXISTS `{$colTbl}` (
            id INT NOT NULL AUTO_INCREMENT,
            column_key VARCHAR(64) NOT NULL,
            display_label VARCHAR(100) NOT NULL,
            field_type VARCHAR(32) NOT NULL DEFAULT 'text',
            options_json TEXT DEFAULT NULL,
            is_system TINYINT(1) NOT NULL DEFAULT 0,
            is_visible TINYINT(1) NOT NULL DEFAULT 1,
            show_in_sheet TINYINT(1) NOT NULL DEFAULT 1,
            show_in_form TINYINT(1) NOT NULL DEFAULT 1,
            is_required TINYINT(1) NOT NULL DEFAULT 0,
            editable_group VARCHAR(20) NOT NULL DEFAULT 'all',
            sort_order INT NOT NULL DEFAULT 0,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY uniq_column_key (column_key),
            KEY idx_sort_order (sort_order)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
    );

    mysqli_query(
        $link,
        "CREATE TABLE IF NOT EXISTS `{$stageTbl}` (
            id INT NOT NULL AUTO_INCREMENT,
            board VARCHAR(20) NOT NULL,
            stage_key VARCHAR(50) NOT NULL,
            display_label VARCHAR(100) NOT NULL,
            color_hex VARCHAR(20) NOT NULL DEFAULT '#64748B',
            badge_class VARCHAR(80) NOT NULL DEFAULT 'bg-secondary',
            icon VARCHAR(80) NOT NULL DEFAULT 'bi-circle',
            description VARCHAR(255) NOT NULL DEFAULT '',
            sort_order INT NOT NULL DEFAULT 0,
            is_active TINYINT(1) NOT NULL DEFAULT 1,
            updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY uniq_board_stage (board, stage_key),
            KEY idx_board_sort (board, sort_order)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
    );

    mysqli_query(
        $link,
        "CREATE TABLE IF NOT EXISTS `{$dropTbl}` (
            id INT NOT NULL AUTO_INCREMENT,
            dropdown_key VARCHAR(50) NOT NULL,
            option_value VARCHAR(100) NOT NULL,
            display_label VARCHAR(100) NOT NULL,
            sort_order INT NOT NULL DEFAULT 0,
            is_active TINYINT(1) NOT NULL DEFAULT 1,
            is_system TINYINT(1) NOT NULL DEFAULT 0,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY uniq_dropdown_val (dropdown_key, option_value),
            KEY idx_dropdown_sort (dropdown_key, sort_order)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
    );

    $colRes = mysqli_query($link, "SHOW COLUMNS FROM `{$leadsTbl}` LIKE 'custom_fields_json'");
    if ($colRes && mysqli_num_rows($colRes) === 0) {
        mysqli_query($link, "ALTER TABLE `{$leadsTbl}` ADD COLUMN custom_fields_json LONGTEXT DEFAULT NULL");
    }

    $egRes = mysqli_query($link, "SHOW COLUMNS FROM `{$colTbl}` LIKE 'editable_group'");
    if ($egRes && mysqli_num_rows($egRes) === 0) {
        mysqli_query($link, "ALTER TABLE `{$colTbl}` ADD COLUMN editable_group VARCHAR(20) NOT NULL DEFAULT 'all' AFTER is_required");
    }

    seedLeadCustomizerDefaults($link, false);
    mysqli_query($link, "UPDATE `{$stageTbl}` SET sort_order = 5 WHERE board = 'sales' AND stage_key = 'REJECT' AND sort_order = 4");
    mysqli_query($link, "UPDATE `{$stageTbl}` SET display_label = 'Hold (A.B.N.D.)' WHERE board = 'login' AND stage_key = 'HOLD' AND display_label IN ('Hold', 'On Hold', 'HOLD')");
    clearLeadCustomizerCache();

    if (function_exists('crmMarkSchema')) {
        crmMarkSchema($link, 'lead_customizer_schema_ready_20261210_product_lists');
    }
    $done = true;
}

function getLeadConfiguredColumns(mysqli $link, array $filters = []): array
{
    ensureLeadCustomizerSchema($link);

    $cache = $GLOBALS['__lead_customizer_cache']['columns'] ?? null;
    if (!is_array($cache)) {
        $colTbl = leadCustomizerTable('TBL_LEAD_CUSTOM_COLUMNS', 'lead_custom_columns');
        $rows = [];
        $res = mysqli_query($link, "SELECT * FROM `{$colTbl}` ORDER BY sort_order ASC, id ASC");
        if ($res) {
            while ($row = mysqli_fetch_assoc($res)) {
                $rows[] = $row;
            }
        }
        $GLOBALS['__lead_customizer_cache']['columns'] = $rows;
        $cache = $rows;
    }

    return array_values(array_filter($cache, static function (array $row) use ($filters): bool {
        if ((!empty($filters['only_visible']) || !empty($filters['is_active'])) && (int)($row['is_visible'] ?? 0) !== 1) {
            return false;
        }
        if (array_key_exists('is_system', $filters) && (int)($row['is_system'] ?? 0) !== (int)$filters['is_system']) {
            return false;
        }
        if (!empty($filters['show_in_sheet']) && (int)($row['show_in_sheet'] ?? 0) !== 1) {
            return false;
        }
        if (!empty($filters['show_in_form']) && (int)($row['show_in_form'] ?? 0) !== 1) {
            return false;
        }
        return true;
    }));
}

function saveLeadColumnConfig(mysqli $link, array $data): array
{
    ensureLeadCustomizerSchema($link);
    $colTbl = leadCustomizerTable('TBL_LEAD_CUSTOM_COLUMNS', 'lead_custom_columns');

    $id = isset($data['id']) ? (int)$data['id'] : 0;
    $allowedTypes = ['text', 'number', 'date', 'select', 'textarea', 'email', 'phone'];

    $stages = $data['required_stages'] ?? [];
    if (!is_array($stages)) return ['ok' => false, 'error' => 'Invalid stage selection.'];
    $allowed = [];
    foreach (['sales', 'login'] as $board) {
        foreach (getLeadConfiguredStages($link, $board) as $stage) {
            $allowed[] = $board . '/' . $stage['stage_key'];
        }
    }
    if (array_diff($stages, $allowed)) return ['ok' => false, 'error' => 'Unknown required stage.'];
    $stageList = implode(',', array_unique($stages));
    if ($id > 0) {
        $stmt = $link->prepare("SELECT * FROM `{$colTbl}` WHERE id = ? LIMIT 1");
        if (!$stmt) {
            return ['ok' => false, 'error' => 'Failed to prepare column lookup.'];
        }
        $stmt->bind_param('i', $id);
        $stmt->execute();
        $existing = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$existing) {
            return ['ok' => false, 'error' => 'Column not found.'];
        }

        $displayLabel = trim((string)($data['display_label'] ?? $existing['display_label']));
        if ($displayLabel === '') {
            return ['ok' => false, 'error' => 'Display label is required.'];
        }

        $fieldType = strtolower(trim((string)($data['field_type'] ?? $existing['field_type'])));
        if (!in_array($fieldType, $allowedTypes, true)) {
            $fieldType = (string)$existing['field_type'];
        }
        if ((int)$existing['is_system'] === 1) {
            $fieldType = (string)$existing['field_type'];
        }

        $optionsJson = array_key_exists('options_json', $data) ? $data['options_json'] : $existing['options_json'];
        if (is_array($optionsJson)) {
            $optionsJson = json_encode($optionsJson);
        }
        $isVisible = array_key_exists('is_visible', $data)
            ? ((int)$data['is_visible'] ? 1 : 0)
            : (array_key_exists('is_active', $data) ? ((int)$data['is_active'] ? 1 : 0) : (int)$existing['is_visible']);
        $showInSheet = array_key_exists('show_in_sheet', $data) ? ((int)$data['show_in_sheet'] ? 1 : 0) : (int)$existing['show_in_sheet'];
        $showInForm = array_key_exists('show_in_form', $data) ? ((int)$data['show_in_form'] ? 1 : 0) : (int)$existing['show_in_form'];
        $isRequired = array_key_exists('is_required', $data) ? ((int)$data['is_required'] ? 1 : 0) : (int)$existing['is_required'];
        if (!array_key_exists('required_stages', $data)) $stageList = $existing['required_stages'] ?? '';
        $allowedGroups = ['all', 'bank_login', 'admin_only'];
        $editableGroup = strtolower(trim((string)($data['editable_group'] ?? ($existing['editable_group'] ?? 'all'))));
        if (!in_array($editableGroup, $allowedGroups, true)) {
            $editableGroup = (string)($existing['editable_group'] ?? 'all');
        }
        $sortOrder = array_key_exists('sort_order', $data) ? (int)$data['sort_order'] : (int)$existing['sort_order'];

        $upd = $link->prepare(
            "UPDATE `{$colTbl}`
             SET display_label = ?, field_type = ?, options_json = ?, is_visible = ?, show_in_sheet = ?, show_in_form = ?, is_required = ?, required_stages = ?, editable_group = ?, sort_order = ?
             WHERE id = ?"
        );
        if (!$upd) {
            return ['ok' => false, 'error' => 'Failed to prepare column update.'];
        }
        $upd->bind_param('sssiiiissii', $displayLabel, $fieldType, $optionsJson, $isVisible, $showInSheet, $showInForm, $isRequired, $stageList, $editableGroup, $sortOrder, $id);
        $ok = $upd->execute();
        $upd->close();

        clearLeadCustomizerCache();
        return $ok
            ? ['ok' => true, 'id' => $id, 'column_key' => $existing['column_key']]
            : ['ok' => false, 'error' => 'Failed to update column.'];
    }

    $rawKey = strtolower(trim((string)($data['column_key'] ?? '')));
    $columnKey = preg_replace('/[^a-z0-9_]+/', '_', $rawKey);
    $columnKey = trim((string)$columnKey, '_');
    $displayLabel = trim((string)($data['display_label'] ?? ''));

    if ($columnKey === '' || $displayLabel === '') {
        return ['ok' => false, 'error' => 'Column key and display label are required.'];
    }

    $fieldType = strtolower(trim((string)($data['field_type'] ?? 'text')));
    if (!in_array($fieldType, $allowedTypes, true)) {
        $fieldType = 'text';
    }

    $optionsJson = $data['options_json'] ?? null;
    if (is_array($optionsJson)) {
        $optionsJson = json_encode($optionsJson);
    }
    $isVisible = array_key_exists('is_visible', $data)
        ? ((int)$data['is_visible'] ? 1 : 0)
        : (array_key_exists('is_active', $data) ? ((int)$data['is_active'] ? 1 : 0) : 1);
    $showInSheet = array_key_exists('show_in_sheet', $data) ? ((int)$data['show_in_sheet'] ? 1 : 0) : 1;
    $showInForm = array_key_exists('show_in_form', $data) ? ((int)$data['show_in_form'] ? 1 : 0) : 1;
    $isRequired = array_key_exists('is_required', $data) ? ((int)$data['is_required'] ? 1 : 0) : 0;
    $allowedGroups = ['all', 'bank_login', 'admin_only'];
    $editableGroup = strtolower(trim((string)($data['editable_group'] ?? 'all')));
    if (!in_array($editableGroup, $allowedGroups, true)) {
        $editableGroup = 'all';
    }

    if (array_key_exists('sort_order', $data)) {
        $sortOrder = (int)$data['sort_order'];
    } else {
        $maxRes = mysqli_query($link, "SELECT COALESCE(MAX(sort_order), 0) AS max_sort FROM `{$colTbl}`");
        $maxRow = $maxRes ? mysqli_fetch_assoc($maxRes) : null;
        $sortOrder = ((int)($maxRow['max_sort'] ?? 0)) + 1;
    }

    $chk = $link->prepare("SELECT id FROM `{$colTbl}` WHERE column_key = ? LIMIT 1");
    if ($chk) {
        $chk->bind_param('s', $columnKey);
        $chk->execute();
        $dup = $chk->get_result()->fetch_assoc();
        $chk->close();
        if ($dup) {
            return ['ok' => false, 'error' => 'Column key already exists.'];
        }
    }

    $ins = $link->prepare(
        "INSERT INTO `{$colTbl}` (column_key, display_label, field_type, options_json, is_system, is_visible, show_in_sheet, show_in_form, is_required, required_stages, editable_group, sort_order)
         VALUES (?, ?, ?, ?, 0, ?, ?, ?, ?, ?, ?, ?)"
    );
    if (!$ins) {
        return ['ok' => false, 'error' => 'Failed to prepare column insert.'];
    }
    $ins->bind_param('ssssiiiissi', $columnKey, $displayLabel, $fieldType, $optionsJson, $isVisible, $showInSheet, $showInForm, $isRequired, $stageList, $editableGroup, $sortOrder);
    $ok = $ins->execute();
    $insertId = (int)$ins->insert_id;
    $ins->close();

    clearLeadCustomizerCache();
    return $ok
        ? ['ok' => true, 'id' => $insertId, 'column_key' => $columnKey]
        : ['ok' => false, 'error' => 'Failed to create column.'];
}

function deleteLeadCustomColumn(mysqli $link, int $columnId): array
{
    ensureLeadCustomizerSchema($link);
    $colTbl = leadCustomizerTable('TBL_LEAD_CUSTOM_COLUMNS', 'lead_custom_columns');

    $stmt = $link->prepare("SELECT id, is_system FROM `{$colTbl}` WHERE id = ? LIMIT 1");
    if (!$stmt) {
        return ['ok' => false, 'error' => 'Failed to prepare column lookup.'];
    }
    $stmt->bind_param('i', $columnId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$row) {
        return ['ok' => false, 'error' => 'Column not found.'];
    }
    if ((int)$row['is_system'] === 1) {
        return ['ok' => false, 'error' => 'System columns cannot be deleted.'];
    }

    $del = $link->prepare("DELETE FROM `{$colTbl}` WHERE id = ? AND is_system = 0");
    if (!$del) {
        return ['ok' => false, 'error' => 'Failed to prepare column delete.'];
    }
    $del->bind_param('i', $columnId);
    $ok = $del->execute();
    $del->close();

    clearLeadCustomizerCache();
    return $ok ? ['ok' => true] : ['ok' => false, 'error' => 'Failed to delete column.'];
}

function getLeadConfiguredStages(mysqli $link, ?string $board = null, bool $activeOnly = false): array
{
    ensureLeadCustomizerSchema($link);

    $cache = $GLOBALS['__lead_customizer_cache']['stages'] ?? null;
    if (!is_array($cache)) {
        $stageTbl = leadCustomizerTable('TBL_LEAD_PIPELINE_STAGES', 'lead_pipeline_stages');
        $rows = [];
        $res = mysqli_query($link, "SELECT * FROM `{$stageTbl}` ORDER BY board ASC, sort_order ASC, id ASC");
        if ($res) {
            while ($row = mysqli_fetch_assoc($res)) {
                $rows[] = $row;
            }
        }
        $GLOBALS['__lead_customizer_cache']['stages'] = $rows;
        $cache = $rows;
    }

    $boardNorm = ($board !== null && $board !== '') ? strtolower(trim($board)) : null;
    return array_values(array_filter($cache, static function (array $row) use ($boardNorm, $activeOnly): bool {
        if ($boardNorm !== null && strtolower((string)($row['board'] ?? '')) !== $boardNorm) {
            return false;
        }
        if ($activeOnly && (int)($row['is_active'] ?? 0) !== 1) {
            return false;
        }
        return true;
    }));
}

function saveLeadStageConfig(mysqli $link, array $data): array
{
    ensureLeadCustomizerSchema($link);
    $stageTbl = leadCustomizerTable('TBL_LEAD_PIPELINE_STAGES', 'lead_pipeline_stages');

    $id = isset($data['id']) ? (int)$data['id'] : 0;
    $existing = null;

    if ($id > 0) {
        $stmt = $link->prepare("SELECT * FROM `{$stageTbl}` WHERE id = ? LIMIT 1");
        if ($stmt) {
            $stmt->bind_param('i', $id);
            $stmt->execute();
            $existing = $stmt->get_result()->fetch_assoc();
            $stmt->close();
        }
    } else {
        $board = strtolower(trim((string)($data['board'] ?? '')));
        $stageKey = strtoupper(trim((string)($data['stage_key'] ?? '')));
        if ($board !== '' && $stageKey !== '') {
            $stmt = $link->prepare("SELECT * FROM `{$stageTbl}` WHERE board = ? AND stage_key = ? LIMIT 1");
            if ($stmt) {
                $stmt->bind_param('ss', $board, $stageKey);
                $stmt->execute();
                $existing = $stmt->get_result()->fetch_assoc();
                $stmt->close();
            }
        }
    }

    if (!$existing) {
        return ['ok' => false, 'error' => 'Stage not found.'];
    }

    $stageId = (int)$existing['id'];
    $displayLabel = trim((string)($data['display_label'] ?? $existing['display_label']));
    if ($displayLabel === '') {
        return ['ok' => false, 'error' => 'Display label is required.'];
    }

    $colorHex = trim((string)($data['color_hex'] ?? $existing['color_hex']));
    if ($colorHex === '') {
        $colorHex = (string)$existing['color_hex'];
    }
    $badgeClass = trim((string)($data['badge_class'] ?? $existing['badge_class']));
    $icon = trim((string)($data['icon'] ?? $existing['icon']));
    $description = trim((string)($data['description'] ?? $existing['description']));
    $sortOrder = array_key_exists('sort_order', $data) ? (int)$data['sort_order'] : (int)$existing['sort_order'];
    $isActive = array_key_exists('is_active', $data) ? ((int)$data['is_active'] ? 1 : 0) : (int)$existing['is_active'];

    $upd = $link->prepare(
        "UPDATE `{$stageTbl}`
         SET display_label = ?, color_hex = ?, badge_class = ?, icon = ?, description = ?, sort_order = ?, is_active = ?
         WHERE id = ?"
    );
    if (!$upd) {
        return ['ok' => false, 'error' => 'Failed to prepare stage update.'];
    }
    $upd->bind_param('sssssiii', $displayLabel, $colorHex, $badgeClass, $icon, $description, $sortOrder, $isActive, $stageId);
    $ok = $upd->execute();
    $upd->close();

    clearLeadCustomizerCache();
    return $ok ? ['ok' => true, 'id' => $stageId] : ['ok' => false, 'error' => 'Failed to update stage.'];
}

function resetLeadCustomizerDefaults(mysqli $link, string $scope = 'all'): array
{
    ensureLeadCustomizerSchema($link);
    $scope = strtolower(trim($scope));

    $colTbl = leadCustomizerTable('TBL_LEAD_CUSTOM_COLUMNS', 'lead_custom_columns');
    $stageTbl = leadCustomizerTable('TBL_LEAD_PIPELINE_STAGES', 'lead_pipeline_stages');
    $dropTbl = leadCustomizerTable('TBL_LEAD_DROPDOWN_OPTIONS', 'lead_dropdown_options');

    if ($scope === 'columns' || $scope === 'all') {
        mysqli_query($link, "DELETE FROM `{$colTbl}` WHERE is_system = 0");
        $colStmt = $link->prepare(
            "INSERT INTO `{$colTbl}` (column_key, display_label, field_type, is_system, is_visible, show_in_sheet, show_in_form, is_required, sort_order)
             VALUES (?, ?, ?, 1, 1, 1, 1, 0, ?)
             ON DUPLICATE KEY UPDATE display_label = VALUES(display_label), field_type = VALUES(field_type), is_visible = 1, show_in_sheet = 1, show_in_form = 1, is_required = 0, sort_order = VALUES(sort_order)"
        );
        if ($colStmt) {
            foreach (leadCustomizerDefaultColumns() as $col) {
                $colStmt->bind_param('sssi', $col['column_key'], $col['display_label'], $col['field_type'], $col['sort_order']);
                $colStmt->execute();
            }
            $colStmt->close();
        }
    }

    if ($scope === 'stages' || $scope === 'all') {
        $stageStmt = $link->prepare(
            "INSERT INTO `{$stageTbl}` (board, stage_key, display_label, color_hex, badge_class, icon, description, sort_order, is_active)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1)
             ON DUPLICATE KEY UPDATE display_label = VALUES(display_label), color_hex = VALUES(color_hex), badge_class = VALUES(badge_class), icon = VALUES(icon), description = VALUES(description), sort_order = VALUES(sort_order), is_active = 1"
        );
        if ($stageStmt) {
            foreach (leadCustomizerDefaultStages() as $st) {
                $stageStmt->bind_param(
                    'sssssssi',
                    $st['board'],
                    $st['stage_key'],
                    $st['display_label'],
                    $st['color_hex'],
                    $st['badge_class'],
                    $st['icon'],
                    $st['description'],
                    $st['sort_order']
                );
                $stageStmt->execute();
            }
            $stageStmt->close();
        }
    }

    if ($scope === 'dropdowns' || $scope === 'all') {
        mysqli_query($link, "DELETE FROM `{$dropTbl}` WHERE is_system = 0");
        $dropStmt = $link->prepare(
            "INSERT INTO `{$dropTbl}` (dropdown_key, option_value, display_label, sort_order, is_active, is_system)
             VALUES (?, ?, ?, ?, 1, 1)
             ON DUPLICATE KEY UPDATE display_label = VALUES(display_label), sort_order = VALUES(sort_order), is_active = 1, is_system = 1"
        );
        if ($dropStmt) {
            foreach (leadCustomizerDefaultDropdowns() as $opt) {
                $dropStmt->bind_param('sssi', $opt['dropdown_key'], $opt['option_value'], $opt['display_label'], $opt['sort_order']);
                $dropStmt->execute();
            }
            $dropStmt->close();
        }
    }

    if ($scope === 'columns' || $scope === 'all') {
        $link->query("UPDATE `{$colTbl}` SET required_stages = ''");
    }
    clearLeadCustomizerCache();
    return ['ok' => true];
}

function getLeadConfiguredDropdowns(mysqli $link, ?string $dropdownKey = null, bool $activeOnly = true): array
{
    ensureLeadCustomizerSchema($link);

    $cache = $GLOBALS['__lead_customizer_cache']['dropdowns'] ?? null;
    if (!is_array($cache)) {
        $dropTbl = leadCustomizerTable('TBL_LEAD_DROPDOWN_OPTIONS', 'lead_dropdown_options');
        $rows = [];
        $res = mysqli_query($link, "SELECT * FROM `{$dropTbl}` ORDER BY dropdown_key ASC, sort_order ASC, id ASC");
        if ($res) {
            while ($row = mysqli_fetch_assoc($res)) {
                $rows[] = $row;
            }
        }
        $GLOBALS['__lead_customizer_cache']['dropdowns'] = $rows;
        $cache = $rows;
    }

    $keyNorm = $dropdownKey !== null ? strtolower(trim($dropdownKey)) : null;
    return array_values(array_filter($cache, static function (array $row) use ($keyNorm, $activeOnly): bool {
        if ($activeOnly && (int)($row['is_active'] ?? 0) !== 1) {
            return false;
        }
        if ($keyNorm !== null && $keyNorm !== '' && strtolower((string)($row['dropdown_key'] ?? '')) !== $keyNorm) {
            return false;
        }
        return true;
    }));
}

function saveLeadDropdownOption(
    mysqli $link,
    string $dropdownKey,
    string $optionValue,
    ?string $displayLabel = null,
    int $sortOrder = 0,
    int $isActive = 1
): array {
    ensureLeadCustomizerSchema($link);
    $dropTbl = leadCustomizerTable('TBL_LEAD_DROPDOWN_OPTIONS', 'lead_dropdown_options');

    $dropdownKey = strtolower(trim($dropdownKey));
    $optionValue = trim($optionValue);
    $displayLabel = $displayLabel !== null ? trim($displayLabel) : $optionValue;
    if ($displayLabel === '') {
        $displayLabel = $optionValue;
    }

    if ($dropdownKey === '' || $optionValue === '') {
        return ['ok' => false, 'error' => 'Dropdown key and option value are required.'];
    }

    if ($sortOrder <= 0) {
        $maxStmt = $link->prepare("SELECT COALESCE(MAX(sort_order), 0) AS max_sort FROM `{$dropTbl}` WHERE dropdown_key = ?");
        if ($maxStmt) {
            $maxStmt->bind_param('s', $dropdownKey);
            $maxStmt->execute();
            $maxRow = $maxStmt->get_result()->fetch_assoc();
            $maxStmt->close();
            $sortOrder = ((int)($maxRow['max_sort'] ?? 0)) + 1;
        }
    }

    $isActive = $isActive ? 1 : 0;
    $stmt = $link->prepare(
        "INSERT INTO `{$dropTbl}` (dropdown_key, option_value, display_label, sort_order, is_active, is_system)
         VALUES (?, ?, ?, ?, ?, 0)
         ON DUPLICATE KEY UPDATE display_label = VALUES(display_label), sort_order = VALUES(sort_order), is_active = VALUES(is_active)"
    );
    if (!$stmt) {
        return ['ok' => false, 'error' => 'Failed to prepare dropdown save.'];
    }
    $stmt->bind_param('sssii', $dropdownKey, $optionValue, $displayLabel, $sortOrder, $isActive);
    $ok = $stmt->execute();
    $insertId = (int)$stmt->insert_id;
    $stmt->close();

    if ($ok && $insertId <= 0) {
        $sel = $link->prepare("SELECT id FROM `{$dropTbl}` WHERE dropdown_key = ? AND option_value = ? LIMIT 1");
        if ($sel) {
            $sel->bind_param('ss', $dropdownKey, $optionValue);
            $sel->execute();
            $row = $sel->get_result()->fetch_assoc();
            $sel->close();
            $insertId = (int)($row['id'] ?? 0);
        }
    }

    clearLeadCustomizerCache();
    return $ok ? ['ok' => true, 'id' => $insertId] : ['ok' => false, 'error' => 'Failed to save dropdown option.'];
}

function deleteLeadDropdownOption(mysqli $link, int $optionId): array
{
    ensureLeadCustomizerSchema($link);
    $dropTbl = leadCustomizerTable('TBL_LEAD_DROPDOWN_OPTIONS', 'lead_dropdown_options');

    $stmt = $link->prepare("SELECT id, is_system FROM `{$dropTbl}` WHERE id = ? LIMIT 1");
    if (!$stmt) {
        return ['ok' => false, 'error' => 'Failed to prepare dropdown lookup.'];
    }
    $stmt->bind_param('i', $optionId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$row) {
        return ['ok' => false, 'error' => 'Dropdown option not found.'];
    }
    if ((int)$row['is_system'] === 1) {
        return ['ok' => false, 'error' => 'System dropdown options cannot be deleted.'];
    }

    $del = $link->prepare("DELETE FROM `{$dropTbl}` WHERE id = ? AND is_system = 0");
    if (!$del) {
        return ['ok' => false, 'error' => 'Failed to prepare dropdown delete.'];
    }
    $del->bind_param('i', $optionId);
    $ok = $del->execute();
    $del->close();

    clearLeadCustomizerCache();
    return $ok ? ['ok' => true] : ['ok' => false, 'error' => 'Failed to delete dropdown option.'];
}

function canEditCustomFieldGroup(string $editableGroup, ?string $actorRole = null): bool
{
    $group = strtolower(trim($editableGroup));
    return match ($group) {
        'bank_login' => function_exists('canEditBankLoginFields') ? canEditBankLoginFields($actorRole) : false,
        'admin_only' => function_exists('canChangeFinalLeadStatus') ? canChangeFinalLeadStatus($actorRole) : false,
        default => true,
    };
}

function leadColumnRequiredAt(array $column, string $stage): bool
{
    return !empty($column['is_required']) || ($stage !== '' && in_array($stage, explode(',', $column['required_stages'] ?? ''), true));
}

function leadRequiredSystemError(mysqli $link, array $values, string $stage, string $role): ?string
{
    foreach (getLeadConfiguredColumns($link, ['is_system' => 1, 'show_in_form' => 1]) as $column) {
        if (!leadColumnRequiredAt($column, $stage)) continue;
        $key = $column['column_key'];
        if (in_array($key, ['login_mode','loan_app_no','login_location','bank_rm_name','dsa_name'], true) && !canEditBankLoginFields($role)) continue;
        if ($key === 'status') continue;
        if ($key === 'tsa') $key = 'assigned_to';
        if (trim((string)($values[$key] ?? '')) === '') return $column['display_label'] . ' is required.';
    }
    return null;
}

function extractSanitizedCustomFields(mysqli $link, array $rawInput, array $existingCustom, string $actorRole, string $stage = ''): array
{
    $customCols = getLeadConfiguredColumns($link, ['is_active' => 1, 'is_system' => 0]);
    $result = [];

    foreach ($existingCustom as $k => $v) {
        $result[(string)$k] = is_scalar($v) ? trim((string)$v) : '';
    }

    foreach ($customCols as $col) {
        $key = (string)($col['column_key'] ?? '');
        if ($key === '') {
            continue;
        }

        $group = (string)($col['editable_group'] ?? 'all');
        $canEdit = canEditCustomFieldGroup($group, $actorRole);

        if (!$canEdit) {
            if (array_key_exists($key, $existingCustom)) {
                $result[$key] = trim((string)$existingCustom[$key]);
            }
            continue;
        }

        $val = array_key_exists($key, $rawInput)
            ? trim((string)$rawInput[$key])
            : (array_key_exists($key, $existingCustom) ? trim((string)$existingCustom[$key]) : '');

        if (leadColumnRequiredAt($col, $stage) && (int)($col['show_in_form'] ?? 1) === 1 && $val === '') {
            $label = (string)($col['display_label'] ?? $key);
            return [
                'ok' => false,
                'message' => "{$label} is required.",
                'data' => $existingCustom,
                'json' => !empty($existingCustom) ? json_encode($existingCustom, JSON_UNESCAPED_UNICODE) : null,
            ];
        }

        if ($val !== '' || array_key_exists($key, $existingCustom)) {
            $result[$key] = $val;
        }
    }

    return [
        'ok' => true,
        'data' => $result,
        'json' => !empty($result) ? json_encode($result, JSON_UNESCAPED_UNICODE) : null,
    ];
}
