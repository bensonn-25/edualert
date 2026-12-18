<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/quizzes.php';
require_once __DIR__ . '/../includes/enrolment.php';
require_role('student');

$student = current_student();
if (!$student) {
    redirect('/student/dashboard.php');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_check()) {
        flash('danger', 'Your session expired. Please try again.');
        redirect('/student/enrolment.php');
    }

    try {
        $reference = submit_course_enrolment(
            (int) $student['id'],
            (int) current_user()['id'],
            $_POST['offering_ids'] ?? [],
            (string) ($_POST['idempotency_key'] ?? '')
        );
        unset($_SESSION['enrolment_request_key']);
        redirect('/student/enrolment_confirmation.php?ref=' . rawurlencode($reference));
    } catch (Throwable $error) {
        error_log($error->getMessage());
        flash('danger', $error instanceof EnrolmentValidationException
            ? $error->getMessage()
            : 'We could not submit your enrolment. Please try again.');
        redirect('/student/enrolment.php');
    }
}

$period = active_enrolment_period($student);
$current_semester = $period
    ? ['id' => $period['semester_id'], 'academic_year' => $period['academic_year'], 'name' => $period['semester_name']]
    : db_one('SELECT id, academic_year, name FROM semesters WHERE is_current = 1 LIMIT 1');
$offerings = $period && $student['curriculum_id']
    ? available_enrolment_offerings($student, $period)
    : [];
$existing = $current_semester
    ? current_semester_enrolments((int) $student['id'], (int) $current_semester['id'])
    : [];
$existing_course_ids = array_map(static fn($row) => (int) $row['course_id'], $existing);
$preselected_credit_total = array_sum(array_map(static fn($row) => (float) $row['credit_units'], $existing));
foreach ($offerings as $offering) {
    if ($offering['category'] === 'compulsory'
        && !in_array((int) $offering['course_id'], $existing_course_ids, true)) {
        $preselected_credit_total += (float) $offering['credit_units'];
    }
}
$history = $current_semester
    ? db_all(
        'SELECT submission_reference, submission_status, validation_message, total_credit_units, submitted_at
         FROM enrolment_submissions
         WHERE student_id = ? AND semester_id = ? ORDER BY submitted_at DESC LIMIT 10',
        [$student['id'], $current_semester['id']]
    )
    : [];
$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);
if (empty($_SESSION['enrolment_request_key'])) {
    $_SESSION['enrolment_request_key'] = bin2hex(random_bytes(32));
}
$page_title = 'Course Enrolment';
include __DIR__ . '/../includes/header.php';
include __DIR__ . '/../includes/sidebar.php';
?>
<main class="main-shell">
    <header class="topbar">
        <div class="d-flex align-items-center gap-2"><button class="btn d-lg-none" onclick="toggleSidebar()"><i class="bi bi-list"></i></button><strong><?= e($page_title) ?></strong></div>
        <div class="user-chip"><div class="initials"><?= e($initials) ?></div><strong><?= e($full_name) ?></strong></div>
    </header>
    <div class="page-content">
        <?php if ($flash): ?><div class="alert alert-<?= e($flash['type']) ?>"><?= e($flash['message']) ?></div><?php endif; ?>
        <div class="d-flex justify-content-between align-items-start mb-4">
            <div><h1 class="h4 mb-1">Course Enrolment</h1><p class="text-muted mb-0">Review eligible offerings, choose your courses and submit for automatic validation.</p></div>
            <?php if ($period): ?><span class="badge text-bg-success">REGISTRATION OPEN</span><?php endif; ?>
        </div>

        <?php if ($current_semester): ?>
            <div class="card p-3 mb-4 d-flex flex-row justify-content-between align-items-center">
                <div><small class="text-muted">ACADEMIC PERIOD</small><div class="fw-semibold"><?= e($current_semester['academic_year'] . ' · ' . $current_semester['name']) ?></div></div>
                <?php if ($period): ?><div class="text-end"><small class="text-muted">Closes (EAT)</small><div class="fw-semibold"><?= e(quiz_format_local_datetime($period['closes_at'], 'd F Y, g:i A')) ?></div></div><?php endif; ?>
            </div>
        <?php endif; ?>

        <?php if (!$student['curriculum_id']): ?>
            <div class="card p-4"><div class="empty-state"><i class="bi bi-journal-x"></i><h2 class="h5 mt-3">Curriculum not assigned</h2><p class="mb-0">Contact the Academic Registrar to have your programme curriculum assigned.</p></div></div>
        <?php elseif (!$period): ?>
            <div class="card p-4"><div class="empty-state"><i class="bi bi-calendar-x"></i><h2 class="h5 mt-3">Enrolment is not open</h2><p class="mb-0">There is no active enrolment window for your programme and current semester.</p></div></div>
        <?php else: ?>
            <form method="post" id="enrolment-form">
                <?= csrf_field() ?>
                <input type="hidden" name="idempotency_key" value="<?= e($_SESSION['enrolment_request_key']) ?>">
                <div class="card p-4 mb-4">
                    <div class="d-flex justify-content-between align-items-center mb-3">
                        <div><h2 class="h5 mb-1"><?= e($student['current_year']) ?><?= (int)$student['current_year'] === 1 ? 'st' : ((int)$student['current_year'] === 2 ? 'nd' : ((int)$student['current_year'] === 3 ? 'rd' : 'th')) ?> Year courses</h2><small class="text-muted">Compulsory courses are included automatically. Select your electives.</small></div>
                        <span class="badge text-bg-light"><?= count($offerings) ?> offerings</span>
                    </div>
                    <?php if (!$offerings): ?>
                        <div class="empty-state py-4"><i class="bi bi-journal-x"></i><p class="mt-2 mb-0">No course offerings are configured for your curriculum and study level.</p></div>
                    <?php else: ?>
                        <div class="table-responsive">
                            <table class="table align-middle">
                                <thead><tr><th>Course</th><th>Credit units</th><th>Category</th><th>Availability</th><th class="text-end">Select</th></tr></thead>
                                <tbody>
                                <?php foreach ($offerings as $offering): ?>
                                    <?php
                                    $already_enrolled = in_array((int) $offering['course_id'], $existing_course_ids, true);
                                    $available_places = $offering['max_capacity'] === null
                                        ? null
                                        : max(0, (int) $offering['max_capacity'] - (int) $offering['enrolled_count']);
                                    $required = $offering['category'] === 'compulsory' && !$already_enrolled;
                                    $disabled = $already_enrolled || $available_places === 0;
                                    ?>
                                    <tr>
                                        <td><strong><?= e($offering['code']) ?></strong><div class="small text-muted"><?= e($offering['name']) ?></div></td>
                                        <td><?= e($offering['credit_units']) ?></td>
                                        <td><span class="badge <?= $offering['category'] === 'compulsory' ? 'text-bg-primary' : 'text-bg-light' ?>"><?= e(ucfirst($offering['category'])) ?></span></td>
                                        <td>
                                            <?php if ($already_enrolled): ?><span class="text-success"><i class="bi bi-check-circle"></i> Enrolled</span>
                                            <?php elseif ($available_places === 0): ?><span class="text-danger">Full</span>
                                            <?php elseif ($available_places !== null): ?><?= $available_places ?> place(s) remaining
                                            <?php else: ?>Open<?php endif; ?>
                                        </td>
                                        <td class="text-end">
                                            <?php if ($required): ?>
                                                <input type="hidden" name="offering_ids[]" value="<?= (int) $offering['offering_id'] ?>" class="js-required-credit" data-credits="<?= e($offering['credit_units']) ?>">
                                                <input class="form-check-input" type="checkbox" checked disabled aria-label="Required course selected">
                                            <?php else: ?>
                                                <input class="form-check-input js-offering-choice" type="checkbox" name="offering_ids[]" value="<?= (int) $offering['offering_id'] ?>"
                                                       data-credits="<?= e($offering['credit_units']) ?>" <?= $disabled ? 'disabled' : '' ?>
                                                       aria-label="Select <?= e($offering['code']) ?>">
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </div>

                <div class="row g-3 align-items-stretch mb-4">
                    <div class="col-md-4"><div class="card p-3 h-100"><small class="text-muted">ALREADY ENROLLED</small><strong class="h4 mb-0"><?= count($existing) ?> course(s)</strong></div></div>
                    <div class="col-md-4"><div class="card p-3 h-100"><small class="text-muted">CREDIT-UNIT RANGE</small><strong class="h4 mb-0"><?= e($period['minimum_credit_units']) ?>–<?= e($period['maximum_credit_units']) ?></strong></div></div>
                    <div class="col-md-4"><div class="card p-3 h-100"><small class="text-muted">SELECTED TOTAL</small><strong class="h4 mb-0"><span id="selected-credits"><?= e($preselected_credit_total) ?></span> units</strong></div></div>
                </div>
                <div class="d-flex justify-content-between align-items-center mb-5">
                    <small class="text-muted">All selections are validated together. If any rule fails, no new course is confirmed.</small>
                    <button class="btn btn-maroon" type="submit" <?= !$offerings ? 'disabled' : '' ?>><i class="bi bi-send-check me-1"></i> Submit Enrolment</button>
                </div>
            </form>
        <?php endif; ?>

        <?php if ($existing): ?>
            <section class="card p-4 mb-4">
                <h2 class="h5">Confirmed courses this semester</h2>
                <div class="table-responsive"><table class="table"><thead><tr><th>Course</th><th>Credits</th><th>Type</th></tr></thead><tbody>
                    <?php foreach ($existing as $course): ?><tr><td><?= e($course['code'] . ' - ' . $course['name']) ?></td><td><?= e($course['credit_units']) ?></td><td><?= $course['is_retake'] ? 'Repeat' : 'Regular' ?></td></tr><?php endforeach; ?>
                </tbody></table></div>
            </section>
        <?php endif; ?>

        <?php if ($history): ?>
            <section class="card p-4">
                <h2 class="h5">Enrolment submissions</h2>
                <div class="table-responsive"><table class="table"><thead><tr><th>Reference</th><th>Submitted</th><th>Credits</th><th>Status</th><th></th></tr></thead><tbody>
                    <?php foreach ($history as $submission): ?><tr><td><?= e($submission['submission_reference']) ?></td><td><?= e(date('d M Y H:i', strtotime($submission['submitted_at']))) ?></td><td><?= e($submission['total_credit_units']) ?></td><td><span class="badge <?= $submission['submission_status'] === 'confirmed' ? 'text-bg-success' : 'text-bg-danger' ?>"><?= e(ucfirst($submission['submission_status'])) ?></span></td><td><a href="enrolment_confirmation.php?ref=<?= rawurlencode($submission['submission_reference']) ?>">View details</a></td></tr><?php endforeach; ?>
                </tbody></table></div>
            </section>
        <?php endif; ?>
    </div>
</main>
<script>
document.querySelectorAll('.js-offering-choice').forEach(function (choice) {
    choice.addEventListener('change', function () {
        var total = <?= json_encode((float) $preselected_credit_total) ?>;
        document.querySelectorAll('.js-offering-choice:checked').forEach(function (selected) {
            total += Number(selected.dataset.credits || 0);
        });
        document.getElementById('selected-credits').textContent = total.toFixed(1).replace(/\.0$/, '');
    });
});
</script>
<?php include __DIR__ . '/../includes/footer.php'; ?>
