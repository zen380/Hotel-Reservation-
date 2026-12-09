<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
ini_set('session.save_path',sys_get_temp_dir());
session_start();
ob_start();
require_once __DIR__ . '/../includes/account_deletion.php';
$dsn = getenv('RESERVA_TEST_DSN');
if (!$dsn) throw new RuntimeException('Set RESERVA_TEST_DSN to an isolated QA database.');
$pdo = new PDO($dsn, getenv('RESERVA_TEST_USER') ?: 'root', getenv('RESERVA_TEST_PASSWORD') ?: '', [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
if (!str_contains($pdo->query('SELECT DATABASE()')->fetchColumn(), '_qa_')) throw new RuntimeException('An isolated database name containing _qa_ is required.');
foreach (['reserva_users','reserva_reservations','reserva_payments','reserva_refunds','reserva_password_resets','reserva_password_reset_requests','reserva_login_history'] as $table) {
    $schema = $pdo->query("SHOW CREATE TABLE $table")->fetch(PDO::FETCH_NUM)[1];
    $schema = preg_replace('/^\s*CONSTRAINT[^\n]+\n?/m', '', $schema);
    $schema = preg_replace('/,\s*\)/', "\n)", $schema);
    $pdo->exec(preg_replace('/^CREATE TABLE/', 'CREATE TEMPORARY TABLE', $schema));
}
$password = 'Guest-delete1!';
foreach ([1001=>'user',1002=>'admin',1003=>'user',1004=>'user'] as $id=>$role) $pdo->prepare('INSERT INTO reserva_users (id,name,email,password,role,phone,birthday,country,address,avatar,promo_emails) VALUES (?,?,?,?,?,?,?,?,?,?,1)')->execute([$id,'Delete QA','delete'.$id.'@example.invalid',password_hash($password,PASSWORD_DEFAULT),$role,'0900000000','2000-01-01','PH','QA Address','avatar_'.$id.'_test.png']);
$pdo->exec("UPDATE reserva_users SET google_id='google-1003' WHERE id=1003");
$checks=0;
function accountCheck(bool $condition,string $label): void { global $checks; if (!$condition) throw new RuntimeException('FAIL: '.$label); $checks++; echo "PASS: $label\n"; }
function accountReject(callable $action,string $label): void { $rejected=false; try{$action();}catch(InvalidArgumentException $e){$rejected=true;} accountCheck($rejected,$label); }
function accountRow(int $id): array { global $pdo; $s=$pdo->prepare('SELECT * FROM reserva_users WHERE id=?');$s->execute([$id]);return $s->fetch(); }
accountReject(fn()=>deleteGuestAccount($pdo,1001,'delete',$password),'Exact DELETE confirmation required');
accountReject(fn()=>deleteGuestAccount($pdo,1001,'DELETE','wrong'),'Wrong password rejected');
accountReject(fn()=>deleteGuestAccount($pdo,1002,'DELETE',$password),'Guest endpoint cannot delete administrators');
accountReject(fn()=>deleteGuestAccount($pdo,9999,'DELETE',$password),'Missing user rejected');
accountCheck(accountRow(1001)['name']==='Delete QA','Failed deletion preserves profile');
$pdo->exec("INSERT INTO reserva_reservations (id,user_id,room_id,check_in,check_out,total_amount,status) VALUES (2001,1001,1,'2026-10-23','2026-10-24',100,'pending')");
foreach (['pending','confirmed','checked_in'] as $status) {
    $pdo->prepare('UPDATE reserva_reservations SET status=? WHERE id=2001')->execute([$status]);
    accountReject(fn()=>deleteGuestAccount($pdo,1001,'DELETE',$password), "$status booking blocks deletion");
}
$pdo->exec("UPDATE reserva_reservations SET status='completed',needs_review=1 WHERE id=2001");
accountReject(fn()=>deleteGuestAccount($pdo,1001,'DELETE',$password),'Staff-review case blocks deletion');
$pdo->exec("UPDATE reserva_reservations SET needs_review=0 WHERE id=2001; INSERT INTO reserva_payments (id,reservation_id,amount,payment_method,status,transaction_id) VALUES (3001,2001,100,'QA','paid','DELETE-QA'); INSERT INTO reserva_refunds (id,payment_id,reservation_id,amount,reason,status) VALUES (4001,3001,2001,100,'QA','pending')");
accountReject(fn()=>deleteGuestAccount($pdo,1001,'DELETE',$password),'Unresolved refund blocks deletion');
$pdo->exec("UPDATE reserva_refunds SET status='processed' WHERE id=4001; INSERT INTO reserva_password_resets (user_id,token_hash,expires_at) VALUES (1001,REPEAT('a',64),DATE_ADD(NOW(),INTERVAL 1 HOUR)); INSERT INTO reserva_password_reset_requests(email,ip_address) VALUES ('delete1001@example.invalid','127.0.0.1'); INSERT INTO reserva_login_history(user_id,ip_address,device,status) VALUES (1001,'127.0.0.1','QA','successful')");
$avatar=deleteGuestAccount($pdo,1001,'DELETE',$password);
$row=accountRow(1001);
accountCheck(accountIsDeleted($row) && $row['name']==='Deleted Guest','Deleted profile is anonymous');
accountCheck($row['phone']==='' && !$row['birthday'] && $row['country']==='' && $row['address']==='' && !$row['avatar'] && !$row['google_id'],'Personal profile fields removed');
accountCheck(!$row['promo_emails'] && !$row['booking_reminders'] && !$row['email_receipts'] && !$row['loyalty_points'],'Preferences and points removed');
accountCheck(!password_verify($password,$row['password']) && (int)$row['session_version']===1,'Password revoked and session version incremented');
accountCheck($avatar==='avatar_1001_test.png','Avatar cleanup receives original local file');
accountCheck((int)$pdo->query('SELECT COUNT(*) FROM reserva_password_resets WHERE user_id=1001')->fetchColumn()===0,'Outstanding reset links removed');
accountCheck((int)$pdo->query("SELECT COUNT(*) FROM reserva_password_reset_requests WHERE email='delete1001@example.invalid'")->fetchColumn()===0,'Reset request email removed');
accountCheck((int)$pdo->query('SELECT COUNT(*) FROM reserva_login_history WHERE user_id=1001')->fetchColumn()===0,'Login history removed');
accountCheck((float)$pdo->query('SELECT total_amount FROM reserva_reservations WHERE id=2001')->fetchColumn()===100.0 && (float)$pdo->query('SELECT amount FROM reserva_payments WHERE id=3001')->fetchColumn()===100.0,'Past reservation and payment amounts preserved');
accountCheck($pdo->query('SELECT status FROM reserva_refunds WHERE id=4001')->fetchColumn()==='processed','Processed refund history preserved');
accountReject(fn()=>deleteGuestAccount($pdo,1001,'DELETE',$password),'Repeated deletion cannot restore or alter account');
$pdo->beginTransaction();accountReject(fn()=>accountLockActiveUser($pdo,1001),'Deleted user cannot begin a new booking or profile save');$pdo->rollBack();
$google=accountRow(1003);
$challenge=['user_id'=>1003,'expires'=>time()+600];
$proof=accountGoogleProof($challenge,$google,'google-1003',1003,time());
accountCheck($proof['user_id']===1003,'Matching Google identity produces a short-lived proof');
accountReject(fn()=>accountGoogleProof($challenge,$google,'other-google',1003,time()),'Different Google identity rejected');
accountReject(fn()=>accountGoogleProof($challenge,$google,'google-1003',1004,time()),'Google verification cannot switch the signed-in guest');
accountReject(fn()=>accountGoogleProof(['user_id'=>1003,'expires'=>time()-1],$google,'google-1003',1003,time()),'Expired Google challenge rejected');
accountReject(fn()=>deleteGuestAccount($pdo,1003,'DELETE','',['user_id'=>1003,'verified_at'=>time()-301]),'Expired Google proof rejected');
accountReject(fn()=>deleteGuestAccount($pdo,1003,'DELETE','',['user_id'=>1004,'verified_at'=>time()]),'Another guest proof rejected');
accountReject(fn()=>deleteGuestAccount($pdo,1003,'DELETE','',['user_id'=>1003,'verified_at'=>time()+60]),'Future-dated Google proof rejected');
deleteGuestAccount($pdo,1003,'DELETE','',$proof);
accountCheck(accountIsDeleted(accountRow(1003)) && !accountRow(1003)['google_id'],'Verified Google account can delete without a local password');
accountCheck(!accountIsDeleted(accountRow(1004)),'Other guest remains unchanged');
$pdo->beginTransaction();
accountCheck((int)accountLockActiveUser($pdo,1004)['id']===1004,'Active guest can still acquire the booking/profile lock');
$pdo->rollBack();
// A stale session without a remembered version must also be logged out.
$_SESSION=['user_id'=>1001,'name'=>'Old guest','role'=>'user'];
require __DIR__.'/../includes/auth.php';
accountCheck(empty($_SESSION['user_id']),'Deleted guest stale session invalidated even without version data');
$_SESSION=['user_id'=>1004,'name'=>'Delete QA','role'=>'user'];enforceSessionVersion($pdo);
accountCheck((int)$_SESSION['user_id']===1004,'Existing active guest session still works');
echo "$checks account deletion checks passed.\n";
