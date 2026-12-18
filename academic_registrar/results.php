<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/../includes/db.php';
require_once __DIR__.'/../includes/helpers.php';
require_once __DIR__.'/../includes/auth.php';
require_once __DIR__.'/../includes/grading.php';
require_role('academic_registrar');

$status=$_GET['status']??'all';
$filters=['all','submitted','approved','returned','incomplete','published'];
if(!in_array($status,$filters,true)){$status='all';}
$where='';
$params=[];
if($status==='published'){
    $where=' WHERE r.published_at IS NOT NULL';
}elseif($status==='incomplete'){
    $where=' WHERE r.final_mark IS NULL';
}elseif($status!=='all'){
    $where=' WHERE r.status=?';
    $params[]=$status;
}

$rows=db_all(
    'SELECT r.*,e.student_id,s.registration_number,u.first_name,u.last_name,
            c.code,c.name,se.academic_year,se.name AS semester_name
     FROM results r
     JOIN enrolments e ON e.id=r.enrolment_id
     JOIN students s ON s.id=e.student_id
     JOIN users u ON u.id=s.user_id
     JOIN course_offerings co ON co.id=e.offering_id
     JOIN courses c ON c.id=co.course_id
     JOIN semesters se ON se.id=co.semester_id'.$where.'
     ORDER BY se.start_date DESC,c.code,u.last_name,u.first_name',
    $params
);
$summary=db_one(
    'SELECT COUNT(*) AS total,
            COALESCE(SUM(status="submitted"),0) AS submitted,
            COALESCE(SUM(status="approved"),0) AS approved,
            COALESCE(SUM(status="returned"),0) AS returned,
            COALESCE(SUM(final_mark IS NULL),0) AS incomplete,
            COALESCE(SUM(published_at IS NOT NULL),0) AS published
     FROM results'
);
$page_title='Final Results';
include __DIR__.'/../includes/header.php';
include __DIR__.'/../includes/sidebar.php';
?>
<main class="main-shell">
    <header class="topbar">
        <div class="d-flex align-items-center gap-2">
            <button class="btn d-lg-none" onclick="toggleSidebar()" aria-label="Open navigation"><i class="bi bi-list"></i></button>
            <strong>Final Results Management</strong>
        </div>
        <div class="user-chip"><div class="initials"><?=e($initials)?></div><strong><?=e($full_name)?></strong></div>
    </header>
    <div class="page-content registrar-results-page">
        <div class="registrar-results-heading">
            <div>
                <span class="registrar-results-eyebrow">ACADEMIC RECORDS</span>
                <h1>Final Results</h1>
                <p>Review approved grades, outstanding results and publication status.</p>
            </div>
            <div class="registrar-results-heading-icon" aria-hidden="true"><i class="bi bi-award"></i></div>
        </div>

        <section class="registrar-results-summary" aria-label="Result summary">
            <article class="card registrar-results-stat">
                <span class="registrar-results-stat-icon"><i class="bi bi-journals"></i></span>
                <div><small>Total records</small><strong><?=number_format((int)$summary['total'])?></strong></div>
            </article>
            <article class="card registrar-results-stat">
                <span class="registrar-results-stat-icon pending"><i class="bi bi-hourglass-split"></i></span>
                <div><small>Awaiting approval</small><strong><?=number_format((int)$summary['submitted'])?></strong></div>
            </article>
            <article class="card registrar-results-stat">
                <span class="registrar-results-stat-icon approved"><i class="bi bi-check2-circle"></i></span>
                <div><small>Approved</small><strong><?=number_format((int)$summary['approved'])?></strong></div>
            </article>
            <article class="card registrar-results-stat">
                <span class="registrar-results-stat-icon incomplete"><i class="bi bi-exclamation-circle"></i></span>
                <div><small>Incomplete</small><strong><?=number_format((int)$summary['incomplete'])?></strong></div>
            </article>
            <article class="card registrar-results-stat">
                <span class="registrar-results-stat-icon published"><i class="bi bi-send-check"></i></span>
                <div><small>Published</small><strong><?=number_format((int)$summary['published'])?></strong></div>
            </article>
        </section>

        <section class="card registrar-results-panel">
            <div class="registrar-results-panel-heading">
                <div>
                    <h2>Course results</h2>
                    <p>Filter records by their current academic workflow status.</p>
                </div>
                <span class="registrar-results-record-count"><?=number_format(count($rows))?> shown</span>
            </div>
            <nav class="registrar-results-filters" aria-label="Filter results">
                <?php
                $filter_labels=[
                    'all'=>'All results',
                    'submitted'=>'Awaiting approval',
                    'approved'=>'Approved',
                    'returned'=>'Returned',
                    'incomplete'=>'Incomplete',
                    'published'=>'Published',
                ];
                foreach($filter_labels as $filter=>$label):
                    $count=$filter==='all'?(int)$summary['total']:(int)$summary[$filter];
                ?>
                    <a class="<?=$status===$filter?'active':''?>" href="?status=<?=e($filter)?>" <?=$status===$filter?'aria-current="page"':''?>>
                        <?=e($label)?><span><?=$count?></span>
                    </a>
                <?php endforeach;?>
            </nav>
            <div class="table-responsive">
                <table class="table registrar-results-table">
                    <caption class="visually-hidden">Student course results and approval status</caption>
                    <thead><tr>
                        <th scope="col">Student</th>
                        <th scope="col">Course</th>
                        <th scope="col">Academic period</th>
                        <th scope="col">Final mark</th>
                        <th scope="col">Grade / points</th>
                        <th scope="col">Status</th>
                    </tr></thead>
                    <tbody>
                    <?php if(!$rows):?>
                        <tr><td colspan="6">
                            <div class="registrar-results-empty">
                                <span><i class="bi bi-clipboard2-data"></i></span>
                                <h3>No result records to show</h3>
                                <p><?= $status==='all'
                                    ? 'Results will appear here after they have been submitted for academic review.'
                                    : 'There are no results in this status. Choose another filter to view more records.' ?></p>
                                <?php if($status!=='all'):?><a href="?status=all">View all results</a><?php endif;?>
                            </div>
                        </td></tr>
                    <?php else:?>
                        <?php foreach($rows as $row):
                            $row_status=$row['published_at']?'published':($row['final_mark']===null?'incomplete':$row['status']);
                            $status_labels=[
                                'published'=>'Published',
                                'approved'=>'Approved',
                                'submitted'=>'Awaiting approval',
                                'returned'=>'Returned',
                                'provisional'=>'Provisional',
                                'incomplete'=>'Incomplete',
                            ];
                            $status_label=$status_labels[$row_status]??ucfirst($row_status);
                        ?>
                            <tr>
                                <td><strong><?=e($row['first_name'].' '.$row['last_name'])?></strong><small><?=e($row['registration_number'])?></small></td>
                                <td><span class="registrar-results-course-code"><?=e($row['code'])?></span><span class="registrar-results-course-name"><?=e($row['name'])?></span></td>
                                <td><?=e($row['academic_year'])?><small><?=e($row['semester_name'])?></small></td>
                                <td class="registrar-results-mark"><?=$row['final_mark']===null?'—':e(number_format((float)$row['final_mark'],2)).'<small> / 100</small>'?></td>
                                <td><?php if($row['grade']):?><span class="registrar-results-grade"><?=e($row['grade'])?></span><?php else:?>—<?php endif;?> <span class="registrar-results-points"><?=$row['grade_point']===null?'':e(number_format((float)$row['grade_point'],2)).' pts'?></span></td>
                                <td><span class="registrar-results-status <?=e($row_status)?>"><i class="bi <?=e($row_status==='published'?'bi-check-circle-fill':($row_status==='approved'?'bi-check-circle':($row_status==='returned'?'bi-arrow-counterclockwise':($row_status==='incomplete'?'bi-exclamation-circle':'bi-clock'))))?>"></i><?=e($status_label)?></span></td>
                            </tr>
                        <?php endforeach;?>
                    <?php endif;?>
                    </tbody>
                </table>
            </div>
        </section>
    </div>
</main>
<?php include __DIR__.'/../includes/footer.php'; ?>
