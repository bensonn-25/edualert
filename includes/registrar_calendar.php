<?php

function registrar_calendar_date(mixed $value, bool $datetime = false): ?string
{
    if (!is_string($value) || $value === '') {
        return null;
    }

    $format = $datetime ? '!Y-m-d\TH:i' : '!Y-m-d';
    $expected = $datetime ? 'Y-m-d\TH:i' : 'Y-m-d';
    $parsed = DateTimeImmutable::createFromFormat($format, $value, new DateTimeZone(APP_TIMEZONE));
    if (!$parsed || $parsed->format($expected) !== $value) {
        return null;
    }

    return $datetime ? $parsed->format('Y-m-d H:i:s') : $parsed->format('Y-m-d');
}

function registrar_calendar_form_values(array $input): array
{
    $values = [
        'semester_id' => filter_var($input['semester_id'] ?? null, FILTER_VALIDATE_INT) ?: 0,
    ];

    foreach (['year_start', 'year_end', 'lecture_start', 'lecture_end', 'exam_start', 'exam_end', 'marks_deadline'] as $field) {
        $values[$field] = registrar_calendar_date($input[$field] ?? null);
    }
    foreach (['registration_open', 'registration_close'] as $field) {
        $values[$field] = registrar_calendar_date($input[$field] ?? null, true);
    }
    foreach (['results_release', 'retake_reg_deadline', 'supp_exam_start'] as $field) {
        $raw = $input[$field] ?? '';
        $values[$field] = $raw === '' ? null : registrar_calendar_date($raw);
    }

    return $values;
}

function registrar_calendar_validation_errors(array $values, ?int $calendar_id = null): array
{
    $errors = [];
    foreach (['year_start', 'year_end', 'lecture_start', 'lecture_end', 'exam_start', 'exam_end', 'marks_deadline', 'registration_open', 'registration_close'] as $field) {
        if ($values[$field] === null) {
            $errors[] = 'Complete every required date and time using a valid value.';
            break;
        }
    }
    if ($values['semester_id'] < 1) {
        $errors[] = 'Choose a valid semester.';
    }
    if ($errors) {
        return $errors;
    }

    $date = static fn(string $value): string => substr($value, 0, 10);
    $yearStart = $values['year_start'];
    $yearEnd = $values['year_end'];
    $registrationOpen = $date($values['registration_open']);
    $registrationClose = $date($values['registration_close']);

    if ($yearStart > $yearEnd) {
        $errors[] = 'The academic year must start before it ends.';
    }
    if ($registrationOpen > $registrationClose) {
        $errors[] = 'Registration must open before it closes.';
    }
    if ($registrationOpen < $yearStart || $registrationClose > $yearEnd) {
        $errors[] = 'Registration dates must fall within the academic year.';
    }
    if ($values['lecture_start'] > $values['lecture_end']
        || $values['lecture_start'] < $yearStart || $values['lecture_end'] > $yearEnd) {
        $errors[] = 'Lecture dates must be ordered and fall within the academic year.';
    }
    if ($values['exam_start'] > $values['exam_end']
        || $values['exam_start'] < $values['lecture_end'] || $values['exam_end'] > $yearEnd) {
        $errors[] = 'Examination dates must follow lectures and fall within the academic year.';
    }
    if ($values['marks_deadline'] < $values['exam_end']) {
        $errors[] = 'The marks submission deadline cannot precede the examination period.';
    }
    if ($values['results_release'] !== null && $values['results_release'] < $values['marks_deadline']) {
        $errors[] = 'Results cannot be released before the marks submission deadline.';
    }
    $laterDate = $values['results_release'] ?? $values['marks_deadline'];
    if ($values['retake_reg_deadline'] !== null && $values['retake_reg_deadline'] < $laterDate) {
        $errors[] = 'The retake registration deadline must follow results release or the marks deadline.';
    }
    if ($values['supp_exam_start'] !== null && $values['supp_exam_start'] < $values['marks_deadline']) {
        $errors[] = 'Supplementary examinations cannot start before the marks deadline.';
    }

    $overlap = db_one(
        'SELECT id FROM academic_calendars
         WHERE status = "published" AND year_start <= ? AND year_end >= ?
         AND (? IS NULL OR id <> ?) LIMIT 1',
        [$yearEnd, $yearStart, $calendar_id, $calendar_id]
    );
    if ($overlap) {
        $errors[] = 'The academic year overlaps another published calendar.';
    }

    return $errors;
}

function registrar_calendar_setting(string $key, string $default = ''): string
{
    $setting = db_one('SELECT setting_value FROM system_settings WHERE setting_key=?', [$key]);
    return $setting['setting_value'] ?? $default;
}

function registrar_publish_calendar(int $calendarId, int $userId): void
{
    $calendar = db_one(
        'SELECT ac.*, s.academic_year, s.name
         FROM academic_calendars ac JOIN semesters s ON s.id=ac.semester_id
         WHERE ac.id=?',
        [$calendarId]
    );
    if (!$calendar) {
        throw new RuntimeException('Calendar not found.');
    }
    if ($calendar['status'] === 'archived'
        || ($calendar['status'] === 'published' && $calendar['published_at'] !== null)) {
        throw new DomainException('Only a draft or awaiting-approval calendar can be published.');
    }
    $overlap = db_one(
        'SELECT id FROM academic_calendars
         WHERE status="published" AND year_start <= ? AND year_end >= ? AND id <> ?
         LIMIT 1 FOR UPDATE',
        [$calendar['year_end'], $calendar['year_start'], $calendarId]
    );
    if ($overlap) {
        throw new DomainException('Another published calendar overlaps this academic year.');
    }

    db_run(
        'UPDATE academic_calendars SET status="published", published_by=?, published_at=? WHERE id=?',
        [$userId, date('Y-m-d H:i:s'), $calendarId]
    );
    db_run('UPDATE semesters SET is_current=0');
    db_run(
        'UPDATE semesters SET is_current=1, start_date=?, end_date=? WHERE id=?',
        [$calendar['lecture_start'], $calendar['exam_end'], $calendar['semester_id']]
    );

    $existingWindow = db_one('SELECT id FROM registration_windows WHERE calendar_id=? LIMIT 1', [$calendarId]);
    if (!$existingWindow) {
        db_run(
            'INSERT INTO registration_windows
             (calendar_id, programme_id, study_year, opening_datetime, closing_datetime, created_by)
             VALUES (?, NULL, NULL, ?, ?, ?)',
            [$calendarId, $calendar['registration_open'], $calendar['registration_close'], $userId]
        );
    }

    $notification = 'The academic calendar for '.$calendar['academic_year'].' '.$calendar['name'].' has been published.';
    $recipients = db_all('SELECT id FROM users WHERE status="active" AND role IN ("lecturer","registrar")');
    foreach ($recipients as $recipient) {
        db_run(
            'INSERT INTO notifications (user_id,message,link) VALUES (?,?,?)',
            [(int) $recipient['id'], $notification, '/registrar/calendar.php']
        );
    }
}
