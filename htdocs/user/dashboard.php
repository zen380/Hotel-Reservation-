<?php
require_once '../includes/stays.php';
require_once '../includes/amenity_guest.php';
require_once '../config/db.php';
require_once '../includes/auth.php';
requireLogin();
require_once '../includes/discount_verification.php';

$_SESSION['amenity_csrf'] ??= bin2hex(random_bytes(24));
if ($_SERVER['REQUEST_METHOD']==='POST' && isset($_POST['cancel_amenity'])) {
    try {
        if(!is_string($_POST['amenity_csrf']??null)||!hash_equals($_SESSION['amenity_csrf'],$_POST['amenity_csrf']))throw new InvalidArgumentException('Request expired. Please refresh.');
        amenityTransition($pdo,(int)($_POST['amenity_id']??0),'cancel',(int)$_SESSION['user_id'],(int)$_SESSION['user_id']);
        $_SESSION['amenity_notice']='Extra request cancelled. No charge was added.';
    } catch (Throwable $e) { $_SESSION['amenity_notice']=$e instanceof InvalidArgumentException?$e->getMessage():'Request could not be cancelled. Please contact the hotel.'; }
    header('Location: dashboard.php#guest-services',true,303);exit;
}
// Fetch user info
$userStmt = $pdo->prepare("SELECT * FROM reserva_users WHERE id = ?");
$userStmt->execute([$_SESSION['user_id']]);
$currentUser = $userStmt->fetch() ?: [];
$guestName = !empty($currentUser['name']) ? $currentUser['name'] : (!empty($_SESSION['name']) ? $_SESSION['name'] : 'Guest');
$guestEmail = !empty($currentUser['email']) ? $currentUser['email'] : (!empty($_SESSION['email']) ? $_SESSION['email'] : '');

// Fetch reservations with room image & capacity
$reservations = $pdo->prepare("
    SELECT r.*, rm.room_number, rm.room_type, rm.price_per_night, rm.image AS room_image, rm.capacity, rm.floor, rm.amenities
    FROM reserva_reservations r
    JOIN reserva_rooms rm ON r.room_id = rm.id
    WHERE r.user_id = ?
    ORDER BY r.created_at DESC
");
$reservations->execute([$_SESSION['user_id']]);
$reservations = $reservations->fetchAll();
foreach ($reservations as &$booking) {
    if (isset($booking['room_rate_snapshot'])) $booking['price_per_night']=$booking['room_rate_snapshot'];
    $booking['discount_claim'] = discountClaim($pdo, (int)$booking['id']);
    if ($booking['discount_claim']) {
        $bookingNights = max(1, (new DateTime($booking['check_out']))->diff(new DateTime($booking['check_in']))->days);
        $booking['price_per_night'] = $booking['discount_claim']['room_subtotal'] / $bookingNights;
    }
}
unset($booking);

// Compute stats
$totalBookings = count($reservations);
$upcoming = 0; $completed = 0; $cancelled = 0; $currentStay = 0;
$today = date('Y-m-d');
$latestResId = !empty($reservations) ? $reservations[0]['id'] : null;

foreach ($reservations as $r) {
    if ($r['status'] === 'completed') $completed++;
    elseif ($r['status'] === 'cancelled') $cancelled++;
    elseif ($r['status'] === 'checked_in') $currentStay++;
    elseif (in_array($r['status'], ['confirmed', 'pending']) && $r['check_in'] >= $today) $upcoming++;
}

// Loyalty tier
$loyaltyPoints = intval($currentUser['loyalty_points'] ?? 0);
$loyaltyTier = 'Explorer'; $loyaltyColor = '#6B7280'; $nextTier = 'Bronze'; $nextTierPoints = 200;
if ($loyaltyPoints >= 1000) { $loyaltyTier = 'Gold'; $loyaltyColor = '#C8A951'; $nextTier = 'Platinum'; $nextTierPoints = 2000; }
elseif ($loyaltyPoints >= 500) { $loyaltyTier = 'Silver'; $loyaltyColor = '#9CA3AF'; $nextTier = 'Gold'; $nextTierPoints = 1000; }
elseif ($loyaltyPoints >= 200) { $loyaltyTier = 'Bronze'; $loyaltyColor = '#CD7F32'; $nextTier = 'Silver'; $nextTierPoints = 500; }
$loyaltyProgress = $nextTierPoints > 0 ? min(100, ($loyaltyPoints / $nextTierPoints) * 100) : 100;

// Fetch all payment & refund transactions for user
$allPaymentsStmt = $pdo->prepare("
    SELECT 
        p.id as payment_id, p.amount as paid_amount, p.payment_method, p.transaction_id, p.status as payment_status, p.payment_date, p.invoice_id,
        r.id as reservation_id, r.check_in, r.check_out, r.starts_at, r.ends_at, r.stay_type, r.duration_hours, r.total_amount, r.status as reservation_status,
        rm.room_type, rm.room_number,
        rf.id as refund_id, rf.status as refund_status, rf.amount as refund_amount, rf.requested_at as refund_date, rf.reason as refund_reason
    FROM reserva_payments p
    JOIN reserva_reservations r ON p.reservation_id = r.id
    JOIN reserva_rooms rm ON r.room_id = rm.id
    LEFT JOIN reserva_refunds rf ON rf.payment_id = p.id
    WHERE r.user_id = ?
    ORDER BY p.payment_date DESC
");
$allPaymentsStmt->execute([$_SESSION['user_id']]);
$allPayments = $allPaymentsStmt->fetchAll();

// Group reservations & Generate Notifications
$groups = ['current' => [], 'upcoming' => [], 'past' => [], 'cancelled' => []];
$nextUpcomingId = null;
$nearestDate = null;
$notifications = [];

foreach ($reservations as $r) {
    if ($r['status'] === 'checked_in') {
        $groups['current'][] = $r;
        $ciTime = stayBounds($r)[0]->getTimestamp();
        $timeStr = 'Just now';
        if (time() > $ciTime) {
            $diff = time() - $ciTime;
            if ($diff < 3600) {
                $mins = floor($diff / 60);
                $timeStr = $mins > 0 ? $mins . 'm ago' : 'Just now';
            } elseif ($diff < 86400) {
                $hrs = floor($diff / 3600);
                $timeStr = $hrs . 'h ago';
            } else {
                $days = floor($diff / 86400);
                $timeStr = $days . 'd ago';
            }
        }
        
        $notifications[] = ['type' => 'success', 'title' => 'Room Ready', 'headline' => 'Room ' . $r['room_number'] . ' is prepared for your arrival', 'desc' => 'Your check-in starts at ' . date('g:i A', (defined('CHECKIN_TIME') ? strtotime(CHECKIN_TIME) : strtotime('14:00:00'))) . '.', 'time' => $timeStr, 'buttons' => [['text' => 'View Booking', 'primary' => true, 'onClick' => 'openDrawer('.$r['id'].')']]];
        $coTime = stayBounds($r)[1]->getTimestamp();
        if (date('Y-m-d', $coTime) === date('Y-m-d', strtotime('+1 day'))) {
            $notifications[] = ['type' => 'reminder', 'title' => 'Checkout Reminder', 'headline' => 'Leaving so soon?', 'desc' => 'Checkout is tomorrow at ' . date('g:i A', strtotime(CHECKOUT_TIME)) . '.'];
        }
    } elseif ($r['status'] === 'cancelled') {
        $groups['cancelled'][] = $r;
    } elseif ($r['status'] === 'completed') {
        $groups['past'][] = $r;
    } elseif (in_array($r['status'], ['confirmed', 'pending'])) {
        if ($r['check_in'] >= $today) {
            $groups['upcoming'][] = $r;
            if ($nearestDate === null || $r['check_in'] < $nearestDate) {
                $nearestDate = $r['check_in'];
                $nextUpcomingId = $r['id'];
            }
            $ciTime = strtotime($r['check_in']);
            if (date('Y-m-d', $ciTime) === date('Y-m-d', strtotime('+1 day'))) {
                $notifications[] = ['type' => 'reminder', 'title' => 'Upcoming Stay', 'headline' => 'Your reservation begins tomorrow', 'desc' => 'Don\'t forget to bring a valid ID and booking confirmation.', 'buttons' => [['text' => 'View Details', 'primary' => true, 'onClick' => 'openDrawer('.$r['id'].')']]];
            }
            $paidStmt = $pdo->prepare("SELECT COALESCE(SUM(amount),0) FROM reserva_payments WHERE reservation_id = ? AND status='paid'");
            $paidStmt->execute([$r['id']]);
            $paidAmount = $paidStmt->fetchColumn();
            $balance = $r['total_amount'] - $paidAmount;
            if ($balance > 0 && $r['status'] === 'confirmed' && $r['check_in'] <= date('Y-m-d', strtotime('+3 days'))) {
                $notifications[] = ['type' => 'warning', 'title' => 'Balance Due', 'headline' => 'Remaining balance of ' . CURRENCY_SYM . number_format($balance, 2), 'desc' => 'This amount is due upon arrival at the front desk.', 'buttons' => [['text' => 'View Receipt', 'onClick' => 'openDrawer('.$r['id'].')']]];
            }
        } else {
            $groups['past'][] = $r;
        }
    }
}

// Validate the guest, service and estimate on the server for every request.
require_once '../includes/guest_services.php';
$serviceError = '';
$serviceDraft = null;
$_SESSION['guest_service_tokens'] ??= [];
if ($_SERVER['REQUEST_METHOD'] === 'POST' && (isset($_POST['submit_guided_request']) || isset($_POST['service_request']))) {
    $serviceDraft = $_POST;
    $requestToken = (string)($_POST['request_token'] ?? '');
    $tokenState = $_SESSION['guest_service_tokens'][$requestToken] ?? null;
    if (is_int($tokenState) && $tokenState > 0) {
        header('Location: dashboard.php?msg=service_request_sent#guest-services');
        exit;
    }
    try {
        if ($tokenState !== 'ready') throw new InvalidArgumentException('This request form has expired. Please review and submit it again.');
        if ((int)($_POST['addon_id']??0)>0) {
            $requestId=amenityRequest($pdo,(int)$_SESSION['user_id'],(int)($_POST['reservation_id']??0),(int)$_POST['addon_id'],$_POST['amenity_quantity']??1,trim((string)($_POST['notes']??'')),$requestToken,(int)($_POST['quoted_cents']??-1));
        } else {
            $requestId = submitGuestService($pdo, (int)$_SESSION['user_id'], (int)($_POST['reservation_id'] ?? 0), (int)($_POST['service_id'] ?? 0), (string)($_POST['priority'] ?? 'normal'), trim((string)($_POST['notes'] ?? '')));
        }
        $_SESSION['guest_service_tokens'][$requestToken] = $requestId;
        $_SESSION['guest_service_success'] = $requestId;
        header('Location: dashboard.php?msg=service_request_sent#guest-services');
        exit;
    } catch (InvalidArgumentException $error) {
        $serviceError = $error->getMessage();
    } catch (Throwable $error) {
        error_log('Guest request failed: ' . $error->getMessage());
        $serviceError = 'Your request could not be saved. Your selections are below; please try again.';
    }
}
// Keep tokens for several open tabs and completed submissions for safe retries.
if (count($_SESSION['guest_service_tokens']) > 40) $_SESSION['guest_service_tokens'] = array_slice($_SESSION['guest_service_tokens'], -30, null, true);
$serviceToken = bin2hex(random_bytes(24));
$_SESSION['guest_service_tokens'][$serviceToken] = 'ready';
$serviceSuccess = $_SESSION['guest_service_success'] ?? null;
unset($_SESSION['guest_service_success']);

// Handle Guest Service Request Rating
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['rate_service_request'])) {
    $req_id = intval($_POST['request_id']);
    $rating = intval($_POST['rating']);
    $feedback = trim($_POST['feedback'] ?? '');
    
    $pdo->prepare("UPDATE reserva_guest_requests SET rating = ?, rating_feedback = ? WHERE id = ? AND user_id = ?")
        ->execute([$rating, $feedback, $req_id, $_SESSION['user_id']]);
    
    header('Location: dashboard.php?msg=rating_saved');
    exit;
}

// Handle cancellation with policy
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['cancel_id'])) {
    $cid = intval($_POST['cancel_id']);
    $reason = trim($_POST['cancel_reason'] ?? 'Cancelled by guest');
    $res = $pdo->prepare("SELECT * FROM reserva_reservations WHERE id = ? AND user_id = ? AND status IN ('pending','confirmed')");
    $res->execute([$cid, $_SESSION['user_id']]);
    $res = $res->fetch();
    if ($res) {
        $cancellationFee = 0;
        $hoursUntilCheckin = (stayBounds($res)[0]->getTimestamp() - time()) / 3600;
        if ($res['status'] === 'confirmed' && $hoursUntilCheckin <= CANCEL_POLICY_HOURS && $hoursUntilCheckin > 0) {
            $cancellationFee = $res['total_amount'] * DOWNPAYMENT_RATE;
        }
        $pdo->prepare("UPDATE reserva_reservations SET status = 'cancelled', cancelled_at = NOW(), cancellation_reason = ?, cancellation_fee = ? WHERE id = ?")
            ->execute([$reason, $cancellationFee, $cid]);
        $pdo->prepare("UPDATE reserva_rooms SET status = 'available' WHERE id = ?")->execute([$res['room_id']]);
        
        // Restore add-on stock
        $addonsToRestore = $pdo->prepare("SELECT addon_id, quantity FROM reserva_reservation_addons WHERE reservation_id = ?");
        $addonsToRestore->execute([$cid]);
        foreach ($addonsToRestore->fetchAll() as $ra) {
            $pdo->prepare("UPDATE reserva_addons SET stock_quantity = stock_quantity + ? WHERE id = ? AND stock_quantity IS NOT NULL AND stock_quantity != -1")
                ->execute([$ra['quantity'], $ra['addon_id']]);
        }

        // Auto-create refund request if reservation has a paid payment
        $paidPayment = $pdo->prepare("SELECT id, amount FROM reserva_payments WHERE reservation_id = ? AND status = 'paid' ORDER BY id DESC LIMIT 1");
        $paidPayment->execute([$cid]);
        $payRow = $paidPayment->fetch();
        if ($payRow) {
            $hasRefund = $pdo->prepare("SELECT id FROM reserva_refunds WHERE reservation_id = ?");
            $hasRefund->execute([$cid]);
            if (!$hasRefund->fetchColumn()) {
                $refundableAmount = max(0, $payRow['amount'] - $cancellationFee);
                $pdo->prepare("INSERT INTO reserva_refunds (reservation_id, payment_id, amount, reason, status, requested_at) VALUES (?, ?, ?, ?, 'pending', NOW())")
                    ->execute([$cid, $payRow['id'], $refundableAmount, "Cancelled by guest: " . $reason]);
            }
        }

        $pdo->prepare("
            INSERT INTO reserva_notifications 
            (target_role, reservation_id, category, title, message, room_number, guest_name, priority, action_url, action_label, sent_at, is_read) 
            VALUES ('admin', ?, 'checkouts', 'Reservation Cancelled by Guest', ?, ?, ?, 'high', 'reservations.php', 'View Reservation', NOW(), 0)
        ")->execute([$cid, "Reservation #$cid has been cancelled by guest. Reason: $reason", 'RM ' . ($res['room_number'] ?? ''), $_SESSION['user_name'] ?? 'Guest']);
        header('Location: dashboard.php?msg=cancelled&fee=' . $cancellationFee);
        exit;
    }
    header('Location: dashboard.php?msg=cancelled');
    exit;
}

// Handle refund request
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['request_refund'])) {
    $rid = intval($_POST['reservation_id']);
    $payment = $pdo->prepare("SELECT * FROM reserva_payments WHERE reservation_id = ? AND status = 'paid'");
    $payment->execute([$rid]);
    $payment = $payment->fetch();
    if ($payment) {
        $pdo->prepare("INSERT INTO reserva_refunds (reservation_id, payment_id, amount, reason) VALUES (?, ?, ?, ?)")
            ->execute([$rid, $payment['id'], $payment['amount'], $_POST['reason']]);
        header('Location: dashboard.php?msg=refund_requested');
        exit;
    }
}

// Handle review submission
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['submit_review'])) {
    $rid = intval($_POST['reservation_id']);
    $res = $pdo->prepare("SELECT room_id, status FROM reserva_reservations WHERE id = ? AND user_id = ?");
    $res->execute([$rid, $_SESSION['user_id']]);
    $res = $res->fetch();
    if ($res) {
        try {
            $comment = $_POST['comment'] ?? '';
            $tags = $_POST['tags'] ?? '';
            if (!empty($tags)) {
                $comment .= "\n\n[Tags: " . htmlspecialchars($tags) . "]";
            }
            $pdo->prepare("INSERT INTO reserva_reviews (user_id, room_id, reservation_id, rating, comment) VALUES (?, ?, ?, ?, ?)")
                ->execute([$_SESSION['user_id'], $res['room_id'], $rid, $_POST['rating'], $comment]);
            
            header('Location: dashboard.php?msg=review_submitted');
            exit;
        } catch (PDOException $e) {
            
            header('Location: dashboard.php?err=already_reviewed');
            exit;
        }
    }
}

$initials = strtoupper(substr($guestName, 0, 2));
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <?php require_once __DIR__ . '/../includes/favicon.php'; echo reservaFaviconLinks('../'); ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>My Bookings & Reservations Hub - <?= htmlspecialchars(HOTEL_NAME) ?></title>
    <!-- Favicon / Browser Tab Icon -->
    <link rel="stylesheet" href="../assets/css/style.css?v=<?= time() ?>">
    <style>
    /* ============================================
       RESERVA HOSPITALITY HUB v3.1 (Fully Responsive)
       ============================================ */
    html, body {
        width: 100%;
        max-width: 100%;
        overflow-x: hidden;
    }

    :root {
        --gp-radius: 16px;
        --gp-radius-lg: 20px;
        --gp-radius-sm: 10px;
        --gp-radius-xs: 6px;
        --gp-shadow-sm: 0 2px 8px rgba(0,0,0,0.04);
        --gp-shadow: 0 4px 20px rgba(0,0,0,0.06);
        --gp-shadow-hover: 0 12px 36px rgba(0,0,0,0.12);
        --gp-transition: all 0.3s cubic-bezier(0.4, 0, 0.2, 1);
        --gp-gold: #C8A951;
        --gp-gold-light: rgba(200, 169, 81, 0.12);
        --gp-green: #10B981;
        --gp-green-light: rgba(16, 185, 129, 0.12);
        --gp-blue: #3B82F6;
        --gp-blue-light: rgba(59, 130, 246, 0.12);
        --gp-amber: #F59E0B;
        --gp-amber-light: rgba(245, 158, 11, 0.12);
        --gp-red: #EF4444;
        --gp-red-light: rgba(239, 68, 68, 0.12);
        --gp-purple: #1B0A3C;
    }

    .gp-shell {
        width: 100%;
        max-width: 1200px;
        margin: 0 auto;
        padding: 32px 24px 120px;
        box-sizing: border-box;
        overflow-x: hidden;
    }

    /* ── Sticky Quick Action Toolbar ── */
    .gp-quick-toolbar-wrap {
        width: 100%;
        max-width: 100%;
        overflow: hidden;
        position: sticky;
        top: 72px;
        z-index: 99;
        margin-bottom: 32px;
        box-sizing: border-box;
    }
    .gp-quick-toolbar {
        width: 100%;
        max-width: 100%;
        background: rgba(var(--card-bg-rgb, 255, 255, 255), 0.92);
        backdrop-filter: blur(16px);
        border: 1px solid var(--border);
        border-radius: var(--gp-radius);
        padding: 12px 16px;
        box-shadow: 0 10px 30px rgba(0,0,0,0.08);
        display: flex;
        align-items: center;
        gap: 10px;
        overflow-x: auto;
        white-space: nowrap;
        -webkit-overflow-scrolling: touch;
        box-sizing: border-box;
    }
    .gp-quick-toolbar::-webkit-scrollbar { display: none; }
    .gp-toolbar-btn {
        display: inline-flex;
        align-items: center;
        gap: 8px;
        padding: 9px 16px;
        border-radius: var(--gp-radius-sm);
        font-size: 13px;
        font-weight: 600;
        color: var(--text-primary);
        background: var(--surface-muted);
        border: 1px solid var(--border);
        cursor: pointer;
        transition: var(--gp-transition);
        white-space: nowrap;
        text-decoration: none;
        flex-shrink: 0;
    }
    .gp-toolbar-btn:hover {
        background: var(--gp-gold-light);
        border-color: var(--gp-gold);
        color: var(--gp-gold);
        transform: translateY(-1px);
    }
    .gp-toolbar-btn.btn-accent {
        background: var(--primary);
        color: #ffffff;
        border-color: var(--primary);
    }

    /* ── Premium Toast Notifications (Top Center) ── */
    .gp-toast-container { 
        position: fixed; top: 24px; left: 50%; transform: translateX(-50%); z-index: 10000; 
        display: flex; flex-direction: column; align-items: center; perspective: 1000px;
        pointer-events: none;
    }
    .gp-toast {
        width: 440px; max-width: calc(100vw - 32px); pointer-events: auto;
        background: rgba(var(--card-bg-rgb, 255, 255, 255), 0.96); backdrop-filter: blur(20px); -webkit-backdrop-filter: blur(20px);
        border-radius: 16px; box-shadow: 0 16px 40px rgba(0,0,0,0.14), 0 2px 8px rgba(0,0,0,0.05);
        position: relative; overflow: hidden; padding: 16px 20px 20px; margin-bottom: 12px;
        transition: all 0.4s cubic-bezier(0.2, 0.8, 0.2, 1);
        transform-origin: top center; opacity: 1; border: 1px solid var(--border);
        animation: gpToastEnter 0.5s cubic-bezier(0.2, 0.8, 0.2, 1) forwards;
    }
    .gp-toast.dismissing { animation: gpToastExit 0.4s cubic-bezier(0.2, 0.8, 0.2, 1) forwards; }
    
    .gp-toast-top { display: flex; align-items: center; justify-content: space-between; margin-bottom: 6px; }
    .gp-toast-top-left { display: flex; align-items: center; gap: 10px; }
    .gp-toast-type-title { font-size: 13px; font-weight: 700; font-family: var(--font-body); letter-spacing: 0.3px; color: var(--text-primary); }
    .gp-toast-close { background: none; border: none; color: var(--text-muted); cursor: pointer; padding: 4px; display: flex; border-radius: 50%; transition: color 0.2s; }
    .gp-toast-close:hover { color: var(--text-primary); }
    
    .gp-toast-content { padding-left: 0; }
    .gp-toast-title { font-size: 15px; font-weight: 700; color: var(--text-primary); margin: 0 0 4px; line-height: 1.3; }
    .gp-toast-desc { font-size: 13px; color: var(--text-muted); margin: 0; line-height: 1.5; }

    /* Bottom Sand Timer Progress Bar */
    .gp-toast-progress-bg {
        position: absolute; bottom: 0; left: 0; right: 0; height: 4px;
        background: rgba(0, 0, 0, 0.06); overflow: hidden;
    }
    .gp-toast-progress {
        height: 100%; width: 100%; transform-origin: left;
        animation: gpToastTimer linear forwards;
    }
    @keyframes gpToastTimer {
        from { transform: scaleX(1); }
        to { transform: scaleX(0); }
    }

    .gp-toast-success .gp-toast-progress { background: #10B981; }
    .gp-toast-reminder .gp-toast-progress { background: #3B82F6; }
    .gp-toast-warning .gp-toast-progress { background: #F59E0B; }
    .gp-toast-cancellation .gp-toast-progress, .gp-toast-error .gp-toast-progress { background: #EF4444; }
    .gp-toast-payment .gp-toast-progress { background: #C8A951; }
    .gp-toast-refund .gp-toast-progress { background: #059669; }
    .gp-toast-housekeeping .gp-toast-progress { background: #8B5CF6; }
    .gp-toast-review .gp-toast-progress { background: #1B0A3C; }

    @keyframes gpToastEnter { 
        0% { opacity: 0; transform: translateY(-40px) scale(0.95); } 
        100% { opacity: 1; transform: translateY(0) scale(1); } 
    }
    @keyframes gpToastExit { 
        0% { opacity: 1; transform: translateY(0) scale(1); } 
        100% { opacity: 0; transform: translateY(-40px) scale(0.95); } 
    }

    /* ── Profile Header Summary ── */
    .gp-profile {
        background: var(--card-bg); border-radius: var(--gp-radius-lg); box-shadow: var(--gp-shadow);
        padding: 32px; margin-bottom: 24px; position: relative; overflow: hidden;
        border: 1px solid var(--border); box-sizing: border-box;
    }
    .gp-profile::before {
        content: ''; position: absolute; top: 0; left: 0; right: 0; height: 4px;
        background: linear-gradient(90deg, var(--gp-purple), var(--gp-gold), var(--gp-purple));
    }
    .gp-profile-inner { display: flex; gap: 24px; align-items: center; justify-content: space-between; flex-wrap: wrap; }
    .gp-profile-left { display: flex; align-items: center; gap: 20px; min-width: 0; }
    .gp-avatar {
        width: 80px; height: 80px; border-radius: 50%; flex-shrink: 0;
        background: linear-gradient(135deg, var(--gp-gold), #E2C46A);
        display: flex; align-items: center; justify-content: center;
        font-size: 28px; font-weight: 800; color: #fff; font-family: var(--font-heading);
        box-shadow: 0 4px 20px rgba(200, 169, 81, 0.35);
        position: relative; border: 3px solid rgba(255,255,255,0.3);
    }
    .gp-avatar img { width: 100%; height: 100%; border-radius: 50%; object-fit: cover; }
    .gp-profile-info h2 { font-family: var(--font-heading); font-size: 24px; font-weight: 700; color: var(--text-primary); margin: 0 0 4px; word-break: break-word; }
    .gp-profile-info .gp-email { font-size: 14px; color: var(--text-muted); margin: 0 0 10px; word-break: break-all; }
    .gp-profile-meta { display: flex; gap: 10px; align-items: center; flex-wrap: wrap; }
    .gp-badge {
        display: inline-flex; align-items: center; gap: 6px; padding: 5px 12px; border-radius: 20px;
        font-size: 12px; font-weight: 700; letter-spacing: 0.3px;
    }
    .gp-badge-loyalty { background: var(--gp-gold-light); color: var(--gp-gold); border: 1px solid rgba(200,169,81,0.25); }
    .gp-badge-member { background: var(--surface-muted); color: var(--text-muted); font-weight: 600; font-size: 12px; }

    .gp-edit-profile-btn {
        display: inline-flex; align-items: center; gap: 8px; padding: 10px 18px;
        border-radius: var(--gp-radius-sm); border: 1.5px solid var(--border); background: transparent;
        font-size: 13px; font-weight: 600; color: var(--text-primary); cursor: pointer;
        transition: var(--gp-transition); font-family: var(--font-body); text-decoration: none;
    }
    .gp-edit-profile-btn:hover { border-color: var(--gp-gold); color: var(--gp-gold); background: var(--gp-gold-light); }

    /* ── Clickable Interactive Stat Cards ── */
    .gp-stats { display: grid; grid-template-columns: repeat(5, 1fr); gap: 14px; margin-bottom: 32px; width: 100%; box-sizing: border-box; }
    .gp-stat-card {
        background: var(--card-bg); border: 1px solid var(--border); border-radius: var(--gp-radius);
        padding: 18px 12px; text-align: center; transition: var(--gp-transition); position: relative; overflow: hidden;
        cursor: pointer; user-select: none; box-sizing: border-box; min-width: 0;
    }
    .gp-stat-card:hover {
        transform: translateY(-3px); box-shadow: var(--gp-shadow-hover); border-color: var(--gp-gold);
    }
    .gp-stat-icon {
        width: 44px; height: 44px; border-radius: 12px; display: flex; align-items: center; justify-content: center;
        margin: 0 auto 10px; transition: transform 0.3s;
    }
    .gp-stat-icon svg { width: 20px; height: 20px; }
    .gp-stat-val { font-size: 26px; font-weight: 800; color: var(--text-primary); line-height: 1; margin-bottom: 4px; font-family: 'Inter', sans-serif; }
    .gp-stat-label { font-size: 12px; color: var(--text-primary); font-weight: 700; margin-bottom: 2px; }
    .gp-stat-sub { font-size: 11px; color: var(--text-muted); font-weight: 500; }
    
    .gp-stat-total .gp-stat-icon { background: rgba(99, 102, 241, 0.12); color: #6366F1; }
    .gp-stat-upcoming .gp-stat-icon { background: var(--gp-green-light); color: var(--gp-green); }
    .gp-stat-active .gp-stat-icon { background: var(--gp-blue-light); color: var(--gp-blue); }
    .gp-stat-completed .gp-stat-icon { background: rgba(107,114,128,0.12); color: #6B7280; }
    .gp-stat-cancelled .gp-stat-icon { background: var(--gp-red-light); color: var(--gp-red); }
    .gp-stat-loyalty .gp-stat-icon { background: var(--gp-gold-light); color: var(--gp-gold); }
    .gp-stat-loyalty .gp-stat-val { color: var(--gp-gold); font-size: 20px; }

    /* ── Review & Rating Component ── */
    .gp-review-stars { display: flex; gap: 8px; justify-content: center; margin: 16px 0 8px; flex-direction: row-reverse; }
    .gp-review-star { width: 36px; height: 36px; cursor: pointer; color: var(--border); transition: all 0.2s cubic-bezier(0.4,0,0.2,1); }
    .gp-review-star:hover, .gp-review-star:hover ~ .gp-review-star,
    .gp-review-stars input:checked ~ .gp-review-star { color: var(--gp-gold); transform: scale(1.15); }
    .gp-review-star svg { width: 100%; height: 100%; fill: currentColor; }
    .gp-review-stars input { display: none; }
    .gp-review-label { text-align: center; font-size: 13px; font-weight: 700; color: var(--text-muted); height: 20px; }
    .gp-review-textarea {
        width: 100%; height: 90px; border: 1.5px solid var(--border); border-radius: var(--gp-radius-sm);
        padding: 10px 12px; font-size: 13px; font-family: var(--font-body); color: var(--text-primary);
        resize: vertical; background: var(--surface-muted); transition: var(--gp-transition); box-sizing: border-box;
    }
    .gp-review-textarea:focus { outline: none; border-color: var(--gp-gold); box-shadow: 0 0 0 3px var(--gp-gold-light); }
    .gp-review-tags { display: flex; flex-wrap: wrap; gap: 6px; margin: 12px 0; }
    .gp-review-tag {
        padding: 5px 10px; border-radius: 20px; border: 1.5px solid var(--border);
        font-size: 11px; font-weight: 600; color: var(--text-muted); cursor: pointer;
        transition: var(--gp-transition); user-select: none;
    }
    .gp-review-tag.selected { background: var(--gp-gold-light); border-color: var(--gp-gold); color: var(--gp-gold); }

    /* ── Controls & Search ── */
    .gp-controls {
        display: flex; gap: 12px; align-items: center; flex-wrap: wrap;
        margin-bottom: 28px; padding: 16px 20px; background: var(--card-bg);
        border: 1px solid var(--border); border-radius: var(--gp-radius); box-shadow: var(--gp-shadow-sm);
        box-sizing: border-box; width: 100%;
    }
    .gp-search {
        flex: 1; min-width: 200px; padding: 11px 16px 11px 40px; border: 1.5px solid var(--border);
        border-radius: var(--gp-radius-sm); font-size: 14px; font-family: var(--font-body);
        background: var(--surface-muted) url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='18' height='18' viewBox='0 0 24 24' fill='none' stroke='%239CA3AF' stroke-width='2'%3E%3Ccircle cx='11' cy='11' r='8'/%3E%3Cline x1='21' y1='21' x2='16.65' y2='16.65'/%3E%3C/svg%3E") no-repeat 12px center;
        color: var(--text-primary); transition: var(--gp-transition); box-sizing: border-box;
    }
    .gp-search:focus { outline: none; border-color: var(--gp-gold); box-shadow: 0 0 0 3px var(--gp-gold-light); }
    .gp-filter-tabs { display: flex; gap: 6px; flex-wrap: wrap; }
    .gp-filter-tab {
        padding: 8px 16px; border-radius: 24px; border: 1.5px solid var(--border);
        background: transparent; font-size: 13px; font-weight: 600; cursor: pointer;
        color: var(--text-muted); transition: var(--gp-transition); font-family: var(--font-body); white-space: nowrap;
    }
    .gp-filter-tab.active, .gp-filter-tab:hover {
        background: var(--primary); color: #fff; border-color: var(--primary);
    }

    /* ── Section Containers ── */
    .gp-section { margin-bottom: 36px; scroll-margin-top: 130px; width: 100%; box-sizing: border-box; }
    .gp-section-header {
        display: flex; align-items: center; gap: 12px; padding: 14px 0; margin-bottom: 20px;
        border-bottom: 2px solid var(--border); cursor: pointer; user-select: none;
        transition: var(--gp-transition);
    }
    .gp-section-header:hover { border-bottom-color: var(--gp-gold); }
    .gp-section-dot { width: 12px; height: 12px; border-radius: 50%; flex-shrink: 0; }
    .gp-section-title { font-size: 20px; font-weight: 700; color: var(--text-primary); margin: 0; font-family: var(--font-heading); }
    .gp-section-count {
        font-size: 12px; font-weight: 700; color: #fff; min-width: 24px; height: 24px;
        display: flex; align-items: center; justify-content: center;
        border-radius: 12px; padding: 0 8px;
    }
    .gp-section-chevron { margin-left: auto; color: var(--text-muted); transition: transform 0.3s; }
    .gp-section.collapsed .gp-section-chevron { transform: rotate(-90deg); }
    .gp-section.collapsed .gp-section-body { display: none; }

    /* ── Booking Cards ── */
    .gp-card {
        background: var(--card-bg); border: 1px solid var(--border); border-radius: var(--gp-radius-lg);
        display: flex; overflow: hidden; margin-bottom: 20px;
        transition: var(--gp-transition); position: relative;
        box-shadow: var(--gp-shadow-sm); width: 100%; box-sizing: border-box;
    }
    .gp-card:hover { border-color: rgba(200,169,81,0.4); box-shadow: var(--gp-shadow-hover); transform: translateY(-2px); }
    .gp-card-img {
        width: 240px; flex-shrink: 0; background: var(--surface-muted);
        position: relative; overflow: hidden;
    }
    .gp-card-img img { width: 100%; height: 100%; object-fit: cover; transition: transform 0.6s cubic-bezier(0.4, 0, 0.2, 1); }
    .gp-card:hover .gp-card-img img { transform: scale(1.05); }
    .gp-card-img-overlay {
        position: absolute; bottom: 0; left: 0; right: 0; padding: 10px 14px;
        background: linear-gradient(transparent, rgba(0,0,0,0.6));
    }
    .gp-card-room-type { color: #fff; font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: 1px; }

    .gp-card-body { flex: 1; padding: 20px 24px; display: flex; flex-direction: column; min-width: 0; box-sizing: border-box; }
    .gp-card-top { display: flex; justify-content: space-between; align-items: flex-start; gap: 12px; margin-bottom: 12px; flex-wrap: wrap; }
    .gp-card-ref { font-size: 13px; font-weight: 700; color: var(--text-muted); letter-spacing: 0.5px; display: flex; align-items: center; gap: 6px; flex-wrap: wrap; }
    .gp-chip {
        font-size: 10px; font-weight: 700; text-transform: uppercase; letter-spacing: 1px;
        padding: 3px 10px; border-radius: var(--gp-radius-xs); border: 1px solid;
    }
    .gp-chip-next { color: var(--gp-gold); background: var(--gp-gold-light); border-color: rgba(200,169,81,0.3); }
    .gp-chip-current { color: var(--gp-blue); background: var(--gp-blue-light); border-color: rgba(59,130,246,0.3); }

    .gp-status {
        display: inline-flex; align-items: center; gap: 6px; padding: 5px 12px;
        border-radius: 24px; font-size: 12px; font-weight: 700; white-space: nowrap;
    }
    .gp-status::before { content: ''; width: 7px; height: 7px; border-radius: 50%; }
    .gp-s-confirmed { background: var(--gp-green-light); color: #047857; } .gp-s-confirmed::before { background: var(--gp-green); }
    .gp-s-pending { background: var(--gp-amber-light); color: #B45309; } .gp-s-pending::before { background: var(--gp-amber); }
    .gp-s-checked_in { background: var(--gp-blue-light); color: #1D4ED8; } .gp-s-checked_in::before { background: var(--gp-blue); }
    .gp-s-completed { background: rgba(107,114,128,0.1); color: #4B5563; } .gp-s-completed::before { background: #9CA3AF; }
    .gp-s-cancelled { background: var(--gp-red-light); color: #B91C1C; } .gp-s-cancelled::before { background: var(--gp-red); }

    .gp-card-title { font-size: 19px; font-weight: 700; color: var(--text-primary); font-family: var(--font-heading); margin: 0 0 14px; line-height: 1.3; }

    .gp-card-details { display: grid; grid-template-columns: repeat(auto-fit, minmax(130px, 1fr)); gap: 14px; margin-bottom: 16px; }
    .gp-detail { display: flex; align-items: flex-start; gap: 8px; }
    .gp-detail-icon { color: var(--gp-gold); flex-shrink: 0; margin-top: 2px; }
    .gp-detail-label { font-size: 10px; color: var(--text-muted); text-transform: uppercase; letter-spacing: 0.5px; font-weight: 700; }
    .gp-detail-value { font-size: 13px; font-weight: 600; color: var(--text-primary); }

    .gp-countdown {
        display: inline-flex; align-items: center; gap: 6px; padding: 5px 12px; border-radius: 20px;
        background: linear-gradient(135deg, var(--gp-gold-light), rgba(200,169,81,0.05));
        border: 1px solid rgba(200,169,81,0.2); font-size: 12px; font-weight: 700; color: var(--gp-gold);
    }

    .gp-card-footer {
        display: flex; align-items: center; gap: 10px; flex-wrap: wrap;
        border-top: 1px solid var(--border); padding-top: 14px; margin-top: auto;
    }
    .gp-pay-pill {
        display: inline-flex; align-items: center; gap: 6px; padding: 4px 10px;
        border-radius: var(--gp-radius-xs); font-size: 11px; font-weight: 700;
    }
    .gp-pay-full { background: var(--gp-green-light); color: #047857; border: 1px solid rgba(16,185,129,0.2); }
    .gp-pay-half { background: var(--gp-amber-light); color: #B45309; border: 1px solid rgba(245,158,11,0.2); }
    .gp-pay-unpaid { background: var(--gp-red-light); color: #B91C1C; border: 1px solid rgba(239,68,68,0.2); }

    .gp-card-price { margin-left: auto; text-align: right; }
    .gp-card-price-val { font-size: 20px; font-weight: 800; color: var(--primary); font-family: 'Inter', sans-serif; line-height: 1; }

    /* ── Integrated Payments & Invoices Table Section ── */
    .gp-payments-card {
        background: var(--card-bg);
        border: 1px solid var(--border);
        border-radius: var(--gp-radius-lg);
        box-shadow: var(--gp-shadow-sm);
        padding: 24px;
        width: 100%;
        box-sizing: border-box;
    }
    .gp-payments-controls {
        display: flex;
        gap: 12px;
        align-items: center;
        flex-wrap: wrap;
        margin-bottom: 20px;
    }
    .gp-pay-table-wrap {
        width: 100%;
        max-width: 100%;
        overflow-x: auto;
        -webkit-overflow-scrolling: touch;
        margin-bottom: 16px;
        display: block;
    }
    .gp-pay-table { width: 100%; border-collapse: collapse; text-align: left; }
    .gp-pay-table th {
        padding: 12px 14px; color: var(--text-muted); font-size: 11px; font-weight: 700;
        text-transform: uppercase; letter-spacing: 0.8px; border-bottom: 2px solid var(--border);
        white-space: nowrap;
    }
    .gp-pay-table td { padding: 14px; font-size: 13px; border-bottom: 1px solid var(--border); vertical-align: middle; white-space: nowrap; }
    .gp-pay-table tr:hover { background: var(--surface-muted); }

    /* ── Buttons ── */
    .gp-btn {
        display: inline-flex; align-items: center; gap: 6px; padding: 9px 18px;
        border-radius: var(--gp-radius-sm); font-size: 13px; font-weight: 600; cursor: pointer;
        transition: var(--gp-transition); border: none; font-family: var(--font-body);
        text-decoration: none; white-space: nowrap; position: relative; overflow: hidden;
    }
    .gp-btn-primary { background: var(--primary); color: #fff; }
    .gp-btn-gold { background: linear-gradient(135deg, var(--gp-gold), #DEB84A); color: #fff; }
    .gp-btn-outline { background: transparent; border: 1.5px solid var(--border); color: var(--text-primary); }
    .gp-btn-outline:hover { border-color: var(--gp-gold); color: var(--gp-gold); background: var(--gp-gold-light); }
    .gp-btn-danger { background: transparent; border: 1.5px solid rgba(239,68,68,0.3); color: #DC2626; }
    .gp-btn-danger:hover { background: var(--gp-red-light); border-color: var(--gp-red); }
    .gp-btn-sm { padding: 7px 12px; font-size: 12px; }

    /* ── Luxury Drawer Styling ── */
    .gp-drawer-overlay {
        position: fixed; inset: 0; background: rgba(0,0,0,0.6); backdrop-filter: blur(6px);
        z-index: 9998; opacity: 0; pointer-events: none; transition: opacity 0.3s;
    }
    .gp-drawer-overlay.active { opacity: 1; pointer-events: all; }
    .gp-drawer {
        position: fixed; top: 0; right: -540px; bottom: 0; width: 540px; max-width: 100vw;
        background: var(--card-bg); z-index: 9999; box-shadow: -12px 0 40px rgba(0,0,0,0.25);
        transition: right 0.4s cubic-bezier(0.16, 1, 0.3, 1); overflow-y: auto;
        display: flex; flex-direction: column;
    }
    .gp-drawer-overlay.active .gp-drawer { right: 0; }
    
    .gp-drawer-hero {
        position: relative; height: 210px; width: 100%; overflow: hidden; flex-shrink: 0;
    }
    .gp-drawer-hero img { width: 100%; height: 100%; object-fit: cover; }
    .gp-drawer-hero-overlay {
        position: absolute; inset: 0;
        background: linear-gradient(180deg, rgba(0,0,0,0.4) 0%, rgba(13, 5, 24, 0.92) 100%);
    }
    .gp-drawer-hero .gp-drawer-close {
        position: absolute; top: 16px; right: 16px; z-index: 10;
        width: 36px; height: 36px; border-radius: 50%; border: 1px solid rgba(255,255,255,0.25);
        background: rgba(0,0,0,0.4); color: #ffffff; backdrop-filter: blur(10px);
        cursor: pointer; display: flex; align-items: center; justify-content: center;
        transition: var(--gp-transition);
    }
    .gp-drawer-hero .gp-drawer-close:hover { background: rgba(0,0,0,0.8); transform: rotate(90deg); }
    .gp-drawer-hero-content {
        position: absolute; bottom: 16px; left: 20px; right: 20px; color: #ffffff; z-index: 5;
    }
    .gp-drawer-ref-pill {
        display: inline-block; font-size: 11px; font-weight: 800; letter-spacing: 1px;
        color: var(--gp-gold); text-transform: uppercase; background: rgba(200, 169, 81, 0.2);
        backdrop-filter: blur(10px); padding: 4px 10px; border-radius: 20px;
        border: 1px solid rgba(200, 169, 81, 0.4); margin-bottom: 6px;
    }
    .gp-drawer-title { font-family: var(--font-heading); font-size: 22px; font-weight: 700; color: #ffffff; margin: 0; }

    .gp-drawer-body { padding: 24px; flex: 1; }
    .gp-drawer-section { margin-bottom: 24px; }
    .gp-drawer-sec-title {
        font-size: 11px; font-weight: 800; text-transform: uppercase; letter-spacing: 1px;
        color: var(--text-muted); margin-bottom: 10px;
    }
    .gp-drawer-grid-2 { display: grid; grid-template-columns: 1fr 1fr; gap: 10px; }
    .gp-drawer-info-box {
        background: var(--surface-muted); border: 1px solid var(--border); border-radius: var(--gp-radius-sm);
        padding: 12px; display: flex; align-items: center; gap: 10px; min-width: 0;
    }
    .gp-dib-icon { font-size: 20px; flex-shrink: 0; }
    .gp-dib-label { font-size: 10px; font-weight: 700; text-transform: uppercase; color: var(--text-muted); letter-spacing: 0.5px; }
    .gp-dib-val { font-size: 13px; font-weight: 700; color: var(--text-primary); line-height: 1.2; }
    .gp-dib-sub { font-size: 11px; color: var(--text-muted); margin-top: 2px; }

    .gp-drawer-card {
        background: var(--surface-muted); border: 1px solid var(--border); border-radius: var(--gp-radius-sm);
        padding: 16px; box-sizing: border-box;
    }

    .gp-drawer-amenities { display: flex; flex-wrap: wrap; gap: 6px; }
    .gp-amenity-chip {
        background: var(--card-bg); border: 1px solid var(--border); border-radius: 20px;
        padding: 5px 12px; font-size: 12px; font-weight: 600; color: var(--text-primary);
    }

    .gp-price-row { display: flex; justify-content: space-between; align-items: center; font-size: 13px; color: var(--text-primary); margin-bottom: 8px; }
    .gp-price-divider { height: 1px; background: var(--border); margin: 10px 0; }

    .gp-drawer-actions-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 10px; }
    .gp-drawer-action-btn {
        display: flex; align-items: center; gap: 8px; padding: 11px 14px;
        border-radius: var(--gp-radius-sm); font-size: 12px; font-weight: 600; text-decoration: none;
        cursor: pointer; transition: var(--gp-transition); border: 1px solid var(--border); box-sizing: border-box;
    }
    .gp-drawer-action-btn.gold { background: linear-gradient(135deg, var(--gp-gold), #DEB84A); color: #ffffff; border: none; }
    .gp-drawer-action-btn.outline { background: var(--card-bg); color: var(--text-primary); }
    .gp-drawer-action-btn.outline:hover { border-color: var(--gp-gold); color: var(--gp-gold); background: var(--gp-gold-light); }

    @media (max-width: 480px) {
        .gp-drawer-grid-2, .gp-drawer-actions-grid { grid-template-columns: 1fr; }
    }

    /* ── Welcoming Empty State ── */
    .gp-empty {
        text-align: center; padding: 56px 20px; background: var(--card-bg);
        border: 1px solid var(--border); border-radius: var(--gp-radius-lg); box-shadow: var(--gp-shadow-sm);
        margin-bottom: 32px; width: 100%; box-sizing: border-box;
    }
    .gp-empty-icon {
        width: 100px; height: 100px; margin: 0 auto 20px; border-radius: 50%;
        background: linear-gradient(135deg, var(--gp-gold-light), rgba(200,169,81,0.05));
        display: flex; align-items: center; justify-content: center; font-size: 48px;
    }
    .gp-empty h3 { font-family: var(--font-heading); font-size: 24px; font-weight: 700; margin: 0 0 8px; color: var(--text-primary); }
    .gp-empty p { color: var(--text-muted); font-size: 14px; margin: 0 0 28px; max-width: 400px; margin-left: auto; margin-right: auto; line-height: 1.6; }

    /* ── Loyalty Section ── */
    .gp-loyalty {
        background: var(--card-bg); border: 1px solid var(--border); border-radius: var(--gp-radius-lg);
        padding: 24px; margin-bottom: 36px; box-shadow: var(--gp-shadow-sm); scroll-margin-top: 130px;
        width: 100%; box-sizing: border-box;
    }
    .gp-loyalty-header { display: flex; align-items: center; justify-content: space-between; margin-bottom: 14px; flex-wrap: wrap; gap: 10px; }
    .gp-loyalty-title { font-family: var(--font-heading); font-size: 20px; font-weight: 700; color: var(--text-primary); }
    .gp-loyalty-bar-bg { width: 100%; height: 8px; border-radius: 4px; background: var(--border); overflow: hidden; margin: 14px 0; }
    .gp-loyalty-bar-fill { height: 100%; border-radius: 4px; background: linear-gradient(90deg, var(--gp-gold), #E2C46A); transition: width 1s ease; }
    .gp-loyalty-meta { display: flex; justify-content: space-between; font-size: 12px; color: var(--text-muted); font-weight: 600; }

    /* ── MOBILE BREAKPOINTS FIXES ── */
    @media (max-width: 1024px) {
        .gp-stats { grid-template-columns: repeat(3, 1fr); }
    }

    @media (max-width: 768px) {
        .gp-shell { padding: 16px 12px 100px; width: 100%; max-width: 100%; }
        .gp-profile { padding: 20px 16px; margin-bottom: 20px; }
        .gp-profile-inner { flex-direction: column; align-items: flex-start; gap: 16px; }
        .gp-profile-left { flex-direction: row; align-items: center; gap: 14px; width: 100%; }
        .gp-avatar { width: 64px; height: 64px; font-size: 22px; }
        .gp-profile-info h2 { font-size: 20px; }
        .gp-profile-info .gp-email { font-size: 13px; }
        .gp-profile-right { width: 100%; }
        .gp-edit-profile-btn { width: 100%; justify-content: center; }

        .gp-quick-toolbar-wrap { top: 64px; margin-bottom: 20px; }
        .gp-quick-toolbar { padding: 8px; gap: 6px; }
        .gp-toolbar-btn { padding: 8px 12px; font-size: 12px; }

        .gp-stats { grid-template-columns: repeat(2, 1fr); gap: 10px; margin-bottom: 24px; }
        .gp-stat-card { padding: 14px 8px; }
        .gp-stat-icon { width: 38px; height: 38px; margin-bottom: 6px; }
        .gp-stat-icon svg { width: 18px; height: 18px; }
        .gp-stat-val { font-size: 22px; }
        .gp-stat-label { font-size: 11px; }
        .gp-stat-sub { font-size: 10px; display: none; }

        .gp-controls { padding: 12px; flex-direction: column; align-items: stretch; gap: 10px; margin-bottom: 20px; }
        .gp-search { min-width: 0; width: 100%; font-size: 13px; padding: 10px 14px 10px 38px; }
        .gp-filter-tabs { width: 100%; display: grid; grid-template-columns: repeat(3, 1fr); gap: 6px; }
        .gp-filter-tab { padding: 8px 4px; font-size: 11px; text-align: center; }

        .gp-card { flex-direction: column; margin-bottom: 16px; }
        .gp-card-img { width: 100%; height: 180px; }
        .gp-card-body { padding: 16px; }
        .gp-card-title { font-size: 17px; margin-bottom: 10px; }
        .gp-card-details { grid-template-columns: 1fr 1fr; gap: 10px; margin-bottom: 14px; }
        .gp-detail-value { font-size: 12px; }
        .gp-detail-label { font-size: 10px; }
        .gp-card-footer { flex-direction: column; align-items: stretch; gap: 8px; }
        .gp-card-price { margin-left: 0; display: flex; justify-content: space-between; align-items: center; width: 100%; margin-top: 4px; }
        .gp-card-price-val { font-size: 20px; }
        .gp-btn { justify-content: center; width: 100%; }

        .gp-payments-card { padding: 16px; }
        .gp-payments-controls { flex-direction: column; align-items: stretch; gap: 10px; }
        .pay-date-container { flex-direction: column; align-items: stretch; width: 100%; gap: 6px; }
        .pay-date-container input { width: 100%; }
        #payFilterTabs { display: grid; grid-template-columns: repeat(3, 1fr); gap: 6px; width: 100%; }
        #payFilterTabs .gp-filter-tab { padding: 8px 4px; font-size: 11px; text-align: center; }
        
        .gp-drawer { width: 100%; right: -100%; }
    }

    @media (max-width: 480px) {
        .gp-filter-tabs { grid-template-columns: repeat(2, 1fr); }
        #payFilterTabs { grid-template-columns: repeat(2, 1fr); }
        .gp-card-details { grid-template-columns: 1fr; }
    }
    </style>
    <link rel="stylesheet" href="../assets/css/guest.css?v=6">
    <script src="../assets/js/guest.js?v=5" defer></script>
    <link rel="stylesheet" href="../assets/css/amenities.css">
<link rel="stylesheet" href="../assets/css/stays.css?v=1">
    <link rel="stylesheet" href="../assets/css/guest-dashboard.css?v=1">
</head>
<body class="app-page logged-in guest-page guest-hub">
<?php include '../includes/guest_header.php'; ?>

<div class="section gp-shell" id="guest-main">
    <!-- Toast Container -->
    <div class="gp-toast-container" id="gpToasts"></div>

    <!-- Breadcrumb -->
    <a href="../" style="display:inline-flex; align-items:center; gap:6px; margin-bottom:20px; color:var(--text-muted); text-decoration:none; font-size:13px; font-weight:600; transition: color 0.2s;" onmouseover="this.style.color='var(--gp-gold)'" onmouseout="this.style.color='var(--text-muted)'">
        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="19" y1="12" x2="5" y2="12"/><polyline points="12 19 5 12 12 5"/></svg>
        Back to Home
    </a>

    <!-- Success Toast Notification Handler -->
    <?php if (isset($_GET['msg'])): ?>
    <script>
    document.addEventListener('DOMContentLoaded', function() {
        const msgs = {
            'cancelled': { title: 'Cancellation', headline: 'Reservation Cancelled', desc: 'Your reservation has been cancelled successfully.', type: 'cancellation' },
            'refund_requested': { title: 'Refund', headline: 'Refund Requested', desc: 'Your request is submitted and will be processed in 3-5 days.', type: 'refund' },
            'review_submitted': { title: 'Review', headline: 'Thank You!', desc: 'Your feedback helps us improve our services.', type: 'review' },
            'service_request_sent': { title: 'Guest Request', headline: 'Request received', desc: 'Your request number and status are in Guest Requests below.', type: 'success' },
            'request_sent': { title: 'Service Request', headline: 'Request Sent', desc: 'The front desk has received your request.', type: 'housekeeping' },
            'payment_verified': { title: 'Payment status', headline: 'Check your reservation', desc: 'Your reservation shows its latest payment status.', type: 'success' }
        };
        const msgKey = '<?= htmlspecialchars($_GET['msg']) ?>';
        if (msgs[msgKey]) {
            showToast(msgs[msgKey]);
        } else {
            showToast({ title: 'Success', headline: 'Action Completed', desc: 'The operation was successful.', type: 'success' });
        }
    });
    </script>
    <?php endif; ?>


    <?php
    $featuredStay = $groups['current'][0] ?? null;
    if (!$featuredStay) {
        foreach ($groups['upcoming'] as $stay) {
            if ($stay['id'] === $nextUpcomingId) { $featuredStay = $stay; break; }
        }
    }
    $guestRequestList = [];
    ?>
    <?php if ($serviceError && !in_array((int)($serviceDraft['reservation_id'] ?? 0), array_map('intval', array_column($groups['current'], 'id')), true)): ?>
        <p class="guest-form-error" role="alert"><?= htmlspecialchars($serviceError) ?> <a href="../#contact">Contact Hotel</a></p>
    <?php endif; ?>
    <div class="guest-welcome">
        <div><p class="guest-eyebrow">Your guest hub</p><h1>Welcome, <?= htmlspecialchars($guestName) ?>.</h1><p>A comfortable stay, with everything in one place.</p></div>
        <a class="guest-text-link" href="../#rooms">Book another stay &rarr;</a>
    </div>
    <?php if ($featuredStay):
        $featuredPaid = 0;
        $featuredPaymentIds = [];
        foreach ($allPayments as $entry) {
            if ($entry['reservation_id'] == $featuredStay['id'] && $entry['payment_status'] === 'paid' && !isset($featuredPaymentIds[$entry['payment_id']])) {
                $featuredPaid += $entry['paid_amount'];
                $featuredPaymentIds[$entry['payment_id']] = true;
            }
        }
        $featuredNights = (new DateTime($featuredStay['check_out']))->diff(new DateTime($featuredStay['check_in']))->days ?: 1;
        $featuredRef = RES_PREFIX . str_pad($featuredStay['id'], 6, '0', STR_PAD_LEFT);
    ?>
    <section class="guest-stay" aria-labelledby="featured-stay-title">
        <div>
            <p class="guest-eyebrow"><?= $featuredStay['status'] === 'checked_in' ? 'Your current stay' : 'Your upcoming stay' ?></p>
            <span class="gp-status gp-s-<?= htmlspecialchars($featuredStay['status']) ?>"><?= $featuredStay['status'] === 'checked_in' ? 'Checked in' : ucfirst($featuredStay['status']) ?></span>
            <h2 id="featured-stay-title"><?= htmlspecialchars($featuredStay['room_type']) ?> &middot; Room <?= htmlspecialchars($featuredStay['room_number']) ?></h2>
            <p class="guest-stay-reference">Reservation <?= htmlspecialchars($featuredRef) ?> &middot; <?= htmlspecialchars(stayLabel($featuredStay)) ?></p>
            <dl class="guest-stay-dates">
                <div><dt>Check-in</dt><dd><?= htmlspecialchars(stayDate($featuredStay)) ?></dd></div>
                <div><dt>Check-out</dt><dd><?= htmlspecialchars(stayDate($featuredStay,true)) ?></dd></div>
            </dl>
            <div class="guest-stay-actions">
                <button type="button" class="guest-button" onclick="openDrawer(<?= (int)$featuredStay['id'] ?>)">View &amp; Manage Reservation</button>
                <?php if (empty($featuredStay['needs_review']) && $featuredStay['status'] === 'pending' && $featuredPaid < $featuredStay['total_amount'] && !empty($featuredStay['paymongo_session_id'])): ?>
                    <a class="guest-button" href="pay.php?id=<?= (int)$featuredStay['id'] ?>">Pay Now</a>
                <?php endif; ?>
            </div>
        </div>
        <div class="guest-stay-side">
            <strong><?= $featuredPaid >= $featuredStay['total_amount'] ? 'Fully paid' : ($featuredPaid > 0 ? 'Partially paid' : 'Payment pending') ?></strong>
            <p><?= CURRENCY_SYM ?><?= number_format($featuredPaid, 2) ?> paid of <?= CURRENCY_SYM ?><?= number_format($featuredStay['total_amount'], 2) ?></p>
            <?php if (!empty($featuredStay['needs_review'])): ?>
                <p>Payment received. Contact the front desk about your reserved time. Do not pay again.</p>
            <?php elseif ($featuredStay['status'] === 'pending'): ?>
                <p>Your reservation is pending. Open your reservation to review its details and payment status.</p>
            <?php elseif ($featuredStay['status'] === 'checked_in'): ?>
                <p>Make yourself comfortable. Our team is here to help with your stay.</p>
            <?php else: ?>
                <p>We look forward to welcoming you. Keep your booking reference and a valid ID ready for check-in.</p>
            <?php endif; ?>
            <?php if ($featuredStay['status'] === 'checked_in'): ?>
                <button type="button" class="guest-button" onclick="openGuidedModal(<?= (int)$featuredStay['id'] ?>)">Request Service</button>
            <?php else: ?>
                <a class="guest-button guest-button-secondary" href="../#contact">Contact Hotel</a>
            <?php endif; ?>
        </div>
    </section>
    <?php elseif (!empty($reservations)): ?>
        <section class="guest-stay guest-stay-empty" aria-labelledby="next-visit-title">
            <div class="guest-next-visit">
                <span class="guest-next-visit-icon" aria-hidden="true">
                    <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="5" width="18" height="16" rx="2"/><path d="M16 3v4M8 3v4M3 11h18M8 15h3"/></svg>
                </span>
                <div>
                    <p class="guest-eyebrow">Your next visit</p>
                    <h2 id="next-visit-title">No upcoming stay yet</h2>
                    <p class="guest-next-visit-note">Your past reservations are saved below. Find a room for your next visit.</p>
                </div>
            </div>
            <div class="guest-stay-side">
                <a class="guest-button guest-next-visit-button" href="../#rooms">Find a room <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12h14m-6-6 6 6-6 6"/></svg></a>
            </div>
        </section>
    <?php endif; ?>
    <nav class="guest-quick-actions" aria-label="Guest quick actions">
        <a href="#my-bookings">
            <span class="guest-action-icon" aria-hidden="true"><svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="5" width="18" height="16" rx="2"/><path d="M16 3v4M8 3v4M3 11h18m-13 5 2 2 4-4"/></svg></span>
            <span class="guest-action-copy"><strong>My Bookings</strong><span>Upcoming and previous stays</span></span>
            <svg class="guest-action-arrow" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m9 5 7 7-7 7"/></svg>
        </a>
        <a href="#guest-services">
            <span class="guest-action-icon" aria-hidden="true"><svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><path d="M4 14a8 8 0 0 1 16 0v3H4v-3Zm-2 7h20M10 3h4m-2 0v3"/></svg></span>
            <span class="guest-action-copy"><strong>Guest Requests</strong><span>Request help and track progress</span></span>
            <svg class="guest-action-arrow" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m9 5 7 7-7 7"/></svg>
        </a>
        <a href="transactions">
            <span class="guest-action-icon" aria-hidden="true"><svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><path d="M6 3h12v18l-3-2-3 2-3-2-3 2V3Zm3 5h6m-6 4h6m-6 4h3"/></svg></span>
            <span class="guest-action-copy"><strong>Transaction History</strong><span>Review your payments</span></span>
            <svg class="guest-action-arrow" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m9 5 7 7-7 7"/></svg>
        </a>
        <a href="profile">
            <span class="guest-action-icon" aria-hidden="true"><svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="8" r="4"/><path d="M4 21v-2a8 8 0 0 1 16 0v2"/></svg></span>
            <span class="guest-action-copy"><strong>My Profile</strong><span>Account and preferences</span></span>
            <svg class="guest-action-arrow" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m9 5 7 7-7 7"/></svg>
        </a>
    </nav>
    <h2 class="guest-hub-heading" id="my-bookings" tabindex="-1">My Bookings</h2>
    <!-- 4. WELCOMING EMPTY STATE (If 0 Bookings) -->
    <?php if (empty($reservations)): ?>
    <div class="gp-empty">
        <div class="gp-empty-icon">
            <svg width="40" height="40" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5"><path d="M3 9l9-7 9 7v11a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/></svg>
        </div>
        <h3>Welcome to RESERVA!</h3>
        <p>You don't have any reservations yet. Discover our premium rooms, suites, and exclusive offers for your next getaway.</p>
        <div style="display:flex; gap:12px; justify-content:center; flex-wrap:wrap;">
            <a href="../#rooms" class="gp-btn gp-btn-gold" style="padding:14px 28px; font-size:15px;">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M3 9l9-7 9 7v11a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/></svg>
                Book Your Stay
            </a>
            <a href="../#amenities" class="gp-btn gp-btn-outline" style="padding:14px 28px; font-size:15px;">Explore Amenities</a>
        </div>
    </div>
    <?php else: ?>

    <!-- 5. SEARCH & FILTER BAR -->
    <div class="gp-controls">
        <input type="text" class="gp-search" id="gpSearch" placeholder="Search by booking ID, room type..." autocomplete="off" aria-label="Search bookings">
        <div class="gp-filter-tabs" id="gpFilterTabs" role="tablist">
            <button class="gp-filter-tab active" data-filter="all" role="tab">All Stays</button>
            <button class="gp-filter-tab" data-filter="upcoming" role="tab">Upcoming</button>
            <button class="gp-filter-tab" data-filter="current" role="tab">Current</button>
            <button class="gp-filter-tab" data-filter="past" role="tab">Past</button>
            <button class="gp-filter-tab" data-filter="cancelled" role="tab">Cancelled</button>
        </div>
    </div>

    <div id="gpNoResults" class="gp-no-results" style="display:none; text-align:center; padding:40px; color:var(--text-muted);">
        <div style="font-size:18px; font-weight:700; color:var(--text-primary); margin-bottom:8px;">No bookings match your filter</div>
        <p>Try adjusting your search query or tab filters.</p>
    </div>

    <!-- 6. BOOKING SECTIONS -->
    <div id="gpSections">
    <?php
    $sectionConfig = [
        'current'   => ['id' => 'sec-current',   'title' => 'Current Stay',    'dot' => '#3B82F6', 'bg' => 'var(--gp-blue)'],
        'upcoming'  => ['id' => 'sec-upcoming',  'title' => 'Upcoming Stays',   'dot' => '#10B981', 'bg' => 'var(--gp-green)'],
        'past'      => ['id' => 'sec-past',      'title' => 'Past Stays',  'dot' => '#9CA3AF', 'bg' => '#6B7280'],
        'cancelled' => ['id' => 'sec-cancelled', 'title' => 'Cancelled Stays',  'dot' => '#EF4444', 'bg' => 'var(--gp-red)'],
    ];

    foreach ($sectionConfig as $groupKey => $cfg):
        if (empty($groups[$groupKey])) continue;
    ?>
    <div class="gp-section" id="<?= $cfg['id'] ?>" data-section="<?= $groupKey ?>">
        <div class="gp-section-header" onclick="this.parentElement.classList.toggle('collapsed')" role="button" tabindex="0">
            <div class="gp-section-dot" style="background:<?= $cfg['dot'] ?>"></div>
            <h3 class="gp-section-title"><?= $cfg['title'] ?></h3>
            <span class="gp-section-count" style="background:<?= $cfg['bg'] ?>"><?= count($groups[$groupKey]) ?></span>
            <svg class="gp-section-chevron" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="6 9 12 15 18 9"/></svg>
        </div>
        <div class="gp-section-body">
        <?php foreach ($groups[$groupKey] as $r):
            $rid = $r['id'];
            $nights = (new DateTime($r['check_out']))->diff(new DateTime($r['check_in']))->days ?: 1;
            $refId = RES_PREFIX . str_pad($rid, 6, '0', STR_PAD_LEFT);
            $isNext = ($rid === $nextUpcomingId);
            $isCurrent = ($r['status'] === 'checked_in');

            $addonsStmt = $pdo->prepare("SELECT ra.*, a.name, a.price FROM reserva_reservation_addons ra JOIN reserva_addons a ON ra.addon_id = a.id WHERE ra.reservation_id = ?");
            $addonsStmt->execute([$rid]);
            $addons = array_merge($addonsStmt->fetchAll(),amenityBilledRows($pdo,$rid));

            $paymentStmt = $pdo->prepare("SELECT * FROM reserva_payments WHERE reservation_id = ? ORDER BY payment_date DESC LIMIT 1");
            $paymentStmt->execute([$rid]);
            $payment = $paymentStmt->fetch();

            $revStmt = $pdo->prepare("SELECT * FROM reserva_reviews WHERE reservation_id = ?");
            $revStmt->execute([$rid]);
            $existingReview = $revStmt->fetch();

            $paidStmt = $pdo->prepare("SELECT COALESCE(SUM(amount),0) FROM reserva_payments WHERE reservation_id = ? AND status='paid'");
            $paidStmt->execute([$rid]);
            $totalPaid = $paidStmt->fetchColumn();

            $payClass = 'gp-pay-unpaid'; $payLabel = 'Unpaid';
            if ($totalPaid >= $r['total_amount']) { $payClass = 'gp-pay-full'; $payLabel = 'Fully Paid'; }
            elseif ($totalPaid > 0) { $payClass = 'gp-pay-half'; $payLabel = 'Partial'; }

            $statusLabel = $r['status'] === 'checked_in' ? 'Checked In' : ucfirst($r['status']);
            $canCancel = false;
            if (in_array($r['status'], ['pending', 'confirmed'])) {
                $h = (stayBounds($r)[0]->getTimestamp() - time()) / 3600;
                if ($h > 0) $canCancel = true;
            }
            $guests = ($r['adults'] ?? 1) . ' Adult' . (($r['adults'] ?? 1) > 1 ? 's' : '');
            if (($r['children'] ?? 0) > 0) { $guests .= ', ' . $r['children'] . ' Child' . ($r['children'] > 1 ? 'ren' : ''); }

            $daysUntil = 0;
            if ($groupKey === 'upcoming') {
                $daysUntil = max(0, (int)((stayBounds($r)[0]->getTimestamp() - time()) / 86400));
            }
            $remainingNights = 0;
            if ($isCurrent) {
                $remainingNights = max(0, (int)((strtotime($r['check_out']) - time()) / 86400));
            }
        ?>
        <?php
            $cardImgSrc = '../assets/img/hero_bg.png';
            if (!empty($r['room_image'])) {
                $cardImgSrc = (strpos($r['room_image'], 'http') === 0 || strpos($r['room_image'], '/') === 0) ? $r['room_image'] : '../' . $r['room_image'];
            }
        ?>
        <div class="gp-card <?= $isCurrent ? 'gp-card-current' : ($isNext ? 'gp-card-next' : '') ?>"
             data-ref="<?= strtolower($refId) ?>" data-room="<?= strtolower($r['room_type'] . ' ' . $r['room_number']) ?>"
             data-status="<?= $r['status'] ?>" data-group="<?= $groupKey ?>"
             data-checkin="<?= $r['check_in'] ?>" data-created="<?= $r['created_at'] ?>" data-amount="<?= $r['total_amount'] ?>">

            <div class="gp-card-img">
                <img src="<?= htmlspecialchars($cardImgSrc) ?>" alt="<?= htmlspecialchars($r['room_type']) ?>" loading="lazy" onerror="this.src='../assets/img/hero_bg.png'">
                <div class="gp-card-img-overlay"><span class="gp-card-room-type"><?= htmlspecialchars($r['room_type']) ?></span></div>
            </div>

            <div class="gp-card-body">
                <?php if (!empty($r['needs_review'])): ?><p class="stay-review-notice">Payment received. Contact the front desk to arrange your room or refund. Do not pay again.</p><?php endif; ?>
                <div class="gp-card-top">
                    <div>
                        <div class="gp-card-ref">
                            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M4 19.5A2.5 2.5 0 0 1 6.5 17H20"/><path d="M6.5 2H20v20H6.5A2.5 2.5 0 0 1 4 19.5v-15A2.5 2.5 0 0 1 6.5 2z"/></svg>
                            <?= $refId ?>
                            <?php if ($isNext): ?><span class="gp-chip gp-chip-next">Next Stay</span><?php endif; ?>
                            <?php if ($isCurrent): ?><span class="gp-chip gp-chip-current">Now</span><?php endif; ?>
                        </div>
                        <h3 class="gp-card-title" style="margin-top:8px;"><?= $r['room_type'] ?> — Room <?= $r['room_number'] ?></h3>
                    </div>
                    <span class="gp-status gp-s-<?= $r['status'] ?>"><?= !empty($r['needs_review'])?'Needs staff review':$statusLabel ?></span>
                </div>

                <div class="gp-card-details">
                    <div class="gp-detail">
                        <svg class="gp-detail-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="4" width="18" height="18" rx="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg>
                        <div><div class="gp-detail-label">Check-in</div><div class="gp-detail-value"><?= htmlspecialchars(stayDate($r)) ?></div></div>
                    </div>
                    <div class="gp-detail">
                        <svg class="gp-detail-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="4" width="18" height="18" rx="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg>
                        <div><div class="gp-detail-label">Check-out</div><div class="gp-detail-value"><?= htmlspecialchars(stayDate($r,true)) ?></div></div>
                    </div>
                    <div class="gp-detail">
                        <svg class="gp-detail-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/></svg>
                        <div>
                            <div class="gp-detail-label"><?= htmlspecialchars(stayLabel($r)) ?></div>
                            <div class="gp-detail-value"><?= $guests ?></div>
                        </div>
                    </div>
                    <?php if ($daysUntil > 0 && $groupKey === 'upcoming'): ?>
                    <div class="gp-detail">
                        <div class="gp-countdown">
                            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>
                            <?= $daysUntil ?> day<?= $daysUntil > 1 ? 's' : '' ?> away
                        </div>
                    </div>
                    <?php endif; ?>
                </div>

                <?php if ($r['discount_claim']): ?>
                    <p style="line-height:1.6;"><?= htmlspecialchars(discountNotice($r['discount_claim'])) ?></p>
                <?php endif; ?>
                <div class="gp-card-footer">
                    <button class="gp-btn gp-btn-primary gp-btn-sm" onclick="openDrawer(<?= $rid ?>)">
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/></svg>
                        <?= $isCurrent || $isNext ? 'Manage Booking' : 'View Details' ?>
                    </button>
                    <?php if (empty($r['needs_review']) && $r['status'] === 'pending' && $totalPaid < $r['total_amount'] && !empty($r['paymongo_session_id'])): ?>
                        <a class="gp-btn gp-btn-gold gp-btn-sm" href="pay.php?id=<?= $rid ?>">Pay Now</a>
                    <?php endif; ?>
                    <?php if ($canCancel): ?>
                        <button class="gp-btn gp-btn-danger gp-btn-sm" onclick="openCancelModal(<?= $rid ?>)">Cancel</button>
                    <?php endif; ?>
                    <?php if ($groupKey === 'past' && !$existingReview): ?>
                        <button class="gp-btn gp-btn-gold gp-btn-sm" onclick="openDrawer(<?= $rid ?>)">
                            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 2l3.09 6.26L22 9.27l-5 4.87 1.18 6.88L12 17.77l-6.18 3.25L7 14.14 2 9.27l6.91-1.01L12 2z"/></svg>
                            Leave Review
                        </button>
                    <?php endif; ?>
                    <?php if ($groupKey === 'past' && $existingReview): ?>
                        <button class="gp-btn gp-btn-outline gp-btn-sm" onclick="openDrawer(<?= $rid ?>)" style="color:var(--gp-gold); border-color:var(--gp-gold);">
                            ★ Reviewed (<?= $existingReview['rating'] ?>/5)
                        </button>
                    <?php endif; ?>

                    <div class="gp-card-price">
                        <div class="gp-pay-pill <?= $payClass ?>" style="margin-bottom:4px;">
                            <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3"><polyline points="20 6 9 17 4 12"/></svg>
                            <?= $payLabel ?>
                        </div>
                        <div class="gp-card-price-val"><?= CURRENCY_SYM ?><?= number_format($r['total_amount'], 2) ?></div>
                    </div>
                </div>
            </div>
        </div>

        <!-- LUXURY HOSPITALITY MANAGE BOOKING DRAWER -->
        <div class="gp-drawer-overlay" id="drawer_<?= $rid ?>" onclick="if(event.target === this) closeDrawer(<?= $rid ?>)">
            <div class="gp-drawer" onclick="event.stopPropagation()">
                <!-- Hero Header -->
                <div class="gp-drawer-hero">
                    <img src="<?= htmlspecialchars($cardImgSrc) ?>" alt="<?= htmlspecialchars($r['room_type']) ?>" onerror="this.src='../assets/img/hero_bg.png'">
                    <div class="gp-drawer-hero-overlay"></div>
                    <button class="gp-drawer-close" onclick="closeDrawer(<?= $rid ?>)" aria-label="Close drawer">
                        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
                    </button>
                    <div class="gp-drawer-hero-content">
                        <div class="gp-drawer-ref-pill"><?= $refId ?></div>
                        <h2 class="gp-drawer-title"><?= htmlspecialchars($r['room_type']) ?></h2>
                        <div style="display:flex; align-items:center; gap:8px; margin-top:6px; flex-wrap:wrap;">
                            <span class="gp-status gp-s-<?= $r['status'] ?>"><?= $statusLabel ?></span>
                            <span class="gp-pay-pill <?= $payClass ?>"><?= $payLabel ?></span>
                        </div>
                    </div>
                </div>

                <div class="gp-drawer-body">
                    <?php if ($r['status'] === 'checked_in'): ?>
                    <div class="guest-manage-service">
                        <div><strong>Need something for your stay?</strong><p>Room <?= htmlspecialchars($r['room_number']) ?> &middot; <?= htmlspecialchars($refId) ?></p></div>
                        <button type="button" class="guest-button" onclick="openGuidedModal(<?= $rid ?>)">Request Service</button>
                    </div>
                    <?php elseif (in_array($r['status'], ['pending', 'confirmed'], true)): ?>
                    <div class="guest-manage-service"><span>Questions before your stay?</span><a class="guest-button guest-button-secondary" href="../#contact">Contact Hotel</a></div>
                    <?php endif; ?>
                    <!-- 1. Stay Overview Grid -->
                    <div class="gp-drawer-section">
                        <div class="gp-drawer-sec-title">Stay Overview</div>
                        <div class="gp-drawer-grid-2">
                            <div class="gp-drawer-info-box">
                                <div class="gp-dib-icon"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="4" width="18" height="18" rx="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg></div>
                                <div>
                                    <div class="gp-dib-label">Check-in</div>
                                    <div class="gp-dib-val"><?= htmlspecialchars(stayDate($r)) ?></div>
                                    <div class="gp-dib-sub">From <?= stayBounds($r)[0]->format('g:i A') ?></div>
                                </div>
                            </div>
                            <div class="gp-drawer-info-box">
                                <div class="gp-dib-icon"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg></div>
                                <div>
                                    <div class="gp-dib-label">Check-out</div>
                                    <div class="gp-dib-val"><?= htmlspecialchars(stayDate($r,true)) ?></div>
                                    <div class="gp-dib-sub">Until <?= stayBounds($r)[1]->format('g:i A') ?></div>
                                </div>
                            </div>
                            <div class="gp-drawer-info-box">
                                <div class="gp-dib-icon"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 2l-2 2m-1.5 1.5L16 7v3h-3v3h-3v3H7v3H2v-5l9.5-9.5z"/><circle cx="17.5" cy="6.5" r="2.5"/></svg></div>
                                <div>
                                    <div class="gp-dib-label">Room Details</div>
                                    <div class="gp-dib-val">Room <?= $r['room_number'] ?><?php if(!empty($r['floor'])) echo ' (Floor ' . $r['floor'] . ')'; ?></div>
                                    <div class="gp-dib-sub"><?= $r['room_type'] ?></div>
                                </div>
                            </div>
                            <div class="gp-drawer-info-box">
                                <div class="gp-dib-icon"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg></div>
                                <div>
                                    <div class="gp-dib-label">Guests & Duration</div>
                                    <div class="gp-dib-val"><?= $guests ?></div>
                                    <div class="gp-dib-sub"><?= htmlspecialchars(stayLabel($r)) ?></div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- 2. Guest Information -->
                    <div class="gp-drawer-section">
                        <div class="gp-drawer-sec-title">Primary Guest Information</div>
                        <div class="gp-drawer-card">
                            <div style="display:flex; align-items:center; gap:14px;">
                                <div class="gp-avatar" style="width:48px; height:48px; font-size:18px;">
                                    <?= $initials ?>
                                </div>
                                <div>
                                    <div style="font-weight:700; font-size:15px; color:var(--text-primary);"><?= htmlspecialchars($guestName) ?></div>
                                    <div style="font-size:13px; color:var(--text-muted);"><?= htmlspecialchars($guestEmail) ?></div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- 3. Room Amenities -->
                    <?php if (!empty($r['amenities'])): 
                        $amenitiesList = array_map('trim', explode(',', $r['amenities']));
                    ?>
                    <div class="gp-drawer-section">
                        <div class="gp-drawer-sec-title">Room Amenities & Features</div>
                        <div class="gp-drawer-amenities">
                            <?php foreach ($amenitiesList as $amenity): if(empty($amenity)) continue; ?>
                                <span class="gp-amenity-chip"><?= htmlspecialchars($amenity) ?></span>
                            <?php endforeach; ?>
                        </div>
                    </div>
                    <?php endif; ?>

                    <!-- 4. Itemized Price Breakdown -->
                    <div class="gp-drawer-section">
                        <div class="gp-drawer-sec-title">Billing & Payment Summary</div><p>Complimentary breakfast for 2 included per room.</p>
                        <?php if ($r['discount_claim']): ?><p style="line-height:1.6;"><?= htmlspecialchars(discountNotice($r['discount_claim'])) ?></p><?php endif; ?>
                        <div class="gp-drawer-card">
                            <div class="gp-price-row">
                                <span><?= htmlspecialchars($r['room_type']) ?> · <?= htmlspecialchars(stayChargeDescription($r,CURRENCY_SYM)) ?></span>
                                <span style="font-weight:600;"><?= CURRENCY_SYM ?><?= number_format(stayRoomTotal($r), 2) ?></span>
                            </div>
                            <?php if (!empty($addons)): ?>
                                <?php foreach ($addons as $ad): 
                                    $adPrice = $ad['subtotal'] ?? (($ad['price'] ?? 0) * ($ad['quantity'] ?? 1));
                                ?>
                                <div class="gp-price-row">
                                    <span>Add-on: <?= htmlspecialchars($ad['name']) ?><?= ($ad['quantity'] ?? 1) > 1 ? ' (' . $ad['quantity'] . 'x)' : '' ?></span>
                                    <span style="font-weight:600;"><?= CURRENCY_SYM ?><?= number_format($adPrice, 2) ?></span>
                                </div>
                                <?php endforeach; ?>
                            <?php endif; ?>
                            <div class="gp-price-divider"></div>
                            <div class="gp-price-row total-row">
                                <span style="font-weight:700;">Total Stay Amount</span>
                                <span style="color:var(--primary); font-size:18px; font-weight:800;"><?= CURRENCY_SYM ?><?= number_format($r['total_amount'], 2) ?></span>
                            </div>
                            <div class="gp-price-row" style="margin-top:8px; font-size:12px; color:var(--text-muted);">
                                <span>Total Paid to Date</span>
                                <span style="font-weight:700; color:var(--gp-green);"><?= CURRENCY_SYM ?><?= number_format($totalPaid, 2) ?></span>
                            </div>
                            <?php if ($r['total_amount'] - $totalPaid > 0): ?>
                            <div class="gp-price-row" style="margin-top:4px; font-size:12px; color:var(--gp-amber);">
                                <span><?= $r['status']==='checked_in'?'Balance Due at Front Desk':'Balance Due at Check-in' ?></span>
                                <span style="font-weight:700;"><?= CURRENCY_SYM ?><?= number_format($r['total_amount'] - $totalPaid, 2) ?></span>
                            </div>
                            <?php endif; ?>
                        </div>
                    </div>

                    <!-- Secure checkout for unpaid online bookings; other balances go through the hotel. -->
                    <?php if (empty($r['needs_review']) && ($r['status'] === 'pending' || ($r['total_amount'] - $totalPaid > 0))): ?>
                    <div class="gp-drawer-section">
                        <div class="gp-drawer-card" style="border: 1.5px solid var(--gp-gold); background: linear-gradient(135deg, rgba(200, 169, 81, 0.08), rgba(200, 169, 81, 0.02));">
                            <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:8px;">
                                <div style="font-size:11px; font-weight:800; text-transform:uppercase; color:var(--gp-gold); letter-spacing:0.8px;">
                                    <?= $r['status'] === 'pending' ? '⚠ Awaiting Payment' : 'Balance Remaining' ?>
                                </div>
                                <span class="gp-pay-pill <?= $payClass ?>"><?= $payLabel ?></span>
                            </div>
                            <p style="font-size:12px; color:var(--text-muted); margin:0 0 12px; line-height:1.4;">
                                <?= $r['status'] === 'pending' 
                                    ? 'Your booking is currently pending. Continue through secure PayMongo checkout. Confirmation appears after PayMongo confirms your payment.' 
                                    : 'Contact the hotel to arrange your remaining balance.' ?>
                            </p>
                            <?php if ($r['status'] === 'pending' && $totalPaid <= 0 && !empty($r['paymongo_session_id'])): ?>
                            <a class="gp-btn gp-btn-gold" href="pay.php?id=<?= $rid ?>">Pay Now</a>
                            <?php else: ?>
                            <a class="gp-btn gp-btn-outline" href="../index.php#contact">Contact Hotel</a>
                            <?php endif; ?>
                        </div>
                    </div>
                    <?php endif; ?>

                    <!-- 5. Documents & Quick Concierge Actions -->
                    <div class="gp-drawer-section">
                        <div class="gp-drawer-sec-title">Documents</div>
                        <div class="gp-drawer-actions-grid" style="grid-template-columns: repeat(auto-fit, minmax(180px, 1fr));">
                            <button type="button" class="gp-drawer-action-btn gold" onclick="downloadReceiptPNG(<?= $rid ?>)">
                                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="3" width="18" height="18" rx="2" ry="2"/><circle cx="8.5" cy="8.5" r="1.5"/><polyline points="21 15 16 10 5 21"/></svg>
                                <span>Download PNG Receipt</span>
                            </button>
                            <button type="button" class="gp-drawer-action-btn" onclick="downloadInvoicePDF(<?= $rid ?>)">
                                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/></svg>
                                <span>Print / Save PDF</span>
                            </button>

                        </div>
                    </div>

                    <!-- 6. Active Service Requests & Live Progress Stepper -->
                    <?php
                    $guestReqStmt = $pdo->prepare("
                        SELECT gr.*, staff.name as staff_name 
                        FROM reserva_guest_requests gr 
                        LEFT JOIN reserva_users staff ON gr.assigned_to = staff.id 
                        WHERE gr.reservation_id = ? AND gr.status != 'dismissed' 
                        ORDER BY gr.created_at DESC
                    ");
                    $guestReqStmt->execute([$rid]);
                    $stayRequests = $guestReqStmt->fetchAll();
                    foreach ($stayRequests as $request) {
                        $request['guest_room_number'] = $r['room_number'];
                        $guestRequestList[$request['id']] = $request;
                    }
                    if (!empty($stayRequests)):
                    ?>
                    <div class="gp-drawer-section">
                        <div class="gp-drawer-sec-title">Service Requests & Live Status</div>
                        <div style="display:flex; flex-direction:column; gap:10px;">
                            <?php foreach ($stayRequests as $sr): 
                                $srStatus = strtolower($sr['status'] ?? 'submitted');
                                $srTitle = htmlspecialchars($sr['request_type'] ?? ($sr['title'] ?? 'Service Request'));
                                $staffAssigned = $sr['staff_name'] ?? 'Staff On Duty';
                            ?>
                            <div class="gp-drawer-card" style="padding:12px; position:relative;">
                                <div style="display:flex; justify-content:space-between; align-items:flex-start; margin-bottom:4px;">
                                    <div style="font-weight:700; font-size:13px; color:var(--text-primary);"><?= $srTitle ?></div>
                                    <span class="gp-badge" style="font-size:9px; padding:2px 6px; text-transform:uppercase; background:var(--primary); color:#fff;"><?= ucfirst($sr['priority'] ?? 'normal') ?></span>
                                </div>
                                
                                <div style="font-size:11px; color:var(--text-muted); margin-bottom:8px;">
                                    Assigned: <strong><?= htmlspecialchars($staffAssigned) ?></strong>
                                    <?php if (!empty($sr['estimated_arrival'])): ?>
                                    · Est. Arrival: <strong><?= htmlspecialchars($sr['estimated_arrival']) ?></strong>
                                    <?php endif; ?>
                                </div>

                                <!-- Progress Stepper -->
                                <div style="display:flex; align-items:center; gap:4px; font-size:10px; font-weight:700;">
                                    <div style="color:<?= in_array($srStatus, ['submitted','assigned','in_progress','completed']) ? 'var(--gp-green)' : 'var(--text-muted)' ?>;">Submitted</div>
                                    <div style="width:12px; height:2px; background:<?= in_array($srStatus, ['assigned','in_progress','completed']) ? 'var(--gp-green)' : 'var(--pms-border)' ?>;"></div>
                                    <div style="color:<?= in_array($srStatus, ['assigned','in_progress','completed']) ? 'var(--gp-green)' : 'var(--text-muted)' ?>;">Assigned</div>
                                    <div style="width:12px; height:2px; background:<?= in_array($srStatus, ['in_progress','completed']) ? 'var(--gp-green)' : 'var(--pms-border)' ?>;"></div>
                                    <div style="color:<?= in_array($srStatus, ['in_progress','completed']) ? 'var(--gp-green)' : 'var(--text-muted)' ?>;">On Way</div>
                                    <div style="width:12px; height:2px; background:<?= $srStatus === 'completed' ? 'var(--gp-green)' : 'var(--pms-border)' ?>;"></div>
                                    <div style="color:<?= $srStatus === 'completed' ? 'var(--gp-green)' : 'var(--text-muted)' ?>;">Completed</div>
                                </div>

                                <!-- Post Completion Rating -->
                                <?php if ($srStatus === 'completed'): ?>
                                <div style="border-top:1px dashed var(--pms-border); padding-top:6px; margin-top:6px;">
                                    <?php if ($sr['rating']): ?>
                                    <div style="color:var(--gp-gold); font-size:13px; font-weight:700;">
                                        <?= str_repeat('★', $sr['rating']) ?><?= str_repeat('☆', 5 - $sr['rating']) ?>
                                        <span style="color:var(--text-muted); font-size:11px; font-weight:400; margin-left:4px;">Your Rating</span>
                                    </div>
                                    <?php else: ?>
                                    <form method="POST" style="margin:0;">
                                        <input type="hidden" name="rate_service_request" value="1">
                                        <input type="hidden" name="request_id" value="<?= $sr['id'] ?>">
                                        <div style="font-size:10px; font-weight:700; color:var(--text-muted); margin-bottom:3px;">Rate Service Quality:</div>
                                        <div style="display:flex; align-items:center; gap:6px;">
                                            <select name="rating" style="padding:3px 6px; border-radius:6px; border:1px solid var(--pms-border); font-size:11px; font-weight:700;">
                                                <option value="5">★★★★★ (5/5 Excellent)</option>
                                                <option value="4">★★★★☆ (4/5 Very Good)</option>
                                                <option value="3">★★★☆☆ (3/5 Good)</option>
                                                <option value="2">★★☆☆☆ (2/5 Fair)</option>
                                                <option value="1">★☆☆☆☆ (1/5 Poor)</option>
                                            </select>
                                            <button type="submit" class="gp-btn gp-btn-gold" style="padding:3px 8px; font-size:10px;">Rate</button>
                                        </div>
                                    </form>
                                    <?php endif; ?>
                                </div>
                                <?php endif; ?>

                            </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                    <?php endif; ?>

                    <!-- 6. Rate & Review Section (for completed/past stays) -->
                    <?php if ($groupKey === 'past'): ?>
                    <div class="gp-drawer-section">
                        <div class="gp-drawer-sec-title">Guest Review</div>
                        <?php if ($existingReview): ?>
                        <div class="gp-drawer-card">
                            <div style="color:var(--gp-gold); font-size:20px; margin-bottom:8px;">
                                <?php for($i=1;$i<=5;$i++) echo $i <= $existingReview['rating'] ? '★' : '☆'; ?>
                                <span style="color:var(--text-primary); font-size:14px; font-weight:700; margin-left:6px;"><?= $existingReview['rating'] ?>/5</span>
                            </div>
                            <p style="color:var(--text-muted); font-size:13px; margin:0; line-height:1.5;"><?= htmlspecialchars($existingReview['comment'] ?: 'No written comment.') ?></p>
                        </div>
                        <?php else: ?>
                        <div id="reviewContainer_<?= $rid ?>" class="gp-drawer-card">
                            <form id="reviewForm_<?= $rid ?>" method="POST">
                                <input type="hidden" name="reservation_id" value="<?= $rid ?>">
                                <input type="hidden" name="submit_review" value="1">
                                <input type="hidden" name="tags" id="reviewTags_<?= $rid ?>" value="">
                                <div style="text-align:center;">
                                    <div class="gp-review-stars" id="starGroup_<?= $rid ?>">
                                        <?php for($i=5; $i>=1; $i--): ?>
                                        <input type="radio" name="rating" id="star<?= $rid ?>_<?= $i ?>" value="<?= $i ?>" required>
                                        <label class="gp-review-star" for="star<?= $rid ?>_<?= $i ?>" data-val="<?= $i ?>" data-rid="<?= $rid ?>"
                                            onmouseover="updateStarLabel(<?= $rid ?>, <?= $i ?>)"
                                            onmouseout="resetStarLabel(<?= $rid ?>)"
                                            onclick="setStarLabel(<?= $rid ?>, <?= $i ?>)">
                                            <svg viewBox="0 0 24 24"><path d="M12 2l3.09 6.26L22 9.27l-5 4.87 1.18 6.88L12 17.77l-6.18 3.25L7 14.14 2 9.27l6.91-1.01L12 2z"/></svg>
                                        </label>
                                        <?php endfor; ?>
                                    </div>
                                    <div class="gp-review-label" id="starLabel_<?= $rid ?>">Tap stars to rate</div>
                                </div>
                                <div class="gp-review-tags">
                                    <?php foreach (['Clean Room','Friendly Staff','Fast Check-in','Comfortable Bed','Great Location','Value for Money','Excellent Service'] as $tag): ?>
                                    <div class="gp-review-tag" onclick="toggleTag(this, <?= $rid ?>)"><?= $tag ?></div>
                                    <?php endforeach; ?>
                                </div>
                                <div style="position:relative; margin-top:12px;">
                                    <textarea id="reviewComment_<?= $rid ?>" name="comment" class="gp-review-textarea" placeholder="Tell future guests about your experience..." maxlength="500"></textarea>
                                </div>
                                <button type="submit" name="submit_review" class="gp-btn gp-btn-gold" style="width:100%; margin-top:14px; justify-content:center;">Submit Review</button>
                            </form>
                        </div>
                        <?php endif; ?>
                    </div>
                    <?php endif; ?>

                </div>
            </div>
        </div>
        <?php endforeach; ?>
        </div>
    </div>
    <?php endforeach; ?>
    </div>
    <?php endif; ?>

    <section class="guest-services" id="guest-services" aria-labelledby="guest-services-title" tabindex="-1">
        <h2 class="guest-hub-heading" id="guest-services-title">Guest Requests</h2>
        <?php if(!empty($_SESSION['amenity_notice'])): ?><p role="status"><?= htmlspecialchars($_SESSION['amenity_notice']) ?></p><?php unset($_SESSION['amenity_notice']);endif; ?>
        <?php amenityGuestHistory($pdo,(int)$_SESSION['user_id'],$_SESSION['amenity_csrf']); ?>
        <p>Housekeeping, room service, or a helping hand from the front desk.</p>
        <?php if ($groups['current']): ?>
        <div class="guest-service-controls">
            <label for="guest-service-stay">Reservation
                <select id="guest-service-stay">
                    <?php foreach ($groups['current'] as $serviceStay): ?>
                        <option value="<?= (int)$serviceStay['id'] ?>" <?= ($featuredStay['id'] ?? $latestResId) == $serviceStay['id'] ? 'selected' : '' ?>><?= htmlspecialchars(RES_PREFIX . str_pad($serviceStay['id'], 6, '0', STR_PAD_LEFT)) ?> &middot; Room <?= htmlspecialchars($serviceStay['room_number']) ?> &middot; <?= date('M j, Y', strtotime($serviceStay['check_in'])) ?> &middot; <?= htmlspecialchars(ucfirst(str_replace('_', ' ', $serviceStay['status']))) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <button type="button" class="guest-button" onclick="openGuidedModal(Number(document.getElementById('guest-service-stay').value))">Request Guest Service</button>
        </div>
        <?php else: ?>
            <p class="text-muted">Service requests are available while you are checked in. For upcoming stays, contact the hotel.</p>
            <a class="guest-text-link" href="../#contact">Contact the hotel &rarr;</a>
        <?php endif; ?>
        <?php if ($serviceSuccess): ?><p role="status">Request received &middot; Submitted. Track its progress below.</p><?php endif; ?>
        <div class="guest-request-list">
            <?php if (empty($guestRequestList)): ?>
                <p class="text-muted">No service requests yet.</p>
            <?php else:
                krsort($guestRequestList);
                foreach ($guestRequestList as $request): ?>
                <article class="guest-request-row">
                    <div><strong><?= htmlspecialchars($request['request_type'] ?? $request['title']) ?></strong><p>Request #<?= (int)$request['id'] ?> &middot; Room <?= htmlspecialchars($request['guest_room_number']) ?> &middot; <?= date('M j, g:i A', strtotime($request['created_at'])) ?></p></div>
                    <div class="guest-request-state"><strong><?= htmlspecialchars(ucfirst(str_replace('_', ' ', $request['status']))) ?></strong>
                        <?php if ($request['status'] !== 'completed'): ?><p>Estimated response: <?= (int)($request['target_response_mins'] ?? 15) ?> minutes<?= !empty($request['estimated_arrival']) ? ' · ' . htmlspecialchars($request['estimated_arrival']) : '' ?></p><?php endif; ?>
                        <button type="button" class="gp-btn gp-btn-outline gp-btn-sm" onclick="openDrawer(<?= (int)$request['reservation_id'] ?>)">View Request</button>
                    </div>
                </article>
            <?php endforeach; endif; ?>
        </div>
    </section>

    <!-- 7. DEDICATED PAYMENTS & INVOICES DASHBOARD SECTION -->
    <div class="gp-section" id="sec-payments" style="margin-top:40px;">
        <div class="gp-section-header" style="border-bottom-color:var(--gp-gold);">
            <div class="gp-section-dot" style="background:var(--gp-gold)"></div>
            <h3 class="gp-section-title">Payments & Invoices</h3>
            <span class="gp-section-count" style="background:var(--gp-gold)"><?= count($allPayments) ?></span>
        </div>

        <div class="gp-payments-card">
            <div class="gp-payments-controls">
                <input type="text" class="gp-search" id="paySearch" placeholder="Search booking ID, transaction ID..." autocomplete="off">
                <div class="gp-filter-tabs" id="payFilterTabs">
                    <button class="gp-filter-tab active" data-payfilter="all">All Payments</button>
                    <button class="gp-filter-tab" data-payfilter="paid">Paid</button>
                    <button class="gp-filter-tab" data-payfilter="pending">Pending</button>
                    <button class="gp-filter-tab" data-payfilter="refunded">Refunded</button>
                    <button class="gp-filter-tab" data-payfilter="failed">Failed</button>
                </div>
                <div class="pay-date-container" style="display:flex; align-items:center; gap:8px; flex-wrap:wrap;">
                    <label style="font-size:12px; font-weight:600; color:var(--text-muted);">From:</label>
                    <input type="date" id="payDateStart" class="gp-sort" onchange="filterPayments()">
                    <label style="font-size:12px; font-weight:600; color:var(--text-muted);">To:</label>
                    <input type="date" id="payDateEnd" class="gp-sort" onchange="filterPayments()">
                </div>
            </div>

            <?php if (empty($allPayments)): ?>
            <div style="text-align:center; padding:40px 20px; color:var(--text-muted);">
                <div class="gp-empty-icon" style="width:64px; height:64px; margin:0 auto 16px;">
                    <svg width="32" height="32" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5"><rect x="1" y="4" width="22" height="16" rx="2"/><line x1="1" y1="10" x2="23" y2="10"/></svg>
                </div>
                <h4 style="font-size:17px; font-weight:700; color:var(--text-primary); margin:0 0 6px;">No Transaction History Yet</h4>
                <p style="margin:0 0 16px; font-size:13px;">Once you book a room, your payment receipts, transaction details, and invoices will appear here.</p>
                <a href="../#rooms" class="gp-btn gp-btn-gold">Book a Stay Now</a>
            </div>
            <?php else: ?>
            <div class="gp-pay-table-wrap">
                <table class="gp-pay-table" id="paymentsTable">
                    <thead>
                        <tr>
                            <th>Transaction ID / Ref</th>
                            <th>Room & Dates</th>
                            <th>Payment Date</th>
                            <th>Method</th>
                            <th>Amount</th>
                            <th>Status</th>
                            <th style="text-align:right;">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($allPayments as $p): 
                            $bookingRef = RES_PREFIX . str_pad($p['reservation_id'], 6, '0', STR_PAD_LEFT);
                            $txId = $p['transaction_id'] ?: 'TX-' . str_pad($p['payment_id'], 6, '0', STR_PAD_LEFT);
                            $status = strtolower($p['payment_status']);
                            if ($p['refund_id'] && in_array($p['refund_status'], ['approved', 'processed'])) {
                                $status = 'refunded';
                            }
                            $statusBadgeClass = match($status) {
                                'paid' => 'gp-s-confirmed',
                                'pending' => 'gp-s-pending',
                                'refunded' => 'gp-s-completed',
                                'failed' => 'gp-s-cancelled',
                                default => 'gp-s-completed'
                            };
                        ?>
                        <tr class="pay-row" 
                            data-tx="<?= strtolower($txId . ' ' . $bookingRef . ' ' . $p['room_type']) ?>"
                            data-status="<?= $status ?>"
                            data-date="<?= date('Y-m-d', strtotime($p['payment_date'])) ?>">
                            <td style="font-family:monospace; font-weight:700; color:var(--text-primary);">
                                <?= htmlspecialchars($txId) ?>
                                <div style="font-size:11px; color:var(--text-muted); margin-top:2px;">Ref: <?= $bookingRef ?></div>
                            </td>
                            <td>
                                <div style="font-weight:600; color:var(--text-primary);"><?= htmlspecialchars($p['room_type']) ?> (Room <?= $p['room_number'] ?>)</div>
                                <div style="font-size:12px; color:var(--text-muted);"><?= htmlspecialchars(stayDate($p).' → '.stayDate($p,true).' · '.stayLabel($p)) ?></div>
                            </td>
                            <td style="color:var(--text-muted); font-size:13px;">
                                <?= date('M d, Y', strtotime($p['payment_date'])) ?><br>
                                <span style="font-size:11px;"><?= date('g:i A', strtotime($p['payment_date'])) ?></span>
                            </td>
                            <td>
                                <span style="font-weight:600; font-size:13px;"><?= htmlspecialchars(ucfirst($p['payment_method'])) ?></span>
                            </td>
                            <td style="font-weight:800; color:var(--primary); font-size:15px;">
                                <?= CURRENCY_SYM ?><?= number_format($p['paid_amount'], 2) ?>
                            </td>
                            <td>
                                <span class="gp-status <?= $statusBadgeClass ?>"><?= ucfirst($status) ?></span>
                                <?php if ($p['refund_id']): ?>
                                    <div style="font-size:11px; color:var(--gp-red); font-weight:600; margin-top:4px;">Refund: <?= ucfirst($p['refund_status']) ?></div>
                                <?php endif; ?>
                            </td>
                            <td style="text-align:right;">
                                <div style="display:inline-flex; gap:6px;">
                                    <button type="button" onclick="downloadInvoicePDF(<?= $p['reservation_id'] ?>)" class="gp-btn gp-btn-outline gp-btn-sm">
                                        Print / Save PDF
                                    </button>
                                </div>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <div id="noPayResults" style="display:none; text-align:center; padding:30px; color:var(--text-muted);">
                No payment transactions match your search filter.
            </div>
            <?php endif; ?>
        </div>
    </div>



</div>

<!-- Service Request Modal -->
<div id="requestModal" class="gp-drawer-overlay">
    <div style="position:absolute; top:50%; left:50%; transform:translate(-50%,-50%); background:var(--card-bg); border-radius:var(--gp-radius-lg); width:90%; max-width:480px; box-shadow:var(--gp-shadow-lg);">
        <div style="padding:20px 24px; border-bottom:1px solid var(--border); display:flex; justify-content:space-between; align-items:center;">
            <div id="requestTitle" style="font-size:18px; font-weight:700; color:var(--text-primary); font-family:var(--font-heading);">Front Desk Request</div>
            <button class="gp-drawer-close" onclick="closeRequestModal()" style="width:34px; height:34px;">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
            </button>
        </div>
        <div style="padding:24px;">
            <p style="color:var(--text-muted); margin-bottom:16px; font-size:13px;">Send an instant service or inquiry request to our front desk team.</p>
            <form method="POST">
                <input type="hidden" name="reservation_id" id="reqResId">
                <input type="hidden" name="request_type" id="reqType" value="general_inquiry">
                <div style="margin-bottom:16px">
                    <label style="font-size:12px; font-weight:700; color:var(--text-muted); display:block; margin-bottom:6px;">Notes & Requirements</label>
                    <textarea name="notes" id="reqNotes" rows="3" placeholder="Please describe how we can assist you..." style="width:100%; font-size:13px; padding:10px 12px; border:1.5px solid var(--border); border-radius:var(--gp-radius-sm); background:var(--surface-muted); color:var(--text-primary); font-family:var(--font-body); resize:vertical;" required></textarea>
                </div>
                <button type="submit" name="service_request" class="gp-btn gp-btn-primary" style="width:100%">Submit Request</button>
            </form>
        </div>
    </div>
</div>

<!-- Cancel Modal -->
<div id="cancelModal" class="gp-drawer-overlay">
    <div style="position:absolute; top:50%; left:50%; transform:translate(-50%,-50%); background:var(--card-bg); border-radius:var(--gp-radius-lg); width:90%; max-width:440px; box-shadow:var(--gp-shadow-lg); padding:24px;">
        <h3 style="margin:0 0 10px; font-family:var(--font-heading); font-size:20px; color:var(--text-primary);">Cancel Reservation</h3>
        <p style="color:var(--text-muted); margin-bottom:16px; font-size:13px; line-height:1.5;">Are you sure? This action will process your cancellation according to policy.</p>
        <form method="POST" id="cancelForm">
            <input type="hidden" name="cancel_id" id="cancelId">
            <div style="margin-bottom:16px">
                <label style="font-size:12px; font-weight:700; color:var(--text-muted); display:block; margin-bottom:6px;">Reason (Optional)</label>
                <textarea name="cancel_reason" rows="3" placeholder="Tell us why..." style="width:100%; font-size:13px; padding:10px 12px; border:1.5px solid var(--border); border-radius:var(--gp-radius-sm); background:var(--surface-muted); color:var(--text-primary); font-family:var(--font-body); resize:vertical;"></textarea>
            </div>
            <div style="display:flex; gap:10px; justify-content:flex-end;">
                <button type="button" class="gp-btn gp-btn-outline" onclick="closeCancelModal()">Keep Booking</button>
                <button type="submit" class="gp-btn gp-btn-danger">Confirm Cancel</button>
            </div>
        </form>
    </div>
</div>

<footer><p>&copy; <?= date('Y') ?> <strong><?= htmlspecialchars(HOTEL_NAME) ?></strong></p></footer>
<script src="../assets/js/main.js"></script>

<script>
// Scroll Helper
function scrollToSection(id) {
    const el = document.getElementById(id);
    if (el) {
        el.scrollIntoView({ behavior: 'smooth', block: 'start' });
    }
}

// Clickable Stat Card Filtering
function filterByStatCard(filter, targetSectionId) {
    document.querySelectorAll('#gpFilterTabs .gp-filter-tab').forEach(t => {
        t.classList.toggle('active', t.dataset.filter === filter);
    });
    applyFilters(filter);
    scrollToSection(targetSectionId);
}

// Drawers & Modals
function openDrawer(id) {
    const d = document.getElementById('drawer_' + id);
    if (d) d.classList.add('active');
    document.body.style.overflow = 'hidden';
}
function closeDrawer(id) {
    const d = document.getElementById('drawer_' + id);
    if (d) d.classList.remove('active');
    document.body.style.overflow = '';
}
function downloadReceiptPNG(resId) {
    const link = document.createElement('a');
    link.href = 'invoice?id=' + encodeURIComponent(resId) + '&download_png=1';
    link.download = 'RESERVA_Receipt_' + resId + '.png';
    link.target = '_blank';
    link.rel = 'noopener';
    document.body.appendChild(link);
    link.click();
    document.body.removeChild(link);
}
function openRequestModal(resId, type) {
    document.getElementById('reqResId').value = resId;
    document.getElementById('reqType').value = type;
    document.getElementById('requestTitle').textContent = type === 'frontdesk' ? 'Contact Reception' : 'Service Request';
    document.getElementById('requestModal').classList.add('active');
    document.body.style.overflow = 'hidden';
}
function closeRequestModal() {
    document.getElementById('requestModal').classList.remove('active');
    document.body.style.overflow = '';
}
function openCancelModal(id) {
    document.getElementById('cancelId').value = id;
    document.getElementById('cancelModal').classList.add('active');
    document.body.style.overflow = 'hidden';
}
function closeCancelModal() {
    document.getElementById('cancelModal').classList.remove('active');
    document.body.style.overflow = '';
}

// Global click on blank overlay backdrop to close
document.addEventListener('click', function(e) {
    if (e.target.classList && e.target.classList.contains('gp-drawer-overlay')) {
        e.target.classList.remove('active');
        document.body.style.overflow = '';
    }
    if (e.target.id === 'guidedRequestModal') {
        closeGuidedModal();
    }
});

// Close all drawers & modals on Escape key
document.addEventListener('keydown', function(e) {
    if (e.key === 'Escape') {
        const serviceModal = document.getElementById('guidedRequestModal');
        if (serviceModal?.style.display === 'flex') {
            closeGuidedModal();
            e.stopImmediatePropagation();
            return;
        }
        document.querySelectorAll('.gp-drawer-overlay.active').forEach(d => d.classList.remove('active'));
        const gm = document.getElementById('guidedRequestModal');
        if (gm) gm.style.display = 'none';
        document.body.style.overflow = '';
    }
});

// Booking Search & Filters
function applyFilters(filterVal) {
    const searchVal = document.getElementById('gpSearch')?.value.toLowerCase().trim() || '';
    const activeFilter = filterVal || document.querySelector('#gpFilterTabs .gp-filter-tab.active')?.dataset.filter || 'all';
    
    let visibleCount = 0;
    const cards = document.querySelectorAll('.gp-card');
    cards.forEach(card => {
        const group = card.dataset.group;
        const ref = card.dataset.ref || '';
        const room = card.dataset.room || '';
        const matchesSearch = !searchVal || ref.includes(searchVal) || room.includes(searchVal);
        const matchesFilter = (activeFilter === 'all') || (group === activeFilter);
        
        if (matchesSearch && matchesFilter) {
            card.style.display = 'flex';
            visibleCount++;
        } else {
            card.style.display = 'none';
        }
    });

    document.querySelectorAll('.gp-section[data-section]').forEach(sec => {
        const visibleInSec = sec.querySelectorAll('.gp-card[style*="display: flex"]').length;
        sec.style.display = visibleInSec > 0 ? 'block' : 'none';
    });

    const noRes = document.getElementById('gpNoResults');
    if (noRes) noRes.style.display = visibleCount === 0 ? 'block' : 'none';
}

document.addEventListener('DOMContentLoaded', function() {
    document.querySelectorAll('#gpFilterTabs .gp-filter-tab').forEach(tab => {
        tab.addEventListener('click', function() {
            document.querySelectorAll('#gpFilterTabs .gp-filter-tab').forEach(t => t.classList.remove('active'));
            this.classList.add('active');
            applyFilters(this.dataset.filter);
        });
    });

    document.getElementById('gpSearch')?.addEventListener('input', function() {
        applyFilters();
    });

    document.querySelectorAll('#payFilterTabs .gp-filter-tab').forEach(tab => {
        tab.addEventListener('click', function() {
            document.querySelectorAll('#payFilterTabs .gp-filter-tab').forEach(t => t.classList.remove('active'));
            this.classList.add('active');
            filterPayments();
        });
    });

    document.getElementById('paySearch')?.addEventListener('input', filterPayments);
});

function filterPayments() {
    const q = document.getElementById('paySearch')?.value.toLowerCase().trim() || '';
    const statusFilter = document.querySelector('#payFilterTabs .gp-filter-tab.active')?.dataset.payfilter || 'all';
    const startDate = document.getElementById('payDateStart')?.value || '';
    const endDate = document.getElementById('payDateEnd')?.value || '';

    let count = 0;
    document.querySelectorAll('.pay-row').forEach(row => {
        const tx = row.dataset.tx || '';
        const status = row.dataset.status || '';
        const date = row.dataset.date || '';

        const matchQ = !q || tx.includes(q);
        const matchStatus = (statusFilter === 'all') || (status === statusFilter);
        const matchStart = !startDate || date >= startDate;
        const matchEnd = !endDate || date <= endDate;

        if (matchQ && matchStatus && matchStart && matchEnd) {
            row.style.display = '';
            count++;
        } else {
            row.style.display = 'none';
        }
    });

    const noRes = document.getElementById('noPayResults');
    if (noRes) noRes.style.display = count === 0 ? 'block' : 'none';
}

function showToast(options) {
    const container = document.getElementById('gpToasts');
    if (!container) return;
    const duration = options.duration || 6000;
    const type = options.type || 'success';
    const toast = document.createElement('div');
    toast.className = `gp-toast gp-toast-${type}`;
    toast.innerHTML = `
        <div class="gp-toast-top">
            <div class="gp-toast-top-left">
                <span class="gp-toast-type-title">${options.title || 'Notification'}</span>
            </div>
            <button class="gp-toast-close" onclick="dismissToast(this.closest('.gp-toast'))">✕</button>
        </div>
        <div class="gp-toast-content">
            <div class="gp-toast-title">${options.headline || ''}</div>
            <div class="gp-toast-desc">${options.desc || ''}</div>
        </div>
        <div class="gp-toast-progress-bg">
            <div class="gp-toast-progress" style="animation-duration: ${duration}ms;"></div>
        </div>
    `;
    container.appendChild(toast);
    setTimeout(() => {
        toast.classList.add('dismissing');
        setTimeout(() => toast.remove(), 400);
    }, duration);
}

function dismissToast(el) {
    if (!el) return;
    el.classList.add('dismissing');
    setTimeout(() => el.remove(), 400);
}

// Review Star & Tag Helpers
const starLabels = { 1: '1/5 Poor', 2: '2/5 Fair', 3: '3/5 Good', 4: '4/5 Very Good', 5: '5/5 Excellent' };
function updateStarLabel(rid, val) {
    const lbl = document.getElementById('starLabel_' + rid);
    if (lbl) lbl.textContent = starLabels[val] || 'Tap stars to rate';
}
function resetStarLabel(rid) {
    const checked = document.querySelector(`#starGroup_${rid} input:checked`);
    const lbl = document.getElementById('starLabel_' + rid);
    if (lbl) {
        lbl.textContent = checked ? starLabels[checked.value] : 'Tap stars to rate';
    }
}
function setStarLabel(rid, val) {
    const lbl = document.getElementById('starLabel_' + rid);
    if (lbl) lbl.textContent = starLabels[val];
}

// Open an authorized invoice. Printing starts only from its explicit Print button.
function downloadInvoicePDF(rid) {
    if (!rid) return;
    window.open('invoice?id=' + encodeURIComponent(rid), '_blank', 'noopener');
}
// Guided Service Request Catalog Data Map
<?php
$catalogRows = guestServiceCatalog($pdo);
$guidedCatalogMap = [
    'housekeeping' => [],
    'maintenance' => [],
    'concierge' => [],
    'room_service' => [],
    'frontdesk' => [],
    'other' => [],
    'paid_extras' => []
];
foreach ($catalogRows as $cRow) {
    $catKey = $cRow['category'];
    if (!isset($guidedCatalogMap[$catKey])) {
        $guidedCatalogMap[$catKey] = [];
    }
    $guidedCatalogMap[$catKey][] = [
        'id' => (int)$cRow['id'],
        'title' => $cRow['request_type'],
        'dept' => $cRow['department'],
        'prio' => $cRow['default_priority'],
        'sla' => max(1, (int)($cRow['estimated_response_mins'] ?? 15)),
        'desc' => $cRow['description'] ?? ''
    ];
}
if (amenityReady($pdo)) foreach (amenityCatalog($pdo) as $extra) {
    $prices=[];
    foreach ($groups['current'] as $extraStay) {
        $extraQuote=amenityQuote($extra,$extraStay,1);
        $prices[$extraStay['id']]=['subtotal_cents'=>(int)round($extraQuote['subtotal']*100),'tax_rate'=>$extraQuote['tax_rate']/100,'periods'=>$extraQuote['periods']];
    }
    $guidedCatalogMap['paid_extras'][]=['id'=>'addon-'.$extra['id'],'addon_id'=>(int)$extra['id'],'title'=>$extra['name'],'dept'=>'frontdesk','prio'=>'normal','sla'=>15,'desc'=>$extra['description']??'','unit_price'=>(float)$extra['price'],'price_unit'=>$extra['price_unit']??'per item','prices'=>$prices];
}
?>
const guidedCatalog = <?= json_encode($guidedCatalogMap,JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?>;

const guestServiceStays = <?= json_encode(array_column($groups['current'], 'room_number', 'id'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
let guidedSelectedService = null;
let guidedReturnDrawer = null;
function openGuidedModal(resId, defaultCat = 'housekeeping') {
    if (!Object.prototype.hasOwnProperty.call(guestServiceStays, resId)) return;
    guidedReturnDrawer = document.querySelector('.gp-drawer-overlay.active');
    if (guidedReturnDrawer) guidedReturnDrawer.classList.remove('active');
    document.getElementById('guidedForm').reset();
    document.getElementById('guidedResId').value = resId;
    document.getElementById('guidedStayLabel').textContent = 'Reservation <?= RES_PREFIX ?>' + String(resId).padStart(6, '0') + ' · Room ' + guestServiceStays[resId];
    document.getElementById('guidedServiceSearch').value = '';
    selectGuidedCategory(defaultCat, document.querySelector(`.guided-cat-card[data-cat="${defaultCat}"]`));
    document.getElementById('guidedRequestModal').style.display = 'flex';
    document.body.style.overflow = 'hidden';
}
function closeGuidedModal() {
    document.getElementById('guidedRequestModal').style.display = 'none';
    if (guidedReturnDrawer) guidedReturnDrawer.classList.add('active');
    document.body.style.overflow = guidedReturnDrawer ? 'hidden' : '';
    guidedReturnDrawer = null;
}
function clearGuidedService() {
    guidedSelectedService = null;
    document.getElementById('guidedServiceId').value = '';
    document.getElementById('guidedAddonId').value = '';
    document.getElementById('guidedQuotedCents').value = '';
    document.getElementById('guidedPaidFields').hidden = true;
    document.getElementById('guidedSubType').value = '';
    document.getElementById('sumServiceTitle').textContent = 'Choose a service';
    document.getElementById('sumDeptBadge').textContent = '';
    document.getElementById('guidedServiceError').textContent = '';
    selectGuidedPriority('normal');
}
function selectGuidedCategory(cat, cardEl) {
    document.querySelectorAll('.guided-cat-card').forEach(c => c.classList.toggle('active', c === cardEl));
    document.getElementById('guidedCategory').value = cat;
    document.getElementById('selectedCatBadge').textContent = cardEl?.textContent.trim() || 'Services';
    document.getElementById('guidedServiceSearch').value = '';
    clearGuidedService();
    renderGuidedServiceChips(cat);
}
function filterGuidedServiceChips() {
    renderGuidedServiceChips(document.getElementById('guidedCategory').value, document.getElementById('guidedServiceSearch').value.toLowerCase());
}
function renderGuidedServiceChips(cat, query = '') {
    const container = document.getElementById('guidedSubTypeChips');
    container.replaceChildren();
    const filtered = (guidedCatalog[cat] || []).filter(s => !query || (s.title + ' ' + s.desc).toLowerCase().includes(query));
    if (!filtered.length) {
        const empty = document.createElement('p');
        empty.textContent = query ? 'No matching services. Try another search.' : 'No services available in this category.';
        container.append(empty);
    }
    filtered.forEach(item => {
        const chip = document.createElement('button');
        chip.type = 'button';
        chip.className = 'guided-chip';
        chip.classList.toggle('active', guidedSelectedService?.id === item.id);
        const name = document.createElement('strong'); name.textContent = item.title;
        const estimate = document.createElement('small'); estimate.textContent = item.addon_id ? ` ₱${item.unit_price.toFixed(2)} ${item.price_unit}` : ` ~${item.sla}m`;
        chip.append(name, estimate);
        chip.onclick = () => { selectGuidedServiceItem(item); renderGuidedServiceChips(cat, query); };
        container.append(chip);
    });
}
function selectGuidedServiceItem(item) {
    guidedSelectedService = item;
    document.getElementById('guidedServiceId').value = item.addon_id ? '' : item.id;
    document.getElementById('guidedAddonId').value = item.addon_id || '';
    document.getElementById('guidedPaidFields').hidden = !item.addon_id;
    updateGuidedPaidTotal();
    document.getElementById('guidedSubType').value = item.title;
    document.getElementById('sumServiceTitle').textContent = item.title;
    document.getElementById('sumDeptBadge').textContent = item.dept.replaceAll('_', ' ').toUpperCase();
    document.getElementById('guidedServiceError').textContent = '';
    selectGuidedPriority(['normal','urgent','emergency'].includes(item.prio) ? item.prio : 'normal');
}
function updateGuidedPaidTotal() {
    const item=guidedSelectedService;
    const field=document.getElementById('guidedQuotedCents');
    const summary=document.getElementById('guidedPaidSummary');
    if(!item?.addon_id){field.value='';summary.textContent='';return;}
    const q=item.prices[document.getElementById('guidedResId').value];
    const qty=Number(document.getElementById('guidedPaidQuantity').value);
    if(!q||!Number.isInteger(qty)||qty<1||qty>10){field.value='';summary.textContent='Choose a quantity from 1 to 10.';return;}
    const base=q.subtotal_cents*qty;const total=base+Math.round(base*q.tax_rate);
    field.value=total;
    summary.textContent=`₱${item.unit_price.toFixed(2)} × ${qty} × ${q.periods} charge period(s). Total ₱${(total/100).toFixed(2)} including applicable tax. Added to your bill only after staff accepts. Settle at the front desk.`;
}
function selectGuidedPriority(val) {
    document.getElementById('guidedPriority').value = val;
    ['normal','urgent','emergency'].forEach(p => {
        const card = document.getElementById('prioCard_' + p);
        card.classList.toggle('active', p === val);
        card.querySelector('input').checked = p === val;
    });
    const mins = val === 'urgent' ? 10 : val === 'emergency' ? 5 : guidedSelectedService?.sla;
    document.getElementById('sumSlaTitle').textContent = mins ? `Estimated ${mins} minutes response` : 'Select a service for an estimate';
}
document.addEventListener('DOMContentLoaded', () => {
    const draft = <?= json_encode($serviceDraft, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    if (!draft) return;
    const rid = Number(draft.reservation_id);
    if (!Object.prototype.hasOwnProperty.call(guestServiceStays, rid)) return;
    openGuidedModal(rid, draft.category || 'housekeeping');
    const service = Object.values(guidedCatalog).flat().find(item => draft.addon_id ? item.addon_id === Number(draft.addon_id) : item.id === Number(draft.service_id));
    if (service) { selectGuidedServiceItem(service); renderGuidedServiceChips(draft.category); }
    selectGuidedPriority(['normal','urgent','emergency'].includes(draft.priority) ? draft.priority : 'normal');
    document.querySelector('#guidedForm [name="notes"]').value = draft.notes || '';
    document.getElementById('guidedPaidQuantity').value = draft.amenity_quantity || 1; updateGuidedPaidTotal();
});

</script>

<!-- GUIDED GUEST SERVICE REQUEST MODAL -->
<div id="guidedRequestModal" style="display:none; position:fixed; inset:0; background:rgba(0,0,0,0.65); backdrop-filter:blur(8px); z-index:9999; align-items:center; justify-content:center; padding:12px;">
    <div class="guided-modal-card">
        <div class="guided-modal-heading"><button type="button" onclick="closeGuidedModal()" class="guided-close-btn" aria-label="Close service request">✕</button>
        
        <div style="margin-bottom:12px; text-align:left; padding-right:36px;">
            <div style="display:flex; align-items:center; justify-content:space-between; gap:12px;">
                <div style="display:flex; align-items:center; gap:6px;">
                    <div style="width:7px; height:7px; border-radius:50%; background:var(--gp-gold, #C5A059);"></div>
                    <span style="font-size:10px; font-weight:800; text-transform:uppercase; color:var(--gp-gold, #C5A059); letter-spacing:1px;">Guest Concierge</span>
                </div>
                <span style="font-size:11px; font-weight:800; color:var(--gp-gold, #C5A059); text-align:right;" id="selectedCatBadge">Housekeeping</span>
            </div>
            <h3 style="font-size:18px; font-weight:800; color:var(--text-primary, #1B0A3C); margin:2px 0 0; font-family:var(--font-heading);">Request Hotel Service</h3>
        </div>

        <p id="guidedStayLabel" class="guest-request-stay"></p></div>
        <form method="POST" id="guidedForm">
            <input type="hidden" name="request_token" value="<?= htmlspecialchars($serviceToken) ?>">
            <input type="hidden" name="service_id" id="guidedServiceId" value="">
            <input type="hidden" name="addon_id" id="guidedAddonId" value="">
            <input type="hidden" name="quoted_cents" id="guidedQuotedCents" value="">
            <div class="guided-form-body">
            <?php if ($serviceError): ?><p role="alert" class="guest-form-error"><?= htmlspecialchars($serviceError) ?></p><?php endif; ?>
            <input type="hidden" name="submit_guided_request" value="1">
            <input type="hidden" name="reservation_id" id="guidedResId" value="">
            <input type="hidden" name="category" id="guidedCategory" value="housekeeping">
            <input type="hidden" name="sub_type" id="guidedSubType" value="">
            <input type="hidden" name="priority" id="guidedPriority" value="normal">

            <!-- STEP 1: CATEGORY SELECTION -->
            <div style="margin-bottom:10px;">
                <div class="guided-cat-grid">
                    <?php 
                    $catMeta = [
                        'paid_extras' => ['name' => 'Paid Extras', 'icon' => '<span aria-hidden="true">+</span>'],
                        'housekeeping' => ['name' => 'Housekeeping', 'icon' => '<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 3l1.91 5.81a2 2 0 0 0 1.28 1.28L21 12l-5.81 1.91a2 2 0 0 0-1.28 1.28L12 21l-1.91-5.81a2 2 0 0 0-1.28-1.28L3 12l5.81-1.91a2 2 0 0 0 1.28-1.28L12 3z"/><path d="M5 3l1 3 3 1-3 1-1 3-1-3-3-1 3-1 1-3z"/></svg>'],
                        'maintenance' => ['name' => 'Maintenance', 'icon' => '<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><path d="M14.7 6.3a1 1 0 0 0 0 1.4l1.6 1.6a1 1 0 0 0 1.4 0l3.77-3.77a6 6 0 0 1-7.94 7.94l-6.91 6.91a2.12 2.12 0 0 1-3-3l6.91-6.91a6 6 0 0 1 7.94-7.94l-3.76 3.76z"/></svg>'],
                        'concierge' => ['name' => 'Concierge', 'icon' => '<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/></svg>'],
                        'room_service' => ['name' => 'Room Service', 'icon' => '<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><path d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9"/><path d="M13.73 21a2 2 0 0 1-3.46 0"/></svg>'],
                        'frontdesk' => ['name' => 'Front Desk', 'icon' => '<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><path d="M22 16.92v3a2 2 0 0 1-2.18 2 19.79 19.79 0 0 1-8.63-3.07 19.5 19.5 0 0 1-6-6 19.79 19.79 0 0 1-3.07-8.67A2 2 0 0 1 4.11 2h3a2 2 0 0 1 2 1.72 12.84 12.84 0 0 0 .7 2.81 2 2 0 0 1-.45 2.11L8.09 9.91a16 16 0 0 0 6 6l1.27-1.27a2 2 0 0 1 2.11-.45 12.84 12.84 0 0 0 2.81.7A2 2 0 0 1 22 16.92z"/></svg>'],
                        'other' => ['name' => 'Other', 'icon' => '<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><circle cx="12" cy="12" r="10"/><path d="M9.09 9a3 3 0 0 1 5.83 1c0 2-3 3-3 3"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>']
                    ];
                    foreach ($catMeta as $ckey => $cdata):
                    ?>
                    <button type="button" class="guided-cat-card <?= $ckey === 'housekeeping' ? 'active' : '' ?>" data-cat="<?= $ckey ?>" onclick="selectGuidedCategory('<?= $ckey ?>', this)">
                        <div class="guided-cat-icon"><?= $cdata['icon'] ?></div>
                        <div class="guided-cat-title"><?= $cdata['name'] ?></div>
                    </button>
                    <?php endforeach; ?>
                </div>
            </div>

            <!-- STEP 2: SEARCH & SPECIFIC REQUEST CHIPS -->
            <div style="margin-bottom:10px;">
                <div style="position:relative; margin-bottom:6px;">
                    <input type="text" id="guidedServiceSearch" aria-label="Search hotel services" class="guided-search-input" placeholder="Search service e.g. Towels, AC, Keycard..." oninput="filterGuidedServiceChips()">
                    <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="position:absolute; left:10px; top:50%; transform:translateY(-50%); color:var(--text-muted);"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
                </div>

                <div id="guidedSubTypeChips" style="display:flex; flex-wrap:wrap; gap:6px; padding:2px;">
                    <!-- Dynamically Populated -->
                </div>
            </div>

            <div id="guidedPaidFields" hidden data-amenity-quantity><label for="guidedPaidQuantity">Quantity</label><input type="number" id="guidedPaidQuantity" name="amenity_quantity" min="1" max="10" step="1" value="1" oninput="updateGuidedPaidTotal()"><p id="guidedPaidSummary" aria-live="polite"></p></div>
            <p>Extra blankets, amenities, and additional breakfasts with configured prices are under <strong>Paid Extras</strong>. Breakfast for 2 is already included per room.</p>
            <p id="guidedServiceError" class="guest-form-error" role="alert"></p>
            <!-- STEP 3: PRIORITY CONTROLS -->
            <div style="margin-bottom:10px;">
                <div class="step-section-title" style="margin-bottom:4px;">Priority Level</div>
                <div class="guided-priority-grid">
                    <label class="guided-priority-card active" id="prioCard_normal" onclick="selectGuidedPriority('normal')">
                        <input type="radio" name="priority_radio" value="normal" checked style="display:none;">
                        <span class="prio-title">Normal</span>
                        <span class="prio-sub">Standard</span>
                    </label>

                    <label class="guided-priority-card" id="prioCard_urgent" onclick="selectGuidedPriority('urgent')">
                        <input type="radio" name="priority_radio" value="urgent" style="display:none;">
                        <span class="prio-title">Urgent</span>
                        <span class="prio-sub">Estimated 10 min</span>
                    </label>

                    <label class="guided-priority-card emergency" id="prioCard_emergency" onclick="selectGuidedPriority('emergency')">
                        <input type="radio" name="priority_radio" value="emergency" style="display:none;">
                        <span class="prio-title">Emergency</span>
                        <span class="prio-sub">Estimated 5 min</span>
                    </label>
                </div>
            </div>

            <!-- LIVE REQUEST SUMMARY PANEL -->
            <div class="guided-summary-panel">
                <div style="display:flex; align-items:center; justify-content:space-between; margin-bottom:4px;">
                    <div id="sumServiceTitle" style="font-weight:800; font-size:12px; color:var(--text-primary);">Choose a service</div>
                    <span id="sumDeptBadge" style="font-size:9px; font-weight:800; text-transform:uppercase; background:rgba(27,10,60,0.1); color:var(--gp-purple, #1B0A3C); padding:2px 7px; border-radius:10px;">HOUSEKEEPING</span>
                </div>
                <div style="display:flex; align-items:center; justify-content:space-between; font-size:11px;">
                    <span style="color:var(--text-muted); font-size:10px; font-weight:600;">Response estimate:</span>
                    <span id="sumSlaTitle" style="font-weight:800; color:var(--gp-gold, #C5A059);">Select a service for an estimate</span>
                </div>
            </div>

            <!-- ADDITIONAL NOTES -->
            <div style="margin-bottom:12px;">
                <textarea name="notes" maxlength="2000" aria-label="Optional request notes" class="guided-textarea" placeholder="Add specific instructions (e.g. Please bring at 3 PM)..."></textarea>
            </div>

            <div id="guest-request-review" hidden aria-live="polite"></div></div>
            <div class="guest-stay-actions guided-form-actions">
                <button type="button" class="guest-button" id="guest-review-request">Review Request</button>
                <button type="button" class="guest-button guest-button-secondary" id="guest-edit-request" hidden>Edit Request</button>
                <button type="submit" class="guest-button" id="guest-submit-request" hidden>Submit Service Request</button>
            </div>
        </form>
    </div>
</div>

<style>
.guided-modal-card {
    background: var(--surface-card, #FFFFFF); color: var(--text-primary, #1B0A3C);
    border-radius: 20px; max-width: 480px; width: 100%; max-height: 88vh; overflow-y: auto; padding: 18px 20px;
    box-shadow: 0 20px 50px rgba(0,0,0,0.35); position: relative; border: 1px solid var(--pms-border, #E2E8F0);
    box-sizing: border-box; scrollbar-width: thin;
}

.guided-close-btn {
    position: absolute; right: 16px; top: 16px; background: rgba(0,0,0,0.05); border: none;
    width: 28px; height: 28px; border-radius: 50%; font-size: 14px; color: var(--text-muted);
    cursor: pointer; display: flex; align-items: center; justify-content: center; transition: all 0.2s;
}
.guided-close-btn:hover { background: rgba(0,0,0,0.12); color: var(--text-primary); }

.step-section-title { font-size: 10px; font-weight: 800; text-transform: uppercase; color: var(--text-muted); letter-spacing: 0.5px; }

.guided-cat-grid { display: grid; grid-template-columns: repeat(3, 1fr); gap: 6px; }

.guided-cat-card {
    background: var(--surface-card, #ffffff); border: 1.5px solid var(--pms-border, #E2E8F0); border-radius: 10px;
    padding: 7px 8px; display: flex; align-items: center; justify-content: center; gap: 6px; cursor: pointer;
    transition: all 0.2s ease; user-select: none;
}
.guided-cat-card:hover { border-color: var(--gp-gold, #C5A059); }
.guided-cat-card.active {
    border-color: var(--gp-gold, #C5A059); background: rgba(197, 160, 89, 0.12); color: var(--gp-gold, #C5A059);
    box-shadow: 0 2px 8px rgba(197, 160, 89, 0.2);
}

.guided-cat-icon { display: flex; align-items: center; justify-content: center; color: currentColor; }
.guided-cat-title { font-size: 11px; font-weight: 700; color: var(--text-primary); white-space: nowrap; }
.guided-cat-card.active .guided-cat-title { color: var(--gp-gold, #C5A059); }

.guided-search-input {
    width: 100%; padding: 7px 10px 7px 30px; border: 1.5px solid var(--pms-border, #E2E8F0);
    border-radius: 8px; font-size: 11px; font-family: inherit; background: var(--surface-card, #ffffff);
    color: var(--text-primary); box-sizing: border-box; transition: all 0.2s;
}
.guided-search-input:focus { outline: none; border-color: var(--gp-gold, #C5A059); box-shadow: 0 0 0 2px rgba(197, 160, 89, 0.15); }

.guided-chip {
    padding: 5px 10px; border-radius: 16px; border: 1.5px solid var(--pms-border, #E2E8F0); background: var(--surface-card, #ffffff);
    font-size: 11px; font-weight: 700; color: var(--text-primary); cursor: pointer; transition: all 0.2s;
}
.guided-chip.active, .guided-chip:hover {
    background: var(--primary, #1B0A3C); color: #ffffff; border-color: var(--primary, #1B0A3C);
}

.guided-priority-grid { display: grid; grid-template-columns: repeat(3, 1fr); gap: 6px; }

.guided-priority-card {
    padding: 7px 8px; border-radius: 8px; border: 1.5px solid var(--pms-border, #E2E8F0); background: var(--surface-card, #ffffff);
    cursor: pointer; transition: all 0.2s; display: flex; flex-direction: column; align-items: center; justify-content: center;
    user-select: none; text-align: center;
}
.guided-priority-card:hover { border-color: var(--primary, #1B0A3C); }
.guided-priority-card.active { border-color: var(--primary, #1B0A3C); background: rgba(27, 10, 60, 0.06); }
.guided-priority-card.emergency.active { border-color: #E11D48; background: rgba(225, 29, 72, 0.08); }

.prio-title { font-size: 11px; font-weight: 800; color: var(--text-primary); }
.prio-sub { font-size: 9px; color: var(--text-muted); margin-top: 1px; }

.guided-summary-panel {
    background: rgba(197, 160, 89, 0.08); border: 1px solid var(--gp-gold, #C5A059); border-radius: 10px;
    padding: 8px 12px; margin-bottom: 10px;
}

.guided-textarea {
    width: 100%; height: 46px; resize: none; padding: 6px 10px; border-radius: 8px;
    border: 1.5px solid var(--pms-border, #E2E8F0); background: var(--surface-card, #ffffff);
    color: var(--text-primary, #1B0A3C); font-family: inherit; font-size: 11px; box-sizing: border-box;
}
.guided-textarea:focus { outline: none; border-color: var(--gp-gold, #C5A059); }

/* Dark Mode Theme Support */
[data-theme="dark"] .guided-modal-card { background: #15092A; border-color: rgba(255,255,255,0.15); color: #F8FAFC; }
[data-theme="dark"] .guided-textarea, [data-theme="dark"] .guided-search-input { background: #0D0518; border-color: rgba(255,255,255,0.15); color: #F8FAFC; }
[data-theme="dark"] .guided-cat-card, [data-theme="dark"] .guided-chip, [data-theme="dark"] .guided-priority-card { background: #1D0E38; border-color: rgba(255,255,255,0.12); color: #CBD5E1; }

</style>

<?php include '../includes/mobile_nav.php'; ?>
</body>
</html>
