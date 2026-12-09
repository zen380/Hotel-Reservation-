<?php
// Explicit CLI migration only. Back up the database before running.
if (PHP_SAPI!=='cli') { http_response_code(404);exit; }
if (!isset($pdo)) require __DIR__.'/../config/db.php';
$pdo->exec("CREATE TABLE IF NOT EXISTS reserva_stay_packages (id INT AUTO_INCREMENT PRIMARY KEY,name VARCHAR(100) NOT NULL,duration_hours INT NOT NULL,is_active TINYINT NOT NULL DEFAULT 0) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
$pdo->exec("CREATE TABLE IF NOT EXISTS reserva_stay_package_rates (package_id INT NOT NULL,room_type VARCHAR(100) NOT NULL,price DECIMAL(10,2) NOT NULL,PRIMARY KEY(package_id,room_type),FOREIGN KEY(package_id) REFERENCES reserva_stay_packages(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
$pdo->exec("CREATE TABLE IF NOT EXISTS reserva_stay_payment_events (payment_id VARCHAR(100) PRIMARY KEY,reservation_id INT NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
$columns=$pdo->query('SHOW COLUMNS FROM reserva_reservations')->fetchAll(PDO::FETCH_COLUMN);
foreach (['stay_type'=>"VARCHAR(20) NOT NULL DEFAULT 'overnight'",'starts_at'=>'DATETIME NULL','ends_at'=>'DATETIME NULL','package_id'=>'INT NULL','package_name'=>'VARCHAR(100) NULL','duration_hours'=>'INT NULL','room_rate_snapshot'=>'DECIMAL(10,2) NULL','room_subtotal_snapshot'=>'DECIMAL(10,2) NULL','cleaning_minutes'=>'INT NOT NULL DEFAULT 30','hold_expires_at'=>'DATETIME NULL','needs_review'=>'TINYINT NOT NULL DEFAULT 0','paymongo_session_id'=>'VARCHAR(255) NULL'] as $name=>$definition) {
    if (!in_array($name,$columns,true)) $pdo->exec("ALTER TABLE reserva_reservations ADD COLUMN `$name` $definition");
}
$indexes=$pdo->query('SHOW INDEX FROM reserva_reservations')->fetchAll(PDO::FETCH_ASSOC);
if (!in_array('stay_room_interval',array_column($indexes,'Key_name'),true)) $pdo->exec('CREATE INDEX stay_room_interval ON reserva_reservations(room_id,starts_at,ends_at)');
$in=defined('CHECKIN_TIME')?CHECKIN_TIME:'14:00';$out=defined('CHECKOUT_TIME')?CHECKOUT_TIME:'12:00';
$s=$pdo->prepare("UPDATE reserva_reservations SET starts_at=COALESCE(starts_at,TIMESTAMP(check_in,?)),ends_at=COALESCE(ends_at,TIMESTAMP(check_out,?)) WHERE stay_type='overnight'");$s->execute([$in,$out]);
$pdo->exec("INSERT IGNORE INTO reserva_settings(setting_key,setting_value) VALUES ('cleaning_minutes','30')");
echo "Short-stay migration complete. No packages or prices were enabled automatically.\n";
