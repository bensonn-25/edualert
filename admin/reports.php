<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/../includes/db.php';
require_once __DIR__.'/../includes/helpers.php';
require_once __DIR__.'/../includes/auth.php';
require_role('admin');

$programme_id=(int)($_GET['programme_id']??0);
$year=(int)($_GET['year']??0);
$risk_options=['Low','Moderate','High','Critical'];
$risk_filter=$_GET['risk_level']??'';
if(!in_array($risk_filter,array_merge($risk_options,['unassessed']),true)){
    $risk_filter='';
}
$requested_search=$_GET['q']??'';
$search=is_string($requested_search)?trim($requested_search):'';

$conditions=[];
$params=[];
if($programme_id>0){
    $conditions[]='s.programme_id=?';
    $params[]=$programme_id;
}
if($year>0){
    $conditions[]='s.current_year=?';
    $params[]=$year;
}
if($risk_filter==='unassessed'){
    $conditions[]='ra.id IS NULL';
}elseif($risk_filter!==''){
    $conditions[]='ra.risk_level=?';
    $params[]=$risk_filter;
}
if($search!==''){
    $conditions[]="(s.student_number LIKE ? OR CONCAT(u.first_name,' ',u.last_name) LIKE ?)";
    $params[]='%'.$search.'%';
    $params[]='%'.$search.'%';
}
$where=$conditions?' WHERE '.implode(' AND ',$conditions):'';
$rows=db_all(
    'SELECT s.id,s.student_number,s.current_year,s.gender,u.first_name,u.last_name,
            p.name AS programme_name,ra.risk_score,ra.risk_level
     FROM students s
     JOIN users u ON u.id=s.user_id
     JOIN programmes p ON p.id=s.programme_id
     LEFT JOIN risk_assessments ra ON ra.id=(
         SELECT MAX(id) FROM risk_assessments WHERE student_id=s.id
     )'.$where.'
     ORDER BY ra.risk_score IS NULL,ra.risk_score DESC,u.last_name,u.first_name',
    $params
);

if(($_GET['export']??'')==='csv'){
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="edualert-risk-report.csv"');
    $out=fopen('php://output','w');
    fputcsv($out,['Registration','Student','Programme','Year','Gender','Risk Level','Risk Score']);
    foreach($rows as $row){
        fputcsv($out,[
            $row['student_number'],
            $row['first_name'].' '.$row['last_name'],
            $row['programme_name'],
            $row['current_year'],
            $row['gender'],
            $row['risk_level']??'Not calculated',
            $row['risk_score'],
        ]);
    }
    fclose($out);
    exit;
}

$programmes=db_all('SELECT id,name FROM programmes ORDER BY name');
$years=db_all('SELECT DISTINCT current_year FROM students WHERE current_year IS NOT NULL ORDER BY current_year');
$risk_counts=array_fill_keys(array_merge($risk_options,['Not calculated']),0);
$group_counts=[];
$assessed_count=0;
$elevated_count=0;
foreach($rows as $row){
    $level=$row['risk_level']??'Not calculated';
    if(!array_key_exists($level,$risk_counts)){
        $risk_counts[$level]=0;
    }
    $risk_counts[$level]++;
    if($row['risk_level']!==null){
        $assessed_count++;
    }
    if(in_array($row['risk_level'],['High','Critical'],true)){
        $elevated_count++;
    }
    $group_key=serialize([
        (string)$row['programme_name'],
        (string)($row['gender']??'Not provided'),
        (string)$row['current_year'],
        (string)$level,
    ]);
    if(!isset($group_counts[$group_key])){
        $group_counts[$group_key]=[
            'programme_name'=>$row['programme_name'],
            'gender'=>$row['gender']??'Not provided',
            'current_year'=>$row['current_year'],
            'risk_level'=>$level,
            'count'=>0,
        ];
    }
    $group_counts[$group_key]['count']++;
}
$group_rows=array_values($group_counts);
usort($group_rows,static function($left,$right){
    return [$left['programme_name'],$left['current_year'],$left['gender'],$left['risk_level']]
        <=> [$right['programme_name'],$right['current_year'],$right['gender'],$right['risk_level']];
});
$report_total=count($rows);
$risk_colours=[
    'Low'=>'#8f426d',
    'Moderate'=>'#7a2458',
    'High'=>'#6b1647',
    'Critical'=>'#5a0036',
    'Not calculated'=>'#bfa6b5',
];
$chart_labels=array_keys($risk_counts);
$chart_values=array_values($risk_counts);
$chart_colours=array_map(static fn($label)=>$risk_colours[$label]??'#7a2458',$chart_labels);
$export_params=$_GET;
$export_params['export']='csv';
$export_url='?'.http_build_query($export_params);
$page_title='Reports';
include __DIR__.'/../includes/header.php';
include __DIR__.'/../includes/sidebar.php';
?>
<main class="main-shell">
    <header class="topbar">
        <div class="d-flex align-items-center gap-2"><button class="btn d-lg-none" onclick="toggleSidebar()"><i class="bi bi-list"></i></button><strong><?=e($page_title)?></strong></div>
        <div class="user-chip"><div class="initials"><?=e($initials)?></div><strong><?=e($full_name)?></strong></div>
    </header>
    <div class="page-content admin-reports-page">
        <div class="admin-reports-heading">
            <div>
                <span class="admin-reports-eyebrow">ADMINISTRATION / ANALYTICS</span>
                <h1 class="h3 mb-1">Reports</h1>
                <p class="text-muted mb-0">Review current student risk levels and compare the distribution across groups.</p>
            </div>
            <div class="admin-reports-actions">
                <a class="btn btn-outline-secondary" href="<?=e($export_url)?>"><i class="bi bi-download me-2"></i>Export CSV</a>
                <button class="btn btn-maroon" type="button" onclick="window.print()"><i class="bi bi-printer me-2"></i>Print report</button>
            </div>
        </div>

        <form class="card admin-report-filters" method="get">
            <div class="admin-report-search">
                <label class="form-label" for="reportSearch">Search students</label>
                <div class="input-group">
                    <span class="input-group-text"><i class="bi bi-search"></i></span>
                    <input class="form-control" id="reportSearch" type="search" name="q" value="<?=e($search)?>" placeholder="Name or student number">
                </div>
            </div>
            <div>
                <label class="form-label" for="programmeFilter">Programme</label>
                <select class="form-select" id="programmeFilter" name="programme_id">
                    <option value="0">All programmes</option>
                    <?php foreach($programmes as $programme): ?>
                        <option value="<?=(int)$programme['id']?>" <?=$programme_id===(int)$programme['id']?'selected':''?>><?=e($programme['name'])?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label class="form-label" for="yearFilter">Study year</label>
                <select class="form-select" id="yearFilter" name="year">
                    <option value="0">All years</option>
                    <?php foreach($years as $year_row): ?>
                        <option value="<?=(int)$year_row['current_year']?>" <?=$year===(int)$year_row['current_year']?'selected':''?>>Year <?=e($year_row['current_year'])?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label class="form-label" for="riskFilter">Risk level</label>
                <select class="form-select" id="riskFilter" name="risk_level">
                    <option value="">All levels</option>
                    <?php foreach($risk_options as $risk_option): ?>
                        <option value="<?=e($risk_option)?>" <?=$risk_filter===$risk_option?'selected':''?>><?=e($risk_option)?></option>
                    <?php endforeach; ?>
                    <option value="unassessed" <?=$risk_filter==='unassessed'?'selected':''?>>Not assessed</option>
                </select>
            </div>
            <div class="admin-report-filter-actions">
                <button class="btn btn-maroon" type="submit">Apply filters</button>
                <a class="btn btn-light" href="<?=e(BASE_URL.'/admin/reports.php')?>">Reset</a>
            </div>
        </form>

        <div class="row g-3 admin-report-summary">
            <div class="col-sm-6 col-xl-3"><article class="card admin-report-stat"><span class="admin-report-stat-icon"><i class="bi bi-people"></i></span><div><strong><?=number_format($report_total)?></strong><span>Students in report</span></div></article></div>
            <div class="col-sm-6 col-xl-3"><article class="card admin-report-stat"><span class="admin-report-stat-icon"><i class="bi bi-clipboard2-check"></i></span><div><strong><?=number_format($assessed_count)?></strong><span>Assessed</span></div></article></div>
            <div class="col-sm-6 col-xl-3"><article class="card admin-report-stat"><span class="admin-report-stat-icon"><i class="bi bi-graph-up-arrow"></i></span><div><strong><?=number_format($elevated_count)?></strong><span>High or critical</span></div></article></div>
            <div class="col-sm-6 col-xl-3"><article class="card admin-report-stat"><span class="admin-report-stat-icon"><i class="bi bi-hourglass-split"></i></span><div><strong><?=number_format($report_total-$assessed_count)?></strong><span>Not assessed</span></div></article></div>
        </div>

        <section class="card admin-report-panel mb-3" aria-labelledby="riskDistributionHeading">
            <div class="admin-report-panel-heading">
                <div>
                    <h2 class="h5 mb-1" id="riskDistributionHeading">Risk distribution</h2>
                    <p class="text-muted small mb-0">Latest assessment for each student in the current report.</p>
                </div>
                <span class="admin-report-total"><?=number_format($report_total)?> students</span>
            </div>
            <?php if($report_total>0): ?>
                <div class="admin-report-chart-wrap"><canvas id="reportRiskChart" role="img" aria-label="Bar chart showing student counts by risk level"></canvas></div>
            <?php else: ?>
                <div class="admin-report-empty"><i class="bi bi-bar-chart"></i><span>No students match the selected filters.</span></div>
            <?php endif; ?>
        </section>

        <section class="card admin-report-panel mb-3">
            <div class="admin-report-panel-heading">
                <div><h2 class="h5 mb-1">Student risk details</h2><p class="text-muted small mb-0">Sorted from highest risk score to lowest.</p></div>
                <span class="admin-report-total"><?=number_format($report_total)?> records</span>
            </div>
            <?php if($rows): ?>
                <div class="table-responsive">
                    <table class="table admin-report-table align-middle mb-0">
                        <thead><tr><th>Student</th><th>Programme</th><th>Year</th><th>Risk level</th><th>Risk score</th></tr></thead>
                        <tbody>
                            <?php foreach($rows as $row):
                                $risk_level=$row['risk_level']??'Not calculated';
                                $risk_class=strtolower(str_replace(' ','-',$risk_level));
                                $score=$row['risk_score']===null?null:(float)$row['risk_score'];
                            ?>
                                <tr>
                                    <td><div class="admin-report-student"><?=e($row['first_name'].' '.$row['last_name'])?></div><small class="text-muted"><?=e($row['student_number'])?></small></td>
                                    <td><?=e($row['programme_name'])?></td>
                                    <td>Year <?=e($row['current_year'])?></td>
                                    <td><span class="admin-risk-badge <?=e($risk_class)?>"><?=e($risk_level)?></span></td>
                                    <td><?php if($score===null): ?><span class="text-muted">—</span><?php else: ?><div class="admin-report-score"><span><?=number_format($score,1)?></span><div class="admin-report-score-track"><span style="width:<?=number_format(max(0,min(100,$score)),1,'.','')?>%"></span></div></div><?php endif; ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php else: ?>
                <div class="admin-report-empty"><i class="bi bi-search"></i><span>No students match the selected filters.</span></div>
            <?php endif; ?>
        </section>

        <section class="card admin-report-panel">
            <div class="admin-report-panel-heading">
                <div><h2 class="h5 mb-1">Distribution by group</h2><p class="text-muted small mb-0">Breakdown by programme, gender, study year, and risk level.</p></div>
                <span class="admin-report-total"><?=number_format(count($group_rows))?> groups</span>
            </div>
            <?php if($group_rows): ?>
                <div class="table-responsive">
                    <table class="table admin-report-table align-middle mb-0">
                        <thead><tr><th>Programme</th><th>Gender</th><th>Year</th><th>Risk level</th><th class="text-end">Students</th></tr></thead>
                        <tbody><?php foreach($group_rows as $row):
                            $risk_class=strtolower(str_replace(' ','-',(string)$row['risk_level']));
                        ?>
                            <tr><td><?=e($row['programme_name'])?></td><td><?=e($row['gender'])?></td><td>Year <?=e($row['current_year'])?></td><td><span class="admin-risk-badge <?=e($risk_class)?>"><?=e($row['risk_level'])?></span></td><td class="text-end fw-semibold"><?=number_format((int)$row['count'])?></td></tr>
                        <?php endforeach; ?></tbody>
                    </table>
                </div>
                <p class="admin-report-note mb-0"><i class="bi bi-info-circle me-1"></i>Review notable differences between groups with the relevant academic officers.</p>
            <?php else: ?>
                <div class="admin-report-empty"><i class="bi bi-diagram-3"></i><span>No group data is available for this report.</span></div>
            <?php endif; ?>
        </section>
    </div>
<?php if($report_total>0): ?>
<script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
<script>
    const reportRiskLabels=<?=json_encode($chart_labels,JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_AMP|JSON_HEX_QUOT)?>;
    const reportRiskValues=<?=json_encode($chart_values,JSON_NUMERIC_CHECK|JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_AMP|JSON_HEX_QUOT)?>;
    const reportRiskColours=<?=json_encode($chart_colours,JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_AMP|JSON_HEX_QUOT)?>;
    new Chart(document.getElementById('reportRiskChart'),{
        type:'bar',
        data:{
            labels:reportRiskLabels,
            datasets:[{
                data:reportRiskValues,
                backgroundColor:reportRiskColours,
                borderRadius:6,
                borderSkipped:false,
                maxBarThickness:24
            }]
        },
        options:{
            indexAxis:'y',
            maintainAspectRatio:false,
            responsive:true,
            plugins:{
                legend:{display:false},
                tooltip:{callbacks:{label:context=>` ${Number(context.raw).toLocaleString()} students`}}
            },
            scales:{
                x:{beginAtZero:true,ticks:{precision:0},grid:{color:'#f1eef0'},border:{display:false}},
                y:{grid:{display:false},border:{display:false}}
            }
        }
    });
</script>
<?php endif; ?>
<?php include __DIR__.'/../includes/footer.php'; ?>
