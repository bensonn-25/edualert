<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/../includes/db.php';
require_once __DIR__.'/../includes/helpers.php';
require_once __DIR__.'/../includes/auth.php';
require_once __DIR__.'/../includes/quizzes.php';
require_role('lecturer');

$user_id=(int)current_user()['id'];
$quiz_id=(int)($_GET['quiz_id']??$_POST['quiz_id']??0);
$quiz=db_one(
    'SELECT q.*,co.lecturer_id,c.code,c.name AS course_name
     FROM online_quizzes q JOIN course_offerings co ON co.id=q.offering_id
     JOIN courses c ON c.id=co.course_id
     WHERE q.id=? AND co.lecturer_id=?',
    [$quiz_id,$user_id]
);
if(!$quiz){
    http_response_code(404);
    exit('Quiz not found.');
}

if($_SERVER['REQUEST_METHOD']==='POST'){
    if(!csrf_check()){
        flash('danger','Your session expired. Please try again.');
        redirect('/lecturer/quiz_attempts.php?quiz_id='.$quiz_id);
    }
    $action=is_string($_POST['action']??null)?$_POST['action']:'';
    if($action==='select_attempt'){
        $attempt_id=(int)($_POST['attempt_id']??0);
        $attempt=db_one(
            'SELECT id,enrolment_id FROM quiz_attempts
             WHERE id=? AND quiz_id=? AND status="marked"',
            [$attempt_id,$quiz_id]
        );
        if($quiz['category']!=='graded'||!$quiz['assessment_id']||!$attempt){
            flash('danger','Select a completed, fully marked attempt from a graded quiz.');
        }else{
            $pdo=db();
            try{
                $pdo->beginTransaction();
                $locked=db_one(
                    'SELECT status FROM quiz_attempts WHERE id=? AND quiz_id=? FOR UPDATE',
                    [$attempt_id,$quiz_id]
                );
                if(!$locked||$locked['status']!=='marked'){
                    throw new DomainException('The selected attempt is not fully marked.');
                }
                db_run(
                    'INSERT INTO quiz_mark_selections (quiz_id,enrolment_id,attempt_id,selected_by)
                     VALUES (?,?,?,?)
                     ON DUPLICATE KEY UPDATE attempt_id=VALUES(attempt_id),selected_by=VALUES(selected_by),selected_at=CURRENT_TIMESTAMP',
                    [$quiz_id,$attempt['enrolment_id'],$attempt_id,$user_id]
                );
                quiz_sync_graded_mark($quiz_id,(int)$attempt['enrolment_id'],$user_id);
                quiz_log($quiz_id,$user_id,'attempt_selected',$attempt_id,'Selected for official course mark');
                audit_log($user_id,'quiz_attempt_selected_for_mark','Selected attempt '.$attempt_id.' for quiz '.$quiz_id);
                $pdo->commit();
                flash('success','The selected attempt is now a draft course mark awaiting the normal approval process.');
            }catch(DomainException|RuntimeException $error){
                if($pdo->inTransaction())$pdo->rollBack();
                flash('danger',$error->getMessage());
            }catch(Throwable $error){
                if($pdo->inTransaction())$pdo->rollBack();
                error_log($error->getMessage());
                flash('danger','The selected attempt could not be saved as the course mark.');
            }
        }
    }elseif($action==='mark'){
        $attempt_id=(int)($_POST['attempt_id']??0);
        $attempt=db_one(
            'SELECT * FROM quiz_attempts WHERE id=? AND quiz_id=? AND status="pending_marking"',
            [$attempt_id,$quiz_id]
        );
        $marks=$_POST['marks']??[];
        $feedbacks=$_POST['feedback']??[];
        $manual_answers=$attempt?db_all(
            'SELECT a.id,a.marks_awarded,q.question_marks,q.question_type
             FROM quiz_answers a JOIN quiz_questions q ON q.id=a.question_id
             WHERE a.attempt_id=? AND q.question_type IN ("short_answer","essay") ORDER BY q.position',
            [$attempt_id]
        ):[];
        $entries=[];
        $invalid=!$attempt||!is_array($marks)||!is_array($feedbacks)||!$manual_answers;
        if(!$invalid){
            foreach($manual_answers as $answer){
                $raw=$marks[$answer['id']]??null;
                $feedback=$feedbacks[$answer['id']]??'';
                if(!is_scalar($raw)||!is_numeric($raw)||!is_scalar($feedback)
                    ||(float)$raw<0||(float)$raw>(float)$answer['question_marks']
                    ||((float)$raw===0.0&&strlen(trim((string)$feedback))<5)
                    ||strlen((string)$feedback)>5000){
                    $invalid=true;
                    break;
                }
                $entries[]=[
                    'answer_id'=>(int)$answer['id'],
                    'marks'=>round((float)$raw,2),
                    'feedback'=>trim((string)$feedback)?:null,
                ];
            }
        }
        if($invalid){
            flash('danger','Enter valid marks for every written answer. Marks must be within each question maximum; zero marks require a brief reason.');
        }else{
            $pdo=db();
            try{
                $pdo->beginTransaction();
                $locked=db_one(
                    'SELECT status FROM quiz_attempts WHERE id=? AND quiz_id=? FOR UPDATE',
                    [$attempt_id,$quiz_id]
                );
                if(!$locked||$locked['status']!=='pending_marking'){
                    throw new DomainException('This attempt has already been marked.');
                }
                foreach($entries as $entry){
                    db_run(
                        'UPDATE quiz_answers SET marks_awarded=?,feedback=? WHERE id=? AND attempt_id=?',
                        [$entry['marks'],$entry['feedback'],$entry['answer_id'],$attempt_id]
                    );
                }
                $unmarked=db_one(
                    'SELECT a.id FROM quiz_answers a JOIN quiz_questions q ON q.id=a.question_id
                     WHERE a.attempt_id=? AND q.question_type IN ("short_answer","essay")
                       AND a.marks_awarded IS NULL LIMIT 1',
                    [$attempt_id]
                );
                if($unmarked){
                    throw new DomainException('Every written response must be marked before the result can be finalized.');
                }
                $total=(float)db_one('SELECT COALESCE(SUM(marks_awarded),0) AS total FROM quiz_answers WHERE attempt_id=?',[$attempt_id])['total'];
                $objective=(float)db_one(
                    'SELECT COALESCE(SUM(a.marks_awarded),0) AS total FROM quiz_answers a
                     JOIN quiz_questions q ON q.id=a.question_id
                     WHERE a.attempt_id=? AND q.question_type IN ("multiple_choice","true_false")',
                    [$attempt_id]
                )['total'];
                db_run(
                    'UPDATE quiz_attempts SET status="marked",objective_marks=?,final_marks=? WHERE id=?',
                    [$objective,$total,$attempt_id]
                );
                quiz_log($quiz_id,$user_id,'marked',$attempt_id);
                audit_log($user_id,'quiz_attempt_marked','Marked quiz '.$quiz_id.' attempt '.$attempt_id);
                $pdo->commit();
                if($quiz['category']==='graded'){
                    try{
                        quiz_sync_graded_mark($quiz_id,(int)$attempt['enrolment_id'],$user_id);
                    }catch(Throwable $error){
                        error_log($error->getMessage());
                        flash('warning','The quiz result was marked, but its course mark could not be queued for approval. Review the mark sheet before publishing.');
                    }
                }
                if(empty($_SESSION['flash'])){
                    flash('success','Attempt marked. The result remains subject to the configured release policy.');
                }
            }catch(DomainException $error){
                if($pdo->inTransaction())$pdo->rollBack();
                flash('danger',$error->getMessage());
            }catch(Throwable $error){
                if($pdo->inTransaction())$pdo->rollBack();
                error_log($error->getMessage());
                flash('danger','The attempt marks could not be saved.');
            }
        }
    }elseif($action==='release'){
        $pending=(int)db_one(
            'SELECT COUNT(*) AS total FROM quiz_attempts WHERE quiz_id=? AND status="pending_marking"',
            [$quiz_id]
        )['total'];
        $in_progress=db_one(
            'SELECT id FROM quiz_attempts WHERE quiz_id=? AND status="in_progress" LIMIT 1',
            [$quiz_id]
        );
        $quiz_close=quiz_utc_datetime($quiz['closes_at']);
        $release_at=quiz_utc_datetime($quiz['result_release_at']);
        if(!empty($quiz['results_released_at'])){
            flash('info','Quiz results have already been released.');
        }elseif($quiz['result_release_mode']!=='manual'){
            flash('info','This quiz uses automatic or scheduled result release.');
        }elseif(($quiz['status']==='published'&&$quiz_close&&quiz_now_utc()<$quiz_close)||$in_progress){
            flash('danger','Close the quiz and wait for every active attempt to be submitted before releasing results.');
        }elseif($pending>0){
            flash('danger','Mark all submitted written answers before releasing quiz results.');
        }else{
            db()->beginTransaction();
            db_run(
                'UPDATE online_quizzes SET results_released_at=? WHERE id=? AND results_released_at IS NULL',
                [quiz_now_utc()->format('Y-m-d H:i:s'),$quiz_id]
            );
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
                    [$student['id'],'Results have been released for '.$quiz['title'],'/student/quizzes.php']
                );
            }
            quiz_log($quiz_id,$user_id,'results_released');
            audit_log($user_id,'quiz_results_released','Released results for quiz '.$quiz_id);
            db()->commit();
            flash('success','Quiz results have been released to students.');
        }
    }else{
        flash('danger','Invalid quiz action.');
    }
    redirect('/lecturer/quiz_attempts.php?quiz_id='.$quiz_id);
}

$attempts=db_all(
    'SELECT qa.*,e.student_id,s.registration_number,u.first_name,u.last_name,
            selection.attempt_id AS selected_for_course_mark
     FROM quiz_attempts qa
     JOIN enrolments e ON e.id=qa.enrolment_id
     JOIN students s ON s.id=e.student_id
     JOIN users u ON u.id=s.user_id
     LEFT JOIN quiz_mark_selections selection
       ON selection.quiz_id=qa.quiz_id AND selection.enrolment_id=qa.enrolment_id
     WHERE qa.quiz_id=? ORDER BY qa.submitted_at DESC,qa.started_at DESC',
    [$quiz_id]
);
$official_mark_locked=$quiz['assessment_id']?(bool)db_one(
    'SELECT id FROM assessment_mark_sheets WHERE assessment_id=?
     AND status IN ("submitted","approved","published") ORDER BY version_number DESC LIMIT 1',
    [$quiz['assessment_id']]
):false;
$release_time=quiz_utc_datetime($quiz['result_release_at']);
$can_release=$quiz['result_release_mode']==='manual'
    &&!$quiz['results_released_at']
    &&($quiz['result_release_mode']!=='scheduled'||($release_time&&quiz_now_utc()>=$release_time))
    &&!db_one('SELECT id FROM quiz_attempts WHERE quiz_id=? AND status IN ("pending_marking","in_progress") LIMIT 1',[$quiz_id])
    &&!($quiz['status']==='published'&&quiz_utc_datetime($quiz['closes_at'])&&quiz_now_utc()<quiz_utc_datetime($quiz['closes_at']));
$page_title='Quiz Attempts';
include __DIR__.'/../includes/header.php';
include __DIR__.'/../includes/sidebar.php';
?>
<main class="main-shell">
<header class="topbar"><div class="d-flex align-items-center gap-2"><button class="btn d-lg-none" onclick="toggleSidebar()"><i class="bi bi-list"></i></button><strong><?=e($page_title)?></strong></div><div class="user-chip"><div class="initials"><?=e($initials)?></div><strong><?=e($full_name)?></strong></div></header>
<div class="page-content lecturer-dashboard">
<?php if(!empty($_SESSION['flash'])){$flash=$_SESSION['flash'];unset($_SESSION['flash']);?><div class="alert alert-<?=e($flash['type'])?>"><?=e($flash['message'])?></div><?php }?>
<a href="<?=e(BASE_URL.'/lecturer/quizzes.php?offering_id='.(int)$quiz['offering_id'])?>">← Back to quizzes</a>
<div class="d-flex flex-wrap justify-content-between align-items-start gap-3 mt-2 mb-3"><div><h1 class="h3 mb-1"><?=e($quiz['title'])?></h1><p class="text-muted mb-0"><?=e($quiz['code'].' · '.$quiz['course_name'])?> · <?=count($attempts)?> attempt(s)</p></div><div class="text-end"><span class="badge bg-secondary"><?=e(ucfirst($quiz['status']))?></span><div class="small text-muted mt-1">Results: <?=e(ucfirst($quiz['result_release_mode']))?></div></div></div>
<?php if($quiz['category']==='graded'):?><div class="alert alert-info">All student attempts are listed below. Select the fully marked attempt that should count toward each student's course mark. The selected mark remains a draft until submitted through the normal academic approval process. Random selection is not used.</div><?php endif;?>
<?php if($quiz['result_release_mode']==='manual'&&!$quiz['results_released_at']):?><form method="post" class="card p-3 mb-3 d-flex flex-row flex-wrap justify-content-between align-items-center gap-2"><?=csrf_field()?><input type="hidden" name="action" value="release"><input type="hidden" name="quiz_id" value="<?=$quiz_id?>"><div><strong>Release results</strong><div class="small text-muted">Students see marks and feedback once released.</div></div><button class="btn btn-maroon" <?=$can_release?'':'disabled'?>>Release Results</button></form><?php elseif($quiz['result_release_mode']==='scheduled'):?><div class="alert alert-info">Results are scheduled for <?=e(quiz_format_local_datetime($quiz['result_release_at']))?> EAT and become available automatically after all attempts are submitted and marked.</div><?php elseif($quiz['results_released_at']):?><div class="alert alert-success">Results released <?=e(quiz_format_local_datetime($quiz['results_released_at']))?> EAT.</div><?php endif;?>
<?php if(!$attempts):?><div class="card p-4 text-muted">No student attempts have been submitted yet.</div><?php else:?>
<?php foreach($attempts as $attempt):$name=trim($attempt['first_name'].' '.$attempt['last_name']);$answers=db_all(
    'SELECT a.*,q.prompt,q.question_type,q.question_marks,q.position,
            o.option_text AS selected_option
     FROM quiz_answers a JOIN quiz_questions q ON q.id=a.question_id
     LEFT JOIN quiz_question_options o ON o.id=a.selected_option_id
     WHERE a.attempt_id=? ORDER BY q.position',
    [$attempt['id']]
);?><section class="card p-4 mb-3"><div class="d-flex flex-wrap justify-content-between gap-3"><div><h2 class="h5 mb-1"><?=e($name)?> <small class="text-muted"><?=e($attempt['registration_number'])?></small></h2><div class="small text-muted">Attempt <?=e($attempt['attempt_number'])?> · Started <?=e(quiz_format_local_datetime($attempt['started_at']))?> EAT<?=$attempt['submitted_at']?' · Submitted '.e(quiz_format_local_datetime($attempt['submitted_at'])).' EAT':''?></div></div><div class="text-end"><span class="badge bg-<?=$attempt['status']==='marked'?'success':($attempt['status']==='pending_marking'?'warning text-dark':'secondary')?>"><?=e(ucwords(str_replace('_',' ',$attempt['status'])))?></span><?php if($attempt['final_marks']!==null):?><div class="mt-1"><?=e($attempt['final_marks'])?> / <?=e($quiz['max_marks'])?></div><?php endif;?></div></div>
<?php if($attempt['status']==='pending_marking'):?><form method="post" class="mt-3"><?=csrf_field()?><input type="hidden" name="action" value="mark"><input type="hidden" name="quiz_id" value="<?=$quiz_id?>"><input type="hidden" name="attempt_id" value="<?=(int)$attempt['id']?>">
<?php foreach($answers as $answer):?><article class="border-top py-3"><div class="d-flex justify-content-between"><strong>Question <?=e($answer['position'])?> · <?=e(ucwords(str_replace('_',' ',$answer['question_type'])))?></strong><span>Maximum <?=e($answer['question_marks'])?></span></div><div class="mt-2"><?=nl2br(e($answer['prompt']))?></div><?php if($answer['question_type']==='multiple_choice'||$answer['question_type']==='true_false'):?><div class="mt-2">Answer: <?=e($answer['selected_option']??'No answer')?> · <?=e($answer['marks_awarded'])?> marks</div><?php else:?><div class="mt-2"><strong>Student response:</strong><div><?=nl2br(e($answer['answer_text']??''))?:'<span class="text-muted">No response</span>'?></div></div><div class="row g-2 mt-1"><div class="col-md-3"><label class="form-label">Marks awarded</label><input class="form-control" type="number" step="0.01" min="0" max="<?=e($answer['question_marks'])?>" name="marks[<?=(int)$answer['id']?>]" value="<?=e($answer['marks_awarded']??'')?>" required></div><div class="col-md-9"><label class="form-label">Feedback (required for zero marks)</label><input class="form-control" name="feedback[<?=(int)$answer['id']?>]" maxlength="5000" value="<?=e($answer['feedback']??'')?>"></div></div><?php endif;?></article><?php endforeach;?>
<button class="btn btn-maroon mt-2">Save Marks</button></form>
<?php elseif($attempt['status']==='marked'):?><details class="mt-3"><summary>Review answers and marks</summary><div class="pt-2"><?php foreach($answers as $answer):?><article class="border-top py-3"><strong>Question <?=e($answer['position'])?> · <?=e($answer['marks_awarded'])?> / <?=e($answer['question_marks'])?></strong><div class="mt-2"><?=nl2br(e($answer['prompt']))?></div><?php if($answer['selected_option']!==null):?><div class="mt-1">Selected: <?=e($answer['selected_option'])?></div><?php elseif($answer['answer_text']!==null):?><div class="mt-1"><?=nl2br(e($answer['answer_text']))?></div><?php endif;?><?php if($answer['feedback']):?><div class="small text-muted mt-1"><?=nl2br(e($answer['feedback']))?></div><?php endif;?></article><?php endforeach;?></div></details><?php endif;?>
<?php if($quiz['category']==='graded'&&$attempt['status']==='marked'):?><?php if((int)$attempt['selected_for_course_mark']===(int)$attempt['id']):?><div class="mt-3"><span class="badge bg-success">Selected for course mark</span> · <?=e($attempt['final_marks'])?> / <?=e($quiz['max_marks'])?></div><?php else:?><form method="post" class="mt-3"><?=csrf_field()?><input type="hidden" name="action" value="select_attempt"><input type="hidden" name="quiz_id" value="<?=$quiz_id?>"><input type="hidden" name="attempt_id" value="<?=(int)$attempt['id']?>"><button class="btn btn-sm btn-outline-primary" <?=$official_mark_locked?'disabled':''?>>Use this attempt for course mark</button></form><?php endif;?><?php endif;?>
</section><?php endforeach;?>
<?php endif;?>
</div></main>
<?php include __DIR__.'/../includes/footer.php';?>
