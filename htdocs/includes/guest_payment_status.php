<?php
// Both callers have already checked reservation ownership and reconciled with PayMongo.
// Never show a successful confirmation or send its email for an unpaid/review booking.
if (empty($res['needs_review']) && in_array($res['status'], ['confirmed','checked_in','completed'], true)) return;
$review = !empty($res['needs_review']);
$paymentStatusTitle = $review ? 'Payment received — contact the hotel' : ($res['status'] === 'pending' ? 'Payment pending' : 'Booking status');
$paymentStatusMessage = $review ? 'Your payment is recorded, but your booking needs staff assistance. Do not pay again. Contact the hotel to arrange a room or refund.' : ($res['status'] === 'pending' ? 'We have not received payment confirmation from PayMongo yet. If you have already paid, do not pay again. Check your booking shortly or contact the hotel.' : 'Please open My Bookings to see the latest status of this reservation.');
?>
<!doctype html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title><?= htmlspecialchars($paymentStatusTitle) ?> — RESERVA</title><link rel="stylesheet" href="../assets/css/style.css"></head><body class="app-page"><main style="max-width:640px;margin:48px auto;padding:24px"><h1><?= htmlspecialchars($paymentStatusTitle) ?></h1><p role="status"><?= htmlspecialchars($paymentStatusMessage) ?></p><p><a href="dashboard.php#my-bookings">My Bookings</a></p><p><a href="../index.php#contact">Contact Hotel</a></p></main></body></html>
<?php exit;
