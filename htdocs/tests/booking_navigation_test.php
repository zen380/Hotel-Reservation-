<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../includes/booking_navigation.php';
$dsn = getenv('RESERVA_TEST_DSN');
if (!$dsn) throw new RuntimeException('Set RESERVA_TEST_DSN to an isolated QA database.');
$pdo = new PDO($dsn, getenv('RESERVA_TEST_USER') ?: 'root', getenv('RESERVA_TEST_PASSWORD') ?: '', [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
if (!str_contains($pdo->query('SELECT DATABASE()')->fetchColumn(), '_qa_')) throw new RuntimeException('Use an isolated QA database.');
$pdo->exec("CREATE TEMPORARY TABLE reserva_rooms (id INT PRIMARY KEY, status VARCHAR(30)); INSERT INTO reserva_rooms VALUES (1,'available'),(2,'maintenance'),(3,'occupied')");
$_SESSION=[];
$checks=0;
function navCheck(bool $condition, string $label): void { global $checks; if (!$condition) throw new RuntimeException('FAIL: '.$label); $checks++; echo "PASS: $label\n"; }
foreach ([null,'',0,-1,'-1','1.5','1e2','1abc',[],true,'https://other.example','//other.example','99999999999999999999999999'] as $bad) navCheck(bookingNavigationRoomId($bad)===0,'Invalid room selector rejected: '.json_encode($bad));
navCheck(bookingNavigationRoomId('1')===1 && bookingNavigationRoomId(1)===1,'Integer room IDs accepted');
navCheck(bookingRememberRoom($pdo,1),'Valid room remembered before authentication');
navCheck(bookingAuthDestination($pdo,'user')==='user/book.php?room_id=1','Sign-in returns to the selected room');
navCheck(!isset($_SESSION['booking_navigation']),'Selection consumed after redirect');
navCheck(bookingAuthDestination($pdo,'user')==='index.php','Ordinary sign-in keeps its destination');
navCheck(bookingAuthDestination($pdo,'user','index.php#rooms')==='index.php#rooms','Ordinary registration keeps its destination');
navCheck(bookingAuthDestination($pdo,'user','https://other.example')==='index.php','External fallback rejected');
navCheck(!bookingRememberRoom($pdo,2) && !bookingRememberRoom($pdo,999),'Maintenance and missing rooms cannot be selected');
bookingRememberRoom($pdo,1);$_SESSION['booking_navigation']['expires']=time()-1;
navCheck(bookingAuthDestination($pdo,'user')==='index.php','Expired selection ignored');
bookingRememberRoom($pdo,1);$pdo->exec("UPDATE reserva_rooms SET status='maintenance' WHERE id=1");
navCheck(bookingAuthDestination($pdo,'user')==='index.php?booking_error=room_unavailable#rooms','Room status rechecked after authentication');
$pdo->exec("UPDATE reserva_rooms SET status='available' WHERE id=1");
bookingRememberRoom($pdo,1);navCheck(bookingAuthDestination($pdo,'admin')==='admin/dashboard.php' && !isset($_SESSION['booking_navigation']),'Admin sign-in retains staff destination and clears guest intent');
bookingRememberRoom($pdo,1);bookingRememberRoom($pdo,'bad');navCheck(!isset($_SESSION['booking_navigation']),'Invalid new selection clears an older selection');
$_SESSION['booking_navigation']=['room_id'=>'//other.example','expires'=>time()+30,'redirect'=>'https://other.example'];
navCheck(bookingAuthDestination($pdo,'user')==='index.php','Forged session redirect is ignored');
navCheck(bookingRememberRoom($pdo,3) && bookingAuthDestination($pdo,'user')==='user/book.php?room_id=3','Date availability remains the booking service responsibility');
echo "$checks booking navigation checks passed.\n";
