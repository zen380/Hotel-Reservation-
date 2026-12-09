<?php
require_once '../config/db.php';
require_once '../includes/auth.php';
require_once '../includes/discount_verification.php';
requireLogin(); requireAdmin();
$id = (int)($_GET['id'] ?? 0);
$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        discountAdminAction($pdo, (int)$_SESSION['user_id'], $id, (string)($_POST['action'] ?? ''), $_POST);
        header('Location: discount_verification.php?id=' . $id . '&updated=1', true, 303);
        exit;
    } catch (RuntimeException $e) {
        $error = $e instanceof PDOException ? 'The update could not be saved. Please try again.' : $e->getMessage();
    }
}
$stmt = $pdo->prepare('SELECT r.*, u.name, rm.room_number FROM reserva_reservations r JOIN reserva_users u ON u.id=r.user_id JOIN reserva_rooms rm ON rm.id=r.room_id WHERE r.id=?');
$stmt->execute([$id]);
$r = $stmt->fetch();
$claim = discountClaim($pdo, $id);
if (!$r || !$claim) { http_response_code(404); exit('Discount request not found.'); }
$paid = discountPaid($pdo, $id); 
$balance = max(0, round($r['total_amount'] - $paid, 2));
$difference = round($claim['regular_total'] - $claim['quoted_total'], 2);
function dvEscape($text): string { return htmlspecialchars((string)$text, ENT_QUOTES, 'UTF-8'); }
function dvMoney($value): string { return 'PHP ' . number_format((float)$value, 2); }
$reviewer = null;
if ($claim['reviewed_by']) {
    $stmt = $pdo->prepare('SELECT name FROM reserva_users WHERE id=?');
    $stmt->execute([$claim['reviewed_by']]);
    $reviewer = $stmt->fetchColumn();
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <?php require_once __DIR__ . '/../includes/favicon.php'; echo reservaFaviconLinks('../'); ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Discount Verification - RESERVA</title>
    <link rel="stylesheet" href="../assets/css/style.css">
    <link rel="stylesheet" href="../assets/css/discount-verification.css">
</head>
<body>
<div class="admin-layout">
<?php include 'sidebar.php'; ?>
<main class="admin-content dv-page" id="admin-main">
    <a href="reservations.php">Back to reservations</a>
    <div class="admin-eyebrow" style="margin-top: 14px; color: #C8A951 !important;">FRONT DESK OPERATIONS</div>
    <h1>Discount verification</h1>
    <p>Reservation #<?= $id ?> &middot; <?= dvEscape($r['name']) ?> &middot; Room <?= dvEscape($r['room_number']) ?></p>
    <?php if ($error): ?><p class="dv-notice" role="alert"><?= dvEscape($error) ?></p><?php endif; ?>
    <?php if (isset($_GET['updated'])): ?><p role="status">Reservation updated.</p><?php endif; ?>
    <section data-admin-enter class="dv-section" aria-labelledby="dv-summary">
        <h2 id="dv-summary"><?= dvEscape(strtoupper($claim['discount_type'])) ?> discount: <?= dvEscape($claim['status'] === 'pending' ? 'Pending verification' : ucfirst($claim['status'])) ?></h2>
        <dl class="dv-facts">
            <div><dt>Claiming guest</dt><dd><?= dvEscape($claim['guest_name']) ?></dd></div>
            <div><dt>Stay dates</dt><dd><?= dvEscape($r['check_in']) ?> to <?= dvEscape($r['check_out']) ?></dd></div>
            <div><dt>Original discounted total</dt><dd><?= dvMoney($claim['quoted_total']) ?></dd></div>
            <div><dt>Original regular total</dt><dd><?= dvMoney($claim['regular_total']) ?></dd></div>
            <div><dt>Difference if ineligible, including tax</dt><dd><?= dvMoney($difference) ?></dd></div>
            <div><dt>Amount already paid</dt><dd><?= dvMoney($paid) ?></dd></div>
            <div><dt>Current booking total</dt><dd><?= dvMoney($r['total_amount']) ?></dd></div>
            <div><dt>Current balance</dt><dd><?= dvMoney($balance) ?></dd></div>
        </dl>
        <p><?= dvEscape(discountNotice($claim)) ?></p>
    </section>
    <?php if ($r['status'] === 'confirmed' && $claim['status'] === 'pending'): ?>
    <section data-admin-enter class="dv-section">
        <h2>Review eligibility</h2>
        <p>Check accepted proof and confirm it belongs to the staying guest. Follow the hotel's approved eligibility policy. Missing proof is not automatically fraud: leave this request pending while the guest supplies it.</p>
        <p>If not eligible, the balance becomes <strong><?= dvMoney(max(0, $claim['regular_total'] - $paid)) ?></strong>, including any unpaid deposit balance. No payment is recorded by this review.</p>
        <form method="post" class="dv-form">
            <input type="hidden" name="csrf" value="<?= dvEscape(discountCsrf()) ?>">
            <label for="reason">Verification note / reason</label>
            <textarea id="reason" name="reason" maxlength="500" rows="3" required aria-describedby="reason-help"></textarea>
            <p id="reason-help">For example: proof checked and guest matched. Do not record ID numbers, medical details, or document copies.</p>
            <label class="dv-check"><input type="checkbox" name="review_confirmed" value="1" required> I reviewed eligibility and explained the outcome and any balance to the guest.</label>
            <div class="dv-actions">
                <button class="btn btn-primary" name="action" value="verify_discount">Eligible: keep discount</button>
                <button class="btn btn-outline" name="action" value="reject_discount">Not eligible: apply regular total</button>
            </div>
        </form>
    </section>
    <?php elseif ($r['status'] === 'confirmed' && $claim['status'] === 'ineligible' && $balance > 0): ?>
    <section data-admin-enter class="dv-section">
        <h2>Collect outstanding balance</h2>
        <p>Amount to receive: <strong><?= dvMoney($balance) ?></strong>. This settles the full remaining stay balance. It does not charge a saved card or initiate PayMongo.</p>
        <form method="post" class="dv-form">
            <input type="hidden" name="csrf" value="<?= dvEscape(discountCsrf()) ?>">
            <input type="hidden" name="action" value="collect_discount_balance">
            <input type="hidden" name="expected_amount" value="<?= number_format($balance, 2, '.', '') ?>">
            <label class="dv-check"><input type="checkbox" name="cash_received" value="1" required> I have received <?= dvMoney($balance) ?> in cash from the guest.</label>
            <button class="btn btn-primary" type="submit">Record cash payment</button>
        </form>
    </section>
    <?php endif; ?>
    <?php if ($claim['reviewed_at']): ?>
    <section data-admin-enter class="dv-section">
        <h2>Review record</h2>
        <p><?= dvEscape($reviewer ?: 'Administrator #' . $claim['reviewed_by']) ?> &middot; <?= dvEscape($claim['reviewed_at']) ?></p>
        <p><?= dvEscape($claim['reason']) ?></p>
        <?php if ($claim['counter_payment_id']): ?><p>Cash payment #<?= (int)$claim['counter_payment_id'] ?> recorded by administrator #<?= (int)$claim['collected_by'] ?> on <?= dvEscape($claim['collected_at']) ?>.</p><?php endif; ?>
        <a href="../user/invoice.php?id=<?= $id ?>" class="btn btn-outline">View invoice and payments</a>
    </section>
    <?php endif; ?>
</main>
</div>
</body>
</html>
