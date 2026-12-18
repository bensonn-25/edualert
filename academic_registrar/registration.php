<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/../includes/db.php';
require_once __DIR__.'/../includes/helpers.php';
require_once __DIR__.'/../includes/auth.php';
require_role('academic_registrar');
$search=trim((string)($_GET['q']??''));
$sql='SELECT s.registration_number,s.student_number,u.first_name,u.last_name,p.name AS programme_name,s.current_year,
 e.enrolment_date,e.status,c.code,c.name,c.credit_units,se.academic_year,se.name AS semester_name
 FROM enrolments e JOIN students s ON s.id=e.student_id JOIN users u ON u.id=s.user_id
 JOIN programmes p ON p.id=s.programme_id JOIN course_offerings co ON co.id=e.offering_id
 JOIN courses c ON c.id=co.course_id JOIN semesters se ON se.id=co.semester_id
 WHERE 1=1';
$params=[];
if($search!==''){$sql.=' AND (s.registration_number LIKE ? OR u.first_name LIKE ? OR u.last_name LIKE ? OR c.code LIKE ? OR c.name LIKE ?)';$like='%'.$search.'%';array_push($params,$like,$like,$like,$like,$like);}
$sql.=' ORDER BY se.start_date DESC,e.enrolment_date DESC LIMIT 500';
$rows=db_all($sql,$params);
$page_title='Course Registration';
include __DIR__.'/../includes/header.php';
include __DIR__.'/../includes/sidebar.php';
?>
<main class="main-shell"><header class="topbar"><div class="d-flex align-items-center gap-2"><button class="btn d-lg-none" onclick="toggleSidebar()"><i class="bi bi-list"></i></button><strong>Course Registration</strong></div><div class="user-chip"><div class="initials"><?=e($initials)?></div><strong><?=e($full_name)?></strong></div></header>
<div class="page-content"><div class="d-flex justify-content-between align-items-center mb-3"><h1 class="h4">Course Registration & Enrolment</h1><span class="badge text-bg-light"><?=count($rows)?> records</span></div><form class="card p-3 mb-3 d-flex gap-2"><input class="form-control" name="q" value="<?=e($search)?>" placeholder="Student, registration number or course"><button class="btn btn-maroon">Search</button></form><div class="card p-4"><div class="table-responsive"><table class="table"><thead><tr><th>Registration No.</th><th>Student</th><th>Programme / Year</th><th>Course</th><th>Credits</th><th>Period</th><th>Status</th></tr></thead><tbody><?php foreach($rows as $row):?><tr><td><?=e($row['registration_number'])?></td><td><?=e($row['first_name'].' '.$row['last_name'])?></td><td><?=e($row['programme_name'].' · Year '.$row['current_year'])?></td><td><strong><?=e($row['code'])?></strong><div><?=e($row['name'])?></div></td><td><?=e($row['credit_units'])?></td><td><?=e($row['academic_year'].' '.$row['semester_name'])?></td><td><span class="badge <?=e($row['status']==='enrolled'?'bg-success':'bg-secondary')?>"><?=e(ucfirst($row['status']))?></span></td></tr><?php endforeach;?></tbody></table></div></div></div></main><?php include __DIR__.'/../includes/footer.php'; ?>
