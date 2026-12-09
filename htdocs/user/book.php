<?php
require_once '../config/db.php';
require_once '../includes/auth.php';
require_once '../includes/booking_navigation.php';
if (!isLoggedIn()) {
    $destination = bookingRememberRoom($pdo, $_POST['room_id'] ?? $_GET['room_id'] ?? null)
        ? '../login.php' : '../index.php?booking_error=room_unavailable#rooms';
    header('Location: ' . $destination);
    exit;
}
requireLogin();
require_once '../includes/discount_verification.php';
require_once '../includes/stays.php';
require_once '../includes/stay_controls.php';
require_once '../includes/policies.php';

$room_id = bookingNavigationRoomId($_POST['room_id'] ?? $_GET['room_id'] ?? null);
$room = $pdo->prepare("SELECT * FROM reserva_rooms WHERE id = ? AND status <> 'maintenance'");
$room->execute([$room_id]);
$room = $room->fetch();

if (!$room) { header('Location: ../index.php?booking_error=room_unavailable#rooms'); exit; }
unset($_SESSION['booking_navigation']);

// Fetch booked dates for this room to disable on the booking calendar
$bookedStmt = $pdo->prepare("
    SELECT * 
    FROM reserva_reservations 
    WHERE room_id = ? 
      AND status IN ('confirmed', 'checked_in') 
      AND check_out >= CURDATE()
    ORDER BY check_in ASC
");
$bookedStmt->execute([$room_id]);
$bookedRanges = [];
$rawBookings = [];
while ($bRow = $bookedStmt->fetch(PDO::FETCH_ASSOC)) {
    if (($bRow['stay_type'] ?? 'overnight') === 'short') continue;
    $rawBookings[] = ['check_in' => $bRow['check_in'], 'check_out' => $bRow['check_out']];
    $dayBefore = date('Y-m-d', strtotime('-1 day', strtotime($bRow['check_out'])));
    if ($dayBefore >= $bRow['check_in']) {
        $bookedRanges[] = [
            'from' => $bRow['check_in'],
            'to'   => $dayBefore
        ];
    }
}

// Fetch add-ons sorted with Breakfast & Dining first
$addons = $pdo->query("SELECT * FROM reserva_addons WHERE is_available = 1 ORDER BY FIELD(category, 'Breakfast & Dining', 'Refreshments', 'Bedding & In-Room Comfort', 'Housekeeping & Guest Essentials'), price ASC")->fetchAll();

// Get current user details
$stmt = $pdo->prepare("SELECT * FROM reserva_users WHERE id = ?");
$stmt->execute([$_SESSION['user_id']]);
$user = $stmt->fetch();
if (!$user) {
    unset($_SESSION['user_id']);
    header('Location: ../login.php?error=' . urlencode('Session expired. Please log in again.'));
    exit;
}
$nameParts = explode(' ', $user['name'] ?? '', 2);
$firstName = $nameParts[0] ?? '';
$lastName = $nameParts[1] ?? '';

$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $check_in  = $_POST['check_in'] ?? '';
    $check_out = $_POST['check_out'] ?? '';
    $stayQuote = null;
    try { $stayQuote = stayQuote($pdo, $room, $_POST); $check_in=$stayQuote['check_in']; $check_out=$stayQuote['check_out']; }
    catch (RuntimeException $e) { $error=$e->getMessage(); }
    
    $first_name = trim($_POST['first_name'] ?? '');
    $last_name = trim($_POST['last_name'] ?? '');
    $email = trim($_POST['email'] ?? '');
    $phone = trim($_POST['phone'] ?? '');
    $adults = intval($_POST['adults'] ?? 1);
    $children = intval($_POST['children'] ?? 0);
    $special_requests = trim($_POST['special_requests'] ?? '');

    $discount  = $_POST['discount_type'] ?? 'none';
    $promo_code = trim($_POST['promo_code'] ?? '');
    $selected_addons = $_POST['addons'] ?? [];
    $addon_qty = $_POST['addon_qty'] ?? [];

    $discountGuest = '';
    try {
        discountCheckCsrf($_POST);
        if (empty($_POST['accept_policy'])) throw new RuntimeException('Please review and accept the booking policy before paying.');
        if (!in_array($discount, ['none','senior','pwd','child','promo'], true)) throw new RuntimeException('Select a valid discount.');
        $discountGuest = discountValidateClaim($discount, $_POST);
    } catch (RuntimeException $e) { $error = $e->getMessage(); }

    if ($error !== '') { /* Keep validation failures out of the payment flow. */ }
    elseif (!$check_in || !$check_out) { $error = 'Please select check-in and check-out dates.'; }

    elseif ($check_in < date('Y-m-d')) { $error = 'Check-in cannot be in the past.'; }
    elseif (empty($first_name) || empty($last_name) || empty($email) || empty($phone)) {
        $error = 'Guest Information is incomplete.';
    } else {
        $nights = $stayQuote['nights'];
        $base = $stayQuote['room_subtotal_snapshot'];

        // Discount
        $disc_amount = 0;
        if ($discount === 'promo' && !empty($promo_code)) {
            $stmt = $pdo->prepare("SELECT * FROM reserva_promotions WHERE code = ? AND status = 'active'");
            $stmt->execute([$promo_code]);
            $promo = $stmt->fetch();
            if ($promo) {
                if ($promo['discount_type'] === 'percentage') {
                    $disc_amount = $base * ($promo['discount_value'] / 100);
                } else {
                    $disc_amount = min($base, $promo['discount_value']);
                }
            } else {
                $discount = 'none';
                $promo_code = '';
            }
        } else {
            $disc_rate = match($discount) {
                'senior' => SENIOR_DISCOUNT,
                'pwd'    => PWD_DISCOUNT,
                'child'  => CHILD_DISCOUNT,
                default  => 0
            };
            $disc_amount = $base * $disc_rate;
            $promo_code = '';
        }
        $subtotal = $base - $disc_amount;

        // Add-ons & Stock Validation
        $addon_total = 0;
        $addon_items = [];
        $stockErr = '';
        foreach ($selected_addons as $aid) {
            $qty = max(1, intval($addon_qty[$aid] ?? 1));
            $a = $pdo->prepare("SELECT * FROM reserva_addons WHERE id = ?");
            $a->execute([$aid]);
            $a = $a->fetch();
            if ($a) {
                if ($a['stock_quantity'] !== null && $a['stock_quantity'] != -1 && $a['stock_quantity'] < $qty) {
                    $stockErr = 'Sorry, "' . htmlspecialchars($a['name']) . '" only has ' . $a['stock_quantity'] . ' item(s) available in stock.';
                    break;
                }
                $unit = strtolower($a['price_unit'] ?? 'per item');
                $isPerNight = str_contains($unit, 'night') || $unit === 'per day';
                $mult = $isPerNight ? $nights : 1;
                $addon_sub = $a['price'] * $qty * $mult;
                $addon_total += $addon_sub;
                $addon_items[] = ['id' => $aid, 'name' => $a['name'], 'price' => $a['price'], 'unit' => $a['price_unit'] ?? 'per item', 'qty' => $qty, 'nights' => $isPerNight ? $nights : 1, 'sub' => $addon_sub];
            }
        }
        if ($stockErr) {
            $error = $stockErr;
        }
        $preTaxTotal = $subtotal + $addon_total;
        $taxAmount = $preTaxTotal * (TAX_RATE / 100);
        $total = $preTaxTotal + $taxAmount;

        // Downpayment check
        $days_ahead = (new DateTime('today'))->diff(new DateTime($check_in))->days;
        $is_advance = ($days_ahead >= ADVANCE_DAYS) ? 1 : 0;
        $downpayment = $is_advance ? (($_POST['payment_mode'] ?? '') === 'full' ? $total : max(1.00, round($total * DOWNPAYMENT_RATE, 2))) : 0;

        try {
        if ($error !== '') throw new RuntimeException($error);
        if (discountNeedsVerification($discount)) discountValidateQuote(discountQuote($base, $addon_total, $disc_amount, TAX_RATE), $_POST);
        
        // Save the booking locally. Payment must be arranged with the front desk.
            $pdo->beginTransaction();
            accountLockActiveUser($pdo, (int)$_SESSION['user_id']);
            stayAssertAvailable($pdo, $room_id, $stayQuote);
            // Update user profile safely
            try {
                if (!empty($email) && filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    $pdo->prepare("UPDATE reserva_users SET name = ?, phone = ?, email = ? WHERE id = ? AND role <> 'admin'")
                        ->execute([trim($first_name . ' ' . $last_name), $phone, $email, $_SESSION['user_id']]);
                } else {
                    $pdo->prepare("UPDATE reserva_users SET name = ?, phone = ? WHERE id = ? AND role <> 'admin'")
                        ->execute([trim($first_name . ' ' . $last_name), $phone, $_SESSION['user_id']]);
                }
            } catch (\Throwable $exUser) {
                try {
                    $pdo->prepare("UPDATE reserva_users SET name = ?, phone = ? WHERE id = ? AND role <> 'admin'")
                        ->execute([trim($first_name . ' ' . $last_name), $phone, $_SESSION['user_id']]);
                } catch (\Throwable $exUser2) {}
            }

            $pdo->prepare("
                INSERT INTO reserva_reservations
                (user_id, room_id, check_in, check_out, total_amount, is_advance_booking,
                 downpayment_amount, downpayment_status, discount_type, discount_amount, promo_code, status, adults, children, special_requests)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'pending', ?, ?, ?)
            ")->execute([
                $_SESSION['user_id'], $room_id, $check_in, $check_out, $total,
                $is_advance, $downpayment,
                $is_advance ? 'pending' : 'not_required',
                $discount, $disc_amount, empty($promo_code) ? null : $promo_code,
                $adults, $children, $special_requests
            ]);
            $resId = (int)$pdo->lastInsertId();
            staySave($pdo, $resId, $stayQuote, true);

            try {
                discountCreateClaim($pdo, $resId, $discount, $discountGuest, $base, $addon_total, $disc_amount, TAX_RATE);
            } catch (\Throwable $exClaim) {
                error_log("Discount claim creation skipped: " . $exClaim->getMessage());
            }
            
            foreach ($addon_items as $item) {
                try {
                    $pdo->prepare("INSERT INTO reserva_reservation_addons (reservation_id, addon_id, quantity, subtotal) VALUES (?, ?, ?, ?)")
                        ->execute([$resId, $item['id'], $item['qty'], $item['sub']]);
                } catch (\Throwable $exAddon) {
                    error_log("Addon storage error: " . $exAddon->getMessage());
                }
                try {
                    $pdo->prepare("UPDATE reserva_addons SET stock_quantity = GREATEST(0, stock_quantity - ?) WHERE id = ? AND stock_quantity IS NOT NULL AND stock_quantity != -1")
                        ->execute([$item['qty'], $item['id']]);
                } catch (\Throwable $exStock) {
                    error_log("Stock update error: " . $exStock->getMessage());
                }
            }
            $pdo->commit();

            $_SESSION['booking_saved_message'] = 'Your booking request was saved. Please contact the front desk to arrange payment.';
            header('Location: dashboard.php?booking=' . $resId);
            exit;
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $dbErrMsg = $e->getMessage();
            @error_log('Booking storage failed: ' . $dbErrMsg . ' in ' . $e->getFile() . ':' . $e->getLine());
            @file_put_contents(__DIR__ . '/../booking_storage_error.log', date('Y-m-d H:i:s') . ' [ERROR] ' . $dbErrMsg . ' in ' . $e->getFile() . ':' . $e->getLine() . "\n" . $e->getTraceAsString() . "\n\n", FILE_APPEND);
            if ($e instanceof \PDOException) {
                $error = 'Your booking could not be saved (' . htmlspecialchars($dbErrMsg) . '). Please contact the front desk or try again.';
            } else {
                $error = $e->getMessage();
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <?php require_once __DIR__ . '/../includes/favicon.php'; echo reservaFaviconLinks('../'); ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Book Room - RESERVA</title>
    <!-- Favicon / Browser Tab Icon -->
    <link rel="stylesheet" href="../assets/css/booking-calendar.css?v=2">
    <script src="../assets/js/booking-calendar-core.js?v=1" defer></script>
    <script src="../assets/js/booking-calendar.js?v=2" defer></script>
    <link rel="stylesheet" href="../assets/css/style.css?v=<?= time() ?>">
    <style>
        :root {
            --bk-surface: #FFFFFF;
            --bk-bg: #F8FAFC;
            --bk-border: #E5E7EB;
            --bk-purple: #7C3AED;
            --bk-purple-light: #EDE9FE;
            --bk-gold: #D4AF37;
            --bk-green: #10B981;
            --bk-text: #0F172A;
            --bk-text-muted: #64748B;
            --bk-shadow: 0 4px 12px -2px rgba(0,0,0,0.03), 0 2px 6px -1px rgba(0,0,0,0.02);
            --bk-shadow-hover: 0 10px 20px -3px rgba(0,0,0,0.08);
            --bk-radius: 20px;
        }

        [data-theme="dark"] {
            --bk-surface: #1E293B;
            --bk-bg: #0F172A;
            --bk-border: #334155;
            --bk-purple: #A855F7;
            --bk-purple-light: rgba(168, 85, 247, 0.1);
            --bk-gold: #E3C15A;
            --bk-green: #34D399;
            --bk-text: #F8FAFC;
            --bk-text-muted: #94A3B8;
            --bk-shadow: 0 4px 12px -2px rgba(0,0,0,0.2);
            --bk-shadow-hover: 0 10px 20px -3px rgba(0,0,0,0.4);
        }

        html { 
            scroll-behavior: smooth;
        }
        body {
            margin: 0;
            padding: 0;
        }
        
        body.body-no-scroll {
            overflow: hidden !important;
            height: 100vh !important;
            touch-action: none;
        }
        
        .booking-shell {
            background: var(--bk-bg);
            min-height: 100vh;
            padding-bottom: 120px; /* space for mobile drawer */
            display: block; /* Override global body flex */
            overflow-x: clip;
        }

        .bk-nav {
            background: var(--bk-surface);
            border-bottom: 1px solid var(--bk-border);
            padding: 16px 32px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            position: sticky;
            top: 0;
            z-index: 1000;
            box-shadow: 0 4px 18px rgba(0, 0, 0, 0.06);
            backdrop-filter: blur(10px);
            -webkit-backdrop-filter: blur(10px);
        }

        .bk-back {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            color: var(--bk-text);
            font-weight: 600;
            text-decoration: none;
            transition: color 0.2s;
        }
        .bk-back:hover { color: var(--bk-purple); }

        .bk-progress {
            display: flex;
            align-items: center;
            gap: 16px;
        }
        .step-indicator {
            display: flex;
            align-items: center;
            gap: 8px;
            font-size: 13px;
            font-weight: 600;
            color: var(--bk-text-muted);
            transition: color 0.3s;
        }
        .step-circle {
            width: 24px; height: 24px;
            border-radius: 50%;
            background: var(--bk-bg);
            border: 2px solid var(--bk-border);
            display: flex; align-items: center; justify-content: center;
            font-size: 12px;
            transition: all 0.3s;
        }
        .step-indicator.active { color: var(--bk-purple); }
        .step-indicator.active .step-circle { border-color: var(--bk-purple); background: var(--bk-purple); color: white; }
        .step-indicator.completed { color: var(--bk-green); }
        .step-indicator.completed .step-circle { border-color: var(--bk-green); background: var(--bk-green); color: white; }
        
        .step-line { width: 32px; height: 2px; background: var(--bk-border); transition: background 0.3s; }
        .step-line.active { background: var(--bk-green); }

        .step-label {
            white-space: nowrap;
        }

        @media(min-width: 769px) and (max-width: 1024px) {
            .bk-nav { padding: 14px 20px; }
            .bk-progress { gap: 10px; }
            .step-indicator { gap: 6px; font-size: 12px; }
            .step-circle { width: 22px; height: 22px; font-size: 11px; flex-shrink: 0; }
            .step-line { width: 20px; flex-shrink: 1; }
            .step-label { white-space: nowrap; font-size: 12px; }
            .bk-container { max-width: 840px; margin: 28px auto; padding: 0 20px; }
        }

        @media(max-width: 768px) {
            .bk-progress { display: flex; justify-content: center; align-items: center; width: 100%; margin-bottom: 8px; overflow: visible; }
            .desktop-only { display: none !important; }
            .step-circle { width: 24px; height: 24px; font-size: 12px; }
            .step-line { width: 16px; flex-shrink: 0; }
            .step-label { display: none; }
            .bk-nav { flex-wrap: wrap; justify-content: center; padding: 12px 16px; }
            .bk-back { margin-bottom: 8px; width: 100%; justify-content: flex-start; }
        }
        @media(min-width: 769px) {
            .mob-progress { display: none; }
        }

        .bk-container {
            max-width: 1200px;
            margin: 40px auto;
            padding: 0 24px;
            display: grid;
            grid-template-columns: 1fr 380px;
            gap: 40px;
            align-items: start;
        }

        @media(max-width: 1024px) {
            .bk-container { grid-template-columns: 1fr; margin-top: 24px; }
        }

        .bk-form-panel { padding-bottom: 40px; }
        .bk-step { display: none; animation: fadeIn 0.4s ease forwards; }
        .bk-step.active { display: block; }
        @keyframes fadeIn { from { opacity: 0; transform: translateY(10px); } to { opacity: 1; transform: translateY(0); } }

        .bk-title { font-family: var(--font-heading); font-size: 32px; font-weight: 700; color: var(--bk-text); margin-bottom: 8px; }
        .bk-subtitle { font-size: 15px; color: var(--bk-text-muted); margin-bottom: 32px; }

        .bk-card { background: var(--bk-surface); border: 1px solid var(--bk-border); border-radius: var(--bk-radius); padding: 32px; box-shadow: var(--bk-shadow); margin-bottom: 24px; }
        
        /* Form Inputs */
        .bk-grid-2 { display: grid; grid-template-columns: 1fr 1fr; gap: 24px; }
        .bk-form-group { margin-bottom: 24px; }
        .bk-label { display: block; font-size: 13px; font-weight: 600; color: var(--bk-text-muted); margin-bottom: 8px; text-transform: uppercase; letter-spacing: 0.5px; }
        .bk-input { width: 100%; background: transparent; border: 1px solid var(--bk-border); border-radius: 12px; padding: 14px 16px; font-size: 16px; color: var(--bk-text); font-family: var(--font-body); transition: all 0.2s; outline: none; }
        .bk-input:focus { border-color: var(--bk-purple); box-shadow: 0 0 0 3px var(--bk-purple-light); }
        .bk-input.error { border-color: var(--danger); }
        .bk-error-msg { color: var(--danger); font-size: 12px; margin-top: 4px; display: none; }

        /* Discount Cards */
        .disc-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 16px; }
        .disc-card { border: 2px solid var(--bk-border); border-radius: 16px; padding: 20px; cursor: pointer; transition: all 0.2s; position: relative; display: flex; flex-direction: column; gap: 8px; background: transparent; }
        .disc-card:hover { border-color: var(--bk-text-muted); transform: translateY(-2px); box-shadow: var(--bk-shadow-hover); }
        .disc-radio { display: none; }
        .disc-radio:checked + .disc-card { border-color: var(--bk-gold); background: rgba(212, 175, 55, 0.05); }
        .disc-radio:checked + .disc-card .disc-check { opacity: 1; transform: scale(1); }
        .disc-check { position: absolute; top: 16px; right: 16px; width: 24px; height: 24px; background: var(--bk-gold); border-radius: 50%; display: flex; align-items: center; justify-content: center; color: white; opacity: 0; transform: scale(0.5); transition: all 0.2s; }
        .disc-icon { width: 40px; height: 40px; background: var(--bk-bg); border-radius: 10px; display: flex; align-items: center; justify-content: center; color: var(--bk-text); }
        .disc-title { font-weight: 700; font-size: 16px; color: var(--bk-text); }
        .disc-pct { color: var(--bk-gold); font-weight: 700; font-size: 14px; }
        .disc-desc { font-size: 13px; color: var(--bk-text-muted); }

        /* Add-on Cards */
        .addon-list { display: flex; flex-direction: column; gap: 16px; }
        .addon-card { border: 2px solid var(--bk-border); border-radius: 16px; padding: 20px; display: flex; align-items: center; justify-content: space-between; transition: all 0.2s; background: transparent; cursor: pointer;}
        .addon-card:hover { border-color: var(--bk-text-muted); transform: translateY(-2px); box-shadow: var(--bk-shadow-hover); }
        .addon-check { display: none; }
        .addon-check:checked + .addon-card { border-color: var(--bk-purple); background: var(--bk-purple-light); }
        .addon-check:checked + .addon-card .addon-stepper { display: flex; }
        .addon-info { display: flex; align-items: center; gap: 16px; flex: 1; }
        .addon-icon-box { width: 48px; height: 48px; background: var(--bk-bg); border-radius: 12px; display: flex; align-items: center; justify-content: center; color: var(--bk-text); flex-shrink: 0; }
        .addon-icon-box.food { background: rgba(245, 158, 11, 0.12); color: #D97706; }
        .addon-icon-box.bed { background: rgba(59, 130, 246, 0.12); color: #2563EB; }
        .addon-icon-box.services { background: rgba(16, 185, 129, 0.12); color: #059669; }
        .addon-icon-box.general { background: rgba(124, 58, 237, 0.12); color: #7C3AED; }
        
        [data-theme="dark"] .addon-icon-box.food { background: rgba(245, 158, 11, 0.2); color: #FBBF24; }
        [data-theme="dark"] .addon-icon-box.bed { background: rgba(59, 130, 246, 0.2); color: #60A5FA; }
        [data-theme="dark"] .addon-icon-box.services { background: rgba(16, 185, 129, 0.2); color: #34D399; }
        [data-theme="dark"] .addon-icon-box.general { background: rgba(168, 85, 247, 0.2); color: #C084FC; }

        .addon-cat-header { font-size: 13px; font-weight: 700; color: var(--bk-gold); text-transform: uppercase; letter-spacing: 0.8px; margin: 24px 0 12px 4px; display: flex; align-items: center; gap: 10px; }
        .addon-cat-header:first-of-type { margin-top: 0; }
        .addon-cat-header .line { flex: 1; height: 1px; background: var(--bk-border); }
        .addon-name { font-weight: 700; font-size: 16px; color: var(--bk-text); }
        .addon-desc { font-size: 13px; color: var(--bk-text-muted); margin-top: 4px; }
        .addon-price { font-weight: 700; font-size: 16px; color: var(--bk-text); font-family: var(--font-heading); }
        
        .addon-stepper { display: none; align-items: center; background: var(--bk-surface); border: 1px solid var(--bk-border); border-radius: 8px; overflow: hidden; margin-left: 24px; }
        .addon-stepper button { width: 36px; height: 36px; background: transparent; border: none; font-size: 18px; color: var(--bk-text); cursor: pointer; display: flex; align-items: center; justify-content: center; }
        .addon-stepper button:hover { background: var(--bk-bg); }
        .addon-stepper input { width: 40px; height: 36px; border: none; border-left: 1px solid var(--bk-border); border-right: 1px solid var(--bk-border); text-align: center; font-weight: 600; color: var(--bk-text); background: transparent; }

        /* Navigation Buttons */
        .bk-nav-btns { display: flex; justify-content: space-between; align-items: center; margin-top: 32px; }
        .btn-prev { background: transparent; border: 1px solid var(--bk-border); color: var(--bk-text); padding: 14px 24px; border-radius: 12px; font-weight: 600; font-size: 16px; cursor: pointer; transition: all 0.2s; display: none; }
        .btn-prev:hover { background: var(--bk-bg); }
        .btn-next { background: var(--bk-text); color: var(--bk-surface); border: none; padding: 14px 32px; border-radius: 12px; font-weight: 600; font-size: 16px; cursor: pointer; transition: all 0.2s; margin-left: auto; display: flex; align-items: center; gap: 8px; }
        .btn-next:hover { transform: translateY(-2px); box-shadow: 0 4px 12px rgba(0,0,0,0.15); }

        /* Sticky Summary */
        .summary-wrapper { position: sticky; top: 100px; }
        .summary-card { background: var(--bk-surface); border: 1px solid var(--bk-border); border-radius: var(--bk-radius); padding: 32px; box-shadow: var(--bk-shadow); display: flex; flex-direction: column; gap: 20px; }
        .sum-img { width: 100%; height: 160px; object-fit: cover; border-radius: 12px; background: var(--bk-bg); }
        .sum-title { font-family: var(--font-heading); font-size: 20px; font-weight: 700; color: var(--bk-text); }
        .sum-row { display: flex; justify-content: space-between; font-size: 14px; color: var(--bk-text-muted); }
        .sum-val { font-weight: 600; color: var(--bk-text); text-align: right;}
        .sum-divider { height: 1px; background: var(--bk-border); }
        .sum-total-row { display: flex; justify-content: space-between; align-items: flex-end; margin-top: 8px; }
        .sum-total-label { font-size: 16px; font-weight: 600; color: var(--bk-text); }
        .sum-total-val { font-size: 32px; font-weight: 700; color: var(--bk-text); font-family: var(--font-heading); line-height: 1; transition: all 0.3s; }
        
        .invoice-section { margin-bottom: 24px; }
        .invoice-section h4 { font-size: 12px; font-weight: 700; color: var(--bk-text-muted); text-transform: uppercase; letter-spacing: 0.5px; margin: 0 0 12px 0; border-bottom: 1px solid var(--bk-border); padding-bottom: 8px; }
        .invoice-row { display: flex; justify-content: space-between; font-size: 14px; color: var(--bk-text); margin-bottom: 8px; }
        .invoice-row:last-child { margin-bottom: 0; }
        .invoice-label { color: var(--bk-text-muted); }
        .invoice-value { font-weight: 500; text-align: right; }
        .invoice-value-strong { font-weight: 600; color: var(--bk-text); text-align: right; }
        .invoice-subtext { font-size: 13px; color: var(--bk-text-muted); display: block; margin-top: 2px; }

        .btn-checkout-premium { display: flex; justify-content: center; align-items: center; width: 100%; padding: 18px; border-radius: 12px; background: linear-gradient(135deg, #D4AF37, #F3E5AB, #D4AF37); background-size: 200% auto; color: #1a1a1a; font-size: 16px; font-weight: 700; border: none; cursor: pointer; transition: all 0.3s ease; box-shadow: 0 8px 24px rgba(212, 175, 55, 0.3); position: relative; overflow: hidden; margin-top: 24px; display: none; }
        .btn-checkout-premium:hover { background-position: right center; transform: translateY(-2px); box-shadow: 0 12px 32px rgba(212, 175, 55, 0.4); }
        .btn-checkout-premium.loading .text { opacity: 0; }
        .btn-checkout-premium.loading .spinner { display: block; }
        .btn-checkout-premium .spinner { display: none; position: absolute; width: 24px; height: 24px; border: 3px solid rgba(26,26,26,0.3); border-top-color: #1a1a1a; border-radius: 50%; animation: spin 1s linear infinite; }
        @keyframes spin { to { transform: rotate(360deg); } }


        /* Mobile & Tablet Bottom Drawer */
        @media(max-width: 1024px) {
            .btn-help { bottom: 110px; right: 24px; z-index: 99; }
            .summary-wrapper { 
                position: fixed; bottom: 0; left: 50%; right: auto; top: auto; z-index: 1000;
                width: 100%; max-width: 900px;
                background: var(--bk-surface);
                border-top: 1px solid var(--bk-border);
                border-radius: 24px 24px 0 0;
                box-shadow: 0 -8px 30px rgba(0,0,0,0.12);
                transition: transform 0.35s cubic-bezier(0.4, 0, 0.2, 1);
                transform: translateX(-50%) translateY(calc(100% - 84px));
            }
            .summary-wrapper.expanded { transform: translateX(-50%) translateY(0); }
            
            .drawer-handle { width: 44px; height: 4px; background: var(--bk-border); border-radius: 2px; margin: 10px auto; display: block; }
            .drawer-header { display: flex; justify-content: space-between; align-items: center; padding: 16px 28px 16px; cursor: pointer; position: relative; }
            .drawer-header-title { font-weight: 700; font-size: 16px; color: var(--bk-text); }
            .drawer-header-price { font-weight: 800; font-size: 26px; font-family: var(--font-heading); color: var(--bk-purple); letter-spacing: -0.5px; }
            
            .summary-card { padding: 0 28px 28px; border: none; box-shadow: none; border-radius: 0; max-height: 70vh; overflow-y: auto; background: transparent; margin-bottom: 16px; overscroll-behavior: contain; }
            .sum-img { display: none; }
            .btn-checkout-premium { position: static; width: 100%; margin-top: 16px; display: none; }
        }
        @media(min-width: 1025px) {
            .drawer-handle, .drawer-header { display: none; }
        }

        @media(max-width: 768px) {
            .summary-wrapper { max-width: 100%; }
            .bk-card { padding: 16px; margin-bottom: 12px; }
            .bk-grid-2 { grid-template-columns: 1fr; gap: 12px; }
            .date-display { padding: 16px !important; }
            .disc-grid { grid-template-columns: 1fr; gap: 12px; }
            .addon-card { flex-direction: column; align-items: flex-start; gap: 12px; }
            .addon-info { width: 100%; }
            .addon-stepper { margin-left: auto; align-self: flex-end; }
        }

        /* Slide-over Help */
        .help-overlay { position: fixed; inset: 0; background: rgba(0,0,0,0.5); z-index: 999; opacity: 0; pointer-events: none; transition: opacity 0.3s; }
        .help-overlay.active { opacity: 1; pointer-events: auto; }
        .help-panel { position: fixed; top: 0; right: 0; bottom: 0; width: 400px; background: var(--bk-surface); z-index: 1000; transform: translateX(100%); transition: transform 0.3s cubic-bezier(0.4, 0, 0.2, 1); box-shadow: -4px 0 24px rgba(0,0,0,0.1); padding: 32px; overflow-y: auto; }
        .help-panel.active { transform: translateX(0); }
        .help-panel:not(.active) { visibility: hidden; pointer-events: none; }
        .help-close { position: absolute; top: 24px; right: 24px; background: var(--bk-bg); border: none; width: 32px; height: 32px; border-radius: 50%; display: flex; align-items: center; justify-content: center; cursor: pointer; color: var(--bk-text); }
        @media(max-width: 768px) {
            .help-panel { width: 100%; top: auto; bottom: 0; height: 80vh; transform: translateY(100%); border-radius: 24px 24px 0 0; }
            .help-panel.active { transform: translateY(0); }
        }
        .help-step { display: flex; gap: 16px; margin-bottom: 32px; }
        .help-step-icon { width: 48px; height: 48px; border-radius: 12px; background: var(--bk-purple-light); color: var(--bk-purple); display: flex; align-items: center; justify-content: center; flex-shrink: 0; }
        .help-step-text h4 { margin: 0 0 4px; font-size: 16px; color: var(--bk-text); }
        .help-step-text p { margin: 0; font-size: 14px; color: var(--bk-text-muted); }

        .btn-help { position: fixed; bottom: 32px; right: 32px; width: 56px; height: 56px; background: var(--bk-purple); color: white; border-radius: 50%; display: flex; align-items: center; justify-content: center; box-shadow: 0 8px 24px rgba(124,58,237,0.3); border: none; cursor: pointer; z-index: 90; transition: all 0.2s; font-family: var(--font-heading); }
        .btn-help:hover { transform: scale(1.05); }
        @media(max-width: 1024px) { .btn-help { bottom: 120px; right: 16px; } }

        /* Modern Checkbox/Radio */
        .bk-check-wrap { display: flex; align-items: flex-start; gap: 12px; margin-top: 16px; }
        .bk-check-wrap input { width: 20px; height: 20px; accent-color: var(--bk-purple); margin-top: 2px;}
        .bk-check-wrap label { font-size: 14px; color: var(--bk-text-muted); line-height: 1.5; }
        
        .date-display { background: var(--bk-bg); border: 1px solid var(--bk-border); border-radius: 16px; padding: 24px; text-align: center; cursor: pointer; transition: border 0.2s; }
        .date-display:hover { border-color: var(--bk-purple); }
        .date-month { font-size: 14px; font-weight: 600; color: var(--bk-text-muted); text-transform: uppercase; letter-spacing: 1px; }
        .date-day { font-size: 48px; font-family: var(--font-heading); font-weight: 700; color: var(--bk-purple); line-height: 1; margin: 8px 0; }
        .date-week { font-size: 15px; font-weight: 500; color: var(--bk-text); }
    </style>
    <link rel="stylesheet" href="../assets/css/booking-visuals.css?v=2">
<link rel="stylesheet" href="../assets/css/booking-checkout.css?v=1">
<script src="../assets/js/booking-checkout.js?v=1" defer></script>
</head>
<body class="booking-shell">

<nav class="bk-nav">
    <a href="../index.php" class="bk-back">
        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="19" y1="12" x2="5" y2="12"></line><polyline points="12 19 5 12 12 5"></polyline></svg>
        Cancel Booking
    </a>
    <div class="bk-progress">
        <div class="step-indicator active" id="ind-1">
            <div class="step-circle">1</div> <span class="step-label">Stay details</span>
        </div>
        <div class="step-line" id="line-1"></div>
        <div class="step-indicator" id="ind-2">
            <div class="step-circle">2</div> <span class="step-label">Guests</span>
        </div>
        <div class="step-line" id="line-2"></div>
        <div class="step-indicator" id="ind-3">
            <div class="step-circle">3</div> <span class="step-label">Discounts</span>
        </div>
        <div class="step-line" id="line-3"></div>
        <div class="step-indicator" id="ind-4">
            <div class="step-circle">4</div> <span class="step-label">Add-ons</span>
        </div>
        <div class="step-line" id="line-4"></div>
        <div class="step-indicator" id="ind-5">
            <div class="step-circle">5</div> <span class="step-label">Checkout</span>
        </div>
    </div>
    
    <!-- Removed mobile progress bar in favor of micro-stepper -->
    
    <div style="width: 140px;" class="desktop-only"></div> <!-- Spacer for balance -->
</nav>

<form method="POST" id="bookingForm">
    <input type="hidden" name="room_id" value="<?= htmlspecialchars($room_id) ?>">
    <input type="hidden" name="csrf" value="<?= htmlspecialchars(discountCsrf()) ?>">
    <input type="hidden" name="discount_quoted_total" id="discount_quoted_total">
    <input type="hidden" name="discount_regular_total" id="discount_regular_total">
    <div class="bk-container">
        
        <!-- LEFT COLUMN: Form Steps -->
        <div class="bk-form-panel">
            
            <?php if ($error): ?>
                <div style="background: rgba(239, 68, 68, 0.1); color: var(--danger); border: 1px solid rgba(239, 68, 68, 0.2); padding: 16px; border-radius: 12px; margin-bottom: 24px; font-weight: 600; display:flex; align-items:center; gap:8px;">
                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
                    <?= htmlspecialchars($error) ?>
                </div>
            <?php endif; ?>

            <!-- STEP 1: Dates -->
            <div class="bk-step active" id="step-1">
                <h2 class="bk-title" id="stayHeading">When will you be staying?</h2>
                <p class="bk-subtitle" id="staySubtitle">Select check-in and check-out dates for your overnight stay.</p>
                
                <div class="bk-card bk-dates-card">
                    <?php stayControls($pdo, $room); ?>
                    <div class="bk-error-msg" id="err-dates" role="alert">Choose valid stay details and confirm room availability.</div>
                    <?php include __DIR__.'/../includes/booking_calendar.php'; ?>
                    
                    <div id="advance-notice" style="margin-top:24px; padding: 16px; background: rgba(245, 158, 11, 0.1); border: 1px solid rgba(245, 158, 11, 0.2); border-radius: 12px; display: none; align-items:flex-start; gap:12px;">
                        <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="var(--warning, #f59e0b)" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="flex-shrink:0; margin-top:2px;"><path d="m21.73 18-8-14a2 2 0 0 0-3.48 0l-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.73-3Z"/><line x1="12" y1="9" x2="12" y2="13"/><circle cx="12" cy="17" r="1" fill="var(--warning, #f59e0b)" stroke="none"/></svg>
                        <div style="font-size:14px; color:var(--bk-text);">
                            <strong>Advance Booking Notice</strong><br>
                            Bookings made <?= ADVANCE_DAYS ?>+ days in advance require a <?= DEPOSIT_PERCENT_DISP ?>% downpayment of <strong style="color:var(--warning);" id="dp-amount">₱0</strong> to secure the reservation.
                        </div>
                    </div>
                </div>
            </div>

            <!-- STEP 2: Guest Info -->
            <div class="bk-step" id="step-2">
                <h2 class="bk-title">Who's checking in?</h2>
                <p class="bk-subtitle">Please provide the primary guest's contact information.</p>
                
                <div class="bk-card">
                    <div class="bk-grid-2">
                        <div class="bk-form-group">
                            <label class="bk-label">First Name *</label>
                            <input type="text" name="first_name" id="first_name" class="bk-input" value="<?= htmlspecialchars($firstName) ?>" required>
                            <div class="bk-error-msg">First name is required.</div>
                        </div>
                        <div class="bk-form-group">
                            <label class="bk-label">Last Name *</label>
                            <input type="text" name="last_name" id="last_name" class="bk-input" value="<?= htmlspecialchars($lastName) ?>" required>
                            <div class="bk-error-msg">Last name is required.</div>
                        </div>
                        <div class="bk-form-group">
                            <label class="bk-label">Email Address *</label>
                            <input type="email" name="email" id="email" class="bk-input" value="<?= htmlspecialchars($user['email'] ?? '') ?>" required>
                            <div class="bk-error-msg">Valid email is required.</div>
                        </div>
                        <div class="bk-form-group">
                            <label class="bk-label">Phone Number *</label>
                            <input type="tel" name="phone" id="phone" class="bk-input" value="<?= htmlspecialchars($user['phone'] ?? '') ?>" placeholder="09XX-XXX-XXXX" required>
                            <div class="bk-error-msg">Phone number is required.</div>
                        </div>
                        <div class="bk-form-group">
                            <label class="bk-label">Adults (18+)</label>
                            <select id="adults" name="adults" class="bk-input" required>
                                <?php for($i=1; $i<=$room['capacity']; $i++): ?>
                                    <option value="<?= $i ?>"><?= $i ?> Adult<?= $i>1?'s':'' ?></option>
                                <?php endfor; ?>
                            </select>
                        </div>
                        <div class="bk-form-group">
                            <label class="bk-label">Children (0-17)</label>
                            <select id="children" name="children" class="bk-input">
                                <option value="0">0 Children</option>
                                <?php for($i=1; $i<=($room['capacity']-1); $i++): ?>
                                    <option value="<?= $i ?>"><?= $i ?> Child<?= $i>1?'ren':'' ?></option>
                                <?php endfor; ?>
                            </select>
                        </div>
                    </div>
                    <div class="bk-form-group" style="margin-bottom:0;">
                        <label class="bk-label">Special Requests (Optional)</label>
                        <textarea id="special_requests" name="special_requests" class="bk-input" rows="3" placeholder="Any special needs, early check-in requests, etc."></textarea>
                    </div>
                </div>
            </div>

            <!-- STEP 3: Discounts -->
            <div class="bk-step" id="step-3">
                <h2 class="bk-title">Apply Discounts</h2>
                <p class="bk-subtitle">Request a discount for an eligible staying guest. The front desk will verify eligibility at check-in.</p>
                
                <div class="disc-grid">
                    <label>
                        <input type="radio" name="discount_type" value="none" class="disc-radio" checked onchange="updateSummary()">
                        <div class="disc-card">
                            <div class="disc-check"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3"><polyline points="20 6 9 17 4 12"/></svg></div>
                            <div class="disc-icon"><svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><line x1="8" y1="12" x2="16" y2="12"/></svg></div>
                            <div class="disc-title">No Discount</div>
                            <div class="disc-desc">Standard room rate</div>
                        </div>
                    </label>
                    <label>
                        <input type="radio" name="discount_type" value="senior" class="disc-radio" onchange="updateSummary()">
                        <div class="disc-card">
                            <div class="disc-check"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3"><polyline points="20 6 9 17 4 12"/></svg></div>
                            <div class="disc-icon"><svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg></div>
                            <div style="display:flex; justify-content:space-between; align-items:center;">
                                <div class="disc-title">Senior Citizen</div>
                                <div class="disc-pct">20% OFF</div>
                            </div>
                            <div class="disc-desc">Requires valid Senior ID</div>
                        </div>
                    </label>
                    <label>
                        <input type="radio" name="discount_type" value="pwd" class="disc-radio" onchange="updateSummary()">
                        <div class="disc-card">
                            <div class="disc-check"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3"><polyline points="20 6 9 17 4 12"/></svg></div>
                            <div class="disc-icon"><svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="5" r="2.5"/><path d="M7 10h10"/><path d="M12 10v6"/><path d="M12 16l-3 5"/><path d="M12 16l3 5"/></svg></div>
                            <div style="display:flex; justify-content:space-between; align-items:center;">
                                <div class="disc-title">PWD</div>
                                <div class="disc-pct">20% OFF</div>
                            </div>
                            <div class="disc-desc">Requires valid PWD ID</div>
                        </div>
                    </label>
                    <label>
                        <input type="radio" name="discount_type" value="child" class="disc-radio" onchange="updateSummary()">
                        <div class="disc-card">
                            <div class="disc-check"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3"><polyline points="20 6 9 17 4 12"/></svg></div>
                            <div class="disc-icon"><svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><path d="M8 14s1.5 2 4 2 4-2 4-2"/></svg></div>
                            <div style="display:flex; justify-content:space-between; align-items:center;">
                                <div class="disc-title">Child</div>
                                <div class="disc-pct">10% OFF</div>
                            </div>
                            <div class="disc-desc">Applicable for children 2-12</div>
                        </div>
                    </label>
                </div>

                <div id="discount-claim-fields" style="display:none;">
                    <input type="hidden" id="discount_guest_name" name="discount_guest_name" value="">
                </div>

                    <input type="hidden" name="promo_code" value="">
            </div>

            <!-- STEP 4: Add-ons -->
            <div class="bk-step" id="step-4">
                <h2 class="bk-title">Enhance your stay</h2>
                <p class="bk-subtitle">Complimentary breakfast for 2 is included per room. Select additional breakfast servings, bedding, or other paid extras below.</p>
                
                <div class="addon-list">
                    <?php 
                    $currCat = null;
                    foreach ($addons as $addon): 
                        $st = $addon['stock_quantity'];
                        $isOut = ($st !== null && $st == 0);
                        $isLow = ($st !== null && $st > 0 && $st <= 5);
                        $cat = $addon['category'] ?? 'General';

                        // Category Section Dividers
                        if ($cat !== $currCat):
                            $currCat = $cat;
                            $catTitle = match($cat) {
                                'Breakfast & Dining' => 'BREAKFAST & DINING',
                                'Refreshments' => 'REFRESHMENTS',
                                'Bedding & In-Room Comfort' => 'BEDDING & IN-ROOM COMFORT',
                                'Housekeeping & Guest Essentials' => 'HOUSEKEEPING & GUEST ESSENTIALS',
                                default => strtoupper($cat)
                            };
                    ?>
                        <div class="addon-cat-header">
                            <span><?= htmlspecialchars($catTitle) ?></span>
                            <span class="line"></span>
                        </div>
                    <?php 
                        endif;

                        // Contextual Icon & Theme
                        $aname = strtolower($addon['name']);
                        $acat = strtolower($cat);
                        if (str_contains($acat, 'breakfast') || str_contains($acat, 'dining') || str_contains($aname, 'breakfast') || str_contains($aname, 'buffet') || str_contains($aname, 'tea')) {
                            $iconType = 'food';
                            $iconSvg = '<svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M18 8h1a4 4 0 0 1 0 8h-1"/><path d="M2 8h16v9a4 4 0 0 1-4 4H6a4 4 0 0 1-4-4V8z"/><line x1="6" y1="2" x2="6" y2="4"/><line x1="10" y1="2" x2="10" y2="4"/><line x1="14" y1="2" x2="14" y2="4"/></svg>';
                        } elseif (str_contains($acat, 'refreshment') || str_contains($aname, 'water') || str_contains($aname, 'drink') || str_contains($aname, 'coffee')) {
                            $iconType = 'food';
                            $iconSvg = '<svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M17 8h1a4 4 0 1 1 0 8h-1"/><path d="M3 8h14v9a4 4 0 0 1-4 4H7a4 4 0 0 1-4-4Z"/><line x1="6" y1="2" x2="6" y2="4"/><line x1="10" y1="2" x2="10" y2="4"/><line x1="14" y1="2" x2="14" y2="4"/></svg>';
                        } elseif (str_contains($acat, 'bedding') || str_contains($aname, 'pillow') || str_contains($aname, 'blanket') || str_contains($aname, 'bed')) {
                            $iconType = 'bed';
                            $iconSvg = '<svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M2 4v16"/><path d="M2 8h18a2 2 0 0 1 2 2v10"/><path d="M2 17h20"/><path d="M6 8v9"/></svg>';
                        } elseif (str_contains($acat, 'housekeeping') || str_contains($aname, 'towel') || str_contains($aname, 'toiletries') || str_contains($aname, 'slippers') || str_contains($aname, 'care')) {
                            $iconType = 'services';
                            $iconSvg = '<svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m12 3-1.9 5.8a2 2 0 0 1-1.3 1.3L3 12l5.8 1.9a2 2 0 0 1 1.3 1.3L12 21l1.9-5.8a2 2 0 0 1 1.3-1.3L21 12l-5.8-1.9a2 2 0 0 1-1.3-1.3z"/><path d="M5 3v4"/><path d="M19 17v4"/><path d="M3 5h4"/><path d="M17 19h4"/></svg>';
                        } else {
                            $iconType = 'general';
                            $iconSvg = '<svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="16"/><line x1="8" y1="12" x2="16" y2="12"/></svg>';
                        }
                    ?>
                    <label class="addon-wrap" style="<?= $isOut ? 'opacity: 0.55; cursor: not-allowed;' : '' ?>">
                        <input type="checkbox" name="addons[]" value="<?= $addon['id'] ?>" class="addon-check" onchange="toggleAddon(this, <?= $addon['id'] ?>)" <?= $isOut ? 'disabled' : '' ?>>
                        <div class="addon-card" id="acard_<?= $addon['id'] ?>">
                            <div class="addon-info">
                                <div class="addon-icon-box <?= $iconType ?>"><?= $iconSvg ?></div>
                                <div>
                                    <div class="addon-name">
                                        <?= htmlspecialchars($addon['name']) ?>
                                        <?php if ($isOut): ?>
                                            <span style="display:inline-block; margin-left:6px; padding:2px 8px; border-radius:6px; font-size:10px; font-weight:700; background:rgba(239,68,68,0.15); color:#DC2626;">Out of Stock</span>
                                        <?php elseif ($isLow): ?>
                                            <span style="display:inline-block; margin-left:6px; padding:2px 8px; border-radius:6px; font-size:10px; font-weight:700; background:rgba(245,158,11,0.15); color:#D97706;">Only <?= $st ?> left!</span>
                                        <?php endif; ?>
                                    </div>
                                    <div class="addon-desc"><?= htmlspecialchars($addon['description']) ?></div>
                                </div>
                            </div>
                            <div style="display:flex; align-items:center; gap:16px;">
                                <div style="text-align:right;">
                                    <div class="addon-price">₱<?= number_format($addon['price'], 2) ?></div>
                                    <div style="font-size:11px; color:var(--bk-text-muted); font-weight:600; text-transform:lowercase; letter-spacing:0.3px;"><?= htmlspecialchars($addon['price_unit'] ?? 'per item') ?></div>
                                </div>
                                <?php if (!$isOut): ?>
                                <div class="addon-stepper" onclick="event.preventDefault(); event.stopPropagation();">
                                    <button type="button" onclick="event.preventDefault(); event.stopPropagation(); updateQty(<?= $addon['id'] ?>, -1)">-</button>
                                    <input type="text" name="addon_qty[<?= $addon['id'] ?>]" id="qty_<?= $addon['id'] ?>" value="1" readonly data-name="<?= htmlspecialchars($addon['name']) ?>" data-price="<?= $addon['price'] ?>" data-unit="<?= htmlspecialchars($addon['price_unit'] ?? 'per item') ?>" data-max="<?= ($st === null || $st == -1) ? 99 : $st ?>" onclick="event.preventDefault(); event.stopPropagation();">
                                    <button type="button" onclick="event.preventDefault(); event.stopPropagation(); updateQty(<?= $addon['id'] ?>, 1)">+</button>
                                </div>
                                <?php endif; ?>
                            </div>
                        </div>
                    </label>
                    <?php endforeach; ?>
                </div>
            </div>

            <!-- STEP 5: Review -->
            <div class="bk-step" id="step-5">
                <h2 class="bk-title">Review & Confirm</h2>
                <p class="bk-subtitle">Please double check your details before proceeding to payment.</p>
                             <div class="bk-card" style="padding: 32px;">
                    <!-- Guest Information -->
                    <div class="invoice-section">
                        <div style="display: flex; justify-content: space-between; align-items: center; border-bottom: 1px solid var(--bk-border); padding-bottom: 12px; margin-bottom: 16px;">
                            <h4 style="font-size: 13px; font-weight: 700; color: var(--bk-text); margin: 0; letter-spacing: 0.5px;">GUEST DETAILS</h4>
                            <button type="button" onclick="goToStep(2)" style="background: none; border: none; color: var(--bk-gold); font-size: 13px; font-weight: 600; cursor: pointer; padding: 0;">Edit</button>
                        </div>
                        <div class="invoice-row">
                            <span class="invoice-label">Name</span>
                            <span class="invoice-value" id="rev-name" style="font-weight: 600; color: var(--bk-text);">-</span>
                        </div>
                        <div class="invoice-row">
                            <span class="invoice-label">Contact</span>
                            <span class="invoice-value" style="font-weight: 600; color: var(--bk-text);"><span id="rev-email">-</span> | <span id="rev-phone">-</span></span>
                        </div>
                        <div class="invoice-row">
                            <span class="invoice-label">Guests</span>
                            <span class="invoice-value" id="rev-guests" style="font-weight: 600; color: var(--bk-text);">-</span>
                        </div>
                    </div>

                    <!-- Stay Details -->
                    <div class="invoice-section">
                        <div style="display: flex; justify-content: space-between; align-items: center; border-bottom: 1px solid var(--bk-border); padding-bottom: 12px; margin-bottom: 16px;">
                            <h4 style="font-size: 13px; font-weight: 700; color: var(--bk-text); margin: 0; letter-spacing: 0.5px;">STAY DETAILS</h4>
                            <button type="button" onclick="goToStep(1)" style="background: none; border: none; color: var(--bk-gold); font-size: 13px; font-weight: 600; cursor: pointer; padding: 0;">Edit</button>
                        </div>
                        <div class="invoice-row" style="margin-bottom: 12px;">
                            <span class="invoice-label">Check-in</span>
                            <div style="text-align: right;">
                                <div class="invoice-value" id="inv-checkin" style="font-weight: 600;">-</div>
                            </div>
                        </div>
                        <div class="invoice-row" style="margin-bottom: 12px;">
                            <span class="invoice-label">Check-out</span>
                            <div style="text-align: right;">
                                <div class="invoice-value" id="inv-checkout" style="font-weight: 600;">-</div>
                            </div>
                        </div>
                        <div class="invoice-row" style="margin-top: 16px; border-top: 1px dashed var(--bk-border); padding-top: 12px;">
                            <span class="invoice-label">Duration</span>
                            <span class="invoice-value" id="inv-nights" style="font-weight: 600; color: var(--bk-text);">-</span>
                        </div>
                    </div>

                    <!-- Booking Details -->
                    <div class="invoice-section" id="inv-details-section">
                        <div style="display: flex; justify-content: space-between; align-items: center; border-bottom: 1px solid var(--bk-border); padding-bottom: 12px; margin-bottom: 16px;">
                            <h4 style="font-size: 13px; font-weight: 700; color: var(--bk-text); margin: 0; letter-spacing: 0.5px;">BOOKING DETAILS</h4>
                            <button type="button" onclick="goToStep(4)" style="background: none; border: none; color: var(--bk-gold); font-size: 13px; font-weight: 600; cursor: pointer; padding: 0;">Edit</button>
                        </div>
                        <div id="inv-discount-row" class="invoice-row" style="display:none;">
                            <span class="invoice-label">Discount Requested</span>
                            <span class="invoice-value" id="inv-discount-type" style="color: var(--bk-green); font-weight: 600;">-</span>
                        </div>
                        <div id="inv-addons-container">
                            <div class="invoice-row"><span class="invoice-label">None selected</span></div>
                        </div>
                        <div id="inv-special-row" class="invoice-row" style="display:none; margin-top: 16px; flex-direction: column; border-top: 1px dashed var(--bk-border); padding-top: 12px;">
                            <span class="invoice-label">Special Requests</span>
                            <span class="invoice-value" id="inv-special" style="text-align: left; margin-top: 6px; font-style: italic; color: var(--bk-text-muted); line-height: 1.5;"></span>
                        </div>
                    </div>

                    <div id="payment-options-section" style="display: none; margin-bottom: 32px;">
                        <h3 class="bk-label" style="font-size:15px; color:var(--bk-text); border-bottom:1px solid var(--bk-border); padding-bottom:12px; margin-bottom:16px;">Payment Option</h3>
                        <div class="bk-check-wrap" style="margin-top: 8px;">
                            <input type="radio" name="payment_mode" id="pay_downpayment" value="downpayment" checked onchange="updateSummary()">
                            <label for="pay_downpayment">
                                <strong style="font-size: 15px;">Pay <?= DEPOSIT_PERCENT_DISP ?>% Downpayment</strong><br>
                                <span style="font-size: 13px; color: var(--bk-text-muted);">Pay <?= DEPOSIT_PERCENT_DISP ?>% now to secure your booking. Balance due at check-in.</span>
                            </label>
                        </div>
                        <div class="bk-check-wrap">
                            <input type="radio" name="payment_mode" id="pay_full" value="full" onchange="updateSummary()">
                            <label for="pay_full">
                                <strong style="font-size: 15px;">Pay Full Amount</strong><br>
                                <span style="font-size: 13px; color: var(--bk-text-muted);">Pay 100% now to complete your reservation.</span>
                            </label>
                        </div>
                    </div>

                    <!-- Policies and Terms -->
                    <div class="invoice-section" style="background: rgba(0,0,0,0.02); padding: 20px; border-radius: 12px; margin-bottom: 24px;">
                        <div style="margin-bottom: 16px;">
                            <h4 style="font-size: 13px; font-weight: 700; color: var(--bk-text); margin-bottom: 8px;">Cancellation Policy</h4>
                            <p style="font-size: 13px; color: var(--bk-text-muted); line-height: 1.5; margin: 0;">
                                <?= reservaPolicyEscape(reservaCancellationSummary()) ?>
                            </p>
                        </div>
                        
                        <div class="bk-check-wrap" style="margin-bottom: 0;">
                            <input type="checkbox" id="terms" name="accept_policy" value="1" required>
                            <label for="terms" style="font-size: 13px; color: var(--bk-text);">I have reviewed my booking details and the cancellation policy above.</label>
                        </div>
                        <input type="hidden" id="discount_acknowledged" name="discount_acknowledged" value="1">
                        <input type="hidden" id="discount_quoted_total" name="discount_quoted_total" value="">
                        <input type="hidden" id="discount_regular_total" name="discount_regular_total" value="">
                    </div>

                    <div style="display: flex; gap: 14px; background: rgba(200,169,81,0.08); border: 1.5px solid rgba(200,169,81,0.28); border-radius: 12px; padding: 16px 20px; color: var(--bk-text); align-items: center; font-size: 13px;">
                        <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="color:var(--bk-gold); flex-shrink:0;"><rect x="1" y="4" width="22" height="16" rx="2" ry="2"/><line x1="1" y1="10" x2="23" y2="10"/></svg>
                        <div>
                            <div style="font-weight: 700; color: var(--bk-text); margin-bottom: 2px;">Payment at the front desk</div>
                            <div style="color: var(--bk-text-muted); font-size: 12.5px;">Online payments are unavailable in this copy. Please arrange payment with hotel staff.</div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Nav Buttons -->
            <div class="bk-nav-btns">
                <button type="button" class="btn-prev" id="btnPrev" onclick="changeStep(-1)">Back</button>
                <button type="button" class="btn-next" id="btnNext" onclick="changeStep(1)"><span id="nextStepLabel">Continue to guest details</span> <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="9 18 15 12 9 6"/></svg></button>
            </div>

        </div>

        <!-- RIGHT COLUMN: Sticky Summary -->
        <div class="summary-wrapper" id="summaryWrapper">
            <div class="summary-mobile-bar" id="summaryMobileBar">
                <button type="button" class="drawer-header" id="drawerHeader" aria-expanded="false" aria-controls="booking-summary-content">
                    <span class="drawer-handle" aria-hidden="true"></span>
                    <span class="stay-mobile-copy"><span class="drawer-header-title">Booking Summary</span><span id="mob-stay-summary">Choose your stay details</span><small id="summaryToggleHint">View details</small></span>
                    <span class="drawer-header-price" id="mob-total">₱0.00</span>
                </button>
                <button type="button" id="mobilePayBtn" class="mobile-pay-button"><span id="mobilePayText">Continue</span></button>
                <p id="checkoutMessage" class="checkout-message" role="status" aria-live="polite"></p>
            </div>

            <div class="summary-card" id="booking-summary-content">
                <?php 
                    $roomImg = $room['image'] ?? '';
                    $roomImgSrc = '../assets/img/hero_bg.png';
                    if (!empty($roomImg)) {
                        $roomImgSrc = (strpos($roomImg, 'http') === 0 || strpos($roomImg, '/') === 0) ? $roomImg : '../' . $roomImg;
                    }
                ?>
                <img src="<?= htmlspecialchars($roomImgSrc) ?>" alt="Room <?= htmlspecialchars($room['room_number'] ?? '') ?>" class="sum-img" onerror="this.src='../assets/img/hero_bg.png'">
                
                <?php 
                    $bkRevStmt = $pdo->prepare("SELECT COALESCE(AVG(rating),0) as avg_rating, COUNT(id) as rev_count FROM reserva_reviews WHERE room_id = ?");
                    $bkRevStmt->execute([$room['id']]);
                    $bkRev = $bkRevStmt->fetch(PDO::FETCH_ASSOC);
                    $bkAvgRating = floatval($bkRev['avg_rating'] ?? 0);
                    $bkRevCount = intval($bkRev['rev_count'] ?? 0);
                ?>
                <div class="invoice-section" style="margin-top: 16px; margin-bottom: 24px;">
                    <div style="font-family: var(--font-heading); font-size: 20px; font-weight: 700; color: var(--bk-text); margin-bottom: 4px;">Room <?= $room['room_number'] ?> <span style="font-size:14px; color:var(--bk-text-muted); font-weight:500;">(<?= $room['room_type'] ?>)</span></div>
                    <?php if ($bkRevCount > 0): ?>
                    <div style="display: flex; align-items: center; gap: 6px; font-size: 13px; color: var(--bk-gold); margin-bottom: 4px; font-weight: 600;">
                        <span>★ <?= number_format($bkAvgRating, 1) ?></span>
                        <span style="color: var(--bk-text-muted); font-weight: 400;">(<?= $bkRevCount ?> verified review<?= $bkRevCount === 1 ? '' : 's' ?>)</span>
                    </div>
                    <?php endif; ?>
                    <p style="font-size:14px;line-height:1.5">Complimentary breakfast for 2 included per room.</p>
                    <div id="summaryRoomRate" style="font-size: 14px; color: var(--bk-text-muted);">₱<?= number_format($room['price_per_night'], 2) ?> per night</div>
                </div>
                
                <h4 style="font-size: 13px; font-weight: 700; color: var(--bk-text); margin-bottom: 12px; letter-spacing: 0.5px;">PAYMENT SUMMARY</h4>

                <div class="invoice-row">
                    <span class="invoice-label" id="sum-price-math">Room Rate</span>
                    <span class="invoice-value" id="sum-subtotal">₱0.00</span>
                </div>
                <div class="invoice-row" id="sum-disc-amt-row" style="display:none; color:var(--bk-green);">
                    <span class="invoice-label" style="color:var(--bk-green);" id="sum-disc-label">Discount</span>
                    <span class="invoice-value" id="sum-disc-amt">-₱0.00</span>
                </div>
                <div class="invoice-row" id="sum-addon-amt-row" style="display:none;">
                    <span class="invoice-label" id="sum-addon-label">Add-ons Total</span>
                    <span class="invoice-value" id="sum-addon-total">₱0.00</span>
                </div>
                <div class="invoice-row" id="sum-net-subtotal-row" style="display:none; border-top: 1px dashed var(--bk-border); padding-top: 8px; margin-top: 8px;">
                    <span class="invoice-label" style="font-weight:600; color:var(--bk-text);">Net Subtotal</span>
                    <span class="invoice-value" id="sum-net-subtotal" style="font-weight:600; color:var(--bk-text);">₱0.00</span>
                </div>
                <div class="invoice-row" style="margin-top: 8px; border-bottom: 1px dashed var(--bk-border); padding-bottom: 16px; margin-bottom: 16px;">
                    <span class="invoice-label">Taxes & Fees (<?= TAX_RATE ?>%)</span>
                    <span class="invoice-value" id="sum-tax-amt">₱0.00</span>
                </div>

                <div class="sum-total-row" style="align-items: center; margin-bottom: 8px;">
                    <span class="sum-total-label" style="font-size: 18px;">Amount Due</span>
                    <span class="sum-total-val" id="sum-total" data-val="0" style="font-size: 38px; color: var(--bk-gold); letter-spacing: -1px;">₱0.00</span>
                </div>
                
                <div id="sum-dp" style="display:none; text-align:right; font-size:13px; color:var(--warning); font-weight:600; margin-top:4px; margin-bottom: 16px;">
                    Required Downpayment: <span id="sum-dp-amt">₱0.00</span>
                </div>

                <button type="submit" name="pay" id="submitBtn" class="btn-checkout-premium">
                    <span class="text" id="btn-text">
                        Pay Now
                    </span>
                    <div class="spinner"></div>
                </button>
                
                <div id="trustBadges" style="display:flex; flex-direction:column; align-items:center;">
                    <div style="display:flex;justify-content:center;align-items:center;gap:12px;margin-top:16px;">
                        <span style="font-size:10px;font-weight:600;color:var(--bk-text-muted);text-transform:uppercase;display:flex;align-items:center;gap:4px;">
                            <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3"><polyline points="20 6 9 17 4 12"/></svg> Instant Confirm
                        </span>
                        
                        <span style="font-size:10px;font-weight:600;color:var(--bk-text-muted);text-transform:uppercase;display:flex;align-items:center;gap:4px;">
                            <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/><path d="M9 12l2 2 4-4"/></svg> Pay at front desk
                        </span>
                        <span style="font-size:10px;font-weight:600;color:var(--bk-text-muted);text-transform:uppercase;display:flex;align-items:center;gap:4px;">
                            <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 10c0 7-9 13-9 13s-9-6-9-13a9 9 0 0 1 18 0z"/><circle cx="12" cy="10" r="3"/></svg> Free Cancel
                        </span>
                    </div>
                </div>

            </div>
        </div>
        
    </div>
</form>

<!-- Floating Help Button -->
<button class="btn-help" onclick="toggleHelp()">
    <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><path d="M9.09 9a3 3 0 0 1 5.83 1c0 2-3 3-3 3"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>
</button>

<!-- Slide-over Help Panel -->
<div class="help-overlay" id="helpOverlay" onclick="toggleHelp()"></div>
<div class="help-panel" id="helpPanel">
    <button class="help-close" onclick="toggleHelp()"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg></button>
    <h2 class="bk-title" style="font-size:24px; margin-bottom:32px;">Booking Guide</h2>
    
    <div class="help-step">
        <div class="help-step-icon"><svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="4" width="18" height="18" rx="2" ry="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg></div>
        <div class="help-step-text">
            <h4>Choose your stay</h4>
            <p>Choose check-in and check-out dates for an overnight stay. Hourly short stays are available at the front desk only. Bookings <?= ADVANCE_DAYS ?>+ days in advance require a <?= DEPOSIT_PERCENT_DISP ?>% downpayment.</p>
        </div>
    </div>
    <div class="help-step">
        <div class="help-step-icon"><svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg></div>
        <div class="help-step-text">
            <h4>Guest Information</h4>
            <p>Enter the primary guest details and total headcount for the room.</p>
        </div>
    </div>
    <div class="help-step">
        <div class="help-step-icon"><svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M20.59 13.41l-7.17 7.17a2 2 0 0 1-2.83 0L2 12V2h10l8.59 8.59a2 2 0 0 1 0 2.82z"/><line x1="7" y1="7" x2="7.01" y2="7"/></svg></div>
        <div class="help-step-text">
            <h4>Apply Discounts</h4>
            <p>Eligible for Senior or PWD rates? Select it here. ID required at check-in.</p>
        </div>
    </div>
    <div class="help-step">
        <div class="help-step-icon"><svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="16"/><line x1="8" y1="12" x2="16" y2="12"/></svg></div>
        <div class="help-step-text">
            <h4>Add-on Amenities</h4>
            <p>Enhance your stay with extra beds, breakfast, or airport transfers.</p>
        </div>
    </div>
    <div class="help-step">
        <div class="help-step-icon"><svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="9 11 12 14 22 4"/><path d="M21 12v7a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11"/></svg></div>
        <div class="help-step-text">
            <h4>Review & Payment</h4>
            <p>Confirm your details and arrange payment with the hotel front desk.</p>
        </div>
    </div>
</div>

<script>
// Logic
const pricePerNight = <?= $room['price_per_night'] ?>;
const discountRates = <?= json_encode(['none'=>0, 'senior'=>SENIOR_DISCOUNT, 'pwd'=>PWD_DISCOUNT, 'child'=>CHILD_DISCOUNT]) ?>;
const ADVANCE_DAYS = <?= ADVANCE_DAYS ?>;
let promoData = null;

let currentStep = 1;
const totalSteps = 5;

// Animation state
let oldTotal = 0;

function toggleHelp() {
    document.getElementById('helpOverlay').classList.toggle('active');
    document.getElementById('helpPanel').classList.toggle('active');
}

// Phone auto-format
document.getElementById('phone').addEventListener('input', function (e) {
    var x = e.target.value.replace(/\D/g, '').match(/(\d{0,4})(\d{0,3})(\d{0,4})/);
    e.target.value = !x[2] ? x[1] : x[1] + '-' + x[2] + (x[3] ? '-' + x[3] : '');
});

// Stepper Logic
function changeStep(dir) {
    if (dir === 1 && !validateStep(currentStep)) return;
    
    document.getElementById(`step-${currentStep}`).classList.remove('active');
    currentStep += dir;
    document.getElementById(`step-${currentStep}`).classList.add('active');
    
    updateProgressUI();
    try { updateSummary(); } catch(e) { console.error('Summary update error:', e); }
    window.scrollTo({top: 0, behavior: 'smooth'});
}

function goToStep(step) {
    if (step > currentStep && !validateStep(currentStep)) return;
    document.getElementById(`step-${currentStep}`).classList.remove('active');
    currentStep = step;
    document.getElementById(`step-${currentStep}`).classList.add('active');
    updateProgressUI();
    try { updateSummary(); } catch(e) { console.error('Summary update error:', e); }
    window.scrollTo({top: 0, behavior: 'smooth'});
}

function updateProgressUI() {
    for(let i=1; i<=totalSteps; i++) {
        const ind = document.getElementById(`ind-${i}`);
        const line = document.getElementById(`line-${i}`);
        if(i < currentStep) {
            ind.className = 'step-indicator completed';
            if(line) line.className = 'step-line active';
        } else if(i === currentStep) {
            ind.className = 'step-indicator active';
            if(line) line.className = 'step-line';
        } else {
            ind.className = 'step-indicator';
            if(line) line.className = 'step-line';
        }
    }
    
    document.getElementById('btnPrev').style.display = currentStep > 1 ? 'block' : 'none';
    
    const nextBtn = document.getElementById('btnNext');
    document.getElementById('nextStepLabel').textContent = ({1:'Continue to guest details',2:'Continue to discounts',3:'Continue to add-ons',4:'Review booking'})[currentStep] || 'Continue';
    const submitBtn = document.getElementById('submitBtn');
    const trustBadges = document.getElementById('trustBadges');
    window.bookingCheckout?.update();
    if (currentStep === totalSteps) {
        nextBtn.style.display = 'none';
        submitBtn.style.display = 'flex';
        if(trustBadges) trustBadges.style.display = 'flex';
    } else {
        nextBtn.style.display = 'flex';
        submitBtn.style.display = 'none';
        if(trustBadges) trustBadges.style.display = 'none';
    }

}

function validateStep(step) {
    let valid = true;
    if (step === 1) {
        const ci = document.getElementById('check_in').value;
        const co = document.getElementById('check_out').value;
        if(!ci || !co || !window.reservaStayValid) {
            document.getElementById('err-dates').style.display = 'block';
            valid = false;
        } else {
            document.getElementById('err-dates').style.display = 'none';
        }
    } else if (step === 2) {
        ['first_name', 'last_name', 'email', 'phone'].forEach(id => {
            const el = document.getElementById(id);
            if(!el.value) {
                el.classList.add('error');
                el.nextElementSibling.style.display = 'block';
                valid = false;
            } else {
                el.classList.remove('error');
                el.nextElementSibling.style.display = 'none';
            }
        });
    }
    if (step === 3 && ['senior','pwd','child'].includes(document.querySelector('input[name="discount_type"]:checked')?.value)) {
        valid = true;
        if (document.getElementById('discount-claim-error')) document.getElementById('discount-claim-error').hidden = true;
    }
    return valid;
}

// Addon Toggles
function toggleAddon(cb, id) {
    const qtyInput = document.getElementById('qty_' + id);
    if (!cb.checked) {
        if (qtyInput) qtyInput.value = 1;
    } else {
        if (qtyInput && qtyInput.dataset.unit === 'per guest') {
            const adults = parseInt(document.getElementById('adults')?.value || 1);
            const children = parseInt(document.getElementById('children')?.value || 0);
            const totalGuests = Math.max(1, adults + children);
            const maxVal = parseInt(qtyInput.getAttribute('data-max')) || 99;
            qtyInput.value = Math.min(totalGuests, maxVal);
        }
    }
    updateSummary();
}
function updateQty(id, delta) {
    const cb = document.querySelector(`input[name="addons[]"][value="${id}"]`);
    if (cb && cb.disabled) return;
    if (cb && !cb.checked) cb.checked = true;
    const input = document.getElementById('qty_' + id);
    if (!input) return;
    let val = parseInt(input.value) + delta;
    const maxVal = parseInt(input.getAttribute('data-max')) || 99;
    if (val < 1) val = 1;
    if (val > maxVal) val = maxVal;
    input.value = val;
    updateSummary();
}

// Guest details continue to update the existing booking summary.
document.addEventListener('DOMContentLoaded', function() {
    document.querySelectorAll('#first_name, #last_name, #email, #phone, #adults, #children, #special_requests, #discount_guest_name').forEach(el => el.addEventListener('input', updateSummary));
});

function animateValue(obj, start, end, duration) {
    const version = (obj.stayAnimationVersion || 0) + 1;
    obj.stayAnimationVersion = version;
    let startTimestamp = null;
    const step = (timestamp) => {
        if (obj.stayAnimationVersion !== version) return;
        if (!window.reservaStayValid) { obj.textContent = '—'; return; }
        if (!startTimestamp) startTimestamp = timestamp;
        const progress = Math.min((timestamp - startTimestamp) / duration, 1);
        const current = start + progress * (end - start);
        obj.innerHTML = '₱' + current.toLocaleString('en-PH', {minimumFractionDigits: 2, maximumFractionDigits: 2});
        if (progress < 1) {
            window.requestAnimationFrame(step);
        }
    };
    window.requestAnimationFrame(step);
}

function updateSummary() {
    const checkIn  = document.getElementById('check_in').value;
    const checkOut = document.getElementById('check_out').value;
    const discType = document.querySelector('input[name="discount_type"]:checked')?.value || 'none';
    const needsVerification = false;
    if (document.getElementById('discount-claim-fields')) document.getElementById('discount-claim-fields').style.display = 'none';
    if (document.getElementById('discount-acknowledgement')) document.getElementById('discount-acknowledgement').style.display = 'none';
    if (document.getElementById('discount_acknowledged')) {
        document.getElementById('discount_acknowledged').required = false;
        document.getElementById('discount_acknowledged').disabled = false;
        document.getElementById('discount_acknowledged').value = '1';
    }

    if (!checkIn || !checkOut || !window.reservaStayValid) return;

    const d1 = new Date(checkIn), d2 = new Date(checkOut);
    const nights = window.reservaStayQuote?.nights || Math.round((d2 - d1) / 86400000);
    const base = window.reservaStayQuote?.room_subtotal_snapshot ?? pricePerNight * nights;
    
    let discAmt = 0;
    discAmt = base * (discountRates[discType] || 0);
    const subtotal = base - discAmt;

    let addonTotal = 0;
    document.querySelectorAll('.addon-check:checked').forEach(cb => {
        const id = cb.value;
        const qtyInput = document.getElementById('qty_' + id);
        if (!qtyInput) return;
        const qty = parseInt(qtyInput.value) || 1;
        const price = parseFloat(qtyInput.dataset.price) || 0;
        const unit = (qtyInput.dataset.unit || '').toLowerCase();
        const isPerNight = unit.includes('night') || unit === 'per day';
        const mult = isPerNight ? nights : 1;
        addonTotal += price * qty * mult;
    });

    const preTaxTotal = subtotal + addonTotal;
    const taxRate = <?= TAX_RATE ?>;
    const taxAmount = preTaxTotal * (taxRate / 100);
    const total = preTaxTotal + taxAmount;

    const daysAhead = Math.round((d1 - new Date().setHours(0,0,0,0)) / 86400000);
    const isAdvance = daysAhead >= ADVANCE_DAYS;
    const dp = isAdvance ? Math.max(1, Math.round((total * <?= DOWNPAYMENT_RATE ?> + Number.EPSILON) * 100) / 100) : 0;

    const fmt = n => '₱' + n.toLocaleString('en-PH', {minimumFractionDigits: 2});
    const regularTotal = Math.round((base + addonTotal) * (1 + taxRate / 100) * 100) / 100;
    const quotedTotal = Math.round(total * 100) / 100;
    if (document.getElementById('discount_quoted_total')) document.getElementById('discount_quoted_total').value = quotedTotal.toFixed(2);
    if (document.getElementById('discount_regular_total')) document.getElementById('discount_regular_total').value = regularTotal.toFixed(2);
    if (document.getElementById('discount_acknowledged')) document.getElementById('discount_acknowledged').checked = true;

    // Stay Details
    const dCheckIn = new Date((window.reservaStayQuote?.starts_at || checkIn).replace(' ', 'T') + (window.reservaStayQuote ? '+08:00' : ''));
    const dCheckOut = new Date((window.reservaStayQuote?.ends_at || checkOut).replace(' ', 'T') + (window.reservaStayQuote ? '+08:00' : ''));
    
    const fmtDate = (d) => d.toLocaleString('en-US', {timeZone:'Asia/Manila', month:'short', day:'numeric', year:'numeric', hour:'numeric', minute:'2-digit'});
    const fmtDay = (d) => d.toLocaleDateString('en-US', {timeZone:'Asia/Manila',weekday:'short'});
    
    document.getElementById('inv-checkin').textContent = fmtDate(dCheckIn) + ` (${fmtDay(dCheckIn)})`;
    document.getElementById('inv-checkout').textContent = fmtDate(dCheckOut) + ` (${fmtDay(dCheckOut)})`;
    document.getElementById('inv-nights').textContent = window.reservaStayQuote?.label || nights + (nights>1?' Nights':' Night');
    const adults = document.getElementById('adults').value || 1;
    const children = document.getElementById('children').value || 0;
    document.getElementById('rev-guests').textContent = adults + ' Adults' + (children > 0 ? `, ${children} Children` : '');

    // Guest Info
    const fn = document.getElementById('first_name').value;
    const ln = document.getElementById('last_name').value;
    document.getElementById('rev-name').textContent = (fn || ln) ? `${fn} ${ln}` : '-';
    document.getElementById('rev-email').textContent = document.getElementById('email').value || '-';
    document.getElementById('rev-phone').textContent = document.getElementById('phone').value || '-';

    // Booking Details (Discount & Special Requests in Left Column)
    const discRow = document.getElementById('inv-discount-row');
    if (discAmt > 0) {
        discRow.style.display = 'flex';
        let discName = '';
        if(discType === 'promo') discName = 'Promo Code';
        else if(discType === 'senior') discName = 'Senior 20%';
        else if(discType === 'pwd') discName = 'PWD 20%';
        else if(discType === 'child') discName = 'Child 10%';
        document.getElementById('inv-discount-type').textContent = discName;
    } else {
        discRow.style.display = 'none';
    }

    const special = document.getElementById('special_requests').value;
    const specRow = document.getElementById('inv-special-row');
    if(special.trim() !== '') {
        specRow.style.display = 'flex';
        document.getElementById('inv-special').textContent = special;
    } else {
        specRow.style.display = 'none';
    }

    // Add-ons list
    const addonsContainer = document.getElementById('inv-addons-container');
    if (addonsContainer) {
        addonsContainer.innerHTML = '';
        if (addonTotal > 0) {
            document.querySelectorAll('.addon-check:checked').forEach(cb => {
                const id = cb.value;
                const qtyInput = document.getElementById('qty_' + id);
                if (!qtyInput) return;
                const name = qtyInput.dataset.name || qtyInput.closest('.addon-card')?.querySelector('.addon-name')?.childNodes[0]?.textContent?.trim() || 'Add-on';
                const qty = parseInt(qtyInput.value) || 1;
                const price = parseFloat(qtyInput.dataset.price) || 0;
                const unit = (qtyInput.dataset.unit || '').toLowerCase();
                const isPerNight = unit.includes('night') || unit === 'per day';
                const mult = isPerNight ? nights : 1;
                const itemSub = price * qty * mult;
                const unitLabel = qtyInput.dataset.unit ? ` (${qtyInput.dataset.unit})` : '';
                const nightLabel = (isPerNight && nights > 1) ? ` × ${nights} nts` : '';
                addonsContainer.innerHTML += `<div class="invoice-row"><span class="invoice-label">• ${name} ×${qty}${unitLabel}${nightLabel}</span><span class="invoice-value">${fmt(itemSub)}</span></div>`;
            });
        } else {
            addonsContainer.innerHTML = '<div class="invoice-row"><span class="invoice-label">None selected</span></div>';
        }
    }

    // Right Sidebar Math Breakdown
    document.getElementById('sum-price-math').textContent = document.getElementById('stay_type')?.value === 'short' ? window.reservaStayQuote.label + ' package' : `${nights} × ` + fmt(pricePerNight);
    document.getElementById('sum-subtotal').textContent = fmt(base);
    document.getElementById('summaryRoomRate').textContent = document.getElementById('stay_type')?.value === 'short' ? fmt(base) + ' / ' + window.reservaStayQuote.label + ' package' : fmt(pricePerNight) + ' per night';
    
    const sumDiscAmtRow = document.getElementById('sum-disc-amt-row');
    if (discAmt > 0) {
        sumDiscAmtRow.style.display = 'flex';
        let discName = '';
        if(discType === 'promo') discName = 'Promo Code';
        else if(discType === 'senior') discName = 'Senior';
        else if(discType === 'pwd') discName = 'PWD';
        else if(discType === 'child') discName = 'Child';
        document.getElementById('sum-disc-label').textContent = 'Discount (' + discName + ')';
        document.getElementById('sum-disc-amt').textContent = '-' + fmt(discAmt);
    } else {
        sumDiscAmtRow.style.display = 'none';
    }

    const sumAddonAmtRow = document.getElementById('sum-addon-amt-row');
    if (addonTotal > 0) {
        sumAddonAmtRow.style.display = 'flex';
        document.getElementById('sum-addon-total').textContent = fmt(addonTotal);
        if (document.getElementById('sum-addon-label')) {
            document.getElementById('sum-addon-label').textContent = 'Add-ons Total';
        }
    } else {
        sumAddonAmtRow.style.display = 'none';
    }

    const netSubtotalRow = document.getElementById('sum-net-subtotal-row');
    if (netSubtotalRow) {
        if (addonTotal > 0 || discAmt > 0) {
            netSubtotalRow.style.display = 'flex';
            document.getElementById('sum-net-subtotal').textContent = fmt(preTaxTotal);
        } else {
            netSubtotalRow.style.display = 'none';
        }
    }

    // Animate total
    document.getElementById('sum-tax-amt').textContent = fmt(taxAmount);
    const totalEl = document.getElementById('sum-total');
    animateValue(totalEl, oldTotal, total, 400);
    oldTotal = total;
    
    document.getElementById('mob-total').textContent = fmt(total);

    // Update Button CTA text
    let payNowAmount = total;
    document.getElementById('btn-text').innerText = 'Pay Now · ' + fmt(total);

    const notice = document.getElementById('advance-notice');
    const sumDp = document.getElementById('sum-dp');
    const paySection = document.getElementById('payment-options-section');
    const isPayFull = document.getElementById('pay_full') ? document.getElementById('pay_full').checked : false;

    if(isAdvance) {
        if(notice) notice.style.display = 'flex';
        if(paySection) paySection.style.display = 'block';
        if(document.getElementById('dp-amount')) document.getElementById('dp-amount').textContent = fmt(dp);
        if(document.getElementById('sum-dp-amt')) document.getElementById('sum-dp-amt').textContent = fmt(dp);
        if (isPayFull) {
            if(sumDp) sumDp.style.display = 'none';
        } else {
            if(sumDp) sumDp.style.display = 'block';
            payNowAmount = dp;
            document.getElementById('btn-text').innerText = 'Pay Now · ' + fmt(dp);
        }
    } else {
        if(notice) notice.style.display = 'none';
        if(sumDp) sumDp.style.display = 'none';
        if(paySection) paySection.style.display = 'none';
    }
    window.bookingCheckout?.setDue(payNowAmount);
}


</script>
</body>
</html>
