<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/../includes/db.php';
require_once __DIR__.'/../includes/helpers.php';
require_once __DIR__.'/../includes/auth.php';
require_once __DIR__.'/../includes/retakes.php';
require_retake_authorization_permission();

if ($_SERVER['REQUEST_METHOD']==='POST') {
    if (!csrf_check()) {
        flash('danger','Invalid CSRF token.');
    } else {
        $action=$_POST['action']??'';
        if ($action==='scan') {
            $failed=db_all(
                'SELECT r.id,e.student_id,co.course_id
                 FROM results r
                 JOIN enrolments e ON e.id=r.enrolment_id
                 JOIN course_offerings co ON co.id=e.offering_id
                 WHERE r.status="approved" AND r.published_at IS NOT NULL
                   AND (r.grade_point=0 OR r.grade_point IS NULL)',
                []
            );
            $created=0;
            foreach($failed as $row){
                $before=db_one('SELECT COUNT(*) AS count FROM retake_records WHERE student_id=? AND course_id=?',
                    [(int)$row['student_id'],(int)$row['course_id']]);
                identify_failed_retake_eligibility((int)$row['student_id'],(int)$row['course_id'],(int)$row['id']);
                $after=db_one('SELECT COUNT(*) AS count FROM retake_records WHERE student_id=? AND course_id=?',
                    [(int)$row['student_id'],(int)$row['course_id']]);
                if ((int)$after['count']>(int)$before['count']) $created++;
            }
            audit_log(current_user()['id'],'retake_eligibility_scan','Scanned '.count($failed).' failed published results.');
            flash('success',$created?'Created '.$created.' retake record(s).':'No new retake records were identified.');
        } elseif ($action==='decision') {
            $retake_id=(int)($_POST['retake_id']??0);
            $decision=$_POST['decision']??'';
            $reason=trim((string)($_POST['reason']??''));
            $retake_type=$_POST['retake_type']??'';
            $deadline=trim((string)($_POST['registration_deadline']??''));
            $offering_id=(int)($_POST['offering_id']??0);
            $record=db_one('SELECT * FROM retake_records WHERE retake_id=?',[$retake_id]);
            if (!$record) {
                flash('danger','Retake record not found.');
            } elseif (!in_array($decision,['approved','rejected','cancelled'],true)) {
                flash('danger','Invalid authorization decision.');
            } elseif (strlen($reason)<5) {
                flash('danger','Enter a decision reason of at least five characters.');
            } elseif ($decision==='approved'&&!in_array($retake_type,['supplementary','course_repetition','deferred'],true)) {
                flash('danger','Select an authorized retake type.');
            } else {
                db()->beginTransaction();
                $authorization_status=$decision;
                $updated=db_run(
                    'UPDATE retake_records SET eligibility_status=?,authorization_status=?,retake_type=?,
                     offering_id=?,registration_deadline=?,authorization_reason=?,authorized_by=?,authorized_at=CURRENT_TIMESTAMP
                     WHERE retake_id=?',
                    [$decision==='approved'?'eligible':'not_eligible',$authorization_status,
                     $decision==='approved'?$retake_type:null,$offering_id>0?$offering_id:null,
                     $deadline!==''?$deadline:null,$reason,current_user()['id'],$retake_id]
                );
                db_run(
                    'UPDATE retake_eligibility SET eligibility_status=?,review_notes=?,reviewed_by=?,reviewed_at=CURRENT_TIMESTAMP
                     WHERE student_id=? AND course_id=?',
                    [$decision==='approved'?'eligible':'not_eligible',$reason,current_user()['id'],
                     (int)$record['student_id'],(int)$record['course_id']]
                );
                db_run(
                    'INSERT INTO retake_approvals (retake_id,approval_type,decision,officer_id,comments)
                     VALUES (?, "authorization", ?, ?, ?)',
                    [$retake_id,$decision,current_user()['id'],$reason]
                );
                $student_user=db_one('SELECT u.id FROM students s JOIN users u ON u.id=s.user_id WHERE s.id=?',
                    [(int)$record['student_id']]);
                if ($student_user) {
                    db_run(
                        'INSERT INTO notifications (user_id,message,link) VALUES (?,?,?)',
                        [(int)$student_user['id'],'Your retake request was '.$decision.'.','/student/retakes.php']
                    );
                }
                audit_log(current_user()['id'],'retake_authorization_'.$decision,'Retake '.$retake_id.' '.$decision.'. '.$reason);
                db()->commit();
                flash('success','Retake '.$decision.'.');
            }
        } elseif ($action==='schedule') {
            $retake_id=(int)($_POST['retake_id']??0);
            $assessment_type=$_POST['assessment_type']??'';
            $date=trim((string)($_POST['examination_date']??''));
            $venue=trim((string)($_POST['venue']??''));
            $reason=trim((string)($_POST['reason']??''));
            if (!in_array($assessment_type,['supplementary','deferred','repeated_course'],true)||strlen($date)<10) {
                flash('danger','Choose an assessment type and examination date.');
            } else {
                db_run(
                    'INSERT INTO retake_assessments
                     (retake_id,assessment_type,examination_date,venue,reason,created_by)
                     VALUES (?,?,?,?,?,?)',
                    [$retake_id,$assessment_type,$date,$venue,$reason?:null,current_user()['id']]
                );
                audit_log(current_user()['id'],'retake_assessment_scheduled','Scheduled retake assessment '.$retake_id);
                flash('success','Retake assessment scheduled.');
            }
        }
    }
    redirect('/admin/retakes.php');
}

$records=db_all(
    'SELECT rr.*,u.first_name,u.last_name,s.student_number,c.code,c.name,
            ca.final_mark,ca.grade,ca.approved_at
     FROM retake_records rr
     JOIN students s ON s.id=rr.student_id
     JOIN users u ON u.id=s.user_id
     JOIN courses c ON c.id=rr.course_id
     LEFT JOIN course_attempts ca ON ca.attempt_id=rr.original_attempt_id
     ORDER BY rr.updated_at DESC,rr.created_at DESC',
    []
);
$offerings=db_all(
    'SELECT co.id,c.code,c.name,se.academic_year,se.name AS semester_name
     FROM course_offerings co JOIN courses c ON c.id=co.course_id
     JOIN semesters se ON se.id=co.semester_id
     WHERE co.status="active" ORDER BY se.start_date DESC,c.code',
    []
);
$page_title='Retake Management';
include __DIR__.'/../includes/header.php';
include __DIR__.'/../includes/sidebar.php';
?>
<main class="main-shell">
<header class="topbar"><div class="d-flex align-items-center gap-2"><button class="btn d-lg-none" onclick="toggleSidebar()"><i class="bi bi-list"></i></button><strong>Retake Management</strong></div><div class="user-chip"><div class="initials"><?=e($initials)?></div><strong><?=e($full_name)?></strong></div></header>
<div class="page-content">
<div class="d-flex justify-content-between align-items-center mb-4"><div><h1 class="h4 mb-1">Retake Management</h1><p class="text-muted mb-0">Eligibility identification and academic authorization.</p></div><form method="post"><?=csrf_field()?><input type="hidden" name="action" value="scan"><button class="btn btn-maroon">Scan Failed Published Results</button></form></div>
<div class="card p-4"><div class="table-responsive"><table class="table align-middle"><thead><tr><th>Student</th><th>Course / Original Result</th><th>Eligibility</th><th>Authorization</th><th>Actions</th></tr></thead><tbody>
<?php foreach($records as $row):?><tr>
<td><strong><?=e($row['student_number'])?></strong><div><?=e($row['first_name'].' '.$row['last_name'])?></div></td>
<td><strong><?=e($row['code'].' - '.$row['name'])?></strong><div class="text-muted"><?=e($row['final_mark']!==null?$row['final_mark'].'% · '.$row['grade']:'No result')?></div></td>
<td><span class="badge bg-secondary"><?=e(ucwords(str_replace('_',' ',$row['eligibility_status'])))?></span></td>
<td><span class="badge <?=e($row['authorization_status']==='approved'?'bg-success':($row['authorization_status']==='rejected'?'bg-danger':'bg-secondary'))?>"><?=e(ucwords(str_replace('_',' ',$row['authorization_status'])))?></span></td>
<td><?php if($row['authorization_status']==='pending_review'):?><button class="btn btn-sm btn-outline-primary" type="button" data-bs-toggle="collapse" data-bs-target="#retake<?= (int)$row['retake_id'] ?>">Review</button><?php else:?><span class="text-muted">Decided</span><?php endif;?></td>
</tr>
<?php if($row['authorization_status']==='pending_review'):?><tr><td colspan="5"><div class="collapse card p-3" id="retake<?= (int)$row['retake_id'] ?>"><form method="post" class="row g-3"><?=csrf_field()?><input type="hidden" name="action" value="decision"><input type="hidden" name="retake_id" value="<?=(int)$row['retake_id']?>"><div class="col-md-3"><label class="form-label">Decision</label><select class="form-select" name="decision"><option value="approved">Approved</option><option value="rejected">Rejected</option><option value="cancelled">Cancelled</option></select></div><div class="col-md-3"><label class="form-label">Retake type</label><select class="form-select" name="retake_type"><option value="">Select</option><option value="supplementary">Supplementary</option><option value="course_repetition">Course repetition</option><option value="deferred">Deferred</option></select></div><div class="col-md-3"><label class="form-label">Offering</label><select class="form-select" name="offering_id"><option value="0">Not required</option><?php foreach($offerings as $offering):?><option value="<?=(int)$offering['id']?>"><?=e($offering['code'].' · '.$offering['academic_year'].' '.$offering['semester_name'])?></option><?php endforeach;?></select></div><div class="col-md-3"><label class="form-label">Registration deadline</label><input class="form-control" type="date" name="registration_deadline"></div><div class="col-12"><label class="form-label">Decision reason</label><textarea class="form-control" name="reason" required minlength="5"></textarea></div><div class="col-12"><button class="btn btn-maroon">Save Decision</button></div></form></div></td></tr><?php endif;?>
<?php endforeach;?></tbody></table></div></div>
</div>
</main>
<?php include __DIR__.'/../includes/footer.php'; ?>
