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

function leadEnginePhoneSql(mysqli $link, string $source, string $alias = ''): string
{
    $table = tn($source === 'TEMP' ? 'TBL_TEMP' : 'TBL_MAIN');
    $mobile = $source === 'TEMP' ? 'CUST_MOBILE' : 'MAINDATABASE_MOBILE';
    $prefix = $alias === '' ? '' : $alias . '.';
    if (hasLeadEngineColumn($link, $table, 'CLEAN_MOBILE')) {
        return $prefix . 'CLEAN_MOBILE';
    }
    return "RIGHT(REGEXP_REPLACE({$prefix}{$mobile}, '[^0-9]', ''), 10)";
}

function ensureLeadEngineColumn(mysqli $link, string $table, string $column, string $definition): void {
    if (!hasLeadEngineColumn($link, $table, $column)) {
        @mysqli_query($link, "ALTER TABLE `$table` ADD COLUMN `$column` $definition");
    }
}

function ensureLeadEngineSchema(mysqli $link): void {
    static $ensured = false;
    $marker = 'lead_distribution_schema_ready_20261231';
    if ($ensured || crmSchemaMarked($link, $marker)) {
        $ensured = true;
        return;
    }

    $reportMode = (new mysqli_driver())->report_mode;
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    try {
        installLeadEngineSchema($link);
        crmMarkSchema($link, $marker);
        $ensured = true;
    } finally {
        mysqli_report($reportMode);
    }
}

function installLeadEngineSchema(mysqli $link): void
{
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

    $state = $link->query("SHOW COLUMNS FROM `lead_reservations` LIKE 'state'")->fetch_assoc();
    if (strpos((string)$state['Type'], "'SKIPPED'") === false) {
        $link->query("ALTER TABLE `lead_reservations` MODIFY COLUMN `state` ENUM('RESERVED', 'DIALING', 'COMPLETED', 'EXPIRED', 'RELEASED', 'SKIPPED') NOT NULL DEFAULT 'RESERVED'");
    }
    if ($link->query("SHOW INDEX FROM `lead_reservations` WHERE Key_name = 'idx_res_caller_skip'")->num_rows === 0) {
        $link->query("ALTER TABLE `lead_reservations` ADD INDEX `idx_res_caller_skip` (`phone_number_10`, `telecaller_id`, `state`, `reserved_at`)");
    }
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
    if ($link->query("SHOW INDEX FROM `lead_reservations` WHERE Key_name = 'uniq_active_lead'")->num_rows === 0) {
        @mysqli_query($link, "UPDATE `lead_reservations` lr INNER JOIN (SELECT `source`, `lead_id`, MAX(`id`) AS keep_id FROM `lead_reservations` WHERE `state` IN ('RESERVED', 'DIALING') GROUP BY `source`, `lead_id` HAVING COUNT(*) > 1) d ON d.`source` = lr.`source` AND d.`lead_id` = lr.`lead_id` SET lr.`state` = 'RELEASED' WHERE lr.`state` IN ('RESERVED', 'DIALING') AND lr.`id` <> d.keep_id");
        @mysqli_query($link, "ALTER TABLE `lead_reservations` ADD UNIQUE KEY `uniq_active_lead` (`active_lead_key`)");
    }
}

function sweepExpiredReservations(mysqli $link): void {
    ensureLeadEngineSchema($link);

    $link->query("UPDATE lead_reservations lr
        STRAIGHT_JOIN " . tn('TBL_TEMP') . " t ON " . leadEnginePhoneSql($link, 'TEMP', 't') . " = lr.phone_number_10 COLLATE utf8mb4_general_ci
        SET t.BATCH_ASSIGNED_AT = NULL, t.CALL_DIALED_TELECALLER = NULL
        WHERE ((lr.state = 'RESERVED' AND lr.expires_at <= NOW()) OR (lr.state = 'DIALING' AND lr.expires_at <= DATE_SUB(NOW(), INTERVAL 1 HOUR)))
          AND (t.CALL_DIALED_STATUS IS NULL OR t.CALL_DIALED_STATUS = '' OR t.CALL_DIALED_STATUS = 'Not Called' OR t.CALL_DIALED_STATUS = 'Pending')");

    $link->query("UPDATE lead_reservations lr
        STRAIGHT_JOIN " . tn('TBL_MAIN') . " m ON " . leadEnginePhoneSql($link, 'MAIN', 'm') . " = lr.phone_number_10 COLLATE utf8mb4_general_ci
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
    $stmt = $link->prepare("SELECT id, state, telecaller_id, session_epoch, expires_at, lead_id, source, phone_number_10 FROM lead_reservations WHERE reservation_token = ? LIMIT 1");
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
        $stmtLock = $link->prepare("SELECT call_lock_token, dialing_started_at FROM lead_reservations WHERE id = ?");
        $stmtLock->bind_param('i', $res['id']);
        $stmtLock->execute();
        $lRow = $stmtLock->get_result()->fetch_assoc();
        $stmtLock->close();
        return [
            'success' => true,
            'call_lock_token' => $lRow['call_lock_token'],
            'reservation_token' => $reservationToken,
            'state' => 'DIALING',
            'dialing_started_at' => $lRow['dialing_started_at'],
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

    $callLockToken = 'lock_' . cnGenerateUuid();
    $up = $link->prepare("UPDATE lead_reservations SET state = 'DIALING', call_lock_token = ?, dialing_started_at = NOW(), device_id = ?, session_epoch = ? WHERE id = ?");
    $up->bind_param('ssii', $callLockToken, $deviceId, $sessionEpoch, $res['id']);
    $up->execute();
    $up->close();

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

    if ($batch['status'] !== 'ACTIVE' || strtotime($batch['expires_at']) <= time()) {
        return ['error' => 'BATCH_EXPIRED', 'code' => 409, 'message' => 'Batch lease has expired'];
    }

    $newExpiresAt = date('Y-m-d H:i:s', time() + 7200);

    $upBatch = $link->prepare("UPDATE lead_batches SET expires_at = ? WHERE id = ? AND status = 'ACTIVE' AND expires_at > NOW()");
    $upBatch->bind_param('si', $newExpiresAt, $batch['id']);
    $upBatch->execute();
    $upBatch->close();

    $renewedCount = 0;
    if (!empty($reservationTokens)) {
        $placeholders = implode(',', array_fill(0, count($reservationTokens), '?'));
        $types = 'sii' . str_repeat('s', count($reservationTokens));
        $params = array_merge([$newExpiresAt, (int)$batch['id'], $userId], $reservationTokens);

        $sql = "UPDATE lead_reservations SET expires_at = ?, last_heartbeat_at = NOW()
            WHERE batch_id = ? AND telecaller_id = ? AND state = 'RESERVED' AND expires_at > NOW()
              AND reservation_token IN ($placeholders)";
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

    foreach (['TEMP', 'MAIN'] as $source) {
        $isTemp = $source === 'TEMP';
        $table = tn($isTemp ? 'TBL_TEMP' : 'TBL_MAIN');
        $callerColumn = $isTemp ? 'CALL_DIALED_TELECALLER' : 'MAINDATABASE_CALL_DIALED_USER';
        $statusColumn = $isTemp ? 'CALL_DIALED_STATUS' : 'MAINDATABASE_CALL_DIALED_STATUS';
        $phoneExpr = leadEnginePhoneSql($link, $source, 'c');
        $clear = $link->prepare("UPDATE lead_reservations lr
            STRAIGHT_JOIN {$table} c ON {$phoneExpr} = lr.phone_number_10 COLLATE utf8mb4_general_ci
            SET c.BATCH_ASSIGNED_AT = NULL, c.{$callerColumn} = NULL
            WHERE lr.batch_id = ? AND lr.state = 'RELEASED' AND c.{$callerColumn} = lr.telecaller_id
              AND c.LAST_DIALED_DATE_TIME IS NULL AND (c.{$statusColumn} IS NULL OR c.{$statusColumn} IN ('', 'Not Called', 'Pending'))");
        $clear->bind_param('i', $batch['id']);
        $clear->execute();
        $clear->close();
    }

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
    if (!acquireTenantAllocLock($link, 8)) {
        return ['error' => 'SERVICE_UNAVAILABLE', 'code' => 503, 'message' => 'Server busy allocating leads, please retry'];
    }

    $reportMode = (new mysqli_driver())->report_mode;
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    try {
        ensureLeadEngineSchema($link);
        $link->begin_transaction();
        $result = allocateLeadBatch($link, $userId, $companyCode, $deviceId, $sessionEpoch, $claimRequestId, $batchSize, $isPrefetch, $forceFresh);
        $link->commit();
    } catch (Throwable $error) {
        $link->rollback();
        throw $error;
    } finally {
        mysqli_report($reportMode);
        releaseTenantAllocLock($link);
    }

    if (!empty($result['leads'])) {
        $result['leads'] = formatClaimLeadPayloads($link, $result['leads']);
    }
    return $result;
}

function allocateLeadBatch(
    mysqli $link,
    int $userId,
    string $companyCode,
    string $deviceId,
    int $sessionEpoch,
    string $claimRequestId,
    int $batchSize,
    bool $isPrefetch,
    bool $forceFresh
): array {
    sweepExpiredReservations($link);
    if ($batchSize < 1) $batchSize = 15;
    if ($batchSize > 30) $batchSize = 30;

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

        $resStmt = $link->prepare("SELECT reservation_token, priority_tier, source, lead_id, phone_number_10, followup_id FROM lead_reservations WHERE batch_id = ? AND state IN ('RESERVED', 'DIALING') ORDER BY id ASC");
        if ($resStmt) {
            $resStmt->bind_param('i', $existingBatch['id']);
            $resStmt->execute();
            $savedRows = $resStmt->get_result()->fetch_all(MYSQLI_ASSOC);
            $resStmt->close();
        } else {
            $savedRows = [];
        }

        if (!empty($savedRows)) {
            return [
            'success' => true,
            'batch_uuid' => $existingBatch['batch_uuid'],
            'bucket_id' => $existingBatch['batch_uuid'],
            'lease_duration_seconds' => 7200,
            'expires_at' => $existingBatch['expires_at'],
            'heartbeat_interval_seconds' => 600,
            'prefetch_threshold' => 3,
            'session_epoch' => $sessionEpoch,
            'total_allocated' => count($savedRows),
            'leads' => $savedRows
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

    if ($forceFresh) {
        releaseAllActiveBatchesForUser($link, $userId);
    }

    $allocatedP0 = null;
    if (!$isPrefetch && !$forceFresh) {
        $actBatchStmt = $link->prepare("SELECT id, batch_uuid, request_hash, expires_at, status FROM lead_batches WHERE company_code = ? AND telecaller_id = ? AND status = 'ACTIVE' AND expires_at > NOW() ORDER BY id DESC LIMIT 1");
        if ($actBatchStmt) {
            $actBatchStmt->bind_param('si', $companyCode, $userId);
            $actBatchStmt->execute();
            $activeBatch = $actBatchStmt->get_result()->fetch_assoc();
            $actBatchStmt->close();

            if ($activeBatch) {
                $actResStmt = $link->prepare("SELECT reservation_token, priority_tier, source, lead_id, phone_number_10, followup_id, state FROM lead_reservations WHERE batch_id = ? AND telecaller_id = ? AND state IN ('RESERVED', 'DIALING') ORDER BY id ASC");
                if ($actResStmt) {
                    $actResStmt->bind_param('ii', $activeBatch['id'], $userId);
                    $actResStmt->execute();
                    $savedRows = $actResStmt->get_result()->fetch_all(MYSQLI_ASSOC);
                    $actResStmt->close();

                    if (!empty($savedRows)) {
                        $leadsPayload = [];
                        $converted = batchLoadConvertedPhones($link, array_column($savedRows, 'phone_number_10'));
                        foreach ($savedRows as $r) {
                            if (isset($converted[$r['phone_number_10']])) {
                                $drop = $link->prepare("UPDATE lead_reservations SET state = 'RELEASED' WHERE reservation_token = ? AND state IN ('RESERVED', 'DIALING')");
                                if ($drop) {
                                    $token = (string)($r['reservation_token'] ?? '');
                                    $drop->bind_param('s', $token);
                                    $drop->execute();
                                    $drop->close();
                                }
                                continue;
                            }
                            $leadsPayload[] = $r;
                        }
                        if ($leadsPayload === []) {
                            $upComp = $link->prepare("UPDATE lead_batches SET status = 'COMPLETED' WHERE id = ?");
                            if ($upComp) {
                                $doneBatchId = (int)$activeBatch['id'];
                                $upComp->bind_param('i', $doneBatchId);
                                $upComp->execute();
                                $upComp->close();
                            }
                        } else {
                            $hasFreshFollowupOrDialing = array_filter($leadsPayload, static fn (array $row): bool =>
                                $row['state'] === 'DIALING' || in_array($row['priority_tier'], ['P0', 'P1'], true)
                            );
                            if ($hasFreshFollowupOrDialing === []) {
                                $allocatedP0 = queryWaterfallP0($link, $userId, $batchSize, []);
                            }
                            if (!$allocatedP0) {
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

    $allocatedP0 ??= queryWaterfallP0($link, $userId, $batchSize, []);
    foreach ($allocatedP0 as $lead) {
        $allocatedLeads[] = $lead;
        $allocatedPhones[] = $lead['phone_number_10'];
    }

    if (count($allocatedLeads) < $batchSize) {
        $needed = $batchSize - count($allocatedLeads);
        $allocatedP1 = queryWaterfallP1($link, $userId, $needed, $allocatedPhones);
        foreach ($allocatedP1 as $lead) {
            $allocatedLeads[] = $lead;
            $allocatedPhones[] = $lead['phone_number_10'];
        }
    }

    if (count($allocatedLeads) < $batchSize) {
        $needed = $batchSize - count($allocatedLeads);
        $allocatedP2 = queryWaterfallP2($link, $userId, $needed, $allocatedPhones);
        foreach ($allocatedP2 as $lead) {
            $allocatedLeads[] = $lead;
            $allocatedPhones[] = $lead['phone_number_10'];
        }
    }

    if (count($allocatedLeads) < $batchSize) {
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

    $reservationParams = [];
    foreach ($allocatedLeads as &$lead) {
        $lead['reservation_token'] = 'res_' . cnGenerateUuid();
        array_push(
            $reservationParams,
            $batchId,
            $batchUuid,
            $lead['reservation_token'],
            $companyCode,
            $userId,
            $deviceId,
            $lead['source'],
            $lead['lead_id'],
            $lead['phone_number_10'],
            $expiresAt,
            $sessionEpoch,
            $lead['priority_tier'],
            $lead['followup_id'] ?? null
        );
    }
    unset($lead);

    $valueList = implode(', ', array_fill(0, $totalAllocated, "(?, ?, ?, ?, ?, ?, ?, ?, ?, 'RESERVED', NOW(), ?, ?, ?, ?)"));
    $insRes = $link->prepare("INSERT INTO lead_reservations
        (batch_id, batch_uuid, reservation_token, company_code, telecaller_id, device_id, source, lead_id,
         phone_number_10, state, reserved_at, expires_at, session_epoch, priority_tier, followup_id)
        VALUES {$valueList}");
    $insRes->bind_param(str_repeat('isssississisi', $totalAllocated), ...$reservationParams);
    $insRes->execute();
    $insRes->close();

    foreach (['TEMP', 'MAIN'] as $source) {
        $isTemp = $source === 'TEMP';
        $table = tn($isTemp ? 'TBL_TEMP' : 'TBL_MAIN');
        $callerColumn = $isTemp ? 'CALL_DIALED_TELECALLER' : 'MAINDATABASE_CALL_DIALED_USER';
        $statusColumn = $isTemp ? 'CALL_DIALED_STATUS' : 'MAINDATABASE_CALL_DIALED_STATUS';

        $stmt = $link->prepare("UPDATE lead_reservations lr
            STRAIGHT_JOIN {$table} c ON c.ID = lr.lead_id
            SET c.BATCH_ASSIGNED_AT = lr.reserved_at, c.{$callerColumn} = lr.telecaller_id
            WHERE lr.batch_id = ? AND lr.source = ?");
        $stmt->bind_param('is', $batchId, $source);
        $stmt->execute();
        $stmt->close();

        $phoneExpr = leadEnginePhoneSql($link, $source, 'c');
        $stmt = $link->prepare("UPDATE lead_reservations lr
            STRAIGHT_JOIN {$table} c ON {$phoneExpr} = lr.phone_number_10 COLLATE utf8mb4_general_ci
            SET c.BATCH_ASSIGNED_AT = lr.reserved_at, c.{$callerColumn} = lr.telecaller_id
            WHERE lr.batch_id = ? AND (c.{$statusColumn} IS NULL OR c.{$statusColumn} IN ('', 'Not Called', 'Pending'))");
        $stmt->bind_param('i', $batchId);
        $stmt->execute();
        $stmt->close();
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
        'leads' => $allocatedLeads
    ];
}

function batchLoadConvertedPhones(mysqli $link, array $phones): array
{
    if ($phones === []) {
        return [];
    }
    $phones = array_values(array_unique($phones));
    $placeholders = implode(',', array_fill(0, count($phones), '?'));
    $leadPhone = "RIGHT(REGEXP_REPLACE(ld.MOBILE, '[^0-9]', ''), 10)";
    $mainPhone = leadEnginePhoneSql($link, 'MAIN', 'm');
    $stmt = $link->prepare("SELECT {$leadPhone} AS phone FROM " . tn('TBL_LEADS') . " ld
        WHERE {$leadPhone} IN ({$placeholders})
        UNION
        SELECT {$mainPhone} FROM " . tn('TBL_LEADS') . " ld
        JOIN " . tn('TBL_MAIN') . " m ON m.ID = ld.cust_id
        WHERE {$mainPhone} IN ({$placeholders})");
    $params = array_merge($phones, $phones);
    $stmt->bind_param(str_repeat('s', count($params)), ...$params);
    $stmt->execute();
    $converted = array_fill_keys(array_column($stmt->get_result()->fetch_all(MYSQLI_ASSOC), 'phone'), true);
    $stmt->close();
    return $converted;
}

function phoneBelongsToCrmLead(mysqli $link, string $rawPhone): bool
{
    $phone = normalize_indian_phone($rawPhone, true);
    return $phone !== null && isset(batchLoadConvertedPhones($link, [$phone])[$phone]);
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

function queryWaterfallP1(mysqli $link, int $userId, int $limit, array $excludedPhones): array {
    $candidates = [];
    $excluded = array_fill_keys($excludedPhones, true);
    $cursorAt = null;
    $cursorId = 0;
    $pageSize = 50;
    $stmt = $link->prepare("SELECT f.id, f.client_contact_id, f.contact_source, f.followup_at
        FROM lead_followups f
        WHERE f.status = 'OPEN' AND f.followup_at <= NOW() AND (f.user_id = ? OR f.user_id IS NULL)
          AND (f.lead_id IS NULL OR f.lead_id = 0)
          AND (? IS NULL OR f.followup_at > ? OR (f.followup_at = ? AND f.id > ?))
        ORDER BY f.followup_at, f.id LIMIT ?");
    $stmt->bind_param('isssii', $userId, $cursorAt, $cursorAt, $cursorAt, $cursorId, $pageSize);

    do {
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $page = [];
        foreach ($rows as $row) {
            $cursorAt = $row['followup_at'];
            $cursorId = (int)$row['id'];
            $source = strtoupper((string)$row['contact_source']) === 'TEMP' ? 'TEMP' : 'MAIN';
            $leadId = (int)$row['client_contact_id'];
            $phone = $leadId > 0 ? normalize_indian_phone(fetchLeadPhone($link, $source, $leadId), true) : null;
            if ($phone === null || isset($excluded[$phone]) || isset($page[$phone])) {
                continue;
            }
            $page[$phone] = [
                'source' => $source,
                'lead_id' => $leadId,
                'phone_number_10' => $phone,
                'priority_tier' => 'P1',
                'followup_id' => $cursorId,
            ];
        }

        $phones = array_keys($page);
        $blocked = batchCheckPhonesUnavailable($link, $phones, $userId) + batchLoadConvertedPhones($link, $phones);
        foreach (array_diff_key($page, $blocked) as $phone => $candidate) {
            $candidates[] = $candidate;
            $excluded[$phone] = true;
            if (count($candidates) >= $limit) {
                $stmt->close();
                return $candidates;
            }
        }
    } while (count($rows) === $pageSize);

    $stmt->close();
    return $candidates;
}

function cnRetryUnansweredStatuses(): array {
    return ['ringing', 'busy', 'switch off', 'not reachable'];
}

function getPhoneCallLogHistory(mysqli $link, string $cleanPhone, int $days = 90): array {
    if ($cleanPhone === '') {
        return [];
    }

    $tempIds = [];
    $qTemp = $link->prepare("SELECT ID FROM " . tn('TBL_TEMP') . " WHERE " . leadEnginePhoneSql($link, 'TEMP') . " = ?");
    if ($qTemp) {
        $qTemp->bind_param('s', $cleanPhone);
        $qTemp->execute();
        $resT = $qTemp->get_result();
        while ($row = $resT->fetch_row()) {
            $tempIds[] = (int)$row[0];
        }
        $qTemp->close();
    }

    $mainIds = [];
    $qMain = $link->prepare("SELECT ID FROM " . tn('TBL_MAIN') . " WHERE " . leadEnginePhoneSql($link, 'MAIN') . " = ?");
    if ($qMain) {
        $qMain->bind_param('s', $cleanPhone);
        $qMain->execute();
        $resM = $qMain->get_result();
        while ($row = $resM->fetch_row()) {
            $mainIds[] = (int)$row[0];
        }
        $qMain->close();
    }

    $conditions = [];
    $types = 'i';
    $params = [$days];

    if (!empty($tempIds)) {
        $ph = implode(',', array_fill(0, count($tempIds), '?'));
        $conditions[] = "(source = 'TEMP' AND record_id IN ($ph))";
        $types .= str_repeat('i', count($tempIds));
        $params = array_merge($params, $tempIds);
    }
    if (!empty($mainIds)) {
        $ph = implode(',', array_fill(0, count($mainIds), '?'));
        $conditions[] = "(source = 'MAIN' AND record_id IN ($ph))";
        $types .= str_repeat('i', count($mainIds));
        $params = array_merge($params, $mainIds);
    }

    if (empty($conditions)) {
        return [];
    }

    $sql = "SELECT user_id, call_status, call_duration, COALESCE(call_time, created_at) AS attempt_at
            FROM " . tn('TBL_CALL_LOGS') . "
            WHERE COALESCE(call_time, created_at) >= NOW() - INTERVAL ? DAY
              AND (" . implode(' OR ', $conditions) . ")
            ORDER BY COALESCE(call_time, created_at) DESC, id DESC";
    $stmt = $link->prepare($sql);
    if (!$stmt) {
        return [];
    }
    $stmt->bind_param($types, ...$params);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    return $rows;
}

function batchLoadPhoneCallLogHistory(mysqli $link, array $cleanPhones, int $days = 90): array {
    $uniquePhones = [];
    foreach ($cleanPhones as $p) {
        $p = trim((string)$p);
        if ($p !== '') {
            $uniquePhones[$p] = true;
        }
    }
    if (empty($uniquePhones)) {
        return [];
    }

    $phones = array_keys($uniquePhones);
    $historyByPhone = [];
    foreach ($phones as $p) {
        $historyByPhone[$p] = [];
    }

    $placeholders = implode(',', array_fill(0, count($phones), '?'));
    $phoneTypes = str_repeat('s', count($phones));

    $tempIdToPhone = [];
    $qTemp = $link->prepare("SELECT ID, " . leadEnginePhoneSql($link, 'TEMP') . " AS phone10 FROM " . tn('TBL_TEMP') . " WHERE " . leadEnginePhoneSql($link, 'TEMP') . " IN ($placeholders)");
    if ($qTemp) {
        $qTemp->bind_param($phoneTypes, ...$phones);
        $qTemp->execute();
        $resT = $qTemp->get_result();
        while ($row = $resT->fetch_assoc()) {
            $tid = (int)$row['ID'];
            $ph = (string)$row['phone10'];
            if ($tid > 0 && isset($historyByPhone[$ph])) {
                $tempIdToPhone[$tid] = $ph;
            }
        }
        $qTemp->close();
    }

    $mainIdToPhone = [];
    $qMain = $link->prepare("SELECT ID, " . leadEnginePhoneSql($link, 'MAIN') . " AS phone10 FROM " . tn('TBL_MAIN') . " WHERE " . leadEnginePhoneSql($link, 'MAIN') . " IN ($placeholders)");
    if ($qMain) {
        $qMain->bind_param($phoneTypes, ...$phones);
        $qMain->execute();
        $resM = $qMain->get_result();
        while ($row = $resM->fetch_assoc()) {
            $mid = (int)$row['ID'];
            $ph = (string)$row['phone10'];
            if ($mid > 0 && isset($historyByPhone[$ph])) {
                $mainIdToPhone[$mid] = $ph;
            }
        }
        $qMain->close();
    }

    $conditions = [];
    $types = 'i';
    $params = [$days];

    if (!empty($tempIdToPhone)) {
        $tempIds = array_keys($tempIdToPhone);
        $phT = implode(',', array_fill(0, count($tempIds), '?'));
        $conditions[] = "(source = 'TEMP' AND record_id IN ($phT))";
        $types .= str_repeat('i', count($tempIds));
        $params = array_merge($params, $tempIds);
    }
    if (!empty($mainIdToPhone)) {
        $mainIds = array_keys($mainIdToPhone);
        $phM = implode(',', array_fill(0, count($mainIds), '?'));
        $conditions[] = "(source = 'MAIN' AND record_id IN ($phM))";
        $types .= str_repeat('i', count($mainIds));
        $params = array_merge($params, $mainIds);
    }

    if (empty($conditions)) {
        return $historyByPhone;
    }

    $sql = "SELECT source, record_id, user_id, call_status, call_duration, COALESCE(call_time, created_at) AS attempt_at
            FROM " . tn('TBL_CALL_LOGS') . "
            WHERE COALESCE(call_time, created_at) >= NOW() - INTERVAL ? DAY
              AND (" . implode(' OR ', $conditions) . ")
            ORDER BY COALESCE(call_time, created_at) DESC, id DESC";
    $stmt = $link->prepare($sql);
    if (!$stmt) {
        return $historyByPhone;
    }
    $stmt->bind_param($types, ...$params);
    $stmt->execute();
    $resLogs = $stmt->get_result();
    while ($row = $resLogs->fetch_assoc()) {
        $rid = (int)$row['record_id'];
        $ph = ($row['source'] === 'TEMP') ? ($tempIdToPhone[$rid] ?? '') : ($mainIdToPhone[$rid] ?? '');
        if ($ph !== '' && isset($historyByPhone[$ph])) {
            $historyByPhone[$ph][] = [
                'user_id' => $row['user_id'],
                'call_status' => $row['call_status'],
                'call_duration' => $row['call_duration'],
                'attempt_at' => $row['attempt_at']
            ];
        }
    }
    $stmt->close();

    return $historyByPhone;
}

function batchCheckPhonesUnavailable(mysqli $link, array $cleanPhones, int $currentUserId): array {
    $uniquePhones = [];
    foreach ($cleanPhones as $p) {
        $p = trim((string)$p);
        if ($p !== '') {
            $uniquePhones[$p] = true;
        }
    }
    if (empty($uniquePhones)) {
        return [];
    }

    $phones = array_keys($uniquePhones);
    $placeholders = implode(',', array_fill(0, count($phones), '?'));
    $phoneTypes = str_repeat('s', count($phones));
    $unavailable = [];

    $dndQ = $link->prepare("SELECT DISTINCT phone_number COLLATE utf8mb4_general_ci AS phone10 FROM " . tn('TBL_DND_REGISTRY') . " WHERE phone_number IN ($placeholders)");
    if ($dndQ) {
        $dndQ->bind_param($phoneTypes, ...$phones);
        $dndQ->execute();
        $res = $dndQ->get_result();
        while ($row = $res->fetch_row()) {
            $unavailable[(string)$row[0]] = true;
        }
        $dndQ->close();
    }

    $resConds = "(state IN ('RESERVED', 'DIALING') AND (state = 'DIALING' OR expires_at > NOW()))"
        . " OR (state IN ('COMPLETED', 'DIALING') AND (dialing_started_at >= NOW() - INTERVAL 12 HOUR OR completed_at >= NOW() - INTERVAL 12 HOUR))";
    $resTypes = $phoneTypes;
    $resParams = $phones;
    if ($currentUserId > 0) {
        $resConds .= " OR (telecaller_id = ? AND state = 'SKIPPED' AND reserved_at >= NOW() - INTERVAL 90 DAY)"
            . " OR (telecaller_id = ? AND reserved_at >= NOW() - INTERVAL 24 HOUR)";
        $resTypes .= 'ii';
        $resParams[] = $currentUserId;
        $resParams[] = $currentUserId;
    }
    $resQ = $link->prepare("SELECT DISTINCT phone_number_10 COLLATE utf8mb4_general_ci AS phone10 FROM lead_reservations WHERE phone_number_10 IN ($placeholders) AND ($resConds)");
    if ($resQ) {
        $resQ->bind_param($resTypes, ...$resParams);
        $resQ->execute();
        $res = $resQ->get_result();
        while ($row = $res->fetch_row()) {
            $unavailable[(string)$row[0]] = true;
        }
        $resQ->close();
    }

    $mainQ = $link->prepare("SELECT DISTINCT " . leadEnginePhoneSql($link, 'MAIN') . " AS phone10 FROM " . tn('TBL_MAIN') . " WHERE " . leadEnginePhoneSql($link, 'MAIN') . " IN ($placeholders) AND ((LAST_DIALED_DATE_TIME IS NOT NULL AND LAST_DIALED_DATE_TIME >= NOW() - INTERVAL 12 HOUR) OR (BATCH_ASSIGNED_AT IS NOT NULL AND BATCH_ASSIGNED_AT > NOW() - INTERVAL 120 MINUTE))");
    if ($mainQ) {
        $mainQ->bind_param($phoneTypes, ...$phones);
        $mainQ->execute();
        $res = $mainQ->get_result();
        while ($row = $res->fetch_row()) {
            $unavailable[(string)$row[0]] = true;
        }
        $mainQ->close();
    }

    $tempQ = $link->prepare("SELECT DISTINCT " . leadEnginePhoneSql($link, 'TEMP') . " AS phone10 FROM " . tn('TBL_TEMP') . " WHERE " . leadEnginePhoneSql($link, 'TEMP') . " IN ($placeholders) AND ((LAST_DIALED_DATE_TIME IS NOT NULL AND LAST_DIALED_DATE_TIME >= NOW() - INTERVAL 12 HOUR) OR (BATCH_ASSIGNED_AT IS NOT NULL AND BATCH_ASSIGNED_AT > NOW() - INTERVAL 120 MINUTE))");
    if ($tempQ) {
        $tempQ->bind_param($phoneTypes, ...$phones);
        $tempQ->execute();
        $res = $tempQ->get_result();
        while ($row = $res->fetch_row()) {
            $unavailable[(string)$row[0]] = true;
        }
        $tempQ->close();
    }

    return $unavailable;
}

function isPhoneEligibleFromHistory(array $history, int $currentUserId, string $tier = 'P2'): bool {
    if ($tier === 'P1') {
        return true;
    }

    if (empty($history)) {
        return true;
    }

    $now = time();
    $twelveHoursAgo = $now - 43200;
    $fortyEightHoursAgo = $now - 172800;
    $monthStartTs = strtotime(date('Y-m-01 00:00:00', $now));

    $latestAnyTs = strtotime((string)($history[0]['attempt_at'] ?? ''));
    if ($latestAnyTs !== false && $latestAnyTs >= $twelveHoursAgo) {
        return false;
    }

    $unansweredStatuses = cnRetryUnansweredStatuses();
    $unanswered = [];
    $unansweredLast48h = 0;
    $unansweredThisMonth = 0;
    $previousCallers = [];
    $latestUnansweredTs = null;

    foreach ($history as $row) {
        $status = strtolower(trim((string)($row['call_status'] ?? '')));
        $duration = (int)($row['call_duration'] ?? 0);
        if ($duration === 0 && in_array($status, $unansweredStatuses, true)) {
            $unanswered[] = $row;
            $ts = strtotime((string)($row['attempt_at'] ?? ''));
            if ($ts !== false) {
                if ($latestUnansweredTs === null || $ts > $latestUnansweredTs) {
                    $latestUnansweredTs = $ts;
                }
                if ($ts >= $fortyEightHoursAgo) {
                    $unansweredLast48h++;
                }
                if ($monthStartTs !== false && $ts >= $monthStartTs) {
                    $unansweredThisMonth++;
                }
            }
            $uid = (int)($row['user_id'] ?? 0);
            if ($uid > 0) {
                $previousCallers[$uid] = true;
            }
        }
    }

    if ($unansweredThisMonth >= 3) {
        return false;
    }

    if ($unansweredLast48h >= 3) {
        return false;
    }

    if ($tier !== 'P2') {
        return true;
    }

    if (count($unanswered) >= 6) {
        return false;
    }

    if (count($unanswered) >= 3) {
        if ($latestUnansweredTs !== null && $latestUnansweredTs > $fortyEightHoursAgo) {
            return false;
        }
        if ($currentUserId > 0 && isset($previousCallers[$currentUserId])) {
            return false;
        }
    }

    return true;
}

function isPhoneEligibleForRetry(mysqli $link, string $cleanPhone, int $currentUserId, string $tier = 'P2'): bool {
    if ($tier === 'P1') {
        return true;
    }

    $history = getPhoneCallLogHistory($link, $cleanPhone, 90);
    return isPhoneEligibleFromHistory($history, $currentUserId, $tier);
}

function queryWaterfallP0(mysqli $link, int $userId, int $limit, array $excludedPhones): array {
    return queryContactWaterfallTier($link, $userId, $limit, $excludedPhones, 'P0');
}

function queryWaterfallP2(mysqli $link, int $userId, int $limit, array $excludedPhones): array {
    return queryContactWaterfallTier($link, $userId, $limit, $excludedPhones, 'P2');
}

function queryWaterfallP3(mysqli $link, int $userId, int $limit, array $excludedPhones): array {
    return queryContactWaterfallTier($link, $userId, $limit, $excludedPhones, 'P3');
}

function freshCallingContactSql(mysqli $link, string $source, string $alias): string
{
    $isTemp = $source === 'TEMP';
    $table = tn($isTemp ? 'TBL_TEMP' : 'TBL_MAIN');
    $status = $isTemp ? 'CALL_DIALED_STATUS' : 'MAINDATABASE_CALL_DIALED_STATUS';
    $legacyDialTime = $isTemp ? 'TEMP_LAST_CALLED_AT' : 'MAINDATABASE_CALL_DIAL_TIME';
    $filter = "({$alias}.{$status} IS NULL OR {$alias}.{$status} IN ('', 'Not Called', 'Pending'))
        AND ({$alias}.LAST_DIALED_DATE_TIME IS NULL OR {$alias}.LAST_DIALED_DATE_TIME < '1000-01-01')";
    if (hasLeadEngineColumn($link, $table, 'CALL_COUNT')) {
        $filter .= " AND ({$alias}.CALL_COUNT IS NULL OR {$alias}.CALL_COUNT = 0)";
    }
    if (hasLeadEngineColumn($link, $table, $legacyDialTime)) {
        $filter .= " AND ({$alias}.{$legacyDialTime} IS NULL OR {$alias}.{$legacyDialTime} < '1000-01-01')";
    }
    return $filter;
}

function queryContactWaterfallTier(mysqli $link, int $userId, int $limit, array $excludedPhones, string $tier): array
{
    $candidates = [];
    $excluded = array_fill_keys($excludedPhones, true);
    $pageSize = $tier === 'P0' ? max(40, $limit * 3) : max(150, $limit * 10);
    $callLogs = tn('TBL_CALL_LOGS');

    foreach (['TEMP', 'MAIN'] as $source) {
        $isTemp = $source === 'TEMP';
        $table = tn($isTemp ? 'TBL_TEMP' : 'TBL_MAIN');
        $mobile = $isTemp ? 'CUST_MOBILE' : 'MAINDATABASE_MOBILE';
        $status = $isTemp ? 'CALL_DIALED_STATUS' : 'MAINDATABASE_CALL_DIALED_STATUS';
        $orderColumn = 'LAST_DIALED_DATE_TIME';

        if ($tier === 'P0') {
            $orderColumn = $isTemp ? 'TEMP_UPLOAD_DATETIME' : 'MAINDATABASE_UPLOAD_DATETIME';
            $tierFilter = freshCallingContactSql($link, $source, 'c');
        } elseif ($tier === 'P2') {
            $tierFilter = "c.LAST_DIALED_DATE_TIME >= NOW() - INTERVAL 90 DAY
                AND c.LAST_DIALED_DATE_TIME < NOW() - INTERVAL 12 HOUR
                AND c.{$status} IN ('Ringing', 'Busy', 'Switch Off', 'Not Reachable', 'Call Later', 'Callback / Busy')"
                . (hasLeadEngineColumn($link, $table, 'CALL_COUNT') ? " AND c.CALL_COUNT >= 1" : "");
        } else {
            $tierFilter = "c.LAST_DIALED_DATE_TIME < NOW() - INTERVAL 90 DAY
                AND (c.{$status} IS NULL OR c.{$status} NOT IN ('Lead', 'Interested', 'Enquiry', 'Sanctioned', 'Disbursed', 'Login', 'Do Not Call', 'DND', 'Wrong Number', 'Not Interested', 'Lost', 'Rejected'))";
        }

        $cursor = null;
        do {
            $cursorFilter = '';
            $params = [$source];
            $types = 's';
            if ($cursor !== null) {
                $cursorId = (int)$cursor['ID'];
                $cursorDate = $cursor['queue_order'];
                if ($cursorDate === null) {
                    $cursorFilter = "AND ((c.{$orderColumn} IS NULL AND c.ID > ?) OR c.{$orderColumn} IS NOT NULL)";
                    $params[] = $cursorId;
                    $types .= 'i';
                } else {
                    $cursorFilter = "AND (c.{$orderColumn} > ? OR (c.{$orderColumn} = ? AND c.ID > ?))";
                    array_push($params, $cursorDate, $cursorDate, $cursorId);
                    $types .= 'ssi';
                }
            }
            $params[] = $pageSize;

            $pageSql = "SELECT c.ID, c.{$mobile} AS mobile, c.{$orderColumn} AS queue_order
                FROM {$table} c
                WHERE {$tierFilter}
                  AND (c.BATCH_ASSIGNED_AT IS NULL OR c.BATCH_ASSIGNED_AT < NOW() - INTERVAL 120 MINUTE)
                  AND NOT EXISTS (SELECT 1 FROM lead_followups f WHERE f.status = 'OPEN' AND f.client_contact_id = c.ID AND f.contact_source = ?)
                  {$cursorFilter}
                ORDER BY c.{$orderColumn}, c.ID
                LIMIT ?";
            if ($tier === 'P0') {
                $pageSql = "SELECT page.*, EXISTS (
                    SELECT 1 FROM {$callLogs} cl WHERE cl.record_id = page.ID AND cl.source = ?
                ) AS has_call_log
                FROM ({$pageSql}) page
                ORDER BY page.queue_order, page.ID";
                array_unshift($params, $source);
                $types = 's' . $types;
            }
            $stmt = $link->prepare($pageSql);
            $stmt->bind_param($types . 'i', ...$params);
            $stmt->execute();
            $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
            $stmt->close();
            $cursor = end($rows);

            $page = [];
            foreach ($rows as $row) {
                if (!empty($row['has_call_log'])) {
                    continue;
                }
                $phone = normalize_indian_phone((string)$row['mobile'], true);
                if ($phone !== null && !isset($excluded[$phone])) {
                    $page[$phone] ??= (int)$row['ID'];
                }
            }

            $phones = array_keys($page);
            $blocked = batchCheckPhonesUnavailable($link, $phones, $userId) + batchLoadConvertedPhones($link, $phones);
            $available = array_diff_key($page, $blocked);
            $histories = $tier === 'P0' ? [] : batchLoadPhoneCallLogHistory($link, array_keys($available));

            foreach ($available as $phone => $leadId) {
                if ($tier !== 'P0' && !isPhoneEligibleFromHistory($histories[$phone] ?? [], $userId, $tier)) {
                    continue;
                }
                $candidates[] = [
                    'source' => $source,
                    'lead_id' => $leadId,
                    'phone_number_10' => (string)$phone,
                    'priority_tier' => $tier,
                ];
                $excluded[$phone] = true;
                if (count($candidates) >= $limit) {
                    return $candidates;
                }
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

function isPhoneReservedOrDnd(mysqli $link, string $cleanPhone, int $currentUserId = 0): bool {
    return $cleanPhone === '' || isset(batchCheckPhonesUnavailable($link, [$cleanPhone], $currentUserId)[$cleanPhone]);
}

function formatClaimLeadPayloads(mysqli $link, array $leads): array
{
    $contacts = [];
    foreach (['TEMP', 'MAIN'] as $source) {
        $ids = [];
        foreach ($leads as $lead) {
            if ($lead['source'] === $source) {
                $ids[] = (int)$lead['lead_id'];
            }
        }
        if ($ids === []) {
            continue;
        }

        $table = tn($source === 'TEMP' ? 'TBL_TEMP' : 'TBL_MAIN');
        $columns = $source === 'TEMP'
            ? 'CUST_NAME AS name, CUST_COMPANY AS company, CUST_PACKAGE AS package, CUST_OTHER_INFO AS other_info,
               CALL_DIALED_STATUS AS call_status, TEMP_UPLOAD_DATETIME AS upload_time'
            : 'MAINDATABASE_NAME AS name, MAINDATABASE_COMPANY AS company, MAINDATABASE_PACKAGE AS package,
               MAINDATABASE_OTHER_INFO AS other_info, MAINDATABASE_CALL_DIALED_STATUS AS call_status,
               MAINDATABASE_UPLOAD_DATETIME AS upload_time';
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $link->prepare("SELECT ID, {$columns}, CALL_COUNT, LAST_DIALED_DATE_TIME FROM {$table} WHERE ID IN ({$placeholders})");
        $stmt->bind_param(str_repeat('i', count($ids)), ...$ids);
        $stmt->execute();
        foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $contact) {
            $contacts[$source][$contact['ID']] = $contact;
        }
        $stmt->close();
    }

    $followups = [];
    $ids = array_values(array_filter(array_column($leads, 'followup_id')));
    if ($ids !== []) {
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $link->prepare("SELECT id, followup_at FROM lead_followups WHERE id IN ({$placeholders})");
        $stmt->bind_param(str_repeat('i', count($ids)), ...$ids);
        $stmt->execute();
        $followups = array_column($stmt->get_result()->fetch_all(MYSQLI_ASSOC), 'followup_at', 'id');
        $stmt->close();
    }

    return array_map(
        static fn (array $lead): array => formatLeadForClaimPayload(
            $lead,
            $contacts[$lead['source']][$lead['lead_id']] ?? [],
            $followups[$lead['followup_id'] ?? 0] ?? null
        ),
        $leads
    );
}

function formatLeadForClaimPayload(array $lead, array $contact, ?string $scheduledTime): array {
    $source = $lead['source'];
    $leadId = (int)$lead['lead_id'];
    $name = (string)($contact['name'] ?? '');
    $company = (string)($contact['company'] ?? '');
    $package = (string)($contact['package'] ?? '');
    $otherInfo = (string)($contact['other_info'] ?? '');
    $lastStatus = (string)(($contact['call_status'] ?? '') ?: 'Not Called');
    $callCount = (int)($contact['CALL_COUNT'] ?? 0);
    $lastCallTime = $contact['LAST_DIALED_DATE_TIME'] ?? null;
    $uploadTime = $contact['upload_time'] ?? null;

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
