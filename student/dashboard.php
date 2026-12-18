<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/quizzes.php';
require_role('student');
$page_title = 'Dashboard';
$student = current_student();
$course_count = (int)db_one('SELECT COUNT(*) AS count FROM enrolments e WHERE e.student_id=? AND e.status="enrolled"',[$student['id']])['count'];
$published_tasks = db_all(
    'SELECT * FROM (
        SELECT "assignment" AS item_kind,a.id,a.title,a.due_at,a.file_path,a.file_name,
               c.code,c.name AS course_name
        FROM assignments a
        JOIN course_offerings co ON co.id=a.offering_id
        JOIN courses c ON c.id=co.course_id
        JOIN enrolments e ON e.offering_id=co.id AND e.student_id=? AND e.status="enrolled"
        WHERE a.publication_status="published" AND a.due_at IS NOT NULL
        UNION ALL
        SELECT "assessment" AS item_kind,a.id,a.title,a.due_at,a.file_path,a.file_name,
               c.code,c.name AS course_name
        FROM assessments a
        JOIN course_offerings co ON co.id=a.offering_id
        JOIN courses c ON c.id=co.course_id
        JOIN enrolments e ON e.offering_id=co.id AND e.student_id=? AND e.status="enrolled"
        WHERE a.type IN ("quiz","test") AND a.publication_status="published" AND a.due_at IS NOT NULL
          AND NOT EXISTS (SELECT 1 FROM online_quizzes q WHERE q.assessment_id=a.id)
        UNION ALL
        SELECT "online_quiz" AS item_kind,q.id,q.title,q.closes_at,q.file_path,q.file_name,
               c.code,c.name AS course_name
        FROM online_quizzes q
        JOIN course_offerings co ON co.id=q.offering_id
        JOIN courses c ON c.id=co.course_id
        JOIN enrolments e ON e.offering_id=co.id AND e.student_id=? AND e.status="enrolled"
        WHERE q.status="published" AND q.closes_at IS NOT NULL
    ) AS published_tasks
    ORDER BY due_at',
    [$student['id'],$student['id'],$student['id']]
);
$deadline_count = (int)db_one(
    'SELECT COUNT(*) AS count FROM (
        SELECT a.id
        FROM assignments a
        JOIN enrolments e ON e.offering_id=a.offering_id AND e.student_id=? AND e.status="enrolled"
        WHERE a.publication_status="published" AND a.due_at>=NOW()
        UNION ALL
        SELECT a.id
        FROM assessments a
        JOIN enrolments e ON e.offering_id=a.offering_id AND e.student_id=? AND e.status="enrolled"
        WHERE a.type IN ("quiz","test") AND a.publication_status="published" AND a.due_at>=NOW()
          AND NOT EXISTS (SELECT 1 FROM online_quizzes q WHERE q.assessment_id=a.id)
        UNION ALL
        SELECT q.id
        FROM online_quizzes q
        JOIN enrolments e ON e.offering_id=q.offering_id AND e.student_id=? AND e.status="enrolled"
        WHERE q.status="published" AND q.closes_at>=?
          AND (SELECT COUNT(*) FROM quiz_attempts qa WHERE qa.quiz_id=q.id AND qa.enrolment_id=e.id)<q.attempt_limit
    ) AS deadline_totals',
    [$student['id'],$student['id'],$student['id'],quiz_now_utc()->format('Y-m-d H:i:s')]
)['count'];
$courses = db_all('SELECT c.code,c.name FROM enrolments e JOIN course_offerings co ON co.id=e.offering_id JOIN courses c ON c.id=co.course_id WHERE e.student_id=? AND e.status="enrolled" LIMIT 6',[$student['id']]);
require_once __DIR__.'/../includes/grading.php';
require_once __DIR__.'/../includes/risk.php';
$risk=latest_risk((int)$student['id']);
if(!$risk)$risk=['risk_score'=>null,'risk_level'=>'Not calculated'];
$banner='linear-gradient(90deg,var(--maroon),var(--maroon-dark))';
include __DIR__ . '/../includes/header.php';
include __DIR__ . '/../includes/sidebar.php';
?>
<main class="main-shell">
    <header class="topbar">
        <div class="d-flex align-items-center gap-2"><button class="btn d-lg-none" onclick="toggleSidebar()"><i class="bi bi-list"></i></button><strong><?= e($page_title) ?></strong></div>
        <div class="d-flex align-items-center gap-3"><button class="btn position-relative"><i class="bi bi-bell"></i><span class="badge rounded-pill bg-danger notification-badge">0</span></button><div class="user-chip"><div class="initials"><?= e($initials) ?></div><div class="d-none d-md-block"><strong><?= e($full_name) ?></strong></div></div></div>
    </header>
    <div class="page-content">
        <div class="d-flex justify-content-between align-items-center mb-4"><div><h1 class="h4 mb-1">Welcome back, <?= e($full_name) ?></h1><small class="text-muted"><?= date('l, d F Y') ?></small></div><a class="btn btn-maroon" href="courses.php">Browse Courses</a></div>
        <div class="row g-3 mb-4">
            <div class="col-sm-6 col-xl-3"><div class="card stat-card"><div class="stat-icon purple"><i class="bi bi-journals"></i></div><div><h2 class="h3 mb-0"><?= $course_count ?></h2><small class="text-muted">Enrolled Courses</small></div></div></div>
            <div class="col-sm-6 col-xl-3"><div class="card stat-card"><div class="stat-icon green"><i class="bi bi-upload"></i></div><div><h2 class="h3 mb-0">0</h2><small class="text-muted">Submissions Today</small></div></div></div>
            <div class="col-sm-6 col-xl-3"><div class="card stat-card"><div class="stat-icon yellow"><i class="bi bi-clock"></i></div><div><h2 class="h3 mb-0"><?= $deadline_count ?></h2><small class="text-muted">Pending Deadlines</small></div></div></div>
            <div class="col-sm-6 col-xl-3"><div class="card stat-card"><div class="stat-icon blue"><i class="bi bi-calendar2-week"></i></div><div><h2 class="h3 mb-0">0</h2><small class="text-muted">Classes Today</small></div></div></div>
        </div>
        <div class="risk-banner d-flex justify-content-between align-items-center mb-4" style="background:<?= e($banner) ?>">
            <div><div class="small fw-bold">CALCULATED ACADEMIC RISK SCORE</div><div class="risk-score"><?= $risk['risk_score']===null?'--':e(number_format((float)$risk['risk_score'],2)) ?> <small>%</small></div></div><span class="risk-pill"><?= e(strtoupper($risk['risk_level'])) ?></span>
        </div>
        <section class="card p-4 mb-4">
            <div class="d-flex justify-content-between align-items-center mb-3"><div><h2 class="h5 mb-1">Published work</h2><p class="text-muted small mb-0">Assignments, quizzes and tests with due dates and task files.</p></div><a class="btn btn-sm btn-outline-secondary" href="<?=e(BASE_URL.'/student/assignments.php')?>">All assignments</a></div>
            <?php if(!$published_tasks):?><div class="text-muted">No assignments, quizzes or tests have been published with due dates.</div><?php else:?>
                <?php foreach($published_tasks as $item):?>
                    <div class="d-flex justify-content-between align-items-center gap-3 border-top py-3">
                        <div><strong><?=e($item['title'])?></strong><div class="small text-muted"><?=e($item['code'].' · '.$item['course_name'].' · '.ucfirst($item['item_kind']))?></div><div class="small">Due <?=e($item['item_kind']==='online_quiz'?quiz_format_local_datetime($item['due_at']):date('d M Y, g:i A',strtotime($item['due_at'])))?></div></div>
                        <?php if($item['item_kind']==='online_quiz'):?><a class="btn btn-sm btn-maroon flex-shrink-0" href="<?=e(BASE_URL.'/student/quiz.php?id='.(int)$item['id'])?>">Open Quiz</a><?php elseif(!empty($item['file_path'])):?><a class="btn btn-sm btn-outline-secondary flex-shrink-0" href="<?=e(BASE_URL.'/assessment_download.php?kind='.$item['item_kind'].'&id='.(int)$item['id'])?>"><i class="bi bi-download me-1"></i>Download file</a><?php endif;?>
                    </div>
                <?php endforeach;?>
            <?php endif;?>
        </section>
        <?php if(!$courses): ?><div class="card p-4"><div class="empty-state"><i class="bi bi-mortarboard"></i><h2 class="h6 mt-3">No courses to display yet</h2><p>Course information will appear here.</p></div></div><?php else:?><div class="row g-3"><?php foreach($courses as $course):?><div class="col-md-6"><div class="card p-3"><strong><?=e($course['code'])?></strong><div class="text-secondary"><?=e($course['name'])?></div><div class="progress mt-3" style="height:6px"><div class="progress-bar" style="width:50%;background:var(--maroon)"></div></div></div></div><?php endforeach;?></div><?php endif;?>
    </div>
<?php include __DIR__ . '/../includes/footer.php'; ?>
