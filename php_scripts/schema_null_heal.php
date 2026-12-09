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
