<?php

define('DB_HOST', '127.0.0.1');
define('DB_NAME', 'edualert');
define('DB_USER', 'root');
define('DB_PASS', '');
define('APP_NAME', 'EduAlert');
define('BASE_URL', '/edualert');
define('APP_TIMEZONE', 'Africa/Kampala');
date_default_timezone_set(APP_TIMEZONE);
$document_root = realpath($_SERVER['DOCUMENT_ROOT'] ?? '') ?: dirname(__DIR__);
define(
    'PROFILE_PICTURE_STORAGE_PATH',
    dirname($document_root) . DIRECTORY_SEPARATOR . 'edualert-private' . DIRECTORY_SEPARATOR . 'profile-pictures'
);
define(
    'LEARNING_MATERIAL_STORAGE_PATH',
    PROFILE_PICTURE_STORAGE_PATH . DIRECTORY_SEPARATOR . 'materials'
);
