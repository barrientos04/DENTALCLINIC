<?php
require_once '../config/database.php';
require_login('admin');
$branches=require '../config/branches.php';
$branchNames=array_column($branches,0);
$message=''; $error='';
if(empty($_SESSION['csrf']))$_SESSION['csrf']=bin2hex(random_bytes(24));
$csrf=$_SESSION['csrf'];

if($_SERVER['REQUEST_METHOD']==='POST'&&!hash_equals($csrf,(string)($_POST['csrf']??''))){$error='Session check failed. Reload and try again.';}
elseif(isset($_POST['change_role'])){
    $targetId=(int)($_POST['user_id']??0);$newRole=(string)($_POST['new_role']??'');$newBranch=trim((string)($_POST['branch']??''));$adminId=(int)current_user()['id'];
    $target=$targetId?db_one($conn,"SELECT id,role FROM users WHERE id={$targetId} AND role IN ('admin','receptionist') LIMIT 1"):null;
    if(!$target||$targetId===$adminId||!in_array($newRole,['admin','receptionist'],true)||($newRole==='receptionist'&&!in_array($newBranch,$branchNames,true)))$error='Choose another admin or receptionist and choose a valid branch for receptionist access.';
    elseif($target['role']==='admin'&&$newRole!=='admin'&&(int)db_count($conn,"SELECT COUNT(*) c FROM users WHERE role='admin'")<=1)$error='The last admin account cannot be changed.';
    else{$branchValue=$newRole==='admin'?'':$newBranch;$stmt=$conn->prepare('UPDATE users SET role=?,branch=? WHERE id=?');if($stmt){$stmt->bind_param('ssi',$newRole,$branchValue,$targetId);if($stmt->execute())$message='Staff access updated.';else$error='Could not update staff access.';$stmt->close();}else$error='Could not update staff access.';}
}
elseif(isset($_POST['create_staff'])){
    $name=trim((string)($_POST['fullname']??''));$email=strtolower(trim((string)($_POST['email']??'')));$password=(string)($_POST['password']??'');$role=(string)($_POST['role']??'');$branch=trim((string)($_POST['branch']??''));$phone=trim((string)($_POST['phone']??''));$dentistId=(int)($_POST['dentist_id']??0);$specialization=trim((string)($_POST['specialization']??''));
    if($name===''||strlen($name)>120||!filter_var($email,FILTER_VALIDATE_EMAIL)||strlen($password)<8||!in_array($role,['admin','dentist','receptionist'],true)||($role!=='admin'&&!in_array($branch,$branchNames,true))){$error='Enter a name, valid email, password of at least 8 characters, role, and valid branch for non-admin staff.';}
    elseif(strlen($phone)>40){$error='Phone number is too long.';}
    elseif($role==='dentist'&&$dentistId===0&&($specialization===''||strlen($specialization)>120)){$error='Enter the dentist’s specialty to create a new profile, or select an unassigned profile.';}
    else{
        $branch=$role==='admin'?'':$branch;$hash=password_hash($password,PASSWORD_DEFAULT);$conn->begin_transaction();
        try{
            $stmt=$conn->prepare('INSERT INTO users(fullname,email,password,role,phone,branch) VALUES(?,?,?,?,?,?)');
            if(!$stmt)throw new RuntimeException('Could not prepare the account.');
            $stmt->bind_param('ssssss',$name,$email,$hash,$role,$phone,$branch);
            if(!$stmt->execute())throw new RuntimeException('Could not create the account. That email may already be in use.');
            $userId=(int)$conn->insert_id;$stmt->close();
            if($role==='dentist'){
                if($dentistId>0){
                    $link=$conn->prepare('UPDATE dentists SET user_id=? WHERE id=? AND (user_id IS NULL OR user_id=0)');
                    if(!$link)throw new RuntimeException('Could not prepare the dentist profile link.');
                    $link->bind_param('ii',$userId,$dentistId);$link->execute();$linked=$link->affected_rows===1;$link->close();
                    if(!$linked)throw new RuntimeException('That dentist profile is already linked. Choose another profile or create a new one.');
                }else{
                    $profile=$conn->prepare('INSERT INTO dentists(user_id,name,specialization,available_days) VALUES(?,?,?,?)');
                    if(!$profile)throw new RuntimeException('Could not prepare the new dentist profile.');
                    $days='Mon,Tue,Wed,Thu,Fri,Sat';$profile->bind_param('isss',$userId,$name,$specialization,$days);
                    if(!$profile->execute())throw new RuntimeException('Could not create the dentist profile.');
                    $dentistId=(int)$conn->insert_id;$profile->close();
                }
                $branchLink=$conn->prepare('INSERT IGNORE INTO dentist_branches(dentist_id,branch_name) VALUES(?,?)');
                if(!$branchLink)throw new RuntimeException('Could not prepare the dentist branch assignment.');
                $branchLink->bind_param('is',$dentistId,$branch);
                if(!$branchLink->execute())throw new RuntimeException('Could not assign the dentist to the selected branch.');
                $branchLink->close();
            }
            $conn->commit();$message=$role==='dentist'?'Dentist account and branch profile created.':'Staff account created.';
        }catch(Throwable $exception){$conn->rollback();$error=$exception->getMessage();}
    }
}
$dentists=db_select($conn,'SELECT id,name,specialization FROM dentists WHERE user_id IS NULL OR user_id=0 ORDER BY name');
$staff=db_select($conn,"SELECT id,fullname,email,role,branch FROM users WHERE role IN ('admin','receptionist','dentist') ORDER BY role,branch,fullname");
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Staff | Dr. Eugel Solleza Dental Clinic</title><link rel="stylesheet" href="../assets/style.css?v=portal-theme-and-manual-appointment"><script src="../assets/theme.js?v=portal-theme-and-manual-appointment"></script></head><body><main class="main" style="max-width:1100px;margin:auto;padding:32px 22px"><a class="clinic-page-brand" href="../patient/index.php#home"><img src="../assets/clinic-logo.png" alt=""><span>Dr. Eugel Solleza<small>Dental Clinic</small></span></a><div class="admin-top"><div><span class="eyebrow">Dr. Eugel Solleza Dental Clinic Admin</span><h1>Staff accounts</h1><p class="muted">Create staff logins and assign their access.</p></div><a class="btn secondary" href="dashboard.php">Back to dashboard</a></div>
<?php if($message): ?><div class="info-note success-note"><?=e($message)?></div><?php endif; ?><?php if($error): ?><div class="notice"><?=e($error)?></div><?php endif; ?>
<section class="card" style="margin:20px 0"><h2>Create staff account</h2><form method="post" class="settings-grid" style="grid-template-columns:repeat(auto-fit,minmax(210px,1fr))"><input type="hidden" name="csrf" value="<?=e($csrf)?>"><label class="field">Full name<input name="fullname" required maxlength="120"></label><label class="field">Email<input name="email" type="email" required maxlength="150"></label><label class="field">Temporary password<input name="password" type="password" minlength="8" required autocomplete="new-password"></label><label class="field">Role<select name="role" id="staff-role" required><option value="receptionist">Receptionist</option><option value="dentist">Dentist</option><option value="admin">Admin · full access</option></select></label><label class="field" id="staff-branch-field">Branch<select name="branch" required><option value="">Choose a branch</option><?php foreach($branches as $branchRow): ?><option value="<?=e($branchRow[0])?>"><?=e($branchRow[0])?></option><?php endforeach; ?></select></label><label class="field">Phone<input name="phone" type="tel" maxlength="40"></label><label class="field" id="dentist-profile-field">Existing dentist profile<select name="dentist_id" id="dentist-id"><option value="0">Create a new dentist profile</option><?php if($dentists):while($dentist=$dentists->fetch_assoc()): ?><option value="<?=$dentist['id']?>"><?=e($dentist['name'])?> · <?=e($dentist['specialization'])?></option><?php endwhile;endif; ?></select><small>If there are no profiles to link, a new profile will be created with this login.</small></label><label class="field" id="specialization-field">Dentist specialty<input name="specialization" maxlength="120" placeholder="Example: General Dentistry"></label><div class="field" style="align-self:end"><button class="btn" type="submit" name="create_staff" value="1">Create account</button></div></form></section>
<section class="table-card"><div class="table-head"><div><span class="eyebrow">Access</span><h2>Clinic staff</h2></div></div><div class="table-scroll"><table class="table"><thead><tr><th>Name</th><th>Email</th><th>Role</th><th>Branch</th><th>Update access</th></tr></thead><tbody><?php if($staff):while($person=$staff->fetch_assoc()): ?><tr><td><?=e($person['fullname'])?></td><td><?=e($person['email'])?></td><td><?=e(ucfirst($person['role']))?></td><td><?=e($person['branch']?:'All branches (unassigned)')?></td><td><?php if((int)$person['id']!==(int)current_user()['id']&&in_array($person['role'],['admin','receptionist'],true)): ?><form method="post" class="staff-role-form"><input type="hidden" name="csrf" value="<?=e($csrf)?>"><input type="hidden" name="user_id" value="<?=$person['id']?>"><select name="new_role" aria-label="Role for <?=e($person['fullname'])?>"><option value="admin" <?=$person['role']==='admin'?'selected':''?>>Admin · full access</option><option value="receptionist" <?=$person['role']==='receptionist'?'selected':''?>>Receptionist</option></select><select name="branch" aria-label="Branch for <?=e($person['fullname'])?>"><option value="">Choose branch</option><?php foreach($branches as $branchRow): ?><option value="<?=e($branchRow[0])?>" <?=($person['branch']??'')===$branchRow[0]?'selected':''?>><?=e($branchRow[0])?></option><?php endforeach; ?></select><button class="btn small" name="change_role" value="1">Save</button></form><?php else: ?><span class="muted">Current account</span><?php endif; ?></td></tr><?php endwhile;else: ?><tr><td colspan="5">No staff accounts yet.</td></tr><?php endif; ?></tbody></table></div></section></main><script>const role=document.getElementById('staff-role'),profile=document.getElementById('dentist-profile-field'),branch=document.querySelector('#staff-branch-field select'),dentistId=document.getElementById('dentist-id'),specialty=document.getElementById('specialization-field');function updateRoleFields(){const isDentist=role.value==='dentist';profile.hidden=!isDentist;specialty.hidden=!isDentist;specialty.querySelector('input').required=isDentist&&dentistId.value==='0';branch.required=role.value!=='admin';document.getElementById('staff-branch-field').hidden=role.value==='admin'}role.addEventListener('change',updateRoleFields);dentistId.addEventListener('change',updateRoleFields);updateRoleFields();document.querySelectorAll('.staff-role-form').forEach(form=>{const select=form.querySelector('[name=new_role]'),branchSelect=form.querySelector('[name=branch]');function sync(){branchSelect.required=select.value==='receptionist';branchSelect.hidden=select.value==='admin'}select.addEventListener('change',sync);sync()});</script></body></html>
