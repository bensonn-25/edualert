<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/../includes/db.php';
require_once __DIR__.'/../includes/helpers.php';
require_once __DIR__.'/../includes/auth.php';
require_role('student');

$student=current_student();
if(!$student){
    http_response_code(403);
    exit('Student profile not found.');
}
$reference=is_string($_GET['ref']??null)?trim($_GET['ref']):'';
$submission=$reference!==''
    ?db_one(
        'SELECT es.*,s.academic_year,s.name AS semester_name
         FROM enrolment_submissions es
         JOIN semesters s ON s.id=es.semester_id
         WHERE es.student_id=? AND es.submission_reference=?',
        [(int)$student['id'],$reference]
    )
    :null;
if(!$submission){
    http_response_code(404);
    exit('Enrolment submission not found.');
}
$items=db_all(
    'SELECT c.code,c.name,esi.selection_priority,esi.validation_status,esi.validation_message
     FROM enrolment_submission_items esi
     JOIN course_offerings co ON co.id=esi.offering_id
     JOIN courses c ON c.id=co.course_id
     WHERE esi.submission_id=?
     ORDER BY CASE
         WHEN esi.selection_priority=0 THEN 0
         WHEN esi.selection_priority IS NULL THEN 1
         ELSE 2
     END,esi.selection_priority,c.code',
    [(int)$submission['id']]
);
$confirmed=$submission['submission_status']==='confirmed';
$page_title='Enrolment Submission';
include __DIR__.'/../includes/header.php';
include __DIR__.'/../includes/sidebar.php';
?>
<main class="main-shell">
<header class="topbar"><div class="d-flex align-items-center gap-2"><button class="btn d-lg-none" onclick="toggleSidebar()"><i class="bi bi-list"></i></button><strong><?=e($page_title)?></strong></div><div class="user-chip"><div class="initials"><?=e($initials)?></div><strong><?=e($full_name)?></strong></div></header>
<div class="page-content">
    <div class="card p-4 mb-4">
        <div class="d-flex flex-wrap justify-content-between align-items-start gap-3"><div><h1 class="h4 mb-1">Course enrolment <?= $confirmed?'confirmed':'not confirmed' ?></h1><p class="text-muted mb-0"><?=e($submission['academic_year'].' · '.$submission['semester_name'])?></p></div><span class="badge <?=$confirmed?'text-bg-success':'text-bg-danger'?>"><?=e(ucfirst($submission['submission_status']))?></span></div>
        <hr>
        <div><strong>Reference:</strong> <?=e($submission['submission_reference'])?></div>
        <div><strong>Submitted:</strong> <?=e(date('d M Y, H:i',strtotime($submission['submitted_at'])))?></div>
        <div><strong>Total credit units:</strong> <?=e($submission['total_credit_units'])?></div>
        <div class="mt-3"><?=nl2br(e($submission['validation_message']))?></div>
    </div>
    <?php if($items):?><section class="card p-4 mb-4"><h2 class="h5">Course unit allocation</h2><div class="table-responsive"><table class="table"><thead><tr><th>Course</th><th>Priority</th><th>Allocation</th><th>Details</th></tr></thead><tbody><?php foreach($items as $item):?><tr><td><strong><?=e($item['code'])?></strong><div><?=e($item['name'])?></div></td><td><?=$item['selection_priority']===null?'—':((int)$item['selection_priority']===0?'Automatic':'#'.(int)$item['selection_priority'])?></td><td><span class="badge <?=$item['validation_status']==='passed'?'text-bg-success':'text-bg-danger'?>"><?=$item['validation_status']==='passed'?'Allocated':'Not allocated'?></span></td><td><?=e($item['validation_message'])?></td></tr><?php endforeach;?></tbody></table></div></section><?php endif;?>
    <a class="btn btn-maroon" href="<?=e(BASE_URL.'/student/enrolment.php')?>">Return to Course Enrolment</a>
</div>
</main>
<?php include __DIR__.'/../includes/footer.php';?>
