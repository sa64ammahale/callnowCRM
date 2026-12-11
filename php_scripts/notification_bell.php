<div class="dropdown" id="crmNoticeBell" data-endpoint="<?= url('php_scripts/notifications_api.php') ?>" data-base="<?= htmlspecialchars(url(''), ENT_QUOTES, 'UTF-8') ?>" data-token="<?= htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8') ?>">
    <button type="button" class="app-topbar-icon-btn position-relative" data-bs-toggle="dropdown" aria-label="Notifications"><i class="bi bi-bell"></i><span id="noticeBadge" class="position-absolute top-0 start-100 translate-middle badge rounded-pill bg-danger" hidden></span></button>
    <div class="dropdown-menu dropdown-menu-end shadow p-2" style="width:min(22rem,90vw);max-height:70vh;overflow-y:auto">
        <strong class="dropdown-header">Notifications</strong><div id="noticePreview"></div>
        <a class="dropdown-item text-primary" href="<?= url('notifications.php') ?>">View all notifications</a>
    </div>
</div>
<script defer src="<?= url('assets/js/notifications.js') ?>"></script>
