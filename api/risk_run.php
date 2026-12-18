<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/../includes/db.php';
require_once __DIR__.'/../includes/helpers.php';
require_once __DIR__.'/../includes/auth.php';
require_once __DIR__.'/../includes/grading.php';
require_once __DIR__.'/../includes/risk.php';
auth_start();
header('Content-Type: application/json');
if(!current_user() || !in_array($_SESSION['role'],['admin','lecturer','advisor'],true)){http_response_code(403);echo json_encode(['error'=>'Forbidden']);exit;}
if($_SERVER['REQUEST_METHOD']!=='POST'){http_response_code(405);echo json_encode(['error'=>'Method not allowed']);exit;}
if(!csrf_check()){http_response_code(400);echo json_encode(['error'=>'Invalid CSRF token']);exit;}
$all=($_POST['all']??'0')==='1';
$count=$all?recalculate_all('api'):1;
echo json_encode(['saved'=>$count]);
