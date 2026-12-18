<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/../includes/db.php';
require_once __DIR__.'/../includes/helpers.php';
require_once __DIR__.'/../includes/auth.php';
require_once __DIR__.'/../includes/grading.php';
require_once __DIR__.'/../includes/risk.php';
require_role('lecturer');

if($_SERVER['REQUEST_METHOD']==='POST'){
    if(!csrf_check()){
        flash('danger','Invalid CSRF token.');
    }else{
        $offering_id=(int)($_POST['offering_id']??0);
        $posted_date=$_POST['session_date']??'';
        $session_date=is_string($posted_date)?trim($posted_date):'';
        $date=DateTimeImmutable::createFromFormat('!Y-m-d',$session_date);
        $date_is_valid=$date && $date->format('Y-m-d')===$session_date;
        $owned=db_one('SELECT id FROM course_offerings WHERE id=? AND lecturer_id=?',[$offering_id,current_user()['id']]);
        $posted_statuses=$_POST['status']??[];
        $entries=[];
        $invalid=!$date_is_valid || !is_array($posted_statuses);

        if(!$owned){
            flash('danger','You do not own this offering.');
        }else{
            foreach(is_array($posted_statuses)?$posted_statuses:[] as $enrolment_key=>$status){
                $enrolment_id=(int)$enrolment_key;
                $student=db_one('SELECT student_id FROM enrolments WHERE id=? AND offering_id=? AND status="enrolled"',[$enrolment_id,$offering_id]);
                if(!$student || !in_array($status,['present','late','absent','excused'],true)){
                    $invalid=true;
                    break;
                }
                $entries[]=[
                    'enrolment_id'=>$enrolment_id,
                    'student_id'=>(int)$student['student_id'],
                    'status'=>$status,
                ];
            }

            if($invalid){
                flash('danger','Choose a valid date and attendance statuses for students in your assigned offering. No attendance was saved.');
            }elseif(!$entries){
                flash('warning','There are no enrolled students to record attendance for.');
            }else{
                db()->beginTransaction();
                $session=db_one('SELECT id FROM attendance_sessions WHERE offering_id=? AND session_date=?',[$offering_id,$session_date]);
                if(!$session){
                    db_run('INSERT INTO attendance_sessions (offering_id,session_date) VALUES (?,?)',[$offering_id,$session_date]);
                    $session_id=(int)db()->lastInsertId();
                }else{
                    $session_id=(int)$session['id'];
                }
                foreach($entries as $entry){
                    db_run('INSERT INTO attendance_records (session_id,enrolment_id,status) VALUES (?,?,?)
                        ON DUPLICATE KEY UPDATE status=VALUES(status)',
                        [$session_id,$entry['enrolment_id'],$entry['status']]);
                }
                db()->commit();
                foreach(array_unique(array_column($entries,'student_id')) as $student_id){
                    calculate_risk((int)$student_id,'attendance_saved');
                }
                audit_log(current_user()['id'],'attendance_saved','Saved attendance for offering '.$offering_id);
                flash('success','Attendance saved.');
            }
        }
    }
    redirect('/lecturer/attendance.php?offering_id='.$offering_id.'&session_date='.rawurlencode($session_date));
}

$offerings=db_all('SELECT co.id,c.code,c.name FROM course_offerings co JOIN courses c ON c.id=co.course_id WHERE co.lecturer_id=? ORDER BY c.code',[current_user()['id']]);
$offering_id=(int)($_GET['offering_id']??($offerings[0]['id']??0));
$offering_ids=array_map('intval',array_column($offerings,'id'));
if(!in_array($offering_id,$offering_ids,true)){
    $offering_id=(int)($offerings[0]['id']??0);
}
$requested_date=$_GET['session_date']??date('Y-m-d');
$date=is_string($requested_date)?trim($requested_date):date('Y-m-d');
$parsed_date=DateTimeImmutable::createFromFormat('!Y-m-d',$date);
if(!$parsed_date || $parsed_date->format('Y-m-d')!==$date){
    $date=date('Y-m-d');
}
$students=$offering_id
    ? db_all(
        'SELECT e.id,u.first_name,u.last_name,s.student_number,ar.status
         FROM enrolments e
         JOIN students s ON s.id=e.student_id
         JOIN users u ON u.id=s.user_id
         LEFT JOIN attendance_sessions ats ON ats.offering_id=e.offering_id AND ats.session_date=?
         LEFT JOIN attendance_records ar ON ar.session_id=ats.id AND ar.enrolment_id=e.id
         WHERE e.offering_id=? AND e.status="enrolled"
         ORDER BY u.last_name,u.first_name',
        [$date,$offering_id]
    )
    : [];

$page_title='Attendance';
include __DIR__.'/../includes/header.php';
include __DIR__.'/../includes/sidebar.php';
?>
<main class="main-shell"><header class="topbar"><div class="d-flex align-items-center gap-2"><button class="btn d-lg-none" onclick="toggleSidebar()"><i class="bi bi-list"></i></button><strong><?=e($page_title)?></strong></div><div class="user-chip"><div class="initials"><?=e($initials)?></div><strong><?=e($full_name)?></strong></div></header><div class="page-content">
<?php if(!empty($_SESSION['flash'])){$flash=$_SESSION['flash'];unset($_SESSION['flash']);?><div class="alert alert-<?=e($flash['type'])?>"><?=e($flash['message'])?></div><?php }?>
<?php if(!$offerings):?><div class="card p-4"><div class="empty-state">No course offerings have been assigned to you.</div></div><?php else:?>
<div class="card p-4 mb-4"><form method="get" class="row g-3"><div class="col-md-6"><label class="form-label">Offering</label><select class="form-select" name="offering_id"><?php foreach($offerings as $row):?><option value="<?=(int)$row['id']?>" <?=$offering_id===(int)$row['id']?'selected':''?>><?=e($row['code'].' - '.$row['name'])?></option><?php endforeach;?></select></div><div class="col-md-4"><label class="form-label">Date</label><input class="form-control" type="date" name="session_date" value="<?=e($date)?>"></div><div class="col-md-2 d-flex align-items-end"><button class="btn btn-maroon w-100">Load</button></div></form></div>
<div class="card p-4"><?php if(!$students):?><div class="empty-state">No enrolled students in this offering.</div><?php else:?><form method="post"><?=csrf_field()?><input type="hidden" name="offering_id" value="<?=(int)$offering_id?>"><input type="hidden" name="session_date" value="<?=e($date)?>"><div class="table-responsive"><table class="table"><thead><tr><th>Student</th><th>Status</th></tr></thead><tbody><?php foreach($students as $row):?><tr><td><?=e($row['student_number'].' - '.$row['first_name'].' '.$row['last_name'])?></td><td><select class="form-select" name="status[<?=(int)$row['id']?>]"><?php foreach(['present','late','absent','excused'] as $status):?><option value="<?=e($status)?>" <?=$row['status']===$status?'selected':''?>><?=e(ucfirst($status))?></option><?php endforeach;?></select></td></tr><?php endforeach;?></tbody></table></div><button class="btn btn-maroon">Save Attendance</button></form><?php endif;?></div>
<?php endif;?>
</div><?php include __DIR__.'/../includes/footer.php';?>
