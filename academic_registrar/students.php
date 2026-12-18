<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/../includes/db.php';
require_once __DIR__.'/../includes/helpers.php';
require_once __DIR__.'/../includes/auth.php';
require_once __DIR__.'/../includes/grading.php';
require_role('academic_registrar');
$search=trim((string)($_GET['q']??''));
$student_id=(int)($_GET['id']??0);
$where=' WHERE 1=1';$params=[];
if($search!==''){$where.=' AND (s.registration_number LIKE ? OR s.student_number LIKE ? OR u.first_name LIKE ? OR u.last_name LIKE ? OR p.name LIKE ?)';$like='%'.$search.'%';array_push($params,$like,$like,$like,$like,$like);}
$students=db_all(
 'SELECT s.id,s.registration_number,s.student_number,s.study_status,s.current_year,u.first_name,u.last_name,p.name AS programme_name,d.name AS department_name,f.name AS faculty_name
  FROM students s JOIN users u ON u.id=s.user_id JOIN programmes p ON p.id=s.programme_id JOIN departments d ON d.id=p.department_id JOIN faculties f ON f.id=d.faculty_id'.$where.'
  ORDER BY u.last_name,u.first_name LIMIT 200',
 $params
);
$selected=$student_id?db_one(
 'SELECT s.*,u.first_name,u.last_name,u.email,u.phone,p.name AS programme_name,d.name AS department_name,f.name AS faculty_name
  FROM students s JOIN users u ON u.id=s.user_id JOIN programmes p ON p.id=s.programme_id JOIN departments d ON d.id=p.department_id JOIN faculties f ON f.id=d.faculty_id
  WHERE s.id=?',
 [$student_id]
):null;
$history=$selected?db_all(
 'SELECT se.academic_year,se.name AS semester_name,c.code,c.name,r.final_mark,r.grade,r.grade_point,r.status,r.published_at
  FROM results r JOIN enrolments e ON e.id=r.enrolment_id JOIN course_offerings co ON co.id=e.offering_id
  JOIN courses c ON c.id=co.course_id JOIN semesters se ON se.id=co.semester_id
  WHERE e.student_id=? ORDER BY se.start_date DESC,c.code',
 [(int)$selected['id']]
):[];
$cgpa=$selected?calculate_cgpa((int)$selected['id']):null;
$page_title='Student Academic Records';
include __DIR__.'/../includes/header.php';
include __DIR__.'/../includes/sidebar.php';
?>
<main class="main-shell"><header class="topbar"><div class="d-flex align-items-center gap-2"><button class="btn d-lg-none" onclick="toggleSidebar()"><i class="bi bi-list"></i></button><strong>Student Academic Records</strong></div><div class="user-chip"><div class="initials"><?=e($initials)?></div><strong><?=e($full_name)?></strong></div></header>
<div class="page-content"><div class="d-flex justify-content-between align-items-center mb-3"><h1 class="h4">Student Academic Records</h1></div>
<form class="card p-3 mb-3 d-flex gap-2"><input class="form-control" name="q" value="<?=e($search)?>" placeholder="Registration number, name or programme"><button class="btn btn-maroon">Search</button></form>
<div class="row g-3"><div class="<?= $selected?'col-lg-5':'col-12' ?>"><div class="card p-3"><div class="table-responsive"><table class="table"><thead><tr><th>Student</th><th>Programme</th><th>Status</th><th></th></tr></thead><tbody><?php foreach($students as $row):?><tr><td><strong><?=e($row['registration_number'])?></strong><div><?=e($row['first_name'].' '.$row['last_name'])?></div></td><td><?=e($row['programme_name'])?></td><td><?=e(ucfirst($row['study_status']))?></td><td><a class="btn btn-sm btn-outline-primary" href="?id=<?=(int)$row['id']?><?= $search?'&q='.rawurlencode($search):'' ?>">View</a></td></tr><?php endforeach;?></tbody></table></div></div></div>
<?php if($selected):?><div class="col-lg-7"><div class="card p-4 mb-3"><h2 class="h5"><?=e($selected['first_name'].' '.$selected['last_name'])?></h2><div class="row g-3 mt-1"><div class="col-md-6"><small class="text-muted">Registration number</small><div><?=e($selected['registration_number'])?></div></div><div class="col-md-6"><small class="text-muted">Student number</small><div><?=e($selected['student_number'])?></div></div><div class="col-md-6"><small class="text-muted">Programme</small><div><?=e($selected['programme_name'])?></div></div><div class="col-md-6"><small class="text-muted">Department / Faculty</small><div><?=e($selected['department_name'].' / '.$selected['faculty_name'])?></div></div><div class="col-md-6"><small class="text-muted">Email / Phone</small><div><?=e(($selected['email']??'').' / '.($selected['phone']??'Not provided'))?></div></div><div class="col-md-6"><small class="text-muted">CGPA</small><div class="fw-bold"><?=e($cgpa===null?'--':number_format($cgpa,2))?></div></div></div></div><div class="card p-4"><h2 class="h5">Academic Results</h2><div class="table-responsive"><table class="table"><thead><tr><th>Period</th><th>Course</th><th>Mark</th><th>Grade</th><th>Status</th></tr></thead><tbody><?php foreach($history as $row):?><tr><td><?=e($row['academic_year'].' '.$row['semester_name'])?></td><td><?=e($row['code'].' - '.$row['name'])?></td><td><?=e($row['final_mark']??'—')?></td><td><?=e($row['grade']??'—')?></td><td><?=e($row['published_at']?'Published':ucfirst($row['status']))?></td></tr><?php endforeach;?></tbody></table></div></div></div><?php endif;?></div>
</div></main><?php include __DIR__.'/../includes/footer.php'; ?>
