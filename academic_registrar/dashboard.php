<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/../includes/db.php';
require_once __DIR__.'/../includes/helpers.php';
require_once __DIR__.'/../includes/auth.php';
require_role('academic_registrar');
$current_semester=db_one('SELECT id,academic_year,name FROM semesters WHERE is_current=1 LIMIT 1');
$active_students=(int)db_one('SELECT COUNT(*) AS count FROM students WHERE study_status="active"')['count'];
$active_enrolments=$current_semester
    ?(int)db_one(
        'SELECT COUNT(*) AS count FROM enrolments e
         JOIN course_offerings co ON co.id=e.offering_id
         WHERE e.status="enrolled" AND co.semester_id=?',
        [(int)$current_semester['id']]
    )['count']
    :0;
$pending_retakes=(int)db_one('SELECT COUNT(*) AS count FROM retake_records WHERE authorization_status="pending_review"')['count'];
$pending_marks=(int)db_one('SELECT COUNT(*) AS count FROM assessment_mark_sheets WHERE status="submitted"')['count'];
$incomplete=(int)db_one('SELECT COUNT(*) AS count FROM results WHERE status!="approved" OR final_mark IS NULL')['count'];
$published=(int)db_one('SELECT COUNT(*) AS count FROM results WHERE published_at IS NOT NULL')['count'];
$recent=db_all(
    'SELECT a.action,a.details,a.created_at,u.first_name,u.last_name
     FROM audit_logs a LEFT JOIN users u ON u.id=a.user_id
     ORDER BY a.created_at DESC LIMIT 8',
    []
);
$page_title='Academic Registrar Dashboard';
include __DIR__.'/../includes/header.php';
include __DIR__.'/../includes/sidebar.php';
?>
<main class="main-shell">
    <header class="topbar registrar-topbar">
        <div class="d-flex align-items-center gap-2">
            <button class="btn d-lg-none" type="button" aria-label="Open navigation" onclick="toggleSidebar()"><i class="bi bi-list"></i></button>
            <div class="registrar-topbar-brand">
                <span class="registrar-brand-icon"><i class="bi bi-building-check" aria-hidden="true"></i></span>
                <div><strong>Academic Registry</strong><small>Operations overview</small></div>
            </div>
        </div>
        <div class="registrar-user">
            <img src="<?=e(profile_picture_src($current_user))?>" alt="" class="registrar-user-avatar">
            <div><strong><?=e($full_name)?></strong><small>Academic Registrar</small></div>
        </div>
    </header>

    <div class="page-content registrar-dashboard">
        <section class="registrar-welcome" aria-labelledby="registrar-welcome-title">
            <div>
                <span class="registrar-eyebrow">ACADEMIC REGISTRY · CONTROL CENTER</span>
                <h1 id="registrar-welcome-title">Welcome back, <?=e($full_name)?></h1>
                <p>Monitor student records, enrolment activity, marks, and results from one place.</p>
                <div class="registrar-welcome-actions">
                    <a class="btn btn-light" href="<?=e(BASE_URL.'/academic_registrar/students.php')?>"><i class="bi bi-person-vcard me-2" aria-hidden="true"></i>Student records</a>
                    <a class="btn registrar-welcome-secondary" href="<?=e(BASE_URL.'/academic_registrar/enrolment_periods.php')?>"><i class="bi bi-calendar2-check me-2" aria-hidden="true"></i>Manage enrolment</a>
                </div>
            </div>
            <div class="registrar-date">
                <span><i class="bi bi-calendar-range me-2" aria-hidden="true"></i>Current academic period</span>
                <strong><?=e($current_semester['name']??'Not set')?></strong>
                <small><?=e($current_semester['academic_year']??'No active semester selected')?></small>
            </div>
        </section>

        <section class="registrar-metrics" aria-label="Academic overview">
            <a class="card registrar-metric" href="<?=e(BASE_URL.'/academic_registrar/students.php')?>">
                <span class="registrar-metric-icon"><i class="bi bi-people" aria-hidden="true"></i></span>
                <span class="registrar-metric-content"><small>Active students</small><strong><?=number_format($active_students)?></strong><span>View student records <i class="bi bi-arrow-up-right" aria-hidden="true"></i></span></span>
            </a>
            <a class="card registrar-metric" href="<?=e(BASE_URL.'/academic_registrar/registration.php')?>">
                <span class="registrar-metric-icon"><i class="bi bi-journal-check" aria-hidden="true"></i></span>
                <span class="registrar-metric-content"><small>Current semester enrolments</small><strong><?=number_format($active_enrolments)?></strong><span>Course registration <i class="bi bi-arrow-up-right" aria-hidden="true"></i></span></span>
            </a>
            <a class="card registrar-metric" href="<?=e(BASE_URL.'/academic_registrar/marks.php')?>">
                <span class="registrar-metric-icon needs-attention"><i class="bi bi-clipboard-check" aria-hidden="true"></i></span>
                <span class="registrar-metric-content"><small>Marks awaiting review</small><strong><?=number_format($pending_marks)?></strong><span>Open marks approval <i class="bi bi-arrow-up-right" aria-hidden="true"></i></span></span>
            </a>
            <a class="card registrar-metric" href="<?=e(BASE_URL.'/academic_registrar/results.php')?>">
                <span class="registrar-metric-icon needs-attention"><i class="bi bi-exclamation-circle" aria-hidden="true"></i></span>
                <span class="registrar-metric-content"><small>Incomplete results</small><strong><?=number_format($incomplete)?></strong><span>Review final results <i class="bi bi-arrow-up-right" aria-hidden="true"></i></span></span>
            </a>
        </section>

        <div class="registrar-content-grid">
            <section class="card registrar-panel" aria-labelledby="registrar-priority-title">
                <div class="registrar-panel-heading">
                    <div><span class="registrar-section-label">ACTION REQUIRED</span><h2 id="registrar-priority-title">Priority queue</h2><p>Items that may need your review.</p></div>
                    <span class="registrar-panel-icon"><i class="bi bi-inboxes" aria-hidden="true"></i></span>
                </div>
                <div class="registrar-priority-list">
                    <a class="registrar-priority-item" href="<?=e(BASE_URL.'/academic_registrar/marks.php')?>">
                        <span class="registrar-priority-icon"><i class="bi bi-clipboard-check" aria-hidden="true"></i></span>
                        <span class="registrar-priority-copy"><strong>Submitted marks</strong><small>Mark sheets waiting for approval</small></span>
                        <span class="registrar-count <?=$pending_marks===0?'clear':''?>"><?=number_format($pending_marks)?></span>
                        <i class="bi bi-chevron-right registrar-priority-arrow" aria-hidden="true"></i>
                    </a>
                    <a class="registrar-priority-item" href="<?=e(BASE_URL.'/academic_registrar/results.php')?>">
                        <span class="registrar-priority-icon"><i class="bi bi-bar-chart-line" aria-hidden="true"></i></span>
                        <span class="registrar-priority-copy"><strong>Incomplete results</strong><small>Results requiring completion or approval</small></span>
                        <span class="registrar-count <?=$incomplete===0?'clear':''?>"><?=number_format($incomplete)?></span>
                        <i class="bi bi-chevron-right registrar-priority-arrow" aria-hidden="true"></i>
                    </a>
                    <a class="registrar-priority-item" href="<?=e(BASE_URL.'/academic_registrar/retakes.php?status=pending')?>">
                        <span class="registrar-priority-icon"><i class="bi bi-arrow-repeat" aria-hidden="true"></i></span>
                        <span class="registrar-priority-copy"><strong>Retake reviews</strong><small>Requests awaiting authorization</small></span>
                        <span class="registrar-count <?=$pending_retakes===0?'clear':''?>"><?=number_format($pending_retakes)?></span>
                        <i class="bi bi-chevron-right registrar-priority-arrow" aria-hidden="true"></i>
                    </a>
                </div>
                <div class="registrar-published">
                    <span class="registrar-published-icon"><i class="bi bi-send-check" aria-hidden="true"></i></span>
                    <span class="registrar-published-total"><small>Results published</small><strong><?=number_format($published)?></strong></span>
                    <a href="<?=e(BASE_URL.'/academic_registrar/publication.php')?>">Manage publication <i class="bi bi-arrow-right ms-1" aria-hidden="true"></i></a>
                </div>
            </section>

            <section class="card registrar-panel" aria-labelledby="registrar-operations-title">
                <div class="registrar-panel-heading">
                    <div><span class="registrar-section-label">SHORTCUTS</span><h2 id="registrar-operations-title">Academic operations</h2><p>Go directly to common tasks.</p></div>
                </div>
                <div class="registrar-shortcuts">
                    <a href="<?=e(BASE_URL.'/academic_registrar/registration.php')?>"><i class="bi bi-card-checklist" aria-hidden="true"></i><span><strong>Course registration</strong><small>Review student enrolments</small></span><i class="bi bi-arrow-up-right" aria-hidden="true"></i></a>
                    <a href="<?=e(BASE_URL.'/academic_registrar/enrolment_periods.php')?>"><i class="bi bi-calendar2-check" aria-hidden="true"></i><span><strong>Enrolment periods</strong><small>Set dates and credit limits</small></span><i class="bi bi-arrow-up-right" aria-hidden="true"></i></a>
                    <a href="<?=e(BASE_URL.'/academic_registrar/progression.php')?>"><i class="bi bi-mortarboard" aria-hidden="true"></i><span><strong>Academic progression</strong><small>Review student progression</small></span><i class="bi bi-arrow-up-right" aria-hidden="true"></i></a>
                    <a href="<?=e(BASE_URL.'/academic_registrar/reports.php')?>"><i class="bi bi-file-earmark-bar-graph" aria-hidden="true"></i><span><strong>Academic reports</strong><small>Explore academic summaries</small></span><i class="bi bi-arrow-up-right" aria-hidden="true"></i></a>
                </div>
            </section>
        </div>

        <section class="card registrar-panel registrar-activity" aria-labelledby="registrar-activity-title">
            <div class="registrar-panel-heading">
                <div><span class="registrar-section-label">AUDIT TRAIL</span><h2 id="registrar-activity-title">Recent academic activity</h2><p>Latest actions recorded across the portal.</p></div>
            </div>
            <?php if($recent):?>
                <div class="table-responsive">
                    <table class="table registrar-activity-table align-middle mb-0">
                        <thead><tr><th scope="col">Activity</th><th scope="col">Details</th><th scope="col">Performed by</th><th scope="col">Date and time</th></tr></thead>
                        <tbody>
                            <?php foreach($recent as $row):?>
                                <tr>
                                    <td><span class="registrar-activity-name"><i class="bi bi-dot" aria-hidden="true"></i><?=e(ucwords(str_replace('_',' ',$row['action'])))?></span></td>
                                    <td><?=e($row['details']??'—')?></td>
                                    <td><?=e(trim(($row['first_name']??'').' '.($row['last_name']??''))?:'System')?></td>
                                    <td class="registrar-activity-date"><?=e(date('d M Y H:i',strtotime($row['created_at'])))?></td>
                                </tr>
                            <?php endforeach;?>
                        </tbody>
                    </table>
                </div>
            <?php else:?>
                <div class="registrar-activity-empty"><i class="bi bi-clock-history" aria-hidden="true"></i><strong>No recent activity</strong><span>Academic actions will appear here as they are recorded.</span></div>
            <?php endif;?>
        </section>
    </div>
</main>
<?php include __DIR__.'/../includes/footer.php'; ?>
