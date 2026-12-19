<?php

/** Escape text for safe HTML output. */
function e($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

/** Generate a CSRF token field. */
function csrf_field(): string
{
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return '<input type="hidden" name="csrf_token" value="' . e($_SESSION['csrf_token']) . '">';
}

/** Reject missing or invalid CSRF tokens. */
function csrf_check(): bool
{
    return isset($_POST['csrf_token'], $_SESSION['csrf_token'])
        && hash_equals($_SESSION['csrf_token'], $_POST['csrf_token']);
}

/** Store a flash message for the next request. */
function flash(string $type, string $message): void
{
    $_SESSION['flash'] = ['type' => $type, 'message' => $message];
}

/** Redirect to an application-relative path. */
function redirect(string $path): never
{
    header('Location: ' . BASE_URL . $path);
    exit;
}

/** Add an audit log entry. */
function audit_log(
    ?int $user_id,
    string $action,
    string $details = '',
    ?string $record_type = null,
    ?int $record_id = null,
    ?string $old_value = null,
    ?string $new_value = null
): void
{
    if ($record_type === null && $record_id === null && $old_value === null && $new_value === null) {
        db_run(
            'INSERT INTO audit_logs (user_id, action, details, ip) VALUES (?, ?, ?, ?)',
            [$user_id, $action, substr($details, 0, 500), $_SERVER['REMOTE_ADDR'] ?? null]
        );
        return;
    }

    db_run(
        'INSERT INTO audit_logs (user_id, action, details, record_type, record_id, old_value, new_value, ip)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
        [
            $user_id,
            $action,
            substr($details, 0, 500),
            $record_type,
            $record_id,
            $old_value,
            $new_value,
            $_SERVER['REMOTE_ADDR'] ?? null,
        ]
    );
}

/** Return the profile image URL or the shared default avatar. */
function profile_picture_src(?array $user): string
{
    if (!$user || empty($user['profile_picture'])) {
        return BASE_URL . '/assets/img/default-avatar.svg';
    }

    return BASE_URL . '/profile_picture.php?id=' . (int) $user['id'];
}

/** Store a validated profile image outside the document root. */
function store_profile_picture_upload(array $file): string
{
    $upload_error = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($upload_error !== UPLOAD_ERR_OK) {
        $messages = [
            UPLOAD_ERR_INI_SIZE => 'The picture exceeds the server upload limit.',
            UPLOAD_ERR_FORM_SIZE => 'The picture exceeds the upload limit.',
            UPLOAD_ERR_PARTIAL => 'The picture upload was incomplete.',
            UPLOAD_ERR_NO_FILE => 'Choose a JPG or PNG picture.',
            UPLOAD_ERR_NO_TMP_DIR => 'The server upload folder is unavailable.',
            UPLOAD_ERR_CANT_WRITE => 'The server could not save the uploaded picture.',
            UPLOAD_ERR_EXTENSION => 'A server extension prevented the picture upload.',
        ];
        throw new RuntimeException($messages[$upload_error] ?? 'The picture could not be uploaded.');
    }

    $temporary_path = (string) ($file['tmp_name'] ?? '');
    if ($temporary_path === '' || !is_uploaded_file($temporary_path)) {
        throw new RuntimeException('The uploaded picture is invalid.');
    }

    $size = filesize($temporary_path);
    if ($size === false) {
        throw new RuntimeException('The uploaded file size could not be verified.');
    }
    if ($size < 1 || $size > 5 * 1024 * 1024) {
        throw new RuntimeException('Pictures must be no larger than 5 MB.');
    }

    $image = @getimagesize($temporary_path);
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($temporary_path);
    $types = [
        IMAGETYPE_JPEG => ['mime' => 'image/jpeg', 'extension' => 'jpg'],
        IMAGETYPE_PNG => ['mime' => 'image/png', 'extension' => 'png'],
    ];
    $image_type = is_array($image) ? (int) ($image[2] ?? 0) : 0;
    if (!isset($types[$image_type]) || $mime !== $types[$image_type]['mime']) {
        throw new RuntimeException('Upload a valid JPG or PNG image.');
    }

    $width = (int) $image[0];
    $height = (int) $image[1];
    if ($width < 64 || $height < 64 || $width > 4096 || $height > 4096 || $width * $height > 16777216) {
        throw new RuntimeException('Image dimensions must be between 64 x 64 and 4096 x 4096 pixels.');
    }

    $directory = PROFILE_PICTURE_STORAGE_PATH;
    if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
        throw new RuntimeException('The secure picture storage folder could not be created.');
    }
    if (!@chmod($directory, 0700) || !is_writable($directory)) {
        throw new RuntimeException('The secure picture storage folder is not writable.');
    }

    $extension = $types[$image_type]['extension'];
    $filename = bin2hex(random_bytes(16)) . '.' . $extension;
    $destination = $directory . DIRECTORY_SEPARATOR . $filename;
    if (!move_uploaded_file($temporary_path, $destination)) {
        throw new RuntimeException('The uploaded picture could not be saved.');
    }
    if (!@chmod($destination, 0600)) {
        @unlink($destination);
        throw new RuntimeException('The uploaded picture could not be secured.');
    }

    return $filename;
}

/** Remove a stored profile image after its database reference has been cleared. */
function delete_profile_picture_file(?string $filename): bool
{
    if ($filename === null || $filename === '') {
        return true;
    }
    if (!preg_match('/\A[a-f0-9]{32}\.(?:jpg|png)\z/', $filename)) {
        return false;
    }

    $path = PROFILE_PICTURE_STORAGE_PATH . DIRECTORY_SEPARATOR . $filename;
    return !file_exists($path) || (is_file($path) && @unlink($path));
}

/** Store an uploaded course resource in the protected materials directory. */
function store_learning_material_upload(array $file): array
{
    $upload_error = is_scalar($file['error'] ?? null) ? (int) $file['error'] : UPLOAD_ERR_NO_FILE;
    if ($upload_error !== UPLOAD_ERR_OK) {
        $messages = [
            UPLOAD_ERR_INI_SIZE => 'The file exceeds the server upload limit.',
            UPLOAD_ERR_FORM_SIZE => 'The file exceeds the upload limit.',
            UPLOAD_ERR_PARTIAL => 'The file upload was incomplete.',
            UPLOAD_ERR_NO_FILE => 'Choose a file to upload.',
            UPLOAD_ERR_NO_TMP_DIR => 'The server upload folder is unavailable.',
            UPLOAD_ERR_CANT_WRITE => 'The server could not save the file.',
            UPLOAD_ERR_EXTENSION => 'A server extension prevented the upload.',
        ];
        throw new RuntimeException($messages[$upload_error] ?? 'The file could not be uploaded.');
    }

    $temporary_path = (string) ($file['tmp_name'] ?? '');
    if ($temporary_path === '' || !is_uploaded_file($temporary_path)) {
        throw new RuntimeException('The uploaded file is invalid.');
    }

    $size = (int) ($file['size'] ?? 0);
    if ($size < 1 || $size > 20 * 1024 * 1024) {
        throw new RuntimeException('Learning materials must be no larger than 20 MB.');
    }

    $extension = strtolower(pathinfo((string) ($file['name'] ?? ''), PATHINFO_EXTENSION));
    $allowed_mime_types = [
        'pdf' => ['application/pdf'],
        'doc' => ['application/msword', 'application/x-ole-storage', 'application/octet-stream'],
        'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip', 'application/octet-stream'],
        'ppt' => ['application/vnd.ms-powerpoint', 'application/x-ole-storage', 'application/octet-stream'],
        'pptx' => ['application/vnd.openxmlformats-officedocument.presentationml.presentation', 'application/zip', 'application/octet-stream'],
        'xls' => ['application/vnd.ms-excel', 'application/x-ole-storage', 'application/octet-stream'],
        'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/zip', 'application/octet-stream'],
        'jpg' => ['image/jpeg'],
        'jpeg' => ['image/jpeg'],
        'png' => ['image/png'],
        'gif' => ['image/gif'],
        'mp3' => ['audio/mpeg', 'audio/mp3', 'application/octet-stream'],
        'wav' => ['audio/wav', 'audio/x-wav', 'application/octet-stream'],
        'ogg' => ['audio/ogg', 'application/ogg', 'application/octet-stream'],
        'm4a' => ['audio/mp4', 'audio/x-m4a', 'application/octet-stream'],
        'mp4' => ['video/mp4', 'application/octet-stream'],
        'webm' => ['video/webm', 'application/octet-stream'],
        'mov' => ['video/quicktime', 'application/octet-stream'],
        'txt' => ['text/plain'],
        'csv' => ['text/plain', 'text/csv', 'application/csv', 'application/octet-stream'],
        'zip' => ['application/zip', 'application/x-zip', 'application/x-zip-compressed', 'application/octet-stream'],
    ];
    if (!isset($allowed_mime_types[$extension])) {
        throw new RuntimeException('Choose a supported PDF, Office, image, audio, video, text or ZIP file.');
    }

    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($temporary_path);
    if (!is_string($mime) || !in_array($mime, $allowed_mime_types[$extension], true)) {
        throw new RuntimeException('The uploaded file content does not match its file type.');
    }

    if (in_array($extension, ['jpg', 'jpeg', 'png', 'gif'], true)) {
        $image = @getimagesize($temporary_path);
        $expected_type = [
            'jpg' => IMAGETYPE_JPEG,
            'jpeg' => IMAGETYPE_JPEG,
            'png' => IMAGETYPE_PNG,
            'gif' => IMAGETYPE_GIF,
        ][$extension];
        if (!is_array($image) || (int) ($image[2] ?? 0) !== $expected_type) {
            throw new RuntimeException('Upload a valid image file.');
        }
    }

    $directory = LEARNING_MATERIAL_STORAGE_PATH;
    if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
        throw new RuntimeException('The protected materials folder could not be created.');
    }
    if (!@chmod($directory, 0700) || !is_writable($directory)) {
        throw new RuntimeException('The protected materials folder is not writable.');
    }

    $filename = bin2hex(random_bytes(16)) . '.' . $extension;
    $destination = $directory . DIRECTORY_SEPARATOR . $filename;
    if (!move_uploaded_file($temporary_path, $destination)) {
        throw new RuntimeException('The uploaded file could not be saved.');
    }
    if (!@chmod($destination, 0600)) {
        @unlink($destination);
        throw new RuntimeException('The uploaded file could not be secured.');
    }

    return [
        'path' => 'private-materials/' . $filename,
        'type' => $mime,
        'size' => $size,
    ];
}

/** Remove a learning material file only when it is in the protected materials folder. */
function delete_learning_material_upload(?string $relative_path): bool
{
    if ($relative_path === null || !preg_match('/\Aprivate-materials\/[a-f0-9]{32}\.[a-z0-9]{2,5}\z/', $relative_path)) {
        return false;
    }

    $directory = realpath(LEARNING_MATERIAL_STORAGE_PATH);
    $path = realpath(LEARNING_MATERIAL_STORAGE_PATH . DIRECTORY_SEPARATOR . basename($relative_path));
    return !$path || ($directory && str_starts_with($path, $directory . DIRECTORY_SEPARATOR) && is_file($path) && @unlink($path));
}

/** Return a page of 25 rows. */
function paginate(int $total, int $page = 1): array
{
    $page = max(1, $page);
    $per_page = 25;
    $pages = max(1, (int) ceil($total / $per_page));
    $page = min($page, $pages);
    return ['limit' => $per_page, 'offset' => ($page - 1) * $per_page, 'page' => $page, 'pages' => $pages];
}
