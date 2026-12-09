<?php
require_once 'config/db.php';
require_once 'includes/auth.php';
require_once 'includes/booking_navigation.php';

if (isLoggedIn()) {
    header('Location: ' . bookingAuthDestination($pdo, isAdmin() ? 'admin' : 'user'));
    exit;
}

$error = !empty($_GET['err']) ? trim($_GET['err']) : '';
$infoMsg = !empty($_GET['msg']) ? trim($_GET['msg']) : '';
if ($infoMsg === '' && !empty($_SESSION['booking_navigation'])) $infoMsg = 'Sign in to continue booking your selected room.';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $email = trim($_POST['email'] ?? '');
    $password = $_POST['password'] ?? '';

    if ($email && $password) {
        $stmt = $pdo->prepare("SELECT * FROM reserva_users WHERE email = ?");
        $stmt->execute([$email]);
        $user = $stmt->fetch();

        // Parse User Agent
        $ua = $_SERVER['HTTP_USER_AGENT'] ?? '';
        $os = 'Unknown';
        if (preg_match('/windows nt 10/i', $ua)) $os = 'Windows 11/10';
        elseif (preg_match('/windows nt/i', $ua)) $os = 'Windows';
        elseif (preg_match('/mac os x/i', $ua)) $os = 'macOS';
        elseif (preg_match('/linux/i', $ua)) $os = 'Linux';
        elseif (preg_match('/android/i', $ua)) $os = 'Android';
        elseif (preg_match('/iphone|ipad/i', $ua)) $os = 'iOS';

        $browser = 'Unknown';
        if (preg_match('/edg/i', $ua)) $browser = 'Microsoft Edge';
        elseif (preg_match('/chrome/i', $ua)) $browser = 'Chrome';
        elseif (preg_match('/safari/i', $ua)) $browser = 'Safari';
        elseif (preg_match('/firefox/i', $ua)) $browser = 'Firefox';

        $device = (preg_match('/mobile|android|iphone/i', $ua)) ? 'Mobile' : 'Desktop';
        $ip = $_SERVER['REMOTE_ADDR'] ?? 'Unknown';
        // Simulate a location for demonstration or try to use an API (we will use a static demo location since it's local)
        $location = 'Local Network';

        if ($user && password_verify($password, $user['password'])) {
            session_regenerate_id(true);
            unset($_SESSION['admin_pending'], $_SESSION['admin_csrf'], $_SESSION['admin_recovery_once']);
            $_SESSION['user_id'] = $user['id'];
            $_SESSION['name'] = $user['name'];
            $_SESSION['email'] = $user['email'];
            $_SESSION['role'] = $user['role'];
            $_SESSION['avatar'] = $user['avatar'];
            
            // Record successful login history
            $pdo->prepare("INSERT INTO reserva_login_history (user_id, ip_address, device, browser, os, location, status) VALUES (?, ?, ?, ?, ?, ?, 'successful')")
                ->execute([$user['id'], $ip, $device, $browser, $os, $location]);

            header('Location: ' . bookingAuthDestination($pdo, $user['role']));
            exit;
        } else {
            $error = 'Invalid email or password.';
            
            // Record failed login history if user exists
            if ($user) {
                $pdo->prepare("INSERT INTO reserva_login_history (user_id, ip_address, device, browser, os, location, status) VALUES (?, ?, ?, ?, ?, ?, 'failed')")
                    ->execute([$user['id'], $ip, $device, $browser, $os, $location]);
            }
        }
    } else {
        $error = 'Please fill in all fields.';
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <?php require_once __DIR__ . '/includes/favicon.php'; echo reservaFaviconLinks(); ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Login - RESERVA</title>
    <!-- Favicon / Browser Tab Icon -->
    <link rel="stylesheet" href="assets/css/style.css?v=<?= time() ?>">
</head>
<body class="auth-page">
<div class="auth-wrap aura-bg">
    <div class="aura-layer-1" aria-hidden="true"></div>
    <div class="aura-layer-2" aria-hidden="true"></div>
    <div class="aura-layer-3" aria-hidden="true"></div>
    <!-- Content wrapper sitting ABOVE the absolute gradient layers -->
    <div class="aura-content" style="position: relative; z-index: 1; width: 100%; display: flex; justify-content: center;">
        <div class="auth-split-container">
            <div class="auth-img">
                <div class="auth-img-inner">
                    <div class="auth-img-brand">
                        <img src="assets/img/logo.png" alt="RESERVA">
                        <span>RESERVA</span>
                    </div>
                    <div class="auth-img-content">
                        <h2>Luxury Starts Here.</h2>
                        <p>Reserve unforgettable stays<br>with confidence.</p>
                    </div>
                    <div class="auth-img-divider"></div>
                    <ul class="auth-img-features">
                        <li>
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="4" width="18" height="18" rx="2" ry="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg>
                            Real-time room availability
                        </li>
                        <li>
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/></svg>
                            Secure & encrypted payments
                        </li>
                        <li>
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/></svg>
                            Instant booking confirmation
                        </li>
                    </ul>
                    <div class="auth-img-tagline">Your luxury getaway awaits</div>
                </div>
            </div>
            <div class="auth-card">
                <div class="auth-logo">
                    <img src="assets/img/logo.png" alt="RESERVA">
                    <h1>RESERVA</h1>
                    <p>CIHM Hotel Reservation System</p>
                </div>
                <h2 class="card-title-md">Welcome back</h2>
                <?php if ($error): ?>
                    <div class="alert alert-danger">
                        <?= htmlspecialchars($error) ?>
                    </div>
                <?php endif; ?>
                <?php if ($infoMsg): ?><div class="alert alert-success"><?= htmlspecialchars($infoMsg) ?></div><?php endif; ?>
                <form method="POST">
                    <div class="form-group">
                        <label class="form-label">Email Address</label>
                        <input type="email" name="email" class="form-control" placeholder="JuanDelaCruz@email.com" value="<?= htmlspecialchars($_POST['email'] ?? '') ?>" required>
                    </div>
                    <div class="form-group">
                        <label class="form-label">Password</label>
                        <div class="password-input-wrap">
                            <input type="password" id="login-password" name="password" class="form-control" placeholder="••••••••" required>
                            <button type="button" class="btn-eye" id="toggle-login-password" tabindex="-1">
                                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path><circle cx="12" cy="12" r="3"></circle></svg>
                            </button>
                        </div>
                        <div style="text-align: right; margin-top: 6px; font-size: 0.9rem;">
                            <a href="forgot_password.php" class="auth-link-gold">Forgot Password?</a>
                        </div>
                    </div>
                    <button type="submit" class="btn btn-primary btn-full btn-lg mt-2">Login</button>
                </form>
                
                <p class="text-center mt-3 text-muted">
                    Don't have an account? <a href="register.php" class="fw-bold auth-link-gold">Register here</a>
                </p>
                <p class="text-center mt-1"><a href="index.php" class="back-link"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="vertical-align:-3px; margin-right:4px;"><line x1="19" y1="12" x2="5" y2="12"></line><polyline points="12 19 5 12 12 5"></polyline></svg>Back to Home</a></p>
            </div>
        </div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function() {
    const btn = document.getElementById('toggle-login-password');
    const inp = document.getElementById('login-password');
    if (btn && inp) {
        btn.addEventListener('click', () => {
            if (inp.type === 'password') {
                inp.type = 'text';
                btn.innerHTML = '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19m-6.72-1.07a3 3 0 1 1-4.24-4.24"></path><line x1="1" y1="1" x2="23" y2="23"></line></svg>';
            } else {
                inp.type = 'password';
                btn.innerHTML = '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path><circle cx="12" cy="12" r="3"></circle></svg>';
            }
        });
    }
});
</script>
</body>
</html>
