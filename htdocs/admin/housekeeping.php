<?php
require_once '../config/db.php';
require_once '../includes/auth.php';
requireLogin(); requireAdmin();
require_once __DIR__.'/../includes/admin_operations.php';

// Ensure Table & Columns Exist
$pdo->exec("CREATE TABLE IF NOT EXISTS reserva_housekeeping (
    id INT(11) AUTO_INCREMENT PRIMARY KEY,
    room_id INT(11) NOT NULL,
    updated_by INT(11) NULL,
    old_status VARCHAR(50) NULL,
    status VARCHAR(50) DEFAULT 'dirty',
    notes TEXT NULL,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

$hkCols = $pdo->query("SHOW COLUMNS FROM reserva_housekeeping")->fetchAll(PDO::FETCH_COLUMN);
if (!in_array('old_status', $hkCols)) {
    $pdo->exec("ALTER TABLE reserva_housekeeping ADD COLUMN old_status VARCHAR(50) NULL AFTER updated_by");
}

$roomCols = $pdo->query("SHOW COLUMNS FROM reserva_rooms")->fetchAll(PDO::FETCH_COLUMN);
if (!in_array('housekeeping_status', $roomCols)) {
    $pdo->exec("ALTER TABLE reserva_rooms ADD COLUMN housekeeping_status VARCHAR(50) DEFAULT 'clean'");
}
if (!in_array('assigned_housekeeper_id', $roomCols)) {
    $pdo->exec("ALTER TABLE reserva_rooms ADD COLUMN assigned_housekeeper_id INT NULL");
}

// Fetch Housekeeping Staff only (strictly exclude general users / guests)
$staffMembers = $pdo->query("
    SELECT id, name, role 
    FROM reserva_users 
    WHERE role IN ('housekeeper', 'housekeeping', 'staff') 
    ORDER BY name ASC
")->fetchAll(PDO::FETCH_ASSOC);

// Fetch Rooms with Staff and Latest Activity
$rooms = $pdo->query("
    SELECT rm.*, 
           u_hk.name as assigned_housekeeper_name,
           (SELECT notes FROM reserva_housekeeping WHERE room_id = rm.id ORDER BY id DESC LIMIT 1) as latest_note,
           (SELECT updated_at FROM reserva_housekeeping WHERE room_id = rm.id ORDER BY id DESC LIMIT 1) as latest_hk_time,
           (SELECT checked_out_at FROM reserva_reservations WHERE room_id = rm.id AND status IN ('completed', 'checked_in') ORDER BY check_out DESC, id DESC LIMIT 1) as last_checkout_at
    FROM reserva_rooms rm
    LEFT JOIN reserva_users u_hk ON rm.assigned_housekeeper_id = u_hk.id
    ORDER BY rm.room_number ASC
")->fetchAll(PDO::FETCH_ASSOC);

$adminRoomSnapshot=adminRoomSnapshot($pdo,$rooms);

// Fetch Activity Logs
$logs = $pdo->query("
    SELECT h.*, r.room_number, u.name as updated_by_name
    FROM reserva_housekeeping h
    JOIN reserva_rooms r ON h.room_id = r.id
    LEFT JOIN reserva_users u ON h.updated_by = u.id
    ORDER BY h.updated_at DESC LIMIT 50
")->fetchAll(PDO::FETCH_ASSOC);

// Helper for unified structured operational timing
function get_hk_urgency_data($room) {
    $hkStatus = $room['housekeeping_status'];
    $hkTime = $room['latest_hk_time'];
    $checkoutTime = $room['last_checkout_at'];

    $timestamp = $checkoutTime ?: $hkTime;
    $elapsedMinutes = null;
    $urgency = 'normal'; // 'normal', 'due_soon', 'overdue'

    if ($timestamp) {
        $diffSeconds = time() - strtotime($timestamp);
        if ($diffSeconds > 0) {
            $elapsedMinutes = round($diffSeconds / 60);
        }
    }

    $checkoutLine = '';
    $timingLine = '';

    if ($hkStatus === 'used' || $hkStatus === 'dirty') {
        if ($checkoutTime) {
            $checkoutLine = "Checked out " . date('g:i A', strtotime($checkoutTime));
        } else {
            $checkoutLine = "Turnover pending";
        }

        if ($elapsedMinutes !== null) {
            $h = floor($elapsedMinutes / 60);
            $m = $elapsedMinutes % 60;
            if ($h > 0) {
                $waitingStr = "Waiting {$h}h " . ($m > 0 ? sprintf('%02dm', $m) : '');
            } else {
                $waitingStr = "Waiting {$m}m";
            }
            if ($elapsedMinutes >= 60) {
                $urgency = 'overdue';
            } elseif ($elapsedMinutes >= 30) {
                $urgency = 'due_soon';
            }
            $timingLine = $waitingStr;
        } else {
            $timingLine = "Awaiting turnover";
        }
    } elseif ($hkStatus === 'in_progress') {
        if ($checkoutTime) {
            $checkoutLine = "Checked out " . date('g:i A', strtotime($checkoutTime));
        } else {
            $checkoutLine = "Cleaning turnover";
        }

        if ($hkTime) {
            $diffSeconds = max(0, time() - strtotime($hkTime));
            $cleaningMins = round($diffSeconds / 60);
            $timingLine = "Started " . ($cleaningMins > 0 ? "{$cleaningMins}m ago" : "just now");
        } else {
            $timingLine = "Cleaning in progress";
        }
        $urgency = 'in_progress';
    } else { // clean
        $checkoutLine = "Turnover completed";
        $timingLine = "Ready for Check-in";
        $urgency = 'clean';
    }

    return [
        'elapsed_minutes' => $elapsedMinutes,
        'checkout_line' => $checkoutLine,
        'timing_line' => $timingLine,
        'urgency' => $urgency,
        'is_overdue' => ($urgency === 'overdue')
    ];
}

// Attach urgency data to each room and calculate KPIs
$totalRooms = count($rooms);
$cleanCount = 0; 
$dirtyCount = 0; 
$inProgressCount = 0; 
$unassignedCount = 0;
$overdueCount = 0;
$roomTypes = [];

foreach ($rooms as &$r) {
    $urgencyInfo = get_hk_urgency_data($r);
    $r['urgency_info'] = $urgencyInfo;

    if ($r['housekeeping_status'] === 'clean') $cleanCount++;
    if ($r['housekeeping_status'] === 'used' || $r['housekeeping_status'] === 'dirty') $dirtyCount++;
    if ($r['housekeeping_status'] === 'in_progress') $inProgressCount++;
    
    // Unassigned rooms requiring attention
    $isUnassigned = empty($r['assigned_housekeeper_id']) && $r['housekeeping_status'] !== 'clean';
    if ($isUnassigned) $unassignedCount++;
    if ($urgencyInfo['is_overdue']) $overdueCount++;

    if (!in_array($r['room_type'], $roomTypes)) $roomTypes[] = $r['room_type'];
}
unset($r);

// Sort default rooms by operational priority:
// 1. Overdue + Needs Cleaning
// 2. Needs Cleaning (dirty)
// 3. In Progress
// 4. Clean
usort($rooms, function($a, $b) {
    $priorityOrder = function($item) {
        $st = $item['housekeeping_status'];
        $isOverdue = $item['urgency_info']['is_overdue'] ?? false;
        if (($st === 'used' || $st === 'dirty') && $isOverdue) return 1;
        if ($st === 'used' || $st === 'dirty') return 2;
        if ($st === 'in_progress') return 3;
        return 4; // clean
    };

    $pA = $priorityOrder($a);
    $pB = $priorityOrder($b);
    if ($pA !== $pB) return $pA - $pB;

    // Secondary sort by room number
    return strnatcasecmp($a['room_number'], $b['room_number']);
});

// Today's Activity Summary
$todayStart = date('Y-m-d 00:00:00');
$todayClean = 0; $todayDirty = 0; $todayProgress = 0;
foreach ($logs as $l) {
    if ($l['updated_at'] >= $todayStart) {
        if ($l['status'] === 'clean') $todayClean++;
        elseif ($l['status'] === 'used' || $l['status'] === 'dirty') $todayDirty++;
        elseif ($l['status'] === 'in_progress') $todayProgress++;
    }
}

// Helper for relative time in log
function time_elapsed_string($datetime, $full = false) {
    $now = new DateTime;
    $ago = new DateTime($datetime);
    $diff = $now->diff($ago);
    $diff->w = floor($diff->d / 7);
    $diff->d -= $diff->w * 7;
    $string = array('y' => 'year','m' => 'month','w' => 'week','d' => 'day','h' => 'hour','i' => 'minute','s' => 'second');
    foreach ($string as $k => &$v) {
        if ($diff->$k) { $v = $diff->$k . ' ' . $v . ($diff->$k > 1 ? 's' : ''); } else { unset($string[$k]); }
    }
    if (!$full) $string = array_slice($string, 0, 1);
    return $string ? implode(', ', $string) . ' ago' : 'just now';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <?php require_once __DIR__ . '/../includes/favicon.php'; echo reservaFaviconLinks('../'); ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Housekeeping - RESERVA Admin</title>
    <link rel="stylesheet" href="../assets/css/style.css?v=<?= time() ?>">
    <style>
        :root {
            --hk-surface: #FFFFFF;
            --hk-surface-subtle: #F8FAFC;
            --hk-border: #E2E8F0;
            --hk-border-subtle: #EDF2F7;
            --hk-text-primary: #0F172A;
            --hk-text-secondary: #64748B;
            --hk-text-muted: #94A3B8;
            --hk-purple: #7C3AED;
            --hk-green: #10B981;
            --hk-amber: #D97706;
            --hk-red: #DC2626;
            --hk-radius: 12px;
            --hk-card-shadow: 0 1px 3px rgba(0,0,0,0.04);
            --hk-card-shadow-hover: 0 4px 10px -2px rgba(0,0,0,0.06);
        }

        [data-theme="dark"] {
            --hk-surface: #1E293B;
            --hk-surface-subtle: #0F172A;
            --hk-border: #334155;
            --hk-border-subtle: #1E293B;
            --hk-text-primary: #F8FAFC;
            --hk-text-secondary: #94A3B8;
            --hk-text-muted: #64748B;
            --hk-card-shadow: none;
            --hk-card-shadow-hover: 0 6px 16px -3px rgba(0,0,0,0.4);
        }

        /* Page Header */
        .page-header-row {
            margin-bottom: 20px;
        }
        .page-title {
            font-family: 'Outfit', sans-serif;
            font-size: 24px;
            font-weight: 700;
            color: var(--hk-text-primary);
            margin: 0 0 4px 0;
            letter-spacing: -0.01em;
        }
        .page-subtitle {
            color: var(--hk-text-secondary);
            font-size: 13.5px;
            margin: 0;
        }
        .operational-summary-line {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            margin-top: 8px;
            font-size: 13px;
            font-weight: 500;
            color: var(--hk-text-secondary);
        }
        .summary-alert-red {
            color: var(--hk-red);
            font-weight: 600;
        }

        /* 4 Focused KPI Cards */
        .kpi-grid-4 {
            display: grid;
            grid-template-columns: repeat(4, 1fr);
            gap: 14px;
            margin-bottom: 20px;
        }
        @media (max-width: 900px) {
            .kpi-grid-4 { grid-template-columns: repeat(2, 1fr); }
        }
        @media (max-width: 480px) {
            .kpi-grid-4 { grid-template-columns: 1fr; }
        }

        .kpi-card {
            background: var(--hk-surface);
            border-radius: var(--hk-radius);
            border: 1px solid var(--hk-border);
            padding: 14px 18px;
            box-shadow: var(--hk-card-shadow);
            display: flex;
            flex-direction: column;
            justify-content: space-between;
            min-height: 90px;
            cursor: pointer;
            transition: all 0.15s ease;
            user-select: none;
        }
        .kpi-card:hover {
            transform: translateY(-1px);
            border-color: #CBD5E1;
            box-shadow: var(--hk-card-shadow-hover);
        }
        [data-theme="dark"] .kpi-card:hover {
            border-color: #475569;
        }
        .kpi-card.active {
            border-color: var(--hk-purple);
            background: linear-gradient(180deg, var(--hk-surface) 0%, rgba(124, 58, 237, 0.03) 100%);
            box-shadow: 0 0 0 1.5px var(--hk-purple);
        }
        .kpi-header {
            display: flex;
            align-items: center;
            justify-content: space-between;
        }
        .kpi-label {
            font-size: 12px;
            font-weight: 600;
            color: var(--hk-text-secondary);
            text-transform: uppercase;
            letter-spacing: 0.5px;
        }
        .kpi-accent-dot {
            width: 8px;
            height: 8px;
            border-radius: 50%;
        }
        .dot-red { background: #EF4444; }
        .dot-amber { background: var(--hk-amber); }
        .dot-green { background: var(--hk-green); }
        .dot-alert { background: var(--hk-red); box-shadow: 0 0 0 2px rgba(220, 38, 38, 0.2); }

        .kpi-bottom {
            display: flex;
            align-items: baseline;
            justify-content: space-between;
            margin-top: 8px;
        }
        .kpi-number {
            font-size: 26px;
            font-weight: 700;
            font-family: 'Outfit', sans-serif;
            line-height: 1;
            color: var(--hk-text-primary);
        }
        .kpi-subtext {
            font-size: 11.5px;
            color: var(--hk-text-muted);
            font-weight: 500;
        }

        /* Quick Filter Pills */
        .quick-filter-bar {
            display: flex;
            align-items: center;
            gap: 6px;
            margin-bottom: 16px;
            overflow-x: auto;
            padding-bottom: 2px;
        }
        .quick-tab-btn {
            background: var(--hk-surface);
            border: 1px solid var(--hk-border);
            color: var(--hk-text-secondary);
            font-size: 12px;
            font-weight: 600;
            padding: 5px 12px;
            border-radius: 20px;
            cursor: pointer;
            transition: all 0.15s ease;
            white-space: nowrap;
            display: inline-flex;
            align-items: center;
            gap: 5px;
        }
        .quick-tab-btn:hover {
            color: var(--hk-text-primary);
            border-color: #CBD5E1;
        }
        .quick-tab-btn.active {
            background: #0F172A;
            color: #FFFFFF;
            border-color: #0F172A;
        }
        [data-theme="dark"] .quick-tab-btn.active {
            background: #F8FAFC;
            color: #0F172A;
            border-color: #F8FAFC;
        }
        .tab-badge {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            background: rgba(100, 116, 139, 0.12);
            color: inherit;
            padding: 1px 6px;
            border-radius: 10px;
            font-size: 10.5px;
            font-weight: 700;
        }
        .quick-tab-btn.active .tab-badge {
            background: rgba(255, 255, 255, 0.22);
            color: #FFFFFF;
        }
        [data-theme="dark"] .quick-tab-btn.active .tab-badge {
            background: rgba(0, 0, 0, 0.15);
            color: #0F172A;
        }

        /* Tight Filter Toolbar */
        .hk-toolbar {
            background: var(--hk-surface);
            border: 1px solid var(--hk-border);
            border-radius: var(--hk-radius);
            padding: 10px 14px;
            margin-bottom: 20px;
            box-shadow: var(--hk-card-shadow);
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 10px;
            flex-wrap: wrap;
        }
        .toolbar-left, .toolbar-right {
            display: flex;
            align-items: center;
            gap: 8px;
            flex-wrap: wrap;
        }
        .hk-search-input {
            height: 35px;
            width: 260px;
            max-width: 100%;
            padding: 0 12px 0 32px;
            border-radius: 7px;
            border: 1px solid var(--hk-border);
            background: var(--hk-surface) url('data:image/svg+xml;utf8,<svg xmlns="http://www.w3.org/2000/svg" width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="%2394A3B8" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>') no-repeat 10px center;
            font-family: 'Inter', sans-serif;
            font-size: 12.5px;
            color: var(--hk-text-primary);
            outline: none;
            transition: border-color 0.15s;
        }
        .hk-search-input:focus { border-color: var(--hk-purple); }
        .hk-select {
            height: 35px;
            padding: 0 10px;
            border-radius: 7px;
            border: 1px solid var(--hk-border);
            background: var(--hk-surface);
            color: var(--hk-text-primary);
            font-family: 'Inter', sans-serif;
            font-size: 12.5px;
            outline: none;
            cursor: pointer;
            transition: border-color 0.15s;
        }
        .hk-select:focus { border-color: var(--hk-purple); }
        .btn-clear-filters {
            height: 35px;
            padding: 0 10px;
            border-radius: 7px;
            border: 1px solid var(--hk-border);
            background: transparent;
            color: var(--hk-text-secondary);
            font-size: 12px;
            font-weight: 600;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            gap: 4px;
        }
        .btn-clear-filters:hover {
            color: var(--hk-purple);
            border-color: var(--hk-purple);
        }

        /* Unified Room Card Component (One template for all 4 states) */
        .hk-grid {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(310px, 1fr));
            gap: 16px;
            margin-bottom: 28px;
        }
        @media (max-width: 600px) {
            .hk-grid { grid-template-columns: 1fr; }
        }

        .room-card {
            background: var(--hk-surface);
            border-radius: var(--hk-radius);
            border: 1px solid var(--hk-border);
            padding: 16px 18px;
            display: flex;
            flex-direction: column;
            justify-content: space-between;
            min-height: 190px;
            box-shadow: var(--hk-card-shadow);
            transition: border-color 0.15s ease, box-shadow 0.15s ease;
            position: relative;
            box-sizing: border-box;
        }
        .room-card:hover {
            border-color: #CBD5E1;
            box-shadow: var(--hk-card-shadow-hover);
        }
        [data-theme="dark"] .room-card:hover {
            border-color: #475569;
        }

        /* Top Row: Room number, room type, status badge */
        .rc-top-row {
            display: flex;
            align-items: flex-start;
            justify-content: space-between;
            gap: 8px;
            margin-bottom: 10px;
        }
        .rc-title-group {
            display: flex;
            align-items: baseline;
            gap: 8px;
        }
        .rc-room-num {
            font-family: 'Outfit', sans-serif;
            font-size: 16.5px;
            font-weight: 700;
            color: var(--hk-text-primary);
            margin: 0;
            line-height: 1.2;
        }
        .rc-room-type {
            font-size: 12px;
            color: var(--hk-text-secondary);
            font-weight: 500;
        }
        .rc-note-icon {
            display: inline-flex;
            align-items: center;
            color: var(--hk-text-muted);
            cursor: pointer;
            transition: color 0.12s;
            margin-left: 2px;
        }
        .rc-note-icon:hover {
            color: var(--hk-purple);
        }

        /* Badges */
        .rc-badge-group {
            display: flex;
            align-items: center;
            gap: 4px;
            flex-wrap: wrap;
        }
        .hk-badge {
            display: inline-flex;
            align-items: center;
            padding: 2.5px 8px;
            border-radius: 5px;
            font-size: 11px;
            font-weight: 600;
            letter-spacing: 0.2px;
            white-space: nowrap;
        }
        .hk-badge-used,
        .hk-badge-dirty {
            background: #FEE2E2;
            color: #DC2626;
            border: 1px solid #FECACA;
        }
        [data-theme="dark"] .hk-badge-used,
        [data-theme="dark"] .hk-badge-dirty {
            background: rgba(239, 68, 68, 0.15);
            color: #F87171;
            border-color: rgba(239, 68, 68, 0.25);
        }
        .hk-badge-progress {
            background: #FEF3C7;
            color: #D97706;
            border: 1px solid #FDE68A;
        }
        [data-theme="dark"] .hk-badge-progress {
            background: rgba(245, 158, 11, 0.15);
            color: #FBBF24;
            border-color: rgba(245, 158, 11, 0.25);
        }
        .hk-badge-clean {
            background: #DCFCE7;
            color: #16A34A;
            border: 1px solid #BBF7D0;
        }
        [data-theme="dark"] .hk-badge-clean {
            background: rgba(16, 185, 129, 0.15);
            color: #34D399;
            border-color: rgba(16, 185, 129, 0.25);
        }
        .hk-badge-overdue {
            background: #FEF2F2;
            color: #B91C1C;
            border: 1px solid #FCA5A5;
            font-size: 10px;
            font-weight: 700;
            text-transform: uppercase;
            padding: 1.5px 5px;
        }
        [data-theme="dark"] .hk-badge-overdue {
            background: rgba(220, 38, 38, 0.2);
            color: #FCA5A5;
            border-color: rgba(220, 38, 38, 0.35);
        }
        .hk-badge-maint {
            background: #F3E8FF;
            color: #7C3AED;
            border: 1px solid #E9D5FF;
            font-size: 10.5px;
        }
        [data-theme="dark"] .hk-badge-maint {
            background: rgba(124, 58, 237, 0.15);
            color: #C084FC;
            border-color: rgba(124, 58, 237, 0.3);
        }

        /* Middle Row: Status detail and timing */
        .rc-middle-row {
            display: flex;
            flex-direction: column;
            gap: 2px;
            font-size: 12.5px;
            color: var(--hk-text-secondary);
            margin-bottom: 8px;
        }
        .rc-detail-line {
            line-height: 1.4;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }
        .rc-detail-line.text-overdue {
            color: var(--hk-red);
            font-weight: 600;
        }
        [data-theme="dark"] .rc-detail-line.text-overdue {
            color: #F87171;
        }

        /* Meta Row: Assigned staff (Passive read-only label) */
        .rc-meta-row {
            display: flex;
            align-items: center;
            gap: 6px;
            font-size: 12px;
            color: var(--hk-text-secondary);
            margin-bottom: 12px;
        }
        .rc-meta-label {
            color: var(--hk-text-muted);
        }
        .rc-staff-name {
            font-weight: 500;
            color: var(--hk-text-primary);
        }
        .rc-staff-unassigned {
            color: var(--hk-text-muted);
            font-weight: 400;
        }
        .rc-clean-status {
            color: #059669;
            font-weight: 500;
            display: inline-flex;
            align-items: center;
            gap: 5px;
        }
        [data-theme="dark"] .rc-clean-status {
            color: #10B981;
        }
        .rc-bottom-clean {
            justify-content: flex-end;
        }

        /* Bottom Row: Primary action + overflow menu */
        .rc-bottom-row {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 8px;
            padding-top: 10px;
            border-top: 1px solid var(--hk-border-subtle);
        }
        .btn-card-action {
            flex: 1;
            height: 34px;
            border-radius: 7px;
            border: none;
            font-size: 12.5px;
            font-weight: 600;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            transition: opacity 0.15s ease, transform 0.12s ease;
        }
        .btn-card-action:hover {
            opacity: 0.92;
            transform: translateY(-1px);
        }
        .btn-action-start {
            background: #F59E0B;
            color: #FFFFFF;
        }
        .btn-action-clean {
            background: #10B981;
            color: #FFFFFF;
        }
        .rc-clean-quiet-state {
            flex: 1;
            display: flex;
            align-items: center;
            gap: 6px;
            font-size: 12px;
            font-weight: 500;
            color: var(--hk-text-muted);
            height: 34px;
        }
        [data-theme="dark"] .rc-clean-quiet-state {
            color: #94A3B8;
        }

        .overflow-wrap { position: relative; }
        .btn-card-overflow {
            width: 34px;
            height: 34px;
            border-radius: 7px;
            border: 1px solid var(--hk-border);
            background: var(--hk-surface);
            color: var(--hk-text-secondary);
            display: flex;
            align-items: center;
            justify-content: center;
            cursor: pointer;
            font-size: 13px;
            letter-spacing: -1px;
            transition: all 0.12s;
            flex-shrink: 0;
        }
        .btn-card-overflow:hover {
            color: var(--hk-text-primary);
            border-color: #CBD5E1;
            background: var(--hk-surface-subtle);
        }
        .overflow-menu {
            position: absolute;
            bottom: calc(100% + 5px);
            right: 0;
            background: var(--hk-surface);
            border: 1px solid var(--hk-border);
            border-radius: 8px;
            box-shadow: 0 10px 20px -5px rgba(0,0,0,0.12);
            padding: 4px;
            min-width: 165px;
            z-index: 100;
            display: none;
            flex-direction: column;
            gap: 1px;
        }
        .overflow-wrap.active .overflow-menu { display: flex; }
        .overflow-item {
            display: flex;
            align-items: center;
            padding: 7px 10px;
            border-radius: 5px;
            font-size: 12px;
            font-weight: 500;
            color: var(--hk-text-primary);
            background: transparent;
            border: none;
            cursor: pointer;
            text-align: left;
            width: 100%;
            transition: background 0.12s;
        }
        .overflow-item:hover {
            background: var(--hk-surface-subtle);
            color: var(--hk-purple);
        }
        .overflow-item.text-danger:hover {
            color: var(--hk-red);
            background: rgba(239, 68, 68, 0.08);
        }
        .overflow-divider {
            height: 1px;
            background: var(--hk-border);
            margin: 3px 0;
        }

        /* Compact Secondary Recent Activity Section */
        .activity-section-compact {
            margin-top: 10px;
            background: var(--hk-surface);
            border: 1px solid var(--hk-border);
            border-radius: var(--hk-radius);
            overflow: hidden;
            box-shadow: var(--hk-card-shadow);
        }
        .activity-header {
            padding: 12px 18px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            cursor: pointer;
            user-select: none;
            background: var(--hk-surface);
        }
        .activity-header:hover {
            background: var(--hk-surface-subtle);
        }
        .activity-title-group {
            display: flex;
            align-items: center;
            gap: 10px;
            flex-wrap: wrap;
        }
        .activity-title {
            font-family: 'Outfit', sans-serif;
            font-size: 15px;
            font-weight: 700;
            color: var(--hk-text-primary);
        }
        .activity-summary-dot {
            color: var(--hk-border);
        }
        .activity-summary-text {
            font-size: 12px;
            color: var(--hk-text-secondary);
        }
        .activity-toggle-btn {
            background: none;
            border: none;
            font-size: 12px;
            font-weight: 600;
            color: var(--hk-purple);
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            gap: 4px;
        }

        .activity-table-compact {
            width: 100%;
            border-collapse: collapse;
            text-align: left;
            border-top: 1px solid var(--hk-border);
        }
        .activity-table-compact th {
            padding: 8px 18px;
            font-size: 11px;
            font-weight: 600;
            color: var(--hk-text-secondary);
            text-transform: uppercase;
            letter-spacing: 0.5px;
            border-bottom: 1px solid var(--hk-border);
            background: var(--hk-surface-subtle);
        }
        .activity-table-compact td {
            padding: 9px 18px;
            font-size: 12.5px;
            color: var(--hk-text-primary);
            border-bottom: 1px solid var(--hk-border-subtle);
            vertical-align: middle;
        }
        .activity-table-compact tr:last-child td {
            border-bottom: none;
        }
        .activity-table-compact tr:hover td {
            background: var(--hk-surface-subtle);
        }

        /* Toast Feedback */
        .hk-toast {
            position: fixed;
            bottom: 24px;
            left: 50%;
            transform: translateX(-50%) translateY(20px);
            opacity: 0;
            padding: 10px 18px;
            border-radius: 10px;
            font-size: 13px;
            font-weight: 600;
            z-index: 99999;
            box-shadow: 0 10px 20px -5px rgba(0,0,0,0.15);
            display: flex;
            align-items: center;
            gap: 8px;
            background: #10B981;
            color: #FFFFFF;
            transition: all 0.22s cubic-bezier(0.4, 0, 0.2, 1);
            visibility: hidden;
            pointer-events: none;
        }
        .hk-toast.show {
            transform: translateX(-50%) translateY(0);
            opacity: 1;
            visibility: visible;
        }

        /* Modals & Drawers */
        .modal-overlay {
            position: fixed;
            inset: 0;
            background: rgba(15, 23, 42, 0.5);
            backdrop-filter: blur(3px);
            z-index: 9999;
            display: none;
            align-items: center;
            justify-content: center;
            padding: 16px;
        }
        .modal-overlay.open { display: flex; }
        .modal-card {
            background: var(--hk-surface);
            border-radius: 14px;
            border: 1px solid var(--hk-border);
            width: 100%;
            max-width: 420px;
            box-shadow: 0 20px 25px -5px rgba(0,0,0,0.15);
            overflow: hidden;
        }
        .modal-header {
            padding: 16px 20px;
            border-bottom: 1px solid var(--hk-border);
            display: flex;
            align-items: center;
            justify-content: space-between;
        }
        .modal-title {
            font-family: 'Outfit', sans-serif;
            font-size: 16px;
            font-weight: 700;
            color: var(--hk-text-primary);
            margin: 0;
        }
        .modal-close-btn {
            background: none;
            border: none;
            font-size: 18px;
            color: var(--hk-text-secondary);
            cursor: pointer;
        }
        .modal-body {
            padding: 18px 20px;
            display: flex;
            flex-direction: column;
            gap: 14px;
        }
        .modal-footer {
            padding: 12px 20px;
            border-top: 1px solid var(--hk-border);
            background: var(--hk-surface-subtle);
            display: flex;
            align-items: center;
            justify-content: flex-end;
            gap: 8px;
        }
        .btn-modal-cancel {
            height: 34px;
            padding: 0 12px;
            border-radius: 7px;
            border: 1px solid var(--hk-border);
            background: var(--hk-surface);
            color: var(--hk-text-primary);
            font-size: 12.5px;
            font-weight: 600;
            cursor: pointer;
        }
        .btn-modal-save {
            height: 34px;
            padding: 0 14px;
            border-radius: 7px;
            border: none;
            background: var(--hk-purple);
            color: #FFFFFF;
            font-size: 12.5px;
            font-weight: 600;
            cursor: pointer;
        }
        .modal-input-select, .modal-textarea {
            width: 100%;
            border-radius: 7px;
            border: 1px solid var(--hk-border);
            background: var(--hk-surface);
            color: var(--hk-text-primary);
            padding: 8px 10px;
            font-family: 'Inter', sans-serif;
            font-size: 12.5px;
            outline: none;
            box-sizing: border-box;
        }
        .modal-input-select:focus, .modal-textarea:focus {
            border-color: var(--hk-purple);
        }
        .chip-suggestions { display: flex; flex-wrap: wrap; gap: 6px; }
        .chip-tag {
            background: var(--hk-surface-subtle);
            border: 1px solid var(--hk-border);
            padding: 3px 8px;
            border-radius: 12px;
            font-size: 11px;
            color: var(--hk-text-secondary);
            cursor: pointer;
        }
        .chip-tag:hover {
            color: var(--hk-purple);
            border-color: var(--hk-purple);
        }

        /* Slide-over Room Details Drawer */
        .drawer-overlay {
            position: fixed;
            inset: 0;
            background: rgba(15, 23, 42, 0.45);
            backdrop-filter: blur(2px);
            z-index: 9998;
            opacity: 0;
            pointer-events: none;
            transition: opacity 0.25s ease;
        }
        .drawer-overlay.open {
            opacity: 1;
            pointer-events: auto;
        }
        .drawer-panel {
            position: fixed;
            top: 0;
            right: -100vw;
            width: 85vw;
            max-width: 1120px;
            height: 100vh;
            background: #FFFFFF;
            z-index: 9999;
            transition: right 0.35s cubic-bezier(0.16, 1, 0.3, 1);
            box-shadow: -12px 0 40px rgba(0, 0, 0, 0.15);
            display: flex;
            flex-direction: column;
            overflow-y: auto;
        }
        .drawer-panel.open {
            right: 0;
        }
        @media (max-width: 768px) {
            .drawer-panel {
                width: 100vw;
            }
        }
        .drawer-loader {
            display: flex;
            align-items: center;
            justify-content: center;
            height: 320px;
            color: var(--hk-text-secondary);
            font-size: 13px;
            gap: 10px;
        }
        .drawer-spinner {
            width: 28px;
            height: 28px;
            border: 3px solid rgba(0, 0, 0, 0.1);
            border-top-color: var(--hk-purple);
            border-radius: 50%;
            animation: drawerSpin 0.8s linear infinite;
        }
        @keyframes drawerSpin { to { transform: rotate(360deg); } }
    </style>
</head>
<body>
<div class="admin-layout">
    <?php include 'sidebar.php'; ?>
    <div class="admin-content" id="admin-main">
        <div class="admin-topbar-floating">
            <div class="greeting-box">
                <div class="text-muted">Welcome back, 👋</div>
                <div class="admin-name"><?= htmlspecialchars($_SESSION['name'] ?? 'Administrator') ?>!</div>
            </div>
            <?php include '../includes/notifications_dropdown.php'; ?>
        </div>
        
        <!-- Page Header -->
        <div class="page-header-row">
            <div class="admin-eyebrow" style="color: #C8A951 !important;">HOTEL OPERATIONS</div>
            <h1 class="page-title">Housekeeping</h1>
            <p class="page-subtitle">Monitor room readiness and manage cleaning schedules.</p>
            <div class="operational-summary-line">
                <span><?= $totalRooms ?> rooms total</span>
                <span>•</span>
                <span><?= $dirtyCount ?> need cleaning</span>
                <?php if ($inProgressCount > 0): ?>
                    <span>•</span>
                    <span><?= $inProgressCount ?> in progress</span>
                <?php endif; ?>
                <?php if ($overdueCount > 0): ?>
                    <span>•</span>
                    <span class="summary-alert-red"><?= $overdueCount ?> overdue</span>
                <?php endif; ?>
            </div>
        </div>

        <!-- 4 Operational KPI Cards -->
        <div class="kpi-grid-4">
            <div data-admin-enter class="kpi-card" onclick="setQuickFilter('used')" id="kpi-used">
                <div class="kpi-header">
                    <span class="kpi-label">Used</span>
                    <span class="kpi-accent-dot dot-red"></span>
                </div>
                <div class="kpi-bottom">
                    <span class="kpi-number" style="color:#EF4444;"><span data-admin-count="<?= (float) ($dirtyCount) ?>" data-admin-format="number" data-admin-decimals="<?= strlen(explode('.', (string) ($dirtyCount))[1] ?? '') ?>"><?= $dirtyCount ?></span></span>
                    <span class="kpi-subtext"><?= $overdueCount > 0 ? "{$overdueCount} overdue" : "Requires turnover" ?></span>
                </div>
            </div>

            <div data-admin-enter class="kpi-card" onclick="setQuickFilter('in_progress')" id="kpi-in_progress">
                <div class="kpi-header">
                    <span class="kpi-label">In Progress</span>
                    <span class="kpi-accent-dot dot-amber"></span>
                </div>
                <div class="kpi-bottom">
                    <span class="kpi-number" style="color:var(--hk-amber);"><span data-admin-count="<?= (float) ($inProgressCount) ?>" data-admin-format="number" data-admin-decimals="<?= strlen(explode('.', (string) ($inProgressCount))[1] ?? '') ?>"><?= $inProgressCount ?></span></span>
                    <span class="kpi-subtext">Active cleaning</span>
                </div>
            </div>

            <div data-admin-enter class="kpi-card" onclick="setQuickFilter('clean')" id="kpi-clean">
                <div class="kpi-header">
                    <span class="kpi-label">Clean</span>
                    <span class="kpi-accent-dot dot-green"></span>
                </div>
                <div class="kpi-bottom">
                    <span class="kpi-number" style="color:var(--hk-green);"><span data-admin-count="<?= (float) ($cleanCount) ?>" data-admin-format="number" data-admin-decimals="<?= strlen(explode('.', (string) ($cleanCount))[1] ?? '') ?>"><?= $cleanCount ?></span></span>
                    <span class="kpi-subtext">Clean condition</span>
                </div>
            </div>

            <div data-admin-enter class="kpi-card" onclick="setQuickFilter('overdue')" id="kpi-overdue">
                <div class="kpi-header">
                    <span class="kpi-label">Overdue</span>
                    <span class="kpi-accent-dot dot-alert"></span>
                </div>
                <div class="kpi-bottom">
                    <span class="kpi-number" style="color:var(--hk-red);"><span data-admin-count="<?= (float) ($overdueCount) ?>" data-admin-format="number" data-admin-decimals="<?= strlen(explode('.', (string) ($overdueCount))[1] ?? '') ?>"><?= $overdueCount ?></span></span>
                    <span class="kpi-subtext">Target exceeded</span>
                </div>
            </div>
        </div>

        <!-- Quick Filter Pills -->
        <div class="quick-filter-bar">
            <button type="button" class="quick-tab-btn active" data-tab="all" onclick="setQuickFilter('all')">
                All Rooms <span class="tab-badge"><?= $totalRooms ?></span>
            </button>
            <button type="button" class="quick-tab-btn" data-tab="used" onclick="setQuickFilter('used')">
                Used <span class="tab-badge"><?= $dirtyCount ?></span>
            </button>
            <button type="button" class="quick-tab-btn" data-tab="in_progress" onclick="setQuickFilter('in_progress')">
                In Progress <span class="tab-badge"><?= $inProgressCount ?></span>
            </button>
            <button type="button" class="quick-tab-btn" data-tab="clean" onclick="setQuickFilter('clean')">
                Clean <span class="tab-badge"><?= $cleanCount ?></span>
            </button>
            <button type="button" class="quick-tab-btn" data-tab="unassigned" onclick="setQuickFilter('unassigned')">
                Unassigned <span class="tab-badge"><?= $unassignedCount ?></span>
            </button>
            <?php if ($overdueCount > 0): ?>
            <button type="button" class="quick-tab-btn" data-tab="overdue" onclick="setQuickFilter('overdue')" style="color:var(--hk-red);">
                Overdue <span class="tab-badge" style="background:rgba(220,38,38,0.12); color:var(--hk-red);"><?= $overdueCount ?></span>
            </button>
            <?php endif; ?>
        </div>

        <!-- Tighter Filter Toolbar -->
        <div class="hk-toolbar">
            <div class="toolbar-left">
                <input type="text" id="roomSearch" class="hk-search-input" placeholder="Search room or type...">
                <select id="roomTypeFilter" class="hk-select">
                    <option value="all">All Types</option>
                    <?php foreach($roomTypes as $type): ?>
                        <option value="<?= htmlspecialchars($type) ?>"><?= htmlspecialchars($type) ?></option>
                    <?php endforeach; ?>
                </select>
                <select id="statusFilter" class="hk-select">
                    <option value="all">All Statuses</option>
                    <option value="used">Used</option>
                    <option value="in_progress">In Progress</option>
                    <option value="clean">Clean</option>
                </select>
            </div>
            <div class="toolbar-right">
                <select id="sortFilter" class="hk-select">
                    <option value="priority">Sort: Operational Priority</option>
                    <option value="room_asc">Room (A-Z)</option>
                    <option value="room_desc">Room (Z-A)</option>
                    <option value="urgency">Longest Waiting</option>
                </select>
                <button type="button" id="btnClearFilters" class="btn-clear-filters" style="display:none;" onclick="resetAllFilters()">
                    Clear
                </button>
            </div>
        </div>

        <!-- Toast Notification -->
        <div id="hkToast" class="hk-toast">
            <span id="toastIcon"></span>
            <span id="toastMsg">Status updated</span>
        </div>

        <!-- Room Cards Grid (One Base Template Across All States) -->
        <div class="hk-grid" id="hkGrid">
            <?php foreach ($rooms as $room): ?>
            <?php 
                $hkStatus = $room['housekeeping_status'];
                $isMaintenance = ($room['status'] === 'maintenance');
                $staffName = $room['assigned_housekeeper_name'] ?: 'Unassigned';
                $urgency = $room['urgency_info'];
                $isOverdue = $urgency['is_overdue'];
                $elapsedMins = $urgency['elapsed_minutes'] ?? 0;
            ?>
            <div data-admin-enter class="room-card" 
                 id="room-card-<?= $room['id'] ?>"
                 data-room-id="<?= $room['id'] ?>"
                 data-room="<?= htmlspecialchars(strtolower($room['room_number'])) ?>" 
                 data-type="<?= htmlspecialchars($room['room_type']) ?>" 
                 data-status="<?= $hkStatus ?>" 
                 data-staff-id="<?= $room['assigned_housekeeper_id'] ?? '' ?>"
                 data-is-unassigned="<?= empty($room['assigned_housekeeper_id']) && $hkStatus !== 'clean' ? '1' : '0' ?>"
                 data-is-overdue="<?= $isOverdue ? '1' : '0' ?>"
                 data-elapsed="<?= $elapsedMins ?>"
                 data-priority="<?= $isOverdue ? '1' : ($hkStatus === 'dirty' ? '2' : ($hkStatus === 'in_progress' ? '3' : '4')) ?>">
                
                <!-- 1. Top Row: Room Number & Type + Status Badge -->
                <div class="rc-top-row">
                    <div class="rc-title-group">
                        <h3 class="rc-room-num">Room <?= htmlspecialchars($room['room_number']) ?></h3>
                        <span class="rc-room-type"><?= htmlspecialchars($room['room_type']) ?></span>
                        <?php if (!empty($room['latest_note']) && $hkStatus !== 'clean'): ?>
                            <span class="rc-note-icon" title="Note: <?= htmlspecialchars($room['latest_note']) ?>" onclick="openNoteModal(<?= $room['id'] ?>, '<?= htmlspecialchars($room['room_number']) ?>', '<?= htmlspecialchars(addslashes($room['latest_note'])) ?>')">
                                <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/></svg>
                            </span>
                        <?php endif; ?>
                    </div>

                    <div class="rc-badge-group">
                        <?php if ($hkStatus === 'used' || $hkStatus === 'dirty'): ?>
                            <span class="hk-badge hk-badge-used">Used</span>
                            <?php if ($isOverdue): ?>
                                <span class="hk-badge hk-badge-overdue">Overdue</span>
                            <?php endif; ?>
                        <?php elseif ($hkStatus === 'in_progress'): ?>
                            <span class="hk-badge hk-badge-progress">In Progress</span>
                        <?php else: ?>
                            <span class="hk-badge hk-badge-clean">Clean</span>
                        <?php endif; ?>
                        <?php if ($isMaintenance): ?>
                            <span class="hk-badge hk-badge-maint">Maintenance</span>
                        <?php endif; ?>
                    </div>
                </div>

                <!-- 2. Middle Row: Status detail & timing -->
                <div class="rc-middle-row">
                    <?php if ($hkStatus === 'clean'): ?>
                        <div class="rc-detail-line">Turnover completed</div>
                        <div class="rc-detail-line rc-clean-status">
                            <svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="20 6 9 17 4 12"/></svg>
                            <span><?= htmlspecialchars($adminRoomSnapshot['states'][$room['id']]['reason']) ?></span>
                        </div>
                    <?php else: ?>
                        <div class="rc-detail-line"><?= htmlspecialchars($urgency['checkout_line']) ?></div>
                        <div class="rc-detail-line <?= $isOverdue ? 'text-overdue' : '' ?>">
                            <?= htmlspecialchars($urgency['timing_line']) ?>
                        </div>
                    <?php endif; ?>
                </div>

                <!-- 3. Meta Row: Assigned staff (Passive read-only label) -->
                <div class="rc-meta-row">
                    <span class="rc-meta-label">Assigned:</span>
                    <?php if (!empty($room['assigned_housekeeper_id'])): ?>
                        <span class="rc-staff-name"><?= htmlspecialchars($staffName) ?></span>
                    <?php else: ?>
                        <span class="rc-staff-unassigned">Unassigned</span>
                    <?php endif; ?>
                </div>

                <!-- 4. Bottom Row: Primary action + overflow menu -->
                <div class="rc-bottom-row <?= $hkStatus === 'clean' ? 'rc-bottom-clean' : '' ?>">
                    <?php if ($hkStatus === 'used' || $hkStatus === 'dirty'): ?>
                        <button type="button" class="btn-card-action btn-action-start" onclick="startCleaning(<?= $room['id'] ?>, '<?= htmlspecialchars($room['room_number']) ?>')">
                            Start Cleaning
                        </button>
                    <?php elseif ($hkStatus === 'in_progress'): ?>
                        <button type="button" class="btn-card-action btn-action-clean" onclick="markClean(<?= $room['id'] ?>, '<?= htmlspecialchars($room['room_number']) ?>')">
                            Mark Clean
                        </button>
                    <?php endif; ?>

                    <div class="overflow-wrap" id="overflow-<?= $room['id'] ?>">
                        <button type="button" class="btn-card-overflow" onclick="toggleOverflow(<?= $room['id'] ?>, event)" aria-label="Room options">
                            •••
                        </button>
                        <div class="overflow-menu">
                            <button type="button" class="overflow-item" onclick="openAssignModal(<?= $room['id'] ?>, '<?= htmlspecialchars($room['room_number']) ?>', <?= (int)($room['assigned_housekeeper_id'] ?? 0) ?>)">
                                <?= !empty($room['assigned_housekeeper_id']) ? 'Reassign Housekeeper' : 'Assign Housekeeper' ?>
                            </button>
                            <button type="button" class="overflow-item" onclick="openNoteModal(<?= $room['id'] ?>, '<?= htmlspecialchars($room['room_number']) ?>', '<?= htmlspecialchars(addslashes($room['latest_note'] ?? '')) ?>')">
                                <?= !empty($room['latest_note']) ? 'Edit Note' : 'Add Note' ?>
                            </button>
                            <button type="button" class="overflow-item" onclick="openDrawer(<?= $room['id'] ?>)">
                                View Details
                            </button>
                            <div class="overflow-divider"></div>
                            <?php if ($hkStatus === 'clean'): ?>
                                <button type="button" class="overflow-item text-danger" onclick="revertToUsed(<?= $room['id'] ?>, '<?= htmlspecialchars($room['room_number']) ?>')">
                                    Mark as Used
                                </button>
                            <?php endif; ?>
                            <button type="button" class="overflow-item" onclick="toggleMaintenance(<?= $room['id'] ?>, <?= $isMaintenance ? 0 : 1 ?>, '<?= htmlspecialchars($room['room_number']) ?>')">
                                <span><?= $isMaintenance ? 'Clear Maintenance' : 'Set Maintenance' ?></span>
                            </button>
                        </div>
                    </div>
                </div>
            </div>
            <?php endforeach; ?>
        </div>

        <!-- No Rooms Match State -->
        <div id="noRooms" style="display:none; text-align: center; padding: 40px 20px; color: var(--hk-text-secondary); background: var(--hk-surface); border-radius: var(--hk-radius); border: 1px solid var(--hk-border); margin-bottom: 30px;">
            <div style="font-weight: 700; font-size: 15px; color: var(--hk-text-primary); margin-bottom: 4px;">No rooms found</div>
            <div style="font-size: 13px; margin-bottom: 12px;">Try adjusting your search or active filter.</div>
            <button type="button" class="btn-clear-filters" onclick="resetAllFilters()" style="display:inline-flex;">Reset Filters</button>
        </div>

        <!-- Compact Secondary Recent Activity Section -->
        <div class="activity-section-compact">
            <div class="activity-header" onclick="toggleActivityPanel()">
                <div class="activity-title-group">
                    <span class="activity-title">Recent Activity</span>
                    <span class="activity-summary-dot">•</span>
                    <span class="activity-summary-text">Clean: <?= $todayClean ?> · Used: <?= $todayDirty ?> · In Progress: <?= $todayProgress ?></span>
                </div>
                <button type="button" class="activity-toggle-btn" id="btnToggleActivity" onclick="event.stopPropagation(); toggleActivityPanel();">
                    <span id="activityToggleText">View Full Log</span>
                </button>
            </div>

            <!-- Compact View: Latest 5 Entries -->
            <div id="activityCompactContainer">
                <table class="activity-table-compact">
                    <thead>
                        <tr>
                            <th>Time</th>
                            <th>Room</th>
                            <th>Status Change</th>
                            <th>Updated By</th>
                            <th>Notes</th>
                        </tr>
                    </thead>
                    <tbody id="activityTbody">
                        <?php 
                            $compactLogs = array_slice($logs, 0, 5);
                            $sMap = ['clean'=>'Clean', 'used'=>'Used', 'dirty'=>'Used', 'in_progress'=>'In Progress'];
                            $bMap = ['clean'=>'clean', 'used'=>'used', 'dirty'=>'dirty', 'in_progress'=>'progress'];
                        ?>
                        <?php if (empty($compactLogs)): ?>
                            <tr><td colspan="5" style="text-align:center; padding: 24px; color:var(--hk-text-secondary);">No recent housekeeping activity.</td></tr>
                        <?php else: ?>
                            <?php foreach ($compactLogs as $log): ?>
                                <?php 
                                    $newS = $sMap[$log['status']] ?? '-';
                                    $oldS = $log['old_status'] ? ($sMap[$log['old_status']] ?? '-') : '-';
                                ?>
                                <tr class="log-row" data-room="<?= htmlspecialchars(strtolower($log['room_number'])) ?>" data-status="<?= $log['status'] ?>">
                                    <td style="white-space:nowrap; color:var(--hk-text-secondary);"><?= time_elapsed_string($log['updated_at']) ?></td>
                                    <td style="font-weight:600;">Room <?= htmlspecialchars($log['room_number']) ?></td>
                                    <td>
                                        <span class="hk-badge hk-badge-<?= $bMap[$log['status']] ?? 'clean' ?>"><?= $newS ?></span>
                                    </td>
                                    <td><?= htmlspecialchars($log['updated_by_name'] ?? 'System') ?></td>
                                    <td style="color:var(--hk-text-secondary);"><?= htmlspecialchars($log['notes'] ?: '-') ?></td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>

            <!-- Expanded View with all 50 entries and filters (hidden by default) -->
            <div id="activityExpandedContainer" style="display:none; padding: 12px 18px; border-top: 1px solid var(--hk-border);">
                <div style="display:flex; gap:10px; margin-bottom:12px; flex-wrap:wrap;">
                    <input type="text" id="logSearch" class="hk-search-input" placeholder="Filter log..." style="width:200px;">
                    <select id="logStatusFilter" class="hk-select">
                        <option value="all">All Statuses</option>
                        <option value="used">Used</option>
                        <option value="in_progress">In Progress</option>
                        <option value="clean">Clean</option>
                    </select>
                </div>
                <div style="max-height: 320px; overflow-y:auto;">
                    <table class="activity-table-compact" id="fullLogTable">
                        <thead>
                            <tr>
                                <th>Time</th>
                                <th>Room</th>
                                <th>Status Change</th>
                                <th>Updated By</th>
                                <th>Notes</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($logs as $log): ?>
                                <?php 
                                    $newS = $sMap[$log['status']] ?? '-';
                                    $oldS = $log['old_status'] ? ($sMap[$log['old_status']] ?? '-') : '-';
                                ?>
                                <tr class="full-log-row" data-room="<?= htmlspecialchars(strtolower($log['room_number'])) ?>" data-status="<?= $log['status'] ?>">
                                    <td style="white-space:nowrap; color:var(--hk-text-secondary);"><?= time_elapsed_string($log['updated_at']) ?></td>
                                    <td style="font-weight:600;">Room <?= htmlspecialchars($log['room_number']) ?></td>
                                    <td>
                                        <span class="hk-badge hk-badge-<?= $bMap[$log['status']] ?? 'clean' ?>"><?= $newS ?></span>
                                    </td>
                                    <td><?= htmlspecialchars($log['updated_by_name'] ?? 'System') ?></td>
                                    <td style="color:var(--hk-text-secondary);"><?= htmlspecialchars($log['notes'] ?: '-') ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- 1. Housekeeper Assignment Modal -->
<div id="assignModal" class="modal-overlay">
    <div class="modal-card">
        <div class="modal-header">
            <h3 class="modal-title" id="assignModalTitle">Assign Housekeeper</h3>
            <button type="button" class="modal-close-btn" onclick="closeAssignModal()">&times;</button>
        </div>
        <div class="modal-body">
            <?php if (!empty($staffMembers)): ?>
                <div>
                    <label style="display:block; font-size:11.5px; font-weight:600; color:var(--hk-text-secondary); text-transform:uppercase; margin-bottom:6px;">Select Housekeeper</label>
                    <select id="assignStaffSelect" class="modal-input-select">
                        <option value="0">-- Unassigned --</option>
                        <?php foreach ($staffMembers as $staff): ?>
                            <option value="<?= $staff['id'] ?>"><?= htmlspecialchars($staff['name']) ?> (<?= ucfirst($staff['role']) ?>)</option>
                        <?php endforeach; ?>
                    </select>
                </div>
            <?php else: ?>
                <div style="text-align:center; padding: 12px 6px;">
                    <div style="width: 42px; height: 42px; border-radius: 50%; background: var(--hk-surface-subtle); border: 1px solid var(--hk-border); display: inline-flex; align-items: center; justify-content: center; margin-bottom: 12px; color: var(--hk-text-muted);">
                        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><line x1="17" y1="11" x2="23" y2="11"/></svg>
                    </div>
                    <div style="font-weight: 600; font-size: 14px; color: var(--hk-text-primary); margin-bottom: 6px;">No Housekeeping Staff Directory</div>
                    <p style="font-size: 12.5px; color: var(--hk-text-secondary); margin: 0; line-height: 1.5;">
                        Staff accounts must be registered with the housekeeping role before they can be assigned to rooms. General guest accounts cannot be assigned.
                    </p>
                </div>
                <input type="hidden" id="assignStaffSelect" value="0">
            <?php endif; ?>
            <input type="hidden" id="assignRoomId" value="">
        </div>
        <div class="modal-footer">
            <button type="button" class="btn-modal-cancel" onclick="closeAssignModal()"><?= !empty($staffMembers) ? 'Cancel' : 'Close' ?></button>
            <?php if (!empty($staffMembers)): ?>
                <button type="button" class="btn-modal-save" onclick="saveStaffAssignment()">Save</button>
            <?php endif; ?>
        </div>
    </div>
</div>

<!-- 2. Note Modal -->
<div id="noteModal" class="modal-overlay">
    <div class="modal-card">
        <div class="modal-header">
            <h3 class="modal-title" id="noteModalTitle">Housekeeping Note</h3>
            <button type="button" class="modal-close-btn" onclick="closeNoteModal()">&times;</button>
        </div>
        <div class="modal-body">
            <div>
                <label style="display:block; font-size:11.5px; font-weight:600; color:var(--hk-text-secondary); text-transform:uppercase; margin-bottom:6px;">Instructions / Details</label>
                <textarea id="noteInputText" class="modal-textarea" rows="3" placeholder="e.g. Extra towels requested, hypoallergenic linen..."></textarea>
            </div>
            <div>
                <div style="font-size:11px; font-weight:600; color:var(--hk-text-secondary); margin-bottom:5px;">Quick Presets:</div>
                <div class="chip-suggestions">
                    <span class="chip-tag" onclick="appendNote('Hypoallergenic bedding')">Hypoallergenic bedding</span>
                    <span class="chip-tag" onclick="appendNote('Extra towels requested')">Extra towels</span>
                    <span class="chip-tag" onclick="appendNote('Deep clean scheduled')">Deep clean</span>
                    <span class="chip-tag" onclick="appendNote('Late checkout')">Late checkout</span>
                    <span class="chip-tag" onclick="appendNote('Do not disturb')">Do not disturb</span>
                </div>
            </div>
            <input type="hidden" id="noteRoomId" value="">
        </div>
        <div class="modal-footer">
            <button type="button" class="btn-modal-cancel" onclick="closeNoteModal()">Cancel</button>
            <button type="button" class="btn-modal-save" onclick="saveRoomNote()">Save Note</button>
        </div>
    </div>
</div>

<!-- 3. Slide-over Room Details Drawer -->
<div class="drawer-overlay" id="drawerOverlay" onclick="closeDrawer()"></div>
<div class="drawer-panel" id="roomDrawer">
    <div class="drawer-loader">
        <div class="drawer-spinner"></div>
        <span>Loading room details & calendar...</span>
    </div>
</div>

<!-- API-driven controls removed from this copy. -->
</body>
</html>
