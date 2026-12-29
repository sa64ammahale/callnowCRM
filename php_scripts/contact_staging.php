<?php

require_once __DIR__ . '/phone_helper.php';

function stagingQuery(mysqli $link, string $sql, string $types = '', array $values = []): mysqli_stmt
{
    $stmt = $link->prepare($sql);
    if (!$stmt || ($types !== '' && !$stmt->bind_param($types, ...$values)) || !$stmt->execute()) {
        throw new RuntimeException($stmt ? $stmt->error : $link->error, $stmt ? $stmt->errno : $link->errno);
    }
    return $stmt;
}

function stagingLock(mysqli $link, string $key): string
{
    $name = stagingQuery($link, "SELECT CONCAT('staging:', SHA1(CONCAT(DATABASE(), ':', ?))) AS name", 's', [$key])
        ->get_result()->fetch_assoc()['name'];
    $row = stagingQuery($link, 'SELECT GET_LOCK(?, 10) AS acquired', 's', [$name])->get_result()->fetch_assoc();
    if ((int)$row['acquired'] !== 1) {
        throw new RuntimeException('The number is currently being processed. Please retry.');
    }
    return $name;
}

function stagingUnlock(mysqli $link, string $name): void
{
    stagingQuery($link, 'SELECT RELEASE_LOCK(?)', 's', [$name])->close();
}

function ensureContactStagingSchema(mysqli $link): void
{
    static $ready = [];
    $db = $link->query('SELECT DATABASE()')->fetch_row()[0];
    if (isset($ready[$db]) || (function_exists('crmSchemaMarked') && crmSchemaMarked($link, 'contact_staging_20261222'))) {
        $ready[$db] = true;
        return;
    }
    $lock = stagingLock($link, 'schema');
    try {
        $temp = tn('TBL_TEMP');
        $main = tn('TBL_MAIN');
        $uniqueMain = stagingQuery($link, "SELECT INDEX_NAME FROM information_schema.STATISTICS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND NON_UNIQUE = 0
            GROUP BY INDEX_NAME HAVING COUNT(*) = 1 AND MIN(COLUMN_NAME) = 'MAINDATABASE_MOBILE'",
            's', [$main])->get_result()->fetch_assoc();
        if (!$uniqueMain && !$link->query("ALTER TABLE $main ADD UNIQUE INDEX idx_main_mobile_unique (MAINDATABASE_MOBILE)")) {
            throw new RuntimeException('Main mobile numbers must be unique before contact staging can be enabled.');
        }
        $indexes = stagingQuery($link, "SELECT INDEX_NAME, MIN(NON_UNIQUE) AS non_unique
            FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?
            GROUP BY INDEX_NAME HAVING COUNT(*) = 1 AND MIN(COLUMN_NAME) = 'CUST_MOBILE'", 's', [$temp])->get_result();
        $changes = [];
        $hasRegular = false;
        while ($index = $indexes->fetch_assoc()) {
            if ((int)$index['non_unique'] === 0) {
                $changes[] = 'DROP INDEX `' . str_replace('`', '``', $index['INDEX_NAME']) . '`';
            } elseif ($index['INDEX_NAME'] === 'idx_staging_mobile') {
                $hasRegular = true;
            }
        }
        if (!$hasRegular) {
            $changes[] = 'ADD INDEX idx_staging_mobile (CUST_MOBILE)';
        }
        if ($changes && !$link->query("ALTER TABLE `$temp` " . implode(', ', $changes))) {
            throw new RuntimeException($link->error);
        }
        if (!$link->query("CREATE TABLE IF NOT EXISTS temporary_contact_transfers (
            temporary_id INT NOT NULL PRIMARY KEY, main_id INT NOT NULL,
            transferred_by INT NOT NULL, transferred_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            created_main TINYINT NOT NULL, KEY idx_transfer_main (main_id)
        ) ENGINE=InnoDB") || !$link->query("CREATE TABLE IF NOT EXISTS contact_import_rows (
            task_id VARCHAR(64) NOT NULL, row_number INT NOT NULL, outcome VARCHAR(32) NOT NULL,
            PRIMARY KEY (task_id, row_number), created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY idx_import_created (created_at)
        ) ENGINE=InnoDB")) {
            throw new RuntimeException($link->error);
        }
        if (function_exists('crmMarkSchema')) {
            crmMarkSchema($link, 'contact_staging_20261222');
        }
        $ready[$db] = true;
    } finally {
        stagingUnlock($link, $lock);
    }
}

function stagingCounts(mysqli $link, string $mobile): array
{
    $result = stagingQuery($link, 'SELECT
        (SELECT COUNT(*) FROM ' . tn('TBL_TEMP') . ' WHERE CUST_MOBILE = ?) AS temporary,
        (SELECT COUNT(*) FROM ' . tn('TBL_MAIN') . ' WHERE MAINDATABASE_MOBILE = ?) AS main',
        'ss', [$mobile, $mobile])->get_result()->fetch_assoc();
    return ['temporary' => (int)$result['temporary'], 'main' => (int)$result['main']];
}

function stagingImportContact(mysqli $link, array $contact, string $target, ?bool $approveDuplicate, int $userId,
    ?string $taskId = null, int $rowNumber = 0, ?string $originalName = null): array
{
    $mobile = $contact['mobile'];
    ensureDataProtectionSchema($link);
    if (function_exists('ensureActivityActorNameColumn')) {
        ensureActivityActorNameColumn($link);
    }
    $lock = stagingLock($link, $mobile);
    try {
        $link->begin_transaction();
        if ($taskId !== null) {
            $receipt = stagingQuery($link, 'SELECT outcome FROM contact_import_rows WHERE task_id = ? AND row_number = ?',
                'si', [$taskId, $rowNumber])->get_result()->fetch_assoc();
            if ($receipt) {
                $link->commit();
                return ['outcome' => $receipt['outcome']];
            }
        }
        $counts = stagingCounts($link, $mobile);
        $needsApproval = $target !== 'main' && ($counts['temporary'] > 0 || ($target === 'both' && $counts['main'] > 0));
        if ($needsApproval && $approveDuplicate === null) {
            $link->rollback();
            return ['outcome' => 'confirm', 'counts' => $counts];
        }

        $name = $contact['name'];
        $company = $contact['company'];
        $package = $contact['package'];
        $other = $contact['other'];
        $dnd = stagingQuery($link, 'SELECT id FROM ' . tn('TBL_DND_REGISTRY') . ' WHERE phone_number = ? LIMIT 1',
            's', [$mobile])->get_result()->fetch_assoc();
        $mainId = $tempId = 0;
        if (!$dnd && $target !== 'temporary' && !$counts['main'] && !$counts['temporary']) {
            $mainId = stagingQuery($link, 'INSERT INTO ' . tn('TBL_MAIN') . '
                (MAINDATABASE_NAME, MAINDATABASE_MOBILE, MAINDATABASE_COMPANY, MAINDATABASE_PACKAGE,
                MAINDATABASE_OTHER_INFO, MAINDATABASE_CALL_DIALED_USER, MAINDATABASE_UPLOAD_DATETIME)
                VALUES (?, ?, ?, ?, ?, ?, NOW()) ON DUPLICATE KEY UPDATE ID = ID',
                'sssssi', [$name, $mobile, $company, $package, $other, $userId])->insert_id;
        }
        if (!$dnd && $target !== 'main' && (!$needsApproval || $approveDuplicate)) {
            $tempId = stagingQuery($link, 'INSERT INTO ' . tn('TBL_TEMP') . '
                (CUST_NAME, CUST_MOBILE, CUST_COMPANY, CUST_PACKAGE, CUST_OTHER_INFO,
                CALL_DIALED_TELECALLER, TEMP_UPLOAD_DATETIME) VALUES (?, ?, ?, ?, ?, ?, NOW())',
                'sssssi', [$name, $mobile, $company, $package, $other, $userId])->insert_id;
        }
        $outcome = match (true) {
            (bool)$dnd => 'dnd',
            $mainId > 0 && $tempId > 0 => 'both',
            $mainId > 0 => 'main',
            $tempId > 0 && $needsApproval => 'approved_duplicate',
            $tempId > 0 => 'temporary',
            !$counts['main'] && $counts['temporary'] > 0 && $target === 'main' => 'staged',
            default => 'skipped',
        };
        if ($taskId !== null) {
            stagingQuery($link, 'INSERT INTO contact_import_rows (task_id, row_number, outcome) VALUES (?, ?, ?)',
                'sis', [$taskId, $rowNumber, $outcome])->close();
        }
        if ($mainId || $tempId) {
            $consent = dpdpRecordConsent($link, true, $taskId === null ? 'MANUAL_ADD' : 'CSV_UPLOAD',
                $originalName ?? (string)($mainId ?: $tempId), $userId, (int)($mainId > 0) + (int)($tempId > 0), $mobile);
            if (empty($consent['ok'])) {
                throw new RuntimeException('Could not record consent.');
            }
        }
        $link->commit();
        return ['outcome' => $outcome, 'main_id' => $mainId, 'temporary_id' => $tempId];
    } catch (Throwable $e) {
        $link->rollback();
        throw $e;
    } finally {
        stagingUnlock($link, $lock);
    }
}

function transferStagedContact(mysqli $link, int $temporaryId, int $userId, ?array &$errorDetails = null): string
{
    $temp = tn('TBL_TEMP');
    $main = tn('TBL_MAIN');
    $calls = tn('TBL_CALL_LOGS');
    static $callsHasUpdatedAt = [];
    $dbKey = (string)($link->query('SELECT DATABASE()')->fetch_row()[0] ?? '');
    if (!array_key_exists($dbKey, $callsHasUpdatedAt)) {
        $colCheck = $link->query("SHOW COLUMNS FROM $calls LIKE 'updated_at'");
        $callsHasUpdatedAt[$dbKey] = $colCheck && $colCheck->num_rows > 0;
        if ($colCheck instanceof mysqli_result) {
            $colCheck->close();
        }
    }
    $preserveUpdatedAt = $callsHasUpdatedAt[$dbKey] ? ', updated_at = updated_at' : '';
    $phoneRow = stagingQuery($link, "SELECT CUST_MOBILE FROM $temp WHERE ID = ?", 'i', [$temporaryId])
        ->get_result()->fetch_assoc();
    $mobile = normalize_indian_phone($phoneRow['CUST_MOBILE'] ?? null);
    if ($phoneRow && $mobile === null) {
        return 'failed';
    }
    $lock = stagingLock($link, $mobile ?? "transfer:$temporaryId");
    try {
        $link->begin_transaction();
        $row = stagingQuery($link, "SELECT CUST_MOBILE, CUST_NAME, CUST_COMPANY, CUST_PACKAGE, CUST_OTHER_INFO,
            CALL_DIALED_STATUS, CALL_DIALED_TELECALLER, LAST_DIALED_DATE_TIME, LAST_CONNECTED_PERIOD, CALL_COUNT
            FROM $temp WHERE ID = ? FOR UPDATE", 'i', [$temporaryId])
            ->get_result()->fetch_assoc();
        if (!$row) {
            $previous = stagingQuery($link, 'SELECT created_main FROM temporary_contact_transfers WHERE temporary_id = ?',
                'i', [$temporaryId])->get_result()->fetch_assoc();
            $link->commit();
            return $previous ? ((int)$previous['created_main'] ? 'created' : 'linked') : 'missing';
        }
        if (normalize_indian_phone($row['CUST_MOBILE']) !== $mobile || $mobile === null) {
            $link->rollback();
            return 'deferred';
        }
        $active = stagingQuery($link, "SELECT id FROM lead_reservations
            WHERE source = 'TEMP' AND lead_id = ? AND state IN ('RESERVED', 'DIALING')
            AND ((state = 'RESERVED' AND expires_at > NOW()) OR (state = 'DIALING' AND expires_at > NOW() - INTERVAL 1 HOUR)) LIMIT 1", 'i', [$temporaryId])->get_result()->fetch_assoc();
        if ($active) {
            $link->rollback();
            return 'deferred';
        }
        $insert = stagingQuery($link, "INSERT INTO $main
            (MAINDATABASE_NAME, MAINDATABASE_MOBILE, MAINDATABASE_COMPANY, MAINDATABASE_PACKAGE,
            MAINDATABASE_OTHER_INFO, MAINDATABASE_CALL_DIALED_STATUS, MAINDATABASE_CALL_DIALED_USER,
            LAST_DIALED_DATE_TIME, LAST_CONNECTED_PERIOD, CALL_COUNT, MAINDATABASE_UPLOAD_DATETIME)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW()) ON DUPLICATE KEY UPDATE ID = ID",
            'ssssssissi', [$row['CUST_NAME'], $mobile, $row['CUST_COMPANY'], $row['CUST_PACKAGE'],
                $row['CUST_OTHER_INFO'], $row['CALL_DIALED_STATUS'], $row['CALL_DIALED_TELECALLER'],
                $row['LAST_DIALED_DATE_TIME'], $row['LAST_CONNECTED_PERIOD'], $row['CALL_COUNT']]);
        $created = (int)($insert->insert_id > 0);
        $mainId = (int)stagingQuery($link, "SELECT ID FROM $main WHERE MAINDATABASE_MOBILE = ? FOR UPDATE",
            's', [$mobile])->get_result()->fetch_assoc()['ID'];
        $calls = tn('TBL_CALL_LOGS');
        $conversions = tn('TBL_CONTACT_LEAD_CONVERSIONS');
        $followups = tn('TBL_LEAD_FOLLOWUPS');
        $leads = tn('TBL_LEADS');
        stagingQuery($link, "UPDATE $leads l SET l.cust_id = ? WHERE (l.cust_id IS NULL OR l.cust_id = 0)
            AND (EXISTS (SELECT 1 FROM $calls c WHERE c.source = 'TEMP' AND c.record_id = ? AND c.lead_id = l.lead_id)
            OR EXISTS (SELECT 1 FROM $conversions c WHERE c.contact_source = 'TEMP' AND c.client_contact_id = ?
                AND c.lead_id = l.lead_id AND c.source_call_id IS NULL))",
            'iii', [$mainId, $temporaryId, $temporaryId])->close();
        foreach ([$conversions, $followups] as $historyTable) {
            stagingQuery($link, "UPDATE $historyTable h LEFT JOIN $calls c ON c.id = h.source_call_id
                SET h.client_contact_id = ?, h.contact_source = 'MAIN' WHERE h.contact_source = 'TEMP'
                AND ((c.source = 'TEMP' AND c.record_id = ?) OR (h.source_call_id IS NULL AND h.client_contact_id = ?))",
                'iii', [$mainId, $temporaryId, $temporaryId])->close();
        }
        stagingQuery($link, "UPDATE $calls SET record_id = ?, client_contact_id = ?, source = 'MAIN'$preserveUpdatedAt
            WHERE source = 'TEMP' AND record_id = ?",
            'iii', [$mainId, $mainId, $temporaryId])->close();
        stagingQuery($link, 'INSERT INTO temporary_contact_transfers
            (temporary_id, main_id, transferred_by, created_main) VALUES (?, ?, ?, ?)',
            'iiii', [$temporaryId, $mainId, $userId, $created])->close();
        stagingQuery($link, "DELETE FROM $temp WHERE ID = ?", 'i', [$temporaryId])->close();
        $link->commit();
        return $created ? 'created' : 'linked';
    } catch (Throwable $e) {
        $link->rollback();
        $databaseName = '';
        try {
            $databaseResult = $link->query('SELECT DATABASE()');
            $databaseName = (string)($databaseResult ? ($databaseResult->fetch_row()[0] ?? '') : '');
        } catch (Throwable $ignored) {
            $databaseName = 'unavailable';
        }
        $errorDetails = [
            'temporary_id' => $temporaryId,
            'database' => $databaseName,
            'error_code' => (int)$e->getCode(),
            'error_type' => get_class($e),
            'message' => $e->getMessage(),
        ];
        error_log(sprintf('Temporary contact transfer failed (temporary_id=%d, user_id=%d, db=%s, errno=%d, type=%s): %s',
            $temporaryId, $userId, $databaseName, (int)$e->getCode(), get_class($e), $e->getMessage()));
        return 'failed';
    } finally {
        stagingUnlock($link, $lock);
    }
}
