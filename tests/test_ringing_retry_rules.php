<?php
ini_set('display_errors', '1');
error_reporting(E_ALL);

require_once __DIR__ . '/../php_scripts/config.php';
require_once __DIR__ . '/../php_scripts/lead_distribution_engine.php';

function retry_test_fail(string $message, ?mysqli $link = null): void
{
    if ($link) {
        @$link->rollback();
    }
    fwrite(STDERR, "FAIL: {$message}\n");
    exit(1);
}

function retry_test_assert(bool $condition, string $message, mysqli $link): void
{
    if (!$condition) {
        retry_test_fail($message, $link);
    }
}

$link->begin_transaction();

try {
    $officerA = 999001;
    $officerB = 999002;
    $officerC = 999003;

    $insertTemp = static function (mysqli $link, string $phone, string $status = 'Ringing', int $callCount = 1, ?string $lastDialed = null): int {
        $sql = "INSERT INTO " . tn('TBL_TEMP') . " (CUST_NAME, CUST_MOBILE, CALL_DIALED_STATUS, CALL_COUNT, LAST_DIALED_DATE_TIME, TEMP_UPLOAD_DATETIME)
                VALUES ('Retry Test', ?, ?, ?, ?, NOW())";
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

    $insertMain = static function (mysqli $link, string $phone, string $status = 'Ringing', int $callCount = 1, ?string $lastDialed = null): int {
        $sql = "INSERT INTO " . tn('TBL_MAIN') . " (MAINDATABASE_NAME, MAINDATABASE_MOBILE, MAINDATABASE_CALL_DIALED_STATUS, CALL_COUNT, LAST_DIALED_DATE_TIME, MAINDATABASE_UPLOAD_DATETIME)
                VALUES ('Retry Test Main', ?, ?, ?, ?, NOW())";
        $stmt = $link->prepare($sql);
        if (!$stmt) {
            throw new RuntimeException('Prepare main failed: ' . $link->error);
        }
        $stmt->bind_param('ssis', $phone, $status, $callCount, $lastDialed);
        $stmt->execute();
        $id = (int)$stmt->insert_id;
        $stmt->close();
        return $id;
    };

    $insertLog = static function (mysqli $link, int $recordId, string $source, int $userId, string $status, int $hoursAgo, int $duration = 0): void {
        $sql = "INSERT INTO " . tn('TBL_CALL_LOGS') . " (record_id, client_contact_id, source, user_id, call_status, call_duration, total_duration, call_time, created_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, NOW() - INTERVAL ? HOUR, NOW() - INTERVAL ? HOUR)";
        $stmt = $link->prepare($sql);
        if (!$stmt) {
            throw new RuntimeException('Prepare log failed: ' . $link->error);
        }
        $stmt->bind_param('iisisiiii', $recordId, $recordId, $source, $userId, $status, $duration, $duration, $hoursAgo, $hoursAgo);
        $stmt->execute();
        $stmt->close();
    };

    $p1 = '9998800001';
    $id1 = $insertTemp($link, $p1, 'Ringing', 1, date('Y-m-d H:i:s', time() - 3600));
    $insertLog($link, $id1, 'TEMP', $officerA, 'Ringing', 1, 0);
    retry_test_assert(!isPhoneEligibleForRetry($link, $p1, $officerA, 'P2'), '1h ago must be blocked by 12h gap for same officer', $link);
    retry_test_assert(!isPhoneEligibleForRetry($link, $p1, $officerB, 'P2'), '1h ago must be blocked by 12h gap for other officer', $link);
    retry_test_assert(!isPhoneEligibleForRetry($link, $p1, $officerB, 'P3'), '1h ago must be blocked by 12h gap in P3', $link);

    $p2 = '9998800002';
    $id2 = $insertTemp($link, $p2, 'Ringing', 3, date('Y-m-d H:i:s', time() - 13 * 3600));
    $insertLog($link, $id2, 'TEMP', $officerA, 'Ringing', 13, 0);
    $insertLog($link, $id2, 'TEMP', $officerA, 'Busy', 26, 0);
    $insertLog($link, $id2, 'TEMP', $officerA, 'Switch Off', 39, 0);
    retry_test_assert(!isPhoneEligibleForRetry($link, $p2, $officerA, 'P2'), '3 unanswered in 48h must be blocked for Officer A', $link);
    retry_test_assert(!isPhoneEligibleForRetry($link, $p2, $officerB, 'P2'), '3 unanswered in 48h must be blocked for Officer B too', $link);

    $p3 = '9998800003';
    $id3 = $insertTemp($link, $p3, 'Ringing', 3, date('Y-m-d H:i:s', time() - 50 * 3600));
    $prevMonthStart = strtotime(date('Y-m-01 00:00:00'));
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
    $insertLogAt($link, $id3, 'TEMP', $officerA, 'Ringing', date('Y-m-d H:i:s', $prevMonthStart - 5 * 86400), 0);
    $insertLogAt($link, $id3, 'TEMP', $officerA, 'Ringing', date('Y-m-d H:i:s', $prevMonthStart - 4 * 86400), 0);
    $insertLogAt($link, $id3, 'TEMP', $officerA, 'Not Reachable', date('Y-m-d H:i:s', $prevMonthStart - 3 * 86400), 0);
    retry_test_assert(!isPhoneEligibleForRetry($link, $p3, $officerA, 'P2'), 'Prev-month 3 unanswered: Officer A must remain excluded', $link);
    retry_test_assert(isPhoneEligibleForRetry($link, $p3, $officerB, 'P2'), 'Prev-month 3 unanswered >48h ago: Officer B must be eligible in new month', $link);

    $p3m = '9998800009';
    $id3m = $insertTemp($link, $p3m, 'Ringing', 3, date('Y-m-d H:i:s', time() - 72 * 3600));
    $insertLogAt($link, $id3m, 'TEMP', $officerA, 'Ringing', date('Y-m-01 09:00:00'), 0);
    $insertLogAt($link, $id3m, 'TEMP', $officerA, 'Busy', date('Y-m-02 09:00:00'), 0);
    $insertLogAt($link, $id3m, 'TEMP', $officerA, 'Switch Off', date('Y-m-03 09:00:00'), 0);
    retry_test_assert(!isPhoneEligibleForRetry($link, $p3m, $officerB, 'P2'), '3 unanswered in current calendar month must block Officer B in P2', $link);
    retry_test_assert(!isPhoneEligibleForRetry($link, $p3m, $officerB, 'P3'), '3 unanswered in current calendar month must block Officer B in P3 too', $link);
    retry_test_assert(isPhoneEligibleForRetry($link, $p3m, $officerA, 'P1'), 'P1 must stay exempt from current-month cap', $link);

    $p4 = '9998800004';
    $id4 = $insertTemp($link, $p4, 'Ringing', 6, date('Y-m-d H:i:s', time() - 50 * 3600));
    $insertLog($link, $id4, 'TEMP', $officerA, 'Ringing', 100, 0);
    $insertLog($link, $id4, 'TEMP', $officerA, 'Ringing', 114, 0);
    $insertLog($link, $id4, 'TEMP', $officerA, 'Ringing', 128, 0);
    $insertLog($link, $id4, 'TEMP', $officerB, 'Ringing', 50, 0);
    $insertLog($link, $id4, 'TEMP', $officerB, 'Busy', 64, 0);
    $insertLog($link, $id4, 'TEMP', $officerB, 'Switch Off', 78, 0);
    retry_test_assert(!isPhoneEligibleForRetry($link, $p4, $officerA, 'P2'), '6 unanswered must block Officer A in P2', $link);
    retry_test_assert(!isPhoneEligibleForRetry($link, $p4, $officerB, 'P2'), '6 unanswered must block Officer B in P2', $link);
    retry_test_assert(!isPhoneEligibleForRetry($link, $p4, $officerC, 'P2'), '6 unanswered must block Officer C in P2', $link);

    $p5 = '9998800005';
    $id5 = $insertTemp($link, $p5, 'Call Later', 1, date('Y-m-d H:i:s', time() - 5 * 3600));
    $insertLog($link, $id5, 'TEMP', $officerA, 'Call Later', 5, 0);
    retry_test_assert(!isPhoneEligibleForRetry($link, $p5, $officerB, 'P2'), 'Call Later 5h ago must be blocked by 12h gap', $link);

    $p6 = '9998800006';
    $id6 = $insertTemp($link, $p6, 'Call Later', 1, date('Y-m-d H:i:s', time() - 13 * 3600));
    $insertLog($link, $id6, 'TEMP', $officerA, 'Call Later', 13, 0);
    retry_test_assert(isPhoneEligibleForRetry($link, $p6, $officerB, 'P2'), 'Call Later 13h ago must be allowed', $link);

    retry_test_assert(isPhoneEligibleForRetry($link, $p2, $officerA, 'P1'), 'P1 Due Follow-up must stay exempt from 3-in-48h cap', $link);

    $p7 = '9998800007';
    $id7t = $insertTemp($link, $p7, 'Ringing', 2, date('Y-m-d H:i:s', time() - 14 * 3600));
    $id7m = $insertMain($link, $p7, 'Ringing', 1, date('Y-m-d H:i:s', time() - 30 * 3600));
    $insertLog($link, $id7t, 'TEMP', $officerA, 'Ringing', 14, 0);
    $insertLog($link, $id7t, 'TEMP', $officerA, 'Ringing', 26, 0);
    $insertLog($link, $id7m, 'MAIN', $officerB, 'Busy', 38, 0);
    retry_test_assert(!isPhoneEligibleForRetry($link, $p7, $officerC, 'P2'), 'TEMP+MAIN duplicates must share 3-in-48h cap', $link);

    $p8 = '9998800008';
    $id8 = $insertTemp($link, $p8, 'Not Called', 0, null);
    $resToken = 'res_test_' . cnGenerateUuid();
    $exp = date('Y-m-d H:i:s', time() + 7200);
    $stmtRes = $link->prepare("INSERT INTO lead_reservations (batch_id, batch_uuid, reservation_token, company_code, telecaller_id, device_id, source, lead_id, phone_number_10, priority_tier, state, reserved_at, expires_at) VALUES (0, 'test-batch', ?, 'default', ?, 'dev', 'TEMP', ?, ?, 'P0', 'RESERVED', NOW(), ?)");
    $stmtRes->bind_param('siiss', $resToken, $officerA, $id8, $p8, $exp);
    $stmtRes->execute();
    $stmtRes->close();

    $lockRes = startCallLock($link, $officerA, $resToken, $id8, 'TEMP', 'dev', 1);
    retry_test_assert(!empty($lockRes['success']), 'startCallLock should succeed', $link);
    $abandonRes = abandonCallLock($link, $officerA, $resToken, 'USER_CANCELED');
    retry_test_assert(!empty($abandonRes['success']), 'abandonCallLock should succeed', $link);

    $chk = $link->prepare("SELECT CALL_DIALED_STATUS, CALL_COUNT, LAST_DIALED_DATE_TIME FROM " . tn('TBL_TEMP') . " WHERE ID = ?");
    $chk->bind_param('i', $id8);
    $chk->execute();
    $row8 = $chk->get_result()->fetch_assoc();
    $chk->close();

    retry_test_assert($row8['CALL_DIALED_STATUS'] === 'Not Called', 'startCallLock/abandon must not overwrite status to Ringing', $link);
    retry_test_assert((int)$row8['CALL_COUNT'] === 0, 'startCallLock/abandon must not increment CALL_COUNT', $link);
    retry_test_assert($row8['LAST_DIALED_DATE_TIME'] === null, 'startCallLock/abandon must not set LAST_DIALED_DATE_TIME', $link);

    $link->rollback();
    echo "PASS: All ringing retry rule assertions passed (rolled back cleanly).\n";
} catch (Throwable $e) {
    retry_test_fail($e->getMessage(), $link);
}
