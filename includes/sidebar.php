<?php
$role = $_SESSION['role'] ?? 'student';
if($role==='registrar'){
    require_once __DIR__.'/registrar_permissions.php';
}
if($role==='finance'){
    require_once __DIR__.'/finance.php';
}
$current_path=parse_url($_SERVER['REQUEST_URI']??'',PHP_URL_PATH)?:'';
$current_type=$_GET['type']??'all';
$student_elearning_path=parse_url(BASE_URL.'/student/elearning/',PHP_URL_PATH);
$is_student_elearning_portal=$role==='student'
    &&str_starts_with($current_path,rtrim((string)$student_elearning_path,'/').'/');
$menus = [
    'student' => [
        ['Dashboard','/student/elearning/index.php','bi-grid'],
        ['Courses','/student/elearning/courses.php','bi-journal-bookmark'],
        ['Course Details','/student/elearning/course-details.php','bi-book'],
        ['Assignments','/student/assignments.php','bi-file-earmark-text'],
        ['Submissions','/student/elearning/submissions.php','bi-cloud-upload'],
        ['Online Classes','/student/elearning/online-classes.php','bi-camera-video'],
        ['Materials','/student/elearning/materials.php','bi-folder'],
        ['Assessments','/student/elearning/assessments.php','bi-ui-checks'],
        ['Groups','/student/elearning/groups.php','bi-people'],
    ],
    'lecturer' => [
        ['Dashboard','/lecturer/dashboard.php','bi-grid'],
        ['My Courses','/lecturer/offerings.php','bi-journal-bookmark'],
        ['Course Students','/lecturer/course_students.php','bi-people'],
        ['Course Groups','/lecturer/groups.php','bi-people-fill'],
        ['Configure Assessment','/lecturer/assessment_structure.php','bi-sliders'],
        ['Assessments','/lecturer/assessments.php?type=all','bi-card-list','all'],
        ['Assignments','/lecturer/assignments.php','bi-file-earmark-text'],
        ['Quizzes','/lecturer/quizzes.php','bi-ui-checks'],
        ['Tests','/lecturer/assessments.php?type=test','bi-journal-text','test'],
        ['Practical Assessments','/lecturer/assessments.php?type=practical','bi-tools','practical'],
        ['Examinations','/lecturer/assessments.php?type=exam','bi-pencil-square','exam'],
        ['Course Materials','/lecturer/materials.php','bi-folder'],
        ['Course Announcements','/lecturer/announcements.php','bi-megaphone'],
        ['Learning Sessions','/lecturer/sessions.php','bi-camera-video'],
        ['Submit Marks','/lecturer/marks.php','bi-pencil-square'],
        ['Missing Assessments','/lecturer/missing_assessments.php','bi-exclamation-circle'],
        ['Approval Tracking','/lecturer/assessment_status.php','bi-clipboard-check'],
        ['Mark Corrections','/lecturer/mark_corrections.php','bi-arrow-repeat'],
        ['Attendance','/lecturer/attendance.php','bi-person-check'],
        ['Final Results','/lecturer/results.php','bi-card-checklist'],
        ['Retake Management','/lecturer/retakes.php','bi-arrow-repeat'],
        ['Course Performance','/lecturer/course_performance.php','bi-graph-up'],
        ['Reports and Printing','/lecturer/reports.php','bi-bar-chart'],
        ['Notifications','/lecturer/notifications.php','bi-bell'],
        ['Messages','/lecturer/inbox.php','bi-envelope'],
        ['Settings and Profile','/lecturer/settings.php','bi-gear'],
    ],
    'advisor' => [['Dashboard','/advisor/dashboard.php','bi-grid'],['My Students','/advisor/dashboard.php','bi-people'],['Retake Monitoring','/advisor/retakes.php','bi-arrow-repeat'],['Interventions','/advisor/interventions.php','bi-heart-pulse'],['Inbox','/advisor/inbox.php','bi-envelope']],
    'academic_registrar' => [
        ['Dashboard','/academic_registrar/dashboard.php','bi-grid'],
        ['Student Academic Records','/academic_registrar/students.php','bi-person-vcard'],
        ['Course Registration','/academic_registrar/registration.php','bi-card-checklist'],
        ['Enrolment Periods','/academic_registrar/enrolment_periods.php','bi-calendar2-check'],
        ['Retake Management','/academic_registrar/retakes.php','bi-arrow-repeat'],
        ['Supplementary Exams','/academic_registrar/supplementary.php','bi-pencil-square'],
        ['Deferred Exams','/academic_registrar/deferred.php','bi-calendar2-week'],
        ['Marks Approval','/academic_registrar/marks.php','bi-clipboard-check'],
        ['Final Results','/academic_registrar/results.php','bi-bar-chart'],
        ['Results Publication','/academic_registrar/publication.php','bi-send-check'],
        ['Academic Progression','/academic_registrar/progression.php','bi-mortarboard'],
        ['Grading & Policies','/academic_registrar/policies.php','bi-sliders'],
        ['Academic Reports','/academic_registrar/reports.php','bi-file-earmark-bar-graph'],
        ['Notifications','/academic_registrar/notifications.php','bi-bell'],
        ['Profile & Settings','/academic_registrar/settings.php','bi-gear'],
    ],
    'registrar' => [
        ['Dashboard','/registrar/dashboard.php','bi-grid'],
        ['Academic Calendar','/registrar/calendar.php','bi-calendar2-week',null,'manage_academic_calendar'],
        ['Registration Windows','/registrar/registration_windows.php','bi-calendar2-check',null,'manage_academic_calendar'],
        ['Registration Exceptions','/registrar/registration_exceptions.php','bi-calendar2-plus',null,'manage_course_registration'],
    ],
    'admin' => [
        ['Dashboard','/admin/dashboard.php','bi-grid'],
        ['User Management','/admin/users.php','bi-people'],
    ],
    'finance' => [
        ['Dashboard','/finance/dashboard.php','bi-grid','all','view_financial_dashboard'],
        ['Student Accounts','/finance/accounts.php','bi-person-vcard','all','manage_student_accounts'],
        ['Fee Structures','/finance/fee_structures.php','bi-sliders','all','manage_fee_structures'],
        ['Fee Invoicing','/finance/invoicing.php','bi-receipt','all','generate_invoices'],
        ['Payments','/finance/payments.php','bi-credit-card','all','record_payments'],
        ['Receipts','/finance/receipts.php','bi-journal-check','all','issue_receipts'],
        ['Outstanding','/finance/outstanding.php','bi-exclamation-circle','all','manage_student_accounts'],
        ['Other Charges','/finance/other_charges.php','bi-plus-circle','all','manage_other_charges'],
        ['Adjustments','/finance/adjustments.php','bi-arrow-left-right','all','manage_financial_adjustments'],
        ['Refunds','/finance/refunds.php','bi-cash-stack','all','approve_refunds'],
        ['Reconciliation','/finance/reconciliation.php','bi-check2-square','all','manage_reconciliation'],
        ['Reports','/finance/reports.php','bi-bar-chart','all','generate_financial_reports'],
        ['Notifications','/finance/notifications.php','bi-bell','all',null],
        ['Audit Log','/finance/audit.php','bi-clock-history','all','view_financial_audit_logs'],
    ],
];
if($role==='student'&&!$is_student_elearning_portal){
    $menus['student']=[
        ['Dashboard','/student/dashboard.php','bi-house-door'],
        ['Enrollment','/student/enrolment.php','bi-journal-plus'],
        ['Retake','/student/retakes.php','bi-arrow-repeat'],
        ['E-Learning','/student/elearning/index.php','bi-mortarboard'],
        ['Time Tables','/student/timetable.php','bi-calendar3'],
        ['Student Center','/student/profile.php','bi-person-vcard'],
        ['Results','/student/results.php','bi-bar-chart'],
        ['Calendar','/student/calendar.php','bi-calendar-event'],
        ['Notifications','/student/notifications.php','bi-bell'],
        ['Settings','/student/settings.php','bi-gear'],
        ['Inbox','/student/inbox.php','bi-envelope'],
        ['Help & Support','/student/help.php','bi-question-circle'],
    ];
}
$profile = $current_user;
if ($role === 'student') {
    $student_profile = current_student();
    $profile_label = $student_profile['registration_number'] ?? '';
} elseif ($role === 'lecturer') {
    $profile_label = 'Lecturer Portal';
} elseif ($role === 'finance') {
    $profile_label = 'Finance Management';
} elseif($role==='registrar'){
    $profile_label = 'Academic Registrar';
} else {
    $profile_label = ucfirst($role);
}
?>
<aside class="sidebar" id="sidebar">
    <div class="sidebar-profile">
        <?php if($role==='finance'):?>
            <div class="registrar-sidebar-brand"><strong>EDUALERT</strong><small>Finance Management</small></div>
            <img class="sidebar-avatar mt-3" src="<?=e(profile_picture_src($current_user))?>" alt="<?=e($full_name)?> profile picture">
            <div class="fw-bold mt-2 text-uppercase"><?=e($full_name)?></div>
            <small><?=e($profile_label)?></small>
        <?php elseif($role==='registrar'):?>
            <div class="registrar-sidebar-brand"><strong>EDUALERT</strong><small>Academic Registrar</small></div>
            <img class="sidebar-avatar mt-3" src="<?=e(profile_picture_src($current_user))?>" alt="<?=e($full_name)?> profile picture">
            <div class="fw-bold mt-2 text-uppercase"><?=e($full_name)?></div>
            <small><?=e($profile_label)?></small>
        <?php elseif($role==='student'&&$is_student_elearning_portal):?>
            <div class="elearning-sidebar-profile">
                <div class="elearning-sidebar-brand">
                    <span class="elearning-sidebar-brand-mark"><i class="bi bi-mortarboard-fill" aria-hidden="true"></i></span>
                    <div><strong>E-learning Portal</strong><small>Student workspace</small></div>
                </div>
                <div class="elearning-sidebar-identity">
                    <img class="elearning-sidebar-avatar" src="<?=e(profile_picture_src($current_user))?>" alt="<?=e($full_name)?> profile picture">
                    <div class="elearning-sidebar-identity-copy">
                        <strong><?=e($full_name)?></strong>
                        <small><?=e($profile_label?:'Student')?></small>
                    </div>
                </div>
            </div>
        <?php elseif($role==='student'):?>
            <img class="sidebar-avatar" src="<?=e(profile_picture_src($current_user))?>" alt="<?=e($full_name)?> profile picture">
            <div class="fw-bold mt-2 text-uppercase"><?=e($full_name)?></div>
            <small><?=e($profile_label)?></small>
        <?php else:?>
            <img class="sidebar-avatar" src="<?=e(profile_picture_src($current_user))?>" alt="<?=e($full_name)?> profile picture">
            <div class="fw-bold mt-2 text-uppercase"><?= e($full_name) ?></div>
            <small><?= e($profile_label) ?></small>
        <?php endif;?>
    </div>
    <ul class="sidebar-menu">
        <?php if($role==='student'&&$is_student_elearning_portal):?>
            <li><a href="<?=e(BASE_URL.'/student/dashboard.php')?>"><i class="bi bi-arrow-left"></i>Back to Portal</a></li>
        <?php endif;?>
        <?php foreach ($menus[$role] as $item):
            [$label,$path,$icon]=$item;
            $item_path=parse_url(BASE_URL.explode('?',(string)$path)[0],PHP_URL_PATH);
            $is_visible=!isset($item[4])||$item[4]===null
                ||($role==='registrar'&&has_permission($item[4]))
                ||($role==='finance'&&finance_has_permission($item[4]));
            $is_active=(
                $current_path===$item_path
                ||($role==='student' && $item_path===parse_url(BASE_URL.'/student/elearning/assessments.php',PHP_URL_PATH)
                    && $current_path===parse_url(BASE_URL.'/student/quizzes.php',PHP_URL_PATH))
                ||($role==='student' && $item_path===parse_url(BASE_URL.'/student/elearning/online-classes.php',PHP_URL_PATH)
                    && $current_path===parse_url(BASE_URL.'/student/course.php',PHP_URL_PATH)
                    && ($_GET['tab']??'')==='sessions')
            )&&(!isset($item[3])||$current_type===$item[3]);
        ?>
            <?php if($is_visible):?><li><a class="<?=$is_active?'active':''?>" href="<?=e(BASE_URL.$path)?>"><i class="bi <?=e($icon)?>"></i><?=e($label)?></a></li><?php endif;?>
        <?php endforeach; ?>
    </ul>
    <div class="sidebar-footer">
        <?php if($role==='student'&&$is_student_elearning_portal):?><div class="small text-white-50 mb-2"><?=e($profile_label)?></div><?php endif;?>
        <a href="<?= e(BASE_URL) ?>/logout.php"><i class="bi bi-box-arrow-right me-2"></i>Logout</a>
    </div>
</aside>
