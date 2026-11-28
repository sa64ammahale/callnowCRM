<?php
if (session_status() !== PHP_SESSION_ACTIVE) { session_start(); }
require_once __DIR__ . '/config.php';

function ensureSuperAdminSchema(mysqli $link): void {
    static $done = false;
    if ($done) return;

    mysqli_query($link, "CREATE TABLE IF NOT EXISTS `super_admin_plans` (
        `id` INT(11) NOT NULL AUTO_INCREMENT,
        `plan_name` VARCHAR(100) NOT NULL,
        `plan_slug` VARCHAR(100) NOT NULL,
        `max_users` INT(11) NOT NULL DEFAULT 10,
        `max_api_tokens` INT(11) NOT NULL DEFAULT 5,
        `max_api_calls_per_minute` INT(11) NOT NULL DEFAULT 60,
        `max_api_calls_per_hour` INT(11) NOT NULL DEFAULT 1000,
        `max_db_records` INT(11) NOT NULL DEFAULT 50000,
        `max_storage_mb` INT(11) NOT NULL DEFAULT 500,
        `price_monthly` DECIMAL(10,2) DEFAULT NULL,
        `price_yearly` DECIMAL(10,2) DEFAULT NULL,
        `validity_days` INT(11) NOT NULL DEFAULT 30,
        `is_active` TINYINT(1) NOT NULL DEFAULT 1,
        `is_default` TINYINT(1) NOT NULL DEFAULT 0,
        `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
        `updated_at` DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (`id`),
        UNIQUE KEY `uniq_plan_slug` (`plan_slug`),
        KEY `idx_is_active` (`is_active`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");

    mysqli_query($link, "CREATE TABLE IF NOT EXISTS `super_admin_account` (
        `id` INT(11) NOT NULL AUTO_INCREMENT,
        `current_plan_id` INT(11) DEFAULT NULL,
        `company_name` VARCHAR(255) DEFAULT NULL,
        `billing_email` VARCHAR(255) DEFAULT NULL,
        `payment_status` ENUM('trial','active','overdue','cancelled') NOT NULL DEFAULT 'trial',
        `current_period_ends_at` DATETIME DEFAULT NULL,
        `trial_ends_at` DATETIME DEFAULT NULL,
        `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
        `updated_at` DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (`id`),
        KEY `idx_plan_id` (`current_plan_id`),
        KEY `idx_payment_status` (`payment_status`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");

    mysqli_query($link, "CREATE TABLE IF NOT EXISTS `super_admin_limit_logs` (
        `id` INT(11) NOT NULL AUTO_INCREMENT,
        `limit_type` ENUM('users','api_tokens','api_calls','storage','access') NOT NULL,
        `action` VARCHAR(100) NOT NULL,
        `requested_value` VARCHAR(255) DEFAULT NULL,
        `allowed_value` VARCHAR(255) DEFAULT NULL,
        `current_usage` VARCHAR(255) DEFAULT NULL,
        `user_id` INT(11) DEFAULT NULL,
        `ip_address` VARCHAR(45) DEFAULT NULL,
        `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (`id`),
        KEY `idx_limit_type` (`limit_type`),
        KEY `idx_user_id` (`user_id`),
        KEY `idx_created_at` (`created_at`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");

    $colRes = mysqli_query($link, "SHOW COLUMNS FROM `super_admin_plans` LIKE 'validity_days'");
    if ($colRes && mysqli_num_rows($colRes) === 0) {
        mysqli_query($link, "ALTER TABLE `super_admin_plans` ADD COLUMN `validity_days` INT(11) NOT NULL DEFAULT 30 AFTER `price_yearly`");
    }

    $done = true;
}

function seedManageSuperAdminPermission(mysqli $link): void {
    $perm = 'manage_super_admin';
    $label = 'Manage Super Admin Panel';
    $category = 'Administration';
    $description = 'Access the super admin panel for limits, plans, and payment settings';
    $is_system = 1;
    $stmt = mysqli_prepare($link, "INSERT IGNORE INTO " . tn('TBL_PERMISSIONS') . " (permission_key, label, category, description, is_system) VALUES (?, ?, ?, ?, ?)");
    mysqli_stmt_bind_param($stmt, 'ssssi', $perm, $label, $category, $description, $is_system);
    mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);
}

function getCurrentPlan(mysqli $link): ?array {
    ensureSuperAdminSchema($link);
    $res = mysqli_query($link, "SELECT p.* FROM `super_admin_plans` p JOIN `super_admin_account` a ON a.current_plan_id = p.id WHERE a.id = 1 LIMIT 1");
    if ($res && $row = mysqli_fetch_assoc($res)) return $row;
    return null;
}

function getDefaultPlan(mysqli $link): ?array {
    ensureSuperAdminSchema($link);
    $res = mysqli_query($link, "SELECT * FROM `super_admin_plans` WHERE is_default = 1 AND is_active = 1 LIMIT 1");
    if ($res && $row = mysqli_fetch_assoc($res)) return $row;
    return null;
}

function getActivePlans(mysqli $link): array {
    ensureSuperAdminSchema($link);
    $plans = [];
    $res = mysqli_query($link, "SELECT * FROM `super_admin_plans` WHERE is_active = 1 ORDER BY id");
    if ($res) while ($r = mysqli_fetch_assoc($res)) $plans[] = $r;
    return $plans;
}

function getEffectivePlan(mysqli $link): array {
    $plan = getCurrentPlan($link);
    if ($plan) return $plan;
    $plan = getDefaultPlan($link);
    if ($plan) return $plan;
    return [
        'id' => 0, 'plan_name' => 'Free', 'plan_slug' => 'free',
        'max_users' => 10, 'max_api_tokens' => 5,
        'max_api_calls_per_minute' => 60, 'max_api_calls_per_hour' => 1000,
        'max_db_records' => 50000, 'max_storage_mb' => 500
    ];
}

function countTotalUsers(mysqli $link): int {
    $res = mysqli_query($link, "SELECT COUNT(*) FROM `users`");
    return $res ? (int)mysqli_fetch_row($res)[0] : 0;
}

function countTotalDbRecords(mysqli $link): int {
    $tables = ['temporary_database', 'main_database', 'leads_table'];
    $total = 0;
    foreach ($tables as $t) {
        $res = @mysqli_query($link, "SELECT COUNT(*) FROM `$t`");
        if ($res) $total += (int)mysqli_fetch_row($res)[0];
    }
    return $total;
}

function estimateStorageMb(mysqli $link): float {
    $res = @mysqli_query($link, "SELECT SUM(data_length + index_length) / 1024 / 1024 AS mb FROM information_schema.TABLES WHERE table_schema = DATABASE() AND table_name IN ('temporary_database','main_database','leads_table','main_database_archive','lead_notes','lead_followups','lead_assignments')");
    if ($res && $row = mysqli_fetch_assoc($res)) return round((float)($row['mb'] ?? 0), 2);
    return 0.0;
}

function countActiveApiTokens(mysqli $link): int {
    $res = @mysqli_query($link, "SELECT COUNT(*) FROM `api_tokens` WHERE is_active = 1");
    return $res ? (int)mysqli_fetch_row($res)[0] : 0;
}

function logLimitViolation(mysqli $link, string $type, string $action, ?string $requested, ?string $allowed, ?string $usage, ?int $userId = null): void {
    $ip = $_SERVER['REMOTE_ADDR'] ?? null;
    $uid = $userId ?? (defined('USER_ID') ? USER_ID : 0);
    $stmt = mysqli_prepare($link, "INSERT INTO `super_admin_limit_logs` (limit_type, action, requested_value, allowed_value, current_usage, user_id, ip_address) VALUES (?, ?, ?, ?, ?, ?, ?)");
    mysqli_stmt_bind_param($stmt, "sssssis", $type, $action, $requested, $allowed, $usage, $uid, $ip);
    mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);
}

function checkUserLimit(mysqli $link, ?int $triggeredByUserId = null): ?string {
    $plan = getEffectivePlan($link);
    $maxUsers = (int)($plan['max_users'] ?? 10);
    $current = countTotalUsers($link);
    if ($current >= $maxUsers) {
        logLimitViolation($link, 'users', 'create_user', (string)($current + 1), (string)$maxUsers, (string)$current, $triggeredByUserId);
        return "User limit reached: maximum {$maxUsers} users allowed on your current plan ({$plan['plan_name']}). Current users: {$current}.";
    }
    return null;
}

function checkApiTokenLimit(mysqli $link, ?int $triggeredByUserId = null): ?string {
    $plan = getEffectivePlan($link);
    $maxTokens = (int)($plan['max_api_tokens'] ?? 5);
    $current = countActiveApiTokens($link);
    if ($current >= $maxTokens) {
        logLimitViolation($link, 'api_tokens', 'create_token', (string)($current + 1), (string)$maxTokens, (string)$current, $triggeredByUserId);
        return "API token limit reached: maximum {$maxTokens} active tokens allowed on your current plan ({$plan['plan_name']}). Current tokens: {$current}.";
    }
    return null;
}

function checkStorageLimit(mysqli $link, int $additionalRecords = 0, ?int $triggeredByUserId = null): ?string {
    $plan = getEffectivePlan($link);
    $maxRecords = (int)($plan['max_db_records'] ?? 50000);
    $current = countTotalDbRecords($link);
    if ($current + $additionalRecords > $maxRecords) {
        logLimitViolation($link, 'storage', 'upload_data', (string)($current + $additionalRecords), (string)$maxRecords, (string)$current, $triggeredByUserId);
        return "Storage limit exceeded: maximum {$maxRecords} database records allowed on your current plan ({$plan['plan_name']}). Current records: {$current}.";
    }
    $maxMb = (int)($plan['max_storage_mb'] ?? 500);
    $currentMb = estimateStorageMb($link);
    if ($currentMb >= $maxMb) {
        logLimitViolation($link, 'storage', 'upload_data', "{$currentMb}MB", "{$maxMb}MB", "{$currentMb}MB", $triggeredByUserId);
        return "Storage limit exceeded: maximum {$maxMb} MB allowed on your current plan ({$plan['plan_name']}). Current usage: " . round($currentMb, 1) . " MB.";
    }
    return null;
}

function getLimitUsageSummary(mysqli $link): array {
    $plan = getEffectivePlan($link);
    $totalUsers = countTotalUsers($link);
    $totalRecords = countTotalDbRecords($link);
    $storageMb = estimateStorageMb($link);
    $activeTokens = countActiveApiTokens($link);

    return [
        'plan' => $plan,
        'users' => [
            'current' => $totalUsers,
            'max' => (int)($plan['max_users'] ?? 10),
            'pct' => $plan['max_users'] > 0 ? min(100, round(($totalUsers / (int)($plan['max_users'] ?? 10)) * 100)) : 0,
        ],
        'api_tokens' => [
            'current' => $activeTokens,
            'max' => (int)($plan['max_api_tokens'] ?? 5),
            'pct' => $plan['max_api_tokens'] > 0 ? min(100, round(($activeTokens / (int)($plan['max_api_tokens'] ?? 5)) * 100)) : 0,
        ],
        'api_calls' => [
            'current' => 0,
            'max_per_min' => (int)($plan['max_api_calls_per_minute'] ?? 60),
            'max_per_hour' => (int)($plan['max_api_calls_per_hour'] ?? 1000),
            'pct' => 0,
        ],
        'storage_records' => [
            'current' => $totalRecords,
            'max' => (int)($plan['max_db_records'] ?? 50000),
            'pct' => $plan['max_db_records'] > 0 ? min(100, round(($totalRecords / (int)($plan['max_db_records'] ?? 50000)) * 100)) : 0,
        ],
        'storage_mb' => [
            'current' => $storageMb,
            'max' => (int)($plan['max_storage_mb'] ?? 500),
            'pct' => $plan['max_storage_mb'] > 0 ? min(100, round(($storageMb / (int)($plan['max_storage_mb'] ?? 500)) * 100)) : 0,
        ],
    ];
}

function seedDefaultPlan(mysqli $link): void {
    static $done = [];
    $key = spl_object_id($link);
    if (isset($done[$key])) return;
    $done[$key] = true;
    ensureSuperAdminSchema($link);
    $plans = [
        [1, 'Trial', 'trial', 10, 5, 60, 1000, 50000, 500, 0.00, 0.00, 30, 1, 1],
        [2, 'Starter', 'starter', 25, 10, 120, 3000, 150000, 1500, 3000.00, 36000.00, 30, 1, 0],
        [3, 'Growth', 'growth', 100, 30, 240, 8000, 500000, 5000, 6000.00, 72000.00, 30, 1, 0],
        [4, 'Business', 'business', 500, 100, 600, 20000, 2000000, 20000, 10000.00, 120000.00, 30, 1, 0],
    ];
    $stmt = mysqli_prepare(
        $link,
        "INSERT IGNORE INTO `super_admin_plans` (`id`, `plan_name`, `plan_slug`, `max_users`, `max_api_tokens`, `max_api_calls_per_minute`, `max_api_calls_per_hour`, `max_db_records`, `max_storage_mb`, `price_monthly`, `price_yearly`, `validity_days`, `is_active`, `is_default`) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
    );
    if ($stmt) {
        foreach ($plans as $p) {
            mysqli_stmt_bind_param(
                $stmt,
                'issiiiiiiddiii',
                $p[0], $p[1], $p[2], $p[3], $p[4], $p[5], $p[6], $p[7], $p[8], $p[9], $p[10], $p[11], $p[12], $p[13]
            );
            mysqli_stmt_execute($stmt);
        }
        mysqli_stmt_close($stmt);
    }

    $stmt2 = mysqli_prepare($link, "INSERT IGNORE INTO `super_admin_account` (`id`, `current_plan_id`, `company_name`, `payment_status`, `trial_ends_at`) VALUES (1, 1, 'CallNow', 'trial', DATE_ADD(NOW(), INTERVAL 30 DAY))");
    if ($stmt2) {
        mysqli_stmt_execute($stmt2);
        mysqli_stmt_close($stmt2);
    }
}

function getAccountPlanStatus(mysqli $link): array {
    ensureSuperAdminSchema($link);
    seedDefaultPlan($link);

    $row = null;
    $stmt = mysqli_prepare(
        $link,
        "SELECT a.payment_status, a.trial_ends_at, a.current_period_ends_at, p.plan_name, p.plan_slug, p.validity_days
         FROM `super_admin_account` a
         LEFT JOIN `super_admin_plans` p ON a.current_plan_id = p.id
         WHERE a.id = 1
         LIMIT 1"
    );
    if ($stmt) {
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        if ($res) {
            $row = mysqli_fetch_assoc($res) ?: null;
        }
        mysqli_stmt_close($stmt);
    }

    $paymentStatus = (string)($row['payment_status'] ?? 'trial');
    $planName = (string)($row['plan_name'] ?? 'Trial');
    $planSlug = (string)($row['plan_slug'] ?? 'trial');
    $validityDays = (int)($row['validity_days'] ?? 30);
    $rawExpiresAt = $paymentStatus === 'trial'
        ? ($row['trial_ends_at'] ?? null)
        : ($row['current_period_ends_at'] ?? null);
    $expiresAt = ($rawExpiresAt !== null && $rawExpiresAt !== '') ? (string)$rawExpiresAt : null;

    $now = time();
    $expiresTs = $expiresAt !== null ? strtotime($expiresAt) : false;
    $isDateExpired = ($expiresTs !== false && $expiresTs <= $now);
    $isStatusBlocked = ($paymentStatus === 'overdue' || $paymentStatus === 'cancelled');
    $isExpired = $isStatusBlocked || $isDateExpired;

    $daysRemaining = null;
    if ($expiresTs !== false) {
        $daysRemaining = $isExpired ? 0 : (int)ceil(($expiresTs - $now) / 86400);
    }

    $reason = 'active';
    $message = '';
    if ($paymentStatus === 'cancelled') {
        $reason = 'cancelled';
        $message = "Your organization's subscription plan ({$planName}) has been cancelled. Please contact your Super Administrator to renew.";
    } elseif ($paymentStatus === 'overdue') {
        $reason = 'overdue';
        $message = "Your organization's subscription plan ({$planName}) is overdue. Please contact your Super Administrator to renew.";
    } elseif ($isDateExpired) {
        $reason = 'expired';
        $message = "Your organization's subscription plan ({$planName}) has expired. Please contact your Super Administrator to renew.";
    }

    return [
        'is_expired' => $isExpired,
        'reason' => $reason,
        'message' => $message,
        'expires_at' => $expiresAt,
        'days_remaining' => $daysRemaining,
        'payment_status' => $paymentStatus,
        'plan_name' => $planName,
        'plan_slug' => $planSlug,
        'validity_days' => $validityDays,
    ];
}

function enforcePlanValidity(mysqli $link, string $actorRole, int $actorId, bool $isApi = false): void {
    if ($actorRole === 'Super Admin' || $actorId === 1) {
        return;
    }

    $status = getAccountPlanStatus($link);
    if (!$status['is_expired']) {
        return;
    }

    if ($isApi) {
        http_response_code(403);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode([
            'success' => false,
            'error' => $status['message'],
            'code' => 'PLAN_EXPIRED',
        ]);
        exit;
    }

    $_SESSION['loggedin'] = false;
    http_response_code(403);
    $escapedMessage = htmlspecialchars($status['message'], ENT_QUOTES, 'UTF-8');
    $loginUrl = htmlspecialchars(url('index'), ENT_QUOTES, 'UTF-8');
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0"><title>Subscription Plan Expired</title>';
    echo '<style>body{font-family:system-ui,-apple-system,Segoe UI,Roboto,sans-serif;background:#f8fafc;color:#0f172a;display:flex;align-items:center;justify-content:center;min-height:100vh;margin:0;padding:24px;}';
    echo '.card{max-width:480px;width:100%;background:#fff;border:1px solid #e2e8f0;border-radius:12px;padding:32px;box-shadow:0 4px 20px rgba(15,23,42,.06);text-align:center;}';
    echo 'h1{font-size:1.35rem;margin:0 0 12px;color:#b91c1c;}p{font-size:.95rem;line-height:1.5;color:#475569;margin:0 0 24px;}';
    echo 'a{display:inline-block;background:#0f172a;color:#fff;text-decoration:none;padding:10px 20px;border-radius:8px;font-size:.9rem;font-weight:500;}a:hover{background:#1e293b;}</style></head>';
    echo '<body><div class="card"><h1>Subscription Plan Expired</h1><p>' . $escapedMessage . '</p><a href="' . $loginUrl . '">Return to Login</a></div></body></html>';
    exit;
}

function seedDefaultSuperAdmin(mysqli $link): void {
    static $done = false;
    if ($done) return;

    $loginId = getenv('SUPER_ADMIN_EMAIL') ?: 'superadmin@callnow.local';
    $plainPassword = getenv('SUPER_ADMIN_PASSWORD') ?: 'Admin@CallNow2026!';
    $hashedPassword = password_hash($plainPassword, PASSWORD_DEFAULT);
    $name = 'Super Admin';

    $check = mysqli_prepare($link, "SELECT ID FROM " . tn('TBL_USERS') . " WHERE LOGIN_ID = ? LIMIT 1");
    mysqli_stmt_bind_param($check, 's', $loginId);
    mysqli_stmt_execute($check);
    mysqli_stmt_store_result($check);
    $exists = mysqli_stmt_num_rows($check) > 0;
    mysqli_stmt_close($check);

    $userId = 0;
    if (!$exists) {
        $stmt = mysqli_prepare($link, "INSERT INTO " . tn('TBL_USERS') . " (NAME, LOGIN_ID, PASSWORD, ROLE, STATUS, COMPANY, EMAIL) VALUES (?, ?, ?, 'Super Admin', 'Active', 'CallNow', ?)");
        mysqli_stmt_bind_param($stmt, 'ssss', $name, $loginId, $hashedPassword, $loginId);
        mysqli_stmt_execute($stmt);
        $userId = (int)mysqli_insert_id($link);
        mysqli_stmt_close($stmt);
    } else {
        $res = mysqli_query($link, "SELECT ID FROM " . tn('TBL_USERS') . " WHERE LOGIN_ID = '" . mysqli_real_escape_string($link, $loginId) . "' LIMIT 1");
        if ($res && $row = mysqli_fetch_assoc($res)) {
            $userId = (int)$row['ID'];
            if ($userId > 0) {
                mysqli_query($link, "UPDATE " . tn('TBL_USERS') . " SET ROLE = 'Super Admin' WHERE ID = " . (int)$userId);
            }
        }
    }

    if ($userId > 0) {
        $perm = mysqli_prepare($link, "INSERT IGNORE INTO " . tn('TBL_USER_PERMISSIONS') . " (user_id, permission_key, permission_value) VALUES (?, 'manage_super_admin', 1)");
        mysqli_stmt_bind_param($perm, 'i', $userId);
        mysqli_stmt_execute($perm);
        mysqli_stmt_close($perm);
    }

    $roleCheck = mysqli_query($link, "SELECT role_name FROM " . tn('TBL_ROLES') . " WHERE role_name = 'Super Admin' LIMIT 1");
    if (!$roleCheck || !mysqli_fetch_assoc($roleCheck)) {
        mysqli_query($link, "INSERT IGNORE INTO " . tn('TBL_ROLES') . " (role_name, description, is_system) VALUES ('Super Admin', 'Hidden system owner with full access', 1)");
    }

    $done = true;
}
