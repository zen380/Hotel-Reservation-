<?php
// Run explicitly from the command line; never migrate during a web request.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
if (!isset($pdo)) require __DIR__ . '/../config/db.php';

// One row per outstanding reset link. Only the SHA-256 hash of the token is stored,
// so a database leak cannot be turned into working reset links.
$pdo->exec("CREATE TABLE IF NOT EXISTS reserva_password_resets (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT(11) NOT NULL,
    token_hash CHAR(64) NOT NULL,
    expires_at DATETIME NOT NULL,
    used TINYINT(1) NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY password_resets_token (token_hash),
    INDEX password_resets_user (user_id),
    FOREIGN KEY (user_id) REFERENCES reserva_users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

// Every reset request (registered email or not) is logged here for rate limiting.
$pdo->exec("CREATE TABLE IF NOT EXISTS reserva_password_reset_requests (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    email VARCHAR(100) NOT NULL,
    ip_address VARCHAR(45) NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX reset_requests_email (email, created_at),
    INDEX reset_requests_ip (ip_address, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

// Bumped on every password reset; includes/auth.php logs out sessions holding an older value.
$columns = $pdo->query('SHOW COLUMNS FROM reserva_users')->fetchAll(PDO::FETCH_COLUMN);
if (!in_array('session_version', $columns, true)) {
    $pdo->exec("ALTER TABLE reserva_users ADD COLUMN session_version INT NOT NULL DEFAULT 0");
}
echo "Password reset installed.\n";
