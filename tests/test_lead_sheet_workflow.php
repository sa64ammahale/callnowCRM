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

echo "\n=== Section 3: Workflow Queue Transitions, Rework Loop, Finality Lock & Multi-Bank Clone ===\n";

$serviceFile = __DIR__ . '/../modules/leads/lead_queue_service.php';
assertTrue(file_exists($serviceFile), 'lead_queue_service.php exists');
assertTrue(file_exists(__DIR__ . '/../modules/leads/php_scripts/lead_queue_action.php'), 'lead_queue_action.php exists');

if (file_exists($serviceFile)) {
    require_once $serviceFile;
}

$testMobile = '99999' . str_pad((string)random_int(10000, 99999), 5, '0', STR_PAD_LEFT);
$testCustId = 0;
$testLeadId = 0;
$clonedLeadId = 0;

try {
    $stmtMain = mysqli_prepare($link, "INSERT INTO " . tn('TBL_MAIN') . " (MAINDATABASE_NAME, MAINDATABASE_MOBILE, MAINDATABASE_COMPANY, MAINDATABASE_UPLOAD_DATETIME) VALUES (?, ?, 'Test Corp', NOW())");
    $tName = 'Workflow Test Customer';
    mysqli_stmt_bind_param($stmtMain, 'ss', $tName, $testMobile);
    mysqli_stmt_execute($stmtMain);
    $testCustId = (int)mysqli_insert_id($link);
    mysqli_stmt_close($stmtMain);

    $stmtLead = mysqli_prepare(
        $link,
        "INSERT INTO " . tn('TBL_LEADS') . " (cust_id, assigned_to, team_id, assigned_by, lead_status, lead_stage, priority, created_by, updated_by, lead_stage_new, lead_status_new, login_mode, other_info_2, created_at, updated_at)
         VALUES (?, ?, 0, ?, 'New', 'Cold', 'Medium', ?, ?, 'NEW', 'LEAD', 'EXPRESS', 'Extra Info 2', NOW(), NOW())"
    );
    $actorId = 1;
    mysqli_stmt_bind_param($stmtLead, 'iiiii', $testCustId, $actorId, $actorId, $actorId, $actorId);
    mysqli_stmt_execute($stmtLead);
    $testLeadId = (int)mysqli_insert_id($link);
    mysqli_stmt_close($stmtLead);

    assertTrue($testLeadId > 0, 'Created test lead with lead_stage_new = NEW');

    $fetchLead = static function (mysqli $link, int $id): ?array {
        $st = mysqli_prepare($link, "SELECT * FROM " . tn('TBL_LEADS') . " WHERE lead_id = ? LIMIT 1");
        mysqli_stmt_bind_param($st, 'i', $id);
        mysqli_stmt_execute($st);
        $row = mysqli_stmt_get_result($st)->fetch_assoc();
        mysqli_stmt_close($st);
        return $row ?: null;
    };

    $leadRow = $fetchLead($link, $testLeadId);
    assertSameValue('NEW', $leadRow['lead_stage_new'] ?? null, 'Initial lead_stage_new is NEW');
    assertSameValue('LEAD', $leadRow['lead_status_new'] ?? null, 'Initial lead_status_new is LEAD');
    assertSameValue('EXPRESS', $leadRow['login_mode'] ?? null, 'login_mode EXPRESS persisted');
    assertSameValue('Extra Info 2', $leadRow['other_info_2'] ?? null, 'other_info_2 persisted');

    // 1. Sales stage transitions: NEW -> FOLLOWUP -> DOC_PICKUP
    assertTrue(function_exists('updateLeadSalesStage'), 'updateLeadSalesStage() exists');
    if (function_exists('updateLeadSalesStage')) {
        $r1 = updateLeadSalesStage($link, $testLeadId, 'FOLLOWUP', $actorId, 'Officer');
        assertTrue(($r1['ok'] ?? false) === true, 'updateLeadSalesStage NEW -> FOLLOWUP succeeds');
        $leadRow = $fetchLead($link, $testLeadId);
        assertSameValue('FOLLOWUP', $leadRow['lead_stage_new'] ?? null, 'lead_stage_new updated to FOLLOWUP');
        assertSameValue('FOLLOWUP', $leadRow['lead_status_new'] ?? null, 'lead_status_new synced to FOLLOWUP');

        $r2 = updateLeadSalesStage($link, $testLeadId, 'DOC_PICKUP', $actorId, 'Officer');
        assertTrue(($r2['ok'] ?? false) === true, 'updateLeadSalesStage FOLLOWUP -> DOC_PICKUP succeeds');
        $leadRow = $fetchLead($link, $testLeadId);
        assertSameValue('DOC_PICKUP', $leadRow['lead_stage_new'] ?? null, 'lead_stage_new updated to DOC_PICKUP');
        assertSameValue('INTERNAL_UNDERWRITING', $leadRow['lead_status_new'] ?? null, 'lead_status_new synced to INTERNAL_UNDERWRITING');
    }

    // 2. push_to_login_queue
    assertTrue(function_exists('pushLeadToLoginQueue'), 'pushLeadToLoginQueue() exists');
    if (function_exists('pushLeadToLoginQueue')) {
        $rPush = pushLeadToLoginQueue($link, $testLeadId, $actorId, 'Officer');
        assertTrue(($rPush['ok'] ?? false) === true, 'pushLeadToLoginQueue succeeds');
        $leadRow = $fetchLead($link, $testLeadId);
        assertSameValue('LOGIN_QUEUE', $leadRow['login_case_status'] ?? null, 'login_case_status is LOGIN_QUEUE');
        assertTrue(!empty($leadRow['pushed_to_login_at']), 'pushed_to_login_at is set');
        assertSameValue($actorId, (int)($leadRow['pushed_to_login_by'] ?? 0), 'pushed_to_login_by is set');
        assertSameValue(0, (int)($leadRow['rework_flag'] ?? -1), 'rework_flag is 0');
    }

    // 3. back_office_rework (requires reason, increments rework_count, sets rework_flag = 1)
    assertTrue(function_exists('sendLeadToRework'), 'sendLeadToRework() exists');
    if (function_exists('sendLeadToRework')) {
        $rEmpty = sendLeadToRework($link, $testLeadId, $actorId, 'Back Office', '   ');
        assertTrue(($rEmpty['ok'] ?? true) === false, 'sendLeadToRework rejects empty rework_reason');

        $rRework = sendLeadToRework($link, $testLeadId, $actorId, 'Back Office', 'PAN card blurred');
        assertTrue(($rRework['ok'] ?? false) === true, 'sendLeadToRework LOGIN_QUEUE -> REWORK succeeds');
        $leadRow = $fetchLead($link, $testLeadId);
        assertSameValue('REWORK', $leadRow['login_case_status'] ?? null, 'login_case_status is REWORK');
        assertSameValue(1, (int)($leadRow['rework_flag'] ?? 0), 'rework_flag is 1');
        assertSameValue(1, (int)($leadRow['rework_count'] ?? 0), 'rework_count incremented to 1');
        assertSameValue('PAN card blurred', $leadRow['rework_reason'] ?? null, 'rework_reason saved');

        // Re-push REWORK -> LOGIN_QUEUE clears rework_flag
        if (function_exists('pushLeadToLoginQueue')) {
            $rRepush = pushLeadToLoginQueue($link, $testLeadId, $actorId, 'Officer');
            assertTrue(($rRepush['ok'] ?? false) === true, 'Re-pushing REWORK -> LOGIN_QUEUE succeeds');
            $leadRow = $fetchLead($link, $testLeadId);
            assertSameValue('LOGIN_QUEUE', $leadRow['login_case_status'] ?? null, 'login_case_status back to LOGIN_QUEUE');
            assertSameValue(0, (int)($leadRow['rework_flag'] ?? -1), 'rework_flag cleared on re-push');
            assertSameValue(1, (int)($leadRow['rework_count'] ?? 0), 'rework_count preserved at 1');
        }
    }

    // 4. back_office_push_login: LOGIN_QUEUE -> LOGIN
    assertTrue(function_exists('pushLeadToBankLogin'), 'pushLeadToBankLogin() exists');
    if (function_exists('pushLeadToBankLogin')) {
        $rLogin = pushLeadToBankLogin($link, $testLeadId, $actorId, 'Back Office');
        assertTrue(($rLogin['ok'] ?? false) === true, 'pushLeadToBankLogin LOGIN_QUEUE -> LOGIN succeeds');
        $leadRow = $fetchLead($link, $testLeadId);
        assertSameValue('LOGIN', $leadRow['login_case_status'] ?? null, 'login_case_status is LOGIN');
        assertSameValue('LOGIN', $leadRow['lead_status_new'] ?? null, 'lead_status_new synced to LOGIN');
        assertSameValue('SUCCESS', $leadRow['login_status'] ?? null, 'login_status is SUCCESS');
        assertSameValue($actorId, (int)($leadRow['back_office_user_id'] ?? 0), 'back_office_user_id is set');
    }

    // 5. Post-login rework: LOGIN -> REWORK, then back to LOGIN_QUEUE -> LOGIN
    if (function_exists('sendLeadToRework') && function_exists('pushLeadToLoginQueue') && function_exists('pushLeadToBankLogin')) {
        $rPostRework = sendLeadToRework($link, $testLeadId, $actorId, 'Back Office', 'Bank asked for latest 3M payslip');
        assertTrue(($rPostRework['ok'] ?? false) === true, 'Post-login rework from LOGIN -> REWORK allowed');
        $leadRow = $fetchLead($link, $testLeadId);
        assertSameValue('REWORK', $leadRow['login_case_status'] ?? null, 'login_case_status is REWORK after post-login rework');
        assertSameValue(2, (int)($leadRow['rework_count'] ?? 0), 'rework_count incremented to 2');

        pushLeadToLoginQueue($link, $testLeadId, $actorId, 'Officer');
        pushLeadToBankLogin($link, $testLeadId, $actorId, 'Back Office');
    }

    // 6. update_case_status: HOLD -> PENDING -> BANK_UNDERWRITING -> SANCTIONED -> DISBURSED
    assertTrue(function_exists('updateLeadCaseStatus'), 'updateLeadCaseStatus() exists');
    if (function_exists('updateLeadCaseStatus')) {
        foreach (['HOLD', 'PENDING', 'BANK_UNDERWRITING', 'SANCTIONED'] as $st) {
            $rSt = updateLeadCaseStatus($link, $testLeadId, $st, $actorId, 'Back Office');
            assertTrue(($rSt['ok'] ?? false) === true, "updateLeadCaseStatus -> {$st} succeeds");
            $leadRow = $fetchLead($link, $testLeadId);
            assertSameValue($st, $leadRow['login_case_status'] ?? null, "login_case_status is {$st}");
            assertSameValue(syncLegacyLeadStatus('DOC_PICKUP', $st), $leadRow['lead_status_new'] ?? null, "lead_status_new synced for {$st}");
        }

        // Post-login rework from BANK_UNDERWRITING is also allowed (test on same flow by moving back or testing before DISBURSED)
        $rDisb = updateLeadCaseStatus($link, $testLeadId, 'DISBURSED', $actorId, 'Back Office');
        assertTrue(($rDisb['ok'] ?? false) === true, 'updateLeadCaseStatus -> DISBURSED succeeds');
        $leadRow = $fetchLead($link, $testLeadId);
        assertSameValue('DISBURSED', $leadRow['login_case_status'] ?? null, 'login_case_status is DISBURSED');
        assertSameValue(1, (int)($leadRow['is_locked_final'] ?? 0), 'is_locked_final set to 1 on DISBURSED');
        assertTrue(!empty($leadRow['locked_at']), 'locked_at is set on DISBURSED');
        assertSameValue($actorId, (int)($leadRow['locked_by'] ?? 0), 'locked_by is set on DISBURSED');

        // 7. Finality lock enforcement
        foreach (['Officer', 'Supervisor', 'Back Office', 'Manager'] as $nonAdminRole) {
            $rBlocked = updateLeadCaseStatus($link, $testLeadId, 'SANCTIONED', $actorId, $nonAdminRole);
            assertTrue(($rBlocked['ok'] ?? true) === false, "{$nonAdminRole} blocked from changing finalized lead status");
        }

        $rAdmin = updateLeadCaseStatus($link, $testLeadId, 'REJECT', $actorId, 'Admin');
        assertTrue(($rAdmin['ok'] ?? false) === true, 'Admin CAN change finalized lead status');
        $leadRow = $fetchLead($link, $testLeadId);
        assertSameValue('REJECT', $leadRow['login_case_status'] ?? null, 'Admin changed status to REJECT');
        assertSameValue(1, (int)($leadRow['is_locked_final'] ?? 0), 'is_locked_final remains 1 on REJECT');

        $rSuperAdmin = updateLeadCaseStatus($link, $testLeadId, 'SANCTIONED', $actorId, 'Super Admin');
        assertTrue(($rSuperAdmin['ok'] ?? false) === true, 'Super Admin CAN unlock/change finalized lead status');
        $leadRow = $fetchLead($link, $testLeadId);
        assertSameValue('SANCTIONED', $leadRow['login_case_status'] ?? null, 'Super Admin changed status to SANCTIONED');
        assertSameValue(0, (int)($leadRow['is_locked_final'] ?? -1), 'is_locked_final cleared when moved off final status');
    }

    // 8. Multi-bank clone
    assertTrue(function_exists('cloneLeadToBank'), 'cloneLeadToBank() exists');
    if (function_exists('cloneLeadToBank')) {
        $rClone = cloneLeadToBank($link, $testLeadId, $actorId, 'Back Office', [
            'login_bank_name' => 'HDFC Bank',
            'loan_app_no' => 'HDFC-999',
            'login_mode' => 'EXPRESS',
            'remarks' => 'Second bank login',
        ]);
        assertTrue(($rClone['ok'] ?? false) === true, 'cloneLeadToBank succeeds');
        $clonedLeadId = (int)($rClone['new_lead_id'] ?? 0);
        assertTrue($clonedLeadId > 0, 'cloneLeadToBank returns new_lead_id');
        if ($clonedLeadId > 0) {
            $childRow = $fetchLead($link, $clonedLeadId);
            assertSameValue($testLeadId, (int)($childRow['parent_lead_id'] ?? 0), 'Child lead has parent_lead_id = original_lead_id');
            assertSameValue('LOGIN', $childRow['login_case_status'] ?? null, 'Child lead login_case_status is LOGIN');
            assertSameValue('DOC_PICKUP', $childRow['lead_stage_new'] ?? null, 'Child lead lead_stage_new is DOC_PICKUP');
            assertSameValue('LOGIN', $childRow['lead_status_new'] ?? null, 'Child lead lead_status_new is LOGIN');
            assertSameValue(0, (int)($childRow['is_locked_final'] ?? -1), 'Child lead is_locked_final is 0');
            assertSameValue('HDFC Bank', $childRow['login_bank_name'] ?? null, 'Child lead login_bank_name overridden');
            assertSameValue('EXPRESS', $childRow['login_mode'] ?? null, 'Child lead login_mode overridden to EXPRESS');
        }
    }
} finally {
    if ($clonedLeadId > 0) {
        mysqli_query($link, "DELETE FROM " . tn('TBL_LEAD_NOTES') . " WHERE lead_id = " . (int)$clonedLeadId);
        mysqli_query($link, "DELETE FROM " . tn('TBL_LEADS') . " WHERE lead_id = " . (int)$clonedLeadId);
    }
    if ($testLeadId > 0) {
        mysqli_query($link, "DELETE FROM " . tn('TBL_LEAD_NOTES') . " WHERE lead_id = " . (int)$testLeadId);
        mysqli_query($link, "DELETE FROM " . tn('TBL_LEADS') . " WHERE lead_id = " . (int)$testLeadId);
    }
    if ($testCustId > 0) {
        mysqli_query($link, "DELETE FROM " . tn('TBL_MAIN') . " WHERE ID = " . (int)$testCustId);
    }
}

echo "\n=== Section 4: Google Sheet Data Service, Tabs, Search & Back Office Scoping ===\n";

$sheetServiceFile = __DIR__ . '/../modules/leads/lead_sheet_service.php';
assertTrue(file_exists($sheetServiceFile), 'lead_sheet_service.php exists');
if (file_exists($sheetServiceFile)) {
    require_once $sheetServiceFile;
}

assertTrue(function_exists('buildLeadSheetTabCondition'), 'buildLeadSheetTabCondition() exists');
assertTrue(function_exists('fetchLeadSheetDataset'), 'fetchLeadSheetDataset() exists');

if (function_exists('buildLeadSheetTabCondition')) {
    assertSameValue('1=1', buildLeadSheetTabCondition('all'), 'Tab all condition');
    assertTrue(strpos(buildLeadSheetTabCondition('login_queue'), "LOGIN_QUEUE") !== false, 'Tab login_queue condition');
    assertTrue(strpos(buildLeadSheetTabCondition('rework'), "REWORK") !== false, 'Tab rework condition');
    assertTrue(strpos(buildLeadSheetTabCondition('login_cases'), "BANK_UNDERWRITING") !== false, 'Tab login_cases condition');
    assertTrue(strpos(buildLeadSheetTabCondition('disbursed'), "DISBURSED") !== false, 'Tab disbursed condition');
    assertTrue(strpos(buildLeadSheetTabCondition('rejected'), "REJECT") !== false, 'Tab rejected condition');
}

if (function_exists('fetchLeadSheetDataset')) {
    $s4Tag = 'SheetTest' . random_int(1000, 9999);
    $s4MobileBase = '98888' . str_pad((string)random_int(1000, 9999), 4, '0', STR_PAD_LEFT);
    $s4CustIds = [];
    $s4LeadIds = [];

    try {
        $createS4Lead = static function (array $cfg) use ($link, $s4Tag, &$s4CustIds, &$s4LeadIds): int {
            $stmtM = mysqli_prepare($link, "INSERT INTO " . tn('TBL_MAIN') . " (MAINDATABASE_NAME, MAINDATABASE_MOBILE, MAINDATABASE_COMPANY, MAINDATABASE_UPLOAD_DATETIME) VALUES (?, ?, ?, NOW())");
            $cName = $s4Tag . ' ' . $cfg['name'];
            $cMob = $cfg['mobile'];
            $cComp = $cfg['company'] ?? 'Sheet Corp';
            mysqli_stmt_bind_param($stmtM, 'sss', $cName, $cMob, $cComp);
            mysqli_stmt_execute($stmtM);
            $cid = (int)mysqli_insert_id($link);
            mysqli_stmt_close($stmtM);
            $s4CustIds[] = $cid;

            $stmtL = mysqli_prepare(
                $link,
                "INSERT INTO " . tn('TBL_LEADS') . " (cust_id, assigned_to, team_id, assigned_by, lead_status, lead_stage, priority, created_by, updated_by, lead_stage_new, login_case_status, lead_status_new, login_bank_name, loan_app_no, login_mode, rework_flag, rework_reason, is_locked_final, other_info_2, login_date, created_at, updated_at)
                 VALUES (?, ?, 0, 1, 'New', 'Cold', 'Medium', 1, 1, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, CURDATE(), NOW(), NOW())"
            );
            $assigned = (int)($cfg['assigned_to'] ?? 1);
            $stageNew = $cfg['lead_stage_new'] ?? 'NEW';
            $caseStatus = $cfg['login_case_status'];
            $statusNew = $cfg['lead_status_new'] ?? 'LEAD';
            $bankName = $cfg['login_bank_name'] ?? '';
            $appNo = $cfg['loan_app_no'] ?? '';
            $mode = $cfg['login_mode'] ?? 'ONLINE';
            $reworkFlag = (int)($cfg['rework_flag'] ?? 0);
            $reworkReason = $cfg['rework_reason'] ?? null;
            $lockedFinal = (int)($cfg['is_locked_final'] ?? 0);
            $otherInfo2 = $cfg['other_info_2'] ?? 'Alt Info';
            mysqli_stmt_bind_param($stmtL, 'iissssssisis', $cid, $assigned, $stageNew, $caseStatus, $statusNew, $bankName, $appNo, $mode, $reworkFlag, $reworkReason, $lockedFinal, $otherInfo2);
            mysqli_stmt_execute($stmtL);
            $lid = (int)mysqli_insert_id($link);
            mysqli_stmt_close($stmtL);
            $s4LeadIds[] = $lid;
            return $lid;
        };

        $idSales = $createS4Lead([
            'name' => 'Alpha Sales',
            'mobile' => $s4MobileBase . '1',
            'lead_stage_new' => 'NEW',
            'login_case_status' => null,
            'lead_status_new' => 'LEAD',
            'assigned_to' => $branchOwnerId,
        ]);
        $idQueue = $createS4Lead([
            'name' => 'Beta Queue',
            'mobile' => $s4MobileBase . '2',
            'lead_stage_new' => 'DOC_PICKUP',
            'login_case_status' => 'LOGIN_QUEUE',
            'lead_status_new' => 'INTERNAL_UNDERWRITING',
            'login_bank_name' => 'ICICI Bank',
            'loan_app_no' => $s4Tag . '-APP01',
            'assigned_to' => $branchOwnerId,
        ]);
        $idRework = $createS4Lead([
            'name' => 'Gamma Rework',
            'mobile' => $s4MobileBase . '3',
            'lead_stage_new' => 'DOC_PICKUP',
            'login_case_status' => 'REWORK',
            'lead_status_new' => 'INTERNAL_UNDERWRITING',
            'rework_flag' => 1,
            'rework_reason' => 'Missing KYC',
            'assigned_to' => $branchOwnerId,
        ]);
        $idLogin = $createS4Lead([
            'name' => 'Delta Login',
            'mobile' => $s4MobileBase . '4',
            'lead_stage_new' => 'DOC_PICKUP',
            'login_case_status' => 'LOGIN',
            'lead_status_new' => 'LOGIN',
            'login_bank_name' => 'Axis Bank',
            'loan_app_no' => $s4Tag . '-APP02',
            'login_mode' => 'EXPRESS',
            'assigned_to' => $branchOwnerId,
        ]);
        $idDisbursed = $createS4Lead([
            'name' => 'Epsilon Disbursed',
            'mobile' => $s4MobileBase . '5',
            'lead_stage_new' => 'DOC_PICKUP',
            'login_case_status' => 'DISBURSED',
            'lead_status_new' => 'DISBURSED',
            'is_locked_final' => 1,
            'assigned_to' => $branchOwnerId,
        ]);
        $idRejected = $createS4Lead([
            'name' => 'Zeta Rejected',
            'mobile' => $s4MobileBase . '6',
            'lead_stage_new' => 'DOC_PICKUP',
            'login_case_status' => 'REJECT',
            'lead_status_new' => 'REJECT',
            'is_locked_final' => 1,
            'assigned_to' => $branchOwnerId,
        ]);
        $outBranchRes = mysqli_query($link, "SELECT ID FROM " . tn('TBL_USERS') . " WHERE admin_id IS NOT NULL AND admin_id != " . (int)$testAdminId . " LIMIT 1");
        $outBranchRow = $outBranchRes ? mysqli_fetch_assoc($outBranchRes) : null;
        $outBranchOwnerId = $outBranchRow ? (int)$outBranchRow['ID'] : 1;

        $idOutBranch = $createS4Lead([
            'name' => 'Omega OutBranch',
            'mobile' => $s4MobileBase . '7',
            'lead_stage_new' => 'DOC_PICKUP',
            'login_case_status' => 'LOGIN_QUEUE',
            'lead_status_new' => 'INTERNAL_UNDERWRITING',
            'assigned_to' => $outBranchOwnerId,
        ]);

        // Test as Super Admin (USER_ID=1, USER_ROLE='Back Office' in this process, so test via Admin/SuperAdmin subprocess for full dataset)
        $saScript = "require '__ROOT__/php_scripts/config.php'; require '__ROOT__/php_scripts/hierarchy_engine.php'; define('USER_ID', 1); define('USER_ROLE', 'Super Admin'); function isSuperAdmin() { return true; } function isAdmin() { return false; } function isManager() { return false; } function isSupervisor() { return false; } function isOfficer() { return false; } function isBackOffice() { return false; } function can(\$k) { return true; } function getAccessibleUserIds(\$l) { return []; } require '__ROOT__/modules/leads/lead_common.php'; require '__ROOT__/modules/leads/lead_sheet_service.php'; \$resAll = fetchLeadSheetDataset(\$link, ['tab' => 'all', 'search' => '__TAG__', 'range' => 'all', 'length' => -1]); \$resQueue = fetchLeadSheetDataset(\$link, ['tab' => 'login_queue', 'search' => '__TAG__', 'range' => 'all', 'length' => -1]); \$resRework = fetchLeadSheetDataset(\$link, ['tab' => 'rework', 'search' => '__TAG__', 'range' => 'all', 'length' => -1]); \$resCases = fetchLeadSheetDataset(\$link, ['tab' => 'login_cases', 'search' => '__TAG__', 'range' => 'all', 'length' => -1]); \$resDisb = fetchLeadSheetDataset(\$link, ['tab' => 'disbursed', 'search' => '__TAG__', 'range' => 'all', 'length' => -1]); \$resRej = fetchLeadSheetDataset(\$link, ['tab' => 'rejected', 'search' => '__TAG__', 'range' => 'all', 'length' => -1]); \$resAppSearch = fetchLeadSheetDataset(\$link, ['tab' => 'all', 'search' => '__TAG__-APP01', 'range' => 'all', 'length' => -1]); \$resBankSearch = fetchLeadSheetDataset(\$link, ['tab' => 'all', 'search' => 'Axis Bank', 'range' => 'all', 'length' => -1]); echo json_encode(['all' => \$resAll, 'queue' => \$resQueue, 'rework' => \$resRework, 'cases' => \$resCases, 'disb' => \$resDisb, 'rej' => \$resRej, 'app' => \$resAppSearch, 'bank' => \$resBankSearch]);";
        $saScript = str_replace(['__ROOT__', '__TAG__'], [$repoRoot, $s4Tag], $saScript);
        $saOut = shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($saScript));
        $saData = is_string($saOut) ? json_decode(trim($saOut), true) : null;

        assertTrue(is_array($saData) && isset($saData['all']['rows']), 'Super Admin fetchLeadSheetDataset returns valid payload');
        if (is_array($saData)) {
            $extractIds = static fn (array $r): array => array_map(static fn ($row) => (int)$row['lead_id'], $r['rows'] ?? []);
            assertSameValue(7, count($saData['all']['rows'] ?? []), 'Tab all returns all 7 tagged test leads');
            assertTrue(in_array($idQueue, $extractIds($saData['queue']), true), 'Tab login_queue includes Beta Queue');
            assertTrue(!in_array($idSales, $extractIds($saData['queue']), true), 'Tab login_queue excludes Alpha Sales');
            assertTrue(in_array($idRework, $extractIds($saData['rework']), true), 'Tab rework includes Gamma Rework');
            assertTrue(in_array($idLogin, $extractIds($saData['cases']), true), 'Tab login_cases includes Delta Login');
            assertTrue(in_array($idDisbursed, $extractIds($saData['disb']), true), 'Tab disbursed includes Epsilon Disbursed');
            assertTrue(in_array($idRejected, $extractIds($saData['rej']), true), 'Tab rejected includes Zeta Rejected');
            assertTrue(in_array($idQueue, $extractIds($saData['app']), true), 'Search by loan_app_no finds Beta Queue');
            assertTrue(in_array($idLogin, $extractIds($saData['bank']), true), 'Search by bank name finds Delta Login');

            $sampleRow = $saData['rework']['rows'][0] ?? [];
            assertTrue(isset($sampleRow['tsa_display'], $sampleRow['other_info_2'], $sampleRow['rework_reason'], $sampleRow['is_locked_final']), 'Sheet row includes TSA, other_info_2, rework_reason, is_locked_final');
        }

        // Test Back Office branch scoping
        $boSheetScript = "require '__ROOT__/php_scripts/config.php'; require '__ROOT__/php_scripts/hierarchy_engine.php'; define('USER_ID', __TEST_USER_ID__); define('USER_ROLE', 'Back Office'); function isSuperAdmin() { return false; } function isAdmin() { return false; } function isManager() { return false; } function isSupervisor() { return false; } function isOfficer() { return false; } function isBackOffice() { return true; } function can(\$k) { return true; } function getAccessibleUserIds(\$l) { return [USER_ID]; } require '__ROOT__/modules/leads/lead_common.php'; require '__ROOT__/modules/leads/lead_sheet_service.php'; \$resBo = fetchLeadSheetDataset(\$link, ['tab' => 'all', 'search' => '__TAG__', 'range' => 'all', 'length' => -1]); echo json_encode(\$resBo);";
        $boSheetScript = str_replace(['__ROOT__', '__TEST_USER_ID__', '__TAG__'], [$repoRoot, (string)$testUserId, $s4Tag], $boSheetScript);
        $boSheetOut = shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($boSheetScript));
        $boSheetData = is_string($boSheetOut) ? json_decode(trim($boSheetOut), true) : null;
        $boIds = array_map(static fn ($row) => (int)$row['lead_id'], $boSheetData['rows'] ?? []);
        assertTrue(in_array($idQueue, $boIds, true), 'Back Office sees in-branch LOGIN_QUEUE lead');
        assertTrue(!in_array($idSales, $boIds, true), 'Back Office does NOT see non-login sales lead');
        assertTrue(!in_array($idOutBranch, $boIds, true), 'Back Office does NOT see out-of-branch LOGIN_QUEUE lead');
    } finally {
        if (!empty($s4LeadIds)) {
            mysqli_query($link, "DELETE FROM " . tn('TBL_LEAD_NOTES') . " WHERE lead_id IN (" . implode(',', array_map('intval', $s4LeadIds)) . ")");
            mysqli_query($link, "DELETE FROM " . tn('TBL_LEADS') . " WHERE lead_id IN (" . implode(',', array_map('intval', $s4LeadIds)) . ")");
        }
        if (!empty($s4CustIds)) {
            mysqli_query($link, "DELETE FROM " . tn('TBL_MAIN') . " WHERE ID IN (" . implode(',', array_map('intval', $s4CustIds)) . ")");
        }
    }
}

echo "\n=== Section 5: Mobile API Backwards Compatibility & Lead Sheet Sync ===\n";

$apiAuthFile = __DIR__ . '/../php_scripts/api_auth.php';
assertTrue(file_exists($apiAuthFile), 'php_scripts/api_auth.php exists');
if (file_exists($apiAuthFile)) {
    if (!defined('API_SKIP_AUTO_AUTH')) {
        define('API_SKIP_AUTO_AUTH', true);
    }
    require_once $apiAuthFile;
}

assertTrue(function_exists('syncCallToLeadsAndPipeline'), 'syncCallToLeadsAndPipeline() exists');

if (function_exists('syncCallToLeadsAndPipeline')) {
    $s5Tag = 'MobileApiTest' . random_int(1000, 9999);
    $s5Mobile = '97777' . str_pad((string)random_int(10000, 99999), 5, '0', STR_PAD_LEFT);
    $s5CustId = 0;
    $s5LeadId = 0;

    try {
        $stmtM5 = mysqli_prepare($link, "INSERT INTO " . tn('TBL_MAIN') . " (MAINDATABASE_NAME, MAINDATABASE_MOBILE, MAINDATABASE_COMPANY, MAINDATABASE_UPLOAD_DATETIME) VALUES (?, ?, 'Mobile Corp', NOW())");
        mysqli_stmt_bind_param($stmtM5, 'ss', $s5Tag, $s5Mobile);
        mysqli_stmt_execute($stmtM5);
        $s5CustId = (int)mysqli_insert_id($link);
        mysqli_stmt_close($stmtM5);
        assertTrue($s5CustId > 0, 'Created Section 5 test customer in TBL_MAIN');

        $nextFollow1 = date('Y-m-d H:i:s', strtotime('+1 day'));
        $s5LeadId = (int)syncCallToLeadsAndPipeline($link, 'MAIN', $s5CustId, 1, 'Interested', 'Mobile API interested call', $nextFollow1);
        assertTrue($s5LeadId > 0, 'syncCallToLeadsAndPipeline creates lead on Interested call');

        $st5 = mysqli_prepare($link, "SELECT lead_id, lead_status_new, lead_stage_new, login_case_status FROM " . tn('TBL_LEADS') . " WHERE lead_id = ? LIMIT 1");
        mysqli_stmt_bind_param($st5, 'i', $s5LeadId);
        mysqli_stmt_execute($st5);
        $row5 = mysqli_stmt_get_result($st5)->fetch_assoc();
        mysqli_stmt_close($st5);

        assertSameValue('LEAD', $row5['lead_status_new'] ?? null, 'Mobile API insert sets lead_status_new = LEAD');
        assertSameValue('NEW', $row5['lead_stage_new'] ?? null, 'Mobile API insert sets lead_stage_new = NEW');

        $nextFollow2 = date('Y-m-d H:i:s', strtotime('+2 days'));
        $s5CbLeadId = (int)syncCallToLeadsAndPipeline($link, 'MAIN', $s5CustId, 1, 'Callback', 'Mobile API callback update', $nextFollow2);
        assertSameValue($s5LeadId, $s5CbLeadId, 'syncCallToLeadsAndPipeline returns existing lead_id on Callback');

        $st5b = mysqli_prepare($link, "SELECT lead_id, lead_status_new, lead_stage_new FROM " . tn('TBL_LEADS') . " WHERE lead_id = ? LIMIT 1");
        mysqli_stmt_bind_param($st5b, 'i', $s5LeadId);
        mysqli_stmt_execute($st5b);
        $row5b = mysqli_stmt_get_result($st5b)->fetch_assoc();
        mysqli_stmt_close($st5b);

        assertSameValue('FOLLOWUP', $row5b['lead_status_new'] ?? null, 'Mobile API callback sets lead_status_new = FOLLOWUP');
        assertSameValue('FOLLOWUP', $row5b['lead_stage_new'] ?? null, 'Mobile API callback sets lead_stage_new = FOLLOWUP');

        $s5SheetScript = "require '__ROOT__/php_scripts/config.php'; require '__ROOT__/php_scripts/hierarchy_engine.php'; define('USER_ID', 1); define('USER_ROLE', 'Super Admin'); function isSuperAdmin() { return true; } function isAdmin() { return false; } function isManager() { return false; } function isSupervisor() { return false; } function isOfficer() { return false; } function isBackOffice() { return false; } function can(\$k) { return true; } function getAccessibleUserIds(\$l) { return []; } require '__ROOT__/modules/leads/lead_common.php'; require '__ROOT__/modules/leads/lead_sheet_service.php'; echo json_encode(fetchLeadSheetDataset(\$link, ['tab' => 'all', 'search' => '__TAG__', 'range' => 'all', 'length' => -1]));";
        $s5SheetScript = str_replace(['__ROOT__', '__TAG__'], [$repoRoot, $s5Tag], $s5SheetScript);
        $s5SheetOut = shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($s5SheetScript));
        $s5SheetData = is_string($s5SheetOut) ? json_decode(trim($s5SheetOut), true) : null;
        $s5Rows = $s5SheetData['rows'] ?? [];
        assertSameValue(1, count($s5Rows), 'fetchLeadSheetDataset returns mobile API lead');
        if (!empty($s5Rows[0])) {
            assertSameValue('FOLLOWUP', $s5Rows[0]['lead_stage_new'] ?? null, 'Sheet row exposes lead_stage_new = FOLLOWUP');
            assertSameValue('FOLLOWUP', $s5Rows[0]['status_key'] ?? null, 'Sheet row status_key resolves to FOLLOWUP');
        }
    } finally {
        if ($s5LeadId > 0) {
            mysqli_query($link, "DELETE FROM " . tn('TBL_LEAD_FOLLOWUPS') . " WHERE lead_id = " . (int)$s5LeadId);
            mysqli_query($link, "DELETE FROM " . tn('TBL_CONTACT_LEAD_CONVERSIONS') . " WHERE lead_id = " . (int)$s5LeadId);
            mysqli_query($link, "DELETE FROM " . tn('TBL_LEADS') . " WHERE lead_id = " . (int)$s5LeadId);
        }
        if ($s5CustId > 0) {
            mysqli_query($link, "DELETE FROM " . tn('TBL_MAIN') . " WHERE ID = " . (int)$s5CustId);
        }
    }
}

echo "\n=== Section 6: Pipeline AJAX, Lead Cards Data & 12-Stage Dashboard Funnel ===\n";

assertTrue(file_exists(__DIR__ . '/../modules/leads/php_scripts/lead_pipeline_ajax.php'), 'lead_pipeline_ajax.php exists');
assertTrue(file_exists(__DIR__ . '/../modules/leads/php_scripts/lead_cards_data.php'), 'lead_cards_data.php exists');
assertTrue(file_exists(__DIR__ . '/../modules/leads/leads_dashboard.php'), 'leads_dashboard.php exists');

$runEndpoint = static function (string $relPath, int $userId, string $method, array $params) use ($repoRoot): ?array {
    $csrf = 's6_test_csrf_token';
    $b64 = base64_encode(json_encode($params));
    $script = "require '__ROOT__/php_scripts/config.php'; \$_SESSION['loggedin']=true; \$_SESSION['id']=__UID__; \$_SESSION['LAST_ACTIVITY']=time(); \$_SESSION['csrf_token']='__CSRF__'; \$_SERVER['REQUEST_METHOD']='__METHOD__'; \$params=json_decode(base64_decode('__B64__'), true); if ('__METHOD__' === 'POST') { \$_POST = \$params; \$_POST['csrf_token'] = '__CSRF__'; } else { \$_GET = \$params; } include '__ROOT__/__REL__';";
    $script = str_replace(
        ['__ROOT__', '__UID__', '__CSRF__', '__METHOD__', '__B64__', '__REL__'],
        [$repoRoot, (string)$userId, $csrf, $method, $b64, $relPath],
        $script
    );
    $out = shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($script));
    return is_string($out) ? json_decode(trim($out), true) : null;
};

$runDashboard = static function (int $userId) use ($repoRoot): ?array {
    $script = "require '__ROOT__/php_scripts/config.php'; \$_SESSION['loggedin']=true; \$_SESSION['id']=__UID__; \$_SESSION['LAST_ACTIVITY']=time(); \$_GET['range']='all'; ob_start(); include '__ROOT__/modules/leads/leads_dashboard.php'; \$html = ob_get_clean(); echo json_encode(['statusCounts' => \$statusCounts ?? [], 'totalLeads' => \$totalLeads ?? 0, 'activePipeline' => \$activePipeline ?? 0, 'htmlB64' => base64_encode((string)\$html)]);";
    $script = str_replace(['__ROOT__', '__UID__'], [$repoRoot, (string)$userId], $script);
    $out = shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($script));
    $decoded = is_string($out) ? json_decode(trim($out), true) : null;
    if (is_array($decoded) && isset($decoded['htmlB64'])) {
        $html = base64_decode((string)$decoded['htmlB64']) ?: '';
        $decoded['htmlLen'] = strlen($html);
        $decoded['hasFunnel'] = strpos($html, 'Pipeline Stage Progression') !== false;
        $decoded['hasLabels'] = strpos($html, 'Login Queue') !== false && strpos($html, 'Bank UW') !== false && strpos($html, 'Disbursed') !== false;
        unset($decoded['htmlB64']);
    }
    return $decoded;
};

$s6Tag = 'S6Test' . random_int(1000, 9999);
$s6MobileBase = '96666' . str_pad((string)random_int(1000, 9999), 4, '0', STR_PAD_LEFT);
$s6CustIds = [];
$s6LeadIds = [];
$origTrialRes = mysqli_query($link, "SELECT id, trial_ends_at FROM super_admin_account LIMIT 1");
$origTrialRow = $origTrialRes ? mysqli_fetch_assoc($origTrialRes) : null;

try {
    if ($origTrialRow) {
        mysqli_query($link, "UPDATE super_admin_account SET trial_ends_at = DATE_ADD(NOW(), INTERVAL 1 DAY) WHERE id = " . (int)$origTrialRow['id']);
    }
    $createS6Lead = static function (string $name, string $mobile, string $salesStage, ?string $caseStatus, int $assignedTo = 4) use ($link, $s6Tag, &$s6CustIds, &$s6LeadIds): int {
        $stmtM = mysqli_prepare($link, "INSERT INTO " . tn('TBL_MAIN') . " (MAINDATABASE_NAME, MAINDATABASE_MOBILE, MAINDATABASE_COMPANY, MAINDATABASE_UPLOAD_DATETIME) VALUES (?, ?, 'S6 Corp', NOW())");
        $cName = $s6Tag . ' ' . $name;
        mysqli_stmt_bind_param($stmtM, 'ss', $cName, $mobile);
        mysqli_stmt_execute($stmtM);
        $cid = (int)mysqli_insert_id($link);
        mysqli_stmt_close($stmtM);
        $s6CustIds[] = $cid;

        $legacyStatus = syncLegacyLeadStatus($salesStage, $caseStatus);
        $isFinal = ($salesStage === 'REJECT' || in_array((string)$caseStatus, ['DISBURSED', 'REJECT'], true)) ? 1 : 0;
        $reworkFlag = ($caseStatus === 'REWORK') ? 1 : 0;
        $reworkReason = ($caseStatus === 'REWORK') ? 'S6 initial rework' : null;
        $reworkCount = ($caseStatus === 'REWORK') ? 1 : 0;

        $stmtL = mysqli_prepare(
            $link,
            "INSERT INTO " . tn('TBL_LEADS') . " (cust_id, assigned_to, team_id, assigned_by, lead_status, lead_stage, priority, created_by, updated_by, lead_stage_new, login_case_status, lead_status_new, login_mode, rework_flag, rework_reason, rework_count, is_locked_final, other_info_2, login_bank_name, loan_app_no, login_date, created_at, updated_at)
             VALUES (?, ?, 0, 1, 'New', 'Cold', 'Medium', 1, 1, ?, ?, ?, 'ONLINE', ?, ?, ?, ?, 'S6 Info 2', 'SBI', 'APP-S6', CURDATE(), NOW(), NOW())"
        );
        mysqli_stmt_bind_param($stmtL, 'iisssisii', $cid, $assignedTo, $salesStage, $caseStatus, $legacyStatus, $reworkFlag, $reworkReason, $reworkCount, $isFinal);
        mysqli_stmt_execute($stmtL);
        $lid = (int)mysqli_insert_id($link);
        mysqli_stmt_close($stmtL);
        $s6LeadIds[] = $lid;
        return $lid;
    };

    $officerRowRes = mysqli_query($link, "SELECT ID FROM " . tn('TBL_USERS') . " WHERE STATUS = 'Active' AND ROLE = 'Officer' LIMIT 1");
    $officerRow = $officerRowRes ? mysqli_fetch_assoc($officerRowRes) : null;
    $s6OfficerId = $officerRow ? (int)$officerRow['ID'] : 4;

    $dashBefore = $runDashboard(1);
    assertTrue(($dashBefore['hasFunnel'] ?? false) === true && ($dashBefore['hasLabels'] ?? false) === true, 'leads_dashboard.php renders 12-stage funnel cleanly (len=' . ($dashBefore['htmlLen'] ?? -1) . ', funnel=' . var_export($dashBefore['hasFunnel'] ?? null, true) . ', labels=' . var_export($dashBefore['hasLabels'] ?? null, true) . ')');

    $s6PipeLeadId = $createS6Lead('PipelineFlow', $s6MobileBase . '0', 'NEW', null, $s6OfficerId);
    assertTrue($s6PipeLeadId > 0, 'Created Section 6 pipeline test lead');

    // 6.1 lead_pipeline_ajax.php counts & column loading
    $salesCounts = $runEndpoint('modules/leads/php_scripts/lead_pipeline_ajax.php', 1, 'GET', ['action' => 'counts', 'board' => 'sales', 'range' => 'all']);
    assertTrue(($salesCounts['success'] ?? false) === true && ($salesCounts['board'] ?? '') === 'sales', 'lead_pipeline_ajax counts (board=sales) succeeds');
    assertTrue(isset($salesCounts['counts']['NEW']) && (int)$salesCounts['counts']['NEW'] >= 1, 'lead_pipeline_ajax sales counts includes NEW');

    $loginCounts = $runEndpoint('modules/leads/php_scripts/lead_pipeline_ajax.php', 1, 'GET', ['action' => 'counts', 'board' => 'login', 'range' => 'all']);
    assertTrue(($loginCounts['success'] ?? false) === true && ($loginCounts['board'] ?? '') === 'login', 'lead_pipeline_ajax counts (board=login) succeeds');

    $salesCol = $runEndpoint('modules/leads/php_scripts/lead_pipeline_ajax.php', 1, 'GET', ['action' => 'load_column', 'board' => 'sales', 'stage' => 'NEW', 'range' => 'all', 'search' => $s6Tag]);
    assertTrue(($salesCol['success'] ?? false) === true && strpos((string)($salesCol['html'] ?? ''), (string)$s6PipeLeadId) !== false, 'lead_pipeline_ajax load_column (sales/NEW) returns test lead');

    // 6.2 lead_pipeline_ajax.php move_stage on sales board
    $mvFollowup = $runEndpoint('modules/leads/php_scripts/lead_pipeline_ajax.php', 1, 'POST', ['action' => 'move_stage', 'board' => 'sales', 'lead_id' => $s6PipeLeadId, 'new_stage' => 'FOLLOWUP', 'range' => 'all']);
    assertTrue(($mvFollowup['success'] ?? false) === true && ($mvFollowup['new_stage'] ?? '') === 'FOLLOWUP', 'lead_pipeline_ajax move_stage NEW -> FOLLOWUP succeeds');

    $mvDoc = $runEndpoint('modules/leads/php_scripts/lead_pipeline_ajax.php', 1, 'POST', ['action' => 'move_stage', 'board' => 'sales', 'lead_id' => $s6PipeLeadId, 'new_stage' => 'DOC_PICKUP', 'range' => 'all']);
    assertTrue(($mvDoc['success'] ?? false) === true && ($mvDoc['new_stage'] ?? '') === 'DOC_PICKUP', 'lead_pipeline_ajax move_stage FOLLOWUP -> DOC_PICKUP succeeds');

    // Push to login queue, then test login board column, rework validation, transitions & finality lock
    if (function_exists('pushLeadToLoginQueue')) {
        pushLeadToLoginQueue($link, $s6PipeLeadId, 1, 'Admin');
    }

    $loginCol = $runEndpoint('modules/leads/php_scripts/lead_pipeline_ajax.php', 1, 'GET', ['action' => 'load_column', 'board' => 'login', 'stage' => 'LOGIN_QUEUE', 'range' => 'all', 'search' => $s6Tag]);
    assertTrue(($loginCol['success'] ?? false) === true && strpos((string)($loginCol['html'] ?? ''), (string)$s6PipeLeadId) !== false, 'lead_pipeline_ajax load_column (login/LOGIN_QUEUE) returns test lead');

    $mvReworkEmpty = $runEndpoint('modules/leads/php_scripts/lead_pipeline_ajax.php', 1, 'POST', ['action' => 'move_stage', 'board' => 'login', 'lead_id' => $s6PipeLeadId, 'new_stage' => 'REWORK', 'rework_reason' => '   ']);
    assertTrue(($mvReworkEmpty['error'] ?? false) === true && ($mvReworkEmpty['success'] ?? false) === false, 'lead_pipeline_ajax move_stage to REWORK rejects empty rework_reason');

    $mvReworkOk = $runEndpoint('modules/leads/php_scripts/lead_pipeline_ajax.php', 1, 'POST', ['action' => 'move_stage', 'board' => 'login', 'lead_id' => $s6PipeLeadId, 'new_stage' => 'REWORK', 'rework_reason' => 'Missing bank statement']);
    assertTrue(($mvReworkOk['success'] ?? false) === true && ($mvReworkOk['new_stage'] ?? '') === 'REWORK', 'lead_pipeline_ajax move_stage to REWORK with reason succeeds');

    foreach (['LOGIN', 'BANK_UNDERWRITING', 'SANCTIONED', 'DISBURSED'] as $nextCase) {
        $mvCase = $runEndpoint('modules/leads/php_scripts/lead_pipeline_ajax.php', 1, 'POST', ['action' => 'move_stage', 'board' => 'login', 'lead_id' => $s6PipeLeadId, 'new_stage' => $nextCase, 'range' => 'all']);
        assertTrue(($mvCase['success'] ?? false) === true && ($mvCase['new_stage'] ?? '') === $nextCase, "lead_pipeline_ajax move_stage -> {$nextCase} succeeds");
    }

    $mvOfficerBlocked = $runEndpoint('modules/leads/php_scripts/lead_pipeline_ajax.php', $s6OfficerId, 'POST', ['action' => 'move_stage', 'board' => 'login', 'lead_id' => $s6PipeLeadId, 'new_stage' => 'SANCTIONED']);
    assertTrue(($mvOfficerBlocked['error'] ?? false) === true && ($mvOfficerBlocked['success'] ?? false) === false, 'lead_pipeline_ajax finality lock blocks non-Admin from moving DISBURSED lead');

    $mvAdminUnlock = $runEndpoint('modules/leads/php_scripts/lead_pipeline_ajax.php', 1, 'POST', ['action' => 'move_stage', 'board' => 'login', 'lead_id' => $s6PipeLeadId, 'new_stage' => 'SANCTIONED']);
    assertTrue(($mvAdminUnlock['success'] ?? false) === true && (int)($mvAdminUnlock['is_locked_final'] ?? 1) === 0, 'lead_pipeline_ajax allows Admin to unlock DISBURSED lead');

    // 6.3 lead_cards_data.php filters & returned fields
    $cNew = $createS6Lead('CardNew', $s6MobileBase . '1', 'NEW', null, $s6OfficerId);
    $cQueue = $createS6Lead('CardQueue', $s6MobileBase . '2', 'DOC_PICKUP', 'LOGIN_QUEUE', $s6OfficerId);
    $cRework = $createS6Lead('CardRework', $s6MobileBase . '3', 'DOC_PICKUP', 'REWORK', $s6OfficerId);
    $cBankUw = $createS6Lead('CardBankUW', $s6MobileBase . '4', 'DOC_PICKUP', 'BANK_UNDERWRITING', $s6OfficerId);
    $cSanc = $createS6Lead('CardSanc', $s6MobileBase . '5', 'DOC_PICKUP', 'SANCTIONED', $s6OfficerId);
    $cDisb = $createS6Lead('CardDisb', $s6MobileBase . '6', 'DOC_PICKUP', 'DISBURSED', $s6OfficerId);

    $cardFilterMap = [
        'SALES:NEW' => $cNew,
        'CASE:LOGIN_QUEUE' => $cQueue,
        'CASE:REWORK' => $cRework,
        'CASE:BANK_UNDERWRITING' => $cBankUw,
        'CASE:SANCTIONED' => $cSanc,
        'CASE:DISBURSED' => $cDisb,
    ];
    foreach ($cardFilterMap as $quickFilter => $expectedCardLeadId) {
        $cardRes = $runEndpoint('modules/leads/php_scripts/lead_cards_data.php', 1, 'POST', [
            'quickStatus' => $quickFilter,
            'loginMonth' => '',
            'range' => 'all',
            'search' => $s6Tag,
            'perPage' => 50,
            'page' => 1,
        ]);
        assertTrue(($cardRes['ok'] ?? false) === true, "lead_cards_data quickStatus={$quickFilter} returns ok=true");
        $cardIds = array_map(static fn ($c) => (int)($c['lead_id'] ?? 0), $cardRes['cards'] ?? []);
        assertTrue(in_array($expectedCardLeadId, $cardIds, true), "lead_cards_data quickStatus={$quickFilter} includes expected lead");
        if ($quickFilter === 'CASE:REWORK' && !empty($cardRes['cards'][0])) {
            $sampleCard = $cardRes['cards'][0];
            assertTrue(
                isset($sampleCard['lead_id'], $sampleCard['customer_name'], $sampleCard['mobile'], $sampleCard['lead_stage_new'], $sampleCard['login_case_status'], $sampleCard['is_locked_final'], $sampleCard['rework_reason'], $sampleCard['rework_count'], $sampleCard['other_info_2'], $sampleCard['timeline'], $sampleCard['identity'], $sampleCard['financial'], $sampleCard['banking'], $sampleCard['source'], $sampleCard['notes']),
                'lead_cards_data card payload includes all required fields'
            );
        }
    }

    // 6.4 leads_dashboard.php 12-stage KPI/funnel counts
    // Add the remaining stages not yet created in Section 6 so all 12 stages have at least +1 delta from baseline
    $createS6Lead('DashFollowup', $s6MobileBase . '7', 'FOLLOWUP', null, $s6OfficerId);
    $createS6Lead('DashDocPickup', $s6MobileBase . '8', 'DOC_PICKUP', null, $s6OfficerId);
    $createS6Lead('DashLogin', $s6MobileBase . '9', 'DOC_PICKUP', 'LOGIN', $s6OfficerId);
    $createS6Lead('DashHold', $s6MobileBase . 'A', 'DOC_PICKUP', 'HOLD', $s6OfficerId);
    $createS6Lead('DashPending', $s6MobileBase . 'B', 'DOC_PICKUP', 'PENDING', $s6OfficerId);
    $createS6Lead('DashReject', $s6MobileBase . 'C', 'DOC_PICKUP', 'REJECT', $s6OfficerId);

    $dashAfter = $runDashboard(1);
    $all12Stages = ['NEW', 'FOLLOWUP', 'DOC_PICKUP', 'LOGIN_QUEUE', 'REWORK', 'LOGIN', 'HOLD', 'PENDING', 'BANK_UNDERWRITING', 'SANCTIONED', 'DISBURSED', 'REJECT'];
    foreach ($all12Stages as $stKey) {
        $beforeCnt = (int)($dashBefore['statusCounts'][$stKey] ?? 0);
        $afterCnt = (int)($dashAfter['statusCounts'][$stKey] ?? 0);
        assertTrue($afterCnt > $beforeCnt, "leads_dashboard.php 12-stage count incremented for {$stKey} ({$beforeCnt} -> {$afterCnt})");
    }
} finally {
    if ($origTrialRow) {
        $origTrialVal = $origTrialRow['trial_ends_at'] !== null ? ("'" . mysqli_real_escape_string($link, $origTrialRow['trial_ends_at']) . "'") : 'NULL';
        mysqli_query($link, "UPDATE super_admin_account SET trial_ends_at = {$origTrialVal} WHERE id = " . (int)$origTrialRow['id']);
    }
    if (!empty($s6LeadIds)) {
        mysqli_query($link, "DELETE FROM " . tn('TBL_LEAD_NOTES') . " WHERE lead_id IN (" . implode(',', array_map('intval', $s6LeadIds)) . ")");
        mysqli_query($link, "DELETE FROM " . tn('TBL_LEADS') . " WHERE lead_id IN (" . implode(',', array_map('intval', $s6LeadIds)) . ")");
    }
    if (!empty($s6CustIds)) {
        mysqli_query($link, "DELETE FROM " . tn('TBL_MAIN') . " WHERE ID IN (" . implode(',', array_map('intval', $s6CustIds)) . ")");
    }
}

echo "\n=== Section 7: Unified Add/Edit, Role-Level Field Permissions & Finality Lock ===\n";

assertTrue(function_exists('canEditBankLoginFields'), 'canEditBankLoginFields() exists');
if (function_exists('canEditBankLoginFields')) {
    assertTrue(canEditBankLoginFields('Back Office') === true, 'canEditBankLoginFields(Back Office) === true');
    assertTrue(canEditBankLoginFields('Supervisor') === true, 'canEditBankLoginFields(Supervisor) === true');
    assertTrue(canEditBankLoginFields('Manager') === true, 'canEditBankLoginFields(Manager) === true');
    assertTrue(canEditBankLoginFields('Admin') === true, 'canEditBankLoginFields(Admin) === true');
    assertTrue(canEditBankLoginFields('Super Admin') === true, 'canEditBankLoginFields(Super Admin) === true');
    assertTrue(canEditBankLoginFields('Officer') === false, 'canEditBankLoginFields(Officer) === false');
}

assertTrue(function_exists('canEditLeadFields'), 'canEditLeadFields() exists');
if (function_exists('canEditLeadFields')) {
    $lockedLead = ['is_locked_final' => 1, 'login_case_status' => 'DISBURSED'];
    $unlockedLead = ['is_locked_final' => 0, 'login_case_status' => 'LOGIN'];
    assertTrue(canEditLeadFields($lockedLead, 'Officer') === false, 'canEditLeadFields(locked, Officer) === false');
    assertTrue(canEditLeadFields($lockedLead, 'Back Office') === false, 'canEditLeadFields(locked, Back Office) === false');
    assertTrue(canEditLeadFields($lockedLead, 'Supervisor') === false, 'canEditLeadFields(locked, Supervisor) === false');
    assertTrue(canEditLeadFields($lockedLead, 'Manager') === false, 'canEditLeadFields(locked, Manager) === false');
    assertTrue(canEditLeadFields($lockedLead, 'Admin') === true, 'canEditLeadFields(locked, Admin) === true');
    assertTrue(canEditLeadFields($lockedLead, 'Super Admin') === true, 'canEditLeadFields(locked, Super Admin) === true');
    assertTrue(canEditLeadFields($unlockedLead, 'Officer') === true, 'canEditLeadFields(unlocked, Officer) === true');
}

assertTrue(function_exists('createLeadFromPayload'), 'createLeadFromPayload() exists');
if (function_exists('createLeadFromPayload')) {
    $s7Mobile = '95555' . str_pad((string)random_int(10000, 99999), 5, '0', STR_PAD_LEFT);
    $s7LeadId = 0;
    $s7CustId = 0;
    $s7OrigTrialRes = mysqli_query($link, "SELECT id, trial_ends_at FROM super_admin_account LIMIT 1");
    $s7OrigTrialRow = $s7OrigTrialRes ? mysqli_fetch_assoc($s7OrigTrialRes) : null;
    try {
        if ($s7OrigTrialRow) {
            mysqli_query($link, "UPDATE super_admin_account SET trial_ends_at = DATE_ADD(NOW(), INTERVAL 1 DAY) WHERE id = " . (int)$s7OrigTrialRow['id']);
        }
        $officerRes7 = mysqli_query($link, "SELECT ID, TEAM_ID FROM " . tn('TBL_USERS') . " WHERE STATUS = 'Active' AND ROLE = 'Officer' LIMIT 1");
        $officerRow7 = $officerRes7 ? mysqli_fetch_assoc($officerRes7) : null;
        $s7OfficerId = $officerRow7 ? (int)$officerRow7['ID'] : 4;

        $createRes = createLeadFromPayload($link, [
            'customer_name' => 'S7 Unified Customer',
            'mobile' => $s7Mobile,
            'company_name' => 'S7 Corp',
            'net_salary' => '65000',
            'assigned_to' => $s7OfficerId,
            'lead_stage_new' => 'DOC_PICKUP',
            'login_bank_name' => 'Should Be Ignored For Officer',
            'loan_app_no' => 'OFF-APP-999',
            'bank_rm_name' => 'RM Ignored',
            'dsa_name' => 'DSA Ignored',
            'login_mode' => 'EXPRESS',
            'login_location' => 'Mumbai',
        ], $s7OfficerId, 'Officer');

        assertTrue(($createRes['ok'] ?? false) === true, 'createLeadFromPayload succeeds for Officer');
        $s7LeadId = (int)($createRes['lead_id'] ?? 0);
        assertTrue($s7LeadId > 0, 'createLeadFromPayload returns lead_id');

        if ($s7LeadId > 0) {
            $st7 = mysqli_prepare($link, "SELECT * FROM " . tn('TBL_LEADS') . " WHERE lead_id = ? LIMIT 1");
            mysqli_stmt_bind_param($st7, 'i', $s7LeadId);
            mysqli_stmt_execute($st7);
            $row7 = mysqli_stmt_get_result($st7)->fetch_assoc();
            mysqli_stmt_close($st7);
            $s7CustId = (int)($row7['cust_id'] ?? 0);

            assertSameValue('NEW', $row7['lead_stage_new'] ?? null, 'Officer createLeadFromPayload forces lead_stage_new = NEW');
            assertSameValue('LEAD', $row7['lead_status_new'] ?? null, 'Officer createLeadFromPayload syncs lead_status_new = LEAD');
            assertSameValue('', (string)($row7['login_bank_name'] ?? ''), 'Officer createLeadFromPayload does not set login_bank_name');
            assertSameValue('', (string)($row7['loan_app_no'] ?? ''), 'Officer createLeadFromPayload does not set loan_app_no');

            // Admin sets bank login fields via lead_update.php
            $s7MgrId = 1;

            $updMgr = $runEndpoint('modules/leads/lead_update.php', $s7MgrId, 'POST', [
                'ajax' => '1',
                'lead_id' => $s7LeadId,
                'action' => 'save_lead',
                'customer_name' => 'S7 Unified Customer',
                'mobile' => $s7Mobile,
                'company_name' => 'S7 Corp',
                'net_salary' => '70000',
                'assigned_to' => $s7OfficerId,
                'lead_stage_new' => 'DOC_PICKUP',
                'login_bank_name' => 'HDFC Bank',
                'loan_app_no' => 'HDFC-777',
                'bank_rm_name' => 'Ramesh RM',
                'dsa_name' => 'DSA Partner',
                'login_mode' => 'ONLINE',
                'login_location' => 'Delhi',
            ]);
            assertTrue(($updMgr['success'] ?? false) === true, 'Manager/Admin lead_update.php succeeds');

            // Officer tries to overwrite bank login fields via lead_update.php -> must be preserved
            $updOff = $runEndpoint('modules/leads/lead_update.php', $s7OfficerId, 'POST', [
                'ajax' => '1',
                'lead_id' => $s7LeadId,
                'action' => 'save_lead',
                'customer_name' => 'S7 Unified Customer',
                'mobile' => $s7Mobile,
                'company_name' => 'S7 Corp Updated',
                'net_salary' => '75000',
                'assigned_to' => $s7OfficerId,
                'lead_stage_new' => 'DOC_PICKUP',
                'login_bank_name' => 'ICICI Bank',
                'loan_app_no' => 'HACK-000',
                'bank_rm_name' => 'Fake RM',
                'dsa_name' => 'Fake DSA',
                'login_mode' => 'PHYSICALLY',
                'login_location' => 'Fake City',
            ]);
            assertTrue(($updOff['success'] ?? false) === true, 'Officer lead_update.php succeeds for allowed fields');

            $st7b = mysqli_prepare($link, "SELECT l.*, m.MAINDATABASE_COMPANY FROM " . tn('TBL_LEADS') . " l LEFT JOIN " . tn('TBL_MAIN') . " m ON m.ID = l.cust_id WHERE l.lead_id = ? LIMIT 1");
            mysqli_stmt_bind_param($st7b, 'i', $s7LeadId);
            mysqli_stmt_execute($st7b);
            $row7b = mysqli_stmt_get_result($st7b)->fetch_assoc();
            mysqli_stmt_close($st7b);

            assertSameValue('75000', $row7b['net_salary'] ?? null, 'Officer CAN update net_salary');
            assertSameValue('S7 Corp Updated', $row7b['MAINDATABASE_COMPANY'] ?? null, 'Officer CAN update company_name');
            assertSameValue('HDFC Bank', $row7b['login_bank_name'] ?? null, 'Officer CANNOT overwrite login_bank_name');
            assertSameValue('HDFC-777', $row7b['loan_app_no'] ?? null, 'Officer CANNOT overwrite loan_app_no');
            assertSameValue('Ramesh RM', $row7b['bank_rm_name'] ?? null, 'Officer CANNOT overwrite bank_rm_name');
            assertSameValue('DSA Partner', $row7b['dsa_name'] ?? null, 'Officer CANNOT overwrite dsa_name');
            assertSameValue('ONLINE', $row7b['login_mode'] ?? null, 'Officer CANNOT overwrite login_mode');
            assertSameValue('Delhi', $row7b['login_location'] ?? null, 'Officer CANNOT overwrite login_location');

            // Lock lead (is_locked_final = 1) -> Non-Admin cannot edit ANY field
            mysqli_query($link, "UPDATE " . tn('TBL_LEADS') . " SET is_locked_final = 1, login_case_status = 'DISBURSED', lead_status_new = 'DISBURSED' WHERE lead_id = " . (int)$s7LeadId);

            $updLockedOff = $runEndpoint('modules/leads/lead_update.php', $s7OfficerId, 'POST', [
                'ajax' => '1',
                'lead_id' => $s7LeadId,
                'action' => 'save_lead',
                'customer_name' => 'S7 Unified Customer',
                'mobile' => $s7Mobile,
                'company_name' => 'Locked Hack Corp',
                'net_salary' => '99999',
                'assigned_to' => $s7OfficerId,
                'lead_stage_new' => 'DOC_PICKUP',
                'login_case_status' => 'DISBURSED',
            ]);
            assertTrue(($updLockedOff['error'] ?? false) === true && ($updLockedOff['success'] ?? false) === false, 'Officer blocked from editing ANY field on locked lead');

            $updLockedAdmin = $runEndpoint('modules/leads/lead_update.php', 1, 'POST', [
                'ajax' => '1',
                'lead_id' => $s7LeadId,
                'action' => 'save_lead',
                'customer_name' => 'S7 Unified Customer',
                'mobile' => $s7Mobile,
                'company_name' => 'Admin Edited Locked Corp',
                'net_salary' => '80000',
                'assigned_to' => $s7OfficerId,
                'lead_stage_new' => 'DOC_PICKUP',
                'login_case_status' => 'DISBURSED',
            ]);
            assertTrue(($updLockedAdmin['success'] ?? false) === true, 'Admin/Super Admin CAN edit fields on locked lead');
        }
    } finally {
        if ($s7OrigTrialRow) {
            $s7OrigTrialVal = $s7OrigTrialRow['trial_ends_at'] !== null ? ("'" . mysqli_real_escape_string($link, $s7OrigTrialRow['trial_ends_at']) . "'") : 'NULL';
            mysqli_query($link, "UPDATE super_admin_account SET trial_ends_at = {$s7OrigTrialVal} WHERE id = " . (int)$s7OrigTrialRow['id']);
        }
        if ($s7LeadId > 0) {
            mysqli_query($link, "DELETE FROM " . tn('TBL_LEAD_NOTES') . " WHERE lead_id = " . (int)$s7LeadId);
            mysqli_query($link, "DELETE FROM " . tn('TBL_LEADS') . " WHERE lead_id = " . (int)$s7LeadId);
        }
        if ($s7CustId > 0) {
            mysqli_query($link, "DELETE FROM " . tn('TBL_MAIN') . " WHERE ID = " . (int)$s7CustId);
        }
    }
}

echo "\n=== Section 8A: Leads Customizer Schema & Service ===\n";

$customizerServiceFile = __DIR__ . '/../modules/leads/lead_customizer_service.php';
assertTrue(file_exists($customizerServiceFile), 'lead_customizer_service.php exists');
if (file_exists($customizerServiceFile)) {
    require_once $customizerServiceFile;
}

if (function_exists('ensureLeadCustomizerSchema')) {
    ensureLeadCustomizerSchema($link);
}

$tblColsRes = mysqli_query($link, "SHOW TABLES LIKE 'lead_custom_columns'");
assertTrue($tblColsRes && mysqli_num_rows($tblColsRes) === 1, 'lead_custom_columns table exists');
$tblStagesRes = mysqli_query($link, "SHOW TABLES LIKE 'lead_pipeline_stages'");
assertTrue($tblStagesRes && mysqli_num_rows($tblStagesRes) === 1, 'lead_pipeline_stages table exists');
$tblDropRes = mysqli_query($link, "SHOW TABLES LIKE 'lead_dropdown_options'");
assertTrue($tblDropRes && mysqli_num_rows($tblDropRes) === 1, 'lead_dropdown_options table exists');

$leadsCustomJsonCol = mysqli_query($link, "SHOW COLUMNS FROM " . tn('TBL_LEADS') . " LIKE 'custom_fields_json'");
assertTrue($leadsCustomJsonCol && mysqli_num_rows($leadsCustomJsonCol) === 1, 'leads_table has custom_fields_json column');

$expectedSystemCols = [
    'login_date', 'customer_name', 'mobile', 'company_name', 'net_salary',
    'salary_account', 'loan_amount', 'loan_tenure', 'promo_code', 'tsa',
    'login_bank_name', 'status', 'login_mode', 'loan_type', 'loan_app_no',
    'login_location', 'bank_rm_name', 'bt_details', 'remarks', 'dsa_name', 'other_info'
];

if (function_exists('getLeadConfiguredColumns')) {
    $allCols = getLeadConfiguredColumns($link);
    $colKeys = array_column($allCols, 'column_key');
    assertSameValue(21, count(array_intersect($expectedSystemCols, $colKeys)), '21 system columns seeded in lead_custom_columns');
} else {
    assertTrue(false, 'getLeadConfiguredColumns() exists');
}

if (function_exists('getLeadConfiguredStages')) {
    $salesStages = getLeadConfiguredStages($link, 'sales');
    $loginStages = getLeadConfiguredStages($link, 'login');
    assertSameValue(4, count($salesStages), '4 sales stages seeded in lead_pipeline_stages');
    assertSameValue(9, count($loginStages), '9 login stages seeded in lead_pipeline_stages');
} else {
    assertTrue(false, 'getLeadConfiguredStages() exists');
}

if (function_exists('getLeadConfiguredDropdowns')) {
    $loanTypeRows = getLeadConfiguredDropdowns($link, 'loan_type');
    $loginModeRows = getLeadConfiguredDropdowns($link, 'login_mode');
    assertTrue(count($loanTypeRows) >= 10, 'default loan_type options seeded in lead_dropdown_options');
    assertTrue(count($loginModeRows) >= 4, 'default login_mode options seeded in lead_dropdown_options');
} else {
    assertTrue(false, 'getLeadConfiguredDropdowns() exists');
}

$createdCustomColId = 0;
$createdDropdownId = 0;

try {
    if (function_exists('saveLeadColumnConfig') && function_exists('deleteLeadCustomColumn')) {
        $addColRes = saveLeadColumnConfig($link, [
            'column_key' => 'cibil_score',
            'display_label' => 'CIBIL Score',
            'field_type' => 'number',
            'show_in_sheet' => 1,
            'show_in_form' => 1,
        ]);
        assertTrue(($addColRes['ok'] ?? false) === true, 'saveLeadColumnConfig adds custom column cibil_score');
        $createdCustomColId = (int)($addColRes['id'] ?? 0);

        $colsAfterAdd = getLeadConfiguredColumns($link);
        $colMap = [];
        foreach ($colsAfterAdd as $c) {
            $colMap[$c['column_key']] = $c;
        }
        assertTrue(isset($colMap['cibil_score']), 'getLeadConfiguredColumns includes cibil_score');
        assertSameValue('CIBIL Score', $colMap['cibil_score']['display_label'] ?? null, 'cibil_score display_label matches');

        $sysCol = $colMap['tsa'] ?? null;
        $sysColId = (int)($sysCol['id'] ?? 0);
        assertTrue($sysColId > 0, 'System column tsa has valid id');

        $updSysRes = saveLeadColumnConfig($link, [
            'id' => $sysColId,
            'display_label' => 'TSA Executive',
            'sort_order' => 99,
            'is_visible' => 0,
            'show_in_sheet' => 0,
        ]);
        assertTrue(($updSysRes['ok'] ?? false) === true, 'Renaming/reordering/hiding system column succeeds');

        $delSysRes = deleteLeadCustomColumn($link, $sysColId);
        assertTrue(($delSysRes['ok'] ?? true) === false, 'deleteLeadCustomColumn rejects deleting system column');

        $delCustomRes = deleteLeadCustomColumn($link, $createdCustomColId);
        assertTrue(($delCustomRes['ok'] ?? false) === true, 'deleteLeadCustomColumn deletes custom column');
        $createdCustomColId = 0;

        // Restore tsa system column defaults
        saveLeadColumnConfig($link, [
            'id' => $sysColId,
            'display_label' => 'TSA',
            'sort_order' => 10,
            'is_visible' => 1,
            'show_in_sheet' => 1,
        ]);
    } else {
        assertTrue(false, 'saveLeadColumnConfig() and deleteLeadCustomColumn() exist');
    }

    if (function_exists('saveLeadStageConfig') && function_exists('resetLeadCustomizerDefaults')) {
        $updSalesStage = saveLeadStageConfig($link, [
            'board' => 'sales',
            'stage_key' => 'DOC_PICKUP',
            'display_label' => 'Won / Docs Ready',
            'color_hex' => '#16A34A',
        ]);
        assertTrue(($updSalesStage['ok'] ?? false) === true, 'saveLeadStageConfig updates DOC_PICKUP');

        $salesMeta = leadSalesStageMeta();
        assertSameValue('Won / Docs Ready', $salesMeta['DOC_PICKUP']['label'] ?? null, 'leadSalesStageMeta reflects updated DOC_PICKUP label');
        assertSameValue('#16A34A', $salesMeta['DOC_PICKUP']['color_hex'] ?? null, 'leadSalesStageMeta reflects updated DOC_PICKUP color_hex');

        $configuredSales = getLeadConfiguredStages($link, 'sales');
        $docPickupRow = null;
        foreach ($configuredSales as $stRow) {
            if (($stRow['stage_key'] ?? '') === 'DOC_PICKUP') {
                $docPickupRow = $stRow;
                break;
            }
        }
        assertSameValue('Won / Docs Ready', $docPickupRow['display_label'] ?? null, 'getLeadConfiguredStages(sales) reflects updated DOC_PICKUP');

        $updLoginStage = saveLeadStageConfig($link, [
            'board' => 'login',
            'stage_key' => 'BANK_UNDERWRITING',
            'display_label' => 'Credit Review',
        ]);
        assertTrue(($updLoginStage['ok'] ?? false) === true, 'saveLeadStageConfig updates BANK_UNDERWRITING');

        $loginMeta = loginCaseStatusMeta();
        assertSameValue('Credit Review', $loginMeta['BANK_UNDERWRITING']['label'] ?? null, 'loginCaseStatusMeta reflects updated BANK_UNDERWRITING label');

        $resetRes = resetLeadCustomizerDefaults($link, 'stages');
        assertTrue(($resetRes['ok'] ?? false) === true, 'resetLeadCustomizerDefaults(stages) succeeds');

        $salesMetaAfterReset = leadSalesStageMeta();
        $loginMetaAfterReset = loginCaseStatusMeta();
        assertSameValue('Doc Pickup', $salesMetaAfterReset['DOC_PICKUP']['label'] ?? null, 'DOC_PICKUP label restored after reset');
        assertSameValue('Bank Underwriting', $loginMetaAfterReset['BANK_UNDERWRITING']['label'] ?? null, 'BANK_UNDERWRITING label restored after reset');
    } else {
        assertTrue(false, 'saveLeadStageConfig() and resetLeadCustomizerDefaults() exist');
    }

    if (function_exists('saveLeadDropdownOption') && function_exists('deleteLeadDropdownOption')) {
        $addDropRes = saveLeadDropdownOption($link, 'loan_type', 'Gold Loan');
        assertTrue(($addDropRes['ok'] ?? false) === true, 'saveLeadDropdownOption adds Gold Loan');
        $createdDropdownId = (int)($addDropRes['id'] ?? 0);

        assertTrue(in_array('Gold Loan', loanTypeOptions(), true), 'loanTypeOptions() includes Gold Loan from DB');
        assertTrue(in_array('EXPRESS', loginModeOptions(), true), 'loginModeOptions() includes EXPRESS from DB');

        if ($createdDropdownId > 0) {
            deleteLeadDropdownOption($link, $createdDropdownId);
            $createdDropdownId = 0;
        }
    } else {
        assertTrue(false, 'saveLeadDropdownOption() and deleteLeadDropdownOption() exist');
    }
} finally {
    if ($createdCustomColId > 0 && function_exists('deleteLeadCustomColumn')) {
        deleteLeadCustomColumn($link, $createdCustomColId);
    }
    if ($createdDropdownId > 0 && function_exists('deleteLeadDropdownOption')) {
        deleteLeadDropdownOption($link, $createdDropdownId);
    }
}

echo "\n=== Section 8B: Custom Columns, Stage Labels & Runtime Integration ===\n";

assertTrue(function_exists('extractSanitizedCustomFields'), 'extractSanitizedCustomFields() helper exists');

$s8bColIds = [];
$s8bLeadId = 0;
$s8bCustId = 0;
$s8bOrigTrialRes = mysqli_query($link, "SELECT id, trial_ends_at FROM super_admin_account LIMIT 1");
$s8bOrigTrialRow = $s8bOrigTrialRes ? mysqli_fetch_assoc($s8bOrigTrialRes) : null;

try {
    if ($s8bOrigTrialRow) {
        mysqli_query($link, "UPDATE super_admin_account SET trial_ends_at = DATE_ADD(NOW(), INTERVAL 1 DAY) WHERE id = " . (int)$s8bOrigTrialRow['id']);
    }

    // Create 3 custom columns:
    // 1. cibil_score_rt (all, required, show_in_sheet=1)
    // 2. bank_remark_rt (bank_login, show_in_sheet=1)
    // 3. admin_audit_rt (admin_only, show_in_sheet=0)
    $c1 = saveLeadColumnConfig($link, [
        'column_key' => 'cibil_score_rt',
        'display_label' => 'CIBIL Score RT',
        'field_type' => 'number',
        'show_in_sheet' => 1,
        'show_in_form' => 1,
        'is_required' => 1,
        'editable_group' => 'all',
    ]);
    assertTrue(($c1['ok'] ?? false) === true, 'Section 8B: create required custom column cibil_score_rt');
    if (!empty($c1['id'])) {
        $s8bColIds[] = (int)$c1['id'];
    }

    $c2 = saveLeadColumnConfig($link, [
        'column_key' => 'bank_remark_rt',
        'display_label' => 'Bank Remark RT',
        'field_type' => 'text',
        'show_in_sheet' => 1,
        'show_in_form' => 1,
        'is_required' => 0,
        'editable_group' => 'bank_login',
    ]);
    assertTrue(($c2['ok'] ?? false) === true, 'Section 8B: create bank_login custom column bank_remark_rt');
    if (!empty($c2['id'])) {
        $s8bColIds[] = (int)$c2['id'];
    }

    $c3 = saveLeadColumnConfig($link, [
        'column_key' => 'admin_audit_rt',
        'display_label' => 'Admin Audit RT',
        'field_type' => 'text',
        'show_in_sheet' => 0,
        'show_in_form' => 1,
        'is_required' => 0,
        'editable_group' => 'admin_only',
    ]);
    assertTrue(($c3['ok'] ?? false) === true, 'Section 8B: create admin_only custom column admin_audit_rt');
    if (!empty($c3['id'])) {
        $s8bColIds[] = (int)$c3['id'];
    }

    $officerRes8b = mysqli_query($link, "SELECT ID FROM " . tn('TBL_USERS') . " WHERE STATUS = 'Active' AND ROLE = 'Officer' LIMIT 1");
    $officerRow8b = $officerRes8b ? mysqli_fetch_assoc($officerRes8b) : null;
    $s8bOfficerId = $officerRow8b ? (int)$officerRow8b['ID'] : 4;
    $s8bMobile = '96666' . str_pad((string)random_int(10000, 99999), 5, '0', STR_PAD_LEFT);

    // 1. Required custom field enforcement in createLeadFromPayload
    $reqFailRes = createLeadFromPayload($link, [
        'customer_name' => 'S8B Missing Required',
        'mobile' => $s8bMobile,
        'assigned_to' => $s8bOfficerId,
        'custom_fields' => [],
    ], $s8bOfficerId, 'Officer');
    assertTrue(($reqFailRes['ok'] ?? true) === false, 'Section 8B: createLeadFromPayload rejects missing required custom field');

    // 2. Officer createLeadFromPayload persists allowed custom_fields and ignores bank_login / admin_only
    $create8bRes = createLeadFromPayload($link, [
        'customer_name' => 'S8B Custom Lead',
        'mobile' => $s8bMobile,
        'assigned_to' => $s8bOfficerId,
        'custom_fields' => [
            'cibil_score_rt' => '780',
            'bank_remark_rt' => 'Officer Hack Bank',
            'admin_audit_rt' => 'Officer Hack Admin',
        ],
    ], $s8bOfficerId, 'Officer');
    assertTrue(($create8bRes['ok'] ?? false) === true, 'Section 8B: createLeadFromPayload succeeds with required custom field');
    $s8bLeadId = (int)($create8bRes['lead_id'] ?? 0);

    if ($s8bLeadId > 0) {
        $st8b = mysqli_prepare($link, "SELECT cust_id, custom_fields_json FROM " . tn('TBL_LEADS') . " WHERE lead_id = ? LIMIT 1");
        mysqli_stmt_bind_param($st8b, 'i', $s8bLeadId);
        mysqli_stmt_execute($st8b);
        $r8b = mysqli_stmt_get_result($st8b)->fetch_assoc();
        mysqli_stmt_close($st8b);
        $s8bCustId = (int)($r8b['cust_id'] ?? 0);

        $decodedCreated = json_decode((string)($r8b['custom_fields_json'] ?? '{}'), true) ?: [];
        assertSameValue('780', $decodedCreated['cibil_score_rt'] ?? null, 'Section 8B: custom_fields_json persisted cibil_score_rt=780');
        assertSameValue('', (string)($decodedCreated['bank_remark_rt'] ?? ''), 'Section 8B: Officer cannot set bank_login custom field on create');
        assertSameValue('', (string)($decodedCreated['admin_audit_rt'] ?? ''), 'Section 8B: Officer cannot set admin_only custom field on create');

        // 3. Admin updates all custom fields via lead_update.php
        $updAdmin8b = $runEndpoint('modules/leads/lead_update.php', 1, 'POST', [
            'ajax' => '1',
            'lead_id' => $s8bLeadId,
            'action' => 'save_lead',
            'customer_name' => 'S8B Custom Lead',
            'mobile' => $s8bMobile,
            'assigned_to' => $s8bOfficerId,
            'lead_stage_new' => 'DOC_PICKUP',
            'custom_fields' => [
                'cibil_score_rt' => '790',
                'bank_remark_rt' => 'Verified by Bank',
                'admin_audit_rt' => 'Approved by Admin',
            ],
        ]);
        assertTrue(($updAdmin8b['success'] ?? false) === true, 'Section 8B: Admin lead_update.php succeeds with custom_fields');

        // 4. Officer updates cibil_score_rt via lead_update.php -> bank_remark_rt and admin_audit_rt must be preserved!
        $updOff8b = $runEndpoint('modules/leads/lead_update.php', $s8bOfficerId, 'POST', [
            'ajax' => '1',
            'lead_id' => $s8bLeadId,
            'action' => 'save_lead',
            'customer_name' => 'S8B Custom Lead',
            'mobile' => $s8bMobile,
            'assigned_to' => $s8bOfficerId,
            'lead_stage_new' => 'DOC_PICKUP',
            'custom_fields' => [
                'cibil_score_rt' => '805',
                'bank_remark_rt' => 'Officer Overwrite',
                'admin_audit_rt' => 'Officer Overwrite Admin',
            ],
        ]);
        assertTrue(($updOff8b['success'] ?? false) === true, 'Section 8B: Officer lead_update.php succeeds for allowed custom field');

        $st8b2 = mysqli_prepare($link, "SELECT custom_fields_json FROM " . tn('TBL_LEADS') . " WHERE lead_id = ? LIMIT 1");
        mysqli_stmt_bind_param($st8b2, 'i', $s8bLeadId);
        mysqli_stmt_execute($st8b2);
        $r8b2 = mysqli_stmt_get_result($st8b2)->fetch_assoc();
        mysqli_stmt_close($st8b2);
        $decodedAfterOff = json_decode((string)($r8b2['custom_fields_json'] ?? '{}'), true) ?: [];

        assertSameValue('805', $decodedAfterOff['cibil_score_rt'] ?? null, 'Section 8B: Officer updated cibil_score_rt=805');
        assertSameValue('Verified by Bank', $decodedAfterOff['bank_remark_rt'] ?? null, 'Section 8B: Officer preserved bank_remark_rt');
        assertSameValue('Approved by Admin', $decodedAfterOff['admin_audit_rt'] ?? null, 'Section 8B: Officer preserved admin_audit_rt');

        // 5. Customized stage label & color_hex in resolveLeadSheetStatusDisplay() and fetchLeadSheetDataset()
        saveLeadStageConfig($link, [
            'board' => 'sales',
            'stage_key' => 'DOC_PICKUP',
            'display_label' => 'Docs Collected RT',
            'color_hex' => '#10B981',
        ]);

        if (function_exists('resolveLeadSheetStatusDisplay') && function_exists('fetchLeadSheetDataset')) {
            $statusDisp = resolveLeadSheetStatusDisplay(['lead_stage_new' => 'DOC_PICKUP', 'login_case_status' => '']);
            assertSameValue('Docs Collected RT', $statusDisp['label'] ?? null, 'Section 8B: resolveLeadSheetStatusDisplay uses customized display_label');
            assertSameValue('#10B981', $statusDisp['color_hex'] ?? null, 'Section 8B: resolveLeadSheetStatusDisplay returns customized color_hex');

            $ds = fetchLeadSheetDataset($link, ['search' => $s8bMobile, 'length' => 10]);
            $foundRow = null;
            foreach ($ds['rows'] ?? [] as $dsRow) {
                if ((int)($dsRow['lead_id'] ?? 0) === $s8bLeadId) {
                    $foundRow = $dsRow;
                    break;
                }
            }
            assertTrue($foundRow !== null, 'Section 8B: fetchLeadSheetDataset finds lead');
            if ($foundRow) {
                assertSameValue('805', $foundRow['custom_cibil_score_rt'] ?? null, 'Section 8B: fetchLeadSheetDataset returns custom_cibil_score_rt');
                assertSameValue('Verified by Bank', $foundRow['custom_bank_remark_rt'] ?? null, 'Section 8B: fetchLeadSheetDataset returns custom_bank_remark_rt');
                assertSameValue('Docs Collected RT', $foundRow['status_label'] ?? null, 'Section 8B: fetchLeadSheetDataset row status_label uses customized stage label');
            }
        }
    }
} finally {
    if (function_exists('resetLeadCustomizerDefaults')) {
        resetLeadCustomizerDefaults($link, 'stages');
    }
    foreach ($s8bColIds as $cid) {
        if ($cid > 0 && function_exists('deleteLeadCustomColumn')) {
            deleteLeadCustomColumn($link, $cid);
        }
    }
    if ($s8bLeadId > 0) {
        mysqli_query($link, "DELETE FROM " . tn('TBL_LEAD_NOTES') . " WHERE lead_id = " . (int)$s8bLeadId);
        mysqli_query($link, "DELETE FROM " . tn('TBL_LEADS') . " WHERE lead_id = " . (int)$s8bLeadId);
    }
    if ($s8bCustId > 0) {
        mysqli_query($link, "DELETE FROM " . tn('TBL_MAIN') . " WHERE ID = " . (int)$s8bCustId);
    }
    if ($s8bOrigTrialRow) {
        $s8bOrigTrialVal = $s8bOrigTrialRow['trial_ends_at'] !== null ? ("'" . mysqli_real_escape_string($link, $s8bOrigTrialRow['trial_ends_at']) . "'") : 'NULL';
        mysqli_query($link, "UPDATE super_admin_account SET trial_ends_at = {$s8bOrigTrialVal} WHERE id = " . (int)$s8bOrigTrialRow['id']);
    }
}

echo "\n=== Section 9: Telecaller API Leads Two-Stage Workflow, Finality Lock & Custom Fields ===\n";

$runTelecallerApi = static function (string $method, string $path, int $userId, string $role, ?array $body = null, array $query = [], int $teamId = 0) use ($repoRoot): ?array {
    $bodyJson = $body !== null ? json_encode($body) : '';
    $queryJson = json_encode($query);
    $script = "define('API_SKIP_AUTO_AUTH', true); require '__ROOT__/php_scripts/api_auth.php'; \$GLOBALS['api_token_data'] = ['user_id' => __UID__, 'user_role' => '__ROLE__', 'user_team_id' => __TID__]; if ('__HAS_BODY__' === '1') { \$GLOBALS['mock_api_input'] = base64_decode('__BODY_B64__'); } \$_SERVER['REQUEST_URI'] = '/api/v1/telecaller__PATH__'; \$_SERVER['REQUEST_METHOD'] = '__METHOD__'; \$_GET = json_decode(base64_decode('__QUERY_B64__'), true) ?: []; include '__ROOT__/api/v1/telecaller/index.php';";
    $script = str_replace(
        ['__ROOT__', '__UID__', '__ROLE__', '__TID__', '__HAS_BODY__', '__BODY_B64__', '__PATH__', '__METHOD__', '__QUERY_B64__'],
        [$repoRoot, (string)$userId, addslashes($role), (string)$teamId, $body !== null ? '1' : '0', base64_encode($bodyJson), $path, $method, base64_encode($queryJson)],
        $script
    );
    $out = shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($script));
    return is_string($out) ? json_decode(trim($out), true) : null;
};

$s9Mobile = '95555' . str_pad((string)random_int(10000, 99999), 5, '0', STR_PAD_LEFT);
$s9Tag = 'S9ApiLead' . random_int(1000, 9999);
$s9LeadId = 0;
$s9CustId = 0;
$s9ColId = 0;
$s9OrigTrialRes = mysqli_query($link, "SELECT id, trial_ends_at FROM super_admin_account LIMIT 1");
$s9OrigTrialRow = $s9OrigTrialRes ? mysqli_fetch_assoc($s9OrigTrialRes) : null;

try {
    if ($s9OrigTrialRow) {
        mysqli_query($link, "UPDATE super_admin_account SET trial_ends_at = DATE_ADD(NOW(), INTERVAL 1 DAY) WHERE id = " . (int)$s9OrigTrialRow['id']);
    }

    $officerRes9 = mysqli_query($link, "SELECT ID, TEAM_ID FROM " . tn('TBL_USERS') . " WHERE STATUS = 'Active' AND ROLE = 'Officer' LIMIT 1");
    $officerRow9 = $officerRes9 ? mysqli_fetch_assoc($officerRes9) : null;
    $s9OfficerId = $officerRow9 ? (int)$officerRow9['ID'] : 4;
    $s9OfficerTeam = $officerRow9 ? (int)($officerRow9['TEAM_ID'] ?? 0) : 0;

    $colSave9 = saveLeadColumnConfig($link, [
        'column_key' => 'api_custom_note_s9',
        'display_label' => 'API Custom Note S9',
        'field_type' => 'text',
        'editable_group' => 'all',
        'show_in_form' => 1,
        'show_in_sheet' => 1,
        'is_active' => 1,
    ]);
    $s9ColId = (int)($colSave9['id'] ?? 0);

    // 1. POST /leads creates lead with lead_stage_new=NEW and custom_fields_json
    $postRes = $runTelecallerApi('POST', '/leads', $s9OfficerId, 'Officer', [
        'name' => $s9Tag,
        'mobile' => $s9Mobile,
        'company' => 'S9 API Corp',
        'package' => '500000',
        'other_info' => 'Initial API info',
        'other_info_2' => 'Secondary API info',
        'custom_fields' => [
            'api_custom_note_s9' => 'Initial custom val',
        ],
    ], [], $s9OfficerTeam);
    assertTrue(($postRes['success'] ?? false) === true, 'Section 9: POST /leads succeeds');
    $s9LeadId = (int)($postRes['data']['lead']['lead_id'] ?? 0);
    $s9CustId = (int)($postRes['data']['lead']['record_id'] ?? 0);
    assertTrue($s9LeadId > 0, 'Section 9: POST /leads returns lead_id');

    if ($s9LeadId > 0) {
        // 2. GET /leads & GET /leads/{id} include new two-stage, finality, custom_fields, and label fields
        $listRes = $runTelecallerApi('GET', '/leads', 1, 'Super Admin', null, ['scope' => 'all', 'search' => $s9Mobile]);
        assertTrue(($listRes['success'] ?? false) === true, 'Section 9: GET /leads succeeds');
        $listedLead = $listRes['data']['leads'][0] ?? null;
        assertTrue($listedLead !== null, 'Section 9: GET /leads finds created lead');
        if ($listedLead) {
            assertSameValue('NEW', $listedLead['lead_stage_new'] ?? null, 'Section 9: GET /leads includes lead_stage_new=NEW');
            assertTrue(array_key_exists('login_case_status', $listedLead), 'Section 9: GET /leads includes login_case_status key');
            assertSameValue(0, $listedLead['is_locked_final'] ?? null, 'Section 9: GET /leads includes is_locked_final=0');
            assertTrue(array_key_exists('rework_reason', $listedLead), 'Section 9: GET /leads includes rework_reason key');
            assertSameValue(0, $listedLead['rework_count'] ?? null, 'Section 9: GET /leads includes rework_count=0');
            assertSameValue('Secondary API info', $listedLead['other_info_2'] ?? null, 'Section 9: GET /leads includes other_info_2');
            assertSameValue('Initial custom val', $listedLead['custom_fields']['api_custom_note_s9'] ?? null, 'Section 9: GET /leads includes decoded custom_fields');
            assertSameValue('New', $listedLead['stage_label'] ?? null, 'Section 9: GET /leads includes stage_label from leadSalesStageMeta');
            assertTrue(array_key_exists('case_status_label', $listedLead), 'Section 9: GET /leads includes case_status_label key');
        }

        $getOneRes = $runTelecallerApi('GET', '/leads/' . $s9LeadId, 1, 'Super Admin', null, ['source' => 'LEADS']);
        assertTrue(($getOneRes['success'] ?? false) === true, 'Section 9: GET /leads/{id} succeeds');
        $oneLead = $getOneRes['data']['lead'] ?? [];
        assertSameValue('NEW', $oneLead['lead_stage_new'] ?? null, 'Section 9: GET /leads/{id} includes lead_stage_new=NEW');
        assertSameValue('Initial custom val', $oneLead['custom_fields']['api_custom_note_s9'] ?? null, 'Section 9: GET /leads/{id} includes decoded custom_fields');
        assertSameValue('New', $oneLead['stage_label'] ?? null, 'Section 9: GET /leads/{id} includes stage_label');

        // 3. PUT /leads/{id}/stage syncs lead_stage_new and lead_status_new
        $stageFollowup = $runTelecallerApi('PUT', '/leads/' . $s9LeadId . '/stage', 1, 'Supervisor', [
            'lead_stage_new' => 'FOLLOWUP',
            'remarks' => 'Moved to followup via API',
        ]);
        assertTrue(($stageFollowup['success'] ?? false) === true, 'Section 9: PUT /leads/{id}/stage FOLLOWUP succeeds');
        assertSameValue('FOLLOWUP', $stageFollowup['data']['lead_stage_new'] ?? null, 'Section 9: PUT /leads/{id}/stage returns lead_stage_new=FOLLOWUP');
        assertSameValue('FOLLOWUP', $stageFollowup['data']['lead_status_new'] ?? null, 'Section 9: PUT /leads/{id}/stage syncs lead_status_new=FOLLOWUP');

        // 4. POST /leads/{id}/push-login-queue transitions lead into LOGIN_QUEUE
        $pushRes = $runTelecallerApi('POST', '/leads/' . $s9LeadId . '/push-login-queue', $s9OfficerId, 'Officer', [
            'note' => 'Docs ready via API',
        ], [], $s9OfficerTeam);
        assertTrue(($pushRes['success'] ?? false) === true, 'Section 9: POST /leads/{id}/push-login-queue succeeds');
        assertSameValue('DOC_PICKUP', $pushRes['data']['lead_stage_new'] ?? null, 'Section 9: push-login-queue sets lead_stage_new=DOC_PICKUP');
        assertSameValue('LOGIN_QUEUE', $pushRes['data']['login_case_status'] ?? null, 'Section 9: push-login-queue sets login_case_status=LOGIN_QUEUE');

        // 5. POST /leads/{id}/rework requires rework_reason and transitions to REWORK
        $reworkFail = $runTelecallerApi('POST', '/leads/' . $s9LeadId . '/rework', 1, 'Back Office', [
            'rework_reason' => '',
        ]);
        assertTrue(($reworkFail['success'] ?? true) === false, 'Section 9: POST /leads/{id}/rework rejects empty rework_reason');

        $reworkOk = $runTelecallerApi('POST', '/leads/' . $s9LeadId . '/rework', 1, 'Back Office', [
            'rework_reason' => 'PAN copy blurry',
        ]);
        assertTrue(($reworkOk['success'] ?? false) === true, 'Section 9: POST /leads/{id}/rework succeeds with reason');
        assertSameValue('REWORK', $reworkOk['data']['login_case_status'] ?? null, 'Section 9: POST /leads/{id}/rework sets login_case_status=REWORK');

        // Re-push to LOGIN_QUEUE for further tests
        $rePush = $runTelecallerApi('POST', '/leads/' . $s9LeadId . '/push-login-queue', $s9OfficerId, 'Officer', null, [], $s9OfficerTeam);
        assertTrue(($rePush['success'] ?? false) === true, 'Section 9: re-push from REWORK to LOGIN_QUEUE succeeds');

        // 6. PUT /leads/{id} preserves Bank Login fields for Officer (!canEditBankLoginFields)
        $adminSetBank = $runTelecallerApi('PUT', '/leads/' . $s9LeadId, 1, 'Admin', [
            'login_bank_name' => 'HDFC Bank',
            'loan_app_no' => 'APP-S9-100',
            'login_mode' => 'ONLINE',
            'custom_fields' => ['api_custom_note_s9' => 'Admin custom val'],
        ], ['source' => 'LEADS']);
        assertTrue(($adminSetBank['success'] ?? false) === true, 'Section 9: Admin PUT /leads/{id} sets bank login fields');

        $officerUpd = $runTelecallerApi('PUT', '/leads/' . $s9LeadId, $s9OfficerId, 'Officer', [
            'company' => 'S9 Updated Corp',
            'login_bank_name' => 'HACKED BANK',
            'loan_app_no' => 'HACKED-APP',
            'custom_fields' => ['api_custom_note_s9' => 'Officer custom val'],
        ], ['source' => 'LEADS'], $s9OfficerTeam);
        assertTrue(($officerUpd['success'] ?? false) === true, 'Section 9: Officer PUT /leads/{id} succeeds for allowed fields');

        $stCheck9 = mysqli_prepare($link, "SELECT COMPANY_NAME, login_bank_name, loan_app_no, custom_fields_json FROM " . tn('TBL_LEADS') . " WHERE lead_id = ? LIMIT 1");
        mysqli_stmt_bind_param($stCheck9, 'i', $s9LeadId);
        mysqli_stmt_execute($stCheck9);
        $rowCheck9 = mysqli_stmt_get_result($stCheck9)->fetch_assoc();
        mysqli_stmt_close($stCheck9);
        assertSameValue('S9 Updated Corp', $rowCheck9['COMPANY_NAME'] ?? null, 'Section 9: Officer PUT /leads/{id} updated company');
        assertSameValue('HDFC Bank', $rowCheck9['login_bank_name'] ?? null, 'Section 9: Officer PUT /leads/{id} preserved login_bank_name');
        assertSameValue('APP-S9-100', $rowCheck9['loan_app_no'] ?? null, 'Section 9: Officer PUT /leads/{id} preserved loan_app_no');
        $decodedCf9 = json_decode((string)($rowCheck9['custom_fields_json'] ?? '{}'), true) ?: [];
        assertSameValue('Officer custom val', $decodedCf9['api_custom_note_s9'] ?? null, 'Section 9: Officer PUT /leads/{id} updated custom_fields');

        // 7. PUT /leads/{id}/stage to DISBURSED sets is_locked_final = 1, locked_at, locked_by
        $stageDisbursed = $runTelecallerApi('PUT', '/leads/' . $s9LeadId . '/stage', 1, 'Manager', [
            'login_case_status' => 'DISBURSED',
        ]);
        assertTrue(($stageDisbursed['success'] ?? false) === true, 'Section 9: PUT /leads/{id}/stage DISBURSED succeeds');
        assertSameValue(1, $stageDisbursed['data']['is_locked_final'] ?? null, 'Section 9: DISBURSED sets is_locked_final=1');

        $stLock9 = mysqli_prepare($link, "SELECT is_locked_final, locked_at, locked_by, login_case_status, lead_status_new FROM " . tn('TBL_LEADS') . " WHERE lead_id = ? LIMIT 1");
        mysqli_stmt_bind_param($stLock9, 'i', $s9LeadId);
        mysqli_stmt_execute($stLock9);
        $rowLock9 = mysqli_stmt_get_result($stLock9)->fetch_assoc();
        mysqli_stmt_close($stLock9);
        assertSameValue(1, (int)($rowLock9['is_locked_final'] ?? 0), 'Section 9: DB is_locked_final=1 after DISBURSED');
        assertTrue(!empty($rowLock9['locked_at']), 'Section 9: DB locked_at is set after DISBURSED');
        assertSameValue(1, (int)($rowLock9['locked_by'] ?? 0), 'Section 9: DB locked_by is set after DISBURSED');

        // 8. Non-Admin roles (Officer, Supervisor, Back Office, Manager) get 403 on locked lead
        foreach (['Officer', 'Supervisor', 'Back Office', 'Manager'] as $lockedRole) {
            $lockedUid = $lockedRole === 'Officer' ? $s9OfficerId : 1;
            $lockedStageRes = $runTelecallerApi('PUT', '/leads/' . $s9LeadId . '/stage', $lockedUid, $lockedRole, [
                'login_case_status' => 'SANCTIONED',
            ], [], $s9OfficerTeam);
            assertSameValue(403, $lockedStageRes['error']['code'] ?? null, "Section 9: PUT /leads/{id}/stage rejects {$lockedRole} with 403 on locked lead");

            $lockedPutRes = $runTelecallerApi('PUT', '/leads/' . $s9LeadId, $lockedUid, $lockedRole, [
                'company' => 'Locked Hack',
            ], ['source' => 'LEADS'], $s9OfficerTeam);
            assertSameValue(403, $lockedPutRes['error']['code'] ?? null, "Section 9: PUT /leads/{id} rejects {$lockedRole} with 403 on locked lead");
        }

        // 9. Admin / Super Admin CAN modify locked lead
        $adminUnlockStage = $runTelecallerApi('PUT', '/leads/' . $s9LeadId . '/stage', 1, 'Admin', [
            'login_case_status' => 'SANCTIONED',
        ]);
        assertTrue(($adminUnlockStage['success'] ?? false) === true, 'Section 9: Admin CAN change stage on locked lead');
        assertSameValue(0, $adminUnlockStage['data']['is_locked_final'] ?? null, 'Section 9: Moving from DISBURSED to SANCTIONED clears is_locked_final');
    }
} finally {
    if ($s9ColId > 0 && function_exists('deleteLeadCustomColumn')) {
        deleteLeadCustomColumn($link, $s9ColId);
    }
    if ($s9LeadId > 0) {
        mysqli_query($link, "DELETE FROM " . tn('TBL_LEAD_NOTES') . " WHERE lead_id = " . (int)$s9LeadId);
        mysqli_query($link, "DELETE FROM " . tn('TBL_LEAD_FOLLOWUPS') . " WHERE lead_id = " . (int)$s9LeadId);
        mysqli_query($link, "DELETE FROM " . tn('TBL_LEADS') . " WHERE lead_id = " . (int)$s9LeadId);
    }
    if ($s9CustId > 0) {
        mysqli_query($link, "DELETE FROM " . tn('TBL_MAIN') . " WHERE ID = " . (int)$s9CustId);
    }
    if ($s9OrigTrialRow) {
        $s9OrigTrialVal = $s9OrigTrialRow['trial_ends_at'] !== null ? ("'" . mysqli_real_escape_string($link, $s9OrigTrialRow['trial_ends_at']) . "'") : 'NULL';
        mysqli_query($link, "UPDATE super_admin_account SET trial_ends_at = {$s9OrigTrialVal} WHERE id = " . (int)$s9OrigTrialRow['id']);
    }
}

echo "\n=== Section 10: Telecaller API GET /leads/config Dynamic Customizer Payload ===\n";

$s10ColId = 0;
$s10OrigTrialRes = mysqli_query($link, "SELECT id, trial_ends_at FROM super_admin_account LIMIT 1");
$s10OrigTrialRow = $s10OrigTrialRes ? mysqli_fetch_assoc($s10OrigTrialRes) : null;

try {
    if ($s10OrigTrialRow) {
        mysqli_query($link, "UPDATE super_admin_account SET trial_ends_at = DATE_ADD(NOW(), INTERVAL 1 DAY) WHERE id = " . (int)$s10OrigTrialRow['id']);
    }

    // 1. Baseline GET /leads/config returns active sales_stages, login_stages, columns, and dropdowns
    $cfgRes = $runTelecallerApi('GET', '/leads/config', 1, 'Officer');
    assertTrue(($cfgRes['success'] ?? false) === true, 'Section 10: GET /leads/config succeeds');
    $cfgData = $cfgRes['data'] ?? [];
    assertTrue(is_array($cfgData['sales_stages'] ?? null) && count($cfgData['sales_stages']) === 4, 'Section 10: GET /leads/config returns 4 active sales_stages');
    assertTrue(is_array($cfgData['login_stages'] ?? null) && count($cfgData['login_stages']) === 9, 'Section 10: GET /leads/config returns 9 active login_stages');
    assertTrue(is_array($cfgData['columns'] ?? null) && count($cfgData['columns']) >= 21, 'Section 10: GET /leads/config returns active columns');
    assertTrue(is_array($cfgData['dropdowns']['loan_type'] ?? null) && count($cfgData['dropdowns']['loan_type']) > 0, 'Section 10: GET /leads/config returns dropdowns.loan_type');
    assertTrue(is_array($cfgData['dropdowns']['login_mode'] ?? null) && count($cfgData['dropdowns']['login_mode']) > 0, 'Section 10: GET /leads/config returns dropdowns.login_mode');

    // 2. Customized stage label & color via saveLeadStageConfig() are reflected immediately
    saveLeadStageConfig($link, [
        'board' => 'sales',
        'stage_key' => 'DOC_PICKUP',
        'display_label' => 'Docs Collected',
        'color_hex' => '#16A34A',
    ]);
    $cfgRes2 = $runTelecallerApi('GET', '/leads/config', 1, 'Officer');
    $docPickupStage = null;
    foreach ($cfgRes2['data']['sales_stages'] ?? [] as $st) {
        if (($st['stage_key'] ?? '') === 'DOC_PICKUP') {
            $docPickupStage = $st;
            break;
        }
    }
    assertTrue($docPickupStage !== null, 'Section 10: DOC_PICKUP stage present in sales_stages');
    assertSameValue('Docs Collected', $docPickupStage['display_label'] ?? null, 'Section 10: Customized stage display_label reflected immediately');
    assertSameValue('#16A34A', $docPickupStage['color_hex'] ?? null, 'Section 10: Customized stage color_hex reflected immediately');

    // 3. Custom column added via saveLeadColumnConfig() is included in columns
    $colSave10 = saveLeadColumnConfig($link, [
        'column_key' => 's10_config_col',
        'display_label' => 'S10 Config Col',
        'field_type' => 'text',
        'editable_group' => 'all',
        'show_in_form' => 1,
        'show_in_sheet' => 1,
        'is_visible' => 1,
    ]);
    $s10ColId = (int)($colSave10['id'] ?? 0);
    assertTrue($s10ColId > 0, 'Section 10: saveLeadColumnConfig creates s10_config_col');

    $cfgRes3 = $runTelecallerApi('GET', '/leads/config', 1, 'Officer');
    $foundCol10 = null;
    foreach ($cfgRes3['data']['columns'] ?? [] as $colItem) {
        if (($colItem['column_key'] ?? '') === 's10_config_col') {
            $foundCol10 = $colItem;
            break;
        }
    }
    assertTrue($foundCol10 !== null, 'Section 10: Custom column s10_config_col included in GET /leads/config columns');
    assertSameValue('S10 Config Col', $foundCol10['display_label'] ?? null, 'Section 10: Custom column display_label matches');
} finally {
    if (function_exists('resetLeadCustomizerDefaults')) {
        resetLeadCustomizerDefaults($link, 'stages');
    }
    if ($s10ColId > 0 && function_exists('deleteLeadCustomColumn')) {
        deleteLeadCustomColumn($link, $s10ColId);
    }
    if ($s10OrigTrialRow) {
        $s10OrigTrialVal = $s10OrigTrialRow['trial_ends_at'] !== null ? ("'" . mysqli_real_escape_string($link, $s10OrigTrialRow['trial_ends_at']) . "'") : 'NULL';
        mysqli_query($link, "UPDATE super_admin_account SET trial_ends_at = {$s10OrigTrialVal} WHERE id = " . (int)$s10OrigTrialRow['id']);
    }
}

echo "\n=== Section 11A: Lead Split RBAC Permissions & Mode Filtering ===\n";

$permMap11A = [];
$pRes11A = mysqli_query($link, "SELECT permission_key, category FROM " . tn('TBL_PERMISSIONS') . " WHERE permission_key IN ('view_sales_leads', 'view_login_sheet')");
if ($pRes11A) {
    while ($r = mysqli_fetch_assoc($pRes11A)) {
        $permMap11A[$r['permission_key']] = $r['category'];
    }
}
assertSameValue('Leads', $permMap11A['view_sales_leads'] ?? null, "Section 11A: permissions has view_sales_leads in category 'Leads'");
assertSameValue('Leads', $permMap11A['view_login_sheet'] ?? null, "Section 11A: permissions has view_login_sheet in category 'Leads'");

$rpMap11A = [];
$rpRes11A = mysqli_query($link, "SELECT role, permission_key, permission_value FROM " . tn('TBL_ROLE_PERMISSIONS') . " WHERE role IN ('Officer', 'Back Office', 'Supervisor', 'Manager') AND permission_key IN ('view_sales_leads', 'view_login_sheet')");
if ($rpRes11A) {
    while ($r = mysqli_fetch_assoc($rpRes11A)) {
        $rpMap11A[$r['role']][$r['permission_key']] = (int)$r['permission_value'];
    }
}
assertSameValue(1, $rpMap11A['Officer']['view_sales_leads'] ?? null, 'Section 11A: Officer view_sales_leads = 1');
assertSameValue(1, $rpMap11A['Officer']['view_login_sheet'] ?? null, 'Section 11A: Officer view_login_sheet = 1');
assertSameValue(0, $rpMap11A['Back Office']['view_sales_leads'] ?? null, 'Section 11A: Back Office view_sales_leads = 0');
assertSameValue(1, $rpMap11A['Back Office']['view_login_sheet'] ?? null, 'Section 11A: Back Office view_login_sheet = 1');
assertSameValue(1, $rpMap11A['Supervisor']['view_sales_leads'] ?? null, 'Section 11A: Supervisor view_sales_leads = 1');
assertSameValue(1, $rpMap11A['Supervisor']['view_login_sheet'] ?? null, 'Section 11A: Supervisor view_login_sheet = 1');
assertSameValue(1, $rpMap11A['Manager']['view_sales_leads'] ?? null, 'Section 11A: Manager view_sales_leads = 1');
assertSameValue(1, $rpMap11A['Manager']['view_login_sheet'] ?? null, 'Section 11A: Manager view_login_sheet = 1');

$s11LeadIds = [];
$s11CustIds = [];
$s11Tag = 'S11A_' . substr(md5((string)microtime(true)), 0, 8);

try {
    $createS11Lead = function (string $suffix, string $stage, ?string $caseStatus, string $legacyStatus) use ($link, $s11Tag, &$s11LeadIds, &$s11CustIds): int {
        $mobile = '97' . str_pad((string)random_int(10000000, 99999999), 8, '0', STR_PAD_LEFT);
        $name = $s11Tag . '_' . $suffix;
        $stmtM = mysqli_prepare($link, "INSERT INTO " . tn('TBL_MAIN') . " (MAINDATABASE_NAME, MAINDATABASE_MOBILE, MAINDATABASE_COMPANY) VALUES (?, ?, 'S11A Corp')");
        mysqli_stmt_bind_param($stmtM, 'ss', $name, $mobile);
        mysqli_stmt_execute($stmtM);
        $custId = (int)mysqli_insert_id($link);
        mysqli_stmt_close($stmtM);
        $s11CustIds[] = $custId;

        $stmtL = mysqli_prepare($link, "INSERT INTO " . tn('TBL_LEADS') . " (cust_id, NAME, MOBILE, COMPANY_NAME, assigned_to, lead_stage_new, login_case_status, lead_status_new) VALUES (?, ?, ?, 'S11A Corp', 1, ?, ?, ?)");
        mysqli_stmt_bind_param($stmtL, 'isssss', $custId, $name, $mobile, $stage, $caseStatus, $legacyStatus);
        mysqli_stmt_execute($stmtL);
        $leadId = (int)mysqli_insert_id($link);
        mysqli_stmt_close($stmtL);
        $s11LeadIds[] = $leadId;
        return $leadId;
    };

    $idS11New = $createS11Lead('New', 'NEW', null, 'LEAD');
    $idS11Followup = $createS11Lead('Followup', 'FOLLOWUP', null, 'FOLLOWUP');
    $idS11Doc = $createS11Lead('DocPickup', 'DOC_PICKUP', null, 'INTERNAL_UNDERWRITING');
    $idS11SalesRej = $createS11Lead('SalesRej', 'REJECT', null, 'REJECT');
    $idS11Rework = $createS11Lead('Rework', 'DOC_PICKUP', 'REWORK', 'INTERNAL_UNDERWRITING');
    $idS11Queue = $createS11Lead('Queue', 'DOC_PICKUP', 'LOGIN_QUEUE', 'INTERNAL_UNDERWRITING');
    $idS11Login = $createS11Lead('Login', 'DOC_PICKUP', 'LOGIN', 'LOGIN');
    $idS11Disb = $createS11Lead('Disb', 'DOC_PICKUP', 'DISBURSED', 'DISBURSED');
    $idS11LoginRej = $createS11Lead('LoginRej', 'DOC_PICKUP', 'REJECT', 'REJECT');

    $s11Script = "require '__ROOT__/php_scripts/config.php'; require '__ROOT__/php_scripts/hierarchy_engine.php'; define('USER_ID', 1); define('USER_ROLE', 'Super Admin'); function isSuperAdmin() { return true; } function isAdmin() { return false; } function isManager() { return false; } function isSupervisor() { return false; } function isOfficer() { return false; } function isBackOffice() { return false; } function can(\$k) { return true; } function getAccessibleUserIds(\$l) { return []; } require '__ROOT__/modules/leads/lead_common.php'; require '__ROOT__/modules/leads/lead_sheet_service.php'; \$salesAll = fetchLeadSheetDataset(\$link, ['mode' => 'sales', 'tab' => 'sales_all', 'search' => '__TAG__', 'range' => 'all', 'length' => -1]); \$salesNew = fetchLeadSheetDataset(\$link, ['mode' => 'sales', 'tab' => 'sales_new', 'search' => '__TAG__', 'range' => 'all', 'length' => -1]); \$salesFollowup = fetchLeadSheetDataset(\$link, ['mode' => 'sales', 'tab' => 'sales_followup', 'search' => '__TAG__', 'range' => 'all', 'length' => -1]); \$salesDoc = fetchLeadSheetDataset(\$link, ['mode' => 'sales', 'tab' => 'sales_doc_pickup', 'search' => '__TAG__', 'range' => 'all', 'length' => -1]); \$salesRew = fetchLeadSheetDataset(\$link, ['mode' => 'sales', 'tab' => 'rework', 'search' => '__TAG__', 'range' => 'all', 'length' => -1]); \$salesRej = fetchLeadSheetDataset(\$link, ['mode' => 'sales', 'tab' => 'sales_rejected', 'search' => '__TAG__', 'range' => 'all', 'length' => -1]); \$loginAll = fetchLeadSheetDataset(\$link, ['mode' => 'login', 'tab' => 'login_all', 'search' => '__TAG__', 'range' => 'all', 'length' => -1]); echo json_encode(['sales_all' => \$salesAll, 'sales_new' => \$salesNew, 'sales_followup' => \$salesFollowup, 'sales_doc' => \$salesDoc, 'sales_rew' => \$salesRew, 'sales_rej' => \$salesRej, 'login_all' => \$loginAll]);";
    $s11Script = str_replace(['__ROOT__', '__TAG__'], [$repoRoot, $s11Tag], $s11Script);
    $s11Out = shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($s11Script));
    $s11Data = is_string($s11Out) ? json_decode(trim($s11Out), true) : null;

    assertTrue(is_array($s11Data) && isset($s11Data['sales_all']['rows'], $s11Data['login_all']['rows']), 'Section 11A: fetchLeadSheetDataset returns valid sales and login mode payloads');
    if (is_array($s11Data)) {
        $extractIds11 = static fn (array $r): array => array_map(static fn ($row) => (int)$row['lead_id'], $r['rows'] ?? []);
        $salesIds = $extractIds11($s11Data['sales_all']);
        assertSameValue(5, count($salesIds), 'Section 11A: mode=sales tab=sales_all returns 5 leads (sales + rework)');
        assertTrue(in_array($idS11New, $salesIds, true), 'Section 11A: mode=sales includes NEW lead');
        assertTrue(in_array($idS11Rework, $salesIds, true), 'Section 11A: mode=sales includes REWORK lead');
        assertTrue(!in_array($idS11Queue, $salesIds, true), 'Section 11A: mode=sales excludes LOGIN_QUEUE lead');
        assertTrue(!in_array($idS11Login, $salesIds, true), 'Section 11A: mode=sales excludes LOGIN lead');
        assertTrue(!in_array($idS11Disb, $salesIds, true), 'Section 11A: mode=sales excludes DISBURSED lead');
        assertTrue(!in_array($idS11LoginRej, $salesIds, true), 'Section 11A: mode=sales excludes login REJECT lead');

        $salesCounts = $s11Data['sales_all']['tabCounts'] ?? [];
        assertSameValue(5, $salesCounts['sales_all'] ?? null, 'Section 11A: sales tabCounts.sales_all = 5');
        assertSameValue(1, $salesCounts['sales_new'] ?? null, 'Section 11A: sales tabCounts.sales_new = 1');
        assertSameValue(1, $salesCounts['sales_followup'] ?? null, 'Section 11A: sales tabCounts.sales_followup = 1');
        assertSameValue(1, $salesCounts['sales_doc_pickup'] ?? null, 'Section 11A: sales tabCounts.sales_doc_pickup = 1');
        assertSameValue(1, $salesCounts['rework'] ?? null, 'Section 11A: sales tabCounts.rework = 1');
        assertSameValue(1, $salesCounts['sales_rejected'] ?? null, 'Section 11A: sales tabCounts.sales_rejected = 1');

        assertSameValue([$idS11New], $extractIds11($s11Data['sales_new']), 'Section 11A: tab=sales_new returns only NEW lead');
        assertSameValue([$idS11Followup], $extractIds11($s11Data['sales_followup']), 'Section 11A: tab=sales_followup returns only FOLLOWUP lead');
        assertSameValue([$idS11Doc], $extractIds11($s11Data['sales_doc']), 'Section 11A: tab=sales_doc_pickup returns only DOC_PICKUP lead');
        assertSameValue([$idS11Rework], $extractIds11($s11Data['sales_rew']), 'Section 11A: mode=sales tab=rework returns only REWORK lead');
        assertSameValue([$idS11SalesRej], $extractIds11($s11Data['sales_rej']), 'Section 11A: tab=sales_rejected returns only sales REJECT lead');

        $loginIds = $extractIds11($s11Data['login_all']);
        assertSameValue(5, count($loginIds), 'Section 11A: mode=login tab=login_all returns 5 leads');
        assertTrue(!in_array($idS11New, $loginIds, true), 'Section 11A: mode=login excludes NEW sales lead');
        assertTrue(!in_array($idS11SalesRej, $loginIds, true), 'Section 11A: mode=login excludes sales REJECT lead');
        assertTrue(in_array($idS11Rework, $loginIds, true), 'Section 11A: mode=login includes REWORK lead');
        assertTrue(in_array($idS11Queue, $loginIds, true), 'Section 11A: mode=login includes LOGIN_QUEUE lead');
        assertTrue(in_array($idS11Login, $loginIds, true), 'Section 11A: mode=login includes LOGIN lead');
        assertTrue(in_array($idS11Disb, $loginIds, true), 'Section 11A: mode=login includes DISBURSED lead');
        assertTrue(in_array($idS11LoginRej, $loginIds, true), 'Section 11A: mode=login includes login REJECT lead');

        $loginCounts = $s11Data['login_all']['tabCounts'] ?? [];
        assertSameValue(5, $loginCounts['login_all'] ?? null, 'Section 11A: login tabCounts.login_all = 5');
        assertSameValue(1, $loginCounts['login_queue'] ?? null, 'Section 11A: login tabCounts.login_queue = 1');
        assertSameValue(1, $loginCounts['rework'] ?? null, 'Section 11A: login tabCounts.rework = 1');
        assertSameValue(1, $loginCounts['login_cases'] ?? null, 'Section 11A: login tabCounts.login_cases = 1');
        assertSameValue(1, $loginCounts['disbursed'] ?? null, 'Section 11A: login tabCounts.disbursed = 1');
        assertSameValue(1, $loginCounts['rejected'] ?? null, 'Section 11A: login tabCounts.rejected = 1');
    }
} finally {
    if (!empty($s11LeadIds)) {
        mysqli_query($link, "DELETE FROM " . tn('TBL_LEADS') . " WHERE lead_id IN (" . implode(',', array_map('intval', $s11LeadIds)) . ")");
    }
    if (!empty($s11CustIds)) {
        mysqli_query($link, "DELETE FROM " . tn('TBL_MAIN') . " WHERE ID IN (" . implode(',', array_map('intval', $s11CustIds)) . ")");
    }
}

echo "\n=== Section 11B: Unified Kanban Filters (lead_pipeline_ajax.php) ===\n";

$s11bLeadIds = [];
$s11bCustIds = [];
$s11bTag = 'S11B_' . substr(md5((string)microtime(true)), 0, 8);

try {
    $createS11bLead = function (string $suffix, string $stage, ?string $caseStatus, string $legacyStatus, string $bank, int $officerId, int $teamId, string $loanType) use ($link, $s11bTag, &$s11bLeadIds, &$s11bCustIds): int {
        $mobile = '96' . str_pad((string)random_int(10000000, 99999999), 8, '0', STR_PAD_LEFT);
        $name = $s11bTag . '_' . $suffix;
        $stmtM = mysqli_prepare($link, "INSERT INTO " . tn('TBL_MAIN') . " (MAINDATABASE_NAME, MAINDATABASE_MOBILE, MAINDATABASE_COMPANY) VALUES (?, ?, 'S11B Corp')");
        mysqli_stmt_bind_param($stmtM, 'ss', $name, $mobile);
        mysqli_stmt_execute($stmtM);
        $custId = (int)mysqli_insert_id($link);
        mysqli_stmt_close($stmtM);
        $s11bCustIds[] = $custId;

        $loginBank = $caseStatus !== null ? $bank : null;
        $salesBank = $caseStatus === null ? $bank : null;
        $stmtL = mysqli_prepare(
            $link,
            "INSERT INTO " . tn('TBL_LEADS') . " (cust_id, NAME, MOBILE, COMPANY_NAME, assigned_to, team_id, lead_stage_new, login_case_status, lead_status_new, bank_name, login_bank_name, loan_type) VALUES (?, ?, ?, 'S11B Corp', ?, ?, ?, ?, ?, ?, ?, ?)"
        );
        mysqli_stmt_bind_param($stmtL, 'issiissssss', $custId, $name, $mobile, $officerId, $teamId, $stage, $caseStatus, $legacyStatus, $salesBank, $loginBank, $loanType);
        mysqli_stmt_execute($stmtL);
        $leadId = (int)mysqli_insert_id($link);
        mysqli_stmt_close($stmtL);
        $s11bLeadIds[] = $leadId;
        return $leadId;
    };

    $uRows11b = [];
    $uRes11b = mysqli_query($link, "SELECT ID FROM " . tn('TBL_USERS') . " ORDER BY ID ASC LIMIT 2");
    while ($uRes11b && ($ur = mysqli_fetch_assoc($uRes11b))) {
        $uRows11b[] = (int)$ur['ID'];
    }
    $s11bOfficer1 = $uRows11b[0] ?? 1;
    $s11bOfficer2 = $uRows11b[1] ?? $s11bOfficer1;

    $createS11bLead('Alpha', 'NEW', null, 'LEAD', 'HDFC Bank', $s11bOfficer1, 99201, 'Personal Loan');
    $createS11bLead('Beta', 'FOLLOWUP', null, 'FOLLOWUP', 'ICICI Bank', $s11bOfficer2, 99202, 'Business Loan');
    $createS11bLead('Gamma', 'DOC_PICKUP', 'LOGIN_QUEUE', 'INTERNAL_UNDERWRITING', 'HDFC Bank', $s11bOfficer1, 99201, 'Personal Loan');
    $createS11bLead('Delta', 'DOC_PICKUP', 'LOGIN', 'LOGIN', 'Axis Bank', $s11bOfficer2, 99202, 'Home Loan');

    $salesAllCnt = $runEndpoint('modules/leads/php_scripts/lead_pipeline_ajax.php', 1, 'POST', [
        'action' => 'counts', 'board' => 'sales', 'range' => 'all', 'q' => $s11bTag,
    ]);
    assertSameValue(2, $salesAllCnt['total_all'] ?? null, 'Section 11B: board=sales counts with q filter returns total_all=2');
    assertSameValue(1, $salesAllCnt['counts']['NEW'] ?? null, 'Section 11B: board=sales counts with q filter returns NEW=1');
    assertSameValue(1, $salesAllCnt['counts']['FOLLOWUP'] ?? null, 'Section 11B: board=sales counts with q filter returns FOLLOWUP=1');

    $salesBankCnt = $runEndpoint('modules/leads/php_scripts/lead_pipeline_ajax.php', 1, 'POST', [
        'action' => 'counts', 'board' => 'sales', 'range' => 'all', 'q' => $s11bTag, 'bank' => 'HDFC Bank',
    ]);
    assertSameValue(1, $salesBankCnt['total_all'] ?? null, 'Section 11B: board=sales counts filters by bank');
    assertSameValue(1, $salesBankCnt['counts']['NEW'] ?? null, 'Section 11B: board=sales counts bank=HDFC Bank has NEW=1');

    $salesStatusCnt = $runEndpoint('modules/leads/php_scripts/lead_pipeline_ajax.php', 1, 'POST', [
        'action' => 'counts', 'board' => 'sales', 'range' => 'all', 'q' => $s11bTag, 'status' => 'FOLLOWUP',
    ]);
    assertSameValue(1, $salesStatusCnt['total_all'] ?? null, 'Section 11B: board=sales counts filters by status');

    $salesOfficerCnt = $runEndpoint('modules/leads/php_scripts/lead_pipeline_ajax.php', 1, 'POST', [
        'action' => 'counts', 'board' => 'sales', 'range' => 'all', 'q' => $s11bTag, 'officer_id' => $s11bOfficer2,
    ]);
    assertSameValue(1, $salesOfficerCnt['total_all'] ?? null, 'Section 11B: board=sales counts filters by officer_id');

    $salesTeamCnt = $runEndpoint('modules/leads/php_scripts/lead_pipeline_ajax.php', 1, 'POST', [
        'action' => 'counts', 'board' => 'sales', 'range' => 'all', 'q' => $s11bTag, 'team_id' => 99201,
    ]);
    assertSameValue(1, $salesTeamCnt['total_all'] ?? null, 'Section 11B: board=sales counts filters by team_id');

    $salesLoanCnt = $runEndpoint('modules/leads/php_scripts/lead_pipeline_ajax.php', 1, 'POST', [
        'action' => 'counts', 'board' => 'sales', 'range' => 'all', 'q' => $s11bTag, 'loan_type' => 'Business Loan',
    ]);
    assertSameValue(1, $salesLoanCnt['total_all'] ?? null, 'Section 11B: board=sales counts filters by loan_type');

    $salesColMatch = $runEndpoint('modules/leads/php_scripts/lead_pipeline_ajax.php', 1, 'POST', [
        'action' => 'load_column', 'board' => 'sales', 'stage' => 'NEW', 'range' => 'all', 'q' => $s11bTag, 'bank' => 'HDFC Bank',
    ]);
    assertSameValue(1, $salesColMatch['total'] ?? null, 'Section 11B: board=sales load_column filters by q and bank (match)');
    assertTrue(strpos((string)($salesColMatch['html'] ?? ''), $s11bTag . '_Alpha') !== false, 'Section 11B: board=sales load_column HTML contains Alpha');

    $salesColMiss = $runEndpoint('modules/leads/php_scripts/lead_pipeline_ajax.php', 1, 'POST', [
        'action' => 'load_column', 'board' => 'sales', 'stage' => 'NEW', 'range' => 'all', 'q' => $s11bTag, 'bank' => 'ICICI Bank',
    ]);
    assertSameValue(0, $salesColMiss['total'] ?? null, 'Section 11B: board=sales load_column filters by bank (non-matching returns 0)');

    $loginAllCnt = $runEndpoint('modules/leads/php_scripts/lead_pipeline_ajax.php', 1, 'POST', [
        'action' => 'counts', 'board' => 'login', 'range' => 'all', 'q' => $s11bTag,
    ]);
    assertSameValue(2, $loginAllCnt['total_all'] ?? null, 'Section 11B: board=login counts with q filter returns total_all=2');
    assertSameValue(1, $loginAllCnt['counts']['LOGIN_QUEUE'] ?? null, 'Section 11B: board=login counts with q filter returns LOGIN_QUEUE=1');
    assertSameValue(1, $loginAllCnt['counts']['LOGIN'] ?? null, 'Section 11B: board=login counts with q filter returns LOGIN=1');

    $loginBankCnt = $runEndpoint('modules/leads/php_scripts/lead_pipeline_ajax.php', 1, 'POST', [
        'action' => 'counts', 'board' => 'login', 'range' => 'all', 'q' => $s11bTag, 'bank' => 'Axis Bank',
    ]);
    assertSameValue(1, $loginBankCnt['total_all'] ?? null, 'Section 11B: board=login counts filters by bank');

    $loginStatusCnt = $runEndpoint('modules/leads/php_scripts/lead_pipeline_ajax.php', 1, 'POST', [
        'action' => 'counts', 'board' => 'login', 'range' => 'all', 'q' => $s11bTag, 'status' => 'LOGIN_QUEUE',
    ]);
    assertSameValue(1, $loginStatusCnt['total_all'] ?? null, 'Section 11B: board=login counts filters by status');

    $loginOfficerCnt = $runEndpoint('modules/leads/php_scripts/lead_pipeline_ajax.php', 1, 'POST', [
        'action' => 'counts', 'board' => 'login', 'range' => 'all', 'q' => $s11bTag, 'officer_id' => $s11bOfficer1,
    ]);
    assertSameValue(1, $loginOfficerCnt['total_all'] ?? null, 'Section 11B: board=login counts filters by officer_id');

    $loginTeamCnt = $runEndpoint('modules/leads/php_scripts/lead_pipeline_ajax.php', 1, 'POST', [
        'action' => 'counts', 'board' => 'login', 'range' => 'all', 'q' => $s11bTag, 'team_id' => 99202,
    ]);
    assertSameValue(1, $loginTeamCnt['total_all'] ?? null, 'Section 11B: board=login counts filters by team_id');

    $loginLoanCnt = $runEndpoint('modules/leads/php_scripts/lead_pipeline_ajax.php', 1, 'POST', [
        'action' => 'counts', 'board' => 'login', 'range' => 'all', 'q' => $s11bTag, 'loan_type' => 'Home Loan',
    ]);
    assertSameValue(1, $loginLoanCnt['total_all'] ?? null, 'Section 11B: board=login counts filters by loan_type');

    $loginColMatch = $runEndpoint('modules/leads/php_scripts/lead_pipeline_ajax.php', 1, 'POST', [
        'action' => 'load_column', 'board' => 'login', 'stage' => 'LOGIN', 'range' => 'all', 'q' => $s11bTag, 'loan_type' => 'Home Loan',
    ]);
    assertSameValue(1, $loginColMatch['total'] ?? null, 'Section 11B: board=login load_column filters by q and loan_type (match)');
    assertTrue(strpos((string)($loginColMatch['html'] ?? ''), $s11bTag . '_Delta') !== false, 'Section 11B: board=login load_column HTML contains Delta');

    $loginColMiss = $runEndpoint('modules/leads/php_scripts/lead_pipeline_ajax.php', 1, 'POST', [
        'action' => 'load_column', 'board' => 'login', 'stage' => 'LOGIN', 'range' => 'all', 'q' => $s11bTag, 'officer_id' => $s11bOfficer1,
    ]);
    assertSameValue(0, $loginColMiss['total'] ?? null, 'Section 11B: board=login load_column filters by officer_id (non-matching returns 0)');
} finally {
    if (!empty($s11bLeadIds)) {
        mysqli_query($link, "DELETE FROM " . tn('TBL_LEADS') . " WHERE lead_id IN (" . implode(',', array_map('intval', $s11bLeadIds)) . ")");
    }
    if (!empty($s11bCustIds)) {
        mysqli_query($link, "DELETE FROM " . tn('TBL_MAIN') . " WHERE ID IN (" . implode(',', array_map('intval', $s11bCustIds)) . ")");
    }
}

echo "\n=== Section 12: Multi-Select Filter Support (Sheet Service, Pipeline Query & AJAX) ===\n";

$s12LeadIds = [];
$s12CustIds = [];
$s12Tag = 'S12_' . substr(md5((string)microtime(true)), 0, 8);

try {
    $createS12Lead = function (string $suffix, string $stage, ?string $caseStatus, string $legacyStatus, string $bank, int $officerId, int $teamId, string $loanType) use ($link, $s12Tag, &$s12LeadIds, &$s12CustIds): int {
        $mobile = '95' . str_pad((string)random_int(10000000, 99999999), 8, '0', STR_PAD_LEFT);
        $name = $s12Tag . '_' . $suffix;
        $stmtM = mysqli_prepare($link, "INSERT INTO " . tn('TBL_MAIN') . " (MAINDATABASE_NAME, MAINDATABASE_MOBILE, MAINDATABASE_COMPANY) VALUES (?, ?, 'S12 Corp')");
        mysqli_stmt_bind_param($stmtM, 'ss', $name, $mobile);
        mysqli_stmt_execute($stmtM);
        $custId = (int)mysqli_insert_id($link);
        mysqli_stmt_close($stmtM);
        $s12CustIds[] = $custId;

        $loginBank = $caseStatus !== null ? $bank : null;
        $salesBank = $caseStatus === null ? $bank : null;
        $stmtL = mysqli_prepare(
            $link,
            "INSERT INTO " . tn('TBL_LEADS') . " (cust_id, NAME, MOBILE, COMPANY_NAME, assigned_to, team_id, lead_stage_new, login_case_status, lead_status_new, bank_name, login_bank_name, loan_type, created_at, updated_at) VALUES (?, ?, ?, 'S12 Corp', ?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())"
        );
        mysqli_stmt_bind_param($stmtL, 'issiissssss', $custId, $name, $mobile, $officerId, $teamId, $stage, $caseStatus, $legacyStatus, $salesBank, $loginBank, $loanType);
        mysqli_stmt_execute($stmtL);
        $leadId = (int)mysqli_insert_id($link);
        mysqli_stmt_close($stmtL);
        $s12LeadIds[] = $leadId;
        return $leadId;
    };

    $uRows12 = [];
    $uRes12 = mysqli_query($link, "SELECT ID FROM " . tn('TBL_USERS') . " ORDER BY ID ASC LIMIT 3");
    while ($uRes12 && ($ur = mysqli_fetch_assoc($uRes12))) {
        $uRows12[] = (int)$ur['ID'];
    }
    $s12U1 = $uRows12[0] ?? 1;
    $s12U2 = $uRows12[1] ?? ($s12U1 + 1);
    $s12U3 = $uRows12[2] ?? ($s12U2 + 1);

    $s12T1 = 99301;
    $s12T2 = 99302;
    $s12T3 = 99303;

    // Sales leads
    $idS12Sales1 = $createS12Lead('SalesNew', 'NEW', null, 'LEAD', 'HDFC', $s12U1, $s12T1, 'Personal Loan');
    $idS12Sales2 = $createS12Lead('SalesFollow', 'FOLLOWUP', null, 'FOLLOWUP', 'ICICI', $s12U2, $s12T2, 'Auto Loan');
    $idS12Sales3 = $createS12Lead('SalesDoc', 'DOC_PICKUP', null, 'INTERNAL_UNDERWRITING', 'Axis', $s12U3, $s12T3, 'Home Loan');

    // Login leads
    $idS12Login1 = $createS12Lead('LoginQueue', 'DOC_PICKUP', 'LOGIN_QUEUE', 'INTERNAL_UNDERWRITING', 'HDFC', $s12U1, $s12T1, 'Personal Loan');
    $idS12Login2 = $createS12Lead('LoginHold', 'DOC_PICKUP', 'HOLD', 'BANK_UNDERWRITING', 'ICICI', $s12U2, $s12T2, 'Auto Loan');
    $idS12Login3 = $createS12Lead('LoginDisb', 'DOC_PICKUP', 'DISBURSED', 'DISBURSED', 'SBI', $s12U3, $s12T3, 'Business Loan');

    $s12Script = <<<'PHP'
require '__ROOT__/php_scripts/config.php';
require '__ROOT__/php_scripts/hierarchy_engine.php';
define('USER_ID', 1);
define('USER_ROLE', 'Super Admin');
function isSuperAdmin() { return true; }
function isAdmin() { return false; }
function isManager() { return false; }
function isSupervisor() { return false; }
function isOfficer() { return false; }
function isBackOffice() { return false; }
function can($k) { return true; }
function getAccessibleUserIds($l) { return []; }
require '__ROOT__/modules/leads/lead_common.php';
require '__ROOT__/modules/leads/lead_sheet_service.php';

$tag = '__TAG__';
$u1 = __U1__;
$u2 = __U2__;
$t1 = __T1__;
$t2 = __T2__;

$idsOf = static fn (array $r): array => array_map(static fn ($row) => (int)$row['lead_id'], $r['rows'] ?? []);

$execPipeline = static function (mysqli $link, string $board, array $input): array {
    $fq = buildLeadPipelineFilterQuery($link, $board, $input);
    $sql = "SELECT l.lead_id {$fq['joins']} {$fq['where']} ORDER BY l.lead_id ASC";
    $stmt = mysqli_prepare($link, $sql);
    if (!$stmt) {
        return ['error' => mysqli_error($link), 'ids' => [], 'where' => $fq['where']];
    }
    if ($fq['types'] !== '' && !empty($fq['values'])) {
        mysqli_stmt_bind_param($stmt, $fq['types'], ...$fq['values']);
    }
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    $ids = [];
    while ($res && ($row = mysqli_fetch_assoc($res))) {
        $ids[] = (int)$row['lead_id'];
    }
    mysqli_stmt_close($stmt);
    return ['ids' => $ids, 'where' => $fq['where']];
};

$out = [
    'sheet_status_arr' => $idsOf(fetchLeadSheetDataset($link, ['mode' => 'all', 'tab' => 'all', 'search' => $tag, 'range' => 'all', 'length' => -1, 'status' => ['LOGIN_QUEUE', 'HOLD']])),
    'sheet_status_csv' => $idsOf(fetchLeadSheetDataset($link, ['mode' => 'all', 'tab' => 'all', 'search' => $tag, 'range' => 'all', 'length' => -1, 'status' => 'LOGIN_QUEUE, HOLD'])),
    'sheet_bank_arr' => $idsOf(fetchLeadSheetDataset($link, ['mode' => 'all', 'tab' => 'all', 'search' => $tag, 'range' => 'all', 'length' => -1, 'bank' => ['HDFC', 'ICICI']])),
    'sheet_officer_arr' => $idsOf(fetchLeadSheetDataset($link, ['mode' => 'all', 'tab' => 'all', 'search' => $tag, 'range' => 'all', 'length' => -1, 'officer_id' => [$u1, $u2]])),
    'sheet_team_arr' => $idsOf(fetchLeadSheetDataset($link, ['mode' => 'all', 'tab' => 'all', 'search' => $tag, 'range' => 'all', 'length' => -1, 'team_id' => [$t1, $t2]])),
    'sheet_loan_arr' => $idsOf(fetchLeadSheetDataset($link, ['mode' => 'all', 'tab' => 'all', 'search' => $tag, 'range' => 'all', 'length' => -1, 'loan_type' => ['Personal Loan', 'Auto Loan']])),

    'pipe_sales_status' => $execPipeline($link, 'sales', ['range' => 'all', 'q' => $tag, 'status' => ['NEW', 'FOLLOWUP']]),
    'pipe_sales_bank' => $execPipeline($link, 'sales', ['range' => 'all', 'q' => $tag, 'bank' => ['HDFC', 'ICICI']]),
    'pipe_sales_officer' => $execPipeline($link, 'sales', ['range' => 'all', 'q' => $tag, 'officer_id' => [$u1, $u2]]),
    'pipe_sales_team' => $execPipeline($link, 'sales', ['range' => 'all', 'q' => $tag, 'team_id' => [$t1, $t2]]),
    'pipe_sales_loan' => $execPipeline($link, 'sales', ['range' => 'all', 'q' => $tag, 'loan_type' => 'Personal Loan,Auto Loan']),

    'pipe_login_status' => $execPipeline($link, 'login', ['range' => 'all', 'q' => $tag, 'status' => ['LOGIN_QUEUE', 'HOLD']]),
    'pipe_login_bank' => $execPipeline($link, 'login', ['range' => 'all', 'q' => $tag, 'bank' => 'HDFC,ICICI']),
    'pipe_login_officer' => $execPipeline($link, 'login', ['range' => 'all', 'q' => $tag, 'officer_id' => [$u1, $u2]]),
    'pipe_login_team' => $execPipeline($link, 'login', ['range' => 'all', 'q' => $tag, 'team_id' => [$t1, $t2]]),
    'pipe_login_loan' => $execPipeline($link, 'login', ['range' => 'all', 'q' => $tag, 'loan_type' => ['Personal Loan', 'Auto Loan']]),
];

echo json_encode($out);
PHP;
    $s12Script = "<?php\n" . str_replace(
        ['__ROOT__', '__TAG__', '__U1__', '__U2__', '__T1__', '__T2__'],
        [$repoRoot, $s12Tag, (string)$s12U1, (string)$s12U2, (string)$s12T1, (string)$s12T2],
        $s12Script
    );
    $s12Tmp = tempnam(sys_get_temp_dir(), 's12_');
    file_put_contents($s12Tmp, $s12Script);
    $s12Out = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($s12Tmp));
    @unlink($s12Tmp);
    $s12Data = is_string($s12Out) ? json_decode(trim($s12Out), true) : null;

    assertTrue(is_array($s12Data), 'Section 12: multi-select subprocess returned valid JSON');
    if (is_array($s12Data)) {
        $sortIds = static function (array $ids): array {
            sort($ids);
            return array_values($ids);
        };

        assertSameValue(
            $sortIds([$idS12Login1, $idS12Login2]),
            $sortIds($s12Data['sheet_status_arr'] ?? []),
            'Section 12: fetchLeadSheetDataset status=[LOGIN_QUEUE, HOLD] returns matching leads'
        );
        assertSameValue(
            $sortIds([$idS12Login1, $idS12Login2]),
            $sortIds($s12Data['sheet_status_csv'] ?? []),
            'Section 12: fetchLeadSheetDataset status CSV returns matching leads'
        );
        assertSameValue(
            $sortIds([$idS12Sales1, $idS12Sales2, $idS12Login1, $idS12Login2]),
            $sortIds($s12Data['sheet_bank_arr'] ?? []),
            'Section 12: fetchLeadSheetDataset bank=[HDFC, ICICI] returns matching leads'
        );
        assertSameValue(
            $sortIds([$idS12Sales1, $idS12Sales2, $idS12Login1, $idS12Login2]),
            $sortIds($s12Data['sheet_officer_arr'] ?? []),
            'Section 12: fetchLeadSheetDataset officer_id=[u1, u2] returns matching leads'
        );
        assertSameValue(
            $sortIds([$idS12Sales1, $idS12Sales2, $idS12Login1, $idS12Login2]),
            $sortIds($s12Data['sheet_team_arr'] ?? []),
            'Section 12: fetchLeadSheetDataset team_id=[t1, t2] returns matching leads'
        );
        assertSameValue(
            $sortIds([$idS12Sales1, $idS12Sales2, $idS12Login1, $idS12Login2]),
            $sortIds($s12Data['sheet_loan_arr'] ?? []),
            'Section 12: fetchLeadSheetDataset loan_type=[Personal Loan, Auto Loan] returns matching leads'
        );

        assertSameValue(
            $sortIds([$idS12Sales1, $idS12Sales2]),
            $sortIds($s12Data['pipe_sales_status']['ids'] ?? []),
            'Section 12: buildLeadPipelineFilterQuery(sales) status IN matches NEW & FOLLOWUP'
        );
        assertTrue(strpos((string)($s12Data['pipe_sales_status']['where'] ?? ''), 'IN (') !== false, 'Section 12: pipeline sales status uses IN (...)');
        assertSameValue(
            $sortIds([$idS12Sales1, $idS12Sales2]),
            $sortIds($s12Data['pipe_sales_bank']['ids'] ?? []),
            'Section 12: buildLeadPipelineFilterQuery(sales) bank IN matches HDFC & ICICI'
        );
        assertSameValue(
            $sortIds([$idS12Sales1, $idS12Sales2]),
            $sortIds($s12Data['pipe_sales_officer']['ids'] ?? []),
            'Section 12: buildLeadPipelineFilterQuery(sales) officer_id IN matches u1 & u2'
        );
        assertSameValue(
            $sortIds([$idS12Sales1, $idS12Sales2]),
            $sortIds($s12Data['pipe_sales_team']['ids'] ?? []),
            'Section 12: buildLeadPipelineFilterQuery(sales) team_id IN matches t1 & t2'
        );
        assertSameValue(
            $sortIds([$idS12Sales1, $idS12Sales2]),
            $sortIds($s12Data['pipe_sales_loan']['ids'] ?? []),
            'Section 12: buildLeadPipelineFilterQuery(sales) loan_type CSV IN matches Personal Loan & Auto Loan'
        );

        assertSameValue(
            $sortIds([$idS12Login1, $idS12Login2]),
            $sortIds($s12Data['pipe_login_status']['ids'] ?? []),
            'Section 12: buildLeadPipelineFilterQuery(login) status IN matches LOGIN_QUEUE & HOLD'
        );
        assertSameValue(
            $sortIds([$idS12Login1, $idS12Login2]),
            $sortIds($s12Data['pipe_login_bank']['ids'] ?? []),
            'Section 12: buildLeadPipelineFilterQuery(login) bank CSV IN matches HDFC & ICICI'
        );
        assertSameValue(
            $sortIds([$idS12Login1, $idS12Login2]),
            $sortIds($s12Data['pipe_login_officer']['ids'] ?? []),
            'Section 12: buildLeadPipelineFilterQuery(login) officer_id IN matches u1 & u2'
        );
        assertSameValue(
            $sortIds([$idS12Login1, $idS12Login2]),
            $sortIds($s12Data['pipe_login_team']['ids'] ?? []),
            'Section 12: buildLeadPipelineFilterQuery(login) team_id IN matches t1 & t2'
        );
        assertSameValue(
            $sortIds([$idS12Login1, $idS12Login2]),
            $sortIds($s12Data['pipe_login_loan']['ids'] ?? []),
            'Section 12: buildLeadPipelineFilterQuery(login) loan_type IN matches Personal Loan & Auto Loan'
        );
    }

    // AJAX endpoints with multi-select array/CSV params
    $sheetAjaxRes = $runEndpoint('modules/leads/php_scripts/lead_sheet_data.php', 1, 'GET', [
        'mode' => 'login',
        'tab' => 'login_all',
        'search' => $s12Tag,
        'range' => 'all',
        'length' => -1,
        'status' => ['LOGIN_QUEUE', 'HOLD'],
        'bank' => ['HDFC', 'ICICI'],
    ]);
    $sheetAjaxIds = array_map(static fn ($r) => (int)$r['lead_id'], $sheetAjaxRes['data'] ?? []);
    sort($sheetAjaxIds);
    $expectedLoginIds = [$idS12Login1, $idS12Login2];
    sort($expectedLoginIds);
    assertSameValue($expectedLoginIds, $sheetAjaxIds, 'Section 12: lead_sheet_data.php accepts array status & bank params');

    $pipeAjaxRes = $runEndpoint('modules/leads/php_scripts/lead_pipeline_ajax.php', 1, 'POST', [
        'action' => 'counts',
        'board' => 'login',
        'range' => 'all',
        'q' => $s12Tag,
        'status' => ['LOGIN_QUEUE', 'HOLD'],
        'bank' => ['HDFC', 'ICICI'],
    ]);
    assertSameValue(2, $pipeAjaxRes['total_all'] ?? null, 'Section 12: lead_pipeline_ajax.php counts accepts array status & bank params');
} finally {
    if (!empty($s12LeadIds)) {
        mysqli_query($link, "DELETE FROM " . tn('TBL_LEADS') . " WHERE lead_id IN (" . implode(',', array_map('intval', $s12LeadIds)) . ")");
    }
    if (!empty($s12CustIds)) {
        mysqli_query($link, "DELETE FROM " . tn('TBL_MAIN') . " WHERE ID IN (" . implode(',', array_map('intval', $s12CustIds)) . ")");
    }
}

echo "\n=== Section 13: view_leads_reports RBAC, Reports Service & Full Excel Export ===\n";

// 13A: view_leads_reports RBAC
$perm13Res = $link->query("SELECT permission_key, category FROM " . tn('TBL_PERMISSIONS') . " WHERE permission_key = 'view_leads_reports' LIMIT 1");
$perm13Row = $perm13Res ? $perm13Res->fetch_assoc() : null;
assertTrue($perm13Row !== null, 'Section 13: view_leads_reports exists in TBL_PERMISSIONS');
assertSameValue('Leads', $perm13Row['category'] ?? null, 'Section 13: view_leads_reports category is Leads');

$rp13 = [];
$rp13Res = $link->query("SELECT role, permission_value FROM " . tn('TBL_ROLE_PERMISSIONS') . " WHERE permission_key = 'view_leads_reports'");
if ($rp13Res) {
    while ($r = $rp13Res->fetch_assoc()) {
        $rp13[$r['role']] = (int)$r['permission_value'];
    }
}
foreach (['Supervisor', 'Manager', 'Admin', 'Super Admin'] as $allowedRole) {
    assertSameValue(1, $rp13[$allowedRole] ?? null, "Section 13: view_leads_reports = 1 for {$allowedRole}");
}
foreach (['Officer', 'Back Office'] as $deniedRole) {
    assertSameValue(0, $rp13[$deniedRole] ?? null, "Section 13: view_leads_reports = 0 for {$deniedRole}");
}

// 13B: leads_reports_service.php & lead_sheet_export.php existence
$reportsServiceFile = __DIR__ . '/../modules/leads/leads_reports_service.php';
$exportEndpointFile = __DIR__ . '/../modules/leads/php_scripts/lead_sheet_export.php';
assertTrue(file_exists($reportsServiceFile), 'Section 13: leads_reports_service.php exists');
assertTrue(file_exists($exportEndpointFile), 'Section 13: lead_sheet_export.php exists');

if (file_exists($reportsServiceFile)) {
    require_once $reportsServiceFile;
}

$s13LeadIds = [];
$s13CustIds = [];
$s13UserIds = [];
$s13TeamIds = [];
$s13Tag = 'S13_' . substr(md5((string)microtime(true)), 0, 8);

try {
    // Create test Manager, Officer 1 (Team 1), Officer 2 (Team 2)
    $createS13User = function (string $suffix, string $role, ?int $teamId = null, ?int $managerId = null, ?int $adminId = null) use ($link, $s13Tag, &$s13UserIds): int {
        $uname = strtolower($s13Tag . '_' . $suffix);
        $name = $s13Tag . '_' . $suffix;
        $mobile = '91' . str_pad((string)random_int(10000000, 99999999), 8, '0', STR_PAD_LEFT);
        $hash = password_hash('Test@123', PASSWORD_DEFAULT);
        $stmt = $link->prepare("INSERT INTO " . tn('TBL_USERS') . " (NAME, MOBILE, LOGIN_ID, PASSWORD, ROLE, TEAM_ID, manager_id, admin_id, STATUS) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'Active')");
        $stmt->bind_param('sssssiii', $name, $mobile, $uname, $hash, $role, $teamId, $managerId, $adminId);
        $stmt->execute();
        $uid = (int)$link->insert_id;
        $stmt->close();
        $s13UserIds[] = $uid;
        return $uid;
    };

    $createS13Team = function (string $suffix, int $mgrId) use ($link, $s13Tag, &$s13TeamIds): int {
        $tname = $s13Tag . '_Team_' . $suffix;
        $stmt = $link->prepare("INSERT INTO " . tn('TBL_TEAMS') . " (TEAM_NAME, NAME, MANAGER_ID) VALUES (?, ?, ?)");
        $stmt->bind_param('ssi', $tname, $tname, $mgrId);
        $stmt->execute();
        $tid = (int)$link->insert_id;
        $stmt->close();
        $s13TeamIds[] = $tid;
        return $tid;
    };

    $mgr1 = $createS13User('Mgr1', 'Manager');
    $mgr2 = $createS13User('Mgr2', 'Manager');
    $team1 = $createS13Team('T1', $mgr1);
    $team2 = $createS13Team('T2', $mgr2);
    $off1 = $createS13User('Off1', 'Officer', $team1, $mgr1);
    $off2 = $createS13User('Off2', 'Officer', $team2, $mgr2);

    $createS13Lead = function (
        string $suffix,
        string $salesStage,
        ?string $caseStatus,
        string $legacyStatus,
        int $officerId,
        int $teamId,
        string $bank,
        string $loanType,
        string $location,
        string $dsa,
        string $amount,
        string $dateSql,
        int $reworkFlag = 0
    ) use ($link, $s13Tag, &$s13LeadIds, &$s13CustIds): int {
        $mobile = '94' . str_pad((string)random_int(10000000, 99999999), 8, '0', STR_PAD_LEFT);
        $name = $s13Tag . '_' . $suffix;
        $stmtM = $link->prepare("INSERT INTO " . tn('TBL_MAIN') . " (MAINDATABASE_NAME, MAINDATABASE_MOBILE, MAINDATABASE_COMPANY) VALUES (?, ?, 'S13 Corp')");
        $stmtM->bind_param('ss', $name, $mobile);
        $stmtM->execute();
        $custId = (int)$link->insert_id;
        $stmtM->close();
        $s13CustIds[] = $custId;

        $stmtL = $link->prepare(
            "INSERT INTO " . tn('TBL_LEADS') . " (cust_id, NAME, MOBILE, COMPANY_NAME, assigned_to, team_id, lead_stage_new, login_case_status, lead_status_new, bank_name, login_bank_name, loan_type, login_location, dsa_name, loan_amount, rework_flag, created_at, updated_at)
             VALUES (?, ?, ?, 'S13 Corp', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
        );
        $stmtL->bind_param(
            'issiisssssssssiss',
            $custId, $name, $mobile, $officerId, $teamId,
            $salesStage, $caseStatus, $legacyStatus,
            $bank, $bank, $loanType, $location, $dsa, $amount, $reworkFlag,
            $dateSql, $dateSql
        );
        $stmtL->execute();
        $leadId = (int)$link->insert_id;
        $stmtL->close();
        $s13LeadIds[] = $leadId;
        return $leadId;
    };

    $thisMonthDate = date('Y-m-d 10:00:00');
    $lastMonthDate = date('Y-m-15 10:00:00', strtotime('first day of last month'));

    // Current month leads (4 leads)
    $createS13Lead('CM_Disb1', 'DOC_PICKUP', 'DISBURSED', 'DISBURSED', $off1, $team1, 'HDFC', 'Personal Loan', 'Mumbai', 'DSA_Alpha', '500000', $thisMonthDate);
    $createS13Lead('CM_Sanc1', 'DOC_PICKUP', 'SANCTIONED', 'SANCTIONED', $off1, $team1, 'ICICI', 'Business Loan', 'Delhi', 'DSA_Beta', '300000', $thisMonthDate);
    $createS13Lead('CM_Rewk1', 'DOC_PICKUP', 'REWORK', 'INTERNAL_UNDERWRITING', $off2, $team2, 'HDFC', 'Personal Loan', 'Mumbai', 'DSA_Alpha', '200000', $thisMonthDate, 1);
    $createS13Lead('CM_Rej1', 'REJECT', 'REJECT', 'REJECT', $off2, $team2, 'SBI', 'Home Loan', 'Pune', 'DSA_Gamma', '100000', $thisMonthDate);

    // Last month leads (2 leads)
    $createS13Lead('LM_Disb1', 'DOC_PICKUP', 'DISBURSED', 'DISBURSED', $off1, $team1, 'HDFC', 'Personal Loan', 'Mumbai', 'DSA_Alpha', '250000', $lastMonthDate);
    $createS13Lead('LM_Login1', 'DOC_PICKUP', 'LOGIN', 'LOGIN', $off2, $team2, 'ICICI', 'Auto Loan', 'Delhi', 'DSA_Beta', '150000', $lastMonthDate);

    // 13C: fetchLeadsReportKpisAndGrowth
    assertTrue(function_exists('fetchLeadsReportKpisAndGrowth'), 'Section 13: fetchLeadsReportKpisAndGrowth() exists');
    if (function_exists('fetchLeadsReportKpisAndGrowth')) {
        $kpiRes = fetchLeadsReportKpisAndGrowth($link, ['range' => 'this_month', 'q' => $s13Tag]);
        assertSameValue(4, $kpiRes['current']['total'] ?? null, 'Section 13: KPI current.total === 4');
        assertSameValue(4, $kpiRes['current']['login'] ?? null, 'Section 13: KPI current.login === 4');
        assertSameValue(1, $kpiRes['current']['sanctioned'] ?? null, 'Section 13: KPI current.sanctioned === 1');
        assertSameValue(1, $kpiRes['current']['disbursed_count'] ?? null, 'Section 13: KPI current.disbursed_count === 1');
        assertSameValue(500000.0, (float)($kpiRes['current']['disbursed_volume'] ?? -1), 'Section 13: KPI current.disbursed_volume === 500000');
        assertSameValue(1, $kpiRes['current']['rejected_count'] ?? null, 'Section 13: KPI current.rejected_count === 1');
        assertSameValue(1, $kpiRes['current']['rework_count'] ?? null, 'Section 13: KPI current.rework_count === 1');

        assertSameValue(2, $kpiRes['previous']['total'] ?? null, 'Section 13: KPI previous.total === 2');
        assertSameValue(1, $kpiRes['previous']['disbursed_count'] ?? null, 'Section 13: KPI previous.disbursed_count === 1');
        assertSameValue(250000.0, (float)($kpiRes['previous']['disbursed_volume'] ?? -1), 'Section 13: KPI previous.disbursed_volume === 250000');

        assertSameValue(2, $kpiRes['growth']['total']['delta'] ?? null, 'Section 13: KPI growth.total.delta === 2');
        assertSameValue(100.0, (float)($kpiRes['growth']['total']['pct'] ?? -1), 'Section 13: KPI growth.total.pct === 100.0');
        assertSameValue(250000.0, (float)($kpiRes['growth']['disbursed_volume']['delta'] ?? -1), 'Section 13: KPI growth.disbursed_volume.delta === 250000');
        assertSameValue(100.0, (float)($kpiRes['growth']['disbursed_volume']['pct'] ?? -1), 'Section 13: KPI growth.disbursed_volume.pct === 100.0');
    }

    // 13D: fetchLeadsReportStageCards
    assertTrue(function_exists('fetchLeadsReportStageCards'), 'Section 13: fetchLeadsReportStageCards() exists');
    if (function_exists('fetchLeadsReportStageCards')) {
        $cards = fetchLeadsReportStageCards($link, ['range' => 'this_month', 'q' => $s13Tag]);
        assertTrue(is_array($cards) && count($cards) >= 9, 'Section 13: fetchLeadsReportStageCards returns configured stage cards');
        $disbCard = null;
        foreach ($cards as $c) {
            if (($c['board'] ?? '') === 'login' && ($c['stage_key'] ?? '') === 'DISBURSED') {
                $disbCard = $c;
                break;
            }
        }
        assertTrue($disbCard !== null, 'Section 13: Stage cards include login DISBURSED');
        if ($disbCard) {
            assertSameValue(1, $disbCard['count'] ?? null, 'Section 13: DISBURSED stage card count === 1');
            assertSameValue(25.0, (float)($disbCard['pct'] ?? -1), 'Section 13: DISBURSED stage card pct === 25.0');
            assertSameValue(500000.0, (float)($disbCard['amount'] ?? -1), 'Section 13: DISBURSED stage card amount === 500000');
        }
    }

    // 13E: fetchLeadsReportByDimension + hierarchy scoping
    assertTrue(function_exists('fetchLeadsReportByDimension'), 'Section 13: fetchLeadsReportByDimension() exists');
    if (function_exists('fetchLeadsReportByDimension')) {
        foreach (['user', 'role', 'team', 'manager'] as $dim) {
            $dimRows = fetchLeadsReportByDimension($link, $dim, ['range' => 'all', 'q' => $s13Tag]);
            assertTrue(is_array($dimRows) && count($dimRows) >= 1, "Section 13: fetchLeadsReportByDimension('{$dim}') returns rows");
        }

        // Subprocess check for Officer (sees only own) and Manager (sees branch)
        $s13ScopeScript = <<<'PHP'
require '__ROOT__/php_scripts/config.php';
require '__ROOT__/php_scripts/hierarchy_engine.php';
$uid = __UID__;
$role = '__ROLE__';
define('USER_ID', $uid);
define('USER_ROLE', $role);
function isSuperAdmin() { return false; }
function isAdmin() { return false; }
function isManager() { return USER_ROLE === 'Manager'; }
function isSupervisor() { return false; }
function isOfficer() { return USER_ROLE === 'Officer'; }
function isBackOffice() { return false; }
function can($k) { return true; }
function getAccessibleUserIds($l) { return getAuthorizedUserIds($l, USER_ID, USER_ROLE); }
require '__ROOT__/modules/leads/lead_common.php';
require '__ROOT__/modules/leads/leads_reports_service.php';
$rows = fetchLeadsReportByDimension($link, 'user', ['range' => 'all', 'q' => '__TAG__']);
echo json_encode(['count' => count($rows), 'keys' => array_column($rows, 'key')]);
PHP;
        $runScopeCheck = static function (int $uid, string $role) use ($s13ScopeScript, $repoRoot, $s13Tag): ?array {
            $code = str_replace(['__ROOT__', '__UID__', '__ROLE__', '__TAG__'], [$repoRoot, (string)$uid, $role, $s13Tag], $s13ScopeScript);
            $tmp = tempnam(sys_get_temp_dir(), 's13sc_');
            file_put_contents($tmp, "<?php\n" . $code);
            $out = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($tmp));
            @unlink($tmp);
            return is_string($out) ? json_decode(trim($out), true) : null;
        };

        $off1Scope = $runScopeCheck($off1, 'Officer');
        assertSameValue([$off1], array_map('intval', $off1Scope['keys'] ?? []), 'Section 13: Officer sees only own leads in dimension report');

        $mgr1Scope = $runScopeCheck($mgr1, 'Manager');
        assertSameValue([$off1], array_map('intval', $mgr1Scope['keys'] ?? []), 'Section 13: Manager sees only branch leads in dimension report');
    }

    // 13F: fetchLeadsReportPivot
    assertTrue(function_exists('fetchLeadsReportPivot'), 'Section 13: fetchLeadsReportPivot() exists');
    if (function_exists('fetchLeadsReportPivot')) {
        $expectedPivotCols = ['LOGIN_QUEUE', 'REWORK', 'LOGIN', 'HOLD', 'PENDING', 'BANK_UNDERWRITING', 'SANCTIONED', 'DISBURSED', 'REJECT'];
        foreach (['officer', 'team', 'manager', 'bank', 'loan_type', 'location', 'dsa'] as $axis) {
            $pivot = fetchLeadsReportPivot($link, $axis, ['range' => 'all', 'q' => $s13Tag]);
            assertSameValue($expectedPivotCols, $pivot['columns'] ?? null, "Section 13: Pivot('{$axis}') has expected stage columns");
            assertTrue(!empty($pivot['rows']), "Section 13: Pivot('{$axis}') returns non-empty rows");
            assertSameValue(6, $pivot['grand_total']['total']['count'] ?? null, "Section 13: Pivot('{$axis}') grand_total.total.count === 6");
            assertSameValue(1500000.0, (float)($pivot['grand_total']['total']['amount'] ?? -1), "Section 13: Pivot('{$axis}') grand_total.total.amount === 1500000");
        }
    }

    // 13G: fetchLeadSheetDataset length=-1 returns all matching rows
    $allExportDs = fetchLeadSheetDataset($link, [
        'mode' => 'all',
        'tab' => 'all',
        'search' => $s13Tag,
        'range' => 'all',
        'length' => -1,
    ]);
    assertSameValue(6, count($allExportDs['rows'] ?? []), 'Section 13: fetchLeadSheetDataset length=-1 returns all 6 matching rows');

    // 13H: lead_sheet_export.php streams .xls and .csv respecting hidden_cols and phone masking
    $runExport = static function (int $userId, array $getParams) use ($repoRoot): string {
        $getExport = var_export($getParams, true);
        $code = <<<PHP
<?php
require '{$repoRoot}/php_scripts/config.php';
\$_SESSION['loggedin'] = true;
\$_SESSION['id'] = {$userId};
\$_SESSION['LAST_ACTIVITY'] = time();
\$_SERVER['REQUEST_METHOD'] = 'GET';
\$_GET = {$getExport};
ob_start();
include '{$repoRoot}/modules/leads/php_scripts/lead_sheet_export.php';
return;
PHP;
        $tmp = tempnam(sys_get_temp_dir(), 's13exp_');
        file_put_contents($tmp, $code);
        $out = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($tmp));
        @unlink($tmp);
        return (string)$out;
    };

    $xlsOut = $runExport(1, [
        'mode' => 'all',
        'tab' => 'all',
        'search' => $s13Tag,
        'range' => 'all',
        'format' => 'xls',
        'hidden_cols' => 'net_salary,promo_code',
    ]);
    assertTrue(strpos($xlsOut, '<table') !== false, 'Section 13: lead_sheet_export.php outputs HTML table for .xls');
    assertTrue(strpos($xlsOut, $s13Tag . '_CM_Disb1') !== false, 'Section 13: lead_sheet_export.php .xls contains matching lead');
    assertTrue(strpos($xlsOut, 'Net Salary') === false, 'Section 13: lead_sheet_export.php respects hidden_cols');

    $csvOut = $runExport(1, [
        'mode' => 'all',
        'tab' => 'all',
        'search' => $s13Tag,
        'range' => 'all',
        'format' => 'csv',
    ]);
    assertTrue(strpos($csvOut, $s13Tag . '_LM_Login1') !== false, 'Section 13: lead_sheet_export.php .csv contains matching lead');
} finally {
    if (!empty($s13LeadIds)) {
        mysqli_query($link, "DELETE FROM " . tn('TBL_LEADS') . " WHERE lead_id IN (" . implode(',', array_map('intval', $s13LeadIds)) . ")");
    }
    if (!empty($s13CustIds)) {
        mysqli_query($link, "DELETE FROM " . tn('TBL_MAIN') . " WHERE ID IN (" . implode(',', array_map('intval', $s13CustIds)) . ")");
    }
    if (!empty($s13UserIds)) {
        mysqli_query($link, "DELETE FROM " . tn('TBL_USERS') . " WHERE ID IN (" . implode(',', array_map('intval', $s13UserIds)) . ")");
    }
    if (!empty($s13TeamIds)) {
        mysqli_query($link, "DELETE FROM " . tn('TBL_TEAMS') . " WHERE ID IN (" . implode(',', array_map('intval', $s13TeamIds)) . ")");
    }
}

echo "\nSummary: $passes passed, $failures failed\n";
exit($failures > 0 ? 1 : 0);
