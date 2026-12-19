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

$slots = db_all(
    'SELECT ts.*,c.code,c.name
     FROM timetable_slots ts
     JOIN course_offerings co ON co.id=ts.offering_id
     JOIN courses c ON c.id=co.course_id
     JOIN enrolments e ON e.offering_id=co.id
     WHERE e.student_id=? AND e.status="enrolled"
     ORDER BY ts.day_of_week,ts.start_time',
    [(int)$student['id']]
);
$exams = db_all(
    'SELECT a.title,a.due_at,c.code,c.name
     FROM assessments a
     JOIN course_offerings co ON co.id=a.offering_id
     JOIN courses c ON c.id=co.course_id
     JOIN enrolments e ON e.offering_id=co.id AND e.student_id=? AND e.status="enrolled"
     WHERE a.type IN ("test","exam") AND a.publication_status="published"
       AND a.due_at>=NOW()
     ORDER BY a.due_at',
    [(int)$student['id']]
);
$retake_exams = db_all(
    'SELECT c.code,c.name,ra.assessment_type,ra.examination_date,ra.venue
     FROM retake_records rr
     JOIN courses c ON c.id=rr.course_id
     JOIN retake_assessments ra ON ra.retake_id=rr.retake_id
     WHERE rr.student_id=? AND rr.authorization_status="approved"
       AND ra.assessment_status IN ("scheduled","approved","published")
       AND ra.examination_date>=NOW()
     ORDER BY ra.examination_date',
    [(int)$student['id']]
);
$day_names = [0=>'Sunday',1=>'Monday',2=>'Tuesday',3=>'Wednesday',4=>'Thursday',5=>'Friday',6=>'Saturday',7=>'Sunday'];
$page_title = 'Time Table';
include __DIR__ . '/../includes/header.php';
include __DIR__ . '/../includes/sidebar.php';
?>
<main class="main-shell">
    <header class="topbar"><div class="d-flex align-items-center gap-2"><button class="btn d-lg-none" onclick="toggleSidebar()" aria-label="Open menu"><i class="bi bi-list"></i></button><strong><?=e($page_title)?></strong></div><div class="user-chip"><div class="initials"><?=e($initials)?></div><strong><?=e($full_name)?></strong></div></header>
    <div class="page-content">
        <h1 class="h3 mb-4">Timetable</h1>
        <section class="card p-4 mb-4"><h2 class="h5">Lecture timetable</h2>
            <?php if(!$slots):?><div class="empty-state">No lecture timetable has been published for your confirmed courses.</div>
            <?php else:?><div class="table-responsive"><table class="table align-middle"><thead><tr><th>Day</th><th>Time</th><th>Course</th><th>Room</th></tr></thead><tbody><?php foreach($slots as $slot):?><tr><td><?=e($day_names[(int)$slot['day_of_week']]??('Day '.(int)$slot['day_of_week']))?></td><td><?=e(substr((string)$slot['start_time'],0,5).'–'.substr((string)$slot['end_time'],0,5))?></td><td><?=e($slot['code'].' · '.$slot['name'])?></td><td><?=e($slot['room']??'Not assigned')?></td></tr><?php endforeach;?></tbody></table></div><?php endif;?>
        </section>
        <section class="card p-4"><h2 class="h5">Upcoming tests and examinations</h2>
            <?php if(!$exams&&!$retake_exams):?><div class="empty-state">No upcoming tests or examination schedules are available.</div><?php else:?>
                <?php foreach($exams as $exam):?><article class="border-top py-3"><strong><?=e($exam['title'])?></strong><div class="small text-muted"><?=e($exam['code'].' · '.$exam['name'])?> · <?=e(date('d M Y, g:i A',strtotime($exam['due_at'])))?></div></article><?php endforeach;?>
                <?php foreach($retake_exams as $exam):?><article class="border-top py-3"><strong><?=e(ucfirst(str_replace('_',' ',$exam['assessment_type'])))?> examination</strong><div class="small text-muted"><?=e($exam['code'].' · '.$exam['name'])?> · <?=e(date('d M Y, g:i A',strtotime($exam['examination_date'])))?><?=!empty($exam['venue'])?' · '.e($exam['venue']):''?></div></article><?php endforeach;?>
            <?php endif;?>
        </section>
    </div>
<?php include __DIR__ . '/../includes/footer.php'; ?>
