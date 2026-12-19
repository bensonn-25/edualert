<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/auth.php';
require_role('student');

$user_id = (int) current_user()['id'];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_check()) {
        flash('danger', 'Your session expired. Please try again.');
    } else {
        $action = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';
        if ($action === 'mark_all_read') {
            db_run('UPDATE notifications SET is_read=1 WHERE user_id=? AND is_read=0', [$user_id]);
            flash('success', 'All notifications marked as read.');
        } elseif ($action === 'mark_read') {
            $notification_id = (int) ($_POST['notification_id'] ?? 0);
            $updated = db_run(
                'UPDATE notifications SET is_read=1 WHERE id=? AND user_id=?',
                [$notification_id, $user_id]
            );
            if ($updated < 1) {
                flash('info', 'That notification is no longer available.');
            }
        } else {
            flash('danger', 'Choose a valid notification action.');
        }
    }
    redirect('/student/notifications.php');
}

$notifications = db_all(
    'SELECT id,message,link,is_read,created_at
     FROM notifications WHERE user_id=? ORDER BY created_at DESC,id DESC LIMIT 100',
    [$user_id]
);
$page_title = 'Notifications';
include __DIR__ . '/../includes/header.php';
include __DIR__ . '/../includes/sidebar.php';
?>
<main class="main-shell">
    <header class="topbar"><div class="d-flex align-items-center gap-2"><button class="btn d-lg-none" onclick="toggleSidebar()" aria-label="Open menu"><i class="bi bi-list"></i></button><strong><?=e($page_title)?></strong></div><div class="user-chip"><div class="initials"><?=e($initials)?></div><strong><?=e($full_name)?></strong></div></header>
    <div class="page-content">
        <?php $flash=$_SESSION['flash']??null;unset($_SESSION['flash']);if($flash):?><div class="alert alert-<?=e($flash['type'])?>"><?=e($flash['message'])?></div><?php endif;?>
        <div class="d-flex justify-content-between align-items-start gap-3 mb-4"><div><h1 class="h3 mb-1">Notifications</h1><p class="text-muted mb-0">Academic and course updates for your account.</p></div><form method="post"><?=csrf_field()?><input type="hidden" name="action" value="mark_all_read"><button class="btn btn-outline-secondary">Mark all as read</button></form></div>
        <section class="card p-4">
            <?php if(!$notifications):?><div class="empty-state"><i class="bi bi-bell-slash fs-2"></i><h2 class="h6 mt-3">No notifications yet</h2><p class="mb-0">Course and academic updates will appear here.</p></div>
            <?php else:foreach($notifications as $notification):$notification_link=(string)($notification['link']??'');$safe_link=preg_match('/\A\/(?!\/)/',$notification_link)?$notification_link:'/student/notifications.php';?>
                <article class="d-flex justify-content-between align-items-start gap-3 border-bottom py-3 <?=$notification['is_read']?'':'bg-light'?>">
                    <a class="text-decoration-none text-dark flex-grow-1" href="<?=e(BASE_URL.$safe_link)?>"><strong><?=e($notification['message'])?></strong><small class="d-block text-muted mt-1"><?=e(date('d M Y, g:i A',strtotime($notification['created_at'])))?><?=$notification['is_read']?'':' · New'?></small></a>
                    <?php if(!$notification['is_read']):?><form method="post"><?=csrf_field()?><input type="hidden" name="action" value="mark_read"><input type="hidden" name="notification_id" value="<?=(int)$notification['id']?>"><button class="btn btn-sm btn-outline-secondary">Mark read</button></form><?php endif;?>
                </article>
            <?php endforeach;endif;?>
        </section>
    </div>
<?php include __DIR__ . '/../includes/footer.php'; ?>
