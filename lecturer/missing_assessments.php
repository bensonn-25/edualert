<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/../includes/db.php';
require_once __DIR__.'/../includes/helpers.php';
require_once __DIR__.'/../includes/auth.php';
require_role('lecturer');

$offerings=db_all(
    'SELECT co.id,c.code,c.name
     FROM course_offerings co
     JOIN courses c ON c.id=co.course_id
     WHERE co.lecturer_id=?
     ORDER BY c.code',
    [(int)current_user()['id']]
);
$offering_ids=array_map('intval',array_column($offerings,'id'));
$offering_id=(int)($_GET['offering_id']??($offering_ids[0]??0));
if(!in_array($offering_id,$offering_ids,true)){
    $offering_id=(int)($offering_ids[0]??0);
}
$rows=$offering_id?db_all(
    'SELECT e.id AS enrolment_id,s.student_number,u.first_name,u.last_name,
            a.id AS assessment_id,a.title,a.type,a.due_at,a.max_marks,c.code,
            am.status AS mark_status,am.marks_obtained,
            DATEDIFF(CURRENT_DATE,COALESCE(DATE(a.due_at),DATE(a.created_at))) AS days_since_due
     FROM enrolments e
     JOIN students s ON s.id=e.student_id
     JOIN users u ON u.id=s.user_id
     JOIN course_offerings co ON co.id=e.offering_id
     JOIN courses c ON c.id=co.course_id
     JOIN assessments a ON a.offering_id=co.id AND a.publication_status IN ("published","closed")
     LEFT JOIN assessment_marks am ON am.enrolment_id=e.id AND am.assessment_id=a.id
     WHERE e.offering_id=? AND e.status="enrolled"
       AND (am.id IS NULL OR am.status IN ("pending","submitted"))
     ORDER BY a.due_at IS NULL,a.due_at,u.last_name,u.first_name',
    [$offering_id]
):[];
$page_title='Missing Assessments';
include __DIR__.'/../includes/header.php';
include __DIR__.'/../includes/sidebar.php';
?>
<main class="main-shell">
    <header class="topbar"><div class="d-flex align-items-center gap-2"><button class="btn d-lg-none" onclick="toggleSidebar()"><i class="bi bi-list"></i></button><strong><?=e($page_title)?></strong></div><div class="user-chip"><div class="initials"><?=e($initials)?></div><strong><?=e($full_name)?></strong></div></header>
    <div class="page-content lecturer-dashboard">
        <div class="lecturer-dashboard-heading"><div><h1 class="h3 mb-1">Missing and Pending Assessments</h1><p class="text-muted mb-0">Review enrolled students with no assessment record or an unresolved submission.</p></div><span class="lecturer-status-pill not_submitted"><?=number_format(count($rows))?> records need review</span></div>
        <?php if(!$offerings):?><div class="card"><div class="lecturer-empty"><i class="bi bi-journal-x"></i><span>No assigned course offerings.</span></div></div><?php else:?>
            <form method="get" class="card p-3 mb-3 row g-3">
                <div class="col-md-9"><label class="form-label" for="offeringSelect">Course offering</label><select class="form-select" id="offeringSelect" name="offering_id"><?php foreach($offerings as $offering):?><option value="<?=(int)$offering['id']?>" <?=$offering_id===(int)$offering['id']?'selected':''?>><?=e($offering['code'].' · '.$offering['name'])?></option><?php endforeach;?></select></div>
                <div class="col-md-3 d-flex align-items-end"><button class="btn btn-maroon w-100">Load records</button></div>
            </form>
            <section class="card lecturer-panel">
                <div class="lecturer-panel-heading"><h2 class="h6 mb-0">Unresolved Assessment Records</h2><a href="<?=e(BASE_URL.'/lecturer/assessment_status.php')?>">Approval tracking <i class="bi bi-arrow-right"></i></a></div>
                <?php if(!$rows):?><div class="lecturer-empty"><i class="bi bi-check2-circle"></i><span>No missing or pending assessment records were found for this course.</span></div><?php else:?>
                    <div class="table-responsive p-3"><table class="table lecturer-dashboard-table align-middle mb-0">
                        <thead><tr><th>Student</th><th>Assessment</th><th>Deadline</th><th>Time unresolved</th><th>Record status</th><th></th></tr></thead>
                        <tbody><?php foreach($rows as $row):
                            $status=$row['mark_status']??'pending';
                            $days=max(0,(int)$row['days_since_due']);
                        ?><tr>
                            <td><strong><?=e($row['student_number'])?></strong><small class="d-block text-muted"><?=e($row['first_name'].' '.$row['last_name'])?></small></td>
                            <td><?=e($row['code'].' · '.$row['title'])?><small class="d-block text-muted"><?=e(ucfirst($row['type']))?> · max <?=e($row['max_marks'])?></small></td>
                            <td><?=e($row['due_at']?date('d M Y',strtotime($row['due_at'])):'No deadline')?></td>
                            <td><?=$days>0?number_format($days).' days':'Due date not passed'?></td>
                            <td><span class="lecturer-status-pill not_submitted"><?=e($status==='submitted'?'Submitted; marking pending':'Pending; no mark record')?></span></td>
                            <td><a class="btn btn-sm btn-outline-secondary" href="<?=e(BASE_URL.'/lecturer/marks.php?offering_id='.$offering_id.'&assessment_id='.(int)$row['assessment_id'])?>">Review</a></td>
                        </tr><?php endforeach;?></tbody>
                    </table></div>
                    <div class="lecturer-notice m-3"><i class="bi bi-exclamation-circle"></i><span>Absence of a mark is not a zero. Investigate and record a justified status before submitting the mark sheet for approval.</span></div>
                <?php endif;?>
            </section>
        <?php endif;?>
    </div>
<?php include __DIR__.'/../includes/footer.php'; ?>
