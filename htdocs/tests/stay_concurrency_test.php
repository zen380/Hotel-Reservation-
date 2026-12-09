<?php
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require_once __DIR__.'/../includes/stays.php';
$dsn=getenv('RESERVA_TEST_DSN');if(!$dsn)throw new RuntimeException('Set RESERVA_TEST_DSN to an isolated QA database.');
$connect=fn()=>new PDO($dsn,getenv('RESERVA_TEST_USER')?:'root',getenv('RESERVA_TEST_PASSWORD')?:'',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$a=$connect();$b=$connect();
if(!str_contains((string)$a->query('SELECT DATABASE()')->fetchColumn(),'_qa_'))throw new RuntimeException('Use an isolated _qa_ database.');
date_default_timezone_set('Asia/Manila');
$room=$a->query("SELECT * FROM reserva_rooms WHERE status='available' LIMIT 1")->fetch();$user=$a->query('SELECT id FROM reserva_users LIMIT 1')->fetchColumn();
if(!$room || !$user)throw new RuntimeException('Seed a synthetic available room and guest in the QA database.');
$q=stayQuote($a,$room,['check_in'=>stayNow()->modify('+25 days')->format('Y-m-d'),'check_out'=>stayNow()->modify('+26 days')->format('Y-m-d')]);
$id=null;
try{
    $a->beginTransaction();stayAssertAvailable($a,(int)$room['id'],$q);
    $b->exec('SET SESSION innodb_lock_wait_timeout=1');$b->beginTransaction();$blocked=false;
    try{stayLockRoom($b,(int)$room['id']);}catch(PDOException $e){if(($e->errorInfo[1]??0)!==1205)throw $e;$blocked=true;}
    $b->rollBack();if(!$blocked)throw new RuntimeException('Second connection acquired an already locked room.');
    echo "PASS: Concurrent connection waits for the room inventory lock.\n";
    $a->prepare("INSERT INTO reserva_reservations(user_id,room_id,check_in,check_out,total_amount,status) VALUES (?,?,?,?,?,'confirmed')")->execute([$user,$room['id'],$q['check_in'],$q['check_out'],$q['room_subtotal_snapshot']]);
    $id=(int)$a->lastInsertId();staySave($a,$id,$q);$a->commit();
    $b->beginTransaction();$rejected=false;
    try{stayAssertAvailable($b,(int)$room['id'],$q);}catch(RuntimeException $e){$rejected=true;}
    $b->rollBack();if(!$rejected)throw new RuntimeException('Second connection did not see the committed booking.');
    echo "PASS: A competing booking is rejected after the first commits.\n";
}finally{
    if($a->inTransaction())$a->rollBack();if($b->inTransaction())$b->rollBack();
    if($id)$a->prepare('DELETE FROM reserva_reservations WHERE id=?')->execute([$id]);
}
