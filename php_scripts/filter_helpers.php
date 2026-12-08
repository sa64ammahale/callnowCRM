<?php

function ensureUserPageFilterSchema(mysqli $link): void
{
    static $done = false;
    if ($done) {
        return;
    }
    if (function_exists('crmSchemaMarked') && crmSchemaMarked($link, 'lead_filter_schema_ready_20261203')) {
        $done = true;
        return;
    }

    $tbl = function_exists('tn') ? tn('TBL_USER_PAGE_FILTERS') : 'user_page_filters';
    mysqli_query(
        $link,
        "CREATE TABLE IF NOT EXISTS {$tbl} (
            preference_id INT AUTO_INCREMENT PRIMARY KEY,
            user_id INT NOT NULL,
            page_key VARCHAR(100) NOT NULL,
            filter_json LONGTEXT NOT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uniq_user_page (user_id, page_key),
            KEY idx_page_key (page_key)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );

    if (function_exists('crmMarkSchema')) {
        crmMarkSchema($link, 'lead_filter_schema_ready_20261203');
    }
    $done = true;
}

function getUserPageFilterPreference(mysqli $link, int $userId, string $pageKey): array
{
    if ($userId <= 0 || $pageKey === '') {
        return [];
    }
    ensureUserPageFilterSchema($link);

    $tbl = function_exists('tn') ? tn('TBL_USER_PAGE_FILTERS') : 'user_page_filters';
    $stmt = mysqli_prepare(
        $link,
        "SELECT filter_json FROM {$tbl} WHERE user_id = ? AND page_key = ? LIMIT 1"
    );
    if (!$stmt) {
        return [];
    }
    mysqli_stmt_bind_param($stmt, 'is', $userId, $pageKey);
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    $row = $res ? mysqli_fetch_assoc($res) : null;
    mysqli_stmt_close($stmt);

    if (!$row || empty($row['filter_json'])) {
        return [];
    }

    $decoded = json_decode((string)$row['filter_json'], true);
    return is_array($decoded) ? $decoded : [];
}

function saveUserPageFilterPreference(mysqli $link, int $userId, string $pageKey, array $state): bool
{
    if ($userId <= 0 || $pageKey === '') {
        return false;
    }
    ensureUserPageFilterSchema($link);

    $json = json_encode($state, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($json === false) {
        return false;
    }

    $tbl = function_exists('tn') ? tn('TBL_USER_PAGE_FILTERS') : 'user_page_filters';
    $stmt = mysqli_prepare(
        $link,
        "INSERT INTO {$tbl} (user_id, page_key, filter_json)
         VALUES (?, ?, ?)
         ON DUPLICATE KEY UPDATE
             filter_json = VALUES(filter_json),
             updated_at = CURRENT_TIMESTAMP"
    );
    if (!$stmt) {
        return false;
    }
    mysqli_stmt_bind_param($stmt, 'iss', $userId, $pageKey, $json);
    $ok = mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);
    return $ok;
}

function clearUserPageFilterPreference(mysqli $link, int $userId, string $pageKey): bool
{
    if ($userId <= 0 || $pageKey === '') {
        return false;
    }
    ensureUserPageFilterSchema($link);

    $tbl = function_exists('tn') ? tn('TBL_USER_PAGE_FILTERS') : 'user_page_filters';
    $stmt = mysqli_prepare($link, "DELETE FROM {$tbl} WHERE user_id = ? AND page_key = ?");
    if (!$stmt) {
        return false;
    }
    mysqli_stmt_bind_param($stmt, 'is', $userId, $pageKey);
    $ok = mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);
    return $ok;
}

/**
 * Resolve GET-based page filters with automatic per-user persistence:
 * - If ?reset_filters=1 is passed, clears saved state and returns defaults.
 * - If any tracked GET key is present, persists the sanitized state and returns it.
 * - Otherwise restores the saved state from user_page_filters (merged with defaults).
 */
function resolvePersistedGetFilters(mysqli $link, int $userId, string $pageKey, array $keys, array $defaults = []): array
{
    if (!empty($_GET['reset_filters'])) {
        clearUserPageFilterPreference($link, $userId, $pageKey);
        return $defaults;
    }

    $hasExplicit = false;
    foreach ($keys as $k) {
        if (array_key_exists($k, $_GET)) {
            $hasExplicit = true;
            break;
        }
    }

    if ($hasExplicit) {
        $state = $defaults;
        foreach ($keys as $k) {
            if (!array_key_exists($k, $_GET)) {
                continue;
            }
            $val = $_GET[$k];
            if (is_array($val)) {
                $clean = [];
                foreach ($val as $item) {
                    $s = trim(substr((string)$item, 0, 120));
                    if ($s !== '') {
                        $clean[] = $s;
                    }
                }
                $state[$k] = array_values(array_unique($clean));
            } else {
                $state[$k] = trim(substr((string)$val, 0, 200));
            }
        }
        saveUserPageFilterPreference($link, $userId, $pageKey, $state);
        return $state;
    }

    $saved = getUserPageFilterPreference($link, $userId, $pageKey);
    if (!empty($saved)) {
        return array_merge($defaults, $saved);
    }

    return $defaults;
}
