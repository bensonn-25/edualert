<?php
require_once __DIR__.'/../config.php';require_once __DIR__.'/../includes/db.php';require_once __DIR__.'/../includes/helpers.php';require_once __DIR__.'/../includes/auth.php';require_role('lecturer');
$messages=db_all('SELECT m.*,u.first_name,u.last_name FROM messages m JOIN users u ON u.id=m.from_user WHERE m.to_user=? ORDER BY m.sent_at DESC',[current_user()['id']]);$page_title='Inbox';include __DIR__.'/../includes/header.php';include __DIR__.'/../includes/sidebar.php';
?>
<main class="main-shell"><header class="topbar"><strong><?=e($page_title)?></strong></header><div class="page-content"><div class="card p-4"><?php foreach($messages as $message):?><div class="border-bottom py-2"><strong><?=e($message['subject'])?></strong><div><?=e($message['body'])?></div></div><?php endforeach;?><?php if(!$messages):?><div class="empty-state">No messages received.</div><?php endif;?></div></div><?php include __DIR__.'/../includes/footer.php';?>
