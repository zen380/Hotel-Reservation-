<?php
// Run explicitly from the command line; never migrate during a web request.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/../config/db.php';
$pdo->exec("CREATE TABLE IF NOT EXISTS reserva_admin_security (
    user_id INT NOT NULL PRIMARY KEY,
    pin_hash VARCHAR(255) NULL,
    recovery_hash VARCHAR(255) NULL,
    failed_attempts INT NOT NULL DEFAULT 0,
    locked_until DATETIME NULL,
    email_sent_at DATETIME NULL,
    version INT NOT NULL DEFAULT 0,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
$pdo->exec("CREATE TABLE IF NOT EXISTS reserva_admin_audit (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    event VARCHAR(80) NOT NULL,
    changes_json LONGTEXT NOT NULL,
    ip_address VARCHAR(45) NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX admin_audit_user (user_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
$columns = $pdo->query('SHOW COLUMNS FROM reserva_users')->fetchAll(PDO::FETCH_COLUMN);
foreach (['theme_pref' => "VARCHAR(20) DEFAULT 'light'", 'email_alerts' => 'TINYINT(1) DEFAULT 1', 'avatar' => 'VARCHAR(255) NULL'] as $name => $type) {
    if (!in_array($name, $columns, true)) $pdo->exec("ALTER TABLE reserva_users ADD COLUMN $name $type");
}
echo "Admin security migration complete. No PINs have been assigned.\n";
