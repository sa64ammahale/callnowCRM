<?php
ini_set('display_errors', '1');
error_reporting(E_ALL);

require_once __DIR__ . '/../php_scripts/config.php';
require_once __DIR__ . '/../php_scripts/lead_distribution_engine.php';

function perf_test_fail(string $message, ?mysqli $link = null): void
{
    if ($link) {
        @$link->rollback();
    }
    fwrite(STDERR, "FAIL: {$message}\n");
    exit(1);
}

function perf_test_assert(bool $condition, string $message, mysqli $link): void
{
    if (!$condition) {
        perf_test_fail($message, $link);
    }
}

$link->begin_transaction();

try {
    perf_test_assert(function_exists('batchLoadPhoneCallLogHistory'), 'batchLoadPhoneCallLogHistory() must exist', $link);
    perf_test_assert(function_exists('isPhoneEligibleFromHistory'), 'isPhoneEligibleFromHistory() must exist', $link);
    perf_test_assert(function_exists('batchCheckPhonesUnavailable'), 'batchCheckPhonesUnavailable() must exist', $link);

    $officerA = 999101;
    $officerB = 999102;
    $officerC = 999103;
    $prevMonthStart = strtotime(date('Y-m-01 00:00:00'));

    $insertTemp = static function (mysqli $link, string $phone, string $status, int $callCount, string $lastDialed): int {
        $sql = "INSERT INTO " . tn('TBL_TEMP') . " (CUST_NAME, CUST_MOBILE, CALL_DIALED_STATUS, CALL_COUNT, LAST_DIALED_DATE_TIME, TEMP_UPLOAD_DATETIME)
                VALUES ('Perf Test', ?, ?, ?, ?, NOW() - INTERVAL 100 DAY)";
        $stmt = $link->prepare($sql);
        if (!$stmt) {
            throw new RuntimeException('Prepare temp failed: ' . $link->error);
        }
        $stmt->bind_param('ssis', $phone, $status, $callCount, $lastDialed);
        $stmt->execute();
        $id = (int)$stmt->insert_id;
        $stmt->close();
        return $id;
    };

    $insertLogAt = static function (mysqli $link, int $recordId, string $source, int $userId, string $status, string $when, int $duration = 0): void {
        $sql = "INSERT INTO " . tn('TBL_CALL_LOGS') . " (record_id, client_contact_id, source, user_id, call_status, call_duration, total_duration, call_time, created_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)";
        $stmt = $link->prepare($sql);
        if (!$stmt) {
            throw new RuntimeException('Prepare logAt failed: ' . $link->error);
        }
        $stmt->bind_param('iisisiiss', $recordId, $recordId, $source, $userId, $status, $duration, $duration, $when, $when);
        $stmt->execute();
        $stmt->close();
    };

    $insertDnd = static function (mysqli $link, string $phone): void {
        $sql = "INSERT INTO " . tn('TBL_DND_REGISTRY') . " (phone_number) VALUES (?)";
        $stmt = $link->prepare($sql);
        if (!$stmt) {
            throw new RuntimeException('Prepare dnd failed: ' . $link->error);
        }
        $stmt->bind_param('s', $phone);
        $stmt->execute();
        $stmt->close();
    };

    $phones = [];
    $expectedEligibleForB = [];
    $expectedBlockedForB = [];
    $expectedUnavailableForB = [];

    for ($i = 1; $i <= 40; $i++) {
        $phone = '999770' . str_pad((string)$i, 4, '0', STR_PAD_LEFT);
        $phones[] = $phone;

        if ($i <= 10) {
            $when = date('Y-m-d H:i:s', time() - (20 + $i) * 3600);
            $id = $insertTemp($link, $phone, 'Ringing', 1, $when);
            $insertLogAt($link, $id, 'TEMP', $officerA, 'Ringing', $when, 0);
            $expectedEligibleForB[] = $phone;
        } elseif ($i <= 15) {
            $when = date('Y-m-d H:i:s', time() - 2 * 3600);
            $id = $insertTemp($link, $phone, 'Ringing', 1, $when);
            $insertLogAt($link, $id, 'TEMP', $officerA, 'Ringing', $when, 0);
            $expectedBlockedForB[] = $phone;
            $expectedUnavailableForB[] = $phone;
        } elseif ($i <= 20) {
            $when = date('Y-m-d H:i:s', time() - 13 * 3600);
            $id = $insertTemp($link, $phone, 'Ringing', 3, $when);
            $insertLogAt($link, $id, 'TEMP', $officerA, 'Ringing', date('Y-m-d H:i:s', time() - 13 * 3600), 0);
            $insertLogAt($link, $id, 'TEMP', $officerA, 'Busy', date('Y-m-d H:i:s', time() - 25 * 3600), 0);
            $insertLogAt($link, $id, 'TEMP', $officerA, 'Switch Off', date('Y-m-d H:i:s', time() - 37 * 3600), 0);
            $expectedBlockedForB[] = $phone;
        } elseif ($i <= 25) {
            $when = date('Y-m-d H:i:s', time() - 72 * 3600);
            $id = $insertTemp($link, $phone, 'Ringing', 3, $when);
            $insertLogAt($link, $id, 'TEMP', $officerA, 'Ringing', date('Y-m-01 09:00:00'), 0);
            $insertLogAt($link, $id, 'TEMP', $officerA, 'Busy', date('Y-m-02 09:00:00'), 0);
            $insertLogAt($link, $id, 'TEMP', $officerA, 'Not Reachable', date('Y-m-03 09:00:00'), 0);
            $expectedBlockedForB[] = $phone;
        } elseif ($i <= 30) {
            $when = date('Y-m-d H:i:s', $prevMonthStart - 3 * 86400);
            $id = $insertTemp($link, $phone, 'Ringing', 3, $when);
            $insertLogAt($link, $id, 'TEMP', $officerA, 'Ringing', date('Y-m-d H:i:s', $prevMonthStart - 5 * 86400), 0);
            $insertLogAt($link, $id, 'TEMP', $officerA, 'Ringing', date('Y-m-d H:i:s', $prevMonthStart - 4 * 86400), 0);
            $insertLogAt($link, $id, 'TEMP', $officerA, 'Not Reachable', date('Y-m-d H:i:s', $prevMonthStart - 3 * 86400), 0);
            $expectedEligibleForB[] = $phone;
        } elseif ($i <= 35) {
            $when = date('Y-m-d H:i:s', time() - 50 * 3600);
            $id = $insertTemp($link, $phone, 'Ringing', 6, $when);
            $insertLogAt($link, $id, 'TEMP', $officerA, 'Ringing', date('Y-m-d H:i:s', time() - 128 * 3600), 0);
            $insertLogAt($link, $id, 'TEMP', $officerA, 'Ringing', date('Y-m-d H:i:s', time() - 114 * 3600), 0);
            $insertLogAt($link, $id, 'TEMP', $officerA, 'Ringing', date('Y-m-d H:i:s', time() - 100 * 3600), 0);
            $insertLogAt($link, $id, 'TEMP', $officerC, 'Ringing', date('Y-m-d H:i:s', time() - 78 * 3600), 0);
            $insertLogAt($link, $id, 'TEMP', $officerC, 'Busy', date('Y-m-d H:i:s', time() - 64 * 3600), 0);
            $insertLogAt($link, $id, 'TEMP', $officerC, 'Switch Off', date('Y-m-d H:i:s', time() - 50 * 3600), 0);
            $expectedBlockedForB[] = $phone;
        } else {
            $when = date('Y-m-d H:i:s', time() - 24 * 3600);
            $id = $insertTemp($link, $phone, 'Ringing', 1, $when);
            $insertLogAt($link, $id, 'TEMP', $officerA, 'Ringing', $when, 0);
            $insertDnd($link, $phone);
            $expectedUnavailableForB[] = $phone;
        }
    }

    $t0 = microtime(true);
    $historyMap = batchLoadPhoneCallLogHistory($link, $phones, 90);
    $unavailableMap = batchCheckPhonesUnavailable($link, $phones, $officerB);
    $batchElapsedMs = (microtime(true) - $t0) * 1000;

    perf_test_assert(count($historyMap) === 40, 'batchLoadPhoneCallLogHistory must return entry for all 40 phones', $link);

    foreach ($expectedEligibleForB as $p) {
        perf_test_assert(isPhoneEligibleFromHistory($historyMap[$p], $officerB, 'P2'), "Phone $p must be eligible for Officer B", $link);
        perf_test_assert(empty($unavailableMap[$p]), "Phone $p must not be unavailable for Officer B", $link);
    }

    foreach ($expectedBlockedForB as $p) {
        perf_test_assert(!isPhoneEligibleFromHistory($historyMap[$p], $officerB, 'P2'), "Phone $p must be blocked for Officer B", $link);
    }

    foreach ($expectedUnavailableForB as $p) {
        perf_test_assert(!empty($unavailableMap[$p]), "Phone $p must be marked unavailable (12h or DND)", $link);
    }

    for ($i = 26; $i <= 30; $i++) {
        $p = '999770' . str_pad((string)$i, 4, '0', STR_PAD_LEFT);
        perf_test_assert(!isPhoneEligibleFromHistory($historyMap[$p], $officerA, 'P2'), "Prev-month phone $p must remain blocked for Officer A", $link);
        perf_test_assert(isPhoneEligibleFromHistory($historyMap[$p], $officerB, 'P2'), "Prev-month phone $p must be eligible for Officer B", $link);
    }

    $t1 = microtime(true);
    $p2Candidates = queryWaterfallP2($link, $officerB, 15, []);
    $wfElapsedMs = (microtime(true) - $t1) * 1000;

    perf_test_assert(count($p2Candidates) > 0, 'queryWaterfallP2 must return eligible candidates', $link);

    $blockedLookup = array_flip(array_merge($expectedBlockedForB, $expectedUnavailableForB));
    foreach ($p2Candidates as $cand) {
        $cp = $cand['phone_number_10'];
        perf_test_assert(!isset($blockedLookup[$cp]), "queryWaterfallP2 leaked blocked/unavailable phone $cp", $link);
    }

    perf_test_assert($batchElapsedMs < 2000, "Batched lookup too slow: {$batchElapsedMs}ms", $link);
    perf_test_assert($wfElapsedMs < 3000, "queryWaterfallP2 too slow: {$wfElapsedMs}ms", $link);

    $blockedDate = '2000-01-01 00:00:00';
    $staging = $link->prepare("INSERT INTO " . tn('TBL_TEMP') . "
        (CUST_NAME, CUST_MOBILE, CALL_DIALED_STATUS, CALL_COUNT, TEMP_UPLOAD_DATETIME)
        VALUES ('Perf Test', ?, 'Not Called', 0, ?)");
    $staging->bind_param('ss', $phone, $blockedDate);
    $invalidIds = [];
    for ($i = 0; $i < 51; $i++) {
        $phone = sprintf('555950%04d', $i);
        $staging->execute();
        $invalidIds[] = (int)$staging->insert_id;
    }
    $phone = '9997799401';
    $staging->execute();
    $eligibleId = (int)$staging->insert_id;
    $staging->close();

    $fresh = queryWaterfallP0($link, $officerB, 1, []);
    perf_test_assert(($fresh[0]['phone_number_10'] ?? '') === $phone, 'P0 must scan past its first page of invalid numbers', $link);

    $followup = $link->prepare("INSERT INTO lead_followups (client_contact_id, contact_source, user_id, followup_at)
        VALUES (?, 'TEMP', ?, ?)");
    $followup->bind_param('iis', $contactId, $officerB, $blockedDate);
    foreach (array_merge($invalidIds, [$eligibleId]) as $contactId) {
        $followup->execute();
    }
    $followup->close();

    $due = queryWaterfallP1($link, $officerB, 1, []);
    perf_test_assert(($due[0]['phone_number_10'] ?? '') === $phone, 'P1 must scan past its first page of invalid follow-ups', $link);

    $link->rollback();
    echo sprintf(
        "PASS: Batched retry eligibility and queryWaterfallP2 passed (40 candidates, batch=%.1fms, waterfall=%.1fms, returned=%d).\n",
        $batchElapsedMs,
        $wfElapsedMs,
        count($p2Candidates)
    );
} catch (Throwable $e) {
    perf_test_fail($e->getMessage(), $link);
}
