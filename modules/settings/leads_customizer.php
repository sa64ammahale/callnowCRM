<?php
require_once __DIR__ . '/../../php_scripts/auth.php';
require_once __DIR__ . '/../../php_scripts/team_auth.php';
require_once __DIR__ . '/../leads/lead_customizer_service.php';
$canManageLists = isManager() || isAdmin();
$fullSettings = can('manage_settings');
if (!$fullSettings && !$canManageLists) {
    requirePermission('manage_settings');
}

ensureLeadCustomizerSchema($link);

$allowedTabs = $fullSettings ? ['columns', 'stages', 'dropdowns', 'promo_code'] : ['promo_code'];
$tab = $_GET['tab'] ?? $allowedTabs[0];
if (!in_array($tab, $allowedTabs, true)) {
    $tab = $allowedTabs[0];
}

$msg = $_SESSION['lead_customizer_flash_msg'] ?? '';
$msg_type = $_SESSION['lead_customizer_flash_type'] ?? '';
unset($_SESSION['lead_customizer_flash_msg'], $_SESSION['lead_customizer_flash_type']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postTab = $_POST['active_tab'] ?? $tab;
    if (!in_array($postTab, $allowedTabs, true)) {
        $postTab = 'columns';
    }

    if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        $_SESSION['lead_customizer_flash_msg'] = 'Invalid session token. Please refresh and try again.';
        $_SESSION['lead_customizer_flash_type'] = 'danger';
    } else {
        $action = $_POST['customizer_action'] ?? '';
        $flashMsg = '';
        $flashType = 'info';

        $listRole = isManager() || isAdmin();
        $changesProductLists = $action === 'save_dropdown' && in_array($_POST['dropdown_key'] ?? '', ['loan_type', 'promo_code'], true);
        if ($action === 'delete_dropdown' && !$listRole) {
            foreach (getLeadConfiguredDropdowns($link, null, false) as $option) {
                if ((int)$option['id'] === (int)($_POST['option_id'] ?? 0)) {
                    $changesProductLists = in_array($option['dropdown_key'], ['loan_type', 'promo_code'], true);
                    break;
                }
            }
        }
        if ($action === 'reset_defaults' && !in_array($_POST['scope'] ?? '', ['columns', 'stages'], true)) {
            $changesProductLists = true;
        }
        if ($changesProductLists && !$listRole) {
            http_response_code(403);
            exit('Only Managers and above can edit loan types and promo codes.');
        }

        if ($tab === 'promo_code' && $canManageLists && in_array($action, ['add_option', 'edit_option', 'delete_option'], true)) {
            $postTab = 'promo_code';
            $id = (int)($_POST['option_id'] ?? 0);
            $value = trim((string)($_POST['option_value'] ?? ''));
            $order = (int)($_POST['sort_order'] ?? 0);
            $active = isset($_POST['is_active']) ? 1 : 0;
            $table = leadCustomizerTable('TBL_LEAD_DROPDOWN_OPTIONS', 'lead_dropdown_options');
            try {
                if ($action !== 'delete_option' && ($value === '' || mb_strlen($value) > 100 || ($tab === 'promo_code' && $value === '__custom__'))) {
                    throw new InvalidArgumentException('Enter a valid name of up to 100 characters.');
                }
                if ($action === 'add_option') {
                    $stmt = $link->prepare("INSERT INTO `{$table}` (dropdown_key, option_value, display_label, sort_order, is_active) VALUES (?, ?, ?, ?, ?)");
                    $stmt->bind_param('sssii', $tab, $value, $value, $order, $active);
                } elseif ($action === 'edit_option') {
                    $stmt = $link->prepare("UPDATE `{$table}` SET display_label = IF(BINARY option_value = BINARY ?, display_label, ?), option_value = ?, sort_order = ?, is_active = ? WHERE id = ? AND dropdown_key = ?");
                    $stmt->bind_param('sssiiis', $value, $value, $value, $order, $active, $id, $tab);
                } else {
                    $stmt = $link->prepare("DELETE FROM `{$table}` WHERE id = ? AND dropdown_key = ?");
                    $stmt->bind_param('is', $id, $tab);
                }
                if (!$stmt->execute()) {
                    throw new RuntimeException('Save failed.', $stmt->errno);
                }
                $stmt->close();
                clearLeadCustomizerCache();
                logActivity($link, USER_ID, ['add_option' => 'CREATE', 'edit_option' => 'UPDATE', 'delete_option' => 'DELETE'][$action], 'Promo Codes' . ' ' . $action . ' ' . ($value ?: '#' . $id));
                $flashMsg = 'Promo codes updated.';
                $flashType = 'success';
            } catch (Throwable $e) {
                $flashMsg = $e instanceof InvalidArgumentException ? $e->getMessage() : ($e->getCode() == 1062 ? 'This name already exists.' : 'Could not update the list.');
                $flashType = 'danger';
            }
        } elseif (!$fullSettings || $tab === 'promo_code') {
            http_response_code(403);
            exit('Access denied.');
        } elseif ($action === 'save_column') {
            $postTab = 'columns';
            $colId = (int)($_POST['column_id'] ?? 0);
            $fieldType = strtolower(trim((string)($_POST['field_type'] ?? 'text')));
            $optionsRaw = trim((string)($_POST['options_text'] ?? ''));
            $optionsJson = null;
            if ($fieldType === 'select' && $optionsRaw !== '') {
                $parts = array_values(array_filter(array_map('trim', explode(',', $optionsRaw)), static function ($v): bool {
                    return $v !== '';
                }));
                if (!empty($parts)) {
                    $optionsJson = json_encode($parts, JSON_UNESCAPED_UNICODE);
                }
            }

            $payload = [
                'id' => $colId,
                'column_key' => (string)($_POST['column_key'] ?? ''),
                'display_label' => (string)($_POST['display_label'] ?? ''),
                'field_type' => $fieldType,
                'options_json' => $optionsJson,
                'sort_order' => (int)($_POST['sort_order'] ?? 0),
                'is_visible' => isset($_POST['is_visible']) ? 1 : 0,
                'show_in_sheet' => isset($_POST['show_in_sheet']) ? 1 : 0,
                'show_in_form' => isset($_POST['show_in_form']) ? 1 : 0,
                'required_stages' => $_POST['required_stages'] ?? [],
                'is_required' => isset($_POST['is_required']) ? 1 : 0,
            ];

            $res = saveLeadColumnConfig($link, $payload);
            if (!empty($res['ok'])) {
                $flashMsg = $colId > 0 ? 'Column updated successfully.' : 'Custom column created successfully.';
                $flashType = 'success';
                logActivity(
                    $link,
                    USER_ID,
                    $colId > 0 ? 'UPDATE' : 'CREATE',
                    ($colId > 0 ? 'Updated' : 'Created') . ' lead column: ' . ($res['column_key'] ?? $payload['display_label'])
                );
            } else {
                $flashMsg = $res['error'] ?? 'Failed to save column.';
                $flashType = 'danger';
            }
        } elseif ($action === 'delete_column') {
            $postTab = 'columns';
            $colId = (int)($_POST['column_id'] ?? 0);
            $res = deleteLeadCustomColumn($link, $colId);
            if (!empty($res['ok'])) {
                $flashMsg = 'Custom column deleted.';
                $flashType = 'success';
                logActivity($link, USER_ID, 'DELETE', 'Deleted custom lead column #' . $colId);
            } else {
                $flashMsg = $res['error'] ?? 'Failed to delete column.';
                $flashType = 'danger';
            }
        } elseif ($action === 'save_stage') {
            $postTab = 'stages';
            $stageId = (int)($_POST['stage_id'] ?? 0);
            $payload = [
                'id' => $stageId,
                'display_label' => (string)($_POST['display_label'] ?? ''),
                'color_hex' => (string)($_POST['color_hex'] ?? '#64748B'),
                'badge_class' => (string)($_POST['badge_class'] ?? 'bg-secondary'),
                'icon' => (string)($_POST['icon'] ?? 'bi-circle'),
                'description' => (string)($_POST['description'] ?? ''),
                'sort_order' => (int)($_POST['sort_order'] ?? 0),
                'is_active' => isset($_POST['is_active']) ? 1 : 0,
            ];

            $res = saveLeadStageConfig($link, $payload);
            if (!empty($res['ok'])) {
                $flashMsg = 'Pipeline stage updated successfully.';
                $flashType = 'success';
                logActivity($link, USER_ID, 'UPDATE', 'Updated lead pipeline stage #' . $stageId . ' (' . $payload['display_label'] . ')');
            } else {
                $flashMsg = $res['error'] ?? 'Failed to update stage.';
                $flashType = 'danger';
            }
        } elseif ($action === 'save_dropdown') {
            $postTab = 'dropdowns';
            $dropdownKey = (string)($_POST['dropdown_key'] ?? '');
            $optionValue = (string)($_POST['option_value'] ?? '');
            $displayLabel = trim((string)($_POST['display_label'] ?? ''));
            $sortOrder = (int)($_POST['sort_order'] ?? 0);
            $isActive = isset($_POST['is_active']) ? 1 : 0;

            if (!in_array($dropdownKey, ['loan_type', 'login_mode'], true)) {
                $flashMsg = 'Invalid dropdown group.';
                $flashType = 'danger';
            } else {
                $res = saveLeadDropdownOption(
                    $link,
                    $dropdownKey,
                    $optionValue,
                    $displayLabel !== '' ? $displayLabel : $optionValue,
                    $sortOrder,
                    $isActive
                );
                if (!empty($res['ok'])) {
                    $flashMsg = 'Dropdown option saved.';
                    $flashType = 'success';
                    logActivity($link, USER_ID, 'UPDATE', 'Saved dropdown option "' . $optionValue . '" in ' . $dropdownKey);
                } else {
                    $flashMsg = $res['error'] ?? 'Failed to save dropdown option.';
                    $flashType = 'danger';
                }
            }
        } elseif ($action === 'delete_dropdown') {
            $postTab = 'dropdowns';
            $optionId = (int)($_POST['option_id'] ?? 0);
            $res = deleteLeadDropdownOption($link, $optionId);
            if (!empty($res['ok'])) {
                $flashMsg = 'Dropdown option deleted.';
                $flashType = 'success';
                logActivity($link, USER_ID, 'DELETE', 'Deleted custom dropdown option #' . $optionId);
            } else {
                $flashMsg = $res['error'] ?? 'Failed to delete dropdown option.';
                $flashType = 'danger';
            }
        } elseif ($action === 'reset_defaults') {
            $scope = (string)($_POST['scope'] ?? 'all');
            if (!in_array($scope, ['columns', 'stages', 'dropdowns', 'all'], true)) {
                $scope = 'all';
            }
            $res = resetLeadCustomizerDefaults($link, $scope);
            if (!empty($res['ok'])) {
                $flashMsg = 'Reset ' . $scope . ' to default configuration.';
                $flashType = 'success';
                logActivity($link, USER_ID, 'UPDATE', 'Reset lead customizer defaults (' . $scope . ')');
            } else {
                $flashMsg = $res['error'] ?? 'Failed to reset defaults.';
                $flashType = 'danger';
            }
        }

        if ($flashMsg !== '') {
            $_SESSION['lead_customizer_flash_msg'] = $flashMsg;
            $_SESSION['lead_customizer_flash_type'] = $flashType;
        }
    }

    header('Location: ' . url('modules/settings/leads_customizer.php') . '?tab=' . urlencode($postTab));
    exit;
}

$columns = getLeadConfiguredColumns($link, []);
$salesStages = getLeadConfiguredStages($link, 'sales');
$loginStages = getLeadConfiguredStages($link, 'login');
$loanTypeOptions = getLeadConfiguredDropdowns($link, 'loan_type', false);
$loginModeOptions = getLeadConfiguredDropdowns($link, 'login_mode', false);

$options = $tab === 'promo_code' ? getLeadConfiguredDropdowns($link, 'promo_code', false) : [];

$pageTitle = 'Leads Customizer - CallNow CRM';
include __DIR__ . '/../../php_scripts/header.php';
?>

<div class="container-fluid px-3 py-3" style="max-width: 1280px;">

    <div class="module-header d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
        <div>
            <nav aria-label="breadcrumb">
                <ol class="breadcrumb mb-1">
                    <li class="breadcrumb-item"><a href="<?= url('dashboard.php') ?>">Home</a></li>
                    <li class="breadcrumb-item"><a href="<?= url('modules/settings/settings.php') ?>">Administration</a></li>
                    <li class="breadcrumb-item active" aria-current="page">Leads Customizer</li>
                </ol>
            </nav>
            <div class="d-flex align-items-center gap-2">
                <h1 class="page-title mb-0">Leads Customizer</h1>
                <span class="badge bg-primary-subtle text-primary border">Dynamic Schema</span>
            </div>
            <p class="text-muted small mb-0">Configure Lead Sheet &amp; Form columns, Sales &amp; Login pipeline stages, and dropdown options</p>
        </div>
        <div class="d-flex align-items-center gap-2">
            <a href="<?= url('modules/leads/lead_sheet.php') ?>" class="btn btn-outline-primary btn-sm">
                <i class="bi bi-file-earmark-spreadsheet me-1"></i> Leads Sheet
            </a>
            <a href="<?= url('modules/leads/lead_pipeline.php') ?>" class="btn btn-outline-secondary btn-sm">
                <i class="bi bi-kanban me-1"></i> Pipeline
            </a>
            <a href="<?= url('modules/settings/settings.php') ?>" class="btn btn-outline-secondary btn-sm">
                <i class="bi bi-gear me-1"></i> Settings
            </a>
        </div>
    </div>

    <?php if ($msg): ?>
        <div class="alert alert-<?= htmlspecialchars($msg_type ?: 'info', ENT_QUOTES, 'UTF-8') ?> alert-dismissible fade show mb-3" role="alert">
            <i class="bi <?= $msg_type === 'success' ? 'bi-check-circle-fill' : 'bi-exclamation-triangle-fill' ?> me-2"></i>
            <?= htmlspecialchars($msg, ENT_QUOTES, 'UTF-8') ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
    <?php endif; ?>

    <ul class="nav nav-tabs mb-3 border-bottom">
        <?php if ($fullSettings): ?>
        <li class="nav-item">
            <a class="nav-link <?= $tab === 'columns' ? 'active fw-semibold text-primary' : '' ?>" href="<?= url('modules/settings/leads_customizer.php') ?>?tab=columns">
                <i class="bi bi-layout-three-columns me-1"></i> Sheet &amp; Form Columns
                <span class="badge bg-secondary-subtle text-secondary ms-1"><?= count($columns) ?></span>
            </a>
        </li>
        <li class="nav-item">
            <a class="nav-link <?= $tab === 'stages' ? 'active fw-semibold text-primary' : '' ?>" href="<?= url('modules/settings/leads_customizer.php') ?>?tab=stages">
                <i class="bi bi-kanban me-1"></i> Pipeline Stages
                <span class="badge bg-secondary-subtle text-secondary ms-1"><?= count($salesStages) + count($loginStages) ?></span>
            </a>
        </li>
        <li class="nav-item">
            <a class="nav-link <?= $tab === 'dropdowns' ? 'active fw-semibold text-primary' : '' ?>" href="<?= url('modules/settings/leads_customizer.php') ?>?tab=dropdowns">
                <i class="bi bi-list-ul me-1"></i> Dropdown Lists
            </a>
        </li>
        <?php endif; ?>
        <li class="nav-item"><a class="nav-link <?= $tab === 'promo_code' ? 'active fw-semibold text-primary' : '' ?>" href="<?= url('modules/settings/leads_customizer.php') ?>?tab=promo_code"><i class="bi bi-tag me-1"></i> Promo Codes</a></li>
    </ul>

    <?php if ($tab === 'promo_code'): ?>
    <div class="row g-3">
        <?php if ($canManageLists): ?>
        <div class="col-lg-4"><div class="crm-card p-3">
            <h2 class="h6 mb-3">Add Promo Code</h2>
            <form method="post">
                <?= csrfField() ?>
                <input type="hidden" name="customizer_action" value="add_option">
                <label for="newOption" class="form-label">Name</label>
                <input id="newOption" name="option_value" class="form-control mb-2" maxlength="100" required>
                <label for="newOrder" class="form-label">Sort order</label>
                <input id="newOrder" type="number" name="sort_order" class="form-control mb-2" min="0" max="9999" value="<?= $options ? max(array_column($options, 'sort_order')) + 1 : 1 ?>">
                <input type="hidden" name="is_active" value="1">
                <button class="btn btn-primary btn-sm">Add</button>
            </form>
        </div></div>
        <?php endif; ?>
        <div class="<?= $canManageLists ? 'col-lg-8' : 'col-12' ?>"><div class="crm-card">
            <div class="card-header d-flex align-items-center justify-content-between"><h2 class="h6 mb-0">Promo Codes</h2><span class="badge bg-secondary"><?= count($options) ?> total</span></div>
            <div class="table-responsive"><table class="table align-middle mb-0">
                <thead><tr><th>Name</th><th>Order</th><th>Active</th><?php if ($canManageLists): ?><th>Actions</th><?php endif; ?></tr></thead>
                <tbody><?php foreach ($options as $opt): $id = (int)$opt['id']; ?>
                    <tr><?php if ($canManageLists): ?>
                        <td><input form="option<?= $id ?>" class="form-control form-control-sm" aria-label="Name" name="option_value" maxlength="100" value="<?= htmlspecialchars($opt['option_value'], ENT_QUOTES, 'UTF-8') ?>" required></td>
                        <td><input form="option<?= $id ?>" class="form-control form-control-sm" style="width:5rem" aria-label="Sort order" name="sort_order" type="number" min="0" max="9999" value="<?= (int)$opt['sort_order'] ?>"></td>
                        <td><input form="option<?= $id ?>" class="form-check-input" aria-label="Active" type="checkbox" name="is_active" <?= $opt['is_active'] ? 'checked' : '' ?>></td>
                        <td><form method="post" class="d-flex gap-1" id="option<?= $id ?>">
                            <?= csrfField() ?><input type="hidden" name="option_id" value="<?= $id ?>">
                            <button name="customizer_action" value="edit_option" class="btn btn-outline-primary btn-sm">Save</button>
                            <button name="customizer_action" value="delete_option" formnovalidate onclick="return confirm('Delete this option? Existing lead records retain their saved value.')" class="btn btn-outline-danger btn-sm">Delete</button>
                        </form></td>
                    <?php else: ?>
                        <td><?= htmlspecialchars($opt['option_value'], ENT_QUOTES, 'UTF-8') ?></td><td><?= (int)$opt['sort_order'] ?></td><td><?= $opt['is_active'] ? 'Yes' : 'No' ?></td>
                    <?php endif; ?></tr>
                <?php endforeach; ?>
                <?php if (!$options): ?><tr><td colspan="<?= $canManageLists ? 4 : 3 ?>" class="text-muted p-3">No options configured.</td></tr><?php endif; ?>
                </tbody>
            </table></div>
        </div></div>
    </div>
    <?php endif; ?>

    <?php if ($tab === 'columns'): ?>
    <div class="crm-card">
        <div class="card-header bg-white py-2 px-3 border-bottom d-flex justify-content-between align-items-center flex-wrap gap-2">
            <div>
                <span class="fw-semibold text-dark">Lead Sheet &amp; Form Columns</span>
                <span class="text-muted small ms-2">Control visibility, order, required status, and add custom fields</span>
            </div>
            <div class="d-flex align-items-center gap-2">
                <form method="POST" class="d-inline" onsubmit="return confirm('Reset all columns to defaults? Custom columns will be removed.');">
                    <?= csrfField() ?>
                    <input type="hidden" name="active_tab" value="columns">
                    <input type="hidden" name="customizer_action" value="reset_defaults">
                    <input type="hidden" name="scope" value="columns">
                    <button type="submit" class="btn btn-outline-danger btn-sm">
                        <i class="bi bi-arrow-counterclockwise me-1"></i> Reset Columns
                    </button>
                </form>
                <button type="button" class="btn btn-primary btn-sm" data-bs-toggle="modal" data-bs-target="#addColumnModal">
                    <i class="bi bi-plus-lg me-1"></i> Add Custom Column
                </button>
            </div>
        </div>
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0 small">
                    <thead class="table-light">
                        <tr>
                            <th class="text-center" style="width: 60px;">Order</th>
                            <th>Key</th>
                            <th>Display Label</th>
                            <th>Origin</th>
                            <th>Type</th>
                            <th class="text-center">Visible</th>
                            <th class="text-center">In Sheet</th>
                            <th class="text-center">In Form</th>
                            <th class="text-center">Required</th>
                            <th class="text-end">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($columns as $col):
                            $isSystem = (int)($col['is_system'] ?? 0) === 1;
                            $optionsList = '';
                            if (!empty($col['options_json'])) {
                                $decoded = json_decode((string)$col['options_json'], true);
                                if (is_array($decoded)) {
                                    $optionsList = implode(', ', $decoded);
                                }
                            }
                        ?>
                        <tr>
                            <td class="text-center text-muted fw-semibold"><?= (int)$col['sort_order'] ?></td>
                            <td><code><?= htmlspecialchars($col['column_key'], ENT_QUOTES, 'UTF-8') ?></code></td>
                            <td class="fw-semibold"><?= htmlspecialchars($col['display_label'], ENT_QUOTES, 'UTF-8') ?></td>
                            <td>
                                <?php if ($isSystem): ?>
                                    <span class="badge bg-secondary-subtle text-secondary border">System</span>
                                <?php else: ?>
                                    <span class="badge bg-info-subtle text-info border">Custom</span>
                                <?php endif; ?>
                            </td>
                            <td><span class="badge bg-light text-dark border"><?= htmlspecialchars($col['field_type'], ENT_QUOTES, 'UTF-8') ?></span></td>
                            <td class="text-center">
                                <?= (int)$col['is_visible'] === 1 ? '<i class="bi bi-check-circle-fill text-success"></i>' : '<i class="bi bi-dash-circle text-muted"></i>' ?>
                            </td>
                            <td class="text-center">
                                <?= (int)$col['show_in_sheet'] === 1 ? '<i class="bi bi-check-circle-fill text-success"></i>' : '<i class="bi bi-dash-circle text-muted"></i>' ?>
                            </td>
                            <td class="text-center">
                                <?= (int)$col['show_in_form'] === 1 ? '<i class="bi bi-check-circle-fill text-success"></i>' : '<i class="bi bi-dash-circle text-muted"></i>' ?>
                            </td>
                            <td class="text-center">
                                <?= (int)$col['is_required'] === 1 ? '<span class="badge bg-warning-subtle text-warning border">Required</span>' : htmlspecialchars(str_replace(',', ', ', $col['required_stages'] ?: 'Optional'), ENT_QUOTES, 'UTF-8') ?>
                            </td>
                            <td class="text-end text-nowrap">
                                <button type="button"
                                    class="btn btn-sm btn-outline-primary px-2 py-1 edit-column-btn"
                                    data-id="<?= (int)$col['id'] ?>"
                                    data-key="<?= htmlspecialchars($col['column_key'], ENT_QUOTES, 'UTF-8') ?>"
                                    data-label="<?= htmlspecialchars($col['display_label'], ENT_QUOTES, 'UTF-8') ?>"
                                    data-type="<?= htmlspecialchars($col['field_type'], ENT_QUOTES, 'UTF-8') ?>"
                                    data-options="<?= htmlspecialchars($optionsList, ENT_QUOTES, 'UTF-8') ?>"
                                    data-sort="<?= (int)$col['sort_order'] ?>"
                                    data-visible="<?= (int)$col['is_visible'] ?>"
                                    data-sheet="<?= (int)$col['show_in_sheet'] ?>"
                                    data-form="<?= (int)$col['show_in_form'] ?>"
                                    data-stages="<?= htmlspecialchars($col['required_stages'] ?? '', ENT_QUOTES, 'UTF-8') ?>"
                                    data-required="<?= (int)$col['is_required'] ?>"
                                    data-system="<?= $isSystem ? 1 : 0 ?>"
                                    title="Edit column">
                                    <i class="bi bi-pencil"></i>
                                </button>
                                <?php if (!$isSystem): ?>
                                <form method="POST" class="d-inline" onsubmit="return confirm('Delete custom column «<?= htmlspecialchars($col['display_label'], ENT_QUOTES, 'UTF-8') ?>»?');">
                                    <?= csrfField() ?>
                                    <input type="hidden" name="active_tab" value="columns">
                                    <input type="hidden" name="customizer_action" value="delete_column">
                                    <input type="hidden" name="column_id" value="<?= (int)$col['id'] ?>">
                                    <button type="submit" class="btn btn-sm btn-outline-danger px-2 py-1" title="Delete custom column">
                                        <i class="bi bi-trash"></i>
                                    </button>
                                </form>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <div class="modal fade" id="addColumnModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <form method="POST" class="modal-content">
                <?= csrfField() ?>
                <input type="hidden" name="active_tab" value="columns">
                <input type="hidden" name="customizer_action" value="save_column">
                <input type="hidden" name="column_id" value="0">
                <div class="modal-header">
                    <h5 class="modal-title"><i class="bi bi-plus-circle me-2 text-primary"></i>Add Custom Column</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label small fw-semibold">Display Label <span class="text-danger">*</span></label>
                            <input type="text" name="display_label" id="addColLabel" class="form-control form-control-sm" maxlength="100" required placeholder="e.g. CIBIL Score">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-semibold">Column Key <span class="text-danger">*</span></label>
                            <input type="text" name="column_key" id="addColKey" class="form-control form-control-sm font-monospace" maxlength="64" required placeholder="e.g. cibil_score">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-semibold">Field Type</label>
                            <select name="field_type" id="addColType" class="form-select form-select-sm">
                                <option value="text">Text</option>
                                <option value="number">Number</option>
                                <option value="date">Date</option>
                                <option value="select">Select (Dropdown)</option>
                                <option value="textarea">Textarea</option>
                                <option value="email">Email</option>
                                <option value="phone">Phone</option>
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-semibold">Sort Order</label>
                            <input type="number" name="sort_order" class="form-control form-control-sm" value="<?= count($columns) + 1 ?>" min="0" max="9999">
                        </div>
                        <div class="col-12 d-none" id="addColOptionsWrap">
                            <label class="form-label small fw-semibold">Select Options (comma-separated)</label>
                            <input type="text" name="options_text" id="addColOptions" class="form-control form-control-sm" placeholder="Option A, Option B, Option C">
                        </div>
                        <div class="col-12">
                            <div class="row g-2 pt-1">
                                <div class="col-6">
                                    <div class="form-check form-switch">
                                        <input class="form-check-input" type="checkbox" name="is_visible" id="addColVisible" checked>
                                        <label class="form-check-label small" for="addColVisible">Visible</label>
                                    </div>
                                </div>
                                <div class="col-6">
                                    <div class="form-check form-switch">
                                        <input class="form-check-input" type="checkbox" name="show_in_sheet" id="addColSheet" checked>
                                        <label class="form-check-label small" for="addColSheet">Show in Sheet</label>
                                    </div>
                                </div>
                                <div class="col-6">
                                    <div class="form-check form-switch">
                                        <input class="form-check-input" type="checkbox" name="show_in_form" id="addColForm" checked>
                                        <label class="form-check-label small" for="addColForm">Show in Form</label>
                                    </div>
                                </div>
                                <div class="col-6">
                                    <div class="form-check form-switch">
                                        <input class="form-check-input" type="checkbox" name="is_required" id="addColRequired">
                                        <label class="form-check-label small" for="addColRequired">Required at every stage</label>
                                    </div>
                                    <div class="mt-2">
                                        <label class="form-label small" for="addRequiredStages">Required at selected stages</label>
                                        <select multiple size="5" class="form-select form-select-sm" id="addRequiredStages" name="required_stages[]">
                                            <?php foreach (['sales' => $salesStages, 'login' => $loginStages] as $board => $stageRows): ?>
                                                <optgroup label="<?= ucfirst($board) ?>">
                                                <?php foreach ($stageRows as $stage): ?>
                                                    <option value="<?= htmlspecialchars($board . '/' . $stage['stage_key'], ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($stage['display_label'], ENT_QUOTES, 'UTF-8') ?></option>
                                                <?php endforeach; ?></optgroup>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-light btn-sm" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary btn-sm">Create Column</button>
                </div>
            </form>
        </div>
    </div>

    <div class="modal fade" id="editColumnModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <form method="POST" class="modal-content">
                <?= csrfField() ?>
                <input type="hidden" name="active_tab" value="columns">
                <input type="hidden" name="customizer_action" value="save_column">
                <input type="hidden" name="column_id" id="editColId" value="0">
                <div class="modal-header">
                    <h5 class="modal-title"><i class="bi bi-pencil-square me-2 text-primary"></i>Edit Column</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label small fw-semibold">Column Key</label>
                            <input type="text" id="editColKey" class="form-control form-control-sm font-monospace bg-light" readonly>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-semibold">Display Label <span class="text-danger">*</span></label>
                            <input type="text" name="display_label" id="editColLabel" class="form-control form-control-sm" maxlength="100" required>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-semibold">Field Type</label>
                            <select name="field_type" id="editColType" class="form-select form-select-sm">
                                <option value="text">Text</option>
                                <option value="number">Number</option>
                                <option value="date">Date</option>
                                <option value="select">Select (Dropdown)</option>
                                <option value="textarea">Textarea</option>
                                <option value="email">Email</option>
                                <option value="phone">Phone</option>
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-semibold">Sort Order</label>
                            <input type="number" name="sort_order" id="editColSort" class="form-control form-control-sm" min="0" max="9999">
                        </div>
                        <div class="col-12 d-none" id="editColOptionsWrap">
                            <label class="form-label small fw-semibold">Select Options (comma-separated)</label>
                            <input type="text" name="options_text" id="editColOptions" class="form-control form-control-sm" placeholder="Option A, Option B, Option C">
                        </div>
                        <div class="col-12">
                            <div class="row g-2 pt-1">
                                <div class="col-6">
                                    <div class="form-check form-switch">
                                        <input class="form-check-input" type="checkbox" name="is_visible" id="editColVisible">
                                        <label class="form-check-label small" for="editColVisible">Visible</label>
                                    </div>
                                </div>
                                <div class="col-6">
                                    <div class="form-check form-switch">
                                        <input class="form-check-input" type="checkbox" name="show_in_sheet" id="editColSheet">
                                        <label class="form-check-label small" for="editColSheet">Show in Sheet</label>
                                    </div>
                                </div>
                                <div class="col-6">
                                    <div class="form-check form-switch">
                                        <input class="form-check-input" type="checkbox" name="show_in_form" id="editColForm">
                                        <label class="form-check-label small" for="editColForm">Show in Form</label>
                                    </div>
                                </div>
                                <div class="col-6">
                                    <div class="form-check form-switch">
                                        <input class="form-check-input" type="checkbox" name="is_required" id="editColRequired">
                                        <label class="form-check-label small" for="editColRequired">Required at every stage</label>
                                    </div>
                                    <div class="mt-2">
                                        <label class="form-label small" for="editRequiredStages">Required at selected stages</label>
                                        <select multiple size="5" class="form-select form-select-sm" id="editRequiredStages" name="required_stages[]">
                                            <?php foreach (['sales' => $salesStages, 'login' => $loginStages] as $board => $stageRows): ?>
                                                <optgroup label="<?= ucfirst($board) ?>">
                                                <?php foreach ($stageRows as $stage): ?>
                                                    <option value="<?= htmlspecialchars($board . '/' . $stage['stage_key'], ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($stage['display_label'], ENT_QUOTES, 'UTF-8') ?></option>
                                                <?php endforeach; ?></optgroup>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-light btn-sm" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary btn-sm">Save Changes</button>
                </div>
            </form>
        </div>
    </div>
    <?php endif; ?>

    <?php if ($tab === 'stages'): ?>
    <div class="d-flex justify-content-between align-items-center mb-3">
        <div class="text-muted small">Customize stage labels, badge colors, icons, and ordering for Sales and Login pipelines.</div>
        <form method="POST" class="d-inline" onsubmit="return confirm('Reset all pipeline stages to default labels, colors, and icons?');">
            <?= csrfField() ?>
            <input type="hidden" name="active_tab" value="stages">
            <input type="hidden" name="customizer_action" value="reset_defaults">
            <input type="hidden" name="scope" value="stages">
            <button type="submit" class="btn btn-outline-danger btn-sm">
                <i class="bi bi-arrow-counterclockwise me-1"></i> Reset Stages
            </button>
        </form>
    </div>

    <?php
    $stageGroups = [
        ['title' => 'Sales Pipeline', 'subtitle' => 'Initial qualification, follow-up, and document pickup stages', 'rows' => $salesStages],
        ['title' => 'Login & Case Pipeline', 'subtitle' => 'Back office verification, bank login, underwriting, and disbursement stages', 'rows' => $loginStages],
    ];
    foreach ($stageGroups as $group):
    ?>
    <div class="crm-card mb-3">
        <div class="card-header bg-white py-2 px-3 border-bottom d-flex justify-content-between align-items-center">
            <div>
                <span class="fw-semibold text-dark"><?= htmlspecialchars($group['title'], ENT_QUOTES, 'UTF-8') ?></span>
                <span class="text-muted small ms-2"><?= htmlspecialchars($group['subtitle'], ENT_QUOTES, 'UTF-8') ?></span>
            </div>
            <span class="badge bg-secondary-subtle text-secondary border"><?= count($group['rows']) ?> stages</span>
        </div>
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0 small">
                    <thead class="table-light">
                        <tr>
                            <th class="text-center" style="width: 60px;">Order</th>
                            <th>Stage Key</th>
                            <th>Preview</th>
                            <th>Description</th>
                            <th class="text-center">Status</th>
                            <th class="text-end">Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($group['rows'] as $st): ?>
                        <tr>
                            <td class="text-center text-muted fw-semibold"><?= (int)$st['sort_order'] ?></td>
                            <td><code><?= htmlspecialchars($st['stage_key'], ENT_QUOTES, 'UTF-8') ?></code></td>
                            <td>
                                <span class="badge d-inline-flex align-items-center gap-1" style="background-color: <?= htmlspecialchars($st['color_hex'], ENT_QUOTES, 'UTF-8') ?>; color: #fff;">
                                    <i class="bi <?= htmlspecialchars($st['icon'], ENT_QUOTES, 'UTF-8') ?>"></i>
                                    <?= htmlspecialchars($st['display_label'], ENT_QUOTES, 'UTF-8') ?>
                                </span>
                            </td>
                            <td class="text-muted"><?= htmlspecialchars($st['description'], ENT_QUOTES, 'UTF-8') ?></td>
                            <td class="text-center">
                                <?php if ((int)$st['is_active'] === 1): ?>
                                    <span class="badge bg-success-subtle text-success border">Active</span>
                                <?php else: ?>
                                    <span class="badge bg-secondary-subtle text-secondary border">Inactive</span>
                                <?php endif; ?>
                            </td>
                            <td class="text-end">
                                <button type="button"
                                    class="btn btn-sm btn-outline-primary px-2 py-1 edit-stage-btn"
                                    data-id="<?= (int)$st['id'] ?>"
                                    data-board="<?= htmlspecialchars($st['board'], ENT_QUOTES, 'UTF-8') ?>"
                                    data-key="<?= htmlspecialchars($st['stage_key'], ENT_QUOTES, 'UTF-8') ?>"
                                    data-label="<?= htmlspecialchars($st['display_label'], ENT_QUOTES, 'UTF-8') ?>"
                                    data-color="<?= htmlspecialchars($st['color_hex'], ENT_QUOTES, 'UTF-8') ?>"
                                    data-badge="<?= htmlspecialchars($st['badge_class'], ENT_QUOTES, 'UTF-8') ?>"
                                    data-icon="<?= htmlspecialchars($st['icon'], ENT_QUOTES, 'UTF-8') ?>"
                                    data-desc="<?= htmlspecialchars($st['description'], ENT_QUOTES, 'UTF-8') ?>"
                                    data-sort="<?= (int)$st['sort_order'] ?>"
                                    data-active="<?= (int)$st['is_active'] ?>"
                                    title="Edit stage">
                                    <i class="bi bi-pencil"></i> Edit
                                </button>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
    <?php endforeach; ?>

    <div class="modal fade" id="editStageModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <form method="POST" class="modal-content">
                <?= csrfField() ?>
                <input type="hidden" name="active_tab" value="stages">
                <input type="hidden" name="customizer_action" value="save_stage">
                <input type="hidden" name="stage_id" id="editStageId" value="0">
                <div class="modal-header">
                    <h5 class="modal-title"><i class="bi bi-kanban me-2 text-primary"></i>Edit Pipeline Stage</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label small fw-semibold">Stage Key</label>
                            <input type="text" id="editStageKey" class="form-control form-control-sm font-monospace bg-light" readonly>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-semibold">Display Label <span class="text-danger">*</span></label>
                            <input type="text" name="display_label" id="editStageLabel" class="form-control form-control-sm" maxlength="100" required>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label small fw-semibold">Color</label>
                            <input type="color" name="color_hex" id="editStageColor" class="form-control form-control-sm form-control-color w-100">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label small fw-semibold">Icon (Bootstrap Icon)</label>
                            <input type="text" name="icon" id="editStageIcon" list="stageIconList" class="form-control form-control-sm" placeholder="bi-circle">
                            <datalist id="stageIconList">
                                <option value="bi-person-badge">
                                <option value="bi-arrow-repeat">
                                <option value="bi-file-earmark-check">
                                <option value="bi-x-octagon">
                                <option value="bi-inbox">
                                <option value="bi-arrow-counterclockwise">
                                <option value="bi-box-arrow-in-right">
                                <option value="bi-pause-circle">
                                <option value="bi-hourglass-split">
                                <option value="bi-bank">
                                <option value="bi-patch-check">
                                <option value="bi-cash-stack">
                            </datalist>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label small fw-semibold">Sort Order</label>
                            <input type="number" name="sort_order" id="editStageSort" class="form-control form-control-sm" min="0" max="9999">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-semibold">Badge Class</label>
                            <select name="badge_class" id="editStageBadge" class="form-select form-select-sm">
                                <option value="bg-primary">bg-primary</option>
                                <option value="bg-info text-dark">bg-info text-dark</option>
                                <option value="bg-warning text-dark">bg-warning text-dark</option>
                                <option value="bg-danger">bg-danger</option>
                                <option value="bg-success">bg-success</option>
                                <option value="bg-secondary">bg-secondary</option>
                                <option value="bg-dark">bg-dark</option>
                                <option value="bg-purple">bg-purple</option>
                            </select>
                        </div>
                        <div class="col-md-6 d-flex align-items-end pb-1">
                            <div class="form-check form-switch">
                                <input class="form-check-input" type="checkbox" name="is_active" id="editStageActive">
                                <label class="form-check-label small fw-semibold" for="editStageActive">Stage Active</label>
                            </div>
                        </div>
                        <div class="col-12">
                            <label class="form-label small fw-semibold">Description</label>
                            <input type="text" name="description" id="editStageDesc" class="form-control form-control-sm" maxlength="255">
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-light btn-sm" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary btn-sm">Save Stage</button>
                </div>
            </form>
        </div>
    </div>
    <?php endif; ?>

    <?php if ($tab === 'dropdowns'): ?>
    <div class="d-flex justify-content-between align-items-center mb-3">
        <div class="text-muted small">Manage selectable options for Loan Type and Login Mode fields across Lead Sheet and Lead Form.</div>
        <form method="POST" class="d-inline" onsubmit="return confirm('Reset all dropdown lists to defaults? Custom options will be removed.');">
            <?= csrfField() ?>
            <input type="hidden" name="active_tab" value="dropdowns">
            <input type="hidden" name="customizer_action" value="reset_defaults">
            <input type="hidden" name="scope" value="dropdowns">
            <button type="submit" class="btn btn-outline-danger btn-sm">
                <i class="bi bi-arrow-counterclockwise me-1"></i> Reset Dropdowns
            </button>
        </form>
    </div>

    <div class="row g-3">
        <?php
        $dropdownGroups = [
            ['key' => 'loan_type', 'title' => 'Loan Types', 'placeholder' => 'e.g. Gold Loan', 'rows' => $loanTypeOptions],
            ['key' => 'login_mode', 'title' => 'Login Modes', 'placeholder' => 'e.g. PORTAL', 'rows' => $loginModeOptions],
        ];
        foreach ($dropdownGroups as $dg):
        ?>
        <div class="col-lg-6">
            <div class="crm-card h-100">
                <div class="card-header bg-white py-2 px-3 border-bottom d-flex justify-content-between align-items-center">
                    <span class="fw-semibold text-dark"><?= htmlspecialchars($dg['title'], ENT_QUOTES, 'UTF-8') ?></span>
                    <span class="badge bg-secondary-subtle text-secondary border"><?= count($dg['rows']) ?> options</span>
                </div>
                <div class="card-body p-3 border-bottom bg-light-subtle">
                    <form method="POST" class="row g-2 align-items-end">
                        <?= csrfField() ?>
                        <input type="hidden" name="active_tab" value="dropdowns">
                        <input type="hidden" name="customizer_action" value="save_dropdown">
                        <input type="hidden" name="dropdown_key" value="<?= htmlspecialchars($dg['key'], ENT_QUOTES, 'UTF-8') ?>">
                        <input type="hidden" name="is_active" value="1">
                        <div class="col">
                            <label class="form-label small text-muted mb-1">New Option</label>
                            <input type="text" name="option_value" class="form-control form-control-sm" maxlength="100" required placeholder="<?= htmlspecialchars($dg['placeholder'], ENT_QUOTES, 'UTF-8') ?>">
                        </div>
                        <div class="col-3">
                            <label class="form-label small text-muted mb-1">Order</label>
                            <input type="number" name="sort_order" class="form-control form-control-sm" value="<?= count($dg['rows']) + 1 ?>" min="0" max="999">
                        </div>
                        <div class="col-auto">
                            <button type="submit" class="btn btn-primary btn-sm">
                                <i class="bi bi-plus-lg"></i> Add
                            </button>
                        </div>
                    </form>
                </div>
                <div class="card-body p-0">
                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0 small">
                            <thead class="table-light">
                                <tr>
                                    <th class="text-center" style="width: 55px;">Order</th>
                                    <th>Option Value</th>
                                    <th>Origin</th>
                                    <th class="text-center">Status</th>
                                    <th class="text-end">Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($dg['rows'] as $opt):
                                    $isSystemOpt = (int)($opt['is_system'] ?? 0) === 1;
                                    $isActiveOpt = (int)($opt['is_active'] ?? 0) === 1;
                                ?>
                                <tr>
                                    <td class="text-center text-muted"><?= (int)$opt['sort_order'] ?></td>
                                    <td class="fw-semibold"><?= htmlspecialchars($opt['display_label'], ENT_QUOTES, 'UTF-8') ?></td>
                                    <td>
                                        <?php if ($isSystemOpt): ?>
                                            <span class="badge bg-secondary-subtle text-secondary border">System</span>
                                        <?php else: ?>
                                            <span class="badge bg-info-subtle text-info border">Custom</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-center">
                                        <?php if ($isActiveOpt): ?>
                                            <span class="badge bg-success-subtle text-success border">Active</span>
                                        <?php else: ?>
                                            <span class="badge bg-secondary-subtle text-secondary border">Inactive</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-end text-nowrap">
                                        <form method="POST" class="d-inline">
                                            <?= csrfField() ?>
                                            <input type="hidden" name="active_tab" value="dropdowns">
                                            <input type="hidden" name="customizer_action" value="save_dropdown">
                                            <input type="hidden" name="dropdown_key" value="<?= htmlspecialchars($dg['key'], ENT_QUOTES, 'UTF-8') ?>">
                                            <input type="hidden" name="option_value" value="<?= htmlspecialchars($opt['option_value'], ENT_QUOTES, 'UTF-8') ?>">
                                            <input type="hidden" name="display_label" value="<?= htmlspecialchars($opt['display_label'], ENT_QUOTES, 'UTF-8') ?>">
                                            <input type="hidden" name="sort_order" value="<?= (int)$opt['sort_order'] ?>">
                                            <?php if (!$isActiveOpt): ?>
                                                <input type="hidden" name="is_active" value="1">
                                            <?php endif; ?>
                                            <button type="submit" class="btn btn-sm btn-outline-secondary px-2 py-1" title="<?= $isActiveOpt ? 'Disable' : 'Enable' ?>">
                                                <i class="bi <?= $isActiveOpt ? 'bi-pause-circle' : 'bi-play-circle' ?>"></i>
                                            </button>
                                        </form>
                                        <?php if (!$isSystemOpt): ?>
                                        <form method="POST" class="d-inline" onsubmit="return confirm('Delete option «<?= htmlspecialchars($opt['display_label'], ENT_QUOTES, 'UTF-8') ?>»?');">
                                            <?= csrfField() ?>
                                            <input type="hidden" name="active_tab" value="dropdowns">
                                            <input type="hidden" name="customizer_action" value="delete_dropdown">
                                            <input type="hidden" name="option_id" value="<?= (int)$opt['id'] ?>">
                                            <button type="submit" class="btn btn-sm btn-outline-danger px-2 py-1" title="Delete option">
                                                <i class="bi bi-trash"></i>
                                            </button>
                                        </form>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>

</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    const addLabel = document.getElementById('addColLabel');
    const addKey = document.getElementById('addColKey');
    const addType = document.getElementById('addColType');
    const addOptionsWrap = document.getElementById('addColOptionsWrap');
    let keyManuallyEdited = false;

    if (addKey) {
        addKey.addEventListener('input', function () {
            keyManuallyEdited = addKey.value.trim() !== '';
        });
    }
    if (addLabel && addKey) {
        addLabel.addEventListener('input', function () {
            if (!keyManuallyEdited) {
                addKey.value = addLabel.value
                    .toLowerCase()
                    .trim()
                    .replace(/[^a-z0-9]+/g, '_')
                    .replace(/^_+|_+$/g, '');
            }
        });
    }
    if (addType && addOptionsWrap) {
        const syncAddOptions = function () {
            addOptionsWrap.classList.toggle('d-none', addType.value !== 'select');
        };
        addType.addEventListener('change', syncAddOptions);
        syncAddOptions();
    }

    const editColModalEl = document.getElementById('editColumnModal');
    const editType = document.getElementById('editColType');
    const editOptionsWrap = document.getElementById('editColOptionsWrap');
    if (editType && editOptionsWrap) {
        editType.addEventListener('change', function () {
            editOptionsWrap.classList.toggle('d-none', editType.value !== 'select');
        });
    }

    document.querySelectorAll('.edit-column-btn').forEach(function (btn) {
        btn.addEventListener('click', function () {
            document.getElementById('editColId').value = btn.dataset.id || '0';
            document.getElementById('editColKey').value = btn.dataset.key || '';
            document.getElementById('editColLabel').value = btn.dataset.label || '';
            document.getElementById('editColSort').value = btn.dataset.sort || '0';
            document.getElementById('editColOptions').value = btn.dataset.options || '';
            document.getElementById('editColVisible').checked = btn.dataset.visible === '1';
            document.getElementById('editColSheet').checked = btn.dataset.sheet === '1';
            document.getElementById('editColForm').checked = btn.dataset.form === '1';
            for (const option of document.getElementById('editRequiredStages').options) option.selected = btn.dataset.stages.split(',').includes(option.value);
            document.getElementById('editColRequired').checked = btn.dataset.required === '1';

            const isSystem = btn.dataset.system === '1';
            editType.value = btn.dataset.type || 'text';
            editType.disabled = isSystem;
            editOptionsWrap.classList.toggle('d-none', editType.value !== 'select' || isSystem);

            bootstrap.Modal.getOrCreateInstance(editColModalEl).show();
        });
    });

    const editStageModalEl = document.getElementById('editStageModal');
    document.querySelectorAll('.edit-stage-btn').forEach(function (btn) {
        btn.addEventListener('click', function () {
            document.getElementById('editStageId').value = btn.dataset.id || '0';
            document.getElementById('editStageKey').value = (btn.dataset.board ? btn.dataset.board.toUpperCase() + ' / ' : '') + (btn.dataset.key || '');
            document.getElementById('editStageLabel').value = btn.dataset.label || '';
            document.getElementById('editStageColor').value = btn.dataset.color || '#64748B';
            document.getElementById('editStageIcon').value = btn.dataset.icon || 'bi-circle';
            document.getElementById('editStageBadge').value = btn.dataset.badge || 'bg-secondary';
            document.getElementById('editStageDesc').value = btn.dataset.desc || '';
            document.getElementById('editStageSort').value = btn.dataset.sort || '0';
            document.getElementById('editStageActive').checked = btn.dataset.active === '1';

            bootstrap.Modal.getOrCreateInstance(editStageModalEl).show();
        });
    });
});
</script>

<?php include __DIR__ . '/../../php_scripts/footer.php'; ?>
