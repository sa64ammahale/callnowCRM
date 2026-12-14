<?php
ini_set('display_errors', '1');
error_reporting(E_ALL);

require_once __DIR__ . '/../php_scripts/config.php';
require_once __DIR__ . '/../php_scripts/feature_schema_heal.php';

function feature_heal_fail(string $message): void
{
    fwrite(STDERR, "FAIL: {$message}\n");
    exit(1);
}

$dbRes = $link->query('SELECT DATABASE() AS db');
$dbRow = $dbRes ? $dbRes->fetch_assoc() : null;
$dbName = (string)($dbRow['db'] ?? '');
if (!str_starts_with($dbName, 'callnow_')) {
    feature_heal_fail('refusing to heal database ' . $dbName);
}

$markerKey = 'feature_schema_heal_20261214';
$clear = $link->prepare('DELETE FROM ' . tn('TBL_APP_SETTINGS') . ' WHERE setting_key = ?');
$clear->bind_param('s', $markerKey);
$clear->execute();
$clear->close();

if (!ensureFeatureSchemaHeal($link)) {
    feature_heal_fail('ensureFeatureSchemaHeal returned false: ' . $link->error);
}
if (!ensureFeatureSchemaHeal($link)) {
    feature_heal_fail('second call returned false');
}
if (!featureSchemaReady($link)) {
    feature_heal_fail('schema objects are missing after heal');
}

$marker = $link->prepare('SELECT setting_value FROM ' . tn('TBL_APP_SETTINGS') . ' WHERE setting_key = ? LIMIT 1');
$marker->bind_param('s', $markerKey);
$marker->execute();
$markerRow = $marker->get_result()->fetch_assoc();
$marker->close();
if (!$markerRow || (string)$markerRow['setting_value'] !== '1') {
    feature_heal_fail('marker was not saved');
}

echo "OK\n";
