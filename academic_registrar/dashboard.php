<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/../includes/db.php';
require_once __DIR__.'/../includes/helpers.php';
require_once __DIR__.'/../includes/auth.php';
require_role('academic_registrar');
$active_students=(int)db_one('SELECT COUNT(*) AS count FROM students WHERE study_status="active"')['count'];
$active_enrolments=(int)db_one('SELECT COUNT(*) AS count FROM enrolments WHERE status="enrolled"')['count'];
$pending_retakes=(int)db_one('SELECT COUNT(*) AS count FROM retake_records WHERE authorization_status="pending_review"')['count'];
$pending_marks=(int)db_one('SELECT COUNT(*) AS count FROM assessment_mark_sheets WHERE status="submitted"')['count'];
$incomplete=(int)db_one('SELECT COUNT(*) AS count FROM results WHERE status!="approved" OR final_mark IS NULL')['count'];
$published=(int)db_one('SELECT COUNT(*) AS count FROM results WHERE published_at IS NOT NULL')['count'];
$recent=db_all(
    'SELECT action,details,created_at FROM audit_logs ORDER BY created_at DESC LIMIT 8',
    []
);
$page_title='Academic Registrar Dashboard';
include __DIR__.'/../includes/header.php';
include __DIR__.'/../includes/sidebar.php';
?>
<main class="main-shell">
<header class="topbar"><div class="d-flex align-items-center gap-2"><button class="btn d-lg-none" onclick="toggleSidebar()"><i class="bi bi-list"></i></button><strong><?=e($page_title)?></strong></div><div class="user-chip"><div class="initials"><?=e($initials)?></div><strong><?=e($full_name)?></strong></div></header>
<div class="page-content">
<h1 class="h4 mb-4">Welcome back, <?=e($full_name)?></h1>
<div class="row g-3 mb-4">
<div class="col-sm-6 col-xl-4"><div class="card stat-card"><div class="stat-icon purple"><i class="bi bi-person-check"></i></div><div><h2 class="h3 mb-0"><?=$active_students?></h2><small>Active Students</small></div></div></div>
<div class="col-sm-6 col-xl-4"><div class="card stat-card"><div class="stat-icon green"><i class="bi bi-journal-check"></i></div><div><h2 class="h3 mb-0"><?=$active_enrolments?></h2><small>Active Enrolments</small></div></div></div>
<div class="col-sm-6 col-xl-4"><div class="card stat-card"><div class="stat-icon yellow"><i class="bi bi-arrow-repeat"></i></div><div><h2 class="h3 mb-0"><?=$pending_retakes?></h2><small><a href="<?=e(BASE_URL.'/academic_registrar/retakes.php?status=pending')?>">Pending Retake Reviews</a></small></div></div></div>
<div class="col-sm-6 col-xl-4"><div class="card stat-card"><div class="stat-icon blue"><i class="bi bi-clipboard-check"></i></div><div><h2 class="h3 mb-0"><?=$pending_marks?></h2><small><a href="<?=e(BASE_URL.'/academic_registrar/marks.php')?>">Marks Awaiting Approval</a></small></div></div></div>
<div class="col-sm-6 col-xl-4"><div class="card stat-card"><div class="stat-icon red"><i class="bi bi-exclamation-circle"></i></div><div><h2 class="h3 mb-0"><?=$incomplete?></h2><small>Incomplete Results</small></div></div></div>
<div class="col-sm-6 col-xl-4"><div class="card stat-card"><div class="stat-icon purple"><i class="bi bi-send-check"></i></div><div><h2 class="h3 mb-0"><?=$published?></h2><small><a href="<?=e(BASE_URL.'/academic_registrar/publication.php')?>">Published Results</a></small></div></div></div>
</div>
<div class="row g-3"><div class="col-lg-7"><section class="card p-4"><h2 class="h5">Recent Academic Activities</h2><div class="table-responsive"><table class="table"><thead><tr><th>Activity</th><th>Details</th><th>Date</th></tr></thead><tbody><?php foreach($recent as $row):?><tr><td><?=e(ucwords(str_replace('_',' ',$row['action'])))?></td><td><?=e($row['details'])?></td><td><?=e(date('d M Y H:i',strtotime($row['created_at'])))?></td></tr><?php endforeach;?></tbody></table></div></section></div><div class="col-lg-5"><section class="card p-4"><h2 class="h5">Pending Academic Tasks</h2><div class="list-group"><a class="list-group-item list-group-item-action" href="<?=e(BASE_URL.'/academic_registrar/retakes.php?status=pending')?>">Pending retake reviews <span class="badge bg-warning float-end"><?=$pending_retakes?></span></a><a class="list-group-item list-group-item-action" href="<?=e(BASE_URL.'/academic_registrar/marks.php')?>">Submitted marks <span class="badge bg-primary float-end"><?=$pending_marks?></span></a><a class="list-group-item list-group-item-action" href="<?=e(BASE_URL.'/academic_registrar/results.php')?>">Incomplete results <span class="badge bg-danger float-end"><?=$incomplete?></span></a></div></section></div></div>
</div></main>
<?php include __DIR__.'/../includes/footer.php'; ?>
