<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/../includes/db.php';
require_once __DIR__.'/../includes/helpers.php';
require_once __DIR__.'/../includes/auth.php';
require_role('lecturer');

$lecturer_id=(int)current_user()['id'];
$offering_options=db_all(
    'SELECT co.id,c.code,c.name
     FROM course_offerings co JOIN courses c ON c.id=co.course_id
     WHERE co.lecturer_id=? ORDER BY c.code',
    [$lecturer_id]
);
$semester_options=db_all(
    'SELECT DISTINCT se.id,se.academic_year,se.name AS semester_name,se.start_date
     FROM course_offerings co JOIN semesters se ON se.id=co.semester_id
     WHERE co.lecturer_id=? ORDER BY se.start_date DESC',
    [$lecturer_id]
);
$offering_id=(int)($_GET['offering_id']??0);
$semester_id=(int)($_GET['semester_id']??0);
$allowed_offering_ids=array_map('intval',array_column($offering_options,'id'));
$allowed_semester_ids=array_map('intval',array_column($semester_options,'id'));
if($offering_id>0&&!in_array($offering_id,$allowed_offering_ids,true))$offering_id=0;
if($semester_id>0&&!in_array($semester_id,$allowed_semester_ids,true))$semester_id=0;
$where=' WHERE co.lecturer_id=?';
$report_params=[$lecturer_id];
if($offering_id>0){
    $where.=' AND co.id=?';
    $report_params[]=$offering_id;
}
if($semester_id>0){
    $where.=' AND se.id=?';
    $report_params[]=$semester_id;
}
$reports=db_all(
    'SELECT co.id,c.code,c.name AS course_name,se.academic_year,se.name AS semester_name,
            (SELECT COUNT(*) FROM enrolments e
             WHERE e.offering_id=co.id AND e.status="enrolled") AS enrolled_count,
            (SELECT COUNT(*) FROM assessments a
             WHERE a.offering_id=co.id AND a.publication_status IN ("published","closed")) AS assessment_count,
            (SELECT COUNT(*) FROM assessment_mark_sheets ms
             JOIN assessments a ON a.id=ms.assessment_id
             WHERE a.offering_id=co.id AND ms.status="submitted"
               AND ms.version_number=(SELECT MAX(latest.version_number)
                    FROM assessment_mark_sheets latest WHERE latest.assessment_id=ms.assessment_id)) AS awaiting_approval_count,
            (SELECT COUNT(*) FROM assessment_marks am
             JOIN assessments a ON a.id=am.assessment_id
             WHERE a.offering_id=co.id AND am.approval_status="published") AS published_mark_count,
            (SELECT COUNT(*) FROM results r
             JOIN enrolments e ON e.id=r.enrolment_id
             WHERE e.offering_id=co.id AND r.status="approved") AS approved_result_count,
            (SELECT AVG(r.final_mark) FROM results r
             JOIN enrolments e ON e.id=r.enrolment_id
             WHERE e.offering_id=co.id AND r.status="approved") AS average_final_mark
     FROM course_offerings co
     JOIN courses c ON c.id=co.course_id
     JOIN semesters se ON se.id=co.semester_id
     '.$where.'
     ORDER BY se.start_date DESC,c.code',
    $report_params
);
$totals=[
    'courses'=>count($reports),
    'students'=>(int)db_one(
        'SELECT COUNT(DISTINCT e.student_id) AS total
         FROM enrolments e
         JOIN course_offerings co ON co.id=e.offering_id
         JOIN semesters se ON se.id=co.semester_id
         '.$where.' AND e.status="enrolled"',
        $report_params
    )['total'],
    'assessments'=>0,
    'awaiting_approval'=>0,
    'approved_results'=>0,
    'weighted_mark_sum'=>0.0,
];
foreach($reports as $row){
    $totals['assessments']+=(int)$row['assessment_count'];
    $totals['awaiting_approval']+=(int)$row['awaiting_approval_count'];
    $totals['approved_results']+=(int)$row['approved_result_count'];
    if($row['average_final_mark']!==null){
        $totals['weighted_mark_sum']+=(float)$row['average_final_mark']*(int)$row['approved_result_count'];
    }
}
$overall_average=$totals['approved_results']>0
    ?$totals['weighted_mark_sum']/$totals['approved_results']
    :null;
if(($_GET['format']??'')==='csv'){
    $csv_safe=static function($value): string {
        $text=(string)$value;
        return preg_match('/^[=+\-@]/',$text)?"'".$text:$text;
    };
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="edualert-lecturer-report.csv"');
    $output=fopen('php://output','w');
    fwrite($output,"\xEF\xBB\xBF");
    fputcsv($output,['Course code','Course name','Academic year','Semester','Enrolled','Assessments','Published marks','Awaiting approval','Approved results','Average final mark']);
    foreach($reports as $row){
        fputcsv($output,[
            $csv_safe($row['code']),
            $csv_safe($row['course_name']),
            $csv_safe($row['academic_year']),
            $csv_safe($row['semester_name']),
            (int)$row['enrolled_count'],
            (int)$row['assessment_count'],
            (int)$row['published_mark_count'],
            (int)$row['awaiting_approval_count'],
            (int)$row['approved_result_count'],
            $row['average_final_mark']===null?'':number_format((float)$row['average_final_mark'],2,'.',''),
        ]);
    }
    fclose($output);
    exit;
}
$page_title='Lecturer Reports';
include __DIR__.'/../includes/header.php';
include __DIR__.'/../includes/sidebar.php';
?>
<main class="main-shell">
    <header class="topbar"><div class="d-flex align-items-center gap-2"><button class="btn d-lg-none" onclick="toggleSidebar()"><i class="bi bi-list"></i></button><strong><?=e($page_title)?></strong></div><div class="user-chip"><div class="initials"><?=e($initials)?></div><strong><?=e($full_name)?></strong></div></header>
    <div class="page-content lecturer-dashboard">
        <div class="lecturer-dashboard-heading"><div><h1 class="h3 mb-1">Reports and Printing</h1><p class="text-muted mb-0">Generate course summaries from published marks and approved results for your assigned courses.</p></div><div class="lecturer-report-actions d-flex flex-wrap gap-2"><a class="btn btn-outline-secondary" href="<?=e(BASE_URL.'/lecturer/reports.php?'.http_build_query(['offering_id'=>$offering_id,'semester_id'=>$semester_id,'format'=>'csv']))?>"><i class="bi bi-file-earmark-spreadsheet me-1"></i>Export CSV for Excel</a><button type="button" class="btn btn-maroon" onclick="window.print()"><i class="bi bi-printer me-1"></i>Print / Save PDF</button></div></div>
        <form method="get" class="card p-3 mb-4 row g-3 lecturer-report-filters">
            <div class="col-md-5"><label class="form-label" for="reportOffering">Course</label><select class="form-select" id="reportOffering" name="offering_id"><option value="0">All assigned courses</option><?php foreach($offering_options as $option):?><option value="<?=(int)$option['id']?>" <?=$offering_id===(int)$option['id']?'selected':''?>><?=e($option['code'].' · '.$option['name'])?></option><?php endforeach;?></select></div>
            <div class="col-md-5"><label class="form-label" for="reportSemester">Academic period</label><select class="form-select" id="reportSemester" name="semester_id"><option value="0">All assigned periods</option><?php foreach($semester_options as $option):?><option value="<?=(int)$option['id']?>" <?=$semester_id===(int)$option['id']?'selected':''?>><?=e($option['academic_year'].' · '.$option['semester_name'])?></option><?php endforeach;?></select></div>
            <div class="col-md-2 d-flex align-items-end"><button class="btn btn-outline-secondary w-100">Generate</button></div>
        </form>
        <div class="row g-3 mb-4">
            <?php foreach([
                ['Courses',number_format($totals['courses']),'bi-journals'],
                ['Enrolled students',number_format($totals['students']),'bi-people'],
                ['Published assessments',number_format($totals['assessments']),'bi-clipboard-check'],
                ['Approved average',$overall_average===null?'—':number_format($overall_average,1).'%','bi-graph-up'],
            ] as [$label,$value,$icon]): ?>
                <div class="col-sm-6 col-xl-3"><div class="card lecturer-stat-card"><span class="lecturer-stat-icon"><i class="bi <?=e($icon)?>"></i></span><div><small><?=e($label)?></small><strong><?=$value?></strong></div></div></div>
            <?php endforeach; ?>
        </div>
        <section class="card lecturer-panel lecturer-print-report">
            <div class="lecturer-panel-heading"><h2 class="h6 mb-0">Course Performance and Assessment Activity</h2><a href="<?=e(BASE_URL.'/lecturer/assessment_status.php')?>">Assessment status <i class="bi bi-arrow-right"></i></a></div>
            <?php if(!$reports): ?><div class="lecturer-empty"><i class="bi bi-bar-chart"></i><span>No course offerings are assigned to your account yet.</span></div><?php else: ?>
                <div class="table-responsive p-3"><table class="table lecturer-dashboard-table align-middle mb-0">
                    <thead><tr><th>Course / Semester</th><th>Enrolled</th><th>Assessments</th><th>Published marks</th><th>Awaiting approval</th><th>Approved results</th><th>Average mark</th></tr></thead>
                    <tbody><?php foreach($reports as $row): ?>
                        <tr>
                            <td><strong><?=e($row['code'].' · '.$row['course_name'])?></strong><small class="d-block text-muted"><?=e($row['academic_year'].' · '.$row['semester_name'])?></small></td>
                            <td><?=number_format((int)$row['enrolled_count'])?></td>
                            <td><?=number_format((int)$row['assessment_count'])?></td>
                            <td><?=number_format((int)$row['published_mark_count'])?></td>
                            <td><span class="lecturer-status-pill <?=$row['awaiting_approval_count']?'submitted':'published'?>"><?=number_format((int)$row['awaiting_approval_count'])?></span></td>
                            <td><?=number_format((int)$row['approved_result_count'])?></td>
                            <td><?=$row['average_final_mark']===null?'—':number_format((float)$row['average_final_mark'],1).'%'?></td>
                        </tr>
                    <?php endforeach; ?></tbody>
                </table></div>
            <?php endif; ?>
        </section>
        <div class="lecturer-notice mt-3"><i class="bi bi-shield-check"></i><span>Reports count only published assessment marks and approved final results. Draft or unresolved marks are excluded from student-facing performance figures.</span></div>
    </div>
<?php include __DIR__.'/../includes/footer.php'; ?>
