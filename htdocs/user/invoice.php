<?php
require_once '../config/db.php';
require_once '../includes/auth.php';
require_once '../includes/discount_verification.php';
require_once '../includes/stays.php';

// In test mode or PayMongo redirect, reservation ID comes from URL or session
$resId = intval($_GET['id'] ?? $_SESSION['pending_reservation_id'] ?? 0);
$token = is_string($_GET['token'] ?? null) ? $_GET['token'] : '';
$isPngDownload = ($_GET['download_png'] ?? '') === '1';
if ($isPngDownload) require_once __DIR__ . '/../includes/receipt_download.php';

$isTokenAuthorized = false;
$authorizedUserId = 0;
if ($resId > 0 && !empty($token)) {
    $tokenSecret = APP_SECRET;
    $stmtDate = $pdo->prepare("SELECT created_at, user_id FROM reserva_reservations WHERE id = ?");
    $stmtDate->execute([$resId]);
    $resRow = $stmtDate->fetch();
    if ($resRow) {
        $expectedToken = substr(hash('sha256', $resId . ($resRow['created_at'] ?? '') . $tokenSecret), 0, 32);
        if (hash_equals($expectedToken, $token)) {
            $isTokenAuthorized = true;
            $authorizedUserId = intval($resRow['user_id']);
        }
    }
}

if (!$isTokenAuthorized) {
    if ($isPngDownload && !isLoggedIn()) {
        receiptDownloadError(401, 'Please sign in to download your receipt, or use the receipt link in your confirmation email.', '../login.php', 'Sign in');
        exit;
    }
    requireLogin();
    $userId = $_SESSION['user_id'];
} else {
    $userId = $authorizedUserId;
}

if (!$resId && !empty($_SESSION['user_id'])) {
    // If not in URL or session, lookup current user's latest booking
    $latestStmt = $pdo->prepare("SELECT id FROM reserva_reservations WHERE user_id = ? ORDER BY id DESC LIMIT 1");
    $latestStmt->execute([$_SESSION['user_id']]);
    $resId = intval($latestStmt->fetchColumn());
}
if (!$resId) {
    if ($isPngDownload) receiptDownloadError(404, 'This receipt could not be found for your account.', 'dashboard', 'My bookings');
    else header('Location: dashboard.php');
    exit;
}

// Get reservation details
$res = $pdo->prepare("
    SELECT r.*, u.name, u.email, u.phone, rm.room_number, rm.room_type, rm.image, rm.price_per_night, rm.floor
    FROM reserva_reservations r
    JOIN reserva_users u ON r.user_id = u.id
    JOIN reserva_rooms rm ON r.room_id = rm.id
    WHERE r.id = ? AND r.user_id = ?
");
$res->execute([$resId, $userId]);
$res = $res->fetch();

if (!$res) {
    if ($isPngDownload) receiptDownloadError(404, 'This receipt could not be found for your account.', 'dashboard', 'My bookings');
    else header('Location: dashboard.php');
    exit;
}

// Authorize ownership before generating any receipt. Downloads never settle payments,
// update profiles, resend email, or enter the printable confirmation-page handler.
if ($isPngDownload) {
    $viewUrl = 'invoice?id=' . $resId . ($isTokenAuthorized ? '&token=' . rawurlencode($token) : '');
    sendReceiptPng($pdo, $resId, $viewUrl);
    exit;
}

// Support updating guest email directly from receipt page
$customEmail = trim($_POST['custom_email'] ?? '');
if (!empty($customEmail) && filter_var($customEmail, FILTER_VALIDATE_EMAIL)) {
    try {
        $pdo->prepare("UPDATE reserva_users SET email = ? WHERE id = ?")->execute([$customEmail, $res['user_id']]);
        $res['email'] = $customEmail;
    } catch (\Throwable $e) {}
}

require_once '../includes/stay_payment_return.php';
require_once '../includes/guest_payment_status.php';
require_once '../includes/amenities.php';

// 3. ZERO DELAY NOTIFICATIONS: Ensure notifications exist for both User and Admin
try {
    $paidAmountVal = discountPaid($pdo, (int)$resId);
    $formattedPayAmt = number_format($paidAmountVal > 0 ? $paidAmountVal : (float)$res['total_amount'], 2);
    $userMsg = "Your payment of ₱{$formattedPayAmt} has been confirmed for Reservation #{$resId}! You can view your invoice and download your official receipt now.";
    $adminMsg = "Payment of ₱{$formattedPayAmt} verified for Room {$res['room_number']} (Reservation #{$resId}) from {$res['name']}.";

    // User Notification
    $chkUserNotif = $pdo->prepare("SELECT id FROM reserva_notifications WHERE reservation_id = ? AND category = 'payments' AND target_role = 'user' LIMIT 1");
    $chkUserNotif->execute([$resId]);
    if (!$chkUserNotif->fetchColumn()) {
        $pdo->prepare("
            INSERT INTO reserva_notifications 
            (user_id, target_role, reservation_id, category, title, message, action_url, action_label, priority, sent_at, is_read) 
            VALUES (?, 'user', ?, 'payments', 'Payment Confirmed', ?, ?, 'Download Receipt', 'high', NOW(), 0)
        ")->execute([$res['user_id'], $resId, $userMsg, 'invoice.php?id=' . $resId]);
    }

    // Admin Notification
    $chkAdminNotif = $pdo->prepare("SELECT id FROM reserva_notifications WHERE reservation_id = ? AND category = 'payments' AND target_role = 'admin' LIMIT 1");
    $chkAdminNotif->execute([$resId]);
    if (!$chkAdminNotif->fetchColumn()) {
        $pdo->prepare("
            INSERT INTO reserva_notifications 
            (target_role, reservation_id, category, title, message, room_number, guest_name, priority, action_url, action_label, sent_at, is_read) 
            VALUES ('admin', ?, 'payments', 'New Payment Confirmed', ?, ?, ?, 'high', 'reservations.php', 'View Reservation', NOW(), 0)
        ")->execute([$resId, $adminMsg, 'RM ' . $res['room_number'], $res['name']]);
    }
} catch (\Throwable $notifEx) {
    error_log("Payment notification error: " . $notifEx->getMessage());
}

// 4. INSTANT RECEIPT EMAIL DISPATCH
$emailStatus = null; // 'success', 'failed', 'already_sent'
$emailStatusMsg = '';
$emailSessionKey = 'email_sent_res_' . $resId;
$isResendReq = isset($_GET['resend_email']) || isset($_POST['resend_email']);

if (file_exists('../vendor/autoload.php')) {
    require_once '../includes/mailer.php';
    
    // Check if specifically logged as emailed in database
    $chkEmailSent = $pdo->prepare("SELECT id FROM reserva_notifications WHERE reservation_id = ? AND type = 'email_receipt_sent' LIMIT 1");
    $chkEmailSent->execute([$resId]);
    $alreadyEmailed = (bool)$chkEmailSent->fetchColumn();

    if ((!$alreadyEmailed && empty($_SESSION[$emailSessionKey])) || $isResendReq) {
        try {
            $sent = sendBookingConfirmation($pdo, $resId);
            if ($sent) {
                $_SESSION[$emailSessionKey] = true;
                $emailStatus = 'success';
                $emailStatusMsg = "Official payment receipt & booking confirmation sent to " . htmlspecialchars($res['email']) . "!";
                $pdo->prepare("INSERT INTO reserva_notifications (user_id, target_role, reservation_id, message, type, sent_at) VALUES (?, 'user', ?, ?, 'email_receipt_sent', NOW())")
                    ->execute([$res['user_id'], $resId, "Official payment receipt email sent to " . $res['email']]);
            } else {
                $emailStatus = 'failed';
                $emailStatusMsg = "Could not send email to " . htmlspecialchars($res['email']) . ". Please check if the email is valid, or click 'Resend Receipt' below.";
            }
        } catch (\Throwable $mailEx) {
            $emailStatus = 'failed';
            $emailStatusMsg = "Email error: " . htmlspecialchars($mailEx->getMessage());
            error_log("Payment success email error: " . $mailEx->getMessage());
            @file_put_contents(__DIR__ . '/../logs/mail_error.log', date('Y-m-d H:i:s') . ' [ERROR] ' . $mailEx->getMessage() . "\n", FILE_APPEND);
        }
    } else {
        $emailStatus = 'already_sent';
        $emailStatusMsg = "Receipt has been sent to " . htmlspecialchars($res['email']) . ". Check your inbox or spam folder.";
    }
}

if (!in_array($res['status'], ['confirmed','checked_in','completed'], true)) { 
    header('Location: dashboard.php'); 
    exit; 
}
$discountClaim = discountClaim($pdo, (int)$resId);
$paidAmount = discountPaid($pdo, (int)$resId);
if ($discountClaim) $res['price_per_night'] = $discountClaim['room_subtotal'] / max(1, (new DateTime($res['check_out']))->diff(new DateTime($res['check_in']))->days);

// Get Add-ons
$addons = $pdo->prepare("
    SELECT a.name, ra.quantity, ra.subtotal 
    FROM reserva_reservation_addons ra 
    JOIN reserva_addons a ON ra.addon_id = a.id 
    WHERE ra.reservation_id = ?
");
$addons->execute([$resId]);
$addon_list = array_merge($addons->fetchAll(),amenityBilledRows($pdo,(int)$resId));

// Get Payment Method
$payment = $pdo->prepare("SELECT payment_method FROM reserva_payments WHERE reservation_id = ? ORDER BY payment_date DESC LIMIT 1");
$payment->execute([$resId]);
$pay_info = $payment->fetch();
$payment_method = $pay_info ? $pay_info['payment_method'] : 'Awaiting payment';

unset($_SESSION['booking']);
if ((int)($_SESSION['pending_reservation_id'] ?? 0) === (int)$resId) {
    unset($_SESSION['pending_reservation_id'], $_SESSION['checkout_id']);
}
$nights = (new DateTime($res['check_out']))->diff(new DateTime($res['check_in']))->days ?: 1;
$guestFirstName = htmlspecialchars(explode(' ', trim($res['name']))[0] ?? 'Guest');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <?php require_once __DIR__ . '/../includes/favicon.php'; echo reservaFaviconLinks('../'); ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Reservation Confirmed — RESERVA</title>
    <!-- Favicon / Browser Tab Icon -->
    <link rel="stylesheet" href="../assets/css/style.css">
    <style>
        :root {
            --bk-surface: #FFFFFF;
            --bk-border: #E5E7EB;
            --bk-purple: #7C3AED;
            --bk-gold: #C8A951;
            --bk-gold-hover: #B38F38;
            --bk-text: #0F172A;
            --bk-text-muted: #64748B;
            --bk-success: #059669;
            --bk-success-bg: rgba(16, 185, 129, 0.08);
            --bk-card-shadow: 0 10px 30px -5px rgba(0, 0, 0, 0.04), 0 4px 10px -2px rgba(0, 0, 0, 0.02);
        }

        [data-theme="dark"] {
            --bk-surface: #120924;
            --bk-border: rgba(255, 255, 255, 0.08);
            --bk-text: #F8FAFC;
            --bk-text-muted: #94A3B8;
            --bk-card-shadow: 0 12px 36px rgba(0, 0, 0, 0.35);
        }

        body.app-page {
            font-family: 'Inter', sans-serif;
            color: var(--bk-text);
            margin: 0;
            padding: 0;
        }

        .conf-navbar {
            background: rgba(255, 255, 255, 0.85);
            backdrop-filter: blur(12px);
            -webkit-backdrop-filter: blur(12px);
            border-bottom: 1px solid rgba(226, 232, 240, 0.65);
            position: sticky;
            top: 0;
            z-index: 50;
            transition: background-color 0.2s;
        }
        [data-theme="dark"] .conf-navbar {
            background: rgba(10, 6, 20, 0.85);
            border-bottom-color: rgba(255, 255, 255, 0.06);
        }

        /* Hero Header */
        .conf-hero {
            text-align: center;
            margin-bottom: 28px;
            animation: confFadeIn 0.5s ease;
        }

        .conf-check-wrap {
            display: flex;
            justify-content: center;
            align-items: center;
            margin-bottom: 14px;
        }

        .conf-check-circle {
            width: 58px;
            height: 58px;
            border-radius: 50%;
            background: linear-gradient(135deg, #10B981, #059669);
            display: flex;
            align-items: center;
            justify-content: center;
            box-shadow: 0 8px 24px rgba(16, 185, 129, 0.32);
            position: relative;
            animation: confCheckPop 0.5s cubic-bezier(0.175, 0.885, 0.32, 1.275) forwards;
        }

        .conf-check-circle::after {
            content: '';
            position: absolute;
            inset: -5px;
            border-radius: 50%;
            border: 2px solid rgba(16, 185, 129, 0.25);
            animation: confPulseRing 2s infinite ease-out 0.5s;
        }

        @keyframes confCheckPop {
            0% { transform: scale(0); opacity: 0; }
            70% { transform: scale(1.1); opacity: 1; }
            100% { transform: scale(1); opacity: 1; }
        }

        @keyframes confPulseRing {
            0% { transform: scale(0.96); opacity: 0.8; }
            50% { transform: scale(1.15); opacity: 0; }
            100% { transform: scale(0.96); opacity: 0; }
        }

        .checkmark-svg {
            width: 30px;
            height: 30px;
        }

        .checkmark-path {
            stroke-dasharray: 40;
            stroke-dashoffset: 40;
            stroke: #FFFFFF;
            stroke-width: 3.5;
            stroke-linecap: round;
            stroke-linejoin: round;
            fill: none;
            animation: confDrawCheck 0.4s cubic-bezier(0.65, 0, 0.45, 1) 0.25s forwards;
        }

        @keyframes confDrawCheck {
            100% { stroke-dashoffset: 0; }
        }

        .conf-badge-wrap {
            margin-bottom: 8px;
        }

        .conf-badge {
            display: inline-flex;
            align-items: center;
            gap: 5px;
            background: var(--bk-success-bg);
            color: var(--bk-success);
            padding: 3px 12px;
            border-radius: 99px;
            font-weight: 700;
            font-size: 11.5px;
            text-transform: uppercase;
            letter-spacing: 0.6px;
            border: 1px solid rgba(16, 185, 129, 0.22);
        }

        .conf-title {
            font-size: 30px;
            font-weight: 700;
            color: var(--bk-text);
            margin: 0 0 6px 0;
            font-family: 'Playfair Display', Georgia, serif;
            letter-spacing: -0.3px;
            line-height: 1.2;
        }

        .conf-subtitle {
            color: var(--bk-text-muted);
            font-size: 15px;
            max-width: 520px;
            margin: 0 auto 10px auto;
            line-height: 1.4;
        }

        .conf-email-line {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            font-size: 12.5px;
            color: var(--bk-text-muted);
            background: rgba(255, 255, 255, 0.6);
            border: 1px solid rgba(226, 232, 240, 0.6);
            padding: 4px 14px;
            border-radius: 99px;
        }
        [data-theme="dark"] .conf-email-line {
            background: rgba(255, 255, 255, 0.04);
            border-color: rgba(255, 255, 255, 0.08);
        }
        .conf-email-line svg {
            color: var(--bk-purple);
            flex-shrink: 0;
        }
        .conf-email-line strong {
            color: var(--bk-text);
        }

        /* 2-Column Grid Layout */
        .conf-grid {
            display: grid;
            grid-template-columns: 1fr 390px;
            gap: 28px;
            align-items: start;
            animation: confFadeIn 0.7s ease;
        }
        @media (max-width: 960px) {
            .conf-grid { grid-template-columns: 1fr; }
        }

        /* Cards */
        .conf-card {
            background: var(--bk-surface);
            border: 1px solid var(--bk-border);
            border-radius: 16px;
            padding: 28px;
            margin-bottom: 22px;
            box-shadow: var(--bk-card-shadow);
            position: relative;
        }

        .conf-card-header {
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding-bottom: 14px;
            margin-bottom: 18px;
            border-bottom: 1px solid var(--bk-border);
        }

        .conf-section-title {
            font-size: 13.5px;
            font-weight: 700;
            color: var(--bk-text);
            letter-spacing: 0.6px;
            text-transform: uppercase;
            margin: 0;
        }

        .booking-id-tag {
            font-family: 'SF Mono', Monaco, Consolas, monospace;
            font-size: 12px;
            font-weight: 700;
            color: var(--bk-purple);
            background: rgba(124, 58, 237, 0.08);
            border: 1px solid rgba(124, 58, 237, 0.2);
            padding: 3px 9px;
            border-radius: 6px;
            letter-spacing: 0.3px;
        }

        /* Key-Value Details Rows */
        .conf-table {
            display: flex;
            flex-direction: column;
            gap: 12px;
        }

        .conf-row {
            display: flex;
            justify-content: space-between;
            align-items: center;
            font-size: 13.5px;
            padding-bottom: 10px;
            border-bottom: 1px dashed rgba(226, 232, 240, 0.6);
        }
        [data-theme="dark"] .conf-row {
            border-bottom-color: rgba(255, 255, 255, 0.05);
        }
        .conf-row:last-child {
            border-bottom: none;
            padding-bottom: 0;
        }

        .conf-label {
            color: var(--bk-text-muted);
            font-weight: 500;
        }

        .conf-val {
            font-weight: 600;
            color: var(--bk-text);
            text-align: right;
        }

        .conf-val.font-mono {
            font-family: 'SF Mono', Monaco, Consolas, monospace;
            font-size: 13px;
        }

        .conf-time-sub {
            font-size: 12px;
            color: var(--bk-text-muted);
            font-weight: 500;
        }

        .conf-status-tag {
            display: inline-flex;
            align-items: center;
            gap: 5px;
            font-size: 12px;
            font-weight: 600;
            color: var(--bk-success);
            background: var(--bk-success-bg);
            padding: 2px 8px;
            border-radius: 99px;
        }

        .conf-status-tag .status-dot {
            width: 6px;
            height: 6px;
            border-radius: 50%;
            background: var(--bk-success);
        }

        /* Numbered Next Steps */
        .next-steps-list {
            display: flex;
            flex-direction: column;
            gap: 16px;
            margin-top: 6px;
        }

        .next-step-item {
            display: flex;
            align-items: flex-start;
            gap: 14px;
        }

        .next-step-badge {
            width: 26px;
            height: 26px;
            border-radius: 50%;
            background: rgba(200, 169, 81, 0.14);
            color: var(--bk-gold-hover);
            font-weight: 700;
            font-size: 12px;
            display: flex;
            align-items: center;
            justify-content: center;
            flex-shrink: 0;
            margin-top: 1px;
            border: 1px solid rgba(200, 169, 81, 0.25);
        }

        .next-step-body {
            flex: 1;
        }

        .next-step-title {
            margin: 0 0 3px 0;
            font-size: 13.5px;
            font-weight: 700;
            color: var(--bk-text);
        }

        .next-step-desc {
            margin: 0;
            font-size: 13px;
            color: var(--bk-text-muted);
            line-height: 1.45;
        }

        .conf-inline-link {
            color: var(--bk-purple);
            font-weight: 600;
            text-decoration: none;
        }
        .conf-inline-link:hover {
            text-decoration: underline;
        }

        .conf-notice-callout {
            display: flex;
            align-items: flex-start;
            gap: 10px;
            background: rgba(245, 158, 11, 0.08);
            border: 1px solid rgba(245, 158, 11, 0.25);
            border-radius: 10px;
            padding: 12px 14px;
            margin-top: 16px;
            font-size: 12.5px;
            color: #92400E;
            line-height: 1.4;
        }
        [data-theme="dark"] .conf-notice-callout {
            background: rgba(245, 158, 11, 0.12);
            color: #FBBF24;
            border-color: rgba(245, 158, 11, 0.25);
        }
        .conf-notice-callout svg {
            color: #D97706;
            flex-shrink: 0;
            margin-top: 1px;
        }

        /* Action Buttons */
        .conf-action-row {
            display: flex;
            margin-top: 4px;
            width: 100%;
        }

        .conf-btn-primary {
            width: 100%;
            height: 48px;
            box-sizing: border-box;
            border-radius: 12px;
            background: linear-gradient(135deg, #7C3AED 0%, #6D28D9 100%);
            color: #FFFFFF !important;
            font-weight: 600;
            font-size: 15px;
            text-decoration: none;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            border: none;
            cursor: pointer;
            box-shadow: 0 4px 16px rgba(124, 58, 237, 0.28);
            transition: all 0.2s ease;
        }
        .conf-btn-primary:hover {
            transform: translateY(-1px);
            box-shadow: 0 6px 20px rgba(124, 58, 237, 0.36);
        }

        /* Right Column Sticky Card */
        .conf-side-card {
            padding: 0;
            overflow: hidden;
            position: sticky;
            top: 90px;
        }

        .conf-room-media {
            position: relative;
            width: 100%;
            height: 190px;
            overflow: hidden;
            background: #0F172A;
        }
        .conf-room-media img {
            width: 100%;
            height: 100%;
            object-fit: cover;
            transition: transform 0.4s ease;
        }
        .conf-side-card:hover .conf-room-media img {
            transform: scale(1.03);
        }
        .conf-room-overlay {
            position: absolute;
            bottom: 12px;
            left: 14px;
            z-index: 2;
        }
        .conf-room-type-tag {
            background: rgba(15, 23, 42, 0.75);
            backdrop-filter: blur(8px);
            color: #FFFFFF;
            padding: 4px 10px;
            border-radius: 6px;
            font-size: 11.5px;
            font-weight: 600;
            letter-spacing: 0.2px;
        }

        .conf-room-caption {
            padding: 14px 24px 12px;
            border-bottom: 1px solid var(--bk-border);
            background: rgba(0, 0, 0, 0.01);
        }
        .room-caption-title {
            font-size: 15px;
            font-weight: 700;
            color: var(--bk-text);
            line-height: 1.3;
        }
        .room-caption-sub {
            font-size: 12px;
            color: var(--bk-text-muted);
            margin-top: 2px;
            font-weight: 500;
        }

        .conf-summary-body {
            padding: 22px 24px 24px;
        }

        /* Simplified Senior / Special Discount Warning */
        .conf-discount-warning {
            background: rgba(245, 158, 11, 0.06);
            border: 1px solid rgba(245, 158, 11, 0.25);
            border-radius: 10px;
            padding: 12px 14px;
            margin-bottom: 18px;
        }
        [data-theme="dark"] .conf-discount-warning {
            background: rgba(245, 158, 11, 0.1);
            border-color: rgba(245, 158, 11, 0.2);
        }
        .disc-warning-title {
            display: flex;
            align-items: center;
            gap: 6px;
            font-size: 12.5px;
            font-weight: 700;
            color: #B45309;
            margin-bottom: 4px;
        }
        [data-theme="dark"] .disc-warning-title { color: #FBBF24; }
        .disc-warning-title svg { flex-shrink: 0; }
        .disc-warning-desc {
            font-size: 12px;
            color: #78350F;
            line-height: 1.45;
            margin: 0;
        }
        [data-theme="dark"] .disc-warning-desc { color: #FDE68A; }

        .disc-terms-accordion {
            margin-top: 8px;
            border-top: 1px dashed rgba(245, 158, 11, 0.2);
            padding-top: 6px;
        }
        .disc-terms-accordion summary {
            font-size: 11.5px;
            font-weight: 600;
            color: #B45309;
            cursor: pointer;
            user-select: none;
            transition: color 0.15s;
        }
        [data-theme="dark"] .disc-terms-accordion summary { color: #FBBF24; }
        .disc-terms-accordion summary:hover { text-decoration: underline; }
        .disc-terms-content {
            font-size: 11px;
            color: var(--bk-text-muted);
            line-height: 1.4;
            margin-top: 6px;
            padding: 6px 8px;
            background: rgba(0,0,0,0.02);
            border-radius: 6px;
        }

        /* Payment Breakdown Lines */
        .conf-pay-breakdown {
            display: flex;
            flex-direction: column;
            gap: 8px;
            margin-bottom: 18px;
        }

        .conf-pay-row {
            display: flex;
            justify-content: space-between;
            align-items: center;
            font-size: 13.5px;
        }

        .conf-pay-row .pay-label {
            color: var(--bk-text-muted);
            font-weight: 500;
        }
        .conf-pay-row .pay-val {
            font-weight: 600;
            color: var(--bk-text);
        }

        .conf-pay-row.discount-row {
            color: #059669;
        }
        .conf-pay-row.discount-row .pay-label,
        .conf-pay-row.discount-row .pay-val {
            color: #059669;
            font-weight: 600;
        }

        .conf-pay-subrow {
            font-size: 11.5px;
            color: var(--bk-text-muted);
            margin-top: -4px;
            margin-bottom: 4px;
            display: flex;
            justify-content: space-between;
            align-items: center;
        }
        .conf-pay-subrow .pay-subval {
            font-weight: 600;
        }

        .conf-pay-row.addon-header-row {
            margin-top: 4px;
        }
        .conf-pay-row.addon-header-row .pay-label {
            font-weight: 600;
            color: var(--bk-text);
            font-size: 13px;
        }

        .conf-pay-row.taxes-row {
            border-top: 1px dashed var(--bk-border);
            padding-top: 10px;
            margin-top: 4px;
        }

        /* Highlighted Total Paid Surface */
        .conf-total-paid-card {
            background: linear-gradient(135deg, rgba(200, 169, 81, 0.09) 0%, rgba(200, 169, 81, 0.02) 100%);
            border: 1px solid rgba(200, 169, 81, 0.3);
            border-radius: 12px;
            padding: 16px 18px;
            margin: 18px 0 16px;
        }
        [data-theme="dark"] .conf-total-paid-card {
            background: rgba(200, 169, 81, 0.08);
            border-color: rgba(200, 169, 81, 0.22);
        }

        .total-paid-top {
            display: flex;
            align-items: baseline;
            justify-content: space-between;
            gap: 8px;
        }

        .total-paid-heading {
            font-size: 12px;
            font-weight: 700;
            color: #8C6D23;
            letter-spacing: 0.6px;
            text-transform: uppercase;
        }
        [data-theme="dark"] .total-paid-heading { color: #EAB308; }

        .total-paid-num {
            font-size: 26px;
            font-weight: 800;
            color: var(--bk-gold-hover);
            letter-spacing: -0.5px;
            font-family: 'Playfair Display', Georgia, serif;
        }
        [data-theme="dark"] .total-paid-num { color: #F59E0B; }

        .total-paid-bottom {
            margin-top: 6px;
            padding-top: 6px;
            border-top: 1px solid rgba(200, 169, 81, 0.18);
            display: flex;
            align-items: center;
            justify-content: space-between;
        }

        .bal-pill {
            font-size: 12px;
            font-weight: 600;
        }
        .bal-pill.bal-zero {
            color: #059669;
            display: inline-flex;
            align-items: center;
            gap: 4px;
        }
        .bal-pill.bal-due {
            color: #D97706;
            font-weight: 700;
        }

        /* Trust Strip */
        .conf-trust-bar {
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 16px;
            margin-top: 16px;
            padding: 8px 0;
            flex-wrap: wrap;
        }

        .trust-pill {
            display: inline-flex;
            align-items: center;
            gap: 4px;
            font-size: 11px;
            font-weight: 600;
            color: var(--bk-text-muted);
            text-transform: uppercase;
            letter-spacing: 0.4px;
        }
        .trust-pill svg {
            color: var(--bk-success);
        }

        /* Secondary Button */
        .conf-browse-more-wrap {
            margin-top: 14px;
        }

        .conf-btn-outline {
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 6px;
            height: 42px;
            border-radius: 10px;
            border: 1px solid var(--bk-border);
            background: var(--bk-surface);
            color: var(--bk-text);
            font-size: 13px;
            font-weight: 600;
            text-decoration: none;
            width: 100%;
            transition: all 0.18s ease;
        }
        .conf-btn-outline:hover {
            border-color: var(--bk-gold);
            color: var(--bk-gold-hover);
            background: rgba(200, 169, 81, 0.04);
        }

        @keyframes confFadeIn {
            from { opacity: 0; transform: translateY(14px); }
            to { opacity: 1; transform: translateY(0); }
        }

        /* Print Mode */
        @media print {
            .conf-navbar,
            .conf-action-row,
            .conf-browse-more-wrap,
            .disc-terms-accordion summary {
                display: none !important;
            }
            body, .reserva-luxury-background {
                background: #FFFFFF !important;
            }
            .reserva-luxury-background::before,
            .reserva-luxury-background::after {
                display: none !important;
            }
            .conf-grid {
                display: block !important;
            }
            .conf-card {
                box-shadow: none !important;
                border: 1px solid #CBD5E1 !important;
                padding: 20px !important;
                margin-bottom: 20px !important;
            }
            .conf-side-card {
                position: static !important;
            }
            .disc-terms-accordion {
                display: block !important;
            }
            .disc-terms-content {
                display: block !important;
            }
        }
    </style>
</head>
<body class="app-page reserva-luxury-background">

<!-- Luxury Header / Navbar -->
<nav class="navbar conf-navbar">
    <a class="navbar-brand" href="../index.php">
        <img src="../assets/img/logo.png" alt="RESERVA" class="navbar-logo">
        RESERVA
    </a>
    <div class="nav-links">
        <a href="dashboard.php" style="font-weight: 600; font-size: 13.5px; color: var(--bk-text);">My Bookings</a>
    </div>
</nav>

<div class="container section" style="max-width: 1080px; padding-top: 24px; padding-bottom: 60px;">
    
    <!-- Top Hero Section (Tighter vertical gap, clean focal point) -->
    <div class="conf-hero">
        <div class="conf-check-wrap">
            <div class="conf-check-circle">
                <svg class="checkmark-svg" viewBox="0 0 24 24">
                    <path class="checkmark-path" d="M20 6L9 17l-5-5"/>
                </svg>
            </div>
        </div>
        <div class="conf-badge-wrap">
            <span class="conf-badge">
                <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.8"><polyline points="20 6 9 17 4 12"/></svg>
                Confirmed
            </span>
        </div>
        <h1 class="conf-title">Reservation Confirmed!</h1>
        <p class="conf-subtitle">
            Thank you, <?= $guestFirstName ?>. Your booking is secured.
        </p>
        <div class="conf-email-line" style="display:flex; flex-direction:column; align-items:center; gap:8px;">
            <div style="display:flex; align-items:center; gap:6px;">
                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M4 4h16c1.1 0 2 .9 2 2v12c0 1.1-.9 2-2 2H4c-1.1 0-2-.9-2-2V6c0-1.1.9-2 2-2z"/><polyline points="22,6 12,13 2,6"/></svg>
                <span>Official receipt dispatched to: <strong style="color:var(--bk-text);"><?= htmlspecialchars($res['email']) ?></strong></span>
            </div>
            
            <form method="POST" action="payment_success?id=<?= $resId ?>" style="display:flex; align-items:center; gap:8px; margin-top:4px; flex-wrap:wrap; justify-content:center;">
                <input type="hidden" name="resend_email" value="1">
                <input type="email" name="custom_email" value="<?= htmlspecialchars($res['email']) ?>" placeholder="Recipient Email" style="padding:6px 12px; border-radius:8px; border:1px solid var(--bk-border); font-size:12.5px; width:220px; background:var(--bk-surface); color:var(--bk-text);" required>
                <button type="submit" style="background:#7C3AED; color:#fff; border:none; border-radius:8px; padding:6px 14px; font-size:12.5px; font-weight:600; cursor:pointer;">
                    📧 Send / Resend Receipt
                </button>
            </form>
        </div>

        <?php if (!empty($emailStatusMsg)): ?>
        <div style="max-width:540px; margin:12px auto 0 auto; background:<?= $emailStatus === 'failed' ? 'rgba(239,68,68,0.1)' : 'rgba(16,185,129,0.1)' ?>; border:1px solid <?= $emailStatus === 'failed' ? 'rgba(239,68,68,0.3)' : 'rgba(16,185,129,0.3)' ?>; border-radius:10px; padding:10px 16px; font-size:13px; color:<?= $emailStatus === 'failed' ? '#DC2626' : '#059669' ?>; font-weight:600; text-align:center;">
            <?= $emailStatus === 'failed' ? '⚠️' : '✓' ?> <?= $emailStatusMsg ?>
        </div>
        <?php endif; ?>
    </div>

    <!-- Main Content 2-Column Grid -->
    <div class="conf-grid">
        
        <!-- LEFT COLUMN: Reservation Details & What's Next? -->
        <div>
            <!-- Reservation Details Card -->
            <div class="conf-card">
                <div class="conf-card-header">
                    <h3 class="conf-section-title">Reservation Details</h3>
                    <span class="booking-id-tag"><?= RES_PREFIX ?><?= str_pad($resId, 6, '0', STR_PAD_LEFT) ?></span>
                </div>
                
                <div class="conf-table">
                    <div class="conf-row">
                        <span class="conf-label">Guest Name</span>
                        <span class="conf-val"><?= htmlspecialchars($res['name']) ?></span>
                    </div>
                    <div class="conf-row">
                        <span class="conf-label">Booking ID</span>
                        <span class="conf-val font-mono"><?= RES_PREFIX ?><?= str_pad($resId, 6, '0', STR_PAD_LEFT) ?></span>
                    </div>
                    <div class="conf-row">
                        <span class="conf-label">Room</span>
                        <span class="conf-val">Room <?= htmlspecialchars($res['room_number']) ?> · <?= htmlspecialchars($res['room_type']) ?></span>
                    </div>
                    <div class="conf-row">
                        <span class="conf-label">Check-in</span>
                        <span class="conf-val">
                            <?= htmlspecialchars(stayBounds($res)[0]->format('M d, Y (D)')) ?>
                            <span class="conf-time-sub">· <?= htmlspecialchars(stayBounds($res)[0]->format('g:i A')) ?></span>
                        </span>
                    </div>
                    <div class="conf-row">
                        <span class="conf-label">Check-out</span>
                        <span class="conf-val">
                            <?= htmlspecialchars(stayBounds($res)[1]->format('M d, Y (D)')) ?>
                            <span class="conf-time-sub">· <?= htmlspecialchars(stayBounds($res)[1]->format('g:i A')) ?></span>
                        </span>
                    </div>
                    <div class="conf-row">
                        <span class="conf-label">Duration</span>
                        <span class="conf-val"><?= htmlspecialchars(stayLabel($res)) ?></span>
                    </div>
                    <div class="conf-row">
                        <span class="conf-label">Guests</span>
                        <span class="conf-val"><?= htmlspecialchars($res['adults']) ?> Adults<?= $res['children'] > 0 ? ", {$res['children']} Children" : "" ?></span>
                    </div>
                    <div class="conf-row">
                        <span class="conf-label">Payment Method</span>
                        <span class="conf-val"><?= htmlspecialchars($payment_method) ?></span>
                    </div>
                    <div class="conf-row">
                        <span class="conf-label">Status</span>
                        <span class="conf-val">
                            <span class="conf-status-tag">
                                <span class="status-dot"></span> Confirmed
                            </span>
                        </span>
                    </div>
                </div>
            </div>

            <!-- What's Next? (3 Numbered Steps) -->
            <div class="conf-card">
                <div class="conf-card-header">
                    <h3 class="conf-section-title">What's Next?</h3>
                    <span style="font-size: 11.5px; color: var(--bk-text-muted); font-weight: 500;">Arrival Guide</span>
                </div>

                <div class="next-steps-list">
                    <div class="next-step-item">
                        <div class="next-step-badge">1</div>
                        <div class="next-step-body">
                            <h4 class="next-step-title">Check-in Procedure</h4>
                            <p class="next-step-desc">
                                Present your Booking ID (<strong><?= RES_PREFIX ?><?= str_pad($resId, 6, '0', STR_PAD_LEFT) ?></strong>) or this confirmation screen at the hotel front desk upon arrival. <?= ($res['stay_type']??'overnight')==='short' ? 'Your short-stay arrival and checkout are shown above.' : 'Official check-in begins at <strong>'.htmlspecialchars(stayBounds($res)[0]->format('g:i A')).'</strong>.' ?>
                            </p>
                        </div>
                    </div>
                    
                    <div class="next-step-item">
                        <div class="next-step-badge">2</div>
                        <div class="next-step-body">
                            <h4 class="next-step-title">Bring Valid Identification</h4>
                            <p class="next-step-desc">
                                Please present a valid government-issued photo ID matching the reservation name (<strong><?= htmlspecialchars($res['name']) ?></strong>).
                            </p>
                        </div>
                    </div>

                    <div class="next-step-item">
                        <div class="next-step-badge">3</div>
                        <div class="next-step-body">
                            <h4 class="next-step-title">Manage Your Stay</h4>
                            <p class="next-step-desc">
                                Need extra pillows, wake-up calls, or room service? You can dispatch requests or view details anytime from your <a href="dashboard.php" class="conf-inline-link">My Bookings</a> dashboard.
                            </p>
                        </div>
                    </div>
                </div>

                <?php if($res['downpayment_amount'] > 0 && $res['is_advance_booking'] && $res['downpayment_status'] == 'paid'): ?>
                <div class="conf-notice-callout">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/></svg>
                    <div>
                        <strong>Deposit Recorded:</strong> You have paid a <?= DEPOSIT_PERCENT_DISP ?>% downpayment (₱<?= number_format($res['downpayment_amount'], 2) ?>). The remaining balance will be settled upon check-in at the front desk.
                    </div>
                </div>
                <?php endif; ?>
            </div>
            
            <!-- Action Buttons -->
            <div class="conf-action-row" style="display:flex; flex-direction:column; gap:12px; margin-top:16px;">
                <div style="display:flex; gap:12px; flex-wrap:wrap;">
                    <a href="invoice?id=<?= $resId ?>&download_png=1<?= !empty($token) ? '&token=' . htmlspecialchars($token) : '' ?>" class="conf-btn-gold" target="_blank" rel="noopener" download="RESERVA_Receipt_<?= RES_PREFIX . str_pad($resId, 6, '0', STR_PAD_LEFT) ?>.png" style="flex:1.2; min-width:210px; height:48px; border-radius:12px; background:linear-gradient(135deg, #C8A951 0%, #B38F38 100%); color:#FFFFFF !important; font-weight:700; font-size:14.5px; text-decoration:none; display:inline-flex; align-items:center; justify-content:center; gap:8px; box-shadow:0 4px 14px rgba(200,169,81,0.35); transition:all 0.2s;">
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><rect x="3" y="3" width="18" height="18" rx="2" ry="2"/><circle cx="8.5" cy="8.5" r="1.5"/><polyline points="21 15 16 10 5 21"/></svg>
                        <span>Download Receipt (PNG)</span>
                    </a>
                    <button type="button" onclick="window.print()" class="conf-btn-secondary" style="flex:1; min-width:170px; height:48px; border-radius:12px; background:var(--bk-surface); border:1.5px solid var(--bk-border); color:var(--bk-text); font-weight:600; font-size:14px; display:inline-flex; align-items:center; justify-content:center; gap:8px; cursor:pointer; transition:all 0.2s;">
                        <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M6 9V2h12v7M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"/><rect x="6" y="14" width="12" height="8"/></svg>
                        <span>Print / Save PDF</span>
                    </button>
                </div>
                <a href="dashboard.php" class="conf-btn-primary">
                    <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><path d="M19 21l-7-5-7 5V5a2 2 0 0 1 2-2h10a2 2 0 0 1 2 2z"/></svg>
                    <span>Go to My Bookings</span>
                </a>
            </div>
        </div>

        <!-- RIGHT COLUMN: Room Showcase & Payment Summary -->
        <div>
            <div class="conf-card conf-side-card">
                <?php 
                    $resImg = $res['image'] ?? '';
                    $resImgSrc = '../assets/img/hero_bg.png';
                    if (!empty($resImg)) {
                        $resImgSrc = (strpos($resImg, 'http') === 0 || strpos($resImg, '/') === 0) ? $resImg : '../' . $resImg;
                    }
                ?>
                <!-- Room Image with Subtitle Banner -->
                <div class="conf-room-media">
                    <img src="<?= htmlspecialchars($resImgSrc) ?>" alt="<?= htmlspecialchars($res['room_type']) ?>" onerror="this.src='../assets/img/hero_bg.png'">
                    <div class="conf-room-overlay">
                        <span class="conf-room-type-tag"><?= htmlspecialchars($res['room_type']) ?></span>
                    </div>
                </div>

                <div class="conf-room-caption">
                    <div class="room-caption-title"><?= htmlspecialchars($res['room_type']) ?></div>
                    <div class="room-caption-sub">Room <?= htmlspecialchars($res['room_number']) ?> · <?= htmlspecialchars($res['floor'] ?: 'Standard') ?></div>
                </div>
                
                <div class="conf-summary-body">
                    <div class="conf-card-header" style="margin-bottom: 14px; padding-bottom: 10px;">
                        <h3 class="conf-section-title">Payment Summary</h3>
                        <span style="font-size: 11.5px; color: var(--bk-text-muted); font-weight: 500;">Itemized</span>
                    </div>

                    <?php if ($discountClaim): ?>
                    <!-- Simplified Senior/Special Discount Notice -->
                    <div class="conf-discount-warning">
                        <div class="disc-warning-title">
                            <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
                            <span>Senior discount requires verification at check-in.</span>
                        </div>
                        <p class="disc-warning-desc">
                            Bring a valid senior citizen ID or accepted proof of eligibility. If verification fails, the discount difference will be added to the remaining balance.
                        </p>
                        <details class="disc-terms-accordion">
                            <summary>View discount terms</summary>
                            <div class="disc-terms-content">
                                <?= htmlspecialchars(discountNotice($discountClaim)) ?>
                            </div>
                        </details>
                    </div>
                    <?php endif; ?>
                    
                    <?php $base_total = stayRoomTotal($res); ?>
                    
                    <div class="conf-pay-breakdown">
                        <div class="conf-pay-row">
                            <span class="pay-label">Room Rate</span>
                            <span class="pay-val">₱<?= number_format($base_total, 2) ?></span>
                        </div>
                        <div class="conf-pay-subrow">
                            <span><?= htmlspecialchars(stayChargeDescription($res)) ?></span>
                        </div>

                        <?php if($res['discount_amount'] > 0): ?>
                        <div class="conf-pay-row discount-row">
                            <span class="pay-label">Discount Applied (<?= ucfirst($res['discount_type']) ?>)</span>
                            <span class="pay-val">-₱<?= number_format($res['discount_amount'], 2) ?></span>
                        </div>
                        <?php endif; ?>

                        <p>Complimentary breakfast for 2 included per room.</p>
                        <?php if(!empty($addon_list)): ?>
                        <?php $addonTotalSum = array_sum(array_column($addon_list, 'subtotal')); ?>
                        <div class="conf-pay-row addon-header-row">
                            <span class="pay-label">Add-ons Subtotal</span>
                            <span class="pay-val">₱<?= number_format($addonTotalSum, 2) ?></span>
                        </div>
                        <?php foreach($addon_list as $add): ?>
                        <div class="conf-pay-subrow">
                            <span>• <?= htmlspecialchars($add['name']) ?> × <?= $add['quantity'] ?></span>
                            <span class="pay-subval">₱<?= number_format($add['subtotal'], 2) ?></span>
                        </div>
                        <?php endforeach; ?>
                        <?php endif; ?>

                        <div class="conf-pay-row taxes-row">
                            <span class="pay-label">Taxes & Fees</span>
                            <span class="pay-val">Included</span>
                        </div>

                        <div class="conf-pay-row" style="border-top:1px dashed #e2e8f0; padding-top:10px; margin-top:8px;">
                            <span class="pay-label" style="font-weight:700; color:var(--bk-text);">Total Reservation Amount</span>
                            <span class="pay-val" style="font-weight:700; color:var(--bk-gold); font-size:15px;">₱<?= number_format($res['total_amount'], 2) ?></span>
                        </div>
                    </div>
                    
                    <!-- Highlighted Luxury Summary Surface for TOTAL PAID -->
                    <div class="conf-total-paid-card">
                        <div class="total-paid-top">
                            <span class="total-paid-heading">TOTAL PAID</span>
                            <span class="total-paid-num">₱<?= number_format($paidAmount, 2) ?></span>
                        </div>
                        <div class="total-paid-bottom">
                            <?php $remainingBal = max(0, $res['total_amount'] - $paidAmount); ?>
                            <?php if ($remainingBal <= 0): ?>
                            <span class="bal-pill bal-zero">
                                <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3"><polyline points="20 6 9 17 4 12"/></svg>
                                Balance ₱0.00 · Fully Paid
                            </span>
                            <?php else: ?>
                            <span class="bal-pill bal-due">
                                Balance ₱<?= number_format($remainingBal, 2) ?> (<?= $res['status']==='checked_in'?'Due at Front Desk':'Due at Check-in' ?>)
                            </span>
                            <?php endif; ?>
                        </div>
                    </div>

                    <!-- Small Subtle Trust Indicators -->
                    <div class="conf-trust-bar">
                        <span class="trust-pill">
                            <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M4 4h16c1.1 0 2 .9 2 2v12c0 1.1-.9 2-2 2H4c-1.1 0-2-.9-2-2V6c0-1.1.9-2 2-2z"/><polyline points="22,6 12,13 2,6"/></svg>
                            Email Confirmation Sent
                        </span>
                        <?php if(!LOCAL_TEST_MODE): ?>
                        <span class="trust-pill">
                            <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/><path d="M9 12l2 2 4-4"/></svg>
                            Secure PayMongo
                        </span>
                        <?php endif; ?>
                    </div>

                    <!-- Secondary Browse Button -->
                    <div class="conf-browse-more-wrap">
                        <a href="../index.php" class="conf-btn-outline">
                            <span>Browse More Rooms</span>
                            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="9 18 15 12 9 6"/></svg>
                        </a>
                    </div>
                </div>
            </div>

        </div>
    </div>
</div>

<script src="../assets/js/main.js"></script>

</body>
</html>
