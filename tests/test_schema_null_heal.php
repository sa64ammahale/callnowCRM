<?php
ini_set('display_errors', '1');
error_reporting(E_ALL);

require_once __DIR__ . '/../php_scripts/config.php';

function schema_heal_fail(string $message): void {
    fwrite(STDERR, "FAIL: {$message}\n");
    exit(1);
}

if (!function_exists('logActivity')) {
    function logActivity($link, $userId, $actionType = null, $actionDetails = null, $affectedIds = null, $targetTable = null): void {
    }
}

require_once __DIR__ . '/../modules/leads/lead_common.php';

$dbRes = $link->query('SELECT DATABASE() AS db');
$dbRow = $dbRes ? $dbRes->fetch_assoc() : null;
$dbName = (string)($dbRow['db'] ?? '');
if (!str_starts_with($dbName, 'callnow_')) {
    schema_heal_fail('refusing to run on database ' . $dbName);
}

$probe = '_schema_null_heal_probe';
$link->query("DROP TABLE IF EXISTS `{$probe}`");
$created = $link->query(
    "CREATE TABLE `{$probe}` (
        `id` int(11) NOT NULL AUTO_INCREMENT,
        `rework_stage` ENUM('','INTERNAL','BANK') NOT NULL DEFAULT '',
        `note` varchar(20) NOT NULL DEFAULT 'keep',
        PRIMARY KEY (`id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
);
if (!$created) {
    schema_heal_fail('create probe: ' . $link->error);
}
if (!$link->query("INSERT INTO `{$probe}` (`note`) VALUES ('keep')")) {
    schema_heal_fail('insert probe: ' . $link->error);
}

$direct = $link->query("UPDATE `{$probe}` SET `rework_stage` = NULL WHERE `id` = 1");
if ($direct) {
    schema_heal_fail('NOT NULL column accepted NULL before heal');
}
$err = $link->error;
if (stripos($err, "cannot be null") === false) {
    schema_heal_fail('expected cannot be null, got: ' . $err);
}

$exec = crmExecPreparedHeal(
    $link,
    $probe,
    "UPDATE `{$probe}` SET `rework_stage` = NULL, `note` = ? WHERE `id` = ?",
    'si',
    ['kept', 1],
    ['rework_stage' => "ENUM('','INTERNAL','BANK') NULL DEFAULT NULL"]
);
if (!$exec['ok']) {
    schema_heal_fail('healed update failed: ' . $exec['error']);
}

$col = crmShowColumn($link, $probe, 'rework_stage');
if (!$col || strtoupper((string)$col['Null']) !== 'YES') {
    schema_heal_fail('rework_stage was not made nullable: ' . json_encode($col));
}
if (stripos((string)$col['Type'], "''") === false && stripos((string)$col['Type'], "','") === false) {
    if (!str_contains(strtolower((string)$col['Type']), "''")) {
        schema_heal_fail('enum member for blank was dropped: ' . $col['Type']);
    }
}
if (!str_contains(strtolower((string)$col['Type']), "''") && !preg_match("/enum\\(''/i", (string)$col['Type'])) {
    schema_heal_fail('blank enum member missing: ' . $col['Type']);
}

$row = $link->query("SELECT rework_stage, note FROM `{$probe}` WHERE id = 1")->fetch_assoc();
if (!$row || $row['rework_stage'] !== null || $row['note'] !== 'kept') {
    schema_heal_fail('probe row not updated: ' . json_encode($row));
}

if (crmHealColumnAllowsNull($link, $probe, 'id', 'INT NULL')) {
    schema_heal_fail('primary key was nullified');
}
$idCol = crmShowColumn($link, $probe, 'id');
if (!$idCol || strtoupper((string)$idCol['Null']) !== 'NO') {
    schema_heal_fail('primary key nullability changed');
}

$link->query("DROP TABLE IF EXISTS `{$probe}`");

if (!healLeadNullableColumns($link)) {
    schema_heal_fail('live lead nullable heal failed: ' . $link->error);
}
$live = crmShowColumn($link, tn('TBL_LEADS'), 'rework_stage');
if (!$live || strtoupper((string)$live['Null']) !== 'YES') {
    schema_heal_fail('live rework_stage is not nullable: ' . json_encode($live));
}

$before = $link->query("SELECT lead_id, lead_stage_new, login_case_status FROM " . tn('TBL_LEADS') . " WHERE lead_stage_new = 'NEW' ORDER BY lead_id DESC LIMIT 1");
$lead = $before ? $before->fetch_assoc() : null;
if ($lead) {
    $link->begin_transaction();
    $pushed = pushLeadToLoginQueue($link, (int)$lead['lead_id'], 1, 'Admin', 'schema heal probe');
    if (empty($pushed['ok'])) {
        $link->rollback();
        schema_heal_fail('pushLeadToLoginQueue failed: ' . json_encode($pushed));
    }
    $link->rollback();
    $after = $link->query("SELECT lead_stage_new, login_case_status FROM " . tn('TBL_LEADS') . " WHERE lead_id = " . (int)$lead['lead_id']);
    $afterRow = $after ? $after->fetch_assoc() : null;
    if (!$afterRow || (string)$afterRow['lead_stage_new'] !== (string)$lead['lead_stage_new'] || (string)($afterRow['login_case_status'] ?? '') !== (string)($lead['login_case_status'] ?? '')) {
        schema_heal_fail('push was not rolled back: ' . json_encode($afterRow));
    }
}

echo "PASS schema null heal on {$dbName}\n";
