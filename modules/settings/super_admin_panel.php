<?php
require_once __DIR__ . '/../../php_scripts/auth.php';
require_once __DIR__ . '/../../php_scripts/super_admin.php';
require_once __DIR__ . '/../../php_scripts/tenant_provisioner.php';

global $link;
ensureSuperAdminSchema($link);
seedDefaultPlan($link);
seedManageSuperAdminPermission($link);
seedDefaultSuperAdmin($link);

if (!isSuperAdmin()) {
    appRedirect('dashboard.php');
}

$msg = '';
$msg_type = '';
$tab = $_GET['tab'] ?? 'overview';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        $msg = 'Invalid session token';
        $msg_type = 'danger';
    } else {
        $action = $_POST['sa_action'] ?? '';

        if ($action === 'update_limits') {
            $planId = (int)($_POST['plan_id'] ?? 0);
            $maxUsers = (int)($_POST['max_users'] ?? 10);
            $maxApiTokens = (int)($_POST['max_api_tokens'] ?? 5);
            $maxApiCallsPerMin = (int)($_POST['max_api_calls_per_minute'] ?? 60);
            $maxApiCallsPerHour = (int)($_POST['max_api_calls_per_hour'] ?? 1000);
            $maxDbRecords = (int)($_POST['max_db_records'] ?? 50000);
            $maxStorageMb = (int)($_POST['max_storage_mb'] ?? 500);
            $validityDays = max(0, (int)($_POST['validity_days'] ?? 30));

            $stmt = mysqli_prepare($link, "UPDATE `super_admin_plans` SET max_users=?, max_api_tokens=?, max_api_calls_per_minute=?, max_api_calls_per_hour=?, max_db_records=?, max_storage_mb=?, validity_days=? WHERE id=?");
            mysqli_stmt_bind_param($stmt, "iiiiiiii", $maxUsers, $maxApiTokens, $maxApiCallsPerMin, $maxApiCallsPerHour, $maxDbRecords, $maxStorageMb, $validityDays, $planId);
            if (mysqli_stmt_execute($stmt)) {
                $msg = 'Plan limits updated successfully!';
                $msg_type = 'success';
                logActivity($link, USER_ID, 'UPDATE', 'Updated super admin limits for plan #' . $planId);
            } else {
                $msg = 'Database error: ' . mysqli_stmt_error($stmt);
                $msg_type = 'danger';
            }
            mysqli_stmt_close($stmt);
        }

        if ($action === 'update_validity') {
            if (isset($_POST['lifetime']) && $_POST['lifetime'] === '1') {
                $statusActive = 'active';
                $stmt = mysqli_prepare($link, "UPDATE `super_admin_account` SET payment_status=?, current_period_ends_at=NULL, trial_ends_at=NULL WHERE id=1");
                mysqli_stmt_bind_param($stmt, "s", $statusActive);
                if (mysqli_stmt_execute($stmt)) {
                    $msg = 'Account plan validity set to Lifetime.';
                    $msg_type = 'success';
                    logActivity($link, USER_ID, 'UPDATE', 'Set super admin account plan validity to Lifetime');
                } else {
                    $msg = 'Database error: ' . mysqli_stmt_error($stmt);
                    $msg_type = 'danger';
                }
                mysqli_stmt_close($stmt);
            } elseif (isset($_POST['extend_days']) && (int)$_POST['extend_days'] > 0) {
                $extendDays = (int)$_POST['extend_days'];
                $statusActive = 'active';
                $stmt = mysqli_prepare($link, "UPDATE `super_admin_account` SET payment_status=?, current_period_ends_at=DATE_ADD(NOW(), INTERVAL ? DAY) WHERE id=1");
                mysqli_stmt_bind_param($stmt, "si", $statusActive, $extendDays);
                if (mysqli_stmt_execute($stmt)) {
                    $msg = 'Plan validity extended by ' . $extendDays . ' days.';
                    $msg_type = 'success';
                    logActivity($link, USER_ID, 'UPDATE', 'Extended super admin plan validity by ' . $extendDays . ' days');
                } else {
                    $msg = 'Database error: ' . mysqli_stmt_error($stmt);
                    $msg_type = 'danger';
                }
                mysqli_stmt_close($stmt);
            } else {
                $paymentStatus = trim($_POST['payment_status'] ?? 'trial');
                if (!in_array($paymentStatus, ['trial', 'active', 'overdue', 'cancelled'], true)) {
                    $paymentStatus = 'trial';
                }
                $expiryDateRaw = trim($_POST['expiry_date'] ?? '');
                $expiryDatetime = null;
                if ($expiryDateRaw !== '') {
                    $dt = DateTime::createFromFormat('Y-m-d', $expiryDateRaw);
                    if ($dt && $dt->format('Y-m-d') === $expiryDateRaw) {
                        $expiryDatetime = $expiryDateRaw . ' 23:59:59';
                    }
                }

                if ($paymentStatus === 'trial') {
                    if ($expiryDatetime !== null) {
                        $stmt = mysqli_prepare($link, "UPDATE `super_admin_account` SET payment_status=?, trial_ends_at=? WHERE id=1");
                        mysqli_stmt_bind_param($stmt, "ss", $paymentStatus, $expiryDatetime);
                    } else {
                        $stmt = mysqli_prepare($link, "UPDATE `super_admin_account` SET payment_status=?, trial_ends_at=NULL WHERE id=1");
                        mysqli_stmt_bind_param($stmt, "s", $paymentStatus);
                    }
                } else {
                    if ($expiryDatetime !== null) {
                        $stmt = mysqli_prepare($link, "UPDATE `super_admin_account` SET payment_status=?, current_period_ends_at=? WHERE id=1");
                        mysqli_stmt_bind_param($stmt, "ss", $paymentStatus, $expiryDatetime);
                    } else {
                        $stmt = mysqli_prepare($link, "UPDATE `super_admin_account` SET payment_status=?, current_period_ends_at=NULL WHERE id=1");
                        mysqli_stmt_bind_param($stmt, "s", $paymentStatus);
                    }
                }

                if (mysqli_stmt_execute($stmt)) {
                    $msg = 'Plan validity and status updated successfully!';
                    $msg_type = 'success';
                    logActivity($link, USER_ID, 'UPDATE', 'Updated super admin status to ' . $paymentStatus . ($expiryDatetime ? ' (expires ' . $expiryDateRaw . ')' : ' (Lifetime)'));
                } else {
                    $msg = 'Database error: ' . mysqli_stmt_error($stmt);
                    $msg_type = 'danger';
                }
                mysqli_stmt_close($stmt);
            }
        }

        if ($action === 'switch_plan') {
            $planId = (int)($_POST['plan_id'] ?? 0);
            $companyName = trim($_POST['company_name'] ?? 'CallNow');
            $billingEmail = trim($_POST['billing_email'] ?? '');

            $chosenPlan = null;
            $planStmt = mysqli_prepare($link, "SELECT plan_slug, validity_days FROM `super_admin_plans` WHERE id=? LIMIT 1");
            if ($planStmt) {
                mysqli_stmt_bind_param($planStmt, "i", $planId);
                mysqli_stmt_execute($planStmt);
                $planRes = mysqli_stmt_get_result($planStmt);
                if ($planRes) {
                    $chosenPlan = mysqli_fetch_assoc($planRes) ?: null;
                }
                mysqli_stmt_close($planStmt);
            }

            if (!$chosenPlan) {
                $msg = 'Selected plan not found.';
                $msg_type = 'danger';
            } else {
                $planSlug = (string)$chosenPlan['plan_slug'];
                $validityDays = max(0, (int)($chosenPlan['validity_days'] ?? 30));
                $paymentStatus = ($planSlug === 'trial') ? 'trial' : 'active';

                if ($paymentStatus === 'trial') {
                    if ($validityDays > 0) {
                        $stmt = mysqli_prepare($link, "UPDATE `super_admin_account` SET current_plan_id=?, company_name=?, billing_email=?, payment_status=?, trial_ends_at=DATE_ADD(NOW(), INTERVAL ? DAY) WHERE id=1");
                        mysqli_stmt_bind_param($stmt, "isssi", $planId, $companyName, $billingEmail, $paymentStatus, $validityDays);
                    } else {
                        $stmt = mysqli_prepare($link, "UPDATE `super_admin_account` SET current_plan_id=?, company_name=?, billing_email=?, payment_status=?, trial_ends_at=NULL WHERE id=1");
                        mysqli_stmt_bind_param($stmt, "isss", $planId, $companyName, $billingEmail, $paymentStatus);
                    }
                } else {
                    if ($validityDays > 0) {
                        $stmt = mysqli_prepare($link, "UPDATE `super_admin_account` SET current_plan_id=?, company_name=?, billing_email=?, payment_status=?, current_period_ends_at=DATE_ADD(NOW(), INTERVAL ? DAY) WHERE id=1");
                        mysqli_stmt_bind_param($stmt, "isssi", $planId, $companyName, $billingEmail, $paymentStatus, $validityDays);
                    } else {
                        $stmt = mysqli_prepare($link, "UPDATE `super_admin_account` SET current_plan_id=?, company_name=?, billing_email=?, payment_status=?, current_period_ends_at=NULL WHERE id=1");
                        mysqli_stmt_bind_param($stmt, "isss", $planId, $companyName, $billingEmail, $paymentStatus);
                    }
                }

                if (mysqli_stmt_execute($stmt)) {
                    $msg = 'Subscription plan switched successfully!';
                    $msg_type = 'success';
                    logActivity($link, USER_ID, 'UPDATE', 'Switched super admin plan to #' . $planId);
                } else {
                    $msg = 'Database error: ' . mysqli_stmt_error($stmt);
                    $msg_type = 'danger';
                }
                mysqli_stmt_close($stmt);
            }
        }

        if ($action === 'create_plan') {
            $planName = trim($_POST['plan_name'] ?? '');
            $planSlug = strtolower(trim($_POST['plan_slug'] ?? ''));
            $maxUsers = (int)($_POST['max_users'] ?? 10);
            $maxApiTokens = (int)($_POST['max_api_tokens'] ?? 5);
            $maxApiCallsPerMin = (int)($_POST['max_api_calls_per_minute'] ?? 60);
            $maxApiCallsPerHour = (int)($_POST['max_api_calls_per_hour'] ?? 1000);
            $maxDbRecords = (int)($_POST['max_db_records'] ?? 50000);
            $maxStorageMb = (int)($_POST['max_storage_mb'] ?? 500);
            $priceMonthly = !empty($_POST['price_monthly']) ? (float)$_POST['price_monthly'] : null;
            $priceYearly = !empty($_POST['price_yearly']) ? (float)$_POST['price_yearly'] : null;
            $validityDays = max(0, (int)($_POST['validity_days'] ?? 30));
            $isActive = isset($_POST['is_active']) ? 1 : 0;

            if ($planName && $planSlug) {
                $stmt = mysqli_prepare($link, "INSERT INTO `super_admin_plans` (plan_name, plan_slug, max_users, max_api_tokens, max_api_calls_per_minute, max_api_calls_per_hour, max_db_records, max_storage_mb, price_monthly, price_yearly, validity_days, is_active) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
                mysqli_stmt_bind_param($stmt, "ssiiiiiddiii", $planName, $planSlug, $maxUsers, $maxApiTokens, $maxApiCallsPerMin, $maxApiCallsPerHour, $maxDbRecords, $maxStorageMb, $priceMonthly, $priceYearly, $validityDays, $isActive);
                if (mysqli_stmt_execute($stmt)) {
                    $msg = 'Subscription plan created successfully!';
                    $msg_type = 'success';
                    logActivity($link, USER_ID, 'INSERT', 'Created super admin plan: ' . $planName);
                } else {
                    $msg = 'Database error: ' . mysqli_stmt_error($stmt);
                    $msg_type = 'danger';
                }
                mysqli_stmt_close($stmt);
            } else {
                $msg = 'Plan name and slug are required.';
                $msg_type = 'danger';
            }
        }

        if ($action === 'delete_plan') {
            $planId = (int)($_POST['plan_id'] ?? 0);
            $stmt = mysqli_prepare($link, "DELETE FROM `super_admin_plans` WHERE id=? AND is_default=0");
            mysqli_stmt_bind_param($stmt, "i", $planId);
            if (mysqli_stmt_execute($stmt)) {
                $msg = 'Plan removed successfully.';
                $msg_type = 'success';
                logActivity($link, USER_ID, 'DELETE', 'Deleted super admin plan #' . $planId);
            } else {
                $msg = 'Cannot delete default plan or database error.';
                $msg_type = 'danger';
            }
            mysqli_stmt_close($stmt);
        }

        if ($action === 'toggle_access') {
            $feature = trim($_POST['feature'] ?? '');
            $enabled = isset($_POST['enabled']) ? 1 : 0;
            $key = 'feature_' . $feature;
            $stmt = mysqli_prepare($link, "INSERT INTO " . tn('TBL_APP_SETTINGS') . " (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_at = NOW()");
            mysqli_stmt_bind_param($stmt, "ss", $key, $enabled);
            mysqli_stmt_execute($stmt);
            mysqli_stmt_close($stmt);
            $msg = 'Feature access setting updated.';
            $msg_type = 'success';
            logActivity($link, USER_ID, 'UPDATE', 'Toggled feature access: ' . $feature . ' = ' . ($enabled ? 'enabled' : 'disabled'));
        }

        if ($action === 'provision_tenant') {
            $code = trim($_POST['company_code'] ?? '');
            $name = trim($_POST['company_name'] ?? '');
            $adminEmail = trim($_POST['admin_email'] ?? '');
            $adminPassword = $_POST['admin_password'] ?? '';
            $adminName = trim($_POST['admin_name'] ?? '');
            $customDb = trim($_POST['custom_db'] ?? '');

            $res = provisionTenantDatabase($code, $name, $customDb ?: null, $adminEmail ?: null, $adminPassword ?: null, $adminName ?: null);
            if ($res['success']) {
                $msg = 'Company ' . htmlspecialchars($name, ENT_QUOTES, 'UTF-8') . ' (' . htmlspecialchars($code, ENT_QUOTES, 'UTF-8') . ') provisioned successfully!';
                $msg_type = 'success';
                logActivity($link, USER_ID, 'CREATE', 'Provisioned tenant company: ' . $code);
            } else {
                $msg = 'Provisioning error: ' . ($res['error'] ?? 'Unknown error');
                $msg_type = 'danger';
            }
        }

        if ($action === 'set_tenant_status') {
            $code = trim($_POST['company_code'] ?? '');
            $status = trim($_POST['status'] ?? 'Active');
            if (setTenantStatus($code, $status)) {
                $msg = 'Company ' . htmlspecialchars($code, ENT_QUOTES, 'UTF-8') . ' status set to ' . htmlspecialchars($status, ENT_QUOTES, 'UTF-8') . '.';
                $msg_type = 'success';
                logActivity($link, USER_ID, 'UPDATE', 'Updated company status: ' . $code . ' -> ' . $status);
            } else {
                $msg = 'Failed to update company status.';
                $msg_type = 'danger';
            }
        }
    }
}

$summary = getLimitUsageSummary($link);
$plans = getActivePlans($link);
$currentPlan = getCurrentPlan($link) ?: getDefaultPlan($link);
$account = [];
$res = mysqli_query($link, "SELECT * FROM `super_admin_account` WHERE id = 1 LIMIT 1");
if ($res && $row = mysqli_fetch_assoc($res)) $account = $row;
$planStatus = getAccountPlanStatus($link);

$recentLogs = [];
$res = mysqli_query($link, "SELECT l.*, u.NAME as user_name FROM `super_admin_limit_logs` l LEFT JOIN `users` u ON l.user_id = u.ID ORDER BY l.created_at DESC LIMIT 20");
if ($res) while ($r = mysqli_fetch_assoc($res)) $recentLogs[] = $r;

$appSettings = [];
$sr = mysqli_query($link, "SELECT setting_key, setting_value FROM " . tn('TBL_APP_SETTINGS'));
if ($sr) while ($s = mysqli_fetch_assoc($sr)) $appSettings[$s['setting_key']] = $s['setting_value'];

function isFeatureEnabled(string $feature, array $settings): bool {
    $key = 'feature_' . $feature;
    return ($settings[$key] ?? '1') === '1';
}

$featureFlags = [
    'users' => isFeatureEnabled('users', $appSettings),
    'leads' => isFeatureEnabled('leads', $appSettings),
    'database' => isFeatureEnabled('database', $appSettings),
    'reports' => isFeatureEnabled('reports', $appSettings),
    'api' => isFeatureEnabled('api', $appSettings),
    'teams' => isFeatureEnabled('teams', $appSettings),
    'settings' => isFeatureEnabled('settings', $appSettings),
    'uploads' => isFeatureEnabled('uploads', $appSettings),
];
?>
<?php $pageTitle = 'Super Admin Control Center - CallNow CRM'; include __DIR__ . '/../../php_scripts/header.php'; ?>

<div class="container-fluid px-3 py-3" style="max-width: 1200px;">

    <!-- Zoho CRM Module Header -->
    <div class="module-header d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
        <div>
            <nav aria-label="breadcrumb">
                <ol class="breadcrumb mb-1">
                    <li class="breadcrumb-item"><a href="<?= url('dashboard.php') ?>">Home</a></li>
                    <li class="breadcrumb-item"><a href="<?= url('modules/settings/settings.php') ?>">Administration</a></li>
                    <li class="breadcrumb-item active" aria-current="page">Super Admin Control</li>
                </ol>
            </nav>
            <div class="d-flex align-items-center gap-2">
                <h1 class="page-title mb-0">Super Admin Panel</h1>
                <span class="badge bg-primary-subtle text-primary border">Plan: <?= htmlspecialchars($summary['plan']['plan_name'] ?? 'Default') ?></span>
            </div>
            <p class="text-muted small mb-0">Manage multi-tier subscription quotas, hard system limits, and global feature master switches</p>
        </div>
        <div class="d-flex align-items-center gap-2">
            <a href="<?= url('modules/settings/settings.php') ?>" class="btn btn-outline-secondary btn-sm">
                <i class="bi bi-sliders me-1"></i> System Settings
            </a>
            <a href="<?= url('modules/settings/permissions_manager.php') ?>" class="btn btn-outline-secondary btn-sm">
                <i class="bi bi-shield-lock me-1"></i> Access Control
            </a>
        </div>
    </div>

    <?php if ($msg): ?>
        <div class="alert alert-<?= htmlspecialchars($msg_type ?: 'info'); ?> alert-dismissible fade show mb-3" role="alert">
            <i class="bi <?= $msg_type === 'success' ? 'bi-check-circle-fill' : 'bi-exclamation-triangle-fill' ?> me-2"></i>
            <?= htmlspecialchars($msg); ?>
            <button class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
    <?php endif; ?>

    <!-- Zoho Navigation Tabs -->
    <ul class="nav nav-tabs mb-3 border-bottom">
        <li class="nav-item">
            <a class="nav-link <?= $tab==='overview'?'active fw-semibold text-primary':'' ?>" href="<?= url('modules/settings/super_admin_panel.php') ?>?tab=overview">
                <i class="bi bi-speedometer2 me-1"></i> Quota Overview
            </a>
        </li>
        <li class="nav-item">
            <a class="nav-link <?= $tab==='plans'?'active fw-semibold text-primary':'' ?>" href="<?= url('modules/settings/super_admin_panel.php') ?>?tab=plans">
                <i class="bi bi-box-seam me-1"></i> Subscription Plans
            </a>
        </li>
        <li class="nav-item">
            <a class="nav-link <?= $tab==='limits'?'active fw-semibold text-primary':'' ?>" href="<?= url('modules/settings/super_admin_panel.php') ?>?tab=limits">
                <i class="bi bi-sliders2 me-1"></i> Plan Limits
            </a>
        </li>
        <li class="nav-item">
            <a class="nav-link <?= $tab==='access'?'active fw-semibold text-primary':'' ?>" href="<?= url('modules/settings/super_admin_panel.php') ?>?tab=access">
                <i class="bi bi-shield-check me-1"></i> Master Feature Toggles
            </a>
        </li>
        <li class="nav-item">
            <a class="nav-link <?= $tab==='tenants'?'active fw-semibold text-primary':'' ?>" href="<?= url('modules/settings/super_admin_panel.php') ?>?tab=tenants">
                <i class="bi bi-buildings me-1"></i> Companies & Databases
            </a>
        </li>
        <li class="nav-item">
            <a class="nav-link <?= $tab==='logs'?'active fw-semibold text-primary':'' ?>" href="<?= url('modules/settings/super_admin_panel.php') ?>?tab=logs">
                <i class="bi bi-journal-text me-1"></i> Limit Violation Logs
            </a>
        </li>
    </ul>

    <?php if ($tab === 'overview'): ?>
    <!-- ═══ Overview Dashboard ═══ -->
    <div class="crm-card mb-3">
        <div class="card-header bg-white py-2 px-3 border-bottom d-flex justify-content-between align-items-center">
            <span class="fw-semibold text-dark">Tenant Resource Consumption</span>
            <a href="<?= url('modules/settings/super_admin_panel.php') ?>?tab=limits" class="btn btn-outline-primary btn-sm">
                <i class="bi bi-sliders2 me-1"></i> Adjust Thresholds
            </a>
        </div>
        <div class="card-body p-3">
            <div class="row g-3 mb-4">
                <div class="col-12 col-sm-6 col-xl-3">
                    <div class="metric-card metric-primary p-3">
                        <div class="metric-label">Users Registered</div>
                        <div class="metric-value text-dark d-inline-flex align-items-baseline gap-1 text-nowrap"><span class="fs-4 fw-bold"><?= number_format($summary['users']['current']) ?></span><span class="fs-xs text-muted font-monospace fw-normal">/ <?= number_format($summary['users']['max']) ?></span></div>
                        <div class="progress mt-2" style="height: 6px;">
                            <div class="progress-bar <?= $summary['users']['pct'] >= 90 ? 'bg-danger' : ($summary['users']['pct'] >= 70 ? 'bg-warning' : 'bg-primary') ?>" style="width: <?= min(100, $summary['users']['pct']) ?>%"></div>
                        </div>
                        <div class="text-muted small mt-2"><?= $summary['users']['pct'] ?>% of plan quota used</div>
                    </div>
                </div>
                <div class="col-12 col-sm-6 col-xl-3">
                    <div class="metric-card metric-success p-3">
                        <div class="metric-label">Mobile API Tokens</div>
                        <div class="metric-value text-dark d-inline-flex align-items-baseline gap-1 text-nowrap"><span class="fs-4 fw-bold"><?= number_format($summary['api_tokens']['current']) ?></span><span class="fs-xs text-muted font-monospace fw-normal">/ <?= number_format($summary['api_tokens']['max']) ?></span></div>
                        <div class="progress mt-2" style="height: 6px;">
                            <div class="progress-bar <?= $summary['api_tokens']['pct'] >= 90 ? 'bg-danger' : ($summary['api_tokens']['pct'] >= 70 ? 'bg-warning' : 'bg-success') ?>" style="width: <?= min(100, $summary['api_tokens']['pct']) ?>%"></div>
                        </div>
                        <div class="text-muted small mt-2"><?= $summary['api_tokens']['pct'] ?>% of token quota used</div>
                    </div>
                </div>
                <div class="col-12 col-sm-6 col-xl-3">
                    <div class="metric-card metric-info p-3">
                        <div class="metric-label">Total DB Records</div>
                        <div class="metric-value text-dark d-inline-flex align-items-baseline gap-1 text-nowrap"><span class="fs-4 fw-bold"><?= number_format($summary['storage_records']['current']) ?></span><span class="fs-xs text-muted font-monospace fw-normal">/ <?= number_format($summary['storage_records']['max']) ?></span></div>
                        <div class="progress mt-2" style="height: 6px;">
                            <div class="progress-bar <?= $summary['storage_records']['pct'] >= 90 ? 'bg-danger' : ($summary['storage_records']['pct'] >= 70 ? 'bg-warning' : 'bg-info') ?>" style="width: <?= min(100, $summary['storage_records']['pct']) ?>%"></div>
                        </div>
                        <div class="text-muted small mt-2"><?= $summary['storage_records']['pct'] ?>% capacity</div>
                    </div>
                </div>
                <div class="col-12 col-sm-6 col-xl-3">
                    <div class="metric-card metric-neutral p-3">
                        <div class="metric-label">Storage Allocated</div>
                        <div class="metric-value text-dark d-inline-flex align-items-baseline gap-1 text-nowrap"><span class="fs-4 fw-bold"><?= $summary['storage_mb']['current'] ?> <small class="fs-xs fw-normal text-muted">MB</small></span><span class="fs-xs text-muted font-monospace fw-normal">/ <?= $summary['storage_mb']['max'] ?> MB</span></div>
                        <div class="progress mt-2" style="height: 6px;">
                            <div class="progress-bar <?= $summary['storage_mb']['pct'] >= 90 ? 'bg-danger' : ($summary['storage_mb']['pct'] >= 70 ? 'bg-warning' : 'bg-secondary') ?>" style="width: <?= min(100, $summary['storage_mb']['pct']) ?>%"></div>
                        </div>
                        <div class="text-muted small mt-2"><?= $summary['storage_mb']['pct'] ?>% capacity</div>
                    </div>
                </div>
            </div>

            <div class="row g-3">
                <div class="col-md-6">
                    <div class="p-3 border rounded bg-light">
                        <h6 class="fw-bold text-dark small mb-3"><i class="bi bi-building text-primary me-2"></i>Account &amp; Billing Profile</h6>
                        <table class="table table-sm crm-table align-middle mb-0">
                            <tbody>
                                <tr>
                                    <th class="text-muted" style="width: 40%;">Company Entity</th>
                                    <td class="fw-semibold text-dark"><?= htmlspecialchars($account['company_name'] ?? 'CallNow') ?></td>
                                </tr>
                                <tr>
                                    <th class="text-muted">Billing Email</th>
                                    <td class="font-monospace small"><?= htmlspecialchars($account['billing_email'] ?? '—') ?></td>
                                </tr>
                                <tr>
                                    <th class="text-muted">Payment Status</th>
                                    <td>
                                        <?php $ps = $account['payment_status'] ?? 'trial'; ?>
                                        <span class="badge <?= $ps==='active'?'bg-success-subtle text-success':($ps==='trial'?'bg-info-subtle text-info':($ps==='overdue'?'bg-danger-subtle text-danger':'bg-secondary-subtle text-secondary')) ?> border">
                                            <?= ucfirst($ps) ?>
                                        </span>
                                    </td>
                                </tr>
                                <tr>
                                    <th class="text-muted">Active Plan</th>
                                    <td><span class="badge bg-primary-subtle text-primary border"><?= htmlspecialchars($currentPlan['plan_name'] ?? $planStatus['plan_name'] ?? 'Free', ENT_QUOTES, 'UTF-8') ?></span></td>
                                </tr>
                                <tr>
                                    <th class="text-muted">Plan Validity / Expiry Date</th>
                                    <td class="small text-dark fw-medium"><?= $planStatus['expires_at'] ? htmlspecialchars(date('d M Y H:i', strtotime($planStatus['expires_at'])), ENT_QUOTES, 'UTF-8') : 'Lifetime' ?></td>
                                </tr>
                                <tr>
                                    <th class="text-muted">Remaining Days</th>
                                    <td>
                                        <?php if ($planStatus['is_expired']): ?>
                                            <span class="badge bg-danger-subtle text-danger border">Expired</span>
                                        <?php elseif ($planStatus['days_remaining'] === null): ?>
                                            <span class="badge bg-success-subtle text-success border">Lifetime</span>
                                        <?php elseif ((int)$planStatus['days_remaining'] === 0): ?>
                                            <span class="badge bg-warning-subtle text-warning border">Expires today</span>
                                        <?php else: ?>
                                            <?php $remDays = (int)$planStatus['days_remaining']; ?>
                                            <span class="badge <?= $remDays <= 7 ? 'bg-warning-subtle text-warning' : 'bg-success-subtle text-success' ?> border">
                                                <?= $remDays ?> <?= $remDays === 1 ? 'day' : 'days' ?> remaining
                                            </span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>
                <div class="col-md-6">
                    <div class="p-3 border rounded bg-light">
                        <h6 class="fw-bold text-dark small mb-3"><i class="bi bi-lightning-charge text-primary me-2"></i>API Gateway Thresholds</h6>
                        <table class="table table-sm crm-table align-middle mb-0">
                            <tbody>
                                <tr>
                                    <th class="text-muted" style="width: 45%;">Requests / minute</th>
                                    <td class="fw-bold font-monospace"><?= number_format($summary['api_calls']['max_per_min']) ?></td>
                                </tr>
                                <tr>
                                    <th class="text-muted">Requests / hour</th>
                                    <td class="fw-bold font-monospace"><?= number_format($summary['api_calls']['max_per_hour']) ?></td>
                                </tr>
                                <tr>
                                    <th class="text-muted">Active Tokens / Allowed</th>
                                    <td class="font-monospace"><?= number_format($summary['api_tokens']['current']) ?> / <?= number_format($summary['api_tokens']['max']) ?></td>
                                </tr>
                                <tr>
                                    <th class="text-muted">Rate Enforced</th>
                                    <td><span class="badge bg-success-subtle text-success border">Protected</span></td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

            <div class="p-3 border rounded bg-light mt-3">
                <h6 class="fw-bold text-dark small mb-3"><i class="bi bi-calendar-check text-primary me-2"></i>Manage Plan Validity &amp; Status</h6>
                <form method="POST" class="row g-3 align-items-end">
                    <input type="hidden" name="sa_action" value="update_validity">
                    <?= csrfField() ?>
                    <div class="col-md-3">
                        <label class="form-label small text-muted mb-1">Payment Status</label>
                        <select name="payment_status" class="form-select form-select-sm">
                            <?php $currPs = $account['payment_status'] ?? 'trial'; ?>
                            <option value="trial" <?= $currPs === 'trial' ? 'selected' : '' ?>>Trial</option>
                            <option value="active" <?= $currPs === 'active' ? 'selected' : '' ?>>Active</option>
                            <option value="overdue" <?= $currPs === 'overdue' ? 'selected' : '' ?>>Overdue</option>
                            <option value="cancelled" <?= $currPs === 'cancelled' ? 'selected' : '' ?>>Cancelled</option>
                        </select>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label small text-muted mb-1">Exact Expiry Date (blank = Lifetime)</label>
                        <input type="date" name="expiry_date" class="form-control form-control-sm" value="<?= $planStatus['expires_at'] ? htmlspecialchars(date('Y-m-d', strtotime($planStatus['expires_at'])), ENT_QUOTES, 'UTF-8') : '' ?>">
                    </div>
                    <div class="col-md-2">
                        <button type="submit" class="btn btn-primary btn-sm w-100">
                            <i class="bi bi-check-lg me-1"></i> Save Validity
                        </button>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label small text-muted mb-1 d-block">Quick Extend (sets Active)</label>
                        <div class="btn-group btn-group-sm w-100" role="group">
                            <button type="submit" name="extend_days" value="30" class="btn btn-outline-success">+30d</button>
                            <button type="submit" name="extend_days" value="90" class="btn btn-outline-success">+90d</button>
                            <button type="submit" name="extend_days" value="365" class="btn btn-outline-success">+365d</button>
                            <button type="submit" name="lifetime" value="1" class="btn btn-outline-primary">Lifetime</button>
                        </div>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <?php elseif ($tab === 'plans'): ?>
    <!-- ═══ Plans Management ═══ -->
    <div class="crm-card mb-3">
        <div class="card-header bg-white py-2 px-3 border-bottom d-flex justify-content-between align-items-center">
            <div>
                <span class="fw-semibold text-dark">Subscription Tier Offerings</span>
                <span class="text-muted small ms-2">Configure feature plans and tier limits</span>
            </div>
            <button class="btn btn-primary btn-sm" data-bs-toggle="modal" data-bs-target="#createPlanModal">
                <i class="bi bi-plus-circle me-1"></i> New Plan
            </button>
        </div>
        <div class="card-body p-3">
            <div class="row g-3">
                <?php foreach ($plans as $p): ?>
                <div class="col-md-6 col-lg-3">
                    <div class="crm-card p-3 h-100 <?= ($currentPlan && $currentPlan['id'] == $p['id']) ? 'border-primary' : '' ?>">
                        <div class="d-flex justify-content-between align-items-start mb-2">
                            <h5 class="fw-bold text-dark mb-0 small"><?= htmlspecialchars($p['plan_name']) ?></h5>
                            <?php if ($p['is_default']): ?>
                                <span class="badge bg-light text-secondary border">Default</span>
                            <?php elseif ($currentPlan && $currentPlan['id'] == $p['id']): ?>
                                <span class="badge bg-success-subtle text-success border">Active</span>
                            <?php endif; ?>
                        </div>
                        <div class="text-muted font-monospace small mb-2"><?= htmlspecialchars($p['plan_slug']) ?></div>
                        <div class="fw-bold fs-5 text-dark mb-3">
                            <?php if ((float)$p['price_monthly'] > 0): ?>
                                ₹<?= number_format((float)$p['price_monthly'], 0) ?><small class="text-muted fs-6 fw-normal">/mo + GST</small>
                            <?php else: ?>
                                Free <small class="text-muted fs-6 fw-normal">(<?= ((int)($p['validity_days'] ?? 30) > 0) ? (int)$p['validity_days'] . ' Days' : 'Lifetime' ?>)</small>
                            <?php endif; ?>
                        </div>
                        <ul class="list-unstyled small text-muted mb-3 d-flex flex-column gap-1">
                            <li><i class="bi bi-calendar-check text-primary me-1"></i> <?= ((int)($p['validity_days'] ?? 30) > 0) ? (int)$p['validity_days'] . ' Days Validity' : 'Lifetime Validity' ?></li>
                            <li><i class="bi bi-check2 text-primary me-1"></i> <?= number_format($p['max_users']) ?> Users</li>
                            <li><i class="bi bi-check2 text-primary me-1"></i> <?= number_format($p['max_api_tokens']) ?> API Tokens</li>
                            <li><i class="bi bi-check2 text-primary me-1"></i> <?= number_format($p['max_db_records']) ?> Records</li>
                            <li><i class="bi bi-check2 text-primary me-1"></i> <?= number_format($p['max_storage_mb']) ?> MB Storage</li>
                        </ul>
                        <div class="d-flex flex-column gap-1 pt-2 border-top mt-auto">
                            <form method="POST" onsubmit="return confirm('Switch active tier to «<?= htmlspecialchars($p['plan_name']) ?>»?');">
                                <input type="hidden" name="sa_action" value="switch_plan">
                                <input type="hidden" name="plan_id" value="<?= $p['id'] ?>">
                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>">
                                <input type="hidden" name="company_name" value="<?= htmlspecialchars($account['company_name'] ?? 'CallNow') ?>">
                                <input type="hidden" name="billing_email" value="<?= htmlspecialchars($account['billing_email'] ?? '') ?>">
                                <input type="hidden" name="payment_status" value="<?= htmlspecialchars($account['payment_status'] ?? 'trial') ?>">
                                <button type="submit" class="btn btn-sm <?= $currentPlan && $currentPlan['id'] == $p['id'] ? 'btn-light text-muted border' : 'btn-primary' ?> w-100" <?= $currentPlan && $currentPlan['id'] == $p['id'] ? 'disabled' : '' ?>>
                                    <?= $currentPlan && $currentPlan['id'] == $p['id'] ? 'Current Plan' : 'Activate Plan' ?>
                                </button>
                            </form>
                            <?php if (!$p['is_default']): ?>
                            <form method="POST" onsubmit="return confirm('Permanently remove plan «<?= htmlspecialchars($p['plan_name']) ?>»?');">
                                <input type="hidden" name="sa_action" value="delete_plan">
                                <input type="hidden" name="plan_id" value="<?= $p['id'] ?>">
                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>">
                                <button type="submit" class="btn btn-outline-danger btn-sm w-100 py-0.5">Delete</button>
                            </form>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
    </div>

    <!-- Create Plan Modal -->
    <div class="modal fade" id="createPlanModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-lg modal-dialog-centered">
            <div class="modal-content">
                <form method="POST">
                    <input type="hidden" name="sa_action" value="create_plan">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>">
                    <div class="modal-header">
                        <h6 class="modal-title fw-bold"><i class="bi bi-box-seam text-primary me-2"></i> Define New Subscription Tier</h6>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body p-3">
                        <div class="row g-3">
                            <div class="col-md-6">
                                <label class="form-label small text-muted mb-1">Plan Display Name <span class="text-danger">*</span></label>
                                <input type="text" name="plan_name" class="form-control form-control-sm" placeholder="e.g. Professional Growth" required>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label small text-muted mb-1">Plan Slug <span class="text-danger">*</span></label>
                                <input type="text" name="plan_slug" class="form-control form-control-sm font-monospace" placeholder="e.g. professional_growth" required>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label small text-muted mb-1">Max Users</label>
                                <input type="number" name="max_users" class="form-control form-control-sm" value="10" min="1">
                            </div>
                            <div class="col-md-6">
                                <label class="form-label small text-muted mb-1">Max API Tokens</label>
                                <input type="number" name="max_api_tokens" class="form-control form-control-sm" value="5" min="0">
                            </div>
                            <div class="col-md-6">
                                <label class="form-label small text-muted mb-1">Max API Calls / Min</label>
                                <input type="number" name="max_api_calls_per_minute" class="form-control form-control-sm" value="60" min="0">
                            </div>
                            <div class="col-md-6">
                                <label class="form-label small text-muted mb-1">Max API Calls / Hour</label>
                                <input type="number" name="max_api_calls_per_hour" class="form-control form-control-sm" value="1000" min="0">
                            </div>
                            <div class="col-md-6">
                                <label class="form-label small text-muted mb-1">Max DB Records</label>
                                <input type="number" name="max_db_records" class="form-control form-control-sm" value="50000" min="0">
                            </div>
                            <div class="col-md-6">
                                <label class="form-label small text-muted mb-1">Max Storage (MB)</label>
                                <input type="number" name="max_storage_mb" class="form-control form-control-sm" value="500" min="0">
                            </div>
                            <div class="col-md-4">
                                <label class="form-label small text-muted mb-1">Monthly Price (₹)</label>
                                <input type="number" step="0.01" name="price_monthly" class="form-control form-control-sm" placeholder="0.00">
                            </div>
                            <div class="col-md-4">
                                <label class="form-label small text-muted mb-1">Yearly Price (₹)</label>
                                <input type="number" step="0.01" name="price_yearly" class="form-control form-control-sm" placeholder="0.00">
                            </div>
                            <div class="col-md-4">
                                <label class="form-label small text-muted mb-1">Validity Days (0 = Lifetime)</label>
                                <input type="number" name="validity_days" class="form-control form-control-sm" value="30" min="0">
                            </div>
                            <div class="col-md-12">
                                <div class="form-check">
                                    <input class="form-check-input" type="checkbox" name="is_active" id="plan_active" checked>
                                    <label class="form-check-label small" for="plan_active">Enable this plan for subscription</label>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-primary btn-sm"><i class="bi bi-plus-circle me-1"></i> Create Plan</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <?php elseif ($tab === 'limits'): ?>
    <!-- ═══ Limits Configuration ═══ -->
    <div class="crm-card mb-3">
        <div class="card-header bg-white py-2 px-3 border-bottom d-flex justify-content-between align-items-center">
            <div>
                <span class="fw-semibold text-dark">Configure Threshold Limits</span>
                <span class="text-muted small ms-2">Currently Editing: <strong><?= htmlspecialchars($currentPlan['plan_name'] ?? 'Free') ?></strong></span>
            </div>
        </div>
        <div class="card-body p-3">
            <form method="POST">
                <input type="hidden" name="sa_action" value="update_limits">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>">
                <input type="hidden" name="plan_id" value="<?= (int)($currentPlan['id'] ?? 0) ?>">

                <div class="row g-3 mb-3">
                    <div class="col-md-6">
                        <label class="form-label small text-muted mb-1">Maximum User Accounts</label>
                        <input type="number" name="max_users" class="form-control form-control-sm" value="<?= (int)($currentPlan['max_users'] ?? 10) ?>" min="1" max="99999">
                        <div class="text-muted small mt-1">Ceiling on registered agent logins</div>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label small text-muted mb-1">Maximum API Tokens</label>
                        <input type="number" name="max_api_tokens" class="form-control form-control-sm" value="<?= (int)($currentPlan['max_api_tokens'] ?? 5) ?>" min="0" max="9999">
                        <div class="text-muted small mt-1">Max concurrent mobile app bearer tokens</div>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label small text-muted mb-1">API Requests / Minute</label>
                        <input type="number" name="max_api_calls_per_minute" class="form-control form-control-sm" value="<?= (int)($currentPlan['max_api_calls_per_minute'] ?? 60) ?>" min="0" max="99999">
                        <div class="text-muted small mt-1">Set 0 for unlimited calls</div>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label small text-muted mb-1">API Requests / Hour</label>
                        <input type="number" name="max_api_calls_per_hour" class="form-control form-control-sm" value="<?= (int)($currentPlan['max_api_calls_per_hour'] ?? 1000) ?>" min="0" max="999999">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label small text-muted mb-1">Maximum Database Records</label>
                        <input type="number" name="max_db_records" class="form-control form-control-sm" value="<?= (int)($currentPlan['max_db_records'] ?? 50000) ?>" min="0" max="99999999">
                        <div class="text-muted small mt-1">Combined total across Temporary, Main, and Leads pools</div>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label small text-muted mb-1">Maximum Database Storage (MB)</label>
                        <input type="number" name="max_storage_mb" class="form-control form-control-sm" value="<?= (int)($currentPlan['max_storage_mb'] ?? 500) ?>" min="0" max="999999">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label small text-muted mb-1">Plan Validity (Days)</label>
                        <input type="number" name="validity_days" class="form-control form-control-sm" value="<?= (int)($currentPlan['validity_days'] ?? 30) ?>" min="0" max="36500">
                        <div class="text-muted small mt-1">Duration in days when activated (0 = Lifetime)</div>
                    </div>
                </div>

                <div class="d-flex justify-content-end pt-2 border-top">
                    <button type="submit" class="btn btn-primary btn-sm px-4">
                        <i class="bi bi-check-lg me-1"></i> Save Plan Thresholds
                    </button>
                </div>
            </form>
        </div>
    </div>

    <?php elseif ($tab === 'access'): ?>
    <!-- ═══ Access Control ═══ -->
    <div class="crm-card mb-3">
        <div class="card-header bg-white py-2 px-3 border-bottom">
            <span class="fw-semibold text-dark">Global Module Master Switches</span>
        </div>
        <div class="card-body p-3">
            <div class="row g-3">
                <?php foreach ($featureFlags as $feature => $enabled): ?>
                <div class="col-md-6 col-lg-3">
                    <div class="p-3 border rounded bg-light d-flex align-items-center justify-content-between">
                        <div>
                            <h6 class="fw-bold mb-0 text-dark small">
                                <i class="bi bi-<?= $feature==='users'?'people':($feature==='leads'?'journal-text':($feature==='database'?'database':($feature==='reports'?'bar-chart':($feature==='api'?'phone':($feature==='teams'?'diagram-3':($feature==='settings'?'gear':'cloud-upload')))))) ?> text-primary me-1"></i>
                                <?= ucfirst($feature) ?>
                            </h6>
                            <span class="text-muted" style="font-size: 0.72rem;"><?= $enabled ? 'Module Enabled' : 'Module Blocked' ?></span>
                        </div>
                        <form method="POST">
                            <input type="hidden" name="sa_action" value="toggle_access">
                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>">
                            <input type="hidden" name="feature" value="<?= $feature ?>">
                            <input type="hidden" name="enabled" value="<?= $enabled ? '0' : '1' ?>">
                            <div class="form-check form-switch m-0">
                                <input class="form-check-input" type="checkbox" <?= $enabled ? 'checked' : '' ?> onchange="this.form.submit()">
                            </div>
                        </form>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>

            <div class="alert alert-info py-2 px-3 mt-4 mb-0 small">
                <i class="bi bi-info-circle me-1"></i>
                Disabling a module blocks access for all non-super-admin users platform-wide. Super Admin always retains unrestricted root access.
            </div>
        </div>
    </div>

    <?php elseif ($tab === 'logs'): ?>
    <!-- ═══ Limit Logs ═══ -->
    <div class="crm-card mb-3">
        <div class="card-header bg-white py-2 px-3 border-bottom d-flex justify-content-between align-items-center">
            <span class="fw-semibold text-dark">Quota Enforcement Log</span>
            <span class="badge bg-secondary-subtle text-secondary border"><?= count($recentLogs) ?> Violations</span>
        </div>
        <div class="card-body p-0">
            <?php if (empty($recentLogs)): ?>
                <div class="text-center text-muted py-5">
                    <i class="bi bi-shield-check fs-2 d-block mb-2 text-success"></i>
                    No limit violations recorded. Platform operating smoothly within designated quotas.
                </div>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="table crm-table align-middle mb-0">
                        <thead>
                            <tr>
                                <th style="width: 140px;">Timestamp</th>
                                <th style="width: 120px;">Limit Type</th>
                                <th>Action Attempted</th>
                                <th style="width: 90px;">Requested</th>
                                <th style="width: 90px;">Threshold</th>
                                <th style="width: 110px;">Current Usage</th>
                                <th>User</th>
                                <th style="width: 110px;">IP Address</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($recentLogs as $log): ?>
                                <tr>
                                    <td class="small text-muted font-monospace"><?= date('d M H:i', strtotime($log['created_at'])) ?></td>
                                    <td>
                                        <span class="badge bg-<?= $log['limit_type']==='users'?'info':($log['limit_type']==='api_tokens'?'warning':($log['limit_type']==='storage'?'danger':'secondary')) ?>-subtle text-dark border">
                                            <?= ucfirst(str_replace('_', ' ', $log['limit_type'])) ?>
                                        </span>
                                    </td>
                                    <td class="small text-dark fw-medium"><?= htmlspecialchars($log['action']) ?></td>
                                    <td class="small font-monospace"><?= htmlspecialchars($log['requested_value'] ?? '—') ?></td>
                                    <td class="small font-monospace"><?= htmlspecialchars($log['allowed_value'] ?? '—') ?></td>
                                    <td class="small font-monospace"><?= htmlspecialchars($log['current_usage'] ?? '—') ?></td>
                                    <td class="small"><?= htmlspecialchars($log['user_name'] ?? 'System') ?></td>
                                    <td class="small text-muted font-monospace"><?= htmlspecialchars($log['ip_address'] ?? '—') ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </div>
    <?php endif; ?>

    <!-- TAB: TENANTS & COMPANIES -->
    <?php if ($tab === 'tenants'): ?>
    <?php $companies = listTenantCompanies(); ?>
    <div class="row g-3">
        <div class="col-lg-8">
            <div class="card border mb-3">
                <div class="card-header bg-white py-2 d-flex justify-content-between align-items-center">
                    <span class="fw-semibold text-dark"><i class="bi bi-buildings me-2 text-primary"></i>Registered Companies</span>
                    <span class="badge bg-secondary-subtle text-secondary border"><?= count($companies) ?> Companies</span>
                </div>
                <div class="card-body p-0">
                    <div class="table-responsive">
                        <table class="table crm-table align-middle mb-0">
                            <thead>
                                <tr>
                                    <th style="width: 130px;">Company Code</th>
                                    <th>Company Name</th>
                                    <th>Target Database</th>
                                    <th style="width: 100px;">Status</th>
                                    <th style="width: 140px;">Created</th>
                                    <th style="width: 120px;" class="text-end">Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($companies as $comp): ?>
                                    <tr>
                                        <td><code class="fw-bold"><?= htmlspecialchars($comp['company_code']) ?></code></td>
                                        <td class="fw-medium text-dark"><?= htmlspecialchars($comp['company_name']) ?></td>
                                        <td><span class="font-monospace small text-muted"><?= htmlspecialchars($comp['db_name']) ?></span></td>
                                        <td>
                                            <span class="badge bg-<?= $comp['status']==='Active'?'success':($comp['status']==='Suspended'?'danger':'secondary') ?>-subtle text-dark border">
                                                <?= htmlspecialchars($comp['status']) ?>
                                            </span>
                                        </td>
                                        <td class="small text-muted font-monospace"><?= date('d M Y', strtotime($comp['created_at'])) ?></td>
                                        <td class="text-end">
                                            <form method="post" class="d-inline" onsubmit="return confirm('Change status for <?= htmlspecialchars($comp['company_code']) ?>?');">
                                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'] ?? '') ?>">
                                                <input type="hidden" name="sa_action" value="set_tenant_status">
                                                <input type="hidden" name="company_code" value="<?= htmlspecialchars($comp['company_code']) ?>">
                                                <?php if ($comp['status'] === 'Active'): ?>
                                                    <input type="hidden" name="status" value="Suspended">
                                                    <button type="submit" class="btn btn-outline-danger btn-sm py-0 px-2" title="Suspend Access">
                                                        <i class="bi bi-pause-fill"></i> Suspend
                                                    </button>
                                                <?php else: ?>
                                                    <input type="hidden" name="status" value="Active">
                                                    <button type="submit" class="btn btn-outline-success btn-sm py-0 px-2" title="Activate Access">
                                                        <i class="bi bi-play-fill"></i> Activate
                                                    </button>
                                                <?php endif; ?>
                                            </form>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>

        <div class="col-lg-4">
            <div class="card border">
                <div class="card-header bg-white py-2">
                    <span class="fw-semibold text-dark"><i class="bi bi-plus-circle me-2 text-primary"></i>Provision New Company</span>
                </div>
                <div class="card-body">
                    <form method="post">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'] ?? '') ?>">
                        <input type="hidden" name="sa_action" value="provision_tenant">

                        <div class="mb-3">
                            <label class="form-label small fw-semibold text-dark mb-1">Company Code <span class="text-danger">*</span></label>
                            <input type="text" name="company_code" class="form-control form-control-sm" placeholder="e.g. acme" required pattern="^[a-zA-Z0-9_\-]+$">
                            <div class="form-text small">Short unique slug for login and routing.</div>
                        </div>

                        <div class="mb-3">
                            <label class="form-label small fw-semibold text-dark mb-1">Company Name <span class="text-danger">*</span></label>
                            <input type="text" name="company_name" class="form-control form-control-sm" placeholder="e.g. Acme Corporation" required>
                        </div>

                        <div class="mb-3">
                            <label class="form-label small fw-semibold text-dark mb-1">Custom Database Name (Optional)</label>
                            <input type="text" name="custom_db" class="form-control form-control-sm" placeholder="Default: callnow_<company_code>">
                        </div>

                        <hr class="my-3">
                        <div class="small fw-semibold text-muted mb-2"><i class="bi bi-person-badge me-1"></i>Initial Admin User</div>

                        <div class="mb-2">
                            <label class="form-label small text-dark mb-1">Admin Full Name</label>
                            <input type="text" name="admin_name" class="form-control form-control-sm" placeholder="e.g. Acme Admin">
                        </div>

                        <div class="mb-2">
                            <label class="form-label small text-dark mb-1">Admin Email (Login ID)</label>
                            <input type="email" name="admin_email" class="form-control form-control-sm" placeholder="admin@acme.com">
                        </div>

                        <div class="mb-3">
                            <label class="form-label small text-dark mb-1">Admin Initial Password</label>
                            <input type="password" name="admin_password" class="form-control form-control-sm" placeholder="Initial password">
                        </div>

                        <button type="submit" class="btn btn-primary btn-sm w-100">
                            <i class="bi bi-database-add me-1"></i> Provision & Create Database
                        </button>
                    </form>
                </div>
            </div>
        </div>
    </div>
    <?php endif; ?>

</div>

<?php include __DIR__ . '/../../php_scripts/footer.php'; ?>
