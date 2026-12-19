<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/../includes/db.php';
require_once __DIR__.'/../includes/helpers.php';
require_once __DIR__.'/../includes/auth.php';
require_once __DIR__.'/../includes/retakes.php';
require_role('student');
$student=current_student();

if ($_SERVER['REQUEST_METHOD']==='POST') {
    if (!csrf_check()) {
        flash('danger','Invalid CSRF token.');
    } elseif (($_POST['action']??'')==='request') {
        $retake_id=(int)($_POST['retake_id']??0);
        try {
            submit_retake_request((int)$student['id'],$retake_id,(string)($_POST['reason']??''));
            $record=db_one('SELECT rr.*,u.id AS user_id,c.code,c.name FROM retake_records rr JOIN students s ON s.id=rr.student_id JOIN users u ON u.id=s.user_id JOIN courses c ON c.id=rr.course_id WHERE rr.retake_id=?',[$retake_id]);
            $officers=db_all('SELECT id FROM users WHERE role="academic_registrar" AND status="active" AND can_authorize_retakes=1');
            foreach($officers as $officer){
                db_run('INSERT INTO notifications (user_id,message,link) VALUES (?,?,?)',
                    [(int)$officer['id'],'A student submitted a retake request for '.$record['code'].'.','/admin/retakes.php']);
            }
            audit_log(current_user()['id'],'retake_request_submitted','Requested retake '.$retake_id);
            flash('success','Retake request submitted for Academic Office review.');
        } catch(RetakeValidationException $error) {
            flash('danger',$error->getMessage());
        }
    } elseif (($_POST['action']??'')==='register') {
        $retake_id=(int)($_POST['retake_id']??0);
        $offering_id=(int)($_POST['offering_id']??0);
        $record=db_one('SELECT * FROM retake_records WHERE retake_id=? AND student_id=? AND authorization_status="approved"',
            [$retake_id,(int)$student['id']]);
        $offering=$offering_id?db_one('SELECT co.*,c.code,c.name FROM course_offerings co JOIN courses c ON c.id=co.course_id WHERE co.id=? AND co.status="active"',[$offering_id]):null;
        if (!$record) {
            flash('danger','This retake is not approved.');
        } elseif ($record['retake_type']!=='course_repetition') {
            flash('danger','Only course repetition requires a course offering registration.');
        } elseif (!$offering||$record['course_id']!=(int)$offering['course_id']) {
            flash('danger','Select an active offering for the authorized course.');
        } elseif ($record['registration_deadline']&&date('Y-m-d')>$record['registration_deadline']) {
            flash('danger','The retake registration deadline has passed.');
        } elseif (db_one('SELECT id FROM retake_registrations WHERE retake_id=?',[$retake_id])) {
            flash('warning','This retake has already been registered.');
        } else {
            db()->beginTransaction();
            if ($offering['max_capacity']!==null) {
                $count=(int)db_one('SELECT COUNT(*) AS count FROM enrolments WHERE offering_id=? AND status="enrolled"',[$offering_id])['count'];
                if ($count>= (int)$offering['max_capacity']) {
                    db()->rollBack();
                    flash('danger','The selected offering is full.');
                    redirect('/student/retakes.php');
                }
            }
            db_run('INSERT INTO enrolments (student_id,offering_id,is_retake,status,enrolment_date) VALUES (?,?,1,"enrolled",CURRENT_TIMESTAMP)',
                [(int)$student['id'],$offering_id]);
            $enrolment_id=(int)db()->lastInsertId();
            db_run('INSERT INTO retake_registrations (retake_id,student_id,offering_id,enrolment_id,registration_status,registration_date,confirmed_at)
                    VALUES (?, ?, ?, ?, "registered", CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)',
                [$retake_id,(int)$student['id'],$offering_id,$enrolment_id]);
            db_run('INSERT INTO retake_approvals (retake_id,approval_type,decision,officer_id,comments)
                    VALUES (?, "registration", "approved", ?, "Student registered for authorized course repetition.")',
                [$retake_id,(int)($record['authorized_by'] ?? current_user()['id'])]);
            db_run('INSERT INTO notifications (user_id,message,link) VALUES (?,?,?)',
                [(int)current_user()['id'],'Your course repetition was registered.','/student/courses.php']);
            audit_log(current_user()['id'],'retake_registered','Registered retake '.$retake_id.' in offering '.$offering_id);
            db()->commit();
            flash('success','Course repetition registered successfully.');
        }
    }
    redirect('/student/retakes.php');
}

$records=db_all(
    'SELECT rr.*,c.code,c.name,ca.final_mark,ca.grade,ra.examination_date,ra.venue,ra.assessment_status
     FROM retake_records rr JOIN courses c ON c.id=rr.course_id
     LEFT JOIN course_attempts ca ON ca.attempt_id=rr.original_attempt_id
     LEFT JOIN retake_assessments ra ON ra.retake_assessment_id=
       (SELECT MAX(ram.retake_assessment_id) FROM retake_assessments ram WHERE ram.retake_id=rr.retake_id)
     WHERE rr.student_id=? ORDER BY rr.created_at DESC',
    [(int)$student['id']]
);
$page_title='My Retakes';
include __DIR__.'/../includes/header.php';
include __DIR__.'/../includes/sidebar.php';
?>
<main class="main-shell"><header class="topbar"><div class="d-flex align-items-center gap-2"><button class="btn d-lg-none" onclick="toggleSidebar()"><i class="bi bi-list"></i></button><strong>My Retakes</strong></div><div class="user-chip"><div class="initials"><?=e($initials)?></div><strong><?=e($full_name)?></strong></div></header>
<div class="page-content"><h1 class="h4 mb-4">My Retakes</h1>
<?php if(!$records):?><div class="card p-4"><div class="empty-state"><i class="bi bi-arrow-repeat"></i><h2 class="h6 mt-3">No retake records</h2><p>No approved failed result requires your attention.</p></div></div><?php endif;?>
<?php foreach($records as $row):?><div class="card p-4 mb-3">
<div class="d-flex justify-content-between"><div><h2 class="h5"><?=e($row['code'].' - '.$row['name'])?></h2><div class="text-muted">Original result: <?=e($row['final_mark']!==null?$row['final_mark'].'% · '.$row['grade']:'Not available')?></div></div><span class="badge <?=e($row['authorization_status']==='approved'?'bg-success':($row['authorization_status']==='rejected'?'bg-danger':'bg-secondary'))?>"><?=e(ucwords(str_replace('_',' ',$row['authorization_status'])))?></span></div>
<?php if($row['authorization_status']==='pending_review'):?><form method="post" class="mt-3"><?=csrf_field()?><input type="hidden" name="action" value="request"><input type="hidden" name="retake_id" value="<?=(int)$row['retake_id']?>"><label class="form-label">Request reason</label><textarea class="form-control mb-2" name="reason" required minlength="5"></textarea><button class="btn btn-maroon">Submit Retake Request</button></form><?php endif;?>
<?php if($row['authorization_status']==='approved'&&$row['retake_type']==='course_repetition'):?>
<?php $offerings=db_all('SELECT co.id,c.code,c.name,se.academic_year,se.name AS semester_name FROM course_offerings co JOIN courses c ON c.id=co.course_id JOIN semesters se ON se.id=co.semester_id WHERE co.course_id=? AND co.status="active" ORDER BY se.start_date DESC',[(int)$row['course_id']]);?>
<form method="post" class="row g-2 mt-3"><?=csrf_field()?><input type="hidden" name="action" value="register"><input type="hidden" name="retake_id" value="<?=(int)$row['retake_id']?>"><div class="col-md-8"><select class="form-control" name="offering_id" required><option value="">Select offering</option><?php foreach($offerings as $offering):?><option value="<?=(int)$offering['id']?>"><?=e($offering['code'].' · '.$offering['academic_year'].' '.$offering['semester_name'])?></option><?php endforeach;?></select></div><div class="col-md-4"><button class="btn btn-maroon w-100">Register for Course Repetition</button></div></form>
<?php endif;?>
<?php if($row['examination_date']):?><div class="mt-3"><strong>Examination:</strong> <?=e(date('d M Y H:i',strtotime($row['examination_date'])))?><?= $row['venue']?' · '.e($row['venue']):'' ?></div><?php endif;?>
</div><?php endforeach;?>
</div></main>
<?php include __DIR__.'/../includes/footer.php'; ?>
