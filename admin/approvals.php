<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/../includes/db.php';
require_once __DIR__.'/../includes/helpers.php';
require_once __DIR__.'/../includes/auth.php';
require_once __DIR__.'/../includes/grading.php';
require_once __DIR__.'/../includes/risk.php';
require_mark_approval_permission();

if($_SERVER['REQUEST_METHOD']==='POST'){
    if(!csrf_check()){
        flash('danger','Invalid CSRF token.');
        redirect('/admin/approvals.php');
    }

    $action=$_POST['action']??'';
    $reason_value=$_POST['reason']??'';
    $reason=is_scalar($reason_value)?trim((string)$reason_value):'';
    if(in_array($action,['approve_sheet','return_sheet','publish_sheet'],true)){
        $sheet_id=(int)($_POST['sheet_id']??0);
        $sheet=db_one(
            'SELECT ms.*,a.title,a.offering_id,co.lecturer_id,submitter.role AS submitter_role
             FROM assessment_mark_sheets ms
             JOIN assessments a ON a.id=ms.assessment_id
             JOIN course_offerings co ON co.id=a.offering_id
             LEFT JOIN users submitter ON submitter.id=ms.submitted_by
             WHERE ms.id=?',
            [$sheet_id]
        );
        if(!$sheet){
            flash('danger','Mark sheet not found.');
        }elseif((int)$sheet['submitted_by']===(int)current_user()['id']
            ||(int)$sheet['lecturer_id']===(int)current_user()['id']){
            flash('danger','You cannot approve or publish a mark sheet you submitted.');
        }elseif($action==='return_sheet'&&strlen($reason)<5){
            flash('danger','Enter a reason of at least five characters when returning a mark sheet.');
        }elseif($action==='approve_sheet'&&$sheet['status']!=='submitted'){
            flash('danger','Only submitted mark sheets can be approved.');
        }elseif($action==='return_sheet'&&$sheet['status']!=='submitted'){
            flash('danger','Only submitted mark sheets can be returned.');
        }elseif($action==='publish_sheet'&&$sheet['status']!=='approved'){
            flash('danger','Only approved mark sheets can be published.');
        }else{
            $integrity=db_one(
                'SELECT
                    (SELECT COUNT(*) FROM assessment_mark_sheet_items WHERE mark_sheet_id=?) AS item_count,
                    (SELECT COUNT(*) FROM enrolments WHERE offering_id=? AND status="enrolled") AS roster_count,
                    (SELECT COUNT(*) FROM assessment_mark_sheet_items i
                     LEFT JOIN assessment_marks am
                       ON am.assessment_id=? AND am.enrolment_id=i.enrolment_id
                     WHERE i.mark_sheet_id=? AND (
                         am.id IS NULL
                         OR NOT (am.marks_obtained <=> i.marks_obtained)
                         OR am.status<>i.assessment_status
                         OR NOT (am.feedback <=> i.feedback)
                     )) AS changed_count',
                [$sheet_id,$sheet['offering_id'],$sheet['assessment_id'],$sheet_id]
            );
            if((int)$integrity['item_count']!==(int)$integrity['roster_count']||(int)$integrity['changed_count']>0){
                flash('danger','The enrolled roster or marks changed after submission. Ask the lecturer to review and resubmit the sheet.');
            }else{
                db()->beginTransaction();
                if($action==='approve_sheet'){
                    $transitioned=db_run(
                        'UPDATE assessment_mark_sheets SET status="approved",reviewed_by=?,reviewed_at=CURRENT_TIMESTAMP,review_comment=? WHERE id=? AND status="submitted"',
                        [current_user()['id'],$reason?:null,$sheet_id]
                    );
                    if($transitioned)db_run(
                        'UPDATE assessment_marks am
                         JOIN assessment_mark_sheet_items i ON i.enrolment_id=am.enrolment_id
                         SET am.approval_status="approved",am.approved_by=?,am.approved_at=CURRENT_TIMESTAMP
                         WHERE i.mark_sheet_id=? AND am.assessment_id=?',
                        [current_user()['id'],$sheet_id,$sheet['assessment_id']]
                    );
                    $decision='approved';
                    $message='Your mark sheet for '.$sheet['title'].' was approved and is ready to publish.';
                }elseif($action==='return_sheet'){
                    $transitioned=db_run(
                        'UPDATE assessment_mark_sheets SET status="returned",reviewed_by=?,reviewed_at=CURRENT_TIMESTAMP,review_comment=? WHERE id=? AND status="submitted"',
                        [current_user()['id'],$reason,$sheet_id]
                    );
                    if($transitioned)db_run(
                        'UPDATE assessment_marks am
                         JOIN assessment_mark_sheet_items i ON i.enrolment_id=am.enrolment_id
                         SET am.approval_status="returned"
                         WHERE i.mark_sheet_id=? AND am.assessment_id=?',
                        [$sheet_id,$sheet['assessment_id']]
                    );
                    $decision='returned';
                    $message='Your mark sheet for '.$sheet['title'].' was returned: '.$reason;
                }else{
                    $transitioned=db_run(
                        'UPDATE assessment_mark_sheets SET status="published",reviewed_by=?,reviewed_at=CURRENT_TIMESTAMP,published_at=CURRENT_TIMESTAMP WHERE id=? AND status="approved"',
                        [current_user()['id'],$sheet_id]
                    );
                    if($transitioned)db_run(
                        'UPDATE assessment_marks am
                         JOIN assessment_mark_sheet_items i ON i.enrolment_id=am.enrolment_id
                         SET am.approval_status="published"
                         WHERE i.mark_sheet_id=? AND am.assessment_id=?',
                        [$sheet_id,$sheet['assessment_id']]
                    );
                    $decision='published';
                    $message='Approved marks for '.$sheet['title'].' are now available to students.';
                }
                if(!$transitioned){
                    db()->rollBack();
                    flash('warning','Another reviewer changed this mark sheet. Reload before taking action.');
                }else{
                db_run(
                    'INSERT INTO assessment_approval_history (mark_sheet_id,reviewer_id,decision,decision_reason)
                     VALUES (?,?,?,?)',
                    [$sheet_id,current_user()['id'],$decision,$reason?:null]
                );
                db_run(
                    'INSERT INTO notifications (user_id,message,link) VALUES (?,?,?)',
                    [
                        $sheet['submitted_by'],
                        $message,
                        ($sheet['submitter_role']==='admin'?'/admin/marks.php?':'/lecturer/marks.php?offering_id='.(int)$sheet['offering_id'].'&').'assessment_id='.(int)$sheet['assessment_id']
                    ]
                );
                audit_log(current_user()['id'],'assessment_mark_sheet_'.$decision,'Mark sheet '.$sheet_id.' '.$decision.($reason?': '.$reason:''));
                db()->commit();
                if($action==='publish_sheet'){
                    $student_ids=db_all(
                        'SELECT DISTINCT e.student_id
                         FROM assessment_mark_sheet_items i
                         JOIN enrolments e ON e.id=i.enrolment_id
                         WHERE i.mark_sheet_id=?',
                        [$sheet_id]
                    );
                    foreach($student_ids as $student){
                        calculate_risk((int)$student['student_id'],'assessment_marks_published');
                    }
                }
                flash('success',$action==='return_sheet'?'Mark sheet returned to the lecturer.':($action==='approve_sheet'?'Mark sheet approved.':'Approved marks published to students.'));
                }
            }
        }
    }elseif(in_array($action,['approve_result','return_result'],true)){
        $result_id=(int)($_POST['result_id']??0);
        $result=db_one(
            'SELECT r.*,e.student_id,co.id AS offering_id,co.semester_id,co.lecturer_id
             FROM results r
             JOIN enrolments e ON e.id=r.enrolment_id
             JOIN course_offerings co ON co.id=e.offering_id
             WHERE r.id=?',
            [$result_id]
        );
        if(!$result||$result['status']!=='submitted'||$result['final_mark']===null){
            flash('danger','Only complete submitted results can be reviewed.');
        }elseif((int)$result['submitted_by']===(int)current_user()['id']
            ||(int)$result['lecturer_id']===(int)current_user()['id']){
            flash('danger','You cannot approve a result that you submitted.');
        }elseif($action==='return_result'&&strlen($reason)<5){
            flash('danger','Enter a correction reason of at least five characters.');
        }else{
            db()->beginTransaction();
            if($action==='approve_result'){
                $transitioned=db_run(
                    'UPDATE results SET status="approved",approved_by=?,approved_at=CURRENT_TIMESTAMP,review_comment=NULL WHERE id=? AND status="submitted"',
                    [current_user()['id'],$result_id]
                );
                $message='Your submitted final result was approved and is ready for publication.';
                $decision='approved';
            }else{
                $transitioned=db_run(
                    'UPDATE results SET status="returned",approved_by=NULL,approved_at=NULL,review_comment=? WHERE id=? AND status="submitted"',
                    [$reason,$result_id]
                );
                $message='Your submitted result was returned: '.$reason;
                $decision='returned';
            }
            if(!$transitioned){
                db()->rollBack();
                flash('warning','Another reviewer changed this result. Reload before taking action.');
                redirect('/admin/approvals.php');
            }
            if($result['submitted_by']){
                db_run('INSERT INTO notifications (user_id,message,link) VALUES (?,?,?)',
                    [$result['submitted_by'],$message,'/lecturer/results.php?offering_id='.$result['offering_id']]);
            }
            audit_log(current_user()['id'],'final_result_'.$decision,'Result '.$result_id.' '.$decision.($reason?': '.$reason:''));
            db()->commit();
            if($action==='approve_result'){
                refresh_summary((int)$result['student_id'],(int)$result['semester_id']);
                calculate_risk((int)$result['student_id'],'result_approved');
            }
            flash('success',$action==='approve_result'?'Result approved and ready for publication.':'Result returned to the lecturer.');
        }
    }elseif(in_array($action,['approve_correction','reject_correction'],true)){
        $request_id=(int)($_POST['correction_id']??0);
        $decision_reason_value=$_POST['decision_reason']??'';
        $decision_reason=is_scalar($decision_reason_value)?trim((string)$decision_reason_value):'';
        $request=db_one(
            'SELECT cr.*,am.id AS mark_id,am.enrolment_id,am.marks_obtained AS current_mark,
                    am.status AS current_status,am.approval_status,a.id AS assessment_id,
                    a.title,a.offering_id,co.lecturer_id,e.student_id
             FROM assessment_mark_correction_requests cr
             JOIN assessment_marks am ON am.id=cr.assessment_mark_id
             JOIN assessments a ON a.id=am.assessment_id
             JOIN course_offerings co ON co.id=a.offering_id
             JOIN enrolments e ON e.id=am.enrolment_id
             WHERE cr.id=?',
            [$request_id]
        );
        if(!$request||$request['status']!=='pending'){
            flash('danger','Only pending correction requests can be reviewed.');
        }elseif((int)$request['requested_by']===(int)current_user()['id']){
            flash('danger','You cannot approve your own correction request.');
        }elseif($action==='reject_correction'&&strlen($decision_reason)<5){
            flash('danger','Enter a reason of at least five characters when rejecting a correction request.');
        }else{
            db()->beginTransaction();
            $current_mark=db_one(
                'SELECT marks_obtained,status,approval_status
                 FROM assessment_marks WHERE id=? FOR UPDATE',
                [$request['mark_id']]
            );
            $same_mark=$current_mark
                &&$current_mark['status']===$request['previous_status']
                &&(($current_mark['marks_obtained']===null&&$request['previous_mark']===null)
                    ||($current_mark['marks_obtained']!==null&&$request['previous_mark']!==null
                        &&(float)$current_mark['marks_obtained']===(float)$request['previous_mark']));
            if(!$same_mark||!in_array($current_mark['approval_status'],['approved','published'],true)){
                db()->rollBack();
                flash('danger','The official mark has changed since this request was created. Do not approve a stale correction; ask the lecturer to submit a new request.');
            }else{
                $new_request_status=$action==='approve_correction'?'approved':'rejected';
                $transitioned=db_run(
                    'UPDATE assessment_mark_correction_requests
                     SET status=?,reviewed_by=?,reviewed_at=CURRENT_TIMESTAMP,review_reason=?
                     WHERE id=? AND status="pending"',
                    [$new_request_status,(int)current_user()['id'],$decision_reason?:null,$request_id]
                );
                if(!$transitioned){
                    db()->rollBack();
                    flash('warning','Another reviewer updated this correction request. Reload before taking action.');
                }else{
                    if($action==='approve_correction'){
                        $mark_feedback=in_array($request['proposed_status'],['missed','excused','exempted','confirmed_zero','cancelled'],true)
                            ?$request['request_reason']
                            :null;
                        db_run(
                            'UPDATE assessment_marks
                             SET marks_obtained=?,status=?,feedback=?,approved_by=?,approved_at=CURRENT_TIMESTAMP
                             WHERE id=?',
                            [$request['proposed_mark'],$request['proposed_status'],$mark_feedback,(int)current_user()['id'],$request['mark_id']]
                        );
                        db_run(
                            'INSERT INTO assessment_mark_changes
                                (assessment_mark_id,previous_mark,new_mark,previous_status,new_status,change_reason,changed_by)
                             VALUES (?,?,?,?,?,?,?)',
                            [$request['mark_id'],$request['previous_mark'],$request['proposed_mark'],$request['previous_status'],$request['proposed_status'],
                                $request['request_reason'].($decision_reason?' | Approval: '.$decision_reason:''),(int)current_user()['id']]
                        );
                        $assignment=db_one('SELECT id FROM assignments WHERE assessment_id=?',[$request['assessment_id']]);
                        if($assignment){
                            db_run(
                                'UPDATE submissions SET marks=?
                                 WHERE assignment_id=? AND student_id=?',
                                [$request['proposed_mark'],$assignment['id'],$request['student_id']]
                            );
                        }
                        $message='Your mark correction request for '.$request['title'].' was approved.';
                    }else{
                        $message='Your mark correction request for '.$request['title'].' was rejected: '.$decision_reason;
                    }
                    db_run(
                        'INSERT INTO notifications (user_id,message,link) VALUES (?,?,?)',
                        [$request['requested_by'],$message,'/lecturer/mark_corrections.php']
                    );
                    audit_log((int)current_user()['id'],'mark_correction_'.$new_request_status,
                        'Correction request '.$request_id.' '.$new_request_status.($decision_reason?': '.$decision_reason:''));
                    db()->commit();
                    if($action==='approve_correction'){
                        calculate_risk((int)$request['student_id'],'assessment_mark_corrected');
                    }
                    flash('success',$action==='approve_correction'?'Correction approved and applied.':'Correction request rejected; the official mark was not changed.');
                }
            }
        }
    }else{
        flash('danger','Invalid approval action.');
    }
    redirect('/admin/approvals.php');
}

$sheets=db_all(
    'SELECT ms.id,ms.assessment_id,ms.version_number,ms.status,ms.submitted_at,ms.review_comment,
            a.title,a.type,c.code,c.name AS course_name,se.academic_year,se.name AS semester_name,
            submitter.first_name,submitter.last_name,
            (SELECT COUNT(*) FROM assessment_mark_sheet_items i WHERE i.mark_sheet_id=ms.id) AS student_count
     FROM assessment_mark_sheets ms
     JOIN assessments a ON a.id=ms.assessment_id
     JOIN course_offerings co ON co.id=a.offering_id
     JOIN courses c ON c.id=co.course_id
     JOIN semesters se ON se.id=co.semester_id
     JOIN users submitter ON submitter.id=ms.submitted_by
     ORDER BY FIELD(ms.status,"submitted","approved","returned","published"),ms.submitted_at DESC
     LIMIT 100'
);
$selected_sheet_id=(int)($_GET['sheet_id']??0);
$selected_sheet=$selected_sheet_id?db_one(
    'SELECT ms.*,a.title,a.type,a.max_marks,c.code,c.name AS course_name,
            submitter.first_name AS submitter_first,submitter.last_name AS submitter_last
     FROM assessment_mark_sheets ms
     JOIN assessments a ON a.id=ms.assessment_id
     JOIN course_offerings co ON co.id=a.offering_id
     JOIN courses c ON c.id=co.course_id
     JOIN users submitter ON submitter.id=ms.submitted_by
     WHERE ms.id=?',
    [$selected_sheet_id]
):null;
$sheet_items=$selected_sheet?db_all(
    'SELECT i.*,s.student_number,u.first_name,u.last_name
     FROM assessment_mark_sheet_items i
     JOIN enrolments e ON e.id=i.enrolment_id
     JOIN students s ON s.id=e.student_id
     JOIN users u ON u.id=s.user_id
     WHERE i.mark_sheet_id=?
     ORDER BY u.last_name,u.first_name',
    [$selected_sheet_id]
):[];
$submitted_results=db_all(
    'SELECT r.id,r.coursework_mark,r.exam_mark,r.final_mark,r.grade,r.submitted_at,r.review_comment,
            s.student_number,u.first_name,u.last_name,c.code,c.name AS course_name,
            co.id AS offering_id,se.academic_year,se.name AS semester_name,submitter.id AS submitter_id
     FROM results r
     JOIN enrolments e ON e.id=r.enrolment_id
     JOIN students s ON s.id=e.student_id
     JOIN users u ON u.id=s.user_id
     JOIN course_offerings co ON co.id=e.offering_id
     JOIN courses c ON c.id=co.course_id
     JOIN semesters se ON se.id=co.semester_id
     LEFT JOIN users submitter ON submitter.id=r.submitted_by
     WHERE r.status="submitted"
     ORDER BY r.submitted_at,c.code,u.last_name
     LIMIT 100'
);
$corrections=db_all(
     'SELECT cr.id,cr.previous_mark,cr.proposed_mark,cr.previous_status,cr.proposed_status,
             cr.request_reason,cr.created_at,am.approval_status,a.title,a.max_marks,c.code,
             s.student_number,u.first_name,u.last_name,requester.first_name AS requester_first,
             requester.last_name AS requester_last
      FROM assessment_mark_correction_requests cr
      JOIN assessment_marks am ON am.id=cr.assessment_mark_id
      JOIN assessments a ON a.id=am.assessment_id
      JOIN course_offerings co ON co.id=a.offering_id
      JOIN courses c ON c.id=co.course_id
      JOIN enrolments e ON e.id=am.enrolment_id
      JOIN students s ON s.id=e.student_id
      JOIN users u ON u.id=s.user_id
      JOIN users requester ON requester.id=cr.requested_by
      WHERE cr.status="pending"
      ORDER BY cr.created_at
      LIMIT 100'
);
$page_title='Assessment Approvals';
include __DIR__.'/../includes/header.php';
include __DIR__.'/../includes/sidebar.php';
?>
<main class="main-shell">
    <header class="topbar"><div class="d-flex align-items-center gap-2"><button class="btn d-lg-none" onclick="toggleSidebar()"><i class="bi bi-list"></i></button><strong><?=e($page_title)?></strong></div><div class="user-chip"><div class="initials"><?=e($initials)?></div><strong><?=e($full_name)?></strong></div></header>
    <div class="page-content">
        <h1 class="h4 mb-2">Assessment Approvals</h1>
        <p class="text-muted mb-4">Review submitted mark sheets and final results. Academic approval is restricted to authorized approvers; final results are published separately by publication officers.</p>
        <?php if(!empty($_SESSION['flash'])){$flash=$_SESSION['flash'];unset($_SESSION['flash']);?><div class="alert alert-<?=e($flash['type'])?>"><?=e($flash['message'])?></div><?php }?>

        <section class="card p-4 mb-4">
            <h2 class="h5 mb-3">Assessment mark sheets</h2>
            <?php if(!$sheets):?><div class="empty-state">No assessment mark sheets have been submitted.</div><?php else:?>
                <div class="table-responsive"><table class="table align-middle"><thead><tr><th>Assessment</th><th>Course</th><th>Submitted by</th><th>Version</th><th>Students</th><th>Status</th><th></th></tr></thead><tbody>
                    <?php foreach($sheets as $sheet):?><tr>
                        <td><?=e($sheet['title'])?><small class="d-block text-muted"><?=e(ucfirst($sheet['type']))?></small></td>
                        <td><?=e($sheet['code'].' · '.$sheet['course_name'].' · '.$sheet['academic_year'].' '.$sheet['semester_name'])?></td>
                        <td><?=e($sheet['first_name'].' '.$sheet['last_name'])?></td><td>v<?=e($sheet['version_number'])?></td><td><?=number_format((int)$sheet['student_count'])?></td>
                        <td><span class="badge text-bg-light"><?=e(ucfirst($sheet['status']))?></span></td>
                        <td><a class="btn btn-sm btn-outline-secondary" href="<?=e(BASE_URL.'/admin/approvals.php?sheet_id='.(int)$sheet['id'])?>">Review</a></td>
                    </tr><?php endforeach;?>
                </tbody></table></div>
            <?php endif;?>
        </section>

        <?php if($selected_sheet): ?>
            <section class="card p-4 mb-4">
                <div class="d-flex justify-content-between align-items-start gap-3 mb-3"><div><h2 class="h5 mb-1"><?=e($selected_sheet['code'].' · '.$selected_sheet['title'])?></h2><p class="text-muted mb-0">Submitted by <?=e($selected_sheet['submitter_first'].' '.$selected_sheet['submitter_last'])?> · Version <?=e($selected_sheet['version_number'])?></p></div><span class="badge text-bg-light"><?=e(ucfirst($selected_sheet['status']))?></span></div>
                <div class="table-responsive"><table class="table"><thead><tr><th>Student</th><th>Status</th><th>Mark</th><th>Feedback / reason</th></tr></thead><tbody>
                    <?php foreach($sheet_items as $item):?><tr><td><?=e($item['student_number'].' · '.$item['first_name'].' '.$item['last_name'])?></td><td><?=e(ucfirst(str_replace('_',' ',$item['assessment_status'])))?></td><td><?=e($item['marks_obtained']??'—')?><?=is_numeric($item['marks_obtained'])?' / '.e($selected_sheet['max_marks']):''?></td><td><?=e($item['feedback']??'—')?></td></tr><?php endforeach;?>
                </tbody></table></div>
                <?php if($selected_sheet['review_comment']):?><div class="alert alert-secondary"><?=e($selected_sheet['review_comment'])?></div><?php endif;?>
                <?php if($selected_sheet['status']==='submitted'): ?>
                    <div class="d-flex flex-wrap gap-2">
                        <form method="post"><?=csrf_field()?><input type="hidden" name="action" value="approve_sheet"><input type="hidden" name="sheet_id" value="<?=(int)$selected_sheet['id']?>"><button class="btn btn-maroon">Approve</button></form>
                        <form method="post" class="d-flex flex-grow-1 gap-2"><?=csrf_field()?><input type="hidden" name="action" value="return_sheet"><input type="hidden" name="sheet_id" value="<?=(int)$selected_sheet['id']?>"><input class="form-control" name="reason" minlength="5" maxlength="1000" placeholder="Reason for returning marks" required><button class="btn btn-outline-danger">Return for correction</button></form>
                    </div>
                <?php elseif($selected_sheet['status']==='approved'): ?>
                    <form method="post"><?=csrf_field()?><input type="hidden" name="action" value="publish_sheet"><input type="hidden" name="sheet_id" value="<?=(int)$selected_sheet['id']?>"><button class="btn btn-maroon">Publish to students</button></form>
                <?php endif;?>
            </section>
        <?php elseif($selected_sheet_id): ?>
            <div class="alert alert-warning">The requested mark sheet could not be found.</div>
        <?php endif;?>

        <section class="card p-4">
            <h2 class="h5 mb-3">Final results awaiting approval</h2>
            <?php if(!$submitted_results):?><div class="empty-state">No final results are awaiting approval.</div><?php else:?>
                <div class="table-responsive"><table class="table align-middle"><thead><tr><th>Student</th><th>Course offering</th><th>C/W / 40</th><th>Exam / 60</th><th>Total</th><th>Submitted</th><th>Decision</th></tr></thead><tbody>
                    <?php foreach($submitted_results as $result):?><tr>
                        <td><?=e($result['student_number'].' · '.$result['first_name'].' '.$result['last_name'])?></td>
                        <td><?=e($result['code'].' · '.$result['course_name'].' · '.$result['academic_year'].' '.$result['semester_name'])?></td>
                        <td><?=e($result['coursework_mark'])?></td><td><?=e($result['exam_mark'])?></td><td><?=e($result['final_mark'])?> · <?=e($result['grade'])?></td>
                        <td><?=e($result['submitted_at']?date('d M Y H:i',strtotime($result['submitted_at'])):'—')?></td>
                        <td><div class="d-flex flex-column gap-2">
                            <form method="post"><?=csrf_field()?><input type="hidden" name="action" value="approve_result"><input type="hidden" name="result_id" value="<?=(int)$result['id']?>"><button class="btn btn-sm btn-maroon">Approve</button></form>
                            <form method="post" class="d-flex gap-1"><?=csrf_field()?><input type="hidden" name="action" value="return_result"><input type="hidden" name="result_id" value="<?=(int)$result['id']?>"><input class="form-control form-control-sm" name="reason" minlength="5" maxlength="1000" placeholder="Correction reason" required><button class="btn btn-sm btn-outline-danger">Return</button></form>
                        </div></td>
                    </tr><?php endforeach;?>
                </tbody></table></div>
            <?php endif;?>
        </section>

        <section class="card p-4 mt-4">
            <h2 class="h5 mb-3">Mark correction requests</h2>
            <?php if(!$corrections):?><div class="empty-state">No mark correction requests are awaiting review.</div><?php else:?>
                <div class="table-responsive"><table class="table align-middle"><thead><tr><th>Assessment</th><th>Student</th><th>Original</th><th>Proposed</th><th>Lecturer reason</th><th>Decision</th></tr></thead><tbody>
                    <?php foreach($corrections as $correction):?><tr>
                        <td><?=e($correction['code'].' · '.$correction['title'])?></td>
                        <td><?=e($correction['student_number'].' · '.$correction['first_name'].' '.$correction['last_name'])?></td>
                        <td><?=e($correction['previous_mark']??ucfirst($correction['previous_status']))?></td>
                        <td><?=e($correction['proposed_mark']??ucfirst(str_replace('_',' ',$correction['proposed_status'])))?></td>
                        <td><?=e($correction['requester_first'].' '.$correction['requester_last'])?><small class="d-block text-muted"><?=e($correction['request_reason'])?></small></td>
                        <td><div class="d-flex flex-column gap-2">
                            <form method="post"><?=csrf_field()?><input type="hidden" name="action" value="approve_correction"><input type="hidden" name="correction_id" value="<?=(int)$correction['id']?>"><button class="btn btn-sm btn-maroon">Approve & apply</button></form>
                            <form method="post" class="d-flex gap-1"><?=csrf_field()?><input type="hidden" name="action" value="reject_correction"><input type="hidden" name="correction_id" value="<?=(int)$correction['id']?>"><input class="form-control form-control-sm" name="decision_reason" minlength="5" maxlength="1000" placeholder="Reason for rejection" required><button class="btn btn-sm btn-outline-danger">Reject</button></form>
                        </div></td>
                    </tr><?php endforeach;?>
                </tbody></table></div>
            <?php endif;?>
        </section>
    </div>
<?php include __DIR__.'/../includes/footer.php'; ?>
