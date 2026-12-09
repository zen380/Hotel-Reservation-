<?php
require_once 'config/db.php';
require_once 'includes/auth.php';
require_once 'includes/booking_navigation.php';

if (isLoggedIn()) { header('Location: ' . bookingAuthDestination($pdo, isAdmin() ? 'admin' : 'user', 'index.php#rooms')); exit; }

$error = $success = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $name = trim($_POST['name'] ?? '');
    $email = trim($_POST['email'] ?? '');
    $password = $_POST['password'] ?? '';
    $confirm = $_POST['confirm_password'] ?? '';

    if (!$name || !$email || !$password || !$confirm) {
        $error = 'Please fill in all fields.';
    } elseif (accountIsDeleted(['email' => $email])) {
        $error = 'Please use a valid personal email address.';
    } elseif ($password !== $confirm) {
        $error = 'Passwords do not match.';
    } elseif (strlen($password) < 8) {
        $error = 'Password must be at least 8 characters.';
    } elseif (!preg_match('/[A-Z]/', $password) || !preg_match('/[0-9]/', $password) || !preg_match('/[^a-zA-Z0-9]/', $password)) {
        $error = 'Password must contain at least 1 uppercase letter, 1 number, and 1 special character.';
    } else {
        $stmt = $pdo->prepare("SELECT id FROM reserva_users WHERE email = ?");
        $stmt->execute([$email]);
        if ($stmt->fetch()) {
            $error = 'Email already registered.';
        } else {
            $hashed = password_hash($password, PASSWORD_DEFAULT);
            $pdo->prepare("INSERT INTO reserva_users (name, email, password, role) VALUES (?, ?, ?, 'user')")
                ->execute([$name, $email, $hashed]);
            
            $newUserId = $pdo->lastInsertId();
            
            // Auto login
            session_regenerate_id(true);
            $_SESSION['user_id'] = $newUserId;
            $_SESSION['name'] = $name;
            $_SESSION['email'] = $email;
            $_SESSION['role'] = 'user';
            $_SESSION['avatar'] = '';
            $_SESSION['is_new_user'] = true;
            
            // Log history
            $ip = $_SERVER['REMOTE_ADDR'];
            $device = $_SERVER['HTTP_USER_AGENT'];
            $pdo->prepare("INSERT INTO reserva_login_history (user_id, ip_address, device, status) VALUES (?, ?, ?, 'successful')")->execute([$newUserId, $ip, $device]);
            
            header('Location: ' . bookingAuthDestination($pdo, 'user', 'index.php#rooms'));
            exit;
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
    <title>Register - RESERVA</title>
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
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>
                            Exclusive member-only rates
                        </li>
                        <li>
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M4 15s1-1 4-1 5 2 8 2 4-1 4-1V3s-1 1-4 1-5-2-8-2-4 1-4 1z"/><line x1="4" y1="22" x2="4" y2="15"/></svg>
                            Priority check-in & check-out
                        </li>
                        <li>
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/></svg>
                            Priority bookings & upgrades
                        </li>
                    </ul>
                    <div class="auth-img-tagline">Creating memories since 2026</div>
                </div>
            </div>
            <div class="auth-card">
                <div class="auth-logo">
                    <img src="assets/img/logo.png" alt="RESERVA">
                    <h1>RESERVA</h1>
                    <p>Create your account</p>
                </div>
                <?php if ($error): ?><div class="alert alert-danger"><?= $error ?></div><?php endif; ?>
                <?php if ($success): ?><div class="alert alert-success"><?= $success ?></div><?php endif; ?>
                <form method="POST">
                    <div class="form-group">
                        <label class="form-label">Full Name</label>
                        <input type="text" name="name" class="form-control" placeholder="Juan dela Cruz" value="<?= htmlspecialchars($_POST['name'] ?? '') ?>" required>
                    </div>
                    <div class="form-group">
                        <label class="form-label">Email Address</label>
                        <input type="email" name="email" class="form-control" placeholder="juandelacruz@email.com" value="<?= htmlspecialchars($_POST['email'] ?? '') ?>" required>
                    </div>
                    <div class="form-group">
                        <label class="form-label">Password</label>
                        <div class="password-input-wrap">
                            <input type="password" id="reg-password" name="password" class="form-control" placeholder="Min. 8 chars" pattern="(?=.*[A-Z])(?=.*\d)(?=.*[^a-zA-Z\d]).{8,}" required>
                            <button type="button" class="btn-eye" id="toggle-password" tabindex="-1">
                                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path><circle cx="12" cy="12" r="3"></circle></svg>
                            </button>
                        </div>
                        <div class="pwd-strength-bars" id="pwd-strength-bars">
                            <div class="pwd-strength-segment" id="pwd-bar-1"></div>
                            <div class="pwd-strength-segment" id="pwd-bar-2"></div>
                            <div class="pwd-strength-segment" id="pwd-bar-3"></div>
                            <div class="pwd-strength-segment" id="pwd-bar-4"></div>
                        </div>
                        <div class="pwd-helper-text" id="pwd-helper">Add at least 8 characters.</div>
                    </div>
                    <div class="form-group">
                        <label class="form-label">Confirm Password</label>
                        <div class="password-input-wrap">
                            <input type="password" id="reg-confirm" name="confirm_password" class="form-control" placeholder="Repeat password" required>
                            <button type="button" class="btn-eye" id="toggle-confirm" tabindex="-1">
                                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8z"></path><circle cx="12" cy="12" r="3"></circle></svg>
                            </button>
                        </div>
                    </div>
                    <button type="submit" id="reg-submit" class="btn btn-primary btn-full btn-lg mt-2" disabled>Create Account</button>
                    <div class="trust-indicators">
                        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="11" width="18" height="11" rx="2" ry="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>
                        Secure Registration &bull; SSL Protected
                    </div>
                </form>

                <p class="text-center mt-3 text-muted">
                    Already have an account? <a href="login.php" class="fw-bold auth-link-gold">Login</a>
                </p>
                <p class="text-center mt-1"><a href="index.php" class="back-link"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="vertical-align:-3px; margin-right:4px;"><line x1="19" y1="12" x2="5" y2="12"></line><polyline points="12 19 5 12 12 5"></polyline></svg>Back to Home</a></p>
            </div>
        </div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function() {
    const pwdInput = document.getElementById('reg-password');
    const bar1 = document.getElementById('pwd-bar-1');
    const bar2 = document.getElementById('pwd-bar-2');
    const bar3 = document.getElementById('pwd-bar-3');
    const bar4 = document.getElementById('pwd-bar-4');
    const bars = [bar1, bar2, bar3, bar4];
    const pwdHelper = document.getElementById('pwd-helper');
    const submitBtn = document.getElementById('reg-submit');

    function resetBars() {
        bars.forEach(b => {
            if (b) b.style.backgroundColor = '';
        });
    }

    pwdInput.addEventListener('input', function() {
        const val = pwdInput.value;
        let strength = 0;
        let msg = "Add at least 8 characters.";
        let color = "#ef4444"; // red
        
        const hasLength = val.length >= 8;
        const hasUpper = /[A-Z]/.test(val);
        const hasNumber = /[0-9]/.test(val);
        const hasSpecial = /[^a-zA-Z0-9]/.test(val);

        if (hasLength) strength++;
        if (hasUpper) strength++;
        if (hasNumber) strength++;
        if (hasSpecial) strength++;

        let label = "Weak";
        if (strength === 2) {
            label = "Fair";
            color = "#f97316"; // orange
        } else if (strength === 3) {
            label = "Strong";
            color = "#eab308"; // amber/yellow
        } else if (strength === 4) {
            label = "Excellent";
            color = "#10b981"; // emerald
        }

        if (!hasLength) {
            msg = "Include at least 8 characters.";
            color = "#ef4444";
            label = "Weak";
        } else if (!hasUpper) {
            msg = "Include one uppercase letter.";
            color = "#f97316";
        } else if (!hasNumber) {
            msg = "Add one number.";
            color = "#eab308";
        } else if (!hasSpecial) {
            msg = "Include one special character.";
            color = "#3b82f6";
        } else {
            msg = "✓ Your password is strong.";
            color = "#10b981";
            label = "Excellent";
        }

        // Handle empty state
        if (val.length === 0) {
            resetBars();
            pwdHelper.innerText = "Add at least 8 characters.";
            pwdHelper.style.color = "var(--text-muted)";
            submitBtn.disabled = true;
            return;
        }

        // Fill corresponding number of bars
        resetBars();
        for (let i = 0; i < strength; i++) {
            if (bars[i]) {
                bars[i].style.backgroundColor = color;
            }
        }

        pwdHelper.innerHTML = '<span style="font-weight: 700; color:' + color + ';">' + label + '</span> &bull; ' + msg;
        
        if (strength === 4) {
            pwdHelper.style.color = color;
            submitBtn.disabled = false;
        } else {
            pwdHelper.style.color = "var(--text-muted)";
            submitBtn.disabled = true;
        }
    });

    // Eye toggle
    function setupEye(btnId, inputId) {
        const btn = document.getElementById(btnId);
        const inp = document.getElementById(inputId);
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

    setupEye('toggle-password', 'reg-password');
    setupEye('toggle-confirm', 'reg-confirm');
});
</script>
</body>
</html>
