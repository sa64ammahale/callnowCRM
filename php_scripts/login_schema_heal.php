<?php

require_once __DIR__ . '/config.php';

function ensureLoginSchemaHeal(mysqli $link): bool {
    static $done = false;
    if ($done) {
        return true;
    }
    $marker = 'login_schema_heal_20261209';
    if (crmSchemaMarked($link, $marker)) {
        $done = true;
        return true;
    }

    $ok = true;

    $tokenCol = $link->query("SELECT CHARACTER_MAXIMUM_LENGTH AS len FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'api_tokens' AND COLUMN_NAME = 'token'");
    $tokenColRow = $tokenCol ? $tokenCol->fetch_assoc() : null;
    if ($tokenColRow && (int)$tokenColRow['len'] < 128) {
        if ($link->query("ALTER TABLE api_tokens MODIFY token VARCHAR(128) NOT NULL") === false) {
            error_log('login_schema_heal token widen: ' . $link->error);
            $ok = false;
        }
    }

    if ($link->query("UPDATE api_tokens SET is_active = 0 WHERE token LIKE 'sha256:%' AND CHAR_LENGTH(token) <> 71 AND is_active = 1") === false) {
        error_log('login_schema_heal token deactivate: ' . $link->error);
        $ok = false;
    }

    $mobileIdx = $link->query("SELECT COUNT(*) AS n FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'leads_table' AND COLUMN_NAME = 'MOBILE'");
    $mobileIdxRow = $mobileIdx ? $mobileIdx->fetch_assoc() : null;
    if ($mobileIdxRow && (int)$mobileIdxRow['n'] === 0) {
        if ($link->query("ALTER TABLE leads_table ADD INDEX idx_leads_mobile (MOBILE)") === false) {
            error_log('login_schema_heal leads mobile index: ' . $link->error);
            $ok = false;
        }
    }

    $roleSql = "UPDATE " . tn('TBL_USERS') . " u
        JOIN " . tn('TBL_ROLES') . " r ON r.role_name = u.ROLE
        SET u.role_id = r.id
        WHERE u.role_id IS NULL OR u.role_id <> r.id";
    if ($link->query($roleSql) === false) {
        error_log('login_schema_heal role_id: ' . $link->error);
        $ok = false;
    }

    $fk = $link->query("SELECT DELETE_RULE FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'activity_log' AND CONSTRAINT_NAME = 'activity_log_ibfk_1'");
    $fkRow = $fk ? $fk->fetch_assoc() : null;
    if ($fkRow && $fkRow['DELETE_RULE'] === 'CASCADE') {
        $users = tn('TBL_USERS');
        $dropFk = $link->query("ALTER TABLE activity_log DROP FOREIGN KEY activity_log_ibfk_1");
        $addFk = $dropFk !== false && $link->query("ALTER TABLE activity_log ADD CONSTRAINT activity_log_ibfk_1 FOREIGN KEY (USER_ID) REFERENCES `{$users}` (ID) ON DELETE RESTRICT ON UPDATE RESTRICT");
        if ($dropFk === false || $addFk === false) {
            error_log('login_schema_heal activity_log fk: ' . $link->error);
            $ok = false;
        }
    }

    $dupes = [
        ['main_database', 'idx_mobile'],
        ['main_database', 'idx_user'],
        ['main_database_archive', 'idx_mobile'],
        ['main_database_archive', 'idx_user'],
        ['temporary_database', 'idx_cust_mobile'],
        ['temporary_database', 'idx_temp_mobile'],
        ['temporary_database', 'idx_dial_status'],
        ['users', 'idx_login_id'],
        ['api_tokens', 'idx_token'],
        ['call_logs', 'idx_user_id'],
        ['leads_table', 'idx_assigned_to'],
    ];
    $exists = $link->prepare('SELECT COUNT(*) AS n FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ?');
    if (!$exists) {
        error_log('login_schema_heal index lookup: ' . $link->error);
        return false;
    }
    foreach ($dupes as [$table, $index]) {
        $exists->bind_param('ss', $table, $index);
        $exists->execute();
        $existsRow = $exists->get_result()->fetch_assoc();
        if ((int)($existsRow['n'] ?? 0) === 0) {
            continue;
        }
        if ($link->query("ALTER TABLE `{$table}` DROP INDEX `{$index}`") === false) {
            error_log("login_schema_heal drop {$table}.{$index}: " . $link->error);
            $ok = false;
        }
    }
    $exists->close();

    if (!$ok) {
        return false;
    }
    crmMarkSchema($link, $marker);
    $done = true;
    return crmSchemaMarked($link, $marker);
}
