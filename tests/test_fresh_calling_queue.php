<?php

if (PHP_SAPI !== 'cli' || !str_starts_with((string)getenv('DB_NAME'), 'callnow_audit_')) {
    exit(1);
}

require_once __DIR__ . '/../php_scripts/lead_distribution_engine.php';

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
ensureLeadEngineSchema($link);
$link->begin_transaction();

try {
    $expect = static function (bool $condition, string $message): void {
        if (!$condition) {
            throw new RuntimeException($message);
        }
    };
    $company = 'fresh-queue-test';
    $caller = 999201;
    $allocate = static fn (string $requestId, int $userId = 999201): array =>
        allocateLeadBatch($link, $userId, $company, 'test-device', 1, $requestId, 1, false, false);

    $link->query("INSERT INTO main_database (MAINDATABASE_MOBILE, MAINDATABASE_CALL_DIALED_STATUS, CALL_COUNT,
        MAINDATABASE_CALL_DIAL_TIME, LAST_DIALED_DATE_TIME, MAINDATABASE_UPLOAD_DATETIME)
        VALUES ('9999510001', 'Ringing', 1, NOW() - INTERVAL 20 HOUR, NOW() - INTERVAL 20 HOUR, '2000-01-01')");
    $retry = $allocate('retry');
    $expect(array_column($retry['leads'], 'priority_tier') === ['P2'], 'Expected only a retry before there are fresh records');

    $emptyFresh = $allocate('no-fresh');
    $expect($emptyFresh['batch_uuid'] === $retry['batch_uuid'], 'An existing retry batch is reusable when fresh stock is empty');

    $link->query("INSERT INTO main_database (MAINDATABASE_MOBILE, MAINDATABASE_CALL_DIALED_STATUS, CALL_COUNT,
        MAINDATABASE_CALL_DIAL_TIME, MAINDATABASE_UPLOAD_DATETIME) VALUES
        ('9999510002', 'Pending', NULL, NOW() - INTERVAL 5 DAY, '2000-01-01'),
        ('9999510003', 'Not Called', NULL, NULL, '2000-01-01'),
        ('9999510004', 'Pending', NULL, NULL, '2000-01-01'),
        ('9999510005', 'Not Called', NULL, NULL, '2000-01-01'),
        ('9999510006', 'Pending', NULL, NULL, '2000-01-02'),
        ('9999510007', 'Not Called', 1, NULL, '2000-01-01')");
    $link->query("INSERT INTO call_logs (record_id, source, user_id, call_status, call_time)
        SELECT ID, 'MAIN', 999202, 'Ringing', NOW() - INTERVAL 5 DAY
        FROM main_database WHERE MAINDATABASE_MOBILE = '9999510003'");
    $link->query("INSERT INTO dnd_registry (phone_number) VALUES ('9999510004')");
    $link->query("INSERT INTO lead_followups (client_contact_id, contact_source, user_id, followup_at)
        SELECT ID, 'MAIN', 999202, NOW() + INTERVAL 5 DAY
        FROM main_database WHERE MAINDATABASE_MOBILE = '9999510005'");
    $link->query("INSERT INTO temporary_database (CUST_MOBILE, CALL_DIALED_STATUS)
        VALUES ('+91 9999510006', 'Not Called')");

    $replay = $allocate('retry');
    $expect(
        $replay['batch_uuid'] === $retry['batch_uuid']
        && array_column($replay['leads'], 'reservation_token') === array_column($retry['leads'], 'reservation_token'),
        'Replaying the same request must keep the original tokens'
    );

    $fresh = $allocate('fresh');
    $expect($fresh['batch_uuid'] !== $retry['batch_uuid'], 'A new claim can move past an existing retry-only batch');
    $expect(array_column($fresh['leads'], 'priority_tier') === ['P0'], 'Fresh contacts must precede retries');
    $expect(array_column($fresh['leads'], 'source') === ['TEMP'], 'Temporary fresh contacts must precede Main');
    $expect(array_column($fresh['leads'], 'phone_number_10') === ['9999510006'], 'Expected the eligible normalized phone');
    $expect(queryWaterfallP0($link, 999202, 15, []) === [], 'Called, blocked, reserved and duplicate numbers must stay out of P0');

    $link->query("INSERT INTO main_database (MAINDATABASE_MOBILE, MAINDATABASE_CALL_DIALED_STATUS, CALL_COUNT)
        VALUES ('9999510008', 'Pending', NULL)");
    $main = $allocate('main', 999202);
    $expect(array_column($main['leads'], 'source') === ['MAIN'], 'Main supplies fresh leads when Temporary has none');
    $expect(array_column($main['leads'], 'phone_number_10') === ['9999510008'], 'A missing call count can represent an untouched contact');
    $expect($allocate('resume')['batch_uuid'] === $fresh['batch_uuid'], 'An existing fresh batch must resume');

    $retryLead = $retry['leads'][0];
    $locked = startCallLock($link, $caller, $retryLead['reservation_token'], $retryLead['lead_id'], 'MAIN', 'test-device', 1);
    $expect(($locked['state'] ?? '') === 'DIALING', 'Switching to fresh must preserve the old retry reservation');

    $link->query("UPDATE lead_batches SET status = 'COMPLETED' WHERE claim_request_id = 'fresh' AND company_code = 'fresh-queue-test'");
    $link->query("INSERT INTO main_database (MAINDATABASE_MOBILE) VALUES ('9999510009')");
    $expect($allocate('dialing')['batch_uuid'] === $retry['batch_uuid'], 'An in-progress retry must resume even when fresh work is available');

    echo "PASS: Fresh priority, legacy metadata, exclusion checks, replay and active call continuity.\n";
} finally {
    $link->rollback();
}
