<?php
require_once __DIR__.'/php_scripts/auth.php';
$pageTitle='Notifications';
include __DIR__.'/php_scripts/header.php';
?>
<link rel="stylesheet" href="<?= url('assets/css/notifications.css') ?>?v=2">
<section class="notice-shell" id="crmInbox">
    <div class="notice-heading"><h1 class="mb-0">Notifications</h1>
    <?php if (isManager() || isAdmin() || isSuperAdmin()): ?><a class="btn btn-outline-primary" href="<?= url('announcements.php') ?>">Manage announcements</a><?php endif; ?></div>
    <div class="notice-panel"><div class="notice-toolbar">
    <select id="noticeView" class="form-select w-auto" aria-label="Inbox view"><option value="">Inbox</option><option value="unread">Unread</option><option value="archived">Archived</option></select>
    <select id="noticeCategory" class="form-select w-auto" aria-label="Category"><option value="">All categories</option>
    <?php foreach (['profile'=>'Profile','lead'=>'Leads','followup'=>'Follow-ups','announcement'=>'Announcements','performance'=>'Performance','calling_inventory'=>'Unused calling data','database'=>'Calling database'] as $key=>$label):
        if ($key === 'database' && (!(isAdmin() || isSuperAdmin()) || !can('manage_database'))) continue;
        if ($key === 'calling_inventory' && !in_array(USER_ROLE, ['Manager', 'Admin', 'Super Admin'], true)) continue;
    ?>
    <option value="<?= $key ?>"><?= $label ?></option><?php endforeach; ?></select>
    <button id="noticeReadAll" class="btn btn-link ms-auto">Mark all as read</button></div>
    <div id="noticeList" class="list-group list-group-flush" aria-live="polite"></div>
    <div class="notice-footer"><button class="btn btn-outline-secondary btn-sm" id="noticePrevious">Previous</button><span id="noticeRange"></span><button class="btn btn-outline-secondary btn-sm" id="noticeNext">Next</button></div>
    </div>
</section>
<?php include __DIR__.'/php_scripts/footer.php'; ?>
