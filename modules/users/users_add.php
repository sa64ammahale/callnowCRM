<?php
require_once __DIR__ . '/../../php_scripts/auth.php';
require_once __DIR__ . '/../../php_scripts/team_auth.php';
require_once __DIR__ . '/../../php_scripts/super_admin.php';

$isEdit = isset($_GET['ID']);
$userID = $isEdit ? intval($_GET['ID']) : 0;

requirePermission('manage_users');

if (!$isEdit) {
    $limitMsg = checkUserLimit($link, USER_ID);
    if ($limitMsg) {
        $_SESSION['access_denied_message'] = $limitMsg;
        appRedirect('dashboard');
    }
}

$Message = ""; 
$type = "";

if (isSuperAdmin()) {
    $teamsResult = mysqli_query($link, "SELECT ID, NAME FROM " . tn('TBL_TEAMS') . " ORDER BY NAME");
} else {
    $authTeamIds = getAuthorizedTeamIds($link, (int)USER_ID, USER_ROLE, defined('USER_TEAM_ID') ? (int)USER_TEAM_ID : null);
    if (!empty($authTeamIds)) {
        $tList = implode(',', array_map('intval', $authTeamIds));
        $teamsResult = mysqli_query($link, "SELECT ID, NAME FROM " . tn('TBL_TEAMS') . " WHERE ID IN ($tList) ORDER BY NAME");
    } else {
        $teamsResult = mysqli_query($link, "SELECT ID, NAME FROM " . tn('TBL_TEAMS') . " WHERE 1=0");
    }
}
$allTeams = mysqli_fetch_all($teamsResult, MYSQLI_ASSOC);

// Fetch dynamic roles from DB based on actor hierarchy
$allRoles = [];
if (isSuperAdmin()) {
    $ar = mysqli_query($link, "SELECT role_name, description FROM " . tn('TBL_ROLES') . " WHERE role_name != 'Super Admin' ORDER BY is_system DESC, id");
} elseif (isAdmin()) {
    $ar = mysqli_query($link, "SELECT role_name, description FROM " . tn('TBL_ROLES') . " WHERE role_name NOT IN ('Super Admin', 'Admin') ORDER BY is_system DESC, id");
} elseif (isManager()) {
    $ar = mysqli_query($link, "SELECT role_name, description FROM " . tn('TBL_ROLES') . " WHERE role_name IN ('Supervisor', 'Officer') ORDER BY is_system DESC, id");
} else {
    $ar = mysqli_query($link, "SELECT role_name, description FROM " . tn('TBL_ROLES') . " WHERE role_name = 'Officer' ORDER BY is_system DESC, id");
}
if ($ar) while ($a = mysqli_fetch_assoc($ar)) $allRoles[] = $a;

// Fetch available Admins and Managers for assignment
$allAdmins = [];
$allManagers = [];
if (isSuperAdmin()) {
    $admRes = mysqli_query($link, "SELECT ID, NAME, LOGIN_ID FROM " . tn('TBL_USERS') . " WHERE ROLE = 'Admin' AND STATUS = 'Active' ORDER BY NAME");
    if ($admRes) $allAdmins = mysqli_fetch_all($admRes, MYSQLI_ASSOC);

    $mgrRes = mysqli_query($link, "SELECT ID, NAME, LOGIN_ID, admin_id FROM " . tn('TBL_USERS') . " WHERE ROLE = 'Manager' AND STATUS = 'Active' ORDER BY NAME");
    if ($mgrRes) $allManagers = mysqli_fetch_all($mgrRes, MYSQLI_ASSOC);
} elseif (isAdmin()) {
    $mgrRes = mysqli_query($link, "SELECT ID, NAME, LOGIN_ID FROM " . tn('TBL_USERS') . " WHERE ROLE = 'Manager' AND admin_id = " . (int)USER_ID . " AND STATUS = 'Active' ORDER BY NAME");
    if ($mgrRes) $allManagers = mysqli_fetch_all($mgrRes, MYSQLI_ASSOC);
}

$editUser = null;
if ($isEdit) {
    $stmt = mysqli_prepare($link, "SELECT u.*, t.NAME as TEAM_NAME FROM " . tn('TBL_USERS') . " u LEFT JOIN " . tn('TBL_TEAMS') . " t ON u.TEAM_ID = t.ID WHERE u.ID = ?");
    mysqli_stmt_bind_param($stmt, "i", $userID);
    mysqli_stmt_execute($stmt);
    $result = mysqli_stmt_get_result($stmt);
    $editUser = mysqli_fetch_assoc($result);
    if (!$editUser) { header("Location: users_view.php"); exit; }
    if (!isSuperAdmin() && !canUserAccessTargetUser($link, (int)USER_ID, USER_ROLE, $userID)) {
        http_response_code(403);
        exit('Access denied');
    }
    // Protect system accounts from editing (allow self-edit)
    if ((int)$editUser['ID'] === 1 || $editUser['ROLE'] === ROLE_SUPER_ADMIN) {
        $_SESSION['error'] = 'System Administrator cannot be edited.';
        header('Location: users_view.php'); exit;
    }
    if (!isSuperAdmin() && $editUser['ROLE'] === ROLE_ADMIN && (int)$editUser['ID'] !== USER_ID) {
        $_SESSION['error'] = 'Other Admin accounts cannot be edited.';
        header('Location: users_view.php'); exit;
    }
}

$selectedBackOfficeManagerIds = ($isEdit && ($editUser['ROLE'] ?? '') === ROLE_BACK_OFFICE)
    ? getBackOfficeManagerIds($link, (int)$userID)
    : [];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['submit'])) {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        $Message = "Invalid session token";
        $type = "danger";
    } else {
        $name         = trim($_POST['name'] ?? '');
        $mobile       = trim($_POST['mobile'] ?? '');
        $login_id     = trim($_POST['username'] ?? '');
        $email_input  = trim($_POST['email'] ?? '');
        $email_addr   = ($email_input !== '') ? $email_input : null;
        $tenantCompany = $_SESSION['company_name'] ?? $_SESSION['company'] ?? null;
        if (!$tenantCompany && isset($link)) {
            $qSet = @$link->query("SELECT setting_value FROM " . tn('TBL_APP_SETTINGS') . " WHERE setting_key = 'company_name' LIMIT 1");
            if ($qSet && ($sRow = $qSet->fetch_assoc()) && !empty($sRow['setting_value'])) {
                $tenantCompany = $sRow['setting_value'];
            }
        }
        $company_name = trim($_POST['company_name'] ?? '');
        $company_name_db = ($company_name !== '') ? $company_name : ($tenantCompany ?: null);
        $password     = $_POST['password'] ?? '';
        $role         = $_POST['role'] ?? '';
        $team_id      = $_POST['team_id'] ?? '';
        $backOfficeManagerIds = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['back_office_manager_ids'] ?? [])))));
        $package      = trim($_POST['package'] ?? '');
        $status       = $_POST['status'] ?? 'Active';
        $daily_calling_limit = isset($_POST['daily_calling_limit']) && $_POST['daily_calling_limit'] !== '' ? max(0, (int)$_POST['daily_calling_limit']) : 250;
        $monthly_disbursement_limit = isset($_POST['monthly_disbursement_limit']) && $_POST['monthly_disbursement_limit'] !== '' ? max(0.0, (float)$_POST['monthly_disbursement_limit']) : 1500000.00;
        $company      = (!empty($editUser['COMPANY']) && $editUser['COMPANY'] !== 'CallNow') ? $editUser['COMPANY'] : ($tenantCompany ?: 'CallNow');
        $allowedRoles = array_column($allRoles, 'role_name');
        $allowedTeams = array_map('intval', array_column($allTeams, 'ID'));

        if ($isEdit && (int)$userID === (int)USER_ID) {
            $role = $editUser['ROLE'];
            $team_id = $editUser['TEAM_ID'];
        } elseif ($isEdit && isSupervisor() && (int)$userID !== (int)USER_ID) {
            $role = 'Officer';
            if (!empty($editUser['TEAM_ID'])) $team_id = $editUser['TEAM_ID'];
        } elseif (isSupervisor()) {
            $role = 'Officer';
            $allowedRoles = ['Officer'];
            if (!empty($allowedTeams) && (empty($team_id) || !in_array((int)$team_id, $allowedTeams, true))) {
                $team_id = (int)$allowedTeams[0];
            }
        } elseif (isManager()) {
            $allowedRoles = ['Supervisor', 'Officer'];
        }

        if ($role === 'Super Admin') {
            $Message = 'The system supports one Super Admin account only.';
        } elseif (!canActorAssignRole(USER_ROLE, $role) && !($isEdit && (int)$userID === (int)USER_ID)) {
            $Message = 'You do not have permission to create or assign the role: ' . htmlspecialchars($role);
        }

        $isTeamRequired = !in_array($role, ['Admin', 'Manager', 'Back Office'], true);
        if ($role === 'Back Office') {
            $team_id = '';
        }

        if (!preg_match("/^[a-zA-Z ]+$/", $name)) {
    $Message = "Invalid name (alphabetic characters only)";
    $fieldErrors['name'] = $Message;
}
        elseif (!preg_match("/^[6-9][0-9]{9}$/", $mobile)) $Message = "Invalid 10-digit mobile number";
        elseif (!filter_var($login_id, FILTER_VALIDATE_EMAIL)) $Message = "Invalid login email";
        elseif ($email_addr !== null && !filter_var($email_addr, FILTER_VALIDATE_EMAIL)) $Message = "Invalid alternate email";
        elseif (!$isEdit && strlen($password) < 6) $Message = "Password must be at least 6 characters";
        elseif (empty($role)) $Message = "Please select a system role";
        elseif ($isTeamRequired && empty($team_id)) $Message = "Please select an operational team";
        elseif (!in_array($role, $allowedRoles, true)) $Message = 'Invalid or unauthorized role';
        elseif (!empty($team_id) && !in_array((int)$team_id, $allowedTeams, true)) $Message = 'Invalid or unauthorized team';
        elseif (!in_array($status, ['Active', 'Inactive', 'Suspended'], true)) $Message = 'Invalid account status';
        elseif ($isEdit && !isSuperAdmin() && (getRoleHierarchyLevel((string)$editUser['ROLE']) > getRoleHierarchyLevel(USER_ROLE) || (getRoleHierarchyLevel((string)$editUser['ROLE']) === getRoleHierarchyLevel(USER_ROLE) && getNormalizedRole((string)$editUser['ROLE']) === getNormalizedRole(USER_ROLE))) && (int)$userID !== (int)USER_ID) $Message = 'You cannot change the status or profile of a user at your own or a higher hierarchy level.';
        elseif ($isEdit && $password !== '' && strlen($password) < 6) $Message = 'Password must be at least 6 characters';
        else {
            // Check 1: Mobile uniqueness
            $checkMob = mysqli_prepare($link, "SELECT ID FROM " . tn('TBL_USERS') . " WHERE MOBILE = ? AND ID != ? LIMIT 1");
            mysqli_stmt_bind_param($checkMob, "si", $mobile, $userID);
            mysqli_stmt_execute($checkMob);
            mysqli_stmt_store_result($checkMob);
            if (mysqli_stmt_num_rows($checkMob) > 0) {
                $Message = "Mobile number ($mobile) is already registered to another user.";
                $type = "warning";
            }
            mysqli_stmt_close($checkMob);

            // Check 2: Login ID uniqueness
            if (!$Message) {
                $checkLogin = mysqli_prepare($link, "SELECT ID FROM " . tn('TBL_USERS') . " WHERE (LOGIN_ID = ? OR EMAIL = ?) AND ID != ? LIMIT 1");
                mysqli_stmt_bind_param($checkLogin, "ssi", $login_id, $login_id, $userID);
                mysqli_stmt_execute($checkLogin);
                mysqli_stmt_store_result($checkLogin);
                if (mysqli_stmt_num_rows($checkLogin) > 0) {
                    $Message = "Login email ($login_id) is already registered in the system.";
                    $type = "warning";
                }
                mysqli_stmt_close($checkLogin);
            }

            // Check 3: Alternate Email uniqueness if provided
            if (!$Message && $email_addr !== null) {
                $checkEmail = mysqli_prepare($link, "SELECT ID FROM " . tn('TBL_USERS') . " WHERE (EMAIL = ? OR LOGIN_ID = ?) AND ID != ? LIMIT 1");
                mysqli_stmt_bind_param($checkEmail, "ssi", $email_addr, $email_addr, $userID);
                mysqli_stmt_execute($checkEmail);
                mysqli_stmt_store_result($checkEmail);
                if (mysqli_stmt_num_rows($checkEmail) > 0) {
                    $Message = "Alternate email ($email_addr) is already in use by another user.";
                    $type = "warning";
                }
                mysqli_stmt_close($checkEmail);
            }

            if (!$Message) {
                $teamIdInt = !empty($team_id) ? (int)$team_id : null;
                $teamInfo = $teamIdInt ? mysqli_fetch_assoc(mysqli_query($link, "SELECT SUPERVISOR_ID, MANAGER_ID, admin_id FROM " . tn('TBL_TEAMS') . " WHERE ID = $teamIdInt")) : null;
                $teamSupId = isSupervisor() ? (int)USER_ID : (!empty($teamInfo['SUPERVISOR_ID']) ? (int)$teamInfo['SUPERVISOR_ID'] : null);

                $creatorAdminId = null;
                $assignedManagerId = null;

                if (isSuperAdmin()) {
                    if ($role === 'Admin') {
                        $creatorAdminId = null;
                        $assignedManagerId = null;
                    } else {
                        $creatorAdminId = !empty($_POST['admin_id']) ? (int)$_POST['admin_id'] : (!empty($teamInfo['admin_id']) ? (int)$teamInfo['admin_id'] : null);
                        $assignedManagerId = !empty($_POST['manager_id']) ? (int)$_POST['manager_id'] : (!empty($teamInfo['MANAGER_ID']) ? (int)$teamInfo['MANAGER_ID'] : null);
                        if ($role === 'Manager') {
                            $assignedManagerId = null;
                        }
                        if ($assignedManagerId && !$creatorAdminId) {
                            $mRow = mysqli_fetch_assoc(mysqli_query($link, "SELECT admin_id FROM " . tn('TBL_USERS') . " WHERE ID = $assignedManagerId"));
                            if (!empty($mRow['admin_id'])) $creatorAdminId = (int)$mRow['admin_id'];
                        }
                    }
                } elseif (isAdmin()) {
                    $creatorAdminId = (int)USER_ID;
                    $assignedManagerId = !empty($_POST['manager_id']) ? (int)$_POST['manager_id'] : (!empty($teamInfo['MANAGER_ID']) ? (int)$teamInfo['MANAGER_ID'] : null);
                } elseif (isManager()) {
                    $uRow = mysqli_fetch_assoc(mysqli_query($link, "SELECT admin_id FROM " . tn('TBL_USERS') . " WHERE ID = " . (int)USER_ID));
                    $creatorAdminId = !empty($uRow['admin_id']) ? (int)$uRow['admin_id'] : null;
                    $assignedManagerId = (int)USER_ID;
                } elseif (isSupervisor()) {
                    $uRow = mysqli_fetch_assoc(mysqli_query($link, "SELECT admin_id, manager_id FROM " . tn('TBL_USERS') . " WHERE ID = " . (int)USER_ID));
                    $creatorAdminId = !empty($uRow['admin_id']) ? (int)$uRow['admin_id'] : null;
                    $assignedManagerId = !empty($uRow['manager_id']) ? (int)$uRow['manager_id'] : (!empty($teamInfo['MANAGER_ID']) ? (int)$teamInfo['MANAGER_ID'] : null);
                }

                if ($role === 'Back Office') {
                    $teamIdInt = null;
                    $teamInfo = null;
                    $teamSupId = null;
                    if (!empty($backOfficeManagerIds)) {
                        $assignedManagerId = $backOfficeManagerIds[0];
                    }
                    if ($assignedManagerId && !$creatorAdminId) {
                        $managerAdminStmt = mysqli_prepare($link, "SELECT admin_id FROM " . tn('TBL_USERS') . " WHERE ID = ? AND ROLE = 'Manager' LIMIT 1");
                        if ($managerAdminStmt) {
                            mysqli_stmt_bind_param($managerAdminStmt, 'i', $assignedManagerId);
                            mysqli_stmt_execute($managerAdminStmt);
                            $managerAdminResult = mysqli_stmt_get_result($managerAdminStmt);
                            $managerAdmin = $managerAdminResult ? mysqli_fetch_assoc($managerAdminResult) : null;
                            mysqli_stmt_close($managerAdminStmt);
                            $creatorAdminId = (int)($managerAdmin['admin_id'] ?? 0) ?: null;
                        }
                    }
                    if (!empty($backOfficeManagerIds) && !$creatorAdminId) {
                        $Message = 'Select a valid Admin branch before assigning Back Office manager access.';
                    } elseif (!empty($backOfficeManagerIds) && $creatorAdminId) {
                        $managerBranchStmt = mysqli_prepare($link, "SELECT 1 FROM " . tn('TBL_USERS') . " WHERE ID = ? AND ROLE = 'Manager' AND admin_id = ? LIMIT 1");
                        if ($managerBranchStmt) {
                            $managerInBranch = true;
                            foreach ($backOfficeManagerIds as $backOfficeManagerId) {
                                mysqli_stmt_bind_param($managerBranchStmt, 'ii', $backOfficeManagerId, $creatorAdminId);
                                mysqli_stmt_execute($managerBranchStmt);
                                $managerBranchResult = mysqli_stmt_get_result($managerBranchStmt);
                                if (!$managerBranchResult || !mysqli_fetch_assoc($managerBranchResult)) {
                                    $managerInBranch = false;
                                    break;
                                }
                            }
                            mysqli_stmt_close($managerBranchStmt);
                            if (!$managerInBranch) {
                                $Message = 'Back Office users can only be assigned to a Manager in the same company branch.';
                            }
                        }
                    }
                }

                if ($teamInfo && empty($teamInfo['admin_id']) && $creatorAdminId) {
                    @mysqli_query($link, "UPDATE " . tn('TBL_TEAMS') . " SET admin_id = " . (int)$creatorAdminId . " WHERE ID = $teamIdInt");
                    $teamInfo['admin_id'] = $creatorAdminId;
                }
                if ($teamInfo && empty($teamInfo['MANAGER_ID']) && $assignedManagerId && (isAdmin() || isSuperAdmin())) {
                    @mysqli_query($link, "UPDATE " . tn('TBL_TEAMS') . " SET MANAGER_ID = " . (int)$assignedManagerId . " WHERE ID = $teamIdInt");
                    $teamInfo['MANAGER_ID'] = $assignedManagerId;
                }

                if ($isTeamRequired && !$teamInfo) {
                    $Message = 'Selected team no longer exists.';
                } elseif ($teamInfo && $role !== 'Admin' && !isSuperAdmin() && empty($teamInfo['admin_id'])) {
                    $Message = 'Selected team does not have a valid Admin owner.';
                } elseif ($teamInfo && $role !== 'Admin' && !isSuperAdmin() && $creatorAdminId && !empty($teamInfo['admin_id']) && $creatorAdminId !== (int)$teamInfo['admin_id']) {
                    $Message = 'Selected team belongs to a different Admin hierarchy.';
                } elseif ($teamInfo && $role !== 'Manager' && $role !== 'Admin' && !empty($teamInfo['MANAGER_ID']) && !empty($assignedManagerId) && $assignedManagerId !== (int)$teamInfo['MANAGER_ID']) {
                    $Message = 'Selected manager does not own the selected team.';
                }

                if (!$Message) {
                    if ($isEdit) {
                        $sql = "UPDATE " . tn('TBL_USERS') . " SET NAME=?, MOBILE=?, LOGIN_ID=?, EMAIL=?, COMPANY_NAME=?, ROLE=?, TEAM_ID=?, supervisor_id=COALESCE(?, supervisor_id), manager_id=?, admin_id=?, PACKAGE=?, STATUS=?, COMPANY=?, daily_calling_limit=?, monthly_disbursement_limit=?";
                        $params = [$name, $mobile, $login_id, $email_addr, $company_name_db, $role, $teamIdInt, $teamSupId, $assignedManagerId, $creatorAdminId, $package, $status, $company, $daily_calling_limit, $monthly_disbursement_limit];
                        $types = "ssssssiiiisssid";

                        if (!empty($password)) {
                            $sql .= ", PASSWORD=?";
                            $params[] = password_hash($password, PASSWORD_DEFAULT);
                            $types .= "s";
                        }
                        $sql .= " WHERE ID=?";
                        $params[] = $userID;
                        $types .= "i";
                    } else {
                        $hashed = password_hash($password, PASSWORD_DEFAULT);
                        $sql = "INSERT INTO " . tn('TBL_USERS') . " (NAME, MOBILE, LOGIN_ID, EMAIL, COMPANY_NAME, PASSWORD, ROLE, TEAM_ID, supervisor_id, manager_id, admin_id, PACKAGE, STATUS, COMPANY, daily_calling_limit, monthly_disbursement_limit, JOIN_DATE)
                                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())";
                        $params = [$name, $mobile, $login_id, $email_addr, $company_name_db, $hashed, $role, $teamIdInt, $teamSupId, $assignedManagerId, $creatorAdminId, $package, $status, $company, $daily_calling_limit, $monthly_disbursement_limit];
                        $types = "sssssssiiiisssid";
                    }

                    $stmt = mysqli_prepare($link, $sql);
                    if ($stmt) {
                        mysqli_stmt_bind_param($stmt, $types, ...$params);
                        if (mysqli_stmt_execute($stmt)) {
                            $savedUserId = $isEdit ? (int)$userID : (int)mysqli_insert_id($link);
                            if ($role === 'Back Office') {
                                $clearTeam = mysqli_prepare($link, "UPDATE " . tn('TBL_USERS') . " SET TEAM_ID = NULL, supervisor_id = NULL WHERE ID = ?");
                                if ($clearTeam) {
                                    mysqli_stmt_bind_param($clearTeam, 'i', $savedUserId);
                                    mysqli_stmt_execute($clearTeam);
                                    mysqli_stmt_close($clearTeam);
                                }
                                $removeMaps = mysqli_prepare($link, "DELETE FROM " . tn('TBL_BACK_OFFICE_MANAGER_ACCESS') . " WHERE back_office_user_id = ?");
                                if ($removeMaps) {
                                    mysqli_stmt_bind_param($removeMaps, 'i', $savedUserId);
                                    mysqli_stmt_execute($removeMaps);
                                    mysqli_stmt_close($removeMaps);
                                }
                                if (!empty($backOfficeManagerIds)) {
                                    $map = mysqli_prepare($link, "INSERT IGNORE INTO " . tn('TBL_BACK_OFFICE_MANAGER_ACCESS') . " (back_office_user_id, manager_user_id, assigned_by) VALUES (?, ?, ?)");
                                    if ($map) {
                                        $actorId = (int)USER_ID;
                                        foreach ($backOfficeManagerIds as $backOfficeManagerId) {
                                            mysqli_stmt_bind_param($map, 'iii', $savedUserId, $backOfficeManagerId, $actorId);
                                            mysqli_stmt_execute($map);
                                        }
                                        mysqli_stmt_close($map);
                                    }
                                }
                            } elseif ($isEdit) {
                                $removeMaps = mysqli_prepare($link, "DELETE FROM " . tn('TBL_BACK_OFFICE_MANAGER_ACCESS') . " WHERE back_office_user_id = ?");
                                if ($removeMaps) {
                                    mysqli_stmt_bind_param($removeMaps, 'i', $savedUserId);
                                    mysqli_stmt_execute($removeMaps);
                                    mysqli_stmt_close($removeMaps);
                                }
                            }
                            $Message = $isEdit ? "User updated successfully!" : "New user created successfully!";
                            $type = "success";
                            if (!$isEdit) {
                                $_POST = [];
                                header("Location: users_view.php?created=1"); exit;
                            } else {
                                $refStmt = mysqli_prepare($link, "SELECT u.*, t.NAME as TEAM_NAME FROM " . tn('TBL_USERS') . " u LEFT JOIN " . tn('TBL_TEAMS') . " t ON u.TEAM_ID = t.ID WHERE u.ID = ?");
                                mysqli_stmt_bind_param($refStmt, "i", $userID);
                                mysqli_stmt_execute($refStmt);
                                $refRes = mysqli_stmt_get_result($refStmt);
                                $editUser = mysqli_fetch_assoc($refRes);
                                mysqli_stmt_close($refStmt);
                                $selectedTeamId = (string)($editUser['TEAM_ID'] ?? '');
                            }
                        } else {
                            $errno = mysqli_errno($link);
                            if ($errno === 1062) {
                                $Message = "A user with this mobile, login ID, or email already exists.";
                                $type = "warning";
                            } else {
                                $Message = "Database error: " . mysqli_error($link);
                                $type = "danger";
                            }
                        }
                        mysqli_stmt_close($stmt);
                    } else {
                        $Message = "Database error: " . mysqli_error($link);
                        $type = "danger";
                    }
                }
            }
        }
        if ($Message && $type !== "success") $type = $type ?: "danger";
    }
}
?>
<?php $pageTitle = ($isEdit ? 'Edit' : 'Add New') . ' User - CallNow CRM'; include __DIR__ . '/../../php_scripts/header.php'; ?>

<div class="container-fluid px-3 py-3" style="max-width: 1000px;">

    <!-- Breadcrumb + Header -->
    <div class="module-header d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
        <div>
            <nav aria-label="breadcrumb">
                <ol class="breadcrumb mb-1">
                    <li class="breadcrumb-item"><a href="<?= url('dashboard.php') ?>">Home</a></li>
                    <li class="breadcrumb-item"><a href="<?= url('modules/users/users_view.php') ?>">User Accounts</a></li>
                    <li class="breadcrumb-item active" aria-current="page"><?= $isEdit ? 'Edit User' : 'New User' ?></li>
                </ol>
            </nav>
            <div class="d-flex align-items-center gap-2">
                <h1 class="page-title mb-0">
                    <i class="bi <?= $isEdit ? 'bi-person-gear text-primary' : 'bi-person-plus text-primary' ?> me-2"></i>
                    <?= $isEdit ? 'Edit User Account' : 'Create New User' ?>
                </h1>
                <?php if ($isEdit): ?>
                    <span class="badge bg-secondary-subtle text-secondary border">ID: #<?= (int)$userID ?></span>
                <?php endif; ?>
            </div>
            <p class="text-muted small mb-0"><?= $isEdit ? 'Modify user details, credentials, and access configuration' : 'Set up a new telecalling agent or supervisor account' ?></p>
        </div>
        <div class="d-flex align-items-center gap-2">
            <a href="<?= url('modules/users/users_view.php') ?>" class="btn btn-outline-secondary btn-sm">
                <i class="bi bi-arrow-left me-1"></i> Back to Directory
            </a>
        </div>
    </div>

    <?php if (isset($_GET['created'])): ?>
        <div class="alert alert-success alert-dismissible fade show mb-3" role="alert">
            <i class="bi bi-check-circle-fill me-2"></i> New user created successfully!
            <button class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
    <?php endif; ?>

    <?php if ($Message): ?>
        <div class="alert alert-<?= htmlspecialchars($type ?: 'info'); ?> alert-dismissible fade show mb-3" role="alert">
            <i class="bi <?= $type === 'success' ? 'bi-check-circle-fill' : ($type === 'warning' ? 'bi-exclamation-triangle-fill' : 'bi-x-circle-fill') ?> me-2"></i>
            <?= htmlspecialchars($Message); ?>
            <button class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
    <?php endif; ?>

    <!-- User Form Card (natural-primary brand wash, no backend logic changes) -->
    <div class="crm-card natural-primary">
        <div class="card-header bg-white py-2 px-3 border-bottom d-flex justify-content-between align-items-center">
            <span class="fw-semibold text-dark">User Account Information</span>
            <span class="text-muted small"><span class="text-danger">*</span> Required fields</span>
        </div>
        <div class="card-body p-4">
            <form method="POST" novalidate>
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'] ?? '', ENT_QUOTES, 'UTF-8') ?>">

                <!-- 1. Personal Information -->
                <div class="mb-4">
                    <div class="d-flex align-items-center gap-2 pb-2 mb-3 border-bottom position-relative">
                        <i class="bi bi-person text-primary fs-5"></i>
                        <h6 class="fw-bold mb-0 text-dark">Personal Information</h6>
                    </div>
                    <div class="row g-3">
                        <div class="col-md-6" id="teamAssignWrap">
                            <label class="form-label small text-muted mb-1">Full Name <span class="text-danger">*</span></label>
                            <input type="text" name="name" class="form-control form-control-sm" placeholder="e.g. John Doe" value="<?= htmlspecialchars($editUser['NAME'] ?? '') ?>" required>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small text-muted mb-1">Mobile Number <span class="text-danger">*</span></label>
                            <input type="text" name="mobile" class="form-control form-control-sm font-monospace" placeholder="10-digit mobile number" pattern="[6-9][0-9]{9}" value="<?= htmlspecialchars($editUser['MOBILE'] ?? '') ?>" required>
                        </div>
                    </div>
                </div>

                <!-- 2. Account & Credentials -->
                <div class="mb-4">
                    <div class="d-flex align-items-center gap-2 pb-2 mb-3 border-bottom position-relative">
                        <i class="bi bi-shield-lock text-primary fs-5"></i>
                        <h6 class="fw-bold mb-0 text-dark">Account Credentials</h6>
                    </div>
                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label small text-muted mb-1">Login ID (Email) <span class="text-danger">*</span></label>
                            <input type="email" name="username" class="form-control form-control-sm" placeholder="e.g. agent@company.com" value="<?= htmlspecialchars($editUser['LOGIN_ID'] ?? '') ?>" required>
                            <div class="text-muted small mt-1">Used as primary username for portal sign-in</div>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small text-muted mb-1">
                                Password <?= !$isEdit ? '<span class="text-danger">*</span>' : '<span class="text-muted">(leave blank to keep current)</span>' ?>
                            </label>
                            <div class="input-group input-group-sm">
                                <input type="password" name="password" id="passField" class="form-control" placeholder="Min. 6 characters" <?= !$isEdit ? 'required' : '' ?> minlength="6">
                                <button type="button" class="btn btn-outline-secondary" onclick="togglePass()" id="passToggle">
                                    <i class="bi bi-eye"></i>
                                </button>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small text-muted mb-1">Alternate Email <span class="text-muted">(Optional)</span></label>
                            <input type="email" name="email" class="form-control form-control-sm" placeholder="e.g. backup@email.com" value="<?= htmlspecialchars($editUser['EMAIL'] ?? '') ?>">
                            <div class="text-muted small mt-1">Optional secondary notification address</div>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small text-muted mb-1">Company / Branch Name <span class="text-muted">(Optional)</span></label>
                            <input type="text" name="company_name" class="form-control form-control-sm" placeholder="<?= htmlspecialchars($_SESSION['company_name'] ?? 'Company or Branch Name') ?>" value="<?= htmlspecialchars($editUser['COMPANY_NAME'] ?? ($isEdit ? '' : ($_SESSION['company_name'] ?? ''))) ?>">
                        </div>
                    </div>
                </div>

                <!-- 3. Role & Team Assignment -->
                <div class="mb-4">
                    <div class="d-flex align-items-center gap-2 pb-2 mb-3 border-bottom position-relative">
                        <i class="bi bi-diagram-3 text-primary fs-5"></i>
                        <h6 class="fw-bold mb-0 text-dark">Role &amp; Team Assignment</h6>
                    </div>
                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label small text-muted mb-1">System Role <span class="text-danger">*</span></label>
                            <?php if ($isEdit && (int)$userID === (int)USER_ID): ?>
                                <input type="hidden" name="role" value="<?= htmlspecialchars($editUser['ROLE']) ?>">
                                <div class="form-control form-control-sm bg-light text-muted">
                                    <i class="bi bi-shield-check me-1 text-primary"></i><?= htmlspecialchars($editUser['ROLE']) ?> (Self - Locked)
                                </div>
                            <?php elseif ($isEdit && isSupervisor() && (int)$userID !== (int)USER_ID): ?>
                                <input type="hidden" name="role" value="Officer">
                                <div class="form-control form-control-sm bg-light text-muted">
                                    <i class="bi bi-person-badge me-1 text-primary"></i>Officer (Telecalling Staff)
                                </div>
                            <?php elseif (count($allRoles) > 1): ?>
                                <div class="searchable-select-wrap" id="roleSelectWrap">
                                    <input type="text" class="form-control form-control-sm searchable-input" placeholder="Search roles..." autocomplete="off">
                                    <select name="role" id="roleSelect" class="form-select form-select-sm d-none" required>
                                        <option value="">-- Select Role --</option>
                                        <?php foreach ($allRoles as $r): ?>
                                            <?php $sel = ($editUser['ROLE'] ?? '') === $r['role_name'] ? 'selected' : ''; ?>
                                            <option value="<?= htmlspecialchars($r['role_name']) ?>" data-label="<?= htmlspecialchars($r['role_name']) ?>" <?= $sel ?>>
                                                <?= htmlspecialchars($r['role_name']) ?>
                                                <?= $r['description'] ? '— ' . htmlspecialchars($r['description']) : '' ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                    <div class="searchable-list" id="roleSelectList"></div>
                                </div>
                            <?php else: ?>
                                <?php $onlyRole = !empty($allRoles) ? $allRoles[0]['role_name'] : ($editUser['ROLE'] ?? 'Officer'); ?>
                                <input type="hidden" name="role" value="<?= htmlspecialchars($onlyRole) ?>">
                                <div class="form-control form-control-sm bg-light text-muted">
                                    <i class="bi bi-person-badge me-1 text-primary"></i><?= htmlspecialchars($onlyRole) ?> (Telecalling Staff)
                                </div>
                            <?php endif; ?>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small text-muted mb-1">Operational Team <span class="text-danger" id="teamRequiredStar">*</span> <span class="text-muted d-none" id="teamOptionalHint">(Optional for Admin / Manager)</span></label>
                            <?php 
                            $selectedTeamId = $editUser['TEAM_ID'] ?? (!empty($allTeams) ? $allTeams[0]['ID'] : (defined('USER_TEAM_ID') ? USER_TEAM_ID : ''));
                            $isSupervisorSingleTeam = (isSupervisor() && count($allTeams) <= 1);
                            ?>
                            <?php if ($isEdit && (int)$userID === (int)USER_ID): ?>
                                <input type="hidden" name="team_id" value="<?= (int)$selectedTeamId ?>">
                                <div class="form-control form-control-sm bg-light text-muted">
                                    <i class="bi bi-diagram-3 me-1 text-primary"></i><?= htmlspecialchars($editUser['TEAM_NAME'] ?? 'Current Team') ?> (Self - Locked)
                                </div>
                            <?php elseif ($isSupervisorSingleTeam && !empty($allTeams)): ?>
                                <input type="hidden" name="team_id" value="<?= (int)$allTeams[0]['ID'] ?>">
                                <div class="form-control form-control-sm bg-light text-muted">
                                    <i class="bi bi-diagram-3 me-1 text-primary"></i><?= htmlspecialchars($allTeams[0]['NAME']) ?>
                                </div>
                                <div class="text-muted small mt-1">Assigned directly to your supervisor team</div>
                            <?php else: ?>
                                <div class="searchable-select-wrap" id="teamSelectWrap">
                                    <input type="text" class="form-control form-control-sm searchable-input" placeholder="Search teams..." autocomplete="off">
                                    <select name="team_id" id="teamSelect" class="form-select form-select-sm d-none">
                                        <option value="">-- Select Team --</option>
                                        <?php foreach($allTeams as $t): ?>
                                            <option value="<?= (int)$t['ID'] ?>" data-label="<?= htmlspecialchars($t['NAME']) ?>" <?= ((string)$selectedTeamId === (string)$t['ID']) ? 'selected' : '' ?>>
                                                <?= htmlspecialchars($t['NAME']) ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                    <div class="searchable-list" id="teamSelectList"></div>
                                </div>
                            <?php endif; ?>
                        </div>

                        <?php if (isSuperAdmin() && !empty($allAdmins)): ?>
                            <div class="col-md-6" id="adminAssignWrap">
                                <label class="form-label small text-muted mb-1">Assigned Admin <span class="text-muted">(Branch Owner)</span></label>
                                <div class="searchable-select-wrap" id="adminSelectWrap">
                                    <input type="text" class="form-control form-control-sm searchable-input" placeholder="Search admins..." autocomplete="off">
                                    <select name="admin_id" id="adminSelect" class="form-select form-select-sm d-none">
                                        <option value="">-- Direct Super Admin / Unassigned --</option>
                                        <?php foreach ($allAdmins as $adm): ?>
                                            <option value="<?= (int)$adm['ID'] ?>" data-label="<?= htmlspecialchars($adm['NAME']) ?> (<?= htmlspecialchars($adm['LOGIN_ID']) ?>)" <?= ((int)($editUser['admin_id'] ?? 0) === (int)$adm['ID']) ? 'selected' : '' ?>>
                                                <?= htmlspecialchars($adm['NAME']) ?> (<?= htmlspecialchars($adm['LOGIN_ID']) ?>)
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                    <div class="searchable-list" id="adminSelectList"></div>
                                </div>
                            </div>
                        <?php endif; ?>

                        <?php if ((isSuperAdmin() || isAdmin()) && !empty($allManagers)): ?>
                            <div class="col-md-6" id="managerAssignWrap">
                                <label class="form-label small text-muted mb-1">Assigned Manager</label>
                                <div class="searchable-select-wrap" id="managerSelectWrap">
                                    <input type="text" class="form-control form-control-sm searchable-input" placeholder="Search managers..." autocomplete="off">
                                    <select name="manager_id" id="managerSelect" class="form-select form-select-sm d-none">
                                        <option value="">-- No Direct Manager / Team Default --</option>
                                        <?php foreach ($allManagers as $mgr): ?>
                                            <option value="<?= (int)$mgr['ID'] ?>" data-label="<?= htmlspecialchars($mgr['NAME']) ?> (<?= htmlspecialchars($mgr['LOGIN_ID']) ?>)" <?= ((int)($editUser['manager_id'] ?? 0) === (int)$mgr['ID']) ? 'selected' : '' ?>>
                                                <?= htmlspecialchars($mgr['NAME']) ?> (<?= htmlspecialchars($mgr['LOGIN_ID']) ?>)
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                    <div class="searchable-list" id="managerSelectList"></div>
                                </div>
                            </div>
                            <div class="col-md-6 d-none" id="backOfficeManagerAssignWrap">
                                <label class="form-label small text-muted mb-1">Manager Branch Access</label>
                                <div class="searchable-select-wrap" id="backOfficeManagerSelectWrap">
                                    <input type="text" class="form-control form-control-sm searchable-input" placeholder="Search managers..." autocomplete="off">
                                    <select name="back_office_manager_ids[]" id="backOfficeManagerSelect" class="form-select form-select-sm d-none" multiple size="5">
                                        <?php foreach ($allManagers as $mgr): ?>
                                            <option value="<?= (int)$mgr['ID'] ?>" data-label="<?= htmlspecialchars($mgr['NAME']) ?> (<?= htmlspecialchars($mgr['LOGIN_ID']) ?>)" <?= in_array((int)$mgr['ID'], $selectedBackOfficeManagerIds, true) ? 'selected' : '' ?>>
                                                <?= htmlspecialchars($mgr['NAME']) ?> (<?= htmlspecialchars($mgr['LOGIN_ID']) ?>)
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                    <div class="searchable-list" id="backOfficeManagerSelectList"></div>
                                    <div class="form-text">Select one or more Managers. Back Office users are not assigned to a team or supervisor.</div>
                                </div>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>

                <!-- 4. Operational Configuration -->
                <div class="mb-4">
                    <div class="d-flex align-items-center gap-2 pb-2 mb-3 border-bottom position-relative">
                        <i class="bi bi-sliders text-primary fs-5"></i>
                        <h6 class="fw-bold mb-0 text-dark">Operational Configuration</h6>
                    </div>
                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label small text-muted mb-1">Package Tier <span class="text-muted">(Optional)</span></label>
                            <input type="text" name="package" class="form-control form-control-sm" placeholder="e.g. Standard, Premium, Enterprise" value="<?= htmlspecialchars($editUser['PACKAGE'] ?? ($isEdit ? '' : 'Standard')) ?>">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small text-muted mb-1">Account Status</label>
                            <select name="status" id="statusSelect" class="form-select form-select-sm">
                                <option value="Active" <?= ($editUser['STATUS'] ?? '')=='Active'?'selected':'' ?>>Active (Enabled)</option>
                                <option value="Inactive" <?= ($editUser['STATUS'] ?? '')=='Inactive'?'selected':'' ?>>Inactive (Deactivated)</option>
                                <option value="Suspended" <?= ($editUser['STATUS'] ?? '')=='Suspended'?'selected':'' ?>>Suspended (Access Blocked)</option>
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small text-muted mb-1">Daily Calling Limit (Connected Calls) <span class="text-danger">*</span></label>
                            <div class="input-group input-group-sm">
                                <span class="input-group-text"><i class="bi bi-telephone-outbound text-primary"></i></span>
                                <input type="number" min="0" step="1" name="daily_calling_limit" class="form-control" value="<?= htmlspecialchars((string)($editUser['daily_calling_limit'] ?? 250)) ?>" required>
                                <span class="input-group-text">calls/day</span>
                            </div>
                            <div class="text-muted fs-xs mt-1">Default: 250 connected calls/day. Synced to Mobile App.</div>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small text-muted mb-1">Monthly Disbursement Limit <span class="text-danger">*</span></label>
                            <div class="input-group input-group-sm">
                                <span class="input-group-text">₹</span>
                                <input type="number" min="0" step="1000" name="monthly_disbursement_limit" class="form-control" value="<?= htmlspecialchars((string)($editUser['monthly_disbursement_limit'] ?? 1500000)) ?>" required>
                                <span class="input-group-text">INR/mo</span>
                            </div>
                            <div class="text-muted fs-xs mt-1">Default: ₹15,00,000 (15 Lakhs). Synced to Mobile App.</div>
                        </div>
                    </div>
                </div>

                <!-- Form Action Buttons -->
                <div class="d-flex justify-content-end gap-2 pt-3 border-top">
                    <a href="<?= url('modules/users/users_view.php') ?>" class="btn btn-outline-secondary btn-sm px-3">
                        Cancel
                    </a>
                    <button type="submit" name="submit" class="btn btn-primary btn-sm px-4">
                        <i class="bi <?= $isEdit ? 'bi-check-lg' : 'bi-person-plus' ?> me-1"></i>
                        <?= $isEdit ? 'Save Changes' : 'Create Account' ?>
                    </button>
                </div>

            </form>
        </div>
    </div>
</div>

<?php include __DIR__ . '/../../php_scripts/footer.php'; ?>

<script>
function togglePass() {
    var f = document.getElementById('passField');
    var t = document.getElementById('passToggle');
    if (f.type === 'password') {
        f.type = 'text';
        t.innerHTML = '<i class="bi bi-eye-slash"></i>';
    } else {
        f.type = 'password';
        t.innerHTML = '<i class="bi bi-eye"></i>';
    }
}

/* ---- Searchable select (vanilla, no new deps; keeps underlying <select> POST values unchanged) ---- */
(function() {
    function initSearchable(wrapId, inputId, listId, selectId, multi) {
        var wrap = document.getElementById(wrapId);
        if (!wrap) return;
        var input = wrap.querySelector('.searchable-input');
        var list = wrap.querySelector('.searchable-list');
        var select = wrap.querySelector('select');
        if (!input || !list || !select) return;
        var options = Array.from(select.options);
        var selectedVals = multi ? Array.from(select.selectedOptions).map(function(o){ return o.value; }) : (select.value || '');

        function render(filter) {
            list.innerHTML = '';
            var anyShown = false;
            options.forEach(function(opt) {
                if (opt.value === '' && !multi) return;
                var label = opt.dataset.label || opt.text;
                if (filter && label.toLowerCase().indexOf(filter.toLowerCase()) === -1) return;
                anyShown = true;
                var item = document.createElement('div');
                item.className = 'searchable-option' + (selectedVals.indexOf(opt.value) !== -1 ? ' selected' : '') + (opt.disabled ? ' disabled' : '');
                item.setAttribute('data-value', opt.value);
                item.title = label;
                item.innerHTML = '<span class="opt-label">' + escapeHtml(label) + '</span>' + (selectedVals.indexOf(opt.value) !== -1 ? '<i class="bi bi-check2 opt-check"></i>' : '');
                item.onclick = function(e) {
                    e.preventDefault();
                    e.stopPropagation();
                    if (opt.disabled) return;
                    if (multi) {
                        opt.selected = !opt.selected;
                        selectedVals = Array.from(select.selectedOptions).map(function(o){ return o.value; });
                    } else {
                        select.value = opt.value;
                        input.value = label;
                        selectedVals = [opt.value];
                    }
                    list.classList.remove('open');
                    input.focus();
                    syncTeamRequirement();
                };
                list.appendChild(item);
            });
            if (!anyShown) {
                var empty = document.createElement('div');
                empty.className = 'searchable-option disabled text-muted';
                empty.textContent = 'No matches';
                list.appendChild(empty);
            }
        }

        input.addEventListener('input', function() { render(input.value); list.classList.add('open'); });
        input.addEventListener('focus', function() { render(input.value); list.classList.add('open'); });
        input.addEventListener('click', function(e){ e.stopPropagation(); list.classList.add('open'); });
        document.addEventListener('click', function(e) {
            if (!wrap.contains(e.target)) list.classList.remove('open');
        });
        input.addEventListener('keydown', function(e) {
            if (e.key === 'Escape') list.classList.remove('open');
            if (e.key === 'Enter') { e.preventDefault(); list.classList.remove('open'); }
        });
        render('');
    }

    function escapeHtml(t) {
        var d = document.createElement('div');
        d.appendChild(document.createTextNode(t));
        return d.innerHTML;
    }

    initSearchable('roleSelectWrap', null, 'roleSelectList', 'roleSelect', false);
    initSearchable('teamSelectWrap', null, 'teamSelectList', 'teamSelect', false);
    initSearchable('adminSelectWrap', null, 'adminSelectList', 'adminSelect', false);
    initSearchable('managerSelectWrap', null, 'managerSelectList', 'managerSelect', false);
    initSearchable('backOfficeManagerSelectWrap', null, 'backOfficeManagerSelectList', 'backOfficeManagerSelect', true);

    /* role -> team requirement sync (existing behavior preserved) */
    (function() {
        var roleSel = document.getElementById('roleSelect');
        var star = document.getElementById('teamRequiredStar');
        var hint = document.getElementById('teamOptionalHint');
        var teamWrap = document.getElementById('teamAssignWrap');
        var teamSel = document.getElementById('teamSelect');
        var managerWrap = document.getElementById('managerAssignWrap');
        var managerSel = document.getElementById('managerSelect');
        var backOfficeManagerWrap = document.getElementById('backOfficeManagerAssignWrap');
        var backOfficeManagerSel = document.getElementById('backOfficeManagerSelect');
        if (!roleSel || !star || !hint) return;
        function syncTeamRequirement() {
            var isBackOffice = roleSel.value === 'Back Office';
            var optional = roleSel.value === 'Admin' || roleSel.value === 'Manager' || isBackOffice;
            star.classList.toggle('d-none', optional);
            hint.textContent = isBackOffice ? '(Not used for Back Office)' : '(Optional for Admin / Manager)';
            hint.classList.toggle('d-none', !optional);
            if (teamWrap) teamWrap.classList.toggle('d-none', isBackOffice);
            if (teamSel) teamSel.disabled = isBackOffice;
            if (managerWrap) managerWrap.classList.toggle('d-none', isBackOffice);
            if (managerSel) managerSel.disabled = isBackOffice;
            if (backOfficeManagerWrap) backOfficeManagerWrap.classList.toggle('d-none', !isBackOffice);
            if (backOfficeManagerSel) backOfficeManagerSel.disabled = !isBackOffice;
        }
        roleSel.addEventListener('change', syncTeamRequirement);
        syncTeamRequirement();
    })();
})();
</script>

<style>
/* Searchable select drop-down styling (app theme) */
.searchable-select-wrap { position: relative; width: 100%; }
.searchable-list {
    position: absolute; z-index: 1055; max-height: 240px; overflow-y: auto;
    border: 1px solid #E2E8F0; border-top: none; border-radius: 0 0 8px 8px;
    background: #FFFFFF; box-shadow: 0 8px 24px rgba(15,23,42,0.08); display: none;
    margin-top: 2px;
}
.searchable-list.open { display: block; }
.searchable-option {
    padding: 6px 10px; cursor: pointer; font-size: 0.875rem; color: var(--text-secondary);
    display: flex; align-items: center; justify-content: space-between;
}
.searchable-option:hover { background: #FAF5FF; color: #6D45F9; }
.searchable-option.selected { background: #F0E7FF; color: #5B21B6; font-weight: 600; }
.searchable-option.disabled { color: #94A3B8; cursor: not-allowed; opacity: 0.6; }
.searchable-option .opt-check { color: #5B21B6; }
</style>
