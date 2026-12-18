<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/../includes/db.php';
require_once __DIR__.'/../includes/helpers.php';
require_once __DIR__.'/../includes/auth.php';
require_role('lecturer');

$types=['quiz','test','coursework','exam','practical'];
if($_SERVER['REQUEST_METHOD']==='POST'){
    if(!csrf_check()){
        flash('danger','Your session expired. Please try again.');
        redirect('/lecturer/assessments.php');
    }

    $action=$_POST['action']??'create';
    $offering_id=(int)($_POST['offering_id']??0);
    $owned=db_one(
        'SELECT id FROM course_offerings WHERE id=? AND lecturer_id=?',
        [$offering_id,(int)current_user()['id']]
    );
    if(!$owned){
        flash('danger','You do not own this course offering.');
        redirect('/lecturer/assessments.php');
    }
    $structure=db_one(
        'SELECT id FROM assessment_structures WHERE offering_id=? AND status="active" ORDER BY version_number DESC LIMIT 1',
        [$offering_id]
    );
    $configured_components=$structure?db_all(
        'SELECT component_type,component_name,component_weight
         FROM assessment_components WHERE structure_id=? ORDER BY FIELD(component_type,"coursework","exam","other")',
        [$structure['id']]
    ):[];
    $configured_types=array_column($configured_components,'component_type');
    if(!$structure){
        flash('danger','Create an assessment structure before managing assessments.');
        redirect('/lecturer/assessment_structure.php?offering_id='.$offering_id);
    }

    if($action==='create'){
        $title=trim((string)($_POST['title']??''));
        $type=$_POST['type']??'';
        $component_type=$_POST['component_type']??'coursework';
        $max_raw=$_POST['max_marks']??'';
        $weight_raw=$_POST['weight']??'';
        $due_raw=trim((string)($_POST['due_at']??''));
        $due_date=$due_raw!==''?DateTimeImmutable::createFromFormat('!Y-m-d\TH:i',$due_raw):false;
        $due_at=$due_date&&$due_date->format('Y-m-d\TH:i')===$due_raw
            ?$due_date->format('Y-m-d H:i:s')
            :null;
        $file=$_FILES['assessment_file']??null;
        $requires_file=in_array($type,['quiz','test'],true);
        if($title===''||strlen($title)>120||!in_array($type,$types,true)
            ||!in_array($component_type,$configured_types,true)
            ||!is_numeric($max_raw)||(float)$max_raw<=0||(float)$max_raw>999.99
            ||!is_numeric($weight_raw)||(float)$weight_raw<=0||(float)$weight_raw>100
            ||$due_at===null
            ||($requires_file&&(!is_array($file)||(int)($file['error']??UPLOAD_ERR_NO_FILE)===UPLOAD_ERR_NO_FILE))){
            flash('danger',$requires_file
                ?'Enter valid assessment details, a due date/time and upload the quiz or test file.'
                :'Enter a title, assessment type, valid maximum mark, component allocation and due date/time.');
        }else{
            $max_marks=round((float)$max_raw,2);
            $weight=round((float)$weight_raw,2);
            $used=(float)db_one(
                'SELECT COALESCE(SUM(allocation_weight),0) AS total
                 FROM assessment_component_allocations
                 WHERE structure_id=? AND component_type=?',
                [$structure['id'],$component_type]
            )['total'];
            $stored_upload=null;
            try{
                if(is_array($file)&&(int)($file['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_NO_FILE){
                    $stored_upload=store_learning_material_upload($file);
                }
                $original_name=is_array($file)?basename((string)($file['name']??'')):'';
                $original_name=preg_replace('/[\x00-\x1F\x7F]/','',$original_name)?:null;
                $original_name=$original_name!==null?substr($original_name,0,255):null;
                db()->beginTransaction();
                db_run(
                    'INSERT INTO assessments
                        (offering_id,title,type,component_type,max_marks,weight,due_at,file_path,file_name,file_type,file_size,publication_status,created_by)
                     VALUES (?,?,?,?,?,?,?,?,?,?,?,"draft",?)',
                    [
                        $offering_id,$title,$type,$component_type,$max_marks,$weight,$due_at,
                        $stored_upload['path']??null,$original_name,$stored_upload['type']??null,
                        $stored_upload['size']??null,(int)current_user()['id'],
                    ]
                );
                $assessment_id=(int)db()->lastInsertId();
                if($used+$weight<=100.02){
                    db_run(
                        'INSERT INTO assessment_component_allocations
                            (structure_id,assessment_id,component_type,allocation_weight)
                         VALUES (?,?,?,?)',
                        [$structure['id'],$assessment_id,$component_type,$weight]
                    );
                }
                audit_log((int)current_user()['id'],'assessment_created','Created draft assessment '.$assessment_id.' for offering '.$offering_id);
                db()->commit();
                $stored_upload=null;
                flash('success',$used+$weight<=100.02
                    ? 'Assessment saved as a draft.'
                    : 'Draft created. Configure its allocation before publishing.');
            }catch(Throwable $error){
                if(db()->inTransaction()){
                    db()->rollBack();
                }
                if($stored_upload){
                    delete_learning_material_upload($stored_upload['path']);
                }
                if($error instanceof RuntimeException){
                    flash('danger',$error->getMessage());
                }else{
                    error_log($error->getMessage());
                    flash('danger','The assessment could not be saved.');
                }
            }
        }
    }elseif(in_array($action,['publish','close'],true)){
        $assessment_id=(int)($_POST['assessment_id']??0);
        $assessment=db_one(
            'SELECT a.*,allocation.allocation_weight
             FROM assessments a
             LEFT JOIN assessment_component_allocations allocation
               ON allocation.assessment_id=a.id AND allocation.structure_id=?
             WHERE a.id=? AND a.offering_id=?',
            [$structure['id'],$assessment_id,$offering_id]
        );
        $online_quiz=$assessment?db_one(
            'SELECT id FROM online_quizzes WHERE assessment_id=?',
            [$assessment_id]
        ):null;
        if(!$assessment){
            flash('danger','Assessment not found in your course offering.');
        }elseif($online_quiz){
            flash('danger','Manage this interactive quiz from the Quizzes page.');
        }elseif($action==='publish'){
            $component_total=(float)db_one(
                'SELECT COALESCE(SUM(allocation_weight),0) AS total
                 FROM assessment_component_allocations
                 WHERE structure_id=? AND component_type=?',
                [$structure['id'],$assessment['component_type']]
            )['total'];
            $requires_file=in_array($assessment['type'],['quiz','test'],true);
            if($assessment['publication_status']!=='draft'||$assessment['allocation_weight']===null
                ||!$assessment['due_at']||($requires_file&&!$assessment['file_path'])
                ||abs($component_total-100)>0.02){
                flash('danger','Quizzes and tests need an uploaded file and due date, and assessment allocations must total 100% before publication.');
            }else{
                db()->beginTransaction();
                $changed=db_run(
                    'UPDATE assessments SET publication_status="published" WHERE id=? AND offering_id=? AND publication_status="draft"',
                    [$assessment_id,$offering_id]
                );
                if($changed){
                    $students=db_all(
                        'SELECT u.id AS user_id FROM enrolments e
                         JOIN students s ON s.id=e.student_id
                         JOIN users u ON u.id=s.user_id
                         WHERE e.offering_id=? AND e.status="enrolled"',
                        [$offering_id]
                    );
                    foreach($students as $student){
                        db_run(
                            'INSERT INTO notifications (user_id,message,link) VALUES (?,?,?)',
                            [$student['user_id'],'A new assessment has been published: '.$assessment['title'],'/student/course.php?id='.$offering_id.'&tab=assessments']
                        );
                    }
                    audit_log((int)current_user()['id'],'assessment_published','Published assessment '.$assessment_id);
                    db()->commit();
                    flash('success','Assessment published to enrolled students.');
                }else{
                    db()->rollBack();
                    flash('warning','The assessment status changed. Reload and try again.');
                }
            }
        }else{
            if(!in_array($assessment['publication_status'],['published','draft'],true)){
                flash('danger','This assessment cannot be closed from its current status.');
            }else{
                db_run('UPDATE assessments SET publication_status="closed" WHERE id=? AND offering_id=?',[$assessment_id,$offering_id]);
                audit_log((int)current_user()['id'],'assessment_closed','Closed assessment '.$assessment_id);
                flash('success','Assessment closed.');
            }
        }
    }else{
        flash('danger','Invalid assessment action.');
    }
    redirect('/lecturer/assessments.php?offering_id='.$offering_id.'&type='.rawurlencode((string)($_POST['type_filter']??'')));
}

$offerings=db_all(
    'SELECT co.id,c.code,c.name,se.academic_year,se.name AS semester_name
     FROM course_offerings co
     JOIN courses c ON c.id=co.course_id
     JOIN semesters se ON se.id=co.semester_id
     WHERE co.lecturer_id=?
     ORDER BY c.code',
    [(int)current_user()['id']]
);
$offering_ids=array_map('intval',array_column($offerings,'id'));
$offering_id=(int)($_GET['offering_id']??($offering_ids[0]??0));
if(!in_array($offering_id,$offering_ids,true)){
    $offering_id=(int)($offering_ids[0]??0);
}
$type_filter=$_GET['type']??'all';
if(!in_array($type_filter,['all',...$types],true)){
    $type_filter='all';
}
$structure=$offering_id?db_one(
    'SELECT * FROM assessment_structures WHERE offering_id=? AND status="active" ORDER BY version_number DESC LIMIT 1',
    [$offering_id]
):null;
$components=$structure?db_all(
    'SELECT * FROM assessment_components WHERE structure_id=? ORDER BY FIELD(component_type,"coursework","exam","other")',
    [$structure['id']]
):[];
$component_names=[];
$allocation_totals=[];
foreach($components as $component){
    $component_names[$component['component_type']]=$component['component_name'];
    $allocation_totals[$component['component_type']]=0.0;
}
$params=[$offering_id];
$type_sql='';
if($type_filter!=='all'){
    $type_sql=' AND a.type=?';
    $params[]=$type_filter;
}
$assessments=$offering_id?db_all(
    'SELECT a.*,allocation.allocation_weight,
            (SELECT COUNT(*) FROM assessment_marks am WHERE am.assessment_id=a.id) AS recorded_count,
            (SELECT COUNT(*) FROM enrolments e WHERE e.offering_id=a.offering_id AND e.status="enrolled") AS roster_count
     FROM assessments a
     LEFT JOIN assessment_component_allocations allocation
       ON allocation.assessment_id=a.id AND allocation.structure_id=?
     WHERE a.offering_id=?
       AND NOT EXISTS (SELECT 1 FROM online_quizzes q WHERE q.assessment_id=a.id)'.$type_sql.'
     ORDER BY a.created_at DESC,a.id DESC',
    array_merge([$structure['id']??0],$params)
):[];
$component_allocation_totals=[];
if($structure){
    $component_allocation_totals=db_all(
        'SELECT component_type,SUM(allocation_weight) AS total
         FROM assessment_component_allocations WHERE structure_id=? GROUP BY component_type',
        [$structure['id']]
    );
    foreach($component_allocation_totals as $total_row){
        if(array_key_exists($total_row['component_type'],$allocation_totals)){
            $allocation_totals[$total_row['component_type']]=(float)$total_row['total'];
        }
    }
}
$page_title='Assessments';
include __DIR__.'/../includes/header.php';
include __DIR__.'/../includes/sidebar.php';
?>
<main class="main-shell">
    <header class="topbar"><div class="d-flex align-items-center gap-2"><button class="btn d-lg-none" onclick="toggleSidebar()"><i class="bi bi-list"></i></button><strong><?=e($page_title)?></strong></div><div class="user-chip"><div class="initials"><?=e($initials)?></div><strong><?=e($full_name)?></strong></div></header>
    <div class="page-content lecturer-dashboard">
        <div class="lecturer-dashboard-heading"><div><h1 class="h3 mb-1">Assessment Management</h1><p class="text-muted mb-0">Manage quizzes, tests, practicals and examinations in one place. Assignments use the dedicated submissions page.</p></div><a class="btn btn-outline-secondary" href="<?=e(BASE_URL.'/lecturer/assessment_structure.php?offering_id='.$offering_id)?>">Configure Structure</a></div>
        <?php if(!empty($_SESSION['flash'])){$flash=$_SESSION['flash'];unset($_SESSION['flash']);?><div class="alert alert-<?=e($flash['type'])?>"><?=e($flash['message'])?></div><?php }?>
        <?php if(!$offerings):?><div class="card"><div class="lecturer-empty"><i class="bi bi-journals"></i><span>No course offerings have been assigned to your account.</span></div></div><?php elseif(!$structure):?>
            <div class="alert alert-warning">Create an assessment structure with component weights totaling 100% before creating assessments.</div>
        <?php else:?>
            <form method="get" class="card p-3 mb-3 row g-3">
                <div class="col-md-7"><label class="form-label" for="offeringSelect">Course offering</label><select class="form-select" id="offeringSelect" name="offering_id"><?php foreach($offerings as $offering):?><option value="<?=(int)$offering['id']?>" <?=$offering_id===(int)$offering['id']?'selected':''?>><?=e($offering['code'].' · '.$offering['name'].' · '.$offering['academic_year'].' '.$offering['semester_name'])?></option><?php endforeach;?></select></div>
                <div class="col-md-3"><label class="form-label" for="typeFilter">Assessment category</label><select class="form-select" id="typeFilter" name="type"><option value="all" <?=$type_filter==='all'?'selected':''?>>All assessments</option><?php foreach($types as $type):?><option value="<?=e($type)?>" <?=$type_filter===$type?'selected':''?>><?=e(ucfirst($type))?></option><?php endforeach;?></select></div>
                <div class="col-md-2 d-flex align-items-end"><button class="btn btn-outline-secondary w-100">Filter</button></div>
            </form>

            <div class="row g-3 mb-3">
                <?php foreach($components as $component):$component_type=$component['component_type'];$total=$allocation_totals[$component_type]??0;?>
                    <div class="col-md-6"><div class="card p-3"><div class="d-flex justify-content-between"><strong><?=e($component['component_name'])?> <span class="text-muted small">(<?=number_format((float)$component['component_weight'],2)?>% of course)</span></strong><span><?=number_format($total,2)?>% / 100%</span></div><div class="progress mt-2"><div class="progress-bar" style="width:<?=number_format(max(0,min(100,$total)),2,'.','')?>%"></div></div></div></div>
                <?php endforeach;?>
            </div>

            <section class="card p-4 mb-3">
                <h2 class="h5">Create assessment draft</h2>
                <p class="text-muted small">Allocation is a percentage within the selected fixed component, not a percentage of the total course grade.</p>
                <form method="post" enctype="multipart/form-data" class="row g-3"><?=csrf_field()?><input type="hidden" name="action" value="create"><input type="hidden" name="offering_id" value="<?=$offering_id?>"><input type="hidden" name="type_filter" value="<?=e($type_filter)?>">
                    <div class="col-lg-3"><label class="form-label">Title</label><input class="form-control" name="title" maxlength="120" required></div>
                    <div class="col-lg-2"><label class="form-label">Type</label><select class="form-select" id="assessmentType" name="type" required><?php foreach($types as $type):?><option value="<?=e($type)?>" <?=$type_filter===$type?'selected':''?>><?=e(ucfirst($type))?></option><?php endforeach;?></select></div>
                    <div class="col-lg-2"><label class="form-label">Component</label><select class="form-select" name="component_type" required><?php foreach($components as $component):?><option value="<?=e($component['component_type'])?>"><?=e($component['component_name'].' · '.number_format((float)$component['component_weight'],2).'%')?></option><?php endforeach;?></select></div>
                    <div class="col-lg-2"><label class="form-label">Maximum marks</label><input class="form-control" type="number" step="0.01" min="0.01" max="999.99" name="max_marks" required></div>
                    <div class="col-lg-1"><label class="form-label">Weight</label><input class="form-control" type="number" step="0.01" min="0.01" max="100" name="weight" value="100" required></div>
                    <div class="col-lg-2"><label class="form-label">Due date and time</label><input class="form-control" type="datetime-local" name="due_at" required></div>
                    <div class="col-lg-3"><label class="form-label" id="assessmentFileLabel">Quiz or test file</label><input class="form-control" id="assessmentFile" type="file" name="assessment_file" accept=".pdf,.doc,.docx,.ppt,.pptx,.xls,.xlsx,.jpg,.jpeg,.png,.gif,.mp3,.wav,.ogg,.m4a,.mp4,.webm,.mov,.txt,.csv,.zip" <?=in_array($type_filter,['quiz','test'],true)||$type_filter==='all'?'required':''?>><div class="form-text">Required for quizzes and tests. Maximum file size: 20 MB.</div></div>
                    <div class="col-12"><button class="btn btn-maroon">Save as Draft</button></div>
                </form>
            </section>

            <section class="card lecturer-panel">
                <div class="lecturer-panel-heading"><h2 class="h6 mb-0">Assessments</h2><a href="<?=e(BASE_URL.'/lecturer/assessment_status.php')?>">Approval tracking <i class="bi bi-arrow-right"></i></a></div>
                <?php if(!$assessments):?><div class="lecturer-empty"><i class="bi bi-clipboard2-plus"></i><span>No assessments match this course and category.</span></div><?php else:?>
                    <div class="table-responsive p-3"><table class="table lecturer-dashboard-table align-middle mb-0">
                        <thead><tr><th>Title</th><th>Type</th><th>Component</th><th>Maximum</th><th>Allocation</th><th>Participation</th><th>Status</th><th></th></tr></thead>
                        <tbody><?php foreach($assessments as $assessment):?><tr>
                            <td><strong><?=e($assessment['title'])?></strong><small class="d-block text-muted"><?=$assessment['due_at']?e(date('d M Y H:i',strtotime($assessment['due_at']))):'No deadline'?></small><?php if($assessment['file_name']):?><small class="d-block"><i class="bi bi-paperclip"></i> <a href="<?=e(BASE_URL.'/assessment_download.php?kind=assessment&id='.(int)$assessment['id'])?>"><?=e($assessment['file_name'])?></a></small><?php endif;?></td>
                            <td><?=e(ucfirst($assessment['type']))?></td>
                            <td><?=e($component_names[$assessment['component_type']]??ucfirst($assessment['component_type']))?></td>
                            <td><?=e($assessment['max_marks'])?></td>
                            <td><?=$assessment['allocation_weight']===null?'Needs allocation':e(number_format((float)$assessment['allocation_weight'],2).'%')?></td>
                            <td><?=number_format((int)$assessment['recorded_count'])?> / <?=number_format((int)$assessment['roster_count'])?></td>
                            <td><span class="lecturer-status-pill <?=e($assessment['publication_status'])?>"><?=e(ucfirst($assessment['publication_status']))?></span></td>
                            <td class="text-end">
                                <?php if($assessment['publication_status']==='draft'):?>
                                    <a class="btn btn-sm btn-outline-secondary mb-1" href="<?=e(BASE_URL.'/lecturer/assessment_structure.php?offering_id='.$offering_id)?>">Edit allocation</a>
                                    <form method="post"><?=csrf_field()?><input type="hidden" name="action" value="publish"><input type="hidden" name="offering_id" value="<?=$offering_id?>"><input type="hidden" name="assessment_id" value="<?=(int)$assessment['id']?>"><input type="hidden" name="type_filter" value="<?=e($type_filter)?>"><button class="btn btn-sm btn-maroon" <?=($allocation_totals[$assessment['component_type']]??0)<99.98?'disabled':''?>>Publish</button></form>
                                <?php elseif($assessment['publication_status']==='published'):?>
                                    <form method="post"><?=csrf_field()?><input type="hidden" name="action" value="close"><input type="hidden" name="offering_id" value="<?=$offering_id?>"><input type="hidden" name="assessment_id" value="<?=(int)$assessment['id']?>"><input type="hidden" name="type_filter" value="<?=e($type_filter)?>"><button class="btn btn-sm btn-outline-secondary">Close</button></form>
                                <?php else:?><a class="btn btn-sm btn-outline-secondary" href="<?=e(BASE_URL.'/lecturer/assessment_status.php')?>">View status</a><?php endif;?>
                            </td>
                        </tr><?php endforeach;?></tbody>
                    </table></div>
                <?php endif;?>
            </section>
        <?php endif;?>
    </div>
            <script>
                const assessmentType = document.getElementById('assessmentType');
                const assessmentFile = document.getElementById('assessmentFile');
                if (assessmentType && assessmentFile) {
                    const updateAssessmentFileRequirement = () => {
                        const required = ['quiz', 'test'].includes(assessmentType.value);
                        assessmentFile.required = required;
                        document.getElementById('assessmentFileLabel').textContent =
                            required ? 'Quiz or test file' : 'Assessment file (optional)';
                    };
                    assessmentType.addEventListener('change', updateAssessmentFileRequirement);
                    updateAssessmentFileRequirement();
                }
            </script>
<?php include __DIR__.'/../includes/footer.php'; ?>
