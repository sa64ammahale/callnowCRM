<?php

if (basename($_SERVER['SCRIPT_NAME'] ?? '') === '_context.php') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../../php_scripts/auth.php';

$viewerId = (int)USER_ID;
$viewerRole = (string)USER_ROLE;
$canManageAccounts = viewerCanSeeAllConnectors($viewerRole, $viewerId);
$visible = connectorUserOptions($link, $viewerId, $viewerRole);

if ($visible === [] && !$canManageAccounts && !(function_exists('isConnector') && isConnector())) {
    http_response_code(403);
    exit('You do not have permission to open connector files.');
}

$switchList = [];
if ($canManageAccounts) {
    foreach (listConnectorAccounts($link) as $row) {
        $switchList[] = [
            'ID' => (int)$row['user_id'],
            'NAME' => (string)$row['NAME'],
            'STATUS' => (string)$row['STATUS'],
        ];
    }
} else {
    foreach ($visible as $row) {
        $switchList[] = [
            'ID' => (int)$row['ID'],
            'NAME' => (string)$row['NAME'],
            'STATUS' => 'Active',
        ];
    }
}

$connectorId = (int)($_GET['connector_id'] ?? $_POST['connector_id'] ?? 0);
if (function_exists('isConnector') && isConnector()) {
    $connectorId = $viewerId;
}
if ($connectorId > 0 && !canViewConnector($link, $connectorId, $viewerId, $viewerRole)) {
    http_response_code(403);
    exit('You do not have permission to open this connector.');
}
if ($connectorId <= 0 && count($switchList) === 1) {
    $connectorId = (int)$switchList[0]['ID'];
}

function connectorEsc($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function connectorPageUrl(string $page, array $query = []): string
{
    $page = basename($page);
    $allowed = [
        'connector_files.php',
        'connector_accounts.php',
        'connector_account.php',
        'connector_lead.php',
        'connector_history.php',
    ];
    if (!in_array($page, $allowed, true)) {
        $page = 'connector_files.php';
    }
    $clean = [];
    foreach ($query as $key => $value) {
        if ($value === null || $value === '') {
            continue;
        }
        $clean[$key] = $value;
    }
    $base = url('modules/connectors/' . $page);
    return $clean === [] ? $base : $base . '?' . http_build_query($clean);
}

function connectorSelectedName(array $switchList, int $connectorId): string
{
    foreach ($switchList as $row) {
        if ((int)$row['ID'] === $connectorId) {
            return (string)$row['NAME'];
        }
    }
    return '';
}

function connectorFormatWhen(string $raw): string
{
    $raw = trim($raw);
    if ($raw === '') {
        return '—';
    }
    $ts = strtotime($raw);
    if ($ts === false) {
        return $raw;
    }
    return date('d M Y, h:i A', $ts);
}

function connectorClip(string $text, int $len = 72): string
{
    $text = trim(preg_replace('/\s+/', ' ', $text) ?? '');
    if ($text === '') {
        return '—';
    }
    if (mb_strlen($text) <= $len) {
        return $text;
    }
    return rtrim(mb_substr($text, 0, $len - 1)) . '…';
}

function connectorStatusClass(string $status): string
{
    return match ($status) {
        'Active' => 'success',
        'Suspended' => 'danger',
        default => 'secondary',
    };
}

function connectorStageClass(string $stage): string
{
    return match ($stage) {
        'DISBURSED' => 'success',
        'REJECT' => 'danger',
        'LOGIN_QUEUE', 'LOGIN', 'SANCTIONED' => 'primary',
        'HOLD', 'PENDING', 'REWORK' => 'warning',
        'NEW' => 'secondary',
        default => 'info',
    };
}

function connectorAlert(string $message, string $type): void
{
    if ($message === '') {
        return;
    }
    if (!in_array($type, ['success', 'danger', 'warning', 'info'], true)) {
        $type = 'info';
    }
    echo '<div class="alert alert-' . $type . '">' . connectorEsc($message) . '</div>';
}

function connectorModuleHeader(string $crumb, string $title, string $subtitle, string $actionsHtml = '', int $navConnectorId = 0): void
{
    $filesUrl = connectorPageUrl('connector_files.php', $navConnectorId > 0 ? ['connector_id' => $navConnectorId] : []);
    echo '<div class="module-header d-flex justify-content-between align-items-start flex-wrap gap-2 mb-3">';
    echo '<div>';
    echo '<nav aria-label="breadcrumb"><ol class="breadcrumb mb-1">';
    echo '<li class="breadcrumb-item"><a href="' . connectorEsc(url('dashboard.php')) . '">Home</a></li>';
    echo '<li class="breadcrumb-item"><a href="' . connectorEsc($filesUrl) . '">Connectors</a></li>';
    echo '<li class="breadcrumb-item active" aria-current="page">' . connectorEsc($crumb) . '</li>';
    echo '</ol></nav>';
    echo '<h1 class="page-title mb-0">' . connectorEsc($title) . '</h1>';
    echo '<p class="text-muted small mb-0 mt-1">' . connectorEsc($subtitle) . '</p>';
    echo '</div>';
    if ($actionsHtml !== '') {
        echo '<div class="d-flex align-items-center gap-2 flex-wrap">' . $actionsHtml . '</div>';
    }
    echo '</div>';
}

function connectorSwitcher(array $switchList, int $connectorId, string $pageFile): void
{
    if (function_exists('isConnector') && isConnector()) {
        return;
    }
    if ($switchList === []) {
        return;
    }
    echo '<form method="get" action="' . connectorEsc(connectorPageUrl($pageFile)) . '" class="crm-filter-card mb-3">';
    echo '<div class="row g-2 align-items-end">';
    echo '<div class="col-md-6 col-lg-4">';
    echo '<label class="form-label" for="connector_id">Connector</label>';
    echo '<select class="form-select" id="connector_id" name="connector_id" onchange="this.form.submit()">';
    echo '<option value="">Select a connector</option>';
    foreach ($switchList as $row) {
        $id = (int)$row['ID'];
        $label = (string)$row['NAME'];
        if (($row['STATUS'] ?? 'Active') !== 'Active') {
            $label .= ' (' . (string)$row['STATUS'] . ')';
        }
        $selected = $id === $connectorId ? ' selected' : '';
        echo '<option value="' . $id . '"' . $selected . '>' . connectorEsc($label) . '</option>';
    }
    echo '</select></div>';
    echo '<div class="col-auto"><button class="btn btn-outline-secondary" type="submit">Open</button></div>';
    echo '</div></form>';
}

function connectorEmptyState(string $title, string $body, string $actionHtml = ''): void
{
    echo '<div class="crm-card"><div class="card-body text-center py-5">';
    echo '<h2 class="h6">' . connectorEsc($title) . '</h2>';
    echo '<p class="text-muted mb-3">' . connectorEsc($body) . '</p>';
    if ($actionHtml !== '') {
        echo $actionHtml;
    }
    echo '</div></div>';
}
