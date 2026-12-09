# Forgot Password

## Files

| File | Purpose |
| --- | --- |
| `login.php` | "Forgot Password?" link under the password field |
| `forgot_password.php` | Email form; always answers "If that email is registered, a reset link has been sent." |
| `reset_password.php` | Opens from the emailed link; sets the new password |
| `includes/password_reset.php` | All reset logic: rate limit, token issue/lookup, reset, email bodies, CSRF |
| `includes/mailer.php` | Existing `sendEmail()` (PHPMailer). Now supports optional `MAIL_FROM_ADDRESS` and redacts reset tokens in the `MAIL_TEST_MODE` log |
| `includes/auth.php` | `enforceSessionVersion()` logs out sessions that started before a password reset |
| `config/db.php` | Existing PDO + SMTP settings; commented Mailtrap block added |
| `migrations/20261008_password_resets.php` | Creates the tables below |
| `tests/password_reset_test.php` | CLI test (temporary tables, no real data touched) |

## Database

Run once: `C:\xampp\php\php.exe migrations\20261008_password_resets.php`. It executes:

```sql
CREATE TABLE IF NOT EXISTS reserva_password_resets (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT(11) NOT NULL,
    token_hash CHAR(64) NOT NULL,          -- hash('sha256', $token); the plain token is never stored
    expires_at DATETIME NOT NULL,          -- NOW() + 30 minutes
    used TINYINT(1) NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY password_resets_token (token_hash),
    INDEX password_resets_user (user_id),
    FOREIGN KEY (user_id) REFERENCES reserva_users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Rate limiting: every request is logged, registered email or not.
CREATE TABLE IF NOT EXISTS reserva_password_reset_requests (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    email VARCHAR(100) NOT NULL,
    ip_address VARCHAR(45) NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX reset_requests_email (email, created_at),
    INDEX reset_requests_ip (ip_address, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Bumped on each reset; sessions holding an older value are logged out.
ALTER TABLE reserva_users ADD COLUMN session_version INT NOT NULL DEFAULT 0;
```

## Rules

- Tokens: `bin2hex(random_bytes(32))`, valid for 30 minutes, single use. A new request deletes the user's older tokens.
  Expiry is computed in MySQL (`NOW()`), so PHP/MySQL timezone differences don't matter.
- Rate limit: 5 requests per email per hour and 20 per IP per hour. Counted for unregistered emails too, so
  hitting the limit reveals nothing. Request rows older than a day are purged automatically.
- New password: at least 8 characters with an uppercase letter, a number, and a special character (same as `register.php`).
- On success, in one transaction: the password is rehashed with `PASSWORD_DEFAULT`, the token is marked used,
  other tokens are deleted, and `session_version` is incremented. The current browser session is cleared, a
  "Your password was changed" email is sent, and the user is sent to `login.php` with a success message.
- Google-only accounts (no password) can use this to add a password.

## Installing PHPMailer

PHPMailer 6.9.1 is already installed in `vendor/PHPMailer-6.9.1`, loaded by the hand-written `vendor/autoload.php`.
Use one of these only if you rebuild the project.

**Without Composer (current setup):**
1. Download the release zip from https://github.com/PHPMailer/PHPMailer/releases.
2. Extract it to `vendor/PHPMailer-6.9.1/`. Only `src/` is needed.
3. Keep `vendor/autoload.php` requiring `src/Exception.php`, `src/PHPMailer.php`, and `src/SMTP.php`.

**With Composer:**
1. Install Composer from https://getcomposer.org.
2. In the project folder, run `composer require phpmailer/phpmailer`. `composer.json` already lists it.
3. This **replaces** `vendor/autoload.php` with Composer's autoloader, which works with `includes/mailer.php` unchanged.
   You can then delete `vendor/PHPMailer-6.9.1/`.

## Testing locally (XAMPP + Mailtrap)

1. **Start XAMPP:** start Apache and MySQL in the XAMPP Control Panel.
2. **Run the migration:** `C:\xampp\php\php.exe migrations\20261008_password_resets.php`.
3. **Run the automated test:** `C:\xampp\php\php.exe tests\password_reset_test.php`, which should end in "28 checks passed."
4. **Create a Mailtrap inbox:** sign up at https://mailtrap.io, open Email Testing > Inboxes > *My Inbox* > SMTP Settings, and copy the username and password.
5. **Point the mailer at Mailtrap:** in `config/db.php`, comment out the four Gmail `MAIL_HOST/PORT/USERNAME/PASSWORD`
   lines, uncomment the Mailtrap block, and paste your credentials. Make sure `MAIL_TEST_MODE` is `false`.
   Mailtrap catches every message, so no real guest gets an email.
6. **Request a link:** open http://localhost/RESERVA/login.php, click **Forgot Password?**, and enter the email of a
   test account in `reserva_users`. Try an unknown email too; it shows the same message and sends nothing.
7. **Open the email:** in Mailtrap, open "Reset your password" and click **Reset Password**.
8. **Check validation:** submit a short password and then mismatched passwords; both show an error and the link stays valid.
9. **Reset:** enter a valid password twice. You land on the login page with a success message, and Mailtrap shows "Your password was changed".
   Log in with the new password.
10. **Check edge cases:**
    - Click the same email link again: "Link not valid".
    - Request two links; the first one no longer works.
    - To test expiry, run `UPDATE reserva_password_resets SET expires_at = NOW() - INTERVAL 1 MINUTE;` in phpMyAdmin, then open the link.
    - Submit 6 requests for one email within an hour; the 6th shows "Too many reset requests".
      To reset the limit, run `DELETE FROM reserva_password_reset_requests;`.
    - Log in on two browsers, reset from one, then refresh the other; it is logged out.
11. **Restore Gmail:** switch `config/db.php` back to the Gmail block when you're done.

`MAIL_TEST_MODE = true` writes emails to `logs/mail.log` instead of sending them. Reset tokens in that log are
replaced with `[redacted]`, so the link can't be used from the log; use Mailtrap to test the full flow.

## Known limitation

Sending email takes noticeably longer than skipping it, so someone timing responses could tell whether an
email is registered. Closing that gap needs a background mail queue, which this project doesn't have.
