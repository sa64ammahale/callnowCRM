<?php

require_once __DIR__ . '/../../php_scripts/auth.php';
require_once __DIR__ . '/../../php_scripts/super_admin.php';
require_once __DIR__ . '/../../php_scripts/data_protection.php';

requirePermission('manage_database');
require_once __DIR__ . '/../../php_scripts/contact_staging.php';
$duplicateReview = null;

$userId = intval($_SESSION["id"]);

$isEdit = isset($_GET['ID']);
$id = $isEdit ? intval($_GET['ID']) : 0;

if (!$isEdit) {
    $storageCheck = checkStorageLimit($link, 1, USER_ID);
    if ($storageCheck) {
        $Message = $storageCheck;
        $type = "danger";
    }
}

$Message = "";
$type = "";

if (isset($_GET['success']) && $_GET['success'] == '1') {
    $Message = "New record added successfully!";
    $type = "success";
}

$rowData = null;
if ($isEdit) {
    $sql = "SELECT * FROM " . tn('TBL_MAIN') . " WHERE ID = ?";
    if ($stmt = mysqli_prepare($link, $sql)) {
        mysqli_stmt_bind_param($stmt, "i", $id);
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        $rowData = mysqli_fetch_assoc($res);
        mysqli_stmt_close($stmt);

        if (!$rowData) {
            $Message = "Record not found!";
            $type = "danger";
            $isEdit = false;
        }
    } else {
        $Message = "Database error: " . mysqli_error($link);
        $type = "danger";
    }
}

if (isset($_POST['submit'])) {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        $Message = "Error: Invalid session token. Please try again.";
        $type = "danger";
    } else {
        $name       = trim($_POST['name'] ?? '');
        $mobile     = trim($_POST['mobile'] ?? '');
        $company    = trim($_POST['company'] ?? '');
        $package    = trim($_POST['package'] ?? '');
        $other_info = trim($_POST['other_info'] ?? '');
        $upload_to  = $_POST['upload_to'] ?? 'main';
        $consentAgreed = !empty($_POST['terms_agreed']);

        $cleanMob = normalize_indian_phone($mobile);

        if ($cleanMob === null) {
            $Message = "Invalid mobile number! Please enter a valid 10-digit Indian mobile number (e.g. 9876543210 or +91 98765 43210).";
            $type = "danger";
        } else {
            $mobile = $cleanMob;
            $dndQ = mysqli_prepare($link, "SELECT id FROM " . tn('TBL_DND_REGISTRY') . " WHERE phone_number = ? LIMIT 1");
            $isDndContact = false;
            if ($dndQ) {
                mysqli_stmt_bind_param($dndQ, "s", $cleanMob);
                mysqli_stmt_execute($dndQ);
                mysqli_stmt_store_result($dndQ);
                $isDndContact = (mysqli_stmt_num_rows($dndQ) > 0);
                mysqli_stmt_close($dndQ);
            }

            if (!$isEdit && !$consentAgreed) {
                $Message = "Customer consent is required before this personal data can be saved.";
                $type = "danger";
            } elseif ($isDndContact) {
                $Message = "Cannot add or update contact: Mobile number $mobile is permanently registered in Do-Not-Disturb (DND).";
                $type = "danger";
            } else {
                $error = false;

            if ($isEdit) {
                stagingLock($link, $mobile);
                $duplicateMain = stagingQuery($link, "SELECT ID FROM " . tn('TBL_MAIN') . " WHERE MAINDATABASE_MOBILE = ? AND ID <> ?",
                    'si', [$mobile, $id])->get_result()->fetch_assoc();
                if ($duplicateMain || (($rowData['MAINDATABASE_MOBILE'] ?? '') !== $mobile && stagingCounts($link, $mobile)['temporary'])) {
                    $Message = $duplicateMain ? 'This number already exists in Main.' : 'This number is in Temporary. Use Transfer to add it to Main.';
                    $type = 'warning';
                } else {
                    $sql_update = "UPDATE " . tn('TBL_MAIN') . " SET
                        MAINDATABASE_NAME = ?,
                        MAINDATABASE_MOBILE = ?,
                        MAINDATABASE_COMPANY = ?,
                        MAINDATABASE_PACKAGE = ?,
                        MAINDATABASE_OTHER_INFO = ?,
                        MAINDATABASE_CALL_DIALED_USER = ?
                        WHERE ID = ?";

                    if ($stmt = mysqli_prepare($link, $sql_update)) {
                        mysqli_stmt_bind_param($stmt, "sssssii", $name, $mobile, $company, $package, $other_info, $userId, $id);
                        if (mysqli_stmt_execute($stmt)) {
                            $Message = "Record updated successfully!";
                            $type = "success";

                            logActivity($link, $userId, "UPDATE", "Updated MAIN record (ID: $id)", (string)$id, tn('TBL_MAIN'));

                            $stmt2 = mysqli_prepare($link, "SELECT * FROM " . tn('TBL_MAIN') . " WHERE ID = ?");
                            mysqli_stmt_bind_param($stmt2, "i", $id);
                            mysqli_stmt_execute($stmt2);
                            $res2 = mysqli_stmt_get_result($stmt2);
                            $rowData = mysqli_fetch_assoc($res2);
                            mysqli_stmt_close($stmt2);
                        } else {
                            $Message = "Database error while updating main: " . mysqli_stmt_error($stmt);
                            $type = "danger";
                        }
                        mysqli_stmt_close($stmt);
                    } else {
                        $Message = "Database prepare error: " . mysqli_error($link);
                        $type = "danger";
                    }

                }
            } else {
                $target = $upload_to === 'temp' ? 'temporary' : $upload_to;
                if (!in_array($target, ['main', 'temporary', 'both'], true) || ($target !== 'main' && !isAdmin())) {
                    http_response_code(403);
                    $Message = 'Admin access is required for Temporary upload.';
                    $type = 'danger';
                } else {
                    $approval = null;
                    $review = $_SESSION['single_contact_review'] ?? [];
                    if (isset($_POST['duplicate_action']) &&
                        ($review['token'] ?? null) === ($_POST['duplicate_review_token'] ?? '') &&
                        ($review['target'] ?? null) === $target && ($review['mobile'] ?? null) === $mobile) {
                        $approval = $_POST['duplicate_action'] === 'approve';
                    }
                    try {
                        ensureContactStagingSchema($link);
                        $result = stagingImportContact($link,
                            ['name' => $name, 'mobile' => $mobile, 'company' => $company,
                             'package' => $package, 'other' => $other_info], $target, $approval, $userId);
                        unset($_SESSION['single_contact_review']);
                        switch ($result['outcome']) {
                            case 'confirm':
                                $duplicateReview = $result['counts'] + ['mobile' => $mobile, 'target' => $target,
                                    'token' => bin2hex(random_bytes(16))];
                                $_SESSION['single_contact_review'] = $duplicateReview;
                                $type = 'warning';
                                $Message = 'This number already exists. Choose whether to save the incoming row in Temporary.';
                                break;
                            case 'staged':
                                $type = 'warning';
                                $Message = 'This number is already in Temporary. Use Transfer to add it to Main.';
                                break;
                            case 'dnd':
                                $type = 'danger';
                                $Message = 'This number is registered as Do Not Call.';
                                break;
                            case 'skipped':
                                $type = 'warning';
                                $Message = 'The duplicate was skipped.';
                                break;
                            default:
                                logActivity($link, $userId, 'INSERT', 'Added contact to ' . $target,
                                    (string)($result['main_id'] ?: $result['temporary_id']),
                                    $result['main_id'] ? tn('TBL_MAIN') : tn('TBL_TEMP'));
                                header("Location: add_single_number?success=1");
                                exit;
                        }
                    } catch (Throwable $e) {
                        error_log('Single contact import: ' . $e->getMessage());
                        $Message = 'Unable to save the contact. Please retry.';
                        $type = 'danger';
                    }
                }
            }
        }
    }
}
}

$pageTitle = ($isEdit ? 'Edit Customer' : 'Add Single Number') . ' • CallNow CRM';
include __DIR__ . '/../../php_scripts/header.php';
?>

<div class="container-fluid px-3 py-3">
    <!-- Module Header -->
    <div class="module-header mb-3">
        <div>
            <nav aria-label="breadcrumb">
                <ol class="breadcrumb mb-1 fs-xs">
                    <li class="breadcrumb-item"><a href="<?= url('dashboard.php') ?>">Home</a></li>
                    <li class="breadcrumb-item"><a href="<?= url('modules/database/data_management_main.php') ?>">Data Management</a></li>
                    <li class="breadcrumb-item active" aria-current="page"><?= $isEdit ? 'Edit Customer' : 'Add Single Number' ?></li>
                </ol>
            </nav>
            <h1 class="h4 fw-bold text-dark mb-0"><?= $isEdit ? 'Edit Customer Record' : 'Add Single Number' ?></h1>
            <div class="text-muted fs-xs">Manual entry and instant registration of customer phone numbers into CRM repository</div>
        </div>
        <div class="module-header-actions">
            <a href="<?= url('modules/database/data_management_main.php') ?>" class="btn btn-secondary btn-sm">
                <i class="bi bi-database me-1"></i> Main Database
            </a>
            <a href="<?= url('modules/database/upload_data.php') ?>" class="btn btn-secondary btn-sm">
                <i class="bi bi-cloud-upload me-1"></i> Bulk CSV Upload
            </a>
        </div>
    </div>

    <div class="row justify-content-center">
        <div class="col-lg-6 col-md-8 col-12">
            <?php if (!empty($Message)): ?>
                <div class="alert alert-<?= htmlspecialchars($type ?: 'info'); ?> alert-dismissible fade show mb-3" role="alert">
                    <div class="d-flex align-items-center">
                        <i class="bi <?= ($type === 'success') ? 'bi-check-circle-fill' : 'bi-exclamation-triangle-fill'; ?> me-2 fs-5"></i>
                        <div class="fs-xs"><?= htmlspecialchars($Message) ?></div>
                    </div>
                    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                </div>
            <?php endif; ?>

            <div class="crm-card">
                <div class="crm-card-header">
                    <div class="crm-card-title">
                        <i class="bi <?= $isEdit ? 'bi-pencil-square' : 'bi-person-plus'; ?> text-primary me-2"></i>
                        <?= $isEdit ? 'Customer Record Information' : 'New Customer Details' ?>
                    </div>
                </div>
                <div class="crm-card-body">
                    <form method="POST" novalidate>
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'] ?? '', ENT_QUOTES, 'UTF-8') ?>">
                        
                        <div class="row g-3">
                            <div class="col-12">
                                <label class="form-label" for="name">Customer Full Name <span class="text-danger">*</span></label>
                                <input type="text" name="name" id="name" class="form-control" placeholder="e.g. Ramesh Kumar" required
                                       value="<?php echo htmlspecialchars($rowData['MAINDATABASE_NAME'] ?? ($_POST['name'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>">
                            </div>

                            <div class="col-md-6">
                                <label class="form-label" for="mobile">Mobile Number <span class="text-danger">*</span></label>
                                <div class="input-group">
                                    <span class="input-group-text"><i class="bi bi-telephone"></i></span>
                                    <input type="text" name="mobile" id="mobile" class="form-control" placeholder="e.g. 9876543210 or +91 98765 43210"
                                           required
                                           value="<?php echo htmlspecialchars($rowData['MAINDATABASE_MOBILE'] ?? ($_POST['mobile'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>">
                                </div>
                            </div>

                            <div class="col-md-6">
                                <label class="form-label" for="company">Company / Organization</label>
                                <input type="text" name="company" id="company" class="form-control" placeholder="e.g. Tata Consultancy"
                                       value="<?php echo htmlspecialchars($rowData['MAINDATABASE_COMPANY'] ?? ($_POST['company'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>">
                            </div>

                            <div class="col-md-6">
                                <label class="form-label" for="package">Package / Product Tag</label>
                                <input type="text" name="package" id="package" class="form-control" placeholder="e.g. Personal Loan / Premium"
                                       value="<?php echo htmlspecialchars($rowData['MAINDATABASE_PACKAGE'] ?? ($_POST['package'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>">
                            </div>

                            <div class="col-md-6">
                                <label class="form-label" for="upload_to">Target Repository</label>
                                <select name="upload_to" id="upload_to" class="form-select" <?php echo $isEdit ? 'disabled' : ''; ?>>
                                    <option value="main" <?php if(!isset($_POST['upload_to']) && !isset($rowData) || (isset($_POST['upload_to']) && $_POST['upload_to']=='main')) echo 'selected'; ?>>Main Database</option>
                                    <?php if (isAdmin() && !$isEdit): ?>
                                    <option value="temp" <?php if(isset($_POST['upload_to']) && $_POST['upload_to']=='temp') echo 'selected'; ?>>Temporary Staging Database</option>
                                    <option value="both" <?php if(isset($_POST['upload_to']) && $_POST['upload_to']=='both') echo 'selected'; ?>>Both Databases</option>
                                    <?php endif; ?>
                                </select>
                                <?php if ($isEdit): ?>
                                    <div class="form-text fs-xs">Target database cannot be changed while updating an existing record.</div>
                                <?php endif; ?>
                            </div>

                            <?php if (!$isEdit): ?>
                            <div class="col-12">
                                <div class="form-check">
                                    <input type="checkbox" name="terms_agreed" value="1" class="form-check-input" id="dpdpConsent" <?= !empty($_POST['terms_agreed']) ? 'checked' : '' ?> required>
                                    <label class="form-check-label" for="dpdpConsent"><?= htmlspecialchars(dpdpPurposeText($link), ENT_QUOTES, 'UTF-8') ?></label>
                                </div>
                            </div>
                            <?php endif; ?>
                            <div class="col-12">
                                <label class="form-label" for="other_info">Additional Notes & Remarks</label>
                                <textarea name="other_info" id="other_info" class="form-control" rows="3" placeholder="Lead background, customer timing preference, or call notes..."><?php echo htmlspecialchars($rowData['MAINDATABASE_OTHER_INFO'] ?? ($_POST['other_info'] ?? ''), ENT_QUOTES, 'UTF-8'); ?></textarea>
                            </div>

                            <div class="col-12 pt-2 border-top d-flex align-items-center justify-content-between gap-2">
                                <a href="<?= url('modules/database/data_management_main.php') ?>" class="btn btn-secondary">
                                    <i class="bi bi-x-lg me-1"></i> Cancel
                                </a>
                                <?php if ($duplicateReview): ?>
                                <input type="hidden" name="submit" value="1">
                                <input type="hidden" name="duplicate_review_token" value="<?= htmlspecialchars($duplicateReview['token'], ENT_QUOTES, 'UTF-8') ?>">
                                <div>
                                    <p class="mb-2"><?= htmlspecialchars($duplicateReview['mobile'], ENT_QUOTES, 'UTF-8') ?>
                                        — Temporary: <?= $duplicateReview['temporary'] ?>, Main: <?= $duplicateReview['main'] ?>, incoming: 1</p>
                                    <button type="submit" name="duplicate_action" value="skip" class="btn btn-outline-secondary">Skip duplicate</button>
                                    <button type="submit" name="duplicate_action" value="approve" class="btn btn-primary">Save in Temporary</button>
                                </div>
                                <?php else: ?>
                                <button type="submit" name="submit" class="btn btn-primary">
                                    <i class="bi bi-check-lg me-1"></i> <?php echo $isEdit ? 'Update Customer Record' : 'Save & Register Number'; ?>
                                </button>
                                <?php endif; ?>
                            </div>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </div>
</div>

<?php include __DIR__ . '/../../php_scripts/footer.php'; ?>
