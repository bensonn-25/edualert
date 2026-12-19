<?php
require_once __DIR__.'/db.php';
require_once __DIR__.'/helpers.php';
require_once __DIR__.'/auth.php';

function registrar_permission_catalog(): array
{
    return [
        'view_academic_records' => 'View academic records',
        'manage_academic_calendar' => 'Manage academic calendars',
        'activate_course_offerings' => 'Activate course offerings',
        'manage_course_registration' => 'Manage course registration',
        'review_retake_eligibility' => 'Review retake eligibility',
        'authorize_retakes' => 'Authorize retakes',
        'manage_supplementary_exams' => 'Manage supplementary exams',
        'manage_deferred_exams' => 'Manage deferred exams',
        'approve_marks' => 'Approve lecturer marks',
        'manage_final_results' => 'Manage final results',
        'publish_results' => 'Publish results',
        'manage_academic_progression' => 'Manage academic progression',
        'manage_grading_policies' => 'Manage grading policies',
        'generate_academic_reports' => 'Generate academic reports',
    ];
}

function normalize_registrar_permissions(mixed $submitted): ?array
{
    if (!is_array($submitted)) {
        return null;
    }

    $valid_permissions = registrar_permission_catalog();
    $permissions = [];
    foreach ($submitted as $permission) {
        if (!is_string($permission) || !array_key_exists($permission, $valid_permissions)) {
            return null;
        }
        $permissions[] = $permission;
    }

    return array_values(array_unique($permissions));
}

function has_permission(string $permission): bool
{
    $catalog = registrar_permission_catalog();
    $user = current_user();
    if (!$user || $user['role'] !== 'registrar' || !array_key_exists($permission, $catalog)) {
        return false;
    }

    return db_one(
        'SELECT user_id FROM user_permissions WHERE user_id=? AND permission=? LIMIT 1',
        [(int) $user['id'], $permission]
    ) !== null;
}

function require_permission(string $permission): void
{
    require_login();
    if (($_SESSION['role'] ?? '') !== 'registrar' || !has_permission($permission)) {
        registrar_forbidden();
    }
}

function require_registrar_access(): void
{
    require_login();
    $user = current_user();
    if (!$user || $user['role'] !== 'registrar') {
        registrar_forbidden();
    }

    $permissions = array_keys(registrar_permission_catalog());
    $placeholders = implode(',', array_fill(0, count($permissions), '?'));
    if (!db_one(
        'SELECT permission FROM user_permissions
         WHERE user_id=? AND permission IN ('.$placeholders.')
         LIMIT 1',
        array_merge([(int) $user['id']], $permissions)
    )) {
        registrar_forbidden();
    }
}

function registrar_forbidden(): never
{
    http_response_code(403);
    if (!headers_sent()) {
        header('Content-Type: text/html; charset=UTF-8');
    }

    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Access denied</title><link href="'.e(BASE_URL).'/assets/css/app.css" rel="stylesheet"></head><body><main class="container py-5"><div class="card mx-auto p-4" style="max-width:560px"><p class="text-uppercase small fw-bold text-muted mb-2">403 · Access denied</p><h1 class="h3">You are not authorized to view this page</h1><p class="text-muted mb-0">Ask an administrator to grant the required registrar permission.</p></div></main></body></html>';
    exit;
}
