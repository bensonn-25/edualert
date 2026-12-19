<?php
require_once __DIR__ . '/../../config.php';
require_once __DIR__ . '/../../includes/db.php';
require_once __DIR__ . '/../../includes/helpers.php';
require_once __DIR__ . '/../../includes/auth.php';
require_role('student');

$student = current_student();
$submissions = db_all(
     'SELECT * FROM (
         SELECT sub.id,sub.submitted_at,sub.marks,a.title,a.max_marks,
                c.code,c.name AS course_name,"Assignment" AS activity_type
         FROM submissions sub
         JOIN assignments a ON a.id=sub.assignment_id
         JOIN course_offerings co ON co.id=a.offering_id
         JOIN courses c ON c.id=co.course_id
         JOIN enrolments e ON e.offering_id=co.id AND e.student_id=sub.student_id AND e.status="enrolled"
         WHERE sub.student_id=?
         UNION ALL
         SELECT qa.id,qa.submitted_at,NULL AS marks,q.title,q.max_marks,
                c.code,c.name AS course_name,"Quiz" AS activity_type
         FROM quiz_attempts qa
         JOIN online_quizzes q ON q.id=qa.quiz_id
         JOIN course_offerings co ON co.id=q.offering_id
         JOIN courses c ON c.id=co.course_id
         JOIN enrolments e ON e.id=qa.enrolment_id AND e.student_id=? AND e.status="enrolled"
         WHERE qa.submitted_at IS NOT NULL
     ) AS activity_submissions
     ORDER BY submitted_at DESC',
     [(int)$student['id'],(int)$student['id']]
);
$page_title = 'My Submissions';
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/sidebar.php';
?>
<main class="main-shell">
    <header class="topbar"><div class="d-flex align-items-center gap-2"><button class="btn d-lg-none" onclick="toggleSidebar()" aria-label="Open menu"><i class="bi bi-list"></i></button><strong><?=e($page_title)?></strong></div><div class="user-chip"><div class="initials"><?=e($initials)?></div><strong><?=e($full_name)?></strong></div></header>
    <div class="page-content">
        <div class="mb-4"><h1 class="h3 mb-1">My Submissions</h1><p class="text-muted mb-0">Your assignment submission history and released marks.</p></div>
        <section class="card p-4">
            <?php if(!$submissions):?><div class="empty-state"><i class="bi bi-file-earmark-arrow-up fs-2"></i><h2 class="h6 mt-3">No submissions yet</h2><p class="mb-0">Submitted assignment work will appear here.</p></div>
            <?php else:?><div class="table-responsive"><table class="table align-middle"><thead><tr><th>Activity</th><th>Course</th><th>Submitted</th><th>Status</th><th>Mark</th></tr></thead><tbody><?php foreach($submissions as $submission):?><tr><td><span class="badge text-bg-light me-1"><?=e($submission['activity_type'])?></span><?=e($submission['title'])?></td><td><?=e($submission['code'].' · '.$submission['course_name'])?></td><td><?=e(date('d M Y, g:i A',strtotime($submission['submitted_at'])))?></td><td><span class="badge <?=$submission['marks']!==null?'bg-success':'bg-secondary'?>"><?=$submission['marks']!==null?'Marked':'Submitted · awaiting mark'?></span></td><td><?=$submission['marks']!==null?e($submission['marks'].' / '.$submission['max_marks']):'—'?></td></tr><?php endforeach;?></tbody></table></div><?php endif;?>
        </section>
    </div>
<?php include __DIR__ . '/../../includes/footer.php'; ?>
