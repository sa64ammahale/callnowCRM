<?php
require_once __DIR__ . '/php_scripts/config.php';
startAppSession();

$_SESSION = array();
session_destroy();

header("location: index");
exit;
?>