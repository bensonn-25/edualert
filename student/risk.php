<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/../includes/db.php';
require_once __DIR__.'/../includes/helpers.php';
require_once __DIR__.'/../includes/auth.php';
require_once __DIR__.'/../includes/grading.php';
require_once __DIR__.'/../includes/risk.php';
require_role('student');
$student=current_student();
$assessment_id=latest_risk((int)$student['id']);
if(!$assessment_id){
    $assessment_id=['id'=>calculate_risk((int)$student['id'],'manual')];
}
$assessment=db_one('SELECT * FROM risk_assessments WHERE id=?',[(int)$assessment_id['id']]);
$factors=db_all('SELECT * FROM risk_factors WHERE assessment_id=? ORDER BY contribution DESC',[(int)$assessment_id['id']]);
$history=risk_history((int)$student['id']);
$levels=db_all('SELECT name,min_score,max_score FROM risk_levels ORDER BY sort_order');
$banner='linear-gradient(90deg,var(--maroon),var(--maroon-dark))';
$page_title='My Risk';
include __DIR__.'/../includes/header.php';include __DIR__.'/../includes/sidebar.php';
?>
<main class="main-shell"><header class="topbar"><div class="d-flex align-items-center gap-2"><button class="btn d-lg-none" onclick="toggleSidebar()"><i class="bi bi-list"></i></button><strong><?=e($page_title)?></strong></div><div class="user-chip"><div class="initials"><?=e($initials)?></div><strong><?=e($full_name)?></strong></div></header><div class="page-content">
<div class="risk-banner d-flex justify-content-between align-items-center mb-4" style="background:<?=e($banner)?>"><div><div class="small fw-bold">CALCULATED ACADEMIC RISK SCORE</div><div class="risk-score"><?=e(number_format((float)$assessment['risk_score'],2))?> <small>%</small></div><div class="small">Classification thresholds: <?php foreach($levels as $level):?><?=e($level['name'])?> <?=e((int)$level['min_score'])?>–<?=e((int)$level['max_score'])?> · <?php endforeach;?></div></div><span class="risk-pill"><?=e(strtoupper($assessment['risk_level']))?> RISK</span></div>
<div class="row g-3"><div class="col-lg-8"><div class="card p-4 mb-3"><h2 class="h5">Why this score</h2><div class="table-responsive"><table class="table"><thead><tr><th>Factor</th><th>Your value</th><th>Contribution</th></tr></thead><tbody><?php foreach($factors as $factor):?><tr><td><?=e(str_replace('_',' ',ucfirst($factor['factor_key'])))?><div class="small text-muted"><?=e($factor['message'])?></div></td><td><?=e($factor['raw_value']??'No data')?></td><td><strong><?=e(number_format((float)$factor['contribution'],1))?></strong><div class="progress" style="height:5px"><div class="progress-bar bg-danger" style="width:<?=min(100,(float)$factor['sub_score'])?>%"></div></div></td></tr><?php endforeach;?></tbody></table></div></div></div>
<div class="col-lg-4"><div class="card p-4 mb-3"><h2 class="h5">Where you are heading</h2><?php if($assessment['projected_score']===null):?><p class="text-muted">Not enough history to project yet.</p><?php else:?><div class="h2"><?=e(number_format((float)$assessment['projected_score'],2))?>%</div><span class="badge bg-secondary"><?=e($assessment['projected_level'])?></span><?php endif;?></div><div class="card p-4"><h2 class="h5">What you can do</h2><ul class="mb-0"><?php foreach(array_slice($factors,0,3) as $factor):?><li><?=e($factor['message'])?></li><?php endforeach;?></ul></div></div></div>
<div class="card p-4 mt-3"><h2 class="h5">Risk history</h2><canvas id="riskChart" height="120"></canvas></div>
</div><script src="https://cdn.jsdelivr.net/npm/chart.js"></script><script>const historyData=<?=json_encode(array_reverse($history))?>;new Chart(document.getElementById('riskChart'),{type:'line',data:{labels:historyData.map(r=>new Date(r.calculated_at).toLocaleDateString()),datasets:[{label:'Risk score',data:historyData.map(r=>r.risk_score),borderColor:'#5a0036',tension:.3,fill:false}]},options:{scales:{y:{min:0,max:100}}}});</script>
<?php include __DIR__.'/../includes/footer.php';?>
