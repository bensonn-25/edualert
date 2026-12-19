<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/auth.php';
require_role('lecturer');

$lecturer_id = (int) current_user()['id'];
$offering_id = (int) ($_GET['offering_id'] ?? 0);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_check()) {
        flash('danger', 'Your session expired. Please try again.');
    } else {
        $action = trim((string) ($_POST['action'] ?? ''));
        $posted_offering_id = (int) ($_POST['offering_id'] ?? 0);
        $owned = db_one('SELECT id FROM course_offerings WHERE id=? AND lecturer_id=?', [$posted_offering_id, $lecturer_id]);
        if (!$owned) {
            flash('danger', 'You can only schedule sessions for your assigned courses.');
        } elseif ($action === 'save') {
            $title = trim((string) ($_POST['title'] ?? ''));
            $description = trim((string) ($_POST['description'] ?? ''));
            $topic_id = (int) ($_POST['topic_id'] ?? 0);
            $session_type = trim((string) ($_POST['session_type'] ?? 'lecture'));
            $date = trim((string) ($_POST['session_date'] ?? ''));
            $start = trim((string) ($_POST['start_time'] ?? ''));
            $end = trim((string) ($_POST['end_time'] ?? ''));
            $venue = trim((string) ($_POST['venue'] ?? ''));
            $meeting_link = trim((string) ($_POST['meeting_link'] ?? ''));
            $valid_date = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
            $valid_start = DateTimeImmutable::createFromFormat('!H:i', $start);
            $valid_end = DateTimeImmutable::createFromFormat('!H:i', $end);
            $valid_topic = $topic_id === 0 || db_one('SELECT id FROM course_topics WHERE id=? AND offering_id=?', [$topic_id, $posted_offering_id]);
            $valid_link = $meeting_link === '' || (filter_var($meeting_link, FILTER_VALIDATE_URL) && in_array(strtolower((string) parse_url($meeting_link, PHP_URL_SCHEME)), ['http', 'https'], true));
            if ($title === '' || strlen($title) > 150 || strlen($description) > 5000 || strlen($venue) > 255
                || !$valid_date || $valid_date->format('Y-m-d') !== $date || !$valid_start || $valid_start->format('H:i') !== $start
                || !$valid_end || $valid_end->format('H:i') !== $end || strcmp($end, $start) <= 0
                || !$valid_topic || !$valid_link || !in_array($session_type, ['lecture', 'online', 'practical', 'tutorial'], true)) {
                flash('danger', 'Enter valid session details, with an end time after the start time.');
            } else {
                db_run(
                    'INSERT INTO learning_sessions
                     (offering_id,topic_id,lecturer_id,title,description,session_type,session_date,start_time,end_time,venue,meeting_link,status)
                     VALUES (?,?,?,?,?,?,?,?,?,?,?,\"scheduled\")',
                    [$posted_offering_id, $topic_id ?: null, $lecturer_id, $title, $description ?: null, $session_type, $date, $start, $end, $venue ?: null, $meeting_link ?: null]
                );
                audit_log($lecturer_id, 'learning_session_scheduled', 'Scheduled session ' . $title);
                flash('success', 'Learning session scheduled.');
            }
        } elseif ($action === 'cancel') {
            $session_id = (int) ($_POST['session_id'] ?? 0);
            $session = db_one('SELECT id FROM learning_sessions WHERE id=? AND offering_id=? AND lecturer_id=?', [$session_id, $posted_offering_id, $lecturer_id]);
            if ($session) {
                db_run('UPDATE learning_sessions SET status="cancelled" WHERE id=?', [$session_id]);
                audit_log($lecturer_id, 'learning_session_cancelled', 'Cancelled learning session ' . $session_id);
                flash('success', 'Learning session cancelled.');
            } else {
                flash('danger', 'Session not found.');
            }
        }
        $offering_id = $posted_offering_id;
    }
    redirect('/lecturer/sessions.php?offering_id=' . $offering_id);
}

$offerings = db_all('SELECT co.id,c.code,c.name FROM course_offerings co JOIN courses c ON c.id=co.course_id WHERE co.lecturer_id=? ORDER BY c.code', [$lecturer_id]);
$offering_ids = array_map('intval', array_column($offerings, 'id'));
if (!in_array($offering_id, $offering_ids, true)) {
    $offering_id = (int) ($offerings[0]['id'] ?? 0);
}
$topics = $offering_id ? db_all('SELECT id,title FROM course_topics WHERE offering_id=? AND status="published" ORDER BY position,title', [$offering_id]) : [];
$sessions = $offering_id
    ? db_all('SELECT ls.*,ct.title AS topic_title FROM learning_sessions ls LEFT JOIN course_topics ct ON ct.id=ls.topic_id WHERE ls.offering_id=? AND ls.lecturer_id=? ORDER BY ls.session_date DESC,ls.start_time DESC', [$offering_id, $lecturer_id])
    : [];

$page_title = 'Learning Sessions';
include __DIR__ . '/../includes/header.php';
include __DIR__ . '/../includes/sidebar.php';
?>
<main class="main-shell"><header class="topbar"><div class="d-flex align-items-center gap-2"><button class="btn d-lg-none" onclick="toggleSidebar()"><i class="bi bi-list"></i></button><strong><?=e($page_title)?></strong></div><div class="user-chip"><div class="initials"><?=e($initials)?></div><strong><?=e($full_name)?></strong></div></header><div class="page-content">
<?php $flash=$_SESSION['flash']??null;unset($_SESSION['flash']);if($flash):?><div class="alert alert-<?=e($flash['type'])?>"><?=e($flash['message'])?></div><?php endif;?>
<?php if(!$offerings):?><div class="card p-4"><div class="empty-state">No course offerings have been assigned to you.</div></div><?php else:?>
<form method="get" class="card p-3 mb-4"><label class="form-label" for="sessionOffering">Course offering</label><select class="form-select" id="sessionOffering" name="offering_id" onchange="this.form.submit()"><?php foreach($offerings as $offering):?><option value="<?=(int)$offering['id']?>" <?=$offering_id==(int)$offering['id']?'selected':''?>><?=e($offering['code'].' · '.$offering['name'])?></option><?php endforeach;?></select></form>
<section class="card p-4 mb-4"><h1 class="h5">Schedule learning session</h1><form method="post" class="row g-3"><?=csrf_field()?><input type="hidden" name="action" value="save"><input type="hidden" name="offering_id" value="<?=(int)$offering_id?>">
<div class="col-md-6"><label class="form-label">Title</label><input class="form-control" name="title" maxlength="150" required></div><div class="col-md-6"><label class="form-label">Topic</label><select class="form-select" name="topic_id"><option value="0">Course-wide</option><?php foreach($topics as $topic):?><option value="<?=(int)$topic['id']?>"><?=e($topic['title'])?></option><?php endforeach;?></select></div>
<div class="col-md-12"><label class="form-label">Description</label><textarea class="form-control" name="description" maxlength="5000" rows="3"></textarea></div>
<div class="col-md-3"><label class="form-label">Type</label><select class="form-select" name="session_type"><option value="lecture">Physical lecture</option><option value="online">Online</option><option value="practical">Practical</option><option value="tutorial">Tutorial</option></select></div><div class="col-md-3"><label class="form-label">Date</label><input class="form-control" type="date" name="session_date" required></div><div class="col-md-3"><label class="form-label">Start</label><input class="form-control" type="time" name="start_time" required></div><div class="col-md-3"><label class="form-label">End</label><input class="form-control" type="time" name="end_time" required></div>
<div class="col-md-6"><label class="form-label">Venue</label><input class="form-control" name="venue" maxlength="255"></div><div class="col-md-6"><label class="form-label">Meeting link</label><input class="form-control" type="url" name="meeting_link" maxlength="2048" placeholder="https://..."></div>
<div class="col-12"><button class="btn btn-maroon">Schedule Session</button></div></form></section>
<section class="card p-4"><h2 class="h5">Scheduled sessions</h2><?php if(!$sessions):?><div class="empty-state">No learning sessions have been scheduled.</div><?php else:foreach($sessions as $session):?><article class="border-bottom py-3"><div class="d-flex justify-content-between align-items-start gap-3"><div><strong><?=e($session['title'])?></strong><div class="small text-muted"><?=e(ucfirst($session['session_type']))?> · <?=e(date('d M Y',strtotime($session['session_date'])))?> · <?=e(substr($session['start_time'],0,5).'–'.substr($session['end_time'],0,5))?><?=!empty($session['topic_title'])?' · '.e($session['topic_title']):''?></div><?php if($session['description']):?><div class="mt-1"><?=nl2br(e($session['description']))?></div><?php endif;?><?php if($session['venue']):?><div class="small">Venue: <?=e($session['venue'])?></div><?php endif;?><?php if($session['meeting_link']):?><a class="small" href="<?=e($session['meeting_link'])?>" target="_blank" rel="noopener noreferrer">Join online session</a><?php endif;?></div><span class="badge <?=$session['status']==='cancelled'?'bg-secondary':'bg-success'?>"><?=e(ucfirst($session['status']))?></span></div><?php if($session['status']==='scheduled'):?><form method="post" class="mt-2"><?=csrf_field()?><input type="hidden" name="action" value="cancel"><input type="hidden" name="offering_id" value="<?=(int)$offering_id?>"><input type="hidden" name="session_id" value="<?=(int)$session['id']?>"><button class="btn btn-sm btn-outline-secondary">Cancel session</button></form><?php endif;?></article><?php endforeach;endif;?></section>
<?php endif;?>
</div><?php include __DIR__.'/../includes/footer.php';?>
