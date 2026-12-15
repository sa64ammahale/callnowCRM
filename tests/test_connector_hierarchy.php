<?php
ini_set('display_errors', '1');
error_reporting(E_ALL);

require_once __DIR__ . '/../php_scripts/config.php';
require_once __DIR__ . '/../php_scripts/hierarchy_engine.php';
require_once __DIR__ . '/../modules/leads/lead_common.php';

function connector_fail(string $message): void
{
    fwrite(STDERR, "FAIL: {$message}\n");
    exit(1);
}

ensureConnectorSchema($link);
$suffix = substr(str_replace('.', '', uniqid('', true)), -8);
$link->begin_transaction();

$insertUser = $link->prepare('INSERT INTO ' . tn('TBL_USERS') . ' (NAME, MOBILE, LOGIN_ID, EMAIL, PASSWORD, ROLE, STATUS) VALUES (?, ?, ?, ?, ?, ?, \'Active\')');
if (!$insertUser) {
    connector_fail('user prepare: ' . $link->error);
}
$users = [];
foreach (['Connector' => 'connector', 'Officer' => 'officer', 'Officer' => 'other'] as $role => $key) {
    if (isset($users[$key])) {
        continue;
    }
}
$specs = [
    'connector' => 'Connector',
    'officer' => 'Officer',
    'other' => 'Officer',
];
foreach ($specs as $key => $role) {
    $name = 'Conn ' . $key;
    $mobile = '8' . substr(preg_replace('/\D/', '', $suffix . $key), 0, 9);
    $mobile = str_pad(substr($mobile, 0, 10), 10, '0');
    $login = $key . $suffix . '@example.test';
    $pass = 'x';
    $insertUser->bind_param('ssssss', $name, $mobile, $login, $login, $pass, $role);
    if (!$insertUser->execute()) {
        connector_fail('user insert ' . $key . ': ' . $insertUser->error);
    }
    $users[$key] = (int)$link->insert_id;
}
$insertUser->close();

$seatError = saveConnectorSeats($link, $users['connector'], [
    'officer_id' => $users['officer'],
], 1);
if ($seatError !== null) {
    connector_fail($seatError);
}

$lead = $link->prepare('INSERT INTO ' . tn('TBL_LEADS') . ' (NAME, MOBILE, connector_user_id, connector_payout_percent, assigned_to, created_by) VALUES (?, ?, ?, 1.00, ?, ?)');
$leadName = 'Connector File';
$leadMobile = '90000' . substr($suffix, 0, 5);
$lead->bind_param('ssiii', $leadName, $leadMobile, $users['connector'], $users['connector'], $users['connector']);
if (!$lead->execute()) {
    connector_fail('lead insert: ' . $lead->error);
}
$leadId = (int)$link->insert_id;
$lead->close();

$scope = companyLeadScopeSql('l');
$check = $link->query('SELECT lead_id FROM ' . tn('TBL_LEADS') . " l WHERE l.lead_id = {$leadId} AND {$scope}");
if ($check && $check->fetch_assoc()) {
    connector_fail('connector lead was included in the company lead scope');
}

if (!canViewConnector($link, $users['connector'], $users['officer'], 'Officer')) {
    connector_fail('officer seat cannot see the connector');
}
if (canViewConnector($link, $users['connector'], $users['other'], 'Officer')) {
    connector_fail('unassigned officer can see the connector');
}

$hidden = connectorLeads($link, $users['connector'], false);
if ($hidden === [] || array_key_exists('connector_payout_percent', $hidden[0])) {
    connector_fail('seat result included the payout rate');
}
$shown = connectorLeads($link, $users['connector'], true);
if (!array_key_exists('connector_payout_percent', $shown[0]) || (float)$shown[0]['connector_payout_percent'] !== 1.0) {
    connector_fail('admin result did not include the default 1 percent rate');
}

$names = array_column(connectorUserOptions($link, $users['officer'], 'Officer'), 'ID');
if (!in_array($users['connector'], array_map('intval', $names), true)) {
    connector_fail('officer seat user list omitted the connector');
}
$otherNames = connectorUserOptions($link, $users['other'], 'Officer');
if ($otherNames !== []) {
    connector_fail('unassigned officer user list included a connector');
}

$edited = connectorApplyStage($link, $leadId, 'LOGIN_QUEUE', $users['officer']);
$after = connectorLeadById($link, $leadId, false);
if (!$edited || connectorLeadStageKey($after) !== 'LOGIN_QUEUE') {
    connector_fail('officer seat could not move the lead');
}

$rate = '2.50';
$rateStmt = $link->prepare('UPDATE ' . tn('TBL_LEADS') . ' SET connector_payout_percent = ? WHERE lead_id = ?');
$rateStmt->bind_param('si', $rate, $leadId);
$rateStmt->execute();
$rateStmt->close();
$rated = connectorLeadById($link, $leadId, true);
if ((float)$rated['connector_payout_percent'] !== 2.5) {
    connector_fail('rate was not changed to 2.5');
}

if (!userManagesAssignedConnector($link, $users['officer'], 'Officer')) {
    connector_fail('seated officer was not treated as managing the connector');
}
if (userManagesAssignedConnector($link, $users['other'], 'Officer')) {
    connector_fail('unseated officer was treated as managing a connector');
}
if (userManagesAssignedConnector($link, $users['connector'], 'Connector')) {
    connector_fail('the connector login was treated as a seat manager');
}

if (getHierarchyLeadFilterSQL($link, $users['connector'], 'Connector') !== '1=0') {
    connector_fail('connector company filter was not empty');
}

$officerSql = getOperationalLeadAccessCondition($link, 'l', $users['officer'], 'Officer');
$officerSee = $link->query('SELECT lead_id FROM ' . tn('TBL_LEADS') . " l WHERE l.lead_id = {$leadId} AND ({$officerSql})");
if (!$officerSee || !$officerSee->fetch_assoc()) {
    connector_fail('seated officer cannot see the connector lead on the sheet');
}
$otherSql = getOperationalLeadAccessCondition($link, 'l', $users['other'], 'Officer');
$otherSee = $link->query('SELECT lead_id FROM ' . tn('TBL_LEADS') . " l WHERE l.lead_id = {$leadId} AND ({$otherSql})");
if ($otherSee && $otherSee->fetch_assoc()) {
    connector_fail('unseated officer can see the connector lead on the sheet');
}
$connectorSql = getOperationalLeadAccessCondition($link, 'l', $users['connector'], 'Connector');
$connectorSee = $link->query('SELECT lead_id FROM ' . tn('TBL_LEADS') . " l WHERE l.lead_id = {$leadId} AND ({$connectorSql})");
if (!$connectorSee || !$connectorSee->fetch_assoc()) {
    connector_fail('connector cannot see their own lead on the sheet');
}

$outsideName = 'Outside Connector';
$outsideMobile = '83333' . substr($suffix, 0, 5);
$outsideLogin = 'outside' . $suffix . '@example.test';
$outsidePass = 'x';
$outsideRole = 'Connector';
$insertOutside = $link->prepare('INSERT INTO ' . tn('TBL_USERS') . ' (NAME, MOBILE, LOGIN_ID, EMAIL, PASSWORD, ROLE, STATUS) VALUES (?, ?, ?, ?, ?, ?, \'Active\')');
$insertOutside->bind_param('ssssss', $outsideName, $outsideMobile, $outsideLogin, $outsideLogin, $outsidePass, $outsideRole);
if (!$insertOutside->execute()) {
    connector_fail('outside connector insert: ' . $insertOutside->error);
}
$outsideId = (int)$link->insert_id;
$insertOutside->close();
$owned = $link->prepare('INSERT INTO ' . tn('TBL_LEADS') . ' (NAME, MOBILE, connector_user_id, connector_payout_percent, assigned_to, created_by) VALUES (?, ?, ?, 1.00, ?, ?)');
$ownedName = 'Officer Connector File';
$ownedMobile = '82222' . substr($suffix, 0, 5);
$owned->bind_param('ssiii', $ownedName, $ownedMobile, $outsideId, $users['other'], $users['other']);
if (!$owned->execute()) {
    connector_fail('owned lead insert: ' . $owned->error);
}
$ownedId = (int)$link->insert_id;
$owned->close();
$ownedSee = $link->query('SELECT lead_id FROM ' . tn('TBL_LEADS') . " l WHERE l.lead_id = {$ownedId} AND ({$otherSql})");
if (!$ownedSee || !$ownedSee->fetch_assoc()) {
    connector_fail('officer cannot open a connector lead assigned to them');
}
$ownedOther = $link->query('SELECT lead_id FROM ' . tn('TBL_LEADS') . " l WHERE l.lead_id = {$ownedId} AND ({$officerSql})");
if ($ownedOther && $ownedOther->fetch_assoc()) {
    connector_fail('unrelated officer can open a connector lead assigned to someone else');
}

syncConnectorLeadOwner($link, $leadId, $users['other']);
$cleared = connectorLeadById($link, $leadId, true);
if ((int)($cleared['connector_user_id'] ?? 0) !== 0) {
    connector_fail('reassigning away from a connector did not clear ownership');
}
syncConnectorLeadOwner($link, $leadId, $users['connector']);
$restored = connectorLeadById($link, $leadId, true);
if ((int)($restored['connector_user_id'] ?? 0) !== $users['connector'] || (float)($restored['connector_payout_percent'] ?? 0) !== 1.0) {
    connector_fail('reassigning to a connector did not restore the default rate');
}

$link->rollback();
echo "OK\n";
