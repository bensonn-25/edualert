<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/grading.php';
require_once __DIR__ . '/../includes/risk.php';
require_once __DIR__ . '/../includes/spreadsheet.php';
require_role('lecturer');

$offering_id=(int)($_REQUEST['offering_id']??0);

if($_SERVER['REQUEST_METHOD']==='POST'){
    if(!csrf_check()){
        flash('danger','Invalid CSRF token.');
    }else{
        $action=$_POST['action']??'';
        $owned=db_one('SELECT id FROM course_offerings WHERE id=? AND lecturer_id=?',[$offering_id,current_user()['id']]);
        if(!$owned){
            flash('danger','You do not own this course offering.');
        }elseif($action==='save_results'){
            $entries=[];
            $invalid=false;
            $coursework_marks=$_POST['coursework_marks']??[];
            $exam_marks=$_POST['exam_marks']??[];
            $enrolment_keys=array_unique(array_merge(array_keys($coursework_marks),array_keys($exam_marks)));
            foreach($enrolment_keys as $enrolment_key){
                $enrolment_id=(int)$enrolment_key;
                $enrolment=db_one('SELECT student_id FROM enrolments WHERE id=? AND offering_id=? AND status="enrolled"',[$enrolment_id,$offering_id]);
                if(!$enrolment){
                    $invalid=true;
                    break;
                }
                $coursework_raw=trim((string)($coursework_marks[$enrolment_key]??''));
                $exam_raw=trim((string)($exam_marks[$enrolment_key]??''));
                if($coursework_raw==='' && $exam_raw===''){
                    continue;
                }
                if(($coursework_raw!=='' && (!is_numeric($coursework_raw) || (float)$coursework_raw<0 || (float)$coursework_raw>40))
                    || ($exam_raw!=='' && (!is_numeric($exam_raw) || (float)$exam_raw<0 || (float)$exam_raw>60))){
                    $invalid=true;
                    break;
                }
                $existing=db_one('SELECT coursework_mark,exam_mark,status FROM results WHERE enrolment_id=?',[$enrolment_id]);
                if($existing && in_array($existing['status'],['submitted','approved'],true)){
                    $invalid=true;
                    break;
                }
                $coursework=$coursework_raw===''?(($existing['coursework_mark']??null)===null?null:(float)$existing['coursework_mark']):(float)$coursework_raw;
                $exam=$exam_raw===''?(($existing['exam_mark']??null)===null?null:(float)$existing['exam_mark']):(float)$exam_raw;
                $computed=calculate_final_result($coursework,$exam);
                $entries[]=[
                    'enrolment_id'=>$enrolment_id,
                    'student_id'=>(int)$enrolment['student_id'],
                    'coursework'=>$coursework,
                    'exam'=>$exam,
                    'computed'=>$computed,
                ];
            }

            if($invalid){
                flash('danger','C/W must be 0–40 and exam marks 0–60. Submitted or approved results cannot be edited by lecturers. No results were saved.');
            }elseif(!$entries){
                flash('warning','Enter at least one C/W or exam mark.');
            }else{
                db()->beginTransaction();
                foreach($entries as $entry){
                    db_run(
                        'INSERT INTO results (enrolment_id,coursework_mark,exam_mark,final_mark,grade,grade_point,status) VALUES (?,?,?,?,?,?, "provisional")
                         ON DUPLICATE KEY UPDATE coursework_mark=VALUES(coursework_mark),exam_mark=VALUES(exam_mark),final_mark=VALUES(final_mark),grade=VALUES(grade),grade_point=VALUES(grade_point),status="provisional",submitted_by=NULL,submitted_at=NULL,review_comment=NULL',
                        [$entry['enrolment_id'],$entry['coursework'],$entry['exam'],$entry['computed']['final_mark'],$entry['computed']['grade'],$entry['computed']['grade_point']]
                    );
                }
                db()->commit();
                audit_log(current_user()['id'],'results_uploaded','Uploaded provisional results for offering '.$offering_id);
                flash('success','Marks saved. Total and grade will be calculated once both C/W and exam marks are entered.');
            }
        }elseif($action==='upload_results'){
            $file=$_FILES['results_file']??null;
            $component=$_POST['upload_component']??'';
            if(!in_array($component,['coursework','exam','both'],true)){
                flash('danger','Choose whether this file contains coursework, exam, or both marks.');
            }elseif(!$file || $file['error']!==UPLOAD_ERR_OK){
                flash('danger','Select a valid CSV or Excel file to upload.');
            }elseif($file['size']>20*1024*1024){
                flash('danger','The results file must be under 20 MB.');
            }else{
                $extension=strtolower(pathinfo($file['name'],PATHINFO_EXTENSION));
                $entries=[];
                $upload_error=null;
                try{
                    if($extension==='xlsx'){
                        $rows=read_xlsx_rows($file['tmp_name']);
                    }elseif($extension==='csv'){
                        $handle=fopen($file['tmp_name'],'r');
                        if($handle===false){
                            throw new RuntimeException('The results file could not be read.');
                        }
                        $headers=fgetcsv($handle);
                        $headers=array_map('trim',$headers?:[]);
                        if(isset($headers[0])){
                            $headers[0]=preg_replace('/^\xEF\xBB\xBF/','',$headers[0]);
                        }
                        $rows=[];
                        $csv_row_number=1;
                        while(($cells=fgetcsv($handle))!==false){
                            $csv_row_number++;
                            if(count($cells)!==count($headers)){
                                if(count($cells)===1 && trim((string)$cells[0])===''){
                                    continue;
                                }
                                fclose($handle);
                                throw new RuntimeException('CSV row '.$csv_row_number.' has a different number of columns than the header.');
                            }
                            $rows[]=array_combine($headers,$cells);
                        }
                        fclose($handle);
                    }else{
                        throw new RuntimeException('Upload a CSV file or Excel workbook (.xlsx).');
                    }

                    foreach($rows as &$row){
                        $normalized_row=[];
                        foreach($row as $header=>$value){
                            $normalized_row[strtolower(trim((string)$header))]=$value;
                        }
                        $row=$normalized_row;
                    }
                    unset($row);
                    $headers=array_keys($rows[0]??[]);
                    $coursework_header=in_array('coursework_mark',$headers,true)
                        ? 'coursework_mark'
                        : (in_array('cw_mark',$headers,true)?'cw_mark':null);
                    $needs_coursework=$component!=='exam';
                    $needs_exam=$component!=='coursework';
                    if(($needs_coursework && $coursework_header===null)
                        || ($needs_exam && !in_array('exam_mark',$headers,true))
                        || (!in_array('student_number',$headers,true)&&!in_array('registration_number',$headers,true))){
                        throw new RuntimeException('The file is missing the student identifier or the mark column required for the selected upload type.');
                    }

                    $roster=db_all(
                        'SELECT e.id AS enrolment_id,s.student_number,s.registration_number,
                                r.coursework_mark,r.exam_mark,r.status AS result_status
                         FROM enrolments e
                         JOIN students s ON s.id=e.student_id
                         LEFT JOIN results r ON r.enrolment_id=e.id
                         WHERE e.offering_id=? AND e.status="enrolled"',
                        [$offering_id]
                    );
                    $students_by_number=[];
                    $students_by_registration=[];
                    foreach($roster as $student_row){
                        $students_by_number[$student_row['student_number']]=$student_row;
                        $students_by_registration[$student_row['registration_number']]=$student_row;
                    }
                    $entries=[];
                    $seen=[];
                    foreach($rows as $row_number=>$row){
                        $student_key=trim((string)($row['student_number']??$row['registration_number']??''));
                        $student=in_array('student_number',$headers,true)
                            ? ($students_by_number[$student_key]??null)
                            : ($students_by_registration[$student_key]??null);
                        $coursework_raw=$needs_coursework?trim((string)($row[$coursework_header]??'')):'';
                        $exam_raw=$needs_exam?trim((string)($row['exam_mark']??'')):'';
                        if(!$student
                            || ($needs_coursework && ($coursework_raw==='' || !is_numeric($coursework_raw) || (float)$coursework_raw<0 || (float)$coursework_raw>40))
                            || ($needs_exam && ($exam_raw==='' || !is_numeric($exam_raw) || (float)$exam_raw<0 || (float)$exam_raw>60))
                            || isset($seen[$student['enrolment_id']])
                            || in_array(($student['result_status']??null),['submitted','approved'],true)){
                            throw new RuntimeException('Invalid, duplicate, unknown, or already approved result on spreadsheet row '.($row_number+2).'. C/W must be 0–40 and exam marks 0–60. No results were saved.');
                        }
                        $seen[$student['enrolment_id']]=true;
                        $coursework=$needs_coursework
                            ? (float)$coursework_raw
                            : ($student['coursework_mark']===null?null:(float)$student['coursework_mark']);
                        $exam=$needs_exam
                            ? (float)$exam_raw
                            : ($student['exam_mark']===null?null:(float)$student['exam_mark']);
                        $entries[]=[
                            'enrolment_id'=>(int)$student['enrolment_id'],
                            'coursework'=>$coursework,
                            'exam'=>$exam,
                            'computed'=>calculate_final_result($coursework,$exam),
                        ];
                    }
                }catch(RuntimeException $error){
                    $upload_error=$error->getMessage();
                }
                if($upload_error!==null){
                    flash('danger',$upload_error);
                }elseif(!$entries){
                    flash('danger','The file contains no student results to upload.');
                }else{
                    db()->beginTransaction();
                    foreach($entries as $entry){
                        db_run(
                            'INSERT INTO results (enrolment_id,coursework_mark,exam_mark,final_mark,grade,grade_point,status) VALUES (?,?,?,?,?,?, "provisional")
                             ON DUPLICATE KEY UPDATE coursework_mark=VALUES(coursework_mark),exam_mark=VALUES(exam_mark),final_mark=VALUES(final_mark),grade=VALUES(grade),grade_point=VALUES(grade_point),status="provisional",submitted_by=NULL,submitted_at=NULL,review_comment=NULL',
                            [$entry['enrolment_id'],$entry['coursework'],$entry['exam'],$entry['computed']['final_mark'],$entry['computed']['grade'],$entry['computed']['grade_point']]
                        );
                    }
                    db()->commit();
                    audit_log(current_user()['id'],'results_uploaded','Uploaded '.count($entries).' '.$component.' result rows for offering '.$offering_id);
                    flash('success','Uploaded '.count($entries).' '.$component.' mark rows. Total and grade are calculated once both components are available.');
                }
            }
        }elseif($action==='submit_results'){
            $results=[];
            $invalid=false;
            $selected_results=$_POST['submit_result_ids']??[];
            if(!is_array($selected_results)){
                $invalid=true;
                $selected_results=[];
            }
            foreach($selected_results as $result_id){
                $result=db_one(
                    'SELECT r.id,r.status,r.final_mark,e.student_id,co.semester_id
                     FROM results r
                     JOIN enrolments e ON e.id=r.enrolment_id
                     JOIN course_offerings co ON co.id=e.offering_id
                     WHERE r.id=? AND co.id=? AND co.lecturer_id=?',
                    [(int)$result_id,$offering_id,current_user()['id']]
                );
                if(!$result || !in_array($result['status'],['provisional','returned'],true) || $result['final_mark']===null){
                    $invalid=true;
                    break;
                }
                $results[]=$result;
            }
            if($invalid){
                flash('danger','One or more selected results are incomplete or unavailable. Enter both C/W and exam marks before submission.');
            }elseif(!$results){
                flash('warning','Select at least one complete result to submit.');
            }else{
                db()->beginTransaction();
                foreach($results as $result){
                    db_run(
                        'UPDATE results SET status="submitted",submitted_by=?,submitted_at=CURRENT_TIMESTAMP,review_comment=NULL WHERE id=? AND status IN ("provisional","returned")',
                        [current_user()['id'],$result['id']]
                    );
                }
                db()->commit();
                $approvers=db_all('SELECT id FROM users WHERE role="academic_registrar" AND status="active" AND can_approve_marks=1');
                foreach($approvers as $approver){
                    db_run(
                        'INSERT INTO notifications (user_id,message,link) VALUES (?,?,?)',
                        [$approver['id'],'Final results are awaiting approval for offering '.$offering_id,'/admin/approvals.php']
                    );
                }
                audit_log(current_user()['id'],'results_submitted','Submitted '.count($results).' results for offering '.$offering_id);
                flash('success','Selected results have been submitted for academic approval.');
            }
        }else{
            flash('danger','Invalid results action.');
        }
    }
    redirect('/lecturer/results.php?offering_id='.$offering_id);
}

$offerings=db_all('SELECT co.id,c.code,c.name,se.academic_year,se.name AS semester_name
    FROM course_offerings co
    JOIN courses c ON c.id=co.course_id
    JOIN semesters se ON se.id=co.semester_id
    WHERE co.lecturer_id=?
    ORDER BY se.start_date DESC,c.code',[current_user()['id']]);
if(!$offering_id && $offerings){
    $offering_id=(int)$offerings[0]['id'];
}
$offering_ids=array_map('intval',array_column($offerings,'id'));
if($offering_id && !in_array($offering_id,$offering_ids,true)){
    $offering_id=(int)($offerings[0]['id']??0);
}
$students=$offering_id
    ? db_all(
        'SELECT e.id AS enrolment_id,s.student_number,u.first_name,u.last_name,
                r.id AS result_id,r.coursework_mark,r.exam_mark,r.final_mark,r.grade,r.status
         FROM enrolments e
         JOIN students s ON s.id=e.student_id
         JOIN users u ON u.id=s.user_id
         LEFT JOIN results r ON r.enrolment_id=e.id
         WHERE e.offering_id=? AND e.status="enrolled"
         ORDER BY u.last_name,u.first_name',
        [$offering_id]
    )
    : [];
$results=$offering_id
    ? db_all(
        'SELECT r.*,e.student_id,co.semester_id,u.first_name,u.last_name,s.student_number,c.code,c.name
         FROM results r
         JOIN enrolments e ON e.id=r.enrolment_id
         JOIN students s ON s.id=e.student_id
         JOIN users u ON u.id=s.user_id
         JOIN course_offerings co ON co.id=e.offering_id
         JOIN courses c ON c.id=co.course_id
         WHERE co.id=?
         ORDER BY r.status,r.id DESC',
        [$offering_id]
    )
    : [];
$active_scale=get_active_scale();
$grade_bands=$active_scale
    ? db_all('SELECT min_mark,max_mark,grade_letter FROM grade_bands WHERE scale_id=? ORDER BY min_mark',[$active_scale['id']])
    : [];

$page_title='Results';
include __DIR__ . '/../includes/header.php';
include __DIR__ . '/../includes/sidebar.php';
?>
<main class="main-shell">
<header class="topbar"><div class="d-flex align-items-center gap-2"><button class="btn d-lg-none" onclick="toggleSidebar()"><i class="bi bi-list"></i></button><strong><?=e($page_title)?></strong></div><div class="user-chip"><div class="initials"><?=e($initials)?></div><strong><?=e($full_name)?></strong></div></header>
<div class="page-content">
<h1 class="h4 mb-4">Upload and publish course results</h1>
<?php if(!empty($_SESSION['flash'])){$flash=$_SESSION['flash'];unset($_SESSION['flash']);?><div class="alert alert-<?=e($flash['type'])?>"><?=e($flash['message'])?></div><?php }?>
<div class="card p-4 mb-4"><form method="get" class="row g-3">
<div class="col-md-9"><label class="form-label">Course offering</label><select class="form-select" name="offering_id" onchange="this.form.submit()"><?php foreach($offerings as $row):?><option value="<?=(int)$row['id']?>" <?=$offering_id===(int)$row['id']?'selected':''?>><?=e($row['code'].' - '.$row['name'].' · '.$row['academic_year'].' '.$row['semester_name'])?></option><?php endforeach;?></select></div>
<div class="col-md-3 d-flex align-items-end"><button class="btn btn-outline-secondary w-100">Load course</button></div>
</form></div>
<?php if($offering_id):?>
<div class="card p-4 mb-4"><h2 class="h5">Enter marks</h2><p class="text-muted">Coursework and exam marks can be entered at different times. C/W is out of 40 and exam is out of 60; the system adds them and calculates the grade once both are available.</p>
<?php if(!$students):?><div class="empty-state">No enrolled students in this course offering.</div><?php else:?><form method="post"><?=csrf_field()?><input type="hidden" name="action" value="save_results"><input type="hidden" name="offering_id" value="<?=$offering_id?>">
<div class="table-responsive"><table class="table align-middle"><thead><tr><th>Student</th><th>C/W / 40</th><th>Exam / 60</th><th>Total / 100</th><th>Grade</th><th>Status</th></tr></thead><tbody>
<?php foreach($students as $row):?><tr data-result-entry><td><?=e($row['student_number'].' - '.$row['first_name'].' '.$row['last_name'])?></td>
<td><input class="form-control" data-coursework type="number" step="0.01" min="0" max="40" name="coursework_marks[<?=(int)$row['enrolment_id']?>]" value="<?=e($row['coursework_mark'])?>" <?=in_array($row['status'],['submitted','approved'],true)?'disabled':''?>></td>
<td><input class="form-control" data-exam type="number" step="0.01" min="0" max="60" name="exam_marks[<?=(int)$row['enrolment_id']?>]" value="<?=e($row['exam_mark'])?>" <?=in_array($row['status'],['submitted','approved'],true)?'disabled':''?>></td>
<td><span data-total><?=e($row['final_mark']??'—')?></span></td><td><span data-grade><?=e($row['grade']??'—')?></span></td><td><?=e(ucfirst($row['status']??'not entered'))?><?php if(!empty($row['review_comment'])):?><small class="d-block text-danger"><?=e($row['review_comment'])?></small><?php endif;?></td></tr><?php endforeach;?>
</tbody></table></div><button class="btn btn-maroon">Save Provisional Results</button></form><?php endif;?></div>
<?php if($students && $grade_bands):?><script>
const resultGradeBands=<?=json_encode($grade_bands,JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_AMP|JSON_HEX_QUOT)?>;
document.querySelectorAll('[data-result-entry]').forEach(row=>{
    const coursework=row.querySelector('[data-coursework]');
    const exam=row.querySelector('[data-exam]');
    const totalOutput=row.querySelector('[data-total]');
    const gradeOutput=row.querySelector('[data-grade]');
    const update=()=>{
        if(!coursework.value||!exam.value){totalOutput.textContent='—';gradeOutput.textContent='—';return;}
        const total=Number(coursework.value)+Number(exam.value);
        totalOutput.textContent=total.toFixed(2);
        const band=resultGradeBands.find(item=>total>=Number(item.min_mark)&&total<=Number(item.max_mark));
        gradeOutput.textContent=band?band.grade_letter:'—';
    };
    coursework.addEventListener('input',update);
    exam.addEventListener('input',update);
});
</script><?php endif;?>
<div class="card p-4 mb-4"><h2 class="h5">Upload marks file</h2><p class="text-muted mb-3">Upload C/W and exam files separately whenever they are ready, or upload both together. Use <code>student_number</code> (or <code>registration_number</code>) plus <code>coursework_mark</code> (or <code>cw_mark</code>) for coursework, and/or <code>exam_mark</code> for exams.</p>
<form method="post" enctype="multipart/form-data" class="row g-3"><?=csrf_field()?><input type="hidden" name="action" value="upload_results"><input type="hidden" name="offering_id" value="<?=$offering_id?>">
<div class="col-md-3"><label class="form-label" for="upload-component">Marks in this file</label><select class="form-select" id="upload-component" name="upload_component" required><option value="coursework">Coursework only</option><option value="exam">Exam only</option><option value="both">Coursework and exam</option></select></div>
<div class="col-md-6"><label class="form-label" for="results-file">CSV or Excel file</label><input class="form-control" id="results-file" type="file" name="results_file" accept=".csv,.xlsx" required></div>
<div class="col-md-3 d-flex align-items-end"><button class="btn btn-outline-secondary w-100">Upload Marks</button></div></form><small class="text-muted d-block mt-2">Coursework marks must be 0–40; exam marks must be 0–60. Uploading one component preserves any component already saved.</small></div>
<div class="card p-4"><h2 class="h5">Submit final results for approval</h2><p class="text-muted">Lecturers can submit complete results, but only an administrator explicitly authorized for mark approval can approve and publish them.</p><?php if(!$results):?><div class="empty-state">No results entered yet.</div><?php else:?><form method="post"><?=csrf_field()?><input type="hidden" name="action" value="submit_results"><input type="hidden" name="offering_id" value="<?=$offering_id?>">
<div class="table-responsive"><table class="table"><thead><tr><th>Student</th><th>C/W</th><th>Exam</th><th>Total</th><th>Grade</th><th>Status</th><th>Submit</th></tr></thead><tbody>
<?php foreach($results as $row):$completion=$row['final_mark']!==null?ucfirst($row['status']):($row['coursework_mark']===null&&$row['exam_mark']===null?'Awaiting marks':($row['coursework_mark']===null?'Awaiting C/W':($row['exam_mark']===null?'Awaiting exam':'Incomplete')));?><tr><td><?=e($row['student_number'].' - '.$row['first_name'].' '.$row['last_name'])?></td><td><?=e($row['coursework_mark']??'—')?></td><td><?=e($row['exam_mark']??'—')?></td><td><?=e($row['final_mark']??'—')?></td><td><?=e($row['grade']??'—')?></td><td><?=e($completion)?><?php if(!empty($row['review_comment'])):?><small class="d-block text-danger"><?=e($row['review_comment'])?></small><?php endif;?></td><td><?php if(in_array($row['status'],['provisional','returned'],true)&&$row['final_mark']!==null):?><input class="form-check-input" type="checkbox" name="submit_result_ids[]" value="<?=(int)$row['id']?>"><?php elseif(in_array($row['status'],['provisional','returned'],true)):?><span class="text-muted">Complete both marks first</span><?php else:?><span class="text-muted">—</span><?php endif;?></td></tr><?php endforeach;?>
</tbody></table></div><button class="btn btn-maroon">Submit Selected Results</button></form><?php endif;?></div>
<?php else:?><div class="card p-4"><div class="empty-state">No course offerings are assigned to you.</div></div><?php endif;?>
</div>
<?php include __DIR__ . '/../includes/footer.php';?>
