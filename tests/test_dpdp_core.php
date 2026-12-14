<?php
ini_set('display_errors', '1');
error_reporting(E_ALL);

require_once __DIR__ . '/../php_scripts/config.php';
require_once __DIR__ . '/../php_scripts/data_protection.php';

function dpdp_fail(string $message): void
{
    fwrite(STDERR, "FAIL: {$message}\n");
    exit(1);
}

if (!function_exists('logActivity')) {
    function logActivity($link, $userId, $actionType = null, $actionDetails = null, $affectedIds = null, $targetTable = null): void
    {
    }
}

ensureDataProtectionSchema($link);
$mobile = '9000012345';
$link->query("DELETE FROM " . tn('TBL_MAIN') . " WHERE MAINDATABASE_MOBILE = '{$mobile}'");
$link->query("DELETE FROM " . tn('TBL_DND_REGISTRY') . " WHERE phone_number = '{$mobile}'");
$link->query("DELETE FROM data_principal_requests WHERE mobile = '{$mobile}'");
$link->query("DELETE FROM data_consents WHERE mobile = '{$mobile}'");

$refused = dpdpRecordConsent($link, false, 'MANUAL_ADD', 'test', 1, 1, $mobile);
if (!empty($refused['ok'])) {
    dpdp_fail('consent was recorded without agreement');
}

$link->begin_transaction();
$agreed = dpdpRecordConsent($link, true, 'MANUAL_ADD', 'test', 1, 1, $mobile);
if (empty($agreed['ok']) || (int)$agreed['id'] <= 0) {
    dpdp_fail('consent was not recorded: ' . json_encode($agreed));
}

$name = 'DPDP Probe';
$company = 'Probe Co';
$ins = $link->prepare('INSERT INTO ' . tn('TBL_MAIN') . ' (MAINDATABASE_NAME, MAINDATABASE_MOBILE, MAINDATABASE_COMPANY) VALUES (?, ?, ?)');
if (!$ins) {
    dpdp_fail('main insert prepare: ' . $link->error);
}
$ins->bind_param('sss', $name, $mobile, $company);
if (!$ins->execute()) {
    dpdp_fail('main insert: ' . $ins->error);
}
$ins->close();

$access = dpdpFulfillRequest($link, 'ACCESS', $mobile, 1, 'probe');
$heldName = $access['result']['held']['main'][0]['name'] ?? '';
if (empty($access['ok']) || $heldName !== 'DPDP Probe') {
    dpdp_fail('access did not find the seeded name: ' . json_encode($access));
}

$correction = dpdpFulfillRequest($link, 'CORRECTION', $mobile, 1, 'probe', 'Corrected Name', 'Corrected Co');
$corrected = $correction['result']['corrected']['main'][0]['name'] ?? '';
if (empty($correction['ok']) || $corrected !== 'Corrected Name') {
    dpdp_fail('correction did not change the name: ' . json_encode($correction));
}

$erasure = dpdpFulfillRequest($link, 'ERASURE', $mobile, 1, 'probe');
$after = dpdpFindPersonalData($link, $mobile);
$erasedName = $after['main'][0]['name'] ?? 'missing';
$dnd = $link->prepare('SELECT id FROM ' . tn('TBL_DND_REGISTRY') . ' WHERE phone_number = ? LIMIT 1');
$dnd->bind_param('s', $mobile);
$dnd->execute();
$dndRow = $dnd->get_result()->fetch_assoc();
$dnd->close();
if (empty($erasure['ok']) || $erasedName !== '' || !$dndRow) {
    dpdp_fail('erasure did not blank the name and register DND: ' . json_encode($after));
}

$link->rollback();
$link->query("DELETE FROM " . tn('TBL_DND_REGISTRY') . " WHERE phone_number = '{$mobile}'");
$link->query("DELETE FROM data_principal_requests WHERE mobile = '{$mobile}'");
$link->query("DELETE FROM data_consents WHERE mobile = '{$mobile}'");
$link->query("DELETE FROM " . tn('TBL_MAIN') . " WHERE MAINDATABASE_MOBILE = '{$mobile}'");

echo "OK\n";
