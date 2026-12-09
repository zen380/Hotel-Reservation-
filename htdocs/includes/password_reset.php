<?php
// Forgot-password flow: issuing reset links, validating them, and changing the password.
// forgot_password.php and reset_password.php only handle the HTTP side and call these.
require_once __DIR__ . '/mailer.php';

const PR_TOKEN_MINUTES = 30;     // reset links expire after this many minutes
const PR_MAX_PER_EMAIL = 5;      // reset requests allowed per email per hour
const PR_MAX_PER_IP    = 20;     // reset requests allowed per IP per hour (stops spraying many emails)

function prEscape($value): string {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function prCsrf(): string {
    return $_SESSION['reset_csrf'] ??= bin2hex(random_bytes(32));
}

function prCsrfValid(array $input): bool {
    return isset($_SESSION['reset_csrf']) && is_string($input['csrf'] ?? null)
        && hash_equals($_SESSION['reset_csrf'], $input['csrf']);
}

// Same rules as register.php, so a reset cannot set a weaker password than sign-up allows.
function prPasswordError(string $password, string $confirm): ?string {
    if (strlen($password) < 8) {
        return 'Password must be at least 8 characters.';
    }
    if (!preg_match('/[A-Z]/', $password) || !preg_match('/[0-9]/', $password) || !preg_match('/[^a-zA-Z0-9]/', $password)) {
        return 'Password must include an uppercase letter, a number, and a special character.';
    }
    if ($password !== $confirm) {
        return 'Passwords do not match.';
    }
    return null;
}

/**
 * Records a reset request and, if the email belongs to an account, emails a reset link.
 * Returns false only when the request was rate limited. The caller shows the same
 * message whether or not the email is registered.
 */
function prRequestReset(PDO $pdo, string $email, string $ip, ?callable $send = null): bool {
    $send = $send ?? 'sendEmail';
    $email = strtolower(trim($email));

    // Rate limit counts every request, registered or not, so the limit itself reveals nothing.
    $pdo->exec("DELETE FROM reserva_password_reset_requests WHERE created_at < NOW() - INTERVAL 1 DAY");
    $stmt = $pdo->prepare("SELECT
            (SELECT COUNT(*) FROM reserva_password_reset_requests WHERE email = ? AND created_at > NOW() - INTERVAL 1 HOUR),
            (SELECT COUNT(*) FROM reserva_password_reset_requests WHERE ip_address = ? AND created_at > NOW() - INTERVAL 1 HOUR)");
    $stmt->execute([$email, $ip]);
    [$byEmail, $byIp] = $stmt->fetch(PDO::FETCH_NUM);
    if ($byEmail >= PR_MAX_PER_EMAIL || $byIp >= PR_MAX_PER_IP) {
        return false;
    }
    $pdo->prepare("INSERT INTO reserva_password_reset_requests (email, ip_address) VALUES (?, ?)")
        ->execute([$email, $ip]);

    $stmt = $pdo->prepare("SELECT id, name, email FROM reserva_users WHERE email = ?");
    $stmt->execute([$email]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$user) {
        return true;
    }

    // The plain token only ever exists in this request and in the emailed link.
    $token = bin2hex(random_bytes(32));
    $pdo->beginTransaction();
    try {
        $pdo->prepare("DELETE FROM reserva_password_resets WHERE user_id = ?")->execute([$user['id']]);
        $pdo->prepare("INSERT INTO reserva_password_resets (user_id, token_hash, expires_at)
                       VALUES (?, ?, NOW() + INTERVAL " . PR_TOKEN_MINUTES . " MINUTE)")
            ->execute([$user['id'], hash('sha256', $token)]);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }

    $link = SITE_URL . '/reset_password.php?token=' . $token;
    if (!$send($user['email'], $user['name'], HOTEL_NAME . ' - Reset your password', prResetEmailBody($user['name'], $link))) {
        error_log('Password reset email could not be sent for user #' . $user['id']);
    }
    return true;
}

/**
 * Looks up an unused, unexpired reset by its plain token. Returns the reset joined with
 * the user's name and email, or null. Pass $lock = true inside a transaction.
 */
function prFindReset(PDO $pdo, string $token, bool $lock = false): ?array {
    if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
        return null;
    }
    $hash = hash('sha256', $token);
    $stmt = $pdo->prepare("SELECT r.id, r.user_id, r.token_hash, u.name, u.email
        FROM reserva_password_resets r
        JOIN reserva_users u ON u.id = r.user_id
        WHERE r.token_hash = ? AND r.used = 0 AND r.expires_at > NOW()" . ($lock ? " FOR UPDATE" : ""));
    $stmt->execute([$hash]);
    $reset = $stmt->fetch(PDO::FETCH_ASSOC);
    return $reset && hash_equals($reset['token_hash'], $hash) ? $reset : null;
}

/**
 * Sets the new password and consumes the token. Throws InvalidArgumentException for a
 * password that fails validation and RuntimeException when the link is no longer valid.
 * Returns the reset row (user_id, name, email) on success.
 */
function prResetPassword(PDO $pdo, string $token, string $password, string $confirm): array {
    if ($error = prPasswordError($password, $confirm)) {
        throw new InvalidArgumentException($error);
    }
    $pdo->beginTransaction();
    try {
        // Row lock stops two simultaneous submissions from both using the same link.
        $reset = prFindReset($pdo, $token, true);
        if (!$reset) {
            throw new RuntimeException('This reset link is invalid, has expired, or was already used.');
        }
        // session_version + 1 logs out every existing session for this account (see includes/auth.php).
        $pdo->prepare("UPDATE reserva_users SET password = ?, session_version = session_version + 1 WHERE id = ?")
            ->execute([password_hash($password, PASSWORD_DEFAULT), $reset['user_id']]);
        $pdo->prepare("UPDATE reserva_password_resets SET used = 1 WHERE id = ?")->execute([$reset['id']]);
        $pdo->prepare("DELETE FROM reserva_password_resets WHERE user_id = ? AND id <> ?")
            ->execute([$reset['user_id'], $reset['id']]);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
    return $reset;
}

function prSendChangedNotice(array $user, ?callable $send = null): void {
    $send = $send ?? 'sendEmail';
    if (!$send($user['email'], $user['name'], HOTEL_NAME . ' - Your password was changed', prChangedEmailBody($user['name']))) {
        error_log('Password changed notice could not be sent for user #' . $user['user_id']);
    }
}

function prEmailLayout(string $heading, string $content): string {
    return "
    <div style='background:#F8FAFC; padding:40px 20px; font-family:\"Helvetica Neue\", Helvetica, Arial, sans-serif; color:#334155;'>
      <div style='max-width:560px; margin:0 auto; background:#FFFFFF; border-radius:16px; overflow:hidden; box-shadow:0 10px 25px rgba(0,0,0,0.05);'>
        <div style='background:linear-gradient(135deg, #0B192C 0%, #1a365d 100%); padding:32px 30px; text-align:center;'>
          <h1 style='color:#FFFFFF; margin:0; font-size:24px; letter-spacing:2px; text-transform:uppercase;'>" . prEscape(HOTEL_NAME) . "</h1>
        </div>
        <div style='padding:32px 30px; font-size:15px; line-height:1.6;'>
          <h2 style='color:#0F172A; margin:0 0 16px; font-size:20px;'>" . prEscape($heading) . "</h2>
          {$content}
        </div>
      </div>
    </div>";
}

function prResetEmailBody(string $name, string $link): string {
    $safeLink = prEscape($link);
    return prEmailLayout('Reset your password', "
        <p>Hello " . prEscape($name) . ",</p>
        <p>We received a request to reset the password for your account. Click the button below to choose a new one. This link expires in " . PR_TOKEN_MINUTES . " minutes and can be used once.</p>
        <p style='text-align:center; margin:28px 0;'>
          <a href='{$safeLink}' style='background:#1a365d; color:#FFFFFF; padding:12px 28px; border-radius:8px; text-decoration:none; font-weight:600;'>Reset Password</a>
        </p>
        <p style='font-size:13px; color:#64748B;'>If the button doesn't work, copy this link into your browser:<br><span style='word-break:break-all;'>{$safeLink}</span></p>
        <p style='font-size:13px; color:#64748B;'>If you didn't request this, you can ignore this email. Your password won't change.</p>");
}

function prChangedEmailBody(string $name): string {
    return prEmailLayout('Your password was changed', "
        <p>Hello " . prEscape($name) . ",</p>
        <p>Your password was changed on " . prEscape(date('F d, Y \a\t g:i A')) . ". All devices that were signed in to your account have been signed out.</p>
        <p>If you made this change, no further action is needed.</p>
        <p><strong>If you did not change your password</strong>, reset it immediately from the login page and contact us at " . prEscape(HOTEL_EMAIL) . ".</p>");
}
