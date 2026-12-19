<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/grading.php';
require_role('student');

$student = current_student();
if (!$student) {
    http_response_code(403);
    exit('Student profile not found.');
}
$student_id = (int) $student['id'];
$user_id = (int) current_user()['id'];
$current_semester = db_one(
    'SELECT id,academic_year,name
     FROM semesters WHERE is_current=1 ORDER BY start_date DESC LIMIT 1'
);
$programme = db_one(
    'SELECT p.name AS programme_name,d.name AS department_name,f.name AS faculty_name
     FROM programmes p
     LEFT JOIN departments d ON d.id=p.department_id
     LEFT JOIN faculties f ON f.id=d.faculty_id
     WHERE p.id=?',
    [(int) $student['programme_id']]
);
$course_count = (int) db_one(
    'SELECT COUNT(*) AS count
     FROM enrolments e
     JOIN course_offerings co ON co.id=e.offering_id
     WHERE e.student_id=? AND e.status="enrolled"
       AND (? IS NULL OR co.semester_id=?)',
    [$student_id,$current_semester['id']??null,$current_semester['id']??null]
)['count'];
$current_semester_credits = $current_semester
    ? db_one(
        'SELECT COALESCE(SUM(c.credit_units),0) AS total
         FROM enrolments e
         JOIN course_offerings co ON co.id=e.offering_id
         JOIN courses c ON c.id=co.course_id
         WHERE e.student_id=? AND e.status="enrolled" AND co.semester_id=?',
        [$student_id,(int)$current_semester['id']]
    )
    : null;
$cgpa = calculate_cgpa($student_id);
$study_year = (int) ($student['current_year'] ?? 0);
$unread_notifications = (int) db_one(
    'SELECT COUNT(*) AS count FROM notifications WHERE user_id=? AND is_read=0',
    [$user_id]
)['count'];
$courses = db_all(
    'SELECT co.id AS offering_id,co.semester_id,co.status AS offering_status,e.is_retake,
            c.code,c.name,c.credit_units
     FROM enrolments e
     JOIN course_offerings co ON co.id=e.offering_id
     JOIN courses c ON c.id=co.course_id
     WHERE e.student_id=? AND e.status="enrolled"
       AND (? IS NULL OR co.semester_id=?)
     ORDER BY c.code LIMIT 6',
    [$student_id,$current_semester['id']??null,$current_semester['id']??null]
);
$upcoming_events = db_all(
    'SELECT event_type,title,event_at,course_code,detail,link FROM (
        SELECT "Assignment deadline" AS event_type,a.title,a.due_at AS event_at,c.code AS course_code,
               c.name AS detail,"/student/assignments.php" AS link
        FROM assignments a
        JOIN course_offerings co ON co.id=a.offering_id
        JOIN courses c ON c.id=co.course_id
        JOIN enrolments e ON e.offering_id=co.id AND e.student_id=? AND e.status="enrolled"
        WHERE a.publication_status="published" AND a.due_at IS NOT NULL
        UNION ALL
        SELECT CONCAT(UPPER(a.type)," deadline"),a.title,a.due_at,c.code,c.name,
               "/student/elearning/assessments.php"
        FROM assessments a
        JOIN course_offerings co ON co.id=a.offering_id
        JOIN courses c ON c.id=co.course_id
        JOIN enrolments e ON e.offering_id=co.id AND e.student_id=? AND e.status="enrolled"
        WHERE a.publication_status="published" AND a.due_at IS NOT NULL
          AND a.type IN ("quiz","test","exam")
          AND NOT EXISTS (SELECT 1 FROM online_quizzes q WHERE q.assessment_id=a.id)
        UNION ALL
        SELECT "Quiz opens",q.title,q.opens_at,c.code,c.name,CONCAT("/student/quiz.php?id=",q.id)
        FROM online_quizzes q
        JOIN course_offerings co ON co.id=q.offering_id
        JOIN courses c ON c.id=co.course_id
        JOIN enrolments e ON e.offering_id=co.id AND e.student_id=? AND e.status="enrolled"
        WHERE q.status="published"
        UNION ALL
        SELECT "Quiz closes",q.title,q.closes_at,c.code,c.name,CONCAT("/student/quiz.php?id=",q.id)
        FROM online_quizzes q
        JOIN course_offerings co ON co.id=q.offering_id
        JOIN courses c ON c.id=co.course_id
        JOIN enrolments e ON e.offering_id=co.id AND e.student_id=? AND e.status="enrolled"
        WHERE q.status="published"
        UNION ALL
        SELECT "Learning session",ls.title,
               TIMESTAMP(ls.session_date,ls.start_time),c.code,
               CONCAT(c.name," · ",TIME_FORMAT(ls.start_time,"%H:%i"),"–",TIME_FORMAT(ls.end_time,"%H:%i")),
               CONCAT("/student/course.php?id=",ls.offering_id,"&tab=sessions")
        FROM learning_sessions ls
        JOIN course_offerings co ON co.id=ls.offering_id
        JOIN courses c ON c.id=co.course_id
        JOIN enrolments e ON e.offering_id=co.id AND e.student_id=? AND e.status="enrolled"
        WHERE ls.status="scheduled"
        UNION ALL
        SELECT "Academic event",ce.title,TIMESTAMP(ce.event_date,"23:59:59"),NULL,
               COALESCE(ce.description,"University academic event"),"/student/calendar.php"
        FROM calendar_events ce
        WHERE ce.event_date IS NOT NULL
    ) AS events
    WHERE event_at>=NOW()
    ORDER BY event_at,title LIMIT 6',
    [$student_id,$student_id,$student_id,$student_id,$student_id]
);
$announcements = db_all(
    'SELECT ca.id,ca.offering_id,ca.title,ca.message,ca.published_at,c.code
     FROM course_announcements ca
     JOIN course_offerings co ON co.id=ca.offering_id
     JOIN courses c ON c.id=co.course_id
     JOIN enrolments e ON e.offering_id=co.id AND e.student_id=? AND e.status="enrolled"
     WHERE ca.publication_status="published"
     ORDER BY ca.published_at DESC,ca.created_at DESC LIMIT 4',
    [$student_id]
);

$page_title = 'Dashboard';
include __DIR__ . '/../includes/header.php';
include __DIR__ . '/../includes/sidebar.php';
?>
<main class="main-shell">
    <header class="topbar">
        <div class="d-flex align-items-center gap-2"><button class="btn d-lg-none" onclick="toggleSidebar()" aria-label="Open menu"><i class="bi bi-list"></i></button><strong><?=e($page_title)?></strong></div>
        <div class="d-flex align-items-center gap-3"><a class="btn position-relative" href="<?=e(BASE_URL.'/student/notifications.php')?>" aria-label="<?=e($unread_notifications.' unread notifications')?>"><i class="bi bi-bell"></i><span class="badge rounded-pill bg-danger notification-badge"><?=number_format($unread_notifications)?></span></a><div class="user-chip"><div class="initials"><?=e($initials)?></div><div class="d-none d-md-block"><strong><?=e($full_name)?></strong></div></div></div>
    </header>
    <div class="page-content">
        <section class="card p-3 mb-4" style="border-left:4px solid var(--maroon)">
            <div class="d-flex flex-wrap justify-content-between align-items-center gap-3">
                <div><h1 class="h4 mb-1">Welcome back, <?=e($full_name)?></h1><div class="small text-muted"><?=e($student['registration_number']??'')?> · <?=e(date('l, d F Y'))?></div></div>
                <a class="btn btn-outline-secondary" href="<?=e(BASE_URL.'/student/profile.php')?>">Student Center</a>
            </div>
            <div class="d-flex flex-wrap gap-3 mt-3 small text-muted">
                <span><i class="bi bi-mortarboard me-1"></i><?=e($programme['programme_name']??'Programme not assigned')?></span>
                <span><i class="bi bi-building me-1"></i><?=e($programme['department_name']??'Department not assigned')?></span>
                <span><i class="bi bi-calendar3 me-1"></i>Year <?= $study_year>0?e($study_year):'Not set' ?></span>
                <span><i class="bi bi-clock me-1"></i><?=e($current_semester?($current_semester['name'].' · '.$current_semester['academic_year']):'Current semester not set')?></span>
            </div>
        </section>

        <div class="row g-3 mb-4">
            <div class="col-sm-6 col-xl-3"><div class="card stat-card h-100"><div class="stat-icon purple"><i class="bi bi-graph-up"></i></div><div><small class="text-muted">Current CGPA</small><h2 class="h4 mb-0"><?=$cgpa===null?'--':e(number_format($cgpa,2))?></h2><?php if($cgpa===null):?><small class="text-muted">No approved results yet</small><?php endif;?></div></div></div>
            <div class="col-sm-6 col-xl-3"><div class="card stat-card h-100"><div class="stat-icon blue"><i class="bi bi-stack"></i></div><div><small class="text-muted">Credit Units</small><h2 class="h4 mb-0"><?=$current_semester_credits?e(rtrim(rtrim(number_format((float)$current_semester_credits['total'],1),'0'),'.')):'--'?></h2><small class="text-muted">Current semester</small></div></div></div>
            <div class="col-sm-6 col-xl-3"><div class="card stat-card h-100"><div class="stat-icon green"><i class="bi bi-book-half"></i></div><div><small class="text-muted">Enrolled Courses</small><h2 class="h4 mb-0"><?=number_format($course_count)?></h2><small class="text-muted">Confirmed enrolments</small></div></div></div>
            <div class="col-sm-6 col-xl-3"><div class="card stat-card h-100"><div class="stat-icon yellow"><i class="bi bi-calendar-date"></i></div><div><small class="text-muted">Study Year</small><h2 class="h4 mb-0"><?=$study_year>0?e($study_year):'--'?></h2><small class="text-muted">Current academic level</small></div></div></div>
        </div>

        <section class="card p-4 mb-4">
            <div class="d-flex justify-content-between align-items-center gap-3 mb-3"><h2 class="h5 mb-0"><i class="bi bi-journal-bookmark text-primary me-2"></i>Current Courses</h2><span class="badge rounded-pill text-bg-light"><?=number_format($course_count)?> courses</span></div>
            <?php if(!$courses):?><div class="empty-state py-4"><i class="bi bi-journal-x"></i><h3 class="h6 mt-2">No confirmed courses</h3><p class="mb-0">Your current courses will appear here after enrolment is confirmed.</p></div>
            <?php else:?><div class="row g-3"><?php foreach($courses as $course):$course_status=$current_semester&&$course['offering_status']==='active'?'In Progress':($course['is_retake']?'Retake':'Enrolled');?><div class="col-lg-4 col-md-6"><a class="text-decoration-none" href="<?=e(BASE_URL.'/student/elearning/course.php?offering_id='.(int)$course['offering_id'])?>"><article class="card p-3 h-100 dashboard-course-card"><div class="d-flex justify-content-between align-items-start gap-2"><span class="badge text-bg-light"><?=e($course['code'])?></span><span class="badge rounded-pill text-bg-light"><?=e(rtrim(rtrim(number_format((float)$course['credit_units'],1),'0'),'.'))?> CU</span></div><h3 class="h6 text-dark mt-2 mb-0"><?=e($course['name'])?></h3><div class="dashboard-course-status"><span aria-hidden="true"></span><?=e($course_status)?></div></article></a></div><?php endforeach;?></div><?php if($course_count>count($courses)):?><div class="text-end mt-3"><a href="<?=e(BASE_URL.'/student/courses.php')?>">View all courses <i class="bi bi-chevron-right"></i></a></div><?php endif;?><?php endif;?>
        </section>

        <div class="row g-4">
            <div class="col-lg-8">
                <section class="card p-4 h-100">
                    <div class="d-flex justify-content-between align-items-center mb-3"><h2 class="h5 mb-0"><i class="bi bi-calendar-check text-primary me-2"></i>Upcoming Events</h2><a class="small text-decoration-none" href="<?=e(BASE_URL.'/student/calendar.php')?>">View calendar <i class="bi bi-chevron-right"></i></a></div>
                    <?php if(!$upcoming_events):?><div class="empty-state py-4"><i class="bi bi-calendar3"></i><p class="mt-2 mb-0">No upcoming events</p></div>
                    <?php else:foreach($upcoming_events as $event):?><article class="d-flex justify-content-between align-items-center gap-3 border-top py-3"><div><span class="badge text-bg-light mb-1"><?=e($event['event_type'])?></span><strong class="d-block"><?=e($event['title'])?></strong><small class="text-muted"><?=!empty($event['course_code'])?e($event['course_code'].' · '):''?><?=e($event['detail'])?></small></div><div class="text-end flex-shrink-0"><small class="d-block text-muted"><?=e(date('d M Y',strtotime($event['event_at'])))?></small><?php if($event['event_type']!=='Academic event'):?><strong class="small"><?=e(date('g:i A',strtotime($event['event_at'])))?></strong><?php endif;?><a class="d-block small" href="<?=e(BASE_URL.$event['link'])?>">Open</a></div></article><?php endforeach;endif;?>
                </section>
            </div>
            <div class="col-lg-4">
                <section class="card p-4 h-100">
                    <div class="d-flex justify-content-between align-items-center mb-3"><h2 class="h5 mb-0"><i class="bi bi-megaphone text-primary me-2"></i>Announcements</h2><a class="small text-decoration-none" href="<?=e(BASE_URL.'/student/elearning/index.php')?>">E-learning</a></div>
                    <?php if(!$announcements):?><div class="empty-state py-4"><i class="bi bi-megaphone"></i><p class="mt-2 mb-0">No announcements</p></div>
                    <?php else:foreach($announcements as $announcement):?><article class="border-top py-3"><a class="text-decoration-none text-dark" href="<?=e(BASE_URL.'/student/course.php?id='.(int)$announcement['offering_id'].'&tab=announcements')?>"><strong><?=e($announcement['title'])?></strong></a><div class="small text-muted mt-1"><?=e($announcement['code'])?><?=!empty($announcement['published_at'])?' · '.e(date('d M Y',strtotime($announcement['published_at']))):''?></div><p class="small mb-0 mt-2"><?=e(mb_strimwidth(strip_tags($announcement['message']),0,130,'…'))?></p></article><?php endforeach;endif;?>
                </section>
            </div>
        </div>
    </div>
<?php include __DIR__ . '/../includes/footer.php'; ?>
