<?php
require_once 'config/db.php';
require_once 'includes/auth.php';
require_once 'includes/password_reset.php';

// The token arrives in the URL (?token=...) and is carried through the form in a hidden field.
// Keep the page out of caches and stop the browser sending this URL as a Referer.
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');

$token = (string)($_POST['token'] ?? $_GET['token'] ?? '');
$formError = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!prCsrfValid($_POST)) {
        $formError = 'Your form expired. Please try again.';
    } else {
        try {
            $user = prResetPassword($pdo, $token, (string)($_POST['password'] ?? ''), (string)($_POST['confirm_password'] ?? ''));
            prSendChangedNotice($user);

            // End this browser's session too; other devices are logged out by the session_version bump.
            $_SESSION = [];
            session_regenerate_id(true);

            header('Location: login.php?msg=' . urlencode('Your password has been reset. Please log in with your new password.'));
            exit;
        } catch (InvalidArgumentException $e) {
            $formError = $e->getMessage();       // weak password or mismatch: show the form again
        } catch (PDOException $e) {
            error_log('Password reset failed: ' . $e->getMessage());
            $formError = 'Something went wrong. Please try again in a few minutes.';
        } catch (RuntimeException $e) {
            // Link became invalid (expired or used); the check below shows the error card.
        }
    }
}

$reset = prFindReset($pdo, $token);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <?php require_once __DIR__ . '/includes/favicon.php'; echo reservaFaviconLinks(); ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="referrer" content="no-referrer">
    <title>Reset Password - RESERVA</title>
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

            <?php if (!$reset): ?>
                <h2 class="card-title-md">Link not valid</h2>
                <div class="alert alert-danger">This reset link is invalid, has expired, or was already used.</div>
                <p class="text-muted">Reset links work once and expire after <?= PR_TOKEN_MINUTES ?> minutes. Requesting a new link cancels older ones.</p>
                <a href="forgot_password.php" class="btn btn-primary btn-full btn-lg mt-2">Request a New Link</a>
            <?php else: ?>
                <h2 class="card-title-md">Choose a new password</h2>
                <p class="text-muted">For <strong><?= prEscape($reset['email']) ?></strong></p>
                <?php if ($formError): ?><div class="alert alert-danger"><?= prEscape($formError) ?></div><?php endif; ?>
                <form method="POST" action="reset_password.php">
                    <input type="hidden" name="csrf" value="<?= prEscape(prCsrf()) ?>">
                    <input type="hidden" name="token" value="<?= prEscape($token) ?>">
                    <div class="form-group">
                        <label class="form-label" for="new-password">New Password</label>
                        <div class="password-input-wrap">
                            <input type="password" id="new-password" name="password" class="form-control" placeholder="Min. 8 chars" minlength="8" autocomplete="new-password" required autofocus>
                            <button type="button" class="btn-eye" data-toggle="new-password" tabindex="-1" aria-label="Show password">
                                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path><circle cx="12" cy="12" r="3"></circle></svg>
                            </button>
                        </div>
                        <small class="text-muted">At least 8 characters, with an uppercase letter, a number, and a special character.</small>
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="confirm-password">Confirm Password</label>
                        <div class="password-input-wrap">
                            <input type="password" id="confirm-password" name="confirm_password" class="form-control" placeholder="Repeat password" minlength="8" autocomplete="new-password" required>
                            <button type="button" class="btn-eye" data-toggle="confirm-password" tabindex="-1" aria-label="Show password">
                                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path><circle cx="12" cy="12" r="3"></circle></svg>
                            </button>
                        </div>
                    </div>
                    <button type="submit" class="btn btn-primary btn-full btn-lg mt-2">Reset Password</button>
                </form>
            <?php endif; ?>

            <p class="text-center mt-3"><a href="login.php" class="back-link"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="vertical-align:-3px; margin-right:4px;"><line x1="19" y1="12" x2="5" y2="12"></line><polyline points="12 19 5 12 12 5"></polyline></svg>Back to Login</a></p>
        </div>
    </div>
</div>

<script>
document.querySelectorAll('[data-toggle]').forEach(function (btn) {
    btn.addEventListener('click', function () {
        const inp = document.getElementById(btn.dataset.toggle);
        inp.type = inp.type === 'password' ? 'text' : 'password';
    });
});
</script>
</body>
</html>
