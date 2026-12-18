<?php

class RetakeValidationException extends RuntimeException
{
}

function require_retake_authorization_permission(): void
{
    require_login();
    if (!in_array(($_SESSION['role'] ?? ''),['admin','academic_registrar'],true)) {
        redirect('/' . ($_SESSION['role'] ?? 'login') . '/dashboard.php');
    }
    $user = current_user();
    if (!$user || (int) ($user['can_authorize_retakes'] ?? 0) !== 1) {
        http_response_code(403);
        exit('You are not authorized to approve academic retakes.');
    }
}

function recognize_published_result_attempt(int $result_id): ?int
{
    $existing = db_one('SELECT attempt_id FROM course_attempts WHERE result_id=?', [$result_id]);
    if ($existing) {
        return (int) $existing['attempt_id'];
    }

    $result = db_one(
        'SELECT r.*,e.student_id,e.offering_id,e.id AS enrolment_id,
                co.course_id,co.semester_id,se.academic_year,
                rr.retake_id,rr.retake_type
         FROM results r
         JOIN enrolments e ON e.id=r.enrolment_id
         JOIN course_offerings co ON co.id=e.offering_id
         JOIN semesters se ON se.id=co.semester_id
         LEFT JOIN retake_registrations rgr ON rgr.enrolment_id=e.id
         LEFT JOIN retake_records rr ON rr.retake_id=rgr.retake_id
         WHERE r.id=? AND r.status="approved" AND r.published_at IS NOT NULL',
        [$result_id]
    );
    if (!$result) {
        return null;
    }

    $attempt_type = 'original';
    if (!empty($result['retake_type'])) {
        $attempt_type = $result['retake_type'] === 'course_repetition'
            ? 'course_repetition'
            : ($result['retake_type'] === 'deferred' ? 'deferred' : 'supplementary');
    }
    $attempt_number = (int) (db_one(
        'SELECT COUNT(*) AS count FROM course_attempts WHERE student_id=? AND course_id=?',
        [(int) $result['student_id'], (int) $result['course_id']]
    )['count'] ?? 0) + 1;
    $result_status = $result['final_mark'] === null
        ? 'incomplete'
        : ((float) $result['grade_point'] > 0 ? 'passed' : 'failed');

    $owns_transaction=!db()->inTransaction();
    if ($owns_transaction) {
        db()->beginTransaction();
    }
    db_run(
        'UPDATE course_attempts SET is_recognized_for_cgpa=0
         WHERE student_id=? AND course_id=?',
        [(int) $result['student_id'], (int) $result['course_id']]
    );
    db_run(
        'INSERT INTO course_attempts
         (student_id,course_id,offering_id,enrolment_id,result_id,attempt_number,attempt_type,
          academic_year,semester_id,final_mark,grade,grade_point,result_status,approval_status,
          is_recognized_for_cgpa,approved_at)
         VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
        [
            (int) $result['student_id'], (int) $result['course_id'], (int) $result['offering_id'],
            (int) $result['enrolment_id'], $result_id, $attempt_number, $attempt_type,
            $result['academic_year'], (int) $result['semester_id'], $result['final_mark'],
            $result['grade'], $result['grade_point'], $result_status, 'published', 1,
            $result['approved_at'] ?? $result['published_at']
        ]
    );
    $attempt_id = (int) db()->lastInsertId();
    if ($owns_transaction) {
        db()->commit();
    }
    return $attempt_id;
}

function identify_failed_retake_eligibility(int $student_id, int $course_id, int $result_id): ?array
{
    $attempt_id = recognize_published_result_attempt($result_id);
    if (!$attempt_id) {
        return null;
    }
    $attempt = db_one('SELECT * FROM course_attempts WHERE attempt_id=?', [$attempt_id]);
    if (!$attempt || $attempt['result_status'] !== 'failed') {
        return null;
    }

    $eligibility = db_one(
        'SELECT * FROM retake_eligibility WHERE student_id=? AND course_id=? AND original_attempt_id=?',
        [$student_id, $course_id, $attempt_id]
    );
    if (!$eligibility) {
        db_run(
            'INSERT INTO retake_eligibility
             (student_id,course_id,original_attempt_id,eligibility_status,review_notes)
             VALUES (?,?,?,?,?)',
            [$student_id, $course_id, $attempt_id, 'pending_review', 'Automatically identified from an approved published failed result.']
        );
    }

    $record = db_one(
        'SELECT * FROM retake_records WHERE student_id=? AND course_id=? AND original_attempt_id=?',
        [$student_id, $course_id, $attempt_id]
    );
    if (!$record) {
        db_run(
            'INSERT INTO retake_records
             (student_id,course_id,original_attempt_id,semester_id,eligibility_status)
             VALUES (?,?,?,?,?)',
            [$student_id, $course_id, $attempt_id, $attempt['semester_id'], 'pending_review']
        );
        $record = db_one('SELECT * FROM retake_records WHERE student_id=? AND course_id=? AND original_attempt_id=?',
            [$student_id, $course_id, $attempt_id]);
    }
    return $record;
}

function submit_retake_request(int $student_id, int $retake_id, string $reason): array
{
    if (strlen(trim($reason)) < 5) {
        throw new RetakeValidationException('Enter a reason of at least five characters.');
    }
    $record = db_one(
        'SELECT * FROM retake_records WHERE retake_id=? AND student_id=?',
        [$retake_id, $student_id]
    );
    if (!$record) {
        throw new RetakeValidationException('Retake record not found.');
    }
    if ($record['authorization_status'] !== 'pending_review') {
        throw new RetakeValidationException('This retake request has already been processed.');
    }
    db_run(
        'UPDATE retake_records SET eligibility_status="eligible",authorization_reason=? WHERE retake_id=?',
        [trim($reason), $retake_id]
    );
    db_run(
        'UPDATE retake_eligibility SET eligibility_status="eligible",review_notes=? WHERE student_id=? AND course_id=? AND original_attempt_id=?',
        [trim($reason), $student_id, (int) $record['course_id'], (int) $record['original_attempt_id']]
    );
    return $record;
}
