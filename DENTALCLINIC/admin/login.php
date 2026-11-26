<?php
require_once '../config/database.php';

$msg='';
$next=trim($_GET['next']??$_POST['next']??'');
function safe_staff_next(string $next): string {
    if($next===''||preg_match('#^(https?:)?//#i',$next)||str_contains($next,'..'))return '';
    $path=strtolower(parse_url($next,PHP_URL_PATH)?:$next);
    return str_starts_with($path,'admin/')?ltrim($next,'/'):'';
}
$next=safe_staff_next($next);
if(isset($_SESSION['user'])){
    if(($_SESSION['user']['role']??'')!=='patient')redirect($next!==''?'../'.$next:'dashboard.php');
    $msg='A patient account is currently signed in. Please log out first before using the Staff Portal.';
}
if(isset($_POST['login'])){
    $email=trim((string)($_POST['email']??''));$password=(string)($_POST['password']??'');
    if(!filter_var($email,FILTER_VALIDATE_EMAIL))$msg='Please enter a valid email address.';
    else{
        $stmt=$conn->prepare("SELECT id,fullname,email,password,role,phone,branch FROM users WHERE email=? AND role IN ('admin','receptionist','dentist') LIMIT 1");
        if($stmt){$stmt->bind_param('s',$email);$stmt->execute();$stmt->bind_result($id,$fullname,$dbEmail,$hash,$role,$phone,$branch);$found=$stmt->fetch();$stmt->close();
            if($found&&password_verify($password,(string)$hash)){
                if($role!=='admin'&&empty($branch))$msg='This staff account needs a branch assignment. Please contact the administrator.';
                else{session_regenerate_id(true);$_SESSION['user']=['id'=>(int)$id,'fullname'=>$fullname,'email'=>$dbEmail,'role'=>$role,'phone'=>$phone,'branch'=>$branch];redirect($next!==''?'../'.$next:'dashboard.php');}
            }
        }
        if($msg==='')$msg='Staff/admin email or password is incorrect.';
    }
}
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="theme-color" content="#eaf5fc"><title>Staff Sign In | Dr. Eugel Solleza Dental Clinic</title><link rel="stylesheet" href="../assets/style.css?v=portal-theme-and-manual-appointment"><script src="../assets/theme.js?v=portal-theme-and-manual-appointment"></script></head><body class="admin-login-page"><main class="admin-login-shell"><a class="admin-login-brand" href="../index.php"><img class="logo" src="../assets/clinic-logo.png" alt="Dental clinic logo"><span>Dr. Eugel Solleza Dental Clinic<small>STAFF PORTAL</small></span></a><section class="admin-login-card" aria-labelledby="staff-login-title"><span class="admin-login-eyebrow">STAFF ACCESS</span><h1 id="staff-login-title">Welcome back</h1><p>Sign in to manage your clinic.</p><?php if($msg): ?><div class="notice"><?=e($msg)?></div><?php endif; ?><form method="post" class="admin-login-form"><input type="hidden" name="next" value="<?=e($next)?>"><div class="field"><label for="staff-email">Email address</label><input id="staff-email" name="email" type="email" value="<?=e($_POST['email']??'')?>" placeholder="admin@gmail.com" autocomplete="username" required></div><div class="field"><label for="staff-password">Password</label><input id="staff-password" name="password" type="password" placeholder="Enter your password" autocomplete="current-password" required></div><button class="admin-login-submit" name="login" value="1">Sign in <span aria-hidden="true">→</span></button></form></section><p class="admin-login-footer">Dr. Eugel Solleza Dental Clinic · Staff access</p></main></body></html>
