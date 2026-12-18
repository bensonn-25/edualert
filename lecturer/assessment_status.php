<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/../includes/db.php';
require_once __DIR__.'/../includes/helpers.php';
require_once __DIR__.'/../includes/auth.php';
require_role('lecturer');

$rows=db_all(
    'SELECT a.id AS assessment_id,a.offering_id,a.title,a.type,a.component_type,a.max_marks,
            COALESCE((SELECT ac.component_name FROM assessment_components ac
                      JOIN assessment_structures st ON st.id=ac.structure_id
                      WHERE st.offering_id=a.offering_id AND st.status="active"
                        AND ac.component_type=a.component_type
                      ORDER BY st.version_number DESC LIMIT 1),a.component_type) AS component_name,
            (SELECT ac.component_weight FROM assessment_components ac
             JOIN assessment_structures st ON st.id=ac.structure_id
             WHERE st.offering_id=a.offering_id AND st.status="active"
               AND ac.component_type=a.component_type
             ORDER BY st.version_number DESC LIMIT 1) AS component_weight,
            a.due_at,a.publication_status,c.code,c.name AS course_name,
            (SELECT ms.status FROM assessment_mark_sheets ms
             WHERE ms.assessment_id=a.id
             ORDER BY ms.version_number DESC,ms.id DESC LIMIT 1) AS sheet_status,
            (SELECT ms.version_number FROM assessment_mark_sheets ms
             WHERE ms.assessment_id=a.id
             ORDER BY ms.version_number DESC,ms.id DESC LIMIT 1) AS sheet_version,
            (SELECT ms.submitted_at FROM assessment_mark_sheets ms
             WHERE ms.assessment_id=a.id
             ORDER BY ms.version_number DESC,ms.id DESC LIMIT 1) AS sheet_submitted_at,
            (SELECT COUNT(*) FROM enrolments e
             WHERE e.offering_id=co.id AND e.status="enrolled") AS enrolled_count,
            (SELECT COUNT(*) FROM assessment_marks am
             WHERE am.assessment_id=a.id AND am.approval_status="published") AS published_mark_count
     FROM assessments a
     JOIN course_offerings co ON co.id=a.offering_id
     JOIN courses c ON c.id=co.course_id
     WHERE co.lecturer_id=? AND a.publication_status IN ("published","closed")
     ORDER BY co.id,a.due_at IS NULL,a.due_at,a.title',
    [(int)current_user()['id']]
);
$counts=['not_submitted'=>0,'submitted'=>0,'returned'=>0,'approved'=>0,'published'=>0];
foreach($rows as $row){
    $status=$row['sheet_status']??'not_submitted';
    if(isset($counts[$status]))$counts[$status]++;
}
$history=db_all(
    'SELECT ms.id,ms.assessment_id,ms.version_number,ms.status,ms.submitted_at,ms.reviewed_at,
            ms.published_at,ms.review_comment,a.title,c.code,
            reviewer.first_name AS reviewer_first,reviewer.last_name AS reviewer_last
     FROM assessment_mark_sheets ms
     JOIN assessments a ON a.id=ms.assessment_id
     JOIN course_offerings co ON co.id=a.offering_id
     JOIN courses c ON c.id=co.course_id
     LEFT JOIN users reviewer ON reviewer.id=ms.reviewed_by
     WHERE co.lecturer_id=?
     ORDER BY ms.submitted_at DESC,ms.id DESC
     LIMIT 100',
    [(int)current_user()['id']]
);
$page_title='Assessment Status';
include __DIR__.'/../includes/header.php';
include __DIR__.'/../includes/sidebar.php';
?>
<main class="main-shell">
    <header class="topbar"><div class="d-flex align-items-center gap-2"><button class="btn d-lg-none" onclick="toggleSidebar()"><i class="bi bi-list"></i></button><strong><?=e($page_title)?></strong></div><div class="user-chip"><div class="initials"><?=e($initials)?></div><strong><?=e($full_name)?></strong></div></header>
    <div class="page-content lecturer-dashboard">
        <div class="lecturer-dashboard-heading"><div><h1 class="h3 mb-1">Assessment Status</h1><p class="text-muted mb-0">Track mark-sheet submission, approval, and publication across your assigned courses.</p></div><a class="btn btn-maroon" href="<?=e(BASE_URL.'/lecturer/marks.php')?>"><i class="bi bi-pencil-square me-1"></i>Submit Marks</a></div>
        <div class="row g-3 mb-4">
            <?php foreach([
                ['Published',$counts['published'],'bi-check-circle'],
                ['Awaiting Approval',$counts['submitted'],'bi-hourglass-split'],
                ['Returned',$counts['returned'],'bi-arrow-counterclockwise'],
                ['Not Submitted',$counts['not_submitted'],'bi-pencil-square'],
            ] as [$label,$value,$icon]): ?>
                <div class="col-sm-6 col-xl-3"><div class="card lecturer-stat-card"><span class="lecturer-stat-icon"><i class="bi <?=e($icon)?>"></i></span><div><small><?=e($label)?></small><strong><?=number_format($value)?></strong></div></div></div>
            <?php endforeach; ?>
        </div>
        <section class="card lecturer-panel">
            <div class="lecturer-panel-heading"><h2 class="h6 mb-0">Mark-sheet Status by Assessment</h2><a href="<?=e(BASE_URL.'/lecturer/dashboard.php')?>"><i class="bi bi-arrow-left me-1"></i>Dashboard</a></div>
            <?php if(!$rows): ?><div class="lecturer-empty"><i class="bi bi-clipboard2-x"></i><span>No published assessments are available in your assigned course offerings.</span></div><?php else: ?>
                <div class="table-responsive p-3"><table class="table lecturer-dashboard-table align-middle mb-0">
                    <thead><tr><th>Course</th><th>Assessment</th><th>Component</th><th>Students</th><th>Published marks</th><th>Latest sheet</th><th>Submitted</th><th></th></tr></thead>
                    <tbody><?php foreach($rows as $row):
                        $status=$row['sheet_status']??'not_submitted';
                    ?><tr>
                        <td><strong><?=e($row['code'])?></strong><small class="d-block text-muted"><?=e($row['course_name'])?></small></td>
                        <td><?=e($row['title'])?><small class="d-block text-muted"><?=e(ucfirst($row['type']))?> · max <?=e($row['max_marks'])?></small></td>
                        <td><?=e($row['component_name'])?><?= $row['component_weight']!==null?' · '.e(number_format((float)$row['component_weight'],2)).'%':''?></td>
                        <td><?=number_format((int)$row['enrolled_count'])?></td>
                        <td><?=number_format((int)$row['published_mark_count'])?></td>
                        <td><span class="lecturer-status-pill <?=e($status)?>"><?=e(ucfirst(str_replace('_',' ',$status)))?><?php if($row['sheet_version']):?> · v<?=e($row['sheet_version'])?><?php endif;?></span></td>
                        <td><?=e($row['sheet_submitted_at']?date('d M Y',strtotime($row['sheet_submitted_at'])):'—')?></td>
                        <td><a class="btn btn-sm btn-outline-secondary" href="<?=e(BASE_URL.'/lecturer/marks.php?offering_id='.(int)$row['offering_id'].'&assessment_id='.(int)$row['assessment_id'])?>">View</a></td>
                    </tr><?php endforeach;?></tbody>
                </table></div>
            <?php endif; ?>
        </section>
        <section class="card lecturer-panel mt-4">
            <div class="lecturer-panel-heading"><h2 class="h6 mb-0">Submission and Decision History</h2><span class="lecturer-panel-count"><?=number_format(count($history))?></span></div>
            <?php if(!$history):?><div class="lecturer-empty"><i class="bi bi-clock-history"></i><span>No mark sheets have been submitted yet.</span></div><?php else:?>
                <div class="table-responsive p-3"><table class="table lecturer-dashboard-table align-middle mb-0">
                    <thead><tr><th>Assessment</th><th>Version</th><th>Submitted</th><th>Status</th><th>Reviewed by</th><th>Decision date</th><th>Comment</th></tr></thead>
                    <tbody><?php foreach($history as $item):?><tr>
                        <td><?=e($item['code'].' · '.$item['title'])?></td>
                        <td>v<?=e($item['version_number'])?></td>
                        <td><?=e(date('d M Y, H:i',strtotime($item['submitted_at'])))?></td>
                        <td><span class="lecturer-status-pill <?=e($item['status']==='published'?'published':($item['status']==='returned'?'returned':'submitted'))?>"><?=e($item['status']==='submitted'?'Under review':ucfirst($item['status']))?></span></td>
                        <td><?=$item['reviewer_first']?e($item['reviewer_first'].' '.$item['reviewer_last']):'—'?></td>
                        <td><?=e($item['reviewed_at']?date('d M Y, H:i',strtotime($item['reviewed_at'])):'—')?></td>
                        <td><?=e($item['review_comment']??'—')?></td>
                    </tr><?php endforeach;?></tbody>
                </table></div>
            <?php endif;?>
        </section>
        <div class="lecturer-notice mt-3"><i class="bi bi-info-circle"></i><span>Pending, missed, excused, and exempted assessment statuses are tracked separately. Unconfirmed missing work must not be recorded as zero.</span></div>
    </div>
<?php include __DIR__.'/../includes/footer.php'; ?>
