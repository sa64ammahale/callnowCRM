<?php
require_once __DIR__ . '/../../php_scripts/auth.php';
require_once __DIR__ . '/../../php_scripts/data_protection.php';

if (!dpdpCanUseRightsDesk()) {
    http_response_code(403);
    exit('You do not have permission to open the Rights desk.');
}

ensureDataProtectionSchema($link);
$msg = '';
$msgType = 'success';
$accessResult = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        $msg = 'Invalid session token.';
        $msgType = 'danger';
    } else {
        $action = (string)($_POST['dpdp_action'] ?? '');
        if ($action === 'save_grievance') {
            if (!dpdpCanEditGrievance()) {
                $msg = 'Only an Admin can change the grievance contact.';
                $msgType = 'danger';
            } elseif (dpdpSaveGrievance($link, (string)($_POST['grievance_name'] ?? ''), (string)($_POST['grievance_email'] ?? ''), (string)($_POST['grievance_phone'] ?? ''))) {
                logActivity($link, (int)USER_ID, 'UPDATE', 'Updated the data protection grievance contact', '', 'app_settings');
                $msg = 'Grievance contact saved.';
            } else {
                $msg = 'The grievance contact could not be saved.';
                $msgType = 'danger';
            }
        } elseif ($action === 'rights_request') {
            $done = dpdpFulfillRequest(
                $link,
                (string)($_POST['request_type'] ?? ''),
                (string)($_POST['mobile'] ?? ''),
                (int)USER_ID,
                (string)($_POST['notes'] ?? ''),
                (string)($_POST['correction_name'] ?? ''),
                (string)($_POST['correction_company'] ?? ''),
                (string)($_POST['customer_name'] ?? '')
            );
            if (empty($done['ok'])) {
                $msg = (string)($done['message'] ?? 'The request could not be completed.');
                $msgType = 'danger';
            } else {
                $msg = 'Request #' . (int)$done['id'] . ' completed.';
                if (($done['type'] ?? '') === 'ACCESS') {
                    $accessResult = $done['result']['held'] ?? null;
                }
            }
        }
    }
}

$purpose = dpdpPurposeText($link);
$grievance = dpdpGrievance($link);
$requests = dpdpListRequests($link);
$pageTitle = 'Data Protection - CallNow CRM';
include __DIR__ . '/../../php_scripts/header.php';
?>
<div class="container-fluid py-3">
    <h1 class="h4 mb-3">Data protection</h1>
    <?php if ($msg !== ''): ?>
        <div class="alert alert-<?= htmlspecialchars($msgType, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($msg, ENT_QUOTES, 'UTF-8') ?></div>
    <?php endif; ?>

    <div class="card mb-3">
        <div class="card-body">
            <h2 class="h6">Purpose notice</h2>
            <p class="mb-3"><?= htmlspecialchars($purpose, ENT_QUOTES, 'UTF-8') ?></p>
            <?php foreach (dpdpDetailedNoticeSections() as $section): ?>
                <h3 class="h6 mb-1"><?= htmlspecialchars($section['title'], ENT_QUOTES, 'UTF-8') ?></h3>
                <?php foreach ($section['paragraphs'] as $paragraph): ?>
                    <p class="text-secondary mb-2"><?= htmlspecialchars($paragraph, ENT_QUOTES, 'UTF-8') ?></p>
                <?php endforeach; ?>
            <?php endforeach; ?>
            <div class="small text-muted">Notice version <?= htmlspecialchars(DPDP_NOTICE_VERSION, ENT_QUOTES, 'UTF-8') ?></div>
        </div>
    </div>

    <div class="card mb-3">
        <div class="card-body">
            <h2 class="h6">Grievance contact</h2>
            <?php if (dpdpCanEditGrievance()): ?>
            <form method="post" class="row g-2">
                <?= csrfField() ?>
                <input type="hidden" name="dpdp_action" value="save_grievance">
                <div class="col-md-4">
                    <label class="form-label" for="grievance_name">Name</label>
                    <input class="form-control" id="grievance_name" name="grievance_name" value="<?= htmlspecialchars($grievance['name'], ENT_QUOTES, 'UTF-8') ?>">
                </div>
                <div class="col-md-4">
                    <label class="form-label" for="grievance_email">Email</label>
                    <input class="form-control" id="grievance_email" name="grievance_email" value="<?= htmlspecialchars($grievance['email'], ENT_QUOTES, 'UTF-8') ?>">
                </div>
                <div class="col-md-4">
                    <label class="form-label" for="grievance_phone">Phone</label>
                    <input class="form-control" id="grievance_phone" name="grievance_phone" value="<?= htmlspecialchars($grievance['phone'], ENT_QUOTES, 'UTF-8') ?>">
                </div>
                <div class="col-12">
                    <button class="btn btn-primary" type="submit">Save grievance contact</button>
                </div>
            </form>
            <?php else: ?>
            <p class="mb-0">
                <?= htmlspecialchars($grievance['name'] !== '' ? $grievance['name'] : 'Not set', ENT_QUOTES, 'UTF-8') ?>
                <?php if ($grievance['email'] !== ''): ?> · <?= htmlspecialchars($grievance['email'], ENT_QUOTES, 'UTF-8') ?><?php endif; ?>
                <?php if ($grievance['phone'] !== ''): ?> · <?= htmlspecialchars($grievance['phone'], ENT_QUOTES, 'UTF-8') ?><?php endif; ?>
            </p>
            <?php endif; ?>
        </div>
    </div>

    <div class="card mb-3">
        <div class="card-body">
            <h2 class="h6">Customer rights request</h2>
            <form method="post" class="row g-2">
                <?= csrfField() ?>
                <input type="hidden" name="dpdp_action" value="rights_request">
                <div class="col-md-3">
                    <label class="form-label" for="mobile">Mobile</label>
                    <input class="form-control" id="mobile" name="mobile" required>
                </div>
                <div class="col-md-3">
                    <label class="form-label" for="request_type">Request</label>
                    <select class="form-select" id="request_type" name="request_type">
                        <option value="ACCESS">Access</option>
                        <option value="CORRECTION">Correction</option>
                        <option value="ERASURE">Erasure</option>
                    </select>
                </div>
                <div class="col-md-3">
                    <label class="form-label" for="correction_name">Corrected name</label>
                    <input class="form-control" id="correction_name" name="correction_name">
                </div>
                <div class="col-md-3">
                    <label class="form-label" for="correction_company">Corrected company</label>
                    <input class="form-control" id="correction_company" name="correction_company">
                </div>
                <div class="col-12">
                    <label class="form-label" for="notes">Notes</label>
                    <textarea class="form-control" id="notes" name="notes" rows="2"></textarea>
                </div>
                <div class="col-12">
                    <button class="btn btn-primary" type="submit">Complete request</button>
                </div>
            </form>
            <?php if (is_array($accessResult)): ?>
            <div class="mt-3">
                <h3 class="h6">Data held</h3>
                <?php foreach (['main' => 'Main', 'temp' => 'Temporary', 'leads' => 'Leads'] as $key => $label): ?>
                    <div class="fw-semibold"><?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?></div>
                    <?php if (empty($accessResult[$key])): ?>
                        <p class="text-muted">None</p>
                    <?php else: ?>
                        <ul>
                        <?php foreach ($accessResult[$key] as $row): ?>
                            <li><?= htmlspecialchars((string)($row['name'] ?? ''), ENT_QUOTES, 'UTF-8') ?> · <?= htmlspecialchars((string)($row['company'] ?? ''), ENT_QUOTES, 'UTF-8') ?></li>
                        <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>
        </div>
    </div>

    <div class="card">
        <div class="card-body">
            <h2 class="h6">Recent requests</h2>
            <div class="table-responsive">
                <table class="table table-sm">
                    <thead>
                        <tr><th>ID</th><th>Type</th><th>Mobile</th><th>Status</th><th>By</th><th>When</th></tr>
                    </thead>
                    <tbody>
                    <?php if ($requests === []): ?>
                        <tr><td colspan="6" class="text-muted">No requests yet.</td></tr>
                    <?php endif; ?>
                    <?php foreach ($requests as $req): ?>
                        <tr>
                            <td>#<?= (int)$req['id'] ?></td>
                            <td><?= htmlspecialchars((string)$req['request_type'], ENT_QUOTES, 'UTF-8') ?></td>
                            <td><?= htmlspecialchars((string)$req['mobile'], ENT_QUOTES, 'UTF-8') ?></td>
                            <td><?= htmlspecialchars((string)$req['status'], ENT_QUOTES, 'UTF-8') ?></td>
                            <td><?= htmlspecialchars((string)($req['requester_name'] ?? ''), ENT_QUOTES, 'UTF-8') ?></td>
                            <td><?= htmlspecialchars((string)$req['created_at'], ENT_QUOTES, 'UTF-8') ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>
<?php include __DIR__ . '/../../php_scripts/footer.php'; ?>
