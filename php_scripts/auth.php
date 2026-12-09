<?php
date_default_timezone_set('Asia/Kolkata');
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/hierarchy_engine.php';
require_once __DIR__ . '/super_admin.php';
require_once __DIR__ . '/filter_helpers.php';

function appRedirect(string $path): void {
    $base = defined('APP_BASE') ? APP_BASE : '';
    header('Location: ' . rtrim($base, '/') . '/' . ltrim($path, '/'));
    exit;
}

if (!isset($_SESSION["loggedin"]) || $_SESSION["loggedin"] !== true) {
    appRedirect('index');
}

$idleSeconds = 1800;
$timeoutRes = @$link->query("SELECT setting_value FROM " . tn('TBL_APP_SETTINGS') . " WHERE setting_key = 'session_timeout' LIMIT 1");
if ($timeoutRes && ($timeoutRow = $timeoutRes->fetch_assoc())) {
    $timeoutMinutes = (int)$timeoutRow['setting_value'];
    if ($timeoutMinutes >= 5 && $timeoutMinutes <= 720) {
        $idleSeconds = $timeoutMinutes * 60;
    }
}
if (isset($_SESSION['LAST_ACTIVITY']) && (time() - $_SESSION['LAST_ACTIVITY'] > $idleSeconds)) {
    session_unset(); session_destroy();
    appRedirect('index');
}
$_SESSION['LAST_ACTIVITY'] = time();

ensureCsrfToken();



$user_id = (int)($_SESSION['id'] ?? 0);
if ($user_id <= 0) { appRedirect('index'); }


$stmt = mysqli_prepare($link, "SELECT ID, NAME, ROLE, TEAM_ID, STATUS FROM " . tn('TBL_USERS') . " WHERE ID = ? LIMIT 1");
mysqli_stmt_bind_param($stmt, "i", $user_id);
mysqli_stmt_execute($stmt);
$result = mysqli_stmt_get_result($stmt);
$user = $result ? mysqli_fetch_assoc($result) : null;
mysqli_stmt_close($stmt);

if (!$user || (string)($user['STATUS'] ?? '') !== 'Active') {
    session_unset();
    session_destroy();
    appRedirect('index');
}

if (!defined('CURRENT_USER')) define('CURRENT_USER', $user);
if (!defined('USER_ROLE')) define('USER_ROLE', $user['ROLE']);
if (!defined('USER_ID'))   define('USER_ID',   (int)$user['ID']);
if (!defined('USER_TEAM_ID')) define('USER_TEAM_ID', $user['TEAM_ID']);
enforcePlanValidity($link, USER_ROLE, USER_ID, false);
if (!defined('THEME')) define('THEME', 'light');


if (!defined('ROLE_SUPER_ADMIN')) define('ROLE_SUPER_ADMIN', 'Super Admin');
if (!defined('ROLE_ADMIN')) define('ROLE_ADMIN', 'Admin');
if (!defined('ROLE_MANAGER')) define('ROLE_MANAGER', 'Manager');
if (!defined('ROLE_SUPERVISOR')) define('ROLE_SUPERVISOR', 'Supervisor');
if (!defined('ROLE_BACK_OFFICE')) define('ROLE_BACK_OFFICE', 'Back Office');
if (!defined('ROLE_OFFICER')) define('ROLE_OFFICER', 'Officer');

// Helpers
function isAdmin() { return USER_ROLE === ROLE_ADMIN || USER_ROLE === ROLE_SUPER_ADMIN; }
function isSuperAdmin() { return USER_ROLE === ROLE_SUPER_ADMIN || USER_ID === 1; }
function isManager() { return USER_ROLE === ROLE_MANAGER; }
function isSupervisor() { return USER_ROLE === ROLE_SUPERVISOR; }
function isOfficer() { return USER_ROLE === ROLE_OFFICER; }
function isBackOffice() { return USER_ROLE === ROLE_BACK_OFFICE; }
function canViewFullPhone(): bool {
    if (defined('USER_ID') && (int)USER_ID === 1) return true;
    $role = defined('USER_ROLE') ? USER_ROLE : ($_SESSION['role'] ?? '');
    if (function_exists('getNormalizedRole')) {
        $norm = getNormalizedRole($role);
        return in_array($norm, [ROLE_SUPER_ADMIN, ROLE_ADMIN], true);
    }
    return in_array($role, [ROLE_SUPER_ADMIN, ROLE_ADMIN], true);
}

// Require role
function requireRole($TBL_ROLES) {
    $TBL_ROLES = is_array($TBL_ROLES) ? $TBL_ROLES : [$TBL_ROLES];
    if (!in_array(USER_ROLE, $TBL_ROLES) && !isSuperAdmin()) {
        $_SESSION['access_denied_message'] = "Access denied: your role does not permit access to this page.";
        appRedirect('dashboard');
    }
}

// ---- RBAC cache version (bumped on any role/permission change) ----
function rbacCacheVersion(): int {
    static $v = null;
    if ($v !== null) return $v;
    global $link;
    $v = 0;
    try {
        $res = mysqli_query($link, "SELECT setting_value FROM " . tn('TBL_APP_SETTINGS') . " WHERE setting_key = 'rbac_cache_version'");
        if ($res && $row = mysqli_fetch_assoc($res)) $v = (int)$row['setting_value'];
    } catch (\Throwable $e) {
        $v = 0;
    }
    return $v;
}

function clearRbacCache(): void {
    global $link;
    $v = rbacCacheVersion() + 1;
    mysqli_query($link, "INSERT INTO " . tn('TBL_APP_SETTINGS') . " (setting_key, setting_value) VALUES ('rbac_cache_version', $v) ON DUPLICATE KEY UPDATE setting_value = $v");
}

// Build the effective permission set for the current user:
//   - Admin/Super Admin role OR System Admin (USER_ID===1) => everything (handled in can())
//   - starts from TBL_ROLE_PERMISSIONS for the user's role
//   - TBL_USER_PERMISSIONS overrides win over role level
function loadEffectiveTBL_PERMISSIONS(): array {
    static $perms = null;
    if ($perms !== null) return $perms;

    $version = rbacCacheVersion();
    $cacheKey = 'rbac_user_perms_' . USER_ID . '_' . $version;
    if (isset($_SESSION[$cacheKey]) && is_array($_SESSION[$cacheKey])) {
        $perms = $_SESSION[$cacheKey];
        return $perms;
    }

    global $link;
    $perms = [];

    $role = USER_ROLE;
    $stmt = mysqli_prepare($link, "SELECT permission_key, permission_value FROM " . tn('TBL_ROLE_PERMISSIONS') . " WHERE role = ?");
    if ($stmt) {
        try {
            mysqli_stmt_bind_param($stmt, 's', $role);
            mysqli_stmt_execute($stmt);
            $res = mysqli_stmt_get_result($stmt);
            while ($row = mysqli_fetch_assoc($res)) {
                $perms[$row['permission_key']] = (int)$row['permission_value'];
            }
            mysqli_stmt_close($stmt);
        } catch (\Throwable $e) {
            if ($stmt) mysqli_stmt_close($stmt);
        }
    }

    $curUid = USER_ID;
    $stmt2 = mysqli_prepare($link, "SELECT permission_key, permission_value FROM " . tn('TBL_USER_PERMISSIONS') . " WHERE user_id = ?");
    if ($stmt2) {
        try {
            mysqli_stmt_bind_param($stmt2, 'i', $curUid);
            mysqli_stmt_execute($stmt2);
            $res2 = mysqli_stmt_get_result($stmt2);
            while ($row = mysqli_fetch_assoc($res2)) {
                $perms[$row['permission_key']] = (int)$row['permission_value'];
            }
            mysqli_stmt_close($stmt2);
        } catch (\Throwable $e) {
            if ($stmt2) mysqli_stmt_close($stmt2);
        }
    }

    $_SESSION[$cacheKey] = $perms;
    return $perms;
}

// Authoritative permission check. Super Admin role and System Admin (ID=1) always pass; Admin uses DB permissions.
function can(string $permissionKey): bool {
    if (USER_ROLE === ROLE_SUPER_ADMIN || USER_ID === 1) return true;
    $perms = loadEffectiveTBL_PERMISSIONS();
    return !empty($perms[$permissionKey]);
}

// Gate a page/action: redirect to dashboard if the user lacks the permission.
function requirePermission(string $key): void {
    if (!can($key)) {
        $_SESSION['access_denied_message'] = "Access denied: you do not have permission to view this page.";
        appRedirect('dashboard');
    }
}

// Gate a page/action: redirect unless the user has at least one of the keys.
function requireAnyPermission(array $keys): void {
    foreach ($keys as $k) {
        if (can($k)) return;
    }
    $_SESSION['access_denied_message'] = "Access denied: you do not have permission to view this page.";
    appRedirect('dashboard');
}

// Team filter for queries
function getTeamFilter() {
    if (isAdmin() || isManager()) return "";
    if (isSupervisor()) return (USER_TEAM_ID !== null && (int)USER_TEAM_ID > 0) ? " AND TEAM_ID = " . (int)USER_TEAM_ID : "";
    return " AND CALL_BY = " . $_SESSION['id'];
}


// Get TBL_TEAMS current manager can control
function getManagerTeamIds(mysqli $link, int $managerId): array {
    $ids = [];
    $stmt = $link->prepare("SELECT ID FROM " . tn('TBL_TEAMS') . " WHERE MANAGER_ID = ?");
    $stmt->bind_param("i", $managerId);
    $stmt->execute();
    $res = $stmt->get_result();
    while ($r = $res->fetch_assoc()) {
        $ids[] = (int)$r['ID'];
    }
    return $ids;
}

// ---- Activity logging helper ----
function normalizeActivityType($actionType): string {
    $normalized = strtoupper(trim((string)$actionType));
    $normalized = str_replace([' ', '-'], '_', $normalized);

    $allowed = [
        'INSERT', 'UPDATE', 'DELETE', 'LOGIN', 'LOGOUT',
        'UPLOAD', 'TRANSFER', 'EXPORT', 'ASSIGN', 'STATUS_CHANGE',
        'REMARK', 'BULK_DELETE', 'BULK_UPDATE', 'TEAM_CHANGE', 'PHONE_VIEW'
    ];

    if (in_array($normalized, $allowed, true)) {
        return $normalized;
    }

    $aliases = [
        'MANUAL_LEAD_CREATED' => 'INSERT',
        'UPSERT' => 'UPDATE',
        'UPDATE_ROW' => 'UPDATE',
        'DELETE_ROW' => 'DELETE',
        'DELETE_SELECTED' => 'BULK_DELETE',
        'DELETE_ALL' => 'BULK_DELETE',
        'TRANSFER_SELECTED' => 'TRANSFER',
        'BULKUPDATE' => 'BULK_UPDATE',
    ];

    return $aliases[$normalized] ?? 'UPDATE';
}

function logActivity($link, $userId, $actionType = null, $actionDetails = null, $affectedIds = null, $targetTable = null) {
    if (!is_numeric($userId)) {
        $targetTable = $affectedIds;
        $affectedIds = $actionDetails;
        $actionDetails = $actionType;
        $actionType = $userId;
        $userId = defined('USER_ID') ? (int)USER_ID : 1;
    }
    $ip = $_SERVER['REMOTE_ADDR'] ?? null;
    $actionType = normalizeActivityType($actionType);
    $userId = (int)$userId;
    $actorName = function_exists('resolveActivityActorName') ? resolveActivityActorName($link, $userId) : '';
    if ($actorName !== '' && function_exists('rewriteActivityPlaceholderText')) {
        $actionDetails = rewriteActivityPlaceholderText((string)$actionDetails, $actorName);
    }
    $hasActor = function_exists('ensureActivityActorNameColumn') && ensureActivityActorNameColumn($link);
    if ($hasActor) {
        $stmt = mysqli_prepare($link, "INSERT INTO " . tn('TBL_ACTIVITY_LOG') . "(USER_ID, actor_name, ACTION_TYPE, ACTION_DETAILS, AFFECTED_IDS, TARGET_TABLE, LOG_TIME, IP_ADDRESS)
            VALUES (?, ?, ?, ?, ?, ?, NOW(), ?)");
        mysqli_stmt_bind_param($stmt, "issssss", $userId, $actorName, $actionType, $actionDetails, $affectedIds, $targetTable, $ip);
    } else {
        $stmt = mysqli_prepare($link, "INSERT INTO " . tn('TBL_ACTIVITY_LOG') . "(USER_ID, ACTION_TYPE, ACTION_DETAILS, AFFECTED_IDS, TARGET_TABLE, LOG_TIME, IP_ADDRESS)
            VALUES (?, ?, ?, ?, ?, NOW(), ?)");
        mysqli_stmt_bind_param($stmt, "isssss", $userId, $actionType, $actionDetails, $affectedIds, $targetTable, $ip);
    }
    if ($stmt) {
        mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);
    }
}

// Return array of user IDs accessible to current user (for filtering queries)
function getAccessibleUserIds($link) : array {
    if (isSuperAdmin()) {
        return [];
    }
    $uTeam = defined('USER_TEAM_ID') ? (int)USER_TEAM_ID : null;
    return getAuthorizedUserIds($link, (int)USER_ID, USER_ROLE, $uTeam);
}





?>
