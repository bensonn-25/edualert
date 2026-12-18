<?php

function quiz_timezone(string $name = 'UTC'): DateTimeZone
{
    return new DateTimeZone($name);
}

function quiz_now_utc(): DateTimeImmutable
{
    return new DateTimeImmutable('now', quiz_timezone());
}

function quiz_local_input_to_utc(mixed $value): ?string
{
    if (!is_string($value) || $value === '') {
        return null;
    }
    $local = DateTimeImmutable::createFromFormat(
        '!Y-m-d\TH:i',
        $value,
        quiz_timezone('Africa/Kampala')
    );
    if (!$local || $local->format('Y-m-d\TH:i') !== $value) {
        return null;
    }
    return $local->setTimezone(quiz_timezone())->format('Y-m-d H:i:s');
}

function quiz_utc_datetime(?string $value): ?DateTimeImmutable
{
    if ($value === null || $value === '') {
        return null;
    }
    try {
        return new DateTimeImmutable($value, quiz_timezone());
    } catch (Exception) {
        return null;
    }
}

function quiz_format_local_datetime(?string $value, string $format = 'd M Y, H:i'): string
{
    $date = quiz_utc_datetime($value);
    return $date ? $date->setTimezone(quiz_timezone('Africa/Kampala'))->format($format) : '—';
}

function quiz_log(int $quiz_id, int $user_id, string $action, ?int $attempt_id = null, ?string $details = null): void
{
    db_run(
        'INSERT INTO quiz_activity_logs (quiz_id,attempt_id,user_id,action,details) VALUES (?,?,?,?,?)',
        [$quiz_id,$attempt_id,$user_id,$action,$details]
    );
}

function quiz_result_is_released(array $quiz, array $attempt): bool
{
    if ($attempt['status'] !== 'marked') {
        return false;
    }
    $closes=quiz_utc_datetime($quiz['closes_at']??null);
    if(($quiz['status']??'')==='published'&&$closes&&quiz_now_utc()<$closes){
        return false;
    }
    if(db_one(
        'SELECT id FROM quiz_attempts WHERE quiz_id=? AND status IN ("in_progress","pending_marking") LIMIT 1',
        [$quiz['id']]
    )){
        return false;
    }
    if ($quiz['result_release_mode'] === 'automatic') {
        return true;
    }
    if ($quiz['result_release_mode'] === 'scheduled') {
        $release_at = quiz_utc_datetime($quiz['result_release_at'] ?? null);
        return $release_at !== null && $release_at <= quiz_now_utc();
    }
    return !empty($quiz['results_released_at']);
}

function quiz_question_marks_total(array $questions): int
{
    $total = 0;
    foreach ($questions as $question) {
        $total += (int) round((float) $question['question_marks'] * 100);
    }
    return $total;
}

function quiz_sync_graded_mark(int $quiz_id, int $enrolment_id, ?int $actor_user_id = null): void
{
    $quiz = db_one(
        'SELECT id,assessment_id,offering_id,created_by FROM online_quizzes WHERE id=? AND category="graded"',
        [$quiz_id]
    );
    if (!$quiz || !$quiz['assessment_id']) {
        return;
    }
    $structure = db_one(
        'SELECT id FROM assessment_structures WHERE offering_id=? AND status="active" ORDER BY version_number DESC LIMIT 1',
        [$quiz['offering_id']]
    );
    if (!$structure) {
        throw new RuntimeException('The active assessment structure is unavailable; the quiz mark could not be queued.');
    }
    $attempt = db_one(
        'SELECT qa.final_marks FROM quiz_mark_selections selection
         JOIN quiz_attempts qa ON qa.id=selection.attempt_id
         WHERE selection.quiz_id=? AND selection.enrolment_id=?
           AND qa.quiz_id=selection.quiz_id AND qa.enrolment_id=selection.enrolment_id
           AND qa.status="marked"',
        [$quiz_id,$enrolment_id]
    );
    if (!$attempt) {
        return;
    }
    $locked_sheet = db_one(
        'SELECT id FROM assessment_mark_sheets
         WHERE assessment_id=? AND status IN ("submitted","approved","published")
         ORDER BY version_number DESC LIMIT 1',
        [$quiz['assessment_id']]
    );
    $existing = db_one(
        'SELECT id,approval_status FROM assessment_marks WHERE assessment_id=? AND enrolment_id=?',
        [$quiz['assessment_id'],$enrolment_id]
    );
    if ($locked_sheet || ($existing && in_array($existing['approval_status'],['submitted','approved','published'],true))) {
        throw new RuntimeException('The course mark sheet is already submitted or published; the quiz mark was not changed.');
    }
    $mark = (float)$attempt['final_marks'];
    $status = $mark === 0.0 ? 'confirmed_zero' : 'marked';
    $feedback = 'Recorded from the graded online quiz; review and submit through mark approval.';
    db_run(
        'INSERT INTO assessment_marks
            (assessment_id,enrolment_id,structure_id,marks_obtained,status,approval_status,feedback,entered_by,entered_at)
         VALUES (?,?,?,?,?,"draft",?,?,CURRENT_TIMESTAMP)
         ON DUPLICATE KEY UPDATE marks_obtained=VALUES(marks_obtained),status=VALUES(status),
            approval_status=IF(approval_status="returned","draft",approval_status),
            feedback=VALUES(feedback),structure_id=VALUES(structure_id),
            entered_by=VALUES(entered_by),entered_at=CURRENT_TIMESTAMP',
        [
            $quiz['assessment_id'],$enrolment_id,$structure['id'],$mark,$status,$feedback,$actor_user_id??$quiz['created_by'],
        ]
    );
}

