<?php
require_once '../config/db.php';
require_once '../includes/auth.php';
require_once '../includes/policies.php';
requireLogin(); requireAdmin();

// Dynamic Database Schema Update
try {
    $cols = $pdo->query("SHOW COLUMNS FROM reserva_refunds LIKE 'admin_notes'")->fetchAll();
    if (empty($cols)) {
        $pdo->exec("ALTER TABLE reserva_refunds ADD COLUMN admin_notes TEXT DEFAULT NULL");
    }
    $rcols = $pdo->query("SHOW COLUMNS FROM reserva_refunds LIKE 'rejection_reason'")->fetchAll();
    if (empty($rcols)) {
        $pdo->exec("ALTER TABLE reserva_refunds ADD COLUMN rejection_reason VARCHAR(255) DEFAULT NULL");
    }
} catch (Exception $e) {
    // Fail silently
}

// Handle Form Submissions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    
    // Approve Refund Action
    if ($action === 'approve') {
        $id = intval($_POST['id']);
        $notes = trim($_POST['notes'] ?? '');
        
        // Prevent double approval
        $checkStmt = $pdo->prepare("SELECT status FROM reserva_refunds WHERE id = ?");
        $checkStmt->execute([$id]);
        $curStatus = $checkStmt->fetchColumn();
        if ($curStatus === 'processed' || $curStatus === 'approved') {
            header('Location: refunds.php?msg=already_processed');
            exit;
        }

        // Fetch refund & payment data
        $stmt = $pdo->prepare("SELECT rf.*, p.transaction_id, p.payment_method FROM reserva_refunds rf JOIN reserva_payments p ON rf.payment_id = p.id WHERE rf.id = ?");
        $stmt->execute([$id]);
        $refundData = $stmt->fetch(PDO::FETCH_ASSOC);

        $notes = trim($notes . ($notes !== '' ? ' | ' : '') . 'Manual refund processing required; no payment service is connected.');

        $pdo->prepare("UPDATE reserva_refunds SET status = 'processed', processed_by = ?, processed_at = NOW(), admin_notes = ? WHERE id = ?")
            ->execute([$_SESSION['user_id'], $notes, $id]);
            
        // Notify Guest
        if ($refundData) {
            $resId = $refundData['reservation_id'];
            $amount = $refundData['amount'];
            
            $stmt = $pdo->prepare("SELECT user_id FROM reserva_reservations WHERE id = ?");
            $stmt->execute([$resId]);
            $userId = $stmt->fetchColumn();
            if ($userId) {
                $msg = "Your refund request of ₱" . number_format($amount, 2) . " has been approved and processed successfully.";
                $pdo->prepare("INSERT INTO reserva_notifications (user_id, reservation_id, message, type) VALUES (?, ?, ?, 'refund')")
                    ->execute([$userId, $resId, $msg]);
            }
        }
        
        header('Location: refunds.php?msg=approved');
        exit;
    }

    // Reject Refund Action
    if ($action === 'reject') {
        $id = intval($_POST['id']);
        $rejectionReason = trim($_POST['rejection_reason'] ?? 'Outside refund policy');
        $notes = trim($_POST['notes'] ?? '');
        
        $pdo->prepare("UPDATE reserva_refunds SET status = 'rejected', processed_by = ?, processed_at = NOW(), admin_notes = ?, rejection_reason = ? WHERE id = ?")
            ->execute([$_SESSION['user_id'], $notes, $rejectionReason, $id]);
            
        // Notify Guest
        $stmt = $pdo->prepare("SELECT reservation_id, amount FROM reserva_refunds WHERE id = ?");
        $stmt->execute([$id]);
        $refundData = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($refundData) {
            $resId = $refundData['reservation_id'];
            $amount = $refundData['amount'];
            
            $stmt = $pdo->prepare("SELECT user_id FROM reserva_reservations WHERE id = ?");
            $stmt->execute([$resId]);
            $userId = $stmt->fetchColumn();
            if ($userId) {
                $msg = "Your refund request of ₱" . number_format($amount, 2) . " has been declined. Reason: " . $rejectionReason;
                $pdo->prepare("INSERT INTO reserva_notifications (user_id, reservation_id, message, type) VALUES (?, ?, ?, 'refund')")
                    ->execute([$userId, $resId, $msg]);
            }
        }

        header('Location: refunds.php?msg=rejected');
        exit;
    }
}

// Fetch all refunds with reservation, guest, room, and payment details
$refunds = $pdo->query("
    SELECT rf.*, r.total_amount, r.check_in, r.check_out, r.starts_at, r.cancellation_fee, r.is_advance_booking, r.status as reservation_status,
           u.name as guest, u.email, u.phone, rm.room_number, rm.room_type,
           p.amount as paid_amount, p.payment_method, p.transaction_id, p.paymongo_ref,
           up.name as processed_by_name
    FROM reserva_refunds rf
    JOIN reserva_reservations r ON rf.reservation_id = r.id
    JOIN reserva_users u ON r.user_id = u.id
    JOIN reserva_rooms rm ON r.room_id = rm.id
    JOIN reserva_payments p ON rf.payment_id = p.id
    LEFT JOIN reserva_users up ON rf.processed_by = up.id
    ORDER BY rf.requested_at DESC
")->fetchAll();

// Read-only policy estimate uses the same configured cutoff and reservation-total fee basis as guest cancellation.
foreach ($refunds as &$policyRefund) {
    try {
        $policyRequested = new DateTimeImmutable($policyRefund['requested_at'], new DateTimeZone('Asia/Manila'));
        $policyRefund['policy_assessment'] = reservaCancellationAssessment($policyRefund, (float)$policyRefund['paid_amount'], $policyRequested);
    } catch (Throwable $e) {
        $policyRefund['policy_assessment'] = ['tone'=>'non-eligible','label'=>'Administrator review','amount'=>null,'text'=>'Verify the request and arrival timestamps before estimating a refund.'];
    }
}
unset($policyRefund);

// KPI Calculations and Quick Tab Counts
$totalRefundsCount = count($refunds);
$pendingCount = 0;
$approvedCount = 0;
$rejectedCount = 0;
$processedCount = 0;
$totalRefunded = 0;

foreach ($refunds as $rf) {
    if ($rf['status'] === 'pending') {
        $pendingCount++;
    } elseif ($rf['status'] === 'approved') {
        $approvedCount++;
        $totalRefunded += floatval($rf['amount']);
    } elseif ($rf['status'] === 'processed') {
        $processedCount++;
        $totalRefunded += floatval($rf['amount']);
    } elseif ($rf['status'] === 'rejected') {
        $rejectedCount++;
    }
}

$approvedDisplayCount = $approvedCount + $processedCount;
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <?php require_once __DIR__ . '/../includes/favicon.php'; echo reservaFaviconLinks('../'); ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Refund Management - RESERVA Admin</title>
    <link rel="stylesheet" href="../assets/css/style.css?v=<?= time() ?>">
    <style>
        /* Design Tokens & Theme Variables */
        :root {
            --rf-surface: #FFFFFF;
            --rf-surface-subtle: #F8FAFC;
            --rf-bg: #F8FAFC;
            --rf-border: #E2E8F0;
            --rf-border-subtle: #F1F5F9;
            --rf-text-primary: #0F172A;
            --rf-text-secondary: #64748B;
            --rf-text-muted: #94A3B8;
            --rf-purple: #7C3AED;
            --rf-purple-hover: #6D28D9;
            --rf-gold: #C8A951;
            --rf-gold-hover: #B3933B;
            --rf-green: #059669;
            --rf-amber: #D97706;
            --rf-red: #DC2626;
            --rf-blue: #2563EB;
            --rf-hover-bg: #F8FAFC;
            --rf-card-shadow: 0 1px 3px rgba(0, 0, 0, 0.04), 0 1px 2px rgba(0, 0, 0, 0.02);
            --rf-card-shadow-hover: 0 8px 16px -2px rgba(0, 0, 0, 0.06), 0 4px 6px -2px rgba(0, 0, 0, 0.03);
        }

        [data-theme="dark"] {
            --rf-surface: #1E293B;
            --rf-surface-subtle: #172033;
            --rf-bg: #0F172A;
            --rf-border: #334155;
            --rf-border-subtle: #1E293B;
            --rf-text-primary: #F8FAFC;
            --rf-text-secondary: #94A3B8;
            --rf-text-muted: #64748B;
            --rf-purple: #A855F7;
            --rf-purple-hover: #9333EA;
            --rf-gold: #EAB308;
            --rf-gold-hover: #CA8A04;
            --rf-green: #34D399;
            --rf-amber: #FBBF24;
            --rf-red: #F87171;
            --rf-blue: #60A5FA;
            --rf-hover-bg: rgba(255, 255, 255, 0.03);
            --rf-card-shadow: 0 4px 6px -1px rgba(0,0,0,0.2);
            --rf-card-shadow-hover: 0 10px 20px -3px rgba(0,0,0,0.3);
        }

        /* Page Layout */
        .rf-page-header {
            margin-bottom: 24px;
        }
        .rf-page-title {
            margin: 0 0 6px 0;
            font-size: 26px;
            font-weight: 700;
            color: var(--rf-text-primary);
            letter-spacing: -0.3px;
        }
        .rf-page-subtitle {
            color: var(--rf-text-secondary);
            margin: 0;
            font-size: 14px;
            font-weight: 400;
        }

        /* KPI Cards Grid */
        .kpi-grid {
            display: grid;
            grid-template-columns: repeat(4, 1fr);
            gap: 18px;
            margin-bottom: 24px;
        }
        @media (max-width: 1024px) {
            .kpi-grid { grid-template-columns: repeat(2, 1fr); }
        }
        @media (max-width: 600px) {
            .kpi-grid { grid-template-columns: 1fr; }
        }

        .kpi-card {
            background: var(--rf-surface);
            border-radius: 14px;
            border: 1px solid var(--rf-border);
            padding: 20px 22px;
            box-shadow: var(--rf-card-shadow);
            display: flex;
            flex-direction: column;
            justify-content: space-between;
            min-height: 122px;
            box-sizing: border-box;
            cursor: pointer;
            position: relative;
            transition: all 0.2s cubic-bezier(0.16, 1, 0.3, 1);
            user-select: none;
        }
        .kpi-card:hover {
            transform: translateY(-2px);
            box-shadow: var(--rf-card-shadow-hover);
            border-color: var(--rf-text-muted);
        }
        .kpi-card.active {
            border-color: var(--rf-purple);
            box-shadow: 0 0 0 2px rgba(124, 58, 237, 0.2), var(--rf-card-shadow-hover);
            background: var(--rf-surface);
        }

        .kpi-card-top {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
        }
        .kpi-title {
            font-size: 12.5px;
            font-weight: 600;
            color: var(--rf-text-secondary);
            text-transform: uppercase;
            letter-spacing: 0.4px;
        }
        .kpi-icon-pill {
            width: 32px;
            height: 32px;
            border-radius: 8px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            flex-shrink: 0;
        }
        .kpi-icon-pending { background: rgba(245, 158, 11, 0.1); color: var(--rf-amber); }
        .kpi-icon-approved { background: rgba(16, 185, 129, 0.1); color: var(--rf-green); }
        .kpi-icon-rejected { background: rgba(239, 68, 68, 0.1); color: var(--rf-red); }
        .kpi-icon-total { background: rgba(124, 58, 237, 0.1); color: var(--rf-purple); }

        .kpi-value {
            font-size: 26px;
            font-weight: 700;
            color: var(--rf-text-primary);
            font-family: 'Playfair Display', Georgia, serif;
            line-height: 1.15;
            margin: 8px 0 4px;
            letter-spacing: -0.3px;
        }
        .kpi-desc {
            font-size: 12px;
            color: var(--rf-text-secondary);
            display: flex;
            align-items: center;
            gap: 4px;
        }

        /* Quick Status Filter Tabs */
        .rf-tabs-wrapper {
            margin-bottom: 14px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            flex-wrap: wrap;
        }
        .rf-quick-tabs {
            display: inline-flex;
            background: var(--rf-surface-subtle);
            padding: 4px;
            border-radius: 10px;
            border: 1px solid var(--rf-border);
            gap: 4px;
        }
        .rf-tab {
            padding: 6px 14px;
            border-radius: 7px;
            border: none;
            background: transparent;
            color: var(--rf-text-secondary);
            font-size: 13px;
            font-weight: 600;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            gap: 6px;
            transition: all 0.18s ease;
        }
        .rf-tab:hover {
            color: var(--rf-text-primary);
            background: rgba(0, 0, 0, 0.03);
        }
        [data-theme="dark"] .rf-tab:hover {
            background: rgba(255, 255, 255, 0.05);
        }
        .rf-tab.active {
            background: var(--rf-surface);
            color: var(--rf-text-primary);
            box-shadow: 0 1px 3px rgba(0,0,0,0.06);
            border: 1px solid var(--rf-border);
        }
        .rf-tab-count {
            display: inline-block;
            padding: 1px 6px;
            border-radius: 10px;
            font-size: 11px;
            font-weight: 700;
            background: rgba(0, 0, 0, 0.05);
            color: var(--rf-text-secondary);
        }
        .rf-tab.active .rf-tab-count {
            background: rgba(124, 58, 237, 0.12);
            color: var(--rf-purple);
        }

        /* Toolbar & Advanced Filters */
        .toolbar {
            display: flex;
            flex-wrap: wrap;
            gap: 12px;
            justify-content: space-between;
            align-items: center;
            background: var(--rf-surface);
            padding: 14px 18px;
            border-radius: 14px;
            border: 1px solid var(--rf-border);
            margin-bottom: 20px;
            box-shadow: var(--rf-card-shadow);
        }
        .toolbar-left {
            display: flex;
            gap: 10px;
            align-items: center;
            flex-wrap: wrap;
            flex: 1;
        }
        .toolbar-right {
            display: flex;
            gap: 8px;
            align-items: center;
        }

        .search-box {
            position: relative;
            min-width: 260px;
            flex: 1;
            max-width: 380px;
        }
        .search-box svg {
            position: absolute;
            left: 12px;
            top: 50%;
            transform: translateY(-50%);
            color: var(--rf-text-muted);
            pointer-events: none;
        }
        .search-input {
            width: 100%;
            height: 40px;
            box-sizing: border-box;
            padding: 8px 36px 8px 36px;
            border-radius: 9px;
            border: 1px solid var(--rf-border);
            font-family: 'Inter', sans-serif;
            font-size: 13px;
            outline: none;
            background: var(--rf-surface);
            color: var(--rf-text-primary);
            transition: all 0.18s ease;
        }
        .search-input:focus {
            border-color: var(--rf-purple);
            box-shadow: 0 0 0 2px rgba(124, 58, 237, 0.15);
        }
        .search-clear-btn {
            position: absolute;
            right: 10px;
            top: 50%;
            transform: translateY(-50%);
            background: none;
            border: none;
            color: var(--rf-text-muted);
            cursor: pointer;
            font-size: 16px;
            line-height: 1;
            padding: 2px 4px;
            border-radius: 4px;
        }
        .search-clear-btn:hover { color: var(--rf-text-primary); }

        .filter-select {
            height: 40px;
            box-sizing: border-box;
            padding: 8px 12px;
            border-radius: 9px;
            border: 1px solid var(--rf-border);
            font-family: 'Inter', sans-serif;
            font-size: 13px;
            outline: none;
            background: var(--rf-surface);
            cursor: pointer;
            color: var(--rf-text-primary);
            font-weight: 500;
            transition: border 0.18s;
        }
        .filter-select:focus {
            border-color: var(--rf-purple);
        }
        [data-theme="dark"] .filter-select option {
            background: var(--rf-surface);
        }

        .btn-action {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            height: 40px;
            padding: 0 14px;
            font-size: 13px;
            font-weight: 600;
            border-radius: 9px;
            border: 1px solid var(--rf-border);
            background: var(--rf-surface);
            color: var(--rf-text-primary);
            cursor: pointer;
            transition: all 0.18s;
            white-space: nowrap;
        }
        .btn-action:hover {
            background: var(--rf-surface-subtle);
            border-color: var(--rf-text-secondary);
        }

        /* Table Container & Table Hierarchy */
        .table-container {
            background: var(--rf-surface);
            border-radius: 14px;
            border: 1px solid var(--rf-border);
            overflow: hidden;
            box-shadow: var(--rf-card-shadow);
        }
        .table {
            width: 100%;
            border-collapse: collapse;
            text-align: left;
        }
        .table th {
            padding: 14px 18px;
            font-size: 11.5px;
            font-weight: 700;
            color: var(--rf-text-secondary);
            text-transform: uppercase;
            letter-spacing: 0.5px;
            border-bottom: 1px solid var(--rf-border);
            background: var(--rf-surface-subtle);
            position: sticky;
            top: 0;
            z-index: 5;
            white-space: nowrap;
        }
        .table td {
            padding: 14px 18px;
            font-size: 13.5px;
            color: var(--rf-text-primary);
            border-bottom: 1px solid var(--rf-border);
            vertical-align: middle;
        }
        .table tbody tr {
            transition: background 0.15s ease;
        }
        .table tbody tr:hover td {
            background: var(--rf-hover-bg);
        }
        .table tbody tr:last-child td {
            border-bottom: none;
        }

        /* Table Specific Data Elements */
        .guest-cell {
            display: flex;
            align-items: center;
            gap: 10px;
        }
        .guest-avatar {
            width: 34px;
            height: 34px;
            border-radius: 50%;
            background: linear-gradient(135deg, #7C3AED 0%, #6D28D9 100%);
            color: #FFFFFF;
            display: flex;
            align-items: center;
            justify-content: center;
            font-weight: 700;
            font-size: 12px;
            text-transform: uppercase;
            flex-shrink: 0;
            box-shadow: 0 2px 4px rgba(124, 58, 237, 0.2);
        }
        .guest-name {
            font-weight: 600;
            color: var(--rf-text-primary);
            line-height: 1.25;
            font-size: 13.5px;
        }
        .guest-sub {
            font-size: 11.5px;
            color: var(--rf-text-secondary);
            margin-top: 2px;
        }

        .res-pill {
            display: inline-block;
            font-family: 'SFMono-Regular', Consolas, 'Liberation Mono', Menlo, monospace;
            font-size: 12px;
            font-weight: 600;
            color: var(--rf-purple);
            background: rgba(124, 58, 237, 0.08);
            padding: 2px 6px;
            border-radius: 5px;
            letter-spacing: 0.2px;
        }
        .room-text {
            font-weight: 600;
            color: var(--rf-text-primary);
            font-size: 13px;
        }
        .room-sub {
            font-size: 11.5px;
            color: var(--rf-text-secondary);
            margin-top: 2px;
        }

        .pay-amount {
            font-family: 'Outfit', sans-serif;
            font-weight: 600;
            font-size: 14px;
            color: var(--rf-text-primary);
        }
        .pay-method {
            font-size: 11.5px;
            color: var(--rf-text-secondary);
            margin-top: 2px;
        }

        .refund-amount-cell {
            font-family: 'Outfit', sans-serif;
            font-weight: 700;
            font-size: 15px;
            color: var(--rf-text-primary);
        }
        .refund-amount-cell.highlight {
            color: #B45309;
        }
        [data-theme="dark"] .refund-amount-cell.highlight {
            color: #FBBF24;
        }

        .reason-cell {
            max-width: 180px;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
            font-size: 12.5px;
            color: var(--rf-text-secondary);
        }

        /* Status Badges */
        .badge {
            padding: 4px 10px;
            border-radius: 6px;
            font-size: 11.5px;
            font-weight: 600;
            display: inline-flex;
            align-items: center;
            gap: 5px;
            white-space: nowrap;
            letter-spacing: 0.1px;
        }
        .badge-dot {
            width: 6px;
            height: 6px;
            border-radius: 50%;
        }
        .badge-pending {
            background: rgba(245, 158, 11, 0.1);
            color: var(--rf-amber);
            border: 1px solid rgba(245, 158, 11, 0.25);
        }
        .badge-pending .badge-dot { background: var(--rf-amber); }

        .badge-approved {
            background: rgba(16, 185, 129, 0.1);
            color: var(--rf-green);
            border: 1px solid rgba(16, 185, 129, 0.25);
        }
        .badge-approved .badge-dot { background: var(--rf-green); }

        .badge-processed {
            background: rgba(16, 185, 129, 0.1);
            color: var(--rf-green);
            border: 1px solid rgba(16, 185, 129, 0.25);
        }
        .badge-processed .badge-dot { background: var(--rf-green); }

        .badge-rejected {
            background: rgba(239, 68, 68, 0.1);
            color: var(--rf-red);
            border: 1px solid rgba(239, 68, 68, 0.25);
        }
        .badge-rejected .badge-dot { background: var(--rf-red); }

        /* Action Buttons in Table */
        .rf-table-actions {
            display: flex;
            align-items: center;
            justify-content: flex-end;
            gap: 6px;
        }
        .rf-btn-review {
            height: 32px;
            padding: 0 12px;
            border-radius: 7px;
            background: linear-gradient(135deg, #7C3AED 0%, #6D28D9 100%);
            color: #FFFFFF !important;
            border: none;
            font-size: 12.5px;
            font-weight: 600;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            gap: 4px;
            box-shadow: 0 2px 6px rgba(124, 58, 237, 0.25);
            transition: all 0.18s;
            white-space: nowrap;
        }
        .rf-btn-review:hover {
            transform: translateY(-1px);
            box-shadow: 0 4px 10px rgba(124, 58, 237, 0.35);
        }

        .rf-btn-view {
            height: 32px;
            padding: 0 12px;
            border-radius: 7px;
            background: var(--rf-surface);
            color: var(--rf-text-primary);
            border: 1px solid var(--rf-border);
            font-size: 12.5px;
            font-weight: 600;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            gap: 4px;
            transition: all 0.18s;
            white-space: nowrap;
        }
        .rf-btn-view:hover {
            background: var(--rf-surface-subtle);
            border-color: var(--rf-purple);
            color: var(--rf-purple);
        }

        .rf-btn-more {
            width: 32px;
            height: 32px;
            border-radius: 7px;
            background: transparent;
            border: 1px solid var(--rf-border);
            color: var(--rf-text-secondary);
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            transition: all 0.18s;
        }
        .rf-btn-more:hover {
            background: var(--rf-surface-subtle);
            color: var(--rf-text-primary);
        }

        /* Empty State */
        .empty-state {
            text-align: center;
            padding: 44px 20px;
            color: var(--rf-text-secondary);
        }
        .empty-icon-wrap {
            width: 56px;
            height: 56px;
            border-radius: 50%;
            background: var(--rf-surface-subtle);
            border: 1px dashed var(--rf-border);
            color: var(--rf-text-muted);
            display: inline-flex;
            align-items: center;
            justify-content: center;
            margin-bottom: 12px;
        }
        .empty-title {
            font-size: 16px;
            font-weight: 700;
            color: var(--rf-text-primary);
            margin: 0 0 6px 0;
        }
        .empty-desc {
            font-size: 13px;
            color: var(--rf-text-secondary);
            max-width: 380px;
            margin: 0 auto 16px;
            line-height: 1.45;
        }
        .btn-clear-filters {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            height: 34px;
            padding: 0 14px;
            font-size: 12.5px;
            font-weight: 600;
            border-radius: 7px;
            border: 1px solid var(--rf-border);
            background: var(--rf-surface);
            color: var(--rf-text-primary);
            cursor: pointer;
            transition: all 0.18s;
        }
        .btn-clear-filters:hover {
            border-color: var(--rf-purple);
            color: var(--rf-purple);
            background: rgba(124, 58, 237, 0.04);
        }

        /* Slide-over Side Drawer */
        .drawer-overlay {
            position: fixed;
            top: 0;
            left: 0;
            width: 100%;
            height: 100%;
            background: rgba(15, 23, 42, 0.4);
            backdrop-filter: blur(4px);
            z-index: 1000;
            opacity: 0;
            pointer-events: none;
            transition: opacity 0.28s ease;
        }
        .drawer-overlay.show {
            opacity: 1;
            pointer-events: auto;
        }
        .drawer {
            position: fixed;
            top: 0;
            right: -560px;
            width: 520px;
            max-width: 100%;
            height: 100%;
            background: var(--rf-surface);
            border-left: 1px solid var(--rf-border);
            box-shadow: -12px 0 36px rgba(0, 0, 0, 0.08);
            z-index: 1001;
            display: flex;
            flex-direction: column;
            transition: right 0.32s cubic-bezier(0.16, 1, 0.3, 1);
        }
        .drawer.show {
            right: 0;
        }
        .drawer-header {
            padding: 20px 24px;
            border-bottom: 1px solid var(--rf-border);
            display: flex;
            align-items: center;
            justify-content: space-between;
            background: var(--rf-surface);
        }
        .drawer-title-group {
            display: flex;
            flex-direction: column;
            gap: 2px;
        }
        .drawer-title {
            margin: 0;
            font-size: 18px;
            font-weight: 700;
            color: var(--rf-text-primary);
            letter-spacing: -0.2px;
        }
        .drawer-sub {
            font-size: 12px;
            color: var(--rf-text-secondary);
        }
        .drawer-close {
            background: none;
            border: none;
            color: var(--rf-text-secondary);
            cursor: pointer;
            width: 32px;
            height: 32px;
            display: flex;
            align-items: center;
            justify-content: center;
            border-radius: 8px;
            font-size: 20px;
            transition: all 0.18s;
        }
        .drawer-close:hover {
            background: var(--rf-surface-subtle);
            color: var(--rf-text-primary);
        }

        .drawer-body {
            padding: 24px;
            overflow-y: auto;
            flex-grow: 1;
            display: flex;
            flex-direction: column;
            gap: 20px;
        }

        /* Drawer Sections */
        .drawer-section {
            background: var(--rf-surface);
            border: 1px solid var(--rf-border);
            border-radius: 12px;
            padding: 16px 18px;
        }
        .drawer-section-title {
            font-size: 11px;
            font-weight: 700;
            color: var(--rf-text-secondary);
            text-transform: uppercase;
            letter-spacing: 0.5px;
            margin-bottom: 12px;
            display: flex;
            align-items: center;
            justify-content: space-between;
        }
        .drawer-grid-2 {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 12px;
        }
        .drawer-field {
            display: flex;
            flex-direction: column;
            gap: 2px;
        }
        .drawer-field-label {
            font-size: 11px;
            color: var(--rf-text-muted);
            font-weight: 500;
        }
        .drawer-field-value {
            font-size: 13.5px;
            font-weight: 600;
            color: var(--rf-text-primary);
        }

        /* Refund Request Highlight Surface */
        .drawer-highlight-box {
            background: linear-gradient(135deg, rgba(200, 169, 81, 0.08) 0%, rgba(200, 169, 81, 0.02) 100%);
            border: 1px solid rgba(200, 169, 81, 0.28);
            border-radius: 12px;
            padding: 16px 18px;
        }
        .drawer-highlight-top {
            display: flex;
            align-items: baseline;
            justify-content: space-between;
        }
        .drawer-highlight-label {
            font-size: 11px;
            font-weight: 700;
            color: #8C6D23;
            text-transform: uppercase;
            letter-spacing: 0.5px;
        }
        [data-theme="dark"] .drawer-highlight-label { color: #EAB308; }
        .drawer-highlight-amount {
            font-size: 24px;
            font-weight: 800;
            color: var(--rf-text-primary);
            font-family: 'Playfair Display', Georgia, serif;
            letter-spacing: -0.5px;
        }
        .drawer-reason-quote {
            margin-top: 10px;
            padding: 10px 14px;
            border-radius: 8px;
            background: var(--rf-surface-subtle);
            border: 1px solid var(--rf-border);
            font-size: 12.5px;
            color: var(--rf-text-primary);
            line-height: 1.5;
            font-style: italic;
        }
        [data-theme="dark"] .drawer-reason-quote {
            background: rgba(255, 255, 255, 0.03);
            border-color: var(--rf-border);
        }

        /* Eligibility & Policy Surface */
        .drawer-eligibility-box {
            background: var(--rf-surface-subtle);
            border: 1px solid var(--rf-border);
            border-radius: 12px;
            padding: 16px 18px;
        }
        .eligibility-pill {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 4px 10px;
            border-radius: 6px;
            font-size: 12px;
            font-weight: 700;
            margin-bottom: 8px;
        }
        .eligibility-pill.eligible-50 {
            background: rgba(245, 158, 11, 0.12);
            color: #B45309;
        }
        .eligibility-pill.eligible-100 {
            background: rgba(16, 185, 129, 0.12);
            color: #059669;
        }
        .eligibility-pill.non-eligible {
            background: rgba(239, 68, 68, 0.12);
            color: #DC2626;
        }
        .eligibility-desc {
            font-size: 12px;
            color: var(--rf-text-secondary);
            line-height: 1.45;
            margin: 0 0 10px 0;
        }
        .eligibility-calc-row {
            display: flex;
            justify-content: space-between;
            align-items: center;
            padding-top: 8px;
            border-top: 1px dashed var(--rf-border);
            font-size: 12px;
        }

        /* Processed / Finalized Box */
        .drawer-processed-banner {
            background: rgba(16, 185, 129, 0.08);
            border: 1px solid rgba(16, 185, 129, 0.25);
            border-radius: 10px;
            padding: 14px 16px;
        }
        .processed-banner-title {
            display: flex;
            align-items: center;
            gap: 6px;
            font-size: 13px;
            font-weight: 700;
            color: var(--rf-green);
            margin-bottom: 6px;
        }
        .processed-meta-grid {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 8px;
            font-size: 12px;
        }
        .processed-meta-item {
            display: flex;
            flex-direction: column;
        }
        .processed-meta-label { color: var(--rf-text-secondary); font-size: 11px; }
        .processed-meta-val { font-weight: 600; color: var(--rf-text-primary); }

        /* Rejection Banner */
        .drawer-rejected-banner {
            background: rgba(239, 68, 68, 0.08);
            border: 1px solid rgba(239, 68, 68, 0.25);
            border-radius: 10px;
            padding: 14px 16px;
        }
        .rejected-banner-title {
            display: flex;
            align-items: center;
            gap: 6px;
            font-size: 13px;
            font-weight: 700;
            color: var(--rf-red);
            margin-bottom: 4px;
        }

        /* Timeline Tracker */
        .timeline {
            position: relative;
            padding-left: 20px;
            margin-top: 6px;
        }
        .timeline::before {
            content: '';
            position: absolute;
            left: 6px;
            top: 6px;
            bottom: 6px;
            width: 2px;
            background: var(--rf-border);
        }
        .timeline-item {
            position: relative;
            margin-bottom: 14px;
        }
        .timeline-item:last-child {
            margin-bottom: 0;
        }
        .timeline-dot {
            position: absolute;
            left: -20px;
            top: 4px;
            width: 14px;
            height: 14px;
            border-radius: 50%;
            background: var(--rf-border);
            border: 3px solid var(--rf-surface);
        }
        .timeline-dot.done { background: var(--rf-green); }
        .timeline-dot.current { background: var(--rf-amber); }
        .timeline-dot.declined { background: var(--rf-red); }
        .timeline-title {
            font-size: 12.5px;
            font-weight: 600;
            color: var(--rf-text-primary);
        }
        .timeline-time {
            font-size: 11px;
            color: var(--rf-text-secondary);
        }

        /* Drawer Sticky Action Footer */
        .drawer-footer {
            padding: 18px 24px;
            border-top: 1px solid var(--rf-border);
            background: var(--rf-surface);
            display: flex;
            align-items: center;
            gap: 12px;
        }
        .drawer-btn-approve {
            flex: 1;
            height: 44px;
            border-radius: 10px;
            background: linear-gradient(135deg, #059669 0%, #047857 100%);
            color: #FFFFFF !important;
            border: none;
            font-size: 14px;
            font-weight: 600;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 6px;
            box-shadow: 0 2px 8px rgba(5, 150, 105, 0.25);
            transition: all 0.18s;
        }
        .drawer-btn-approve:hover {
            transform: translateY(-1px);
            box-shadow: 0 4px 12px rgba(5, 150, 105, 0.35);
        }
        .drawer-btn-reject {
            flex: 1;
            height: 44px;
            border-radius: 10px;
            background: transparent;
            color: var(--rf-red);
            border: 1px solid rgba(239, 68, 68, 0.3);
            font-size: 14px;
            font-weight: 600;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 6px;
            transition: all 0.18s;
        }
        .drawer-btn-reject:hover {
            background: rgba(239, 68, 68, 0.05);
            border-color: var(--rf-red);
        }

        /* Modal Dialogs */
        .rf-modal-overlay {
            position: fixed;
            top: 0;
            left: 0;
            width: 100%;
            height: 100%;
            background: rgba(15, 23, 42, 0.5);
            backdrop-filter: blur(4px);
            z-index: 2000;
            display: none;
            align-items: center;
            justify-content: center;
            padding: 20px;
            box-sizing: border-box;
        }
        .rf-modal-overlay.show {
            display: flex;
        }
        .rf-modal {
            background: var(--rf-surface);
            border-radius: 16px;
            border: 1px solid var(--rf-border);
            width: 100%;
            max-width: 460px;
            box-shadow: 0 20px 40px rgba(0, 0, 0, 0.15);
            overflow: hidden;
            animation: modalPop 0.22s cubic-bezier(0.16, 1, 0.3, 1);
        }
        @keyframes modalPop {
            from { opacity: 0; transform: scale(0.96) translateY(8px); }
            to { opacity: 1; transform: scale(1) translateY(0); }
        }

        .rf-modal-header {
            padding: 20px 24px 16px;
            display: flex;
            align-items: center;
            gap: 12px;
            border-bottom: 1px solid var(--rf-border);
        }
        .rf-modal-icon {
            width: 40px;
            height: 40px;
            border-radius: 10px;
            display: flex;
            align-items: center;
            justify-content: center;
            flex-shrink: 0;
        }
        .rf-modal-icon.success { background: rgba(16, 185, 129, 0.1); color: var(--rf-green); }
        .rf-modal-icon.danger { background: rgba(239, 68, 68, 0.1); color: var(--rf-red); }
        .rf-modal-title {
            margin: 0;
            font-size: 17px;
            font-weight: 700;
            color: var(--rf-text-primary);
        }
        .rf-modal-sub {
            margin: 2px 0 0;
            font-size: 12px;
            color: var(--rf-text-secondary);
        }
        .rf-modal-close {
            margin-left: auto;
            background: none;
            border: none;
            font-size: 20px;
            color: var(--rf-text-secondary);
            cursor: pointer;
            width: 30px;
            height: 30px;
            display: flex;
            align-items: center;
            justify-content: center;
            border-radius: 6px;
        }
        .rf-modal-close:hover { background: var(--rf-surface-subtle); color: var(--rf-text-primary); }

        .rf-modal-body {
            padding: 20px 24px;
        }
        .rf-modal-footer {
            padding: 16px 24px;
            background: var(--rf-surface-subtle);
            border-top: 1px solid var(--rf-border);
            display: flex;
            align-items: center;
            justify-content: flex-end;
            gap: 10px;
        }

        .rf-confirm-summary {
            background: var(--rf-surface-subtle);
            border: 1px solid var(--rf-border);
            border-radius: 10px;
            padding: 14px 16px;
            display: flex;
            flex-direction: column;
            gap: 8px;
        }
        .rf-confirm-row {
            display: flex;
            justify-content: space-between;
            align-items: center;
            font-size: 13px;
        }
        .rf-confirm-row .label { color: var(--rf-text-secondary); font-weight: 500; }
        .rf-confirm-row .val { color: var(--rf-text-primary); font-weight: 600; }
        .rf-confirm-row .amount { color: var(--rf-green); font-size: 16px; font-weight: 700; }
        .rf-confirm-row.highlight { padding: 4px 0; border-top: 1px dashed var(--rf-border); border-bottom: 1px dashed var(--rf-border); margin: 2px 0; }

        .rf-confirm-notice {
            margin-top: 14px;
            font-size: 12px;
            color: var(--rf-text-secondary);
            line-height: 1.45;
            display: flex;
            align-items: flex-start;
            gap: 8px;
        }
        .rf-confirm-notice svg { flex-shrink: 0; margin-top: 2px; color: var(--rf-amber); }

        .rf-form-group {
            display: flex;
            flex-direction: column;
            gap: 6px;
        }
        .rf-form-label {
            font-size: 12px;
            font-weight: 600;
            color: var(--rf-text-primary);
        }
        .rf-form-select {
            height: 40px;
            border-radius: 8px;
            border: 1px solid var(--rf-border);
            padding: 0 12px;
            font-family: 'Inter', sans-serif;
            font-size: 13px;
            outline: none;
            background: var(--rf-surface);
            color: var(--rf-text-primary);
        }
        .rf-form-textarea {
            height: 76px;
            border-radius: 8px;
            border: 1px solid var(--rf-border);
            padding: 10px 12px;
            font-family: 'Inter', sans-serif;
            font-size: 13px;
            outline: none;
            background: var(--rf-surface);
            color: var(--rf-text-primary);
            resize: none;
        }
        .rf-form-select:focus, .rf-form-textarea:focus {
            border-color: var(--rf-purple);
        }

        .rf-modal-btn {
            height: 38px;
            padding: 0 16px;
            border-radius: 8px;
            font-size: 13px;
            font-weight: 600;
            cursor: pointer;
            transition: all 0.18s;
            border: none;
        }
        .rf-modal-btn.cancel {
            background: transparent;
            color: var(--rf-text-secondary);
            border: 1px solid var(--rf-border);
        }
        .rf-modal-btn.cancel:hover {
            background: var(--rf-surface);
            color: var(--rf-text-primary);
        }
        .rf-modal-btn.approve {
            background: var(--rf-green);
            color: #FFFFFF;
        }
        .rf-modal-btn.approve:hover {
            background: #047857;
        }
        .rf-modal-btn.reject {
            background: var(--rf-red);
            color: #FFFFFF;
        }
        .rf-modal-btn.reject:hover {
            background: #B91C1C;
        }

        /* Responsive adjustments */
        @media (max-width: 768px) {
            .table-container { border: none; background: transparent; box-shadow: none; }
            .table thead { display: none; }
            .table, .table tbody, .table tr, .table td { display: block; width: 100%; box-sizing: border-box; }
            .table tbody tr {
                background: var(--rf-surface);
                border: 1px solid var(--rf-border);
                border-radius: 12px;
                padding: 16px;
                margin-bottom: 12px;
                box-shadow: var(--rf-card-shadow);
            }
            .table td {
                padding: 6px 0;
                border: none;
                display: flex;
                justify-content: space-between;
                align-items: center;
            }
            .table td::before {
                content: attr(data-label);
                font-size: 11.5px;
                font-weight: 600;
                color: var(--rf-text-secondary);
                text-transform: uppercase;
            }
            .table td:first-child {
                padding-bottom: 10px;
                border-bottom: 1px solid var(--rf-border);
                margin-bottom: 6px;
            }
            .table td:first-child::before { display: none; }
            .table td:last-child {
                padding-top: 10px;
                border-top: 1px solid var(--rf-border);
                margin-top: 6px;
            }
            .rf-table-actions { width: 100%; justify-content: stretch; }
            .rf-btn-review, .rf-btn-view { width: 100%; justify-content: center; height: 38px; }
            .drawer { width: 100%; }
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
        
        <!-- Header -->
        <div class="rf-page-header">
            <div class="admin-eyebrow">FRONT DESK OPERATIONS</div>
            <h1 class="rf-page-title">Refund Management</h1>
            <p class="rf-page-subtitle">Review, approve, reject, and track guest refund requests.</p>
        </div>

        <?php if (isset($_GET['msg'])): ?>
            <?php 
                $msgType = $_GET['msg'];
                $msgText = 'Refund status updated.';
                $isGreen = in_array($msgType, ['approved', 'processed']);
                if ($msgType === 'approved') $msgText = 'Refund request approved and processed successfully.';
                if ($msgType === 'rejected') $msgText = 'Refund request has been declined.';
                if ($msgType === 'already_processed') $msgText = 'Notice: This refund request was already finalized.';
            ?>
            <div style="background: <?= $isGreen ? 'rgba(16, 185, 129, 0.1)' : 'rgba(239, 68, 68, 0.1)' ?>; color: <?= $isGreen ? 'var(--rf-green)' : 'var(--rf-red)' ?>; border: 1px solid <?= $isGreen ? 'rgba(16, 185, 129, 0.25)' : 'rgba(239, 68, 68, 0.25)' ?>; padding: 12px 16px; border-radius: 10px; margin-bottom: 20px; font-weight: 600; font-size: 13.5px; display:flex; align-items:center; gap:8px;">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="20 6 9 17 4 12"/></svg>
                <?= htmlspecialchars($msgText) ?>
            </div>
        <?php endif; ?>

        <!-- Refund Summary Cards (4 Compact KPI Filters) -->
        <div class="kpi-grid">
            <!-- 1. Pending Refunds -->
            <div data-admin-enter class="kpi-card" id="kpiCardPending" onclick="setQuickTab('pending')" title="Click to filter by Pending Refunds">
                <div class="kpi-card-top">
                    <span class="kpi-title">Pending Refunds</span>
                    <div class="kpi-icon-pill kpi-icon-pending">
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>
                    </div>
                </div>
                <div>
                    <div class="kpi-value"><span data-admin-count="<?= (float) ($pendingCount) ?>" data-admin-format="number" data-admin-decimals="<?= strlen(explode('.', (string) ($pendingCount))[1] ?? '') ?>"><?= $pendingCount ?></span></div>
                    <div class="kpi-desc">Awaiting review</div>
                </div>
            </div>

            <!-- 2. Approved Refunds -->
            <div data-admin-enter class="kpi-card" id="kpiCardApproved" onclick="setQuickTab('approved')" title="Click to filter by Approved Refunds">
                <div class="kpi-card-top">
                    <span class="kpi-title">Approved Refunds</span>
                    <div class="kpi-icon-pill kpi-icon-approved">
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/></svg>
                    </div>
                </div>
                <div>
                    <div class="kpi-value"><span data-admin-count="<?= (float) ($approvedDisplayCount) ?>" data-admin-format="number" data-admin-decimals="<?= strlen(explode('.', (string) ($approvedDisplayCount))[1] ?? '') ?>"><?= $approvedDisplayCount ?></span></div>
                    <div class="kpi-desc">Approved requests</div>
                </div>
            </div>

            <!-- 3. Rejected Refunds -->
            <div data-admin-enter class="kpi-card" id="kpiCardRejected" onclick="setQuickTab('rejected')" title="Click to filter by Rejected Refunds">
                <div class="kpi-card-top">
                    <span class="kpi-title">Rejected Refunds</span>
                    <div class="kpi-icon-pill kpi-icon-rejected">
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><line x1="15" y1="9" x2="9" y2="15"/><line x1="9" y1="9" x2="15" y2="15"/></svg>
                    </div>
                </div>
                <div>
                    <div class="kpi-value"><span data-admin-count="<?= (float) ($rejectedCount) ?>" data-admin-format="number" data-admin-decimals="<?= strlen(explode('.', (string) ($rejectedCount))[1] ?? '') ?>"><?= $rejectedCount ?></span></div>
                    <div class="kpi-desc">Requests declined</div>
                </div>
            </div>

            <!-- 4. Total Refunded -->
            <div data-admin-enter class="kpi-card" id="kpiCardTotal" onclick="setQuickTab('processed')" title="Click to filter by Processed Refunds">
                <div class="kpi-card-top">
                    <span class="kpi-title">Total Refunded</span>
                    <div class="kpi-icon-pill kpi-icon-total">
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><path d="M7 21V4h6a5 5 0 0 1 0 10H7"/><line x1="4" y1="7" x2="17" y2="7"/><line x1="4" y1="11" x2="17" y2="11"/></svg>
                    </div>
                </div>
                <div>
                    <div class="kpi-value"><span data-admin-count="<?= (float) ($totalRefunded) ?>" data-admin-format="currency" data-admin-decimals="2" data-admin-prefix="₱" data-admin-grouping="true">₱<?= number_format($totalRefunded, 2) ?></span></div>
                    <div class="kpi-desc">Funds successfully returned</div>
                </div>
            </div>
        </div>

        <!-- Quick Status Filter Tabs -->
        <div class="rf-tabs-wrapper">
            <div class="rf-quick-tabs">
                <button type="button" class="rf-tab active" data-tab="all" onclick="setQuickTab('all')">
                    <span>All</span>
                    <span class="rf-tab-count" id="tabCountAll"><?= $totalRefundsCount ?></span>
                </button>
                <button type="button" class="rf-tab" data-tab="pending" onclick="setQuickTab('pending')">
                    <span>Pending</span>
                    <span class="rf-tab-count" id="tabCountPending"><?= $pendingCount ?></span>
                </button>
                <button type="button" class="rf-tab" data-tab="approved" onclick="setQuickTab('approved')">
                    <span>Approved</span>
                    <span class="rf-tab-count" id="tabCountApproved"><?= $approvedCount ?></span>
                </button>
                <button type="button" class="rf-tab" data-tab="rejected" onclick="setQuickTab('rejected')">
                    <span>Rejected</span>
                    <span class="rf-tab-count" id="tabCountRejected"><?= $rejectedCount ?></span>
                </button>
                <button type="button" class="rf-tab" data-tab="processed" onclick="setQuickTab('processed')">
                    <span>Processed</span>
                    <span class="rf-tab-count" id="tabCountProcessed"><?= $processedCount ?></span>
                </button>
            </div>
        </div>

        <!-- Toolbar & Search Filters -->
        <div class="toolbar">
            <div class="toolbar-left">
                <div class="search-box">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
                    <input type="text" id="refundSearch" class="search-input" placeholder="Search guest, reservation, room, refund ID...">
                    <button type="button" id="searchClearBtn" class="search-clear-btn" onclick="clearSearch()" style="display:none;" title="Clear search">×</button>
                </div>
                <select id="statusFilter" class="filter-select">
                    <option value="all">All Statuses</option>
                    <option value="pending">Pending</option>
                    <option value="approved">Approved</option>
                    <option value="rejected">Rejected</option>
                    <option value="processed">Processed</option>
                </select>
                <select id="methodFilter" class="filter-select">
                    <option value="all">All Payment Methods</option>
                    <option value="paymongo">PayMongo</option>
                    <option value="cash">Cash / Standard</option>
                </select>
                <select id="amountFilter" class="filter-select">
                    <option value="all">All Amount Ranges</option>
                    <option value="under_1000">Under ₱1,000</option>
                    <option value="1000_5000">₱1,000 - ₱5,000</option>
                    <option value="over_5000">Over ₱5,000</option>
                </select>
                <select id="dateFilter" class="filter-select">
                    <option value="all">All Dates</option>
                    <option value="today">Today</option>
                    <option value="week">This Week</option>
                    <option value="month">This Month</option>
                </select>
            </div>
            <div class="toolbar-right">
                <button type="button" class="btn-action" onclick="location.reload();" title="Refresh">
                    <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21.5 2v6h-6M21.34 15.57a10 10 0 1 1-.57-8.38l5.67-5.67"/></svg>
                    <span>Refresh</span>
                </button>
                <button type="button" class="btn-action" onclick="exportCSV();" title="Export CSV">
                    <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
                    <span>Export CSV</span>
                </button>
            </div>
        </div>

        <!-- Refunds Table -->
        <div class="table-container">
            <div style="overflow-x:auto;">
                <table class="table" id="refundTable">
                    <thead>
                        <tr>
                            <th>Guest</th>
                            <th>Reservation</th>
                            <th>Payment</th>
                            <th>Refund Requested</th>
                            <th>Reason</th>
                            <th>Status</th>
                            <th>Requested Date</th>
                            <th style="text-align:right;">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($refunds as $rf): ?>
                        <?php 
                            $initials = '';
                            $parts = explode(' ', trim($rf['guest']));
                            foreach($parts as $p) {
                                if(!empty($p)) $initials .= $p[0];
                            }
                            $initials = substr($initials, 0, 2);

                            $status = $rf['status'] ?? 'pending';
                            $statusLabel = $status === 'processed' ? 'Processed' : ucfirst($status);
                            $badgeClass = 'badge-' . $status;

                            $rfCode = 'RF-' . str_pad($rf['id'], 6, '0', STR_PAD_LEFT);
                            $resCode = RES_PREFIX . str_pad($rf['reservation_id'], 6, '0', STR_PAD_LEFT);
                            $roomLabel = 'Room ' . $rf['room_number'] . ' · ' . $rf['room_type'];
                            
                            $dateStr = date('M d, Y', strtotime($rf['requested_at']));
                            $timeStr = date('h:i A', strtotime($rf['requested_at']));

                            $reasonTrunc = htmlspecialchars($rf['reason'] ?: 'No reason specified');
                            if (mb_strlen($reasonTrunc) > 42) {
                                $reasonTrunc = mb_substr($reasonTrunc, 0, 40) . '...';
                            }
                        ?>
                        <tr class="refund-row" 
                            data-id="<?= $rf['id'] ?>"
                            data-rf-code="<?= strtolower($rfCode) ?>"
                            data-guest="<?= htmlspecialchars(strtolower($rf['guest'])) ?>" 
                            data-res="<?= htmlspecialchars(strtolower($rf['reservation_id'])) ?>"
                            data-res-code="<?= strtolower($resCode) ?>"
                            data-room="<?= htmlspecialchars(strtolower($rf['room_number'])) ?>"
                            data-status="<?= htmlspecialchars(strtolower($rf['status'])) ?>"
                            data-method="<?= htmlspecialchars(strtolower($rf['payment_method'])) ?>"
                            data-amount="<?= $rf['amount'] ?>"
                            data-date="<?= date('Y-m-d', strtotime($rf['requested_at'])) ?>">
                            
                            <!-- Guest -->
                            <td data-label="Guest">
                                <div class="guest-cell">
                                    <div class="guest-avatar"><?= htmlspecialchars($initials) ?></div>
                                    <div>
                                        <div class="guest-name"><?= htmlspecialchars($rf['guest']) ?></div>
                                        <div class="guest-sub"><?= htmlspecialchars($rf['email']) ?></div>
                                    </div>
                                </div>
                            </td>

                            <!-- Reservation -->
                            <td data-label="Reservation">
                                <div>
                                    <span class="res-pill"><?= $resCode ?></span>
                                    <div class="room-sub" style="margin-top: 3px;"><?= htmlspecialchars($roomLabel) ?></div>
                                </div>
                            </td>

                            <!-- Payment -->
                            <td data-label="Payment">
                                <div class="pay-amount">₱<?= number_format($rf['paid_amount'], 2) ?></div>
                                <div class="pay-method"><?= htmlspecialchars($rf['payment_method']) ?></div>
                            </td>

                            <!-- Refund Requested -->
                            <td data-label="Refund Requested">
                                <div class="refund-amount-cell highlight">₱<?= number_format($rf['amount'], 2) ?></div>
                            </td>

                            <!-- Reason -->
                            <td data-label="Reason">
                                <div class="reason-cell" title="<?= htmlspecialchars($rf['reason'] ?: 'No reason specified') ?>">
                                    <?= $reasonTrunc ?>
                                </div>
                            </td>

                            <!-- Status -->
                            <td data-label="Status">
                                <span class="badge <?= $badgeClass ?>">
                                    <span class="badge-dot"></span>
                                    <?= $statusLabel ?>
                                </span>
                            </td>

                            <!-- Requested Date -->
                            <td data-label="Requested Date">
                                <div style="font-weight: 600; font-size: 13px;"><?= $dateStr ?></div>
                                <div style="font-size: 11px; color: var(--rf-text-secondary);"><?= $timeStr ?></div>
                            </td>

                            <!-- Actions -->
                            <td data-label="Actions">
                                <div class="rf-table-actions">
                                    <?php if ($rf['status'] === 'pending'): ?>
                                        <button type="button" class="rf-btn-review" onclick='openDrawer(<?= json_encode($rf, JSON_HEX_APOS | JSON_HEX_QUOT) ?>)'>
                                            <span>Review</span>
                                        </button>
                                    <?php else: ?>
                                        <button type="button" class="rf-btn-view" onclick='openDrawer(<?= json_encode($rf, JSON_HEX_APOS | JSON_HEX_QUOT) ?>)'>
                                            <span>View Details</span>
                                        </button>
                                    <?php endif; ?>
                                </div>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <!-- Compact Empty State -->
            <div id="emptyState" class="empty-state" style="display: <?= empty($refunds) ? 'block' : 'none' ?>;">
                <div class="empty-icon-wrap">
                    <svg width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><circle cx="12" cy="12" r="10"/><path d="M8 12h8"/><path d="M12 8v8"/></svg>
                </div>
                <h4 class="empty-title">No refund requests</h4>
                <p class="empty-desc" id="emptyDesc">There are no refund requests matching the current filters.</p>
                <button type="button" class="btn-clear-filters" id="emptyClearBtn" onclick="resetAllFilters()">
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M18 6L6 18M6 6l12 12"/></svg>
                    <span>Clear Filters</span>
                </button>
            </div>
        </div>
    </div>
</div>

<!-- Slide-over Side Drawer (Review / Details Panel) -->
<div class="drawer-overlay" id="drawerOverlay" onclick="closeDrawer()"></div>
<div class="drawer" id="detailDrawer">
    <div class="drawer-header">
        <div class="drawer-title-group">
            <h3 class="drawer-title" id="drawerTitle">Refund Request</h3>
            <span class="drawer-sub" id="drawerSub">Review and manage guest refund request</span>
        </div>
        <button type="button" class="drawer-close" onclick="closeDrawer()" title="Close drawer">×</button>
    </div>
    
    <div class="drawer-body" id="drawerBody">
        <!-- Loaded dynamically via JavaScript -->
    </div>

    <!-- Sticky Footer Actions for Pending requests -->
    <div class="drawer-footer" id="drawerFooter" style="display:none;">
        <button type="button" class="drawer-btn-reject" id="drawerRejectBtn" onclick="triggerRejectModal()">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><line x1="15" y1="9" x2="9" y2="15"/><line x1="9" y1="9" x2="15" y2="15"/></svg>
            <span>Reject Request</span>
        </button>
        <button type="button" class="drawer-btn-approve" id="drawerApproveBtn" onclick="triggerApproveModal()">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/></svg>
            <span>Approve Refund</span>
        </button>
    </div>
</div>

<!-- Approval Confirmation Modal -->
<div class="rf-modal-overlay" id="approveModalOverlay">
    <div class="rf-modal">
        <div class="rf-modal-header">
            <div class="rf-modal-icon success">
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="20 6 9 17 4 12"/></svg>
            </div>
            <div>
                <h3 class="rf-modal-title">Approve Refund</h3>
                <p class="rf-modal-sub">Confirm initiating this guest refund</p>
            </div>
            <button type="button" class="rf-modal-close" onclick="closeApproveModal()">×</button>
        </div>
        <div class="rf-modal-body">
            <div class="rf-confirm-summary">
                <div class="rf-confirm-row">
                    <span class="label">Guest:</span>
                    <span class="val" id="apprModalGuest">-</span>
                </div>
                <div class="rf-confirm-row">
                    <span class="label">Reservation:</span>
                    <span class="val font-mono" id="apprModalRes">-</span>
                </div>
                <div class="rf-confirm-row highlight">
                    <span class="label">Refund Amount:</span>
                    <span class="val amount" id="apprModalAmount">-</span>
                </div>
                <div class="rf-confirm-row">
                    <span class="label">Payment Method:</span>
                    <span class="val" id="apprModalMethod">-</span>
                </div>
            </div>
            <div class="rf-confirm-notice">
                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><line x1="12" y1="16" x2="12" y2="12"/><line x1="12" y1="8" x2="12.01" y2="8"/></svg>
                <span>This action will initiate the refund process and record an approved refund event.</span>
            </div>
        </div>
        <div class="rf-modal-footer">
            <button type="button" class="rf-modal-btn cancel" onclick="closeApproveModal()">Cancel</button>
            <form method="POST" id="approveSubmitForm" style="margin:0;">
                <input type="hidden" name="action" value="approve">
                <input type="hidden" name="id" id="approveRefundId">
                <input type="hidden" name="notes" id="approveRefundNotes">
                <button type="submit" class="rf-modal-btn approve">Approve Refund</button>
            </form>
        </div>
    </div>
</div>

<!-- Rejection Confirmation Modal -->
<div class="rf-modal-overlay" id="rejectModalOverlay">
    <div class="rf-modal">
        <div class="rf-modal-header">
            <div class="rf-modal-icon danger">
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><circle cx="12" cy="12" r="10"/><line x1="15" y1="9" x2="9" y2="15"/><line x1="9" y1="9" x2="15" y2="15"/></svg>
            </div>
            <div>
                <h3 class="rf-modal-title">Decline Refund Request</h3>
                <p class="rf-modal-sub">Specify why this request is being declined</p>
            </div>
            <button type="button" class="rf-modal-close" onclick="closeRejectModal()">×</button>
        </div>
        <form method="POST" id="rejectSubmitForm" onsubmit="return validateRejectionForm()">
            <input type="hidden" name="action" value="reject">
            <input type="hidden" name="id" id="rejectRefundId">
            <div class="rf-modal-body">
                <div class="rf-confirm-summary" style="margin-bottom: 16px;">
                    <div class="rf-confirm-row">
                        <span class="label">Guest:</span>
                        <span class="val" id="rejModalGuest">-</span>
                    </div>
                    <div class="rf-confirm-row">
                        <span class="label">Reservation:</span>
                        <span class="val font-mono" id="rejModalRes">-</span>
                    </div>
                    <div class="rf-confirm-row">
                        <span class="label">Requested Amount:</span>
                        <span class="val" id="rejModalAmount">-</span>
                    </div>
                </div>
                
                <div class="rf-form-group">
                    <label class="rf-form-label" for="rejectionReasonSelect">
                        Rejection Reason <span style="color: var(--rf-red);">*</span>
                    </label>
                    <select id="rejectionReasonSelect" name="rejection_reason" class="rf-form-select" required>
                        <option value="">Select a reason...</option>
                        <option value="Outside refund period">Outside refund period</option>
                        <option value="Non-refundable booking">Non-refundable booking</option>
                        <option value="Insufficient documentation">Insufficient documentation</option>
                        <option value="Already processed">Already processed</option>
                        <option value="Cancelled after check-in date">Cancelled after check-in date</option>
                        <option value="Other">Other</option>
                    </select>
                </div>

                <div class="rf-form-group" style="margin-top: 14px;">
                    <label class="rf-form-label" for="rejectionInternalNotes">
                        Optional Internal Note / Explanation
                    </label>
                    <textarea id="rejectionInternalNotes" name="notes" class="rf-form-textarea" placeholder="Add private administrator notes regarding this decision..."></textarea>
                </div>
            </div>
            <div class="rf-modal-footer">
                <button type="button" class="rf-modal-btn cancel" onclick="closeRejectModal()">Cancel</button>
                <button type="submit" class="rf-modal-btn reject">Reject Request</button>
            </div>
        </form>
    </div>
</div>

<!-- API-driven controls removed from this copy. -->
</body>
</html>
