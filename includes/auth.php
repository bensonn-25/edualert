<?php

/** Start a secure session and enforce the idle timeout. */
function auth_start(): void
{
    if (session_status() === PHP_SESSION_NONE) {
        session_set_cookie_params([
            'httponly' => true,
            'samesite' => 'Lax',
            'secure' => !empty($_SERVER['HTTPS']),
        ]);
        session_start();
    }

    if (!empty($_SESSION['last_activity']) && time() - $_SESSION['last_activity'] > 1800) {
        session_unset();
        session_destroy();
        session_start();
    }
    $_SESSION['last_activity'] = time();
}

/** Return the logged-in user or null. */
function current_user(): ?array
{
    if (empty($_SESSION['user_id'])) {
        return null;
    }
    return db_one('SELECT * FROM users WHERE id = ? AND status = "active"', [$_SESSION['user_id']]);
}

/** Require authentication and send the visitor to login. */
function require_login(): void
{
    auth_start();
    if (!current_user()) {
        redirect('/login.php');
    }
}

/** Require one of the allowed role names. */
function require_role(string $role): void
{
    require_login();
    if (($_SESSION['role'] ?? '') !== $role) {
        $target = '/' . $_SESSION['role'] . '/dashboard.php';
        redirect($target);
    }
}

/** Require an administrator explicitly authorized to approve academic marks. */
function require_mark_approval_permission(): void
{
    require_login();
    if (!in_array(($_SESSION['role'] ?? ''),['admin','academic_registrar'],true)) {
        redirect('/' . ($_SESSION['role'] ?? 'login') . '/dashboard.php');
    }
    $user=current_user();
    if(!$user || (int)($user['can_approve_marks']??0)!==1){
        http_response_code(403);
        exit('You are not authorized to approve academic marks.');
    }
}

/** Require an administrator authorized to manage profile pictures. */
function require_profile_picture_permission(): void
{
    require_role('admin');
    $user = current_user();
    if (!$user || (int) ($user['can_manage_profile_pictures'] ?? 0) !== 1) {
        http_response_code(403);
        exit('You are not authorized to manage profile pictures.');
    }
}

/** Return the student profile belonging to the logged-in student. */
function current_student(): ?array
{
    $user = current_user();
    if (!$user || $user['role'] !== 'student') {
        return null;
    }
    return db_one('SELECT * FROM students WHERE user_id = ?', [$user['id']]);
}
