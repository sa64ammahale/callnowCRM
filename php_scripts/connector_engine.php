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
    mysqli_query($link, "INSERT IGNORE INTO " . tn('TBL_ROLE_PERMISSIONS') . " (role, permission_key, permission_value) VALUES ('Connector', 'manage_leads', 1)");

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
    $stmt = mysqli_prepare($link, "SELECT connector_user_id FROM connector_assignments WHERE {$column} = ?");
    if (!$stmt) {
        return [];
    }
    mysqli_stmt_bind_param($stmt, 'i', $userId);
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    while ($res && ($row = mysqli_fetch_assoc($res))) {
        $ids[] = (int)$row['connector_user_id'];
    }
    mysqli_stmt_close($stmt);
    return $ids;
}

function userHasConnectorSeat(mysqli $link, int $userId, string $role): bool
{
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
    $stmt = mysqli_prepare($link, 'SELECT manager_id, supervisor_id, officer_id, back_office_id FROM connector_assignments WHERE connector_user_id = ? LIMIT 1');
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
    $role = function_exists('getNormalizedRole') ? getNormalizedRole($role) : $role;
    $stmt = mysqli_prepare($link, "SELECT ID, NAME, LOGIN_ID FROM " . tn('TBL_USERS') . " WHERE ROLE = ? AND (STATUS = 'Active' OR STATUS = '1' OR STATUS = 1) ORDER BY NAME");
    if (!$stmt) {
        return [];
    }
    mysqli_stmt_bind_param($stmt, 's', $role);
    mysqli_stmt_execute($stmt);
    $rows = mysqli_stmt_get_result($stmt)->fetch_all(MYSQLI_ASSOC);
    mysqli_stmt_close($stmt);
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
        'INSERT INTO connector_assignments (connector_user_id, manager_id, supervisor_id, officer_id, back_office_id, updated_by)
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
    $stmt = mysqli_prepare($link, 'DELETE FROM connector_assignments WHERE connector_user_id = ?');
    if (!$stmt) {
        return;
    }
    mysqli_stmt_bind_param($stmt, 'i', $connectorId);
    mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);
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

function connectorFileHistory(mysqli $link, int $connectorId): array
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
    $sql = "SELECT a.LOG_ID, a.ACTION_TYPE, a.ACTION_DETAILS, a.LOG_TIME, u.NAME AS actor_name
            FROM " . tn('TBL_ACTIVITY_LOG') . " a
            LEFT JOIN " . tn('TBL_USERS') . " u ON u.ID = a.USER_ID
            WHERE {$where}
            ORDER BY a.LOG_ID DESC LIMIT 30";
    $res = mysqli_query($link, $sql);
    return $res ? mysqli_fetch_all($res, MYSQLI_ASSOC) : [];
}
