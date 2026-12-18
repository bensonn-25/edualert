<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/auth.php';
require_role('admin');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_check()) {
        flash('danger', 'Invalid CSRF token.');
    } elseif (($_POST['action'] ?? '') === 'create') {
        try {
            $capacity = ($_POST['max_capacity'] ?? '') === '' ? null : filter_var($_POST['max_capacity'], FILTER_VALIDATE_INT);
            $study_year = ($_POST['study_year'] ?? '') === '' ? null : filter_var($_POST['study_year'], FILTER_VALIDATE_INT);
            if (($capacity !== null && ($capacity === false || $capacity < 1))
                || ($study_year !== null && ($study_year === false || $study_year < 1 || $study_year > 10))) {
                throw new DomainException('Capacity must be positive and study year must be between 1 and 10.');
            }
            $programme_ids = array_unique(array_map('intval', $_POST['programme_ids'] ?? []));
            if (!$programme_ids) {
                throw new DomainException('Select at least one eligible programme.');
            }
            $pdo = db();
            $pdo->beginTransaction();
            db_run(
                'INSERT INTO course_offerings (course_id,semester_id,lecturer_id,max_capacity) VALUES (?,?,?,?)',
                [
                    (int) $_POST['course_id'], (int) $_POST['semester_id'], (int) $_POST['lecturer_id'],
                    $capacity,
                ]
            );
            $offering_id = (int) $pdo->lastInsertId();
            foreach ($programme_ids as $programme_id) {
                if ($programme_id > 0) {
                    db_run(
                        'INSERT INTO offering_programmes (offering_id,programme_id,study_year) VALUES (?,?,?)',
                        [$offering_id, $programme_id, $study_year]
                    );
                }
            }
            $pdo->commit();
            audit_log(current_user()['id'], 'offering_created', 'Created course offering');
            flash('success', 'Course offering created.');
        } catch (Throwable $error) {
            if (isset($pdo) && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log($error->getMessage());
            flash('danger', $error instanceof DomainException ? $error->getMessage() : 'Offering already exists or could not be created.');
        }
    } elseif (($_POST['action'] ?? '') === 'configure') {
        $capacity = ($_POST['max_capacity'] ?? '') === '' ? null : filter_var($_POST['max_capacity'], FILTER_VALIDATE_INT);
        $study_year = ($_POST['study_year'] ?? '') === '' ? null : filter_var($_POST['study_year'], FILTER_VALIDATE_INT);
        if (!in_array($_POST['status'] ?? '', ['active', 'inactive'], true)
            || ($capacity !== null && ($capacity === false || $capacity < 1))
            || ($study_year !== null && ($study_year === false || $study_year < 1 || $study_year > 10))) {
            flash('danger', 'Capacity must be positive and study year must be between 1 and 10.');
        } else {
            $pdo = db();
            try {
                $pdo->beginTransaction();
                db_run(
                    'UPDATE course_offerings SET status = ?, max_capacity = ? WHERE id = ?',
                    [$_POST['status'], $capacity, (int) $_POST['offering_id']]
                );
                db_run('DELETE FROM offering_programmes WHERE offering_id = ?', [(int) $_POST['offering_id']]);
                foreach (array_unique(array_map('intval', $_POST['programme_ids'] ?? [])) as $programme_id) {
                    if ($programme_id > 0) {
                        db_run(
                            'INSERT INTO offering_programmes (offering_id,programme_id,study_year) VALUES (?,?,?)',
                            [(int) $_POST['offering_id'], $programme_id, $study_year]
                        );
                    }
                }
                $pdo->commit();
                audit_log(current_user()['id'], 'offering_configured', 'Updated offering eligibility and capacity');
                flash('success', 'Offering configuration saved.');
            } catch (Throwable $error) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log($error->getMessage());
                flash('danger', 'Offering configuration could not be saved.');
            }
        }
    } elseif (($_POST['action'] ?? '') === 'enrol') {
        $offering_id = (int) $_POST['offering_id'];
        $saved = 0;
        foreach (($_POST['student_ids'] ?? []) as $student_id) {
            try {
                db_run('INSERT INTO enrolments (student_id,offering_id) VALUES (?,?)', [(int) $student_id, $offering_id]);
                $saved++;
            } catch (Throwable $error) {
                // ASSUMPTION: duplicate student/offering pairs are ignored.
            }
        }
        audit_log(current_user()['id'], 'students_enrolled', 'Enrolled ' . $saved . ' students');
        flash('success', $saved . ' student(s) enrolled.');
    }
    redirect('/admin/offerings.php');
}

$courses = db_all('SELECT id,code,name FROM courses ORDER BY code');
$programmes = db_all('SELECT id,code,name FROM programmes WHERE status = "active" ORDER BY name');
$semesters = db_all('SELECT id,academic_year,name FROM semesters ORDER BY start_date DESC');
$lecturers = db_all('SELECT id,first_name,last_name FROM users WHERE role="lecturer" AND status="active"');
$students = db_all('SELECT s.id,s.student_number,s.registration_number,u.first_name,u.last_name FROM students s JOIN users u ON u.id=s.user_id ORDER BY u.last_name,u.first_name');
$offerings = db_all('SELECT co.id,c.code,c.name,se.academic_year,se.name AS semester_name,u.first_name,u.last_name,
    co.status,co.max_capacity,COUNT(e.id) AS enrolled_count
    FROM course_offerings co
    JOIN courses c ON c.id=co.course_id
    JOIN semesters se ON se.id=co.semester_id
    JOIN users u ON u.id=co.lecturer_id
    LEFT JOIN enrolments e ON e.offering_id=co.id AND e.status="enrolled"
    GROUP BY co.id,c.code,c.name,se.academic_year,se.name,u.first_name,u.last_name
    ORDER BY co.id DESC');
$offering_programmes = [];
foreach (db_all('SELECT offering_id,programme_id,study_year FROM offering_programmes') as $mapping) {
    $offering_programmes[(int) $mapping['offering_id']][] = $mapping;
}
$page_title = 'Course Offerings';
include __DIR__ . '/../includes/header.php';
include __DIR__ . '/../includes/sidebar.php';
?>
<main class="main-shell">
<header class="topbar"><div class="d-flex align-items-center gap-2"><button class="btn d-lg-none" onclick="toggleSidebar()"><i class="bi bi-list"></i></button><strong><?= e($page_title) ?></strong></div><div class="user-chip"><div class="initials"><?= e($initials) ?></div><strong><?= e($full_name) ?></strong></div></header>
<div class="page-content">
<?php if (!empty($_SESSION['flash'])): $flash=$_SESSION['flash']; unset($_SESSION['flash']); ?><div class="alert alert-<?= e($flash['type']) ?>"><?= e($flash['message']) ?></div><?php endif; ?>
<div class="card p-4 mb-4"><h2 class="h5">Create Offering</h2><form method="post" class="row g-3"><?= csrf_field() ?><input type="hidden" name="action" value="create">
<div class="col-md-4"><label class="form-label">Course</label><select class="form-select" name="course_id" required><?php foreach($courses as $row): ?><option value="<?= (int)$row['id'] ?>"><?= e($row['code'].' - '.$row['name']) ?></option><?php endforeach; ?></select></div>
<div class="col-md-3"><label class="form-label">Semester</label><select class="form-select" name="semester_id" required><?php foreach($semesters as $row): ?><option value="<?= (int)$row['id'] ?>"><?= e($row['academic_year'].' '.$row['name']) ?></option><?php endforeach; ?></select></div>
<div class="col-md-3"><label class="form-label">Lecturer</label><select class="form-select" name="lecturer_id" required><?php foreach($lecturers as $row): ?><option value="<?= (int)$row['id'] ?>"><?= e($row['first_name'].' '.$row['last_name']) ?></option><?php endforeach; ?></select></div>
<div class="col-md-2"><label class="form-label">Capacity (optional)</label><input class="form-control" type="number" min="1" name="max_capacity"></div>
<div class="col-md-6"><label class="form-label">Eligible programmes</label><select class="form-select" name="programme_ids[]" multiple required><?php foreach($programmes as $row): ?><option value="<?= (int)$row['id'] ?>"><?= e($row['code'].' - '.$row['name']) ?></option><?php endforeach; ?></select></div>
<div class="col-md-3"><label class="form-label">Study year (optional)</label><input class="form-control" type="number" min="1" max="10" name="study_year" placeholder="All years"></div>
<div class="col-md-3 d-flex align-items-end"><button class="btn btn-maroon w-100">Create</button></div></form></div>
<div class="card p-4"><h2 class="h5">Offerings</h2><div class="table-responsive"><table class="table align-middle"><thead><tr><th>Course</th><th>Semester</th><th>Lecturer</th><th>Enrolled / Capacity</th><th>Manage</th><th>Enrol Students</th></tr></thead><tbody>
<?php foreach($offerings as $row): ?><tr><td><?= e($row['code'].' - '.$row['name']) ?></td><td><?= e($row['academic_year'].' '.$row['semester_name']) ?></td><td><?= e($row['first_name'].' '.$row['last_name']) ?></td><td><?= (int)$row['enrolled_count'] ?> / <?= $row['max_capacity'] === null ? '—' : (int)$row['max_capacity'] ?></td><td><button class="btn btn-sm btn-outline-secondary" type="button" data-bs-toggle="collapse" data-bs-target="#configure<?= (int)$row['id'] ?>">Configure</button></td><td><button class="btn btn-sm btn-outline-primary" type="button" data-bs-toggle="collapse" data-bs-target="#enrol<?= (int)$row['id'] ?>">Select</button></td></tr>
<tr><td colspan="6" class="border-0 p-0"><div class="collapse" id="configure<?= (int)$row['id'] ?>"><form method="post" class="card card-body m-2 row g-3"><?= csrf_field() ?><input type="hidden" name="action" value="configure"><input type="hidden" name="offering_id" value="<?= (int)$row['id'] ?>"><div class="col-md-3"><label class="form-label">Status</label><select class="form-select" name="status"><option value="active" <?= $row['status'] === 'active' ? 'selected' : '' ?>>Active</option><option value="inactive" <?= $row['status'] === 'inactive' ? 'selected' : '' ?>>Inactive</option></select></div><div class="col-md-3"><label class="form-label">Capacity</label><input class="form-control" type="number" min="1" name="max_capacity" value="<?= e($row['max_capacity'] ?? '') ?>"></div><div class="col-md-6"><label class="form-label">Eligible programmes</label><select class="form-select" name="programme_ids[]" multiple><?php foreach($programmes as $programme): $selected = false; foreach(($offering_programmes[(int)$row['id']] ?? []) as $mapping) { if ((int)$mapping['programme_id'] === (int)$programme['id']) { $selected = true; break; } } ?><option value="<?= (int)$programme['id'] ?>" <?= $selected ? 'selected' : '' ?>><?= e($programme['code'].' - '.$programme['name']) ?></option><?php endforeach; ?></select></div><div class="col-md-3"><label class="form-label">Study year (optional)</label><input class="form-control" type="number" min="1" max="10" name="study_year" placeholder="All years"></div><div class="col-12"><small class="text-muted">Use Ctrl/Cmd to select multiple programmes. A blank year means all years.</small></div><div class="col-12"><button class="btn btn-maroon">Save configuration</button></div></form></div>
<div class="collapse" id="enrol<?= (int)$row['id'] ?>"><form method="post" class="card card-body m-2"><?= csrf_field() ?><input type="hidden" name="action" value="enrol"><input type="hidden" name="offering_id" value="<?= (int)$row['id'] ?>"><div class="row g-2"><?php foreach($students as $student): ?><div class="col-md-4"><label class="form-check"><input class="form-check-input" type="checkbox" name="student_ids[]" value="<?= (int)$student['id'] ?>"> <span><?= e($student['student_number'].' - '.$student['first_name'].' '.$student['last_name']) ?></span></label></div><?php endforeach; ?></div><button class="btn btn-maroon mt-3">Enrol Selected</button></form></div></td></tr><?php endforeach; ?>
</tbody></table></div></div></div>
<?php include __DIR__ . '/../includes/footer.php'; ?>
