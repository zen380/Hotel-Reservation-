<?php
// Keep an anonymous parent row so historical bookings/payments are never cascaded away.
function accountIsDeleted(array $user): bool
{
    return str_ends_with(strtolower((string)($user['email'] ?? '')), '@deleted.reserva.invalid');
}

function accountLockActiveUser(PDO $pdo, int $userId): array
{
    if (!$pdo->inTransaction()) throw new LogicException('Account locking requires a transaction.');
    $stmt = $pdo->prepare('SELECT * FROM reserva_users WHERE id = ? FOR UPDATE');
    $stmt->execute([$userId]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$user || accountIsDeleted($user)) throw new InvalidArgumentException('This account is no longer available. Please sign in again.');
    return $user;
}

function deleteGuestAccount(PDO $pdo, int $userId, string $confirmation, string $password): ?string
{
    if ($confirmation !== 'DELETE') throw new InvalidArgumentException('Type DELETE to confirm account deletion.');
    $pdo->beginTransaction();
    try {
        $user = accountLockActiveUser($pdo, $userId);
        if ($user['role'] === 'admin') throw new InvalidArgumentException('Administrator accounts cannot be deleted from the guest profile.');
        if ($password === '' || !password_verify($password, (string)($user['password'] ?? ''))) {
            throw new InvalidArgumentException('Enter your current password to delete this account.');
        }
        $stmt = $pdo->prepare("SELECT id FROM reserva_reservations WHERE user_id = ? AND (status IN ('pending','confirmed','checked_in') OR needs_review = 1) LIMIT 1 FOR UPDATE");
        $stmt->execute([$userId]);
        if ($stmt->fetchColumn()) throw new InvalidArgumentException('Resolve your pending, upcoming or checked-in bookings with the hotel before deleting your account.');
        $stmt = $pdo->prepare("SELECT rf.id FROM reserva_refunds rf JOIN reserva_payments p ON p.id=rf.payment_id JOIN reserva_reservations r ON r.id=p.reservation_id WHERE r.user_id=? AND rf.status NOT IN ('processed','approved','completed','rejected','cancelled','failed') LIMIT 1 FOR UPDATE");
        $stmt->execute([$userId]);
        if ($stmt->fetchColumn()) throw new InvalidArgumentException('Please wait until the hotel has finished your refund before deleting your account.');
        $pdo->prepare("UPDATE reserva_users SET name='Deleted Guest', email=?, phone='', google_id=NULL, password=?, birthday=NULL, country='', address='', avatar=NULL, loyalty_points=0, promo_emails=0, booking_reminders=0, email_receipts=0, email_alerts=0, session_version=session_version+1 WHERE id=?")
            ->execute(['deleted-' . $userId . '-' . bin2hex(random_bytes(12)) . '@deleted.reserva.invalid', password_hash(bin2hex(random_bytes(32)), PASSWORD_DEFAULT), $userId]);
        $pdo->prepare('DELETE FROM reserva_password_resets WHERE user_id=?')->execute([$userId]);
        $pdo->prepare('DELETE FROM reserva_password_reset_requests WHERE email=?')->execute([$user['email']]);
        $pdo->prepare('DELETE FROM reserva_login_history WHERE user_id=?')->execute([$userId]);
        $pdo->commit();
        return $user['avatar'] ?: null;
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $error;
    }
}

function accountRemoveLocalAvatar(?string $avatar, int $userId): void
{
    if (!$avatar || !preg_match('/^avatar_' . $userId . '_[a-zA-Z0-9]+\.(?:png|jpe?g|webp|gif)$/i', $avatar)) return;
    $directory = realpath(__DIR__ . '/../assets/uploads');
    $path = $directory ? realpath($directory . DIRECTORY_SEPARATOR . $avatar) : false;
    if ($path && str_starts_with($path, $directory . DIRECTORY_SEPARATOR) && is_file($path)) {
        if (!unlink($path)) error_log('Could not remove deleted guest avatar for user #' . $userId);
    }
}
