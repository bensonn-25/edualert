<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/../includes/db.php';
require_once __DIR__.'/../includes/helpers.php';
require_once __DIR__.'/../includes/auth.php';
require_once __DIR__.'/../includes/quizzes.php';
require_role('student');

function quiz_page_json(int $status, array $data): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data);
    exit;
}

function quiz_finalize_attempt(int $attempt_id, int $quiz_id, int $enrolment_id): array
{
    $pdo=db();
    $pdo->beginTransaction();
    try{
        $attempt=db_one(
            'SELECT * FROM quiz_attempts WHERE id=? AND quiz_id=? AND enrolment_id=? FOR UPDATE',
            [$attempt_id,$quiz_id,$enrolment_id]
        );
        if(!$attempt){
            throw new DomainException('Quiz attempt not found.');
        }
        if($attempt['status']!=='in_progress'){
            $pdo->commit();
            return $attempt;
        }
        $quiz=db_one('SELECT * FROM online_quizzes WHERE id=?',[$quiz_id]);
        $questions=db_all(
            'SELECT q.* FROM quiz_attempt_questions aq
             JOIN quiz_questions q ON q.id=aq.question_id
             WHERE aq.attempt_id=? ORDER BY aq.position',
            [$attempt_id]
        );
        $objective_marks=0.0;
        $needs_marking=false;
        foreach($questions as $question){
            $answer=db_one(
                'SELECT * FROM quiz_answers WHERE attempt_id=? AND question_id=?',
                [$attempt_id,$question['id']]
            );
            if(!$answer){
                db_run(
                    'INSERT INTO quiz_answers (attempt_id,question_id,answered_at) VALUES (?,?,?)',
                    [$attempt_id,$question['id'],quiz_now_utc()->format('Y-m-d H:i:s')]
                );
                $answer=db_one(
                    'SELECT * FROM quiz_answers WHERE attempt_id=? AND question_id=?',
                    [$attempt_id,$question['id']]
                );
            }
            if(in_array($question['question_type'],['multiple_choice','true_false'],true)){
                $correct=$answer['selected_option_id']?db_one(
                    'SELECT is_correct FROM quiz_question_options WHERE id=? AND question_id=?',
                    [$answer['selected_option_id'],$question['id']]
                ):null;
                $marks=$correct&&(int)$correct['is_correct']===1?(float)$question['question_marks']:0.0;
                db_run(
                    'UPDATE quiz_answers SET marks_awarded=? WHERE id=?',
                    [$marks,$answer['id']]
                );
                $objective_marks+=$marks;
            }else{
                $needs_marking=true;
            }
        }
        $now=quiz_now_utc()->format('Y-m-d H:i:s');
        $status=$needs_marking?'pending_marking':'marked';
        db_run(
            'UPDATE quiz_attempts SET submitted_at=?,status=?,objective_marks=?,final_marks=? WHERE id=?',
            [$now,$status,$objective_marks,$needs_marking?null:$objective_marks,$attempt_id]
        );
        $student=db_one(
            'SELECT s.user_id FROM enrolments e JOIN students s ON s.id=e.student_id WHERE e.id=?',
            [$enrolment_id]
        );
        quiz_log($quiz_id,(int)$student['user_id'],'submitted',$attempt_id);
        $pdo->commit();
        $updated=db_one('SELECT * FROM quiz_attempts WHERE id=?',[$attempt_id]);
        if($status==='marked'&&$quiz['category']==='graded'){
            try{
                quiz_sync_graded_mark($quiz_id,$enrolment_id);
            }catch(Throwable $error){
                error_log($error->getMessage());
                flash('warning','Your quiz was submitted, but its course mark could not be queued for approval. Please contact your lecturer.');
            }
        }
        return $updated;
    }catch(Throwable $error){
        if($pdo->inTransaction()){
            $pdo->rollBack();
        }
        throw $error;
    }
}

$student=current_student();
if(!$student){
    http_response_code(403);
    exit('Student profile not found.');
}
$user_id=(int)current_user()['id'];
$quiz_id=(int)($_GET['id']??$_POST['quiz_id']??0);
$quiz=db_one(
    'SELECT q.*,co.id AS offering_id,c.code,c.name AS course_name,t.title AS topic_title,
            u.first_name AS lecturer_first_name,u.last_name AS lecturer_last_name,e.id AS enrolment_id
     FROM online_quizzes q
     JOIN course_offerings co ON co.id=q.offering_id
     JOIN courses c ON c.id=co.course_id
     JOIN enrolments e ON e.offering_id=co.id AND e.student_id=? AND e.status="enrolled"
     JOIN users u ON u.id=co.lecturer_id
     LEFT JOIN course_topics t ON t.id=q.topic_id
     WHERE q.id=?',
    [(int)$student['id'],$quiz_id]
);
if(!$quiz||$quiz['status']==='draft'){
    http_response_code(404);
    exit('Quiz not found.');
}
$enrolment_id=(int)$quiz['enrolment_id'];
$all_attempts=db_all(
    'SELECT * FROM quiz_attempts WHERE quiz_id=? AND enrolment_id=? ORDER BY attempt_number DESC',
    [$quiz_id,$enrolment_id]
);

if($_SERVER['REQUEST_METHOD']==='POST'){
    if(!csrf_check()){
        if(($_POST['action']??'')==='save_answer'){
            quiz_page_json(403,['saved'=>false,'message'=>'Your session expired. Reload the page before continuing.']);
        }
        flash('danger','Your session expired. Please try again.');
        redirect('/student/quiz.php?id='.$quiz_id);
    }
    $action=is_string($_POST['action']??null)?$_POST['action']:'';
    if($action==='start'){
        $pdo=db();
        try{
            $pdo->beginTransaction();
            $locked_quiz=db_one('SELECT * FROM online_quizzes WHERE id=? FOR UPDATE',[$quiz_id]);
            if(!$locked_quiz){
                throw new DomainException('This quiz is no longer available.');
            }
            $existing=db_one(
                'SELECT * FROM quiz_attempts WHERE quiz_id=? AND enrolment_id=? AND status="in_progress" ORDER BY attempt_number DESC LIMIT 1',
                [$quiz_id,$enrolment_id]
            );
            if($existing){
                $pdo->commit();
                redirect('/student/quiz.php?id='.$quiz_id.'&attempt_id='.(int)$existing['id']);
            }
            $now=quiz_now_utc();
            $opens=quiz_utc_datetime($locked_quiz['opens_at']??null);
            $closes=quiz_utc_datetime($locked_quiz['closes_at']??null);
            if(!$locked_quiz||$locked_quiz['status']!=='published'||!$opens||!$closes||$now<$opens||$now>=$closes){
                throw new DomainException('This quiz is not currently available.');
            }
            $attempt_count=(int)db_one(
                'SELECT COUNT(*) AS total FROM quiz_attempts WHERE quiz_id=? AND enrolment_id=?',
                [$quiz_id,$enrolment_id]
            )['total'];
            if($attempt_count>=(int)$locked_quiz['attempt_limit']){
                throw new DomainException('You have used all attempts allowed for this quiz.');
            }
            $questions=db_all('SELECT id,position,question_type FROM quiz_questions WHERE quiz_id=? ORDER BY position,id',[$quiz_id]);
            if(!$questions){
                throw new DomainException('The quiz does not have any questions yet.');
            }
            $attempt_deadline=$now->modify('+'.(int)$locked_quiz['duration_minutes'].' minutes');
            if($locked_quiz['closing_policy']==='hard_stop'&&$attempt_deadline>$closes){
                $attempt_deadline=$closes;
            }
            db_run(
                'INSERT INTO quiz_attempts (quiz_id,enrolment_id,attempt_number,started_at,deadline_at)
                 VALUES (?,?,?,?,?)',
                [
                    $quiz_id,$enrolment_id,$attempt_count+1,$now->format('Y-m-d H:i:s'),
                    $attempt_deadline->format('Y-m-d H:i:s'),
                ]
            );
            $attempt_id=(int)$pdo->lastInsertId();
            if((int)$locked_quiz['shuffle_questions']===1){
                shuffle($questions);
            }
            foreach($questions as $position=>$question){
                db_run(
                    'INSERT INTO quiz_attempt_questions (attempt_id,question_id,position) VALUES (?,?,?)',
                    [$attempt_id,$question['id'],$position+1]
                );
                $options=db_all('SELECT id FROM quiz_question_options WHERE question_id=? ORDER BY position,id',[$question['id']]);
                if((int)$locked_quiz['shuffle_options']===1){
                    shuffle($options);
                }
                foreach($options as $option_position=>$option){
                    db_run(
                        'INSERT INTO quiz_attempt_question_options (attempt_id,question_id,option_id,position) VALUES (?,?,?,?)',
                        [$attempt_id,$question['id'],$option['id'],$option_position+1]
                    );
                }
            }
            quiz_log($quiz_id,$user_id,'started',$attempt_id);
            audit_log($user_id,'quiz_attempt_started','Started quiz '.$quiz_id.' attempt '.$attempt_id);
            $pdo->commit();
            redirect('/student/quiz.php?id='.$quiz_id.'&attempt_id='.$attempt_id);
        }catch(DomainException $error){
            if($pdo->inTransaction())$pdo->rollBack();
            flash('danger',$error->getMessage());
            redirect('/student/quiz.php?id='.$quiz_id);
        }catch(Throwable $error){
            if($pdo->inTransaction())$pdo->rollBack();
            error_log($error->getMessage());
            flash('danger','The quiz attempt could not be started.');
            redirect('/student/quiz.php?id='.$quiz_id);
        }
    }elseif($action==='save_answer'){
        $attempt_id=(int)($_POST['attempt_id']??0);
        $question_id=(int)($_POST['question_id']??0);
        $pdo=db();
        try{
            $pdo->beginTransaction();
            $attempt=db_one(
                'SELECT * FROM quiz_attempts WHERE id=? AND quiz_id=? AND enrolment_id=? FOR UPDATE',
                [$attempt_id,$quiz_id,$enrolment_id]
            );
            if(!$attempt||$attempt['status']!=='in_progress'){
                throw new DomainException('This attempt is no longer accepting answers.');
            }
            $deadline=quiz_utc_datetime($attempt['deadline_at']);
            if(!$deadline||quiz_now_utc()>=$deadline){
                $pdo->rollBack();
                $attempt=quiz_finalize_attempt($attempt_id,$quiz_id,$enrolment_id);
                quiz_page_json(409,['saved'=>false,'expired'=>true,'status'=>$attempt['status']]);
            }
            $question=db_one(
                'SELECT q.id,q.question_type FROM quiz_attempt_questions aq
                 JOIN quiz_questions q ON q.id=aq.question_id
                 WHERE aq.attempt_id=? AND aq.question_id=?',
                [$attempt_id,$question_id]
            );
            if(!$question){
                throw new DomainException('This question is not part of your attempt.');
            }
            $selected_option_id=null;
            $answer_text=null;
            if(in_array($question['question_type'],['multiple_choice','true_false'],true)){
                $raw_option=$_POST['selected_option_id']??'';
                if($raw_option!==''){
                    if(!is_scalar($raw_option)||!ctype_digit((string)$raw_option)){
                        throw new DomainException('Invalid answer option.');
                    }
                    $selected_option_id=(int)$raw_option;
                    $option=db_one(
                        'SELECT option_id FROM quiz_attempt_question_options
                         WHERE attempt_id=? AND question_id=? AND option_id=?',
                        [$attempt_id,$question_id,$selected_option_id]
                    );
                    if(!$option){
                        throw new DomainException('Invalid answer option.');
                    }
                }
            }else{
                $raw_answer=$_POST['answer_text']??'';
                if(!is_string($raw_answer)||strlen($raw_answer)>50000){
                    throw new DomainException('Answers must be no longer than 50,000 characters.');
                }
                $answer_text=$raw_answer;
            }
            db_run(
                'INSERT INTO quiz_answers (attempt_id,question_id,selected_option_id,answer_text,answered_at)
                 VALUES (?,?,?,?,?)
                 ON DUPLICATE KEY UPDATE selected_option_id=VALUES(selected_option_id),
                    answer_text=VALUES(answer_text),answered_at=VALUES(answered_at)',
                [$attempt_id,$question_id,$selected_option_id,$answer_text,quiz_now_utc()->format('Y-m-d H:i:s')]
            );
            $pdo->commit();
            quiz_page_json(200,['saved'=>true]);
        }catch(DomainException $error){
            if($pdo->inTransaction())$pdo->rollBack();
            quiz_page_json(422,['saved'=>false,'message'=>$error->getMessage()]);
        }catch(Throwable $error){
            if($pdo->inTransaction())$pdo->rollBack();
            error_log($error->getMessage());
            quiz_page_json(500,['saved'=>false,'message'=>'Answer could not be saved.']);
        }
    }elseif($action==='submit'){
        $attempt_id=(int)($_POST['attempt_id']??0);
        try{
            $attempt=quiz_finalize_attempt($attempt_id,$quiz_id,$enrolment_id);
            audit_log($user_id,'quiz_attempt_submitted','Submitted quiz '.$quiz_id.' attempt '.$attempt_id);
            flash('success','Your quiz attempt has been submitted.');
            redirect('/student/quiz.php?id='.$quiz_id.'&attempt_id='.$attempt_id);
        }catch(Throwable $error){
            error_log($error->getMessage());
            flash('danger',$error instanceof DomainException?$error->getMessage():'Your quiz could not be submitted. Please try again.');
            redirect('/student/quiz.php?id='.$quiz_id.'&attempt_id='.$attempt_id);
        }
    }
    flash('danger','Invalid quiz action.');
    redirect('/student/quiz.php?id='.$quiz_id);
}

$attempt_id=(int)($_GET['attempt_id']??0);
$attempt=$attempt_id?db_one(
    'SELECT * FROM quiz_attempts WHERE id=? AND quiz_id=? AND enrolment_id=?',
    [$attempt_id,$quiz_id,$enrolment_id]
):null;
if($attempt_id>0&&!$attempt){
    http_response_code(404);
    exit('Quiz attempt not found.');
}
if(!$attempt){
    foreach($all_attempts as $prior_attempt){
        if($prior_attempt['status']==='in_progress'){
            $attempt=$prior_attempt;
            break;
        }
    }
}
if($attempt&&$attempt['status']==='in_progress'){
    $deadline=quiz_utc_datetime($attempt['deadline_at']);
    if(!$deadline||quiz_now_utc()>=$deadline){
        try{
            $attempt=quiz_finalize_attempt((int)$attempt['id'],$quiz_id,$enrolment_id);
            flash('info','The time limit ended and your saved answers were submitted automatically.');
        }catch(Throwable $error){
            error_log($error->getMessage());
            flash('danger','The expired attempt could not be finalized. Reload the page or contact your lecturer.');
        }
    }
}
$all_attempts=db_all(
    'SELECT * FROM quiz_attempts WHERE quiz_id=? AND enrolment_id=? ORDER BY attempt_number DESC',
    [$quiz_id,$enrolment_id]
);
$attempt_count=count($all_attempts);
$opens=quiz_utc_datetime($quiz['opens_at']);
$closes=quiz_utc_datetime($quiz['closes_at']);
$now=quiz_now_utc();
$is_available=$quiz['status']==='published'&&$opens&&$closes&&$now>=$opens&&$now<$closes;
$can_start=$is_available&&$attempt_count<(int)$quiz['attempt_limit']&&(!$attempt||$attempt['status']!=='in_progress');
$released=$attempt?quiz_result_is_released($quiz,$attempt):false;
$remaining_seconds=0;
if($attempt&&$attempt['status']==='in_progress'){
    $deadline=quiz_utc_datetime($attempt['deadline_at']);
    $remaining_seconds=$deadline?max(0,$deadline->getTimestamp()-quiz_now_utc()->getTimestamp()):0;
}
$questions=[];
$answers=[];
if($attempt&&$attempt['status']==='in_progress'){
    $questions=db_all(
        'SELECT q.*,aq.position AS attempt_position FROM quiz_attempt_questions aq
         JOIN quiz_questions q ON q.id=aq.question_id WHERE aq.attempt_id=? ORDER BY aq.position',
        [$attempt['id']]
    );
    foreach($questions as &$question){
        $question['options']=db_all(
            'SELECT o.id,o.option_text,ao.position FROM quiz_attempt_question_options ao
             JOIN quiz_question_options o ON o.id=ao.option_id
             WHERE ao.attempt_id=? AND ao.question_id=? ORDER BY ao.position',
            [$attempt['id'],$question['id']]
        );
        $question['answer']=db_one(
            'SELECT selected_option_id,answer_text FROM quiz_answers WHERE attempt_id=? AND question_id=?',
            [$attempt['id'],$question['id']]
        );
    }
    unset($question);
}elseif($attempt&&$released){
    $questions=db_all(
        'SELECT q.*,a.selected_option_id,a.answer_text,a.marks_awarded,a.feedback,
                selected.option_text AS selected_text
         FROM quiz_attempt_questions aq
         JOIN quiz_questions q ON q.id=aq.question_id
         LEFT JOIN quiz_answers a ON a.attempt_id=aq.attempt_id AND a.question_id=aq.question_id
         LEFT JOIN quiz_question_options selected ON selected.id=a.selected_option_id
         WHERE aq.attempt_id=? ORDER BY aq.position',
        [$attempt['id']]
    );
    foreach($questions as &$question){
        if((int)$quiz['show_correct_answers']===1
            &&in_array($question['question_type'],['multiple_choice','true_false'],true)){
            $question['correct_option']=db_one(
                'SELECT option_text FROM quiz_question_options WHERE question_id=? AND is_correct=1 LIMIT 1',
                [$question['id']]
            )['option_text']??null;
        }
    }
    unset($question);
}
$lecturer_name=trim($quiz['lecturer_first_name'].' '.$quiz['lecturer_last_name']);
$page_title=$quiz['title'];
include __DIR__.'/../includes/header.php';
include __DIR__.'/../includes/sidebar.php';
?>
<main class="main-shell">
<header class="topbar"><div class="d-flex align-items-center gap-2"><button class="btn d-lg-none" onclick="toggleSidebar()"><i class="bi bi-list"></i></button><strong><?=e($page_title)?></strong></div><div class="user-chip"><div class="initials"><?=e($initials)?></div><strong><?=e($full_name)?></strong></div></header>
<div class="page-content">
<?php if(!empty($_SESSION['flash'])){$flash=$_SESSION['flash'];unset($_SESSION['flash']);?><div class="alert alert-<?=e($flash['type'])?>"><?=e($flash['message'])?></div><?php }?>
<a href="<?=e(BASE_URL.'/student/quizzes.php')?>">← Back to quizzes</a>
<div class="card p-4 mt-3"><div class="d-flex flex-wrap justify-content-between gap-3"><div><h1 class="h4 mb-1"><?=e($quiz['title'])?></h1><p class="text-muted mb-0"><?=e($quiz['code'].' · '.$quiz['course_name'])?><?=$quiz['topic_title']?' · '.e($quiz['topic_title']):''?></p></div><span class="badge bg-<?=$quiz['category']==='graded'?'primary':'info text-dark'?>"><?=e(ucfirst($quiz['category']))?> quiz</span></div>
<div class="row g-3 mt-2"><div class="col-md-3"><strong>Opens</strong><div><?=e(quiz_format_local_datetime($quiz['opens_at']))?> EAT</div></div><div class="col-md-3"><strong>Closes</strong><div><?=e(quiz_format_local_datetime($quiz['closes_at']))?> EAT</div></div><div class="col-md-2"><strong>Duration</strong><div><?=e($quiz['duration_minutes'])?> minutes</div></div><div class="col-md-2"><strong>Maximum</strong><div><?=e($quiz['max_marks'])?> marks</div></div><div class="col-md-2"><strong>Attempts</strong><div><?=e($attempt_count)?> / <?=e($quiz['attempt_limit'])?></div></div></div>
<div class="mt-3"><strong>Lecturer</strong><div><?=e($lecturer_name)?></div></div>
<?php if($quiz['instructions']):?><div class="mt-3"><strong>Instructions</strong><div><?=nl2br(e($quiz['instructions']))?></div><?php endif;?>
<div class="mt-3"><a href="<?=e(BASE_URL.'/quiz_download.php?id='.$quiz_id)?>"><i class="bi bi-download me-1"></i><?=e($quiz['file_name'])?></a></div>
<?php if($quiz['closing_policy']==='hard_stop'):?><p class="small text-muted mt-3 mb-0">Your attempt must be submitted by the closing time. The server enforces the deadline.</p><?php else:?><p class="small text-muted mt-3 mb-0">You may use the full duration if you start before closing.</p><?php endif;?>
</div>
<?php if($all_attempts):?><section class="card p-4 mt-3"><h2 class="h5">Your attempts</h2><?php foreach($all_attempts as $prior_attempt):$prior_released=quiz_result_is_released($quiz,$prior_attempt);?><div class="d-flex flex-wrap justify-content-between align-items-center gap-2 border-top py-2"><div><strong>Attempt <?=e($prior_attempt['attempt_number'])?></strong> · <?=e(ucwords(str_replace('_',' ',$prior_attempt['status'])))?><div class="small text-muted"><?=e(quiz_format_local_datetime($prior_attempt['started_at']))?> EAT<?=$prior_attempt['submitted_at']?' · Submitted '.e(quiz_format_local_datetime($prior_attempt['submitted_at'])).' EAT':''?></div></div><div class="d-flex align-items-center gap-2"><?php if($prior_released):?><span class="small"><?=e($prior_attempt['final_marks'])?> / <?=e($quiz['max_marks'])?></span><?php endif;?><a class="btn btn-sm btn-outline-secondary" href="<?=e(BASE_URL.'/student/quiz.php?id='.$quiz_id.'&attempt_id='.(int)$prior_attempt['id'])?>"><?=$prior_released?'View results':($prior_attempt['status']==='in_progress'?'Continue':'View status')?></a></div></div><?php endforeach;?></section><?php endif;?>
<?php if($attempt&&$attempt['status']==='in_progress'):?>
<div class="d-flex justify-content-between align-items-center my-3"><h2 class="h5 mb-0">Attempt <?=e($attempt['attempt_number'])?></h2><div class="alert alert-warning mb-0">Time remaining: <strong id="quizTimer">--:--</strong></div></div>
<form method="post" id="quizAttemptForm"><?=csrf_field()?><input type="hidden" name="action" value="submit"><input type="hidden" name="quiz_id" value="<?=$quiz_id?>"><input type="hidden" name="attempt_id" value="<?=(int)$attempt['id']?>">
<div class="card p-3 mb-3"><div>Progress: <strong><span id="answeredCount">0</span> / <?=e(count($questions))?></strong> answered</div><div class="progress my-2" role="progressbar" aria-label="Quiz answer progress"><div class="progress-bar" id="quizProgress" style="width:0%"></div></div><nav class="d-flex flex-wrap gap-2" aria-label="Question navigation"><?php foreach($questions as $index=>$question):?><a class="btn btn-sm btn-outline-secondary question-nav" href="#question-<?=(int)$question['id']?>" data-question-id="<?=(int)$question['id']?>">Q<?=e($index+1)?></a><?php endforeach;?></nav></div>
<?php foreach($questions as $index=>$question):?><section class="card p-4 mb-3" id="question-<?=(int)$question['id']?>"><div class="d-flex justify-content-between"><strong>Question <?=e($index+1)?> of <?=e(count($questions))?></strong><span><?=e($question['question_marks'])?> marks</span></div><div class="mt-3"><?=nl2br(e($question['prompt']))?></div>
<?php if(in_array($question['question_type'],['multiple_choice','true_false'],true)):foreach($question['options'] as $option):?><label class="d-block border rounded p-2 mt-2"><input class="form-check-input me-2 quiz-option" type="radio" name="question_<?=e($question['id'])?>" value="<?=(int)$option['id']?>" data-question-id="<?=(int)$question['id']?>" <?=((int)($question['answer']['selected_option_id']??0)===(int)$option['id'])?'checked':''?>><?=e($option['option_text'])?></label><?php endforeach;?>
<?php else:?><textarea class="form-control mt-3 quiz-text-answer" rows="<?=$question['question_type']==='essay'?8:4?>" maxlength="50000" data-question-id="<?=(int)$question['id']?>" placeholder="Type your answer"><?=e($question['answer']['answer_text']??'')?></textarea><?php endif;?>
<div class="d-flex justify-content-between mt-3"><?php if($index>0):?><a class="btn btn-sm btn-outline-secondary" href="#question-<?=(int)$questions[$index-1]['id']?>">Previous Question</a><?php else:?><span></span><?php endif;?><?php if($index<count($questions)-1):?><a class="btn btn-sm btn-outline-secondary" href="#question-<?=(int)$questions[$index+1]['id']?>">Next Question</a><?php endif;?></div>
</section><?php endforeach;?>
<div class="d-flex flex-wrap gap-2 align-items-center"><button class="btn btn-maroon" type="submit" onclick="return confirm('Submit your quiz now? You will not be able to change answers.');">Submit Quiz</button><span id="saveStatus" class="small text-muted">Answers save automatically as you work.</span></div>
</form>
<?php elseif($attempt&&$attempt['status']!=='in_progress'):?>
<div class="card p-4 mt-3"><h2 class="h5">Attempt <?=e($attempt['attempt_number'])?></h2><p>Status: <strong><?=e(ucwords(str_replace('_',' ',$attempt['status'])))?></strong></p><p>Submitted: <?=e(quiz_format_local_datetime($attempt['submitted_at']))?> EAT</p>
<?php if($released):?><p class="mb-0">Score: <strong><?=e($attempt['final_marks'])?> / <?=e($quiz['max_marks'])?></strong></p><?php else:?><p class="mb-0 text-muted"><?=$attempt['status']==='pending_marking'?'Your written answers are awaiting lecturer marking.':'Results will be available when released by your lecturer.'?></p><?php endif;?></div>
<?php if($released):foreach($questions as $question):?><section class="card p-4 mt-3"><div class="d-flex justify-content-between"><strong><?=e(ucwords(str_replace('_',' ',$question['question_type'])))?></strong><span><?=e($question['marks_awarded']??'Pending')?> / <?=e($question['question_marks'])?> marks</span></div><div class="mt-2"><?=nl2br(e($question['prompt']))?></div><?php if($question['selected_text']!==null):?><div class="mt-3"><strong>Your answer:</strong> <?=e($question['selected_text'])?></div><?php elseif($question['answer_text']!==null):?><div class="mt-3"><strong>Your answer:</strong><div><?=nl2br(e($question['answer_text']))?></div></div><?php endif;?><?php if(!empty($question['correct_option'])):?><div class="mt-2 text-success"><strong>Correct answer:</strong> <?=e($question['correct_option'])?></div><?php endif;?><?php if($question['feedback']):?><div class="mt-2"><strong>Feedback:</strong> <?=nl2br(e($question['feedback']))?></div><?php endif;?></section><?php endforeach;endif;?>
<?php elseif($can_start):?>
<div class="card p-4 mt-3"><h2 class="h5">Before you start</h2><p>Your timer begins immediately when you start. Answers are saved automatically, but you should maintain a stable connection and submit before the displayed deadline.</p><form method="post" onsubmit="return confirm('Start this timed quiz now? The timer begins immediately.');"><?=csrf_field()?><input type="hidden" name="action" value="start"><input type="hidden" name="quiz_id" value="<?=$quiz_id?>"><button class="btn btn-maroon">Start Quiz</button></form></div>
<?php elseif($attempt_count>=(int)$quiz['attempt_limit']):?><div class="alert alert-info mt-3">You have used all attempts allowed for this quiz.</div>
<?php elseif($quiz['status']!=='published'):?><div class="alert alert-secondary mt-3">This quiz is closed and is not accepting new attempts.</div>
<?php elseif($opens&&$now<$opens):?><div class="alert alert-info mt-3">This quiz will open <?=e(quiz_format_local_datetime($quiz['opens_at']))?> EAT. The Start Quiz button is unavailable until then.</div>
<?php elseif($closes&&$now>=$closes):?><div class="alert alert-secondary mt-3">The quiz closing time has passed.</div><?php endif;?>
<?php if($attempt&&$attempt['status']!=='in_progress'&&$can_start):?><div class="card p-3 mt-3 d-flex flex-row flex-wrap justify-content-between align-items-center gap-2"><span>You may start another attempt.</span><form method="post" onsubmit="return confirm('Start another timed attempt now?');"><?=csrf_field()?><input type="hidden" name="action" value="start"><input type="hidden" name="quiz_id" value="<?=$quiz_id?>"><button class="btn btn-maroon">Start Another Attempt</button></form></div><?php endif;?>
</div></div>
<?php if($attempt&&$attempt['status']==='in_progress'):?>
<script>
const initialRemainingSeconds = <?= (int)$remaining_seconds?>;
const timerStartedAt = performance.now();
const timerNode = document.getElementById('quizTimer');
const saveStatus = document.getElementById('saveStatus');
const csrfToken = document.querySelector('#quizAttemptForm input[name="csrf_token"]').value;
const attemptId = <?= (int)$attempt['id']?>;
let submitTriggered = false;
let finalSubmitStarted = false;
const answerQueues = new Map();
function updateProgress() {
    const answered = new Set();
    document.querySelectorAll('.quiz-option:checked').forEach((input) => answered.add(input.dataset.questionId));
    document.querySelectorAll('.quiz-text-answer').forEach((input) => {
        if (input.value.trim() !== '') answered.add(input.dataset.questionId);
    });
    document.getElementById('answeredCount').textContent = String(answered.size);
    document.getElementById('quizProgress').style.width =
        String(Math.round(answered.size / <?=max(1,count($questions))?> * 100)) + '%';
    document.querySelectorAll('.question-nav').forEach((link) => {
        link.classList.toggle('btn-maroon', answered.has(link.dataset.questionId));
        link.classList.toggle('btn-outline-secondary', !answered.has(link.dataset.questionId));
    });
}
function saveQuizAnswer(questionId, payload) {
    const body = new URLSearchParams({csrf_token: csrfToken, action: 'save_answer', quiz_id: '<?=$quiz_id?>', attempt_id: String(attemptId), question_id: String(questionId), ...payload});
    saveStatus.textContent = 'Saving answer…';
    const previous = answerQueues.get(String(questionId)) || Promise.resolve(true);
    const saving = previous.catch(() => false).then(async () => {
        const response = await fetch(window.location.href, {method: 'POST', headers: {'Content-Type': 'application/x-www-form-urlencoded'}, body});
        const result = await response.json();
        if (!response.ok) throw new Error(result.message || 'Answer could not be saved.');
    });
    const queued = saving.then(() => {
        saveStatus.textContent = 'All changes saved.';
        return true;
    }).catch((error) => {
        saveStatus.textContent = error.message + ' Check your connection.';
        return false;
    });
    answerQueues.set(String(questionId), queued);
    return queued;
}
document.querySelectorAll('.quiz-option').forEach((input) => input.addEventListener('change', () => {
    updateProgress();
    saveQuizAnswer(input.dataset.questionId, {selected_option_id: input.value});
}));
document.querySelectorAll('.quiz-text-answer').forEach((input) => {
    let timer;
    input.addEventListener('input', () => {
        updateProgress();
        clearTimeout(timer);
        timer = setTimeout(() => saveQuizAnswer(input.dataset.questionId, {answer_text: input.value}), 500);
    });
});
document.getElementById('quizAttemptForm').addEventListener('submit', (event) => {
    if (finalSubmitStarted) return;
    event.preventDefault();
    document.querySelectorAll('.quiz-option:checked').forEach((input) => {
        saveQuizAnswer(input.dataset.questionId, {selected_option_id: input.value});
    });
    document.querySelectorAll('.quiz-text-answer').forEach((input) => {
        saveQuizAnswer(input.dataset.questionId, {answer_text: input.value});
    });
    Promise.all(Array.from(answerQueues.values())).then((results) => {
        if (results.includes(false) && !submitTriggered
            && !confirm('Some answers could not be saved. Submit the answers currently saved on the server?')) {
            return;
        }
        finalSubmitStarted = true;
        document.getElementById('quizAttemptForm').submit();
    });
});
updateProgress();
function updateTimer() {
    const elapsed = Math.floor((performance.now() - timerStartedAt) / 1000);
    const remaining = Math.max(0, initialRemainingSeconds - elapsed);
    timerNode.textContent = Math.floor(remaining / 60) + ':' + String(remaining % 60).padStart(2, '0');
    if (remaining === 0 && !submitTriggered) {
        submitTriggered = true;
        document.getElementById('quizAttemptForm').requestSubmit();
    }
}
updateTimer();
setInterval(updateTimer, 1000);
</script>
<?php endif;?>
<?php include __DIR__.'/../includes/footer.php';?>
