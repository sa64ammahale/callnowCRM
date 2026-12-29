<?php
require_once __DIR__ . '/../../../php_scripts/contact_staging.php';
/**
 * Telecaller API Endpoints
 * GET /api/v1/telecaller/dashboard - Get telecaller dashboard stats
 * GET /api/v1/telecaller/batch-leads - Get batch of leads (e.g. 15) for calling queue
 * GET /api/v1/telecaller/next-call - Get next call to make (fallback single lead)
 * GET /api/v1/telecaller/reports/summary - Get telecaller performance analytics & metrics
 * GET /api/v1/telecaller/calls - List dialed call history with rich customer details
 * POST /api/v1/telecaller/calls/{id}/complete - Submit call result & full analytics
 * GET /api/v1/telecaller/call-history/{id} - Call history for specific record
 */
@ini_set('display_errors', '0');
error_reporting(0);
http_response_code(200);
header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../../../php_scripts/api_auth.php';
require_once __DIR__ . '/../../../php_scripts/engagement_engine.php';
require_once __DIR__ . '/../../../php_scripts/lead_distribution_engine.php';
require_once __DIR__ . '/../../../php_scripts/banks_helper.php';
require_once __DIR__ . '/../../../php_scripts/hierarchy_engine.php';
require_once __DIR__ . '/../../../modules/leads/lead_common.php';
require_once __DIR__ . '/../../../modules/leads/lead_queue_service.php';
require_once __DIR__ . '/../../../modules/leads/lead_sheet_service.php';
require_once __DIR__ . '/../../../modules/leads/leads_reports_service.php';
require_once __DIR__ . '/../../../php_scripts/data_protection.php';
ensureApiSchema($GLOBALS['link']);
ensureLeadModuleSchema($GLOBALS['link']);

$tokenData = $GLOBALS['api_token_data'];
$userId = (int)$tokenData['user_id'];
$userRole = $tokenData['user_role'] ?? 'Telecaller';
$teamId = !empty($tokenData['user_team_id']) ? (int)$tokenData['user_team_id'] : null;

if (!defined('USER_ID')) define('USER_ID', $userId);
if (!defined('USER_ROLE')) define('USER_ROLE', $userRole);
if (!defined('USER_TEAM_ID')) define('USER_TEAM_ID', $teamId);

if (!function_exists('isSuperAdmin')) {
    function isSuperAdmin(): bool {
        $norm = function_exists('getNormalizedRole') ? getNormalizedRole(USER_ROLE) : USER_ROLE;
        return $norm === 'Super Admin' || (int)USER_ID === 1;
    }
}
if (!function_exists('isAdmin')) {
    function isAdmin(): bool {
        $norm = function_exists('getNormalizedRole') ? getNormalizedRole(USER_ROLE) : USER_ROLE;
        return $norm === 'Admin' || $norm === 'Super Admin';
    }
}
if (!function_exists('isManager')) {
    function isManager(): bool {
        $norm = function_exists('getNormalizedRole') ? getNormalizedRole(USER_ROLE) : USER_ROLE;
        return $norm === 'Manager';
    }
}
if (!function_exists('isSupervisor')) {
    function isSupervisor(): bool {
        $norm = function_exists('getNormalizedRole') ? getNormalizedRole(USER_ROLE) : USER_ROLE;
        return $norm === 'Supervisor';
    }
}
if (!function_exists('isOfficer')) {
    function isOfficer(): bool {
        $norm = function_exists('getNormalizedRole') ? getNormalizedRole(USER_ROLE) : USER_ROLE;
        return $norm === 'Officer';
    }
}
if (!function_exists('isBackOffice')) {
    function isBackOffice(): bool {
        $norm = function_exists('getNormalizedRole') ? getNormalizedRole(USER_ROLE) : USER_ROLE;
        return $norm === 'Back Office';
    }
}
if (!function_exists('getAccessibleUserIds')) {
    function getAccessibleUserIds($link): array {
        if (isSuperAdmin()) {
            return [];
        }
        $uTeam = defined('USER_TEAM_ID') && USER_TEAM_ID !== null ? (int)USER_TEAM_ID : null;
        return getAuthorizedUserIds($link, (int)USER_ID, USER_ROLE, $uTeam);
    }
}

global $link;

try {

$requestUri = $_SERVER['REQUEST_URI'] ?? '';
$path = parse_url($requestUri, PHP_URL_PATH);

// Normalize path to support any root or subfolder prefix
$pos = strpos($path, '/api/v1/telecaller');
$relativePath = ($pos !== false) ? substr($path, $pos + strlen('/api/v1/telecaller')) : $path;
$relativePath = '/' . trim($relativePath, '/');

if ($relativePath === '/notifications' || $relativePath === '/notifications/action') {
    require_once __DIR__ . '/../../../php_scripts/notification_service.php';
    $method = $_SERVER['REQUEST_METHOD'];
    if ($relativePath === '/notifications' && $method === 'GET') {
        $input = $_GET;
        unset($input['action']);
    } elseif ($relativePath === '/notifications/action' && $method === 'POST') {
        $input = apiReadJson();
        if (empty($input['action'])) apiError(400, 'Action required');
    } else apiError(405, 'Method not allowed');
    try {
        apiSuccess(noticeInbox($link, $userId, $input));
    } catch (DomainException $e) {
        apiError($e->getCode(), $e->getMessage());
    }
}

// Role check helpers supporting any admin / manager / supervisor variant
function isSupervisorRole(string $role): bool {
    return function_exists('getNormalizedRole') && getNormalizedRole($role) === 'Supervisor';
}

function isManagerOrAdminRole(string $role, int $uid = 0): bool {
    if ($uid === 1) return true;
    $norm = function_exists('getNormalizedRole') ? getNormalizedRole($role) : $role;
    return in_array($norm, ['Super Admin', 'Admin', 'Manager'], true);
}

function apiIsSuper(string $role, int $uid): bool {
    return $uid === 1 || (function_exists('getNormalizedRole') && getNormalizedRole($role) === 'Super Admin');
}

function apiScopeUserIds(mysqli $link, int $userId, string $role, ?int $teamId): array {
    $ids = function_exists('getAuthorizedUserIds')
        ? getAuthorizedUserIds($link, $userId, $role, $teamId)
        : [$userId];
    $ids = array_values(array_unique(array_map('intval', $ids)));
    if (!in_array($userId, $ids, true)) {
        $ids[] = $userId;
    }
    return $ids;
}

function apiCanSeeRecord(int $ownerA, int $ownerB, array $allowed, bool $super): bool {
    if ($super) return true;
    $owners = [];
    if ($ownerA > 0) $owners[] = $ownerA;
    if ($ownerB > 0) $owners[] = $ownerB;
    if (!$owners) return true;
    foreach ($owners as $id) {
        if (in_array($id, $allowed, true)) return true;
    }
    return false;
}

function apiFormatLeadWorkflowFields(array $r, array $salesMeta, array $caseMeta): array {
    $salesStage = strtoupper(trim((string)($r['lead_stage_new'] ?? 'NEW')));
    if ($salesStage === '') {
        $salesStage = 'NEW';
    }
    $caseStatus = !empty($r['login_case_status']) ? strtoupper(trim((string)$r['login_case_status'])) : null;
    $decodedCustom = !empty($r['custom_fields_json']) ? json_decode((string)$r['custom_fields_json'], true) : [];
    if (!is_array($decodedCustom)) {
        $decodedCustom = [];
    }
    return [
        'lead_stage_new' => $salesStage,
        'login_case_status' => $caseStatus,
        'is_locked_final' => isLeadLockedFinal($r) ? 1 : 0,
        'rework_reason' => $r['rework_reason'] ?? null,
        'rework_count' => (int)($r['rework_count'] ?? 0),
        'other_info_2' => $r['other_info_2'] ?? null,
        'custom_fields' => $decodedCustom,
        'stage_label' => $salesMeta[$salesStage]['label'] ?? $salesStage,
        'case_status_label' => $caseStatus !== null ? ($caseMeta[$caseStatus]['label'] ?? $caseStatus) : null,
    ];
}

function apiBuildLeadsConfigPayload(mysqli $link): array {
    $formatStage = static function (array $st): array {
        return [
            'id' => (int)($st['id'] ?? 0),
            'board' => (string)($st['board'] ?? ''),
            'stage_key' => (string)($st['stage_key'] ?? ''),
            'display_label' => (string)($st['display_label'] ?? ''),
            'color_hex' => (string)($st['color_hex'] ?? ''),
            'badge_class' => (string)($st['badge_class'] ?? ''),
            'icon' => (string)($st['icon'] ?? ''),
            'description' => (string)($st['description'] ?? ''),
            'sort_order' => (int)($st['sort_order'] ?? 0),
            'is_active' => (int)($st['is_active'] ?? 1),
        ];
    };

    $salesStages = array_map($formatStage, getLeadConfiguredStages($link, 'sales', true));
    $loginStages = array_map($formatStage, getLeadConfiguredStages($link, 'login', true));

    $columns = array_map(static function (array $col): array {
        $options = [];
        if (!empty($col['options_json'])) {
            $decodedOpts = json_decode((string)$col['options_json'], true);
            if (is_array($decodedOpts)) {
                $options = $decodedOpts;
            }
        }
        return [
            'id' => (int)($col['id'] ?? 0),
            'column_key' => (string)($col['column_key'] ?? ''),
            'display_label' => (string)($col['display_label'] ?? ''),
            'field_type' => (string)($col['field_type'] ?? 'text'),
            'options' => $options,
            'is_system' => (int)($col['is_system'] ?? 0),
            'is_visible' => (int)($col['is_visible'] ?? 1),
            'show_in_sheet' => (int)($col['show_in_sheet'] ?? 1),
            'show_in_form' => (int)($col['show_in_form'] ?? 1),
            'is_required' => (int)($col['is_required'] ?? 0),
            'editable_group' => (string)($col['editable_group'] ?? 'all'),
            'sort_order' => (int)($col['sort_order'] ?? 0),
        ];
    }, getLeadConfiguredColumns($link, ['only_visible' => true]));

    $dropdowns = [
        'loan_type' => [],
        'promo_code' => [],
        'login_mode' => [],
        'banks' => function_exists('getActiveBankNames') ? getActiveBankNames($link) : [],
        'priorities' => ['High', 'Medium', 'Low'],
        'temperatures' => ['Hot', 'Warm', 'Cold'],
    ];
    $dropdownItems = [];
    foreach (getLeadConfiguredDropdowns($link, null, true) as $opt) {
        $dKey = (string)($opt['dropdown_key'] ?? '');
        if ($dKey === '') {
            continue;
        }
        if (!isset($dropdowns[$dKey])) {
            $dropdowns[$dKey] = [];
        }
        $val = (string)($opt['option_value'] ?? '');
        if ($val !== '' && !in_array($val, $dropdowns[$dKey], true)) {
            $dropdowns[$dKey][] = $val;
        }
        $dropdownItems[$dKey][] = [
            'id' => (int)($opt['id'] ?? 0),
            'dropdown_key' => $dKey,
            'option_value' => $val,
            'display_label' => (string)($opt['display_label'] ?? ''),
            'sort_order' => (int)($opt['sort_order'] ?? 0),
            'is_active' => (int)($opt['is_active'] ?? 1),
            'is_system' => (int)($opt['is_system'] ?? 0),
        ];
    }

    return [
        'sales_stages' => $salesStages,
        'login_stages' => $loginStages,
        'columns' => $columns,
        'dropdowns' => $dropdowns,
        'dropdown_items' => $dropdownItems,
        'banks' => $dropdowns['banks'],
        'priorities' => $dropdowns['priorities'],
        'temperatures' => $dropdowns['temperatures'],
    ];
}

function apiResolveLeadForAction(mysqli $link, int $leadParamId, int $userId, string $userRole, ?int $teamId): array {
    $stmt = $link->prepare("SELECT * FROM " . tn('TBL_LEADS') . " WHERE lead_id = ? OR cust_id = ? ORDER BY lead_id DESC LIMIT 1");
    $stmt->bind_param('ii', $leadParamId, $leadParamId);
    $stmt->execute();
    $leadRecord = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$leadRecord) {
        apiError(404, 'Lead record not found in CRM');
    }

    if (!apiIsSuper($userRole, $userId)) {
        $leadAssignedTo = (int)($leadRecord['assigned_to'] ?? 0);
        $leadCreatedBy = (int)($leadRecord['created_by'] ?? 0);
        $allowedIds = apiScopeUserIds($link, $userId, $userRole, $teamId);
        if (!apiCanSeeRecord($leadAssignedTo, $leadCreatedBy, $allowedIds, false)) {
            apiError(403, 'Permission denied: this lead is outside your branch');
        }
    }

    return $leadRecord;
}

/**
 * Returns subordinate low-level employee user rows for a given supervisor.
 * Excludes Admins, Managers, Directors, and other Supervisors.
 */
function getSupervisorSubordinates(mysqli $link, int $supervisorUserId, int $teamId): array {
    $subordinates = [];
    $sql = "
        SELECT ID, NAME, TEAM_ID, ROLE 
        FROM " . tn('TBL_USERS') . " 
        WHERE STATUS = 'Active' 
          AND (supervisor_id = ? OR (TEAM_ID = ? AND ? > 0))
          AND ID != ?
        ORDER BY NAME ASC
    ";
    $stmt = $link->prepare($sql);
    if ($stmt) {
        $stmt->bind_param('iiii', $supervisorUserId, $teamId, $teamId, $supervisorUserId);
        $stmt->execute();
        $res = $stmt->get_result();
        while ($u = $res->fetch_assoc()) {
            $r = strtoupper(trim($u['ROLE'] ?? ''));
            // Strictly exclude higher-level management and other supervisors
            if (
                str_contains($r, 'ADMIN') ||
                str_contains($r, 'MANAGER') ||
                str_contains($r, 'DIRECTOR') ||
                str_contains($r, 'SUPERVISOR')
            ) {
                continue;
            }
            $subordinates[] = [
                'id' => (int)$u['ID'],
                'name' => $u['NAME'],
                'team_id' => (int)($u['TEAM_ID'] ?? 0),
                'role' => $u['ROLE'] ?? 'Officer',
            ];
        }
        $stmt->close();
    }
    return $subordinates;
}

/**
 * Returns array of user IDs accessible to supervisor: [supervisorUserId, ...subordinateIds].
 */
function getSupervisorSubordinateUserIds(mysqli $link, int $supervisorUserId, int $teamId): array {
    $ids = [$supervisorUserId];
    $subs = getSupervisorSubordinates($link, $supervisorUserId, $teamId);
    foreach ($subs as $s) {
        $ids[] = (int)$s['id'];
    }
    return array_values(array_unique($ids));
}

// Helper to build date condition for reports & calls
function buildDateCondition(string $period, ?string $dateFrom, ?string $dateTo, string $col = 'created_at'): string {
    switch (strtolower(trim($period))) {
        case 'yesterday':
            return "($col >= DATE_SUB(CURDATE(), INTERVAL 1 DAY) AND $col < CURDATE())";
        case 'week':
        case 'this_week':
            return "YEARWEEK($col, 1) = YEARWEEK(CURDATE(), 1)";
        case 'month':
        case 'this_month':
            return "($col >= DATE_FORMAT(CURDATE(), '%Y-%m-01 00:00:00') AND $col < DATE_ADD(DATE_FORMAT(CURDATE(), '%Y-%m-01 00:00:00'), INTERVAL 1 MONTH))";
        case 'last_month':
            return "($col >= DATE_FORMAT(DATE_SUB(CURDATE(), INTERVAL 1 MONTH), '%Y-%m-01 00:00:00') AND $col < DATE_FORMAT(CURDATE(), '%Y-%m-01 00:00:00'))";
        case 'year':
        case 'this_year':
            return "YEAR($col) = YEAR(CURDATE())";
        case 'custom':
            $f = normalizeLeadDate($dateFrom);
            $t = normalizeLeadDate($dateTo);
            if ($f && $t) {
                return "($col >= '$f 00:00:00' AND $col <= '$t 23:59:59')";
            } elseif ($f) {
                return "($col >= '$f 00:00:00')";
            }
            return "($col >= CURDATE() AND $col < CURDATE() + INTERVAL 1 DAY)";
        case 'all':
            return "1=1";
        case 'today':
        default:
            return "($col >= CURDATE() AND $col < CURDATE() + INTERVAL 1 DAY)";
    }
}

function updateCurrentCallingDatabase(mysqli $link, int $userId, string $database): void {
    $stmt = $link->prepare('UPDATE ' . tn('TBL_USERS') . ' SET current_calling_db = ? WHERE ID = ?');
    if (!$stmt) return;
    $stmt->bind_param('si', $database, $userId);
    $stmt->execute();
    $stmt->close();
}

function synchronizeMobileCallResult(mysqli $link, int $recordId, string $source, int $userId, string $status, int $duration): void {
    $source = $source === 'TEMP' ? 'TEMP' : 'MAIN';
    $connected = $duration > 0 ? 1 : 0;

    if ($source === 'TEMP') {
        $primary = $link->prepare("UPDATE " . tn('TBL_TEMP') . " SET CALL_DIALED_STATUS = ?, CALL_DIALED_TELECALLER = ?, LAST_DIALED_DATE_TIME = NOW(), LAST_CONNECTED_PERIOD = CASE WHEN ? = 1 THEN NOW() ELSE LAST_CONNECTED_PERIOD END, BATCH_ASSIGNED_AT = NULL WHERE ID = ?");
        $primary->bind_param('siii', $status, $userId, $connected, $recordId);
    } else {
        $primary = $link->prepare("UPDATE " . tn('TBL_MAIN') . " SET MAINDATABASE_CALL_DIALED_STATUS = ?, MAINDATABASE_CALL_DIALED_USER = ?, MAINDATABASE_CALL_DIAL_TIME = NOW(), LAST_DIALED_DATE_TIME = NOW(), LAST_CONNECTED_PERIOD = CASE WHEN ? = 1 THEN NOW() ELSE LAST_CONNECTED_PERIOD END, BATCH_ASSIGNED_AT = NULL WHERE ID = ?");
        $primary->bind_param('siii', $status, $userId, $connected, $recordId);
    }
    if ($primary) {
        $primary->execute();
        $primary->close();
    }
}

// -----------------------------------------------------------------------------
// 0. TELECALLER PROFILE FALLBACK (/profile and /me)
// -----------------------------------------------------------------------------
if (in_array($relativePath, ['/profile', '/profile/', '/me', '/me/', '/user', '/user/'])) {
    $fullProfile = getFullUserProfileData($link, $userId);
    $dbAccess = getUserDatabaseAccess($userId);
    $teamIds = getUserAssignedTeamIds($userId);
    apiSuccess(array_merge($fullProfile ?: [], [
        'user' => $fullProfile,
        'profile' => $fullProfile,
        'database_access' => $dbAccess,
        'assigned_teams' => $teamIds,
    ]));
}

// -----------------------------------------------------------------------------
// 1. DASHBOARD STATS
// -----------------------------------------------------------------------------
if ($relativePath === '/dashboard' || $relativePath === '/dashboard/') {
    if ($_SERVER['REQUEST_METHOD'] !== 'GET') apiError(405, 'Method not allowed');
    
    // Calculate today's stats from call_logs for this user
    $sqlLogs = "SELECT 
        COUNT(*) as total_calls,
        SUM(CASE WHEN call_duration > 0 THEN 1 ELSE 0 END) as connected_calls,
        SUM(call_duration) as total_talk_time
    FROM " . tn('TBL_CALL_LOGS') . "
    WHERE user_id = ? AND created_at >= CURDATE() AND created_at < CURDATE() + INTERVAL 1 DAY";
    
    $stmt = $link->prepare($sqlLogs);
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $logRow = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    
    $todayCalls = (int)($logRow['total_calls'] ?? 0);
    $todayConnected = (int)($logRow['connected_calls'] ?? 0);
    $todayTalkTime = (int)($logRow['total_talk_time'] ?? 0);
    
    $cacheKey = 'cached_queue_counts_' . $userId;
    $pendingCount = null;
    $stmtCache = $link->prepare("SELECT setting_value, UNIX_TIMESTAMP(updated_at) as ts FROM " . tn('TBL_APP_SETTINGS') . " WHERE setting_key = ? LIMIT 1");
    if ($stmtCache) {
        $stmtCache->bind_param('s', $cacheKey);
        $stmtCache->execute();
        $cacheRow = $stmtCache->get_result()->fetch_assoc();
        $stmtCache->close();
        if ($cacheRow && isset($cacheRow['ts']) && (time() - (int)$cacheRow['ts']) < 45) {
            $pendingCount = (int)$cacheRow['setting_value'];
        }
    }

    if ($pendingCount === null) {
        $pendingCount = 0;
        
        $sqlTemp = "SELECT COUNT(*) as c FROM " . tn('TBL_TEMP') . " 
            WHERE (CALL_DIALED_TELECALLER = ? OR CALL_DIALED_TELECALLER IS NULL)
            AND (CALL_DIALED_STATUS IS NULL OR CALL_DIALED_STATUS = '' OR CALL_DIALED_STATUS = 'Pending' OR CALL_DIALED_STATUS = 'Not Called')
            AND LOWER(COALESCE(CALL_DIALED_STATUS, '')) NOT IN ('do not call', 'dnd', 'dnc', 'dnd number', 'do not disturb', 'do_not_call', 'do_not_disturb', 'not_connected_dnd')
            AND NOT EXISTS (
                SELECT 1 FROM " . tn('TBL_MAIN') . " m 
                WHERE m.MAINDATABASE_MOBILE = " . tn('TBL_TEMP') . ".CUST_MOBILE 
                AND LOWER(m.MAINDATABASE_CALL_DIALED_STATUS) IN ('do not call', 'dnd', 'dnc', 'dnd number', 'do not disturb', 'do_not_call', 'do_not_disturb', 'not_connected_dnd')
            )
            AND NOT EXISTS (
                SELECT 1 FROM " . tn('TBL_TEMP') . " t2 
                WHERE t2.CUST_MOBILE = " . tn('TBL_TEMP') . ".CUST_MOBILE 
                AND LOWER(t2.CALL_DIALED_STATUS) IN ('do not call', 'dnd', 'dnc', 'dnd number', 'do not disturb', 'do_not_call', 'do_not_disturb', 'not_connected_dnd')
            )
            AND NOT EXISTS (
                SELECT 1 FROM " . tn('TBL_DND_REGISTRY') . " dr 
                WHERE dr.phone_number = RIGHT(REGEXP_REPLACE(" . tn('TBL_TEMP') . ".CUST_MOBILE, '[^0-9]', ''), 10)
            )";
        $stmt = $link->prepare($sqlTemp);
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $tempRow = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        $pendingCount += (int)($tempRow['c'] ?? 0);
        
        $sqlMain = "SELECT COUNT(*) as c FROM " . tn('TBL_MAIN') . " 
            WHERE (MAINDATABASE_CALL_DIALED_USER = ? OR MAINDATABASE_CALL_DIALED_USER IS NULL)
            AND (MAINDATABASE_CALL_DIALED_STATUS = 'Not Called' OR MAINDATABASE_CALL_DIALED_STATUS = 'Pending' OR MAINDATABASE_CALL_DIALED_STATUS IS NULL OR MAINDATABASE_CALL_DIALED_STATUS = '')
            AND LOWER(COALESCE(MAINDATABASE_CALL_DIALED_STATUS, '')) NOT IN ('do not call', 'dnd', 'dnc', 'dnd number', 'do not disturb', 'do_not_call', 'do_not_disturb', 'not_connected_dnd')
            AND NOT EXISTS (
                SELECT 1 FROM " . tn('TBL_TEMP') . " t 
                WHERE t.CUST_MOBILE = " . tn('TBL_MAIN') . ".MAINDATABASE_MOBILE 
                AND LOWER(t.CALL_DIALED_STATUS) IN ('do not call', 'dnd', 'dnc', 'dnd number', 'do not disturb', 'do_not_call', 'do_not_disturb', 'not_connected_dnd')
            )
            AND NOT EXISTS (
                SELECT 1 FROM " . tn('TBL_DND_REGISTRY') . " dr 
                WHERE dr.phone_number = RIGHT(REGEXP_REPLACE(" . tn('TBL_MAIN') . ".MAINDATABASE_MOBILE, '[^0-9]', ''), 10)
            )";
        $stmt = $link->prepare($sqlMain);
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $mainRow = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        $pendingCount += (int)($mainRow['c'] ?? 0);

        $upStmt = $link->prepare("INSERT INTO " . tn('TBL_APP_SETTINGS') . " (setting_key, setting_value, description, updated_at) VALUES (?, ?, 'Telecaller pending queue cache', NOW()) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_at = NOW()");
        if ($upStmt) {
            $pendingStr = (string)$pendingCount;
            $upStmt->bind_param('ss', $cacheKey, $pendingStr);
            $upStmt->execute();
            $upStmt->close();
        }
    }
    
    // Check user calling limit & monthly target
    $uLimitRes = $link->query("SELECT daily_calling_limit, monthly_disbursement_limit FROM " . tn('TBL_USERS') . " WHERE ID = $userId LIMIT 1");
    $uLimitRow = $uLimitRes ? $uLimitRes->fetch_assoc() : [];
    $dailyCallingLimit = isset($uLimitRow['daily_calling_limit']) ? (int)$uLimitRow['daily_calling_limit'] : 250;
    $monthlyDisbLimit = isset($uLimitRow['monthly_disbursement_limit']) ? (float)$uLimitRow['monthly_disbursement_limit'] : 1500000.00;

    $engSummary = function_exists('getTelecallerEngagementSummary') ? getTelecallerEngagementSummary($link, $userId) : null;

    apiSuccess([
        'today_calls' => $todayCalls,
        'today_connected' => $todayConnected,
        'today_talk_time' => $todayTalkTime,
        'today_pending' => $pendingCount,
        'total_assigned' => $todayCalls + $pendingCount,
        'daily_calling_limit' => $dailyCallingLimit,
        'monthly_disbursement_limit' => $monthlyDisbLimit,
        'daily_calls_target' => $dailyCallingLimit,
        'monthly_disbursement_target' => $monthlyDisbLimit,
        'calling_limit_progress_pct' => $dailyCallingLimit > 0 ? round(($todayConnected / $dailyCallingLimit) * 100, 1) : 0,
        'engagement' => $engSummary,
        'banks' => getActiveBankNames($link),
    ]);

} elseif ($relativePath === '/banks' || $relativePath === '/banks/') {
    if ($_SERVER['REQUEST_METHOD'] !== 'GET') apiError(405, 'Method not allowed');
    apiSuccess([
        'banks' => getActiveBankNames($link),
        'items' => getActiveBankItems($link),
    ]);

// -----------------------------------------------------------------------------
// 2. LEAD DISTRIBUTION ENGINE ROUTES (Kotlin v1.2.0 & Next-Gen Calling Desk)
// -----------------------------------------------------------------------------
} elseif ($relativePath === '/calling/claim' || $relativePath === '/calling/claim/' || $relativePath === '/call-buckets/claim' || $relativePath === '/call-buckets/claim/') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') apiError(405, 'Method not allowed');
    if (defined('FEATURE_LEAD_ENGINE_ALLOCATION_ENABLED') && !FEATURE_LEAD_ENGINE_ALLOCATION_ENABLED) {
        apiError(503, 'Lead allocation is under scheduled maintenance. Please use web desk or standard batch queue.');
    }
    $input = apiReadJson();
    $companyCode = getenv('COMPANY_CODE') ?: ($_SERVER['HTTP_X_COMPANY_CODE'] ?? 'default');
    $deviceId = trim((string)($input['device_id'] ?? 'device_unknown'));
    $sessionEpoch = max(1, (int)($input['session_epoch'] ?? 1));
    $claimRequestId = trim((string)($input['claim_request_id'] ?? ''));
    if ($claimRequestId === '') {
        $claimRequestId = cnGenerateUuid();
    }
    $batchSize = 15;
    $prefetch = !empty($input['prefetch']);
    $forceFresh = !empty($input['fresh']);

    try {
        $res = claimLeadBatch($link, $userId, $companyCode, $deviceId, $sessionEpoch, $claimRequestId, $batchSize, $prefetch, $forceFresh);
        if (!empty($res['success']) && isset($res['total_allocated']) && (int)$res['total_allocated'] === 0) {
            noticeCheckAfterEmptyBatch($link);
        }
        if (!empty($res['error'])) {
            apiError($res['code'] ?? 400, $res['message'] ?? 'Error claiming batch');
        }
        apiSuccess($res);
    } catch (Throwable $e) {
        error_log('claimLeadBatch error: ' . $e->getMessage() . "\n" . $e->getTraceAsString());
        apiError(500, 'claimLeadBatch error: ' . $e->getMessage() . ' on line ' . $e->getLine() . ' in ' . basename($e->getFile()));
    }

} elseif ($relativePath === '/calls/active' || $relativePath === '/calls/active/') {
    if ($_SERVER['REQUEST_METHOD'] !== 'GET') apiError(405, 'Method not allowed');
    $res = getActiveCallLock($link, $userId);
    apiSuccess($res ?: ['has_active_call' => false, 'call' => null]);

} elseif ($relativePath === '/calls/start' || $relativePath === '/calls/start/' || preg_match('#^/calls/(\d+)/start-call$#', $relativePath, $startMatches)) {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') apiError(405, 'Method not allowed');
    $input = apiReadJson();
    $leadId = !empty($startMatches[1]) ? (int)$startMatches[1] : (int)($input['lead_id'] ?? ($input['record_id'] ?? 0));
    $reservationToken = trim((string)($input['reservation_token'] ?? ''));
    $source = strtoupper(trim((string)($input['source'] ?? 'TEMP'))) === 'TEMP' ? 'TEMP' : 'MAIN';
    $deviceId = trim((string)($input['device_id'] ?? 'device_unknown'));
    $sessionEpoch = max(1, (int)($input['session_epoch'] ?? 1));

    if (empty($reservationToken) && !empty($input['bucket_id'])) {
        $bId = trim((string)$input['bucket_id']);
        $qToken = $link->prepare("SELECT reservation_token FROM lead_reservations WHERE batch_uuid = ? AND lead_id = ? AND source = ? LIMIT 1");
        if ($qToken) {
            $qToken->bind_param('sis', $bId, $leadId, $source);
            $qToken->execute();
            $tRow = $qToken->get_result()->fetch_assoc();
            $qToken->close();
            if ($tRow) {
                $reservationToken = (string)$tRow['reservation_token'];
            }
        }
    }

    if (empty($reservationToken)) {
        apiError(400, 'reservation_token is required');
    }

    $res = startCallLock($link, $userId, $reservationToken, $leadId, $source, $deviceId, $sessionEpoch);
    if (!empty($res['error'])) {
        apiError($res['code'] ?? 400, $res['message'] ?? 'Error starting call');
    }
    apiSuccess($res);

} elseif ($relativePath === '/calling/heartbeat' || $relativePath === '/calling/heartbeat/' || preg_match('#^/call-buckets/([^/]+)/renew$#', $relativePath, $renewMatches)) {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') apiError(405, 'Method not allowed');
    $input = apiReadJson();
    $batchUuid = !empty($renewMatches[1]) ? trim((string)$renewMatches[1]) : trim((string)($input['batch_uuid'] ?? ($input['bucket_uuid'] ?? ($input['bucket_id'] ?? ''))));
    $deviceId = trim((string)($input['device_id'] ?? 'device_unknown'));
    $sessionEpoch = max(1, (int)($input['session_epoch'] ?? 1));
    $reservationTokens = isset($input['reservation_tokens']) && is_array($input['reservation_tokens']) ? $input['reservation_tokens'] : [];

    if (empty($batchUuid)) {
        apiError(400, 'batch_uuid is required');
    }

    $res = renewBucketHeartbeat($link, $userId, $batchUuid, $deviceId, $sessionEpoch, $reservationTokens);
    if (!empty($res['error'])) {
        apiError($res['code'] ?? 400, $res['message'] ?? 'Error renewing heartbeat');
    }
    apiSuccess($res);

} elseif (preg_match('#^/calls/(\d+)/abandon$#', $relativePath, $abandonMatches)) {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') apiError(405, 'Method not allowed');
    $input = apiReadJson();
    $reservationToken = trim((string)($input['reservation_token'] ?? ''));
    $reason = trim((string)($input['reason'] ?? 'USER_CANCELED'));
    if (empty($reservationToken)) {
        apiError(400, 'reservation_token is required');
    }
    $res = abandonCallLock($link, $userId, $reservationToken, $reason);
    if (!empty($res['error'])) {
        apiError($res['code'] ?? 400, $res['message'] ?? 'Error abandoning call lock');
    }
    apiSuccess($res);

} elseif (preg_match('#^/calls/(\d+)/skip$#', $relativePath, $skipMatches) || $relativePath === '/calls/skip' || $relativePath === '/calling/skip') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') apiError(405, 'Method not allowed');
    $input = apiReadJson();
    $leadId = !empty($skipMatches[1]) ? (int)$skipMatches[1] : (int)($input['record_id'] ?? ($input['lead_id'] ?? 0));
    $source = trim((string)($input['source'] ?? ($input['database'] ?? 'MAIN')));
    $reservationToken = trim((string)($input['reservation_token'] ?? ''));
    if ($leadId <= 0 && empty($reservationToken)) {
        apiError(400, 'lead_id or reservation_token is required');
    }
    $res = skipLeadReservation($link, $userId, $leadId, $source, $reservationToken ?: null);
    if (!empty($res['error'])) {
        apiError($res['code'] ?? 400, $res['message'] ?? 'Error skipping lead');
    }
    apiSuccess($res);

} elseif ($relativePath === '/calling/release' || $relativePath === '/calling/release/' || preg_match('#^/call-buckets/([^/]+)/close$#', $relativePath, $closeMatches)) {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') apiError(405, 'Method not allowed');
    apiReadJson();
    $res = releaseAllActiveBatchesForUser($link, $userId);
    apiSuccess($res);

} elseif ($relativePath === '/calls/sync' || $relativePath === '/calls/sync/') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') apiError(405, 'Method not allowed');
    $input = apiReadJson(['calls']);
    $calls = isset($input['calls']) && is_array($input['calls']) ? $input['calls'] : [];
    $results = [];
    $notifyCallingExhaustion = false;

    foreach ($calls as $callItem) {
        if (!is_array($callItem)) {
            $results[] = ['client_call_id' => '', 'status' => 'ERROR', 'log_id' => null, 'replayed' => false, 'reconciliation' => 'FAILED'];
            continue;
        }
        $clientCallId = trim((string)($callItem['client_call_id'] ?? ''));
        $recId = (int)($callItem['record_id'] ?? ($callItem['lead_id'] ?? 0));
        $src = strtoupper(trim((string)($callItem['source'] ?? 'TEMP'))) === 'TEMP' ? 'TEMP' : 'MAIN';
        $status = trim((string)($callItem['call_status'] ?? ($callItem['status'] ?? 'Connected')));
        $dur = (int)($callItem['call_duration'] ?? ($callItem['duration'] ?? 0));
        $notes = trim((string)($callItem['notes'] ?? ''));
        $callTime = normalizeFollowupDate((string)($callItem['call_time'] ?? '')) ?? date('Y-m-d H:i:s');
        $resToken = trim((string)($callItem['reservation_token'] ?? ''));

        if ($clientCallId !== '') {
            $chk = $link->prepare("SELECT id FROM " . tn('TBL_CALL_LOGS') . " WHERE user_id = ? AND client_call_id = ? LIMIT 1");
            if ($chk) {
                $chk->bind_param('is', $userId, $clientCallId);
                $chk->execute();
                $existingLog = $chk->get_result()->fetch_assoc();
                $chk->close();
                if ($existingLog) {
                    $results[] = [
                        'client_call_id' => $clientCallId,
                        'status' => 'SAVED',
                        'log_id' => (int)$existingLog['id'],
                        'replayed' => true,
                        'reconciliation' => 'STATUS_SUPERSEDED'
                    ];
                    continue;
                }
            }
        }

        $timingTier = ($dur === 0) ? 'NOT_CONNECTED' : (($dur <= 20) ? 'CONNECTED_SHORT' : 'CONNECTED_CONVERSATION');
        $reqHash = hash('sha256', json_encode($callItem, JSON_UNESCAPED_UNICODE));

        if (!acquireTenantAllocLock($link)) {
            $results[] = ['client_call_id' => $clientCallId, 'status' => 'ERROR', 'log_id' => null, 'replayed' => false, 'reconciliation' => 'FAILED'];
            continue;
        }
        $reportMode = (new mysqli_driver())->report_mode;
        try {
            mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
            $link->begin_transaction();
            $phone = normalize_indian_phone(fetchLeadPhone($link, $src, $recId));
            $wasUnused = $phone !== null && !isDndCallStatus($status) && callingHasUnusedNumbers($link, $phone);
            $logClientId = $clientCallId === '' ? null : $clientCallId;
            $insLog = $link->prepare("INSERT INTO " . tn('TBL_CALL_LOGS') . " (record_id, client_contact_id, source, user_id, call_status, call_duration, total_duration, timing_classification, notes, call_time, client_call_id, request_hash, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())");
            $insLog->bind_param('iisisiisssss', $recId, $recId, $src, $userId, $status, $dur, $dur, $timingTier, $notes, $callTime, $logClientId, $reqHash);
            $insLog->execute();
            $newLogId = (int)$insLog->insert_id;
            $insLog->close();

            synchronizeMobileCallResult($link, $recId, $src, $userId, $status, $dur);

            if (!empty($resToken)) {
                $stmt = $link->prepare('SELECT id FROM lead_reservations WHERE reservation_token = ? AND telecaller_id = ? AND source = ? AND lead_id = ?');
                $reservation = callingQueryRows($stmt, 'sisi', [$resToken, $userId, $src, $recId])[0] ?? null;
                if ($reservation) {
                    completeCallingReservation($link, (int)$reservation['id'], $userId, $newLogId, $logClientId);
                }
            }

            $exhausted = $wasUnused && queueCallingExhaustionAlert($link, 'log:' . $newLogId);
            $link->commit();
            $notifyCallingExhaustion = $notifyCallingExhaustion || $exhausted;

            $results[] = [
                'client_call_id' => $clientCallId,
                'status' => 'SAVED',
                'log_id' => $newLogId,
                'replayed' => false,
                'reconciliation' => 'STATUS_UPDATED'
            ];
        } catch (Throwable $e) {
            $link->rollback();
            if ((int)$e->getCode() === 1062 && $clientCallId !== '') {
                $stmt = $link->prepare('SELECT id FROM ' . tn('TBL_CALL_LOGS') . ' WHERE user_id = ? AND client_call_id = ?');
                $saved = callingQueryRows($stmt, 'is', [$userId, $clientCallId])[0] ?? null;
                if ($saved) {
                    $results[] = ['client_call_id' => $clientCallId, 'status' => 'SAVED', 'log_id' => (int)$saved['id'], 'replayed' => true, 'reconciliation' => 'STATUS_SUPERSEDED'];
                    continue;
                }
            }
            error_log('Offline call sync: ' . $e->getMessage());
            $results[] = [
                'client_call_id' => $clientCallId,
                'status' => 'ERROR',
                'log_id' => null,
                'replayed' => false,
                'reconciliation' => 'FAILED'
            ];
        } finally {
            mysqli_report($reportMode);
            releaseTenantAllocLock($link);
        }
    }

    if ($notifyCallingExhaustion) {
        publishCallingExhaustionAlerts($link);
    }

    apiSuccess([
        'total_submitted' => count($calls),
        'processed' => count($results),
        'results' => $results
    ]);

// -----------------------------------------------------------------------------
// 3. UNIFIED BATCH LEADS FETCH (Flutter App & Web CRM Adapter via Engine)
// -----------------------------------------------------------------------------
} elseif ($relativePath === '/batch-leads' || $relativePath === '/batch-leads/') {
    if ($_SERVER['REQUEST_METHOD'] !== 'GET') apiError(405, 'Method not allowed');
    
    $limit = 15;
    $companyCode = getenv('COMPANY_CODE') ?: ($_SERVER['HTTP_X_COMPANY_CODE'] ?? 'default');
    $deviceId = trim((string)($_GET['device_id'] ?? 'device_legacy_adapter'));
    $sessionEpoch = max(1, (int)($_GET['session_epoch'] ?? 1));
    $claimRequestId = trim((string)($_GET['claim_request_id'] ?? ''));
    if ($claimRequestId === '') {
        $claimRequestId = cnGenerateUuid();
    }
    
    try {
        $claimRes = claimLeadBatch($link, $userId, $companyCode, $deviceId, $sessionEpoch, $claimRequestId, $limit, false);
        if (!empty($claimRes['success']) && isset($claimRes['total_allocated']) && (int)$claimRes['total_allocated'] === 0) {
            noticeCheckAfterEmptyBatch($link);
        }
        if (!empty($claimRes['error'])) {
            apiError($claimRes['code'] ?? 400, $claimRes['message'] ?? 'Error claiming batch');
        }
        $leads = $claimRes['leads'] ?? [];
        $hasTemp = false;
        $hasMain = false;
        foreach ($leads as $l) {
            if (($l['source'] ?? '') === 'TEMP') $hasTemp = true;
            if (($l['source'] ?? '') === 'MAIN') $hasMain = true;
        }
        $currentDb = ($hasTemp && $hasMain) ? 'MIXED' : ($hasTemp ? 'TEMPORARY' : 'MAIN');
        if ($hasTemp) updateCurrentCallingDatabase($link, $userId, 'temporary');
        elseif ($hasMain) updateCurrentCallingDatabase($link, $userId, 'main');
        
        apiSuccess([
            'batch_uuid' => $claimRes['batch_uuid'] ?? '',
            'bucket_id' => $claimRes['bucket_id'] ?? ($claimRes['batch_uuid'] ?? ''),
            'current_database' => $currentDb,
            'lease_duration_minutes' => 120,
            'lease_duration_seconds' => 7200,
            'expires_at' => $claimRes['expires_at'] ?? null,
            'leads' => $leads,
            'count' => count($leads),
            'limit' => $limit,
        ]);
    } catch (Throwable $e) {
        error_log('batch-leads error: ' . $e->getMessage() . "\n" . $e->getTraceAsString());
        apiError(500, 'batch-leads error: ' . $e->getMessage());
    }

// -----------------------------------------------------------------------------
// 3. NEXT-CALL (Single Lead Fallback via Unified Engine)
// -----------------------------------------------------------------------------
} elseif ($relativePath === '/next-call' || $relativePath === '/next-call/') {
    if ($_SERVER['REQUEST_METHOD'] !== 'GET') apiError(405, 'Method not allowed');
    
    $companyCode = getenv('COMPANY_CODE') ?: ($_SERVER['HTTP_X_COMPANY_CODE'] ?? 'default');
    $deviceId = trim((string)($_GET['device_id'] ?? 'device_next_call'));
    $sessionEpoch = max(1, (int)($_GET['session_epoch'] ?? 1));
    $claimRequestId = cnGenerateUuid();
    
    try {
        $claimRes = claimLeadBatch($link, $userId, $companyCode, $deviceId, $sessionEpoch, $claimRequestId, 1, false);
        if (!empty($claimRes['success']) && isset($claimRes['total_allocated']) && (int)$claimRes['total_allocated'] === 0) {
            noticeCheckAfterEmptyBatch($link);
        }
        if (!empty($claimRes['error'])) {
            apiError($claimRes['code'] ?? 400, $claimRes['message'] ?? 'Error fetching next call');
        }
        $leads = $claimRes['leads'] ?? [];
        if (!empty($leads)) {
            $lead = $leads[0];
            $source = $lead['source'];
            if ($source === 'TEMP') updateCurrentCallingDatabase($link, $userId, 'temporary');
            else updateCurrentCallingDatabase($link, $userId, 'main');
            
            $mob = $lead['mobile'] ?? '';
            apiSuccess([
                'source' => $source,
                'record_id' => (int)$lead['id'],
                'lead_id' => (int)$lead['id'],
                'reservation_token' => $lead['reservation_token'] ?? '',
                'priority' => $lead['priority'] ?? 'P0',
                'customer' => [
                    'name' => $lead['name'] ?? '',
                    'mobile' => $mob,
                    'dial_phone' => $lead['dial_phone'] ?? format_indian_phone($mob, 'e164'),
                    'dial_uri' => $lead['dial_uri'] ?? format_indian_phone($mob, 'dial_uri'),
                    'formatted_mobile' => $lead['formatted_mobile'] ?? format_indian_phone($mob, 'display'),
                    'company' => $lead['company'] ?? '',
                    'package' => $lead['package'] ?? '',
                    'other_info' => $lead['other_info'] ?? '',
                ],
                'upload_time' => $lead['upload_time'] ?? null,
                'last_status' => $lead['last_status'] ?? 'Not Called',
                'last_call_time' => $lead['last_call_time'] ?? null,
            ]);
        }
        
        apiSuccess(['message' => 'No calls available at this time']);
    } catch (Throwable $e) {
        error_log('next-call error: ' . $e->getMessage() . "\n" . $e->getTraceAsString());
        apiError(500, 'next-call error: ' . $e->getMessage());
    }


// -----------------------------------------------------------------------------
// 4. SUBMIT CALL RESULT & DETAILED ANALYTICS
// -----------------------------------------------------------------------------
} elseif (preg_match('#^/calls/(\d+)/complete$#', $relativePath, $matches)) {
    $callCompletionRecordId = (int)$matches[1];
    require __DIR__ . '/submit_call.php';
    exit;
// -----------------------------------------------------------------------------
// 5. SHARP CALL REPORTING SUMMARY ANALYTICS
// -----------------------------------------------------------------------------
} elseif ($relativePath === '/reports/summary' || $relativePath === '/reports/summary/') {
    if ($_SERVER['REQUEST_METHOD'] !== 'GET') apiError(405, 'Method not allowed');
    
    $period = $_GET['period'] ?? 'today';
    $dateFrom = $_GET['date_from'] ?? null;
    $dateTo = $_GET['date_to'] ?? null;
    
    $dateCond = buildDateCondition($period, $dateFrom, $dateTo, 'COALESCE(call_time, created_at)');
    
    // Calculate aggregate metrics using duration_seconds
    $sql = "SELECT 
        COUNT(*) as total_calls,
        COALESCE(SUM(call_duration), 0) as total_duration,
        COALESCE(AVG(call_duration), 0) as avg_duration,
        COALESCE(SUM(CASE WHEN call_duration > 0 THEN 1 ELSE 0 END), 0) as connected_calls,
        COALESCE(SUM(CASE WHEN call_duration = 0 THEN 1 ELSE 0 END), 0) as not_connected_calls,
        COALESCE(SUM(CASE WHEN call_duration > 0 AND call_duration <= 20 THEN 1 ELSE 0 END), 0) as connected_short_calls,
        COALESCE(SUM(CASE WHEN call_duration > 20 THEN 1 ELSE 0 END), 0) as connected_conversation_calls
    FROM " . tn('TBL_CALL_LOGS') . "
    WHERE user_id = ? AND $dateCond";
    
    $stmt = $link->prepare($sql);
    if (!$stmt) throw new Exception("Prepare failed for summary: " . $link->error);
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $agg = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    
    $totalCalls = (int)($agg['total_calls'] ?? 0);
    $totalDuration = (int)($agg['total_duration'] ?? 0);
    $avgDuration = round((float)($agg['avg_duration'] ?? 0), 1);
    $connectedCalls = (int)($agg['connected_calls'] ?? 0);
    $connectionRate = $totalCalls > 0 ? round(($connectedCalls / $totalCalls) * 100, 1) : 0.0;
    
    // Status breakdown counts
    $sqlStatus = "SELECT call_status as status, COUNT(*) as cnt 
        FROM " . tn('TBL_CALL_LOGS') . " 
        WHERE user_id = ? AND $dateCond 
        GROUP BY status";
    $stmt = $link->prepare($sqlStatus);
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $statusRows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    
    $statusMap = [];
    foreach ($statusRows as $sr) {
        $st = $sr['status'] ?: 'Unknown';
        $statusMap[$st] = (int)$sr['cnt'];
    }
    
    // Fetch user limits for performance progress tracking
    $uLimitRes = $link->query("SELECT daily_calling_limit, monthly_disbursement_limit FROM " . tn('TBL_USERS') . " WHERE ID = $userId LIMIT 1");
    $uLimitRow = $uLimitRes ? $uLimitRes->fetch_assoc() : [];
    $userDailyLimit = isset($uLimitRow['daily_calling_limit']) ? (int)$uLimitRow['daily_calling_limit'] : 250;
    $userMonthlyDisb = isset($uLimitRow['monthly_disbursement_limit']) ? (float)$uLimitRow['monthly_disbursement_limit'] : 1500000.00;

    apiSuccess([
        'period' => $period,
        'total_calls' => $totalCalls,
        'total_duration_seconds' => $totalDuration,
        'avg_duration_seconds' => $avgDuration,
        'connected_calls' => $connectedCalls,
        'connection_rate_percent' => $connectionRate,
        'daily_calling_limit' => $userDailyLimit,
        'daily_call_target' => $userDailyLimit,
        'monthly_disbursement_limit' => $userMonthlyDisb,
        'monthly_disbursement_target' => $userMonthlyDisb,
        'calling_limit_progress_pct' => $userDailyLimit > 0 ? round(($connectedCalls / $userDailyLimit) * 100, 1) : 0,
        'timing_tiers' => [
            'not_connected' => (int)($agg['not_connected_calls'] ?? 0),
            'connected_short' => (int)($agg['connected_short_calls'] ?? 0),
            'connected_conversation' => (int)($agg['connected_conversation_calls'] ?? 0),
        ],
        'status_breakdown' => empty($statusMap) ? (object)[] : (object)$statusMap,
        'dispositions' => empty($statusMap) ? (object)[] : (object)$statusMap,
        'engagement' => function_exists('getTelecallerEngagementSummary') ? getTelecallerEngagementSummary($link, $userId) : null,
    ]);

// -----------------------------------------------------------------------------
// 6. DETAILED CALLS LIST (Dialed History joined with customer data)
// -----------------------------------------------------------------------------
} elseif ($relativePath === '/calls' || $relativePath === '/calls/') {
    if ($_SERVER['REQUEST_METHOD'] !== 'GET') apiError(405, 'Method not allowed');
    
    $page = max(1, (int)($_GET['page'] ?? 1));
    $limit = min(100, max(1, (int)($_GET['limit'] ?? 30)));
    $offset = ($page - 1) * $limit;
    
    $period = $_GET['period'] ?? 'today';
    $dateFrom = $_GET['date_from'] ?? null;
    $dateTo = $_GET['date_to'] ?? null;
    $statusFilter = $_GET['status'] ?? null;
    $timingFilter = $_GET['timing_tier'] ?? null;
    $search = trim($_GET['search'] ?? '');
    
    $dateCond = buildDateCondition($period, $dateFrom, $dateTo, 'COALESCE(cl.call_time, cl.created_at)');
    
    $whereParts = ["cl.user_id = $userId", $dateCond];
    if ($statusFilter && $statusFilter !== 'all') {
        $escStatus = $link->real_escape_string($statusFilter);
        $whereParts[] = "cl.call_status = '$escStatus'";
    }
    if ($timingFilter && $timingFilter !== 'all') {
        if ($timingFilter === 'NOT_CONNECTED') {
            $whereParts[] = "cl.call_duration = 0";
        } elseif ($timingFilter === 'CONNECTED_SHORT') {
            $whereParts[] = "(cl.call_duration > 0 AND cl.call_duration <= 20)";
        } elseif ($timingFilter === 'CONNECTED_CONVERSATION') {
            $whereParts[] = "cl.call_duration > 20";
        }
    }
    
    if ($search !== '') {
        $escSearch = $link->real_escape_string($search);
        $whereParts[] = "(m.MAINDATABASE_NAME LIKE '%$escSearch%' OR m.MAINDATABASE_MOBILE LIKE '%$escSearch%' OR m.MAINDATABASE_COMPANY LIKE '%$escSearch%' OR t.CUST_NAME LIKE '%$escSearch%' OR t.CUST_MOBILE LIKE '%$escSearch%' OR cl.notes LIKE '%$escSearch%')";
    }
    
    $whereSql = implode(' AND ', $whereParts);
    
    // Total count query
    if ($search !== '') {
        $countSql = "SELECT COUNT(*) as c FROM " . tn('TBL_CALL_LOGS') . " cl 
                     LEFT JOIN " . tn('TBL_MAIN') . " m ON (cl.source != 'TEMP') AND cl.record_id = m.ID
                     LEFT JOIN " . tn('TBL_TEMP') . " t ON (cl.source = 'TEMP') AND cl.record_id = t.ID
                     WHERE $whereSql";
    } else {
        $countSql = "SELECT COUNT(*) as c FROM " . tn('TBL_CALL_LOGS') . " cl WHERE $whereSql";
    }
    $cRes = $link->query($countSql);
    $totalCount = $cRes ? (int)$cRes->fetch_assoc()['c'] : 0;
    
    // Rich joined query
    $sql = "SELECT 
        cl.id as log_id,
        cl.record_id as record_id,
        cl.source as source,
        cl.call_status as call_status,
        cl.call_duration as call_duration,
        cl.total_duration,
        COALESCE(NULLIF(cl.timing_classification, ''), CASE
            WHEN cl.call_duration = 0 THEN 'NOT_CONNECTED'
            WHEN cl.call_duration <= 20 THEN 'CONNECTED_SHORT'
            ELSE 'CONNECTED_CONVERSATION'
        END) as timing_classification,
        cl.notes,
        cl.metadata,
        cl.next_followup,
        cl.recording_url,
        cl.sim_slot,
        cl.call_time,
        cl.dial_time,
        cl.call_end_time,
        cl.created_at,
        u.NAME as user_name,
        COALESCE(m.MAINDATABASE_NAME, t.CUST_NAME, '') as customer_name,
        COALESCE(m.MAINDATABASE_MOBILE, t.CUST_MOBILE, '') as customer_mobile,
        COALESCE(m.MAINDATABASE_COMPANY, t.CUST_COMPANY, '') as customer_company,
        COALESCE(m.MAINDATABASE_PACKAGE, t.CUST_PACKAGE, '') as customer_package
    FROM " . tn('TBL_CALL_LOGS') . " cl
    LEFT JOIN " . tn('TBL_USERS') . " u ON cl.user_id = u.ID
    LEFT JOIN " . tn('TBL_MAIN') . " m ON (cl.source != 'TEMP') AND cl.record_id = m.ID
    LEFT JOIN " . tn('TBL_TEMP') . " t ON (cl.source = 'TEMP') AND cl.record_id = t.ID
    WHERE $whereSql
    ORDER BY cl.created_at DESC
    LIMIT $offset, $limit";
    
    $res = $link->query($sql);
    if (!$res) throw new Exception("Query failed for calls: " . $link->error . " | SQL: " . $sql);
    
    $calls = [];
    while ($r = $res->fetch_assoc()) {
        $calls[] = [
            'log_id' => (int)$r['log_id'],
            'record_id' => (int)$r['record_id'],
            'source' => $r['source'],
            'customer_name' => $r['customer_name'],
            'customer_mobile' => $r['customer_mobile'],
            'customer_company' => $r['customer_company'],
            'customer_package' => $r['customer_package'],
            'call_status' => $r['call_status'],
            'call_duration' => (int)$r['call_duration'],
            'total_duration' => $r['total_duration'] !== null ? (int)$r['total_duration'] : null,
            'timing_classification' => $r['timing_classification'],
            'notes' => $r['notes'] ?? '',
            'metadata' => $r['metadata'] ?? null,
            'next_followup' => $r['next_followup'] ?? null,
            'recording_url' => $r['recording_url'] ?? null,
            'sim_slot' => $r['sim_slot'] ?? null,
            'call_time' => $r['call_time'] ?? $r['created_at'],
            'dial_time' => $r['dial_time'] ?? null,
            'call_end_time' => $r['call_end_time'] ?? null,
            'created_at' => $r['created_at'],
            'user_name' => $r['user_name'] ?? '',
        ];
    }
    
    $totalPages = $totalCount > 0 ? (int)ceil($totalCount / $limit) : 1;
    apiSuccess([
        'data' => $calls,
        'pagination' => [
            'page' => $page,
            'limit' => $limit,
            'total' => $totalCount,
            'total_pages' => $totalPages,
            'has_more' => $page < $totalPages,
        ]
    ]);

// -----------------------------------------------------------------------------
// 7. RECORD CALL HISTORY
// -----------------------------------------------------------------------------
} elseif (preg_match('#^/call-history/(\d+)$#', $relativePath, $matches)) {
    if ($_SERVER['REQUEST_METHOD'] !== 'GET') apiError(405, 'Method not allowed');
    
    $recordId = (int)$matches[1];
    $rawSource = strtoupper(trim($_GET['source'] ?? 'MAIN'));
    if ($rawSource === 'TEMP' || $rawSource === 'TEMPORARY') {
        $source = 'TEMP';
    } elseif ($rawSource === 'LEADS' || $rawSource === 'LEAD') {
        $source = 'LEADS';
    } else {
        $source = 'MAIN';
    }
    
    if ($source === 'LEADS') {
        $whereRecord = "((cl.record_id = ? AND cl.source = 'LEADS') OR cl.lead_id = ?)";
        $scopeTypes = 'ii';
        $scopeParams = [$recordId, $recordId];
    } else {
        $whereRecord = "((cl.record_id = ? AND cl.source = ?) OR (cl.client_contact_id = ? AND cl.source = ?))";
        $scopeTypes = 'isis';
        $scopeParams = [$recordId, $source, $recordId, $source];
    }

    $scopeSql = '';
    if (!apiIsSuper($userRole, $userId)) {
        $historyIds = apiScopeUserIds($link, $userId, $userRole, $teamId);
        $inList = implode(',', $historyIds);
        $scopeSql = " AND cl.user_id IN ($inList)";
    }

    $sql = "SELECT id, record_id, lead_id, client_contact_id, source, user_id, call_status, call_duration, total_duration, timing_classification, notes, metadata, next_followup, recording_url, sim_slot, call_time, dial_time, call_end_time, created_at
            FROM " . tn('TBL_CALL_LOGS') . " cl
            WHERE $whereRecord" . $scopeSql . "
            ORDER BY COALESCE(cl.call_time, cl.created_at) DESC";
    $stmt = $link->prepare($sql);
    if (!$stmt) throw new Exception('Query preparation failed: ' . $link->error);
    $stmt->bind_param($scopeTypes, ...$scopeParams);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    
    apiSuccess(['data' => $rows, 'total' => count($rows)]);
    
} elseif (in_array($relativePath, ['/submit_call', '/submit_call/', '/submit_call.php', '/submit-call', '/submit-call/', '/calls/submit', '/calls/submit/', '/call/submit', '/call/submit/'], true)) {
    require __DIR__ . '/submit_call.php';
    exit;

} elseif ($relativePath === '/release-queue' || $relativePath === '/release-queue/') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') apiError(405, 'Method not allowed');
    $link->query("UPDATE " . tn('TBL_TEMP') . " SET BATCH_ASSIGNED_AT = NULL, CALL_DIALED_TELECALLER = NULL WHERE CALL_DIALED_TELECALLER = $userId AND BATCH_ASSIGNED_AT IS NOT NULL");
    $relTemp = $link->affected_rows;
    $link->query("UPDATE " . tn('TBL_MAIN') . " SET BATCH_ASSIGNED_AT = NULL, MAINDATABASE_CALL_DIALED_USER = NULL WHERE MAINDATABASE_CALL_DIALED_USER = $userId AND BATCH_ASSIGNED_AT IS NOT NULL");
    $relMain = $link->affected_rows;
    apiSuccess(['total_released' => $relTemp + $relMain]);

} elseif ($relativePath === '/team-officers' || $relativePath === '/team-officers/' || $relativePath === '/teams-and-officers') {
    if ($_SERVER['REQUEST_METHOD'] !== 'GET') apiError(405, 'Method not allowed');

    $isManagerOrAdmin = isManagerOrAdminRole($userRole, $userId);
    $isSupervisor = isSupervisorRole($userRole);

    $teams = [];
    $officers = [];

    if ($isManagerOrAdmin) {
        $teamIds = function_exists('getAuthorizedTeamIds')
            ? getAuthorizedTeamIds($link, $userId, $userRole, $teamId)
            : [];
        $staffIds = apiScopeUserIds($link, $userId, $userRole, $teamId);
        if ($teamIds) {
            $teamIn = implode(',', array_map('intval', $teamIds));
            $tRes = $link->query("SELECT ID, TEAM_NAME FROM " . tn('TBL_TEAMS') . " WHERE ID IN ($teamIn) ORDER BY TEAM_NAME ASC");
            if ($tRes) {
                while ($t = $tRes->fetch_assoc()) {
                    $teams[] = ['id' => (int)$t['ID'], 'name' => $t['TEAM_NAME']];
                }
            }
        }
        if ($staffIds) {
            $staffIn = implode(',', array_map('intval', $staffIds));
            $uRes = $link->query("SELECT ID, NAME, TEAM_ID, ROLE FROM " . tn('TBL_USERS') . " WHERE STATUS = 'Active' AND ID IN ($staffIn) ORDER BY NAME ASC");
        } else {
            $uRes = false;
        }
        if ($uRes) {
        while ($u = $uRes->fetch_assoc()) {
            $officers[] = [
                'id' => (int)$u['ID'],
                'name' => $u['NAME'],
                'team_id' => (int)($u['TEAM_ID'] ?? 0),
                'role' => $u['ROLE'],
            ];
        }
        }
    } elseif ($isSupervisor) {
        if ($teamId > 0) {
            $tStmt = $link->prepare("SELECT ID, TEAM_NAME FROM " . tn('TBL_TEAMS') . " WHERE ID = ? LIMIT 1");
            $tStmt->bind_param('i', $teamId);
            $tStmt->execute();
            $tRow = $tStmt->get_result()->fetch_assoc();
            $tStmt->close();
            if ($tRow) {
                $teams[] = ['id' => (int)$tRow['ID'], 'name' => $tRow['TEAM_NAME']];
            }
        }
        $officers[] = [
            'id' => $userId,
            'name' => ($tokenData['user_name'] ?? 'Me') . ' (Me)',
            'team_id' => (int)$teamId,
            'role' => $userRole,
        ];
        $subs = getSupervisorSubordinates($link, $userId, (int)$teamId);
        foreach ($subs as $s) {
            $officers[] = $s;
        }
    } else {
        $officers[] = ['id' => $userId, 'name' => $tokenData['user_name'] ?? 'Me', 'team_id' => (int)$teamId, 'role' => $userRole];
    }

    apiSuccess([
        'teams' => $teams,
        'officers' => $officers,
        'can_filter_teams' => $isManagerOrAdmin,
    ]);

} elseif ($relativePath === '/lookup-contact' || $relativePath === '/lookup-contact/') {
    if ($_SERVER['REQUEST_METHOD'] !== 'GET') apiError(405, 'Method not allowed');
    $rawPhone = trim($_GET['phone'] ?? ($_GET['mobile'] ?? ''));
    if ($rawPhone === '') apiError(400, 'Phone number is required');
    $cleanPhone = normalize_indian_phone($rawPhone, false) ?: substr(preg_replace('/\D/', '', $rawPhone), -10);
    if (strlen($cleanPhone) < 10) {
        apiError(400, 'Invalid phone number: must have at least 10 digits');
    }

    $stmtDnd = $link->prepare("SELECT reason FROM " . tn('TBL_DND_REGISTRY') . " WHERE phone_number = ? LIMIT 1");
    $isDnd = false;
    $dndReason = '';
    if ($stmtDnd) {
        $stmtDnd->bind_param('s', $cleanPhone);
        $stmtDnd->execute();
        $dndRow = $stmtDnd->get_result()->fetch_assoc();
        $stmtDnd->close();
        if ($dndRow) {
            $isDnd = true;
            $dndReason = $dndRow['reason'] ?: 'Registered on Do-Not-Disturb (DND)';
        }
    }

    $contactData = null;

    $stmtLead = $link->prepare("
        SELECT l.lead_id, l.cust_id, l.NAME, l.MOBILE, l.loan_type, l.loan_amount,
               l.lead_status_new, l.assigned_to, l.NOTE, l.remarks, u.NAME as officer_name
        FROM " . tn('TBL_LEADS') . " l
        LEFT JOIN " . tn('TBL_USERS') . " u ON l.assigned_to = u.ID
        WHERE l.MOBILE LIKE ?
        ORDER BY l.lead_id DESC LIMIT 1
    ");
    $phoneParam = "%$cleanPhone";
    $stmtLead->bind_param('s', $phoneParam);
    $stmtLead->execute();
    $leadRow = $stmtLead->get_result()->fetch_assoc();
    $stmtLead->close();

    if ($leadRow) {
        $contactData = [
            'found' => true,
            'source_type' => 'LEAD',
            'lead_id' => (int)$leadRow['lead_id'],
            'record_id' => (int)($leadRow['cust_id'] ?? $leadRow['lead_id']),
            'name' => $leadRow['NAME'] ?? '',
            'mobile' => $leadRow['MOBILE'] ?? '',
            'email' => '',
            'city' => '',
            'state' => '',
            'status' => $leadRow['lead_status_new'] ?? 'Lead',
            'loan_type' => $leadRow['loan_type'] ?? '',
            'loan_amount' => $leadRow['loan_amount'] ?? '',
            'target_bank' => '',
            'assigned_to' => (int)$leadRow['assigned_to'],
            'officer_name' => $leadRow['officer_name'] ?? '',
            'notes' => $leadRow['remarks'] ?: ($leadRow['NOTE'] ?? ''),
            'is_lead' => true,
        ];
    } else {
        $stmtMain = $link->prepare("
            SELECT m.ID, m.MAINDATABASE_NAME, m.MAINDATABASE_MOBILE,
                   m.MAINDATABASE_CALL_DIALED_STATUS, m.MAINDATABASE_CALL_DIALED_USER, m.MAINDATABASE_OTHER_INFO,
                   m.LAST_DIALED_DATE_TIME, m.LAST_CONNECTED_PERIOD, u.NAME as officer_name
            FROM " . tn('TBL_MAIN') . " m
            LEFT JOIN " . tn('TBL_USERS') . " u ON m.MAINDATABASE_CALL_DIALED_USER = u.ID
            WHERE m.MAINDATABASE_MOBILE LIKE ?
            ORDER BY m.ID DESC LIMIT 1
        ");
        $stmtMain->bind_param('s', $phoneParam);
        $stmtMain->execute();
        $mainRow = $stmtMain->get_result()->fetch_assoc();
        $stmtMain->close();

        if ($mainRow) {
            $contactData = [
                'found' => true,
                'source_type' => 'MAIN',
                'record_id' => (int)$mainRow['ID'],
                'name' => $mainRow['MAINDATABASE_NAME'] ?? '',
                'mobile' => $mainRow['MAINDATABASE_MOBILE'] ?? '',
                'email' => '',
                'city' => '',
                'status' => $mainRow['MAINDATABASE_CALL_DIALED_STATUS'] ?: 'Pending',
                'assigned_to' => (int)($mainRow['MAINDATABASE_CALL_DIALED_USER'] ?? 0),
                'officer_name' => $mainRow['officer_name'] ?? '',
                'notes' => $mainRow['MAINDATABASE_OTHER_INFO'] ?? '',
                'last_dialed' => $mainRow['LAST_DIALED_DATE_TIME'],
                'last_connected' => $mainRow['LAST_CONNECTED_PERIOD'],
                'is_lead' => false,
            ];
        } else {
            $stmtTemp = $link->prepare("
                SELECT t.ID, t.CUST_NAME, t.CUST_MOBILE,
                       t.CALL_DIALED_STATUS, t.CALL_DIALED_TELECALLER, t.CUST_OTHER_INFO,
                       t.LAST_DIALED_DATE_TIME, t.LAST_CONNECTED_PERIOD, u.NAME as officer_name
                FROM " . tn('TBL_TEMP') . " t
                LEFT JOIN " . tn('TBL_USERS') . " u ON t.CALL_DIALED_TELECALLER = u.ID
                WHERE t.CUST_MOBILE LIKE ?
                ORDER BY t.ID DESC LIMIT 1
            ");
            $stmtTemp->bind_param('s', $phoneParam);
            $stmtTemp->execute();
            $tempRow = $stmtTemp->get_result()->fetch_assoc();
            $stmtTemp->close();

            if ($tempRow) {
                $contactData = [
                    'found' => true,
                    'source_type' => 'TEMP',
                    'record_id' => (int)$tempRow['ID'],
                    'name' => $tempRow['CUST_NAME'] ?? '',
                    'mobile' => $tempRow['CUST_MOBILE'] ?? '',
                    'email' => '',
                    'city' => '',
                    'status' => $tempRow['CALL_DIALED_STATUS'] ?: 'Pending',
                    'assigned_to' => (int)($tempRow['CALL_DIALED_TELECALLER'] ?? 0),
                    'officer_name' => $tempRow['officer_name'] ?? '',
                    'notes' => $tempRow['CUST_OTHER_INFO'] ?? '',
                    'last_dialed' => $tempRow['LAST_DIALED_DATE_TIME'],
                    'last_connected' => $tempRow['LAST_CONNECTED_PERIOD'],
                    'is_lead' => false,
                ];
            } else {
                $contactData = [
                    'found' => false,
                    'source_type' => 'NEW',
                    'mobile' => $cleanPhone,
                    'status' => 'New Prospect',
                    'is_lead' => false,
                ];
            }
        }
    }

    $contactData['is_dnd'] = $isDnd;
    $contactData['is_callable'] = !$isDnd;
    if ($isDnd) {
        $contactData['status'] = 'Do Not Call';
        $contactData['dnd_reason'] = $dndReason;
    }

    apiSuccess($contactData);

} elseif ($relativePath === '/calls/validate-dial' || $relativePath === '/calls/validate-dial/' || $relativePath === '/validate-dial' || $relativePath === '/validate-dial/') {
    if ($_SERVER['REQUEST_METHOD'] !== 'GET' && $_SERVER['REQUEST_METHOD'] !== 'POST') apiError(405, 'Method not allowed');
    $rawPhone = trim($_REQUEST['phone'] ?? ($_REQUEST['phone_number'] ?? ($_REQUEST['mobile'] ?? '')));
    if ($rawPhone === '') apiError(400, 'Phone number is required');
    $cleanPhone = normalize_indian_phone($rawPhone, false) ?: substr(preg_replace('/\D/', '', $rawPhone), -10);
    
    $stmtDnd = $link->prepare("SELECT reason, created_at FROM " . tn('TBL_DND_REGISTRY') . " WHERE phone_number = ? LIMIT 1");
    $stmtDnd->bind_param('s', $cleanPhone);
    $stmtDnd->execute();
    $dndRow = $stmtDnd->get_result()->fetch_assoc();
    $stmtDnd->close();
    
    if ($dndRow) {
        apiError(403, 'This number is registered on Do-Not-Disturb (DND) and cannot be dialed under any condition.', [
            'is_dnd' => true,
            'is_callable' => false,
            'phone' => $cleanPhone,
            'reason' => $dndRow['reason'] ?? 'Do Not Call'
        ]);
    }
    
    apiSuccess([
        'is_dnd' => false,
        'is_callable' => true,
        'phone' => $cleanPhone
    ]);

} elseif ($relativePath === '/leads' || $relativePath === '/leads/') {
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        $page = max(1, (int)($_GET['page'] ?? 1));
        $limit = min(100, max(1, (int)($_GET['limit'] ?? 30)));
        $offset = ($page - 1) * $limit;
        $search = trim($_GET['search'] ?? '');
        $statusFilter = trim($_GET['status'] ?? 'all');
        $sourceFilter = strtoupper(trim($_GET['source'] ?? 'all'));
        $period = $_GET['period'] ?? null;
        $dateFrom = $_GET['date_from'] ?? null;
        $dateTo = $_GET['date_to'] ?? null;

        $whereParts = [];
        $params = [];
        $types = '';

        $hasCustomDates = (!empty($dateFrom) || !empty($dateTo));
        if (($period !== null && strtolower(trim($period)) !== 'all') || $hasCustomDates) {
            $effectivePeriod = $hasCustomDates ? 'custom' : $period;
            $whereParts[] = buildDateCondition($effectivePeriod, $dateFrom, $dateTo, leadSheetDateExpression('l'));
        }

        if (isset($_GET['lead_id'])) {
            $whereParts[] = "l.lead_id = ?";
            $params[] = (int)$_GET['lead_id'];
            $types .= 'i';
        }

        $listRole = function_exists('getNormalizedRole') ? getNormalizedRole($userRole) : $userRole;
        if (!apiIsSuper($userRole, $userId) && $listRole !== 'Admin') {
            if (in_array($listRole, ['Manager', 'Supervisor', 'Back Office'], true)) {
                $scopeIds = apiScopeUserIds($link, $userId, $userRole, $teamId);
                if ($scopeIds === []) {
                    $whereParts[] = '1 = 0';
                } else {
                    $scopeIn = implode(',', array_map('intval', $scopeIds));
                    $whereParts[] = "(l.assigned_to IN ({$scopeIn}) OR l.created_by IN ({$scopeIn}))";
                }
            } else {
                $whereParts[] = "(l.assigned_to = ? OR l.created_by = ?)";
                $params[] = $userId;
                $params[] = $userId;
                $types .= 'ii';
            }
        }

        if ($statusFilter !== '' && $statusFilter !== 'all') {
            if (strtolower($statusFilter) === 'not_called' || strtolower($statusFilter) === 'not called') {
                $whereParts[] = "(m.MAINDATABASE_CALL_DIALED_STATUS = 'Not Called' OR m.MAINDATABASE_CALL_DIALED_STATUS IS NULL OR m.MAINDATABASE_CALL_DIALED_STATUS = '' OR l.lead_status_new = 'LEAD')";
            } elseif (strtolower($statusFilter) === 'called') {
                $whereParts[] = "(m.MAINDATABASE_CALL_DIALED_STATUS != 'Not Called' AND m.MAINDATABASE_CALL_DIALED_STATUS IS NOT NULL AND m.MAINDATABASE_CALL_DIALED_STATUS != '')";
            } else {
                $whereParts[] = "(l.lead_status_new = ? OR l.lead_status = ? OR l.lead_stage_new = ? OR l.login_case_status = ? OR m.MAINDATABASE_CALL_DIALED_STATUS = ?)";
                $params[] = $statusFilter;
                $params[] = $statusFilter;
                $params[] = $statusFilter;
                $params[] = $statusFilter;
                $params[] = $statusFilter;
                $types .= 'sssss';
            }
        }

        if ($search !== '') {
            $whereParts[] = "(m.MAINDATABASE_NAME LIKE ? OR m.MAINDATABASE_MOBILE LIKE ? OR m.MAINDATABASE_COMPANY LIKE ? OR l.NAME LIKE ? OR l.MOBILE LIKE ? OR l.COMPANY_NAME LIKE ? OR l.remarks LIKE ? OR u.NAME LIKE ? OR l.login_bank_name LIKE ? OR l.bank_name LIKE ? OR l.loan_app_no LIKE ? OR l.dsa_name LIKE ? OR l.bank_rm_name LIKE ? OR CAST(l.lead_id AS CHAR) = ?)";
            $like = "%$search%";
            for ($i = 0; $i < 13; $i++) {
                $params[] = $like;
            }
            $params[] = $search;
            $types .= 'ssssssssssssss';
        }

        $whereSql = "WHERE " . implode(" AND ", $whereParts);

        $countSql = "SELECT COUNT(*) as c 
                     FROM " . tn('TBL_LEADS') . " l 
                     LEFT JOIN " . tn('TBL_MAIN') . " m ON l.cust_id = m.ID 
                     LEFT JOIN " . tn('TBL_USERS') . " u ON l.assigned_to = u.ID 
                     $whereSql";
        $stmtC = $link->prepare($countSql);
        if ($types !== '') {
            $stmtC->bind_param($types, ...$params);
        }
        $stmtC->execute();
        $total = (int)$stmtC->get_result()->fetch_assoc()['c'];
        $stmtC->close();

        $dataSql = "SELECT 
                        l.lead_id,
                        l.cust_id,
                        COALESCE(NULLIF(m.MAINDATABASE_NAME, ''), NULLIF(l.NAME, ''), CONCAT('Lead #', l.lead_id)) as name,
                        COALESCE(NULLIF(m.MAINDATABASE_MOBILE, ''), NULLIF(l.MOBILE, ''), '') as mobile,
                        COALESCE(NULLIF(m.MAINDATABASE_COMPANY, ''), NULLIF(l.COMPANY_NAME, ''), '') as company,
                        COALESCE(l.loan_amount, m.MAINDATABASE_PACKAGE, '') as package,
                        COALESCE(NULLIF(l.remarks, ''), NULLIF(l.OTHER_INFO, ''), m.MAINDATABASE_OTHER_INFO, '') as other_info,
                        COALESCE(l.lead_status_new, l.lead_status, 'LEAD') as status,
                        COALESCE(m.MAINDATABASE_CALL_DIALED_STATUS, 'Not Called') as last_status,
                        m.LAST_DIALED_DATE_TIME as last_call_time,
                        COALESCE(l.created_at, m.MAINDATABASE_UPLOAD_DATETIME) as upload_time,
                        COALESCE(m.CALL_COUNT, 0) as call_count,
                        l.assigned_to,
                        l.created_by,
                        u.NAME as assigned_user_name,
                        COALESCE(l.team_id, u.TEAM_ID) as team_id,
                        COALESCE(NULLIF(t.NAME, ''), NULLIF(t.TEAM_NAME, ''), '') as team_name,
                        l.loan_type,
                        l.lead_stage,
                        l.lead_stage_new,
                        l.login_case_status,
                        l.is_locked_final,
                        l.rework_reason,
                        l.rework_count,
                        l.other_info_2,
                        l.custom_fields_json,
                        l.priority,
                        l.login_bank_name,
                        l.bank_name,
                        l.bank_rm_name,
                        l.dsa_name,
                        l.login_mode,
                        l.login_location,
                        l.loan_app_no,
                        l.loan_tenure,
                        l.promo_code,
                        l.bt_details,
                        l.login_date,
                        l.net_salary,
                        l.salary_account,
                        l.next_followup_at,
                        l.updated_at
                    FROM " . tn('TBL_LEADS') . " l
                    LEFT JOIN " . tn('TBL_MAIN') . " m ON l.cust_id = m.ID
                    LEFT JOIN " . tn('TBL_USERS') . " u ON l.assigned_to = u.ID
                    LEFT JOIN " . tn('TBL_TEAMS') . " t ON (COALESCE(l.team_id, u.TEAM_ID) = t.ID)
                    $whereSql
                    ORDER BY COALESCE(l.created_at, l.updated_at) DESC, l.lead_id DESC
                    LIMIT ? OFFSET ?";
        
        $paramsData = $params;
        $typesData = $types . 'ii';
        $paramsData[] = $limit;
        $paramsData[] = $offset;

        $stmtD = $link->prepare($dataSql);
        $stmtD->bind_param($typesData, ...$paramsData);
        $stmtD->execute();
        $rows = $stmtD->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmtD->close();

        $salesMeta = leadSalesStageMeta();
        $caseMeta = loginCaseStatusMeta();
        $leadsList = [];
        foreach ($rows as $r) {
            $leadsList[] = [
                'id' => (int)$r['lead_id'],
                'record_id' => (int)($r['cust_id'] ?: $r['lead_id']),
                'lead_id' => (int)$r['lead_id'],
                'cust_id' => (int)$r['cust_id'],
                'source' => 'LEAD',
                'name' => $r['name'] ?? '',
                'mobile' => $r['mobile'] ?? '',
                'company' => $r['company'] ?? '',
                'package' => $r['package'] ?? '',
                'other_info' => $r['other_info'] ?? '',
                'status' => $r['status'] ?? 'LEAD',
                'last_status' => $r['last_status'] ?? 'Not Called',
                'last_call_time' => $r['last_call_time'],
                'upload_time' => $r['upload_time'],
                'created_at' => $r['upload_time'],
                'call_count' => (int)($r['call_count'] ?? 0),
                'assigned_user' => $r['assigned_user_name'] ?? null,
                'assigned_user_name' => $r['assigned_user_name'] ?? null,
                'assigned_user_id' => (int)($r['assigned_to'] ?? 0),
                'team_id' => (int)($r['team_id'] ?? 0),
                'team_name' => $r['team_name'] ?? null,
                'is_own_lead' => ((int)($r['assigned_to'] ?? 0) === $userId || (int)($r['created_by'] ?? 0) === $userId),
                'loan_type' => $r['loan_type'] ?? 'Personal Loan',
                'lead_stage' => $r['lead_stage'] ?? 'Warm',
                'priority' => $r['priority'] ?? 'Medium',
                'login_bank_name' => $r['login_bank_name'] ?? null,
                'bank_name' => $r['bank_name'] ?? null,
                'bank_rm_name' => $r['bank_rm_name'] ?? null,
                'dsa_name' => $r['dsa_name'] ?? null,
                'login_mode' => $r['login_mode'] ?? null,
                'login_location' => $r['login_location'] ?? null,
                'loan_app_no' => $r['loan_app_no'] ?? null,
                'loan_tenure' => $r['loan_tenure'] ?? null,
                'promo_code' => $r['promo_code'] ?? null,
                'bt_details' => $r['bt_details'] ?? null,
                'login_date' => $r['login_date'] ?? null,
                'net_salary' => $r['net_salary'] ?? null,
                'salary_account' => $r['salary_account'] ?? null,
                'next_followup_at' => $r['next_followup_at'] ?? null,
                'updated_at' => $r['updated_at'] ?? null,
            ] + apiFormatLeadWorkflowFields($r, $salesMeta, $caseMeta);
        }

        $totalPages = $total > 0 ? (int)ceil($total / $limit) : 1;
        apiSuccess([
            'leads' => $leadsList,
            'pagination' => [
                'page' => $page,
                'limit' => $limit,
                'total' => $total,
                'total_pages' => $totalPages,
                'has_more' => $page < $totalPages,
            ]
        ]);

    } elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $input = apiReadJson();

        $name = trim($input['name'] ?? ($input['customer_name'] ?? ''));
        $mobile = normalize_indian_phone(trim((string)($input['mobile'] ?? ($input['customer_mobile'] ?? ''))));

        if ($name === '') {
            apiError(400, 'Customer name is required');
        }
        if ($mobile === null) {
            apiError(400, 'A valid 10-digit mobile number is required');
        }
        stagingLock($link, $mobile);

        $company = trim($input['company'] ?? ($input['customer_company'] ?? ''));
        $package = trim($input['package'] ?? ($input['customer_package'] ?? ($input['loan_amount'] ?? '')));
        $otherInfo = trim($input['other_info'] ?? ($input['notes'] ?? ($input['remarks'] ?? '')));
        $status = trim($input['status'] ?? ($input['call_status'] ?? 'Not Called'));
        $source = strtoupper(trim($input['source'] ?? 'MAIN'));
        $source = in_array($source, ['TEMP', 'TEMPORARY'], true) ? 'TEMP' : 'MAIN';
        $contactCounts = stagingCounts($link, $mobile);
        // Mobile clients may send the legacy default source=MAIN even when the
        // selected calling record is still in Temporary. Resolve the actual
        // source server-side; the TEMP branch below still enforces record ownership.
        if ($source === 'MAIN' && !$contactCounts['main'] && $contactCounts['temporary']) {
            $source = 'TEMP';
        }

        $dndSql = "SELECT ID, 'MAIN' as src FROM " . tn('TBL_MAIN') . " 
                   WHERE MAINDATABASE_MOBILE = ? 
                   AND LOWER(MAINDATABASE_CALL_DIALED_STATUS) IN ('do not call', 'dnd', 'dnc', 'dnd number', 'dnd requested', 'do not disturb', 'not_connected_dnd')
                   UNION
                   SELECT ID, 'TEMP' as src FROM " . tn('TBL_TEMP') . " 
                   WHERE CUST_MOBILE = ? 
                   AND LOWER(CALL_DIALED_STATUS) IN ('do not call', 'dnd', 'dnc', 'dnd number', 'dnd requested', 'do not disturb', 'not_connected_dnd')
                   LIMIT 1";
        $dStmt = $link->prepare($dndSql);
        $dStmt->bind_param('ss', $mobile, $mobile);
        $dStmt->execute();
        $isDnd = $dStmt->get_result()->fetch_assoc();
        $dStmt->close();

        if ($isDnd) {
            apiError(422, 'Cannot create lead: This mobile number is registered in the Do Not Call (DND) registry.');
        }

        $createdId = 0;
        $isNew = true;

        if ($source === 'MAIN') {
            $chkStmt = $link->prepare("SELECT ID, MAINDATABASE_CALL_DIALED_USER FROM " . tn('TBL_MAIN') . " WHERE MAINDATABASE_MOBILE = ? LIMIT 1");
            $chkStmt->bind_param('s', $mobile);
            $chkStmt->execute();
            $exist = $chkStmt->get_result()->fetch_assoc();
            $chkStmt->close();

            if ($exist) {
                $createdId = (int)$exist['ID'];
                $leadOwner = (int)($exist['MAINDATABASE_CALL_DIALED_USER'] ?? 0);
                if (!apiCanSeeRecord($leadOwner, 0, apiScopeUserIds($link, $userId, $userRole, $teamId), apiIsSuper($userRole, $userId))) {
                    apiError(403, 'Record belongs to another user');
                }
                $isNew = false;
                $uStmt = $link->prepare("UPDATE " . tn('TBL_MAIN') . " SET 
                    MAINDATABASE_NAME = CASE WHEN ? != '' THEN ? ELSE MAINDATABASE_NAME END,
                    MAINDATABASE_COMPANY = CASE WHEN ? != '' THEN ? ELSE MAINDATABASE_COMPANY END,
                    MAINDATABASE_PACKAGE = CASE WHEN ? != '' THEN ? ELSE MAINDATABASE_PACKAGE END,
                    MAINDATABASE_OTHER_INFO = CASE WHEN ? != '' THEN ? ELSE MAINDATABASE_OTHER_INFO END,
                    MAINDATABASE_CALL_DIALED_USER = COALESCE(MAINDATABASE_CALL_DIALED_USER, ?),
                    MAINDATABASE_CALL_DIALED_STATUS = CASE WHEN ? != '' THEN ? ELSE MAINDATABASE_CALL_DIALED_STATUS END
                    WHERE ID = ?");
                $uStmt->bind_param('ssssssssissi',
                    $name, $name, 
                    $company, $company, 
                    $package, $package, 
                    $otherInfo, $otherInfo, 
                    $userId, 
                    $status, $status, 
                    $createdId
                );
                $uStmt->execute();
                $uStmt->close();
            } else {
                $iStmt = $link->prepare("INSERT INTO " . tn('TBL_MAIN') . " (
                    MAINDATABASE_NAME, MAINDATABASE_MOBILE, MAINDATABASE_COMPANY, 
                    MAINDATABASE_PACKAGE, MAINDATABASE_OTHER_INFO, 
                    MAINDATABASE_CALL_DIALED_STATUS, MAINDATABASE_CALL_DIALED_USER, 
                    MAINDATABASE_UPLOAD_DATETIME
                ) VALUES (?, ?, ?, ?, ?, ?, ?, NOW())");
                $iStmt->bind_param('ssssssi', $name, $mobile, $company, $package, $otherInfo, $status, $userId);
                $iStmt->execute();
                $createdId = (int)$iStmt->insert_id;
                $iStmt->close();
            }
        } else {
            $chkStmt = $link->prepare("SELECT ID, CALL_DIALED_TELECALLER FROM " . tn('TBL_TEMP') . " WHERE CUST_MOBILE = ? ORDER BY (CALL_DIALED_TELECALLER = ?) DESC, ID DESC LIMIT 1");
            $chkStmt->bind_param('si', $mobile, $userId);
            $chkStmt->execute();
            $exist = $chkStmt->get_result()->fetch_assoc();
            $chkStmt->close();

            if ($exist) {
                $createdId = (int)$exist['ID'];
                $isNew = false;
                $leadOwner = (int)($exist['CALL_DIALED_TELECALLER'] ?? 0);
                if (!apiCanSeeRecord($leadOwner, 0, apiScopeUserIds($link, $userId, $userRole, $teamId), apiIsSuper($userRole, $userId))) {
                    apiError(403, 'Record belongs to another user');
                }
                $uStmt = $link->prepare("UPDATE " . tn('TBL_TEMP') . " SET 
                    CUST_NAME = CASE WHEN ? != '' THEN ? ELSE CUST_NAME END,
                    CUST_COMPANY = CASE WHEN ? != '' THEN ? ELSE CUST_COMPANY END,
                    CUST_PACKAGE = CASE WHEN ? != '' THEN ? ELSE CUST_PACKAGE END,
                    CUST_OTHER_INFO = CASE WHEN ? != '' THEN ? ELSE CUST_OTHER_INFO END,
                    CALL_DIALED_TELECALLER = COALESCE(CALL_DIALED_TELECALLER, ?),
                    CALL_DIALED_STATUS = CASE WHEN ? != '' THEN ? ELSE CALL_DIALED_STATUS END
                    WHERE ID = ?");
                $uStmt->bind_param('ssssssssissi',
                    $name, $name, 
                    $company, $company, 
                    $package, $package, 
                    $otherInfo, $otherInfo, 
                    $userId, 
                    $status, $status, 
                    $createdId
                );
                $uStmt->execute();
                $uStmt->close();
            } else {
                apiError(409, 'Upload this number to Temporary before creating a lead from it.');
            }
        }

        $loanType = trim($input['loan_type'] ?? '');
        $leadStage = trim($input['lead_stage'] ?? ($input['stage'] ?? 'Warm'));
        if (!in_array($leadStage, ['Hot', 'Warm', 'Cold'], true)) $leadStage = 'Warm';
        $priority = trim($input['priority'] ?? 'Medium');
        if (!in_array($priority, ['High', 'Medium', 'Low'], true)) $priority = 'Medium';
        $canEditBank = canEditBankLoginFields($userRole);
        $bankName = trim((string)($input['bank_name'] ?? ''));
        $loginBank = $canEditBank ? trim((string)($input['login_bank_name'] ?? $bankName)) : '';
        if ($bankName === '' && $loginBank !== '') {
            $bankName = $loginBank;
        }
        $bankRmName = $canEditBank ? trim((string)($input['bank_rm_name'] ?? '')) : '';
        $dsaName = $canEditBank ? trim((string)($input['dsa_name'] ?? '')) : '';
        $rawLoginMode = $canEditBank ? strtoupper(trim((string)($input['login_mode'] ?? ''))) : '';
        $loginMode = ($rawLoginMode !== '' && in_array($rawLoginMode, loginModeOptions(), true)) ? $rawLoginMode : null;
        $loginLocation = $canEditBank ? trim((string)($input['login_location'] ?? '')) : '';
        $loanAppNo = $canEditBank ? trim((string)($input['loan_app_no'] ?? '')) : '';

        $netSalary = trim((string)($input['net_salary'] ?? ''));
        $salaryAccount = trim((string)($input['salary_account'] ?? ''));
        $otherInfo2 = trim((string)($input['other_info_2'] ?? ''));
        $remarksText = trim((string)($input['remarks'] ?? $otherInfo));
        $loanTenure = trim((string)($input['loan_tenure'] ?? ''));
        $promoCode = trim((string)($input['promo_code'] ?? ''));
        $btDetails = trim((string)($input['bt_details'] ?? ''));
        $loginDate = normalizeLeadDate((string)($input['login_date'] ?? ''));

        $leadStageNew = strtoupper(trim((string)($input['lead_stage_new'] ?? 'NEW')));
        if (!in_array($leadStageNew, leadSalesStageOptions(), true)) {
            $leadStageNew = 'NEW';
        }
        $leadStatusNew = syncLegacyLeadStatus($leadStageNew, null);
        $nextFollowupAt = normalizeFollowupDate((string)($input['next_followup_at'] ?? ''));

        $rawCustomFields = is_array($input['custom_fields'] ?? null) ? $input['custom_fields'] : [];
        $cfRes = extractSanitizedCustomFields($link, $rawCustomFields, [], $userRole);
        if (!($cfRes['ok'] ?? false)) {
            apiError(422, (string)($cfRes['message'] ?? 'Invalid custom fields'));
        }
        $customFieldsJson = $cfRes['json'];
        $customFieldsDecoded = $cfRes['data'] ?? [];

        $newLeadId = 0;
        $respStageNew = $leadStageNew;
        $respCaseStatus = null;
        $respLockedFinal = 0;
        if ($createdId > 0) {
            $leadContactId = $source === 'MAIN' ? $createdId : null;
            $dupCheck = findDuplicateLeadForCustomer($link, $leadContactId ?? 0, $mobile, $bankName, $loginBank, $loanAppNo);
            if (!empty($dupCheck['conflict_lead'])) {
                apiError(409, (string)$dupCheck['error'], [
                    'existing_lead_id' => (int)$dupCheck['conflict_lead']['lead_id'],
                ]);
            }

            $parentLeadId = !empty($dupCheck['latest_lead']) ? (int)$dupCheck['latest_lead']['lead_id'] : null;
            if (!empty($dupCheck['has_existing'])) {
                $isNew = true;
            }
            $apiStageDates = appendLeadStageDate(null, $leadStageNew, $userId);
            $lStmt = $link->prepare("INSERT INTO " . tn('TBL_LEADS') . " (
                cust_id, parent_lead_id, NAME, MOBILE, COMPANY_NAME, OTHER_INFO, other_info_2, assigned_to, assigned_by,
                lead_status, lead_status_new, lead_stage_new, loan_amount, loan_type, loan_tenure, promo_code, bt_details,
                login_date, login_bank_name, bank_name, bank_rm_name, dsa_name, login_mode, login_location, loan_app_no,
                net_salary, salary_account, priority, lead_stage, next_followup_at, remarks, custom_fields_json, stage_dates,
                created_by, updated_by, created_at, updated_at
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'New', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())");
            if (!$lStmt) {
                apiError(500, 'Failed to prepare lead insert.');
            }
            $lStmt->bind_param('iisssssiisssssssssssssssssssssssii',
                $leadContactId, $parentLeadId, $name, $mobile, $company, $otherInfo, $otherInfo2, $userId, $userId,
                $leadStatusNew, $leadStageNew, $package, $loanType, $loanTenure, $promoCode, $btDetails,
                $loginDate, $loginBank, $bankName, $bankRmName, $dsaName, $loginMode, $loginLocation, $loanAppNo,
                $netSalary, $salaryAccount, $priority, $leadStage, $nextFollowupAt, $remarksText, $customFieldsJson, $apiStageDates,
                $userId, $userId
            );
            if (!$lStmt->execute()) {
                $lStmt->close();
                apiError(500, 'Failed to save lead.');
            }
            $newLeadId = (int)$lStmt->insert_id;
            if ($source === 'TEMP' && $newLeadId > 0) {
                stagingQuery($link, "INSERT INTO " . tn('TBL_CONTACT_LEAD_CONVERSIONS') . "
                    (client_contact_id, contact_source, lead_id, converted_by, conversion_date, loan_type, loan_amount, notes)
                    VALUES (?, 'TEMP', ?, ?, NOW(), ?, ?, ?)", 'iiisss',
                    [$createdId, $newLeadId, $userId, $loanType, $package, $remarksText])->close();
            }
            $lStmt->close();
            if ($newLeadId <= 0) {
                apiError(500, 'Lead was not saved.');
            }
            if ($source === 'MAIN') {
                withdrawPhoneFromCallingQueue($link, $mobile);
            }
        }

        if ($newLeadId > 0 && $nextFollowupAt !== null) {
            ensureOpenLeadFollowupIfDateProvided($link, $newLeadId, $userId, $nextFollowupAt, $remarksText);
        }
        if ($newLeadId > 0 && trim((string)$remarksText) !== '') {
            addLeadAuditNote($link, $newLeadId, $userId, 'Initial remarks: ' . trim((string)$remarksText));
        }

        logActivity($link, $userId, $isNew ? 'API_LEAD_CREATED' : 'API_LEAD_UPDATED', 
            ($isNew ? "Created lead" : "Updated existing lead") . " for $name ($mobile) in $source", 
            (string)($newLeadId > 0 ? $newLeadId : $createdId), 
            $newLeadId > 0 ? tn('TBL_LEADS') : ($source === 'TEMP' ? 'TBL_TEMP' : 'TBL_MAIN')
        );

        $salesMeta = leadSalesStageMeta();
        apiSuccess([
            'message' => $isNew ? 'Lead created successfully' : 'Lead updated successfully',
            'is_new' => $isNew,
            'lead' => [
                'id' => $newLeadId > 0 ? $newLeadId : $createdId,
                'record_id' => $createdId,
                'lead_id' => $newLeadId > 0 ? $newLeadId : null,
                'source' => $source,
                'name' => $name,
                'mobile' => $mobile,
                'company' => $company,
                'package' => $package,
                'other_info' => $otherInfo,
                'other_info_2' => $otherInfo2,
                'status' => $status,
                'last_status' => $status,
                'lead_stage_new' => $respStageNew,
                'login_case_status' => $respCaseStatus,
                'is_locked_final' => $respLockedFinal,
                'stage_label' => $salesMeta[$respStageNew]['label'] ?? $respStageNew,
                'case_status_label' => $respCaseStatus ? (loginCaseStatusMeta()[$respCaseStatus]['label'] ?? $respCaseStatus) : null,
                'custom_fields' => $customFieldsDecoded,
                'created_at' => date('Y-m-d H:i:s'),
            ]
        ], $isNew ? 201 : 200);
    } else {
        apiError(405, 'Method not allowed');
    }

} elseif ($relativePath === '/leads/config' || $relativePath === '/leads/config/') {
    if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
        apiError(405, 'Method not allowed');
    }
    apiSuccess(apiBuildLeadsConfigPayload($link));

} elseif (preg_match('#^/leads/(\d+)/push-login-queue$#', $relativePath, $pushMatches)) {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        apiError(405, 'Method not allowed');
    }
    $leadParamId = (int)$pushMatches[1];
    $input = apiReadJson();
    $leadRecord = apiResolveLeadForAction($link, $leadParamId, $userId, $userRole, $teamId);
    $realLeadId = (int)$leadRecord['lead_id'];
    $note = trim((string)($input['note'] ?? ($input['remarks'] ?? '')));
    $res = pushLeadToLoginQueue($link, $realLeadId, $userId, $userRole, $note);
    if (!($res['ok'] ?? false)) {
        apiError((int)($res['code'] ?? 400), (string)($res['message'] ?? 'Failed to push lead to Login Queue'));
    }
    if (empty($res['message'])) {
        $res['message'] = 'Lead moved to Login Queue successfully.';
    }
    apiSuccess($res);

} elseif (preg_match('#^/leads/(\d+)/rework$#', $relativePath, $reworkMatches)) {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        apiError(405, 'Method not allowed');
    }
    $leadParamId = (int)$reworkMatches[1];
    $input = apiReadJson();
    $leadRecord = apiResolveLeadForAction($link, $leadParamId, $userId, $userRole, $teamId);
    $realLeadId = (int)$leadRecord['lead_id'];
    $reason = trim((string)($input['rework_reason'] ?? ($input['reason'] ?? '')));
    $res = sendLeadToRework($link, $realLeadId, $userId, $userRole, $reason);
    if (!($res['ok'] ?? false)) {
        apiError((int)($res['code'] ?? 400), (string)($res['message'] ?? 'Failed to send lead to Rework'));
    }
    apiSuccess($res);

} elseif (preg_match('#^/leads/(\d+)/stage$#', $relativePath, $stageMatches)) {
    $leadParamId = (int)$stageMatches[1];
    $input = apiReadJson();

    $leadRecord = apiResolveLeadForAction($link, $leadParamId, $userId, $userRole, $teamId);
    $normRole = function_exists('getNormalizedRole') ? getNormalizedRole($userRole) : trim($userRole);
    $isMgmtOrBackOffice = in_array(strtolower($normRole), ['super admin', 'admin', 'manager', 'supervisor', 'back office'], true) || $userId === 1;
    $isOwnLead = ((int)($leadRecord['assigned_to'] ?? 0) === $userId || (int)($leadRecord['created_by'] ?? 0) === $userId);
    if (!$isMgmtOrBackOffice && !$isOwnLead) {
        apiError(403, 'Permission denied: You can only update stages on your own leads.');
    }
    if (isLeadLockedFinal($leadRecord) && !canChangeFinalLeadStatus($userRole, $leadRecord)) {
        apiError(403, 'Lead is finalized and locked. Your role cannot edit this stage.');
    }

    $realLeadId = (int)$leadRecord['lead_id'];
    $prevStage = (string)($leadRecord['login_case_status'] ?: ($leadRecord['lead_stage_new'] ?: ($leadRecord['lead_status_new'] ?? 'LEAD')));
    $remarks = trim((string)($input['other_info'] ?? ($input['remarks'] ?? ($input['notes'] ?? ''))));

    $normalizeStageInput = static function (string $val): string {
        $v = strtoupper(trim($val));
        $v = preg_replace('/[\s\-]+/', '_', $v);
        if (in_array($v, ['LOGIN_ENTRY', 'LOGIN_ENTRY_SHEET', 'SEND_TO_LOGIN', 'LOGIN_QUEUE'], true)) {
            return 'LOGIN_QUEUE';
        }
        return (string)$v;
    };

    $reqCaseStatus = $normalizeStageInput((string)($input['login_case_status'] ?? ($input['case_status'] ?? '')));
    $reqSalesStage = $normalizeStageInput((string)($input['lead_stage_new'] ?? ''));
    $reqLegacy = $normalizeStageInput((string)($input['lead_status_new'] ?? ($input['status'] ?? ($input['stage'] ?? ''))));

    if ($reqCaseStatus === '' && $reqSalesStage !== '' && in_array($reqSalesStage, loginCaseStatusOptions(), true)) {
        if ($reqSalesStage !== 'REJECT' || !empty($leadRecord['login_case_status'])) {
            $reqCaseStatus = $reqSalesStage;
            $reqSalesStage = '';
        }
    }

    if ($reqCaseStatus === '' && $reqSalesStage === '' && $reqLegacy !== '') {
        if (in_array($reqLegacy, loginCaseStatusOptions(), true) && ($reqLegacy !== 'REJECT' || !empty($leadRecord['login_case_status']))) {
            $reqCaseStatus = $reqLegacy;
        } elseif (in_array($reqLegacy, leadSalesStageOptions(), true)) {
            $reqSalesStage = $reqLegacy;
        } elseif ($reqLegacy === 'LEAD') {
            $reqSalesStage = 'NEW';
        } elseif ($reqLegacy === 'INTERNAL_UNDERWRITING') {
            $reqCaseStatus = 'LOGIN_QUEUE';
        }
    }

    if ($reqCaseStatus === 'LOGIN_QUEUE') {
        $stageRes = pushLeadToLoginQueue($link, $realLeadId, $userId, $userRole, $remarks);
    } elseif ($reqCaseStatus !== '') {
        $stageRes = updateLeadCaseStatus($link, $realLeadId, $reqCaseStatus, $userId, $userRole, $input);
    } elseif ($reqSalesStage !== '') {
        $stageRes = updateLeadSalesStage($link, $realLeadId, $reqSalesStage, $userId, $userRole, $remarks);
    } else {
        apiError(422, 'Invalid pipeline stage');
    }

    if (!($stageRes['ok'] ?? false)) {
        apiError((int)($stageRes['code'] ?? 400), (string)($stageRes['message'] ?? 'Failed to update stage'));
    }

    $updatedLead = fetchLeadRecordById($link, $realLeadId) ?: $leadRecord;
    $newStageOut = (string)($updatedLead['login_case_status'] ?: ($updatedLead['lead_stage_new'] ?: $updatedLead['lead_status_new']));
    $custId = (int)($leadRecord['cust_id'] ?? 0);
    if ($custId > 0) {
        $rawSource = strtoupper(trim($_GET['source'] ?? 'MAIN'));
        if ($rawSource === 'TEMP') {
            $custUp = $link->prepare("UPDATE " . tn('TBL_TEMP') . " SET CALL_DIALED_STATUS = ?, LAST_DIALED_DATE_TIME = NOW() WHERE ID = ?");
        } else {
            $custUp = $link->prepare("UPDATE " . tn('TBL_MAIN') . " SET MAINDATABASE_CALL_DIALED_STATUS = ?, LAST_DIALED_DATE_TIME = NOW() WHERE ID = ?");
        }
        if ($custUp) {
            $custStatusVal = (string)($updatedLead['lead_status_new'] ?? $newStageOut);
            $custUp->bind_param('si', $custStatusVal, $custId);
            $custUp->execute();
            $custUp->close();
        }
    }

    $nextFollowup = normalizeFollowupDate((string)($input['next_followup'] ?? ''));
    if ($nextFollowup) {
        ensureOpenLeadFollowupIfDateProvided($link, $realLeadId, $userId, $nextFollowup, $remarks ?: "Follow-up for {$newStageOut} stage");
    }

    apiSuccess([
        'message' => "Lead stage moved to {$newStageOut}",
        'lead_id' => $realLeadId,
        'previous_stage' => $prevStage,
        'new_stage' => $newStageOut,
        'lead_stage_new' => $updatedLead['lead_stage_new'] ?? 'NEW',
        'login_case_status' => $updatedLead['login_case_status'] ?? null,
        'lead_status_new' => $updatedLead['lead_status_new'] ?? 'LEAD',
        'is_locked_final' => isLeadLockedFinal($updatedLead) ? 1 : 0,
        'updated_by' => $userId,
        'updated_at' => date('Y-m-d H:i:s')
    ]);

} elseif (preg_match('#^/leads/(\d+)/notes/?$#', $relativePath, $matches)) {
    $noteLeadId = (int)$matches[1];
    $lead = fetchLeadRecordById($link, $noteLeadId);
    if (!$lead || !canViewLead($link, $lead)) {
        apiError(404, 'Lead not found or access denied');
    }
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        $rows = [];
        $ns = $link->prepare("SELECT n.id, n.lead_id, n.user_id, n.note, n.created_at, u.NAME AS author FROM " . tn('TBL_LEAD_NOTES') . " n LEFT JOIN " . tn('TBL_USERS') . " u ON u.ID = n.user_id WHERE n.lead_id = ? ORDER BY n.created_at ASC, n.id ASC");
        if ($ns) {
            $ns->bind_param('i', $noteLeadId);
            $ns->execute();
            $res = $ns->get_result();
            while ($res && ($r = $res->fetch_assoc())) {
                $rows[] = $r;
            }
            $ns->close();
        }
        apiSuccess(['notes' => $rows]);
    } elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!canEditLead($lead)) {
            apiError(403, 'This lead is not in your tray');
        }
        $input = getJsonInput();
        $noteText = trim((string)($input['note'] ?? ''));
        if ($noteText === '') {
            apiError(422, 'Note text is required');
        }
        addLeadAuditNote($link, $noteLeadId, $userId, $noteText);
        logActivity($link, $userId, 'REMARK', "Added note on lead #$noteLeadId", (string)$noteLeadId, tn('TBL_LEADS'));
        apiSuccess(['message' => 'Note added successfully'], 201);
    } else {
        apiError(405, 'Method not allowed');
    }

} elseif (preg_match('#^/leads/(\d+)$#', $relativePath, $matches)) {
    $leadId = (int)$matches[1];
    $rawSource = strtoupper(trim($_GET['source'] ?? 'MAIN'));
    $isCrmLead = in_array($rawSource, ['LEAD', 'LEADS'], true);
    $custRecordId = 0;
    $source = 'MAIN';
    $recordTable = 'TBL_MAIN';
    if ($isCrmLead) {
        $resolve = $link->prepare('SELECT cust_id, assigned_to, created_by, team_id, created_at FROM ' . tn('TBL_LEADS') . ' WHERE lead_id = ?');
        $resolve->bind_param('i', $leadId);
        $resolve->execute();
        $crmLead = $resolve->get_result()->fetch_assoc();
        $resolve->close();
        if (!$crmLead) apiError(404, 'Lead not found');

        $assignedTo = (int)($crmLead['assigned_to'] ?? 0);
        $createdBy = (int)($crmLead['created_by'] ?? 0);
        $leadTeamId = (int)($crmLead['team_id'] ?? 0);

        if (!apiCanSeeRecord($assignedTo, $createdBy, apiScopeUserIds($link, $userId, $userRole, $teamId), apiIsSuper($userRole, $userId))) {
            apiError(403, 'Not authorized to access this lead');
        }
        $custRecordId = (int)($crmLead['cust_id'] ?? 0);
        $source = 'LEADS';
    } else {
        $source = ($rawSource === 'TEMP' || $rawSource === 'TEMPORARY') ? 'TEMP' : 'MAIN';
        $ownerColumn = $source === 'TEMP' ? 'CALL_DIALED_TELECALLER' : 'MAINDATABASE_CALL_DIALED_USER';
        $recordTable = $source === 'TEMP' ? 'TBL_TEMP' : 'TBL_MAIN';
        $guard = $link->prepare('SELECT ' . $ownerColumn . ' AS owner_id FROM ' . tn($recordTable) . ' WHERE ID = ?');
        $guard->bind_param('i', $leadId);
        $guard->execute();
        $owner = $guard->get_result()->fetch_assoc();
        $guard->close();
        if (!$owner) {
            $fallbackLead = $link->prepare('SELECT cust_id, assigned_to, created_by, team_id, created_at FROM ' . tn('TBL_LEADS') . ' WHERE lead_id = ? LIMIT 1');
            $fallbackLead->bind_param('i', $leadId);
            $fallbackLead->execute();
            $crmLead = $fallbackLead->get_result()->fetch_assoc();
            $fallbackLead->close();
            if (!$crmLead) {
                apiError(404, 'Lead not found');
            }
            $assignedTo = (int)($crmLead['assigned_to'] ?? 0);
            $createdBy = (int)($crmLead['created_by'] ?? 0);
            if (!apiCanSeeRecord($assignedTo, $createdBy, apiScopeUserIds($link, $userId, $userRole, $teamId), apiIsSuper($userRole, $userId))) {
                apiError(403, 'Not authorized to access this lead');
            }
            $isCrmLead = true;
            $custRecordId = (int)($crmLead['cust_id'] ?? 0);
            $source = 'LEADS';
        } else {
            $ownerId = (int)($owner['owner_id'] ?? 0);
            if (!apiCanSeeRecord($ownerId, 0, apiScopeUserIds($link, $userId, $userRole, $teamId), apiIsSuper($userRole, $userId))) {
                apiError(403, 'Not authorized to access this record');
            }
        }
    }

    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        $salesMeta = leadSalesStageMeta();
        $caseMeta = loginCaseStatusMeta();
        if ($isCrmLead) {
            $stmt = $link->prepare("SELECT lead_id, cust_id, NAME, MOBILE, COMPANY_NAME, OTHER_INFO, other_info_2, loan_amount, lead_status_new, lead_stage, lead_stage_new, login_case_status, is_locked_final, rework_reason, rework_count, custom_fields_json, created_at FROM " . tn('TBL_LEADS') . " WHERE lead_id = ? LIMIT 1");
            $stmt->bind_param('i', $leadId);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if (!$row) apiError(404, 'Lead not found');
            apiSuccess([
                'lead' => [
                    'id' => (int)$row['lead_id'],
                    'lead_id' => (int)$row['lead_id'],
                    'record_id' => (int)($row['cust_id'] ?? 0),
                    'source' => 'LEADS',
                    'name' => $row['NAME'] ?? '',
                    'mobile' => $row['MOBILE'] ?? '',
                    'company' => $row['COMPANY_NAME'] ?? '',
                    'package' => $row['loan_amount'] ?? '',
                    'other_info' => $row['OTHER_INFO'] ?? '',
                    'last_status' => $row['lead_status_new'] ?? 'LEAD',
                    'lead_stage' => $row['lead_stage'] ?? '',
                    'last_call_time' => null,
                    'upload_time' => $row['created_at'] ?? null,
                ] + apiFormatLeadWorkflowFields($row, $salesMeta, $caseMeta)
            ]);
        }
        if ($source === 'TEMP') {
            $stmt = $link->prepare("SELECT ID, CUST_NAME as name, CUST_MOBILE as mobile, CUST_COMPANY as company, CUST_PACKAGE as package, CUST_OTHER_INFO as other_info, CALL_DIALED_STATUS as last_status, LAST_DIALED_DATE_TIME as last_call_time, TEMP_UPLOAD_DATETIME as upload_time, CALL_DIALED_TELECALLER FROM " . tn('TBL_TEMP') . " WHERE ID = ?");
        } else {
            $stmt = $link->prepare("SELECT ID, MAINDATABASE_NAME as name, MAINDATABASE_MOBILE as mobile, MAINDATABASE_COMPANY as company, MAINDATABASE_PACKAGE as package, MAINDATABASE_OTHER_INFO as other_info, MAINDATABASE_CALL_DIALED_STATUS as last_status, LAST_DIALED_DATE_TIME as last_call_time, MAINDATABASE_UPLOAD_DATETIME as upload_time, MAINDATABASE_CALL_DIALED_USER FROM " . tn('TBL_MAIN') . " WHERE ID = ?");
        }
        $stmt->bind_param('i', $leadId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$row) apiError(404, 'Lead not found');

        $linkedStmt = $link->prepare("SELECT lead_stage_new, login_case_status, is_locked_final, rework_reason, rework_count, other_info_2, custom_fields_json FROM " . tn('TBL_LEADS') . " WHERE cust_id = ? ORDER BY lead_id DESC LIMIT 1");
        $linkedRow = [];
        if ($linkedStmt) {
            $linkedStmt->bind_param('i', $leadId);
            $linkedStmt->execute();
            $linkedRow = $linkedStmt->get_result()->fetch_assoc() ?: [];
            $linkedStmt->close();
        }

        apiSuccess([
            'lead' => [
                'id' => (int)$row['ID'],
                'record_id' => (int)$row['ID'],
                'source' => $source,
                'name' => $row['name'] ?? '',
                'mobile' => $row['mobile'] ?? '',
                'company' => $row['company'] ?? '',
                'package' => $row['package'] ?? '',
                'other_info' => $row['other_info'] ?? '',
                'last_status' => $row['last_status'] ?? 'Not Called',
                'last_call_time' => $row['last_call_time'],
                'upload_time' => $row['upload_time'],
            ] + apiFormatLeadWorkflowFields($linkedRow, $salesMeta, $caseMeta)
        ]);
    } elseif ($_SERVER['REQUEST_METHOD'] === 'PUT' || $_SERVER['REQUEST_METHOD'] === 'POST') {
        $input = apiReadJson();

        $existingLeadSql = $isCrmLead
            ? "SELECT lead_id, is_locked_final, login_case_status, lead_stage_new, custom_fields_json FROM " . tn('TBL_LEADS') . " WHERE lead_id = ? LIMIT 1"
            : "SELECT lead_id, is_locked_final, login_case_status, lead_stage_new, custom_fields_json FROM " . tn('TBL_LEADS') . " WHERE lead_id = ? OR cust_id = ? ORDER BY lead_id DESC LIMIT 1";
        $existingLeadStmt = $link->prepare($existingLeadSql);
        $existingLeadRow = null;
        if ($existingLeadStmt) {
            if ($isCrmLead) {
                $existingLeadStmt->bind_param('i', $leadId);
            } else {
                $existingLeadStmt->bind_param('ii', $leadId, $leadId);
            }
            $existingLeadStmt->execute();
            $existingLeadRow = $existingLeadStmt->get_result()->fetch_assoc() ?: null;
            $existingLeadStmt->close();
        }

        if ($existingLeadRow && isLeadLockedFinal($existingLeadRow) && !canChangeFinalLeadStatus($userRole, $existingLeadRow)) {
            apiError(403, 'Lead is finalized and locked. Your role cannot edit this stage.');
        }

        $name = trim($input['name'] ?? ($input['customer_name'] ?? ''));
        $mobile = trim($input['mobile'] ?? ($input['customer_mobile'] ?? ''));
        $company = trim($input['company'] ?? ($input['customer_company'] ?? ''));
        $package = trim($input['package'] ?? ($input['customer_package'] ?? ($input['loan_amount'] ?? '')));
        $otherInfo = trim($input['other_info'] ?? ($input['notes'] ?? ($input['remarks'] ?? '')));
        $otherInfo2 = trim((string)($input['other_info_2'] ?? ''));
        $loanType = trim($input['loan_type'] ?? '');
        $netSalary = trim($input['net_salary'] ?? ($input['monthly_salary'] ?? ''));

        $canEditBank = canEditBankLoginFields($userRole);
        $bankName = $canEditBank ? trim($input['bank_name'] ?? ($input['login_bank_name'] ?? '')) : '';
        $loginBankName = $canEditBank ? trim($input['login_bank_name'] ?? ($input['bank_name'] ?? '')) : '';
        $loanAppNo = $canEditBank ? trim((string)($input['loan_app_no'] ?? '')) : '';
        $loginMode = '';
        if ($canEditBank && !empty($input['login_mode'])) {
            $candidateMode = strtoupper(trim((string)$input['login_mode']));
            if (in_array($candidateMode, loginModeOptions(), true)) {
                $loginMode = $candidateMode;
            }
        }
        $loginLocation = $canEditBank ? trim((string)($input['login_location'] ?? '')) : '';
        $bankRmName = $canEditBank ? trim((string)($input['bank_rm_name'] ?? '')) : '';
        $dsaName = $canEditBank ? trim((string)($input['dsa_name'] ?? '')) : '';

        $leadStage = trim($input['lead_stage'] ?? ($input['temperature'] ?? ''));
        $status = trim($input['status'] ?? ($input['lead_status_new'] ?? ($input['call_status'] ?? '')));
        $normRole = function_exists('getNormalizedRole') ? getNormalizedRole($userRole) : trim($userRole);
        $canMoveLeadStage = in_array(strtolower($normRole), ['super admin', 'admin', 'manager', 'supervisor', 'back office'], true) || $userId === 1;
        $pipelineStages = ['LEAD', 'FOLLOWUP', 'INTERNAL_UNDERWRITING', 'LOGIN', 'BANK_UNDERWRITING', 'SANCTIONED', 'DISBURSED', 'REJECT'];
        if (!$canMoveLeadStage && in_array(strtoupper($status), $pipelineStages, true)) {
            $status = '';
        }

        $existingCustom = ($existingLeadRow && !empty($existingLeadRow['custom_fields_json']))
            ? (json_decode((string)$existingLeadRow['custom_fields_json'], true) ?: [])
            : [];
        $customFieldsJson = $existingLeadRow['custom_fields_json'] ?? null;
        if (isset($input['custom_fields']) && is_array($input['custom_fields'])) {
            $cfRes = extractSanitizedCustomFields($link, $input['custom_fields'], $existingCustom, $userRole);
            if (!($cfRes['ok'] ?? false)) {
                apiError(422, (string)($cfRes['message'] ?? 'Invalid custom fields'));
            }
            $customFieldsJson = $cfRes['json'];
        }

        if ($isCrmLead) {
            if ($custRecordId > 0) {
                $mainExists = $link->prepare("SELECT ID FROM " . tn('TBL_MAIN') . " WHERE ID = ? LIMIT 1");
                $mainExists->bind_param('i', $custRecordId);
                $mainExists->execute();
                $mainRow = $mainExists->get_result()->fetch_assoc();
                $mainExists->close();
                if ($mainRow) {
                    $custStmt = $link->prepare("UPDATE " . tn('TBL_MAIN') . " SET
                        MAINDATABASE_NAME = CASE WHEN ? != '' THEN ? ELSE MAINDATABASE_NAME END,
                        MAINDATABASE_MOBILE = CASE WHEN ? != '' THEN ? ELSE MAINDATABASE_MOBILE END,
                        MAINDATABASE_COMPANY = CASE WHEN ? != '' THEN ? ELSE MAINDATABASE_COMPANY END,
                        MAINDATABASE_PACKAGE = CASE WHEN ? != '' THEN ? ELSE MAINDATABASE_PACKAGE END,
                        MAINDATABASE_OTHER_INFO = CASE WHEN ? != '' THEN ? ELSE MAINDATABASE_OTHER_INFO END
                        WHERE ID = ?");
                } else {
                    $custStmt = $link->prepare("UPDATE " . tn('TBL_TEMP') . " SET
                        CUST_NAME = CASE WHEN ? != '' THEN ? ELSE CUST_NAME END,
                        CUST_MOBILE = CASE WHEN ? != '' THEN ? ELSE CUST_MOBILE END,
                        CUST_COMPANY = CASE WHEN ? != '' THEN ? ELSE CUST_COMPANY END,
                        CUST_PACKAGE = CASE WHEN ? != '' THEN ? ELSE CUST_PACKAGE END,
                        CUST_OTHER_INFO = CASE WHEN ? != '' THEN ? ELSE CUST_OTHER_INFO END
                        WHERE ID = ?");
                }
                if ($custStmt) {
                    $custStmt->bind_param('ssssssssssi', $name, $name, $mobile, $mobile, $company, $company, $package, $package, $otherInfo, $otherInfo, $custRecordId);
                    $custStmt->execute();
                    $custStmt->close();
                }
            }
        } else {
            if ($source === 'TEMP') {
                $stmt = $link->prepare("UPDATE " . tn('TBL_TEMP') . " SET 
                    CUST_NAME = CASE WHEN ? != '' THEN ? ELSE CUST_NAME END,
                    CUST_MOBILE = CASE WHEN ? != '' THEN ? ELSE CUST_MOBILE END,
                    CUST_COMPANY = CASE WHEN ? != '' THEN ? ELSE CUST_COMPANY END,
                    CUST_PACKAGE = CASE WHEN ? != '' THEN ? ELSE CUST_PACKAGE END,
                    CUST_OTHER_INFO = CASE WHEN ? != '' THEN ? ELSE CUST_OTHER_INFO END,
                    CALL_DIALED_STATUS = CASE WHEN ? != '' THEN ? ELSE CALL_DIALED_STATUS END
                    WHERE ID = ?");
                $stmt->bind_param('ssssssssssssi', $name, $name, $mobile, $mobile, $company, $company, $package, $package, $otherInfo, $otherInfo, $status, $status, $leadId);
            } else {
                $stmt = $link->prepare("UPDATE " . tn('TBL_MAIN') . " SET 
                    MAINDATABASE_NAME = CASE WHEN ? != '' THEN ? ELSE MAINDATABASE_NAME END,
                    MAINDATABASE_MOBILE = CASE WHEN ? != '' THEN ? ELSE MAINDATABASE_MOBILE END,
                    MAINDATABASE_COMPANY = CASE WHEN ? != '' THEN ? ELSE MAINDATABASE_COMPANY END,
                    MAINDATABASE_PACKAGE = CASE WHEN ? != '' THEN ? ELSE MAINDATABASE_PACKAGE END,
                    MAINDATABASE_OTHER_INFO = CASE WHEN ? != '' THEN ? ELSE MAINDATABASE_OTHER_INFO END,
                    MAINDATABASE_CALL_DIALED_STATUS = CASE WHEN ? != '' THEN ? ELSE MAINDATABASE_CALL_DIALED_STATUS END
                    WHERE ID = ?");
                $stmt->bind_param('ssssssssssssi', $name, $name, $mobile, $mobile, $company, $company, $package, $package, $otherInfo, $otherInfo, $status, $status, $leadId);
            }
            $stmt->execute();
            $stmt->close();
        }

        $whereLeadClause = $isCrmLead ? "lead_id = ?" : "(lead_id = ? OR cust_id = ?)";
        $lUpd = $link->prepare("UPDATE " . tn('TBL_LEADS') . " SET
            NAME = CASE WHEN ? != '' THEN ? ELSE NAME END,
            MOBILE = CASE WHEN ? != '' THEN ? ELSE MOBILE END,
            COMPANY_NAME = CASE WHEN ? != '' THEN ? ELSE COMPANY_NAME END,
            loan_amount = CASE WHEN ? != '' THEN ? ELSE loan_amount END,
            loan_type = CASE WHEN ? != '' THEN ? ELSE loan_type END,
            net_salary = CASE WHEN ? != '' THEN ? ELSE net_salary END,
            bank_name = CASE WHEN ? != '' THEN ? ELSE bank_name END,
            login_bank_name = CASE WHEN ? != '' THEN ? ELSE login_bank_name END,
            loan_app_no = CASE WHEN ? != '' THEN ? ELSE loan_app_no END,
            login_mode = CASE WHEN ? != '' THEN ? ELSE login_mode END,
            login_location = CASE WHEN ? != '' THEN ? ELSE login_location END,
            bank_rm_name = CASE WHEN ? != '' THEN ? ELSE bank_rm_name END,
            dsa_name = CASE WHEN ? != '' THEN ? ELSE dsa_name END,
            lead_stage = CASE WHEN ? != '' THEN ? ELSE lead_stage END,
            remarks = CASE WHEN ? != '' THEN ? ELSE remarks END,
            OTHER_INFO = CASE WHEN ? != '' THEN ? ELSE OTHER_INFO END,
            other_info_2 = CASE WHEN ? != '' THEN ? ELSE other_info_2 END,
            lead_status_new = CASE WHEN ? != '' THEN ? ELSE lead_status_new END,
            custom_fields_json = ?,
            updated_by = ?,
            updated_at = NOW()
            WHERE {$whereLeadClause}");
        if ($lUpd) {
            $sTypes = str_repeat('s', 37);
            if ($isCrmLead) {
                $lUpd->bind_param($sTypes . 'ii',
                    $name, $name,
                    $mobile, $mobile,
                    $company, $company,
                    $package, $package,
                    $loanType, $loanType,
                    $netSalary, $netSalary,
                    $bankName, $bankName,
                    $loginBankName, $loginBankName,
                    $loanAppNo, $loanAppNo,
                    $loginMode, $loginMode,
                    $loginLocation, $loginLocation,
                    $bankRmName, $bankRmName,
                    $dsaName, $dsaName,
                    $leadStage, $leadStage,
                    $otherInfo, $otherInfo,
                    $otherInfo, $otherInfo,
                    $otherInfo2, $otherInfo2,
                    $status, $status,
                    $customFieldsJson,
                    $userId,
                    $leadId
                );
            } else {
                $lUpd->bind_param($sTypes . 'iii',
                    $name, $name,
                    $mobile, $mobile,
                    $company, $company,
                    $package, $package,
                    $loanType, $loanType,
                    $netSalary, $netSalary,
                    $bankName, $bankName,
                    $loginBankName, $loginBankName,
                    $loanAppNo, $loanAppNo,
                    $loginMode, $loginMode,
                    $loginLocation, $loginLocation,
                    $bankRmName, $bankRmName,
                    $dsaName, $dsaName,
                    $leadStage, $leadStage,
                    $otherInfo, $otherInfo,
                    $otherInfo, $otherInfo,
                    $otherInfo2, $otherInfo2,
                    $status, $status,
                    $customFieldsJson,
                    $userId,
                    $leadId, $leadId
                );
            }
            $lUpd->execute();
            $lUpd->close();
        }

        $targetLeadIdForHistory = $isCrmLead ? $leadId : 0;
        if ($targetLeadIdForHistory <= 0) {
            $lLookup = $link->prepare("SELECT lead_id FROM " . tn('TBL_LEADS') . " WHERE cust_id = ? ORDER BY lead_id DESC LIMIT 1");
            if ($lLookup) {
                $lLookup->bind_param('i', $leadId);
                $lLookup->execute();
                $lRow = $lLookup->get_result()->fetch_assoc();
                $lLookup->close();
                if ($lRow) $targetLeadIdForHistory = (int)$lRow['lead_id'];
            }
        }
        if ($targetLeadIdForHistory > 0) {
            $rawFollowup = trim((string)($input['next_followup_at'] ?? $input['next_followup'] ?? ''));
            if ($rawFollowup !== '') {
                $normFu = normalizeFollowupDate($rawFollowup);
                if ($normFu !== null) {
                    ensureOpenLeadFollowupIfDateProvided($link, $targetLeadIdForHistory, $userId, $normFu, $otherInfo);
                }
            }
            if (trim((string)$otherInfo) !== '') {
                addLeadAuditNote($link, $targetLeadIdForHistory, $userId, 'Remark updated: ' . trim((string)$otherInfo));
            }
            logActivity($link, $userId, 'API_LEAD_UPDATED', "Updated lead #{$targetLeadIdForHistory} via API", (string)$targetLeadIdForHistory, tn('TBL_LEADS'));
        }

        apiSuccess(['message' => 'Lead updated successfully']);
    } elseif ($_SERVER['REQUEST_METHOD'] === 'DELETE') {
        $leadCreationTime = null;
        if (isset($crmLead) && !empty($crmLead['created_at'])) {
            $leadCreationTime = $crmLead['created_at'];
        } else {
            $chkLeadTs = $link->prepare("SELECT created_at FROM " . tn('TBL_LEADS') . " WHERE lead_id = ? OR cust_id = ? LIMIT 1");
            if ($chkLeadTs) {
                $chkLeadTs->bind_param('ii', $leadId, $leadId);
                $chkLeadTs->execute();
                $lRow = $chkLeadTs->get_result()->fetch_assoc();
                $chkLeadTs->close();
                if ($lRow && !empty($lRow['created_at'])) {
                    $leadCreationTime = $lRow['created_at'];
                }
            }
            if (!$leadCreationTime) {
                $uploadCol = $source === 'TEMP' ? 'TEMP_UPLOAD_DATETIME' : 'MAINDATABASE_UPLOAD_DATETIME';
                $chkUpload = $link->prepare("SELECT {$uploadCol} as ut FROM " . tn($recordTable) . " WHERE ID = ? LIMIT 1");
                if ($chkUpload) {
                    $chkUpload->bind_param('i', $leadId);
                    $chkUpload->execute();
                    $uRow = $chkUpload->get_result()->fetch_assoc();
                    $chkUpload->close();
                    if ($uRow && !empty($uRow['ut'])) {
                        $leadCreationTime = $uRow['ut'];
                    }
                }
            }
        }

        if ($leadCreationTime) {
            $createdTs = strtotime($leadCreationTime);
            if ($createdTs > 0 && (time() - $createdTs) < (3 * 86400)) {
                $eligibleDate = date('d M Y, h:i A', $createdTs + (3 * 86400));
                apiError(403, "Leads cannot be deleted within 3 days of creation. This lead was added on " . date('d M Y', $createdTs) . " and can only be deleted after " . $eligibleDate . ".");
            }
        }

        $todayStr = date('Y-m-d');
        $delCountStmt = $link->prepare("SELECT COUNT(*) as c FROM " . tn('TBL_ACTIVITY_LOG') . " 
            WHERE USER_ID = ? AND ACTION_TYPE IN ('DELETE', 'LEAD_DELETED') AND TARGET_TABLE IN (?, 'TBL_LEADS', 'TBL_MAIN', 'TBL_TEMP') AND DATE(LOG_TIME) = ?");
        $tblLeadsForDel = tn('TBL_LEADS');
        $delCountStmt->bind_param('iss', $userId, $tblLeadsForDel, $todayStr);
        $delCountStmt->execute();
        $delCount = (int)$delCountStmt->get_result()->fetch_assoc()['c'];
        $delCountStmt->close();

        if ($delCount >= 2) {
            apiError(429, 'Daily lead deletion limit reached. You cannot delete more than 2 leads in a single day.');
        }

        if ($isCrmLead) {
            foreach ([tn('TBL_LEAD_NOTES'), tn('TBL_LEAD_FOLLOWUPS'), tn('TBL_LEAD_ASSIGNMENTS')] as $childTbl) {
                $cDel = $link->prepare("DELETE FROM {$childTbl} WHERE lead_id = ?");
                if ($cDel) {
                    $cDel->bind_param('i', $leadId);
                    $cDel->execute();
                    $cDel->close();
                }
            }
            $detach = $link->prepare("UPDATE " . tn('TBL_LEADS') . " SET parent_lead_id = NULL WHERE parent_lead_id = ?");
            if ($detach) {
                $detach->bind_param('i', $leadId);
                $detach->execute();
                $detach->close();
            }
        }

        $delLeadStmt = $link->prepare("DELETE FROM " . tn('TBL_LEADS') . " WHERE lead_id = ? OR cust_id = ?");
        $delLeadStmt->bind_param('ii', $leadId, $leadId);
        $delLeadStmt->execute();
        $delLeadStmt->close();

        if (isset($custRecordId) && $custRecordId > 0) {
            $delRecStmt = $link->prepare("DELETE FROM " . tn('TBL_MAIN') . " WHERE ID = ?");
            $delRecStmt->bind_param('i', $custRecordId);
            $delRecStmt->execute();
            $delRecStmt->close();
        } elseif (!empty($recordTable)) {
            $delRecStmt = $link->prepare("DELETE FROM " . tn($recordTable) . " WHERE ID = ?");
            $delRecStmt->bind_param('i', $leadId);
            $delRecStmt->execute();
            $delRecStmt->close();
        }

        $sourceTable = $isCrmLead ? 'TBL_LEADS' : ($source === 'TEMP' ? 'TBL_TEMP' : 'TBL_MAIN');
        logActivity($link, $userId, 'LEAD_DELETED', "User deleted lead ID {$leadId} (Daily count: " . ($delCount + 1) . ")", (string)$leadId, $sourceTable);

        apiSuccess(['message' => 'Lead deleted successfully', 'deleted_today' => $delCount + 1]);
    } else {
        apiError(405, 'Method not allowed');
    }

} elseif ($relativePath === '/follow-ups' || $relativePath === '/follow-ups/' || $relativePath === '/followups' || $relativePath === '/followups/') {
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        $status = $_GET['status'] ?? 'OPEN';
        $due = $_GET['due'] ?? 'all';
        $period = $_GET['period'] ?? null;
        $dateFrom = $_GET['date_from'] ?? null;
        $dateTo = $_GET['date_to'] ?? null;
        $page = max(1, (int)($_GET['page'] ?? 1));
        $limit = min(100, max(1, (int)($_GET['limit'] ?? 25)));
        $offset = ($page - 1) * $limit;

        $where = [];
        $params = [];
        $types = '';

        if ($period !== null && strtolower(trim($period)) !== 'all') {
            $where[] = buildDateCondition($period, $dateFrom, $dateTo, 'f.followup_at');
        }

        $where[] = "(f.user_id = ? OR l.assigned_to = ?)";
        $params[] = $userId;
        $params[] = $userId;
        $types .= 'ii';

        if ($status !== 'all' && $status !== '') {
            $where[] = "f.status = ?";
            $params[] = strtoupper($status);
            $types .= 's';
        }

        if ($due === 'today') {
            $where[] = "f.followup_at >= CURDATE() AND f.followup_at < CURDATE() + INTERVAL 1 DAY";
        } elseif ($due === 'overdue') {
            $where[] = "f.followup_at < NOW() AND f.status = 'OPEN'";
        } elseif ($due === 'upcoming') {
            $where[] = "f.followup_at >= NOW()";
        }

        $whereSql = !empty($where) ? 'WHERE ' . implode(' AND ', $where) : '';

        $cntStmt = $link->prepare("SELECT COUNT(*) as c FROM " . tn('TBL_LEAD_FOLLOWUPS') . " f LEFT JOIN " . tn('TBL_LEADS') . " l ON f.lead_id = l.lead_id $whereSql");
        if (!empty($params)) $cntStmt->bind_param($types, ...$params);
        $cntStmt->execute();
        $total = (int)$cntStmt->get_result()->fetch_assoc()['c'];
        $cntStmt->close();

        $sql = "SELECT 
                    f.id, f.lead_id, f.client_contact_id, f.contact_source, f.source_call_id, f.user_id, f.followup_at, f.note, f.status, f.completed_at, f.created_at,
                    u.NAME as officer_name,
                    l.assigned_to as lead_assigned_to,
                    COALESCE(l.NAME, m.MAINDATABASE_NAME, t.CUST_NAME, '') as customer_name,
                    COALESCE(l.MOBILE, m.MAINDATABASE_MOBILE, t.CUST_MOBILE, '') as customer_mobile,
                    COALESCE(l.COMPANY_NAME, m.MAINDATABASE_COMPANY, t.CUST_COMPANY, '') as company_name,
                    l.loan_type, l.loan_amount, l.lead_status_new as pipeline_stage
                FROM " . tn('TBL_LEAD_FOLLOWUPS') . " f
                LEFT JOIN " . tn('TBL_USERS') . " u ON f.user_id = u.ID
                LEFT JOIN " . tn('TBL_LEADS') . " l ON f.lead_id = l.lead_id
                LEFT JOIN " . tn('TBL_MAIN') . " m ON (f.client_contact_id = m.ID AND f.contact_source = 'MAIN')
                LEFT JOIN " . tn('TBL_TEMP') . " t ON (f.client_contact_id = t.ID AND f.contact_source = 'TEMP')
                $whereSql
                ORDER BY f.followup_at ASC
                LIMIT ? OFFSET ?";
        
        $params[] = $limit;
        $params[] = $offset;
        $types .= 'ii';

        $stmt = $link->prepare($sql);
        $stmt->bind_param($types, ...$params);
        $stmt->execute();
        $items = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();

        $totalPages = $total > 0 ? (int)ceil($total / $limit) : 1;
        apiSuccess([
            'data' => $items,
            'followups' => $items,
            'total' => $total,
            'page' => $page,
            'limit' => $limit,
            'total_pages' => $totalPages,
            'has_more' => $page < $totalPages
        ]);

    } elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $input = apiReadJson();
        $leadId = !empty($input['lead_id']) ? (int)$input['lead_id'] : null;
        $contactId = !empty($input['client_contact_id']) ? (int)$input['client_contact_id'] : (!empty($input['record_id']) ? (int)$input['record_id'] : null);
        $contactSource = !empty($input['contact_source']) ? strtoupper(trim($input['contact_source'])) : 'MAIN';
        if (!in_array($contactSource, ['MAIN', 'TEMP'], true)) $contactSource = 'MAIN';
        $followupAt = normalizeFollowupDate((string)($input['followup_at'] ?? ''));
        $note = trim($input['note'] ?? ($input['remarks'] ?? ''));

        if (!$followupAt) apiError(400, 'followup_at date/time is required');
        $followAllowed = apiScopeUserIds($link, $userId, $userRole, $teamId);
        $followSuper = apiIsSuper($userRole, $userId);
        if ($leadId) {
            $leadGuard = $link->prepare("SELECT assigned_to, created_by FROM " . tn('TBL_LEADS') . " WHERE lead_id = ? LIMIT 1");
            $leadGuard->bind_param('i', $leadId);
            $leadGuard->execute();
            $leadGuardRow = $leadGuard->get_result()->fetch_assoc();
            $leadGuard->close();
            if (!$leadGuardRow || !apiCanSeeRecord((int)$leadGuardRow['assigned_to'], (int)$leadGuardRow['created_by'], $followAllowed, $followSuper)) {
                apiError(403, 'Not authorized to add a follow-up on this lead');
            }
        }
        if ($contactId) {
            $ownerSql = $contactSource === 'TEMP'
                ? "SELECT CALL_DIALED_TELECALLER AS owner_id FROM " . tn('TBL_TEMP') . " WHERE ID = ? LIMIT 1"
                : "SELECT MAINDATABASE_CALL_DIALED_USER AS owner_id FROM " . tn('TBL_MAIN') . " WHERE ID = ? LIMIT 1";
            $contactGuard = $link->prepare($ownerSql);
            $contactGuard->bind_param('i', $contactId);
            $contactGuard->execute();
            $contactGuardRow = $contactGuard->get_result()->fetch_assoc();
            $contactGuard->close();
            if (!$contactGuardRow || !apiCanSeeRecord((int)$contactGuardRow['owner_id'], 0, $followAllowed, $followSuper)) {
                apiError(403, 'Not authorized to add a follow-up on this contact');
            }
        }
        if (!$leadId && !$contactId) {
            $mobile = trim($input['customer_mobile'] ?? ($input['phone_number'] ?? ($input['mobile'] ?? ($input['phone'] ?? ''))));
            $mobile = preg_replace('/[^0-9]/', '', $mobile);
            if (strlen($mobile) > 10 && substr($mobile, 0, 2) === '91') $mobile = substr($mobile, 2);
            if (!empty($mobile) && strlen($mobile) >= 10) {
                $mStmt = $link->prepare("SELECT ID FROM " . tn('TBL_MAIN') . " WHERE MAINDATABASE_MOBILE = ? LIMIT 1");
                $mStmt->bind_param('s', $mobile);
                $mStmt->execute();
                $mRow = $mStmt->get_result()->fetch_assoc();
                $mStmt->close();
                if ($mRow) {
                    $contactId = (int)$mRow['ID'];
                    $contactSource = 'MAIN';
                } else {
                    $tStmt = $link->prepare("SELECT ID FROM " . tn('TBL_TEMP') . " WHERE CUST_MOBILE = ? LIMIT 1");
                    $tStmt->bind_param('s', $mobile);
                    $tStmt->execute();
                    $tRow = $tStmt->get_result()->fetch_assoc();
                    $tStmt->close();
                    if ($tRow) {
                        $contactId = (int)$tRow['ID'];
                        $contactSource = 'TEMP';
                    } else {
                        apiError(404, 'No contact or lead exists for this number. Create the lead first.');
                    }
                }
            }
        }
        if (!$leadId && !$contactId) apiError(400, 'Either lead_id, client_contact_id, or valid phone_number is required');
        $leadIdBind = $leadId ?: 0;
        $contactIdBind = $contactId ?: 0;

        $stmt = $link->prepare("INSERT INTO " . tn('TBL_LEAD_FOLLOWUPS') . " (lead_id, client_contact_id, contact_source, user_id, followup_at, note, status, created_at) VALUES (?, ?, ?, ?, ?, ?, 'OPEN', NOW())");
        $stmt->bind_param('iissis', $leadIdBind, $contactIdBind, $contactSource, $userId, $followupAt, $note);
        $stmt->execute();
        $newId = (int)$stmt->insert_id;
        $stmt->close();

        if ($leadIdBind > 0) {
            syncLeadNextFollowupMeta($link, $leadIdBind);
        }

        apiSuccess(['message' => 'Follow-up created successfully', 'followup_id' => $newId, 'id' => $newId]);
    } else {
        apiError(405, 'Method not allowed');
    }

} elseif (preg_match('#^/follow-ups/(\d+)/(complete|reschedule)$#', $relativePath, $fMatches)) {
    $fId = (int)$fMatches[1];
    $action = $fMatches[2];
    $input = apiReadJson();

    $own = $link->prepare("SELECT f.user_id, f.lead_id, l.assigned_to, l.created_by FROM " . tn('TBL_LEAD_FOLLOWUPS') . " f LEFT JOIN " . tn('TBL_LEADS') . " l ON f.lead_id = l.lead_id WHERE f.id = ? LIMIT 1");
    $own->bind_param('i', $fId);
    $own->execute();
    $ownRow = $own->get_result()->fetch_assoc();
    $own->close();
    if (!$ownRow) apiError(404, 'Follow-up not found');
    $followLeadId = (int)($ownRow['lead_id'] ?? 0);
    $followAllowed = apiScopeUserIds($link, $userId, $userRole, $teamId);
    $followSuper = apiIsSuper($userRole, $userId);
    $canMutate = $followSuper
        || in_array((int)$ownRow['user_id'], $followAllowed, true)
        || in_array((int)($ownRow['assigned_to'] ?? 0), $followAllowed, true)
        || in_array((int)($ownRow['created_by'] ?? 0), $followAllowed, true);
    if (!$canMutate) apiError(403, 'Not authorized to change this follow-up');

    if ($action === 'complete') {
        $stmt = $link->prepare("UPDATE " . tn('TBL_LEAD_FOLLOWUPS') . " SET status = 'DONE', completed_at = NOW(), completed_by = ? WHERE id = ?");
        $stmt->bind_param('ii', $userId, $fId);
        $stmt->execute();
        $changed = $stmt->affected_rows;
        $stmt->close();
        if ($changed < 1) apiError(404, 'Follow-up not found');
        if ($followLeadId > 0) {
            syncLeadNextFollowupMeta($link, $followLeadId, true);
        }
        apiSuccess(['message' => 'Follow-up marked as completed', 'followup_id' => $fId]);
    } elseif ($action === 'reschedule') {
        $newTime = normalizeFollowupDate((string)($input['followup_at'] ?? ''));
        if (!$newTime) apiError(400, 'New followup_at date/time is required');
        $appendNote = trim($input['note'] ?? '');

        $stmt = $link->prepare("UPDATE " . tn('TBL_LEAD_FOLLOWUPS') . " SET followup_at = ?, status = 'OPEN', note = CASE WHEN ? != '' THEN CONCAT(COALESCE(note,''), '\nRescheduled: ', ?) ELSE note END WHERE id = ?");
        $stmt->bind_param('sssi', $newTime, $appendNote, $appendNote, $fId);
        $stmt->execute();
        $stmt->close();
        if ($followLeadId > 0) {
            syncLeadNextFollowupMeta($link, $followLeadId);
        }
        apiSuccess(['message' => 'Follow-up rescheduled successfully', 'followup_id' => $fId, 'new_time' => $newTime]);
    }

} elseif ($relativePath === '/data-protection' || $relativePath === '/data-protection/') {
    if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
        apiError(405, 'Method not allowed');
    }
    if (!dpdpCanUseRightsDesk()) {
        apiError(403, 'You do not have permission to open the Rights desk.');
    }
    apiSuccess(dpdpApiDesk($link));

} elseif ($relativePath === '/data-protection/requests' || $relativePath === '/data-protection/requests/') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        apiError(405, 'Method not allowed');
    }
    if (!dpdpCanUseRightsDesk()) {
        apiError(403, 'You do not have permission to open the Rights desk.');
    }
    $input = apiReadJson();
    $done = dpdpFulfillRequest(
        $link,
        (string)($input['request_type'] ?? ''),
        (string)($input['mobile'] ?? ''),
        $userId,
        (string)($input['notes'] ?? ''),
        (string)($input['correction_name'] ?? ''),
        (string)($input['correction_company'] ?? ''),
        (string)($input['customer_name'] ?? '')
    );
    if (empty($done['ok'])) {
        apiError(400, (string)($done['message'] ?? 'The request could not be completed.'));
    }
    $held = null;
    if (($done['type'] ?? '') === 'ACCESS') {
        $held = dpdpApiHeld($done['result']['held'] ?? []);
    } elseif (($done['type'] ?? '') === 'CORRECTION') {
        $held = dpdpApiHeld($done['result']['corrected'] ?? []);
    }
    apiSuccess([
        'id' => (int)$done['id'],
        'type' => (string)$done['type'],
        'mobile' => (string)$done['mobile'],
        'message' => 'Request #' . (int)$done['id'] . ' completed.',
        'held' => $held,
    ]);

} elseif ($relativePath === '/leads/reports' || $relativePath === '/leads/reports/') {
    if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
        apiError(405, 'Method not allowed');
    }

    if (!defined('USER_ID')) define('USER_ID', $userId);
    if (!defined('USER_ROLE')) define('USER_ROLE', $userRole);
    if (!defined('USER_TEAM_ID')) define('USER_TEAM_ID', $teamId);

    $range = trim((string)($_GET['range'] ?? 'this_month'));
    if ($range === '') {
        $range = 'this_month';
    }
    $from = isset($_GET['from']) ? trim((string)$_GET['from']) : null;
    $to = isset($_GET['to']) ? trim((string)$_GET['to']) : null;

    $dateCfg = getLeadDateFilterConfig($range, $from, $to);
    $filters = [
        'range' => $dateCfg['range'],
        'from' => $dateCfg['from'],
        'to' => $dateCfg['to'],
    ];

    $kpis = fetchLeadsReportKpisAndGrowth($link, $filters);
    $stageCards = fetchLeadsReportStageCards($link, $filters);
    $byBank = fetchLeadsReportPivot($link, 'bank', $filters);
    $byLoanType = fetchLeadsReportPivot($link, 'loan_type', $filters);
    $byUser = fetchLeadsReportByDimension($link, 'user', $filters);
    $byTeam = fetchLeadsReportByDimension($link, 'team', $filters);

    apiSuccess([
        'range' => $dateCfg['range'],
        'from' => $dateCfg['from'],
        'to' => $dateCfg['to'],
        'label' => $dateCfg['label'],
        'kpis' => $kpis,
        'stage_cards' => $stageCards,
        'by_bank' => $byBank,
        'by_loan_type' => $byLoanType,
        'by_user' => $byUser,
        'by_team' => $byTeam,
    ]);

} else {
    apiError(404, 'Telecaller endpoint not found');
}
} catch (Throwable $e) {
    error_log('Telecaller API error: ' . $e->getMessage() . "\n" . $e->getTraceAsString());
    $debugMsg = (defined('APP_DEBUG') && APP_DEBUG)
        ? ('API error: ' . $e->getMessage() . ' in ' . basename($e->getFile()) . ':' . $e->getLine())
        : 'Unable to process request';
    apiError(500, $debugMsg);
}
