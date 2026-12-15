<?php
require_once __DIR__ . '/_context.php';

if (!$canManageAccounts) {
    http_response_code(403);
    exit('You do not have permission to open connector accounts.');
}

$search = trim((string)($_GET['q'] ?? ''));
$status = (string)($_GET['status'] ?? '');
if (!in_array($status, ['', 'Active', 'Inactive', 'Suspended'], true)) {
    $status = '';
}

$accounts = listConnectorAccounts($link);
$total = count($accounts);
$activeCount = 0;
$withOfficer = 0;
$openSeats = 0;
foreach ($accounts as $row) {
    if ((string)$row['STATUS'] === 'Active') {
        $activeCount++;
    }
    if ((int)($row['officer_id'] ?? 0) > 0) {
        $withOfficer++;
    }
    $filled = 0;
    foreach (['manager_id', 'supervisor_id', 'officer_id', 'back_office_id'] as $seat) {
        if ((int)($row[$seat] ?? 0) > 0) {
            $filled++;
        }
    }
    if ($filled < 4) {
        $openSeats++;
    }
}

$filtered = [];
$needle = mb_strtolower($search);
foreach ($accounts as $row) {
    if ($status !== '' && (string)$row['STATUS'] !== $status) {
        continue;
    }
    if ($needle !== '') {
        $hay = mb_strtolower(implode(' ', [
            (string)$row['NAME'],
            (string)$row['MOBILE'],
            (string)$row['LOGIN_ID'],
            (string)($row['manager_name'] ?? ''),
            (string)($row['supervisor_name'] ?? ''),
            (string)($row['officer_name'] ?? ''),
            (string)($row['back_office_name'] ?? ''),
        ]));
        if (!str_contains($hay, $needle)) {
            continue;
        }
    }
    $filtered[] = $row;
}

$pageTitle = 'Connector accounts - CallNow CRM';
$connectorNavId = 0;
include __DIR__ . '/../../php_scripts/header.php';

$addUrl = connectorPageUrl('connector_account.php');
$actions = '<a class="btn btn-primary btn-sm" href="' . connectorEsc($addUrl) . '"><i class="bi bi-person-plus me-1"></i>Add connector</a>';
?>
<div class="container-fluid px-3 py-3">
    <?php connectorModuleHeader('Accounts', 'Connector accounts', 'Connector logins sit outside the company teams. Any seat can stay empty.', $actions); ?>

    <div class="row row-cols-2 row-cols-lg-4 g-3 mb-3">
        <div class="col"><div class="metric-card h-100"><div class="metric-label">Connectors</div><div class="metric-value text-dark"><?= number_format($total) ?></div><div class="text-muted small">Login accounts</div></div></div>
        <div class="col"><div class="metric-card h-100"><div class="metric-label">Active</div><div class="metric-value text-success"><?= number_format($activeCount) ?></div><div class="text-muted small">Can sign in</div></div></div>
        <div class="col"><div class="metric-card h-100"><div class="metric-label">Officer seated</div><div class="metric-value text-primary"><?= number_format($withOfficer) ?></div><div class="text-muted small">An officer can open the files</div></div></div>
        <div class="col"><div class="metric-card h-100"><div class="metric-label">With an open seat</div><div class="metric-value text-secondary"><?= number_format($openSeats) ?></div><div class="text-muted small">A seat is still empty</div></div></div>
    </div>

    <form method="get" class="crm-filter-card mb-3">
        <div class="row g-2 align-items-end">
            <div class="col-md-6 col-lg-4">
                <label class="form-label" for="connector_q">Search</label>
                <input class="form-control" id="connector_q" name="q" value="<?= connectorEsc($search) ?>" placeholder="Name, mobile, login, or seat">
            </div>
            <div class="col-md-4 col-lg-3">
                <label class="form-label" for="connector_status">Status</label>
                <select class="form-select" id="connector_status" name="status">
                    <option value="">All statuses</option>
                    <?php foreach (['Active', 'Inactive', 'Suspended'] as $option): ?>
                        <option value="<?= connectorEsc($option) ?>" <?= $status === $option ? 'selected' : '' ?>><?= connectorEsc($option) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-auto d-flex gap-2">
                <button class="btn btn-primary" type="submit">Filter</button>
                <?php if ($search !== '' || $status !== ''): ?>
                    <a class="btn btn-outline-secondary" href="<?= connectorEsc(connectorPageUrl('connector_accounts.php')) ?>">Reset</a>
                <?php endif; ?>
            </div>
        </div>
    </form>

    <div class="crm-card">
        <div class="card-header bg-white py-2 px-3 border-bottom d-flex justify-content-between align-items-center">
            <span class="fw-semibold">Directory</span>
            <span class="text-muted small"><?= number_format(count($filtered)) ?> shown</span>
        </div>
        <div class="card-body p-0">
            <?php if ($filtered === []): ?>
                <div class="text-center text-muted py-5">
                    <p class="mb-3"><?= $total === 0 ? 'No connectors yet. Add the first login to start filing leads.' : 'No connectors match this filter.' ?></p>
                    <?php if ($total === 0): ?>
                        <a class="btn btn-primary btn-sm" href="<?= connectorEsc($addUrl) ?>">Add connector</a>
                    <?php endif; ?>
                </div>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="table crm-table align-middle mb-0">
                        <thead>
                            <tr>
                                <th>Connector</th>
                                <th>Mobile</th>
                                <th>Login</th>
                                <th>Status</th>
                                <th>Manager</th>
                                <th>Supervisor</th>
                                <th>Officer</th>
                                <th>Back Office</th>
                                <th>Files</th>
                                <th class="text-end">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($filtered as $row): ?>
                            <?php
                                $uid = (int)$row['user_id'];
                                $initials = strtoupper(substr((string)$row['NAME'], 0, 2));
                                $statusName = (string)$row['STATUS'];
                                $seatCell = static function ($name): string {
                                    $name = trim((string)$name);
                                    return $name === '' ? '<span class="text-muted">Open</span>' : connectorEsc($name);
                                };
                            ?>
                            <tr>
                                <td>
                                    <div class="d-flex align-items-center gap-2">
                                        <div class="rounded-circle d-flex align-items-center justify-content-center fw-bold text-primary bg-primary-subtle flex-shrink-0" style="width:32px;height:32px;font-size:.75rem;"><?= connectorEsc($initials) ?></div>
                                        <div class="fw-medium"><?= connectorEsc($row['NAME']) ?></div>
                                    </div>
                                </td>
                                <td class="text-nowrap">
                                    <span class="text-muted js-connector-mobile">Hidden</span>
                                    <button class="btn btn-sm btn-outline-secondary ms-1 js-view-connector-mobile" type="button" data-user="<?= $uid ?>">View</button>
                                </td>
                                <td><?= connectorEsc($row['LOGIN_ID']) ?></td>
                                <td><span class="badge bg-<?= connectorStatusClass($statusName) ?>-subtle text-<?= connectorStatusClass($statusName) ?> border"><?= connectorEsc($statusName) ?></span></td>
                                <td><?= $seatCell($row['manager_name'] ?? '') ?></td>
                                <td><?= $seatCell($row['supervisor_name'] ?? '') ?></td>
                                <td><?= $seatCell($row['officer_name'] ?? '') ?></td>
                                <td><?= $seatCell($row['back_office_name'] ?? '') ?></td>
                                <td><a href="<?= connectorEsc(url('modules/leads/leads_reports.php') . '?tab=connectors') ?>"><?= number_format((int)$row['lead_count']) ?></a></td>
                                <td class="text-end text-nowrap">
                                    <a class="btn btn-sm btn-outline-primary" href="<?= connectorEsc(connectorPageUrl('connector_account.php', ['account' => $uid])) ?>">Edit</a>
                                    <a class="btn btn-sm btn-outline-secondary" href="<?= connectorEsc(url('modules/leads/sales_leads.php')) ?>">Sales leads</a>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>
<input type="hidden" id="connectorCsrf" value="<?= connectorEsc($_SESSION['csrf_token'] ?? '') ?>">
<script>
document.querySelectorAll('.js-view-connector-mobile').forEach(function (button) {
    button.addEventListener('click', function () {
        var body = new URLSearchParams();
        body.set('csrf_token', document.getElementById('connectorCsrf').value);
        body.set('user_id', button.getAttribute('data-user') || '');
        fetch(<?= json_encode(url('modules/connectors/connector_mobile.php')) ?>, {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body: body.toString()
        }).then(function (response) { return response.json(); }).then(function (data) {
            var slot = button.parentElement.querySelector('.js-connector-mobile');
            if (!data || !data.ok) {
                if (slot) slot.textContent = (data && data.message) ? data.message : 'The mobile number could not be shown.';
                return;
            }
            if (slot) {
                slot.textContent = data.mobile;
                slot.classList.remove('text-muted');
            }
            var field = document.getElementById('connector_mobile');
            if (field && button.parentElement.contains(field)) field.value = data.mobile;
            button.remove();
        });
    });
});
</script>
<?php include __DIR__ . '/../../php_scripts/footer.php'; ?>
