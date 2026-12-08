<?php
declare(strict_types=1);

require_once __DIR__ . '/../php_scripts/config.php';
require_once __DIR__ . '/../php_scripts/hierarchy_engine.php';

if (!defined('ROLE_SUPER_ADMIN')) define('ROLE_SUPER_ADMIN', 'Super Admin');
if (!defined('ROLE_ADMIN')) define('ROLE_ADMIN', 'Admin');
if (!defined('ROLE_MANAGER')) define('ROLE_MANAGER', 'Manager');
if (!defined('ROLE_SUPERVISOR')) define('ROLE_SUPERVISOR', 'Supervisor');
if (!defined('ROLE_OFFICER')) define('ROLE_OFFICER', 'Officer');
if (!defined('ROLE_BACK_OFFICE')) define('ROLE_BACK_OFFICE', 'Back Office');

// Simulate mutable session/context helpers for CLI testing
$GLOBALS['__test_actor'] = ['id' => 1, 'role' => 'Super Admin', 'team_id' => 0];
function isSuperAdmin(): bool { return ($GLOBALS['__test_actor']['role'] ?? '') === 'Super Admin' || (int)($GLOBALS['__test_actor']['id'] ?? 0) === 1; }
function isAdmin(): bool { return ($GLOBALS['__test_actor']['role'] ?? '') === 'Admin' || isSuperAdmin(); }
function isManager(): bool { return ($GLOBALS['__test_actor']['role'] ?? '') === 'Manager'; }
function isSupervisor(): bool { return ($GLOBALS['__test_actor']['role'] ?? '') === 'Supervisor'; }
function isOfficer(): bool { return ($GLOBALS['__test_actor']['role'] ?? '') === 'Officer'; }
function isBackOffice(): bool { return ($GLOBALS['__test_actor']['role'] ?? '') === 'Back Office'; }
function can(string $k): bool { return true; }
function getAccessibleUserIds(mysqli $link): array {
    if (isSuperAdmin()) return [];
    $a = $GLOBALS['__test_actor'];
    return getAuthorizedUserIds($link, (int)$a['id'], (string)$a['role'], $a['team_id'] ? (int)$a['team_id'] : null);
}

// Wrap lead_common functions under dynamic USER_* proxy by defining constants once?
// Since PHP constants cannot be redefined, we test hierarchy_engine + SQL scoping directly
// and test lead_common functions in isolated subprocesses or via getAuthorizedUserIds/getAuthorizedTeamIds.

function assertTrue(bool $cond, string $msg): void {
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$msg}\n");
        exit(1);
    }
    echo "PASS: {$msg}\n";
}

mysqli_begin_transaction($link);

try {
    $mkUser = static function (mysqli $link, string $name, string $role, ?int $teamId = null, ?int $supId = null, ?int $mgrId = null, ?int $admId = null): int {
        $login = 'test_' . bin2hex(random_bytes(4));
        $pass = password_hash('Test1234!', PASSWORD_BCRYPT);
        $stmt = $link->prepare("INSERT INTO " . tn('TBL_USERS') . " (NAME, LOGIN_ID, PASSWORD, ROLE, TEAM_ID, supervisor_id, manager_id, admin_id, STATUS) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'Active')");
        $stmt->bind_param('ssssiiii', $name, $login, $pass, $role, $teamId, $supId, $mgrId, $admId);
        $stmt->execute();
        $id = (int)$stmt->insert_id;
        $stmt->close();
        return $id;
    };

    $mkTeam = static function (mysqli $link, string $name, ?int $supId, ?int $mgrId, ?int $admId): int {
        $stmt = $link->prepare("INSERT INTO " . tn('TBL_TEAMS') . " (NAME, TEAM_NAME, SUPERVISOR_ID, MANAGER_ID, admin_id) VALUES (?, ?, ?, ?, ?)");
        $stmt->bind_param('ssiii', $name, $name, $supId, $mgrId, $admId);
        $stmt->execute();
        $id = (int)$stmt->insert_id;
        $stmt->close();
        return $id;
    };

    // Branch A (Admin A) & Branch B (Admin B / Yogesh)
    $adminA = $mkUser($link, 'Admin A', 'Admin');
    $adminB = $mkUser($link, 'Admin B', 'Admin');

    $mgrA = $mkUser($link, 'Manager A', 'Manager', null, null, null, $adminA);
    $mgrB = $mkUser($link, 'Yogesh Manager', 'Manager', null, null, null, $adminB);

    $teamA = $mkTeam($link, 'Shekar Team', null, $mgrA, $adminA);
    $teamB = $mkTeam($link, 'Yogesh Team', null, $mgrB, $adminB);

    $supA1 = $mkUser($link, 'Sup A1', 'Supervisor', $teamA, null, $mgrA, $adminA);
    $supA2 = $mkUser($link, 'Sup A2', 'Supervisor', $teamA, null, $mgrA, $adminA);
    $link->query("UPDATE " . tn('TBL_TEAMS') . " SET SUPERVISOR_ID = {$supA1} WHERE ID = {$teamA}");

    $offA1 = $mkUser($link, 'Shekar Auti', 'Officer', $teamA, $supA1, $mgrA, $adminA);
    $offA2 = $mkUser($link, 'Peer Officer A2', 'Officer', $teamA, $supA1, $mgrA, $adminA);
    $offB1 = $mkUser($link, 'Yogesh Officer', 'Officer', $teamB, null, $mgrB, $adminB);

    $boAssignedA = $mkUser($link, 'BO Branch A', 'Back Office', null, null, null, $adminA);
    $link->query("INSERT INTO " . tn('TBL_BACK_OFFICE_MANAGER_ACCESS') . " (back_office_user_id, manager_user_id) VALUES ({$boAssignedA}, {$mgrA})");
    $boUnassigned = $mkUser($link, 'BO Unassigned', 'Back Office', null, null, null, $adminA);

    // 1. Standard User (Officer) isolation: Shekar Auti sees ONLY self, NOT Peer Officer A2 or Yogesh Officer
    $offA1Users = getAuthorizedUserIds($link, $offA1, 'Officer', $teamA);
    assertTrue($offA1Users === [$offA1], 'Officer sees strictly self only');
    assertTrue(!in_array($offA2, $offA1Users, true), 'Officer cannot see peer officer in same team');
    assertTrue(!in_array($offB1, $offA1Users, true), 'Officer cannot see other branch officer');

    // 2. Supervisor isolation: Sup A1 sees self + officers, NOT peer Sup A2 or Branch B
    $supA1Users = getAuthorizedUserIds($link, $supA1, 'Supervisor', $teamA);
    assertTrue(in_array($offA1, $supA1Users, true) && in_array($offA2, $supA1Users, true), 'Supervisor sees own team officers');
    assertTrue(!in_array($supA2, $supA1Users, true), 'Supervisor cannot see peer supervisor');
    assertTrue(!in_array($offB1, $supA1Users, true), 'Supervisor cannot see Branch B officer');

    // 3. Admin isolation: Admin A sees Branch A teams/users, NOT Yogesh Team / Branch B
    $adminAUsers = getAuthorizedUserIds($link, $adminA, 'Admin');
    $adminATeams = getAuthorizedTeamIds($link, $adminA, 'Admin');
    assertTrue(in_array($offA1, $adminAUsers, true) && in_array($mgrA, $adminAUsers, true), 'Admin A sees Branch A users');
    assertTrue(!in_array($offB1, $adminAUsers, true) && !in_array($mgrB, $adminAUsers, true), 'Admin A cannot see Branch B users');
    assertTrue(in_array($teamA, $adminATeams, true) && !in_array($teamB, $adminATeams, true), 'Admin A sees only Branch A teams');

    // 4. Back Office isolation: BO Branch A sees only Mgr A branch; Unassigned BO sees nothing (1=0)
    $boAUsers = getAuthorizedUserIds($link, $boAssignedA, 'Back Office');
    $boATeams = getAuthorizedTeamIds($link, $boAssignedA, 'Back Office');
    assertTrue(in_array($offA1, $boAUsers, true) && !in_array($offB1, $boAUsers, true), 'Back Office sees only assigned manager branch users');
    assertTrue(in_array($teamA, $boATeams, true) && !in_array($teamB, $boATeams, true), 'Back Office sees only assigned manager branch teams');

    $boUnUsers = getAuthorizedUserIds($link, $boUnassigned, 'Back Office');
    assertTrue($boUnUsers === [], 'Unassigned Back Office has zero authorized users');
    $boUnLeadSql = getHierarchyLeadFilterSQL($link, $boUnassigned, 'Back Office', 'l');
    assertTrue($boUnLeadSql === '1 = 0', 'Unassigned Back Office gets 1 = 0 lead filter');

    echo "ALL DATA ISOLATION TESTS PASSED!\n";
} finally {
    mysqli_rollback($link);
}
