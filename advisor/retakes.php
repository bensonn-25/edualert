<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/../includes/db.php';
require_once __DIR__.'/../includes/helpers.php';
require_once __DIR__.'/../includes/auth.php';
require_role('advisor');
$advisor_id=(int)current_user()['id'];

if ($_SERVER['REQUEST_METHOD']==='POST') {
    if (!csrf_check()) {
        flash('danger','Invalid CSRF token.');
    } else {
        $retake_id=(int)($_POST['retake_id']??0);
        $notes=trim((string)($_POST['notes']??''));
        $outcome=$_POST['outcome']??'';
        $record=db_one(
            'SELECT rr.* FROM retake_records rr JOIN students s ON s.id=rr.student_id
             WHERE rr.retake_id=? AND s.advisor_id=?',
            [$retake_id,$advisor_id]
        );
        if (!$record) {
            flash('danger','Retake record not found for an assigned student.');
        } elseif (strlen($notes)<5||!in_array($outcome,['improving','same','worse'],true)) {
            flash('danger','Enter follow-up notes and an outcome.');
        } else {
            db_run('INSERT INTO retake_followups (retake_id,advisor_id,followup_date,notes,outcome)
                    VALUES (?, ?, CURRENT_DATE, ?, ?)',
                [$retake_id,$advisor_id,$notes,$outcome]);
            audit_log($advisor_id,'retake_followup_recorded','Recorded follow-up for retake '.$retake_id);
            flash('success','Retake follow-up recorded.');
        }
    }
    redirect('/advisor/retakes.php');
}

$records=db_all(
    'SELECT rr.*,c.code,c.name,u.first_name,u.last_name,s.student_number,
            (SELECT COUNT(*) FROM retake_followups rf WHERE rf.retake_id=rr.retake_id) AS followup_count
     FROM retake_records rr
     JOIN students s ON s.id=rr.student_id
     JOIN users u ON u.id=s.user_id
     JOIN courses c ON c.id=rr.course_id
     WHERE s.advisor_id=?
     ORDER BY rr.updated_at DESC',
    [$advisor_id]
);
$page_title='Retake Monitoring';
include __DIR__.'/../includes/header.php';
include __DIR__.'/../includes/sidebar.php';
?>
<main class="main-shell"><header class="topbar"><div class="d-flex align-items-center gap-2"><button class="btn d-lg-none" onclick="toggleSidebar()"><i class="bi bi-list"></i></button><strong>Retake Monitoring</strong></div><div class="user-chip"><div class="initials"><?=e($initials)?></div><strong><?=e($full_name)?></strong></div></header>
<div class="page-content"><h1 class="h4 mb-4">Assigned Student Retakes</h1><div class="card p-4"><div class="table-responsive"><table class="table"><thead><tr><th>Student</th><th>Course</th><th>Status</th><th>Follow-ups</th><th>Action</th></tr></thead><tbody>
<?php foreach($records as $row):?><tr><td><strong><?=e($row['student_number'])?></strong><div><?=e($row['first_name'].' '.$row['last_name'])?></div></td><td><?=e($row['code'].' - '.$row['name'])?></td><td><?=e(ucwords(str_replace('_',' ',$row['authorization_status'])))?></td><td><?=(int)$row['followup_count']?></td><td><button class="btn btn-sm btn-outline-primary" type="button" data-bs-toggle="collapse" data-bs-target="#followup<?= (int)$row['retake_id'] ?>">Add follow-up</button></td></tr><tr><td colspan="5"><div class="collapse" id="followup<?= (int)$row['retake_id'] ?>"><form method="post" class="card p-3 row g-2"><?=csrf_field()?><input type="hidden" name="retake_id" value="<?=(int)$row['retake_id']?>"><div class="col-md-8"><textarea class="form-control" name="notes" required minlength="5" placeholder="Follow-up notes"></textarea></div><div class="col-md-2"><select class="form-select" name="outcome"><option value="improving">Improving</option><option value="same">Same</option><option value="worse">Worse</option></select></div><div class="col-md-2"><button class="btn btn-maroon w-100">Save</button></div></form></div></td></tr><?php endforeach;?></tbody></table><?php if(!$records):?><div class="empty-state"><p>No retakes are currently linked to your assigned students.</p></div><?php endif;?></div></div></div></main>
<?php include __DIR__.'/../includes/footer.php'; ?>
