<?php
require_once __DIR__ . '/_context.php';

if (isset($_GET['account']) || isset($_GET['account_saved'])) {
    $query = [];
    if (isset($_GET['account'])) {
        $query['account'] = (int)$_GET['account'];
    }
    if (isset($_GET['account_saved'])) {
        $query['saved'] = 1;
    }
    header('Location: ' . connectorPageUrl('connector_account.php', $query));
    exit;
}

$requestedLead = (int)($_GET['lead_id'] ?? 0);
if ($requestedLead > 0) {
    $query = ['lead_id' => $requestedLead];
    if ($connectorId > 0) {
        $query['connector_id'] = $connectorId;
    }
    if (isset($_GET['saved'])) {
        $query['saved'] = 1;
    }
    header('Location: ' . connectorPageUrl('connector_lead.php', $query));
    exit;
}

$search = trim((string)($_GET['q'] ?? ''));
$stageFilter = strtoupper(trim((string)($_GET['stage'] ?? '')));
$stageOptions = connectorStageOptions();
if ($stageFilter !== '' && !isset($stageOptions[$stageFilter])) {
    $stageFilter = '';
}

$connectorName = connectorSelectedName($switchList, $connectorId);
$showRate = $connectorId > 0 && canSeeConnectorPayout($viewerId, $viewerRole, $connectorId);
$leads = $connectorId > 0 ? connectorLeads($link, $connectorId, $showRate) : [];

$stats = ['total' => count($leads), 'open' => 0, 'queue' => 0, 'disbursed' => 0, 'rejected' => 0];
foreach ($leads as $lead) {
    $key = connectorLeadStageKey($lead);
    if ($key === 'DISBURSED') {
        $stats['disbursed']++;
    } elseif ($key === 'REJECT') {
        $stats['rejected']++;
    } else {
        $stats['open']++;
        if ($key === 'LOGIN_QUEUE') {
            $stats['queue']++;
        }
    }
}

$needle = mb_strtolower($search);
$filtered = [];
foreach ($leads as $lead) {
    $key = connectorLeadStageKey($lead);
    if ($stageFilter !== '' && $key !== $stageFilter) {
        continue;
    }
    if ($needle !== '') {
        $hay = mb_strtolower(implode(' ', [
            (string)($lead['NAME'] ?? ''),
            (string)($lead['MOBILE'] ?? ''),
            (string)($lead['COMPANY_NAME'] ?? ''),
            (string)($lead['remarks'] ?? ''),
        ]));
        if (!str_contains($hay, $needle)) {
            continue;
        }
    }
    $filtered[] = $lead;
}

$pageTitle = 'Connector files - CallNow CRM';
$connectorNavId = $connectorId;
include __DIR__ . '/../../php_scripts/header.php';

$subtitle = $connectorId > 0
    ? 'Leads filed for ' . $connectorName . '. These files stay out of the company sheets, calling desk, and reports.'
    : 'Choose a connector to open their files.';
$actions = '';
if ($connectorId > 0) {
    $actions = '<a class="btn btn-primary btn-sm" href="' . connectorEsc(connectorPageUrl('connector_lead.php', ['connector_id' => $connectorId])) . '"><i class="bi bi-plus-lg me-1"></i>Add lead</a>';
    $actions .= '<a class="btn btn-outline-secondary btn-sm" href="' . connectorEsc(connectorPageUrl('connector_history.php', ['connector_id' => $connectorId])) . '">File history</a>';
} elseif ($canManageAccounts) {
    $actions = '<a class="btn btn-primary btn-sm" href="' . connectorEsc(connectorPageUrl('connector_account.php')) . '">Add connector</a>';
}
?>
<div class="container-fluid px-3 py-3">
    <?php
        connectorModuleHeader('Files', 'Connector files', $subtitle, $actions, $connectorId);
        connectorSwitcher($switchList, $connectorId, 'connector_files.php');
    ?>

    <?php if ($connectorId <= 0): ?>
        <?php
            $emptyAction = $canManageAccounts
                ? '<a class="btn btn-primary btn-sm" href="' . connectorEsc(connectorPageUrl('connector_account.php')) . '">Add connector</a>'
                : '';
            connectorEmptyState(
                $switchList === [] ? 'No connectors yet' : 'Select a connector',
                $switchList === [] ? 'Add a connector account before filing leads.' : 'Choose a connector above to see their files.',
                $emptyAction
            );
        ?>
    <?php else: ?>
        <div class="row row-cols-2 row-cols-lg-5 g-3 mb-3">
            <div class="col"><div class="metric-card h-100"><div class="metric-label">Files</div><div class="metric-value"><?= number_format($stats['total']) ?></div><div class="text-muted small">All leads</div></div></div>
            <div class="col"><div class="metric-card h-100"><div class="metric-label">In progress</div><div class="metric-value text-primary"><?= number_format($stats['open']) ?></div><div class="text-muted small">Not disbursed or rejected</div></div></div>
            <div class="col"><div class="metric-card h-100"><div class="metric-label">Login queue</div><div class="metric-value"><?= number_format($stats['queue']) ?></div><div class="text-muted small">Waiting for login</div></div></div>
            <div class="col"><div class="metric-card h-100"><div class="metric-label">Disbursed</div><div class="metric-value text-success"><?= number_format($stats['disbursed']) ?></div><div class="text-muted small">Closed won</div></div></div>
            <div class="col"><div class="metric-card h-100"><div class="metric-label">Rejected</div><div class="metric-value text-danger"><?= number_format($stats['rejected']) ?></div><div class="text-muted small">Closed lost</div></div></div>
        </div>

        <form method="get" class="crm-filter-card mb-3">
            <input type="hidden" name="connector_id" value="<?= $connectorId ?>">
            <div class="row g-2 align-items-end">
                <div class="col-md-6 col-lg-4">
                    <label class="form-label" for="file_q">Search</label>
                    <input class="form-control" id="file_q" name="q" value="<?= connectorEsc($search) ?>" placeholder="Name, mobile, company, or notes">
                </div>
                <div class="col-md-4 col-lg-3">
                    <label class="form-label" for="file_stage">Stage</label>
                    <select class="form-select" id="file_stage" name="stage">
                        <option value="">All stages</option>
                        <?php foreach ($stageOptions as $value => $label): ?>
                            <option value="<?= connectorEsc($value) ?>" <?= $stageFilter === $value ? 'selected' : '' ?>><?= connectorEsc($label) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-auto d-flex gap-2">
                    <button class="btn btn-primary" type="submit">Filter</button>
                    <?php if ($search !== '' || $stageFilter !== ''): ?>
                        <a class="btn btn-outline-secondary" href="<?= connectorEsc(connectorPageUrl('connector_files.php', ['connector_id' => $connectorId])) ?>">Reset</a>
                    <?php endif; ?>
                </div>
            </div>
        </form>

        <div class="crm-card">
            <div class="card-header bg-white py-2 px-3 border-bottom d-flex justify-content-between align-items-center">
                <span class="fw-semibold"><?= connectorEsc($connectorName !== '' ? $connectorName : 'Files') ?></span>
                <span class="text-muted small"><?= number_format(count($filtered)) ?> shown</span>
            </div>
            <div class="card-body p-0">
                <?php if ($filtered === []): ?>
                    <div class="text-center text-muted py-5">
                        <p class="mb-3"><?= $leads === [] ? 'No leads yet for this connector.' : 'No leads match this filter.' ?></p>
                        <?php if ($leads === []): ?>
                            <a class="btn btn-primary btn-sm" href="<?= connectorEsc(connectorPageUrl('connector_lead.php', ['connector_id' => $connectorId])) ?>">Add lead</a>
                        <?php endif; ?>
                    </div>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="table crm-table align-middle mb-0">
                            <thead>
                                <tr>
                                    <th>Customer</th>
                                    <th>Mobile</th>
                                    <th>Company</th>
                                    <th>Stage</th>
                                    <?php if ($showRate): ?><th>Payout %</th><?php endif; ?>
                                    <th>Notes</th>
                                    <th>Added</th>
                                </tr>
                            </thead>
                            <tbody>
                            <?php foreach ($filtered as $lead): ?>
                                <?php
                                    $stageKey = connectorLeadStageKey($lead);
                                    $stageLabel = $stageOptions[$stageKey] ?? $stageKey;
                                    $leadUrl = connectorPageUrl('connector_lead.php', [
                                        'connector_id' => $connectorId,
                                        'lead_id' => (int)$lead['lead_id'],
                                    ]);
                                ?>
                                <tr>
                                    <td><a class="fw-medium" href="<?= connectorEsc($leadUrl) ?>"><?= connectorEsc((string)($lead['NAME'] ?? '')) ?></a></td>
                                    <td><?= connectorEsc((string)($lead['MOBILE'] ?? '')) ?></td>
                                    <td><?= connectorEsc((string)(($lead['COMPANY_NAME'] ?? '') !== '' ? $lead['COMPANY_NAME'] : '—')) ?></td>
                                    <td><span class="badge bg-<?= connectorStageClass($stageKey) ?>-subtle text-<?= connectorStageClass($stageKey) ?> border"><?= connectorEsc($stageLabel) ?></span></td>
                                    <?php if ($showRate): ?>
                                        <td><?= connectorEsc(number_format((float)($lead['connector_payout_percent'] ?? 0), 2)) ?></td>
                                    <?php endif; ?>
                                    <td><?= connectorEsc(connectorClip((string)($lead['remarks'] ?? ''))) ?></td>
                                    <td class="text-nowrap"><?= connectorEsc(connectorFormatWhen((string)($lead['created_at'] ?? ''))) ?></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    <?php endif; ?>
</div>
<?php include __DIR__ . '/../../php_scripts/footer.php'; ?>
