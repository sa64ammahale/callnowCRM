<?php
ini_set('display_errors', '1');
error_reporting(E_ALL);

require_once __DIR__ . '/../php_scripts/config.php';

$_SESSION['loggedin'] = true;
$_SESSION['id'] = 1;
$_SESSION['LAST_ACTIVITY'] = time();
if (!defined('USER_ROLE')) {
    define('USER_ROLE', 'Back Office');
}

require_once __DIR__ . '/../php_scripts/auth.php';
require_once __DIR__ . '/../php_scripts/hierarchy_engine.php';
require_once __DIR__ . '/../modules/leads/lead_common.php';

$failures = 0;
$passes = 0;

function assertTrue(bool $cond, string $label): void {
    global $failures, $passes;
    if ($cond) {
        $passes++;
        echo "[PASS] $label\n";
    } else {
        $failures++;
        echo "[FAIL] $label\n";
    }
}

function assertSameValue($expected, $actual, string $label): void {
    global $failures, $passes;
    if ($expected === $actual) {
        $passes++;
        echo "[PASS] $label\n";
    } else {
        $failures++;
        echo "[FAIL] $label (expected " . var_export($expected, true) . ", got " . var_export($actual, true) . ")\n";
    }
}

echo "=== Section 1: Role & Hierarchy Engine ===\n";

assertTrue(function_exists('isBackOffice'), 'isBackOffice() function exists');
if (function_exists('isBackOffice')) {
    assertTrue(isBackOffice() === true, 'isBackOffice() returns true when USER_ROLE is Back Office');
}

assertSameValue('Back Office', getNormalizedRole('Back Office'), "getNormalizedRole('Back Office') === 'Back Office'");
assertSameValue('Back Office', getNormalizedRole('back_office'), "getNormalizedRole('back_office') === 'Back Office'");
assertSameValue('Back Office', getNormalizedRole('Back Office Executive'), "getNormalizedRole('Back Office Executive') === 'Back Office'");
assertSameValue(2, getRoleHierarchyLevel('Back Office'), "getRoleHierarchyLevel('Back Office') === 2");
assertSameValue([999999], getAuthorizedUserIds($link, 999999, 'Back Office'), 'getAuthorizedUserIds returns self-only for Back Office');

$roleRes = $link->query("SELECT role_name FROM " . tn('TBL_ROLES') . " WHERE role_name = 'Back Office' LIMIT 1");
assertTrue($roleRes && $roleRes->num_rows === 1, "roles table contains 'Back Office'");

$permRows = [];
$rpRes = $link->query("SELECT permission_key, permission_value FROM " . tn('TBL_ROLE_PERMISSIONS') . " WHERE role = 'Back Office' AND permission_key IN ('manage_leads', 'back_office_queue')");
if ($rpRes) {
    while ($r = $rpRes->fetch_assoc()) {
        $permRows[$r['permission_key']] = (int)$r['permission_value'];
    }
}
assertSameValue(1, $permRows['manage_leads'] ?? null, "role_permissions has Back Office manage_leads = 1");
assertSameValue(1, $permRows['back_office_queue'] ?? null, "role_permissions has Back Office back_office_queue = 1");

echo "\n=== Section 2: Leads Schema, Stage Definitions & Transition Guards ===\n";

ensureLeadModuleSchema($link);

$leadCols = [];
$colRes = $link->query("SHOW COLUMNS FROM " . tn('TBL_LEADS'));
if ($colRes) {
    while ($r = $colRes->fetch_assoc()) {
        $leadCols[$r['Field']] = $r['Type'];
    }
}

$expectedCols = [
    'lead_stage_new',
    'login_case_status',
    'pushed_to_login_at',
    'pushed_to_login_by',
    'back_office_user_id',
    'rework_reason',
    'rework_count',
    'is_locked_final',
    'locked_at',
    'locked_by',
    'other_info_2',
];
foreach ($expectedCols as $col) {
    assertTrue(isset($leadCols[$col]), "leads table has column {$col}");
}
assertTrue(isset($leadCols['login_mode']) && stripos($leadCols['login_mode'], "'EXPRESS'") !== false, "login_mode ENUM includes 'EXPRESS'");

assertTrue(function_exists('leadSalesStageOptions'), 'leadSalesStageOptions() exists');
if (function_exists('leadSalesStageOptions')) {
    assertSameValue(['NEW', 'FOLLOWUP', 'DOC_PICKUP', 'REJECT'], leadSalesStageOptions(), 'leadSalesStageOptions() returns expected stages');
}

assertTrue(function_exists('loginCaseStatusOptions'), 'loginCaseStatusOptions() exists');
if (function_exists('loginCaseStatusOptions')) {
    assertSameValue(
        ['LOGIN_QUEUE', 'REWORK', 'LOGIN', 'HOLD', 'PENDING', 'BANK_UNDERWRITING', 'SANCTIONED', 'DISBURSED', 'REJECT'],
        loginCaseStatusOptions(),
        'loginCaseStatusOptions() returns expected statuses'
    );
}

assertTrue(function_exists('loginCaseStatusMeta'), 'loginCaseStatusMeta() exists');
if (function_exists('loginCaseStatusMeta')) {
    $meta = loginCaseStatusMeta();
    foreach (['LOGIN_QUEUE', 'REWORK', 'LOGIN', 'HOLD', 'PENDING', 'BANK_UNDERWRITING', 'SANCTIONED', 'DISBURSED', 'REJECT'] as $st) {
        assertTrue(
            isset($meta[$st]['label'], $meta[$st]['icon'], $meta[$st]['badge_class'], $meta[$st]['description']),
            "loginCaseStatusMeta() has label/icon/badge_class/description for {$st}"
        );
    }
}

assertTrue(function_exists('loginModeOptions'), 'loginModeOptions() exists');
if (function_exists('loginModeOptions')) {
    assertTrue(in_array('EXPRESS', loginModeOptions(), true), "loginModeOptions() includes 'EXPRESS'");
}

assertTrue(function_exists('syncLegacyLeadStatus'), 'syncLegacyLeadStatus() exists');
if (function_exists('syncLegacyLeadStatus')) {
    assertSameValue('LEAD', syncLegacyLeadStatus('NEW', null), 'syncLegacyLeadStatus(NEW, null) -> LEAD');
    assertSameValue('FOLLOWUP', syncLegacyLeadStatus('FOLLOWUP', ''), 'syncLegacyLeadStatus(FOLLOWUP, "") -> FOLLOWUP');
    assertSameValue('INTERNAL_UNDERWRITING', syncLegacyLeadStatus('DOC_PICKUP', null), 'syncLegacyLeadStatus(DOC_PICKUP, null) -> INTERNAL_UNDERWRITING');
    assertSameValue('REJECT', syncLegacyLeadStatus('REJECT', null), 'syncLegacyLeadStatus(REJECT, null) -> REJECT');
    assertSameValue('INTERNAL_UNDERWRITING', syncLegacyLeadStatus('NEW', 'LOGIN_QUEUE'), 'syncLegacyLeadStatus(NEW, LOGIN_QUEUE) -> INTERNAL_UNDERWRITING');
    assertSameValue('INTERNAL_UNDERWRITING', syncLegacyLeadStatus('DOC_PICKUP', 'REWORK'), 'syncLegacyLeadStatus(DOC_PICKUP, REWORK) -> INTERNAL_UNDERWRITING');
    assertSameValue('LOGIN', syncLegacyLeadStatus('DOC_PICKUP', 'LOGIN'), 'syncLegacyLeadStatus(DOC_PICKUP, LOGIN) -> LOGIN');
    assertSameValue('BANK_UNDERWRITING', syncLegacyLeadStatus('DOC_PICKUP', 'HOLD'), 'syncLegacyLeadStatus(DOC_PICKUP, HOLD) -> BANK_UNDERWRITING');
    assertSameValue('BANK_UNDERWRITING', syncLegacyLeadStatus('DOC_PICKUP', 'PENDING'), 'syncLegacyLeadStatus(DOC_PICKUP, PENDING) -> BANK_UNDERWRITING');
    assertSameValue('BANK_UNDERWRITING', syncLegacyLeadStatus('DOC_PICKUP', 'BANK_UNDERWRITING'), 'syncLegacyLeadStatus(DOC_PICKUP, BANK_UNDERWRITING) -> BANK_UNDERWRITING');
    assertSameValue('SANCTIONED', syncLegacyLeadStatus('DOC_PICKUP', 'SANCTIONED'), 'syncLegacyLeadStatus(DOC_PICKUP, SANCTIONED) -> SANCTIONED');
    assertSameValue('DISBURSED', syncLegacyLeadStatus('DOC_PICKUP', 'DISBURSED'), 'syncLegacyLeadStatus(DOC_PICKUP, DISBURSED) -> DISBURSED');
    assertSameValue('REJECT', syncLegacyLeadStatus('DOC_PICKUP', 'REJECT'), 'syncLegacyLeadStatus(DOC_PICKUP, REJECT) -> REJECT');
}

assertTrue(function_exists('canChangeFinalLeadStatus'), 'canChangeFinalLeadStatus() exists');
if (function_exists('canChangeFinalLeadStatus')) {
    assertTrue(canChangeFinalLeadStatus('Admin') === true, 'canChangeFinalLeadStatus(Admin) === true');
    assertTrue(canChangeFinalLeadStatus('Super Admin') === true, 'canChangeFinalLeadStatus(Super Admin) === true');
    assertTrue(canChangeFinalLeadStatus('Manager') === false, 'canChangeFinalLeadStatus(Manager) === false');
    assertTrue(canChangeFinalLeadStatus('Supervisor') === false, 'canChangeFinalLeadStatus(Supervisor) === false');
    assertTrue(canChangeFinalLeadStatus('Back Office') === false, 'canChangeFinalLeadStatus(Back Office) === false');
    assertTrue(canChangeFinalLeadStatus('Officer') === false, 'canChangeFinalLeadStatus(Officer) === false');
}

assertTrue(function_exists('isLeadLockedFinal'), 'isLeadLockedFinal() exists');
if (function_exists('isLeadLockedFinal')) {
    assertTrue(isLeadLockedFinal(['is_locked_final' => 1]) === true, 'isLeadLockedFinal true when is_locked_final == 1');
    assertTrue(isLeadLockedFinal(['is_locked_final' => 0, 'login_case_status' => 'DISBURSED']) === true, 'isLeadLockedFinal true when login_case_status == DISBURSED');
    assertTrue(isLeadLockedFinal(['is_locked_final' => 0, 'login_case_status' => 'REJECT']) === true, 'isLeadLockedFinal true when login_case_status == REJECT');
    assertTrue(isLeadLockedFinal(['is_locked_final' => 0, 'lead_stage_new' => 'REJECT']) === true, 'isLeadLockedFinal true when lead_stage_new == REJECT');
    assertTrue(isLeadLockedFinal(['is_locked_final' => 0, 'lead_stage_new' => 'DOC_PICKUP', 'login_case_status' => 'LOGIN']) === false, 'isLeadLockedFinal false for active LOGIN case');
}

$nonAdminUserRes = $link->query("SELECT ID, admin_id FROM " . tn('TBL_USERS') . " WHERE STATUS = 'Active' AND ID != 1 AND admin_id IS NOT NULL LIMIT 1");
$nonAdminUserRow = $nonAdminUserRes ? $nonAdminUserRes->fetch_assoc() : null;
$testUserId = $nonAdminUserRow ? (int)$nonAdminUserRow['ID'] : 2;
$testAdminId = $nonAdminUserRow ? (int)$nonAdminUserRow['admin_id'] : 7;

$branchUserRes = $link->query("SELECT ID FROM " . tn('TBL_USERS') . " WHERE admin_id = " . (int)$testAdminId . " AND ID != " . (int)$testUserId . " LIMIT 1");
$branchUserRow = $branchUserRes ? $branchUserRes->fetch_assoc() : null;
$branchOwnerId = $branchUserRow ? (int)$branchUserRow['ID'] : 4;

$boScript = "require '__ROOT__/php_scripts/config.php'; require '__ROOT__/php_scripts/hierarchy_engine.php'; define('USER_ID', __TEST_USER_ID__); define('USER_ROLE', 'Back Office'); function isSuperAdmin() { return false; } function isAdmin() { return false; } function isManager() { return false; } function isSupervisor() { return false; } function isOfficer() { return false; } function isBackOffice() { return true; } function can(\$k) { return true; } function getAccessibleUserIds(\$l) { return [USER_ID]; } require '__ROOT__/modules/leads/lead_common.php'; \$cond = getLeadAccessCondition(\$link, 'l'); \$vIn = canViewLead(\$link, ['assigned_to' => __BRANCH_OWNER_ID__, 'team_id' => 0, 'login_case_status' => 'LOGIN_QUEUE']); \$vNull = canViewLead(\$link, ['assigned_to' => __BRANCH_OWNER_ID__, 'team_id' => 0, 'login_case_status' => null]); \$vOut = canViewLead(\$link, ['assigned_to' => 999999, 'team_id' => 0, 'login_case_status' => 'LOGIN_QUEUE']); \$eIn = canEditLead(['assigned_to' => __BRANCH_OWNER_ID__, 'team_id' => 0, 'login_case_status' => 'LOGIN_QUEUE']); \$eNull = canEditLead(['assigned_to' => __BRANCH_OWNER_ID__, 'team_id' => 0, 'login_case_status' => null]); \$eOut = canEditLead(['assigned_to' => 999999, 'team_id' => 0, 'login_case_status' => 'LOGIN_QUEUE']); echo json_encode(compact('cond', 'vIn', 'vNull', 'vOut', 'eIn', 'eNull', 'eOut'));";
$repoRoot = str_replace('\\', '/', realpath(__DIR__ . '/..'));
$boScript = str_replace(['__ROOT__', '__TEST_USER_ID__', '__BRANCH_OWNER_ID__'], [$repoRoot, (string)$testUserId, (string)$branchOwnerId], $boScript);
$boOut = shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($boScript));
$boRes = is_string($boOut) ? json_decode(trim($boOut), true) : null;

$accessCond = $boRes['cond'] ?? null;
assertTrue(is_string($accessCond) && strpos($accessCond, 'l.login_case_status IS NOT NULL') !== false, 'getLeadAccessCondition includes l.login_case_status IS NOT NULL for Back Office');
assertTrue(($boRes['vIn'] ?? null) === true, 'canViewLead allows Back Office on login_case_status IS NOT NULL lead in branch');
assertTrue(($boRes['vNull'] ?? null) === false, 'canViewLead denies Back Office on non-login lead');
assertTrue(($boRes['vOut'] ?? null) === false, 'canViewLead denies Back Office on out-of-branch lead');
assertTrue(($boRes['eIn'] ?? null) === true, 'canEditLead allows Back Office on login_case_status IS NOT NULL lead in branch');
assertTrue(($boRes['eNull'] ?? null) === false, 'canEditLead denies Back Office on non-login lead');
assertTrue(($boRes['eOut'] ?? null) === false, 'canEditLead denies Back Office on out-of-branch lead');

echo "\nSummary: $passes passed, $failures failed\n";
exit($failures > 0 ? 1 : 0);
