<?php
require_once '../config/db.php';
require_once '../includes/auth.php';
require_once '../includes/admin_security.php';
require_once '../includes/stays.php';
require_once '../includes/amenities.php';
require_once '../includes/stay_controls.php';
requireLogin(); requireAdmin();

$error = $success = '';
$successData = null;

// Fetch all rooms with floor and housekeeping status
$rooms = $pdo->query("SELECT * FROM reserva_rooms ORDER BY CAST(room_number AS UNSIGNED), room_number")->fetchAll(PDO::FETCH_ASSOC);

// Fetch active overlapping reservations to check availability dynamically
$activeReservations = $pdo->query("SELECT room_id, check_in, check_out, status FROM reserva_reservations WHERE status IN ('confirmed', 'checked_in')")->fetchAll(PDO::FETCH_ASSOC);

// Fetch available add-ons
$addons = $pdo->query("SELECT * FROM reserva_addons WHERE is_available = 1 ORDER BY category, name")->fetchAll(PDO::FETCH_ASSOC);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try { adminCheckCsrf($_POST); } catch (RuntimeException $e) { http_response_code(403); exit(htmlspecialchars($e->getMessage())); }
    $guestName = trim($_POST['guest_name'] ?? '');
    $guestEmail = trim($_POST['guest_email'] ?? '');
    $guestPhone = trim($_POST['guest_phone'] ?? '');
    $roomId = intval($_POST['room_id'] ?? 0);
    $checkIn = trim($_POST['check_in'] ?? date('Y-m-d'));
    if(($_POST['stay_type']??'overnight')==='short')$checkIn=stayNow()->format('Y-m-d');
    $checkOut = trim($_POST['check_out'] ?? '');
    $discountType = $_POST['discount_type'] ?? 'none';
    $discountIdNumber = trim($_POST['discount_id_number'] ?? '');
    $paymentMethod = $_POST['payment_method'] ?? 'cash';
    $cashTendered = floatval($_POST['cash_tendered'] ?? 0);
    $paymentRef = trim($_POST['payment_reference'] ?? '');

    if (!$guestName || !$guestPhone || !$roomId || !$checkIn || (($_POST['stay_type'] ?? 'overnight') !== 'short' && !$checkOut)) {
        $error = 'Please complete all required fields: Guest Name, Phone Number, Room, and Stay Dates.';
    } elseif (($_POST['stay_type'] ?? 'overnight') !== 'short' && strtotime($checkOut) <= strtotime($checkIn)) {
        $error = 'Check-out date must be after check-in date.';
    } else {
        $todayStr = date('Y-m-d');
        $isToday = ($checkIn === $todayStr);
        $resStatus = $isToday ? 'checked_in' : 'confirmed';
        $checkedInAt = $isToday ? date('Y-m-d H:i:s') : null;
        $bookingType = $isToday ? 'walkin' : 'admin';

        // Check room existence and readiness
        $roomStmt = $pdo->prepare("SELECT * FROM reserva_rooms WHERE id = ?");
        $roomStmt->execute([$roomId]);
        $room = $roomStmt->fetch(PDO::FETCH_ASSOC);

        if (!$room) {
            $error = 'Selected room was not found.';
        } elseif ($room['status'] === 'maintenance') {
            $error = "Room {$room['room_number']} is currently under maintenance and cannot be assigned.";
        } elseif ($isToday && $room['housekeeping_status'] !== 'clean') {
            $error = "Room {$room['room_number']} requires housekeeping turnover ({$room['housekeeping_status']}) and is not ready for immediate occupancy.";
        } else {
            try { $stayQuote=stayQuote($pdo,$room,$_POST,true);$checkIn=$stayQuote['check_in'];$checkOut=$stayQuote['check_out']; }
            catch (RuntimeException $e) { $error=$e->getMessage(); }
        }

        if (!$error) {
            // Calculate stay duration & financials
            $nights = $stayQuote['nights'];
            $roomTotal = $stayQuote['room_subtotal_snapshot'];

            // Discount calculation
            $discountPercent = ['senior' => 20, 'pwd' => 20, 'child' => 10, 'none' => 0][$discountType] ?? 0;
            $discountAmount = $roomTotal * ($discountPercent / 100);
            $subtotal = $roomTotal - $discountAmount;

            // Add-on calculation
            $addonTotal = 0;
            $selectedAddons = [];
            if (!empty($_POST['addons']) && is_array($_POST['addons'])) {
                foreach (array_unique($_POST['addons']) as $addonId) {
                    $addonId = intval($addonId);
                    $qty = max(1, min(10, intval($_POST['addon_qty'][$addonId] ?? 1)));
                    $aStmt = $pdo->prepare("SELECT * FROM reserva_addons WHERE id = ? AND is_available = 1");
                    $aStmt->execute([$addonId]);
                    $a = $aStmt->fetch(PDO::FETCH_ASSOC);
                    if ($a) {
                        $sub = round($a['price'] * $qty * amenityPeriods($a,$stayQuote,true),2);
                        $addonTotal += $sub;
                        $selectedAddons[] = ['id' => $addonId, 'name' => $a['name'], 'qty' => $qty, 'subtotal' => $sub];
                    }
                }
            }

            $totalAmount = $subtotal + $addonTotal;

            // Validate cash payment
            if ($paymentMethod === 'cash' && $cashTendered < $totalAmount) {
                $error = 'Cash tendered (₱' . number_format($cashTendered, 2) . ') is less than total amount (₱' . number_format($totalAmount, 2) . ').';
            }
        }

        if (!$error) {
            $pdo->beginTransaction();
            try {
                stayAssertAvailable($pdo,$roomId,$stayQuote,0,$isToday);
                // Requote under row locks before collecting/recording the payment.
                foreach ($selectedAddons as $sa) {
                    $locked=$pdo->prepare('SELECT * FROM reserva_addons WHERE id=? FOR UPDATE');$locked->execute([$sa['id']]);$live=$locked->fetch(PDO::FETCH_ASSOC);
                    if(!$live || !$live['is_available'] || (isset($live['stock_quantity']) && (int)$live['stock_quantity']!==-1 && (int)$live['stock_quantity']<$sa['qty'])) throw new RuntimeException('An add-on is unavailable or has insufficient stock. Review your selection.');
                    $liveSub=round((float)$live['price']*$sa['qty']*amenityPeriods($live,$stayQuote,true),2);
                    if(abs($liveSub-$sa['subtotal'])>0.001)throw new RuntimeException('An add-on price changed. Review the current total before accepting payment.');
                }
            // Find or create guest user
            $userId = null;
            if ($guestEmail) {
                $uStmt = $pdo->prepare("SELECT id FROM reserva_users WHERE email = ?");
                $uStmt->execute([$guestEmail]);
                $existingUser = $uStmt->fetch(PDO::FETCH_ASSOC);
                if ($existingUser) {
                    $userId = $existingUser['id'];
                    if ($guestPhone) {
                        $pdo->prepare("UPDATE reserva_users SET phone = ? WHERE id = ? AND role <> 'admin'")->execute([$guestPhone, $userId]);
                    }
                }
            }

            if (!$userId) {
                $generatedEmail = $guestEmail ?: ('walkin_' . time() . '_' . random_int(100, 999) . '@reserva.local');
                $randomPass = password_hash(bin2hex(random_bytes(10)), PASSWORD_DEFAULT);
                $pdo->prepare("INSERT INTO reserva_users (name, email, phone, password) VALUES (?, ?, ?, ?)")
                    ->execute([$guestName, $generatedEmail, $guestPhone, $randomPass]);
                $userId = $pdo->lastInsertId();
            }

            // Guest creation, payment and room assignment share the room transaction.
                // Special request / discount metadata
                $specialRequests = null;
                if ($discountIdNumber) {
                    $specialRequests = "Discount Ref (" . strtoupper($discountType) . "): " . $discountIdNumber;
                }

                // Insert reservation
                $resStmt = $pdo->prepare("INSERT INTO reserva_reservations (user_id, room_id, check_in, check_out, total_amount, discount_type, discount_amount, special_requests, status, booking_type, checked_in_at, payment_status) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'paid')");
                $resStmt->execute([$userId, $roomId, $checkIn, $checkOut, $totalAmount, $discountType, $discountAmount, $specialRequests, $resStatus, $bookingType, $checkedInAt]);
                $reservationId = $pdo->lastInsertId();
                staySave($pdo,(int)$reservationId,$stayQuote);

                // Insert add-ons & decrement stock
                foreach ($selectedAddons as $sa) {
                    $pdo->prepare("INSERT INTO reserva_reservation_addons (reservation_id, addon_id, quantity, subtotal) VALUES (?, ?, ?, ?)")
                        ->execute([$reservationId, $sa['id'], $sa['qty'], $sa['subtotal']]);
                    $pdo->prepare("UPDATE reserva_addons SET stock_quantity = GREATEST(0, stock_quantity - ?) WHERE id = ? AND stock_quantity IS NOT NULL AND stock_quantity != -1")
                        ->execute([$sa['qty'], $sa['id']]);
                }

                // Insert payment record
                $transactionId = $paymentRef ?: ($paymentMethod === 'cash' ? 'CASH-' . strtoupper(bin2hex(random_bytes(4))) : ($paymentMethod === 'card' ? 'CARD-' . strtoupper(bin2hex(random_bytes(4))) : 'ONLINE-' . strtoupper(bin2hex(random_bytes(4)))));
                $pdo->prepare("INSERT INTO reserva_payments (reservation_id, amount, payment_method, status, payment_date, transaction_id) VALUES (?, ?, ?, 'paid', NOW(), ?)")
                    ->execute([$reservationId, $totalAmount, $paymentMethod, $transactionId]);

                // Update room status if checked in today
                if ($isToday) {
                    $pdo->prepare("UPDATE reserva_rooms SET status = 'booked' WHERE id = ?")->execute([$roomId]);
                }

                $pdo->commit();

                // Prepare rich success payload
                $resCode = 'RES-' . str_pad($reservationId, 6, '0', STR_PAD_LEFT);
                $successData = [
                    'id' => $reservationId,
                    'res_code' => $resCode,
                    'guest_name' => $guestName,
                    'guest_phone' => $guestPhone,
                    'guest_email' => $guestEmail,
                    'room_number' => $room['room_number'],
                    'room_type' => $room['room_type'],
                    'capacity' => $room['capacity'],
                    'check_in' => $checkIn,
                    'check_out' => $checkOut,
                    'nights' => $nights,
                    'stay_label' => $stayQuote['label'],
                    'starts_at' => $stayQuote['starts_at'], 'ends_at' => $stayQuote['ends_at'],
                    'room_total' => $roomTotal,
                    'discount_type' => $discountType,
                    'discount_amount' => $discountAmount,
                    'addon_total' => $addonTotal,
                    'total_amount' => $totalAmount,
                    'payment_method' => $paymentMethod,
                    'cash_tendered' => $cashTendered,
                    'cash_change' => max(0, $cashTendered - $totalAmount),
                    'transaction_id' => $transactionId,
                    'status' => $resStatus,
                    'is_today' => $isToday
                ];

                $success = "Check-in successful! Reservation " . $resCode . " has been created.";

                // Refresh rooms & active reservations
                $rooms = $pdo->query("SELECT * FROM reserva_rooms ORDER BY CAST(room_number AS UNSIGNED), room_number")->fetchAll(PDO::FETCH_ASSOC);
                $activeReservations = $pdo->query("SELECT room_id, check_in, check_out, status FROM reserva_reservations WHERE status IN ('confirmed', 'checked_in')")->fetchAll(PDO::FETCH_ASSOC);
            } catch (Exception $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                $error = "Failed to process check-in: " . $e->getMessage();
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
    <title>Walk-in Check-in - RESERVA Admin</title>
    <link rel="stylesheet" href="../assets/css/style.css?v=<?= time() ?>">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/flatpickr/dist/flatpickr.min.css">
    <style>
        :root {
            --wi-surface: #FFFFFF;
            --wi-bg: #F8FAFC;
            --wi-border: #E2E8F0;
            --wi-border-light: #F1F5F9;
            --wi-text: #0F172A;
            --wi-text-muted: #64748B;
            --wi-primary: #7C3AED;
            --wi-primary-light: #EDE9FE;
            --wi-primary-dark: #6D28D9;
            --wi-green: #10B981;
            --wi-green-light: #ECFDF5;
            --wi-amber: #F59E0B;
            --wi-amber-light: #FFFBEB;
            --wi-red: #EF4444;
            --wi-red-light: #FEF2F2;
            --wi-hover: #F8FAFC;
            --wi-card-shadow: 0 2px 8px -2px rgba(15, 23, 42, 0.05), 0 1px 3px 0 rgba(15, 23, 42, 0.04);
            --wi-btn-shadow: 0 4px 12px rgba(124, 58, 237, 0.25);
        }

        [data-theme="dark"] {
            --wi-surface: #1E293B;
            --wi-bg: #0F172A;
            --wi-border: #334155;
            --wi-border-light: #1E293B;
            --wi-text: #F8FAFC;
            --wi-text-muted: #94A3B8;
            --wi-primary: #A855F7;
            --wi-primary-light: rgba(168, 85, 247, 0.15);
            --wi-primary-dark: #9333EA;
            --wi-green: #34D399;
            --wi-green-light: rgba(52, 211, 153, 0.12);
            --wi-amber: #FBBF24;
            --wi-amber-light: rgba(251, 191, 36, 0.12);
            --wi-red: #F87171;
            --wi-red-light: rgba(248, 113, 113, 0.12);
            --wi-hover: #243247;
            --wi-card-shadow: 0 4px 12px -2px rgba(0, 0, 0, 0.35);
            --wi-btn-shadow: 0 4px 14px rgba(168, 85, 247, 0.35);
        }

        /* Page Layout */
        .wi-page-header {
            display: flex;
            align-items: flex-start;
            justify-content: space-between;
            gap: 20px;
            margin-bottom: 24px;
            flex-wrap: wrap;
        }

        .wi-eyebrow {
            font-size: 11px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.8px;
            color: #C8A951;
            margin-bottom: 4px;
        }

        .wi-page-title {
            font-family: var(--font-heading, inherit);
            font-size: 28px;
            font-weight: 700;
            color: var(--wi-text);
            margin: 0 0 6px 0;
            line-height: 1.2;
        }

        .wi-page-desc {
            font-size: 14px;
            color: var(--wi-text-muted);
            margin: 0;
        }

        .wi-header-badge {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            padding: 8px 14px;
            background: var(--wi-surface);
            border: 1px solid var(--wi-border);
            border-radius: 9999px;
            font-size: 12px;
            color: var(--wi-text-muted);
            font-weight: 500;
            box-shadow: var(--wi-card-shadow);
        }

        .wi-container {
            display: grid;
            grid-template-columns: 1fr 380px;
            gap: 24px;
            align-items: stretch;
        }

        .wi-sidebar-col {
            position: relative;
            align-self: stretch;
            height: 100%;
        }

        @media (max-width: 1100px) {
            .wi-container {
                grid-template-columns: 1fr;
            }
            .wi-sidebar-col {
                height: auto;
            }
            .wi-sticky-summary {
                position: static !important;
                max-height: none !important;
            }
        }

        /* Panels */
        .wi-panel {
            background: var(--wi-surface);
            border: 1px solid var(--wi-border);
            border-radius: 16px;
            padding: 24px;
            margin-bottom: 20px;
            box-shadow: var(--wi-card-shadow);
        }

        .wi-panel-header {
            display: flex;
            align-items: center;
            justify-content: space-between;
            margin-bottom: 20px;
        }

        .wi-panel-title {
            font-size: 17px;
            font-weight: 700;
            color: var(--wi-text);
            margin: 0;
            display: flex;
            align-items: center;
            gap: 10px;
        }

        .wi-panel-title svg {
            color: var(--wi-primary);
        }

        .wi-grid-2 {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 16px;
        }

        .wi-form-group {
            margin-bottom: 16px;
        }

        .wi-label {
            display: block;
            font-size: 12px;
            font-weight: 600;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            color: var(--wi-text-muted);
            margin-bottom: 6px;
        }

        .wi-input {
            width: 100%;
            background: transparent;
            border: 1px solid var(--wi-border);
            border-radius: 10px;
            padding: 10px 14px;
            font-size: 14px;
            color: var(--wi-text);
            font-family: inherit;
            outline: none;
            transition: all 0.2s;
            box-sizing: border-box;
        }

        .wi-input:focus {
            border-color: var(--wi-primary);
            box-shadow: 0 0 0 3px var(--wi-primary-light);
        }

        .wi-input-hint {
            font-size: 11px;
            color: var(--wi-text-muted);
            margin-top: 4px;
        }

        /* Date Stay Duration Indicator */
        .wi-stay-bar {
            display: flex;
            align-items: center;
            justify-content: space-between;
            background: var(--wi-bg);
            border: 1px solid var(--wi-border);
            border-radius: 10px;
            padding: 10px 14px;
            margin-bottom: 16px;
            font-size: 13px;
        }

        .wi-stay-pill {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            font-weight: 600;
            color: var(--wi-primary);
        }

        /* Room Toolbar & Filters */
        .wi-filter-bar {
            display: flex;
            gap: 10px;
            margin-bottom: 16px;
            flex-wrap: wrap;
            align-items: center;
        }

        .wi-filter-input {
            background: transparent;
            border: 1px solid var(--wi-border);
            border-radius: 8px;
            padding: 8px 12px;
            font-size: 13px;
            color: var(--wi-text);
            outline: none;
            transition: border 0.2s;
        }

        .wi-filter-input:focus {
            border-color: var(--wi-primary);
        }

        .wi-toggle-label {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            font-size: 12px;
            font-weight: 600;
            color: var(--wi-text-muted);
            cursor: pointer;
            margin-left: auto;
            user-select: none;
        }

        /* Room Cards Grid */
        .wi-room-grid {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(210px, 1fr));
            gap: 14px;
            max-height: 380px;
            overflow-y: auto;
            padding-right: 6px;
        }

        .wi-room-grid::-webkit-scrollbar { width: 6px; }
        .wi-room-grid::-webkit-scrollbar-thumb { background: var(--wi-border); border-radius: 3px; }

        .room-radio-input {
            display: none;
        }

        .room-card-box {
            position: relative;
            border: 1px solid var(--wi-border);
            border-radius: 12px;
            padding: 14px;
            background: var(--wi-surface);
            cursor: pointer;
            transition: all 0.2s;
            display: flex;
            flex-direction: column;
            gap: 6px;
            user-select: none;
        }

        .room-card-box:hover:not(.is-disabled) {
            border-color: var(--wi-primary);
            background: var(--wi-hover);
            transform: translateY(-1px);
        }

        /* Room card selected state */
        .room-radio-input:checked + .room-card-box {
            border: 2px solid var(--wi-primary);
            background: var(--wi-primary-light);
            box-shadow: 0 0 0 1px var(--wi-primary);
        }

        .room-card-header {
            display: flex;
            align-items: center;
            justify-content: space-between;
        }

        .room-card-num {
            font-family: var(--font-heading, inherit);
            font-size: 17px;
            font-weight: 700;
            color: var(--wi-text);
        }

        .room-select-badge {
            display: none;
            width: 20px;
            height: 20px;
            border-radius: 50%;
            background: var(--wi-primary);
            color: #fff;
            align-items: center;
            justify-content: center;
            font-size: 11px;
        }

        .room-radio-input:checked + .room-card-box .room-select-badge {
            display: inline-flex;
        }

        .room-card-meta {
            font-size: 12px;
            color: var(--wi-text-muted);
            display: flex;
            align-items: center;
            gap: 6px;
        }

        .room-card-price {
            font-size: 14px;
            font-weight: 700;
            color: var(--wi-text);
            margin-top: 4px;
        }

        .room-card-price span {
            font-size: 11px;
            font-weight: normal;
            color: var(--wi-text-muted);
        }

        .room-status-badge {
            display: inline-flex;
            align-items: center;
            gap: 4px;
            font-size: 10px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.4px;
            padding: 3px 6px;
            border-radius: 4px;
            width: fit-content;
            margin-top: 4px;
        }

        .badge-vacant {
            background: var(--wi-green-light);
            color: var(--wi-green);
        }

        .badge-used,
        .badge-dirty {
            background: var(--wi-amber-light);
            color: var(--wi-amber);
        }

        .badge-cleaning {
            background: var(--wi-amber-light);
            color: var(--wi-amber);
        }

        .badge-occupied {
            background: var(--wi-red-light);
            color: var(--wi-red);
        }

        .badge-maintenance {
            background: rgba(100, 116, 139, 0.12);
            color: #64748B;
        }

        .room-status-reason {
            font-size: 11px;
            color: var(--wi-text-muted);
            line-height: 1.3;
            margin-top: 2px;
        }

        .room-card-box.is-disabled {
            opacity: 0.55;
            cursor: not-allowed;
            background: var(--wi-bg);
        }

        /* Collapsible Accordions */
        .wi-accordion {
            background: var(--wi-surface);
            border: 1px solid var(--wi-border);
            border-radius: 14px;
            margin-bottom: 20px;
            overflow: hidden;
            box-shadow: var(--wi-card-shadow);
            transition: all 0.2s;
        }

        .wi-accordion-summary {
            padding: 18px 22px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            cursor: pointer;
            user-select: none;
            background: var(--wi-surface);
            transition: background 0.2s;
        }

        .wi-accordion-summary:hover {
            background: var(--wi-hover);
        }

        .wi-accordion-title-wrap {
            display: flex;
            align-items: center;
            gap: 12px;
        }

        .wi-accordion-title {
            font-size: 16px;
            font-weight: 700;
            color: var(--wi-text);
            margin: 0;
            display: flex;
            align-items: center;
            gap: 8px;
        }

        .wi-accordion-chip {
            font-size: 12px;
            padding: 3px 10px;
            border-radius: 9999px;
            background: var(--wi-bg);
            border: 1px solid var(--wi-border);
            color: var(--wi-text-muted);
            font-weight: 500;
        }

        .wi-accordion-chip.has-selection {
            background: var(--wi-primary-light);
            border-color: var(--wi-primary);
            color: var(--wi-primary);
            font-weight: 600;
        }

        .wi-accordion-icon {
            transition: transform 0.25s ease;
            color: var(--wi-text-muted);
        }

        .wi-accordion.is-open .wi-accordion-icon {
            transform: rotate(180deg);
        }

        .wi-accordion-content {
            display: none;
            padding: 0 22px 22px 22px;
            border-top: 1px solid var(--wi-border-light);
        }

        .wi-accordion.is-open .wi-accordion-content {
            display: block;
        }

        /* Discount Segmented Control */
        .wi-seg-group {
            display: flex;
            background: var(--wi-bg);
            padding: 4px;
            border-radius: 10px;
            border: 1px solid var(--wi-border);
            gap: 4px;
            margin-top: 16px;
            flex-wrap: wrap;
        }

        .wi-seg-item {
            flex: 1;
            min-width: 90px;
            text-align: center;
        }

        .wi-seg-item input { display: none; }

        .wi-seg-item label {
            display: block;
            padding: 8px 12px;
            font-size: 13px;
            font-weight: 600;
            color: var(--wi-text-muted);
            border-radius: 8px;
            cursor: pointer;
            transition: all 0.2s;
            white-space: nowrap;
        }

        .wi-seg-item input:checked + label {
            background: var(--wi-surface);
            color: var(--wi-primary);
            box-shadow: 0 1px 4px rgba(0,0,0,0.06);
        }

        .wi-disc-preview {
            margin-top: 14px;
            padding: 10px 14px;
            background: var(--wi-green-light);
            border: 1px solid var(--wi-green);
            border-radius: 8px;
            font-size: 13px;
            color: var(--wi-green);
            font-weight: 600;
            display: none;
        }

        /* Add-ons List */
        .wi-addon-list {
            display: flex;
            flex-direction: column;
            gap: 10px;
            margin-top: 16px;
        }

        .wi-addon-item {
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding: 12px 16px;
            border: 1px solid var(--wi-border);
            border-radius: 10px;
            background: var(--wi-surface);
            transition: all 0.2s;
            gap: 12px;
        }

        .wi-addon-item:hover {
            border-color: var(--wi-primary);
            background: var(--wi-hover);
        }

        .wi-addon-item.is-selected {
            border-color: var(--wi-primary);
            background: var(--wi-primary-light);
        }

        .wi-addon-left {
            display: flex;
            align-items: center;
            gap: 12px;
            flex: 1;
            cursor: pointer;
        }

        .wi-addon-checkbox {
            width: 18px;
            height: 18px;
            border: 2px solid var(--wi-border);
            border-radius: 5px;
            display: flex;
            align-items: center;
            justify-content: center;
            flex-shrink: 0;
            transition: all 0.2s;
            background: transparent;
        }

        .wi-addon-check-input { display: none; }

        .wi-addon-check-input:checked + .wi-addon-left .wi-addon-checkbox {
            background: var(--wi-primary);
            border-color: var(--wi-primary);
        }

        .wi-addon-checkbox svg {
            width: 12px;
            height: 12px;
            color: white;
            opacity: 0;
            transform: scale(0.6);
            transition: all 0.2s;
        }

        .wi-addon-check-input:checked + .wi-addon-left .wi-addon-checkbox svg {
            opacity: 1;
            transform: scale(1);
        }

        .wi-addon-title {
            font-size: 14px;
            font-weight: 600;
            color: var(--wi-text);
        }

        .wi-addon-desc {
            font-size: 12px;
            color: var(--wi-text-muted);
            margin-top: 1px;
        }

        .wi-addon-controls {
            display: flex;
            align-items: center;
            gap: 16px;
            flex-shrink: 0;
        }

        .wi-addon-price {
            font-size: 14px;
            font-weight: 700;
            color: var(--wi-text);
        }

        .wi-stepper {
            display: flex;
            align-items: center;
            background: var(--wi-bg);
            border: 1px solid var(--wi-border);
            border-radius: 8px;
            overflow: hidden;
            opacity: 0;
            pointer-events: none;
            transition: opacity 0.2s;
        }

        .wi-addon-check-input:checked ~ .wi-addon-controls .wi-stepper {
            opacity: 1;
            pointer-events: auto;
        }

        .wi-stepper-btn {
            width: 28px;
            height: 28px;
            background: transparent;
            border: none;
            font-size: 15px;
            color: var(--wi-text);
            cursor: pointer;
            display: flex;
            align-items: center;
            justify-content: center;
        }

        .wi-stepper-btn:hover {
            background: var(--wi-border);
        }

        .wi-stepper-input {
            width: 32px;
            height: 28px;
            border: none;
            border-left: 1px solid var(--wi-border);
            border-right: 1px solid var(--wi-border);
            text-align: center;
            font-size: 13px;
            font-weight: 600;
            background: transparent;
            color: var(--wi-text);
            outline: none;
        }

        /* Payment Section */
        .wi-pay-tabs {
            display: grid;
            grid-template-columns: 1fr 1fr 1fr;
            gap: 12px;
            margin-bottom: 20px;
        }

        .wi-pay-radio { display: none; }

        .wi-pay-card {
            border: 1px solid var(--wi-border);
            border-radius: 12px;
            padding: 14px;
            display: flex;
            flex-direction: column;
            align-items: center;
            gap: 8px;
            font-size: 13px;
            font-weight: 600;
            color: var(--wi-text-muted);
            cursor: pointer;
            transition: all 0.2s;
            text-align: center;
        }

        .wi-pay-card:hover {
            border-color: var(--wi-primary);
            background: var(--wi-hover);
        }

        .wi-pay-radio:checked + .wi-pay-card {
            border: 2px solid var(--wi-primary);
            color: var(--wi-primary);
            background: var(--wi-primary-light);
        }

        .wi-pay-details {
            background: var(--wi-bg);
            border: 1px solid var(--wi-border);
            border-radius: 12px;
            padding: 18px;
        }

        .wi-quick-exact {
            padding: 4px 10px;
            font-size: 11px;
            font-weight: 600;
            background: var(--wi-surface);
            border: 1px solid var(--wi-border);
            border-radius: 6px;
            cursor: pointer;
            color: var(--wi-primary);
            transition: all 0.2s;
            margin-top: 4px;
            display: inline-block;
        }

        .wi-quick-exact:hover {
            background: var(--wi-primary);
            color: white;
            border-color: var(--wi-primary);
        }

        /* Sticky Booking Summary */
        .wi-sticky-summary {
            position: -webkit-sticky;
            position: sticky;
            top: 24px;
            background: var(--wi-surface);
            border: 1px solid var(--wi-border);
            border-radius: 16px;
            padding: 24px;
            box-shadow: var(--wi-card-shadow);
            z-index: 20;
            max-height: calc(100vh - 48px);
            overflow-y: auto;
            scrollbar-width: thin;
        }

        .wi-sum-title {
            font-size: 18px;
            font-weight: 700;
            color: var(--wi-text);
            margin: 0 0 20px 0;
            padding-bottom: 14px;
            border-bottom: 1px solid var(--wi-border);
            display: flex;
            align-items: center;
            justify-content: space-between;
        }

        .wi-sum-badge {
            font-size: 11px;
            padding: 3px 8px;
            border-radius: 9999px;
            background: var(--wi-primary-light);
            color: var(--wi-primary);
            font-weight: 600;
        }

        .wi-sum-row {
            display: flex;
            justify-content: space-between;
            align-items: center;
            font-size: 13px;
            margin-bottom: 12px;
            color: var(--wi-text-muted);
        }

        .wi-sum-val {
            font-weight: 600;
            color: var(--wi-text);
            text-align: right;
        }

        .wi-sum-val.sum-empty {
            color: var(--wi-text-muted);
            font-weight: normal;
            font-style: italic;
        }

        .wi-sum-divider {
            height: 1px;
            background: var(--wi-border);
            margin: 18px 0;
        }

        .wi-sum-total-box {
            display: flex;
            justify-content: space-between;
            align-items: flex-end;
            margin-top: 18px;
            padding-top: 14px;
            border-top: 2px dashed var(--wi-border);
        }

        .wi-sum-total-lbl {
            font-size: 13px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            color: var(--wi-text);
        }

        .wi-sum-total-val {
            font-family: var(--font-heading, inherit);
            font-size: 28px;
            font-weight: 800;
            color: var(--wi-primary);
            line-height: 1;
        }

        .btn-checkin {
            width: 100%;
            background: var(--wi-primary);
            color: white;
            border: none;
            padding: 14px;
            border-radius: 12px;
            font-size: 15px;
            font-weight: 700;
            cursor: pointer;
            box-shadow: var(--wi-btn-shadow);
            transition: all 0.2s;
            display: flex;
            justify-content: center;
            align-items: center;
            gap: 8px;
            margin-top: 20px;
        }

        .btn-checkin:hover:not(:disabled) {
            background: var(--wi-primary-dark);
            transform: translateY(-1px);
        }

        .btn-checkin:disabled {
            opacity: 0.5;
            cursor: not-allowed;
            box-shadow: none;
            transform: none;
        }

        .wi-helper-note {
            font-size: 12px;
            color: var(--wi-text-muted);
            text-align: center;
            margin-top: 10px;
        }

        /* Confirmation Modal */
        .wi-modal-backdrop {
            display: none;
            position: fixed;
            inset: 0;
            background: rgba(15, 23, 42, 0.65);
            backdrop-filter: blur(4px);
            z-index: 9999;
            align-items: center;
            justify-content: center;
            padding: 20px;
        }

        .wi-modal-backdrop.is-active {
            display: flex;
        }

        .wi-modal-card {
            background: var(--wi-surface);
            border: 1px solid var(--wi-border);
            border-radius: 18px;
            padding: 28px;
            max-width: 480px;
            width: 100%;
            box-shadow: 0 20px 25px -5px rgba(0, 0, 0, 0.25);
            animation: wiFadeIn 0.2s ease-out;
        }

        @keyframes wiFadeIn {
            from { opacity: 0; transform: scale(0.96); }
            to { opacity: 1; transform: scale(1); }
        }

        .wi-modal-title {
            font-size: 19px;
            font-weight: 700;
            color: var(--wi-text);
            margin: 0 0 4px 0;
        }

        .wi-modal-subtitle {
            font-size: 13px;
            color: var(--wi-text-muted);
            margin: 0 0 20px 0;
        }

        .wi-modal-list {
            display: flex;
            flex-direction: column;
            gap: 10px;
            background: var(--wi-bg);
            border: 1px solid var(--wi-border);
            border-radius: 12px;
            padding: 16px;
            margin-bottom: 20px;
        }

        .wi-modal-item {
            display: flex;
            justify-content: space-between;
            font-size: 13px;
        }

        .wi-modal-item .lbl { color: var(--wi-text-muted); }
        .wi-modal-item .val { font-weight: 600; color: var(--wi-text); text-align: right; }

        .wi-modal-actions {
            display: flex;
            gap: 12px;
            justify-content: flex-end;
        }

        .wi-modal-btn-cancel {
            background: transparent;
            border: 1px solid var(--wi-border);
            padding: 10px 18px;
            border-radius: 10px;
            font-size: 14px;
            font-weight: 600;
            color: var(--wi-text-muted);
            cursor: pointer;
            transition: all 0.2s;
        }

        .wi-modal-btn-cancel:hover {
            background: var(--wi-hover);
            color: var(--wi-text);
        }

        .wi-modal-btn-confirm {
            background: var(--wi-primary);
            border: none;
            padding: 10px 20px;
            border-radius: 10px;
            font-size: 14px;
            font-weight: 700;
            color: white;
            cursor: pointer;
            box-shadow: var(--wi-btn-shadow);
            transition: all 0.2s;
        }

        .wi-modal-btn-confirm:hover {
            background: var(--wi-primary-dark);
        }

        /* Success State View */
        .wi-success-card {
            background: var(--wi-surface);
            border: 1px solid var(--wi-border);
            border-radius: 18px;
            padding: 36px;
            max-width: 780px;
            margin: 0 auto 30px auto;
            box-shadow: var(--wi-card-shadow);
            text-align: center;
        }

        .wi-success-icon-wrap {
            width: 64px;
            height: 64px;
            border-radius: 50%;
            background: var(--wi-green-light);
            color: var(--wi-green);
            display: inline-flex;
            align-items: center;
            justify-content: center;
            margin-bottom: 16px;
        }

        .wi-success-title {
            font-size: 24px;
            font-weight: 800;
            color: var(--wi-text);
            margin: 0 0 6px 0;
        }

        .wi-success-desc {
            font-size: 14px;
            color: var(--wi-text-muted);
            margin: 0 0 28px 0;
        }

        .wi-success-grid {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 16px;
            text-align: left;
            background: var(--wi-bg);
            border: 1px solid var(--wi-border);
            border-radius: 14px;
            padding: 20px;
            margin-bottom: 28px;
        }

        @media (max-width: 640px) {
            .wi-success-grid {
                grid-template-columns: 1fr;
            }
        }

        .wi-success-item .lbl {
            font-size: 11px;
            font-weight: 600;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            color: var(--wi-text-muted);
            display: block;
            margin-bottom: 4px;
        }

        .wi-success-item .val {
            font-size: 14px;
            font-weight: 700;
            color: var(--wi-text);
        }

        .wi-success-item .val.highlight {
            color: var(--wi-primary);
        }

        .wi-success-actions {
            display: flex;
            gap: 12px;
            justify-content: center;
            flex-wrap: wrap;
        }

        .wi-btn {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            padding: 10px 18px;
            border-radius: 10px;
            font-size: 14px;
            font-weight: 600;
            text-decoration: none;
            cursor: pointer;
            transition: all 0.2s;
        }

        .wi-btn-primary {
            background: var(--wi-primary);
            color: white;
            border: none;
            box-shadow: var(--wi-btn-shadow);
        }

        .wi-btn-primary:hover {
            background: var(--wi-primary-dark);
        }

        .wi-btn-secondary {
            background: transparent;
            border: 1px solid var(--wi-border);
            color: var(--wi-text);
        }

        .wi-btn-secondary:hover {
            background: var(--wi-hover);
            border-color: var(--wi-text-muted);
        }

        /* Alert Banners */
        .wi-alert {
            display: flex;
            align-items: center;
            gap: 10px;
            padding: 14px 18px;
            border-radius: 12px;
            font-size: 14px;
            font-weight: 600;
            margin-bottom: 20px;
        }

        .wi-alert-error {
            background: var(--wi-red-light);
            color: var(--wi-red);
            border: 1px solid var(--wi-red);
        }

        .wi-alert-success {
            background: var(--wi-green-light);
            color: var(--wi-green);
            border: 1px solid var(--wi-green);
        }

        @media (max-width: 640px) {
            .wi-grid-2 { grid-template-columns: 1fr; }
            .wi-pay-tabs { grid-template-columns: 1fr; }
            .wi-panel { padding: 18px 14px; }
        }

        /* Print Media Styling */
        @media print {
            body { background: #fff !important; color: #000 !important; }
            .admin-sidebar, .admin-topbar-floating, .wi-success-actions, .wi-page-header, .wi-alert { display: none !important; }
            .admin-content { margin: 0 !important; padding: 0 !important; }
            .wi-success-card { box-shadow: none !important; border: 1px solid #000 !important; }
        }
    </style>
</head>
<body>
<div class="admin-layout">
    <?php include 'sidebar.php'; ?>
    <div class="admin-content">
        <div class="admin-topbar-floating">
            <div class="greeting-box">
                <div class="text-muted">Welcome back, 👋</div>
                <div class="admin-name"><?= htmlspecialchars($_SESSION['name'] ?? 'Administrator') ?>!</div>
            </div>
            <?php include '../includes/notifications_dropdown.php'; ?>
        </div>

        <div class="wi-page-header">
            <div class="wi-header-content">
                <div class="wi-eyebrow" style="color: #C8A951 !important;">FRONT DESK OPERATIONS</div>
                <h1 class="wi-page-title">Walk-in Check-in</h1>
                <p class="wi-page-desc">Fast-track front-desk registration for guests without an existing reservation.</p>
            </div>
            <div class="wi-header-badge">
                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><line x1="12" y1="16" x2="12" y2="12"/><line x1="12" y1="8" x2="12.01" y2="8"/></svg>
                <span>Complete guest registration, room assignment, payment, and check-in in one workflow.</span>
            </div>
        </div>

        <?php if ($error): ?>
            <div class="wi-alert wi-alert-error" role="alert">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
                <span><?= htmlspecialchars($error) ?></span>
            </div>
        <?php endif; ?>

        <?php if ($successData): ?>
            <!-- Rich Success State -->
            <div data-admin-enter class="wi-success-card" id="receiptPrintArea">
                <div class="wi-success-icon-wrap">
                    <svg width="32" height="32" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3"><polyline points="20 6 9 17 4 12"/></svg>
                </div>
                <h2 class="wi-success-title">Check-in Successful</h2>
                <p class="wi-success-desc">Guest registration, room assignment, and payment have been finalized.</p>

                <div class="wi-success-grid">
                    <div class="wi-success-item">
                        <span class="lbl">Guest Name</span>
                        <span class="val"><?= htmlspecialchars($successData['guest_name']) ?></span>
                    </div>
                    <div class="wi-success-item">
                        <span class="lbl">Phone Number</span>
                        <span class="val"><?= htmlspecialchars($successData['guest_phone']) ?></span>
                    </div>
                    <div class="wi-success-item">
                        <span class="lbl">Reservation ID</span>
                        <span class="val highlight"><?= htmlspecialchars($successData['res_code']) ?></span>
                    </div>
                    <div class="wi-success-item">
                        <span class="lbl">Room Assigned</span>
                        <span class="val">Room <?= htmlspecialchars($successData['room_number']) ?> (<?= htmlspecialchars($successData['room_type']) ?>)</span>
                    </div>
                    <div class="wi-success-item">
                        <span class="lbl">Stay Duration</span>
                        <span class="val"><?= htmlspecialchars($successData['starts_at'].' → '.$successData['ends_at'].' · '.$successData['stay_label']) ?></span>
                    </div>
                    <div class="wi-success-item">
                        <span class="lbl">Status</span>
                        <span class="val" style="color: var(--wi-green);">✓ <?= $successData['is_today'] ? 'Checked In' : 'Confirmed' ?></span>
                    </div>
                    <div class="wi-success-item">
                        <span class="lbl">Total Paid</span>
                        <span class="val" style="color: var(--wi-green);">₱<?= number_format($successData['total_amount'], 2) ?></span>
                    </div>
                    <div class="wi-success-item">
                        <span class="lbl">Payment Method</span>
                        <span class="val"><?= ucfirst($successData['payment_method']) ?></span>
                    </div>
                    <div class="wi-success-item">
                        <span class="lbl">Transaction / Ref</span>
                        <span class="val"><?= htmlspecialchars($successData['transaction_id']) ?></span>
                    </div>
                </div>

                <div class="wi-success-actions">
                    <a href="reservations.php?search=<?= urlencode($successData['res_code']) ?>" class="wi-btn wi-btn-primary">
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="16" y1="13" x2="8" y2="13"/><line x1="16" y1="17" x2="8" y2="17"/></svg>
                        View Reservation
                    </a>
                    <button type="button" onclick="window.print()" class="wi-btn wi-btn-secondary">
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="6 9 6 2 18 2 18 9"/><path d="M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"/><rect x="6" y="14" width="12" height="8"/></svg>
                        Print / View Receipt
                    </button>
                    <a href="room_board.php" class="wi-btn wi-btn-secondary">
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="3" width="18" height="18" rx="2" ry="2"/><line x1="3" y1="9" x2="21" y2="9"/><line x1="9" y1="21" x2="9" y2="9"/></svg>
                        Go to Room Board
                    </a>
                    <a href="walkin.php" class="wi-btn wi-btn-secondary">
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
                        New Walk-in Check-in
                    </a>
                </div>
            </div>
        <?php endif; ?>

        <!-- Walk-in Check-in Form -->
        <form method="POST" id="walkinForm" style="<?= $successData ? 'display:none;' : '' ?>">
            <div class="wi-container">
                <!-- LEFT COLUMN: Workflow Sections -->
                <div class="wi-workflow">
                    
                    <!-- 1. Guest Information -->
                    <section data-admin-enter class="wi-panel" aria-labelledby="heading-guest">
                        <div class="wi-panel-header">
                            <h2 class="wi-panel-title" id="heading-guest">
                                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>
                                1. Guest Information
                            </h2>
                        </div>
                        <div class="wi-grid-2">
                            <div class="wi-form-group">
                                <label class="wi-label" for="guestName">Full Name *</label>
                                <input type="text" name="guest_name" id="guestName" class="wi-input" placeholder="e.g. Juan dela Cruz" required autocomplete="name" oninput="updateSummary()">
                            </div>
                            <div class="wi-form-group">
                                <label class="wi-label" for="guestPhone">Phone Number *</label>
                                <input type="tel" name="guest_phone" id="guestPhone" class="wi-input" placeholder="09XX-XXX-XXXX" required autocomplete="tel" oninput="updateSummary()">
                                <div class="wi-input-hint">Philippine mobile: 09XX-XXX-XXXX or +63</div>
                            </div>
                        </div>
                        <div class="wi-form-group" style="margin-bottom:0;">
                            <label class="wi-label" for="guestEmail">Email Address <span style="font-weight:normal;text-transform:none;">(Optional)</span></label>
                            <input type="email" name="guest_email" id="guestEmail" class="wi-input" placeholder="guest@example.com" autocomplete="email" oninput="updateSummary()">
                            <div class="wi-input-hint">Optional. If provided, reservation receipts will be sent to this email.</div>
                        </div>
                    </section>

                    <input type="hidden" name="csrf" value="<?= htmlspecialchars(adminCsrf()) ?>">
                    <!-- 2. Room & Stay -->
                    <section data-admin-enter class="wi-panel" aria-labelledby="heading-room">
                        <div class="wi-panel-header">
                            <h2 class="wi-panel-title" id="heading-room">
                                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="4" width="18" height="18" rx="2" ry="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg>
                                2. Room &amp; Stay
                            </h2>
                        </div>
                        <?php stayControls($pdo); ?>
                        <div class="wi-grid-2" data-overnight-dates style="margin-bottom: 12px;">
                            <div class="wi-form-group" style="margin-bottom:0;">
                                <label class="wi-label" for="checkIn">Check-in Date *</label>
                                <input type="text" name="check_in" id="checkIn" class="wi-input flatpickr-input" placeholder="Select check-in date" value="<?= date('Y-m-d') ?>" required>
                            </div>
                            <div class="wi-form-group" style="margin-bottom:0;">
                                <label class="wi-label" for="checkOut">Check-out Date *</label>
                                <input type="text" name="check_out" id="checkOut" class="wi-input flatpickr-input" placeholder="Select check-out date" required>
                            </div>
                        </div>

                        <!-- Stay duration bar -->
                        <div class="wi-stay-bar" id="stayDurationBar" data-overnight-dates>
                            <span>Stay duration:</span>
                            <span class="wi-stay-pill" id="stayDurationPill">
                                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>
                                <span id="stayDurationText">Select check-out date</span>
                            </span>
                        </div>

                        <!-- Room Filter Toolbar -->
                        <div class="wi-filter-bar">
                            <input type="text" id="roomSearch" class="wi-filter-input" placeholder="Search room #..." style="width: 150px;">
                            <select id="roomTypeFilter" class="wi-filter-input" style="cursor: pointer;">
                                <option value="all">All Room Types</option>
                                <option value="standard">Standard</option>
                                <option value="deluxe">Deluxe</option>
                                <option value="suite">Suite</option>
                            </select>
                            <select id="roomFloorFilter" class="wi-filter-input" style="cursor: pointer;">
                                <option value="all">All Floors</option>
                                <option value="1st floor">1st Floor</option>
                                <option value="2nd floor">2nd Floor</option>
                                <option value="3rd floor">3rd Floor</option>
                            </select>
                            <label class="wi-toggle-label">
                                <input type="checkbox" id="readyOnlyToggle" checked onchange="filterRooms()">
                                <span>Ready Only</span>
                            </label>
                        </div>

                        <!-- Room Selection Cards Grid -->
                        <div class="wi-room-grid" id="roomGrid">
                            <?php foreach ($rooms as $rm): ?>
                                <?php
                                $rNum = htmlspecialchars($rm['room_number']);
                                $rType = htmlspecialchars($rm['room_type']);
                                $rTypeLower = strtolower($rm['room_type']);
                                $rFloorLower = strtolower($rm['floor'] ?? '1st floor');
                                $rPrice = floatval($rm['price_per_night']);
                                $rCap = intval($rm['capacity']);
                                $hkStatus = $rm['housekeeping_status'] ?? 'clean';
                                $roomDbStatus = $rm['status'] ?? 'available';
                                ?>
                                <label class="room-label" 
                                       data-id="<?= $rm['id'] ?>"
                                       data-num="<?= $rNum ?>" 
                                       data-type="<?= $rTypeLower ?>" 
                                       data-floor="<?= $rFloorLower ?>"
                                       data-hk="<?= $hkStatus ?>"
                                       data-dbstatus="<?= $roomDbStatus ?>"
                                       id="room_label_<?= $rm['id'] ?>">
                                    <input type="radio" 
                                           name="room_id" 
                                           value="<?= $rm['id'] ?>" 
                                           class="room-radio-input" 
                                           id="room_radio_<?= $rm['id'] ?>"
                                           data-num="<?= $rNum ?>"
                                           data-type="<?= $rType ?>"
                                           data-price="<?= $rPrice ?>"
                                           data-cap="<?= $rCap ?>"
                                           onchange="onRoomSelected(this)">
                                    <div class="room-card-box" id="room_card_<?= $rm['id'] ?>">
                                        <div class="room-card-header">
                                            <div class="room-card-num">Room <?= $rNum ?></div>
                                            <span class="room-select-badge" title="Selected">✓</span>
                                        </div>
                                        <div class="room-card-meta">
                                            <span><?= $rType ?></span>
                                            <span>&bull;</span>
                                            <span>Up to <?= $rCap ?> guest<?= $rCap > 1 ? 's' : '' ?></span>
                                        </div>
                                        <div class="room-card-price">
                                            ₱<?= number_format($rPrice, 2) ?> <span>/ night</span>
                                        </div>
                                        <div class="room-status-badge" id="badge_<?= $rm['id'] ?>">
                                            <!-- Dynamically populated by JS based on stay dates -->
                                            Checking...
                                        </div>
                                        <div class="room-status-reason" id="reason_<?= $rm['id'] ?>"></div>
                                    </div>
                                </label>
                            <?php endforeach; ?>
                        </div>
                    </section>

                    <!-- 3. Discount (Optional) Collapsible Accordion -->
                    <div class="wi-accordion" id="discAccordion">
                        <div class="wi-accordion-summary" onclick="toggleAccordion('discAccordion')">
                            <div class="wi-accordion-title-wrap">
                                <h2 class="wi-accordion-title">
                                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="19" y1="5" x2="5" y2="19"/><circle cx="6.5" cy="6.5" r="2.5"/><circle cx="17.5" cy="17.5" r="2.5"/></svg>
                                    3. Discount (Optional)
                                </h2>
                                <span class="wi-accordion-chip" id="discAccordionChip">No discount applied</span>
                            </div>
                            <svg class="wi-accordion-icon" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="6 9 12 15 18 9"/></svg>
                        </div>
                        <div class="wi-accordion-content">
                            <div class="wi-seg-group">
                                <?php foreach (['none' => 'None', 'senior' => 'Senior (20%)', 'pwd' => 'PWD (20%)', 'child' => 'Child (10%)'] as $val => $label): ?>
                                    <div class="wi-seg-item">
                                        <input type="radio" name="discount_type" id="disc_<?= $val ?>" value="<?= $val ?>" <?= $val === 'none' ? 'checked' : '' ?> onchange="onDiscountChange()">
                                        <label for="disc_<?= $val ?>"><?= $label ?></label>
                                    </div>
                                <?php endforeach; ?>
                            </div>

                            <div class="wi-disc-preview" id="discPreview"></div>

                            <div class="wi-form-group" id="discIdWrap" style="display:none; margin-top: 14px; margin-bottom: 0;">
                                <label class="wi-label" for="discountIdNumber">Senior / PWD ID Number *</label>
                                <input type="text" name="discount_id_number" id="discountIdNumber" class="wi-input" placeholder="e.g. OSCA-2026-10492" oninput="updateSummary()">
                                <div class="wi-input-hint">Required for government-mandated Senior or PWD discounts.</div>
                            </div>
                        </div>
                    </div>

                    <!-- 4. Optional Add-ons Collapsible Accordion -->
                    <div class="wi-accordion" id="addonAccordion">
                        <div class="wi-accordion-summary" onclick="toggleAccordion('addonAccordion')">
                            <div class="wi-accordion-title-wrap">
                                <h2 class="wi-accordion-title">
                                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 16V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16z"/></svg>
                                    4. Optional Add-ons
                                </h2>
                                <span class="wi-accordion-chip" id="addonAccordionChip"><?= count($addons) ?> available · None selected</span>
                            </div>
                            <svg class="wi-accordion-icon" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="6 9 12 15 18 9"/></svg>
                        </div>
                        <div class="wi-accordion-content">
                            <div class="wi-addon-list">
                                <?php foreach ($addons as $addon): ?>
                                    <div class="wi-addon-item" id="addon_wrap_<?= $addon['id'] ?>">
                                        <input type="checkbox" name="addons[]" value="<?= $addon['id'] ?>" class="wi-addon-check-input" id="addon_cb_<?= $addon['id'] ?>" onchange="onAddonToggle(this, <?= $addon['id'] ?>)">
                                        <label class="wi-addon-left" for="addon_cb_<?= $addon['id'] ?>">
                                            <div class="wi-addon-checkbox">
                                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3"><polyline points="20 6 9 17 4 12"/></svg>
                                            </div>
                                            <div class="wi-addon-info">
                                                <div class="wi-addon-title"><?= htmlspecialchars($addon['name']) ?></div>
                                                <div class="wi-addon-desc"><?= htmlspecialchars($addon['description']) ?></div>
                                            </div>
                                        </label>
                                        <div class="wi-addon-controls">
                                            <div class="wi-addon-price">₱<?= number_format($addon['price'], 2) ?> <small><?= htmlspecialchars($addon['price_unit']??'per item') ?></small></div>
                                            <div class="wi-stepper" id="stepper_<?= $addon['id'] ?>">
                                                <button type="button" class="wi-stepper-btn" onclick="stepAddonQty(<?= $addon['id'] ?>, -1)">-</button>
                                                <input type="number" name="addon_qty[<?= $addon['id'] ?>]" id="qty_<?= $addon['id'] ?>" class="wi-stepper-input" value="1" min="1" max="10" readonly data-price="<?= $addon['price'] ?>" data-unit="<?= htmlspecialchars($addon['price_unit']??'per item',ENT_QUOTES) ?>">
                                                <button type="button" class="wi-stepper-btn" onclick="stepAddonQty(<?= $addon['id'] ?>, 1)">+</button>
                                            </div>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    </div>

                    <!-- 5. Payment Details -->
                    <section data-admin-enter class="wi-panel" aria-labelledby="heading-payment">
                        <div class="wi-panel-header">
                            <h2 class="wi-panel-title" id="heading-payment">
                                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="1" y="4" width="22" height="16" rx="2" ry="2"/><line x1="1" y1="10" x2="23" y2="10"/></svg>
                                5. Payment Method
                            </h2>
                        </div>
                        <div class="wi-pay-tabs">
                            <label>
                                <input type="radio" name="payment_method" value="cash" class="wi-pay-radio" checked onchange="onPaymentMethodChange()">
                                <div class="wi-pay-card">
                                    <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="2" y="6" width="20" height="12" rx="2"/><circle cx="12" cy="12" r="2"/><path d="M6 12h.01M18 12h.01"/></svg>
                                    Cash
                                </div>
                            </label>
                            <label>
                                <input type="radio" name="payment_method" value="card" class="wi-pay-radio" onchange="onPaymentMethodChange()">
                                <div class="wi-pay-card">
                                    <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="1" y="4" width="22" height="16" rx="2" ry="2"/><line x1="1" y1="10" x2="23" y2="10"/></svg>
                                    Credit Card
                                </div>
                            </label>
                        </div>

                        <!-- Cash Payment Inputs -->
                        <div class="wi-pay-details" id="payDetailsCash">
                            <div class="wi-grid-2">
                                <div class="wi-form-group" style="margin-bottom:0;">
                                    <label class="wi-label" for="cashTendered">Amount Tendered (₱) *</label>
                                    <input type="number" step="0.01" name="cash_tendered" id="cashTendered" class="wi-input" placeholder="0.00" oninput="calculateCashChange(); updateSummary()">
                                    <button type="button" class="wi-quick-exact" id="btnExactAmount" onclick="setExactCash()">Exact: ₱0.00</button>
                                </div>
                                <div class="wi-form-group" style="margin-bottom:0;">
                                    <label class="wi-label" for="cashChange">Change (₱)</label>
                                    <input type="text" id="cashChange" class="wi-input" style="background:var(--wi-surface); font-weight:700; color:var(--wi-green);" value="₱0.00" readonly>
                                    <div class="wi-input-hint" id="cashChangeHint">Enter cash received from guest.</div>
                                </div>
                            </div>
                        </div>

                        <!-- Card Payment Inputs -->
                        <div class="wi-pay-details" id="payDetailsCard" style="display:none;">
                            <div class="wi-grid-2">
                                <div class="wi-form-group" style="margin-bottom:0;">
                                    <label class="wi-label" for="cardType">Card Network</label>
                                    <select id="cardType" class="wi-input" style="cursor: pointer;">
                                        <option value="visa">Visa</option>
                                        <option value="mastercard">Mastercard</option>
                                        <option value="jcb">JCB</option>
                                        <option value="amex">American Express</option>
                                    </select>
                                </div>
                                <div class="wi-form-group" style="margin-bottom:0;">
                                    <label class="wi-label" for="cardRef">POS Slip / Auth Ref #</label>
                                    <input type="text" name="payment_reference" id="cardRef" class="wi-input" placeholder="e.g. AUTH-849204" oninput="updateSummary()">
                                </div>
                            </div>
                            <div class="wi-input-hint" style="margin-top:10px;">Processed via front-desk wireless terminal. Card slip reference is saved with payment record.</div>
                        </div>

                        <!-- Online Payment Inputs -->
                        <div class="wi-pay-details" id="payDetailsOnline" style="display:none;">
                            <div class="wi-grid-2">
                                <div class="wi-form-group" style="margin-bottom:0;">
                                    <label class="wi-label" for="onlineChannel">Payment Channel</label>
                                    <select id="onlineChannel" class="wi-input" style="cursor: pointer;">
                                        <option value="gcash">GCash</option>
                                        <option value="maya">Maya</option>
                                        <option value="bank">Bank Transfer (BDO / BPI / UB)</option>
                                    </select>
                                </div>
                                <div class="wi-form-group" style="margin-bottom:0;">
                                    <label class="wi-label" for="onlineRef">Reference / Ref # *</label>
                                    <input type="text" id="onlineRef" class="wi-input" placeholder="e.g. 1002 9482 1029" oninput="updateSummary()">
                                </div>
                            </div>
                            <div class="wi-input-hint" style="margin-top:10px; display:flex; align-items:center; gap:6px; color:var(--wi-green);">
                                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="20 6 9 17 4 12"/></svg>
                                <span>Verify payment receipt on front-desk merchant dashboard before completing check-in.</span>
                            </div>
                        </div>
                    </section>
                </div>

                <!-- RIGHT COLUMN: Sticky Booking Summary -->
                <div class="wi-sidebar-col">
                    <div class="wi-sticky-summary">
                        <div class="wi-sum-title">
                            <span>Booking Summary</span>
                            <span class="wi-sum-badge" id="sumStayType">Walk-in</span>
                        </div>

                        <p class="wi-input-hint">Complimentary breakfast for 2 included per room. Selected add-ons below are additional.</p>
                        <div class="wi-sum-row">
                            <span>Guest Name</span>
                            <span class="wi-sum-val sum-empty" id="sumGuest">Not entered</span>
                        </div>
                        <div class="wi-sum-row">
                            <span>Room Assigned</span>
                            <span class="wi-sum-val sum-empty" id="sumRoom">Not selected</span>
                        </div>
                        <div class="wi-sum-row">
                            <span>Room Type</span>
                            <span class="wi-sum-val sum-empty" id="sumType">—</span>
                        </div>
                        <div class="wi-sum-row">
                            <span>Stay Dates</span>
                            <span class="wi-sum-val sum-empty" id="sumDates">Dates not selected</span>
                        </div>
                        <div class="wi-sum-row">
                            <span>Duration</span>
                            <span class="wi-sum-val sum-empty" id="sumNights">—</span>
                        </div>

                        <div class="wi-sum-divider"></div>

                        <div class="wi-sum-row">
                            <span>Room Charges</span>
                            <span class="wi-sum-val" id="sumRoomCost">₱0.00</span>
                        </div>
                        <div class="wi-sum-row" style="color: var(--wi-green);" id="sumDiscRow">
                            <span>Discount</span>
                            <span class="wi-sum-val" id="sumDisc">-₱0.00</span>
                        </div>
                        <div class="wi-sum-row" id="sumAddonRow">
                            <span>Add-ons</span>
                            <span class="wi-sum-val" id="sumAddons">₱0.00</span>
                        </div>

                        <div class="wi-sum-total-box">
                            <span class="wi-sum-total-lbl">Total Amount</span>
                            <span class="wi-sum-total-val" id="sumTotal">₱0.00</span>
                        </div>

                        <div class="wi-sum-row" style="margin-top:14px; margin-bottom:4px;" id="sumPaymentStatusRow">
                            <span id="sumPayLbl">Payment Status</span>
                            <span class="wi-sum-val" id="sumPayVal">Awaiting details</span>
                        </div>

                        <button type="button" class="btn-checkin" id="btnCheckin" disabled onclick="openConfirmModal()">
                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M16 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="8.5" cy="7" r="4"/><polyline points="17 11 19 13 23 9"/></svg>
                            <span id="btnCheckinText">Complete Walk-in Check-in</span>
                        </button>

                        <div class="wi-helper-note" id="btnHelperNote">Select an available clean room and enter guest details.</div>
                    </div>
                </div>
            </div>
        </form>
    </div>
</div>

<!-- Confirmation Modal -->
<div class="wi-modal-backdrop" id="confirmModal" role="dialog" aria-modal="true" aria-labelledby="confirmModalTitle">
    <div class="wi-modal-card">
        <h3 class="wi-modal-title" id="confirmModalTitle">Confirm Walk-in Check-in</h3>
        <p class="wi-modal-subtitle">Please verify guest registration details before final room assignment.</p>

        <div class="wi-modal-list">
            <div class="wi-modal-item">
                <span class="lbl">Guest</span>
                <span class="val" id="modalGuest">—</span>
            </div>
            <div class="wi-modal-item">
                <span class="lbl">Phone</span>
                <span class="val" id="modalPhone">—</span>
            </div>
            <div class="wi-modal-item">
                <span class="lbl">Room Assigned</span>
                <span class="val" id="modalRoom">—</span>
            </div>
            <div class="wi-modal-item">
                <span class="lbl">Stay Dates</span>
                <span class="val" id="modalDates">—</span>
            </div>
            <div class="wi-modal-item">
                <span class="lbl">Duration</span>
                <span class="val" id="modalDuration">—</span>
            </div>
            <div class="wi-modal-item">
                <span class="lbl">Total Amount</span>
                <span class="val" id="modalTotal" style="color:var(--wi-primary); font-size:16px;">₱0.00</span>
            </div>
            <div class="wi-modal-item">
                <span class="lbl">Payment</span>
                <span class="val" id="modalPayment">—</span>
            </div>
        </div>

        <div class="wi-modal-actions">
            <button type="button" class="wi-modal-btn-cancel" onclick="closeConfirmModal()">Cancel</button>
            <button type="button" class="wi-modal-btn-confirm" onclick="submitWalkinForm()">Confirm Check-in</button>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/flatpickr"></script>
<script>
// Active reservations data for dynamic availability verification
window.activeReservations = <?= json_encode($activeReservations) ?>;

let globalTotal = 0;
let globalRoomCost = 0;
let globalDiscAmount = 0;
let globalAddonAmount = 0;
let fpCheckIn, fpCheckOut;

// Format Currency
const fmtPHP = (val) => '₱' + parseFloat(val || 0).toLocaleString('en-PH', {minimumFractionDigits: 2, maximumFractionDigits: 2});

document.addEventListener('DOMContentLoaded', function() {
    // Native date inputs keep booking usable when the calendar CDN is unavailable.
    const datePicker = typeof flatpickr === 'function' ? flatpickr : (selector, options) => {
        const input=document.querySelector(selector);
        const value=date=>{const d=date==='today'?new Date():new Date(date);return d.getFullYear()+'-'+String(d.getMonth()+1).padStart(2,'0')+'-'+String(d.getDate()).padStart(2,'0');};
        input.type='date';input.value=value(options.defaultDate);input.min=value(options.minDate);
        input.addEventListener('change',()=>options.onChange?.([new Date(input.value+'T00:00:00')],input.value));
        return {set:(key,date)=>{if(key==='minDate')input.min=value(date);},setDate:date=>{input.value=value(date);input.dispatchEvent(new Event('change',{bubbles:true}));}};
    };
    // Initialize date controls
    fpCheckIn = datePicker("#checkIn", {
        minDate: "today",
        defaultDate: "today",
        dateFormat: "Y-m-d",
        altInput: true,
        altFormat: "M j, Y",
        onChange: function(selectedDates, dateStr) {
            if (selectedDates[0]) {
                const nextDay = new Date(selectedDates[0]);
                nextDay.setDate(nextDay.getDate() + 1);
                if (fpCheckOut) {
                    fpCheckOut.set('minDate', nextDay);
                }
                const curOut = document.getElementById('checkOut').value;
                if (!curOut || new Date(curOut + 'T00:00:00') <= selectedDates[0]) {
                    if (fpCheckOut) fpCheckOut.setDate(nextDay);
                }
            }
            updateDatesAndAvailability();
            updateSummary();
        }
    });

    fpCheckOut = datePicker("#checkOut", {
        minDate: new Date(Date.now() + 86400000),
        defaultDate: new Date(Date.now() + 86400000),
        dateFormat: "Y-m-d",
        altInput: true,
        altFormat: "M j, Y",
        onChange: function() {
            updateDatesAndAvailability();
            updateSummary();
        }
    });

    // Room Search & Filters
    document.getElementById('roomSearch').addEventListener('input', filterRooms);
    document.getElementById('roomTypeFilter').addEventListener('change', filterRooms);
    document.getElementById('roomFloorFilter').addEventListener('change', filterRooms);

    // Initial availability assessment
    updateDatesAndAvailability();
    updateSummary();
});

// Accordion Toggle
function toggleAccordion(id) {
    const el = document.getElementById(id);
    if (el) el.classList.toggle('is-open');
}

// Recalculate room availability based on check-in and check-out dates
function updateDatesAndAvailability() {
    // The server quote owns availability, including overdue guests and cleaning buffers.
    if(window.reservaCheckStay) { window.reservaCheckStay(); return; }
    document.querySelectorAll('.room-label').forEach(label=>{
        label.dataset.isReady='0';
        const radio=label.querySelector('[name=room_id]'); if(radio)radio.disabled=true;
        const reason=label.querySelector('[id^=reason_]');if(reason)reason.textContent='Checking availability…';
    });
}

function filterRooms() {
    const q = document.getElementById('roomSearch').value.toLowerCase().trim();
    const type = document.getElementById('roomTypeFilter').value;
    const floor = document.getElementById('roomFloorFilter').value;
    const readyOnly = document.getElementById('readyOnlyToggle').checked;

    const labels = document.querySelectorAll('.room-label');
    labels.forEach(lbl => {
        const rNum = lbl.getAttribute('data-num').toLowerCase();
        const rType = lbl.getAttribute('data-type');
        const rFloor = lbl.getAttribute('data-floor');
        const isReady = lbl.getAttribute('data-is-ready') === '1';

        const matchSearch = (!q || rNum.includes(q));
        const matchType = (type === 'all' || rType === type);
        const matchFloor = (floor === 'all' || rFloor === floor);
        const matchReady = (!readyOnly || isReady);

        lbl.style.display = (matchSearch && matchType && matchFloor && matchReady) ? 'block' : 'none';
    });
}

function onRoomSelected(radio) {
    updateSummary();
}

// Discount Handling
function onDiscountChange() {
    const discType = document.querySelector('input[name="discount_type"]:checked')?.value || 'none';
    const chip = document.getElementById('discAccordionChip');
    const preview = document.getElementById('discPreview');
    const idWrap = document.getElementById('discIdWrap');
    const idInput = document.getElementById('discountIdNumber');

    if (discType === 'none') {
        chip.textContent = 'No discount applied';
        chip.classList.remove('has-selection');
        preview.style.display = 'none';
        idWrap.style.display = 'none';
        idInput.required = false;
    } else {
        const labels = {
            senior: 'Senior Citizen (20% off)',
            pwd: 'PWD (20% off)',
            child: 'Child (10% off)'
        };
        chip.textContent = labels[discType] || 'Discount applied';
        chip.classList.add('has-selection');

        if (discType === 'senior' || discType === 'pwd') {
            idWrap.style.display = 'block';
            idInput.required = true;
        } else {
            idWrap.style.display = 'none';
            idInput.required = false;
        }
    }

    updateSummary();
}

// Addon Handling
function onAddonToggle(cb, id) {
    const wrap = document.getElementById('addon_wrap_' + id);
    if (cb.checked) {
        wrap.classList.add('is-selected');
    } else {
        wrap.classList.remove('is-selected');
        document.getElementById('qty_' + id).value = 1;
    }
    updateAddonChip();
    updateSummary();
}

function stepAddonQty(id, delta) {
    const cb = document.getElementById('addon_cb_' + id);
    if (!cb.checked) return;
    const input = document.getElementById('qty_' + id);
    let val = parseInt(input.value, 10) + delta;
    if (val < 1) val = 1;
    if (val > 10) val = 10;
    input.value = val;
    updateAddonChip();
    updateSummary();
}

function updateAddonChip() {
    const checkedBoxes = document.querySelectorAll('.wi-addon-check-input:checked');
    const chip = document.getElementById('addonAccordionChip');
    const totalAddons = document.querySelectorAll('.wi-addon-check-input').length;
    if (checkedBoxes.length === 0) {
        chip.textContent = `${totalAddons} available · None selected`;
        chip.classList.remove('has-selection');
    } else {
        chip.textContent = `${checkedBoxes.length} selected`;
        chip.classList.add('has-selection');
    }
}

// Payment Method Handling
function onPaymentMethodChange() {
    const method = document.querySelector('input[name="payment_method"]:checked')?.value || 'cash';
    document.getElementById('payDetailsCash').style.display = (method === 'cash') ? 'block' : 'none';
    document.getElementById('payDetailsCard').style.display = (method === 'card') ? 'block' : 'none';


    // Transfer payment ref value
    const cardRef = document.getElementById('cardRef');
    const onlineRef = document.getElementById('onlineRef');
    if (method === 'card') { cardRef.name = 'payment_reference'; onlineRef.name = ''; } else { cardRef.name = ''; onlineRef.name = ''; }
    calculateCashChange();
    updateSummary();
}

function setExactCash() {
    document.getElementById('cashTendered').value = globalTotal.toFixed(2);
    calculateCashChange();
    updateSummary();
}

function calculateCashChange() {
    const method = document.querySelector('input[name="payment_method"]:checked')?.value || 'cash';
    if (method !== 'cash') return;

    const tenderedInput = document.getElementById('cashTendered');
    const changeInput = document.getElementById('cashChange');
    const hint = document.getElementById('cashChangeHint');
    const tendered = parseFloat(tenderedInput.value) || 0;

    if (tendered === 0 && globalTotal > 0) {
        changeInput.value = '₱0.00';
        changeInput.style.color = 'var(--wi-text-muted)';
        hint.textContent = 'Enter cash received from guest.';
        hint.style.color = 'var(--wi-text-muted)';
    } else if (tendered >= globalTotal) {
        const change = tendered - globalTotal;
        changeInput.value = fmtPHP(change);
        changeInput.style.color = 'var(--wi-green)';
        hint.textContent = '✓ Full payment covered. Return change to guest.';
        hint.style.color = 'var(--wi-green)';
    } else {
        const short = globalTotal - tendered;
        changeInput.value = 'Short: ' + fmtPHP(short);
        changeInput.style.color = 'var(--wi-red)';
        hint.textContent = 'Tendered amount is less than total balance.';
        hint.style.color = 'var(--wi-red)';
    }
}

// Master Summary Calculation
function updateSummary() {
    const gName = document.getElementById('guestName').value.trim();
    const gPhone = document.getElementById('guestPhone').value.trim();
    const roomRadio = document.querySelector('input[name="room_id"]:checked:not(:disabled)');
    const checkIn = document.getElementById('checkIn').value;
    const checkOut = document.getElementById('checkOut').value;
    const btnCheckin = document.getElementById('btnCheckin');
    const helperNote = document.getElementById('btnHelperNote');

    // Guest placeholder
    const sumGuest = document.getElementById('sumGuest');
    if (gName) {
        sumGuest.textContent = gName;
        sumGuest.classList.remove('sum-empty');
    } else {
        sumGuest.textContent = 'Not entered';
        sumGuest.classList.add('sum-empty');
    }

    // Room placeholder
    const sumRoom = document.getElementById('sumRoom');
    const sumType = document.getElementById('sumType');
    if (roomRadio) {
        sumRoom.textContent = `Room ${roomRadio.dataset.num}`;
        sumRoom.classList.remove('sum-empty');
        sumType.textContent = roomRadio.dataset.type;
        sumType.classList.remove('sum-empty');
    } else {
        sumRoom.textContent = 'Not selected';
        sumRoom.classList.add('sum-empty');
        sumType.textContent = '—';
        sumType.classList.add('sum-empty');
    }

    // Dates & duration calculation
    const sumDates = document.getElementById('sumDates');
    const sumNights = document.getElementById('sumNights');
    let nights = 0;

    if (checkIn && checkOut) {
        const ci = new Date(checkIn + 'T00:00:00');
        const co = new Date(checkOut + 'T00:00:00');
        if (co > ci) {
            nights = Math.max(1, Math.round((co - ci) / 86400000));
            const ciFmt = ci.toLocaleDateString('en-US', { month: 'short', day: 'numeric' });
            const coFmt = co.toLocaleDateString('en-US', { month: 'short', day: 'numeric' });
            sumDates.textContent = `${ciFmt} → ${coFmt}`;
            sumDates.classList.remove('sum-empty');
            sumNights.textContent = `${nights} Night${nights > 1 ? 's' : ''}`;
            sumNights.classList.remove('sum-empty');
        } else {
            sumDates.textContent = 'Invalid dates';
            sumNights.textContent = '—';
        }
    } else {
        sumDates.textContent = 'Dates not selected';
        sumDates.classList.add('sum-empty');
        sumNights.textContent = '—';
        sumNights.classList.add('sum-empty');
    }

    if (window.reservaStayQuote) {
        nights=window.reservaStayQuote.nights;
        sumNights.textContent=window.reservaStayQuote.label;
        sumDates.textContent=window.reservaStayQuote.starts_at+' → '+window.reservaStayQuote.ends_at;
    }

    // Financial math
    const roomPrice = roomRadio ? parseFloat(roomRadio.dataset.price) : 0;
    globalRoomCost = window.reservaStayQuote?.room_subtotal_snapshot ?? roomPrice * (nights || 1);

    const discType = document.querySelector('input[name="discount_type"]:checked')?.value || 'none';
    const discPercent = {senior: 20, pwd: 20, child: 10, none: 0}[discType] || 0;
    globalDiscAmount = globalRoomCost * (discPercent / 100);
    const subtotal = globalRoomCost - globalDiscAmount;

    // Addons
    globalAddonAmount = 0;
    document.querySelectorAll('.wi-addon-check-input:checked').forEach(cb => {
        const qtyInput = document.getElementById('qty_' + cb.value);
        const price = parseFloat(qtyInput.dataset.price);
        const qty = parseInt(qtyInput.value, 10);
        const unit = (qtyInput.dataset.unit || 'per item').toLowerCase();
        const recurring = unit.includes('night') || unit === 'per day';
        const shortStay = document.getElementById('stay_type')?.value === 'short';
        globalAddonAmount += price * qty * (recurring && !shortStay ? (nights || 1) : 1);
    });

    globalTotal = Math.max(0, subtotal + globalAddonAmount);

    // Update UI numbers
    document.getElementById('sumRoomCost').textContent = fmtPHP(globalRoomCost);
    document.getElementById('sumDisc').textContent = globalDiscAmount > 0 ? '-' + fmtPHP(globalDiscAmount) : '₱0.00';
    document.getElementById('sumAddons').textContent = fmtPHP(globalAddonAmount);
    document.getElementById('sumTotal').textContent = fmtPHP(globalTotal);
    document.getElementById('btnExactAmount').textContent = 'Exact: ' + fmtPHP(globalTotal);

    // Discount preview update
    const preview = document.getElementById('discPreview');
    if (discType !== 'none' && globalRoomCost > 0) {
        preview.textContent = `Discount applied: -${fmtPHP(globalDiscAmount)} (${discPercent}% off room rate)`;
        preview.style.display = 'block';
    } else {
        preview.style.display = 'none';
    }

    // Payment validation & Status
    const payMethod = document.querySelector('input[name="payment_method"]:checked')?.value || 'cash';
    const cashTendered = parseFloat(document.getElementById('cashTendered').value) || 0;
    const cardRefVal = document.getElementById('cardRef').value.trim();
    const onlineRefVal = document.getElementById('onlineRef').value.trim();
    const discIdVal = document.getElementById('discountIdNumber').value.trim();

    const sumPayVal = document.getElementById('sumPayVal');
    let isPaymentValid = false;

    if (payMethod === 'cash') {
        if (cashTendered >= globalTotal && globalTotal > 0) {
            sumPayVal.textContent = 'Fully Covered (Cash)';
            sumPayVal.style.color = 'var(--wi-green)';
            isPaymentValid = true;
        } else if (cashTendered > 0) {
            sumPayVal.textContent = 'Insufficient Cash';
            sumPayVal.style.color = 'var(--wi-red)';
            isPaymentValid = false;
        } else {
            sumPayVal.textContent = 'Awaiting Cash';
            sumPayVal.style.color = 'var(--wi-text-muted)';
            isPaymentValid = false;
        }
    } else if (payMethod === 'card') {
        sumPayVal.textContent = 'Credit Card Selected';
        sumPayVal.style.color = 'var(--wi-primary)';
        isPaymentValid = true;

    // Discount ID validation if required
    let isDiscountValid = true;
    if ((discType === 'senior' || discType === 'pwd') && !discIdVal) {
        isDiscountValid = false;
    }

    // Can submit?
    const isReadyToSubmit = (
        Boolean(gName) &&
        Boolean(gPhone) &&
        Boolean(roomRadio) &&
        nights > 0 && window.reservaStayValid &&
        globalTotal > 0 &&
        isPaymentValid &&
        isDiscountValid
    );

    btnCheckin.disabled = !isReadyToSubmit;

    if (!gName) {
        helperNote.textContent = 'Enter guest full name to continue.';
    } else if (!gPhone) {
        helperNote.textContent = 'Enter guest phone number to continue.';
    } else if (!roomRadio) {
        helperNote.textContent = 'Select an available clean room from the grid.';
    } else if (nights < 1) {
        helperNote.textContent = 'Select valid check-in and check-out dates.';
    } else if (!window.reservaStayValid) {
        helperNote.textContent = 'Check availability for the selected stay before continuing.';
    } else if (!isDiscountValid) {
        helperNote.textContent = 'Enter the Senior/PWD ID Number to verify discount.';
    } else if (!isPaymentValid) {
        if (payMethod === 'cash') {
            helperNote.textContent = `Enter cash tendered (minimum ${fmtPHP(globalTotal)}).`;
        } else {
            helperNote.textContent = 'Enter the payment transaction reference.';
        }
    } else {
        helperNote.textContent = 'All details verified. Click to complete check-in.';
    }

    if (!window.reservaStayValid) {
        ['sumRoomCost', 'sumDisc', 'sumAddons', 'sumTotal'].forEach(id => document.getElementById(id).textContent = '—');
    }
    calculateCashChange();
}

// Confirmation Modal
function openConfirmModal() {
    const gName = document.getElementById('guestName').value.trim();
    const gPhone = document.getElementById('guestPhone').value.trim();
    const roomRadio = document.querySelector('input[name="room_id"]:checked');
    const checkIn = document.getElementById('checkIn').value;
    const checkOut = document.getElementById('checkOut').value;
    const payMethod = document.querySelector('input[name="payment_method"]:checked').value;
    const cashTendered = parseFloat(document.getElementById('cashTendered').value) || 0;

    const ci = new Date(checkIn + 'T00:00:00');
    const co = new Date(checkOut + 'T00:00:00');
    const nights = Math.max(1, Math.round((co - ci) / 86400000));

    document.getElementById('modalGuest').textContent = gName;
    document.getElementById('modalPhone').textContent = gPhone;
    document.getElementById('modalRoom').textContent = `Room ${roomRadio.dataset.num} · ${roomRadio.dataset.type}`;
    document.getElementById('modalDates').textContent = `${ci.toLocaleDateString('en-US', {month:'short', day:'numeric', year:'numeric'})} – ${co.toLocaleDateString('en-US', {month:'short', day:'numeric', year:'numeric'})}`;
    document.getElementById('modalDuration').textContent = `${nights} night${nights > 1 ? 's' : ''}`;
    document.getElementById('modalTotal').textContent = fmtPHP(globalTotal);

    let payText = '';
    if (payMethod === 'cash') {
        const change = Math.max(0, cashTendered - globalTotal);
        payText = `Cash · ${fmtPHP(cashTendered)} Tendered (Change: ${fmtPHP(change)})`;
    } else if (payMethod === 'card') {
        payText = 'Credit Card · Fully Paid';
    } else {
        payText = 'Online Payment · Fully Paid';
    }
    document.getElementById('modalPayment').textContent = payText;

    document.getElementById('confirmModal').classList.add('is-active');
}

function closeConfirmModal() {
    document.getElementById('confirmModal').classList.remove('is-active');
}

function submitWalkinForm() {
    closeConfirmModal();
    const form = document.getElementById('walkinForm');
    const btn = document.getElementById('btnCheckin');
    btn.disabled = true;
    btn.innerHTML = '<span class="spinner-border spinner-border-sm" style="display:inline-block; width:16px; height:16px; border:2px solid #fff; border-top-color:transparent; border-radius:50%; animation: wiSpin 0.6s linear infinite; margin-right:6px;"></span> Processing Check-in...';
    if (!window.reservaStayValid) { closeConfirmModal(); window.reservaCheckStay?.(); return; }
    form.requestSubmit();
}

// Close modal on escape
document.addEventListener('keydown', function(e) {
    if (e.key === 'Escape') closeConfirmModal();
});
</script>
<style>
@keyframes wiSpin {
    to { transform: rotate(360deg); }
}
</style>
</body>
</html>
