<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/../includes/db.php';
require_once __DIR__.'/../includes/helpers.php';
require_once __DIR__.'/../includes/auth.php';
require_once __DIR__.'/../includes/registrar_permissions.php';
require_registrar_access();

$page_title='Registrar Dashboard';
include __DIR__.'/../includes/header.php';
include __DIR__.'/../includes/sidebar.php';
?>
<main class="main-shell">
    <header class="topbar registrar-shell-topbar">
        <div class="d-flex align-items-center gap-2">
            <button class="btn d-lg-none" type="button" aria-label="Open navigation" onclick="toggleSidebar()"><i class="bi bi-list"></i></button>
            <strong>Academic Administration Office</strong>
        </div>
        <div class="registrar-shell-user">
            <img src="<?=e(profile_picture_src($current_user))?>" alt="" class="registrar-shell-avatar">
            <div><strong><?=e($full_name)?></strong><small>Registrar</small></div>
        </div>
    </header>
    <div class="page-content registrar-workspace">
        <section class="registrar-workspace-hero">
            <div>
                <span>EDUALERT · ACADEMIC SERVICES</span>
                <h1>Welcome back, <?=e($full_name)?></h1>
                <p>Your registrar workspace for authorized academic operations.</p>
            </div>
            <div class="registrar-workspace-date">
                <i class="bi bi-calendar3" aria-hidden="true"></i>
                <span><?=e(date('l, d F Y'))?></span>
            </div>
        </section>
        <section class="card registrar-workspace-empty" aria-labelledby="registrar-workspace-title">
            <span class="registrar-workspace-empty-icon"><i class="bi bi-shield-check" aria-hidden="true"></i></span>
            <h2 id="registrar-workspace-title">Your registrar workspace is ready</h2>
            <p>Permission-controlled academic tools will appear here as each workflow is added.</p>
        </section>
    </div>
</main>
<?php include __DIR__.'/../includes/footer.php'; ?>
