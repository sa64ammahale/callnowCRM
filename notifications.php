<?php
require_once __DIR__.'/php_scripts/auth.php';
$pageTitle='Notifications';
include __DIR__.'/php_scripts/header.php';
?>
<section class="container-fluid py-3" id="crmInbox">
    <div class="d-flex align-items-center justify-content-between gap-3 mb-3"><h1 class="h3 mb-0">Notifications</h1>
    <?php if (isManager() || isAdmin() || isSuperAdmin()): ?><a class="btn btn-outline-primary" href="<?= url('announcements.php') ?>">Manage announcements</a><?php endif; ?></div>
    <div class="card"><div class="card-header d-flex flex-wrap gap-2">
    <select id="noticeView" class="form-select w-auto" aria-label="Inbox view"><option value="">Inbox</option><option value="unread">Unread</option><option value="archived">Archived</option></select>
    <select id="noticeCategory" class="form-select w-auto" aria-label="Category"><option value="">All categories</option>
    <?php foreach (['profile'=>'Profile','lead'=>'Leads','followup'=>'Follow-ups','announcement'=>'Announcements','performance'=>'Performance','database'=>'Calling database'] as $key=>$label): if ($key==='database' && (!(isAdmin() || isSuperAdmin()) || !can('manage_database'))) continue; ?>
    <option value="<?= $key ?>"><?= $label ?></option><?php endforeach; ?></select>
    <button id="noticeReadAll" class="btn btn-link ms-auto">Mark all as read</button></div>
    <div id="noticeList" class="list-group list-group-flush" aria-live="polite"></div>
    <div class="card-footer d-flex justify-content-between"><button class="btn btn-outline-secondary btn-sm" id="noticePrevious">Previous</button><button class="btn btn-outline-secondary btn-sm" id="noticeNext">Next</button></div>
    </div>
</section>
<?php include __DIR__.'/php_scripts/footer.php'; ?>
