<?php
require_once '../includes/stays.php';
require_once '../config/db.php';
require_once '../includes/auth.php';
requireLogin();

if ($_SESSION['role'] !== 'user') {
    header("Location: ../login.php");
    exit;
}

// Fetch all payments for the logged-in user
$stmt = $pdo->prepare("
    SELECT 
        p.id, p.reservation_id, p.amount, p.payment_method, p.transaction_id, p.status, p.payment_date, p.invoice_id,
        r.check_in, r.check_out, r.starts_at, r.ends_at, r.stay_type, r.duration_hours,
        rm.room_type, rm.room_number
    FROM reserva_payments p
    JOIN reserva_reservations r ON p.reservation_id = r.id
    JOIN reserva_rooms rm ON r.room_id = rm.id
    WHERE r.user_id = ?
    ORDER BY p.payment_date DESC
");
$stmt->execute([$_SESSION['user_id']]);
$payments = $stmt->fetchAll();

function getStatusBadgeClass($status) {
    return match($status) {
        'paid' => 'success',
        'pending' => 'warning',
        'failed' => 'danger',
        default => 'secondary'
    };
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Payment History - RESERVA</title>
    <link rel="stylesheet" href="../assets/css/style.css?v=<?= time() ?>">
    <link rel="stylesheet" href="../assets/css/guest.css?v=5">
    <script src="../assets/js/guest.js?v=3" defer></script>
</head>
<body class="app-page guest-page guest-account-page <?= isset($_SESSION['user_id']) ? 'logged-in' : '' ?>">
<?php include '../includes/guest_header.php'; ?>

<div class="section page-shell" id="guest-main">
    <div class="page-header">
        <a href="dashboard.php" class="back-link" style="display:inline-block; margin-bottom:16px; color:var(--text-muted); text-decoration:none; font-size:14px; font-weight:500;">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="vertical-align:-3px; margin-right:4px;"><line x1="19" y1="12" x2="5" y2="12"></line><polyline points="12 19 5 12 12 5"></polyline></svg>
            Back to Dashboard
        </a>
        <h1>Payment History</h1>
        <p>Review your past transactions and payments</p>
    </div>

    <nav class="guest-account-links" aria-label="Your account">
        <a href="dashboard.php">Guest Hub</a>
        <a href="dashboard.php#my-bookings">My Bookings</a>
        <a href="dashboard.php#guest-services">Guest Requests</a>
        <a href="transactions.php" aria-current="page">Transaction History</a>
        <a href="profile.php">Profile &amp; Settings</a>
    </nav>
    <?php if (empty($payments)): ?>
        <div class="card empty-state">
            <div class="empty-state-icon">
                <svg width="42" height="42" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M7 21V4h6a5 5 0 0 1 0 10H7"/>
                    <line x1="4" y1="7" x2="17" y2="7"/>
                    <line x1="4" y1="11" x2="17" y2="11"/>
                </svg>
            </div>
            <h3>No payments yet</h3>
            <p class="text-muted">You haven't made any payments for reservations yet.</p>
        </div>
    <?php else: ?>
        <div class="card card-padded-lg mb-4">
            <div style="overflow-x:auto;">
                <table class="guest-history" style="width:100%; border-collapse:collapse; text-align:left;">
                    <thead>
                        <tr style="border-bottom:2px solid var(--border);">
                            <th style="padding:16px; color:var(--text-muted); font-size:13px; text-transform:uppercase;">Transaction ID</th>
                            <th style="padding:16px; color:var(--text-muted); font-size:13px; text-transform:uppercase;">Room & Dates</th>
                            <th style="padding:16px; color:var(--text-muted); font-size:13px; text-transform:uppercase;">Date Paid</th>
                            <th style="padding:16px; color:var(--text-muted); font-size:13px; text-transform:uppercase;">Method</th>
                            <th style="padding:16px; color:var(--text-muted); font-size:13px; text-transform:uppercase;">Amount</th>
                            <th style="padding:16px; color:var(--text-muted); font-size:13px; text-transform:uppercase;">Status</th>
                            <th style="padding:16px; color:var(--text-muted); font-size:13px; text-transform:uppercase; text-align:center;">Official Receipt</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($payments as $p): ?>
                        <tr style="border-bottom:1px solid var(--border); transition:background var(--transition-fast);">
                            <td style="padding:16px; font-weight:600; color:var(--text-primary); font-family:monospace;"><?= htmlspecialchars($p['transaction_id'] ?: 'N/A') ?></td>
                            <td style="padding:16px;">
                                <div style="font-weight:600; color:var(--text-primary); margin-bottom:4px;"><?= htmlspecialchars($p['room_type']) ?> (<?= htmlspecialchars($p['room_number']) ?>)</div>
                                <div style="font-size:13px; color:var(--text-muted);"><?= htmlspecialchars(stayDate($p).' → '.stayDate($p,true).' · '.stayLabel($p)) ?></div>
                            </td>
                            <td style="padding:16px; color:var(--text-muted); font-size:14px;"><?= date('M d, Y h:i A', strtotime($p['payment_date'])) ?></td>
                            <td style="padding:16px; font-size:14px;">
                                <?php if ($p['payment_method'] === 'PayMongo'): ?>
                                    <span style="display:inline-flex; align-items:center; gap:6px; background:rgba(0,180,216,0.1); color:#00B4D8; padding:4px 8px; border-radius:4px; font-weight:600; font-size:12px;">
                                        PayMongo
                                    </span>
                                <?php else: ?>
                                    <span style="display:inline-flex; align-items:center; gap:6px; background:var(--surface-muted); color:var(--text-primary); padding:4px 8px; border-radius:4px; font-weight:600; font-size:12px;">
                                        <?= htmlspecialchars(ucfirst($p['payment_method'])) ?>
                                    </span>
                                <?php endif; ?>
                            </td>
                            <td style="padding:16px; font-weight:600; color:var(--accent); font-family:var(--font-body); font-size:15px; letter-spacing:0.3px;">₱<?= number_format($p['amount'], 2) ?></td>
                            <td style="padding:16px;">
                                <span class="badge badge-<?= getStatusBadgeClass($p['status']) ?>"><?= ucfirst($p['status']) ?></span>
                            </td>
                            <td style="padding:16px; text-align:center;">
                                <?php if ($p['status'] === 'paid'): ?>
                                    <div style="display:inline-flex; gap:6px; align-items:center;">
                                        <a href="invoice.php?id=<?= $p['reservation_id'] ?>&download_png=1" class="btn btn-sm btn-outline-primary" download="RESERVA_Receipt_<?= $p['reservation_id'] ?>.png" style="font-size:11.5px; padding:5px 10px; border-radius:6px; text-decoration:none; display:inline-flex; align-items:center; gap:4px; font-weight:700; background:rgba(200,169,81,0.1); color:var(--accent); border:1px solid var(--accent);">
                                            📥 Download PNG
                                        </a>
                                        <a href="invoice.php?id=<?= $p['reservation_id'] ?>" target="_blank" style="font-size:11.5px; padding:5px 8px; color:var(--text-muted); text-decoration:none;">
                                            View
                                        </a>
                                    </div>
                                <?php else: ?>
                                    <span style="color:var(--text-muted); font-size:12px;">-</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    <?php endif; ?>
</div>

<footer><p>© <?= date('Y') ?> <strong>RESERVA</strong> — CIHM Hotel</p></footer>
<script src="../assets/js/main.js"></script>
<?php include '../includes/mobile_nav.php'; ?>
</body>
</html>
