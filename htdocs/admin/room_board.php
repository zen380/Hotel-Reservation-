<?php
require_once __DIR__.'/../includes/stays.php';
require_once '../config/db.php';
require_once '../includes/auth.php';
requireLogin(); requireAdmin();
require_once __DIR__.'/../includes/admin_operations.php';

$today = date('Y-m-d');

// One current inventory snapshot powers both counters and room cards.
$adminRoomSnapshot=adminRoomSnapshot($pdo);
$rooms=adminApplyRoomSnapshot($adminRoomSnapshot['rooms'],$adminRoomSnapshot);
$upcomingMap=[];
foreach($adminRoomSnapshot['states'] as $id=>$state) {
    if($state['next']) $upcomingMap[$id]=['next_res_id'=>$state['next']['id'],'next_check_in'=>$state['next']['starts_at'],'next_check_out'=>$state['next']['ends_at'],'next_guest'=>$state['next']['guest_name']];
}

// 3. Prepare 7-Day Timeline for Hotel Overview
$timelineDates = [];
for ($i = 0; $i < 7; $i++) {
    $timelineDates[] = date('Y-m-d', strtotime("+$i days", strtotime($today)));
}
$tEnd = end($timelineDates);
$all7DayRes = $pdo->query("
    SELECT r.*, u.name as guest_name
    FROM reserva_reservations r
    JOIN reserva_users u ON r.user_id = u.id
    WHERE r.status IN ('confirmed', 'checked_in', 'pending')
    AND r.check_in <= '$tEnd' AND (r.check_out >= '$today' OR r.status='checked_in') AND r.needs_review=0
    AND (r.status<>'pending' OR r.hold_expires_at>NOW() OR EXISTS(SELECT 1 FROM reserva_payments p WHERE p.reservation_id=r.id AND p.status='paid'))
")->fetchAll(PDO::FETCH_ASSOC);

$roomTimelineMap = [];
foreach ($all7DayRes as $res) {
    foreach ($timelineDates as $tDate) {
        $displayEnd=$res['status']==='checked_in'?max($res['check_out'],$today):$res['check_out'];
        if ($tDate >= $res['check_in'] && $tDate <= $displayEnd) {
            $roomTimelineMap[$res['room_id']][$tDate][] = $res;
        }
    }
}

// 4. Calculate Property Status Counts & Filter Options
$totalRooms = count($rooms);
$vacant = 0; $occupied = 0; $reserved = 0; $needsCleaning = 0; $cleaning = 0; $maintenance = 0;
$roomTypes = [];
$floors = [];

foreach ($rooms as $r) {
    if(!in_array($r['room_type'],$roomTypes)) $roomTypes[]=$r['room_type'];
    if(!in_array($r['floor'],$floors)) $floors[]=$r['floor'];
}
$vacant=$adminRoomSnapshot['counts']['vacant']; $occupied=$adminRoomSnapshot['counts']['occupied'];
$reserved=$adminRoomSnapshot['counts']['reserved']; $needsCleaning=$adminRoomSnapshot['counts']['used'];
$cleaning=$adminRoomSnapshot['counts']['cleaning']; $maintenance=$adminRoomSnapshot['counts']['maintenance'];
$occupancyRate = $totalRooms > 0 ? round(($occupied / $totalRooms) * 100) : 0;
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <?php require_once __DIR__ . '/../includes/favicon.php'; echo reservaFaviconLinks('../'); ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Room Availability & Status - RESERVA Admin</title>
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

            --color-cleaning: #ca8a04;
            --color-cleaning-bg: rgba(202, 138, 4, 0.1);
            --color-cleaning-border: rgba(202, 138, 4, 0.2);

            --color-maint: #7c3aed;
            --color-maint-bg: rgba(124, 58, 237, 0.1);
            --color-maint-border: rgba(124, 58, 237, 0.2);
            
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

        .board-container {
            max-width: 1440px;
            margin: 0 auto;
            padding: 0 0 48px 0;
        }

        .admin-topbar-floating {
            margin-bottom: 4px !important;
            padding-bottom: 10px !important;
        }

        /* ── HEADER ── */
        .board-header {
            display: flex;
            justify-content: space-between;
            align-items: flex-start;
            margin-bottom: 20px;
            gap: 16px;
            flex-wrap: wrap;
        }

        .bh-eyebrow {
            font-size: 11px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.8px;
            color: var(--gold-primary);
            margin-bottom: 4px;
        }

        .bh-title {
            font-family: 'Playfair Display', Georgia, serif;
            font-size: 26px;
            font-weight: 700;
            color: var(--pms-text-main);
            margin: 0;
            line-height: 1.2;
        }

        .bh-actions {
            display: flex;
            gap: 10px;
            align-items: center;
        }

        .btn-gold-action {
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
        .btn-gold-action:hover {
            background: var(--gold-primary);
            border-color: var(--gold-primary);
            color: #1e1b2e;
        }

        .btn-secondary-action {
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
        .btn-secondary-action:hover {
            background: var(--pms-surface-subtle);
            border-color: #cbd5e1;
        }

        /* ── 1. COMPACT PROPERTY STATUS SUMMARY BANNER ── */
        .property-status-card {
            background: var(--pms-surface);
            border: 1px solid var(--pms-border);
            border-radius: var(--radius-lg);
            padding: 14px 18px;
            margin-bottom: 20px;
            box-shadow: 0 1px 3px rgba(0, 0, 0, 0.02);
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 20px;
            flex-wrap: wrap;
        }

        .psc-left {
            display: flex;
            align-items: center;
            gap: 12px;
            padding-right: 18px;
            border-right: 1px solid var(--pms-border-divider);
        }

        @media (max-width: 900px) {
            .psc-left {
                border-right: none;
                padding-right: 0;
            }
        }

        .psc-occ-pct {
            font-size: 22px;
            font-weight: 800;
            color: var(--pms-text-main);
            line-height: 1;
        }

        .psc-occ-label {
            font-size: 12px;
            font-weight: 600;
            color: var(--pms-text-muted);
        }

        .psc-occ-track {
            width: 100px;
            height: 5px;
            background: var(--pms-surface-subtle);
            border-radius: 99px;
            overflow: hidden;
            margin-top: 4px;
        }

        .psc-occ-bar {
            height: 100%;
            background: var(--gold-primary);
            border-radius: 99px;
            transition: width 0.4s ease;
        }

        /* Balanced Status Strip with Richer Visual Weight */
        .psc-strip {
            display: flex;
            align-items: center;
            gap: 10px;
            flex-wrap: wrap;
            flex-grow: 1;
        }

        .psc-pill {
            display: inline-flex;
            align-items: center;
            gap: 7px;
            background: var(--pms-surface-subtle);
            border: 1px solid var(--pms-border);
            padding: 6px 12px;
            border-radius: 8px;
            font-size: 12px;
            transition: all 0.15s ease;
        }
        .psc-pill.alert {
            background: var(--color-dirty-bg);
            border-color: var(--color-dirty-border);
        }

        .psc-dot {
            width: 7px;
            height: 7px;
            border-radius: 50%;
        }
        .psc-dot.vacant { background: var(--color-vacant); }
        .psc-dot.occupied { background: var(--color-occupied); }
        .psc-dot.reserved { background: var(--color-reserved); }
        .psc-dot.used, .psc-dot.dirty { background: var(--color-dirty); }
        .psc-dot.cleaning { background: var(--color-cleaning); }
        .psc-dot.maint { background: var(--color-maint); }

        .psc-name {
            color: var(--pms-text-muted);
            font-weight: 600;
        }

        .psc-count {
            font-size: 14px;
            font-weight: 800;
            color: var(--pms-text-main);
        }
        .psc-pill.alert .psc-count {
            color: var(--color-dirty);
        }

        /* ── 2. TOOLBAR & CONTROLS ── */
        .board-toolbar {
            background: var(--pms-surface);
            border: 1px solid var(--pms-border);
            border-radius: var(--radius-lg);
            padding: 12px 16px;
            margin-bottom: 16px;
            box-shadow: 0 1px 3px rgba(0, 0, 0, 0.02);
            display: flex;
            flex-direction: column;
            gap: 10px;
        }

        .toolbar-top-row {
            display: flex;
            gap: 10px;
            align-items: center;
            flex-wrap: wrap;
        }

        .search-box {
            flex-grow: 1;
            min-width: 220px;
            position: relative;
        }

        .search-input {
            width: 100%;
            padding: 8px 14px 8px 34px;
            border: 1px solid var(--pms-border);
            border-radius: var(--radius-sm);
            font-size: 13px;
            background: var(--pms-surface-subtle);
            color: var(--pms-text-main);
            outline: none;
            transition: all 0.15s ease;
            box-sizing: border-box;
        }
        .search-input:focus {
            background: #FFFFFF;
            border-color: var(--gold-primary);
            box-shadow: 0 0 0 2px rgba(200, 169, 81, 0.15);
        }

        .search-icon {
            position: absolute;
            left: 10px;
            top: 50%;
            transform: translateY(-50%);
            color: var(--pms-text-muted);
            pointer-events: none;
        }

        .filter-select {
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
        .filter-select:hover, .filter-select:focus {
            border-color: var(--gold-primary);
        }

        /* View Mode Toggle */
        .view-mode-group {
            display: inline-flex;
            background: var(--pms-surface-subtle);
            border: 1px solid var(--pms-border);
            border-radius: var(--radius-sm);
            padding: 2px;
            gap: 2px;
        }

        .btn-view-toggle {
            background: transparent;
            border: none;
            padding: 5px 12px;
            border-radius: 4px;
            font-size: 12px;
            font-weight: 600;
            color: var(--pms-text-muted);
            cursor: pointer;
            transition: all 0.15s ease;
            display: inline-flex;
            align-items: center;
            gap: 5px;
        }
        .btn-view-toggle.active {
            background: #FFFFFF;
            color: var(--pms-text-main);
            box-shadow: 0 1px 3px rgba(0, 0, 0, 0.08);
        }

        /* Active Filter Chips */
        .chips-container {
            display: flex;
            align-items: center;
            gap: 8px;
            flex-wrap: wrap;
            padding-top: 6px;
            border-top: 1px solid var(--pms-border-divider);
        }

        .chip {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            background: var(--pms-surface-subtle);
            border: 1px solid var(--pms-border);
            padding: 3px 8px;
            border-radius: 99px;
            font-size: 11px;
            font-weight: 600;
            color: var(--pms-text-main);
        }

        .chip-remove {
            background: none;
            border: none;
            color: var(--pms-text-muted);
            cursor: pointer;
            padding: 0;
            font-size: 14px;
            line-height: 1;
            display: flex;
            align-items: center;
        }
        .chip-remove:hover {
            color: #DC2626;
        }

        .clear-all-link {
            font-size: 11px;
            font-weight: 600;
            color: #DC2626;
            cursor: pointer;
            text-decoration: underline;
            margin-left: 4px;
        }

        /* ── 3. REDESIGNED ROOM CARDS GRID ── */
        .room-cards-grid {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 18px;
        }

        @media (max-width: 1180px) {
            .room-cards-grid {
                grid-template-columns: repeat(2, 1fr);
            }
        }
        @media (max-width: 680px) {
            .room-cards-grid {
                grid-template-columns: 1fr;
            }
        }

        /* Individual Room Card */
        .rc-card {
            background: var(--pms-surface);
            border: 1px solid var(--pms-border);
            border-radius: var(--radius-lg);
            display: flex;
            flex-direction: column;
            justify-content: space-between;
            min-height: 220px;
            transition: all 0.2s ease;
            box-shadow: 0 1px 3px rgba(0, 0, 0, 0.02);
            position: relative;
            cursor: pointer;
        }
        .rc-card:hover {
            border-color: #cbd5e1;
            box-shadow: 0 8px 20px rgba(0, 0, 0, 0.05);
            transform: translateY(-2px);
        }

        /* Card Top Header */
        .rc-top {
            padding: 16px 16px 12px 16px;
            border-bottom: 1px solid var(--pms-border-divider);
            display: flex;
            justify-content: space-between;
            align-items: flex-start;
            gap: 8px;
        }

        .rc-room-title {
            font-size: 20px;
            font-weight: 800;
            color: var(--pms-text-main);
            line-height: 1.1;
        }

        .rc-room-meta {
            font-size: 12px;
            color: var(--pms-text-muted);
            margin-top: 3px;
        }

        /* Status Pills */
        .rc-status-pill {
            padding: 3px 9px;
            border-radius: 6px;
            font-size: 11px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.4px;
            white-space: nowrap;
        }
        .rc-status-pill.vacant { background: var(--color-vacant-bg); color: var(--color-vacant); border: 1px solid var(--color-vacant-border); }
        .rc-status-pill.occupied { background: var(--color-occupied-bg); color: var(--color-occupied); border: 1px solid var(--color-occupied-border); }
        .rc-status-pill.reserved { background: var(--color-reserved-bg); color: var(--color-reserved); border: 1px solid var(--color-reserved-border); }
        .rc-status-pill.used, .rc-status-pill.dirty { background: var(--color-dirty-bg); color: var(--color-dirty); border: 1px solid var(--color-dirty-border); }
        .rc-status-pill.cleaning { background: var(--color-cleaning-bg); color: var(--color-cleaning); border: 1px solid var(--color-cleaning-border); }
        .rc-status-pill.maint { background: var(--color-maint-bg); color: var(--color-maint); border: 1px solid var(--color-maint-border); }

        /* Card Middle Content Body */
        .rc-body {
            padding: 14px 16px;
            flex-grow: 1;
            display: flex;
            flex-direction: column;
            justify-content: center;
        }

        .rc-guest-name {
            font-size: 14px;
            font-weight: 700;
            color: var(--pms-text-main);
            margin-bottom: 4px;
            display: flex;
            align-items: center;
            gap: 6px;
        }

        .rc-dates-row {
            font-size: 12px;
            color: var(--pms-text-muted);
            display: flex;
            align-items: center;
            gap: 5px;
            margin-bottom: 8px;
        }

        .rc-info-grid {
            display: flex;
            justify-content: space-between;
            align-items: center;
            font-size: 12px;
            margin-top: 6px;
            padding-top: 6px;
            border-top: 1px solid var(--pms-border-divider);
        }

        /* Scannable Operational Warning Badges */
        .rc-warn-tag {
            font-size: 11px;
            font-weight: 700;
            padding: 2px 7px;
            border-radius: 4px;
            letter-spacing: 0.2px;
            display: inline-block;
        }
        .rc-warn-tag.overdue {
            background: var(--color-dirty-bg);
            color: var(--color-dirty);
            border: 1px solid var(--color-dirty-border);
        }
        .rc-warn-tag.leaving {
            background: var(--color-reserved-bg);
            color: var(--color-reserved);
            border: 1px solid var(--color-reserved-border);
        }
        .rc-warn-tag.arriving {
            background: var(--color-occupied-bg);
            color: var(--color-occupied);
            border: 1px solid var(--color-occupied-border);
        }
        .rc-warn-tag.in-house {
            background: rgba(100, 116, 139, 0.1);
            color: #475569;
            border: 1px solid rgba(100, 116, 139, 0.2);
        }

        /* Vacant Room Details */
        .rc-vacant-state {
            display: flex;
            flex-direction: column;
            gap: 4px;
        }
        .rc-ready-label {
            font-size: 13px;
            font-weight: 600;
            color: var(--color-vacant);
            display: flex;
            align-items: center;
            gap: 5px;
        }
        .rc-next-res {
            font-size: 12px;
            color: var(--pms-text-muted);
        }
        .rc-next-res strong {
            color: var(--pms-text-main);
        }

        /* Card Footer: One Contextual Action + Overflow */
        .rc-footer {
            padding: 10px 16px 14px 16px;
            border-top: 1px solid var(--pms-border-divider);
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 8px;
        }

        .btn-card-contextual {
            flex-grow: 1;
            padding: 7px 12px;
            border-radius: var(--radius-sm);
            font-size: 12px;
            font-weight: 600;
            text-align: center;
            text-decoration: none;
            transition: all 0.15s ease;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 5px;
        }
        .btn-card-contextual.primary {
            background: var(--pms-surface-subtle);
            border: 1px solid var(--pms-border);
            color: var(--pms-text-main);
        }
        .btn-card-contextual.primary:hover {
            border-color: var(--gold-primary);
            color: var(--gold-primary);
            background: #FFFFFF;
        }
        .btn-card-contextual.gold {
            background: #1e1b2e;
            color: #FFFFFF;
            border: 1px solid #1e1b2e;
        }
        .btn-card-contextual.gold:hover {
            background: var(--gold-primary);
            border-color: var(--gold-primary);
            color: #1e1b2e;
        }

        /* Overflow Menu Dropdown */
        .overflow-wrap {
            position: relative;
        }

        .btn-overflow-trigger {
            width: 32px;
            height: 32px;
            border-radius: var(--radius-sm);
            border: 1px solid var(--pms-border);
            background: var(--pms-surface);
            color: var(--pms-text-muted);
            display: flex;
            align-items: center;
            justify-content: center;
            cursor: pointer;
            transition: all 0.15s ease;
            font-size: 15px;
            line-height: 1;
        }
        .btn-overflow-trigger:hover {
            border-color: var(--gold-primary);
            color: var(--gold-primary);
        }

        .overflow-menu {
            display: none;
            position: absolute;
            bottom: calc(100% + 6px);
            right: 0;
            width: 170px;
            background: #FFFFFF;
            border: 1px solid var(--pms-border);
            border-radius: var(--radius-sm);
            box-shadow: 0 10px 25px rgba(0, 0, 0, 0.1);
            padding: 4px;
            z-index: 50;
        }
        .overflow-wrap.active .overflow-menu {
            display: block;
        }

        .overflow-item {
            display: flex;
            align-items: center;
            gap: 8px;
            padding: 7px 10px;
            font-size: 12px;
            font-weight: 500;
            color: var(--pms-text-main);
            text-decoration: none;
            border-radius: 4px;
            transition: background 0.12s ease;
            cursor: pointer;
            width: 100%;
            box-sizing: border-box;
            background: none;
            border: none;
            text-align: left;
        }
        .overflow-item:hover {
            background: var(--pms-surface-subtle);
            color: var(--gold-primary);
        }

        /* ── 4. HOTEL 7-DAY TIMELINE VIEW ── */
        .timeline-view-container {
            display: none;
            background: var(--pms-surface);
            border: 1px solid var(--pms-border);
            border-radius: var(--radius-lg);
            overflow: hidden;
            box-shadow: 0 1px 3px rgba(0, 0, 0, 0.02);
        }

        .tv-table {
            width: 100%;
            border-collapse: collapse;
            font-size: 12px;
        }
        .tv-table th, .tv-table td {
            border: 1px solid var(--pms-border);
            padding: 10px 8px;
            text-align: center;
        }
        .tv-table th {
            background: var(--pms-surface-subtle);
            font-weight: 700;
            color: var(--pms-text-muted);
        }
        .tv-table th.room-col {
            text-align: left;
            width: 160px;
            padding-left: 14px;
        }
        .tv-table td.room-cell {
            text-align: left;
            font-weight: 700;
            color: var(--pms-text-main);
            padding-left: 14px;
        }
        .tv-cell-booked {
            background: var(--color-occupied-bg);
            color: var(--color-occupied);
            font-weight: 600;
            border-radius: 4px;
            padding: 4px 6px;
            font-size: 11px;
            cursor: pointer;
        }
        .tv-cell-vacant {
            color: var(--color-vacant);
            font-size: 11px;
            font-weight: 500;
        }

        /* ── 5. DRAWER SLIDE-OVER ── */
        .pms-drawer-overlay {
            position: fixed;
            inset: 0;
            background: rgba(15, 23, 42, 0.4);
            backdrop-filter: blur(2px);
            z-index: 9998;
            opacity: 0;
            pointer-events: none;
            transition: opacity 0.25s ease;
        }
        .pms-drawer-overlay.open {
            opacity: 1;
            pointer-events: auto;
        }

        .pms-drawer {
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
        .pms-drawer.open {
            right: 0;
        }

        @media (max-width: 768px) {
            .pms-drawer {
                width: 100vw;
            }
        }

        .drawer-loader {
            display: flex;
            align-items: center;
            justify-content: center;
            height: 320px;
            color: var(--pms-text-muted);
            font-size: 13px;
            gap: 10px;
        }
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
        <div class="board-container">
            
            <!-- PAGE HEADER -->
            <header class="board-header">
                <div>
                    <div class="bh-eyebrow" style="color: #C8A951 !important;">ROOM AVAILABILITY & OPERATIONS</div>
                    <h1 class="bh-title">Property Room Board</h1>
                </div>
                <div class="bh-actions">
                    <a href="walkin.php" class="btn-gold-action">
                        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
                        <span>Walk-in Reservation</span>
                    </a>
                    <a href="housekeeping.php" class="btn-secondary-action">
                        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M2 4v16"/><path d="M2 8h18a2 2 0 0 1 2 2v10"/><path d="M2 17h20"/><path d="M6 8v9"/></svg>
                        <span>Housekeeping Queue</span>
                    </a>
                    <div class="admin-desktop-notif-host" id="adminDesktopNotifHost">
                        <?php include '../includes/notifications_dropdown.php'; ?>
                    </div>
                </div>
            </header>

            <!-- 1. PROPERTY STATUS SUMMARY (Balanced Occupancy + Richer Status Counts) -->
            <section data-admin-enter class="property-status-card">
                <div class="psc-left">
                    <div class="psc-occ-pct"><?= $occupancyRate ?>%</div>
                    <div>
                        <div class="psc-occ-label">Occupancy (<?= $occupied ?> of <?= $totalRooms ?> rooms)</div>
                        <div class="psc-occ-track">
                            <div class="psc-occ-bar" style="width: <?= $occupancyRate ?>%;"></div>
                        </div>
                    </div>
                </div>

                <div class="psc-strip">
                    <div class="psc-pill">
                        <span class="psc-dot vacant"></span>
                        <span class="psc-name">Vacant:</span>
                        <span class="psc-count"><span data-admin-count="<?= (float) ($vacant) ?>" data-admin-format="number" data-admin-decimals="<?= strlen(explode('.', (string) ($vacant))[1] ?? '') ?>"><?= $vacant ?></span></span>
                    </div>
                    <div class="psc-pill">
                        <span class="psc-dot occupied"></span>
                        <span class="psc-name">Occupied:</span>
                        <span class="psc-count"><span data-admin-count="<?= (float) ($occupied) ?>" data-admin-format="number" data-admin-decimals="<?= strlen(explode('.', (string) ($occupied))[1] ?? '') ?>"><?= $occupied ?></span></span>
                    </div>
                    <div class="psc-pill">
                        <span class="psc-dot reserved"></span>
                        <span class="psc-name">Reserved:</span>
                        <span class="psc-count"><span data-admin-count="<?= (float) ($reserved) ?>" data-admin-format="number" data-admin-decimals="<?= strlen(explode('.', (string) ($reserved))[1] ?? '') ?>"><?= $reserved ?></span></span>
                    </div>
                    <div class="psc-pill <?= $needsCleaning > 0 ? 'alert' : '' ?>">
                        <span class="psc-dot used"></span>
                        <span class="psc-name">Used:</span>
                        <span class="psc-count"><span data-admin-count="<?= (float) ($needsCleaning) ?>" data-admin-format="number" data-admin-decimals="<?= strlen(explode('.', (string) ($needsCleaning))[1] ?? '') ?>"><?= $needsCleaning ?></span></span>
                    </div>
                    <div class="psc-pill">
                        <span class="psc-dot cleaning"></span>
                        <span class="psc-name">Cleaning:</span>
                        <span class="psc-count"><span data-admin-count="<?= (float) ($cleaning) ?>" data-admin-format="number" data-admin-decimals="<?= strlen(explode('.', (string) ($cleaning))[1] ?? '') ?>"><?= $cleaning ?></span></span>
                    </div>
                    <div class="psc-pill">
                        <span class="psc-dot maint"></span>
                        <span class="psc-name">Maintenance:</span>
                        <span class="psc-count"><span data-admin-count="<?= (float) ($maintenance) ?>" data-admin-format="number" data-admin-decimals="<?= strlen(explode('.', (string) ($maintenance))[1] ?? '') ?>"><?= $maintenance ?></span></span>
                    </div>
                </div>
            </section>

            <!-- 2. SEARCH, FILTERS & VIEW MODE SWITCHER -->
            <section class="board-toolbar">
                <div class="toolbar-top-row">
                    <div class="search-box">
                        <svg class="search-icon" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
                        <input type="text" id="searchInput" class="search-input" placeholder="Search room #, guest name, or Res #..." oninput="applyFilters()">
                    </div>

                    <select id="floorFilter" class="filter-select" onchange="applyFilters()">
                        <option value="all">All Floors</option>
                        <?php foreach ($floors as $fl): ?>
                            <option value="<?= htmlspecialchars($fl) ?>"><?= htmlspecialchars($fl) ?></option>
                        <?php endforeach; ?>
                    </select>

                    <select id="typeFilter" class="filter-select" onchange="applyFilters()">
                        <option value="all">All Room Types</option>
                        <?php foreach ($roomTypes as $rt): ?>
                            <option value="<?= htmlspecialchars($rt) ?>"><?= htmlspecialchars($rt) ?></option>
                        <?php endforeach; ?>
                    </select>

                    <select id="statusFilter" class="filter-select" onchange="applyFilters()">
                        <option value="all">All Statuses</option>
                        <option value="vacant">Vacant</option>
                        <option value="occupied">Occupied</option>
                        <option value="reserved">Reserved</option>
                        <option value="used">Used</option>
                        <option value="cleaning">Cleaning</option>
                        <option value="maintenance">Maintenance</option>
                    </select>

                    <div class="view-mode-group">
                        <button type="button" id="tabCards" class="btn-view-toggle active" onclick="switchView('cards')">
                            <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="3" width="7" height="7"/><rect x="14" y="3" width="7" height="7"/><rect x="14" y="14" width="7" height="7"/><rect x="3" y="14" width="7" height="7"/></svg>
                            <span>Cards</span>
                        </button>
                        <button type="button" id="tabTimeline" class="btn-view-toggle" onclick="switchView('timeline')">
                            <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="3" y1="6" x2="21" y2="6"/><line x1="3" y1="12" x2="21" y2="12"/><line x1="3" y1="18" x2="21" y2="18"/></svg>
                            <span>7-Day Overview</span>
                        </button>
                    </div>
                </div>

                <!-- Active Filter Chips -->
                <div class="chips-container" id="chipsContainer" style="display:none;"></div>
            </section>

            <!-- 3. ROOM CARDS GRID (Default View) -->
            <div class="room-cards-grid" id="cardsView">
                <?php foreach ($rooms as $room): 
                    $rStatus = $room['status'];
                    $hkStatus = $room['housekeeping_status'];
                    $resStatus = $room['res_status'];
                    $hasGuest = !empty($room['guest_name']);
                    
                    $visualStatus=$room['operational_state'];
                    $statusLabel=['vacant'=>'Available now','occupied'=>'Occupied','reserved'=>'Reserved now','used'=>'Turnover needed','cleaning'=>'Cleaning','maintenance'=>'Maintenance'][$visualStatus];

                    // Payment Status
                    $tot = $room['total_amount'] ?? 0;
                    $pd = $room['total_paid'] ?? 0;
                    $isPaid = ($tot > 0 && $pd >= $tot);

                    // Operational Dates & Overdue
                    $daysDiff = 0;
                    $isOverdue = false;
                    $isLeavingToday = false;
                    $isArrivingToday = false;

                    if ($hasGuest && $resStatus === 'checked_in' && $room['check_out']) {
                        $cOut = new DateTime($room['check_out']);
                        $cOut->setTime(0, 0, 0);
                        $tDate = new DateTime($today);
                        $tDate->setTime(0, 0, 0);
                        $diff = $tDate->diff($cOut);
                        $daysDiff = $diff->invert ? -$diff->days : $diff->days;

                        if (stayBounds($room)[1] < stayNow()) {
                            $isOverdue = true;
                        } elseif ($daysDiff === 0) {
                            $isLeavingToday = true;
                        }
                    }

                    if ($hasGuest && $room['check_in'] === $today && $resStatus === 'confirmed') {
                        $isArrivingToday = true;
                    }

                    // Next Reservation for Vacant Rooms
                    $nextRes = $upcomingMap[$room['id']] ?? null;

                    // Search String (room #, type, guest name, reservation id)
                    $searchTerms = strtolower($room['room_number'] . ' ' . $room['room_type'] . ' ' . ($room['guest_name'] ?? '') . ' ' . ($room['reservation_id'] ? 'res-' . $room['reservation_id'] . ' ' . $room['reservation_id'] : ''));
                ?>
                <div data-admin-enter class="rc-card room-card-item" 
                     data-search="<?= htmlspecialchars($searchTerms) ?>" 
                     data-floor="<?= htmlspecialchars($room['floor']) ?>" 
                     data-type="<?= htmlspecialchars($room['room_type']) ?>" 
                     data-status="<?= $visualStatus ?>"
                     onclick="openDrawer(<?= $room['id'] ?>)">
                    
                    <!-- Top Bar: Room # + Status -->
                    <div class="rc-top">
                        <div>
                            <div class="rc-room-title">Room <?= htmlspecialchars($room['room_number']) ?></div>
                            <div class="rc-room-meta"><?= htmlspecialchars($room['room_type']) ?> · <?= $room['capacity'] ?> guests</div>
                        </div>
                        <span class="rc-status-pill <?= $visualStatus ?>"><?= $statusLabel ?></span>
                    </div>

                    <!-- Middle Content Body -->
                    <div class="rc-body">
                        <?php if ($hasGuest): ?>
                            <div class="rc-guest-name">
                                <span>👤</span>
                                <span><?= htmlspecialchars($room['guest_name']) ?></span>
                            </div>

                            <div class="rc-dates-row">
                                <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="4" width="18" height="18" rx="2" ry="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg>
                                <span><?= htmlspecialchars(stayDate($room)) ?> – <?= htmlspecialchars(stayDate($room,true)) ?></span>
                            </div>

                            <div class="rc-info-grid">
                                <div>
                                    <span style="color:var(--pms-text-muted);">Payment: </span>
                                    <strong style="<?= $isPaid ? 'color:var(--color-vacant);' : 'color:var(--color-dirty);' ?>">
                                        <?= $isPaid ? 'PAID' : 'UNPAID' ?>
                                    </strong>
                                </div>
                                <div>
                                    <?php if ($isOverdue): ?>
                                        <span class="rc-warn-tag overdue">Checkout overdue<?= abs($daysDiff)>0?' · '.abs($daysDiff).' day'.(abs($daysDiff)===1?'':'s'):'' ?></span>
                                    <?php elseif ($isLeavingToday): ?>
                                        <span class="rc-warn-tag leaving">Checkout · Today</span>
                                    <?php elseif ($isArrivingToday): ?>
                                        <span class="rc-warn-tag arriving">Arrival · Today</span>
                                    <?php elseif ($resStatus === 'checked_in'): ?>
                                        <span class="rc-warn-tag in-house">In-house stay</span>
                                    <?php else: ?>
                                        <span style="font-size:12px; color:var(--pms-text-muted);"><?= htmlspecialchars($room['operational_reason']) ?></span>
                                    <?php endif; ?>
                                </div>
                            </div>

                        <?php else: ?>
                            <!-- Vacant Room State with Next Reservation Context -->
                            <div class="rc-vacant-state">
                                <div class="rc-ready-label">
                                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="20 6 9 17 4 12"/></svg>
                                    <span><?= htmlspecialchars($room['operational_reason']) ?></span>
                                </div>
                                <div class="rc-next-res">
                                    <?php if ($nextRes): ?>
                                        Next reservation: <strong><?= date('M d', strtotime($nextRes['next_check_in'])) ?> · <?= htmlspecialchars($nextRes['next_guest']) ?></strong>
                                    <?php else: ?>
                                        No upcoming reservation
                                    <?php endif; ?>
                                </div>
                            </div>
                        <?php endif; ?>
                    </div>

                    <!-- Footer: Single Contextual Action + Overflow Menu -->
                    <div class="rc-footer" onclick="event.stopPropagation()">
                        <?php if ($visualStatus === 'used' || $visualStatus === 'dirty'): ?>
                            <a href="housekeeping.php?search=<?= urlencode($room['room_number']) ?>" class="btn-card-contextual primary">
                                <span>Assign Housekeeping</span>
                            </a>
                        <?php elseif ($hasGuest && ($isLeavingToday || $isOverdue)): ?>
                            <a href="reservations.php?search=<?= urlencode($room['reservation_id']) ?>" class="btn-card-contextual gold">
                                <span>Check Out Guest</span>
                            </a>
                        <?php elseif ($hasGuest && $isArrivingToday): ?>
                            <a href="reservations.php?search=<?= urlencode($room['reservation_id']) ?>" class="btn-card-contextual gold">
                                <span>Check In Guest</span>
                            </a>
                        <?php elseif ($hasGuest): ?>
                            <a href="reservations.php?search=<?= urlencode($room['reservation_id']) ?>" class="btn-card-contextual primary">
                                <span>View Reservation</span>
                            </a>
                        <?php elseif ($visualStatus==='vacant'): ?>
                            <a href="walkin.php?room=<?= $room['id'] ?>" class="btn-card-contextual primary">
                                <span>+ Create Reservation</span>
                            </a>
                        <?php endif; ?>

                        <!-- Overflow 3-Dot Menu -->
                        <div class="overflow-wrap" id="overflow-<?= $room['id'] ?>">
                            <button type="button" class="btn-overflow-trigger" onclick="toggleOverflow(<?= $room['id'] ?>, event)" title="More Options">•••</button>
                            <div class="overflow-menu">
                                <button type="button" class="overflow-item" onclick="openDrawer(<?= $room['id'] ?>)">
                                    <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><line x1="12" y1="16" x2="12" y2="12"/><line x1="12" y1="8" x2="12.01" y2="8"/></svg>
                                    <span>Room Details</span>
                                </button>
                                <button type="button" class="overflow-item" onclick="openDrawer(<?= $room['id'] ?>)">
                                    <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="4" width="18" height="18" rx="2" ry="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg>
                                    <span>Availability Calendar</span>
                                </button>
                                <a href="housekeeping.php?search=<?= urlencode($room['room_number']) ?>" class="overflow-item">
                                    <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M2 4v16"/><path d="M2 8h18a2 2 0 0 1 2 2v10"/><path d="M2 17h20"/><path d="M6 8v9"/></svg>
                                    <span>Housekeeping</span>
                                </a>
                                <a href="walkin.php?room=<?= $room['id'] ?>" class="overflow-item">
                                    <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M16 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="8.5" cy="7" r="4"/><line x1="20" y1="8" x2="20" y2="14"/><line x1="23" y1="11" x2="17" y2="11"/></svg>
                                    <span>Walk-in Booking</span>
                                </a>
                                <a href="rooms.php?search=<?= urlencode($room['room_number']) ?>" class="overflow-item">
                                    <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 0 1 0 2.83 2 2 0 0 1-2.83 0l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-2 2 2 2 0 0 1-2-2v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 0 1-2.83 0 2 2 0 0 1 0-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1-2-2 2 2 0 0 1 2-2h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 0 1 0-2.83 2 2 0 0 1 2.83 0l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 2-2 2 2 0 0 1 2 2v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 0 1 2.83 0 2 2 0 0 1 0 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 2 2 2 2 0 0 1-2 2h-.09a1.65 1.65 0 0 0-1.51 1z"/></svg>
                                    <span>Room Settings</span>
                                </a>
                            </div>
                        </div>
                    </div>

                </div>
                <?php endforeach; ?>
            </div>

            <!-- 4. 7-DAY HOTEL TIMELINE OVERVIEW (Toggle View) -->
            <div class="timeline-view-container" id="timelineView">
                <table class="tv-table">
                    <thead>
                        <tr>
                            <th class="room-col">Room</th>
                            <?php foreach ($timelineDates as $tDate): ?>
                                <th>
                                    <div><?= date('D', strtotime($tDate)) ?></div>
                                    <div style="font-size:14px; color:var(--pms-text-main);"><?= date('M j', strtotime($tDate)) ?></div>
                                </th>
                            <?php endforeach; ?>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($rooms as $room): ?>
                        <tr>
                            <td class="room-cell">
                                <div>Room <?= htmlspecialchars($room['room_number']) ?></div>
                                <div style="font-size:11px; font-weight:400; color:var(--pms-text-muted);"><?= htmlspecialchars($room['room_type']) ?></div>
                            </td>
                            <?php foreach ($timelineDates as $tDate): 
                                $cellResList = $roomTimelineMap[$room['id']][$tDate] ?? [];
                            ?>
                                <td>
                                    <?php if ($cellResList): foreach ($cellResList as $cellRes): ?>
                                        <div class="tv-cell-booked" title="<?= htmlspecialchars(stayDate($cellRes).' → '.stayDate($cellRes,true).' · '.stayLabel($cellRes)) ?>" onclick="openDrawer(<?= $room['id'] ?>)">
                                            <?= htmlspecialchars(explode(' ', $cellRes['guest_name'])[0]) ?><?php if (($cellRes['stay_type']??'overnight')==='short'): ?><br><?= stayBounds($cellRes)[0]->format('H:i') ?>–<?= stayBounds($cellRes)[1]->format('H:i') ?><?php endif; ?>
                                        </div>
                                    <?php endforeach; else: ?>
                                        <span class="tv-cell-vacant">Vacant</span>
                                    <?php endif; ?>
                                </td>
                            <?php endforeach; ?>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

        </div>
    </div>
</div>

<!-- 5. SLIDE-OVER ROOM DETAILS DRAWER CONTAINER -->
<div class="pms-drawer-overlay" id="drawerOverlay" onclick="closeDrawer()"></div>
<div class="pms-drawer" id="roomDrawer">
    <div class="drawer-loader">
        <div class="spinner"></div>
        <span>Loading room details & calendar...</span>
    </div>
</div>

<script>
// Search & Filter with Active Chips
function applyFilters() {
    let q = document.getElementById('searchInput').value.toLowerCase().trim();
    let f = document.getElementById('floorFilter').value;
    let t = document.getElementById('typeFilter').value;
    let s = document.getElementById('statusFilter').value;

    let items = document.querySelectorAll('.room-card-item');
    let visibleCount = 0;

    items.forEach(el => {
        let matchQ = !q || el.dataset.search.includes(q);
        let matchF = (f === 'all' || el.dataset.floor === f);
        let matchT = (t === 'all' || el.dataset.type === t);
        let matchS = (s === 'all' || el.dataset.status === s);

        if (matchQ && matchF && matchT && matchS) {
            el.style.display = 'flex';
            visibleCount++;
        } else {
            el.style.display = 'none';
        }
    });

    renderChips(q, f, t, s);
}

function renderChips(q, f, t, s) {
    let container = document.getElementById('chipsContainer');
    let chips = [];

    if (q) {
        chips.push(`<span class="chip">Search: "${escapeHtml(q)}" <button type="button" class="chip-remove" onclick="clearFilter('search')">&times;</button></span>`);
    }
    if (f !== 'all') {
        chips.push(`<span class="chip">Floor: ${escapeHtml(f)} <button type="button" class="chip-remove" onclick="clearFilter('floor')">&times;</button></span>`);
    }
    if (t !== 'all') {
        chips.push(`<span class="chip">Type: ${escapeHtml(t)} <button type="button" class="chip-remove" onclick="clearFilter('type')">&times;</button></span>`);
    }
    if (s !== 'all') {
        let sLabel = (s === 'used' || s === 'dirty') ? 'Used' : (s.charAt(0).toUpperCase() + s.slice(1));
        chips.push(`<span class="chip">Status: ${escapeHtml(sLabel)} <button type="button" class="chip-remove" onclick="clearFilter('status')">&times;</button></span>`);
    }

    if (chips.length > 0) {
        container.style.display = 'flex';
        container.innerHTML = '<span>Active Filters:</span> ' + chips.join(' ') + `<span class="clear-all-link" onclick="clearAllFilters()">Clear All</span>`;
    } else {
        container.style.display = 'none';
        container.innerHTML = '';
    }
}

function clearFilter(key) {
    if (key === 'search') document.getElementById('searchInput').value = '';
    if (key === 'floor') document.getElementById('floorFilter').value = 'all';
    if (key === 'type') document.getElementById('typeFilter').value = 'all';
    if (key === 'status') document.getElementById('statusFilter').value = 'all';
    applyFilters();
}

function clearAllFilters() {
    document.getElementById('searchInput').value = '';
    document.getElementById('floorFilter').value = 'all';
    document.getElementById('typeFilter').value = 'all';
    document.getElementById('statusFilter').value = 'all';
    applyFilters();
}

function escapeHtml(str) {
    return str.replace(/&/g, "&amp;").replace(/</g, "&lt;").replace(/>/g, "&gt;").replace(/"/g, "&quot;");
}

// Cards vs Timeline View Mode Switcher
function switchView(mode) {
    let cards = document.getElementById('cardsView');
    let timeline = document.getElementById('timelineView');
    let tabCards = document.getElementById('tabCards');
    let tabTimeline = document.getElementById('tabTimeline');

    if (mode === 'timeline') {
        cards.style.display = 'none';
        timeline.style.display = 'block';
        tabCards.classList.remove('active');
        tabTimeline.classList.add('active');
    } else {
        cards.style.display = 'grid';
        timeline.style.display = 'none';
        tabCards.classList.add('active');
        tabTimeline.classList.remove('active');
    }
}

// Overflow 3-Dot Menu Toggle
function toggleOverflow(id, e) {
    if (e) e.stopPropagation();
    let target = document.getElementById('overflow-' + id);
    let isActive = target.classList.contains('active');

    // Close all others
    document.querySelectorAll('.overflow-wrap').forEach(el => el.classList.remove('active'));

    if (!isActive) {
        target.classList.add('active');
    }
}

document.addEventListener('click', function(e) {
    if (!e.target.closest('.overflow-wrap')) {
        document.querySelectorAll('.overflow-wrap').forEach(el => el.classList.remove('active'));
    }
});

// Drawer Functions
function openDrawer(roomId) {
    document.getElementById('drawerOverlay').classList.add('open');
    let drawer = document.getElementById('roomDrawer');
    drawer.classList.add('open');
    document.querySelectorAll('.overflow-wrap').forEach(el => el.classList.remove('active'));
    window.ReservaAdmin.loadRoomDetails(drawer,roomId);
}

function closeDrawer() {
    window.ReservaAdmin.cancelRoomDetails(document.getElementById('roomDrawer'));
    document.getElementById('drawerOverlay').classList.remove('open');
    document.getElementById('roomDrawer').classList.remove('open');
}

// ESC key to close drawer
document.addEventListener('keydown', function(e) {
    if (e.key === 'Escape') {
        closeDrawer();
    }
});
</script>
</body>
</html>
