<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/../includes/db.php';
require_once __DIR__.'/../includes/helpers.php';
require_once __DIR__.'/../includes/auth.php';
require_once __DIR__.'/../includes/retakes.php';
require_retake_authorization_permission();
if ($_SERVER['REQUEST_METHOD']==='POST') {
    if (!csrf_check()) flash('danger','Invalid CSRF token.');
    else {
        $retake_id=(int)($_POST['retake_id']??0);$decision=$_POST['decision']??'';$reason=trim((string)($_POST['reason']??''));$type=$_POST['retake_type']??'';$deadline=trim((string)($_POST['registration_deadline']??''));$offering=(int)($_POST['offering_id']??0);
        $record=db_one('SELECT * FROM retake_records WHERE retake_id=?',[$retake_id]);
        if(!$record)flash('danger','Retake record not found.');
        elseif(!in_array($decision,['approved','rejected','cancelled'],true)||strlen($reason)<5)flash('danger','Enter a valid decision and reason.');
        elseif($decision==='approved'&&!in_array($type,['supplementary','course_repetition','deferred'],true))flash('danger','Select the retake type.');
        else {
            db()->beginTransaction();
            db_run('UPDATE retake_records SET eligibility_status=?,authorization_status=?,retake_type=?,offering_id=?,registration_deadline=?,authorization_reason=?,authorized_by=?,authorized_at=CURRENT_TIMESTAMP WHERE retake_id=?',
                [$decision==='approved'?'eligible':'not_eligible',$decision,$decision==='approved'?$type:null,$offering>0?$offering:null,$deadline!==''?$deadline:null,$reason,current_user()['id'],$retake_id]);
            db_run('INSERT INTO retake_approvals (retake_id,approval_type,decision,officer_id,comments) VALUES (?, "authorization", ?, ?, ?)',[$retake_id,$decision,current_user()['id'],$reason]);
            $student=db_one('SELECT u.id FROM students s JOIN users u ON u.id=s.user_id WHERE s.id=?',[(int)$record['student_id']]);
            if($student)db_run('INSERT INTO notifications (user_id,message,link) VALUES (?,?,?)',[(int)$student['id'],'Your retake was '.$decision.'.','/student/retakes.php']);
            audit_log(current_user()['id'],'retake_authorization_'.$decision,'Retake '.$retake_id.' '.$decision.'. '.$reason);
            db()->commit();flash('success','Retake '.$decision.'.');
        }
    }redirect('/academic_registrar/retakes.php');
}
$status=$_GET['status']??'all';$params=[];$where='';if($status==='pending'){$where=' WHERE rr.authorization_status="pending_review"';}
$rows=db_all('SELECT rr.*,u.first_name,u.last_name,s.registration_number,c.code,c.name,ca.final_mark,ca.grade FROM retake_records rr JOIN students s ON s.id=rr.student_id JOIN users u ON u.id=s.user_id JOIN courses c ON c.id=rr.course_id LEFT JOIN course_attempts ca ON ca.attempt_id=rr.original_attempt_id'.$where.' ORDER BY rr.created_at DESC',$params);
$offerings=db_all('SELECT co.id,c.code,c.name,se.academic_year,se.name AS semester_name FROM course_offerings co JOIN courses c ON c.id=co.course_id JOIN semesters se ON se.id=co.semester_id WHERE co.status="active" ORDER BY se.start_date DESC,c.code');
$page_title='Retake Management';include __DIR__.'/../includes/header.php';include __DIR__.'/../includes/sidebar.php';
?>
<main class="main-shell"><header class="topbar"><div class="d-flex align-items-center gap-2"><button class="btn d-lg-none" onclick="toggleSidebar()"><i class="bi bi-list"></i></button><strong>Retake Management</strong></div><div class="user-chip"><div class="initials"><?=e($initials)?></div><strong><?=e($full_name)?></strong></div></header>
<div class="page-content"><h1 class="h4 mb-3">Retake Management</h1><ul class="nav nav-tabs mb-3"><li class="nav-item"><a class="nav-link <?=$status==='all'?'active':''?>" href="?status=all">All</a></li><li class="nav-item"><a class="nav-link <?=$status==='pending'?'active':''?>" href="?status=pending">Pending</a></li></ul><div class="card p-4"><div class="table-responsive"><table class="table align-middle"><thead><tr><th>Student</th><th>Course</th><th>Original Result</th><th>Status</th><th>Action</th></tr></thead><tbody><?php foreach($rows as $row):?><tr><td><strong><?=e($row['registration_number'])?></strong><div><?=e($row['first_name'].' '.$row['last_name'])?></div></td><td><?=e($row['code'].' - '.$row['name'])?></td><td><?=e($row['final_mark']!==null?$row['final_mark'].'% · '.$row['grade']:'—')?></td><td><?=e(ucwords(str_replace('_',' ',$row['authorization_status'])))?></td><td><?php if($row['authorization_status']==='pending_review'):?><button class="btn btn-sm btn-outline-primary" data-bs-toggle="collapse" data-bs-target="#review<?= (int)$row['retake_id'] ?>">Review</button><?php endif;?></td></tr><tr><td colspan="5"><div class="collapse" id="review<?= (int)$row['retake_id'] ?>"><form method="post" class="card p-3 row g-2"><?=csrf_field()?><input type="hidden" name="retake_id" value="<?=(int)$row['retake_id']?>"><div class="col-md-2"><select class="form-select" name="decision"><option value="approved">Approve</option><option value="rejected">Reject</option><option value="cancelled">Cancel</option></select></div><div class="col-md-2"><select class="form-select" name="retake_type"><option value="">Retake type</option><option value="supplementary">Supplementary</option><option value="course_repetition">Course repetition</option><option value="deferred">Deferred</option></select></div><div class="col-md-3"><select class="form-select" name="offering_id"><option value="0">Offering (optional)</option><?php foreach($offerings as $offering):?><option value="<?=(int)$offering['id']?>"><?=e($offering['code'].' · '.$offering['academic_year'].' '.$offering['semester_name'])?></option><?php endforeach;?></select></div><div class="col-md-2"><input class="form-control" type="date" name="registration_deadline"></div><div class="col-md-3"><input class="form-control" name="reason" minlength="5" required placeholder="Decision reason"></div><div class="col-12"><button class="btn btn-maroon">Save Decision</button></div></form></div></td></tr><?php endforeach;?></tbody></table></div></div></div></main><?php include __DIR__.'/../includes/footer.php'; ?>
