<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/../includes/db.php';
require_once __DIR__.'/../includes/helpers.php';
require_once __DIR__.'/../includes/auth.php';
require_role('lecturer');

$offerings=db_all(
    'SELECT co.id,c.code,c.name,se.academic_year,se.name AS semester_name
     FROM course_offerings co
     JOIN courses c ON c.id=co.course_id
     JOIN semesters se ON se.id=co.semester_id
     WHERE co.lecturer_id=?
     ORDER BY se.start_date DESC,c.code',
    [(int)current_user()['id']]
);
$offering_ids=array_map('intval',array_column($offerings,'id'));
$offering_id=(int)($_GET['offering_id']??($offering_ids[0]??0));
if(!in_array($offering_id,$offering_ids,true)){
    $offering_id=(int)($offering_ids[0]??0);
}
$search=trim((string)($_GET['q']??''));
$status=$_GET['status']??'enrolled';
if(!in_array($status,['enrolled','withdrawn','all'],true)){
    $status='enrolled';
}
$selected_offering=null;
foreach($offerings as $offering){
    if((int)$offering['id']===$offering_id){
        $selected_offering=$offering;
        break;
    }
}
$where_status=$status==='all'?'':' AND e.status=?';
$parameters=[$offering_id];
if($status!=='all')$parameters[]=$status;
$search_sql='';
if($search!==''){
    $search_sql=' AND (s.student_number LIKE ? OR s.registration_number LIKE ? OR u.first_name LIKE ? OR u.last_name LIKE ? OR p.name LIKE ?)';
    $like='%'.$search.'%';
    array_push($parameters,$like,$like,$like,$like,$like);
}
$students=$offering_id?db_all(
    'SELECT e.id AS enrolment_id,e.status AS enrolment_status,e.enrolment_date,
            s.id AS student_id,s.student_number,s.registration_number,s.current_year,
            s.study_status,p.name AS programme_name,u.first_name,u.middle_name,u.last_name,
            r.final_mark,r.grade,r.status AS result_status
     FROM enrolments e
     JOIN students s ON s.id=e.student_id
     JOIN users u ON u.id=s.user_id
     JOIN programmes p ON p.id=s.programme_id
     LEFT JOIN results r ON r.enrolment_id=e.id
     WHERE e.offering_id=?'.$where_status.$search_sql.'
     ORDER BY u.last_name,u.first_name',
    $parameters
):[];
$confirmed_count=(int)db_one(
    'SELECT COUNT(*) AS total FROM enrolments WHERE offering_id=? AND status="enrolled"',
    [$offering_id]
)['total'];
$page_title='Course Students';
include __DIR__.'/../includes/header.php';
include __DIR__.'/../includes/sidebar.php';
?>
<main class="main-shell">
    <header class="topbar"><div class="d-flex align-items-center gap-2"><button class="btn d-lg-none" onclick="toggleSidebar()"><i class="bi bi-list"></i></button><strong><?=e($page_title)?></strong></div><div class="user-chip"><div class="initials"><?=e($initials)?></div><strong><?=e($full_name)?></strong></div></header>
    <div class="page-content lecturer-dashboard">
        <div class="lecturer-dashboard-heading"><div><h1 class="h3 mb-1">Course Students</h1><p class="text-muted mb-0">View official enrolments for course offerings assigned to you.</p></div>
            <?php if($selected_offering):?><span class="lecturer-status-pill published"><?=number_format($confirmed_count)?> confirmed students</span><?php endif;?>
        </div>
        <?php if(!$offerings):?>
            <section class="card"><div class="lecturer-empty"><i class="bi bi-people"></i><span>No course offerings have been assigned to your account.</span></div></section>
        <?php else:?>
            <form method="get" class="card p-3 mb-3 row g-3">
                <div class="col-lg-5"><label class="form-label" for="offeringSelect">Course offering</label><select class="form-select" id="offeringSelect" name="offering_id"><?php foreach($offerings as $offering):?><option value="<?=(int)$offering['id']?>" <?=$offering_id===(int)$offering['id']?'selected':''?>><?=e($offering['code'].' · '.$offering['name'].' · '.$offering['academic_year'].' '.$offering['semester_name'])?></option><?php endforeach;?></select></div>
                <div class="col-lg-3"><label class="form-label" for="enrolmentStatus">Enrolment status</label><select class="form-select" id="enrolmentStatus" name="status"><option value="enrolled" <?=$status==='enrolled'?'selected':''?>>Confirmed enrolments</option><option value="withdrawn" <?=$status==='withdrawn'?'selected':''?>>Withdrawn</option><option value="all" <?=$status==='all'?'selected':''?>>All records</option></select></div>
                <div class="col-lg-3"><label class="form-label" for="studentSearch">Search students</label><input class="form-control" id="studentSearch" name="q" value="<?=e($search)?>" placeholder="Name, student number, programme"></div>
                <div class="col-lg-1 d-flex align-items-end"><button class="btn btn-maroon w-100">Go</button></div>
            </form>
            <section class="card lecturer-panel">
                <div class="lecturer-panel-heading"><h2 class="h6 mb-0"><?=e($selected_offering['code'].' · '.$selected_offering['name'])?></h2><a href="<?=e(BASE_URL.'/lecturer/offerings.php')?>">My courses <i class="bi bi-arrow-right"></i></a></div>
                <?php if(!$students):?><div class="lecturer-empty"><i class="bi bi-person-x"></i><span>No student records match the selected course and filters.</span></div><?php else:?>
                    <div class="table-responsive p-3"><table class="table lecturer-dashboard-table align-middle mb-0">
                        <thead><tr><th>Student number</th><th>Student</th><th>Programme</th><th>Year</th><th>Enrolment</th><th>Academic status</th><th>Approved result</th></tr></thead>
                        <tbody><?php foreach($students as $student):?><tr>
                            <td><?=e($student['student_number'])?></td>
                            <td><strong><?=e(trim($student['first_name'].' '.$student['middle_name'].' '.$student['last_name']))?></strong><small class="d-block text-muted"><?=e($student['registration_number'])?></small></td>
                            <td><?=e($student['programme_name'])?></td>
                            <td><?=e($student['current_year']?'Year '.$student['current_year']:'—')?></td>
                            <td><span class="lecturer-status-pill <?=$student['enrolment_status']==='enrolled'?'published':'not_submitted'?>"><?=e(ucfirst($student['enrolment_status']))?></span></td>
                            <td><?=e(ucfirst($student['study_status']))?></td>
                            <td><?=$student['result_status']==='approved'&&$student['final_mark']!==null?e(number_format((float)$student['final_mark'],2).' · '.$student['grade']):'—'?></td>
                        </tr><?php endforeach;?></tbody>
                    </table></div>
                    <p class="px-3 pb-2 mb-0 small text-muted">Lecturers can view, but cannot create or remove official enrolment records.</p>
                <?php endif;?>
            </section>
        <?php endif;?>
    </div>
<?php include __DIR__.'/../includes/footer.php'; ?>
