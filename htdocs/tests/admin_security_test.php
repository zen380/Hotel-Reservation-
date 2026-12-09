<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/../includes/admin_security.php';
ini_set('session.save_path', sys_get_temp_dir());
session_start();
$pdo = new PDO('mysql:host=localhost;dbname=reserva_db;charset=utf8mb4', 'root', '', [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
// Connection-local temporary tables shadow production tables, with no persisted test users or settings.
foreach (['reserva_users','reserva_settings','reserva_admin_security','reserva_admin_audit'] as $table) {
    $schema=$pdo->query("SHOW CREATE TABLE $table")->fetch(PDO::FETCH_NUM)[1];
    $pdo->exec(preg_replace('/^CREATE TABLE/', 'CREATE TEMPORARY TABLE', $schema));
}
$password = 'QA-password-only!192';
$pdo->prepare("INSERT INTO reserva_users (id,name,email,password,role,phone,theme_pref,email_alerts) VALUES (501,'QA Admin','qa@example.invalid',?,'admin','123','light',1),(502,'Other Admin','other@example.invalid',?,'admin','456','light',1),(503,'Guest','guest@example.invalid',?,'user','789','light',1)")->execute(array_fill(0,3,password_hash($password,PASSWORD_DEFAULT)));
$pdo->exec("INSERT INTO reserva_settings (setting_key,setting_value) VALUES ('hotel_name','Original hotel'),('hotel_email','hotel@example.invalid'),('hotel_phone','123'),('hotel_address','Original address')");
$_SESSION = ['user_id'=>501];
$checks = [];
function check($condition, $label) { global $checks; if (!$condition) throw new RuntimeException('FAIL: '.$label); $checks[]=$label; }
function rejects(callable $call, string $label) { $caught=false; try {$call();} catch(RuntimeException $e) {$caught=true;} check($caught,$label); }
function u() { global $pdo; return $pdo->query('SELECT * FROM reserva_users WHERE id=501')->fetch(); }
function input(array $values=[]): array { return array_merge(['csrf'=>adminCsrf()],$values); }
function draft(string $name='Changed hotel') { global $pdo; adminCreateDraft($pdo,501,u(),adminSettings($pdo),input(['section'=>'hotel','hotel_name'=>$name,'hotel_email'=>'hotel@example.invalid','hotel_phone'=>'123','hotel_address'=>'Original address'])); }
function commit(array $values=[]) { global $pdo; adminCommitDraft($pdo,501,input(array_merge(['draft_id'=>$_SESSION['admin_pending']['id']??'', 'pin'=>'482957'],$values))); }
adminSecurityState($pdo,501); adminSecurityState($pdo,502); adminSecurityState($pdo,503);
rejects(fn()=>draft(),'Settings blocked before enrollment');
rejects(fn()=>adminSetPin($pdo,501,input(['new_pin'=>'654321','confirm_pin'=>'654321','current_password'=>$password]),'enroll'),'Weak PIN rejected');
rejects(fn()=>adminSetPin($pdo,501,['csrf'=>'bad','new_pin'=>'482957','confirm_pin'=>'482957','current_password'=>$password],'enroll'),'CSRF rejected');
$recovery=adminSetPin($pdo,501,input(['new_pin'=>'482957','confirm_pin'=>'482957','current_password'=>$password]),'enroll');
$state=adminSecurityState($pdo,501);
check($state['pin_hash']!=='482957' && password_verify('482957',$state['pin_hash']),'PIN stored as password hash');
rejects(fn()=>adminSetPin($pdo,501,input(['new_pin'=>'749285','confirm_pin'=>'749285','current_password'=>$password]),'enroll'),'Enrollment cannot overwrite PIN');
draft(); $draftId=$_SESSION['admin_pending']['id'];
check(adminSettings($pdo)['hotel_name']==='Original hotel','Review makes no live changes');
rejects(fn()=>commit(['pin'=>'000001']),'Wrong PIN rejected');
check(adminSettings($pdo)['hotel_name']==='Original hotel','Wrong PIN saves nothing');
commit(['hotel_name'=>'Tampered request']);
check(adminSettings($pdo)['hotel_name']==='Changed hotel','Only server-reviewed values are saved');
rejects(fn()=>adminCommitDraft($pdo,501,input(['draft_id'=>$draftId,'pin'=>'482957'])),'Review cannot be replayed');
draft('Expired'); $_SESSION['admin_pending']['expires']=time()-1;
rejects(fn()=>commit(),'Expired draft rejected');
draft('Cross-account');
rejects(fn()=>adminCommitDraft($pdo,502,input(['draft_id'=>$_SESSION['admin_pending']['id'],'pin'=>'482957'])),'Cross-account draft rejected');
for($i=0;$i<5;$i++) rejects(fn()=>commit(['pin'=>'000001']),'Failed attempt '.($i+1).' rejected');
check(adminSecurityState($pdo,501)['locked_until']!==null,'Five failures persist an account lock');
draft('New draft during lock'); rejects(fn()=>commit(),'New review cannot reset lock');
$pdo->exec("UPDATE reserva_admin_security SET locked_until=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 1 SECOND) WHERE user_id=501");
commit();
check(adminSecurityState($pdo,501)['failed_attempts']==0,'Successful verification resets failures');
draft('Conflict'); $pdo->exec("UPDATE reserva_settings SET setting_value='Concurrent change' WHERE setting_key='hotel_name'");
rejects(fn()=>commit(),'Stale settings conflict rejected');
check(adminSettings($pdo)['hotel_name']==='Concurrent change','Conflict does not overwrite new values');
adminCreateDraft($pdo,501,u(),adminSettings($pdo),input(['section'=>'personal','name'=>'QA Renamed','email'=>'qa@example.invalid','phone'=>'123','theme_pref'=>'light','email_alerts'=>'1','new_password'=>'NewPasswordOnly!948','confirm_password'=>'NewPasswordOnly!948']));
rejects(fn()=>commit(),'Password change requires current password');
commit(['current_password'=>$password]); $password='NewPasswordOnly!948';
check(password_verify($password,u()['password']),'Verified password change works');
rejects(fn()=>adminCreateDraft($pdo,501,u(),adminSettings($pdo),input(['section'=>'password'])),'Dedicated password form requires a new password');
$accountBefore=u();
adminCreateDraft($pdo,501,u(),adminSettings($pdo),input(['section'=>'password','new_password'=>'SecuritySectionOnly!731','confirm_password'=>'SecuritySectionOnly!731','name'=>'Ignored account edit']));
check(array_keys($_SESSION['admin_pending']['changes'])===['password'],'Password section reviews only the password');
rejects(fn()=>commit(['current_password'=>'incorrect']),'Dedicated password change rejects incorrect current password');
check(u()['password']===$accountBefore['password'],'Failed password verification saves nothing');
commit(['current_password'=>$password]); $password='SecuritySectionOnly!731';
check(password_verify($password,u()['password']),'Dedicated security password change works');
check(u()['name']===$accountBefore['name'] && u()['theme_pref']===$accountBefore['theme_pref'],'Password change preserves account preferences');
adminCreateDraft($pdo,501,u(),adminSettings($pdo),input(['section'=>'personal','name'=>'QA Renamed','email'=>'new@example.invalid','phone'=>'123','theme_pref'=>'light','email_alerts'=>'1']));
rejects(fn()=>commit(['current_password'=>$password]),'Email change requires new-address verification');
$_SESSION['admin_pending']['email_code_hash']=password_hash('948275',PASSWORD_DEFAULT); $_SESSION['admin_pending']['email_code_expires']=time()+300;
commit(['current_password'=>$password,'email_code'=>'948275']);
check(u()['email']==='new@example.invalid','Verified email update works');
rejects(fn()=>adminSetPin($pdo,501,input(['new_pin'=>'749285','confirm_pin'=>'749285','current_password'=>$password,'recovery_code'=>'WRONG']),'recover_pin'),'Wrong recovery code rejected');
$newRecovery=adminSetPin($pdo,501,input(['new_pin'=>'749285','confirm_pin'=>'749285','current_password'=>$password,'recovery_code'=>$recovery]),'recover_pin');
check($newRecovery!==$recovery,'Recovery rotates code');
rejects(fn()=>adminSetPin($pdo,501,input(['new_pin'=>'826491','confirm_pin'=>'826491','current_password'=>$password,'recovery_code'=>$recovery]),'recover_pin'),'Recovery code is single-use');
rejects(fn()=>adminSetPin($pdo,503,input(['new_pin'=>'482957','confirm_pin'=>'482957','current_password'=>'QA-password-only!192']),'enroll'),'Guest cannot enroll as admin');
$audit=implode('', $pdo->query('SELECT changes_json FROM reserva_admin_audit')->fetchAll(PDO::FETCH_COLUMN));
check(!str_contains($audit,'482957')&&!str_contains($audit,'$2y$')&&!str_contains($audit,$password),'Audit contains no PIN, password, or credential hash');
session_destroy();
echo json_encode(['passed'=>count($checks),'checks'=>$checks],JSON_PRETTY_PRINT).PHP_EOL;
