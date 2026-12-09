<?php
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require_once __DIR__.'/../includes/amenities.php';
require_once __DIR__.'/../includes/room_presentation.php';
$dsn=getenv('RESERVA_TEST_DSN');if(!$dsn)throw new RuntimeException('Set RESERVA_TEST_DSN to an isolated _qa_ database.');
$pdo=new PDO($dsn,getenv('RESERVA_TEST_USER')?:'root',getenv('RESERVA_TEST_PASSWORD')?:'',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
if(!str_contains((string)$pdo->query('SELECT DATABASE()')->fetchColumn(),'_qa_'))throw new RuntimeException('Only isolated _qa_ databases are allowed.');
date_default_timezone_set('Asia/Manila');define('TAX_RATE',12);
foreach([
 'reserva_rooms'=>'id INT PRIMARY KEY',
 'reserva_reservations'=>"id INT PRIMARY KEY,user_id INT,room_id INT,status VARCHAR(25),needs_review INT DEFAULT 0,booking_type VARCHAR(25) DEFAULT 'online',stay_type VARCHAR(25) DEFAULT 'overnight',check_in DATE,check_out DATE,starts_at DATETIME,ends_at DATETIME,total_amount DECIMAL(12,2) DEFAULT 1000,payment_status VARCHAR(25) DEFAULT 'paid'",
 'reserva_addons'=>"id INT PRIMARY KEY,name VARCHAR(150),category VARCHAR(80),price DECIMAL(12,2),price_unit VARCHAR(50),description TEXT,is_available INT,stock_quantity INT",
 'reserva_payments'=>"id INT AUTO_INCREMENT PRIMARY KEY,reservation_id INT,amount DECIMAL(12,2),payment_method VARCHAR(60),status VARCHAR(25),transaction_id VARCHAR(100),invoice_id VARCHAR(100),paymongo_ref VARCHAR(150),payment_date DATETIME",
 'reserva_notifications'=>'id INT AUTO_INCREMENT PRIMARY KEY,user_id INT NULL,target_role VARCHAR(25),reservation_id INT,message TEXT,type VARCHAR(50)'
] as $table=>$cols)$pdo->exec("CREATE TEMPORARY TABLE $table ($cols) ENGINE=InnoDB");
$sql=file_get_contents(__DIR__.'/../migrations/20261106_paid_amenities.sql');$sql=str_replace('CREATE TABLE IF NOT EXISTS','CREATE TEMPORARY TABLE IF NOT EXISTS',$sql);$pdo->exec($sql);$pdo->exec($sql);
$pdo->exec('INSERT INTO reserva_rooms VALUES(1),(2)');
$tomorrow=stayNow()->modify('+1 day')->format('Y-m-d');$today=stayNow()->format('Y-m-d');
$s=$pdo->prepare("INSERT INTO reserva_reservations(id,user_id,room_id,status,check_in,check_out,starts_at,ends_at,booking_type,stay_type) VALUES(?,?,?,'checked_in',?,?,?,?,'online','overnight')");
foreach([[1,1,1],[2,2,2],[3,1,1],[4,1,1]] as $ids)$s->execute([...$ids,$today,$tomorrow,$today.' 09:00:00',$tomorrow.' 12:00:00']);
$pdo->exec("UPDATE reserva_reservations SET status='confirmed' WHERE id=3;UPDATE reserva_reservations SET booking_type='walkin',stay_type='short' WHERE id=4;");
$pdo->exec("INSERT INTO reserva_addons VALUES (1,'Extra blanket','Bedding',100,'per item','Blanket',1,5),(2,'Extra breakfast','Breakfast',80,'per day','Additional breakfast',1,-1),(3,'Out of stock','Bedding',30,'per item','',1,0),(4,'Disabled','Bedding',30,'per item','',0,10),(5,'Unpriced','Bedding',0,'per item','',1,10),(6,'Rounding','Other',1.11,'per item','',1,10)");
$pdo->exec("INSERT INTO reserva_payments(reservation_id,amount,status,transaction_id) VALUES(1,1000,'paid','ORIGINAL')");
$checks=0;function ok($v,$s){global $checks;if(!$v)throw new RuntimeException('FAIL: '.$s);$checks++;echo 'PASS: '.$s."\n";}
function bad(callable $f,string $s){$rejected=false;try{$f();}catch(InvalidArgumentException $e){$rejected=true;}ok($rejected,$s);}
function row(PDO $p,int $id):array{return $p->query('SELECT * FROM reserva_reservations WHERE id='.$id)->fetch();}
function request(PDO $p,int $id):array{return $p->query('SELECT * FROM reserva_amenity_requests WHERE id='.$id)->fetch();}
function stock(PDO $p):int{return(int)$p->query('SELECT stock_quantity FROM reserva_addons WHERE id=1')->fetchColumn();}
function make(PDO $p,int $rid=1,int $aid=1,int $qty=1,?string $token=null):int{$a=$p->query('SELECT * FROM reserva_addons WHERE id='.$aid)->fetch();$r=row($p,$rid);$q=amenityQuote($a,$r,$qty);return amenityRequest($p,(int)$r['user_id'],$rid,$aid,$qty,'QA request',$token??bin2hex(random_bytes(24)),(int)round($q['total_amount']*100));}
ok(amenityReady($pdo),'Migration is repeatable');ok(count(amenityCatalog($pdo))===3,'Only available priced in-stock extras offered');
$a=$pdo->query('SELECT * FROM reserva_addons WHERE id=1')->fetch();$r=row($pdo,1);
ok(amenityQuote($a,$r,2)['total_amount']===224.0,'Online tax applies to extras');
ok(amenityQuote($a,row($pdo,4),2)['total_amount']===200.0,'Walk-in retains existing no-tax policy');
ok(amenityPeriods(['price_unit'=>'per item'],$r)===1,'Per-item extra charged once');
ok(amenityPeriods(['price_unit'=>'per day'],$r)===1,'Early arrival is not accidentally charged a second breakfast day');
$multi=$r;$multi['ends_at']=stayNow()->modify('+3 days')->format('Y-m-d').' 12:00:00';ok(amenityPeriods(['price_unit'=>'per night'],$multi)===3,'Recurring extras use remaining scheduled nights');
$short=row($pdo,4);ok(amenityPeriods(['price_unit'=>'per day'],$short)===1,'Midnight-crossing short stay charges recurring extra once');
ok(amenityPeriods(['price_unit'=>'per item'],['nights'=>3],true)===1,'Walk-in per-item multiplier once');ok(amenityPeriods(['price_unit'=>'per night'],['nights'=>3],true)===3,'Walk-in recurring multiplier follows nights');
foreach([0,11,'1.5','abc']as$q)bad(fn()=>amenityQuote($a,$r,$q),'Invalid quantity '.json_encode($q).' rejected');
bad(fn()=>amenityQuote($a,$r,6),'Stock limit checked');
bad(fn()=>amenityRequest($pdo,2,1,1,1,'',str_repeat('x',24),11200),'Other guest cannot request extras');
bad(fn()=>make($pdo,3),'Upcoming booking cannot request extras');
bad(fn()=>amenityRequest($pdo,1,1,1,1,'',str_repeat('y',24),100),'Tampered or stale price rejected');
$token=bin2hex(random_bytes(24));$id=make($pdo,1,1,2,$token);
ok(row($pdo,1)['total_amount']==='1000.00' && stock($pdo)===5,'Request alone creates no charge or stock deduction');
ok(amenityBilledRows($pdo,1)===[],'Unaccepted requests excluded from receipt');
ok(make($pdo,1,1,2,$token)===$id,'Request retry returns same request');
$pdo->exec('UPDATE reserva_addons SET price=150 WHERE id=1');
amenityTransition($pdo,$id,'accept',10);ok(row($pdo,1)['total_amount']==='1224.00' && stock($pdo)===3,'Acceptance uses reviewed price snapshot and deducts stock');
ok(row($pdo,1)['payment_status']==='partial' && amenityPaid($pdo,1)===1000.0,'Existing paid records untouched; additional balance is partial');
amenityTransition($pdo,$id,'accept',10);ok(row($pdo,1)['total_amount']==='1224.00' && stock($pdo)===3,'Acceptance retry never double-charges');
bad(fn()=>amenityTransition($pdo,$id,'cancel',1,1),'Guest cannot cancel accepted charge');
ok(count(amenityBilledRows($pdo,1))===1 && amenityBilledRows($pdo,1)[0]['subtotal']==='200.00','Billed snapshot on receipt');
bad(fn()=>amenityAssertCheckout($pdo,row($pdo,1)),'Undelivered charge blocks checkout');
amenityTransition($pdo,$id,'deliver',10);amenityTransition($pdo,$id,'deliver',10);ok(request($pdo,$id)['status']==='delivered','Delivery retry is idempotent');
bad(fn()=>amenityAssertCheckout($pdo,row($pdo,1)),'Unpaid balance blocks checkout after delivery');
bad(fn()=>amenityRecordPayment($pdo,1,10,'225','cash','',str_repeat('a',48)),'Overpayment rejected');
bad(fn()=>amenityRecordPayment($pdo,1,10,'224','card','',str_repeat('b',48)),'Non-cash payment requires a reference');
amenityRecordPayment($pdo,1,10,'224','cash','',str_repeat('c',48));amenityRecordPayment($pdo,1,10,'224','cash','',str_repeat('c',48));
ok(amenityPaid($pdo,1)===1224.0 && (int)$pdo->query('SELECT COUNT(*) FROM reserva_payments')->fetchColumn()===2,'Additional payment retry records once');
ok(row($pdo,1)['status']==='checked_in' && row($pdo,1)['payment_status']==='paid','Payment preserves checked-in status');
amenityAssertCheckout($pdo,row($pdo,1));ok(true,'Delivered and settled extras allow checkout');
$cancel=make($pdo);amenityTransition($pdo,$cancel,'cancel',1,1);amenityTransition($pdo,$cancel,'cancel',1,1);ok(request($pdo,$cancel)['status']==='cancelled'&&stock($pdo)===3,'Guest cancellation before approval has no charge');
$rev=make($pdo);amenityTransition($pdo,$rev,'accept',10);amenityTransition($pdo,$rev,'cancel',10);ok(row($pdo,1)['total_amount']==='1224.00'&&stock($pdo)===3,'Unpaid undelivered charge can be reversed with stock restored');
$paid=make($pdo);amenityTransition($pdo,$paid,'accept',10);amenityRecordPayment($pdo,1,10,'168','cash','',str_repeat('d',48));bad(fn()=>amenityTransition($pdo,$paid,'cancel',10),'Paid cancellation requires existing refund review');amenityTransition($pdo,$paid,'deliver',10);
$last=make($pdo,2);$pdo->exec('UPDATE reserva_addons SET stock_quantity=0 WHERE id=1');$amount=row($pdo,2)['total_amount'];bad(fn()=>amenityTransition($pdo,$last,'accept',10),'Stock exhausted after requesting is rechecked');ok(row($pdo,2)['total_amount']===$amount && request($pdo,$last)['status']==='requested','Failed acceptance rolls back financial changes');
$pdo->exec("UPDATE reserva_addons SET stock_quantity=5 WHERE id=1;UPDATE reserva_reservations SET status='completed' WHERE id=2");bad(fn()=>amenityTransition($pdo,$last,'accept',10),'Checkout after request prevents approval');
$round=amenityQuote($pdo->query('SELECT * FROM reserva_addons WHERE id=6')->fetch(),$r,3);ok($round['subtotal']===3.33 && $round['tax_amount']===0.4 && $round['total_amount']===3.73,'Tax rounded once on entire line, including quantities');
$features=reservaRoomPresentation(['capacity'=>2,'amenities'=>'WiFi,Breakfast Included'])['amenities'];ok(count(array_filter($features,fn($f)=>$f['icon']==='breakfast'))===1,'Breakfast benefit appears once for room');
ok(str_contains(amenityBreakfast(),'2'),'Breakfast policy specifies two people');
ok((float)$pdo->query("SELECT amount FROM reserva_payments WHERE transaction_id='ORIGINAL'")->fetchColumn()===1000.0,'Original payment amount remains unchanged throughout');
// Viewing an already-settled checkout after extra charges must not reprice/reconfirm it.
$pdo->exec("UPDATE reserva_payments SET paymongo_ref='cs_qa_original' WHERE transaction_id='ORIGINAL'");
$res=row($pdo,1);$res['paymongo_session_id']='cs_qa_original';$resId=1;
function paymongoRetrievePaidCheckout(string $checkout,int $amount):array{throw new RuntimeException('Unexpected gateway call on an already-recorded checkout');}
include __DIR__.'/../includes/stay_payment_return.php';
ok($paymentReturnError==='' && row($pdo,1)['status']==='checked_in','Paid checkout receipt does not reverify the larger amenity-adjusted total');
ok((int)$pdo->query("SELECT COUNT(*) FROM reserva_payments WHERE transaction_id='ORIGINAL'")->fetchColumn()===1,'Receipt revisit never duplicates the original payment');
echo "$checks checks passed.\n";
