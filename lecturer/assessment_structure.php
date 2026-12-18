<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/../includes/db.php';
require_once __DIR__.'/../includes/helpers.php';
require_once __DIR__.'/../includes/auth.php';
require_role('lecturer');

$component_types=['coursework','exam','other'];
$parse_components=static function($posted,$removed=[]):array{
    $valid_types=['coursework','exam','other'];
    if(!is_array($posted)||!is_array($removed)){
        throw new DomainException('Submit valid assessment component details.');
    }
    $rows=[];
    $total_hundredths=0;
    foreach($valid_types as $type){
        if(!empty($removed[$type])){
            continue;
        }
        $input=$posted[$type]??[];
        if(!is_array($input)){
            throw new DomainException('Submit valid assessment component details.');
        }
        $name=trim(is_string($input['name']??null)?$input['name']:'');
        $weight_raw=trim(is_scalar($input['weight']??null)?(string)$input['weight']:'');
        if($name===''&&$weight_raw===''){
            continue;
        }
        if($name===''||strlen($name)>80||!is_numeric($weight_raw)
            ||(float)$weight_raw<=0||(float)$weight_raw>100){
            throw new DomainException('Each component needs a name and a weight greater than 0 and no more than 100%.');
        }
        $weight=round((float)$weight_raw,2);
        $rows[]=['type'=>$type,'name'=>$name,'weight'=>$weight];
        $total_hundredths+=(int)round($weight*100);
    }
    if(!$rows||$total_hundredths!==10000){
        throw new DomainException('Assessment component weights must total exactly 100%.');
    }
    return $rows;
};

if($_SERVER['REQUEST_METHOD']==='POST'){
    if(!csrf_check()){
        flash('danger','Invalid CSRF token.');
        redirect('/lecturer/assessment_structure.php');
    }

    $offering_id=(int)($_POST['offering_id']??0);
    $owned=db_one(
        'SELECT id FROM course_offerings WHERE id=? AND lecturer_id=?',
        [$offering_id,current_user()['id']]
    );
    if(!$owned){
        flash('danger','You do not own this course offering.');
        redirect('/lecturer/assessment_structure.php');
    }

    $active_structure=db_one(
        'SELECT * FROM assessment_structures WHERE offering_id=? AND status="active" ORDER BY version_number DESC LIMIT 1',
        [$offering_id]
    );
    $action=$_POST['action']??'';
    if($action==='create_default' && !$active_structure){
        try{
            $components=$parse_components($_POST['components']??[]);
            db()->beginTransaction();
            $version=(int)(db_one(
                'SELECT COALESCE(MAX(version_number),0)+1 AS version FROM assessment_structures WHERE offering_id=?',
                [$offering_id]
            )['version']);
            db_run(
                'INSERT INTO assessment_structures (offering_id,version_number,status,created_by,activated_at)
                 VALUES (?,?,"active",?,CURRENT_TIMESTAMP)',
                [$offering_id,$version,current_user()['id']]
            );
            $structure_id=(int)db()->lastInsertId();
            foreach($components as $component){
                db_run(
                    'INSERT INTO assessment_components (structure_id,component_name,component_type,component_weight)
                     VALUES (?,?,?,?)',
                    [$structure_id,$component['name'],$component['type'],$component['weight']]
                );
            }
            db()->commit();
            audit_log(current_user()['id'],'assessment_structure_created','Created assessment structure for offering '.$offering_id);
            flash('success','The assessment structure was created.');
        }catch(DomainException $error){
            if(db()->inTransaction())db()->rollBack();
            flash('danger',$error->getMessage());
        }catch(Throwable $error){
            if(db()->inTransaction())db()->rollBack();
            error_log($error->getMessage());
            flash('danger','The assessment structure could not be created.');
        }
    }elseif($action==='save_components' && $active_structure){
        try{
            $components=$parse_components($_POST['components']??[],$_POST['remove_component']??[]);
            $existing_types=array_column(
                db_all('SELECT component_type FROM assessment_components WHERE structure_id=?',[$active_structure['id']]),
                'component_type'
            );
            $new_types=array_column($components,'type');
            foreach(array_diff($existing_types,$new_types) as $removed_type){
                $has_assessments=db_one(
                    'SELECT id FROM assessments WHERE offering_id=? AND component_type=? LIMIT 1',
                    [$offering_id,$removed_type]
                );
                if($has_assessments){
                    throw new DomainException('A component with assessments cannot be removed.');
                }
            }
            $reason=trim(is_string($_POST['reason']??null)?$_POST['reason']:'');
            if($reason===''){
                throw new DomainException('Enter a reason for updating the assessment structure.');
            }
            $has_submitted_marks=(bool)db_one(
                'SELECT id FROM assessment_mark_sheets WHERE assessment_id IN
                    (SELECT id FROM assessments WHERE offering_id=?) LIMIT 1',
                [$offering_id]
            );
            if($has_submitted_marks&&strlen($reason)<10){
                throw new DomainException('Changing a structure after marks have been submitted requires an explanation of at least 10 characters.');
            }

            db()->beginTransaction();
            db_run('UPDATE assessment_structures SET status="superseded" WHERE offering_id=? AND status="active"',[$offering_id]);
            $version=(int)(db_one(
                'SELECT COALESCE(MAX(version_number),0)+1 AS version FROM assessment_structures WHERE offering_id=?',
                [$offering_id]
            )['version']);
            db_run(
                'INSERT INTO assessment_structures (offering_id,version_number,status,created_by,activated_at)
                 VALUES (?,?,"active",?,CURRENT_TIMESTAMP)',
                [$offering_id,$version,current_user()['id']]
            );
            $new_structure_id=(int)db()->lastInsertId();
            foreach($components as $component){
                db_run(
                    'INSERT INTO assessment_components (structure_id,component_name,component_type,component_weight)
                     VALUES (?,?,?,?)',
                    [$new_structure_id,$component['name'],$component['type'],$component['weight']]
                );
                if(in_array($component['type'],$existing_types,true)){
                    db_run(
                        'INSERT INTO assessment_component_allocations (structure_id,assessment_id,component_type,allocation_weight)
                         SELECT ?,assessment_id,component_type,allocation_weight
                         FROM assessment_component_allocations
                         WHERE structure_id=? AND component_type=?',
                        [$new_structure_id,$active_structure['id'],$component['type']]
                    );
                }
            }
            db()->commit();
            audit_log(current_user()['id'],'assessment_structure_components_updated',
                'Created structure version '.$version.' for offering '.$offering_id.': '.$reason);
            flash('success','A new assessment structure version is now active.');
        }catch(DomainException $error){
            if(db()->inTransaction())db()->rollBack();
            flash('danger',$error->getMessage());
        }catch(Throwable $error){
            if(db()->inTransaction())db()->rollBack();
            error_log($error->getMessage());
            flash('danger','The assessment components could not be saved.');
        }
    }elseif($action==='save_version' && $active_structure){
        $allocations=$_POST['allocation']??[];
        $reason=trim((string)($_POST['reason']??''));
        $assessments=db_all(
            'SELECT id,component_type FROM assessments WHERE offering_id=? ORDER BY id',
            [$offering_id]
        );
        if(!is_array($allocations)){
            $allocations=[];
        }
        $configured_types=array_column(
            db_all('SELECT component_type FROM assessment_components WHERE structure_id=?',[$active_structure['id']]),
            'component_type'
        );
        $invalid=!$assessments||$reason===''||count($allocations)!==count($assessments);
        $allocation_rows=[];
        $totals=array_fill_keys($configured_types,0.0);
        foreach($assessments as $assessment){
            $assessment_id=(int)$assessment['id'];
            $raw=$allocations[$assessment_id]??null;
            if(!is_scalar($raw)||!is_numeric($raw)||(float)$raw<=0||(float)$raw>100){
                $invalid=true;
                break;
            }
            $weight=round((float)$raw,2);
            $component=$assessment['component_type'];
            if(!array_key_exists($component,$totals)){
                $invalid=true;
                break;
            }
            $totals[$component]+=$weight;
            $allocation_rows[]=[
                'assessment_id'=>$assessment_id,
                'component_type'=>$component,
                'weight'=>$weight,
            ];
        }
        foreach($totals as $component_total){
            if($component_total>0&&abs($component_total-100)>0.02){
                $invalid=true;
            }
        }
        if($invalid){
            flash('danger','Set positive allocations for every assessment and make each non-empty component total exactly 100%.');
        }else{
            $has_submitted_marks=(bool)db_one(
                'SELECT id FROM assessment_mark_sheets WHERE assessment_id IN
                    (SELECT id FROM assessments WHERE offering_id=?) LIMIT 1',
                [$offering_id]
            );
            if($has_submitted_marks&&strlen($reason)<10){
                flash('danger','Changing a structure after marks have been submitted requires an explanation of at least 10 characters.');
            }else{
                db()->beginTransaction();
                db_run('UPDATE assessment_structures SET status="superseded" WHERE offering_id=? AND status="active"',[$offering_id]);
                $version=(int)(db_one(
                    'SELECT COALESCE(MAX(version_number),0)+1 AS version FROM assessment_structures WHERE offering_id=?',
                    [$offering_id]
                )['version']);
                db_run(
                    'INSERT INTO assessment_structures (offering_id,version_number,status,created_by,activated_at)
                     VALUES (?,?,"active",?,CURRENT_TIMESTAMP)',
                    [$offering_id,$version,current_user()['id']]
                );
                $new_structure_id=(int)db()->lastInsertId();
                db_run(
                    'INSERT INTO assessment_components (structure_id,component_name,component_type,component_weight)
                     SELECT ?,component_name,component_type,component_weight FROM assessment_components WHERE structure_id=?',
                    [$new_structure_id,$active_structure['id']]
                );
                foreach($allocation_rows as $allocation){
                    db_run(
                        'INSERT INTO assessment_component_allocations (structure_id,assessment_id,component_type,allocation_weight)
                         VALUES (?,?,?,?)',
                        [$new_structure_id,$allocation['assessment_id'],$allocation['component_type'],$allocation['weight']]
                    );
                    db_run('UPDATE assessments SET weight=? WHERE id=?',[$allocation['weight'],$allocation['assessment_id']]);
                }
                db()->commit();
                audit_log(current_user()['id'],'assessment_structure_amended',
                    'Created structure version '.$version.' for offering '.$offering_id.': '.$reason);
                flash('success','A new assessment structure version is now active.');
            }
        }
    }else{
        flash('warning','Create a default structure first, or select a valid structure action.');
    }
    redirect('/lecturer/assessment_structure.php?offering_id='.$offering_id);
}

$offerings=db_all(
    'SELECT co.id,c.code,c.name,se.academic_year,se.name AS semester_name
     FROM course_offerings co
     JOIN courses c ON c.id=co.course_id
     JOIN semesters se ON se.id=co.semester_id
     WHERE co.lecturer_id=?
     ORDER BY se.start_date DESC,c.code',
    [current_user()['id']]
);
$offering_id=(int)($_GET['offering_id']??($offerings[0]['id']??0));
$owned_ids=array_map('intval',array_column($offerings,'id'));
if(!in_array($offering_id,$owned_ids,true)){
    $offering_id=(int)($offerings[0]['id']??0);
}
$structure=$offering_id?db_one(
    'SELECT * FROM assessment_structures WHERE offering_id=? AND status="active" ORDER BY version_number DESC LIMIT 1',
    [$offering_id]
):null;
$components=$structure?db_all(
    'SELECT * FROM assessment_components WHERE structure_id=? ORDER BY FIELD(component_type,"coursework","exam","other")',
    [$structure['id']]
):[];
$assessments=$offering_id?db_all(
    'SELECT a.id,a.title,a.type,a.component_type,a.max_marks,a.weight,a.publication_status,
            allocation.allocation_weight
     FROM assessments a
     LEFT JOIN assessment_component_allocations allocation
       ON allocation.assessment_id=a.id AND allocation.structure_id=?
     WHERE a.offering_id=?
     ORDER BY a.component_type,a.title',
    [$structure['id']??0,$offering_id]
):[];
$component_totals=[];
foreach($components as $component){
    $component_totals[$component['component_type']]=0.0;
}
foreach($assessments as $assessment){
    if($assessment['allocation_weight']!==null&&isset($component_totals[$assessment['component_type']])){
        $component_totals[$assessment['component_type']]+=(float)$assessment['allocation_weight'];
    }
}
$component_weight_hundredths=0;
foreach($components as $component){
    $component_weight_hundredths+=(int)round((float)$component['component_weight']*100);
}
$component_weight_total=$component_weight_hundredths/100;
$component_weights_valid=$component_weight_hundredths===10000;
$component_type_labels=['coursework'=>'Coursework','exam'=>'Examination','other'=>'Other'];
$page_title='Assessment Structure';
include __DIR__.'/../includes/header.php';
include __DIR__.'/../includes/sidebar.php';
?>
<main class="main-shell">
    <header class="topbar"><div class="d-flex align-items-center gap-2"><button class="btn d-lg-none" onclick="toggleSidebar()"><i class="bi bi-list"></i></button><strong><?=e($page_title)?></strong></div><div class="user-chip"><div class="initials"><?=e($initials)?></div><strong><?=e($full_name)?></strong></div></header>
    <div class="page-content lecturer-dashboard lecturer-structure-page">
        <div class="lecturer-dashboard-heading">
            <div>
                <h1 class="h3 mb-1">Configure Assessment</h1>
                <p class="text-muted mb-0">Configure course components and weights, then allocate activities within each component.</p>
            </div>
        </div>
        <?php if(!empty($_SESSION['flash'])){$flash=$_SESSION['flash'];unset($_SESSION['flash']);?><div class="alert alert-<?=e($flash['type'])?>"><?=e($flash['message'])?></div><?php }?>
        <?php if(!$offerings): ?>
            <div class="card p-4"><div class="empty-state">No course offerings have been assigned to you.</div></div>
        <?php else: ?>
            <section class="card p-3 mb-3 lecturer-offering-selector">
                <form method="get" class="row g-3 align-items-end">
                    <div class="col-md-9"><label class="form-label" for="offeringSelect">Course offering</label><select class="form-select" id="offeringSelect" name="offering_id"><?php foreach($offerings as $offering): ?><option value="<?=(int)$offering['id']?>" <?=$offering_id===(int)$offering['id']?'selected':''?>><?=e($offering['code'].' - '.$offering['name'].' · '.$offering['academic_year'].' '.$offering['semester_name'])?></option><?php endforeach; ?></select></div>
                    <div class="col-md-3"><button class="btn btn-outline-secondary w-100">Load course</button></div>
                </form>
            </section>
            <?php if(!$structure): ?>
                <div class="card p-4">
                    <h2 class="h5">Set up this course offering</h2>
                    <p class="text-muted">Create assessment components whose weights add up to 100%.</p>
                    <form method="post" class="row g-3" data-component-form><?=csrf_field()?><input type="hidden" name="offering_id" value="<?=$offering_id?>"><input type="hidden" name="action" value="create_default">
                        <?php foreach(['coursework'=>'Coursework','exam'=>'Final Examination','other'=>'Other'] as $type=>$label):?>
                            <div class="col-md-4"><label class="form-label"><?=e($label)?> component name</label><input class="form-control" name="components[<?=e($type)?>][name]" maxlength="80" value="<?=$type==='other'?'':e($label)?>"></div>
                            <div class="col-md-2"><label class="form-label"><?=e($label)?> weight (%)</label><input class="form-control component-weight-input" type="number" name="components[<?=e($type)?>][weight]" min="0" max="100" step="0.01" value="<?=$type==='coursework'?'40':($type==='exam'?'60':'')?>"></div>
                        <?php endforeach;?>
                        <div class="col-12"><div class="alert alert-danger mb-0" data-component-weight-total>Weights total: <strong data-weight-total>0%</strong> — must equal 100%.</div></div>
                        <div class="col-12"><button class="btn btn-maroon">Create Assessment Structure</button></div>
                    </form>
                </div>
            <?php else: ?>
                <div class="alert <?=$component_weights_valid?'alert-success':'alert-danger'?>">
                    Component weights total: <strong><?=number_format((float)$component_weight_total,2)?>%</strong>
                    <?=$component_weights_valid?'— valid':'— must equal 100% before marks can be submitted for approval.'?>
                </div>
                <div class="row g-3 mb-3">
                    <?php foreach($components as $component): ?>
                        <div class="col-md-6">
                            <div class="card lecturer-component-card h-100">
                                <span class="lecturer-component-icon"><i class="bi <?=$component['component_type']==='exam'?'bi-pencil-square':'bi-journal-check'?>"></i></span>
                                <div><small><?=e(ucfirst($component['component_type']))?> component · <?=e(ucfirst($component['approval_status']))?></small><h2><?=e($component['component_name'])?></h2></div>
                                <strong><?=e(number_format((float)$component['component_weight'],2))?><small>%</small></strong>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
                <section class="card p-4 mb-4">
                    <h2 class="h5">Assessment components</h2>
                    <p class="text-muted small">Edit names and course weights. Components with assessments cannot be removed. Changes create a new structure version.</p>
                    <form method="post" class="row g-3" data-component-form><?=csrf_field()?><input type="hidden" name="action" value="save_components"><input type="hidden" name="offering_id" value="<?=$offering_id?>">
                        <?php foreach($component_types as $type):
                            $component_match=null;
                            foreach($components as $component_row){
                                if($component_row['component_type']===$type){$component_match=$component_row;break;}
                            }
                            $assessment_count=(int)db_one('SELECT COUNT(*) AS count FROM assessments WHERE offering_id=? AND component_type=?',[$offering_id,$type])['count'];
                        ?>
                            <div class="col-md-4"><label class="form-label"><?=e($component_type_labels[$type])?> component</label><input class="form-control" name="components[<?=e($type)?>][name]" maxlength="80" value="<?=e($component_match['component_name']??'')?>"></div>
                            <div class="col-md-2"><label class="form-label">Weight (%)</label><input class="form-control component-weight-input" type="number" name="components[<?=e($type)?>][weight]" min="0" max="100" step="0.01" value="<?=e($component_match['component_weight']??'')?>"></div>
                            <div class="col-md-2 d-flex align-items-end">
                                <?php if($component_match):?>
                                    <label class="form-check"><input class="form-check-input" type="checkbox" name="remove_component[<?=e($type)?>]" <?=$assessment_count?'disabled':''?>><span class="form-check-label">Remove<?=$assessment_count?' (in use)':''?></span></label>
                                <?php endif;?>
                            </div>
                        <?php endforeach;?>
                        <div class="col-12"><div class="alert alert-danger mb-0" data-component-weight-total>Proposed weights total: <strong data-weight-total>0%</strong> — must equal 100%.</div></div>
                        <div class="col-12"><label class="form-label" for="componentReason">Reason for updating the structure</label><textarea class="form-control" id="componentReason" name="reason" maxlength="1000" required></textarea></div>
                        <div class="col-12"><button class="btn btn-maroon">Save Components as New Version</button></div>
                    </form>
                </section>
                <div class="card p-4 mb-4">
                    <div class="d-flex justify-content-between align-items-start gap-3 mb-3">
                        <div><h2 class="h5 mb-1">Assessment allocations</h2><p class="text-muted small mb-0">Assessments inside each component must add up to 100%.</p></div>
                        <span class="badge text-bg-light">Active version <?=e($structure['version_number'])?></span>
                    </div>
                    <?php if(!$assessments): ?>
                        <div class="lecturer-structure-empty">
                            <i class="bi bi-card-list"></i>
                            <div><strong>No assessments to allocate</strong><p class="mb-0">Create assessments for this course, then return to assign their weights.</p></div>
                            <a class="btn btn-sm btn-maroon" href="<?=e(BASE_URL.'/lecturer/assessments.php?offering_id='.$offering_id)?>">Create assessments</a>
                        </div>
                    <?php else: ?>
                        <form method="post"><?=csrf_field()?><input type="hidden" name="action" value="save_version"><input type="hidden" name="offering_id" value="<?=$offering_id?>">
                            <div class="table-responsive"><table class="table align-middle"><thead><tr><th>Assessment</th><th>Type</th><th>Component</th><th>Current allocation</th></tr></thead><tbody>
                                <?php foreach($assessments as $assessment): ?>
                                    <tr>
                                        <td><?=e($assessment['title'])?><small class="d-block text-muted"><?=e(ucfirst($assessment['publication_status']))?></small></td>
                                        <td><?=e(ucfirst($assessment['type']))?></td>
                                        <td><?=e($assessment['component_type']==='exam'?'Final Examination':'Coursework')?></td>
                                        <td><div class="input-group lecturer-allocation-input"><input class="form-control" type="number" name="allocation[<?=(int)$assessment['id']?>]" min="0.01" max="100" step="0.01" value="<?=e($assessment['allocation_weight']??$assessment['weight'])?>" required><span class="input-group-text">%</span></div></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody></table></div>
                            <label class="form-label" for="structureReason">Reason for creating the next structure version</label>
                            <textarea class="form-control mb-3" id="structureReason" name="reason" minlength="10" maxlength="1000" required placeholder="Explain the allocation change"></textarea>
                            <div class="small text-muted mb-3">Changes create a new version. Existing submitted mark sheets retain the structure version used when they were submitted.</div>
                            <button class="btn btn-maroon">Save New Structure Version</button>
                        </form>
                    <?php endif; ?>
                </div>
                <?php if($assessments): ?>
                    <section class="card p-4 lecturer-allocation-totals">
                        <div class="lecturer-allocation-totals-heading"><h2 class="h5 mb-1">Allocation totals</h2><p class="text-muted small mb-0">Each component must reach 100% before marks can be submitted.</p></div>
                        <div class="row g-3">
                            <?php foreach($components as $component):$component_type=$component['component_type'];$component_label=$component['component_name'];$total=$component_totals[$component_type]??0;?>
                                <div class="col-md-6">
                                    <div class="d-flex justify-content-between"><span><?=e($component_label)?></span><strong><?=number_format($total,2)?>% / <?=$total>0?'100%':'—'?></strong></div>
                                    <div class="progress mt-2" role="progressbar" aria-valuenow="<?=e($total)?>" aria-valuemin="0" aria-valuemax="100"><div class="progress-bar" style="width:<?=number_format(max(0,min(100,$total)),2,'.','')?>%"></div></div>
                                    <?php if($total>0&&abs($total-100)>0.02):?><small class="text-danger">Adjust this component to 100% before submitting marks for approval.</small><?php endif;?>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </section>
                <?php endif; ?>
            <?php endif; ?>
        <?php endif; ?>
    </div>
    <script>
        document.querySelectorAll('[data-component-form]').forEach((form) => {
            const inputs = Array.from(form.querySelectorAll('.component-weight-input'));
            const banner = form.querySelector('[data-component-weight-total]');
            const totalLabel = form.querySelector('[data-weight-total]');
            const updateTotal = () => {
                const total = inputs.reduce((sum, input) => {
                    const value = input.value.trim();
                    const type = input.name.match(/^components\[([^\]]+)\]/)?.[1];
                    const remove = type
                        ? form.querySelector(`[name="remove_component[${type}]"]`)
                        : null;
                    return value !== '' && Number.isFinite(Number(value)) && !remove?.checked
                        ? sum + Number(value)
                        : sum;
                }, 0);
                const valid = Math.round(total * 100) === 10000;
                totalLabel.textContent = `${total.toFixed(2)}%`;
                banner.classList.toggle('alert-success', valid);
                banner.classList.toggle('alert-danger', !valid);
            };
            inputs.forEach((input) => input.addEventListener('input', updateTotal));
            updateTotal();
        });
    </script>
<?php include __DIR__.'/../includes/footer.php'; ?>
