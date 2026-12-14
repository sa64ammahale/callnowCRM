<?php
ini_set('display_errors', '1');
error_reporting(E_ALL);

require_once __DIR__ . '/../php_scripts/config.php';
require_once __DIR__ . '/../modules/leads/lead_common.php';

function lead_date_fail(string $message): void
{
    fwrite(STDERR, "FAIL: {$message}\n");
    exit(1);
}

$dateCases = [
    '14/12/2026' => '2026-12-14',
    '05/12/2026' => '2026-12-05',
    '01/12/2026' => '2026-12-01',
    '14-12-2026' => '2026-12-14',
    '14.12.2026' => '2026-12-14',
    '2026-12-14' => '2026-12-14',
    '2026-12-14 18:45:00' => '2026-12-14',
    '2026-12-14T18:45:00' => '2026-12-14',
    '' => null,
    '0000-00-00' => null,
    'not-a-date' => null,
];
foreach ($dateCases as $input => $expected) {
    $actual = normalizeLeadDate($input);
    if ($actual !== $expected) {
        lead_date_fail("normalizeLeadDate({$input}) expected " . var_export($expected, true) . " got " . var_export($actual, true));
    }
}

$followup = normalizeFollowupDate('14/12/2026 10:30');
if ($followup !== '2026-12-14 10:30:00') {
    lead_date_fail('normalizeFollowupDate day-first got ' . var_export($followup, true));
}
if (normalizeFollowupDate('14/12/2026 10:30 PM') !== '2026-12-14 22:30:00') {
    lead_date_fail('normalizeFollowupDate pm failed');
}

$custom = getLeadDateFilterConfig('custom', '14/12/2026', '14/12/2026', 'l');
if ($custom['from'] !== '2026-12-14' || $custom['to'] !== '2026-12-14') {
    lead_date_fail('custom range did not keep the Indian day: ' . json_encode($custom));
}
if (!str_contains($custom['sql'], "2026-12-14 00:00:00") || !str_contains($custom['sql'], "2026-12-14 23:59:59")) {
    lead_date_fail('custom range bounds: ' . $custom['sql']);
}

$expr = leadSheetDateExpression('p');
$link->query("SET SESSION sql_mode = ''");
$link->query('DROP TEMPORARY TABLE IF EXISTS lead_date_probe');
$created = $link->query(
    "CREATE TEMPORARY TABLE lead_date_probe (
        name varchar(40) NOT NULL,
        login_case_status varchar(20) NULL,
        pushed_to_login_at datetime NULL,
        login_date date NULL,
        created_at datetime NULL,
        updated_at datetime NULL
    )"
);
if (!$created) {
    lead_date_fail('probe table: ' . $link->error);
}
$link->query(
    "INSERT INTO lead_date_probe (name, login_case_status, pushed_to_login_at, login_date, created_at, updated_at) VALUES
    ('new today', NULL, NULL, NULL, '2026-12-14 11:00:00', '2026-12-14 11:00:00'),
    ('copy old login', 'LOGIN', '2026-12-14 11:05:00', '2026-06-01', '2026-12-14 11:05:00', '2026-12-14 11:05:00'),
    ('queue today', 'LOGIN_QUEUE', '2026-12-14 11:10:00', '2026-06-01', '2026-11-02 09:00:00', '2026-12-14 11:10:00'),
    ('zero login', 'LOGIN', NULL, '0000-00-00', '2026-12-14 11:20:00', '2026-12-14 11:20:00'),
    ('old lead', NULL, NULL, NULL, '2026-06-01 09:00:00', '2026-06-01 09:00:00'),
    ('login this month old create', 'LOGIN', NULL, '2026-12-10', '2026-11-02 09:00:00', '2026-12-10 09:00:00'),
    ('queue last month', 'LOGIN_QUEUE', '2026-11-20 10:00:00', '2026-12-14', '2026-11-02 09:00:00', '2026-12-14 11:10:00')"
);

$visibleSql = "SELECT name FROM lead_date_probe p WHERE {$expr} >= '2026-12-01 00:00:00' AND {$expr} <= '2026-12-31 23:59:59' ORDER BY name";
$visibleRes = $link->query($visibleSql);
if (!$visibleRes) {
    lead_date_fail('visible query: ' . $link->error . ' SQL ' . $visibleSql);
}
$visible = [];
while ($row = $visibleRes->fetch_assoc()) {
    $visible[] = $row['name'];
}
$expectedVisible = [
    'copy old login',
    'login this month old create',
    'new today',
    'queue today',
    'zero login',
];
sort($visible);
if ($visible !== $expectedVisible) {
    lead_date_fail('this month visibility expected ' . json_encode($expectedVisible) . ' got ' . json_encode($visible));
}

$sheetDateRes = $link->query("SELECT DATE({$expr}) AS sheet_date FROM lead_date_probe p WHERE name = 'copy old login'");
$sheetDateRow = $sheetDateRes ? $sheetDateRes->fetch_assoc() : null;
if (($sheetDateRow['sheet_date'] ?? '') !== '2026-12-14') {
    lead_date_fail('copied lead sheet date expected 2026-12-14 got ' . json_encode($sheetDateRow));
}

$placement = [
    '' => 'sales',
    'REWORK' => 'sales',
    'LOGIN_QUEUE' => 'login',
    'LOGIN' => 'login',
    'HOLD' => 'login',
    'PENDING' => 'login',
    'BANK_UNDERWRITING' => 'login',
    'SANCTIONED' => 'login',
    'DISBURSED' => 'login',
    'REJECT' => 'login',
    'INTERNAL_UNDERWRITING' => 'login',
];
if (leadSheetSide(null) !== 'sales') {
    lead_date_fail('blank case status must stay on the sales sheet');
}
foreach ($placement as $status => $side) {
    if (leadSheetSide($status) !== $side) {
        lead_date_fail("status {$status} landed on " . leadSheetSide($status) . " expected {$side}");
    }
}
if (!str_contains(leadSalesSheetCaseSql('l'), "'REWORK'") || !str_contains(leadLoginSheetCaseSql('l'), "<> 'REWORK'")) {
    lead_date_fail('sheet SQL no longer keeps rework on sales and every other case on login');
}

echo "OK\n";
