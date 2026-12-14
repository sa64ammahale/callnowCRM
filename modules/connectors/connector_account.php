<?php
require_once __DIR__ . '/_context.php';

if (!$canManageAccounts) {
    http_response_code(403);
    exit('Only Admin and Super Admin can add or edit a connector.');
}

$accountId = (int)($_GET['account'] ?? $_POST['user_id'] ?? 0);
$account = $accountId > 0 ? connectorAccount($link, $accountId) : null;
$message = '';
$messageType = 'success';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        $message = 'Invalid session token.';
        $messageType = 'danger';
    } else {
        $savedAccount = saveConnectorAccount($link, $_POST, $viewerId);
        if (empty($savedAccount['ok'])) {
            $message = (string)($savedAccount['message'] ?? 'The connector account could not be saved.');
            $messageType = 'danger';
            $accountId = (int)($_POST['user_id'] ?? 0);
            $account = $accountId > 0 ? connectorAccount($link, $accountId) : null;
        } else {
            header('Location: ' . connectorPageUrl('connector_account.php', [
                'account' => (int)$savedAccount['user_id'],
                'saved' => 1,
            ]));
            exit;
        }
    }
}

if (isset($_GET['saved'])) {
    $message = 'Connector account saved.';
}
if ($accountId > 0 && !$account && $message === '') {
    $message = 'That connector account was not found.';
    $messageType = 'danger';
}

$draft = [
    'NAME' => (string)($account['NAME'] ?? ''),
    'MOBILE' => (string)($account['MOBILE'] ?? ''),
    'LOGIN_ID' => (string)($account['LOGIN_ID'] ?? ''),
    'STATUS' => (string)($account['STATUS'] ?? 'Active'),
    'manager_id' => (int)($account['manager_id'] ?? 0),
    'supervisor_id' => (int)($account['supervisor_id'] ?? 0),
    'officer_id' => (int)($account['officer_id'] ?? 0),
    'back_office_id' => (int)($account['back_office_id'] ?? 0),
];
if ($messageType === 'danger' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $draft['NAME'] = (string)($_POST['name'] ?? '');
    $draft['MOBILE'] = (string)($_POST['mobile'] ?? '');
    $draft['LOGIN_ID'] = (string)($_POST['login_id'] ?? '');
    $draft['STATUS'] = (string)($_POST['status'] ?? 'Active');
    foreach (['manager_id', 'supervisor_id', 'officer_id', 'back_office_id'] as $seat) {
        $draft[$seat] = (int)($_POST[$seat] ?? 0);
    }
}

$seatFields = [
    'manager_id' => ['Manager', 'Opens these files from the manager seat. Does not inherit other connectors on their team.', connectorSeatChoices($link, 'Manager')],
    'supervisor_id' => ['Supervisor', 'Opens these files from the supervisor seat.', connectorSeatChoices($link, 'Supervisor')],
    'officer_id' => ['Officer', 'Every active officer, including sales officers and telecallers.', connectorSeatChoices($link, 'Officer')],
    'back_office_id' => ['Back Office', 'Opens these files from the back office seat.', connectorSeatChoices($link, 'Back Office')],
];

$filledSeats = 0;
foreach (['manager_id', 'supervisor_id', 'officer_id', 'back_office_id'] as $seat) {
    if ((int)$draft[$seat] > 0) {
        $filledSeats++;
    }
}
$leadCount = 0;
if ($account) {
    $countStmt = mysqli_prepare($link, 'SELECT COUNT(*) FROM ' . tn('TBL_LEADS') . ' WHERE connector_user_id = ?');
    if ($countStmt) {
        $uid = (int)$account['user_id'];
        mysqli_stmt_bind_param($countStmt, 'i', $uid);
        mysqli_stmt_execute($countStmt);
        $leadCount = (int)(mysqli_stmt_get_result($countStmt)->fetch_row()[0] ?? 0);
        mysqli_stmt_close($countStmt);
    }
}

$pageTitle = ($account ? 'Edit connector' : 'Add connector') . ' - CallNow CRM';
$connectorNavId = $account ? (int)$account['user_id'] : 0;
$connectorNavCurrent = 'connector_account.php';
include __DIR__ . '/../../php_scripts/header.php';

$actions = '<a class="btn btn-outline-secondary btn-sm" href="' . connectorEsc(connectorPageUrl('connector_accounts.php')) . '">All accounts</a>';
if ($account) {
    $actions .= '<a class="btn btn-outline-primary btn-sm" href="' . connectorEsc(connectorPageUrl('connector_files.php', ['connector_id' => (int)$account['user_id']])) . '">Open files</a>';
}
$showForm = $accountId === 0 || $account;
?>
<div class="container-fluid px-3 py-3">
    <?php
        connectorModuleHeader(
            $account ? 'Edit account' : 'Add account',
            $account ? 'Edit connector' : 'Add connector',
            'A connector signs in on the website without a team. One person can hold only one seat on this connector.',
            $actions,
            $account ? (int)$account['user_id'] : 0
        );
        connectorAlert($message, $messageType);
    ?>

    <?php if ($account): ?>
    <div class="row row-cols-2 row-cols-lg-4 g-3 mb-3">
        <div class="col"><div class="metric-card h-100"><div class="metric-label">Status</div><div class="metric-value text-<?= connectorStatusClass((string)$account['STATUS']) ?>"><?= connectorEsc($account['STATUS']) ?></div><div class="text-muted small">Inactive and suspended cannot sign in</div></div></div>
        <div class="col"><div class="metric-card h-100"><div class="metric-label">Files</div><div class="metric-value"><?= number_format($leadCount) ?></div><div class="text-muted small">Leads on this connector</div></div></div>
        <div class="col"><div class="metric-card h-100"><div class="metric-label">Seats filled</div><div class="metric-value"><?= $filledSeats ?> / 4</div><div class="text-muted small">Empty seats stay open</div></div></div>
        <div class="col"><div class="metric-card h-100"><div class="metric-label">Login</div><div class="metric-value" style="font-size:1rem;"><?= connectorEsc($account['LOGIN_ID']) ?></div><div class="text-muted small">Website sign-in</div></div></div>
    </div>
    <?php endif; ?>

    <?php if ($showForm): ?>
    <form method="post" action="<?= connectorEsc(connectorPageUrl('connector_account.php')) ?>">
        <?= csrfField() ?>
        <input type="hidden" name="user_id" value="<?= $account ? (int)$account['user_id'] : 0 ?>">
        <div class="row g-3">
            <div class="col-lg-6">
                <div class="crm-card h-100">
                    <div class="card-header bg-white py-2 px-3 border-bottom fw-semibold">Login</div>
                    <div class="card-body">
                        <div class="mb-3">
                            <label class="form-label" for="connector_name">Name</label>
                            <input class="form-control" id="connector_name" name="name" required maxlength="80" pattern="[A-Za-z ]+" value="<?= connectorEsc($draft['NAME']) ?>">
                            <div class="form-text">Letters and spaces only.</div>
                        </div>
                        <div class="mb-3">
                            <label class="form-label" for="connector_mobile">Mobile</label>
                            <input class="form-control" id="connector_mobile" name="mobile" required inputmode="numeric" maxlength="10" pattern="[6-9][0-9]{9}" value="<?= connectorEsc($draft['MOBILE']) ?>">
                            <div class="form-text">10-digit Indian mobile, starting with 6, 7, 8, or 9.</div>
                        </div>
                        <div class="mb-3">
                            <label class="form-label" for="connector_login">Login email</label>
                            <input class="form-control" id="connector_login" name="login_id" type="email" required maxlength="120" value="<?= connectorEsc($draft['LOGIN_ID']) ?>">
                        </div>
                        <div class="mb-3">
                            <label class="form-label" for="connector_password">Password<?= $account ? '' : ' *' ?></label>
                            <input class="form-control" id="connector_password" name="password" type="password" minlength="6" autocomplete="new-password" <?= $account ? '' : 'required' ?>>
                            <div class="form-text"><?= $account ? 'Leave blank to keep the current password. A new password needs at least 6 characters.' : 'At least 6 characters.' ?></div>
                        </div>
                        <div class="mb-0">
                            <label class="form-label" for="connector_status">Status</label>
                            <select class="form-select" id="connector_status" name="status">
                                <?php foreach (['Active', 'Inactive', 'Suspended'] as $statusOption): ?>
                                    <option value="<?= connectorEsc($statusOption) ?>" <?= $draft['STATUS'] === $statusOption ? 'selected' : '' ?>><?= connectorEsc($statusOption) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>
                </div>
            </div>
            <div class="col-lg-6">
                <div class="crm-card h-100">
                    <div class="card-header bg-white py-2 px-3 border-bottom fw-semibold">Who can open these files</div>
                    <div class="card-body">
                        <p class="text-muted small">Choose one person for each seat, or leave the seat open. A manager does not see this connector just because someone on their team sits here.</p>
                        <?php foreach ($seatFields as $field => [$label, $help, $choices]): ?>
                            <div class="mb-3">
                                <label class="form-label" for="<?= connectorEsc($field) ?>"><?= connectorEsc($label) ?></label>
                                <select class="form-select" id="<?= connectorEsc($field) ?>" name="<?= connectorEsc($field) ?>">
                                    <option value="">Open seat</option>
                                    <?php foreach ($choices as $choice): ?>
                                        <option value="<?= (int)$choice['ID'] ?>" <?= (int)$draft[$field] === (int)$choice['ID'] ? 'selected' : '' ?>><?= connectorEsc((string)$choice['NAME'] . ' (' . (string)$choice['LOGIN_ID'] . ')') ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <div class="form-text"><?= connectorEsc($help) ?></div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>
            <div class="col-12 d-flex gap-2">
                <button class="btn btn-primary" type="submit"><?= $account ? 'Save connector' : 'Add connector' ?></button>
                <a class="btn btn-outline-secondary" href="<?= connectorEsc(connectorPageUrl('connector_accounts.php')) ?>">Cancel</a>
            </div>
        </div>
    </form>
    <?php endif; ?>
</div>
<?php include __DIR__ . '/../../php_scripts/footer.php'; ?>
