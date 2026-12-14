<?php
require_once __DIR__ . '/_context.php';
require_once __DIR__ . '/../../modules/leads/lead_common.php';
require_once __DIR__ . '/../../modules/leads/lead_queue_service.php';
require_once __DIR__ . '/../../php_scripts/lead_distribution_engine.php';

$leadId = (int)($_GET['lead_id'] ?? $_POST['lead_id'] ?? 0);
$message = '';
$messageType = 'success';
$stageOptions = connectorStageOptions();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        $message = 'Invalid session token.';
        $messageType = 'danger';
    } else {
        $postedConnector = (int)($_POST['connector_id'] ?? 0);
        if (function_exists('isConnector') && isConnector()) {
            $postedConnector = $viewerId;
        }
        $connectorId = $postedConnector;
        if (!canViewConnector($link, $postedConnector, $viewerId, $viewerRole)) {
            $message = 'Choose a connector you can file for.';
            $messageType = 'danger';
        } else {
            $postedLead = (int)($_POST['lead_id'] ?? 0);
            $name = trim((string)($_POST['customer_name'] ?? ''));
            $mobileRaw = trim((string)($_POST['mobile'] ?? ''));
            $company = trim((string)($_POST['company_name'] ?? ''));
            $remarks = trim((string)($_POST['remarks'] ?? ''));
            $stage = strtoupper(trim((string)($_POST['stage'] ?? 'NEW')));
            $mobile = function_exists('normalize_indian_phone') ? normalize_indian_phone($mobileRaw) : null;
            $canEditRate = canEditConnectorPayout($viewerRole, $viewerId);
            $rate = '1.00';
            if (!isset($stageOptions[$stage])) {
                $message = 'Choose a valid stage.';
                $messageType = 'danger';
            } elseif ($name === '' || $mobile === null) {
                $message = 'Enter the customer name and a valid 10-digit mobile number.';
                $messageType = 'danger';
            } elseif ($canEditRate && isset($_POST['connector_payout_percent']) && $_POST['connector_payout_percent'] !== '') {
                $rateNum = (float)$_POST['connector_payout_percent'];
                if ($rateNum < 0 || $rateNum > 100) {
                    $message = 'The payout rate must be between 0 and 100.';
                    $messageType = 'danger';
                } else {
                    $rate = number_format($rateNum, 2, '.', '');
                }
            }
            if ($message === '' && $postedLead <= 0) {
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
                    $mark = mysqli_prepare($link, 'UPDATE ' . tn('TBL_LEADS') . ' SET connector_user_id = ?, connector_payout_percent = ?, assigned_to = ? WHERE lead_id = ?');
                    if ($mark) {
                        mysqli_stmt_bind_param($mark, 'isii', $postedConnector, $rate, $postedConnector, $newId);
                        mysqli_stmt_execute($mark);
                        mysqli_stmt_close($mark);
                    }
                    connectorApplyStage($link, $newId, $stage, $viewerId);
                    if (function_exists('withdrawPhoneFromCallingQueue')) {
                        withdrawPhoneFromCallingQueue($link, $mobile);
                    }
                    header('Location: ' . connectorPageUrl('connector_lead.php', [
                        'connector_id' => $postedConnector,
                        'lead_id' => $newId,
                        'saved' => 1,
                    ]));
                    exit;
                }
            } elseif ($message === '') {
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
                    if ($canEditRate) {
                        $rateStmt = mysqli_prepare($link, 'UPDATE ' . tn('TBL_LEADS') . ' SET connector_payout_percent = ? WHERE lead_id = ? AND connector_user_id = ?');
                        if ($rateStmt) {
                            mysqli_stmt_bind_param($rateStmt, 'sii', $rate, $postedLead, $postedConnector);
                            mysqli_stmt_execute($rateStmt);
                            mysqli_stmt_close($rateStmt);
                        }
                    }
                    if (function_exists('logActivity')) {
                        logActivity($link, $viewerId, 'UPDATE', 'Updated connector lead #' . $postedLead, (string)$postedLead, tn('TBL_LEADS'));
                    }
                    if (function_exists('withdrawPhoneFromCallingQueue')) {
                        withdrawPhoneFromCallingQueue($link, $mobile);
                    }
                    header('Location: ' . connectorPageUrl('connector_lead.php', [
                        'connector_id' => $postedConnector,
                        'lead_id' => $postedLead,
                        'saved' => 1,
                    ]));
                    exit;
                }
            }
        }
    }
}

if (isset($_GET['saved']) && $message === '') {
    $message = 'Lead saved.';
}

$editing = null;
if ($leadId > 0) {
    $loaded = connectorLeadById($link, $leadId, true);
    if (!$loaded || !canModifyConnectorLead($link, $loaded, $viewerId, $viewerRole)) {
        if ($message === '') {
            $message = 'You cannot open this lead.';
            $messageType = 'danger';
        }
        $leadId = 0;
    } else {
        $editing = $loaded;
        $connectorId = (int)$editing['connector_user_id'];
    }
}

$connectorName = connectorSelectedName($switchList, $connectorId);
$showRate = $connectorId > 0 && canSeeConnectorPayout($viewerId, $viewerRole, $connectorId);
$canEditRate = canEditConnectorPayout($viewerRole, $viewerId);
$currentStage = $editing ? connectorLeadStageKey($editing) : 'NEW';
$draft = [
    'NAME' => (string)($editing['NAME'] ?? ''),
    'MOBILE' => (string)($editing['MOBILE'] ?? ''),
    'COMPANY_NAME' => (string)($editing['COMPANY_NAME'] ?? ''),
    'remarks' => (string)($editing['remarks'] ?? ''),
    'stage' => $currentStage,
    'rate' => (string)($editing['connector_payout_percent'] ?? '1.00'),
];
if ($messageType === 'danger' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $draft['NAME'] = (string)($_POST['customer_name'] ?? '');
    $draft['MOBILE'] = (string)($_POST['mobile'] ?? '');
    $draft['COMPANY_NAME'] = (string)($_POST['company_name'] ?? '');
    $draft['remarks'] = (string)($_POST['remarks'] ?? '');
    $draft['stage'] = strtoupper(trim((string)($_POST['stage'] ?? 'NEW')));
    if (isset($_POST['connector_payout_percent'])) {
        $draft['rate'] = (string)$_POST['connector_payout_percent'];
    }
    if (!isset($stageOptions[$draft['stage']])) {
        $draft['stage'] = 'NEW';
    }
}

$pageTitle = ($editing ? 'Edit connector lead' : 'Add connector lead') . ' - CallNow CRM';
$connectorNavId = $connectorId;
if ($editing) {
    $connectorNavCurrent = 'connector_files.php';
}
include __DIR__ . '/../../php_scripts/header.php';

$backQuery = $connectorId > 0 ? ['connector_id' => $connectorId] : [];
$actions = '<a class="btn btn-outline-secondary btn-sm" href="' . connectorEsc(connectorPageUrl('connector_files.php', $backQuery)) . '">Back to files</a>';
$subtitle = $connectorId > 0
    ? ($editing ? 'Update the customer, stage, and notes for ' . $connectorName . '.' : 'File a new customer for ' . $connectorName . '.')
    : 'Choose a connector, then enter the customer.';
?>
<div class="container-fluid px-3 py-3">
    <?php
        connectorModuleHeader($editing ? 'Edit lead' : 'Add lead', $editing ? 'Edit lead' : 'Add lead', $subtitle, $actions, $connectorId);
        connectorAlert($message, $messageType);
        if (!$editing) {
            connectorSwitcher($switchList, $connectorId, 'connector_lead.php');
        }
    ?>

    <?php if ($connectorId <= 0): ?>
        <?php connectorEmptyState('Select a connector', 'Choose a connector above before adding a lead.'); ?>
    <?php else: ?>
        <form method="post" action="<?= connectorEsc(connectorPageUrl('connector_lead.php')) ?>">
            <?= csrfField() ?>
            <input type="hidden" name="connector_id" value="<?= $connectorId ?>">
            <input type="hidden" name="lead_id" value="<?= $editing ? (int)$editing['lead_id'] : 0 ?>">
            <div class="row g-3">
                <div class="col-lg-7">
                    <div class="crm-card h-100">
                        <div class="card-header bg-white py-2 px-3 border-bottom fw-semibold">Customer</div>
                        <div class="card-body">
                            <div class="row g-3">
                                <div class="col-md-6">
                                    <label class="form-label" for="customer_name">Name</label>
                                    <input class="form-control" id="customer_name" name="customer_name" required maxlength="120" value="<?= connectorEsc($draft['NAME']) ?>">
                                </div>
                                <div class="col-md-6">
                                    <label class="form-label" for="mobile">Mobile</label>
                                    <input class="form-control" id="mobile" name="mobile" required inputmode="numeric" maxlength="14" value="<?= connectorEsc($draft['MOBILE']) ?>">
                                    <div class="form-text">10-digit Indian mobile.</div>
                                </div>
                                <div class="col-12">
                                    <label class="form-label" for="company_name">Company</label>
                                    <input class="form-control" id="company_name" name="company_name" maxlength="160" value="<?= connectorEsc($draft['COMPANY_NAME']) ?>">
                                </div>
                                <div class="col-12">
                                    <label class="form-label" for="remarks">Notes</label>
                                    <textarea class="form-control" id="remarks" name="remarks" rows="5"><?= connectorEsc($draft['remarks']) ?></textarea>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="col-lg-5">
                    <div class="crm-card mb-3">
                        <div class="card-header bg-white py-2 px-3 border-bottom fw-semibold">File</div>
                        <div class="card-body">
                            <div class="mb-3">
                                <label class="form-label">Connector</label>
                                <input class="form-control" value="<?= connectorEsc($connectorName !== '' ? $connectorName : 'Connector') ?>" readonly>
                            </div>
                            <div class="mb-0">
                                <label class="form-label" for="stage">Stage</label>
                                <select class="form-select" id="stage" name="stage">
                                    <?php foreach ($stageOptions as $value => $label): ?>
                                        <option value="<?= connectorEsc($value) ?>" <?= $draft['stage'] === $value ? 'selected' : '' ?>><?= connectorEsc($label) ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <div class="form-text">Moving to login queue, disbursed, or rejected updates the file stage. The lead stays in Connector files.</div>
                            </div>
                        </div>
                    </div>
                    <?php if ($showRate): ?>
                    <div class="crm-card">
                        <div class="card-header bg-white py-2 px-3 border-bottom fw-semibold">Payout %</div>
                        <div class="card-body">
                            <label class="form-label" for="connector_payout_percent">Rate on this lead</label>
                            <input class="form-control" id="connector_payout_percent" name="connector_payout_percent" inputmode="decimal" value="<?= connectorEsc($draft['rate'] !== '' ? $draft['rate'] : '1.00') ?>" <?= $canEditRate ? '' : 'readonly' ?>>
                            <div class="form-text"><?= $canEditRate ? 'Default is 1. Changing it affects only this lead. No payable amount is calculated.' : 'You can see this rate. Only Admin and Super Admin can change it.' ?></div>
                        </div>
                    </div>
                    <?php endif; ?>
                </div>
                <div class="col-12 d-flex gap-2">
                    <button class="btn btn-primary" type="submit"><?= $editing ? 'Save lead' : 'Add lead' ?></button>
                    <a class="btn btn-outline-secondary" href="<?= connectorEsc(connectorPageUrl('connector_files.php', $backQuery)) ?>">Cancel</a>
                </div>
            </div>
        </form>
    <?php endif; ?>
</div>
<?php include __DIR__ . '/../../php_scripts/footer.php'; ?>
