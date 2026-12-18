<?php

/** Return the active grading scale. */
function get_active_scale(): array
{
    return db_one('SELECT * FROM grading_scales WHERE is_active=1 LIMIT 1') ?? [];
}

/** Convert a mark to its configured grade. */
function mark_to_grade(float $mark): array
{
    $scale = get_active_scale();
    if (!$scale) {
        return ['letter' => '', 'point' => 0.0];
    }
    $band = db_one(
        'SELECT * FROM grade_bands WHERE scale_id=? AND min_mark<=? AND max_mark>=? LIMIT 1',
        [$scale['id'], $mark, $mark]
    );
    return $band
        ? ['letter' => $band['grade_letter'], 'point' => (float) $band['grade_point']]
        : ['letter' => 'F', 'point' => 0.0];
}

/** Calculate the final result when both coursework and exam marks are available. */
function calculate_final_result(?float $coursework_mark, ?float $exam_mark): array
{
    if ($coursework_mark === null || $exam_mark === null) {
        return ['final_mark' => null, 'grade' => null, 'grade_point' => null];
    }

    $final_mark = $coursework_mark + $exam_mark;
    $grade = mark_to_grade($final_mark);
    return [
        'final_mark' => $final_mark,
        'grade' => $grade['letter'],
        'grade_point' => $grade['point'],
    ];
}

/** Calculate credit-weighted GPA for one semester using approved results. */
function calculate_gpa(int $student_id, int $semester_id): ?float
{
    $row = db_one(
        'SELECT SUM(r.grade_point*c.credit_units) AS points, SUM(c.credit_units) AS credits
         FROM results r
         JOIN enrolments e ON e.id=r.enrolment_id
         JOIN course_offerings co ON co.id=e.offering_id
         JOIN courses c ON c.id=co.course_id
         WHERE e.student_id=? AND co.semester_id=? AND r.status="approved" AND r.published_at IS NOT NULL',
        [$student_id, $semester_id]
    );
    if (!$row || !$row['credits']) {
        return null;
    }
    return round((float) $row['points'] / (float) $row['credits'], 2);
}

/** Calculate lifetime CGPA with the latest approved attempt for retaken courses. */
function calculate_cgpa(int $student_id): ?float
{
    $recognized_attempts = db_all(
        'SELECT ca.final_mark,ca.grade_point,c.credit_units
         FROM course_attempts ca
         JOIN courses c ON c.id=ca.course_id
         WHERE ca.student_id=? AND ca.is_recognized_for_cgpa=1
           AND ca.approval_status="published"',
        [$student_id]
    );
    if ($recognized_attempts) {
        $points = 0.0;
        $credits = 0.0;
        foreach ($recognized_attempts as $row) {
            $points += (float) $row['grade_point'] * (float) $row['credit_units'];
            $credits += (float) $row['credit_units'];
        }
        return $credits > 0 ? round($points / $credits, 2) : null;
    }

    $rows = db_all(
        'SELECT c.id AS course_id,c.credit_units,r.grade_point,r.id AS result_id
         FROM results r
         JOIN enrolments e ON e.id=r.enrolment_id
         JOIN course_offerings co ON co.id=e.offering_id
         JOIN courses c ON c.id=co.course_id
         WHERE e.student_id=? AND r.status="approved" AND r.published_at IS NOT NULL
         ORDER BY r.id DESC',
        [$student_id]
    );
    $latest = [];
    foreach ($rows as $row) {
        if (!isset($latest[$row['course_id']])) {
            $latest[$row['course_id']] = $row;
        }
    }
    $points = 0.0;
    $credits = 0.0;
    foreach ($latest as $row) {
        $points += (float) $row['grade_point'] * (float) $row['credit_units'];
        $credits += (float) $row['credit_units'];
    }
    return $credits > 0 ? round($points / $credits, 2) : null;
}

/** Refresh cached GPA and CGPA summary for a student and semester. */
function refresh_summary(int $student_id, int $semester_id): void
{
    $gpa = calculate_gpa($student_id, $semester_id);
    $cgpa = calculate_cgpa($student_id);
    db_run(
        'INSERT INTO semester_summaries (student_id,semester_id,semester_gpa,cgpa) VALUES (?,?,?,?)
         ON DUPLICATE KEY UPDATE semester_gpa=VALUES(semester_gpa),cgpa=VALUES(cgpa)',
        [$student_id,$semester_id,$gpa,$cgpa]
    );
}
