<?php
require_once __DIR__.'/../config.php';require_once __DIR__.'/../includes/db.php';require_once __DIR__.'/../includes/helpers.php';require_once __DIR__.'/../includes/auth.php';auth_start();
header('Content-Type: application/json');$user=current_user();if(!$user){http_response_code(401);echo json_encode(['error'=>'Unauthorized']);exit;}
$levels=db_all('SELECT ra.risk_level,COUNT(*) AS count FROM risk_assessments ra JOIN (SELECT student_id,MAX(id) id FROM risk_assessments GROUP BY student_id) latest ON latest.id=ra.id GROUP BY ra.risk_level');
echo json_encode(['levels'=>$levels]);
