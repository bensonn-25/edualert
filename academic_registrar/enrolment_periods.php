<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/../includes/db.php';
require_once __DIR__.'/../includes/helpers.php';
require_once __DIR__.'/../includes/auth.php';
require_once __DIR__.'/../includes/quizzes.php';
require_role('academic_registrar');

$current_semester=db_one(
    'SELECT id,academic_year,name FROM semesters WHERE is_current=1 ORDER BY start_date DESC LIMIT 1'
);
$programmes=db_all('SELECT id,code,name FROM programmes WHERE status="active" ORDER BY name');

if($_SERVER['REQUEST_METHOD']==='POST'){
    if(!csrf_check()){
        flash('danger','Your session expired. Please try again.');
        redirect('/academic_registrar/enrolment_periods.php');
    }

    try{
        $programme_raw=$_POST['programme_id']??'';
        $minimum_raw=$_POST['minimum_credit_units']??'';
        $maximum_raw=$_POST['maximum_credit_units']??'';
        $status=$_POST['status']??'';
        $opens_at=quiz_local_input_to_utc($_POST['opens_at']??null);
        $closes_at=quiz_local_input_to_utc($_POST['closes_at']??null);

        if(!$current_semester){
            throw new DomainException('Set a current semester before opening enrolment.');
        }
        if(!is_string($programme_raw)||!ctype_digit($programme_raw)
            ||!db_one('SELECT id FROM programmes WHERE id=? AND status="active"',[(int)$programme_raw])){
            throw new DomainException('Choose an active programme.');
        }
        if(!preg_match('/\A\d{1,4}(?:\.\d)?\z/',is_string($minimum_raw)?$minimum_raw:'')
            ||!preg_match('/\A\d{1,4}(?:\.\d)?\z/',is_string($maximum_raw)?$maximum_raw:'')
            ||(float)$minimum_raw<0||(float)$maximum_raw<=0||(float)$maximum_raw<(float)$minimum_raw){
            throw new DomainException('Enter a valid credit-unit range.');
        }
        if(!$opens_at||!$closes_at||$closes_at<=$opens_at){
            throw new DomainException('Choose a valid opening and closing time. The closing time must be later.');
        }
        if(!in_array($status,['draft','open','closed'],true)){
            throw new DomainException('Choose a valid enrolment period status.');
        }

        $pdo=db();
        $pdo->beginTransaction();
        db_run(
            'INSERT INTO enrolment_periods
             (semester_id,programme_id,opens_at,closes_at,minimum_credit_units,maximum_credit_units,status,created_by)
             VALUES (?,?,?,?,?,?,?,?)
             ON DUPLICATE KEY UPDATE opens_at=VALUES(opens_at),closes_at=VALUES(closes_at),
                 minimum_credit_units=VALUES(minimum_credit_units),
                 maximum_credit_units=VALUES(maximum_credit_units),status=VALUES(status)',
            [
                (int)$current_semester['id'],(int)$programme_raw,$opens_at,$closes_at,
                $minimum_raw,$maximum_raw,$status,(int)current_user()['id'],
            ]
        );
        audit_log((int)current_user()['id'],'enrolment_period_saved','Updated enrolment period for programme '.$programme_raw);
        $pdo->commit();
        flash('success','Enrolment period saved.');
    }catch(Throwable $error){
        if(isset($pdo)&&$pdo->inTransaction()){
            $pdo->rollBack();
        }
        error_log($error->getMessage());
        flash('danger',$error instanceof DomainException?$error->getMessage():'Enrolment period could not be saved.');
    }
    redirect('/academic_registrar/enrolment_periods.php');
}

$edit_id=is_scalar($_GET['edit']??null)?(int)$_GET['edit']:0;
$editing=$current_semester&&$edit_id>0
    ?db_one('SELECT * FROM enrolment_periods WHERE id=? AND semester_id=?',[$edit_id,$current_semester['id']])
    :null;
$periods=$current_semester
    ?db_all(
        'SELECT ep.*,p.code AS programme_code,p.name AS programme_name
         FROM enrolment_periods ep
         JOIN programmes p ON p.id=ep.programme_id
         WHERE ep.semester_id=? ORDER BY p.name',
        [$current_semester['id']]
    )
    :[];
$flash=$_SESSION['flash']??null;
unset($_SESSION['flash']);
$page_title='Enrolment Periods';
include __DIR__.'/../includes/header.php';
include __DIR__.'/../includes/sidebar.php';
?>
<main class="main-shell">
<header class="topbar"><div class="d-flex align-items-center gap-2"><button class="btn d-lg-none" onclick="toggleSidebar()"><i class="bi bi-list"></i></button><strong><?=e($page_title)?></strong></div><div class="user-chip"><div class="initials"><?=e($initials)?></div><strong><?=e($full_name)?></strong></div></header>
<div class="page-content">
    <?php if($flash):?><div class="alert alert-<?=e($flash['type'])?>"><?=e($flash['message'])?></div><?php endif;?>
    <div class="mb-4"><h1 class="h4 mb-1">Student Course Enrolment</h1><p class="text-muted mb-0">Set the registration window and credit-unit limits for each programme in the current semester. Times are entered in East Africa Time.</p></div>
    <?php if($current_semester):?>
        <div class="alert alert-light border">Current semester: <strong><?=e($current_semester['academic_year'].' · '.$current_semester['name'])?></strong></div>
        <section class="card p-4 mb-4">
            <h2 class="h5"><?= $editing?'Edit':'Set' ?> enrolment period</h2>
            <form method="post" class="row g-3">
                <?=csrf_field()?>
                <div class="col-md-6"><label class="form-label" for="periodProgramme">Programme</label><select class="form-select" id="periodProgramme" name="programme_id" required><option value="">Choose programme</option><?php foreach($programmes as $programme):?><option value="<?=(int)$programme['id']?>" <?=((int)($editing['programme_id']??0)===(int)$programme['id'])?'selected':''?>><?=e($programme['code'].' · '.$programme['name'])?></option><?php endforeach;?></select></div>
                <div class="col-md-3"><label class="form-label" for="periodOpens">Opens (EAT)</label><input class="form-control" id="periodOpens" type="datetime-local" name="opens_at" value="<?=e($editing?quiz_format_local_datetime($editing['opens_at'],'Y-m-d\TH:i'):'')?>" required></div>
                <div class="col-md-3"><label class="form-label" for="periodCloses">Closes (EAT)</label><input class="form-control" id="periodCloses" type="datetime-local" name="closes_at" value="<?=e($editing?quiz_format_local_datetime($editing['closes_at'],'Y-m-d\TH:i'):'')?>" required></div>
                <div class="col-md-3"><label class="form-label" for="minimumCredits">Minimum credit units</label><input class="form-control" id="minimumCredits" type="number" min="0" max="9999.9" step="0.1" name="minimum_credit_units" value="<?=e($editing['minimum_credit_units']??'0')?>" required></div>
                <div class="col-md-3"><label class="form-label" for="maximumCredits">Maximum credit units</label><input class="form-control" id="maximumCredits" type="number" min="0.1" max="9999.9" step="0.1" name="maximum_credit_units" value="<?=e($editing['maximum_credit_units']??'30')?>" required></div>
                <div class="col-md-3"><label class="form-label" for="periodStatus">Status</label><select class="form-select" id="periodStatus" name="status"><option value="draft" <?=($editing['status']??'draft')==='draft'?'selected':''?>>Draft</option><option value="open" <?=($editing['status']??'')==='open'?'selected':''?>>Open</option><option value="closed" <?=($editing['status']??'')==='closed'?'selected':''?>>Closed</option></select></div>
                <div class="col-12"><small class="text-muted">Students can enrol only when their curriculum is assigned and eligible course offerings are configured.</small></div>
                <div class="col-12 d-flex gap-2"><button class="btn btn-maroon" type="submit" <?=!$programmes?'disabled':''?>>Save period</button><?php if($editing):?><a class="btn btn-outline-secondary" href="<?=e(BASE_URL.'/academic_registrar/enrolment_periods.php')?>">Cancel edit</a><?php endif;?></div>
            </form>
        </section>
        <section class="card p-4">
            <h2 class="h5">Current-semester enrolment periods</h2>
            <?php if(!$periods):?><div class="text-muted">No enrolment periods have been set for this semester.</div><?php else:?><div class="table-responsive"><table class="table align-middle"><thead><tr><th>Programme</th><th>Opens</th><th>Closes</th><th>Credit units</th><th>Status</th><th></th></tr></thead><tbody><?php foreach($periods as $period):?><tr><td><?=e($period['programme_code'].' · '.$period['programme_name'])?></td><td><?=e(quiz_format_local_datetime($period['opens_at']))?> EAT</td><td><?=e(quiz_format_local_datetime($period['closes_at']))?> EAT</td><td><?=e($period['minimum_credit_units'].'–'.$period['maximum_credit_units'])?></td><td><span class="badge <?=$period['status']==='open'?'text-bg-success':($period['status']==='closed'?'text-bg-secondary':'text-bg-warning')?>"><?=e(ucfirst($period['status']))?></span></td><td><a class="btn btn-sm btn-outline-secondary" href="<?=e(BASE_URL.'/academic_registrar/enrolment_periods.php?edit='.(int)$period['id'])?>">Edit</a></td></tr><?php endforeach;?></tbody></table></div><?php endif;?>
        </section>
    <?php else:?>
        <div class="card p-4"><div class="empty-state"><i class="bi bi-calendar-x"></i><h2 class="h5 mt-3">No current semester</h2><p class="mb-0">Set the current semester before configuring student enrolment.</p></div></div>
    <?php endif;?>
</div>
</main>
<?php include __DIR__.'/../includes/footer.php';?>
