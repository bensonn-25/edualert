<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/../includes/db.php';
require_once __DIR__.'/../includes/helpers.php';
require_once __DIR__.'/../includes/auth.php';
require_role('lecturer');

$lecturer_id=(int)current_user()['id'];
$semesters=db_all(
    'SELECT DISTINCT se.id,se.academic_year,se.name AS semester_name,se.start_date
     FROM course_offerings co
     JOIN semesters se ON se.id=co.semester_id
     WHERE co.lecturer_id=?
     ORDER BY se.start_date DESC',
    [$lecturer_id]
);
$search=trim((string)($_GET['q']??''));
$semester_id=(int)($_GET['semester_id']??0);
$sql='SELECT co.id,co.status,c.code,c.name,se.id AS semester_id,se.academic_year,se.name AS semester_name,
             (SELECT COUNT(*) FROM enrolments e WHERE e.offering_id=co.id AND e.status="enrolled") AS student_count,
             (SELECT COUNT(*) FROM assessments a WHERE a.offering_id=co.id AND a.publication_status IN ("published","closed")) AS assessment_count
      FROM course_offerings co
      JOIN courses c ON c.id=co.course_id
      JOIN semesters se ON se.id=co.semester_id
      WHERE co.lecturer_id=?';
$params=[$lecturer_id];
if($semester_id>0){
    $sql.=' AND se.id=?';
    $params[]=$semester_id;
}
if($search!==''){
    $sql.=' AND (c.code LIKE ? OR c.name LIKE ? OR se.academic_year LIKE ? OR se.name LIKE ?)';
    $like='%'.$search.'%';
    array_push($params,$like,$like,$like,$like);
}
$sql.=' ORDER BY se.start_date DESC,c.code';
$rows=db_all($sql,$params);
$page_title='My Courses';
include __DIR__.'/../includes/header.php';
include __DIR__.'/../includes/sidebar.php';
?>
<main class="main-shell">
    <header class="topbar"><div class="d-flex align-items-center gap-2"><button class="btn d-lg-none" onclick="toggleSidebar()"><i class="bi bi-list"></i></button><strong><?=e($page_title)?></strong></div><div class="user-chip"><div class="initials"><?=e($initials)?></div><strong><?=e($full_name)?></strong></div></header>
    <div class="page-content lecturer-dashboard">
        <div class="lecturer-dashboard-heading"><div><h1 class="h3 mb-1">My Courses</h1><p class="text-muted mb-0">Manage course offerings assigned to your lecturer account.</p></div><span class="lecturer-status-pill published"><?=number_format(count($rows))?> offerings</span></div>
        <form method="get" class="card p-3 mb-4 row g-3">
            <div class="col-md-6"><label class="form-label" for="courseSearch">Search courses</label><input class="form-control" id="courseSearch" name="q" value="<?=e($search)?>" placeholder="Course code, name, or academic period"></div>
            <div class="col-md-4"><label class="form-label" for="semesterFilter">Academic period</label><select class="form-select" id="semesterFilter" name="semester_id"><option value="0">All assigned periods</option><?php foreach($semesters as $semester):?><option value="<?=(int)$semester['id']?>" <?=$semester_id===(int)$semester['id']?'selected':''?>><?=e($semester['academic_year'].' · '.$semester['semester_name'])?></option><?php endforeach;?></select></div>
            <div class="col-md-2 d-flex align-items-end"><button class="btn btn-maroon w-100">Filter</button></div>
        </form>
        <?php if(!$rows):?>
            <section class="card"><div class="lecturer-empty"><i class="bi bi-journal-x"></i><span><?=$semesters?'No assigned courses match your filters.':'No course offerings have been assigned to your account yet.'?></span></div></section>
        <?php else:?>
            <div class="row g-3">
                <?php foreach($rows as $row):?>
                    <div class="col-xl-6">
                        <article class="card lecturer-course-card h-100">
                            <div class="d-flex align-items-start justify-content-between gap-3">
                                <div><span class="lecturer-course-code"><?=e($row['code'])?></span><h2 class="h5 mt-2 mb-1"><?=e($row['name'])?></h2><p class="text-muted small mb-0"><?=e($row['academic_year'].' · '.$row['semester_name'])?></p></div>
                                <span class="lecturer-status-pill <?=$row['status']==='active'?'published':'not_submitted'?>"><?=e(ucfirst($row['status']))?></span>
                            </div>
                            <div class="lecturer-course-metrics"><span><strong><?=number_format((int)$row['student_count'])?></strong> confirmed students</span><span><strong><?=number_format((int)$row['assessment_count'])?></strong> published assessments</span></div>
                            <div class="d-flex flex-wrap gap-2 mt-3">
                                <a class="btn btn-sm btn-maroon" href="<?=e(BASE_URL.'/lecturer/course.php?offering_id='.(int)$row['id'])?>">Course workspace</a>
                                <a class="btn btn-sm btn-maroon" href="<?=e(BASE_URL.'/lecturer/course_students.php?offering_id='.(int)$row['id'])?>">View students</a>
                                <a class="btn btn-sm btn-outline-secondary" href="<?=e(BASE_URL.'/lecturer/assessment_structure.php?offering_id='.(int)$row['id'])?>">Assessment structure</a>
                                <a class="btn btn-sm btn-outline-secondary" href="<?=e(BASE_URL.'/lecturer/assignments.php')?>">Assignments</a>
                                <a class="btn btn-sm btn-outline-secondary" href="<?=e(BASE_URL.'/lecturer/attendance.php?offering_id='.(int)$row['id'])?>">Attendance</a>
                            </div>
                        </article>
                    </div>
                <?php endforeach;?>
            </div>
        <?php endif;?>
    </div>
<?php include __DIR__.'/../includes/footer.php'; ?>
