<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/../includes/db.php';
require_once __DIR__.'/../includes/helpers.php';
require_once __DIR__.'/../includes/auth.php';
require_role('lecturer');

if($_SERVER['REQUEST_METHOD']==='POST'){
    if(!csrf_check()){
        flash('danger','Your session expired. Please try again.');
        redirect('/lecturer/settings.php');
    }

    $user=db_one(
        'SELECT u.*,s.staff_number,d.name AS department_name
         FROM users u
         LEFT JOIN staff s ON s.user_id=u.id
         LEFT JOIN departments d ON d.id=s.department_id
         WHERE u.id=?',
        [(int)current_user()['id']]
    );
    $phone=trim((string)($_POST['phone']??''));
    $new_password=(string)($_POST['password']??'');
    $current_password=(string)($_POST['current_password']??'');
    if(strlen($phone)>30){
        flash('danger','Phone number must be 30 characters or fewer.');
    }elseif($new_password!==''&&strlen($new_password)<8){
        flash('danger','New password must be at least 8 characters.');
    }elseif($new_password!==''&&!password_verify($current_password,$user['password_hash'])){
        flash('danger','Enter your current password to set a new password.');
    }else{
        if($new_password!==''){
            db_run(
                'UPDATE users SET phone=?,password_hash=? WHERE id=?',
                [$phone,password_hash($new_password,PASSWORD_DEFAULT),$user['id']]
            );
            audit_log($user['id'],'password_changed','Lecturer changed password');
            flash('success','Profile and password settings updated.');
        }else{
            db_run('UPDATE users SET phone=? WHERE id=?',[$phone,$user['id']]);
            flash('success','Profile settings updated.');
        }
    }
    redirect('/lecturer/settings.php');
}

$user=current_user();
$page_title='Settings';
include __DIR__.'/../includes/header.php';
include __DIR__.'/../includes/sidebar.php';
?>
<main class="main-shell">
    <header class="topbar"><div class="d-flex align-items-center gap-2"><button class="btn d-lg-none" onclick="toggleSidebar()"><i class="bi bi-list"></i></button><strong><?=e($page_title)?></strong></div><div class="user-chip"><div class="initials"><?=e($initials)?></div><strong><?=e($full_name)?></strong></div></header>
    <div class="page-content lecturer-dashboard">
        <div class="lecturer-dashboard-heading"><div><h1 class="h3 mb-1">Lecturer Settings</h1><p class="text-muted mb-0">Manage your account contact details and password.</p></div></div>
        <?php if(!empty($_SESSION['flash'])){$flash=$_SESSION['flash'];unset($_SESSION['flash']);?><div class="alert alert-<?=e($flash['type'])?>"><?=e($flash['message'])?></div><?php }?>
        <section class="card p-4 mb-3 lecturer-profile-card">
            <img class="sidebar-avatar" src="<?=e(profile_picture_src($user))?>" alt="<?=e(trim($user['first_name'].' '.$user['last_name']))?> profile picture">
            <div class="lecturer-profile-details">
                <h2 class="h5 mb-1"><?=e(trim($user['first_name'].' '.$user['last_name']))?></h2>
                <p class="text-muted mb-3"><?=e($user['email'])?></p>
                <div class="row g-2 small">
                    <div class="col-sm-6"><strong>Username:</strong> <?=e($user['username'])?></div>
                    <div class="col-sm-6"><strong>Staff number:</strong> <?=e($user['staff_number']?:'Not assigned')?></div>
                    <div class="col-sm-6"><strong>Department:</strong> <?=e($user['department_name']?:'Not assigned')?></div>
                    <div class="col-sm-6"><strong>Role:</strong> Lecturer</div>
                </div>
                <p class="form-text mb-0 mt-2">Your name, email, department, staff number and teaching assignments are managed by an administrator.</p>
            </div>
        </section>
        <section class="card p-4" style="max-width:760px">
            <form method="post"><?=csrf_field()?>
                <div class="mb-3"><label class="form-label" for="phone">Phone</label><input class="form-control" id="phone" name="phone" maxlength="30" value="<?=e($user['phone']??'')?>"></div>
                <hr class="my-4">
                <h2 class="h6 mb-3">Change password</h2>
                <div class="mb-3"><label class="form-label" for="currentPassword">Current password</label><input class="form-control" id="currentPassword" type="password" name="current_password" autocomplete="current-password"></div>
                <div class="mb-3"><label class="form-label" for="newPassword">New password</label><input class="form-control" id="newPassword" type="password" name="password" minlength="8" autocomplete="new-password"><div class="form-text">Leave both password fields blank to keep your current password.</div></div>
                <button class="btn btn-maroon">Save Settings</button>
            </form>
        </section>
    </div>
<?php include __DIR__.'/../includes/footer.php'; ?>
