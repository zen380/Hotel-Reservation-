<?php
require_once __DIR__.'/../includes/stays.php';
require_once '../config/db.php';
require_once '../includes/auth.php';
requireLogin(); requireAdmin();

// ---------------------------------------------------------
// 1. TIME RANGE FILTERING
// ---------------------------------------------------------
$period = $_GET['period'] ?? '30days';
$validPeriods = ['today', '7days', '30days', '6months', '12months'];
if (!in_array($period, $validPeriods, true)) {
    $period = '30days';
}

$periodLabels = [
    'today' => 'Today',
    '7days' => 'Last 7 Days',
    '30days' => 'Last 30 Days',
    '6months' => 'Last 6 Months',
    '12months' => 'Last 12 Months'
];
$periodLabel = $periodLabels[$period];

function isPeriodActive($p) {
    global $period;
    return $period === $p ? 'active' : '';
}

require_once __DIR__.'/../includes/admin_operations.php';
$now=stayNow(); [$periodFrom,$periodTo]=adminPeriodRange($period,$now);
$periodDateLabel=$periodFrom->format('M j, Y').' – '.$periodTo->modify('-1 day')->format('M j, Y');
$adminSnapshot=adminRoomSnapshot($pdo); $metricRooms=$adminSnapshot['rooms']; $metricBookings=adminMetricBookings($pdo);
$totalRooms=$adminSnapshot['total']; $todayOccupied=$adminSnapshot['counts']['occupied']; $todayAvailable=$adminSnapshot['counts']['vacant'];
$todayRate=$totalRooms?round(100*$todayOccupied/$totalRooms,1):0;
$numDays=(int)$periodFrom->diff($periodTo)->days;
$periodSeries=adminOccupancySeries($metricBookings,$metricRooms,$periodFrom,$periodTo,$now);
$toRows=function(array $series)use($totalRooms){
    $rows=[];foreach($series as $date=>$day){$rate=$totalRooms?round(100*$day['occupied']/$totalRooms,1):0;
        $rows[]=['date'=>$date,'label'=>date('M d',strtotime($date)),'fullDate'=>date('M d, Y',strtotime($date)), 'day'=>date('D',strtotime($date)),
            'occupied'=>$day['occupied'],'available'=>max(0,$totalRooms-$day['occupied']),'rate'=>$rate,'revenue'=>$day['revenue'],'revpar'=>$totalRooms?round($day['revenue']/$totalRooms,2):0];}
    return $rows;
};
$periodRows=$toRows($periodSeries);$allRates=array_column($periodRows,'rate');
$avgOccupancy=$allRates?round(array_sum($allRates)/count($allRates),1):0;
$peakDay=$periodRows?array_reduce($periodRows,fn($a,$b)=>!$a||$b['rate']>$a['rate']?$b:$a):null;
$peakRate=$peakDay['rate']??0;$peakDateLabel=$peakDay['fullDate']??'—';$peakOccupied=$peakDay['occupied']??0;
$totalPeriodRevenue=array_sum(array_column($periodRows,'revenue'));$overnightPeriodRevenue=$totalPeriodRevenue;
$totalAvailableNights=$totalRooms*$numDays;$revpar=$totalAvailableNights?round($totalPeriodRevenue/$totalAvailableNights,2):0;
$weekdayOccRates=[];$weekendOccRates=[];
foreach($periodRows as $row){if((int)date('N',strtotime($row['date']))>=6)$weekendOccRates[]=$row['rate'];else $weekdayOccRates[]=$row['rate'];}
$avgWeekday=$weekdayOccRates?round(array_sum($weekdayOccRates)/count($weekdayOccRates),1):0;
$avgWeekend=$weekendOccRates?round(array_sum($weekendOccRates)/count($weekendOccRates),1):0;
$chartDays=$period==='today'?7:min(90,$numDays);$chartFrom=$periodTo->modify('-'.$chartDays.' days');
$occupancyData=$toRows(adminOccupancySeries($metricBookings,$metricRooms,$chartFrom,$periodTo,$now));
$dailyWindowLabel='Recent '.$chartDays.' days';
$previousFrom=$periodFrom->modify('-'.$numDays.' days');
$previous=adminOccupancySeries($metricBookings,$metricRooms,$previousFrom,$periodFrom,$now);
$prevOccupancyRates=array_column($toRows($previous),'rate');$prevAvg=$prevOccupancyRates?array_sum($prevOccupancyRates)/count($prevOccupancyRates):0;
$hasPrevData=$prevAvg>0;$trendDiff=round($avgOccupancy-$prevAvg,1);$trendBadgeClass=$trendDiff>0?'trend-positive':($trendDiff<0?'trend-negative':'trend-neutral');
$trendBadgeText=$hasPrevData?($trendDiff>0?'+':'').$trendDiff.' percentage points vs previous '.$numDays.' days':'No occupied room nights in previous period';
$monthlyMonthsCount=$period==='12months'?12:6;$monthlyData=[];$totalMonthlyRevenue=0;$totalMonthlyBookings=0;$totalMonthlyNights=0;$totalMonthlyCapacityNights=0;
$monthStart=$now->modify('first day of this month')->setTime(0,0)->modify('-'.($monthlyMonthsCount-1).' months');
for($i=0;$i<$monthlyMonthsCount;$i++){
    $from=$monthStart->modify('+'.$i.' months');$to=min($from->modify('+1 month'),$periodTo);
    $series=adminOccupancySeries($metricBookings,$metricRooms,$from,$to,$now);$nights=array_sum(array_column($series,'occupied'));
    $capacity=count($series)*$totalRooms;$revenue=array_sum(array_column($series,'revenue'));$bookings=0;
    foreach($metricBookings as $booking)if(adminBookingEligible($booking,$now)&&$booking['check_in']>=$from->format('Y-m-d')&&$booking['check_in']<$to->format('Y-m-d'))$bookings++;
    $monthlyData[]=['monthKey'=>$from->format('Y-m'),'label'=>$from->format('M Y'),'rate'=>$capacity?round(100*$nights/$capacity,1):0,'bookings'=>$bookings,'revenue'=>$revenue,'nights'=>$nights];
    $totalMonthlyRevenue+=$revenue;$totalMonthlyBookings+=$bookings;$totalMonthlyNights+=$nights;$totalMonthlyCapacityNights+=$capacity;
}
$monthlyRates=array_column($monthlyData,'rate');$avgMonthlyOccupancy=$totalMonthlyCapacityNights?round(100*$totalMonthlyNights/$totalMonthlyCapacityNights,1):0;
$highestMonth=$lowestMonth=$bestRevMonth=null;
foreach($monthlyData as $month){if(!$highestMonth||$month['rate']>$highestMonth['rate'])$highestMonth=$month;if(!$lowestMonth||$month['rate']<$lowestMonth['rate'])$lowestMonth=$month;if(!$bestRevMonth||$month['revenue']>$bestRevMonth['revenue'])$bestRevMonth=$month;}
$roomTypesData=[];
foreach($metricRooms as $room){$type=$room['room_type'];$roomTypesData[$type]??=['room_type'=>$type,'total_rooms'=>0,'total_bookings'=>0,'total_revenue'=>0,'occupied_nights'=>0];$roomTypesData[$type]['total_rooms']++;}
foreach($periodSeries as $day)foreach($day['by_type'] as $type=>$count)$roomTypesData[$type]['occupied_nights']+=$count;
foreach($roomTypesData as $type=>&$row){
    $row['occupancy_rate']=$row['total_rooms']*$numDays?round(100*$row['occupied_nights']/($row['total_rooms']*$numDays),1):0;
    $typeRooms=array_values(array_filter($metricRooms,fn($room)=>$room['room_type']===$type));
    $series=adminOccupancySeries(array_values(array_filter($metricBookings,fn($b)=>in_array($b['room_id'],array_column($typeRooms,'id')))),$typeRooms,$periodFrom,$periodTo,$now);
    $row['total_revenue']=array_sum(array_column($series,'revenue'));
}
unset($row);$roomTypesData=array_values($roomTypesData);

// ---------------------------------------------------------
// 7. DYNAMIC OCCUPANCY INSIGHTS (CLEAN LIGHT ADMIN SYSTEM)
// ---------------------------------------------------------
$insights = [];

// Insight 1: Peak Occupancy
if ($peakDay && $peakRate > 0) {
    $insights[] = [
        'type' => 'peak',
        'title' => 'Peak Occupancy',
        'text' => "Highest occupancy in the selected period was <strong>{$peakRate}%</strong> on <strong>{$peakDateLabel}</strong> ({$peakOccupied} of {$totalRooms} rooms occupied)."
    ];
} else {
    $insights[] = [
        'type' => 'peak',
        'title' => 'Peak Occupancy',
        'text' => "No peak occupancy surges recorded in this window; room utilization remained open across available rooms."
    ];
}

// Insight 2: Period Trend Summary
$trendSentence = $hasPrevData ? "showing an improvement of <strong>{$trendDiff}%</strong> compared with the previous {$numDays} days" : "providing the baseline for active occupancy monitoring";
$insights[] = [
    'type' => 'trend',
    'title' => 'Trend Summary',
    'text' => "Average daily occupancy in the {$periodLabel} was <strong>{$avgOccupancy}%</strong>, {$trendSentence}."
];

// Insight 3: Revenue Efficiency (RevPAR)
$insights[] = [
    'type' => 'revenue',
    'title' => 'Revenue Efficiency',
    'text' => "RevPAR currently stands at <strong>₱" . number_format($revpar, 2) . "</strong> per available room night, with <strong>₱" . number_format($totalPeriodRevenue, 2) . "</strong> in room revenue in selected period."
];

// Insight 4: Weekday vs Weekend Pattern
if ($avgWeekend > $avgWeekday) {
    $ratio = ($avgWeekday > 0) ? round($avgWeekend / $avgWeekday, 1) . '×' : 'significantly';
    $insights[] = [
        'type' => 'pattern',
        'title' => 'Demand Distribution',
        'text' => "Weekend occupancy is currently <strong>{$ratio}</strong> higher than weekday occupancy (<strong>{$avgWeekend}%</strong> vs <strong>{$avgWeekday}%</strong>)."
    ];
} elseif ($avgWeekday > $avgWeekend) {
    $ratio = ($avgWeekend > 0) ? round($avgWeekday / $avgWeekend, 1) . '×' : 'significantly';
    $insights[] = [
        'type' => 'pattern',
        'title' => 'Demand Distribution',
        'text' => "Weekday occupancy is currently <strong>{$ratio}</strong> higher than weekend occupancy (<strong>{$avgWeekday}%</strong> vs <strong>{$avgWeekend}%</strong>)."
    ];
} else {
    $insights[] = [
        'type' => 'pattern',
        'title' => 'Demand Distribution',
        'text' => "Weekday and weekend occupancy were balanced at <strong>{$avgWeekday}%</strong> across the active period."
    ];
}

// Insight 5: Multi-Period Horizon Note (Honest low-data handling)
$activeMonthsCount = count(array_filter($monthlyData, fn($m) => $m['rate'] > 0 || $m['bookings'] > 0));
$insights[] = [
    'type' => 'stability',
    'title' => 'Operational Horizon',
    'text' => "Based on <strong>{$activeMonthsCount} active months</strong> of booking history. Seasonal patterns will become more reliable as more data is collected."
];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <?php require_once __DIR__ . '/../includes/favicon.php'; echo reservaFaviconLinks('../'); ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Occupancy Analytics - RESERVA Admin</title>
    <link rel="stylesheet" href="../assets/css/style.css?v=<?= time() ?>">
    <script src="../assets/vendor/chartjs/chart.umd.js"></script>
    <script src="../assets/js/admin-charts.js?v=3"></script>
    <style>
        /* =======================================================
           RESERVA OCCUPANCY PAGE - SISTER TO DATA ANALYTICS
           Unified Admin Surface Tokens & Spacing System
           ======================================================= */
        .occupancy-workspace {
            display: flex;
            flex-direction: column;
            gap: 24px;
            margin-bottom: 48px;
        }

        /* Top Header Row */
        .workspace-header-row {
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
            white-space: nowrap;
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

        /* 6-Card KPI Grid (Equal Height & Uniform Padding) */
        .kpi-grid-6 {
            display: grid;
            grid-template-columns: repeat(6, minmax(0, 1fr));
            gap: 16px;
        }
        @media (max-width: 1400px) {
            .kpi-grid-6 { grid-template-columns: repeat(3, minmax(0, 1fr)); }
        }
        @media (max-width: 768px) {
            .kpi-grid-6 { grid-template-columns: repeat(2, minmax(0, 1fr)); }
        }
        @media (max-width: 500px) {
            .kpi-grid-6 { grid-template-columns: 1fr; }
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
            transition: transform 0.2s ease, box-shadow 0.2s ease;
        }
        .kpi-card:hover {
            transform: translateY(-2px);
            box-shadow: var(--admin-shadow-hover, 0 8px 16px -2px rgba(0,0,0,0.05));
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
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }
        .kpi-icon-wrap {
            width: 32px;
            height: 32px;
            border-radius: 8px;
            display: flex;
            align-items: center;
            justify-content: center;
            flex-shrink: 0;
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
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }

        /* Card Headers */
        .card-header-bar {
            display: flex;
            align-items: center;
            justify-content: space-between;
            margin-bottom: 18px;
            flex-wrap: wrap;
            gap: 12px;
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
        .card-subtitle {
            font-size: 13px;
            color: var(--text-muted, #64748B);
            margin-top: 2px;
        }

        /* Trend Badges */
        .trend-badge {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 4px 10px;
            border-radius: 20px;
            font-size: 12px;
            font-weight: 600;
        }
        .trend-positive {
            background: rgba(16, 185, 129, 0.1);
            color: #10B981;
            border: 1px solid rgba(16, 185, 129, 0.2);
        }
        .trend-negative {
            background: rgba(239, 68, 68, 0.1);
            color: #EF4444;
            border: 1px solid rgba(239, 68, 68, 0.2);
        }
        .trend-neutral {
            background: var(--admin-surface-subtle, #F1F5F9);
            color: var(--text-muted, #64748B);
            border: 1px solid var(--admin-border, #E2E8F0);
        }

        /* Chart Wrappers */
        .chart-wrapper {
            position: relative;
            height: 320px;
            width: 100%;
        }

        /* Monthly Summary Metrics Strip */
        .monthly-metrics-strip {
            display: grid;
            grid-template-columns: repeat(7, 1fr);
            gap: 10px;
            margin-bottom: 20px;
        }
        @media (max-width: 1400px) {
            .monthly-metrics-strip { grid-template-columns: repeat(4, 1fr); }
        }
        @media (max-width: 850px) {
            .monthly-metrics-strip { grid-template-columns: repeat(2, 1fr); }
        }
        .metric-chip {
            background: var(--admin-surface-subtle, #F8FAFC);
            border: 1px solid var(--admin-border, #E2E8F0);
            border-radius: 12px;
            padding: 10px 14px;
            display: flex;
            flex-direction: column;
        }
        .metric-chip span:first-child {
            font-size: 12px;
            color: var(--text-muted, #64748B);
            text-transform: uppercase;
            letter-spacing: 0.5px;
            margin-bottom: 4px;
        }
        .metric-chip span:last-child {
            font-size: 15px;
            font-weight: 700;
            color: var(--text-primary, #0F172A);
            font-family: 'Outfit', sans-serif;
        }

        /* 2-Column Supporting Views Grid */
        .supporting-grid {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 20px;
        }
        @media (max-width: 992px) {
            .supporting-grid { grid-template-columns: 1fr; }
        }

        /* Room Type Rows */
        .room-type-item {
            display: flex;
            flex-direction: column;
            gap: 6px;
            padding: 12px 14px;
            background: var(--admin-surface-subtle, #F8FAFC);
            border: 1px solid var(--admin-border, #E2E8F0);
            border-radius: 12px;
        }
        .room-type-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            font-size: 13px;
        }
        .room-type-bar-bg {
            background: var(--admin-border, #E2E8F0);
            height: 8px;
            border-radius: 6px;
            overflow: hidden;
            width: 100%;
        }
        .room-type-bar-fill {
            height: 100%;
            border-radius: 6px;
            transition: width 0.5s ease;
        }

        /* Weekday vs Weekend Comparison */
        .day-compare-grid {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 14px;
            margin-bottom: 16px;
        }
        .day-compare-box {
            padding: 16px;
            border-radius: 14px;
            background: var(--admin-surface-subtle, #F8FAFC);
            border: 1px solid var(--admin-border, #E2E8F0);
            text-align: center;
        }
        .day-compare-title {
            font-size: 12px;
            color: var(--text-muted, #64748B);
            text-transform: uppercase;
            letter-spacing: 0.5px;
            margin-bottom: 6px;
            font-weight: 600;
        }
        .day-compare-val {
            font-size: 30px;
            font-weight: 700;
            font-family: 'Outfit', sans-serif;
            color: var(--text-primary, #0F172A);
            margin-bottom: 4px;
        }
        .day-compare-sub {
            font-size: 12px;
            color: var(--text-muted, #94A3B8);
        }

        /* Clean Light Occupancy Insights */
        .insights-grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 14px;
        }
        @media (max-width: 900px) {
            .insights-grid { grid-template-columns: 1fr; }
        }
        .insight-card {
            display: flex;
            align-items: flex-start;
            gap: 12px;
            padding: 14px 16px;
            border-radius: 14px;
            background: var(--admin-surface-subtle, #F8FAFC);
            border: 1px solid var(--admin-border, #E2E8F0);
            transition: transform 0.2s ease, border-color 0.2s ease;
        }
        .insight-card:hover {
            transform: translateY(-1px);
            border-color: #CBD5E1;
        }
        .insight-icon {
            width: 32px;
            height: 32px;
            border-radius: 8px;
            display: flex;
            align-items: center;
            justify-content: center;
            flex-shrink: 0;
        }
        .insight-content {
            font-size: 13px;
            color: var(--text-primary, #1E293B);
            line-height: 1.5;
        }
        .insight-title {
            font-size: 12px;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            font-weight: 700;
            color: var(--text-muted, #64748B);
            margin-bottom: 3px;
        }

        /* Daily Breakdown Table Styling */
        .table-controls {
            display: flex;
            align-items: center;
            gap: 10px;
            flex-wrap: wrap;
        }
        .table-search-input {
            padding: 8px 12px;
            border-radius: 10px;
            border: 1px solid var(--admin-border, #E2E8F0);
            background: var(--admin-surface, #FFFFFF);
            color: var(--text-primary, #0F172A);
            font-size: 13px;
            outline: none;
            transition: border-color 0.2s ease;
        }
        .table-search-input:focus {
            border-color: #3B82F6;
        }
        .btn-table-action {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 8px 14px;
            border-radius: 10px;
            border: 1px solid var(--admin-border, #E2E8F0);
            background: var(--admin-surface, #FFFFFF);
            color: var(--text-primary, #0F172A);
            font-size: 13px;
            font-weight: 600;
            cursor: pointer;
            transition: all 0.2s ease;
            text-decoration: none;
        }
        .btn-table-action:hover {
            background: var(--admin-surface-subtle, #F8FAFC);
            border-color: #CBD5E1;
        }
        .table-container {
            overflow-x: auto;
            max-height: 480px;
            overflow-y: auto;
            border: 1px solid var(--admin-border, #E2E8F0);
            border-radius: 14px;
        }
        .occ-table {
            width: 100%;
            border-collapse: separate;
            border-spacing: 0;
            text-align: left;
        }
        .occ-table thead th {
            position: sticky;
            top: 0;
            background: var(--admin-surface, #FFFFFF);
            z-index: 5;
            padding: 12px 16px;
            font-size: 12px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            color: var(--text-muted, #64748B);
            border-bottom: 1px solid var(--admin-border, #E2E8F0);
            cursor: pointer;
            user-select: none;
            white-space: nowrap;
        }
        .occ-table thead th:hover {
            color: var(--text-primary, #0F172A);
        }
        .occ-table tbody tr {
            transition: background 0.15s ease;
        }
        .occ-table tbody tr:nth-child(even) {
            background: var(--admin-surface-subtle, #F8FAFC);
        }
        .occ-table tbody tr:hover {
            background: #F1F5F9;
        }
        [data-theme="dark"] .occ-table tbody tr:hover {
            background: #1E293B;
        }
        .occ-table td {
            padding: 12px 16px;
            font-size: 13px;
            color: var(--text-primary, #0F172A);
            border-bottom: 1px solid var(--admin-border-subtle, #F1F5F9);
            white-space: nowrap;
        }
        /* Scale Toggle Group */
        .scale-toggle-group {
            display: inline-flex;
            align-items: center;
            background: var(--admin-surface-subtle, #F1F5F9);
            border: 1px solid var(--admin-border, #E2E8F0);
            border-radius: 8px;
            padding: 2px;
            gap: 2px;
        }
        .btn-scale-toggle {
            border: none;
            background: transparent;
            padding: 4px 10px;
            border-radius: 6px;
            font-size: 12px;
            font-weight: 600;
            color: var(--text-muted, #64748B);
            cursor: pointer;
            transition: all 0.15s ease;
        }
        .btn-scale-toggle.active {
            background: var(--admin-surface, #FFFFFF);
            color: var(--text-primary, #0F172A);
            box-shadow: 0 1px 3px rgba(0,0,0,0.06);
        }
        [data-theme="dark"] .btn-scale-toggle.active {
            background: #334155;
            color: #F8FAFC;
        }

        /* Demand Status Threshold Tooltip Icon */
        .threshold-help {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            width: 15px;
            height: 15px;
            border-radius: 50%;
            background: var(--admin-border, #E2E8F0);
            color: var(--text-muted, #64748B);
            font-size: 12px;
            font-weight: 700;
            margin-left: 4px;
            cursor: help;
        }
        [data-theme="dark"] .threshold-help {
            background: #334155;
            color: #94A3B8;
        }

        /* Demand Status Badges */
        .demand-badge {
            display: inline-flex;
            align-items: center;
            padding: 3px 8px;
            border-radius: 6px;
            font-size: 12px;
            font-weight: 600;
            position: static !important;
            white-space: nowrap;
        }
        .demand-veryhigh { background: rgba(190, 24, 93, 0.12); color: #BE185D; }
        .demand-high { background: rgba(124, 58, 237, 0.1); color: #7C3AED; }
        .demand-moderate { background: rgba(16, 185, 129, 0.1); color: #10B981; }
        .demand-low { background: rgba(245, 158, 11, 0.1); color: #D97706; }
        .demand-vacant { background: rgba(148, 163, 184, 0.15); color: #64748B; }
    </style>
</head>
<body class="insights-page admin-chart-page">
<div class="admin-layout">
    <?php include 'sidebar.php'; ?>
    <link rel="stylesheet" href="../assets/css/insights.css?v=1">
    <link rel="stylesheet" href="../assets/css/admin-charts.css?v=1">
    <main class="admin-content insights-content" id="admin-main" tabindex="-1">
        
        <!-- Floating Greeting Header -->
        <div class="admin-topbar-floating">
            <div class="greeting-box">
                <div class="text-muted">Welcome back, 👋</div>
                <div class="admin-name"><?= htmlspecialchars($_SESSION['name'] ?? 'Administrator') ?>!</div>
            </div>
            <?php include '../includes/notifications_dropdown.php'; ?>
        </div>

        <div class="occupancy-workspace">
            
            <!-- A. Page Header & Segmented Time Filter -->
            <div class="workspace-header-row">
                <div class="page-header" style="margin: 0;">
                    <div>
                        <div class="admin-eyebrow">INSIGHTS & REPORTS</div>
                        <h1 class="icon-heading" style="margin: 0 0 4px 0;">
                            <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                <path d="M3 9l9-7 9 7v11a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/>
                                <polyline points="9 22 9 12 15 12 15 22"/>
                            </svg>
                            Occupancy Analytics
                        </h1>
                        <p style="margin: 0; color: var(--text-muted); font-size: 14px;">Actual in-house status and overnight room-night performance · <?= htmlspecialchars($periodDateLabel) ?></p>
                    </div>
                </div>
                
                <div class="time-filter">
                    <a href="?period=today" class="<?= isPeriodActive('today') ?>">Today</a>
                    <a href="?period=7days" class="<?= isPeriodActive('7days') ?>">7 Days</a>
                    <a href="?period=30days" class="<?= isPeriodActive('30days') ?>">30 Days</a>
                    <a href="?period=6months" class="<?= isPeriodActive('6months') ?>">6 Months</a>
                    <a href="?period=12months" class="<?= isPeriodActive('12months') ?>">12 Months</a>
                </div>
            </div>

            <!-- B. Occupancy KPI Summary (Standardized 6 Primary Cards) -->
            <div class="kpi-grid-6">
                
                <!-- 1. Current Occupancy -->
                <div data-admin-enter class="kpi-card">
                    <div class="kpi-header">
                        <span class="kpi-title" title="Current Occupancy">Current Occupancy</span>
                        <div class="kpi-icon-wrap" style="background: rgba(16, 185, 129, 0.1); color: #10B981;">
                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M22 12h-4l-3 9L9 3l-3 9H2"/></svg>
                        </div>
                    </div>
                    <div>
                        <div class="kpi-value"><span data-admin-count="<?= (float) ($todayRate) ?>" data-admin-format="percent" data-admin-decimals="<?= strlen(explode('.', (string) ($todayRate))[1] ?? '') ?>" data-admin-suffix="%"><?= $todayRate ?>%</span></div>
                        <div class="kpi-subtitle"><?= $todayOccupied ?> of <?= $totalRooms ?> rooms in house</div>
                    </div>
                </div>

                <!-- 2. Highest Occupancy -->
                <div data-admin-enter class="kpi-card">
                    <div class="kpi-header">
                        <span class="kpi-title" title="Highest Occupancy">Highest Occupancy</span>
                        <div class="kpi-icon-wrap" style="background: rgba(245, 158, 11, 0.1); color: #F59E0B;">
                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="23 6 13.5 15.5 8.5 10.5 1 18"/><polyline points="17 6 23 6 23 12"/></svg>
                        </div>
                    </div>
                    <div>
                        <div class="kpi-value" style="color: #D97706;"><span data-admin-count="<?= (float) ($peakRate) ?>" data-admin-format="percent" data-admin-decimals="<?= strlen(explode('.', (string) ($peakRate))[1] ?? '') ?>" data-admin-suffix="%"><?= $peakRate ?>%</span></div>
                        <div class="kpi-subtitle"><?= $peakDay ? 'Peak on ' . $peakDay['label'] : 'No peak data' ?></div>
                    </div>
                </div>

                <!-- 3. Average Occupancy -->
                <div data-admin-enter class="kpi-card">
                    <div class="kpi-header">
                        <span class="kpi-title" title="Average Occupancy">Average Occupancy</span>
                        <div class="kpi-icon-wrap" style="background: rgba(59, 130, 246, 0.1); color: #3B82F6;">
                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="3" width="18" height="18" rx="2"/><line x1="3" y1="9" x2="21" y2="9"/><line x1="9" y1="21" x2="9" y2="9"/></svg>
                        </div>
                    </div>
                    <div>
                        <div class="kpi-value"><span data-admin-count="<?= (float) ($avgOccupancy) ?>" data-admin-format="percent" data-admin-decimals="<?= strlen(explode('.', (string) ($avgOccupancy))[1] ?? '') ?>" data-admin-suffix="%"><?= $avgOccupancy ?>%</span></div>
                        <div class="kpi-subtitle">Across <?= htmlspecialchars($periodLabel) ?></div>
                    </div>
                </div>

                <!-- 4. Rooms Occupied Today -->
                <div data-admin-enter class="kpi-card">
                    <div class="kpi-header">
                        <span class="kpi-title" title="Rooms Occupied Today">Rooms Occupied</span>
                        <div class="kpi-icon-wrap" style="background: rgba(124, 58, 237, 0.1); color: #7C3AED;">
                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>
                        </div>
                    </div>
                    <div>
                        <div class="kpi-value"><span data-admin-count="<?= (float) ($todayOccupied) ?>" data-admin-format="number" data-admin-decimals="<?= strlen(explode('.', (string) ($todayOccupied))[1] ?? '') ?>"><?= $todayOccupied ?></span></div>
                        <div class="kpi-subtitle">Currently checked in</div>
                    </div>
                </div>

                <!-- 5. Available now Today -->
                <div data-admin-enter class="kpi-card">
                    <div class="kpi-header">
                        <span class="kpi-title" title="Available now Today">Available now</span>
                        <div class="kpi-icon-wrap" style="background: rgba(13, 148, 136, 0.1); color: #0D9488;">
                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/></svg>
                        </div>
                    </div>
                    <div>
                        <div class="kpi-value"><span data-admin-count="<?= (float) ($todayAvailable) ?>" data-admin-format="number" data-admin-decimals="<?= strlen(explode('.', (string) ($todayAvailable))[1] ?? '') ?>"><?= $todayAvailable ?></span></div>
                        <div class="kpi-subtitle">Clean, unoccupied and not held</div>
                    </div>
                </div>

                <!-- 6. RevPAR (Revenue Per Available Room) -->
                <div data-admin-enter class="kpi-card">
                    <div class="kpi-header">
                        <span class="kpi-title" title="Revenue Per Available Room">RevPAR</span>
                        <div class="kpi-icon-wrap" style="background: rgba(99, 102, 241, 0.1); color: #6366F1;">
                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M7 21V4h6a5 5 0 0 1 0 10H7"/><line x1="4" y1="7" x2="17" y2="7"/><line x1="4" y1="11" x2="17" y2="11"/></svg>
                        </div>
                    </div>
                    <div>
                        <div class="kpi-value"><span data-admin-count="<?= (float) ($revpar) ?>" data-admin-format="currency" data-admin-decimals="2" data-admin-prefix="₱" data-admin-grouping="true">₱<?= number_format($revpar, 2) ?></span></div>
                        <div class="kpi-subtitle">Per available room night</div>
                    </div>
                </div>

            </div>

            <?php [$shortFrom,$shortTo]=[$periodFrom,$periodTo]; stayInsightsPanel($pdo,$shortFrom,$shortTo); ?>

            <!-- C. Daily Occupancy Trend Chart Card -->
            <div data-admin-enter class="saas-card">
                <div class="card-header-bar">
                    <div>
                        <h2 class="card-title">
                            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="#7C3AED" stroke-width="2"><path d="M22 12h-4l-3 9L9 3l-3 9H2"/></svg>
                            Daily Occupancy Trend
                        </h2>
                        <div class="card-subtitle">Actual overnight room nights · <?= htmlspecialchars($dailyWindowLabel) ?> · Short stays are separate</div>
                    </div>
                    <div style="display: flex; align-items: center; gap: 10px;">
                        <span class="trend-badge <?= $trendBadgeClass ?>"><?= $trendBadgeText ?></span>
                        <span style="font-size: 13px; color: var(--text-muted); font-weight: 500;"><?= htmlspecialchars($dailyWindowLabel) ?></span>
                    </div>
                </div>
                
                <div class="chart-wrapper">
                    <canvas id="dailyOccupancyChart"></canvas>
                </div>
            </div>

            <!-- D. Monthly Occupancy Trend Chart Card -->
            <div data-admin-enter class="saas-card">
                <div class="card-header-bar">
                    <div>
                        <h2 class="card-title">
                            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="#3B82F6" stroke-width="2"><rect x="3" y="4" width="18" height="18" rx="2" ry="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg>
                            Monthly Occupancy Overview
                        </h2>
                        <div class="card-subtitle">Aggregated room night utilization, volume, and total room revenue</div>
                    </div>
                    <div style="display: flex; align-items: center; gap: 8px;">
                        <div class="scale-toggle-group">
                            <button type="button" class="btn-scale-toggle active" id="btnScaleAuto" aria-pressed="true" onclick="setMonthlyScale('auto')">Auto Scale</button>
                            <button type="button" class="btn-scale-toggle" id="btnScaleFixed" aria-pressed="false" onclick="setMonthlyScale('fixed')">0–100%</button>
                        </div>
                        <span class="trend-badge trend-neutral"><?= count($monthlyData) ?> Months Window</span>
                    </div>
                </div>

                <!-- Monthly Summary Metrics Strip -->
                <div class="monthly-metrics-strip">
                    <div class="metric-chip">
                        <span>Highest Month</span>
                        <span style="color: #D97706;"><?= $highestMonth ? $highestMonth['label'] . ' (' . $highestMonth['rate'] . '%)' : '—' ?></span>
                    </div>
                    <div class="metric-chip">
                        <span>Avg Monthly Occ</span>
                        <span><span data-admin-count="<?= (float) ($avgMonthlyOccupancy) ?>" data-admin-format="percent" data-admin-decimals="<?= strlen(explode('.', (string) ($avgMonthlyOccupancy))[1] ?? '') ?>" data-admin-suffix="%"><?= $avgMonthlyOccupancy ?>%</span></span>
                    </div>
                    <div class="metric-chip">
                        <span>Lowest Month</span>
                        <span><?= $lowestMonth ? $lowestMonth['label'] . ' (' . $lowestMonth['rate'] . '%)' : '—' ?></span>
                    </div>
                    <div class="metric-chip">
                        <span>Total Bookings</span>
                        <span><span data-admin-count="<?= (float) ($totalMonthlyBookings) ?>" data-admin-format="number" data-admin-decimals="0" data-admin-grouping="true"><?= number_format($totalMonthlyBookings) ?></span></span>
                    </div>
                    <div class="metric-chip">
                        <span>Occupied Nights</span>
                        <span><span data-admin-count="<?= (float) ($totalMonthlyNights) ?>" data-admin-format="number" data-admin-decimals="0" data-admin-grouping="true"><?= number_format($totalMonthlyNights) ?></span> nights</span>
                    </div>
                    <div class="metric-chip">
                        <span>Available Nights</span>
                        <span><span data-admin-count="<?= (float) ($totalMonthlyCapacityNights) ?>" data-admin-format="number" data-admin-decimals="0" data-admin-grouping="true"><?= number_format($totalMonthlyCapacityNights) ?></span> nights</span>
                    </div>
                    <div class="metric-chip">
                        <span>Room revenue</span>
                        <span style="color: #10B981;"><span data-admin-count="<?= (float) ($totalMonthlyRevenue) ?>" data-admin-format="currency" data-admin-decimals="0" data-admin-prefix="₱" data-admin-grouping="true">₱<?= number_format($totalMonthlyRevenue, 0) ?></span></span>
                    </div>
                </div>

                <div class="chart-wrapper" style="height: 280px;">
                    <canvas id="monthlyOccupancyChart"></canvas>
                </div>
            </div>

            <!-- G. Supporting Views (2-Column Grid) -->
            <div class="supporting-grid">
                
                <!-- View 1: Occupancy by Room Type -->
                <div data-admin-enter class="saas-card">
                    <div class="card-header-bar">
                        <h2 class="card-title">
                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="#10B981" stroke-width="2"><path d="M3 9l9-7 9 7v11a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/><polyline points="9 22 9 12 15 12 15 22"/></svg>
                            Occupancy by Room Type
                        </h2>
                        <span class="trend-badge trend-neutral"><?= count($roomTypesData) ?> Categories</span>
                    </div>
                    <div style="display: flex; flex-direction: column; gap: 12px; margin-top: 4px;">
                        <?php 
                        $typeColors = ['#3B82F6', '#10B981', '#8B5CF6'];
                        foreach ($roomTypesData as $idx => $rt): 
                            $accent = $typeColors[$idx % count($typeColors)];
                        ?>
                            <div class="room-type-item">
                                <div class="room-type-header">
                                    <span style="font-weight: 600; color: var(--text-primary); display: flex; align-items: center; gap: 6px;">
                                        <span style="width: 8px; height: 8px; border-radius: 50%; background: <?= $accent ?>;"></span>
                                        <?= htmlspecialchars($rt['room_type']) ?>
                                    </span>
                                    <span style="color: var(--text-muted); font-size: 12px;">
                                        <strong><?= $rt['occupied_nights'] ?></strong> nights &bull; <strong><?= $rt['occupancy_rate'] ?>%</strong> utilization
                                    </span>
                                </div>
                                <div class="room-type-bar-bg">
                                    <div class="room-type-bar-fill" style="width: <?= min(100, $rt['occupancy_rate']) ?>%; background: <?= $accent ?>;"></div>
                                </div>
                                <div style="display: flex; justify-content: space-between; font-size: 12px; color: var(--text-muted);">
                                    <span><?= $rt['total_rooms'] ?> units in hotel</span>
                                    <span>₱<?= number_format($rt['total_revenue'], 2) ?> revenue</span>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>

                <!-- View 2: Weekday vs Weekend Occupancy Pattern -->
                <div data-admin-enter class="saas-card">
                    <div class="card-header-bar">
                        <h2 class="card-title">
                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="#F59E0B" stroke-width="2"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>
                            Weekday vs Weekend Pattern
                        </h2>
                        <span class="trend-badge trend-neutral">Stay Pattern</span>
                    </div>
                    
                    <div class="day-compare-grid">
                        <div class="day-compare-box">
                            <div class="day-compare-title">Weekday Occupancy</div>
                            <div class="day-compare-val" style="color: #3B82F6;"><?= $avgWeekday ?>%</div>
                            <div class="day-compare-sub">Monday – Friday average</div>
                        </div>
                        <div class="day-compare-box">
                            <div class="day-compare-title">Weekend Occupancy</div>
                            <div class="day-compare-val" style="color: #F59E0B;"><?= $avgWeekend ?>%</div>
                            <div class="day-compare-sub">Saturday – Sunday average</div>
                        </div>
                    </div>

                    <div style="font-size: 13px; color: var(--text-muted); line-height: 1.5; padding: 12px 14px; border-radius: 12px; background: rgba(59, 130, 246, 0.05); border: 1px solid rgba(59, 130, 246, 0.15);">
                        <strong>Operational Takeaway:</strong> 
                        <?php if ($avgWeekend > $avgWeekday): ?>
                            Weekend occupancy is currently <strong><?= ($avgWeekday > 0) ? round($avgWeekend / $avgWeekday, 1) . '×' : 'significantly' ?></strong> higher than weekday occupancy.
                        <?php elseif ($avgWeekday > $avgWeekend): ?>
                            Weekday occupancy is currently <strong><?= ($avgWeekend > 0) ? round($avgWeekday / $avgWeekend, 1) . '×' : 'significantly' ?></strong> higher than weekend occupancy.
                        <?php else: ?>
                            Occupancy rates are evenly distributed between weekdays and weekends across the active period.
                        <?php endif; ?>
                    </div>
                </div>

            </div>

            <!-- E. Occupancy Insights (Clean Light Admin Card) -->
            <div data-admin-enter class="saas-card">
                <div class="card-header-bar">
                    <div>
                        <h2 class="card-title">
                            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="#7C3AED" stroke-width="2"><circle cx="12" cy="12" r="10"/><line x1="12" y1="16" x2="12" y2="12"/><line x1="12" y1="8" x2="12.01" y2="8"/></svg>
                            Occupancy Insights
                        </h2>
                        <div class="card-subtitle">Key operational takeaways and room utilization highlights</div>
                    </div>
                    <span class="trend-badge trend-neutral">Operational Intelligence</span>
                </div>

                <div class="insights-grid">
                    <?php 
                    $insightIconMap = [
                        'peak' => ['bg' => 'rgba(245, 158, 11, 0.1)', 'color' => '#F59E0B', 'svg' => '<polyline points="23 6 13.5 15.5 8.5 10.5 1 18"/>'],
                        'trend' => ['bg' => 'rgba(59, 130, 246, 0.1)', 'color' => '#3B82F6', 'svg' => '<circle cx="12" cy="12" r="10"/><path d="M12 6v6l4 2"/>'],
                        'revenue' => ['bg' => 'rgba(16, 185, 129, 0.1)', 'color' => '#10B981', 'svg' => '<path d="M12 2v20M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"/>'],
                        'pattern' => ['bg' => 'rgba(124, 58, 237, 0.1)', 'color' => '#7C3AED', 'svg' => '<rect x="3" y="4" width="18" height="18" rx="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/>'],
                        'stability' => ['bg' => 'rgba(148, 163, 184, 0.1)', 'color' => '#64748B', 'svg' => '<circle cx="12" cy="12" r="10"/><line x1="12" y1="16" x2="12" y2="12"/>']
                    ];
                    foreach ($insights as $item): 
                        $cfg = $insightIconMap[$item['type']] ?? $insightIconMap['stability'];
                    ?>
                        <div class="insight-card">
                            <div class="insight-icon" style="background: <?= $cfg['bg'] ?>; color: <?= $cfg['color'] ?>;">
                                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><?= $cfg['svg'] ?></svg>
                            </div>
                            <div class="insight-content">
                                <div class="insight-title"><?= htmlspecialchars($item['title']) ?></div>
                                <div><?= $item['text'] ?></div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>

            <!-- F. Daily Breakdown Table Card -->
            <div data-admin-enter class="saas-card">
                <div class="card-header-bar">
                    <div>
                        <h2 class="card-title">
                            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="#0F172A" stroke-width="2"><line x1="8" y1="6" x2="21" y2="6"/><line x1="8" y1="12" x2="21" y2="12"/><line x1="8" y1="18" x2="21" y2="18"/><line x1="3" y1="6" x2="3.01" y2="6"/><line x1="3" y1="12" x2="3.01" y2="12"/><line x1="3" y1="18" x2="3.01" y2="18"/></svg>
                            Daily Breakdown
                        </h2>
                        <div class="card-subtitle">
                            Granular day-by-day room inventory, occupancy rates, and revenue generation &bull; 
                            <span style="font-size: 12px; opacity: 0.85;">Thresholds: Low &lt;20% &bull; Moderate 20–49% &bull; High 50–79% &bull; Very High 80%+</span>
                        </div>
                    </div>
                    
                    <div class="table-controls">
                        <input type="text" id="tableSearch" class="table-search-input" placeholder="Search by date (e.g. Sep 21)...">
                        <button type="button" id="exportBtn" class="btn-table-action" onclick="exportTableToCSV('reserva_occupancy_<?= $period ?>.csv')">
                            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
                            Export CSV
                        </button>
                    </div>
                </div>

                <div class="table-container">
                    <table class="occ-table" id="breakdownTable">
                        <thead>
                            <tr>
                                <th onclick="sortTable(0, 'string')">Date &amp; Day <span class="sort-icon">&updownarrow;</span></th>
                                <th onclick="sortTable(1, 'number')" style="text-align: center;">Rooms (Occ / Avail) <span class="sort-icon">&updownarrow;</span></th>
                                <th onclick="sortTable(2, 'number')">Occupancy % <span class="sort-icon">&updownarrow;</span></th>
                                <th onclick="sortTable(3, 'currency')" style="text-align: right;">Room revenue <span class="sort-icon">&updownarrow;</span></th>
                                <th onclick="sortTable(4, 'currency')" style="text-align: right;">RevPAR <span class="sort-icon">&updownarrow;</span></th>
                                <th style="text-align: center;">
                                    Demand Status 
                                    <span class="threshold-help" title="Demand Thresholds:&#10;• Vacant: 0%&#10;• Low: 1–19%&#10;• Moderate: 20–49%&#10;• High: 50–79%&#10;• Very High: 80%+">ⓘ</span>
                                </th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach (array_reverse($occupancyData) as $row): 
                                $rRate = $row['rate'];
                                if ($rRate >= 80) {
                                    $sClass = 'demand-veryhigh'; $sLabel = 'Very High';
                                } elseif ($rRate >= 50) {
                                    $sClass = 'demand-high'; $sLabel = 'High Demand';
                                } elseif ($rRate >= 20) {
                                    $sClass = 'demand-moderate'; $sLabel = 'Moderate';
                                } elseif ($rRate > 0) {
                                    $sClass = 'demand-low'; $sLabel = 'Low Demand';
                                } else {
                                    $sClass = 'demand-vacant'; $sLabel = 'Vacant';
                                }
                            ?>
                            <tr>
                                <td>
                                    <strong style="color: var(--text-primary);"><?= $row['fullDate'] ?></strong>
                                    <span style="display: inline-block; padding: 2px 6px; border-radius: 4px; font-size: 12px; background: var(--admin-surface-subtle); color: var(--text-muted); margin-left: 6px;"><?= $row['day'] ?></span>
                                </td>
                                <td style="text-align: center;" data-sort="<?= $row['occupied'] ?>">
                                    <strong style="color: var(--text-primary);"><?= $row['occupied'] ?></strong>
                                    <span style="color: var(--text-muted);">/ <?= $row['available'] ?></span>
                                </td>
                                <td data-sort="<?= $rRate ?>">
                                    <div style="display: flex; align-items: center; gap: 10px;">
                                        <div style="background: var(--admin-border, #E2E8F0); width: 80px; height: 6px; border-radius: 4px; overflow: hidden;">
                                            <div style="width: <?= min(100, $rRate) ?>%; height: 100%; background: <?= $rRate >= 50 ? '#7C3AED' : ($rRate >= 20 ? '#10B981' : '#F59E0B') ?>; border-radius: 4px;"></div>
                                        </div>
                                        <span style="font-weight: 600; min-width: 44px;"><?= number_format($rRate, 1) ?>%</span>
                                    </div>
                                </td>
                                <td style="text-align: right; font-weight: 600;" data-sort="<?= $row['revenue'] ?>">
                                    ₱<?= number_format($row['revenue'], 2) ?>
                                </td>
                                <td style="text-align: right; font-weight: 600; color: var(--text-muted);" data-sort="<?= $row['revpar'] ?>">
                                    ₱<?= number_format($row['revpar'], 2) ?>
                                </td>
                                <td style="text-align: center;">
                                    <span class="demand-badge <?= $sClass ?>"><?= $sLabel ?></span>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>

        </div>
    </main>
</div>

<script>
// ---------------------------------------------------------
// Shared presentation; all occupancy and revenue calculations remain server-side.
const rawDailyData = <?= json_encode($occupancyData) ?>;
const rawMonthlyData = <?= json_encode($monthlyData) ?>;
const monthlyRates = rawMonthlyData.map(d => d.rate);
const autoMonthlyMax = Math.min(100, Math.max(20, Math.ceil((Math.max(...monthlyRates, 0) * 1.35) / 5) * 5));
window.dailyChartInstance = ReservaCharts.area('dailyOccupancyChart', {
    title: 'Daily occupancy rate', labels: rawDailyData.map(d => d.label), values: rawDailyData.map(d => d.rate),
    format: 'percent', unit: 'Occupancy',
    tooltipTitle: i => rawDailyData[i].fullDate + ' (' + rawDailyData[i].day + ')',
    tooltipRows: i => {
        const d = rawDailyData[i];
        return [d.rate + '% occupancy', d.occupied + ' occupied / ' + d.available + ' available rooms',
            ReservaCharts.money(d.revenue) + ' daily revenue', ReservaCharts.money(d.revpar) + ' RevPAR'];
    },
    tableColumns: ['Date', 'Occupancy', 'Occupied rooms', 'Available rooms', 'Room revenue', 'RevPAR'],
    tableRows: rawDailyData.map(d => [d.fullDate, d.rate + '%', d.occupied, d.available, ReservaCharts.money(d.revenue), ReservaCharts.money(d.revpar)])
});
window.monthlyChartInstance = ReservaCharts.bars('monthlyOccupancyChart', {
    title: 'Monthly occupancy rate', labels: rawMonthlyData.map(d => d.label), values: monthlyRates,
    emptyMessage: 'No occupied room nights in this window.',
    format: 'percent', unit: 'Occupancy', max: autoMonthlyMax,
    tooltipRows: i => {
        const d = rawMonthlyData[i];
        return [d.rate + '% occupancy', d.bookings + ' bookings', d.nights + ' occupied nights', ReservaCharts.money(d.revenue) + ' revenue'];
    },
    tableColumns: ['Month', 'Occupancy', 'Bookings', 'Occupied nights', 'Revenue'],
    tableRows: rawMonthlyData.map(d => [d.label, d.rate + '%', d.bookings, d.nights, ReservaCharts.money(d.revenue)])
});

function setMonthlyScale(mode) {
    const btnAuto = document.getElementById('btnScaleAuto');
    const btnFixed = document.getElementById('btnScaleFixed');
    if (!window.monthlyChartInstance) return;
    
    if (mode === 'auto') {
        window.monthlyChartInstance.options.scales.y.max = autoMonthlyMax;
        if (btnAuto) btnAuto.classList.add('active');
        if (btnFixed) btnFixed.classList.remove('active');
    } else {
        window.monthlyChartInstance.options.scales.y.max = 100;
        if (btnFixed) btnFixed.classList.add('active');
        if (btnAuto) btnAuto.classList.remove('active');
    }
    btnAuto?.setAttribute('aria-pressed', String(mode === 'auto'));
    btnFixed?.setAttribute('aria-pressed', String(mode !== 'auto'));
    window.monthlyChartInstance.update('none');
}

// ---------------------------------------------------------
// TABLE SEARCH FILTER
// ---------------------------------------------------------
document.getElementById('tableSearch').addEventListener('input', function() {
    const q = this.value.toLowerCase().trim();
    const rows = document.querySelectorAll('#breakdownTable tbody tr');
    rows.forEach(r => {
        const text = r.textContent.toLowerCase();
        r.style.display = text.includes(q) ? '' : 'none';
    });
});

// ---------------------------------------------------------
// TABLE COLUMN SORTING
// ---------------------------------------------------------
let sortDirections = {};
function sortTable(colIndex, type) {
    const table = document.getElementById('breakdownTable');
    const tbody = table.querySelector('tbody');
    const rows = Array.from(tbody.querySelectorAll('tr'));
    
    const isAsc = !sortDirections[colIndex];
    sortDirections[colIndex] = isAsc;
    
    rows.sort((a, b) => {
        let valA, valB;
        if (type === 'number' || type === 'currency') {
            valA = parseFloat(a.children[colIndex].getAttribute('data-sort') || a.children[colIndex].innerText.replace(/[^0-9.-]+/g, '')) || 0;
            valB = parseFloat(b.children[colIndex].getAttribute('data-sort') || b.children[colIndex].innerText.replace(/[^0-9.-]+/g, '')) || 0;
        } else {
            valA = a.children[colIndex].innerText.trim();
            valB = b.children[colIndex].innerText.trim();
        }
        
        if (valA < valB) return isAsc ? -1 : 1;
        if (valA > valB) return isAsc ? 1 : -1;
        return 0;
    });
    
    rows.forEach(r => tbody.appendChild(r));
}

// ---------------------------------------------------------
// EXPORT TABLE TO CSV
// ---------------------------------------------------------
function exportTableToCSV(filename) {
    const rows = document.querySelectorAll('#breakdownTable tr');
    let csv = [];
    rows.forEach(r => {
        const cols = r.querySelectorAll('th, td');
        let rowData = [];
        cols.forEach(c => {
            let text = c.innerText.replace(/\n/g, ' ').replace(/"/g, '""').trim();
            rowData.push('"' + text + '"');
        });
        csv.push(rowData.join(','));
    });
    
    const blob = new Blob([csv.join('\n')], { type: 'text/csv;charset=utf-8;' });
    const link = document.createElement('a');
    const url = URL.createObjectURL(blob);
    link.setAttribute('href', url);
    link.setAttribute('download', filename);
    link.style.visibility = 'hidden';
    document.body.appendChild(link);
    link.click();
    document.body.removeChild(link);
}

// ---------------------------------------------------------
</script>
</body>
</html>
