<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/helpers.php';
require_once __DIR__ . '/includes/auth.php';
require_login();

$user = current_user();
$material_id = (int) ($_GET['id'] ?? 0);
$version_id = (int) ($_GET['version_id'] ?? 0);
$material = db_one(
    'SELECT m.*,co.lecturer_id,t.status AS topic_status,t.available_at AS topic_available_at
     FROM materials m
     JOIN course_offerings co ON co.id=m.offering_id
     LEFT JOIN course_topics t ON t.id=m.topic_id
     WHERE m.id=?',
    [$material_id]
);
if (!$material || $material_id < 1) {
    http_response_code(404);
    exit('Material not found.');
}

$role = (string) ($user['role'] ?? '');
$authorized = false;
if ($role === 'admin') {
    $authorized = true;
} elseif ($role === 'lecturer') {
    $authorized = (int) $material['lecturer_id'] === (int) $user['id'];
} elseif ($role === 'student' && $version_id === 0) {
    $student = current_student();
    $enrolled = $student && db_one(
        'SELECT id FROM enrolments WHERE student_id=? AND offering_id=? AND status="enrolled"',
        [(int) $student['id'], (int) $material['offering_id']]
    );
    $availability_reached = $material['available_at'] === null
        || strtotime($material['available_at']) <= time();
    $material_available = $availability_reached
        && ($material['publication_status'] === 'published'
        || ($material['publication_status'] === 'scheduled'
            && $material['available_at'] !== null
            && strtotime($material['available_at']) <= time()));
    $topic_available = $material['topic_id'] === null
        || ($material['topic_status'] === 'published'
            && ($material['topic_available_at'] === null || strtotime($material['topic_available_at']) <= time()));
    $authorized = $enrolled
        && $material_available
        && $topic_available
        && (int) $material['is_restricted'] === 0;
}

if (!$authorized) {
    http_response_code(404);
    exit('Material not found.');
}

if ($version_id > 0) {
    if ($role === 'student') {
        http_response_code(404);
        exit('Material version not found.');
    }
    $file = db_one(
        'SELECT file_path,file_type FROM material_versions WHERE id=? AND material_id=?',
        [$version_id, $material_id]
    );
} else {
    $file = ['file_path' => $material['file_path'], 'file_type' => $material['file_type']];
}

$relative_path = $file['file_path'] ?? null;
if (!is_string($relative_path)) {
    http_response_code(404);
    exit('Material file not found.');
}

$storage_root = null;
if (preg_match('/\Aprivate-materials\/[a-f0-9]{32}\.[a-z0-9]{2,5}\z/', $relative_path)) {
    $storage_root = realpath(LEARNING_MATERIAL_STORAGE_PATH);
    $file_path = realpath(LEARNING_MATERIAL_STORAGE_PATH . DIRECTORY_SEPARATOR . basename($relative_path));
} elseif (str_starts_with($relative_path, 'uploads/')) {
    $storage_root = realpath(__DIR__ . '/uploads');
    $file_path = realpath(__DIR__ . '/' . str_replace('/', DIRECTORY_SEPARATOR, $relative_path));
}
if (!$storage_root || !$file_path
    || !str_starts_with($file_path, $storage_root . DIRECTORY_SEPARATOR)
    || !is_file($file_path) || !is_readable($file_path)) {
    http_response_code(404);
    exit('Material file not found.');
}

$file_name = basename($file_path);
$content_type = (new finfo(FILEINFO_MIME_TYPE))->file($file_path) ?: 'application/octet-stream';
header('Content-Type: ' . $content_type);
header('Content-Length: ' . (string) filesize($file_path));
header('Content-Disposition: attachment; filename="' . str_replace('"', '', $file_name) . '"');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store');
readfile($file_path);
