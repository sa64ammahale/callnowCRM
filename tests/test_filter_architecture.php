<?php
declare(strict_types=1);

require_once __DIR__ . '/../php_scripts/config.php';
require_once __DIR__ . '/../php_scripts/filter_helpers.php';

function assertOk(bool $cond, string $msg): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$msg}\n");
        exit(1);
    }
    echo "PASS: {$msg}\n";
}

// 1. Layout Integrity & Visual Prioritization Checks
$pages = [
    'modules/leads/lead_sheet.php' => ['crm-filter-shell', 'crm-filter-date-col', 'crm-quick-options-box', 'crm-filters-box', 'crm-filter-2x2'],
    'modules/leads/leads_reports.php' => ['crm-filter-shell', 'crm-filter-date-col', 'crm-quick-options-box', 'crm-filters-box', 'crm-filter-2x2'],
    'modules/logs/call_history.php' => ['crm-filter-shell', 'crm-filter-date-col', 'crm-filters-box', 'crm-filter-2x2'],
    'modules/logs/manage_activity.php' => ['crm-filter-shell', 'crm-filter-date-col', 'crm-filters-box', 'crm-filter-2x2'],
    'modules/logs/Reports.php' => ['crm-filter-shell', 'crm-filter-date-col', 'crm-filters-box', 'crm-filter-2x2'],
    'modules/database/data_management_main.php' => ['crm-filter-shell', 'crm-filter-date-col', 'crm-filters-box', 'crm-filter-2x2'],
];

foreach ($pages as $relPath => $requiredClasses) {
    $src = file_get_contents(__DIR__ . '/../' . $relPath);
    assertOk($src !== false, "Readable: {$relPath}");
    foreach ($requiredClasses as $cls) {
        assertOk(str_contains($src, $cls), "{$relPath} contains .{$cls}");
    }
    $datePos = strpos($src, 'crm-filter-date-col');
    $gridPos = strpos($src, 'crm-filter-2x2');
    assertOk($datePos !== false && $gridPos !== false && $datePos < $gridPos, "{$relPath} places Date column before 2x2 grid");
}

// 2. CSS Grid Architecture Checks
$css = file_get_contents(__DIR__ . '/../assets/css/app-theme.css');
assertOk($css !== false && str_contains($css, '.crm-filter-shell') && str_contains($css, '.crm-filter-2x2'), 'app-theme.css defines 2-col shell and compact inline filter row');

// 3. Server-Side Filter State Persistence Checks (transaction rolled back)
mysqli_begin_transaction($link);
try {
    $testUserId = 999998;
    $pageKey = 'unit_test_filters_' . bin2hex(random_bytes(3));
    $defaults = ['range' => 'this_month', 'status' => '', 'bank' => []];

    // Simulate explicit GET submission -> persists to DB
    $_GET = ['range' => 'last30', 'status' => 'SANCTIONED', 'bank' => ['HDFC', 'ICICI']];
    $savedState = resolvePersistedGetFilters($link, $testUserId, $pageKey, ['range', 'status', 'bank'], $defaults);
    assertOk($savedState['range'] === 'last30' && $savedState['status'] === 'SANCTIONED', 'resolvePersistedGetFilters saves explicit GET filters');

    // Simulate page reload / re-login with empty $_GET -> restores from DB
    $_GET = [];
    $restoredState = resolvePersistedGetFilters($link, $testUserId, $pageKey, ['range', 'status', 'bank'], $defaults);
    assertOk(
        $restoredState['range'] === 'last30' && $restoredState['status'] === 'SANCTIONED' && $restoredState['bank'] === ['HDFC', 'ICICI'],
        'resolvePersistedGetFilters restores persisted filters on reload/re-login'
    );

    // Simulate user isolation: different user ID does not receive User A's filters
    $otherUserState = resolvePersistedGetFilters($link, $testUserId + 1, $pageKey, ['range', 'status', 'bank'], $defaults);
    assertOk($otherUserState['range'] === 'this_month' && $otherUserState['status'] === '', 'Filter persistence is strictly isolated per user_id');

    // Simulate ?reset_filters=1 -> clears DB row and returns defaults
    $_GET = ['reset_filters' => '1'];
    $resetState = resolvePersistedGetFilters($link, $testUserId, $pageKey, ['range', 'status', 'bank'], $defaults);
    assertOk($resetState['range'] === 'this_month' && $resetState['bank'] === [], 'reset_filters=1 clears saved filter state');

    echo "ALL FILTER ARCHITECTURE & PERSISTENCE TESTS PASSED!\n";
} finally {
    $_GET = [];
    mysqli_rollback($link);
}
