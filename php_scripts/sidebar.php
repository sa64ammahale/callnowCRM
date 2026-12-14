<?php
if (!defined('APP_BASE')) { return; }

if (!isset($appLogoUrl)) { $appLogoUrl = ''; }

$current = basename($_SERVER['SCRIPT_NAME']);

function navActive($patterns) {
    global $current;
    foreach ($patterns as $p) {
        if ($current === $p || strpos($current, $p) !== false) return true;
    }
    return false;
}

$isWorkspaceActive = navActive(['dashboard.php', 'profile.php', 'notifications.php', 'announcements.php']);
$isLeadsActive     = navActive(['sales_leads.php', 'lead_sheet.php', 'lead_pipeline.php', 'lead_view.php', 'leads_dashboard.php', 'lead_insert.php', 'lead_list.php', 'leads_reports.php']);
$isDataActive      = navActive(['data_management_main.php', 'data_management_temporary.php', 'upload_data.php', 'add_single_number.php', 'add_update_status.php', 'ViewDND.php', 'download_bach.php']);
$isReportsActive   = navActive(['call_history.php', 'Reports.php', 'manage_activity.php']);
$isUsersActive     = navActive(['users_view.php', 'users_add.php', 'teams_dashboard.php', 'team_members.php']);
$isSettingsActive   = navActive(['settings.php', 'leads_customizer.php', 'api_settings.php', 'data_protection.php']);
$isConnectorsActive = navActive(['connector_files.php', 'connector_accounts.php', 'connector_account.php', 'connector_lead.php', 'connector_history.php']);
$canOpenConnectors = (function_exists('isConnector') && isConnector())
    || (function_exists('isAdmin') && isAdmin())
    || (isset($link) && function_exists('userHasConnectorSeat') && userHasConnectorSeat($link, (int)USER_ID, (string)USER_ROLE));
$dpdpRole = function_exists('getNormalizedRole') ? getNormalizedRole((string)(defined('USER_ROLE') ? USER_ROLE : '')) : '';
$canDpdpDesk = in_array($dpdpRole, ['Super Admin', 'Admin', 'Manager', 'Supervisor', 'Back Office'], true);
$isAdminControlActive = navActive(['permissions_manager.php', 'super_admin_panel.php']);

if (!$isWorkspaceActive && !$isLeadsActive && !$isDataActive && !$isReportsActive && !$isUsersActive && !$isSettingsActive && !$isAdminControlActive && !$isConnectorsActive) {
    $isWorkspaceActive = true;
}
?>
<aside class="app-sidebar" id="appSidebar">
    <a class="app-sidebar-brand" href="<?= url('dashboard.php') ?>">
        <?php if ($appLogoUrl): ?>
            <span class="brand-mark"><img src="<?= htmlspecialchars($appLogoUrl, ENT_QUOTES, 'UTF-8') ?>" alt="Logo" class="brand-logo-img"></span>
        <?php else: ?>
            <span class="brand-mark" aria-hidden="true">
                <span class="brand-call-ring" aria-hidden="true"></span>
                <i class="bi bi-telephone-fill brand-call-glyph" aria-hidden="true"></i>
            </span>
        <?php endif; ?>
        <div class="brand-title-wrap">
            <span class="brand-text">CallNow <span class="flux-gradient-text">CRM</span></span>
            <span class="brand-workspace-pill">Workspace</span>
        </div>
    </a>

    <nav class="app-sidebar-nav">
        <!-- 1. Main / Workspace Section -->
        <div class="app-sidebar-section <?= $isWorkspaceActive ? 'is-open is-active' : 'is-collapsed' ?>" data-section="workspace">
            <button type="button" class="app-sidebar-section-header" onclick="toggleSidebarSection(this, event)" title="Workspace" aria-expanded="<?= $isWorkspaceActive ? 'true' : 'false' ?>">
                <div class="app-sidebar-section-header-left">
                    <i class="bi bi-speedometer2 section-icon"></i>
                    <span class="app-sidebar-section-label">Workspace</span>
                </div>
                <i class="bi bi-chevron-down section-caret"></i>
            </button>
            <div class="app-sidebar-section-collapse">
                <div class="app-sidebar-section-links">
                    <a class="app-sidebar-link <?= navActive(['dashboard.php']) ? 'active' : '' ?>" href="<?= url('dashboard.php') ?>" title="Sales & Calling Dashboard">
                        <i class="bi bi-grid-1x2 co-blue"></i>
                        <span class="link-text">Dashboard</span>
                    </a>
                    <a class="app-sidebar-link <?= navActive(['notifications.php','announcements.php']) ? 'active' : '' ?>" href="<?= url('notifications.php') ?>"><i class="bi bi-bell co-purple"></i><span class="link-text">Notifications</span></a>
                    <a class="app-sidebar-link <?= navActive(['profile.php']) ? 'active' : '' ?>" href="<?= url('profile.php') ?>" title="User Profile">
                        <i class="bi bi-person-badge co-amber"></i>
                        <span class="link-text">My Profile</span>
                    </a>
                </div>
            </div>
        </div>

        <?php if ($canOpenConnectors): ?>
        <?php
            $canManageConnectorAccounts = function_exists('viewerCanSeeAllConnectors')
                && viewerCanSeeAllConnectors((string)(defined('USER_ROLE') ? USER_ROLE : ''), (int)(defined('USER_ID') ? USER_ID : 0));
            $connectorNavId = isset($connectorNavId) ? (int)$connectorNavId : (int)($_GET['connector_id'] ?? 0);
            if (function_exists('isConnector') && isConnector()) {
                $connectorNavId = (int)USER_ID;
            }
            $connectorQs = $connectorNavId > 0 ? ('?connector_id=' . $connectorNavId) : '';
            $connectorMark = isset($connectorNavCurrent) ? (string)$connectorNavCurrent : $current;
        ?>
        <div class="app-sidebar-section <?= $isConnectorsActive ? 'is-open is-active' : 'is-collapsed' ?>" data-section="connectors">
            <button type="button" class="app-sidebar-section-header" onclick="toggleSidebarSection(this, event)" title="Connectors" aria-expanded="<?= $isConnectorsActive ? 'true' : 'false' ?>">
                <div class="app-sidebar-section-header-left">
                    <i class="bi bi-person-badge section-icon"></i>
                    <span class="app-sidebar-section-label">Connectors</span>
                </div>
                <i class="bi bi-chevron-down section-caret"></i>
            </button>
            <div class="app-sidebar-section-collapse">
                <div class="app-sidebar-section-links">
                    <?php if ($canManageConnectorAccounts): ?>
                    <a class="app-sidebar-link <?= in_array($connectorMark, ['connector_accounts.php', 'connector_account.php'], true) ? 'active' : '' ?>" href="<?= url('modules/connectors/connector_accounts.php') ?>" title="Connector accounts">
                        <i class="bi bi-people co-amber"></i>
                        <span class="link-text">Accounts</span>
                    </a>
                    <?php endif; ?>
                    <a class="app-sidebar-link <?= $connectorMark === 'connector_files.php' ? 'active' : '' ?>" href="<?= url('modules/connectors/connector_files.php') . $connectorQs ?>" title="Connector files">
                        <i class="bi bi-folder2-open co-blue"></i>
                        <span class="link-text">Files</span>
                    </a>
                    <a class="app-sidebar-link <?= $connectorMark === 'connector_lead.php' ? 'active' : '' ?>" href="<?= url('modules/connectors/connector_lead.php') . $connectorQs ?>" title="Add a connector lead">
                        <i class="bi bi-file-earmark-plus co-purple"></i>
                        <span class="link-text">Add lead</span>
                    </a>
                    <a class="app-sidebar-link <?= $connectorMark === 'connector_history.php' ? 'active' : '' ?>" href="<?= url('modules/connectors/connector_history.php') . $connectorQs ?>" title="File history">
                        <i class="bi bi-clock-history co-teal"></i>
                        <span class="link-text">File history</span>
                    </a>
                </div>
            </div>
        </div>
        <?php endif; ?>

        <!-- 2. Leads & Pipeline Section -->
        <?php if (can('view_sales_leads') || can('view_login_sheet') || can('view_leads_reports') || can('view_reports')): ?>
        <div class="app-sidebar-section <?= $isLeadsActive ? 'is-open is-active' : 'is-collapsed' ?>" data-section="leads">
            <button type="button" class="app-sidebar-section-header" onclick="toggleSidebarSection(this, event)" title="Leads &amp; Pipeline" aria-expanded="<?= $isLeadsActive ? 'true' : 'false' ?>">
                <div class="app-sidebar-section-header-left">
                    <i class="bi bi-kanban section-icon"></i>
                    <span class="app-sidebar-section-label">Leads &amp; Pipeline</span>
                </div>
                <i class="bi bi-chevron-down section-caret"></i>
            </button>
            <div class="app-sidebar-section-collapse">
                <div class="app-sidebar-section-links">
                    <?php if (can('view_sales_leads')): ?>
                    <a class="app-sidebar-link <?= navActive(['sales_leads.php']) ? 'active' : '' ?>" href="<?= url('modules/leads/sales_leads.php') ?>" title="Sales Leads">
                        <i class="bi bi-person-lines-fill co-purple"></i>
                        <span class="link-text">Sales Leads</span>
                    </a>
                    <?php endif; ?>
                    <?php if (can('view_login_sheet')): ?>
                    <a class="app-sidebar-link <?= navActive(['lead_sheet.php', 'lead_list.php', 'leads_dashboard.php']) ? 'active' : '' ?>" href="<?= url('modules/leads/lead_sheet.php') ?>" title="Login Entry Sheet">
                        <i class="bi bi-file-earmark-spreadsheet co-blue"></i>
                        <span class="link-text">Login Entry Sheet</span>
                    </a>
                    <?php endif; ?>
                    <?php if (can('view_leads_reports') || can('view_reports')): ?>
                    <a class="app-sidebar-link <?= navActive(['leads_reports.php']) ? 'active' : '' ?>" href="<?= url('modules/leads/leads_reports.php') ?>" title="Leads Reports">
                        <i class="bi bi-bar-chart-line co-green"></i>
                        <span class="link-text">Leads Reports</span>
                    </a>
                    <?php endif; ?>
                    <?php if (can('manage_leads') && (can('view_sales_leads') || can('view_login_sheet'))): ?>
                    <a class="app-sidebar-link <?= navActive(['lead_view.php', 'lead_insert.php']) ? 'active' : '' ?>" href="<?= url('modules/leads/lead_view.php') ?>" title="Add New Lead">
                        <i class="bi bi-plus-circle co-teal"></i>
                        <span class="link-text">+ Add New Lead</span>
                    </a>
                    <?php endif; ?>
                </div>
            </div>
        </div>
        <?php endif; ?>

        <!-- 3. Database Management Section -->
        <?php if (can('manage_database') || can('upload_data') || can('export_db')): ?>
        <div class="app-sidebar-section <?= $isDataActive ? 'is-open is-active' : 'is-collapsed' ?>" data-section="database">
            <button type="button" class="app-sidebar-section-header" onclick="toggleSidebarSection(this, event)" title="Data Management" aria-expanded="<?= $isDataActive ? 'true' : 'false' ?>">
                <div class="app-sidebar-section-header-left">
                    <i class="bi bi-database section-icon"></i>
                    <span class="app-sidebar-section-label">Data Management</span>
                </div>
                <i class="bi bi-chevron-down section-caret"></i>
            </button>
            <div class="app-sidebar-section-collapse">
                <div class="app-sidebar-section-links">
                    <?php if (can('manage_database')): ?>
                    <a class="app-sidebar-link <?= navActive(['data_management_main.php']) ? 'active' : '' ?>" href="<?= url('modules/database/data_management_main.php') ?>" title="Main Customer Database">
                        <i class="bi bi-database co-blue"></i>
                        <span class="link-text">Main DB</span>
                    </a>
                    <a class="app-sidebar-link <?= navActive(['data_management_temporary.php']) ? 'active' : '' ?>" href="<?= url('modules/database/data_management_temporary.php') ?>" title="Temporary Telecalling Database">
                        <i class="bi bi-table co-teal"></i>
                        <span class="link-text">Temporary DB</span>
                    </a>
                    <?php endif; ?>
                    <?php if (can('upload_data')): ?>
                    <a class="app-sidebar-link <?= navActive(['upload_data.php']) ? 'active' : '' ?>" href="<?= url('modules/database/upload_data.php') ?>" title="Upload CSV Data">
                        <i class="bi bi-cloud-arrow-up co-orange"></i>
                        <span class="link-text">Upload Data</span>
                    </a>
                    <?php endif; ?>
                    <?php if (can('manage_database')): ?>
                    <a class="app-sidebar-link <?= navActive(['add_single_number.php']) ? 'active' : '' ?>" href="<?= url('modules/database/add_single_number.php') ?>" title="Add Single Number">
                        <i class="bi bi-telephone-plus co-green"></i>
                        <span class="link-text">Add Single Number</span>
                    </a>
                    <a class="app-sidebar-link <?= navActive(['add_update_status.php']) ? 'active' : '' ?>" href="<?= url('modules/database/add_update_status.php') ?>" title="Batch Update Status">
                        <i class="bi bi-arrow-repeat co-amber"></i>
                        <span class="link-text">Add / Update Status</span>
                    </a>
                    <a class="app-sidebar-link <?= navActive(['ViewDND.php']) ? 'active' : '' ?>" href="<?= url('modules/database/ViewDND.php') ?>" title="DND Numbers Registry">
                        <i class="bi bi-slash-circle co-pink"></i>
                        <span class="link-text">DND Numbers</span>
                    </a>
                    <?php endif; ?>
                    <?php if (can('export_db')): ?>
                    <a class="app-sidebar-link <?= navActive(['download_bach.php']) ? 'active' : '' ?>" href="<?= url('modules/database/maindatabase_ajax/download_bach.php') ?>" title="Export Full Database">
                        <i class="bi bi-cloud-arrow-down co-blue"></i>
                        <span class="link-text">Export Database</span>
                    </a>
                    <?php endif; ?>
                </div>
            </div>
        </div>
        <?php endif; ?>

        <!-- 4. Activities & Reports Section -->
        <?php if (can('view_reports') || can('view_activity')): ?>
        <div class="app-sidebar-section <?= $isReportsActive ? 'is-open is-active' : 'is-collapsed' ?>" data-section="reports">
            <button type="button" class="app-sidebar-section-header" onclick="toggleSidebarSection(this, event)" title="Activities &amp; Reports" aria-expanded="<?= $isReportsActive ? 'true' : 'false' ?>">
                <div class="app-sidebar-section-header-left">
                    <i class="bi bi-graph-up section-icon"></i>
                    <span class="app-sidebar-section-label">Activities &amp; Reports</span>
                </div>
                <i class="bi bi-chevron-down section-caret"></i>
            </button>
            <div class="app-sidebar-section-collapse">
                <div class="app-sidebar-section-links">
                    <?php if (can('view_reports')): ?>
                    <a class="app-sidebar-link <?= navActive(['Reports.php']) ? 'active' : '' ?>" href="<?= url('modules/logs/Reports.php') ?>" title="Performance & Disposition Reports">
                        <i class="bi bi-graph-up-arrow co-orange"></i>
                        <span class="link-text">Call Reports</span>
                    </a>
                    <a class="app-sidebar-link <?= navActive(['call_history.php']) ? 'active' : '' ?>" href="<?= url('modules/logs/call_history.php') ?>" title="Real-time Call Logs">
                        <i class="bi bi-telephone-inbound co-green"></i>
                        <span class="link-text">Call History</span>
                    </a>
                    <?php endif; ?>
                    <?php if (can('view_activity')): ?>
                    <a class="app-sidebar-link <?= navActive(['manage_activity.php']) ? 'active' : '' ?>" href="<?= url('modules/logs/manage_activity.php') ?>" title="System Audit Logs">
                        <i class="bi bi-clock-history co-purple"></i>
                        <span class="link-text">Activity Log</span>
                    </a>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <?php endif; ?>

        <!-- 5. Users & Teams Section -->
        <?php if (can('manage_users') || can('manage_teams')): ?>
        <div class="app-sidebar-section <?= $isUsersActive ? 'is-open is-active' : 'is-collapsed' ?>" data-section="users">
            <button type="button" class="app-sidebar-section-header" onclick="toggleSidebarSection(this, event)" title="Users &amp; Teams" aria-expanded="<?= $isUsersActive ? 'true' : 'false' ?>">
                <div class="app-sidebar-section-header-left">
                    <i class="bi bi-people section-icon"></i>
                    <span class="app-sidebar-section-label">Users &amp; Teams</span>
                </div>
                <i class="bi bi-chevron-down section-caret"></i>
            </button>
            <div class="app-sidebar-section-collapse">
                <div class="app-sidebar-section-links">
                    <?php if (can('manage_users')): ?>
                    <a class="app-sidebar-link <?= navActive(['users_view.php']) ? 'active' : '' ?>" href="<?= url('modules/users/users_view.php') ?>" title="Users Directory">
                        <i class="bi bi-people co-purple"></i>
                        <span class="link-text">Users</span>
                    </a>
                    <a class="app-sidebar-link <?= navActive(['users_add.php']) ? 'active' : '' ?>" href="<?= url('modules/users/users_add.php') ?>" title="Add New User">
                        <i class="bi bi-person-plus co-blue"></i>
                        <span class="link-text">Add User</span>
                    </a>
                    <?php endif; ?>
                    <?php if (can('manage_teams')): ?>
                    <a class="app-sidebar-link <?= navActive(['teams_dashboard.php']) ? 'active' : '' ?>" href="<?= url('modules/users/teams_dashboard.php') ?>" title="Teams Overview">
                        <i class="bi bi-diagram-3 co-teal"></i>
                        <span class="link-text">Teams</span>
                    </a>
                    <a class="app-sidebar-link <?= navActive(['team_members.php']) ? 'active' : '' ?>" href="<?= url('modules/users/team_members.php') ?>" title="Team Members Assignment">
                        <i class="bi bi-person-check co-green"></i>
                        <span class="link-text">Team Members</span>
                    </a>
                    <?php endif; ?>
                </div>
            </div>
        </div>
        <?php endif; ?>

        <!-- 6a. Settings Section -->
        <?php if (can('manage_api') || can('manage_settings') || isAdmin() || isManager() || $canDpdpDesk): ?>
        <div class="app-sidebar-section <?= $isSettingsActive ? 'is-open is-active' : 'is-collapsed' ?>" data-section="settings">
            <button type="button" class="app-sidebar-section-header" onclick="toggleSidebarSection(this, event)" title="Settings" aria-expanded="<?= $isSettingsActive ? 'true' : 'false' ?>">
                <div class="app-sidebar-section-header-left">
                    <i class="bi bi-gear section-icon"></i>
                    <span class="app-sidebar-section-label">Settings</span>
                </div>
                <i class="bi bi-chevron-down section-caret"></i>
            </button>
            <div class="app-sidebar-section-collapse">
                <div class="app-sidebar-section-links">
                    <?php if (can('manage_settings')): ?>
                    <a class="app-sidebar-link <?= navActive(['settings.php']) ? 'active' : '' ?>" href="<?= url('modules/settings/settings.php') ?>" title="System Settings">
                        <i class="bi bi-gear co-slate"></i>
                        <span class="link-text">Settings</span>
                    </a>
                    <?php endif; ?>
                    <?php if (can('manage_api')): ?>
                    <a class="app-sidebar-link <?= navActive(['api_settings.php']) ? 'active' : '' ?>" href="<?= url('modules/settings/api_settings.php') ?>" title="API Access">
                        <i class="bi bi-key co-blue"></i>
                        <span class="link-text">API Access</span>
                    </a>
                    <?php endif; ?>
                    <?php if (can('manage_settings') || isManager() || isAdmin()): ?>
                    <a class="app-sidebar-link <?= navActive(['leads_customizer.php']) ? 'active' : '' ?>" href="<?= url('modules/settings/leads_customizer.php') ?>" title="Leads Customizer">
                        <i class="bi bi-sliders co-purple"></i>
                        <span class="link-text">Leads Customizer</span>
                    </a>
                    <?php endif; ?>
                    <?php if ($canDpdpDesk): ?>
                    <a class="app-sidebar-link <?= navActive(['data_protection.php']) ? 'active' : '' ?>" href="<?= url('modules/settings/data_protection.php') ?>" title="Data Protection">
                        <i class="bi bi-shield-check co-green"></i>
                        <span class="link-text">Data Protection</span>
                    </a>
                    <?php endif; ?>
                </div>
            </div>
        </div>
        <?php endif; ?>

        <!-- 6b. Admin Control Section -->
        <?php if ((can('manage_settings') && isAdmin()) || isSuperAdmin()): ?>
        <div class="app-sidebar-section <?= $isAdminControlActive ? 'is-open is-active' : 'is-collapsed' ?>" data-section="admin_control">
            <button type="button" class="app-sidebar-section-header" onclick="toggleSidebarSection(this, event)" title="Admin Control" aria-expanded="<?= $isAdminControlActive ? 'true' : 'false' ?>">
                <div class="app-sidebar-section-header-left">
                    <i class="bi bi-shield-lock section-icon"></i>
                    <span class="app-sidebar-section-label">Admin Control</span>
                </div>
                <i class="bi bi-chevron-down section-caret"></i>
            </button>
            <div class="app-sidebar-section-collapse">
                <div class="app-sidebar-section-links">
                    <?php if (can('manage_settings') && (isAdmin() || isSuperAdmin())): ?>
                    <a class="app-sidebar-link <?= navActive(['permissions_manager.php']) ? 'active' : '' ?>" href="<?= url('modules/settings/permissions_manager.php') ?>" title="Access Control Matrix">
                        <i class="bi bi-shield-lock co-blue"></i>
                        <span class="link-text">Access Control</span>
                    </a>
                    <?php endif; ?>
                    <?php if (isSuperAdmin()): ?>
                    <a class="app-sidebar-link <?= navActive(['super_admin_panel.php']) ? 'active' : '' ?>" href="<?= url('modules/settings/super_admin_panel.php') ?>" title="Super Admin Panel">
                        <i class="bi bi-shield-shaded co-purple"></i>
                        <span class="link-text">Super Admin</span>
                    </a>
                    <?php endif; ?>
                </div>
            </div>
        </div>
        <?php endif; ?>
    </nav>

    <div class="app-sidebar-footer">
        <a class="app-sidebar-link" href="<?= url('profile.php') ?>" title="My Profile">
            <i class="bi bi-person-circle co-blue"></i>
            <span class="link-text"><?= htmlspecialchars($_SESSION['name'] ?? 'Account', ENT_QUOTES, 'UTF-8') ?></span>
        </a>
        <a class="app-sidebar-link text-danger" href="<?= url('logout.php') ?>" title="Logout">
            <i class="bi bi-box-arrow-right co-pink"></i>
            <span class="link-text">Logout</span>
        </a>
    </div>
</aside>

<script>
window.toggleSidebarSection = function(btn, e) {
    if (e) {
        try { e.preventDefault(); e.stopPropagation(); } catch(err) {}
    }
    if (!btn) return;

    // If sidebar rail was collapsed, expand it so all menu titles and sub-links are visible
    if (document.body.getAttribute('data-sidebar') === 'collapsed') {
        document.body.setAttribute('data-sidebar', 'expanded');
        try { localStorage.setItem('callnow-sidebar', 'expanded'); } catch(err) {}
    }

    var section = btn.closest('.app-sidebar-section');
    if (!section) return;

    var isCurrentlyOpen = section.classList.contains('is-open');

    // Accordion: close all other sections
    var allSections = document.querySelectorAll('.app-sidebar-section');
    allSections.forEach(function(s) {
        if (s !== section) {
            s.classList.remove('is-open');
            s.classList.add('is-collapsed');
            var h = s.querySelector('.app-sidebar-section-header');
            if (h) h.setAttribute('aria-expanded', 'false');
            var c = s.querySelector('.app-sidebar-section-collapse');
            if (c) c.style.setProperty('display', 'none', 'important');
        }
    });

    // Toggle clicked section
    var collapse = section.querySelector('.app-sidebar-section-collapse');
    if (isCurrentlyOpen) {
        section.classList.remove('is-open');
        section.classList.add('is-collapsed');
        btn.setAttribute('aria-expanded', 'false');
        if (collapse) collapse.style.setProperty('display', 'none', 'important');
    } else {
        section.classList.remove('is-collapsed');
        section.classList.add('is-open');
        btn.setAttribute('aria-expanded', 'true');
        if (collapse) collapse.style.setProperty('display', 'block', 'important');
    }
};
</script>
