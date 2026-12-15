<?php

function ensureConnectorSchema(mysqli $link): void
{
    static $done = [];
    $dbRes = mysqli_query($link, 'SELECT DATABASE() AS db_name');
    $dbRow = $dbRes ? mysqli_fetch_assoc($dbRes) : null;
    $dbName = (string)($dbRow['db_name'] ?? '');
    if ($dbName !== '' && !empty($done[$dbName])) {
        return;
    }

    mysqli_query($link, "INSERT IGNORE INTO " . tn('TBL_ROLES') . " (role_name, description, is_system) VALUES ('Connector', 'Files a connector works outside the company calling tree.', 1)");
    mysqli_query($link, "INSERT IGNORE INTO " . tn('TBL_ROLE_PERMISSIONS') . " (role, permission_key, permission_value) VALUES ('Connector', 'manage_leads', 1), ('Connector', 'view_sales_leads', 1), ('Connector', 'view_login_sheet', 1)");

    mysqli_query($link, "CREATE TABLE IF NOT EXISTS connector_assignments (
        connector_user_id int(11) NOT NULL,
        manager_id int(11) DEFAULT NULL,
        supervisor_id int(11) DEFAULT NULL,
        officer_id int(11) DEFAULT NULL,
        back_office_id int(11) DEFAULT NULL,
        updated_by int(11) DEFAULT NULL,
        updated_at datetime DEFAULT current_timestamp() ON UPDATE current_timestamp(),
        PRIMARY KEY (connector_user_id),
        KEY idx_connector_manager (manager_id),
        KEY idx_connector_supervisor (supervisor_id),
        KEY idx_connector_officer (officer_id),
        KEY idx_connector_back_office (back_office_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");

    mysqli_query($link, "CREATE TABLE IF NOT EXISTS connector_users (
        id int(11) NOT NULL AUTO_INCREMENT,
        user_id int(11) NOT NULL,
        manager_id int(11) DEFAULT NULL,
        supervisor_id int(11) DEFAULT NULL,
        officer_id int(11) DEFAULT NULL,
        back_office_id int(11) DEFAULT NULL,
        updated_by int(11) DEFAULT NULL,
        created_at datetime NOT NULL DEFAULT current_timestamp(),
        updated_at datetime DEFAULT current_timestamp() ON UPDATE current_timestamp(),
        PRIMARY KEY (id),
        UNIQUE KEY uniq_connector_user (user_id),
        KEY idx_cu_manager (manager_id),
        KEY idx_cu_supervisor (supervisor_id),
        KEY idx_cu_officer (officer_id),
        KEY idx_cu_back_office (back_office_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
    mysqli_query($link, "INSERT IGNORE INTO connector_users (user_id, manager_id, supervisor_id, officer_id, back_office_id, updated_by)
        SELECT connector_user_id, manager_id, supervisor_id, officer_id, back_office_id, updated_by FROM connector_assignments");
    mysqli_query($link, "INSERT IGNORE INTO connector_users (user_id)
        SELECT u.ID FROM " . tn('TBL_USERS') . " u
        LEFT JOIN connector_users c ON c.user_id = u.ID
        WHERE u.ROLE = 'Connector' AND c.user_id IS NULL");

    $leadTable = tn('TBL_LEADS');
    $columns = [];
    $colRes = mysqli_query($link, "SHOW COLUMNS FROM {$leadTable}");
    while ($colRes && ($col = mysqli_fetch_assoc($colRes))) {
        $columns[$col['Field']] = true;
    }
    if (!isset($columns['connector_user_id'])) {
        mysqli_query($link, "ALTER TABLE {$leadTable} ADD COLUMN connector_user_id int(11) DEFAULT NULL, ADD KEY idx_connector_user (connector_user_id)");
    }
    if (!isset($columns['connector_payout_percent'])) {
        mysqli_query($link, "ALTER TABLE {$leadTable} ADD COLUMN connector_payout_percent decimal(5,2) DEFAULT NULL");
    }

    if ($dbName !== '') {
        $done[$dbName] = true;
    }
}

function companyLeadScopeSql(string $alias = 'l'): string
{
    return "({$alias}.connector_user_id IS NULL OR {$alias}.connector_user_id = 0)";
}

function userNormalizedRole(mysqli $link, int $userId): string
{
    if ($userId <= 0) {
        return '';
    }
    $stmt = mysqli_prepare($link, 'SELECT ROLE FROM ' . tn('TBL_USERS') . ' WHERE ID = ? LIMIT 1');
    if (!$stmt) {
        return '';
    }
    mysqli_stmt_bind_param($stmt, 'i', $userId);
    mysqli_stmt_execute($stmt);
    $row = mysqli_stmt_get_result($stmt)->fetch_assoc();
    mysqli_stmt_close($stmt);
    $role = (string)($row['ROLE'] ?? '');
    return function_exists('getNormalizedRole') ? getNormalizedRole($role) : $role;
}

function syncConnectorLeadOwner(mysqli $link, int $leadId, int $assignedTo): void
{
    if ($leadId <= 0) {
        return;
    }
    ensureConnectorSchema($link);
    if (userNormalizedRole($link, $assignedTo) === 'Connector') {
        $stmt = mysqli_prepare($link, 'UPDATE ' . tn('TBL_LEADS') . ' SET connector_user_id = ?, connector_payout_percent = COALESCE(connector_payout_percent, 1.00) WHERE lead_id = ?');
        if (!$stmt) {
            return;
        }
        mysqli_stmt_bind_param($stmt, 'ii', $assignedTo, $leadId);
        mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);
        return;
    }
    $stmt = mysqli_prepare($link, 'UPDATE ' . tn('TBL_LEADS') . ' SET connector_user_id = NULL, connector_payout_percent = NULL WHERE lead_id = ?');
    if (!$stmt) {
        return;
    }
    mysqli_stmt_bind_param($stmt, 'i', $leadId);
    mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);
}

function saveConnectorLeadPayout(mysqli $link, int $leadId, $raw): ?string
{
    if ($raw === null || $raw === '') {
        return null;
    }
    $rate = (float)$raw;
    if ($rate < 0 || $rate > 100) {
        return 'The payout rate must be between 0 and 100.';
    }
    $rateSql = number_format($rate, 2, '.', '');
    $stmt = mysqli_prepare($link, 'UPDATE ' . tn('TBL_LEADS') . ' SET connector_payout_percent = ? WHERE lead_id = ? AND connector_user_id IS NOT NULL AND connector_user_id <> 0');
    if (!$stmt) {
        return 'The payout rate could not be saved.';
    }
    mysqli_stmt_bind_param($stmt, 'si', $rateSql, $leadId);
    $ok = mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);
    return $ok ? null : 'The payout rate could not be saved.';
}

function companyActivityExcludeSql(string $userAlias = 'u'): string
{
    return "({$userAlias}.ROLE IS NULL OR {$userAlias}.ROLE <> 'Connector')";
}

function connectorSeatColumn(string $role): ?string
{
    $norm = function_exists('getNormalizedRole') ? getNormalizedRole($role) : $role;
    return match ($norm) {
        'Manager' => 'manager_id',
        'Supervisor' => 'supervisor_id',
        'Officer' => 'officer_id',
        'Back Office' => 'back_office_id',
        default => null,
    };
}

function connectorUserIds(mysqli $link): array
{
    ensureConnectorSchema($link);
    $ids = [];
    $res = mysqli_query($link, "SELECT ID FROM " . tn('TBL_USERS') . " WHERE ROLE = 'Connector'");
    while ($res && ($row = mysqli_fetch_assoc($res))) {
        $ids[] = (int)$row['ID'];
    }
    return $ids;
}

function viewerCanSeeAllConnectors(string $role, int $userId = 0): bool
{
    $norm = function_exists('getNormalizedRole') ? getNormalizedRole($role) : $role;
    return $userId === 1 || $norm === 'Super Admin' || $norm === 'Admin';
}

function userCanManageConnectorAccounts(string $role, int $userId = 0): bool
{
    if (viewerCanSeeAllConnectors($role, $userId)) {
        return true;
    }
    $norm = function_exists('getNormalizedRole') ? getNormalizedRole($role) : $role;
    return $norm === 'Back Office';
}

function visibleConnectorIds(mysqli $link, int $userId, string $role): array
{
    ensureConnectorSchema($link);
    if (viewerCanSeeAllConnectors($role, $userId)) {
        return connectorUserIds($link);
    }
    $norm = function_exists('getNormalizedRole') ? getNormalizedRole($role) : $role;
    if ($norm === 'Connector') {
        return [$userId];
    }
    $column = connectorSeatColumn($role);
    if ($column === null || $userId <= 0) {
        return [];
    }
    $ids = [];
    $stmt = mysqli_prepare($link, "SELECT user_id FROM connector_users WHERE {$column} = ?");
    if (!$stmt) {
        return [];
    }
    mysqli_stmt_bind_param($stmt, 'i', $userId);
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    while ($res && ($row = mysqli_fetch_assoc($res))) {
        $ids[] = (int)$row['user_id'];
    }
    mysqli_stmt_close($stmt);
    return $ids;
}

function userHasConnectorSeat(mysqli $link, int $userId, string $role): bool
{
    return visibleConnectorIds($link, $userId, $role) !== [];
}

function userManagesAssignedConnector(mysqli $link, int $userId, string $role): bool
{
    $norm = function_exists('getNormalizedRole') ? getNormalizedRole($role) : $role;
    if (!in_array($norm, ['Manager', 'Supervisor', 'Officer', 'Back Office'], true)) {
        return false;
    }
    return visibleConnectorIds($link, $userId, $role) !== [];
}

function canViewConnector(mysqli $link, int $connectorId, int $userId, string $role): bool
{
    return $connectorId > 0 && in_array($connectorId, visibleConnectorIds($link, $userId, $role), true);
}

function canSeeConnectorPayout(int $userId, string $role, int $connectorId): bool
{
    if (viewerCanSeeAllConnectors($role, $userId)) {
        return true;
    }
    $norm = function_exists('getNormalizedRole') ? getNormalizedRole($role) : $role;
    return $norm === 'Connector' && $userId === $connectorId;
}

function canEditConnectorPayout(string $role, int $userId = 0): bool
{
    return viewerCanSeeAllConnectors($role, $userId);
}

function canModifyConnectorLead(mysqli $link, array $lead, int $userId, string $role): bool
{
    $connectorId = (int)($lead['connector_user_id'] ?? 0);
    return canViewConnector($link, $connectorId, $userId, $role);
}

function connectorUserOptions(mysqli $link, int $userId, string $role): array
{
    $ids = visibleConnectorIds($link, $userId, $role);
    if ($ids === []) {
        return [];
    }
    $in = implode(',', array_map('intval', $ids));
    $res = mysqli_query(
        $link,
        "SELECT ID, NAME, LOGIN_ID, ROLE, TEAM_ID FROM " . tn('TBL_USERS') . " WHERE ID IN ({$in}) AND ROLE = 'Connector' AND (STATUS = 'Active' OR STATUS = '1' OR STATUS = 1) ORDER BY NAME"
    );
    return $res ? mysqli_fetch_all($res, MYSQLI_ASSOC) : [];
}

function connectorAssignment(mysqli $link, int $connectorId): array
{
    ensureConnectorSchema($link);
    $empty = ['manager_id' => null, 'supervisor_id' => null, 'officer_id' => null, 'back_office_id' => null];
    $stmt = mysqli_prepare($link, 'SELECT manager_id, supervisor_id, officer_id, back_office_id FROM connector_users WHERE user_id = ? LIMIT 1');
    if (!$stmt) {
        return $empty;
    }
    mysqli_stmt_bind_param($stmt, 'i', $connectorId);
    mysqli_stmt_execute($stmt);
    $row = mysqli_stmt_get_result($stmt)->fetch_assoc();
    mysqli_stmt_close($stmt);
    if (!$row) {
        return $empty;
    }
    foreach ($empty as $key => $_) {
        $empty[$key] = !empty($row[$key]) ? (int)$row[$key] : null;
    }
    return $empty;
}

function connectorSeatChoices(mysqli $link, string $role): array
{
    $want = function_exists('getNormalizedRole') ? getNormalizedRole($role) : $role;
    $res = mysqli_query($link, "SELECT ID, NAME, LOGIN_ID, ROLE FROM " . tn('TBL_USERS') . " WHERE (STATUS = 'Active' OR STATUS = '1' OR STATUS = 1) ORDER BY NAME");
    $rows = [];
    while ($res && ($row = mysqli_fetch_assoc($res))) {
        $norm = function_exists('getNormalizedRole') ? getNormalizedRole((string)$row['ROLE']) : (string)$row['ROLE'];
        if ($norm === $want) {
            $rows[] = $row;
        }
    }
    return $rows;
}

function saveConnectorSeats(mysqli $link, int $connectorId, array $input, int $actorId): ?string
{
    ensureConnectorSchema($link);
    $seatRoles = [
        'manager_id' => 'Manager',
        'supervisor_id' => 'Supervisor',
        'officer_id' => 'Officer',
        'back_office_id' => 'Back Office',
    ];
    $values = [];
    $seen = [];
    foreach ($seatRoles as $column => $roleName) {
        $raw = (int)($input[$column] ?? $input['seat_' . $column] ?? 0);
        if ($raw <= 0) {
            $values[$column] = null;
            continue;
        }
        if (isset($seen[$raw])) {
            return 'One person can hold only one seat on a connector.';
        }
        $seen[$raw] = true;
        $stmt = mysqli_prepare($link, "SELECT ROLE FROM " . tn('TBL_USERS') . " WHERE ID = ? AND (STATUS = 'Active' OR STATUS = '1' OR STATUS = 1) LIMIT 1");
        if (!$stmt) {
            return 'The connector seats could not be saved.';
        }
        mysqli_stmt_bind_param($stmt, 'i', $raw);
        mysqli_stmt_execute($stmt);
        $row = mysqli_stmt_get_result($stmt)->fetch_assoc();
        mysqli_stmt_close($stmt);
        $norm = function_exists('getNormalizedRole') ? getNormalizedRole((string)($row['ROLE'] ?? '')) : (string)($row['ROLE'] ?? '');
        if ($norm !== $roleName) {
            return 'The ' . $roleName . ' seat must be an active ' . $roleName . '.';
        }
        $values[$column] = $raw;
    }

    $managerId = (int)($values['manager_id'] ?? 0);
    $supervisorId = (int)($values['supervisor_id'] ?? 0);
    $officerId = (int)($values['officer_id'] ?? 0);
    $backOfficeId = (int)($values['back_office_id'] ?? 0);
    $stmt = mysqli_prepare(
        $link,
        'INSERT INTO connector_users (user_id, manager_id, supervisor_id, officer_id, back_office_id, updated_by)
         VALUES (?, NULLIF(?, 0), NULLIF(?, 0), NULLIF(?, 0), NULLIF(?, 0), ?)
         ON DUPLICATE KEY UPDATE manager_id = NULLIF(?, 0), supervisor_id = NULLIF(?, 0), officer_id = NULLIF(?, 0), back_office_id = NULLIF(?, 0), updated_by = ?'
    );
    if (!$stmt) {
        return 'The connector seats could not be saved.';
    }
    mysqli_stmt_bind_param(
        $stmt,
        'iiiiiiiiiii',
        $connectorId,
        $managerId,
        $supervisorId,
        $officerId,
        $backOfficeId,
        $actorId,
        $managerId,
        $supervisorId,
        $officerId,
        $backOfficeId,
        $actorId
    );
    $ok = mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);
    return $ok ? null : 'The connector seats could not be saved.';
}

function clearConnectorSeats(mysqli $link, int $connectorId): void
{
    ensureConnectorSchema($link);
    $stmt = mysqli_prepare($link, 'DELETE FROM connector_users WHERE user_id = ?');
    if (!$stmt) {
        return;
    }
    mysqli_stmt_bind_param($stmt, 'i', $connectorId);
    mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);
}

function listConnectorAccounts(mysqli $link): array
{
    ensureConnectorSchema($link);
    $users = tn('TBL_USERS');
    $leads = tn('TBL_LEADS');
    $sql = "SELECT c.user_id, u.NAME, u.MOBILE, u.LOGIN_ID, u.STATUS,
            c.manager_id, c.supervisor_id, c.officer_id, c.back_office_id,
            mgr.NAME AS manager_name, sup.NAME AS supervisor_name,
            offi.NAME AS officer_name, bo.NAME AS back_office_name,
            (SELECT COUNT(*) FROM {$leads} l WHERE l.connector_user_id = c.user_id) AS lead_count
            FROM connector_users c
            INNER JOIN {$users} u ON u.ID = c.user_id
            LEFT JOIN {$users} mgr ON mgr.ID = c.manager_id
            LEFT JOIN {$users} sup ON sup.ID = c.supervisor_id
            LEFT JOIN {$users} offi ON offi.ID = c.officer_id
            LEFT JOIN {$users} bo ON bo.ID = c.back_office_id
            ORDER BY u.NAME";
    $res = mysqli_query($link, $sql);
    return $res ? mysqli_fetch_all($res, MYSQLI_ASSOC) : [];
}

function connectorAccount(mysqli $link, int $userId): ?array
{
    ensureConnectorSchema($link);
    $stmt = mysqli_prepare(
        $link,
        "SELECT c.user_id, u.NAME, u.MOBILE, u.LOGIN_ID, u.STATUS, c.manager_id, c.supervisor_id, c.officer_id, c.back_office_id
         FROM connector_users c
         INNER JOIN " . tn('TBL_USERS') . " u ON u.ID = c.user_id
         WHERE c.user_id = ? LIMIT 1"
    );
    if (!$stmt) {
        return null;
    }
    mysqli_stmt_bind_param($stmt, 'i', $userId);
    mysqli_stmt_execute($stmt);
    $row = mysqli_stmt_get_result($stmt)->fetch_assoc();
    mysqli_stmt_close($stmt);
    return $row ?: null;
}

function saveConnectorAccount(mysqli $link, array $input, int $actorId): array
{
    ensureConnectorSchema($link);
    $userId = (int)($input['user_id'] ?? 0);
    $name = trim((string)($input['name'] ?? ''));
    $mobile = trim((string)($input['mobile'] ?? ''));
    $keepExistingMobile = $userId > 0 && $mobile === '';
    $login = trim((string)($input['login_id'] ?? ''));
    $password = (string)($input['password'] ?? '');
    $status = (string)($input['status'] ?? 'Active');
    if (!preg_match('/^[a-zA-Z ]+$/', $name)) {
        return ['ok' => false, 'message' => 'Enter the connector name using letters only.'];
    }
    if (!$keepExistingMobile && !preg_match('/^[6-9][0-9]{9}$/', $mobile)) {
        return ['ok' => false, 'message' => 'Enter a valid 10-digit mobile number.'];
    }
    if (!filter_var($login, FILTER_VALIDATE_EMAIL)) {
        return ['ok' => false, 'message' => 'Enter a valid login email.'];
    }
    if (!in_array($status, ['Active', 'Inactive', 'Suspended'], true)) {
        return ['ok' => false, 'message' => 'Choose a valid account status.'];
    }
    if ($userId <= 0 && strlen($password) < 6) {
        return ['ok' => false, 'message' => 'Password must be at least 6 characters.'];
    }
    if ($userId > 0 && $password !== '' && strlen($password) < 6) {
        return ['ok' => false, 'message' => 'Password must be at least 6 characters.'];
    }

    $dupSql = 'SELECT ID FROM ' . tn('TBL_USERS') . ' WHERE (LOGIN_ID = ? OR EMAIL = ?' . ($keepExistingMobile ? '' : ' OR MOBILE = ?') . ') AND ID <> ? LIMIT 1';
    $dup = mysqli_prepare($link, $dupSql);
    if (!$dup) {
        return ['ok' => false, 'message' => 'The connector account could not be saved.'];
    }
    if ($keepExistingMobile) {
        mysqli_stmt_bind_param($dup, 'ssi', $login, $login, $userId);
    } else {
        mysqli_stmt_bind_param($dup, 'sssi', $login, $login, $mobile, $userId);
    }
    mysqli_stmt_execute($dup);
    if (mysqli_stmt_get_result($dup)->fetch_assoc()) {
        mysqli_stmt_close($dup);
        return ['ok' => false, 'message' => 'That mobile number or login email is already used.'];
    }
    mysqli_stmt_close($dup);

    $roleId = 0;
    $roleRes = mysqli_query($link, "SELECT id FROM " . tn('TBL_ROLES') . " WHERE role_name = 'Connector' LIMIT 1");
    if ($roleRes && ($roleRow = mysqli_fetch_assoc($roleRes))) {
        $roleId = (int)$roleRow['id'];
    }

    mysqli_begin_transaction($link);
    if ($userId <= 0) {
        $hash = password_hash($password, PASSWORD_DEFAULT);
        $role = 'Connector';
        $stmt = mysqli_prepare(
            $link,
            'INSERT INTO ' . tn('TBL_USERS') . ' (NAME, MOBILE, LOGIN_ID, EMAIL, PASSWORD, ROLE, role_id, TEAM_ID, STATUS, JOIN_DATE) VALUES (?, ?, ?, ?, ?, ?, NULLIF(?, 0), NULL, ?, NOW())'
        );
        if (!$stmt) {
            mysqli_rollback($link);
            return ['ok' => false, 'message' => 'The connector account could not be saved.'];
        }
        mysqli_stmt_bind_param($stmt, 'ssssssis', $name, $mobile, $login, $login, $hash, $role, $roleId, $status);
        if (!mysqli_stmt_execute($stmt)) {
            mysqli_stmt_close($stmt);
            mysqli_rollback($link);
            return ['ok' => false, 'message' => 'The connector account could not be saved.'];
        }
        $userId = (int)mysqli_insert_id($link);
        mysqli_stmt_close($stmt);
    } else {
        if ($keepExistingMobile) {
            $sql = 'UPDATE ' . tn('TBL_USERS') . ' SET NAME = ?, LOGIN_ID = ?, EMAIL = ?, ROLE = \'Connector\', role_id = NULLIF(?, 0), TEAM_ID = NULL, STATUS = ?';
            $types = 'sssis';
            $params = [$name, $login, $login, $roleId, $status];
        } else {
            $sql = 'UPDATE ' . tn('TBL_USERS') . ' SET NAME = ?, MOBILE = ?, LOGIN_ID = ?, EMAIL = ?, ROLE = \'Connector\', role_id = NULLIF(?, 0), TEAM_ID = NULL, STATUS = ?';
            $types = 'ssssis';
            $params = [$name, $mobile, $login, $login, $roleId, $status];
        }
        if ($password !== '') {
            $hash = password_hash($password, PASSWORD_DEFAULT);
            $sql .= ', PASSWORD = ?';
            $types .= 's';
            $params[] = $hash;
        }
        $sql .= ' WHERE ID = ? AND ROLE = \'Connector\'';
        $types .= 'i';
        $params[] = $userId;
        $stmt = mysqli_prepare($link, $sql);
        if (!$stmt) {
            mysqli_rollback($link);
            return ['ok' => false, 'message' => 'The connector account could not be saved.'];
        }
        mysqli_stmt_bind_param($stmt, $types, ...$params);
        if (!mysqli_stmt_execute($stmt) || mysqli_stmt_affected_rows($stmt) < 0) {
            mysqli_stmt_close($stmt);
            mysqli_rollback($link);
            return ['ok' => false, 'message' => 'The connector account could not be saved.'];
        }
        mysqli_stmt_close($stmt);
    }

    $seatError = saveConnectorSeats($link, $userId, $input, $actorId);
    if ($seatError !== null) {
        mysqli_rollback($link);
        return ['ok' => false, 'message' => $seatError];
    }
    mysqli_commit($link);
    return ['ok' => true, 'user_id' => $userId];
}

function connectorStageOptions(): array
{
    return [
        'NEW' => 'New',
        'FOLLOWUP' => 'Follow up',
        'DOC_PICKUP' => 'Doc pickup',
        'REWORK' => 'Rework',
        'LOGIN_QUEUE' => 'Login queue',
        'LOGIN' => 'Login',
        'HOLD' => 'Hold',
        'PENDING' => 'Pending',
        'BANK_UNDERWRITING' => 'Bank underwriting',
        'SANCTIONED' => 'Sanctioned',
        'DISBURSED' => 'Disbursed',
        'REJECT' => 'Rejected',
    ];
}

function connectorLeadStageKey(array $lead): string
{
    $case = strtoupper(trim((string)($lead['login_case_status'] ?? '')));
    if ($case !== '' && $case !== 'REWORK') {
        return $case;
    }
    $sales = strtoupper(trim((string)($lead['lead_stage_new'] ?? 'NEW')));
    return $sales !== '' ? $sales : 'NEW';
}

function connectorApplyStage(mysqli $link, int $leadId, string $stage, int $actorId): bool
{
    $stage = strtoupper(trim($stage));
    if (!isset(connectorStageOptions()[$stage])) {
        return false;
    }
    $caseStages = ['LOGIN_QUEUE', 'LOGIN', 'HOLD', 'PENDING', 'BANK_UNDERWRITING', 'SANCTIONED', 'DISBURSED', 'REJECT'];
    $salesStage = in_array($stage, $caseStages, true) ? ($stage === 'REJECT' ? 'REJECT' : 'DOC_PICKUP') : $stage;
    $caseStatus = in_array($stage, $caseStages, true) ? $stage : null;
    $leadStatus = function_exists('syncLegacyLeadStatus') ? syncLegacyLeadStatus($salesStage, $caseStatus) : 'LEAD';
    $legacy = function_exists('mapLegacyLeadStatusFromNew') ? mapLegacyLeadStatusFromNew($leadStatus) : 'New';
    $locked = in_array($stage, ['DISBURSED', 'REJECT'], true) ? 1 : 0;
    $caseBind = $caseStatus ?? '';
    $stmt = mysqli_prepare(
        $link,
        'UPDATE ' . tn('TBL_LEADS') . ' SET lead_stage_new = ?, login_case_status = NULLIF(?, \'\'), lead_status_new = ?, lead_status = ?, is_locked_final = ?, updated_by = ?, updated_at = NOW() WHERE lead_id = ?'
    );
    if (!$stmt) {
        return false;
    }
    mysqli_stmt_bind_param($stmt, 'ssssiii', $salesStage, $caseBind, $leadStatus, $legacy, $locked, $actorId, $leadId);
    $ok = mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);
    return $ok;
}

function connectorLeads(mysqli $link, int $connectorId, bool $includeRate): array
{
    ensureConnectorSchema($link);
    $rateSql = $includeRate ? ', connector_payout_percent' : '';
    $stmt = mysqli_prepare(
        $link,
        "SELECT lead_id, NAME, MOBILE, COMPANY_NAME, remarks, lead_stage_new, login_case_status, created_at {$rateSql}
         FROM " . tn('TBL_LEADS') . " WHERE connector_user_id = ? ORDER BY lead_id DESC"
    );
    if (!$stmt) {
        return [];
    }
    mysqli_stmt_bind_param($stmt, 'i', $connectorId);
    mysqli_stmt_execute($stmt);
    $rows = mysqli_stmt_get_result($stmt)->fetch_all(MYSQLI_ASSOC);
    mysqli_stmt_close($stmt);
    return $rows ?: [];
}

function connectorLeadById(mysqli $link, int $leadId, bool $includeRate): ?array
{
    ensureConnectorSchema($link);
    $rateSql = $includeRate ? ', connector_payout_percent' : '';
    $stmt = mysqli_prepare(
        $link,
        "SELECT lead_id, connector_user_id, cust_id, NAME, MOBILE, COMPANY_NAME, remarks, lead_stage_new, login_case_status {$rateSql}
         FROM " . tn('TBL_LEADS') . " WHERE lead_id = ? LIMIT 1"
    );
    if (!$stmt) {
        return null;
    }
    mysqli_stmt_bind_param($stmt, 'i', $leadId);
    mysqli_stmt_execute($stmt);
    $row = mysqli_stmt_get_result($stmt)->fetch_assoc();
    mysqli_stmt_close($stmt);
    return $row ?: null;
}

function connectorFileHistory(mysqli $link, int $connectorId, int $limit = 30): array
{
    $leadIds = [];
    $stmt = mysqli_prepare($link, 'SELECT lead_id FROM ' . tn('TBL_LEADS') . ' WHERE connector_user_id = ?');
    if ($stmt) {
        mysqli_stmt_bind_param($stmt, 'i', $connectorId);
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        while ($res && ($row = mysqli_fetch_assoc($res))) {
            $leadIds[] = (int)$row['lead_id'];
        }
        mysqli_stmt_close($stmt);
    }
    $parts = ['a.USER_ID = ' . (int)$connectorId];
    if ($leadIds !== []) {
        $in = implode(',', $leadIds);
        $parts[] = "a.AFFECTED_IDS IN ({$in})";
    }
    $where = implode(' OR ', $parts);
    $limit = max(1, min(200, $limit));
    $sql = "SELECT a.LOG_ID, a.ACTION_TYPE, a.ACTION_DETAILS, a.LOG_TIME, u.NAME AS actor_name
            FROM " . tn('TBL_ACTIVITY_LOG') . " a
            LEFT JOIN " . tn('TBL_USERS') . " u ON u.ID = a.USER_ID
            WHERE {$where}
            ORDER BY a.LOG_ID DESC LIMIT {$limit}";
    $res = mysqli_query($link, $sql);
    return $res ? mysqli_fetch_all($res, MYSQLI_ASSOC) : [];
}
