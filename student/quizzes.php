<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/../includes/db.php';
require_once __DIR__.'/../includes/helpers.php';
require_once __DIR__.'/../includes/auth.php';
require_once __DIR__.'/../includes/quizzes.php';
require_role('student');

$student=current_student();
if(!$student){
    http_response_code(403);
    exit('Student profile not found.');
}
$filter=is_string($_GET['filter']??null)?$_GET['filter']:'all';
if(!in_array($filter,['all','available','upcoming','completed','overdue'],true)){
    $filter='all';
}
$quizzes=db_all(
    'SELECT q.*,co.id AS offering_id,c.code,c.name AS course_name,t.title AS topic_title,e.id AS enrolment_id
     FROM online_quizzes q
     JOIN course_offerings co ON co.id=q.offering_id
     JOIN courses c ON c.id=co.course_id
     JOIN enrolments e ON e.offering_id=co.id AND e.student_id=? AND e.status="enrolled"
     LEFT JOIN course_topics t ON t.id=q.topic_id
     WHERE q.status IN ("published","closed")
     ORDER BY q.opens_at DESC,q.id DESC',
    [(int)$student['id']]
);
$now=quiz_now_utc();
$visible=[];
foreach($quizzes as $quiz){
    $attempts=db_all(
        'SELECT * FROM quiz_attempts WHERE quiz_id=? AND enrolment_id=? ORDER BY attempt_number DESC',
        [$quiz['id'],$quiz['enrolment_id']]
    );
    $latest=$attempts[0]??null;
    $opens=quiz_utc_datetime($quiz['opens_at']);
    $closes=quiz_utc_datetime($quiz['closes_at']);
    $active=$latest&&$latest['status']==='in_progress';
    $has_completed=(bool)array_filter($attempts,static fn(array $attempt):bool=>$attempt['status']!=='in_progress');
    $used_count=count($attempts);
    $can_start=$quiz['status']==='published'&&$opens&&$closes&&$now>=$opens&&$now<$closes
        &&$used_count<(int)$quiz['attempt_limit']&&!$active;
    if($active){
        $status='in_progress';
        $label='In progress';
    }elseif($can_start){
        $status='available';
        $label='Available';
    }elseif($opens&&$now<$opens){
        $status='upcoming';
        $label='Upcoming';
    }elseif($has_completed){
        $status='completed';
        $label='Completed';
    }elseif($quiz['status']==='closed'||($closes&&$now>=$closes)){
        $status='overdue';
        $label='Overdue';
    }else{
        $status='upcoming';
        $label='Upcoming';
    }
    if($filter!=='all'&&$filter!==$status){
        continue;
    }
    $released_attempt=null;
    foreach($attempts as $attempt){
        if(quiz_result_is_released($quiz,$attempt)){
            $released_attempt=$attempt;
            break;
        }
    }
    $quiz['attempts']=$attempts;
    $quiz['latest_attempt']=$latest;
    $quiz['can_start']=$can_start;
    $quiz['status_label']=$label;
    $quiz['status_key']=$status;
    $quiz['released_attempt']=$released_attempt;
    $visible[]=$quiz;
}
$page_title='My Quizzes';
include __DIR__.'/../includes/header.php';
include __DIR__.'/../includes/sidebar.php';
?>
<main class="main-shell">
<header class="topbar"><div class="d-flex align-items-center gap-2"><button class="btn d-lg-none" onclick="toggleSidebar()"><i class="bi bi-list"></i></button><strong><?=e($page_title)?></strong></div><div class="user-chip"><div class="initials"><?=e($initials)?></div><strong><?=e($full_name)?></strong></div></header>
<div class="page-content">
<?php if(!empty($_SESSION['flash'])){$flash=$_SESSION['flash'];unset($_SESSION['flash']);?><div class="alert alert-<?=e($flash['type'])?>"><?=e($flash['message'])?></div><?php }?>
<div class="d-flex flex-wrap justify-content-between align-items-start gap-3 mb-3"><div><h1 class="h3 mb-1">My Quizzes</h1><p class="text-muted mb-0">Scheduled and published quizzes for your enrolled courses.</p></div><a class="btn btn-outline-secondary" href="<?=e(BASE_URL.'/student/elearning/index.php')?>">E-learning Centre</a></div>
<nav class="nav nav-pills gap-2 mb-3"><?php foreach(['all'=>'All','available'=>'Available','upcoming'=>'Upcoming','completed'=>'Completed','overdue'=>'Overdue'] as $key=>$label):?><a class="nav-link <?=$filter===$key?'active':''?>" href="<?=e(BASE_URL.'/student/quizzes.php?filter='.$key)?>"><?=e($label)?></a><?php endforeach;?></nav>
<?php if(!$visible):?><div class="card p-4 text-muted">No quizzes match this filter.</div><?php endif;?>
<div class="row g-3">
<?php foreach($visible as $quiz):$badge=$quiz['status_key']==='available'?'success':($quiz['status_key']==='upcoming'?'info':($quiz['status_key']==='completed'?'secondary':'warning text-dark'));?><div class="col-lg-6"><article class="card p-4 h-100">
<div class="d-flex justify-content-between align-items-start gap-3"><div><span class="small text-muted"><?=e($quiz['code'].' · '.$quiz['course_name'])?></span><h2 class="h5 mt-1 mb-1"><?=e($quiz['title'])?></h2><div class="small text-muted"><?=e(ucfirst($quiz['category']))?><?=$quiz['topic_title']?' · '.e($quiz['topic_title']):''?></div></div><span class="badge bg-<?=$badge?>"><?=e($quiz['status_label'])?></span></div>
<div class="row g-2 small mt-3"><div class="col-6"><strong>Maximum</strong><div><?=e($quiz['max_marks'])?> marks</div></div><div class="col-6"><strong>Duration</strong><div><?=e($quiz['duration_minutes'])?> minutes</div></div><div class="col-6"><strong>Attempts</strong><div><?=e(count($quiz['attempts']))?> / <?=e($quiz['attempt_limit'])?></div></div><div class="col-6"><strong>Results</strong><div><?=$quiz['released_attempt']?'Released':($quiz['latest_attempt']?'Awaiting completion / release':'Not attempted')?></div></div></div>
<div class="small text-muted mt-3">Opens <?=e(quiz_format_local_datetime($quiz['opens_at']))?> EAT<br>Closes <?=e(quiz_format_local_datetime($quiz['closes_at']))?> EAT</div>
<?php if($quiz['released_attempt']):?><div class="alert alert-success mt-3 mb-0 py-2">Your score: <strong><?=e($quiz['released_attempt']['final_marks'])?> / <?=e($quiz['max_marks'])?></strong></div><?php elseif($quiz['latest_attempt']&&$quiz['latest_attempt']['status']==='pending_marking'):?><div class="small text-muted mt-2">Submitted; awaiting lecturer marking.</div><?php endif;?>
<div class="mt-auto pt-3"><a class="btn <?=$quiz['can_start']?'btn-maroon':'btn-outline-secondary'?>" href="<?=e(BASE_URL.'/student/quiz.php?id='.(int)$quiz['id'])?>"><?=$quiz['status_key']==='in_progress'?'Continue attempt':($quiz['can_start']?'View details and start':'View details')?></a></div>
</article></div><?php endforeach;?>
</div>
</div></main>
<?php include __DIR__.'/../includes/footer.php';?>
