<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/../includes/db.php';
require_once __DIR__.'/../includes/helpers.php';
require_once __DIR__.'/../includes/auth.php';
require_role('admin');

$total_users=(int)db_one('SELECT COUNT(*) AS count FROM users')['count'];
$active_users=(int)db_one('SELECT COUNT(*) AS count FROM users WHERE status="active"')['count'];
$registrar_users=(int)db_one('SELECT COUNT(*) AS count FROM users WHERE role="registrar"')['count'];
$registrars_without_permissions=(int)db_one(
    'SELECT COUNT(*) AS count FROM users u
     WHERE u.role="registrar"
       AND NOT EXISTS (SELECT 1 FROM user_permissions p WHERE p.user_id=u.id)'
)['count'];
$page_title='User Administration';
include __DIR__.'/../includes/header.php';
include __DIR__.'/../includes/sidebar.php';
?>
<main class="main-shell">
    <header class="topbar">
        <div class="d-flex align-items-center gap-2">
            <button class="btn d-lg-none" type="button" aria-label="Open navigation" onclick="toggleSidebar()"><i class="bi bi-list"></i></button>
            <strong><?=e($page_title)?></strong>
        </div>
        <div class="user-chip"><div class="initials"><?=e($initials)?></div><strong><?=e($full_name)?></strong></div>
    </header>
    <div class="page-content">
        <section class="risk-banner mb-4">
            <span class="small text-white-50 text-uppercase fw-bold">Account administration</span>
            <div class="d-flex flex-wrap justify-content-between align-items-center gap-3 mt-2">
                <div><h1 class="h3 mb-1 text-white">Welcome back, <?=e($full_name)?></h1><p class="mb-0 text-white-50">Manage user accounts and explicitly assign registrar access.</p></div>
                <a class="btn btn-light" href="<?=e(BASE_URL.'/admin/users.php')?>"><i class="bi bi-people me-2" aria-hidden="true"></i>Manage users</a>
            </div>
        </section>
        <div class="row g-3">
            <div class="col-sm-6 col-xl-3"><div class="card stat-card"><span class="stat-icon purple"><i class="bi bi-people" aria-hidden="true"></i></span><div><h2 class="h3 mb-0"><?=number_format($total_users)?></h2><small>Total accounts</small></div></div></div>
            <div class="col-sm-6 col-xl-3"><div class="card stat-card"><span class="stat-icon green"><i class="bi bi-person-check" aria-hidden="true"></i></span><div><h2 class="h3 mb-0"><?=number_format($active_users)?></h2><small>Active accounts</small></div></div></div>
            <div class="col-sm-6 col-xl-3"><div class="card stat-card"><span class="stat-icon blue"><i class="bi bi-person-vcard" aria-hidden="true"></i></span><div><h2 class="h3 mb-0"><?=number_format($registrar_users)?></h2><small>Registrar accounts</small></div></div></div>
            <div class="col-sm-6 col-xl-3"><div class="card stat-card"><span class="stat-icon yellow"><i class="bi bi-shield-exclamation" aria-hidden="true"></i></span><div><h2 class="h3 mb-0"><?=number_format($registrars_without_permissions)?></h2><small>Registrars without access</small></div></div></div>
        </div>
    </div>
</main>
<?php include __DIR__.'/../includes/footer.php'; ?>
