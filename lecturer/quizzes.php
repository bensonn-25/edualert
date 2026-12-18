<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/../includes/db.php';
require_once __DIR__.'/../includes/helpers.php';
require_once __DIR__.'/../includes/auth.php';
require_once __DIR__.'/../includes/quizzes.php';
require_role('lecturer');

$user_id=(int)current_user()['id'];
if($_SERVER['REQUEST_METHOD']==='POST'){
    if(!csrf_check()){
        flash('danger','Your session expired. Please try again.');
        redirect('/lecturer/quizzes.php');
    }
    $action=is_string($_POST['action']??null)?$_POST['action']:'';
    $quiz_id=(int)($_POST['quiz_id']??0);
    if(in_array($action,['publish','close'],true)){
        $quiz=db_one(
            'SELECT q.*,co.lecturer_id FROM online_quizzes q
             JOIN course_offerings co ON co.id=q.offering_id
             WHERE q.id=? AND co.lecturer_id=?',
            [$quiz_id,$user_id]
        );
        if(!$quiz){
            flash('danger','Quiz not found in your course offerings.');
        }elseif($action==='publish'){
            $questions=db_all('SELECT question_marks FROM quiz_questions WHERE quiz_id=?',[$quiz_id]);
            $question_total=quiz_question_marks_total($questions);
            $required_total=(int)round((float)$quiz['max_marks']*100);
            $invalid=!$questions||$question_total!==$required_total||$quiz['status']!=='draft';
            $allocation=null;
            $component_total=0.0;
            if($quiz['category']==='graded'){
                $structure=db_one(
                    'SELECT id FROM assessment_structures WHERE offering_id=? AND status="active" ORDER BY version_number DESC LIMIT 1',
                    [$quiz['offering_id']]
                );
                $allocation=$structure?db_one(
                    'SELECT allocation_weight,component_type FROM assessment_component_allocations
                     WHERE structure_id=? AND assessment_id=?',
                    [$structure['id'],$quiz['assessment_id']]
                ):null;
                $component_total=$structure&&$allocation?(float)db_one(
                    'SELECT COALESCE(SUM(allocation_weight),0) AS total
                     FROM assessment_component_allocations WHERE structure_id=? AND component_type=?',
                    [$structure['id'],$allocation['component_type']]
                )['total']:0;
                if(!$structure||!$allocation||abs($component_total-100)>0.02){
                    $invalid=true;
                }
            }
            if($invalid){
                flash('danger','Add questions whose marks total the quiz maximum, and ensure graded quiz allocations total 100% in the active course structure.');
            }else{
                db()->beginTransaction();
                $changed=db_run(
                    'UPDATE online_quizzes SET status="published" WHERE id=? AND status="draft"',
                    [$quiz_id]
                );
                if($changed&&$quiz['assessment_id']){
                    db_run(
                        'UPDATE assessments SET publication_status="published" WHERE id=? AND publication_status="draft"',
                        [$quiz['assessment_id']]
                    );
                }
                if($changed){
                    $students=db_all(
                        'SELECT u.id FROM enrolments e
                         JOIN students s ON s.id=e.student_id
                         JOIN users u ON u.id=s.user_id
                         WHERE e.offering_id=? AND e.status="enrolled"',
                        [$quiz['offering_id']]
                    );
                    foreach($students as $student){
                        db_run(
                            'INSERT INTO notifications (user_id,message,link) VALUES (?,?,?)',
                            [$student['id'],'A new quiz is available: '.$quiz['title'],'/student/quizzes.php']
                        );
                    }
                    quiz_log($quiz_id,$user_id,'published');
                    audit_log($user_id,'online_quiz_published','Published quiz '.$quiz_id);
                    db()->commit();
                    flash('success','Quiz published. Its questions and settings are now locked.');
                }else{
                    db()->rollBack();
                    flash('warning','The quiz status changed. Reload and try again.');
                }
            }
        }else{
            if($quiz['status']!=='published'){
                flash('danger','Only a published quiz can be closed.');
            }else{
                db()->beginTransaction();
                db_run('UPDATE online_quizzes SET status="closed" WHERE id=? AND status="published"',[$quiz_id]);
                if($quiz['assessment_id']){
                    db_run('UPDATE assessments SET publication_status="closed" WHERE id=? AND publication_status="published"',[$quiz['assessment_id']]);
                }
                quiz_log($quiz_id,$user_id,'closed');
                audit_log($user_id,'online_quiz_closed','Closed quiz '.$quiz_id);
                db()->commit();
                flash('success','Quiz closed to new attempts.');
            }
        }
        redirect('/lecturer/quizzes.php');
    }

    $is_update=$action==='update';
    if(!in_array($action,['create','update'],true)){
        flash('danger','Invalid quiz action.');
        redirect('/lecturer/quizzes.php');
    }

    $existing_quiz=$is_update?db_one(
        'SELECT q.*,co.lecturer_id FROM online_quizzes q
         JOIN course_offerings co ON co.id=q.offering_id
         WHERE q.id=? AND co.lecturer_id=? AND q.status="draft"',
        [$quiz_id,$user_id]
    ):null;
    if($is_update&&!$existing_quiz){
        flash('danger','Only a draft quiz in your course offering can be edited.');
        redirect('/lecturer/quizzes.php');
    }
    $offering_id=(int)($existing_quiz['offering_id']??($_POST['offering_id']??0));
    $offering=db_one(
        'SELECT id FROM course_offerings WHERE id=? AND lecturer_id=?',
        [$offering_id,$user_id]
    );
    $title=trim(is_string($_POST['title']??null)?$_POST['title']:'');
    $instructions=trim(is_string($_POST['instructions']??null)?$_POST['instructions']:'');
    $category=$existing_quiz
        ?$existing_quiz['category']
        :(is_string($_POST['category']??null)?$_POST['category']:'');
    $topic_raw=$_POST['topic_id']??'0';
    $topic_id_valid=is_scalar($topic_raw)&&ctype_digit((string)$topic_raw);
    $topic_id=$topic_id_valid?(int)$topic_raw:-1;
    $max_raw=$_POST['max_marks']??'';
    $duration_raw=$_POST['duration_minutes']??'';
    $attempt_raw=$_POST['attempt_limit']??'';
    $opens_at=quiz_local_input_to_utc($_POST['opens_at']??null);
    $closes_at=quiz_local_input_to_utc($_POST['closes_at']??null);
    $release_mode=is_string($_POST['result_release_mode']??null)?$_POST['result_release_mode']:'';
    $release_at=$release_mode==='scheduled'?quiz_local_input_to_utc($_POST['result_release_at']??null):null;
    $closing_policy=is_string($_POST['closing_policy']??null)?$_POST['closing_policy']:'';
    $file=$_FILES['quiz_file']??null;
    $topic=$topic_id>0?db_one(
        'SELECT id FROM course_topics WHERE id=? AND offering_id=?',
        [$topic_id,$offering_id]
    ):null;
    $structure=$offering?db_one(
        'SELECT id FROM assessment_structures WHERE offering_id=? AND status="active" ORDER BY version_number DESC LIMIT 1',
        [$offering_id]
    ):null;
    $existing_assessment=$existing_quiz&&$existing_quiz['assessment_id']?db_one(
        'SELECT a.component_type,allocation.allocation_weight
         FROM assessments a LEFT JOIN assessment_component_allocations allocation
           ON allocation.assessment_id=a.id AND allocation.structure_id=?
         WHERE a.id=?',
        [$structure['id']??0,$existing_quiz['assessment_id']]
    ):null;
    $component_type=$existing_assessment
        ?$existing_assessment['component_type']
        :(is_string($_POST['component_type']??null)?$_POST['component_type']:'');
    $weight_raw=$existing_assessment
        ?$existing_assessment['allocation_weight']
        :($_POST['weight']??'');
    $component=$category==='graded'&&$structure?db_one(
        'SELECT component_type FROM assessment_components WHERE structure_id=? AND component_type=?',
        [$structure['id'],$component_type]
    ):null;
    $file_missing=!is_array($file)||(int)($file['error']??UPLOAD_ERR_NO_FILE)===UPLOAD_ERR_NO_FILE;
    $invalid=!$offering||$title===''||strlen($title)>120||strlen($instructions)>10000
        ||!in_array($category,['practice','graded'],true)
        ||!$topic_id_valid
        ||($topic_id>0&&!$topic)
        ||!is_numeric($max_raw)||(float)$max_raw<=0||(float)$max_raw>999.99
        ||!is_scalar($duration_raw)||!ctype_digit((string)$duration_raw)||(int)$duration_raw<1||(int)$duration_raw>600
        ||!is_scalar($attempt_raw)||!ctype_digit((string)$attempt_raw)||(int)$attempt_raw<1||(int)$attempt_raw>10
        ||!$opens_at||!$closes_at||$opens_at>=$closes_at
        ||!in_array($closing_policy,['hard_stop','full_duration'],true)
        ||!in_array($release_mode,['automatic','scheduled','manual'],true)
        ||($release_mode==='scheduled'&&(!$release_at||$release_at<$closes_at))
        ||($file_missing&&!$is_update)
        ||($category==='graded'&&(!$structure||!$component
            ||!is_numeric($weight_raw)||(float)$weight_raw<=0||(float)$weight_raw>100));
    if($invalid){
        flash('danger','Complete all required fields. Check the schedule, quiz limits, result-release time, upload, and graded-course allocation.');
        redirect('/lecturer/quizzes.php?offering_id='.$offering_id);
    }
    $assessment_due_at=quiz_utc_datetime($closes_at)
        ->setTimezone(quiz_timezone('Africa/Kampala'))
        ->format('Y-m-d H:i:s');

    $stored_upload=null;
    $old_file_path=$existing_quiz['file_path']??null;
    try{
        if(!$file_missing){
            $stored_upload=store_learning_material_upload($file);
        }
        if($stored_upload){
            $original_name=basename((string)($file['name']??''));
            $original_name=preg_replace('/[\x00-\x1F\x7F]/','',$original_name)?:'Quiz file';
            $original_name=substr($original_name,0,255);
            $file_details=[
                'path'=>$stored_upload['path'],
                'name'=>$original_name,
                'type'=>$stored_upload['type'],
                'size'=>$stored_upload['size'],
            ];
        }else{
            $file_details=[
                'path'=>$existing_quiz['file_path'],
                'name'=>$existing_quiz['file_name'],
                'type'=>$existing_quiz['file_type'],
                'size'=>$existing_quiz['file_size'],
            ];
        }
        db()->beginTransaction();
        if(!$is_update){
            $assessment_id=null;
            if($category==='graded'){
                db_run(
                    'INSERT INTO assessments
                        (offering_id,title,type,component_type,max_marks,weight,due_at,file_path,file_name,file_type,file_size,publication_status,created_by)
                     VALUES (?,?, "quiz",?,?,?,?,?,?,?,?,"draft",?)',
                    [
                        $offering_id,$title,$component_type,round((float)$max_raw,2),round((float)$weight_raw,2),
                        $assessment_due_at,$file_details['path'],$file_details['name'],$file_details['type'],$file_details['size'],$user_id,
                    ]
                );
                $assessment_id=(int)db()->lastInsertId();
                db_run(
                    'INSERT INTO assessment_component_allocations (structure_id,assessment_id,component_type,allocation_weight)
                     VALUES (?,?,?,?)',
                    [$structure['id'],$assessment_id,$component_type,round((float)$weight_raw,2)]
                );
            }
            db_run(
                'INSERT INTO online_quizzes
                    (offering_id,assessment_id,topic_id,title,instructions,category,max_marks,opens_at,closes_at,
                     duration_minutes,closing_policy,attempt_limit,result_release_mode,result_release_at,
                     show_correct_answers,shuffle_questions,shuffle_options,file_path,file_name,file_type,file_size,created_by)
                 VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
                [
                    $offering_id,$assessment_id,$topic_id>0?$topic_id:null,$title,$instructions?:null,$category,
                    round((float)$max_raw,2),$opens_at,$closes_at,(int)$duration_raw,$closing_policy,(int)$attempt_raw,
                    $release_mode,$release_at,
                    isset($_POST['show_correct_answers'])?1:0,isset($_POST['shuffle_questions'])?1:0,
                    isset($_POST['shuffle_options'])?1:0,$file_details['path'],$file_details['name'],
                    $file_details['type'],$file_details['size'],$user_id,
                ]
            );
            $quiz_id=(int)db()->lastInsertId();
            quiz_log($quiz_id,$user_id,'created');
            audit_log($user_id,'online_quiz_created','Created '.$category.' quiz '.$quiz_id);
        }else{
            $quiz_id=(int)$existing_quiz['id'];
            $question_total=(int)round((float)db_one(
                'SELECT COALESCE(SUM(question_marks),0) AS total FROM quiz_questions WHERE quiz_id=?',
                [$quiz_id]
            )['total']*100);
            if($question_total>(int)round((float)$max_raw*100)){
                throw new DomainException('The maximum mark cannot be lower than the marks already assigned to its questions.');
            }
            db_run(
                'UPDATE online_quizzes SET topic_id=?,title=?,instructions=?,max_marks=?,opens_at=?,closes_at=?,
                    duration_minutes=?,closing_policy=?,attempt_limit=?,result_release_mode=?,result_release_at=?,
                    show_correct_answers=?,shuffle_questions=?,shuffle_options=?,file_path=?,file_name=?,file_type=?,file_size=?
                 WHERE id=? AND status="draft"',
                [
                    $topic_id>0?$topic_id:null,$title,$instructions?:null,round((float)$max_raw,2),$opens_at,$closes_at,
                    (int)$duration_raw,$closing_policy,(int)$attempt_raw,$release_mode,$release_at,
                    isset($_POST['show_correct_answers'])?1:0,isset($_POST['shuffle_questions'])?1:0,
                    isset($_POST['shuffle_options'])?1:0,$file_details['path'],$file_details['name'],
                    $file_details['type'],$file_details['size'],$quiz_id,
                ]
            );
            if($existing_quiz['assessment_id']){
                db_run(
                    'UPDATE assessments SET title=?,max_marks=?,due_at=?,file_path=?,file_name=?,file_type=?,file_size=?
                     WHERE id=? AND publication_status="draft"',
                    [
                        $title,round((float)$max_raw,2),$assessment_due_at,$file_details['path'],$file_details['name'],
                        $file_details['type'],$file_details['size'],$existing_quiz['assessment_id'],
                    ]
                );
            }
            quiz_log($quiz_id,$user_id,'settings_updated');
            audit_log($user_id,'online_quiz_updated','Updated draft quiz '.$quiz_id);
        }
        db()->commit();
        $cleanup_failed=$stored_upload&&$old_file_path&&$old_file_path!==$stored_upload['path']
            ?!delete_learning_material_upload($old_file_path)
            :false;
        $stored_upload=null;
        if($cleanup_failed){
            error_log('Previous quiz upload could not be removed for quiz '.$quiz_id);
            flash('warning','The quiz was saved, but its previous file could not be removed. Ask an administrator to check the private upload folder.');
        }else{
            flash('success',$is_update?'Draft quiz updated.':'Quiz draft saved. Add questions before publishing.');
        }
        redirect('/lecturer/quiz_questions.php?quiz_id='.$quiz_id);
    }catch(Throwable $error){
        if(db()->inTransaction()){
            db()->rollBack();
        }
        if($stored_upload){
            if(!delete_learning_material_upload($stored_upload['path'])){
                error_log('Temporary quiz upload could not be removed after a failed save.');
            }
        }
        if($error instanceof DomainException||$error instanceof RuntimeException){
            flash('danger',$error->getMessage());
        }else{
            error_log($error->getMessage());
            flash('danger','The quiz could not be saved.');
        }
        redirect('/lecturer/quizzes.php?offering_id='.$offering_id);
    }
}

$offerings=db_all(
    'SELECT co.id,c.code,c.name FROM course_offerings co
     JOIN courses c ON c.id=co.course_id WHERE co.lecturer_id=? ORDER BY c.code',
    [$user_id]
);
$offering_ids=array_map('intval',array_column($offerings,'id'));
$edit_id=(int)($_GET['edit_id']??0);
$editing=$edit_id?db_one(
    'SELECT q.* FROM online_quizzes q
     JOIN course_offerings co ON co.id=q.offering_id
     WHERE q.id=? AND co.lecturer_id=? AND q.status="draft"',
    [$edit_id,$user_id]
):null;
if($edit_id&&!$editing){
    flash('danger','Only your draft quizzes can be edited.');
}
$offering_id=(int)($editing['offering_id']??($_GET['offering_id']??($offering_ids[0]??0)));
if(!in_array($offering_id,$offering_ids,true)){
    $offering_id=(int)($offering_ids[0]??0);
    $editing=null;
}
$topics=$offering_id?db_all('SELECT id,title FROM course_topics WHERE offering_id=? ORDER BY position,title',[$offering_id]):[];
$structure=$offering_id?db_one(
    'SELECT id FROM assessment_structures WHERE offering_id=? AND status="active" ORDER BY version_number DESC LIMIT 1',
    [$offering_id]
):null;
$components=$structure?db_all(
    'SELECT component_type,component_name FROM assessment_components WHERE structure_id=? ORDER BY FIELD(component_type,"coursework","exam","other")',
    [$structure['id']]
):[];
$editing_assessment=$editing&&$editing['assessment_id']?db_one(
    'SELECT a.component_type,allocation.allocation_weight
     FROM assessments a LEFT JOIN assessment_component_allocations allocation
       ON allocation.assessment_id=a.id AND allocation.structure_id=?
     WHERE a.id=?',
    [$structure['id']??0,$editing['assessment_id']]
):null;
$edit_opens=$editing?quiz_utc_datetime($editing['opens_at']):null;
$edit_closes=$editing?quiz_utc_datetime($editing['closes_at']):null;
$edit_release=$editing&&$editing['result_release_at']?quiz_utc_datetime($editing['result_release_at']):null;
$local_opens=$edit_opens?$edit_opens->setTimezone(quiz_timezone('Africa/Kampala'))->format('Y-m-d\TH:i'):'';
$local_closes=$edit_closes?$edit_closes->setTimezone(quiz_timezone('Africa/Kampala'))->format('Y-m-d\TH:i'):'';
$local_release=$edit_release?$edit_release->setTimezone(quiz_timezone('Africa/Kampala'))->format('Y-m-d\TH:i'):'';
$quizzes=$offering_id?db_all(
    'SELECT q.*,c.code,c.name AS course_name,t.title AS topic_title,
            (SELECT COUNT(*) FROM quiz_questions qq WHERE qq.quiz_id=q.id) AS question_count,
            (SELECT COUNT(*) FROM quiz_attempts qa WHERE qa.quiz_id=q.id) AS attempt_count,
            (SELECT COUNT(*) FROM quiz_attempts qa WHERE qa.quiz_id=q.id AND qa.status="pending_marking") AS pending_count
     FROM online_quizzes q
     JOIN course_offerings co ON co.id=q.offering_id
     JOIN courses c ON c.id=co.course_id
     LEFT JOIN course_topics t ON t.id=q.topic_id
     WHERE q.offering_id=? ORDER BY q.created_at DESC,q.id DESC',
    [$offering_id]
):[];
$page_title='Quizzes';
include __DIR__.'/../includes/header.php';
include __DIR__.'/../includes/sidebar.php';
?>
<main class="main-shell">
<header class="topbar"><div class="d-flex align-items-center gap-2"><button class="btn d-lg-none" onclick="toggleSidebar()"><i class="bi bi-list"></i></button><strong><?=e($page_title)?></strong></div><div class="user-chip"><div class="initials"><?=e($initials)?></div><strong><?=e($full_name)?></strong></div></header>
<div class="page-content lecturer-dashboard">
<?php if(!empty($_SESSION['flash'])){$flash=$_SESSION['flash'];unset($_SESSION['flash']);?><div class="alert alert-<?=e($flash['type'])?>"><?=e($flash['message'])?></div><?php }?>
<div class="lecturer-dashboard-heading"><div><h1 class="h3 mb-1">Quiz Management</h1><p class="text-muted mb-0">Create secure, timed quizzes for your course offerings.</p></div></div>
<?php if(!$offerings):?><div class="alert alert-info">No course offerings have been assigned to your account.</div><?php else:?>
<form method="get" class="card p-3 mb-3"><label class="form-label" for="offeringSelect">Course offering</label><select class="form-select" id="offeringSelect" name="offering_id" onchange="this.form.submit()"><?php foreach($offerings as $offering):?><option value="<?=(int)$offering['id']?>" <?=$offering_id===(int)$offering['id']?'selected':''?>><?=e($offering['code'].' · '.$offering['name'])?></option><?php endforeach;?></select></form>
<section class="card p-4 mb-4">
<h2 class="h5"><?=$editing?'Edit quiz draft':'Create quiz draft'?></h2>
<p class="small text-muted">Times are entered and displayed in East Africa Time. The required quiz file is also available to enrolled students.</p>
<p class="small text-muted">For graded quizzes, every attempt is retained and the lecturer chooses which fully marked attempt counts for each student's course mark. Random selection is not used.</p>
<form method="post" enctype="multipart/form-data" class="row g-3">
<?=csrf_field()?><input type="hidden" name="action" value="<?=$editing?'update':'create'?>"><input type="hidden" name="offering_id" value="<?=$offering_id?>"><?php if($editing):?><input type="hidden" name="quiz_id" value="<?=(int)$editing['id']?>"><?php endif;?>
<div class="col-md-6"><label class="form-label">Quiz title</label><input class="form-control" name="title" maxlength="120" value="<?=e($editing['title']??'')?>" required></div>
<div class="col-md-3"><label class="form-label">Category</label><select class="form-select" name="category" id="quizCategory" <?=$editing?'disabled':''?>><option value="practice" <?=($editing['category']??'practice')==='practice'?'selected':''?>>Practice (not an official mark)</option><option value="graded" <?=($editing['category']??'')==='graded'?'selected':''?>>Graded (uses course component)</option></select><?php if($editing):?><input type="hidden" name="category" value="<?=e($editing['category'])?>"><?php endif;?></div>
<div class="col-md-3"><label class="form-label">Topic (optional)</label><select class="form-select" name="topic_id"><option value="0">Course-wide</option><?php foreach($topics as $topic):?><option value="<?=(int)$topic['id']?>" <?=((int)($editing['topic_id']??0)===(int)$topic['id'])?'selected':''?>><?=e($topic['title'])?></option><?php endforeach;?></select></div>
<div class="col-12"><label class="form-label">Instructions</label><textarea class="form-control" name="instructions" rows="3" maxlength="10000"><?=e($editing['instructions']??'')?></textarea></div>
<div class="col-md-3"><label class="form-label">Maximum marks</label><input class="form-control" type="number" step="0.01" min="0.01" max="999.99" name="max_marks" value="<?=e($editing['max_marks']??'')?>" required></div>
<div class="col-md-3"><label class="form-label">Duration (minutes)</label><input class="form-control" type="number" min="1" max="600" name="duration_minutes" value="<?=e($editing['duration_minutes']??20)?>" required></div>
<div class="col-md-3"><label class="form-label">Attempt limit</label><input class="form-control" type="number" min="1" max="10" name="attempt_limit" value="<?=e($editing['attempt_limit']??1)?>" required></div>
<div class="col-md-3"><label class="form-label">Closing policy</label><select class="form-select" name="closing_policy"><option value="hard_stop" <?=($editing['closing_policy']??'hard_stop')==='hard_stop'?'selected':''?>>Attempt must finish by closing time</option><option value="full_duration" <?=($editing['closing_policy']??'')==='full_duration'?'selected':''?>>Allow full duration after closing</option></select></div>
<div class="col-md-3"><label class="form-label">Opening date and time (EAT)</label><input class="form-control" type="datetime-local" name="opens_at" value="<?=e($local_opens)?>" required></div>
<div class="col-md-3"><label class="form-label">Closing date and time (EAT)</label><input class="form-control" type="datetime-local" name="closes_at" value="<?=e($local_closes)?>" required></div>
<div class="col-md-3"><label class="form-label">Results release</label><select class="form-select" name="result_release_mode" id="releaseMode"><option value="manual" <?=($editing['result_release_mode']??'manual')==='manual'?'selected':''?>>Lecturer releases</option><option value="automatic" <?=($editing['result_release_mode']??'')==='automatic'?'selected':''?>>Automatically after marking</option><option value="scheduled" <?=($editing['result_release_mode']??'')==='scheduled'?'selected':''?>>At scheduled time</option></select></div>
<div class="col-md-3" id="releaseAtField"><label class="form-label">Release date and time (EAT)</label><input class="form-control" type="datetime-local" name="result_release_at" value="<?=e($local_release)?>"></div>
<div class="col-md-4 graded-setting"><label class="form-label">Course component</label><select class="form-select" name="component_type" <?=$editing?'disabled':''?>><?php foreach($components as $component):?><option value="<?=e($component['component_type'])?>" <?=($editing_assessment['component_type']??'coursework')===$component['component_type']?'selected':''?>><?=e($component['component_name'])?></option><?php endforeach;?></select></div>
<div class="col-md-2 graded-setting"><label class="form-label">Component allocation (%)</label><input class="form-control" type="number" min="0.01" max="100" step="0.01" name="weight" value="<?=e($editing_assessment['allocation_weight']??100)?>" <?=$editing?'disabled':''?>></div>
<div class="col-md-6"><label class="form-label">Quiz file (required)</label><input class="form-control" type="file" name="quiz_file" accept=".pdf,.doc,.docx,.ppt,.pptx,.txt,.zip" <?=$editing?'':'required'?>><div class="form-text"><?=$editing?'Leave empty to keep the current file.':'Maximum file size: 20 MB.'?></div></div>
<div class="col-12 d-flex flex-wrap gap-3">
<div class="form-check"><input class="form-check-input" type="checkbox" name="show_correct_answers" id="showAnswers" <?=!empty($editing['show_correct_answers'])?'checked':''?>><label class="form-check-label" for="showAnswers">Show correct answers after results are released</label></div>
<div class="form-check"><input class="form-check-input" type="checkbox" name="shuffle_questions" id="shuffleQuestions" <?=!empty($editing['shuffle_questions'])?'checked':''?>><label class="form-check-label" for="shuffleQuestions">Shuffle question order</label></div>
<div class="form-check"><input class="form-check-input" type="checkbox" name="shuffle_options" id="shuffleOptions" <?=!empty($editing['shuffle_options'])?'checked':''?>><label class="form-check-label" for="shuffleOptions">Shuffle answer options</label></div>
</div>
<div class="col-12"><button class="btn btn-maroon"><?=$editing?'Save Changes':'Save as Draft and Add Questions'?></button> <?php if($editing):?><a class="btn btn-outline-secondary" href="<?=e(BASE_URL.'/lecturer/quizzes.php?offering_id='.$offering_id)?>">Cancel</a><?php endif;?></div>
</form>
</section>
<section class="card lecturer-panel">
<div class="lecturer-panel-heading"><h2 class="h6 mb-0">My Quizzes</h2><span><?=count($quizzes)?> total</span></div>
<?php if(!$quizzes):?><div class="lecturer-empty"><i class="bi bi-ui-checks"></i><span>No quizzes have been created for this offering.</span></div><?php else:?><div class="table-responsive p-3"><table class="table align-middle"><thead><tr><th>Quiz</th><th>Marks / Duration</th><th>Availability</th><th>Progress</th><th>Status</th><th>Actions</th></tr></thead><tbody>
<?php foreach($quizzes as $quiz):?><tr>
<td><strong><?=e($quiz['title'])?></strong><small class="d-block text-muted"><?=e(ucfirst($quiz['category']))?><?=$quiz['topic_title']?' · '.e($quiz['topic_title']):''?></small></td>
<td><?=e($quiz['max_marks'])?> marks · <?=e($quiz['duration_minutes'])?> min · <?=e($quiz['attempt_limit'])?> attempt(s)</td>
<td><small>Opens <?=e(quiz_format_local_datetime($quiz['opens_at']))?><br>Closes <?=e(quiz_format_local_datetime($quiz['closes_at']))?></small></td>
<td><?=e($quiz['question_count'])?> questions · <?=e($quiz['attempt_count'])?> attempts<?php if((int)$quiz['pending_count']>0):?><small class="d-block text-warning"><?=e($quiz['pending_count'])?> awaiting marking</small><?php endif;?></td>
<td><span class="badge bg-<?=$quiz['status']==='published'?'success':($quiz['status']==='closed'?'secondary':'warning text-dark')?>"><?=e(ucfirst($quiz['status']))?></span></td>
<td class="text-nowrap"><a class="btn btn-sm btn-outline-secondary" href="<?=e(BASE_URL.'/lecturer/quiz_questions.php?quiz_id='.(int)$quiz['id'])?>"><?= $quiz['status']==='draft'?'Questions':'View' ?></a> <a class="btn btn-sm btn-outline-secondary" href="<?=e(BASE_URL.'/lecturer/quiz_attempts.php?quiz_id='.(int)$quiz['id'])?>">Attempts</a>
<?php if($quiz['status']==='draft'):?><a class="btn btn-sm btn-outline-secondary" href="<?=e(BASE_URL.'/lecturer/quizzes.php?offering_id='.$offering_id.'&edit_id='.(int)$quiz['id'])?>">Edit</a><form method="post" class="d-inline"><?=csrf_field()?><input type="hidden" name="action" value="publish"><input type="hidden" name="quiz_id" value="<?=(int)$quiz['id']?>"><button class="btn btn-sm btn-maroon">Publish</button></form><?php elseif($quiz['status']==='published'):?><form method="post" class="d-inline" onsubmit="return confirm('Close this quiz to new attempts? Existing attempts keep their saved deadline.');"><?=csrf_field()?><input type="hidden" name="action" value="close"><input type="hidden" name="quiz_id" value="<?=(int)$quiz['id']?>"><button class="btn btn-sm btn-outline-danger">Close</button></form><?php endif;?>
</td></tr><?php endforeach;?>
</tbody></table></div><?php endif;?>
</section>
<?php endif;?>
</div>
<script>
const categoryField = document.getElementById('quizCategory');
const gradedFields = document.querySelectorAll('.graded-setting');
const releaseMode = document.getElementById('releaseMode');
const releaseAtField = document.getElementById('releaseAtField');
function updateQuizFields() {
    if (!categoryField || !releaseMode || !releaseAtField) return;
    gradedFields.forEach((field) => {
        field.hidden = categoryField.value !== 'graded';
        field.querySelectorAll('select,input').forEach((input) => {
            input.required = categoryField.value === 'graded';
        });
    });
    releaseAtField.hidden = releaseMode.value !== 'scheduled';
    releaseAtField.querySelector('input').required = releaseMode.value === 'scheduled';
}
if (categoryField && releaseMode && releaseAtField) {
    categoryField.addEventListener('change', updateQuizFields);
    releaseMode.addEventListener('change', updateQuizFields);
    updateQuizFields();
}
</script>
<?php include __DIR__.'/../includes/footer.php';?>
