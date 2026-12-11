<?php
require_once __DIR__.'/auth.php';
require_once __DIR__.'/notification_service.php';
api_init();
if ($_SERVER['REQUEST_METHOD']==='POST') {
    if (!verifyCsrfToken($_POST['csrf_token']??'')) api_error('Invalid session token',403);
    $input=$_POST;
} elseif ($_SERVER['REQUEST_METHOD']==='GET') {
    $input=$_GET;
    unset($input['action']);
} else api_error('Method not allowed',405);
try {
    api_send_json(noticeInbox($link,(int)USER_ID,$input));
} catch (DomainException $e) {
    api_error($e->getMessage(),$e->getCode());
}
