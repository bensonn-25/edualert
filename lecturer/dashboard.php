<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/auth.php';
require_role('lecturer');

$lecturer_id=(int)current_user()['id'];
$course_count=(int)db_one(
    'SELECT COUNT(*) AS total FROM course_offerings WHERE lecturer_id=?',
    [$lecturer_id]
)['total'];
$assessment_rows=db_all(
    'SELECT a.id,a.offering_id,a.title,a.type,c.code,
            (SELECT ms.status FROM assessment_mark_sheets ms
             WHERE ms.assessment_id=a.id
             ORDER BY ms.version_number DESC,ms.id DESC LIMIT 1) AS sheet_status
     FROM assessments a
     JOIN course_offerings co ON co.id=a.offering_id
     JOIN courses c ON c.id=co.course_id
     WHERE co.lecturer_id=? AND a.publication_status IN ("published","closed")
     ORDER BY co.id,a.due_at IS NULL,a.due_at,a.title',
    [$lecturer_id]
);

$pending_mark_count=0;
$awaiting_approval_count=0;
foreach($assessment_rows as $row){
    if(in_array($row['sheet_status'],['submitted','approved','published'],true)){
        if($row['sheet_status']==='submitted'){
            $awaiting_approval_count++;
        }
    }else{
        $pending_mark_count++;
    }
}
$awaiting_approval_count+=(int)db_one(
    'SELECT COUNT(*) AS total
     FROM results r
     JOIN enrolments e ON e.id=r.enrolment_id
     JOIN course_offerings co ON co.id=e.offering_id
     WHERE co.lecturer_id=? AND r.status="submitted"',
    [$lecturer_id]
)['total'];
$pending_correction_count=(int)db_one(
    'SELECT COUNT(*) AS total
     FROM assessment_mark_correction_requests cr
     JOIN assessment_marks am ON am.id=cr.assessment_mark_id
     JOIN assessments a ON a.id=am.assessment_id
     JOIN course_offerings co ON co.id=a.offering_id
     WHERE co.lecturer_id=? AND cr.status="pending"',
    [$lecturer_id]
)['total'];
$awaiting_approval_count+=$pending_correction_count;

$pending_items=db_all(
    'SELECT ms.id AS sheet_id,ms.status,ms.submitted_at,a.id AS assessment_id,a.title,
            c.code,c.name AS course_name,co.id AS offering_id
     FROM assessment_mark_sheets ms
     JOIN assessments a ON a.id=ms.assessment_id
     JOIN course_offerings co ON co.id=a.offering_id
     JOIN courses c ON c.id=co.course_id
     WHERE co.lecturer_id=? AND ms.status IN ("submitted","returned")
       AND ms.version_number=(
           SELECT MAX(latest.version_number)
           FROM assessment_mark_sheets latest
           WHERE latest.assessment_id=ms.assessment_id
       )
     ORDER BY FIELD(ms.status,"submitted","returned"),ms.submitted_at DESC
     LIMIT 5',
    [$lecturer_id]
);
$pending_corrections=db_all(
    'SELECT cr.id,cr.request_reason,cr.created_at,a.id AS assessment_id,a.title,
            c.code,co.id AS offering_id,s.student_number
     FROM assessment_mark_correction_requests cr
     JOIN assessment_marks am ON am.id=cr.assessment_mark_id
     JOIN assessments a ON a.id=am.assessment_id
     JOIN course_offerings co ON co.id=a.offering_id
     JOIN courses c ON c.id=co.course_id
     JOIN enrolments e ON e.id=am.enrolment_id
     JOIN students s ON s.id=e.student_id
     WHERE co.lecturer_id=? AND cr.status="pending"
     ORDER BY cr.created_at DESC
     LIMIT 3',
    [$lecturer_id]
);

$page_title='Lecturer Dashboard';
include __DIR__ . '/../includes/header.php';
include __DIR__ . '/../includes/sidebar.php';
?>
<main class="main-shell">
    <header class="topbar">
        <div class="d-flex align-items-center gap-2">
            <button class="btn d-lg-none" onclick="toggleSidebar()"><i class="bi bi-list"></i></button>
            <strong><?=e($page_title)?></strong>
        </div>
        <div class="user-chip"><div class="initials"><?=e($initials)?></div><strong><?=e($full_name)?></strong></div>
    </header>
    <div class="page-content lecturer-dashboard">
        <div class="lecturer-dashboard-heading">
            <div>
                <h1 class="h3 mb-1">Overview</h1>
                <p class="text-muted mb-0">Manage assessments, submit marks and track course progress.</p>
            </div>
            <a class="btn btn-maroon" href="<?=e(BASE_URL.'/lecturer/marks.php')?>"><i class="bi bi-pencil-square me-1"></i>Submit Marks</a>
        </div>

        <?php if(!empty($_SESSION['flash'])){$flash=$_SESSION['flash'];unset($_SESSION['flash']);?><div class="alert alert-<?=e($flash['type'])?>"><?=e($flash['message'])?></div><?php }?>

        <div class="row g-3 mb-4">
            <div class="col-sm-6 col-xl-4">
                <div class="card lecturer-stat-card">
                    <span class="lecturer-stat-icon"><i class="bi bi-journals"></i></span>
                    <div><small>My Courses</small><strong><?=number_format($course_count)?></strong></div>
                </div>
            </div>
            <div class="col-sm-6 col-xl-4">
                <div class="card lecturer-stat-card">
                    <span class="lecturer-stat-icon"><i class="bi bi-clipboard2-check"></i></span>
                    <div><small>Pending Mark Submissions</small><strong><?=number_format($pending_mark_count)?></strong></div>
                </div>
            </div>
            <div class="col-sm-6 col-xl-4">
                <div class="card lecturer-stat-card">
                    <span class="lecturer-stat-icon"><i class="bi bi-hourglass-split"></i></span>
                    <div><small>Awaiting Approval</small><strong><?=number_format($awaiting_approval_count)?></strong></div>
                </div>
            </div>
        </div>

        <div class="row g-3">
            <div class="col-xl-8">
                <section class="card lecturer-panel h-100">
                    <div class="lecturer-panel-heading">
                        <h2 class="h6 mb-0">Assessment Overview</h2>
                        <a href="<?=e(BASE_URL.'/lecturer/assessment_status.php')?>">View all <i class="bi bi-arrow-right"></i></a>
                    </div>
                    <div class="lecturer-panel-body">
                        <?php if(!$assessment_rows): ?>
                            <div class="lecturer-empty"><i class="bi bi-clipboard2-check"></i><span>No published assessments yet. Configure and publish assessments for your courses to see their status here.</span></div>
                        <?php else: ?>
                            <div class="table-responsive">
                                <table class="table table-sm lecturer-dashboard-table align-middle mb-0">
                                    <thead><tr><th>Course</th><th>Assessment</th><th>Status</th><th class="text-end">Action</th></tr></thead>
                                    <tbody>
                                    <?php foreach(array_slice($assessment_rows,0,5) as $row):
                                        $status=$row['sheet_status']??'not_submitted';
                                        $status_label=str_replace('_',' ',$status);
                                    ?>
                                        <tr>
                                            <td><?=e($row['code'])?></td>
                                            <td><?=e($row['title'])?></td>
                                            <td><span class="lecturer-status-pill <?=e($status)?>"><?=e(ucfirst($status_label))?></span></td>
                                            <td class="text-end"><a class="btn btn-sm <?=$status==='not_submitted'||$status==='returned'?'btn-maroon':'btn-outline-secondary'?>" href="<?=e(BASE_URL.'/lecturer/marks.php?offering_id='.(int)$row['offering_id'].'&assessment_id='.(int)$row['id'])?>"><?=$status==='not_submitted'?'Enter marks':($status==='returned'?'Review':'View')?></a></td>
                                        </tr>
                                    <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        <?php endif; ?>
                    </div>
                </section>
            </div>
            <div class="col-xl-4">
                <section class="card lecturer-panel h-100">
                    <div class="lecturer-panel-heading">
                        <h2 class="h6 mb-0">Pending Items</h2>
                        <span class="lecturer-panel-count"><?=number_format(count($pending_items)+count($pending_corrections))?></span>
                    </div>
                    <div class="lecturer-panel-body">
                        <?php if(!$pending_items&&!$pending_corrections): ?>
                            <div class="lecturer-empty"><i class="bi bi-inbox"></i><span>Nothing needs your attention right now.</span></div>
                        <?php else: ?>
                            <?php foreach($pending_items as $item): ?>
                                <article class="lecturer-pending-item">
                                    <span class="lecturer-pending-icon"><i class="bi <?=$item['status']==='returned'?'bi-arrow-counterclockwise':'bi-clock-history'?>"></i></span>
                                    <div>
                                        <strong><?=e($item['code'].' · '.$item['title'])?></strong>
                                        <span><?=e($item['status']==='returned'?'Returned for correction':'Submitted and awaiting academic approval')?></span>
                                        <a href="<?=e(BASE_URL.'/lecturer/marks.php?offering_id='.(int)$item['offering_id'].'&assessment_id='.(int)$item['assessment_id'])?>"><?=$item['status']==='returned'?'Review returned marks':'View details'?></a>
                                    </div>
                                </article>
                            <?php endforeach; ?>
                            <?php foreach($pending_corrections as $correction): ?>
                                <article class="lecturer-pending-item">
                                    <span class="lecturer-pending-icon"><i class="bi bi-arrow-repeat"></i></span>
                                    <div>
                                        <strong><?=e($correction['code'].' · '.$correction['title'])?></strong>
                                        <span>Correction request for <?=e($correction['student_number'])?> is awaiting academic approval</span>
                                        <a href="<?=e(BASE_URL.'/lecturer/mark_corrections.php')?>">View correction request</a>
                                    </div>
                                </article>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </div>
                </section>
            </div>
        </div>
    </div>
<?php include __DIR__ . '/../includes/footer.php'; ?>
