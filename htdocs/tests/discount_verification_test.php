<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/../includes/discount_verification.php';
require __DIR__ . '/../includes/paymongo_checkout.php';
ini_set('session.save_path', sys_get_temp_dir());
session_start();
$pdo = new PDO(getenv('RESERVA_TEST_DSN') ?: 'mysql:host=localhost;dbname=reserva_db;charset=utf8mb4',
    getenv('RESERVA_TEST_USER') ?: 'root', getenv('RESERVA_TEST_PASSWORD') ?: '',
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
// Temporary tables are connection-local; no production booking or payment is modified.
foreach ([
    'reserva_users' => 'id INT PRIMARY KEY, role VARCHAR(20)',
    'reserva_rooms' => 'id INT PRIMARY KEY, status VARCHAR(20)',
    'reserva_reservations' => 'id INT PRIMARY KEY, user_id INT, room_id INT, status VARCHAR(20), payment_status VARCHAR(20), total_amount DECIMAL(10,2), discount_amount DECIMAL(10,2), checked_in_at DATETIME',
    'reserva_payments' => 'id INT AUTO_INCREMENT PRIMARY KEY, reservation_id INT, amount DECIMAL(10,2), status VARCHAR(20), payment_method VARCHAR(50), transaction_id VARCHAR(255)',
    'reserva_notifications' => 'id INT AUTO_INCREMENT PRIMARY KEY, user_id INT, target_role VARCHAR(20), reservation_id INT, message TEXT, type VARCHAR(30)',
    'reserva_discount_verifications' => "reservation_id INT PRIMARY KEY, discount_type VARCHAR(10), guest_name VARCHAR(150), status VARCHAR(20) DEFAULT 'pending', quoted_total DECIMAL(10,2), regular_total DECIMAL(10,2), discount_amount DECIMAL(10,2), room_subtotal DECIMAL(10,2), addon_subtotal DECIMAL(10,2), tax_rate DECIMAL(6,3), reviewed_by INT, reviewed_at DATETIME, reason VARCHAR(500), counter_payment_id INT, collected_by INT, collected_at DATETIME"
] as $table => $definition) $pdo->exec("CREATE TEMPORARY TABLE $table ($definition) ENGINE=InnoDB");
$pdo->exec("INSERT INTO reserva_users VALUES (1,'admin'),(2,'user'); INSERT INTO reserva_rooms VALUES (1,'available')");
$checks = 0;
function check(bool $test, string $message): void { global $checks; if (!$test) throw new RuntimeException('FAIL: ' . $message); $checks++; echo "PASS: $message\n"; }
function rejects(callable $run, string $message): void { $failed=false; try {$run();} catch (RuntimeException $e) {$failed=true;} check($failed, $message); }
function input(array $extra=[]): array { return array_merge(['csrf'=>discountCsrf(),'reason'=>'Proof reviewed with the guest.','review_confirmed'=>'1'], $extra); }
function booking(int $id, string $type='senior', float $paid=2688, string $status='confirmed'): void {
    global $pdo;
    $discount = $type === 'child' ? 300 : 600;
    $quote = discountQuote(3000, 0, $discount, 12);
    $pdo->beginTransaction();
    $pdo->prepare('INSERT INTO reserva_reservations VALUES (?,2,1,?,?,?, ?,NULL)')->execute([$id,$status,$paid > 0 ? 'partial' : 'pending',$quote['quoted_total'],$discount]);
    discountCreateClaim($pdo,$id,$type,'Staying Guest',3000,0,$discount,12);
    if ($paid > 0) $pdo->prepare("INSERT INTO reserva_payments (reservation_id,amount,status,payment_method) VALUES (?,?,'paid','QA')")->execute([$id,$paid]);
    $pdo->commit();
}
function act(int $id, string $action, array $extra=[]): void { global $pdo; discountAdminAction($pdo,1,$id,$action,input($extra)); }
function reservation(int $id): array { global $pdo; return $pdo->query('SELECT * FROM reserva_reservations WHERE id=' . $id)->fetch(); }

check(discountQuote(3000,0,600,0)['difference'] === 600.0, 'No-tax example restores exactly PHP 600');
check(discountQuote(3000,0,600,12)['difference'] === 672.0, 'Current tax policy restores PHP 672, not a hardcoded PHP 600');
check(discountQuote(999.99,199.99,199.998,12)['difference'] === 224.0, 'Fractional cents rounded consistently');
rejects(fn()=>discountValidateClaim('pwd',[]),'Missing claimant rejected');
rejects(fn()=>discountValidateClaim('senior',['discount_guest_name'=>'Guest']),'Missing acknowledgement rejected');
rejects(fn()=>discountValidateClaim('child',['discount_guest_name'=>'Child','discount_acknowledged'=>'1','children'=>0]),'Child claim requires child guest');
check(discountValidateClaim('promo',[]) === '', 'Promo excluded from identity verification');
discountValidateQuote(discountQuote(3000,0,600,12), ['discount_quoted_total'=>'2688.00','discount_regular_total'=>'3360.00']);
rejects(fn()=>discountValidateQuote(discountQuote(3000,0,600,12), ['discount_quoted_total'=>'2400.00','discount_regular_total'=>'3000.00']),'Stale acknowledged quote rejected');
rejects(fn()=>discountValidateQuote(discountQuote(3000,0,600,12), []),'Missing quote cannot bypass pre-payment disclosure');
booking(1);
rejects(fn()=>act(1,'checkin'),'Pending verification blocks direct check-in');
rejects(fn()=>act(1,'verify_discount',['csrf'=>'wrong']),'Invalid CSRF rejected');
rejects(fn()=>discountAdminAction($pdo,2,1,'verify_discount',input()),'Guest cannot verify a discount');
rejects(fn()=>act(1,'reject_discount',['reason'=>'']),'Reason required for rejection');
rejects(fn()=>act(1,'verify_discount',['review_confirmed'=>'']),'Staff acknowledgement required');
act(1,'verify_discount');
check((float)reservation(1)['total_amount'] === 2688.0, 'Eligible guest retains original total');
rejects(fn()=>act(1,'reject_discount'),'Reviewed decision cannot be replayed or reversed by stale form');
act(1,'checkin');
check(reservation(1)['status'] === 'checked_in','Verified guest can check in');
booking(2,'pwd');
act(2,'reject_discount');
check((float)reservation(2)['total_amount'] === 3360.0 && (float)reservation(2)['discount_amount'] === 0.0,'Ineligible guest receives frozen regular total');
check(discountPaid($pdo,2) === 2688.0,'Review never alters or invents payments');
check(discountClaim($pdo,2)['reviewed_by'] == 1,'Reviewer recorded');
rejects(fn()=>act(2,'reject_discount'),'Repeated rejection cannot double charge');
rejects(fn()=>act(2,'checkin'),'Outstanding difference blocks check-in');
rejects(fn()=>act(2,'collect_discount_balance',['expected_amount'=>'672.00']),'Cash receipt must be acknowledged');
rejects(fn()=>act(2,'collect_discount_balance',['expected_amount'=>'600.00','cash_received'=>'1']),'Stale or tampered balance rejected');
act(2,'collect_discount_balance',['expected_amount'=>'672.00','cash_received'=>'1']);
check(discountPaid($pdo,2) === 3360.0 && reservation(2)['payment_status'] === 'paid','Cash payment settles actual balance');
rejects(fn()=>act(2,'collect_discount_balance',['expected_amount'=>'672.00','cash_received'=>'1']),'Duplicate cash submission cannot duplicate payment');
act(2,'checkin');
check(reservation(2)['status'] === 'checked_in','Settled ineligible booking can check in');
booking(3,'child',1000);
act(3,'reject_discount');
act(3,'collect_discount_balance',['expected_amount'=>'2360.00','cash_received'=>'1']);
check(discountPaid($pdo,3) === 3360.0,'Deposit booking collects unpaid balance plus eligibility difference');
booking(4,'senior',2688,'cancelled');
rejects(fn()=>act(4,'reject_discount'),'Cancelled bookings cannot be adjusted');
booking(5,'senior',0);
rejects(fn()=>act(5,'verify_discount'),'Unpaid booking cannot be verified');
booking(6);
$pdo->exec('UPDATE reserva_reservations SET total_amount=9999 WHERE id=6');
rejects(fn()=>act(6,'reject_discount'),'Conflicting billing change is not overwritten');
booking(7,'none');
act(7,'checkin');
check(reservation(7)['status'] === 'checked_in','Legacy and non-claim bookings preserve check-in behavior');
booking(8);
$pdo->exec('DELETE FROM reserva_notifications');
$pdo->exec('ALTER TABLE reserva_notifications ADD UNIQUE KEY one_message (reservation_id)');
$pdo->exec("INSERT INTO reserva_notifications (reservation_id) VALUES (8)");
rejects(fn()=>act(8,'reject_discount'),'Storage failure rolls back decision and total');
check(discountClaim($pdo,8)['status'] === 'pending' && (float)reservation(8)['total_amount'] === 2688.0,'Atomic rollback preserved original booking');
$response = ['data'=>['id'=>'cs_test','type'=>'checkout_session','attributes'=>['payments'=>[
    ['id'=>'pay_test','attributes'=>['status'=>'paid','currency'=>'PHP','amount'=>268800,'source'=>['type'=>'gcash']]]]]]];
check(paymongoPaidPayment($response,'cs_test',268800)['id'] === 'pay_test','PayMongo paid response and amount validated');
rejects(fn()=>paymongoPaidPayment($response,'cs_wrong',268800),'Wrong checkout session rejected');
rejects(fn()=>paymongoPaidPayment($response,'cs_test',336000),'Mismatched payment amount rejected');
$response['data']['attributes']['payments'][0]['attributes']['status']='pending';
rejects(fn()=>paymongoPaidPayment($response,'cs_test',268800),'Unpaid PayMongo response rejected');
$response['data']['attributes']['payments'][0]['attributes']['status']='paid';
$response['data']['attributes']['payments'][0]['attributes']['refunds']=[['id'=>'refund']];
rejects(fn()=>paymongoPaidPayment($response,'cs_test',268800),'Refunded PayMongo payment rejected');
echo "$checks checks passed. No persistent production data changed.\n";
