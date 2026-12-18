<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/../includes/db.php';
require_once __DIR__.'/../includes/helpers.php';
require_once __DIR__.'/../includes/auth.php';
require_once __DIR__.'/../includes/grading.php';
require_role('lecturer');

if($_SERVER['REQUEST_METHOD']==='POST'){
    if(!csrf_check()){
        flash('danger','Invalid CSRF token.');
    }else{
        $action=$_POST['action']??'create_assignment';
        if($action==='mark_submissions'){
            $assignment_id=(int)($_POST['assignment_id']??0);
            $assignment=db_one(
                'SELECT a.id,a.max_marks,a.assessment_id,a.offering_id FROM assignments a
                 JOIN course_offerings co ON co.id=a.offering_id
                 WHERE a.id=? AND co.lecturer_id=?',
                [$assignment_id,current_user()['id']]
            );
            $submitted_marks=$_POST['marks']??[];
            $entries=[];
            $invalid=false;
            if(!$assignment){
                flash('danger','Assignment not found or not assigned to you.');
            }elseif(!is_array($submitted_marks)){
                flash('danger','Invalid marks submission.');
            }else{
                $structure=$assignment['assessment_id']?db_one(
                    'SELECT id FROM assessment_structures WHERE offering_id=? AND status="active" ORDER BY version_number DESC LIMIT 1',
                    [$assignment['offering_id']]
                ):null;
                $posted_feedback=$_POST['feedback']??[];
                if(!is_array($posted_feedback)){
                    $invalid=true;
                    $posted_feedback=[];
                }
                $latest_sheet=$assignment['assessment_id']?db_one(
                    'SELECT status FROM assessment_mark_sheets WHERE assessment_id=? ORDER BY version_number DESC LIMIT 1',
                    [$assignment['assessment_id']]
                ):null;
                if($latest_sheet&&in_array($latest_sheet['status'],['submitted','approved','published'],true)){
                    $invalid=true;
                }
                foreach($submitted_marks as $submission_key=>$value){
                    if(!is_scalar($value)){
                        $invalid=true;
                        break;
                    }
                    $value=trim((string)$value);
                    if($value===''){
                        continue;
                    }
                    $submission_id=(int)$submission_key;
                    $submission=db_one(
                        'SELECT id,student_id,marks FROM submissions WHERE id=? AND assignment_id=?',
                        [$submission_id,$assignment_id]
                    );
                    if(!$submission || !is_numeric($value) || (float)$value<0
                        || $assignment['max_marks']===null || (float)$value>(float)$assignment['max_marks']
                        ||($assignment['assessment_id']&&!$structure)){
                        $invalid=true;
                        break;
                    }
                    $mark=(float)$value;
                    $feedback_raw=$posted_feedback[$submission_key]??'';
                    if(!is_scalar($feedback_raw)){
                        $invalid=true;
                        break;
                    }
                    $feedback=trim((string)$feedback_raw);
                    if($mark===0.0&&strlen($feedback)<5){
                        $invalid=true;
                        break;
                    }
                    $enrolment=null;
                    $assessment_mark=null;
                    if($assignment['assessment_id']){
                        $enrolment=db_one(
                            'SELECT id FROM enrolments WHERE student_id=? AND offering_id=? AND status="enrolled"',
                            [$submission['student_id'],$assignment['offering_id']]
                        );
                        $assessment_mark=$enrolment?db_one(
                            'SELECT id,marks_obtained,status,approval_status FROM assessment_marks WHERE assessment_id=? AND enrolment_id=?',
                            [$assignment['assessment_id'],$enrolment['id']]
                        ):null;
                        if(!$enrolment||($assessment_mark&&in_array($assessment_mark['approval_status'],['submitted','approved','published'],true))){
                            $invalid=true;
                            break;
                        }
                        $mark_status=$mark===0.0?'confirmed_zero':'marked';
                        if($assessment_mark&&$assessment_mark['status']===$mark_status
                            &&$assessment_mark['marks_obtained']!==null
                            &&(float)$assessment_mark['marks_obtained']===$mark
                            &&$submission['marks']!==null&&(float)$submission['marks']===$mark){
                            continue;
                        }
                    }elseif($submission['marks']!==null && (float)$submission['marks']===$mark){
                        continue;
                    }
                    $entries[]=[
                        'id'=>$submission_id,
                        'mark'=>$mark,
                        'enrolment_id'=>$enrolment?(int)$enrolment['id']:null,
                        'feedback'=>$feedback?:null,
                    ];
                }
                if($invalid){
                    flash('danger','Enter valid marks between 0 and the assignment maximum. Provide a reason for a zero mark; submitted or published mark sheets cannot be changed here.');
                }elseif(!$entries){
                    flash('warning','No mark changes to save.');
                }else{
                    db()->beginTransaction();
                    foreach($entries as $entry){
                        db_run('UPDATE submissions SET marks=? WHERE id=? AND assignment_id=?',
                            [$entry['mark'],$entry['id'],$assignment_id]);
                        if($entry['enrolment_id']!==null){
                            db_run(
                                'INSERT INTO assessment_marks
                                    (assessment_id,enrolment_id,structure_id,marks_obtained,status,approval_status,feedback,entered_by,entered_at)
                                 VALUES (?,?,?,?,?,"draft",?,?,CURRENT_TIMESTAMP)
                                 ON DUPLICATE KEY UPDATE marks_obtained=VALUES(marks_obtained),status=VALUES(status),
                                    approval_status=IF(approval_status="returned","draft",approval_status),
                                    feedback=VALUES(feedback),structure_id=VALUES(structure_id),entered_by=VALUES(entered_by),entered_at=CURRENT_TIMESTAMP',
                                [$assignment['assessment_id'],$entry['enrolment_id'],$structure['id'],$entry['mark'],$entry['mark']===0.0?'confirmed_zero':'marked',$entry['feedback'],current_user()['id']]
                            );
                        }
                    }
                    db()->commit();
                    audit_log(current_user()['id'],'assignment_submissions_marked',
                        'Marked '.count($entries).' submissions for assignment '.$assignment_id);
                    flash('success','Submission marks saved.');
                }
            }
            redirect('/lecturer/assignments.php?assignment_id='.$assignment_id);
        }elseif($action==='publish_assignment'){
            $assignment_id=(int)($_POST['assignment_id']??0);
            $assignment=db_one(
                'SELECT a.id,a.title,a.assessment_id,a.offering_id,a.publication_status,a.due_at,a.file_path
                 FROM assignments a JOIN course_offerings co ON co.id=a.offering_id
                 WHERE a.id=? AND co.lecturer_id=?',
                [$assignment_id,current_user()['id']]
            );
            $structure=$assignment?db_one(
                'SELECT id FROM assessment_structures WHERE offering_id=? AND status="active" ORDER BY version_number DESC LIMIT 1',
                [$assignment['offering_id']]
            ):null;
            $allocation=$assignment&&$structure&&$assignment['assessment_id']?db_one(
                'SELECT allocation_weight FROM assessment_component_allocations WHERE structure_id=? AND assessment_id=? AND component_type="coursework"',
                [$structure['id'],$assignment['assessment_id']]
            ):null;
            $total=$structure?(float)db_one(
                'SELECT COALESCE(SUM(allocation_weight),0) AS total FROM assessment_component_allocations WHERE structure_id=? AND component_type="coursework"',
                [$structure['id']]
            )['total']:0;
            if(!$assignment||$assignment['publication_status']!=='draft'||!$assignment['due_at']||!$assignment['file_path']||!$allocation||abs($total-100)>0.02){
                flash('danger','Assignments need an uploaded file and due date, and coursework allocations must total 100% before publication.');
            }else{
                db()->beginTransaction();
                db_run('UPDATE assignments SET publication_status="published" WHERE id=? AND publication_status="draft"',[$assignment_id]);
                db_run('UPDATE assessments SET publication_status="published" WHERE id=? AND publication_status="draft"',[$assignment['assessment_id']]);
                $students=db_all(
                    'SELECT u.id FROM enrolments e JOIN students s ON s.id=e.student_id JOIN users u ON u.id=s.user_id WHERE e.offering_id=? AND e.status="enrolled"',
                    [$assignment['offering_id']]
                );
                foreach($students as $student){
                    db_run('INSERT INTO notifications (user_id,message,link) VALUES (?,?,?)',
                        [$student['id'],'A new assignment has been published: '.$assignment['title'],'/student/assignments.php']);
                }
                audit_log(current_user()['id'],'assignment_published','Published assignment '.$assignment_id);
                db()->commit();
                flash('success','Assignment published to enrolled students.');
            }
            redirect('/lecturer/assignments.php?assignment_id='.$assignment_id);
        }else{
            $offering_id=(int)($_POST['offering_id']??0);
            $owned=db_one('SELECT id FROM course_offerings WHERE id=? AND lecturer_id=?',[$offering_id,current_user()['id']]);
            $title=trim($_POST['title']??'');
            $description=trim($_POST['description']??'');
            $due_raw=trim((string)($_POST['due_at']??''));
            $due_date=$due_raw!==''?DateTimeImmutable::createFromFormat('!Y-m-d\TH:i',$due_raw):false;
            $due_at=$due_date&&$due_date->format('Y-m-d\TH:i')===$due_raw
                ?$due_date->format('Y-m-d H:i:s')
                :null;
            $max_marks=$_POST['max_marks']??'';
            $weight=$_POST['weight']??'';
            $file=$_FILES['assignment_file']??null;
            $structure=$owned?db_one(
                'SELECT id FROM assessment_structures WHERE offering_id=? AND status="active" ORDER BY version_number DESC LIMIT 1',
                [$offering_id]
            ):null;
            $coursework_component=$structure?db_one(
                'SELECT id FROM assessment_components WHERE structure_id=? AND component_type="coursework"',
                [$structure['id']]
            ):null;
            if(!$owned){
                flash('danger','You do not own this course offering.');
            }elseif(!$structure){
                flash('danger','Create the course assessment structure before publishing assignments.');
            }elseif(!$coursework_component){
                flash('danger','Add a coursework component to the course structure before creating assignments.');
            }elseif($title===''){
                flash('danger','Enter an assignment title.');
            }elseif(strlen($title)>150||strlen($description)>5000||$due_at===null
                ||!is_array($file)||(int)($file['error']??UPLOAD_ERR_NO_FILE)===UPLOAD_ERR_NO_FILE){
                flash('danger','Enter valid assignment details, set a due date/time and upload the assignment file.');
            }elseif(!is_numeric($max_marks)||(float)$max_marks<=0||!is_numeric($weight)||(float)$weight<=0||(float)$weight>100){
                flash('danger','Enter a valid maximum mark and coursework allocation between 0 and 100%.');
            }else{
                $used=(float)db_one(
                    'SELECT COALESCE(SUM(allocation_weight),0) AS total FROM assessment_component_allocations WHERE structure_id=? AND component_type="coursework"',
                    [$structure['id']]
                )['total'];
                $stored_upload=null;
                try{
                    if(is_array($file)&&(int)($file['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_NO_FILE){
                        $stored_upload=store_learning_material_upload($file);
                    }
                    $original_name=is_array($file)?basename((string)($file['name']??'')):'';
                    $original_name=preg_replace('/[\x00-\x1F\x7F]/','',$original_name)?:null;
                    $original_name=$original_name!==null?substr($original_name,0,255):null;
                    db()->beginTransaction();
                    db_run(
                        'INSERT INTO assessments (offering_id,title,type,component_type,max_marks,weight,due_at,publication_status,created_by)
                         VALUES (?,?,"assignment","coursework",?,?,?,"draft",?)',
                        [$offering_id,$title,(float)$max_marks,(float)$weight,$due_at,current_user()['id']]
                    );
                    $assessment_id=(int)db()->lastInsertId();
                    if($used+(float)$weight<=100.02){
                        db_run(
                            'INSERT INTO assessment_component_allocations (structure_id,assessment_id,component_type,allocation_weight)
                             VALUES (?,?,"coursework",?)',
                            [$structure['id'],$assessment_id,(float)$weight]
                        );
                    }
                    db_run(
                        'INSERT INTO assignments
                            (offering_id,assessment_id,title,description,due_at,max_marks,file_path,file_name,file_type,file_size,publication_status)
                         VALUES (?,?,?,?,?,?,?,?,?,?,"draft")',
                        [
                            $offering_id,$assessment_id,$title,$description,$due_at,(float)$max_marks,
                            $stored_upload['path']??null,$original_name,$stored_upload['type']??null,
                            $stored_upload['size']??null,
                        ]
                    );
                    $new_assignment_id=(int)db()->lastInsertId();
                    audit_log(current_user()['id'],'assignment_created','Created draft assignment '.$new_assignment_id.' and assessment '.$assessment_id);
                    db()->commit();
                    $stored_upload=null;
                    flash('success',$used+(float)$weight<=100.02
                        ? 'Assignment saved as a draft.'
                        : 'Assignment saved as a draft. Adjust the coursework allocations before publishing.');
                }catch(Throwable $error){
                    if(db()->inTransaction()){
                        db()->rollBack();
                    }
                    if($stored_upload){
                        delete_learning_material_upload($stored_upload['path']);
                    }
                    if($error instanceof RuntimeException){
                        flash('danger',$error->getMessage());
                    }else{
                        error_log($error->getMessage());
                        flash('danger','The assignment could not be saved.');
                    }
                }
            }
            redirect('/lecturer/assignments.php');
        }
    }
}

$offerings=db_all('SELECT co.id,c.code,c.name FROM course_offerings co JOIN courses c ON c.id=co.course_id WHERE co.lecturer_id=? ORDER BY c.code',[current_user()['id']]);
$rows=db_all('SELECT a.*,c.code,c.name,(SELECT COUNT(*) FROM submissions s WHERE s.assignment_id=a.id) AS submission_count FROM assignments a JOIN course_offerings co ON co.id=a.offering_id JOIN courses c ON c.id=co.course_id WHERE co.lecturer_id=? ORDER BY a.due_at IS NULL,a.due_at',[current_user()['id']]);
$selected_assignment_id=(int)($_GET['assignment_id']??($rows[0]['id']??0));
$selected_assignment=db_one(
    'SELECT a.*,c.code,c.name FROM assignments a
     JOIN course_offerings co ON co.id=a.offering_id
     JOIN courses c ON c.id=co.course_id
     WHERE a.id=? AND co.lecturer_id=?',
    [$selected_assignment_id,current_user()['id']]
);
$submissions=$selected_assignment
    ? db_all(
        'SELECT sub.id,sub.file_path,sub.submitted_at,sub.marks,
                s.student_number,u.first_name,u.last_name
         FROM submissions sub
         JOIN students s ON s.id=sub.student_id
         JOIN users u ON u.id=s.user_id
         WHERE sub.assignment_id=?
         ORDER BY u.last_name,u.first_name',
        [$selected_assignment_id]
    )
    : [];
$grade_scale=get_active_scale();
$grade_bands=$grade_scale
    ? db_all('SELECT min_mark,max_mark,grade_letter FROM grade_bands WHERE scale_id=? ORDER BY min_mark',[$grade_scale['id']])
    : [];
$page_title='Assignments';
include __DIR__.'/../includes/header.php';
include __DIR__.'/../includes/sidebar.php';
?>
<main class="main-shell">
<header class="topbar"><div class="d-flex align-items-center gap-2"><button class="btn d-lg-none" onclick="toggleSidebar()"><i class="bi bi-list"></i></button><strong><?=e($page_title)?></strong></div><div class="user-chip"><div class="initials"><?=e($initials)?></div><strong><?=e($full_name)?></strong></div></header>
<div class="page-content">
<?php if(!empty($_SESSION['flash'])){$flash=$_SESSION['flash'];unset($_SESSION['flash']);?><div class="alert alert-<?=e($flash['type'])?>"><?=e($flash['message'])?></div><?php }?>
<div class="card p-4 mb-4"><h2 class="h5">Create Assignment</h2><form method="post" enctype="multipart/form-data" class="row g-3"><?=csrf_field()?>
<input type="hidden" name="action" value="create_assignment">
<div class="col-md-4"><label class="form-label">Course</label><select class="form-select" name="offering_id" required><?php foreach($offerings as $row):?><option value="<?=(int)$row['id']?>"><?=e($row['code'].' - '.$row['name'])?></option><?php endforeach;?></select></div>
<div class="col-md-4"><label class="form-label">Title</label><input class="form-control" name="title" required></div>
<div class="col-md-2"><label class="form-label">Due date and time</label><input class="form-control" type="datetime-local" name="due_at" required></div>
<div class="col-md-2"><label class="form-label">Maximum mark</label><input class="form-control" type="number" min="0.01" step="0.01" name="max_marks" required></div>
<div class="col-md-2"><label class="form-label">Coursework allocation</label><input class="form-control" type="number" min="0.01" max="100" step="0.01" name="weight" value="100" required></div>
<div class="col-12"><label class="form-label">Instructions</label><textarea class="form-control" name="description" rows="3"></textarea></div>
<div class="col-md-8"><label class="form-label">Assignment file</label><input class="form-control" type="file" name="assignment_file" accept=".pdf,.doc,.docx,.ppt,.pptx,.xls,.xlsx,.jpg,.jpeg,.png,.gif,.mp3,.wav,.ogg,.m4a,.mp4,.webm,.mov,.txt,.csv,.zip" required><div class="form-text">Required. Maximum file size: 20 MB.</div></div>
<div class="col-12"><button class="btn btn-maroon">Save as Draft</button></div></form></div>
<div class="card p-4 mb-4"><h2 class="h5">Assignments</h2><?php if(!$rows):?><div class="empty-state">No assignments created.</div><?php else:?><div class="table-responsive"><table class="table"><thead><tr><th>Course</th><th>Title</th><th>Due</th><th>File</th><th>Max mark</th><th>Submissions</th><th>Status</th><th></th></tr></thead><tbody><?php foreach($rows as $row):?><tr><td><?=e($row['code'].' '.$row['name'])?></td><td><?=e($row['title'])?></td><td><?=e($row['due_at']?date('d M Y, H:i',strtotime($row['due_at'])):'No deadline')?></td><td><?php if(!empty($row['file_name'])):?><a href="<?=e(BASE_URL.'/assessment_download.php?kind=assignment&id='.(int)$row['id'])?>"><?=e($row['file_name'])?></a><?php else:?>—<?php endif;?></td><td><?=e($row['max_marks'])?></td><td><?= (int)$row['submission_count'] ?></td><td><?=e(ucfirst($row['publication_status']))?></td><td><?php if($row['publication_status']==='draft'):?><form method="post" class="d-inline"><?=csrf_field()?><input type="hidden" name="action" value="publish_assignment"><input type="hidden" name="assignment_id" value="<?=(int)$row['id']?>"><button class="btn btn-sm btn-maroon">Publish</button></form><?php endif;?> <a class="btn btn-sm btn-outline-secondary" href="?assignment_id=<?=(int)$row['id']?>">Review submissions</a></td></tr><?php endforeach;?></tbody></table></div><?php endif;?></div>
<?php if($selected_assignment):?>
<div class="card p-4"><h2 class="h5">Submissions: <?=e($selected_assignment['code'].' · '.$selected_assignment['title'])?></h2><p class="text-muted">Maximum mark: <?=e($selected_assignment['max_marks'])?></p>
<?php if(!$submissions):?><div class="empty-state">No students have submitted this assignment yet.</div><?php else:?><form method="post"><?=csrf_field()?><input type="hidden" name="action" value="mark_submissions"><input type="hidden" name="assignment_id" value="<?=(int)$selected_assignment['id']?>">
<div class="table-responsive"><table class="table align-middle"><thead><tr><th>Student</th><th>Submitted</th><th>File</th><th>Mark / <?=e($selected_assignment['max_marks'])?></th><th>Zero-mark reason</th><th>Grade</th></tr></thead><tbody>
<?php foreach($submissions as $submission):$grade_letter='—';if($submission['marks']!==null && (float)$selected_assignment['max_marks']>0){$percentage=(float)$submission['marks']/(float)$selected_assignment['max_marks']*100;foreach($grade_bands as $band){if($percentage>=(float)$band['min_mark'] && $percentage<=(float)$band['max_mark']){$grade_letter=$band['grade_letter'];break;}}}?><tr data-submission-row data-max-mark="<?=e($selected_assignment['max_marks'])?>">
<td><?=e($submission['student_number'].' - '.$submission['first_name'].' '.$submission['last_name'])?></td>
<td><?=e(date('d M Y, H:i',strtotime($submission['submitted_at'])))?></td>
<td><a class="btn btn-sm btn-outline-secondary" href="<?=e(BASE_URL.'/lecturer/submission.php?id='.(int)$submission['id'])?>" target="_blank" rel="noopener"><i class="bi bi-eye me-1"></i>View file</a></td>
<td><input class="form-control" data-submission-mark type="number" step="0.01" min="0" max="<?=e($selected_assignment['max_marks'])?>" name="marks[<?=(int)$submission['id']?>]" value="<?=e($submission['marks'])?>"></td>
<td><input class="form-control" name="feedback[<?=(int)$submission['id']?>]" maxlength="1000" placeholder="Explain zero mark if applicable"></td>
<td><span data-submission-grade><?=e($grade_letter)?></span></td></tr><?php endforeach;?>
</tbody></table></div><button class="btn btn-maroon">Save Marks</button></form><?php endif;?></div>
<?php endif;?>
</div>
<?php if($submissions && $grade_bands):?><script>
const assignmentGradeBands=<?=json_encode($grade_bands,JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_AMP|JSON_HEX_QUOT)?>;
document.querySelectorAll('[data-submission-row]').forEach(row=>{
    const markInput=row.querySelector('[data-submission-mark]');
    const gradeOutput=row.querySelector('[data-submission-grade]');
    const updateGrade=()=>{
        if(markInput.value===''){gradeOutput.textContent='—';return;}
        const percentage=Number(markInput.value)/Number(row.dataset.maxMark)*100;
        const band=assignmentGradeBands.find(item=>percentage>=Number(item.min_mark)&&percentage<=Number(item.max_mark));
        gradeOutput.textContent=band?band.grade_letter:'—';
    };
    markInput.addEventListener('input',updateGrade);
});
</script><?php endif;?>
<?php include __DIR__.'/../includes/footer.php';?>
