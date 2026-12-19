<?php
require_once __DIR__ . '/../../config.php';
require_once __DIR__ . '/../../includes/db.php';
require_once __DIR__ . '/../../includes/helpers.php';
require_once __DIR__ . '/../../includes/auth.php';
require_role('student');

$student = current_student();
if (!$student) {
    http_response_code(403);
    exit('Student profile not found.');
}
$student_id = (int) $student['id'];
$groups = db_all(
    'SELECT cg.id,cg.name,cg.description,cg.created_at,c.code,c.name AS course_name,
            se.academic_year,se.name AS semester_name
     FROM course_group_members my_membership
     JOIN enrolments my_enrolment
       ON my_enrolment.id=my_membership.enrolment_id
      AND my_enrolment.student_id=? AND my_enrolment.status="enrolled"
     JOIN course_groups cg ON cg.id=my_membership.group_id AND cg.offering_id=my_enrolment.offering_id
     JOIN course_offerings co ON co.id=cg.offering_id
     JOIN courses c ON c.id=co.course_id
     JOIN semesters se ON se.id=co.semester_id
     ORDER BY c.code,cg.name',
    [$student_id]
);
$group_members = [];
if ($groups) {
    foreach (db_all(
        'SELECT cg.id AS group_id,e.student_id,s.registration_number,
                u.first_name,u.middle_name,u.last_name
         FROM course_groups cg
         JOIN course_group_members gm ON gm.group_id=cg.id
         JOIN enrolments e
           ON e.id=gm.enrolment_id AND e.offering_id=cg.offering_id AND e.status="enrolled"
         JOIN students s ON s.id=e.student_id
         JOIN users u ON u.id=s.user_id
         WHERE EXISTS (
             SELECT 1
             FROM course_group_members my_gm
             JOIN enrolments my_e ON my_e.id=my_gm.enrolment_id
             WHERE my_gm.group_id=cg.id
               AND my_e.student_id=? AND my_e.status="enrolled"
         )
         ORDER BY cg.id,u.last_name,u.first_name',
        [$student_id]
    ) as $member) {
        $group_members[(int) $member['group_id']][] = $member;
    }
}

$page_title = 'Course Groups';
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/sidebar.php';
?>
<main class="main-shell">
    <header class="topbar"><div class="d-flex align-items-center gap-2"><button class="btn d-lg-none" onclick="toggleSidebar()" aria-label="Open menu"><i class="bi bi-list"></i></button><strong><?=e($page_title)?></strong></div><div class="user-chip"><div class="initials"><?=e($initials)?></div><strong><?=e($full_name)?></strong></div></header>
    <div class="page-content">
        <div class="mb-4"><h1 class="h3 mb-1">Course Groups</h1><p class="text-muted mb-0">View your team members and group details for each enrolled course.</p></div>
        <?php if (!$groups):?>
            <section class="card p-4"><div class="empty-state"><i class="bi bi-people fs-2"></i><h2 class="h6 mt-3">No groups assigned yet</h2><p class="mb-0">Your lecturers will assign you to a course group when group work is ready.</p></div></section>
        <?php else:?>
            <div class="row g-3">
                <?php foreach ($groups as $group):?>
                    <?php $members = $group_members[(int) $group['id']] ?? [];?>
                    <div class="col-xl-6">
                        <article class="card p-4 h-100">
                            <div class="d-flex justify-content-between align-items-start gap-3 mb-3">
                                <div><span class="badge text-bg-light mb-2"><?=e($group['code'])?></span><h2 class="h5 mb-1"><?=e($group['name'])?></h2><div class="text-muted small"><?=e($group['course_name'])?></div></div>
                                <span class="badge rounded-pill text-bg-light"><?=number_format(count($members))?> members</span>
                            </div>
                            <?php if ($group['description']):?><p class="text-muted small"><?=nl2br(e($group['description']))?></p><?php endif;?>
                            <div class="small text-muted border-top pt-3 mb-2"><?=e($group['academic_year'].' · '.$group['semester_name'])?></div>
                            <h3 class="h6 mt-2">Group members</h3>
                            <ul class="list-group list-group-flush">
                                <?php foreach ($members as $member):?>
                                    <?php $member_name = trim($member['first_name'].' '.$member['middle_name'].' '.$member['last_name']);?>
                                    <li class="list-group-item px-0 d-flex justify-content-between align-items-center gap-3">
                                        <div><strong class="small"><?=e($member_name)?></strong><small class="d-block text-muted"><?=e($member['registration_number'])?></small></div>
                                        <?php if ((int) $member['student_id'] === $student_id):?><span class="badge text-bg-primary">You</span><?php endif;?>
                                    </li>
                                <?php endforeach;?>
                            </ul>
                        </article>
                    </div>
                <?php endforeach;?>
            </div>
        <?php endif;?>
    </div>
<?php include __DIR__ . '/../../includes/footer.php'; ?>
