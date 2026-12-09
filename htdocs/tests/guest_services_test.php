<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../includes/guest_services.php';
$dsn = getenv('RESERVA_TEST_DSN');
if (!$dsn) throw new RuntimeException('Set RESERVA_TEST_DSN to an isolated database containing _qa_.');
$pdo = new PDO($dsn, getenv('RESERVA_TEST_USER') ?: 'root', getenv('RESERVA_TEST_PASSWORD') ?: '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
if (!str_contains((string)$pdo->query('SELECT DATABASE()')->fetchColumn(), '_qa_')) throw new RuntimeException('Use an isolated QA database.');
// Connection-local fixtures shadow the existing tables and disappear on exit.
foreach ([
    'reserva_users' => 'id INT PRIMARY KEY, name VARCHAR(100)',
    'reserva_rooms' => 'id INT PRIMARY KEY, room_number VARCHAR(30)',
    'reserva_reservations' => 'id INT PRIMARY KEY, user_id INT, room_id INT, status VARCHAR(30)',
    'reserva_service_catalog' => 'id INT PRIMARY KEY, category VARCHAR(50), request_type VARCHAR(100), department VARCHAR(50), default_priority VARCHAR(20), estimated_response_mins INT, description TEXT, is_active INT, guest_visibility INT, is_archived INT, sort_order INT',
    'reserva_guest_requests' => 'id INT AUTO_INCREMENT PRIMARY KEY, reservation_id INT, user_id INT, department VARCHAR(50), category VARCHAR(50), request_type VARCHAR(100), title VARCHAR(150), description TEXT, priority VARCHAR(20), target_response_mins INT',
    'reserva_notifications' => 'id INT AUTO_INCREMENT PRIMARY KEY, target_role VARCHAR(30), category VARCHAR(50), title VARCHAR(150), message TEXT, room_number VARCHAR(40), guest_name VARCHAR(100), priority VARCHAR(20), action_url VARCHAR(100), action_label VARCHAR(50), is_read INT, sent_at DATETIME'
] as $table => $columns) $pdo->exec("CREATE TEMPORARY TABLE $table ($columns) ENGINE=InnoDB");
$pdo->exec("INSERT INTO reserva_users VALUES (1,'QA Guest'), (2,'Other Guest'); INSERT INTO reserva_rooms VALUES (1,'101'); INSERT INTO reserva_reservations VALUES (1,1,1,'checked_in'),(2,1,1,'confirmed'),(3,1,1,'pending'),(4,1,1,'completed'),(5,1,1,'cancelled'),(6,2,1,'checked_in'); INSERT INTO reserva_service_catalog VALUES (1,'housekeeping','Extra towels','housekeeping','normal',27,'Towels',1,1,0,1),(2,'maintenance','Hidden','engineering','normal',20,'',1,0,0,2),(3,'concierge','Archived','concierge','normal',20,'',1,1,1,3),(4,'frontdesk','Inactive','concierge','normal',20,'',0,1,0,4)");
$checks = 0;
function verifyService(bool $condition, string $label): void { global $checks; if (!$condition) throw new RuntimeException('FAIL: ' . $label); $checks++; echo "PASS: $label\n"; }
function rejectService(callable $action, string $label): void { $rejected=false; try { $action(); } catch (InvalidArgumentException $e) { $rejected=true; } verifyService($rejected, $label); }
verifyService(count(guestServiceCatalog($pdo)) === 1, 'Only active, visible, unarchived services are offered');
foreach (['normal'=>27, 'urgent'=>10, 'emergency'=>5] as $priority=>$minutes) {
    $id=submitGuestService($pdo,1,1,1,$priority,'Bring two towels');
    $row=$pdo->query('SELECT * FROM reserva_guest_requests WHERE id=' . $id)->fetch();
    verifyService((int)$row['target_response_mins'] === $minutes, "$priority estimate comes from the agreed policy");
    verifyService($row['department']==='housekeeping' && $row['title']==='Extra towels' && $row['description']==='Bring two towels', "$priority request uses catalog routing and retains notes");
}
foreach ([2,3,4,5,6,999] as $rid) rejectService(fn()=>submitGuestService($pdo,1,$rid,1,'normal',''), "Ineligible or other guest reservation $rid is rejected");
foreach ([0,2,3,4,999] as $sid) rejectService(fn()=>submitGuestService($pdo,1,1,$sid,'normal',''), "Unavailable or missing service $sid is rejected");
rejectService(fn()=>submitGuestService($pdo,1,1,1,'invalid',''), 'Invalid priority rejected');
rejectService(fn()=>submitGuestService($pdo,1,1,1,'normal',str_repeat('x',2001)), 'Overlong notes rejected');
verifyService((int)$pdo->query('SELECT COUNT(*) FROM reserva_guest_requests')->fetchColumn()===3, 'Rejected requests leave no rows');
verifyService((int)$pdo->query('SELECT COUNT(*) FROM reserva_notifications')->fetchColumn()===3, 'One staff notification per accepted request');
$pdo->exec("UPDATE reserva_reservations SET status='completed' WHERE id=1");
rejectService(fn()=>submitGuestService($pdo,1,1,1,'normal',''), 'Checkout after opening form is rechecked');
$pdo->exec("UPDATE reserva_reservations SET status='checked_in' WHERE id=1; UPDATE reserva_service_catalog SET is_active=0 WHERE id=1");
rejectService(fn()=>submitGuestService($pdo,1,1,1,'normal',''), 'Catalog changes after opening form are rechecked');
echo "$checks checks passed.\n";
