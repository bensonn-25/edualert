<?php
require_once __DIR__ . '/../../config.php';
require_once __DIR__ . '/../../includes/db.php';
require_once __DIR__ . '/../../includes/helpers.php';
require_once __DIR__ . '/../../includes/auth.php';
require_role('student');

$student = current_student();
$student_id = (int) $student['id'];
$course_count = (int) db_one(
    'SELECT COUNT(*) AS count FROM enrolments WHERE student_id=? AND status="enrolled"',
    [$student_id]
)['count'];
$submission_count = (int) db_one(
    'SELECT COUNT(*) AS count
     FROM submissions sub
     JOIN assignments a ON a.id=sub.assignment_id
     JOIN enrolments e ON e.offering_id=a.offering_id AND e.student_id=sub.student_id AND e.status="enrolled"
     WHERE sub.student_id=? AND DATE(sub.submitted_at)=CURDATE()',
    [$student_id]
)['count'];
$pending_deadlines = (int) db_one(
    'SELECT COUNT(*) AS count FROM (
        SELECT a.id FROM assignments a
        JOIN enrolments e ON e.offering_id=a.offering_id AND e.student_id=? AND e.status="enrolled"
        LEFT JOIN submissions sub ON sub.assignment_id=a.id AND sub.student_id=e.student_id
        WHERE a.publication_status="published" AND a.due_at>=NOW() AND sub.id IS NULL
        UNION ALL
        SELECT a.id FROM assessments a
        JOIN enrolments e ON e.offering_id=a.offering_id AND e.student_id=? AND e.status="enrolled"
        WHERE a.publication_status="published" AND a.due_at>=NOW()
          AND a.type IN ("quiz","test","exam")
          AND NOT EXISTS (SELECT 1 FROM online_quizzes q WHERE q.assessment_id=a.id)
        UNION ALL
        SELECT q.id FROM online_quizzes q
        JOIN enrolments e ON e.offering_id=q.offering_id AND e.student_id=? AND e.status="enrolled"
        WHERE q.status="published" AND q.closes_at>=NOW()
          AND (SELECT COUNT(*) FROM quiz_attempts qa WHERE qa.quiz_id=q.id AND qa.enrolment_id=e.id)<q.attempt_limit
    ) AS deadlines',
    [$student_id,$student_id,$student_id]
)['count'];
$classes_today = (int) db_one(
    'SELECT COUNT(*) AS count
     FROM learning_sessions ls
     JOIN enrolments e ON e.offering_id=ls.offering_id AND e.student_id=? AND e.status="enrolled"
     WHERE ls.status="scheduled" AND ls.session_date=CURDATE()',
    [$student_id]
)['count'];
$courses = db_all(
    'SELECT co.id,c.code,c.name
     FROM enrolments e
     JOIN course_offerings co ON co.id=e.offering_id
     JOIN courses c ON c.id=co.course_id
     WHERE e.student_id=? AND e.status="enrolled"
     ORDER BY c.code LIMIT 6',
    [$student_id]
);
$today_classes = db_all(
    'SELECT ls.id,ls.offering_id,ls.title,ls.session_type,ls.start_time,ls.end_time,ls.venue,ls.meeting_link,
            c.code,c.name AS course_name
     FROM learning_sessions ls
     JOIN course_offerings co ON co.id=ls.offering_id
     JOIN courses c ON c.id=co.course_id
     JOIN enrolments e ON e.offering_id=co.id AND e.student_id=? AND e.status="enrolled"
     WHERE ls.status="scheduled" AND ls.session_date=CURDATE()
     ORDER BY ls.start_time LIMIT 6',
    [$student_id]
);
$deadlines = db_all(
    'SELECT * FROM (
        SELECT "Assignment" AS event_type,a.title,a.due_at,c.code,co.id AS offering_id
        FROM assignments a
        JOIN course_offerings co ON co.id=a.offering_id
        JOIN courses c ON c.id=co.course_id
        JOIN enrolments e ON e.offering_id=co.id AND e.student_id=? AND e.status="enrolled"
        LEFT JOIN submissions sub ON sub.assignment_id=a.id AND sub.student_id=e.student_id
        WHERE a.publication_status="published" AND a.due_at>=NOW() AND sub.id IS NULL
        UNION ALL
        SELECT UPPER(a.type),a.title,a.due_at,c.code,co.id
        FROM assessments a
        JOIN course_offerings co ON co.id=a.offering_id
        JOIN courses c ON c.id=co.course_id
        JOIN enrolments e ON e.offering_id=co.id AND e.student_id=? AND e.status="enrolled"
        WHERE a.publication_status="published" AND a.due_at>=NOW()
          AND a.type IN ("quiz","test","exam")
          AND NOT EXISTS (SELECT 1 FROM online_quizzes q WHERE q.assessment_id=a.id)
        UNION ALL
        SELECT "Quiz",q.title,q.closes_at,c.code,co.id
        FROM online_quizzes q
        JOIN course_offerings co ON co.id=q.offering_id
        JOIN courses c ON c.id=co.course_id
        JOIN enrolments e ON e.offering_id=co.id AND e.student_id=? AND e.status="enrolled"
        WHERE q.status="published" AND q.closes_at>=NOW()
    ) AS due_items
    ORDER BY due_at LIMIT 5',
    [$student_id,$student_id,$student_id]
);
$recent_submissions = db_all(
    'SELECT sub.id,sub.submitted_at,sub.marks,a.title,c.code,c.name AS course_name
     FROM submissions sub
     JOIN assignments a ON a.id=sub.assignment_id
     JOIN course_offerings co ON co.id=a.offering_id
     JOIN courses c ON c.id=co.course_id
     JOIN enrolments e ON e.offering_id=co.id AND e.student_id=sub.student_id AND e.status="enrolled"
     WHERE sub.student_id=?
     ORDER BY sub.submitted_at DESC LIMIT 5',
    [$student_id]
);
$latest_materials = db_all(
    'SELECT m.id,m.title,m.category,m.file_path,m.resource_url,m.available_at,m.uploaded_at,
            c.code,c.name AS course_name
     FROM materials m
     JOIN course_offerings co ON co.id=m.offering_id
     JOIN courses c ON c.id=co.course_id
     WHERE EXISTS (
         SELECT 1 FROM enrolments e
         WHERE e.offering_id=co.id AND e.student_id=? AND e.status="enrolled"
     )
       AND (m.publication_status="published"
            OR (m.publication_status="scheduled" AND m.available_at IS NOT NULL AND m.available_at<=NOW()))
       AND (m.available_at IS NULL OR m.available_at<=NOW())
       AND m.is_restricted=0
       AND (m.topic_id IS NULL OR EXISTS (
           SELECT 1 FROM course_topics t
           WHERE t.id=m.topic_id AND t.status="published" AND (t.available_at IS NULL OR t.available_at<=NOW())
       ))
     ORDER BY m.uploaded_at DESC,m.id DESC LIMIT 5',
    [$student_id]
);

$page_title = 'E-learning Dashboard';
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/sidebar.php';
?>
<main class="main-shell">
    <header class="topbar elearning-topbar">
        <div class="elearning-topbar-title">
            <button class="btn d-lg-none elearning-menu-toggle" onclick="toggleSidebar()" aria-label="Open menu"><i class="bi bi-list"></i></button>
            <span class="elearning-title-mark"><i class="bi bi-mortarboard-fill" aria-hidden="true"></i></span>
            <div class="lh-sm"><strong class="d-block"><?=e($page_title)?></strong><small class="text-muted d-none d-sm-block">Courses, classes and learning resources</small></div>
        </div>
        <div class="elearning-topbar-actions">
            <a class="btn btn-sm btn-maroon elearning-browse-button" href="<?=e(BASE_URL.'/student/elearning/courses.php')?>" aria-label="Browse courses"><i class="bi bi-journals me-sm-1" aria-hidden="true"></i><span class="d-none d-sm-inline">Browse Courses</span></a>
            <div class="elearning-profile-chip">
                <img class="elearning-profile-picture" src="<?=e(profile_picture_src($current_user))?>" alt="<?=e($full_name)?> profile picture">
                <div class="elearning-profile-meta d-none d-md-flex"><strong><?=e($full_name)?></strong><small>Student</small></div>
            </div>
        </div>
    </header>
    <div class="page-content">
        <div class="mb-4"><h1 class="h4 mb-1">Welcome back, <?=e($full_name)?></h1><small class="text-muted"><i class="bi bi-calendar3 me-1"></i><?=e(date('l, d F Y'))?></small></div>
        <div class="row g-3 mb-4">
            <?php foreach([
                ['Enrolled Courses',$course_count,'bi-journal-bookmark','purple'],
                ['Submissions Today',$submission_count,'bi-check2-all','green'],
                ['Pending Deadlines',$pending_deadlines,'bi-exclamation-square','yellow'],
                ['Classes Today',$classes_today,'bi-camera-video','blue'],
            ] as [$label,$value,$icon,$color]):?>
                <div class="col-6 col-xl-3"><div class="card stat-card h-100"><div class="stat-icon <?=e($color)?>"><i class="bi <?=e($icon)?>"></i></div><div><h2 class="h3 mb-0"><?=number_format((int)$value)?></h2><small class="text-muted"><?=e($label)?></small></div></div></div>
            <?php endforeach;?>
        </div>
        <div class="row g-4">
            <div class="col-xl-7">
                <section class="card p-4 mb-4 h-100">
                    <div class="d-flex justify-content-between align-items-center mb-3"><h2 class="h5 mb-0"><i class="bi bi-camera-video text-primary me-2"></i>Today's Online Classes</h2><a class="small text-decoration-none" href="<?=e(BASE_URL.'/student/elearning/online-classes.php')?>">View all <i class="bi bi-chevron-right"></i></a></div>
                    <?php if(!$today_classes):?><div class="empty-state py-5"><i class="bi bi-camera-video-off fs-2"></i><h3 class="h6 mt-3">No classes scheduled for today</h3><p class="mb-0">Check your upcoming classes in the calendar.</p></div>
                    <?php else:foreach($today_classes as $class):?><article class="border-top py-3 d-flex justify-content-between gap-3"><div><strong><?=e($class['title'])?></strong><div class="small text-muted"><?=e($class['code'].' · '.$class['course_name'])?> · <?=e(ucfirst($class['session_type']))?></div><div class="small"><?=e(substr($class['start_time'],0,5).'–'.substr($class['end_time'],0,5))?><?=!empty($class['venue'])?' · '.e($class['venue']):''?></div></div><?php if($class['meeting_link']):?><a class="btn btn-sm btn-outline-secondary align-self-center" href="<?=e($class['meeting_link'])?>" target="_blank" rel="noopener noreferrer">Join</a><?php endif;?></article><?php endforeach;endif;?>
                </section>
                <section class="card p-4">
                    <div class="d-flex justify-content-between align-items-center mb-3"><h2 class="h5 mb-0"><i class="bi bi-journal-bookmark text-primary me-2"></i>My Courses</h2><a class="small text-decoration-none" href="<?=e(BASE_URL.'/student/elearning/courses.php')?>">View all <i class="bi bi-chevron-right"></i></a></div>
                    <?php if(!$courses):?><div class="empty-state">No confirmed course enrolments are available.</div><?php else:?><div class="row g-3"><?php foreach($courses as $course):?><div class="col-md-6"><a class="text-decoration-none" href="<?=e(BASE_URL.'/student/elearning/course.php?offering_id='.(int)$course['id'])?>"><div class="card p-3 h-100"><strong class="text-dark"><?=e($course['code'])?></strong><span class="text-muted small"><?=e($course['name'])?></span><span class="small text-primary mt-2">Open course <i class="bi bi-arrow-up-right"></i></span></div></a></div><?php endforeach;?></div><?php endif;?>
                </section>
            </div>
            <div class="col-xl-5">
                <section class="card p-4 mb-4">
                    <div class="d-flex justify-content-between align-items-center mb-3"><h2 class="h5 mb-0"><i class="bi bi-exclamation-square text-warning me-2"></i>Upcoming Deadlines</h2><a class="small text-decoration-none" href="<?=e(BASE_URL.'/student/elearning/assessments.php')?>">View all <i class="bi bi-chevron-right"></i></a></div>
                    <?php if(!$deadlines):?><div class="empty-state py-4">No upcoming deadlines.</div><?php else:foreach($deadlines as $item):?><article class="border-top py-3"><div class="d-flex justify-content-between gap-3"><div><strong><?=e($item['title'])?></strong><div class="small text-muted"><?=e($item['code'].' · '.$item['event_type'])?></div></div><span class="badge bg-warning-subtle text-dark align-self-start"><?=e(date('d M, g:i A',strtotime($item['due_at'])))?></span></div></article><?php endforeach;endif;?>
                </section>
                <section class="card p-4 mb-4">
                    <div class="d-flex justify-content-between align-items-center mb-3"><h2 class="h5 mb-0"><i class="bi bi-cloud-arrow-up text-success me-2"></i>Recent Submissions</h2><a class="small text-decoration-none" href="<?=e(BASE_URL.'/student/elearning/submissions.php')?>">View all <i class="bi bi-chevron-right"></i></a></div>
                    <?php if(!$recent_submissions):?><div class="empty-state py-4"><i class="bi bi-file-earmark-arrow-up fs-2"></i><h3 class="h6 mt-2">No recent submissions</h3><p class="mb-0">Your assignment submissions will appear here.</p></div><?php else:foreach($recent_submissions as $submission):?><article class="border-top py-3"><strong><?=e($submission['title'])?></strong><div class="small text-muted"><?=e($submission['code'].' · '.$submission['course_name'])?></div><div class="small">Submitted <?=e(date('d M Y, g:i A',strtotime($submission['submitted_at'])))?><?= $submission['marks']!==null?' · Mark: '.e($submission['marks']):' · Awaiting mark'?></div></article><?php endforeach;endif;?>
                </section>
                <section class="card p-4">
                    <div class="d-flex justify-content-between align-items-center mb-3"><h2 class="h5 mb-0"><i class="bi bi-folder text-primary me-2"></i>Recent Materials</h2><a class="small text-decoration-none" href="<?=e(BASE_URL.'/student/elearning/materials.php')?>">View all <i class="bi bi-chevron-right"></i></a></div>
                    <?php if(!$latest_materials):?><div class="empty-state py-4">No learning materials are available yet.</div><?php else:foreach($latest_materials as $material):?><article class="border-top py-2 d-flex justify-content-between align-items-center gap-3"><div><strong><?=e($material['title'])?></strong><div class="small text-muted"><?=e($material['code'].' · '.$material['course_name'])?></div></div><?php if($material['resource_url']):?><a class="btn btn-sm btn-outline-secondary" href="<?=e($material['resource_url'])?>" target="_blank" rel="noopener noreferrer">Open</a><?php else:?><a class="btn btn-sm btn-outline-secondary" href="<?=e(BASE_URL.'/material_download.php?id='.(int)$material['id'])?>">Download</a><?php endif;?></article><?php endforeach;endif;?>
                </section>
            </div>
        </div>
    </div>
<?php include __DIR__ . '/../../includes/footer.php'; ?>
