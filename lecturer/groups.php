<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/auth.php';
require_role('lecturer');

$lecturer_id = (int) current_user()['id'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $offering_id = (int) ($_POST['offering_id'] ?? 0);

    if (!csrf_check()) {
        flash('danger', 'Your session expired. Please try again.');
    } elseif (!db_one('SELECT id FROM course_offerings WHERE id=? AND lecturer_id=?', [$offering_id, $lecturer_id])) {
        flash('danger', 'You can only manage groups for your assigned courses.');
    } else {
        $action = trim((string) ($_POST['action'] ?? ''));

        if ($action === 'create_group') {
            $name = trim((string) ($_POST['name'] ?? ''));
            $description = trim((string) ($_POST['description'] ?? ''));

            if ($name === '' || mb_strlen($name) > 120 || mb_strlen($description) > 4000) {
                flash('danger', 'Enter a group name of up to 120 characters and a description of up to 4,000 characters.');
            } elseif (db_one('SELECT id FROM course_groups WHERE offering_id=? AND name=?', [$offering_id, $name])) {
                flash('warning', 'A group with that name already exists for this course.');
            } else {
                try {
                    db_run(
                        'INSERT INTO course_groups (offering_id,name,description,created_by) VALUES (?,?,?,?)',
                        [$offering_id, $name, $description ?: null, $lecturer_id]
                    );
                    audit_log($lecturer_id, 'course_group_created', 'Created group ' . $name . ' for offering ' . $offering_id);
                    flash('success', 'Course group created.');
                } catch (PDOException $error) {
                    if ((int) ($error->errorInfo[1] ?? 0) !== 1062) {
                        throw $error;
                    }
                    flash('warning', 'A group with that name already exists for this course.');
                }
            }
        } elseif ($action === 'add_student') {
            $group_id = (int) ($_POST['group_id'] ?? 0);
            $enrolment_id = (int) ($_POST['enrolment_id'] ?? 0);
            $group = db_one('SELECT id FROM course_groups WHERE id=? AND offering_id=?', [$group_id, $offering_id]);
            $enrolment = db_one(
                'SELECT e.id
                 FROM enrolments e
                 WHERE e.id=? AND e.offering_id=? AND e.status="enrolled"
                   AND NOT EXISTS (
                       SELECT 1 FROM course_group_members gm WHERE gm.enrolment_id=e.id
                   )',
                [$enrolment_id, $offering_id]
            );

            if (!$group || !$enrolment) {
                flash('danger', 'Choose an available enrolled student and a group in this course.');
            } else {
                try {
                    db_run(
                        'INSERT INTO course_group_members (enrolment_id,group_id,assigned_by) VALUES (?,?,?)',
                        [$enrolment_id, $group_id, $lecturer_id]
                    );
                    audit_log($lecturer_id, 'course_group_member_added', 'Assigned enrolment ' . $enrolment_id . ' to group ' . $group_id);
                    flash('success', 'Student added to the group.');
                } catch (PDOException $error) {
                    if ((int) ($error->errorInfo[1] ?? 0) !== 1062) {
                        throw $error;
                    }
                    flash('warning', 'This student has already been assigned to a course group.');
                }
            }
        } elseif ($action === 'remove_student') {
            $group_id = (int) ($_POST['group_id'] ?? 0);
            $enrolment_id = (int) ($_POST['enrolment_id'] ?? 0);
            $group = db_one('SELECT id FROM course_groups WHERE id=? AND offering_id=?', [$group_id, $offering_id]);

            if (!$group) {
                flash('danger', 'The selected group was not found in this course.');
            } elseif (db_run(
                'DELETE FROM course_group_members WHERE group_id=? AND enrolment_id=?',
                [$group_id, $enrolment_id]
            )) {
                audit_log($lecturer_id, 'course_group_member_removed', 'Removed enrolment ' . $enrolment_id . ' from group ' . $group_id);
                flash('success', 'Student removed from the group.');
            } else {
                flash('warning', 'That student is not a member of this group.');
            }
        } elseif ($action === 'delete_group') {
            $group_id = (int) ($_POST['group_id'] ?? 0);
            if (db_run('DELETE FROM course_groups WHERE id=? AND offering_id=?', [$group_id, $offering_id])) {
                audit_log($lecturer_id, 'course_group_deleted', 'Deleted group ' . $group_id . ' for offering ' . $offering_id);
                flash('success', 'Course group and its memberships deleted.');
            } else {
                flash('warning', 'The selected group was not found.');
            }
        } else {
            flash('danger', 'Choose a valid group management action.');
        }
    }

    redirect('/lecturer/groups.php' . ($offering_id > 0 ? '?offering_id=' . $offering_id : ''));
}

$offerings = db_all(
    'SELECT co.id,c.code,c.name,se.academic_year,se.name AS semester_name
     FROM course_offerings co
     JOIN courses c ON c.id=co.course_id
     JOIN semesters se ON se.id=co.semester_id
     WHERE co.lecturer_id=?
     ORDER BY se.start_date DESC,c.code',
    [$lecturer_id]
);
$offering_ids = array_map('intval', array_column($offerings, 'id'));
$offering_id = (int) ($_GET['offering_id'] ?? ($offering_ids[0] ?? 0));
if (!in_array($offering_id, $offering_ids, true)) {
    $offering_id = (int) ($offering_ids[0] ?? 0);
}
$selected_offering = null;
foreach ($offerings as $offering) {
    if ((int) $offering['id'] === $offering_id) {
        $selected_offering = $offering;
        break;
    }
}

$groups = $offering_id ? db_all(
    'SELECT cg.id,cg.name,cg.description,cg.created_at,
            (SELECT COUNT(*)
             FROM course_group_members gm
             JOIN enrolments e ON e.id=gm.enrolment_id
             WHERE gm.group_id=cg.id AND e.status="enrolled") AS member_count
     FROM course_groups cg
     WHERE cg.offering_id=?
     ORDER BY cg.name',
    [$offering_id]
) : [];
$members_by_group = [];
if ($offering_id) {
    foreach (db_all(
        'SELECT cg.id AS group_id,e.id AS enrolment_id,e.status AS enrolment_status,
                s.student_number,s.registration_number,u.first_name,u.middle_name,u.last_name
         FROM course_groups cg
         JOIN course_group_members gm ON gm.group_id=cg.id
         JOIN enrolments e ON e.id=gm.enrolment_id
         JOIN students s ON s.id=e.student_id
         JOIN users u ON u.id=s.user_id
         WHERE cg.offering_id=?
         ORDER BY cg.name,u.last_name,u.first_name',
        [$offering_id]
    ) as $member) {
        $members_by_group[(int) $member['group_id']][] = $member;
    }
}
$available_students = $offering_id ? db_all(
    'SELECT e.id AS enrolment_id,s.student_number,s.registration_number,
            u.first_name,u.middle_name,u.last_name
     FROM enrolments e
     JOIN students s ON s.id=e.student_id
     JOIN users u ON u.id=s.user_id
     WHERE e.offering_id=? AND e.status="enrolled"
       AND NOT EXISTS (
           SELECT 1 FROM course_group_members gm WHERE gm.enrolment_id=e.id
       )
     ORDER BY u.last_name,u.first_name',
    [$offering_id]
) : [];

$page_title = 'Course Groups';
include __DIR__ . '/../includes/header.php';
include __DIR__ . '/../includes/sidebar.php';
?>
<main class="main-shell">
    <header class="topbar"><div class="d-flex align-items-center gap-2"><button class="btn d-lg-none" onclick="toggleSidebar()" aria-label="Open menu"><i class="bi bi-list"></i></button><strong><?=e($page_title)?></strong></div><div class="user-chip"><div class="initials"><?=e($initials)?></div><strong><?=e($full_name)?></strong></div></header>
    <div class="page-content lecturer-dashboard">
        <?php $flash = $_SESSION['flash'] ?? null; unset($_SESSION['flash']); if ($flash):?><div class="alert alert-<?=e($flash['type'])?>"><?=e($flash['message'])?></div><?php endif;?>
        <div class="lecturer-dashboard-heading"><div><h1 class="h3 mb-1">Course Groups</h1><p class="text-muted mb-0">Organize confirmed students into groups for your courses.</p></div><span class="lecturer-status-pill published"><?=number_format(count($groups))?> groups</span></div>
        <?php if (!$offerings):?>
            <section class="card"><div class="lecturer-empty"><i class="bi bi-people"></i><span>No course offerings have been assigned to you.</span></div></section>
        <?php else:?>
            <form method="get" class="card p-3 mb-4">
                <label class="form-label" for="groupOffering">Course offering</label>
                <select class="form-select" id="groupOffering" name="offering_id" onchange="this.form.submit()">
                    <?php foreach ($offerings as $offering):?>
                        <option value="<?=(int) $offering['id']?>" <?=$offering_id === (int) $offering['id'] ? 'selected' : ''?>><?=e($offering['code'].' · '.$offering['name'].' · '.$offering['academic_year'].' '.$offering['semester_name'])?></option>
                    <?php endforeach;?>
                </select>
            </form>
            <?php if ($selected_offering):?>
                <section class="card p-4 mb-4">
                    <h2 class="h5 mb-3">Create a group</h2>
                    <form method="post" class="row g-3">
                        <?=csrf_field()?>
                        <input type="hidden" name="action" value="create_group">
                        <input type="hidden" name="offering_id" value="<?=(int) $offering_id?>">
                        <div class="col-md-4"><label class="form-label" for="groupName">Group name</label><input class="form-control" id="groupName" name="name" maxlength="120" required></div>
                        <div class="col-md-6"><label class="form-label" for="groupDescription">Description <span class="text-muted">(optional)</span></label><input class="form-control" id="groupDescription" name="description" maxlength="4000" placeholder="What will this group work on?"></div>
                        <div class="col-md-2 d-flex align-items-end"><button class="btn btn-maroon w-100">Create group</button></div>
                    </form>
                </section>
                <div class="d-flex justify-content-between align-items-center mb-3"><h2 class="h5 mb-0"><?=e($selected_offering['code'].' · '.$selected_offering['name'])?></h2><span class="small text-muted"><?=number_format(count($available_students))?> unassigned students</span></div>
                <?php if (!$groups):?>
                    <section class="card"><div class="empty-state"><i class="bi bi-people fs-2"></i><h3 class="h6 mt-3">No groups created yet</h3><p class="mb-0">Create a group above, then add students from the confirmed course enrolments.</p></div></section>
                <?php else:?>
                    <div class="row g-3">
                        <?php foreach ($groups as $group):?>
                            <?php $group_id = (int) $group['id']; $members = $members_by_group[$group_id] ?? [];?>
                            <div class="col-xl-6">
                                <article class="card p-4 h-100">
                                    <div class="d-flex justify-content-between align-items-start gap-3 mb-3">
                                        <div><h3 class="h5 mb-1"><?=e($group['name'])?></h3><?php if ($group['description']):?><p class="text-muted small mb-0"><?=nl2br(e($group['description']))?></p><?php endif;?></div>
                                        <span class="badge text-bg-light"><?=number_format((int) $group['member_count'])?> members</span>
                                    </div>
                                    <?php if ($available_students):?>
                                        <form method="post" class="row g-2 mb-3">
                                            <?=csrf_field()?>
                                            <input type="hidden" name="action" value="add_student">
                                            <input type="hidden" name="offering_id" value="<?=(int) $offering_id?>">
                                            <input type="hidden" name="group_id" value="<?=$group_id?>">
                                            <div class="col"><label class="visually-hidden" for="student-<?=$group_id?>">Choose an enrolled student</label><select class="form-select form-select-sm" id="student-<?=$group_id?>" name="enrolment_id" required><option value="">Add an enrolled student</option><?php foreach ($available_students as $student):?><option value="<?=(int) $student['enrolment_id']?>"><?=e($student['registration_number'].' · '.trim($student['first_name'].' '.$student['middle_name'].' '.$student['last_name']))?></option><?php endforeach;?></select></div>
                                            <div class="col-auto"><button class="btn btn-sm btn-outline-secondary">Add</button></div>
                                        </form>
                                    <?php elseif (!$members):?>
                                        <p class="small text-muted">No unassigned students are available for this course.</p>
                                    <?php endif;?>
                                    <?php if (!$members):?>
                                        <div class="border-top pt-3 small text-muted">No students assigned to this group yet.</div>
                                    <?php else:?>
                                        <ul class="list-group list-group-flush">
                                            <?php foreach ($members as $member):?>
                                                <li class="list-group-item px-0 d-flex justify-content-between align-items-center gap-3">
                                                    <div><strong class="small"><?=e(trim($member['first_name'].' '.$member['middle_name'].' '.$member['last_name']))?></strong><small class="d-block text-muted"><?=e($member['registration_number'])?> · <?=e(ucfirst($member['enrolment_status']))?></small></div>
                                                    <form method="post">
                                                        <?=csrf_field()?>
                                                        <input type="hidden" name="action" value="remove_student">
                                                        <input type="hidden" name="offering_id" value="<?=(int) $offering_id?>">
                                                        <input type="hidden" name="group_id" value="<?=$group_id?>">
                                                        <input type="hidden" name="enrolment_id" value="<?=(int) $member['enrolment_id']?>">
                                                        <button class="btn btn-sm btn-outline-secondary" aria-label="Remove <?=e(trim($member['first_name'].' '.$member['last_name']))?> from <?=e($group['name'])?>">Remove</button>
                                                    </form>
                                                </li>
                                            <?php endforeach;?>
                                        </ul>
                                    <?php endif;?>
                                    <form method="post" class="mt-3 pt-3 border-top" onsubmit="return confirm('Delete this group and all its memberships?')">
                                        <?=csrf_field()?>
                                        <input type="hidden" name="action" value="delete_group">
                                        <input type="hidden" name="offering_id" value="<?=(int) $offering_id?>">
                                        <input type="hidden" name="group_id" value="<?=$group_id?>">
                                        <button class="btn btn-sm btn-outline-danger">Delete group</button>
                                    </form>
                                </article>
                            </div>
                        <?php endforeach;?>
                    </div>
                <?php endif;?>
            <?php endif;?>
        <?php endif;?>
    </div>
<?php include __DIR__ . '/../includes/footer.php'; ?>
