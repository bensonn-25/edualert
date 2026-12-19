<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/../includes/db.php';
require_once __DIR__.'/../includes/helpers.php';
require_once __DIR__.'/../includes/auth.php';
require_role('student');

$student = current_student();
$events = db_all(
    'SELECT event_type,title,event_date,detail,link FROM (
        SELECT "Assignment" AS event_type,a.title,DATE(a.due_at) AS event_date,
               CONCAT(c.code," · Assignment deadline") AS detail,
               "/student/assignments.php" AS link
        FROM assignments a
        JOIN course_offerings co ON co.id=a.offering_id
        JOIN courses c ON c.id=co.course_id
        JOIN enrolments e ON e.offering_id=a.offering_id AND e.student_id=? AND e.status="enrolled"
        WHERE a.publication_status="published" AND a.due_at IS NOT NULL
        UNION ALL
        SELECT "Assessment",a.title,DATE(a.due_at),
               CONCAT(c.code," · ",UPPER(a.type)," deadline"),
               "/student/quizzes.php"
        FROM assessments a
        JOIN course_offerings co ON co.id=a.offering_id
        JOIN courses c ON c.id=co.course_id
        JOIN enrolments e ON e.offering_id=a.offering_id AND e.student_id=? AND e.status="enrolled"
        WHERE a.publication_status="published" AND a.due_at IS NOT NULL
        UNION ALL
        SELECT "Quiz opens",q.title,DATE(q.opens_at),
               CONCAT(c.code," · Opens at ",TIME_FORMAT(q.opens_at,"%H:%i")),
               CONCAT("/student/quiz.php?id=",q.id)
        FROM online_quizzes q
        JOIN course_offerings co ON co.id=q.offering_id
        JOIN courses c ON c.id=co.course_id
        JOIN enrolments e ON e.offering_id=co.id AND e.student_id=? AND e.status="enrolled"
        WHERE q.status="published"
        UNION ALL
        SELECT "Quiz closes",q.title,DATE(q.closes_at),
               CONCAT(c.code," · Closes at ",TIME_FORMAT(q.closes_at,"%H:%i")),
               CONCAT("/student/quiz.php?id=",q.id)
        FROM online_quizzes q
        JOIN course_offerings co ON co.id=q.offering_id
        JOIN courses c ON c.id=co.course_id
        JOIN enrolments e ON e.offering_id=co.id AND e.student_id=? AND e.status="enrolled"
        WHERE q.status="published"
        UNION ALL
        SELECT "Learning session",ls.title,ls.session_date,
               CONCAT(c.code," · ",TIME_FORMAT(ls.start_time,"%H:%i"),"–",TIME_FORMAT(ls.end_time,"%H:%i")),
               CONCAT("/student/course.php?id=",ls.offering_id,"&tab=sessions")
        FROM learning_sessions ls
        JOIN course_offerings co ON co.id=ls.offering_id
        JOIN courses c ON c.id=co.course_id
        JOIN enrolments e ON e.offering_id=ls.offering_id AND e.student_id=? AND e.status="enrolled"
        WHERE ls.status="scheduled"
        UNION ALL
        SELECT "Academic event",ce.title,ce.event_date,
               COALESCE(ce.description,"University academic event"),
               "/student/calendar.php"
        FROM calendar_events ce
        WHERE ce.event_date IS NOT NULL
    ) AS learning_events
    ORDER BY event_date ASC,title ASC',
    [$student['id'],$student['id'],$student['id'],$student['id'],$student['id']]
);

$page_title='Learning Calendar';
include __DIR__.'/../includes/header.php';
include __DIR__.'/../includes/sidebar.php';
?>
<main class="main-shell">
    <header class="topbar"><div class="d-flex align-items-center gap-2"><button class="btn d-lg-none" onclick="toggleSidebar()"><i class="bi bi-list"></i></button><strong><?=e($page_title)?></strong></div><div class="user-chip"><div class="initials"><?=e($initials)?></div><strong><?=e($full_name)?></strong></div></header>
    <div class="page-content">
        <h1 class="h4 mb-4">Learning Calendar</h1>
        <div class="card p-4">
            <?php if(!$events):?><div class="empty-state">No learning deadlines or sessions are scheduled.</div><?php else:?>
                <?php foreach($events as $event):?><article class="d-flex justify-content-between align-items-start gap-3 border-bottom py-3"><div><span class="badge bg-secondary mb-1"><?=e($event['event_type'])?></span><strong class="d-block"><?=e($event['title'])?></strong><div class="text-muted small"><?=e(date('d F Y',strtotime($event['event_date'])))?> · <?=e($event['detail'])?></div></div><a class="btn btn-sm btn-outline-secondary" href="<?=e(BASE_URL.$event['link'])?>">Open</a></article><?php endforeach;?>
            <?php endif;?>
        </div>
    </div>
<?php include __DIR__.'/../includes/footer.php';?>
