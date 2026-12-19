<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/../includes/db.php';
require_once __DIR__.'/../includes/helpers.php';
require_once __DIR__.'/../includes/auth.php';
require_once __DIR__.'/../includes/spreadsheet.php';
require_role('admin');

$academic_year=trim((string)($_GET['academic_year']??''));
$semester_id=(int)($_GET['semester_id']??0);
$faculty_id=(int)($_GET['faculty_id']??0);
$programme_id=(int)($_GET['programme_id']??0);
$lecturer_id=(int)($_GET['lecturer_id']??0);
$status=trim((string)($_GET['status']??'all'));
$search=trim((string)($_GET['q']??''));
$allowed_statuses=['all','submitted','approved','returned','published','in_progress','not_started','ready_to_submit'];
if(!in_array($status,$allowed_statuses,true))$status='all';

$semesters=db_all('SELECT id,academic_year,name,is_current FROM semesters ORDER BY start_date DESC');
$academic_years=db_all('SELECT DISTINCT academic_year FROM semesters WHERE academic_year IS NOT NULL ORDER BY academic_year DESC');
$faculties=db_all('SELECT id,name FROM faculties ORDER BY name');
$programmes=db_all(
    'SELECT p.id,p.name FROM programmes p
     JOIN departments pd ON pd.id=p.department_id'.
        ($faculty_id?' WHERE p.status="active" AND pd.faculty_id=?':' WHERE p.status="active"').
     ' ORDER BY p.name',
    $faculty_id?[$faculty_id]:[]
);
$lecturers=db_all(
    'SELECT DISTINCT u.id,u.first_name,u.last_name FROM users u
     JOIN course_offerings co ON co.lecturer_id=u.id
     WHERE u.role="lecturer" ORDER BY u.last_name,u.first_name'
);

if(!$semester_id&&!array_key_exists('semester_id',$_GET)){
    $current=db_one('SELECT id FROM semesters WHERE is_current=1 ORDER BY start_date DESC LIMIT 1');
    if($current)$semester_id=(int)$current['id'];
}
if($academic_year===''&&$semester_id){
    $selected_semester=db_one('SELECT academic_year FROM semesters WHERE id=?',[$semester_id]);
    $academic_year=(string)($selected_semester['academic_year']??'');
}

if($_SERVER['REQUEST_METHOD']==='POST'){
    if(!csrf_check()){
        flash('danger','Invalid CSRF token.');
    }elseif(($_POST['action']??'')==='send_reminder'){
        $assessment_id=(int)($_POST['assessment_id']??0);
        $assessment=db_one(
            'SELECT a.id,a.title,co.id AS offering_id,co.lecturer_id,c.code,c.name AS course_name,
                    u.id AS lecturer_user_id,u.status AS lecturer_status,
                    (SELECT COUNT(*) FROM enrolments re WHERE re.offering_id=co.id AND re.status="enrolled") AS expected_count,
                    (SELECT COUNT(*) FROM assessment_marks ram JOIN enrolments re ON re.id=ram.enrolment_id
                     WHERE ram.assessment_id=a.id AND re.status="enrolled"
                       AND ram.status IN ("marked","missed","excused","exempted","confirmed_zero","cancelled")) AS entered_count,
                    (SELECT rms.status FROM assessment_mark_sheets rms
                     WHERE rms.assessment_id=a.id ORDER BY rms.version_number DESC LIMIT 1) AS sheet_status
             FROM assessments a
             JOIN course_offerings co ON co.id=a.offering_id
             JOIN courses c ON c.id=co.course_id
             JOIN users u ON u.id=co.lecturer_id
             WHERE a.id=?',
            [$assessment_id]
        );
        if(!$assessment||$assessment['lecturer_status']!=='active'){
            flash('danger','The assessment or its active lecturer could not be found.');
        }elseif((int)$assessment['entered_count']>=(int)$assessment['expected_count']
            &&$assessment['sheet_status']!=='returned'){
            flash('warning','This assessment does not currently need a marks-entry reminder.');
        }elseif(in_array($assessment['sheet_status'],['submitted','approved','published'],true)){
            flash('warning','This mark sheet is already in or has completed the approval workflow.');
        }else{
            $message='Reminder: please complete and submit marks for '.$assessment['code'].' '.$assessment['course_name'].' — '.$assessment['title'].'.';
            db_run(
                'INSERT INTO notifications (user_id,message,link) VALUES (?,?,?)',
                [(int)$assessment['lecturer_user_id'],$message,'/lecturer/marks.php?offering_id='.(int)$assessment['offering_id'].'&assessment_id='.$assessment_id]
            );
            audit_log((int)current_user()['id'],'marks_submission_reminder_sent','Reminder sent for assessment '.$assessment_id);
            flash('success','A marks-entry reminder was sent to the responsible lecturer.');
        }
    }elseif(($_POST['action']??'')==='import_marks'){
        $assessment_id=(int)($_POST['assessment_id']??0);
        $assessment=db_one(
            'SELECT a.*,co.id AS offering_id,co.lecturer_id
             FROM assessments a
             JOIN course_offerings co ON co.id=a.offering_id
             WHERE a.id=? AND a.publication_status IN ("published","closed")',
            [$assessment_id]
        );
        if(!$assessment){
            flash('danger','Assessment not found or not available for marks.');
        }elseif(!isset($_FILES['marks_file'])||$_FILES['marks_file']['error']!==UPLOAD_ERR_OK){
            flash('danger','Choose a valid CSV or XLSX marks file.');
        }elseif((int)$_FILES['marks_file']['size']>10*1024*1024){
            flash('danger','The marks file must be 10 MB or smaller.');
        }else{
            $filename=substr(basename((string)$_FILES['marks_file']['name']),0,150);
            $extension=strtolower(pathinfo($filename,PATHINFO_EXTENSION));
            try{
                if($extension==='xlsx'){
                    $input_rows=read_xlsx_rows($_FILES['marks_file']['tmp_name']);
                    $headers=array_map(static fn($header)=>strtolower(trim((string)$header)),array_keys($input_rows[0]??[]));
                    $data_rows=$input_rows;
                }elseif($extension==='csv'){
                    $handle=fopen($_FILES['marks_file']['tmp_name'],'r');
                    if($handle===false)throw new RuntimeException('The uploaded CSV file could not be read.');
                    $header=fgetcsv($handle);
                    $headers=array_map(static fn($value)=>strtolower(trim((string)$value)),$header?:[]);
                    if(isset($headers[0]))$headers[0]=preg_replace('/^\xEF\xBB\xBF/','',$headers[0]);
                    $data_rows=[];
                    while(($data=fgetcsv($handle))!==false){
                        if(count($data)===1&&trim((string)$data[0])==='')continue;
                        if(count($data)!==count($headers)){
                            fclose($handle);
                            throw new RuntimeException('Every CSV row must have the same number of columns as the header.');
                        }
                        $data_rows[]=array_combine($headers,$data);
                    }
                    fclose($handle);
                }else{
                    throw new RuntimeException('Unsupported file type. Upload an .xlsx workbook or .csv file.');
                }
                $data_rows=array_map(
                    static fn(array $row):array=>array_combine(
                        array_map(static fn($header)=>strtolower(trim((string)$header)),array_keys($row)),
                        array_values($row)
                    ),
                    $data_rows
                );
                if(count($headers)!==count(array_unique($headers))){
                    throw new RuntimeException('Column names must be unique.');
                }

                $required_headers=['registration_number','marks_obtained','assessment_status','feedback'];
                $missing_headers=array_diff($required_headers,$headers);
                if($missing_headers)throw new RuntimeException('Missing columns: '.implode(', ',$missing_headers).'.');
                if(!$data_rows)throw new RuntimeException('The marks file contains no student rows.');

                $structure=db_one(
                    'SELECT * FROM assessment_structures WHERE offering_id=? AND status="active" ORDER BY version_number DESC LIMIT 1',
                    [(int)$assessment['offering_id']]
                );
                $latest_sheet=db_one(
                    'SELECT * FROM assessment_mark_sheets WHERE assessment_id=? ORDER BY version_number DESC,id DESC LIMIT 1',
                    [$assessment_id]
                );
                $locked_mark=db_one(
                    'SELECT id FROM assessment_marks WHERE assessment_id=? AND approval_status IN ("submitted","approved","published") LIMIT 1',
                    [$assessment_id]
                );
                $allocation=db_one(
                    'SELECT COALESCE(SUM(allocation_weight),0) AS total,
                            MAX(CASE WHEN assessment_id=? THEN 1 ELSE 0 END) AS included
                     FROM assessment_component_allocations
                     WHERE structure_id=? AND component_type=?',
                    [$assessment_id,(int)($structure['id']??0),$assessment['component_type']]
                );
                $roster=db_all(
                    'SELECT e.id AS enrolment_id,s.registration_number,am.id AS mark_id,
                            am.marks_obtained AS previous_mark,am.status AS previous_status,
                            am.feedback AS previous_feedback,am.approval_status
                     FROM enrolments e
                     JOIN students s ON s.id=e.student_id
                     LEFT JOIN assessment_marks am ON am.enrolment_id=e.id AND am.assessment_id=?
                     WHERE e.offering_id=? AND e.status="enrolled"
                     ORDER BY e.id',
                    [$assessment_id,(int)$assessment['offering_id']]
                );
                if(!$structure){
                    throw new RuntimeException('This course has no active assessment structure.');
                }
                if(!empty($locked_mark)||($latest_sheet&&!in_array($latest_sheet['status'],['returned'],true))){
                    throw new RuntimeException('This assessment is already submitted or approved. Only a returned mark sheet can be re-imported.');
                }
                if(!(int)($allocation['included']??0)||abs((float)($allocation['total']??0)-100)>0.02){
                    throw new RuntimeException('The assessment component must be included in an active structure that totals 100%.');
                }
                if(!$roster){
                    throw new RuntimeException('There are no enrolled students for this assessment.');
                }
                $roster_by_registration=[];
                foreach($roster as $student_row){
                    $roster_by_registration[strtoupper(trim($student_row['registration_number']))]=$student_row;
                }
                $entries=[];
                $seen=[];
                $allowed_statuses=['marked','missed','excused','exempted','confirmed_zero','cancelled'];
                foreach($data_rows as $index=>$row){
                    $registration=strtoupper(trim((string)($row['registration_number']??'')));
                    $status_value=strtolower(trim((string)($row['assessment_status']??'')));
                    $mark_raw=trim((string)($row['marks_obtained']??''));
                    $feedback=trim((string)($row['feedback']??''));
                    $line=$index+2;
                    if($registration===''||!isset($roster_by_registration[$registration])){
                        throw new RuntimeException('Row '.$line.': registration number is missing or not enrolled in this course.');
                    }
                    if(isset($seen[$registration])){
                        throw new RuntimeException('Row '.$line.': duplicate registration number.');
                    }
                    if(!in_array($status_value,$allowed_statuses,true)){
                        throw new RuntimeException('Row '.$line.': use marked, missed, excused, exempted, confirmed_zero or cancelled.');
                    }
                    $mark=null;
                    if(in_array($status_value,['marked','confirmed_zero'],true)){
                        if($mark_raw===''||!is_numeric($mark_raw)||(float)$mark_raw<0||(float)$mark_raw>(float)$assessment['max_marks']){
                            throw new RuntimeException('Row '.$line.': mark must be between 0 and '.(float)$assessment['max_marks'].'.');
                        }
                        $mark=(float)$mark_raw;
                        if(($status_value==='confirmed_zero'&&$mark!==0.0)||($status_value==='marked'&&$mark===0.0)){
                            throw new RuntimeException('Row '.$line.': use confirmed_zero for a zero mark, with an explanation.');
                        }
                    }elseif($mark_raw!==''){
                        throw new RuntimeException('Row '.$line.': marks must be blank for this assessment status.');
                    }
                    if(in_array($status_value,['missed','excused','exempted','confirmed_zero','cancelled'],true)&&strlen($feedback)<5){
                        throw new RuntimeException('Row '.$line.': provide at least five characters of feedback for this status.');
                    }
                    $student=$roster_by_registration[$registration];
                    $entries[]=[
                        'enrolment_id'=>(int)$student['enrolment_id'],
                        'mark_id'=>$student['mark_id']?(int)$student['mark_id']:null,
                        'previous_mark'=>$student['previous_mark'],
                        'previous_status'=>$student['previous_status'],
                        'previous_feedback'=>$student['previous_feedback'],
                        'mark'=>$mark,
                        'status'=>$status_value,
                        'feedback'=>$feedback?:null,
                    ];
                    $seen[$registration]=true;
                }
                if(count($seen)!==count($roster)){
                    throw new RuntimeException('The file must contain exactly one row for every enrolled student.');
                }
                $approvers=db_all(
                    'SELECT id FROM users
                     WHERE role="academic_registrar" AND status="active" AND can_approve_marks=1 AND id<>?',
                    [(int)current_user()['id']]
                );
                if(!$approvers){
                    throw new RuntimeException('A different active academic approver must be assigned before importing marks.');
                }

                db()->beginTransaction();
                $version=(int)db_one(
                    'SELECT COALESCE(MAX(version_number),0)+1 AS version FROM assessment_mark_sheets WHERE assessment_id=?',
                    [$assessment_id]
                )['version'];
                db_run(
                    'INSERT INTO assessment_mark_sheets (assessment_id,structure_id,version_number,status,submitted_by)
                     VALUES (?,?,?,"submitted",?)',
                    [$assessment_id,(int)$structure['id'],$version,(int)current_user()['id']]
                );
                $sheet_id=(int)db()->lastInsertId();
                foreach($entries as $entry){
                    $previous_mark=$entry['previous_mark'];
                    $mark_changed=($previous_mark===null&&$entry['mark']!==null)
                        ||($previous_mark!==null&&($entry['mark']===null||(float)$previous_mark!==(float)$entry['mark']));
                    if($entry['mark_id']&&(
                        $entry['previous_status']!==$entry['status']
                        ||$mark_changed
                        ||$entry['previous_feedback']!==$entry['feedback']
                    )){
                        db_run(
                            'INSERT INTO assessment_mark_changes
                                (assessment_mark_id,previous_mark,new_mark,previous_status,new_status,change_reason,changed_by)
                             VALUES (?,?,?,?,?,?,?)',
                            [
                                $entry['mark_id'],$entry['previous_mark'],$entry['mark'],
                                $entry['previous_status'],$entry['status'],
                                'Imported from '.$filename,(int)current_user()['id']
                            ]
                        );
                    }
                    db_run(
                        'INSERT INTO assessment_marks
                            (assessment_id,enrolment_id,structure_id,marks_obtained,status,approval_status,feedback,entered_by,entered_at)
                         VALUES (?,?,?,?,?,"submitted",?,?,CURRENT_TIMESTAMP)
                         ON DUPLICATE KEY UPDATE structure_id=VALUES(structure_id),
                            marks_obtained=VALUES(marks_obtained),status=VALUES(status),
                            approval_status="submitted",feedback=VALUES(feedback),
                            entered_by=VALUES(entered_by),entered_at=CURRENT_TIMESTAMP',
                        [
                            $assessment_id,$entry['enrolment_id'],(int)$structure['id'],$entry['mark'],
                            $entry['status'],$entry['feedback'],(int)current_user()['id']
                        ]
                    );
                    db_run(
                        'INSERT INTO assessment_mark_sheet_items
                            (mark_sheet_id,enrolment_id,marks_obtained,assessment_status,feedback)
                         VALUES (?,?,?,?,?)',
                        [$sheet_id,$entry['enrolment_id'],$entry['mark'],$entry['status'],$entry['feedback']]
                    );
                }
                db_run(
                    'INSERT INTO import_batches (type,filename,total_rows,saved_rows,failed_rows,user_id)
                     VALUES ("Marks",?,?,?,0,?)',
                    [$filename,count($entries),count($entries),(int)current_user()['id']]
                );
                foreach($approvers as $approver){
                    db_run(
                        'INSERT INTO notifications (user_id,message,link) VALUES (?,?,?)',
                        [(int)$approver['id'],'Imported marks are awaiting academic approval for '.$assessment['title'],'/admin/approvals.php?sheet_id='.$sheet_id]
                    );
                }
                audit_log((int)current_user()['id'],'assessment_marks_imported','Imported '.$filename.' as mark sheet '.$sheet_id.' for assessment '.$assessment_id);
                db()->commit();
                flash('success','Marks imported as a submitted mark sheet. Another authorized approver must review it before publication.');
            }catch(Throwable $error){
                if(db()->inTransaction())db()->rollBack();
                error_log($error->getMessage());
                flash('danger',$error instanceof RuntimeException?$error->getMessage():'Unable to import marks. No changes were saved.');
            }
        }
    }else{
        flash('danger','Invalid marks-management action.');
    }
    $redirect_params=$_GET;
    redirect('/admin/marks.php'.($redirect_params?'?'.http_build_query($redirect_params):''));
}

$conditions=['a.publication_status IN ("published","closed")'];
$params=[];
if($semester_id){$conditions[]='co.semester_id=?';$params[]=$semester_id;}
if($academic_year!==''){$conditions[]='se.academic_year=?';$params[]=$academic_year;}
if($faculty_id){$conditions[]='d.faculty_id=?';$params[]=$faculty_id;}
if($programme_id){
    $conditions[]='EXISTS (
        SELECT 1 FROM enrolments pe JOIN students ps ON ps.id=pe.student_id
        WHERE pe.offering_id=co.id AND pe.status="enrolled" AND ps.programme_id=?
    )';
    $params[]=$programme_id;
}
if($lecturer_id){$conditions[]='co.lecturer_id=?';$params[]=$lecturer_id;}
if($search!==''){
    $term='%'.$search.'%';
    $conditions[]='(
        c.code LIKE ? OR c.name LIKE ? OR a.title LIKE ?
        OR CONCAT(lecturer.first_name," ",lecturer.last_name) LIKE ?
        OR EXISTS (
            SELECT 1 FROM enrolments searche JOIN students searchs ON searchs.id=searche.student_id
            JOIN users searchu ON searchu.id=searchs.user_id
            WHERE searche.offering_id=co.id AND searche.status="enrolled"
            AND (searchs.student_number LIKE ? OR searchs.registration_number LIKE ?
                 OR CONCAT(searchu.first_name," ",searchu.last_name) LIKE ?)
        )
    )';
    array_push($params,$term,$term,$term,$term,$term,$term,$term);
}
$latest_sheet='
 LEFT JOIN (
     SELECT sheet.*
     FROM assessment_mark_sheets sheet
     JOIN (
         SELECT assessment_id,MAX(version_number) AS version_number
         FROM assessment_mark_sheets GROUP BY assessment_id
     ) latest ON latest.assessment_id=sheet.assessment_id
             AND latest.version_number=sheet.version_number
 ) latest_sheet ON latest_sheet.assessment_id=a.id
 LEFT JOIN users submitter ON submitter.id=latest_sheet.submitted_by';
$programme_roster_filter=$programme_id?' AND scope_student.programme_id='.(int)$programme_id:'';
$programme_entry_filter=$programme_id?' AND entry_student.programme_id='.(int)$programme_id:'';
$expected_count_query='(
    SELECT COUNT(*) FROM enrolments expected_enrolment
    JOIN students scope_student ON scope_student.id=expected_enrolment.student_id
    WHERE expected_enrolment.offering_id=co.id AND expected_enrolment.status="enrolled"'
    .$programme_roster_filter.'
 )';
$entered_count_query='(
    SELECT COUNT(*) FROM assessment_marks entry_mark
    JOIN enrolments entry_enrolment ON entry_enrolment.id=entry_mark.enrolment_id
    JOIN students entry_student ON entry_student.id=entry_enrolment.student_id
    WHERE entry_mark.assessment_id=a.id AND entry_enrolment.offering_id=co.id
      AND entry_enrolment.status="enrolled"
      AND entry_mark.status IN ("marked","missed","excused","exempted","confirmed_zero","cancelled")'
    .$programme_entry_filter.'
 )';
$source='
 FROM assessments a
 JOIN course_offerings co ON co.id=a.offering_id
 JOIN courses c ON c.id=co.course_id
 JOIN semesters se ON se.id=co.semester_id
 LEFT JOIN departments d ON d.id=c.department_id
 LEFT JOIN faculties f ON f.id=d.faculty_id
 JOIN users lecturer ON lecturer.id=co.lecturer_id'
.$latest_sheet;
$where=' WHERE '.implode(' AND ',$conditions);
$all_rows=db_all(
    'SELECT a.id AS assessment_id,a.title,a.type,a.max_marks,a.publication_status,
            co.id AS offering_id,c.code,c.name AS course_name,se.id AS semester_id,
            se.academic_year,se.name AS semester_name,f.name AS faculty_name,
            lecturer.id AS lecturer_id,lecturer.first_name AS lecturer_first,lecturer.last_name AS lecturer_last,
            latest_sheet.id AS sheet_id,latest_sheet.version_number,latest_sheet.status AS sheet_status,
            latest_sheet.submitted_at,latest_sheet.reviewed_at,latest_sheet.review_comment,
            submitter.first_name AS submitter_first,submitter.last_name AS submitter_last,
            '.$expected_count_query.' AS expected_count,
            '.$entered_count_query.' AS entered_count'
    .$source.$where.' ORDER BY se.start_date DESC,c.code,a.title',
    $params
);
foreach($all_rows as &$row){
    $expected=(int)$row['expected_count'];
    $entered=(int)$row['entered_count'];
    if($row['sheet_status']!==null){
        $row['tracking_status']=$row['sheet_status'];
    }elseif($entered===0){
        $row['tracking_status']='not_started';
    }elseif($entered>=$expected){
        $row['tracking_status']='ready_to_submit';
    }else{
        $row['tracking_status']='in_progress';
    }
    $row['completion_percent']=$expected>0?min(100,round($entered/$expected*100)):0;
}
unset($row);

$expected_total=0;$entered_total=0;$awaiting_approval=0;
foreach($all_rows as $row){
    $expected_total+=(int)$row['expected_count'];
    $entered_total+=(int)$row['entered_count'];
    if($row['sheet_status']==='submitted')$awaiting_approval++;
}
$incomplete_total=max(0,$expected_total-$entered_total);
$completion_percent=$expected_total>0?round($entered_total/$expected_total*100,1):0;
$rows=$status==='all'
    ? $all_rows
    : array_values(array_filter($all_rows,static fn(array $row):bool=>$row['tracking_status']===$status));

$selected_assessment_id=(int)($_GET['assessment_id']??0);
$selected_row=null;
foreach($all_rows as $row){
    if((int)$row['assessment_id']===$selected_assessment_id){
        $selected_row=$row;
        break;
    }
}
$detail_query_params=[$selected_assessment_id,(int)($selected_row['offering_id']??0)];
$detail_query='SELECT e.id AS enrolment_id,s.student_number,s.registration_number,u.first_name,u.last_name,
        am.marks_obtained,am.status AS mark_status,am.approval_status,am.entered_at,
        marker.first_name AS marker_first,marker.last_name AS marker_last
     FROM enrolments e
     JOIN students s ON s.id=e.student_id
     JOIN users u ON u.id=s.user_id
     LEFT JOIN assessment_marks am ON am.enrolment_id=e.id AND am.assessment_id=?
     LEFT JOIN users marker ON marker.id=am.entered_by
     WHERE e.offering_id=? AND e.status="enrolled"';
if($programme_id){
    $detail_query.=' AND s.programme_id=?';
    $detail_query_params[]=$programme_id;
}
$detail_query.=' ORDER BY u.last_name,u.first_name';
$detail_rows=$selected_row?db_all($detail_query,$detail_query_params):[];

if(($_GET['export']??'')==='marks_template'&&$selected_row){
    $template_rows=db_all(
        'SELECT s.registration_number
         FROM enrolments e JOIN students s ON s.id=e.student_id
         WHERE e.offering_id=? AND e.status="enrolled"
         ORDER BY s.registration_number',
        [(int)$selected_row['offering_id']]
    );
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="edualert-marks-template-assessment-'.(int)$selected_assessment_id.'.csv"');
    $output=fopen('php://output','w');
    fputcsv($output,['registration_number','marks_obtained','assessment_status','feedback']);
    foreach($template_rows as $student_row){
        fputcsv($output,[$student_row['registration_number'],'','','']);
    }
    fclose($output);
    exit;
}

if(($_GET['export']??'')==='csv'){
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="edualert-marks-monitoring.csv"');
    $output=fopen('php://output','w');
    fputcsv($output,['Academic Year','Semester','Faculty','Course Code','Course','Assessment','Type','Lecturer','Expected','Entered','Latest Submission Status','Submitted At','Completion']);
    foreach($rows as $row){
        fputcsv($output,[
            $row['academic_year'],$row['semester_name'],$row['faculty_name'],$row['code'],$row['course_name'],
            $row['title'],$row['type'],$row['lecturer_first'].' '.$row['lecturer_last'],
            $row['expected_count'],$row['entered_count'],$row['sheet_status']??$row['tracking_status'],
            $row['submitted_at'],$row['completion_percent'].'%'
        ]);
    }
    fclose($output);
    exit;
}

$activity=db_all(
    'SELECT al.action,al.details,al.created_at,u.first_name,u.last_name
     FROM audit_logs al LEFT JOIN users u ON u.id=al.user_id
     WHERE al.action LIKE "%mark%" OR al.action LIKE "%assessment_mark_sheet%"
     ORDER BY al.created_at DESC LIMIT 6'
);
$export_params=$_GET;$export_params['export']='csv';$export_url='?'.http_build_query($export_params);
$page_title='Marks Management';
include __DIR__.'/../includes/header.php';
include __DIR__.'/../includes/sidebar.php';
?>
<style>
.admin-marks-topbar{background:var(--maroon);color:#fff;border-bottom-color:var(--maroon-dark)}
.admin-marks-page{max-width:1500px;margin:0 auto}
.admin-marks-heading{display:flex;align-items:center;justify-content:space-between;gap:18px;margin-bottom:14px}
.admin-marks-heading h1{color:var(--maroon)}
.admin-marks-heading p{font-size:12px}
.admin-marks-actions{flex-wrap:wrap}
.admin-marks-filters{display:grid;grid-template-columns:minmax(135px,.8fr) minmax(135px,.8fr) minmax(155px,.9fr) minmax(230px,1.5fr) auto;gap:10px;align-items:end;padding:12px;margin-bottom:14px}
.admin-marks-filters label{font-size:11px;font-weight:600;color:#55464a;margin-bottom:5px}
.admin-marks-filters .form-select,.admin-marks-filters .form-control{font-size:12px}
.admin-marks-filter-actions{display:flex;gap:7px}
.admin-marks-advanced-filters{grid-column:1/-1;border-top:1px solid #eee;padding-top:8px}
.admin-marks-advanced-filters summary{color:var(--maroon);font-size:11px;font-weight:600;cursor:pointer;list-style:none}
.admin-marks-advanced-filters summary::-webkit-details-marker{display:none}
.admin-marks-advanced-filters summary::before{content:"+";display:inline-grid;place-items:center;width:17px;height:17px;margin-right:6px;border:1px solid #ddcbd0;border-radius:4px}
.admin-marks-advanced-filters[open] summary::before{content:"−"}
.admin-marks-advanced-grid{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:10px;padding-top:10px}
.admin-marks-stat{height:100%;display:flex;align-items:center;gap:10px;padding:11px 13px}
.admin-marks-stat-icon{width:36px;height:36px;flex:0 0 36px;display:grid;place-items:center;border-radius:10px;background:var(--yellow);color:var(--maroon);font-size:17px}
.admin-marks-stat strong,.admin-marks-stat small{display:block}
.admin-marks-stat strong{font-family:'Montserrat',sans-serif;color:var(--maroon);font-size:20px;line-height:1.15}
.admin-marks-stat small{color:#6b7280;font-size:11px}
.admin-marks-table-panel{padding:0;overflow:hidden}
.admin-marks-table{min-width:820px;margin:0}
.admin-marks-table thead th{background:var(--maroon);color:#fff;border-color:rgba(255,255,255,.2);font-size:10px;padding:10px;white-space:nowrap}
.admin-marks-table tbody td{font-size:11px;padding:10px;vertical-align:middle}
.admin-marks-table tbody tr:nth-child(even){background:#fcfafb}
.admin-marks-status{display:inline-flex;border-radius:99px;background:var(--yellow);color:var(--maroon);padding:4px 8px;font-size:10px;font-weight:700;white-space:nowrap}
.admin-marks-status.submitted,.admin-marks-status.approved,.admin-marks-status.published{background:#d6f5e5;color:#127443}
.admin-marks-status.returned{background:#f3e8ef;color:var(--maroon)}
.admin-marks-progress{min-width:100px}
.admin-marks-progress .progress{height:6px;background:#eee}
.admin-marks-progress .progress-bar{background:var(--maroon)!important}
.admin-marks-detail,.admin-marks-panel{overflow:hidden}
.admin-marks-detail-summary,.admin-marks-panel-heading{display:flex;align-items:center;justify-content:space-between;gap:10px;background:var(--maroon);color:#fff;padding:12px 15px;cursor:pointer;list-style:none}
.admin-marks-detail-summary::-webkit-details-marker,.admin-marks-panel-heading::-webkit-details-marker{display:none}
.admin-marks-detail-summary h2,.admin-marks-panel-heading h2{color:#fff;font-family:'Inter',sans-serif;font-size:14px;font-weight:600;margin:0}
.admin-marks-detail-summary p{font-size:11px;margin:4px 0 0;opacity:.8}
.admin-marks-detail-summary>div{min-width:0}
.admin-marks-detail-summary p{overflow-wrap:anywhere}
.admin-marks-detail-toggle{flex:0 0 auto;font-size:11px;font-weight:600;white-space:nowrap}
.admin-marks-detail-toggle::after,.admin-marks-panel-heading::after{content:"+";display:inline-block;margin-left:9px;font-size:16px;line-height:1}
.admin-marks-detail[open] .admin-marks-detail-toggle::after,.admin-marks-panel[open] .admin-marks-panel-heading::after{content:"−"}
.admin-marks-panel-heading h2{font-size:13px}
.admin-marks-bottom{margin-top:12px}
.admin-marks-activity-item{display:flex;gap:10px;padding:10px 0;border-bottom:1px solid #eee}
.admin-marks-activity-item:last-child{border-bottom:0}
.admin-marks-activity-item>i{color:var(--maroon)}
.admin-marks-activity-item strong,.admin-marks-activity-item small{display:block}
.admin-marks-activity-item strong{font-size:11px}
.admin-marks-activity-item small{font-size:10px;color:#777;margin-top:3px}
.admin-marks-import{border-top:1px solid #eee;padding:14px 16px}
.admin-marks-import p{font-size:11px}
.admin-marks-import .form-label{font-size:11px;font-weight:600}
@media(max-width:1100px){.admin-marks-filters{grid-template-columns:repeat(3,minmax(0,1fr))}.admin-marks-filter-actions{grid-column:span 3}.admin-marks-heading{align-items:flex-start;flex-direction:column}}
@media(max-width:650px){.admin-marks-filters{grid-template-columns:repeat(2,minmax(0,1fr))}.admin-marks-filter-actions,.admin-marks-advanced-filters{grid-column:span 2}.admin-marks-advanced-grid{grid-template-columns:repeat(2,minmax(0,1fr))}.admin-marks-actions .btn{font-size:11px}.admin-marks-detail-summary{align-items:flex-start}.admin-marks-detail-toggle{font-size:10px}}
@media print{.sidebar,.admin-marks-topbar,.admin-marks-filters,.admin-marks-actions,.admin-marks-reminder{display:none!important}.main-shell{margin:0!important}.page-content{padding:0!important}.admin-marks-table-panel,.admin-marks-detail{box-shadow:none!important;break-inside:avoid}.admin-marks-table{min-width:0}}
</style>
<main class="main-shell">
<header class="topbar admin-marks-topbar"><div class="d-flex align-items-center gap-2"><button class="btn d-lg-none text-white" onclick="toggleSidebar()"><i class="bi bi-list"></i></button><strong><?=e($page_title)?></strong></div><div class="user-chip"><div class="initials"><?=e($initials)?></div><strong><?=e($full_name)?></strong></div></header>
<div class="page-content admin-marks-page">
<?php if(!empty($_SESSION['flash'])){$flash=$_SESSION['flash'];unset($_SESSION['flash']);?><div class="alert alert-<?=e($flash['type'])?>"><?=e($flash['message'])?></div><?php }?>
<div class="admin-marks-heading"><div><h1 class="h3 mb-1">Marks Management</h1><p class="text-muted mb-0">Monitor lecturer mark entry, submissions, approvals and incomplete records.</p></div><div class="d-flex gap-2 admin-marks-actions"><a class="btn btn-outline-secondary" href="<?=e(BASE_URL.'/admin/approvals.php')?>"><i class="bi bi-clipboard-check me-1"></i>Review Submissions</a><a class="btn btn-maroon" href="<?=e($export_url)?>"><i class="bi bi-download me-1"></i>Export CSV</a><button type="button" class="btn btn-outline-secondary" onclick="window.print()"><i class="bi bi-printer me-1"></i>Print</button></div></div>
<form class="card admin-marks-filters" method="get">
<div><label for="marksYear">Academic year</label><select class="form-select" id="marksYear" name="academic_year" onchange="document.getElementById('marksSemester').value='0'"><option value="">All years</option><?php foreach($academic_years as $year):?><option value="<?=e($year['academic_year'])?>" <?=$academic_year===$year['academic_year']?'selected':''?>><?=e($year['academic_year'])?></option><?php endforeach;?></select></div>
<div><label for="marksSemester">Semester</label><select class="form-select" id="marksSemester" name="semester_id" onchange="const option=this.options[this.selectedIndex];if(option.dataset.year){document.getElementById('marksYear').value=option.dataset.year}"><option value="0">All semesters</option><?php foreach($semesters as $semester):?><option value="<?=(int)$semester['id']?>" data-year="<?=e($semester['academic_year'])?>" <?=$semester_id===(int)$semester['id']?'selected':''?>><?=e($semester['name'])?></option><?php endforeach;?></select></div>
<div><label for="marksStatus">Submission status</label><select class="form-select" id="marksStatus" name="status"><?php foreach(['all'=>'All statuses','submitted'=>'Submitted','approved'=>'Approved','returned'=>'Returned','published'=>'Published','in_progress'=>'In progress','not_started'=>'Not started','ready_to_submit'=>'Ready to submit'] as $key=>$label):?><option value="<?=e($key)?>" <?=$status===$key?'selected':''?>><?=e($label)?></option><?php endforeach;?></select></div>
<div><label for="marksSearch">Search</label><input class="form-control" id="marksSearch" type="search" name="q" value="<?=e($search)?>" placeholder="Course, assessment, lecturer or student"></div>
<div class="admin-marks-filter-actions"><button class="btn btn-maroon">Apply</button><a class="btn btn-outline-secondary" href="<?=e(BASE_URL.'/admin/marks.php')?>">Reset</a></div>
<details class="admin-marks-advanced-filters" <?=($faculty_id||$programme_id||$lecturer_id)?'open':''?>>
<summary>More filters: faculty, programme and lecturer</summary>
<div class="admin-marks-advanced-grid">
<div><label for="marksFaculty">Faculty</label><select class="form-select" id="marksFaculty" name="faculty_id" onchange="document.getElementById('marksProgramme').value='0';this.form.submit()"><option value="0">All faculties</option><?php foreach($faculties as $faculty):?><option value="<?=(int)$faculty['id']?>" <?=$faculty_id===(int)$faculty['id']?'selected':''?>><?=e($faculty['name'])?></option><?php endforeach;?></select></div>
<div><label for="marksProgramme">Programme</label><select class="form-select" id="marksProgramme" name="programme_id"><option value="0">All programmes</option><?php foreach($programmes as $programme):?><option value="<?=(int)$programme['id']?>" <?=$programme_id===(int)$programme['id']?'selected':''?>><?=e($programme['name'])?></option><?php endforeach;?></select></div>
<div><label for="marksLecturer">Lecturer</label><select class="form-select" id="marksLecturer" name="lecturer_id"><option value="0">All lecturers</option><?php foreach($lecturers as $lecturer):?><option value="<?=(int)$lecturer['id']?>" <?=$lecturer_id===(int)$lecturer['id']?'selected':''?>><?=e($lecturer['first_name'].' '.$lecturer['last_name'])?></option><?php endforeach;?></select></div>
</div>
</details>
</form>
<div class="row g-2 mb-3">
<div class="col-sm-6 col-xl-3"><div class="card admin-marks-stat"><span class="admin-marks-stat-icon"><i class="bi bi-list-check"></i></span><div><strong><?=number_format($expected_total)?></strong><small>Expected mark records</small></div></div></div>
<div class="col-sm-6 col-xl-3"><div class="card admin-marks-stat"><span class="admin-marks-stat-icon"><i class="bi bi-pencil-square"></i></span><div><strong><?=number_format($entered_total)?></strong><small>Marks entered · <?=number_format($completion_percent,1)?>%</small></div></div></div>
<div class="col-sm-6 col-xl-3"><div class="card admin-marks-stat"><span class="admin-marks-stat-icon"><i class="bi bi-hourglass-split"></i></span><div><strong><?=number_format($awaiting_approval)?></strong><small>Mark sheets awaiting approval</small></div></div></div>
<div class="col-sm-6 col-xl-3"><div class="card admin-marks-stat"><span class="admin-marks-stat-icon"><i class="bi bi-exclamation-circle"></i></span><div><strong><?=number_format($incomplete_total)?></strong><small>Marks not yet recorded</small></div></div></div>
</div>
<div class="card admin-marks-table-panel"><div class="table-responsive"><table class="table admin-marks-table"><thead><tr><th>Course</th><th>Assessment</th><th>Lecturer</th><th>Expected / Entered</th><th>Progress</th><th>Submission status</th><th>Action</th></tr></thead><tbody>
<?php if(!$rows):?><tr><td colspan="7" class="text-center text-muted p-4">No mark records match these filters.</td></tr><?php endif;?>
<?php foreach($rows as $row):$display_status=str_replace('_',' ',$row['tracking_status']);$detail_params=array_merge($_GET,['assessment_id'=>(int)$row['assessment_id']]);?>
<tr><td><strong><?=e($row['code'])?></strong><small class="d-block text-muted"><?=e($row['course_name'])?></small></td><td><?=e($row['title'])?><small class="d-block text-muted"><?=e(ucfirst($row['type']))?> · max <?=e($row['max_marks'])?></small></td><td><?=e($row['lecturer_first'].' '.$row['lecturer_last'])?></td><td><?=number_format((int)$row['expected_count'])?> / <?=number_format((int)$row['entered_count'])?></td><td><div class="admin-marks-progress"><div class="progress" role="progressbar" aria-label="Marks entry progress" aria-valuenow="<?=(int)$row['completion_percent']?>" aria-valuemin="0" aria-valuemax="100"><div class="progress-bar" style="width:<?=(int)$row['completion_percent']?>%"></div></div><small><?=number_format((float)$row['completion_percent'],0)?>%</small></div></td><td><span class="admin-marks-status <?=e($row['tracking_status'])?>"><?=e(ucfirst($display_status))?></span></td><td><a class="btn btn-sm btn-outline-secondary" href="?<?=e(http_build_query($detail_params))?>">View marks</a><?php if($row['tracking_status']==='returned'||((int)$row['entered_count']<(int)$row['expected_count']&&in_array($row['tracking_status'],['not_started','in_progress'],true))):?><form method="post" class="d-inline admin-marks-reminder"><?=csrf_field()?><input type="hidden" name="action" value="send_reminder"><input type="hidden" name="assessment_id" value="<?=(int)$row['assessment_id']?>"><button class="btn btn-sm btn-outline-secondary" title="Send a reminder to the lecturer"><i class="bi bi-bell"></i></button></form><?php endif;?></td></tr>
<?php endforeach;?>
</tbody></table></div></div>

<?php if($selected_assessment_id&&!$selected_row):?><div class="alert alert-warning mt-3">The selected assessment is not available in the current filters.</div><?php elseif($selected_row):?>
<details class="card admin-marks-detail mt-3" open>
<summary class="admin-marks-detail-summary"><div><h2><?=e($selected_row['code'].' · '.$selected_row['title'])?></h2><p><?=e($selected_row['academic_year'].' '.$selected_row['semester_name'].' · '.$selected_row['lecturer_first'].' '.$selected_row['lecturer_last'])?> · Submitted <?=e($selected_row['submitted_at']?date('d M Y H:i',strtotime($selected_row['submitted_at'])):'—')?></p></div><span class="admin-marks-detail-toggle">Marks and import details</span></summary>
<div class="d-flex justify-content-end px-3 pt-3"><a class="btn btn-sm btn-outline-secondary" href="?<?=e(http_build_query(array_diff_key($_GET,['assessment_id'=>true])))?>"><i class="bi bi-x-lg"></i> Close details</a></div>
<div class="table-responsive p-3"><table class="table table-sm align-middle"><thead><tr><th>Student no.</th><th>Registration no.</th><th>Student</th><th>Mark</th><th>Assessment status</th><th>Approval status</th><th>Entered by</th><th>Entered at</th></tr></thead><tbody>
<?php if(!$detail_rows):?><tr><td colspan="8" class="text-muted text-center p-4">No enrolled students found for this course offering.</td></tr><?php endif;?>
<?php foreach($detail_rows as $detail):?><tr><td><?=e($detail['student_number'])?></td><td><?=e($detail['registration_number'])?></td><td><?=e($detail['first_name'].' '.$detail['last_name'])?></td><td><?=e($detail['marks_obtained']??'—')?><?=is_numeric($detail['marks_obtained'])?' / '.e($selected_row['max_marks']):''?></td><td><?=e(ucfirst(str_replace('_',' ',$detail['mark_status']??'not entered')))?></td><td><?=e(ucfirst($detail['approval_status']??'not submitted'))?></td><td><?=e($detail['marker_first']?trim($detail['marker_first'].' '.$detail['marker_last']):'—')?></td><td><?=e($detail['entered_at']?date('d M Y H:i',strtotime($detail['entered_at'])):'—')?></td></tr><?php endforeach;?>
</tbody></table></div>
<?php if(!$selected_row['sheet_status']||$selected_row['sheet_status']==='returned'):?>
<form class="admin-marks-import" method="post" enctype="multipart/form-data">
<?=csrf_field()?><input type="hidden" name="action" value="import_marks"><input type="hidden" name="assessment_id" value="<?=(int)$selected_assessment_id?>">
<div class="row g-2 align-items-end"><div class="col-lg-7"><label class="form-label" for="marksImportFile">Import complete roster from CSV or XLSX</label><input class="form-control form-control-sm" id="marksImportFile" type="file" name="marks_file" accept=".csv,.xlsx" required><p class="text-muted mb-0 mt-1">Required columns: registration_number, marks_obtained, assessment_status, feedback. Include one row per enrolled student. Use blank marks for missed/excused/exempted/cancelled; a confirmed zero needs a reason.</p><a class="btn btn-sm btn-outline-secondary mt-2" href="?<?=e(http_build_query(array_merge($_GET,['export'=>'marks_template'])))?>"><i class="bi bi-file-earmark-arrow-down me-1"></i>Download roster template</a></div><div class="col-lg-5"><button class="btn btn-sm btn-maroon"><i class="bi bi-upload me-1"></i>Import and submit for approval</button><small class="d-block text-muted mt-1">Imported marks remain unapproved until a different authorized approver reviews them.</small></div></div>
</form>
<?php else:?><div class="admin-marks-import text-muted">Imports are unavailable while this mark sheet is <?=e($selected_row['sheet_status'])?>. A submitted, approved or published sheet cannot be overwritten here.</div><?php endif;?>
</details>
<?php endif;?>

<div class="row g-3 admin-marks-bottom">
<div class="col-lg-7"><details class="card h-100 admin-marks-panel"><summary class="admin-marks-panel-heading"><h2><i class="bi bi-clock-history me-2"></i>Recent Marks Activity</h2></summary><div class="p-3"><?php if(!$activity):?><div class="text-muted text-center p-3">No recent marks activity.</div><?php endif;?><?php foreach($activity as $item):?><div class="admin-marks-activity-item"><i class="bi bi-circle-fill"></i><div><strong><?=e($item['details']?:ucfirst(str_replace('_',' ',$item['action'])))?></strong><small><?=e(trim(($item['first_name']??'').' '.($item['last_name']??''))?:'System')?> · <?=e(date('d M Y H:i',strtotime($item['created_at'])))?></small></div></div><?php endforeach;?></div></details></div>
<div class="col-lg-5"><details class="card h-100 admin-marks-panel"><summary class="admin-marks-panel-heading"><h2><i class="bi bi-file-earmark-bar-graph me-2"></i>Reports and workflow</h2></summary><div class="p-3 d-flex flex-wrap gap-2"><a class="btn btn-maroon btn-sm" href="<?=e($export_url)?>"><i class="bi bi-file-earmark-spreadsheet me-1"></i>Export filtered marks</a><a class="btn btn-outline-secondary btn-sm" href="<?=e(BASE_URL.'/admin/approvals.php')?>"><i class="bi bi-clipboard-check me-1"></i>Open approval queue</a><a class="btn btn-outline-secondary btn-sm" href="<?=e(BASE_URL.'/admin/reports.php')?>"><i class="bi bi-bar-chart me-1"></i>Academic reports</a></div></details></div>
</div>
</div>
<?php include __DIR__.'/../includes/footer.php';?>
