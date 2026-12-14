<?php
require_once __DIR__ . '/_context.php';

$connectorName = connectorSelectedName($switchList, $connectorId);
$history = $connectorId > 0 ? connectorFileHistory($link, $connectorId, 80) : [];

$pageTitle = 'Connector file history - CallNow CRM';
$connectorNavId = $connectorId;
include __DIR__ . '/../../php_scripts/header.php';

$subtitle = $connectorId > 0
    ? 'Changes on ' . $connectorName . '\'s files, newest first.'
    : 'Choose a connector to read their file history.';
$actions = '';
if ($connectorId > 0) {
    $actions = '<a class="btn btn-outline-secondary btn-sm" href="' . connectorEsc(connectorPageUrl('connector_files.php', ['connector_id' => $connectorId])) . '">Back to files</a>';
}
?>
<div class="container-fluid px-3 py-3">
    <?php
        connectorModuleHeader('File history', 'File history', $subtitle, $actions, $connectorId);
        connectorSwitcher($switchList, $connectorId, 'connector_history.php');
    ?>

    <?php if ($connectorId <= 0): ?>
        <?php connectorEmptyState('Select a connector', 'Choose a connector above to see who changed their files.'); ?>
    <?php else: ?>
        <div class="row g-3 mb-3">
            <div class="col-sm-6 col-lg-3">
                <div class="metric-card h-100">
                    <div class="metric-label">Events</div>
                    <div class="metric-value"><?= number_format(count($history)) ?></div>
                    <div class="text-muted small">Latest 80 entries</div>
                </div>
            </div>
        </div>
        <div class="crm-card">
            <div class="card-header bg-white py-2 px-3 border-bottom d-flex justify-content-between align-items-center">
                <span class="fw-semibold"><?= connectorEsc($connectorName !== '' ? $connectorName : 'History') ?></span>
                <span class="text-muted small">Connector actions and updates to these leads</span>
            </div>
            <div class="card-body p-0">
                <?php if ($history === []): ?>
                    <div class="text-center text-muted py-5">No history yet. Activity appears here when this connector's files are added or updated.</div>
                <?php else: ?>
                    <div class="list-group list-group-flush">
                        <?php foreach ($history as $row): ?>
                            <?php
                                $action = strtoupper(trim((string)($row['ACTION_TYPE'] ?? 'UPDATE')));
                                $actionClass = match ($action) {
                                    'DELETE' => 'danger',
                                    'INSERT', 'CREATE' => 'success',
                                    default => 'secondary',
                                };
                            ?>
                            <div class="list-group-item px-3 py-3">
                                <div class="d-flex justify-content-between align-items-start gap-3 flex-wrap">
                                    <div>
                                        <span class="badge bg-<?= $actionClass ?>-subtle text-<?= $actionClass ?> border me-2"><?= connectorEsc($action) ?></span>
                                        <span class="fw-medium"><?= connectorEsc((string)(($row['actor_name'] ?? '') !== '' ? $row['actor_name'] : 'Unknown user')) ?></span>
                                    </div>
                                    <time class="text-muted small"><?= connectorEsc(connectorFormatWhen((string)($row['LOG_TIME'] ?? ''))) ?></time>
                                </div>
                                <div class="mt-2"><?= connectorEsc((string)($row['ACTION_DETAILS'] ?? '')) ?></div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    <?php endif; ?>
</div>
<?php include __DIR__ . '/../../php_scripts/footer.php'; ?>
