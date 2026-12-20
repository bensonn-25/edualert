<?php
$current_user = current_user();
$full_name = trim(($current_user['first_name'] ?? '') . ' ' . ($current_user['last_name'] ?? ''));
$initials = strtoupper(substr($current_user['first_name'] ?? 'E', 0, 1) . substr($current_user['last_name'] ?? 'A', 0, 1));
$page_title = $page_title ?? APP_NAME;
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= e($page_title) ?> | <?= e(APP_NAME) ?></title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600&family=Montserrat:wght@700&display=swap" rel="stylesheet">
    <link href="<?= e(BASE_URL) ?>/assets/css/app.css?v=<?= (int) filemtime(__DIR__ . '/../assets/css/app.css') ?>" rel="stylesheet">
</head>
<body class="<?=($_SESSION['role']??'')==='registrar'?'registrar':(($_SESSION['role']??'')==='finance'?'finance':'')?>">
<div class="app-shell">
