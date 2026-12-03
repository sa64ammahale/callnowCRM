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

echo "\nSummary: $passes passed, $failures failed\n";
exit($failures > 0 ? 1 : 0);
