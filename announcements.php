<?php
require_once __DIR__.'/php_scripts/auth.php';
require_once __DIR__.'/php_scripts/notification_service.php';
requireRole(['Manager','Admin','Super Admin']);
ensureNotificationSchema($link);
$actor=noticeUser($link,USER_ID);
$branch = isSuperAdmin() ? (int)($_POST['branch']??$_GET['branch']??0) : (isAdmin() ? USER_ID : (int)$actor['admin_id']);
$branches=noticeRows($link,"SELECT ID,NAME FROM users WHERE ROLE='Admin' AND STATUS='Active' ORDER BY NAME");
$roles=['Officer','Supervisor','Manager','Back Office','Admin'];
$teams=noticeRows($link,'SELECT ID,NAME FROM teams WHERE admin_id=? ORDER BY NAME','i',[$branch]);
if (isManager()) {
    $allowed=getAuthorizedTeamIds($link,USER_ID,USER_ROLE,USER_TEAM_ID);
    $teams=array_filter($teams,fn($t)=>in_array((int)$t['ID'],$allowed,true));
}
function nh($v): string { return htmlspecialchars((string)$v,ENT_QUOTES,'UTF-8'); }
$error='';
if ($_SERVER['REQUEST_METHOD']==='POST') {
    try {
        if (!verifyCsrfToken($_POST['csrf_token']??'')) throw new DomainException('Invalid session token');
        if (!in_array($branch,array_map('intval',array_column($branches,'ID')),true)) throw new DomainException('Select an active branch.');
        $action=$_POST['action']??'';
        $link->begin_transaction();
        if ($action==='draft') {
            $title=trim($_POST['title']??''); $body=trim($_POST['body']??'');
            $role=$_POST['role']??''; $team=(int)($_POST['team']??0);
            $dbOnly=isset($_POST['database_only']); $urgent=isset($_POST['urgent']);
            $expires=trim($_POST['expires']??'') ?: null;
            if (!$title || !$body || mb_strlen($title)>150 || strlen($body)>12000 || ($expires && strtotime($expires)<=time())) throw new DomainException('Enter a title and message, and select a future expiry.');
            if (($role && !in_array($role,$roles,true)) || ($team && !in_array($team,array_map('intval',array_column($teams,'ID')),true)) || ($dbOnly && !noticeDatabaseAllowed($link,$actor))) throw new DomainException('Invalid audience.');
            noticeQuery($link,'INSERT INTO crm_announcements (author_id,branch_id,audience_role,team_id,title,body,urgent,database_only,expires_at) VALUES (?,?,?,?,?,?,?,?,?)','iisissiis',[USER_ID,$branch,$role,$team,$title,$body,$urgent,$dbOnly,$expires]);
        } else {
            $id=(int)($_POST['id']??0);
            $a=noticeRows($link,'SELECT * FROM crm_announcements WHERE id=? AND author_id=? AND branch_id=? FOR UPDATE','iii',[$id,USER_ID,$branch])[0]??null;
            if (!$a) throw new DomainException('Announcement unavailable.');
            if ($action==='publish' && $a['status']==='draft') {
                if ($a['expires_at'] && strtotime($a['expires_at'])<=time()) throw new DomainException('Draft has expired.');
                if ($a['urgent'] && empty($_POST['confirm'])) throw new DomainException('Confirm urgent publication.');
                $count=0;
                foreach (noticeRows($link,"SELECT ID,ROLE,TEAM_ID,admin_id FROM users WHERE STATUS='Active' AND (admin_id=? OR ID=?)",'ii',[$branch,$branch]) as $recipient) {
                    if (!noticeAudience($link,$a,$recipient)) continue;
                    noticePut($link,$recipient['ID'],'announcement:'.$id,'announcement',$id,$a['title'],$a['body'],(bool)$a['urgent']);
                    $count++;
                }
                if (!$count) throw new DomainException('There are no eligible recipients.');
                noticeQuery($link,"UPDATE crm_announcements SET status='published' WHERE id=?",'i',[$id]);
            } elseif ($action==='withdraw' && $a['status']==='published') {
                noticeQuery($link,"UPDATE crm_announcements SET status='withdrawn' WHERE id=?",'i',[$id]);
            } else throw new DomainException('Action unavailable.');
            logActivity($link,USER_ID,'UPDATE',ucfirst($action).' announcement #'.$id);
        }
        $link->commit();
        header('Location: '.url('announcements.php?branch='.$branch)); exit;
    } catch(Throwable $e) { $link->rollback(); $error = $e instanceof DomainException ? $e->getMessage() : 'Unable to save announcement.';
        if (!($e instanceof DomainException)) error_log('Announcement update failed: '.$e->getMessage()); }
}
$pageTitle='Manage announcements'; include __DIR__.'/php_scripts/header.php';
?>
<div class="container-fluid py-3"><a href="<?= url('notifications.php') ?>">Notifications</a><h1 class="h3 my-3">Manage announcements</h1>
<?php if ($error): ?><div class="alert alert-danger"><?= nh($error) ?></div><?php endif; ?>
<?php if(isSuperAdmin()): ?><form><label>Branch <select name="branch" class="form-select" onchange="this.form.submit()"><option value="">Select a branch</option><?php foreach($branches as $b): ?><option value="<?= (int)$b['ID'] ?>" <?= $b['ID']==$branch?'selected':'' ?>><?= nh($b['NAME']) ?></option><?php endforeach; ?></select></label></form><?php endif; ?>
<?php if ($branch): ?>
<form method="post" class="card card-body my-3"><?= csrfField() ?><input type="hidden" name="branch" value="<?= $branch ?>"><input type="hidden" name="action" value="draft">
<label>Title<input name="title" maxlength="150" required class="form-control mb-2"></label><label>Message<textarea required name="body" class="form-control mb-2" rows="3"></textarea></label>
<div class="d-flex flex-wrap gap-3 align-items-end"><label>Role<select class="form-select" name="role"><option value="">All eligible roles</option><?php foreach($roles as $r): ?><option><?= nh($r) ?></option><?php endforeach; ?></select></label>
<label>Team<select class="form-select" name="team"><option value="0">All eligible teams</option><?php foreach($teams as $t): ?><option value="<?= (int)$t['ID'] ?>"><?= nh($t['NAME']) ?></option><?php endforeach; ?></select></label>
<label>Expires (IST)<input type="datetime-local" class="form-control" name="expires"></label>
<label><input type="checkbox" name="urgent"> Urgent</label><?php if(noticeDatabaseAllowed($link,$actor)): ?><label><input type="checkbox" name="database_only"> Calling database</label><?php endif; ?><button class="btn btn-primary">Save draft</button></div></form>
<?php $pool=noticeRows($link,"SELECT ID,ROLE,TEAM_ID,admin_id FROM users WHERE STATUS='Active' AND (admin_id=? OR ID=?)",'ii',[$branch,$branch]);
foreach(noticeRows($link,'SELECT a.*,COUNT(n.id) delivered,COALESCE(SUM(n.is_read),0) seen,COALESCE(SUM(n.acknowledged),0) confirmed FROM crm_announcements a LEFT JOIN crm_notifications n ON n.category=\'announcement\' AND n.subject_id=a.id WHERE a.author_id=? AND a.branch_id=? GROUP BY a.id ORDER BY a.id DESC','ii',[USER_ID,$branch]) as $a): ?>
<article class="card card-body mb-2"><h2 class="h5"><?= nh($a['title']) ?></h2><p><?= nl2br(nh($a['body'])) ?></p><div class="small text-secondary"><?= nh(ucfirst($a['status'])) ?> · <?= $a['status']==='draft' ? count(array_filter($pool,fn($u)=>noticeAudience($link,$a,$u))).' eligible recipients' : (int)$a['delivered'].' delivered · '.(int)$a['seen'].' read · '.(int)$a['confirmed'].' acknowledged' ?></div>
<?php if($a['status']!=='withdrawn'): ?><form class="mt-2" method="post"><?= csrfField() ?><input type="hidden" name="branch" value="<?= $branch ?>"><input type="hidden" name="id" value="<?= (int)$a['id'] ?>"><?php if($a['urgent'] && $a['status']==='draft'): ?><label><input type="checkbox" required name="confirm"> Confirm urgent pop-up</label><?php endif; ?><button class="btn btn-outline-primary btn-sm" name="action" value="<?= $a['status']==='draft'?'publish':'withdraw' ?>"><?= $a['status']==='draft'?'Publish':'Withdraw' ?></button></form><?php endif; ?></article>
<?php endforeach; endif; ?></div>
<?php include __DIR__.'/php_scripts/footer.php'; ?>
