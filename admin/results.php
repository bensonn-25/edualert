<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/../includes/db.php';
require_once __DIR__.'/../includes/helpers.php';
require_once __DIR__.'/../includes/auth.php';
require_once __DIR__.'/../includes/grading.php';
require_once __DIR__.'/../includes/retakes.php';
require_role('admin');
$current_admin=current_user();
$can_approve_results=(int)($current_admin['can_approve_marks']??0)===1;
$can_publish_results=(int)($current_admin['can_publish_results']??0)===1;

$academic_year=trim((string)($_GET['academic_year']??''));
$semester_id=(int)($_GET['semester_id']??0);
$faculty_id=(int)($_GET['faculty_id']??0);
$department_id=(int)($_GET['department_id']??0);
$programme_id=(int)($_GET['programme_id']??0);
$date_from=trim((string)($_GET['date_from']??''));
$date_to=trim((string)($_GET['date_to']??''));
$status=trim((string)($_GET['status']??'all'));
$search=trim((string)($_GET['q']??''));
$sort=trim((string)($_GET['sort']??'student'));
$allowed_status=['all','submitted','under_review','approved','published','pending','returned','incomplete'];
if(!in_array($status,$allowed_status,true))$status='all';
if(!in_array($sort,['student','registration','course','mark','published'],true))$sort='student';
$valid_date=static function(string $date):bool{
    $parsed=DateTime::createFromFormat('!Y-m-d',$date);
    return $parsed!==false&&$parsed->format('Y-m-d')===$date;
};
if($date_from!==''&&!$valid_date($date_from))$date_from='';
if($date_to!==''&&!$valid_date($date_to))$date_to='';

$semesters=db_all('SELECT id,academic_year,name,is_current FROM semesters ORDER BY start_date DESC');
$academic_years=db_all('SELECT DISTINCT academic_year FROM semesters WHERE academic_year IS NOT NULL ORDER BY academic_year DESC');
$faculties=db_all('SELECT id,name FROM faculties ORDER BY name');
$departments=db_all(
    'SELECT d.id,d.name,d.faculty_id FROM departments d'.($faculty_id?' WHERE d.faculty_id=?':'').' ORDER BY d.name',
    $faculty_id?[$faculty_id]:[]
);
$programmes=db_all(
    'SELECT p.id,p.name,p.department_id FROM programmes p
     JOIN departments pd ON pd.id=p.department_id'.
        ($department_id?' WHERE p.department_id=?':($faculty_id?' WHERE pd.faculty_id=?':'')).
     ' ORDER BY p.name',
    $department_id?[$department_id]:($faculty_id?[$faculty_id]:[])
);

if(!$semester_id&&!array_key_exists('semester_id',$_GET)){
    $current=db_one('SELECT id FROM semesters WHERE is_current=1 ORDER BY start_date DESC LIMIT 1');
    if($current)$semester_id=(int)$current['id'];
}
if($academic_year===''&&$semester_id){
    $selected_semester=db_one('SELECT academic_year FROM semesters WHERE id=?',[$semester_id]);
    $academic_year=(string)($selected_semester['academic_year']??'');
}

if($_SERVER['REQUEST_METHOD']==='POST'){
    if(!csrf_check()){
        flash('danger','Invalid CSRF token.');
    }else{
        $action=$_POST['action']??'';
        if(isset($_POST['publish_result_id'])){
            $action='publish_result';
            $_POST['result_id']=(int)$_POST['publish_result_id'];
        }
        if(in_array($action,['publish_result','publish_selected'],true)&&!$can_publish_results){
            flash('danger','Publishing final results requires the separate results publication permission.');
            redirect('/admin/results.php');
        }
        if($action==='correct_result'&&!$can_approve_results){
            flash('danger','Result corrections require mark-approval permission.');
            redirect('/admin/results.php');
        }
        if($action==='publish_result'){
            $result_id=(int)($_POST['result_id']??0);
            $result=db_one(
                'SELECT r.*,e.student_id,co.semester_id
                 FROM results r JOIN enrolments e ON e.id=r.enrolment_id JOIN course_offerings co ON co.id=e.offering_id
                 WHERE r.id=?',
                [$result_id]
            );
            if(!$result||$result['status']!=='approved'||$result['final_mark']===null){
                flash('danger','Only complete approved results can be published.');
            }elseif($result['published_at']!==null){
                flash('warning','This result has already been published.');
            }else{
                db()->beginTransaction();
                $updated=db_run(
                    'UPDATE results SET published_at=CURRENT_TIMESTAMP,published_by=? WHERE id=? AND status="approved" AND published_at IS NULL',
                    [current_user()['id'],$result_id]
                );
                if(!$updated){
                    db()->rollBack();
                    flash('warning','Another administrator changed this result. Reload before retrying.');
                }else{
                    $student_user=db_one(
                        'SELECT u.id FROM students s JOIN users u ON u.id=s.user_id WHERE s.id=?',
                        [(int)$result['student_id']]
                    );
                    if($student_user){
                        db_run(
                            'INSERT INTO notifications (user_id,message,link) VALUES (?,?,?)',
                            [(int)$student_user['id'],'An official final result has been published for you.','/student/results.php']
                        );
                    }
                    audit_log(current_user()['id'],'final_result_published','Published result '.$result_id);
                    recognize_published_result_attempt($result_id);
                    $failed_course=db_one(
                        'SELECT co.course_id,e.student_id FROM results r
                         JOIN enrolments e ON e.id=r.enrolment_id
                         JOIN course_offerings co ON co.id=e.offering_id
                         WHERE r.id=?',
                        [$result_id]
                    );
                    if($failed_course){
                        identify_failed_retake_eligibility(
                            (int)$failed_course['student_id'],
                            (int)$failed_course['course_id'],
                            $result_id
                        );
                    }
                    db()->commit();
                    refresh_summary((int)$result['student_id'],(int)$result['semester_id']);
                    flash('success','The official result was published to the student.');
                }
            }
        }elseif($action==='publish_selected'){
            $ids=$_POST['result_ids']??[];
            if(!is_array($ids)||!$ids){
                flash('warning','Select at least one approved result to publish.');
            }else{
                $published=0;
                db()->beginTransaction();
                foreach(array_unique(array_map('intval',$ids)) as $result_id){
                    $result=db_one(
                        'SELECT r.*,e.student_id,co.semester_id FROM results r
                         JOIN enrolments e ON e.id=r.enrolment_id JOIN course_offerings co ON co.id=e.offering_id
                         WHERE r.id=?',
                        [$result_id]
                    );
                    if($result&&$result['status']==='approved'&&$result['final_mark']!==null&&$result['published_at']===null){
                        $updated=db_run(
                            'UPDATE results SET published_at=CURRENT_TIMESTAMP,published_by=? WHERE id=? AND status="approved" AND published_at IS NULL',
                            [current_user()['id'],$result_id]
                        );
                        if($updated){
                            $published++;
                            refresh_summary((int)$result['student_id'],(int)$result['semester_id']);
                            $student_user=db_one(
                                'SELECT u.id FROM students s JOIN users u ON u.id=s.user_id WHERE s.id=?',
                                [(int)$result['student_id']]
                            );
                            if($student_user){
                                db_run(
                                    'INSERT INTO notifications (user_id,message,link) VALUES (?,?,?)',
                                    [(int)$student_user['id'],'An official final result has been published for you.','/student/results.php']
                                );
                            }
                            audit_log(current_user()['id'],'final_result_published','Published result '.$result_id);
                        }
                    }
                }
                db()->commit();
                flash($published?'success':'warning',$published?'Published '.$published.' approved result(s).':'No eligible approved results were published.');
            }
        }elseif($action==='correct_result'){
            $result_id=(int)($_POST['result_id']??0);
            $reason=trim((string)($_POST['reason']??''));
            $coursework_raw=trim((string)($_POST['coursework_mark']??''));
            $exam_raw=trim((string)($_POST['exam_mark']??''));
            $result=db_one(
                'SELECT r.*,e.student_id,co.semester_id FROM results r
                 JOIN enrolments e ON e.id=r.enrolment_id JOIN course_offerings co ON co.id=e.offering_id
                 WHERE r.id=?',
                [$result_id]
            );
            $coursework=$coursework_raw=== ''?null:(float)$coursework_raw;
            $exam=$exam_raw=== ''?null:(float)$exam_raw;
            if(strlen($reason)<5){
                flash('danger','Enter a correction reason of at least five characters.');
            }elseif(!$result||$result['status']!=='approved'){
                flash('danger','Only approved results can use this correction workflow.');
            }elseif(($coursework!==null&&($coursework<0||$coursework>40))||($exam!==null&&($exam<0||$exam>60))){
                flash('danger','Coursework must be 0–40 and examination marks 0–60.');
            }else{
                $computed=calculate_final_result($coursework,$exam);
                db()->beginTransaction();
                db_run(
                    'UPDATE results SET coursework_mark=?,exam_mark=?,final_mark=?,grade=?,grade_point=?,
                        published_at=NULL,published_by=NULL WHERE id=?',
                    [$coursework,$exam,$computed['final_mark'],$computed['grade'],$computed['grade_point'],$result_id]
                );
                db_run(
                    'INSERT INTO result_change_history
                     (result_id,previous_coursework_mark,new_coursework_mark,previous_exam_mark,new_exam_mark,previous_final_mark,new_final_mark,change_reason,changed_by)
                     VALUES (?,?,?,?,?,?,?,?,?)',
                    [$result_id,$result['coursework_mark'],$coursework,$result['exam_mark'],$exam,$result['final_mark'],$computed['final_mark'],$reason,current_user()['id']]
                );
                audit_log(current_user()['id'],'admin_result_corrected','Corrected result '.$result_id.': '.$reason);
                $student_user=db_one(
                    'SELECT u.id FROM students s JOIN users u ON u.id=s.user_id WHERE s.id=?',
                    [(int)$result['student_id']]
                );
                if($student_user){
                    db_run(
                        'INSERT INTO notifications (user_id,message,link) VALUES (?,?,?)',
                        [
                            (int)$student_user['id'],
                            'Your final result was corrected. If it was previously published, an authorized publication officer must republish it.',
                            '/student/results.php'
                        ]
                    );
                }
                db()->commit();
                refresh_summary((int)$result['student_id'],(int)$result['semester_id']);
                flash('success','The corrected result was saved and audited. Any previous publication was withdrawn pending republication.');
            }
        }
    }
    $params=$_GET;
    redirect('/admin/results.php?'.http_build_query($params));
}

$base='
 FROM enrolments e
 JOIN students s ON s.id=e.student_id
 JOIN users u ON u.id=s.user_id
 JOIN programmes p ON p.id=s.programme_id
 JOIN departments d ON d.id=p.department_id
 JOIN faculties f ON f.id=d.faculty_id
 JOIN course_offerings co ON co.id=e.offering_id
 JOIN courses c ON c.id=co.course_id
 JOIN semesters se ON se.id=co.semester_id
 LEFT JOIN results r ON r.enrolment_id=e.id';
$conditions=['e.status="enrolled"'];
$params=[];
if($semester_id){$conditions[]='co.semester_id=?';$params[]=$semester_id;}
if($academic_year!==''){$conditions[]='se.academic_year=?';$params[]=$academic_year;}
if($faculty_id){$conditions[]='d.faculty_id=?';$params[]=$faculty_id;}
if($department_id){$conditions[]='p.department_id=?';$params[]=$department_id;}
if($programme_id){$conditions[]='s.programme_id=?';$params[]=$programme_id;}
if($date_from!==''){$conditions[]='DATE(COALESCE(r.published_at,r.approved_at,r.submitted_at))>=?';$params[]=$date_from;}
if($date_to!==''){$conditions[]='DATE(COALESCE(r.published_at,r.approved_at,r.submitted_at))<=?';$params[]=$date_to;}
$where=' WHERE '.implode(' AND ',$conditions);

$total_row=db_one('SELECT COUNT(DISTINCT e.student_id) AS count'.$base.$where,$params);
$total_records_row=db_one('SELECT COUNT(*) AS count'.$base.$where,$params);
$published_row=db_one('SELECT COUNT(*) AS count'.$base.$where.' AND r.status="approved" AND r.published_at IS NOT NULL',$params);
$pending_row=db_one('SELECT COUNT(*) AS count'.$base.$where.' AND r.status="submitted"',$params);
$incomplete_row=db_one('SELECT COUNT(*) AS count'.$base.$where.' AND (r.id IS NULL OR r.final_mark IS NULL OR r.status IN ("provisional","returned"))',$params);
$approved_row=db_one('SELECT COUNT(*) AS count'.$base.$where.' AND r.status="approved" AND r.published_at IS NULL',$params);
$total=(int)$total_row['count'];$total_records=(int)$total_records_row['count'];$published=(int)$published_row['count'];$pending=(int)$pending_row['count'];$incomplete=(int)$incomplete_row['count'];$approved=(int)$approved_row['count'];
$published_percent=$total_records>0?round($published/$total_records*100,1):0;
$pending_percent=$total_records>0?round($pending/$total_records*100,1):0;
$incomplete_percent=$total_records>0?round($incomplete/$total_records*100,1):0;

$status_conditions=$conditions;
$status_params=$params;
if($status==='submitted'||$status==='under_review'||$status==='pending'){$status_conditions[]='r.status="submitted"';}
elseif($status==='approved'){$status_conditions[]='r.status="approved" AND r.published_at IS NULL';}
elseif($status==='published'){$status_conditions[]='r.status="approved" AND r.published_at IS NOT NULL';}
elseif($status==='returned'){$status_conditions[]='r.status="returned"';}
elseif($status==='incomplete'){$status_conditions[]='(r.id IS NULL OR r.final_mark IS NULL OR r.status IN ("provisional","returned"))';}
if($search!==''){
    $status_conditions[]='(s.student_number LIKE ? OR s.registration_number LIKE ? OR CONCAT(u.first_name," ",u.last_name) LIKE ? OR c.code LIKE ? OR c.name LIKE ?)';
    $needle='%'.$search.'%';
    $status_params=array_merge($status_params,[$needle,$needle,$needle,$needle,$needle]);
}
$status_where=' WHERE '.implode(' AND ',$status_conditions);
$order=[
    'student'=>'u.last_name,u.first_name',
    'registration'=>'s.student_number',
    'course'=>'c.code,c.name',
    'mark'=>'r.final_mark DESC',
    'published'=>'r.published_at DESC',
][$sort];
$rows=db_all(
    'SELECT r.id AS result_id,r.coursework_mark,r.exam_mark,r.final_mark,r.grade,r.grade_point,r.status,r.submitted_at,r.approved_at,r.published_at,r.review_comment,
            e.id AS enrolment_id,s.student_number,s.registration_number,u.first_name,u.last_name,p.name AS programme_name,
            d.name AS department_name,f.name AS faculty_name,c.code,c.name AS course_name,c.credit_units,
            se.academic_year,se.name AS semester_name'
    .$base.$status_where.' ORDER BY '.$order,
    $status_params
);

if(($_GET['export']??'')==='csv'){
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="edualert-final-results.csv"');
    $out=fopen('php://output','w');
    fputcsv($out,['Registration','Student','Programme','Department','Course Code','Course','Semester','Final Mark','Grade','Grade Point','Approval Status','Publication Status']);
    foreach($rows as $row){
        fputcsv($out,[
            $row['student_number'],$row['first_name'].' '.$row['last_name'],$row['programme_name'],$row['department_name'],
            $row['code'],$row['course_name'],$row['academic_year'].' '.$row['semester_name'],$row['final_mark'],$row['grade'],$row['grade_point'],
            ucfirst($row['status']??'provisional'),$row['published_at']?'Published':'Not published'
        ]);
    }
    fclose($out);exit;
}

$view_id=(int)($_GET['view_result_id']??0);
$view_row=null;$assessment_rows=[];$result_history=[];$change_history=[];$summary=null;
if($view_id){
    $view_row=db_one(
        'SELECT r.*,e.id AS enrolment_id,e.student_id,s.student_number,s.registration_number,u.first_name,u.last_name,
                p.name AS programme_name,d.name AS department_name,c.code,c.name AS course_name,c.credit_units,
                se.academic_year,se.name AS semester_name'
        .$base.' WHERE r.id=?',
        [$view_id]
    );
    if($view_row){
        $assessment_rows=db_all(
            'SELECT a.title,a.type,a.component_type,a.max_marks,am.marks_obtained,am.status,am.approval_status,am.feedback
             FROM assessment_marks am JOIN assessments a ON a.id=am.assessment_id
             WHERE am.enrolment_id=? ORDER BY a.component_type,a.title',
            [(int)$view_row['enrolment_id']]
        );
        $change_history=db_all(
            'SELECT rch.*,u.first_name,u.last_name FROM result_change_history rch
             JOIN users u ON u.id=rch.changed_by WHERE rch.result_id=? ORDER BY rch.changed_at DESC',
            [$view_id]
        );
        $summary=db_one('SELECT semester_gpa,cgpa FROM semester_summaries WHERE student_id=? AND semester_id=(SELECT semester_id FROM course_offerings co JOIN enrolments e ON e.id=? AND co.id=e.offering_id)',[(int)$view_row['student_id'],(int)$view_row['enrolment_id']]);
    }
}

$overview=[
    'Published'=>$published,
    'Approved'=>$approved,
    'Pending'=>$pending,
];
$overview=array_filter($overview,static fn($value)=>$value>0);
$activity=db_all(
    'SELECT al.action,al.details,al.created_at,u.username,u.first_name,u.last_name
     FROM audit_logs al LEFT JOIN users u ON u.id=al.user_id
     WHERE (al.action LIKE "%result%" OR al.action LIKE "%mark_sheet%")
       AND (al.action LIKE "%published%" OR al.action LIKE "%approved%" OR al.action LIKE "%returned%" OR al.action LIKE "%submitted%")
     ORDER BY al.created_at DESC LIMIT 8'
);
$export_params=$_GET;$export_params['export']='csv';$export_url='?'.http_build_query($export_params);
$page_title='Final Results';
include __DIR__.'/../includes/header.php';
include __DIR__.'/../includes/sidebar.php';
?>
<style>
.admin-results-topbar{background:#fff;color:var(--text);border-bottom-color:var(--border)}
.admin-results-topbar .btn{color:var(--text)!important}
.admin-results-page{max-width:1500px;margin:0 auto}
.admin-results-heading{display:flex;align-items:center;justify-content:space-between;gap:18px;margin-bottom:22px}
.admin-results-title{display:flex;align-items:flex-start;gap:13px}
.admin-results-title-icon{display:grid;width:48px;height:48px;place-items:center;border:1px solid #eee7ed;border-radius:14px;background:#fff;color:var(--maroon);font-size:22px;line-height:1;box-shadow:var(--shadow)}
.admin-results-title h1{color:#24212a;font-size:27px}
.admin-results-title p{color:var(--muted);font-size:12px}
.admin-results-period-form{display:flex;align-items:end;gap:8px;flex-wrap:wrap}
.admin-results-period-form label,.admin-results-search-form label{display:block;color:#66616a;font-size:10px;font-weight:700;margin-bottom:5px}
.admin-results-period-form .form-select{min-width:120px;font-size:12px}
.admin-results-period-form input[type=date]{width:135px;font-size:11px}
.admin-results-period-form .btn{font-size:11px;white-space:nowrap}
.admin-results-summary{margin-bottom:16px}
.admin-results-stat{height:100%;min-height:88px;display:flex;align-items:center;gap:12px;padding:14px 16px;text-decoration:none;color:#241e20}
.admin-results-stat-icon{width:42px;height:42px;flex:0 0 42px;display:grid;place-items:center;border-radius:12px;background:#f5f1f4;color:var(--maroon);font-size:18px}
.admin-results-stat strong,.admin-results-stat span{display:block}
.admin-results-stat strong{font-family:'Montserrat',sans-serif;color:#29252c;font-size:21px;line-height:1.2}
.admin-results-stat span{color:#66616a;font-size:11px;margin-top:3px}
.admin-results-tabs{display:flex;gap:7px;overflow-x:auto;border-bottom:1px solid #e8e4e8;margin-bottom:12px}
.admin-results-tabs a{border:0;border-bottom:2px solid transparent;border-radius:0;background:transparent;color:#66616a;font-size:12px;padding:10px 12px;text-decoration:none;white-space:nowrap}
.admin-results-tabs a.active{background:transparent;color:var(--maroon);border-bottom-color:var(--maroon);font-weight:700}
.admin-results-search-form{display:grid;grid-template-columns:minmax(210px,1.8fr) repeat(3,minmax(130px,.7fr)) auto;gap:12px;align-items:end;padding:15px;margin-bottom:12px}
.admin-results-search{height:38px;display:flex;align-items:center;gap:8px;border:1px solid #dfe1e5;border-radius:7px;padding:0 10px;color:#817780}
.admin-results-search input{width:100%;min-width:0;border:0;outline:0;font-size:11px}
.admin-results-search-form .form-select{font-size:11px}
.admin-results-table-panel{padding:0;overflow:hidden}
.admin-results-table{min-width:850px;margin:0}
.admin-results-table thead th{background:#f8f7f8;color:#69636c;border-color:#ebe8eb;font-size:10px;font-weight:700;letter-spacing:.035em;padding:12px 12px;white-space:nowrap;text-transform:uppercase}
.admin-results-table tbody td{border-color:#f0edf0;padding:12px;font-size:11px;vertical-align:middle}
.admin-results-table tbody tr:nth-child(even){background:#fdfcfd}
.admin-results-table tbody tr:hover{background:#faf8fa}
.admin-results-status{display:inline-flex;align-items:center;border-radius:20px;padding:4px 8px;background:#eee;color:#555;font-size:10px;font-weight:700;white-space:nowrap}
.admin-results-status.published{background:#eef7f1;color:#367950}
.admin-results-status.approved{background:#f0f5fb;color:#466689}
.admin-results-status.pending,.admin-results-status.submitted{background:#fff7e8;color:#946d24}
.admin-results-status.returned,.admin-results-status.incomplete,.admin-results-status.provisional{background:#fff3ef;color:#a75c46}
.admin-results-table-footer{display:flex;align-items:center;justify-content:space-between;padding:12px 16px;color:#6b6670;font-size:11px}
.admin-results-empty{min-height:165px;display:flex;align-items:center;justify-content:center;flex-direction:column;gap:8px;padding:24px;text-align:center;color:var(--muted)}
.admin-results-empty i{display:grid;width:44px;height:44px;place-items:center;border-radius:13px;background:#f5f1f4;color:var(--maroon);font-size:20px}
.admin-results-empty span{font-size:12px}
.admin-results-detail{overflow:hidden}
.admin-results-detail-heading{display:flex;align-items:center;justify-content:space-between;background:#faf9fa;color:#29252c;padding:15px 18px;border-bottom:1px solid #eee}
.admin-results-detail-heading h2{color:#29252c}
.admin-results-detail-heading span{font-size:9px;letter-spacing:.1em}
.admin-results-detail-list{margin:0}
.admin-results-detail-list dt{font-size:10px;color:#777;margin-top:8px}
.admin-results-detail-list dd{font-size:12px;margin:2px 0 0}
.admin-results-bottom{margin-top:16px}
.admin-results-overview,.admin-results-activity,.admin-results-actions-panel{height:100%;overflow:hidden}
.admin-results-panel-heading{display:flex;align-items:center;gap:8px;background:#faf9fa;color:#4b454d;padding:12px 14px;border-bottom:1px solid #eee}
.admin-results-panel-heading h2{font-family:'Inter',sans-serif;font-size:12px;font-weight:600;margin:0}
.admin-results-panel-body{padding:12px}
.admin-results-chart-wrap{height:142px;position:relative}
.admin-results-chart-wrap canvas{width:100%!important;height:100%!important}
.admin-results-chart-center{position:absolute;inset:0;display:grid;place-content:center;text-align:center;pointer-events:none;color:#17151a;font-size:21px;font-weight:700}
.admin-results-chart-center small{display:block;font-size:9px;font-weight:500}
.admin-results-activity-list{max-height:174px;overflow:auto;padding:2px 12px}
.admin-results-activity-item{display:flex;align-items:flex-start;gap:9px;border-bottom:1px solid #eee;padding:10px 0}
.admin-results-activity-item:last-child{border-bottom:0}
.admin-results-activity-item>i{color:var(--maroon);font-size:12px}
.admin-results-activity-item strong,.admin-results-activity-item small{display:block}
.admin-results-activity-item strong{font-size:10px;font-weight:500}
.admin-results-activity-item small{color:#777;font-size:9px;margin-top:3px}
.admin-results-action-list{display:grid;gap:7px}
.admin-results-action-list .btn{display:flex;align-items:center;gap:8px;justify-content:flex-start;background:#fff;color:var(--maroon);border:1px solid #e8e1e7;font-size:11px}
.admin-results-action-list .btn:hover{background:#f8f4f7;color:var(--maroon);border-color:#d9cad5}
@media(max-width:1100px){.admin-results-heading{align-items:flex-start;flex-direction:column}.admin-results-period-form{width:100%}.admin-results-search-form{grid-template-columns:repeat(2,minmax(0,1fr))}}
@media(max-width:575px){.admin-results-period-form>*{flex:1 1 43%}.admin-results-search-form{grid-template-columns:1fr}.admin-results-title h1{font-size:23px}.admin-results-stat{padding:12px}}
@media print{.sidebar,.admin-results-topbar,.admin-results-period-form,.admin-results-search-form,.admin-results-tabs,.admin-results-actions-panel,.admin-results-table-footer,.admin-results-detail{display:none!important}.main-shell{margin:0!important}.page-content{padding:0!important}.admin-results-table-panel,.admin-results-stat,.admin-results-overview,.admin-results-activity{box-shadow:none!important;break-inside:avoid}.admin-results-table{min-width:0}.admin-results-table thead th{background:#eee!important;color:#111!important}}
</style>
<main class="main-shell">
<header class="topbar admin-results-topbar"><div class="d-flex align-items-center gap-2"><button class="btn d-lg-none text-white" onclick="toggleSidebar()"><i class="bi bi-list"></i></button><strong><?=e($page_title)?></strong></div><div class="user-chip"><div class="initials"><?=e($initials)?></div><strong><?=e($full_name)?></strong></div></header>
<div class="page-content admin-results-page">
<?php if(!empty($_SESSION['flash'])){$flash=$_SESSION['flash'];unset($_SESSION['flash']);?><div class="alert alert-<?=e($flash['type'])?>"><?=e($flash['message'])?></div><?php }?>
<div class="admin-results-heading">
    <div class="admin-results-title"><i class="bi bi-trophy-fill admin-results-title-icon"></i><div><h1 class="h3 mb-1">Final Results</h1><p class="mb-0">View and manage official academic results</p></div></div>
    <form class="admin-results-period-form" method="get">
        <input type="hidden" name="faculty_id" value="<?=$faculty_id?>"><input type="hidden" name="programme_id" value="<?=$programme_id?>"><input type="hidden" name="status" value="<?=e($status)?>">
        <?php if($search!==''):?><input type="hidden" name="q" value="<?=e($search)?>"><?php endif;?>
        <div><label for="academicYearFilter">Academic year</label><select class="form-select" id="academicYearFilter" name="academic_year" onchange="document.getElementById('semesterFilter').value='0'"><option value="">All Years</option><?php foreach($academic_years as $year):?><option value="<?=e($year['academic_year'])?>" <?=$academic_year===$year['academic_year']?'selected':''?>><?=e($year['academic_year'])?></option><?php endforeach;?></select></div>
        <div><label for="semesterFilter">Semester</label><select class="form-select" id="semesterFilter" name="semester_id" onchange="const option=this.options[this.selectedIndex];if(option.dataset.year){document.getElementById('academicYearFilter').value=option.dataset.year}"><option value="0" <?=$semester_id===0?'selected':''?>>All Semesters</option><?php foreach($semesters as $semester):?><option value="<?=(int)$semester['id']?>" data-year="<?=e($semester['academic_year'])?>" <?=$semester_id===(int)$semester['id']?'selected':''?>><?=e($semester['name'])?></option><?php endforeach;?></select></div>
        <div><label for="dateFrom">From</label><input class="form-control" type="date" id="dateFrom" name="date_from" value="<?=e($date_from)?>"></div>
        <div><label for="dateTo">To</label><input class="form-control" type="date" id="dateTo" name="date_to" value="<?=e($date_to)?>"></div>
        <button class="btn btn-maroon"><i class="bi bi-calendar3 me-1"></i>Filter by Date</button>
    </form>
</div>
<div class="row g-3 admin-results-summary">
<div class="col-sm-6 col-xl-3"><div class="card admin-results-stat"><div class="admin-results-stat-icon"><i class="bi bi-mortarboard"></i></div><div><strong><?=number_format($total)?></strong><span>Total Students</span></div></div></div>
<a class="col-sm-6 col-xl-3 text-decoration-none" href="?<?=e(http_build_query(array_merge($_GET,['status'=>'published'])))?>"><div class="card admin-results-stat"><div class="admin-results-stat-icon"><i class="bi bi-check2-circle"></i></div><div><strong><?=number_format($published)?></strong><span>Results Published · <?=number_format($published_percent,1)?>%</span></div></div></a>
<a class="col-sm-6 col-xl-3 text-decoration-none" href="?<?=e(http_build_query(array_merge($_GET,['status'=>'pending'])))?>"><div class="card admin-results-stat"><div class="admin-results-stat-icon"><i class="bi bi-clock-fill"></i></div><div><strong><?=number_format($pending)?></strong><span>Pending Approval · <?=number_format($pending_percent,1)?>%</span></div></div></a>
<a class="col-sm-6 col-xl-3 text-decoration-none" href="?<?=e(http_build_query(array_merge($_GET,['status'=>'incomplete'])))?>"><div class="card admin-results-stat"><div class="admin-results-stat-icon"><i class="bi bi-exclamation-circle-fill"></i></div><div><strong><?=number_format($incomplete)?></strong><span>Incomplete Results · <?=number_format($incomplete_percent,1)?>%</span></div></div></a>
</div>
<div class="admin-results-tabs" role="tablist">
<?php foreach(['all'=>'All Results','approved'=>'Approved','published'=>'Published','pending'=>'Pending','returned'=>'Returned'] as $key=>$label):?><a class="<?=$status=== $key?'active':''?>" href="?<?=e(http_build_query(array_merge($_GET,['status'=>$key])))?>"><?=e($label)?></a><?php endforeach;?>
</div>
<form class="card admin-results-search-form" method="get">
<input type="hidden" name="academic_year" value="<?=e($academic_year)?>"><input type="hidden" name="semester_id" value="<?=$semester_id?>"><input type="hidden" name="date_from" value="<?=e($date_from)?>"><input type="hidden" name="date_to" value="<?=e($date_to)?>">
<div><label for="resultsSearch">Search</label><div class="admin-results-search"><i class="bi bi-search"></i><input id="resultsSearch" type="search" name="q" value="<?=e($search)?>" placeholder="Search by course, student or registration number"></div></div>
<div><label for="facultyFilter">Faculty</label><select class="form-select" id="facultyFilter" name="faculty_id" onchange="document.getElementById('programmeFilter').value='0';this.form.submit()"><option value="0">All Faculties</option><?php foreach($faculties as $faculty):?><option value="<?=(int)$faculty['id']?>" <?=$faculty_id===(int)$faculty['id']?'selected':''?>><?=e($faculty['name'])?></option><?php endforeach;?></select></div>
<div><label for="programmeFilter">Programme</label><select class="form-select" id="programmeFilter" name="programme_id"><option value="0">All Programmes</option><?php foreach($programmes as $programme):?><option value="<?=(int)$programme['id']?>" <?=$programme_id===(int)$programme['id']?'selected':''?>><?=e($programme['name'])?></option><?php endforeach;?></select></div>
<div><label for="statusFilter">Status</label><select class="form-select" id="statusFilter" name="status"><?php foreach(['all'=>'All Statuses','approved'=>'Approved','published'=>'Published','pending'=>'Pending','returned'=>'Returned','incomplete'=>'Incomplete'] as $key=>$label):?><option value="<?=e($key)?>" <?=$status===$key?'selected':''?>><?=e($label)?></option><?php endforeach;?></select></div>
<div><label>&nbsp;</label><button class="btn btn-maroon"><i class="bi bi-search me-1"></i>Search</button></div>
</form>
<div class="card admin-results-table-panel">
<form method="post" id="publishResultsForm"><?=csrf_field()?><input type="hidden" name="action" value="publish_selected">
<div class="table-responsive"><table class="table admin-results-table"><thead><tr><th><?php if($can_publish_results):?><input class="form-check-input" type="checkbox" aria-label="Select all eligible results" onclick="document.querySelectorAll('.result-select').forEach(i=>i.checked=this.checked)"><?php endif;?></th><th>Student No.</th><th>Student Name</th><th>Course</th><th>Semester</th><th>Final Mark (%)</th><th>Status</th><th>Approved On</th><th>Action</th></tr></thead><tbody>
<?php if(!$rows):?><tr><td colspan="9"><div class="admin-results-empty"><i class="bi bi-clipboard2-x"></i><span>No academic result records match these filters.</span></div></td></tr><?php endif;?>
<?php foreach($rows as $row):?>
<tr><td><?php if($can_publish_results&&$row['status']==='approved'&&$row['published_at']===null&&$row['result_id']):?><input class="form-check-input result-select" type="checkbox" name="result_ids[]" value="<?=(int)$row['result_id']?>"><?php endif;?></td>
<td><?=e($row['student_number'])?></td><td><?=e($row['first_name'].' '.$row['last_name'])?></td><td><strong><?=e($row['code'])?></strong> - <?=e($row['course_name'])?></td><td><?=e($row['semester_name'])?></td><td><?=e($row['final_mark']===null?'—':number_format((float)$row['final_mark'],2))?></td><td><?php $display_status=$row['published_at']?'published':($row['status']==='approved'?'approved':($row['status']==='submitted'?'pending':($row['status']??'incomplete')));?><span class="admin-results-status <?=e($display_status)?>"><i class="bi <?=$display_status==='published'?'bi-check-circle-fill':($display_status==='approved'?'bi-check-circle-fill':($display_status==='pending'?'bi-clock-fill':'bi-exclamation-circle-fill'))?> me-1"></i><?=e(ucfirst($display_status))?></span></td><td><?=e($row['approved_at']?date('d M Y',strtotime($row['approved_at'])):'—')?></td><td><?php if($row['result_id']):?><a class="btn btn-sm btn-outline-secondary" href="?<?=e(http_build_query(array_merge($_GET,['view_result_id'=>(int)$row['result_id']])))?>"><i class="bi bi-eye me-1"></i>View</a><?php else:?><span class="text-muted">—</span><?php endif;?><?php if($can_publish_results&&$row['status']==='approved'&&$row['published_at']===null&&$row['result_id']):?><button class="btn btn-sm btn-maroon ms-1" type="submit" name="publish_result_id" value="<?=(int)$row['result_id']?>">Publish</button><?php endif;?></td></tr><?php endforeach;?>
</tbody></table></div>
<div class="admin-results-table-footer"><span><?=number_format(count($rows))?> result record(s)</span><?php if($can_publish_results):?><button class="btn btn-maroon btn-sm" type="submit" name="action" value="publish_selected">Publish Selected</button><?php endif;?></div>
</form></div>

<?php if($view_row):?>
<section class="card admin-results-detail mb-4">
<div class="admin-results-detail-heading"><div><span>STUDENT RESULT DETAIL</span><h2 class="h5 mb-0"><?=e($view_row['first_name'].' '.$view_row['last_name'])?></h2></div><a class="btn btn-sm btn-outline-secondary" href="?<?=e(http_build_query(array_diff_key($_GET,['view_result_id'=>true])))?>"><i class="bi bi-x-lg"></i></a></div>
<div class="row g-3 p-3 p-lg-4"><div class="col-md-4"><dl class="admin-results-detail-list"><dt>Registration</dt><dd><?=e($view_row['registration_number'])?></dd><dt>Programme</dt><dd><?=e($view_row['programme_name'])?></dd><dt>Department</dt><dd><?=e($view_row['department_name'])?></dd></dl></div><div class="col-md-4"><dl class="admin-results-detail-list"><dt>Academic period</dt><dd><?=e($view_row['academic_year'].' '.$view_row['semester_name'])?></dd><dt>Course</dt><dd><?=e($view_row['code'].' - '.$view_row['course_name'])?></dd><dt>Credit units</dt><dd><?=e($view_row['credit_units'])?></dd></dl></div><div class="col-md-4"><dl class="admin-results-detail-list"><dt>Semester GPA</dt><dd><?=e($summary&&$summary['semester_gpa']!==null?number_format((float)$summary['semester_gpa'],2):'—')?></dd><dt>CGPA</dt><dd><?=e($summary&&$summary['cgpa']!==null?number_format((float)$summary['cgpa'],2):'—')?></dd><dt>Publication</dt><dd><?=e($view_row['published_at']?'Published':'Not published')?></dd></dl></div></div>
<div class="table-responsive px-3 px-lg-4"><table class="table admin-results-assessment-table"><thead><tr><th>Assessment</th><th>Type</th><th>Mark</th><th>Status</th><th>Approval</th></tr></thead><tbody><?php if(!$assessment_rows):?><tr><td colspan="5" class="text-muted">No assessment breakdown is available.</td></tr><?php endif;?><?php foreach($assessment_rows as $assessment):?><tr><td><?=e($assessment['title'])?></td><td><?=e(ucfirst($assessment['component_type']))?></td><td><?=e($assessment['marks_obtained']??'—')?> / <?=e($assessment['max_marks'])?></td><td><?=e(ucfirst($assessment['status']))?></td><td><?=e(ucfirst($assessment['approval_status']))?></td></tr><?php endforeach;?></tbody></table></div>
<?php if($can_approve_results):?><div class="p-3 p-lg-4 border-top"><h3 class="h6">Result correction</h3><p class="text-muted small">Corrections require an authorized reason and preserve the previous values in the audit history.</p><form method="post" class="row g-3"><?=csrf_field()?><input type="hidden" name="action" value="correct_result"><input type="hidden" name="result_id" value="<?=(int)$view_row['id']?>"><div class="col-md-3"><label class="form-label">Coursework / 40</label><input class="form-control" type="number" step="0.01" min="0" max="40" name="coursework_mark" value="<?=e($view_row['coursework_mark'])?>"></div><div class="col-md-3"><label class="form-label">Exam / 60</label><input class="form-control" type="number" step="0.01" min="0" max="60" name="exam_mark" value="<?=e($view_row['exam_mark'])?>"></div><div class="col-md-4"><label class="form-label">Correction reason</label><input class="form-control" name="reason" minlength="5" maxlength="1000" required placeholder="Explain the correction"></div><div class="col-md-2 d-flex align-items-end"><button class="btn btn-maroon w-100">Save Correction</button></div></form></div><?php endif;?>
</section>
<?php endif;?>

<div class="row g-3 admin-results-bottom">
<div class="col-lg-4"><section class="card admin-results-overview"><div class="admin-results-panel-heading"><i class="bi bi-bar-chart-fill"></i><h2>Results Overview</h2></div><div class="admin-results-panel-body"><div class="admin-results-chart-wrap"><?php if($overview):?><canvas id="resultsOverviewChart"></canvas><div class="admin-results-chart-center"><?=number_format($published_percent,0)?>%<small>Published</small></div><?php else:?><div class="admin-results-empty"><i class="bi bi-pie-chart"></i><span>No result processing data available.</span></div><?php endif;?></div></div></section></div>
<div class="col-lg-5"><section class="card admin-results-activity"><div class="admin-results-panel-heading"><i class="bi bi-file-earmark-text-fill"></i><h2>Recent Activities</h2></div><div class="admin-results-activity-list"><?php if(!$activity):?><div class="admin-results-empty"><i class="bi bi-clock-history"></i><span>No recent activity.</span></div><?php endif;?><?php foreach($activity as $item):?><div class="admin-results-activity-item"><i class="bi bi-circle-fill"></i><div><strong><?=e($item['details']?:ucfirst(str_replace('_',' ',$item['action'])))?></strong><small><?=e($item['first_name']&&$item['last_name']?$item['first_name'].' '.$item['last_name']:($item['username']??'System'))?> · <?=e(date('d M Y H:i',strtotime($item['created_at'])))?></small></div></div><?php endforeach;?></div></section></div>
<div class="col-lg-3"><section class="card admin-results-actions-panel"><div class="admin-results-panel-heading"><i class="bi bi-download"></i><h2>Actions</h2></div><div class="admin-results-panel-body"><div class="admin-results-action-list"><a class="btn" href="<?=e($export_url)?>"><i class="bi bi-file-earmark-spreadsheet"></i>Export Results (CSV)</a><button class="btn" type="button" onclick="window.print()"><i class="bi bi-file-earmark-text"></i>Generate Results Report</button><button class="btn" type="button" onclick="window.print()"><i class="bi bi-printer-fill"></i>Print Results</button></div></div></section></div>
</div>
</div>
<?php if($overview):?><script src="https://cdn.jsdelivr.net/npm/chart.js"></script><script>new Chart(document.getElementById('resultsOverviewChart'),{type:'doughnut',data:{labels:<?=json_encode(array_keys($overview),JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_AMP|JSON_HEX_QUOT)?>,datasets:[{data:<?=json_encode(array_values($overview))?>,backgroundColor:['#2eaf71','#3b82f6','#f5a623','#bfa6b5'],borderColor:'#fff',borderWidth:3}]},options:{responsive:true,maintainAspectRatio:false,cutout:'68%',plugins:{legend:{position:'right',labels:{boxWidth:8,usePointStyle:true,pointStyle:'circle',font:{family:'Inter',size:10},generateLabels(chart){const dataset=chart.data.datasets[0];return chart.data.labels.map((label,index)=>({text:`${label} ${Number(dataset.data[index]).toLocaleString()}`,fillStyle:dataset.backgroundColor[index],strokeStyle:dataset.borderColor,lineWidth:dataset.borderWidth,hidden:false,index}));}}}}}});</script><?php endif;?>
<?php include __DIR__.'/../includes/footer.php';?>
