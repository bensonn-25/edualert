<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/auth.php';
require_role('lecturer');

$offering_id = (int) ($_GET['offering_id'] ?? 0);
$lecturer_id = (int) current_user()['id'];
$course = db_one(
    'SELECT co.id,co.course_overview,co.learning_objectives,co.course_outline,
            c.code,c.name,se.academic_year,se.name AS semester_name
     FROM course_offerings co
     JOIN courses c ON c.id=co.course_id
     JOIN semesters se ON se.id=co.semester_id
     WHERE co.id=? AND co.lecturer_id=?',
    [$offering_id,$lecturer_id]
);
if (!$course) {
    http_response_code(404);
    exit('Course offering not found.');
}

$tab = $_GET['tab'] ?? 'overview';
if (!in_array($tab, ['overview','materials','students'], true)) {
    $tab = 'overview';
}
$student_count = (int) db_one(
    'SELECT COUNT(*) AS count FROM enrolments WHERE offering_id=? AND status="enrolled"',
    [$offering_id]
)['count'];
$active_assessment_count = (int) db_one(
    'SELECT COUNT(*) AS count FROM assessments WHERE offering_id=? AND publication_status="published"',
    [$offering_id]
)['count'];
$upcoming_test_count = (int) db_one(
    'SELECT COUNT(*) AS count FROM assessments
     WHERE offering_id=? AND type="test" AND publication_status="published" AND due_at>=NOW()',
    [$offering_id]
)['count'];
$pending_submission_count = (int) db_one(
    'SELECT COUNT(*) AS count
     FROM submissions sub
     JOIN assignments a ON a.id=sub.assignment_id
     WHERE a.offering_id=? AND a.publication_status="published" AND sub.marks IS NULL',
    [$offering_id]
)['count'];
$upcoming_work = db_all(
    'SELECT item_type,title,due_at FROM (
        SELECT "Assignment" AS item_type,title,due_at FROM assignments
        WHERE offering_id=? AND publication_status="published" AND due_at>=NOW()
        UNION ALL
        SELECT UPPER(type) AS item_type,title,due_at FROM assessments
        WHERE offering_id=? AND type IN ("quiz","test") AND publication_status="published" AND due_at>=NOW()
    ) AS course_work
    ORDER BY due_at
    LIMIT 5',
    [$offering_id,$offering_id]
);
$materials = db_all(
    'SELECT id,title,category,publication_status,available_at,uploaded_at,file_path,resource_url
     FROM materials WHERE offering_id=? ORDER BY uploaded_at DESC,id DESC',
    [$offering_id]
);
$students = db_all(
    'SELECT s.student_number,s.registration_number,u.first_name,u.last_name,u.email
     FROM enrolments e
     JOIN students s ON s.id=e.student_id
     JOIN users u ON u.id=s.user_id
     WHERE e.offering_id=? AND e.status="enrolled"
     ORDER BY u.last_name,u.first_name',
    [$offering_id]
);

$page_title = $course['code'] . ' Course Workspace';
include __DIR__ . '/../includes/header.php';
include __DIR__ . '/../includes/sidebar.php';
?>
<main class="main-shell">
    <header class="topbar"><div class="d-flex align-items-center gap-2"><button class="btn d-lg-none" onclick="toggleSidebar()"><i class="bi bi-list"></i></button><strong><?=e($page_title)?></strong></div><div class="user-chip"><div class="initials"><?=e($initials)?></div><strong><?=e($full_name)?></strong></div></header>
    <div class="page-content lecturer-dashboard">
        <section class="card p-4 mb-4 text-white" style="background:linear-gradient(100deg,var(--maroon),var(--maroon-dark))">
            <div class="text-uppercase small fw-semibold"><?=e($course['code'])?></div>
            <h1 class="h3 my-1"><?=e($course['name'])?></h1>
            <p class="mb-4"><?=e($course['semester_name'].' · '.$course['academic_year'].' · '. $full_name)?></p>
            <div class="row g-3">
                <?php foreach([
                    'Confirmed students'=>$student_count,
                    'Active assessments'=>$active_assessment_count,
                    'Upcoming tests'=>$upcoming_test_count,
                    'Pending submissions'=>$pending_submission_count,
                ] as $label=>$value):?>
                    <div class="col-6 col-xl-3"><div class="rounded p-3 h-100" style="background:rgba(255,255,255,.12)"><strong class="d-block fs-4"><?=number_format($value)?></strong><span class="small"><?=e($label)?></span></div></div>
                <?php endforeach;?>
            </div>
        </section>

        <ul class="nav nav-tabs mb-3">
            <?php foreach(['overview'=>'Overview','materials'=>'Materials','students'=>'Students'] as $key=>$label):?>
                <li class="nav-item"><a class="nav-link <?=$tab===$key?'active':''?>" href="<?=e(BASE_URL.'/lecturer/course.php?offering_id='.$offering_id.'&tab='.$key)?>"><?=e($label)?></a></li>
            <?php endforeach;?>
        </ul>

        <?php if($tab==='overview'):?>
            <div class="row g-3">
                <div class="col-xl-7">
                    <section class="card p-4 h-100">
                        <h2 class="h5">Course overview</h2>
                        <?php if($course['course_overview']):?><p><?=nl2br(e($course['course_overview']))?></p><?php else:?><p class="text-muted">No course overview has been added.</p><?php endif;?>
                        <?php if($course['learning_objectives']):?><h3 class="h6 mt-3">Learning objectives</h3><div><?=nl2br(e($course['learning_objectives']))?></div><?php endif;?>
                        <?php if($course['course_outline']):?><h3 class="h6 mt-3">Course outline</h3><div><?=nl2br(e($course['course_outline']))?></div><?php endif;?>
                        <a class="btn btn-outline-secondary align-self-start mt-3" href="<?=e(BASE_URL.'/lecturer/materials.php')?>">Edit course content and materials</a>
                    </section>
                </div>
                <div class="col-xl-5">
                    <section class="card p-4 h-100">
                        <h2 class="h5">Upcoming deadlines</h2>
                        <?php if(!$upcoming_work):?><div class="empty-state">No upcoming published deadlines.</div><?php else:?>
                            <?php foreach($upcoming_work as $work):?>
                                <div class="border-top py-3"><strong><?=e($work['title'])?></strong><div class="small text-muted"><?=e($work['item_type'])?> · <?=e(date('d M Y, H:i',strtotime($work['due_at'])))?></div></div>
                            <?php endforeach;?>
                        <?php endif;?>
                    </section>
                </div>
            </div>
        <?php elseif($tab==='materials'):?>
            <section class="card p-4">
                <div class="d-flex justify-content-between align-items-center mb-3"><h2 class="h5 mb-0">Course materials</h2><a class="btn btn-sm btn-maroon" href="<?=e(BASE_URL.'/lecturer/materials.php')?>">Manage materials</a></div>
                <?php if(!$materials):?><div class="empty-state">No course materials have been added.</div><?php else:?>
                    <div class="table-responsive"><table class="table align-middle"><thead><tr><th>Title</th><th>Category</th><th>Status</th><th>Available</th><th></th></tr></thead><tbody>
                    <?php foreach($materials as $material):?><tr>
                        <td><?=e($material['title'])?></td><td><?=e(ucfirst($material['category']))?></td><td><?=e(ucfirst($material['publication_status']))?></td>
                        <td><?=e(date('d M Y, H:i',strtotime($material['available_at']?:$material['uploaded_at'])))?></td>
                        <td><?php if($material['resource_url']):?><a href="<?=e($material['resource_url'])?>" target="_blank" rel="noopener noreferrer">Open</a><?php elseif($material['file_path']):?><a href="<?=e(BASE_URL.'/material_download.php?id='.(int)$material['id'])?>">Download</a><?php endif;?></td>
                    </tr><?php endforeach;?>
                    </tbody></table></div>
                <?php endif;?>
            </section>
        <?php else:?>
            <section class="card p-4">
                <h2 class="h5">Confirmed students</h2>
                <?php if(!$students):?><div class="empty-state">No students are enrolled in this offering.</div><?php else:?>
                    <div class="table-responsive"><table class="table align-middle"><thead><tr><th>Student</th><th>Registration number</th><th>Email</th></tr></thead><tbody>
                    <?php foreach($students as $student):?><tr><td><?=e($student['first_name'].' '.$student['last_name'])?></td><td><?=e($student['registration_number'])?></td><td><?=e($student['email'])?></td></tr><?php endforeach;?>
                    </tbody></table></div>
                <?php endif;?>
            </section>
        <?php endif;?>
    </div>
<?php include __DIR__ . '/../includes/footer.php'; ?>
