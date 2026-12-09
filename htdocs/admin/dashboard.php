<?php
require_once __DIR__.'/../includes/stays.php';
require_once '../config/db.php';
require_once '../includes/auth.php';
require_once '../includes/icons.php';
requireLogin(); requireAdmin();
require_once __DIR__.'/../includes/admin_operations.php';

// --- OPERATIONAL DATE CALCULATION ---
$today = date('Y-m-d');
$yesterday = date('Y-m-d', strtotime('-1 day'));

// Greeting based on time of day
$hour = (int)date('G');
if ($hour < 12) {
    $timeGreeting = 'Good morning';
} elseif ($hour < 18) {
    $timeGreeting = 'Good afternoon';
} else {
    $timeGreeting = 'Good evening';
}
$adminName = htmlspecialchars($_SESSION['name'] ?? 'Administrator');

// Counters share the same physical inventory contract as Rooms and Room Board.
$adminRoomSnapshot=adminRoomSnapshot($pdo);
$totalRooms=$adminRoomSnapshot['total'];
$occupiedRooms=$adminRoomSnapshot['counts']['occupied']; $availRooms=$adminRoomSnapshot['counts']['vacant'];
$reservedRooms=$adminRoomSnapshot['counts']['reserved']; $dirtyRoomsCount=$adminRoomSnapshot['counts']['used'];
$cleaningRoomsCount=$adminRoomSnapshot['counts']['cleaning']; $maintenanceRoomsCount=$adminRoomSnapshot['counts']['maintenance'];
$dirtyRoomsList=array_slice(array_values(array_filter($adminRoomSnapshot['rooms'],fn($r)=>$adminRoomSnapshot['states'][$r['id']]['state']==='used')),0,6);
$occupancyRate=$totalRooms?round(100*$occupiedRooms/$totalRooms):0;
$availPercentage=$totalRooms?round(100*$availRooms/$totalRooms):0;

// --- 2. TODAY'S OPERATIONS ---
$checkinsToday = (int)$pdo->query("SELECT COUNT(*) FROM reserva_reservations WHERE status IN ('confirmed','checked_in') AND check_in = '$today'")->fetchColumn();
$pendingArrivals = (int)$pdo->query("SELECT COUNT(*) FROM reserva_reservations WHERE status = 'confirmed' AND check_in = '$today'")->fetchColumn();
$arrivedToday = (int)$pdo->query("SELECT COUNT(*) FROM reserva_reservations WHERE status = 'checked_in' AND check_in = '$today'")->fetchColumn();

$checkoutsToday = (int)$pdo->query("SELECT COUNT(*) FROM reserva_reservations WHERE status = 'checked_in' AND check_out = '$today'")->fetchColumn();

// Next scheduled arrival / departure
$nextArrival = $pdo->query("
    SELECT r.*, u.name as guest, rm.room_number 
    FROM reserva_reservations r 
    JOIN reserva_users u ON r.user_id = u.id 
    JOIN reserva_rooms rm ON r.room_id = rm.id 
    WHERE r.status IN ('confirmed','pending') AND r.check_in >= '$today' 
    ORDER BY r.check_in ASC LIMIT 1
")->fetch(PDO::FETCH_ASSOC);

$nextDeparture = $pdo->query("
    SELECT r.*, u.name as guest, rm.room_number 
    FROM reserva_reservations r 
    JOIN reserva_users u ON r.user_id = u.id 
    JOIN reserva_rooms rm ON r.room_id = rm.id 
    WHERE r.status = 'checked_in' 
    ORDER BY r.check_out ASC LIMIT 1
")->fetch(PDO::FETCH_ASSOC);

// Revenue
$revToday = (float)$pdo->query("SELECT COALESCE(SUM(amount), 0) FROM reserva_payments WHERE status = 'paid' AND DATE(payment_date) = '$today'")->fetchColumn();
$revYesterday = (float)$pdo->query("SELECT COALESCE(SUM(amount), 0) FROM reserva_payments WHERE status = 'paid' AND DATE(payment_date) = '$yesterday'")->fetchColumn();
$revMonth = (float)$pdo->query("SELECT COALESCE(SUM(amount), 0) FROM reserva_payments WHERE status = 'paid' AND MONTH(payment_date) = MONTH('$today') AND YEAR(payment_date) = YEAR('$today')")->fetchColumn();
$trendRev = $revYesterday > 0 ? round((($revToday - $revYesterday) / $revYesterday) * 100) : 0;

// --- 3. ATTENTION REQUIRED ITEMS (RANKED BY URGENCY) ---
$pendingResCount = (int)$pdo->query("SELECT COUNT(*) FROM reserva_reservations r WHERE r.status='pending' AND COALESCE(r.needs_review,0)=0 AND r.ends_at>NOW() AND (r.hold_expires_at>NOW() OR EXISTS(SELECT 1 FROM reserva_payments p WHERE p.reservation_id=r.id AND p.status='paid'))")->fetchColumn();
$pendingRefundsCount = (int)$pdo->query("SELECT COUNT(*) FROM reserva_refunds WHERE status = 'pending'")->fetchColumn();

// Urgent/Emergency guest requests (Rank 1)
$urgentRequests = $pdo->query("
    SELECT gr.*, rm.room_number, u.name as guest_name 
    FROM reserva_guest_requests gr
    JOIN reserva_reservations r ON gr.reservation_id = r.id
    JOIN reserva_rooms rm ON r.room_id = rm.id
    JOIN reserva_users u ON gr.user_id = u.id
    WHERE gr.status IN ('submitted', 'assigned', 'in_progress')
      AND gr.priority IN ('urgent', 'emergency')
    ORDER BY gr.created_at DESC LIMIT 3
")->fetchAll(PDO::FETCH_ASSOC);
$urgentRequestsCount = count($urgentRequests);

$overdueCheckoutCount=count(array_filter($adminRoomSnapshot['states'],fn($state)=>$state['overdue']));
$actionItemsCount = $overdueCheckoutCount>0?1:0;
$actionItemsCount += $urgentRequestsCount + ($dirtyRoomsCount > 0 ? 1 : 0) + ($pendingResCount > 0 ? 1 : 0) + ($pendingRefundsCount > 0 ? 1 : 0) + ($maintenanceRoomsCount > 0 ? 1 : 0);

// --- 4. ACTIVE GUEST REQUESTS (ONLY ACTIVE / IN-PROGRESS / URGENT) ---
$activeRequests = $pdo->query("
    SELECT gr.*, rm.room_number, u.name as guest_name 
    FROM reserva_guest_requests gr
    JOIN reserva_reservations r ON gr.reservation_id = r.id
    JOIN reserva_rooms rm ON r.room_id = rm.id
    JOIN reserva_users u ON gr.user_id = u.id
    WHERE gr.status IN ('submitted', 'assigned', 'in_progress')
    ORDER BY 
        CASE WHEN gr.priority = 'emergency' THEN 1 WHEN gr.priority = 'urgent' THEN 2 ELSE 3 END,
        gr.created_at DESC
    LIMIT 4
")->fetchAll(PDO::FETCH_ASSOC);

$totalCompletedRequests = (int)$pdo->query("SELECT COUNT(*) FROM reserva_guest_requests WHERE status = 'completed'")->fetchColumn();

// --- 5. TODAY'S OPERATIONAL RESERVATIONS (ONLY TODAY + ACTIVE + UPCOMING) ---
$confirmed = (int)$pdo->query("SELECT COUNT(*) FROM reserva_reservations WHERE status = 'confirmed'")->fetchColumn();

$operationalReservations = $pdo->query("
    SELECT r.*, u.name as guest, rm.room_number, rm.room_type,
    (SELECT COALESCE(SUM(amount),0) FROM reserva_payments WHERE reservation_id = r.id AND status='paid') as amount_paid
    FROM reserva_reservations r
    JOIN reserva_users u ON r.user_id = u.id
    JOIN reserva_rooms rm ON r.room_id = rm.id
    WHERE (
        (r.check_in = '$today' AND r.status IN ('confirmed','pending'))
        OR (r.check_out = '$today' AND r.status = 'checked_in')
        OR (r.status = 'checked_in')
        OR (r.status='pending' AND r.ends_at>NOW() AND (r.hold_expires_at>NOW() OR EXISTS(SELECT 1 FROM reserva_payments p WHERE p.reservation_id=r.id AND p.status='paid')))
        OR (r.status = 'confirmed' AND r.check_in >= '$today' AND r.check_in <= DATE_ADD('$today', INTERVAL 7 DAY))
    )
    AND (r.status='checked_in' OR COALESCE(r.needs_review,0)=0)
    AND (r.status<>'pending' OR (r.ends_at>NOW() AND (r.hold_expires_at>NOW() OR EXISTS(SELECT 1 FROM reserva_payments p WHERE p.reservation_id=r.id AND p.status='paid'))))
    ORDER BY 
        CASE 
            WHEN r.check_in = '$today' AND r.status = 'confirmed' THEN 1
            WHEN r.check_out = '$today' AND r.status = 'checked_in' THEN 2
            WHEN r.status = 'pending' THEN 3
            WHEN r.status = 'checked_in' THEN 4
            ELSE 5
        END,
        r.check_in ASC
")->fetchAll(PDO::FETCH_ASSOC);

// --- 6. CONTINUOUS 6-MONTH REVENUE TIMELINE ---
$chartMonths = [];
for ($i = 5; $i >= 0; $i--) {
    $month = stayNow()->modify('first day of this month')->modify("-$i months");
    $mKey = $month->format('Y-m');
    $mLabel = $month->format('M Y');
    $chartMonths[$mKey] = ['label' => $mLabel, 'total' => 0];
}

$revRows = $pdo->query("
    SELECT DATE_FORMAT(payment_date, '%Y-%m') as mKey, SUM(amount) as total
    FROM reserva_payments
    WHERE status = 'paid' AND payment_date >= DATE_SUB('$today', INTERVAL 6 MONTH)
    GROUP BY mKey
")->fetchAll(PDO::FETCH_ASSOC);

foreach ($revRows as $r) {
    if (isset($chartMonths[$r['mKey']])) {
        $chartMonths[$r['mKey']]['total'] = (float)$r['total'];
    }
}
$continuousMonths = array_values($chartMonths);

// --- 7. BOOKING HEALTH & OPERATIONAL SNAPSHOT (NON-DUPLICATE METRICS) ---
$adminHealth=adminBookingHealth(adminMetricBookings($pdo),stayNow());
$avgStayLength=$adminHealth['alos']; $avgDailyRate=$adminHealth['adr'];
$collectionRate=$adminHealth['collection_rate'];
$nextSevenArrivals=(int)$pdo->query("SELECT COUNT(*) FROM reserva_reservations WHERE status='confirmed' AND needs_review=0 AND starts_at>=NOW() AND starts_at<DATE_ADD(NOW(),INTERVAL 7 DAY)")->fetchColumn();

$sixMonthTotal = array_sum(array_column($continuousMonths, 'total'));
$activeMonthsCount = count(array_filter(array_column($continuousMonths, 'total'), fn($v) => $v > 0));
$sixMonthAvg = $activeMonthsCount > 0 ? round($sixMonthTotal / $activeMonthsCount) : 0;
$peakRevenueMonth = null;
foreach ($continuousMonths as $revenueMonth) {
    if ($revenueMonth['total'] > 0 && ($peakRevenueMonth === null || $revenueMonth['total'] > $peakRevenueMonth['total'])) {
        $peakRevenueMonth = $revenueMonth;
    }
}

function formatTimeAgo($datetime) {
    $time = strtotime($datetime);
    $diff = time() - $time;
    if ($diff < 60) return "Just now";
    if ($diff < 3600) return floor($diff / 60) . "m ago";
    if ($diff < 86400) return floor($diff / 3600) . "h ago";
    return date('M d', $time);
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <?php require_once __DIR__ . '/../includes/favicon.php'; echo reservaFaviconLinks('../'); ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Hotel Overview - RESERVA Admin</title>
    <!-- Favicon / Browser Tab Icon -->
    <link rel="stylesheet" href="../assets/css/style.css?v=<?= time() ?>">
    <script src="../assets/vendor/chartjs/chart.umd.js"></script>
    <script src="../assets/js/admin-charts.js?v=3"></script>
    <style>
        /* =======================================================
           RESERVA ADMIN DASHBOARD - OPERATIONAL UX DESIGN SYSTEM
           ======================================================= */
        :root {
            --surface-card: #ffffff;
            --surface-subtle: #f8fafc;
            --surface-hover: #f1f5f9;
            --border-subtle: #e2e8f0;
            --border-divider: #edf2f7;
            
            --text-heading: #1e293b;
            --text-body: #334155;
            --text-muted: #64748b;
            --text-dim: #94a3b8;
            
            --gold-primary: #c8a951;
            --gold-hover: #b8962e;
            --gold-subtle: rgba(200, 169, 81, 0.12);
            --gold-border: rgba(200, 169, 81, 0.25);
            
            --navy-deep: #1e1b2e;
            
            --color-emerald: #059669;
            --color-emerald-bg: #ecfdf5;
            --color-emerald-border: #a7f3d0;
            
            --color-amber: #d97706;
            --color-amber-bg: #fffbeb;
            --color-amber-border: #fde68a;
            
            --color-rose: #dc2626;
            --color-rose-bg: #fef2f2;
            --color-rose-border: #fecaca;
            
            --color-blue: #2563eb;
            --color-blue-bg: #eff6ff;
            --color-blue-border: #bfdbfe;
            
            --color-purple: #7c3aed;
            --color-purple-bg: #f5f3ff;
            
            --radius-sm: var(--admin-btn-radius, 10px);
            --radius-md: var(--admin-panel-radius, 16px);
            --radius-lg: var(--admin-card-radius, 20px);
            
            --shadow-subtle: var(--admin-shadow, 0 4px 12px -2px rgba(0, 0, 0, 0.03));
            --shadow-hover: var(--admin-shadow-hover, 0 8px 20px -3px rgba(0, 0, 0, 0.06));
        }

        [data-theme=dark] {
            --surface-card: #202329;
            --surface-subtle: #1a1d23;
            --surface-hover: #292d35;
            --border-subtle: #333842;
            --border-divider: #2a2e37;
            --text-heading: #f1f5f9;
            --text-body: #cbd5e1;
            --text-muted: #94a3b8;
            --text-dim: #64748b;
            --shadow-subtle: 0 1px 3px rgba(0, 0, 0, 0.2);
            --shadow-hover: 0 4px 12px rgba(0, 0, 0, 0.3);
        }

        /* Layout Container */
        .dash-container {
            max-width: 1440px;
            margin: 0 auto;
            display: flex;
            flex-direction: column;
            gap: 20px;
        }

        /* Top Bar Clean Tuning */
        .admin-topbar-floating {
            margin-bottom: 4px !important;
            padding-bottom: 10px !important;
        }

        /* Top Header */
        .dash-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            padding-bottom: 16px;
            border-bottom: 1px solid var(--border-subtle);
            flex-wrap: wrap;
            gap: 12px;
        }
        .dh-eyebrow {
            font-size: 11px;
            font-weight: 700;
            color: var(--gold-primary);
            text-transform: uppercase;
            letter-spacing: 0.8px;
            margin-bottom: 2px;
        }
        .dh-main-title {
            font-size: 24px;
            font-weight: 700;
            color: var(--text-heading);
            margin: 0 0 4px 0;
            line-height: 1.2;
            letter-spacing: -0.3px;
        }
        .dh-meta {
            font-size: 13px;
            color: var(--text-muted);
            display: flex;
            align-items: center;
            gap: 8px;
            flex-wrap: wrap;
        }
        .dh-meta .bullet {
            color: var(--text-dim);
        }
        .dh-actions {
            display: flex;
            align-items: center;
            gap: 8px;
            flex-wrap: wrap;
        }

        /* Action Buttons */
        .btn-gold-action {
            background: var(--gold-primary);
            color: #ffffff;
            border: 1px solid var(--gold-primary);
            padding: 8px 15px;
            border-radius: var(--radius-sm);
            font-size: 13px;
            font-weight: 600;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            gap: 7px;
            text-decoration: none;
            transition: all 0.18s ease;
            box-shadow: 0 1px 2px rgba(0,0,0,0.04);
        }
        .btn-gold-action:hover {
            background: var(--gold-hover);
            border-color: var(--gold-hover);
            color: #ffffff;
        }
        .btn-secondary-action {
            background: var(--surface-card);
            border: 1px solid var(--border-subtle);
            color: var(--text-heading);
            padding: 8px 14px;
            border-radius: var(--radius-sm);
            font-size: 13px;
            font-weight: 600;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            gap: 7px;
            text-decoration: none;
            transition: all 0.18s ease;
        }
        .btn-secondary-action:hover {
            background: var(--surface-hover);
            border-color: var(--text-muted);
        }
        .btn-icon-action {
            background: var(--surface-card);
            border: 1px solid var(--border-subtle);
            color: var(--text-muted);
            width: 36px;
            height: 36px;
            border-radius: var(--radius-sm);
            display: inline-flex;
            align-items: center;
            justify-content: center;
            cursor: pointer;
            transition: all 0.18s ease;
        }
        .btn-icon-action:hover {
            background: var(--surface-hover);
            color: var(--text-heading);
            border-color: var(--text-muted);
        }

        /* General Card Surface */
        .dash-card {
            background: var(--surface-card);
            border: 1px solid var(--border-subtle);
            border-radius: var(--radius-lg);
            padding: 20px 22px;
            box-shadow: var(--shadow-subtle);
            transition: border-color 0.18s ease;
        }
        .dash-card:hover {
            border-color: #cbd5e1;
        }
        [data-theme=dark] .dash-card:hover {
            border-color: #475569;
        }

        .card-header-bar {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 14px;
            flex-wrap: wrap;
            gap: 10px;
        }
        .card-heading {
            font-size: 14px;
            font-weight: 700;
            color: var(--text-heading);
            margin: 0;
            display: flex;
            align-items: center;
            gap: 8px;
            letter-spacing: -0.2px;
        }
        .card-subtitle {
            font-size: 12px;
            color: var(--text-muted);
            margin-top: 1px;
        }
        .card-link {
            font-size: 12px;
            font-weight: 600;
            color: var(--gold-primary);
            text-decoration: none;
            display: inline-flex;
            align-items: center;
            gap: 4px;
            transition: color 0.15s ease;
        }
        .card-link:hover {
            color: var(--gold-hover);
            text-decoration: underline;
        }

        /* =========================================
           ROW 1: HOTEL OCCUPANCY & TODAY'S OPERATIONS
           ========================================= */
        .grid-status-row {
            display: grid;
            grid-template-columns: 7fr 5fr;
            gap: 18px;
            align-items: stretch;
        }

        /* Dominant Occupancy Component - TIGHT PROPORTIONS */
        .occupancy-card {
            display: flex;
            flex-direction: column;
            justify-content: space-between;
        }
        .occ-top-wrap {
            margin-bottom: 8px;
        }
        .occ-title-label {
            font-size: 11px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.6px;
            color: var(--text-muted);
            margin-bottom: 4px;
        }
        .occ-main-figure {
            display: flex;
            align-items: baseline;
            gap: 8px;
        }
        .occ-percentage {
            font-size: 38px;
            font-weight: 800;
            color: var(--text-heading);
            line-height: 1;
            font-family: 'Inter', -apple-system, sans-serif;
            letter-spacing: -1px;
        }
        .occ-ratio {
            font-size: 13px;
            font-weight: 500;
            color: var(--text-muted);
        }

        /* Visual Occupancy Bar */
        .occ-track {
            height: 8px;
            background: var(--surface-subtle);
            border: 1px solid var(--border-subtle);
            border-radius: 4px;
            overflow: hidden;
            margin: 8px 0 8px 0;
            position: relative;
        }
        .occ-fill {
            height: 100%;
            background: var(--gold-primary);
            border-radius: 4px;
            transition: width 0.8s cubic-bezier(0.16, 1, 0.3, 1);
        }

        /* Operational Context Line */
        .occ-context-strip {
            font-size: 12px;
            color: var(--text-muted);
            display: flex;
            align-items: center;
            gap: 8px;
            margin-bottom: 10px;
            flex-wrap: wrap;
        }
        .occ-context-strip strong {
            color: var(--text-heading);
            font-weight: 600;
        }

        /* Grouped Room Status Breakdown */
        .room-status-strip {
            display: grid;
            grid-template-columns: repeat(6, 1fr);
            gap: 8px;
            background: var(--surface-subtle);
            border: 1px solid var(--border-subtle);
            border-radius: var(--radius-md);
            padding: 10px 12px;
        }
        .rs-col {
            display: flex;
            flex-direction: column;
            align-items: flex-start;
        }
        .rs-tag {
            display: inline-flex;
            align-items: center;
            gap: 5px;
            font-size: 10px;
            font-weight: 600;
            color: var(--text-muted);
            margin-bottom: 2px;
        }
        .rs-dot {
            width: 6px;
            height: 6px;
            border-radius: 50%;
            display: inline-block;
        }
        .rs-dot.available { background: var(--color-emerald); }
        .rs-dot.occupied { background: var(--color-blue); }
        .rs-dot.reserved { background: var(--color-purple); }
        .rs-dot.cleaning { background: var(--color-amber); }
        .rs-dot.used, .rs-dot.dirty { background: var(--color-rose); }
        .rs-dot.maintenance { background: var(--text-dim); }

        .rs-num {
            font-size: 16px;
            font-weight: 700;
            color: var(--text-heading);
            line-height: 1.1;
        }

        /* Today's Operations Hub (Unified Seamless Quadrant) */
        .operations-card {
            display: flex;
            flex-direction: column;
            justify-content: space-between;
        }
        .ops-unified-grid {
            display: grid;
            grid-template-columns: 1fr 1fr;
            background: var(--surface-subtle);
            border: 1px solid var(--border-divider);
            border-radius: var(--radius-md);
            overflow: hidden;
            height: 100%;
        }
        .ops-quadrant {
            padding: 12px 14px;
            display: flex;
            flex-direction: column;
            justify-content: space-between;
            min-height: 85px;
            transition: background 0.15s ease;
        }
        .ops-quadrant:hover {
            background: var(--surface-hover);
        }
        .ops-quadrant:nth-child(1) {
            border-right: 1px solid var(--border-divider);
            border-bottom: 1px solid var(--border-divider);
        }
        .ops-quadrant:nth-child(2) {
            border-bottom: 1px solid var(--border-divider);
        }
        .ops-quadrant:nth-child(3) {
            border-right: 1px solid var(--border-divider);
        }
        
        .ops-quad-title {
            font-size: 10px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            color: var(--text-muted);
            display: flex;
            align-items: center;
            justify-content: space-between;
        }
        .ops-quad-val {
            font-size: 20px;
            font-weight: 700;
            color: var(--text-heading);
            margin: 4px 0 2px 0;
            line-height: 1.1;
        }
        .ops-quad-detail {
            font-size: 11px;
            color: var(--text-muted);
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }

        /* =========================================
           ROW 2: ATTENTION REQUIRED & GUEST REQUESTS
           ========================================= */
        .grid-triage-row {
            display: grid;
            grid-template-columns: 7fr 5fr;
            gap: 18px;
            align-items: stretch;
        }

        /* Attention Required List */
        .attention-container {
            display: flex;
            flex-direction: column;
            gap: 8px;
        }
        .att-item {
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding: 11px 14px;
            border-radius: var(--radius-sm);
            border: 1px solid var(--border-subtle);
            background: var(--surface-subtle);
            transition: all 0.15s ease;
            text-decoration: none;
            color: inherit;
        }
        .att-item:hover {
            background: var(--surface-hover);
            border-color: #cbd5e1;
            transform: translateX(2px);
        }
        [data-theme=dark] .att-item:hover {
            border-color: #475569;
        }
        .att-item.priority-urgent {
            border-color: rgba(225, 29, 72, 0.25);
            background: rgba(225, 29, 72, 0.03);
        }
        .att-item.priority-warning {
            border-color: var(--border-subtle);
            background: var(--surface-subtle);
        }
        .att-item.priority-neutral {
            border-color: var(--border-subtle);
            background: var(--surface-subtle);
        }

        .att-left {
            display: flex;
            align-items: center;
            gap: 12px;
            min-width: 0;
        }

        .att-text-block {
            min-width: 0;
        }
        .att-main-text {
            font-size: 13px;
            font-weight: 600;
            color: var(--text-heading);
            margin-bottom: 2px;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }
        .att-sub-text {
            font-size: 11px;
            color: var(--text-muted);
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
            display: flex;
            align-items: center;
            gap: 6px;
        }
        .att-cta {
            font-size: 12px;
            font-weight: 600;
            color: var(--gold-primary);
            white-space: nowrap;
            margin-left: 10px;
            display: inline-flex;
            align-items: center;
            gap: 4px;
        }
        .att-item:hover .att-cta {
            color: var(--gold-hover);
        }

        /* Empty State */
        .att-empty-state {
            padding: 24px;
            text-align: center;
            background: var(--surface-subtle);
            border: 1px dashed var(--border-subtle);
            border-radius: var(--radius-md);
            color: var(--text-muted);
            font-size: 13px;
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            gap: 6px;
        }

        /* Active Guest Requests Live Preview */
        .requests-container {
            display: flex;
            flex-direction: column;
            gap: 8px;
        }
        .req-ticket {
            padding: 10px 12px;
            border: 1px solid var(--border-subtle);
            border-radius: var(--radius-sm);
            background: var(--surface-subtle);
            display: flex;
            align-items: center;
            justify-content: space-between;
            transition: all 0.15s ease;
            text-decoration: none;
            color: inherit;
        }
        .req-ticket:hover {
            background: var(--surface-hover);
            border-color: #cbd5e1;
        }
        .req-ticket.is-urgent {
            border-color: var(--color-rose-border);
            background: var(--color-rose-bg);
        }
        .req-col-room {
            font-size: 11px;
            font-weight: 700;
            color: var(--text-heading);
            background: var(--surface-card);
            border: 1px solid var(--border-subtle);
            padding: 3px 7px;
            border-radius: 4px;
            white-space: nowrap;
            margin-right: 10px;
        }
        .req-col-details {
            flex-grow: 1;
            min-width: 0;
            margin-right: 8px;
        }
        .req-name-row {
            display: flex;
            align-items: center;
            gap: 6px;
            font-size: 13px;
            font-weight: 600;
            color: var(--text-heading);
            margin-bottom: 2px;
        }
        .req-meta-row {
            font-size: 11px;
            color: var(--text-muted);
            display: flex;
            align-items: center;
            gap: 6px;
        }
        .req-priority-pill {
            font-size: 10px;
            font-weight: 700;
            padding: 2px 7px;
            border-radius: 3px;
            text-transform: uppercase;
            letter-spacing: 0.4px;
            white-space: nowrap;
        }
        .req-priority-pill.urgent {
            background: var(--color-rose);
            color: #ffffff;
        }
        .req-priority-pill.normal {
            background: var(--border-subtle);
            color: var(--text-muted);
        }

        /* =========================================
           ROW 3: OPERATIONAL RESERVATIONS TABLE
           ========================================= */
        .table-container-clean {
            width: 100%;
            overflow-x: auto;
            -webkit-overflow-scrolling: touch;
        }
        .ops-table {
            width: 100%;
            border-collapse: separate;
            border-spacing: 0;
            font-size: 13px;
            text-align: left;
        }
        .ops-table th {
            font-size: 11px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.6px;
            color: var(--text-muted);
            background: var(--surface-subtle);
            padding: 10px 14px;
            border-bottom: 1px solid var(--border-subtle);
            border-top: 1px solid var(--border-subtle);
            white-space: nowrap;
        }
        .ops-table th:first-child {
            border-top-left-radius: var(--radius-sm);
            border-bottom-left-radius: var(--radius-sm);
            border-left: 1px solid var(--border-subtle);
        }
        .ops-table th:last-child {
            border-top-right-radius: var(--radius-sm);
            border-bottom-right-radius: var(--radius-sm);
            border-right: 1px solid var(--border-subtle);
        }
        .ops-table td {
            padding: 12px 14px;
            border-bottom: 1px solid var(--border-divider);
            vertical-align: middle;
            color: var(--text-body);
        }
        .ops-table tr:hover td {
            background: var(--surface-subtle);
        }
        .ops-table tr:last-child td {
            border-bottom: none;
        }

        .guest-primary {
            font-weight: 600;
            color: var(--text-heading);
            margin-bottom: 2px;
        }
        .guest-secondary {
            font-size: 11px;
            color: var(--text-muted);
            font-family: monospace;
        }
        .room-badge-table {
            font-weight: 600;
            color: var(--text-heading);
        }
        .room-type-table {
            font-size: 11px;
            color: var(--text-muted);
        }
        .stay-primary {
            font-weight: 500;
            color: var(--text-heading);
            white-space: nowrap;
        }
        .stay-sub {
            font-size: 11px;
            color: var(--text-muted);
        }

        /* Fully Isolated Status Pills */
        .tb-status-pill {
            display: inline-flex !important;
            position: static !important;
            align-items: center;
            gap: 6px;
            font-size: 11px;
            font-weight: 600;
            padding: 3px 9px;
            border-radius: 4px;
            white-space: nowrap;
        }
        .tb-status-pill::before {
            content: '';
            width: 6px;
            height: 6px;
            border-radius: 50%;
            display: inline-block;
        }
        .tb-status-pill.confirmed {
            background: var(--color-emerald-bg);
            color: var(--color-emerald);
            border: 1px solid var(--color-emerald-border);
        }
        .tb-status-pill.confirmed::before { background: var(--color-emerald); }

        .tb-status-pill.checked_in {
            background: var(--color-blue-bg);
            color: var(--color-blue);
            border: 1px solid var(--color-blue-border);
        }
        .tb-status-pill.checked_in::before { background: var(--color-blue); }

        .tb-status-pill.pending {
            background: var(--color-amber-bg);
            color: var(--color-amber);
            border: 1px solid var(--color-amber-border);
        }
        .tb-status-pill.pending::before { background: var(--color-amber); }

        .tb-status-pill.completed {
            background: var(--surface-subtle);
            color: var(--text-muted);
            border: 1px solid var(--border-subtle);
        }
        .tb-status-pill.completed::before { background: var(--text-muted); }

        .tb-status-pill.cancelled {
            background: var(--color-rose-bg);
            color: var(--color-rose);
            border: 1px solid var(--color-rose-border);
        }
        .tb-status-pill.cancelled::before { background: var(--color-rose); }

        /* Payment Indicator */
        .pay-amount-text {
            font-weight: 600;
            color: var(--text-heading);
        }
        .pay-badge-sub {
            font-size: 11px;
            font-weight: 500;
        }
        .pay-badge-sub.paid { color: var(--color-emerald); }
        .pay-badge-sub.unpaid { color: var(--color-amber); }

        /* Row Action Button */
        .btn-table-opt {
            padding: 5px 12px;
            font-size: 12px;
            font-weight: 600;
            border-radius: var(--radius-sm);
            text-decoration: none;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            transition: all 0.15s ease;
            white-space: nowrap;
        }
        .btn-table-opt.gold {
            background: var(--gold-primary);
            color: #ffffff;
            border: 1px solid var(--gold-primary);
        }
        .btn-table-opt.gold:hover {
            background: var(--gold-hover);
        }
        .btn-table-opt.emerald {
            background: var(--color-emerald);
            color: #ffffff;
            border: 1px solid var(--color-emerald);
        }
        .btn-table-opt.emerald:hover {
            opacity: 0.9;
        }
        .btn-table-opt.amber {
            background: var(--color-amber);
            color: #ffffff;
            border: 1px solid var(--color-amber);
        }
        .btn-table-opt.amber:hover {
            opacity: 0.9;
        }
        /* Subtle View Action */
        .btn-table-opt.subtle {
            display: inline-flex;
            align-items: center;
            gap: 5px;
            background: var(--surface-subtle);
            border: 1px solid var(--border-subtle);
            color: var(--text-heading);
            padding: 4px 10px;
            border-radius: 6px;
            font-weight: 500;
            font-size: 12px;
            text-decoration: none;
            transition: all 0.15s ease;
        }
        .btn-table-opt.subtle:hover {
            background: var(--surface-hover);
            border-color: var(--gold-primary);
            color: var(--gold-primary);
            transform: translateX(2px);
        }
        .btn-table-opt.subtle svg {
            transition: transform 0.15s ease;
        }
        .btn-table-opt.subtle:hover svg {
            transform: translateX(2px);
        }

        /* =========================================
           ROW 4: PERFORMANCE & REVENUE METRICS
           ========================================= */
        .grid-perf-row {
            display: grid;
            grid-template-columns: 7fr 5fr;
            gap: 18px;
            align-items: stretch;
        }
        .perf-chart-wrap {
            position: relative;
            height: 155px;
            margin-top: 10px;
        }
        .perf-stat-group {
            display: flex;
            align-items: baseline;
            gap: 6px;
        }
        .perf-stat-label {
            font-size: 12px;
            color: var(--text-muted);
        }
        .perf-stat-val {
            font-size: 17px;
            font-weight: 700;
            color: var(--text-heading);
        }

        /* Booking & Guest Health Panel (Complementary, non-duplicate metrics) */
        .health-list {
            display: flex;
            flex-direction: column;
            gap: 11px;
            margin-top: 6px;
        }
        .hl-row {
            display: flex;
            justify-content: space-between;
            align-items: center;
            padding-bottom: 9px;
            border-bottom: 1px solid var(--border-divider);
            font-size: 13px;
        }
        .hl-row:last-child {
            border-bottom: none;
            padding-bottom: 0;
        }
        .hl-title {
            color: var(--text-muted);
        }
        .hl-data {
            font-weight: 600;
            color: var(--text-heading);
        }

        /* =========================================
           RESPONSIVE BREAKPOINTS
           ========================================= */
        @media (max-width: 1180px) {
            .grid-status-row,
            .grid-triage-row,
            .grid-perf-row {
                grid-template-columns: 1fr;
            }
            .room-status-strip {
                grid-template-columns: repeat(3, 1fr);
                gap: 12px;
            }
        }
        @media (max-width: 680px) {
            .dash-header {
                flex-direction: column;
                align-items: flex-start;
            }
            .dh-actions {
                width: 100%;
            }
            .dh-actions .btn-gold-action,
            .dh-actions .btn-secondary-action {
                flex: 1;
                justify-content: center;
            }
            .room-status-strip {
                grid-template-columns: repeat(2, 1fr);
            }
            .ops-unified-grid {
                grid-template-columns: 1fr;
            }
            .dash-card {
                padding: 16px;
            }
        }
    </style>
</head>
<body class="admin-chart-page">
<div class="admin-layout">

    <!-- SIDEBAR -->
    <?php include 'sidebar.php'; ?>
    <link rel="stylesheet" href="../assets/css/admin-charts.css?v=1">

    <!-- CONTENT -->
    <div class="admin-content" id="admin-main">
        <div class="dash-container dashboard-main">
            
            <!-- DASHBOARD HEADER -->
            <header class="dash-header">
                <div>
                    <div class="dh-eyebrow" style="color: #C8A951 !important;">HOTEL OVERVIEW</div>
                    <h1 class="dh-main-title"><?= $timeGreeting ?>, <?= $adminName ?></h1>
                    <div class="dh-meta">
                        <span><strong><?= date('l, F j, Y') ?></strong></span>
                        <span class="bullet">•</span>
                        <span>Here's what's happening at RESERVA today</span>
                    </div>
                </div>
                <div class="dh-actions">
                    <a href="walkin.php" class="btn-gold-action">
                        <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M16 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="8.5" cy="7" r="4"/><line x1="20" y1="8" x2="20" y2="14"/><line x1="23" y1="11" x2="17" y2="11"/></svg>
                        <span>Walk-in check-in</span>
                    </a>
                    <a href="room_board.php" class="btn-secondary-action">
                        <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="18" rx="2" ry="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg>
                        <span>View Room Availability</span>
                    </a>
                    <button class="btn-icon-action" onclick="window.location.reload()" title="Refresh Overview">
                        <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="23 4 23 10 17 10"/><path d="M20.49 15a9 9 0 1 1-2.12-9.36L23 10"/></svg>
                    </button>
                    <div class="admin-desktop-notif-host" id="adminDesktopNotifHost">
                        <?php include '../includes/notifications_dropdown.php'; ?>
                    </div>
                </div>
            </header>

            <nav class="admin-mobile-overview" aria-label="Today at a glance">
                <a href="reservations.php?quick_filter=arriving_today"><strong><span data-admin-count="<?= (float) ($checkinsToday) ?>" data-admin-format="number" data-admin-decimals="<?= strlen(explode('.', (string) ($checkinsToday))[1] ?? '') ?>"><?= $checkinsToday ?></span></strong><span>Arrivals</span></a>
                <a href="reservations.php?quick_filter=departures_today"><strong><span data-admin-count="<?= (float) ($checkoutsToday) ?>" data-admin-format="number" data-admin-decimals="<?= strlen(explode('.', (string) ($checkoutsToday))[1] ?? '') ?>"><?= $checkoutsToday ?></span></strong><span>Departures</span></a>
                <a href="room_board.php"><strong><span data-admin-count="<?= (float) ($availRooms) ?>" data-admin-format="number" data-admin-decimals="<?= strlen(explode('.', (string) ($availRooms))[1] ?? '') ?>"><?= $availRooms ?></span></strong><span>Available rooms</span></a>
                <a href="#attention-required"><strong><span data-admin-count="<?= (float) ($actionItemsCount) ?>" data-admin-format="number" data-admin-decimals="<?= strlen(explode('.', (string) ($actionItemsCount))[1] ?? '') ?>"><?= $actionItemsCount ?></span></strong><span>Needs attention</span></a>
            </nav>
            <!-- ROW 1: DOMINANT OCCUPANCY & TODAY'S OPERATIONS HUB -->
            <section class="grid-status-row">
                
                <!-- Dominant Occupancy & Grouped Room Status -->
                <div data-admin-enter class="dash-card occupancy-card">
                    <div class="occ-top-wrap">
                        <div class="card-header-bar" style="margin-bottom:8px;">
                            <div>
                                <div class="occ-title-label">Hotel Status & Occupancy</div>
                                <div class="occ-main-figure">
                                    <span class="occ-percentage"><span data-admin-count="<?= (float) ($occupancyRate) ?>" data-admin-format="percent" data-admin-decimals="<?= strlen(explode('.', (string) ($occupancyRate))[1] ?? '') ?>" data-admin-suffix="%"><?= $occupancyRate ?>%</span></span>
                                    <span class="occ-ratio"><?= $occupiedRooms ?> of <?= $totalRooms ?> rooms occupied</span>
                                </div>
                            </div>
                            <a href="room_board.php" class="card-link">View Room Board →</a>
                        </div>

                        <!-- Progress Bar -->
                        <div class="occ-track" role="progressbar" aria-valuenow="<?= $occupancyRate ?>" aria-valuemin="0" aria-valuemax="100">
                            <div class="occ-fill" data-admin-progress="<?= (float) $occupancyRate ?>" style="width: <?= $occupancyRate ?>%;"></div>
                        </div>

                        <!-- Intentional Operational Context Strip -->
                        <div class="occ-context-strip">
                            <span>Available to sell: <strong><span data-admin-count="<?= (float) ($availRooms) ?>" data-admin-format="number" data-admin-decimals="<?= strlen(explode('.', (string) ($availRooms))[1] ?? '') ?>"><?= $availRooms ?></span> rooms (<?= $availPercentage ?>%)</strong></span>
                            <span class="bullet">•</span>
                            <span>Turnover needed: <strong><?= $dirtyRoomsCount ?> <?= $dirtyRoomsCount===1?'room':'rooms' ?></strong></span>
                            <span class="bullet">•</span>
                            <span>Occupancy pacing: <strong><?= $trendRev >= 0 ? '+' : '' ?><?= $trendRev ?>%</strong></span>
                        </div>
                    </div>

                    <!-- Compact Room Status Strip -->
                    <div class="room-status-strip">
                        <div class="rs-col">
                            <span class="rs-tag"><span class="rs-dot available"></span> Available</span>
                            <span class="rs-num"><span data-admin-count="<?= (float) ($availRooms) ?>" data-admin-format="number" data-admin-decimals="<?= strlen(explode('.', (string) ($availRooms))[1] ?? '') ?>"><?= $availRooms ?></span></span>
                        </div>
                        <div class="rs-col">
                            <span class="rs-tag"><span class="rs-dot occupied"></span> Occupied</span>
                            <span class="rs-num"><span data-admin-count="<?= (float) ($occupiedRooms) ?>" data-admin-format="number" data-admin-decimals="<?= strlen(explode('.', (string) ($occupiedRooms))[1] ?? '') ?>"><?= $occupiedRooms ?></span></span>
                        </div>
                        <div class="rs-col">
                            <span class="rs-tag"><span class="rs-dot reserved"></span> Reserved</span>
                            <span class="rs-num"><span data-admin-count="<?= (float) ($reservedRooms) ?>" data-admin-format="number" data-admin-decimals="<?= strlen(explode('.', (string) ($reservedRooms))[1] ?? '') ?>"><?= $reservedRooms ?></span></span>
                        </div>
                        <div class="rs-col">
                            <span class="rs-tag"><span class="rs-dot cleaning"></span> Cleaning</span>
                            <span class="rs-num"><span data-admin-count="<?= (float) ($cleaningRoomsCount) ?>" data-admin-format="number" data-admin-decimals="<?= strlen(explode('.', (string) ($cleaningRoomsCount))[1] ?? '') ?>"><?= $cleaningRoomsCount ?></span></span>
                        </div>
                        <div class="rs-col">
                            <span class="rs-tag"><span class="rs-dot used"></span> Used / Turnover</span>
                            <span class="rs-num" style="<?= $dirtyRoomsCount > 0 ? 'color:var(--color-rose);' : '' ?>"><span data-admin-count="<?= (float) ($dirtyRoomsCount) ?>" data-admin-format="number" data-admin-decimals="<?= strlen(explode('.', (string) ($dirtyRoomsCount))[1] ?? '') ?>"><?= $dirtyRoomsCount ?></span></span>
                        </div>
                        <div class="rs-col">
                            <span class="rs-tag"><span class="rs-dot maintenance"></span> Maint.</span>
                            <span class="rs-num"><span data-admin-count="<?= (float) ($maintenanceRoomsCount) ?>" data-admin-format="number" data-admin-decimals="<?= strlen(explode('.', (string) ($maintenanceRoomsCount))[1] ?? '') ?>"><?= $maintenanceRoomsCount ?></span></span>
                        </div>
                    </div>
                </div>

                <!-- Today's Operations Hub (Clean Single-Card Grid) -->
                <div data-admin-enter class="dash-card operations-card">
                    <div class="card-header-bar">
                        <div>
                            <h2 class="card-heading">Today's Operations</h2>
                            <div class="card-subtitle">Front-desk workflow for <?= date('M j, Y') ?></div>
                        </div>
                        <a href="reservations.php" class="card-link">Front Desk →</a>
                    </div>

                    <div class="ops-unified-grid">
                        <!-- Quadrant 1: Arrivals -->
                        <div class="ops-quadrant">
                            <div class="ops-quad-title">
                                <span>Arrivals Today</span>
                                <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M15 3h4a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-4"/><polyline points="10 17 15 12 10 7"/><line x1="15" y1="12" x2="3" y2="12"/></svg>
                            </div>
                            <div class="ops-quad-val"><span data-admin-count="<?= (float) ($checkinsToday) ?>" data-admin-format="number" data-admin-decimals="<?= strlen(explode('.', (string) ($checkinsToday))[1] ?? '') ?>"><?= $checkinsToday ?></span> <span style="font-size:12px; font-weight:500; color:var(--text-muted);">guests</span></div>
                            <div class="ops-quad-detail">
                                <?php if ($nextArrival): ?>
                                    Next: <?= htmlspecialchars($nextArrival['guest']) ?> (RM <?= $nextArrival['room_number'] ?>)
                                <?php else: ?>
                                    No arrivals scheduled today
                                <?php endif; ?>
                            </div>
                        </div>

                        <!-- Quadrant 2: Departures -->
                        <div class="ops-quadrant">
                            <div class="ops-quad-title">
                                <span>Departures Today</span>
                                <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><polyline points="16 17 21 12 16 7"/><line x1="21" y1="12" x2="9" y2="12"/></svg>
                            </div>
                            <div class="ops-quad-val"><span data-admin-count="<?= (float) ($checkoutsToday) ?>" data-admin-format="number" data-admin-decimals="<?= strlen(explode('.', (string) ($checkoutsToday))[1] ?? '') ?>"><?= $checkoutsToday ?></span> <span style="font-size:12px; font-weight:500; color:var(--text-muted);">guests</span></div>
                            <div class="ops-quad-detail">
                                <?php if ($nextDeparture): ?>
                                    Next: <?= date('M j', strtotime($nextDeparture['check_out'])) ?> • RM <?= $nextDeparture['room_number'] ?> (<?= htmlspecialchars($nextDeparture['guest']) ?>)
                                <?php else: ?>
                                    All departures cleared
                                <?php endif; ?>
                            </div>
                        </div>

                        <!-- Quadrant 3: In-House Stays -->
                        <div class="ops-quadrant">
                            <div class="ops-quad-title">
                                <span>In-House Guests</span>
                                <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M3 9l9-7 9 7v11a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/><polyline points="9 22 9 12 15 12 15 22"/></svg>
                            </div>
                            <div class="ops-quad-val"><span data-admin-count="<?= (float) ($occupiedRooms) ?>" data-admin-format="number" data-admin-decimals="<?= strlen(explode('.', (string) ($occupiedRooms))[1] ?? '') ?>"><?= $occupiedRooms ?></span> <span style="font-size:12px; font-weight:500; color:var(--text-muted);">rooms</span></div>
                            <div class="ops-quad-detail"><?= $occupiedRooms ?> registered active stays</div>
                        </div>

                        <!-- Quadrant 4: Today's Revenue -->
                        <div class="ops-quadrant">
                            <div class="ops-quad-title">
                                <span>Today's Revenue</span>
                                <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M7 21V4h6a5 5 0 0 1 0 10H7"/><line x1="4" y1="7" x2="17" y2="7"/><line x1="4" y1="11" x2="17" y2="11"/></svg>
                            </div>
                            <div class="ops-quad-val"><span data-admin-count="<?= (float) ($revToday) ?>" data-admin-format="currency" data-admin-decimals="0" data-admin-prefix="₱" data-admin-grouping="true">₱<?= number_format($revToday, 0) ?></span></div>
                            <div class="ops-quad-detail">
                                MTD: ₱<?= number_format($revMonth, 0) ?> • <?= $trendRev >= 0 ? '+' : '' ?><?= $trendRev ?>%
                            </div>
                        </div>
                    </div>
                </div>

            </section>

            <!-- ROW 2: ATTENTION REQUIRED (7 Cols) & ACTIVE GUEST REQUESTS (5 Cols) -->
            <section class="grid-triage-row" id="attention-required">

                <!-- Attention Required Panel -->
                <div data-admin-enter class="dash-card">
                    <div class="card-header-bar">
                        <div>
                            <h2 class="card-heading">
                                Attention Required
                                <?php if ($actionItemsCount > 0): ?>
                                    <span style="font-size:11px; font-weight:700; background:var(--color-rose-bg); color:var(--color-rose); border:1px solid var(--color-rose-border); padding:2px 8px; border-radius:12px;">
                                        <?= $actionItemsCount ?> categor<?= $actionItemsCount === 1 ? 'y' : 'ies' ?>
                                    </span>
                                <?php else: ?>
                                    <span style="font-size:11px; font-weight:700; background:var(--color-emerald-bg); color:var(--color-emerald); border:1px solid var(--color-emerald-border); padding:2px 8px; border-radius:12px;">
                                        All Caught Up
                                    </span>
                                <?php endif; ?>
                            </h2>
                            <div class="card-subtitle">Prioritized operational items needing staff resolution</div>
                        </div>
                    </div>

                    <div class="attention-container">
                        <?php if($overdueCheckoutCount): ?><a href="reservations.php?quick_filter=checked_in" class="att-item"><div><strong><?= $overdueCheckoutCount ?> overdue checkout<?= $overdueCheckoutCount===1?'':'s' ?></strong><div>Guest remains in house. Review the stay before releasing the room.</div></div><span>Review stays →</span></a><?php endif; ?>
                        <!-- Priority 1: Urgent Guest Requests -->
                        <?php foreach ($urgentRequests as $ur): ?>
                        <a href="requests.php" class="att-item priority-urgent">
                            <div class="att-left">
                                <div class="att-text-block">
                                    <div class="att-main-text">Room <?= htmlspecialchars($ur['room_number']) ?>: <?= htmlspecialchars($ur['title'] ?: $ur['request_type']) ?></div>
                                    <div class="att-sub-text">
                                        <span>Guest: <?= htmlspecialchars($ur['guest_name']) ?></span>
                                        <span class="bullet">•</span>
                                        <strong style="color:var(--color-rose);">Waiting <?= formatTimeAgo($ur['created_at']) ?></strong>
                                    </div>
                                </div>
                            </div>
                            <span class="att-cta" style="color:var(--color-rose);">Resolve →</span>
                        </a>
                        <?php endforeach; ?>

                        <!-- Priority 2: Used Rooms / Turnover -->
                        <?php if ($dirtyRoomsCount > 0): ?>
                        <a href="housekeeping.php" class="att-item priority-warning">
                            <div class="att-left">
                                <div class="att-text-block">
                                    <div class="att-main-text"><?= $dirtyRoomsCount ?> Used Rooms Need Turnover / Cleaning</div>
                                    <div class="att-sub-text">
                                        <span>Turnover required: <?= implode(', ', array_map(function($rm) { return 'Room ' . htmlspecialchars($rm['room_number']); }, $dirtyRoomsList)) ?></span>
                                    </div>
                                </div>
                            </div>
                            <span class="att-cta">Assign Staff →</span>
                        </a>
                        <?php endif; ?>

                        <!-- Priority 3: Pending Reservations -->
                        <?php if ($pendingResCount > 0): ?>
                        <a href="reservations.php" class="att-item priority-warning">
                            <div class="att-left">
                                <div class="att-text-block">
                                    <div class="att-main-text"><?= $pendingResCount ?> Pending Reservation<?= $pendingResCount > 1 ? 's' : '' ?></div>
                                    <div class="att-sub-text">Awaiting staff confirmation and room allocation</div>
                                </div>
                            </div>
                            <span class="att-cta">Confirm →</span>
                        </a>
                        <?php endif; ?>

                        <!-- Priority 4: Pending Refunds -->
                        <?php if ($pendingRefundsCount > 0): ?>
                        <a href="refunds.php" class="att-item priority-warning">
                            <div class="att-left">
                                <div class="att-text-block">
                                    <div class="att-main-text"><?= $pendingRefundsCount ?> Pending Refund Request<?= $pendingRefundsCount > 1 ? 's' : '' ?></div>
                                    <div class="att-sub-text">Awaiting verification and authorization</div>
                                </div>
                            </div>
                            <span class="att-cta">Process →</span>
                        </a>
                        <?php endif; ?>

                        <!-- Priority 5: Maintenance Rooms -->
                        <?php if ($maintenanceRoomsCount > 0): ?>
                        <a href="rooms.php" class="att-item priority-neutral">
                            <div class="att-left">
                                <div class="att-text-block">
                                    <div class="att-main-text"><?= $maintenanceRoomsCount ?> Room<?= $maintenanceRoomsCount > 1 ? 's' : '' ?> Out of Service</div>
                                    <div class="att-sub-text">Currently offline for service or repairs</div>
                                </div>
                            </div>
                            <span class="att-cta">Inspect →</span>
                        </a>
                        <?php endif; ?>

                        <!-- All Clear Empty State -->
                        <?php if ($actionItemsCount === 0): ?>
                        <div class="att-empty-state">
                            <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="var(--color-emerald)" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/></svg>
                            <span style="font-weight:600; color:var(--text-heading);">All operations are running smoothly</span>
                            <span style="font-size:12px;">No rooms needing turnover, urgent tickets, or pending bookings require attention.</span>
                        </div>
                        <?php endif; ?>
                    </div>
                </div>

                <!-- Active Guest Requests Live Preview -->
                <div data-admin-enter class="dash-card">
                    <div class="card-header-bar">
                        <div>
                            <h2 class="card-heading">
                                Active Guest Requests
                                <?php if ($urgentRequestsCount > 0): ?>
                                    <span style="font-size:11px; font-weight:700; background:var(--color-rose-bg); color:var(--color-rose); padding:2px 7px; border-radius:10px;">
                                        <?= $urgentRequestsCount ?> Urgent
                                    </span>
                                <?php endif; ?>
                            </h2>
                            <div class="card-subtitle">
                                <?= count($activeRequests) > 0 ? count($activeRequests) . ' active requests in queue' : 'All service requests resolved' ?>
                            </div>
                        </div>
                        <a href="requests.php" class="card-link">Service Center →</a>
                    </div>

                    <div class="requests-container">
                        <?php if (empty($activeRequests)): ?>
                            <div class="att-empty-state" style="padding:22px 16px;">
                                <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="var(--color-emerald)" stroke-width="2"><circle cx="12" cy="12" r="10"/><path d="m9 12 2 2 4-4"/></svg>
                                <span style="font-weight:600; color:var(--text-heading); margin-top:4px;">No Pending Guest Requests</span>
                                <span style="font-size:12px; color:var(--text-muted); text-align:center;">All guest service and housekeeping requests have been resolved.</span>
                                <a href="requests.php" style="font-size:11px; font-weight:600; color:var(--gold-primary); margin-top:6px; text-decoration:none;">
                                    View Service Center History (<?= $totalCompletedRequests ?> completed) →
                                </a>
                            </div>
                        <?php else: ?>
                            <?php foreach ($activeRequests as $rq): 
                                $isUrgent = in_array($rq['priority'], ['urgent', 'emergency']);
                            ?>
                            <a href="requests.php" class="req-ticket <?= $isUrgent ? 'is-urgent' : '' ?>">
                                <div class="req-col-room">RM <?= htmlspecialchars($rq['room_number']) ?></div>
                                <div class="req-col-details">
                                    <div class="req-name-row">
                                        <span><?= htmlspecialchars($rq['title'] ?: $rq['request_type']) ?></span>
                                    </div>
                                    <div class="req-meta-row">
                                        <span><?= htmlspecialchars($rq['guest_name']) ?></span>
                                        <span>•</span>
                                        <span>Waiting <?= formatTimeAgo($rq['created_at']) ?></span>
                                    </div>
                                </div>
                                <span class="req-priority-pill <?= $isUrgent ? 'urgent' : 'normal' ?>">
                                    <?= ucfirst($rq['priority']) ?>
                                </span>
                            </a>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </div>
                </div>

            </section>

            <?php [$shortFrom,$shortTo]=adminPeriodRange('30days');stayInsightsPanel($pdo,$shortFrom,$shortTo); ?>
            <!-- ROW 3: TODAY'S OPERATIONAL RESERVATIONS -->
            <section data-admin-enter class="dash-card">
                <div class="card-header-bar">
                    <div>
                        <h2 class="card-heading">Operational Reservations</h2>
                        <div class="card-subtitle">Active in-house guests and scheduled stays requiring front-desk action</div>
                    </div>
                    <a href="reservations.php" class="card-link">View All Reservations →</a>
                </div>

                <div class="table-container-clean">
                    <table class="ops-table">
                        <thead>
                            <tr>
                                <th>Guest</th>
                                <th>Room</th>
                                <th>Stay Dates</th>
                                <th>Status</th>
                                <th>Payment</th>
                                <th style="text-align:right;">Action</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($operationalReservations)): ?>
                                <tr>
                                    <td colspan="6" style="text-align:center; padding:28px; color:var(--text-muted);">
                                        No active in-house guests or actionable arrivals scheduled today.
                                    </td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($operationalReservations as $res): 
                                    $bClass = ['pending'=>'pending','confirmed'=>'confirmed','checked_in'=>'checked_in','cancelled'=>'cancelled','completed'=>'completed'][$res['status']] ?? 'confirmed';
                                    $isPaid = $res['amount_paid'] >= $res['total_amount'];
                                    $nights = max(1, (strtotime($res['check_out']) - strtotime($res['check_in'])) / 86400);
                                ?>
                                <tr>
                                    <td>
                                        <div class="guest-primary"><?= htmlspecialchars($res['guest']) ?></div>
                                        <div class="guest-secondary">#RES-<?= str_pad($res['id'], 6, '0', STR_PAD_LEFT) ?></div>
                                    </td>
                                    <td>
                                        <div class="room-badge-table">Room <?= htmlspecialchars($res['room_number']) ?></div>
                                        <div class="room-type-table"><?= htmlspecialchars($res['room_type']) ?></div>
                                    </td>
                                    <td>
                                        <div class="stay-primary"><?= htmlspecialchars(stayDate($res).' → '.stayDate($res,true)) ?></div>
                                        <div class="stay-sub"><?= htmlspecialchars(stayLabel($res)) ?></div>
                                    </td>
                                    <td>
                                        <span class="tb-status-pill <?= $bClass ?>">
                                            <?= ucfirst(str_replace('_', ' ', $res['status'])) ?>
                                        </span>
                                    </td>
                                    <td>
                                        <div class="pay-amount-text">₱<?= number_format($res['total_amount'], 2) ?></div>
                                        <div class="pay-badge-sub <?= $isPaid ? 'paid' : 'unpaid' ?>">
                                            <?= $isPaid ? 'Fully Paid' : 'Unpaid / Partial' ?>
                                        </div>
                                    </td>
                                    <td style="text-align:right;">
                                        <?php if ($res['status'] === 'confirmed' && $res['check_in'] === $today): ?>
                                            <a href="reservations.php" class="btn-table-opt gold">Check In</a>
                                        <?php elseif ($res['status'] === 'checked_in' && $res['check_out'] === $today): ?>
                                            <a href="reservations.php" class="btn-table-opt emerald">Check Out</a>
                                        <?php elseif ($res['status'] === 'pending'): ?>
                                            <a href="reservations.php" class="btn-table-opt amber">Confirm</a>
                                        <?php else: ?>
                                            <a href="reservations.php" class="btn-table-opt subtle"><span>View Details</span> <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="9 18 15 12 9 6"/></svg></a>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </section>

            <!-- ROW 4: REVENUE PERFORMANCE & BOOKING HEALTH (NON-DUPLICATE METRICS) -->
            <section class="grid-perf-row">
                
                <!-- Revenue Trend Chart (Continuous 6-Month Timeline) -->
                <div data-admin-enter class="dash-card">
                    <div class="card-header-bar" style="margin-bottom:6px;">
                        <div>
                            <h2 class="card-heading">Revenue Performance</h2>
                            <div class="card-subtitle">Collected revenue over the last 6 months</div>
                        </div>
                        <div class="perf-stat-group">
                            <span class="perf-stat-label">Month-to-Date:</span>
                            <span class="perf-stat-val"><span data-admin-count="<?= (float) ($revMonth) ?>" data-admin-format="currency" data-admin-decimals="2" data-admin-prefix="₱" data-admin-grouping="true">₱<?= number_format($revMonth, 2) ?></span></span>
                        </div>
                    </div>
                    
                    <!-- Compact 6-Month Performance Context -->
                    <div class="rc-revenue-context">
                        <span>6-Month Total: <strong style="color:var(--text-heading);"><span data-admin-count="<?= (float) ($sixMonthTotal) ?>" data-admin-format="currency" data-admin-decimals="0" data-admin-prefix="₱" data-admin-grouping="true">₱<?= number_format($sixMonthTotal, 0) ?></span></strong></span>
                        <span class="bullet">•</span>
                        <span>Active Mo. Avg: <strong style="color:var(--text-heading);"><span data-admin-count="<?= (float) ($sixMonthAvg) ?>" data-admin-format="currency" data-admin-decimals="0" data-admin-prefix="₱" data-admin-grouping="true">₱<?= number_format($sixMonthAvg, 0) ?></span></strong></span>
                        <span class="bullet">•</span>
                        <span>Peak: <strong style="color:var(--text-heading);"><?= $peakRevenueMonth ? '₱'.number_format($peakRevenueMonth['total'], 0).' ('.htmlspecialchars($peakRevenueMonth['label']).')' : 'No revenue recorded' ?></strong></span>
                    </div>

                    <div class="perf-chart-wrap">
                        <canvas id="revenuePerformanceChart"></canvas>
                    </div>
                </div>

                <!-- Booking Health & Operational Snapshot (Complementary Non-Duplicate Intelligence) -->
                <div data-admin-enter class="dash-card" style="display:flex; flex-direction:column; justify-content:space-between;">
                    <div>
                        <div class="card-header-bar">
                            <div>
                                <h2 class="card-heading">Booking & Guest Health</h2>
                                <div class="card-subtitle">Booking and guest operations overview</div>
                            </div>
                        </div>

                        <div class="health-list">
                            <div class="hl-row">
                                <span class="hl-title">Average Stay Length (ALOS)</span>
                                <span class="hl-data"><span data-admin-count="<?= (float) ($avgStayLength) ?>" data-admin-format="number" data-admin-decimals="<?= strlen(explode('.', (string) ($avgStayLength))[1] ?? '') ?>"><?= $avgStayLength ?></span> <?= (float)$avgStayLength===1.0?'night':'nights' ?></span>
                            </div>
                            <div class="hl-row">
                                <span class="hl-title">Average Daily Rate (ADR)</span>
                                <span class="hl-data"><span data-admin-count="<?= (float) ($avgDailyRate) ?>" data-admin-format="currency" data-admin-decimals="0" data-admin-prefix="₱" data-admin-grouping="true">₱<?= number_format($avgDailyRate, 0) ?></span> / night</span>
                            </div>
                            <div class="hl-row">
                                <span class="hl-title" title="Confirmed and actual stays; matched gross paid payments, capped per booking. Refunds are reported separately.">Booking payment coverage</span>
                                <span class="hl-data" style="color:var(--color-emerald);"><?= $collectionRate===null?'—':$collectionRate.'% covered' ?></span>
                            </div>
                            <?php if($adminHealth['overpaid']>0): ?><div class="hl-row"><span class="hl-title">Payments above booking totals</span><span class="hl-data">₱<?= number_format($adminHealth['overpaid'],2) ?></span></div><?php endif; ?>
                            <div class="hl-row">
                                <span class="hl-title">Next checkout · overdue first</span>
                                <span class="hl-data">
                                    <?php if ($nextDeparture): ?>
                                        <?= stayBounds($nextDeparture)[1]<stayNow()?'Overdue · ':'' ?><?= date('M j', strtotime($nextDeparture['check_out'])) ?> (RM <?= $nextDeparture['room_number'] ?>)
                                    <?php else: ?>
                                        None pending
                                    <?php endif; ?>
                                </span>
                            </div>
                            <div class="hl-row">
                                <span class="hl-title">Next 7-Day Arrivals</span>
                                <span class="hl-data"><span data-admin-count="<?= (float) ($nextSevenArrivals) ?>" data-admin-format="number" data-admin-decimals="<?= strlen(explode('.', (string) ($nextSevenArrivals))[1] ?? '') ?>"><?= $nextSevenArrivals ?></span> confirmed</span>
                            </div>
                            <div class="hl-row">
                                <span class="hl-title">Turnover Readiness</span>
                                <span class="hl-data" style="<?= $dirtyRoomsCount > 0 ? 'color:var(--color-amber);' : 'color:var(--color-emerald);' ?>">
                                    <?= $dirtyRoomsCount > 0 ? $dirtyRoomsCount . ' rooms need turnover' : '100% clean' ?>
                                </span>
                            </div>
                        </div>
                    </div>

                    <div style="padding-top:14px; border-top:1px solid var(--border-divider); margin-top:14px; display:flex; justify-content:space-between; align-items:center;">
                        <span style="font-size:12px; color:var(--text-muted);">Actual overnight stays · Gross matched payments; refunds separate</span>
                        <a href="reports.php" class="card-link">View Full Reports →</a>
                    </div>
                </div>

            </section>

        </div>
    </div>
</div>

<script>

// Continuous 6-Month Timeline Chart
const continuousLabels = <?= json_encode(array_column($continuousMonths, 'label')) ?>;
const continuousData   = <?= json_encode(array_column($continuousMonths, 'total')) ?>;

const totalSum = continuousData.reduce((acc, val) => parseFloat(acc) + parseFloat(val), 0);
const avgValue = continuousData.length > 0 ? totalSum / continuousData.length : 0;
window.dashboardRevenueChart = ReservaCharts.bars('revenuePerformanceChart', {
    title: 'Monthly collected revenue', labels: continuousLabels, values: continuousData,
    emptyMessage: 'No collected revenue in this period.',
    format: 'currency', unit: 'Collected revenue', average: avgValue,
    tooltipRows: i => [ReservaCharts.money(continuousData[i]) + ' collected', ReservaCharts.money(avgValue) + ' six-month average']
});
</script>
</body>
</html>
