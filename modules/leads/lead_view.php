<?php
require_once __DIR__ . '/../../php_scripts/auth.php';
require_once __DIR__ . '/lead_common.php';
requirePermission('manage_leads');

if (!isset($_GET['id']) || !is_numeric($_GET['id'])) {
    header("Location: " . url('modules/leads/lead_list.php'));
    exit;
}

ensureLeadModuleSchema($link);
mysqli_set_charset($link, 'utf8mb4');

$leadId = (int)$_GET['id'];
$statusOptions = leadStatusOptions();
$salesStageOptions = leadSalesStageOptions();
$caseStatusOptions = loginCaseStatusOptions();
$caseStatusMeta = loginCaseStatusMeta();
$loginModeOptions = loginModeOptions();
$loanTypeOptions = loanTypeOptions();
$bankOptions = indianBankOptions();

$accessCondition = getLeadAccessCondition($link, 'l');
$accessWhere = $accessCondition ? (' AND ' . $accessCondition) : '';

$leadSql = "
    SELECT
        l.*,
        COALESCE(NULLIF(m.MAINDATABASE_NAME, ''), NULLIF(l.NAME, ''), CONCAT('Lead #', l.lead_id)) AS customer_name,
        COALESCE(NULLIF(m.MAINDATABASE_MOBILE, ''), NULLIF(l.MOBILE, ''), 'N/A') AS mobile,
        COALESCE(NULLIF(m.MAINDATABASE_COMPANY, ''), NULLIF(l.COMPANY_NAME, ''), '') AS company_name,
        m.MAINDATABASE_OTHER_INFO AS other_info,
        u.NAME AS assigned_name,
        t.TEAM_NAME AS team_name
    FROM " . tn('TBL_LEADS') . " l
    LEFT JOIN " . tn('TBL_MAIN') . " m ON m.ID = l.cust_id
    LEFT JOIN " . tn('TBL_USERS') . " u ON u.ID = l.assigned_to
    LEFT JOIN " . tn('TBL_TEAMS') . " t ON t.ID = l.team_id
    WHERE l.lead_id = ?{$accessWhere}
    LIMIT 1
";
$stmt = mysqli_prepare($link, $leadSql);
mysqli_stmt_bind_param($stmt, 'i', $leadId);
mysqli_stmt_execute($stmt);
$lead = mysqli_stmt_get_result($stmt)->fetch_assoc();
mysqli_stmt_close($stmt);

if (!$lead || !canViewLead($link, $lead)) {
    $_SESSION['success_message'] = 'Lead not found or access denied.';
    $_SESSION['flash_class'] = 'danger';
    header('Location: ' . url('modules/leads/lead_list.php'));
    exit;
}

$canEdit = canEditLead($lead);
$canPull = canPullToTray($lead);

$TBL_USERS = getLeadAssignableTBL_USERS($link);
$canEditAssignment = canEditLeadAssignment();
$canMoveStage = canMoveLeadStage();
$canOverrideFinal = canChangeFinalLeadStatus();
$isLockedFinal = isLeadLockedFinal($lead);
$canBackOfficeQueue = isSuperAdmin() || isAdmin() || isManager() || can('back_office_queue');
$currentSalesStage = strtoupper(trim((string)($lead['lead_stage_new'] ?? 'NEW')));
$currentCaseStatus = strtoupper(trim((string)($lead['login_case_status'] ?? '')));

// Threaded notes
$notes = [];
$ns = mysqli_prepare($link, "SELECT n.*, u.NAME AS author FROM " . tn('TBL_LEAD_NOTES') . " n LEFT JOIN " . tn('TBL_USERS') . " u ON u.ID = n.user_id WHERE n.lead_id = ? ORDER BY n.created_at ASC");
if ($ns) {
    mysqli_stmt_bind_param($ns, 'i', $leadId);
    mysqli_stmt_execute($ns);
    $nr = mysqli_stmt_get_result($ns);
    while ($nr && $row = mysqli_fetch_assoc($nr)) $notes[] = $row;
    mysqli_stmt_close($ns);
}

// Follow-ups
$followups = [];
$fs = mysqli_prepare($link, "SELECT * FROM " . tn('TBL_LEAD_FOLLOWUPS') . " WHERE lead_id = ? ORDER BY followup_at ASC");
if ($fs) {
    mysqli_stmt_bind_param($fs, 'i', $leadId);
    mysqli_stmt_execute($fs);
    $fr = mysqli_stmt_get_result($fs);
    while ($fr && $row = mysqli_fetch_assoc($fr)) $followups[] = $row;
    mysqli_stmt_close($fs);
}

// Complete Calling History (from Client Contact & Lead)
$callLogs = [];
$leadCustId = (int)($lead['cust_id'] ?? 0);
$cls = mysqli_prepare($link, "
    SELECT cl.*, u.NAME as officer_name 
    FROM " . tn('TBL_CALL_LOGS') . " cl
    LEFT JOIN " . tn('TBL_USERS') . " u ON cl.user_id = u.ID
    WHERE cl.lead_id = ? 
       OR (cl.client_contact_id = ? AND cl.source IN ('MAIN', 'TEMP'))
       OR (cl.record_id = ? AND cl.source IN ('MAIN', 'TEMP'))
    ORDER BY COALESCE(cl.call_time, cl.created_at) DESC
");
if ($cls) {
    mysqli_stmt_bind_param($cls, 'iii', $leadId, $leadCustId, $leadCustId);
    mysqli_stmt_execute($cls);
    $clr = mysqli_stmt_get_result($cls);
    while ($clr && $row = mysqli_fetch_assoc($clr)) $callLogs[] = $row;
    mysqli_stmt_close($cls);
}

$flashMessage = $_SESSION['success_message'] ?? '';
$flashClass = $_SESSION['flash_class'] ?? 'success';
unset($_SESSION['success_message'], $_SESSION['flash_class']);

$workflowSteps = leadJourneySteps();

$currentStatus = (string)($lead['lead_status_new'] ?? 'LEAD');
$stepKeys = array_column($workflowSteps, 'key');
$currentStepIndex = array_search($currentStatus, $stepKeys, true);
if ($currentStepIndex === false) {
    $currentStepIndex = 0;
}
$daysInStage = $lead['updated_at'] ? max(0, (int)((time() - strtotime($lead['updated_at'])) / 86400)) : 0;
?>
<?php $pageTitle = 'Lead #' . $leadId . ' - ' . htmlspecialchars($lead['customer_name'] ?? 'Lead #' . $leadId, ENT_QUOTES, 'UTF-8'); include __DIR__ . '/../../php_scripts/header.php'; ?>

<datalist id="loanTypeOptions">
    <?php foreach ($loanTypeOptions as $loanType): ?>
        <option value="<?= htmlspecialchars($loanType) ?>">
    <?php endforeach; ?>
</datalist>
<datalist id="bankOptions">
    <?php foreach ($bankOptions as $bank): ?>
        <option value="<?= htmlspecialchars($bank) ?>">
    <?php endforeach; ?>
</datalist>

<nav aria-label="breadcrumb">
    <ol class="breadcrumb mb-2">
        <li class="breadcrumb-item"><a href="<?= url('dashboard.php') ?>">Home</a></li>
        <li class="breadcrumb-item"><a href="<?= url('modules/leads/lead_list.php') ?>">Leads</a></li>
        <li class="breadcrumb-item active" aria-current="page"><?= htmlspecialchars($lead['customer_name'] ?? ('Lead #' . $leadId)) ?></li>
    </ol>
</nav>

<div class="crm-module-header">
    <div>
        <div class="crm-module-header-title">
            <i class="bi bi-person-badge text-primary"></i>
            <h1><?= htmlspecialchars($lead['customer_name'] ?? 'Lead #' . $leadId) ?> <span class="text-muted fw-normal fs-6">#<?= $leadId ?></span></h1>
            <span class="badge <?= leadStatusBadgeClass($currentStatus) ?> ms-2"><?= htmlspecialchars($currentStatus) ?></span>
            <?php if ($isLockedFinal): ?>
                <span class="badge bg-dark ms-1" title="Status is finalized and locked"><i class="bi bi-lock-fill me-1"></i>Finalized &amp; Locked</span>
            <?php endif; ?>
        </div>
        <p class="crm-module-header-desc">
            Assigned to <strong><?= htmlspecialchars($lead['assigned_name'] ?? 'Unassigned') ?></strong>
            <?php if ($daysInStage > 0): ?> &bull; <?= $daysInStage ?> days in stage<?php endif; ?>
            <?php if (!empty($lead['team_name'])): ?> &bull; Team: <?= htmlspecialchars($lead['team_name']) ?><?php endif; ?>
        </p>
    </div>
    <div class="crm-module-header-actions">
        <a href="<?= url('modules/leads/lead_list.php') ?>" class="btn btn-secondary btn-sm"><i class="bi bi-arrow-left me-1"></i> Register</a>
        <a href="<?= url('modules/leads/lead_pipeline.php') ?>" class="btn btn-secondary btn-sm"><i class="bi bi-kanban me-1"></i> Pipeline</a>
        <a href="<?= url('modules/leads/lead_sheet.php') ?>" class="btn btn-secondary btn-sm"><i class="bi bi-file-earmark-spreadsheet me-1"></i> Login Sheet</a>
        <a href="<?= url('modules/leads/leads_dashboard.php') ?>" class="btn btn-secondary btn-sm"><i class="bi bi-bar-chart me-1"></i> Analytics</a>
    </div>
</div>

<?php if ((int)($lead['rework_flag'] ?? 0) === 1 || $currentCaseStatus === 'REWORK'): ?>
    <div class="alert alert-warning d-flex align-items-start gap-2 mb-3" role="alert">
        <i class="bi bi-exclamation-triangle-fill fs-5 mt-1"></i>
        <div>
            <div class="fw-bold">
                Rework Required
                <?php if ((int)($lead['rework_count'] ?? 0) > 0): ?>
                    <span class="badge bg-dark ms-1">Count: <?= (int)$lead['rework_count'] ?></span>
                <?php endif; ?>
            </div>
            <div class="small"><?= htmlspecialchars($lead['rework_reason'] ?: 'Back Office requested rework on this case.') ?></div>
        </div>
    </div>
<?php endif; ?>

<?php if ($flashMessage): ?>
    <div class="alert alert-<?= htmlspecialchars($flashClass) ?> alert-dismissible fade show mb-3" role="alert">
        <?= htmlspecialchars($flashMessage) ?>
        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
    </div>
<?php endif; ?>

<!-- Quick Actions & Handover Toolbar -->
<div class="crm-toolbar mb-3">
    <div class="crm-toolbar-left d-flex flex-wrap gap-2">
        <?php if ($canEdit && (!$isLockedFinal || $canOverrideFinal)): ?>
            <?php if ($currentCaseStatus === '' || $currentCaseStatus === 'REWORK'): ?>
                <button type="button" class="btn btn-sm btn-info text-white" id="lvPushLoginQueueBtn"><i class="bi bi-send-check me-1"></i> Push to Login Queue</button>
            <?php endif; ?>
            <?php if ($canBackOfficeQueue && $currentCaseStatus === 'LOGIN_QUEUE'): ?>
                <button type="button" class="btn btn-sm btn-success" id="lvPushForLoginBtn"><i class="bi bi-box-arrow-in-right me-1"></i> Push for Login</button>
            <?php endif; ?>
            <?php if ($canBackOfficeQueue && in_array($currentCaseStatus, ['LOGIN_QUEUE', 'LOGIN', 'HOLD', 'PENDING', 'BANK_UNDERWRITING', 'SANCTIONED'], true)): ?>
                <button type="button" class="btn btn-sm btn-warning" id="lvSendReworkBtn"><i class="bi bi-arrow-counterclockwise me-1"></i> Send to Rework</button>
            <?php endif; ?>
        <?php endif; ?>
        <?php if ($canEdit): ?>
            <button type="button" class="btn btn-sm btn-outline-primary" id="cloneBankBtn"><i class="bi bi-bank2 me-1"></i> Copy to Other Bank</button>
        <?php endif; ?>
    </div>
    <div class="crm-toolbar-right">
        <?php if (!$canEdit && $canPull): ?>
            <button type="button" class="btn btn-warning btn-sm" id="pullBtn"><i class="bi bi-inbox me-1"></i> Pull into my tray</button>
        <?php elseif (!$canEdit): ?>
            <span class="badge bg-secondary"><i class="bi bi-lock me-1"></i> Read-only mode</span>
        <?php endif; ?>
    </div>
</div>

<!-- Zoho Workflow Progression Bar -->
<div class="card mb-3">
    <div class="card-body p-2 bg-subtle">
        <div class="lv-stepper-wrap gap-2">
            <?php foreach ($workflowSteps as $stepIndex => $step): ?>
                <?php
                $isDone = $stepIndex < $currentStepIndex;
                $isActive = $stepIndex === $currentStepIndex;
                ?>
                <div class="d-flex align-items-center gap-2 p-2 border rounded bg-surface lv-step-item" style="<?= $isActive ? 'border-color:var(--primary)!important; background-color:var(--primary-soft)!important;' : '' ?>">
                    <span class="metric-card-icon sm <?= $isDone ? 'success' : ($isActive ? '' : 'text-muted') ?>" style="width:24px; height:24px; font-size:0.75rem;">
                        <i class="bi <?= $isDone ? 'bi-check-lg' : htmlspecialchars($step['icon']) ?>"></i>
                    </span>
                    <div class="min-w-0">
                        <div class="fw-semibold small text-truncate <?= $isActive ? 'text-primary' : 'text-dark' ?>" style="font-size:0.75rem;"><?= htmlspecialchars($step['label']) ?></div>
                        <div class="text-muted" style="font-size:0.625rem;"><?= $isDone ? 'Completed' : ($isActive ? 'Current Stage' : 'Pending') ?></div>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    </div>
</div>

<!-- Business Card Key Information Bar -->
<div class="row g-2 mb-3">
    <div class="col-xl-2 col-md-4 col-sm-6 col-12">
        <div class="p-2 border rounded bg-surface">
            <div class="text-muted text-uppercase" style="font-size:0.625rem; font-weight:600;">Customer Mobile</div>
            <div class="fw-bold text-dark small">
                <?php $lvCanView = canViewFullPhone(); $lvMobile = $lead['mobile'] ?? ''; ?>
                <?php if ($lvCanView || empty($lvMobile)): ?>
                    <?php if (!empty($lvMobile)): ?>
                        <a href="tel:<?= htmlspecialchars($lvMobile) ?>" class="text-decoration-none text-dark"><i class="bi bi-telephone text-primary me-1"></i><?= htmlspecialchars($lvMobile) ?></a>
                    <?php else: ?>
                        <span class="text-muted">-</span>
                    <?php endif; ?>
                <?php else: ?>
                    <span class="phone-masked d-inline-block font-monospace" style="cursor:pointer;" data-record-id="<?= (int)($lead['lead_id'] ?? 0) ?>" data-source="LEADS" data-table="<?= tn('TBL_LEADS') ?>" title="Click to reveal number"><?= mask_phone($lvMobile) ?></span>
                    <button type="button" class="btn btn-sm btn-outline-secondary phone-reveal-btn ms-1" data-record-id="<?= (int)($lead['lead_id'] ?? 0) ?>" data-source="LEADS" data-table="<?= tn('TBL_LEADS') ?>" title="Reveal number"><i class="bi bi-eye"></i></button>
                <?php endif; ?>
            </div>
        </div>
    </div>
    <div class="col-xl-2 col-md-4 col-sm-6 col-12">
        <div class="p-2 border rounded bg-surface">
            <div class="text-muted text-uppercase" style="font-size:0.625rem; font-weight:600;">Employer / Company</div>
            <div class="fw-bold text-dark small text-truncate"><?= htmlspecialchars($lead['company_name'] ?: '-') ?></div>
        </div>
    </div>
    <div class="col-xl-2 col-md-4 col-sm-6 col-12">
        <div class="p-2 border rounded bg-surface">
            <div class="text-muted text-uppercase" style="font-size:0.625rem; font-weight:600;">Loan Type</div>
            <div class="fw-bold text-dark small"><?= htmlspecialchars($lead['loan_type'] ?: '-') ?></div>
        </div>
    </div>
    <div class="col-xl-2 col-md-4 col-sm-6 col-12">
        <div class="p-2 border rounded bg-surface">
            <div class="text-muted text-uppercase" style="font-size:0.625rem; font-weight:600;">Requested Amount</div>
            <div class="fw-bold text-dark small"><?= htmlspecialchars($lead['loan_amount'] ?: '-') ?></div>
        </div>
    </div>
    <div class="col-xl-2 col-md-4 col-sm-6 col-12">
        <div class="p-2 border rounded bg-surface">
            <div class="text-muted text-uppercase" style="font-size:0.625rem; font-weight:600;">Next Follow-up</div>
            <div class="fw-bold text-dark small"><?= $lead['next_followup_at'] ? htmlspecialchars(date('d M Y', strtotime($lead['next_followup_at']))) : 'Not scheduled' ?></div>
        </div>
    </div>
    <div class="col-xl-2 col-md-4 col-sm-6 col-12">
        <div class="p-2 border rounded bg-surface">
            <div class="text-muted text-uppercase" style="font-size:0.625rem; font-weight:600;">App Number</div>
            <div class="fw-bold text-dark small"><?= htmlspecialchars($lead['loan_app_no'] ?: '-') ?></div>
        </div>
    </div>
</div>

<!-- Main Edit Form -->
<form method="POST" action="<?= url('modules/leads/lead_update.php') ?>" class="lv-form">
    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'] ?? '') ?>">
    <input type="hidden" name="lead_id" value="<?= $leadId ?>">
    <input type="hidden" name="action" value="save_lead">

    <div class="row g-3">
        <!-- Col 1: Customer & Follow-up Details -->
        <div class="col-lg-6">
            <!-- Stage & Assignment -->
            <div class="card mb-3">
                <div class="card-header">
                    <span><i class="bi bi-arrow-repeat text-primary me-2"></i>Stage & Ownership</span>
                    <span class="badge bg-secondary"><?= htmlspecialchars($currentStatus) ?></span>
                </div>
                <div class="card-body p-3">
                    <div class="row g-2">
                        <?php $statusDisabled = ($isLockedFinal && !$canOverrideFinal); ?>
                        <div class="col-sm-6">
                            <label class="form-label">Sales Stage</label>
                            <select name="lead_stage_new" id="lvSalesStage" class="form-select" <?= $statusDisabled ? 'disabled' : '' ?>>
                                <?php foreach ($salesStageOptions as $sg): ?>
                                    <option value="<?= htmlspecialchars($sg) ?>" <?= $currentSalesStage === $sg ? 'selected' : '' ?>><?= htmlspecialchars($sg) ?></option>
                                <?php endforeach; ?>
                            </select>
                            <?php if ($statusDisabled): ?>
                                <input type="hidden" name="lead_stage_new" value="<?= htmlspecialchars($currentSalesStage) ?>">
                            <?php endif; ?>
                        </div>
                        <div class="col-sm-6">
                            <label class="form-label">Login / Case Status</label>
                            <select name="login_case_status" id="lvCaseStatus" class="form-select" <?= $statusDisabled ? 'disabled' : '' ?>>
                                <option value="">— (Sales Only)</option>
                                <?php foreach ($caseStatusOptions as $st): ?>
                                    <option value="<?= htmlspecialchars($st) ?>" <?= $currentCaseStatus === $st ? 'selected' : '' ?>><?= htmlspecialchars($caseStatusMeta[$st]['label'] ?? $st) ?></option>
                                <?php endforeach; ?>
                            </select>
                            <?php if ($statusDisabled): ?>
                                <input type="hidden" name="login_case_status" value="<?= htmlspecialchars($currentCaseStatus) ?>">
                                <small class="text-muted d-block mt-1" style="font-size:0.75rem;"><i class="bi bi-lock-fill me-1"></i>Finalized &amp; locked. Only Admin/Super Admin can change.</small>
                            <?php endif; ?>
                        </div>
                        <div class="col-sm-6">
                            <label class="form-label">Legacy Pipeline Status</label>
                            <input type="text" class="form-control bg-light" value="<?= htmlspecialchars($currentStatus) ?>" readonly>
                            <input type="hidden" name="lead_status_new" value="<?= htmlspecialchars($currentStatus) ?>">
                        </div>
                        <div class="col-sm-6">
                            <label class="form-label">Assigned Agent</label>
                            <select name="assigned_to" class="form-select" <?= $canEditAssignment ? '' : 'disabled' ?>>
                                <?php foreach ($TBL_USERS as $user): ?>
                                    <option value="<?= (int)$user['ID'] ?>" <?= (int)$user['ID'] === (int)($lead['assigned_to'] ?? 0) ? 'selected' : '' ?>><?= htmlspecialchars($user['NAME']) ?></option>
                                <?php endforeach; ?>
                            </select>
                            <?php if (!$canEditAssignment): ?>
                                <input type="hidden" name="assigned_to" value="<?= (int)($lead['assigned_to'] ?? USER_ID) ?>">
                            <?php endif; ?>
                        </div>
                        <div class="col-sm-6">
                            <label class="form-label">Next Scheduled Follow-up</label>
                            <input type="date" name="next_followup_at" class="form-control" value="<?= htmlspecialchars($lead['next_followup_at'] ? date('Y-m-d', strtotime($lead['next_followup_at'])) : '') ?>">
                        </div>
                        <div class="col-sm-6">
                            <label class="form-label">Login Status</label>
                            <select name="login_status" class="form-select">
                                <option value="">—</option>
                                <option value="PENDING" <?= ($lead['login_status'] ?? '') === 'PENDING' ? 'selected' : '' ?>>Login Pending</option>
                                <option value="SUCCESS" <?= ($lead['login_status'] ?? '') === 'SUCCESS' ? 'selected' : '' ?>>Login Success</option>
                                <option value="REWORK_PENDING" <?= ($lead['login_status'] ?? '') === 'REWORK_PENDING' ? 'selected' : '' ?>>Rework Pending</option>
                                <option value="REJECTED" <?= ($lead['login_status'] ?? '') === 'REJECTED' ? 'selected' : '' ?>>Login Rejected</option>
                            </select>
                        </div>
                        <div class="col-12">
                            <label class="form-label">Disposition Remark</label>
                            <textarea name="remarks" class="form-control" rows="2" placeholder="Lead status notes..."><?= htmlspecialchars($lead['remarks'] ?? '') ?></textarea>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Customer Personal & Financial Profile -->
            <div class="card mb-3">
                <div class="card-header">
                    <span><i class="bi bi-person text-primary me-2"></i>Customer & Employment Info</span>
                </div>
                <div class="card-body p-3">
                    <div class="row g-2">
                        <div class="col-sm-6">
                            <label class="form-label">Customer Name</label>
                            <input type="text" name="customer_name" class="form-control" value="<?= htmlspecialchars($lead['customer_name'] ?? '') ?>">
                        </div>
                        <div class="col-sm-6">
                            <label class="form-label">Mobile Number</label>
                            <input type="text" name="mobile" class="form-control" value="<?= htmlspecialchars($lead['mobile'] ?? '') ?>">
                        </div>
                        <div class="col-sm-6">
                            <label class="form-label">Employer / Company Name</label>
                            <input type="text" name="company_name" class="form-control" value="<?= htmlspecialchars($lead['company_name'] ?? '') ?>">
                        </div>
                        <div class="col-sm-6">
                            <label class="form-label">Net Monthly Salary</label>
                            <input type="text" name="net_salary" class="form-control" value="<?= htmlspecialchars($lead['net_salary'] ?? '') ?>">
                        </div>
                        <div class="col-sm-6">
                            <label class="form-label">Salary Account Bank</label>
                            <input type="text" name="salary_account" class="form-control" value="<?= htmlspecialchars($lead['salary_account'] ?? '') ?>">
                        </div>
                        <div class="col-sm-6">
                            <label class="form-label">DSA Channel Partner</label>
                            <input type="text" name="dsa_name" class="form-control" value="<?= htmlspecialchars($lead['dsa_name'] ?? '') ?>">
                        </div>
                        <div class="col-sm-6">
                            <label class="form-label">Other Customer Information</label>
                            <textarea name="other_info" class="form-control" rows="2"><?= htmlspecialchars($lead['other_info'] ?? '') ?></textarea>
                        </div>
                        <div class="col-sm-6">
                            <label class="form-label">Other Info 2</label>
                            <textarea name="other_info_2" class="form-control" rows="2"><?= htmlspecialchars($lead['other_info_2'] ?? '') ?></textarea>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Col 2: Bank Login, Loan Details & Notes -->
        <div class="col-lg-6">
            <!-- Bank Login & Loan Parameters -->
            <div class="card mb-3">
                <div class="card-header">
                    <span><i class="bi bi-bank text-primary me-2"></i>Bank Login & Loan Terms</span>
                </div>
                <div class="card-body p-3">
                    <div class="row g-2">
                        <div class="col-sm-6">
                            <label class="form-label">Login Date</label>
                            <input type="date" name="login_date" class="form-control" value="<?= htmlspecialchars((string)($lead['login_date'] ?? '')) ?>">
                        </div>
                        <div class="col-sm-6">
                            <label class="form-label">Submission Mode</label>
                            <select name="login_mode" class="form-select">
                                <option value="">Select Mode</option>
                                <?php foreach ($loginModeOptions as $mode): ?>
                                    <option value="<?= htmlspecialchars($mode) ?>" <?= ($lead['login_mode'] ?? '') === $mode ? 'selected' : '' ?>><?= htmlspecialchars($mode) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-sm-6">
                            <label class="form-label">Target Bank Name</label>
                            <input type="text" name="bank_name" list="bankOptions" class="form-control" value="<?= htmlspecialchars($lead['bank_name'] ?? '') ?>">
                        </div>
                        <div class="col-sm-6">
                            <label class="form-label">Login Location / Branch</label>
                            <input type="text" name="login_location" class="form-control" value="<?= htmlspecialchars($lead['login_location'] ?? '') ?>">
                        </div>
                        <div class="col-sm-6">
                            <label class="form-label">Sanction / Disbursed Bank</label>
                            <input type="text" name="login_bank_name" list="bankOptions" class="form-control" value="<?= htmlspecialchars($lead['login_bank_name'] ?? '') ?>">
                        </div>
                        <div class="col-sm-6">
                            <label class="form-label">Bank RM Name</label>
                            <input type="text" name="bank_rm_name" class="form-control" value="<?= htmlspecialchars($lead['bank_rm_name'] ?? '') ?>">
                        </div>
                        <div class="col-sm-4">
                            <label class="form-label">Loan Amount</label>
                            <input type="text" name="loan_amount" class="form-control" value="<?= htmlspecialchars($lead['loan_amount'] ?? '') ?>">
                        </div>
                        <div class="col-sm-4">
                            <label class="form-label">Tenure (Years/Months)</label>
                            <input type="text" name="loan_tenure" class="form-control" value="<?= htmlspecialchars($lead['loan_tenure'] ?? '') ?>">
                        </div>
                        <div class="col-sm-4">
                            <label class="form-label">Loan Type</label>
                            <input type="text" name="loan_type" list="loanTypeOptions" class="form-control" value="<?= htmlspecialchars($lead['loan_type'] ?? '') ?>">
                        </div>
                        <div class="col-sm-6">
                            <label class="form-label">Loan Application No</label>
                            <input type="text" name="loan_app_no" class="form-control" value="<?= htmlspecialchars($lead['loan_app_no'] ?? '') ?>">
                        </div>
                        <div class="col-sm-6">
                            <label class="form-label">Promo / Scheme Code</label>
                            <input type="text" name="promo_code" class="form-control" value="<?= htmlspecialchars($lead['promo_code'] ?? '') ?>">
                        </div>
                        <div class="col-12">
                            <label class="form-label">Balance Transfer (BT) Details</label>
                            <textarea name="bt_details" class="form-control" rows="2" placeholder="Existing loan transfer details..."><?= htmlspecialchars($lead['bt_details'] ?? '') ?></textarea>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Notes & Follow-ups Accordion / Tabs -->
            <div class="card mb-3">
                <div class="card-header">
                    <span><i class="bi bi-chat-left-text text-primary me-2"></i>Activity Notes & Follow-up Log</span>
                </div>
                <div class="card-body p-3">
                    <!-- Threaded Notes -->
                    <div class="mb-3">
                        <div class="form-section-title"><i class="bi bi-sticky text-primary"></i> Team Notes</div>
                        <div class="p-2 border rounded bg-subtle mb-2" style="max-height: 180px; overflow-y: auto;">
                            <?php if (empty($notes)): ?>
                                <div class="text-muted small text-center py-2">No notes recorded yet.</div>
                            <?php else: ?>
                                <?php foreach ($notes as $n): ?>
                                    <div class="p-2 bg-surface border rounded mb-1">
                                        <div class="d-flex justify-content-between small text-muted mb-1" style="font-size:0.6875rem;">
                                            <strong><?= htmlspecialchars($n['author'] ?? 'System') ?></strong>
                                            <span><?= htmlspecialchars(date('d M Y, h:i A', strtotime($n['created_at']))) ?></span>
                                        </div>
                                        <div class="small text-dark"><?= nl2br(htmlspecialchars($n['note'])) ?></div>
                                    </div>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </div>
                        <?php if ($canEdit): ?>
                        <div class="d-flex gap-2" id="noteFormContainer">
                            <input type="text" id="quickNoteText" class="form-control form-control-sm" placeholder="Write a quick note...">
                            <button type="button" id="quickNoteBtn" class="btn btn-secondary btn-sm"><i class="bi bi-send"></i> Add</button>
                        </div>
                        <?php endif; ?>
                    </div>

                    <!-- Complete Calling History & Recordings (From Contact & Lead Journey) -->
                    <div class="mb-3">
                        <div class="form-section-title d-flex justify-content-between align-items-center">
                            <span><i class="bi bi-telephone-inbound text-primary me-1"></i> Customer Calling Journey</span>
                            <span class="badge bg-secondary" style="font-size:0.65rem;"><?= count($callLogs) ?> Call Attempts</span>
                        </div>
                        <div class="p-2 border rounded bg-subtle mb-2" style="max-height: 220px; overflow-y: auto;">
                            <?php if (empty($callLogs)): ?>
                                <div class="text-muted small text-center py-2">No historical call records found for this contact.</div>
                            <?php else: ?>
                                <?php foreach ($callLogs as $cl): 
                                    $clStatus = $cl['call_status'];
                                    $clBadge = 'bg-secondary';
                                    if (in_array(strtolower($clStatus), ['interested', 'lead', 'connected', 'deal converted'])) $clBadge = 'bg-success';
                                    elseif (in_array(strtolower($clStatus), ['callback', 'busy', 'follow-up'])) $clBadge = 'bg-warning text-dark';
                                    elseif (in_array(strtolower($clStatus), ['do not call', 'dnd'])) $clBadge = 'bg-danger';
                                ?>
                                    <div class="p-2 bg-surface border rounded mb-1">
                                        <div class="d-flex justify-content-between align-items-center">
                                            <span class="badge <?= $clBadge ?>" style="font-size:0.65rem;"><?= htmlspecialchars($clStatus) ?></span>
                                            <span class="text-muted" style="font-size:0.65rem;"><i class="bi bi-clock me-1"></i><?= date('d M Y, h:i A', strtotime($cl['call_time'] ?: $cl['created_at'])) ?></span>
                                        </div>
                                        <div class="d-flex justify-content-between align-items-center mt-1">
                                            <span class="text-dark fw-semibold" style="font-size:0.75rem;"><i class="bi bi-person me-1 text-muted"></i><?= htmlspecialchars($cl['officer_name'] ?: 'Officer') ?></span>
                                            <span class="badge bg-light text-dark border" style="font-size:0.65rem;"><i class="bi bi-stopwatch me-1"></i><?= (int)$cl['call_duration'] ?>s</span>
                                        </div>
                                        <?php if (!empty($cl['notes'])): ?>
                                            <div class="text-muted mt-1" style="font-size:0.6875rem;"><?= htmlspecialchars($cl['notes']) ?></div>
                                        <?php endif; ?>
                                        <?php if (!empty($cl['recording_url'])): ?>
                                            <div class="mt-1">
                                                <audio controls preload="none" style="height: 36px; width: 100%;">
                                                    <source src="<?= htmlspecialchars($cl['recording_url']) ?>">
                                                </audio>
                                            </div>
                                        <?php endif; ?>
                                    </div>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </div>
                    </div>

                    <!-- Scheduled Follow-ups -->
                    <div>
                        <div class="form-section-title"><i class="bi bi-clock-history text-primary"></i> Follow-up Tasks</div>
                        <div class="p-2 border rounded bg-subtle mb-2" style="max-height: 180px; overflow-y: auto;">
                            <?php if (empty($followups)): ?>
                                <div class="text-muted small text-center py-2">No scheduled follow-ups.</div>
                            <?php else: ?>
                                <?php foreach ($followups as $f): ?>
                                    <div class="p-2 bg-surface border rounded mb-1 d-flex justify-content-between align-items-center">
                                        <div>
                                            <div class="fw-semibold small text-dark"><i class="bi bi-alarm text-primary me-1"></i><?= htmlspecialchars(date('d M Y, h:i A', strtotime($f['followup_at']))) ?></div>
                                            <div class="text-muted" style="font-size:0.6875rem;"><?= htmlspecialchars($f['note'] ?: 'Follow-up call') ?></div>
                                        </div>
                                        <div>
                                            <?php if ($f['status'] === 'DONE'): ?>
                                                <span class="badge bg-success">Done</span>
                                            <?php elseif ($canEdit): ?>
                                                <button type="button" class="btn btn-sm btn-outline-success lv-mini-done py-0 px-2" style="font-size:0.75rem;" data-id="<?= (int)$f['id'] ?>"><i class="bi bi-check-lg"></i> Done</button>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Sticky Bottom Actions -->
    <div class="p-3 border rounded bg-surface d-flex flex-wrap justify-content-between align-items-center mt-3 position-sticky bottom-0 shadow-sm lv-sticky-actions">
        <span class="text-muted small"><i class="bi bi-info-circle me-1"></i>Changes will be saved and recorded in the audit history.</span>
        <div class="d-flex align-items-center gap-2">
            <a href="<?= url('modules/leads/lead_list.php') ?>" class="btn btn-secondary">Cancel</a>
            <button type="submit" class="btn btn-primary lv-save-btn"><i class="bi bi-check2-circle me-1"></i> Save Lead Changes</button>
        </div>
    </div>
</form>

<!-- Rework Reason Modal -->
<div class="modal fade" id="lvReworkModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title"><i class="bi bi-arrow-counterclockwise text-warning me-2"></i>Send Case to Rework</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <form id="lvReworkForm">
                <div class="modal-body">
                    <label class="form-label small fw-semibold">Rework Reason <span class="text-danger">*</span></label>
                    <textarea id="lvReworkReasonInput" class="form-control" rows="3" placeholder="Explain what needs correction..." required></textarea>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-warning btn-sm">Send to Rework</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Copy to Other Bank Modal -->
<div class="modal fade" id="lvCloneBankModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title"><i class="bi bi-bank2 text-primary me-2"></i>Copy Case to Other Bank</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <form id="lvCloneBankForm">
                <div class="modal-body">
                    <div class="row g-2">
                        <div class="col-md-6">
                            <label class="form-label small fw-semibold">Target Bank Name <span class="text-danger">*</span></label>
                            <input type="text" id="lvCbBankName" class="form-control form-control-sm" list="bankOptions" required>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-semibold">Application No</label>
                            <input type="text" id="lvCbAppNo" class="form-control form-control-sm">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-semibold">Bank RM Name</label>
                            <input type="text" id="lvCbRmName" class="form-control form-control-sm">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-semibold">DSA</label>
                            <input type="text" id="lvCbDsaName" class="form-control form-control-sm" value="<?= htmlspecialchars($lead['dsa_name'] ?? '') ?>">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-semibold">Login Mode</label>
                            <select id="lvCbLoginMode" class="form-select form-select-sm">
                                <option value="">Keep Original</option>
                                <?php foreach ($loginModeOptions as $m): ?>
                                    <option value="<?= htmlspecialchars($m) ?>"><?= htmlspecialchars($m) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-12">
                            <label class="form-label small fw-semibold">Remark</label>
                            <textarea id="lvCbRemarks" class="form-control form-control-sm" rows="2"></textarea>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary btn-sm">Create Bank Row</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Finality Confirmation Modal -->
<div class="modal fade" id="lvFinalityConfirmModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-danger">
            <div class="modal-header bg-danger-subtle text-danger">
                <h5 class="modal-title"><i class="bi bi-shield-exclamation me-2"></i>Confirm Final Status Lock</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <p class="mb-2">You are about to mark this lead as <strong id="lvFcStatusLabel"></strong>.</p>
                <div class="alert alert-warning small mb-0">
                    <i class="bi bi-lock-fill me-1"></i>
                    Once marked <strong>Disbursed</strong> or <strong>Reject</strong>, this lead will be locked and only an <strong>Admin or Super Admin</strong> can change it later.
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-danger btn-sm" id="lvFcProceedBtn">Yes, Lock &amp; Save</button>
            </div>
        </div>
    </div>
</div>

<?php include __DIR__ . '/../../php_scripts/footer.php'; ?>

<script>
(function () {
    var canEdit = <?= $canEdit ? 'true' : 'false' ?>;

    if (!canEdit) {
        document.querySelectorAll('form.lv-form input, form.lv-form select, form.lv-form textarea').forEach(function (el) {
            el.disabled = true;
        });
        var saveBtn = document.querySelector('.lv-save-btn');
        if (saveBtn) saveBtn.style.display = 'none';
    }

    function lvPost(url, data, done) {
        fetch(url, {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body: new URLSearchParams(data).toString()
        })
        .then(function (r) { return r.json(); })
        .then(function (j) {
            if (j.error) { alert(j.message); }
            else if (done) { done(j); }
        })
        .catch(function (e) { alert('Request failed: ' + e.message); });
    }

    // Quick Add note
    var quickNoteBtn = document.getElementById('quickNoteBtn');
    if (quickNoteBtn) {
        quickNoteBtn.addEventListener('click', function (e) {
            e.preventDefault();
            var input = document.getElementById('quickNoteText');
            if (!input || !input.value.trim()) return;
            lvPost('modules/leads/php_scripts/lead_note_add.php', {
                csrf_token: '<?= htmlspecialchars($_SESSION['csrf_token'] ?? '') ?>',
                lead_id: <?= $leadId ?>,
                note: input.value.trim()
            }, function () { location.reload(); });
        });
    }

    // Mark follow-up done
    document.querySelectorAll('.lv-mini-done').forEach(function (btn) {
        btn.addEventListener('click', function () {
            lvPost('modules/leads/php_scripts/lead_followup_done.php', {
                csrf_token: '<?= htmlspecialchars($_SESSION['csrf_token'] ?? '') ?>',
                id: btn.getAttribute('data-id')
            }, function () { location.reload(); });
        });
    });

    // Pull into my tray
    var pullBtn = document.getElementById('pullBtn');
    if (pullBtn) {
        pullBtn.addEventListener('click', function () {
            lvPost('modules/leads/php_scripts/lead_assign.php', {
                csrf_token: '<?= htmlspecialchars($_SESSION['csrf_token'] ?? '') ?>',
                lead_id: <?= $leadId ?>, to_user_id: <?= (int)USER_ID ?>, reason: 'Pulled into my tray'
            }, function () { location.reload(); });
        });
    }

    // Push to Login Queue
    var pushQueueBtn = document.getElementById('lvPushLoginQueueBtn');
    if (pushQueueBtn) {
        pushQueueBtn.addEventListener('click', function () {
            lvPost('modules/leads/php_scripts/lead_queue_action.php', {
                csrf_token: '<?= htmlspecialchars($_SESSION['csrf_token'] ?? '') ?>',
                lead_id: <?= $leadId ?>,
                action: 'push_to_login_queue'
            }, function () { location.reload(); });
        });
    }

    // Push for Login
    var pushLoginBtn = document.getElementById('lvPushForLoginBtn');
    if (pushLoginBtn) {
        pushLoginBtn.addEventListener('click', function () {
            lvPost('modules/leads/php_scripts/lead_queue_action.php', {
                csrf_token: '<?= htmlspecialchars($_SESSION['csrf_token'] ?? '') ?>',
                lead_id: <?= $leadId ?>,
                action: 'back_office_push_login'
            }, function () { location.reload(); });
        });
    }

    // Send to Rework
    var sendReworkBtn = document.getElementById('lvSendReworkBtn');
    if (sendReworkBtn) {
        sendReworkBtn.addEventListener('click', function () {
            bootstrap.Modal.getOrCreateInstance(document.getElementById('lvReworkModal')).show();
        });
    }
    var reworkForm = document.getElementById('lvReworkForm');
    if (reworkForm) {
        reworkForm.addEventListener('submit', function (e) {
            e.preventDefault();
            var reason = (document.getElementById('lvReworkReasonInput').value || '').trim();
            if (!reason) { alert('Rework reason is required.'); return; }
            lvPost('modules/leads/php_scripts/lead_queue_action.php', {
                csrf_token: '<?= htmlspecialchars($_SESSION['csrf_token'] ?? '') ?>',
                lead_id: <?= $leadId ?>,
                action: 'back_office_rework',
                rework_reason: reason
            }, function () { location.reload(); });
        });
    }

    // Clone Bank
    var cloneBtn = document.getElementById('cloneBankBtn');
    if (cloneBtn) {
        cloneBtn.addEventListener('click', function () {
            bootstrap.Modal.getOrCreateInstance(document.getElementById('lvCloneBankModal')).show();
        });
    }
    var cloneForm = document.getElementById('lvCloneBankForm');
    if (cloneForm) {
        cloneForm.addEventListener('submit', function (e) {
            e.preventDefault();
            lvPost('modules/leads/php_scripts/lead_clone_bank.php', {
                csrf_token: '<?= htmlspecialchars($_SESSION['csrf_token'] ?? '') ?>',
                lead_id: <?= $leadId ?>,
                login_bank_name: (document.getElementById('lvCbBankName').value || '').trim(),
                loan_app_no: (document.getElementById('lvCbAppNo').value || '').trim(),
                bank_rm_name: (document.getElementById('lvCbRmName').value || '').trim(),
                dsa_name: (document.getElementById('lvCbDsaName').value || '').trim(),
                login_mode: document.getElementById('lvCbLoginMode').value || '',
                remarks: (document.getElementById('lvCbRemarks').value || '').trim()
            }, function (j) {
                if (j.new_lead_id) location.href = '<?= url("modules/leads/lead_view.php") ?>?id=' + j.new_lead_id;
                else location.reload();
            });
        });
    }

    // Finality Confirmation Warning on Form Submit for Non-Admins
    var canOverrideFinal = <?= $canOverrideFinal ? 'true' : 'false' ?>;
    var mainForm = document.querySelector('form.lv-form');
    var finalityConfirmed = false;
    if (mainForm && !canOverrideFinal) {
        mainForm.addEventListener('submit', function (e) {
            if (finalityConfirmed) return;
            var stageEl = document.getElementById('lvSalesStage');
            var caseEl = document.getElementById('lvCaseStatus');
            var nextStage = stageEl ? stageEl.value.toUpperCase() : '';
            var nextCase = caseEl ? caseEl.value.toUpperCase() : '';
            if (nextCase === 'DISBURSED' || nextCase === 'REJECT' || nextStage === 'REJECT') {
                e.preventDefault();
                var lbl = (nextCase === 'DISBURSED' || nextCase === 'REJECT') ? nextCase : nextStage;
                document.getElementById('lvFcStatusLabel').textContent = lbl;
                bootstrap.Modal.getOrCreateInstance(document.getElementById('lvFinalityConfirmModal')).show();
            }
        });
        var fcProceed = document.getElementById('lvFcProceedBtn');
        if (fcProceed) {
            fcProceed.addEventListener('click', function () {
                finalityConfirmed = true;
                var m = bootstrap.Modal.getInstance(document.getElementById('lvFinalityConfirmModal'));
                if (m) m.hide();
                mainForm.submit();
            });
        }
    }
})();
</script>
