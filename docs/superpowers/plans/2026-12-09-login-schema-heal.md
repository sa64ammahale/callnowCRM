# Login Schema Heal Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** On the first successful web or API login to a tenant, repair the 9 Dec 2026 `callnow_incredit` schema defects once, then skip the work on later logins.

**Architecture:** Add `ensureLoginSchemaHeal()` in a new file. It checks `app_settings.setting_key = 'login_schema_heal_20261209'`. When that value is not `1`, it runs idempotent DDL and two data repairs, then writes the marker. `index.php` and `api/v1/auth/index.php` call it only after the password is accepted. A failed statement is logged and the marker is not written, so the next login retries. New connections also turn on `STRICT_TRANS_TABLES` so MariaDB cannot silently truncate the next token.

**Tech Stack:** PHP 8.x procedural, MySQL/MariaDB via `mysqli`, existing `crmSchemaMarked()` / `crmMarkSchema()` in `php_scripts/config.php`, `app_settings.setting_key` unique.

## Global Constraints

- Prepared statements for every value that is not a fixed identifier. Table and index names in this heal are a hardcoded whitelist.
- Do not add comments.
- Do not change `php_scripts/config.php` database credentials, and do not create a MySQL account. A least-privilege database user is a manual server step, not tenant DDL.
- Do not re-issue API tokens. The missing hash characters cannot be recovered, and a new secret created during login has nobody to receive it.
- Do not add foreign keys on `call_logs`, `api_tokens`, `lead_batches`, or `lead_reservations`. Nine `call_logs.user_id` values have no `users` row, so `ALTER` would fail.
- Do not convert collations, and do not change the `UNIQUE` mobile columns or their `''` default.
- Do not drop the waterfall indexes (`idx_main_waterfall_p0`, `idx_main_waterfall_p2`, `idx_main_p0_alloc_v2`, `idx_main_p2_alloc_v2`, `idx_main_concurrency_batch`, `idx_main_last_dialed`, and the `idx_temp_*` allocation indexes).
- Do not rewrite dialer SQL in this plan. `CLEAN_MOBILE` already exists. Pointing queries at it is a separate change.
- Marker string is exactly `login_schema_heal_20261209`.
- A login still succeeds when the heal returns false. The function logs the MySQL error and leaves the marker unset.

## Out of scope

These stay manual, on purpose:

- Replace the `root` empty-password login in `php_scripts/config.php`.
- Restore the 137 truncated `api_tokens` rows. Deactivate them so they stop counting toward `max_api_tokens`. The phones need new tokens issued from API settings.
- Add `ON DELETE RESTRICT` foreign keys to call logs. Orphan user ids 9069, 9070, 9071, 9072, 9073, 9094, 9095, 9117, and 9120 would reject the constraint.

## File structure

- Create `php_scripts/login_schema_heal.php`. Owns `ensureLoginSchemaHeal(mysqli $link): bool`.
- Create `tests/test_login_schema_heal.php`. Runs the heal against the local tenant and checks the postconditions.
- Modify `index.php` after a successful password check, before `session_regenerate_id(true)`.
- Modify `api/v1/auth/index.php` inside `POST /login`, after the active-user and plan checks, before `apiIssueToken()`.
- Modify `php_scripts/tenant.php` inside `getTenantConnection()`, next to `SET time_zone`.
- Modify `php_scripts/config.php` in the `callnow_audit_*` connect branch, next to `SET time_zone`.
- Modify `project-context/CODEBASE_SUMMARY.md` with one short paragraph.

---

### Task 1: Login heal function

**Files:**
- Create: `php_scripts/login_schema_heal.php`
- Test: `tests/test_login_schema_heal.php`

**Interfaces:**
- Consumes: `crmSchemaMarked(mysqli $link, string $key): bool` and `crmMarkSchema(mysqli $link, string $key): void` from `php_scripts/config.php`. `tn(string $name): string`.
- Produces: `ensureLoginSchemaHeal(mysqli $link): bool`. Returns true when the marker is already set or when every statement succeeded and the marker was written. Returns false when a statement failed.

- [ ] **Step 1: Write the failing test**

Create `tests/test_login_schema_heal.php`:

```php
<?php
ini_set('display_errors', '1');
error_reporting(E_ALL);

require_once __DIR__ . '/../php_scripts/config.php';
require_once __DIR__ . '/../php_scripts/login_schema_heal.php';

function heal_fail(string $message): void {
    fwrite(STDERR, "FAIL: {$message}\n");
    exit(1);
}

$dbRes = $link->query('SELECT DATABASE() AS db');
$dbRow = $dbRes ? $dbRes->fetch_assoc() : null;
$dbName = (string)($dbRow['db'] ?? '');
if (!str_starts_with($dbName, 'callnow_')) {
    heal_fail('refusing to heal database ' . $dbName);
}

if (!ensureLoginSchemaHeal($link)) {
    heal_fail('ensureLoginSchemaHeal returned false: ' . $link->error);
}
if (!ensureLoginSchemaHeal($link)) {
    heal_fail('second call returned false');
}

$marker = $link->prepare("SELECT setting_value FROM " . tn('TBL_APP_SETTINGS') . " WHERE setting_key = 'login_schema_heal_20261209' LIMIT 1");
$marker->execute();
$markerRow = $marker->get_result()->fetch_assoc();
$marker->close();
if (!$markerRow || (string)$markerRow['setting_value'] !== '1') {
    heal_fail('marker was not saved');
}

$role = $link->query("SELECT u.ID, u.ROLE, u.role_id, r.id AS expected_id
    FROM " . tn('TBL_USERS') . " u
    JOIN " . tn('TBL_ROLES') . " r ON r.role_name = u.ROLE
    WHERE u.role_id IS NULL OR u.role_id <> r.id");
$roleBad = $role ? $role->fetch_all(MYSQLI_ASSOC) : [['error' => $link->error]];
if ($roleBad !== []) {
    heal_fail('role_id still disagrees: ' . json_encode($roleBad));
}

$tokenLen = $link->query("SELECT CHARACTER_MAXIMUM_LENGTH AS len FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'api_tokens' AND COLUMN_NAME = 'token'");
$tokenLenRow = $tokenLen ? $tokenLen->fetch_assoc() : null;
if ((int)($tokenLenRow['len'] ?? 0) < 128) {
    heal_fail('api_tokens.token is shorter than VARCHAR(128)');
}

$activeShort = $link->query("SELECT COUNT(*) AS n FROM api_tokens WHERE is_active = 1 AND token LIKE 'sha256:%' AND CHAR_LENGTH(token) <> 71");
$activeShortRow = $activeShort ? $activeShort->fetch_assoc() : null;
if ((int)($activeShortRow['n'] ?? 1) !== 0) {
    heal_fail('truncated api tokens are still active');
}

$mobileIdx = $link->query("SELECT COUNT(*) AS n FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'leads_table' AND COLUMN_NAME = 'MOBILE'");
$mobileIdxRow = $mobileIdx ? $mobileIdx->fetch_assoc() : null;
if ((int)($mobileIdxRow['n'] ?? 0) < 1) {
    heal_fail('leads_table.MOBILE has no index');
}

$fk = $link->query("SELECT DELETE_RULE FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'activity_log' AND CONSTRAINT_NAME = 'activity_log_ibfk_1'");
$fkRow = $fk ? $fk->fetch_assoc() : null;
if (!$fkRow || $fkRow['DELETE_RULE'] !== 'RESTRICT') {
    heal_fail('activity_log user foreign key is not ON DELETE RESTRICT');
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
$dupeStmt = $link->prepare('SELECT COUNT(*) AS n FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ?');
foreach ($dupes as [$table, $index]) {
    $dupeStmt->bind_param('ss', $table, $index);
    $dupeStmt->execute();
    $dupeRow = $dupeStmt->get_result()->fetch_assoc();
    if ((int)($dupeRow['n'] ?? 1) !== 0) {
        heal_fail("duplicate index still present: {$table}.{$index}");
    }
}
$dupeStmt->close();

echo "PASS login schema heal on {$dbName}\n";
```

- [ ] **Step 2: Run the test to verify it fails**

Run: `php tests/test_login_schema_heal.php`

Expected: PHP fatal error, `Failed opening required` for `php_scripts/login_schema_heal.php`, exit code not 0.

- [ ] **Step 3: Write the heal**

Create `php_scripts/login_schema_heal.php`:

```php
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
```

The table and index names in `$dupes` are the whitelist. They are interpolated only after that list is the source. `tn('TBL_USERS')` is safe for the foreign key because it returns the configured table name, which on this tenant is `users`.

- [ ] **Step 4: Run the test to verify it passes**

Run: `php tests/test_login_schema_heal.php`

Expected: `PASS login schema heal on callnow_incredit` and exit code 0.

Then run it a second time.

Expected: the same PASS line. The second call hits the marker and does not drop indexes again.

- [ ] **Step 5: Syntax check**

Run: `php -l php_scripts/login_schema_heal.php`

Expected: `No syntax errors detected`.

- [ ] **Step 6: Commit**

```powershell
git add php_scripts/login_schema_heal.php tests/test_login_schema_heal.php
git commit -m "fix: heal tenant schema once from a marked login migration"
```

---

### Task 2: Run the heal on successful login

**Files:**
- Modify: `index.php` (the success branch around the `password_verify` block, currently lines 72-94)
- Modify: `api/v1/auth/index.php` (POST `/login`, after the plan check, currently just before line 118)
- Test: `tests/test_login_schema_heal.php` (append a source check; the live login form is not driven here)

**Interfaces:**
- Consumes: `ensureLoginSchemaHeal(mysqli $link): bool`
- Produces: both login doors call that function on the tenant connection that just authenticated. A false return does not change `$ErrorMessage` and does not call `apiError()`.

- [ ] **Step 1: Extend the test**

Append this to `tests/test_login_schema_heal.php` before the final `echo`:

```php
$web = file_get_contents(__DIR__ . '/../index.php');
$api = file_get_contents(__DIR__ . '/../api/v1/auth/index.php');
if (!str_contains($web, 'ensureLoginSchemaHeal($link)')) {
    heal_fail('index.php does not call ensureLoginSchemaHeal');
}
if (!str_contains($api, 'ensureLoginSchemaHeal($link)')) {
    heal_fail('api login does not call ensureLoginSchemaHeal');
}
```

- [ ] **Step 2: Run the test to verify it fails**

Run: `php tests/test_login_schema_heal.php`

Expected: `FAIL: index.php does not call ensureLoginSchemaHeal` and exit code 1. The schema portion from Task 1 still passes before this new check.

- [ ] **Step 3: Call it from the web login**

In `index.php`, add the require next to the existing requires:

```php
require_once __DIR__ . '/php_scripts/login_schema_heal.php';
```

Inside `if ($ErrorMessage === '')`, before `clearWebRateLimit`, add:

```php
ensureLoginSchemaHeal($link);
```

Leave the redirect to `dashboard` as it is. Do not call the heal on the invalid-password or inactive-user branches.

- [ ] **Step 4: Call it from the API login**

In `api/v1/auth/index.php`, `config.php` is already loaded through `api_auth.php`. Add:

```php
require_once __DIR__ . '/../../../php_scripts/login_schema_heal.php';
```

after the existing requires.

After the plan-expired check and before `$userId = (int)$user['ID'];`, add:

```php
ensureLoginSchemaHeal($link);
```

`apiIssueToken()` then inserts the new 71-character digest into a `VARCHAR(128)` column.

- [ ] **Step 5: Run the test**

Run: `php tests/test_login_schema_heal.php`

Expected: `PASS login schema heal on callnow_incredit` and exit code 0.

Run: `php -l index.php` and `php -l api/v1/auth/index.php`

Expected: `No syntax errors detected` for both.

- [ ] **Step 6: Commit**

```powershell
git add index.php api/v1/auth/index.php tests/test_login_schema_heal.php
git commit -m "fix: run the login schema heal after a successful sign-in"
```

---

### Task 3: Stop silent truncation on new connections

**Files:**
- Modify: `php_scripts/tenant.php` in `getTenantConnection()`, immediately after `mysqli_set_charset($link, 'utf8mb4');` (about line 215)
- Modify: `php_scripts/config.php` in the `callnow_audit_*` branch, immediately after `mysqli_set_charset($link, 'utf8mb4');` (about line 63)
- Test: `tests/test_login_schema_heal.php`

**Interfaces:**
- Consumes: the open `mysqli` connection.
- Produces: `@@SESSION.sql_mode` contains `STRICT_TRANS_TABLES` for tenant connections and audit connections. Existing modes `NO_ZERO_IN_DATE`, `NO_ZERO_DATE`, and `NO_ENGINE_SUBSTITUTION` stay in the string.

- [ ] **Step 1: Extend the test**

Append before the final `echo`:

```php
$modeRes = $link->query('SELECT @@SESSION.sql_mode AS m');
$modeRow = $modeRes ? $modeRes->fetch_assoc() : null;
if (!str_contains((string)($modeRow['m'] ?? ''), 'STRICT_TRANS_TABLES')) {
    heal_fail('session sql_mode is missing STRICT_TRANS_TABLES');
}
$tenantSrc = file_get_contents(__DIR__ . '/../php_scripts/tenant.php');
if (!str_contains($tenantSrc, 'STRICT_TRANS_TABLES')) {
    heal_fail('getTenantConnection does not set STRICT_TRANS_TABLES');
}
```

This assertion fails on the current connection until Task 3 reconnects or sets the mode. The test file should set it only by including `config.php`, which calls `getTenantConnection()`. After the edit, a new PHP process picks up the mode. Do not put a `SET sql_mode` in the test itself.

- [ ] **Step 2: Run the test to verify it fails**

Run: `php tests/test_login_schema_heal.php`

Expected: `FAIL: session sql_mode is missing STRICT_TRANS_TABLES` until the connection code is updated. If this process was started after a partial edit, the source-file check is the failure instead.

- [ ] **Step 3: Set the session mode in both connect paths**

Add this function to `php_scripts/login_schema_heal.php` and call it from both connect sites. Keeping it in the heal file avoids a second copy of the string check.

```php
function crmEnableStrictMode(mysqli $link): void {
    $res = $link->query('SELECT @@SESSION.sql_mode AS m');
    $row = $res ? $res->fetch_assoc() : null;
    $mode = (string)($row['m'] ?? '');
    if (str_contains($mode, 'STRICT_TRANS_TABLES')) {
        return;
    }
    $next = $mode === '' ? 'STRICT_TRANS_TABLES' : $mode . ',STRICT_TRANS_TABLES';
    $stmt = $link->prepare('SET SESSION sql_mode = ?');
    if (!$stmt) {
        error_log('strict sql_mode prepare: ' . $link->error);
        return;
    }
    $stmt->bind_param('s', $next);
    if (!$stmt->execute()) {
        error_log('strict sql_mode: ' . $stmt->error);
    }
    $stmt->close();
}
```

If `prepare('SET SESSION sql_mode = ?')` returns false on MariaDB 10.4.32, replace the prepare block with a direct query. The value of `$next` is the server's own `sql_mode` plus the constant `STRICT_TRANS_TABLES`, not request input:

```php
$escaped = $link->real_escape_string($next);
if ($link->query("SET SESSION sql_mode = '{$escaped}'") === false) {
    error_log('strict sql_mode: ' . $link->error);
}
```

Use the prepare form first. Confirm it with the test below before switching to the fallback.

In `php_scripts/tenant.php`, `getTenantConnection()` already has `config.php` loaded before it is defined. After `mysqli_set_charset($link, 'utf8mb4');` add:

```php
if (function_exists('crmEnableStrictMode')) {
    crmEnableStrictMode($link);
}
```

`tenant.php` is required from `config.php` before `login_schema_heal.php` exists in the request. `index.php` loads `config.php` first, so the function will not exist yet on that first connect. Call `crmEnableStrictMode($link)` again at the start of `ensureLoginSchemaHeal()`, before any `ALTER` or `UPDATE`. That covers the login request even when the connection was opened earlier.

Also require the heal file from `config.php` after `crmMarkSchema()` is defined and before `getTenantConnection()` is used for the non-audit branch. The audit branch connects inside `config.php` before that include would run, so call `crmEnableStrictMode($link)` in the audit branch only after the require. Practical order in `config.php`, after the `crmMarkSchema` function block:

```php
require_once __DIR__ . '/login_schema_heal.php';
```

Guard that require with `if (!function_exists('ensureLoginSchemaHeal'))` so a double include is harmless. `login_schema_heal.php` itself `require_once`s `config.php`, and `config.php` is already inside its include, so `require_once` will not re-enter it.

Then, in the audit connect branch after `mysqli_set_charset`, call `crmEnableStrictMode($link)`.

In `getTenantConnection()`, the `function_exists` call is enough once `config.php` has included the heal file before `getTenantConnection()` runs. Read `config.php` around the `getTenantConnection()` call (the `else` near line 67) and place the `require_once` of `login_schema_heal.php` above that call.

- [ ] **Step 4: Run the test**

Run: `php tests/test_login_schema_heal.php`

Expected: `PASS login schema heal on callnow_incredit`.

Confirm the mode did not drop the old flags:

```powershell
& "C:\xampp\mysql\bin\mysql.exe" -u root callnow_incredit -e "SELECT @@sql_mode;"
```

The global mode may still omit `STRICT_TRANS_TABLES`. That is expected. The PHP test checks the session mode, which is the one the app uses.

Also confirm a too-long insert now errors. Use a transaction on a scratch statement that you roll back, against `app_settings.setting_key` which is `varchar(100)`:

Run from PHP, not as a permanent row:

```php
<?php
require_once __DIR__ . '/php_scripts/config.php';
$link->begin_transaction();
$long = str_repeat('a', 101);
$stmt = $link->prepare("INSERT INTO " . tn('TBL_APP_SETTINGS') . " (setting_key, setting_value) VALUES (?, '0')");
$stmt->bind_param('s', $long);
$failed = $stmt->execute() === false;
$link->rollback();
fwrite(STDOUT, $failed ? "PASS strict rejects 101-char key\n" : "FAIL strict allowed truncation\n");
```

Save that as a one-off only if you need it; do not add it to the repo. Expected: `PASS strict rejects 101-char key`. If the insert succeeds, the session mode was not applied and Task 3 is not done.

- [ ] **Step 5: Syntax check and commit**

Run: `php -l php_scripts/login_schema_heal.php`, `php -l php_scripts/tenant.php`, `php -l php_scripts/config.php`

Expected: `No syntax errors detected` for each.

```powershell
git add php_scripts/login_schema_heal.php php_scripts/tenant.php php_scripts/config.php tests/test_login_schema_heal.php
git commit -m "fix: enable strict SQL mode on tenant connections"
```

---

### Task 4: Record the heal in the project summary

**Files:**
- Modify: `project-context/CODEBASE_SUMMARY.md` at the top of the completed-work notes

**Interfaces:**
- Consumes: the marker name and the call sites from Tasks 1-3.
- Produces: a reader of the summary can see that login runs this heal once.

- [ ] **Step 1: Add this paragraph at the top of `project-context/CODEBASE_SUMMARY.md`**

```markdown
## Completed Fix (2026-12-09): Login schema heal
- `php_scripts/login_schema_heal.php`: `ensureLoginSchemaHeal()` runs once per tenant after a successful web or API login. Marker `login_schema_heal_20261209` in `app_settings`. Widens `api_tokens.token` to `VARCHAR(128)` when shorter, deactivates `sha256:` tokens whose stored length is not 71, backfills `users.role_id` from `roles.role_name`, adds `leads_table.idx_leads_mobile` when `MOBILE` is unindexed, switches `activity_log_ibfk_1` from `ON DELETE CASCADE` to `ON DELETE RESTRICT`, and drops duplicate indexes `main_database.idx_mobile`, `main_database.idx_user`, the same two on `main_database_archive`, `temporary_database.idx_cust_mobile`, `idx_temp_mobile`, `idx_dial_status`, `users.idx_login_id`, `api_tokens.idx_token`, `call_logs.idx_user_id`, and `leads_table.idx_assigned_to`.
- `crmEnableStrictMode()` sets `STRICT_TRANS_TABLES` on the session from `getTenantConnection()` and the audit connect path.
- Called from `index.php` and `api/v1/auth/index.php` only after the password is accepted. A failed statement is logged and the marker stays unset.
```

- [ ] **Step 2: Commit**

```powershell
git add project-context/CODEBASE_SUMMARY.md
git commit -m "docs: note the one-time login schema heal"
```

---

## Self-review

- Spec coverage: truncated tokens are deactivated, not rewritten. `role_id` is aligned to `ROLE`. The lead mobile index is added. The activity-log delete rule is restricted. Duplicate indexes are dropped. Strict mode is session-only. Root privileges, foreign keys on orphaned call logs, collations, unique-mobile defaults, waterfall indexes, and dialer SQL are explicitly left out.
- The marker is written only after `$ok` stays true. A second login reads the marker and returns.
- `ensureLoginSchemaHeal` and `crmEnableStrictMode` are named the same way in the test and in the call sites.
- Login failure paths do not call the heal.

## What the first login will change on this machine

Verified on `callnow_incredit` before this plan was written:

- 137 `api_tokens` rows are 64 characters and start with `sha256:`. One row is 71 characters. The short active rows become `is_active = 0`.
- User 1 has `ROLE = 'Super Admin'` and `role_id = 1` (Admin). `roles.id` 7 is Super Admin. The update sets `role_id` to 7. Nine other users have a `ROLE` and a NULL `role_id`; those get the matching `roles.id`.
- `leads_table.MOBILE` gains `idx_leads_mobile`. The 12 copies of `9999000051` stay. A unique index would fail.
- `activity_log_ibfk_1` becomes `ON DELETE RESTRICT`. Deleting a user who has activity rows will then fail until those rows are kept or removed on purpose.
- Duplicate indexes listed above are dropped. `uniq_mobile`, `idx_call_by`, `LOGIN_ID`, and `idx_logs_user_daily` remain.
