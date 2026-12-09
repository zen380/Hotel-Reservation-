<?php
// All settings writes pass through this module. No session-wide PIN unlock exists.
function adminCsrf(): string {
    return $_SESSION['admin_csrf'] ??= bin2hex(random_bytes(32));
}
function adminCheckCsrf(array $input): void {
    if (!is_string($input['csrf'] ?? null) || !hash_equals(adminCsrf(), $input['csrf'])) {
        throw new RuntimeException('Your form expired. Refresh the page and try again.');
    }
}
function adminAudit(PDO $pdo, int $id, string $event, array $changes = []): void {
    $pdo->prepare('INSERT INTO reserva_admin_audit (user_id,event,changes_json,ip_address,created_at) VALUES (?,?,?,?,UTC_TIMESTAMP())')
        ->execute([$id, $event, json_encode($changes, JSON_THROW_ON_ERROR), substr($_SERVER['REMOTE_ADDR'] ?? 'CLI', 0, 45)]);
}
function adminSecurityState(PDO $pdo, int $id): array {
    $pdo->prepare('INSERT IGNORE INTO reserva_admin_security (user_id) VALUES (?)')->execute([$id]);
    $q = $pdo->prepare('SELECT * FROM reserva_admin_security WHERE user_id=?');
    $q->execute([$id]);
    return $q->fetch();
}
function adminLock(PDO $pdo, int $id): array {
    $q = $pdo->prepare('SELECT * FROM reserva_admin_security WHERE user_id=? FOR UPDATE');
    $q->execute([$id]);
    $state = $q->fetch();
    if (!$state) throw new RuntimeException('Security setup is unavailable. Contact the system owner.');
    if ($state['locked_until'] && strtotime($state['locked_until'] . ' UTC') > time()) {
        throw new RuntimeException('Too many attempts. Try again after ' . $state['locked_until'] . ' UTC.');
    }
    return $state;
}
function adminLockedUser(PDO $pdo, int $id): array {
    $q = $pdo->prepare('SELECT * FROM reserva_users WHERE id=? FOR UPDATE');
    $q->execute([$id]);
    $user = $q->fetch();
    if (!$user || $user['role'] !== 'admin') throw new RuntimeException('Administrator access is required.');
    return $user;
}
function adminFailed(PDO $pdo, int $id, array $state): void {
    $attempts = $state['locked_until'] && strtotime($state['locked_until'] . ' UTC') <= time() ? 1 : (int)$state['failed_attempts'] + 1;
    $until = $attempts >= 5 ? gmdate('Y-m-d H:i:s', time() + 900) : null;
    $pdo->prepare('UPDATE reserva_admin_security SET failed_attempts=?,locked_until=? WHERE user_id=?')->execute([$attempts, $until, $id]);
    adminAudit($pdo, $id, $until ? 'verification_locked' : 'verification_failed');
    // Failed attempts must survive the rollback of the requested operation.
    $pdo->commit();
    throw new RuntimeException($until ? 'Too many attempts. Verification is locked for 15 minutes.' : 'Verification failed. Check your credentials and try again.');
}
function adminValidPin(string $pin): bool {
    return preg_match('/^[0-9]{6}$/D', $pin) && !preg_match('/^(.)\1{5}$/', $pin)
        && !in_array($pin, ['654321', '012345', '543210'], true);
}
function adminSetPin(PDO $pdo, int $id, array $input, string $mode): string {
    adminCheckCsrf($input);
    $pin = (string)($input['new_pin'] ?? '');
    if (!adminValidPin($pin) || $pin !== ($input['confirm_pin'] ?? '')) {
        throw new RuntimeException('Use matching six-digit PINs. Avoid repeated digits and simple sequences.');
    }
    $pdo->beginTransaction();
    try {
        $state = adminLock($pdo, $id);
        $user = adminLockedUser($pdo, $id);
        $valid = password_verify((string)($input['current_password'] ?? ''), $user['password']);
        if ($mode === 'enroll') {
            if ($state['pin_hash']) throw new RuntimeException('A PIN is already configured. Use Change PIN.');
        } elseif ($mode === 'change_pin') {
            $valid = $valid && $state['pin_hash'] && password_verify((string)($input['pin'] ?? ''), $state['pin_hash']);
        } elseif ($mode === 'recover_pin') {
            $code = strtoupper(preg_replace('/[\s-]/', '', (string)($input['recovery_code'] ?? '')));
            $valid = $valid && $state['recovery_hash'] && password_verify($code, $state['recovery_hash']);
        } else { throw new RuntimeException('Invalid security action.'); }
        if (!$valid) adminFailed($pdo, $id, $state);
        if ($state['pin_hash'] && password_verify($pin, $state['pin_hash'])) throw new RuntimeException('Choose a different PIN.');
        $recovery = strtoupper(bin2hex(random_bytes(16)));
        $pdo->prepare('UPDATE reserva_admin_security SET pin_hash=?,recovery_hash=?,failed_attempts=0,locked_until=NULL,version=version+1,updated_at=UTC_TIMESTAMP() WHERE user_id=?')
            ->execute([password_hash($pin, PASSWORD_DEFAULT), password_hash($recovery, PASSWORD_DEFAULT), $id]);
        adminAudit($pdo, $id, $mode);
        $pdo->commit();
        unset($_SESSION['admin_pending']);
        session_regenerate_id(true);
        $_SESSION['admin_csrf'] = bin2hex(random_bytes(32));
        return implode('-', str_split($recovery, 4));
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}
function adminSettingFields(): array {
    return [
        'hotel' => ['hotel_name' => 'Hotel name', 'hotel_email' => 'Hotel email', 'hotel_phone' => 'Phone', 'hotel_address' => 'Address'],
        'policies' => ['checkin_time' => 'Check-in time', 'checkout_time' => 'Check-out time', 'timezone' => 'Timezone', 'currency' => 'Currency', 'language' => 'Language', 'date_format' => 'Date format', 'cancel_policy_hours' => 'Cancellation notice (hours)', 'reservation_prefix' => 'Reservation prefix'],
        'payments' => ['tax_rate' => 'Tax rate (%)', 'deposit_percent' => 'Deposit (%)', 'invoice_prefix' => 'Invoice prefix', 'payment_gateway' => 'Payment gateway', 'refund_processing' => 'Refund processing']
    ];
}
function adminSettings(PDO $pdo, bool $lock = false): array {
    return $pdo->query('SELECT setting_key,setting_value FROM reserva_settings ORDER BY setting_key' . ($lock ? ' FOR UPDATE' : ''))->fetchAll(PDO::FETCH_KEY_PAIR);
}
function adminValidateValue(string $key, string $value): void {
    if (mb_strlen($value) > 255 || $value === '') throw new RuntimeException('Complete all fields using at most 255 characters.');
    $limits = ['name'=>100,'email'=>100,'phone'=>20];
    if (isset($limits[$key]) && mb_strlen($value) > $limits[$key]) throw new RuntimeException(ucfirst($key) . ' is too long.');
    $options = ['timezone' => ['Asia/Manila','UTC','America/New_York'], 'currency' => ['PHP','USD','EUR'], 'language' => ['en','es'], 'date_format' => ['Y-m-d','M d, Y','d/m/Y'], 'payment_gateway' => ['front_desk'], 'refund_processing' => ['manual'], 'theme_pref' => ['light','dark','system'], 'email_alerts' => ['0','1']];
    if (isset($options[$key]) && !in_array($value, $options[$key], true)) throw new RuntimeException('Invalid option for ' . $key . '.');
    if (in_array($key, ['hotel_email','email'], true) && !filter_var($value, FILTER_VALIDATE_EMAIL)) throw new RuntimeException('Enter a valid email address.');
    if (in_array($key, ['tax_rate','deposit_percent'], true) && (!is_numeric($value) || $value < 0 || $value > 100)) throw new RuntimeException('Percentages must be between 0 and 100.');
    if ($key === 'cancel_policy_hours' && (!ctype_digit($value) || (int)$value > 8760)) throw new RuntimeException('Cancellation notice must be between 0 and 8760 hours.');
    if (in_array($key, ['checkin_time','checkout_time'], true) && !preg_match('/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/D', $value)) throw new RuntimeException('Enter a valid time.');
    if (in_array($key, ['invoice_prefix','reservation_prefix'], true) && !preg_match('/^[A-Za-z0-9-]{1,12}$/D', $value)) throw new RuntimeException('Prefixes may contain 1-12 letters, digits or hyphens.');
}
function adminCreateDraft(PDO $pdo, int $id, array $user, array $settings, array $input, array $file = []): bool {
    adminCheckCsrf($input);
    $state = adminSecurityState($pdo, $id);
    $section = (string)($input['section'] ?? '');
    // Theme preference does not require a security PIN and saves immediately
    $themeChanged = false;
    if (isset($input['theme_pref']) && in_array($input['theme_pref'], ['light', 'dark', 'system'], true)) {
        if (($user['theme_pref'] ?? '') !== $input['theme_pref']) {
            $pdo->prepare('UPDATE reserva_users SET theme_pref = ? WHERE id = ?')->execute([$input['theme_pref'], $id]);
            $_SESSION['theme_pref'] = $input['theme_pref'];
            $themeChanged = true;
        }
    }
    $fields = $section === 'personal' ? ['name'=>'Full name','email'=>'Email','phone'=>'Phone','email_alerts'=>'Email alerts'] : (adminSettingFields()[$section] ?? null);
    if ($section === 'password') $fields = [];
    if ($fields === null) throw new RuntimeException('Invalid settings section.');
    $changes = [];
    foreach ($fields as $key => $label) {
        if (!isset($input[$key]) || !is_string($input[$key])) throw new RuntimeException('Incomplete form. Refresh and try again.');
        $value = trim($input[$key]);
        if (!($key === 'phone' && $value === '')) adminValidateValue($key, $value);
        $old = (string)($section === 'personal' ? ($user[$key] ?? '') : ($settings[$key] ?? ''));
        if ($old !== $value) $changes[$key] = ['label'=>$label,'old'=>$old,'new'=>$value];
    }
    if ($section === 'password' || ($section === 'personal' && !empty($input['new_password']))) {
        $password = (string)($input['new_password'] ?? '');
        if (strlen($password) < 12 || strlen($password) > 72 || $password !== ($input['confirm_password'] ?? '')) throw new RuntimeException('Use matching passwords with 12-72 characters.');
        $changes['password'] = ['label'=>'Password','old'=>$user['password'],'new'=>password_hash($password, PASSWORD_DEFAULT)];
    }
    $avatar = null;
    if ($section === 'personal' && ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
        if (($file['error'] ?? 1) !== UPLOAD_ERR_OK || $file['size'] > 2 * 1024 * 1024 || !is_uploaded_file($file['tmp_name'])) throw new RuntimeException('Choose a JPG or PNG avatar smaller than 2 MB.');
        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
        $size = @getimagesize($file['tmp_name']);
        if (!in_array($mime, ['image/jpeg','image/png'], true) || !$size || $size[0] > 4096 || $size[1] > 4096) throw new RuntimeException('Choose a valid JPG or PNG image, at most 4096 pixels wide and high.');
        $avatar = base64_encode(file_get_contents($file['tmp_name']));
        $changes['avatar'] = ['label'=>'Profile photo','old'=>$user['avatar'] ?? '', 'new'=>'avatar_' . bin2hex(random_bytes(16)) . ($mime === 'image/png' ? '.png' : '.jpg')];
    }
    if (!$changes) {
        if ($themeChanged) return false;
        throw new RuntimeException('There are no changes to save.');
    }
    if (!$state['pin_hash']) throw new RuntimeException('Set up your Security PIN before changing settings.');
    $_SESSION['admin_pending'] = ['id'=>bin2hex(random_bytes(24)), 'user_id'=>$id, 'section'=>$section, 'changes'=>$changes, 'avatar'=>$avatar, 'expires'=>time()+600, 'version'=>(int)$state['version'], 'password_version'=>hash('sha256', $user['password'])];
    return true;
}
function adminSendEmailCode(PDO $pdo, int $id, array $input): void {
    adminCheckCsrf($input);
    $draft = $_SESSION['admin_pending'] ?? [];
    if (($draft['user_id'] ?? 0) !== $id || ($draft['expires'] ?? 0) < time() || empty($draft['changes']['email'])) throw new RuntimeException('Review your email change first.');
    if (defined('MAIL_TEST_MODE') && MAIL_TEST_MODE) throw new RuntimeException('Email verification requires live email delivery. No code was logged.');
    $pdo->beginTransaction();
    try {
        $state = adminLock($pdo, $id);
        $user = adminLockedUser($pdo, $id);
        if (!password_verify((string)($input['pin'] ?? ''), $state['pin_hash'] ?? '') || !password_verify((string)($input['current_password'] ?? ''), $user['password'])) adminFailed($pdo, $id, $state);
        if ($state['email_sent_at'] && strtotime($state['email_sent_at'] . ' UTC') > time()-60) throw new RuntimeException('Wait one minute before requesting another code.');
        $pdo->prepare('UPDATE reserva_admin_security SET email_sent_at=UTC_TIMESTAMP() WHERE user_id=?')->execute([$id]);
        $pdo->commit();
    } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
    $code = (string)random_int(100000, 999999);
    unset($_SESSION['admin_pending']['email_code_hash']);
    require_once __DIR__ . '/mailer.php';
    if (!sendEmail($draft['changes']['email']['new'], $user['name'], 'RESERVA: verify your new admin email', '<p>Your verification code is <strong>' . $code . '</strong>. It expires in five minutes. Your settings have not changed.</p>')) throw new RuntimeException('Email could not be delivered. Your settings are unchanged.');
    $_SESSION['admin_pending']['email_code_hash'] = password_hash($code, PASSWORD_DEFAULT);
    $_SESSION['admin_pending']['email_code_expires'] = time()+300;
}
function adminCommitDraft(PDO $pdo, int $id, array $input): void {
    adminCheckCsrf($input);
    $draft = $_SESSION['admin_pending'] ?? [];
    if (($draft['user_id'] ?? 0) !== $id || ($draft['expires'] ?? 0) < time() || !is_string($input['draft_id'] ?? null) || !hash_equals($draft['id'] ?? '', $input['draft_id'])) {
        throw new RuntimeException('This review expired or was replaced. Review your changes again.');
    }
    $newFile = null;
    $pdo->beginTransaction();
    try {
        $state = adminLock($pdo, $id);
        $user = adminLockedUser($pdo, $id);
        if ((int)$state['version'] !== $draft['version'] || !hash_equals($draft['password_version'], hash('sha256', $user['password']))) throw new RuntimeException('Account security changed. Review your changes again.');
        $valid = $state['pin_hash'] && password_verify((string)($input['pin'] ?? ''), $state['pin_hash']);
        if (isset($draft['changes']['email']) || isset($draft['changes']['password'])) $valid = $valid && password_verify((string)($input['current_password'] ?? ''), $user['password']);
        if (isset($draft['changes']['email'])) $valid = $valid && ($draft['email_code_expires'] ?? 0) >= time() && password_verify((string)($input['email_code'] ?? ''), $draft['email_code_hash'] ?? '');
        if (!$valid) adminFailed($pdo, $id, $state);
        $accountChange = in_array($draft['section'], ['personal','password'], true);
        $source = $accountChange ? $user : adminSettings($pdo, true);
        $audit = [];
        foreach ($draft['changes'] as $key => $change) {
            if ((string)($source[$key] ?? '') !== (string)$change['old']) throw new RuntimeException('These settings changed since your review. Reload and review again.');
            $audit[$key] = in_array($key, ['password','avatar'], true) ? ['old'=>'Hidden','new'=>'Updated'] : ['old'=>$change['old'],'new'=>$change['new']];
        }
        if ($accountChange) {
            $allowed = $draft['section'] === 'password' ? ['password'] : ['name','email','phone','theme_pref','email_alerts','password','avatar'];
            foreach ($draft['changes'] as $key => $change) {
                if (!in_array($key, $allowed, true)) throw new RuntimeException('Invalid account field.');
                $pdo->prepare("UPDATE reserva_users SET `$key`=? WHERE id=? AND role='admin'")->execute([$change['new'], $id]);
            }
            if ($draft['avatar']) {
                $dir = __DIR__ . '/../assets/uploads/';
                if (!is_dir($dir)) { @mkdir($dir, 0755, true); }
                $newFile = $dir . $draft['changes']['avatar']['new'];
                if (file_put_contents($newFile, base64_decode($draft['avatar'], true), LOCK_EX) === false) throw new RuntimeException('The profile photo could not be saved.');
            }
        } else {
            $allowed = adminSettingFields()[$draft['section']] ?? [];
            foreach ($draft['changes'] as $key => $change) {
                if (!isset($allowed[$key])) throw new RuntimeException('Invalid settings field.');
                $pdo->prepare('INSERT INTO reserva_settings (setting_key,setting_value) VALUES (?,?) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)')->execute([$key, $change['new']]);
            }
        }
        adminAudit($pdo, $id, 'settings_' . $draft['section'], $audit);
        $pdo->prepare('UPDATE reserva_admin_security SET failed_attempts=0,locked_until=NULL,version=version+1,updated_at=UTC_TIMESTAMP() WHERE user_id=?')->execute([$id]);
        $pdo->commit();
        unset($_SESSION['admin_pending']);
        if ($draft['section'] === 'personal') {
            foreach (['name','email','avatar'] as $key) if (isset($draft['changes'][$key])) $_SESSION[$key] = $draft['changes'][$key]['new'];
        }
        session_regenerate_id(true);
        $_SESSION['admin_csrf'] = bin2hex(random_bytes(32));
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        if ($newFile && is_file($newFile)) unlink($newFile);
        throw $e;
    }
}
