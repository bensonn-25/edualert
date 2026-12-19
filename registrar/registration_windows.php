<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/../includes/db.php';
require_once __DIR__.'/../includes/helpers.php';
require_once __DIR__.'/../includes/auth.php';
require_once __DIR__.'/../includes/registrar_permissions.php';
require_once __DIR__.'/../includes/registrar_calendar.php';
require_permission('manage_academic_calendar');

$actor = current_user();
$actorId = (int) $actor['id'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_check()) {
        flash('danger', 'Your request could not be verified. Please try again.');
        redirect('/registrar/registration_windows.php');
    }

    $action = (string) ($_POST['action'] ?? '');
    $windowId = filter_var($_POST['window_id'] ?? null, FILTER_VALIDATE_INT) ?: 0;
    if ($action === 'delete' && $windowId > 0) {
        $existing = db_one('SELECT * FROM registration_windows WHERE id=?', [$windowId]);
        if (!$existing) {
            flash('danger', 'That registration window no longer exists.');
        } else {
            db_run('DELETE FROM registration_windows WHERE id=?', [$windowId]);
            audit_log($actorId, 'registration_window_deleted', 'Deleted registration window.', 'registration_windows', $windowId, json_encode($existing), null);
            flash('success', 'Registration window deleted.');
        }
        redirect('/registrar/registration_windows.php');
    }

    if ($action !== 'save') {
        flash('danger', 'Choose a valid registration-window action.');
        redirect('/registrar/registration_windows.php');
    }

    $calendarId = filter_var($_POST['calendar_id'] ?? null, FILTER_VALIDATE_INT) ?: 0;
    $programmeId = ($_POST['programme_id'] ?? '') === '' ? null : (filter_var($_POST['programme_id'], FILTER_VALIDATE_INT) ?: 0);
    $studyYear = ($_POST['study_year'] ?? '') === '' ? null : (filter_var($_POST['study_year'], FILTER_VALIDATE_INT) ?: 0);
    $opening = registrar_calendar_date($_POST['opening_datetime'] ?? null, true);
    $closing = registrar_calendar_date($_POST['closing_datetime'] ?? null, true);
    $calendar = db_one('SELECT id FROM academic_calendars WHERE id=? AND status="published"', [$calendarId]);
    $errors = [];
    if (!$calendar) {
        $errors[] = 'Choose a published academic calendar.';
    }
    if ($programmeId !== null && ($programmeId < 1 || !db_one('SELECT id FROM programmes WHERE id=?', [$programmeId]))) {
        $errors[] = 'Choose a valid programme or leave the programme field blank.';
    }
    if ($studyYear !== null && ($studyYear < 1 || $studyYear > 8)) {
        $errors[] = 'Study year must be from 1 to 8, or left blank for all years.';
    }
    if ($opening === null || $closing === null || $opening >= $closing) {
        $errors[] = 'Enter valid opening and closing times, with the opening time first.';
    }

    $existing = $windowId ? db_one('SELECT * FROM registration_windows WHERE id=?', [$windowId]) : null;
    if ($windowId && !$existing) {
        $errors[] = 'That registration window no longer exists.';
    }
    if (!$errors) {
        $overlap = db_one(
            'SELECT id FROM registration_windows
             WHERE calendar_id=? AND programme_id <=> ? AND study_year <=> ?
             AND opening_datetime < ? AND closing_datetime > ?
             AND (? = 0 OR id <> ?) LIMIT 1',
            [$calendarId, $programmeId, $studyYear, $closing, $opening, $windowId, $windowId]
        );
        if ($overlap) {
            $errors[] = 'This registration window overlaps another window for the same programme and study year.';
        }
    }
    if ($errors) {
        flash('danger', implode(' ', $errors));
        redirect($windowId ? '/registrar/registration_windows.php?edit='.$windowId : '/registrar/registration_windows.php');
    }

    $newValue = json_encode([
        'calendar_id' => $calendarId,
        'programme_id' => $programmeId,
        'study_year' => $studyYear,
        'opening_datetime' => $opening,
        'closing_datetime' => $closing,
    ]);
    if ($windowId) {
        db_run(
            'UPDATE registration_windows
             SET calendar_id=?,programme_id=?,study_year=?,opening_datetime=?,closing_datetime=?
             WHERE id=?',
            [$calendarId, $programmeId, $studyYear, $opening, $closing, $windowId]
        );
        audit_log($actorId, 'registration_window_updated', 'Updated registration window.', 'registration_windows', $windowId, json_encode($existing), $newValue);
        flash('success', 'Registration window updated.');
    } else {
        db_run(
            'INSERT INTO registration_windows
             (calendar_id,programme_id,study_year,opening_datetime,closing_datetime,created_by)
             VALUES (?,?,?,?,?,?)',
            [$calendarId, $programmeId, $studyYear, $opening, $closing, $actorId]
        );
        $windowId = (int) db()->lastInsertId();
        audit_log($actorId, 'registration_window_created', 'Created registration window.', 'registration_windows', $windowId, null, $newValue);
        flash('success', 'Registration window created.');
    }
    redirect('/registrar/registration_windows.php');
}

$editId = filter_var($_GET['edit'] ?? null, FILTER_VALIDATE_INT) ?: 0;
$editing = $editId ? db_one('SELECT * FROM registration_windows WHERE id=?', [$editId]) : null;
$calendars = db_all(
    'SELECT ac.id,ac.registration_open,ac.registration_close,s.academic_year,s.name
     FROM academic_calendars ac JOIN semesters s ON s.id=ac.semester_id
     WHERE ac.status="published" ORDER BY ac.year_start DESC'
);
$programmes = db_all('SELECT id,code,name FROM programmes WHERE status="active" ORDER BY name');
$windows = db_all(
    'SELECT rw.*,s.academic_year,s.name AS semester_name,p.code AS programme_code,p.name AS programme_name
     FROM registration_windows rw
     JOIN academic_calendars ac ON ac.id=rw.calendar_id
     JOIN semesters s ON s.id=ac.semester_id
     LEFT JOIN programmes p ON p.id=rw.programme_id
     ORDER BY rw.opening_datetime DESC,rw.id DESC'
);
$now = (new DateTimeImmutable('now', new DateTimeZone(APP_TIMEZONE)))->format('Y-m-d H:i:s');

$page_title = 'Registration Windows';
include __DIR__.'/../includes/header.php';
include __DIR__.'/../includes/sidebar.php';
?>
<main class="main-shell">
    <header class="topbar">
        <div class="d-flex align-items-center gap-2">
            <button class="btn d-lg-none" type="button" aria-label="Open navigation" onclick="toggleSidebar()"><i class="bi bi-list"></i></button>
            <strong>Registration Windows</strong>
        </div>
        <span class="text-muted small">Times are in <?=e(APP_TIMEZONE)?></span>
    </header>
    <div class="page-content">
        <section class="mb-4"><h1 class="h3 mb-1">Registration Windows</h1><p class="text-muted">Set registration availability by academic calendar, programme, and study year.</p></section>
        <section class="card p-4 mb-4">
            <h2 class="h5 mb-3"><?=$editing?'Edit registration window':'Create registration window'?></h2>
            <form method="post">
                <?=csrf_field()?>
                <input type="hidden" name="window_id" value="<?=e($editing['id']??'')?>">
                <div class="row g-3">
                    <div class="col-lg-4">
                        <label class="form-label" for="calendar_id">Published calendar</label>
                        <select class="form-select" name="calendar_id" id="calendar_id" required>
                            <option value="">Select a calendar</option>
                            <?php foreach($calendars as $calendar):?>
                                <option value="<?=e($calendar['id'])?>" <?=((int)($editing['calendar_id']??0)===(int)$calendar['id'])?'selected':''?>>
                                    <?=e($calendar['academic_year'].' · '.$calendar['name'])?>
                                </option>
                            <?php endforeach;?>
                        </select>
                    </div>
                    <div class="col-lg-4">
                        <label class="form-label" for="programme_id">Programme <span class="text-muted">(optional: all programmes)</span></label>
                        <select class="form-select" name="programme_id" id="programme_id">
                            <option value="">All programmes</option>
                            <?php foreach($programmes as $programme):?>
                                <option value="<?=e($programme['id'])?>" <?=((int)($editing['programme_id']??0)===(int)$programme['id']&&$editing['programme_id']!==null)?'selected':''?>>
                                    <?=e($programme['code'].' · '.$programme['name'])?>
                                </option>
                            <?php endforeach;?>
                        </select>
                    </div>
                    <div class="col-lg-4">
                        <label class="form-label" for="study_year">Study year <span class="text-muted">(optional: all years)</span></label>
                        <select class="form-select" name="study_year" id="study_year">
                            <option value="">All study years</option>
                            <?php for($year=1;$year<=8;$year++):?><option value="<?=$year?>" <?=((int)($editing['study_year']??0)===$year)?'selected':''?>>Year <?=$year?></option><?php endfor;?>
                        </select>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label" for="opening_datetime">Opens</label>
                        <input class="form-control" type="datetime-local" id="opening_datetime" name="opening_datetime"
                               value="<?=e(isset($editing['opening_datetime'])?date('Y-m-d\TH:i',strtotime($editing['opening_datetime'])):'')?>" required>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label" for="closing_datetime">Closes</label>
                        <input class="form-control" type="datetime-local" id="closing_datetime" name="closing_datetime"
                               value="<?=e(isset($editing['closing_datetime'])?date('Y-m-d\TH:i',strtotime($editing['closing_datetime'])):'')?>" required>
                    </div>
                </div>
                <div class="mt-3"><button class="btn btn-primary" name="action" value="save">Save window</button></div>
            </form>
        </section>
        <section class="card p-4">
            <h2 class="h5 mb-3">Configured windows</h2>
            <div class="table-responsive">
                <table class="table align-middle">
                    <thead><tr><th>Academic calendar</th><th>Programme</th><th>Study year</th><th>Opens</th><th>Closes</th><th>Status</th><th>Actions</th></tr></thead>
                    <tbody>
                    <?php foreach($windows as $window):
                        $status=$now < $window['opening_datetime']?'Scheduled':($now <= $window['closing_datetime']?'Open':'Closed');
                    ?>
                        <tr>
                            <td><?=e($window['academic_year'].' · '.$window['semester_name'])?></td>
                            <td><?=e($window['programme_code']?($window['programme_code'].' · '.$window['programme_name']):'All programmes')?></td>
                            <td><?=e($window['study_year']?'Year '.$window['study_year']:'All years')?></td>
                            <td><?=e(date('d M Y, H:i',strtotime($window['opening_datetime'])))?></td>
                            <td><?=e(date('d M Y, H:i',strtotime($window['closing_datetime'])))?></td>
                            <td><span class="badge text-bg-<?=$status==='Open'?'success':($status==='Scheduled'?'info':'secondary')?>"><?=e($status)?></span></td>
                            <td><div class="d-flex gap-2">
                                <a class="btn btn-sm btn-outline-primary" href="<?=e(BASE_URL.'/registrar/registration_windows.php?edit='.$window['id'])?>">Edit</a>
                                <form method="post" onsubmit="return confirm('Delete this registration window?')">
                                    <?=csrf_field()?><input type="hidden" name="window_id" value="<?=e($window['id'])?>">
                                    <button class="btn btn-sm btn-outline-danger" name="action" value="delete">Delete</button>
                                </form>
                            </div></td>
                        </tr>
                    <?php endforeach;?>
                    <?php if(!$windows):?><tr><td colspan="7" class="text-muted text-center py-4">No registration windows have been configured.</td></tr><?php endif;?>
                    </tbody>
                </table>
            </div>
        </section>
    </div>
</main>
<?php include __DIR__.'/../includes/footer.php'; ?>
