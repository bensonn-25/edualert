<?php

class EnrolmentValidationException extends RuntimeException
{
}

/** Find the active enrolment period for a student. */
function active_enrolment_period(array $student): ?array
{
    return db_one(
        'SELECT ep.*, s.academic_year, s.name AS semester_name
         FROM enrolment_periods ep
         JOIN semesters s ON s.id = ep.semester_id
         WHERE ep.programme_id = ? AND s.is_current = 1 AND ep.status = "open"
           AND ep.opens_at <= UTC_TIMESTAMP() AND ep.closes_at >= UTC_TIMESTAMP()
         ORDER BY ep.id DESC LIMIT 1',
        [$student['programme_id']]
    );
}

/** List the curriculum offerings a student may consider during an open period. */
function available_enrolment_offerings(array $student, array $period): array
{
    return db_all(
        'SELECT co.id AS offering_id, c.id AS course_id, c.code, c.name, c.credit_units,
                cc.category, co.max_capacity,
                (SELECT COUNT(*) FROM enrolments e
                 WHERE e.offering_id = co.id AND e.status = "enrolled") AS enrolled_count
         FROM course_offerings co
         JOIN courses c ON c.id = co.course_id
         JOIN curriculum_courses cc ON cc.course_id = c.id
             AND cc.curriculum_id = ? AND cc.study_year = ? AND cc.semester_number = ?
         JOIN offering_programmes op ON op.offering_id = co.id
             AND op.programme_id = ? AND (op.study_year IS NULL OR op.study_year = ?)
         WHERE co.semester_id = ? AND co.status = "active"
         ORDER BY cc.category, c.code, co.id',
        [
            $student['curriculum_id'], $student['current_year'], $student['current_semester'],
            $student['programme_id'], $student['current_year'], $period['semester_id'],
        ]
    );
}

/** Find confirmed courses already on the student's current-semester record. */
function current_semester_enrolments(int $student_id, int $semester_id): array
{
    return db_all(
        'SELECT e.id, e.offering_id, e.is_retake, c.id AS course_id, c.code, c.name, c.credit_units
         FROM enrolments e
         JOIN course_offerings co ON co.id = e.offering_id
         JOIN courses c ON c.id = co.course_id
         WHERE e.student_id = ? AND co.semester_id = ? AND e.status = "enrolled"
         ORDER BY c.code',
        [$student_id, $semester_id]
    );
}

/** Check that all prerequisites have an approved passing result. */
function course_prerequisites_met(int $student_id, int $course_id): bool
{
    $missing = db_one(
        'SELECT COUNT(*) AS count
         FROM course_prerequisites cp
         WHERE cp.course_id = ?
           AND NOT EXISTS (
               SELECT 1
               FROM enrolments e
               JOIN course_offerings co ON co.id = e.offering_id
               JOIN results r ON r.enrolment_id = e.id
               WHERE e.student_id = ? AND co.course_id = cp.prerequisite_course_id
                 AND e.status = "enrolled" AND r.status = "approved" AND r.grade_point > 0
           )',
        [$course_id, $student_id]
    );
    return (int) ($missing['count'] ?? 0) === 0;
}

/** Identify an outstanding repeat attempt from prior semesters. */
function is_repeat_course(int $student_id, int $course_id, int $semester_id): bool
{
    $row = db_one(
        'SELECT COUNT(*) AS count
         FROM enrolments e
         JOIN course_offerings co ON co.id = e.offering_id
         LEFT JOIN results r ON r.enrolment_id = e.id
         WHERE e.student_id = ? AND co.course_id = ? AND co.semester_id <> ?
           AND (e.status = "withdrawn" OR r.id IS NULL
                OR (r.status = "approved" AND r.grade_point = 0))',
        [$student_id, $course_id, $semester_id]
    );
    return (int) ($row['count'] ?? 0) > 0;
}

/** Allocate a student's selected electives in priority order and return the submission reference. */
function submit_course_enrolment(
    int $student_id,
    int $actor_id,
    array $offering_ids,
    string $idempotency_key,
    array $offering_priorities = []
): string
{
    if (!preg_match('/^[a-f0-9]{64}$/', $idempotency_key)) {
        throw new InvalidArgumentException('Invalid enrolment request token.');
    }

    $selected_offering_ids = [];
    foreach ($offering_ids as $value) {
        if (!is_scalar($value) || !ctype_digit((string) $value)) {
            throw new EnrolmentValidationException('Choose valid course units and assign each elective a priority.');
        }
        $id = (int) $value;
        if ($id > 0) {
            $selected_offering_ids[$id] = $id;
        }
    }
    $selected_offering_ids = array_values($selected_offering_ids);

    $priorities = [];
    foreach ($offering_priorities as $offering_id => $priority) {
        if (!ctype_digit((string) $offering_id) || !is_scalar($priority)) {
            throw new EnrolmentValidationException('Assign a valid priority to every selected elective.');
        }
        if ((string) $priority === '') {
            continue;
        }
        if (!ctype_digit((string) $priority) || (int) $priority < 1) {
            throw new EnrolmentValidationException('Assign a valid priority to every selected elective.');
        }
        $priorities[(int) $offering_id] = (int) $priority;
    }

    $pdo = db();
    $pdo->beginTransaction();

    try {
        $student = db_one('SELECT * FROM students WHERE id = ? FOR UPDATE', [$student_id]);
        $existing = db_one(
            'SELECT submission_reference FROM enrolment_submissions WHERE student_id = ? AND idempotency_key = ?',
            [$student_id, $idempotency_key]
        );
        if ($existing) {
            $pdo->commit();
            return $existing['submission_reference'];
        }
        if (!$student) {
            throw new EnrolmentValidationException('Student profile not found.');
        }

        $period = db_one(
            'SELECT ep.*, s.academic_year, s.name AS semester_name
             FROM enrolment_periods ep
             JOIN semesters s ON s.id = ep.semester_id
             WHERE ep.programme_id = ? AND s.is_current = 1 AND ep.status = "open"
               AND ep.opens_at <= UTC_TIMESTAMP() AND ep.closes_at >= UTC_TIMESTAMP()
             ORDER BY ep.id DESC LIMIT 1 FOR UPDATE',
            [$student['programme_id']]
        );
        if (!$period) {
            throw new EnrolmentValidationException('There is no open enrolment period for your programme.');
        }

        $errors = [];
        $items = [];
        if ($student['study_status'] !== 'active') {
            $errors[] = 'Your academic status does not allow course enrolment.';
        }
        if (!$student['curriculum_id']) {
            $errors[] = 'Your academic curriculum has not been assigned. Contact the Academic Registrar.';
        }

        $existing_courses = current_semester_enrolments($student_id, (int) $period['semester_id']);
        $existing_course_ids = array_map(static fn($row) => (int) $row['course_id'], $existing_courses);
        $existing_course_id_map = array_fill_keys($existing_course_ids, true);
        $initial_credit_units = array_sum(array_map(static fn($row) => (float) $row['credit_units'], $existing_courses));
        $credit_units = $initial_credit_units;
        $available_offerings = $student['curriculum_id']
            ? available_enrolment_offerings($student, $period)
            : [];
        $available_by_course = [];
        foreach ($available_offerings as $available) {
            $available_by_course[(int) $available['course_id']][] = $available;
        }

        $required = db_all(
            'SELECT cc.course_id, c.code,
                    EXISTS (
                        SELECT 1
                        FROM course_offerings co
                        JOIN offering_programmes op ON op.offering_id = co.id
                        WHERE co.course_id = cc.course_id AND co.semester_id = ? AND co.status = "active"
                          AND op.programme_id = ? AND (op.study_year IS NULL OR op.study_year = ?)
                    ) AS has_available_offering
             FROM curriculum_courses cc
             JOIN courses c ON c.id = cc.course_id
             WHERE cc.curriculum_id = ? AND cc.study_year = ? AND cc.semester_number = ?
               AND cc.category = "compulsory"',
            [
                $period['semester_id'], $student['programme_id'], $student['current_year'],
                $student['curriculum_id'] ?? 0, $student['current_year'], $student['current_semester'],
            ]
        );
        $required_offering_ids = [];
        foreach ($required as $course) {
            $course_id = (int) $course['course_id'];
            if (isset($existing_course_id_map[$course_id])) {
                continue;
            }
            if (!(int) $course['has_available_offering']) {
                $errors[] = $course['code'] . ': no eligible offering is configured for this compulsory course.';
                continue;
            }

            $candidates = array_values(array_filter(
                $available_by_course[$course_id] ?? [],
                static fn($candidate) => $candidate['category'] === 'compulsory'
            ));
            if (!$candidates) {
                $errors[] = $course['code'] . ': no eligible offering is configured for this compulsory course.';
                continue;
            }
            $chosen = $candidates[0];
            foreach ($candidates as $candidate) {
                if ($candidate['max_capacity'] === null
                    || (int) $candidate['enrolled_count'] < (int) $candidate['max_capacity']) {
                    $chosen = $candidate;
                    break;
                }
            }
            $required_offering_ids[] = (int) $chosen['offering_id'];
        }

        $priorities = array_intersect_key($priorities, array_fill_keys($selected_offering_ids, true));
        if (count($priorities) !== count($selected_offering_ids)) {
            throw new EnrolmentValidationException('Assign a priority to every selected elective. Priority 1 is your first choice.');
        }
        $priority_values = array_values($priorities);
        sort($priority_values);
        if ($priority_values && $priority_values !== range(1, count($priority_values))) {
            throw new EnrolmentValidationException('Use each elective priority once, starting with priority 1.');
        }
        if (!$selected_offering_ids && !$required_offering_ids) {
            $errors[] = 'Select at least one elective course.';
        }

        $all_offering_ids = array_values(array_unique(array_merge($required_offering_ids, $selected_offering_ids)));
        $offering_map = [];
        if ($all_offering_ids) {
            $marks = implode(',', array_fill(0, count($all_offering_ids), '?'));
            foreach (db_all(
                'SELECT co.id AS offering_id,co.course_id,co.max_capacity,co.semester_id,
                        co.status AS offering_status,c.code,c.name,c.credit_units
                 FROM course_offerings co
                 JOIN courses c ON c.id=co.course_id
                 WHERE co.id IN (' . $marks . ')
                 ORDER BY co.id FOR UPDATE',
                $all_offering_ids
            ) as $row) {
                $offering_map[(int) $row['offering_id']] = $row;
            }
        }
        $required_course_ids = array_fill_keys(
            array_map(static fn($course) => (int) $course['course_id'], $required),
            true
        );
        foreach ($selected_offering_ids as $offering_id) {
            $row = $offering_map[$offering_id] ?? null;
            if ($row && isset($required_course_ids[(int) $row['course_id']])) {
                throw new EnrolmentValidationException('Compulsory course units are included automatically and cannot be ranked as electives.');
            }
        }

        $ordered_elective_ids = $selected_offering_ids;
        usort(
            $ordered_elective_ids,
            static fn($left, $right) => $priorities[$left] <=> $priorities[$right]
        );
        $ordered_offering_ids = array_merge($required_offering_ids, $ordered_elective_ids);
        $allocated_course_ids = $existing_course_id_map;
        $allocations = [];
        $items = [];

        foreach ($ordered_offering_ids as $offering_id) {
            $row = $offering_map[$offering_id] ?? null;
            if (!$row) {
                $errors[] = 'One selected course offering is no longer available.';
                continue;
            }
            $is_compulsory = in_array($offering_id, $required_offering_ids, true);
            $priority = $is_compulsory ? 0 : $priorities[$offering_id];
            $messages = [];

            if ((int) $row['semester_id'] !== (int) $period['semester_id'] || $row['offering_status'] !== 'active') {
                $messages[] = 'This course is not active in the current semester.';
            }
            $curriculum_course = $student['curriculum_id']
                ? db_one(
                    'SELECT category FROM curriculum_courses
                     WHERE curriculum_id=? AND course_id=? AND study_year=? AND semester_number=?',
                    [$student['curriculum_id'], $row['course_id'], $student['current_year'], $student['current_semester']]
                )
                : null;
            if (!$curriculum_course) {
                $messages[] = 'This course is not in your current curriculum year and semester.';
            } elseif (($is_compulsory && $curriculum_course['category'] !== 'compulsory')
                || (!$is_compulsory && $curriculum_course['category'] !== 'elective')) {
                $messages[] = $is_compulsory
                    ? 'This compulsory course is no longer configured in your curriculum.'
                    : 'Only elective courses can be ranked.';
            }
            if (!db_one(
                'SELECT id FROM offering_programmes
                 WHERE offering_id=? AND programme_id=? AND (study_year IS NULL OR study_year=?)',
                [$offering_id, $student['programme_id'], $student['current_year']]
            )) {
                $messages[] = 'This offering is not available to your programme and study year.';
            }
            if (isset($allocated_course_ids[(int) $row['course_id']])) {
                $messages[] = 'You are already enrolled in this course or a higher-priority offering was allocated.';
            }
            if (!course_prerequisites_met($student_id, (int) $row['course_id'])) {
                $messages[] = 'Required prerequisite courses have not been passed.';
            }

            if ($messages) {
                $items[$offering_id] = [
                    'status' => 'failed',
                    'message' => implode(' ', $messages),
                    'course' => $row,
                    'priority' => $priority,
                ];
                if ($is_compulsory) {
                    $errors = array_merge($errors, array_map(
                        static fn($message) => $row['code'] . ': ' . $message,
                        $messages
                    ));
                }
                continue;
            }

            if ($row['max_capacity'] !== null) {
                $locked_enrolments = db_all(
                    'SELECT id FROM enrolments
                     WHERE offering_id=? AND status="enrolled" FOR UPDATE',
                    [$offering_id]
                );
                if (count($locked_enrolments) >= (int) $row['max_capacity']) {
                    $message = 'Skipped because this course offering is full.';
                    $items[$offering_id] = [
                        'status' => 'failed',
                        'message' => $message,
                        'course' => $row,
                        'priority' => $priority,
                    ];
                    if ($is_compulsory) {
                        $errors[] = $row['code'] . ': ' . $message;
                    }
                    continue;
                }
            }

            $course_credits = (float) $row['credit_units'];
            if ($credit_units + $course_credits > (float) $period['maximum_credit_units']) {
                $message = $is_compulsory
                    ? 'The compulsory course exceeds the maximum credit-unit limit.'
                    : 'Skipped because higher-priority courses and existing enrolments use the available credit limit.';
                $items[$offering_id] = [
                    'status' => 'failed',
                    'message' => $message,
                    'course' => $row,
                    'priority' => $priority,
                ];
                if ($is_compulsory) {
                    $errors[] = $row['code'] . ': ' . $message;
                }
                continue;
            }

            $items[$offering_id] = [
                'status' => 'passed',
                'message' => 'Allocated in priority order.',
                'course' => $row,
                'priority' => $priority,
            ];
            $allocations[$offering_id] = [
                'course' => $row,
                'is_retake' => is_repeat_course($student_id, (int) $row['course_id'], (int) $period['semester_id']),
            ];
            $allocated_course_ids[(int) $row['course_id']] = true;
            $credit_units += $course_credits;
        }

        foreach ($required as $course) {
            $course_id = (int) $course['course_id'];
            if (!(int) $course['has_available_offering'] || isset($existing_course_id_map[$course_id])) {
                continue;
            }
            if (!isset($allocated_course_ids[$course_id])) {
                $errors[] = $course['code'] . ': compulsory course could not be allocated.';
            }
        }
        if ($credit_units < (float) $period['minimum_credit_units']) {
            $errors[] = 'The allocated courses do not meet the minimum credit-unit requirement.';
        }
        if ($credit_units > (float) $period['maximum_credit_units']) {
            $errors[] = 'The current and allocated courses exceed the maximum credit-unit limit.';
        }

        $passed = !$errors;
        if (!$passed) {
            foreach ($items as &$item) {
                if ($item['status'] === 'passed') {
                    $item['status'] = 'failed';
                    $item['message'] .= ' No courses were confirmed because the overall enrolment did not meet its requirements.';
                }
            }
            unset($item);
        }
        $submission_message = $passed
            ? (count(array_filter($items, static fn($item) => $item['status'] === 'failed'))
                ? 'Eligible course units were allocated in priority order. Some choices were skipped; see their details below.'
                : 'All selected course units were allocated in priority order.')
            : implode("\n", array_unique($errors));
        $reference = 'ENR-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(4)));
        db_run(
            'INSERT INTO enrolment_submissions
             (student_id, semester_id, submission_reference, idempotency_key, validation_status,
              submission_status, validation_message, total_credit_units)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            [
                $student_id, $period['semester_id'], $reference, $idempotency_key,
                $passed ? 'passed' : 'failed', $passed ? 'confirmed' : 'rejected',
                $submission_message,
                $passed ? $credit_units : $initial_credit_units,
            ]
        );
        $submission_id = (int) $pdo->lastInsertId();

        foreach ($items as $offering_id => $item) {
            db_run(
                'INSERT INTO enrolment_submission_items
                 (submission_id,offering_id,selection_priority,validation_status,validation_message)
                 VALUES (?,?,?,?,?)',
                [$submission_id, $offering_id, $item['priority'], $item['status'], substr($item['message'], 0, 500)]
            );
            if ($passed && $item['status'] === 'passed') {
                $allocation = $allocations[$offering_id];
                db_run(
                    'INSERT INTO enrolments
                     (student_id, offering_id, submission_id, is_retake, status, enrolment_date)
                     VALUES (?, ?, ?, ?, "enrolled", NOW())',
                    [$student_id, $offering_id, $submission_id, $allocation['is_retake'] ? 1 : 0]
                );
                $enrolment_id = (int) $pdo->lastInsertId();
                db_run(
                    'INSERT INTO enrolment_history
                     (enrolment_id, student_id, offering_id, action, reason, performed_by)
                     VALUES (?, ?, ?, "confirmed", ?, ?)',
                    [$enrolment_id, $student_id, $offering_id, 'Student enrolment submission ' . $reference, $actor_id]
                );
            }
        }

        audit_log($actor_id, $passed ? 'enrolment_confirmed' : 'enrolment_rejected', $reference);
        $pdo->commit();
        return $reference;
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $error;
    }
}
