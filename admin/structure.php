<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/auth.php';
require_role('admin');

$tab = $_GET['tab'] ?? 'faculties';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_check()) {
        flash('danger', 'Invalid CSRF token.');
    } else {
        $action = $_POST['action'] ?? '';
        if ($action === 'faculty') {
            db_run('INSERT INTO faculties (code,name) VALUES (?,?)', [trim($_POST['code']), trim($_POST['name'])]);
            audit_log(current_user()['id'], 'structure_change', 'Added faculty');
        } elseif ($action === 'department') {
            db_run('INSERT INTO departments (faculty_id,name) VALUES (?,?)', [(int) $_POST['faculty_id'], trim($_POST['name'])]);
            audit_log(current_user()['id'], 'structure_change', 'Added department');
        } elseif ($action === 'programme') {
            db_run('INSERT INTO programmes (department_id,code,name,duration_years,semesters_per_year) VALUES (?,?,?,?,?)',
                [(int) $_POST['department_id'], trim($_POST['code']), trim($_POST['name']), (int) $_POST['duration_years'], (int) $_POST['semesters_per_year']]);
            audit_log(current_user()['id'], 'structure_change', 'Added programme');
        } elseif ($action === 'course') {
            db_run('INSERT INTO courses (code,name,credit_units,department_id) VALUES (?,?,?,?)',
                [trim($_POST['code']), trim($_POST['name']), (float) $_POST['credit_units'], (int) $_POST['department_id']]);
            audit_log(current_user()['id'], 'structure_change', 'Added course');
        } elseif ($action === 'semester') {
            db()->prepare('UPDATE semesters SET is_current=0')->execute();
            db_run('INSERT INTO semesters (academic_year,name,start_date,end_date,is_current) VALUES (?,?,?,?,1)',
                [trim($_POST['academic_year']), trim($_POST['name']), $_POST['start_date'] ?: null, $_POST['end_date'] ?: null]);
            audit_log(current_user()['id'], 'structure_change', 'Added and activated semester');
        }
        flash('success', 'Academic structure updated.');
        redirect('/admin/structure.php?tab=' . $tab);
    }
}
$faculties = db_all('SELECT * FROM faculties ORDER BY name');
$departments = db_all('SELECT d.*,f.name AS faculty_name FROM departments d LEFT JOIN faculties f ON f.id=d.faculty_id ORDER BY d.name');
$programmes = db_all('SELECT p.*,d.name AS department_name FROM programmes p LEFT JOIN departments d ON d.id=p.department_id ORDER BY p.name');
$courses = db_all('SELECT c.*,d.name AS department_name FROM courses c LEFT JOIN departments d ON d.id=c.department_id ORDER BY c.code');
$semesters = db_all('SELECT * FROM semesters ORDER BY start_date DESC');
$page_title = 'Academic Structure';
include __DIR__ . '/../includes/header.php';
include __DIR__ . '/../includes/sidebar.php';
?>
<main class="main-shell">
<header class="topbar"><div class="d-flex align-items-center gap-2"><button class="btn d-lg-none" onclick="toggleSidebar()"><i class="bi bi-list"></i></button><strong><?= e($page_title) ?></strong></div><div class="user-chip"><div class="initials"><?= e($initials) ?></div><strong><?= e($full_name) ?></strong></div></header>
<div class="page-content">
<?php if (!empty($_SESSION['flash'])): $flash=$_SESSION['flash']; unset($_SESSION['flash']); ?><div class="alert alert-<?= e($flash['type']) ?>"><?= e($flash['message']) ?></div><?php endif; ?>
<ul class="nav nav-tabs mb-3">
<?php foreach(['faculties'=>'Faculties','departments'=>'Departments','programmes'=>'Programmes','courses'=>'Courses','semesters'=>'Semesters'] as $key=>$label): ?>
<li class="nav-item"><a class="nav-link <?= $tab===$key?'active':'' ?>" href="?tab=<?= e($key) ?>"><?= e($label) ?></a></li><?php endforeach; ?></ul>
<div class="card p-4">
<?php if ($tab === 'faculties'): ?>
<form method="post" class="row g-3 mb-4"><?= csrf_field() ?><input type="hidden" name="action" value="faculty"><div class="col-md-3"><input class="form-control" name="code" placeholder="Code" required></div><div class="col-md-6"><input class="form-control" name="name" placeholder="Faculty name" required></div><div class="col-md-3"><button class="btn btn-maroon">Add Faculty</button></div></form>
<table class="table"><thead><tr><th>Code</th><th>Name</th></tr></thead><tbody><?php foreach($faculties as $row): ?><tr><td><?= e($row['code']) ?></td><td><?= e($row['name']) ?></td></tr><?php endforeach; ?></tbody></table>
<?php elseif ($tab === 'departments'): ?>
<form method="post" class="row g-3 mb-4"><?= csrf_field() ?><input type="hidden" name="action" value="department"><div class="col-md-4"><select class="form-select" name="faculty_id" required><?php foreach($faculties as $row): ?><option value="<?= (int)$row['id'] ?>"><?= e($row['name']) ?></option><?php endforeach; ?></select></div><div class="col-md-5"><input class="form-control" name="name" placeholder="Department name" required></div><div class="col-md-3"><button class="btn btn-maroon">Add Department</button></div></form>
<table class="table"><thead><tr><th>Faculty</th><th>Name</th></tr></thead><tbody><?php foreach($departments as $row): ?><tr><td><?= e($row['faculty_name']) ?></td><td><?= e($row['name']) ?></td></tr><?php endforeach; ?></tbody></table>
<?php elseif ($tab === 'programmes'): ?>
<form method="post" class="row g-3 mb-4"><?= csrf_field() ?><input type="hidden" name="action" value="programme"><div class="col-md-3"><select class="form-select" name="department_id" required><?php foreach($departments as $row): ?><option value="<?= (int)$row['id'] ?>"><?= e($row['name']) ?></option><?php endforeach; ?></select></div><div class="col-md-2"><input class="form-control" name="code" placeholder="Code" required></div><div class="col-md-3"><input class="form-control" name="name" placeholder="Programme name" required></div><div class="col-md-1"><input class="form-control" type="number" name="duration_years" value="4" min="1"></div><div class="col-md-1"><input class="form-control" type="number" name="semesters_per_year" value="2" min="1"></div><div class="col-md-2"><button class="btn btn-maroon">Add</button></div></form>
<table class="table"><thead><tr><th>Department</th><th>Code</th><th>Name</th></tr></thead><tbody><?php foreach($programmes as $row): ?><tr><td><?= e($row['department_name']) ?></td><td><?= e($row['code']) ?></td><td><?= e($row['name']) ?></td></tr><?php endforeach; ?></tbody></table>
<?php elseif ($tab === 'courses'): ?>
<form method="post" class="row g-3 mb-4"><?= csrf_field() ?><input type="hidden" name="action" value="course"><div class="col-md-2"><input class="form-control" name="code" placeholder="Code" required></div><div class="col-md-4"><input class="form-control" name="name" placeholder="Course name" required></div><div class="col-md-2"><input class="form-control" type="number" step="0.1" name="credit_units" value="3" required></div><div class="col-md-2"><select class="form-select" name="department_id" required><?php foreach($departments as $row): ?><option value="<?= (int)$row['id'] ?>"><?= e($row['name']) ?></option><?php endforeach; ?></select></div><div class="col-md-2"><button class="btn btn-maroon">Add</button></div></form>
<table class="table"><thead><tr><th>Code</th><th>Name</th><th>Credits</th></tr></thead><tbody><?php foreach($courses as $row): ?><tr><td><?= e($row['code']) ?></td><td><?= e($row['name']) ?></td><td><?= e($row['credit_units']) ?></td></tr><?php endforeach; ?></tbody></table>
<?php else: ?>
<form method="post" class="row g-3 mb-4"><?= csrf_field() ?><input type="hidden" name="action" value="semester"><div class="col-md-2"><input class="form-control" name="academic_year" placeholder="2026/2027" required></div><div class="col-md-3"><input class="form-control" name="name" placeholder="Semester One" required></div><div class="col-md-2"><input class="form-control" type="date" name="start_date"></div><div class="col-md-2"><input class="form-control" type="date" name="end_date"></div><div class="col-md-3"><button class="btn btn-maroon">Add & Set Current</button></div></form>
<table class="table"><thead><tr><th>Academic Year</th><th>Name</th><th>Current</th></tr></thead><tbody><?php foreach($semesters as $row): ?><tr><td><?= e($row['academic_year']) ?></td><td><?= e($row['name']) ?></td><td><?= $row['is_current']?'Yes':'No' ?></td></tr><?php endforeach; ?></tbody></table>
<?php endif; ?>
</div></div>
<?php include __DIR__ . '/../includes/footer.php'; ?>
