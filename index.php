<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/helpers.php';
require_once __DIR__ . '/includes/auth.php';
auth_start();
$user = current_user();
if (!$user) {
    redirect('/login.php');
}
redirect('/' . $user['role'] . '/dashboard.php');
