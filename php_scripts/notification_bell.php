<div class="dropdown" id="crmNoticeBell" data-endpoint="<?= url('notifications_api.php') ?>" data-base="<?= htmlspecialchars(url(''), ENT_QUOTES, 'UTF-8') ?>" data-token="<?= htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8') ?>">
    <button type="button" class="app-topbar-icon-btn position-relative w-auto px-2 gap-1" title="Notifications" aria-expanded="false" data-bs-toggle="dropdown" aria-label="Notifications"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M18 8a6 6 0 0 0-12 0c0 7-3 8-3 10h18c0-2-3-3-3-10Z"/><path d="M10 21a2.3 2.3 0 0 0 4 0"/></svg><span class="d-none d-xl-inline small">Notifications</span><span id="noticeBadge" class="position-absolute top-0 start-100 translate-middle badge rounded-pill bg-danger" hidden></span></button>
    <div class="dropdown-menu dropdown-menu-end shadow p-2" style="width:min(22rem,90vw);max-height:70vh;overflow-y:auto">
        <strong class="dropdown-header">Notifications</strong><div id="noticePreview"></div>
        <a class="dropdown-item text-primary" href="<?= url('notifications.php') ?>">View all notifications</a>
    </div>
</div>
<script defer src="<?= url('assets/js/notifications.js') ?>?v=<?= filemtime(__DIR__ . '/../assets/js/notifications.js') ?>"></script>
