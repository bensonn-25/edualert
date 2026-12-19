<?php
require_once __DIR__ . '/../../config.php';
require_once __DIR__ . '/../../includes/db.php';
require_once __DIR__ . '/../../includes/helpers.php';
require_once __DIR__ . '/../../includes/auth.php';
require_role('student');

$student = current_student();
$courses = db_all(
    'SELECT co.id AS offering_id,c.code,c.name,c.credit_units,co.course_overview,co.learning_objectives,
            se.academic_year,se.name AS semester_name,u.first_name,u.last_name
     FROM enrolments e
     JOIN course_offerings co ON co.id=e.offering_id
     JOIN courses c ON c.id=co.course_id
     JOIN semesters se ON se.id=co.semester_id
     JOIN users u ON u.id=co.lecturer_id
     WHERE e.student_id=? AND e.status="enrolled"
     ORDER BY c.code',
    [(int)$student['id']]
);
$page_title = 'Course Details';
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/sidebar.php';
?>
<main class="main-shell">
    <header class="topbar"><div class="d-flex align-items-center gap-2"><button class="btn d-lg-none" onclick="toggleSidebar()" aria-label="Open menu"><i class="bi bi-list"></i></button><strong><?=e($page_title)?></strong></div><div class="user-chip"><div class="initials"><?=e($initials)?></div><strong><?=e($full_name)?></strong></div></header>
    <div class="page-content">
        <div class="mb-4"><h1 class="h3 mb-1">Course Details</h1><p class="text-muted mb-0">Course information and workspaces for your confirmed enrolments.</p></div>
        <?php if(!$courses):?><section class="card p-4"><div class="empty-state">No confirmed course enrolments are available.</div></section>
        <?php else:?><div class="row g-3"><?php foreach($courses as $course):?><div class="col-xl-6"><article class="card p-4 h-100"><div class="d-flex justify-content-between gap-3"><div><span class="badge text-bg-light"><?=e($course['code'])?></span><h2 class="h5 mt-2"><?=e($course['name'])?></h2></div><span class="text-muted small"><?=e($course['credit_units'])?> credits</span></div><div class="small text-muted mb-3"><?=e($course['academic_year'].' · '.$course['semester_name'])?> · <?=e(trim($course['first_name'].' '.$course['last_name']))?></div><?php if($course['course_overview']):?><p><?=nl2br(e($course['course_overview']))?></p><?php endif;?><?php if($course['learning_objectives']):?><h3 class="h6">Learning objectives</h3><p><?=nl2br(e($course['learning_objectives']))?></p><?php endif;?><a class="btn btn-maroon mt-auto align-self-start" href="<?=e(BASE_URL.'/student/elearning/course.php?offering_id='.(int)$course['offering_id'])?>">Open course workspace</a></article></div><?php endforeach;?></div><?php endif;?>
    </div>
<?php include __DIR__ . '/../../includes/footer.php'; ?>
