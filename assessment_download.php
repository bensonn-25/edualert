<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/auth.php';
require_login();

$kind = $_GET['kind'] ?? '';
$item_id = (int) ($_GET['id'] ?? 0);
$user = current_user();
$item = null;
if ($kind === 'assignment') {
    $item = db_one(
        'SELECT a.file_path,a.file_name,a.offering_id,a.publication_status,co.lecturer_id
         FROM assignments a
         JOIN course_offerings co ON co.id=a.offering_id
         WHERE a.id=?',
        [$item_id]
    );
} elseif ($kind === 'assessment') {
    $item = db_one(
        'SELECT a.file_path,a.file_name,a.offering_id,a.publication_status,co.lecturer_id
         FROM assessments a
         JOIN course_offerings co ON co.id=a.offering_id
         WHERE a.id=?',
        [$item_id]
    );
}

$authorized = false;
if ($item) {
    $role = (string) ($user['role'] ?? '');
    if ($role === 'admin') {
        $authorized = true;
    } elseif ($role === 'lecturer') {
        $authorized = (int) $item['lecturer_id'] === (int) $user['id'];
    } elseif ($role === 'student' && $item['publication_status'] === 'published') {
        $student = current_student();
        $authorized = $student && db_one(
            'SELECT id FROM enrolments WHERE student_id=? AND offering_id=? AND status="enrolled"',
            [(int) $student['id'], (int) $item['offering_id']]
        ) !== null;
    }
}

$relative_path = $item['file_path'] ?? null;
if (!$authorized || !is_string($relative_path)
    || !preg_match('/\Aprivate-materials\/[a-f0-9]{32}\.[a-z0-9]{2,5}\z/', $relative_path)) {
    http_response_code(404);
    exit('File not found.');
}

$storage_root = realpath(LEARNING_MATERIAL_STORAGE_PATH);
$file_path = realpath(LEARNING_MATERIAL_STORAGE_PATH . DIRECTORY_SEPARATOR . basename($relative_path));
if (!$storage_root || !$file_path
    || !str_starts_with($file_path, $storage_root . DIRECTORY_SEPARATOR)
    || !is_file($file_path) || !is_readable($file_path)) {
    http_response_code(404);
    exit('File not found.');
}

$file_name = is_string($item['file_name']) && $item['file_name'] !== ''
    ? $item['file_name']
    : basename($file_path);
$fallback_name = preg_replace('/[^A-Za-z0-9._-]/', '_', $file_name) ?: 'download';
$content_type = (new finfo(FILEINFO_MIME_TYPE))->file($file_path) ?: 'application/octet-stream';
header('Content-Type: ' . $content_type);
header('Content-Length: ' . (string) filesize($file_path));
header(
    'Content-Disposition: attachment; filename="' . str_replace('"', '', $fallback_name)
    . '"; filename*=UTF-8\'\'' . rawurlencode($file_name)
);
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store');
readfile($file_path);
