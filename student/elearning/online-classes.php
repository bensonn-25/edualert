<?php
require_once __DIR__ . '/../../config.php';
require_once __DIR__ . '/../../includes/db.php';
require_once __DIR__ . '/../../includes/helpers.php';
require_once __DIR__ . '/../../includes/auth.php';
require_role('student');

$student = current_student();
$sessions = db_all(
    'SELECT ls.id,ls.offering_id,ls.title,ls.description,ls.session_type,ls.session_date,ls.start_time,
            ls.end_time,ls.venue,ls.meeting_link,c.code,c.name AS course_name,t.title AS topic_title
     FROM learning_sessions ls
     JOIN course_offerings co ON co.id=ls.offering_id
     JOIN courses c ON c.id=co.course_id
     JOIN enrolments e ON e.offering_id=co.id AND e.student_id=? AND e.status="enrolled"
     LEFT JOIN course_topics t ON t.id=ls.topic_id
     WHERE ls.status="scheduled" AND ls.session_date>=CURDATE()
     ORDER BY ls.session_date,ls.start_time',
    [(int)$student['id']]
);
$page_title = 'Online Classes';
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/sidebar.php';
?>
<main class="main-shell">
    <header class="topbar"><div class="d-flex align-items-center gap-2"><button class="btn d-lg-none" onclick="toggleSidebar()" aria-label="Open menu"><i class="bi bi-list"></i></button><strong><?=e($page_title)?></strong></div><div class="user-chip"><div class="initials"><?=e($initials)?></div><strong><?=e($full_name)?></strong></div></header>
    <div class="page-content">
        <div class="mb-4"><h1 class="h3 mb-1">Online Classes & Learning Sessions</h1><p class="text-muted mb-0">Upcoming sessions for your confirmed courses.</p></div>
        <?php if(!$sessions):?><section class="card p-4"><div class="empty-state"><i class="bi bi-camera-video-off fs-2"></i><h2 class="h6 mt-3">No upcoming classes</h2><p class="mb-0">Your lecturers' published sessions will appear here.</p></div></section>
        <?php else:?><div class="row g-3"><?php foreach($sessions as $session):?><div class="col-xl-6"><article class="card p-4 h-100"><div class="d-flex justify-content-between gap-3"><div><span class="small text-muted"><?=e($session['code'].' · '.$session['course_name'])?></span><h2 class="h5 mt-1"><?=e($session['title'])?></h2></div><span class="badge text-bg-light"><?=e(ucfirst($session['session_type']))?></span></div><div class="mb-2"><i class="bi bi-calendar-event me-2"></i><?=e(date('l, d M Y',strtotime($session['session_date'])))?> · <?=e(substr($session['start_time'],0,5).'–'.substr($session['end_time'],0,5))?></div><?php if($session['topic_title']):?><div class="small text-muted mb-2">Topic: <?=e($session['topic_title'])?></div><?php endif;?><?php if($session['description']):?><p><?=nl2br(e($session['description']))?></p><?php endif;?><?php if($session['venue']):?><div class="small mb-3"><i class="bi bi-geo-alt me-1"></i><?=e($session['venue'])?></div><?php endif;?><?php if($session['meeting_link']):?><a class="btn btn-maroon align-self-start mt-auto" href="<?=e($session['meeting_link'])?>" target="_blank" rel="noopener noreferrer"><i class="bi bi-camera-video me-1"></i>Join class</a><?php endif;?></article></div><?php endforeach;?></div><?php endif;?>
    </div>
<?php include __DIR__ . '/../../includes/footer.php'; ?>
