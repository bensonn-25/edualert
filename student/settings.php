<?php
require_once __DIR__.'/../config.php';require_once __DIR__.'/../includes/db.php';require_once __DIR__.'/../includes/helpers.php';require_once __DIR__.'/../includes/auth.php';require_role('student');
if($_SERVER['REQUEST_METHOD']==='POST'){
    if(!csrf_check()){flash('danger','Invalid CSRF token');}
    else{
        $user=current_user();
        if(!empty($_POST['password'])){
            if(strlen($_POST['password'])<8){flash('danger','Password must be at least 8 characters.');}
            else{db_run('UPDATE users SET password_hash=? WHERE id=?',[password_hash($_POST['password'],PASSWORD_DEFAULT),$user['id']]);db_run('UPDATE users SET phone=? WHERE id=?',[trim($_POST['phone']??''),$user['id']]);audit_log($user['id'],'password_changed','Student changed password');flash('success','Settings updated.');}
        }else{db_run('UPDATE users SET phone=? WHERE id=?',[trim($_POST['phone']??''),$user['id']]);flash('success','Phone updated.');}
    }redirect('/student/settings.php');
}
$user=current_user();$page_title='Settings';include __DIR__.'/../includes/header.php';include __DIR__.'/../includes/sidebar.php';
?>
<main class="main-shell"><header class="topbar"><div class="d-flex align-items-center gap-2"><button class="btn d-lg-none" onclick="toggleSidebar()"><i class="bi bi-list"></i></button><strong><?=e($page_title)?></strong></div><div class="user-chip"><div class="initials"><?=e($initials)?></div><strong><?=e($full_name)?></strong></div></header><div class="page-content"><h1 class="h4">Settings</h1><?php if(!empty($_SESSION['flash'])){$flash=$_SESSION['flash'];unset($_SESSION['flash']);?><div class="alert alert-<?=e($flash['type'])?>"><?=e($flash['message'])?></div><?php }?><div class="card p-4"><form method="post"><?=csrf_field()?><div class="mb-3"><label class="form-label">Phone</label><input class="form-control" name="phone" value="<?=e($user['phone']??'')?>"></div><div class="mb-3"><label class="form-label">New password</label><input class="form-control" type="password" name="password" minlength="8" placeholder="Leave blank to keep current"></div><button class="btn btn-maroon">Save Settings</button></form></div></div><?php include __DIR__.'/../includes/footer.php';?>
