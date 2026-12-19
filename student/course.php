<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/../includes/db.php';
require_once __DIR__.'/../includes/helpers.php';
require_once __DIR__.'/../includes/auth.php';
require_once __DIR__.'/../includes/quizzes.php';
require_role('student');

$student=current_student();
$offering_id=(int)($_GET['id']??0);
$course=db_one('SELECT c.*,co.id AS offering_id,co.course_overview,co.learning_objectives,co.course_outline FROM enrolments e JOIN course_offerings co ON co.id=e.offering_id JOIN courses c ON c.id=co.course_id WHERE e.student_id=? AND co.id=? AND e.status="enrolled"',[$student['id'],$offering_id]);
if(!$course){redirect('/student/courses.php');}
if($_SERVER['REQUEST_METHOD']==='POST'){
    if(!csrf_check()){
        flash('danger','Your session expired. Please try again.');
    }else{
        $material_id=(int)($_POST['material_id']??0);
        $reason=isset($_POST['reason'])&&is_string($_POST['reason'])?trim($_POST['reason']):'';
        $reportable=db_one(
            'SELECT m.id FROM materials m
             LEFT JOIN course_topics t ON t.id=m.topic_id
             WHERE m.id=? AND m.offering_id=? AND m.is_restricted=0
               AND (m.available_at IS NULL OR m.available_at<=NOW())
               AND (m.publication_status="published"
                    OR (m.publication_status="scheduled" AND m.available_at IS NOT NULL AND m.available_at<=NOW()))
               AND (m.topic_id IS NULL
                    OR (t.status="published" AND (t.available_at IS NULL OR t.available_at<=NOW())))',
            [$material_id,$offering_id]
        );
        if(!$reportable||$reason===''||strlen($reason)>500){
            flash('danger','Select an available material and enter a report reason of up to 500 characters.');
        }elseif(db_one('SELECT id FROM material_reports WHERE material_id=? AND user_id=? AND status="pending"',[$material_id,(int)current_user()['id']])){
            flash('info','You already have a pending report for this material.');
        }else{
            $pdo=db();
            try{
                $pdo->beginTransaction();
                db_run('INSERT INTO material_reports (material_id,user_id,reason) VALUES (?,?,?)',
                    [$material_id,(int)current_user()['id'],$reason]);
                audit_log((int)current_user()['id'],'material_reported','Reported learning material '.$material_id);
                $pdo->commit();
                flash('success','Your report was sent to the administrator for review.');
            }catch(Throwable $error){
                if($pdo->inTransaction()){$pdo->rollBack();}
                error_log($error->getMessage());
                flash('danger','Your material report could not be saved.');
            }
        }
    }
    redirect('/student/course.php?id='.$offering_id.'&tab=materials');
}
$tab=$_GET['tab']??'materials';
if(!in_array($tab,['overview','topics','materials','assignments','assessments','marks','sessions','announcements'],true)){$tab='materials';}
$topics=db_all(
    'SELECT * FROM course_topics
     WHERE offering_id=? AND status="published" AND (available_at IS NULL OR available_at<=NOW())
     ORDER BY position,id',
    [$offering_id]
);
$material_search=trim(is_string($_GET['q']??null)?$_GET['q']:'');
$material_search_term='%'.$material_search.'%';
$materials=db_all(
    'SELECT m.*,t.title AS topic_title
     FROM materials m
     LEFT JOIN course_topics t ON t.id=m.topic_id
     WHERE m.offering_id=?
       AND (m.publication_status="published"
            OR (m.publication_status="scheduled" AND m.available_at IS NOT NULL AND m.available_at<=NOW()))
       AND (m.available_at IS NULL OR m.available_at<=NOW())
       AND m.is_restricted=0
       AND (m.topic_id IS NULL
            OR (t.id IS NOT NULL AND t.status="published" AND (t.available_at IS NULL OR t.available_at<=NOW())))
       AND (?="" OR m.title LIKE ? OR COALESCE(m.description,"") LIKE ? OR COALESCE(t.title,"") LIKE ?)
     ORDER BY t.position IS NULL,t.position,m.uploaded_at DESC',
    [$offering_id,$material_search,$material_search_term,$material_search_term,$material_search_term]
);
$materials_by_topic=[];
foreach($materials as $material){
    $topic_key=(int)($material['topic_id']??0);
    $materials_by_topic[$topic_key][]=$material;
}
$assignments=db_all(
    'SELECT a.*,s.submitted_at,s.file_path AS submitted_file,
            CASE WHEN a.assessment_id IS NULL THEN s.marks ELSE am.marks_obtained END AS marks
     FROM assignments a
     LEFT JOIN submissions s ON s.assignment_id=a.id AND s.student_id=?
     LEFT JOIN enrolments e ON e.offering_id=a.offering_id AND e.student_id=? AND e.status="enrolled"
     LEFT JOIN assessment_marks am ON am.assessment_id=a.assessment_id AND am.enrolment_id=e.id AND am.approval_status="published"
     WHERE a.offering_id=? AND a.publication_status="published"
     ORDER BY a.due_at IS NULL,a.due_at',
    [$student['id'],$student['id'],$offering_id]
);
$assessments=db_all(
    'SELECT * FROM assessments a WHERE a.offering_id=? AND a.publication_status="published"
       AND NOT EXISTS (SELECT 1 FROM online_quizzes q WHERE q.assessment_id=a.id)
     ORDER BY a.due_at IS NULL,a.due_at,a.id DESC',
    [$offering_id]
);
$online_quizzes=db_all(
    'SELECT q.*,t.title AS topic_title,e.id AS enrolment_id,
            (SELECT COUNT(*) FROM quiz_attempts qa WHERE qa.quiz_id=q.id AND qa.enrolment_id=e.id) AS attempts_used,
            (SELECT qa.status FROM quiz_attempts qa WHERE qa.quiz_id=q.id AND qa.enrolment_id=e.id ORDER BY qa.attempt_number DESC LIMIT 1) AS latest_attempt_status
     FROM online_quizzes q
     JOIN enrolments e ON e.offering_id=q.offering_id AND e.student_id=? AND e.status="enrolled"
     LEFT JOIN course_topics t ON t.id=q.topic_id
     WHERE q.offering_id=? AND q.status IN ("published","closed")
     ORDER BY q.opens_at,q.id',
    [(int)$student['id'],$offering_id]
);
$marks=db_all('SELECT a.title,a.type,a.max_marks,am.marks_obtained,am.status FROM assessment_marks am JOIN assessments a ON a.id=am.assessment_id JOIN enrolments e ON e.id=am.enrolment_id WHERE e.student_id=? AND a.offering_id=? AND am.approval_status="published"',[$student['id'],$offering_id]);
$learning_sessions=db_all(
    'SELECT ls.*,ct.title AS topic_title
     FROM learning_sessions ls
     LEFT JOIN course_topics ct ON ct.id=ls.topic_id
     WHERE ls.offering_id=? AND ls.status="scheduled" AND ls.session_date>=CURDATE()
     ORDER BY ls.session_date,ls.start_time',
    [$offering_id]
);
$announcements=db_all(
    'SELECT ca.*,u.first_name,u.last_name
     FROM course_announcements ca
     JOIN users u ON u.id=ca.lecturer_id
     WHERE ca.offering_id=? AND ca.publication_status="published"
     ORDER BY ca.published_at DESC,ca.created_at DESC',
    [$offering_id]
);
$page_title=$course['code'];
include __DIR__.'/../includes/header.php';
include __DIR__.'/../includes/sidebar.php';
?>
<main class="main-shell">
<header class="topbar"><div class="d-flex align-items-center gap-2"><button class="btn d-lg-none" onclick="toggleSidebar()"><i class="bi bi-list"></i></button><strong><?=e($page_title)?></strong></div><div class="user-chip"><div class="initials"><?=e($initials)?></div><strong><?=e($full_name)?></strong></div></header>
<div class="page-content">
<?php if(!empty($_SESSION['flash'])){$flash=$_SESSION['flash'];unset($_SESSION['flash']);?><div class="alert alert-<?=e($flash['type'])?>"><?=e($flash['message'])?></div><?php }?>
<h1 class="h4"><?=e($course['code'].' - '.$course['name'])?></h1>
<ul class="nav nav-tabs my-3">
<li class="nav-item"><a class="nav-link <?=$tab==='overview'?'active':''?>" href="?id=<?=$offering_id?>&tab=overview">Overview</a></li>
<li class="nav-item"><a class="nav-link <?=$tab==='topics'?'active':''?>" href="?id=<?=$offering_id?>&tab=topics">Course Topics</a></li>
<li class="nav-item"><a class="nav-link <?=$tab==='materials'?'active':''?>" href="?id=<?=$offering_id?>&tab=materials">Materials</a></li>
<li class="nav-item"><a class="nav-link <?=$tab==='assignments'?'active':''?>" href="?id=<?=$offering_id?>&tab=assignments">Assignments</a></li>
<li class="nav-item"><a class="nav-link <?=$tab==='assessments'?'active':''?>" href="?id=<?=$offering_id?>&tab=assessments">Quizzes & Assessments</a></li>
<li class="nav-item"><a class="nav-link <?=$tab==='marks'?'active':''?>" href="?id=<?=$offering_id?>&tab=marks">My Marks</a></li>
<li class="nav-item"><a class="nav-link <?=$tab==='sessions'?'active':''?>" href="?id=<?=$offering_id?>&tab=sessions">Sessions</a></li>
<li class="nav-item"><a class="nav-link <?=$tab==='announcements'?'active':''?>" href="?id=<?=$offering_id?>&tab=announcements">Announcements</a></li>
</ul>
<div class="card p-4">
<?php if($tab==='overview'):?>
<h2 class="h5">Course Overview</h2><?php if($course['course_overview']):?><p><?=nl2br(e($course['course_overview']))?></p><?php else:?><p class="text-muted">Course overview is not available yet.</p><?php endif;?>
<?php if($course['learning_objectives']):?><h3 class="h6 mt-3">Learning Objectives</h3><div><?=nl2br(e($course['learning_objectives']))?></div><?php endif;?>
<?php if($course['course_outline']):?><h3 class="h6 mt-3">Course Outline</h3><div><?=nl2br(e($course['course_outline']))?></div><?php endif;?>
<?php elseif($tab==='topics'):?>
<?php if(!$topics):?><div class="empty-state">No published course topics are available.</div><?php endif;?>
<?php foreach($topics as $topic):$topic_materials=$materials_by_topic[(int)$topic['id']]??[];?><section class="border-bottom py-3"><h2 class="h6"><?=e($topic['title'])?></h2><?php if($topic['description']):?><p class="text-muted mb-2"><?=nl2br(e($topic['description']))?></p><?php endif;?><?php if(!$topic_materials):?><div class="small text-muted">No learning resources available for this topic yet.</div><?php else:?><ul class="mb-0"><?php foreach($topic_materials as $material):?><li><strong><?=e($material['title'])?></strong> <span class="text-muted small"><?=e(ucfirst($material['category']))?></span> — <?php if($material['resource_url']):?><a href="<?=e($material['resource_url'])?>" target="_blank" rel="noopener noreferrer">Open resource</a><?php else:?><a href="<?=e(BASE_URL.'/material_download.php?id='.(int)$material['id'])?>">Download</a><?php endif;?> <details class="d-inline"><summary class="d-inline small text-muted">Report</summary><form method="post" class="d-inline-flex align-items-center gap-2 ms-2"><?=csrf_field()?><input type="hidden" name="material_id" value="<?=(int)$material['id']?>"><input class="form-control form-control-sm" name="reason" maxlength="500" placeholder="Reason" required><button class="btn btn-sm btn-outline-secondary">Send</button></form></details></li><?php endforeach;?></ul><?php endif;?></section><?php endforeach;?>
<?php $course_materials=$materials_by_topic[0]??[];if($course_materials):?><section class="pt-3"><h2 class="h6">Course-wide resources</h2><ul class="mb-0"><?php foreach($course_materials as $material):?><li><strong><?=e($material['title'])?></strong> — <?php if($material['resource_url']):?><a href="<?=e($material['resource_url'])?>" target="_blank" rel="noopener noreferrer">Open resource</a><?php else:?><a href="<?=e(BASE_URL.'/material_download.php?id='.(int)$material['id'])?>">Download</a><?php endif;?></li><?php endforeach;?></ul></section><?php endif;?>
<?php elseif($tab==='materials'):?>
<form method="get" class="row g-2 align-items-end mb-3"><input type="hidden" name="id" value="<?=$offering_id?>"><input type="hidden" name="tab" value="materials"><div class="col-md-9"><label class="form-label" for="materialSearch">Search course materials</label><input class="form-control" id="materialSearch" name="q" value="<?=e($material_search)?>" placeholder="Search title, description or topic"></div><div class="col-md-3"><button class="btn btn-outline-secondary w-100">Search</button></div></form>
<?php if(!$materials):?><div class="empty-state">No published course materials yet.</div><?php endif;?>
<?php foreach($materials as $m):?><div class="d-flex align-items-center justify-content-between border-bottom py-3 gap-3"><div><strong><?=e($m['title'])?></strong><div class="small text-muted"><?=e(ucfirst($m['category']))?><?=$m['topic_title']?' · '.e($m['topic_title']):' · Course-wide'?> · Available <?=e(date('d M Y, H:i',strtotime($m['available_at']?:$m['uploaded_at'])))?></div><?php if($m['description']):?><div class="small"><?=e($m['description'])?></div><?php endif;?><details class="small mt-1"><summary class="text-muted">Report material</summary><form method="post" class="d-flex align-items-center gap-2 mt-1"><?=csrf_field()?><input type="hidden" name="material_id" value="<?=(int)$m['id']?>"><input class="form-control form-control-sm" name="reason" maxlength="500" placeholder="Reason" required><button class="btn btn-sm btn-outline-secondary">Send report</button></form></details></div><?php if($m['resource_url']):?><a class="btn btn-outline-secondary btn-sm" href="<?=e($m['resource_url'])?>" target="_blank" rel="noopener noreferrer"><i class="bi bi-box-arrow-up-right me-1"></i>Open</a><?php else:?><a class="btn btn-outline-secondary btn-sm" href="<?=e(BASE_URL.'/material_download.php?id='.(int)$m['id'])?>"><i class="bi bi-download me-1"></i>Download</a><?php endif;?></div><?php endforeach;?>
<?php elseif($tab==='assignments'):?>
<?php if(!$assignments):?><div class="empty-state">No assignments yet.</div><?php endif;?>
<?php foreach($assignments as $a):?><div class="border-bottom py-3"><div class="d-flex align-items-start justify-content-between gap-3"><div><strong><?=e($a['title'])?></strong><div class="text-muted"><?=e($a['description']?:'No additional instructions.')?></div></div><span class="badge bg-secondary"><?=e($a['submitted_at']?'SUBMITTED':'PENDING')?></span></div><div class="small text-muted mt-2">Due <?=e($a['due_at']?date('d M Y, H:i',strtotime($a['due_at'])):'No deadline')?> · Maximum mark <?=e($a['max_marks'])?></div><?php if(!empty($a['file_path'])):?><a class="small d-block" href="<?=e(BASE_URL.'/assessment_download.php?kind=assignment&id='.(int)$a['id'])?>"><i class="bi bi-download me-1"></i><?=e($a['file_name']?:'Download assignment file')?></a><?php endif;?><?php if($a['submitted_file']):?><a class="small" href="<?=e(BASE_URL.'/'.ltrim($a['submitted_file'],'/'))?>" target="_blank">View submitted file</a><?php endif;?></div><?php endforeach;?>
<div class="mt-3"><a class="btn btn-maroon" href="<?=e(BASE_URL.'/student/assignments.php')?>">Open Assignment Submission Page</a></div>
<?php elseif($tab==='assessments'):?>
<h2 class="h5">Interactive Quizzes</h2>
<?php if(!$online_quizzes):?><div class="small text-muted mb-3">No interactive quizzes have been published for this course.</div><?php else:?>
<?php foreach($online_quizzes as $quiz):$opens=quiz_utc_datetime($quiz['opens_at']);$closes=quiz_utc_datetime($quiz['closes_at']);$quiz_now=quiz_now_utc();$quiz_available=$quiz['status']==='published'&&$opens&&$closes&&$quiz_now>=$opens&&$quiz_now<$closes&&(int)$quiz['attempts_used']<(int)$quiz['attempt_limit']&&$quiz['latest_attempt_status']!=='in_progress';$quiz_status=$quiz['latest_attempt_status']==='in_progress'?'In progress':($quiz_available?'Available':($opens&&$quiz_now<$opens?'Upcoming':($quiz['latest_attempt_status']?'Completed':($quiz['status']==='closed'?'Closed':($closes&&$quiz_now>=$closes?'Overdue':'Upcoming')))));$quiz_badge=$quiz_status==='Available'?'success':(in_array($quiz_status,['Upcoming','In progress'],true)?'info text-dark':'secondary');?><div class="border-bottom py-3"><div class="d-flex align-items-center justify-content-between gap-3"><strong><?=e($quiz['title'])?></strong><span class="badge bg-<?=$quiz_badge?>"><?=e($quiz_status)?></span></div><div class="small text-muted mt-1"><?=e(ucfirst($quiz['category']))?><?=$quiz['topic_title']?' · '.e($quiz['topic_title']):' · Course-wide'?> · <?=e($quiz['max_marks'])?> marks · <?=e($quiz['duration_minutes'])?> minutes · <?=e($quiz['attempts_used'])?> / <?=e($quiz['attempt_limit'])?> attempts</div><div class="small text-muted">Opens <?=e(quiz_format_local_datetime($quiz['opens_at']))?> EAT · Closes <?=e(quiz_format_local_datetime($quiz['closes_at']))?> EAT</div><a class="btn btn-sm btn-outline-secondary mt-2" href="<?=e(BASE_URL.'/student/quiz.php?id='.(int)$quiz['id'])?>"><?=$quiz['latest_attempt_status']==='in_progress'?'Continue attempt':($quiz_available?'View details and start':'View quiz')?></a></div><?php endforeach;?>
<?php endif;?>
<h2 class="h5 mt-4">Uploaded Assessments</h2>
<?php if(!$assessments):?><div class="empty-state">No quizzes or assessments yet.</div><?php endif;?>
<?php foreach($assessments as $a):?><div class="border-bottom py-3"><div class="d-flex align-items-center justify-content-between"><strong><?=e($a['title'])?></strong><span class="badge bg-secondary"><?=e(strtoupper($a['type']))?></span></div><div class="small text-muted mt-1"><?=e($a['due_at']?'Due '.date('d M Y, H:i',strtotime($a['due_at'])):'No due date')?> · <?=e($a['max_marks'])?> marks · <?=e($a['weight'])?>% weight</div><?php if(!empty($a['file_path'])):?><a class="small d-block mt-1" href="<?=e(BASE_URL.'/assessment_download.php?kind=assessment&id='.(int)$a['id'])?>"><i class="bi bi-download me-1"></i><?=e($a['file_name']?:'Download assessment file')?></a><?php endif;?></div><?php endforeach;?>
<?php elseif($tab==='sessions'):?>
<h2 class="h5">Upcoming learning sessions</h2>
<?php if(!$learning_sessions):?><div class="empty-state">No upcoming learning sessions are scheduled.</div><?php else:?>
<?php foreach($learning_sessions as $session):?><article class="border-bottom py-3"><div class="d-flex justify-content-between align-items-start gap-3"><div><strong><?=e($session['title'])?></strong><div class="small text-muted"><?=e(ucfirst($session['session_type']))?> · <?=e(date('d M Y',strtotime($session['session_date'])))?> · <?=e(substr($session['start_time'],0,5).'–'.substr($session['end_time'],0,5))?><?=$session['topic_title']?' · '.e($session['topic_title']):''?></div><?php if($session['description']):?><div class="mt-1"><?=nl2br(e($session['description']))?></div><?php endif;?><?php if($session['venue']):?><div class="small">Venue: <?=e($session['venue'])?></div><?php endif;?></div><?php if($session['meeting_link']):?><a class="btn btn-sm btn-outline-secondary" href="<?=e($session['meeting_link'])?>" target="_blank" rel="noopener noreferrer">Join</a><?php endif;?></div></article><?php endforeach;?>
<?php endif;?>
<?php elseif($tab==='announcements'):?>
<h2 class="h5">Course announcements</h2>
<?php if(!$announcements):?><div class="empty-state">No announcements have been published for this course.</div><?php else:?>
<?php foreach($announcements as $announcement):?><article class="border-bottom py-3"><strong><?=e($announcement['title'])?></strong><div class="small text-muted">By <?=e($announcement['first_name'].' '.$announcement['last_name'])?><?=!empty($announcement['published_at'])?' · '.e(date('d M Y, H:i',strtotime($announcement['published_at']))):''?></div><div class="mt-2"><?=nl2br(e($announcement['message']))?></div></article><?php endforeach;?>
<?php endif;?>
<?php else:?><div class="table-responsive"><table class="table"><tr><th>Assessment</th><th>Type</th><th>Mark</th><th>Status</th></tr><?php foreach($marks as $m):?><tr><td><?=e($m['title'])?></td><td><?=e(ucfirst($m['type']))?></td><td><?=e($m['marks_obtained'])?> / <?=e($m['max_marks'])?></td><td><?=e(ucfirst($m['status']))?></td></tr><?php endforeach;?></table><?php if(!$marks):?><div class="empty-state">No marks published yet.</div><?php endif;?></div><?php endif;?>
</div>
</div>
<?php include __DIR__.'/../includes/footer.php';?>
