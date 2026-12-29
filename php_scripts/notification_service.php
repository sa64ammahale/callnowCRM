<?php
require_once __DIR__ . '/hierarchy_engine.php';
require_once __DIR__ . '/notification_schema.php';

function noticeQuery(mysqli $db, string $sql, string $types = '', array $values = []): mysqli_stmt {
    $stmt = $db->prepare($sql);
    if (!$stmt) throw new RuntimeException($db->error);
    if ($types !== '') $stmt->bind_param($types, ...$values);
    if (!$stmt->execute()) throw new RuntimeException($stmt->error);
    return $stmt;
}

function noticeRows(mysqli $db, string $sql, string $types = '', array $values = []): array {
    return noticeQuery($db, $sql, $types, $values)->get_result()->fetch_all(MYSQLI_ASSOC);
}

function noticeUser(mysqli $db, int $id): ?array {
    return noticeRows($db, "SELECT ID,ROLE,TEAM_ID,manager_id,admin_id,supervisor_id FROM users WHERE STATUS='Active' AND ID=?", 'i', [$id])[0] ?? null;
}

function noticeCan(mysqli $db, array $user, string $permission): bool {
    if ($user['ROLE'] === 'Super Admin' || (int)$user['ID'] === 1) return true;
    static $cache = [];
    $key = spl_object_id($db) . ':' . $user['ID'] . ':' . $permission;
    return $cache[$key] ??= (bool)noticeRows($db, "SELECT COALESCE((SELECT permission_value FROM user_permissions WHERE user_id=? AND permission_key=?),(SELECT permission_value FROM role_permissions WHERE role=? AND permission_key=?),0) AS allowed", 'isss', [$user['ID'],$permission,$user['ROLE'],$permission])[0]['allowed'];
}

function noticeDatabaseAllowed(mysqli $db, array $user): bool {
    return in_array($user['ROLE'], ['Admin','Super Admin'], true) && noticeCan($db,$user,'manage_database');
}

function noticePut(mysqli $db, int $user, string $key, string $category, int $subject, string $title, string $body, bool $urgent = false): void {
    noticeQuery($db, "INSERT INTO crm_notifications (user_id,event_key,category,subject_id,title,body,urgent) VALUES (?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE title=VALUES(title),body=VALUES(body),category=VALUES(category)",'ississi',[$user,$key,$category,$subject,$title,$body,(int)$urgent]);
}

function noticeDeliverCallingExhaustion(mysqli $db): void
{
    $settings = tn('TBL_APP_SETTINGS');
    $events = noticeRows($db, "SELECT setting_key FROM $settings WHERE setting_key LIKE ? ORDER BY id LIMIT 100", 's', ['fresh-calls-exhausted:%']);
    if ($events === []) return;

    $recipients = noticeRows($db, "SELECT ID FROM users WHERE STATUS = 'Active' AND ROLE IN ('Manager', 'Admin', 'Super Admin')");
    foreach ($events as $event) {
        $key = $event['setting_key'];
        foreach ($recipients as $recipient) {
            noticePut($db, (int)$recipient['ID'], $key, 'calling_inventory', 0, 'Unused calling data exhausted',
                'The last eligible unused number in Temporary and Main has been dialed. The calling queue can now assign eligible retries.');
        }
        noticeQuery($db, "DELETE FROM $settings WHERE setting_key = ?", 's', [$key])->close();
    }
}

function noticeScope(mysqli $db, array $user): array {
    return getAuthorizedUserIds($db,(int)$user['ID'],$user['ROLE'],(int)$user['TEAM_ID']);
}

function noticeLeadAllowed(mysqli $db, array $user, array $lead): bool {
    $login = !empty($lead['login_case_status']);
    if (!noticeCan($db,$user,$login ? 'view_login_sheet' : 'view_sales_leads')) return false;
    return $user['ROLE'] === 'Super Admin' || in_array((int)$lead['assigned_to'],noticeScope($db,$user),true);
}

function noticeDrainEvents(mysqli $db): void {
    $db->begin_transaction();
    try {
        foreach (noticeRows($db,'SELECT * FROM crm_notification_events ORDER BY id LIMIT 100 FOR UPDATE') as $event) {
            $lead = noticeRows($db,'SELECT assigned_to,login_case_status FROM leads_table WHERE lead_id=?','i',[$event['lead_id']])[0] ?? null;
            if ($lead && (int)$lead['assigned_to'] === (int)$event['owner_id']) {
                $recipients = [(int)$event['owner_id']];
                if ($event['stage'] === 'REWORK') {
                    $sup = noticeRows($db,"SELECT COALESCE(NULLIF(u.supervisor_id,0),t.SUPERVISOR_ID) AS id FROM users u LEFT JOIN teams t ON t.ID=u.TEAM_ID WHERE u.ID=?",'i',[$event['owner_id']]);
                    $recipients[] = (int)($sup[0]['id'] ?? 0);
                }
                if ($event['stage'] === 'LOGIN_QUEUE') {
                    $mapped = noticeRows($db, "SELECT DISTINCT u.ID,u.ROLE FROM users u JOIN back_office_manager_access a ON a.back_office_user_id=u.ID WHERE u.STATUS='Active'");
                    foreach ($mapped as $candidate) {
                        if (getNormalizedRole($candidate['ROLE']) === 'Back Office') $recipients[] = (int)$candidate['ID'];
                    }
                }
                foreach (array_unique($recipients) as $id) {
                    if (!$id || $id == $event['actor_id']) continue;
                    $receiver = noticeUser($db,(int)$id);
                    if (!$receiver || !noticeLeadAllowed($db,$receiver,$lead)) continue;
                    $title = $event['assigned'] && $id == $event['owner_id'] ? 'New lead assigned' : 'Lead stage changed';
                    noticePut($db,$id,'lead:'.$event['id'],'lead',$event['lead_id'],$title,'Lead #'.$event['lead_id'].' · '.str_replace('_',' ', $event['stage']));
                }
            }
            noticeQuery($db,'DELETE FROM crm_notification_events WHERE id=?','i',[$event['id']]);
        }
        $db->commit();
    } catch (Throwable $e) { $db->rollback(); throw $e; }
}

function noticeProfile(mysqli $db, int $id): void {
    $p = noticeRows($db,"SELECT NAME,MOBILE,LOGIN_ID,profile_photo, LENGTH(profile_picture_blob)>0 OR profile_picture LIKE 'data:image/%' AS stored_photo FROM users WHERE ID=?",'i',[$id])[0];
    $photo = basename((string)$p['profile_photo']);
    $missing = [];
    if (!trim($p['NAME']) || !preg_match("/^[a-zA-Z\\s.,'-]+$/u",$p['NAME'])) $missing[] = 'full name';
    if (!preg_match('/^[6-9][0-9]{9}$/',(string)$p['MOBILE'])) $missing[] = 'mobile number';
    if (!filter_var($p['LOGIN_ID'],FILTER_VALIDATE_EMAIL)) $missing[] = 'login email';
    if (!$p['stored_photo'] && !($photo && (is_file(getTenantUploadDir('profile_photos').'/'.$photo) || is_file(__DIR__.'/../uploads/profile_photos/'.$photo)))) $missing[] = 'profile picture';
    if ($missing) noticePut($db,$id,'profile','profile',0,'Complete your profile','Update your '.implode(', ',$missing).'.');
    else noticeQuery($db,"DELETE FROM crm_notifications WHERE user_id=? AND event_key='profile'",'i',[$id]);
}

function noticePersonal(mysqli $db, array $user): void {
    $id = (int)$user['ID'];
    noticeProfile($db,$id);
    noticeQuery($db,"DELETE n FROM crm_notifications n LEFT JOIN lead_followups f ON f.id=n.subject_id AND f.user_id=n.user_id AND f.status='OPEN' AND f.followup_at>='1000-01-01' AND f.followup_at<=NOW() WHERE n.user_id=? AND n.category='followup' AND f.id IS NULL",'i',[$id]);
    foreach (noticeRows($db,"SELECT id,followup_at FROM lead_followups WHERE user_id=? AND status='OPEN' AND followup_at>='1000-01-01' AND followup_at<=NOW()",'i',[$id]) as $f) {
        noticePut($db,$id,'followup:'.$f['id'],'followup',$f['id'],'Follow-up due','Scheduled for '.$f['followup_at'].' IST.');
    }
}

function noticeAudience(mysqli $db, array $announcement, array $user): bool {
    $author = noticeUser($db,(int)$announcement['author_id']);
    if (!$author || !in_array($author['ROLE'],['Manager','Admin','Super Admin'],true)) return false;
    $branch = $user['ROLE']==='Admin' ? $user['ID'] : $user['admin_id'];
    if ((int)$branch !== (int)$announcement['branch_id']) return false;
    if ($author['ROLE']==='Admin' && $author['ID']!=$branch) return false;
    if ($author['ROLE']==='Manager' && ($author['admin_id']!=$branch || getNormalizedRole($user['ROLE'])==='Back Office' || !in_array((int)$user['ID'],noticeScope($db,$author),true))) return false;
    if ($announcement['database_only'] && (!noticeDatabaseAllowed($db,$user) || !noticeDatabaseAllowed($db,$author))) return false;
    return (!$announcement['team_id'] || $announcement['team_id']==$user['TEAM_ID']) && (!$announcement['audience_role'] || $announcement['audience_role']===$user['ROLE']);
}

function noticeVisible(mysqli $db, array $user, array &$n): bool {
    if ($n['category']==='followup') {
        $f=noticeRows($db,"SELECT f.user_id,l.lead_id,l.assigned_to,l.login_case_status FROM lead_followups f LEFT JOIN leads_table l ON l.lead_id=f.lead_id WHERE f.id=? AND f.status='OPEN' AND f.followup_at>='1000-01-01' AND f.followup_at<=NOW()", 'i',[$n['subject_id']])[0] ?? null;
        if ($f && $f['lead_id']) {
            $n['destination_lead'] = (int)$f['lead_id'];
            $n['board'] = empty($f['login_case_status']) ? 'sales' : 'login';
        }
        return $f && (int)$f['user_id']===(int)$user['ID'] && (!$f['lead_id'] || noticeLeadAllowed($db,$user,$f));
    }
    if ($n['category']==='lead') {
        $lead = noticeRows($db,'SELECT assigned_to,login_case_status FROM leads_table WHERE lead_id=?','i',[$n['subject_id']])[0] ?? null;
        if (!$lead || !noticeLeadAllowed($db,$user,$lead)) return false;
        $n['mobile_open'] = (int)$lead['assigned_to'] === (int)$user['ID'];
        $n['board'] = empty($lead['login_case_status']) ? 'sales' : 'login';
        $n['destination_lead'] = (int)$n['subject_id'];
        return true;
    }
    if ($n['category']==='announcement') {
        $a = noticeRows($db,"SELECT * FROM crm_announcements WHERE id=? AND status='published' AND (expires_at IS NULL OR expires_at>NOW())",'i',[$n['subject_id']])[0] ?? null;
        return $a && noticeAudience($db,$a,$user);
    }
    if ($n['category'] === 'calling_inventory') {
        return in_array($user['ROLE'], ['Manager', 'Admin', 'Super Admin'], true);
    }
    if ($n['category']==='database' || $n['category']==='performance') {
        if ($n['category']==='database' && !noticeDatabaseAllowed($db,$user)) return false;
        if ($n['category']==='performance' && !noticeCan($db,$user,'view_reports')) return false;
        return $n['event_key'] === noticeDailyKey($db,$user,substr($n['created_at'],0,10));
    }
    return true;
}

function noticeDailyKey(mysqli $db, array $user, string $day): string {
    $scope = noticeScope($db,$user);
    sort($scope);
    $teams = getAuthorizedTeamIds($db,(int)$user['ID'],$user['ROLE'],(int)$user['TEAM_ID']);
    sort($teams);
    return 'daily:'.$day.':'.sha1(json_encode([$user['ROLE'],$user['admin_id'],$teams,$scope]));
}

function noticeUpdate(mysqli $db, array $user, string $action, int $id): array {
    $set = match ($action) {
        'read', 'read_all' => 'is_read=1',
        'archive' => 'archived=1, is_read=1',
        'restore' => 'archived=0',
        'ack' => 'acknowledged=1, is_read=1',
        'later' => 'snooze_until=DATE_ADD(CURDATE(), INTERVAL 1 DAY)',
        default => throw new DomainException('Unknown notification action.', 400),
    };
    $uid = (int)$user['ID'];
    $rows = $action === 'read_all'
        ? noticeRows($db, 'SELECT * FROM crm_notifications WHERE user_id=? AND is_read=0', 'i', [$uid])
        : noticeRows($db, 'SELECT * FROM crm_notifications WHERE user_id=? AND id=?', 'ii', [$uid,$id]);
    $found = false;
    foreach ($rows as $row) {
        if (!noticeVisible($db, $user, $row)) continue;
        if ($action === 'archive' && $row['urgent'] && !$row['acknowledged']) {
            throw new DomainException('Acknowledge this urgent announcement before archiving it.', 409);
        }
        if (in_array($action, ['ack','later'], true) && !$row['urgent']) {
            throw new DomainException('This action applies to urgent announcements.', 400);
        }
        noticeQuery($db, "UPDATE crm_notifications SET $set WHERE user_id=? AND id=?", 'ii', [$uid,$row['id']]);
        $found = true;
    }
    if (!$found && $action !== 'read_all') throw new DomainException('Notification unavailable.', 404);
    return ['success'=>true];
}

function noticeInbox(mysqli $db, int $id, array $input): array {
    ensureNotificationSchema($db);
    $user = noticeUser($db, $id);
    if (!$user) throw new DomainException('Account unavailable.', 403);
    if (!empty($input['action'])) return noticeUpdate($db, $user, (string)$input['action'], (int)($input['id'] ?? 0));

    noticeDrainEvents($db);
    noticeDeliverCallingExhaustion($db);
    noticePersonal($db, $user);
    $view = (string)($input['view'] ?? '');
    $category = (string)($input['category'] ?? '');
    $offset = max(0, (int)($input['offset'] ?? 0));
    $rows = noticeRows($db, 'SELECT * FROM crm_notifications WHERE user_id=? ORDER BY id DESC', 'i', [$id]);
    $items = [];
    $unread = 0;
    $total = 0;
    $urgent = null;
    foreach ($rows as $row) {
        if (!noticeVisible($db, $user, $row)) continue;
        $item = [
            'id' => (int)$row['id'], 'category' => $row['category'], 'subject_id' => (int)$row['subject_id'],
            'title' => $row['title'], 'body' => $row['body'], 'created_at' => $row['created_at'],
            'read' => (bool)$row['is_read'], 'archived' => (bool)$row['archived'],
            'urgent' => (bool)$row['urgent'], 'acknowledged' => (bool)$row['acknowledged'],
            'mobile_open' => $row['mobile_open'] ?? true, 'board' => $row['board'] ?? '',
            'destination_lead' => $row['destination_lead'] ?? 0,
        ];
        if (!$item['archived'] && !$item['read']) $unread++;
        if (!$urgent && $item['urgent'] && !$item['acknowledged'] && (!$row['snooze_until'] || strtotime($row['snooze_until']) <= time())) {
            $urgent = $item;
        }
        if ($item['archived'] !== ($view === 'archived') || ($view === 'unread' && $item['read'])) continue;
        if ($category !== '' && $category !== $item['category']) continue;
        if ($total >= $offset && count($items) < 25) $items[] = $item;
        $total++;
    }
    return ['items'=>$items, 'total'=>$total, 'unread'=>$unread, 'urgent'=>$urgent];
}
