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
$pending_assignments = (int) db_one(
    'SELECT COUNT(*) AS count
     FROM assignments a
     JOIN enrolments e ON e.offering_id=a.offering_id AND e.student_id=? AND e.status="enrolled"
     LEFT JOIN submissions sub ON sub.assignment_id=a.id AND sub.student_id=e.student_id
     WHERE a.publication_status="published" AND sub.id IS NULL',
    [$student_id]
)['count'];
$available_quizzes = (int) db_one(
    'SELECT COUNT(*) AS count FROM assessments a
     JOIN enrolments e ON e.offering_id=a.offering_id AND e.student_id=? AND e.status="enrolled"
     WHERE a.type="quiz" AND a.publication_status="published" AND (a.due_at IS NULL OR a.due_at>=NOW())',
    [$student_id]
)['count'];
$upcoming_tests = (int) db_one(
    'SELECT COUNT(*) AS count FROM assessments a
     JOIN enrolments e ON e.offering_id=a.offering_id AND e.student_id=? AND e.status="enrolled"
     WHERE a.type="test" AND a.publication_status="published" AND a.due_at>=NOW()',
    [$student_id]
)['count'];
$courses = db_all(
    'SELECT co.id,c.code,c.name FROM enrolments e
     JOIN course_offerings co ON co.id=e.offering_id
     JOIN courses c ON c.id=co.course_id
     WHERE e.student_id=? AND e.status="enrolled"
     ORDER BY c.code',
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
     ORDER BY m.uploaded_at DESC,m.id DESC
     LIMIT 5',
    [$student_id]
);
$page_title = 'E-learning Centre';
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/sidebar.php';
?>
<main class="main-shell">
    <header class="topbar"><div class="d-flex align-items-center gap-2"><button class="btn d-lg-none" onclick="toggleSidebar()"><i class="bi bi-list"></i></button><strong><?=e($page_title)?></strong></div><div class="user-chip"><div class="initials"><?=e($initials)?></div><strong><?=e($full_name)?></strong></div></header>
    <div class="page-content">
        <div class="mb-4"><h1 class="h3 mb-1">E-learning Centre</h1><p class="text-muted mb-0">Access your course materials, assignments, quizzes and tests.</p></div>
        <div class="row g-3 mb-4">
            <?php foreach([
                ['My Courses',$course_count,'bi-journals','purple'],
                ['Pending Assignments',$pending_assignments,'bi-file-earmark-text','yellow'],
                ['Available Quizzes',$available_quizzes,'bi-ui-checks','blue'],
                ['Upcoming Tests',$upcoming_tests,'bi-journal-text','green'],
            ] as [$label,$value,$icon,$color]):?>
                <div class="col-6 col-xl-3"><div class="card stat-card"><div class="stat-icon <?=e($color)?>"><i class="bi <?=e($icon)?>"></i></div><div><h2 class="h3 mb-0"><?=number_format($value)?></h2><small class="text-muted"><?=e($label)?></small></div></div></div>
            <?php endforeach;?>
        </div>
        <section class="card p-4 mb-4">
            <div class="d-flex justify-content-between align-items-center mb-3"><h2 class="h5 mb-0">My courses</h2><a class="btn btn-sm btn-outline-secondary" href="<?=e(BASE_URL.'/student/elearning/courses.php')?>">Browse courses</a></div>
            <?php if(!$courses):?><div class="empty-state">No confirmed course enrolments are available.</div><?php else:?>
                <div class="row g-3"><?php foreach($courses as $course):?><div class="col-md-6 col-xl-4"><a class="text-decoration-none" href="<?=e(BASE_URL.'/student/elearning/course.php?offering_id='.(int)$course['id'])?>"><div class="card p-3 h-100"><strong class="text-dark"><?=e($course['code'])?></strong><span class="text-muted"><?=e($course['name'])?></span></div></a></div><?php endforeach;?></div>
            <?php endif;?>
        </section>
        <section class="card p-4">
            <div class="d-flex justify-content-between align-items-center mb-3"><h2 class="h5 mb-0">Recent learning materials</h2><a class="btn btn-sm btn-outline-secondary" href="<?=e(BASE_URL.'/student/elearning/materials.php')?>">All materials</a></div>
            <?php if(!$latest_materials):?><div class="empty-state">No learning materials are available yet.</div><?php else:?>
                <?php foreach($latest_materials as $material):?><div class="d-flex justify-content-between align-items-center gap-3 border-top py-3"><div><strong><?=e($material['title'])?></strong><div class="small text-muted"><?=e($material['code'].' · '.$material['course_name'].' · '.ucfirst($material['category']))?></div></div><?php if($material['resource_url']):?><a class="btn btn-sm btn-outline-secondary" href="<?=e($material['resource_url'])?>" target="_blank" rel="noopener noreferrer">Open</a><?php else:?><a class="btn btn-sm btn-outline-secondary" href="<?=e(BASE_URL.'/material_download.php?id='.(int)$material['id'])?>">Download</a><?php endif;?></div><?php endforeach;?>
            <?php endif;?>
        </section>
    </div>
<?php include __DIR__ . '/../../includes/footer.php'; ?>
