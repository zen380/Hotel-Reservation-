<?php
/**
 * RESERVA Official Receipt Image (PNG) Generator
 * Generates an elegant, high-resolution official hotel guest folio receipt.
 */
require_once __DIR__.'/includes/stays.php';
require_once __DIR__.'/includes/amenities.php';

function generateReceiptPng($pdo, $reservationId) {
    if (!extension_loaded('gd')) return false;

    // Fetch reservation details
    $stmt = $pdo->prepare("
        SELECT r.*, u.name, u.email, u.phone, rm.room_number, rm.room_type, rm.price_per_night, rm.floor,
               (SELECT payment_method FROM reserva_payments WHERE reservation_id = r.id AND status='paid' ORDER BY payment_date DESC LIMIT 1) as payment_method,
               (SELECT transaction_id FROM reserva_payments WHERE reservation_id = r.id AND status='paid' ORDER BY payment_date DESC LIMIT 1) as transaction_id,
               (SELECT invoice_id FROM reserva_payments WHERE reservation_id = r.id AND status='paid' ORDER BY payment_date DESC LIMIT 1) as invoice_id,
               (SELECT payment_date FROM reserva_payments WHERE reservation_id = r.id AND status='paid' ORDER BY payment_date DESC LIMIT 1) as payment_date
        FROM reserva_reservations r
        JOIN reserva_users u ON r.user_id = u.id
        JOIN reserva_rooms rm ON r.room_id = rm.id
        WHERE r.id = ?
    ");
    $stmt->execute([$reservationId]);
    $res = $stmt->fetch();
    if (!$res) return false;

    // Fetch add-ons
    $addonStmt = $pdo->prepare("
        SELECT ra.quantity, ra.subtotal, a.name 
        FROM reserva_reservation_addons ra 
        JOIN reserva_addons a ON ra.addon_id = a.id 
        WHERE ra.reservation_id = ?
    ");
    $addonStmt->execute([$reservationId]);
    $addons = array_merge([['name'=>'Complimentary breakfast (included)','quantity'=>2,'subtotal'=>0]],$addonStmt->fetchAll(),amenityBilledRows($pdo,(int)$reservationId));

    // Calculations
    $nights = max(1, (new DateTime($res['check_out']))->diff(new DateTime($res['check_in']))->days);
    $refId = RES_PREFIX . str_pad($reservationId, 6, '0', STR_PAD_LEFT);
    $invId = !empty($res['invoice_id']) ? $res['invoice_id'] : (INV_PREFIX . date('Ymd') . '-' . str_pad($reservationId, 4, '0', STR_PAD_LEFT));

    $paidStmt = $pdo->prepare("SELECT COALESCE(SUM(amount), 0) FROM reserva_payments WHERE reservation_id = ? AND status='paid'");
    $paidStmt->execute([$reservationId]);
    $paidAmount = floatval($paidStmt->fetchColumn());
    if ($paidAmount <= 0) return false;
    $totalAmount = floatval($res['total_amount']);
    $remainingBal = max(0, $totalAmount - $paidAmount);
    $isFullyPaid = ($remainingBal <= 0);

    // Font selection
    $fontDir = __DIR__ . '/assets/fonts/';
    $fontBold = file_exists($fontDir . 'font-bold.ttf') ? $fontDir . 'font-bold.ttf' : 'C:/Windows/Fonts/arialbd.ttf';
    $fontReg  = file_exists($fontDir . 'font-regular.ttf') ? $fontDir . 'font-regular.ttf' : 'C:/Windows/Fonts/arial.ttf';
    $useTtf   = file_exists($fontBold) && file_exists($fontReg);

    // Canvas size
    $width  = 800;
    $height = 1140 + count($addons) * 34;
    $im = imagecreatetruecolor($width, $height);

    // Color definitions
    $cBg         = imagecolorallocate($im, 248, 250, 252); // #F8FAFC
    $cWhite      = imagecolorallocate($im, 255, 255, 255);
    $cHeader     = imagecolorallocate($im, 15, 23, 42);    // #0F172A
    $cGold       = imagecolorallocate($im, 200, 169, 81);  // #C8A951
    $cGoldDark   = imagecolorallocate($im, 179, 142, 40);  // #B38E28
    $cTextDark   = imagecolorallocate($im, 15, 23, 42);    // #0F172A
    $cTextMuted  = imagecolorallocate($im, 100, 116, 139); // #64748B
    $cBorder     = imagecolorallocate($im, 226, 232, 240); // #E2E8F0
    $cGreen      = imagecolorallocate($im, 16, 185, 129);  // #10B981
    $cGreenBg    = imagecolorallocate($im, 236, 253, 245); // #ECFDF5
    $cGreenBorder= imagecolorallocate($im, 167, 243, 208); // #A7F3D0
    $cCardBg     = imagecolorallocate($im, 255, 255, 255);

    // Fill background
    imagefilledrectangle($im, 0, 0, $width, $height, $cBg);

    // Outer luxury border
    imagesetthickness($im, 2);
    imagerectangle($im, 16, 16, $width - 16, $height - 16, $cBorder);

    // Top Brand Bar (Dark Slate)
    imagefilledrectangle($im, 16, 16, $width - 16, 130, $cHeader);
    // Gold accent stripe under header
    imagefilledrectangle($im, 16, 126, $width - 16, 130, $cGold);

    // Helper text renderer
    $drawText = function($text, $size, $x, $y, $color, $bold = false) use ($im, $useTtf, $fontBold, $fontReg) {
        if ($useTtf) {
            $f = $bold ? $fontBold : $fontReg;
            imagettftext($im, $size, 0, (int)$x, (int)$y, $color, $f, $text);
        } else {
            $fontIdx = $bold ? 5 : 4;
            imagestring($im, $fontIdx, (int)$x, (int)($y - 14), $text, $color);
        }
    };

    // Header Content
    $hotelTitle = defined('HOTEL_NAME') ? HOTEL_NAME : 'RESERVA';
    $drawText(strtoupper($hotelTitle), 20, 44, 62, $cGold, true);
    $drawText("HOTEL & RESORT · OFFICIAL GUEST RECEIPT", 10.5, 44, 88, $cWhite, false);
    $drawText("VAT REG. TIN: 009-482-192-000 · Tel: +63 (2) 8812-4900", 9, 44, 108, $cTextMuted, false);

    // Header Right: Reference & Date
    $dateIssued = !empty($res['payment_date']) ? date('M d, Y', strtotime($res['payment_date'])) : date('M d, Y');
    $drawText("RECEIPT #: " . $invId, 11, 520, 62, $cWhite, true);
    $drawText("BOOKING REF: " . $refId, 10.5, 520, 84, $cGold, true);
    $drawText("ISSUED: " . $dateIssued, 9.5, 520, 106, $cTextMuted, false);

    // Status Banner Pill
    $badgeY = 154;
    imagefilledrectangle($im, 40, $badgeY, $width - 40, $badgeY + 44, $cGreenBg);
    imagerectangle($im, 40, $badgeY, $width - 40, $badgeY + 44, $cGreenBorder);
    
    // Draw vector checkmark
    imagesetthickness($im, 3);
    imageline($im, 62, $badgeY + 22, 68, $badgeY + 29, $cGreen);
    imageline($im, 68, $badgeY + 29, 78, $badgeY + 16, $cGreen);
    imagesetthickness($im, 1);
    
    $badgeText = $isFullyPaid ? "OFFICIAL RECEIPT · PAYMENT CONFIRMED IN FULL" : (($res['status']??'')==='checked_in' ? "PAYMENT RECEIVED · BALANCE DUE AT FRONT DESK" : "OFFICIAL RECEIPT · DOWNPAYMENT CONFIRMED (BALANCE DUE AT CHECK-IN)");
    $drawText($badgeText, 11, 88, $badgeY + 28, $cGreen, true);

    // Card 1: Guest & Stay Details
    $card1Y = 216;
    imagefilledrectangle($im, 40, $card1Y, $width - 40, $card1Y + 220, $cCardBg);
    imagerectangle($im, 40, $card1Y, $width - 40, $card1Y + 220, $cBorder);
    
    // Card 1 Header
    $drawText("GUEST & RESERVATION DETAILS", 11, 60, $card1Y + 30, $cGoldDark, true);
    imageline($im, 60, $card1Y + 42, $width - 60, $card1Y + 42, $cBorder);

    // Left Column: Guest info
    $drawText("Guest Name:", 10, 60, $card1Y + 74, $cTextMuted, false);
    $drawText($res['name'], 11.5, 170, $card1Y + 74, $cTextDark, true);

    $drawText("Contact No:", 10, 60, $card1Y + 104, $cTextMuted, false);
    $drawText($res['phone'] ?: 'N/A', 11, 170, $card1Y + 104, $cTextDark, false);

    $drawText("Email Address:", 10, 60, $card1Y + 134, $cTextMuted, false);
    $drawText($res['email'], 10.5, 170, $card1Y + 134, $cTextDark, false);

    $drawText("Guests:", 10, 60, $card1Y + 164, $cTextMuted, false);
    $guestsStr = $res['adults'] . ' Adult' . ($res['adults'] > 1 ? 's' : '') . ($res['children'] > 0 ? ', ' . $res['children'] . ' Child' : '');
    $drawText($guestsStr, 11, 170, $card1Y + 164, $cTextDark, false);

    $drawText("Pay Method:", 10, 60, $card1Y + 194, $cTextMuted, false);
    $methodStr = !empty($res['payment_method']) ? htmlspecialchars_decode($res['payment_method']) : 'Online Payment (PayMongo)';
    $drawText($methodStr, 11, 170, $card1Y + 194, $cGoldDark, true);

    // Right Column: Room & Stay info
    $drawText("Room Assigned:", 10, 430, $card1Y + 74, $cTextMuted, false);
    $drawText("Room " . $res['room_number'] . " (" . $res['room_type'] . ")", 11.5, 550, $card1Y + 74, $cTextDark, true);

    $drawText("Check-in Date:", 10, 430, $card1Y + 104, $cTextMuted, false);
    $drawText(stayBounds($res)[0]->format('M d, Y (g:i A)'), 11, 550, $card1Y + 104, $cTextDark, true);

    $drawText("Check-out Date:", 10, 430, $card1Y + 134, $cTextMuted, false);
    $drawText(stayBounds($res)[1]->format('M d, Y (g:i A)'), 11, 550, $card1Y + 134, $cTextDark, true);

    $drawText("Duration:", 10, 430, $card1Y + 164, $cTextMuted, false);
    $drawText(stayLabel($res), 11, 550, $card1Y + 164, $cTextDark, false);

    $drawText("Transaction ID:", 10, 430, $card1Y + 194, $cTextMuted, false);
    $txnRef = !empty($res['transaction_id']) ? $res['transaction_id'] : 'TXN-' . substr(md5($reservationId), 0, 10);
    $drawText(substr($txnRef, 0, 20), 10, 550, $card1Y + 194, $cTextMuted, false);

    // Card 2: Financial Itemized Breakdown
    $card2Y = 456;
    imagefilledrectangle($im, 40, $card2Y, $width - 40, $card2Y + 490, $cCardBg);
    imagerectangle($im, 40, $card2Y, $width - 40, $card2Y + 490, $cBorder);

    $drawText("BILLING SUMMARY & PAYMENT FOLIO", 11, 60, $card2Y + 30, $cGoldDark, true);
    imageline($im, 60, $card2Y + 42, $width - 60, $card2Y + 42, $cBorder);

    // Table Header
    imagefilledrectangle($im, 60, $card2Y + 54, $width - 60, $card2Y + 82, imagecolorallocate($im, 241, 245, 249));
    $drawText("DESCRIPTION", 9.5, 75, $card2Y + 73, $cTextMuted, true);
    $drawText("QTY / DURATION", 9.5, 450, $card2Y + 73, $cTextMuted, true);
    $drawText("AMOUNT (PHP)", 9.5, 630, $card2Y + 73, $cTextMuted, true);

    $rowY = $card2Y + 112;

    // Row 1: Room charges
    $roomSubtotal = stayRoomTotal($res);
    $drawText("Room Accommodation (" . $res['room_type'] . ")", 11, 75, $rowY, $cTextDark, false);
    $drawText(stayLabel($res), 10.5, 470, $rowY, $cTextMuted, false);
    $drawText("PHP " . number_format($roomSubtotal, 2), 11, 630, $rowY, $cTextDark, true);
    imageline($im, 60, $rowY + 10, $width - 60, $rowY + 10, $cBorder);
    $rowY += 34;

    // Row 2: Discount if applicable
    $discAmt = floatval($res['discount_amount'] ?? 0);
    if ($discAmt > 0) {
        $drawText("Promotional / Privilege Discount (" . ucfirst($res['discount_type'] ?? '') . ")", 10.5, 75, $rowY, $cGreen, false);
        $drawText("Applied", 10.5, 470, $rowY, $cGreen, false);
        $drawText("-PHP " . number_format($discAmt, 2), 11, 630, $rowY, $cGreen, true);
        imageline($im, 60, $rowY + 10, $width - 60, $rowY + 10, $cBorder);
        $rowY += 34;
    }

    // Row 3: Add-ons
    if (!empty($addons)) {
        foreach ($addons as $ad) {
            $itemLabel="• ".$ad['name'];
            if($useTtf) {
                while(mb_strlen($itemLabel)>3) {$box=imagettfbbox(10.5,0,$fontReg,$itemLabel);if($box[2]-$box[0]<=365)break;$itemLabel=mb_substr($itemLabel,0,-2).'…';}
            } else $itemLabel=mb_strimwidth($itemLabel,0,43,'...');
            $drawText($itemLabel, 10.5, 75, $rowY, $cTextDark, false);
            $drawText("Qty: " . $ad['quantity'], 10.5, 470, $rowY, $cTextMuted, false);
            $drawText("PHP " . number_format($ad['subtotal'], 2), 10.5, 630, $rowY, $cTextDark, false);
            imageline($im, 60, $rowY + 10, $width - 60, $rowY + 10, $cBorder);
            $rowY += 34;
        }
    }

    // Row 4: Taxes
    $receiptTax=max(0,round($totalAmount-($roomSubtotal-$discAmt+array_sum(array_column($addons,'subtotal'))),2));
    $drawText("Tax / service charge", 10, 75, $rowY, $cTextMuted, false);
    $drawText($receiptTax>0?"Recorded":"Not charged", 10, 470, $rowY, $cTextMuted, false);
    $drawText("PHP ".number_format($receiptTax,2), 10.5, 630, $rowY, $cTextMuted, false);
    imageline($im, 60, $rowY + 10, $width - 60, $rowY + 10, $cBorder);
    $rowY += 38;

    // Total Reservation Row
    $drawText("TOTAL RESERVATION DUE:", 12, 75, $rowY, $cTextDark, true);
    $drawText("PHP " . number_format($totalAmount, 2), 13, 610, $rowY, $cTextDark, true);
    imageline($im, 60, $rowY + 10, $width - 60, $rowY + 10, $cBorder);
    $rowY += 36;

    // Total Paid Surface
    imagefilledrectangle($im, 60, $rowY - 8, $width - 60, $rowY + 40, imagecolorallocate($im, 254, 243, 199)); // Light gold tint
    imagerectangle($im, 60, $rowY - 8, $width - 60, $rowY + 40, $cGold);
    $drawText("AMOUNT PAID (CONFIRMED):", 12.5, 75, $rowY + 22, $cGoldDark, true);
    $drawText("PHP " . number_format($paidAmount, 2), 15, 600, $rowY + 22, $cGoldDark, true);
    $rowY += 66;

    // Balance Row
    if ($remainingBal <= 0) {
        $drawText("OUTSTANDING BALANCE:", 11, 75, $rowY, $cGreen, true);
        $drawText("PHP 0.00 (SETTLED IN FULL)", 11.5, 520, $rowY, $cGreen, true);
    } else {
        $drawText(($res['status']??'')==='checked_in'?"REMAINING BALANCE (FRONT DESK):":"REMAINING BALANCE (DUE UPON CHECK-IN):", 11, 75, $rowY, imagecolorallocate($im, 220, 38, 38), true);
        $drawText("PHP " . number_format($remainingBal, 2), 12, 600, $rowY, imagecolorallocate($im, 220, 38, 38), true);
    }

    // Bottom Watermark & Security Seal
    $footY = 1000;
    imageline($im, 40, $footY, $width - 40, $footY, $cBorder);
    $drawText("OFFICIAL VOUCHER · Electronically Generated Guest Folio · Secured by RESERVA Hospitality System", 9, 85, $footY + 30, $cTextMuted, false);
    $drawText("Please present this receipt or reference " . $refId . " at the front desk upon arrival. Valid ID required.", 9, 115, $footY + 50, $cTextMuted, false);
    $drawText("Thank you for choosing RESERVA. We look forward to welcoming you!", 9.5, 160, $footY + 75, $cGoldDark, true);

    // Capture buffer
    ob_start();
    imagepng($im, null, 9);
    $pngData = ob_get_clean();
    imagedestroy($im);

    return $pngData;
}
