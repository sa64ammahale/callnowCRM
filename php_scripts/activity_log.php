<?php

function activityLogPlaceholderNames(): array
{
    return ['system auto', 'system admin', 'system administrator', 'system admin updated', 'system'];
}

function isActivityPlaceholderName(string $name): bool
{
    return in_array(strtolower(trim($name)), activityLogPlaceholderNames(), true);
}

function activityLogPlaceholderPhrases(): array
{
    return ['System Administrator', 'System Admin Updated', 'System Auto', 'System Admin'];
}

function rewriteActivityPlaceholderText(string $text, string $currentName): string
{
    $currentName = trim($currentName);
    if ($text === '' || $currentName === '') {
        return $text;
    }
    $token = "\x1eCRM_ACTOR_NAME\x1e";
    $rewritten = str_replace($currentName, $token, $text);
    foreach (activityLogPlaceholderPhrases() as $phrase) {
        if (strcasecmp($phrase, $currentName) === 0) {
            continue;
        }
        $rewritten = str_ireplace($phrase, $currentName, $rewritten);
        $rewritten = str_replace($currentName, $token, $rewritten);
    }
    return str_replace($token, $currentName, $rewritten);
}

function syncSuperAdminActivityNames(mysqli $link): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    $users = mysqli_query($link, "SELECT ID, NAME FROM " . tn('TBL_USERS') . " WHERE ROLE = 'Super Admin' AND NAME IS NOT NULL AND NAME <> ''");
    if (!$users) {
        return;
    }
    while ($user = mysqli_fetch_assoc($users)) {
        $userId = (int)$user['ID'];
        $name = trim((string)$user['NAME']);
        if ($userId <= 0 || $name === '') {
            continue;
        }
        $stampKey = 'activity_super_admin_name_' . $userId;
        $stamp = function_exists('crmSettingValue') ? (string)crmSettingValue($link, $stampKey) : '';
        if ($stamp === $name) {
            continue;
        }
        $likeSql = "SELECT LOG_ID, ACTION_DETAILS FROM " . tn('TBL_ACTIVITY_LOG') . " WHERE USER_ID = ? AND ("
            . "ACTION_DETAILS LIKE '%System Administrator%'"
            . " OR ACTION_DETAILS LIKE '%System Admin Updated%'"
            . " OR ACTION_DETAILS LIKE '%System Auto%'"
            . " OR ACTION_DETAILS LIKE '%System Admin%'"
            . ")";
        $stmt = mysqli_prepare($link, $likeSql);
        if ($stmt) {
            mysqli_stmt_bind_param($stmt, 'i', $userId);
            mysqli_stmt_execute($stmt);
            $res = mysqli_stmt_get_result($stmt);
            $upd = mysqli_prepare($link, "UPDATE " . tn('TBL_ACTIVITY_LOG') . " SET ACTION_DETAILS = ? WHERE LOG_ID = ?");
            while ($res && ($row = mysqli_fetch_assoc($res))) {
                $next = rewriteActivityPlaceholderText((string)$row['ACTION_DETAILS'], $name);
                if ($next === (string)$row['ACTION_DETAILS'] || !$upd) {
                    continue;
                }
                $logId = (int)$row['LOG_ID'];
                mysqli_stmt_bind_param($upd, 'si', $next, $logId);
                mysqli_stmt_execute($upd);
            }
            if ($upd) {
                mysqli_stmt_close($upd);
            }
            mysqli_stmt_close($stmt);
        }
        $quoted = array_map(static function (string $phrase): string {
            return "'" . str_replace("'", "''", $phrase) . "'";
        }, activityLogPlaceholderNames());
        $actorSql = "UPDATE " . tn('TBL_ACTIVITY_LOG') . " SET actor_name = ? WHERE USER_ID = ? AND (actor_name IS NULL OR actor_name = '' OR LOWER(TRIM(actor_name)) IN (" . implode(',', $quoted) . "))";
        $actorStmt = mysqli_prepare($link, $actorSql);
        if ($actorStmt) {
            mysqli_stmt_bind_param($actorStmt, 'si', $name, $userId);
            mysqli_stmt_execute($actorStmt);
            mysqli_stmt_close($actorStmt);
        }
        if (function_exists('crmSaveSettingValue')) {
            crmSaveSettingValue($link, $stampKey, $name);
        }
    }
    mysqli_free_result($users);
}

function ensureActivityActorNameColumn(mysqli $link): bool
{
    static $ready = null;
    if ($ready !== null) {
        return $ready;
    }
    $table = tn('TBL_ACTIVITY_LOG');
    $res = mysqli_query($link, "SHOW COLUMNS FROM `{$table}` LIKE 'actor_name'");
    $exists = $res && mysqli_num_rows($res) > 0;
    if ($res) {
        mysqli_free_result($res);
    }
    if (!$exists) {
        if (!mysqli_query($link, "ALTER TABLE `{$table}` ADD COLUMN actor_name VARCHAR(150) NULL DEFAULT NULL AFTER USER_ID")) {
            error_log('activity_log actor_name: ' . mysqli_error($link));
            $ready = false;
            return false;
        }
    }
    $backfill = mysqli_query(
        $link,
        "UPDATE `{$table}` a
         JOIN " . tn('TBL_USERS') . " u ON u.ID = a.USER_ID
         SET a.actor_name = u.NAME
         WHERE u.ROLE = 'Super Admin'
           AND (a.actor_name IS NULL OR a.actor_name = '')
           AND u.NAME IS NOT NULL
           AND u.NAME <> ''"
    );
    if ($backfill === false) {
        error_log('activity_log actor_name backfill: ' . mysqli_error($link));
    }
    syncSuperAdminActivityNames($link);
    $ready = true;
    return true;
}

function resolveActivityActorName(mysqli $link, int $userId): string
{
    $sessionId = defined('USER_ID') ? (int)USER_ID : (int)($_SESSION['id'] ?? 0);
    $sessionName = trim((string)($_SESSION['name'] ?? ''));
    $sessionRole = defined('USER_ROLE') ? (string)USER_ROLE : (string)($_SESSION['role'] ?? '');
    if ($sessionId > 0 && $sessionId === $userId && $sessionName !== '' && !($sessionRole === 'Super Admin' && isActivityPlaceholderName($sessionName))) {
        return $sessionName;
    }

    $name = '';
    $role = '';
    $stmt = mysqli_prepare($link, "SELECT NAME, ROLE FROM " . tn('TBL_USERS') . " WHERE ID = ? LIMIT 1");
    if ($stmt) {
        mysqli_stmt_bind_param($stmt, 'i', $userId);
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        $row = $res ? mysqli_fetch_assoc($res) : null;
        mysqli_stmt_close($stmt);
        if ($row) {
            $name = trim((string)($row['NAME'] ?? ''));
            $role = (string)($row['ROLE'] ?? '');
        }
    }

    if ($role === 'Super Admin' && isActivityPlaceholderName($name) && $sessionRole === 'Super Admin' && $sessionId === $userId && $sessionName !== '' && !isActivityPlaceholderName($sessionName)) {
        return $sessionName;
    }
    if ($name === '' && $sessionId === $userId && $sessionName !== '') {
        return $sessionName;
    }
    return $name;
}

function activityLogUserNameExpr(string $logAlias = 'a', string $userAlias = 'u'): string
{
    $placeholders = "'system auto','system admin','system administrator','system admin updated','system'";
    return "CASE
        WHEN {$userAlias}.ROLE = 'Super Admin'
         AND LOWER(TRIM(COALESCE({$userAlias}.NAME, ''))) IN ({$placeholders})
         AND NULLIF(TRIM(COALESCE({$logAlias}.actor_name, '')), '') IS NOT NULL
         AND LOWER(TRIM({$logAlias}.actor_name)) NOT IN ({$placeholders})
        THEN {$logAlias}.actor_name
        ELSE COALESCE(NULLIF(TRIM({$userAlias}.NAME), ''), NULLIF(TRIM({$logAlias}.actor_name), ''))
    END";
}

function writeActivityLog(mysqli $link, int $userId, string $actionType, $actionDetails = null, $affectedIds = null, $targetTable = null): void
{
    $ip = $_SERVER['REMOTE_ADDR'] ?? null;
    try {
        $actorName = resolveActivityActorName($link, $userId);
        if ($actorName !== '') {
            $actionDetails = rewriteActivityPlaceholderText((string)$actionDetails, $actorName);
        }
        $hasActor = ensureActivityActorNameColumn($link);
        $stmt = false;
        $useActor = false;
        if ($hasActor) {
            $stmt = mysqli_prepare($link, "INSERT INTO " . tn('TBL_ACTIVITY_LOG') . "(USER_ID, actor_name, ACTION_TYPE, ACTION_DETAILS, AFFECTED_IDS, TARGET_TABLE, LOG_TIME, IP_ADDRESS)
                VALUES (?, ?, ?, ?, ?, ?, NOW(), ?)");
            $useActor = $stmt instanceof mysqli_stmt;
        }
        if (!$useActor) {
            $stmt = mysqli_prepare($link, "INSERT INTO " . tn('TBL_ACTIVITY_LOG') . "(USER_ID, ACTION_TYPE, ACTION_DETAILS, AFFECTED_IDS, TARGET_TABLE, LOG_TIME, IP_ADDRESS)
                VALUES (?, ?, ?, ?, ?, NOW(), ?)");
        }
        if (!$stmt) {
            error_log('logActivity prepare failed: ' . mysqli_error($link));
            return;
        }
        if ($useActor) {
            mysqli_stmt_bind_param($stmt, "issssss", $userId, $actorName, $actionType, $actionDetails, $affectedIds, $targetTable, $ip);
        } else {
            mysqli_stmt_bind_param($stmt, "isssss", $userId, $actionType, $actionDetails, $affectedIds, $targetTable, $ip);
        }
        if (!mysqli_stmt_execute($stmt)) {
            error_log('logActivity execute failed: ' . mysqli_stmt_error($stmt));
        }
        mysqli_stmt_close($stmt);
    } catch (Throwable $e) {
        error_log('logActivity: ' . $e->getMessage());
    }
}
