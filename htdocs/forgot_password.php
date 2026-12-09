<?php
require_once 'config/db.php';
require_once 'includes/auth.php';
require_once 'includes/password_reset.php';

$error = '';
$sent = false;
$email = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $email = trim((string)($_POST['email'] ?? ''));
    if (!prCsrfValid($_POST)) {
        $error = 'Your form expired. Please try again.';
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 100) {
        $error = 'Please enter a valid email address.';
    } else {
        // Pilot Testing Protection: Block administrative password resets during testing
        if (defined('PILOT_TESTING_LOCK') && PILOT_TESTING_LOCK) {
            $roleStmt = $pdo->prepare("SELECT role FROM reserva_users WHERE email = ? LIMIT 1");
            $roleStmt->execute([$email]);
            $foundRole = $roleStmt->fetchColumn();
            if ($foundRole === 'admin') {
                $error = 'Administrative password resets are locked during Pilot Testing to protect system access. Please contact the research leads.';
            }
        }

        if (!$error) {
            try {
                if (prRequestReset($pdo, $email, $_SERVER['REMOTE_ADDR'] ?? 'unknown')) {
                    $sent = true;
                } else {
                    $error = 'Too many reset requests. Please wait an hour and try again.';
                }
            } catch (Throwable $e) {
                error_log('Password reset request failed: ' . $e->getMessage());
                $error = 'Something went wrong. Please try again in a few minutes.';
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <?php require_once __DIR__ . '/includes/favicon.php'; echo reservaFaviconLinks(); ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Forgot Password - RESERVA</title>
    <!-- Favicon / Browser Tab Icon -->
    <link rel="stylesheet" href="assets/css/style.css?v=<?= time() ?>">
</head>
<body class="auth-page">
<div class="auth-wrap aura-bg">
    <div class="aura-layer-1" aria-hidden="true"></div>
    <div class="aura-layer-2" aria-hidden="true"></div>
    <div class="aura-layer-3" aria-hidden="true"></div>
    <div class="aura-content" style="position: relative; z-index: 1; width: 100%; display: flex; justify-content: center;">
        <div class="auth-card">
            <div class="auth-logo">
                <img src="assets/img/logo.png" alt="RESERVA">
                <h1>RESERVA</h1>
                <p>CIHM Hotel Reservation System</p>
            </div>
            <h2 class="card-title-md">Forgot your password?</h2>

            <?php if ($sent): ?>
                <!-- Same message for registered and unregistered emails, so the page never reveals which accounts exist. -->
                <div class="alert alert-success">If that email is registered, a reset link has been sent.</div>
                <p class="text-muted">The link expires in <?= PR_TOKEN_MINUTES ?> minutes. Check your spam folder if it doesn't arrive.</p>
            <?php else: ?>
                <?php if ($error): ?><div class="alert alert-danger"><?= prEscape($error) ?></div><?php endif; ?>
                <p class="text-muted">Enter the email address you use to log in and we'll send you a link to reset your password.</p>
                <form method="POST" action="forgot_password.php">
                    <input type="hidden" name="csrf" value="<?= prEscape(prCsrf()) ?>">
                    <div class="form-group">
                        <label class="form-label" for="reset-email">Email Address</label>
                        <input type="email" id="reset-email" name="email" class="form-control" placeholder="JuanDelaCruz@email.com" value="<?= prEscape($email) ?>" maxlength="100" autocomplete="email" required autofocus>
                    </div>
                    <button type="submit" class="btn btn-primary btn-full btn-lg mt-2">Send Reset Link</button>
                </form>
            <?php endif; ?>

            <p class="text-center mt-3"><a href="login.php" class="back-link"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="vertical-align:-3px; margin-right:4px;"><line x1="19" y1="12" x2="5" y2="12"></line><polyline points="12 19 5 12 12 5"></polyline></svg>Back to Login</a></p>
        </div>
    </div>
</div>
</body>
</html>
