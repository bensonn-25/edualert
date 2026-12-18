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
        redirect('/lecturer/quiz_questions.php?quiz_id='.$quiz_id);
    }
    if($quiz['status']!=='draft'){
        flash('danger','Published quiz questions cannot be edited.');
        redirect('/lecturer/quiz_questions.php?quiz_id='.$quiz_id);
    }
    $action=is_string($_POST['action']??null)?$_POST['action']:'';
    if($action==='delete'){
        $question_id=(int)($_POST['question_id']??0);
        $deleted=db_run('DELETE FROM quiz_questions WHERE id=? AND quiz_id=?',[$question_id,$quiz_id]);
        if($deleted){
            quiz_log($quiz_id,$user_id,'question_deleted',null,'Question '.$question_id);
            audit_log($user_id,'quiz_question_deleted','Deleted question '.$question_id.' from quiz '.$quiz_id);
            flash('success','Question removed from the draft.');
        }else{
            flash('warning','Question not found.');
        }
        redirect('/lecturer/quiz_questions.php?quiz_id='.$quiz_id);
    }
    if($action!=='add'){
        flash('danger','Invalid question action.');
        redirect('/lecturer/quiz_questions.php?quiz_id='.$quiz_id);
    }

    $type=is_string($_POST['question_type']??null)?$_POST['question_type']:'';
    $prompt=trim(is_string($_POST['prompt']??null)?$_POST['prompt']:'');
    $marks_raw=$_POST['question_marks']??'';
    $allowed_types=['multiple_choice','true_false','short_answer','essay'];
    $options=[];
    $option_invalid=false;
    $correct_index=is_scalar($_POST['correct_option']??null)?(string)$_POST['correct_option']:'';
    if($type==='multiple_choice'){
        $posted_options=$_POST['options']??[];
        if(is_array($posted_options)){
            foreach($posted_options as $index=>$option){
                if(!is_int($index)||$index<0||$index>5||!is_scalar($option)){
                    $option_invalid=true;
                    continue;
                }
                $option=trim((string)$option);
                if($option!==''){
                    if(strlen($option)>1000){
                        $option_invalid=true;
                    }else{
                        $options[(int)$index]=$option;
                    }
                }
            }
        }
    }elseif($type==='true_false'){
        $options=[0=>'True',1=>'False'];
    }
    $correct_valid=$type==='multiple_choice'
        ?ctype_digit($correct_index)&&array_key_exists((int)$correct_index,$options)
        :($type==='true_false'&&in_array($correct_index,['0','1'],true));
    if(!in_array($type,$allowed_types,true)||$prompt===''||strlen($prompt)>10000
        ||!is_numeric($marks_raw)||(float)$marks_raw<=0||(float)$marks_raw>999.99
        ||$option_invalid
        ||($type==='multiple_choice'&&(count($options)<2||count($options)>6||!$correct_valid))
        ||($type==='true_false'&&!$correct_valid)){
        flash('danger','Enter a question, a positive mark value, and one correct option for objective questions.');
    }else{
        $current_total=(int)round((float)db_one(
            'SELECT COALESCE(SUM(question_marks),0) AS total FROM quiz_questions WHERE quiz_id=?',
            [$quiz_id]
        )['total']*100);
        $new_marks=(int)round((float)$marks_raw*100);
        $maximum=(int)round((float)$quiz['max_marks']*100);
        if($current_total+$new_marks>$maximum){
            flash('danger','Question marks cannot exceed the quiz maximum.');
        }else{
            db()->beginTransaction();
            $position=(int)db_one(
                'SELECT COALESCE(MAX(position),0)+1 AS next_position FROM quiz_questions WHERE quiz_id=?',
                [$quiz_id]
            )['next_position'];
            db_run(
                'INSERT INTO quiz_questions (quiz_id,question_type,prompt,question_marks,position) VALUES (?,?,?,?,?)',
                [$quiz_id,$type,$prompt,round((float)$marks_raw,2),$position]
            );
            $question_id=(int)db()->lastInsertId();
            foreach($options as $option_position=>$option_text){
                db_run(
                    'INSERT INTO quiz_question_options (question_id,option_text,is_correct,position) VALUES (?,?,?,?)',
                    [$question_id,$option_text,(int)((string)$option_position===$correct_index),$option_position+1]
                );
            }
            quiz_log($quiz_id,$user_id,'question_added',null,'Question '.$question_id);
            audit_log($user_id,'quiz_question_added','Added question '.$question_id.' to quiz '.$quiz_id);
            db()->commit();
            flash('success','Question added to the draft.');
        }
    }
    redirect('/lecturer/quiz_questions.php?quiz_id='.$quiz_id);
}

$questions=db_all(
    'SELECT * FROM quiz_questions WHERE quiz_id=? ORDER BY position,id',
    [$quiz_id]
);
$total_hundredths=quiz_question_marks_total($questions);
$page_title='Manage Quiz Questions';
include __DIR__.'/../includes/header.php';
include __DIR__.'/../includes/sidebar.php';
?>
<main class="main-shell">
<header class="topbar"><div class="d-flex align-items-center gap-2"><button class="btn d-lg-none" onclick="toggleSidebar()"><i class="bi bi-list"></i></button><strong><?=e($page_title)?></strong></div><div class="user-chip"><div class="initials"><?=e($initials)?></div><strong><?=e($full_name)?></strong></div></header>
<div class="page-content lecturer-dashboard">
<?php if(!empty($_SESSION['flash'])){$flash=$_SESSION['flash'];unset($_SESSION['flash']);?><div class="alert alert-<?=e($flash['type'])?>"><?=e($flash['message'])?></div><?php }?>
<div class="d-flex flex-wrap justify-content-between align-items-start gap-3 mb-3"><div><a href="<?=e(BASE_URL.'/lecturer/quizzes.php?offering_id='.(int)$quiz['offering_id'])?>" class="small">← Back to quizzes</a><h1 class="h3 mt-2 mb-1"><?=e($quiz['title'])?></h1><p class="text-muted mb-0"><?=e($quiz['code'].' · '.$quiz['course_name'])?> · <?=e(ucfirst($quiz['category']))?> · Maximum <?=e($quiz['max_marks'])?> marks</p></div><span class="badge bg-<?=$quiz['status']==='draft'?'warning text-dark':'success'?>"><?=e(ucfirst($quiz['status']))?></span></div>
<div class="alert <?=$total_hundredths===(int)round((float)$quiz['max_marks']*100)?'alert-success':'alert-warning'?>">Question marks: <strong><?=number_format($total_hundredths/100,2)?> / <?=number_format((float)$quiz['max_marks'],2)?></strong>. The totals must match exactly before publishing.</div>
<?php if($quiz['status']==='draft'):?>
<section class="card p-4 mb-4"><h2 class="h5">Add a question</h2>
<form method="post" class="row g-3" id="questionForm"><?=csrf_field()?><input type="hidden" name="action" value="add"><input type="hidden" name="quiz_id" value="<?=$quiz_id?>">
<div class="col-md-4"><label class="form-label">Question type</label><select class="form-select" name="question_type" id="questionType"><option value="multiple_choice">Multiple choice</option><option value="true_false">True or false</option><option value="short_answer">Short answer</option><option value="essay">Essay</option></select></div>
<div class="col-md-3"><label class="form-label">Marks</label><input class="form-control" type="number" step="0.01" min="0.01" max="999.99" name="question_marks" required></div>
<div class="col-12"><label class="form-label">Question</label><textarea class="form-control" name="prompt" rows="3" maxlength="10000" required></textarea></div>
<div class="col-12 choice-fields"><label class="form-label">Answer options (enter at least two)</label><div class="row g-2">
<?php foreach(range(0,5) as $index):?><div class="col-md-6 choice-option" data-option-index="<?=$index?>"><div class="input-group"><span class="input-group-text option-label"><?=chr(65+$index)?></span><input class="form-control" name="options[<?=$index?>]" maxlength="1000" placeholder="Option <?=chr(65+$index)?>"><span class="input-group-text"><input type="radio" name="correct_option" value="<?=$index?>" aria-label="Mark option <?=chr(65+$index)?> as correct"></span></div></div><?php endforeach;?>
</div><div class="form-text">Select exactly one correct option. True/false questions use the standard True and False options.</div></div>
<div class="col-12"><button class="btn btn-maroon">Add Question</button></div></form></section>
<?php endif;?>
<section class="card lecturer-panel"><div class="lecturer-panel-heading"><h2 class="h6 mb-0">Questions (<?=count($questions)?>)</h2><?php if($quiz['status']==='draft'):?><a class="btn btn-sm btn-maroon" href="<?=e(BASE_URL.'/lecturer/quizzes.php?offering_id='.(int)$quiz['offering_id'])?>">Back to quiz list</a><?php endif;?></div>
<?php if(!$questions):?><div class="lecturer-empty"><i class="bi bi-question-circle"></i><span>No questions have been added.</span></div><?php else:?><div class="p-3"><?php foreach($questions as $question):$options=db_all('SELECT * FROM quiz_question_options WHERE question_id=? ORDER BY position',[$question['id']]);?><article class="border-bottom py-3"><div class="d-flex justify-content-between align-items-start gap-3"><div><strong>Question <?=e($question['position'])?> · <?=e(ucwords(str_replace('_',' ',$question['question_type'])))?> · <?=e($question['question_marks'])?> marks</strong><p class="mt-2 mb-2"><?=nl2br(e($question['prompt']))?></p><?php if($options):?><ul class="mb-0"><?php foreach($options as $option):?><li><?=e($option['option_text'])?><?=$option['is_correct']?' <span class="badge bg-success">Correct answer</span>':''?></li><?php endforeach;?></ul><?php endif;?></div><?php if($quiz['status']==='draft'):?><form method="post" onsubmit="return confirm('Remove this question from the draft?');"><?=csrf_field()?><input type="hidden" name="action" value="delete"><input type="hidden" name="quiz_id" value="<?=$quiz_id?>"><input type="hidden" name="question_id" value="<?=(int)$question['id']?>"><button class="btn btn-sm btn-outline-danger">Remove</button></form><?php endif;?></div></article><?php endforeach;?></div><?php endif;?></section>
<?php if($quiz['status']!=='draft'):?><a class="btn btn-outline-secondary mt-3" href="<?=e(BASE_URL.'/lecturer/quiz_attempts.php?quiz_id='.$quiz_id)?>">View attempts and marking</a><?php endif;?>
</div>
<script>
const questionType = document.getElementById('questionType');
const choiceFields = document.querySelector('.choice-fields');
function updateQuestionFields() {
    if (!questionType || !choiceFields) return;
    choiceFields.hidden = !['multiple_choice', 'true_false'].includes(questionType.value);
    const optionInputs = choiceFields.querySelectorAll('input[name^="options"]');
    const optionRows = choiceFields.querySelectorAll('.choice-option');
    optionInputs.forEach((input) => {
        input.required = questionType.value === 'multiple_choice' && input.name === 'options[0]';
        input.disabled = questionType.value === 'true_false';
        input.value = questionType.value === 'true_false' ? '' : input.value;
    });
    optionRows.forEach((row) => {
        const index = Number(row.dataset.optionIndex);
        row.hidden = questionType.value === 'true_false' && index > 1;
        const label = row.querySelector('.option-label');
        if (questionType.value === 'true_false') {
            label.textContent = index === 0 ? 'True' : 'False';
        } else {
            label.textContent = String.fromCharCode(65 + index);
        }
    });
    choiceFields.querySelectorAll('input[name="correct_option"]').forEach((input) => {
        input.disabled = !['multiple_choice', 'true_false'].includes(questionType.value)
            || (questionType.value === 'true_false' && Number(input.value) > 1);
        input.required = input.value === '0' && ['multiple_choice', 'true_false'].includes(questionType.value);
    });
}
if (questionType) {
    questionType.addEventListener('change', updateQuestionFields);
    updateQuestionFields();
}
</script>
<?php include __DIR__.'/../includes/footer.php';?>
