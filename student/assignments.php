<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/grading.php';
require_role('student');

$student = current_student();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_check()) {
        flash('danger', 'Your session expired. Please try again.');
    } else {
        $assignment_id = (int) ($_POST['assignment_id'] ?? 0);
        $assignment = db_one(
            'SELECT a.id,a.due_at,a.allow_resubmission,a.publication_status
             FROM assignments a
             WHERE a.id = ? AND a.publication_status = "published" AND EXISTS (
                 SELECT 1 FROM enrolments e
                 WHERE e.offering_id = a.offering_id AND e.student_id = ? AND e.status = "enrolled"
             )',
            [$assignment_id, $student['id']]
        );
        $file = $_FILES['submission'] ?? null;
        $allowed_extensions = ['pdf', 'doc', 'docx', 'zip'];
        $extension = strtolower(pathinfo($file['name'] ?? '', PATHINFO_EXTENSION));
        $existing = $assignment
            ? db_one('SELECT id,file_path,file_name,submission_text,submitted_at,marks FROM submissions WHERE assignment_id=? AND student_id=?', [$assignment_id,$student['id']])
            : null;

        if (!$assignment) {
            flash('danger', 'Assignment not found in your enrolled courses.');
        } elseif ($existing && $existing['marks'] !== null) {
            flash('danger', 'This assignment has already been marked. Resubmission requires an authorized correction or resubmission process.');
        } elseif ($existing && (int) $assignment['allow_resubmission'] !== 1) {
            flash('danger', 'Resubmission is not allowed for this assignment.');
        } elseif (!$file || $file['error'] !== UPLOAD_ERR_OK) {
            $upload_errors=[
                UPLOAD_ERR_INI_SIZE=>'The file exceeds the server upload limit.',
                UPLOAD_ERR_FORM_SIZE=>'The file exceeds the form upload limit.',
                UPLOAD_ERR_PARTIAL=>'The file was only partially uploaded.',
                UPLOAD_ERR_NO_FILE=>'Select a file to submit.',
                UPLOAD_ERR_NO_TMP_DIR=>'The server temporary upload folder is missing.',
                UPLOAD_ERR_CANT_WRITE=>'The server cannot write the uploaded file.',
                UPLOAD_ERR_EXTENSION=>'A PHP extension stopped the upload.',
            ];
            $error_code=(int)($file['error'] ?? UPLOAD_ERR_NO_FILE);
            flash('danger',$upload_errors[$error_code]??'The file could not be uploaded.');
        } elseif ($file['size'] > 5 * 1024 * 1024 || !in_array($extension, $allowed_extensions, true)) {
            flash('danger', 'Upload a PDF, DOC, DOCX or ZIP file under 5 MB.');
        } else {
            $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
            $valid_mime = [
                'pdf' => ['application/pdf'],
                'doc' => ['application/msword','application/x-ole-storage','application/octet-stream'],
                'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document','application/zip','application/octet-stream'],
                'zip' => ['application/zip','application/x-zip','application/x-zip-compressed','application/octet-stream'],
            ];
            if (!isset($valid_mime[$extension]) || !in_array($mime, $valid_mime[$extension], true)) {
                flash('danger', 'The uploaded file content does not match the selected file type.');
            } else {
            $filename = bin2hex(random_bytes(12)) . '.' . $extension;
            $upload_path = __DIR__ . '/../uploads/' . $filename;
            $upload_dir = dirname($upload_path);
            if (!is_dir($upload_dir)) {
                flash('danger', 'The upload folder does not exist.');
            } elseif (!is_writable($upload_dir)) {
                flash('danger', 'The upload folder is not writable by the server.');
            } elseif (!move_uploaded_file($file['tmp_name'], $upload_path)) {
                flash('danger', 'The server rejected the upload. Check the file size and PHP upload settings.');
            } else {
                $pdo = db();
                try {
                    $pdo->beginTransaction();
                    $is_late = !empty($assignment['due_at']) && strtotime($assignment['due_at']) < time();
                    $reference = 'SUB-' . strtoupper(bin2hex(random_bytes(8)));
                    if ($existing) {
                        db_run(
                            'INSERT INTO submission_history
                             (submission_id,file_path,file_name,submission_text,submitted_at)
                             VALUES (?,?,?,?,?)',
                            [$existing['id'],$existing['file_path'],$existing['file_name'],$existing['submission_text'],$existing['submitted_at']]
                        );
                        db_run(
                            'UPDATE submissions
                             SET file_path=?,file_name=?,submission_reference=?,submission_status=?,is_late=?,submitted_at=NOW(),marks=NULL
                             WHERE id=?',
                            ['uploads/'.$filename,$file['name'],$reference,$is_late?'late':'submitted',$is_late?(1):(0),$existing['id']]
                        );
                    } else {
                        db_run(
                            'INSERT INTO submissions
                             (assignment_id,student_id,file_path,file_name,submission_reference,submission_status,is_late)
                             VALUES (?,?,?,?,?,?,?)',
                            [$assignment_id,$student['id'],'uploads/'.$filename,$file['name'],$reference,$is_late?'late':'submitted',$is_late?(1):(0)]
                        );
                    }
                    audit_log((int) current_user()['id'],'assignment_submitted','Submitted assignment '.$assignment_id.' with reference '.$reference);
                    $pdo->commit();
                    flash('success','Your assignment was submitted successfully. Submission reference: '.$reference);
                } catch (Throwable $error) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    @unlink($upload_path);
                    error_log($error->getMessage());
                    flash('danger','The submission could not be recorded.');
                }
            }
            }
        }
    }
    redirect('/student/assignments.php');
}

$assignments = db_all(
    'SELECT a.*, c.code, c.name AS course_name, sub.file_path AS submitted_file,
            sub.submitted_at, sub.marks
     FROM assignments a
     JOIN course_offerings co ON co.id = a.offering_id
     JOIN courses c ON c.id = co.course_id
     LEFT JOIN submissions sub ON sub.assignment_id = a.id AND sub.student_id = ?
     WHERE a.publication_status = "published" AND EXISTS (
         SELECT 1 FROM enrolments e
         WHERE e.offering_id = co.id AND e.student_id = ? AND e.status = "enrolled"
     )
     ORDER BY a.due_at IS NULL, a.due_at',
    [$student['id'], $student['id']]
);

$filter = $_GET['filter'] ?? 'all';
$search = trim($_GET['q'] ?? '');
$now = time();
$counts = ['all' => count($assignments), 'upcoming' => 0, 'submitted' => 0, 'overdue' => 0];
$visible_assignments = [];

foreach ($assignments as $assignment) {
    $due_time = $assignment['due_at'] ? strtotime($assignment['due_at']) : null;
    $is_submitted = !empty($assignment['submitted_at']);
    $is_overdue = !$is_submitted && $due_time !== null && $due_time < $now;
    $is_due_soon = !$is_submitted && $due_time !== null && $due_time >= $now && $due_time <= $now + 7 * 86400;
    $assignment['is_submitted'] = $is_submitted;
    $assignment['is_overdue'] = $is_overdue;
    $assignment['is_due_soon'] = $is_due_soon;
    $assignment['due_time'] = $due_time;

    if ($is_submitted) {
        $counts['submitted']++;
    } elseif ($is_overdue) {
        $counts['overdue']++;
    } else {
        $counts['upcoming']++;
    }

    $matches_filter = $filter === 'all'
        || ($filter === 'upcoming' && !$is_submitted && !$is_overdue)
        || ($filter === 'submitted' && $is_submitted)
        || ($filter === 'overdue' && $is_overdue);
    $matches_search = $search === ''
        || stripos($assignment['title'], $search) !== false
        || stripos($assignment['code'], $search) !== false
        || stripos($assignment['course_name'], $search) !== false;

    if ($matches_filter && $matches_search) {
        $visible_assignments[] = $assignment;
    }
}

$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);
$page_title = 'Assignments';
include __DIR__ . '/../includes/header.php';
include __DIR__ . '/../includes/sidebar.php';
?>
<main class="main-shell">
    <header class="topbar">
        <div class="d-flex align-items-center gap-2">
            <button class="btn d-lg-none" onclick="toggleSidebar()" aria-label="Open menu"><i class="bi bi-list"></i></button>
            <strong><?= e($page_title) ?></strong>
        </div>
        <div class="user-chip">
            <div class="initials"><?= e($initials) ?></div>
            <strong><?= e($full_name) ?></strong>
        </div>
    </header>

    <div class="page-content assignment-page">
        <?php if ($flash): ?>
            <div class="alert alert-<?= e($flash['type']) ?> alert-dismissible fade show" role="alert">
                <?= e($flash['message']) ?>
                <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
            </div>
        <?php endif; ?>

        <div class="assignment-page-heading">
            <div>
                <div class="assignment-eyebrow"><i class="bi bi-mortarboard me-1"></i> LEARNING CENTRE</div>
                <h1 class="h3 mb-1">Assignments</h1>
                <p class="text-muted mb-0">Keep track of your coursework, deadlines and submissions.</p>
            </div>
            <div class="assignment-heading-icon"><i class="bi bi-journal-check"></i></div>
        </div>

        <div class="row g-3 assignment-summary">
            <div class="col-6 col-xl-3">
                <div class="card assignment-stat-card">
                    <span class="assignment-stat-icon assignment-stat-total"><i class="bi bi-collection"></i></span>
                    <div><span class="assignment-stat-value"><?= $counts['all'] ?></span><span class="assignment-stat-label">Total assignments</span></div>
                </div>
            </div>
            <div class="col-6 col-xl-3">
                <div class="card assignment-stat-card">
                    <span class="assignment-stat-icon assignment-stat-upcoming"><i class="bi bi-hourglass-split"></i></span>
                    <div><span class="assignment-stat-value"><?= $counts['upcoming'] ?></span><span class="assignment-stat-label">To complete</span></div>
                </div>
            </div>
            <div class="col-6 col-xl-3">
                <div class="card assignment-stat-card">
                    <span class="assignment-stat-icon assignment-stat-submitted"><i class="bi bi-check2-circle"></i></span>
                    <div><span class="assignment-stat-value"><?= $counts['submitted'] ?></span><span class="assignment-stat-label">Submitted</span></div>
                </div>
            </div>
            <div class="col-6 col-xl-3">
                <div class="card assignment-stat-card">
                    <span class="assignment-stat-icon assignment-stat-overdue"><i class="bi bi-exclamation-circle"></i></span>
                    <div><span class="assignment-stat-value"><?= $counts['overdue'] ?></span><span class="assignment-stat-label">Past due</span></div>
                </div>
            </div>
        </div>

        <form method="get" class="card assignment-toolbar">
            <div class="assignment-search">
                <i class="bi bi-search"></i>
                <input type="search" name="q" value="<?= e($search) ?>" placeholder="Search assignments or courses" aria-label="Search assignments or courses">
            </div>
            <div class="d-flex gap-2">
                <select class="form-select" name="filter" aria-label="Filter assignments">
                    <option value="all" <?= $filter === 'all' ? 'selected' : '' ?>>All assignments</option>
                    <option value="upcoming" <?= $filter === 'upcoming' ? 'selected' : '' ?>>To complete</option>
                    <option value="submitted" <?= $filter === 'submitted' ? 'selected' : '' ?>>Submitted</option>
                    <option value="overdue" <?= $filter === 'overdue' ? 'selected' : '' ?>>Past due</option>
                </select>
                <button class="btn btn-maroon" type="submit">Filter</button>
                <?php if ($search !== '' || $filter !== 'all'): ?>
                    <a class="btn btn-outline-secondary" href="assignments.php">Reset</a>
                <?php endif; ?>
            </div>
        </form>

        <?php if (!$visible_assignments): ?>
            <div class="card assignment-empty">
                <div class="empty-state">
                    <i class="bi bi-journal-x"></i>
                    <h2 class="h5 mt-3"><?= $assignments ? 'No matching assignments' : 'No assignments yet' ?></h2>
                    <p class="mb-0"><?= $assignments ? 'Try another search or filter.' : 'Assignments from your enrolled courses will appear here.' ?></p>
                </div>
            </div>
        <?php else: ?>
            <div class="assignment-results-heading">
                <h2 class="h5 mb-0"><?= $filter === 'all' ? 'Your coursework' : e(ucfirst($filter)) ?></h2>
                <span><?= count($visible_assignments) ?> <?= count($visible_assignments) === 1 ? 'assignment' : 'assignments' ?></span>
            </div>
            <div class="row g-3">
                <?php foreach ($visible_assignments as $assignment): ?>
                    <?php
                    if ($assignment['is_submitted']) {
                        $status_label = $assignment['marks'] !== null ? 'Graded' : 'Submitted';
                        $status_class = $assignment['marks'] !== null ? 'graded' : 'submitted';
                        $status_icon = 'bi-check-circle-fill';
                    } elseif ($assignment['is_overdue']) {
                        $status_label = 'Past due';
                        $status_class = 'overdue';
                        $status_icon = 'bi-exclamation-circle-fill';
                    } elseif ($assignment['is_due_soon']) {
                        $status_label = 'Due soon';
                        $status_class = 'due-soon';
                        $status_icon = 'bi-clock-fill';
                    } else {
                        $status_label = 'To complete';
                        $status_class = 'upcoming';
                        $status_icon = 'bi-circle';
                    }
                    ?>
                    <div class="col-xl-6">
                        <article class="card assignment-card">
                            <div class="assignment-card-top">
                                <span class="assignment-course-code"><i class="bi bi-book-half"></i> <?= e($assignment['code']) ?></span>
                                <span class="assignment-status <?= e($status_class) ?>"><i class="bi <?= e($status_icon) ?>"></i> <?= e($status_label) ?></span>
                            </div>
                            <h3 class="assignment-title"><?= e($assignment['title']) ?></h3>
                            <p class="assignment-course-name"><?= e($assignment['course_name']) ?></p>
                            <?php if (!empty($assignment['description'])): ?>
                                <p class="assignment-description"><?= e($assignment['description']) ?></p>
                            <?php endif; ?>
                            <div class="assignment-details">
                                <div>
                                    <span class="assignment-detail-label">Due date</span>
                                    <strong><?= $assignment['due_time'] ? e(date('d M Y · g:i A', $assignment['due_time'])) : 'No deadline set' ?></strong>
                                </div>
                                <div>
                                    <span class="assignment-detail-label">Maximum mark</span>
                                    <strong><?= $assignment['max_marks'] !== null ? e(rtrim(rtrim(number_format((float) $assignment['max_marks'], 2), '0'), '.')) . ' marks' : 'Not specified' ?></strong>
                                </div>
                            </div>

                            <?php if ($assignment['is_submitted']): ?>
                                <div class="assignment-submission-note">
                                    <i class="bi bi-paperclip"></i>
                                    Submitted <?= e(date('d M Y, g:i A', strtotime($assignment['submitted_at']))) ?>
                                    <?php if ($assignment['marks'] !== null): ?>
                                        <?php $assignment_grade = (float) $assignment['max_marks'] > 0
                                            ? mark_to_grade((float) $assignment['marks'] / (float) $assignment['max_marks'] * 100)
                                            : null; ?>
                                        <span class="assignment-mark"><?= e($assignment['marks']) ?> / <?= e($assignment['max_marks']) ?> marks<?= !empty($assignment_grade['letter']) ? ' · Grade ' . e($assignment_grade['letter']) : '' ?></span>
                                    <?php endif; ?>
                                </div>
                            <?php endif; ?>

                            <?php if (!empty($assignment['file_path'])): ?>
                                <div class="assignment-submission-note">
                                    <i class="bi bi-paperclip"></i> Assignment file:
                                    <a href="<?= e(BASE_URL . '/assessment_download.php?kind=assignment&id=' . (int) $assignment['id']) ?>"><?= e($assignment['file_name'] ?: 'Download instructions') ?></a>
                                </div>
                            <?php endif; ?>
                            <div class="assignment-card-actions">
                                <button class="btn btn-maroon" type="button" data-bs-toggle="modal" data-bs-target="#submission<?= (int) $assignment['id'] ?>">
                                    <i class="bi <?= $assignment['is_submitted'] ? 'bi-arrow-repeat' : 'bi-cloud-arrow-up' ?> me-1"></i>
                                    <?= $assignment['is_submitted'] ? 'Replace submission' : 'Submit assignment' ?>
                                </button>
                                <?php if ($assignment['is_overdue']): ?>
                                    <span class="assignment-overdue-hint">Contact your lecturer if you need help.</span>
                                <?php endif; ?>
                            </div>
                        </article>
                    </div>

                    <div class="modal fade" id="submission<?= (int) $assignment['id'] ?>" tabindex="-1" aria-labelledby="submissionTitle<?= (int) $assignment['id'] ?>" aria-hidden="true">
                            <div class="modal-dialog modal-dialog-centered">
                                <div class="modal-content assignment-modal">
                                    <div class="modal-header">
                                        <div>
                                            <span class="assignment-course-code"><i class="bi bi-book-half"></i> <?= e($assignment['code']) ?></span>
                                            <h2 class="modal-title h5 mt-2" id="submissionTitle<?= (int) $assignment['id'] ?>">Submit assignment</h2>
                                        </div>
                                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                                    </div>
                                    <form method="post" enctype="multipart/form-data">
                                        <div class="modal-body">
                                            <?= csrf_field() ?>
                                            <input type="hidden" name="assignment_id" value="<?= (int) $assignment['id'] ?>">
                                            <p class="fw-semibold mb-1"><?= e($assignment['title']) ?></p>
                                            <p class="text-muted small mb-3"><?= e($assignment['course_name']) ?></p>
                                            <?php if ($assignment['is_submitted']): ?>
                                                <div class="alert alert-info py-2 small">Uploading a new file will replace your current submission.</div>
                                            <?php endif; ?>
                                            <label class="form-label" for="submissionFile<?= (int) $assignment['id'] ?>">Choose your file</label>
                                            <input class="form-control" id="submissionFile<?= (int) $assignment['id'] ?>" type="file" name="submission" accept=".pdf,.doc,.docx,.zip" required>
                                            <div class="form-text">Accepted formats: PDF, DOC, DOCX or ZIP. Maximum file size: 5 MB.</div>
                                        </div>
                                        <div class="modal-footer">
                                            <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                                            <button class="btn btn-maroon" type="submit"><i class="bi bi-cloud-arrow-up me-1"></i> Upload submission</button>
                                        </div>
                                    </form>
                                </div>
                            </div>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>
</main>
<?php include __DIR__ . '/../includes/footer.php'; ?>
