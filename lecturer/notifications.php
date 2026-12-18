<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/../includes/db.php';
require_once __DIR__.'/../includes/helpers.php';
require_once __DIR__.'/../includes/auth.php';
require_role('lecturer');

$user_id=(int)current_user()['id'];
if($_SERVER['REQUEST_METHOD']==='POST'){
    if(!csrf_check()){
        flash('danger','Your session expired. Please try again.');
    }else{
        $action=$_POST['action']??'';
        if($action==='mark_read'){
            $notification_id=(int)($_POST['notification_id']??0);
            $updated=db_run(
                'UPDATE notifications SET is_read=1 WHERE id=? AND user_id=?',
                [$notification_id,$user_id]
            );
            flash($updated?'success':'warning',$updated?'Notification marked as read.':'Notification was not found.');
        }elseif($action==='mark_all_read'){
            db_run('UPDATE notifications SET is_read=1 WHERE user_id=? AND is_read=0',[$user_id]);
            flash('success','All notifications marked as read.');
        }else{
            flash('danger','Invalid notification action.');
        }
    }
    redirect('/lecturer/notifications.php');
}
$notifications=db_all(
    'SELECT id,message,link,is_read,created_at
     FROM notifications
     WHERE user_id=?
     ORDER BY is_read ASC,created_at DESC,id DESC
     LIMIT 100',
    [$user_id]
);
$unread_count=(int)db_one(
    'SELECT COUNT(*) AS total FROM notifications WHERE user_id=? AND is_read=0',
    [$user_id]
)['total'];
$page_title='Notifications';
include __DIR__.'/../includes/header.php';
include __DIR__.'/../includes/sidebar.php';
?>
<main class="main-shell">
    <header class="topbar"><div class="d-flex align-items-center gap-2"><button class="btn d-lg-none" onclick="toggleSidebar()"><i class="bi bi-list"></i></button><strong><?=e($page_title)?></strong></div><div class="user-chip"><div class="initials"><?=e($initials)?></div><strong><?=e($full_name)?></strong></div></header>
    <div class="page-content lecturer-dashboard">
        <div class="lecturer-dashboard-heading"><div><h1 class="h3 mb-1">Notifications</h1><p class="text-muted mb-0"><?=number_format($unread_count)?> unread notifications</p></div>
            <?php if($unread_count):?><form method="post"><?=csrf_field()?><input type="hidden" name="action" value="mark_all_read"><button class="btn btn-outline-secondary">Mark all as read</button></form><?php endif;?>
        </div>
        <?php if(!empty($_SESSION['flash'])){$flash=$_SESSION['flash'];unset($_SESSION['flash']);?><div class="alert alert-<?=e($flash['type'])?>"><?=e($flash['message'])?></div><?php }?>
        <section class="card lecturer-panel">
            <div class="lecturer-panel-heading"><h2 class="h6 mb-0">Recent notifications</h2><a href="<?=e(BASE_URL.'/lecturer/inbox.php')?>">Open messages inbox <i class="bi bi-arrow-right"></i></a></div>
            <?php if(!$notifications):?><div class="lecturer-empty"><i class="bi bi-bell-slash"></i><span>No notifications have been sent to your account.</span></div><?php else:?>
                <div class="lecturer-panel-body">
                    <?php foreach($notifications as $notification):
                        $target=(string)($notification['link']??'');
                        if($target!==''&&str_starts_with($target,'/')){
                            $target=BASE_URL.$target;
                        }
                    ?>
                        <article class="lecturer-pending-item">
                            <span class="lecturer-pending-icon"><i class="bi <?=$notification['is_read']?'bi-bell':'bi-bell-fill'?>"></i></span>
                            <div class="flex-grow-1">
                                <strong><?=e($notification['message'])?></strong>
                                <span><?=e(date('d M Y, H:i',strtotime($notification['created_at'])))?> · <?=$notification['is_read']?'Read':'Unread'?></span>
                                <div class="d-flex flex-wrap gap-2 mt-2">
                                    <?php if($target!==''):?><a href="<?=e($target)?>">Open related page</a><?php endif;?>
                                    <?php if(!$notification['is_read']):?><form method="post"><?=csrf_field()?><input type="hidden" name="action" value="mark_read"><input type="hidden" name="notification_id" value="<?=(int)$notification['id']?>"><button class="btn btn-sm btn-outline-secondary">Mark read</button></form><?php endif;?>
                                </div>
                            </div>
                        </article>
                    <?php endforeach;?>
                </div>
            <?php endif;?>
        </section>
    </div>
<?php include __DIR__.'/../includes/footer.php'; ?>
