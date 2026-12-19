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
            is_array($_POST['offering_ids'] ?? null) ? $_POST['offering_ids'] : [],
            (string) ($_POST['idempotency_key'] ?? ''),
            is_array($_POST['offering_priorities'] ?? null) ? $_POST['offering_priorities'] : []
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

$programme = db_one('SELECT code,name FROM programmes WHERE id=?', [(int) $student['programme_id']]);
$period = active_enrolment_period($student);
$current_semester = $period
    ? ['id' => $period['semester_id'], 'academic_year' => $period['academic_year'], 'name' => $period['semester_name']]
    : db_one('SELECT id, academic_year, name FROM semesters WHERE is_current = 1 LIMIT 1');
$offerings = $period && $student['curriculum_id']
    ? available_enrolment_offerings($student, $period)
    : [];
$offerings_by_course = [];
foreach ($offerings as $offering) {
    $course_id = (int) $offering['course_id'];
    $has_space = $offering['max_capacity'] === null
        || (int) $offering['enrolled_count'] < (int) $offering['max_capacity'];
    $current = $offerings_by_course[$course_id] ?? null;
    $current_has_space = $current && ($current['max_capacity'] === null
        || (int) $current['enrolled_count'] < (int) $current['max_capacity']);
    if (!$current || ($has_space && !$current_has_space)) {
        $offerings_by_course[$course_id] = $offering;
    }
}
$offerings = array_values($offerings_by_course);
$elective_offering_count = count(array_filter(
    $offerings,
    static fn($offering) => $offering['category'] === 'elective'
));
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
            <div><h1 class="h4 mb-1">Course Enrolment</h1><p class="text-muted mb-0">Only units mapped to your programme, curriculum year and semester, and the admin-selected current period are shown. Rank electives by preference.</p></div>
            <?php if ($period): ?><span class="badge text-bg-success">REGISTRATION OPEN</span><?php endif; ?>
        </div>

        <?php if ($current_semester): ?>
            <div class="card p-3 mb-4">
                <div class="row g-3 align-items-center">
                    <div class="col-md-4"><small class="text-muted">PROGRAMME</small><div class="fw-semibold"><?= e(($programme['code'] ?? '') . ' · ' . ($programme['name'] ?? '')) ?></div></div>
                    <div class="col-md-4"><small class="text-muted">CURRENT ACADEMIC PERIOD</small><div class="fw-semibold"><?= e($current_semester['academic_year'] . ' · ' . $current_semester['name']) ?></div></div>
                    <?php if ($period): ?><div class="col-md-4 text-md-end"><small class="text-muted">ENROLMENT CLOSES (EAT)</small><div class="fw-semibold"><?= e(quiz_format_local_datetime($period['closes_at'], 'd F Y, g:i A')) ?></div></div><?php endif; ?>
                </div>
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
                        <div><h2 class="h5 mb-1"><?= e($student['current_year']) ?><?= (int)$student['current_year'] === 1 ? 'st' : ((int)$student['current_year'] === 2 ? 'nd' : ((int)$student['current_year'] === 3 ? 'rd' : 'th')) ?> Year courses</h2><small class="text-muted d-block mb-1">Curriculum semester <?= e($student['current_semester']) ?> · <?= e($current_semester['academic_year'].' '.$current_semester['name']) ?></small><small class="text-muted">Compulsory units are included automatically. Rank electives from 1 (first choice) onward; eligible choices are allocated in that order.</small></div>
                        <span class="badge text-bg-light"><?= count($offerings) ?> course unit(s)</span>
                    </div>
                    <?php if (!$offerings): ?>
                        <div class="empty-state py-4"><i class="bi bi-journal-x"></i><p class="mt-2 mb-0">No course units are configured for your programme and curriculum semester in the current academic period. Contact the Academic Registrar if this looks incorrect.</p></div>
                    <?php else: ?>
                        <div class="table-responsive">
                            <table class="table align-middle">
                                <thead><tr><th>Course unit</th><th>Credit units</th><th>Category</th><th>Availability</th><th>Priority</th><th class="text-end">Select</th></tr></thead>
                                <tbody>
                                <?php foreach ($offerings as $offering): ?>
                                    <?php
                                    $already_enrolled = in_array((int) $offering['course_id'], $existing_course_ids, true);
                                    $available_places = $offering['max_capacity'] === null
                                        ? null
                                        : max(0, (int) $offering['max_capacity'] - (int) $offering['enrolled_count']);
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
                                        <td>
                                            <?php if ($offering['category'] === 'compulsory'): ?>
                                                <span class="text-muted"><?= $already_enrolled ? '—' : 'Automatic' ?></span>
                                            <?php else: ?>
                                                <select class="form-select form-select-sm js-offering-priority" name="offering_priorities[<?= (int) $offering['offering_id'] ?>]" aria-label="Priority for <?= e($offering['code']) ?>" <?= $disabled ? 'disabled' : '' ?>>
                                                    <option value="">Set priority</option>
                                                    <?php for ($rank = 1; $rank <= $elective_offering_count; $rank++): ?>
                                                        <option value="<?= $rank ?>"><?= $rank === 1 ? '1 · First choice' : (string) $rank ?></option>
                                                    <?php endfor; ?>
                                                </select>
                                            <?php endif; ?>
                                        </td>
                                        <td class="text-end">
                                            <?php if ($offering['category'] === 'compulsory'): ?>
                                                <span class="badge text-bg-primary"><?= $already_enrolled ? 'Enrolled' : 'Required' ?></span>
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
                    <div class="col-md-4"><div class="card p-3 h-100"><small class="text-muted">PREFERRED TOTAL</small><strong class="h4 mb-0"><span id="selected-credits"><?= e($preselected_credit_total) ?></span> units</strong></div></div>
                </div>
                <div class="d-flex justify-content-between align-items-center mb-5">
                    <small class="text-muted">Eligible electives are considered in priority order. Full courses and choices beyond your credit limit are skipped. The minimum credit requirement still applies.</small>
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
var offeringChoices = Array.from(document.querySelectorAll('.js-offering-choice'));
function getPriorityField(choice) {
    return choice.closest('tr').querySelector('.js-offering-priority');
}
function normalizePriorities() {
    var selectedChoices = offeringChoices.filter(function (choice) {
        return choice.checked;
    });
    var used = {};
    selectedChoices.forEach(function (choice) {
        var field = getPriorityField(choice);
        if (!field.value || used[field.value]) {
            field.value = '';
        } else {
            used[field.value] = true;
        }
    });
    selectedChoices.forEach(function (choice) {
        var field = getPriorityField(choice);
        if (!field.value) {
            for (var rank = 1; rank <= selectedChoices.length; rank++) {
                if (!used[String(rank)]) {
                    field.value = String(rank);
                    used[String(rank)] = true;
                    break;
                }
            }
        }
    });
    selectedChoices.sort(function (left, right) {
        return Number(getPriorityField(left).value) - Number(getPriorityField(right).value);
    });
    selectedChoices.forEach(function (choice, index) {
        var field = getPriorityField(choice);
        field.value = String(index + 1);
        field.dataset.previousRank = field.value;
    });
}
function updatePreferredCredits() {
    var total = <?= json_encode((float) $preselected_credit_total) ?>;
    offeringChoices.filter(function (choice) {
        return choice.checked;
    }).forEach(function (choice) {
        total += Number(choice.dataset.credits || 0);
    });
    document.getElementById('selected-credits').textContent = total.toFixed(1).replace(/\.0$/, '');
}
offeringChoices.forEach(function (choice) {
    var field = getPriorityField(choice);
    field.disabled = choice.disabled || !choice.checked;
    field.required = choice.checked;
    choice.addEventListener('change', function () {
        field.disabled = choice.disabled || !choice.checked;
        field.required = choice.checked;
        if (!choice.checked) {
            field.value = '';
            field.dataset.previousRank = '';
        }
        normalizePriorities();
        updatePreferredCredits();
    });
    field.addEventListener('change', function () {
        var previousRank = field.dataset.previousRank;
        offeringChoices.forEach(function (otherChoice) {
            if (otherChoice !== choice && otherChoice.checked) {
                var otherField = getPriorityField(otherChoice);
                if (otherField.value === field.value) {
                    otherField.value = previousRank || '';
                }
            }
        });
        normalizePriorities();
    });
});
</script>
<?php include __DIR__ . '/../includes/footer.php'; ?>
