<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/../includes/db.php';
require_once __DIR__.'/../includes/helpers.php';
require_once __DIR__.'/../includes/auth.php';
require_role('lecturer');

$submission_id=(int)($_GET['id']??0);
$submission=db_one(
    'SELECT sub.file_path FROM submissions sub
     JOIN assignments a ON a.id=sub.assignment_id
     JOIN course_offerings co ON co.id=a.offering_id
     WHERE sub.id=? AND co.lecturer_id=?',
    [$submission_id,current_user()['id']]
);
if(!$submission || !is_string($submission['file_path']) || !str_starts_with($submission['file_path'],'uploads/')){
    http_response_code(404);
    exit('Submission not found.');
}

$uploads_dir=realpath(__DIR__.'/../uploads');
$file_path=realpath(__DIR__.'/../'.$submission['file_path']);
if(!$uploads_dir || !$file_path || !str_starts_with($file_path,$uploads_dir.DIRECTORY_SEPARATOR) || !is_file($file_path)){
    http_response_code(404);
    exit('Submission file not found.');
}

$file_name=basename($file_path);
$content_type=mime_content_type($file_path) ?: 'application/octet-stream';
header('Content-Type: '.$content_type);
header('Content-Length: '.filesize($file_path));
header('Content-Disposition: inline; filename="'.$file_name.'"');
header('X-Content-Type-Options: nosniff');
readfile($file_path);
