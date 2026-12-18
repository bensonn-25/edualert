<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/auth.php';
require_role('advisor');
$page_title = 'Advisor Dashboard';
$advisor_id=current_user()['id'];
$assigned=(int)db_one('SELECT COUNT(*) AS count FROM students WHERE advisor_id=?',[$advisor_id])['count'];
$open=(int)db_one('SELECT COUNT(*) AS count FROM interventions i JOIN students s ON s.id=i.student_id WHERE s.advisor_id=? AND i.status!="completed" AND i.status!="cancelled"',[$advisor_id])['count'];
$students=db_all('SELECT s.id,s.student_number,u.first_name,u.last_name,ra.risk_score,ra.risk_level,ra.projected_level,ra.calculated_at
 FROM students s JOIN users u ON u.id=s.user_id LEFT JOIN risk_assessments ra ON ra.id=(SELECT MAX(id) FROM risk_assessments WHERE student_id=s.id)
 WHERE s.advisor_id=? ORDER BY ra.risk_score DESC,u.last_name',[$advisor_id]);
include __DIR__ . '/../includes/header.php';
include __DIR__ . '/../includes/sidebar.php';
?>
<main class="main-shell">
    <header class="topbar"><div class="d-flex align-items-center gap-2"><button class="btn d-lg-none" onclick="toggleSidebar()"><i class="bi bi-list"></i></button><strong><?= e($page_title) ?></strong></div><div class="user-chip"><div class="initials"><?= e($initials) ?></div><strong><?= e($full_name) ?></strong></div></header>
    <div class="page-content">
        <h1 class="h4 mb-4">Welcome back, <?= e($full_name) ?></h1>
        <div class="row g-3 mb-4"><div class="col-sm-6 col-xl-3"><div class="card stat-card"><div class="stat-icon purple"><i class="bi bi-people"></i></div><div><h2 class="h3 mb-0"><?= $assigned ?></h2><small>Assigned Students</small></div></div></div><div class="col-sm-6 col-xl-3"><div class="card stat-card"><div class="stat-icon blue"><i class="bi bi-exclamation-diamond"></i></div><div><h2 class="h3 mb-0"><?= count(array_filter($students,fn($r)=>$r['risk_level']==='Critical')) ?></h2><small>Critical</small></div></div></div><div class="col-sm-6 col-xl-3"><div class="card stat-card"><div class="stat-icon yellow"><i class="bi bi-exclamation-triangle"></i></div><div><h2 class="h3 mb-0"><?= count(array_filter($students,fn($r)=>$r['risk_level']==='High')) ?></h2><small>High</small></div></div></div><div class="col-sm-6 col-xl-3"><div class="card stat-card"><div class="stat-icon green"><i class="bi bi-heart-pulse"></i></div><div><h2 class="h3 mb-0"><?= $open ?></h2><small>Open Interventions</small></div></div></div></div>
        <div class="card p-4"><h2 class="h5">My Students</h2><div class="table-responsive"><table class="table"><thead><tr><th>Student</th><th>Risk Score</th><th>Projected</th><th>Last Calculated</th><th></th></tr></thead><tbody><?php foreach($students as $row):?><tr><td><?=e($row['student_number'].' - '.$row['first_name'].' '.$row['last_name'])?></td><td><span class="badge bg-secondary"><?=e($row['risk_level']??'Not calculated')?> <?= $row['risk_score']!==null ? ' '.e(number_format((float)$row['risk_score'],2).' %') : '' ?></span></td><td><?=e($row['projected_level']??'Not enough history')?></td><td><?=e($row['calculated_at']??'Never')?></td><td><a class="btn btn-sm btn-outline-primary" href="student.php?id=<?=(int)$row['id']?>">View</a></td></tr><?php endforeach;?></tbody></table></div></div>
    </div>
<?php include __DIR__ . '/../includes/footer.php'; ?>
