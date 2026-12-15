<?php
require_once __DIR__ . '/../../php_scripts/auth.php';
require_once __DIR__ . '/lead_common.php';
requirePermission('manage_leads');

ensureLeadModuleSchema($link);
mysqli_set_charset($link, 'utf8mb4');
logBackOfficeLeadAccess($link, 'Lead View');

$leadId = isset($_GET['id']) && is_numeric($_GET['id']) ? (int)$_GET['id'] : 0;
$isCreateMode = ($leadId <= 0);

$statusOptions = leadStatusOptions();
$salesStageOptions = leadSalesStageOptions();
$salesStageMeta = leadSalesStageMeta();
$caseStatusOptions = loginCaseStatusOptions();
$caseStatusMeta = loginCaseStatusMeta();
$loginModeOptions = loginModeOptions();
$loanTypeRows = getLeadConfiguredDropdowns($link, 'loan_type', true);
$bankOptions = indianBankOptions();
$colLabels = [];
$requiredRules = [];
$formCustomColumns = [];
if (function_exists('getLeadConfiguredColumns')) {
    foreach (getLeadConfiguredColumns($link) as $cfgCol) {
        $ck = (string)($cfgCol['column_key'] ?? '');
        if ($ck !== '') {
            if (!empty($cfgCol['show_in_form']) && ($cfgCol['is_system'] || $cfgCol['is_visible']) && ($cfgCol['is_required'] || !empty($cfgCol['required_stages']))) {
                $field = $cfgCol['is_system'] ? ($ck === 'tsa' ? 'assigned_to' : $ck) : 'custom_fields[' . $ck . ']';
                $requiredRules[$field] = ['always' => (bool)$cfgCol['is_required'], 'stages' => explode(',', $cfgCol['required_stages'] ?? '')];
            }
            $colLabels[$ck] = (string)($cfgCol['display_label'] ?? $ck);
        }
    }
    $formCustomColumns = getLeadConfiguredColumns($link, ['is_active' => 1, 'is_system' => 0, 'show_in_form' => 1]);
}
$lbl = static fn (string $key, string $default): string => htmlspecialchars($colLabels[$key] ?? $default, ENT_QUOTES, 'UTF-8');
$TBL_USERS = getLeadAssignableTBL_USERS($link, $isCreateMode);
$canEditAssignment = canEditLeadAssignment($isCreateMode);
if (!$canEditAssignment && function_exists('isOfficer') && isOfficer() && function_exists('connectorUserOptions') && connectorUserOptions($link, (int)USER_ID, (string)USER_ROLE) !== []) {
    $canEditAssignment = true;
}
$canEditConnectorStage = $isCreateMode && function_exists('isConnector') && isConnector();
$canMoveStage = canMoveLeadStage() || $canEditConnectorStage;
$canOverrideFinal = canChangeFinalLeadStatus();
$canEditBankFields = canEditBankLoginFields();
$canBackOfficeQueue = isSuperAdmin() || isAdmin() || isManager() || can('back_office_queue');

$createError = '';
$createErrorHtml = '';

if ($isCreateMode) {
    $lead = [
        'lead_id' => 0,
        'cust_id' => 0,
        'assigned_to' => (int)USER_ID,
        'team_id' => 0,
        'customer_name' => '',
        'mobile' => '',
        'company_name' => '',
        'other_info' => '',
        'other_info_2' => '',
        'login_date' => '',
        'net_salary' => '',
        'salary_account' => '',
        'bank_name' => '',
        'loan_amount' => '',
        'loan_tenure' => '',
        'promo_code' => '',
        'login_bank_name' => '',
        'lead_stage_new' => 'NEW',
        'login_case_status' => '',
        'lead_status_new' => 'LEAD',
        'login_mode' => '',
        'loan_type' => '',
        'loan_app_no' => '',
        'login_location' => '',
        'bank_rm_name' => '',
        'bt_details' => '',
        'remarks' => '',
        'dsa_name' => '',
        'next_followup_at' => '',
        'login_status' => '',
        'is_locked_final' => 0,
        'rework_flag' => 0,
        'rework_count' => 0,
        'rework_reason' => '',
        'assigned_name' => '',
        'team_name' => '',
        'updated_at' => null,
    ];

    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && ($_POST['action'] ?? '') === 'create_lead') {
        $_POST['promo_code'] = leadSubmittedPromoCode($_POST);
        foreach ($lead as $k => $v) {
            if (isset($_POST[$k]) && is_scalar($_POST[$k])) {
                $lead[$k] = trim((string)$_POST[$k]);
            }
        }
        $lead['assigned_to'] = (int)($lead['assigned_to'] ?? USER_ID);

        if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
            $createError = 'Invalid session token.';
        } else {
            $postPayload = $_POST;
            if (!$canEditAssignment) {
                $postPayload['assigned_to'] = (int)USER_ID;
            } elseif (!canAssignLeadToUserId($link, (int)($postPayload['assigned_to'] ?? 0), true)) {
                $createError = 'You do not have permission to assign this lead to the selected employee.';
            }

            if ($createError === '') {
                $actorRole = defined('USER_ROLE') ? (string)USER_ROLE : 'Officer';
                $createRes = createLeadFromPayload($link, $postPayload, (int)USER_ID, $actorRole);
                if (!empty($createRes['ok']) && !empty($createRes['lead_id'])) {
                    $_SESSION['success_message'] = 'Lead created successfully.';
                    $_SESSION['flash_class'] = 'success';
                    header('Location: ' . url('modules/leads/lead_editor.php?id=' . (int)$createRes['lead_id']));
                    exit;
                }
                if (!empty($createRes['existing_lead_id'])) {
                    $existingId = (int)$createRes['existing_lead_id'];
                    $createErrorHtml = htmlspecialchars((string)($createRes['message'] ?? 'Lead already exists.'), ENT_QUOTES, 'UTF-8')
                        . ' <a href="' . htmlspecialchars(url('modules/leads/lead_editor.php?id=' . $existingId), ENT_QUOTES, 'UTF-8') . '" class="alert-link">Open existing lead #' . $existingId . '</a>';
                } else {
                    $createError = (string)($createRes['message'] ?? 'Failed to create lead.');
                }
            }
        }
    }

    $canEdit = true;
    $canDeleteLead = false;
    $canPull = false;
    $isLockedFinal = false;
    $canEditFields = true;
    $currentSalesStage = strtoupper(trim((string)($lead['lead_stage_new'] ?? 'NEW')));
    $currentCaseStatus = strtoupper(trim((string)($lead['login_case_status'] ?? '')));
    $notes = [];
    $followups = [];
    $callLogs = [];
    $auditLogs = [];
    $assignmentLogs = [];
    $stageTimeline = [];
    $lineageLeadIds = [];
    $leadCustomFields = is_array($_POST['custom_fields'] ?? null) ? $_POST['custom_fields'] : [];
} else {
    $accessCondition = getOperationalLeadAccessCondition($link, 'l');
    $accessWhere = $accessCondition ? (' AND ' . $accessCondition) : '';

    $leadSql = "
        SELECT
            l.*,
            COALESCE(NULLIF(m.MAINDATABASE_NAME, ''), NULLIF(l.NAME, ''), CONCAT('Lead #', l.lead_id)) AS customer_name,
            COALESCE(NULLIF(m.MAINDATABASE_MOBILE, ''), NULLIF(l.MOBILE, ''), 'N/A') AS mobile,
            COALESCE(NULLIF(m.MAINDATABASE_COMPANY, ''), NULLIF(l.COMPANY_NAME, ''), '') AS company_name,
            m.MAINDATABASE_OTHER_INFO AS other_info,
            u.NAME AS assigned_name,
            COALESCE(NULLIF(t.NAME, ''), NULLIF(t.TEAM_NAME, ''), '') AS team_name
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
        http_response_code(404);
        echo 'Lead not found or access denied.';
        exit;
    }

    $currentAssigneeId = (int)($lead['assigned_to'] ?? 0);
    $assigneeKnown = false;
    foreach ($TBL_USERS as $assignableUser) {
        if ((int)$assignableUser['ID'] === $currentAssigneeId) {
            $assigneeKnown = true;
            break;
        }
    }
    if ($currentAssigneeId > 0 && !$assigneeKnown) {
        $assigneeStmt = mysqli_prepare($link, 'SELECT ID, NAME, LOGIN_ID, ROLE, TEAM_ID FROM ' . tn('TBL_USERS') . ' WHERE ID = ? LIMIT 1');
        if ($assigneeStmt) {
            mysqli_stmt_bind_param($assigneeStmt, 'i', $currentAssigneeId);
            mysqli_stmt_execute($assigneeStmt);
            $assigneeRow = mysqli_stmt_get_result($assigneeStmt)->fetch_assoc();
            mysqli_stmt_close($assigneeStmt);
            if ($assigneeRow) {
                $TBL_USERS[] = $assigneeRow;
            }
        }
    }

    $canEdit = canEditLead($lead);
    $canDeleteLead = canDeleteLeadsByRole() && canViewLead($link, $lead);
    $canPull = canPullToTray($lead);
    $isLockedFinal = isLeadLockedFinal($lead);
    $canOverrideFinal = canChangeFinalLeadStatus(null, $lead);
    $canEditConnectorStage = function_exists('canModifyConnectorLead')
        && (int)($lead['connector_user_id'] ?? 0) > 0
        && canModifyConnectorLead($link, $lead, (int)USER_ID, (string)USER_ROLE);
    if ($canEditConnectorStage) {
        $canMoveStage = true;
        $canOverrideFinal = true;
        $canEdit = true;
    }
    $canEditFields = $canEdit && (canEditLeadFields($lead) || $canEditConnectorStage);
    $currentSalesStage = strtoupper(trim((string)($lead['lead_stage_new'] ?? 'NEW')));
    $currentCaseStatus = strtoupper(trim((string)($lead['login_case_status'] ?? '')));

    $lineageLeadIds = [$leadId];
    $parentWalkId = (int)($lead['parent_lead_id'] ?? 0);
    $parentStageDatesList = [];
    for ($hop = 0; $hop < 5 && $parentWalkId > 0 && !in_array($parentWalkId, $lineageLeadIds, true); $hop++) {
        $lineageLeadIds[] = $parentWalkId;
        $pStmt = mysqli_prepare($link, "SELECT lead_id, parent_lead_id, stage_dates FROM " . tn('TBL_LEADS') . " WHERE lead_id = ? LIMIT 1");
        if (!$pStmt) {
            break;
        }
        mysqli_stmt_bind_param($pStmt, 'i', $parentWalkId);
        mysqli_stmt_execute($pStmt);
        $pRow = mysqli_stmt_get_result($pStmt)->fetch_assoc();
        mysqli_stmt_close($pStmt);
        if (!$pRow) {
            break;
        }
        if (!empty($pRow['stage_dates'])) {
            $parentStageDatesList[(int)$pRow['lead_id']] = decodeLeadStageDates($pRow['stage_dates']);
        }
        $parentWalkId = (int)($pRow['parent_lead_id'] ?? 0);
    }
    $cStmt = mysqli_prepare($link, "SELECT lead_id FROM " . tn('TBL_LEADS') . " WHERE parent_lead_id = ?");
    if ($cStmt) {
        mysqli_stmt_bind_param($cStmt, 'i', $leadId);
        mysqli_stmt_execute($cStmt);
        $cRes = mysqli_stmt_get_result($cStmt);
        while ($cRes && ($cRow = mysqli_fetch_assoc($cRes))) {
            $cid = (int)$cRow['lead_id'];
            if ($cid > 0 && !in_array($cid, $lineageLeadIds, true)) {
                $lineageLeadIds[] = $cid;
            }
        }
        mysqli_stmt_close($cStmt);
    }
    $lineageSql = implode(',', array_map('intval', $lineageLeadIds));

    $notes = [];
    $ns = mysqli_query($link, "SELECT n.*, u.NAME AS author FROM " . tn('TBL_LEAD_NOTES') . " n LEFT JOIN " . tn('TBL_USERS') . " u ON u.ID = n.user_id WHERE n.lead_id IN ({$lineageSql}) ORDER BY n.created_at ASC, n.id ASC");
    if ($ns) {
        while ($row = mysqli_fetch_assoc($ns)) $notes[] = $row;
    }

    $followups = [];
    $leadCustId = (int)($lead['cust_id'] ?? 0);
    $fuWhere = "f.lead_id IN ({$lineageSql})";
    if ($leadCustId > 0) {
        $fuWhere .= " OR ((f.lead_id IS NULL OR f.lead_id = 0) AND f.client_contact_id = {$leadCustId})";
    }
    $fs = mysqli_query($link, "SELECT f.*, u.NAME AS owner_name, cu.NAME AS completed_by_name FROM " . tn('TBL_LEAD_FOLLOWUPS') . " f LEFT JOIN " . tn('TBL_USERS') . " u ON u.ID = f.user_id LEFT JOIN " . tn('TBL_USERS') . " cu ON cu.ID = f.completed_by WHERE {$fuWhere} ORDER BY f.followup_at ASC, f.id ASC");
    if ($fs) {
        while ($row = mysqli_fetch_assoc($fs)) $followups[] = $row;
    }

    $callLogs = [];
    $callConditions = ["cl.lead_id IN ({$lineageSql})"];
    if ($leadCustId > 0) {
        $callConditions[] = "cl.client_contact_id = {$leadCustId}";
        $callConditions[] = "(cl.record_id = {$leadCustId} AND cl.source = 'MAIN')";
    }
    $rawLeadMob = trim((string)($lead['mobile'] ?? ''));
    if ($rawLeadMob !== '' && $rawLeadMob !== 'N/A') {
        $digits = preg_replace('/\D+/', '', $rawLeadMob);
        $last10 = strlen($digits) >= 10 ? substr($digits, -10) : $digits;
        $mobVariants = array_values(array_unique(array_filter([$rawLeadMob, $digits, $last10, $last10 !== '' ? '+91' . $last10 : '', $last10 !== '' ? '91' . $last10 : ''])));
        if (!empty($mobVariants)) {
            $mobPh = implode(',', array_fill(0, count($mobVariants), '?'));
            $mobTypes = str_repeat('s', count($mobVariants));
            $mainMatchIds = [];
            $mMobStmt = mysqli_prepare($link, "SELECT ID FROM " . tn('TBL_MAIN') . " WHERE MAINDATABASE_MOBILE IN ({$mobPh})");
            if ($mMobStmt) {
                mysqli_stmt_bind_param($mMobStmt, $mobTypes, ...$mobVariants);
                mysqli_stmt_execute($mMobStmt);
                $mRes = mysqli_stmt_get_result($mMobStmt);
                while ($mRes && ($mr = mysqli_fetch_assoc($mRes))) $mainMatchIds[] = (int)$mr['ID'];
                mysqli_stmt_close($mMobStmt);
            }
            if (!empty($mainMatchIds)) {
                $mIdsSql = implode(',', array_map('intval', $mainMatchIds));
                $callConditions[] = "(cl.record_id IN ({$mIdsSql}) AND cl.source = 'MAIN')";
                $callConditions[] = "(cl.client_contact_id IN ({$mIdsSql}))";
            }
            $tempMatchIds = [];
            $tMobStmt = mysqli_prepare($link, "SELECT ID FROM " . tn('TBL_TEMP') . " WHERE CUST_MOBILE IN ({$mobPh})");
            if ($tMobStmt) {
                mysqli_stmt_bind_param($tMobStmt, $mobTypes, ...$mobVariants);
                mysqli_stmt_execute($tMobStmt);
                $tRes = mysqli_stmt_get_result($tMobStmt);
                while ($tRes && ($tr = mysqli_fetch_assoc($tRes))) $tempMatchIds[] = (int)$tr['ID'];
                mysqli_stmt_close($tMobStmt);
            }
            if (!empty($tempMatchIds)) {
                $tIdsSql = implode(',', array_map('intval', $tempMatchIds));
                $callConditions[] = "(cl.record_id IN ({$tIdsSql}) AND cl.source = 'TEMP')";
            }
        }
    }
    $callWhere = implode(' OR ', $callConditions);
    $cls = mysqli_query($link, "
        SELECT cl.*, u.NAME as officer_name
        FROM " . tn('TBL_CALL_LOGS') . " cl
        LEFT JOIN " . tn('TBL_USERS') . " u ON cl.user_id = u.ID
        WHERE {$callWhere}
        ORDER BY COALESCE(cl.call_time, cl.created_at) DESC
    ");
    if ($cls) {
        while ($row = mysqli_fetch_assoc($cls)) $callLogs[] = $row;
    }

    $assignmentLogs = [];
    $asgRes = mysqli_query($link, "
        SELECT la.*, fu.NAME AS from_user_name, tu.NAME AS to_user_name,
               COALESCE(NULLIF(ft.NAME, ''), NULLIF(ft.TEAM_NAME, ''), '') AS from_team_name,
               COALESCE(NULLIF(tt.NAME, ''), NULLIF(tt.TEAM_NAME, ''), '') AS to_team_name
        FROM " . tn('TBL_LEAD_ASSIGNMENTS') . " la
        LEFT JOIN " . tn('TBL_USERS') . " fu ON fu.ID = la.from_user_id
        LEFT JOIN " . tn('TBL_USERS') . " tu ON tu.ID = la.to_user_id
        LEFT JOIN " . tn('TBL_TEAMS') . " ft ON ft.ID = la.from_team_id
        LEFT JOIN " . tn('TBL_TEAMS') . " tt ON tt.ID = la.to_team_id
        WHERE la.lead_id IN ({$lineageSql})
        ORDER BY la.created_at DESC, la.id DESC
    ");
    if ($asgRes) {
        while ($row = mysqli_fetch_assoc($asgRes)) $assignmentLogs[] = $row;
    }

    $auditLogs = [];
    $tblLeadsName = mysqli_real_escape_string($link, tn('TBL_LEADS'));
    $idConds = [];
    foreach ($lineageLeadIds as $lidItem) {
        $lidInt = (int)$lidItem;
        $idConds[] = "FIND_IN_SET('{$lidInt}', REPLACE(COALESCE(al.AFFECTED_IDS, ''), ' ', '')) > 0";
    }
    $idCondSql = implode(' OR ', $idConds);
    $alRes = mysqli_query($link, "
        SELECT al.*, COALESCE(NULLIF(al.actor_name, ''), u.NAME, 'System') AS actor_display
        FROM " . tn('TBL_ACTIVITY_LOG') . " al
        LEFT JOIN " . tn('TBL_USERS') . " u ON u.ID = al.USER_ID
        WHERE al.TARGET_TABLE IN ('{$tblLeadsName}', 'leads_table', 'TBL_LEADS')
          AND ({$idCondSql})
        ORDER BY al.LOG_TIME DESC, al.LOG_ID DESC
        LIMIT 50
    ");
    if ($alRes) {
        while ($row = mysqli_fetch_assoc($alRes)) $auditLogs[] = $row;
    }

    $stageTimeline = [];
    $allStageMeta = array_merge(leadSalesStageMeta(), loginCaseStatusMeta());
    $stageUserIds = [];
    $collectStageEntries = static function (array $decodedMap, int $srcLeadId) use (&$stageTimeline, &$stageUserIds, $allStageMeta): void {
        foreach ($decodedMap as $stKey => $entries) {
            if (!is_array($entries)) continue;
            $label = (string)($allStageMeta[$stKey]['label'] ?? $stKey);
            foreach ($entries as $entry) {
                $at = (string)($entry['at'] ?? '');
                $ts = strtotime($at);
                if ($ts === false) continue;
                $byId = (int)($entry['by'] ?? 0);
                if ($byId > 0) $stageUserIds[$byId] = true;
                $stageTimeline[] = [
                    'stage_key' => $stKey,
                    'stage_label' => $label,
                    'at' => $at,
                    'ts' => $ts,
                    'by' => $byId,
                    'source_lead_id' => $srcLeadId,
                ];
            }
        }
    };
    $collectStageEntries(decodeLeadStageDates($lead['stage_dates'] ?? null), $leadId);
    foreach ($parentStageDatesList as $pLid => $pDecoded) {
        $collectStageEntries($pDecoded, (int)$pLid);
    }
    if (!empty($stageUserIds)) {
        $uIdsSql = implode(',', array_map('intval', array_keys($stageUserIds)));
        $uNameMap = [];
        $suRes = mysqli_query($link, "SELECT ID, NAME FROM " . tn('TBL_USERS') . " WHERE ID IN ({$uIdsSql})");
        if ($suRes) {
            while ($ur = mysqli_fetch_assoc($suRes)) {
                $uNameMap[(int)$ur['ID']] = (string)$ur['NAME'];
            }
        }
        foreach ($stageTimeline as &$stItem) {
            $stItem['by_name'] = $uNameMap[$stItem['by']] ?? ($stItem['by'] > 0 ? 'User #' . $stItem['by'] : 'System');
        }
        unset($stItem);
    }
    usort($stageTimeline, static fn(array $a, array $b): int => $b['ts'] <=> $a['ts']);
}

$flashMessage = $_SESSION['success_message'] ?? '';
$flashClass = $_SESSION['flash_class'] ?? 'success';
unset($_SESSION['success_message'], $_SESSION['flash_class']);

$isSalesContext = (($_GET['mode'] ?? '') === 'sales');
$isLoginContext = (($_GET['mode'] ?? '') === 'login') || (!$isSalesContext && !$isCreateMode && $currentCaseStatus !== '');
if ($isSalesContext) {
    $salesMetaForStepper = leadSalesStageMeta();
    $salesStepKeys = ['NEW', 'FOLLOWUP', 'DOC_PICKUP'];
    if (!$isCreateMode && in_array($currentSalesStage, ['REWORK', 'REJECT'], true)) {
        $salesStepKeys[] = $currentSalesStage;
    }
    $workflowSteps = [];
    $workflowStepStageKeys = [];
    foreach ($salesStepKeys as $sk) {
        $sm = $salesMetaForStepper[$sk] ?? [];
        $workflowSteps[] = [
            'key' => $sk,
            'label' => (string)($sm['label'] ?? $sk),
            'icon' => (string)($sm['icon'] ?? 'bi-circle'),
        ];
        $workflowStepStageKeys[$sk] = [$sk];
    }
    $currentStatus = (string)($lead['lead_status_new'] ?? 'LEAD');
    $stepKeys = array_column($workflowSteps, 'key');
    $currentStepIndex = array_search($currentSalesStage ?: 'NEW', $stepKeys, true);
    if ($currentStepIndex === false) {
        $currentStepIndex = 0;
    }
} elseif ($isLoginContext) {
    $loginMetaForStepper = loginCaseStatusMeta();
    $workflowSteps = [];
    $workflowStepStageKeys = [];
    foreach (loginCaseStatusOptions() as $lk) {
        $lm = $loginMetaForStepper[$lk] ?? [];
        $workflowSteps[] = [
            'key' => $lk,
            'label' => (string)($lm['label'] ?? $lk),
            'icon' => (string)($lm['icon'] ?? 'bi-circle'),
        ];
        $workflowStepStageKeys[$lk] = [$lk];
    }
    $currentStatus = (string)($lead['lead_status_new'] ?? 'LEAD');
    $stepKeys = array_column($workflowSteps, 'key');
    $currentStepIndex = array_search($currentCaseStatus ?: 'LOGIN_QUEUE', $stepKeys, true);
    if ($currentStepIndex === false) {
        $currentStepIndex = 0;
    }
} else {
    $workflowSteps = leadJourneySteps();
    $currentStatus = (string)($lead['lead_status_new'] ?? 'LEAD');
    $stepKeys = array_column($workflowSteps, 'key');
    $currentStepIndex = array_search($currentStatus, $stepKeys, true);
    if ($currentStepIndex === false) {
        $currentStepIndex = 0;
    }
    $workflowStepStageKeys = [
        'LEAD' => ['NEW'],
        'FOLLOWUP' => ['FOLLOWUP'],
        'INTERNAL_UNDERWRITING' => ['DOC_PICKUP', 'LOGIN_QUEUE'],
        'LOGIN' => ['LOGIN'],
        'BANK_UNDERWRITING' => ['BANK_UNDERWRITING'],
        'SANCTIONED' => ['SANCTIONED'],
        'DISBURSED' => ['DISBURSED'],
    ];
}
$daysInStage = !empty($lead['updated_at']) ? max(0, (int)((time() - strtotime($lead['updated_at'])) / 86400)) : 0;
$leadStageDates = (!$isCreateMode && isset($lead['stage_dates'])) ? decodeLeadStageDates((string)$lead['stage_dates']) : [];
?>
<?php
$pageTitle = $isCreateMode
    ? 'Add New Lead - CallNow CRM'
    : ('Lead #' . $leadId . ' - ' . htmlspecialchars($lead['customer_name'] ?? 'Lead #' . $leadId, ENT_QUOTES, 'UTF-8'));
$embeddedLeadEditor = true;
include __DIR__ . '/../../php_scripts/header.php';
?>
<link rel="stylesheet" href="<?= url('assets/css/leads-natural.css') ?>?v=<?= file_exists(__DIR__ . '/../../assets/css/leads-natural.css') ? filemtime(__DIR__ . '/../../assets/css/leads-natural.css') : '1' ?>">

<datalist id="bankOptions">
    <?php foreach ($bankOptions as $bank): ?>
        <option value="<?= htmlspecialchars($bank) ?>">
    <?php endforeach; ?>
</datalist>

<style>
.app-main { margin: 0 !important; width: 100%; }
.app-content { padding: 1rem !important; }
.lv-form .form-label:has(+ [required])::after { content: " *"; color: var(--bs-danger); }
.lv-summary { background: var(--bs-body-bg); border: 1px solid var(--bs-border-color); border-radius: .75rem; }
.lv-summary[open] > summary { margin-bottom: .65rem; border-bottom: 1px solid var(--bs-border-color); }
.lv-page .lv-section-nav { position: static; flex-wrap: wrap; }
.lv-page .lv-section-pill[aria-current="step"] { background: #233e63; color: white; }
.lv-form > .row > .col-lg-6 { display: contents; }
.lv-form .lv-section-card { width: 100%; border-color: var(--bs-border-color); border-radius: .75rem; }
.lv-form .lv-section-card[hidden] { display: none !important; }
.lv-form .lv-section-card > .card-header { background: var(--bs-tertiary-bg); font-weight: 600; }
@media (max-width: 575px) { .app-content { padding: .5rem !important; } .lv-sticky-actions > span { display: none; } .lv-sticky-actions > div { flex-wrap: wrap; } }
.lv-page .lv-sticky-actions { position: sticky; bottom: 0; margin: 0; }
</style>
<div class="lv-page">

<?php if ($createError !== ''): ?>
    <div class="alert alert-danger alert-dismissible fade show mb-3" role="alert">
        <?= htmlspecialchars($createError, ENT_QUOTES, 'UTF-8') ?>
        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
    </div>
<?php elseif ($createErrorHtml !== ''): ?>
    <div class="alert alert-danger alert-dismissible fade show mb-3" role="alert">
        <?= $createErrorHtml ?>
        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
    </div>
<?php endif; ?>

<?php if (!$isCreateMode && ($isLockedFinal && !$canOverrideFinal)): ?>
    <div class="alert alert-dark d-flex align-items-center gap-2 mb-3" role="alert">
        <i class="bi bi-lock-fill fs-5"></i>
        <div>
            <strong>Locked:</strong> This lead is finalized and locked. Your role cannot edit this stage.
        </div>
    </div>
<?php endif; ?>

<?php if (!$isCreateMode && ((int)($lead['rework_flag'] ?? 0) === 1 || $currentCaseStatus === 'REWORK')): ?>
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

<?php if (!$isCreateMode): ?>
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
            <?php if (isRejectedLead($lead) || ($canBackOfficeQueue && in_array($currentCaseStatus, ['LOGIN_QUEUE', 'LOGIN', 'HOLD', 'PENDING', 'BANK_UNDERWRITING', 'SANCTIONED'], true))): ?>
                <button type="button" class="btn btn-sm btn-warning" id="lvSendReworkBtn"><i class="bi bi-arrow-counterclockwise me-1"></i> Send to Rework</button>
            <?php endif; ?>
        <?php endif; ?>
        <?php if ($canEdit): ?>
            <button type="button" class="btn btn-sm btn-outline-primary" id="cloneBankBtn"><i class="bi bi-bank2 me-1"></i> Copy to Other Bank</button>
        <?php endif; ?>
        <?php if (!empty($canDeleteLead)): ?>
            <button type="button" class="btn btn-sm btn-outline-danger" id="lvDeleteLeadBtn"><i class="bi bi-trash me-1"></i> Delete lead</button>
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

<details class="lv-summary mb-3">
    <summary class="px-3 py-2 fw-semibold">Lead overview <span class="badge bg-secondary-subtle text-secondary ms-1"><?= htmlspecialchars($caseStatusMeta[$currentCaseStatus]['label'] ?? $salesStageMeta[$currentSalesStage]['label'] ?? $currentStatus, ENT_QUOTES, 'UTF-8') ?></span></summary>
<div class="card mb-3 lv-stepper-card">
    <div class="card-body">
        <div class="lv-stepper-wrap gap-2">
            <?php foreach ($workflowSteps as $stepIndex => $step): ?>
                <?php
                $isDone = $stepIndex < $currentStepIndex;
                $isActive = $stepIndex === $currentStepIndex;
                $stepState = $isDone ? 'is-done' : ($isActive ? 'is-active' : 'is-pending');
                ?>
                <div class="d-flex align-items-center gap-2 p-2 lv-step-item <?= $stepState ?>">
                    <span class="lv-step-icon">
                        <i class="bi <?= $isDone ? 'bi-check-lg' : htmlspecialchars($step['icon']) ?>"></i>
                    </span>
                    <div class="min-w-0">
                        <div class="fw-semibold text-truncate <?= $isActive ? 'text-primary' : 'text-dark' ?>" style="font-size:0.75rem;"><?= htmlspecialchars($step['label']) ?></div>
                        <div class="text-muted" style="font-size:0.625rem;"><?= $isDone ? 'Completed' : ($isActive ? 'Current stage' : 'Pending') ?></div>
                        <?php
                        $stepDateList = [];
                        foreach ($workflowStepStageKeys[$step['key']] ?? [$step['key']] as $mappedStageKey) {
                            foreach ($leadStageDates[$mappedStageKey] ?? [] as $entry) {
                                $ts = strtotime((string)($entry['at'] ?? ''));
                                if ($ts !== false) {
                                    $stepDateList[] = ['ts' => $ts, 'label' => date('d-m-Y h:i A', $ts)];
                                }
                            }
                        }
                        usort($stepDateList, static fn(array $a, array $b): int => $a['ts'] <=> $b['ts']);
                        if (!empty($stepDateList)):
                        ?>
                            <div class="mt-1 d-flex flex-column" style="gap:1px;">
                                <?php foreach ($stepDateList as $dl): ?>
                                    <div class="text-muted" style="font-size:0.58rem; line-height:1.25;"><?= htmlspecialchars($dl['label'], ENT_QUOTES, 'UTF-8') ?></div>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    </div>
</div>

<div class="lv-quick-facts mb-3">
    <div class="lv-quick-fact tone-phone">
        <div class="lv-qf-label"><i class="bi bi-telephone me-1"></i>Mobile</div>
        <div class="lv-qf-value">
            <?php $lvCanView = canViewFullPhone(); $lvMobile = $lead['mobile'] ?? ''; ?>
            <?php if ($lvCanView || empty($lvMobile)): ?>
                <?php if (!empty($lvMobile)): ?>
                    <a href="tel:<?= htmlspecialchars($lvMobile) ?>" class="text-decoration-none text-dark"><?= htmlspecialchars($lvMobile) ?></a>
                <?php else: ?>
                    <span class="text-muted">—</span>
                <?php endif; ?>
            <?php else: ?>
                <span class="phone-masked d-inline-block font-monospace" style="cursor:pointer;" data-record-id="<?= (int)($lead['lead_id'] ?? 0) ?>" data-source="LEADS" data-table="<?= tn('TBL_LEADS') ?>" title="Click to reveal number"><?= mask_phone($lvMobile) ?></span>
                <button type="button" class="btn btn-sm btn-outline-secondary phone-reveal-btn py-0 px-1 ms-1" data-record-id="<?= (int)($lead['lead_id'] ?? 0) ?>" data-source="LEADS" data-table="<?= tn('TBL_LEADS') ?>" title="Reveal number"><i class="bi bi-eye"></i></button>
            <?php endif; ?>
        </div>
    </div>
    <div class="lv-quick-fact tone-company">
        <div class="lv-qf-label"><i class="bi bi-building me-1"></i>Company</div>
        <div class="lv-qf-value"><?= htmlspecialchars($lead['company_name'] ?: '—') ?></div>
    </div>
    <div class="lv-quick-fact tone-loan">
        <div class="lv-qf-label"><i class="bi bi-tag me-1"></i>Loan type</div>
        <div class="lv-qf-value"><?= htmlspecialchars($lead['loan_type'] ?: '—') ?></div>
    </div>
    <div class="lv-quick-fact tone-amount">
        <div class="lv-qf-label"><i class="bi bi-currency-rupee me-1"></i>Amount</div>
        <div class="lv-qf-value"><?= htmlspecialchars($lead['loan_amount'] ?: '—') ?></div>
    </div>
    <div class="lv-quick-fact tone-followup">
        <div class="lv-qf-label"><i class="bi bi-calendar-event me-1"></i>Follow-up</div>
        <div class="lv-qf-value"><?= $lead['next_followup_at'] ? htmlspecialchars(date('d M Y', strtotime($lead['next_followup_at']))) : 'Not scheduled' ?></div>
    </div>
    <div class="lv-quick-fact tone-app">
        <div class="lv-qf-label"><i class="bi bi-hash me-1"></i>App no.</div>
        <div class="lv-qf-value"><?= htmlspecialchars($lead['loan_app_no'] ?: '—') ?></div>
    </div>
</div>

</details>

<nav class="lv-section-nav mb-3" aria-label="Jump to section">
    <a class="lv-section-pill" href="#lvSectionStage"><i class="bi bi-arrow-repeat"></i> Stage</a>
    <a class="lv-section-pill" href="#lvSectionCustomer"><i class="bi bi-person"></i> Customer</a>
    <a class="lv-section-pill" href="#lvSectionBank"><i class="bi bi-bank"></i> Bank &amp; loan</a>
    <a class="lv-section-pill" href="#lvSectionNotes"><i class="bi bi-sticky"></i> Notes</a>
    <?php if (!empty($formCustomColumns)): ?>
        <a class="lv-section-pill" href="#lvSectionCustom"><i class="bi bi-sliders"></i> Custom</a>
    <?php endif; ?>
    <a class="lv-section-pill" href="#lvSectionActivity"><i class="bi bi-chat-left-text"></i> Activity</a>
</nav>
<?php else: ?>
<nav class="lv-section-nav mb-3" aria-label="Jump to section">
    <a class="lv-section-pill" href="#lvSectionStage"><i class="bi bi-arrow-repeat"></i> Stage</a>
    <a class="lv-section-pill" href="#lvSectionCustomer"><i class="bi bi-person"></i> Customer</a>
    <a class="lv-section-pill" href="#lvSectionBank"><i class="bi bi-bank"></i> Bank &amp; loan</a>
    <a class="lv-section-pill" href="#lvSectionNotes"><i class="bi bi-sticky"></i> Notes</a>
    <?php if (!empty($formCustomColumns)): ?>
        <a class="lv-section-pill" href="#lvSectionCustom"><i class="bi bi-sliders"></i> Custom</a>
    <?php endif; ?>
</nav>
<?php endif; ?>

<!-- Main Add/Edit Form -->
<form method="POST" action="<?= $isCreateMode ? url('modules/leads/lead_editor.php') : url('modules/leads/lead_update.php') ?>" class="lv-form lv-form-compact" id="lvMainForm">
    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'] ?? '') ?>">
    <?php if ($isSalesContext): ?>
        <input type="hidden" name="mode" value="sales">
    <?php elseif ($isLoginContext): ?>
        <input type="hidden" name="mode" value="login">
    <?php endif; ?>
    <?php if (!$isCreateMode): ?>
        <input type="hidden" name="lead_id" value="<?= $leadId ?>">
        <input type="hidden" name="action" value="save_lead">
    <?php else: ?>
        <input type="hidden" name="action" value="create_lead">
    <?php endif; ?>

    <div class="row g-2">
        <!-- Col 1: Customer & Follow-up Details -->
        <div class="col-lg-6">
            <!-- Stage & Assignment -->
            <div class="card mb-3 lv-section-card lv-section-stage" id="lvSectionStage">
                <div class="card-header">
                    <span><i class="bi bi-arrow-repeat text-primary me-2"></i>Stage &amp; ownership</span>
                    <span class="badge <?= leadStatusBadgeClass($currentStatus) ?>"><?= htmlspecialchars($currentStatus) ?></span>
                </div>
                <div class="card-body p-3">
                    <div class="row g-2">
                        <?php
                        $statusDisabled = ($isLockedFinal && !$canOverrideFinal) || ($isCreateMode && !$canMoveStage);
                        $caseStatusDisabled = ($isLockedFinal && !$canOverrideFinal) || (!$canEditBankFields && !$canEditConnectorStage);
                        $bankBadge = !$canEditBankFields ? '<span class="badge bg-light text-secondary border ms-1" style="font-size:0.65rem;">Back Office / TL+</span>' : '';
                        ?>
                        <?php if ($isLoginContext): ?>
                            <input type="hidden" name="lead_stage_new" value="<?= htmlspecialchars($currentSalesStage) ?>">
                        <?php else: ?>
                        <div class="col-sm-6">
                            <label class="form-label">Sales Stage</label>
                            <select name="lead_stage_new" id="lvSalesStage" class="form-select" <?= $statusDisabled ? 'disabled' : '' ?>>
                                <?php foreach ($salesStageOptions as $sg): ?>
                                    <option value="<?= htmlspecialchars($sg, ENT_QUOTES, 'UTF-8') ?>" <?= $currentSalesStage === $sg ? 'selected' : '' ?>><?= htmlspecialchars($salesStageMeta[$sg]['label'] ?? $sg, ENT_QUOTES, 'UTF-8') ?></option>
                                <?php endforeach; ?>
                            </select>
                            <?php if ($statusDisabled): ?>
                                <input type="hidden" name="lead_stage_new" value="<?= htmlspecialchars($currentSalesStage) ?>">
                            <?php endif; ?>
                        </div>
                        <?php endif; ?>
                        <?php if ($isSalesContext): ?>
                            <input type="hidden" name="login_case_status" value="<?= htmlspecialchars($currentCaseStatus) ?>">
                        <?php else: ?>
                        <div class="col-sm-6">
                            <label class="form-label">Login / Case Status <?= $bankBadge ?></label>
                            <select name="login_case_status" id="lvCaseStatus" class="form-select" <?= $caseStatusDisabled ? 'disabled' : '' ?>>
                                <option value="">— (Sales Only)</option>
                                <?php foreach ($caseStatusOptions as $st): ?>
                                    <option value="<?= htmlspecialchars($st) ?>" <?= $currentCaseStatus === $st ? 'selected' : '' ?>><?= htmlspecialchars($caseStatusMeta[$st]['label'] ?? $st) ?></option>
                                <?php endforeach; ?>
                            </select>
                            <?php if ($caseStatusDisabled): ?>
                                <input type="hidden" name="login_case_status" value="<?= htmlspecialchars($currentCaseStatus) ?>">
                                <?php if ($isLockedFinal && !$canOverrideFinal): ?>
                                    <small class="text-muted d-block mt-1" style="font-size:0.75rem;"><i class="bi bi-lock-fill me-1"></i>Finalized &amp; locked. Your role cannot change this stage.</small>
                                <?php endif; ?>
                            <?php endif; ?>
                        </div>
                        <?php endif; ?>
                        <input type="hidden" name="lead_status_new" value="<?= htmlspecialchars($currentStatus) ?>">
                        <div class="col-sm-6">
                            <label class="form-label">Assigned agent</label>
                            <?php if ($canEditAssignment): ?>
                                <div class="input-group input-group-sm mb-1">
                                    <span class="input-group-text bg-light"><i class="bi bi-search"></i></span>
                                    <input type="text" id="lvAssignedSearch" class="form-control" placeholder="Search by name, username, or role..." autocomplete="off">
                                </div>
                            <?php endif; ?>
                            <select name="assigned_to" id="lvAssignedSelect" class="form-select" <?= $canEditAssignment ? 'required' : 'disabled' ?>>
                                <?php foreach ($TBL_USERS as $user):
                                    $uName = trim((string)($user['NAME'] ?? ''));
                                    $uLogin = trim((string)($user['LOGIN_ID'] ?? ''));
                                    $uRole = trim((string)($user['ROLE'] ?? ''));
                                    $uDisplay = $uName;
                                    if ($uLogin !== '') {
                                        $uDisplay .= ' (@' . $uLogin . ')';
                                    }
                                    if ($uRole !== '') {
                                        $uDisplay .= ' — ' . $uRole;
                                    }
                                    $uSearch = strtolower($uName . ' ' . $uLogin . ' ' . $uRole);
                                    $uIsConnector = function_exists('getNormalizedRole') && getNormalizedRole($uRole) === 'Connector';
                                ?>
                                    <option value="<?= (int)$user['ID'] ?>" data-connector="<?= $uIsConnector ? '1' : '0' ?>" data-search="<?= htmlspecialchars($uSearch, ENT_QUOTES, 'UTF-8') ?>" <?= (int)$user['ID'] === (int)($lead['assigned_to'] ?? 0) ? 'selected' : '' ?>><?= htmlspecialchars($uDisplay, ENT_QUOTES, 'UTF-8') ?></option>
                                <?php endforeach; ?>
                            </select>
                            <?php if ($canEditAssignment): ?>
                                <div class="form-text" id="lvAssignedMatchCount" style="font-size:0.72rem;"></div>
                            <?php else: ?>
                                <input type="hidden" name="assigned_to" value="<?= (int)($lead['assigned_to'] ?? USER_ID) ?>">
                            <?php endif; ?>
                        </div>
                        <?php
                        $showConnectorPayout = function_exists('canSeeConnectorPayout') && (
                            (function_exists('isConnector') && isConnector())
                            || (function_exists('canEditConnectorPayout') && canEditConnectorPayout((string)USER_ROLE, (int)USER_ID))
                        );
                        $payoutConnectorId = (int)($lead['connector_user_id'] ?? 0);
                        if ($showConnectorPayout && function_exists('isConnector') && isConnector()) {
                            $showConnectorPayout = canSeeConnectorPayout((int)USER_ID, (string)USER_ROLE, (int)USER_ID);
                        } elseif ($showConnectorPayout && $payoutConnectorId > 0) {
                            $showConnectorPayout = canSeeConnectorPayout((int)USER_ID, (string)USER_ROLE, $payoutConnectorId) || (function_exists('canEditConnectorPayout') && canEditConnectorPayout((string)USER_ROLE, (int)USER_ID));
                        }
                        $canEditPayout = $showConnectorPayout && function_exists('canEditConnectorPayout') && canEditConnectorPayout((string)USER_ROLE, (int)USER_ID);
                        $payoutValue = (string)($lead['connector_payout_percent'] ?? '1.00');
                        if ($payoutValue === '') {
                            $payoutValue = '1.00';
                        }
                        ?>
                        <?php if ($showConnectorPayout): ?>
                        <div class="col-sm-6" id="lvConnectorPayout">
                            <label class="form-label" for="connector_payout_percent">Payout %</label>
                            <input class="form-control" id="connector_payout_percent" name="connector_payout_percent" inputmode="decimal" value="<?= htmlspecialchars($payoutValue, ENT_QUOTES, 'UTF-8') ?>" <?= $canEditPayout ? '' : 'readonly' ?>>
                            <div class="form-text"><?= $canEditPayout ? 'Default is 1. This rate is stored on this lead only. No payable amount is calculated.' : 'You can see this rate. Only Admin and Super Admin can change it.' ?></div>
                        </div>
                        <?php endif; ?>
                        <div class="col-sm-6">
                            <label class="form-label">Next Scheduled Follow-up</label>
                            <input type="date" name="next_followup_at" class="form-control" value="<?= htmlspecialchars(!empty($lead['next_followup_at']) ? date('Y-m-d', strtotime($lead['next_followup_at'])) : '') ?>">
                        </div>
                        <?php if ($isSalesContext): ?>
                            <input type="hidden" name="login_status" value="<?= htmlspecialchars($lead['login_status'] ?? '') ?>">
                        <?php else: ?>
                        <div class="col-sm-6">
                            <label class="form-label">Login Status <?= $bankBadge ?></label>
                            <select name="login_status" class="form-select" <?= !$canEditBankFields ? 'disabled' : '' ?>>
                                <option value="">—</option>
                                <option value="PENDING" <?= ($lead['login_status'] ?? '') === 'PENDING' ? 'selected' : '' ?>>Login Pending</option>
                                <option value="SUCCESS" <?= ($lead['login_status'] ?? '') === 'SUCCESS' ? 'selected' : '' ?>>Login Success</option>
                                <option value="REWORK_PENDING" <?= ($lead['login_status'] ?? '') === 'REWORK_PENDING' ? 'selected' : '' ?>>Rework Pending</option>
                                <option value="REJECTED" <?= ($lead['login_status'] ?? '') === 'REJECTED' ? 'selected' : '' ?>>Login Rejected</option>
                            </select>
                        </div>
                        <?php endif; ?>
                        <div class="col-12">
                            <div class="lv-legacy-hint">
                                <i class="bi bi-diagram-3 me-1"></i> Pipeline status: <strong><?= htmlspecialchars($currentStatus) ?></strong>
                                <?php if ($currentCaseStatus !== ''): ?>
                                    &bull; Case: <strong><?= htmlspecialchars($caseStatusMeta[$currentCaseStatus]['label'] ?? $currentCaseStatus) ?></strong>
                                <?php endif; ?>
                            </div>
                        </div>

                    </div>
                </div>
            </div>

            <div class="card mb-3 lv-section-card lv-section-customer" id="lvSectionCustomer">
                <div class="card-header">
                    <span><i class="bi bi-person text-primary me-2"></i>Customer &amp; employment</span>
                </div>
                <div class="card-body p-3">
                    <div class="row g-2">
                        <div class="col-sm-6">
                            <label class="form-label"><?= $lbl('customer_name', 'Customer Name') ?></label>
                            <input type="text" name="customer_name" id="lvCustomerNameInput" class="form-control" value="<?= htmlspecialchars($lead['customer_name'] ?? '') ?>" required>
                        </div>
                        <div class="col-sm-6">
                            <label class="form-label"><?= $lbl('mobile', 'Mobile Number') ?></label>
                            <?php if (!$isCreateMode && !canViewFullPhone()): ?>
                                <div class="input-group">
                                    <input type="text" class="form-control font-monospace bg-light phone-masked" data-record-id="<?= $leadId ?>" data-source="LEADS" data-table="<?= tn('TBL_LEADS') ?>" value="<?= htmlspecialchars(mask_phone((string)($lead['mobile'] ?? ''))) ?>" readonly>
                                    <button type="button" class="btn btn-outline-secondary phone-reveal-btn" data-record-id="<?= $leadId ?>" data-source="LEADS" data-table="<?= tn('TBL_LEADS') ?>" title="Reveal number"><i class="bi bi-eye"></i></button>
                                </div>
                                <input type="hidden" name="keep_existing_mobile" value="1">
                            <?php else: ?>
                                <input type="text" name="mobile" id="lvMobileInput" class="form-control" value="<?= htmlspecialchars($lead['mobile'] ?? '') ?>" required placeholder="10-digit mobile">
                            <?php endif; ?>
                        </div>
                        <div class="col-sm-6">
                            <label class="form-label"><?= $lbl('company_name', 'Employer / Company Name') ?></label>
                            <input type="text" name="company_name" id="lvCompanyNameInput" class="form-control" value="<?= htmlspecialchars($lead['company_name'] ?? '') ?>">
                        </div>
                        <div class="col-sm-6">
                            <label class="form-label"><?= $lbl('net_salary', 'Net Monthly Salary') ?></label>
                            <input type="text" name="net_salary" class="form-control" value="<?= htmlspecialchars($lead['net_salary'] ?? '') ?>">
                        </div>
                        <div class="col-sm-6">
                            <label class="form-label"><?= $lbl('salary_account', 'Salary Account Bank') ?></label>
                            <input type="text" name="salary_account" class="form-control" value="<?= htmlspecialchars($lead['salary_account'] ?? '') ?>">
                        </div>
                        <div class="col-sm-6">
                            <label class="form-label"><?= $lbl('dsa_name', 'DSA Channel Partner') ?> <?= $bankBadge ?></label>
                            <input type="text" name="dsa_name" class="form-control" value="<?= htmlspecialchars($lead['dsa_name'] ?? '') ?>" <?= !$canEditBankFields ? 'disabled' : '' ?>>
                        </div>


                    </div>
                </div>
            </div>
        </div>

        <!-- Col 2: Bank Login, Loan Details & Notes -->
        <div class="col-lg-6">
            <!-- Bank Login & Loan Parameters -->
            <div class="card mb-3 lv-section-card lv-section-bank" id="lvSectionBank">
                <div class="card-header">
                    <span><i class="bi bi-bank text-primary me-2"></i>Bank login &amp; loan terms</span>
                </div>
                <div class="card-body p-3">
                    <div class="row g-2">
                        <div class="col-sm-6">
                            <label class="form-label"><?= $lbl('login_date', 'Login Date') ?></label>
                            <input type="date" name="login_date" class="form-control" value="<?= htmlspecialchars((string)($lead['login_date'] ?? '')) ?>">
                        </div>
                        <div class="col-sm-6">
                            <label class="form-label"><?= $lbl('login_mode', 'Submission Mode') ?> <?= $bankBadge ?></label>
                            <select name="login_mode" class="form-select" <?= !$canEditBankFields ? 'disabled' : '' ?>>
                                <option value="">Select Mode</option>
                                <?php foreach ($loginModeOptions as $mode): ?>
                                    <option value="<?= htmlspecialchars($mode) ?>" <?= ($lead['login_mode'] ?? '') === $mode ? 'selected' : '' ?>><?= htmlspecialchars($mode) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="col-sm-6">
                            <label class="form-label"><?= $lbl('login_location', 'Login Location / Branch') ?> <?= $bankBadge ?></label>
                            <input type="text" name="login_location" class="form-control" value="<?= htmlspecialchars($lead['login_location'] ?? '') ?>" <?= !$canEditBankFields ? 'disabled' : '' ?>>
                        </div>
                        <div class="col-sm-6">
                            <label class="form-label">Bank Name</label>
                            <input type="text" name="login_bank_name" list="bankOptions" class="form-control" value="<?= htmlspecialchars(leadBankName($lead), ENT_QUOTES, 'UTF-8') ?>" <?= !$canEditBankFields && $currentCaseStatus !== '' ? 'readonly' : '' ?>>
                        </div>
                        <div class="col-sm-6">
                            <label class="form-label"><?= $lbl('bank_rm_name', 'Bank RM Name') ?> <?= $bankBadge ?></label>
                            <input type="text" name="bank_rm_name" class="form-control" value="<?= htmlspecialchars($lead['bank_rm_name'] ?? '') ?>" <?= !$canEditBankFields ? 'disabled' : '' ?>>
                        </div>
                        <div class="col-sm-4">
                            <label class="form-label"><?= $lbl('loan_amount', 'Loan Amount') ?></label>
                            <input type="text" name="loan_amount" class="form-control" value="<?= htmlspecialchars($lead['loan_amount'] ?? '') ?>">
                        </div>
                        <div class="col-sm-4">
                            <label class="form-label"><?= $lbl('loan_tenure', 'Tenure (Years/Months)') ?></label>
                            <input type="text" name="loan_tenure" class="form-control" value="<?= htmlspecialchars($lead['loan_tenure'] ?? '') ?>">
                        </div>
                        <div class="col-sm-4">
                            <label class="form-label" for="lvLoanType"><?= $lbl('loan_type', 'Loan Type') ?> <span class="text-danger">*</span></label>
                            <input type="search" id="lvLoanTypeSearch" class="form-control form-control-sm mb-1" aria-label="Search loan types" aria-controls="lvLoanType" placeholder="Search loan types" autocomplete="off">
                            <select name="loan_type" id="lvLoanType" class="form-select" required>
                                <option value="">Select loan type</option>
                                <?php $currentType = trim((string)($lead['loan_type'] ?? '')); ?>
                                <?php if (!$isCreateMode && $currentType !== '' && !in_array($currentType, array_column($loanTypeRows, 'option_value'), true)): ?>
                                    <option selected value="<?= htmlspecialchars($currentType, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($currentType, ENT_QUOTES, 'UTF-8') ?> (saved on this lead)</option>
                                <?php endif; ?>
                                <?php foreach ($loanTypeRows as $type): ?>
                                    <option value="<?= htmlspecialchars($type['option_value'], ENT_QUOTES, 'UTF-8') ?>" <?= $currentType === $type['option_value'] ? 'selected' : '' ?>><?= htmlspecialchars($type['display_label'] ?: $type['option_value'], ENT_QUOTES, 'UTF-8') ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-sm-6">
                            <label class="form-label"><?= $lbl('loan_app_no', 'Loan Application No') ?> <?= $bankBadge ?></label>
                            <input type="text" name="loan_app_no" class="form-control" value="<?= htmlspecialchars($lead['loan_app_no'] ?? '') ?>" <?= !$canEditBankFields ? 'disabled' : '' ?>>
                        </div>
                        <div class="col-sm-6">
                            <?php
                            $currentPromo = trim((string)($lead['promo_code'] ?? ''));
                            $promoCodes = leadPromoCodes();
                            $promoIndex = array_search(strtolower($currentPromo), array_map('strtolower', $promoCodes), true);
                            $customPromo = $currentPromo !== '' && $promoIndex === false;
                            ?>
                            <label class="form-label" for="lvPromoCode"><?= $lbl('promo_code', 'Promo Code') ?> <span class="text-danger">*</span></label>
                            <input type="search" id="lvPromoSearch" class="form-control form-control-sm mb-1" aria-label="Search promo codes" aria-controls="lvPromoCode" placeholder="Search promo codes" autocomplete="off">
                            <select id="lvPromoCode" name="promo_preset" class="form-select" required>
                                <option value="">Select promo code</option>
                                <?php foreach ($promoCodes as $index => $code): ?>
                                    <option value="<?= htmlspecialchars($code, ENT_QUOTES, 'UTF-8') ?>" <?= $promoIndex === $index ? 'selected' : '' ?>><?= htmlspecialchars($code, ENT_QUOTES, 'UTF-8') ?></option>
                                <?php endforeach; ?>
                                <option value="__custom__" <?= $customPromo ? 'selected' : '' ?>>Custom…</option>
                            </select>
                            <input name="promo_code" aria-label="Custom promo code" maxlength="100" class="form-control mt-1" placeholder="Enter custom promo code" value="<?= htmlspecialchars($customPromo ? $currentPromo : '', ENT_QUOTES, 'UTF-8') ?>" <?= $customPromo ? 'required' : 'hidden disabled' ?>>
                        </div>
                        <div class="col-12">
                            <label class="form-label"><?= $lbl('bt_details', 'Balance Transfer (BT) Details') ?></label>
                            <textarea name="bt_details" class="form-control" rows="2" placeholder="Existing loan transfer details..."><?= htmlspecialchars($lead['bt_details'] ?? '') ?></textarea>
                        </div>
                    </div>
                </div>
            </div>

            <div class="card mb-3 lv-section-card" id="lvSectionNotes">
                <div class="card-header">Notes</div>
                <div class="card-body"><div class="row g-2">
                        <div class="col-12">
                            <label class="form-label"><?= $lbl('remarks', 'Disposition remark') ?></label>
                            <textarea name="remarks" class="form-control" rows="2" placeholder="Lead status notes..."><?= htmlspecialchars($lead['remarks'] ?? '') ?></textarea>
                        </div>
                        <div class="col-sm-6">
                            <label class="form-label"><?= $lbl('other_info', 'Other Customer Information') ?></label>
                            <textarea name="other_info" id="lvOtherInfoInput" class="form-control" rows="2"><?= htmlspecialchars($lead['other_info'] ?? '') ?></textarea>
                        </div>
                        <div class="col-sm-6">
                            <label class="form-label">Other Info 2</label>
                            <textarea name="other_info_2" class="form-control" rows="2"><?= htmlspecialchars($lead['other_info_2'] ?? '') ?></textarea>
                        </div>
                </div></div>
            </div>
            <?php if (!empty($formCustomColumns)):
                $cfMap = $leadCustomFields ?? (json_decode((string)($lead['custom_fields_json'] ?? ''), true) ?: []);
                if (!is_array($cfMap)) $cfMap = [];
                $actorRoleForCf = defined('USER_ROLE') ? (string)USER_ROLE : 'Officer';
            ?>
            <div class="card mb-3 lv-section-card lv-section-custom" id="lvSectionCustom">
                <div class="card-header">
                    <span><i class="bi bi-sliders text-primary me-2"></i>Custom fields</span>
                </div>
                <div class="card-body p-3">
                    <div class="row g-2">
                        <?php foreach ($formCustomColumns as $cf):
                            $cfKey = (string)($cf['column_key'] ?? '');
                            $cfLabel = (string)($cf['display_label'] ?? $cfKey);
                            $cfType = (string)($cf['field_type'] ?? 'text');
                            $cfReq = ((int)($cf['is_required'] ?? 0) === 1);
                            $cfGroup = (string)($cf['editable_group'] ?? 'all');
                            $cfAllowed = function_exists('canEditCustomFieldGroup') ? canEditCustomFieldGroup($cfGroup, $actorRoleForCf) : true;
                            $cfDisabled = ($isLockedFinal && !$canOverrideFinal) || !$canEditFields || !$cfAllowed;
                            $cfVal = (string)($cfMap[$cfKey] ?? '');
                            $cfOpts = json_decode((string)($cf['options_json'] ?? '[]'), true);
                            if (!is_array($cfOpts)) $cfOpts = [];
                        ?>
                        <div class="col-sm-6">
                            <label class="form-label">
                                <?= htmlspecialchars($cfLabel, ENT_QUOTES, 'UTF-8') ?>
                                <?php if ($cfReq): ?><span class="text-danger">*</span><?php endif; ?>
                                <?php if ($cfGroup === 'bank_login'): ?><span class="badge bg-light text-secondary border ms-1" style="font-size:0.65rem;">Back Office / TL+</span><?php elseif ($cfGroup === 'admin_only'): ?><span class="badge bg-light text-secondary border ms-1" style="font-size:0.65rem;">Admin Only</span><?php endif; ?>
                            </label>
                            <?php if ($cfType === 'select'): ?>
                                <select name="custom_fields[<?= htmlspecialchars($cfKey, ENT_QUOTES, 'UTF-8') ?>]" class="form-select" <?= $cfDisabled ? 'disabled' : '' ?> <?= ($cfReq && !$cfDisabled) ? 'required' : '' ?>>
                                    <option value="">Select</option>
                                    <?php foreach ($cfOpts as $optVal): ?>
                                        <option value="<?= htmlspecialchars((string)$optVal, ENT_QUOTES, 'UTF-8') ?>" <?= $cfVal === (string)$optVal ? 'selected' : '' ?>><?= htmlspecialchars((string)$optVal, ENT_QUOTES, 'UTF-8') ?></option>
                                    <?php endforeach; ?>
                                </select>
                            <?php elseif ($cfType === 'textarea'): ?>
                                <textarea name="custom_fields[<?= htmlspecialchars($cfKey, ENT_QUOTES, 'UTF-8') ?>]" class="form-control" rows="2" <?= $cfDisabled ? 'disabled' : '' ?> <?= ($cfReq && !$cfDisabled) ? 'required' : '' ?>><?= htmlspecialchars($cfVal, ENT_QUOTES, 'UTF-8') ?></textarea>
                            <?php else:
                                $htmlType = in_array($cfType, ['number', 'date', 'email'], true) ? $cfType : 'text';
                            ?>
                                <input type="<?= $htmlType ?>" name="custom_fields[<?= htmlspecialchars($cfKey, ENT_QUOTES, 'UTF-8') ?>]" class="form-control" value="<?= htmlspecialchars($cfVal, ENT_QUOTES, 'UTF-8') ?>" <?= $cfDisabled ? 'disabled' : '' ?> <?= ($cfReq && !$cfDisabled) ? 'required' : '' ?>>
                            <?php endif; ?>
                        </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>
            <?php endif; ?>

            <?php if ($isSalesContext): ?>
        <input type="hidden" name="mode" value="sales">
    <?php elseif ($isLoginContext): ?>
        <input type="hidden" name="mode" value="login">
    <?php endif; ?>
    <?php if (!$isCreateMode): ?>
            <!-- Notes & Follow-ups Accordion / Tabs -->
            <div class="card mb-3 lv-section-card lv-section-activity" id="lvSectionActivity">
                <button type="button" class="card-header lv-section-collapse-header collapsed w-100 border-0 text-start bg-transparent" data-bs-toggle="collapse" data-bs-target="#lvActivityBody" aria-expanded="false" aria-controls="lvActivityBody">
                    <span><i class="bi bi-chat-left-text text-primary me-2"></i>Activity, notes &amp; calls</span>
                    <span class="ms-auto d-inline-flex align-items-center gap-2">
                        <span class="badge bg-light text-secondary border"><?= count($notes) ?> notes</span>
                        <span class="badge bg-light text-secondary border"><?= count($callLogs) ?> calls</span>
                        <span class="badge bg-light text-secondary border"><?= count($followups) ?> follow-ups</span>
                        <i class="bi bi-chevron-down lv-collapse-chevron text-muted"></i>
                    </span>
                </button>
                <div id="lvActivityBody" class="collapse">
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
                                        <div class="d-flex justify-content-between align-items-center small text-muted mb-1" style="font-size:0.6875rem;">
                                            <span>
                                                <strong><?= htmlspecialchars($n['author'] ?? 'System', ENT_QUOTES, 'UTF-8') ?></strong>
                                                <?php if ((int)($n['lead_id'] ?? 0) !== $leadId): ?>
                                                    <span class="badge bg-light text-secondary border ms-1" style="font-size:0.6rem;">From Lead #<?= (int)$n['lead_id'] ?></span>
                                                <?php endif; ?>
                                            </span>
                                            <span><?= htmlspecialchars(date('d M Y, h:i A', strtotime($n['created_at'])), ENT_QUOTES, 'UTF-8') ?></span>
                                        </div>
                                        <div class="small text-dark"><?= nl2br(htmlspecialchars($n['note'], ENT_QUOTES, 'UTF-8')) ?></div>
                                    </div>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </div>
                        <?php if ($canEditFields): ?>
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
                    <div class="mb-3">
                        <div class="form-section-title d-flex justify-content-between align-items-center">
                            <span><i class="bi bi-clock-history text-primary"></i> Follow-up Tasks</span>
                            <span class="badge bg-secondary" style="font-size:0.65rem;"><?= count($followups) ?> Tasks</span>
                        </div>
                        <div class="p-2 border rounded bg-subtle mb-2" style="max-height: 180px; overflow-y: auto;">
                            <?php if (empty($followups)): ?>
                                <div class="text-muted small text-center py-2">No scheduled follow-ups.</div>
                            <?php else: ?>
                                <?php foreach ($followups as $f): ?>
                                    <div class="p-2 bg-surface border rounded mb-1 d-flex justify-content-between align-items-center gap-2">
                                        <div>
                                            <div class="fw-semibold small text-dark">
                                                <i class="bi bi-alarm text-primary me-1"></i><?= htmlspecialchars(date('d M Y, h:i A', strtotime($f['followup_at'])), ENT_QUOTES, 'UTF-8') ?>
                                                <?php $fLid = (int)($f['lead_id'] ?? 0); ?>
                                                <?php if ($fLid <= 0): ?>
                                                    <span class="badge bg-light text-secondary border ms-1" style="font-size:0.6rem;">Contact Follow-up</span>
                                                <?php elseif ($fLid !== $leadId): ?>
                                                    <span class="badge bg-light text-secondary border ms-1" style="font-size:0.6rem;">From Lead #<?= $fLid ?></span>
                                                <?php endif; ?>
                                            </div>
                                            <div class="text-muted" style="font-size:0.6875rem;">
                                                <?= htmlspecialchars($f['note'] ?: 'Follow-up call', ENT_QUOTES, 'UTF-8') ?>
                                                <?php if (!empty($f['owner_name'])): ?>
                                                    <span class="ms-1 text-secondary">• <?= htmlspecialchars($f['owner_name'], ENT_QUOTES, 'UTF-8') ?></span>
                                                <?php endif; ?>
                                            </div>
                                        </div>
                                        <div>
                                            <?php if ($f['status'] === 'DONE'): ?>
                                                <span class="badge bg-success" title="<?= !empty($f['completed_at']) ? htmlspecialchars(date('d M Y, h:i A', strtotime($f['completed_at'])), ENT_QUOTES, 'UTF-8') : '' ?>">Done</span>
                                            <?php elseif ($canEditFields): ?>
                                                <button type="button" class="btn btn-sm btn-outline-success lv-mini-done py-0 px-2" style="font-size:0.75rem;" data-id="<?= (int)$f['id'] ?>"><i class="bi bi-check-lg"></i> Done</button>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </div>
                        <?php if ($canEditFields): ?>
                        <div class="d-flex flex-wrap gap-2" id="followupFormContainer">
                            <input type="datetime-local" id="quickFollowupAt" class="form-control form-control-sm" style="max-width: 210px;">
                            <input type="text" id="quickFollowupNote" class="form-control form-control-sm flex-grow-1" placeholder="Follow-up note (optional)...">
                            <button type="button" id="quickFollowupBtn" class="btn btn-outline-primary btn-sm"><i class="bi bi-calendar-plus"></i> Schedule</button>
                        </div>
                        <?php endif; ?>
                    </div>

                    <!-- Audit & Stage History -->
                    <div>
                        <div class="form-section-title d-flex justify-content-between align-items-center">
                            <span><i class="bi bi-shield-check text-primary"></i> Audit &amp; Stage History</span>
                            <span class="badge bg-secondary" style="font-size:0.65rem;"><?= count($stageTimeline) + count($assignmentLogs) + count($auditLogs) ?> Events</span>
                        </div>
                        <div class="p-2 border rounded bg-subtle" style="max-height: 240px; overflow-y: auto;">
                            <?php if (empty($stageTimeline) && empty($assignmentLogs) && empty($auditLogs)): ?>
                                <div class="text-muted small text-center py-2">No audit or stage history recorded yet.</div>
                            <?php else: ?>
                                <?php if (!empty($stageTimeline)): ?>
                                    <div class="small fw-semibold text-secondary mb-1" style="font-size:0.6875rem;">Stage Transitions</div>
                                    <?php foreach ($stageTimeline as $st): ?>
                                        <div class="p-2 bg-surface border rounded mb-1 d-flex justify-content-between align-items-center" style="font-size:0.72rem;">
                                            <span>
                                                <span class="badge bg-primary-subtle text-primary border me-1"><?= htmlspecialchars($st['stage_label'], ENT_QUOTES, 'UTF-8') ?></span>
                                                <span class="text-muted">by <?= htmlspecialchars($st['by_name'] ?? 'System', ENT_QUOTES, 'UTF-8') ?></span>
                                                <?php if ((int)$st['source_lead_id'] !== $leadId): ?>
                                                    <span class="badge bg-light text-secondary border ms-1" style="font-size:0.6rem;">From Lead #<?= (int)$st['source_lead_id'] ?></span>
                                                <?php endif; ?>
                                            </span>
                                            <span class="text-muted"><?= htmlspecialchars(date('d M Y, h:i A', $st['ts']), ENT_QUOTES, 'UTF-8') ?></span>
                                        </div>
                                    <?php endforeach; ?>
                                <?php endif; ?>

                                <?php if (!empty($assignmentLogs)): ?>
                                    <div class="small fw-semibold text-secondary mt-2 mb-1" style="font-size:0.6875rem;">Assignments</div>
                                    <?php foreach ($assignmentLogs as $al): ?>
                                        <div class="p-2 bg-surface border rounded mb-1" style="font-size:0.72rem;">
                                            <div class="d-flex justify-content-between text-muted">
                                                <strong class="text-dark">
                                                    <?= htmlspecialchars($al['from_user_name'] ?: 'Unassigned', ENT_QUOTES, 'UTF-8') ?>
                                                    &rarr;
                                                    <?= htmlspecialchars($al['to_user_name'] ?: 'Unassigned', ENT_QUOTES, 'UTF-8') ?>
                                                </strong>
                                                <span><?= htmlspecialchars(date('d M Y, h:i A', strtotime($al['created_at'])), ENT_QUOTES, 'UTF-8') ?></span>
                                            </div>
                                            <?php if (!empty($al['reason'])): ?>
                                                <div class="text-muted mt-1"><?= htmlspecialchars($al['reason'], ENT_QUOTES, 'UTF-8') ?></div>
                                            <?php endif; ?>
                                        </div>
                                    <?php endforeach; ?>
                                <?php endif; ?>

                                <?php if (!empty($auditLogs)): ?>
                                    <div class="small fw-semibold text-secondary mt-2 mb-1" style="font-size:0.6875rem;">Activity Log</div>
                                    <?php foreach ($auditLogs as $log): ?>
                                        <div class="p-2 bg-surface border rounded mb-1" style="font-size:0.72rem;">
                                            <div class="d-flex justify-content-between text-muted mb-1">
                                                <span>
                                                    <span class="badge bg-light text-dark border me-1"><?= htmlspecialchars($log['ACTION_TYPE'], ENT_QUOTES, 'UTF-8') ?></span>
                                                    <strong><?= htmlspecialchars($log['actor_display'] ?: 'System', ENT_QUOTES, 'UTF-8') ?></strong>
                                                </span>
                                                <span><?= htmlspecialchars(date('d M Y, h:i A', strtotime($log['LOG_TIME'])), ENT_QUOTES, 'UTF-8') ?></span>
                                            </div>
                                            <div class="text-dark"><?= htmlspecialchars($log['ACTION_DETAILS'] ?? '', ENT_QUOTES, 'UTF-8') ?></div>
                                        </div>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
                </div>
            </div>
            <?php else: ?>
            <div class="card mb-3 lv-section-card lv-section-activity" id="lvSectionActivity">
                <div class="card-body p-3 text-muted small">
                    <i class="bi bi-info-circle text-primary me-1"></i>
                    Team notes, calling journey, follow-up tasks, and workflow handover actions (Login Queue, Rework, Copy to Other Bank) will appear here after you create the lead.
                </div>
            </div>
            <?php endif; ?>
        </div>
    </div>

    <!-- Sticky Bottom Actions -->
    <div class="p-3 border rounded bg-surface d-flex flex-wrap justify-content-between align-items-center mt-3 position-sticky bottom-0 shadow-sm lv-sticky-actions">
        <span class="text-muted small">
            <i class="bi bi-info-circle me-1"></i>
            <?= $isCreateMode ? 'New lead will be saved and opened in edit view.' : 'Changes will be saved and recorded in the audit history.' ?>
        </span>
        <div class="d-flex align-items-center gap-2">
            <a href="<?= url('modules/leads/lead_list.php') ?>" class="btn btn-secondary" id="lvCancel">Close</a>
            <button type="button" class="btn btn-outline-secondary" id="lvBack">Back</button>
            <button type="button" class="btn btn-outline-primary" id="lvNext">Next</button>
            <?php if ($canEditFields): ?>
                <button type="submit" class="btn btn-primary lv-save-btn">
                    <i class="bi <?= $isCreateMode ? 'bi-plus-circle' : 'bi-check2-circle' ?> me-1"></i>
                    <?= $isCreateMode ? 'Create Lead' : 'Save Lead Changes' ?>
                </button>
            <?php else: ?>
                <button type="button" class="btn btn-secondary lv-save-btn" disabled>
                    <i class="bi bi-lock-fill me-1"></i> Locked
                </button>
            <?php endif; ?>
        </div>
    </div>
</form>

</div>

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
                        <?php foreach (leadCloneSupplementalFields() as $key => $label): ?>
                            <label class="col-md-6 small fw-semibold">
                                <?= htmlspecialchars(ucfirst($label), ENT_QUOTES, 'UTF-8') ?>
                                <input class="form-control form-control-sm" name="<?= htmlspecialchars($key, ENT_QUOTES, 'UTF-8') ?>" required value="<?= htmlspecialchars((string)($lead[$key] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                            </label>
                        <?php endforeach; ?>
                        <div class="col-md-6">
                            <label class="form-label small fw-semibold">Target Bank Name <span class="text-danger">*</span></label>
                            <input type="text" id="lvCbBankName" class="form-control form-control-sm" list="bankOptions" required>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-semibold">Application No</label>
                            <input type="text" id="lvCbAppNo" required class="form-control form-control-sm">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-semibold">Bank RM Name</label>
                            <input type="text" id="lvCbRmName" required class="form-control form-control-sm">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-semibold">DSA</label>
                            <input type="text" id="lvCbDsaName" class="form-control form-control-sm" value="<?= htmlspecialchars($lead['dsa_name'] ?? '') ?>">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-semibold">Login Mode</label>
                            <select id="lvCbLoginMode" required class="form-select form-select-sm">
                                <option value="">Select login mode</option>
                                <?php foreach ($loginModeOptions as $m): ?>
                                    <option value="<?= htmlspecialchars($m) ?>" <?= ($lead['login_mode'] ?? '') === $m ? 'selected' : '' ?>><?= htmlspecialchars($m) ?></option>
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

<?php if (!empty($canDeleteLead)): ?>
<div class="modal fade" id="lvDeleteLeadModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-danger">
            <div class="modal-header bg-danger-subtle text-danger">
                <h5 class="modal-title"><i class="bi bi-trash me-2"></i>Delete lead</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <p class="mb-2">Delete <strong><?= htmlspecialchars(trim((string)($lead['customer_name'] ?? 'this lead')), ENT_QUOTES, 'UTF-8') ?> (#<?= (int)$leadId ?>)</strong> from the CRM?</p>
                <div class="alert alert-warning small mb-0">
                    This removes the lead, its notes, follow-ups, and assignment history. The deletion is written to the activity log.
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-danger btn-sm" id="lvConfirmDeleteBtn">Delete lead</button>
            </div>
        </div>
    </div>
</div>
<?php endif; ?>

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
                    Rejected cases can be reopened by Supervisor-level roles and above. Disbursed cases require an Admin or Super Admin.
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
    var isCreateMode = <?= $isCreateMode ? 'true' : 'false' ?>;
    var canEditFields = <?= $canEditFields ? 'true' : 'false' ?>;

    const steps = Array.from(document.querySelectorAll('.lv-section-pill'));
    const form = document.getElementById('lvMainForm');
    let current = 0;
    function showStep(index) {
        current = index;
        steps.forEach(function (step, i) {
            document.querySelector(step.hash).hidden = i !== index;
            if (i === index) step.setAttribute('aria-current', 'step');
            else step.removeAttribute('aria-current');
        });
        document.getElementById('lvBack').disabled = index === 0;
        document.getElementById('lvNext').disabled = index === steps.length - 1;
        const activity = document.getElementById('lvActivityBody');
        if (activity && steps[index].hash === '#lvSectionActivity') bootstrap.Collapse.getOrCreateInstance(activity, {toggle:false}).show();
    }
    steps.forEach(function (step, index) {
        step.addEventListener('click', function (e) { e.preventDefault(); showStep(index); });
    });
    document.getElementById('lvBack').onclick = function () { showStep(current - 1); steps[current].focus(); };
    document.getElementById('lvNext').onclick = function () {
        const invalid = document.querySelector(steps[current].hash).querySelector(':invalid');
        if (invalid) { invalid.reportValidity(); return; }
        showStep(current + 1); steps[current].focus();
    };
    let invalidPending = false;
    form.addEventListener('invalid', function (e) {
        if (invalidPending) return;
        const index = steps.findIndex(step => document.querySelector(step.hash).contains(e.target));
        if (index >= 0) showStep(index);
        invalidPending = true;
        setTimeout(() => { invalidPending = false; }, 0);
    }, true);
    for (const searchId of ['lvLoanTypeSearch', 'lvPromoSearch']) {
        const search = document.getElementById(searchId);
        const select = document.getElementById(search.getAttribute('aria-controls'));
        search.addEventListener('input', function () {
            const term = this.value.trim().toLowerCase();
            for (const option of select.options) {
                option.hidden = !!option.value && option.value !== '__custom__' && !(option.text + ' ' + option.value).toLowerCase().includes(term);
            }
        });
    }
    form.elements.promo_preset.addEventListener('change', function () {
        const custom = this.value === '__custom__';
        const input = form.elements.promo_code;
        input.hidden = !custom;
        input.disabled = !custom;
        input.required = custom;
        if (custom) input.focus();
    });
    const configuredRules = <?= json_encode((object)$requiredRules, JSON_HEX_TAG) ?>;
    const loginFields = <?= json_encode(array_keys(leadLoginRequiredFields())) ?>;
    const requiredInputs = Object.keys(configuredRules).concat(loginFields);
    const initiallyRequired = new Set(requiredInputs.filter(name => form.elements[name]?.required));
    function syncLoginRequirements() {
        const caseStage = form.elements.login_case_status?.value || '';
        const stage = caseStage ? 'login/' + caseStage : 'sales/' + (form.elements.lead_stage_new?.value || 'NEW');
        for (const name of requiredInputs) {
            const input = form.elements[name];
            if (!input || !input.tagName || input.type === 'hidden' || name === 'promo_code') continue;
            const rule = configuredRules[name];
            input.required = Boolean(canEditFields && !input.disabled && !input.readOnly && (
                initiallyRequired.has(name) || rule?.always || rule?.stages.includes(stage) ||
                (caseStage === 'LOGIN' && loginFields.includes(name))
            ));
        }
    }
    form.addEventListener('change', syncLoginRequirements);
    syncLoginRequirements();
    showStep(0);
    if (window.frameElement && window.parent.document.getElementById('qeEditorTitle')) {
        window.parent.document.getElementById('qeEditorTitle').textContent = <?= json_encode($isCreateMode ? 'Add new lead' : (($canEditFields ? 'Edit lead #' : 'Lead #') . $leadId . ' · ' . ($lead['customer_name'] ?? '')), JSON_HEX_TAG | JSON_HEX_AMP) ?>;
        document.getElementById('lvCancel').onclick = function (event) {
            event.preventDefault();
            window.parent.document.getElementById('qeEditorClose').click();
        };
    }
    if (!canEditFields) {
        document.querySelectorAll('form.lv-form input, form.lv-form select, form.lv-form textarea').forEach(function (el) {
            el.disabled = true;
        });
        var saveBtn = document.querySelector('.lv-save-btn');
        if (saveBtn) saveBtn.style.display = 'none';
    }

    if (isCreateMode) {
        var mobileInput = document.getElementById('lvMobileInput');
        if (mobileInput) {
            mobileInput.addEventListener('blur', function () {
                var mobile = this.value.trim();
                if (mobile.length < 10) return;
                fetch(<?= json_encode(url('modules/leads/php_scripts/lead_ajax_check_mobile.php')) ?> + '?mobile=' + encodeURIComponent(mobile))
                    .then(function (r) { return r.json(); })
                    .then(function (data) {
                        if (!data || !data.exists) return;
                        var nameEl = document.getElementById('lvCustomerNameInput');
                        var compEl = document.getElementById('lvCompanyNameInput');
                        var infoEl = document.getElementById('lvOtherInfoInput');
                        if (nameEl && !nameEl.value.trim()) nameEl.value = data.name || '';
                        if (compEl && !compEl.value.trim()) compEl.value = data.company || '';
                        if (infoEl && !infoEl.value.trim()) infoEl.value = data.other_info || '';
                    })
                    .catch(function () {});
            });
        }
    }

    function lvToast(msg, ok) {
        if (typeof window.crmShowToast === 'function') {
            window.crmShowToast(msg, ok);
            return;
        }
        alert(msg);
    }

    function lvPost(url, data, done) {
        fetch(url, {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body: new URLSearchParams(data).toString()
        })
        .then(function (r) { return r.json(); })
        .then(function (j) {
            if (j.error || j.success === false || j.ok === false) { lvToast(j.message || 'Request failed', false); }
            else if (done) { done(j); }
        })
        .catch(function (e) { lvToast('Request failed: ' + e.message, false); });
    }

    // Quick Add note
    var quickNoteBtn = document.getElementById('quickNoteBtn');
    if (quickNoteBtn) {
        quickNoteBtn.addEventListener('click', function (e) {
            e.preventDefault();
            var input = document.getElementById('quickNoteText');
            if (!input || !input.value.trim()) return;
            lvPost(<?= json_encode(url('modules/leads/php_scripts/lead_note_add.php')) ?>, {
                csrf_token: '<?= htmlspecialchars($_SESSION['csrf_token'] ?? '') ?>',
                lead_id: <?= $leadId ?>,
                note: input.value.trim()
            }, function () { location.reload(); });
        });
    }

    // Quick Add follow-up
    var quickFollowupBtn = document.getElementById('quickFollowupBtn');
    if (quickFollowupBtn) {
        quickFollowupBtn.addEventListener('click', function (e) {
            e.preventDefault();
            var atInput = document.getElementById('quickFollowupAt');
            var noteInput = document.getElementById('quickFollowupNote');
            if (!atInput || !atInput.value.trim()) {
                lvToast('Please select a follow-up date and time.', false);
                return;
            }
            lvPost(<?= json_encode(url('modules/leads/php_scripts/lead_followup_add.php')) ?>, {
                csrf_token: '<?= htmlspecialchars($_SESSION['csrf_token'] ?? '') ?>',
                lead_id: <?= $leadId ?>,
                followup_at: atInput.value.trim(),
                note: noteInput ? noteInput.value.trim() : ''
            }, function () { location.reload(); });
        });
    }

    // Mark follow-up done
    document.querySelectorAll('.lv-mini-done').forEach(function (btn) {
        btn.addEventListener('click', function () {
            lvPost(<?= json_encode(url('modules/leads/php_scripts/lead_followup_done.php')) ?>, {
                csrf_token: '<?= htmlspecialchars($_SESSION['csrf_token'] ?? '') ?>',
                id: btn.getAttribute('data-id'),
                lead_id: <?= $leadId ?>
            }, function () { location.reload(); });
        });
    });

    // Pull into my tray
    var pullBtn = document.getElementById('pullBtn');
    if (pullBtn) {
        pullBtn.addEventListener('click', function () {
            lvPost(<?= json_encode(url('modules/leads/php_scripts/lead_assign.php')) ?>, {
                csrf_token: '<?= htmlspecialchars($_SESSION['csrf_token'] ?? '') ?>',
                lead_id: <?= $leadId ?>, to_user_id: <?= (int)USER_ID ?>, reason: 'Pulled into my tray'
            }, function () { location.reload(); });
        });
    }

    // Push to Login Queue
    var pushQueueBtn = document.getElementById('lvPushLoginQueueBtn');
    if (pushQueueBtn) {
        pushQueueBtn.addEventListener('click', function () {
            lvPost(<?= json_encode(url('modules/leads/php_scripts/lead_queue_action.php')) ?>, {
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
            const fields = <?= json_encode(array_keys(leadLoginRequiredFields())) ?>;
            for (const name of fields) {
                const input = form.elements[name];
                if (!input.value.trim()) {
                    showStep(steps.findIndex(step => document.querySelector(step.hash).contains(input)));
                    input.setCustomValidity('Complete this field before bank login.');
                    input.reportValidity();
                    input.setCustomValidity('');
                    return;
                }
            }
            const submitter = document.createElement('button');
            submitter.type = 'submit';
            submitter.name = 'push_bank_login';
            submitter.value = '1';
            submitter.hidden = true;
            form.appendChild(submitter);
            form.requestSubmit(submitter);
            submitter.remove();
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
            if (!reason) { lvToast('Rework reason is required.', false); return; }
            lvPost(<?= json_encode(url('modules/leads/php_scripts/lead_queue_action.php')) ?>, {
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
            lvPost(<?= json_encode(url('modules/leads/php_scripts/lead_clone_bank.php')) ?>, {
                csrf_token: '<?= htmlspecialchars($_SESSION['csrf_token'] ?? '') ?>',
                ...Object.fromEntries(new FormData(cloneForm)),
                lead_id: <?= $leadId ?>,
                login_bank_name: (document.getElementById('lvCbBankName').value || '').trim(),
                loan_app_no: (document.getElementById('lvCbAppNo').value || '').trim(),
                bank_rm_name: (document.getElementById('lvCbRmName').value || '').trim(),
                dsa_name: (document.getElementById('lvCbDsaName').value || '').trim(),
                login_mode: document.getElementById('lvCbLoginMode').value || '',
                remarks: (document.getElementById('lvCbRemarks').value || '').trim()
            }, function (j) {
                if (j.new_lead_id) location.href = '<?= url("modules/leads/lead_editor.php") ?>?id=' + j.new_lead_id;
                else location.reload();
            });
        });
    }

    var assignedSelect = document.getElementById('lvAssignedSelect');
    function syncConnectorPayout() {
        var wrap = document.getElementById('lvConnectorPayout');
        if (!wrap || !assignedSelect) return;
        var opt = assignedSelect.options[assignedSelect.selectedIndex];
        var show = opt && opt.getAttribute('data-connector') === '1';
        wrap.classList.toggle('d-none', !show);
    }
    if (assignedSelect) {
        assignedSelect.addEventListener('change', syncConnectorPayout);
        syncConnectorPayout();
    }

    // Searchable Assigned Agent Filter
    var assignedSearch = document.getElementById('lvAssignedSearch');
    var assignedMatchCount = document.getElementById('lvAssignedMatchCount');
    if (assignedSearch && assignedSelect) {
        var allUserOptions = Array.prototype.slice.call(assignedSelect.options).map(function (opt) {
            return {
                value: opt.value,
                text: opt.text,
                search: opt.getAttribute('data-search') || opt.text.toLowerCase(),
                connector: opt.getAttribute('data-connector') || '0',
                selected: opt.selected
            };
        });
        var renderAssignedOptions = function (query) {
            var q = (query || '').trim().toLowerCase();
            var currentVal = assignedSelect.value;
            var matches = allUserOptions.filter(function (item) {
                return q === '' || item.search.indexOf(q) !== -1;
            });
            assignedSelect.innerHTML = '';
            if (matches.length === 0) {
                var emptyOpt = document.createElement('option');
                emptyOpt.value = '';
                emptyOpt.text = 'No matching users found';
                emptyOpt.disabled = true;
                assignedSelect.appendChild(emptyOpt);
            } else {
                var hasCurrent = false;
                matches.forEach(function (item) {
                    var opt = document.createElement('option');
                    opt.value = item.value;
                    opt.text = item.text;
                    opt.setAttribute('data-connector', item.connector || '0');
                    if (item.value === currentVal) {
                        opt.selected = true;
                        hasCurrent = true;
                    }
                    assignedSelect.appendChild(opt);
                });
                if (!hasCurrent) {
                    assignedSelect.selectedIndex = 0;
                }
            }
            if (assignedMatchCount) {
                assignedMatchCount.textContent = q === ''
                    ? (allUserOptions.length + ' assignable users')
                    : (matches.length + ' of ' + allUserOptions.length + ' users match');
            }
        };
        assignedSearch.addEventListener('input', function () {
            renderAssignedOptions(this.value);
            syncConnectorPayout();
        });
        renderAssignedOptions('');
        syncConnectorPayout();
    }

    var deleteLeadBtn = document.getElementById('lvDeleteLeadBtn');
    if (deleteLeadBtn) {
        deleteLeadBtn.addEventListener('click', function () {
            bootstrap.Modal.getOrCreateInstance(document.getElementById('lvDeleteLeadModal')).show();
        });
        var confirmDeleteBtn = document.getElementById('lvConfirmDeleteBtn');
        if (confirmDeleteBtn) {
            confirmDeleteBtn.addEventListener('click', function () {
                confirmDeleteBtn.disabled = true;
                var body = new URLSearchParams();
                body.set('csrf_token', '<?= htmlspecialchars($_SESSION['csrf_token'] ?? '', ENT_QUOTES, 'UTF-8') ?>');
                body.set('lead_id', '<?= (int)$leadId ?>');
                fetch('<?= htmlspecialchars(url('modules/leads/php_scripts/lead_delete.php'), ENT_QUOTES, 'UTF-8') ?>', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                    body: body.toString()
                })
                .then(function (r) { return r.json(); })
                .then(function (j) {
                    if (!j || j.ok === false) {
                        confirmDeleteBtn.disabled = false;
                        lvToast((j && j.message) ? j.message : 'Delete failed', false);
                        return;
                    }
                    window.top.location.href = '<?= htmlspecialchars(url(!empty($_GET['mode']) && $_GET['mode'] === 'sales' ? 'modules/leads/sales_leads.php' : 'modules/leads/lead_sheet.php'), ENT_QUOTES, 'UTF-8') ?>';
                })
                .catch(function () {
                    confirmDeleteBtn.disabled = false;
                    lvToast('Network error deleting lead', false);
                });
            });
        }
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
