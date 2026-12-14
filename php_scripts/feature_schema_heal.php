<?php

require_once __DIR__ . '/data_protection.php';
require_once __DIR__ . '/connector_engine.php';

function featureSchemaObjectReady(mysqli $link, string $sql, string $types, array $params): bool
{
    $stmt = $link->prepare($sql);
    if (!$stmt) {
        error_log('feature_schema_heal prepare: ' . $link->error);
        return false;
    }
    if ($types !== '') {
        $stmt->bind_param($types, ...$params);
    }
    if (!$stmt->execute()) {
        error_log('feature_schema_heal execute: ' . $stmt->error);
        $stmt->close();
        return false;
    }
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row !== null;
}

function featureSchemaReady(mysqli $link): bool
{
    $tableSql = 'SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1';
    foreach (['data_consents', 'data_principal_requests', 'connector_assignments', 'connector_users'] as $table) {
        if (!featureSchemaObjectReady($link, $tableSql, 's', [$table])) {
            return false;
        }
    }
    $columnSql = 'SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? LIMIT 1';
    $leadTable = function_exists('tn') ? tn('TBL_LEADS') : 'leads_table';
    foreach (['connector_user_id', 'connector_payout_percent'] as $column) {
        if (!featureSchemaObjectReady($link, $columnSql, 'ss', [$leadTable, $column])) {
            return false;
        }
    }
    $roleTable = function_exists('tn') ? tn('TBL_ROLES') : 'roles';
    $roleSql = "SELECT 1 FROM {$roleTable} WHERE role_name = 'Connector' LIMIT 1";
    $role = $link->query($roleSql);
    if ($role === false) {
        error_log('feature_schema_heal connector role: ' . $link->error);
        return false;
    }
    return $role->fetch_assoc() !== null;
}

function ensureFeatureSchemaHeal(mysqli $link): bool
{
    static $done = [];
    $dbRes = $link->query('SELECT DATABASE() AS db_name');
    $dbRow = $dbRes ? $dbRes->fetch_assoc() : null;
    $dbName = (string)($dbRow['db_name'] ?? '');
    if ($dbName !== '' && !empty($done[$dbName])) {
        return true;
    }
    $marker = 'feature_schema_heal_20261214';
    if (function_exists('crmSchemaMarked') && crmSchemaMarked($link, $marker)) {
        if ($dbName !== '') {
            $done[$dbName] = true;
        }
        return true;
    }

    ensureDataProtectionSchema($link);
    ensureConnectorSchema($link);
    if (!featureSchemaReady($link)) {
        error_log('feature_schema_heal incomplete on ' . $dbName);
        return false;
    }
    if (function_exists('crmMarkSchema')) {
        crmMarkSchema($link, $marker);
    }
    if (function_exists('crmSchemaMarked') && !crmSchemaMarked($link, $marker)) {
        return false;
    }
    if ($dbName !== '') {
        $done[$dbName] = true;
    }
    return true;
}
