<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/auth.php';
require_role('admin');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_check()) {
        flash('danger', 'Invalid CSRF token.');
    } elseif (($_POST['action'] ?? '') === 'toggle_restriction') {
        $material_id = (int) ($_POST['material_id'] ?? 0);
        $material = db_one('SELECT id,title,is_restricted FROM materials WHERE id=?', [$material_id]);
        if (!$material) {
            flash('danger', 'Learning material not found.');
        } else {
            $restricted = (int) !((int) $material['is_restricted']);
            $pdo = db();
            try {
                $pdo->beginTransaction();
                db_run('UPDATE materials SET is_restricted=? WHERE id=?', [$restricted, $material_id]);
                audit_log(
                    (int) current_user()['id'],
                    'material_access_restricted',
                    ($restricted ? 'Restricted access to ' : 'Restored access to ') . 'material ' . $material_id . ': ' . $material['title']
                );
                $pdo->commit();
                flash('success', $restricted ? 'Student access to the material is restricted.' : 'Material access restored.');
            } catch (Throwable $error) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log($error->getMessage());
                flash('danger', 'The material access restriction could not be saved.');
            }
        }
    } elseif (($_POST['action'] ?? '') === 'review_report') {
        $report_id = (int) ($_POST['report_id'] ?? 0);
        $decision = is_string($_POST['decision'] ?? null) ? $_POST['decision'] : '';
        $review_note = is_string($_POST['review_note'] ?? null) ? trim($_POST['review_note']) : '';
        $report = db_one('SELECT id FROM material_reports WHERE id=? AND status="pending"', [$report_id]);
        if (!$report || !in_array($decision, ['reviewed', 'dismissed'], true) || strlen($review_note) > 500) {
            flash('danger', 'Choose a pending report and a valid review decision.');
        } else {
            $pdo = db();
            try {
                $pdo->beginTransaction();
                db_run(
                    'UPDATE material_reports SET status=?,reviewed_by=?,reviewed_at=NOW(),review_note=? WHERE id=?',
                    [$decision, (int) current_user()['id'], $review_note ?: null, $report_id]
                );
                audit_log((int) current_user()['id'], 'material_report_reviewed', 'Reviewed material report ' . $report_id . ' as ' . $decision);
                $pdo->commit();
                flash('success', 'Material report reviewed.');
            } catch (Throwable $error) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log($error->getMessage());
                flash('danger', 'The material report review could not be saved.');
            }
        }
    } else {
        flash('danger', 'Choose a valid learning material action.');
    }
    redirect('/admin/materials.php');
}

$search = trim(is_string($_GET['q'] ?? null) ? $_GET['q'] : '');
$status = is_string($_GET['status'] ?? null) ? $_GET['status'] : 'all';
$statuses = ['all', 'draft', 'published', 'scheduled', 'archived', 'restricted'];
if (!in_array($status, $statuses, true)) {
    $status = 'all';
}
$where = [];
$params = [];
if ($search !== '') {
    $where[] = '(m.title LIKE ? OR c.code LIKE ? OR c.name LIKE ? OR u.first_name LIKE ? OR u.last_name LIKE ?)';
    $term = '%' . $search . '%';
    array_push($params, $term, $term, $term, $term, $term);
}
if ($status === 'restricted') {
    $where[] = 'm.is_restricted=1';
} elseif ($status !== 'all') {
    $where[] = 'm.publication_status=?';
    $params[] = $status;
}
$where_sql = $where ? 'WHERE ' . implode(' AND ', $where) : '';
$materials = db_all(
    'SELECT m.*,c.code,c.name AS course_name,se.academic_year,se.name AS semester_name,
            u.first_name AS lecturer_first_name,u.last_name AS lecturer_last_name,t.title AS topic_title
     FROM materials m
     JOIN course_offerings co ON co.id=m.offering_id
     JOIN courses c ON c.id=co.course_id
     JOIN semesters se ON se.id=co.semester_id
     JOIN users u ON u.id=co.lecturer_id
     LEFT JOIN course_topics t ON t.id=m.topic_id
     ' . $where_sql . '
     ORDER BY m.uploaded_at DESC,m.id DESC
     LIMIT 200',
    $params
);
$reports = db_all(
    'SELECT mr.*,m.title AS material_title,c.code,c.name AS course_name,
            reporter.first_name AS reporter_first_name,reporter.last_name AS reporter_last_name,
            reviewer.first_name AS reviewer_first_name,reviewer.last_name AS reviewer_last_name
     FROM material_reports mr
     JOIN materials m ON m.id=mr.material_id
     JOIN course_offerings co ON co.id=m.offering_id
     JOIN courses c ON c.id=co.course_id
     JOIN users reporter ON reporter.id=mr.user_id
     LEFT JOIN users reviewer ON reviewer.id=mr.reviewed_by
     ORDER BY FIELD(mr.status,"pending","reviewed","dismissed"),mr.created_at DESC
     LIMIT 200'
);
$missing_material_offerings = db_all(
    'SELECT c.code,c.name,se.academic_year,se.name AS semester_name,u.first_name,u.last_name
     FROM course_offerings co
     JOIN courses c ON c.id=co.course_id
     JOIN semesters se ON se.id=co.semester_id
     JOIN users u ON u.id=co.lecturer_id
     LEFT JOIN materials m ON m.offering_id=co.id
     WHERE co.status="active" AND m.id IS NULL
     ORDER BY se.start_date DESC,c.code
     LIMIT 100'
);
$page_title = 'Learning Materials';
include __DIR__ . '/../includes/header.php';
include __DIR__ . '/../includes/sidebar.php';
?>
<main class="main-shell">
<header class="topbar"><div class="d-flex align-items-center gap-2"><button class="btn d-lg-none" onclick="toggleSidebar()"><i class="bi bi-list"></i></button><strong><?=e($page_title)?></strong></div><div class="user-chip"><div class="initials"><?=e($initials)?></div><strong><?=e($full_name)?></strong></div></header>
<div class="page-content">
<?php if(!empty($_SESSION['flash'])){$flash=$_SESSION['flash'];unset($_SESSION['flash']);?><div class="alert alert-<?=e($flash['type'])?>"><?=e($flash['message'])?></div><?php }?>
<form class="card p-3 mb-3 row g-2 align-items-end">
<div class="col-md-7"><label class="form-label" for="materialSearch">Search by material, course or lecturer</label><input class="form-control" id="materialSearch" name="q" value="<?=e($search)?>"></div>
<div class="col-md-3"><label class="form-label" for="materialStatusFilter">Publication status</label><select class="form-select" id="materialStatusFilter" name="status"><?php foreach(['all'=>'All materials','draft'=>'Draft','published'=>'Published','scheduled'=>'Scheduled','archived'=>'Archived','restricted'=>'Restricted'] as $value=>$label):?><option value="<?=e($value)?>" <?=$status===$value?'selected':''?>><?=e($label)?></option><?php endforeach;?></select></div>
<div class="col-md-2"><button class="btn btn-maroon w-100">Search</button></div>
</form>
<div class="card p-4 mb-4">
<h2 class="h5">Uploaded Learning Materials</h2>
<?php if(!$materials):?><div class="empty-state">No matching materials were found.</div><?php else:?><div class="table-responsive"><table class="table align-middle"><thead><tr><th>Course</th><th>Material</th><th>Lecturer</th><th>File details</th><th>Status / availability</th><th>Uploaded</th><th>Review</th></tr></thead><tbody>
<?php foreach($materials as $row):?><tr><td><?=e($row['code'].' · '.$row['academic_year'].' '.$row['semester_name'])?></td>
<td><strong><?=e($row['title'])?></strong><div class="small text-muted"><?=e($row['topic_title']?:'Course-wide')?> · <?=e(ucfirst($row['category']))?></div><?php if($row['resource_url']):?><a class="small" href="<?=e($row['resource_url'])?>" target="_blank" rel="noopener noreferrer">Open link</a><?php elseif($row['file_path']):?><a class="small" href="<?=e(BASE_URL.'/material_download.php?id='.(int)$row['id'])?>">Download file</a><?php endif;?></td>
<td><?=e($row['lecturer_first_name'].' '.$row['lecturer_last_name'])?></td>
<td><?=e($row['file_type']?:'External link')?><?php if($row['file_size']):?><div class="small text-muted"><?=e(number_format((int)$row['file_size']/1024,1))?> KB</div><?php endif;?></td>
<td><?=e(ucfirst($row['publication_status']))?><?=$row['is_restricted']?' · Restricted':''?><?php if($row['available_at']):?><div class="small text-muted">From <?=e(date('d M Y, H:i',strtotime($row['available_at'])))?></div><?php endif;?></td>
<td><?=e(date('d M Y, H:i',strtotime($row['uploaded_at'])))?></td>
<td><form method="post"><?=csrf_field()?><input type="hidden" name="action" value="toggle_restriction"><input type="hidden" name="material_id" value="<?=(int)$row['id']?>"><button class="btn btn-sm <?=$row['is_restricted']?'btn-outline-success':'btn-outline-danger'?>"><?=$row['is_restricted']?'Restore student access':'Restrict student access'?></button></form></td></tr><?php endforeach;?>
</tbody></table></div><?php endif;?>
</div>
<div class="card p-4 mb-4">
<h2 class="h5">Reported Materials</h2>
<?php if(!$reports):?><div class="empty-state">No learning material reports have been submitted.</div><?php else:?><div class="table-responsive"><table class="table align-middle"><thead><tr><th>Material / Course</th><th>Reported by</th><th>Reason</th><th>Status</th><th>Review</th></tr></thead><tbody>
<?php foreach($reports as $report):?><tr><td><?=e($report['material_title'])?><div class="small text-muted"><?=e($report['code'].' · '.$report['course_name'])?></div></td><td><?=e($report['reporter_first_name'].' '.$report['reporter_last_name'])?><div class="small text-muted"><?=e(date('d M Y, H:i',strtotime($report['created_at'])))?></div></td><td><?=e($report['reason'])?></td><td><?=e(ucfirst($report['status']))?><?php if($report['review_note']):?><div class="small text-muted"><?=e($report['review_note'])?></div><?php endif;?></td><td><?php if($report['status']==='pending'):?><form method="post" class="d-flex flex-column gap-2"><?=csrf_field()?><input type="hidden" name="action" value="review_report"><input type="hidden" name="report_id" value="<?=(int)$report['id']?>"><select class="form-select form-select-sm" name="decision"><option value="reviewed">Review and keep</option><option value="dismissed">Dismiss report</option></select><input class="form-control form-control-sm" name="review_note" maxlength="500" placeholder="Review note (optional)"><button class="btn btn-sm btn-maroon">Save review</button></form><?php else:?><span class="small text-muted"><?=e(trim(($report['reviewer_first_name']??'').' '.($report['reviewer_last_name']??'')))?></span><?php endif;?></td></tr><?php endforeach;?>
</tbody></table></div><?php endif;?>
</div>
<div class="card p-4">
<h2 class="h5">Active Offerings Without Materials</h2>
<?php if(!$missing_material_offerings):?><div class="empty-state">Every active course offering has at least one material record.</div><?php else:?><div class="table-responsive"><table class="table"><thead><tr><th>Course</th><th>Semester</th><th>Lecturer</th></tr></thead><tbody><?php foreach($missing_material_offerings as $row):?><tr><td><?=e($row['code'].' · '.$row['name'])?></td><td><?=e($row['academic_year'].' '.$row['semester_name'])?></td><td><?=e($row['first_name'].' '.$row['last_name'])?></td></tr><?php endforeach;?></tbody></table></div><?php endif;?>
</div>
</div>
<?php include __DIR__ . '/../includes/footer.php'; ?>
