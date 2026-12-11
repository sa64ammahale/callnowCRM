<?php
if (PHP_SAPI !== 'cli') exit;
require __DIR__.'/../php_scripts/config.php';
require __DIR__.'/../php_scripts/notification_daily.php';
date_default_timezone_set('Asia/Kolkata');

function checkNotification(bool $ok, string $name): void {
    if (!$ok) throw new RuntimeException($name);
    echo "PASS $name\n";
}

$source=$link->query('SELECT DATABASE()')->fetch_row()[0];
if (!preg_match('/^[a-zA-Z0-9_]+$/D',$source)) throw new RuntimeException('Invalid source schema');
$fixture='callnow_audit_notifications_'.bin2hex(random_bytes(6));
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$link->query("CREATE DATABASE `$fixture` CHARACTER SET utf8mb4");
try {
    $link->select_db($fixture);
    foreach ($link->query("SHOW FULL TABLES FROM `$source` WHERE Table_type='BASE TABLE'")->fetch_all() as [$table]) {
        if (str_starts_with($table,'crm_notification') || $table==='crm_announcements') continue;
        $link->query("CREATE TABLE `$table` LIKE `$source`.`$table`");
    }
    ensureNotificationSchema($link);
    foreach ([1=>'Super Admin',2=>'Admin',3=>'Manager',4=>'Supervisor',5=>'Back Office',6=>'Officer',7=>'Admin',8=>'Officer'] as $id=>$role) {
        noticeQuery($link,"INSERT INTO users (ID,ROLE,NAME,LOGIN_ID,PASSWORD,MOBILE,admin_id,manager_id,TEAM_ID,supervisor_id,STATUS) VALUES (?,?, 'Fixture User',?,'unused','9876543210',?,?,?,?, 'Active')",'issiiii',[$id,$role,"fixture$id@example.test",$id>=7?7:2,$id===6?3:null,$id===6?10:null,$id===6?4:null]);
        foreach (['view_sales_leads','view_login_sheet','manage_database','view_reports'] as $perm) {
            noticeQuery($link,'INSERT INTO user_permissions (user_id,permission_key,permission_value) VALUES (?,?,1)','is',[$id,$perm]);
        }
    }
    $link->query("INSERT INTO teams (ID,NAME,MANAGER_ID,SUPERVISOR_ID,admin_id) VALUES (10,'Fixture team',3,4,2)");
    noticeQuery($link,'INSERT INTO back_office_manager_access (back_office_user_id,manager_user_id) VALUES (5,3)');
    $a=['author_id'=>3,'branch_id'=>2,'team_id'=>0,'audience_role'=>'','database_only'=>0];
    checkNotification(noticeAudience($link,$a,noticeUser($link,6)) && !noticeAudience($link,$a,noticeUser($link,5)) && !noticeAudience($link,$a,noticeUser($link,8)),'manager audience stays in reporting team');
    foreach ([1,2,3,4,5,6,7] as $id) checkNotification(noticeDatabaseAllowed($link,noticeUser($link,$id))===in_array($id,[1,2,7],true),"database restriction for role $id");
    $get=fn(int $id,string $category)=>noticeInbox($link,$id,['category'=>$category])['items'];
    $profile=$get(6,'profile');
    checkNotification(count($profile)===1 && $profile[0]['body']==='Update your profile picture.','photo-only reminder');
    $link->query("UPDATE users SET profile_picture_blob='image' WHERE ID=6");
    checkNotification(!$get(6,'profile'),'existing photo resolves reminder');
    $link->query("UPDATE users SET profile_picture_blob=NULL WHERE ID=6");
    checkNotification(count($get(6,'profile'))===1,'removed photo reopens one reminder');
    $link->query("INSERT INTO leads_table (assigned_to,created_by,lead_stage_new) VALUES (6,3,'NEW')");
    $lead=$link->insert_id;
    checkNotification(count($get(6,'lead'))===1 && !$get(3,'lead'),'assignment delivered once and suppressed for actor');
    $link->query("UPDATE leads_table SET login_case_status='LOGIN_QUEUE',updated_by=3 WHERE lead_id=$lead");
    checkNotification(count($get(5,'lead'))===1,'queue handover to mapped Back Office');
    $link->query("DELETE FROM back_office_manager_access WHERE back_office_user_id=5");
    checkNotification(!$get(5,'lead'),'revoked branch access removes queue notification');
    $link->query("UPDATE leads_table SET lead_stage_new='REWORK',login_case_status=NULL,updated_by=3 WHERE lead_id=$lead");
    checkNotification(count($get(4,'lead'))===1,'Rework alerts direct supervisor');
    $entry=$get(6,'lead')[0];
    noticeInbox($link,6,['action'=>'archive','id'=>$entry['id']]);
    $link->query('ALTER TABLE crm_notifications DROP COLUMN snooze_until, DROP INDEX recipient_order');
    $link->query('DROP TRIGGER crm_notify_lead_update');
    ensureNotificationSchema($link);
    checkNotification(notificationSchemaRepairs($link)===[], 'partial notification schema repaired');
    checkNotification(count(noticeInbox($link,6,['view'=>'archived'])['items'])===1,'archived state persists');
    $link->query("INSERT INTO crm_announcements(author_id,branch_id,title,body,urgent,status) VALUES(2,2,'Urgent','Test',1,'published')");
    $announcement=$link->insert_id;
    noticePut($link,6,'announcement:'.$announcement,'announcement',$announcement,'Urgent','Test',true);
    $urgent=noticeInbox($link,6,[])['urgent'];
    checkNotification($urgent && $urgent['urgent'],'urgent announcement visible');
    noticeInbox($link,6,['action'=>'later','id'=>$urgent['id']]);
    checkNotification(!noticeInbox($link,6,[])['urgent'],'snooze persists across clients');
    noticeInbox($link,6,['action'=>'ack','id'=>$urgent['id']]);
    checkNotification($get(6,'announcement')[0]['acknowledged'],'acknowledgement persisted');
    $link->query("UPDATE crm_announcements SET status='withdrawn'");
    checkNotification(!$get(6,'announcement'),'withdrawal removes announcement');
    checkNotification(noticeBelowTarget(79,100,5,5) && !noticeBelowTarget(80,100,5,5) && noticeBelowTarget(80,100,4,5),'80 percent boundary and lead shortfall');
    $link->query("INSERT INTO temporary_database (CUST_NAME,CUST_MOBILE) VALUES ('Fixture callable','9765432100')");
    checkNotification(!noticeExhausted($link,[6]),'fresh calling record prevents exhaustion');
    $link->query("UPDATE temporary_database SET LAST_DIALED_DATE_TIME=NOW()-INTERVAL 5 HOUR,CALL_DIALED_STATUS='Busy',CALL_COUNT=1");
    checkNotification(!noticeExhausted($link,[6]),'eligible retry prevents exhaustion');
    $link->query("DELETE FROM temporary_database");
    $link->query("INSERT INTO lead_followups (lead_id,user_id,followup_at,status) VALUES ($lead,6,NOW()-INTERVAL 1 HOUR,'OPEN')");
    checkNotification(count($get(6,'followup'))===1,'due follow-up appears once');
    $link->query("UPDATE lead_followups SET followup_at=NOW()+INTERVAL 1 DAY");
    checkNotification(!$get(6,'followup'),'rescheduling removes due reminder');
    noticeRunDaily($link,true);
    checkNotification(count($get(2,'database'))===1 && !$get(3,'database') && !$get(3,'performance'),'immediate exhaustion reaches branch admin only');
    $close=new DateTimeImmutable('today 18:00',new DateTimeZone('Asia/Kolkata'));
    noticeRunDaily($link,false,$close);
    noticeRunDaily($link,false,$close);
    checkNotification(count($get(6,'performance'))===1 && count($get(3,'performance'))===1 && count($get(4,'performance'))===1,'one evening summary per officer, manager and supervisor');
    checkNotification(count($get(2,'database'))===1 && !$get(2,'performance'),'admin exhaustion and evening results share one item');
    $u=noticeUser($link,2);
    noticePut($link,2,noticeDailyKey($link,$u,date('Y-m-d')),'database',0,'Inventory','No callable records.');
    checkNotification(count($get(2,'database'))===1,'Admin can see own inventory alert');
    $link->query("UPDATE users SET ROLE='Manager' WHERE ID=2");
    checkNotification(!$get(2,'database'),'demotion removes historical inventory alert');
    foreach (['notifications.php'=>'crmInbox','announcements.php'=>'Manage announcements'] as $page=>$expected) {
        $code = 'require "php_scripts/config.php"; startAppSession(); $_SESSION["loggedin"]=true; $_SESSION["id"]=3; $_SESSION["LAST_ACTIVITY"]=time(); '
            .'$_SERVER["REQUEST_METHOD"]="GET"; $_SERVER["SCRIPT_NAME"]="/'.$page.'"; include "'.$page.'";';
        $pipes=[];
        $process=proc_open([PHP_BINARY,'-r',$code],[1=>['pipe','w'],2=>['pipe','w']],$pipes,dirname(__DIR__),array_merge(getenv(),['DB_NAME'=>$fixture]));
        $html=stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $stderr=stream_get_contents($pipes[2]);
        fclose($pipes[2]);
        if(!str_contains($html,$expected)) fwrite(STDERR,substr(strip_tags($html),0,250).' '.$stderr.PHP_EOL);
        checkNotification(proc_close($process)===0 && str_contains($html,$expected) && !str_contains($html,'name="database_only"'),"manager renders $page in isolated tenant");
    }
    $dashboardCode = 'require "php_scripts/config.php"; startAppSession(); $_SESSION["loggedin"]=true; $_SESSION["id"]=1; $_SESSION["LAST_ACTIVITY"]=time(); $_SERVER["REQUEST_METHOD"]="GET"; $_SERVER["SCRIPT_NAME"]="/dashboard.php"; include "dashboard.php";';
    $process=proc_open([PHP_BINARY,'-r',$dashboardCode],[1=>['pipe','w'],2=>['pipe','w']],$pipes,dirname(__DIR__),array_merge(getenv(),['DB_NAME'=>$fixture]));
    $html=stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $stderr=stream_get_contents($pipes[2]);
    fclose($pipes[2]);
    checkNotification(proc_close($process)===0 && str_contains($html,'id="crmNoticeBell"') && str_contains($html,'<span class="link-text">Notifications</span>') && str_contains($html,'/notifications"'), 'Super Admin dashboard renders notification bell and inbox navigation');
    $testToken=bin2hex(random_bytes(24));
    noticeQuery($link,'INSERT INTO api_tokens (user_id,token) VALUES (6,?)','s',['sha256:'.hash('sha256',$testToken)]);
    foreach (['GET','POST'] as $method) {
        $path='/api/v1/telecaller/notifications'.($method==='POST'?'/action':'');
        $code='$_SERVER["REQUEST_METHOD"]="'.$method.'"; $_SERVER["REQUEST_URI"]="'.$path.'"; '
            .'$_SERVER["HTTP_AUTHORIZATION"]="Bearer ".getenv("FIXTURE_TOKEN"); '
            .'$GLOBALS["mock_api_input"]=json_encode(["action"=>"read_all"]); include "api/v1/telecaller/index.php";';
        $process=proc_open([PHP_BINARY,'-r',$code],[1=>['pipe','w'],2=>['pipe','w']],$pipes,dirname(__DIR__),array_merge(getenv(),['DB_NAME'=>$fixture,'FIXTURE_TOKEN'=>$testToken]));
        $json=json_decode(stream_get_contents($pipes[1]),true);
        fclose($pipes[1]); fclose($pipes[2]);
        checkNotification(proc_close($process)===0 && !empty($json['success']),"Android authenticated notification $method");
    }
    checkNotification(noticeInbox($link,6,[])['unread']===0,'mobile read-all reflected in web inbox');
} finally {
    $link->select_db($source);
    $link->query("DROP DATABASE `$fixture`");
}
