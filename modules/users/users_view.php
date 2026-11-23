<?php
require_once __DIR__ . '/../../php_scripts/auth.php';
require_once __DIR__ . '/../../php_scripts/team_auth.php';

requirePermission('manage_users');

$search     = trim($_GET['search'] ?? '');
$status     = $_GET['status'] ?? '';
$role       = $_GET['role'] ?? '';
$team_id    = $_GET['team'] ?? '';
$manager_id = $_GET['manager'] ?? '';
$admin_id   = $_GET['admin'] ?? '';
$package    = $_GET['package'] ?? '';

$userRole = USER_ROLE;
$userId   = (int)USER_ID;
$userTeamId = defined('USER_TEAM_ID') ? (int)USER_TEAM_ID : null;

// Hierarchy Scope: filter users accessible by current role
$userScopeSql = getHierarchyUserFilterSQL($link, $userId, $userRole, 'u', 'ID', $userTeamId);
$where  = "WHERE 1=1 AND $userScopeSql";
$params = [];
$types  = "";

if ($search !== '') {
    $where .= " AND (u.NAME LIKE ? OR u.MOBILE LIKE ? OR u.LOGIN_ID LIKE ?)";
    $s = "%$search%";
    array_push($params, $s, $s, $s);
    $types .= "sss";
}
if ($status && in_array($status, ['Active','Inactive','Suspended'])) {
    $where .= " AND u.STATUS = ?";
    $params[] = $status;
    $types   .= "s";
}
if ($role) {
    $where .= " AND u.ROLE = ?";
    $params[] = $role;
    $types   .= "s";
}
if ($team_id !== '' && is_numeric($team_id)) {
    $where .= " AND u.TEAM_ID = ?";
    $params[] = $team_id;
    $types   .= "i";
}
if ($manager_id !== '' && is_numeric($manager_id)) {
    $where .= " AND u.manager_id = ?";
    $params[] = (int)$manager_id;
    $types   .= "i";
}
if ($admin_id !== '' && is_numeric($admin_id)) {
    $where .= " AND u.admin_id = ?";
    $params[] = (int)$admin_id;
    $types   .= "i";
}
if ($package) {
    $where .= " AND u.PACKAGE = ?";
    $params[] = $package;
    $types   .= "s";
}

$countSql = "SELECT COUNT(*) FROM " . tn('TBL_USERS') . " u $where";
$stmt = mysqli_prepare($link, $countSql);
if ($params) mysqli_stmt_bind_param($stmt, $types, ...$params);
mysqli_stmt_execute($stmt);
$totalRecords = mysqli_stmt_get_result($stmt)->fetch_row()[0];

$sql = "
    SELECT
        u.*,
        t.NAME as TEAM_NAME,
        mgr.NAME as MANAGER_NAME
    FROM " . tn('TBL_USERS') . " u
    LEFT JOIN " . tn('TBL_TEAMS') . " t ON u.TEAM_ID = t.ID
    LEFT JOIN " . tn('TBL_USERS') . " mgr ON u.manager_id = mgr.ID
    $where
    ORDER BY
        CASE WHEN u.STATUS = 'Active' THEN 0 ELSE 1 END,
        u.JOIN_DATE DESC, u.ID DESC
";

$stmt = mysqli_prepare($link, $sql);
$finalParams   = $params;

if (!empty($params)) {
    mysqli_stmt_bind_param($stmt, $types, ...$finalParams);
}
mysqli_stmt_execute($stmt);
$result = mysqli_stmt_get_result($stmt);

$usersList = [];
while ($row = mysqli_fetch_assoc($result)) {
    $usersList[] = $row;
}

$activeUsers = [];
$otherUsers  = [];
foreach ($usersList as $u) {
    if ($u['STATUS'] === 'Active') {
        $activeUsers[] = $u;
    } else {
        $otherUsers[] = $u;
    }
}

$accessibleUserIds = getAccessibleUserIds($link);
$accessibleUserList = !empty($accessibleUserIds) ? implode(',', array_map('intval', $accessibleUserIds)) : (string)$userId;

if ($userRole === 'Supervisor') {
    $allRoles = mysqli_fetch_all(mysqli_query($link, "SELECT DISTINCT ROLE FROM " . tn('TBL_USERS') . " WHERE ID IN ($accessibleUserList) AND ROLE IS NOT NULL ORDER BY ROLE"), MYSQLI_ASSOC);
} elseif ($userRole === 'Manager') {
    $allRoles = mysqli_fetch_all(mysqli_query($link, "SELECT DISTINCT ROLE FROM " . tn('TBL_USERS') . " WHERE ID IN ($accessibleUserList) AND ROLE IS NOT NULL AND ROLE NOT IN ('Super Admin', 'Admin') ORDER BY ROLE"), MYSQLI_ASSOC);
} else {
    $allRoles = mysqli_fetch_all(mysqli_query($link, "SELECT DISTINCT ROLE FROM " . tn('TBL_USERS') . " WHERE ROLE IS NOT NULL AND ROLE != 'Super Admin' ORDER BY ROLE"), MYSQLI_ASSOC);
}

$authTeamIds = getAuthorizedTeamIds($link, $userId, $userRole, $userTeamId);
if (isSuperAdmin()) {
    $allTeams = mysqli_fetch_all(mysqli_query($link, "SELECT ID, NAME FROM " . tn('TBL_TEAMS') . " ORDER BY NAME"), MYSQLI_ASSOC);
} elseif (!empty($authTeamIds)) {
    $authTeamList = implode(',', array_map('intval', $authTeamIds));
    $allTeams = mysqli_fetch_all(mysqli_query($link, "SELECT ID, NAME FROM " . tn('TBL_TEAMS') . " WHERE ID IN ($authTeamList) ORDER BY NAME"), MYSQLI_ASSOC);
} else {
    $allTeams = [];
}
$packages = mysqli_fetch_all(mysqli_query($link, "SELECT DISTINCT PACKAGE FROM " . tn('TBL_USERS') . " WHERE PACKAGE IS NOT NULL AND PACKAGE != '' ORDER BY PACKAGE"), MYSQLI_ASSOC);

$allManagers = [];
if (isSuperAdmin()) {
    $mgrRes = mysqli_query($link, "SELECT ID, NAME FROM " . tn('TBL_USERS') . " WHERE ROLE = 'Manager' AND STATUS = 'Active' ORDER BY NAME");
    if ($mgrRes) $allManagers = mysqli_fetch_all($mgrRes, MYSQLI_ASSOC);
} elseif (isAdmin()) {
    $mgrRes = mysqli_query($link, "SELECT ID, NAME FROM " . tn('TBL_USERS') . " WHERE ROLE = 'Manager' AND admin_id = $userId AND STATUS = 'Active' ORDER BY NAME");
    if ($mgrRes) $allManagers = mysqli_fetch_all($mgrRes, MYSQLI_ASSOC);
}

// All admins for admin filter dropdown
$allAdmins = [];
if (isSuperAdmin()) {
    $admRes = mysqli_query($link, "SELECT ID, NAME FROM " . tn('TBL_USERS') . " WHERE ROLE = 'Admin' AND STATUS = 'Active' ORDER BY NAME");
    if ($admRes) $allAdmins = mysqli_fetch_all($admRes, MYSQLI_ASSOC);
} elseif (isAdmin()) {
    $admRes = mysqli_query($link, "SELECT ID, NAME FROM " . tn('TBL_USERS') . " WHERE ID = $userId AND STATUS = 'Active'");
    if ($admRes) $allAdmins = mysqli_fetch_all($admRes, MYSQLI_ASSOC);
} elseif (isManager() || isSupervisor()) {
    $ua = mysqli_fetch_assoc(mysqli_query($link, "SELECT admin_id FROM " . tn('TBL_USERS') . " WHERE ID = $userId"));
    $admId = $ua['admin_id'] ?? null;
    if ($admId) {
        $admRes = mysqli_query($link, "SELECT ID, NAME FROM " . tn('TBL_USERS') . " WHERE ID = $admId AND STATUS = 'Active'");
        if ($admRes) $allAdmins = mysqli_fetch_all($admRes, MYSQLI_ASSOC);
    }
}

// Role description lookup
$roleDesc = [];
$rd = mysqli_query($link, "SELECT role_name, description FROM " . tn('TBL_ROLES'));
if ($rd) while ($r = mysqli_fetch_assoc($rd)) $roleDesc[$r['role_name']] = $r['description'];

$gtRes = mysqli_query($link, "SELECT COUNT(*) FROM " . tn('TBL_USERS') . " u WHERE $userScopeSql");
$globalTotal = ($gtRes && ($r = mysqli_fetch_row($gtRes))) ? (int)$r[0] : 0;
$taRes = mysqli_query($link, "SELECT COUNT(*) FROM " . tn('TBL_USERS') . " u WHERE STATUS='Active' AND $userScopeSql");
$totalActive = ($taRes && ($r = mysqli_fetch_row($taRes))) ? (int)$r[0] : 0;
$totalInactive = max(0, $globalTotal - $totalActive);
?>
<?php $pageTitle = 'User Management - CallNow CRM'; include __DIR__ . '/../../php_scripts/header.php'; ?>

<div class="container-fluid px-3 py-3">

    <!-- Zoho CRM Module Header -->
    <div class="module-header d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
        <div>
            <nav aria-label="breadcrumb">
                <ol class="breadcrumb mb-1">
                    <li class="breadcrumb-item"><a href="<?= url('dashboard.php') ?>">Home</a></li>
                    <li class="breadcrumb-item"><a href="<?= url('modules/users/teams_dashboard.php') ?>">Teams & Staff</a></li>
                    <li class="breadcrumb-item active" aria-current="page">User Accounts</li>
                </ol>
            </nav>
            <div class="d-flex align-items-center gap-2">
                <h1 class="page-title mb-0">User Directory</h1>
                <span class="badge bg-secondary-subtle text-secondary border"><?= number_format($totalRecords) ?> <?= $totalRecords === 1 ? 'User' : 'Users' ?><?= ($totalRecords !== $globalTotal) ? ' (Filtered)' : '' ?></span>
            </div>
            <p class="text-muted small mb-0">Manage agent logins, operational roles, team assignments, and calling permissions</p>
        </div>
            <div class="d-flex align-items-center gap-2">
                <a href="<?= url('modules/users/teams_dashboard.php') ?>" class="btn btn-outline-secondary btn-sm">
                    <i class="bi bi-diagram-3 me-1"></i> Teams Hub
                </a>
            <a href="<?= url('modules/users/users_add.php') ?>" class="btn btn-primary btn-sm">
                <i class="bi bi-person-plus me-1"></i> Add User
            </a>
        </div>
    </div>

    <!-- Metric KPI Strip -->
    <div class="row row-cols-2 row-cols-sm-3 row-cols-lg-5 g-3 mb-3">
        <div class="col">
            <div class="metric-card h-100">
                <div class="metric-label">Total Users</div>
                <div class="metric-value text-dark"><?= number_format($globalTotal) ?></div>
                <div class="text-muted small">Registered accounts</div>
            </div>
        </div>
        <div class="col">
            <div class="metric-card h-100">
                <div class="metric-label">Active Agents</div>
                <div class="metric-value text-success"><?= number_format($totalActive) ?></div>
                <div class="text-muted small">Ready to call</div>
            </div>
        </div>
        <div class="col">
            <div class="metric-card h-100">
                <div class="metric-label">Inactive / Suspended</div>
                <div class="metric-value text-danger"><?= number_format($totalInactive) ?></div>
                <div class="text-muted small">Access disabled</div>
            </div>
        </div>
        <div class="col">
            <div class="metric-card h-100">
                <div class="metric-label">System Roles</div>
                <div class="metric-value text-primary"><?= count($allRoles) ?></div>
                <div class="text-muted small">Defined privileges</div>
            </div>
        </div>
        <div class="col">
            <div class="metric-card h-100">
                <div class="metric-label">Operational Teams</div>
                <div class="metric-value text-secondary"><?= count($allTeams) ?></div>
                <div class="text-muted small">Organized units</div>
            </div>
        </div>
    </div>

    <!-- Filter Toolbar -->
    <div class="crm-card mb-3 p-3">
        <form method="GET" class="row g-2 align-items-end">
            <div class="col-12 col-md-4 col-xl-3">
                <label class="form-label small text-muted mb-1">Search User</label>
                <div class="input-group input-group-sm">
                    <span class="input-group-text bg-white"><i class="bi bi-search text-muted"></i></span>
                    <input type="text" name="search" class="form-control" placeholder="Name, Mobile or Login ID" value="<?= htmlspecialchars($search) ?>">
                </div>
            </div>
            <div class="col-6 col-sm-3 col-md-2 col-xl-2">
                <label class="form-label small text-muted mb-1">Status</label>
                <select name="status" class="form-select form-select-sm">
                    <option value="">All Statuses</option>
                    <option value="Active" <?= $status==='Active'?'selected':'' ?>>Active</option>
                    <option value="Inactive" <?= $status==='Inactive'?'selected':'' ?>>Inactive</option>
                    <option value="Suspended" <?= $status==='Suspended'?'selected':'' ?>>Suspended</option>
                </select>
            </div>
            <div class="col-6 col-sm-3 col-md-2 col-xl-2">
                <label class="form-label small text-muted mb-1">Role</label>
                <select name="role" class="form-select form-select-sm">
                    <option value="">All Roles</option>
                    <?php foreach($allRoles as $r): ?>
                        <option value="<?= htmlspecialchars($r['ROLE']) ?>" <?= $role===$r['ROLE']?'selected':'' ?>>
                            <?= htmlspecialchars($r['ROLE']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-6 col-sm-3 col-md-2 col-xl-2">
                <label class="form-label small text-muted mb-1">Team</label>
                <select name="team" class="form-select form-select-sm">
                    <option value="">All Teams</option>
                    <?php foreach($allTeams as $t): ?>
                        <option value="<?= (int)$t['ID'] ?>" <?= (string)$team_id===(string)$t['ID']?'selected':'' ?>>
                            <?= htmlspecialchars($t['NAME']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <?php if (!empty($allManagers)): ?>
            <div class="col-6 col-sm-3 col-md-2 col-xl-2">
                <label class="form-label small text-muted mb-1">Manager</label>
                <select name="manager" class="form-select form-select-sm">
                    <option value="">All Managers</option>
                    <?php foreach($allManagers as $m): ?>
                        <option value="<?= (int)$m['ID'] ?>" <?= (string)$manager_id===(string)$m['ID']?'selected':'' ?>>
                            <?= htmlspecialchars($m['NAME']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <?php endif; ?>
            <?php if (!empty($allAdmins)): ?>
            <div class="col-6 col-sm-3 col-md-2 col-xl-2">
                <label class="form-label small text-muted mb-1">Admin</label>
                <select name="admin" class="form-select form-select-sm">
                    <option value="">All Admins</option>
                    <?php foreach($allAdmins as $a): ?>
                        <option value="<?= (int)$a['ID'] ?>" <?= (string)$admin_id===(string)$a['ID']?'selected':'' ?>>
                            <?= htmlspecialchars($a['NAME']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <?php endif; ?>
            <div class="col-6 col-sm-3 col-md-2 col-xl-2">
                <label class="form-label small text-muted mb-1">Package</label>
                <select name="package" class="form-select form-select-sm">
                    <option value="">All Packages</option>
                    <?php foreach($packages as $p): ?>
                        <option value="<?= htmlspecialchars($p['PACKAGE']) ?>" <?= $package===$p['PACKAGE']?'selected':'' ?>>
                            <?= htmlspecialchars($p['PACKAGE']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-12 col-md-auto ms-md-auto">
                <div class="d-flex gap-2">
                    <button type="submit" class="btn btn-primary btn-sm px-3" title="Apply Filter">
                        <i class="bi bi-funnel me-1"></i> Filter
                    </button>
                    <?php if ($search !== '' || $status !== '' || $role !== '' || $team_id !== '' || $package !== ''): ?>
                        <a href="users_view.php" class="btn btn-outline-secondary btn-sm px-3" title="Clear Filters">
                            <i class="bi bi-x-lg me-1"></i> Reset
                        </a>
                    <?php endif; ?>
                </div>
            </div>
        </form>
    </div>

    <!-- Active Users Table -->
    <div class="crm-card mb-3">
        <div class="card-header bg-white py-2 px-3 border-bottom d-flex justify-content-between align-items-center">
            <div class="d-flex align-items-center gap-2">
                <span class="badge bg-success-subtle text-success p-1"><i class="bi bi-check-circle-fill"></i></span>
                <span class="fw-semibold text-dark">Active Users</span>
                <span class="badge bg-secondary-subtle text-secondary border"><?= count($activeUsers) ?></span>
            </div>
            <div class="text-muted small">Showing operational personnel</div>
        </div>
        <div class="card-body p-0">
            <?php if (empty($activeUsers)): ?>
                <div class="text-center text-muted py-5">
                    <i class="bi bi-people fs-2 d-block mb-2 text-secondary"></i>
                    No active users match your selected filter criteria.
                </div>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="table crm-table align-middle mb-0" id="usersTable">
                        <thead>
                            <tr>
                                <th>ID</th>
                                <th>User &amp; Database</th>
                                <th>Mobile</th>
                                <th>Login ID</th>
                                <th>Status</th>
                                <th>Joined</th>
                                <th>Role</th>
                                <th>Team</th>
                                <th>Limits &amp; Targets</th>
                                <th>Package</th>
                                <th class="text-end">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($activeUsers as $u): ?>
                                <tr>
                                    <td><span class="fw-semibold text-secondary font-monospace">#<?= $u['ID'] ?></span></td>
                                    <td>
                                        <div class="d-flex align-items-center gap-2">
                                            <div class="rounded-circle d-flex align-items-center justify-content-center fw-bold text-primary bg-primary-subtle flex-shrink-0" style="width: 32px; height: 32px; font-size: 0.8rem;">
                                                <?= strtoupper(substr($u['NAME'] ?? '?', 0, 2)) ?>
                                            </div>
                                            <div class="text-truncate" style="max-width: 180px;">
                                                <div class="fw-medium text-dark small text-truncate"><?= htmlspecialchars($u['NAME'] ?: '—') ?></div>
                                                <?php if (!empty($u['current_calling_db'])): ?>
                                                    <span class="badge <?= $u['current_calling_db'] === 'TEMPORARY' ? 'bg-warning-subtle text-warning border-warning' : 'bg-success-subtle text-success border-success' ?> border mt-0.5" style="font-size: 0.65rem;" title="<?= !empty($u['last_batch_at']) ? 'Last batch: ' . date('d M H:i', strtotime($u['last_batch_at'])) : '' ?>">
                                                        <i class="bi bi-database me-1"></i><?= htmlspecialchars($u['current_calling_db']) ?>
                                                    </span>
            <?php endif; ?>
                                            </div>
                                        </div>
                                    </td>
                                    <td><a href="tel:<?= $u['MOBILE'] ?>" class="text-decoration-none text-primary small font-monospace"><?= htmlspecialchars($u['MOBILE']) ?></a></td>
                                    <td><span class="small text-muted font-monospace"><?= htmlspecialchars($u['LOGIN_ID']) ?></span></td>
                                    <td><span class="badge bg-success-subtle text-success border"><i class="bi bi-circle-fill me-1" style="font-size: 0.4rem;"></i><?= $u['STATUS'] ?></span></td>
                                    <td><span class="small text-muted"><?= $u['JOIN_DATE'] ? date('d M Y', strtotime($u['JOIN_DATE'])) : '—' ?></span></td>
                                    <td><span class="badge bg-info-subtle text-primary border" title="<?= htmlspecialchars($roleDesc[$u['ROLE']] ?? '') ?>"><?= htmlspecialchars($u['ROLE'] ?: '—') ?></span></td>
                                    <td>
                                        <?php if ($u['TEAM_NAME']): ?>
                                            <span class="badge bg-primary-subtle text-primary border"><?= htmlspecialchars($u['TEAM_NAME']) ?></span>
                                        <?php else: ?>
                                            <span class="text-muted small">—</span>
                                        <?php endif; ?>
                                        <?php if (!empty($u['MANAGER_NAME'])): ?>
                                            <div class="small text-muted mt-0.5" title="Reporting Manager"><i class="bi bi-briefcase me-1"></i><?= htmlspecialchars($u['MANAGER_NAME']) ?></div>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <div class="small text-nowrap">
                                            <span class="badge bg-primary-subtle text-primary border" style="font-size:0.68rem;" title="Daily Calling Limit">
                                                <i class="bi bi-telephone me-1"></i><?= (int)($u['daily_calling_limit'] ?? 250) ?> calls
                                            </span>
                                        </div>
                                        <div class="small text-nowrap mt-1">
                                            <span class="badge bg-success-subtle text-success border" style="font-size:0.68rem;" title="Monthly Disbursement Limit">
                                                <i class="bi bi-cash me-1"></i>₹<?= number_format(((float)($u['monthly_disbursement_limit'] ?? 1500000))/100000, 1) ?>L
                                            </span>
                                        </div>
                                    </td>
                                    <td>
                                        <?php if ($u['PACKAGE']): ?>
                                            <span class="badge bg-secondary-subtle text-dark border"><?= htmlspecialchars($u['PACKAGE']) ?></span>
                                        <?php else: ?>
                                            <span class="text-muted small">—</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-end">
                                        <?php
                                        $canEditThisUser = false;
                                        if (isSuperAdmin()) {
                                            $canEditThisUser = true;
                                        } elseif ((int)$u['ID'] === (int)USER_ID) {
                                            $canEditThisUser = true;
                                        } elseif ((int)$u['ID'] !== 1 && !in_array($u['ROLE'], ['Super Admin', 'Admin'])) {
                                            if (canActorAssignRole(USER_ROLE, (string)$u['ROLE']) && canUserAccessTargetUser($link, (int)USER_ID, USER_ROLE, (int)$u['ID'])) {
                                                $canEditThisUser = true;
                                            }
                                        }
                                        ?>
                                        <?php if ($canEditThisUser): ?>
                                            <a href="<?= url('modules/users/users_add.php') ?>?ID=<?= $u['ID'] ?>" class="btn btn-sm btn-outline-secondary px-2 py-1" title="Edit User">
                                                <i class="bi bi-pencil-square"></i>
                                            </a>
                                        <?php else: ?>
                                            <span class="badge bg-light text-muted border" title="Protected Account">
                                                <i class="bi bi-shield-lock"></i>
                                            </span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </div>

    <!-- Inactive / Suspended Users Section -->
    <div class="crm-card mb-3">
        <div class="card-header bg-white py-2 px-3 border-bottom d-flex justify-content-between align-items-center">
            <div class="d-flex align-items-center gap-2">
                <span class="badge bg-danger-subtle text-danger p-1"><i class="bi bi-person-x-fill"></i></span>
                <span class="fw-semibold text-dark">Inactive & Suspended Users</span>
                <span class="badge bg-secondary-subtle text-secondary border"><?= count($otherUsers) ?></span>
            </div>
            <button class="btn btn-sm btn-outline-secondary py-0 px-2" type="button" data-bs-toggle="collapse" data-bs-target="#inactiveCollapse" aria-expanded="false" aria-controls="inactiveCollapse">
                <i class="bi bi-chevron-down me-1"></i> Toggle Section
            </button>
        </div>
        <div class="collapse" id="inactiveCollapse">
            <div class="card-body p-0">
                <?php if (empty($otherUsers)): ?>
                    <div class="text-center text-muted py-4">
                        <i class="bi bi-check2-circle fs-3 d-block mb-1 text-success"></i>
                        No inactive or suspended users found.
                    </div>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="table crm-table align-middle mb-0" id="usersTable-inactive">
                            <thead>
                                <tr>
                                    <th>ID</th>
                                    <th>User</th>
                                    <th>Mobile</th>
                                    <th>Login ID</th>
                                    <th>Status</th>
                                    <th>Joined</th>
                                    <th>Role</th>
                                    <th>Team</th>
                                    <th>Limits &amp; Targets</th>
                                    <th>Package</th>
                                    <th class="text-end">Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($otherUsers as $u): ?>
                                    <tr class="opacity-75">
                                        <td><span class="fw-semibold text-secondary font-monospace">#<?= $u['ID'] ?></span></td>
                                        <td>
                                            <div class="d-flex align-items-center gap-2">
                                                <div class="rounded-circle d-flex align-items-center justify-content-center fw-bold text-muted bg-light flex-shrink-0" style="width: 32px; height: 32px; font-size: 0.8rem;">
                                                    <?= strtoupper(substr($u['NAME'] ?? '?', 0, 2)) ?>
                                                </div>
                                                <div class="fw-medium text-dark small"><?= htmlspecialchars($u['NAME'] ?: '—') ?></div>
                                            </div>
                                        </td>
                                        <td><a href="tel:<?= $u['MOBILE'] ?>" class="text-decoration-none text-secondary small font-monospace"><?= htmlspecialchars($u['MOBILE']) ?></a></td>
                                        <td><span class="small text-muted font-monospace"><?= htmlspecialchars($u['LOGIN_ID']) ?></span></td>
                                        <td>
                                            <?php
                                            $stClass = 'bg-secondary-subtle text-secondary';
                                            if ($u['STATUS'] === 'Inactive')  $stClass = 'bg-danger-subtle text-danger';
                                            if ($u['STATUS'] === 'Suspended') $stClass = 'bg-warning-subtle text-warning';
                                            ?>
                                            <span class="badge <?= $stClass ?> border"><i class="bi bi-circle-fill me-1" style="font-size: 0.4rem;"></i><?= $u['STATUS'] ?></span>
                                        </td>
                                        <td><span class="small text-muted"><?= $u['JOIN_DATE'] ? date('d M Y', strtotime($u['JOIN_DATE'])) : '—' ?></span></td>
                                        <td><span class="badge bg-secondary-subtle text-secondary border"><?= htmlspecialchars($u['ROLE'] ?: '—') ?></span></td>
                                        <td>
                                            <?php if ($u['TEAM_NAME']): ?>
                                                <span class="badge bg-light text-dark border"><?= htmlspecialchars($u['TEAM_NAME']) ?></span>
                                            <?php else: ?>
                                                <span class="text-muted small">—</span>
                                            <?php endif; ?>
                                            <?php if (!empty($u['MANAGER_NAME'])): ?>
                                                <div class="small text-muted mt-0.5" title="Reporting Manager"><i class="bi bi-briefcase me-1"></i><?= htmlspecialchars($u['MANAGER_NAME']) ?></div>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <div class="small text-nowrap">
                                                <span class="badge bg-secondary-subtle text-secondary border" style="font-size:0.68rem;" title="Daily Calling Limit">
                                                    <i class="bi bi-telephone me-1"></i><?= (int)($u['daily_calling_limit'] ?? 250) ?> calls
                                                </span>
                                            </div>
                                            <div class="small text-nowrap mt-1">
                                                <span class="badge bg-secondary-subtle text-secondary border" style="font-size:0.68rem;" title="Monthly Disbursement Limit">
                                                    <i class="bi bi-cash me-1"></i>₹<?= number_format(((float)($u['monthly_disbursement_limit'] ?? 1500000))/100000, 1) ?>L
                                                </span>
                                            </div>
                                        </td>
                                        <td>
                                            <?php if ($u['PACKAGE']): ?>
                                                <span class="badge bg-light text-dark border"><?= htmlspecialchars($u['PACKAGE']) ?></span>
                                            <?php else: ?>
                                                <span class="text-muted small">—</span>
                                            <?php endif; ?>
                                        </td>
                                        <td class="text-end">
                                            <?php
                                            $canEditOther = false;
                                            if (isSuperAdmin()) {
                                                $canEditOther = true;
                                            } elseif ((int)$u['ID'] === (int)USER_ID) {
                                                $canEditOther = true;
                                            } elseif ((int)$u['ID'] !== 1 && !in_array($u['ROLE'], ['Super Admin', 'Admin'])) {
                                                if (canActorAssignRole(USER_ROLE, (string)$u['ROLE']) && canUserAccessTargetUser($link, (int)USER_ID, USER_ROLE, (int)$u['ID'])) {
                                                    $canEditOther = true;
                                                }
                                            }
                                            ?>
                                            <?php if ($canEditOther): ?>
                                                <a href="<?= url('modules/users/users_add.php') ?>?ID=<?= $u['ID'] ?>" class="btn btn-sm btn-outline-secondary px-2 py-1" title="Edit User">
                                                    <i class="bi bi-pencil-square"></i>
                                                </a>
                                            <?php else: ?>
                                                <span class="badge bg-light text-muted border" title="Protected Account">
                                                    <i class="bi bi-shield-lock"></i>
                                                </span>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<?php include __DIR__ . '/../../php_scripts/footer.php'; ?>

<script src="<?= vnd('dt/dataTables.min.js') ?>"></script>
<script src="<?= vnd('dt/dataTables.bootstrap5.min.js') ?>"></script>
<script src="<?= vnd('dt/buttons.min.js') ?>"></script>
<script src="<?= vnd('dt/buttons.bootstrap5.min.js') ?>"></script>
<script src="<?= vnd('dt/jszip.min.js') ?>"></script>
<script src="<?= vnd('dt/pdfmake.min.js') ?>"></script>
<script src="<?= vnd('dt/vfs_fonts.js') ?>"></script>
<script src="<?= vnd('dt/buttons.html5.min.js') ?>"></script>
<script src="<?= vnd('dt/buttons.print.min.js') ?>"></script>

<script>
const APP_BASE = <?= json_encode(APP_BASE) ?>;
const CSRF_TOKEN = <?= json_encode($_SESSION['csrf_token'] ?? '') ?>;

function initUsersTable(tableId) {
    if ($.fn.dataTable.isDataTable('#' + tableId)) {
        return $('#' + tableId).DataTable();
    }
    return $('#' + tableId).DataTable({
        processing: false,
        serverSide: false,
        searching: true,
        ordering: true,
        paging: true,
        pageLength: 50,
        lengthMenu: [[25, 50, 100, -1], [25, 50, 100, 'All']],
        destroy: true,
        dom: '<"p-2 d-flex flex-wrap justify-content-between align-items-center gap-2 border-bottom"<"d-flex align-items-center gap-2"lB><"ms-auto"f>>rt<"p-2 d-flex flex-wrap justify-content-between align-items-center gap-2 border-top"ip>',
        buttons: [
            { extend: 'copy', text: '<i class="bi bi-copy me-1"></i> Copy', className: 'btn btn-secondary btn-sm' },
            { extend: 'csv', text: '<i class="bi bi-file-earmark-spreadsheet me-1"></i> CSV', className: 'btn btn-secondary btn-sm', title: 'CallNow_Users_' + new Date().toISOString().slice(0,10) },
            { extend: 'excel', text: '<i class="bi bi-file-excel me-1"></i> Excel', className: 'btn btn-secondary btn-sm', title: 'CallNow_Users_' + new Date().toISOString().slice(0,10) },
            { extend: 'print', text: '<i class="bi bi-printer me-1"></i> Print', className: 'btn btn-secondary btn-sm' }
        ],
        language: {
            lengthMenu: "Show _MENU_",
            info: "Showing _START_ to _END_ of _TOTAL_ entries",
            paginate: {
                next: '<i class="bi bi-chevron-right"></i>',
                previous: '<i class="bi bi-chevron-left"></i>'
            }
        }
    });
}

$(document).ready(function() {
    initUsersTable('usersTable');

    var inactiveCollapse = document.getElementById('inactiveCollapse');
    if (inactiveCollapse) {
        inactiveCollapse.addEventListener('shown.bs.collapse', function () {
            setTimeout(function() {
                initUsersTable('usersTable-inactive');
            }, 100);
        });
    }
});
</script>
