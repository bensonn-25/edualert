<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/../includes/db.php';
require_once __DIR__.'/../includes/helpers.php';
require_once __DIR__.'/../includes/auth.php';
require_once __DIR__.'/../includes/risk.php';
require_role('admin');

if($_SERVER['REQUEST_METHOD']==='POST'){
    if(!csrf_check()){flash('danger','Invalid CSRF token');}
    elseif(($_POST['action']??'')==='recalculate'){
        $count=recalculate_all('manual');
        audit_log(current_user()['id'],'risk_recalculated','Recalculated '.$count.' students');
        flash('success',$count.' student risk assessments recalculated.');
    }else{
        $weight_keys=['w_attendance','w_coursework','w_trend','w_cgpa','w_missed','w_failed'];
        $weight_total=0;
        foreach($weight_keys as $key){$weight_total+=(float)$_POST[$key];}
        if(abs($weight_total-100)>0.001){flash('danger','Risk weights must total 100.');}
        else{
            db()->beginTransaction();
            foreach($_POST['settings'] as $key=>$value){
                db_run('UPDATE risk_settings SET setting_value=? WHERE setting_key=?',[(float)$value,$key]);
            }
            foreach($weight_keys as $key){db_run('UPDATE risk_settings SET setting_value=? WHERE setting_key=?',[(float)$_POST[$key],$key]);}
            db()->commit();audit_log(current_user()['id'],'risk_settings_changed','Updated risk settings');flash('success','Risk settings saved.');
        }
    }redirect('/admin/risk_settings.php');
}
$settings=get_risk_settings();$levels=db_all('SELECT * FROM risk_levels ORDER BY sort_order');
$page_title='Risk Settings';include __DIR__.'/../includes/header.php';include __DIR__.'/../includes/sidebar.php';
?>
<main class="main-shell"><header class="topbar"><div class="d-flex align-items-center gap-2"><button class="btn d-lg-none" onclick="toggleSidebar()"><i class="bi bi-list"></i></button><strong><?=e($page_title)?></strong></div><div class="user-chip"><div class="initials"><?=e($initials)?></div><strong><?=e($full_name)?></strong></div></header><div class="page-content">
<?php if(!empty($_SESSION['flash'])){$flash=$_SESSION['flash'];unset($_SESSION['flash']);?><div class="alert alert-<?=e($flash['type'])?>"><?=e($flash['message'])?></div><?php }?>
<div class="card p-4 mb-4"><form method="post" class="row g-3"><?=csrf_field()?>
<?php foreach(['w_attendance','w_coursework','w_trend','w_cgpa','w_missed','w_failed'] as $key):?><div class="col-md-4"><label class="form-label"><?=e($key)?></label><input class="form-control" type="number" step="0.01" name="<?=e($key)?>" value="<?=e($settings[$key])?>" required></div><?php endforeach;?>
<?php foreach(['min_attendance_pct','pass_mark','cgpa_warning','cgpa_probation','max_single_contribution','alert_min_score'] as $key):?><div class="col-md-4"><label class="form-label"><?=e($key)?></label><input class="form-control" type="number" step="0.01" name="settings[<?=e($key)?>]" value="<?=e($settings[$key])?>" required></div><?php endforeach;?>
<div class="col-12"><button class="btn btn-maroon">Save Settings</button></div></form></div>
<div class="card p-4 mb-4"><h2 class="h5">Risk Bands</h2><table class="table"><thead><tr><th>Level</th><th>Minimum</th><th>Maximum</th><th>Colour</th></tr></thead><tbody><?php foreach($levels as $level):?><tr><td><?=e($level['name'])?></td><td><?=e($level['min_score'])?></td><td><?=e($level['max_score'])?></td><td><?=e($level['colour'])?></td></tr><?php endforeach;?></tbody></table></div>
<form method="post"><input type="hidden" name="action" value="recalculate"><?=csrf_field()?><button class="btn btn-danger" data-confirm="Recalculate all active student risks?">Recalculate All</button></form>
</div><?php include __DIR__.'/../includes/footer.php';?>
