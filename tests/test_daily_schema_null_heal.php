<?php
ini_set('display_errors', '1');
error_reporting(E_ALL);

require_once __DIR__ . '/../php_scripts/config.php';
require_once __DIR__ . '/../php_scripts/schema_null_heal.php';

function daily_heal_fail(string $message): void {
    fwrite(STDERR, "FAIL: {$message}\n");
    exit(1);
}

function daily_heal_database(mysqli $link, string $dbName): void {
    if (!$link->select_db($dbName)) {
        daily_heal_fail('cannot select ' . $dbName . ': ' . $link->error);
    }
    $yesterday = date('Y-m-d', strtotime('-1 day'));
    if (!crmSaveSettingValue($link, 'schema_null_heal_day', $yesterday)) {
        daily_heal_fail($dbName . ' could not set yesterday marker');
    }
    if (!ensureDailySchemaNullHeal($link)) {
        daily_heal_fail($dbName . ' ensureDailySchemaNullHeal failed');
    }
    if (crmSettingValue($link, 'schema_null_heal_day') !== date('Y-m-d')) {
        daily_heal_fail($dbName . ' day marker was not saved');
    }
    if (!ensureDailySchemaNullHeal($link)) {
        daily_heal_fail($dbName . ' second daily heal failed');
    }

    $action = crmShowColumn($link, 'activity_log', 'ACTION_TYPE');
    if (!$action || stripos((string)$action['Type'], 'varchar') !== 0) {
        daily_heal_fail($dbName . ' ACTION_TYPE was not widened: ' . json_encode($action));
    }
    $stage = crmShowColumn($link, 'leads_table', 'lead_stage_new');
    if (!$stage || !str_contains(strtoupper((string)$stage['Type']), "'REWORK'")) {
        daily_heal_fail($dbName . ' lead_stage_new is missing REWORK: ' . json_encode($stage));
    }
    $mode = crmShowColumn($link, 'leads_table', 'login_mode');
    $modeType = strtoupper((string)($mode['Type'] ?? ''));
    if (!$mode || !str_contains($modeType, "'EXPRESS'") || !str_contains((string)$mode['Type'], "''")) {
        daily_heal_fail($dbName . ' login_mode enum is incomplete: ' . json_encode($mode));
    }
    $rework = crmShowColumn($link, 'leads_table', 'rework_stage');
    if (!$rework || strtoupper((string)$rework['Null']) !== 'YES') {
        daily_heal_fail($dbName . ' rework_stage is not nullable: ' . json_encode($rework));
    }

    $link->begin_transaction();
    $insert = $link->query("INSERT INTO activity_log (USER_ID, ACTION_TYPE, ACTION_DETAILS) VALUES (1, 'LEAD_ACCESS', 'daily schema heal probe')");
    if (!$insert) {
        $err = $link->error;
        $link->rollback();
        daily_heal_fail($dbName . ' LEAD_ACCESS insert failed: ' . $err);
    }
    $link->rollback();

    $leadRes = $link->query("SELECT lead_id, lead_stage_new FROM leads_table ORDER BY lead_id DESC LIMIT 1");
    $lead = $leadRes ? $leadRes->fetch_assoc() : null;
    if ($lead) {
        $leadId = (int)$lead['lead_id'];
        $link->begin_transaction();
        $updated = $link->query("UPDATE leads_table SET lead_stage_new = 'REWORK' WHERE lead_id = {$leadId}");
        if (!$updated) {
            $err = $link->error;
            $link->rollback();
            daily_heal_fail($dbName . ' REWORK update failed: ' . $err);
        }
        $link->rollback();
        $after = $link->query("SELECT lead_stage_new FROM leads_table WHERE lead_id = {$leadId}");
        $afterRow = $after ? $after->fetch_assoc() : null;
        if (!$afterRow || (string)$afterRow['lead_stage_new'] !== (string)$lead['lead_stage_new']) {
            daily_heal_fail($dbName . ' REWORK probe was not rolled back');
        }
    }
    echo "PASS daily schema null heal on {$dbName}\n";
}

$dbRes = $link->query('SELECT DATABASE() AS db_name');
$dbRow = $dbRes ? $dbRes->fetch_assoc() : null;
$current = (string)($dbRow['db_name'] ?? '');
if (!str_starts_with($current, 'callnow_')) {
    daily_heal_fail('refusing to heal database ' . $current);
}

$web = file_get_contents(__DIR__ . '/../index.php');
$api = file_get_contents(__DIR__ . '/../api/v1/auth/index.php');
if (!is_string($web) || !str_contains($web, 'ensureDailySchemaNullHeal($link)')) {
    daily_heal_fail('index.php does not call ensureDailySchemaNullHeal');
}
if (!is_string($api) || !str_contains($api, 'ensureDailySchemaNullHeal($link)')) {
    daily_heal_fail('api login does not call ensureDailySchemaNullHeal');
}

daily_heal_database($link, $current);
if ($link->select_db('callnow_incredit_v2')) {
    daily_heal_database($link, 'callnow_incredit_v2');
}
