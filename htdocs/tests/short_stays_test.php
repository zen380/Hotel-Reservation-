<?php
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require_once __DIR__.'/../includes/stays.php';
require_once __DIR__.'/../includes/stay_packages_admin.php';
$dsn=getenv('RESERVA_TEST_DSN');
if(!$dsn) throw new RuntimeException('Set RESERVA_TEST_DSN to an isolated QA database.');
$pdo=new PDO($dsn,getenv('RESERVA_TEST_USER')?:'root',getenv('RESERVA_TEST_PASSWORD')?:'',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
if(!str_contains((string)$pdo->query('SELECT DATABASE()')->fetchColumn(),'_qa_')) throw new RuntimeException('This test requires a database name containing _qa_.');
date_default_timezone_set('Asia/Manila');
define('CHECKIN_TIME','14:00');define('CHECKOUT_TIME','12:00');define('INV_PREFIX','QA-');
// Connection-local fixtures shadow persistent tables; production records cannot be touched.
foreach([
 'reserva_settings'=>'setting_key VARCHAR(100) PRIMARY KEY,setting_value TEXT',
 'reserva_rooms'=>"id INT PRIMARY KEY,room_type VARCHAR(100),price_per_night DECIMAL(10,2),status VARCHAR(20),housekeeping_status VARCHAR(20)",
 'reserva_stay_packages'=>'id INT AUTO_INCREMENT PRIMARY KEY,name VARCHAR(100),duration_hours INT,is_active INT',
 'reserva_stay_package_rates'=>'package_id INT,room_type VARCHAR(100),price DECIMAL(10,2),PRIMARY KEY(package_id,room_type)',
 'reserva_addons'=>'id INT PRIMARY KEY,name VARCHAR(100),price DECIMAL(10,2),price_unit VARCHAR(30),is_available INT,stock_quantity INT',
 'reserva_reservations'=>"id INT AUTO_INCREMENT PRIMARY KEY,user_id INT DEFAULT 1,room_id INT,check_in DATE,check_out DATE,total_amount DECIMAL(10,2) DEFAULT 600,status VARCHAR(20),payment_status VARCHAR(20) DEFAULT 'pending',is_advance_booking INT DEFAULT 0,downpayment_amount DECIMAL(10,2) DEFAULT 0,downpayment_status VARCHAR(30),promo_code VARCHAR(50),stay_type VARCHAR(20) DEFAULT 'overnight',starts_at DATETIME,ends_at DATETIME,package_id INT,package_name VARCHAR(100),duration_hours INT,room_rate_snapshot DECIMAL(10,2),room_subtotal_snapshot DECIMAL(10,2),cleaning_minutes INT DEFAULT 30,hold_expires_at DATETIME,needs_review INT DEFAULT 0,checked_out_at DATETIME",
 'reserva_payments'=>"id INT AUTO_INCREMENT PRIMARY KEY,reservation_id INT,amount DECIMAL(10,2),payment_method VARCHAR(100),status VARCHAR(20),transaction_id VARCHAR(100),invoice_id VARCHAR(100),paymongo_ref VARCHAR(100)",
 'reserva_stay_payment_events'=>'payment_id VARCHAR(100) PRIMARY KEY,reservation_id INT',
 'reserva_promotions'=>'code VARCHAR(100),used_count INT DEFAULT 0',
 'reserva_notifications'=>'id INT AUTO_INCREMENT PRIMARY KEY,target_role VARCHAR(20),reservation_id INT,message TEXT,type VARCHAR(50)'
] as $table=>$columns)$pdo->exec("CREATE TEMPORARY TABLE $table ($columns) ENGINE=InnoDB");
$pdo->exec("INSERT INTO reserva_rooms VALUES(1,'Standard',1500,'available','clean');INSERT INTO reserva_settings VALUES('cleaning_minutes','30');INSERT INTO reserva_stay_packages VALUES(1,'Rest 3 hours',3,1),(2,'Inactive',6,0);INSERT INTO reserva_stay_package_rates VALUES(1,'Standard',600),(2,'Standard',900)");
$checks=0;
function check(bool $v,string $label):void{global $checks;if(!$v)throw new RuntimeException('FAIL: '.$label);$checks++;echo 'PASS: '.$label."\n";}
function rejects(callable $f,string $label):void{$rejected=false;try{$f();}catch(RuntimeException $e){$rejected=true;}check($rejected,$label);}
function booking(PDO $pdo,array $q,string $status='confirmed',bool $hold=false):int{
 $s=$pdo->prepare('INSERT INTO reserva_reservations(room_id,check_in,check_out,status,total_amount) VALUES (1,?,?,?,?)');$s->execute([$q['check_in'],$q['check_out'],$status,$q['room_subtotal_snapshot']]);$id=(int)$pdo->lastInsertId();staySave($pdo,$id,$q,$hold);return $id;
}
$room=$pdo->query('SELECT * FROM reserva_rooms WHERE id=1')->fetch();$tomorrow=stayNow()->modify('+1 day')->format('Y-m-d');
$input=['stay_type'=>'short','check_in'=>$tomorrow,'arrival_time'=>'13:00','package_id'=>1];$q=stayQuote($pdo,$room,$input);
$pdo->exec("INSERT INTO reserva_addons VALUES(1,'Breakfast',100,'per day',1,20),(2,'Water',50,'per item',1,20)");
check(stayAmounts($pdo,$q,[])['total_amount']===672.0,'Guest quote includes the existing tax policy');
check(stayAmounts($pdo,$q,[],true)['total_amount']===600.0,'Walk-in quote retains its existing channel tax policy');
check(stayAmounts($pdo,$q,['addons'=>[1],'addon_qty'=>[1=>2]])['total_amount']===896.0,'Daily add-ons are charged once for a short-stay package');
check(stayAmounts($pdo,$q,['discount_type'=>'senior','addons'=>[1],'addon_qty'=>[1=>2]])['total_amount']===761.6,'Room discount and add-on tax match checkout');
rejects(fn()=>stayAmounts($pdo,$q,['addons'=>[1],'addon_qty'=>[1=>21]]),'Insufficient add-on stock rejected');
check($q['ends_at']===$tomorrow.' 16:00:00','Three-hour checkout uses the selected arrival');
check($q['room_subtotal_snapshot']===600.0,'Price comes from the active room-type rate');
check($q['nights']===1 && $q['label']==='3 hours','Short-stay add-ons use one package, display uses hours');
$midnight=stayQuote($pdo,$room,array_replace($input,['arrival_time'=>'23:00']));
check($midnight['check_out']===stayNow()->modify('+2 days')->format('Y-m-d'),'Cross-midnight checkout rolls into the next date');
rejects(fn()=>stayQuote($pdo,$room,array_replace($input,['arrival_time'=>'25:00'])),'Invalid times rejected');
rejects(fn()=>stayQuote($pdo,$room,array_replace($input,['check_in'=>'2026-02-30'])),'Invalid calendar dates rejected');
rejects(fn()=>stayQuote($pdo,$room,array_replace($input,['package_id'=>2])),'Inactive packages rejected');
rejects(fn()=>stayQuote($pdo,array_replace($room,['room_type'=>'Suite']),$input),'Missing room-type prices rejected');
rejects(fn()=>stayQuote($pdo,$room,array_replace($input,['stay_type'=>'bogus'])),'Unknown stay types rejected');
rejects(fn()=>stayManagePackage($pdo,['package_name'=>'Fractional','duration_hours'=>'3.5']),'Fractional durations rejected');
rejects(fn()=>stayManagePackage($pdo,['package_name'=>'No price','duration_hours'=>'3','is_active'=>'1']),'Unpriced packages cannot be enabled');
rejects(fn()=>stayManagePackage($pdo,['package_name'=>'Negative','duration_hours'=>'3','rates'=>['Standard'=>'-5']]),'Negative prices rejected');
$id=booking($pdo,$q);$pdo->exec('UPDATE reserva_stay_package_rates SET price=800 WHERE package_id=1');
$stored=$pdo->query("SELECT * FROM reserva_reservations WHERE id=$id")->fetch();
check(stayRoomTotal($stored)===600.0,'Saved prices survive later package edits');
check(stayConflict($pdo,1,$q)===$id,'Overlapping booking rejected');
$after=stayQuote($pdo,$room,array_replace($input,['arrival_time'=>'16:30']));
check(stayConflict($pdo,1,$after)===null,'Booking allowed exactly at the cleaning boundary');
$early=stayQuote($pdo,$room,array_replace($input,['arrival_time'=>'16:29']));
check(stayConflict($pdo,1,$early)===$id,'Booking rejected before cleaning completes');
$before=stayQuote($pdo,$room,array_replace($input,['arrival_time'=>'09:31']));
check(stayConflict($pdo,1,$before)===$id,'Cleaning interval protects the next booking as well');
$before=stayQuote($pdo,$room,array_replace($input,['arrival_time'=>'09:30']));
check(stayConflict($pdo,1,$before)===null,'Exact cleaning boundary works in both directions');
$night=stayQuote($pdo,$room,['check_in'=>$tomorrow,'check_out'=>stayNow()->modify('+2 days')->format('Y-m-d')]);
check($night['room_subtotal_snapshot']===1500.0 && $night['nights']===1,'Overnight pricing remains unchanged');
check(stayConflict($pdo,1,$night)===$id,'Short stays conflict with overnight stays');
$pdo->exec("UPDATE reserva_reservations SET status='cancelled' WHERE id=$id");
check(stayConflict($pdo,1,$q)===null,'Cancelled bookings release inventory');
$hold=booking($pdo,$q,'pending',true);
check(stayConflict($pdo,1,$q)===$hold,'Unpaid checkout hold blocks the slot');
$pdo->exec("UPDATE reserva_reservations SET hold_expires_at=DATE_SUB(NOW(),INTERVAL 1 MINUTE) WHERE id=$hold");
check(stayConflict($pdo,1,$q)===null,'Expired unpaid hold releases inventory');
$payment=['id'=>'pay_qa_one','method'=>'QA verified'];$settled=staySettlePayment($pdo,$hold,$payment,600,'cs_qa_one');
check($settled['new'] && !$settled['review'],'Expired hold can settle if its slot is still available');
$again=staySettlePayment($pdo,$hold,$payment,600,'cs_qa_one');
check(!$again['new'] && (int)$pdo->query('SELECT COUNT(*) FROM reserva_payments')->fetchColumn()===1,'Payment retries record one payment');
$pending=booking($pdo,$q,'pending');$review=staySettlePayment($pdo,$pending,['id'=>'pay_qa_two','method'=>'QA verified'],600,'cs_qa_two');
$pendingRow=$pdo->query("SELECT * FROM reserva_reservations WHERE id=$pending")->fetch();
check($review['review'] && $pendingRow['status']==='pending' && (int)$pendingRow['needs_review']===1,'Paid conflict goes to staff review without overlapping confirmation');
check(stayConflict($pdo,1,$q,$hold)===null,'Review booking does not block a confirmed room slot');
rejects(fn()=>staySettlePayment($pdo,$pending,$payment,600,'cs_other'),'One payment cannot be reused for a different booking');
rejects(fn()=>staySettlePayment($pdo,$pending,['id'=>'pay_wrong','method'=>'QA'],599,'cs_wrong'),'Incorrect payment amount rejected');
$pdo->exec("UPDATE reserva_rooms SET housekeeping_status='dirty' WHERE id=1");
$pdo->beginTransaction();rejects(fn()=>stayAssertAvailable($pdo,1,$after,0,true),'Dirty room cannot be checked in');$pdo->rollBack();
$pdo->exec("UPDATE reserva_rooms SET housekeeping_status='clean',status='maintenance' WHERE id=1");
$pdo->beginTransaction();rejects(fn()=>stayAssertAvailable($pdo,1,$after),'Maintenance room unavailable');$pdo->rollBack();
$pdo->exec("UPDATE reserva_rooms SET status='available' WHERE id=1");
$walkin=stayQuote($pdo,$room,array_replace($input,['check_in'=>stayNow()->format('Y-m-d'),'arrival_time'=>'00:00']),true);
check(abs(stayBounds($walkin)[0]->getTimestamp()-stayNow()->getTimestamp())<3,'Today’s walk-in duration starts at actual check-in');
check(stayBounds($stored)[1]->format('H:i')==='16:00','Late arrival never shifts a reserved checkout');
$complete=booking($pdo,$walkin,'completed');
$pdo->prepare('UPDATE reserva_reservations SET checked_out_at=? WHERE id=?')->execute([stayNow()->format('Y-m-d H:i:s'),$complete]);
check(stayConflict($pdo,1,$walkin)===$complete,'Actual checkout reserves its cleaning interval');
$pdo->prepare("UPDATE reserva_reservations SET status='checked_in' WHERE id=?")->execute([$complete]);
$pdo->beginTransaction();$physical=false;
try{stayAssertAvailable($pdo,1,$after,0,true);}catch(RuntimeException $e){$physical=str_contains($e->getMessage(),'still checked in');}
$pdo->rollBack();check($physical,'Immediate check-in rejects physical occupancy even for a later scheduled slot');
rejects(fn()=>stayManagePackage($pdo,['package_name'=>'Too long','duration_hours'=>'25']),'Packages longer than 24 hours rejected');
stayManagePackage($pdo,['package_id'=>1,'package_name'=>'Changed package','duration_hours'=>'6','rates'=>['Standard'=>'1200']]);
check(!stayPackages($pdo),'Deactivated packages disappear from new booking choices');
check(stayLabel($stored)==='3 hours' && stayRoomTotal($stored)===600.0,'Package changes preserve existing durations and charges');
echo "Passed $checks short-stay checks.\n";
