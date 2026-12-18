<?php

/** Return all configured risk settings. */
function get_risk_settings(): array
{
    $rows = db_all('SELECT setting_key, setting_value FROM risk_settings');
    $settings = [];
    foreach ($rows as $row) {
        $settings[$row['setting_key']] = (float) $row['setting_value'];
    }
    return $settings;
}

/** Return raw values for the available risk indicators. */
function get_student_indicators(int $student_id, int $semester_id): array
{
    $settings = get_risk_settings();
    $attendance = db_one(
        'SELECT COUNT(*) AS total,
         SUM(ar.status="present") AS present, SUM(ar.status="late") AS late
         FROM attendance_records ar
         JOIN attendance_sessions ats ON ats.id=ar.session_id
         JOIN enrolments e ON e.id=ar.enrolment_id
         JOIN course_offerings co ON co.id=e.offering_id
         WHERE e.student_id=? AND co.semester_id=?',
        [$student_id,$semester_id]
    );
    $attendance_pct = null;
    if ($attendance && (int)$attendance['total'] > 0) {
        $attendance_pct = ((int)$attendance['present'] + 0.5 * (int)$attendance['late']) / (int)$attendance['total'] * 100;
    }

    $coursework = db_one(
        'SELECT SUM(am.marks_obtained/a.max_marks*allocation.allocation_weight) AS weighted,
         SUM(allocation.allocation_weight) AS weight
         FROM assessment_marks am
         JOIN assessments a ON a.id=am.assessment_id
         JOIN assessment_component_allocations allocation
           ON allocation.assessment_id=a.id AND allocation.structure_id=am.structure_id
         JOIN enrolments e ON e.id=am.enrolment_id
         JOIN course_offerings co ON co.id=e.offering_id
         WHERE e.student_id=? AND co.semester_id=? AND a.component_type="coursework"
           AND am.status IN ("marked","confirmed_zero") AND am.approval_status="published"
           AND am.marks_obtained IS NOT NULL',
        [$student_id,$semester_id]
    );
    $coursework_avg = null;
    if ($coursework && (float)$coursework['weight'] > 0) {
        $coursework_avg = (float)$coursework['weighted'] / (float)$coursework['weight'] * 100;
    }

    $recent = db_all(
        'SELECT (am.marks_obtained/a.max_marks*100) AS mark
         FROM assessment_marks am
         JOIN assessments a ON a.id=am.assessment_id
         JOIN enrolments e ON e.id=am.enrolment_id
         JOIN course_offerings co ON co.id=e.offering_id
         WHERE e.student_id=? AND co.semester_id=? AND a.component_type="coursework"
           AND am.status IN ("marked","confirmed_zero") AND am.approval_status="published"
           AND am.marks_obtained IS NOT NULL
         ORDER BY am.entered_at DESC LIMIT 6',
        [$student_id,$semester_id]
    );
    $trend_drop = null;
    if (count($recent) >= 4) {
        $latest = array_slice($recent, 0, 2);
        $earlier = array_slice($recent, 2);
        $latest_avg = array_sum(array_column($latest,'mark')) / 2;
        $earlier_avg = array_sum(array_column($earlier,'mark')) / count($earlier);
        $trend_drop = max(0, $earlier_avg - $latest_avg);
    }

    $cgpa = function_exists('calculate_cgpa') ? calculate_cgpa($student_id) : null;
    $missed = db_one(
        'SELECT SUM(am.status="missed") AS missed, COUNT(am.id) AS total
         FROM assessment_marks am
         JOIN assessments a ON a.id=am.assessment_id
         JOIN enrolments e ON e.id=am.enrolment_id
         JOIN course_offerings co ON co.id=e.offering_id
         WHERE e.student_id=? AND co.semester_id=? AND am.approval_status="published"',
        [$student_id,$semester_id]
    );
    $missed_count = null;
    if ($missed && (int)$missed['total'] > 0) {
        $missed_count = [(int)$missed['missed'], (int)$missed['total']];
    }

    $failed = db_one(
        'SELECT COUNT(DISTINCT c.id) AS count
         FROM enrolments e
         JOIN course_offerings co ON co.id=e.offering_id
         JOIN courses c ON c.id=co.course_id
         LEFT JOIN results r ON r.enrolment_id=e.id
         WHERE e.student_id=? AND (e.is_retake=1 OR (r.status="approved" AND r.final_mark < ?))',
        [$student_id,(float)$settings['pass_mark']]
    );
    $failed_count = (int)($failed['count'] ?? 0);

    return [
        'attendance' => $attendance_pct,
        'coursework' => $coursework_avg,
        'trend' => $trend_drop,
        'cgpa' => $cgpa,
        'missed' => $missed_count,
        'failed' => $failed_count,
    ];
}

/** Return the configured risk level for a score. */
function classify_risk(float $score): array
{
    $level=db_one('SELECT * FROM risk_levels WHERE min_score<=? AND max_score>=? ORDER BY sort_order LIMIT 1',[$score,$score]);
    return $level ?: ['name'=>'Low','colour'=>'#5a0036'];
}

/** Explain one risk factor in plain language. */
function explain_factor(string $key, $raw, float $sub): string
{
    if ($raw === null) {
        return 'No data is available for this indicator, so it was not used.';
    }
    if ($key==='attendance') return 'Attendance is ' . round((float)$raw,1) . '%, below the required level.';
    if ($key==='coursework') return 'Average coursework mark is ' . round((float)$raw,1) . '%.';
    if ($key==='trend') return 'Marks dropped by ' . round((float)$raw,1) . ' points across recent assessments.';
    if ($key==='cgpa') return 'CGPA of ' . number_format((float)$raw,2) . ' is below the warning level.';
    if ($key==='missed') return $raw[0] . ' of ' . $raw[1] . ' assessments were missed.';
    if ($key==='failed') return $raw . ' failed or retaken courses were found.';
    return 'This indicator contributed ' . round($sub,1) . ' risk points.';
}

/** Insert a risk alert and notifications when thresholds require it. */
function create_alert_if_needed(int $student_id, int $assessment_id): void
{
    $assessment=latest_risk($student_id);
    $settings=get_risk_settings();
    if (!$assessment || (float)$assessment['risk_score']<(float)$settings['alert_min_score']) return;
    $open=db_one('SELECT id FROM alerts WHERE student_id=? AND level=? AND status="open"',[$student_id,$assessment['risk_level']]);
    if ($open) return;
    db_run('INSERT INTO alerts (student_id,assessment_id,level,message,status) VALUES (?,?,?,?, "open")',
        [$student_id,$assessment_id,$assessment['risk_level'],'Your risk level is '.$assessment['risk_level'].'. Open My Risk to see why.']);
    $alert_id=(int)db()->lastInsertId();
    db_run('INSERT INTO notifications (user_id,message,link) VALUES (?,?,?)',
        [$student_id,'Your academic risk level is '.$assessment['risk_level'],'/student/risk.php']);
    $advisor=db_one('SELECT advisor_id FROM students WHERE id=?',[$student_id]);
    if($advisor && $advisor['advisor_id']){
        db_run('INSERT INTO notifications (user_id,message,link) VALUES (?,?,?)',
            [$advisor['advisor_id'],'A student assigned to you has '.$assessment['risk_level'].' risk','/advisor/student.php?id='.$student_id]);
    }
}

/** Calculate and save a new immutable risk assessment. */
function calculate_risk(int $student_id, string $trigger='manual'): int
{
    require_once __DIR__.'/grading.php';
    $semester=db_one('SELECT * FROM semesters WHERE is_current=1 LIMIT 1');
    if(!$semester) throw new RuntimeException('No current semester configured');
    $semester_id=(int)$semester['id'];
    $settings=get_risk_settings();
    $indicators=get_student_indicators($student_id,$semester_id);
    $subscores=[];
    $attendance=$indicators['attendance'];
    $subscores['attendance']=$attendance===null?null:clamp((($settings['min_attendance_pct']-$attendance)/$settings['min_attendance_pct'])*100*2,0,100);
    $coursework=$indicators['coursework'];
    $subscores['coursework']=$coursework===null?null:clamp((($settings['pass_mark']-$coursework)/$settings['pass_mark'])*100,0,100);
    $trend=$indicators['trend'];
    $subscores['trend']=$trend===null?null:clamp($trend*4,0,100);
    $cgpa=$indicators['cgpa'];
    if($cgpa===null){$subscores['cgpa']=null;}
    elseif($cgpa>=($settings['cgpa_warning'])){$subscores['cgpa']=0;}
    elseif($cgpa>=($settings['cgpa_probation'])){$subscores['cgpa']=50;}
    else{$subscores['cgpa']=100;}
    $missed=$indicators['missed'];
    $subscores['missed']=$missed===null?null:clamp($missed[0]/$missed[1]*100*2,0,100);
    $failed=$indicators['failed'];
    $subscores['failed']=clamp($failed*33,0,100);

    $weights=['attendance'=>(float)$settings['w_attendance'],'coursework'=>(float)$settings['w_coursework'],'trend'=>(float)$settings['w_trend'],'cgpa'=>(float)$settings['w_cgpa'],'missed'=>(float)$settings['w_missed'],'failed'=>(float)$settings['w_failed']];
    $available=array_filter(array_keys($subscores),fn($key)=>$subscores[$key]!==null);
    $weight_sum=array_sum(array_map(fn($key)=>$weights[$key],$available));
    $contributions=[];$above40=0;
    foreach($available as $key){
        $effective=$weights[$key]/$weight_sum*100;
        $contribution=min((float)$subscores[$key]*$effective/100,(float)$settings['max_single_contribution']);
        $contributions[$key]=$contribution;if($subscores[$key]>40)$above40++;
    }
    $score=round(array_sum($contributions),2);
    if($above40<2 && $score>49.99)$score=49.99;
    $level=classify_risk($score);
    $history=risk_history($student_id);
    $projected=null;$projected_level=null;
    if(count($history)>=2){
        $latest=(float)$history[0]['risk_score'];$older=(float)$history[1]['risk_score'];$projected=clamp($score+($latest-$older),0,100);
        $projected_level=classify_risk($projected)['name'];
    }
    db_run('INSERT INTO risk_assessments (student_id,semester_id,risk_score,risk_level,projected_score,projected_level,confidence,trigger_event) VALUES (?,?,?,?,?,?,?,?)',
        [$student_id,$semester_id,$score,$level['name'],$projected,$projected_level,$weight_sum,$trigger]);
    $assessment_id=(int)db()->lastInsertId();
    foreach($available as $key){
        db_run('INSERT INTO risk_factors (assessment_id,factor_key,raw_value,sub_score,weight,contribution,message) VALUES (?,?,?,?,?,?,?)',
            [$assessment_id,$key,raw_value_for_factor($indicators[$key]),$subscores[$key],$weights[$key],$contributions[$key],explain_factor($key,$indicators[$key],$subscores[$key])]);
    }
    create_alert_if_needed($student_id,$assessment_id);
    return $assessment_id;
}

/** Clamp a number to an inclusive range. */
function clamp(float $value,float $min,float $max):float{return max($min,min($max,$value));}

/** Format a raw factor for storage. */
function raw_value_for_factor($value):?string
{
    if(is_array($value))return $value[0].' of '.$value[1];
    if($value===null)return null;return (string)round((float)$value,2);
}

/** Recalculate every active student. */
function recalculate_all(string $trigger):int
{
    $count=0;foreach(db_all('SELECT s.id FROM students s JOIN users u ON u.id=s.user_id WHERE u.status="active"') as $student){calculate_risk((int)$student['id'],$trigger);$count++;}return $count;
}

/** Return the latest assessment. */
function latest_risk(int $student_id):?array{return db_one('SELECT * FROM risk_assessments WHERE student_id=? ORDER BY calculated_at DESC,id DESC LIMIT 1',[$student_id]);}

/** Return all assessments, oldest to newest. */
function risk_history(int $student_id):array{return db_all('SELECT * FROM risk_assessments WHERE student_id=? ORDER BY calculated_at DESC,id DESC',[$student_id]);}
