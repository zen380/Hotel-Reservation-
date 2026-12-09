<?php
require_once __DIR__.'/stays.php';
function discountNeedsVerification(string $type): bool {
    return false;
}

function discountCsrf(): string {
    return $_SESSION['discount_csrf'] ??= bin2hex(random_bytes(32));
}

function discountCheckCsrf(array $input): void {
    if (!isset($_SESSION['discount_csrf']) || !is_string($input['csrf'] ?? null)
        || !hash_equals($_SESSION['discount_csrf'], $input['csrf'])) {
        throw new RuntimeException('Your form expired. Refresh the page and try again.');
    }
}

function discountValidateClaim(string $type, array $input): string {
    if (!discountNeedsVerification($type)) return '';
    $name = trim((string)($input['discount_guest_name'] ?? ''));
    if ($name === '' || mb_strlen($name) > 150) {
        throw new RuntimeException('Enter the name of the staying guest claiming the discount (up to 150 characters).');
    }
    if (($input['discount_acknowledged'] ?? '') !== '1') {
        throw new RuntimeException('Please acknowledge discount verification and the possible balance at check-in.');
    }
    if ($type === 'child' && (int)($input['children'] ?? 0) < 1) {
        throw new RuntimeException('Include the child in your guest count before requesting a child discount.');
    }
    return $name;
}

function discountQuote(float $base, float $addons, float $discount, float $taxRate): array {
    $quoted = round(($base - $discount + $addons) * (1 + $taxRate / 100), 2);
    $regular = round(($base + $addons) * (1 + $taxRate / 100), 2);
    return ['quoted_total' => $quoted, 'regular_total' => $regular,
        'difference' => round($regular - $quoted, 2)];
}

function discountValidateQuote(array $quote, array $input): void {
    foreach (['quoted_total','regular_total'] as $key) {
        $expected = (string)($input['discount_' . $key] ?? '');
        if (!preg_match('/^\d{1,8}\.\d{2}$/', $expected)
            || (int)round((float)$expected * 100) !== (int)round($quote[$key] * 100)) {
            throw new RuntimeException('The quote changed. Please review the current booking amounts and acknowledge the discount terms again.');
        }
    }
}

function discountCreateClaim(PDO $pdo, int $id, string $type, string $name,
    float $base, float $addons, float $discount, float $taxRate): void {
    if (!discountNeedsVerification($type)) return;
    if (!$pdo->inTransaction()) throw new LogicException('Create the claim with its reservation in a transaction.');
    $quote = discountQuote($base, $addons, $discount, $taxRate);
    $pdo->prepare('INSERT INTO reserva_discount_verifications
        (reservation_id, discount_type, guest_name, quoted_total, regular_total, discount_amount, room_subtotal, addon_subtotal, tax_rate)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')->execute([
            $id, $type, $name, $quote['quoted_total'], $quote['regular_total'], $discount, $base, $addons, $taxRate]);
}

function discountClaim(PDO $pdo, int $id): ?array {
    try {
        $stmt = $pdo->prepare('SELECT * FROM reserva_discount_verifications WHERE reservation_id = ?');
        $stmt->execute([$id]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    } catch (PDOException $e) {
        if ($e->getCode() === '42S02') return null; // Read-only pages still work before deployment of the migration.
        throw $e;
    }
}

function discountPaid(PDO $pdo, int $id): float {
    $stmt = $pdo->prepare("SELECT COALESCE(SUM(amount),0) FROM reserva_payments WHERE reservation_id = ? AND status = 'paid'");
    $stmt->execute([$id]);
    return (float)$stmt->fetchColumn();
}

function discountNotice(?array $claim): string {
    if (!$claim) return '';
    $type = strtoupper($claim['discount_type']);
    $difference = number_format((float)$claim['regular_total'] - (float)$claim['quoted_total'], 2);
    if ($claim['status'] === 'verified') return "$type discount verified at check-in. Your discount is retained.";
    if ($claim['status'] === 'ineligible') return "$type discount not approved. Your total was adjusted by PHP $difference to the original regular total. Previous payments remain credited. See your remaining balance below; no automatic card charge was made.";
    return "$type discount pending verification. Bring accepted proof of eligibility for the staying guest to check-in. If not eligible, PHP $difference will be added to your balance, including the quoted tax difference. This is not a penalty.";
}

function discountAssertCheckIn(PDO $pdo, array $reservation, ?array $claim): void {
    if (!$claim) return; // Pre-feature bookings have no acknowledgement or frozen quote.
    if ($claim['status'] === 'pending' && discountNeedsVerification((string)$claim['discount_type'])) {
        throw new RuntimeException('Verify the discount before checking in this guest.');
    }
    if ($claim['status'] === 'ineligible'
        && round((float)$reservation['total_amount'] - discountPaid($pdo, (int)$reservation['id']), 2) > 0) {
        throw new RuntimeException('Collect and record the outstanding balance before check-in.');
    }
}

function discountAdminAction(PDO $pdo, int $actor, int $id, string $action, array $input): void {
    discountCheckCsrf($input);
    $pdo->beginTransaction();
    try {
        $admin = $pdo->prepare('SELECT role FROM reserva_users WHERE id = ?');
        $admin->execute([$actor]);
        if ($admin->fetchColumn() !== 'admin') throw new RuntimeException('Administrator access required.');
        if (stayReady($pdo)) {
            $roomLookup=$pdo->prepare('SELECT room_id FROM reserva_reservations WHERE id=?');$roomLookup->execute([$id]);
            $lockedRoomId=(int)$roomLookup->fetchColumn();
            if ($lockedRoomId) stayLockRoom($pdo,$lockedRoomId);
        }
        $stmt = $pdo->prepare('SELECT * FROM reserva_reservations WHERE id = ? FOR UPDATE');
        $stmt->execute([$id]);
        $r = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$r || $r['status'] !== 'confirmed' || $r['payment_status'] === 'refunded') {
            throw new RuntimeException('Only confirmed, active reservations can be verified or checked in.');
        }
        $claim = discountClaim($pdo, $id);
        if ($action === 'checkin') {
            discountAssertCheckIn($pdo, $r, $claim);
            if (stayReady($pdo)) {
                if (!empty($r['needs_review'])) throw new RuntimeException('Resolve this reservation’s room assignment before check-in.');
                [$arrival,$departure]=stayBounds($r);
                if (($r['stay_type']??'overnight')==='short' && (stayNow()<$arrival || stayNow()>=$departure)) throw new RuntimeException('Check-in is only available during the reserved short-stay slot.');
                stayAssertAvailable($pdo,(int)$r['room_id'],$r,$id,true);
            }
            $pdo->prepare("UPDATE reserva_reservations SET status='checked_in', checked_in_at=NOW() WHERE id=?")->execute([$id]);
            $pdo->prepare("UPDATE reserva_rooms SET status='booked' WHERE id=?")->execute([$r['room_id']]);
            $message = "You have been checked in for reservation #$id.";
        } else {
            if (!$claim) throw new RuntimeException('This booking has no discount verification request.');
            if (in_array($action, ['verify_discount','reject_discount'], true)) {
                if ($claim['status'] !== 'pending') throw new RuntimeException('This discount has already been reviewed. Refresh to see its status.');
                if (round((float)$r['total_amount'] - (float)$claim['quoted_total'], 2) !== 0.0) {
                    throw new RuntimeException('The booking total changed. Resolve the billing discrepancy before verification.');
                }
                if (discountPaid($pdo, $id) <= 0) throw new RuntimeException('Confirm the booking payment before reviewing eligibility.');
                $reason = trim((string)($input['reason'] ?? ''));
                if ($reason === '' || mb_strlen($reason) > 500) throw new RuntimeException('Enter a verification note or reason (up to 500 characters). Do not enter ID numbers.');
                if (($input['review_confirmed'] ?? '') !== '1') throw new RuntimeException('Confirm that you reviewed the guest eligibility and explained the result.');
                $status = $action === 'verify_discount' ? 'verified' : 'ineligible';
                if ($status === 'ineligible') {
                    $paid = discountPaid($pdo, $id);
                    $paymentStatus = $paid >= (float)$claim['regular_total'] ? 'paid' : ($paid > 0 ? 'partial' : 'pending');
                    $pdo->prepare("UPDATE reserva_reservations SET total_amount=?, discount_amount=0, payment_status=? WHERE id=?")
                        ->execute([$claim['regular_total'], $paymentStatus, $id]);
                }
                $pdo->prepare('UPDATE reserva_discount_verifications SET status=?, reviewed_by=?, reviewed_at=NOW(), reason=? WHERE reservation_id=?')
                    ->execute([$status, $actor, $reason, $id]);
                $message = "Reservation #$id: " . discountNotice(array_merge($claim, ['status' => $status]));
            } elseif ($action === 'collect_discount_balance') {
                if ($claim['status'] !== 'ineligible' || $claim['counter_payment_id']) throw new RuntimeException('This balance cannot be recorded again. Refresh the reservation.');
                $balance = round((float)$r['total_amount'] - discountPaid($pdo, $id), 2);
                $expected = (string)($input['expected_amount'] ?? '');
                if (!preg_match('/^\d{1,8}\.\d{2}$/', $expected) || $balance <= 0 || (int)round($balance * 100) !== (int)round((float)$expected * 100)) {
                    throw new RuntimeException('The balance changed. Refresh and confirm the current amount.');
                }
                if (($input['cash_received'] ?? '') !== '1') throw new RuntimeException('Record a payment only after receiving the cash.');
                $pdo->prepare("INSERT INTO reserva_payments (reservation_id,amount,payment_method,status,transaction_id) VALUES (?,?,'Cash - Front Desk','paid',?)")
                    ->execute([$id, $balance, 'FD-DISCOUNT-' . $id]);
                $paymentId = (int)$pdo->lastInsertId();
                $pdo->prepare('UPDATE reserva_discount_verifications SET counter_payment_id=?, collected_by=?, collected_at=NOW() WHERE reservation_id=?')
                    ->execute([$paymentId, $actor, $id]);
                $pdo->prepare("UPDATE reserva_reservations SET payment_status='paid' WHERE id=?")->execute([$id]);
                $message = "Reservation #$id: PHP " . number_format($balance, 2) . ' received in cash at the front desk. Your balance is settled.';
            } else {
                throw new RuntimeException('Unknown discount action.');
            }
        }
        $pdo->prepare("INSERT INTO reserva_notifications (user_id,target_role,reservation_id,message,type) VALUES (?,'user',?,?,'confirmation')")
            ->execute([$r['user_id'], $id, $message]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}
