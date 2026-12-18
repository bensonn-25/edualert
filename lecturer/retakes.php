<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/../includes/db.php';
require_once __DIR__.'/../includes/helpers.php';
require_once __DIR__.'/../includes/auth.php';
require_role('lecturer');
$lecturer_id=(int)current_user()['id'];

$records=db_all(
    'SELECT rr.*,c.code,c.name,u.first_name,u.last_name,s.student_number,
            co.id AS offering_id,se.academic_year,se.name AS semester_name
     FROM retake_records rr
     JOIN students s ON s.id=rr.student_id
     JOIN users u ON u.id=s.user_id
     JOIN courses c ON c.id=rr.course_id
     LEFT JOIN retake_registrations rgr ON rgr.retake_id=rr.retake_id
     LEFT JOIN course_offerings co ON co.id=COALESCE(rgr.offering_id,rr.offering_id)
     LEFT JOIN semesters se ON se.id=co.semester_id
     WHERE rr.authorization_status="approved" AND co.lecturer_id=?
     ORDER BY se.start_date DESC,c.code,u.last_name',
    [$lecturer_id]
);
$page_title='Retake Management';
include __DIR__.'/../includes/header.php';
include __DIR__.'/../includes/sidebar.php';
?>
<main class="main-shell"><header class="topbar"><div class="d-flex align-items-center gap-2"><button class="btn d-lg-none" onclick="toggleSidebar()"><i class="bi bi-list"></i></button><strong>Retake Management</strong></div><div class="user-chip"><div class="initials"><?=e($initials)?></div><strong><?=e($full_name)?></strong></div></header>
<div class="page-content"><h1 class="h4 mb-4">Students Taking Retakes</h1>
<div class="card p-4"><div class="table-responsive"><table class="table"><thead><tr><th>Student</th><th>Course</th><th>Type</th><th>Period</th><th>Academic Record</th></tr></thead><tbody>
<?php foreach($records as $row):?><tr><td><strong><?=e($row['student_number'])?></strong><div><?=e($row['first_name'].' '.$row['last_name'])?></div></td><td><?=e($row['code'].' - '.$row['name'])?></td><td><?=e(ucwords(str_replace('_',' ',$row['retake_type'])))?></td><td><?=e(($row['academic_year']??'').' '.($row['semester_name']??''))?></td><td><a class="btn btn-sm btn-outline-secondary" href="<?=e(BASE_URL.'/lecturer/course_students.php?offering_id='.(int)$row['offering_id'])?>">View course students</a></td></tr><?php endforeach;?>
</tbody></table><?php if(!$records):?><div class="empty-state"><i class="bi bi-person-x"></i><p>No authorized retake students are assigned to your offerings.</p></div><?php endif;?></div></div>
</div></main>
<?php include __DIR__.'/../includes/footer.php'; ?>
