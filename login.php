<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/helpers.php';
require_once __DIR__ . '/includes/auth.php';
auth_start();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_check()) {
        flash('danger', 'Your session expired. Please try again.');
    } else {
        $username = trim($_POST['username'] ?? '');
        $password = $_POST['password'] ?? '';
        $user = db_one(
            'SELECT * FROM users WHERE (username = ? OR email = ?) AND status = "active"',
            [$username, $username]
        );
        // ASSUMPTION: student-number lookup is handled by the joined student table.
        if (!$user) {
            $student = db_one(
                'SELECT u.* FROM users u JOIN students s ON s.user_id=u.id WHERE s.student_number=?',
                [$username]
            );
            $user = $student;
        }
        if ($user && password_verify($password, $user['password_hash'])) {
            session_regenerate_id(true);
            $_SESSION['user_id'] = $user['id'];
            $_SESSION['role'] = $user['role'];
            $_SESSION['last_activity'] = time();
            audit_log((int) $user['id'], 'login', 'Successful login');
            redirect('/' . $user['role'] . '/dashboard.php');
        }
        audit_log(null, 'failed_login', 'Failed login for ' . $username);
        flash('danger', 'Invalid username or password.');
    }
}
$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Login | <?= e(APP_NAME) ?></title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600&family=Montserrat:wght@700&display=swap" rel="stylesheet">
    <link href="<?= e(BASE_URL) ?>/assets/css/app.css" rel="stylesheet">
</head>
<body class="login-page">
<div class="login-card">
    <h2 class="text-center mb-1"><?= e(APP_NAME) ?></h2>
    <p class="text-center text-secondary mb-4">Bishop Stuart University</p>
    <?php if ($flash): ?>
        <div class="alert alert-<?= e($flash['type']) ?>"><?= e($flash['message']) ?></div>
    <?php endif; ?>
    <form method="post">
        <?= csrf_field() ?>
        <div class="mb-3">
            <label class="form-label" for="username">Username or email</label>
            <input class="form-control" id="username" name="username" required autocomplete="username">
        </div>
        <div class="mb-4">
            <label class="form-label" for="password">Password</label>
            <input class="form-control" id="password" name="password" type="password" required autocomplete="current-password">
        </div>
        <button class="btn btn-maroon w-100" type="submit">Login</button>
    </form>
</div>
</body>
</html>
