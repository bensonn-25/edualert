<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/../includes/db.php';
require_once __DIR__.'/../includes/helpers.php';
require_once __DIR__.'/../includes/auth.php';
require_role('lecturer');

$offerings=db_all(
    'SELECT co.id,c.code,c.name
     FROM course_offerings co JOIN courses c ON c.id=co.course_id
     WHERE co.lecturer_id=? ORDER BY c.code',
    [(int)current_user()['id']]
);
$offering_ids=array_map('intval',array_column($offerings,'id'));
$offering_id=(int)($_GET['offering_id']??($offering_ids[0]??0));
if(!in_array($offering_id,$offering_ids,true))$offering_id=(int)($offering_ids[0]??0);
$selected_offering=null;
foreach($offerings as $offering){
    if((int)$offering['id']===$offering_id)$selected_offering=$offering;
}
$student_count=$offering_id?(int)db_one(
    'SELECT COUNT(*) AS total FROM enrolments WHERE offering_id=? AND status="enrolled"',
    [$offering_id]
)['total']:0;
$approved_results=$offering_id?db_all(
    'SELECT r.final_mark,r.grade
     FROM results r JOIN enrolments e ON e.id=r.enrolment_id
     WHERE e.offering_id=? AND e.status="enrolled" AND r.status="approved" AND r.final_mark IS NOT NULL',
    [$offering_id]
):[];
$approved_marks=array_map(static fn(array $result):float=>(float)$result['final_mark'],$approved_results);
$average=$approved_marks?array_sum($approved_marks)/count($approved_marks):null;
$highest=$approved_marks?max($approved_marks):null;
$lowest=$approved_marks?min($approved_marks):null;
$distribution=[];
foreach($approved_results as $result){
    $grade=(string)($result['grade']??'Unclassified');
    $distribution[$grade]=($distribution[$grade]??0)+1;
}
ksort($distribution);
$assessment_rows=$offering_id?db_all(
    'SELECT a.id,a.title,a.type,a.component_type,a.max_marks,a.due_at,
            COALESCE((SELECT ac.component_name FROM assessment_components ac
                      JOIN assessment_structures st ON st.id=ac.structure_id
                      WHERE st.offering_id=a.offering_id AND st.status="active"
                        AND ac.component_type=a.component_type
                      ORDER BY st.version_number DESC LIMIT 1),a.component_type) AS component_name,
            COUNT(am.id) AS published_mark_count,
            AVG(am.marks_obtained/NULLIF(a.max_marks,0)*100) AS average_percentage,
            MAX(am.marks_obtained/NULLIF(a.max_marks,0)*100) AS highest_percentage,
            MIN(am.marks_obtained/NULLIF(a.max_marks,0)*100) AS lowest_percentage
     FROM assessments a
     LEFT JOIN assessment_marks am
       ON am.assessment_id=a.id
       AND am.approval_status="published"
       AND am.status IN ("marked","confirmed_zero")
       AND am.marks_obtained IS NOT NULL
     WHERE a.offering_id=? AND a.publication_status IN ("published","closed")
     GROUP BY a.id,a.title,a.type,a.component_type,a.max_marks,a.due_at
     ORDER BY a.due_at IS NULL,a.due_at,a.title',
    [$offering_id]
):[];
$page_title='Course Performance';
include __DIR__.'/../includes/header.php';
include __DIR__.'/../includes/sidebar.php';
?>
<main class="main-shell">
    <header class="topbar"><div class="d-flex align-items-center gap-2"><button class="btn d-lg-none" onclick="toggleSidebar()"><i class="bi bi-list"></i></button><strong><?=e($page_title)?></strong></div><div class="user-chip"><div class="initials"><?=e($initials)?></div><strong><?=e($full_name)?></strong></div></header>
    <div class="page-content lecturer-dashboard">
        <div class="lecturer-dashboard-heading"><div><h1 class="h3 mb-1">Course Performance</h1><p class="text-muted mb-0">Review approved course results and published assessment performance without treating missing work as zero.</p></div><a class="btn btn-outline-secondary" href="<?=e(BASE_URL.'/lecturer/reports.php')?>">Reports and Printing</a></div>
        <?php if(!$offerings):?><div class="card"><div class="lecturer-empty"><i class="bi bi-journals"></i><span>No assigned course offerings.</span></div></div><?php else:?>
            <form method="get" class="card p-3 mb-4 row g-3">
                <div class="col-md-9"><label class="form-label" for="offeringSelect">Course offering</label><select class="form-select" id="offeringSelect" name="offering_id"><?php foreach($offerings as $offering):?><option value="<?=(int)$offering['id']?>" <?=$offering_id===(int)$offering['id']?'selected':''?>><?=e($offering['code'].' · '.$offering['name'])?></option><?php endforeach;?></select></div>
                <div class="col-md-3 d-flex align-items-end"><button class="btn btn-maroon w-100">Load course</button></div>
            </form>
            <div class="row g-3 mb-4">
                <?php foreach([
                    ['Confirmed enrolments',number_format($student_count),'bi-people'],
                    ['Approved results',number_format(count($approved_results)),'bi-check2-square'],
                    ['Class average',$average===null?'—':number_format($average,1).'%','bi-graph-up'],
                    ['Highest / lowest',$highest===null?'—':number_format($highest,1).' / '.number_format($lowest,1),'bi-bar-chart'],
                ] as [$label,$value,$icon]):?><div class="col-sm-6 col-xl-3"><div class="card lecturer-stat-card"><span class="lecturer-stat-icon"><i class="bi <?=e($icon)?>"></i></span><div><small><?=e($label)?></small><strong><?=$value?></strong></div></div></div><?php endforeach;?>
            </div>
            <div class="row g-3">
                <div class="col-xl-8">
                    <section class="card lecturer-panel h-100">
                        <div class="lecturer-panel-heading"><h2 class="h6 mb-0"><?=e($selected_offering['code'].' · Assessment performance')?></h2><a href="<?=e(BASE_URL.'/lecturer/missing_assessments.php?offering_id='.$offering_id)?>">Missing records <i class="bi bi-arrow-right"></i></a></div>
                        <?php if(!$assessment_rows):?><div class="lecturer-empty"><i class="bi bi-bar-chart"></i><span>No published assessments are available for this course.</span></div><?php else:?>
                            <div class="lecturer-panel-body">
                                <?php foreach($assessment_rows as $assessment):
                                    $average_percentage=$assessment['average_percentage']===null?null:(float)$assessment['average_percentage'];
                                    $bar_width=$average_percentage===null?0:max(0,min(100,$average_percentage));
                                ?>
                                    <div class="lecturer-performance-row">
                                        <div class="d-flex justify-content-between gap-3"><div><strong><?=e($assessment['title'])?></strong><small class="d-block text-muted"><?=e(ucfirst($assessment['type']))?> · <?=e($assessment['component_name'])?></small></div><span class="small text-muted"><?=$assessment['published_mark_count']?> / <?=number_format($student_count)?> published</span></div>
                                        <div class="progress mt-2" role="progressbar" aria-valuenow="<?=e($bar_width)?>" aria-valuemin="0" aria-valuemax="100"><div class="progress-bar" style="width:<?=number_format($bar_width,1,'.','')?>%"></div></div>
                                        <div class="d-flex justify-content-between mt-1 small text-muted"><span>Average <?=$average_percentage===null?'not available':number_format($average_percentage,1).'%';?></span><span><?=$assessment['highest_percentage']===null?'No published marks':'Range '.number_format((float)$assessment['lowest_percentage'],1).'–'.number_format((float)$assessment['highest_percentage'],1).'%'?></span></div>
                                    </div>
                                <?php endforeach;?>
                            </div>
                        <?php endif;?>
                    </section>
                </div>
                <div class="col-xl-4">
                    <section class="card lecturer-panel h-100">
                        <div class="lecturer-panel-heading"><h2 class="h6 mb-0">Approved Grade Distribution</h2></div>
                        <?php if(!$distribution):?><div class="lecturer-empty"><i class="bi bi-pie-chart"></i><span>Distribution appears after final results are approved.</span></div><?php else:?>
                            <div class="lecturer-panel-body"><?php foreach($distribution as $grade=>$count):$percent=count($approved_results)>0?$count/count($approved_results)*100:0;?><div class="lecturer-grade-row"><div class="d-flex justify-content-between"><strong><?=e($grade)?></strong><span><?=number_format($count)?> · <?=number_format($percent,1)?>%</span></div><div class="progress mt-2"><div class="progress-bar" style="width:<?=number_format($percent,2,'.','')?>%"></div></div></div><?php endforeach;?></div>
                        <?php endif;?>
                    </section>
                </div>
            </div>
            <div class="lecturer-notice mt-3"><i class="bi bi-shield-check"></i><span>Only published assessment marks and approved final results are included. Unresolved or unpublished records are not presented as low performance.</span></div>
        <?php endif;?>
    </div>
<?php include __DIR__.'/../includes/footer.php'; ?>
