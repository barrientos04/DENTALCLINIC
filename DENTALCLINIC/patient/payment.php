<?php
require_once '../config/database.php';
require_login('patient');
$user=current_user(); $patientId=(int)$user['id']; $appointmentId=(int)($_GET['appointment_id']??$_POST['appointment_id']??0);
$payments=require '../config/payments.php'; $message=''; $error='';
$billing=db_one($conn,"SELECT b.*,a.service,a.`date`,a.`time`,a.status appointment_status,a.location FROM billing b JOIN appointments a ON a.id=b.appointment_id WHERE a.id={$appointmentId} AND b.patient_id={$patientId} LIMIT 1");
if(!$billing){http_response_code(404);die('Payment record not found.');}
$pendingProof=db_one($conn,"SELECT id FROM payment_proofs WHERE billing_id=".(int)$billing['id']." AND status='Pending' LIMIT 1");
$uploadDir=__DIR__.'/../storage/payment_proofs';
if(isset($_GET['download'])){
    $proofId=(int)$_GET['download'];
    $proof=db_one($conn,"SELECT pp.file_path FROM payment_proofs pp JOIN billing b ON b.id=pp.billing_id WHERE pp.id={$proofId} AND b.patient_id={$patientId} LIMIT 1");
    $path=$proof?realpath(__DIR__.'/../storage/payment_proofs/'.basename($proof['file_path'])):false;
    if(!$path||!is_file($path)){http_response_code(404);die('Proof not found.');}
    header('Content-Type: application/octet-stream');header('Content-Disposition: attachment; filename="'.basename($path).'"');readfile($path);exit;
}
if(isset($_POST['submit_proof'])){
    $type=(string)($_POST['payment_type']??'Full'); $method=(string)($_POST['payment_method']??'');
    $reference=trim((string)($_POST['reference_no']??'')); $amount=(float)$billing['amount'];
    if($billing['status']==='Paid')$error='This balance has already been paid.';
    elseif($pendingProof)$error='Your last payment proof is still waiting for clinic review.';
    elseif(!in_array($type,['Downpayment','Full'],true)||!in_array($method,['GCash','Bank Transfer'],true))$error='Choose a valid payment option.';
    elseif(empty($_FILES['proof']['tmp_name'])||($_FILES['proof']['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK)$error='Choose an image or PDF receipt to upload.';
    elseif((int)$_FILES['proof']['size']>5*1024*1024)$error='The proof file must be 5 MB or smaller.';
    else{
        $finfo=new finfo(FILEINFO_MIME_TYPE);$mime=$finfo->file($_FILES['proof']['tmp_name']);
        $extensions=['image/jpeg'=>'jpg','image/png'=>'png','image/webp'=>'webp','application/pdf'=>'pdf'];
        if(!isset($extensions[$mime]))$error='Only JPG, PNG, WEBP, or PDF proof files are accepted.';
        else{
            $amountDue=max(0,(float)$billing['balance']);$amountPaid=$type==='Full'?$amountDue:round($amountDue*(max(1,min(99,(float)$payments['downpayment_percent']))/100),2);
            $safeName=bin2hex(random_bytes(20)).'.'.$extensions[$mime];
            if(!is_dir($uploadDir))mkdir($uploadDir,0750,true);
            $htaccess=$uploadDir.'/.htaccess';if(!is_file($htaccess))file_put_contents($htaccess,'Options -Indexes'."\n".'<FilesMatch "\\.(php|phtml|phar)$">'."\n".'Require all denied'."\n".'</FilesMatch>'."\n");
            if(!move_uploaded_file($_FILES['proof']['tmp_name'],$uploadDir.'/'.$safeName))$error='Could not save the proof file. Please try again.';
            else{
                $billingId=(int)$billing['id'];
                $stmt=$conn->prepare('UPDATE billing SET payment_type=?,payment_method=?,reference_no=? WHERE id=? AND patient_id=?');
                if($stmt){$stmt->bind_param('sssii',$type,$method,$reference,$billingId,$patientId);$stmt->execute();$stmt->close();}
                $proofStmt=$conn->prepare("INSERT INTO payment_proofs(billing_id,file_path,status,amount_claimed) VALUES(?,?,'Pending',?)");
                if($proofStmt){$proofStmt->bind_param('isd',$billingId,$safeName,$amountPaid);$proofStmt->execute();$proofStmt->close();$message='Proof submitted. The clinic will review your transfer.';}
                else $error='Could not save the proof record.';
                $billing=db_one($conn,"SELECT b.*,a.service,a.`date`,a.`time`,a.status appointment_status,a.location FROM billing b JOIN appointments a ON a.id=b.appointment_id WHERE a.id={$appointmentId} AND b.patient_id={$patientId} LIMIT 1");
            }
        }
    }
}
$proofs=db_select($conn,'SELECT id,status,uploaded_at FROM payment_proofs WHERE billing_id='.(int)$billing['id'].' ORDER BY id DESC');
$pendingProof=db_one($conn,"SELECT id FROM payment_proofs WHERE billing_id=".(int)$billing['id']." AND status='Pending' LIMIT 1");
$downPercent=max(1,min(99,(float)$payments['downpayment_percent']));
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Payment | Dr. Eugel Solleza Dental Clinic</title><link rel="stylesheet" href="../assets/style.css?v=portal-theme-and-manual-appointment"><script src="../assets/theme.js?v=portal-theme-and-manual-appointment"></script></head><body class="clinic-booking-page"><header class="booking-page-nav"><a class="clinic-brand" href="index.php"><img class="brand-mark" src="../assets/clinic-logo.png" alt="Dental clinic logo"><span>DR. EUGEL SOLLEZA<small>DENTAL CLINIC</small></span></a><nav><a href="index.php">Home</a><a href="booking.php">Book again</a></nav><div class="booking-nav-actions"><a class="nav-book" href="../logout.php">Log out</a></div></header><main class="payment-page">
<div class="payment-page-heading"><span class="eyebrow">Booking payment</span><h1>Pay securely by transfer</h1><p>Choose a payment amount and upload your receipt. The clinic confirms your appointment after reviewing it.</p></div>
<?php if($message): ?><div class="info-note success-note"><?=e($message)?></div><?php endif; ?><?php if($error): ?><div class="info-note error-note"><?=e($error)?></div><?php endif; ?>
<div class="payment-layout"><section class="card payment-card"><span class="eyebrow">Appointment total</span><h2><?=e($billing['service'])?></h2><p class="muted"><?=date('M j, Y',strtotime($billing['date']))?> · <?=date('g:i A',strtotime($billing['time']))?> · <?=e($billing['location'])?></p><?php if((float)$billing['amount']<=0): ?><div class="info-note">Treatment pricing will be entered by your dentist after your consultation.</div><?php else: ?><div class="payment-amount">₱<?=number_format((float)$billing['amount'],2)?></div><?php endif; ?><?php if((float)$billing['balance']>0&&!$pendingProof): ?><form method="post" enctype="multipart/form-data" class="payment-form-simple"><input type="hidden" name="appointment_id" value="<?=$appointmentId?>"><label class="field">Payment amount<select name="payment_type"><option value="Full">Full payment · ₱<?=number_format((float)$billing['balance'],2)?></option><option value="Downpayment">Downpayment · <?=$downPercent?>% (₱<?=number_format((float)$billing['balance']*$downPercent/100,2)?>)</option></select></label><label class="field">Transfer method<select name="payment_method"><option value="GCash">GCash</option><option value="Bank Transfer">Bank transfer</option></select></label><div class="payment-instructions"><strong>Transfer details</strong><?php if($payments['gcash_number']): ?><p>GCash · <?=e($payments['gcash_name'])?> · <?=e($payments['gcash_number'])?></p><?php else: ?><p>Clinic GCash details need to be added to config/payments.php.</p><?php endif; ?><?php if($payments['bank_account_number']): ?><p><?=e($payments['bank_name'])?> · <?=e($payments['bank_account_name'])?> · <?=e($payments['bank_account_number'])?></p><?php else: ?><p>Clinic bank details need to be added to config/payments.php.</p><?php endif; ?></div><label class="field">Reference number <span>(optional)</span><input name="reference_no" maxlength="100"></label><label class="field">Receipt image or PDF<input name="proof" type="file" accept="image/jpeg,image/png,image/webp,application/pdf" required><small>Maximum file size: 5 MB.</small></label><button class="btn" type="submit" name="submit_proof">Submit payment proof</button></form><?php elseif($pendingProof): ?><p class="info-note">Your receipt is waiting for clinic review.</p><?php else: ?><p class="info-note success-note"><?=((float)$billing['amount']<=0)?'Treatment pricing is pending your dentist consultation.':'Your appointment balance is paid.'?></p><?php endif; ?></section><aside class="card payment-status-card"><span class="eyebrow">Review status</span><h2><?=e($billing['status'])?></h2><p>Your appointment is currently <strong><?=e($billing['appointment_status'])?></strong>.</p><p>Paid: ₱<?=number_format((float)$billing['amount_paid'],2)?><br>Balance: ₱<?=number_format((float)$billing['balance'],2)?></p><?php if($proofs&&$proofs->num_rows): ?><div class="proof-list"><strong>Uploaded proofs</strong><?php while($proof=$proofs->fetch_assoc()): ?><div><span><?=e($proof['status'])?> · <?=date('M j, Y',strtotime($proof['uploaded_at']))?></span><a href="payment.php?appointment_id=<?=$appointmentId?>&download=<?=$proof['id']?>">Download</a></div><?php endwhile; ?></div><?php endif; ?><a class="btn secondary" href="booking.php?confirmed=<?=$appointmentId?>">Back to booking</a></aside></div></main></body></html>
