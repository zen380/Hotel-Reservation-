<?php
require_once '../config/db.php';
require_once '../includes/auth.php';
requireLogin();
redirectAdminProfileEdits($pdo);

$msg = '';
$msgType = '';

// Fetch full user data
$stmt = $pdo->prepare("SELECT * FROM reserva_users WHERE id = ?");
$stmt->execute([$_SESSION['user_id']]);
$user = $stmt->fetch();

$_SESSION['account_delete_token'] ??= bin2hex(random_bytes(24));
$deleteError = ''; 
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_account'])) {
    try {
        if (!hash_equals($_SESSION['account_delete_token'], (string)($_POST['delete_token'] ?? ''))) throw new InvalidArgumentException('This confirmation has expired. Reload the page and try again.');
        $deletedUserId = (int)$_SESSION['user_id'];
        $avatar = deleteGuestAccount($pdo, $deletedUserId, (string)($_POST['delete_confirmation'] ?? ''), (string)($_POST['delete_password'] ?? ''));
        accountRemoveLocalAvatar($avatar, $deletedUserId);
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $cookie = session_get_cookie_params();
            setcookie(session_name(), '', ['expires' => time() - 3600, 'path' => $cookie['path'], 'domain' => $cookie['domain'], 'secure' => $cookie['secure'], 'httponly' => $cookie['httponly'], 'samesite' => $cookie['samesite'] ?? 'Lax']);
        }
        session_destroy();
        header('Location: ../login.php?msg=' . urlencode('Your account has been deleted. Your profile and sign-in access have been removed.'));
        exit;
    } catch (Throwable $error) {
        $deleteError = $error instanceof InvalidArgumentException ? $error->getMessage() : 'Your account could not be deleted. Please try again or contact the hotel.';
        if (!$error instanceof InvalidArgumentException) error_log('Account deletion failed: ' . $error->getMessage());
    }
}
// Save the complete form together. Selecting a photo only previews it.
$_SESSION['guest_profile_token'] ??= bin2hex(random_bytes(24));
$profileErrorSection = 'personal';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_profile'])) {
    $uploadedPath = null;
    try {
        if (!hash_equals($_SESSION['guest_profile_token'], (string)($_POST['profile_token'] ?? ''))) throw new InvalidArgumentException('Please reload this page before saving.');
        $name = trim((string)($_POST['name'] ?? ''));
        if ($name === '') throw new InvalidArgumentException('Please enter your full name.');
        $currentPassword = (string)($_POST['current_password'] ?? '');
        $newPassword = (string)($_POST['new_password'] ?? '');
        if ($newPassword !== '' && $currentPassword === '') {
            $profileErrorSection = 'security';
            throw new InvalidArgumentException('Enter your current password to change your password.');
        }
        if ($currentPassword !== '' && !password_verify($currentPassword, $user['password'])) {
            $profileErrorSection = 'security';
            throw new InvalidArgumentException('Current password is incorrect.');
        }
        $avatar = $user['avatar'];
        $upload = $_FILES['avatar'] ?? null;
        if ($upload && $upload['error'] !== UPLOAD_ERR_NO_FILE) {
            if ($upload['error'] !== UPLOAD_ERR_OK || $upload['size'] > 5 * 1024 * 1024) throw new InvalidArgumentException('Choose a JPG, PNG or WebP photo up to 5 MB.');
            $mime = (new finfo(FILEINFO_MIME_TYPE))->file($upload['tmp_name']);
            $ext = ['image/jpeg'=>'jpg', 'image/png'=>'png', 'image/webp'=>'webp'][$mime] ?? null;
            if (!$ext || !getimagesize($upload['tmp_name'])) throw new InvalidArgumentException('Choose a valid JPG, PNG or WebP photo.');
            $uploadDir = __DIR__ . '/../assets/uploads/';
            if (!is_dir($uploadDir)) mkdir($uploadDir, 0755, true);
            $avatar = 'avatar_' . (int)$_SESSION['user_id'] . '_' . bin2hex(random_bytes(8)) . '.' . $ext;
            $uploadedPath = $uploadDir . $avatar;
            if (!move_uploaded_file($upload['tmp_name'], $uploadedPath)) throw new RuntimeException('Photo upload failed');
        }
        $pdo->beginTransaction();
        accountLockActiveUser($pdo, (int)$_SESSION['user_id']);
        $pdo->prepare("UPDATE reserva_users SET name=?, phone=?, birthday=?, country=?, address=?, promo_emails=?, booking_reminders=?, email_receipts=?, avatar=?, password=? WHERE id=?")
            ->execute([$name, trim((string)($_POST['phone'] ?? '')), ($_POST['birthday'] ?? '') ?: null, trim((string)($_POST['country'] ?? '')), trim((string)($_POST['address'] ?? '')), isset($_POST['promo_emails']) ? 1 : 0, isset($_POST['booking_reminders']) ? 1 : 0, isset($_POST['email_receipts']) ? 1 : 0, $avatar, $newPassword !== '' ? password_hash($newPassword, PASSWORD_DEFAULT) : $user['password'], $_SESSION['user_id']]);
        $pdo->commit();
        $_SESSION['name'] = $name;
        $_SESSION['avatar'] = $avatar;
        header('Location: profile.php?saved=1');
        exit;
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        if ($uploadedPath && is_file($uploadedPath)) unlink($uploadedPath);
        $msg = $error instanceof InvalidArgumentException ? $error->getMessage() : 'Your changes could not be saved. Please try again.';
        $msgType = 'danger';
        if (!$error instanceof InvalidArgumentException) error_log('Guest profile save failed: ' . $error->getMessage());
        foreach (['name','phone','birthday','country','address'] as $field) $user[$field] = (string)($_POST[$field] ?? '');
        foreach (['promo_emails','booking_reminders','email_receipts'] as $field) $user[$field] = isset($_POST[$field]) ? 1 : 0;
    }
}
if (isset($_GET['saved'])) { $msg = 'Changes Saved'; $msgType = 'success'; }

// Loyalty
$loyaltyPoints = intval($user['loyalty_points'] ?? 0);
$loyaltyTier = 'Explorer'; $loyaltyIcon = '🌱';
$nextTier = 'Bronze'; $nextPoints = 200;

if ($loyaltyPoints >= 1000) { $loyaltyTier = 'Gold'; $loyaltyIcon = '👑'; $nextTier = 'Platinum'; $nextPoints = 5000; }
elseif ($loyaltyPoints >= 500) { $loyaltyTier = 'Silver'; $loyaltyIcon = '⭐'; $nextTier = 'Gold'; $nextPoints = 1000; }
elseif ($loyaltyPoints >= 200) { $loyaltyTier = 'Bronze'; $loyaltyIcon = '🏅'; $nextTier = 'Silver'; $nextPoints = 500; }

$progressPct = min(100, ($loyaltyPoints / $nextPoints) * 100);

$initials = strtoupper(substr($user['name'] ?? $_SESSION['name'] ?? 'Guest', 0, 2));

// Calculate profile completion
$fields = ['name', 'phone', 'birthday', 'country', 'address'];
$filled = 0;
foreach ($fields as $f) { if (!empty($user[$f])) $filled++; }
$completionPct = round(($filled / count($fields)) * 100);

// Login history
$loginHistory = $pdo->prepare("SELECT * FROM reserva_login_history WHERE user_id = ? ORDER BY login_time DESC LIMIT 5");
$loginHistory->execute([$_SESSION['user_id']]);
$logins = $loginHistory->fetchAll();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <?php require_once __DIR__ . '/../includes/favicon.php'; echo reservaFaviconLinks('../'); ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Profile & Settings - <?= htmlspecialchars(HOTEL_NAME) ?></title>
    <link rel="stylesheet" href="../assets/css/style.css?v=<?= time() ?>">
    <style>
    /* Base Layout */
    .ps-shell { max-width: 1200px; margin: 0 auto; padding: 32px 24px 100px; font-family: var(--font-body); }
    .ps-back {
        display: inline-flex; align-items: center; gap: 8px; margin-bottom: 24px;
        color: var(--text-muted); text-decoration: none; font-size: 14px; font-weight: 600;
        transition: color 0.2s, transform 0.2s;
    }
    .ps-back:hover { color: var(--accent, #C8A951); transform: translateX(-4px); }
    
    .ps-header { margin-bottom: 32px; }
    .ps-header h1 { font-family: var(--font-heading); font-size: 32px; font-weight: 700; color: var(--text-primary); margin: 0 0 8px; }
    .ps-header p { color: var(--text-muted); font-size: 15px; margin: 0; }

    /* Card System */
    .ps-card {
        background: var(--card-bg); border: 1px solid var(--border); border-radius: 20px;
        padding: 32px; margin-bottom: 24px; box-shadow: 0 4px 24px rgba(0,0,0,0.02);
        transition: box-shadow 0.3s, transform 0.3s;
    }
    .ps-card:hover { box-shadow: 0 8px 32px rgba(0,0,0,0.05); }
    .ps-card-title {
        font-family: var(--font-heading); font-size: 18px; font-weight: 700; color: var(--text-primary);
        margin: 0 0 24px; padding-bottom: 16px; border-bottom: 1px solid var(--border);
        display: flex; align-items: center; gap: 12px;
    }
    .ps-card-title svg { color: var(--accent, #C8A951); flex-shrink: 0; }

    /* Desktop Grid */
    @media (min-width: 992px) {
        .ps-grid-layout { display: grid; grid-template-columns: 1fr 1fr; gap: 32px; align-items: start; }
        .ps-card-content { display: block !important; }
    }
    
    /* Mobile Accordion */
    @media (max-width: 991px) {
        .ps-card { padding: 16px 20px; }
        .ps-card-title { cursor: pointer; margin: 0; padding: 12px 0; border: none; }
        .ps-card-title::after { 
            content: ''; width: 20px; height: 20px; margin-left: auto;
            background: url('data:image/svg+xml;utf8,<svg viewBox="0 0 24 24" fill="none" stroke="%239CA3AF" stroke-width="2" xmlns="http://www.w3.org/2000/svg"><polyline points="6 9 12 15 18 9"/></svg>') no-repeat center;
            transition: transform 0.3s;
        }
        .ps-card.open .ps-card-title::after { transform: rotate(180deg); }
        .ps-card-content { display: none; padding-top: 16px; border-top: 1px solid var(--border); }
        .ps-card.open .ps-card-content { display: block; }
    }

    /* Forms & Inputs */
    .ps-form-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 20px; }
    .ps-form-full { grid-column: 1 / -1; }
    .ps-label { font-size: 13px; font-weight: 700; color: var(--text-muted); margin-bottom: 8px; display: block; text-transform: uppercase; letter-spacing: 0.5px; }
    .ps-input, .ps-select {
        width: 100%; padding: 14px 16px; border: 1px solid var(--border); border-radius: 12px;
        font-size: 14px; font-family: var(--font-body); color: var(--text-primary);
        background: var(--surface-muted); transition: all 0.2s;
    }
    .ps-input:focus, .ps-select:focus { outline: none; border-color: #C8A951; box-shadow: 0 0 0 3px rgba(200,169,81,0.1); background: var(--bg); }
    .ps-input:disabled { opacity: 0.6; cursor: not-allowed; }

    /* Avatar & Profile */
    .ps-avatar-section { display: flex; align-items: center; gap: 24px; margin-bottom: 32px; }
    .ps-avatar {
        width: 100px; height: 100px; border-radius: 50%;
        background: linear-gradient(135deg, #C8A951, #E2C46A);
        display: flex; align-items: center; justify-content: center;
        font-size: 36px; font-weight: 800; color: #fff; font-family: var(--font-heading);
        box-shadow: 0 4px 20px rgba(200,169,81,0.3); position: relative; cursor: pointer;
        border: 4px solid var(--card-bg); overflow: hidden; flex-shrink: 0;
    }
    .ps-avatar img { width: 100%; height: 100%; object-fit: cover; }
    .ps-avatar-overlay {
        position: absolute; inset: 0; background: rgba(0,0,0,0.6); display: flex; flex-direction: column;
        align-items: center; justify-content: center; opacity: 0; transition: opacity 0.2s; border-radius: 50%;
        color: #fff; font-size: 11px; font-weight: 600; text-align: center;
    }
    .ps-avatar:hover .ps-avatar-overlay { opacity: 1; }
    
    .ps-profile-meta { display: flex; flex-direction: column; gap: 4px; flex: 1; }
    .ps-profile-name { font-weight: 700; font-size: 20px; color: var(--text-primary); margin:0; }
    .ps-profile-sub { font-size: 13px; color: var(--text-muted); display: flex; align-items: center; gap: 8px; flex-wrap: wrap; }
    .ps-badge { background: rgba(200,169,81,0.1); color: #C8A951; padding: 4px 8px; border-radius: 6px; font-size: 12px; font-weight: 700; display: inline-flex; align-items: center; gap: 4px; }
    
    .ps-progress-wrap { margin-top: 8px; }
    .ps-progress-bar { height: 6px; background: var(--border); border-radius: 3px; overflow: hidden; margin-bottom: 4px; }
    .ps-progress-fill { height: 100%; background: #10B981; border-radius: 3px; transition: width 1s ease-out; }
    .ps-progress-text { font-size: 12px; color: var(--text-muted); font-weight: 500; }

    /* Account Information */
    .ps-info-row { display: flex; align-items: center; justify-content: space-between; padding: 16px 0; border-bottom: 1px solid rgba(0,0,0,0.04); font-size: 14px; }
    .ps-info-row:last-child { border-bottom: none; }
    .ps-info-label { color: var(--text-muted); font-weight: 600; display: flex; align-items: center; gap: 10px; }
    .ps-info-label svg { color: var(--text-muted); opacity: 0.7; }
    .ps-info-value { color: var(--text-primary); font-weight: 700; text-align: right; }
    .ps-status-badge { background: rgba(16,185,129,0.1); color: #10B981; padding: 4px 10px; border-radius: 20px; font-size: 12px; font-weight: 700; }

    /* Loyalty Section */
    .ps-loyalty-box { background: linear-gradient(135deg, rgba(200,169,81,0.05), rgba(200,169,81,0.15)); border-radius: 16px; padding: 24px; text-align: center; border: 1px solid rgba(200,169,81,0.2); }
    .ps-loyalty-icon { font-size: 40px; margin-bottom: 8px; }
    .ps-loyalty-tier { font-family: var(--font-heading); font-size: 24px; font-weight: 700; color: #C8A951; margin-bottom: 4px; }
    .ps-loyalty-points { font-size: 14px; font-weight: 600; color: var(--text-primary); margin-bottom: 16px; }
    .ps-loyalty-bar { height: 8px; background: rgba(0,0,0,0.05); border-radius: 4px; overflow: hidden; margin-bottom: 8px; }
    .ps-loyalty-fill { height: 100%; background: #C8A951; border-radius: 4px; transition: width 1s ease-out; }
    .ps-loyalty-text { font-size: 13px; color: var(--text-muted); font-weight: 500; }

    /* Security Options */
    .ps-security-option { display: flex; align-items: flex-start; justify-content: space-between; padding: 16px 0; border-bottom: 1px solid rgba(0,0,0,0.04); }
    .ps-security-text { flex: 1; padding-right: 16px; }
    .ps-security-title { font-size: 14px; font-weight: 700; color: var(--text-primary); margin-bottom: 4px; }
    .ps-security-desc { font-size: 13px; color: var(--text-muted); line-height: 1.4; }
    
    .ps-btn-outline { padding: 8px 16px; border: 1px solid var(--border); border-radius: 8px; background: transparent; font-size: 13px; font-weight: 600; color: var(--text-primary); cursor: pointer; transition: all 0.2s; }
    .ps-btn-outline:hover { background: var(--surface-muted); }
    .ps-btn-danger { color: #EF4444; border-color: rgba(239,68,68,0.3); }
    .ps-btn-danger:hover { background: rgba(239,68,68,0.05); }

    /* Password Strength */
    .ps-pwd-bar { height: 4px; border-radius: 2px; background: var(--border); margin-top: 12px; overflow: hidden; }
    .ps-pwd-fill { height: 100%; border-radius: 2px; transition: all 0.3s; width: 0; }
    .ps-pwd-msg { font-size: 12px; margin-top: 6px; font-weight: 700; }
    .ps-pwd-reqs { display: grid; grid-template-columns: 1fr 1fr; gap: 8px; margin-top: 12px; font-size: 12px; }
    .ps-pwd-req { display: flex; align-items: center; gap: 8px; color: var(--text-muted); font-weight: 500; }
    .ps-pwd-req.met { color: #10B981; }

    /* Toggle Switch */
    .ps-toggle { position: relative; width: 44px; height: 24px; flex-shrink: 0; }
    .ps-toggle input { opacity: 0; width: 0; height: 0; }
    .ps-toggle-slider {
        position: absolute; inset: 0; background: var(--border); border-radius: 24px;
        cursor: pointer; transition: all 0.3s cubic-bezier(0.4, 0, 0.2, 1);
    }
    .ps-toggle-slider::before {
        content: ''; position: absolute; width: 18px; height: 18px; border-radius: 50%;
        background: #fff; left: 3px; top: 3px; transition: transform 0.3s cubic-bezier(0.4, 0, 0.2, 1); box-shadow: 0 1px 3px rgba(0,0,0,0.2);
    }
    .ps-toggle input:checked + .ps-toggle-slider { background: #C8A951; }
    .ps-toggle input:checked + .ps-toggle-slider::before { transform: translateX(20px); }

    /* Comm Categories */
    .ps-comm-category { margin-bottom: 24px; }
    .ps-comm-title { font-size: 12px; font-weight: 800; text-transform: uppercase; letter-spacing: 1px; color: var(--text-muted); margin-bottom: 12px; padding-bottom: 8px; border-bottom: 1px solid var(--border); }

    /* Login History */
    .ps-login-item { display: flex; align-items: flex-start; gap: 16px; padding: 16px 0; border-bottom: 1px solid rgba(0,0,0,0.04); }
    .ps-login-item:last-child { border-bottom: none; }
    .ps-login-icon { width: 40px; height: 40px; border-radius: 12px; background: var(--surface-muted); color: var(--text-muted); display: flex; align-items: center; justify-content: center; flex-shrink: 0; }
    .ps-login-icon.current { background: rgba(16,185,129,0.1); color: #10B981; }
    .ps-login-details { flex: 1; }
    .ps-login-device { font-weight: 700; color: var(--text-primary); font-size: 14px; margin-bottom: 2px; display: flex; align-items: center; gap: 8px; }
    .ps-login-meta { color: var(--text-muted); font-size: 13px; line-height: 1.5; }
    
    /* Theme Cards */
    .ps-theme-grid { display: grid; grid-template-columns: repeat(2, 1fr); gap: 16px; }
    .ps-theme-card {
        border: 2px solid var(--border); border-radius: 16px; padding: 16px; text-align: center; cursor: pointer; transition: all 0.2s; background: var(--card-bg);
    }
    .ps-theme-card:hover { border-color: rgba(200,169,81,0.5); }
    .ps-theme-card.active { border-color: #C8A951; background: rgba(200,169,81,0.05); }
    .ps-theme-preview { height: 60px; border-radius: 8px; margin-bottom: 12px; border: 1px solid var(--border); overflow: hidden; display: flex; flex-direction: column; background: #fff; }
    .ps-theme-preview-dark { background: #111827; border-color: #374151; }
    .ps-theme-preview-system { background: linear-gradient(to right, #fff 50%, #111827 50%); }
    .ps-theme-label { font-size: 14px; font-weight: 600; color: var(--text-primary); }

    /* Sticky Action Bar */
    .ps-action-bar {
        position: fixed; bottom: 32px; right: 32px; background: var(--card-bg);
        padding: 16px 24px; border-radius: 16px; box-shadow: 0 10px 40px rgba(0,0,0,0.15);
        display: flex; align-items: center; gap: 16px; z-index: 100;
        border: 1px solid var(--border);
        transform: translateY(150%); transition: transform 0.4s cubic-bezier(0.175, 0.885, 0.32, 1.275);
    }
    .ps-action-bar.visible { transform: translateY(0); }
    .ps-action-text { font-size: 14px; font-weight: 600; color: var(--text-primary); margin-right: 8px; }
    .ps-action-text span { font-weight: 400; color: var(--text-muted); display: block; font-size: 12px; }
    .ps-btn-cancel { padding: 12px 20px; border: 1px solid var(--border); border-radius: 10px; background: transparent; font-weight: 600; color: var(--text-primary); cursor: pointer; }
    .ps-btn-cancel:hover { background: var(--surface-muted); }
    .ps-btn-save { padding: 12px 24px; border: none; border-radius: 10px; background: #C8A951; color: #fff; font-weight: 700; cursor: pointer; transition: all 0.2s; box-shadow: 0 4px 12px rgba(200,169,81,0.3); }
    .ps-btn-save:hover { background: #B69A45; transform: translateY(-1px); }
    
    @media (max-width: 768px) {
        .ps-form-grid { grid-template-columns: 1fr; }
        .ps-action-bar { bottom: 0; right: 0; left: 0; border-radius: 20px 20px 0 0; justify-content: space-between; padding: 20px; }
        .ps-shell { padding-bottom: 120px; }
        .ps-action-text { display: none; }
    }

    /* Toast (Top Center Notification) */
    .gp-toast-container { 
        position: fixed; 
        top: 24px; 
        left: 50%; 
        transform: translateX(-50%); 
        display: flex; 
        flex-direction: column; 
        align-items: center; 
        gap: 12px; 
        z-index: 99999; 
        pointer-events: none; 
    }
    .gp-toast {
        background: rgba(var(--card-bg-rgb, 255, 255, 255), 0.96); backdrop-filter: blur(20px); -webkit-backdrop-filter: blur(20px);
        border: 1px solid var(--border); border-radius: 16px;
        padding: 16px 20px 20px; width: 440px; max-width: calc(100vw - 32px);
        box-shadow: 0 16px 40px rgba(0,0,0,0.14), 0 2px 8px rgba(0,0,0,0.06); pointer-events: auto;
        display: flex; align-items: flex-start; gap: 16px; position: relative;
        overflow: hidden; transform: translateY(-120%); transition: transform 0.4s cubic-bezier(0.175, 0.885, 0.32, 1.275), opacity 0.3s ease;
        opacity: 0;
    }
    .gp-toast.show { transform: translateY(0); opacity: 1; }
    .gp-toast-icon { width: 40px; height: 40px; border-radius: 50%; display: flex; align-items: center; justify-content: center; flex-shrink: 0; }
    .gp-toast-icon.success { background: rgba(16,185,129,0.1); color: #10B981; }
    .gp-toast-icon.danger { background: rgba(239,68,68,0.1); color: #EF4444; }
    .gp-toast-content { flex: 1; padding-top: 2px; }
    .gp-toast-title { font-weight: 700; font-size: 15px; color: var(--text-primary); margin-bottom: 4px; display: flex; justify-content: space-between; }
    .gp-toast-desc { font-size: 13px; color: var(--text-muted); line-height: 1.5; }
    .gp-toast-time { font-size: 12px; color: var(--text-muted); opacity: 0.7; font-weight: 500; }
    .gp-toast-close { background: none; border: none; color: var(--text-muted); cursor: pointer; padding: 0; opacity: 0.5; transition: opacity 0.2s; }
    .gp-toast-close:hover { opacity: 1; }

    .gp-toast-progress-bg { position: absolute; bottom: 0; left: 0; right: 0; height: 4px; background: rgba(0,0,0,0.06); overflow: hidden; }
    .gp-toast-progress { height: 100%; width: 100%; transform-origin: left; animation: gpToastTimer 5s linear forwards; }
    .gp-toast-icon.success ~ .gp-toast-progress-bg .gp-toast-progress { background: #10B981; }
    .gp-toast-icon.danger ~ .gp-toast-progress-bg .gp-toast-progress { background: #EF4444; }

    @keyframes gpToastTimer { from { transform: scaleX(1); } to { transform: scaleX(0); } }

    @media (max-width: 767px) {
        .gp-toast-container { top: 0; right: 0; left: 0; padding: 16px; align-items: center; }
        .gp-toast { width: 100%; max-width: 400px; transform: translateY(-120%); }
        .gp-toast.show { transform: translateY(0); }
    }
    </style>
    <link rel="stylesheet" href="../assets/css/guest.css?v=7">
    <script src="../assets/js/guest.js?v=4" defer></script>
</head>
<body class="app-page guest-page guest-account-page <?= isset($_SESSION['user_id']) ? 'logged-in' : '' ?>">
<?php include '../includes/guest_header.php'; ?>

<div class="section ps-shell" id="guest-main">
    <a href="dashboard.php" class="ps-back">
        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="19" y1="12" x2="5" y2="12"/><polyline points="12 19 5 12 12 5"/></svg>
        Back to Dashboard
    </a>

    <div class="ps-header">
        <h1>Profile & Settings</h1>
        <p>Manage your account, security, and preferences</p>
    </div>

    <nav class="guest-account-links" aria-label="Your account">
        <a href="dashboard.php">Guest Hub</a>
        <a href="dashboard.php#my-bookings">My Bookings</a>
        <a href="dashboard.php#guest-services">Guest Requests</a>
        <a href="transactions.php">Transaction History</a>
        <a href="profile.php" aria-current="page">Profile &amp; Settings</a>
    </nav>
    <?php if ($msgType === 'danger'): ?><p class="guest-form-error" role="alert"><?= htmlspecialchars($msg) ?></p><?php endif; ?>
    <form method="POST" enctype="multipart/form-data" id="profileForm">
    <input type="hidden" name="save_profile" value="1">
    <input type="hidden" name="profile_token" value="<?= htmlspecialchars($_SESSION['guest_profile_token']) ?>">
    <nav class="ps-section-nav" aria-label="Settings sections"></nav>

    <div class="ps-grid-layout">
        <!-- LEFT COLUMN -->
        <div class="ps-col-left">
            <!-- Personal Information -->
            <div class="ps-card open" data-profile-section="personal">
                <div class="ps-card-title">
                    <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>
                    Personal Information
                </div>
                <div class="ps-card-content">
                    <div class="ps-avatar-section">
                        <label class="ps-avatar" for="avatarUpload" tabindex="0" role="button" aria-label="Choose profile photo">
                            <?php if (!empty($user['avatar'])): ?>
                                <img src="<?= htmlspecialchars(getAvatarUrl($user['avatar'], '../')) ?>" alt="Profile photo" onerror="this.hidden=true">
                            <?php endif; ?>
                            <span class="ps-avatar-initials"><?= htmlspecialchars($initials) ?></span>
                            <div class="ps-avatar-overlay">
                                <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="margin-bottom:4px;"><path d="M23 19a2 2 0 0 1-2 2H3a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h4l2-3h6l2 3h4a2 2 0 0 1 2 2z"/><circle cx="12" cy="13" r="4"/></svg>
                                Change Photo
                            </div>
                        </label>
                        <input type="file" id="avatarUpload" name="avatar" accept="image/jpeg,image/png,image/webp" class="ps-avatar-input">
                        <div class="ps-profile-meta">
                            <h2 class="ps-profile-name"><?= htmlspecialchars($user['name']) ?></h2>
                            <div class="ps-profile-sub">
                                <span>Member since <?= date('Y', strtotime($user['created'])) ?></span>
                            </div>
                            <div class="ps-progress-wrap">
                                <div class="ps-progress-bar"><div class="ps-progress-fill" style="width: <?= $completionPct ?>%;"></div></div>
                                <div class="ps-progress-text"><?= $completionPct ?>% Complete</div>
                            </div>
                        </div>
                    </div>
                    <div class="ps-form-grid">
                        <div>
                            <label class="ps-label" for="profile-name">Full Name</label>
                            <input type="text" name="name" id="profile-name" class="ps-input" value="<?= htmlspecialchars($user['name']) ?>" required>
                        </div>
                        <div>
                            <label class="ps-label" for="profile-phone">Phone Number</label>
                            <input type="tel" name="phone" id="profile-phone" class="ps-input" value="<?= htmlspecialchars($user['phone'] ?? '') ?>" placeholder="+63 9XX XXX XXXX">
                        </div>
                        <div>
                            <label class="ps-label" for="profile-birthday">Birthday</label>
                            <input type="date" name="birthday" id="profile-birthday" class="ps-input" value="<?= htmlspecialchars($user['birthday'] ?? '') ?>">
                        </div>
                        <div>
                            <label class="ps-label" for="profile-country">Country</label>
                            <input type="text" name="country" id="profile-country" class="ps-input" value="<?= htmlspecialchars($user['country'] ?? '') ?>" placeholder="Philippines">
                        </div>
                        <div class="ps-form-full">
                            <label class="ps-label" for="profile-address">Street Address</label>
                            <input type="text" name="address" id="profile-address" class="ps-input" value="<?= htmlspecialchars($user['address'] ?? '') ?>" placeholder="123 Example Street">
                        </div>
                    </div>
                </div>
            </div>

            <!-- Communication Preferences -->
            <div class="ps-card" data-profile-section="preferences">
                <div class="ps-card-title">
                    <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9"/><path d="M13.73 21a2 2 0 0 1-3.46 0"/></svg>
                    Communication Preferences
                </div>
                <div class="ps-card-content">
                    <div class="ps-comm-category">
                        <div class="ps-comm-title">Booking</div>
                        <div class="ps-security-option">
                            <div class="ps-security-text">
                                <div class="ps-security-title">Booking Reminders</div>
                                <div class="ps-security-desc">Get notified before your check-in and check-out dates.</div>
                            </div>
                            <label class="ps-toggle"><input type="checkbox" name="booking_reminders" <?= ($user['booking_reminders'] ?? 1) ? 'checked' : '' ?>><span class="ps-toggle-slider"></span></label>
                        </div>
                        <div class="ps-security-option" style="border:none;">
                            <div class="ps-security-text">
                                <div class="ps-security-title">Check-in Instructions</div>
                                <div class="ps-security-desc">Included in your booking confirmation. This option is not editable here.</div>
                            </div>
                            <label class="ps-toggle"><input type="checkbox" checked disabled aria-label="Automatic notification setting is not editable here"><span class="ps-toggle-slider"></span></label>
                        </div>
                    </div>

                    <div class="ps-comm-category">
                        <div class="ps-comm-title">Billing</div>
                        <div class="ps-security-option" style="border:none;">
                            <div class="ps-security-text">
                                <div class="ps-security-title">Email Receipts</div>
                                <div class="ps-security-desc">Receive automated payment receipts and folios.</div>
                            </div>
                            <label class="ps-toggle"><input type="checkbox" name="email_receipts" <?= ($user['email_receipts'] ?? 1) ? 'checked' : '' ?>><span class="ps-toggle-slider"></span></label>
                        </div>
                    </div>

                    <div class="ps-comm-category" style="margin-bottom:0;">
                        <div class="ps-comm-title">Marketing</div>
                        <div class="ps-security-option" style="border:none;">
                            <div class="ps-security-text">
                                <div class="ps-security-title">Promotional Offers</div>
                                <div class="ps-security-desc">Receive exclusive deals, seasonal promotions, and updates.</div>
                            </div>
                            <label class="ps-toggle"><input type="checkbox" name="promo_emails" <?= ($user['promo_emails'] ?? 1) ? 'checked' : '' ?>><span class="ps-toggle-slider"></span></label>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Appearance -->
            <div class="ps-card" data-profile-section="appearance">
                <div class="ps-card-title">
                    <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="5"/><line x1="12" y1="1" x2="12" y2="3"/><line x1="12" y1="21" x2="12" y2="23"/><line x1="4.22" y1="4.22" x2="5.64" y2="5.64"/><line x1="18.36" y1="18.36" x2="19.78" y2="19.78"/><line x1="1" y1="12" x2="3" y2="12"/><line x1="21" y1="12" x2="23" y2="12"/><line x1="4.22" y1="19.78" x2="5.64" y2="18.36"/><line x1="18.36" y1="5.64" x2="19.78" y2="4.22"/></svg>
                    Appearance
                </div>
                <div class="ps-card-content">
                    <p class="ps-appearance-help">Choose how RESERVA looks on this device.</p>
                    <fieldset class="ps-theme-grid"><legend class="guest-sr-only">Appearance</legend>
                    <?php foreach (['light'=>['Light','A bright, clear interface.'],'dark'=>['Dark','A softer view in low light.'],'system'=>['System','Match your device settings.']] as $appearance => $appearanceCopy): ?>
                        <label class="ps-theme-card" data-theme-option="<?= $appearance ?>">
                            <span class="ps-theme-preview ps-theme-preview-<?= $appearance ?>" aria-hidden="true"><span class="ps-preview-bar"></span><span class="ps-preview-layout"><span></span><span><i></i><i></i></span></span></span>
                            <span class="ps-theme-copy"><strong><?= $appearanceCopy[0] ?></strong><small><?= $appearanceCopy[1] ?></small></span>
                            <input type="radio" name="appearance_choice" value="<?= $appearance ?>" data-appearance-choice data-auto-preference>
                        </label>
                    <?php endforeach; ?>
                    </fieldset>
                    <p class="ps-auto-saved" role="status">Appearance is saved automatically on this device.</p>
                </div>
            </div>
        </div>

        <!-- RIGHT COLUMN -->
        <div class="ps-col-right">
            <!-- Account Information -->
            <div class="ps-card" data-profile-section="account">
                <div class="ps-card-title">
                    <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="11" width="18" height="11" rx="2" ry="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>
                    Account Information
                </div>
                <div class="ps-card-content">
                    <div class="ps-info-row">
                        <span class="ps-info-label"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M4 4h16c1.1 0 2 .9 2 2v12c0 1.1-.9 2-2 2H4c-1.1 0-2-.9-2-2V6c0-1.1.9-2 2-2z"/><polyline points="22,6 12,13 2,6"/></svg> Email</span>
                        <span class="ps-info-value"><?= htmlspecialchars($user['email']) ?></span>
                    </div>
                    <div class="ps-info-row">
                        <span class="ps-info-label"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="4" width="18" height="18" rx="2" ry="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg> Member Since</span>
                        <span class="ps-info-value"><?= date('F j, Y', strtotime($user['created'])) ?></span>
                    </div>
                    <div class="ps-info-row">
                        <span class="ps-info-label"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><path d="M12 8v4l3 3"/></svg> Account Status</span>
                        <span class="ps-status-badge">● Active</span>
                    </div>
                    <div class="ps-delete-account">
                        <h3>Delete account</h3>
                        <p>Permanently remove your profile and sign-in access. Past booking and payment records remain with the hotel.</p>
                        <button type="button" class="ps-btn-outline ps-btn-danger" id="openDeleteAccount">Delete Account</button>
                    </div>
                </div>
            </div>

            <!-- Security -->
            <div class="ps-card" data-profile-section="security">
                <div class="ps-card-title">
                    <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/></svg>
                    Security
                </div>
                <div class="ps-card-content">
                    <div class="ps-form-grid" style="margin-bottom: 24px;">
                        <div class="ps-form-full">
                            <label class="ps-label" for="currentPwd">Current Password</label>
                            <div style="position:relative;">
                                <input type="password" name="current_password" id="currentPwd" class="ps-input" placeholder="Required only if changing password">
                                <button type="button" aria-label="Show or hide current password" onclick="togglePwd('currentPwd')" style="position:absolute; right:12px; top:50%; transform:translateY(-50%); background:none; border:none; cursor:pointer; color:var(--text-muted);">
                                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>
                                </button>
                            </div>
                        </div>
                        <div class="ps-form-full">
                            <label class="ps-label" for="newPwd">New Password</label>
                            <div style="position:relative;">
                                <input type="password" name="new_password" id="newPwd" class="ps-input" placeholder="Leave blank to keep current" oninput="checkPwdStrength(this.value)">
                                <button type="button" aria-label="Show or hide new password" onclick="togglePwd('newPwd')" style="position:absolute; right:12px; top:50%; transform:translateY(-50%); background:none; border:none; cursor:pointer; color:var(--text-muted);">
                                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>
                                </button>
                            </div>
                            <div class="ps-pwd-bar"><div class="ps-pwd-fill" id="pwdFill"></div></div>
                            <div class="ps-pwd-msg" id="pwdMsg"></div>
                            
                            <div class="ps-pwd-reqs" id="pwdReqs">
                                <div class="ps-pwd-req" data-req="length">
                                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="20 6 9 17 4 12"/></svg>
                                    8+ characters
                                </div>
                                <div class="ps-pwd-req" data-req="upper">
                                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="20 6 9 17 4 12"/></svg>
                                    Uppercase letter
                                </div>
                                <div class="ps-pwd-req" data-req="number">
                                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="20 6 9 17 4 12"/></svg>
                                    Number
                                </div>
                                <div class="ps-pwd-req" data-req="special">
                                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="20 6 9 17 4 12"/></svg>
                                    Special character
                                </div>
                            </div>
                        </div>
                    </div>
                    
                    <div style="border-top: 1px solid var(--border); padding-top: 16px;">
                        <div class="ps-security-option">
                            <div class="ps-security-text">
                                <div class="ps-security-title">Two-Factor Authentication</div>
                                <div class="ps-security-desc">Two-factor authentication is not available for this account yet.</div>
                            </div>
                            <button type="button" class="ps-btn-outline" disabled title="Two-factor authentication is not available yet">Not available yet</button>
                        </div>
                        <div class="ps-security-option">
                            <div class="ps-security-text">
                                <div class="ps-security-title">Login Alerts</div>
                                <div class="ps-security-desc">Login-alert preferences are not available here yet.</div>
                            </div>
                            <label class="ps-toggle"><input type="checkbox" disabled aria-label="Automatic notification setting is not editable here"><span class="ps-toggle-slider"></span></label>
                        </div>
                        <div class="ps-security-option" style="border:none;">
                            <div class="ps-security-text">
                                <div class="ps-security-title">Active Sessions</div>
                                <div class="ps-security-desc">Signing out other devices is not available here yet.</div>
                            </div>
                            <button type="button" class="ps-btn-outline ps-btn-danger" disabled title="Signing out other devices is not available yet">Not available yet</button>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Recent Login Activity -->
            <?php if (!empty($logins)): ?>
            <div class="ps-card" data-profile-section="activity">
                <div class="ps-card-title">
                    <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>
                    Recent Login Activity
                </div>
                <div class="ps-card-content">
                    <?php foreach ($logins as $index => $login): 
                        $isCurrent = ($index === 0 && $login['status'] === 'successful');
                    ?>
                    <div class="ps-login-item">
                        <div class="ps-login-icon <?= $isCurrent ? 'current' : '' ?>">
                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="2" y="3" width="20" height="14" rx="2" ry="2"/><line x1="8" y1="21" x2="16" y2="21"/><line x1="12" y1="17" x2="12" y2="21"/></svg>
                        </div>
                        <div class="ps-login-details">
                            <div class="ps-login-device">
                                <?= htmlspecialchars($login['device'] ?? 'Unknown Device') ?>
                                <?php if ($isCurrent): ?><span class="ps-badge" style="font-size:10px; padding:2px 6px;">Current Device</span><?php endif; ?>
                            </div>
                            <div class="ps-login-meta">
                                <?= htmlspecialchars($login['ip_address']) ?> · <?= date('M d, g:i A', strtotime($login['login_time'])) ?>
                                <?php if ($login['status'] === 'failed'): ?> <span style="color:#EF4444;">(Failed)</span> <?php endif; ?>
                            </div>
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div>
            </div>
            <?php endif; ?>
        </div>
    </div>

    <!-- Sticky Save Action Bar -->
    <div class="ps-action-bar" id="actionBar" hidden aria-label="Save profile changes">
        <div class="ps-action-text" aria-live="polite">
            <strong id="profileChangeStatus">No unsaved changes</strong>
            <span>Please save your profile changes.</span>
        </div>
        <button type="button" class="ps-btn-cancel" id="cancelProfileChanges">Cancel</button>
        <button type="submit" class="ps-btn-save" id="profileSaveChanges">Save changes</button>
    </div>
    </form>
</div>

<dialog class="ps-delete-dialog" id="delete-account" aria-labelledby="deleteAccountTitle" data-open="<?= ($deleteError || isset($_GET['delete_verified'])) ? 'true' : 'false' ?>">
    <form method="POST" id="deleteAccountForm">
        <input type="hidden" name="delete_account" value="1">
        <input type="hidden" name="delete_token" value="<?= htmlspecialchars($_SESSION['account_delete_token']) ?>">
        <div class="ps-delete-heading"><h2 id="deleteAccountTitle">Delete your account?</h2><button type="button" class="ps-btn-outline" id="closeDeleteAccount" aria-label="Close account deletion">&times;</button></div>
        <div class="ps-delete-body">
            <p>This permanently removes your name, contact details, profile photo, preferences and sign-in access. You will be signed out on all devices.</p>
            <p>Past booking, payment and hotel service records remain linked to an anonymous guest record. Download any receipts you need before continuing.</p>
            <p>Pending, upcoming, checked-in bookings and unresolved refunds must be resolved first.</p>
            <p><a href="dashboard.php#my-bookings">Manage bookings</a> &middot; <a href="transactions.php">View payments and receipts</a></p>
            <?php if ($deleteError): ?><p class="guest-form-error" role="alert"><?= htmlspecialchars($deleteError) ?></p><?php endif; ?>
                <label class="ps-label" for="deletePassword">Current password</label>
                <input type="password" class="ps-input" id="deletePassword" name="delete_password" autocomplete="current-password" required>
            <?php endif; ?>
            <label class="ps-label" for="deleteConfirmation">Type DELETE to confirm</label>
            <input type="text" class="ps-input" name="delete_confirmation" id="deleteConfirmation" autocomplete="off" autocapitalize="characters" spellcheck="false" pattern="DELETE" required aria-describedby="deleteAccountWarning">
            <p id="deleteAccountWarning">Account deletion cannot be undone. Signing up again creates a new account.</p>
        </div>
        <div class="ps-delete-actions"><button type="button" class="ps-btn-cancel" id="cancelDeleteAccount">Keep My Account</button><button type="submit" class="ps-btn-outline ps-btn-danger" id="confirmDeleteAccount">Permanently Delete Account</button></div>
    </form>
</dialog>

<div id="toastContainer" class="gp-toast-container"></div>

<script src="../assets/js/main.js"></script>
<script src="../assets/js/guest-profile.js?v=3"></script>
<script>
// Password UI
function togglePwd(id) {
    const el = document.getElementById(id);
    el.type = el.type === 'password' ? 'text' : 'password';
}
function checkPwdStrength(val) {
    const fill = document.getElementById('pwdFill');
    const msg = document.getElementById('pwdMsg');
    const reqs = document.querySelectorAll('.ps-pwd-req');
    if (!val) { fill.style.width = '0'; msg.textContent = ''; reqs.forEach(r => r.classList.remove('met')); return; }
    const checks = { length: val.length >= 8, upper: /[A-Z]/.test(val), number: /[0-9]/.test(val), special: /[^a-zA-Z0-9]/.test(val) };
    let score = Object.values(checks).filter(Boolean).length;
    reqs.forEach(r => { r.classList.toggle('met', checks[r.dataset.req]); });
    const colors = ['#EF4444', '#F59E0B', '#F59E0B', '#10B981', '#10B981'];
    const labels = ['Weak', 'Fair', 'Fair', 'Strong', 'Excellent'];
    fill.style.width = (score * 25) + '%';
    fill.style.background = colors[score];
    msg.textContent = labels[score]; msg.style.color = colors[score];
}

document.addEventListener('DOMContentLoaded', function() {
    initGuestProfile(<?= json_encode(($deleteError || isset($_GET['delete_verified'])) ? 'account' : ($msgType === 'danger' ? $profileErrorSection : 'personal')) ?>, <?= $msgType === 'danger' ? 'true' : 'false' ?>);

    // Toast Notification System
    window.showToast = function(message, title = 'Notification', type = 'success') {
        const container = document.getElementById('toastContainer');
        const toast = document.createElement('div');
        toast.className = 'gp-toast';
        
        const icon = type === 'success' 
            ? '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="20 6 9 17 4 12"/></svg>'
            : '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>';
            
        toast.innerHTML = `
            <div class="gp-toast-icon ${type}">${icon}</div>
            <div class="gp-toast-content">
                <div class="gp-toast-title">
                    ${title}
                    <button class="gp-toast-close" onclick="this.closest('.gp-toast').remove()">
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
                    </button>
                </div>
                <div class="gp-toast-desc">${message}</div>
            </div>
            <div class="gp-toast-progress-bg">
                <div class="gp-toast-progress"></div>
            </div>
        `;
        
        container.appendChild(toast);
        
        // Trigger animation
        requestAnimationFrame(() => {
            requestAnimationFrame(() => {
                toast.classList.add('show');
            });
        });
        
        // Auto remove
        setTimeout(() => {
            toast.classList.remove('show');
            setTimeout(() => toast.remove(), 400);
        }, 5000);
    };

    <?php if ($msg): ?>
    showToast(<?= json_encode($msg, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>, "<?= $msgType === 'success' ? 'Changes Saved' : 'Error' ?>", "<?= $msgType ?>");
    <?php endif; ?>
});
</script>

<?php include '../includes/mobile_nav.php'; ?>
</body>
</html>
