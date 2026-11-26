<?php
require_once '../config/database.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

$procedureId=(int)($_POST['procedure']??$_GET['procedure']??0);
$date=(string)($_POST['date']??$_GET['date']??'');
$time=(string)($_POST['time']??'');
$procedure=$procedureId?db_one($conn,"SELECT duration FROM procedures WHERE id={$procedureId} AND active=1 LIMIT 1"):null;
$doctorChoice=(string)($_POST['dentist_id']??$_GET['dentist_id']??''); $anyDoctor=$doctorChoice==='any';
$dentistId=$anyDoctor?0:(int)$doctorChoice;
$location=trim((string)($_POST['location']??$_GET['location']??''));
$token=booking_hold_token();
$duration=max(15,(int)($procedure['duration']??45));
$branchDentists=$anyDoctor?dentists_for_branch($conn,$location):[];
$availableForBranch=static function() use($anyDoctor,$branchDentists,$dentistId,$date,$duration,$token): array {
    if(!$anyDoctor)return booking_available_slots($GLOBALS['conn'],$dentistId,$date,$duration,$token);
    $slots=[];foreach($branchDentists as $provider){foreach(booking_available_slots($GLOBALS['conn'],(int)$provider['id'],$date,$duration,$token) as $slot){$slot['dentist_id']=(int)$provider['id'];$slots[$slot['time']]=$slot;}}
    return array_values($slots);
};

if(isset($_POST['reserve'])){
    if(!$anyDoctor&&!dentist_belongs_to_branch($conn,$dentistId,$location)){
        http_response_code(400);
        echo json_encode(['ok'=>false,'message'=>'Choose a doctor from this branch first.','slots'=>[]]);
        exit;
    }
    if($anyDoctor){foreach($availableForBranch() as $slot)if($slot['time']===$time){$dentistId=(int)$slot['dentist_id'];break;}}
    $offered=false;foreach(booking_available_slots($conn,$dentistId,$date,$duration,$token) as $slot)if($slot['time']===$time){$offered=true;break;}
    if(!$dentistId||!$offered||!dentist_belongs_to_branch($conn,$dentistId,$location)||!booking_acquire_slot($conn,$dentistId,$date,$time,$duration,$token,600)){
        http_response_code(409);
        echo json_encode(['ok'=>false,'message'=>'Someone just reserved that time. Please choose another available time.','slots'=>$anyDoctor?$availableForBranch():booking_available_slots($conn,$dentistId,$date,$duration,$token)]);
        exit;
    }
    $_SESSION['booking_location']=trim((string)($_POST['location']??''));
    $_SESSION['booking_lock']=['dentist_id'=>$dentistId,'date'=>$date,'time'=>$time,'expires'=>time()+600,'location'=>$location];
    echo json_encode(['ok'=>true,'message'=>'Time reserved for 10 minutes.','slots'=>$availableForBranch(),'expires_in'=>600]);
    exit;
}

if(!$anyDoctor&&!dentist_belongs_to_branch($conn,$dentistId,$location)){
    echo json_encode(['ok'=>true,'slots'=>[],'server_time'=>date(DATE_ATOM)]);
    exit;
}
echo json_encode(['ok'=>true,'slots'=>$availableForBranch(),'server_time'=>date(DATE_ATOM)]);
