<?php
$role = $_SESSION['role'] ?? 'student';
$current_path=parse_url($_SERVER['REQUEST_URI']??'',PHP_URL_PATH)?:'';
$current_type=$_GET['type']??'all';
$menus = [
    'student' => [['Dashboard','/student/dashboard.php','bi-grid'],['E-learning Centre','/student/elearning/index.php','bi-mortarboard'],['Quizzes','/student/quizzes.php','bi-ui-checks'],['My Risk','/student/risk.php','bi-graph-up-arrow'],['My Courses','/student/courses.php','bi-journal-bookmark'],['Course Enrolment','/student/enrolment.php','bi-journal-plus'],['My Retakes','/student/retakes.php','bi-arrow-repeat'],['Assignments','/student/assignments.php','bi-file-earmark-text'],['Results','/student/results.php','bi-bar-chart'],['Time Tables','/student/timetable.php','bi-calendar3'],['Registration','/student/registration.php','bi-card-checklist'],['Interventions','/student/interventions.php','bi-heart-pulse'],['Calendar','/student/calendar.php','bi-calendar-event'],['Inbox','/student/inbox.php','bi-envelope'],['Settings','/student/settings.php','bi-gear'],['Help & Support','/student/help.php','bi-question-circle']],
    'lecturer' => [
        ['Dashboard','/lecturer/dashboard.php','bi-grid'],
        ['My Courses','/lecturer/offerings.php','bi-journal-bookmark'],
        ['Course Students','/lecturer/course_students.php','bi-people'],
        ['Configure Assessment','/lecturer/assessment_structure.php','bi-sliders'],
        ['Assessments','/lecturer/assessments.php?type=all','bi-card-list','all'],
        ['Assignments','/lecturer/assignments.php','bi-file-earmark-text'],
        ['Quizzes','/lecturer/quizzes.php','bi-ui-checks'],
        ['Tests','/lecturer/assessments.php?type=test','bi-journal-text','test'],
        ['Practical Assessments','/lecturer/assessments.php?type=practical','bi-tools','practical'],
        ['Examinations','/lecturer/assessments.php?type=exam','bi-pencil-square','exam'],
        ['Course Materials','/lecturer/materials.php','bi-folder'],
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
    'admin' => [['Dashboard','/admin/dashboard.php','bi-grid'],['Users','/admin/users.php','bi-people'],['Academic Structure','/admin/structure.php','bi-building'],['Course Offerings','/admin/offerings.php','bi-journals'],['Learning Materials','/admin/materials.php','bi-folder'],['Assessment Approvals','/admin/approvals.php','bi-clipboard-check'],['Marks Management','/admin/marks.php','bi-pencil-square'],['Final Results','/admin/results.php','bi-card-checklist'],['Retake Management','/admin/retakes.php','bi-arrow-repeat'],['Grading Scales','/admin/grading.php','bi-clipboard-check'],['Risk Settings','/admin/risk_settings.php','bi-sliders'],['Data Import','/admin/import.php','bi-upload'],['Reports','/admin/reports.php','bi-bar-chart'],['Audit Log','/admin/audit.php','bi-list-check']],
];
$profile = $current_user;
if($role==='admin'&&(int)($profile['can_approve_marks']??0)!==1){
    $menus['admin']=array_values(array_filter(
        $menus['admin'],
        static fn(array $item):bool=>$item[1]!=='/admin/approvals.php'
    ));
}
if ($role==='admin'&&(int)($profile['can_authorize_retakes']??0)!==1) {
    $menus['admin']=array_values(array_filter(
        $menus['admin'],
        static fn(array $item):bool=>$item[1]!=='/admin/retakes.php'
    ));
}
if ($role === 'student') {
    $student_profile = current_student();
    $profile_label = $student_profile['registration_number'] ?? '';
} elseif ($role === 'lecturer') {
    $profile_label = 'Lecturer Portal';
} else {
    $profile_label = ucfirst($role);
}
?>
<aside class="sidebar" id="sidebar">
    <div class="sidebar-profile">
        <img class="sidebar-avatar" src="<?=e(profile_picture_src($current_user))?>" alt="<?=e($full_name)?> profile picture">
        <div class="fw-bold mt-2 text-uppercase"><?= e($full_name) ?></div>
        <small><?= e($profile_label) ?></small>
    </div>
    <ul class="sidebar-menu">
        <?php foreach ($menus[$role] as $item):
            [$label,$path,$icon]=$item;
            $item_path=parse_url(BASE_URL.explode('?',(string)$path)[0],PHP_URL_PATH);
            $is_active=(
                $current_path===$item_path
                ||($role==='student'
                    &&$item_path===parse_url(BASE_URL.'/student/elearning/index.php',PHP_URL_PATH)
                    &&str_starts_with($current_path,rtrim(dirname($item_path),'/').'/'))
            )&&(!isset($item[3])||$current_type===$item[3]);
        ?>
            <li><a class="<?=$is_active?'active':''?>" href="<?=e(BASE_URL.$path)?>"><i class="bi <?=e($icon)?>"></i><?=e($label)?></a></li>
        <?php endforeach; ?>
    </ul>
    <div class="sidebar-footer"><a href="<?= e(BASE_URL) ?>/logout.php"><i class="bi bi-box-arrow-right me-2"></i>Logout</a></div>
</aside>
