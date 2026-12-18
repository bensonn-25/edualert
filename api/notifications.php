<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/../includes/db.php';
require_once __DIR__.'/../includes/helpers.php';
require_once __DIR__.'/../includes/auth.php';
auth_start();
header('Content-Type: application/json');
$user=current_user();if(!$user){http_response_code(401);echo json_encode(['error'=>'Unauthorized']);exit;}
if($_SERVER['REQUEST_METHOD']==='POST'){
    if(!csrf_check()){http_response_code(400);echo json_encode(['error'=>'Invalid CSRF token']);exit;}
    db_run('UPDATE notifications SET is_read=1 WHERE id=? AND user_id=?',[(int)$_POST['id'],$user['id']]);
}
$rows=db_all('SELECT * FROM notifications WHERE user_id=? ORDER BY created_at DESC LIMIT 25',[$user['id']]);
$unread=db_one('SELECT COUNT(*) AS count FROM notifications WHERE user_id=? AND is_read=0',[$user['id']]);
echo json_encode(['unread'=>(int)$unread['count'],'notifications'=>$rows]);
