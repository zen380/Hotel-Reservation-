<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
ini_set('session.save_path', sys_get_temp_dir());
session_start();
require __DIR__ . '/../config/db.php';
require __DIR__ . '/../includes/auth.php';
require __DIR__ . '/../includes/password_reset.php';
// Connection-local temporary tables shadow production tables, with no persisted test users or tokens.
foreach (['reserva_users','reserva_password_resets','reserva_password_reset_requests'] as $table) {
    $schema = $pdo->query("SHOW CREATE TABLE $table")->fetch(PDO::FETCH_NUM)[1];
    $schema = preg_replace('/,\s*CONSTRAINT [^\n]*FOREIGN KEY[^\n]*/', '', $schema); // temporary tables cannot have foreign keys
    $pdo->exec(preg_replace('/^CREATE TABLE/', 'CREATE TEMPORARY TABLE', $schema));
}
$pdo->prepare("INSERT INTO reserva_users (id,name,email,password,role) VALUES (601,'QA Guest','qa.guest@example.invalid',?,'user'),(602,'Other','other@example.invalid',?,'user')")
    ->execute([password_hash('Old-pass1!', PASSWORD_DEFAULT), password_hash('Other-pass1!', PASSWORD_DEFAULT)]);

$checks = [];
function check($condition, $label) { global $checks; if (!$condition) throw new RuntimeException('FAIL: '.$label); $checks[] = $label; }
function rejects(callable $call, string $class, string $label) { $caught = false; try { $call(); } catch (Throwable $e) { $caught = $e instanceof $class; } check($caught, $label); }
$outbox = [];
$send = function ($to, $name, $subject, $body) use (&$outbox) { $outbox[] = compact('to','subject','body'); return true; };
function lastToken(array $outbox): string { preg_match('/token=([a-f0-9]{64})/', end($outbox)['body'], $m); return $m[1] ?? ''; }
function resets(int $userId): array { global $pdo; $s = $pdo->prepare('SELECT * FROM reserva_password_resets WHERE user_id=?'); $s->execute([$userId]); return $s->fetchAll(); }
function clearRequests() { global $pdo; $pdo->exec('DELETE FROM reserva_password_reset_requests'); }

check(prRequestReset($pdo, 'nobody@example.invalid', '10.0.0.1', $send) && !$outbox, 'Unknown email: generic success, no email');
check(prRequestReset($pdo, '  QA.Guest@Example.invalid ', '10.0.0.1', $send) && count($outbox) === 1, 'Known email (any case) gets a link');
$first = lastToken($outbox);
$rows = resets(601);
check(strlen($first) === 64 && count($rows) === 1, 'One 64-hex token issued');
check($rows[0]['token_hash'] === hash('sha256', $first) && strpos(json_encode($rows), $first) === false, 'Only the token hash is stored');
$minutes = (int)$pdo->query("SELECT TIMESTAMPDIFF(MINUTE, NOW(), expires_at) FROM reserva_password_resets WHERE user_id=601")->fetchColumn();
check($minutes >= 29 && $minutes <= 30, 'Token expires in 30 minutes');

prRequestReset($pdo, 'qa.guest@example.invalid', '10.0.0.1', $send);
$second = lastToken($outbox);
check(count(resets(601)) === 1 && prFindReset($pdo, $first) === null && prFindReset($pdo, $second) !== null, 'New request replaces older token');

clearRequests();
for ($i = 0; $i < PR_MAX_PER_EMAIL; $i++) prRequestReset($pdo, 'nobody@example.invalid', '10.0.0.2', $send);
check(!prRequestReset($pdo, 'nobody@example.invalid', '10.0.0.3', $send), 'Sixth request per email per hour is limited (unregistered too)');
check(prRequestReset($pdo, 'other@example.invalid', '10.0.0.3', $send), 'Limit is per email');
clearRequests();
for ($i = 0; $i < PR_MAX_PER_IP; $i++) prRequestReset($pdo, "spray$i@example.invalid", '10.0.0.9', $send);
check(!prRequestReset($pdo, 'qa.guest@example.invalid', '10.0.0.9', $send), 'Per-IP limit applies');
$pdo->exec("UPDATE reserva_password_reset_requests SET created_at = NOW() - INTERVAL 61 MINUTE");
check(prRequestReset($pdo, 'nobody@example.invalid', '10.0.0.9', $send), 'Limit resets after an hour');

prRequestReset($pdo, 'qa.guest@example.invalid', '10.0.0.4', $send);
$token = lastToken($outbox);
foreach (['', 'abc', strtoupper($token), $token . '0', "' OR 1=1 -- "] as $bad) check(prFindReset($pdo, $bad) === null, 'Malformed token rejected: ' . substr($bad, 0, 12));
rejects(fn() => prResetPassword($pdo, $token, 'short1!', 'short1!'), InvalidArgumentException::class, 'Under 8 characters rejected');
rejects(fn() => prResetPassword($pdo, $token, 'alllowercase', 'alllowercase'), InvalidArgumentException::class, 'Weak password rejected');
rejects(fn() => prResetPassword($pdo, $token, 'New-pass1!', 'New-pass2!'), InvalidArgumentException::class, 'Mismatch rejected');
check(prFindReset($pdo, $token) !== null, 'Failed validation does not consume the token');

$_SESSION = ['user_id' => '601'];
enforceSessionVersion($pdo);
$user = prResetPassword($pdo, $token, 'New-pass1!', 'New-pass1!');
$row = $pdo->query('SELECT * FROM reserva_users WHERE id=601')->fetch();
check(password_verify('New-pass1!', $row['password']) && !password_verify('Old-pass1!', $row['password']), 'Password updated with password_hash');
check((int)$row['session_version'] === 1, 'Session version bumped');
check(resets(601)[0]['used'] == 1, 'Token marked used');
rejects(fn() => prResetPassword($pdo, $token, 'Another-1!', 'Another-1!'), RuntimeException::class, 'Used token cannot be replayed');
enforceSessionVersion($pdo);
check(empty($_SESSION['user_id']), 'Session from before the reset is logged out');
$_SESSION = ['user_id' => '601'];
enforceSessionVersion($pdo); enforceSessionVersion($pdo);
check(($_SESSION['user_id'] ?? null) === '601', 'Login after the reset stays logged in');

$outbox = [];
prSendChangedNotice($user, $send);
check($outbox[0]['to'] === 'qa.guest@example.invalid' && strpos($outbox[0]['subject'], 'password was changed') !== false, 'Confirmation email sent');

prRequestReset($pdo, 'other@example.invalid', '10.0.0.5', $send);
$expired = lastToken($outbox);
$pdo->exec("UPDATE reserva_password_resets SET expires_at = NOW() - INTERVAL 1 SECOND WHERE user_id=602");
rejects(fn() => prResetPassword($pdo, $expired, 'New-pass1!', 'New-pass1!'), RuntimeException::class, 'Expired token rejected');

$_SESSION['reset_csrf'] = 'expected';
check(!prCsrfValid(['csrf' => 'wrong']) && !prCsrfValid([]) && prCsrfValid(['csrf' => 'expected']), 'CSRF token checked');

echo implode("\n", array_map(fn($c) => "PASS $c", $checks)), "\n", count($checks), " checks passed.\n";
