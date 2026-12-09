<?php
require_once 'config/db.php';

try {
    // 1. Create reserva_promotions table
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS reserva_promotions (
            id INT(11) AUTO_INCREMENT PRIMARY KEY,
            code VARCHAR(50) NOT NULL UNIQUE,
            discount_type ENUM('percentage', 'fixed') NOT NULL,
            discount_value DECIMAL(10,2) NOT NULL,
            start_date DATE NULL,
            end_date DATE NULL,
            usage_limit INT(11) DEFAULT NULL,
            used_count INT(11) DEFAULT 0,
            status ENUM('active', 'inactive') DEFAULT 'active',
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        )
    ");
    echo "reserva_promotions table created.\n";

    // 2. Modify reserva_reservations discount_type enum
    $pdo->exec("
        ALTER TABLE reserva_reservations 
        MODIFY COLUMN discount_type ENUM('none','senior','pwd','child','promo') DEFAULT 'none'
    ");
    echo "discount_type enum updated.\n";

    // 3. Add promo_code column if not exists
    $columns = $pdo->query("SHOW COLUMNS FROM reserva_reservations LIKE 'promo_code'")->fetchAll();
    if (empty($columns)) {
        $pdo->exec("
            ALTER TABLE reserva_reservations 
            ADD COLUMN promo_code VARCHAR(50) NULL AFTER discount_amount
        ");
        echo "promo_code column added.\n";
    }

    echo "Migration successful!\n";

} catch (Exception $e) {
    echo "Migration failed: " . $e->getMessage() . "\n";
}
?>
