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
        redirect('/registrar/calendar.php');
    }

    $action = (string) ($_POST['action'] ?? '');
    $calendarId = filter_var($_POST['calendar_id'] ?? null, FILTER_VALIDATE_INT) ?: 0;
    if ($action === 'approve' || $action === 'archive') {
        $calendar = db_one('SELECT id,status FROM academic_calendars WHERE id=?', [$calendarId]);
        $valid = $calendar && (
            ($action === 'approve' && $calendar['status'] === 'pending_approval')
            || ($action === 'archive' && in_array($calendar['status'], ['published','pending_approval','draft'], true))
        );
        if (!$valid) {
            flash('danger', 'That calendar can no longer be changed using this action.');
            redirect('/registrar/calendar.php');
        }

        try {
            db()->beginTransaction();
            if ($action === 'approve') {
                registrar_publish_calendar($calendarId, $actorId);
                audit_log($actorId, 'academic_calendar_published', 'Approved and published academic calendar.', 'academic_calendars', $calendarId);
                flash('success', 'Academic calendar approved and published.');
            } else {
                db_run('UPDATE academic_calendars SET status="archived" WHERE id=?', [$calendarId]);
                audit_log($actorId, 'academic_calendar_archived', 'Archived academic calendar.', 'academic_calendars', $calendarId, $calendar['status'], 'archived');
                flash('success', 'Academic calendar archived.');
            }
            db()->commit();
        } catch (PDOException $exception) {
            if (db()->inTransaction()) {
                db()->rollBack();
            }
            error_log('Academic calendar workflow failed: '.$exception->getMessage());
            flash('danger', 'The calendar could not be updated. Check the calendar and try again.');
        }
        redirect('/registrar/calendar.php');
    }

    if ($action !== 'save' && $action !== 'publish') {
        flash('danger', 'Choose a valid calendar action.');
        redirect('/registrar/calendar.php');
    }

    $values = registrar_calendar_form_values($_POST);
    $calendarId = filter_var($_POST['calendar_id'] ?? null, FILTER_VALIDATE_INT) ?: 0;
    $current = $calendarId ? db_one('SELECT * FROM academic_calendars WHERE id=?', [$calendarId]) : null;
    if (($calendarId && (!$current || $current['status'] !== 'draft'))) {
        flash('danger', 'Only draft calendars can be edited.');
        redirect('/registrar/calendar.php');
    }

    $errors = registrar_calendar_validation_errors($values, $calendarId ?: null);
    $semester = db_one('SELECT id FROM semesters WHERE id=?', [$values['semester_id']]);
    $existing = db_one('SELECT id FROM academic_calendars WHERE semester_id=? AND id<>?', [$values['semester_id'], $calendarId]);
    if (!$semester) {
        $errors[] = 'Choose an existing semester.';
    } elseif ($existing) {
        $errors[] = 'A calendar already exists for that semester.';
    }

    if ($errors) {
        flash('danger', implode(' ', array_unique($errors)));
        redirect($calendarId ? '/registrar/calendar.php?edit='.$calendarId : '/registrar/calendar.php');
    }

    $approvalRequired = registrar_calendar_setting('calendar_requires_approval', '0') === '1';
    $status = $action === 'publish' ? ($approvalRequired ? 'pending_approval' : 'published') : 'draft';
    $fields = [
        $values['semester_id'], $values['year_start'], $values['year_end'],
        $values['registration_open'], $values['registration_close'],
        $values['lecture_start'], $values['lecture_end'], $values['exam_start'],
        $values['exam_end'], $values['marks_deadline'], $values['results_release'],
        $values['retake_reg_deadline'], $values['supp_exam_start'],
    ];

    try {
        db()->beginTransaction();
        if ($calendarId) {
            db_run(
                'UPDATE academic_calendars SET semester_id=?,year_start=?,year_end=?,registration_open=?,registration_close=?,
                 lecture_start=?,lecture_end=?,exam_start=?,exam_end=?,marks_deadline=?,results_release=?,
                 retake_reg_deadline=?,supp_exam_start=? WHERE id=?',
                array_merge($fields, [$calendarId])
            );
            audit_log($actorId, 'academic_calendar_updated', 'Updated academic calendar draft.', 'academic_calendars', $calendarId);
        } else {
            db_run(
                'INSERT INTO academic_calendars
                 (semester_id,year_start,year_end,registration_open,registration_close,lecture_start,lecture_end,
                  exam_start,exam_end,marks_deadline,results_release,retake_reg_deadline,supp_exam_start,status,created_by)
                 VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
                array_merge($fields, [$status, $actorId])
            );
            $calendarId = (int) db()->lastInsertId();
            audit_log($actorId, 'academic_calendar_created', 'Created academic calendar.', 'academic_calendars', $calendarId);
        }

        if ($action === 'publish') {
            if ($approvalRequired) {
                db_run('UPDATE academic_calendars SET status="pending_approval" WHERE id=?', [$calendarId]);
                audit_log($actorId, 'academic_calendar_submitted', 'Submitted academic calendar for approval.', 'academic_calendars', $calendarId);
                flash('success', 'Academic calendar submitted for approval.');
            } else {
                registrar_publish_calendar($calendarId, $actorId);
                audit_log($actorId, 'academic_calendar_published', 'Published academic calendar.', 'academic_calendars', $calendarId);
                flash('success', 'Academic calendar published.');
            }
        } else {
            flash('success', 'Academic calendar draft saved.');
        }
        db()->commit();
    } catch (PDOException $exception) {
        if (db()->inTransaction()) {
            db()->rollBack();
        }
        error_log('Academic calendar save failed: '.$exception->getMessage());
        flash('danger', 'The calendar could not be saved. Check for duplicate semester dates and try again.');
    }
    redirect('/registrar/calendar.php');
}

$editId = filter_var($_GET['edit'] ?? null, FILTER_VALIDATE_INT) ?: 0;
$editing = $editId ? db_one('SELECT * FROM academic_calendars WHERE id=? AND status="draft"', [$editId]) : null;
$semesters = db_all(
    'SELECT s.id,s.academic_year,s.name
     FROM semesters s LEFT JOIN academic_calendars ac ON ac.semester_id=s.id
     WHERE ac.id IS NULL OR ac.id=?
     ORDER BY s.academic_year DESC,s.name',
    [$editId]
);
$calendars = db_all(
    'SELECT ac.*,s.academic_year,s.name,creator.first_name,creator.last_name
     FROM academic_calendars ac
     JOIN semesters s ON s.id=ac.semester_id
     JOIN users creator ON creator.id=ac.created_by
     ORDER BY ac.year_start DESC,ac.id DESC'
);
$approvalRequired = registrar_calendar_setting('calendar_requires_approval', '0') === '1';

$page_title = 'Academic Calendar';
include __DIR__.'/../includes/header.php';
include __DIR__.'/../includes/sidebar.php';
?>
<main class="main-shell">
    <header class="topbar">
        <div class="d-flex align-items-center gap-2">
            <button class="btn d-lg-none" type="button" aria-label="Open navigation" onclick="toggleSidebar()"><i class="bi bi-list"></i></button>
            <strong>Academic Calendar</strong>
        </div>
        <span class="text-muted small">Times are in <?=e(APP_TIMEZONE)?></span>
    </header>
    <div class="page-content">
        <section class="mb-4">
            <h1 class="h3 mb-1">Academic Calendar</h1>
            <p class="text-muted">Create, review, publish, and archive official academic schedules.</p>
        </section>

        <?php if ($editId && !$editing):?>
            <div class="alert alert-warning">Only draft calendars can be edited.</div>
        <?php endif;?>

        <section class="card p-4 mb-4">
            <h2 class="h5 mb-3"><?= $editing ? 'Edit calendar draft' : 'Create calendar' ?></h2>
            <form method="post">
                <?=csrf_field()?>
                <input type="hidden" name="calendar_id" value="<?=e($editing['id'] ?? '')?>">
                <div class="row g-3">
                    <div class="col-md-4">
                        <label class="form-label" for="semester_id">Semester</label>
                        <select class="form-select" name="semester_id" id="semester_id" required>
                            <option value="">Select a semester</option>
                            <?php foreach ($semesters as $semester):?>
                                <option value="<?=e($semester['id'])?>" <?=((int)($editing['semester_id']??0)===(int)$semester['id'])?'selected':''?>>
                                    <?=e($semester['academic_year'].' · '.$semester['name'])?>
                                </option>
                            <?php endforeach;?>
                        </select>
                    </div>
                    <?php
                    $dateFields = [
                        'year_start' => 'Academic year starts',
                        'year_end' => 'Academic year ends',
                        'registration_open' => 'Registration opens',
                        'registration_close' => 'Registration closes',
                        'lecture_start' => 'Lectures start',
                        'lecture_end' => 'Lectures end',
                        'exam_start' => 'Examinations start',
                        'exam_end' => 'Examinations end',
                        'marks_deadline' => 'Marks submission deadline',
                        'results_release' => 'Results release (optional)',
                        'retake_reg_deadline' => 'Retake registration deadline (optional)',
                        'supp_exam_start' => 'Supplementary examinations start (optional)',
                    ];
                    foreach ($dateFields as $field => $label):
                        $isDateTime = in_array($field, ['registration_open','registration_close'], true);
                        $stored = $editing[$field] ?? '';
                        $inputValue = $stored ? date($isDateTime ? 'Y-m-d\TH:i' : 'Y-m-d', strtotime($stored)) : '';
                        $optional = in_array($field, ['results_release','retake_reg_deadline','supp_exam_start'], true);
                    ?>
                    <div class="col-md-4">
                        <label class="form-label" for="<?=e($field)?>"><?=e($label)?></label>
                        <input class="form-control" id="<?=e($field)?>" type="<?=$isDateTime?'datetime-local':'date'?>"
                               name="<?=e($field)?>" value="<?=e($inputValue)?>" <?=$optional?'':'required'?>>
                    </div>
                    <?php endforeach;?>
                </div>
                <div class="d-flex gap-2 mt-4">
                    <button class="btn btn-outline-primary" type="submit" name="action" value="save">Save draft</button>
                    <button class="btn btn-primary" type="submit" name="action" value="publish">
                        <?=$approvalRequired?'Submit for approval':'Publish calendar'?>
                    </button>
                </div>
                <?php if($approvalRequired):?><small class="d-block text-muted mt-2">Calendar approval is enabled. Submitted calendars will remain unpublished until approved.</small><?php endif;?>
            </form>
        </section>

        <section class="card p-4">
            <h2 class="h5 mb-3">Calendar records</h2>
            <div class="table-responsive">
                <table class="table align-middle">
                    <thead><tr><th>Academic year</th><th>Semester</th><th>Period</th><th>Status</th><th>Registration</th><th>Actions</th></tr></thead>
                    <tbody>
                    <?php foreach($calendars as $calendar):?>
                        <tr>
                            <td><?=e($calendar['academic_year'])?></td>
                            <td><?=e($calendar['name'])?></td>
                            <td><?=e(date('d M Y',strtotime($calendar['year_start'])).' – '.date('d M Y',strtotime($calendar['year_end'])))?></td>
                            <td><span class="badge text-bg-<?=match($calendar['status']){'published'=>'success','pending_approval'=>'warning','archived'=>'secondary',default=>'light text-dark'}?>"><?=e(ucwords(str_replace('_',' ',$calendar['status'])))?></span></td>
                            <td><?=e(date('d M Y H:i',strtotime($calendar['registration_open'])).' – '.date('d M Y H:i',strtotime($calendar['registration_close'])))?></td>
                            <td>
                                <div class="d-flex gap-2 flex-wrap">
                                    <?php if($calendar['status']==='draft'):?>
                                        <a class="btn btn-sm btn-outline-primary" href="<?=e(BASE_URL.'/registrar/calendar.php?edit='.$calendar['id'])?>">Edit</a>
                                    <?php endif;?>
                                    <?php if($calendar['status']==='pending_approval'):?>
                                        <form method="post" class="d-inline">
                                            <?=csrf_field()?><input type="hidden" name="calendar_id" value="<?=e($calendar['id'])?>">
                                            <button class="btn btn-sm btn-success" name="action" value="approve">Approve &amp; publish</button>
                                        </form>
                                    <?php endif;?>
                                    <?php if(in_array($calendar['status'],['draft','pending_approval','published'],true)):?>
                                        <form method="post" class="d-inline" onsubmit="return confirm('Archive this academic calendar?')">
                                            <?=csrf_field()?><input type="hidden" name="calendar_id" value="<?=e($calendar['id'])?>">
                                            <button class="btn btn-sm btn-outline-secondary" name="action" value="archive">Archive</button>
                                        </form>
                                    <?php endif;?>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach;?>
                    <?php if(!$calendars):?><tr><td colspan="6" class="text-muted text-center py-4">No academic calendars have been created.</td></tr><?php endif;?>
                    </tbody>
                </table>
            </div>
        </section>
    </div>
</main>
<?php include __DIR__.'/../includes/footer.php'; ?>
