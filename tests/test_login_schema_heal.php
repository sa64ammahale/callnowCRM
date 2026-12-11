<?php
ini_set('display_errors', '1');
error_reporting(E_ALL);

require_once __DIR__ . '/../php_scripts/config.php';
require_once __DIR__ . '/../php_scripts/login_schema_heal.php';

function heal_fail(string $message): void {
    fwrite(STDERR, "FAIL: {$message}\n");
    exit(1);
}

$dbRes = $link->query('SELECT DATABASE() AS db');
$dbRow = $dbRes ? $dbRes->fetch_assoc() : null;
$dbName = (string)($dbRow['db'] ?? '');
if (!str_starts_with($dbName, 'callnow_')) {
    heal_fail('refusing to heal database ' . $dbName);
}

if (!ensureLoginSchemaHeal($link)) {
    heal_fail('ensureLoginSchemaHeal returned false: ' . $link->error);
}
if (!ensureLoginSchemaHeal($link)) {
    heal_fail('second call returned false');
}

$marker = $link->prepare("SELECT setting_value FROM " . tn('TBL_APP_SETTINGS') . " WHERE setting_key = 'login_schema_heal_20261209' LIMIT 1");
$marker->execute();
$markerRow = $marker->get_result()->fetch_assoc();
$marker->close();
if (!$markerRow || (string)$markerRow['setting_value'] !== '1') {
    heal_fail('marker was not saved');
}

$role = $link->query("SELECT u.ID, u.ROLE, u.role_id, r.id AS expected_id
    FROM " . tn('TBL_USERS') . " u
    JOIN " . tn('TBL_ROLES') . " r ON r.role_name = u.ROLE
    WHERE u.role_id IS NULL OR u.role_id <> r.id");
$roleBad = $role ? $role->fetch_all(MYSQLI_ASSOC) : [['error' => $link->error]];
if ($roleBad !== []) {
    heal_fail('role_id still disagrees: ' . json_encode($roleBad));
}

$tokenLen = $link->query("SELECT CHARACTER_MAXIMUM_LENGTH AS len FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'api_tokens' AND COLUMN_NAME = 'token'");
$tokenLenRow = $tokenLen ? $tokenLen->fetch_assoc() : null;
if ((int)($tokenLenRow['len'] ?? 0) < 128) {
    heal_fail('api_tokens.token is shorter than VARCHAR(128)');
}

$activeShort = $link->query("SELECT COUNT(*) AS n FROM api_tokens WHERE is_active = 1 AND token LIKE 'sha256:%' AND CHAR_LENGTH(token) <> 71");
$activeShortRow = $activeShort ? $activeShort->fetch_assoc() : null;
if ((int)($activeShortRow['n'] ?? 1) !== 0) {
    heal_fail('truncated api tokens are still active');
}

$mobileIdx = $link->query("SELECT COUNT(*) AS n FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'leads_table' AND COLUMN_NAME = 'MOBILE'");
$mobileIdxRow = $mobileIdx ? $mobileIdx->fetch_assoc() : null;
if ((int)($mobileIdxRow['n'] ?? 0) < 1) {
    heal_fail('leads_table.MOBILE has no index');
}

$fk = $link->query("SELECT DELETE_RULE FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'activity_log' AND CONSTRAINT_NAME = 'activity_log_ibfk_1'");
$fkRow = $fk ? $fk->fetch_assoc() : null;
if (!$fkRow || $fkRow['DELETE_RULE'] !== 'RESTRICT') {
    heal_fail('activity_log user foreign key is not ON DELETE RESTRICT');
}

$dupes = [
    ['main_database', 'idx_mobile'],
    ['main_database', 'idx_user'],
    ['main_database_archive', 'idx_mobile'],
    ['main_database_archive', 'idx_user'],
    ['temporary_database', 'idx_cust_mobile'],
    ['temporary_database', 'idx_temp_mobile'],
    ['temporary_database', 'idx_dial_status'],
    ['users', 'idx_login_id'],
    ['api_tokens', 'idx_token'],
    ['call_logs', 'idx_user_id'],
    ['leads_table', 'idx_assigned_to'],
];
$dupeStmt = $link->prepare('SELECT COUNT(*) AS n FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ? AND NON_UNIQUE = 1');
foreach ($dupes as [$table, $index]) {
    $dupeStmt->bind_param('ss', $table, $index);
    $dupeStmt->execute();
    $dupeRow = $dupeStmt->get_result()->fetch_assoc();
    if ((int)($dupeRow['n'] ?? 1) !== 0) {
        heal_fail("duplicate index still present: {$table}.{$index}");
    }
}
$dupeStmt->close();

$web = file_get_contents(__DIR__ . '/../index.php');
$api = file_get_contents(__DIR__ . '/../api/v1/auth/index.php');
if (!str_contains($web, 'ensureLoginSchemaHeal($link)')) {
    heal_fail('index.php does not call ensureLoginSchemaHeal');
}
if (!str_contains($api, 'ensureLoginSchemaHeal($link)')) {
    heal_fail('api login does not call ensureLoginSchemaHeal');
}

$modeRes = $link->query('SELECT @@SESSION.sql_mode AS m');
$modeRow = $modeRes ? $modeRes->fetch_assoc() : null;
if (!str_contains((string)($modeRow['m'] ?? ''), 'STRICT_TRANS_TABLES')) {
    heal_fail('session sql_mode is missing STRICT_TRANS_TABLES');
}
$tenantSrc = file_get_contents(__DIR__ . '/../php_scripts/tenant.php');
if (!str_contains($tenantSrc, 'STRICT_TRANS_TABLES')) {
    heal_fail('getTenantConnection does not set STRICT_TRANS_TABLES');
}

echo "PASS login schema heal on {$dbName}\n";
