<?php
require_once __DIR__.'/config.php';
require_once __DIR__.'/includes/db.php';
require_once __DIR__.'/includes/helpers.php';
require_once __DIR__.'/includes/auth.php';
require_login();

$quiz_id=(int)($_GET['id']??0);
$quiz=db_one(
    'SELECT q.*,co.lecturer_id FROM online_quizzes q
     JOIN course_offerings co ON co.id=q.offering_id WHERE q.id=?',
    [$quiz_id]
);
if(!$quiz){
    http_response_code(404);
    exit('Quiz file not found.');
}
$user=current_user();
$role=(string)($user['role']??'');
$authorized=$role==='admin';
if($role==='lecturer'){
    $authorized=(int)$quiz['lecturer_id']===(int)$user['id'];
}elseif($role==='student'&&$quiz['status']!=='draft'){
    $student=current_student();
    $authorized=$student&&db_one(
        'SELECT id FROM enrolments WHERE student_id=? AND offering_id=? AND status="enrolled"',
        [(int)$student['id'],(int)$quiz['offering_id']]
    )!==null;
}
if(!$authorized){
    http_response_code(404);
    exit('Quiz file not found.');
}

$relative_path=$quiz['file_path'];
$storage_root=realpath(LEARNING_MATERIAL_STORAGE_PATH);
$file_path=null;
if(preg_match('/\Aprivate-materials\/[a-f0-9]{32}\.[a-z0-9]{2,5}\z/',$relative_path)){
    $file_path=realpath(LEARNING_MATERIAL_STORAGE_PATH.DIRECTORY_SEPARATOR.basename($relative_path));
}elseif(str_starts_with($relative_path,'uploads/')){
    $storage_root=realpath(__DIR__.'/uploads');
    $file_path=realpath(__DIR__.'/'.str_replace('/',DIRECTORY_SEPARATOR,$relative_path));
}
if(!$storage_root||!$file_path||!str_starts_with($file_path,$storage_root.DIRECTORY_SEPARATOR)
    ||!is_file($file_path)||!is_readable($file_path)){
    http_response_code(404);
    exit('Quiz file not found.');
}
$file_name=basename((string)$quiz['file_name']);
$file_name=preg_replace('/[\x00-\x1F\x7F"\\\\]/','',$file_name)?:'quiz-file';
$content_type=(new finfo(FILEINFO_MIME_TYPE))->file($file_path)?:'application/octet-stream';
header('Content-Type: '.$content_type);
header('Content-Length: '.(string)filesize($file_path));
header('Content-Disposition: attachment; filename="'.$file_name.'"');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store');
readfile($file_path);
