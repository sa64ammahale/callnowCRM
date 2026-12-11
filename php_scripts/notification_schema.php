<?php

function notificationSchemaCatalog(): array
{
    static $catalog = null;
    if ($catalog !== null) return $catalog;

    $sql = file_get_contents(__DIR__ . '/../database/notifications.sql');
    if ($sql === false) throw new RuntimeException('Cannot read the notification schema.');
    $tables = [];
    $triggers = [];
    foreach (array_filter(array_map('trim', explode(';', $sql))) as $statement) {
        if (preg_match('/^CREATE TABLE IF NOT EXISTS (\w+)\s*\((.*)\)\s*ENGINE=/si', $statement, $match)) {
            $table = ['create' => $statement, 'columns' => [], 'indexes' => []];
            foreach (preg_split('/,(?![^()]*\))/', $match[2]) as $definition) {
                $definition = trim($definition);
                if (preg_match('/^(UNIQUE )?KEY (\w+)\s*\(([^)]+)\)$/i', $definition, $key)) {
                    $table['indexes'][$key[2]] = [str_replace(' ', '', $key[3]), trim($key[1]) === 'UNIQUE', $definition];
                } else {
                    [$name, $type] = preg_split('/\s+/', $definition, 2);
                    $table['columns'][$name] = $type;
                    if (str_contains($type, 'PRIMARY KEY')) $table['indexes']['PRIMARY'] = [$name, true, "PRIMARY KEY (`$name`)"];
                }
            }
            $tables[$match[1]] = $table;
        } elseif (preg_match('/^CREATE TRIGGER IF NOT EXISTS (\w+) AFTER (INSERT|UPDATE) ON (\w+) FOR EACH ROW\s/i', $statement, $match)) {
            $triggers[$match[1]] = [$match[2], $match[3], $statement];
        } else {
            throw new RuntimeException('Unrecognized notification schema statement.');
        }
    }
    if (!$tables || !$triggers) throw new RuntimeException('Incomplete notification schema catalog.');
    return $catalog = [$tables, $triggers];
}

function notificationSchemaQuery(mysqli $db, string $sql): mysqli_result|bool
{
    $result = $db->query($sql);
    if ($result === false) throw new RuntimeException($db->error, $db->errno);
    return $result;
}

function notificationSchemaRepairs(mysqli $db): array
{
    [$tables, $triggers] = notificationSchemaCatalog();
    $names = "'crm_notifications','crm_announcements','crm_notification_events'";
    $columns = [];
    foreach (notificationSchemaQuery($db, "SELECT TABLE_NAME,COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ($names)") as $row) {
        $columns[$row['TABLE_NAME']][$row['COLUMN_NAME']] = true;
    }
    $indexes = [];
    foreach (notificationSchemaQuery($db, "SELECT TABLE_NAME,INDEX_NAME,NON_UNIQUE,GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX) AS fields FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ($names) GROUP BY TABLE_NAME,INDEX_NAME,NON_UNIQUE") as $row) {
        $indexes[$row['TABLE_NAME']][$row['INDEX_NAME']] = [$row['fields'], !(int)$row['NON_UNIQUE']];
    }
    $repairs = [];
    foreach ($tables as $name => $table) {
        if (!isset($columns[$name])) {
            $repairs[] = $table['create'];
            continue;
        }
        $alter = [];
        foreach ($table['columns'] as $column => $definition) {
            if (!isset($columns[$name][$column])) $alter[] = "ADD COLUMN `$column` $definition";
        }
        foreach ($table['indexes'] as $key => [$fields, $unique, $definition]) {
            $existing = $indexes[$name][$key] ?? null;
            if ($existing === [$fields, $unique]) continue;
            if ($key === 'PRIMARY' && !isset($columns[$name][$fields]) && !$existing) continue;
            if ($existing && $key === 'PRIMARY') throw new RuntimeException("Unexpected primary key on $name; existing row IDs must be preserved.");
            if ($existing) $alter[] = "DROP INDEX `$key`";
            $alter[] = "ADD $definition";
        }
        if ($alter) $repairs[] = "ALTER TABLE `$name` " . implode(', ', $alter);
    }

    $installed = [];
    foreach (notificationSchemaQuery($db, "SELECT TRIGGER_NAME,ACTION_TIMING,EVENT_MANIPULATION,EVENT_OBJECT_TABLE FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() AND TRIGGER_NAME IN ('crm_notify_lead_insert','crm_notify_lead_update')") as $row) {
        $installed[$row['TRIGGER_NAME']] = [$row['ACTION_TIMING'], $row['EVENT_MANIPULATION'], $row['EVENT_OBJECT_TABLE']];
    }
    foreach ($triggers as $name => [$event, $table, $create]) {
        if (!isset($installed[$name])) {
            $repairs[] = str_replace('CREATE TRIGGER IF NOT EXISTS', 'CREATE TRIGGER', $create);
        } elseif ($installed[$name] !== ['AFTER', $event, $table]) {
            throw new RuntimeException("Trigger $name belongs to an unexpected event or table.");
        }
    }
    return $repairs;
}

function ensureNotificationSchema(mysqli $db): void
{
    if (!notificationSchemaRepairs($db)) return;
    $lock = "CONCAT('crm-notifications-', SHA1(DATABASE()))";
    $acquired = notificationSchemaQuery($db, "SELECT GET_LOCK($lock, 5)")->fetch_row()[0];
    if ((int)$acquired !== 1) throw new RuntimeException('Notification schema repair is busy. Retry on the next request.');
    try {
        foreach (notificationSchemaRepairs($db) as $sql) {
            notificationSchemaQuery($db, $sql);
        }
    } finally {
        notificationSchemaQuery($db, "SELECT RELEASE_LOCK($lock)");
    }
}
