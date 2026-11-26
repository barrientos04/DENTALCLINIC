<?php
require_once '../config/database.php';
require_login('staff');
if (($_SESSION['user']['role'] ?? '') === 'patient') redirect('../patient/booking.php');
$role=$_SESSION['user']['role']??'admin';
$userDisplayName=(string)($_SESSION['user']['fullname']??'User');
if($userDisplayName==='SmileWare Admin')$userDisplayName='Dr. Eugel Solleza';
$branchScope=$role==='admin'?'':trim((string)($_SESSION['user']['branch']??''));$branches=require '../config/branches.php';
$profileEditToken=$_SESSION['csrf']??=bin2hex(random_bytes(24));
if(isset($_POST['save_basic_patient'])){
    $patientId=(int)($_POST['basic_patient_id']??0);$name=trim((string)($_POST['fullname']??''));$email=strtolower(trim((string)($_POST['email']??'')));$phone=trim((string)($_POST['phone']??''));$dob=trim((string)($_POST['dob']??''));$gender=trim((string)($_POST['gender']??''));$address=trim((string)($_POST['address']??''));$insurance=trim((string)($_POST['insurance']??''));$allergies=trim((string)($_POST['allergies']??''));$conditions=trim((string)($_POST['conditions']??''));
    $isEditor=$role==='admin'||($role==='receptionist'&&$branchScope!=='');$accessSql=$role==='receptionist'&&$branchScope!==''?" AND EXISTS(SELECT 1 FROM appointments a WHERE a.user_id=u.id AND a.location='".$conn->real_escape_string($branchScope)."')":'';
    $existing=$isEditor&&$patientId?db_one($conn,"SELECT u.id,u.fullname,u.email,u.phone,p.dob,p.gender,p.address,p.insurance,p.allergies,p.conditions FROM users u LEFT JOIN patient_profiles p ON p.user_id=u.id WHERE u.id={$patientId} AND u.role='patient'{$accessSql} LIMIT 1"):null;
    if($existing&&$email===''&&strpos((string)$existing['email'],'walkin+')===0)$email=(string)$existing['email'];
    $emailEscaped=$conn->real_escape_string($email);$duplicateEmail=$email!==''?db_one($conn,"SELECT id FROM users WHERE email='{$emailEscaped}' AND id<>{$patientId} LIMIT 1"):null;
    $validDob=$dob===''||(preg_match('/^(\d{4})-(\d{2})-(\d{2})$/',$dob,$dateParts)&&checkdate((int)$dateParts[2],(int)$dateParts[3],(int)$dateParts[1]));
    if(!$isEditor||!hash_equals($profileEditToken,(string)($_POST['csrf']??''))||!$existing||$name===''||strlen($name)>120||!filter_var($email,FILTER_VALIDATE_EMAIL)||strlen($email)>190||$duplicateEmail||strlen($phone)>40||!$validDob||!in_array($gender,['','Female','Male','Other','Prefer not to say'],true)||strlen($address)>500||strlen($insurance)>150||strlen($allergies)>5000||strlen($conditions)>5000)flash('error','Patient information could not be updated. Check your branch access and the entered fields.');
    else{$dobValue=$dob===''?null:$dob;$oldValues=['fullname'=>$existing['fullname'],'email'=>$existing['email'],'phone'=>$existing['phone'],'dob'=>$existing['dob'],'gender'=>$existing['gender'],'address'=>$existing['address'],'insurance'=>$existing['insurance'],'allergies'=>$existing['allergies'],'conditions'=>$existing['conditions']];$stmt=$conn->prepare('UPDATE users SET fullname=?,email=?,phone=? WHERE id=?');$stmt->bind_param('sssi',$name,$email,$phone,$patientId);$ok=$stmt->execute();$stmt->close();$profile=$conn->prepare('INSERT INTO patient_profiles(user_id,dob,gender,address,insurance,allergies,conditions) VALUES(?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE dob=VALUES(dob),gender=VALUES(gender),address=VALUES(address),insurance=VALUES(insurance),allergies=VALUES(allergies),conditions=VALUES(conditions)');$profile->bind_param('issssss',$patientId,$dobValue,$gender,$address,$insurance,$allergies,$conditions);$ok=$profile->execute()&&$ok;$profile->close();if($ok){$audit=$conn->prepare('INSERT INTO patient_profile_audit(patient_id,changed_by,previous_values,updated_values) VALUES(?,?,?,?)');$newValues=['fullname'=>$name,'email'=>$email,'phone'=>$phone,'dob'=>$dobValue,'gender'=>$gender,'address'=>$address,'insurance'=>$insurance,'allergies'=>$allergies,'conditions'=>$conditions];$oldJson=json_encode($oldValues,JSON_UNESCAPED_UNICODE);$newJson=json_encode($newValues,JSON_UNESCAPED_UNICODE);$staffId=(int)$_SESSION['user']['id'];$audit->bind_param('iiss',$patientId,$staffId,$oldJson,$newJson);$audit->execute();$audit->close();flash('success','Patient information updated.');}else flash('error','The patient information could not be saved.');}
    redirect('dashboard.php?page=patients&patient_id='.$patientId);
}
$page=$_GET['page']??'dashboard';
$allowed=['dashboard','calendar','schedule','patients','billing','settings'];
if(!in_array($page,$allowed,true))$page='dashboard';
if($role==='dentist' && !in_array($page,['dashboard','schedule','patients','settings'],true)) $page='dashboard';
if($role!=='dentist' && $page==='schedule') $page='calendar';
$myDentistForRole=$role==='dentist'?db_one($conn,"SELECT id FROM dentists WHERE user_id=".(int)($_SESSION['user']['id']??0)." LIMIT 1"):null;
$roleAppointmentFilter=$myDentistForRole?" AND dentist_id=".(int)$myDentistForRole['id']:'';
if($branchScope!=='')$roleAppointmentFilter.=" AND location='".$conn->real_escape_string($branchScope)."'";

if(isset($_POST['mark_registration_fee_paid'])){
    $patientId=(int)($_POST['registration_patient_id']??0);
    $owned=$patientId?db_one($conn,"SELECT p.user_id FROM patient_profiles p WHERE p.user_id={$patientId}".($branchScope!==''?" AND p.home_branch='".$conn->real_escape_string($branchScope)."'":'')." LIMIT 1"):null;
    if(in_array($role,['admin','receptionist'],true)&&$owned){$stmt=$conn->prepare('UPDATE patient_profiles SET registration_fee_paid_at=COALESCE(registration_fee_paid_at,NOW()) WHERE user_id=?');if($stmt){$stmt->bind_param('i',$patientId);$stmt->execute();$stmt->close();flash('success','One-time registration fee marked as paid.');}}
    else flash('error','Only home-branch reception or admin staff can record this payment.');
    redirect('dashboard.php?page=patients&patient_id='.$patientId);
}

if (isset($_POST['archive_past_bookings'])) {
    if ($role!=='admin') { flash('error','Only the administrator can archive past bookings.'); redirect('dashboard.php?page=settings'); }
    $stmt=$conn->prepare("UPDATE appointments SET archived_at=NOW() WHERE `date` < CURDATE() AND archived_at IS NULL".($branchScope!==''?" AND location='".$conn->real_escape_string($branchScope)."'":''));
    if($stmt){$stmt->execute();$n=$stmt->affected_rows;$stmt->close();flash('success',"Archived {$n} past booking(s). They remain in the database for audit/history.");}
    else flash('error','Could not archive past bookings.');
    redirect('dashboard.php?page=settings');
}

if (isset($_POST['status_id'])){
    $id=(int)$_POST['status_id']; $status=$_POST['status']??'Pending';
    $valid=['Confirmed','Complete','No-show','Cancelled'];
    if(!in_array($status,$valid,true))$status='Pending';
    $owned=db_one($conn,"SELECT id FROM appointments WHERE id={$id}{$roleAppointmentFilter} LIMIT 1");
    if($owned){$stmt=$conn->prepare('UPDATE appointments SET status=? WHERE id=?');if($stmt){$stmt->bind_param('si',$status,$id);$stmt->execute();$stmt->close();}flash('success','Appointment status updated.');}
    else flash('error','This appointment is outside your assigned branch or dentist schedule.');
    redirect('dashboard.php?page='.$page);
}
if (isset($_POST['pay_id'])){
    $id=(int)$_POST['pay_id']; $method=$_POST['method']??'Cash';
    if(!in_array($method,['Cash','Card','Insurance'],true))$method='Cash';
    $owned=db_one($conn,"SELECT b.id FROM billing b JOIN appointments a ON a.id=b.appointment_id WHERE b.id={$id}{$roleAppointmentFilter} LIMIT 1");
    if($owned&&in_array($role,['admin','receptionist'],true)){$stmt=$conn->prepare("UPDATE billing SET status='Paid',payment_method=?,amount_paid=amount,balance=0 WHERE id=?");if($stmt){$stmt->bind_param('si',$method,$id);$stmt->execute();$stmt->close();}flash('success','Payment recorded.');}
    else flash('error','This billing record is outside your assigned branch.');
    $patientReturnId=(int)($_POST['return_patient_id']??0);$patientReturnBranch=trim((string)($_POST['return_patient_branch']??''));
    if($patientReturnId>0)redirect('dashboard.php?page=patients&patient_id='.$patientReturnId.'&patient_branch='.urlencode($patientReturnBranch));
    redirect('dashboard.php?page=billing');
}
if (isset($_POST['add_note'])){
    $patientId=(int)($_POST['patient_id']??0);
    $note=trim($_POST['clinical_note']??'');
    $dentist=db_one($conn,"SELECT id FROM dentists WHERE user_id=".(int)$_SESSION['user']['id']." LIMIT 1");
    $profile=$patientId?db_one($conn,"SELECT home_branch FROM patient_profiles WHERE user_id={$patientId} LIMIT 1"):null;
    $latest=($dentist&&$branchScope!=='')?db_one($conn,"SELECT id FROM appointments WHERE user_id={$patientId} AND location='".$conn->real_escape_string($branchScope)."' ORDER BY `date` DESC,`time` DESC LIMIT 1"):null;
    if($role==='dentist'&&$patientId>0&&$note!==''&&$profile&&$latest){$appointmentId=(int)$latest['id'];$stmt=$conn->prepare("UPDATE appointments SET notes=CONCAT(COALESCE(notes,''), CASE WHEN COALESCE(notes,'')='' THEN '' ELSE '\\n' END, ?) WHERE id=?");if($stmt){$stmt->bind_param('si',$note,$appointmentId);$stmt->execute();$stmt->close();}flash('success','Clinical note added to the latest visit at your branch.');}
    else flash('error','Only a dentist assigned to the patient’s visiting branch can add clinical notes.');
    redirect('dashboard.php?page=patients&patient_id='.$patientId);
}
if(isset($_POST['save_tooth'])){
    $patientId=(int)($_POST['patient_id']??0);$tooth=(int)($_POST['tooth_number']??0);$condition=(string)($_POST['condition_name']??'');$note=trim((string)($_POST['tooth_notes']??''));
    $validConditions=['Healthy','Caries','Filling','Crown','Missing','Extraction needed','Other'];
    $profile=$patientId?db_one($conn,"SELECT home_branch FROM patient_profiles WHERE user_id={$patientId} LIMIT 1"):null;
    $dentist=db_one($conn,"SELECT id FROM dentists WHERE user_id=".(int)$_SESSION['user']['id']." LIMIT 1");
    $branchVisit=($branchScope!=='')?db_one($conn,"SELECT id FROM appointments WHERE user_id={$patientId} AND location='".$conn->real_escape_string($branchScope)."' ORDER BY `date` DESC,`time` DESC LIMIT 1"):null;
    if($role!=='dentist'||!$dentist||!$profile||!$branchVisit||$tooth<1||$tooth>32||!in_array($condition,$validConditions,true))flash('error','Only a dentist assigned to the patient’s visiting branch can update this dental chart.');
    else{$appointmentId=(int)$branchVisit['id'];
        $stmt=$conn->prepare('INSERT INTO dental_chart(patient_id,appointment_id,tooth_number,condition_name,notes,recorded_by) VALUES(?,?,?,?,?,?)');
        if($stmt){$toothText=(string)$tooth;$userId=(int)$_SESSION['user']['id'];$stmt->bind_param('iisssi',$patientId,$appointmentId,$toothText,$condition,$note,$userId);$stmt->execute();$stmt->close();flash('success','Dental chart updated.');}}
    redirect('dashboard.php?page=patients&patient_id='.$patientId);
}

if(isset($_POST['manual_appointment'])){
    $firstName=trim((string)($_POST['manual_first_name']??''));$middleName=trim((string)($_POST['manual_middle_name']??''));$lastName=trim((string)($_POST['manual_last_name']??''));$patientName=trim(preg_replace('/\s+/',' ',implode(' ',array_filter([$firstName,$middleName,$lastName],static fn($part)=>$part!==''))));$procedureId=(int)($_POST['manual_procedure_id']??0);$dentistId=(int)($_POST['manual_dentist_id']??0);$date=trim((string)($_POST['manual_date']??''));$time=trim((string)($_POST['manual_time']??''));$location=trim((string)($_POST['manual_location']??''));$notes=trim((string)($_POST['manual_notes']??''));$branchesList=array_column($branches,0);
    $nameMatch=$patientName!==''?db_one($conn,"SELECT id FROM users WHERE role='patient' AND LOWER(TRIM(fullname))=LOWER('".$conn->real_escape_string($patientName)."') ORDER BY id LIMIT 1"):null;
    $patientId=(int)($nameMatch['id']??0);
    $procedure=$procedureId?db_one($conn,"SELECT id,name,duration FROM procedures WHERE id={$procedureId} AND active=1 LIMIT 1"):null;
    $validDate=preg_match('/^\d{4}-\d{2}-\d{2}$/',$date)&&strtotime($date)!==false&&date('Y-m-d',strtotime($date))===$date&&$date>=date('Y-m-d');
    $validTime=preg_match('/^\d{2}:\d{2}$/',$time)&&((int)substr($time,0,2))>=10&&((int)substr($time,0,2))<21&&((int)substr($time,3,2))%15===0;
    if(!in_array($role,['admin','receptionist'],true)||!hash_equals($profileEditToken,(string)($_POST['csrf']??''))||$firstName===''||$lastName===''||strlen($firstName)>60||strlen($middleName)>60||strlen($lastName)>60||$patientName===''||strlen($patientName)>120||!$procedure||!$validDate||!$validTime||strlen($notes)>2000||!in_array($location,$branchesList,true)||($role==='receptionist'&&$location!==$branchScope)||!dentist_belongs_to_branch($conn,$dentistId,$location))flash('error','Walk-in booking could not be saved. Check the client name and appointment information.');
    else{
        $token=booking_hold_token();$timeSql=$time.':00';$held=booking_acquire_slot($conn,$dentistId,$date,$timeSql,max(15,(int)$procedure['duration']),$token,600);
        if(!$held)flash('error','That dentist is unavailable at the selected time. Choose another date or time.');
        else{$conn->begin_transaction();try{
            if($patientId===0){$walkinEmail='walkin+'.bin2hex(random_bytes(10)).'@walkin.local';$randomPassword=password_hash(bin2hex(random_bytes(32)),PASSWORD_DEFAULT);$patientRole='patient';$walkinPhone='';$create=$conn->prepare('INSERT INTO users(fullname,email,password,role,phone) VALUES(?,?,?,?,?)');if(!$create)throw new RuntimeException('Could not prepare the walk-in client record.');$create->bind_param('sssss',$patientName,$walkinEmail,$randomPassword,$patientRole,$walkinPhone);if(!$create->execute())throw new RuntimeException('Could not create the walk-in client record.');$patientId=(int)$conn->insert_id;$create->close();$newProfile=$conn->prepare('INSERT INTO patient_profiles(user_id,home_branch) VALUES(?,?)');if(!$newProfile)throw new RuntimeException('Could not prepare the walk-in profile.');$newProfile->bind_param('is',$patientId,$location);if(!$newProfile->execute())throw new RuntimeException('Could not create the walk-in profile.');$newProfile->close();}
            else{$updateClient=$conn->prepare("UPDATE users SET fullname=? WHERE id=? AND role='patient'");if(!$updateClient)throw new RuntimeException('Could not update the walk-in client name.');$updateClient->bind_param('si',$patientName,$patientId);if(!$updateClient->execute())throw new RuntimeException('Could not update the walk-in client name.');$updateClient->close();}
            $status='Confirmed';$source='Walk-in';$service=(string)$procedure['name'];$insert=$conn->prepare('INSERT INTO appointments(user_id,dentist_id,procedure_id,service,date,time,status,notes,location,booking_source) VALUES(?,?,?,?,?,?,?,?,?,?)');if(!$insert)throw new RuntimeException('Could not prepare the appointment.');$insert->bind_param('iiisssssss',$patientId,$dentistId,$procedureId,$service,$date,$timeSql,$status,$notes,$location,$source);if(!$insert->execute())throw new RuntimeException('Could not save the appointment.');$appointmentId=(int)$conn->insert_id;$insert->close();$amount=0.00;$method='Cash';$billingStatus='Outstanding';$billing=$conn->prepare('INSERT INTO billing(appointment_id,patient_id,amount,payment_method,status,balance) VALUES(?,?,?,?,?,?)');if(!$billing)throw new RuntimeException('Could not prepare billing.');$billing->bind_param('iidssd',$appointmentId,$patientId,$amount,$method,$billingStatus,$amount);if(!$billing->execute())throw new RuntimeException('Could not save billing.');$billing->close();$release=$conn->prepare('DELETE FROM booking_slot_holds WHERE hold_token=?');if($release){$release->bind_param('s',$token);$release->execute();$release->close();}$conn->commit();flash('success','Walk-in appointment saved.');redirect('dashboard.php?page=patients&patient_id='.$patientId);
        }catch(Throwable $e){$conn->rollback();$release=$conn->prepare('DELETE FROM booking_slot_holds WHERE hold_token=?');if($release){$release->bind_param('s',$token);$release->execute();$release->close();}flash('error','The walk-in appointment could not be saved. Please try another time slot.');}}
    }
    redirect('dashboard.php?page=dashboard');
}

if (isset($_POST['set_availability'])){
    if($role!=='dentist'){
        flash('error','Only dentist accounts can manage their availability.');
        redirect('dashboard.php?page=schedule');
    }
    $availabilityDate=trim($_POST['availability_date']??'');
    $availability=(int)($_POST['is_available']??0);
    $dentistRow=db_one($conn,"SELECT id FROM dentists WHERE user_id=".(int)($_SESSION['user']['id']??0)." LIMIT 1");
    if(!$dentistRow || !preg_match('/^\d{4}-\d{2}-\d{2}$/',$availabilityDate)){
        flash('error','Please choose a valid date.');
    } elseif($availabilityDate < date('Y-m-d')){
        flash('error','Past dates cannot be changed.');
    } else {
        $did=(int)$dentistRow['id'];
        $stmt=$conn->prepare("INSERT INTO dentist_availability(dentist_id,availability_date,is_available)
            VALUES(?,?,?)
            ON DUPLICATE KEY UPDATE is_available=VALUES(is_available),updated_at=CURRENT_TIMESTAMP");
        if($stmt){
            $stmt->bind_param('isi',$did,$availabilityDate,$availability);
            $stmt->execute();
            $stmt->close();
            flash('success','Availability updated for '.date('F j, Y',strtotime($availabilityDate)).'.');
        } else {
            flash('error','Unable to update availability.');
        }
    }
    redirect('dashboard.php?page=schedule');
}

$today=date('Y-m-d');
$counts=[
 db_count($conn,"SELECT COUNT(*) c FROM appointments WHERE `date`='{$today}'{$roleAppointmentFilter}"),
 db_count($conn,"SELECT COUNT(*) c FROM appointments WHERE status='Confirmed' AND `date`='{$today}'{$roleAppointmentFilter}"),
 db_count($conn,"SELECT COUNT(*) c FROM appointments WHERE status='Pending'{$roleAppointmentFilter}"),
 db_count($conn,"SELECT COUNT(*) c FROM appointments WHERE status='No-show'{$roleAppointmentFilter}")
];
$apps=db_select($conn,"SELECT a.*,u.fullname patient_name,COALESCE(u.phone,'') patient_phone,d.name dentist_name FROM appointments a LEFT JOIN users u ON u.id=a.user_id LEFT JOIN dentists d ON d.id=a.dentist_id WHERE a.archived_at IS NULL{$roleAppointmentFilter} ORDER BY a.`date` DESC,a.`time` DESC");
$requestedPatientBranch=trim((string)($_GET['patient_branch']??''));$patientBranchNames=array_column($branches,0);$selectedPatientBranch=$role==='admin'?$requestedPatientBranch:$branchScope;if($selectedPatientBranch!==''&&!in_array($selectedPatientBranch,$patientBranchNames,true))$selectedPatientBranch='';$patientBranchEscaped=$selectedPatientBranch!==''?$conn->real_escape_string($selectedPatientBranch):'';
$patientBranchFilter=$branchScope!==''?" AND (pp.home_branch='".$conn->real_escape_string($branchScope)."' OR EXISTS (SELECT 1 FROM appointments own_appt WHERE own_appt.user_id=u.id AND own_appt.location='".$conn->real_escape_string($branchScope)."'))":'';
$patientAppointmentFilter=$patientBranchEscaped!==''?" AND EXISTS (SELECT 1 FROM appointments branch_required WHERE branch_required.user_id=u.id AND branch_required.location='{$patientBranchEscaped}')":" AND EXISTS (SELECT 1 FROM appointments any_required WHERE any_required.user_id=u.id)";
$patientVisitBranchFilter=$patientBranchEscaped!==''?" AND a.location='{$patientBranchEscaped}'":'';
$patients=db_select($conn,"SELECT u.*,COUNT(DISTINCT a.id) visits,pp.home_branch,COALESCE((SELECT GROUP_CONCAT(DISTINCT patient_branch.location ORDER BY patient_branch.location SEPARATOR ', ') FROM appointments patient_branch WHERE patient_branch.user_id=u.id),'Not assigned') branch_name,EXISTS(SELECT 1 FROM appointments branch_visit WHERE branch_visit.user_id=u.id AND branch_visit.location='".$conn->real_escape_string($branchScope)."') has_branch_visit FROM users u LEFT JOIN patient_profiles pp ON pp.user_id=u.id LEFT JOIN appointments a ON a.user_id=u.id{$patientVisitBranchFilter} WHERE u.role='patient'{$patientBranchFilter}{$patientAppointmentFilter} GROUP BY u.id ORDER BY u.fullname");
$billingBranchFilter=$branchScope!==''?" WHERE a.location='".$conn->real_escape_string($branchScope)."'":'';
$billing=db_select($conn,"SELECT b.*,u.fullname patient_name,a.service,a.`date` FROM billing b LEFT JOIN users u ON u.id=b.patient_id LEFT JOIN appointments a ON a.id=b.appointment_id{$billingBranchFilter} ORDER BY b.id DESC");
$selectedPatientId=(int)($_GET['patient_id']??0);
$accessCheck=$branchScope!==''?" AND (p.home_branch='".$conn->real_escape_string($branchScope)."' OR EXISTS (SELECT 1 FROM appointments branch_visit WHERE branch_visit.user_id=u.id AND branch_visit.location='".$conn->real_escape_string($branchScope)."'))":'';
$selectedPatient=$selectedPatientId?db_one($conn,"SELECT u.*,IF(u.email LIKE 'walkin+%@walkin.local',1,0) walkin_record,p.dob,p.gender,p.address,p.allergies,p.medications,p.conditions,p.insurance,p.notes,p.home_branch,p.registration_fee_paid_at FROM users u LEFT JOIN patient_profiles p ON p.user_id=u.id WHERE u.id={$selectedPatientId} AND u.role='patient'{$accessCheck} LIMIT 1"):null;
$patientAppointments=($selectedPatientId&&$selectedPatient)?db_select($conn,"SELECT a.*,CASE WHEN a.booking_source='Walk-in' OR u.email LIKE 'walkin+%@walkin.local' THEN 'Walk-in' ELSE 'Online booking' END booking_type,d.name dentist_name FROM appointments a JOIN users u ON u.id=a.user_id LEFT JOIN dentists d ON d.id=a.dentist_id WHERE a.user_id={$selectedPatientId}".($branchScope!==''?" AND a.location='".$conn->real_escape_string($branchScope)."'":'')." ORDER BY a.`date` DESC,a.`time` DESC"):null;
$patientConsultations=($role==='dentist'&&$selectedPatientId&&$selectedPatient&&$branchScope!=='')?db_select($conn,"SELECT c.*,a.date,a.time FROM consultations c JOIN appointments a ON a.id=c.appointment_id WHERE c.patient_id={$selectedPatientId} AND c.branch='".$conn->real_escape_string($branchScope)."' ORDER BY c.created_at DESC LIMIT 100"):null;
$dentistMayEditSelected=$role==='dentist'&&$selectedPatientId>0&&$branchScope!==''&&db_one($conn,"SELECT id FROM appointments WHERE user_id={$selectedPatientId} AND location='".$conn->real_escape_string($branchScope)."' LIMIT 1");
$patientDentalChart=($selectedPatientId&&$selectedPatient)?db_select($conn,"SELECT dc.* FROM dental_chart dc JOIN (SELECT tooth_number,MAX(id) latest_id FROM dental_chart WHERE patient_id={$selectedPatientId} GROUP BY tooth_number) latest ON latest.latest_id=dc.id ORDER BY CAST(dc.tooth_number AS UNSIGNED)"):null;
$chartByTooth=[];if($patientDentalChart)while($toothRecord=$patientDentalChart->fetch_assoc())$chartByTooth[(int)$toothRecord['tooth_number']]=$toothRecord;
$success=flash('success'); $error=flash('error');
$paymentSettings=require '../config/payments.php';
$nav=$role==='dentist'?[['dashboard','Dashboard'],['schedule','My Schedule'],['patients','Patients'],['archive','Archive']]:[['dashboard','Dashboard'],['calendar','Calendar'],['patients','Patients'],['billing','Billing & Payments'],['archive','Archive']];
if($role==='admin')$nav[]=['reports','Reports'];
$nav[]=['settings','Settings'];
$title='Dashboard';foreach ($nav as $n){if($n[0]===$page)$title=$n[1];}
$icons=['dashboard'=>'⌂','calendar'=>'▦','schedule'=>'◷','patients'=>'♙','billing'=>'₱','settings'=>'⚙','archive'=>'▤','reports'=>'▥'];
$manualProcedures=in_array($role,['admin','receptionist'],true)?db_select($conn,"SELECT id,name,duration FROM procedures WHERE active=1 ORDER BY name"):null;
$manualDentistsByBranch=[];if(in_array($role,['admin','receptionist'],true))foreach($branches as $branchRow){$branchName=(string)$branchRow[0];if($role==='receptionist'&&$branchName!==$branchScope)continue;$manualDentistsByBranch[$branchName]=dentists_for_branch($conn,$branchName);}

?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title><?=e($title)?> | Dr. Eugel Solleza Dental Clinic</title><link rel="stylesheet" href="../assets/style.css?v=portal-theme-and-manual-appointment"><script src="../assets/theme.js?v=portal-theme-and-manual-appointment"></script><style>.shell .main{position:relative;isolation:isolate;background:transparent}.shell .main:before{content:"";position:absolute;z-index:0;inset:0;pointer-events:none;background:linear-gradient(rgba(244,248,252,.88),rgba(244,248,252,.88)),url("../assets/clinic-interior.png") center/cover no-repeat}.shell .main>*:not(.admin-top){position:relative;z-index:1}html[data-theme="dark"] .shell .main:before{background:linear-gradient(rgba(16,29,38,.88),rgba(16,29,38,.88)),url("../assets/clinic-interior.png") center/cover no-repeat}</style></head><body><div class="shell">
<div class="sidebar-backdrop" data-sidebar-backdrop hidden></div><aside class="sidebar" id="adminSidebar"><a class="side-brand" href="dashboard.php"><img class="logo" src="../assets/clinic-logo.png" alt="Dental clinic logo"><span>Dr. Eugel Solleza<small>Dental Clinic</small></span></a><nav class="side-nav"><?php foreach ($nav as $n): ?><a class="<?=$page===$n[0]?'active':''?>" href="<?=in_array($n[0],['reports','archive'],true)?$n[0].'.php':'dashboard.php?page='.$n[0]?>"><span><?=$icons[$n[0]]?></span><?=e($n[1])?></a><?php endforeach; ?></nav><div class="side-bottom"><a href="../logout.php">↪ Logout</a></div></aside>
<main class="main"><div class="admin-top"><div class="admin-heading"><button type="button" class="sidebar-toggle" data-sidebar-toggle aria-label="Open navigation" aria-controls="adminSidebar" aria-expanded="false"><span></span><span></span><span></span></button><div><span class="eyebrow">Dr. Eugel Solleza Dental Clinic <?=e(ucfirst($role))?> Portal</span><h1><?=e($title)?></h1></div></div><div class="admin-top-actions"><?php if($role==='admin'): ?><a class="btn small secondary" href="staff.php">Staff accounts</a><a class="btn small secondary" href="payments.php">Payment proofs</a><a class="btn small secondary" href="change_password.php">Change password</a><?php elseif($role==='dentist'): ?><a class="btn small secondary" href="../dentist/consultations.php">Patient consultations</a><a class="btn small secondary" href="../dentist/profile.php">Profile</a><?php elseif($role==='receptionist'): ?><a class="btn small secondary" href="../receptionist/consultations.php">Branch records</a><?php endif; ?><button type="button" class="theme-icon-btn" onclick="SmileWareTheme.toggle()" title="Toggle dark mode" aria-label="Toggle dark mode">◐</button><div class="user-pill"><span class="avatar small-avatar"><?=e(strtoupper(substr($userDisplayName,0,2)))?></span><?=e($userDisplayName)?></div></div></div>
<?php if($success): ?><div class="info-note success-note">✓ <?=e($success)?></div><?php endif; ?><?php if($error): ?><div class="info-note error-note">! <?=e($error)?></div><?php endif; ?>
<?php if($page==='dashboard'): ?>
<?php if(in_array($role,['admin','receptionist'],true)): ?><div class="manual-appointment-launch"><button class="btn manual-appointment-button" type="button" onclick="const b=document.getElementById('manual-branch');document.getElementById('manualAppointmentDialog').showModal();if(b)filterManualDentists(b.value)"><span class="manual-add-icon" aria-hidden="true"><svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="5" width="18" height="16" rx="2"/><path d="M16 3v4M8 3v4M3 10h18M12 14v5M9.5 16.5h5"/></svg></span><span>Add appointment</span></button></div><dialog class="manual-appointment-dialog" id="manualAppointmentDialog"><div class="manual-dialog-head"><div><span class="eyebrow">Walk-in booking</span><h2>Add appointment</h2><p>Enter the client name and appointment details. We will match an existing patient by full name or create a record for this walk-in.</p></div><button type="button" class="manual-dialog-close" aria-label="Close" onclick="document.getElementById('manualAppointmentDialog').close()">×</button></div><form method="post" class="manual-appointment-form"><input type="hidden" name="csrf" value="<?=e($profileEditToken)?>"><div class="manual-name-fields"><label class="field">First name<input name="manual_first_name" maxlength="60" autocomplete="given-name" placeholder="First name" required></label><label class="field">Middle name <span>(optional)</span><input name="manual_middle_name" maxlength="60" autocomplete="additional-name" placeholder="Middle name"></label><label class="field">Last name<input name="manual_last_name" maxlength="60" autocomplete="family-name" placeholder="Last name" required></label></div><label class="field">Branch<?php if($role==='receptionist'): ?><input value="<?=e($branchScope)?>" readonly><input type="hidden" name="manual_location" value="<?=e($branchScope)?>"><?php else: ?><select name="manual_location" id="manual-branch" onchange="filterManualDentists(this.value)" required><option value="">Select a branch</option><?php foreach($branches as $branchRow): ?><option value="<?=e($branchRow[0])?>"><?=e($branchRow[0])?></option><?php endforeach; ?></select><?php endif; ?></label><label class="field">Dentist<select name="manual_dentist_id" id="manual-dentist" required><option value="">Select a dentist</option><?php foreach($manualDentistsByBranch as $branchName=>$branchDentists): ?><optgroup label="<?=e($branchName)?>"><?php foreach($branchDentists as $md): ?><option value="<?=$md['id']?>"><?=e($md['name'])?> · <?=e($branchName)?></option><?php endforeach; ?></optgroup><?php endforeach; ?></select></label><label class="field">Service<select name="manual_procedure_id" required><option value="">Select a service</option><?php if($manualProcedures):while($mpc=$manualProcedures->fetch_assoc()): ?><option value="<?=$mpc['id']?>"><?=e($mpc['name'])?> · <?=$mpc['duration']?> min</option><?php endwhile;endif; ?></select></label><div class="manual-appointment-datetime"><label class="field">Date<input type="date" name="manual_date" min="<?=e(date('Y-m-d'))?>" required></label><label class="field">Time<input type="time" name="manual_time" min="10:00" max="20:45" step="900" required></label></div><label class="field">Notes <span>(optional)</span><textarea name="manual_notes" maxlength="2000" rows="2"></textarea></label><div class="manual-dialog-actions"><button type="button" class="btn secondary" onclick="document.getElementById('manualAppointmentDialog').close()">Cancel</button><button class="btn" type="submit" name="manual_appointment" value="1">Save walk-in booking</button></div></form></dialog><?php endif; ?>
<div class="stats"><?php $labels=['Today’s appointments','Confirmed','Pending confirmation','No-shows'];foreach ($counts as $i=>$c): ?><div class="stat"><small><?=$labels[$i]?></small><strong><?=$c?></strong></div><?php endforeach; ?></div>
<div class="dashboard-grid"><section class="table-card"><div class="table-head"><div><span class="eyebrow">Today</span><h3>Today's Queue</h3></div><a href="dashboard.php?page=calendar" class="text-link">View calendar →</a></div><div class="table-scroll"><table class="table"><tr><th>Time</th><th>Patient</th><th>Procedure</th><th>Status</th><th>Action</th></tr><?php $has=false;if($apps){while ($a=$apps->fetch_assoc()){if($a['date']!==$today)continue;$has=true; ?><tr><td><?=date('g:i A',strtotime($a['time']))?></td><td><strong><?=e($a['patient_name']??'Unknown patient')?></strong></td><td><?=e($a['service'])?></td><td><span class="badge <?=in_array($a['status'],['Confirmed','Arrived','In Chair'],true)?'green':($a['status']==='No-show'?'red':'amber')?>"><?=e($a['status'])?></span></td><td><?php if($role==='dentist'): ?><a class="btn small ghost" href="dashboard.php?page=patients">Open record</a><?php else: ?><form method="post"><input type="hidden" name="status_id" value="<?=$a['id']?>"><select name="status" class="status-select" onchange="this.form.submit()"><?php foreach(['Confirmed','Complete','No-show','Cancelled'] as $statusOption): ?><option value="<?=e($statusOption)?>" <?=$a['status']===$statusOption?'selected':''?>><?=e($statusOption)?></option><?php endforeach; ?></select></form><?php endif; ?></td></tr><?php }} if(!$has): ?><tr><td colspan="5"><div class="empty-state"><span>📅</span><strong>No appointments today</strong><p>Your queue is clear.</p></div></td></tr><?php endif; ?></table></div></section>
<aside class="table-card"><div class="table-head"><div><span class="eyebrow">Attention</span><h3>Requires Follow-up</h3></div></div><div class="alert-list"><?php $follow=db_select($conn,"SELECT a.*,u.fullname FROM appointments a LEFT JOIN users u ON u.id=a.user_id WHERE a.status='Pending' AND a.archived_at IS NULL {$roleAppointmentFilter} ORDER BY a.`date`,a.`time` LIMIT 5");if(!$follow||$follow->num_rows===0): ?><div class="empty-state compact"><span>✓</span><strong>Nothing to follow up</strong><p>No pending confirmations.</p></div><?php else:while ($f=$follow->fetch_assoc()): ?><div class="alert"><strong><?=e($f['fullname']??'Patient')?></strong><span><?=date('M j · g:i A',strtotime($f['date'].' '.$f['time']))?></span></div><?php endwhile;endif; ?></div></aside></div>
<?php elseif($page==='calendar'||$page==='schedule'): ?>
<?php
$requestedWeek = (string)($_GET['week'] ?? date('Y-m-d'));
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $requestedWeek) || !strtotime($requestedWeek)) {
    $requestedWeek = date('Y-m-d');
}
$selectedTs = strtotime($requestedWeek);
$weekStartTs = strtotime('monday this week', $selectedTs);
$weekEndTs = strtotime('sunday this week', $selectedTs);
$weekStart = date('Y-m-d', $weekStartTs);
$weekEnd = date('Y-m-d', $weekEndTs);
$weekDays = [];
for ($ts = $weekStartTs; $ts <= $weekEndTs; $ts = strtotime('+1 day', $ts)) {
    $weekDays[] = date('Y-m-d', $ts);
}
$calendarRows = [];
$calendarWhere = "a.archived_at IS NULL AND a.`date` BETWEEN '{$weekStart}' AND '{$weekEnd}'";
if($branchScope!=='')$calendarWhere.=" AND a.location='".$conn->real_escape_string($branchScope)."'";
if ($role === 'dentist') {
    $myDentist = db_one($conn, "SELECT id FROM dentists WHERE user_id=" . (int)($_SESSION['user']['id'] ?? 0) . " LIMIT 1");
    $calendarWhere .= $myDentist ? " AND a.dentist_id=" . (int)$myDentist['id'] : " AND 1=0";
}
$calendarResult = db_select($conn,
    "SELECT a.id,a.`date`,a.`time`,a.service,a.status,u.fullname patient_name,d.name dentist_name
     FROM appointments a
     LEFT JOIN users u ON u.id=a.user_id
     LEFT JOIN dentists d ON d.id=a.dentist_id
     WHERE {$calendarWhere}
     ORDER BY a.`time`"
);
if ($calendarResult) {
    while ($row = $calendarResult->fetch_assoc()) {
        $calendarRows[$row['date']][] = $row;
    }
}
$previousWeek = date('Y-m-d', strtotime('-7 days', $weekStartTs));
$nextWeek = date('Y-m-d', strtotime('+7 days', $weekStartTs));
?>
<div class="table-card calendar-card calendar-modern-card">
    <div class="table-head calendar-month-head">
        <div>
            <span class="eyebrow">Scheduling · Past and upcoming appointments</span>
            <h3><?= $page === 'schedule' ? 'My Schedule' : 'Clinic Calendar' ?></h3>
            <p class="muted">Every appointment is shown on its date, regardless of time. Browse previous and future weeks or jump to any date.</p>
        </div>
        <div class="calendar-month-controls">
            <a class="btn secondary small" href="dashboard.php?page=<?=e($page)?>&amp;week=<?=e($previousWeek)?>" aria-label="Previous week">← Previous</a>
            <strong><?=date('M j', $weekStartTs)?> – <?=date('M j, Y', $weekEndTs)?></strong>
            <a class="btn secondary small" href="dashboard.php?page=<?=e($page)?>&amp;week=<?=e($nextWeek)?>" aria-label="Next week">Next →</a>
            <form method="get" class="calendar-month-picker">
                <input type="hidden" name="page" value="<?=e($page)?>">
                <input type="date" name="week" value="<?=e($requestedWeek)?>" aria-label="Choose a date">
                <button class="btn small" type="submit">Go</button>
            </form>
            <a class="btn secondary small" href="dashboard.php?page=<?=e($page)?>&amp;week=<?=e($today)?>">This week</a>
        </div>
    </div>
    <div class="calendar-week-grid" aria-label="Weekly appointments calendar">
        <?php foreach ($weekDays as $day): $dayEvents=$calendarRows[$day]??[]; ?>
        <section class="calendar-day-box <?= $day===$today?'is-today':'' ?> <?= $day<$today?'is-past':'' ?>">
            <header class="calendar-day-head">
                <span><?=e(date('l',strtotime($day)))?></span>
                <strong><?=e(date('M j',strtotime($day)))?></strong>
                <small><?=e(date('Y',strtotime($day)))?></small>
                <?php if($day===$today): ?><em>Today</em><?php elseif($day<$today): ?><em class="past-label">Past date</em><?php endif; ?>
            </header>
            <div class="calendar-day-events">
                <?php if($dayEvents): foreach($dayEvents as $event): ?>
                    <article class="calendar-day-event <?=in_array($event['status'],['Confirmed','Arrived','In Chair','Complete'],true)?'green':(in_array($event['status'],['No-show','Cancelled'],true)?'red':'') ?>">
                        <span class="calendar-event-time">◷ <?=e(date('g:i A',strtotime($event['time'])))?></span>
                        <strong><?=e($event['patient_name']??'Patient')?></strong>
                        <span class="calendar-event-service"><?=e($event['service'])?></span>
                        <span class="calendar-event-status"><?=e($event['status'])?></span>
                        <?php if($role!=='dentist'&&!empty($event['dentist_name'])): ?><small class="calendar-event-dentist">Dr. <?=e($event['dentist_name'])?></small><?php endif; ?>
                    </article>
                <?php endforeach; else: ?><div class="calendar-day-empty"><span>＋</span><small>No appointments</small></div><?php endif; ?>
            </div>
            <footer class="calendar-day-footer"><?=count($dayEvents)?> appointment<?=count($dayEvents)===1?'':'s'?></footer>
        </section>
        <?php endforeach; ?>
    </div>
</div>
<?php if($page==='schedule' && $role==='dentist'): ?>
<?php
$myDentist=db_one($conn,"SELECT id,name FROM dentists WHERE user_id=".(int)($_SESSION['user']['id']??0)." LIMIT 1");
$availabilityRows=$myDentist?db_select($conn,"SELECT availability_date,is_available FROM dentist_availability
    WHERE dentist_id=".(int)$myDentist['id']." AND availability_date >= '{$today}'
    ORDER BY availability_date LIMIT 31"):null;
$availabilityByDate=[];
if($availabilityRows){while ($av=$availabilityRows->fetch_assoc())$availabilityByDate[$av['availability_date']]=(int)$av['is_available'];}
?>
<div class="card availability-manager">
    <div class="section-head">
        <div><span class="eyebrow">Dentist Availability</span><h2>Set your availability by date</h2>
        <p class="muted">Patients will see these dates when they create an appointment with you.</p></div>
    </div>
    <?php if($myDentist): ?>
    <form method="post" class="availability-form">
        <div class="field"><label>Date</label><input type="date" name="availability_date" min="<?=e($today)?>" required></div>
        <div class="field"><label>Status</label><select name="is_available"><option value="1">Available</option><option value="0">Unavailable</option></select></div>
        <div class="actions" style="margin:0"><button class="btn" type="submit" name="set_availability">Save Availability</button></div>
    </form>
    <div class="availability-list">
        <?php for ($i=0;$i<14;$i++): $ad=date('Y-m-d',strtotime("+{$i} days")); $isSet=array_key_exists($ad,$availabilityByDate); $isAvailable=$isSet?$availabilityByDate[$ad]===1:dentist_is_available($conn,(int)$myDentist['id'],$ad); ?>
        <div class="availability-item"><div><strong><?=date('D, M j, Y',strtotime($ad))?></strong><small><?= $isSet ? 'Custom status' : 'Default weekday schedule' ?></small></div><span class="badge <?=$isAvailable?'green':'red'?>"><?= $isAvailable?'Available':'Unavailable' ?></span></div>
        <?php endfor; ?>
    </div>
    <?php else: ?><div class="empty-state"><strong>Dentist account is not linked</strong><p>Please ask the administrator to link this account to a dentist profile.</p></div><?php endif; ?>
</div>
<?php endif; ?>
<?php elseif($page==='patients'): ?>
<div class="table-card">
<div class="table-head patient-table-head"><div><span class="eyebrow">Records</span><h3>Patient Records</h3><small class="patient-record-count" id="patientRecordCount"><?= $patients?$patients->num_rows:0 ?> patients</small></div><div class="patient-table-tools"><label class="patient-branch-wrap"><span>Branch</span><select class="patient-branch-filter" aria-label="Filter patient records by branch" onchange="window.location.href='dashboard.php?page=patients&patient_branch='+encodeURIComponent(this.value)"><?php if($role==='admin'): ?><option value="" <?=$selectedPatientBranch===''?'selected':''?>>All branches</option><?php foreach($branches as $branchRow): ?><option value="<?=e($branchRow[0])?>" <?=$selectedPatientBranch===$branchRow[0]?'selected':''?>><?=e($branchRow[0])?></option><?php endforeach; elseif($selectedPatientBranch!==''): ?><option value="<?=e($selectedPatientBranch)?>" selected><?=e($selectedPatientBranch)?></option><?php else: ?><option value="" selected disabled>No branch assigned</option><?php endif; ?></select></label><input class="search" placeholder="Search name, patient ID, email, or phone…" oninput="filterPatients(this.value)" aria-label="Search patient records"></div></div>
<div class="table-scroll"><table class="table" id="patientTable"><tr><th>Patient</th><th>Branch</th><th>Email</th><th>Phone</th><th>Visits</th><th>Action</th></tr><?php if($patients&&$patients->num_rows):while ($p=$patients->fetch_assoc()): ?><tr data-patient="<?=e(strtolower($p['fullname'].' '.$p['email'].' '.($p['phone']??'').' '.$p['branch_name'].' '.$p['id']))?>"><td><strong><?=e($p['fullname'])?></strong><small>ID #<?=intval($p['id'])?></small></td><td><span class="patient-branch-chip"><?=e($p['branch_name']??'Not assigned')?></span></td><td><?=strpos((string)$p['email'],'walkin+')===0?'Walk-in client':e($p['email'])?></td><td><?=e($p['phone']??'')?></td><td><?=e($p['visits'])?></td><td><?php if($branchScope===''||($p['home_branch']??'')===$branchScope||!empty($p['has_branch_visit'])||$role==='dentist'): ?><a class="btn small ghost" href="dashboard.php?page=patients&patient_id=<?=$p['id']?>&patient_branch=<?=urlencode($selectedPatientBranch)?>"><?= $role==='receptionist'?'✎ Edit basic info':'Open record' ?></a><?php elseif($branchScope!==''&&($p['home_branch']??'')!==''&&($p['home_branch']??'')!==$branchScope): ?><span class="muted">Managed by <?=e($p['home_branch'])?></span><?php else: ?><span class="muted">Home branch not set</span><?php endif; ?></td></tr><?php endwhile;else: ?><tr><td colspan="6"><div class="empty-state"><strong>No patient records</strong><p>Patients who book an appointment will appear here.</p></div></td></tr><?php endif; ?></table></div></div>

<?php if($selectedPatient): ?>
<div class="patient-record-layout">
<section class="card patient-summary">
<span class="eyebrow">Patient profile</span><div class="patient-name-row"><div><small class="patient-id">Patient ID #<?=intval($selectedPatientId)?></small><h2><?=e($selectedPatient['fullname'])?></h2></div><?php if(in_array($role,['admin','receptionist'],true)): ?><details class="basic-profile-editor"><summary class="patient-edit-icon" title="Edit patient information" aria-label="Edit patient information">✎</summary><form method="post" class="patient-edit-form" onsubmit="return confirm('Save changes to this patient profile?')"><input type="hidden" name="csrf" value="<?=e($profileEditToken)?>"><input type="hidden" name="basic_patient_id" value="<?=$selectedPatientId?>"><label class="field">Full name<input name="fullname" maxlength="120" value="<?=e($selectedPatient['fullname'])?>" required></label><label class="field">Email address<input name="email" type="email" maxlength="190" value="<?=!empty($selectedPatient['walkin_record'])?'':e($selectedPatient['email'])?>"></label><label class="field">Contact number<input name="phone" maxlength="40" value="<?=e($selectedPatient['phone']??'')?>"></label><label class="field">Date of birth<input name="dob" type="date" value="<?=e($selectedPatient['dob']??'')?>"></label><label class="field">Gender<select name="gender"><option value="">Select gender</option><?php foreach(['Female','Male','Other','Prefer not to say'] as $genderOption): ?><option value="<?=e($genderOption)?>" <?=($selectedPatient['gender']??'')===$genderOption?'selected':''?>><?=e($genderOption)?></option><?php endforeach; ?></select></label><label class="field">Address<input name="address" maxlength="500" value="<?=e($selectedPatient['address']??'')?>"></label><label class="field">Insurance<input name="insurance" maxlength="150" value="<?=e($selectedPatient['insurance']??'')?>"></label><label class="field">Allergies<textarea name="allergies" maxlength="5000" rows="2"><?=e($selectedPatient['allergies']??'')?></textarea></label><label class="field">Conditions<textarea name="conditions" maxlength="5000" rows="2"><?=e($selectedPatient['conditions']??'')?></textarea></label><button class="btn small" name="save_basic_patient" value="1">Save changes</button></form></details><?php endif; ?></div>
<p class="muted"><?=!empty($selectedPatient['walkin_record'])?'Walk-in client':e($selectedPatient['email'])?> · <?=e($selectedPatient['phone']??'')?></p>
<div class="profile-facts"><div><small>Date of birth</small><strong><?=e($selectedPatient['dob']??'Not provided')?></strong></div><?php if($role==='receptionist'): ?><div><small>Gender</small><strong><?=e($selectedPatient['gender']??'Not provided')?></strong></div><div><small>Address</small><strong><?=e($selectedPatient['address']??'Not provided')?></strong></div><?php endif; ?><div><small>Insurance</small><strong><?=e($selectedPatient['insurance']??'Not provided')?></strong></div><div><small>Allergies</small><strong><?=e($selectedPatient['allergies']??'None recorded')?></strong></div><div><small>Conditions</small><strong><?=e($selectedPatient['conditions']??'None recorded')?></strong></div></div>

<div class="info-note"><strong>Home branch:</strong> <?=e($selectedPatient['home_branch']??'Not set')?><?php if($role==='admin'&&$paymentSettings['registration_fee']!==null): ?> · <strong>One-time registration fee:</strong> <?=!empty($selectedPatient['registration_fee_paid_at'])?'Paid':'Due'?><?php endif; ?></div><?php if($role==='admin'&&empty($selectedPatient['registration_fee_paid_at'])&&$paymentSettings['registration_fee']!==null): ?><form method="post" class="registration-fee-form"><input type="hidden" name="registration_patient_id" value="<?=$selectedPatientId?>"><span>₱<?=number_format((float)$paymentSettings['registration_fee'],2)?></span><button class="btn small secondary" name="mark_registration_fee_paid" value="1">Mark fee paid</button></form><?php endif; ?>
<?php if($role==='dentist'): ?><div class="info-note"><strong>Clinical notes:</strong> <?=nl2br(e($selectedPatient['notes']??'No patient notes.'))?></div><?php endif; ?>
<a class="btn secondary small" href="dashboard.php?page=patients&patient_branch=<?=urlencode($selectedPatientBranch)?>">Back to patients</a>
</section>
<section class="card">
<div class="patient-record-section-heading"><span class="eyebrow">Patient history</span><h3>Patient Records</h3></div><?php if($role==='dentist'): ?><div class="record-tabs" role="tablist" aria-label="Patient record sections"><button type="button" class="record-tab active" data-record-tab="appointments" role="tab" aria-selected="true">Appointments</button><button type="button" class="record-tab" data-record-tab="history" role="tab" aria-selected="false">Clinical History</button></div><?php endif; ?>
<div class="record-panel" data-record-panel="appointments"><h3><?=$role==='dentist'?'Appointments':'Patient Records'?></h3><?php if($patientAppointments && $patientAppointments->num_rows): while ($pa=$patientAppointments->fetch_assoc()): ?><div class="record-row"><div><strong><?=e($pa['service'])?></strong><small><?=date('M j, Y',strtotime($pa['date']))?> · <?=date('g:i A',strtotime($pa['time']))?> · <?=e($pa['dentist_name']??'Assigned dentist')?></small><small><span class="booking-origin-badge <?=($pa['booking_type']??'')==='Walk-in'?'walkin':'online'?>"><?=e($pa['booking_type']??'Online booking')?></span> · <?=e($pa['location']?:'Branch not assigned')?></small><?php if($role==='dentist' && !empty($pa['notes'])): ?><p class="muted"><?=nl2br(e($pa['notes']))?></p><?php endif; ?></div><span class="badge"><?=e($pa['status'])?></span></div><?php endwhile; else: ?><div class="empty-state compact">No appointments recorded.</div><?php endif; ?></div>
<?php if($role==='dentist'): ?><div class="record-panel" data-record-panel="history" hidden><h3>Dental chart</h3><p class="muted">Latest findings by tooth. Dentists assigned to this branch can view and update the chart.</p><div class="dental-chart-grid"><?php for($tooth=1;$tooth<=32;$tooth++):$number=$tooth;$record=$chartByTooth[$number]??null; ?><button type="button" class="dental-tooth <?= $record?e(strtolower(str_replace(' ','-',$record['condition_name']))):'' ?>" data-tooth="<?=$number?>" title="Tooth <?=$number?><?= $record?' · '.e($record['condition_name']):'' ?>"><span class="tooth-icon" aria-hidden="true">🦷</span><span class="tooth-number"><?=$number?></span><small><?=$record?e($record['condition_name']):'—'?></small></button><?php endfor; ?></div><?php if($dentistMayEditSelected): ?><form method="post" class="dental-chart-form"><input type="hidden" name="patient_id" value="<?=$selectedPatientId?>"><label class="field">Tooth<input id="chart-tooth-number" type="number" name="tooth_number" min="1" max="32" required></label><label class="field">Finding<select name="condition_name" required><?php foreach(['Healthy','Caries','Filling','Crown','Missing','Extraction needed','Other'] as $finding): ?><option><?=e($finding)?></option><?php endforeach; ?></select></label><label class="field">Notes<input name="tooth_notes" maxlength="500"></label><button class="btn small" name="save_tooth" value="1">Save finding</button></form><?php endif; ?></div><script>document.querySelectorAll('.dental-tooth').forEach(b=>b.addEventListener('click',()=>{b.classList.toggle('xray-marked');const input=document.getElementById('chart-tooth-number');if(input){input.value=b.dataset.tooth;document.querySelectorAll('.dental-tooth').forEach(x=>x.classList.remove('selected'));b.classList.add('selected')}}))</script><?php endif; ?><?php if($role==='dentist'): ?><div class="record-panel" data-record-panel="history" hidden><h3>Clinical History</h3><?php if($patientConsultations):while($pc=$patientConsultations->fetch_assoc()): ?><div class="record-row"><div><strong><?=e($pc['service'])?> · <?=e(date('M j, Y',strtotime($pc['date'])))?></strong><small>Diagnosis: <?=e($pc['diagnosis']?:'—')?> · Plan: <?=e($pc['treatment_plan']?:'—')?></small><small><?=nl2br(e($pc['details']))?></small><small>Instructions: <?=nl2br(e($pc['prescription']?:'—'))?></small></div><span>₱<?=number_format((float)$pc['dentist_price'],2)?></span></div><?php endwhile;endif; ?><?php if($dentistMayEditSelected): ?><form method="post"><input type="hidden" name="patient_id" value="<?=$selectedPatientId?>"><textarea name="clinical_note" class="clinical-note" placeholder="Add a clinical note to the latest visit at this branch..." required></textarea><button class="btn small" name="add_note">Add note</button></form><?php else: ?><p class="muted">This patient has no visit at your assigned branch.</p><?php endif; ?></div><?php endif; ?>
</section></div>
<?php endif; ?>
<?php elseif($page==='billing'): ?>
<div class="table-card"><div class="table-head"><div><span class="eyebrow">Finance</span><h3>Billing & Checkout</h3></div><span class="badge">Payment tracking</span></div><div class="table-scroll"><table class="table"><tr><th>Patient</th><th>Procedure</th><th>Date</th><th>Amount</th><th>Status</th><th>Payment</th></tr><?php if($billing):while ($b=$billing->fetch_assoc()): ?><tr><td><?=e($b['patient_name']??'Patient')?></td><td><?=e($b['service']??'Dental service')?></td><td><?=!empty($b['date'])?date('M j, Y',strtotime($b['date'])):'-'?></td><td><strong>₱<?=number_format((float)$b['amount'],2)?></strong></td><td><span class="badge <?=$b['status']==='Paid'?'green':'amber'?>"><?=e($b['status'])?></span></td><td><?php if($b['status']!=='Paid'): ?><form method="post" class="payment-form"><input type="hidden" name="pay_id" value="<?=$b['id']?>"><select name="method" class="status-select"><option>Cash</option><option>Card</option><option>Insurance</option></select><button class="btn small" type="submit">Mark paid</button></form><?php else: ?><?=e($b['payment_method'])?><?php endif; ?></td></tr><?php endwhile;else: ?><tr><td colspan="6"><div class="empty-state"><strong>No billing records</strong><p>Payment records will appear after appointments are billed.</p></div></td></tr><?php endif; ?></table></div></div>
<?php else: ?>
<div class="settings-page"><div class="page-intro"><div><span class="eyebrow">System Preferences</span><h2>Settings</h2><p>Manage clinic preferences and personalize this interface.</p></div></div><div class="settings-grid"><section class="card settings-card"><div class="settings-card-head"><div><h3>Appearance</h3><p class="muted">Choose how the clinic appears on this device.</p></div><span class="settings-icon">◐</span></div><div class="theme-setting"><div><strong>Dark mode</strong><span data-theme-label>Light mode is on</span></div><label class="switch"><input type="checkbox" data-theme-toggle onchange="SmileWareTheme.set(this.checked?'dark':'light')"><span class="slider"></span></label></div><div class="theme-preview"><div class="preview-dot"></div><div><strong>Comfortable viewing</strong><small>Your theme is saved automatically and applies across the system.</small></div></div></section><section class="card settings-card"><div class="settings-card-head"><div><h3>Clinic Schedule</h3><p class="muted">Set the basic operating schedule.</p></div><span class="settings-icon">◷</span></div><div class="field"><label>Operating hours</label><input value="Mon–Sun, 10:00 AM – 9:00 PM"></div><div class="field"><label>Holiday / closure date</label><input type="date"></div></section><section class="card settings-card"><div class="settings-card-head"><div><h3>Notifications</h3><p class="muted">Control appointment reminders.</p></div><span class="settings-icon">⌁</span></div><label class="check-row"><input type="checkbox" checked> Reminder 48 hours before appointment</label><label class="check-row"><input type="checkbox" checked> Reminder 2 hours before appointment</label><label class="check-row"><input type="checkbox" checked> Synchronized Digital Scheduling</label></section><section class="card settings-card"><div class="settings-card-head"><div><h3>Booking Rules</h3><p class="muted">Patient self-service scheduling rules.</p></div><span class="settings-icon">✓</span></div><div class="rule-list"><div><strong>Online cancellation</strong><span>Unavailable within 4 hours of appointment</span></div><div><strong>Slot hold</strong><span>10 minutes after a time slot is selected</span></div><div><strong>Clinic hours</strong><span>Daily · 10 AM to 9 PM</span></div></div></section></div><?php if($role==='admin'): ?><section class="card archive-card"><div><h3>Past bookings</h3><p class="muted">Archive appointments dated before today from active calendar and queue views. Records and linked billing history remain in the database.</p></div><form method="post" onsubmit="return confirm('Archive all past bookings from active views? This keeps records in the database but hides them from active calendar/queue screens.');"><button class="btn secondary" name="archive_past_bookings" type="submit">Archive past bookings</button></form></section><?php endif; ?><div class="settings-actions"><button class="btn" type="button" onclick="alert('Settings saved. Appearance changes are saved automatically.')">Save Settings</button></div></div>
<?php endif; ?></main></div>
<script>
function filterManualDentists(branch){const select=document.getElementById('manual-dentist');if(!select)return;select.querySelectorAll('optgroup').forEach(group=>{const visible=branch!==''&&group.label===branch;group.hidden=!visible;group.querySelectorAll('option').forEach(option=>option.disabled=!visible)});if(select.selectedOptions.length&&select.selectedOptions[0].disabled)select.value='';}
function filterPatients(value){
 const q=value.toLowerCase().trim();
 const rows=[...document.querySelectorAll('#patientTable tr[data-patient]')];let shown=0;
 rows.forEach(function(row){const match=row.dataset.patient.includes(q);row.style.display=match?'':'none';if(match)shown++;});
 const count=document.getElementById('patientRecordCount');if(count)count.textContent=shown+' of '+rows.length+' patients';
}
 document.querySelectorAll('[data-record-tab]').forEach(function(tab){tab.addEventListener('click',function(){const target=tab.dataset.recordTab;document.querySelectorAll('[data-record-tab]').forEach(function(item){const active=item.dataset.recordTab===target;item.classList.toggle('active',active);item.setAttribute('aria-selected',String(active));});document.querySelectorAll('[data-record-panel]').forEach(function(panel){panel.hidden=panel.dataset.recordPanel!==target;});});});</script><script>
(function(){
 const sidebar=document.getElementById('adminSidebar');
 const toggle=document.querySelector('[data-sidebar-toggle]');
 const backdrop=document.querySelector('[data-sidebar-backdrop]');
 if(!sidebar||!toggle||!backdrop)return;
 function setOpen(open){sidebar.classList.toggle('sidebar-open',open);document.body.classList.toggle('sidebar-menu-open',open);backdrop.hidden=!open;toggle.setAttribute('aria-expanded',String(open));toggle.setAttribute('aria-label',open?'Close navigation':'Open navigation');}
 toggle.addEventListener('click',()=>setOpen(!sidebar.classList.contains('sidebar-open')));
 backdrop.addEventListener('click',()=>setOpen(false));
 sidebar.querySelectorAll('a').forEach(a=>a.addEventListener('click',()=>setOpen(false)));
 document.addEventListener('keydown',e=>{if(e.key==='Escape')setOpen(false)});
 window.addEventListener('resize',()=>{if(window.innerWidth>800)setOpen(false)});
})();
</script></body></html>




