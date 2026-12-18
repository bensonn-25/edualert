<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/auth.php';
require_role('admin');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_check()) {
        flash('danger', 'Invalid CSRF token.');
    } else {
        $action = $_POST['action'] ?? '';
        try {
            if ($action === 'create') {
                db_run(
                    'INSERT INTO curricula (programme_id, name, version, effective_academic_year)
                     VALUES (?, ?, ?, ?)',
                    [(int) $_POST['programme_id'], trim($_POST['name']), trim($_POST['version']), trim($_POST['effective_academic_year'])]
                );
                audit_log(current_user()['id'], 'curriculum_created', 'Created curriculum ' . $_POST['version']);
                flash('success', 'Curriculum created.');
            } elseif ($action === 'add_course') {
                db_run(
                    'INSERT INTO curriculum_courses (curriculum_id, course_id, study_year, semester_number, category)
                     VALUES (?, ?, ?, ?, ?)',
                    [(int) $_POST['curriculum_id'], (int) $_POST['course_id'], (int) $_POST['study_year'], (int) $_POST['semester_number'], $_POST['category']]
                );
                audit_log(current_user()['id'], 'curriculum_course_added', 'Added course ' . $_POST['course_id']);
                flash('success', 'Course added to curriculum.');
            } elseif ($action === 'assign_student') {
                $curriculum = db_one('SELECT id FROM curricula WHERE id = ? AND programme_id = ? AND is_active = 1',
                    [(int) $_POST['curriculum_id'], (int) $_POST['programme_id']]);
                if (!$curriculum) {
                    throw new DomainException('Select an active curriculum for the student programme.');
                }
                $student = db_one('SELECT id FROM students WHERE id = ? AND programme_id = ?',
                    [(int) $_POST['student_id'], (int) $_POST['programme_id']]);
                if (!$student) {
                    throw new DomainException('The selected curriculum does not match the student programme.');
                }
                db_run('UPDATE students SET curriculum_id = ? WHERE id = ?',
                    [$curriculum['id'], $student['id']]);
                audit_log(current_user()['id'], 'student_curriculum_assigned', 'Assigned curriculum to student ' . $_POST['student_id']);
                flash('success', 'Student curriculum assigned.');
            } elseif ($action === 'add_prerequisite') {
                if ((int) $_POST['course_id'] === (int) $_POST['prerequisite_course_id']) {
                    throw new DomainException('A course cannot be its own prerequisite.');
                }
                db_run('INSERT INTO course_prerequisites (course_id, prerequisite_course_id) VALUES (?, ?)',
                    [(int) $_POST['course_id'], (int) $_POST['prerequisite_course_id']]);
                audit_log(current_user()['id'], 'course_prerequisite_added', 'Updated course prerequisites');
                flash('success', 'Prerequisite rule added.');
            }
        } catch (Throwable $error) {
            error_log($error->getMessage());
            flash('danger', $error instanceof DomainException ? $error->getMessage() : 'The change could not be saved.');
        }
    }
    redirect('/admin/curricula.php');
}

$programmes = db_all('SELECT id, code, name FROM programmes WHERE status = "active" ORDER BY name');
$courses = db_all('SELECT id, code, name FROM courses ORDER BY code');
$curricula = db_all(
    'SELECT cu.*, p.code AS programme_code, p.name AS programme_name,
            COUNT(cc.id) AS course_count
     FROM curricula cu
     JOIN programmes p ON p.id = cu.programme_id
     LEFT JOIN curriculum_courses cc ON cc.curriculum_id = cu.id
     GROUP BY cu.id, p.code, p.name
     ORDER BY p.name, cu.version DESC'
);
$students = db_all(
    'SELECT s.id, s.registration_number, u.first_name, u.last_name, p.id AS programme_id, p.code AS programme_code
     FROM students s JOIN users u ON u.id = s.user_id JOIN programmes p ON p.id = s.programme_id
     ORDER BY p.code, u.last_name, u.first_name'
);
$entries = db_all(
    'SELECT cc.*, cu.name AS curriculum_name, c.code, c.name AS course_name
     FROM curriculum_courses cc
     JOIN curricula cu ON cu.id = cc.curriculum_id
     JOIN courses c ON c.id = cc.course_id
     ORDER BY cu.name, cc.study_year, cc.semester_number, c.code'
);
$prerequisites = db_all(
    'SELECT c.code AS course_code, pre.code AS prerequisite_code
     FROM course_prerequisites cp
     JOIN courses c ON c.id = cp.course_id
     JOIN courses pre ON pre.id = cp.prerequisite_course_id
     ORDER BY c.code, pre.code'
);
$page_title = 'Curriculum & Rules';
include __DIR__ . '/../includes/header.php';
include __DIR__ . '/../includes/sidebar.php';
?>
<main class="main-shell">
    <header class="topbar"><div class="d-flex align-items-center gap-2"><button class="btn d-lg-none" onclick="toggleSidebar()"><i class="bi bi-list"></i></button><strong><?= e($page_title) ?></strong></div><div class="user-chip"><div class="initials"><?= e($initials) ?></div><strong><?= e($full_name) ?></strong></div></header>
    <div class="page-content">
        <?php if (!empty($_SESSION['flash'])): $flash = $_SESSION['flash']; unset($_SESSION['flash']); ?>
            <div class="alert alert-<?= e($flash['type']) ?>"><?= e($flash['message']) ?></div>
        <?php endif; ?>
        <div class="row g-3">
            <div class="col-lg-6">
                <section class="card p-4 h-100">
                    <h2 class="h5">Create curriculum version</h2>
                    <form method="post" class="row g-3"><?= csrf_field() ?><input type="hidden" name="action" value="create">
                        <div class="col-12"><label class="form-label">Programme</label><select class="form-select" name="programme_id" required><?php foreach ($programmes as $row): ?><option value="<?= (int) $row['id'] ?>"><?= e($row['code'] . ' - ' . $row['name']) ?></option><?php endforeach; ?></select></div>
                        <div class="col-md-6"><label class="form-label">Curriculum name</label><input class="form-control" name="name" required></div>
                        <div class="col-md-3"><label class="form-label">Version</label><input class="form-control" name="version" placeholder="2024" required></div>
                        <div class="col-md-3"><label class="form-label">Effective year</label><input class="form-control" name="effective_academic_year" placeholder="2024/2025" required></div>
                        <div class="col-12"><button class="btn btn-maroon">Create Curriculum</button></div>
                    </form>
                </section>
            </div>
            <div class="col-lg-6">
                <section class="card p-4 h-100">
                    <h2 class="h5">Assign curriculum to student</h2>
                    <form method="post" class="row g-3"><?= csrf_field() ?><input type="hidden" name="action" value="assign_student">
                        <div class="col-12"><label class="form-label">Student</label><select class="form-select" id="curriculum-student" name="student_id" required><?php foreach ($students as $row): ?><option value="<?= (int) $row['id'] ?>" data-programme="<?= (int) $row['programme_id'] ?>"><?= e($row['registration_number'] . ' - ' . $row['first_name'] . ' ' . $row['last_name']) ?></option><?php endforeach; ?></select></div>
                        <input type="hidden" name="programme_id" id="student-programme-id" value="<?= (int) ($students[0]['programme_id'] ?? 0) ?>">
                        <div class="col-12"><label class="form-label">Curriculum for this student</label><select class="form-select" id="student-curriculum" name="curriculum_id" required><?php foreach ($curricula as $row): ?><option value="<?= (int) $row['id'] ?>" data-programme="<?= (int) $row['programme_id'] ?>"><?= e($row['programme_code'] . ' · ' . $row['version']) ?></option><?php endforeach; ?></select></div>
                        <div class="col-12"><button class="btn btn-maroon">Assign</button></div>
                    </form>
                </section>
            </div>
            <div class="col-lg-6">
                <section class="card p-4 h-100">
                    <h2 class="h5">Add course to curriculum</h2>
                    <form method="post" class="row g-3"><?= csrf_field() ?><input type="hidden" name="action" value="add_course">
                        <div class="col-12"><label class="form-label">Curriculum</label><select class="form-select" name="curriculum_id" required><?php foreach ($curricula as $row): ?><option value="<?= (int) $row['id'] ?>"><?= e($row['programme_code'] . ' · ' . $row['version']) ?></option><?php endforeach; ?></select></div>
                        <div class="col-12"><label class="form-label">Course</label><select class="form-select" name="course_id" required><?php foreach ($courses as $row): ?><option value="<?= (int) $row['id'] ?>"><?= e($row['code'] . ' - ' . $row['name']) ?></option><?php endforeach; ?></select></div>
                        <div class="col-4"><label class="form-label">Study year</label><input class="form-control" type="number" min="1" name="study_year" required></div>
                        <div class="col-4"><label class="form-label">Semester</label><input class="form-control" type="number" min="1" name="semester_number" required></div>
                        <div class="col-4"><label class="form-label">Category</label><select class="form-select" name="category"><option value="compulsory">Compulsory</option><option value="elective">Elective</option></select></div>
                        <div class="col-12"><button class="btn btn-maroon">Add Course</button></div>
                    </form>
                </section>
            </div>
            <div class="col-lg-6">
                <section class="card p-4 h-100">
                    <h2 class="h5">Add prerequisite</h2>
                    <form method="post" class="row g-3"><?= csrf_field() ?><input type="hidden" name="action" value="add_prerequisite">
                        <div class="col-12"><label class="form-label">Course requiring prerequisite</label><select class="form-select" name="course_id" required><?php foreach ($courses as $row): ?><option value="<?= (int) $row['id'] ?>"><?= e($row['code'] . ' - ' . $row['name']) ?></option><?php endforeach; ?></select></div>
                        <div class="col-12"><label class="form-label">Required course</label><select class="form-select" name="prerequisite_course_id" required><?php foreach ($courses as $row): ?><option value="<?= (int) $row['id'] ?>"><?= e($row['code'] . ' - ' . $row['name']) ?></option><?php endforeach; ?></select></div>
                        <div class="col-12"><button class="btn btn-maroon">Add Prerequisite</button></div>
                    </form>
                </section>
            </div>
        </div>

        <section class="card p-4 mt-4">
            <h2 class="h5">Curriculum versions</h2>
            <div class="table-responsive"><table class="table"><thead><tr><th>Programme</th><th>Curriculum</th><th>Version</th><th>Effective year</th><th>Courses</th></tr></thead><tbody>
                <?php foreach ($curricula as $row): ?><tr><td><?= e($row['programme_code']) ?></td><td><?= e($row['name']) ?></td><td><?= e($row['version']) ?></td><td><?= e($row['effective_academic_year']) ?></td><td><?= (int) $row['course_count'] ?></td></tr><?php endforeach; ?>
            </tbody></table></div>
        </section>
        <section class="card p-4 mt-3">
            <h2 class="h5">Curriculum courses</h2>
            <div class="table-responsive"><table class="table"><thead><tr><th>Curriculum</th><th>Year</th><th>Semester</th><th>Course</th><th>Category</th></tr></thead><tbody>
                <?php foreach ($entries as $row): ?><tr><td><?= e($row['curriculum_name']) ?></td><td><?= (int) $row['study_year'] ?></td><td><?= (int) $row['semester_number'] ?></td><td><?= e($row['code'] . ' - ' . $row['course_name']) ?></td><td><?= e(ucfirst($row['category'])) ?></td></tr><?php endforeach; ?>
            </tbody></table></div>
        </section>
        <section class="card p-4 mt-3">
            <h2 class="h5">Prerequisites</h2>
            <?php foreach ($prerequisites as $row): ?><span class="badge text-bg-light me-2 mb-2"><?= e($row['course_code'] . ' requires ' . $row['prerequisite_code']) ?></span><?php endforeach; ?>
        </section>
    </div>
</main>
<script>
var studentSelect = document.getElementById('curriculum-student');
var curriculumSelect = document.getElementById('student-curriculum');
var programmeInput = document.getElementById('student-programme-id');
if (studentSelect && curriculumSelect && programmeInput) {
    function syncStudentCurriculum() {
        var programmeId = studentSelect.options[studentSelect.selectedIndex]?.dataset.programme || '';
        programmeInput.value = programmeId;
        var firstAvailable = null;
        Array.from(curriculumSelect.options).forEach(function (option) {
            option.hidden = option.dataset.programme !== programmeId;
            option.disabled = option.hidden;
            if (!option.hidden && firstAvailable === null) firstAvailable = option;
        });
        if (firstAvailable) curriculumSelect.value = firstAvailable.value;
        curriculumSelect.disabled = firstAvailable === null;
    }
    studentSelect.addEventListener('change', syncStudentCurriculum);
    syncStudentCurriculum();
}
</script>
<?php include __DIR__ . '/../includes/footer.php'; ?>
