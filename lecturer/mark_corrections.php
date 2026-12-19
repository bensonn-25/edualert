<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/../includes/db.php';
require_once __DIR__.'/../includes/helpers.php';
require_once __DIR__.'/../includes/auth.php';
require_role('lecturer');

$lecturer_id=(int)current_user()['id'];
if($_SERVER['REQUEST_METHOD']==='POST'){
    if(!csrf_check()){
        flash('danger','Your session expired. Please try again.');
        redirect('/lecturer/mark_corrections.php');
    }

    $assessment_mark_id=(int)($_POST['assessment_mark_id']??0);
    $mark=db_one(
        'SELECT am.*,a.title,a.max_marks,a.offering_id,co.lecturer_id,
                s.student_number,u.first_name,u.last_name
         FROM assessment_marks am
         JOIN assessments a ON a.id=am.assessment_id
         JOIN course_offerings co ON co.id=a.offering_id
         JOIN enrolments e ON e.id=am.enrolment_id
         JOIN students s ON s.id=e.student_id
         JOIN users u ON u.id=s.user_id
         WHERE am.id=?',
        [$assessment_mark_id]
    );
    $proposed_status=$_POST['proposed_status']??'';
    if(!is_string($proposed_status))$proposed_status='';
    $raw_mark_value=$_POST['proposed_mark']??'';
    $raw_mark=is_scalar($raw_mark_value)?trim((string)$raw_mark_value):'';
    $reason_value=$_POST['reason']??'';
    $reason=is_scalar($reason_value)?trim((string)$reason_value):'';
    $valid_statuses=['marked','missed','excused','exempted','confirmed_zero','cancelled'];
    $proposed_mark=null;
    $invalid=!$mark||(int)$mark['lecturer_id']!==$lecturer_id
        ||!in_array($mark['approval_status'],['approved','published'],true)
        ||!in_array($proposed_status,$valid_statuses,true)
        ||strlen($reason)<10||strlen($reason)>1000;
    if(in_array($proposed_status,['marked','confirmed_zero'],true)){
        if($raw_mark===''||!is_numeric($raw_mark)||(float)$raw_mark<0||(float)$raw_mark>(float)($mark['max_marks']??0)){
            $invalid=true;
        }else{
            $proposed_mark=round((float)$raw_mark,2);
            if(($proposed_status==='confirmed_zero'&&$proposed_mark!==0.0)
                ||($proposed_status==='marked'&&$proposed_mark===0.0)){
                $invalid=true;
            }
        }
    }elseif($raw_mark!==''){
        $invalid=true;
    }
    $pending_request=$mark?db_one(
        'SELECT id FROM assessment_mark_correction_requests
         WHERE assessment_mark_id=? AND status="pending" LIMIT 1',
        [$assessment_mark_id]
    ):null;
    if($pending_request)$invalid=true;

    if($invalid){
        flash('danger','Choose one of your approved or published marks, enter a valid proposed status and mark, and explain the correction with at least 10 characters. Only one request per mark can be pending.');
    }else{
        db()->beginTransaction();
        $locked_mark=db_one(
            'SELECT marks_obtained,status,approval_status FROM assessment_marks WHERE id=? FOR UPDATE',
            [$assessment_mark_id]
        );
        $pending_request=db_one(
            'SELECT id FROM assessment_mark_correction_requests
             WHERE assessment_mark_id=? AND status="pending" LIMIT 1',
            [$assessment_mark_id]
        );
        if(!$locked_mark||$pending_request
            ||$locked_mark['status']!==$mark['status']
            ||$locked_mark['approval_status']!==$mark['approval_status']
            ||(($locked_mark['marks_obtained']===null)!==($mark['marks_obtained']===null))
            ||($locked_mark['marks_obtained']!==null&&(float)$locked_mark['marks_obtained']!==(float)$mark['marks_obtained'])){
            db()->rollBack();
            flash('warning','The mark changed or another request was created. Reload the page before requesting another correction.');
        }else{
            db_run(
                'INSERT INTO assessment_mark_correction_requests
                    (assessment_mark_id,requested_by,previous_mark,proposed_mark,previous_status,proposed_status,request_reason)
                 VALUES (?,?,?,?,?,?,?)',
                [$assessment_mark_id,$lecturer_id,$mark['marks_obtained'],$proposed_mark,$mark['status'],$proposed_status,$reason]
            );
            $request_id=(int)db()->lastInsertId();
            $approvers=db_all('SELECT id FROM users WHERE role="academic_registrar" AND status="active" AND can_approve_marks=1');
            foreach($approvers as $approver){
                db_run(
                    'INSERT INTO notifications (user_id,message,link) VALUES (?,?,?)',
                    [$approver['id'],'A mark correction request needs review for '.$mark['title'],'/admin/approvals.php?correction_id='.$request_id]
                );
            }
            audit_log($lecturer_id,'mark_correction_requested',
                'Requested correction '.$request_id.' for mark '.$assessment_mark_id.': '.$reason);
            db()->commit();
            flash('success','Correction request submitted. The official mark remains unchanged until an authorized administrator approves it.');
        }
    }
    redirect('/lecturer/mark_corrections.php');
}

$requests=db_all(
    'SELECT cr.*,am.assessment_id,a.title,a.max_marks,c.code,
            s.student_number,u.first_name,u.last_name,
            requester.first_name AS requester_first,requester.last_name AS requester_last,
            reviewer.first_name AS reviewer_first,reviewer.last_name AS reviewer_last
     FROM assessment_mark_correction_requests cr
     JOIN assessment_marks am ON am.id=cr.assessment_mark_id
     JOIN assessments a ON a.id=am.assessment_id
     JOIN course_offerings co ON co.id=a.offering_id
     JOIN courses c ON c.id=co.course_id
     JOIN enrolments e ON e.id=am.enrolment_id
     JOIN students s ON s.id=e.student_id
     JOIN users u ON u.id=s.user_id
     JOIN users requester ON requester.id=cr.requested_by
     LEFT JOIN users reviewer ON reviewer.id=cr.reviewed_by
     WHERE co.lecturer_id=?
     ORDER BY FIELD(cr.status,"pending","rejected","approved"),cr.created_at DESC
     LIMIT 100',
    [$lecturer_id]
);
$eligible_marks=db_all(
    'SELECT am.id AS assessment_mark_id,am.marks_obtained,am.status,am.approval_status,
            a.title,a.max_marks,c.code,s.student_number,u.first_name,u.last_name,
            (SELECT COUNT(*) FROM assessment_mark_correction_requests cr
             WHERE cr.assessment_mark_id=am.id AND cr.status="pending") AS pending_request
     FROM assessment_marks am
     JOIN assessments a ON a.id=am.assessment_id
     JOIN course_offerings co ON co.id=a.offering_id
     JOIN courses c ON c.id=co.course_id
     JOIN enrolments e ON e.id=am.enrolment_id
     JOIN students s ON s.id=e.student_id
     JOIN users u ON u.id=s.user_id
     WHERE co.lecturer_id=? AND am.approval_status IN ("approved","published")
     ORDER BY c.code,a.title,u.last_name,u.first_name',
    [$lecturer_id]
);
$page_title='Mark Corrections';
include __DIR__.'/../includes/header.php';
include __DIR__.'/../includes/sidebar.php';
?>
<main class="main-shell">
    <header class="topbar"><div class="d-flex align-items-center gap-2"><button class="btn d-lg-none" onclick="toggleSidebar()"><i class="bi bi-list"></i></button><strong><?=e($page_title)?></strong></div><div class="user-chip"><div class="initials"><?=e($initials)?></div><strong><?=e($full_name)?></strong></div></header>
    <div class="page-content lecturer-dashboard">
        <div class="lecturer-dashboard-heading"><div><h1 class="h3 mb-1">Mark Correction Requests</h1><p class="text-muted mb-0">Request authorized changes to approved or published marks. Official records are not overwritten until approval.</p></div></div>
        <?php if(!empty($_SESSION['flash'])){$flash=$_SESSION['flash'];unset($_SESSION['flash']);?><div class="alert alert-<?=e($flash['type'])?>"><?=e($flash['message'])?></div><?php }?>
        <section class="card p-4 mb-4">
            <h2 class="h5">Submit a correction request</h2>
            <?php if(!$eligible_marks):?><div class="lecturer-empty"><i class="bi bi-shield-check"></i><span>No approved or published assessment marks are available to request correction.</span></div><?php else:?>
                <form method="post" class="row g-3">
                    <?=csrf_field()?>
                    <div class="col-lg-5"><label class="form-label" for="markSelect">Student and assessment</label><select class="form-select" id="markSelect" name="assessment_mark_id" required><option value="">Select a mark</option><?php foreach($eligible_marks as $mark):?><option value="<?=(int)$mark['assessment_mark_id']?>" data-max="<?=e($mark['max_marks'])?>" data-status="<?=e($mark['status'])?>" data-mark="<?=e($mark['marks_obtained'])?>" <?=$mark['pending_request']?'disabled':''?>><?=e($mark['code'].' · '.$mark['title'].' · '.$mark['student_number'].' '.$mark['first_name'].' '.$mark['last_name'].' · '.($mark['marks_obtained']??ucfirst($mark['status'])).($mark['pending_request']?' · request pending':''))?></option><?php endforeach;?></select></div>
                    <div class="col-lg-2"><label class="form-label" for="proposedStatus">Proposed status</label><select class="form-select" id="proposedStatus" name="proposed_status" required><option value="marked">Marked</option><option value="confirmed_zero">Confirmed zero</option><option value="missed">Missed</option><option value="excused">Excused</option><option value="exempted">Exempted</option><option value="cancelled">Cancelled</option></select></div>
                    <div class="col-lg-2"><label class="form-label" for="proposedMark">Proposed mark</label><input class="form-control" id="proposedMark" type="number" step="0.01" min="0" name="proposed_mark"></div>
                    <div class="col-lg-3"><label class="form-label" for="correctionReason">Reason</label><textarea class="form-control" id="correctionReason" name="reason" minlength="10" maxlength="1000" required></textarea></div>
                    <div class="col-12"><button class="btn btn-maroon">Send for Academic Approval</button></div>
                </form>
                <script>
                const markSelect=document.getElementById('markSelect');
                const proposedStatus=document.getElementById('proposedStatus');
                const proposedMark=document.getElementById('proposedMark');
                const syncProposedMark=()=>{
                    const needsMark=['marked','confirmed_zero'].includes(proposedStatus.value);
                    proposedMark.required=needsMark;
                    proposedMark.disabled=!needsMark;
                    proposedMark.max=markSelect.selectedOptions[0]?.dataset.max||'';
                    proposedMark.value=proposedStatus.value==='confirmed_zero'&&needsMark?'0':'';
                };
                proposedStatus.addEventListener('change',syncProposedMark);
                markSelect.addEventListener('change',syncProposedMark);
                syncProposedMark();
                </script>
            <?php endif;?>
        </section>
        <section class="card lecturer-panel">
            <div class="lecturer-panel-heading"><h2 class="h6 mb-0">Correction Request History</h2><span class="lecturer-panel-count"><?=number_format(count($requests))?></span></div>
            <?php if(!$requests):?><div class="lecturer-empty"><i class="bi bi-clock-history"></i><span>No correction requests have been submitted.</span></div><?php else:?>
                <div class="table-responsive p-3"><table class="table lecturer-dashboard-table align-middle mb-0">
                    <thead><tr><th>Course / Assessment</th><th>Student</th><th>Current record</th><th>Requested record</th><th>Reason</th><th>Status</th><th>Decision details</th></tr></thead>
                    <tbody><?php foreach($requests as $request):?><tr>
                        <td><?=e($request['code'].' · '.$request['title'])?></td>
                        <td><?=e($request['student_number'].' · '.$request['first_name'].' '.$request['last_name'])?></td>
                        <td><?=e($request['previous_mark']??ucfirst($request['previous_status']))?></td>
                        <td><?=e($request['proposed_mark']??ucfirst(str_replace('_',' ',$request['proposed_status'])))?></td>
                        <td><?=e($request['request_reason'])?></td>
                        <td><span class="lecturer-status-pill <?=e($request['status']==='approved'?'published':($request['status']==='pending'?'submitted':'returned'))?>"><?=e(ucfirst($request['status']))?></span></td>
                        <td><?=$request['reviewed_at']?e(($request['reviewer_first']??'').' '.($request['reviewer_last']??'').' · '.date('d M Y',strtotime($request['reviewed_at'])).' · '.($request['review_reason']??'')):'Awaiting review'?></td>
                    </tr><?php endforeach;?></tbody>
                </table></div>
            <?php endif;?>
        </section>
    </div>
<?php include __DIR__.'/../includes/footer.php'; ?>
