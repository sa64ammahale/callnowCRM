<?php
require_once __DIR__ . '/../../php_scripts/auth.php';
require_once __DIR__ . '/../../modules/leads/lead_common.php';
require_once __DIR__ . '/../../modules/leads/lead_queue_service.php';
require_once __DIR__ . '/../../php_scripts/lead_distribution_engine.php';

$viewerId = (int)USER_ID;
$viewerRole = (string)USER_ROLE;
$visible = connectorUserOptions($link, $viewerId, $viewerRole);
if ($visible === [] && !viewerCanSeeAllConnectors($viewerRole, $viewerId) && !(function_exists('isConnector') && isConnector())) {
    http_response_code(403);
    exit('You do not have permission to open connector files.');
}

$connectorId = (int)($_GET['connector_id'] ?? $_POST['connector_id'] ?? 0);
if (function_exists('isConnector') && isConnector()) {
    $connectorId = $viewerId;
}
if ($connectorId > 0 && !canViewConnector($link, $connectorId, $viewerId, $viewerRole)) {
    http_response_code(403);
    exit('You do not have permission to open this connector.');
}
if ($connectorId <= 0 && count($visible) === 1) {
    $connectorId = (int)$visible[0]['ID'];
}

$leadId = (int)($_GET['lead_id'] ?? 0);
$showRate = $connectorId > 0 && canSeeConnectorPayout($viewerId, $viewerRole, $connectorId);
$canEditRate = canEditConnectorPayout($viewerRole, $viewerId);
$message = '';
$messageType = 'success';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['connector_action'] ?? '') === 'save_account') {
    if (!viewerCanSeeAllConnectors($viewerRole, $viewerId)) {
        http_response_code(403);
        exit('Only Admin and Super Admin can add or edit a connector.');
    }
    if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        $message = 'Invalid session token.';
        $messageType = 'danger';
    } else {
        $savedAccount = saveConnectorAccount($link, $_POST, $viewerId);
        if (empty($savedAccount['ok'])) {
            $message = (string)($savedAccount['message'] ?? 'The connector account could not be saved.');
            $messageType = 'danger';
        } else {
            header('Location: ' . url('modules/connectors/connector_files.php') . '?account=' . (int)$savedAccount['user_id'] . '&account_saved=1');
            exit;
        }
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        $message = 'Invalid session token.';
        $messageType = 'danger';
    } else {
        $postedConnector = (int)($_POST['connector_id'] ?? 0);
        if (function_exists('isConnector') && isConnector()) {
            $postedConnector = $viewerId;
        }
        if (!canViewConnector($link, $postedConnector, $viewerId, $viewerRole)) {
            $message = 'You cannot file a lead for that connector.';
            $messageType = 'danger';
        } else {
            $connectorId = $postedConnector;
            $showRate = canSeeConnectorPayout($viewerId, $viewerRole, $connectorId);
            $postedLead = (int)($_POST['lead_id'] ?? 0);
            $name = trim((string)($_POST['customer_name'] ?? ''));
            $mobileRaw = trim((string)($_POST['mobile'] ?? ''));
            $company = trim((string)($_POST['company_name'] ?? ''));
            $remarks = trim((string)($_POST['remarks'] ?? ''));
            $stage = (string)($_POST['stage'] ?? 'NEW');
            $mobile = function_exists('normalize_indian_phone') ? normalize_indian_phone($mobileRaw) : null;
            if ($name === '' || $mobile === null) {
                $message = 'Enter the customer name and a valid 10-digit mobile number.';
                $messageType = 'danger';
            } elseif ($postedLead <= 0) {
                $created = createLeadFromPayload($link, [
                    'customer_name' => $name,
                    'mobile' => $mobile,
                    'company_name' => $company,
                    'remarks' => $remarks,
                    'assigned_to' => $postedConnector,
                    'lead_stage_new' => 'NEW',
                ], $viewerId, $viewerRole);
                if (empty($created['ok'])) {
                    $message = (string)($created['message'] ?? 'The lead could not be saved.');
                    $messageType = 'danger';
                } else {
                    $newId = (int)$created['lead_id'];
                    $rate = '1.00';
                    $mark = mysqli_prepare($link, 'UPDATE ' . tn('TBL_LEADS') . ' SET connector_user_id = ?, connector_payout_percent = ?, assigned_to = ? WHERE lead_id = ?');
                    if ($mark) {
                        mysqli_stmt_bind_param($mark, 'isii', $postedConnector, $rate, $postedConnector, $newId);
                        mysqli_stmt_execute($mark);
                        mysqli_stmt_close($mark);
                    }
                    connectorApplyStage($link, $newId, $stage, $viewerId);
                    header('Location: ' . url('modules/connectors/connector_files.php') . '?connector_id=' . $postedConnector . '&lead_id=' . $newId . '&saved=1');
                    exit;
                }
            } else {
                $existing = connectorLeadById($link, $postedLead, true);
                if (!$existing || (int)$existing['connector_user_id'] !== $postedConnector || !canModifyConnectorLead($link, $existing, $viewerId, $viewerRole)) {
                    $message = 'You cannot edit this lead.';
                    $messageType = 'danger';
                } else {
                    $upd = mysqli_prepare($link, 'UPDATE ' . tn('TBL_LEADS') . ' SET NAME = ?, MOBILE = ?, COMPANY_NAME = ?, remarks = ?, assigned_to = ?, updated_by = ?, updated_at = NOW() WHERE lead_id = ? AND connector_user_id = ?');
                    if ($upd) {
                        mysqli_stmt_bind_param($upd, 'ssssiiii', $name, $mobile, $company, $remarks, $postedConnector, $viewerId, $postedLead, $postedConnector);
                        mysqli_stmt_execute($upd);
                        mysqli_stmt_close($upd);
                    }
                    $custId = (int)($existing['cust_id'] ?? 0);
                    if ($custId > 0) {
                        $main = mysqli_prepare($link, 'UPDATE ' . tn('TBL_MAIN') . ' SET MAINDATABASE_NAME = ?, MAINDATABASE_MOBILE = ?, MAINDATABASE_COMPANY = ? WHERE ID = ?');
                        if ($main) {
                            mysqli_stmt_bind_param($main, 'sssi', $name, $mobile, $company, $custId);
                            mysqli_stmt_execute($main);
                            mysqli_stmt_close($main);
                        }
                    }
                    connectorApplyStage($link, $postedLead, $stage, $viewerId);
                    if ($canEditRate && isset($_POST['connector_payout_percent'])) {
                        $rate = (float)$_POST['connector_payout_percent'];
                        if ($rate < 0 || $rate > 100) {
                            $message = 'The payout rate must be between 0 and 100.';
                            $messageType = 'danger';
                        } else {
                            $rateSql = number_format($rate, 2, '.', '');
                            $rateStmt = mysqli_prepare($link, 'UPDATE ' . tn('TBL_LEADS') . ' SET connector_payout_percent = ? WHERE lead_id = ? AND connector_user_id = ?');
                            if ($rateStmt) {
                                mysqli_stmt_bind_param($rateStmt, 'sii', $rateSql, $postedLead, $postedConnector);
                                mysqli_stmt_execute($rateStmt);
                                mysqli_stmt_close($rateStmt);
                            }
                        }
                    }
                    if ($message === '') {
                        if (function_exists('logActivity')) {
                            logActivity($link, $viewerId, 'UPDATE', 'Updated connector lead #' . $postedLead, (string)$postedLead, tn('TBL_LEADS'));
                        }
                        if (function_exists('withdrawPhoneFromCallingQueue')) {
                            withdrawPhoneFromCallingQueue($link, $mobile);
                        }
                        header('Location: ' . url('modules/connectors/connector_files.php') . '?connector_id=' . $postedConnector . '&lead_id=' . $postedLead . '&saved=1');
                        exit;
                    }
                }
            }
        }
    }
}

if (isset($_GET['saved'])) {
    $message = 'Lead saved.';
}
if (isset($_GET['account_saved'])) {
    $message = 'Connector account saved.';
}
$canManageAccounts = viewerCanSeeAllConnectors($viewerRole, $viewerId);
$accountId = (int)($_GET['account'] ?? 0);
$account = ($canManageAccounts && $accountId > 0) ? connectorAccount($link, $accountId) : null;
$accounts = $canManageAccounts ? listConnectorAccounts($link) : [];
$seatFields = [
    'manager_id' => ['Manager seat', connectorSeatChoices($link, 'Manager')],
    'supervisor_id' => ['Supervisor seat', connectorSeatChoices($link, 'Supervisor')],
    'officer_id' => ['Officer seat', connectorSeatChoices($link, 'Officer')],
    'back_office_id' => ['Back Office seat', connectorSeatChoices($link, 'Back Office')],
];

$leads = $connectorId > 0 ? connectorLeads($link, $connectorId, $showRate) : [];
$editing = ($leadId > 0) ? connectorLeadById($link, $leadId, $showRate) : null;
if ($editing && (int)($editing['connector_user_id'] ?? 0) !== $connectorId) {
    $editing = null;
}
$history = $connectorId > 0 ? connectorFileHistory($link, $connectorId) : [];
$stageOptions = connectorStageOptions();
$pageTitle = 'Connector files - CallNow CRM';
include __DIR__ . '/../../php_scripts/header.php';
?>
<div class="container-fluid py-3">
    <h1 class="h4 mb-3">Connector files</h1>
    <?php if ($canManageAccounts): ?>
    <div class="card mb-3">
        <div class="card-body">
            <h2 class="h6"><?= $account ? 'Edit connector' : 'Add connector' ?></h2>
            <p class="text-muted small">A connector signs in without a team. Choose who can see this connector. Any seat can stay empty.</p>
            <form method="post" class="row g-2">
                <?= csrfField() ?>
                <input type="hidden" name="connector_action" value="save_account">
                <input type="hidden" name="user_id" value="<?= $account ? (int)$account['user_id'] : 0 ?>">
                <div class="col-md-4">
                    <label class="form-label" for="connector_name">Name</label>
                    <input class="form-control" id="connector_name" name="name" required value="<?= htmlspecialchars((string)($account['NAME'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                </div>
                <div class="col-md-4">
                    <label class="form-label" for="connector_mobile">Mobile</label>
                    <input class="form-control" id="connector_mobile" name="mobile" required value="<?= htmlspecialchars((string)($account['MOBILE'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                </div>
                <div class="col-md-4">
                    <label class="form-label" for="connector_login">Login email</label>
                    <input class="form-control" id="connector_login" name="login_id" type="email" required value="<?= htmlspecialchars((string)($account['LOGIN_ID'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                </div>
                <div class="col-md-4">
                    <label class="form-label" for="connector_password">Password<?= $account ? '' : ' *' ?></label>
                    <input class="form-control" id="connector_password" name="password" type="password" <?= $account ? '' : 'required' ?> autocomplete="new-password">
                </div>
                <div class="col-md-4">
                    <label class="form-label" for="connector_status">Status</label>
                    <select class="form-select" id="connector_status" name="status">
                        <?php foreach (['Active', 'Inactive', 'Suspended'] as $statusOption): ?>
                            <option value="<?= htmlspecialchars($statusOption, ENT_QUOTES, 'UTF-8') ?>" <?= (($account['STATUS'] ?? 'Active') === $statusOption) ? 'selected' : '' ?>><?= htmlspecialchars($statusOption, ENT_QUOTES, 'UTF-8') ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <?php foreach ($seatFields as $field => [$label, $choices]): ?>
                <div class="col-md-4">
                    <label class="form-label" for="<?= htmlspecialchars($field, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?></label>
                    <select class="form-select" id="<?= htmlspecialchars($field, ENT_QUOTES, 'UTF-8') ?>" name="<?= htmlspecialchars($field, ENT_QUOTES, 'UTF-8') ?>">
                        <option value="">None</option>
                        <?php foreach ($choices as $choice): ?>
                            <option value="<?= (int)$choice['ID'] ?>" <?= ((int)($account[$field] ?? 0) === (int)$choice['ID']) ? 'selected' : '' ?>><?= htmlspecialchars((string)$choice['NAME'] . ' (' . (string)$choice['LOGIN_ID'] . ')', ENT_QUOTES, 'UTF-8') ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <?php endforeach; ?>
                <div class="col-12">
                    <button class="btn btn-primary" type="submit"><?= $account ? 'Save connector' : 'Add connector' ?></button>
                    <?php if ($account): ?>
                        <a class="btn btn-outline-secondary" href="<?= htmlspecialchars(url('modules/connectors/connector_files.php'), ENT_QUOTES, 'UTF-8') ?>">New connector</a>
                    <?php endif; ?>
                </div>
            </form>
            <?php if ($accounts !== []): ?>
            <div class="table-responsive mt-3">
                <table class="table table-sm mb-0">
                    <thead><tr><th>Name</th><th>Login</th><th>Status</th></tr></thead>
                    <tbody>
                    <?php foreach ($accounts as $row): ?>
                        <tr>
                            <td><a href="<?= htmlspecialchars(url('modules/connectors/connector_files.php') . '?account=' . (int)$row['user_id'], ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars((string)$row['NAME'], ENT_QUOTES, 'UTF-8') ?></a></td>
                            <td><?= htmlspecialchars((string)$row['LOGIN_ID'], ENT_QUOTES, 'UTF-8') ?></td>
                            <td><?= htmlspecialchars((string)$row['STATUS'], ENT_QUOTES, 'UTF-8') ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
        </div>
    </div>
    <?php endif; ?>
    <?php if ($message !== ''): ?>
        <div class="alert alert-<?= htmlspecialchars($messageType, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($message, ENT_QUOTES, 'UTF-8') ?></div>
    <?php endif; ?>

    <?php if (!(function_exists('isConnector') && isConnector())): ?>
    <form method="get" class="row g-2 mb-3">
        <div class="col-md-6">
            <label class="form-label" for="connector_id">Connector</label>
            <select class="form-select" id="connector_id" name="connector_id" onchange="this.form.submit()">
                <option value="">Select a connector</option>
                <?php foreach ($visible as $connector): ?>
                    <option value="<?= (int)$connector['ID'] ?>" <?= $connectorId === (int)$connector['ID'] ? 'selected' : '' ?>><?= htmlspecialchars((string)$connector['NAME'], ENT_QUOTES, 'UTF-8') ?></option>
                <?php endforeach; ?>
            </select>
        </div>
    </form>
    <?php endif; ?>

    <?php if ($connectorId > 0): ?>
    <div class="card mb-3">
        <div class="card-body">
            <h2 class="h6"><?= $editing ? 'Edit lead' : 'Add lead' ?></h2>
            <form method="post" class="row g-2">
                <?= csrfField() ?>
                <input type="hidden" name="connector_id" value="<?= $connectorId ?>">
                <input type="hidden" name="lead_id" value="<?= $editing ? (int)$editing['lead_id'] : 0 ?>">
                <div class="col-md-4">
                    <label class="form-label" for="customer_name">Name</label>
                    <input class="form-control" id="customer_name" name="customer_name" required value="<?= htmlspecialchars((string)($editing['NAME'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                </div>
                <div class="col-md-4">
                    <label class="form-label" for="mobile">Mobile</label>
                    <input class="form-control" id="mobile" name="mobile" required value="<?= htmlspecialchars((string)($editing['MOBILE'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                </div>
                <div class="col-md-4">
                    <label class="form-label" for="company_name">Company</label>
                    <input class="form-control" id="company_name" name="company_name" value="<?= htmlspecialchars((string)($editing['COMPANY_NAME'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                </div>
                <div class="col-md-4">
                    <label class="form-label" for="stage">Stage</label>
                    <select class="form-select" id="stage" name="stage">
                        <?php $currentStage = $editing ? connectorLeadStageKey($editing) : 'NEW'; ?>
                        <?php foreach ($stageOptions as $value => $label): ?>
                            <option value="<?= htmlspecialchars($value, ENT_QUOTES, 'UTF-8') ?>" <?= $currentStage === $value ? 'selected' : '' ?>><?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <?php if ($showRate): ?>
                <div class="col-md-4">
                    <label class="form-label" for="connector_payout_percent">Payout %</label>
                    <input class="form-control" id="connector_payout_percent" name="connector_payout_percent" value="<?= htmlspecialchars((string)($editing['connector_payout_percent'] ?? '1.00'), ENT_QUOTES, 'UTF-8') ?>" <?= $canEditRate ? '' : 'readonly' ?>>
                </div>
                <?php endif; ?>
                <div class="col-12">
                    <label class="form-label" for="remarks">Notes</label>
                    <textarea class="form-control" id="remarks" name="remarks" rows="2"><?= htmlspecialchars((string)($editing['remarks'] ?? ''), ENT_QUOTES, 'UTF-8') ?></textarea>
                </div>
                <div class="col-12">
                    <button class="btn btn-primary" type="submit"><?= $editing ? 'Save lead' : 'Add lead' ?></button>
                    <?php if ($editing): ?>
                        <a class="btn btn-outline-secondary" href="<?= htmlspecialchars(url('modules/connectors/connector_files.php') . '?connector_id=' . $connectorId, ENT_QUOTES, 'UTF-8') ?>">New lead</a>
                    <?php endif; ?>
                </div>
            </form>
        </div>
    </div>

    <div class="card mb-3">
        <div class="card-body">
            <h2 class="h6">Leads</h2>
            <div class="table-responsive">
                <table class="table table-sm">
                    <thead>
                        <tr>
                            <th>Name</th><th>Mobile</th><th>Company</th><th>Stage</th>
                            <?php if ($showRate): ?><th>Payout %</th><?php endif; ?>
                        </tr>
                    </thead>
                    <tbody>
                    <?php if ($leads === []): ?>
                        <tr><td colspan="<?= $showRate ? 5 : 4 ?>" class="text-muted">No leads yet.</td></tr>
                    <?php endif; ?>
                    <?php foreach ($leads as $lead): ?>
                        <tr>
                            <td><a href="<?= htmlspecialchars(url('modules/connectors/connector_files.php') . '?connector_id=' . $connectorId . '&lead_id=' . (int)$lead['lead_id'], ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars((string)($lead['NAME'] ?? ''), ENT_QUOTES, 'UTF-8') ?></a></td>
                            <td><?= htmlspecialchars((string)($lead['MOBILE'] ?? ''), ENT_QUOTES, 'UTF-8') ?></td>
                            <td><?= htmlspecialchars((string)($lead['COMPANY_NAME'] ?? ''), ENT_QUOTES, 'UTF-8') ?></td>
                            <td><?= htmlspecialchars(connectorStageOptions()[connectorLeadStageKey($lead)] ?? connectorLeadStageKey($lead), ENT_QUOTES, 'UTF-8') ?></td>
                            <?php if ($showRate): ?><td><?= htmlspecialchars((string)($lead['connector_payout_percent'] ?? ''), ENT_QUOTES, 'UTF-8') ?></td><?php endif; ?>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <div class="card">
        <div class="card-body">
            <h2 class="h6">File history</h2>
            <?php if ($history === []): ?>
                <p class="text-muted mb-0">No history yet.</p>
            <?php else: ?>
                <ul class="mb-0">
                    <?php foreach ($history as $row): ?>
                        <li><?= htmlspecialchars((string)($row['LOG_TIME'] ?? ''), ENT_QUOTES, 'UTF-8') ?> · <?= htmlspecialchars((string)($row['actor_name'] ?? ''), ENT_QUOTES, 'UTF-8') ?> · <?= htmlspecialchars((string)($row['ACTION_DETAILS'] ?? ''), ENT_QUOTES, 'UTF-8') ?></li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </div>
    </div>
    <?php endif; ?>
</div>
<?php include __DIR__ . '/../../php_scripts/footer.php'; ?>
