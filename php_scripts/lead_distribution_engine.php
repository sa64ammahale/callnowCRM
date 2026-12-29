<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/phone_helper.php';

function noticeCheckAfterEmptyBatch(mysqli $link): void {
    $driver = new mysqli_driver();
    $previous = $driver->report_mode;
    try {
        mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
        require_once __DIR__ . '/notification_daily.php';
        noticeRunDaily($link, true);
    } catch (Throwable $e) {
        error_log('Notification inventory check failed: ' . $e->getMessage());
    } finally {
        mysqli_report($previous);
    }
}

function cnGenerateUuid(): string {
    $data = random_bytes(16);
    $data[6] = chr(ord($data[6]) & 0x0f | 0x40);
    $data[8] = chr(ord($data[8]) & 0x3f | 0x80);
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
}

function acquireTenantAllocLock(mysqli $link, int $timeoutSeconds = 5): bool {
    $dbName = '';
    $res = $link->query("SELECT DATABASE()");
    if ($res && ($row = $res->fetch_array())) {
        $dbName = (string)$row[0];
    }
    $lockName = 'cn_alloc_' . substr(md5($dbName), 0, 16);
    $stmt = $link->prepare("SELECT GET_LOCK(?, ?)");
    $stmt->bind_param('si', $lockName, $timeoutSeconds);
    $stmt->execute();
    $stmt->bind_result($acquired);
    $stmt->fetch();
    $stmt->close();
    return (int)$acquired === 1;
}

function releaseTenantAllocLock(mysqli $link): void {
    $dbName = '';
    $res = $link->query("SELECT DATABASE()");
    if ($res && ($row = $res->fetch_array())) {
        $dbName = (string)$row[0];
    }
    $lockName = 'cn_alloc_' . substr(md5($dbName), 0, 16);
    $stmt = $link->prepare("SELECT RELEASE_LOCK(?)");
    $stmt->bind_param('s', $lockName);
    $stmt->execute();
    $stmt->close();
}

function hasLeadEngineColumn(mysqli $link, string $table, string $column): bool {
    static $colCache = [];
    $key = "$table.$column";
    if (isset($colCache[$key])) return $colCache[$key];
    $res = @mysqli_query($link, "SHOW COLUMNS FROM `$table` LIKE '$column'");
    $colCache[$key] = ($res && mysqli_num_rows($res) > 0);
    return $colCache[$key];
}

function ensureLeadEngineColumn(mysqli $link, string $table, string $column, string $definition): void {
    if (!hasLeadEngineColumn($link, $table, $column)) {
        @mysqli_query($link, "ALTER TABLE `$table` ADD COLUMN `$column` $definition");
    }
}

function ensureLeadEngineSchema(mysqli $link): void {
    static $ensured = false;
    if ($ensured) return;

    mysqli_query($link, "CREATE TABLE IF NOT EXISTS `lead_batches` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `batch_uuid` VARCHAR(64) NOT NULL,
        `claim_request_id` VARCHAR(64) NOT NULL,
        `company_code` VARCHAR(50) NOT NULL DEFAULT 'default',
        `telecaller_id` INT NOT NULL,
        `device_id` VARCHAR(100) NOT NULL,
        `session_epoch` INT NOT NULL DEFAULT 1,
        `allocated_count` INT NOT NULL DEFAULT 0,
        `lease_duration_seconds` INT NOT NULL DEFAULT 7200,
        `expires_at` DATETIME NOT NULL,
        `status` ENUM('ACTIVE', 'EXPIRED', 'RELEASED', 'COMPLETED') NOT NULL DEFAULT 'ACTIVE',
        `request_params_json` TEXT NULL,
        `request_hash` CHAR(64) NULL,
        `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY `uniq_batch_uuid` (`batch_uuid`),
        UNIQUE KEY `uniq_claim_request` (`company_code`, `telecaller_id`, `claim_request_id`),
        KEY `idx_batch_caller_status` (`telecaller_id`, `status`, `expires_at`),
        KEY `idx_batch_expiry` (`expires_at`, `status`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");

    mysqli_query($link, "CREATE TABLE IF NOT EXISTS `lead_reservations` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `batch_id` INT NOT NULL,
        `batch_uuid` VARCHAR(64) NOT NULL,
        `reservation_token` VARCHAR(64) NOT NULL,
        `call_lock_token` VARCHAR(64) NULL,
        `company_code` VARCHAR(50) NOT NULL DEFAULT 'default',
        `telecaller_id` INT NOT NULL,
        `device_id` VARCHAR(100) NOT NULL,
        `session_epoch` INT NOT NULL DEFAULT 1,
        `source` ENUM('TEMP', 'MAIN') NOT NULL,
        `lead_id` INT NOT NULL,
        `phone_number_10` VARCHAR(15) NOT NULL,
        `priority_tier` ENUM('P0', 'P1', 'P2', 'P3') NOT NULL,
        `followup_id` INT DEFAULT NULL,
        `state` ENUM('RESERVED', 'DIALING', 'COMPLETED', 'EXPIRED', 'RELEASED', 'SKIPPED') NOT NULL DEFAULT 'RESERVED',
        `reserved_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        `dialing_started_at` DATETIME DEFAULT NULL,
        `last_heartbeat_at` DATETIME DEFAULT NULL,
        `expires_at` DATETIME NOT NULL,
        `completed_at` DATETIME DEFAULT NULL,
        `call_log_id` INT DEFAULT NULL,
        `client_call_id` VARCHAR(128) DEFAULT NULL,
        `reconciliation_needed` TINYINT(1) NOT NULL DEFAULT 0,
        `active_phone_key` VARCHAR(30) GENERATED ALWAYS AS (
            CASE WHEN `state` IN ('RESERVED', 'DIALING') THEN `phone_number_10` ELSE NULL END
        ) VIRTUAL,
        `active_lead_key` VARCHAR(32) GENERATED ALWAYS AS (
            CASE WHEN `state` IN ('RESERVED', 'DIALING') THEN CONCAT(`source`, ':', `lead_id`) ELSE NULL END
        ) VIRTUAL,
        UNIQUE KEY `uniq_reservation_token` (`reservation_token`),
        UNIQUE KEY `uniq_call_lock_token` (`call_lock_token`),
        UNIQUE KEY `uniq_active_phone` (`active_phone_key`),
        UNIQUE KEY `uniq_active_lead` (`active_lead_key`),
        KEY `idx_res_batch` (`batch_id`),
        KEY `idx_res_caller_state_exp` (`telecaller_id`, `state`, `expires_at`),
        KEY `idx_res_lead_source` (`source`, `lead_id`, `state`),
        KEY `idx_res_phone` (`phone_number_10`),
        KEY `idx_res_dialing_reconciliation` (`state`, `dialing_started_at`, `reconciliation_needed`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");

    @mysqli_query($link, "ALTER TABLE `lead_reservations` CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci");
    @mysqli_query($link, "ALTER TABLE `lead_reservations` MODIFY COLUMN `state` ENUM('RESERVED', 'DIALING', 'COMPLETED', 'EXPIRED', 'RELEASED', 'SKIPPED') NOT NULL DEFAULT 'RESERVED'");
    @mysqli_query($link, "ALTER TABLE `lead_reservations` ADD INDEX `idx_res_caller_skip` (`phone_number_10`, `telecaller_id`, `state`, `reserved_at`)");
    @mysqli_query($link, "ALTER TABLE `lead_batches` CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci");
    ensureLeadEngineColumn($link, 'users', 'session_epoch', 'INT NOT NULL DEFAULT 1');
    ensureLeadEngineColumn($link, tn('TBL_TEMP'), 'CALL_COUNT', 'INT NOT NULL DEFAULT 0');
    ensureLeadEngineColumn($link, tn('TBL_TEMP'), 'BATCH_ASSIGNED_AT', 'DATETIME NULL');
    ensureLeadEngineColumn($link, tn('TBL_TEMP'), 'TEMP_LAST_CALLED_AT', 'DATETIME NULL');
    ensureLeadEngineColumn($link, tn('TBL_MAIN'), 'CALL_COUNT', 'INT NOT NULL DEFAULT 0');
    ensureLeadEngineColumn($link, tn('TBL_MAIN'), 'BATCH_ASSIGNED_AT', 'DATETIME NULL');
    ensureLeadEngineColumn($link, 'lead_batches', 'allocated_count', 'INT NOT NULL DEFAULT 0');
    ensureLeadEngineColumn($link, 'lead_batches', 'request_params_json', 'TEXT NULL');
    ensureLeadEngineColumn($link, 'lead_batches', 'request_hash', 'CHAR(64) NULL');
    ensureLeadEngineColumn($link, 'lead_batches', 'session_epoch', 'INT NOT NULL DEFAULT 1');
    ensureLeadEngineColumn($link, 'lead_batches', 'lease_duration_seconds', 'INT NOT NULL DEFAULT 7200');
    ensureLeadEngineColumn($link, 'lead_reservations', 'reconciliation_needed', 'TINYINT(1) NOT NULL DEFAULT 0');
    ensureLeadEngineColumn($link, 'lead_reservations', 'client_call_id', 'VARCHAR(128) DEFAULT NULL');
    ensureLeadEngineColumn($link, 'lead_reservations', 'call_log_id', 'INT DEFAULT NULL');
    ensureLeadEngineColumn($link, 'lead_reservations', 'completed_at', 'DATETIME DEFAULT NULL');
    ensureLeadEngineColumn($link, 'lead_reservations', 'dialing_started_at', 'DATETIME DEFAULT NULL');
    ensureLeadEngineColumn($link, 'lead_reservations', 'last_heartbeat_at', 'DATETIME DEFAULT NULL');
    ensureLeadEngineColumn($link, 'lead_reservations', 'call_lock_token', 'VARCHAR(64) NULL');
    ensureLeadEngineColumn($link, 'lead_reservations', 'session_epoch', 'INT NOT NULL DEFAULT 1');
    ensureLeadEngineColumn($link, 'lead_reservations', 'priority_tier', "ENUM('P0', 'P1', 'P2', 'P3') NOT NULL DEFAULT 'P0'");
    ensureLeadEngineColumn($link, 'lead_reservations', 'followup_id', 'INT DEFAULT NULL');
    ensureLeadEngineColumn($link, 'lead_reservations', 'active_lead_key', "VARCHAR(32) GENERATED ALWAYS AS (CASE WHEN `state` IN ('RESERVED', 'DIALING') THEN CONCAT(`source`, ':', `lead_id`) ELSE NULL END) VIRTUAL");
    @mysqli_query($link, "UPDATE `lead_reservations` lr INNER JOIN (SELECT `source`, `lead_id`, MAX(`id`) AS keep_id FROM `lead_reservations` WHERE `state` IN ('RESERVED', 'DIALING') GROUP BY `source`, `lead_id` HAVING COUNT(*) > 1) d ON d.`source` = lr.`source` AND d.`lead_id` = lr.`lead_id` SET lr.`state` = 'RELEASED' WHERE lr.`state` IN ('RESERVED', 'DIALING') AND lr.`id` <> d.keep_id");
    @mysqli_query($link, "ALTER TABLE `lead_reservations` ADD UNIQUE KEY `uniq_active_lead` (`active_lead_key`)");

    $ensured = true;
}

function sweepExpiredReservations(mysqli $link): void {
    ensureLeadEngineSchema($link);

    $link->query("UPDATE " . tn('TBL_TEMP') . " t
        INNER JOIN lead_reservations lr ON lr.phone_number_10 = RIGHT(REGEXP_REPLACE(t.CUST_MOBILE, '[^0-9]', ''), 10)
        SET t.BATCH_ASSIGNED_AT = NULL, t.CALL_DIALED_TELECALLER = NULL
        WHERE ((lr.state = 'RESERVED' AND lr.expires_at <= NOW()) OR (lr.state = 'DIALING' AND lr.expires_at <= DATE_SUB(NOW(), INTERVAL 1 HOUR)))
          AND (t.CALL_DIALED_STATUS IS NULL OR t.CALL_DIALED_STATUS = '' OR t.CALL_DIALED_STATUS = 'Not Called' OR t.CALL_DIALED_STATUS = 'Pending')");

    $link->query("UPDATE " . tn('TBL_MAIN') . " m
        INNER JOIN lead_reservations lr ON lr.phone_number_10 = RIGHT(REGEXP_REPLACE(m.MAINDATABASE_MOBILE, '[^0-9]', ''), 10)
        SET m.BATCH_ASSIGNED_AT = NULL, m.MAINDATABASE_CALL_DIALED_USER = NULL
        WHERE ((lr.state = 'RESERVED' AND lr.expires_at <= NOW()) OR (lr.state = 'DIALING' AND lr.expires_at <= DATE_SUB(NOW(), INTERVAL 1 HOUR)))
          AND (m.MAINDATABASE_CALL_DIALED_STATUS IS NULL OR m.MAINDATABASE_CALL_DIALED_STATUS = '' OR m.MAINDATABASE_CALL_DIALED_STATUS = 'Not Called' OR m.MAINDATABASE_CALL_DIALED_STATUS = 'Pending')");

    $link->query("UPDATE lead_reservations SET state = 'EXPIRED' WHERE (state = 'RESERVED' AND expires_at <= NOW()) OR (state = 'DIALING' AND expires_at <= DATE_SUB(NOW(), INTERVAL 1 HOUR))");
    $link->query("UPDATE lead_batches SET status = 'EXPIRED' WHERE status = 'ACTIVE' AND expires_at <= NOW()");
}

function getActiveCallLock(mysqli $link, int $userId): ?array {
    ensureLeadEngineSchema($link);
    $stmt = $link->prepare("SELECT id, batch_uuid, reservation_token, call_lock_token, lead_id, source, phone_number_10, dialing_started_at, session_epoch, device_id FROM lead_reservations WHERE telecaller_id = ? AND state = 'DIALING' LIMIT 1");
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$row) {
        return null;
    }

    $custName = '';
    $source = $row['source'];
    $leadId = (int)$row['lead_id'];
    if ($source === 'TEMP') {
        $q = $link->prepare("SELECT CUST_NAME FROM " . tn('TBL_TEMP') . " WHERE ID = ? LIMIT 1");
    } else {
        $q = $link->prepare("SELECT MAINDATABASE_NAME FROM " . tn('TBL_MAIN') . " WHERE ID = ? LIMIT 1");
    }
    if ($q) {
        $q->bind_param('i', $leadId);
        $q->execute();
        $cRow = $q->get_result()->fetch_array();
        $q->close();
        if ($cRow) {
            $custName = (string)$cRow[0];
        }
    }

    return [
        'has_active_call' => true,
        'call' => [
            'batch_uuid' => $row['batch_uuid'],
            'reservation_token' => $row['reservation_token'],
            'call_lock_token' => $row['call_lock_token'],
            'lead_id' => $leadId,
            'source' => $source,
            'customer_name' => $custName,
            'phone_number_10' => $row['phone_number_10'],
            'dialing_started_at' => $row['dialing_started_at'],
            'session_epoch' => (int)$row['session_epoch'],
            'device_id' => $row['device_id']
        ]
    ];
}

function startCallLock(mysqli $link, int $userId, string $reservationToken, int $leadId, string $source, string $deviceId, int $sessionEpoch): array {
    if (!acquireTenantAllocLock($link)) {
        return ['error' => 'SERVICE_UNAVAILABLE', 'code' => 503, 'message' => 'Server busy allocating calls. Please retry.'];
    }
    $notify = false;
    $reportMode = (new mysqli_driver())->report_mode;
    try {
        mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
        $link->begin_transaction();
        $result = beginReservedCall($link, $userId, $reservationToken, $leadId, $source, $deviceId, $sessionEpoch, $notify);
        $link->commit();
    } catch (Throwable $e) {
        $link->rollback();
        error_log('Starting reserved call failed: ' . $e->getMessage());
        return ['error' => 'SERVICE_UNAVAILABLE', 'code' => 503, 'message' => 'Unable to start this call. Please retry.'];
    } finally {
        mysqli_report($reportMode);
        releaseTenantAllocLock($link);
    }
    if ($notify) {
        publishCallingExhaustionAlerts($link);
    }
    return $result;
}

function beginReservedCall(mysqli $link, int $userId, string $reservationToken, int $leadId, string $source, string $deviceId, int $sessionEpoch, bool &$notify): array {
    $stmt = $link->prepare("SELECT id, state, telecaller_id, session_epoch, expires_at, lead_id, source,
        phone_number_10, priority_tier, followup_id, call_lock_token, dialing_started_at
        FROM lead_reservations WHERE reservation_token = ? FOR UPDATE");
    $stmt->bind_param('s', $reservationToken);
    $stmt->execute();
    $res = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$res) {
        return ['error' => 'RESERVATION_NOT_FOUND', 'code' => 404, 'message' => 'Reservation token not found'];
    }

    if ((int)$res['telecaller_id'] !== $userId) {
        return ['error' => 'FORBIDDEN', 'code' => 403, 'message' => 'Reservation belongs to another telecaller'];
    }

    if ($res['state'] === 'DIALING') {
        return [
            'success' => true,
            'call_lock_token' => $res['call_lock_token'],
            'reservation_token' => $reservationToken,
            'state' => 'DIALING',
            'dialing_started_at' => $res['dialing_started_at'],
            'decoupled_call_lock' => true
        ];
    }

    if ($res['state'] !== 'RESERVED') {
        return ['error' => 'INVALID_STATE', 'code' => 409, 'message' => 'Reservation is already ' . $res['state']];
    }

    if (strtotime($res['expires_at']) <= time()) {
        return ['error' => 'RESERVATION_EXPIRED', 'code' => 409, 'message' => 'Reservation lease has expired'];
    }

    if ($sessionEpoch < (int)$res['session_epoch']) {
        return ['error' => 'STALE_SESSION', 'code' => 409, 'message' => 'Session epoch is stale. Telecaller active on another device'];
    }

    $phone = $res['phone_number_10'];
    $fresh = $res['priority_tier'] === 'P0' && callingHasUnusedNumbers($link, $phone);
    if (!callingReservationEligible($link, $res, $userId, $fresh)) {
        releaseIneligibleCallingReservation($link, $res);
        return ['error' => 'CALL_NO_LONGER_ELIGIBLE', 'code' => 409, 'message' => 'This number is no longer eligible. Refresh the calling queue.'];
    }

    $callLockToken = 'lock_' . cnGenerateUuid();
    $up = $link->prepare("UPDATE lead_reservations SET state = 'DIALING', call_lock_token = ?, dialing_started_at = NOW(), device_id = ?, session_epoch = ? WHERE id = ?");
    $up->bind_param('ssii', $callLockToken, $deviceId, $sessionEpoch, $res['id']);
    $up->execute();
    $up->close();

    $resolvedLeadId = (int)($res['lead_id'] ?? $leadId);
    $resolvedSource = strtoupper(trim((string)($res['source'] ?? $source))) === 'TEMP' ? 'TEMP' : 'MAIN';

    if ($resolvedSource === 'TEMP') {
        $upT = $link->prepare("UPDATE " . tn('TBL_TEMP') . " SET CALL_DIALED_STATUS = 'Ringing', LAST_DIALED_DATE_TIME = NOW(), CALL_DIALED_TELECALLER = ?, CALL_COUNT = COALESCE(CALL_COUNT, 0) + 1 WHERE ID = ?");
        if ($upT) {
            $upT->bind_param('ii', $userId, $resolvedLeadId);
            $upT->execute();
            $upT->close();
        }
    } else {
        $upM = $link->prepare("UPDATE " . tn('TBL_MAIN') . " SET MAINDATABASE_CALL_DIALED_STATUS = 'Ringing', LAST_DIALED_DATE_TIME = NOW(), MAINDATABASE_CALL_DIAL_TIME = NOW(), MAINDATABASE_CALL_DIALED_USER = ?, CALL_COUNT = COALESCE(CALL_COUNT, 0) + 1 WHERE ID = ?");
        if ($upM) {
            $upM->bind_param('ii', $userId, $resolvedLeadId);
            $upM->execute();
            $upM->close();
        }
    }
    if ($fresh) {
        $notify = queueCallingExhaustionAlert($link, 'reservation:' . $res['id']);
    }

    return [
        'success' => true,
        'call_lock_token' => $callLockToken,
        'reservation_token' => $reservationToken,
        'state' => 'DIALING',
        'dialing_started_at' => date('Y-m-d H:i:s'),
        'expires_at' => date('Y-m-d H:i:s', time() + 7200),
        'decoupled_call_lock' => true
    ];
}

function abandonCallLock(mysqli $link, int $userId, string $reservationToken, string $reason): array {
    $stmt = $link->prepare("SELECT id, state, telecaller_id FROM lead_reservations WHERE reservation_token = ? LIMIT 1");
    $stmt->bind_param('s', $reservationToken);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$row) {
        return ['error' => 'NOT_FOUND', 'code' => 404, 'message' => 'Reservation not found'];
    }

    if ((int)$row['telecaller_id'] !== $userId) {
        return ['error' => 'FORBIDDEN', 'code' => 403, 'message' => 'Reservation belongs to another telecaller'];
    }

    if ($row['state'] !== 'DIALING' && $row['state'] !== 'RESERVED') {
        return ['error' => 'INVALID_STATE', 'code' => 409, 'message' => 'Cannot abandon reservation in state: ' . $row['state']];
    }

    $up = $link->prepare("UPDATE lead_reservations SET state = 'RELEASED' WHERE id = ?");
    $up->bind_param('i', $row['id']);
    $up->execute();
    $up->close();

    return [
        'success' => true,
        'reservation_token' => $reservationToken,
        'state' => 'RELEASED',
        'message' => 'Call lock abandoned successfully'
    ];
}

function skipLeadReservation(mysqli $link, int $userId, int $leadId, string $source, ?string $reservationToken = null): array {
    ensureLeadEngineSchema($link);
    $resolvedSource = strtoupper(trim((string)$source)) === 'TEMP' ? 'TEMP' : 'MAIN';

    $row = null;
    if (!empty($reservationToken)) {
        $stmt = $link->prepare("SELECT id, state, telecaller_id, phone_number_10, lead_id, source FROM lead_reservations WHERE reservation_token = ? LIMIT 1");
        if ($stmt) {
            $stmt->bind_param('s', $reservationToken);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();
        }
    }

    if (!$row && $leadId > 0) {
        $stmt = $link->prepare("SELECT id, state, telecaller_id, phone_number_10, lead_id, source FROM lead_reservations WHERE lead_id = ? AND source = ? AND telecaller_id = ? ORDER BY id DESC LIMIT 1");
        if ($stmt) {
            $stmt->bind_param('isi', $leadId, $resolvedSource, $userId);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();
        }
    }

    $phone10 = '';
    if ($row) {
        if ((int)$row['telecaller_id'] !== $userId) {
            return ['error' => 'FORBIDDEN', 'code' => 403, 'message' => 'Reservation belongs to another telecaller'];
        }
        $phone10 = (string)($row['phone_number_10'] ?? '');
        if ($leadId <= 0) {
            $leadId = (int)($row['lead_id'] ?? 0);
        }
        $up = $link->prepare("UPDATE lead_reservations SET state = 'SKIPPED' WHERE id = ?");
        if ($up) {
            $up->bind_param('i', $row['id']);
            $up->execute();
            $up->close();
        }
    } else {
        $phone10 = fetchLeadPhone($link, $resolvedSource, $leadId);
        $cleanPhone = normalize_indian_phone($phone10, true);
        if ($cleanPhone) {
            $phone10 = $cleanPhone;
            $resToken = 'skip_' . cnGenerateUuid();
            $stmtIns = $link->prepare("INSERT INTO lead_reservations (batch_id, batch_uuid, reservation_token, company_code, telecaller_id, device_id, source, lead_id, phone_number_10, priority_tier, state, reserved_at, expires_at) VALUES (0, 'skipped-batch', ?, 'default', ?, 'device_skip', ?, ?, ?, 'P0', 'SKIPPED', NOW(), NOW() + INTERVAL 90 DAY)");
            if ($stmtIns) {
                $stmtIns->bind_param('sisis', $resToken, $userId, $resolvedSource, $leadId, $phone10);
                $stmtIns->execute();
                $stmtIns->close();
            }
        }
    }

    if ($resolvedSource === 'TEMP') {
        $upT = $link->prepare("UPDATE " . tn('TBL_TEMP') . " SET BATCH_ASSIGNED_AT = NULL, CALL_DIALED_TELECALLER = NULL WHERE ID = ? AND CALL_DIALED_TELECALLER = ?");
        if ($upT) {
            $upT->bind_param('ii', $leadId, $userId);
            $upT->execute();
            $upT->close();
        }
    } else {
        $upM = $link->prepare("UPDATE " . tn('TBL_MAIN') . " SET BATCH_ASSIGNED_AT = NULL, MAINDATABASE_CALL_DIALED_USER = NULL WHERE ID = ? AND MAINDATABASE_CALL_DIALED_USER = ?");
        if ($upM) {
            $upM->bind_param('ii', $leadId, $userId);
            $upM->execute();
            $upM->close();
        }
    }

    return [
        'success' => true,
        'lead_id' => $leadId,
        'source' => $resolvedSource,
        'phone' => $phone10,
        'state' => 'SKIPPED',
        'message' => 'Lead skipped for 90 days'
    ];
}

function renewBucketHeartbeat(mysqli $link, int $userId, string $batchUuid, string $deviceId, int $sessionEpoch, array $reservationTokens): array {
    $stmt = $link->prepare("SELECT id, expires_at, status FROM lead_batches WHERE batch_uuid = ? AND telecaller_id = ? LIMIT 1");
    $stmt->bind_param('si', $batchUuid, $userId);
    $stmt->execute();
    $batch = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$batch) {
        return ['error' => 'BATCH_NOT_FOUND', 'code' => 404, 'message' => 'Batch not found for caller'];
    }

    $newExpiresAt = date('Y-m-d H:i:s', time() + 7200);

    $upBatch = $link->prepare("UPDATE lead_batches SET expires_at = ?, status = 'ACTIVE' WHERE id = ?");
    $upBatch->bind_param('si', $newExpiresAt, $batch['id']);
    $upBatch->execute();
    $upBatch->close();

    $renewedCount = 0;
    if (!empty($reservationTokens)) {
        $placeholders = implode(',', array_fill(0, count($reservationTokens), '?'));
        $types = 's' . str_repeat('s', count($reservationTokens));
        $params = array_merge([$newExpiresAt], $reservationTokens);

        $sql = "UPDATE lead_reservations SET expires_at = ?, last_heartbeat_at = NOW() WHERE state = 'RESERVED' AND reservation_token IN ($placeholders)";
        $upRes = $link->prepare($sql);
        $upRes->bind_param($types, ...$params);
        $upRes->execute();
        $renewedCount = $upRes->affected_rows;
        $upRes->close();
    }

    return [
        'success' => true,
        'batch_uuid' => $batchUuid,
        'bucket_id' => $batchUuid,
        'renewed_count' => $renewedCount,
        'expires_at' => $newExpiresAt,
        'server_time' => date('Y-m-d H:i:s')
    ];
}

function releaseBatchQueue(mysqli $link, int $userId, string $batchUuid): array {
    $stmt = $link->prepare("SELECT id FROM lead_batches WHERE batch_uuid = ? AND telecaller_id = ? LIMIT 1");
    $stmt->bind_param('si', $batchUuid, $userId);
    $stmt->execute();
    $batch = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$batch) {
        return ['error' => 'BATCH_NOT_FOUND', 'code' => 404, 'message' => 'Batch not found'];
    }

    $upRes = $link->prepare("UPDATE lead_reservations SET state = 'RELEASED' WHERE batch_id = ? AND telecaller_id = ? AND state IN ('RESERVED', 'DIALING')");
    $upRes->bind_param('ii', $batch['id'], $userId);
    $upRes->execute();
    $releasedCount = $upRes->affected_rows;
    $upRes->close();

    $batchIdInt = (int)$batch['id'];
    $link->query("UPDATE " . tn('TBL_TEMP') . " t
        INNER JOIN lead_reservations lr ON lr.phone_number_10 = RIGHT(REGEXP_REPLACE(t.CUST_MOBILE, '[^0-9]', ''), 10) AND lr.batch_id = $batchIdInt
        SET t.BATCH_ASSIGNED_AT = NULL, t.CALL_DIALED_TELECALLER = NULL
        WHERE lr.state = 'RELEASED' AND t.LAST_DIALED_DATE_TIME IS NULL AND (t.CALL_DIALED_STATUS IS NULL OR t.CALL_DIALED_STATUS = '' OR t.CALL_DIALED_STATUS = 'Not Called' OR t.CALL_DIALED_STATUS = 'Pending')");

    $link->query("UPDATE " . tn('TBL_MAIN') . " m
        INNER JOIN lead_reservations lr ON lr.phone_number_10 = RIGHT(REGEXP_REPLACE(m.MAINDATABASE_MOBILE, '[^0-9]', ''), 10) AND lr.batch_id = $batchIdInt
        SET m.BATCH_ASSIGNED_AT = NULL, m.MAINDATABASE_CALL_DIALED_USER = NULL
        WHERE lr.state = 'RELEASED' AND m.LAST_DIALED_DATE_TIME IS NULL AND (m.MAINDATABASE_CALL_DIALED_STATUS IS NULL OR m.MAINDATABASE_CALL_DIALED_STATUS = '' OR m.MAINDATABASE_CALL_DIALED_STATUS = 'Not Called' OR m.MAINDATABASE_CALL_DIALED_STATUS = 'Pending')");

    $upBatch = $link->prepare("UPDATE lead_batches SET status = 'RELEASED' WHERE id = ?");
    $upBatch->bind_param('i', $batch['id']);
    $upBatch->execute();
    $upBatch->close();

    return [
        'success' => true,
        'batch_uuid' => $batchUuid,
        'released_count' => $releasedCount,
        'message' => 'Uncalled reservations released successfully'
    ];
}

function releaseAllActiveBatchesForUser(mysqli $link, int $userId): array
{
    $stmt = $link->prepare("SELECT batch_uuid FROM lead_batches WHERE telecaller_id = ? AND status = 'ACTIVE'");
    if (!$stmt) {
        return [
            'success' => true,
            'batch_uuid' => '',
            'released_count' => 0,
            'message' => 'No active batch to release'
        ];
    }
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    $releasedLeads = 0;
    $lastUuid = '';
    foreach ($rows as $row) {
        $uuid = (string)($row['batch_uuid'] ?? '');
        if ($uuid === '') {
            continue;
        }
        $res = releaseBatchQueue($link, $userId, $uuid);
        if (!empty($res['success'])) {
            $releasedLeads += (int)($res['released_count'] ?? 0);
            $lastUuid = $uuid;
        }
    }

    return [
        'success' => true,
        'batch_uuid' => $lastUuid,
        'released_count' => $releasedLeads,
        'message' => $lastUuid !== '' ? 'Uncalled reservations released successfully' : 'No active batch to release'
    ];
}

function claimLeadBatch(
    mysqli $link,
    int $userId,
    string $companyCode,
    string $deviceId,
    int $sessionEpoch,
    string $claimRequestId,
    int $batchSize = 15,
    bool $isPrefetch = false,
    bool $forceFresh = false
): array {
    ensureLeadEngineSchema($link);
    if ($batchSize < 1) $batchSize = 15;
    if ($batchSize > 30) $batchSize = 30;

    if (!acquireTenantAllocLock($link, 5)) {
        return ['error' => 'SERVICE_UNAVAILABLE', 'code' => 503, 'message' => 'Server busy allocating leads, please retry'];
    }

    try {
        $canonicalParams = json_encode(['batch_size' => $batchSize, 'prefetch' => $isPrefetch]);
        $requestHash = hash('sha256', $canonicalParams);

        $checkStmt = $link->prepare("SELECT id, batch_uuid, request_hash, expires_at, status FROM lead_batches WHERE company_code = ? AND telecaller_id = ? AND claim_request_id = ? LIMIT 1");
        if ($checkStmt) {
            $checkStmt->bind_param('sis', $companyCode, $userId, $claimRequestId);
            $checkStmt->execute();
            $existingBatch = $checkStmt->get_result()->fetch_assoc();
            $checkStmt->close();
        } else {
            $existingBatch = null;
        }

        if ($existingBatch && $existingBatch['status'] === 'ACTIVE' && strtotime((string)$existingBatch['expires_at']) > time()) {
            if (!hash_equals((string)$existingBatch['request_hash'], $requestHash)) {
                return ['error' => 'CONFLICT', 'code' => 409, 'message' => 'claim_request_id already used with different parameters'];
            }

            $resStmt = $link->prepare("SELECT id, state, reservation_token, priority_tier, source, lead_id, phone_number_10, followup_id
                FROM lead_reservations WHERE batch_id = ? AND (state = 'DIALING' OR (state = 'RESERVED' AND expires_at > NOW())) ORDER BY id ASC");
            if ($resStmt) {
                $resStmt->bind_param('i', $existingBatch['id']);
                $resStmt->execute();
                $savedRows = $resStmt->get_result()->fetch_all(MYSQLI_ASSOC);
                $resStmt->close();
            } else {
                $savedRows = [];
            }

            $leadsPayload = callingSavedBatchPayload($link, $savedRows, $userId);

            if (!empty($leadsPayload)) {
                return [
                    'success' => true,
                    'batch_uuid' => $existingBatch['batch_uuid'],
                    'bucket_id' => $existingBatch['batch_uuid'],
                    'lease_duration_seconds' => 7200,
                    'expires_at' => $existingBatch['expires_at'],
                    'heartbeat_interval_seconds' => 600,
                    'prefetch_threshold' => 3,
                    'session_epoch' => $sessionEpoch,
                    'total_allocated' => count($leadsPayload),
                    'leads' => $leadsPayload
                ];
            }
        }

        if ($existingBatch) {
            $archivedRequestId = 'closed-' . (int)$existingBatch['id'] . '-' . substr(cnGenerateUuid(), 0, 36);
            $archiveStmt = $link->prepare("UPDATE lead_batches SET claim_request_id = ? WHERE id = ? AND claim_request_id = ?");
            if ($archiveStmt) {
                $archiveStmt->bind_param('sis', $archivedRequestId, $existingBatch['id'], $claimRequestId);
                $archiveStmt->execute();
                $archiveStmt->close();
            }
        }

        $currentEpoch = 1;
        if (hasLeadEngineColumn($link, 'users', 'session_epoch')) {
            $epochStmt = $link->prepare("SELECT session_epoch FROM users WHERE ID = ? LIMIT 1");
            if ($epochStmt) {
                $epochStmt->bind_param('i', $userId);
                $epochStmt->execute();
                $uRow = $epochStmt->get_result()->fetch_assoc();
                $epochStmt->close();
                $currentEpoch = (int)($uRow['session_epoch'] ?? 1);
            }
        }

        if ($sessionEpoch > $currentEpoch) {
            if (hasLeadEngineColumn($link, 'users', 'session_epoch')) {
                $upEpoch = $link->prepare("UPDATE users SET session_epoch = ? WHERE ID = ?");
                if ($upEpoch) {
                    $upEpoch->bind_param('ii', $sessionEpoch, $userId);
                    $upEpoch->execute();
                    $upEpoch->close();
                }
            }

            $relStmt = $link->prepare("UPDATE lead_reservations SET state = 'RELEASED' WHERE telecaller_id = ? AND state = 'RESERVED'");
            if ($relStmt) {
                $relStmt->bind_param('i', $userId);
                $relStmt->execute();
                $relStmt->close();
            }
        }

        sweepExpiredReservations($link);

        if ($forceFresh) {
            releaseAllActiveBatchesForUser($link, $userId);
        }

        if (!$isPrefetch && !$forceFresh) {
            $actBatchStmt = $link->prepare("SELECT id, batch_uuid, request_hash, expires_at, status FROM lead_batches WHERE company_code = ? AND telecaller_id = ? AND status = 'ACTIVE' AND expires_at > NOW() ORDER BY id DESC LIMIT 1");
            if ($actBatchStmt) {
                $actBatchStmt->bind_param('si', $companyCode, $userId);
                $actBatchStmt->execute();
                $activeBatch = $actBatchStmt->get_result()->fetch_assoc();
                $actBatchStmt->close();

                if ($activeBatch) {
                    $actResStmt = $link->prepare("SELECT id, state, reservation_token, priority_tier, source, lead_id, phone_number_10, followup_id FROM lead_reservations WHERE batch_id = ? AND telecaller_id = ? AND state IN ('RESERVED', 'DIALING') ORDER BY id ASC");
                    if ($actResStmt) {
                        $actResStmt->bind_param('ii', $activeBatch['id'], $userId);
                        $actResStmt->execute();
                        $savedRows = $actResStmt->get_result()->fetch_all(MYSQLI_ASSOC);
                        $actResStmt->close();

                        if (!empty($savedRows)) {
                            $leadsPayload = callingSavedBatchPayload($link, $savedRows, $userId);
                            if ($leadsPayload === []) {
                                $upComp = $link->prepare("UPDATE lead_batches SET status = 'COMPLETED' WHERE id = ?");
                                if ($upComp) {
                                    $doneBatchId = (int)$activeBatch['id'];
                                    $upComp->bind_param('i', $doneBatchId);
                                    $upComp->execute();
                                    $upComp->close();
                                }
                            } else {
                                return [
                                    'success' => true,
                                    'batch_uuid' => $activeBatch['batch_uuid'],
                                    'bucket_id' => $activeBatch['batch_uuid'],
                                    'lease_duration_seconds' => 7200,
                                    'expires_at' => $activeBatch['expires_at'],
                                    'heartbeat_interval_seconds' => 600,
                                    'prefetch_threshold' => 3,
                                    'session_epoch' => $sessionEpoch,
                                    'total_allocated' => count($leadsPayload),
                                    'leads' => $leadsPayload
                                ];
                            }
                        } else {
                            $upComp = $link->prepare("UPDATE lead_batches SET status = 'COMPLETED' WHERE id = ?");
                            if ($upComp) {
                                $upComp->bind_param('i', $activeBatch['id']);
                                $upComp->execute();
                                $upComp->close();
                            }
                        }
                    }
                }
            }
        }

        $allocatedLeads = [];
        $allocatedPhones = [];

        $allocatedP1 = queryWaterfallP1($link, $userId, $batchSize, $allocatedPhones);
        foreach ($allocatedP1 as $lead) {
            $allocatedLeads[] = $lead;
            $allocatedPhones[] = $lead['phone_number_10'];
        }

        if (count($allocatedLeads) < $batchSize) {
            $needed = $batchSize - count($allocatedLeads);
            $allocatedP0 = queryWaterfallP0($link, $userId, $needed, $allocatedPhones);
            foreach ($allocatedP0 as $lead) {
                $allocatedLeads[] = $lead;
                $allocatedPhones[] = $lead['phone_number_10'];
            }
        }

        $retryAvailable = count($allocatedLeads) < $batchSize && !callingHasUnusedNumbers($link);
        if ($retryAvailable) {
            $needed = $batchSize - count($allocatedLeads);
            $allocatedP2 = queryWaterfallP2($link, $userId, $needed, $allocatedPhones);
            foreach ($allocatedP2 as $lead) {
                $allocatedLeads[] = $lead;
                $allocatedPhones[] = $lead['phone_number_10'];
            }
        }

        if ($retryAvailable && count($allocatedLeads) < $batchSize) {
            $needed = $batchSize - count($allocatedLeads);
            $allocatedP3 = queryWaterfallP3($link, $userId, $needed, $allocatedPhones);
            foreach ($allocatedP3 as $lead) {
                $allocatedLeads[] = $lead;
                $allocatedPhones[] = $lead['phone_number_10'];
            }
        }

        $totalAllocated = count($allocatedLeads);
        if ($totalAllocated === 0) {
            return [
                'success' => true,
                'batch_uuid' => '',
                'bucket_id' => '',
                'lease_duration_seconds' => 0,
                'expires_at' => date('Y-m-d H:i:s'),
                'heartbeat_interval_seconds' => 600,
                'prefetch_threshold' => 0,
                'session_epoch' => $sessionEpoch,
                'total_allocated' => 0,
                'leads' => [],
                'message' => 'No pending leads available in queue'
            ];
        }

        $batchUuid = cnGenerateUuid();
        $expiresAt = date('Y-m-d H:i:s', time() + 7200);

        $batchCols = ['batch_uuid', 'claim_request_id', 'company_code', 'telecaller_id', 'device_id', 'status', 'expires_at'];
        $batchPlaceholders = ['?', '?', '?', '?', '?', "'ACTIVE'", '?'];
        $batchTypes = 'sssiss';
        $batchParams = [$batchUuid, $claimRequestId, $companyCode, $userId, $deviceId, $expiresAt];

        if (hasLeadEngineColumn($link, 'lead_batches', 'created_at')) {
            $batchCols[] = 'created_at';
            $batchPlaceholders[] = 'NOW()';
        } elseif (hasLeadEngineColumn($link, 'lead_batches', 'allocated_at')) {
            $batchCols[] = 'allocated_at';
            $batchPlaceholders[] = 'NOW()';
        }

        if (hasLeadEngineColumn($link, 'lead_batches', 'session_epoch')) {
            $batchCols[] = 'session_epoch';
            $batchPlaceholders[] = '?';
            $batchTypes .= 'i';
            $batchParams[] = $sessionEpoch;
        }
        if (hasLeadEngineColumn($link, 'lead_batches', 'allocated_count')) {
            $batchCols[] = 'allocated_count';
            $batchPlaceholders[] = '?';
            $batchTypes .= 'i';
            $batchParams[] = $totalAllocated;
        }
        if (hasLeadEngineColumn($link, 'lead_batches', 'lease_duration_seconds')) {
            $batchCols[] = 'lease_duration_seconds';
            $batchPlaceholders[] = '7200';
        }
        if (hasLeadEngineColumn($link, 'lead_batches', 'request_params_json')) {
            $batchCols[] = 'request_params_json';
            $batchPlaceholders[] = '?';
            $batchTypes .= 's';
            $batchParams[] = $canonicalParams;
        }
        if (hasLeadEngineColumn($link, 'lead_batches', 'request_hash')) {
            $batchCols[] = 'request_hash';
            $batchPlaceholders[] = '?';
            $batchTypes .= 's';
            $batchParams[] = $requestHash;
        }

        $batchSql = "INSERT INTO lead_batches (" . implode(', ', $batchCols) . ") VALUES (" . implode(', ', $batchPlaceholders) . ")";
        $insBatch = $link->prepare($batchSql);
        if (!$insBatch) {
            throw new Exception("Failed to prepare insert into lead_batches: " . $link->error . " (SQL: $batchSql)");
        }
        $insBatch->bind_param($batchTypes, ...$batchParams);
        $insBatch->execute();
        $batchId = (int)$insBatch->insert_id;
        $insBatch->close();

        $leadsPayload = [];
        foreach ($allocatedLeads as $lead) {
            $resToken = 'res_' . cnGenerateUuid();
            $source = $lead['source'];
            $leadId = (int)$lead['lead_id'];
            $phone10 = $lead['phone_number_10'];
            $tier = $lead['priority_tier'];
            $followupId = isset($lead['followup_id']) ? (int)$lead['followup_id'] : null;

            $resCols = ['batch_id', 'batch_uuid', 'reservation_token', 'company_code', 'telecaller_id', 'device_id', 'source', 'lead_id', 'phone_number_10', 'state', 'reserved_at', 'expires_at'];
            $resPlaceholders = ['?', '?', '?', '?', '?', '?', '?', '?', '?', "'RESERVED'", 'NOW()', '?'];
            $resTypes = 'isssississ';
            $resParams = [$batchId, $batchUuid, $resToken, $companyCode, $userId, $deviceId, $source, $leadId, $phone10, $expiresAt];

            if (hasLeadEngineColumn($link, 'lead_reservations', 'session_epoch')) {
                $resCols[] = 'session_epoch';
                $resPlaceholders[] = '?';
                $resTypes .= 'i';
                $resParams[] = $sessionEpoch;
            }
            if (hasLeadEngineColumn($link, 'lead_reservations', 'priority_tier')) {
                $resCols[] = 'priority_tier';
                $resPlaceholders[] = '?';
                $resTypes .= 's';
                $resParams[] = $tier;
            }
            if (hasLeadEngineColumn($link, 'lead_reservations', 'followup_id')) {
                $resCols[] = 'followup_id';
                $resPlaceholders[] = '?';
                $resTypes .= 'i';
                $resParams[] = $followupId;
            }

            $resSql = "INSERT INTO lead_reservations (" . implode(', ', $resCols) . ") VALUES (" . implode(', ', $resPlaceholders) . ")";
            $insRes = $link->prepare($resSql);
            if (!$insRes) {
                throw new Exception("Failed to prepare insert into lead_reservations: " . $link->error . " (SQL: $resSql)");
            }
            $insRes->bind_param($resTypes, ...$resParams);
            $insRes->execute();
            $insRes->close();

            if ($source === 'TEMP') {
                $upT = $link->prepare("UPDATE " . tn('TBL_TEMP') . " SET BATCH_ASSIGNED_AT = NOW(), CALL_DIALED_TELECALLER = ? WHERE ID = ?");
                if ($upT) {
                    $upT->bind_param('ii', $userId, $leadId);
                    $upT->execute();
                    $upT->close();
                }
            } else {
                $upM = $link->prepare("UPDATE " . tn('TBL_MAIN') . " SET BATCH_ASSIGNED_AT = NOW(), MAINDATABASE_CALL_DIALED_USER = ? WHERE ID = ?");
                if ($upM) {
                    $upM->bind_param('ii', $userId, $leadId);
                    $upM->execute();
                    $upM->close();
                }
            }

            if (!empty($phone10)) {
                $upAllT = $link->prepare("UPDATE " . tn('TBL_TEMP') . " SET BATCH_ASSIGNED_AT = NOW(), CALL_DIALED_TELECALLER = ? WHERE RIGHT(REGEXP_REPLACE(CUST_MOBILE, '[^0-9]', ''), 10) = ? AND (CALL_DIALED_STATUS IS NULL OR CALL_DIALED_STATUS = '' OR CALL_DIALED_STATUS = 'Not Called' OR CALL_DIALED_STATUS = 'Pending')");
                if ($upAllT) {
                    $upAllT->bind_param('is', $userId, $phone10);
                    $upAllT->execute();
                    $upAllT->close();
                }
                $upAllM = $link->prepare("UPDATE " . tn('TBL_MAIN') . " SET BATCH_ASSIGNED_AT = NOW(), MAINDATABASE_CALL_DIALED_USER = ? WHERE RIGHT(REGEXP_REPLACE(MAINDATABASE_MOBILE, '[^0-9]', ''), 10) = ? AND (MAINDATABASE_CALL_DIALED_STATUS IS NULL OR MAINDATABASE_CALL_DIALED_STATUS = '' OR MAINDATABASE_CALL_DIALED_STATUS = 'Not Called' OR MAINDATABASE_CALL_DIALED_STATUS = 'Pending')");
                if ($upAllM) {
                    $upAllM->bind_param('is', $userId, $phone10);
                    $upAllM->execute();
                    $upAllM->close();
                }
            }

            $lead['reservation_token'] = $resToken;
            $leadsPayload[] = formatLeadForClaimPayload($link, $lead);
        }

        return [
            'success' => true,
            'batch_uuid' => $batchUuid,
            'bucket_id' => $batchUuid,
            'lease_duration_seconds' => 7200,
            'expires_at' => $expiresAt,
            'heartbeat_interval_seconds' => 600,
            'prefetch_threshold' => 3,
            'session_epoch' => $sessionEpoch,
            'total_allocated' => $totalAllocated,
            'leads' => $leadsPayload
        ];
    } finally {
        releaseTenantAllocLock($link);
    }
}

function crmConvertedPhoneSql(string $phoneExpr): string
{
    $leads = tn('TBL_LEADS');
    $main = tn('TBL_MAIN');
    return "NOT EXISTS (
        SELECT 1 FROM {$leads} ld
        WHERE ld.MOBILE IS NOT NULL AND TRIM(ld.MOBILE) <> ''
          AND RIGHT(REGEXP_REPLACE(ld.MOBILE, '[^0-9]', ''), 10) = {$phoneExpr}
    ) AND NOT EXISTS (
        SELECT 1 FROM {$leads} ld
        INNER JOIN {$main} mx ON mx.ID = ld.cust_id
        WHERE mx.MAINDATABASE_MOBILE IS NOT NULL AND TRIM(mx.MAINDATABASE_MOBILE) <> ''
          AND RIGHT(REGEXP_REPLACE(mx.MAINDATABASE_MOBILE, '[^0-9]', ''), 10) = {$phoneExpr}
    )";
}

function phoneBelongsToCrmLead(mysqli $link, string $rawPhone): bool
{
    $phone = normalize_indian_phone($rawPhone, true);
    if (!$phone) {
        return false;
    }
    $sql = "SELECT 1 FROM " . tn('TBL_LEADS') . " ld
        LEFT JOIN " . tn('TBL_MAIN') . " mx ON mx.ID = ld.cust_id
        WHERE RIGHT(REGEXP_REPLACE(COALESCE(NULLIF(ld.MOBILE, ''), mx.MAINDATABASE_MOBILE, ''), '[^0-9]', ''), 10) = ?
        LIMIT 1";
    $stmt = $link->prepare($sql);
    if (!$stmt) {
        return false;
    }
    $stmt->bind_param('s', $phone);
    $stmt->execute();
    $found = $stmt->get_result()->fetch_row() !== null;
    $stmt->close();
    return $found;
}

function withdrawPhoneFromCallingQueue(mysqli $link, string $rawPhone): void
{
    $phone = normalize_indian_phone($rawPhone, true);
    if (!$phone) {
        return;
    }
    $status = 'Lead';
    $main = $link->prepare("UPDATE " . tn('TBL_MAIN') . " SET MAINDATABASE_CALL_DIALED_STATUS = ?, BATCH_ASSIGNED_AT = NULL WHERE RIGHT(REGEXP_REPLACE(MAINDATABASE_MOBILE, '[^0-9]', ''), 10) = ? AND (MAINDATABASE_CALL_DIALED_STATUS IS NULL OR MAINDATABASE_CALL_DIALED_STATUS NOT IN ('Do Not Call', 'DND', 'Wrong Number'))");
    if ($main) {
        $main->bind_param('ss', $status, $phone);
        $main->execute();
        $main->close();
    }
    $temp = $link->prepare("UPDATE " . tn('TBL_TEMP') . " SET CALL_DIALED_STATUS = ?, BATCH_ASSIGNED_AT = NULL WHERE RIGHT(REGEXP_REPLACE(CUST_MOBILE, '[^0-9]', ''), 10) = ? AND (CALL_DIALED_STATUS IS NULL OR CALL_DIALED_STATUS NOT IN ('Do Not Call', 'DND', 'Wrong Number'))");
    if ($temp) {
        $temp->bind_param('ss', $status, $phone);
        $temp->execute();
        $temp->close();
    }
    $release = $link->prepare("UPDATE lead_reservations SET state = 'RELEASED' WHERE phone_number_10 = ? AND state IN ('RESERVED', 'DIALING')");
    if ($release) {
        $release->bind_param('s', $phone);
        $release->execute();
        $release->close();
    }
}

function callingContactSource(string $source): array
{
    return $source === 'TEMP'
        ? [tn('TBL_TEMP'), 'CUST_MOBILE', 'CALL_DIALED_STATUS', 'TEMP_UPLOAD_DATETIME']
        : [tn('TBL_MAIN'), 'MAINDATABASE_MOBILE', 'MAINDATABASE_CALL_DIALED_STATUS', 'MAINDATABASE_UPLOAD_DATETIME'];
}

function callingPhoneExpression(mysqli $link, string $table, string $alias, string $mobile): string
{
    return hasLeadEngineColumn($link, $table, 'CLEAN_MOBILE')
        ? "$alias.CLEAN_MOBILE"
        : "RIGHT(REGEXP_REPLACE($alias.$mobile, '[^0-9]', ''), 10)";
}

function callingHasUnusedNumbers(mysqli $link, ?string $phone = null): bool
{
    $blocked = $phone === null ? callingBlockedUnusedPhones($link, null, null) : null;
    foreach (['TEMP', 'MAIN'] as $source) {
        if (queryUnusedCallingNumbers($link, $source, 1, $phone, null, [], $blocked) !== []) {
            return true;
        }
    }
    return false;
}

function queueCallingExhaustionAlert(mysqli $link, string $dial): bool
{
    if (callingHasUnusedNumbers($link)) return false;

    $key = 'fresh-calls-exhausted:' . $dial;
    $settings = tn('TBL_APP_SETTINGS');
    $stmt = $link->prepare("INSERT INTO $settings (setting_key, setting_value) VALUES (?, 'pending')
        ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");
    $stmt->bind_param('s', $key);
    $stmt->execute();
    $stmt->close();
    return true;
}

function publishCallingExhaustionAlerts(mysqli $link): void
{
    $reportMode = (new mysqli_driver())->report_mode;
    try {
        mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
        require_once __DIR__ . '/notification_service.php';
        ensureNotificationSchema($link);
        noticeDeliverCallingExhaustion($link);
    } catch (Throwable $e) {
        error_log('Calling exhaustion notification: ' . $e->getMessage());
    } finally {
        mysqli_report($reportMode);
    }
}

function callingReservationEligible(mysqli $link, array $row, int $userId, ?bool $fresh = null, ?bool $poolHasUnused = null): bool
{
    $phone = $row['phone_number_10'];
    $source = $row['source'];
    $recordId = (int)$row['lead_id'];
    if (normalize_indian_phone(fetchLeadPhone($link, $source, $recordId)) !== $phone) return false;
    if ($row['priority_tier'] === 'P0') {
        return $fresh ?? callingHasUnusedNumbers($link, $phone);
    }
    if (phoneBelongsToCrmLead($link, $phone) || callingPhoneIsDnd($link, $phone)) {
        return false;
    }
    if ($row['priority_tier'] === 'P1') {
        $stmt = $link->prepare("SELECT id FROM lead_followups WHERE id = ? AND status = 'OPEN' AND contact_source = ?
            AND client_contact_id = ? AND (user_id = ? OR user_id IS NULL) AND followup_at BETWEEN '1970-01-01' AND NOW()");
        return callingQueryRows($stmt, 'isii', [(int)$row['followup_id'], $source, $recordId, $userId]) !== [];
    }
    return !($poolHasUnused ?? callingHasUnusedNumbers($link)) && callingRetryAllowed($link, $phone, $userId);
}

function completeCallingReservation(mysqli $link, int $reservationId, int $callerId, int $logId, ?string $clientCallId): void
{
    $stmt = $link->prepare("UPDATE lead_followups f JOIN lead_reservations r ON r.followup_id = f.id
        SET f.status = 'DONE', f.completed_at = NOW(), f.completed_by = ?
        WHERE r.id = ? AND r.telecaller_id = ? AND r.call_log_id IS NULL AND f.status = 'OPEN'
        AND f.followup_at <= COALESCE(r.dialing_started_at, r.reserved_at)");
    $stmt->bind_param('iii', $callerId, $reservationId, $callerId);
    $stmt->execute();
    $stmt->close();

    $stmt = $link->prepare("UPDATE lead_reservations SET state = 'COMPLETED', completed_at = NOW(), call_log_id = ?, client_call_id = ?
        WHERE id = ? AND telecaller_id = ? AND call_log_id IS NULL");
    $stmt->bind_param('isii', $logId, $clientCallId, $reservationId, $callerId);
    $stmt->execute();
    $stmt->close();
}

function releaseIneligibleCallingReservation(mysqli $link, array $reservation): void
{
    $stmt = $link->prepare("UPDATE lead_reservations SET state = 'RELEASED' WHERE id = ? AND state = 'RESERVED'");
    $stmt->bind_param('i', $reservation['id']);
    $stmt->execute();
    $released = $stmt->affected_rows === 1;
    $stmt->close();
    if (!$released) return;

    foreach (['TEMP', 'MAIN'] as $source) {
        [$table, $mobile] = callingContactSource($source);
        $number = callingPhoneExpression($link, $table, 'c', $mobile);
        $stmt = $link->prepare("UPDATE $table c SET BATCH_ASSIGNED_AT = NULL WHERE $number = ?");
        $stmt->bind_param('s', $reservation['phone_number_10']);
        $stmt->execute();
        $stmt->close();
    }
}

function callingSavedBatchPayload(mysqli $link, array $rows, int $userId): array
{
    $payload = [];
    $poolHasUnused = null;
    foreach ($rows as $row) {
        if ($row['state'] === 'RESERVED') {
            if (in_array($row['priority_tier'], ['P2', 'P3'], true)) {
                $poolHasUnused ??= callingHasUnusedNumbers($link);
            }
            if (!callingReservationEligible($link, $row, $userId, null, $poolHasUnused)) {
                releaseIneligibleCallingReservation($link, $row);
                continue;
            }
        }
        $payload[] = formatLeadForClaimPayload($link, $row);
    }
    return $payload;
}

function callingBlockedUnusedPhones(mysqli $link, ?string $phone = null, ?int $caller = null): array
{
    $blocked = [];
    $dnd = tn('TBL_DND_REGISTRY');
    $leads = tn('TBL_LEADS');
    $main = tn('TBL_MAIN');
    $followups = tn('TBL_LEAD_FOLLOWUPS');
    $calls = tn('TBL_CALL_LOGS');

    $addPhone = static function (?string $raw) use (&$blocked): void {
        $norm = normalize_indian_phone($raw);
        if ($norm !== null) {
            $blocked[$norm] = true;
        }
    };

    if ($phone !== null) {
        $stmt = $link->prepare("SELECT 1 FROM $dnd WHERE phone_number = ? LIMIT 1");
        if ($stmt && callingQueryRows($stmt, 's', [$phone]) !== []) {
            return [$phone => true];
        }
        $stmt = $link->prepare("SELECT 1 FROM $leads ld
            LEFT JOIN $main mx ON mx.ID = ld.cust_id
            WHERE (ld.MOBILE IS NOT NULL AND TRIM(ld.MOBILE) <> '' AND RIGHT(REGEXP_REPLACE(ld.MOBILE, '[^0-9]', ''), 10) = ?)
               OR (mx.MAINDATABASE_MOBILE IS NOT NULL AND TRIM(mx.MAINDATABASE_MOBILE) <> '' AND RIGHT(REGEXP_REPLACE(mx.MAINDATABASE_MOBILE, '[^0-9]', ''), 10) = ?)
            LIMIT 1");
        if ($stmt && callingQueryRows($stmt, 'ss', [$phone, $phone]) !== []) {
            return [$phone => true];
        }
        if ($caller === null) {
            $stmt = $link->prepare("SELECT 1 FROM lead_reservations WHERE phone_number_10 = ? AND (dialing_started_at IS NOT NULL OR state = 'COMPLETED') LIMIT 1");
            if ($stmt && callingQueryRows($stmt, 's', [$phone]) !== []) {
                return [$phone => true];
            }
        } else {
            $stmt = $link->prepare("SELECT 1 FROM lead_reservations WHERE phone_number_10 = ? AND (
                dialing_started_at IS NOT NULL OR state IN ('COMPLETED', 'RESERVED', 'DIALING')
                OR (telecaller_id = ? AND (reserved_at >= NOW() - INTERVAL 24 HOUR
                OR (state = 'SKIPPED' AND reserved_at >= NOW() - INTERVAL 90 DAY)))
            ) LIMIT 1");
            if ($stmt && callingQueryRows($stmt, 'si', [$phone, $caller]) !== []) {
                return [$phone => true];
            }
        }
        foreach (['TEMP', 'MAIN'] as $otherSource) {
            [$otherTable, $otherMobile] = callingContactSource($otherSource);
            $otherNumber = callingPhoneExpression($link, $otherTable, 'o', $otherMobile);
            $stmt = $link->prepare("SELECT 1 FROM $otherTable o WHERE $otherNumber = ? AND (
                o.LAST_DIALED_DATE_TIME IS NOT NULL OR o.CALL_COUNT > 0
                OR EXISTS (SELECT 1 FROM $calls cl WHERE cl.record_id = o.ID AND cl.source = '$otherSource')
                OR EXISTS (SELECT 1 FROM $followups f WHERE f.client_contact_id = o.ID AND f.contact_source = '$otherSource' AND f.status = 'OPEN')
            ) LIMIT 1");
            if ($stmt && callingQueryRows($stmt, 's', [$phone]) !== []) {
                return [$phone => true];
            }
        }
        return [];
    }

    $res = $link->query("SELECT phone_number FROM $dnd");
    if ($res) {
        while ($r = $res->fetch_row()) {
            $addPhone($r[0] ?? null);
        }
        $res->close();
    }

    $res = $link->query("SELECT ld.MOBILE, mx.MAINDATABASE_MOBILE FROM $leads ld LEFT JOIN $main mx ON mx.ID = ld.cust_id");
    if ($res) {
        while ($r = $res->fetch_row()) {
            $addPhone($r[0] ?? null);
            $addPhone($r[1] ?? null);
        }
        $res->close();
    }

    if ($caller === null) {
        $res = $link->query("SELECT DISTINCT phone_number_10 FROM lead_reservations WHERE dialing_started_at IS NOT NULL OR state = 'COMPLETED'");
        if ($res) {
            while ($r = $res->fetch_row()) {
                $addPhone($r[0] ?? null);
            }
            $res->close();
        }
    } else {
        $stmt = $link->prepare("SELECT DISTINCT phone_number_10 FROM lead_reservations WHERE
            dialing_started_at IS NOT NULL OR state IN ('COMPLETED', 'RESERVED', 'DIALING')
            OR (telecaller_id = ? AND (reserved_at >= NOW() - INTERVAL 24 HOUR
            OR (state = 'SKIPPED' AND reserved_at >= NOW() - INTERVAL 90 DAY)))");
        if ($stmt) {
            foreach (callingQueryRows($stmt, 'i', [$caller]) as $r) {
                $addPhone($r['phone_number_10'] ?? null);
            }
        }
    }

    foreach (['TEMP', 'MAIN'] as $otherSource) {
        [$otherTable, $otherMobile] = callingContactSource($otherSource);
        $otherNumber = callingPhoneExpression($link, $otherTable, 'o', $otherMobile);
        $res = $link->query("SELECT $otherNumber AS phone FROM $otherTable o WHERE
            o.LAST_DIALED_DATE_TIME IS NOT NULL OR o.CALL_COUNT > 0
            OR EXISTS (SELECT 1 FROM $calls cl WHERE cl.record_id = o.ID AND cl.source = '$otherSource')
            OR EXISTS (SELECT 1 FROM $followups f WHERE f.client_contact_id = o.ID AND f.contact_source = '$otherSource' AND f.status = 'OPEN')");
        if ($res) {
            while ($r = $res->fetch_row()) {
                $addPhone($r[0] ?? null);
            }
            $res->close();
        }
    }

    return $blocked;
}

function queryUnusedCallingNumbers(mysqli $link, string $source, int $limit, ?string $phone = null, ?int $caller = null, array $excludedPhones = [], ?array $preloadedBlocked = null): array
{
    if ($limit <= 0) {
        return [];
    }
    [$table, $mobile, $status, $uploaded] = callingContactSource($source);
    $number = callingPhoneExpression($link, $table, 'c', $mobile);
    $blocked = $preloadedBlocked ?? callingBlockedUnusedPhones($link, $phone, $caller);
    foreach ($excludedPhones as $ep) {
        $norm = normalize_indian_phone($ep);
        if ($norm !== null) {
            $blocked[$norm] = true;
        }
    }
    if ($phone !== null && isset($blocked[$phone])) {
        return [];
    }

    $where = [
        "(c.$status IS NULL OR c.$status IN ('', 'Not Called', 'Pending'))",
        'c.LAST_DIALED_DATE_TIME IS NULL',
        'COALESCE(c.CALL_COUNT, 0) = 0',
    ];
    $types = '';
    $params = [];
    if ($phone !== null) {
        $where[] = "$number = ?";
        $types .= 's';
        $params[] = $phone;
    }
    if ($caller !== null) {
        $where[] = "(c.BATCH_ASSIGNED_AT IS NULL OR c.BATCH_ASSIGNED_AT < NOW() - INTERVAL 120 MINUTE)";
    }
    $whereSql = implode(' AND ', $where);
    $order = $caller === null ? '' : "ORDER BY c.$uploaded, c.ID";
    $results = [];
    $offset = 0;
    $chunkSize = $phone !== null ? $limit : max(100, min(1000, $limit * 10));

    while (count($results) < $limit) {
        $sql = "SELECT c.ID AS lead_id, c.$mobile AS raw_mobile FROM $table c WHERE $whereSql $order LIMIT ? OFFSET ?";
        $stmt = $link->prepare($sql);
        if (!$stmt) {
            break;
        }
        $rows = callingQueryRows($stmt, $types . 'ii', array_merge($params, [$chunkSize, $offset]));
        if ($rows === []) {
            break;
        }
        foreach ($rows as $row) {
            $p = normalize_indian_phone($row['raw_mobile'] ?? null);
            if ($p === null || isset($blocked[$p])) {
                continue;
            }
            $results[] = [
                'lead_id' => (int)$row['lead_id'],
                'phone_number_10' => $p,
            ];
            if (count($results) >= $limit) {
                break;
            }
        }
        if (count($rows) < $chunkSize) {
            break;
        }
        $offset += $chunkSize;
    }
    return $results;
}

function callingQueryRows(mysqli_stmt $stmt, string $types, array $params): array
{
    $stmt->bind_param($types, ...$params);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $rows;
}

function callingRetryAllowed(mysqli $link, string $phone, int $userId): bool
{
    $calls = tn('TBL_CALL_LOGS');
    $followups = tn('TBL_LEAD_FOLLOWUPS');
    $queries = ["SELECT r.telecaller_id AS user_id, COALESCE(r.dialing_started_at, r.completed_at) AS attempted_at
        FROM lead_reservations r WHERE r.phone_number_10 = ?
        AND (r.dialing_started_at IS NOT NULL OR (r.state = 'COMPLETED' AND r.call_log_id IS NULL))"];
    foreach (['TEMP', 'MAIN'] as $source) {
        [$table, $mobile] = callingContactSource($source);
        $number = callingPhoneExpression($link, $table, 'c', $mobile);
        $open = $link->prepare("SELECT f.id FROM $table c INNER JOIN $followups f ON f.client_contact_id = c.ID
            WHERE $number = ? AND f.contact_source = '$source' AND f.status = 'OPEN' LIMIT 1");
        if (callingQueryRows($open, 's', [$phone]) !== []) return false;
        $queries[] = "SELECT cl.user_id, COALESCE(cl.dial_time, cl.call_time, cl.created_at) FROM $table c
            INNER JOIN $calls cl ON cl.record_id = c.ID AND cl.source = '$source'
            WHERE $number = ? AND NOT EXISTS (SELECT 1 FROM lead_reservations r
                WHERE r.phone_number_10 = $number AND r.call_log_id = cl.id AND r.dialing_started_at IS NOT NULL)";
    }
    $attempts = implode(' UNION ALL ', $queries);
    $stmt = $link->prepare("SELECT COUNT(*) AS total, COALESCE(MAX(user_id = ? AND attempted_at > NOW() - INTERVAL 48 HOUR), 0) AS same_caller,
            COALESCE(MAX(attempted_at >= NOW() - INTERVAL 4 HOUR), 0) AS recently_dialed
        FROM ($attempts) attempts WHERE attempted_at > NOW() - INTERVAL 30 DAY");
    $row = callingQueryRows($stmt, 'isss', [$userId, $phone, $phone, $phone])[0];
    return (int)$row['total'] < 3 && (int)$row['same_caller'] === 0 && (int)$row['recently_dialed'] === 0;
}

function queryWaterfallP1(mysqli $link, int $userId, int $limit, array $excludedPhones): array {
    $candidates = [];
    $sql = "SELECT f.id AS followup_id, f.client_contact_id, f.contact_source, f.followup_at
            FROM lead_followups f
            WHERE f.status = 'OPEN' AND f.followup_at >= '1970-01-01' AND f.followup_at <= NOW() AND (f.user_id = ? OR f.user_id IS NULL)
              AND (f.lead_id IS NULL OR f.lead_id = 0)
              AND (f.followup_at, f.id) > (?, ?)
            ORDER BY f.followup_at ASC, f.id ASC
            LIMIT 50";
    $lastDate = '1970-01-01 00:00:00';
    $lastId = 0;
    do {
        $rows = callingQueryRows($link->prepare($sql), 'isi', [$userId, $lastDate, $lastId]);
        foreach ($rows as $r) {
            $lastDate = $r['followup_at'];
            $lastId = (int)$r['followup_id'];
            $source = strtoupper((string)$r['contact_source']) === 'TEMP' ? 'TEMP' : 'MAIN';
            $leadId = (int)$r['client_contact_id'];
            if ($leadId <= 0) continue;
            $phone = normalize_indian_phone(fetchLeadPhone($link, $source, $leadId));
            if (!$phone || in_array($phone, $excludedPhones, true)) continue;
            if (phoneBelongsToCrmLead($link, $phone) || isPhoneReservedOrDnd($link, $phone, $userId, true)) continue;
            $history = $link->prepare("SELECT id FROM lead_reservations WHERE phone_number_10 = ? AND followup_id = ? AND (
                dialing_started_at >= ? OR (telecaller_id = ? AND state = 'SKIPPED' AND reserved_at >= ?)
            ) LIMIT 1");
            if (callingQueryRows($history, 'sisis', [$phone, $lastId, $lastDate, $userId, $lastDate]) !== []) continue;

            $candidates[] = [
                'source' => $source,
                'lead_id' => $leadId,
                'phone_number_10' => $phone,
                'priority_tier' => 'P1',
                'followup_id' => $lastId,
            ];
            $excludedPhones[] = $phone;
            if (count($candidates) === $limit) return $candidates;
        }
    } while (count($rows) === 50);
    return $candidates;
}

function queryWaterfallP0(mysqli $link, int $userId, int $limit, array $excludedPhones): array
{
    $candidates = [];
    $blocked = callingBlockedUnusedPhones($link, null, $userId);
    foreach (['TEMP', 'MAIN'] as $source) {
        while (count($candidates) < $limit) {
            $needed = $limit - count($candidates);
            $rows = queryUnusedCallingNumbers($link, $source, $needed, null, $userId, $excludedPhones, $blocked);
            foreach ($rows as $row) {
                $phone = $row['phone_number_10'];
                if (in_array($phone, $excludedPhones, true)) continue;
                $candidates[] = [
                    'source' => $source,
                    'lead_id' => (int)$row['lead_id'],
                    'phone_number_10' => $phone,
                    'priority_tier' => 'P0',
                ];
                $excludedPhones[] = $phone;
            }
            if (count($rows) < $needed) break;
        }
    }
    return $candidates;
}

function queryWaterfallP2(mysqli $link, int $userId, int $limit, array $excludedPhones): array
{
    return queryCallingRetries($link, $userId, $limit, $excludedPhones, 'P2');
}

function queryWaterfallP3(mysqli $link, int $userId, int $limit, array $excludedPhones): array
{
    return queryCallingRetries($link, $userId, $limit, $excludedPhones, 'P3');
}

function callingRetryBlockedPhones(mysqli $link, int $userId): array
{
    $blocked = [];
    $dnd = tn('TBL_DND_REGISTRY');
    $leads = tn('TBL_LEADS');
    $main = tn('TBL_MAIN');

    $addPhone = static function (?string $raw) use (&$blocked): void {
        $norm = normalize_indian_phone($raw);
        if ($norm !== null) {
            $blocked[$norm] = true;
        }
    };

    $res = $link->query("SELECT phone_number FROM $dnd");
    if ($res) {
        while ($r = $res->fetch_row()) {
            $addPhone($r[0] ?? null);
        }
        $res->close();
    }

    $res = $link->query("SELECT ld.MOBILE, mx.MAINDATABASE_MOBILE FROM $leads ld LEFT JOIN $main mx ON mx.ID = ld.cust_id");
    if ($res) {
        while ($r = $res->fetch_row()) {
            $addPhone($r[0] ?? null);
            $addPhone($r[1] ?? null);
        }
        $res->close();
    }

    $stmt = $link->prepare("SELECT DISTINCT phone_number_10 FROM lead_reservations WHERE
        state IN ('RESERVED', 'DIALING')
        OR (state = 'COMPLETED' AND completed_at >= NOW() - INTERVAL 4 HOUR)
        OR (telecaller_id = ? AND (reserved_at >= NOW() - INTERVAL 24 HOUR
        OR dialing_started_at > NOW() - INTERVAL 48 HOUR
        OR (state = 'SKIPPED' AND reserved_at >= NOW() - INTERVAL 90 DAY)))");
    if ($stmt) {
        foreach (callingQueryRows($stmt, 'i', [$userId]) as $r) {
            $addPhone($r['phone_number_10'] ?? null);
        }
    }

    return $blocked;
}

function queryCallingRetries(mysqli $link, int $userId, int $limit, array $excludedPhones, string $tier): array
{
    $candidates = [];
    $pageSize = max(150, $limit * 10);
    $followups = tn('TBL_LEAD_FOLLOWUPS');
    $blocked = callingRetryBlockedPhones($link, $userId);
    foreach ($excludedPhones as $ep) {
        $norm = normalize_indian_phone($ep);
        if ($norm !== null) {
            $blocked[$norm] = true;
        }
    }

    foreach (['TEMP', 'MAIN'] as $source) {
        [$table, $mobile, $status] = callingContactSource($source);
        $eligible = $tier === 'P2'
            ? "c.LAST_DIALED_DATE_TIME >= NOW() - INTERVAL 90 DAY
                AND c.LAST_DIALED_DATE_TIME < NOW() - INTERVAL 4 HOUR
                AND c.$status IN ('Ringing', 'Busy', 'Switch Off', 'Not Reachable', 'Call Later', 'Callback / Busy', 'Callback/ Busy')"
            : "c.LAST_DIALED_DATE_TIME < NOW() - INTERVAL 90 DAY
                AND (c.$status IS NULL OR c.$status NOT IN ('Lead', 'Interested', 'Enquiry', 'Sanctioned', 'Disbursed', 'Login', 'Do Not Call', 'DND', 'Wrong Number', 'Not Interested', 'Lost', 'Rejected'))";
        $sql = "SELECT c.ID, c.LAST_DIALED_DATE_TIME, c.$mobile AS raw_mobile FROM $table c
            WHERE $eligible
            AND (c.LAST_DIALED_DATE_TIME, c.ID) > (?, ?)
            AND (c.BATCH_ASSIGNED_AT IS NULL OR c.BATCH_ASSIGNED_AT < NOW() - INTERVAL 120 MINUTE)
            AND NOT EXISTS (SELECT 1 FROM $followups f WHERE f.status = 'OPEN' AND f.client_contact_id = c.ID AND f.contact_source = '$source')
            ORDER BY c.LAST_DIALED_DATE_TIME, c.ID LIMIT ?";
        $lastDialed = '1000-01-01 00:00:00';
        $lastId = 0;
        do {
            $stmt = $link->prepare($sql);
            if (!$stmt) {
                break;
            }
            $rows = callingQueryRows($stmt, 'sii', [$lastDialed, $lastId, $pageSize]);
            foreach ($rows as $row) {
                $lastDialed = $row['LAST_DIALED_DATE_TIME'];
                $lastId = (int)$row['ID'];
                $phone = normalize_indian_phone($row['raw_mobile'] ?? null);
                if ($phone === null || isset($blocked[$phone])) continue;
                $blocked[$phone] = true;
                if (isPhoneReservedOrDnd($link, $phone, $userId) || !callingRetryAllowed($link, $phone, $userId)) continue;
                $candidates[] = [
                    'source' => $source,
                    'lead_id' => $lastId,
                    'phone_number_10' => $phone,
                    'priority_tier' => $tier,
                ];
                if (count($candidates) === $limit) return $candidates;
            }
        } while (count($rows) === $pageSize);
    }
    return $candidates;
}

function fetchLeadPhone(mysqli $link, string $source, int $leadId): ?string {
    if ($source === 'TEMP') {
        $q = $link->prepare("SELECT CUST_MOBILE FROM " . tn('TBL_TEMP') . " WHERE ID = ? LIMIT 1");
    } else {
        $q = $link->prepare("SELECT MAINDATABASE_MOBILE FROM " . tn('TBL_MAIN') . " WHERE ID = ? LIMIT 1");
    }
    if (!$q) return null;
    $q->bind_param('i', $leadId);
    $q->execute();
    $row = $q->get_result()->fetch_array();
    $q->close();
    return $row ? (string)$row[0] : null;
}

function callingPhoneIsDnd(mysqli $link, string $phone): bool
{
    $stmt = $link->prepare("SELECT id FROM " . tn('TBL_DND_REGISTRY') . " WHERE phone_number = ? LIMIT 1");
    return callingQueryRows($stmt, 's', [$phone]) !== [];
}

function isDndCallStatus(string $status): bool
{
    $status = strtolower(trim($status));
    return in_array($status, ['dnd', 'do not call', 'dnc', 'dnd number', 'do not disturb', 'do_not_call', 'do_not_disturb', 'not_connected_dnd'], true)
        || str_contains($status, 'dnd') || str_contains($status, 'disturb') || str_contains($status, 'not call');
}

function isPhoneReservedOrDnd(mysqli $link, string $phone, int $userId = 0, bool $scheduled = false): bool
{
    if ($phone === '' || callingPhoneIsDnd($link, $phone)) return true;

    $active = "(state = 'DIALING' OR (state = 'RESERVED' AND expires_at > NOW()))";
    if ($scheduled) {
        $stmt = $link->prepare("SELECT id FROM lead_reservations WHERE phone_number_10 = ? AND $active LIMIT 1");
        return callingQueryRows($stmt, 's', [$phone]) !== [];
    }

    $stmt = $link->prepare("SELECT id FROM lead_reservations WHERE phone_number_10 = ? AND (
        $active OR (state = 'COMPLETED' AND completed_at >= NOW() - INTERVAL 4 HOUR)
        OR (telecaller_id = ? AND (reserved_at >= NOW() - INTERVAL 24 HOUR
            OR (state = 'SKIPPED' AND reserved_at >= NOW() - INTERVAL 90 DAY)))
    ) LIMIT 1");
    if (callingQueryRows($stmt, 'si', [$phone, $userId]) !== []) return true;

    foreach (['TEMP', 'MAIN'] as $source) {
        [$table, $mobile] = callingContactSource($source);
        $number = callingPhoneExpression($link, $table, 'c', $mobile);
        $stmt = $link->prepare("SELECT c.ID FROM $table c WHERE $number = ? AND (
            c.LAST_DIALED_DATE_TIME >= NOW() - INTERVAL 4 HOUR OR c.BATCH_ASSIGNED_AT > NOW() - INTERVAL 120 MINUTE
        ) LIMIT 1");
        if (callingQueryRows($stmt, 's', [$phone]) !== []) return true;
    }

    return false;
}

function formatLeadForClaimPayload(mysqli $link, array $lead): array {
    $source = $lead['source'];
    $leadId = (int)$lead['lead_id'];
    $name = '';
    $company = '';
    $package = '';
    $otherInfo = '';
    $lastStatus = 'Not Called';
    $scheduledTime = null;
    $callCount = 0;
    $lastCallTime = null;
    $uploadTime = null;

    if ($source === 'TEMP') {
        $q = $link->prepare("SELECT CUST_NAME, CUST_COMPANY, CUST_PACKAGE, CUST_OTHER_INFO, CALL_DIALED_STATUS, CALL_COUNT, LAST_DIALED_DATE_TIME, TEMP_UPLOAD_DATETIME FROM " . tn('TBL_TEMP') . " WHERE ID = ? LIMIT 1");
    } else {
        $q = $link->prepare("SELECT MAINDATABASE_NAME, MAINDATABASE_COMPANY, MAINDATABASE_PACKAGE, MAINDATABASE_OTHER_INFO, MAINDATABASE_CALL_DIALED_STATUS, CALL_COUNT, LAST_DIALED_DATE_TIME, MAINDATABASE_UPLOAD_DATETIME FROM " . tn('TBL_MAIN') . " WHERE ID = ? LIMIT 1");
    }

    if ($q) {
        $q->bind_param('i', $leadId);
        $q->execute();
        $row = $q->get_result()->fetch_assoc();
        $q->close();
        if ($row) {
            $name = (string)($source === 'TEMP' ? $row['CUST_NAME'] : $row['MAINDATABASE_NAME']);
            $company = (string)($source === 'TEMP' ? $row['CUST_COMPANY'] : $row['MAINDATABASE_COMPANY']);
            $package = (string)($source === 'TEMP' ? $row['CUST_PACKAGE'] : $row['MAINDATABASE_PACKAGE']);
            $otherInfo = (string)($source === 'TEMP' ? $row['CUST_OTHER_INFO'] : $row['MAINDATABASE_OTHER_INFO']);
            $lastStatus = (string)($source === 'TEMP' ? ($row['CALL_DIALED_STATUS'] ?: 'Not Called') : ($row['MAINDATABASE_CALL_DIALED_STATUS'] ?: 'Not Called'));
            $callCount = (int)($row['CALL_COUNT'] ?? 0);
            $lastCallTime = $row['LAST_DIALED_DATE_TIME'] ?? null;
            $uploadTime = $source === 'TEMP' ? ($row['TEMP_UPLOAD_DATETIME'] ?? null) : ($row['MAINDATABASE_UPLOAD_DATETIME'] ?? null);
        }
    }

    if (!empty($lead['followup_id'])) {
        $fId = (int)$lead['followup_id'];
        $fq = $link->prepare("SELECT followup_at FROM lead_followups WHERE id = ? LIMIT 1");
        if ($fq) {
            $fq->bind_param('i', $fId);
            $fq->execute();
            $fRow = $fq->get_result()->fetch_assoc();
            $fq->close();
            if ($fRow && !empty($fRow['followup_at'])) {
                $scheduledTime = (string)$fRow['followup_at'];
            }
        }
    }

    $rawPhone = $lead['phone_number_10'];
    $tier = $lead['priority_tier'];
    $tierLabels = [
        'P0' => 'Fresh Never-Called',
        'P1' => 'Due Follow-up',
        'P2' => 'Retry',
        'P3' => 'Retry'
    ];

    return [
        'id' => $leadId,
        'record_id' => $leadId,
        'lead_id' => $leadId,
        'reservation_token' => $lead['reservation_token'] ?? '',
        'priority' => $tier,
        'priority_group' => $tier,
        'priority_label' => $tierLabels[$tier] ?? $tier,
        'source' => $source,
        'name' => $name,
        'mobile' => $rawPhone,
        'formatted_mobile' => format_indian_phone($rawPhone, 'display'),
        'dial_phone' => format_indian_phone($rawPhone, 'e164'),
        'dial_uri' => format_indian_phone($rawPhone, 'dial_uri'),
        'company' => $company,
        'package' => $package,
        'other_info' => $otherInfo,
        'status' => $lastStatus,
        'last_status' => $lastStatus,
        'call_count' => $callCount,
        'last_call_time' => $lastCallTime,
        'upload_time' => $uploadTime,
        'scheduled_time' => $scheduledTime,
        'followup_id' => $lead['followup_id'] ?? null
    ];
}
