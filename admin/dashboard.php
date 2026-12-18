<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/auth.php';
require_role('admin');
$page_title = 'Admin Dashboard';
$student_count = (int) db_one('SELECT COUNT(*) AS count FROM users WHERE role="student"')['count'];
$staff_count=(int)db_one('SELECT COUNT(*) AS count FROM users WHERE role IN ("lecturer","advisor")')['count'];
$alert_count=(int)db_one('SELECT COUNT(*) AS count FROM alerts WHERE status="open"')['count'];
$level_rows=db_all('SELECT ra.risk_level,COUNT(*) AS count
    FROM risk_assessments ra
    JOIN (SELECT student_id,MAX(id) id FROM risk_assessments GROUP BY student_id) latest ON latest.id=ra.id
    GROUP BY ra.risk_level
    ORDER BY FIELD(ra.risk_level,"Low","Moderate","High","Critical"),ra.risk_level');
$risk_total=array_sum(array_map('intval',array_column($level_rows,'count')));
$risk_colours=[
    'Low'=>'#8f426d',
    'Moderate'=>'#7a2458',
    'High'=>'#6b1647',
    'Critical'=>'#5a0036',
];
include __DIR__ . '/../includes/header.php';
include __DIR__ . '/../includes/sidebar.php';
?>
<main class="main-shell">
    <header class="topbar"><div class="d-flex align-items-center gap-2"><button class="btn d-lg-none" onclick="toggleSidebar()"><i class="bi bi-list"></i></button><strong><?= e($page_title) ?></strong></div><div class="user-chip"><div class="initials"><?= e($initials) ?></div><strong><?= e($full_name) ?></strong></div></header>
    <div class="page-content">
        <h1 class="h4 mb-4">Welcome back, <?= e($full_name) ?></h1>
        <div class="row g-3 mb-4"><div class="col-sm-6 col-xl-3"><div class="card stat-card"><div class="stat-icon purple"><i class="bi bi-person"></i></div><div><h2 class="h3 mb-0"><?= $student_count ?></h2><small>Students</small></div></div></div><div class="col-sm-6 col-xl-3"><div class="card stat-card"><div class="stat-icon blue"><i class="bi bi-person-badge"></i></div><div><h2 class="h3 mb-0"><?= $staff_count ?></h2><small>Staff</small></div></div></div><div class="col-sm-6 col-xl-3"><div class="card stat-card"><div class="stat-icon yellow"><i class="bi bi-bell"></i></div><div><h2 class="h3 mb-0"><?= $alert_count ?></h2><small>Open Alerts</small></div></div></div><div class="col-sm-6 col-xl-3"><div class="card stat-card"><div class="stat-icon green"><i class="bi bi-upload"></i></div><div><h2 class="h3 mb-0">0</h2><small>Imports Today</small></div></div></div></div>
        <section class="card p-3 p-lg-4 admin-risk-chart-card" aria-labelledby="adminRiskHeading">
            <div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-3">
                <div>
                    <h2 class="h5 mb-1" id="adminRiskHeading">Risk Level Distribution</h2>
                    <p class="text-muted small mb-0">Based on each student's latest risk assessment.</p>
                </div>
                <span class="admin-risk-period"><i class="bi bi-arrow-repeat me-1"></i>Latest assessments</span>
            </div>
            <?php if($risk_total>0): ?>
                <div class="row align-items-center g-4">
                    <div class="col-12 col-md-5 col-lg-4">
                        <div class="admin-risk-chart-wrap">
                            <canvas id="adminRiskChart" role="img" aria-label="Doughnut chart showing the latest student risk assessment distribution"></canvas>
                        </div>
                    </div>
                    <div class="col-12 col-md-7 col-lg-8">
                        <div class="admin-risk-legend">
                            <?php foreach($level_rows as $row):
                                $risk_level=(string)$row['risk_level'];
                                $risk_count=(int)$row['count'];
                                $risk_percent=$risk_total>0?($risk_count/$risk_total)*100:0;
                                $risk_colour=$risk_colours[$risk_level]??'#7a2458';
                            ?>
                                <div class="admin-risk-legend-item">
                                    <div class="d-flex justify-content-between align-items-center gap-3">
                                        <span class="admin-risk-label"><span class="admin-risk-dot" style="--risk-colour:<?=e($risk_colour)?>"></span><?=e($risk_level)?></span>
                                        <strong><?=number_format($risk_count)?></strong>
                                    </div>
                                    <div class="admin-risk-track" role="progressbar" aria-label="<?=e($risk_level)?> students" aria-valuenow="<?=number_format($risk_percent,1,'.','')?>" aria-valuemin="0" aria-valuemax="100">
                                        <span style="width:<?=number_format($risk_percent,2,'.','')?>%;--risk-colour:<?=e($risk_colour)?>"></span>
                                    </div>
                                    <small class="text-muted"><?=number_format($risk_percent,1)?>% of assessed students</small>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                </div>
            <?php else: ?>
                <div class="admin-risk-empty"><i class="bi bi-pie-chart"></i><span>No risk assessments are available yet.</span></div>
            <?php endif; ?>
        </section>
        <?php if($risk_total>0): ?>
            <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
            <script>
                const levelData=<?=json_encode($level_rows,JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_AMP|JSON_HEX_QUOT)?>;
                const riskColours=<?=json_encode(array_map(fn($row)=>$risk_colours[$row['risk_level']]??'#7a2458',$level_rows),JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_AMP|JSON_HEX_QUOT)?>;
                const totalAssessed=levelData.reduce((total,row)=>total+Number(row.count),0);
                const centerTotal={
                    id:'centerTotal',
                    afterDraw(chart){
                        const {ctx,chartArea}=chart;
                        if(!chartArea)return;
                        const centerX=(chartArea.left+chartArea.right)/2;
                        const centerY=(chartArea.top+chartArea.bottom)/2;
                        ctx.save();
                        ctx.textAlign='center';
                        ctx.fillStyle='#6b7280';
                        ctx.font='600 10px Inter, sans-serif';
                        ctx.fillText('ASSESSED',centerX,centerY-8);
                        ctx.fillStyle='#1f2937';
                        ctx.font='700 25px Montserrat, sans-serif';
                        ctx.fillText(totalAssessed.toLocaleString(),centerX,centerY+20);
                        ctx.restore();
                    }
                };
                new Chart(document.getElementById('adminRiskChart'),{
                    type:'doughnut',
                    data:{
                        labels:levelData.map(row=>row.risk_level),
                        datasets:[{
                            data:levelData.map(row=>Number(row.count)),
                            backgroundColor:riskColours,
                            borderColor:'#ffffff',
                            borderWidth:3,
                            hoverOffset:5
                        }]
                    },
                    options:{
                        responsive:true,
                        maintainAspectRatio:false,
                        cutout:'76%',
                        plugins:{
                            legend:{display:false},
                            tooltip:{
                                padding:10,
                                callbacks:{
                                    label(context){
                                        const count=Number(context.raw);
                                        const percentage=totalAssessed?((count/totalAssessed)*100).toFixed(1):'0.0';
                                        return ` ${context.label}: ${count.toLocaleString()} students (${percentage}%)`;
                                    }
                                }
                            }
                        },
                        animation:{duration:650}
                    },
                    plugins:[centerTotal]
                });
            </script>
        <?php endif; ?>
    </div>
<?php include __DIR__ . '/../includes/footer.php'; ?>
