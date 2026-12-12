<?php
require_once __DIR__ . '/../../php_scripts/auth.php';
require_once __DIR__ . '/../../php_scripts/team_auth.php';
require_once __DIR__ . '/../../php_scripts/permissions.php';
requireRole('Admin');
requirePermission('manage_settings');
seedExportDbPermission($link);

$msg = '';
$msg_type = '';
$tab = $_GET['tab'] ?? 'role_perms';
$selectedRole = $_GET['role'] ?? null;
$selectedUser = isset($_GET['user']) ? (int)$_GET['user'] : null;
$selectedBackOffice = isset($_GET['back_office_user']) ? (int)$_GET['back_office_user'] : null;
$canManageBackOfficeAssignments = isSuperAdmin() || isAdmin();

// ─── Handle POST actions ───
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        $msg = 'Invalid session token';
        $msg_type = 'danger';
    } else {
        $action = $_POST['pm_action'] ?? '';

        $previousReportMode = (new mysqli_driver())->report_mode;
        mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
        try {
            $link->begin_transaction();
            if (in_array($action, ['save_user_perms', 'clear_user_perms', 'assign_role'], true)) {
                $uid = (int)($_POST['user_id'] ?? 0);
                $targetStmt = $link->prepare("SELECT ROLE, admin_id FROM " . tn('TBL_USERS') . " WHERE ID = ? FOR UPDATE");
                $targetStmt->bind_param('i', $uid);
                $targetStmt->execute();
                $target = $targetStmt->get_result()->fetch_assoc();
                $targetStmt->close();
                $assigningBackOffice = $action === 'assign_role' && getNormalizedRole((string)($_POST['role'] ?? '')) === 'Back Office';
                if (!$target || $uid === 1 || getNormalizedRole($target['ROLE']) === ROLE_SUPER_ADMIN
                    || (!isSuperAdmin() && getNormalizedRole($target['ROLE']) === ROLE_ADMIN) || !canUserAccessTargetUser($link, (int)USER_ID, USER_ROLE, $uid)
                    || ((getNormalizedRole($target['ROLE']) === 'Back Office' || $assigningBackOffice) && !ownsBackOfficeBranch($target))) {
                    http_response_code(403);
                    exit('Access denied for this user.');
                }
            }

            // Role permission matrix
            if ($action === 'save_role_perms') {
                $role = $_POST['role'] ?? '';
                if (getNormalizedRole($role) === 'Back Office') {
                    http_response_code(403);
                    exit('Manage Back Office permissions per user in the owning branch.');
                }
                if (getNormalizedRole($role) === ROLE_SUPER_ADMIN || (!isSuperAdmin() && getNormalizedRole($role) === ROLE_ADMIN)) {
                    $msg = 'Access denied: Admin-level roles can only be modified by Super Admin.';
                    $msg_type = 'danger';
                    http_response_code(403);
                    exit($msg);
                }
                $cs = $link->prepare("SELECT role_name FROM " . tn('TBL_ROLES') . " WHERE BINARY role_name = ? FOR UPDATE");
                $cs->bind_param('s', $role);
                $cs->execute();
                if (!$cs->get_result()->fetch_assoc()) {
                    $msg = 'Role not found.';
                    $msg_type = 'danger';
                } else {
                    if (!isset($_POST['role_form_complete'])) throw new UnexpectedValueException('Incomplete role form.');
                    $stmt = $link->prepare("INSERT INTO " . tn('TBL_ROLE_PERMISSIONS') . " (role, permission_key, permission_value) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE permission_value = VALUES(permission_value)");
                    $allPermKeys = array_column(getAllPermissions($link), 'permission_key');
                    foreach ($allPermKeys as $pk) {
                        $v = isset($_POST["perm_$pk"]) ? 1 : 0;
                        $stmt->bind_param('ssi', $role, $pk, $v);
                        $stmt->execute();
                    }
                    clearRbacCache();
                    $msg = "Permissions updated successfully for role '$role'.";
                    $msg_type = 'success';
                    logActivity($link, USER_ID, 'UPDATE', "Updated role permissions for $role");
                }
                $selectedRole = $role;
            }

            // Per-user override matrix
            if ($action === 'save_user_perms') {
                $uid = (int)($_POST['user_id'] ?? 0);
                $choices = $_POST['overrides'] ?? [];
                if (!is_array($choices) || !isset($_POST['override_form_complete'])) {
                    throw new UnexpectedValueException('Incomplete override form.');
                }
                $upsert = $link->prepare("INSERT INTO " . tn('TBL_USER_PERMISSIONS') . " (user_id, permission_key, permission_value) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE permission_value = VALUES(permission_value)");
                $remove = $link->prepare("DELETE FROM " . tn('TBL_USER_PERMISSIONS') . " WHERE user_id = ? AND permission_key = ?");
                foreach (getAllPermissions($link) as $permission) {
                    $key = $permission['permission_key'];
                    if (!array_key_exists($key, $choices)) continue;
                    if ($choices[$key] === 'inherit') {
                        $remove->bind_param('is', $uid, $key);
                        $remove->execute();
                    } elseif (in_array($choices[$key], ['1', '0'], true)) {
                        $value = (int)$choices[$key];
                        $upsert->bind_param('isi', $uid, $key, $value);
                        $upsert->execute();
                    } else {
                        throw new UnexpectedValueException('Invalid override.');
                    }
                }
                clearRbacCache();
                logActivity($link, USER_ID, 'UPDATE', "Updated user permission overrides for user $uid");
                $msg = "Access overrides updated for user #$uid.";
                $msg_type = 'success';
                $selectedUser = $uid;
            }

            // Clear per-user overrides
            if ($action === 'clear_user_perms') {
                $uid = (int)($_POST['user_id'] ?? 0);
                $remove = $link->prepare("DELETE FROM " . tn('TBL_USER_PERMISSIONS') . " WHERE user_id = ?");
                $remove->bind_param('i', $uid);
                $remove->execute();
                logActivity($link, USER_ID, 'DELETE', "Cleared permission overrides for user $uid");
                clearRbacCache();
                $msg = "Overrides cleared; user #$uid now inherits base role permissions.";
                $msg_type = 'success';
                $selectedUser = $uid;
            }

            // Assign role to user
            if ($action === 'assign_role') {
                $uid = (int)($_POST['user_id'] ?? 0);
                $role = $_POST['role'] ?? '';
                if (!isSuperAdmin() && (in_array(getNormalizedRole($target['ROLE']), [ROLE_SUPER_ADMIN, ROLE_ADMIN], true) || in_array(getNormalizedRole($role), [ROLE_SUPER_ADMIN, ROLE_ADMIN], true))) {
                    $msg = 'Access denied: you cannot assign Admin-level roles or alter users outside your branch.';
                    $msg_type = 'danger';
                    http_response_code(403);
                    exit($msg);
                }
                $cs = $link->prepare("SELECT role_name, id FROM " . tn('TBL_ROLES') . " WHERE BINARY role_name = ? FOR UPDATE");
                $cs->bind_param('s', $role);
                $cs->execute();
                $cr = $cs->get_result()->fetch_assoc();
                if (!$cr) {
                    $msg = 'Role not found.';
                    $msg_type = 'danger';
                } else {
                    $up = $link->prepare("UPDATE " . tn('TBL_USERS') . " SET ROLE = ?, role_id = ? WHERE ID = ?");
                    $role = $cr['role_name'];
                    $up->bind_param('sii', $role, $cr['id'], $uid);
                    $up->execute();
                    $wasBackOffice = getNormalizedRole($target['ROLE']) === ROLE_BACK_OFFICE;
                    $isBackOffice = getNormalizedRole($role) === ROLE_BACK_OFFICE;
                    if ($wasBackOffice !== $isBackOffice) {
                        $remove = $link->prepare("DELETE FROM " . tn('TBL_BACK_OFFICE_MANAGER_ACCESS') . " WHERE back_office_user_id = ?");
                        $remove->bind_param('i', $uid);
                        $remove->execute();
                        $reset = $link->prepare("UPDATE " . tn('TBL_USERS') . " SET TEAM_ID = NULL, supervisor_id = NULL, manager_id = NULL WHERE ID = ?");
                        $reset->bind_param('i', $uid);
                        $reset->execute();
                    }
                    clearRbacCache();
                    $msg = "User #$uid assigned to role '$role'.";
                    $msg_type = 'success';
                    logActivity($link, USER_ID, 'UPDATE', "Assigned user $uid to role $role");
                }
                $selectedUser = $uid;
            }

            if ($action === 'save_back_office_manager_access') {
                $backOfficeUserId = (int)($_POST['back_office_user_id'] ?? 0);
                $managerIds = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['manager_ids'] ?? [])))));
                $selectedBackOffice = $backOfficeUserId;
                if (!$canManageBackOfficeAssignments) {
                    $msg = 'Only Admin and Super Admin can manage Back Office manager access.';
                    $msg_type = 'danger';
                } else {
                    $boStmt = mysqli_prepare($link, "SELECT ID, admin_id FROM " . tn('TBL_USERS') . " WHERE ID = ? AND ROLE = 'Back Office' LIMIT 1 FOR UPDATE");
                    mysqli_stmt_bind_param($boStmt, 'i', $backOfficeUserId);
                    mysqli_stmt_execute($boStmt);
                    $boResult = mysqli_stmt_get_result($boStmt);
                    $backOfficeUser = $boResult ? mysqli_fetch_assoc($boResult) : null;
                    mysqli_stmt_close($boStmt);
                    $branchAdminId = (int)($backOfficeUser['admin_id'] ?? 0);
                    if (!$backOfficeUser || !ownsBackOfficeBranch($backOfficeUser)) {
                        $msg = 'Back Office user not found in your company branch.';
                        $msg_type = 'danger';
                    } else {
                        $validManagerIds = [];
                        $managerStmt = mysqli_prepare($link, "SELECT ID FROM " . tn('TBL_USERS') . " WHERE ID = ? AND ROLE = 'Manager' AND STATUS = 'Active' AND admin_id = ? LIMIT 1");
                        foreach ($managerIds as $managerId) {
                            mysqli_stmt_bind_param($managerStmt, 'ii', $managerId, $branchAdminId);
                            mysqli_stmt_execute($managerStmt);
                            $managerResult = mysqli_stmt_get_result($managerStmt);
                            if ($managerResult && mysqli_fetch_assoc($managerResult)) {
                                $validManagerIds[] = $managerId;
                            }
                        }
                        mysqli_stmt_close($managerStmt);
                        if (count($validManagerIds) !== count($managerIds)) {
                            $msg = 'Every selected manager must be active and in the same company branch.';
                            $msg_type = 'danger';
                        } else {
                            $deleteStmt = mysqli_prepare($link, "DELETE FROM " . tn('TBL_BACK_OFFICE_MANAGER_ACCESS') . " WHERE back_office_user_id = ?");
                            mysqli_stmt_bind_param($deleteStmt, 'i', $backOfficeUserId);
                            mysqli_stmt_execute($deleteStmt);
                            mysqli_stmt_close($deleteStmt);
                            $insertStmt = mysqli_prepare($link, "INSERT INTO " . tn('TBL_BACK_OFFICE_MANAGER_ACCESS') . " (back_office_user_id, manager_user_id, assigned_by) VALUES (?, ?, ?)");
                            foreach ($validManagerIds as $managerId) {
                                $actorId = (int)USER_ID;
                                mysqli_stmt_bind_param($insertStmt, 'iii', $backOfficeUserId, $managerId, $actorId);
                                mysqli_stmt_execute($insertStmt);
                            }
                            mysqli_stmt_close($insertStmt);
                            $primaryManagerId = $validManagerIds[0] ?? 0;
                            $updateStmt = mysqli_prepare($link, "UPDATE " . tn('TBL_USERS') . " SET TEAM_ID = NULL, supervisor_id = NULL, manager_id = NULLIF(?, 0) WHERE ID = ?");
                            mysqli_stmt_bind_param($updateStmt, 'ii', $primaryManagerId, $backOfficeUserId);
                            mysqli_stmt_execute($updateStmt);
                            mysqli_stmt_close($updateStmt);
                            $msg = 'Back Office manager access saved. The user remains outside all operational teams.';
                            $msg_type = 'success';
                            logActivity($link, USER_ID, 'UPDATE', "Updated Back Office manager access for user #{$backOfficeUserId}: " . (empty($validManagerIds) ? 'no manager branches' : implode(', ', $validManagerIds)));
                        }
                    }
                }
            }

            // Add / edit role
            if ($action === 'save_role') {
                $roleName = trim($_POST['role_name'] ?? '');
                $roleDesc = trim($_POST['role_description'] ?? '');
                $roleId = (int)($_POST['role_id'] ?? 0);
                if (getNormalizedRole($roleName) !== 'Officer') {
                    $msg = 'Choose a name distinct from a built-in role.';
                    $msg_type = 'danger';
                } elseif ($roleName === '') {
                    $msg = 'Role name is required.';
                    $msg_type = 'danger';
                } else {
                    if ($roleId > 0) {
                        $cs = $link->prepare("SELECT role_name, is_system FROM " . tn('TBL_ROLES') . " WHERE id = ?");
                        $cs->bind_param('i', $roleId);
                        $cs->execute();
                        $cr = $cs->get_result()->fetch_assoc();
                        if (!$cr) {
                            $msg = 'Role not found.';
                            $msg_type = 'danger';
                        } elseif ($cr['is_system']) {
                            $msg = 'System roles cannot be renamed.';
                            $msg_type = 'danger';
                        } else {
                            $oldName = $cr['role_name'];
                            $s = $link->prepare("UPDATE " . tn('TBL_ROLES') . " SET role_name = ?, description = ? WHERE id = ?");
                            $s->bind_param('ssi', $roleName, $roleDesc, $roleId);
                            $s->execute();
                            $up1 = $link->prepare("UPDATE " . tn('TBL_ROLE_PERMISSIONS') . " SET role = ? WHERE role = ?");
                            $up1->bind_param('ss', $roleName, $oldName);
                            $up1->execute();
                            $up2 = $link->prepare("UPDATE " . tn('TBL_USERS') . " SET ROLE = ? WHERE ROLE = ?");
                            $up2->bind_param('ss', $roleName, $oldName);
                            $up2->execute();
                            clearRbacCache();
                            $msg = "Role '$oldName' updated to '$roleName'.";
                            $msg_type = 'success';
                            logActivity($link, USER_ID, 'UPDATE', "Renamed role $oldName to $roleName");
                        }
                    } else {
                        $s = $link->prepare("INSERT INTO " . tn('TBL_ROLES') . " (role_name, description, is_system) VALUES (?, ?, 0)");
                        $s->bind_param('ss', $roleName, $roleDesc);
                        if ($s->execute()) {
                            $is2 = $link->prepare("INSERT IGNORE INTO " . tn('TBL_ROLE_PERMISSIONS') . " (role, permission_key, permission_value) VALUES (?, ?, 0)");
                            $allPermKeys = array_unique(array_merge(array_keys(getPermissionSeed()), array_column(getAllPermissions($link), 'permission_key')));
                            foreach ($allPermKeys as $pk) {
                                $is2->bind_param('ss', $roleName, $pk);
                                $is2->execute();
                            }
                            clearRbacCache();
                            $msg = "Role '$roleName' created successfully.";
                            $msg_type = 'success';
                            logActivity($link, USER_ID, 'INSERT', "Created role $roleName");
                        } else {
                            $msg = 'Role name already exists.';
                            $msg_type = 'danger';
                        }
                    }
                }
            }

            // Delete role
            if ($action === 'delete_role') {
                $roleId = (int)($_POST['role_id'] ?? 0);
                $cs = $link->prepare("SELECT role_name, is_system FROM " . tn('TBL_ROLES') . " WHERE id = ?");
                $cs->bind_param('i', $roleId);
                $cs->execute();
                $cr = $cs->get_result()->fetch_assoc();
                if (!$cr) {
                    $msg = 'Role not found.';
                    $msg_type = 'danger';
                } elseif ($cr['is_system']) {
                    $msg = 'System roles cannot be deleted.';
                    $msg_type = 'danger';
                } else {
                    $roleName = $cr['role_name'];
                    $uc = $link->prepare("SELECT COUNT(*) as c FROM " . tn('TBL_USERS') . " WHERE ROLE = ?");
                    $uc->bind_param('s', $roleName);
                    $uc->execute();
                    $ucr = $uc->get_result()->fetch_assoc();
                    if ((int)$ucr['c'] > 0) {
                        $msg = "Cannot delete: {$ucr['c']} user(s) still assigned to this role. Please reassign them first.";
                        $msg_type = 'danger';
                    } else {
                        $dp = $link->prepare("DELETE FROM " . tn('TBL_ROLE_PERMISSIONS') . " WHERE role = ?");
                        $dp->bind_param('s', $roleName);
                        $dp->execute();
                        $dr = $link->prepare("DELETE FROM " . tn('TBL_ROLES') . " WHERE id = ?");
                        $dr->bind_param('i', $roleId);
                        $dr->execute();
                        clearRbacCache();
                        $msg = "Role '$roleName' removed.";
                        $msg_type = 'success';
                        logActivity($link, USER_ID, 'DELETE', "Deleted role $roleName");
                    }
                }
            }

            // Add feature
            if ($action === 'add_feature') {
                $pkey = strtolower(trim($_POST['perm_key'] ?? ''));
                $plabel = trim($_POST['perm_label'] ?? '');
                $pcat = trim($_POST['perm_category'] ?? 'General');
                $pdesc = trim($_POST['perm_description'] ?? '');
                if (!preg_match('/^[a-z][a-z0-9_]*$/', $pkey)) {
                    $msg = 'Key must be lowercase letters, numbers, and underscores (starting with letter).';
                    $msg_type = 'danger';
                } elseif ($plabel === '') {
                    $msg = 'Label is required.';
                    $msg_type = 'danger';
                } elseif (permissionExists($link, $pkey)) {
                    $msg = "Permission key '$pkey' already exists.";
                    $msg_type = 'danger';
                } else {
                    $stmt = $link->prepare("INSERT INTO " . tn('TBL_PERMISSIONS') . " (permission_key, label, category, description, is_system) VALUES (?, ?, ?, ?, 0)");
                    $stmt->bind_param('ssss', $pkey, $plabel, $pcat, $pdesc);
                    $stmt->execute();
                    $ins = $link->prepare("INSERT IGNORE INTO " . tn('TBL_ROLE_PERMISSIONS') . " (role, permission_key, permission_value) VALUES (?, ?, 0)");
                    $rr = mysqli_query($link, "SELECT role_name FROM " . tn('TBL_ROLES'));
                    while ($rr && $x = mysqli_fetch_assoc($rr)) {
                        $ins->bind_param('ss', $x['role_name'], $pkey);
                        $ins->execute();
                    }
                    clearRbacCache();
                    $msg = "Permission feature '$pkey' registered.";
                    $msg_type = 'success';
                    logActivity($link, USER_ID, 'INSERT', "Added permission key $pkey");
                }
            }

            // Edit feature
            if ($action === 'edit_feature') {
                $pkey = $_POST['perm_key'] ?? '';
                $plabel = trim($_POST['perm_label'] ?? '');
                $pcat = trim($_POST['perm_category'] ?? 'General');
                $pdesc = trim($_POST['perm_description'] ?? '');
                $cs = $link->prepare("SELECT permission_key, is_system FROM " . tn('TBL_PERMISSIONS') . " WHERE id = ?");
                $id = (int)($_POST['perm_id'] ?? 0);
                $cs->bind_param('i', $id);
                $cs->execute();
                $cr = $cs->get_result()->fetch_assoc();
                if (!$cr) {
                    $msg = 'Permission not found.';
                    $msg_type = 'danger';
                } elseif ($plabel === '') {
                    $msg = 'Label is required.';
                    $msg_type = 'danger';
                } else {
                    $s = $link->prepare("UPDATE " . tn('TBL_PERMISSIONS') . " SET label = ?, category = ?, description = ? WHERE id = ?");
                    $s->bind_param('sssi', $plabel, $pcat, $pdesc, $id);
                    $s->execute();
                    $msg = 'Permission feature updated.';
                    $msg_type = 'success';
                    logActivity($link, USER_ID, 'UPDATE', "Edited permission {$cr['permission_key']}");
                }
            }

            // Delete feature
            if ($action === 'delete_feature') {
                $id = (int)($_POST['perm_id'] ?? 0);
                $cs = $link->prepare("SELECT permission_key, is_system FROM " . tn('TBL_PERMISSIONS') . " WHERE id = ?");
                $cs->bind_param('i', $id);
                $cs->execute();
                $cr = $cs->get_result()->fetch_assoc();
                if (!$cr) {
                    $msg = 'Permission not found.';
                    $msg_type = 'danger';
                } elseif ((int)$cr['is_system'] === 1) {
                    $msg = 'System permission keys cannot be deleted.';
                    $msg_type = 'danger';
                } else {
                    foreach (['TBL_ROLE_PERMISSIONS', 'TBL_USER_PERMISSIONS'] as $table) {
                        $remove = $link->prepare("DELETE FROM " . tn($table) . " WHERE permission_key = ?");
                        $remove->bind_param('s', $cr['permission_key']);
                        $remove->execute();
                    }
                    $dp = $link->prepare("DELETE FROM " . tn('TBL_PERMISSIONS') . " WHERE id = ?");
                    $dp->bind_param('i', $id);
                    $dp->execute();
                    clearRbacCache();
                    $msg = "Permission '{$cr['permission_key']}' removed.";
                    $msg_type = 'success';
                    logActivity($link, USER_ID, 'DELETE', "Deleted permission {$cr['permission_key']}");
                }
            }
            $link->commit();
        } catch (Throwable $error) {
            $link->rollback();
            error_log('Permission hub save failed: ' . $error->getMessage());
            $msg = 'Changes could not be saved. Reload the page and try again.';
            $msg_type = 'danger';
        } finally {
            mysqli_report($previousReportMode);
        }
    }
}

// ─── Fetch data ───
$allRoles = [];
$roleFilter = isSuperAdmin() ? "r.role_name != 'Super Admin'" : "r.role_name NOT IN ('Super Admin', 'Admin')";
$ar = mysqli_query($link, "SELECT r.*, (SELECT COUNT(*) FROM " . tn('TBL_USERS') . " WHERE ROLE = r.role_name AND ROLE != 'Super Admin') as user_count FROM " . tn('TBL_ROLES') . " r WHERE $roleFilter ORDER BY r.is_system DESC, r.id");
if ($ar) while ($a = mysqli_fetch_assoc($ar)) $allRoles[] = $a;

$allPermissions = getAllPermissions($link);
$permsByCat = getPermissionsByCategory($link);
$seedKeys = array_keys(getPermissionSeed());

if (!in_array($selectedRole, array_column($allRoles, 'role_name'), true)) {
    $selectedRole = $allRoles[0]['role_name'] ?? null;
}
$rolePerms = [];
if ($selectedRole) {
    $rp = mysqli_query($link, "SELECT permission_key, permission_value FROM " . tn('TBL_ROLE_PERMISSIONS') . " WHERE role = '" . mysqli_real_escape_string($link, $selectedRole) . "'");
    while ($rp && $row = mysqli_fetch_assoc($rp)) $rolePerms[$row['permission_key']] = (int)$row['permission_value'];
}

$allUsers = [];
$userScopeSql = isSuperAdmin() ? "ROLE != 'Super Admin'" : ("ROLE != 'Super Admin' AND " . getHierarchyUserFilterSQL($link, (int)USER_ID, USER_ROLE, 'u', 'ID'));
$ur = mysqli_query($link, "SELECT ID, NAME, ROLE, admin_id FROM " . tn('TBL_USERS') . " u WHERE $userScopeSql ORDER BY NAME");
if ($ur) while ($u = mysqli_fetch_assoc($ur)) {
    if ((int)$u['ID'] === 1 || (!isSuperAdmin() && getNormalizedRole($u['ROLE']) === ROLE_ADMIN)) continue;
    if (getNormalizedRole($u['ROLE']) !== 'Back Office' || ownsBackOfficeBranch($u)) $allUsers[] = $u;
}
if ($selectedUser !== null && !in_array($selectedUser, array_map('intval', array_column($allUsers, 'ID')), true)) {
    $selectedUser = null;
}

if ($selectedUser === null && !empty($allUsers)) {
    $selectedUser = (int)$allUsers[0]['ID'];
}
$userInfo = null;
$userPerms = [];
$effectivePerms = [];
if ($selectedUser) {
    $us = $link->prepare("SELECT ID, NAME, ROLE, admin_id FROM " . tn('TBL_USERS') . " WHERE ID = ?");
    $us->bind_param('i', $selectedUser);
    $us->execute();
    $userInfo = $us->get_result()->fetch_assoc();
    $up = mysqli_query($link, "SELECT permission_key, permission_value FROM " . tn('TBL_USER_PERMISSIONS') . " WHERE user_id = $selectedUser");
    while ($up && $row = mysqli_fetch_assoc($up)) $userPerms[$row['permission_key']] = (int)$row['permission_value'];
    if ($userInfo) {
        $rp = mysqli_query($link, "SELECT permission_key, permission_value FROM " . tn('TBL_ROLE_PERMISSIONS') . " WHERE role = '" . mysqli_real_escape_string($link, $userInfo['ROLE']) . "'");
        $userRolePerms = [];
        while ($rp && $row = mysqli_fetch_assoc($rp)) $userRolePerms[$row['permission_key']] = (int)$row['permission_value'];
        $allPermKeys = array_unique(array_merge($seedKeys, array_column($allPermissions, 'permission_key')));
        foreach ($allPermKeys as $pk) {
            $effectivePerms[$pk] = $userPerms[$pk] ?? $userRolePerms[$pk] ?? 0;
        }
    }
}

$backOfficeUsers = [];
if ($canManageBackOfficeAssignments) {
    $boScope = ' AND admin_id = ' . (int)USER_ID;
    $boUsersResult = mysqli_query($link, "SELECT ID, NAME, LOGIN_ID, admin_id FROM " . tn('TBL_USERS') . " WHERE ROLE = 'Back Office'{$boScope} ORDER BY NAME");
    while ($boUsersResult && $boUser = mysqli_fetch_assoc($boUsersResult)) $backOfficeUsers[] = $boUser;
}
if ($selectedBackOffice === null && !empty($backOfficeUsers)) {
    $selectedBackOffice = (int)$backOfficeUsers[0]['ID'];
}
$selectedBackOfficeUser = null;
foreach ($backOfficeUsers as $boUser) {
    if ((int)$boUser['ID'] === $selectedBackOffice) {
        $selectedBackOfficeUser = $boUser;
        break;
    }
}
$backOfficeManagerOptions = [];
$assignedBackOfficeManagerIds = [];
if ($selectedBackOfficeUser) {
    $branchAdminId = (int)$selectedBackOfficeUser['admin_id'];
    $stmt = $link->prepare("SELECT ID, NAME, LOGIN_ID FROM " . tn('TBL_USERS') . " WHERE ROLE = 'Manager' AND STATUS = 'Active' AND admin_id = ? ORDER BY NAME");
    $stmt->bind_param('i', $branchAdminId);
    $stmt->execute();
    $backOfficeManagerOptions = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $assignedBackOfficeManagerIds = getBackOfficeManagerIds($link, (int)$selectedBackOfficeUser['ID']);
}
?>
<?php $pageTitle = 'Access Control - CallNow CRM'; include __DIR__ . '/../../php_scripts/header.php'; ?>

<div class="container-fluid px-3 py-3" style="max-width: 1200px;">

    <!-- Zoho CRM Module Header -->
    <div class="module-header d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
        <div>
            <nav aria-label="breadcrumb">
                <ol class="breadcrumb mb-1">
                    <li class="breadcrumb-item"><a href="<?= url('dashboard.php') ?>">Home</a></li>
                    <li class="breadcrumb-item"><a href="<?= url('modules/settings/settings.php') ?>">Administration</a></li>
                    <li class="breadcrumb-item active" aria-current="page">Access Control</li>
                </ol>
            </nav>
            <div class="d-flex align-items-center gap-2">
                <h1 class="page-title mb-0">Role &amp; Permission Hub</h1>
                <span class="badge bg-secondary-subtle text-secondary border">RBAC</span>
            </div>
            <p class="text-muted small mb-0">Govern role definitions, fine-grained capability switches, and user-level overrides</p>
        </div>
        <div class="d-flex align-items-center gap-2">
            <a href="<?= url('modules/settings/settings.php') ?>" class="btn btn-outline-secondary btn-sm">
                <i class="bi bi-sliders me-1"></i> General Settings
            </a>
            <a href="<?= url('modules/users/users_view.php') ?>" class="btn btn-outline-secondary btn-sm">
                <i class="bi bi-people me-1"></i> User Directory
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
            <a class="nav-link <?= $tab==='role_perms'?'active fw-semibold text-primary':'' ?>" href="<?= url('modules/settings/permissions_manager.php') ?>?tab=role_perms">
                <i class="bi bi-shield-check me-1"></i> Role Permissions Matrix
            </a>
        </li>
        <li class="nav-item">
            <a class="nav-link <?= $tab==='roles'?'active fw-semibold text-primary':'' ?>" href="<?= url('modules/settings/permissions_manager.php') ?>?tab=roles">
                <i class="bi bi-diagram-3 me-1"></i> Roles Directory
            </a>
        </li>
        <li class="nav-item">
            <a class="nav-link <?= $tab==='features'?'active fw-semibold text-primary':'' ?>" href="<?= url('modules/settings/permissions_manager.php') ?>?tab=features">
                <i class="bi bi-key me-1"></i> Feature Registry
            </a>
        </li>
        <li class="nav-item">
            <a class="nav-link <?= $tab==='user_access'?'active fw-semibold text-primary':'' ?>" href="<?= url('modules/settings/permissions_manager.php') ?>?tab=user_access">
                <i class="bi bi-person-gear me-1"></i> User Overrides
            </a>
        </li>
        <?php if ($canManageBackOfficeAssignments): ?>
        <li class="nav-item">
            <a class="nav-link <?= $tab==='back_office_access'?'active fw-semibold text-primary':'' ?>" href="<?= url('modules/settings/permissions_manager.php') ?>?tab=back_office_access">
                <i class="bi bi-diagram-2 me-1"></i> Back Office Branches
            </a>
        </li>
        <?php endif; ?>
    </ul>

    <?php if ($tab === 'role_perms'): ?>
    <!-- ═══ Role Permissions Matrix ═══ -->
    <div class="crm-card">
        <div class="card-header bg-white py-2 px-3 border-bottom d-flex justify-content-between align-items-center flex-wrap gap-2">
            <div>
                <span class="fw-semibold text-dark">Role Authorization Matrix</span>
                <span class="text-muted small ms-2">Select a role below to configure its module permissions</span>
            </div>
            <span class="badge bg-primary-subtle text-primary border">Active Role: <?= htmlspecialchars($selectedRole ?? 'None') ?></span>
        </div>
        <div class="p-3 bg-light border-bottom">
            <div class="d-flex align-items-center gap-2 flex-wrap">
                <span class="small text-muted fw-semibold">Target Role:</span>
                <?php foreach ($allRoles as $role): ?>
                    <a href="<?= url('modules/settings/permissions_manager.php') ?>?tab=role_perms&role=<?= urlencode($role['role_name']) ?>" class="btn btn-sm <?= $selectedRole===$role['role_name']?'btn-primary':'btn-outline-secondary' ?> py-1 px-3">
                        <i class="bi bi-person-badge me-1"></i> <?= htmlspecialchars($role['role_name']) ?>
                    </a>
                <?php endforeach; ?>
            </div>
        </div>
        <div class="card-body p-0">
            <?php if ($selectedRole && getNormalizedRole($selectedRole) === 'Back Office'): ?>
            <p class="p-3 mb-0">Manage Back Office permissions under <a href="?tab=user_access">User Overrides</a> for your branch.</p>
            <?php elseif ($selectedRole): ?>
            <form method="POST">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'] ?? '') ?>">
                <input type="hidden" name="pm_action" value="save_role_perms">
                <input type="hidden" name="role" value="<?= htmlspecialchars($selectedRole) ?>">

                <div class="table-responsive">
                    <table class="table crm-table align-middle mb-0">
                        <thead>
                            <tr>
                                <th style="min-width: 250px;">Capability &amp; Code</th>
                                <th style="width: 140px;" class="text-center">Access Status</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($permsByCat as $cat => $plist): ?>
                                <tr class="table-light">
                                    <td colspan="2" class="fw-bold text-uppercase text-secondary py-1 px-3" style="font-size: 0.72rem; letter-spacing: 0.05em;">
                                        <i class="bi bi-folder2-open me-1"></i> <?= htmlspecialchars($cat) ?> Module
                                    </td>
                                </tr>
                                <?php foreach ($plist as $p): ?>
                                <tr>
                                    <td class="ps-3">
                                        <div class="fw-medium text-dark small"><?= htmlspecialchars($p['label']) ?></div>
                                        <code class="text-muted font-monospace" style="font-size: 0.72rem;"><?= htmlspecialchars($p['permission_key']) ?></code>
                                        <?php if (!empty($p['description'])): ?>
                                            <div class="text-muted" style="font-size: 0.72rem;"><?= htmlspecialchars($p['description']) ?></div>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-center">
                                            <div class="form-check form-switch d-inline-block">
                                                <input class="form-check-input" type="checkbox" name="perm_<?= $p['permission_key'] ?>" value="1" <?= ($rolePerms[$p['permission_key']] ?? 0) ? 'checked' : '' ?>>
                                            </div>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>

                <input type="hidden" name="role_form_complete" value="1">
                <div class="d-flex justify-content-end p-3 border-top bg-light">
                    <button type="submit" class="btn btn-primary btn-sm px-4">
                        <i class="bi bi-check-lg me-1"></i> Save Role Permissions
                    </button>
                </div>

            </form>
            <?php endif; ?>
        </div>
    </div>

    <?php elseif ($tab === 'roles'): ?>
    <!-- ═══ Roles Directory ═══ -->
    <div class="crm-card">
        <div class="card-header bg-white py-2 px-3 border-bottom d-flex justify-content-between align-items-center">
            <div>
                <span class="fw-semibold text-dark">Defined Security Roles</span>
                <span class="text-muted small ms-2">System roles cannot be deleted</span>
            </div>
            <button type="button" class="btn btn-primary btn-sm" data-bs-toggle="modal" data-bs-target="#addRoleModal">
                <i class="bi bi-plus-circle me-1"></i> Create Role
            </button>
        </div>
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table crm-table align-middle mb-0">
                    <thead>
                        <tr>
                            <th style="min-width: 160px;">Role Name</th>
                            <th>Description</th>
                            <th style="width: 110px;">Classification</th>
                            <th style="width: 110px;" class="text-center">Assigned Users</th>
                            <th style="width: 120px;" class="text-end">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($allRoles as $role): ?>
                            <?php $isSys = (int)$role['is_system'] === 1; ?>
                            <tr>
                                <td>
                                    <div class="d-flex align-items-center gap-2">
                                        <div class="rounded-circle d-flex align-items-center justify-content-center fw-bold <?= $isSys ? 'text-primary bg-primary-subtle' : 'text-secondary bg-secondary-subtle' ?>" style="width: 28px; height: 28px; font-size: 0.75rem;">
                                            <i class="bi bi-person-badge"></i>
                                        </div>
                                        <span class="fw-semibold text-dark small"><?= htmlspecialchars($role['role_name']) ?></span>
                                    </div>
                                </td>
                                <td class="small text-muted"><?= htmlspecialchars($role['description'] ?: '—') ?></td>
                                <td>
                                    <span class="badge <?= $isSys ? 'bg-primary-subtle text-primary' : 'bg-secondary-subtle text-secondary' ?> border">
                                        <?= $isSys ? 'System' : 'Custom' ?>
                                    </span>
                                </td>
                                <td class="text-center">
                                    <span class="badge bg-light text-dark border"><?= (int)$role['user_count'] ?> users</span>
                                </td>
                                <td class="text-end">
                                    <?php if (!$isSys): ?>
                                        <button type="button" class="btn btn-sm btn-outline-secondary px-2 py-1" data-bs-toggle="modal" data-bs-target="#editRoleModal" data-id="<?= $role['id'] ?>" data-name="<?= htmlspecialchars($role['role_name']) ?>" data-desc="<?= htmlspecialchars($role['description']) ?>" title="Edit Role">
                                            <i class="bi bi-pencil"></i>
                                        </button>
                                        <form method="POST" class="d-inline ms-1" onsubmit="return confirm('Delete this custom role?');">
                                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'] ?? '') ?>">
                                            <input type="hidden" name="pm_action" value="delete_role">
                                            <input type="hidden" name="role_id" value="<?= $role['id'] ?>">
                                            <button type="submit" class="btn btn-sm btn-outline-danger px-2 py-1" title="Delete Role">
                                                <i class="bi bi-trash"></i>
                                            </button>
                                        </form>
                                    <?php else: ?>
                                        <span class="badge bg-light text-muted border"><i class="bi bi-shield-lock me-1"></i>Protected</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <!-- Add Role Modal -->
    <div class="modal fade" id="addRoleModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <form method="POST">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'] ?? '') ?>">
                    <input type="hidden" name="pm_action" value="save_role">
                    <input type="hidden" name="role_id" value="0">
                    <div class="modal-header">
                        <h6 class="modal-title fw-bold"><i class="bi bi-plus-circle text-primary me-2"></i> Create Custom Role</h6>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body p-3">
                        <div class="mb-3">
                            <label class="form-label small text-muted mb-1">Role Identifier <span class="text-danger">*</span></label>
                            <input type="text" name="role_name" class="form-control form-control-sm" required maxlength="50" placeholder="e.g. Senior Underwriter">
                        </div>
                        <div>
                            <label class="form-label small text-muted mb-1">Role Description</label>
                            <input type="text" name="role_description" class="form-control form-control-sm" placeholder="Purpose and authority scope" maxlength="255">
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-primary btn-sm">Create Role</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Edit Role Modal -->
    <div class="modal fade" id="editRoleModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <form method="POST">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'] ?? '') ?>">
                    <input type="hidden" name="pm_action" value="save_role">
                    <input type="hidden" name="role_id" id="edit_role_id" value="0">
                    <div class="modal-header">
                        <h6 class="modal-title fw-bold"><i class="bi bi-pencil-square text-primary me-2"></i> Edit Custom Role</h6>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body p-3">
                        <div class="mb-3">
                            <label class="form-label small text-muted mb-1">Role Identifier <span class="text-danger">*</span></label>
                            <input type="text" name="role_name" id="edit_role_name" class="form-control form-control-sm" required maxlength="50">
                        </div>
                        <div>
                            <label class="form-label small text-muted mb-1">Role Description</label>
                            <input type="text" name="role_description" id="edit_role_desc" class="form-control form-control-sm" maxlength="255">
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-primary btn-sm">Save Changes</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <?php elseif ($tab === 'features'): ?>
    <!-- ═══ Feature Registry ═══ -->
    <div class="crm-card">
        <div class="card-header bg-white py-2 px-3 border-bottom d-flex justify-content-between align-items-center">
            <div>
                <span class="fw-semibold text-dark">Registered Capability Keys</span>
                <span class="text-muted small ms-2">Keys enforced via <code>can('key')</code></span>
            </div>
            <button type="button" class="btn btn-primary btn-sm" data-bs-toggle="modal" data-bs-target="#addFeatureModal">
                <i class="bi bi-plus-circle me-1"></i> New Capability Key
            </button>
        </div>
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table crm-table align-middle mb-0">
                    <thead>
                        <tr>
                            <th style="min-width: 170px;">Permission Key</th>
                            <th style="min-width: 160px;">Display Label</th>
                            <th style="width: 120px;">Category</th>
                            <th>Description</th>
                            <th style="width: 100px;">Classification</th>
                            <th style="width: 100px;" class="text-end">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($allPermissions as $p): ?>
                        <tr>
                            <td><code class="text-dark bg-light px-2 py-0.5 rounded border small font-monospace"><?= htmlspecialchars($p['permission_key']) ?></code></td>
                            <td class="fw-medium text-dark small"><?= htmlspecialchars($p['label']) ?></td>
                            <td><span class="badge bg-light text-dark border"><?= htmlspecialchars($p['category']) ?></span></td>
                            <td class="text-muted small"><?= htmlspecialchars($p['description'] ?: '—') ?></td>
                            <td>
                                <span class="badge <?= (int)$p['is_system']===1 ? 'bg-primary-subtle text-primary' : 'bg-secondary-subtle text-secondary' ?> border">
                                    <?= (int)$p['is_system']===1 ? 'System' : 'Custom' ?>
                                </span>
                            </td>
                            <td class="text-end">
                                <button type="button" class="btn btn-sm btn-outline-secondary px-2 py-1" data-bs-toggle="modal" data-bs-target="#editFeatureModal"
                                    data-id="<?= $p['id'] ?>" data-label="<?= htmlspecialchars($p['label']) ?>" data-cat="<?= htmlspecialchars($p['category']) ?>" data-desc="<?= htmlspecialchars($p['description']) ?>">
                                    <i class="bi bi-pencil"></i>
                                </button>
                                <?php if ((int)$p['is_system'] !== 1): ?>
                                <form method="POST" class="d-inline ms-1" onsubmit="return confirm('Delete capability key &quot;<?= htmlspecialchars($p['permission_key']) ?>&quot;?');">
                                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'] ?? '') ?>">
                                    <input type="hidden" name="pm_action" value="delete_feature">
                                    <input type="hidden" name="perm_id" value="<?= $p['id'] ?>">
                                    <button type="submit" class="btn btn-sm btn-outline-danger px-2 py-1"><i class="bi bi-trash"></i></button>
                                </form>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <!-- Add Feature Modal -->
    <div class="modal fade" id="addFeatureModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <form method="POST">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'] ?? '') ?>">
                    <input type="hidden" name="pm_action" value="add_feature">
                    <div class="modal-header">
                        <h6 class="modal-title fw-bold"><i class="bi bi-plus-circle text-primary me-2"></i> Register New Feature Key</h6>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body p-3">
                        <div class="mb-3">
                            <label class="form-label small text-muted mb-1">Unique Key (machine name) <span class="text-danger">*</span></label>
                            <input type="text" name="perm_key" class="form-control form-control-sm font-monospace" required pattern="[a-z][a-z0-9_]*" placeholder="e.g. export_reports" maxlength="50">
                            <div class="text-muted small mt-1">Lowercase letters, numbers, underscores only</div>
                        </div>
                        <div class="mb-3">
                            <label class="form-label small text-muted mb-1">Human Label <span class="text-danger">*</span></label>
                            <input type="text" name="perm_label" class="form-control form-control-sm" required maxlength="100" placeholder="Export Analytics Reports">
                        </div>
                        <div class="mb-3">
                            <label class="form-label small text-muted mb-1">Category Group</label>
                            <input type="text" name="perm_category" class="form-control form-control-sm" value="General" maxlength="50">
                        </div>
                        <div>
                            <label class="form-label small text-muted mb-1">Description</label>
                            <input type="text" name="perm_description" class="form-control form-control-sm" maxlength="255" placeholder="Detailed purpose of this permission">
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-primary btn-sm">Register Feature</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Edit Feature Modal -->
    <div class="modal fade" id="editFeatureModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <form method="POST">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'] ?? '') ?>">
                    <input type="hidden" name="pm_action" value="edit_feature">
                    <input type="hidden" name="perm_id" id="edit_perm_id" value="0">
                    <div class="modal-header">
                        <h6 class="modal-title fw-bold"><i class="bi bi-pencil-square text-primary me-2"></i> Edit Feature Definition</h6>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body p-3">
                        <div class="mb-3">
                            <label class="form-label small text-muted mb-1">Human Label <span class="text-danger">*</span></label>
                            <input type="text" name="perm_label" id="edit_perm_label" class="form-control form-control-sm" required maxlength="100">
                        </div>
                        <div class="mb-3">
                            <label class="form-label small text-muted mb-1">Category</label>
                            <input type="text" name="perm_category" id="edit_perm_cat" class="form-control form-control-sm" maxlength="50">
                        </div>
                        <div>
                            <label class="form-label small text-muted mb-1">Description</label>
                            <input type="text" name="perm_description" id="edit_perm_desc" class="form-control form-control-sm" maxlength="255">
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-primary btn-sm">Save Changes</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <?php elseif ($tab === 'back_office_access' && $canManageBackOfficeAssignments): ?>
    <div class="crm-card">
        <div class="card-header bg-white py-2 px-3 border-bottom">
            <span class="fw-semibold text-dark">Back Office Manager Branch Access</span>
            <span class="text-muted small ms-2">Back Office users are teamless and can work across their assigned managers’ complete lead branches.</span>
        </div>
        <?php if (empty($backOfficeUsers)): ?>
            <div class="card-body text-muted">No Back Office users are available in this company branch.</div>
        <?php else: ?>
            <div class="p-3 bg-light border-bottom">
                <form method="GET" class="row g-2 align-items-end">
                    <input type="hidden" name="tab" value="back_office_access">
                    <div class="col-md-6">
                        <label class="form-label small text-muted mb-1">Back Office User</label>
                        <select name="back_office_user" class="form-select form-select-sm" onchange="this.form.submit()">
                            <?php foreach ($backOfficeUsers as $boUser): ?>
                                <option value="<?= (int)$boUser['ID'] ?>" <?= (int)$boUser['ID'] === $selectedBackOffice ? 'selected' : '' ?>><?= htmlspecialchars($boUser['NAME'] . ' (' . $boUser['LOGIN_ID'] . ')') ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </form>
            </div>
            <?php if ($selectedBackOfficeUser): ?>
            <form method="POST" class="card-body p-3">
                <?= csrfField() ?>
                <input type="hidden" name="pm_action" value="save_back_office_manager_access">
                <input type="hidden" name="back_office_user_id" value="<?= (int)$selectedBackOfficeUser['ID'] ?>">
                <p class="small text-muted mb-3">Select every Manager branch this user may view and modify. Saving also removes any team and supervisor membership from the Back Office account.</p>
                <div class="row g-2">
                    <?php foreach ($backOfficeManagerOptions as $manager): ?>
                    <div class="col-md-6">
                        <label class="border rounded p-2 w-100 d-flex align-items-center gap-2">
                            <input class="form-check-input m-0" type="checkbox" name="manager_ids[]" value="<?= (int)$manager['ID'] ?>" <?= in_array((int)$manager['ID'], $assignedBackOfficeManagerIds, true) ? 'checked' : '' ?>>
                            <span><span class="fw-semibold d-block"><?= htmlspecialchars($manager['NAME']) ?></span><small class="text-muted"><?= htmlspecialchars($manager['LOGIN_ID']) ?></small></span>
                        </label>
                    </div>
                    <?php endforeach; ?>
                </div>
                <div class="mt-3"><button type="submit" class="btn btn-primary btn-sm"><i class="bi bi-check-lg me-1"></i> Save Manager Access</button></div>
            </form>
            <?php endif; ?>
        <?php endif; ?>
    </div>
    <?php elseif ($tab === 'user_access'): ?>
    <!-- ═══ User Access Overrides ═══ -->
    <div class="crm-card">
        <div class="card-header bg-white py-2 px-3 border-bottom d-flex justify-content-between align-items-center">
            <div>
                <span class="fw-semibold text-dark">User-Level Access Overrides</span>
                <span class="text-muted small ms-2">Overrides take absolute precedence over role defaults</span>
            </div>
            <a href="<?= url('modules/users/users_view.php') ?>" class="btn btn-outline-secondary btn-sm">
                <i class="bi bi-people me-1"></i> User Directory
            </a>
        </div>
        <div class="p-3 bg-light border-bottom">
            <form method="GET" class="row g-2 align-items-end">
                <input type="hidden" name="tab" value="user_access">
                <div class="col-md-6">
                    <label class="form-label small text-muted mb-1">Select User Account</label>
                    <select name="user" class="form-select form-select-sm" onchange="this.form.submit()">
                        <?php foreach ($allUsers as $u): ?>
                            <option value="<?= $u['ID'] ?>" <?= $selectedUser===(int)$u['ID']?'selected':'' ?>>
                                <?= htmlspecialchars($u['NAME'] . ' (' . $u['ROLE'] . ')') ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </form>
        </div>
        <div class="card-body p-0">
            <?php if ($userInfo): ?>
                <div class="p-3 border-bottom bg-white">
                    <form method="POST" class="row g-2 align-items-end">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'] ?? '') ?>">
                        <input type="hidden" name="pm_action" value="assign_role">
                        <input type="hidden" name="user_id" value="<?= $userInfo['ID'] ?>">
                        <div class="col-md-4">
                            <label class="form-label small text-muted mb-1">Assigned Security Role</label>
                            <div class="input-group input-group-sm">
                                <select name="role" class="form-select">
                                    <?php foreach ($allRoles as $role): ?>
                                        <option value="<?= htmlspecialchars($role['role_name']) ?>" <?= $userInfo['ROLE']===$role['role_name']?'selected':'' ?>>
                                            <?= htmlspecialchars($role['role_name']) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                                <button type="submit" class="btn btn-outline-primary">Update Role</button>
                            </div>
                        </div>
                    </form>
                </div>

                <form method="POST">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'] ?? '') ?>">
                    <input type="hidden" name="pm_action" value="save_user_perms">
                    <input type="hidden" name="user_id" value="<?= $userInfo['ID'] ?>">
                    <input type="hidden" name="role" value="<?= htmlspecialchars($userInfo['ROLE']) ?>">

                    <div class="table-responsive">
                        <table class="table crm-table align-middle mb-0">
                            <thead>
                                <tr>
                                    <th style="min-width: 250px;">Permission Capability</th>
                                    <th style="width: 140px;" class="text-center">Role Baseline</th>
                                    <th style="width: 160px;" class="text-center">Explicit Override</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($permsByCat as $cat => $plist): ?>
                                    <tr class="table-light">
                                        <td colspan="3" class="fw-bold text-uppercase text-secondary py-1 px-3" style="font-size: 0.72rem; letter-spacing: 0.05em;">
                                            <?= htmlspecialchars($cat) ?> Module
                                        </td>
                                    </tr>
                                    <?php foreach ($plist as $p): ?>
                                    <?php 
                                        $eff = $effectivePerms[$p['permission_key']] ?? 0;
                                        $hasOverride = array_key_exists($p['permission_key'], $userPerms);
                                    ?>
                                    <tr>
                                        <td class="ps-3">
                                            <div class="fw-medium text-dark small"><?= htmlspecialchars($p['label']) ?></div>
                                            <code class="text-muted font-monospace" style="font-size: 0.72rem;"><?= htmlspecialchars($p['permission_key']) ?></code>
                                        </td>
                                        <td class="text-center">
                                            <?php if (($userRolePerms[$p['permission_key']] ?? 0)): ?>
                                                <span class="badge bg-success-subtle text-success border">Enabled</span>
                                            <?php else: ?>
                                                <span class="badge bg-light text-muted border">Disabled</span>
                                            <?php endif; ?>
                                        </td>
                                        <td class="text-center">
                                            <select class="form-select form-select-sm" aria-label="<?= htmlspecialchars($p['label'], ENT_QUOTES, 'UTF-8') ?>" name="overrides[<?= htmlspecialchars($p['permission_key'], ENT_QUOTES, 'UTF-8') ?>]">
                                                <option value="inherit" <?= !$hasOverride ? 'selected' : '' ?>>Inherit role</option>
                                                <option value="1" <?= $hasOverride && $eff ? 'selected' : '' ?>>Allow</option>
                                                <option value="0" <?= $hasOverride && !$eff ? 'selected' : '' ?>>Deny</option>
                                            </select>
                                        </td>
                                    </tr>
                                    <?php endforeach; ?>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>

                    <div class="d-flex justify-content-between align-items-center p-3 border-top bg-light">
                        <input type="hidden" name="override_form_complete" value="1">
                        <button type="button" class="btn btn-outline-danger btn-sm" data-bs-toggle="modal" data-bs-target="#clearOverrideModal">
                            <i class="bi bi-arrow-counterclockwise me-1"></i> Reset to Role Defaults
                        </button>
                        <button type="submit" class="btn btn-primary btn-sm px-4">
                            <i class="bi bi-check-lg me-1"></i> Save Overrides
                        </button>
                    </div>
                </form>

                <!-- Clear Override Modal -->
                <div class="modal fade" id="clearOverrideModal" tabindex="-1" aria-hidden="true">
                    <div class="modal-dialog modal-sm modal-dialog-centered">
                        <div class="modal-content">
                            <form method="POST">
                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'] ?? '') ?>">
                                <input type="hidden" name="pm_action" value="clear_user_perms">
                                <input type="hidden" name="user_id" value="<?= $userInfo['ID'] ?>">
                                <div class="modal-body text-center p-4">
                                    <div class="rounded-circle bg-warning-subtle text-warning d-inline-flex align-items-center justify-content-center mb-3" style="width: 50px; height: 50px;">
                                        <i class="bi bi-exclamation-triangle fs-4"></i>
                                    </div>
                                    <h6 class="modal-title fw-bold mb-2">Clear Access Overrides?</h6>
                                    <p class="text-muted small mb-3">All custom permission overrides for <strong><?= htmlspecialchars($userInfo['NAME']) ?></strong> will be removed. The user will strictly inherit their role's baseline permissions.</p>
                                    <div class="d-flex justify-content-center gap-2">
                                        <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                                        <button type="submit" class="btn btn-danger btn-sm">Yes, Clear</button>
                                    </div>
                                </div>
                            </form>
                        </div>
                    </div>
                </div>
            <?php endif; ?>
        </div>
    </div>
    <?php endif; ?>

</div>

<?php include __DIR__ . '/../../php_scripts/footer.php'; ?>

<script>
document.addEventListener('DOMContentLoaded', function() {
    const editRoleModal = document.getElementById('editRoleModal');
    if (editRoleModal) {
        editRoleModal.addEventListener('show.bs.modal', function(e) {
            const btn = e.relatedTarget;
            document.getElementById('edit_role_id').value = btn.dataset.id;
            document.getElementById('edit_role_name').value = btn.dataset.name;
            document.getElementById('edit_role_desc').value = btn.dataset.desc;
        });
    }

    const editFeatureModal = document.getElementById('editFeatureModal');
    if (editFeatureModal) {
        editFeatureModal.addEventListener('show.bs.modal', function(e) {
            const btn = e.relatedTarget;
            document.getElementById('edit_perm_id').value = btn.dataset.id;
            document.getElementById('edit_perm_label').value = btn.dataset.label;
            document.getElementById('edit_perm_cat').value = btn.dataset.cat;
            document.getElementById('edit_perm_desc').value = btn.dataset.desc;
        });
    }
});
</script>
