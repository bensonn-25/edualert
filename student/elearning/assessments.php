<?php
require_once __DIR__ . '/../../config.php';
require_once __DIR__ . '/../../includes/db.php';
require_once __DIR__ . '/../../includes/helpers.php';
require_once __DIR__ . '/../../includes/auth.php';
require_role('student');

$student = current_student();
$assessments = db_all(
    'SELECT a.id,a.title,a.type,a.due_at,a.max_marks,c.code,c.name AS course_name
     FROM assessments a
     JOIN course_offerings co ON co.id=a.offering_id
     JOIN courses c ON c.id=co.course_id
     JOIN enrolments e ON e.offering_id=co.id AND e.student_id=? AND e.status="enrolled"
     WHERE a.publication_status="published"
       AND NOT EXISTS (SELECT 1 FROM online_quizzes q WHERE q.assessment_id=a.id)
     ORDER BY a.due_at IS NULL,a.due_at,a.title',
    [(int)$student['id']]
);
$page_title = 'Assessments';
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/sidebar.php';
?>
<main class="main-shell">
    <header class="topbar"><div class="d-flex align-items-center gap-2"><button class="btn d-lg-none" onclick="toggleSidebar()" aria-label="Open menu"><i class="bi bi-list"></i></button><strong><?=e($page_title)?></strong></div><div class="user-chip"><div class="initials"><?=e($initials)?></div><strong><?=e($full_name)?></strong></div></header>
    <div class="page-content">
        <div class="d-flex flex-wrap justify-content-between align-items-start gap-3 mb-4"><div><h1 class="h3 mb-1">Assessments</h1><p class="text-muted mb-0">Published quizzes, tests and other assessed course activities.</p></div><a class="btn btn-outline-secondary" href="<?=e(BASE_URL.'/student/quizzes.php')?>">Online quizzes</a></div>
        <section class="card p-4">
            <?php if(!$assessments):?><div class="empty-state">No other published assessments are available for your courses.</div>
            <?php else:?><div class="table-responsive"><table class="table align-middle"><thead><tr><th>Assessment</th><th>Course</th><th>Type</th><th>Due</th><th>Maximum</th></tr></thead><tbody><?php foreach($assessments as $assessment):?><tr><td><?=e($assessment['title'])?></td><td><?=e($assessment['code'].' · '.$assessment['course_name'])?></td><td><?=e(ucfirst($assessment['type']))?></td><td><?=$assessment['due_at']?e(date('d M Y, g:i A',strtotime($assessment['due_at']))):'Not scheduled'?></td><td><?=e($assessment['max_marks'])?></td></tr><?php endforeach;?></tbody></table></div><?php endif;?>
        </section>
    </div>
<?php include __DIR__ . '/../../includes/footer.php'; ?>
