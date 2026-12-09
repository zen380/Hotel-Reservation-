<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
if (!isset($pdo)) require __DIR__ . '/../config/db.php';
$pdo->exec("CREATE TABLE IF NOT EXISTS reserva_discount_verifications (
    reservation_id INT NOT NULL PRIMARY KEY,
    discount_type VARCHAR(10) NOT NULL,
    guest_name VARCHAR(150) NOT NULL,
    status ENUM('pending','verified','ineligible') NOT NULL DEFAULT 'pending',
    quoted_total DECIMAL(10,2) NOT NULL,
    regular_total DECIMAL(10,2) NOT NULL,
    discount_amount DECIMAL(10,2) NOT NULL,
    room_subtotal DECIMAL(10,2) NOT NULL,
    addon_subtotal DECIMAL(10,2) NOT NULL,
    tax_rate DECIMAL(6,3) NOT NULL,
    acknowledged_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    reviewed_by INT NULL,
    reviewed_at DATETIME NULL,
    reason VARCHAR(500) NULL,
    counter_payment_id INT NULL,
    collected_by INT NULL,
    collected_at DATETIME NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
echo "Discount verification installed. Existing reservations are unchanged.\n";
