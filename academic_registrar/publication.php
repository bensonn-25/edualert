<?php
require_once __DIR__.'/../config.php';require_once __DIR__.'/../includes/db.php';require_once __DIR__.'/../includes/helpers.php';require_once __DIR__.'/../includes/auth.php';require_once __DIR__.'/../includes/grading.php';require_role('academic_registrar');
$can_publish=(int)(current_user()['can_publish_results']??0)===1;
if($_SERVER['REQUEST_METHOD']==='POST'){
    if(!csrf_check())flash('danger','Invalid CSRF token.');
    elseif(!$can_publish)flash('danger','Results publication permission is required.');
    elseif(($_POST['action']??'')==='publish'){
        $result_id=(int)($_POST['result_id']??0);
        $result=db_one('SELECT r.*,e.student_id,co.semester_id FROM results r JOIN enrolments e ON e.id=r.enrolment_id JOIN course_offerings co ON co.id=e.offering_id WHERE r.id=?',[$result_id]);
        if(!$result||$result['status']!=='approved'||$result['final_mark']===null||$result['published_at']!==null)flash('danger','Only complete, approved, unpublished results can be published.');
        else{
            db()->beginTransaction();
            $updated=db_run('UPDATE results SET published_at=CURRENT_TIMESTAMP,published_by=? WHERE id=? AND status="approved" AND published_at IS NULL',[current_user()['id'],$result_id]);
            if($updated){
                $student_user=db_one('SELECT u.id FROM students s JOIN users u ON u.id=s.user_id WHERE s.id=?',[(int)$result['student_id']]);
                if($student_user)db_run('INSERT INTO notifications (user_id,message,link) VALUES (?,?,?)',[(int)$student_user['id'],'An official final result has been published.','/student/results.php']);
                audit_log(current_user()['id'],'final_result_published','Published result '.$result_id);
                require_once __DIR__.'/../includes/retakes.php';
                recognize_published_result_attempt($result_id);
                db()->commit();refresh_summary((int)$result['student_id'],(int)$result['semester_id']);
                flash('success','Official result published.');
            }else{db()->rollBack();flash('warning','The result changed before publication.');}
        }
    }redirect('/academic_registrar/publication.php');
}
$ready=db_all('SELECT r.id,r.final_mark,r.grade,r.grade_point,r.approved_at,s.registration_number,u.first_name,u.last_name,c.code,c.name,se.academic_year,se.name AS semester_name FROM results r JOIN enrolments e ON e.id=r.enrolment_id JOIN students s ON s.id=e.student_id JOIN users u ON u.id=s.user_id JOIN course_offerings co ON co.id=e.offering_id JOIN courses c ON c.id=co.course_id JOIN semesters se ON se.id=co.semester_id WHERE r.status="approved" AND r.published_at IS NULL');
$history=db_all('SELECT r.id,r.published_at,s.registration_number,u.first_name,u.last_name,c.code,c.name FROM results r JOIN enrolments e ON e.id=r.enrolment_id JOIN students s ON s.id=e.student_id JOIN users u ON u.id=s.user_id JOIN course_offerings co ON co.id=e.offering_id JOIN courses c ON c.id=co.course_id WHERE r.published_at IS NOT NULL ORDER BY r.published_at DESC LIMIT 100');
$page_title='Results Publication';include __DIR__.'/../includes/header.php';include __DIR__.'/../includes/sidebar.php';
?>
<main class="main-shell"><header class="topbar"><div class="d-flex align-items-center gap-2"><button class="btn d-lg-none" onclick="toggleSidebar()"><i class="bi bi-list"></i></button><strong>Results Publication</strong></div><div class="user-chip"><div class="initials"><?=e($initials)?></div><strong><?=e($full_name)?></strong></div></header><div class="page-content"><h1 class="h4 mb-3">Results Publication</h1><?php if(!$can_publish):?><div class="alert alert-warning">Your account does not have the results publication permission.</div><?php endif;?><div class="card p-4 mb-3"><h2 class="h5">Ready for Publication</h2><div class="table-responsive"><table class="table"><thead><tr><th>Student</th><th>Course</th><th>Period</th><th>Mark</th><th>Grade</th><th>Action</th></tr></thead><tbody><?php foreach($ready as $row):?><tr><td><?=e($row['registration_number'].' · '.$row['first_name'].' '.$row['last_name'])?></td><td><?=e($row['code'].' - '.$row['name'])?></td><td><?=e($row['academic_year'].' '.$row['semester_name'])?></td><td><?=e($row['final_mark'])?></td><td><?=e($row['grade'])?></td><td><?php if($can_publish):?><form method="post"><?=csrf_field()?><input type="hidden" name="action" value="publish"><input type="hidden" name="result_id" value="<?=(int)$row['id']?>"><button class="btn btn-sm btn-maroon">Publish</button></form><?php endif;?></td></tr><?php endforeach;?></tbody></table></div></div><div class="card p-4"><h2 class="h5">Publication History</h2><div class="table-responsive"><table class="table"><thead><tr><th>Student</th><th>Course</th><th>Published</th></tr></thead><tbody><?php foreach($history as $row):?><tr><td><?=e($row['registration_number'].' · '.$row['first_name'].' '.$row['last_name'])?></td><td><?=e($row['code'].' - '.$row['name'])?></td><td><?=e(date('d M Y H:i',strtotime($row['published_at'])))?></td></tr><?php endforeach;?></tbody></table></div></div></div></main><?php include __DIR__.'/../includes/footer.php'; ?>
