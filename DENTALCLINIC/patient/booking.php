<?php
require_once '../config/database.php';
$branches = require '../config/branches.php';
$proceduresResult=db_select($conn,"SELECT id,name,category,description,duration FROM procedures WHERE active=1 ORDER BY id");
$services=[]; if($proceduresResult) while($row=$proceduresResult->fetch_assoc()) $services[]=$row;
$knownLocations=array_column($branches,0);
$selectedLocation=trim((string)($_POST['location']??$_GET['location']??''));
if(!in_array($selectedLocation,$knownLocations,true)) $selectedLocation='';
$selectedProcedure=(int)($_POST['procedure']??$_GET['procedure']??0);
$autoDoctorRequested=(string)($_POST['auto_doctor']??$_GET['auto_doctor']??'')==='1';
$selectedService=null; foreach($services as $service) if((int)$service['id']===$selectedProcedure){$selectedService=$service;break;}
$selectedDate=(string)($_POST['date']??$_GET['date']??'');
if($selectedDate!==''&&!preg_match('/^\d{4}-\d{2}-\d{2}$/',$selectedDate)) $selectedDate='';
if($selectedDate!==''&&$selectedDate<date('Y-m-d')) $selectedDate='';
$selectedTime=(string)($_POST['time']??$_GET['time']??'');
$doctorChoice=(string)($_POST['dentist_id']??$_GET['dentist']??''); $anyDoctor=$doctorChoice==='any';
$dentistId=$anyDoctor?0:(int)$doctorChoice;
$user=current_user(); $isPatient=is_array($user)&&(($user['role']??'')==='patient');
$returnToRecords=(string)($_GET['return']??$_POST['return_to']??'')==='records';
if(isset($_GET['booking_issue'])){
    $selectedTime='';
    $staleToken=booking_hold_token();
    $releaseStale=$conn->prepare('DELETE FROM booking_slot_holds WHERE hold_token=?');
    if($releaseStale){$releaseStale->bind_param('s',$staleToken);$releaseStale->execute();$releaseStale->close();}
    unset($_SESSION['booking_lock']);
}
$error=isset($_GET['booking_issue'])?'Your account is ready, but that time is no longer available. Please choose another time.':''; $confirmedId=(int)($_GET['confirmed']??0); $authModalOpen=isset($_GET['auth']); $registerModalOpen=isset($_GET['register']);
$registerFirstName=trim((string)($_POST['register_first_name']??'')); $registerMiddleName=trim((string)($_POST['register_middle_name']??'')); $registerLastName=trim((string)($_POST['register_last_name']??'')); $registerEmail=trim((string)($_POST['register_email']??'')); $registerPhone=trim((string)($_POST['register_phone']??''));
$branch=null; foreach($branches as $item) if($item[0]===$selectedLocation){$branch=$item;break;}
$branchDoctors=$branch?dentists_for_branch($conn,$selectedLocation):[];
// Auto-pick the most relevant dentist for the chosen service, while keeping
// every dentist at this branch selectable by the patient.
$recommendedDentistId=0;
if($branchDoctors){
    $serviceTerms=[];
    if($selectedService){$category=strtolower((string)$selectedService['category']);$serviceTerms[]=$category;$serviceTerms=array_merge($serviceTerms,match($category){'diagnostic'=>['radiology','general dentistry','general dentist'],'preventive'=>['general dentistry','general dentist','preventive'],'restorative'=>['restorative dentistry','endodontics','prosthodontics'],'orthodontic'=>['orthodontics','orthodontist'],'cosmetic'=>['cosmetic dentistry','aesthetic dentistry'],'emergency'=>['oral surgery','emergency dentistry','oral surgeon'],default=>[]});foreach(preg_split('/[^a-z0-9]+/i',(string)$selectedService['name']) as $term)if(strlen($term)>=4)$serviceTerms[]=strtolower($term);}
    $bestScore=-1;
    foreach($branchDoctors as $candidate){$specialty=strtolower((string)$candidate['specialization']);$score=0;foreach(array_unique($serviceTerms) as $term)if($term!==''&&str_contains($specialty,$term))$score+=str_contains($term,' ')||strlen($term)>7?3:2;if($score>$bestScore){$bestScore=$score;$recommendedDentistId=(int)$candidate['id'];}}
    if($doctorChoice===''||$doctorChoice==='recommended'||$autoDoctorRequested)$dentistId=$recommendedDentistId;
}
if($anyDoctor&&!empty($_SESSION['booking_lock'])){$lock=$_SESSION['booking_lock'];if(($lock['date']??'')===$selectedDate&&($lock['time']??'')===$selectedTime&&($lock['location']??'')===$selectedLocation&&(int)($lock['expires']??0)>=time())$dentistId=(int)($lock['dentist_id']??0);}
if($dentistId&&!dentist_belongs_to_branch($conn,$dentistId,$selectedLocation)) $dentistId=0;
$selectedDentist=null; foreach($branchDoctors as $provider) if((int)$provider['id']===$dentistId){$selectedDentist=$provider;break;}
if(!empty($_SESSION['booking_lock'])&&((int)($_SESSION['booking_lock']['dentist_id']??0)!==$dentistId||($_SESSION['booking_location']??'')!==$selectedLocation)){
    $release=$conn->prepare('DELETE FROM booking_slot_holds WHERE hold_token=?');
    if($release){$token=booking_hold_token();$release->bind_param('s',$token);$release->execute();$release->close();}
    unset($_SESSION['booking_lock']);
}
$hasBookingSelection=$branch&&$selectedService&&($selectedDentist||$anyDoctor)&&$selectedDate!==''&&$selectedTime!=='';
$bookingReturnQuery=http_build_query(array_filter(['location'=>$selectedLocation,'procedure'=>$selectedProcedure,'dentist'=>$dentistId,'date'=>$selectedDate,'time'=>$selectedTime],static fn($value)=>$value!==''&&$value!==0));
$bookingReturnUrl=$returnToRecords?'records.php':'booking.php'.($bookingReturnQuery!==''?'?'.$bookingReturnQuery:'');
$bookingAuthUrl='booking.php?auth=1'.($returnToRecords?'&return=records':'').($bookingReturnQuery!==''?'&'.$bookingReturnQuery:'');
$confirmedBooking=$isPatient&&$confirmedId?db_one($conn,"SELECT a.*,d.name dentist_name,p.name procedure_name FROM appointments a LEFT JOIN dentists d ON d.id=a.dentist_id LEFT JOIN procedures p ON p.id=a.procedure_id WHERE a.id={$confirmedId} AND a.user_id=".(int)$user['id']." LIMIT 1"):null;

function create_booking_on_booking_page(mysqli $conn,int $userId,int $procedureId,int $dentistId,string $date,string $time,string $location): int {
    $lock=$_SESSION['booking_lock']??[];
    if (($lock['dentist_id']??0)!==$dentistId||($lock['date']??'')!==$date||($lock['time']??'')!==$time||($lock['location']??'')!==$location||($lock['expires']??0)<time()) {
        throw new RuntimeException('Your reserved time expired. Please choose the time again.');
    }
    if (!dentist_belongs_to_branch($conn,$dentistId,$location)) throw new RuntimeException('Please choose a doctor from the selected branch.');
    $procedure=db_one($conn,"SELECT id,name,price,duration FROM procedures WHERE id={$procedureId} AND active=1 LIMIT 1");
    if (!$procedure) throw new RuntimeException('Please select an active service.');
    $token=booking_hold_token();
    if(!booking_acquire_slot($conn,$dentistId,$date,$time,max(15,(int)$procedure['duration']),$token,600)) {
        throw new RuntimeException('That time is no longer available. Please choose another time.');
    }
    $_SESSION['booking_lock']=['dentist_id'=>$dentistId,'date'=>$date,'time'=>$time,'expires'=>time()+600,'location'=>$location];
    // Patients never receive a price quote from the procedure catalog. The treating dentist sets it after consultation.
    $service=(string)$procedure['name']; $amount=0.00; $status='Pending'; $notes='';
    $conn->begin_transaction();
    try {
        $source='Online';
        $insert=$conn->prepare('INSERT INTO appointments (user_id,dentist_id,procedure_id,service,date,time,status,notes,location,booking_source) VALUES (?,?,?,?,?,?,?,?,?,?)');
        if(!$insert) throw new RuntimeException('Unable to save your appointment.');
        $insert->bind_param('iiisssssss',$userId,$dentistId,$procedureId,$service,$date,$time,$status,$notes,$location,$source);
        if(!$insert->execute()) throw new RuntimeException('Unable to save your appointment.');
        $appointmentId=(int)$conn->insert_id; $insert->close();
        $homeBranch=$conn->prepare('UPDATE patient_profiles SET home_branch=COALESCE(home_branch,?) WHERE user_id=?');
        if($homeBranch){$homeBranch->bind_param('si',$location,$userId);$homeBranch->execute();$homeBranch->close();}
        $billing=$conn->prepare('INSERT INTO billing (appointment_id,patient_id,amount,payment_method,status,balance) VALUES (?,?,?,"Cash","Outstanding",?)');
        if(!$billing) throw new RuntimeException('Unable to prepare appointment billing.');
        $billing->bind_param('iidd',$appointmentId,$userId,$amount,$amount);
        if(!$billing->execute()) throw new RuntimeException('Unable to save appointment billing.');
        $billing->close();
        $release=$conn->prepare('DELETE FROM booking_slot_holds WHERE hold_token=?');
        if($release){$release->bind_param('s',$token);$release->execute();$release->close();}
        $conn->commit(); unset($_SESSION['booking_lock']); $_SESSION['booking_location']=$location;
        return $appointmentId;
    } catch(Throwable $e) { $conn->rollback(); throw $e; }
}

if(isset($_POST['register_inline'])){
    $firstName=trim((string)($_POST['register_first_name']??'')); $middleName=trim((string)($_POST['register_middle_name']??'')); $lastName=trim((string)($_POST['register_last_name']??'')); $middleInitial=$middleName!==''?strtoupper(substr($middleName,0,1)):''; $middleDisplay=$middleInitial!==''?$middleInitial.'.':''; $name=trim(implode(' ',array_filter([$firstName,$middleDisplay,$lastName],static fn($part)=>$part!==''))); $email=strtolower(trim((string)($_POST['register_email']??'')));
    $phone=trim((string)($_POST['register_phone']??'')); $phoneDigits=preg_replace('/\D+/', '', $phone); $password=(string)($_POST['register_password']??''); $confirm=(string)($_POST['register_confirm']??'');
    $accountInserted=false;
    if($firstName===''||$lastName===''||strlen($firstName)>60||strlen($middleName)>60||strlen($lastName)>60||strlen($name)>120) $error='Please enter your first and last name. Middle initial is optional.';
    elseif(!filter_var($email,FILTER_VALIDATE_EMAIL)) $error='Please enter a valid email address.';
    elseif($email!==''&&strlen($email)>150) $error='Your email address is too long.';
    elseif($phone!==''&&(strlen($phoneDigits)!==10||!preg_match('/^9[0-9]{9}$/',$phoneDigits))) $error='Enter 10 digits after +63, without the leading 0.';
    elseif(strlen($password)<6) $error='Your Dr. Eugel Solleza Dental Clinic password must be at least 6 characters.';
    elseif($password!==$confirm) $error='The passwords do not match.';
    else {
        if($phoneDigits!=='') $phone='+63'.$phoneDigits;
        $hash=password_hash($password,PASSWORD_DEFAULT); $role='patient';
        $stmt=$conn->prepare('INSERT INTO users(fullname,email,password,role,phone,first_name,last_name,middle_initial) VALUES(?,?,?,?,?,?,?,?)');
        if($stmt){$stmt->bind_param('ssssssss',$name,$email,$hash,$role,$phone,$firstName,$lastName,$middleInitial);if($stmt->execute()){
            $accountInserted=true;$newUserId=(int)$conn->insert_id; $profile=$conn->prepare('INSERT IGNORE INTO patient_profiles(user_id) VALUES(?)');
            if($profile){$profile->bind_param('i',$newUserId);$profile->execute();$profile->close();}
            session_regenerate_id(true);
            $_SESSION['user']=['id'=>$newUserId,'fullname'=>$name,'email'=>$email,'role'=>'patient','phone'=>$phone];
            redirect($bookingReturnUrl);
        }$stmt->close();}
        if(!$accountInserted)$error='That email is already registered or the account could not be created.';
    }
    if(!$accountInserted)$registerModalOpen=true;
}

if(isset($_POST['login_inline'])){
    $email=trim((string)($_POST['email']??'')); $password=(string)($_POST['password']??'');
    $valid=false;
    $stmt=$conn->prepare("SELECT id,fullname,email,password,role,phone FROM users WHERE email=? AND role='patient' LIMIT 1");
    if($stmt){$stmt->bind_param('s',$email);$stmt->execute();$stmt->bind_result($id,$fullName,$dbEmail,$passwordHash,$role,$phone);$valid=$stmt->fetch()&&password_verify($password,(string)$passwordHash);$stmt->close();if($valid){session_regenerate_id(true);$_SESSION['user']=['id'=>(int)$id,'fullname'=>$fullName,'email'=>$dbEmail,'role'=>'patient','phone'=>$phone];redirect($bookingReturnUrl);}}
    if(!$valid){$error='That email and password did not match a patient account.';$authModalOpen=true;}
}

$viewMonth=(string)($_GET['month']??($selectedDate?:date('Y-m-d')));
if(!preg_match('/^\d{4}-\d{2}(?:-\d{2})?$/',$viewMonth)) $viewMonth=date('Y-m-d');
$monthStart=strtotime(date('Y-m-01',strtotime($viewMonth)?:time())); $daysInMonth=(int)date('t',$monthStart); $firstDow=(int)date('w',$monthStart); $minDate=date('Y-m-d');
$slotDuration=max(15,(int)($selectedService['duration']??45));
$holdToken=booking_hold_token();
$availableSlots=[];
if($selectedDate&&$selectedService){
    if($anyDoctor){foreach($branchDoctors as $provider){foreach(booking_available_slots($conn,(int)$provider['id'],$selectedDate,$slotDuration,$holdToken) as $slot){$slot['dentist_id']=(int)$provider['id'];$availableSlots[$slot['time']]=$slot;}}$availableSlots=array_values($availableSlots);}
    elseif($dentistId)$availableSlots=booking_available_slots($conn,$dentistId,$selectedDate,$slotDuration,$holdToken);
}
$anyDoctorDateAvailable=static function(string $day) use($anyDoctor,$branchDoctors,$conn): bool { if(!$anyDoctor)return false;foreach($branchDoctors as $provider)if(dentist_is_available($conn,(int)$provider['id'],$day))return true;return false; };
$alternateBranch=null;
$alternateCandidates=$branches;
if($branch){$distanceFromSelected=static function(array $candidate) use($branch): float {$lat1=(float)($branch[5]??0);$lon1=(float)($branch[6]??0);$lat2=(float)($candidate[5]??0);$lon2=(float)($candidate[6]??0);$toRad=static fn(float $value): float=>$value*M_PI/180;$dLat=$toRad($lat2-$lat1);$dLon=$toRad($lon2-$lon1);$h=sin($dLat/2)**2+cos($toRad($lat1))*cos($toRad($lat2))*sin($dLon/2)**2;return 6371*2*atan2(sqrt($h),sqrt(1-$h));};usort($alternateCandidates,static fn(array $a,array $b): int=>$distanceFromSelected($a)<=>$distanceFromSelected($b));}
if($selectedDate&&$selectedService&&!$availableSlots){
    foreach($alternateCandidates as $candidate){
        if($candidate[0]===$selectedLocation)continue;
        foreach(dentists_for_branch($conn,$candidate[0]) as $candidateDentist){
            if(booking_available_slots($conn,(int)$candidateDentist['id'],$selectedDate,$slotDuration,$holdToken)){$alternateBranch=$candidate[0];break 2;}
        }
    }
}
if($selectedTime!==''&&!in_array($selectedTime,array_column($availableSlots,'time'),true)) $selectedTime='';

if(isset($_POST['book_now'])){
    $slotMinute=-1; if(preg_match('/^(\d{2}):(\d{2}):00$/',$selectedTime,$parts)) $slotMinute=(int)$parts[1]*60+(int)$parts[2];
    $validDate=$selectedDate!==''&&$selectedDate>=$minDate&&dentist_is_available($conn,$dentistId,$selectedDate);
    $validTime=false; foreach($availableSlots as $slot) if($slot['time']===$selectedTime)$validTime=true;
    if(!$branch||!$selectedService||!$selectedDentist||!$validDate||!$validTime||$slotMinute<600||$slotMinute+$slotDuration>1260){
        $error='Please choose a clinic, service, dentist, available date, and open time before booking.';
    } elseif (!booking_acquire_slot($conn,$dentistId,$selectedDate,$selectedTime,$slotDuration,$holdToken,600)) {
        $error='Someone just reserved that time. Please choose another available time.';
    } else {
        $_SESSION['booking_location']=$selectedLocation;
        $_SESSION['booking_lock']=['dentist_id'=>$dentistId,'date'=>$selectedDate,'time'=>$selectedTime,'expires'=>time()+600,'location'=>$selectedLocation];
        if($isPatient){try{$appointmentId=create_booking_on_booking_page($conn,(int)$user['id'],$selectedProcedure,$dentistId,$selectedDate,$selectedTime,$selectedLocation);redirect('booking.php?confirmed='.$appointmentId.'&'.http_build_query(['location'=>$selectedLocation,'procedure'=>$selectedProcedure,'dentist'=>$dentistId,'date'=>$selectedDate,'time'=>$selectedTime]));}catch(Throwable $e){$error=$e->getMessage();}}else{$authModalOpen=true;}
    }
}

$mapsUrl=$branch?'https://maps.google.com/?q='.rawurlencode($branch[2]):'#';
$phone=$branch?$branch[3]:'';
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="theme-color" content="#155f9e"><title>Book an Appointment | Dr. Eugel Solleza Dental Clinic</title><link rel="stylesheet" href="../assets/style.css?v=portal-theme-and-manual-appointment"><script src="../assets/theme.js?v=portal-theme-and-manual-appointment"></script></head>
<body class="clinic-site clinic-booking-page">
<header class="booking-page-nav"><a class="clinic-brand" href="index.php"><img class="brand-mark" src="../assets/clinic-logo.png" alt="Dental clinic logo"><span>DR. EUGEL SOLLEZA<small>DENTAL CLINIC</small></span></a><nav><a href="index.php">Home</a><a href="index.php#services">Services</a><a href="index.php#locations">Locations</a><a href="index.php#contact">Contact</a></nav><div class="booking-nav-actions"><?php if(!$isPatient): ?><a class="booking-account-link" href="<?=e($bookingAuthUrl)?>">Sign in / Sign up</a><a class="nav-book" href="index.php">Back to Home</a><?php else: ?><span class="booking-user-label">Hi, <?=e(explode(' ',trim($user['fullname']??'Patient'))[0])?></span><a class="booking-account-link" href="records.php">My bookings</a><a class="nav-book" href="../logout.php">Log out</a><?php endif; ?></div></header>
<main class="live-booking-wrap">
<div class="live-booking-panel">
<section class="live-booking-main">
<?php if($confirmedBooking): ?><div class="booking-confirmation-card"><span class="booking-confirmation-icon">✓</span><p class="live-booking-label">BOOKING REQUEST RECEIVED</p><h1>Thank you, <?=e(explode(' ',trim($user['fullname']??'Patient'))[0])?>.</h1><p>Your appointment request has been saved. The clinic will contact you to confirm the details.</p><div class="booking-confirmation-details"><span>Service<strong><?=e($confirmedBooking['procedure_name']??$confirmedBooking['service'])?></strong></span><span>Doctor<strong><?=e($confirmedBooking['dentist_name']??'Clinic dentist')?></strong></span><span>Date and time<strong><?=date('D, M j, Y',strtotime($confirmedBooking['date']))?> · <?=date('g:i A',strtotime($confirmedBooking['time']))?></strong></span><span>Branch<strong><?=e($confirmedBooking['location'])?></strong></span></div><a class="booking-continue-button secondary" href="booking.php">Book another visit <span>→</span></a></div><?php else: ?>
<?php if($error): ?><div class="info-note error-note"><?=e($error)?></div><?php endif; ?>
<form id="booking-options" method="get" action="booking.php"><input type="hidden" id="date-value" name="date" value="<?=e($selectedDate)?>"><input type="hidden" id="month-value" name="month" value="<?=e(date('Y-m',$monthStart))?>">
<div class="live-booking-label">BRANCH</div><div class="location-bar"><select name="location" id="location-select" aria-label="Choose branch" required><option value="" disabled selected hidden>Select a branch</option><?php foreach($branches as $item): $branchDisplayName=preg_replace('/\s+Branch(?:\s+\(.*\))?$/i','',$item[0]); ?><option value="<?=e($item[0])?>" <?=$selectedLocation===$item[0]?'selected':''?>><?=e($branchDisplayName.' ('.$item[2].')')?></option><?php endforeach; ?></select><button type="button" class="nearest-branch-button" id="nearest-branch">Find nearest branch</button></div>
<div class="live-booking-label dentist-label">SELECT A DENTIST</div><div class="provider-row"><label for="dentist-select">Dentist</label><select name="dentist" id="dentist-select" aria-label="Choose a dentist" required <?=$branchDoctors?'':'disabled'?>><option value="" disabled <?=$dentistId||$anyDoctor?'':'selected'?> hidden>Choose a dentist</option><?php foreach($branchDoctors as $provider): ?><option value="<?=$provider['id']?>" <?=(int)$provider['id']===$dentistId?'selected':''?>><?=e($provider['name'])?><?=($selectedService&&(int)$provider['id']===$recommendedDentistId)?' · Recommended for this service':''?></option><?php endforeach; ?><option value="any" <?=$anyDoctor?'selected':''?>>Any available dentist</option></select><input type="hidden" name="auto_doctor" id="auto-doctor" value="<?=$autoDoctorRequested||$doctorChoice===''?'1':'0'?>"><small class="doctor-suggestion" id="dentist-suggestion" aria-live="polite"><?php if($anyDoctor): ?>We will match an available dentist to your chosen time.<?php elseif($selectedDentist&&$autoDoctorRequested&&$selectedService): ?>Recommended and selected automatically: <?=e($selectedDentist['name'])?>. You can choose another dentist.<?php elseif($selectedDentist): ?>Selected dentist: <?=e($selectedDentist['name'])?><?php else: ?>Choose a branch to see its dentists.<?php endif; ?></small><?php if(!$branchDoctors): ?><small class="sample-provider-note">No dentists are assigned to this branch yet. Ask an administrator to link a dentist profile to this branch.</small><?php endif; ?></div>
<div class="live-booking-label service-label">SELECT A SERVICE</div><div class="selected-service-row"><select name="procedure" id="procedure-select" aria-label="Select a service" required <?=$services?'':'disabled'?>><option value="" disabled <?=$selectedProcedure?'':'selected'?> hidden><?=$services?"Select a service":"No services available"?></option><?php foreach($services as $service): ?><option value="<?=$service['id']?>" <?=$selectedProcedure===(int)$service['id']?'selected':''?>><?=e($service['name'])?></option><?php endforeach; ?></select><div class="service-row-meta"><small><?=$selectedService?e($selectedService['duration']).' min':'Choose a service'?></small><?php if($selectedService): ?><small class="selected-service-description"><?=e($selectedService['description'])?></small><?php endif; ?></div><span class="service-check">✓</span></div>
</form>
<div class="date-time-title">SELECT DATE AND TIME</div><div class="date-time-grid"><section class="calendar-card"><div class="month-bar"><a href="booking.php?location=<?=urlencode($selectedLocation)?>&procedure=<?=$selectedProcedure?>&dentist=<?=$anyDoctor?'any':$dentistId?>&month=<?=date('Y-m',strtotime('-1 month',$monthStart))?>" aria-label="Previous month">‹</a><strong><?=date('M',$monthStart)?></strong><a href="booking.php?location=<?=urlencode($selectedLocation)?>&procedure=<?=$selectedProcedure?>&dentist=<?=$anyDoctor?'any':$dentistId?>&month=<?=date('Y-m',strtotime('+1 month',$monthStart))?>" aria-label="Next month">›</a><span class="year-nav"><a href="booking.php?location=<?=urlencode($selectedLocation)?>&procedure=<?=$selectedProcedure?>&dentist=<?=$anyDoctor?'any':$dentistId?>&month=<?=date('Y-m',strtotime('-1 year',$monthStart))?>">‹</a> <?=date('Y',$monthStart)?> <a href="booking.php?location=<?=urlencode($selectedLocation)?>&procedure=<?=$selectedProcedure?>&dentist=<?=$anyDoctor?'any':$dentistId?>&month=<?=date('Y-m',strtotime('+1 year',$monthStart))?>">›</a></span></div><div class="live-calendar-grid"><?php foreach(['Mon','Tue','Wed','Thu','Fri','Sat','Sun'] as $dayName): ?><span class="calendar-dow"><?=$dayName?></span><?php endforeach; ?><?php $offset=($firstDow+6)%7; for($i=0;$i<$offset;$i++): ?><span></span><?php endfor; for($day=1;$day<=$daysInMonth;$day++): $dateValue=date('Y-m-', $monthStart).str_pad((string)$day,2,'0',STR_PAD_LEFT); $past=$dateValue<$minDate; $available=$selectedService&&($dentistId>0?dentist_is_available($conn,$dentistId,$dateValue):$anyDoctorDateAvailable($dateValue)); ?><button type="button" class="live-day <?=$past||!$available?'unavailable':''?> <?=$dateValue===$selectedDate?'chosen':''?>" <?=$past||!$available?'disabled':''?> data-date="<?=$dateValue?>"><?=$day?></button><?php endfor; ?></div><div class="calendar-legend"><span>● Available</span><span>● Selected</span></div><?php if(!$selectedLocation): ?><p class="availability-note">Choose a branch to see available dates.</p><?php elseif(!$services): ?><p class="availability-note">No services are loaded. Refresh the page after setting up the clinic database.</p><?php elseif(!$selectedService): ?><p class="availability-note">Choose a service above to see available dates.</p><?php elseif(!$branchDoctors): ?><p class="availability-note">No doctors are listed for this branch yet. Refresh after updating the clinic project.</p><?php elseif(!$dentistId&&!$anyDoctor): ?><p class="availability-note">Choose a doctor above to see available dates.</p><?php endif; ?></section>
<section class="time-card"><h3><?=e($selectedDate?date('D, M j Y',strtotime($selectedDate)):'Choose a date')?></h3><div class="time-options"><?php if(!$selectedDate): ?><p class="time-placeholder">Select an available date to view open times.</p><?php elseif(!$selectedService): ?><p class="time-placeholder">Select a service to view appointment times.</p><?php elseif(!$availableSlots): ?><p class="time-placeholder">No open times for this date. Please select another date.</p><?php if($alternateBranch): ?><p class="availability-note">This branch is full. Try <a href="booking.php?location=<?=urlencode($alternateBranch)?>&procedure=<?=$selectedProcedure?>&date=<?=urlencode($selectedDate)?>"><?=e($alternateBranch)?></a>.</p><?php endif; ?><?php else: foreach($availableSlots as $slot): ?><label class="time-option"><span><?=e($slot['label'])?></span><input type="radio" name="time" value="<?=e($slot['time'])?>" data-dentist="<?=e($slot['dentist_id']??$dentistId)?>" form="booking-submit" <?=$selectedTime===$slot['time']?'checked':''?>><i></i></label><?php endforeach; endif; ?></div></section></div>
<form id="booking-submit" method="post"><input type="hidden" name="location" value="<?=e($selectedLocation)?>"><input type="hidden" name="procedure" value="<?=$selectedProcedure?>"><input type="hidden" name="dentist_id" value="<?=$anyDoctor?'any':$dentistId?>"><input type="hidden" name="date" value="<?=e($selectedDate)?>"><div class="booking-total-row"><button class="booking-now-button" type="submit" name="book_now" value="1" <?=$selectedLocation&&$selectedService&&($selectedDentist||$anyDoctor)&&$selectedDate&&$selectedTime?'':'disabled'?>>BOOK NOW</button></div></form>
<?php endif; ?>
</section>

</div></main>
<div class="booking-modal-backdrop <?=$authModalOpen?'is-open':''?>" id="auth-modal" aria-hidden="<?=$authModalOpen?'false':'true'?>"><section class="booking-auth-dialog" role="dialog" aria-modal="true" aria-labelledby="auth-title"><header><h2 id="auth-title">Log in to continue</h2><button type="button" id="close-auth" aria-label="Close">×</button></header><div class="booking-auth-content"><?php if($authModalOpen&&$error): ?><div class="notice"><?=e($error)?></div><?php endif; ?><p>Sign in to continue booking or view your appointments.</p><form method="post" action="booking.php" class="booking-auth-form"><input type="hidden" name="return_to" value="<?=$returnToRecords?'records':''?>"><input type="hidden" name="location" value="<?=e($selectedLocation)?>"><input type="hidden" name="procedure" value="<?=$selectedProcedure?>"><input type="hidden" name="dentist_id" value="<?=$anyDoctor?'any':$dentistId?>"><input type="hidden" name="date" value="<?=e($selectedDate)?>"><input type="hidden" name="time" value="<?=e($selectedTime)?>"><label>Email address<input type="email" name="email" autocomplete="email" required></label><label>Password<input type="password" name="password" autocomplete="current-password" required></label><button type="submit" name="login_inline" value="1">Log in</button></form><div class="auth-create-row"><span>New to Dr. Eugel Solleza Dental Clinic?</span><a class="auth-create-button" href="#register-modal" id="open-register">Create an account</a></div></div></section></div>
<div class="booking-modal-backdrop <?=$registerModalOpen?'is-open':''?>" id="register-modal" aria-hidden="<?=$registerModalOpen?'false':'true'?>"><section class="booking-auth-dialog booking-register-dialog" role="dialog" aria-modal="true" aria-labelledby="register-title"><header><h2 id="register-title">Create your patient account</h2><button type="button" id="close-register" aria-label="Close">×</button></header><div class="booking-auth-content"><?php if($registerModalOpen&&$error): ?><div class="notice"><?=e($error)?></div><?php endif; ?><p>Create an account to complete and manage your booking.</p><form method="post" action="booking.php" class="booking-auth-form booking-register-form"><input type="hidden" name="location" value="<?=e($selectedLocation)?>"><input type="hidden" name="procedure" value="<?=$selectedProcedure?>"><input type="hidden" name="dentist_id" value="<?=$anyDoctor?'any':$dentistId?>"><input type="hidden" name="date" value="<?=e($selectedDate)?>"><input type="hidden" name="time" value="<?=e($selectedTime)?>"><div class="register-name-grid"><label>First name<input name="register_first_name" value="<?=e($registerFirstName)?>" autocomplete="given-name" required maxlength="60"></label><label>Middle initial <span>(optional)</span><input name="register_middle_name" value="<?=e($registerMiddleName)?>" autocomplete="additional-name" maxlength="1"></label><label class="register-last-name">Last name<input name="register_last_name" value="<?=e($registerLastName)?>" autocomplete="family-name" required maxlength="60"></label></div><label>Phone number <span>(optional)</span><div class="phone-input-control"><span class="phone-country-code" aria-hidden="true">+63</span><input name="register_phone" value="<?=e($registerPhone)?>" type="tel" inputmode="numeric" autocomplete="tel-national" maxlength="10" pattern="[0-9]{10}" title="Enter exactly 10 digits after +63." placeholder="9XX XXX XXXX"></div><small class="phone-input-hint">Enter 10 digits, without the first 0.</small></label><label>Email address<input name="register_email" value="<?=e($registerEmail)?>" type="email" autocomplete="email" maxlength="150" placeholder="you@gmail.com" required></label><label>Password<input name="register_password" type="password" autocomplete="new-password" minlength="6" required></label><label>Confirm password<input name="register_confirm" type="password" autocomplete="new-password" minlength="6" required></label><small class="register-password-hint">Use at least 6 characters. This password is only for your Dr. Eugel Solleza Dental Clinic account.</small><label class="register-consent"><input type="checkbox" required><span>I confirm that my information is accurate.</span></label><button type="submit" name="register_inline" value="1">Create account</button></form><div class="auth-create-row register-login-row"><span>Already have an account?</span><a class="auth-create-button" href="#auth-modal" id="back-to-login">Log in</a></div></div></section></div>
<div class="booking-modal-backdrop slot-conflict-backdrop" id="slot-conflict-modal" aria-hidden="true"><section class="booking-auth-dialog slot-conflict-dialog" role="dialog" aria-modal="true" aria-labelledby="slot-conflict-title"><header><h2 id="slot-conflict-title">That time is no longer available</h2><button type="button" id="close-slot-conflict" aria-label="Close">×</button></header><div class="booking-auth-content"><p id="slot-conflict-message">Another patient reserved this time first. Please choose another available time.</p><button type="button" class="slot-conflict-ok" id="slot-conflict-ok">Choose another time</button></div></section></div>
<script>
const locationData=<?=json_encode(array_map(fn($b)=>['name'=>$b[0],'address'=>$b[2],'phone'=>$b[3],'lat'=>$b[5]??null,'lng'=>$b[6]??null],$branches),JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT)?>;
const branchSelect=document.querySelector('[name="location"]#location-select'),serviceSelect=document.getElementById('procedure-select'),dentistSelect=document.getElementById('dentist-select'),optionsForm=document.getElementById('booking-options');
const dentistNames=<?=json_encode(array_column($branchDoctors,'name','id'),JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT)?>;const dentistSuggestion=document.getElementById('dentist-suggestion'),autoDoctorField=document.getElementById('auto-doctor');function suggestDentist(id){if(!dentistSuggestion)return;const name=dentistNames[id];dentistSuggestion.textContent=name?(autoDoctorField.value==='1'?'Recommended and selected automatically: '+name+'. You can choose another dentist.':'Selected dentist: '+name):(dentistSelect.value==='any'?'We will match an available dentist to your chosen time.':'Choose a dentist or select any available dentist.')}
branchSelect.addEventListener('change',()=>optionsForm.submit());document.getElementById('nearest-branch').addEventListener('click',()=>{if(!navigator.geolocation){alert('Branch search is not available in this browser. Please choose a branch from the list.');return}navigator.geolocation.getCurrentPosition(position=>{const distance=(a,b)=>{const rad=x=>x*Math.PI/180,lat1=rad(position.coords.latitude),lat2=rad(a.lat),dlat=rad(a.lat-position.coords.latitude),dlon=rad(a.lng-position.coords.longitude),h=Math.sin(dlat/2)**2+Math.cos(lat1)*Math.cos(lat2)*Math.sin(dlon/2)**2;return 6371*2*Math.atan2(Math.sqrt(h),Math.sqrt(1-h))};const nearest=locationData.filter(x=>x.lat&&x.lng).sort((a,b)=>distance(a)-distance(b))[0];if(nearest){branchSelect.value=nearest.name;optionsForm.submit()}},()=>alert('We could not get your current position. Please choose a branch from the list.'),{enableHighAccuracy:false,timeout:8000,maximumAge:300000})});serviceSelect.addEventListener('change',()=>optionsForm.submit());dentistSelect.addEventListener('change',()=>{autoDoctorField.value='0';optionsForm.submit()});
document.querySelectorAll('.live-day:not(:disabled)').forEach(day=>day.addEventListener('click',()=>{document.getElementById('date-value').value=day.dataset.date;document.getElementById('month-value').value=day.dataset.date.slice(0,7);optionsForm.submit()}));
const availabilityStatus=document.createElement('p');availabilityStatus.id='availability-status';availabilityStatus.textContent='Availability refreshes automatically. Selecting a time holds it for 10 minutes.';document.querySelector('.time-card').append(availabilityStatus);
const timeBox=document.querySelector('.time-options'),bookButton=document.querySelector('.booking-now-button'),dentistIdField=document.querySelector('#booking-submit [name="dentist_id"]');
function bindTimeChoices(){timeBox.querySelectorAll('input[name="time"]').forEach(input=>input.addEventListener('change',()=>{if(dentistIdField&&input.dataset.dentist)dentistIdField.value=input.dataset.dentist;if(input.dataset.dentist)suggestDentist(input.dataset.dentist);reserveTime(input)}))}
async function reserveTime(input){bookButton.disabled=true;availabilityStatus.textContent='Checking and holding that time…';const body=new URLSearchParams({reserve:'1',procedure:serviceSelect.value,dentist_id:dentistIdField.value,date:document.getElementById('date-value').value,time:input.value,location:branchSelect.value});try{const response=await fetch('booking_availability.php',{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},body,cache:'no-store'});const result=await response.json();if(!result.ok){input.checked=false;availabilityStatus.textContent=result.message||'That time was just taken. Choose another.';drawTimes(result.slots||[]);if(response.status===409)showSlotConflict(result.message);return}availabilityStatus.textContent='Time held for 10 minutes. Complete your booking to keep it.';bookButton.disabled=false}catch(e){input.checked=false;availabilityStatus.textContent='Could not refresh availability. Please try selecting the time again.'}}
function drawTimes(slots){const chosen=timeBox.querySelector('input[name="time"]:checked')?.value;timeBox.replaceChildren();if(!slots.length){const empty=document.createElement('p');empty.className='time-placeholder';empty.textContent='No open times for this date. Please select another date.';timeBox.append(empty);bookButton.disabled=true;return}slots.forEach(slot=>{const label=document.createElement('label');label.className='time-option';const text=document.createElement('span');text.textContent=slot.label;const radio=document.createElement('input');radio.type='radio';radio.name='time';radio.value=slot.time;radio.checked=slot.time===chosen;const retainedDentist=radio.checked&&dentistIdField.value&&dentistIdField.value!=='any'?dentistIdField.value:slot.dentist_id;if(retainedDentist)radio.dataset.dentist=retainedDentist;if(radio.checked&&radio.dataset.dentist){dentistIdField.value=radio.dataset.dentist;suggestDentist(radio.dataset.dentist)};radio.setAttribute('form','booking-submit');const circle=document.createElement('i');label.append(text,radio,circle);timeBox.append(label)});bindTimeChoices();if(chosen&&!slots.some(slot=>slot.time===chosen)){bookButton.disabled=true;availabilityStatus.textContent='The selected time is no longer available. Please choose another.'}}
bindTimeChoices();
const authModal=document.getElementById('auth-modal'),registerModal=document.getElementById('register-modal'),slotConflictModal=document.getElementById('slot-conflict-modal');function openModal(modal){modal.classList.add('is-open');modal.setAttribute('aria-hidden','false')}function closeModal(modal){modal.classList.remove('is-open');modal.setAttribute('aria-hidden','true')}function showSlotConflict(message){document.getElementById('slot-conflict-message').textContent=message||'Another patient reserved this time first. Please choose another available time.';openModal(slotConflictModal)}document.getElementById('open-register').addEventListener('click',e=>{e.preventDefault();closeModal(authModal);openModal(registerModal);registerModal.querySelector('[name="register_first_name"]').focus()});document.getElementById('back-to-login').addEventListener('click',e=>{e.preventDefault();closeModal(registerModal);openModal(authModal)});document.getElementById('close-auth').addEventListener('click',()=>closeModal(authModal));document.getElementById('close-register').addEventListener('click',()=>closeModal(registerModal));document.getElementById('close-slot-conflict').addEventListener('click',()=>closeModal(slotConflictModal));document.getElementById('slot-conflict-ok').addEventListener('click',()=>closeModal(slotConflictModal));[authModal,registerModal,slotConflictModal].forEach(modal=>modal.addEventListener('click',e=>{if(e.target===modal)closeModal(modal)}));document.addEventListener('keydown',e=>{if(e.key==='Escape')[authModal,registerModal,slotConflictModal].forEach(closeModal)});
const bookingDate='<?=e($selectedDate)?>';function updateLiveTimes(){const now=new Date(),today=[now.getFullYear(),String(now.getMonth()+1).padStart(2,'0'),String(now.getDate()).padStart(2,'0')].join('-');if(bookingDate&&bookingDate<today){location.href='booking.php?location='+encodeURIComponent('<?=e($selectedLocation)?>')+'&procedure=<?=intval($selectedProcedure)?>&dentist=<?= $anyDoctor?'any':intval($dentistId) ?>';return}if(today!==bookingDate)return;const minute=now.getHours()*60+now.getMinutes();document.querySelectorAll('.time-option input').forEach(i=>{const t=i.value.split(':').map(Number),slot=t[0]*60+t[1];if(slot<=minute){i.disabled=true;i.checked=false;i.closest('.time-option').classList.add('time-passed')}});bookButton.disabled=!document.querySelector('input[name="time"]:checked')}updateLiveTimes();setInterval(updateLiveTimes,30000);
async function refreshAvailability(){if(!branchSelect.value||!serviceSelect.value||!dentistSelect.value||!document.getElementById('date-value').value)return;try{const query=new URLSearchParams({procedure:serviceSelect.value,dentist_id:dentistSelect.value,location:branchSelect.value,date:document.getElementById('date-value').value});const response=await fetch('booking_availability.php?'+query.toString(),{cache:'no-store'});const result=await response.json();const selected=timeBox.querySelector('input[name="time"]:checked')?.value;if(selected&&!(result.slots||[]).some(slot=>slot.time===selected)){bookButton.disabled=true;availabilityStatus.textContent='The selected time is no longer available. Please choose another.';showSlotConflict('Another patient reserved this time first. Please choose another available time.')}drawTimes(result.slots||[])}catch(e){availabilityStatus.textContent='Availability refresh failed. Reload the page to check current times.'}}if(document.getElementById('date-value').value&&serviceSelect.value&&dentistSelect.value){refreshAvailability();setInterval(refreshAvailability,15000)}
</script></body></html>




