<?php
require_once __DIR__.'/../config.php';require_once __DIR__.'/../includes/db.php';require_once __DIR__.'/../includes/helpers.php';require_once __DIR__.'/../includes/auth.php';require_once __DIR__.'/../includes/risk.php';require_role('admin');
require_once __DIR__.'/../includes/spreadsheet.php';
$type=$_POST['type']??$_GET['type']??'Students';$preview=$_SESSION['import_preview']??null;
if($_SERVER['REQUEST_METHOD']==='POST'){
    if(!csrf_check()){flash('danger','Invalid CSRF token');}
    elseif(($_POST['action']??'')==='validate'){
        if(!isset($_FILES['import_file'])||$_FILES['import_file']['error']!==UPLOAD_ERR_OK){flash('danger','Choose an Excel (.xlsx) or CSV file.');}
        else{
            $filename=$_FILES['import_file']['name'];
            $extension=strtolower(pathinfo($filename,PATHINFO_EXTENSION));
            try{
            if($extension==='xlsx'){
                $input_rows=read_xlsx_rows($_FILES['import_file']['tmp_name']);
                $headers=array_keys($input_rows[0]??[]);
                $data_rows=$input_rows;
            }elseif($extension==='csv'){
                $handle=fopen($_FILES['import_file']['tmp_name'],'r');
                $header=fgetcsv($handle);
                $headers=array_map('trim',$header?:[]);
                if(isset($headers[0]))$headers[0]=preg_replace('/^\xEF\xBB\xBF/','',$headers[0]);
                $data_rows=[];
                while(($data=fgetcsv($handle))!==false){
                    if(count($data)==count($headers))$data_rows[]=array_combine($headers,$data);
                }
                fclose($handle);
            }else{
                throw new RuntimeException('Unsupported file type. Upload an .xlsx workbook or .csv file.');
            }
            $required=['Students'=>['registration_number','student_number','first_name','last_name','email','programme_code','year','semester'],'Marks'=>['registration_number','course_code','semester','assessment_title','marks_obtained'],'Attendance'=>['registration_number','course_code','date','status']];
            $missing=array_diff($required[$type],$headers);$rows=[];$errors=[];
            if($missing){$errors[]= 'Missing columns: '.implode(', ',array_unique($missing));}
            $line=1;
            foreach($missing ? [] : $data_rows as $row){
                $line++;$reason='';
                if($type==='Students'){
                    if(!trim($row['registration_number'])||!trim($row['student_number'])||!trim($row['email']))$reason='Missing required student data';
                    elseif(db_one('SELECT id FROM users WHERE username=? OR email=?',[$row['registration_number'],$row['email']]))$reason='Duplicate registration number or email';
                }elseif($type==='Marks'){
                    $assessment=db_one('SELECT a.* FROM assessments a JOIN course_offerings co ON co.id=a.offering_id JOIN courses c ON c.id=co.course_id JOIN semesters se ON se.id=co.semester_id WHERE c.code=? AND se.academic_year=? AND a.title=?',[$row['course_code'],$row['semester'],$row['assessment_title']]);
                    if(!$assessment)$reason='Unknown course, semester or assessment';
                    elseif(!is_numeric($row['marks_obtained'])||(float)$row['marks_obtained']<0||(float)$row['marks_obtained']>(float)$assessment['max_marks'])$reason='Mark outside allowed range';
                }elseif($type==='Attendance'){
                    if(!in_array(strtolower($row['status']),['present','late','absent','excused'],true))$reason='Invalid attendance status';
                }
                if($reason)$errors[]='Row '.$line.': '.$reason;else$rows[]=$row;
            }
            db_run('INSERT INTO import_batches (type,filename,total_rows,saved_rows,failed_rows,user_id) VALUES (?,?,?,?,?,?)',[$type,$filename,$line-1,count($rows),count($errors),current_user()['id']]);$batch_id=(int)db()->lastInsertId();
            foreach($errors as $reason){db_run('INSERT INTO import_errors (batch_id,row_number,reason) VALUES (?,?,?)',[$batch_id,0,$reason]);}
            $_SESSION['import_preview']=['type'=>$type,'rows'=>$rows,'batch_id'=>$batch_id,'count'=>count($errors)];
            flash($errors?'warning':'success','Validated '.($line-1).' rows: '.count($rows).' valid, '.count($errors).' rejected.');
            }catch(Throwable $error){
                error_log($error->getMessage());
                flash('danger',$error instanceof RuntimeException?$error->getMessage():'Unable to read the uploaded file.');
            }
        }
    }elseif(($_POST['action']??'')==='import'){
        $preview=$_SESSION['import_preview']??null;if(!$preview){flash('danger','No validated import is available.');}else{
            $saved=0;
            foreach($preview['rows'] as $row){
                if($preview['type']==='Students'){
                    $programme=db_one('SELECT id FROM programmes WHERE code=?',[$row['programme_code']]);if(!$programme)continue;
                    try{db()->beginTransaction();db_run('INSERT INTO users (role,username,email,password_hash,first_name,last_name,status) VALUES ("student",?,?,?, ?,?, "active")',[$row['registration_number'],$row['email'],password_hash('Password@123',PASSWORD_DEFAULT),$row['first_name'],$row['last_name']]);$user_id=(int)db()->lastInsertId();db_run('INSERT INTO students (user_id,student_number,registration_number,programme_id,current_year,current_semester) VALUES (?,?,?,?,?,?)',[$user_id,$row['student_number'],$row['registration_number'],$programme['id'],$row['year'],$row['semester']]);db()->commit();$saved++;}catch(Throwable $e){db()->rollBack();error_log($e->getMessage());}
                }
            }
            db_run('UPDATE import_batches SET saved_rows=?,failed_rows=? WHERE id=?',[$saved,$preview['count'],$preview['batch_id']]);
            if($saved)recalculate_all('import');
            unset($_SESSION['import_preview']);audit_log(current_user()['id'],'csv_import','Imported '.$saved.' rows');
            flash('success',$saved.' valid rows imported.');
        }
    }redirect('/admin/import.php');
}
$preview=$_SESSION['import_preview']??null;$page_title='Data Import';include __DIR__.'/../includes/header.php';include __DIR__.'/../includes/sidebar.php';
?>
<main class="main-shell"><header class="topbar"><div class="d-flex align-items-center gap-2"><button class="btn d-lg-none" onclick="toggleSidebar()"><i class="bi bi-list"></i></button><strong><?=e($page_title)?></strong></div><div class="user-chip"><div class="initials"><?=e($initials)?></div><strong><?=e($full_name)?></strong></div></header><div class="page-content"><h1 class="h4">Data Import</h1><?php if(!empty($_SESSION['flash'])){$flash=$_SESSION['flash'];unset($_SESSION['flash']);?><div class="alert alert-<?=e($flash['type'])?>"><?=e($flash['message'])?></div><?php }?><div class="card p-4 mb-3"><form method="post" enctype="multipart/form-data"><?=csrf_field()?> <input type="hidden" name="action" value="validate"><div class="row g-3"><div class="col-md-4"><select class="form-select" name="type"><?php foreach(['Students','Marks','Attendance'] as $t):?><option <?=$type==$t?'selected':''?>><?=e($t)?></option><?php endforeach;?></select></div><div class="col-md-5"><label class="form-label" for="import-file">Excel workbook or CSV file</label><input class="form-control" id="import-file" type="file" name="import_file" accept=".xlsx,.csv,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet,text/csv" required></div><div class="col-md-3 d-flex align-items-end"><button class="btn btn-maroon">Validate</button></div></div></form></div><?php if($preview):?><div class="card p-4"><h2 class="h5">Preview (first 20 valid rows)</h2><div class="table-responsive"><table class="table"><tbody><?php foreach(array_slice($preview['rows'],0,20) as $row):?><tr><?php foreach($row as $value):?><td><?=e($value)?></td><?php endforeach;?></tr><?php endforeach;?></tbody></table></div><form method="post"><?=csrf_field()?> <input type="hidden" name="action" value="import"><button class="btn btn-maroon">Import Valid Rows</button></form></div><?php endif;?></div><?php include __DIR__.'/../includes/footer.php';?>
