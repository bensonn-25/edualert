<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/helpers.php';
require_once __DIR__ . '/includes/auth.php';
require_login();

$user_id = (int) ($_GET['id'] ?? 0);
$user = $user_id > 0
    ? db_one('SELECT profile_picture FROM users WHERE id=?', [$user_id])
    : null;
$filename = (string) ($user['profile_picture'] ?? '');
if (!preg_match('/\A[a-f0-9]{32}\.(?:jpg|png)\z/', $filename)) {
    http_response_code(404);
    exit;
}

$path = PROFILE_PICTURE_STORAGE_PATH . DIRECTORY_SEPARATOR . $filename;
if (!is_file($path) || !is_readable($path)) {
    http_response_code(404);
    exit;
}

$mime = str_ends_with($filename, '.png') ? 'image/png' : 'image/jpeg';
header('Content-Type: ' . $mime);
header('Content-Length: ' . (string) filesize($path));
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, max-age=300');
readfile($path);
