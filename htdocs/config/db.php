<?php
// RESERVA - local configuration for the API-free package.

// Enforce Philippine Standard Time (PST / Asia/Manila, UTC+8) across the entire application
date_default_timezone_set('Asia/Manila');

define('DB_HOST', getenv('DB_HOST') ?: 'localhost');
define('DB_USER', getenv('DB_USER') ?: 'root');
define('DB_PASS', getenv('DB_PASS') ?: '');
define('DB_NAME', getenv('DB_NAME') ?: 'reserva');

// Dynamic SITE_URL detection (supports localhost, InfinityFree, and live custom domains)
if (!defined('SITE_URL')) {
    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') 
        || (isset($_SERVER['SERVER_PORT']) && $_SERVER['SERVER_PORT'] == 443)
        || (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https');
    $scheme = $isHttps ? 'https://' : 'http://';
    $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
    
    $scriptDir = str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? ''));
    $basePath = preg_replace('#/(admin|user|includes|config|api|tests)$#i', '', $scriptDir);
    $basePath = rtrim($basePath, '/');
    
    define('SITE_URL', $scheme . $host . $basePath);
}
define('SITE_NAME', 'RESERVA');

// External sign-in, payment, and email services are removed from this package.
define('LOCAL_TEST_MODE', true);
define('IN_SYSTEM_PAYMENT', true);
define('MAIL_TEST_MODE', true);
define('MAIL_FROM_NAME', 'RESERVA');
define('APP_SECRET', getenv('APP_SECRET') ?: 'change-this-local-secret-before-use');

// Discount Rates
define('SENIOR_DISCOUNT', 0.20);  // 20%
define('PWD_DISCOUNT',    0.20);  // 20%
define('CHILD_DISCOUNT',  0.10);  // 10%

// Pilot Testing & Evaluation Lockdown Mode
// Set to TRUE to prevent testers/evaluators from altering admin credentials (name, email, password, PIN)
// Set to FALSE when you need to change admin credentials normally.
define('PILOT_TESTING_LOCK', true);

// Database connection
try {
    try {
        $pdo = new PDO(
            "mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=utf8mb4",
            DB_USER, DB_PASS,
            [PDO::ATTR_TIMEOUT => 4]
        );
    } catch (PDOException $e) {
        // Graceful local fallback if InfinityFree host is unreachable from current environment
        $isLocalHost = in_array($_SERVER['HTTP_HOST'] ?? '', ['localhost', '127.0.0.1'], true) || (php_sapi_name() === 'cli');
        if ($isLocalHost && DB_HOST !== 'localhost') {
            try {
                $pdo = new PDO("mysql:host=localhost;dbname=" . DB_NAME . ";charset=utf8mb4", "root", "");
            } catch (PDOException $e2) {
                $pdo = new PDO("mysql:host=localhost;dbname=reserva_db;charset=utf8mb4", "root", "");
            }
        } else {
            throw $e;
        }
    }

    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

    // Synchronize MySQL session time zone to Philippine Standard Time (UTC+8) so NOW(), CURRENT_TIMESTAMP, and TIMESTAMP columns match current time perfectly
    try {
        $pdo->exec("SET time_zone = '+08:00'");
    } catch (Throwable $tzE) {
        // Fallback gracefully if permission denied
    }

    // Auto-migrate & self-heal database schema columns across localhost & InfinityFree
    try {
        // 1. reserva_notifications
        $notifCols = $pdo->query("SHOW COLUMNS FROM reserva_notifications")->fetchAll(PDO::FETCH_COLUMN);
        $notifColDefs = [
            'category'     => "VARCHAR(50) DEFAULT 'system'",
            'title'        => "VARCHAR(150) DEFAULT NULL",
            'room_number'  => "VARCHAR(20) DEFAULT NULL",
            'guest_name'   => "VARCHAR(100) DEFAULT NULL",
            'priority'     => "VARCHAR(20) DEFAULT 'normal'",
            'action_url'   => "VARCHAR(255) DEFAULT NULL",
            'action_label' => "VARCHAR(100) DEFAULT NULL",
            'action_type'  => "VARCHAR(50) DEFAULT NULL",
            'is_pinned'    => "TINYINT(1) DEFAULT 0",
            'is_archived'  => "TINYINT(1) DEFAULT 0",
            'is_read'      => "TINYINT(1) DEFAULT 0"
        ];
        foreach ($notifColDefs as $colName => $def) {
            if (!in_array($colName, $notifCols)) {
                $pdo->exec("ALTER TABLE reserva_notifications ADD COLUMN $colName $def");
            }
        }

        // 2. reserva_reservations
        $resCols = $pdo->query("SHOW COLUMNS FROM reserva_reservations")->fetchAll(PDO::FETCH_COLUMN);
        $resColDefs = [
            'payment_status'      => "VARCHAR(30) DEFAULT 'pending'",
            'is_advance_booking'  => "TINYINT(1) DEFAULT 0",
            'downpayment_amount'  => "DECIMAL(10,2) DEFAULT 0.00",
            'downpayment_status'  => "VARCHAR(30) DEFAULT 'not_required'",
            'discount_type'       => "VARCHAR(30) DEFAULT 'none'",
            'discount_amount'     => "DECIMAL(10,2) DEFAULT 0.00",
            'promo_code'          => "VARCHAR(50) DEFAULT NULL",
            'booking_type'        => "VARCHAR(30) DEFAULT 'online'",
            'adults'              => "INT DEFAULT 1",
            'children'            => "INT DEFAULT 0",
            'special_requests'    => "TEXT NULL"
        ];
        foreach ($resColDefs as $colName => $def) {
            if (!in_array($colName, $resCols)) {
                $pdo->exec("ALTER TABLE reserva_reservations ADD COLUMN $colName $def");
            }
        }

        // 3. reserva_payments
        $payCols = $pdo->query("SHOW COLUMNS FROM reserva_payments")->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('invoice_id', $payCols)) {
            $pdo->exec("ALTER TABLE reserva_payments ADD COLUMN invoice_id VARCHAR(255) NULL");
        }
    } catch (Throwable $schemaEx) {
        // Silently continue if tables do not exist yet or on read-only users
    }

    // Fetch Global Settings
    $stmt = $pdo->query("SELECT setting_key, setting_value FROM reserva_settings");
    $globalSettings = [];
    while ($row = $stmt->fetch()) {
        $globalSettings[$row['setting_key']] = $row['setting_value'];
    }

    // Reservation Rules
    $depositPercent = intval($globalSettings['deposit_percent'] ?? 50);
    $cancelPolicyHours = intval($globalSettings['cancel_policy_hours'] ?? 24);
    $taxRate = floatval($globalSettings['tax_rate'] ?? 12);
    $resPrefix = $globalSettings['reservation_prefix'] ?? 'RES-';
    $invPrefix = $globalSettings['invoice_prefix'] ?? 'INV-';

    define('ADVANCE_DAYS', 15);
    define('DOWNPAYMENT_RATE', $depositPercent / 100);
    define('DEPOSIT_PERCENT_DISP', $depositPercent);
    define('CANCEL_POLICY_HOURS', $cancelPolicyHours);
    define('TAX_RATE', $taxRate);
    define('RES_PREFIX', $resPrefix);
    define('INV_PREFIX', $invPrefix);
    
    // Hotel Information & Localization
    define('HOTEL_NAME', $globalSettings['hotel_name'] ?? SITE_NAME);
    define('HOTEL_EMAIL', $globalSettings['hotel_email'] ?? MAIL_USERNAME);
    define('HOTEL_PHONE', $globalSettings['hotel_phone'] ?? '');
    define('HOTEL_ADDRESS', $globalSettings['hotel_address'] ?? '');
    define('CHECKIN_TIME', $globalSettings['checkin_time'] ?? '14:00');
    define('CHECKOUT_TIME', $globalSettings['checkout_time'] ?? '12:00');
    
    $currencyCode = $globalSettings['currency'] ?? 'PHP';
    $currencySym = '₱';
    if ($currencyCode === 'USD') $currencySym = '$';
    if ($currencyCode === 'EUR') $currencySym = '€';
    
    define('CURRENCY_CODE', $currencyCode);
    define('CURRENCY_SYM', $currencySym);
    define('DATE_FORMAT_SYS', $globalSettings['date_format'] ?? 'Y-m-d');
    
} catch (PDOException $e) {
    die("<div style='font-family:sans-serif;padding:40px;background:#f8d7da;color:#721c24;border-radius:8px;margin:40px'>
        <h2>❌ Database Connection Failed</h2>
        <p>" . htmlspecialchars($e->getMessage()) . "</p>
        <p><strong>Fix:</strong> Verify your InfinityFree database credentials in <code>config/db.php</code> and ensure the database <strong>if0_43160436_reserva</strong> exists in your InfinityFree cPanel.</p>
    </div>");
}
?>
