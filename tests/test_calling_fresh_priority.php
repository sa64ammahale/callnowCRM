<?php
if (PHP_SAPI !== 'cli' || !preg_match('/^callnow_audit_calling_[a-f0-9]+$/D', (string)getenv('DB_NAME'))) {
    throw new RuntimeException('Run against a fresh, isolated calling audit database.');
}
require __DIR__ . '/../php_scripts/lead_distribution_engine.php';
require __DIR__ . '/../php_scripts/notification_service.php';

if ($link->query('SELECT 1 FROM main_database LIMIT 1')->num_rows || $link->query('SELECT 1 FROM temporary_database LIMIT 1')->num_rows) {
    throw new RuntimeException('Calling fixtures need empty contact tables.');
}

function expectCalling(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

function claimCalling(mysqli $db, int $caller, string $key, int $limit = 15): array
{
    $batch = claimLeadBatch($db, $caller, 'calling-audit', 'device', 1, $key, $limit);
    expectCalling(!empty($batch['success']), 'Unable to claim fixture batch.');
    return $batch['leads'];
}

function dialCalling(mysqli $db, int $caller, array $lead): array
{
    return startCallLock($db, $caller, $lead['reservation_token'], (int)$lead['lead_id'], $lead['source'], 'device', 1);
}

function callingNoticeCount(mysqli $db): int
{
    return (int)$db->query("SELECT COUNT(*) FROM crm_notifications WHERE category = 'calling_inventory'")->fetch_row()[0];
}

$link->query("INSERT INTO users (ID, NAME, MOBILE, LOGIN_ID, PASSWORD, ROLE) VALUES
    (2, 'Manager', '8000000002', 'manager', 'fixture', 'Manager'),
    (3, 'Admin', '8000000003', 'admin', 'fixture', 'Admin'),
    (4, 'Officer', '8000000004', 'officer', 'fixture', 'Officer'),
    (5, 'Other Officer', '8000000005', 'officer2', 'fixture', 'Officer'),
    (6, 'Inactive Manager', '8000000006', 'inactive_manager', 'fixture', 'Manager')");
$link->query("UPDATE users SET STATUS = 'Inactive' WHERE ID = 6");

$link->query("INSERT INTO temporary_database (ID, CUST_MOBILE, CALL_DIALED_STATUS) VALUES
    (101, '8000000101', 'Not Called'), (102, '8000000101', 'Not Called'), (103, '8000000102', 'Not Called')");
$link->query("INSERT INTO main_database (ID, MAINDATABASE_MOBILE, MAINDATABASE_CALL_DIALED_STATUS, LAST_DIALED_DATE_TIME, CALL_COUNT) VALUES
    (201, '8000000101', 'Not Called', NULL, 0),
    (202, '8000000202', 'Not Called', NULL, 0),
    (203, '8000000203', 'Ringing', NOW() - INTERVAL 3 DAY, 1),
    (204, '8000000204', 'Callback / Busy', NOW() - INTERVAL 5 MINUTE, 3),
    (205, '8000000205', 'Not Called', NULL, 0)");
$link->query("UPDATE temporary_database SET CALL_DIALED_STATUS = 'Busy', LAST_DIALED_DATE_TIME = NOW() - INTERVAL 1 DAY WHERE ID = 103");
$link->query("INSERT INTO dnd_registry (phone_number) VALUES ('8000000205')");
$link->query("INSERT INTO lead_followups (id, client_contact_id, contact_source, user_id, followup_at, status) VALUES
    (301, 204, 'MAIN', 4, NOW() - INTERVAL 1 MINUTE, 'OPEN')");
$link->query("INSERT INTO call_logs (id, record_id, source, user_id, call_status, dial_time) VALUES
    (401, 204, 'MAIN', 4, 'Busy', NOW() - INTERVAL 5 MINUTE),
    (402, 204, 'MAIN', 5, 'Busy', NOW() - INTERVAL 6 DAY),
    (403, 204, 'MAIN', 5, 'Ringing', NOW() - INTERVAL 8 DAY),
    (404, 103, 'TEMP', 4, 'Busy', NOW() - INTERVAL 1 DAY)");

$first = claimCalling($link, 4, 'initial');
expectCalling(array_column($first, 'priority') === ['P1', 'P0', 'P0'], 'Expected a promised callback, then a short fresh batch.');
expectCalling(array_column($first, 'source') === ['MAIN', 'TEMP', 'MAIN'], 'Temporary fresh data should precede Main.');
expectCalling(claimCalling($link, 5, 'held-fresh') === [], 'Fresh numbers in another active batch must keep retries on hold.');
expectCalling(!callingRetryAllowed($link, '8000000102', 4), 'A legacy call log within 48 hours must block the same caller.');
expectCalling(callingRetryAllowed($link, '8000000102', 5), 'A different caller may retry below the 30-day cap.');

expectCalling(!empty(dialCalling($link, 4, $first[0])['success']), 'The promised callback must still dial above the ordinary cap.');
$callbackReservation = (int)$link->query("SELECT id FROM lead_reservations WHERE followup_id = 301")->fetch_row()[0];
$link->query("INSERT INTO call_logs (id, record_id, source, user_id, call_status, dial_time) VALUES
    (405, 204, 'MAIN', 4, 'Ringing', NOW())");
completeCallingReservation($link, $callbackReservation, 4, 405, 'callback-fixture');
expectCalling($link->query('SELECT status FROM lead_followups WHERE id = 301')->fetch_row()[0] === 'DONE', 'The saved result should complete the scheduled callback.');

expectCalling(!empty(dialCalling($link, 4, $first[1])['success']), 'Fresh Temporary call failed.');
expectCalling(callingNoticeCount($link) === 0, 'Remaining fresh Main data must prevent the alert.');
expectCalling(!callingHasUnusedNumbers($link, '8000000101'), 'Dialing one record must consume all fresh copies of its phone.');
expectCalling(!empty(dialCalling($link, 4, $first[2])['success']), 'Fresh Main call failed.');
expectCalling(callingNoticeCount($link) === 3, 'Expected one alert each for the three active leadership roles.');
expectCalling(!empty(dialCalling($link, 4, $first[2])['success']) && callingNoticeCount($link) === 3, 'An idempotent dial start must not create another alert.');

$retries = claimCalling($link, 5, 'now-retry');
expectCalling(in_array(203, array_map('intval', array_column($retries, 'lead_id')), true), 'Eligible retry should be offered after the last fresh dial.');
expectCalling(!in_array(204, array_map('intval', array_column($retries, 'lead_id')), true), 'Promised attempts must count against later ordinary retries.');

$link->query("INSERT INTO temporary_database (ID, CUST_MOBILE, CALL_DIALED_STATUS) VALUES (106, '8000000106', 'Not Called')");
expectCalling((dialCalling($link, 5, $retries[0])['error'] ?? '') === 'CALL_NO_LONGER_ELIGIBLE', 'Fresh stock must stop already reserved ordinary retries.');
$restocked = claimCalling($link, 5, 'restocked');
expectCalling(array_column($restocked, 'priority') === ['P0'], 'A restocked pool must return to fresh numbers.');
expectCalling(!empty(dialCalling($link, 5, $restocked[0])['success']) && callingNoticeCount($link) === 6, 'The last dial after restocking must send a new alert.');

$link->query("INSERT INTO temporary_database (ID, CUST_MOBILE, CALL_DIALED_STATUS, LAST_DIALED_DATE_TIME, CALL_COUNT) VALUES
    (110, '8000000210', 'Busy', NOW() - INTERVAL 2 DAY, 1)");
$link->query("INSERT INTO main_database (ID, MAINDATABASE_MOBILE, MAINDATABASE_CALL_DIALED_STATUS, LAST_DIALED_DATE_TIME, CALL_COUNT) VALUES
    (210, '8000000210', 'Ringing', NOW() - INTERVAL 4 DAY, 1)");
$link->query("INSERT INTO call_logs (id, record_id, source, user_id, call_status, dial_time) VALUES
    (410, 110, 'TEMP', 4, 'Busy', NOW() - INTERVAL 2 DAY),
    (411, 210, 'MAIN', 5, 'Busy', NOW() - INTERVAL 4 DAY),
    (412, 210, 'MAIN', 5, 'Ringing', NOW() - INTERVAL 31 DAY)");
expectCalling(callingRetryAllowed($link, '8000000210', 4), 'An attempt more than 30 days old should not count.');
$link->query("INSERT INTO lead_reservations
    (batch_id, batch_uuid, reservation_token, telecaller_id, device_id, source, lead_id, phone_number_10,
     priority_tier, state, reserved_at, expires_at, dialing_started_at, call_log_id)
    VALUES (700, 'fixture', 'linked-dial', 5, 'fixture', 'MAIN', 210, '8000000210', 'P2', 'COMPLETED',
        NOW() - INTERVAL 4 DAY, NOW() - INTERVAL 4 DAY, NOW() - INTERVAL 4 DAY, 411)");
expectCalling(callingRetryAllowed($link, '8000000210', 5), 'One dial with both a reservation and a saved call log counts once.');
$link->query("INSERT INTO lead_reservations
    (batch_id, batch_uuid, reservation_token, telecaller_id, device_id, source, lead_id, phone_number_10,
     priority_tier, state, reserved_at, expires_at, dialing_started_at)
    VALUES (700, 'fixture', 'unsaved-dial', 5, 'fixture', 'MAIN', 210, '8000000210', 'P2', 'RELEASED',
        NOW() - INTERVAL 5 DAY, NOW() - INTERVAL 5 DAY, NOW() - INTERVAL 5 DAY)");
expectCalling(!callingRetryAllowed($link, '8000000210', 4), 'A third attempt across duplicate rows and callers must block another ordinary retry.');
echo "Calling priority, cooldown, shared attempt limit, callback and notification checks passed.\n";
