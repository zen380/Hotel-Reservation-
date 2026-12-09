<?php
require_once '../config/db.php';
require_once '../includes/auth.php';
require_once '../includes/mailer.php';
requireLogin(); requireAdmin();
require_once __DIR__.'/../includes/admin_operations.php';
$activeBookingSql=adminActiveBookingSql();
require_once '../includes/discount_verification.php';
require_once '../includes/stays.php';
require_once '../includes/amenities.php';

// Handle status update
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try { discountCheckCsrf($_POST); }
    catch (RuntimeException $e) {
        http_response_code(403); exit(htmlspecialchars($e->getMessage()));
    }
    $id = intval($_POST['id'] ?? 0);
    $action = $_POST['action'] ?? '';
    if ($action === 'checkin') {
        try {
            discountAdminAction($pdo, (int)$_SESSION['user_id'], $id, $action, $_POST);
            header('Location: reservations.php?msg=updated', true, 303);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log('Reservation check-in failed [booking '.$id.']: '.$e->getMessage());
            $message = $e instanceof RuntimeException && !($e instanceof PDOException)
                ? $e->getMessage() : 'Check-in could not be saved. Please try again or contact the hotel administrator.';
            $_SESSION['reservation_error'] = $message;
            header('Location: reservations.php', true, 303);
        }
        exit;
    }
    
    try {
        $pdo->beginTransaction();
        $lookup=$pdo->prepare('SELECT * FROM reserva_reservations WHERE id=?');$lookup->execute([$id]);$inventoryBooking=$lookup->fetch(PDO::FETCH_ASSOC);
        if (!$inventoryBooking) throw new RuntimeException('Reservation not found.');
        stayLockRoom($pdo,(int)$inventoryBooking['room_id']);
        $lookup=$pdo->prepare('SELECT * FROM reserva_reservations WHERE id=? FOR UPDATE');$lookup->execute([$id]);$inventoryBooking=$lookup->fetch(PDO::FETCH_ASSOC);
        if (in_array($action,['checkout','complete'],true) && $inventoryBooking['status']!=='checked_in') throw new RuntimeException('This guest is no longer checked in. Refresh the reservation.');
        if (in_array($action,['confirm','verify_payment'],true)) {
            if (!in_array($inventoryBooking['status'],['pending','confirmed'],true)) throw new RuntimeException('Only active reservations can be confirmed.');
            if (($inventoryBooking['stay_type']??'overnight')==='short' && stayBounds($inventoryBooking)[1]<=stayNow()) throw new RuntimeException('This short-stay slot has expired. Review it with the guest.');
            stayAssertAvailable($pdo,(int)$inventoryBooking['room_id'],$inventoryBooking,$id);
        }
        $resUser = $pdo->prepare("SELECT user_id FROM reserva_reservations WHERE id = ?");
        $resUser->execute([$id]);
        $u_id = $resUser->fetchColumn();
        
        if ($action === 'confirm' || $action === 'verify_payment') {
            $resStmt = $pdo->prepare("SELECT total_amount, downpayment_amount, is_advance_booking, room_id, status, payment_status FROM reserva_reservations WHERE id = ?");
            $resStmt->execute([$id]);
            $resData = $resStmt->fetch(PDO::FETCH_ASSOC);

            $payCheck = $pdo->prepare("SELECT COALESCE(SUM(amount), 0) FROM reserva_payments WHERE reservation_id = ? AND status = 'paid'");
            $payCheck->execute([$id]);
            $alreadyPaid = (float)$payCheck->fetchColumn();

            $totAmt = (float)($resData['total_amount'] ?? 0);
            $downAmt = (float)($resData['downpayment_amount'] ?? 0);
            $isAdv = !empty($resData['is_advance_booking']);

            if ($alreadyPaid < $totAmt) {
                $methodSelected = trim($_POST['payment_method'] ?? 'Front Desk');
                $refNum = trim($_POST['ref_number'] ?? '');
                if (empty($refNum)) {
                    $refNum = 'TXN-ADM-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(3)));
                }
                $amtToRecord = ($isAdv && $downAmt > 0 && $alreadyPaid < $downAmt) ? min($downAmt, $totAmt - $alreadyPaid) : ($totAmt - $alreadyPaid);
                if ($amtToRecord > 0) {
                    $invId = INV_PREFIX . date('Ymd') . '-' . str_pad($id, 4, '0', STR_PAD_LEFT);
                    $pdo->prepare("
                        INSERT INTO reserva_payments (reservation_id, amount, payment_method, status, transaction_id, invoice_id, paymongo_ref, payment_date)
                        VALUES (?, ?, ?, 'paid', ?, ?, ?, NOW())
                    ")->execute([$id, $amtToRecord, $methodSelected, $refNum, $invId, 'ADMIN-' . $refNum]);
                    $alreadyPaid += $amtToRecord;
                }
            }

            $newPayStatus = ($alreadyPaid >= ($totAmt - 0.01)) ? 'paid' : ($alreadyPaid > 0 ? 'partial' : 'pending');

            $pdo->prepare("
                UPDATE reserva_reservations 
                SET status = 'confirmed',
                    payment_status = ?,
                    downpayment_status = CASE WHEN is_advance_booking = 1 THEN 'paid' ELSE 'not_required' END
                WHERE id = ?
            ")->execute([$newPayStatus, $id]);

            if (stayReady($pdo)) $pdo->prepare('UPDATE reserva_reservations SET needs_review=0,hold_expires_at=NULL WHERE id=?')->execute([$id]);

            $pdo->prepare("
                INSERT INTO reserva_notifications 
                (user_id, target_role, reservation_id, category, title, message, action_url, action_label, sent_at, is_read)
                VALUES (?, 'user', ?, 'bookings', 'Reservation Confirmed', ?, 'invoice.php?id=' . ?, 'View Invoice', NOW(), 0)
            ")->execute([$u_id, $id, "Your reservation #$id has been confirmed by hotel administration.", $id]);

            if (file_exists('../vendor/autoload.php')) {
                try {
                    @sendBookingConfirmation($pdo, $id);
                } catch (Throwable $mailEx) {
                    error_log("Confirmation mail error: " . $mailEx->getMessage());
                }
            }
        } elseif ($action === 'checkout' || $action === 'complete') {
            amenityAssertCheckout($pdo,$inventoryBooking);
            $pdo->prepare("UPDATE reserva_reservations SET status = 'completed', checked_out_at = NOW() WHERE id = ?")->execute([$id]);
            $r = $pdo->prepare("SELECT room_id FROM reserva_reservations WHERE id = ?"); $r->execute([$id]); $r = $r->fetch();
            $pdo->prepare("UPDATE reserva_rooms SET status = 'available', housekeeping_status = 'used' WHERE id = ?")->execute([$r['room_id']]);
            $pdo->prepare("
                INSERT INTO reserva_notifications 
                (user_id, target_role, reservation_id, category, title, message, action_url, action_label, sent_at, is_read) 
                VALUES (?, 'user', ?, 'checkouts', 'Checked Out', ?, 'dashboard.php', 'View Dashboard', NOW(), 0)
            ")->execute([$u_id, $id, "You have been checked out for reservation #$id. We hope you enjoyed your stay!"]);
        } elseif ($action === 'cancel') {
            $reason = trim($_POST['cancel_reason'] ?? 'Cancelled by admin');
            $pdo->prepare("UPDATE reserva_reservations SET status = 'cancelled', cancelled_at = NOW(), cancellation_reason = ? WHERE id = ?")->execute([$reason, $id]);
            $r = $pdo->prepare("SELECT room_id FROM reserva_reservations WHERE id = ?"); $r->execute([$id]); $r = $r->fetch();
            $pdo->prepare("UPDATE reserva_rooms SET status = 'available' WHERE id = ?")->execute([$r['room_id']]);
            
            // Restore add-on stock
            $addonsToRestore = $pdo->prepare("SELECT addon_id, quantity FROM reserva_reservation_addons WHERE reservation_id = ?");
            $addonsToRestore->execute([$id]);
            foreach ($addonsToRestore->fetchAll() as $ra) {
                $pdo->prepare("UPDATE reserva_addons SET stock_quantity = stock_quantity + ? WHERE id = ? AND stock_quantity IS NOT NULL AND stock_quantity != -1")
                    ->execute([$ra['quantity'], $ra['addon_id']]);
            }

            if (file_exists('../vendor/autoload.php')) {
                try {
                    @sendCancellationEmail($pdo, $id);
                } catch (Throwable $mailEx) {
                    error_log("Cancel mail error: " . $mailEx->getMessage());
                }
            }
            $pdo->prepare("
                INSERT INTO reserva_notifications 
                (user_id, target_role, reservation_id, category, title, message, action_url, action_label, sent_at, is_read) 
                VALUES (?, 'user', ?, 'checkouts', 'Reservation Cancelled', ?, 'dashboard.php', 'View Bookings', NOW(), 0)
            ")->execute([$u_id, $id, "Your reservation #$id has been cancelled by the administrator. Reason: $reason"]);
        } elseif ($action === 'refund') {
            $pdo->prepare("UPDATE reserva_reservations SET status = 'refunded', payment_status = 'refunded' WHERE id = ?")->execute([$id]);
            $pdo->prepare("
                INSERT INTO reserva_notifications 
                (user_id, target_role, reservation_id, category, title, message, action_url, action_label, sent_at, is_read) 
                VALUES (?, 'user', ?, 'refunds', 'Refund Processed', ?, 'dashboard.php', 'View Details', NOW(), 0)
            ")->execute([$u_id, $id, "Your reservation #$id has been refunded."]);
        }
        $pdo->commit();
        header('Location: reservations.php?msg=updated');
        exit;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log("Reservation action error: " . $e->getMessage());
        $_SESSION['reservation_error'] = $e instanceof PDOException ? 'The update could not be saved. Please try again.' : $e->getMessage();
        header('Location: reservations.php');
        exit;
    }
}

// Calculate Front-Desk Operational Metrics
$today = date('Y-m-d');

function getMetric($pdo, $sql, $params = []) {
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchColumn() ?: 0;
}

// 1. Arrivals Today
$kpi_arr_today = (int)getMetric($pdo, "SELECT COUNT(*) FROM reserva_reservations r WHERE r.check_in=? AND r.status IN ('pending','confirmed') AND $activeBookingSql", [$today]);

// 2. Departures Today
$kpi_dep_today = (int)getMetric($pdo, "SELECT COUNT(*) FROM reserva_reservations WHERE check_out = ? AND status = 'checked_in'", [$today]);

// 3. Currently In-House
$kpi_in_house = (int)getMetric($pdo, "SELECT COUNT(DISTINCT room_id) FROM reserva_reservations WHERE status='checked_in'");

// 4. Payments Requiring Attention (Unpaid or partial balances for active/approaching stays)
$kpi_pay_attention = (int)getMetric($pdo, "
    SELECT COUNT(*) FROM reserva_reservations r 
    WHERE $activeBookingSql
    AND (
        r.payment_status != 'paid' 
        OR (SELECT COALESCE(SUM(amount), 0) FROM reserva_payments WHERE reservation_id = r.id AND status = 'paid') < r.total_amount
    )
");

// Total Rooms for capacity context
$total_rooms = (int)getMetric($pdo, "SELECT COUNT(*) FROM reserva_rooms WHERE status != 'hidden'");
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <?php require_once __DIR__ . '/../includes/favicon.php'; echo reservaFaviconLinks('../'); ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Reservations - RESERVA Front Desk</title>
    <link rel="stylesheet" href="../assets/css/style.css?v=<?= time() ?>">
    <style>
        :root {
            --pms-bg: #f8fafc;
            --pms-surface: #ffffff;
            --pms-surface-subtle: #f1f5f9;
            --pms-border: #e2e8f0;
            --pms-border-divider: rgba(0, 0, 0, 0.05);
            --pms-text-main: #0f172a;
            --pms-text-muted: #64748b;
            
            --gold-primary: #c8a951;
            --gold-surface: #faf6eb;
            --gold-border: #e8d7a5;

            --color-vacant: #059669;
            --color-vacant-bg: rgba(5, 150, 105, 0.1);
            --color-vacant-border: rgba(5, 150, 105, 0.2);

            --color-occupied: #2563eb;
            --color-occupied-bg: rgba(37, 99, 235, 0.1);
            --color-occupied-border: rgba(37, 99, 235, 0.2);

            --color-reserved: #d97706;
            --color-reserved-bg: rgba(217, 119, 6, 0.1);
            --color-reserved-border: rgba(217, 119, 6, 0.2);

            --color-used: #dc2626;
            --color-used-bg: rgba(220, 38, 38, 0.1);
            --color-used-border: rgba(220, 38, 38, 0.2);
            --color-dirty: var(--color-used);
            --color-dirty-bg: var(--color-used-bg);
            --color-dirty-border: var(--color-used-border);
            
            --radius-sm: 6px;
            --radius-md: 10px;
            --radius-lg: 14px;
        }

        body {
            background: var(--pms-bg);
            color: var(--pms-text-main);
            font-family: 'Inter', -apple-system, BlinkMacSystemFont, sans-serif;
            margin: 0;
            padding: 0;
        }

        .res-container {
            max-width: 1440px;
            margin: 0 auto;
            padding: 0 0 48px 0;
        }

        .admin-topbar-floating {
            margin-bottom: 4px !important;
            padding-bottom: 10px !important;
        }

        /* ── HEADER ── */
        .page-header-flex {
            display: flex;
            justify-content: space-between;
            align-items: flex-start;
            margin-bottom: 22px;
            gap: 16px;
            flex-wrap: wrap;
        }

        .ph-eyebrow {
            font-size: 11px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.8px;
            color: var(--gold-primary);
            margin-bottom: 4px;
        }

        .ph-title {
            font-family: 'Playfair Display', Georgia, serif;
            font-size: 26px;
            font-weight: 700;
            color: var(--pms-text-main);
            margin: 0;
            line-height: 1.2;
        }

        .ph-subtitle {
            font-size: 13px;
            color: var(--pms-text-muted);
            margin-top: 4px;
        }

        .ph-actions {
            display: flex;
            gap: 10px;
            align-items: center;
        }

        .btn-action-primary {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            background: #1e1b2e;
            color: #FFFFFF;
            border: 1px solid #1e1b2e;
            padding: 8px 16px;
            border-radius: var(--radius-sm);
            font-size: 13px;
            font-weight: 600;
            text-decoration: none;
            transition: all 0.15s ease;
        }
        .btn-action-primary:hover {
            background: var(--gold-primary);
            border-color: var(--gold-primary);
            color: #1e1b2e;
        }

        .btn-action-secondary {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            background: var(--pms-surface);
            color: var(--pms-text-main);
            border: 1px solid var(--pms-border);
            padding: 8px 14px;
            border-radius: var(--radius-sm);
            font-size: 13px;
            font-weight: 600;
            text-decoration: none;
            transition: all 0.15s ease;
        }
        .btn-action-secondary:hover {
            background: var(--pms-surface-subtle);
            border-color: #cbd5e1;
        }

        /* ── 1. OPERATIONAL SUMMARY CARDS (4 RESTRAINED, PERFECTLY EQUAL CARDS) ── */
        .metrics-grid {
            display: grid;
            grid-template-columns: repeat(4, minmax(0, 1fr));
            gap: 16px;
            margin-bottom: 22px;
            align-items: stretch;
        }

        @media (max-width: 1024px) {
            .metrics-grid {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }
        }
        @media (max-width: 600px) {
            .metrics-grid {
                grid-template-columns: 1fr;
            }
        }

        .metric-card {
            background: var(--pms-surface);
            border: 1px solid var(--pms-border);
            border-radius: var(--radius-md);
            padding: 18px 20px;
            box-sizing: border-box;
            display: flex;
            flex-direction: column;
            justify-content: space-between;
            align-items: stretch;
            height: 136px;
            min-height: 136px;
            max-height: 136px;
            cursor: pointer;
            position: relative;
            user-select: none;
            box-shadow: 0 1px 3px rgba(0, 0, 0, 0.02);
            transition: transform 0.18s cubic-bezier(0.16, 1, 0.3, 1),
                        box-shadow 0.18s cubic-bezier(0.16, 1, 0.3, 1),
                        border-color 0.18s cubic-bezier(0.16, 1, 0.3, 1),
                        background-color 0.18s cubic-bezier(0.16, 1, 0.3, 1);
            outline: none;
            text-decoration: none;
        }

        .metric-card:hover {
            border-color: #cbd5e1;
            box-shadow: 0 6px 16px rgba(0, 0, 0, 0.05);
            transform: translateY(-2px);
        }

        .metric-card:active {
            transform: translateY(0);
            box-shadow: 0 2px 6px rgba(0, 0, 0, 0.03);
        }

        .metric-card.selected {
            border-color: #1e1b2e;
            background: #ffffff;
            box-shadow: 0 0 0 2px rgba(30, 27, 46, 0.15), 0 8px 20px rgba(0, 0, 0, 0.06);
        }

        /* Color accents on hover & selected preserving RESERVA palette */
        .metric-card[data-card-filter="arriving_today"]:hover {
            border-color: rgba(37, 99, 235, 0.4);
            box-shadow: 0 6px 16px rgba(37, 99, 235, 0.08);
        }
        .metric-card[data-card-filter="arriving_today"].selected {
            border-color: var(--color-occupied);
            box-shadow: 0 0 0 2px rgba(37, 99, 235, 0.2), 0 8px 20px rgba(37, 99, 235, 0.08);
            background: #ffffff;
        }

        .metric-card[data-card-filter="departures_today"]:hover {
            border-color: rgba(217, 119, 6, 0.4);
            box-shadow: 0 6px 16px rgba(217, 119, 6, 0.08);
        }
        .metric-card[data-card-filter="departures_today"].selected {
            border-color: var(--color-reserved);
            box-shadow: 0 0 0 2px rgba(217, 119, 6, 0.2), 0 8px 20px rgba(217, 119, 6, 0.08);
            background: #ffffff;
        }

        .metric-card[data-card-filter="checked_in"]:hover {
            border-color: rgba(5, 150, 105, 0.4);
            box-shadow: 0 6px 16px rgba(5, 150, 105, 0.08);
        }
        .metric-card[data-card-filter="checked_in"].selected {
            border-color: var(--color-vacant);
            box-shadow: 0 0 0 2px rgba(5, 150, 105, 0.2), 0 8px 20px rgba(5, 150, 105, 0.08);
            background: #ffffff;
        }

        /* Payment Attention - IDENTICAL layout, dimensions & spacing, warning color theme */
        .metric-card.card-warning {
            border-color: var(--color-dirty-border);
            background: #ffffff;
        }

        .metric-card.card-warning:hover {
            border-color: var(--color-dirty);
            box-shadow: 0 6px 16px rgba(220, 38, 38, 0.09);
            transform: translateY(-2px);
        }

        .metric-card.card-warning:active {
            transform: translateY(0);
            box-shadow: 0 2px 6px rgba(220, 38, 38, 0.04);
        }

        .metric-card.card-warning.selected {
            border-color: var(--color-dirty);
            box-shadow: 0 0 0 2px rgba(220, 38, 38, 0.2), 0 8px 20px rgba(220, 38, 38, 0.08);
            background: #ffffff;
        }

        .mc-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            width: 100%;
            height: 28px;
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }

        .mc-label {
            font-size: 11px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.6px;
            color: var(--pms-text-muted);
            line-height: 1;
            margin: 0;
            padding: 0;
            white-space: nowrap;
        }

        .mc-icon {
            width: 28px;
            height: 28px;
            border-radius: 7px;
            display: flex;
            align-items: center;
            justify-content: center;
            flex-shrink: 0;
            box-sizing: border-box;
        }
        .mc-icon svg {
            width: 14px;
            height: 14px;
            stroke-width: 2;
        }

        .mc-icon.arrivals { background: var(--color-occupied-bg); color: var(--color-occupied); }
        .mc-icon.departures { background: var(--color-reserved-bg); color: var(--color-reserved); }
        .mc-icon.inhouse { background: var(--color-vacant-bg); color: var(--color-vacant); }
        .mc-icon.attention { background: var(--color-dirty-bg); color: var(--color-dirty); }

        .mc-body {
            display: flex;
            align-items: baseline;
            width: 100%;
            height: 32px;
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }

        .mc-val {
            font-size: 32px;
            font-weight: 800;
            color: var(--pms-text-main);
            line-height: 1;
            margin: 0;
            padding: 0;
            letter-spacing: -0.5px;
        }

        .metric-card.card-warning .mc-val {
            color: var(--color-dirty);
        }

        .mc-desc {
            font-size: 12px;
            color: var(--pms-text-muted);
            line-height: 1.2;
            margin: 0;
            padding: 0;
            width: 100%;
            height: 16px;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
            box-sizing: border-box;
        }

        /* ── 2. QUICK LIFECYCLE FILTER TABS ── */
        .quick-filter-bar {
            display: flex;
            align-items: center;
            gap: 8px;
            overflow-x: auto;
            padding-bottom: 12px;
            margin-bottom: 14px;
            scrollbar-width: thin;
        }

        .btn-qf-tab {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            background: var(--pms-surface);
            border: 1px solid var(--pms-border);
            border-radius: 8px;
            padding: 7px 13px;
            font-size: 12px;
            font-weight: 600;
            color: var(--pms-text-muted);
            cursor: pointer;
            white-space: nowrap;
            transition: all 0.15s ease;
        }
        .btn-qf-tab:hover {
            border-color: #cbd5e1;
            color: var(--pms-text-main);
        }
        .btn-qf-tab.active {
            background: #1e1b2e;
            color: #FFFFFF;
            border-color: #1e1b2e;
        }

        .qf-badge {
            font-size: 11px;
            font-weight: 700;
            padding: 1px 6px;
            border-radius: 99px;
            background: var(--pms-surface-subtle);
            color: var(--pms-text-main);
        }
        .btn-qf-tab.active .qf-badge {
            background: rgba(255, 255, 255, 0.2);
            color: #FFFFFF;
        }
        .btn-qf-tab.qf-warning .qf-badge {
            background: var(--color-dirty-bg);
            color: var(--color-dirty);
        }
        .btn-qf-tab.active.qf-warning .qf-badge {
            background: rgba(220, 38, 38, 0.25);
            color: #FFFFFF;
        }
        .btn-qf-tab.active.qf-warning {
            background: var(--color-dirty);
            border-color: var(--color-dirty);
            color: #FFFFFF;
        }

        /* ── 3. SEARCH & ADVANCED FILTERS ROW ── */
        .filter-controls-card {
            background: var(--pms-surface);
            border: 1px solid var(--pms-border);
            border-radius: var(--radius-md);
            padding: 12px 16px;
            margin-bottom: 20px;
            box-shadow: 0 1px 3px rgba(0, 0, 0, 0.02);
            display: flex;
            gap: 12px;
            align-items: center;
            flex-wrap: wrap;
        }

        .search-box-wrap {
            position: relative;
            flex-grow: 1;
            min-width: 260px;
        }

        .search-box-wrap input {
            width: 100%;
            padding: 9px 14px 9px 36px;
            border: 1px solid var(--pms-border);
            border-radius: var(--radius-sm);
            font-size: 13px;
            background: var(--pms-surface-subtle);
            color: var(--pms-text-main);
            outline: none;
            box-sizing: border-box;
            transition: all 0.15s ease;
        }
        .search-box-wrap input:focus {
            background: #FFFFFF;
            border-color: var(--gold-primary);
            box-shadow: 0 0 0 2px rgba(200, 169, 81, 0.15);
        }

        .search-icon-pos {
            position: absolute;
            left: 11px;
            top: 50%;
            transform: translateY(-50%);
            color: var(--pms-text-muted);
            pointer-events: none;
        }

        .select-filter {
            padding: 8px 28px 8px 12px;
            border: 1px solid var(--pms-border);
            border-radius: var(--radius-sm);
            font-size: 12px;
            font-weight: 600;
            background: var(--pms-surface);
            color: var(--pms-text-main);
            cursor: pointer;
            outline: none;
            transition: all 0.15s ease;
        }
        .select-filter:hover, .select-filter:focus {
            border-color: var(--gold-primary);
        }

        .date-filter-input {
            padding: 8px 12px;
            border: 1px solid var(--pms-border);
            border-radius: var(--radius-sm);
            font-size: 12px;
            font-weight: 500;
            background: var(--pms-surface);
            color: var(--pms-text-main);
            outline: none;
            cursor: pointer;
            transition: all 0.15s ease;
        }
        .date-filter-input:hover, .date-filter-input:focus {
            border-color: var(--gold-primary);
        }

        .btn-clear-filters {
            background: transparent;
            border: 1px dashed var(--pms-border);
            border-radius: var(--radius-sm);
            padding: 8px 12px;
            font-size: 12px;
            font-weight: 600;
            color: var(--pms-text-muted);
            cursor: pointer;
            transition: all 0.15s ease;
        }
        .btn-clear-filters:hover {
            border-color: var(--color-dirty);
            color: var(--color-dirty);
            background: var(--color-dirty-bg);
        }

        /* ── 4. RESERVATIONS TABLE (DOMINANT WORKSPACE) ── */
        .res-table-card {
            background: var(--pms-surface);
            border: 1px solid var(--pms-border);
            border-radius: var(--radius-lg);
            overflow: hidden;
            box-shadow: 0 1px 3px rgba(0, 0, 0, 0.02);
            position: relative;
        }

        .table-responsive-wrapper {
            overflow-x: auto;
        }

        .table-pms {
            width: 100%;
            border-collapse: collapse;
            text-align: left;
        }

        .table-pms th {
            padding: 13px 18px;
            font-size: 11px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            color: var(--pms-text-muted);
            border-bottom: 1px solid var(--pms-border);
            background: var(--pms-surface-subtle);
            white-space: nowrap;
        }

        .table-pms td {
            padding: 14px 18px;
            border-bottom: 1px solid var(--pms-border-divider);
            font-size: 13px;
            vertical-align: middle;
            transition: background 0.15s ease;
        }

        .table-pms tbody tr {
            cursor: pointer;
            transition: background 0.15s ease;
        }
        .table-pms tbody tr:hover {
            background: #fcfdfe;
        }
        .table-pms tbody tr.row-today {
            background: #fffdf7;
            border-left: 3px solid var(--gold-primary);
        }

        /* Primary & Secondary Cell Typography */
        .cell-primary {
            font-size: 14px;
            font-weight: 700;
            color: var(--pms-text-main);
            line-height: 1.2;
            display: flex;
            align-items: center;
            gap: 6px;
        }
        .cell-secondary {
            font-size: 12px;
            color: var(--pms-text-muted);
            margin-top: 3px;
        }

        /* Semantic Badges */
        .badge-res {
            display: inline-flex;
            align-items: center;
            gap: 5px;
            padding: 3px 8px;
            border-radius: 6px;
            font-size: 11px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.4px;
            white-space: nowrap;
        }
        .badge-res.confirmed { background: var(--color-vacant-bg); color: var(--color-vacant); border: 1px solid var(--color-vacant-border); }
        .badge-res.checked_in { background: var(--color-occupied-bg); color: var(--color-occupied); border: 1px solid var(--color-occupied-border); }
        .badge-res.pending { background: var(--color-reserved-bg); color: var(--color-reserved); border: 1px solid var(--color-reserved-border); }
        .badge-res.completed { background: rgba(100, 116, 139, 0.1); color: #475569; border: 1px solid rgba(100, 116, 139, 0.2); }
        .badge-res.cancelled { background: var(--color-dirty-bg); color: var(--color-dirty); border: 1px solid var(--color-dirty-border); }
        .badge-res.refunded { background: rgba(124, 58, 237, 0.1); color: #7c3aed; border: 1px solid rgba(124, 58, 237, 0.2); }

        /* Payment Status Chips */
        .pay-badge {
            display: inline-block;
            padding: 2px 7px;
            border-radius: 4px;
            font-size: 11px;
            font-weight: 700;
            letter-spacing: 0.2px;
        }
        .pay-badge.paid { background: var(--color-vacant-bg); color: var(--color-vacant); }
        .pay-badge.partial { background: var(--color-reserved-bg); color: var(--color-reserved); }
        .pay-badge.unpaid { background: var(--color-dirty-bg); color: var(--color-dirty); }
        .pay-badge.refunded { background: rgba(124, 58, 237, 0.1); color: #7c3aed; }

        /* Stay Status Badges */
        .stay-tag {
            display: inline-flex;
            align-items: center;
            gap: 4px;
            font-size: 12px;
            font-weight: 600;
        }
        .stay-tag.today-arrive { color: var(--color-occupied); font-weight: 700; }
        .stay-tag.today-depart { color: var(--color-reserved); font-weight: 700; }
        .stay-tag.in-house { color: var(--color-vacant); }
        .stay-tag.upcoming { color: var(--pms-text-muted); }
        .stay-tag.overdue { color: var(--color-dirty); font-weight: 700; }
        .stay-tag.completed { color: #64748b; }
        .stay-tag.cancelled { color: #94a3b8; }

        .tag-today-pill {
            background: #1e1b2e;
            color: #FFFFFF;
            font-size: 9px;
            font-weight: 800;
            padding: 1px 5px;
            border-radius: 3px;
            letter-spacing: 0.4px;
        }

        /* Actions Column */
        .action-cell-flex {
            display: flex;
            align-items: center;
            justify-content: flex-end;
            gap: 8px;
            position: relative;
        }

        .btn-table-primary {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 5px;
            padding: 6px 12px;
            border-radius: var(--radius-sm);
            font-size: 12px;
            font-weight: 600;
            background: var(--pms-surface-subtle);
            border: 1px solid var(--pms-border);
            color: var(--pms-text-main);
            cursor: pointer;
            white-space: nowrap;
            transition: all 0.15s ease;
        }
        .btn-table-primary:hover {
            border-color: var(--gold-primary);
            color: var(--gold-primary);
            background: #FFFFFF;
        }
        .btn-table-primary.gold {
            background: #1e1b2e;
            color: #FFFFFF;
            border-color: #1e1b2e;
        }
        .btn-table-primary.gold:hover {
            background: var(--gold-primary);
            border-color: var(--gold-primary);
            color: #1e1b2e;
        }

        .btn-table-overflow {
            width: 30px;
            height: 30px;
            border-radius: var(--radius-sm);
            border: 1px solid var(--pms-border);
            background: var(--pms-surface);
            color: var(--pms-text-muted);
            display: inline-flex;
            align-items: center;
            justify-content: center;
            cursor: pointer;
            transition: all 0.15s ease;
            font-size: 14px;
            line-height: 1;
        }
        .btn-table-overflow:hover {
            border-color: var(--gold-primary);
            color: var(--gold-primary);
        }

        /* Overflow Dropdown Menu */
        .action-cell-flex:has(.btn-booking-addons) { flex-wrap: wrap; }
        .btn-booking-addons { display:inline-flex; align-items:center; min-height:44px; text-decoration:none; white-space:nowrap; }
        .overflow-dropdown-menu {
            display: none;
            position: absolute;
            right: 0;
            top: calc(100% + 4px);
            background: #FFFFFF;
            border: 1px solid var(--pms-border);
            border-radius: var(--radius-sm);
            box-shadow: 0 10px 25px rgba(0, 0, 0, 0.1);
            width: 180px;
            z-index: 100;
            padding: 4px;
        }
        .overflow-dropdown-menu.show {
            display: block;
        }

        .dropdown-menu-item {
            display: flex;
            align-items: center;
            gap: 8px;
            padding: 8px 10px;
            border-radius: 4px;
            font-size: 12px;
            font-weight: 500;
            color: var(--pms-text-main);
            text-decoration: none;
            background: transparent;
            border: none;
            width: 100%;
            text-align: left;
            cursor: pointer;
            box-sizing: border-box;
            transition: background 0.12s ease;
        }
        .dropdown-menu-item:hover {
            background: var(--pms-surface-subtle);
            color: var(--gold-primary);
        }
        .dropdown-menu-item.danger {
            color: var(--color-dirty);
        }
        .dropdown-menu-item.danger:hover {
            background: var(--color-dirty-bg);
        }

        /* ── EXPANDED ROW (INLINE DETAILS) ── */
        .expanded-row {
            display: none;
        }
        .expanded-row.show {
            display: table-row;
        }
        .expanded-card {
            margin: 12px 18px 16px 18px;
            background: var(--pms-surface-subtle);
            border: 1px solid var(--pms-border);
            border-radius: var(--radius-md);
            padding: 20px;
        }

        .ec-grid {
            display: grid;
            grid-template-columns: 2fr 1.2fr 1fr;
            gap: 24px;
        }
        @media (max-width: 1024px) {
            .ec-grid {
                grid-template-columns: 1fr;
            }
        }

        .ec-section-title {
            font-size: 11px;
            text-transform: uppercase;
            font-weight: 700;
            letter-spacing: 0.5px;
            color: var(--pms-text-muted);
            margin-bottom: 10px;
            border-bottom: 1px solid var(--pms-border-divider);
            padding-bottom: 6px;
        }

        .dl-grid {
            display: grid;
            grid-template-columns: 110px 1fr;
            gap: 6px 12px;
            font-size: 12px;
            margin: 0;
        }
        .dl-grid dt {
            color: var(--pms-text-muted);
        }
        .dl-grid dd {
            color: var(--pms-text-main);
            font-weight: 600;
            margin: 0;
        }

        .receipt-table {
            width: 100%;
            font-size: 12px;
            border-collapse: collapse;
        }
        .receipt-table td {
            padding: 6px 0;
            border-bottom: 1px dashed var(--pms-border);
        }
        .receipt-table tr:last-child td {
            border-bottom: none;
        }
        .receipt-table .rt-amount {
            text-align: right;
            font-weight: 600;
        }
        .receipt-table .rt-total {
            font-size: 14px;
            font-weight: 700;
            border-top: 2px solid var(--pms-border);
            padding-top: 10px;
            margin-top: 4px;
        }

        /* Timeline */
        .timeline-list {
            position: relative;
            padding-left: 18px;
            margin-top: 6px;
        }
        .timeline-list::before {
            content: '';
            position: absolute;
            left: 5px;
            top: 4px;
            bottom: 4px;
            width: 2px;
            background: var(--pms-border);
        }
        .tl-entry {
            position: relative;
            margin-bottom: 12px;
        }
        .tl-entry:last-child {
            margin-bottom: 0;
        }
        .tl-dot {
            position: absolute;
            left: -18px;
            top: 4px;
            width: 8px;
            height: 8px;
            border-radius: 50%;
            background: var(--gold-primary);
            border: 2px solid #FFFFFF;
        }
        .tl-dot.danger { background: var(--color-dirty); }
        .tl-title { font-size: 12px; font-weight: 600; color: var(--pms-text-main); }
        .tl-time { font-size: 10px; color: var(--pms-text-muted); }

        /* Mobile Card Styles (<768px) */
        @media (max-width: 768px) {
            .table-pms thead { display: none; }
            .table-pms, .table-pms tbody, .table-pms tr, .table-pms td {
                display: block;
                width: 100%;
                box-sizing: border-box;
            }
            .table-pms tbody tr {
                margin-bottom: 14px;
                border: 1px solid var(--pms-border);
                border-radius: var(--radius-md);
                background: #FFFFFF;
                padding: 14px;
            }
            .table-pms td {
                padding: 6px 0;
                border: none;
            }
            .table-pms td:first-child {
                border-bottom: 1px solid var(--pms-border-divider);
                padding-bottom: 10px;
                margin-bottom: 8px;
            }
            .table-pms td:last-child {
                border-top: 1px solid var(--pms-border-divider);
                padding-top: 10px;
                margin-top: 8px;
            }
            .action-cell-flex {
                justify-content: space-between;
            }
            .btn-table-primary {
                flex-grow: 1;
            }
        }

        /* Modal Overlay */
        .modal-overlay.action-modal {
            position: fixed;
            inset: 0;
            background: rgba(15, 23, 42, 0.4);
            backdrop-filter: blur(2px);
            z-index: 9999;
            display: none;
            align-items: center;
            justify-content: center;
            padding: 16px;
        }
        .modal-overlay.action-modal.show {
            display: flex;
        }

        .modal-box-clean {
            background: #FFFFFF;
            border-radius: var(--radius-lg);
            width: 100%;
            max-width: 420px;
            padding: 24px;
            box-shadow: 0 20px 40px rgba(0, 0, 0, 0.15);
            text-align: center;
        }
        .modal-icon-circle {
            width: 54px;
            height: 54px;
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            margin: 0 auto 14px auto;
        }
        .modal-icon-circle.blue { background: var(--color-occupied-bg); color: var(--color-occupied); }
        .modal-icon-circle.green { background: var(--color-vacant-bg); color: var(--color-vacant); }
        .modal-icon-circle.red { background: var(--color-dirty-bg); color: var(--color-dirty); }

        .spinner {
            width: 28px;
            height: 28px;
            border: 3px solid var(--pms-border);
            border-top-color: var(--gold-primary);
            border-radius: 50%;
            animation: spin 0.8s linear infinite;
        }
        @keyframes spin { to { transform: rotate(360deg); } }
    </style>
</head>
<body>

<div class="admin-layout">
    <?php include 'sidebar.php'; ?>
    <div class="admin-content" id="admin-main">
        <div class="res-container">
            
            <!-- PAGE HEADER -->
            <header class="page-header-flex">
                <div>
                    <div class="ph-eyebrow" style="color: #C8A951 !important;">FRONT DESK OPERATIONS</div>
                    <h1 class="ph-title">Reservations</h1>
                    <div class="ph-subtitle">Manage bookings, arrivals, departures, payments, and guest stays.</div>
                </div>
                <div class="ph-actions">
                    <a href="walkin.php" class="btn-action-primary">
                        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
                        <span>Walk-in check-in</span>
                    </a>

                    <div class="admin-desktop-notif-host" id="adminDesktopNotifHost">
                        <?php include '../includes/notifications_dropdown.php'; ?>
                    </div>
                </div>
            </header>

            <?php if (isset($_GET['msg']) && $_GET['msg'] === 'updated'): ?>
                <div style="background:var(--color-vacant-bg); border:1px solid var(--color-vacant-border); color:var(--color-vacant); padding:10px 14px; border-radius:8px; font-size:13px; font-weight:600; margin-bottom:18px; display:flex; align-items:center; gap:8px;">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="20 6 9 17 4 12"/></svg>
                    <span>Reservation record updated successfully.</span>
                </div>
            <?php endif; ?>

            <?php if (!empty($_SESSION['reservation_error'])): ?>
                <p role="alert"><?= htmlspecialchars($_SESSION['reservation_error']) ?></p>
                <?php unset($_SESSION['reservation_error']); ?>
            <?php endif; ?>

            <!-- 1. OPERATIONAL SUMMARY METRICS (4 RESTRAINED, PERFECTLY EQUAL CARDS) -->
            <section class="metrics-grid">
                <!-- Arrivals Today -->
                <div data-admin-enter class="metric-card" data-card-filter="arriving_today" onclick="applyQuickFilter('arriving_today')" title="Filter: Arrivals Today">
                    <div class="mc-header">
                        <span class="mc-label">Arrivals Today</span>
                        <div class="mc-icon arrivals">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor"><path d="M15 3h4a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-4"/><polyline points="10 17 15 12 10 7"/><line x1="15" y1="12" x2="3" y2="12"/></svg>
                        </div>
                    </div>
                    <div class="mc-body">
                        <div class="mc-val" id="metricArrToday"><span data-admin-count="<?= (float) ($kpi_arr_today) ?>" data-admin-format="number" data-admin-decimals="<?= strlen(explode('.', (string) ($kpi_arr_today))[1] ?? '') ?>"><?= $kpi_arr_today ?></span></div>
                    </div>
                    <div class="mc-desc">Scheduled for check-in</div>
                </div>

                <!-- Departures Today -->
                <div data-admin-enter class="metric-card" data-card-filter="departures_today" onclick="applyQuickFilter('departures_today')" title="Filter: Departures Today">
                    <div class="mc-header">
                        <span class="mc-label">Departures Today</span>
                        <div class="mc-icon departures">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><polyline points="16 17 21 12 16 7"/><line x1="21" y1="12" x2="9" y2="12"/></svg>
                        </div>
                    </div>
                    <div class="mc-body">
                        <div class="mc-val" id="metricDepToday"><span data-admin-count="<?= (float) ($kpi_dep_today) ?>" data-admin-format="number" data-admin-decimals="<?= strlen(explode('.', (string) ($kpi_dep_today))[1] ?? '') ?>"><?= $kpi_dep_today ?></span></div>
                    </div>
                    <div class="mc-desc">Scheduled for check-out</div>
                </div>

                <!-- Currently In-House -->
                <div data-admin-enter class="metric-card" data-card-filter="checked_in" onclick="applyQuickFilter('checked_in')" title="Filter: Currently In-House">
                    <div class="mc-header">
                        <span class="mc-label">Currently In-House</span>
                        <div class="mc-icon inhouse">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>
                        </div>
                    </div>
                    <div class="mc-body">
                        <div class="mc-val" id="metricInHouse"><span data-admin-count="<?= (float) ($kpi_in_house) ?>" data-admin-format="number" data-admin-decimals="<?= strlen(explode('.', (string) ($kpi_in_house))[1] ?? '') ?>"><?= $kpi_in_house ?></span></div>
                    </div>
                    <div class="mc-desc">Active guests on property</div>
                </div>

                <!-- Payments Requiring Attention -->
                <div data-admin-enter class="metric-card <?= $kpi_pay_attention > 0 ? 'card-warning' : '' ?>" data-card-filter="needs_payment" onclick="applyQuickFilter('needs_payment')" title="Filter: Needs Payment">
                    <div class="mc-header">
                        <span class="mc-label">Payment Attention</span>
                        <div class="mc-icon attention">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
                        </div>
                    </div>
                    <div class="mc-body">
                        <div class="mc-val" id="metricPayAttention"><span data-admin-count="<?= (float) ($kpi_pay_attention) ?>" data-admin-format="number" data-admin-decimals="<?= strlen(explode('.', (string) ($kpi_pay_attention))[1] ?? '') ?>"><?= $kpi_pay_attention ?></span></div>
                    </div>
                    <div class="mc-desc">Unpaid or partial balances</div>
                </div>
            </section>

            <!-- 2. QUICK LIFECYCLE FILTER TABS -->
            <section class="quick-filter-bar" id="quickFilterBar">
                <button type="button" class="btn-qf-tab active" data-filter="all" onclick="applyQuickFilter('all')">
                    <span>All</span>
                    <span class="qf-badge" id="badgeAll">...</span>
                </button>
                <button type="button" class="btn-qf-tab" data-filter="arriving_today" onclick="applyQuickFilter('arriving_today')">
                    <span>Arriving Today</span>
                    <span class="qf-badge" id="badgeArriving">0</span>
                </button>
                <button type="button" class="btn-qf-tab" data-filter="checked_in" onclick="applyQuickFilter('checked_in')">
                    <span>Checked In</span>
                    <span class="qf-badge" id="badgeCheckedIn">...</span>
                </button>
                <button type="button" class="btn-qf-tab" data-filter="upcoming" onclick="applyQuickFilter('upcoming')">
                    <span>Upcoming</span>
                    <span class="qf-badge" id="badgeUpcoming">...</span>
                </button>
                <button type="button" class="btn-qf-tab qf-warning" data-filter="needs_payment" onclick="applyQuickFilter('needs_payment')">
                    <span>Needs Payment</span>
                    <span class="qf-badge" id="badgeNeedsPayment">...</span>
                </button>
                <button type="button" class="btn-qf-tab" data-filter="completed" onclick="applyQuickFilter('completed')">
                    <span>Completed</span>
                    <span class="qf-badge" id="badgeCompleted">...</span>
                </button>
                <button type="button" class="btn-qf-tab" data-filter="cancelled" onclick="applyQuickFilter('cancelled')">
                    <span>Cancelled</span>
                    <span class="qf-badge" id="badgeCancelled">...</span>
                </button>
            </section>

            <!-- 3. SEARCH & ADVANCED FILTERS BAR -->
            <section data-admin-enter class="filter-controls-card">
                <div class="search-box-wrap">
                    <svg class="search-icon-pos" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
                    <input type="text" id="searchInput" placeholder="Search guest, reservation ID, email, or room...">
                </div>

                <button type="button" class="filters-toggle" aria-controls="advancedFilters" aria-expanded="false">Filters</button>
                <div class="advanced-filters" id="advancedFilters">
                <select class="select-filter" id="filterStatus">
                    <option value="">Lifecycle Status (All)</option>
                    <option value="pending">Pending</option>
                    <option value="confirmed">Confirmed</option>
                    <option value="checked_in">Checked In</option>
                    <option value="completed">Completed</option>
                    <option value="cancelled">Cancelled</option>
                </select>

                <select class="select-filter" id="filterPayment">
                    <option value="">Payment Status (All)</option>
                    <option value="paid">Fully Paid</option>
                    <option value="partial">Partial / Downpayment</option>
                    <option value="pending">Unpaid</option>
                    <option value="refunded">Refunded</option>
                </select>

                <select class="select-filter" id="filterSource">
                    <option value="">Booking Source (All)</option>
                    <option value="online">Website</option>
                    <option value="walkin">Walk-in</option>
                    <option value="admin">Front Desk</option>
                </select>

                <input type="date" class="date-filter-input" id="filterDate" title="Stay Date">

                <button type="button" class="btn-clear-filters" onclick="resetAllFilters()">
                    <span>Reset Filters</span>
                </button>
                </div>
            </section>

            <!-- 4. RESERVATION TABLE CONTAINER -->
            <div data-admin-enter class="res-table-card">
                <div class="loader-overlay" id="tableLoader" style="position:absolute; width:100%; height:100%; background:rgba(255,255,255,0.7); display:none; z-index:50; justify-content:center; align-items:center;">
                    <div class="spinner"></div>
                </div>

                <div class="table-responsive-wrapper">
                    <table class="table-pms" id="resTable">
                        <thead>
                            <tr>
                                <th>Guest</th>
                                <th>Stay Details</th>
                                <th>Financials / Payment</th>
                                <th>Reservation Status</th>
                                <th>Stay / Check-in-Out</th>
                                <th style="text-align: right;">Actions</th>
                            </tr>
                        </thead>
                        <tbody id="tableBody">
                            <!-- Rendered asynchronously via JS -->
                        </tbody>
                    </table>
                </div>

                <div class="pms-footer" style="padding: 14px 18px; border-top: 1px solid var(--pms-border-divider); display: flex; justify-content: space-between; align-items: center; background: #FFFFFF;">
                    <div class="pms-summary" id="tableSummary" style="font-size:12px; color:var(--pms-text-muted); font-weight:500;">Loading reservations...</div>
                    <div class="pms-pagination" id="tablePagination" style="display:flex; gap:4px;"></div>
                </div>
            </div>

        </div>
    </div>
</div>

<!-- ACTION CONFIRMATION MODAL -->
<div class="modal-overlay action-modal" id="actionModal">
    <div class="modal-box-clean">
        <div class="modal-icon-circle blue" id="actionModalIcon">
            <svg width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" id="actionModalSvg"></svg>
        </div>
        <h2 style="font-size: 18px; font-weight: 800; margin: 0 0 6px 0; color: var(--pms-text-main);" id="actionModalTitle">Action Title</h2>
        <div style="font-size: 13px; color: var(--pms-text-muted); margin-bottom: 20px; line-height: 1.4;" id="actionModalDesc">Action description here.</div>
        
        <div style="background: var(--pms-surface-subtle); border: 1px solid var(--pms-border); border-radius: 8px; padding: 12px 14px; text-align: left; margin-bottom: 20px;">
            <div class="dl-grid" style="margin:0;">
                <dt>Guest</dt><dd id="amGuest">-</dd>
                <dt>Room</dt><dd id="amRoom">-</dd>
                <dt>Balance</dt><dd id="amBalance" style="color: var(--color-dirty);">₱0.00</dd>
            </div>
        </div>

        <form id="executeActionForm" method="POST">
            <p id="amActionFeedback" class="admin-alert admin-alert-error" role="alert" tabindex="-1" hidden></p>
            <input type="hidden" name="csrf" value="<?= htmlspecialchars(discountCsrf()) ?>">
            <input type="hidden" name="id" id="amId">
            <input type="hidden" name="action" id="amAction">
            
            <input type="hidden" name="payment_method" value="Front Desk">
            <input type="hidden" name="ref_number" value="">

            <div id="amCancelReasonWrapper" style="display:none; text-align:left; margin-bottom: 18px;">
                <label style="font-size: 12px; font-weight: 600; color: var(--pms-text-muted); margin-bottom: 6px; display:block;">Reason for Cancellation</label>
                <input type="text" name="cancel_reason" id="amReason" class="form-control" style="width:100%; padding: 8px 12px; border: 1px solid var(--pms-border); border-radius: 6px; font-size:13px;" placeholder="Optional reason...">
            </div>
            
            <div style="display: flex; gap: 10px;">
                <button type="button" class="btn-action-secondary" style="flex: 1; justify-content:center;" onclick="closeActionModal()">Cancel</button>
                <button type="submit" class="btn-action-primary" style="flex: 1; justify-content:center;" id="amConfirmBtn">Confirm Action</button>
            </div>
        </form>
    </div>
</div>

<!-- API-driven controls removed from this copy. -->
</body>
</html>
