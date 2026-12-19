<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/auth.php';
require_role('student');

$student = current_student();
if (!$student) {
    http_response_code(403);
    exit('Student profile not found.');
}
$courses = db_all(
    'SELECT co.id AS offering_id,c.code,c.name,c.credit_units,se.academic_year,se.name AS semester_name
     FROM enrolments e
     JOIN course_offerings co ON co.id=e.offering_id
     JOIN courses c ON c.id=co.course_id
     JOIN semesters se ON se.id=co.semester_id
     WHERE e.student_id=? AND e.status="enrolled"
     ORDER BY se.start_date DESC,c.code',
    [(int)$student['id']]
);
$page_title = 'My Courses';
include __DIR__ . '/../includes/header.php';
include __DIR__ . '/../includes/sidebar.php';
?>
<main class="main-shell">
    <header class="topbar"><div class="d-flex align-items-center gap-2"><button class="btn d-lg-none" onclick="toggleSidebar()" aria-label="Open menu"><i class="bi bi-list"></i></button><strong><?=e($page_title)?></strong></div><div class="user-chip"><div class="initials"><?=e($initials)?></div><strong><?=e($full_name)?></strong></div></header>
    <div class="page-content">
        <div class="d-flex justify-content-between align-items-start gap-3 mb-4"><div><h1 class="h3 mb-1">My Courses</h1><p class="text-muted mb-0">Confirmed course enrolments and their learning workspaces.</p></div><a class="btn btn-maroon" href="<?=e(BASE_URL.'/student/elearning/index.php')?>">E-learning Centre</a></div>
        <?php if(!$courses):?><section class="card p-4"><div class="empty-state"><i class="bi bi-journal-x"></i><h2 class="h6 mt-3">No confirmed courses</h2><p class="mb-0">Courses will appear here after your enrolment is confirmed.</p><a class="btn btn-sm btn-maroon mt-2" href="<?=e(BASE_URL.'/student/enrolment.php')?>">Course Enrolment</a></div></section>
        <?php else:?><div class="row g-3"><?php foreach($courses as $course):?><div class="col-md-6"><a class="text-decoration-none" href="<?=e(BASE_URL.'/student/elearning/course.php?offering_id='.(int)$course['offering_id'])?>"><article class="card p-3 h-100"><div class="d-flex align-items-start justify-content-between gap-3"><div><strong class="text-dark"><?=e($course['code'])?></strong><div class="text-secondary"><?=e($course['name'])?></div><div class="small text-muted mt-2"><?=e($course['academic_year'].' · '.$course['semester_name'])?></div></div><span class="badge text-bg-light"><?=e($course['credit_units'])?> credits</span></div><span class="small text-primary mt-3">Open course workspace <i class="bi bi-arrow-up-right"></i></span></article></a></div><?php endforeach;?></div><?php endif;?>
    </div>
<?php include __DIR__ . '/../includes/footer.php'; ?>
