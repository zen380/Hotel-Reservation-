<?php
require_once __DIR__.'/../includes/stays.php';
require_once '../config/db.php';
require_once '../includes/auth.php';
requireLogin(); requireAdmin();
require_once __DIR__.'/../includes/admin_operations.php';

// ---------------------------------------------------------
// 1. TIME RANGE FILTERING
// ---------------------------------------------------------
$period = $_GET['period'] ?? '12months';
$validPeriods = ['today', '7days', '30days', '12months'];
if (!in_array($period, $validPeriods, true)) {
    $period = '12months';
}

[$periodFrom,$periodTo]=adminPeriodRange($period);
$fromDate=$periodFrom->format('Y-m-d');$toDate=$periodTo->format('Y-m-d');
$resDateFilter=" AND r.check_in >= '$fromDate' AND r.check_in < '$toDate'";
$payDateFilter=" AND payment_date >= '$fromDate' AND payment_date < '$toDate'";
$periodLabel=['today'=>'Today','7days'=>'Last 7 Days','30days'=>'Last 30 Days','12months'=>'Last 12 Months'][$period];

function isPeriodActive($p) {
    global $period;
    return $period === $p ? 'active' : '';
}

// ---------------------------------------------------------
// 2. KPI METRICS (PERIOD-AWARE & REAL DATA)
// ---------------------------------------------------------
$snapshot=adminRoomSnapshot($pdo);$totalRooms=$snapshot['total'];$occupiedRooms=$snapshot['counts']['occupied'];
$occupancyRate=$totalRooms?round(100*$occupiedRooms/$totalRooms,1):0;
$periodDays=(int)$periodFrom->diff($periodTo)->days;
$metricSeries=adminOccupancySeries(adminMetricBookings($pdo),$snapshot['rooms'],$periodFrom,$periodTo,stayNow());
$occNightsInPeriod=array_sum(array_column($metricSeries,'occupied'));
$totalCapacityNights=$totalRooms*$periodDays;$avgPeriodOccupancy=$totalCapacityNights?round(100*$occNightsInPeriod/$totalCapacityNights,1):0;

// Total Revenue in period
$totalRevenuePeriod = (float)$pdo->query("
    SELECT COALESCE(SUM(amount), 0) FROM reserva_payments 
    WHERE status = 'paid' $payDateFilter
")->fetchColumn();

// Total Valid Bookings in period (active, confirmed, or completed stays)
$validBookingsPeriod = (int)$pdo->query("
    SELECT COUNT(*) FROM reserva_reservations r
    WHERE r.status IN ('confirmed','checked_in','completed','checked_out') AND COALESCE(r.needs_review,0)=0 AND (r.status<>'confirmed' OR r.ends_at>NOW()) $resDateFilter
")->fetchColumn();
$confirmedBookingsPeriod = $validBookingsPeriod; // backwards-compatible alias

// Actual reservation channels, using the same dates and eligibility as valid bookings.
$sourceRows = $pdo->query("
    SELECT COALESCE(NULLIF(r.booking_type, ''), 'unknown') AS source, COUNT(*) AS total
    FROM reserva_reservations r
    WHERE r.status IN ('confirmed','checked_in','completed','checked_out') AND COALESCE(r.needs_review,0)=0 AND (r.status<>'confirmed' OR r.ends_at>NOW()) $resDateFilter
    GROUP BY source ORDER BY total DESC, source ASC
")->fetchAll(PDO::FETCH_ASSOC);
$sourceNames = ['online' => 'Website', 'walkin' => 'Walk-in', 'admin' => 'Front desk'];
$bookingSources = [];
foreach ($sourceRows as $sourceRow) {
    $sourceName = $sourceNames[$sourceRow['source']] ?? 'Other / unspecified';
    $bookingSources[$sourceName] = ($bookingSources[$sourceName] ?? 0) + (int)$sourceRow['total'];
}


// Discounts Applied in period
$discountsAppliedPeriod = (int)$pdo->query("
    SELECT COUNT(*) FROM reserva_reservations r
    WHERE r.status IN ('confirmed','checked_in','completed','checked_out') AND COALESCE(r.needs_review,0)=0 AND r.discount_type != 'none' $resDateFilter
")->fetchColumn();

// ---------------------------------------------------------
// 3. REVENUE TREND (CONTINUOUS & ACCURATE)
// ---------------------------------------------------------
$revenuePeriods = ['today' => 'Today', '7days' => '7 Days', '30days' => '30 Days', '12months' => '12 Months'];
$revenuePeriod = $_GET['revenue_period'] ?? $period;
if (!is_string($revenuePeriod) || !isset($revenuePeriods[$revenuePeriod])) {
    $revenuePeriod = $period;
}
$trendLabels = [];
$trendRevenue = [];
$trendBookings = [];

// Find earliest activity month in database to distinguish "No data" from ₱0.00
$earliestActivityMonth = $pdo->query("
    SELECT LEAST(
        COALESCE((SELECT MIN(DATE_FORMAT(payment_date, '%Y-%m')) FROM reserva_payments), '9999-12'),
        COALESCE((SELECT MIN(DATE_FORMAT(created_at, '%Y-%m')) FROM reserva_reservations), '9999-12')
    )
")->fetchColumn();
if (!$earliestActivityMonth || $earliestActivityMonth === '9999-12') {
    $earliestActivityMonth = date('Y-m');
}

if ($revenuePeriod === 'today') {
    // Hourly breakdown for Today
    for ($h = 0; $h <= 23; $h += 2) {
        $hLabel = date('g A', strtotime("$h:00"));
        $trendLabels[] = $hLabel;
        $stmt = $pdo->prepare("
            SELECT COALESCE(SUM(amount), 0) FROM reserva_payments 
            WHERE status = 'paid' AND DATE(payment_date) = CURDATE() AND HOUR(payment_date) BETWEEN ? AND ?
        ");
        $stmt->execute([$h, $h + 1]);
        $trendRevenue[] = (float)$stmt->fetchColumn();
    }
} elseif ($revenuePeriod === '7days') {
    // 7 Daily Points
    for ($d = 6; $d >= 0; $d--) {
        $dDate = date('Y-m-d', strtotime("-$d days"));
        $trendLabels[] = date('M d', strtotime("-$d days"));
        $stmt = $pdo->prepare("
            SELECT COALESCE(SUM(amount), 0) FROM reserva_payments 
            WHERE status = 'paid' AND DATE(payment_date) = ?
        ");
        $stmt->execute([$dDate]);
        $trendRevenue[] = (float)$stmt->fetchColumn();
    }
} elseif ($revenuePeriod === '30days') {
    // 30 Daily Points (aggregated in 3-day intervals or daily)
    for ($d = 29; $d >= 0; $d--) {
        $dDate = date('Y-m-d', strtotime("-$d days"));
        $trendLabels[] = date('M d', strtotime("-$d days"));
        $stmt = $pdo->prepare("
            SELECT COALESCE(SUM(amount), 0) FROM reserva_payments 
            WHERE status = 'paid' AND DATE(payment_date) = ?
        ");
        $stmt->execute([$dDate]);
        $trendRevenue[] = (float)$stmt->fetchColumn();
    }
} else {
    // 12 Continuous Full Months: Distinguish pre-tracking months (null) from true ₱0.00
    for ($m = 11; $m >= 0; $m--) {
        $month = stayNow()->modify('first day of this month')->modify("-$m months");
        $mKey = $month->format('Y-m');
        $trendLabels[] = $month->format('M Y');
        
        if ($mKey < $earliestActivityMonth) {
            // Month is prior to recording history
            $trendRevenue[] = null;
        } else {
            $stmt = $pdo->prepare("
                SELECT COALESCE(SUM(amount), 0) FROM reserva_payments 
                WHERE status = 'paid' AND DATE_FORMAT(payment_date, '%Y-%m') = ?
            ");
            $stmt->execute([$mKey]);
            $trendRevenue[] = (float)$stmt->fetchColumn();
        }
    }
}

// ---------------------------------------------------------
// 4. BOOKINGS BY ROOM TYPE & PERFORMANCE
// ---------------------------------------------------------
$byType = $pdo->query("
    SELECT rm.room_type, 
           COUNT(r.id) as total, 
           COALESCE(SUM(r.total_amount), 0) as revenue,
           COALESCE(SUM(CASE WHEN r.stay_type='overnight' THEN DATEDIFF(r.check_out,r.check_in) ELSE 0 END), 0) as nights
    FROM reserva_rooms rm
    LEFT JOIN reserva_reservations r ON rm.id = r.room_id AND r.status IN ('confirmed','checked_in','completed','checked_out') AND COALESCE(r.needs_review,0)=0 AND (r.status<>'confirmed' OR r.ends_at>NOW()) $resDateFilter
    GROUP BY rm.room_type
    ORDER BY total DESC
")->fetchAll(PDO::FETCH_ASSOC);

$totalBookingsByType = array_sum(array_column($byType, 'total'));
$mostBookedRoom = !empty($byType) ? $byType[0]['room_type'] : 'N/A';
$highestRevRoom = 'N/A';
$maxRoomRev = -1;
foreach ($byType as $bt) {
    if ($bt['revenue'] > $maxRoomRev) {
        $maxRoomRev = $bt['revenue'];
        $highestRevRoom = $bt['room_type'];
    }
}
$bestOccupancyRoom = !empty($byType) ? $byType[0]['room_type'] : 'N/A';

// ---------------------------------------------------------
// 5. RESERVATION STATUS (STANDARDIZED HUMAN LABELS)
// ---------------------------------------------------------
$statusRaw = $pdo->query("
    SELECT r.status, COUNT(*) as total 
    FROM reserva_reservations r 
    WHERE 1=1 $resDateFilter 
    GROUP BY r.status
")->fetchAll(PDO::FETCH_ASSOC);

$statusLabelsMap = [
    'confirmed' => 'Confirmed',
    'checked_in' => 'Checked In',
    'completed' => 'Completed',
    'checked_out' => 'Completed',
    'pending' => 'Pending',
    'cancelled' => 'Cancelled'
];
$statusColorsMap = [
    'Confirmed' => '#D97706',
    'Checked In' => '#3B82F6',
    'Completed' => '#059669',
    'Pending' => '#F59E0B',
    'Cancelled' => '#EF4444'
];

$statusLabels = [];
$statusCounts = [];
$statusColors = [];
foreach ($statusRaw as $sr) {
    $humanLabel = $statusLabelsMap[$sr['status']] ?? ucfirst(str_replace('_', ' ', $sr['status']));
    $statusLabels[] = $humanLabel;
    $statusCounts[] = (int)$sr['total'];
    $statusColors[] = $statusColorsMap[$humanLabel] ?? '#94A3B8';
}

// ---------------------------------------------------------
// 6. TOP ADD-ONS & PERFORMANCE
// ---------------------------------------------------------
$addonPop = $pdo->query("
    SELECT a.name, 
           COALESCE(SUM(CASE WHEN r.id IS NOT NULL THEN ra.quantity ELSE 0 END), 0) as total_qty, 
           COALESCE(SUM(CASE WHEN r.id IS NOT NULL THEN ra.subtotal ELSE 0 END), 0) as total_revenue
    FROM reserva_addons a
    LEFT JOIN reserva_reservation_addons ra ON a.id = ra.addon_id
    LEFT JOIN reserva_reservations r ON ra.reservation_id = r.id $resDateFilter
    GROUP BY a.id 
    ORDER BY total_qty DESC
    LIMIT 6
")->fetchAll(PDO::FETCH_ASSOC);

$mostRequestedAddon = !empty($addonPop) && $addonPop[0]['total_qty'] > 0 ? $addonPop[0]['name'] : 'N/A';
$mostRequestedQty = !empty($addonPop) ? $addonPop[0]['total_qty'] : 0;
$highestRevAddon = 'N/A';
$maxAddonRev = -1;
$totalAddonRevenue = 0;
foreach ($addonPop as $ap) {
    $totalAddonRevenue += (float)$ap['total_revenue'];
    if ($ap['total_revenue'] > $maxAddonRev && $ap['total_qty'] > 0) {
        $maxAddonRev = $ap['total_revenue'];
        $highestRevAddon = $ap['name'];
    }
}
$avgAddonSpend = $confirmedBookingsPeriod > 0 ? round($totalAddonRevenue / $confirmedBookingsPeriod, 2) : 0;

// ---------------------------------------------------------
// 7. DISCOUNT USAGE & INSIGHTS
// ---------------------------------------------------------
function formatDiscountName($type) {
    $clean = strtolower(trim($type));
    if ($clean === 'pwd') {
        return 'PWD Discount';
    }
    if ($clean === 'senior' || $clean === 'senior_citizen') {
        return 'Senior Citizen Discount';
    }
    if ($clean === 'child') {
        return 'Child Discount';
    }
    if ($clean === 'promo' || $clean === 'promocode') {
        return 'Promo Code';
    }
    if ($clean === 'none') {
        return 'None';
    }
    return ucwords(str_replace('_', ' ', $clean)) . ' Discount';
}

$discounts = $pdo->query("
    SELECT r.discount_type, 
           COUNT(*) as total, 
           COALESCE(SUM(r.discount_amount), 0) as total_saved
    FROM reserva_reservations r
    WHERE r.status IN ('confirmed','checked_in','completed','checked_out') AND COALESCE(r.needs_review,0)=0 AND r.discount_type != 'none' $resDateFilter
    GROUP BY r.discount_type
    ORDER BY total DESC
")->fetchAll(PDO::FETCH_ASSOC);

$totalDiscountsCount = array_sum(array_column($discounts, 'total'));
$totalDiscountsSaved = array_sum(array_column($discounts, 'total_saved'));
$mostUsedDiscountName = !empty($discounts) ? formatDiscountName($discounts[0]['discount_type']) : 'None';
$discountSharePct = $confirmedBookingsPeriod > 0 ? round(($totalDiscountsCount / $confirmedBookingsPeriod) * 100) : 0;

// ---------------------------------------------------------
// 8. DEMAND & SEASONALITY (ACTUAL DATA CALCULATIONS)
// ---------------------------------------------------------
$monthGroups = $pdo->query("
    SELECT DATE_FORMAT(check_in, '%M %Y') as m_name,
           DATE_FORMAT(check_in, '%Y-%m') as ym,
           COUNT(*) as bookings,
           SUM(CASE WHEN stay_type='overnight' THEN DATEDIFF(check_out,check_in) ELSE 0 END) as nights,
           SUM(total_amount) as revenue
    FROM reserva_reservations
    WHERE status IN ('confirmed','checked_in','completed','checked_out') AND COALESCE(needs_review,0)=0 AND (status<>'confirmed' OR ends_at>NOW())
    GROUP BY ym
    ORDER BY revenue DESC
")->fetchAll(PDO::FETCH_ASSOC);

$peakRevMonth = !empty($monthGroups) ? $monthGroups[0]['m_name'] : 'N/A';
$peakRevVal = !empty($monthGroups) ? $monthGroups[0]['revenue'] : 0;

// Sort by volume
$volumeMonths = $monthGroups;
usort($volumeMonths, fn($a, $b) => $b['bookings'] <=> $a['bookings']);
$peakVolumeMonth = !empty($volumeMonths) ? $volumeMonths[0]['m_name'] : 'N/A';
$peakVolumeCount = !empty($volumeMonths) ? $volumeMonths[0]['bookings'] : 0;

$activeMonthsRecorded = count($monthGroups);

// ---------------------------------------------------------
// 9. AUTOMATED KEY OPERATIONAL INSIGHTS
// ---------------------------------------------------------
$keyInsights = [];
if ($totalBookingsByType > 0 && !empty($byType)) {
    $stdPct = round(($byType[0]['total'] / $totalBookingsByType) * 100);
    $keyInsights[] = "<strong>{$byType[0]['room_type']}</strong> rooms represent <strong>{$stdPct}%</strong> of total bookings and ₱" . number_format($byType[0]['revenue'], 2) . " in booking revenue.";
}
if (!empty($mostRequestedAddon) && $mostRequestedAddon !== 'N/A' && $mostRequestedQty > 0) {
    $keyInsights[] = "<strong>{$mostRequestedAddon}</strong> is the most popular add-on with <strong>{$mostRequestedQty}</strong> requested units.";
}
if ($totalDiscountsCount > 0 && !empty($discounts)) {
    $discPct = round(($discounts[0]['total'] / $totalDiscountsCount) * 100);
    $keyInsights[] = "<strong>{$mostUsedDiscountName}</strong> represents <strong>{$discPct}%</strong> of guest discounts (₱" . number_format($discounts[0]['total_saved'], 2) . " total savings).";
}
if (!empty($peakRevMonth) && $peakRevMonth !== 'N/A') {
    $keyInsights[] = "<strong>{$peakRevMonth}</strong> is the highest booked-revenue month in the available data, generating ₱" . number_format($peakRevVal, 2) . ".";
}
if (empty($keyInsights)) {
    $keyInsights[] = "Operational analytics will automatically generate real-time takeaways as additional bookings are recorded.";
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <?php require_once __DIR__ . '/../includes/favicon.php'; echo reservaFaviconLinks('../'); ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Data Analytics - RESERVA Admin</title>
    <link rel="stylesheet" href="../assets/css/style.css?v=<?= time() ?>">
    <script src="../assets/vendor/chartjs/chart.umd.js"></script>
    <script src="../assets/js/admin-charts.js?v=3"></script>
    <style>
        /* =======================================================
           DATA ANALYTICS PAGE - REFINED COMPONENT STYLES
           ======================================================= */
        .analytics-container {
            display: flex;
            flex-direction: column;
            gap: 24px;
            margin-bottom: 48px;
        }

        /* Top Header Row */
        .analytics-header-row {
            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 16px;
        }

        /* Compact Segmented Time Range Control */
        .time-filter {
            display: inline-flex;
            align-items: center;
            gap: 2px;
            background: var(--admin-surface, #FFFFFF);
            padding: 4px;
            border-radius: var(--admin-toolbar-radius, 16px);
            border: 1px solid var(--admin-border, #E2E8F0);
            box-shadow: var(--admin-shadow-sm, 0 1px 3px rgba(0,0,0,0.02));
        }
        .time-filter a {
            border: none;
            background: transparent;
            padding: 6px 14px;
            border-radius: 10px;
            font-size: 13px;
            font-weight: 600;
            color: var(--text-muted, #64748B);
            cursor: pointer;
            transition: all 0.2s ease;
            text-decoration: none;
            display: inline-block;
        }
        .time-filter a.active {
            background: #F1F5F9;
            color: #0F172A;
        }
        [data-theme="dark"] .time-filter a.active {
            background: #334155;
            color: #F8FAFC;
        }
        .time-filter a:hover:not(.active) {
            color: var(--text-primary, #0F172A);
        }

        /* Standardized Cards */
        .saas-card {
            background: var(--admin-surface, #FFFFFF);
            border-radius: var(--admin-card-radius, 20px);
            border: 1px solid var(--admin-border, #E2E8F0);
            padding: var(--admin-card-padding, 24px);
            box-shadow: var(--admin-shadow, 0 4px 12px -2px rgba(0,0,0,0.03));
            transition: transform 0.2s ease, box-shadow 0.2s ease;
            display: flex;
            flex-direction: column;
        }
        .saas-card:hover {
            box-shadow: var(--admin-shadow-hover, 0 8px 20px -3px rgba(0,0,0,0.06));
        }

        /* KPI Row - Identical Heights & Baselines */
        .kpi-grid {
            display: grid;
            grid-template-columns: repeat(4, minmax(0, 1fr));
            gap: 18px;
        }
        @media (max-width: 1024px) {
            .kpi-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); }
        }
        @media (max-width: 600px) {
            .kpi-grid { grid-template-columns: 1fr; }
        }

        .kpi-card {
            min-height: 115px;
            padding: var(--admin-kpi-padding, 20px);
            border-radius: var(--admin-kpi-radius, 18px);
            border: 1px solid var(--admin-border, #E2E8F0);
            background: var(--admin-surface, #FFFFFF);
            box-shadow: var(--admin-shadow, 0 2px 8px rgba(0,0,0,0.02));
            display: flex;
            flex-direction: column;
            justify-content: space-between;
            transition: transform 0.2s ease;
        }
        .kpi-card:hover {
            transform: translateY(-2px);
        }
        .kpi-header {
            display: flex;
            align-items: center;
            justify-content: space-between;
            margin-bottom: 8px;
        }
        .kpi-title {
            font-size: 12px;
            font-weight: 600;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            color: var(--text-muted, #64748B);
            margin: 0;
        }
        .kpi-icon-wrap {
            width: 32px;
            height: 32px;
            border-radius: 8px;
            display: flex;
            align-items: center;
            justify-content: center;
        }
        .kpi-value {
            font-size: 28px;
            font-weight: 700;
            color: var(--text-primary, #0F172A);
            font-family: 'Outfit', sans-serif;
            line-height: 1.1;
            margin: 0 0 4px 0;
        }
        .kpi-subtitle {
            font-size: 12px;
            color: var(--text-muted, #94A3B8);
            margin: 0;
        }

        /* 12-Column Responsive Layout Grids */
        .chart-grid-main {
            display: grid;
            grid-template-columns: 2fr 1fr;
            gap: 20px;
        }
        .chart-grid-two {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 20px;
        }
        @media (max-width: 1024px) {
            .chart-grid-main, .chart-grid-two {
                grid-template-columns: 1fr;
            }
        }

        .card-header-bar {
            display: flex;
            align-items: center;
            justify-content: space-between;
            margin-bottom: 18px;
        }
        .card-title {
            font-family: 'Outfit', sans-serif;
            font-size: 16px;
            font-weight: 600;
            color: var(--text-primary, #0F172A);
            margin: 0;
            display: flex;
            align-items: center;
            gap: 8px;
        }
        .card-badge {
            font-size: 12px;
            font-weight: 600;
            padding: 3px 8px;
            border-radius: 6px;
            background: var(--admin-surface-subtle, #F8FAFC);
            border: 1px solid var(--admin-border, #E2E8F0);
            color: var(--text-muted, #64748B);
        }

        /* Room Type Legend & Performance */
        .room-perf-strip {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 8px;
            padding-top: 14px;
            margin-top: 14px;
            border-top: 1px solid var(--admin-border, #E2E8F0);
            text-align: center;
        }
        .room-perf-item span:first-child {
            display: block;
            font-size: 12px;
            color: var(--text-muted, #64748B);
            text-transform: uppercase;
            letter-spacing: 0.5px;
            margin-bottom: 2px;
        }
        .room-perf-item span:last-child {
            font-size: 13px;
            font-weight: 700;
            color: var(--text-primary, #0F172A);
        }

        /* Compact Performance Sub-strips */
        .perf-substrip {
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding-top: 14px;
            margin-top: 14px;
            border-top: 1px solid var(--admin-border, #E2E8F0);
            flex-wrap: wrap;
            gap: 12px;
            font-size: 12px;
        }
        .perf-substrip-item {
            display: flex;
            flex-direction: column;
        }
        .perf-substrip-item span:first-child {
            color: var(--text-muted, #64748B);
            font-size: 12px;
            margin-bottom: 2px;
        }
        .perf-substrip-item span:last-child {
            font-weight: 700;
            color: var(--text-primary, #0F172A);
        }

        /* Key Insights List */
        .insights-list {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 14px;
        }
        @media (max-width: 768px) {
            .insights-list { grid-template-columns: 1fr; }
        }
        .insight-item {
            display: flex;
            align-items: flex-start;
            gap: 10px;
            padding: 12px 14px;
            border-radius: 12px;
            background: var(--admin-surface-subtle, #F8FAFC);
            border: 1px solid var(--admin-border, #E2E8F0);
            font-size: 13px;
            color: var(--text-primary, #1B1E3A);
            line-height: 1.5;
        }
        .insight-item svg {
            flex-shrink: 0;
            margin-top: 2px;
            color: var(--accent, #7C3AED);
        }

        /* Empty state helper */
        .empty-chart-state {
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            height: 100%;
            text-align: center;
            color: var(--text-muted, #94A3B8);
            padding: 24px;
        }
    </style>
</head>
<body class="insights-page admin-chart-page">
<div class="admin-layout">
    <?php include 'sidebar.php'; ?>
    <link rel="stylesheet" href="../assets/css/insights.css?v=1">
    <link rel="stylesheet" href="../assets/css/admin-charts.css?v=2">
    <main class="admin-content insights-content" id="admin-main" tabindex="-1">
        
        <!-- Floating Greeting Header -->
        <div class="admin-topbar-floating">
            <div class="greeting-box">
                <div class="text-muted">Welcome back,</div>
                <div class="admin-name"><?= htmlspecialchars($_SESSION['name'] ?? 'Administrator') ?>!</div>
            </div>
            <?php include '../includes/notifications_dropdown.php'; ?>
        </div>

        <div class="analytics-container">
            
            <!-- Page Header & Segmented Time Filter -->
            <div class="analytics-header-row">
                <div class="page-header" style="margin: 0;">
                    <div>
                        <div class="admin-eyebrow">INSIGHTS & REPORTS</div>
                        <h1 class="icon-heading" style="margin: 0 0 4px 0;">
                            <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                <line x1="18" y1="20" x2="18" y2="10"/>
                                <line x1="12" y1="20" x2="12" y2="4"/>
                                <line x1="6" y1="20" x2="6" y2="14"/>
                            </svg>
                            Data Analytics
                        </h1>
                        <p style="margin: 0; color: var(--text-muted); font-size: 14px;">Reservation trends and collected payments · <?= htmlspecialchars($periodFrom->format('M j, Y').' – '.$periodTo->modify('-1 day')->format('M j, Y')) ?></p>
                    </div>
                </div>
                
                <div class="time-filter">
                    <a href="?period=today" class="<?= isPeriodActive('today') ?>">Today</a>
                    <a href="?period=7days" class="<?= isPeriodActive('7days') ?>">7 Days</a>
                    <a href="?period=30days" class="<?= isPeriodActive('30days') ?>">30 Days</a>
                    <a href="?period=12months" class="<?= isPeriodActive('12months') ?>">12 Months</a>
                </div>
            </div>

            <!-- Polished KPI Row (Identical Height & Padding) -->
            <div class="kpi-grid">
                
                <!-- 1. Occupancy Metric (Live snapshot for Today, Average for historical ranges) -->
                <?php if ($period === 'today'): ?>
                    <div data-admin-enter class="kpi-card">
                        <div class="kpi-header">
                            <span class="kpi-title">Current Occupancy</span>
                            <div class="kpi-icon-wrap" style="background: rgba(16, 185, 129, 0.1); color: #10B981;">
                                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M22 12h-4l-3 9L9 3l-3 9H2"/></svg>
                            </div>
                        </div>
                        <div>
                            <div class="kpi-value"><span data-admin-count="<?= (float) ($occupancyRate) ?>" data-admin-format="percent" data-admin-decimals="<?= strlen(explode('.', (string) ($occupancyRate))[1] ?? '') ?>" data-admin-suffix="%"><?= $occupancyRate ?>%</span></div>
                            <div class="kpi-subtitle">Live snapshot &bull; <?= $occupiedRooms ?> of <?= $totalRooms ?> rooms in house</div>
                        </div>
                    </div>
                <?php else: ?>
                    <div data-admin-enter class="kpi-card">
                        <div class="kpi-header">
                            <span class="kpi-title">Average Occupancy</span>
                            <div class="kpi-icon-wrap" style="background: rgba(16, 185, 129, 0.1); color: #10B981;">
                                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M22 12h-4l-3 9L9 3l-3 9H2"/></svg>
                            </div>
                        </div>
                        <div>
                            <div class="kpi-value"><span data-admin-count="<?= (float) ($avgPeriodOccupancy) ?>" data-admin-format="percent" data-admin-decimals="<?= strlen(explode('.', (string) ($avgPeriodOccupancy))[1] ?? '') ?>" data-admin-suffix="%"><?= $avgPeriodOccupancy ?>%</span></div>
                            <div class="kpi-subtitle"><?= $occNightsInPeriod ?> occupied room nights in <?= htmlspecialchars($periodLabel) ?></div>
                        </div>
                    </div>
                <?php endif; ?>

                <!-- 2. Total Revenue -->
                <div data-admin-enter class="kpi-card">
                    <div class="kpi-header">
                        <span class="kpi-title">Collected payments</span>
                        <div class="kpi-icon-wrap" style="background: rgba(124, 58, 237, 0.1); color: #7C3AED;">
                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M7 21V4h6a5 5 0 0 1 0 10H7"/><line x1="4" y1="7" x2="17" y2="7"/><line x1="4" y1="11" x2="17" y2="11"/></svg>
                        </div>
                    </div>
                    <div>
                        <div class="kpi-value"><span data-admin-count="<?= (float) ($totalRevenuePeriod) ?>" data-admin-format="currency" data-admin-decimals="0" data-admin-prefix="₱" data-admin-grouping="true">₱<?= number_format($totalRevenuePeriod, 0) ?></span></div>
                        <div class="kpi-subtitle"><?= htmlspecialchars($periodLabel) ?> collections</div>
                    </div>
                </div>

                <!-- 3. Total Bookings -->
                <div data-admin-enter class="kpi-card">
                    <div class="kpi-header">
                        <span class="kpi-title">Total Bookings</span>
                        <div class="kpi-icon-wrap" style="background: rgba(59, 130, 246, 0.1); color: #3B82F6;">
                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="4" width="18" height="18" rx="2" ry="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg>
                        </div>
                    </div>
                    <div>
                        <div class="kpi-value"><span data-admin-count="<?= (float) ($validBookingsPeriod) ?>" data-admin-format="number" data-admin-decimals="<?= strlen(explode('.', (string) ($validBookingsPeriod))[1] ?? '') ?>"><?= $validBookingsPeriod ?></span></div>
                        <div class="kpi-subtitle">Active, confirmed &amp; completed stays</div>
                    </div>
                </div>

                <!-- 4. Discounts Applied -->
                <div data-admin-enter class="kpi-card">
                    <div class="kpi-header">
                        <span class="kpi-title">Discounts Applied</span>
                        <div class="kpi-icon-wrap" style="background: rgba(245, 158, 11, 0.1); color: #F59E0B;">
                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="19" y1="5" x2="5" y2="19"/><circle cx="6.5" cy="6.5" r="2.5"/><circle cx="17.5" cy="17.5" r="2.5"/></svg>
                        </div>
                    </div>
                    <div>
                        <div class="kpi-value"><span data-admin-count="<?= (float) ($discountsAppliedPeriod) ?>" data-admin-format="number" data-admin-decimals="<?= strlen(explode('.', (string) ($discountsAppliedPeriod))[1] ?? '') ?>"><?= $discountsAppliedPeriod ?></span></div>
                        <div class="kpi-subtitle"><?= $discountSharePct ?>% of reservations</div>
                    </div>
                </div>

            </div>

            <?php [$shortFrom,$shortTo]=[$periodFrom,$periodTo]; stayInsightsPanel($pdo,$shortFrom,$shortTo); ?>

            <!-- Main Charts Row: Revenue Trend (2fr) + Room Type Donut (1fr) -->
            <div class="chart-grid-main rc-analytics-graphs">
                
                <!-- Revenue Trend Line Chart -->
                <div data-admin-enter class="saas-card rc-revenue-card" id="revenueTrend" tabindex="-1">
                    <div class="card-header-bar">
                        <div>
                            <h2 class="card-title">
                                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="#7C3AED" stroke-width="2"><polyline points="22 12 18 12 15 21 9 3 6 12 2 12"/></svg>
                                Revenue Trend
                            </h2>
                            <div style="font-size: 12px; color: var(--text-muted); margin-top: 2px;">
                                <?= htmlspecialchars($revenuePeriods[$revenuePeriod]) ?> &bull;
                                <?= $revenuePeriod === '12months' ? 'Monthly collections; pre-tracking months indicate No data' : ($revenuePeriod === 'today' ? 'Collected payments in 2-hour intervals' : 'Daily collected payments') ?>
                            </div>
                        </div>
                        <nav class="rc-period-filter" aria-label="Revenue trend period">
                            <?php foreach ($revenuePeriods as $range => $rangeLabel): ?>
                                <a href="?period=<?= rawurlencode($period) ?>&amp;revenue_period=<?= rawurlencode($range) ?>#revenueTrend"<?= $revenuePeriod === $range ? ' aria-current="true"' : '' ?>><?= htmlspecialchars($rangeLabel) ?></a>
                            <?php endforeach; ?>
                        </nav>
                    </div>
                    <div style="height: 280px; position: relative;">
                        <canvas id="revenueChart"></canvas>
                    </div>
                </div>

                <!-- Bookings by Room Type Donut -->
                <div data-admin-enter class="saas-card">
                    <div class="card-header-bar">
                        <h2 class="card-title">
                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="#3B82F6" stroke-width="2"><path d="M21.21 15.89A10 10 0 1 1 8 2.83"/></svg>
                            Bookings by Room Type
                        </h2>
                        <span class="card-badge"><?= $totalBookingsByType ?> total</span>
                    </div>
                    <div style="height: 190px; position: relative;">
                        <canvas id="roomChart"></canvas>
                    </div>
                    <div class="room-perf-strip">
                        <div class="room-perf-item">
                            <span>Most Booked</span>
                            <span><?= htmlspecialchars($mostBookedRoom) ?></span>
                        </div>
                        <div class="room-perf-item">
                            <span>Top Revenue</span>
                            <span><?= htmlspecialchars($highestRevRoom) ?></span>
                        </div>
                        <div class="room-perf-item">
                            <span>Best Occupancy</span>
                            <span><?= htmlspecialchars($bestOccupancyRoom) ?></span>
                        </div>
                    </div>
                </div>

                <div data-admin-enter class="saas-card">
                    <div class="card-header-bar">
                        <h2 class="card-title">Booking Sources</h2>
                        <span class="card-badge"><?= htmlspecialchars($periodLabel) ?></span>
                    </div>
                    <div style="height:190px; position:relative;"><canvas id="bookingSourceChart"></canvas></div>
                    <p class="card-subtitle" style="margin-top:16px;">Confirmed, checked-in and completed reservations, grouped by booking channel.</p>
                </div>
            </div>

            <!-- Second Charts Row: Reservation Status + Top Add-ons -->
            <div class="chart-grid-two">
                
                <!-- Reservation Status Horizontal Bar Chart -->
                <div data-admin-enter class="saas-card">
                    <div class="card-header-bar">
                        <h2 class="card-title">
                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="#10B981" stroke-width="2"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/></svg>
                            Reservation Status
                        </h2>
                        <span class="card-badge">Live Breakdown</span>
                    </div>
                    <div style="height: 230px; position: relative;">
                        <canvas id="statusChart"></canvas>
                    </div>
                </div>

                <!-- Top Add-ons Horizontal Bar Chart -->
                <div data-admin-enter class="saas-card">
                    <div class="card-header-bar">
                        <h2 class="card-title">
                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="#F59E0B" stroke-width="2"><rect x="2" y="3" width="20" height="14" rx="2" ry="2"/><line x1="8" y1="21" x2="16" y2="21"/><line x1="12" y1="17" x2="12" y2="21"/></svg>
                            Top Add-on Amenities
                        </h2>
                        <span class="card-badge">By Units Ordered</span>
                    </div>
                    <?php if (empty($addonPop)): ?>
                        <div class="empty-chart-state">
                            <p style="margin: 0; font-size: 13px;">No add-on purchases recorded in this timeframe.</p>
                        </div>
                    <?php else: ?>
                        <div style="height: 180px; position: relative;">
                            <canvas id="addonChart"></canvas>
                        </div>
                        <div class="perf-substrip">
                            <div class="perf-substrip-item">
                                <span>Most Requested</span>
                                <span><?= htmlspecialchars($mostRequestedAddon) ?> (<?= $mostRequestedQty ?>)</span>
                            </div>
                            <div class="perf-substrip-item">
                                <span>Highest Revenue</span>
                                <span><?= htmlspecialchars($highestRevAddon) ?></span>
                            </div>
                            <div class="perf-substrip-item">
                                <span>Collected payments</span>
                                <span>₱<?= number_format($totalAddonRevenue, 2) ?></span>
                            </div>
                            <div class="perf-substrip-item">
                                <span>Avg. per Stay</span>
                                <span>₱<?= number_format($avgAddonSpend, 2) ?></span>
                            </div>
                        </div>
                    <?php endif; ?>
                </div>

            </div>

            <!-- Third Row: Discount Usage + Demand & Seasonality Insights -->
            <div class="chart-grid-two">
                
                <!-- Discount Usage Breakdown -->
                <div data-admin-enter class="saas-card">
                    <div class="card-header-bar">
                        <h2 class="card-title">
                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="#7C3AED" stroke-width="2"><line x1="19" y1="5" x2="5" y2="19"/><circle cx="6.5" cy="6.5" r="2.5"/><circle cx="17.5" cy="17.5" r="2.5"/></svg>
                            Discount Usage &amp; Incentives
                        </h2>
                        <span class="card-badge"><?= $totalDiscountsCount ?> applied</span>
                    </div>
                    <?php if (empty($discounts)): ?>
                        <div class="empty-chart-state">
                            <p style="margin: 0 0 12px 0; font-size: 13px;">No discounts applied in this timeframe.</p>
                            <a href="promotions.php" style="font-size: 12px; font-weight: 600; color: var(--accent); text-decoration: none;">Configure Promo Codes &rarr;</a>
                        </div>
                    <?php else: ?>
                        <div style="display: flex; flex-direction: column; gap: 14px;">
                            <?php foreach ($discounts as $d): ?>
                                <?php 
                                    $pct = $totalDiscountsCount > 0 ? round(($d['total'] / $totalDiscountsCount) * 100) : 0; 
                                    $dName = formatDiscountName($d['discount_type']);
                                ?>
                                <div>
                                    <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 6px; font-size: 13px;">
                                        <span style="font-weight: 600; color: var(--text-primary);"><?= htmlspecialchars($dName) ?></span>
                                        <span style="color: var(--text-muted); font-size: 12px;">
                                            <strong><?= $d['total'] ?> uses</strong> &bull; <?= $pct ?>% (₱<?= number_format($d['total_saved'], 0) ?> saved)
                                        </span>
                                    </div>
                                    <div style="background: var(--admin-border-subtle, #EEF2F6); height: 6px; border-radius: 4px; overflow: hidden; width: 100%;">
                                        <div style="background: #7C3AED; height: 100%; width: <?= $pct ?>%; border-radius: 4px;"></div>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                        <div class="perf-substrip">
                            <div class="perf-substrip-item">
                                <span>Most Used Type</span>
                                <span><?= htmlspecialchars($mostUsedDiscountName) ?></span>
                            </div>
                            <div class="perf-substrip-item">
                                <span>Total Savings Granted</span>
                                <span>₱<?= number_format($totalDiscountsSaved, 2) ?></span>
                            </div>
                            <div class="perf-substrip-item">
                                <span>Reservation Share</span>
                                <span><?= $discountSharePct ?>% of stays</span>
                            </div>
                        </div>
                    <?php endif; ?>
                </div>

                <!-- Demand & Seasonality (Calculated from Real Data) -->
                <div data-admin-enter class="saas-card">
                    <div class="card-header-bar">
                        <h2 class="card-title">
                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="#2563EB" stroke-width="2"><rect x="3" y="4" width="18" height="18" rx="2" ry="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg>
                            Demand &amp; Seasonality
                        </h2>
                        <span class="card-badge"><?= $activeMonthsRecorded ?> active months</span>
                    </div>
                    
                    <div style="display: grid; grid-template-columns: repeat(2, 1fr); gap: 12px; margin-bottom: 14px;">
                        <div style="padding: 12px 14px; background: var(--admin-surface-subtle, #F8FAFC); border: 1px solid var(--admin-border, #E2E8F0); border-radius: 12px;">
                            <div style="font-size: 12px; color: var(--text-muted); text-transform: uppercase; letter-spacing: 0.5px; margin-bottom: 4px;">Peak booked revenue period</div>
                            <div style="font-size: 16px; font-weight: 700; color: var(--text-primary); font-family: 'Outfit', sans-serif;"><?= htmlspecialchars($peakRevMonth) ?></div>
                            <div style="font-size: 12px; color: #10B981; font-weight: 600; margin-top: 2px;">₱<?= number_format($peakRevVal, 2) ?></div>
                        </div>
                        <div style="padding: 12px 14px; background: var(--admin-surface-subtle, #F8FAFC); border: 1px solid var(--admin-border, #E2E8F0); border-radius: 12px;">
                            <div style="font-size: 12px; color: var(--text-muted); text-transform: uppercase; letter-spacing: 0.5px; margin-bottom: 4px;">Highest Booking Volume</div>
                            <div style="font-size: 16px; font-weight: 700; color: var(--text-primary); font-family: 'Outfit', sans-serif;"><?= htmlspecialchars($peakVolumeMonth) ?></div>
                            <div style="font-size: 12px; color: #3B82F6; font-weight: 600; margin-top: 2px;"><?= $peakVolumeCount ?> total bookings</div>
                        </div>
                    </div>

                    <div style="font-size: 12px; color: var(--text-muted); line-height: 1.5; padding: 10px 12px; border-radius: 8px; background: rgba(59, 130, 246, 0.05); border: 1px solid rgba(59, 130, 246, 0.15);">
                        <strong>Seasonality Note:</strong> Based on <?= (int)$activeMonthsRecorded ?> active booking months. Seasonal patterns will become more reliable as more data is collected.
                    </div>
                </div>

            </div>

            <!-- Fourth Row: Key Operational Insights -->
            <div data-admin-enter class="saas-card" style="grid-column: 1 / -1;">
                <div class="card-header-bar">
                    <h2 class="card-title">
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="#D4AF37" stroke-width="2"><polygon points="12 2 15.09 8.26 22 9.27 17 14.14 18.18 21.02 12 17.77 5.82 21.02 7 14.14 2 9.27 8.91 8.26 12 2"/></svg>
                        Key Operational Insights
                    </h2>
                    <span class="card-badge">Data Highlights</span>
                </div>
                <div class="insights-list">
                    <?php foreach ($keyInsights as $insight): ?>
                        <div class="insight-item">
                            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="9 11 12 14 22 4"/><path d="M21 12v7a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11"/></svg>
                            <div><?= $insight ?></div>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>

        </div>
    </main>
</div>

<script>
const revenueValues = <?= json_encode($trendRevenue) ?>;
window.revChartInstance = ReservaCharts.area('revenueChart', {
    title: 'Collected revenue', labels: <?= json_encode($trendLabels) ?>, values: revenueValues,
    format: 'currency', unit: 'Collected revenue', emptyMessage: 'No revenue history in this period.',
    tooltipRows: i => [ReservaCharts.money(revenueValues[i]) + ' collected']
});
window.roomChartInstance = ReservaCharts.doughnut('roomChart', {
    title: 'Bookings by room type', labels: <?= json_encode(array_column($byType, 'room_type'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
    values: <?= json_encode(array_map('intval', array_column($byType, 'total'))) ?>
});
window.bookingSourceChartInstance = ReservaCharts.doughnut('bookingSourceChart', {
    title: 'Booking sources', labels: <?= json_encode(array_keys($bookingSources)) ?>,
    values: <?= json_encode(array_values($bookingSources)) ?>
});
window.statusChartInstance = ReservaCharts.bars('statusChart', {
    title: 'Reservation status', horizontal: true, unit: 'Reservations',
    emptyMessage: 'No reservations in this period.', tableColumns: ['Status', 'Reservations'],
    labels: <?= json_encode($statusLabels) ?>, values: <?= json_encode($statusCounts) ?>,
    colors: <?= json_encode(array_map(fn($label) => match(strtolower(str_replace(' ', '_', $label))) {
        'confirmed' => 'teal', 'checked_in' => 'blue', 'completed' => 'violet', 'pending' => 'gold', default => 'rose'
    }, $statusLabels)) ?>
});
<?php if (!empty($addonPop)): ?>
const addonCounts = <?= json_encode(array_column($addonPop, 'total_qty')) ?>;
const addonRevenues = <?= json_encode(array_column($addonPop, 'total_revenue')) ?>;
const addonLabels = <?= json_encode(array_column($addonPop, 'name'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
window.addonChartInstance = ReservaCharts.bars('addonChart', {
    title: 'Top add-ons', horizontal: true, labels: addonLabels, values: addonCounts,
    colors: addonCounts.map(() => 'gold'), unit: 'Units sold',
    tooltipRows: i => [ReservaCharts.number(addonCounts[i]) + ' units sold', ReservaCharts.money(addonRevenues[i]) + ' booked revenue'],
    tableColumns: ['Add-on', 'Units sold', 'Booked revenue'],
    tableRows: addonLabels.map((label, i) => [label, ReservaCharts.number(addonCounts[i]), ReservaCharts.money(addonRevenues[i])])
});
<?php endif; ?>
</script>
</body>
</html>
