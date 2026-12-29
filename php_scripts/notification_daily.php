<?php
require_once __DIR__.'/notification_service.php';
require_once __DIR__.'/reporting_engine.php';
require_once __DIR__.'/lead_distribution_engine.php';
require_once __DIR__.'/phone_helper.php';

function noticeBelowTarget(int $dials, int $dialTarget, int $leads, int $leadTarget): bool {
    return ($dialTarget > 0 && $dials * 100 < $dialTarget * 80) || ($leadTarget > 0 && $leads < $leadTarget);
}

function noticeExhausted(mysqli $db, array $officers): bool {
    if (!$officers) return false;
    if (noticeRows($db,"SELECT id FROM lead_reservations WHERE state IN ('RESERVED','DIALING') LIMIT 1")) return false;
    foreach ([tn('TBL_MAIN'), tn('TBL_TEMP')] as $table) {
        if (noticeRows($db,"SELECT ID FROM `$table` WHERE BATCH_ASSIGNED_AT > NOW() - INTERVAL 120 MINUTE LIMIT 1")) return false;
    }
    foreach ($officers as $id) {
        foreach (['queryWaterfallP0','queryWaterfallP1','queryWaterfallP2','queryWaterfallP3'] as $lookup) {
            if ($lookup($db,$id,1,[])) return false;
        }
    }
    return true;
}

function noticeRunDaily(mysqli $db, bool $immediate = false, ?DateTimeImmutable $clock = null): void {
    ensureNotificationSchema($db);
    noticeDeliverCallingExhaustion($db);
    $zone = new DateTimeZone('Asia/Kolkata');
    $clock = ($clock ?? new DateTimeImmutable('now', $zone))->setTimezone($zone);
    $day = $clock->format('Y-m-d');
    $evening = !$immediate && (int)$clock->format('H') >= 18;
    $targets = getReportingTargets($db);
    $stats = getEmployeePerformanceRows($db,$day,$day,null,null,null,'Super Admin',$targets);
    $owners = array_column(noticeRows($db, "SELECT ID,admin_id FROM users WHERE STATUS='Active'"), 'admin_id', 'ID');
    $teams = [];
    foreach ($stats as $row) {
        if (getNormalizedRole($row['user_role'])!=='Officer') continue;
        $team=(int)$row['team_id'];
        $teams[$team]['members'][]=$row;
    }
    foreach ($teams as &$team) {
        $team['exhausted']=noticeExhausted($db,array_column($team['members'],'user_id'));
    }
    unset($team);
    foreach (noticeRows($db,"SELECT ID,ROLE,TEAM_ID,admin_id FROM users WHERE STATUS='Active'") as $u) {
        if (!in_array(getNormalizedRole($u['ROLE']),['Officer','Supervisor','Manager','Admin','Super Admin'],true)) continue;
        $database=noticeDatabaseAllowed($db,$u);
        $reports=noticeCan($db,$u,'view_reports');
        if (!$database && (!$reports || !$evening)) continue;
        $allowed=noticeScope($db,$u);
        $performance=[]; $inventory=[];
        foreach ($teams as $group) {
            $members = array_values(array_filter($group['members'], function ($row) use ($u, $allowed, $owners) {
                $id = (int)$row['user_id'];
                if ($u['ROLE'] === 'Admin' && (int)($owners[$id] ?? 0) !== (int)$u['ID']) return false;
                return in_array($id, $allowed, true);
            }));
            if (!$members) continue;
            $dials=array_sum(array_column($members,'total_dials'));
            $target=array_sum(array_column($members,'daily_calling_limit'));
            $leads=array_sum(array_column($members,'converted_leads'));
            $leadTarget=count($members)*(int)$targets['daily_lead_target'];
            $below=noticeBelowTarget($dials,$target,$leads,$leadTarget);
            if (!$below) continue;
            $name=getNormalizedRole($u['ROLE'])==='Officer'?'Your results':($members[0]['team_name'] ?: 'Unassigned officers');
            $line="$name · Dials $dials / $target · Leads $leads / $leadTarget";
            $performance[]=$line;
            if ($database && $group['exhausted']) $inventory[]=$line;
        }
        $key=noticeDailyKey($db,$u,$day);
        $previous=noticeRows($db,'SELECT category,body FROM crm_notifications WHERE user_id=? AND event_key=?','is',[$u['ID'],$key])[0] ?? null;
        if ($inventory || ($database && ($previous['category']??'')==='database')) {
            $body=$inventory ? implode("\n",$inventory)."\nNo callable fresh numbers or retries." : 'No teams currently meet both the exhaustion and low-performance conditions.';
            if ($evening && $reports && $performance) $body.="\nDaily performance\n".implode("\n",$performance);
            if ($immediate && $previous && str_contains($previous['body'],"\nDaily performance\n")) {
                $body.="\nDaily performance\n".explode("\nDaily performance\n",$previous['body'],2)[1];
            }
            noticePut($db,$u['ID'],$key,'database',0,$inventory?'Calling data exhausted':'Calling data check updated',$body);
        } elseif ($evening && $reports && ($performance || $previous)) {
            noticePut($db,$u['ID'],$key,'performance',0,$performance?'Daily performance below target':'Daily performance updated',
                $performance ? implode("\n",$performance) : 'Daily targets are now met.');
        }
    }
}
