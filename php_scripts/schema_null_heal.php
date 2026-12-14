<?php

function crmParseColumnConstraintError(string $errorMessage): ?array
{
    $patterns = [
        'cannot_be_null' => "/Column '([^']+)' cannot be null/i",
        'missing_default' => "/Field '([^']+)' doesn't have a default value/i",
        'unknown_column' => "/Unknown column '([^']+)'/i",
        'truncated' => "/Data truncated for column '([^']+)'/i",
    ];
    foreach ($patterns as $kind => $pattern) {
        if (preg_match($pattern, $errorMessage, $match)) {
            return ['kind' => $kind, 'column' => $match[1]];
        }
    }
    return null;
}

function crmSchemaIdent(string $name): ?string
{
    if (!preg_match('/^[A-Za-z0-9_]+$/', $name)) {
        return null;
    }
    return '`' . $name . '`';
}

function crmColumnRejectsNullHeal(array $column): bool
{
    $key = strtoupper((string)($column['Key'] ?? ''));
    $extra = strtoupper((string)($column['Extra'] ?? ''));
    if ($key === 'PRI' || str_contains($extra, 'AUTO_INCREMENT') || str_contains($extra, 'ON UPDATE')) {
        return true;
    }
    return false;
}

function crmNullableModifyDefinition(array $column): string
{
    $type = trim((string)($column['Type'] ?? ''));
    $upper = strtoupper($type);
    if (preg_match('/^(TINYTEXT|TEXT|MEDIUMTEXT|LONGTEXT|TINYBLOB|BLOB|MEDIUMBLOB|LONGBLOB|JSON|GEOMETRY|POINT|MULTIPOINT|LINESTRING|POLYGON)/', $upper)) {
        return $type . ' NULL';
    }
    return $type . ' NULL DEFAULT NULL';
}

function crmShowColumn(mysqli $link, string $table, string $column): ?array
{
    $tableSql = crmSchemaIdent($table);
    $columnSql = crmSchemaIdent($column);
    if ($tableSql === null || $columnSql === null) {
        return null;
    }
    $res = mysqli_query($link, "SHOW COLUMNS FROM {$tableSql} LIKE '{$column}'");
    if (!$res) {
        return null;
    }
    $row = mysqli_fetch_assoc($res);
    mysqli_free_result($res);
    return $row ?: null;
}

function crmClearBlankColumnValues(mysqli $link, string $table, string $column, array $meta): void
{
    $type = strtoupper((string)($meta['Type'] ?? ''));
    $textual = str_starts_with($type, 'ENUM')
        || str_starts_with($type, 'SET')
        || str_contains($type, 'CHAR')
        || str_contains($type, 'TEXT');
    if (!$textual) {
        return;
    }
    $tableSql = crmSchemaIdent($table);
    $columnSql = crmSchemaIdent($column);
    if ($tableSql === null || $columnSql === null) {
        return;
    }
    mysqli_query($link, "UPDATE {$tableSql} SET {$columnSql} = NULL WHERE {$columnSql} = ''");
}

function crmHealColumnAllowsNull(mysqli $link, string $table, string $column, ?string $addDefinition = null): bool
{
    $tableSql = crmSchemaIdent($table);
    $columnSql = crmSchemaIdent($column);
    if ($tableSql === null || $columnSql === null) {
        return false;
    }

    $meta = crmShowColumn($link, $table, $column);
    if (!$meta) {
        if ($addDefinition === null || trim($addDefinition) === '') {
            return false;
        }
        $ok = mysqli_query($link, "ALTER TABLE {$tableSql} ADD COLUMN {$columnSql} {$addDefinition}");
        if (!$ok) {
            error_log("schema_null_heal add {$table}.{$column}: " . mysqli_error($link));
            return false;
        }
        return true;
    }

    if (strtoupper((string)($meta['Null'] ?? '')) === 'YES') {
        return true;
    }
    if (crmColumnRejectsNullHeal($meta)) {
        error_log("schema_null_heal skipped {$table}.{$column}: primary, auto-increment, or ON UPDATE column");
        return false;
    }

    $definition = crmNullableModifyDefinition($meta);
    $ok = mysqli_query($link, "ALTER TABLE {$tableSql} MODIFY COLUMN {$columnSql} {$definition}");
    if (!$ok) {
        error_log("schema_null_heal modify {$table}.{$column}: " . mysqli_error($link));
        return false;
    }
    crmClearBlankColumnValues($link, $table, $column, $meta);
    return true;
}

function crmApplyColumnSpec(mysqli $link, string $table, string $column, string $definition): bool
{
    $tableSql = crmSchemaIdent($table);
    $columnSql = crmSchemaIdent($column);
    if ($tableSql === null || $columnSql === null || trim($definition) === '') {
        return false;
    }
    $ok = mysqli_query($link, "ALTER TABLE {$tableSql} MODIFY COLUMN {$columnSql} {$definition}");
    if (!$ok) {
        error_log("schema_null_heal align {$table}.{$column}: " . mysqli_error($link));
    }
    return (bool)$ok;
}

function crmHealNullableColumns(mysqli $link, string $table, array $specs): bool
{
    $ok = true;
    foreach ($specs as $column => $definition) {
        if (!is_string($column) || !is_string($definition)) {
            continue;
        }
        if (!crmHealColumnAllowsNull($link, $table, $column, $definition)) {
            $ok = false;
        }
    }
    return $ok;
}

function crmHealFromStatementError(mysqli $link, string $table, string $errorMessage, array $specs = []): bool
{
    $parsed = crmParseColumnConstraintError($errorMessage);
    if ($parsed === null) {
        $looksLikeSchema = stripos($errorMessage, 'cannot be null') !== false
            || stripos($errorMessage, 'Unknown column') !== false
            || stripos($errorMessage, 'Data truncated') !== false
            || stripos($errorMessage, "doesn't have a default value") !== false;
        if (!$looksLikeSchema || $specs === []) {
            return false;
        }
        return crmHealNullableColumns($link, $table, $specs);
    }

    $column = $parsed['column'];
    $spec = isset($specs[$column]) && is_string($specs[$column]) ? $specs[$column] : null;
    if ($parsed['kind'] === 'unknown_column') {
        return $spec !== null && crmHealColumnAllowsNull($link, $table, $column, $spec);
    }

    $healed = crmHealColumnAllowsNull($link, $table, $column, $spec);
    if ($parsed['kind'] === 'truncated' && $spec !== null) {
        $meta = crmShowColumn($link, $table, $column);
        if ($meta) {
            crmClearBlankColumnValues($link, $table, $column, $meta);
        }
        if (crmApplyColumnSpec($link, $table, $column, $spec)) {
            $healed = true;
        }
    }
    if (!$healed && $specs !== []) {
        return crmHealNullableColumns($link, $table, $specs);
    }
    return $healed;
}

function crmExecPreparedHeal(mysqli $link, string $table, string $sql, string $types, array $params, array $specs = []): array
{
    $lastErr = '';
    for ($attempt = 0; $attempt < 2; $attempt++) {
        $stmt = mysqli_prepare($link, $sql);
        if (!$stmt) {
            $lastErr = mysqli_error($link);
            if ($attempt === 0 && crmHealFromStatementError($link, $table, $lastErr, $specs)) {
                continue;
            }
            break;
        }
        if ($types !== '') {
            mysqli_stmt_bind_param($stmt, $types, ...$params);
        }
        if (mysqli_stmt_execute($stmt)) {
            $insertId = (int)mysqli_insert_id($link);
            mysqli_stmt_close($stmt);
            return ['ok' => true, 'error' => '', 'insert_id' => $insertId];
        }
        $lastErr = mysqli_stmt_error($stmt) ?: mysqli_error($link);
        mysqli_stmt_close($stmt);
        if ($attempt === 0 && crmHealFromStatementError($link, $table, $lastErr, $specs)) {
            continue;
        }
        break;
    }
    return ['ok' => false, 'error' => $lastErr, 'insert_id' => 0];
}

function crmLeadNullableColumnSpecs(): array
{
    return [
        'rework_stage' => "ENUM('','INTERNAL','BANK') NULL DEFAULT NULL",
        'login_case_status' => "ENUM('LOGIN_QUEUE','REWORK','LOGIN','HOLD','PENDING','BANK_UNDERWRITING','SANCTIONED','DISBURSED','REJECT') NULL DEFAULT NULL",
        'login_mode' => "ENUM('','ONLINE','MAIL','EXPRESS','PHYSICALLY') NULL DEFAULT NULL",
        'login_status' => "ENUM('','PENDING','SUCCESS','REWORK_PENDING','REJECTED') NULL DEFAULT NULL",
        'pushed_to_login_at' => "DATETIME NULL DEFAULT NULL",
        'pushed_to_login_by' => "INT NULL DEFAULT NULL",
        'locked_at' => "DATETIME NULL DEFAULT NULL",
        'locked_by' => "INT NULL DEFAULT NULL",
        'cust_id' => "INT NULL DEFAULT NULL",
        'parent_lead_id' => "INT NULL DEFAULT NULL",
        'back_office_user_id' => "INT NULL DEFAULT NULL",
        'rework_reason' => "TEXT NULL",
        'other_info_2' => "VARCHAR(255) NULL DEFAULT NULL",
        'custom_fields_json' => "LONGTEXT NULL",
        'stage_dates' => "LONGTEXT NULL",
        'login_date' => "DATE NULL DEFAULT NULL",
    ];
}

function crmDailyNullableCatalog(): array
{
    $leads = function_exists('tn') ? tn('TBL_LEADS') : 'leads_table';
    $users = function_exists('tn') ? tn('TBL_USERS') : 'users';
    $teams = function_exists('tn') ? tn('TBL_TEAMS') : 'teams';
    $main = function_exists('tn') ? tn('TBL_MAIN') : 'main_database';
    $archive = function_exists('tn') ? tn('TBL_MAIN_ARCHIVE') : 'main_database_archive';
    $temp = function_exists('tn') ? tn('TBL_TEMP') : 'temporary_database';

    return [
        $leads => crmLeadNullableColumnSpecs(),
        'lead_custom_columns' => ['options_json' => 'TEXT NULL'],
        'crm_notifications' => ['snooze_until' => 'DATETIME NULL DEFAULT NULL'],
        'crm_announcements' => ['expires_at' => 'DATETIME NULL DEFAULT NULL'],
        $users => [
            'TEAM_ID' => 'INT NULL DEFAULT NULL',
            'supervisor_id' => 'INT NULL DEFAULT NULL',
            'manager_id' => 'INT NULL DEFAULT NULL',
            'admin_id' => 'INT NULL DEFAULT NULL',
            'profile_photo' => 'VARCHAR(255) NULL DEFAULT NULL',
            'profile_picture' => 'LONGTEXT NULL',
            'profile_picture_blob' => 'MEDIUMBLOB NULL',
        ],
        $teams => [
            'SUPERVISOR_ID' => 'INT NULL DEFAULT NULL',
            'MANAGER_ID' => 'INT NULL DEFAULT NULL',
            'admin_id' => 'INT NULL DEFAULT NULL',
        ],
        $main => [
            'BATCH_ASSIGNED_AT' => 'DATETIME NULL DEFAULT NULL',
            'MAINDATABASE_CALL_DIALED_USER' => 'INT NULL DEFAULT NULL',
        ],
        $archive => [
            'BATCH_ASSIGNED_AT' => 'DATETIME NULL DEFAULT NULL',
            'MAINDATABASE_CALL_DIALED_USER' => 'INT NULL DEFAULT NULL',
        ],
        $temp => [
            'BATCH_ASSIGNED_AT' => 'DATETIME NULL DEFAULT NULL',
            'CALL_DIALED_TELECALLER' => 'INT NULL DEFAULT NULL',
        ],
        'super_admin_account' => [
            'current_period_ends_at' => 'DATETIME NULL DEFAULT NULL',
            'trial_ends_at' => 'DATETIME NULL DEFAULT NULL',
        ],
    ];
}

function crmDailyEnumAlignCatalog(): array
{
    $leads = function_exists('tn') ? tn('TBL_LEADS') : 'leads_table';
    $users = function_exists('tn') ? tn('TBL_USERS') : 'users';
    return [
        $users => [
            'current_calling_db' => "ENUM('temporary','main','leads') NOT NULL DEFAULT 'temporary'",
        ],
        $leads => [
            'lead_stage_new' => "ENUM('NEW','FOLLOWUP','DOC_PICKUP','REWORK','REJECT') NOT NULL DEFAULT 'NEW'",
            'login_case_status' => "ENUM('LOGIN_QUEUE','REWORK','LOGIN','HOLD','PENDING','BANK_UNDERWRITING','SANCTIONED','DISBURSED','REJECT') NULL DEFAULT NULL",
            'login_mode' => "ENUM('','ONLINE','MAIL','EXPRESS','PHYSICALLY') NULL DEFAULT NULL",
            'login_status' => "ENUM('','PENDING','SUCCESS','REWORK_PENDING','REJECTED') NULL DEFAULT NULL",
            'rework_stage' => "ENUM('','INTERNAL','BANK') NULL DEFAULT NULL",
        ],
        'lead_reservations' => [
            'state' => "ENUM('RESERVED','DIALING','COMPLETED','EXPIRED','RELEASED','SKIPPED') NOT NULL DEFAULT 'RESERVED'",
        ],
    ];
}

function crmDailyRetypeCatalog(): array
{
    $activity = function_exists('tn') ? tn('TBL_ACTIVITY_LOG') : 'activity_log';
    return [
        $activity => [
            'ACTION_TYPE' => 'VARCHAR(50) NOT NULL',
        ],
    ];
}

function crmTableExists(mysqli $link, string $table): bool
{
    if (crmSchemaIdent($table) === null) {
        return false;
    }
    $safe = str_replace(['\\', "'"], ['\\\\', "\\'"], $table);
    $res = mysqli_query($link, "SHOW TABLES LIKE '{$safe}'");
    if (!$res) {
        return false;
    }
    $exists = mysqli_fetch_row($res) !== null;
    mysqli_free_result($res);
    return $exists;
}

function crmEnumMemberList(string $definition): array
{
    if (!preg_match('/enum\s*\((.*)\)/is', $definition, $match)) {
        return [];
    }
    preg_match_all("/'((?:\\\\'|[^'])*)'/", $match[1], $parts);
    $members = [];
    foreach ($parts[1] as $member) {
        $members[] = str_replace(["\\'", '\\\\'], ["'", '\\'], $member);
    }
    return $members;
}

function crmQuoteEnumMember(string $member): string
{
    return "'" . str_replace(['\\', "'"], ['\\\\', "\\'"], $member) . "'";
}

function crmAlignEnumColumn(mysqli $link, string $table, string $column, string $spec): bool
{
    $meta = crmShowColumn($link, $table, $column);
    if (!$meta) {
        return crmHealColumnAllowsNull($link, $table, $column, $spec);
    }
    $existingType = (string)($meta['Type'] ?? '');
    if (stripos($existingType, 'enum') !== 0) {
        return true;
    }
    $specMembers = crmEnumMemberList($spec);
    if ($specMembers === []) {
        error_log("schema_null_heal enum spec missing members {$table}.{$column}");
        return false;
    }
    $existingMembers = crmEnumMemberList($existingType);
    $merged = $specMembers;
    foreach ($existingMembers as $member) {
        if (!in_array($member, $merged, true)) {
            $merged[] = $member;
        }
    }
    $missing = array_diff($specMembers, $existingMembers);
    $specNullable = !preg_match('/\bNOT\s+NULL\b/i', $spec);
    $currentlyNullable = strtoupper((string)($meta['Null'] ?? '')) === 'YES';
    $wantNullable = $specNullable || $currentlyNullable;
    $nullChanges = $wantNullable !== $currentlyNullable;
    if ($missing === [] && !$nullChanges) {
        return true;
    }
    $quoted = implode(',', array_map('crmQuoteEnumMember', $merged));
    $nullSql = $wantNullable ? 'NULL' : 'NOT NULL';
    $defaultSql = $wantNullable ? ' DEFAULT NULL' : '';
    if (!$wantNullable && preg_match("/\\bDEFAULT\\s+('(?:\\\\'|[^'])*'|NULL)/i", $spec, $defaultMatch)) {
        $defaultSql = ' DEFAULT ' . $defaultMatch[1];
    }
    $tableSql = crmSchemaIdent($table);
    $columnSql = crmSchemaIdent($column);
    if ($tableSql === null || $columnSql === null) {
        return false;
    }
    $definition = "ENUM({$quoted}) {$nullSql}{$defaultSql}";
    $ok = mysqli_query($link, "ALTER TABLE {$tableSql} MODIFY COLUMN {$columnSql} {$definition}");
    if (!$ok) {
        error_log("schema_null_heal enum {$table}.{$column}: " . mysqli_error($link));
        return false;
    }
    if ($wantNullable) {
        crmClearBlankColumnValues($link, $table, $column, $meta);
    }
    return true;
}

function crmRetypeColumn(mysqli $link, string $table, string $column, string $definition): bool
{
    $meta = crmShowColumn($link, $table, $column);
    if (!$meta) {
        return crmHealColumnAllowsNull($link, $table, $column, $definition);
    }
    $type = strtolower((string)($meta['Type'] ?? ''));
    if (preg_match('/^varchar\((\d+)\)/', $type, $width) && stripos($definition, 'VARCHAR(50)') !== false && (int)$width[1] >= 50) {
        return true;
    }
    if (!str_starts_with($type, 'enum') && !str_starts_with($type, 'varchar') && !str_starts_with($type, 'char')) {
        return true;
    }
    $tableSql = crmSchemaIdent($table);
    $columnSql = crmSchemaIdent($column);
    if ($tableSql === null || $columnSql === null) {
        return false;
    }
    $ok = mysqli_query($link, "ALTER TABLE {$tableSql} MODIFY COLUMN {$columnSql} {$definition}");
    if (!$ok) {
        error_log("schema_null_heal retype {$table}.{$column}: " . mysqli_error($link));
    }
    return (bool)$ok;
}

function crmSettingValue(mysqli $link, string $key): ?string
{
    $table = function_exists('tn') ? tn('TBL_APP_SETTINGS') : 'app_settings';
    $tableSql = crmSchemaIdent($table);
    if ($tableSql === null) {
        return null;
    }
    $stmt = mysqli_prepare($link, "SELECT setting_value FROM {$tableSql} WHERE setting_key = ? LIMIT 1");
    if (!$stmt) {
        return null;
    }
    mysqli_stmt_bind_param($stmt, 's', $key);
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    $row = $res ? mysqli_fetch_assoc($res) : null;
    mysqli_stmt_close($stmt);
    if (!$row) {
        return null;
    }
    return (string)($row['setting_value'] ?? '');
}

function crmSaveSettingValue(mysqli $link, string $key, string $value): bool
{
    $table = function_exists('tn') ? tn('TBL_APP_SETTINGS') : 'app_settings';
    $tableSql = crmSchemaIdent($table);
    if ($tableSql === null) {
        return false;
    }
    $stmt = mysqli_prepare(
        $link,
        "INSERT INTO {$tableSql} (setting_key, setting_value) VALUES (?, ?)
         ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)"
    );
    if (!$stmt) {
        error_log('schema_null_heal marker prepare: ' . mysqli_error($link));
        return false;
    }
    mysqli_stmt_bind_param($stmt, 'ss', $key, $value);
    $ok = mysqli_stmt_execute($stmt);
    if (!$ok) {
        error_log('schema_null_heal marker: ' . mysqli_stmt_error($stmt));
    }
    mysqli_stmt_close($stmt);
    return $ok;
}

function crmRunSchemaNullHeal(mysqli $link): bool
{
    $ok = true;
    foreach (crmDailyNullableCatalog() as $table => $specs) {
        if (!crmTableExists($link, $table)) {
            continue;
        }
        if (!crmHealNullableColumns($link, $table, $specs)) {
            $ok = false;
        }
    }
    foreach (crmDailyEnumAlignCatalog() as $table => $specs) {
        if (!crmTableExists($link, $table)) {
            continue;
        }
        foreach ($specs as $column => $definition) {
            if (!crmAlignEnumColumn($link, $table, $column, $definition)) {
                $ok = false;
            }
        }
    }
    foreach (crmDailyRetypeCatalog() as $table => $specs) {
        if (!crmTableExists($link, $table)) {
            continue;
        }
        foreach ($specs as $column => $definition) {
            if (!crmRetypeColumn($link, $table, $column, $definition)) {
                $ok = false;
            }
        }
    }
    crmClearInvalidLeadDates($link);
    return $ok;
}

function crmClearInvalidLeadDates(mysqli $link): void
{
    $table = function_exists('tn') ? tn('TBL_LEADS') : 'leads_table';
    if (!crmTableExists($link, $table)) {
        return;
    }
    $tableSql = crmSchemaIdent($table);
    if ($tableSql === null) {
        return;
    }
    if (crmShowColumn($link, $table, 'login_date')) {
        if (!mysqli_query($link, "UPDATE {$tableSql} SET `login_date` = NULL WHERE `login_date` IS NOT NULL AND (`login_date` = '0000-00-00' OR `login_date` < '1970-01-02')")) {
            error_log('schema_null_heal clear login_date: ' . mysqli_error($link));
        }
    }
    if (crmShowColumn($link, $table, 'pushed_to_login_at')) {
        if (!mysqli_query($link, "UPDATE {$tableSql} SET `pushed_to_login_at` = NULL WHERE `pushed_to_login_at` IS NOT NULL AND `pushed_to_login_at` < '1970-01-02'")) {
            error_log('schema_null_heal clear pushed_to_login_at: ' . mysqli_error($link));
        }
    }
}

function ensureDailySchemaNullHeal(mysqli $link): bool
{
    require_once __DIR__ . '/notification_schema.php';
    try {
        ensureNotificationSchema($link);
    } catch (Throwable $e) {
        error_log('Notification schema repair failed: ' . $e->getMessage());
    }
    static $done = [];
    $dbRes = mysqli_query($link, 'SELECT DATABASE() AS db_name');
    $dbRow = $dbRes ? mysqli_fetch_assoc($dbRes) : null;
    $dbName = (string)($dbRow['db_name'] ?? '');
    if ($dbName !== '' && !empty($done[$dbName])) {
        return true;
    }
    $today = date('Y-m-d');
    $marker = 'schema_null_heal_day';
    if (crmSettingValue($link, $marker) === $today) {
        if ($dbName !== '') {
            $done[$dbName] = true;
        }
        return true;
    }
    $ok = crmRunSchemaNullHeal($link);
    if (!$ok) {
        return false;
    }
    if (!crmSaveSettingValue($link, $marker, $today)) {
        return false;
    }
    if ($dbName !== '') {
        $done[$dbName] = true;
    }
    return true;
}
