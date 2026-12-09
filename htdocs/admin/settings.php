<?php
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/stays.php';
require_once __DIR__ . '/../includes/stay_hourly_admin.php';
requireLogin();
requireAdmin();

$id = (int)$_SESSION['user_id'];
$user = getCurrentUser($pdo);
if (!$user || $user['role'] !== 'admin') {
    http_response_code(403);
    exit('Administrator access required.');
}

// Always synchronize session with active database user row
$_SESSION['name'] = $user['name'] ?: 'Administrator';
$_SESSION['email'] = $user['email'] ?: 'reservahotel.bookings@gmail.com';
if (isset($user['phone'])) {
    $_SESSION['phone'] = $user['phone'];
}

// Generate or retrieve CSRF token
if (empty($_SESSION['admin_csrf'])) {
    $_SESSION['admin_csrf'] = bin2hex(random_bytes(32));
}
$csrf = $_SESSION['admin_csrf'];

// Determine Active Section
$section = $_GET['section'] ?? 'personal';
$sections = [
    'personal' => 'Profile',
    'hotel'    => 'Hotel Information',
    'policies' => 'Stay Policies',
    'payments' => 'Payments & Billing',
    'security' => 'Security',
    'appearance' => 'Appearance',
    'history'  => 'Change History'
];
if (!isset($sections[$section])) {
    $section = 'personal';
}

// Handle AJAX Setting Updates
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $postCsrf = $_POST['csrf'] ?? '';
    if (!hash_equals($csrf, $postCsrf)) {
        $_SESSION['admin_error'] = 'Session expired. Please try again.';
        header("Location: settings.php?section=" . urlencode($section));
        exit;
    }

    $action = $_POST['action'] ?? '';
    if ($action === 'save_short_stay_hourly_rates') {
        try {
            stayManageHourlyRates($pdo, $_POST); $_SESSION['admin_notice']='Hourly rates saved.';
            unset($_SESSION['stay_hourly_draft'],$_SESSION['stay_hourly_error']);
        } catch (Throwable $e) {
            $_SESSION['admin_error']=$e instanceof PDOException?'Unable to save hourly rates. Please try again.':$e->getMessage();
            $_SESSION['stay_hourly_draft']=array_intersect_key($_POST,array_flip(['hourly_rates','enabled_types']));
            $_SESSION['stay_hourly_error']=$_SESSION['admin_error'];
        }
        header('Location: settings.php?section=policies#shortStayRates'); exit;
    }
    if($action==='save_stay_package'){
        $_SESSION['admin_error']='Fixed packages have been replaced by hourly rates. Use Edit hourly rates.';
        header('Location: settings.php?section=policies#shortStayRates');exit;
    }
    
    // Pilot Testing Lockdown Guard: Prevent changing admin credentials during evaluation
    if (defined('PILOT_TESTING_LOCK') && PILOT_TESTING_LOCK) {
        $protectedAdminActions = ['update_name', 'update_email', 'update_phone', 'update_password', 'update_pin', 'delete_account'];
        if (in_array($action, $protectedAdminActions, true)) {
            $lockMsg = 'Pilot Testing Mode Active: Modifying administrator credentials, email, or password is locked to preserve system access during testing.';
            
            $_SESSION['admin_error'] = $lockMsg;
            header("Location: settings.php?section=" . urlencode($section));
            exit;
        }
    }

    // A. Update Personal Name
    if ($action === 'update_name') {
        $first = trim($_POST['first_name'] ?? '');
        $last  = trim($_POST['last_name'] ?? '');
        $full  = trim($first . ' ' . $last);

        if (empty($full)) {
            $err = 'Name cannot be empty.';
        } elseif (mb_strlen($full) > 100) {
            $err = 'Name cannot exceed 100 characters.';
        } else {
            $stmt = $pdo->prepare("UPDATE reserva_users SET name = ? WHERE id = ?");
            $stmt->execute([$full, $id]);
            $_SESSION['name'] = $full;
            
            
            $_SESSION['admin_notice'] = 'Name updated successfully.';
            header("Location: settings.php?section=personal");
            exit;
        }

        
        $_SESSION['admin_error'] = $err;
        header("Location: settings.php?section=personal");
        exit;
    }

    // B. Update Personal Email
    if ($action === 'update_email') {
        $email = trim(strtolower($_POST['email'] ?? ''));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $err = 'Please enter a valid email address.';
        } else {
            $check = $pdo->prepare("SELECT id FROM reserva_users WHERE email = ? AND id != ?");
            $check->execute([$email, $id]);
            if ($check->fetch()) {
                $err = 'This email address is already registered.';
            } else {
                $stmt = $pdo->prepare("UPDATE reserva_users SET email = ? WHERE id = ?");
                $stmt->execute([$email, $id]);
                $_SESSION['email'] = $email;

                
                $_SESSION['admin_notice'] = 'Email address updated successfully.';
                header("Location: settings.php?section=personal");
                exit;
            }
        }

        
        $_SESSION['admin_error'] = $err;
        header("Location: settings.php?section=personal");
        exit;
    }

    // C. Update Personal Phone
    if ($action === 'update_phone') {
        $phone = trim($_POST['phone'] ?? '');
        $stmt = $pdo->prepare("UPDATE reserva_users SET phone = ? WHERE id = ?");
        $stmt->execute([$phone, $id]);
        $_SESSION['phone'] = $phone;

        
        $_SESSION['admin_notice'] = 'Mobile number updated successfully.';
        header("Location: settings.php?section=personal");
        exit;
    }

    // D. Update Password
    if ($action === 'update_password') {
        $curr = $_POST['current_password'] ?? '';
        $new  = $_POST['new_password'] ?? '';
        $conf = $_POST['confirm_password'] ?? '';

        if (!password_verify($curr, $user['password'])) {
            $err = 'Current password is incorrect.';
        } elseif (strlen($new) < 8 || strlen($new) > 72) {
            $err = 'Password must be between 8 and 72 characters.';
        } elseif ($new !== $conf) {
            $err = 'New password and confirmation do not match.';
        } else {
            $hashed = password_hash($new, PASSWORD_DEFAULT);
            $stmt = $pdo->prepare("UPDATE reserva_users SET password = ? WHERE id = ?");
            $stmt->execute([$hashed, $id]);

            
            $_SESSION['admin_notice'] = 'Password changed successfully.';
            header("Location: settings.php?section=personal");
            exit;
        }

        
        $_SESSION['admin_error'] = $err;
        header("Location: settings.php?section=personal");
        exit;
    }

    // E. Update Security PIN
    if ($action === 'update_pin') {
        $pin  = trim($_POST['new_pin'] ?? '');
        $conf = trim($_POST['confirm_pin'] ?? '');
        $pass = $_POST['current_password'] ?? '';

        if (!password_verify($pass, $user['password'])) {
            $err = 'Password confirmation failed.';
        } elseif (!preg_match('/^[0-9]{6}$/', $pin)) {
            $err = 'PIN must be exactly 6 digits.';
        } elseif ($pin !== $conf) {
            $err = 'PIN confirmation does not match.';
        } else {
            $hash = password_hash($pin, PASSWORD_DEFAULT);
            $pdo->prepare("INSERT INTO reserva_admin_security (user_id, pin_hash, version) VALUES (?, ?, 1) ON DUPLICATE KEY UPDATE pin_hash = VALUES(pin_hash)")
                ->execute([$id, $hash]);

            
            $_SESSION['admin_notice'] = 'Security PIN configured successfully.';
            header("Location: settings.php?section=personal");
            exit;
        }

        
        $_SESSION['admin_error'] = $err;
        header("Location: settings.php?section=personal");
        exit;
    }

    // F. Generic Hotel / Policy / Payment Setting Update
    if ($action === 'update_setting') {
        $key = trim($_POST['setting_key'] ?? '');
        $val = trim($_POST['setting_value'] ?? '');

        $allowedKeys = [
            'hotel_name', 'hotel_email', 'hotel_phone', 'hotel_address',
            'checkin_time', 'checkout_time', 'timezone', 'currency', 'language', 'date_format',
            'cancel_policy_hours', 'reservation_prefix', 'tax_rate', 'deposit_percent',
            'invoice_prefix', 'payment_gateway', 'refund_processing', 'cleaning_minutes'
        ];

        if ($key === 'cleaning_minutes' && (filter_var($val, FILTER_VALIDATE_INT) === false || (int)$val < 0 || (int)$val > 1440)) {
            $err = 'Cleaning minutes must be a whole number between 0 and 1440.';
        } elseif (!in_array($key, $allowedKeys, true)) {
            $err = 'Invalid setting parameter.';
        } else {
            $stmt = $pdo->prepare("INSERT INTO reserva_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");
            $stmt->execute([$key, $val]);

            try {
                $pdo->prepare("INSERT INTO reserva_admin_audit (user_id, event, changes_json, ip_address) VALUES (?, ?, ?, ?)")
                    ->execute([$id, 'update_setting', json_encode([$key => $val]), $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1']);
            } catch (Exception $e) {}

            

            $_SESSION['admin_notice'] = 'Setting updated successfully.';
            header("Location: settings.php?section=" . urlencode($section));
            exit;
        }

        
        $_SESSION['admin_error'] = $err;
        header("Location: settings.php?section=" . urlencode($section));
        exit;
    }
}

// Fetch Latest Settings & User Details
$settings = $pdo->query("SELECT setting_key, setting_value FROM reserva_settings")->fetchAll(PDO::FETCH_KEY_PAIR);
$user = getCurrentUser($pdo);

// Parse Name into First & Last
$fullName = trim($user['name'] ?? 'Administrator');
$parts = preg_split('/\s+/', $fullName, -1, PREG_SPLIT_NO_EMPTY);
if (count($parts) >= 2) {
    $lastName = array_pop($parts);
    $firstName = implode(' ', $parts);
} elseif (count($parts) === 1) {
    $firstName = $parts[0];
    $lastName = '';
} else {
    $firstName = 'Administrator';
    $lastName = '';
}

// Check if PIN is configured
$hasPin = false;
try {
    $qPin = $pdo->prepare("SELECT pin_hash FROM reserva_admin_security WHERE user_id = ?");
    $qPin->execute([$id]);
    $sec = $qPin->fetch();
    $hasPin = !empty($sec['pin_hash']);
} catch (Exception $e) {}

$notice = $_SESSION['admin_notice'] ?? '';
$error  = $_SESSION['admin_error'] ?? '';
unset($_SESSION['admin_notice'], $_SESSION['admin_error']);

function s($val) {
    return htmlspecialchars((string)($val ?? ''), ENT_QUOTES, 'UTF-8');
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <?php require_once __DIR__ . '/../includes/favicon.php'; echo reservaFaviconLinks('../'); ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= s($sections[$section]) ?> - RESERVA Admin</title>
    <link rel="stylesheet" href="../assets/css/style.css?v=<?= time() ?>">
    <style>
        :root {
            --pm-bg: #F4F8F7;
            --pm-card-bg: #FFFFFF;
            --pm-border: #DDE8E6;
            --pm-text-title: #0F172A;
            --pm-text-muted: #527472;
            --pm-teal-dark: #003B36;
            --pm-teal-primary: #205C57;
            --pm-teal-btn: #628A86;
            --pm-teal-btn-hover: #4D7470;
            --pm-divider: #EEF4F3;
        }

        body {
            font-family: 'Inter', -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
            color: var(--pm-text-title);
            margin: 0;
            padding: 0;
            -webkit-font-smoothing: antialiased;
        }

        .admin-content {
            background-color: var(--pm-bg) !important;
        }

        .pm-settings-container {
            width: 100%;
            max-width: 100%;
            margin: 0;
            padding: 0 0 60px 0;
            box-sizing: border-box;
        }

        /* ── Modern Tabs Strip ── */
        .pm-tabs-strip {
            display: flex;
            align-items: center;
            gap: 6px;
            border-bottom: 1px solid var(--pm-border);
            padding-bottom: 12px;
            margin-bottom: 28px;
            overflow-x: auto;
        }
        .pm-tab-link {
            font-size: 13.5px;
            font-weight: 500;
            color: #4A706D;
            padding: 7px 14px;
            border-radius: 8px;
            text-decoration: none;
            white-space: nowrap;
            transition: all 0.15s ease;
        }
        .pm-tab-link:hover {
            background: #EEF5F4;
            color: var(--pm-teal-primary);
        }
        .pm-tab-link.active {
            background: #E2ECEB;
            color: var(--pm-teal-dark);
            font-weight: 700;
        }

        /* ── Header Title Block ── */
        .pm-header-title {
            font-size: 26px;
            font-weight: 700;
            letter-spacing: -0.02em;
            color: #0F172A;
            margin: 0 0 6px 0;
            line-height: 1.25;
        }

        .pm-header-subtitle {
            font-size: 14.5px;
            color: var(--pm-text-muted);
            margin: 0 0 30px 0;
            font-weight: 400;
        }

        /* ── Section Eyebrow ── */
        .pm-section-label {
            font-size: 11.5px;
            font-weight: 700;
            letter-spacing: 0.06em;
            text-transform: uppercase;
            color: var(--pm-teal-primary);
            margin-bottom: 12px;
        }

        /* ── White Card Container (PayMongo Style) ── */
        .pm-card {
            background: var(--pm-card-bg);
            border: 1px solid var(--pm-border);
            border-radius: 12px;
            box-shadow: 0 1px 2px rgba(16, 24, 40, 0.03);
            padding: 24px 28px;
            margin-bottom: 34px;
        }

        /* ── Row Display Item ── */
        .pm-row {
            padding: 4px 0;
        }

        .pm-row-display {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 20px;
        }

        .pm-row-info {
            flex: 1;
            min-width: 0;
        }

        .pm-field-label {
            font-size: 14px;
            font-weight: 600;
            color: #0F172A;
            margin-bottom: 4px;
        }

        .pm-field-desc {
            font-size: 13.5px;
            color: var(--pm-text-muted);
            line-height: 1.45;
        }

        .pm-btn-outline {
            background: #FFFFFF;
            border: 1px solid #D0D5DD;
            border-radius: 8px;
            padding: 7px 18px;
            font-size: 13px;
            font-weight: 600;
            color: #1D2939;
            cursor: pointer;
            transition: all 0.15s ease;
            white-space: nowrap;
            flex-shrink: 0;
        }
        .pm-btn-outline:hover {
            background: #F8FAFC;
            border-color: #98A2B3;
        }

        /* ── Divider ── */
        .pm-divider {
            height: 1px;
            background: var(--pm-divider);
            margin: 20px 0;
            border: none;
        }

        /* ── Edit State Form (PayMongo Exact Styling) ── */
        .pm-row-edit {
            margin-top: 4px;
        }

        .pm-form-grid-2 {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 20px;
            margin-bottom: 10px;
            max-width: 680px;
        }

        .pm-input-group {
            display: flex;
            flex-direction: column;
            gap: 6px;
        }

        .pm-input-label {
            font-size: 13px;
            font-weight: 600;
            color: #1E293B;
        }

        .pm-input {
            height: 44px;
            border: 1.5px solid var(--pm-teal-primary);
            border-radius: 8px;
            padding: 0 14px;
            font-size: 14px;
            color: #0F172A;
            background: #FFFFFF;
            font-family: inherit;
            width: 100%;
            box-sizing: border-box;
            outline: none;
            transition: border-color 0.15s, box-shadow 0.15s;
        }
        .pm-input:focus {
            border-color: #003B36;
            box-shadow: 0 0 0 3px rgba(32, 92, 87, 0.15);
        }

        .pm-field-help {
            font-size: 13px;
            color: var(--pm-text-muted);
            margin: 10px 0 16px 0;
        }

        .pm-form-actions {
            display: flex;
            align-items: center;
            gap: 8px;
        }

        .pm-btn-primary {
            background: var(--pm-teal-btn);
            color: #FFFFFF;
            border: none;
            border-radius: 6px;
            padding: 8px 22px;
            font-size: 13.5px;
            font-weight: 500;
            cursor: pointer;
            transition: background 0.15s ease;
        }
        .pm-btn-primary:hover {
            background: var(--pm-teal-btn-hover);
        }

        .pm-btn-cancel {
            background: transparent;
            color: #334155;
            border: none;
            padding: 8px 16px;
            font-size: 13.5px;
            font-weight: 500;
            cursor: pointer;
            transition: color 0.15s;
        }
        .pm-btn-cancel:hover {
            color: #0F172A;
            text-decoration: underline;
        }

        /* ── Alerts ── */
        .pm-alert {
            padding: 12px 18px;
            border-radius: 8px;
            font-size: 13.5px;
            font-weight: 500;
            margin-bottom: 24px;
            display: flex;
            align-items: center;
            gap: 10px;
        }
        .pm-alert-success {
            background: #ECFDF5;
            color: #065F46;
            border: 1px solid #A7F3D0;
        }
        .pm-alert-error {
            background: #FEF2F2;
            color: #991B1B;
            border: 1px solid #FECACA;
        }

        /* ── Toast Notification ── */
        .pm-toast {
            position: fixed;
            top: 24px;
            right: 28px;
            background: #003B36;
            color: #FFFFFF;
            padding: 12px 22px;
            border-radius: 8px;
            font-size: 13.5px;
            font-weight: 500;
            box-shadow: 0 8px 24px rgba(0, 59, 54, 0.25);
            z-index: 10000;
            opacity: 0;
            transform: translateY(-12px);
            transition: all 0.25s cubic-bezier(0.16, 1, 0.3, 1);
            pointer-events: none;
            display: flex;
            align-items: center;
            gap: 8px;
        }
        .pm-toast.show {
            opacity: 1;
            transform: translateY(0);
        }

        /* ── History Table ── */
        .pm-table {
            width: 100%;
            border-collapse: collapse;
            font-size: 13.5px;
        }
        .pm-table th {
            text-align: left;
            padding: 10px 14px;
            border-bottom: 1px solid var(--pm-border);
            color: var(--pm-text-muted);
            font-weight: 600;
            font-size: 12px;
            text-transform: uppercase;
            letter-spacing: 0.04em;
        }
        .pm-table td {
            padding: 12px 14px;
            border-bottom: 1px solid var(--pm-divider);
            color: #1E293B;
        }

        .pm-card-table {
            padding: 0 !important;
            overflow-x: auto;
            -webkit-overflow-scrolling: touch;
        }

        @media (max-width: 768px) {
            .pm-settings-container { padding: 0 0 40px; }
            .pm-form-grid-2 { grid-template-columns: 1fr; }
            .pm-row-display { flex-direction: column; align-items: flex-start; gap: 12px; }
            .pm-btn-outline { width: 100%; text-align: center; }
            .pm-card { padding: 20px 18px; }
        }
    </style>
</head>
<body>
<div class="admin-layout">
    <?php include __DIR__ . '/sidebar.php'; ?>

    <main class="admin-content" id="admin-main">
        <div class="pm-settings-container">

            <!-- ── RESERVA Standard Heading ── -->
            <header class="admin-page-heading" style="margin-bottom: 20px;">
                <div>
                    <div class="admin-eyebrow" style="color: #C8A951 !important;">SYSTEM SETTINGS</div>
                    <h1>Settings</h1>
                </div>
            </header>

            <!-- ── Horizontal Nav Tabs ── -->
            <nav class="pm-tabs-strip" aria-label="Settings navigation">
                <?php foreach ($sections as $secKey => $secLabel): ?>
                    <a href="settings.php?section=<?= urlencode($secKey) ?>" 
                       class="pm-tab-link <?= $section === $secKey ? 'active' : '' ?>">
                        <?= s($secLabel) ?>
                    </a>
                <?php endforeach; ?>
            </nav>

            <!-- ── Notice / Error Banners ── -->
            <?php if ($notice): ?>
                <div class="pm-alert pm-alert-success" role="status">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="20 6 9 17 4 12"/></svg>
                    <?= s($notice) ?>
                </div>
            <?php endif; ?>
            <?php if ($error): ?>
                <div class="pm-alert pm-alert-error" role="alert">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
                    <?= s($error) ?>
                </div>
            <?php endif; ?>

            <!-- ============================================================== -->
            <!-- ── TAB 1: PROFILE / PERSONAL ── -->
            <!-- ============================================================== -->
            <?php if ($section === 'personal'): ?>
                <h2 class="pm-header-title">Profile</h2>
                <p class="pm-header-subtitle">Manage your personal settings and security preferences.</p>

                <?php if (defined('PILOT_TESTING_LOCK') && PILOT_TESTING_LOCK): ?>
                    <div class="pm-alert" style="background:#FFFBEB; border:1px solid #FDE68A; border-left:4px solid #D97706; color:#92400E; display:flex; align-items:flex-start; gap:12px; margin-bottom:20px; padding:14px 18px; border-radius:8px;">
                        <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="#D97706" stroke-width="2" style="flex-shrink:0; margin-top:2px;"><rect x="3" y="11" width="18" height="11" rx="2" ry="2"></rect><path d="M7 11V7a5 5 0 0 1 10 0v4"></path></svg>
                        <div>
                            <strong id="pilotLockNotice" style="display:block; font-size:0.95rem; margin-bottom:2px;">Pilot Testing Protection Active</strong>
                            <span style="font-size:0.875rem; color:#B45309; line-height:1.45;">Administrator identity, email, and password changes are temporarily locked to prevent lockout during evaluation. (Toggle <code>PILOT_TESTING_LOCK</code> in <code>config/db.php</code>).</span>
                        </div>
                    </div>
                <?php endif; ?>

                <div class="pm-section-label">PERSONAL INFORMATION</div>
                <div data-admin-enter class="pm-card">

                    <!-- Name Row (Starts in normal display mode, expands on Edit click) -->
                    <div class="pm-row" id="row-name">
                        <div class="pm-row-display" id="display-name">
                            <div class="pm-row-info">
                                <div class="pm-field-label">Name</div>
                                <div class="pm-field-desc" id="desc-name"><?= s($fullName ?: 'Administrator') ?> &middot; Used on receipts, payouts, and contact verification.</div>
                            </div>
                            <button type="button" class="pm-btn-outline" onclick="openEdit('name')" <?= defined('PILOT_TESTING_LOCK') && PILOT_TESTING_LOCK ? 'disabled aria-describedby="pilotLockNotice"' : '' ?>>Edit</button>
                        </div>

                        <div class="pm-row-edit" id="edit-name" style="display: none;">
                            <form method="post" action="settings.php?section=personal" onsubmit="handleAjaxSubmit(event, 'name')">
                                <input type="hidden" name="csrf" value="<?= s($csrf) ?>">
                                <input type="hidden" name="action" value="update_name">
                                <div class="pm-form-grid-2">
                                    <div class="pm-input-group">
                                        <label class="pm-input-label" for="first_name">First name</label>
                                        <input type="text" id="first_name" name="first_name" class="pm-input" value="<?= s($firstName) ?>" required>
                                    </div>
                                    <div class="pm-input-group">
                                        <label class="pm-input-label" for="last_name">Last name</label>
                                        <input type="text" id="last_name" name="last_name" class="pm-input" value="<?= s($lastName) ?>">
                                    </div>
                                </div>
                                <p class="pm-field-help">Used on receipts, payouts, and contact verification.</p>
                                <div class="pm-form-actions">
                                    <button type="submit" class="pm-btn-primary">Save</button>
                                    <button type="button" class="pm-btn-cancel" onclick="closeEdit('name')">Cancel</button>
                                </div>
                            </form>
                        </div>
                    </div>

                    <div class="pm-divider"></div>

                    <!-- Email Address Row -->
                    <div class="pm-row" id="row-email">
                        <div class="pm-row-display" id="display-email">
                            <div class="pm-row-info">
                                <div class="pm-field-label">Email address</div>
                                <div class="pm-field-desc" id="desc-email"><?= s($user['email'] ?? 'reservahotel.bookings@gmail.com') ?> &middot; Used to log in and receive account notifications.</div>
                            </div>
                            <button type="button" class="pm-btn-outline" onclick="openEdit('email')" <?= defined('PILOT_TESTING_LOCK') && PILOT_TESTING_LOCK ? 'disabled aria-describedby="pilotLockNotice"' : '' ?>>Edit</button>
                        </div>

                        <div class="pm-row-edit" id="edit-email" style="display: none;">
                            <form method="post" action="settings.php?section=personal" onsubmit="handleAjaxSubmit(event, 'email')">
                                <input type="hidden" name="csrf" value="<?= s($csrf) ?>">
                                <input type="hidden" name="action" value="update_email">
                                <div class="pm-input-group" style="max-width: 480px;">
                                    <label class="pm-input-label" for="email">Email address</label>
                                    <input type="email" id="email" name="email" class="pm-input" value="<?= s($user['email'] ?? 'reservahotel.bookings@gmail.com') ?>" required>
                                </div>
                                <p class="pm-field-help">Used to log in and receive account notifications.</p>
                                <div class="pm-form-actions">
                                    <button type="submit" class="pm-btn-primary">Save</button>
                                    <button type="button" class="pm-btn-cancel" onclick="closeEdit('email')">Cancel</button>
                                </div>
                            </form>
                        </div>
                    </div>

                    <div class="pm-divider"></div>

                    <!-- Mobile Number Row -->
                    <div class="pm-row" id="row-phone">
                        <div class="pm-row-display" id="display-phone">
                            <div class="pm-row-info">
                                <div class="pm-field-label">Mobile number</div>
                                <div class="pm-field-desc" id="desc-phone"><?= s($user['phone'] ?: '09123421412') ?> &middot; Used for contact verification.</div>
                            </div>
                            <button type="button" class="pm-btn-outline" onclick="openEdit('phone')" <?= defined('PILOT_TESTING_LOCK') && PILOT_TESTING_LOCK ? 'disabled aria-describedby="pilotLockNotice"' : '' ?>>Edit</button>
                        </div>

                        <div class="pm-row-edit" id="edit-phone" style="display: none;">
                            <form method="post" action="settings.php?section=personal" onsubmit="handleAjaxSubmit(event, 'phone')">
                                <input type="hidden" name="csrf" value="<?= s($csrf) ?>">
                                <input type="hidden" name="action" value="update_phone">
                                <div class="pm-input-group" style="max-width: 480px;">
                                    <label class="pm-input-label" for="phone">Mobile number</label>
                                    <input type="tel" id="phone" name="phone" class="pm-input" value="<?= s($user['phone'] ?: '09123421412') ?>" placeholder="09...">
                                </div>
                                <p class="pm-field-help">Used for contact verification.</p>
                                <div class="pm-form-actions">
                                    <button type="submit" class="pm-btn-primary">Save</button>
                                    <button type="button" class="pm-btn-cancel" onclick="closeEdit('phone')">Cancel</button>
                                </div>
                            </form>
                        </div>
                    </div>

                </div>

                <div data-admin-enter class="pm-card"><h3>Account security</h3><p class="pm-field-desc">Manage your password, Security PIN and recent sign-ins in one place.</p><a class="admin-primary" href="settings.php?section=security">Open Security settings</a></div>

            <?php elseif ($section === 'appearance'): ?>
                <h2 class="pm-header-title">Appearance</h2>
                <p class="pm-header-subtitle">Choose how your admin panel looks. System follows your device.</p>
                <div data-admin-enter class="pm-card">
                    <fieldset class="admin-theme-options"><legend class="pm-input-label">Admin theme</legend>
                        <?php foreach(['light'=>['Light','Bright surfaces'], 'dark'=>['Dark','Dim surfaces'], 'system'=>['System','Follow this device']] as $value=>$labels): ?>
                        <label class="admin-theme-choice"><input type="radio" name="theme_pref" value="<?= $value ?>" <?= ($user['theme_pref']??'light')===$value?'checked':'' ?>><span><strong><?= $labels[0] ?></strong><small><?= $labels[1] ?></small></span></label>
                        <?php endforeach; ?>
                    </fieldset>
                    <p class="pm-field-help" id="adminThemeStatus" role="status">Changes save automatically to your admin account.</p>
                </div>

            <!-- Property settings -->
            <?php elseif ($section === 'hotel'): ?>
                <h2 class="pm-header-title">Hotel Information</h2>
                <p class="pm-header-subtitle">Manage your public property details, guest contact information, and address.</p>

                <div class="pm-section-label">PROPERTY DETAILS</div>
                <div data-admin-enter class="pm-card">

                    <?php
                    $hotelFields = [
                        'hotel_name' => [
                            'label' => 'Hotel name',
                            'desc'  => 'Official property name printed on guest invoices and confirmations.',
                            'type'  => 'text',
                            'help'  => 'Used on booking receipts, email confirmations, and guest registration.'
                        ],
                        'hotel_email' => [
                            'label' => 'Hotel email',
                            'desc'  => 'Public contact and reservation inquiry email address.',
                            'type'  => 'email',
                            'help'  => 'Sent as the official reply-to address on guest notification emails.'
                        ],
                        'hotel_phone' => [
                            'label' => 'Contact phone',
                            'desc'  => 'Front desk phone line provided to guests.',
                            'type'  => 'tel',
                            'help'  => 'Direct telephone line for guest inquiries and check-in support.'
                        ],
                        'hotel_address' => [
                            'label' => 'Physical address',
                            'desc'  => 'Physical hotel address printed on guest receipts and invoices.',
                            'type'  => 'text',
                            'help'  => 'Street address, city, and province for directions and legal receipts.'
                        ]
                    ];
                    $idx = 0;
                    foreach ($hotelFields as $key => $f):
                        $val = $settings[$key] ?? '';
                        if ($idx++ > 0) echo '<div class="pm-divider"></div>';
                    ?>
                        <div class="pm-row" id="row-<?= s($key) ?>">
                            <div class="pm-row-display" id="display-<?= s($key) ?>">
                                <div class="pm-row-info">
                                    <div class="pm-field-label"><?= s($f['label']) ?></div>
                                    <div class="pm-field-desc" id="desc-<?= s($key) ?>"><?= s($val ?: 'Not configured') ?> &middot; <?= s($f['desc']) ?></div>
                                </div>
                                <button type="button" class="pm-btn-outline" onclick="openEdit('<?= s($key) ?>')">Edit</button>
                            </div>

                            <div class="pm-row-edit" id="edit-<?= s($key) ?>" style="display: none;">
                                <form method="post" action="settings.php?section=hotel" onsubmit="handleAjaxSettingSubmit(event, '<?= s($key) ?>')">
                                    <input type="hidden" name="csrf" value="<?= s($csrf) ?>">
                                    <input type="hidden" name="action" value="update_setting">
                                    <input type="hidden" name="setting_key" value="<?= s($key) ?>">
                                    <div class="pm-input-group" style="max-width: 520px;">
                                        <label class="pm-input-label" for="inp-<?= s($key) ?>"><?= s($f['label']) ?></label>
                                        <input type="<?= s($f['type']) ?>" id="inp-<?= s($key) ?>" name="setting_value" class="pm-input" value="<?= s($val) ?>" required>
                                    </div>
                                    <p class="pm-field-help"><?= s($f['help']) ?></p>
                                    <div class="pm-form-actions">
                                        <button type="submit" class="pm-btn-primary">Save</button>
                                        <button type="button" class="pm-btn-cancel" onclick="closeEdit('<?= s($key) ?>')">Cancel</button>
                                    </div>
                                </form>
                            </div>
                        </div>
                    <?php endforeach; ?>

                </div>

            <!-- ============================================================== -->
            <!-- ── TAB 3: STAY POLICIES ── -->
            <!-- ============================================================== -->
            <?php elseif ($section === 'policies'): ?>
                <h2 class="pm-header-title">Stay Policies</h2>
                <p class="pm-header-subtitle">Configure arrival, departure, operational times, and cancellation rules.</p>

                <?php stayHourlyPanel($pdo, $csrf); ?>

                <div class="pm-section-label">CHECK-IN &amp; CHECK-OUT</div>
                <div data-admin-enter class="pm-card">

                    <?php
                    $policyFields = [
                        'cleaning_minutes' => ['label'=>'Cleaning interval (minutes)', 'desc'=>'Reserved after checkout; housekeeping must also mark the room clean.', 'type'=>'number', 'help'=>'Default: 30 minutes. Applies to new bookings.'],
                        'checkin_time' => [
                            'label' => 'Check-in time',
                            'desc'  => 'Standard arrival check-in time for incoming guests.',
                            'type'  => 'time',
                            'help'  => 'Guests arriving before this time may be subject to early check-in fees.'
                        ],
                        'checkout_time' => [
                            'label' => 'Check-out time',
                            'desc'  => 'Standard departure check-out deadline.',
                            'type'  => 'time',
                            'help'  => 'Late check-out after this time requires front desk authorization.'
                        ],
                        'cancel_policy_hours' => [
                            'label' => 'Free cancellation notice',
                            'desc'  => 'Hours prior to check-in that a guest can cancel with an automatic refund.',
                            'type'  => 'number',
                            'help'  => 'Cancellations before this window are eligible for full automatic refund.'
                        ],
                        'timezone' => [
                            'label' => 'Property timezone',
                            'desc'  => 'Local timezone for booking availability and midnight turnovers.',
                            'type'  => 'text',
                            'help'  => 'Standard IANA timezone identifier, e.g., Asia/Manila.'
                        ],
                        'reservation_prefix' => [
                            'label' => 'Booking reference prefix',
                            'desc'  => 'Code prepended to guest reservation confirmation numbers.',
                            'type'  => 'text',
                            'help'  => 'e.g., RES- generates numbers like RES-2026-001.'
                        ]
                    ];
                    $idx = 0;
                    foreach ($policyFields as $key => $f):
                        $val = $settings[$key] ?? '';
                        if ($idx++ > 0) echo '<div class="pm-divider"></div>';
                    ?>
                        <div class="pm-row" id="row-<?= s($key) ?>">
                            <div class="pm-row-display" id="display-<?= s($key) ?>">
                                <div class="pm-row-info">
                                    <div class="pm-field-label"><?= s($f['label']) ?></div>
                                    <div class="pm-field-desc" id="desc-<?= s($key) ?>"><?= s($val ?: 'Not configured') ?> &middot; <?= s($f['desc']) ?></div>
                                </div>
                                <button type="button" class="pm-btn-outline" onclick="openEdit('<?= s($key) ?>')">Edit</button>
                            </div>

                            <div class="pm-row-edit" id="edit-<?= s($key) ?>" style="display: none;">
                                <form method="post" action="settings.php?section=policies" onsubmit="handleAjaxSettingSubmit(event, '<?= s($key) ?>')">
                                    <input type="hidden" name="csrf" value="<?= s($csrf) ?>">
                                    <input type="hidden" name="action" value="update_setting">
                                    <input type="hidden" name="setting_key" value="<?= s($key) ?>">
                                    <div class="pm-input-group" style="max-width: 420px;">
                                        <label class="pm-input-label" for="inp-<?= s($key) ?>"><?= s($f['label']) ?></label>
                                        <input type="<?= s($f['type']) ?>" id="inp-<?= s($key) ?>" name="setting_value" class="pm-input" value="<?= s($val) ?>" required>
                                    </div>
                                    <p class="pm-field-help"><?= s($f['help']) ?></p>
                                    <div class="pm-form-actions">
                                        <button type="submit" class="pm-btn-primary">Save</button>
                                        <button type="button" class="pm-btn-cancel" onclick="closeEdit('<?= s($key) ?>')">Cancel</button>
                                    </div>
                                </form>
                            </div>
                        </div>
                    <?php endforeach; ?>

                </div>

            <!-- ============================================================== -->
            <!-- ── TAB 4: PAYMENTS & BILLING ── -->
            <!-- ============================================================== -->
            <?php elseif ($section === 'payments'): ?>
                <h2 class="pm-header-title">Payments &amp; Billing</h2>
                <p class="pm-header-subtitle">Manage checkout currencies, Value Added Tax (VAT), and deposit requirements.</p>

                <div class="pm-section-label">FINANCIAL CONFIGURATION</div>
                <div data-admin-enter class="pm-card">

                    <?php
                    $payFields = [
                        'tax_rate' => [
                            'label' => 'VAT / Tax rate (%)',
                            'desc'  => 'Standard tax rate calculated on room reservations.',
                            'type'  => 'number',
                            'help'  => 'e.g. 12 for 12% Philippine Value Added Tax.'
                        ],
                        'deposit_percent' => [
                            'label' => 'Required booking deposit (%)',
                            'desc'  => 'Minimum deposit percentage required to secure booking.',
                            'type'  => 'number',
                            'help'  => 'e.g. 50 for a 50% deposit required at checkout.'
                        ],
                        'invoice_prefix' => [
                            'label' => 'Official invoice prefix',
                            'desc'  => 'Prefix code printed on guest receipts and invoices.',
                            'type'  => 'text',
                            'help'  => 'e.g. INV- produces invoice numbers like INV-0042.'
                        ],
                        'payment_gateway' => [
                            'label' => 'Payment gateway',
                            'desc'  => 'Active payment gateway integration.',
                            'type'  => 'text',
                            'help'  => 'PayMongo API processes QRPh, GCash, Maya, and credit/debit cards.'
                        ],
                        'refund_processing' => [
                            'label' => 'Refund policy review',
                            'desc'  => 'Front desk authorization requirement for guest refunds.',
                            'type'  => 'text',
                            'help'  => 'Manual review ensures all cancellations are reviewed before disbursement.'
                        ]
                    ];
                    $idx = 0;
                    foreach ($payFields as $key => $f):
                        $val = $settings[$key] ?? '';
                        if ($idx++ > 0) echo '<div class="pm-divider"></div>';
                    ?>
                        <div class="pm-row" id="row-<?= s($key) ?>">
                            <div class="pm-row-display" id="display-<?= s($key) ?>">
                                <div class="pm-row-info">
                                    <div class="pm-field-label"><?= s($f['label']) ?></div>
                                    <div class="pm-field-desc" id="desc-<?= s($key) ?>"><?= s($val ?: 'Not configured') ?> &middot; <?= s($f['desc']) ?></div>
                                </div>
                                <button type="button" class="pm-btn-outline" onclick="openEdit('<?= s($key) ?>')">Edit</button>
                            </div>

                            <div class="pm-row-edit" id="edit-<?= s($key) ?>" style="display: none;">
                                <form method="post" action="settings.php?section=payments" onsubmit="handleAjaxSettingSubmit(event, '<?= s($key) ?>')">
                                    <input type="hidden" name="csrf" value="<?= s($csrf) ?>">
                                    <input type="hidden" name="action" value="update_setting">
                                    <input type="hidden" name="setting_key" value="<?= s($key) ?>">
                                    <div class="pm-input-group" style="max-width: 420px;">
                                        <label class="pm-input-label" for="inp-<?= s($key) ?>"><?= s($f['label']) ?></label>
                                        <input type="<?= s($f['type']) ?>" id="inp-<?= s($key) ?>" name="setting_value" class="pm-input" value="<?= s($val) ?>" required>
                                    </div>
                                    <p class="pm-field-help"><?= s($f['help']) ?></p>
                                    <div class="pm-form-actions">
                                        <button type="submit" class="pm-btn-primary">Save</button>
                                        <button type="button" class="pm-btn-cancel" onclick="closeEdit('<?= s($key) ?>')">Cancel</button>
                                    </div>
                                </form>
                            </div>
                        </div>
                    <?php endforeach; ?>

                </div>

            <!-- ============================================================== -->
            <!-- ── TAB 5: SECURITY ── -->
            <!-- ============================================================== -->
            <?php elseif ($section === 'security'): ?>
                <h2 class="pm-header-title">Security</h2>
                <p class="pm-header-subtitle">Manage administrative login protection, Security PIN, and active sessions.</p>

                <?php if (defined('PILOT_TESTING_LOCK') && PILOT_TESTING_LOCK): ?>
                    <div class="pm-alert" style="background:#FFFBEB; border:1px solid #FDE68A; border-left:4px solid #D97706; color:#92400E; display:flex; align-items:flex-start; gap:12px; margin-bottom:20px; padding:14px 18px; border-radius:8px;">
                        <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="#D97706" stroke-width="2" style="flex-shrink:0; margin-top:2px;"><rect x="3" y="11" width="18" height="11" rx="2" ry="2"></rect><path d="M7 11V7a5 5 0 0 1 10 0v4"></path></svg>
                        <div>
                            <strong id="pilotLockNotice" style="display:block; font-size:0.95rem; margin-bottom:2px;">Pilot Testing Protection Active</strong>
                            <span style="font-size:0.875rem; color:#B45309; line-height:1.45;">Administrator identity, email, and password changes are temporarily locked to prevent lockout during evaluation. (Toggle <code>PILOT_TESTING_LOCK</code> in <code>config/db.php</code>).</span>
                        </div>
                    </div>
                <?php endif; ?>

                <div class="pm-section-label">ACCESS CONTROL</div>
                <div data-admin-enter class="pm-card">
                    <!-- Password -->
                    <div class="pm-row" id="row-password-sec">
                        <div class="pm-row-display" id="display-password-sec">
                            <div class="pm-row-info">
                                <div class="pm-field-label">Account password</div>
                                <div class="pm-field-desc">Keep your password secure at all times.</div>
                            </div>
                            <button type="button" class="pm-btn-outline" onclick="openEdit('password-sec')" <?= defined('PILOT_TESTING_LOCK') && PILOT_TESTING_LOCK ? 'disabled aria-describedby="pilotLockNotice"' : '' ?>>Change password</button>
                        </div>

                        <div class="pm-row-edit" id="edit-password-sec" style="display: none;">
                            <form method="post" action="settings.php?section=security" onsubmit="handleAjaxSubmit(event, 'password-sec')">
                                <input type="hidden" name="csrf" value="<?= s($csrf) ?>">
                                <input type="hidden" name="action" value="update_password">
                                <div style="display: grid; grid-template-columns: 1fr; gap: 14px; max-width: 480px;">
                                    <div class="pm-input-group">
                                        <label class="pm-input-label" for="current_password_sec">Current password</label>
                                        <input type="password" id="current_password_sec" name="current_password" class="pm-input" required autocomplete="current-password">
                                    </div>
                                    <div class="pm-input-group">
                                        <label class="pm-input-label" for="new_password_sec">New password</label>
                                        <input type="password" id="new_password_sec" name="new_password" class="pm-input" minlength="8" maxlength="72" required autocomplete="new-password">
                                    </div>
                                    <div class="pm-input-group">
                                        <label class="pm-input-label" for="confirm_password_sec">Confirm new password</label>
                                        <input type="password" id="confirm_password_sec" name="confirm_password" class="pm-input" minlength="8" maxlength="72" required autocomplete="new-password">
                                    </div>
                                </div>
                                <p class="pm-field-help">Use at least 8 characters with numbers and letters.</p>
                                <div class="pm-form-actions">
                                    <button type="submit" class="pm-btn-primary">Save</button>
                                    <button type="button" class="pm-btn-cancel" onclick="closeEdit('password-sec')">Cancel</button>
                                </div>
                            </form>
                        </div>
                    </div>

                    <div class="pm-divider"></div>

                    <!-- Security PIN -->
                    <div class="pm-row" id="row-pin-sec">
                        <div class="pm-row-display" id="display-pin-sec">
                            <div class="pm-row-info">
                                <div class="pm-field-label">Admin Security PIN</div>
                                <div class="pm-field-desc">Personal 6-digit authorization PIN for sensitive administrative actions.</div>
                            </div>
                            <button type="button" class="pm-btn-outline" onclick="openEdit('pin-sec')" <?= defined('PILOT_TESTING_LOCK') && PILOT_TESTING_LOCK ? 'disabled aria-describedby="pilotLockNotice"' : '' ?>>
                                <?= $hasPin ? 'Change PIN' : 'Set up PIN' ?>
                            </button>
                        </div>

                        <div class="pm-row-edit" id="edit-pin-sec" style="display: none;">
                            <form method="post" action="settings.php?section=security" onsubmit="handleAjaxSubmit(event, 'pin-sec')">
                                <input type="hidden" name="csrf" value="<?= s($csrf) ?>">
                                <input type="hidden" name="action" value="update_pin">
                                <div style="display: grid; grid-template-columns: 1fr; gap: 14px; max-width: 480px;">
                                    <div class="pm-input-group">
                                        <label class="pm-input-label" for="current_password_pin_sec">Account password</label>
                                        <input type="password" id="current_password_pin_sec" name="current_password" class="pm-input" required autocomplete="current-password">
                                    </div>
                                    <div class="pm-input-group">
                                        <label class="pm-input-label" for="new_pin_sec">New 6-digit PIN</label>
                                        <input type="password" id="new_pin_sec" name="new_pin" class="pm-input" pattern="[0-9]{6}" minlength="6" maxlength="6" inputmode="numeric" placeholder="6-digit PIN" required>
                                    </div>
                                    <div class="pm-input-group">
                                        <label class="pm-input-label" for="confirm_pin_sec">Confirm 6-digit PIN</label>
                                        <input type="password" id="confirm_pin_sec" name="confirm_pin" class="pm-input" pattern="[0-9]{6}" minlength="6" maxlength="6" inputmode="numeric" placeholder="Confirm 6-digit PIN" required>
                                    </div>
                                </div>
                                <p class="pm-field-help">Your 6-digit PIN provides extra security for admin actions.</p>
                                <div class="pm-form-actions">
                                    <button type="submit" class="pm-btn-primary">Save</button>
                                    <button type="button" class="pm-btn-cancel" onclick="closeEdit('pin-sec')">Cancel</button>
                                </div>
                            </form>
                        </div>
                    </div>
                </div>

                <div class="pm-section-label">RECENT SIGN-INS</div>
                <div data-admin-enter class="pm-card pm-card-table" style="padding: 16px 20px;">
                    <?php
                    $logins = $pdo->prepare("SELECT * FROM reserva_login_history WHERE user_id = ? ORDER BY login_time DESC LIMIT 6");
                    $logins->execute([$id]);
                    $loginRows = $logins->fetchAll(PDO::FETCH_ASSOC);
                    ?>
                    <table class="pm-table">
                        <thead>
                            <tr>
                                <th>Time</th>
                                <th>Device / Browser</th>
                                <th>OS</th>
                                <th>IP Address</th>
                                <th>Status</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($loginRows)): ?>
                                <tr><td colspan="5" style="text-align: center; color: var(--pm-text-muted); padding: 24px;">No recent sign-in history logged.</td></tr>
                            <?php else: ?>
                                <?php foreach ($loginRows as $lr): ?>
                                    <tr>
                                        <td><?= s($lr['login_time']) ?></td>
                                        <td><?= s(($lr['device'] ?? 'Desktop') . ' &middot; ' . ($lr['browser'] ?? 'Browser')) ?></td>
                                        <td><?= s($lr['os'] ?? 'Windows') ?></td>
                                        <td><code><?= s($lr['ip_address'] ?? '127.0.0.1') ?></code></td>
                                        <td><span style="color:#059669; font-weight:600;"><?= s(ucfirst($lr['status'] ?? 'Success')) ?></span></td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>

            <!-- ============================================================== -->
            <!-- ── TAB 6: CHANGE HISTORY ── -->
            <!-- ============================================================== -->
            <?php elseif ($section === 'history'): ?>
                <h2 class="pm-header-title">Change History</h2>
                <p class="pm-header-subtitle">Audit trail of system settings updates and security events.</p>

                <div class="pm-section-label">AUDIT TRAIL</div>
                <div data-admin-enter class="pm-card pm-card-table" style="padding: 16px 20px;">
                    <?php
                    $audits = $pdo->query("SELECT a.*, u.name as admin_name FROM reserva_admin_audit a LEFT JOIN reserva_users u ON a.user_id = u.id ORDER BY a.id DESC LIMIT 20")->fetchAll(PDO::FETCH_ASSOC);
                    ?>
                    <table class="pm-table">
                        <thead>
                            <tr>
                                <th>Timestamp</th>
                                <th>Administrator</th>
                                <th>Event</th>
                                <th>Details</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($audits)): ?>
                                <tr><td colspan="4" style="text-align: center; color: var(--pm-text-muted); padding: 24px;">No configuration audit records logged yet.</td></tr>
                            <?php else: ?>
                                <?php foreach ($audits as $au): ?>
                                    <tr>
                                        <td><?= s($au['created_at']) ?></td>
                                        <td><strong><?= s($au['admin_name'] ?: 'Administrator') ?></strong></td>
                                        <td><?= s(ucwords(str_replace('_', ' ', $au['event']))) ?></td>
                                        <td><code><?= s($au['changes_json'] ?? '') ?></code></td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>

            <?php endif; ?>

        </div>
    </main>

    <!-- ── Toast Notification Container ── -->
    <div class="pm-toast" id="pmToast">
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="20 6 9 17 4 12"/></svg>
        <span id="pmToastText">Setting saved successfully.</span>
    </div>
</div>

<!-- API-driven controls removed from this copy. -->
</body>
</html>
