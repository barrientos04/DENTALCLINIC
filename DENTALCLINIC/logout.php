<?php
require_once 'config/database.php';
$role = (string)($_SESSION['user']['role'] ?? '');

$_SESSION  = [];

if (ini_get('session.use_cookies')) {
    $params = session_get_cookie_params();
    setcookie(
        session_name(),
        '',
        time() - 42000,
        $params['path'],
        $params['domain'],
        $params['secure'],
        $params['httponly']
    );
}

session_destroy();
if (in_array($role, ['admin','dentist','receptionist'], true)) {
    redirect('admin/login.php');
}
redirect('patient/booking.php?auth=1');
?>
