<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
if (!isset($argv[1]) || !preg_match('/^[a-zA-Z0-9_-]+$/D',$argv[1])) {
    fwrite(STDERR,"Usage: php scripts/notification_worker.php COMPANY_CODE [--install]\n");
    exit(2);
}
$_SERVER['HTTP_X_COMPANY_CODE']=$argv[1];
require_once __DIR__.'/../php_scripts/config.php';
if (!resolveTenant($argv[1])) throw new RuntimeException('Unknown or inactive tenant');
date_default_timezone_set('Asia/Kolkata');
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
if (($argv[2]??'')==='--install') {
    foreach (explode(';',file_get_contents(__DIR__.'/../database/notifications.sql')) as $statement) {
        if (trim($statement)!=='') $link->query($statement);
    }
    echo "Notification schema installed.\n";
    exit;
}
require_once __DIR__.'/../php_scripts/notification_daily.php';
noticeDrainEvents($link);
noticeRunDaily($link);
