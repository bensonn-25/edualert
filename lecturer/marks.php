<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/../includes/db.php';
require_once __DIR__.'/../includes/helpers.php';
require_once __DIR__.'/../includes/auth.php';
require_once __DIR__.'/../includes/quizzes.php';
require_role('lecturer');

if($_SERVER['REQUEST_METHOD']==='POST'){
    if(!csrf_check()){
        flash('danger','Your session expired. Please try again.');
        redirect('/lecturer/marks.php');
    }

    $assessment_id=(int)($_POST['assessment_id']??0);
    $assessment=db_one(
        'SELECT a.*,co.lecturer_id FROM assessments a
         JOIN course_offerings co ON co.id=a.offering_id
         WHERE a.id=?',
        [$assessment_id]
    );
    if(!$assessment||(int)$assessment['lecturer_id']!==(int)current_user()['id']){
        flash('danger','Assessment not found or not assigned to you.');
        redirect('/lecturer/marks.php');
    }
    if(!in_array($assessment['publication_status'],['published','closed'],true)){
        flash('danger','Marks can only be entered for a published assessment.');
        redirect('/lecturer/marks.php?offering_id='.$assessment['offering_id']);
    }
    $offering_id=(int)$assessment['offering_id'];
    $structure=db_one(
        'SELECT * FROM assessment_structures WHERE offering_id=? AND status="active" ORDER BY version_number DESC LIMIT 1',
        [$offering_id]
    );
    $latest_sheet=db_one(
        'SELECT * FROM assessment_mark_sheets WHERE assessment_id=? ORDER BY version_number DESC,id DESC LIMIT 1',
        [$assessment_id]
    );
    $is_locked=$latest_sheet&&in_array($latest_sheet['status'],['submitted','approved','published'],true);
    if(!$is_locked){
        $published_mark=db_one(
            'SELECT id FROM assessment_marks WHERE assessment_id=? AND approval_status IN ("approved","published") LIMIT 1',
            [$assessment_id]
        );
        $is_locked=(bool)$published_mark;
    }
    $action=$_POST['action']??'';
    if(!$structure){
        flash('danger','This course has no active assessment structure.');
    }elseif($action==='save_draft'){
        if($is_locked){
            flash('danger','Submitted or approved marks cannot be edited by a lecturer.');
        }else{
            $posted_status=$_POST['status']??[];
            $posted_marks=$_POST['marks']??[];
            $posted_feedback=$_POST['feedback']??[];
            $roster=db_all(
                'SELECT id FROM enrolments WHERE offering_id=? AND status="enrolled"',
                [$offering_id]
            );
            $entries=[];
            $invalid=!is_array($posted_status)||!is_array($posted_marks)||!is_array($posted_feedback)||!$roster;
            $allowed_statuses=['pending','submitted','marked','missed','excused','exempted','confirmed_zero','cancelled'];
            foreach($roster as $student_row){
                $enrolment_id=(int)$student_row['id'];
                $status=$posted_status[$enrolment_id]??null;
                $raw_mark=$posted_marks[$enrolment_id]??'';
                $feedback_raw=$posted_feedback[$enrolment_id]??'';
                if(!is_string($status)||!in_array($status,$allowed_statuses,true)||!is_scalar($raw_mark)||!is_scalar($feedback_raw)){
                    $invalid=true;
                    break;
                }
                $feedback=trim((string)$feedback_raw);
                $raw_mark=trim((string)$raw_mark);
                $mark=null;
                if(in_array($status,['marked','confirmed_zero'],true)){
                    if($raw_mark===''||!is_numeric($raw_mark)||(float)$raw_mark<0||(float)$raw_mark>(float)$assessment['max_marks']){
                        $invalid=true;
                        break;
                    }
                    $mark=(float)$raw_mark;
                    if(($status==='confirmed_zero'&&$mark!==0.0)||($status==='marked'&&$mark===0.0)){
                        $invalid=true;
                        break;
                    }
                }elseif($raw_mark!==''){
                    $invalid=true;
                    break;
                }
                if(in_array($status,['missed','excused','exempted','confirmed_zero','cancelled'],true)&&strlen($feedback)<5){
                    $invalid=true;
                    break;
                }
                $entries[]=[
                    'enrolment_id'=>$enrolment_id,
                    'status'=>$status,
                    'mark'=>$mark,
                    'feedback'=>$feedback?:null,
                ];
            }
            if($invalid){
                flash('danger','Enter valid marks and statuses for every enrolled student. Keep unresolved marks pending and explain missed, excused, exempted, cancelled or confirmed-zero cases.');
            }else{
                db()->beginTransaction();
                foreach($entries as $entry){
                    db_run(
                        'INSERT INTO assessment_marks
                            (assessment_id,enrolment_id,structure_id,marks_obtained,status,approval_status,feedback,entered_by,entered_at)
                         VALUES (?,?,?,?,?,"draft",?,?,CURRENT_TIMESTAMP)
                         ON DUPLICATE KEY UPDATE
                            structure_id=VALUES(structure_id),
                            marks_obtained=VALUES(marks_obtained),
                            status=VALUES(status),
                            approval_status="draft",
                            feedback=VALUES(feedback),
                            entered_by=VALUES(entered_by),
                            entered_at=CURRENT_TIMESTAMP',
                        [$assessment_id,$entry['enrolment_id'],$structure['id'],$entry['mark'],$entry['status'],$entry['feedback'],(int)current_user()['id']]
                    );
                }
                db()->commit();
                audit_log((int)current_user()['id'],'assessment_marks_saved','Saved draft marks for assessment '.$assessment_id);
                flash('success','Draft marks saved. Unresolved records have not been treated as zero.');
            }
        }
    }elseif($action==='submit_for_approval'){
        if($is_locked){
            flash('danger','This mark sheet has already been submitted or approved.');
        }else{
            $linked_quiz=db_one('SELECT id,status,closes_at FROM online_quizzes WHERE assessment_id=?',[$assessment_id]);
            $open_quiz_attempt=$linked_quiz?db_one(
                'SELECT id FROM quiz_attempts WHERE quiz_id=? AND status="in_progress" LIMIT 1',
                [$linked_quiz['id']]
            ):null;
            $quiz_closes=$linked_quiz?quiz_utc_datetime($linked_quiz['closes_at']):null;
            $quiz_not_finished=$linked_quiz&&(
                ($linked_quiz['status']==='published'&&$quiz_closes&&quiz_now_utc()<$quiz_closes)
                ||$open_quiz_attempt
            );
            $allocation=db_one(
                'SELECT COALESCE(SUM(allocation_weight),0) AS total,
                        MAX(CASE WHEN assessment_id=? THEN 1 ELSE 0 END) AS included
                 FROM assessment_component_allocations
                 WHERE structure_id=? AND component_type=?',
                [$assessment_id,$structure['id'],$assessment['component_type']]
            );
            $component_weight_total=(float)db_one(
                'SELECT COALESCE(SUM(component_weight),0) AS total
                 FROM assessment_components WHERE structure_id=?',
                [$structure['id']]
            )['total'];
            $component_weight_hundredths=(int)round($component_weight_total*100);
            $roster=db_all(
                'SELECT e.id AS enrolment_id,am.id AS mark_id,am.marks_obtained,am.status,
                        am.feedback,am.approval_status,am.structure_id
                 FROM enrolments e
                 LEFT JOIN assessment_marks am ON am.enrolment_id=e.id AND am.assessment_id=?
                 WHERE e.offering_id=? AND e.status="enrolled"
                 ORDER BY e.id',
                [$assessment_id,$offering_id]
            );
            $resolved_statuses=['marked','missed','excused','exempted','confirmed_zero','cancelled'];
            $invalid=$quiz_not_finished||!$roster||!(int)$allocation['included']||abs((float)$allocation['total']-100)>0.02
                ||$component_weight_hundredths!==10000;
            foreach($roster as $row){
                if(!$row['mark_id']||!in_array($row['status'],$resolved_statuses,true)
                    ||(int)$row['structure_id']!==(int)$structure['id']
                    ||in_array($row['approval_status'],['submitted','approved','published'],true)
                    ||($row['status']==='marked'&&$row['marks_obtained']===null)
                    ||($row['status']==='confirmed_zero'&&(float)$row['marks_obtained']!==0.0)){
                    $invalid=true;
                    break;
                }
            }
            if($invalid){
                flash('danger',$quiz_not_finished
                    ?'Wait until the quiz closing time has passed and every active attempt is submitted before submitting its official mark sheet.'
                    :'Save the complete roster first. Every enrolled student needs a resolved status, activity allocations must total 100%, and course component weights must total 100% before submission.');
            }else{
                $version=(int)db_one(
                    'SELECT COALESCE(MAX(version_number),0)+1 AS version
                     FROM assessment_mark_sheets WHERE assessment_id=?',
                    [$assessment_id]
                )['version'];
                db()->beginTransaction();
                db_run(
                    'INSERT INTO assessment_mark_sheets (assessment_id,structure_id,version_number,status,submitted_by)
                     VALUES (?,?,?,"submitted",?)',
                    [$assessment_id,$structure['id'],$version,(int)current_user()['id']]
                );
                $sheet_id=(int)db()->lastInsertId();
                foreach($roster as $row){
                    db_run(
                        'INSERT INTO assessment_mark_sheet_items
                            (mark_sheet_id,enrolment_id,marks_obtained,assessment_status,feedback)
                         VALUES (?,?,?,?,?)',
                        [$sheet_id,$row['enrolment_id'],$row['marks_obtained'],$row['status'],$row['feedback']]
                    );
                    db_run('UPDATE assessment_marks SET approval_status="submitted" WHERE id=?',[$row['mark_id']]);
                }
                $approvers=db_all('SELECT id FROM users WHERE role="academic_registrar" AND status="active" AND can_approve_marks=1');
                foreach($approvers as $approver){
                    db_run(
                        'INSERT INTO notifications (user_id,message,link) VALUES (?,?,?)',
                        [$approver['id'],'Marks are awaiting approval for '.$assessment['title'],'/admin/approvals.php?sheet_id='.$sheet_id]
                    );
                }
                audit_log((int)current_user()['id'],'assessment_marks_submitted','Submitted mark sheet '.$sheet_id.' for assessment '.$assessment_id);
                db()->commit();
                flash('success','The complete mark sheet has been submitted for academic approval.');
            }
        }
    }else{
        flash('danger','Invalid mark-sheet action.');
    }
    redirect('/lecturer/marks.php?offering_id='.$offering_id.'&assessment_id='.$assessment_id);
}

$offerings=db_all(
    'SELECT co.id,c.code,c.name
     FROM course_offerings co JOIN courses c ON c.id=co.course_id
     WHERE co.lecturer_id=? ORDER BY c.code',
    [(int)current_user()['id']]
);
$offering_ids=array_map('intval',array_column($offerings,'id'));
$offering_id=(int)($_GET['offering_id']??($offering_ids[0]??0));
if(!in_array($offering_id,$offering_ids,true)){
    $offering_id=(int)($offering_ids[0]??0);
}
$assessments=$offering_id?db_all(
    'SELECT * FROM assessments WHERE offering_id=? AND publication_status IN ("published","closed") ORDER BY title',
    [$offering_id]
):[];
$selected_assessment_id=(int)($_GET['assessment_id']??($assessments[0]['id']??0));
$assessment=$selected_assessment_id?db_one(
    'SELECT * FROM assessments WHERE id=? AND offering_id=? AND publication_status IN ("published","closed")',
    [$selected_assessment_id,$offering_id]
):null;
if(!$assessment&&$assessments){
    $selected_assessment_id=(int)$assessments[0]['id'];
    $assessment=$assessments[0];
}
$structure=$assessment?db_one(
    'SELECT * FROM assessment_structures WHERE offering_id=? AND status="active" ORDER BY version_number DESC LIMIT 1',
    [$offering_id]
):null;
$allocation=$assessment&&$structure?db_one(
    'SELECT allocation_weight FROM assessment_component_allocations WHERE structure_id=? AND assessment_id=?',
    [$structure['id'],$assessment['id']]
):null;
$assessment_component=$assessment&&$structure?db_one(
    'SELECT component_name,component_weight FROM assessment_components
     WHERE structure_id=? AND component_type=?',
    [$structure['id'],$assessment['component_type']]
):null;
$component_total=$assessment&&$structure?(float)db_one(
    'SELECT COALESCE(SUM(allocation_weight),0) AS total
     FROM assessment_component_allocations WHERE structure_id=? AND component_type=?',
    [$structure['id'],$assessment['component_type']]
)['total']:0;
$latest_sheet=$assessment?db_one(
    'SELECT * FROM assessment_mark_sheets WHERE assessment_id=? ORDER BY version_number DESC,id DESC LIMIT 1',
    [$assessment['id']]
):null;
$students=$assessment?db_all(
    'SELECT e.id AS enrolment_id,u.first_name,u.last_name,s.student_number,
            am.marks_obtained,am.status,am.approval_status,am.feedback
     FROM enrolments e
     JOIN students s ON s.id=e.student_id
     JOIN users u ON u.id=s.user_id
     LEFT JOIN assessment_marks am ON am.enrolment_id=e.id AND am.assessment_id=?
     WHERE e.offering_id=? AND e.status="enrolled"
     ORDER BY u.last_name,u.first_name',
    [$assessment['id'],$offering_id]
):[];
$is_locked=$latest_sheet&&in_array($latest_sheet['status'],['submitted','approved','published'],true);
$page_title='Marks Management';
include __DIR__.'/../includes/header.php';
include __DIR__.'/../includes/sidebar.php';
?>
<main class="main-shell">
    <header class="topbar"><div class="d-flex align-items-center gap-2"><button class="btn d-lg-none" onclick="toggleSidebar()"><i class="bi bi-list"></i></button><strong><?=e($page_title)?></strong></div><div class="user-chip"><div class="initials"><?=e($initials)?></div><strong><?=e($full_name)?></strong></div></header>
    <div class="page-content lecturer-dashboard">
        <div class="lecturer-dashboard-heading"><div><h1 class="h3 mb-1">Marks Management</h1><p class="text-muted mb-0">Enter, validate and submit marks for your assigned course offerings.</p></div><a class="btn btn-outline-secondary" href="<?=e(BASE_URL.'/lecturer/missing_assessments.php?offering_id='.$offering_id)?>">Missing records</a></div>
        <?php if(!empty($_SESSION['flash'])){$flash=$_SESSION['flash'];unset($_SESSION['flash']);?><div class="alert alert-<?=e($flash['type'])?>"><?=e($flash['message'])?></div><?php }?>
        <?php if(!$offerings):?><div class="card"><div class="lecturer-empty"><i class="bi bi-journals"></i><span>No course offerings have been assigned to your account.</span></div></div><?php else:?>
            <form method="get" class="card p-3 mb-3 row g-3">
                <div class="col-md-5"><label class="form-label">Course offering</label><select class="form-select" name="offering_id" onchange="this.form.submit()"><?php foreach($offerings as $row):?><option value="<?=(int)$row['id']?>" <?=$offering_id===(int)$row['id']?'selected':''?>><?=e($row['code'].' · '.$row['name'])?></option><?php endforeach;?></select></div>
                <div class="col-md-5"><label class="form-label">Published assessment</label><select class="form-select" name="assessment_id"><?php foreach($assessments as $row):?><option value="<?=(int)$row['id']?>" <?=$selected_assessment_id===(int)$row['id']?'selected':''?>><?=e($row['title'].' · '.ucfirst($row['type']))?></option><?php endforeach;?></select></div>
                <div class="col-md-2 d-flex align-items-end"><button class="btn btn-maroon w-100">Load</button></div>
            </form>
            <?php if($assessment):?>
                <?php if($latest_sheet):?><div class="alert alert-<?=$latest_sheet['status']==='returned'?'warning':'info'?>">Latest mark sheet: <strong><?=e(ucfirst($latest_sheet['status']))?></strong> · version <?=e($latest_sheet['version_number'])?><?php if($latest_sheet['review_comment']):?><br><?=e($latest_sheet['review_comment'])?><?php endif;?></div><?php endif;?>
                <?php if($is_locked):?><div class="alert alert-info">This mark sheet is submitted or approved. Lecturer editing is locked.</div><?php endif;?>
                <?php if($allocation===null):?><div class="alert alert-warning">This assessment has no allocation in the active structure. <a href="<?=e(BASE_URL.'/lecturer/assessment_structure.php?offering_id='.$offering_id)?>">Configure its structure</a>.</div><?php endif;?>
                <section class="card p-4">
                    <div class="d-flex justify-content-between align-items-start gap-3 mb-3"><div><h2 class="h5 mb-1"><?=e($assessment['title'])?></h2><p class="text-muted mb-0"><?=e($assessment_component['component_name']??ucfirst($assessment['component_type']))?> · <?=e(number_format((float)($assessment_component['component_weight']??0),2))?>% of course · Maximum <?=e($assessment['max_marks'])?><?php if($allocation):?> · Allocation <?=e($allocation['allocation_weight'])?>%<?php endif;?></p></div><a class="btn btn-sm btn-outline-secondary" href="<?=e(BASE_URL.'/lecturer/assessment_status.php')?>">Approval tracking</a></div>
                    <?php if(!$students):?><div class="lecturer-empty"><i class="bi bi-people"></i><span>No confirmed enrolled students for this offering.</span></div><?php else:?>
                        <form method="post"><?=csrf_field()?><input type="hidden" name="assessment_id" value="<?=(int)$assessment['id']?>">
                            <div class="table-responsive"><table class="table lecturer-dashboard-table align-middle">
                                <thead><tr><th>Student</th><th>Status</th><th>Mark / <?=e($assessment['max_marks'])?></th><th>Weighted contribution</th><th>Feedback / reason</th></tr></thead>
                                <tbody>
                                <?php foreach($students as $row):
                                    $student_status=$row['status']??'pending';
                                    $contribution=$row['marks_obtained']!==null&&$allocation&&(float)$assessment['max_marks']>0
                                        ?(float)$row['marks_obtained']/(float)$assessment['max_marks']*(float)$allocation['allocation_weight']
                                        :null;
                                ?><tr class="mark-entry" data-max-mark="<?=e($assessment['max_marks'])?>" data-allocation="<?=e($allocation['allocation_weight']??0)?>">
                                    <td><strong><?=e($row['first_name'].' '.$row['last_name'])?></strong><small class="d-block text-muted"><?=e($row['student_number'])?></small></td>
                                    <td><select class="form-select" name="status[<?=(int)$row['enrolment_id']?>]" <?=$is_locked?'disabled':''?>>
                                        <?php foreach(['pending'=>'Pending','submitted'=>'Submitted','marked'=>'Marked','missed'=>'Missed','excused'=>'Excused','exempted'=>'Exempted','confirmed_zero'=>'Confirmed zero','cancelled'=>'Cancelled'] as $value=>$label):?><option value="<?=e($value)?>" <?=$student_status===$value?'selected':''?>><?=e($label)?></option><?php endforeach;?>
                                    </select><small class="text-muted"><?=e(ucfirst($row['approval_status']??'draft'))?></small></td>
                                    <td><input class="form-control" data-mark-input type="number" step="0.01" min="0" max="<?=e($assessment['max_marks'])?>" name="marks[<?=(int)$row['enrolment_id']?>]" value="<?=e($row['marks_obtained'])?>" <?=$is_locked?'disabled':''?>></td>
                                    <td><span data-contribution><?=$contribution===null?'—':number_format($contribution,2)?></span></td>
                                    <td><input class="form-control" maxlength="1000" name="feedback[<?=(int)$row['enrolment_id']?>]" value="<?=e($row['feedback'])?>" placeholder="Required for exceptional statuses" <?=$is_locked?'disabled':''?>></td>
                                </tr><?php endforeach;?>
                                </tbody>
                            </table></div>
                            <?php if(!$is_locked):?>
                                <div class="d-flex flex-wrap gap-2">
                                    <button class="btn btn-outline-secondary" name="action" value="save_draft">Save Draft</button>
                                    <button class="btn btn-maroon" name="action" value="submit_for_approval" <?=$allocation===null||abs($component_total-100)>0.02?'disabled':''?>>Submit for Approval</button>
                                </div>
                                <small class="d-block text-muted mt-2">Every enrolled student needs a resolved status before submission. Pending work is not zero; confirmed zero and exceptional statuses require a reason.</small>
                            <?php endif;?>
                        </form>
                    <?php endif;?>
                </section>
            <?php else:?>
                <div class="card"><div class="lecturer-empty"><i class="bi bi-clipboard2-x"></i><span>No published assessments are available for this offering.</span></div></div>
            <?php endif;?>
        <?php endif;?>
    </div>
<?php if($students&&$allocation):?><script>
document.querySelectorAll('.mark-entry').forEach(row=>{
    const input=row.querySelector('[data-mark-input]');
    const output=row.querySelector('[data-contribution]');
    input.addEventListener('input',()=>{
        if(input.value===''||Number(row.dataset.maxMark)<=0){
            output.textContent='—';
            return;
        }
        output.textContent=(Number(input.value)/Number(row.dataset.maxMark)*Number(row.dataset.allocation)).toFixed(2);
    });
});
</script><?php endif;?>
<?php include __DIR__.'/../includes/footer.php'; ?>
