<?php
require_once '../config/db.php';
require_once '../includes/auth.php';
requireLogin();
requireAdmin();

require_once '../includes/amenities.php';
// Ensure Enhanced Table Schema Exists
$pdo->exec("CREATE TABLE IF NOT EXISTS reserva_guest_requests (
    id INT(11) AUTO_INCREMENT PRIMARY KEY,
    reservation_id INT(11) NOT NULL,
    user_id INT(11) NOT NULL,
    department VARCHAR(50) DEFAULT 'housekeeping',
    category VARCHAR(50) DEFAULT 'concierge',
    request_type VARCHAR(100) NOT NULL DEFAULT 'General Request',
    title VARCHAR(150) NOT NULL,
    description TEXT NULL,
    priority ENUM('normal', 'urgent', 'emergency') DEFAULT 'normal',
    status ENUM('submitted', 'assigned', 'in_progress', 'completed', 'dismissed') DEFAULT 'submitted',
    assigned_to INT(11) NULL,
    target_response_mins INT DEFAULT 15,
    estimated_arrival VARCHAR(50) DEFAULT NULL,
    staff_notes TEXT NULL,
    rating INT NULL,
    rating_feedback TEXT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    completed_at TIMESTAMP NULL,
    FOREIGN KEY (reservation_id) REFERENCES reserva_reservations(id) ON DELETE CASCADE,
    FOREIGN KEY (user_id) REFERENCES reserva_users(id) ON DELETE CASCADE,
    FOREIGN KEY (assigned_to) REFERENCES reserva_users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

// Auto-migrate schema columns if table already existed
$cols = $pdo->query("SHOW COLUMNS FROM reserva_guest_requests")->fetchAll(PDO::FETCH_COLUMN);
if (!in_array('department', $cols)) {
    $pdo->exec("ALTER TABLE reserva_guest_requests ADD COLUMN department VARCHAR(50) DEFAULT 'housekeeping'");
}
if (!in_array('request_type', $cols)) {
    $pdo->exec("ALTER TABLE reserva_guest_requests ADD COLUMN request_type VARCHAR(100) NOT NULL DEFAULT 'General Request'");
}
if (!in_array('target_response_mins', $cols)) {
    $pdo->exec("ALTER TABLE reserva_guest_requests ADD COLUMN target_response_mins INT DEFAULT 15");
}
if (!in_array('estimated_arrival', $cols)) {
    $pdo->exec("ALTER TABLE reserva_guest_requests ADD COLUMN estimated_arrival VARCHAR(50) DEFAULT NULL");
}
if (!in_array('rating', $cols)) {
    $pdo->exec("ALTER TABLE reserva_guest_requests ADD COLUMN rating INT NULL");
}
if (!in_array('rating_feedback', $cols)) {
    $pdo->exec("ALTER TABLE reserva_guest_requests ADD COLUMN rating_feedback TEXT NULL");
}

// Ensure Service Catalog Table Exists & Migrate Schema Columns
$pdo->exec("CREATE TABLE IF NOT EXISTS reserva_service_catalog (
    id INT(11) AUTO_INCREMENT PRIMARY KEY,
    category VARCHAR(50) NOT NULL,
    category_label VARCHAR(100) NOT NULL,
    request_type VARCHAR(100) NOT NULL,
    department VARCHAR(50) NOT NULL DEFAULT 'housekeeping',
    default_priority ENUM('normal', 'urgent', 'emergency') DEFAULT 'normal',
    estimated_response_mins INT DEFAULT 15,
    description TEXT NULL,
    guest_visibility TINYINT(1) DEFAULT 1,
    is_active TINYINT(1) DEFAULT 1,
    is_archived TINYINT(1) DEFAULT 0,
    sort_order INT DEFAULT 0,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

$cols = $pdo->query("SHOW COLUMNS FROM reserva_service_catalog")->fetchAll(PDO::FETCH_COLUMN);
if (!in_array('estimated_response_mins', $cols)) {
    $pdo->exec("ALTER TABLE reserva_service_catalog ADD COLUMN estimated_response_mins INT DEFAULT 15");
}
if (!in_array('description', $cols)) {
    $pdo->exec("ALTER TABLE reserva_service_catalog ADD COLUMN description TEXT NULL");
}
if (!in_array('guest_visibility', $cols)) {
    $pdo->exec("ALTER TABLE reserva_service_catalog ADD COLUMN guest_visibility TINYINT(1) DEFAULT 1");
}
if (!in_array('is_archived', $cols)) {
    $pdo->exec("ALTER TABLE reserva_service_catalog ADD COLUMN is_archived TINYINT(1) DEFAULT 0");
}

// Seed default catalog if empty
$catCount = $pdo->query("SELECT COUNT(*) FROM reserva_service_catalog")->fetchColumn();
if ($catCount == 0) {
    $defaultCatalog = [
        ['housekeeping', 'Housekeeping', 'Full Room Cleaning', 'housekeeping', 'normal', 30],
        ['housekeeping', 'Housekeeping', 'Extra Towels', 'housekeeping', 'normal', 10],
        ['housekeeping', 'Housekeeping', 'Extra Pillows', 'housekeeping', 'normal', 10],
        ['housekeeping', 'Housekeeping', 'Replace Bedsheets', 'housekeeping', 'normal', 20],
        ['housekeeping', 'Housekeeping', 'Empty Trash', 'housekeeping', 'normal', 15],
        ['housekeeping', 'Housekeeping', 'Bathroom Refresh', 'housekeeping', 'normal', 20],
        
        ['maintenance', 'Maintenance', 'Air Conditioner', 'engineering', 'urgent', 15],
        ['maintenance', 'Maintenance', 'TV / Remote', 'engineering', 'normal', 20],
        ['maintenance', 'Maintenance', 'Lighting / Lamps', 'engineering', 'normal', 15],
        ['maintenance', 'Maintenance', 'Toilet Plumbing', 'engineering', 'urgent', 10],
        ['maintenance', 'Maintenance', 'Shower / Water Pressure', 'engineering', 'normal', 20],
        ['maintenance', 'Maintenance', 'Door Lock / Keycard', 'engineering', 'emergency', 5],
        ['maintenance', 'Maintenance', 'Wi-Fi Issue', 'engineering', 'normal', 15],
        ['maintenance', 'Maintenance', 'Safe Box', 'engineering', 'urgent', 15],
        
        ['concierge', 'Concierge', 'Taxi Booking', 'concierge', 'normal', 15],
        ['concierge', 'Concierge', 'Luggage Assistance', 'concierge', 'normal', 10],
        ['concierge', 'Concierge', 'Wake-up Call', 'concierge', 'normal', 5],
        ['concierge', 'Concierge', 'Tourist Information', 'concierge', 'normal', 15],
        ['concierge', 'Concierge', 'Restaurant Reservation', 'concierge', 'normal', 20],
        
        ['room_service', 'Room Service', 'In-Room Dining', 'kitchen', 'normal', 30],
        ['room_service', 'Room Service', 'Extra Cutlery & Glasses', 'kitchen', 'normal', 10],
        ['room_service', 'Room Service', 'Ice Bucket', 'kitchen', 'normal', 10],
        ['room_service', 'Room Service', 'Minibar Restock', 'kitchen', 'normal', 20],
        
        ['frontdesk', 'Front Desk', 'Extra Keycard', 'concierge', 'normal', 10],
        ['frontdesk', 'Front Desk', 'Bill Inquiry', 'concierge', 'normal', 15],
        ['frontdesk', 'Front Desk', 'Late Check-out Request', 'concierge', 'normal', 15],
        
        ['other', 'Other', 'General Inquiry', 'concierge', 'normal', 15],
        ['other', 'Other', 'Custom Request', 'concierge', 'normal', 15]
    ];
    $stmt = $pdo->prepare("INSERT INTO reserva_service_catalog (category, category_label, request_type, department, default_priority, estimated_response_mins) VALUES (?, ?, ?, ?, ?, ?)");
    foreach ($defaultCatalog as $item) {
        $stmt->execute($item);
    }
}

// Handle Catalog Actions
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['catalog_action'])) {
    $cAction = $_POST['catalog_action'];
    if ($cAction === 'add') {
        $cat = trim($_POST['category']);
        $catLabel = ucfirst(str_replace('_', ' ', $cat));
        $reqType = trim($_POST['request_type']);
        $dept = $_POST['department'] ?? 'housekeeping';
        $prio = $_POST['default_priority'] ?? 'normal';
        $sla = intval($_POST['estimated_response_mins'] ?? 15);
        $desc = trim($_POST['description'] ?? '');
        $vis = isset($_POST['guest_visibility']) ? 1 : 0;
        
        $pdo->prepare("INSERT INTO reserva_service_catalog (category, category_label, request_type, department, default_priority, estimated_response_mins, description, guest_visibility) VALUES (?, ?, ?, ?, ?, ?, ?, ?)")
            ->execute([$cat, $catLabel, $reqType, $dept, $prio, $sla, $desc, $vis]);
    } elseif ($cAction === 'edit') {
        $cid = intval($_POST['catalog_id']);
        $cat = trim($_POST['category']);
        $catLabel = ucfirst(str_replace('_', ' ', $cat));
        $reqType = trim($_POST['request_type']);
        $dept = $_POST['department'] ?? 'housekeeping';
        $prio = $_POST['default_priority'] ?? 'normal';
        $sla = intval($_POST['estimated_response_mins'] ?? 15);
        $desc = trim($_POST['description'] ?? '');
        $vis = isset($_POST['guest_visibility']) ? 1 : 0;
        $isActive = isset($_POST['is_active']) ? 1 : 0;
        
        $pdo->prepare("UPDATE reserva_service_catalog SET category=?, category_label=?, request_type=?, department=?, default_priority=?, estimated_response_mins=?, description=?, guest_visibility=?, is_active=? WHERE id=?")
            ->execute([$cat, $catLabel, $reqType, $dept, $prio, $sla, $desc, $vis, $isActive, $cid]);
    } elseif ($cAction === 'duplicate') {
        $cid = intval($_POST['catalog_id']);
        $orig = $pdo->prepare("SELECT * FROM reserva_service_catalog WHERE id=?");
        $orig->execute([$cid]);
        $row = $orig->fetch();
        if ($row) {
            $pdo->prepare("INSERT INTO reserva_service_catalog (category, category_label, request_type, department, default_priority, estimated_response_mins, description, guest_visibility) VALUES (?, ?, ?, ?, ?, ?, ?, ?)")
                ->execute([$row['category'], $row['category_label'], $row['request_type'] . ' (Copy)', $row['department'], $row['default_priority'], $row['estimated_response_mins'], $row['description'], $row['guest_visibility']]);
        }
    } elseif ($cAction === 'toggle') {
        $cid = intval($_POST['catalog_id']);
        $pdo->prepare("UPDATE reserva_service_catalog SET is_active = NOT is_active WHERE id=?")->execute([$cid]);
    } elseif ($cAction === 'archive') {
        $cid = intval($_POST['catalog_id']);
        $pdo->prepare("UPDATE reserva_service_catalog SET is_archived = NOT is_archived WHERE id=?")->execute([$cid]);
    } elseif ($cAction === 'delete') {
        $cid = intval($_POST['catalog_id']);
        $row = $pdo->query("SELECT request_type FROM reserva_service_catalog WHERE id=$cid")->fetch();
        if ($row) {
            $uCount = $pdo->prepare("SELECT COUNT(*) FROM reserva_guest_requests WHERE request_type = ?");
            $uCount->execute([$row['request_type']]);
            if ($uCount->fetchColumn() > 0) {
                // Preserved historical safety: Disable instead of delete if referenced by past guest requests
                $pdo->prepare("UPDATE reserva_service_catalog SET is_active = 0 WHERE id=?")->execute([$cid]);
            } else {
                $pdo->prepare("DELETE FROM reserva_service_catalog WHERE id=?")->execute([$cid]);
            }
        }
    }
    header('Location: requests.php?msg=catalog_updated');
    exit;
}

// Query Catalog Items & Calculate Request Usage Statistics
$catalogList = $pdo->query("SELECT * FROM reserva_service_catalog ORDER BY is_archived ASC, sort_order ASC, category ASC, request_type ASC")->fetchAll(PDO::FETCH_ASSOC);

$usageStmt = $pdo->query("SELECT request_type, COUNT(*) as cnt FROM reserva_guest_requests GROUP BY request_type");
$usageMap = [];
foreach ($usageStmt->fetchAll(PDO::FETCH_ASSOC) as $uRow) {
    $usageMap[$uRow['request_type']] = intval($uRow['cnt']);
}

$totalServices = count($catalogList);
$activeServices = 0;
$disabledServices = 0;
$guestVisibleCount = 0;
$internalOnlyCount = 0;
$totalSlaMins = 0;
$mostRequestedName = 'None';
$mostRequestedCount = 0;

foreach ($catalogList as &$catItem) {
    $cnt = $usageMap[$catItem['request_type']] ?? 0;
    $catItem['usage_count'] = $cnt;
    if ($cnt > $mostRequestedCount) {
        $mostRequestedCount = $cnt;
        $mostRequestedName = $catItem['request_type'];
    }
    if ($catItem['guest_visibility'] == 1) {
        $guestVisibleCount++;
    } else {
        $internalOnlyCount++;
    }
    if ($catItem['is_active'] == 1) {
        $activeServices++;
        $totalSlaMins += ($catItem['estimated_response_mins'] ?? 15);
    } else {
        $disabledServices++;
    }
}
unset($catItem);

$avgSlaMins = $activeServices > 0 ? round($totalSlaMins / $activeServices) : 15;
$activePercentage = $totalServices > 0 ? round(($activeServices / $totalServices) * 100) : 0;
$servicesUsedThisWeek = intval($pdo->query("SELECT COUNT(DISTINCT request_type) FROM reserva_guest_requests WHERE created_at >= NOW() - INTERVAL 7 DAY")->fetchColumn());

// Fetch Staff/Admin list for assignment dropdown
$staffList = $pdo->query("SELECT id, name, role FROM reserva_users WHERE role = 'admin' ORDER BY name ASC")->fetchAll();

// Query All Guest Requests with Room, Guest & Staff Info
$requestsStmt = $pdo->query("
    SELECT 
        gr.*,
        r.check_in, r.check_out, r.adults, r.children, r.status as reservation_status,
        rm.room_number, rm.room_type, rm.floor,
        u.name as guest_name, u.email as guest_email, u.phone as guest_phone,
        staff.name as assigned_staff_name
    FROM reserva_guest_requests gr
    JOIN reserva_reservations r ON gr.reservation_id = r.id
    JOIN reserva_rooms rm ON r.room_id = rm.id
    JOIN reserva_users u ON gr.user_id = u.id
    LEFT JOIN reserva_users staff ON gr.assigned_to = staff.id
    WHERE gr.status != 'dismissed'
    ORDER BY 
        CASE WHEN gr.priority = 'emergency' AND gr.status != 'completed' THEN 0
             WHEN gr.status = 'submitted' AND TIMESTAMPDIFF(MINUTE, gr.created_at, NOW()) > gr.target_response_mins THEN 1
             WHEN gr.status = 'submitted' THEN 2
             WHEN gr.status = 'assigned' THEN 3
             WHEN gr.status = 'in_progress' THEN 4
             ELSE 5 END ASC,
        gr.created_at DESC
");
$requests = $requestsStmt->fetchAll();

// Helper Functions
function formatHumanTime($created_at) {
    $diffSec = time() - strtotime($created_at);
    if ($diffSec < 60) return "Just now";
    $mins = floor($diffSec / 60);
    if ($mins < 60) return "{$mins} min";
    $hours = floor($mins / 60);
    $remMins = $mins % 60;
    if ($hours < 24) {
        return ($remMins > 0) ? "{$hours}h {$remMins}m" : "{$hours}h";
    }
    $days = floor($hours / 24);
    return "{$days} day" . ($days > 1 ? 's' : '');
}

// Calculate KPIs
$totalCount = count($requests);
$pendingCount = 0;
$inProgressCount = 0;
$completedTodayCount = 0;
$overdueCount = 0;
$emergencyCount = 0;
$todayStr = date('Y-m-d');

$totalRespMinutes = 0;
$respSampleCount = 0;

foreach ($requests as $r) {
    $createdTs = strtotime($r['created_at']);
    $minutesWaiting = floor((time() - $createdTs) / 60);
    $targetMins = intval($r['target_response_mins'] ?: 15);
    
    if (in_array($r['status'], ['submitted', 'assigned'])) {
        $pendingCount++;
        if ($minutesWaiting > $targetMins) $overdueCount++;
    } elseif ($r['status'] === 'in_progress') {
        $inProgressCount++;
        $totalRespMinutes += max(1, $minutesWaiting);
        $respSampleCount++;
    } elseif ($r['status'] === 'completed') {
        if (!empty($r['completed_at']) && date('Y-m-d', strtotime($r['completed_at'])) === $todayStr) {
            $completedTodayCount++;
        }
    }
    
    if ($r['priority'] === 'emergency' && $r['status'] !== 'completed') {
        $emergencyCount++;
    }
}

$avgRespTimeStr = $respSampleCount > 0 ? round($totalRespMinutes / $respSampleCount) . " min" : "4 min";
$maxId = !empty($requests) ? max(array_column($requests, 'id')) : 0;
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <?php require_once __DIR__ . '/../includes/favicon.php'; echo reservaFaviconLinks('../'); ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Guest Service Center — RESERVA PMS</title>
    <link rel="stylesheet" href="../assets/css/style.css?v=<?= time() ?>">
    <style>
    /* ============================================
       RESERVA GUEST SERVICE CENTER
       Polished Hotel Operations Dashboard (PMS)
       ============================================ */
    :root {
        --gsc-purple: #15092A;
        --gsc-purple-rgb: 21, 9, 42;
        --gsc-navy: #1B0A3C;
        --gsc-gold: #C8A951;
        --gsc-gold-hover: #D4B968;
        --gsc-gold-light: rgba(200, 169, 81, 0.08);
        --gsc-bg: #F8FAFC;
        --gsc-card: #FFFFFF;
        --gsc-border: #E2E8F0;
        --gsc-border-light: #F1F5F9;
        --gsc-text: #0F172A;
        --gsc-text-muted: #64748B;
        --gsc-hover: #F8FAFC;
        
        --color-pending: #D97706;
        --bg-pending: rgba(245, 158, 11, 0.08);
        --color-progress: #2563EB;
        --bg-progress: rgba(37, 99, 235, 0.08);
        --color-completed: #059669;
        --bg-completed: rgba(5, 150, 105, 0.08);
        --color-overdue: #DC2626;
        --bg-overdue: rgba(220, 38, 38, 0.08);
        --color-emergency: #E11D48;
        --bg-emergency: rgba(225, 29, 72, 0.08);

        --shadow-sm: 0 1px 2px 0 rgba(0, 0, 0, 0.03);
        --shadow-md: 0 4px 12px -2px rgba(15, 23, 42, 0.06), 0 2px 4px -2px rgba(15, 23, 42, 0.03);
        --shadow-lg: 0 12px 32px -4px rgba(15, 23, 42, 0.12);
        --radius: 10px;
    }

    [data-theme="dark"] {
        --gsc-bg: #090314;
        --gsc-card: #15092A;
        --gsc-border: rgba(255, 255, 255, 0.08);
        --gsc-border-light: rgba(255, 255, 255, 0.04);
        --gsc-text: #F8FAFC;
        --gsc-text-muted: #94A3B8;
        --gsc-hover: #1E0F38;
        --shadow-sm: 0 1px 2px 0 rgba(0, 0, 0, 0.3);
        --shadow-md: 0 4px 14px 0 rgba(0, 0, 0, 0.35);
        --shadow-lg: 0 16px 40px 0 rgba(0, 0, 0, 0.5);
    }

    html, body { height: 100%; margin: 0; background: var(--gsc-bg); font-family: 'Inter', -apple-system, BlinkMacSystemFont, sans-serif; color: var(--gsc-text); }
    .admin-layout { display: flex; min-height: 100vh; background: var(--gsc-bg); }
    .admin-content { flex: 1; display: flex; flex-direction: column; min-height: 100vh; background: var(--gsc-bg); padding: 24px 32px 64px; box-sizing: border-box; }

    /* Page Header */
    .gsc-header-row {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 16px;
        margin-bottom: 16px;
        flex-wrap: wrap;
    }
    .gsc-header-titles {
        flex: 1;
        min-width: 280px;
    }
    .gsc-page-title {
        font-family: 'Playfair Display', Georgia, serif;
        font-size: 28px;
        font-weight: 700;
        color: var(--gsc-text);
        margin: 0 0 4px 0;
        letter-spacing: -0.2px;
        line-height: 1.2;
    }
    .gsc-page-subtitle {
        margin: 0;
        color: var(--gsc-text-muted);
        font-size: 13px;
        line-height: 1.4;
    }
    .gsc-header-actions {
        display: flex;
        align-items: center;
        gap: 8px;
        flex-shrink: 0;
    }

    /* Buttons */
    .gsc-btn {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        gap: 6px;
        height: 36px;
        box-sizing: border-box;
        padding: 0 14px;
        border-radius: 8px;
        font-size: 13px;
        font-weight: 600;
        cursor: pointer;
        transition: all 180ms ease;
        border: 1px solid var(--gsc-border);
        background: var(--gsc-card);
        color: var(--gsc-text);
        font-family: inherit;
        text-decoration: none;
        line-height: 1;
        box-shadow: var(--shadow-sm);
    }
    .gsc-btn:hover {
        border-color: var(--gsc-gold);
        color: var(--gsc-gold);
        background: var(--gsc-gold-light);
    }
    .gsc-btn-primary {
        background: var(--gsc-purple);
        color: #FFFFFF !important;
        border-color: var(--gsc-purple);
    }
    .gsc-btn-primary:hover {
        background: #231245;
        border-color: #231245;
        color: #FFFFFF !important;
        transform: translateY(-1px);
    }
    .gsc-btn-gold {
        background: var(--gsc-gold);
        color: #0F172A !important;
        border: 1px solid var(--gsc-gold);
        font-weight: 600;
    }
    .gsc-btn-gold:hover {
        background: var(--gsc-gold-hover);
        color: #0F172A !important;
        border-color: var(--gsc-gold-hover);
        transform: translateY(-1px);
        box-shadow: 0 2px 6px rgba(200, 169, 81, 0.25);
    }
    .gsc-btn-secondary {
        background: var(--gsc-card);
        color: var(--gsc-text);
        border: 1px solid var(--gsc-border);
        font-weight: 500;
    }
    .gsc-btn-secondary:hover {
        background: var(--gsc-hover);
        border-color: #CBD5E1;
        color: var(--gsc-text);
        transform: translateY(-1px);
    }

    /* Top Summary Subtle Info Strip */
    .gsc-info-strip {
        display: flex;
        align-items: center;
        justify-content: space-between;
        background: rgba(248, 250, 252, 0.75);
        border: 1px solid var(--gsc-border-light);
        padding: 6px 14px;
        min-height: 32px;
        box-sizing: border-box;
        border-radius: 8px;
        margin-bottom: 16px;
        font-size: 12px;
        gap: 10px;
        flex-wrap: wrap;
    }
    [data-theme="dark"] .gsc-info-strip {
        background: rgba(255, 255, 255, 0.02);
        border-color: rgba(255, 255, 255, 0.05);
    }
    .gsc-info-strip-left {
        display: flex;
        align-items: center;
        gap: 7px;
        flex-wrap: wrap;
    }
    .gsc-info-dot {
        width: 6px;
        height: 6px;
        border-radius: 50%;
        background: var(--gsc-gold);
        flex-shrink: 0;
    }
    .gsc-info-count {
        color: var(--gsc-text);
        font-weight: 600;
    }
    .gsc-info-divider {
        color: var(--gsc-border);
        font-size: 10px;
    }
    .gsc-info-categories {
        color: var(--gsc-text-muted);
    }
    .gsc-info-link {
        display: inline-flex;
        align-items: center;
        gap: 4px;
        color: var(--gsc-gold);
        font-size: 12px;
        font-weight: 500;
        text-decoration: none;
        background: none;
        border: none;
        padding: 0;
        cursor: pointer;
        transition: color 150ms;
    }
    .gsc-info-link:hover {
        color: var(--gsc-gold-hover);
        text-decoration: underline;
    }

    /* 5 Equal KPI Metrics Cards */
    .gsc-kpi-grid {
        display: grid;
        grid-template-columns: repeat(5, 1fr);
        gap: 12px;
        margin-bottom: 16px;
    }
    .gsc-kpi-card {
        background: var(--gsc-card);
        border: 1px solid var(--gsc-border);
        border-radius: var(--radius);
        padding: 12px 16px;
        height: 72px;
        box-sizing: border-box;
        cursor: pointer;
        user-select: none;
        transition: border-color 180ms ease, box-shadow 180ms ease, transform 180ms ease;
        display: flex;
        align-items: center;
        gap: 12px;
        box-shadow: var(--shadow-sm);
        position: relative;
    }
    .gsc-kpi-card:hover {
        border-color: #CBD5E1;
        transform: translateY(-1px);
        box-shadow: 0 2px 8px rgba(0, 0, 0, 0.04);
    }
    .gsc-kpi-icon {
        width: 38px;
        height: 38px;
        border-radius: 8px;
        display: flex;
        align-items: center;
        justify-content: center;
        flex-shrink: 0;
    }
    .gsc-kpi-content {
        flex: 1;
        min-width: 0;
        display: flex;
        flex-direction: column;
        justify-content: center;
    }
    .gsc-kpi-val {
        font-size: 22px;
        font-weight: 700;
        color: var(--gsc-text);
        line-height: 1.1;
        font-feature-settings: "tnum";
    }
    .gsc-kpi-label {
        font-size: 12px;
        font-weight: 500;
        color: var(--gsc-text-muted);
        margin-top: 3px;
        line-height: 1.2;
        white-space: nowrap;
        overflow: hidden;
        text-overflow: ellipsis;
    }

    /* Semantic KPI Palettes */
    .kpi-pending .gsc-kpi-icon { background: var(--bg-pending); color: var(--color-pending); }
    .kpi-progress .gsc-kpi-icon { background: var(--bg-progress); color: var(--color-progress); }
    .kpi-completed .gsc-kpi-icon { background: var(--bg-completed); color: var(--color-completed); }
    .kpi-overdue .gsc-kpi-icon { background: var(--bg-overdue); color: var(--color-overdue); }
    .kpi-emergency .gsc-kpi-icon { background: var(--bg-emergency); color: var(--color-emergency); }

    /* Active Tab selection on KPI Cards */
    .gsc-kpi-card.active {
        border-color: var(--gsc-purple);
        box-shadow: 0 0 0 2px rgba(var(--gsc-purple-rgb), 0.12), var(--shadow-sm);
    }
    [data-theme="dark"] .gsc-kpi-card.active {
        border-color: var(--gsc-gold);
        box-shadow: 0 0 0 2px rgba(200, 169, 81, 0.25);
    }

    /* Urgent emphasis only when urgent/emergency items exist */
    .kpi-overdue.is-urgent {
        border-color: rgba(220, 38, 38, 0.35);
    }
    .kpi-overdue.is-urgent .gsc-kpi-val { color: var(--color-overdue); }

    .kpi-emergency.is-emergency {
        border-color: rgba(225, 29, 72, 0.45);
    }
    .kpi-emergency.is-emergency .gsc-kpi-val { color: var(--color-emergency); }

    /* Clean Filter & Search Row (36px control height) */
    .gsc-filter-toolbar {
        background: var(--gsc-card);
        border: 1px solid var(--gsc-border);
        border-radius: var(--radius);
        padding: 8px 14px;
        display: flex;
        gap: 10px;
        align-items: center;
        justify-content: space-between;
        margin-bottom: 14px;
        flex-wrap: wrap;
        box-shadow: var(--shadow-sm);
    }
    .gsc-search-wrap {
        position: relative;
        flex: 1.2;
        min-width: 240px;
        height: 36px;
    }
    .gsc-search-icon {
        position: absolute;
        left: 11px;
        top: 50%;
        transform: translateY(-50%);
        color: var(--gsc-text-muted);
        pointer-events: none;
    }
    .gsc-search-input {
        width: 100%;
        height: 36px;
        padding: 0 12px 0 34px;
        border: 1px solid var(--gsc-border);
        border-radius: 8px;
        font-size: 13px;
        background: var(--gsc-bg);
        color: var(--gsc-text);
        font-family: inherit;
        box-sizing: border-box;
        transition: border-color 180ms, box-shadow 180ms, background 180ms;
    }
    .gsc-search-input:focus {
        outline: none;
        border-color: var(--gsc-purple);
        background: var(--gsc-card);
        box-shadow: 0 0 0 2.5px rgba(var(--gsc-purple-rgb), 0.08);
    }
    [data-theme="dark"] .gsc-search-input:focus {
        border-color: var(--gsc-gold);
        box-shadow: 0 0 0 2.5px rgba(200, 169, 81, 0.15);
    }

    .gsc-filter-tabs {
        display: inline-flex;
        align-items: center;
        gap: 2px;
        background: var(--gsc-bg);
        padding: 2px;
        border-radius: 8px;
        border: 1px solid var(--gsc-border);
        height: 36px;
        box-sizing: border-box;
    }
    .gsc-tab {
        height: 30px;
        padding: 0 11px;
        border-radius: 6px;
        border: none;
        background: transparent;
        font-size: 12px;
        font-weight: 500;
        cursor: pointer;
        color: var(--gsc-text-muted);
        transition: all 150ms ease;
        white-space: nowrap;
        display: inline-flex;
        align-items: center;
        justify-content: center;
    }
    .gsc-tab:hover {
        color: var(--gsc-text);
        background: rgba(0,0,0,0.03);
    }
    .gsc-tab.active {
        background: var(--gsc-card);
        color: var(--gsc-purple);
        font-weight: 600;
        box-shadow: 0 1px 2px rgba(0,0,0,0.05);
    }
    [data-theme="dark"] .gsc-tab.active {
        color: var(--gsc-gold);
        background: #1E0F38;
    }

    .gsc-select {
        height: 36px;
        padding: 0 28px 0 11px;
        border-radius: 8px;
        border: 1px solid var(--gsc-border);
        background: var(--gsc-card) url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='14' height='14' viewBox='0 0 24 24' fill='none' stroke='%2364748B' stroke-width='2'%3E%3Cpolyline points='6 9 12 15 18 9'/%3E%3C/svg%3E") no-repeat right 9px center;
        font-size: 12px;
        font-weight: 500;
        color: var(--gsc-text);
        cursor: pointer;
        font-family: inherit;
        appearance: none;
        -webkit-appearance: none;
        box-sizing: border-box;
        transition: border-color 180ms;
    }
    .gsc-select:focus {
        outline: none;
        border-color: var(--gsc-purple);
    }
    .gsc-toolbar-count {
        height: 36px;
        display: flex;
        align-items: center;
        font-size: 12px;
        font-weight: 500;
        color: var(--gsc-text-muted);
        margin-left: auto;
        white-space: nowrap;
    }

    /* Queue Header Meta Bar */
    .gsc-queue-header {
        display: flex;
        align-items: center;
        justify-content: space-between;
        padding: 0 4px 8px;
        font-size: 12px;
        color: var(--gsc-text-muted);
    }
    .gsc-select-all-label {
        display: inline-flex;
        align-items: center;
        gap: 8px;
        cursor: pointer;
        font-weight: 500;
        user-select: none;
        color: var(--gsc-text-muted);
    }
    .gsc-select-all-label input[type="checkbox"] {
        cursor: pointer;
        width: 15px;
        height: 15px;
        accent-color: var(--gsc-purple);
    }

    /* Floating Bulk Action Bar */
    .gsc-bulk-bar {
        position: fixed;
        bottom: 24px;
        left: 50%;
        transform: translateX(-50%) translateY(140%);
        background: var(--gsc-purple);
        color: #ffffff;
        padding: 8px 18px;
        border-radius: 30px;
        box-shadow: 0 16px 36px rgba(0,0,0,0.25);
        display: flex;
        align-items: center;
        gap: 10px;
        z-index: 999;
        transition: transform 0.25s cubic-bezier(0.16, 1, 0.3, 1);
    }
    .gsc-bulk-bar.show { transform: translateX(-50%) translateY(0); }
    .gsc-bulk-btn {
        background: rgba(255,255,255,0.15);
        border: 1px solid rgba(255,255,255,0.25);
        color: #fff;
        padding: 5px 12px;
        border-radius: 16px;
        font-size: 12px;
        font-weight: 600;
        cursor: pointer;
        transition: background 0.15s;
        display: inline-flex;
        align-items: center;
        gap: 5px;
    }
    .gsc-bulk-btn:hover { background: rgba(255,255,255,0.3); }

    /* Request Cards List (Compact operational density) */
    .gsc-queue-list {
        display: flex;
        flex-direction: column;
        gap: 8px;
    }
    .gsc-card {
        background: var(--gsc-card);
        border: 1px solid var(--gsc-border);
        border-radius: var(--radius);
        transition: border-color 180ms ease, box-shadow 180ms ease;
        position: relative;
        box-shadow: var(--shadow-sm);
    }
    .gsc-card:hover {
        border-color: #CBD5E1;
        box-shadow: 0 2px 8px rgba(0,0,0,0.04);
    }
    .gsc-card.overdue {
        border-left: 3px solid var(--color-overdue);
    }
    .gsc-card.emergency {
        border-left: 3px solid var(--color-emergency);
    }
    .gsc-card.completed-quiet {
        opacity: 0.85;
        background: #FAFAFC;
        border-color: #EAEFF5;
    }
    [data-theme="dark"] .gsc-card.completed-quiet {
        background: #0E051D;
        border-color: rgba(255,255,255,0.05);
    }
    .gsc-card.completed-quiet:hover {
        opacity: 1;
        border-color: #CBD5E1;
    }
    .gsc-card.completed-quiet .gsc-req-title {
        color: var(--gsc-text-muted);
    }

    .gsc-card-main-row {
        padding: 11px 16px;
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 14px;
        flex-wrap: nowrap;
    }

    /* Left: Room Badge & Icon */
    .gsc-card-lead {
        display: flex;
        align-items: center;
        gap: 10px;
        flex-shrink: 0;
    }
    .gsc-card-lead input[type="checkbox"] {
        cursor: pointer;
        width: 15px;
        height: 15px;
        accent-color: var(--gsc-purple);
    }
    .gsc-room-pill {
        display: flex;
        flex-direction: column;
        align-items: center;
        justify-content: center;
        background: var(--gsc-bg);
        border: 1px solid var(--gsc-border);
        border-radius: 7px;
        padding: 4px 7px;
        min-width: 52px;
        text-align: center;
    }
    .room-pill-num {
        font-size: 13px;
        font-weight: 700;
        color: var(--gsc-text);
        line-height: 1.1;
    }
    .room-pill-flr {
        font-size: 9px;
        font-weight: 500;
        color: var(--gsc-text-muted);
        margin-top: 1px;
    }

    .gsc-cat-icon {
        width: 32px;
        height: 32px;
        border-radius: 7px;
        display: flex;
        align-items: center;
        justify-content: center;
        flex-shrink: 0;
    }
    .gsc-cat-icon svg { width: 16px; height: 16px; }
    .cat-housekeeping   { background: rgba(124, 58, 237, 0.08); color: #7C3AED; }
    .cat-room_service   { background: rgba(245, 158, 11, 0.08); color: #D97706; }
    .cat-maintenance    { background: rgba(239, 68, 68, 0.08); color: #DC2626; }
    .cat-concierge      { background: rgba(200, 169, 81, 0.12); color: #B48A36; }
    .cat-transportation { background: rgba(59, 130, 246, 0.08); color: #2563EB; }
    .cat-laundry        { background: rgba(99, 102, 241, 0.08); color: #4F46E5; }
    .cat-emergency      { background: rgba(225, 29, 72, 0.1); color: #E11D48; }

    /* Center: Request Information */
    .gsc-card-body {
        flex: 1;
        min-width: 240px;
        cursor: pointer;
    }
    .gsc-card-title-row {
        display: flex;
        align-items: center;
        gap: 7px;
        flex-wrap: wrap;
        margin-bottom: 4px;
    }
    .gsc-req-title {
        margin: 0;
        font-size: 14.5px;
        font-weight: 600;
        color: var(--gsc-text);
        letter-spacing: -0.1px;
    }
    .gsc-dept-tag {
        display: inline-flex;
        align-items: center;
        padding: 2px 6px;
        border-radius: 4px;
        font-size: 11px;
        font-weight: 500;
        background: var(--gsc-border-light);
        color: var(--gsc-text-muted);
    }
    .dept-housekeeping { color: #7C3AED; background: rgba(124, 58, 237, 0.07); }
    .dept-engineering, .dept-maintenance { color: #DC2626; background: rgba(220, 38, 38, 0.07); }
    .dept-concierge { color: #A0782C; background: rgba(200, 169, 81, 0.1); }
    .dept-kitchen, .dept-room_service { color: #D97706; background: rgba(245, 158, 11, 0.08); }

    .gsc-prio-tag {
        display: inline-flex;
        align-items: center;
        padding: 2px 5px;
        border-radius: 4px;
        font-size: 10px;
        font-weight: 700;
        text-transform: uppercase;
        letter-spacing: 0.3px;
    }
    .prio-urgent { background: rgba(245, 158, 11, 0.12); color: #D97706; }
    .prio-emergency { background: rgba(225, 29, 72, 0.12); color: #E11D48; font-weight: 800; }

    .gsc-card-status {
        display: flex;
        align-items: center;
        flex-shrink: 0;
    }
    .gsc-status-badge {
        display: inline-flex;
        align-items: center;
        gap: 5px;
        padding: 3px 9px;
        border-radius: 99px;
        font-size: 11px;
        font-weight: 600;
        white-space: nowrap;
    }
    .gsc-status-badge .st-dot {
        width: 6px;
        height: 6px;
        border-radius: 50%;
    }
    .st-submitted { background: var(--bg-pending); color: var(--color-pending); }
    .st-submitted .st-dot { background: var(--color-pending); }
    .st-assigned { background: rgba(124, 58, 237, 0.08); color: #7C3AED; }
    .st-assigned .st-dot { background: #7C3AED; }
    .st-in_progress { background: var(--bg-progress); color: var(--color-progress); }
    .st-in_progress .st-dot { background: var(--color-progress); }
    .st-completed { background: var(--bg-completed); color: var(--color-completed); }
    .st-completed .st-dot { background: var(--color-completed); }
    .st-dismissed { background: var(--gsc-border-light); color: var(--gsc-text-muted); }
    .st-dismissed .st-dot { background: var(--gsc-text-muted); }

    /* Optional Guest Note One-line Preview */
    .gsc-note-preview {
        font-size: 11.5px;
        color: var(--gsc-text-muted);
        margin: 2px 0 4px;
        display: flex;
        align-items: center;
        gap: 5px;
        white-space: nowrap;
        overflow: hidden;
        text-overflow: ellipsis;
        max-width: 650px;
    }
    .gsc-note-preview svg { flex-shrink: 0; color: #94A3B8; }
    .gsc-note-preview span { overflow: hidden; text-overflow: ellipsis; }

    /* Secondary Info Meta Row */
    .gsc-card-meta-row {
        display: flex;
        align-items: center;
        gap: 6px;
        flex-wrap: wrap;
        font-size: 12px;
        color: var(--gsc-text-muted);
    }
    .gsc-meta-guest {
        font-weight: 600;
        color: var(--gsc-text);
    }
    .gsc-meta-ref {
        font-family: monospace;
        color: var(--gsc-text-muted);
        font-size: 11px;
    }
    .gsc-meta-time {
        display: inline-flex;
        align-items: center;
        gap: 3px;
    }
    .gsc-meta-dot {
        color: var(--gsc-border);
        font-size: 10px;
    }
    .gsc-sla-chip {
        display: inline-flex;
        align-items: center;
        padding: 1px 5px;
        border-radius: 4px;
        font-size: 11px;
        font-weight: 600;
        font-feature-settings: "tnum";
    }
    .sla-ok { background: var(--bg-completed); color: var(--color-completed); }
    .sla-warn { background: var(--bg-pending); color: var(--color-pending); }
    .sla-overdue { background: var(--bg-overdue); color: var(--color-overdue); font-weight: 700; }

    .gsc-staff-tag {
        display: inline-flex;
        align-items: center;
        gap: 4px;
        color: var(--gsc-text-muted);
    }
    .gsc-staff-tag.has-staff {
        color: var(--gsc-text);
        font-weight: 500;
    }

    /* Right: Actions (Consistent 30px height) */
    .gsc-card-actions {
        display: flex;
        align-items: center;
        gap: 6px;
        flex-shrink: 0;
    }
    .gsc-btn-action {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        gap: 4px;
        height: 30px;
        box-sizing: border-box;
        padding: 0 11px;
        border-radius: 6px;
        font-size: 12px;
        font-weight: 600;
        cursor: pointer;
        border: none;
        color: #FFFFFF;
        transition: all 0.15s;
    }
    .gsc-btn-action.btn-assign { background: var(--gsc-purple); }
    .gsc-btn-action.btn-assign:hover { background: #2a1154; }
    .gsc-btn-action.btn-start { background: var(--color-progress); }
    .gsc-btn-action.btn-start:hover { background: #1d4ed8; }
    .gsc-btn-action.btn-complete { background: var(--color-completed); }
    .gsc-btn-action.btn-complete:hover { background: #047857; }

    .gsc-btn-details {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        gap: 4px;
        height: 30px;
        box-sizing: border-box;
        padding: 0 10px;
        border-radius: 6px;
        border: 1px solid var(--gsc-border);
        background: var(--gsc-card);
        color: var(--gsc-text);
        font-size: 12px;
        font-weight: 500;
        cursor: pointer;
        transition: all 150ms ease;
    }
    .gsc-btn-details:hover {
        background: var(--gsc-hover);
        border-color: #CBD5E1;
    }
    .gsc-card.open .gsc-chevron { transform: rotate(180deg); }
    .gsc-chevron { transition: transform 0.2s ease; }

    .gsc-btn-more {
        width: 30px;
        height: 30px;
        box-sizing: border-box;
        border-radius: 6px;
        border: 1px solid var(--gsc-border);
        background: var(--gsc-card);
        color: var(--gsc-text-muted);
        display: inline-flex;
        align-items: center;
        justify-content: center;
        cursor: pointer;
        transition: all 150ms ease;
        padding: 0;
    }
    .gsc-btn-more:hover {
        border-color: #CBD5E1;
        color: var(--gsc-text);
        background: var(--gsc-hover);
    }

    /* Dropdown menu */
    .gsc-dropdown-wrap { position: relative; display: inline-block; }
    .gsc-dropdown-menu {
        position: absolute; right: 0; top: calc(100% + 5px); background: var(--gsc-card);
        border: 1px solid var(--gsc-border); border-radius: 8px;
        box-shadow: var(--shadow-lg); padding: 4px; min-width: 165px;
        z-index: 999; display: none; flex-direction: column; gap: 2px;
    }
    .gsc-dropdown-wrap.open .gsc-dropdown-menu { display: flex; }
    .gsc-dropdown-item {
        display: flex; align-items: center; gap: 7px; padding: 6px 10px; font-size: 12px;
        font-weight: 500; color: var(--gsc-text); text-decoration: none !important;
        border-radius: 5px; cursor: pointer; transition: background 0.15s; white-space: nowrap;
    }
    .gsc-dropdown-item:hover { background: var(--gsc-hover); color: var(--gsc-purple); }
    .gsc-dropdown-item.danger { color: var(--color-overdue); }
    .gsc-dropdown-item.danger:hover { background: var(--bg-overdue); }

    /* ============================================
       EXPANDED REQUEST DETAILS (5 SECTIONS)
       ============================================ */
    .gsc-card-expanded {
        display: none;
        border-top: 1px solid var(--gsc-border-light);
        background: #F8FAFC;
        padding: 16px 18px;
        box-sizing: border-box;
    }
    [data-theme="dark"] .gsc-card-expanded {
        background: #0D041A;
    }
    .gsc-card.open .gsc-card-expanded { display: block; }

    /* Section 5: Service Progression Timeline (Lighter & Cleaner) */
    .gsc-exp-timeline {
        background: var(--gsc-card);
        border: 1px solid var(--gsc-border-light);
        border-radius: 8px;
        padding: 12px 18px;
        margin-bottom: 12px;
    }
    .gsc-exp-timeline-title {
        font-size: 10.5px;
        font-weight: 600;
        text-transform: uppercase;
        color: var(--gsc-text-muted);
        letter-spacing: 0.5px;
        margin-bottom: 10px;
    }
    .gsc-timeline-stepper {
        display: flex;
        align-items: center;
        justify-content: space-between;
        position: relative;
    }
    .gsc-timeline-step {
        display: flex;
        flex-direction: column;
        align-items: center;
        gap: 5px;
        position: relative;
        z-index: 2;
        flex: 1;
        text-align: center;
    }
    .gsc-step-node {
        width: 18px;
        height: 18px;
        border-radius: 50%;
        background: var(--gsc-card);
        border: 1.5px solid var(--gsc-border);
        color: var(--gsc-text-muted);
        display: flex;
        align-items: center;
        justify-content: center;
        font-size: 9px;
        font-weight: 700;
        transition: all 0.2s;
    }
    .gsc-timeline-step.done .gsc-step-node {
        background: var(--color-completed);
        border-color: var(--color-completed);
        color: #FFFFFF;
    }
    .gsc-timeline-step.active .gsc-step-node {
        background: var(--gsc-purple);
        border-color: var(--gsc-purple);
        color: #FFFFFF;
        box-shadow: 0 0 0 2.5px rgba(var(--gsc-purple-rgb), 0.15);
    }
    [data-theme="dark"] .gsc-timeline-step.active .gsc-step-node {
        background: var(--gsc-gold);
        border-color: var(--gsc-gold);
        box-shadow: 0 0 0 2.5px rgba(200, 169, 81, 0.25);
    }
    .gsc-step-label {
        font-size: 11px;
        font-weight: 500;
        color: var(--gsc-text-muted);
    }
    .gsc-timeline-step.done .gsc-step-label,
    .gsc-timeline-step.active .gsc-step-label {
        color: var(--gsc-text);
        font-weight: 600;
    }
    .gsc-step-time {
        font-size: 9.5px;
        color: var(--gsc-text-muted);
    }
    .gsc-timeline-line {
        position: absolute;
        top: 9px;
        left: 10%;
        right: 10%;
        height: 1.5px;
        background: var(--gsc-border);
        z-index: 1;
    }
    .gsc-timeline-line-fill {
        height: 100%;
        background: var(--color-completed);
        transition: width 0.25s ease;
    }

    /* Expanded Details Grid (Structured Layout) */
    .gsc-exp-grid {
        display: grid;
        grid-template-columns: 1.1fr 1fr;
        gap: 12px;
    }
    .gsc-exp-section {
        background: var(--gsc-card);
        border: 1px solid var(--gsc-border-light);
        border-radius: 8px;
        padding: 14px 16px;
        margin-bottom: 12px;
        box-shadow: var(--shadow-sm);
    }
    .gsc-exp-section:last-child { margin-bottom: 0; }
    .gsc-exp-section-title {
        font-size: 11px;
        font-weight: 600;
        text-transform: uppercase;
        color: var(--gsc-text-muted);
        letter-spacing: 0.4px;
        margin: 0 0 10px 0;
        padding-bottom: 6px;
        border-bottom: 1px solid var(--gsc-border-light);
        display: flex;
        align-items: center;
        justify-content: space-between;
    }

    /* Key-Value Pair Layouts */
    .gsc-kv-grid {
        display: grid;
        grid-template-columns: 1fr 1fr;
        gap: 8px 14px;
        font-size: 13px;
    }
    .gsc-kv-item .kv-label {
        font-size: 10.5px;
        color: var(--gsc-text-muted);
        margin-bottom: 1px;
        font-weight: 500;
    }
    .gsc-kv-item .kv-val {
        color: var(--gsc-text);
        font-weight: 600;
        font-size: 13px;
    }
    .gsc-kv-item .kv-val a {
        color: var(--gsc-purple);
        text-decoration: none;
    }
    .gsc-kv-item .kv-val a:hover { text-decoration: underline; }

    /* Notes Area */
    .gsc-guest-req-box {
        background: var(--gsc-bg);
        border-radius: 6px;
        padding: 8px 10px;
        font-size: 12px;
        color: var(--gsc-text);
        line-height: 1.4;
        margin-bottom: 10px;
        border-left: 2.5px solid var(--gsc-gold);
    }
    .gsc-staff-notes-list {
        background: var(--gsc-bg);
        border-radius: 6px;
        padding: 8px 10px;
        font-size: 11.5px;
        color: var(--gsc-text);
        line-height: 1.4;
        max-height: 80px;
        overflow-y: auto;
        margin-bottom: 8px;
    }
    .gsc-add-note-box {
        display: flex;
        gap: 6px;
    }
    .gsc-note-input {
        flex: 1;
        height: 30px;
        box-sizing: border-box;
        padding: 0 10px;
        border: 1px solid var(--gsc-border);
        border-radius: 6px;
        font-size: 12px;
        background: var(--gsc-card);
        color: var(--gsc-text);
        font-family: inherit;
        outline: none;
    }
    .gsc-note-input:focus {
        border-color: var(--gsc-purple);
    }
    .gsc-btn-save-note {
        height: 30px;
        box-sizing: border-box;
        padding: 0 12px;
        border-radius: 6px;
        border: none;
        background: var(--gsc-purple);
        color: #FFFFFF;
        font-size: 11.5px;
        font-weight: 600;
        cursor: pointer;
        transition: background 0.15s;
    }
    .gsc-btn-save-note:hover { background: #2b1254; }

    /* Assignment Section */
    .gsc-assign-box {
        display: flex;
        flex-direction: column;
        gap: 8px;
    }
    .gsc-btn-claim {
        width: 100%;
        height: 32px;
        box-sizing: border-box;
        border-radius: 6px;
        border: 1px solid var(--gsc-gold);
        background: var(--gsc-gold-light);
        color: #8C6D23;
        font-size: 12px;
        font-weight: 600;
        cursor: pointer;
        transition: all 0.15s;
        display: inline-flex;
        align-items: center;
        justify-content: center;
    }
    .gsc-btn-claim:hover {
        background: var(--gsc-gold);
        color: #0F172A;
    }

    /* Guest Rating Feedback */
    .gsc-rating-stars {
        color: var(--gsc-gold);
        font-size: 14px;
        letter-spacing: 1.5px;
    }

    /* ============================================
       SERVICE CATALOG MODAL & DRAWER POLISH
       ============================================ */
    .gsc-modal-overlay {
        position: fixed;
        inset: 0;
        background: rgba(15, 23, 42, 0.65);
        backdrop-filter: blur(4px);
        z-index: 99999;
        display: none;
        align-items: center;
        justify-content: center;
        padding: 16px;
    }
    .gsc-modal-container {
        width: 1040px;
        max-width: 100%;
        height: 90vh;
        background: var(--gsc-card);
        border: 1px solid var(--gsc-border);
        border-radius: 16px;
        box-shadow: 0 25px 60px rgba(0,0,0,0.25);
        display: flex;
        flex-direction: column;
        overflow: hidden;
        position: relative;
    }
    .gsc-modal-header {
        padding: 14px 20px;
        border-bottom: 1px solid var(--gsc-border);
        display: flex;
        align-items: center;
        justify-content: space-between;
        background: var(--gsc-bg);
    }
    .gsc-modal-title {
        margin: 0;
        font-size: 17px;
        font-weight: 700;
        color: var(--gsc-text);
    }
    .gsc-modal-subtitle {
        margin: 2px 0 0;
        font-size: 12px;
        color: var(--gsc-text-muted);
    }
    .gsc-modal-close-btn {
        background: none;
        border: none;
        font-size: 18px;
        color: var(--gsc-text-muted);
        cursor: pointer;
        padding: 4px;
        border-radius: 6px;
        line-height: 1;
    }
    .gsc-modal-close-btn:hover { color: var(--gsc-text); }

    /* Modal Unified Stats Strip (Equal height & padding) */
    .gsc-modal-stats {
        padding: 10px 20px;
        background: var(--gsc-card);
        border-bottom: 1px solid var(--gsc-border-light);
        display: grid;
        grid-template-columns: repeat(4, 1fr);
        gap: 10px;
    }
    .gsc-stat-card {
        padding: 10px 14px;
        height: 64px;
        box-sizing: border-box;
        border-radius: 8px;
        background: var(--gsc-bg);
        border: 1px solid var(--gsc-border-light);
        display: flex;
        flex-direction: column;
        justify-content: center;
    }
    .gsc-stat-label {
        font-size: 10px;
        font-weight: 600;
        text-transform: uppercase;
        color: var(--gsc-text-muted);
        letter-spacing: 0.4px;
    }
    .gsc-stat-value {
        font-size: 18px;
        font-weight: 700;
        color: var(--gsc-text);
        margin-top: 3px;
        line-height: 1.1;
    }

    /* Catalog Search & Filters (Equal 34px height) */
    .gsc-cat-toolbar {
        padding: 10px 20px;
        background: var(--gsc-bg);
        border-bottom: 1px solid var(--gsc-border-light);
        display: flex;
        gap: 8px;
        align-items: center;
        flex-wrap: wrap;
    }

    /* Service Catalog Cards List */
    .gsc-cat-list {
        flex: 1;
        overflow-y: auto;
        padding: 14px 20px;
        display: flex;
        flex-direction: column;
        gap: 7px;
    }
    .catalog-service-card {
        display: flex;
        align-items: center;
        gap: 12px;
        padding: 10px 16px;
        background: var(--gsc-card);
        border: 1px solid var(--gsc-border-light);
        border-radius: 8px;
        transition: border-color 150ms, background 150ms, transform 150ms;
        cursor: pointer;
    }
    .catalog-service-card:hover {
        border-color: #CBD5E1;
        background: var(--gsc-hover);
        transform: translateY(-1px);
    }
    .catalog-service-card.selected {
        border-color: var(--gsc-purple);
        background: rgba(var(--gsc-purple-rgb), 0.03);
    }
    .service-icon-box {
        width: 34px;
        height: 34px;
        border-radius: 7px;
        display: flex;
        align-items: center;
        justify-content: center;
        flex-shrink: 0;
        background: var(--gsc-border-light);
    }
    .service-icon-box svg { width: 16px; height: 16px; }
    .service-title {
        font-size: 14px;
        font-weight: 600;
        color: var(--gsc-text);
        line-height: 1.2;
    }
    .service-submeta {
        display: flex;
        align-items: center;
        gap: 6px;
        margin-top: 3px;
        font-size: 11.5px;
        color: var(--gsc-text-muted);
        flex-wrap: wrap;
    }
    .submeta-dot {
        color: var(--gsc-border);
        font-size: 9px;
    }
    .service-desc-preview {
        font-size: 11.5px;
        color: var(--gsc-text-muted);
        margin-top: 2px;
        white-space: nowrap;
        overflow: hidden;
        text-overflow: ellipsis;
        max-width: 500px;
    }
    .service-actions-cell {
        display: flex;
        align-items: center;
        gap: 8px;
        flex-shrink: 0;
    }
    .service-usage-text {
        font-size: 11px;
        font-weight: 500;
        color: var(--gsc-text-muted);
        min-width: 65px;
        text-align: right;
    }
    .gsc-btn-manage {
        width: 116px;
        height: 30px;
        box-sizing: border-box;
        padding: 0 10px;
        font-size: 12px;
        font-weight: 600;
        border-radius: 6px;
        background: var(--gsc-gold-light);
        color: #8C6D23 !important;
        border: 1px solid rgba(200, 169, 81, 0.4);
        display: inline-flex;
        align-items: center;
        justify-content: center;
        cursor: pointer;
        transition: all 150ms ease;
    }
    .gsc-btn-manage:hover {
        background: var(--gsc-gold);
        color: #0F172A !important;
        border-color: var(--gsc-gold);
    }
    [data-theme="dark"] .gsc-btn-manage {
        background: rgba(200, 169, 81, 0.15);
        color: var(--gsc-gold) !important;
        border-color: rgba(200, 169, 81, 0.3);
    }
    [data-theme="dark"] .gsc-btn-manage:hover {
        background: var(--gsc-gold);
        color: #0F172A !important;
    }

    /* Drawer: New/Edit Service (No Mascot) */
    .gsc-drawer {
        position: absolute;
        top: 0;
        right: -500px;
        bottom: 0;
        width: 480px;
        background: var(--gsc-card);
        border-left: 1px solid var(--gsc-border);
        box-shadow: -10px 0 35px rgba(0,0,0,0.15);
        transition: right 0.28s cubic-bezier(0.16, 1, 0.3, 1);
        display: flex;
        flex-direction: column;
        z-index: 20;
    }
    .gsc-drawer-header {
        padding: 14px 20px;
        border-bottom: 1px solid var(--gsc-border);
        display: flex;
        align-items: center;
        justify-content: space-between;
        background: var(--gsc-bg);
    }
    .gsc-drawer-form {
        flex: 1;
        overflow-y: auto;
        padding: 16px 20px;
        display: flex;
        flex-direction: column;
        gap: 14px;
    }
    .drawer-section {
        padding: 12px 14px;
        border-radius: 8px;
        background: var(--gsc-bg);
        border: 1px solid var(--gsc-border-light);
        display: flex;
        flex-direction: column;
        gap: 8px;
    }
    .drawer-section-title {
        font-size: 11px;
        font-weight: 700;
        text-transform: uppercase;
        color: var(--gsc-text);
        letter-spacing: 0.4px;
    }
    .admin-cat-pill-grid {
        display: grid;
        grid-template-columns: repeat(3, 1fr);
        gap: 6px;
    }
    .admin-cat-pill {
        padding: 6px 8px;
        border: 1px solid var(--gsc-border);
        border-radius: 6px;
        background: var(--gsc-card);
        cursor: pointer;
        display: flex;
        align-items: center;
        gap: 5px;
        font-size: 11.5px;
        font-weight: 500;
        color: var(--gsc-text);
        transition: all 0.15s;
    }
    .admin-cat-pill:hover { border-color: var(--gsc-purple); }
    .admin-cat-pill.active {
        border-color: var(--gsc-purple);
        background: var(--gsc-purple);
        color: #FFFFFF;
    }
    .admin-cat-pill.active svg { stroke: #FFFFFF; }

    /* Modern Toggle Switch */
    .modern-switch { position: relative; display: inline-block; width: 38px; height: 22px; flex-shrink: 0; }
    .modern-switch input { opacity: 0; width: 0; height: 0; }
    .modern-slider {
        position: absolute; cursor: pointer; inset: 0; background-color: #CBD5E1;
        transition: 0.2s ease; border-radius: 99px;
    }
    .modern-slider:before {
        position: absolute; content: ""; height: 16px; width: 16px; left: 3px; bottom: 3px;
        background-color: white; transition: 0.2s ease; border-radius: 50%;
        box-shadow: 0 1px 3px rgba(0,0,0,0.2);
    }
    .modern-switch input:checked + .modern-slider { background-color: var(--gsc-purple); }
    .modern-switch input:checked + .modern-slider:before { transform: translateX(16px); }

    /* Responsive Polish */
    @media (max-width: 1200px) {
        .gsc-kpi-grid { grid-template-columns: repeat(3, 1fr); }
    }
    @media (max-width: 1024px) {
        .admin-layout { display: block !important; }
        .admin-content { margin-left: 0 !important; width: 100% !important; padding: 18px 16px 60px !important; }
        .gsc-kpi-grid { grid-template-columns: repeat(3, 1fr) !important; }
    }
    @media (max-width: 768px) {
        .gsc-kpi-grid { grid-template-columns: repeat(2, 1fr) !important; }
        .gsc-exp-grid { grid-template-columns: 1fr; }
        .gsc-card-main-row { flex-direction: column; align-items: flex-start; }
        .gsc-card-status { margin-top: 4px; }
        .gsc-card-actions { width: 100%; justify-content: flex-end; margin-top: 6px; }
        .gsc-modal-stats { grid-template-columns: repeat(2, 1fr); }
    }
    @media (max-width: 640px) {
        .gsc-kpi-grid { grid-template-columns: 1fr !important; }
        .gsc-filter-toolbar { padding: 10px; }
        .gsc-search-wrap { min-width: 100%; }
        .gsc-filter-tabs { width: 100%; overflow-x: auto; }
        .admin-cat-pill-grid { grid-template-columns: repeat(2, 1fr); }
        .gsc-drawer { width: 100%; }
    }
    </style>
</head>
<body>

<div class="admin-layout">
    <?php include 'sidebar.php'; ?>

    
    <div class="admin-content">
        <!-- Floating Greeting & Notification -->
        <div class="admin-topbar-floating">
            <div class="greeting-box">
                <div class="text-muted">Welcome back, 👋</div>
                <div class="admin-name"><?= htmlspecialchars($_SESSION['name'] ?? 'Administrator') ?>!</div>
            </div>
            <?php include '../includes/notifications_dropdown.php'; ?>
        </div>

        <!-- Clean Hotel Operations Header -->
        <div class="gsc-header-row">
            <div class="gsc-header-titles">
                <div class="admin-eyebrow" style="color: #C8A951 !important;">FRONT DESK OPERATIONS</div>
                <h1 class="gsc-page-title">Guest Service Center</h1>
                <p class="gsc-page-subtitle">Real-time guest housekeeping, maintenance dispatch, and concierge requests.</p>
            </div>
            <div class="gsc-header-actions">
                <a href="amenities.php" class="gsc-btn gsc-btn-secondary" style="min-height:44px">Paid Amenity Requests</a>
                <button type="button" class="gsc-btn gsc-btn-gold" onclick="openCatalogModal()">
                    <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><path d="M12 20h9"/><path d="M16.5 3.5a2.121 2.121 0 0 1 3 3L7 19l-4 1 1-4L16.5 3.5z"/></svg>
                    <span>Configure Catalog</span>
                </button>
                <button type="button" class="gsc-btn gsc-btn-secondary" onclick="exportCSV()">
                    <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
                    <span>Export CSV</span>
                </button>
            </div>
        </div>

        <!-- Compact Subtle Info Strip -->
        <div class="gsc-info-strip">
            <div class="gsc-info-strip-left">
                <span class="gsc-info-dot"></span>
                <span class="gsc-info-count"><?= count($catalogList) ?> Service Types Active</span>
                <span class="gsc-info-divider">&bull;</span>
                <span class="gsc-info-categories">Housekeeping, Maintenance, Concierge, and In-Room Dining</span>
            </div>
        </div>

        <!-- 5 Equal KPI Metrics Cards -->
        <div class="gsc-kpi-grid">
            <div data-admin-enter class="gsc-kpi-card kpi-pending" onclick="filterByKPI('pending')">
                <div class="gsc-kpi-icon">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>
                </div>
                <div class="gsc-kpi-content">
                    <div class="gsc-kpi-val" id="kpiPendingVal"><span data-admin-count="<?= (float) ($pendingCount) ?>" data-admin-format="number" data-admin-decimals="<?= strlen(explode('.', (string) ($pendingCount))[1] ?? '') ?>"><?= $pendingCount ?></span></div>
                    <div class="gsc-kpi-label">Pending Dispatch</div>
                </div>
            </div>
            <div data-admin-enter class="gsc-kpi-card kpi-progress" onclick="filterByKPI('in_progress')">
                <div class="gsc-kpi-icon">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M23 4v6h-6"/><path d="M20.49 15a9 9 0 1 1-2.12-9.36L23 10"/></svg>
                </div>
                <div class="gsc-kpi-content">
                    <div class="gsc-kpi-val"><span data-admin-count="<?= (float) ($inProgressCount) ?>" data-admin-format="number" data-admin-decimals="<?= strlen(explode('.', (string) ($inProgressCount))[1] ?? '') ?>"><?= $inProgressCount ?></span></div>
                    <div class="gsc-kpi-label">In Progress</div>
                </div>
            </div>
            <div data-admin-enter class="gsc-kpi-card kpi-completed" onclick="filterByKPI('completed')">
                <div class="gsc-kpi-icon">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="20 6 9 17 4 12"/></svg>
                </div>
                <div class="gsc-kpi-content">
                    <div class="gsc-kpi-val"><span data-admin-count="<?= (float) ($completedTodayCount) ?>" data-admin-format="number" data-admin-decimals="<?= strlen(explode('.', (string) ($completedTodayCount))[1] ?? '') ?>"><?= $completedTodayCount ?></span></div>
                    <div class="gsc-kpi-label">Completed Today</div>
                </div>
            </div>
            <div data-admin-enter class="gsc-kpi-card kpi-overdue <?= $overdueCount > 0 ? 'is-urgent' : '' ?>" onclick="filterByKPI('overdue')">
                <div class="gsc-kpi-icon">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
                </div>
                <div class="gsc-kpi-content">
                    <div class="gsc-kpi-val" id="kpiOverdueVal"><span data-admin-count="<?= (float) ($overdueCount) ?>" data-admin-format="number" data-admin-decimals="<?= strlen(explode('.', (string) ($overdueCount))[1] ?? '') ?>"><?= $overdueCount ?></span></div>
                    <div class="gsc-kpi-label">SLA Overdue</div>
                </div>
            </div>
            <div data-admin-enter class="gsc-kpi-card kpi-emergency <?= $emergencyCount > 0 ? 'is-emergency' : '' ?>" onclick="filterByKPI('emergency')">
                <div class="gsc-kpi-icon">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polygon points="13 2 3 14 12 14 11 22 21 10 12 10 13 2"/></svg>
                </div>
                <div class="gsc-kpi-content">
                    <div class="gsc-kpi-val"><span data-admin-count="<?= (float) ($emergencyCount) ?>" data-admin-format="number" data-admin-decimals="<?= strlen(explode('.', (string) ($emergencyCount))[1] ?? '') ?>"><?= $emergencyCount ?></span></div>
                    <div class="gsc-kpi-label">Emergency</div>
                </div>
            </div>
        </div>

        <!-- Clean Integrated Filter Toolbar -->
        <div class="gsc-filter-toolbar">
            <div class="gsc-search-wrap">
                <svg class="gsc-search-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
                <input type="text" class="gsc-search-input" id="gscSearch" placeholder="Search room #, guest name, request type, or notes..." autocomplete="off">
            </div>

            <div class="gsc-filter-tabs" id="gscFilterTabs">
                <button class="gsc-tab active" data-filter="all">All</button>
                <button class="gsc-tab" data-filter="pending">Pending</button>
                <button class="gsc-tab" data-filter="in_progress">In Progress</button>
                <button class="gsc-tab" data-filter="completed">Completed</button>
                <button class="gsc-tab" data-filter="overdue">Overdue</button>
                <button class="gsc-tab" data-filter="emergency">Emergency</button>
            </div>

            <select class="gsc-select" id="deptSelect" onchange="applyFilters()">
                <option value="all">All Departments</option>
                <option value="housekeeping">Housekeeping</option>
                <option value="engineering">Engineering</option>
                <option value="concierge">Concierge</option>
                <option value="kitchen">Kitchen / Dining</option>
            </select>

            <select class="gsc-select" id="staffSelect" onchange="applyFilters()">
                <option value="all">All Staff</option>
                <option value="unassigned">Unassigned</option>
                <option value="me">Assigned to Me</option>
            </select>

            <div class="gsc-toolbar-count">
                <span id="gscFilteredCount"><?= count($requests) ?></span> requests
            </div>
        </div>

        <!-- Queue Meta Select All Bar -->
        <div class="gsc-queue-header">
            <label class="gsc-select-all-label">
                <input type="checkbox" id="selectAllCheck" onclick="toggleSelectAll(this)">
                <span>Select all</span>
            </label>
            <span class="gsc-queue-count" style="font-size:12px; color:var(--gsc-text-muted);">Real-time dispatch queue</span>
        </div>

        <!-- Floating Bulk Action Toolbar -->
        <div class="gsc-bulk-bar" id="gscBulkBar">
            <span id="bulkCountText" style="font-weight:600; font-size:12px;">0 selected</span>
            <button class="gsc-bulk-btn" onclick="executeBulkAction('mark_completed')">
                <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="20 6 9 17 4 12"/></svg>
                <span>Mark Completed</span>
            </button>
            <button class="gsc-bulk-btn" onclick="executeBulkAction('assign')">
                <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>
                <span>Assign Staff</span>
            </button>
            <button class="gsc-bulk-btn" onclick="executeBulkAction('dismiss')">
                <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="3 6 5 6 21 6"/><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/></svg>
                <span>Dismiss</span>
            </button>
        </div>

        <!-- REQUEST QUEUE WORKSPACE -->
        <?php if (empty($requests)): ?>
        <div style="text-align:center; padding:50px 20px; background:var(--gsc-card); border-radius:var(--radius); border:1px solid var(--gsc-border); color:var(--gsc-text-muted);">
            <svg width="36" height="36" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" style="margin-bottom:10px; color:var(--gsc-text-muted);"><path d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9"/><path d="M13.73 21a2 2 0 0 1-3.46 0"/></svg>
            <h3 style="font-size:16px; font-weight:700; color:var(--gsc-text); margin:0 0 4px;">No Guest Requests in Queue</h3>
            <p style="font-size:13px; margin:0;">When guests submit service requests via their hotel portal, they will appear here with live SLA status.</p>
        </div>
        <?php else: ?>
        <div class="gsc-queue-list" id="gscQueueList">
            <?php foreach ($requests as $r):
                $rid = $r['id'];
                $createdTs = strtotime($r['created_at']);
                $minsWaiting = floor((time() - $createdTs) / 60);
                $humanTime = formatHumanTime($r['created_at']);
                $targetMins = intval($r['target_response_mins'] ?: 15);
                
                $isOverdue = (in_array($r['status'], ['submitted','assigned']) && $minsWaiting > $targetMins);
                $isEmergency = ($r['priority'] === 'emergency');
                $isCompleted = ($r['status'] === 'completed');
                
                $refId = RES_PREFIX . str_pad($r['reservation_id'], 6, '0', STR_PAD_LEFT);
                $dept = strtolower($r['department'] ?? 'housekeeping');
                $category = strtolower($r['category'] ?? 'concierge');
                $priority = strtolower($r['priority'] ?? 'normal');
                $status = strtolower($r['status'] ?? 'submitted');
                $requestType = $r['request_type'] ?? ($r['title'] ?? 'Guest Request');
                
                $staffName = $r['assigned_staff_name'] ?? 'Unassigned';

                $slaClass = 'sla-ok';
                $remMins = $targetMins - $minsWaiting;
                if ($isCompleted) {
                    $slaLabel = 'SLA Met';
                } elseif ($remMins < 0) {
                    $slaClass = 'sla-overdue';
                    $slaLabel = 'Overdue ' . abs($remMins) . 'm';
                } elseif ($remMins <= 5) {
                    $slaClass = 'sla-warn';
                    $slaLabel = $remMins . 'm left';
                } else {
                    $slaLabel = $remMins . 'm left';
                }

                $catIcons = [
                    'housekeeping'   => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 3l1.91 5.81a2 2 0 0 0 1.28 1.28L21 12l-5.81 1.91a2 2 0 0 0-1.28 1.28L12 21l-1.91-5.81a2 2 0 0 0-1.28-1.28L3 12l5.81-1.91a2 2 0 0 0 1.28-1.28L12 3z"/><path d="M5 3l1 3 3 1-3 1-1 3-1-3-3-1 3-1 1-3z"/></svg>',
                    'room_service'   => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9"/><path d="M13.73 21a2 2 0 0 1-3.46 0"/></svg>',
                    'maintenance'    => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M14.7 6.3a1 1 0 0 0 0 1.4l1.6 1.6a1 1 0 0 0 1.4 0l3.77-3.77a6 6 0 0 1-7.94 7.94l-6.91 6.91a2.12 2.12 0 0 1-3-3l6.91-6.91a6 6 0 0 1 7.94-7.94l-3.76 3.76z"/></svg>',
                    'concierge'      => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/></svg>',
                    'transportation' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="1" y="3" width="22" height="13" rx="2"/><path d="M16 8h2"/><circle cx="5.5" cy="18.5" r="2.5"/><circle cx="18.5" cy="18.5" r="2.5"/></svg>',
                    'laundry'        => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="3" width="18" height="18" rx="2"/><circle cx="12" cy="12" r="5"/></svg>',
                    'emergency'      => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>'
                ];
                $catIconHtml = $catIcons[$category] ?? $catIcons['concierge'];

                $hasCustomNotes = !empty($r['description']) && strtolower(trim($r['description'])) !== 'no additional instructions provided by guest.';
            ?>
            <div data-admin-enter class="gsc-card <?= $isOverdue ? 'overdue' : '' ?> <?= $isEmergency ? 'emergency' : '' ?> <?= $isCompleted ? 'completed-quiet' : '' ?>" id="card_<?= $rid ?>"
                 data-search="<?= strtolower($r['room_number'] . ' ' . $r['guest_name'] . ' ' . $refId . ' ' . $requestType . ' ' . $r['description']) ?>"
                 data-status="<?= $status ?>"
                 data-dept="<?= $dept ?>"
                 data-category="<?= $category ?>"
                 data-priority="<?= $priority ?>"
                 data-overdue="<?= $isOverdue ? '1' : '0' ?>"
                 data-assigned="<?= $r['assigned_to'] ?: 'unassigned' ?>"
                 data-created="<?= $createdTs ?>">

                <!-- Collapsed Request Row -->
                <div class="gsc-card-main-row">
                    <!-- Left: Checkbox, Room Pill & Category Icon -->
                    <div class="gsc-card-lead">
                        <input type="checkbox" class="row-checkbox" value="<?= $rid ?>" onclick="updateBulkBar(event)">
                        <div class="gsc-room-pill">
                            <span class="room-pill-num"><?= htmlspecialchars($r['room_number']) ?></span>
                            <span class="room-pill-flr"><?= htmlspecialchars($r['floor'] ?: 'Floor 1') ?></span>
                        </div>
                        <div class="gsc-cat-icon cat-<?= $category ?>" title="<?= ucfirst($category) ?>">
                            <?= $catIconHtml ?>
                        </div>
                    </div>

                    <!-- Center: Primary Info, Optional Notes Preview & Secondary Meta -->
                    <div class="gsc-card-body" onclick="toggleExpand(<?= $rid ?>)">
                        <!-- Primary Info -->
                        <div class="gsc-card-title-row">
                            <h3 class="gsc-req-title"><?= htmlspecialchars($requestType) ?></h3>
                            <span class="gsc-dept-tag dept-<?= $dept ?>"><?= ucfirst($dept) ?></span>
                            
                            <?php if ($priority === 'emergency'): ?>
                            <span class="gsc-prio-tag prio-emergency">Emergency</span>
                            <?php elseif ($priority === 'urgent'): ?>
                            <span class="gsc-prio-tag prio-urgent">Urgent</span>
                            <?php endif; ?>
                        </div>

                        <!-- Optional One-line Preview of Guest Notes -->
                        <?php if ($hasCustomNotes): ?>
                        <div class="gsc-note-preview" title="<?= htmlspecialchars($r['description']) ?>">
                            <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/></svg>
                            <span>&ldquo;<?= htmlspecialchars($r['description']) ?>&rdquo;</span>
                        </div>
                        <?php endif; ?>

                        <!-- Secondary Info Meta Row -->
                        <div class="gsc-card-meta-row">
                            <span class="gsc-meta-guest"><?= htmlspecialchars($r['guest_name']) ?></span>
                            <span class="gsc-meta-dot">&bull;</span>
                            <span class="gsc-meta-ref">#<?= $refId ?></span>
                            <span class="gsc-meta-dot">&bull;</span>
                            <span class="gsc-meta-time">
                                <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>
                                <?= $humanTime ?>
                            </span>
                            <span class="gsc-meta-dot">&bull;</span>
                            <span class="gsc-sla-chip <?= $slaClass ?>"><?= $slaLabel ?></span>
                            <span class="gsc-meta-dot">&bull;</span>
                            <span class="gsc-staff-tag <?= $r['assigned_to'] ? 'has-staff' : '' ?>">
                                <?= $r['assigned_to'] ? htmlspecialchars($staffName) : 'Unassigned' ?>
                            </span>
                        </div>
                    </div>

                    <!-- Vertically Centered Status Column -->
                    <div class="gsc-card-status" onclick="toggleExpand(<?= $rid ?>)" style="cursor: pointer;">
                        <span class="gsc-status-badge st-<?= $status ?>">
                            <span class="st-dot"></span>
                            <?= ucfirst(str_replace('_', ' ', $status)) ?>
                        </span>
                    </div>

                    <!-- Right: Quick Action, Details Toggle & More Menu -->
                    <div class="gsc-card-actions">
                        <?php if ($status === 'submitted'): ?>
                        <button class="gsc-btn-action btn-assign" onclick="claimRequest(<?= $rid ?>)">
                            <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>
                            <span>Assign Me</span>
                        </button>
                        <?php elseif ($status === 'assigned'): ?>
                        <button class="gsc-btn-action btn-start" onclick="quickUpdateStatus(<?= $rid ?>, 'in_progress')">
                            <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polygon points="5 3 19 12 5 21 5 3"/></svg>
                            <span>Start</span>
                        </button>
                        <?php elseif ($status === 'in_progress'): ?>
                        <button class="gsc-btn-action btn-complete" onclick="quickUpdateStatus(<?= $rid ?>, 'completed')">
                            <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="20 6 9 17 4 12"/></svg>
                            <span>Complete</span>
                        </button>
                        <?php endif; ?>

                        <button class="gsc-btn-details" onclick="toggleExpand(<?= $rid ?>)">
                            <span>Details</span>
                            <svg class="gsc-chevron" width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="6 9 12 15 18 9"/></svg>
                        </button>

                        <div class="gsc-dropdown-wrap" id="drop_<?= $rid ?>">
                            <button class="gsc-btn-more" onclick="toggleDropdown(event, <?= $rid ?>)" title="More options">
                                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="1"/><circle cx="19" cy="12" r="1"/><circle cx="5" cy="12" r="1"/></svg>
                            </button>
                            <div class="gsc-dropdown-menu">
                                <a href="tel:<?= urlencode($r['guest_phone']) ?>" class="gsc-dropdown-item">
                                    <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M22 16.92v3a2 2 0 0 1-2.18 2 19.79 19.79 0 0 1-8.63-3.07 19.5 19.5 0 0 1-6-6 19.79 19.79 0 0 1-3.07-8.67A2 2 0 0 1 4.11 2h3a2 2 0 0 1 2 1.72 12.84 12.84 0 0 0 .7 2.81 2 2 0 0 1-.45 2.11L8.09 9.91a16 16 0 0 0 6 6l1.27-1.27a2 2 0 0 1 2.11-.45 12.84 12.84 0 0 0 2.81.7A2 2 0 0 1 22 16.92z"/></svg>
                                    Call Guest
                                </a>
                                <a href="reservations.php?search=<?= urlencode($refId) ?>" class="gsc-dropdown-item">
                                    <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="4" width="18" height="18" rx="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg>
                                    Open Reservation
                                </a>
                                <div class="gsc-dropdown-item" onclick="toggleExpand(<?= $rid ?>); focusNotes(<?= $rid ?>)">
                                    <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/></svg>
                                    Internal Note
                                </div>
                                <div class="gsc-dropdown-item danger" onclick="quickUpdateStatus(<?= $rid ?>, 'dismissed')">
                                    <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="3 6 5 6 21 6"/><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/></svg>
                                    Dismiss / Archive
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Expanded Request Details (5 Structured Sections) -->
                <div class="gsc-card-expanded">
                    <!-- SECTION 5: SERVICE PROGRESSION TIMELINE (Simplified & Clean) -->
                    <div class="gsc-exp-timeline">
                        <div class="gsc-exp-timeline-title">5. Service Progression Timeline</div>
                        <div class="gsc-timeline-stepper">
                            <div class="gsc-timeline-line">
                                <?php
                                $fillWidth = '0%';
                                if ($status === 'assigned') $fillWidth = '33%';
                                elseif ($status === 'in_progress') $fillWidth = '66%';
                                elseif ($status === 'completed') $fillWidth = '100%';
                                ?>
                                <div class="gsc-timeline-line-fill" style="width: <?= $fillWidth ?>;"></div>
                            </div>
                            
                            <div class="gsc-timeline-step done">
                                <div class="gsc-step-node">✓</div>
                                <span class="gsc-step-label">Submitted</span>
                                <span class="gsc-step-time"><?= date('g:i A', strtotime($r['created_at'])) ?></span>
                            </div>
                            
                            <div class="gsc-timeline-step <?= in_array($status, ['assigned', 'in_progress', 'completed']) ? 'done' : ($status === 'submitted' ? 'active' : '') ?>">
                                <div class="gsc-step-node"><?= in_array($status, ['assigned', 'in_progress', 'completed']) ? '✓' : '2' ?></div>
                                <span class="gsc-step-label">Assigned</span>
                                <span class="gsc-step-time"><?= $r['assigned_to'] ? htmlspecialchars($staffName) : 'Pending' ?></span>
                            </div>

                            <div class="gsc-timeline-step <?= in_array($status, ['in_progress', 'completed']) ? 'done' : ($status === 'assigned' ? 'active' : '') ?>">
                                <div class="gsc-step-node"><?= in_array($status, ['in_progress', 'completed']) ? '✓' : '3' ?></div>
                                <span class="gsc-step-label">On the Way</span>
                                <span class="gsc-step-time"><?= $status === 'in_progress' ? 'Active' : ($status === 'completed' ? 'Done' : '—') ?></span>
                            </div>

                            <div class="gsc-timeline-step <?= $status === 'completed' ? 'done' : '' ?>">
                                <div class="gsc-step-node"><?= $status === 'completed' ? '✓' : '4' ?></div>
                                <span class="gsc-step-label">Completed</span>
                                <span class="gsc-step-time"><?= $r['completed_at'] ? date('g:i A', strtotime($r['completed_at'])) : '—' ?></span>
                            </div>
                        </div>
                    </div>

                    <div class="gsc-exp-grid">
                        <!-- LEFT COLUMN: 1. REQUEST OVERVIEW & 4. REQUEST NOTES -->
                        <div>
                            <!-- 1. REQUEST OVERVIEW -->
                            <div class="gsc-exp-section">
                                <div class="gsc-exp-section-title">
                                    <span>1. Request Overview</span>
                                    <span class="gsc-sla-chip <?= $slaClass ?>"><?= $slaLabel ?></span>
                                </div>
                                <div class="gsc-kv-grid">
                                    <div class="gsc-kv-item">
                                        <div class="kv-label">Request Type</div>
                                        <div class="kv-val"><?= htmlspecialchars($requestType) ?></div>
                                    </div>
                                    <div class="gsc-kv-item">
                                        <div class="kv-label">Department</div>
                                        <div class="kv-val"><?= ucfirst($dept) ?></div>
                                    </div>
                                    <div class="gsc-kv-item">
                                        <div class="kv-label">Priority</div>
                                        <div class="kv-val">
                                            <?php if ($priority === 'emergency'): ?>
                                                <span class="gsc-prio-tag prio-emergency">Emergency (~5m)</span>
                                            <?php elseif ($priority === 'urgent'): ?>
                                                <span class="gsc-prio-tag prio-urgent">Urgent (~10m)</span>
                                            <?php else: ?>
                                                <span style="color:var(--gsc-text-muted); font-weight:500;">Normal</span>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                    <div class="gsc-kv-item">
                                        <div class="kv-label">Current Status</div>
                                        <div class="kv-val" style="text-transform:capitalize;">
                                            <span class="gsc-status-badge st-<?= $status ?>" style="padding:1px 6px;">
                                                <span class="st-dot"></span>
                                                <?= str_replace('_', ' ', $status) ?>
                                            </span>
                                        </div>
                                    </div>
                                    <div class="gsc-kv-item">
                                        <div class="kv-label">Target Response SLA</div>
                                        <div class="kv-val"><?= $targetMins ?> minutes</div>
                                    </div>
                                    <div class="gsc-kv-item">
                                        <div class="kv-label">Elapsed Wait Time</div>
                                        <div class="kv-val"><?= $minsWaiting ?> mins (<?= $humanTime ?>)</div>
                                    </div>
                                </div>
                            </div>

                            <!-- 4. REQUEST NOTES -->
                            <div class="gsc-exp-section">
                                <div class="gsc-exp-section-title">
                                    <span>4. Request Notes</span>
                                </div>
                                
                                <div style="font-size:11px; font-weight:600; color:var(--gsc-text-muted); margin-bottom:4px;">Guest Request Details</div>
                                <div class="gsc-guest-req-box">
                                    <?= htmlspecialchars($r['description'] ?: 'No additional instructions provided by guest.') ?>
                                </div>

                                <div style="font-size:11px; font-weight:600; color:var(--gsc-text-muted); margin-bottom:4px;">Internal Staff Notes</div>
                                <div class="gsc-staff-notes-list" id="notesList_<?= $rid ?>">
                                    <?= !empty($r['staff_notes']) ? nl2br(htmlspecialchars($r['staff_notes'])) : '<span style="color:var(--gsc-text-muted); font-style:italic;">No staff notes recorded yet.</span>' ?>
                                </div>
                                <div class="gsc-add-note-box">
                                    <input type="text" class="gsc-note-input" id="newNote_<?= $rid ?>" placeholder="Add internal front-desk note...">
                                    <button type="button" class="gsc-btn-save-note" onclick="saveStaffNote(<?= $rid ?>)">Save Note</button>
                                </div>
                            </div>
                        </div>

                        <!-- RIGHT COLUMN: 2. GUEST & RESERVATION & 3. ASSIGNMENT -->
                        <div>
                            <!-- 2. GUEST & RESERVATION -->
                            <div class="gsc-exp-section">
                                <div class="gsc-exp-section-title">
                                    <span>2. Guest &amp; Reservation</span>
                                    <span style="font-family:monospace; color:var(--gsc-text-muted);">#<?= $refId ?></span>
                                </div>
                                <div class="gsc-kv-grid">
                                    <div class="gsc-kv-item">
                                        <div class="kv-label">Guest Name</div>
                                        <div class="kv-val"><?= htmlspecialchars($r['guest_name']) ?></div>
                                    </div>
                                    <div class="gsc-kv-item">
                                        <div class="kv-label">Assigned Room</div>
                                        <div class="kv-val">Room <?= htmlspecialchars($r['room_number']) ?> (<?= htmlspecialchars($r['room_type']) ?>)</div>
                                    </div>
                                    <div class="gsc-kv-item">
                                        <div class="kv-label">Contact Phone</div>
                                        <div class="kv-val">
                                            <a href="tel:<?= urlencode($r['guest_phone']) ?>"><?= htmlspecialchars($r['guest_phone'] ?: 'Not on file') ?></a>
                                        </div>
                                    </div>
                                    <div class="gsc-kv-item">
                                        <div class="kv-label">Email Address</div>
                                        <div class="kv-val" style="font-size:12px; word-break:break-all;"><?= htmlspecialchars($r['guest_email']) ?></div>
                                    </div>
                                    <div class="gsc-kv-item">
                                        <div class="kv-label">Check-in / Check-out</div>
                                        <div class="kv-val" style="font-size:12px;">
                                            <?= date('M d', strtotime($r['check_in'])) ?> &rarr; <?= date('M d, Y', strtotime($r['check_out'])) ?>
                                        </div>
                                    </div>
                                    <div class="gsc-kv-item">
                                        <div class="kv-label">Occupants</div>
                                        <div class="kv-val"><?= $r['adults'] ?> Adult<?= $r['adults'] > 1 ? 's' : '' ?><?= $r['children'] > 0 ? ', ' . $r['children'] . ' Child' : '' ?></div>
                                    </div>
                                </div>

                                <?php if (!empty($r['rating'])): ?>
                                <div style="margin-top:12px; padding-top:10px; border-top:1px solid var(--gsc-border-light);">
                                    <div class="kv-label">Guest Feedback Rating</div>
                                    <div class="gsc-rating-stars"><?= str_repeat('★', $r['rating']) ?><?= str_repeat('☆', 5 - $r['rating']) ?> (<?= $r['rating'] ?>/5)</div>
                                    <?php if (!empty($r['rating_feedback'])): ?>
                                        <div style="font-size:12px; color:var(--gsc-text); margin-top:2px; font-style:italic;">&ldquo;<?= htmlspecialchars($r['rating_feedback']) ?>&rdquo;</div>
                                    <?php endif; ?>
                                </div>
                                <?php endif; ?>
                            </div>

                            <!-- 3. ASSIGNMENT -->
                            <div class="gsc-exp-section">
                                <div class="gsc-exp-section-title">
                                    <span>3. Assignment</span>
                                </div>
                                <div class="gsc-assign-box">
                                    <div class="gsc-kv-item">
                                        <div class="kv-label">Department Ownership</div>
                                        <div class="kv-val"><?= ucfirst($dept) ?> Department</div>
                                    </div>

                                    <div>
                                        <label class="kv-label" style="display:block; margin-bottom:4px;">Assigned Employee</label>
                                        <select class="gsc-select" style="width:100%;" onchange="assignStaff(<?= $rid ?>, this.value)">
                                            <option value="">Unassigned</option>
                                            <?php foreach ($staffList as $st): ?>
                                            <option value="<?= $st['id'] ?>" <?= $r['assigned_to'] == $st['id'] ? 'selected' : '' ?>>
                                                <?= htmlspecialchars($st['name']) ?> (<?= ucfirst($st['role']) ?>)
                                            </option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>

                                    <button type="button" class="gsc-btn-claim" onclick="claimRequest(<?= $rid ?>)">
                                        <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="margin-right:4px;"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>
                                        Claim Request Myself
                                    </button>

                                    <div style="font-size:11px; color:var(--gsc-text-muted); line-height:1.4; margin-top:4px;">
                                        Submitted: <?= date('M d, g:i A', strtotime($r['created_at'])) ?>
                                        <?php if ($r['completed_at']): ?>
                                            <br>Completed: <?= date('M d, g:i A', strtotime($r['completed_at'])) ?>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

            </div>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>

    </div> <!-- end admin-content -->
</div> <!-- end admin-layout -->

<!-- API-driven controls removed from this copy. -->

<!-- ENTERPRISE HOTEL SERVICE CATALOG CONFIGURATION MANAGER -->
<div id="catalogModal" class="gsc-modal-overlay">
    <div class="gsc-modal-container">
        <!-- Modal Header -->
        <div class="gsc-modal-header">
            <div>
                <h3 class="gsc-modal-title">Guest Service Catalog Manager</h3>
                <p class="gsc-modal-subtitle">Configure hotel service offerings, response SLA targets, and automated staff routing.</p>
            </div>
            <div style="display:flex; align-items:center; gap:10px;">
                <button type="button" onclick="openCatalogDrawer('add')" class="gsc-btn gsc-btn-gold">
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
                    <span>New Service Type</span>
                </button>
                <button type="button" onclick="closeCatalogModal()" class="gsc-modal-close-btn" title="Close">✕</button>
            </div>
        </div>

        <!-- Unified Minimalist Stats Row -->
        <div class="gsc-modal-stats">
            <div data-admin-enter class="gsc-stat-card">
                <div class="gsc-stat-label">Total Services</div>
                <div class="gsc-stat-value"><span data-admin-count="<?= (float) ($totalServices) ?>" data-admin-format="number" data-admin-decimals="<?= strlen(explode('.', (string) ($totalServices))[1] ?? '') ?>"><?= $totalServices ?></span></div>
            </div>
            <div data-admin-enter class="gsc-stat-card">
                <div class="gsc-stat-label">Active Services</div>
                <div class="gsc-stat-value"><span data-admin-count="<?= (float) ($activeServices) ?>" data-admin-format="number" data-admin-decimals="<?= strlen(explode('.', (string) ($activeServices))[1] ?? '') ?>"><?= $activeServices ?></span> <span style="font-size:12px; font-weight:500; color:var(--gsc-text-muted);">(<span data-admin-count="<?= (float) ($activePercentage) ?>" data-admin-format="percent" data-admin-decimals="<?= strlen(explode('.', (string) ($activePercentage))[1] ?? '') ?>" data-admin-suffix="%"><?= $activePercentage ?>%</span>)</span></div>
            </div>
            <div data-admin-enter class="gsc-stat-card">
                <div class="gsc-stat-label">Guest Visible</div>
                <div class="gsc-stat-value"><span data-admin-count="<?= (float) ($guestVisibleCount) ?>" data-admin-format="number" data-admin-decimals="<?= strlen(explode('.', (string) ($guestVisibleCount))[1] ?? '') ?>"><?= $guestVisibleCount ?></span></div>
            </div>
            <div data-admin-enter class="gsc-stat-card">
                <div class="gsc-stat-label">Average Response SLA</div>
                <div class="gsc-stat-value"><span data-admin-count="<?= (float) ($avgSlaMins) ?>" data-admin-format="number" data-admin-decimals="<?= strlen(explode('.', (string) ($avgSlaMins))[1] ?? '') ?>"><?= $avgSlaMins ?></span> <span style="font-size:12px; font-weight:500; color:var(--gsc-text-muted);">mins</span></div>
            </div>
        </div>

        <!-- Search & Filter Toolbar -->
        <div class="gsc-cat-toolbar">
            <div style="position:relative; flex:1; min-width:220px;">
                <input type="text" id="catSearchInput" class="gsc-search-input" placeholder="Search service name, category, department, or description..." oninput="filterCatalogModuleCards()" style="padding-left:34px;">
                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="position:absolute; left:11px; top:50%; transform:translateY(-50%); color:var(--gsc-text-muted);"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
            </div>
            
            <select id="catFilterCategory" class="gsc-select" onchange="filterCatalogModuleCards()">
                <option value="all">All Categories</option>
                <option value="housekeeping">Housekeeping</option>
                <option value="maintenance">Maintenance</option>
                <option value="concierge">Concierge</option>
                <option value="room_service">Room Service</option>
                <option value="frontdesk">Front Desk</option>
                <option value="other">Other</option>
            </select>

            <select id="catFilterDept" class="gsc-select" onchange="filterCatalogModuleCards()">
                <option value="all">All Departments</option>
                <option value="housekeeping">Housekeeping</option>
                <option value="engineering">Engineering</option>
                <option value="concierge">Concierge</option>
                <option value="kitchen">Kitchen</option>
            </select>

            <select id="catFilterPriority" class="gsc-select" onchange="filterCatalogModuleCards()">
                <option value="all">All Priorities</option>
                <option value="normal">Normal Priority</option>
                <option value="urgent">Urgent Priority</option>
                <option value="emergency">Emergency Priority</option>
            </select>

            <select id="catFilterVisibility" class="gsc-select" onchange="filterCatalogModuleCards()">
                <option value="all">All Visibility</option>
                <option value="visible">Guest Visible</option>
                <option value="internal">Internal Only</option>
            </select>

            <select id="catFilterStatus" class="gsc-select" onchange="filterCatalogModuleCards()">
                <option value="all">All Status</option>
                <option value="active">Active</option>
                <option value="disabled">Disabled</option>
                <option value="archived">Archived</option>
            </select>
        </div>

        <!-- Vertically Stacked Service Catalog Cards List -->
        <div class="gsc-cat-list" id="catalogCardContainer">
            <?php 
            $catSvgIconMap = [
                'housekeeping'   => '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 3l1.91 5.81a2 2 0 0 0 1.28 1.28L21 12l-5.81 1.91a2 2 0 0 0-1.28 1.28L12 21l-1.91-5.81a2 2 0 0 0-1.28-1.28L3 12l5.81-1.91a2 2 0 0 0 1.28-1.28L12 3z"/></svg>',
                'maintenance'    => '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M14.7 6.3a1 1 0 0 0 0 1.4l1.6 1.6a1 1 0 0 0 1.4 0l3.77-3.77a6 6 0 0 1-7.94 7.94l-6.91 6.91a2.12 2.12 0 0 1-3-3l6.91-6.91a6 6 0 0 1 7.94-7.94l-3.76 3.76z"/></svg>',
                'concierge'      => '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/></svg>',
                'room_service'   => '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9"/><path d="M13.73 21a2 2 0 0 1-3.46 0"/></svg>',
                'frontdesk'      => '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M22 16.92v3a2 2 0 0 1-2.18 2 19.79 19.79 0 0 1-8.63-3.07 19.5 19.5 0 0 1-6-6 19.79 19.79 0 0 1-3.07-8.67A2 2 0 0 1 4.11 2h3a2 2 0 0 1 2 1.72 12.84 12.84 0 0 0 .7 2.81 2 2 0 0 1-.45 2.11L8.09 9.91a16 16 0 0 0 6 6l1.27-1.27a2 2 0 0 1 2.11-.45 12.84 12.84 0 0 0 2.81.7A2 2 0 0 1 22 16.92z"/></svg>',
                'laundry'        => '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="3" width="18" height="18" rx="2"/><circle cx="12" cy="12" r="5"/></svg>',
                'transportation' => '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="1" y="3" width="22" height="13" rx="2"/><path d="M16 8h2"/><circle cx="5.5" cy="18.5" r="2.5"/><circle cx="18.5" cy="18.5" r="2.5"/></svg>',
                'other'          => '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>'
            ];
            foreach ($catalogList as $catItem): 
                $cIcon = $catSvgIconMap[$catItem['category']] ?? $catSvgIconMap['other'];
                $uCnt = $catItem['usage_count'];
            ?>
            <div data-admin-enter class="catalog-service-card" 
                data-id="<?= $catItem['id'] ?>"
                data-cat="<?= $catItem['category'] ?>" 
                data-dept="<?= $catItem['department'] ?>"
                data-prio="<?= $catItem['default_priority'] ?>"
                data-vis="<?= $catItem['guest_visibility'] ? 'visible' : 'internal' ?>"
                data-status="<?= $catItem['is_archived'] ? 'archived' : ($catItem['is_active'] ? 'active' : 'disabled') ?>"
                onclick='openCatalogDrawer("edit", <?= json_encode($catItem) ?>, this)'>
                
                <!-- Category Icon -->
                <div class="service-icon-box cat-<?= $catItem['category'] ?>">
                    <?= $cIcon ?>
                </div>

                <!-- Main Service Details -->
                <div style="flex:1; min-width:0;">
                    <div class="service-title">
                        <?= htmlspecialchars($catItem['request_type']) ?>
                    </div>

                    <div class="service-submeta">
                        <span><?= ucfirst(str_replace('_', ' ', $catItem['category'])) ?></span>
                        <span class="submeta-dot">&bull;</span>
                        <span><?= ucfirst($catItem['department']) ?> Dept</span>
                        <span class="submeta-dot">&bull;</span>
                        <span><?= $catItem['estimated_response_mins'] ?? 15 ?>m SLA</span>
                        <span class="submeta-dot">&bull;</span>
                        <?php if ($catItem['default_priority'] === 'emergency'): ?>
                            <span class="gsc-prio-tag prio-emergency">Emergency</span>
                        <?php elseif ($catItem['default_priority'] === 'urgent'): ?>
                            <span class="gsc-prio-tag prio-urgent">Urgent</span>
                        <?php else: ?>
                            <span style="color:var(--gsc-text-muted);">Normal</span>
                        <?php endif; ?>
                        <span class="submeta-dot">&bull;</span>
                        <?php if ($catItem['guest_visibility']): ?>
                            <span style="color:#059669; font-weight:500;">Guest Visible</span>
                        <?php else: ?>
                            <span style="color:var(--gsc-text-muted);">Internal Only</span>
                        <?php endif; ?>
                        <span class="submeta-dot">&bull;</span>
                        <?php if ($catItem['is_archived']): ?>
                            <span style="color:#64748B;">Archived</span>
                        <?php elseif ($catItem['is_active']): ?>
                            <span style="color:#059669; font-weight:600;">Active</span>
                        <?php else: ?>
                            <span style="color:#DC2626; font-weight:500;">Disabled</span>
                        <?php endif; ?>
                    </div>

                    <?php if ($catItem['description']): ?>
                        <div class="service-desc-preview">
                            <?= htmlspecialchars($catItem['description']) ?>
                        </div>
                    <?php endif; ?>
                </div>

                <!-- Right Side Actions -->
                <div class="service-actions-cell" onclick="event.stopPropagation()">
                    <span class="service-usage-text">
                        <?= $uCnt ?> request<?= $uCnt === 1 ? '' : 's' ?>
                    </span>
                    <button type="button" class="gsc-btn gsc-btn-manage" onclick='openCatalogDrawer("edit", <?= json_encode($catItem) ?>)'>
                        Manage Service
                    </button>
                    <div class="gsc-dropdown-wrap">
                        <button type="button" class="gsc-btn-more" onclick="toggleCatMenu(<?= $catItem['id'] ?>, event)" title="More options">...</button>
                        <div id="catMenu_<?= $catItem['id'] ?>" class="gsc-dropdown-menu">
                            <div class="gsc-dropdown-item" onclick='openCatalogDrawer("edit", <?= json_encode($catItem) ?>)'>Edit Details</div>
                            <form method="POST" style="margin:0;">
                                <input type="hidden" name="catalog_action" value="duplicate">
                                <input type="hidden" name="catalog_id" value="<?= $catItem['id'] ?>">
                                <button type="submit" class="gsc-dropdown-item" style="width:100%; text-align:left; background:none; border:none;">Duplicate</button>
                            </form>
                            <form method="POST" style="margin:0;">
                                <input type="hidden" name="catalog_action" value="toggle">
                                <input type="hidden" name="catalog_id" value="<?= $catItem['id'] ?>">
                                <button type="submit" class="gsc-dropdown-item" style="width:100%; text-align:left; background:none; border:none;">
                                    <?= $catItem['is_active'] ? 'Disable' : 'Enable' ?>
                                </button>
                            </form>
                            <form method="POST" style="margin:0;">
                                <input type="hidden" name="catalog_action" value="archive">
                                <input type="hidden" name="catalog_id" value="<?= $catItem['id'] ?>">
                                <button type="submit" class="gsc-dropdown-item" style="width:100%; text-align:left; background:none; border:none;">
                                    <?= $catItem['is_archived'] ? 'Unarchive' : 'Archive' ?>
                                </button>
                            </form>
                            <?php if ($uCnt == 0): ?>
                            <form method="POST" style="margin:0;" onsubmit="return confirm('Permanently delete this service type?');">
                                <input type="hidden" name="catalog_action" value="delete">
                                <input type="hidden" name="catalog_id" value="<?= $catItem['id'] ?>">
                                <button type="submit" class="gsc-dropdown-item danger" style="width:100%; text-align:left; background:none; border:none;">Delete</button>
                            </form>
                            <?php else: ?>
                            <div class="gsc-dropdown-item" style="opacity:0.5; cursor:not-allowed;" title="Cannot delete item with active guest history. Disable instead.">Delete</div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </div>
            <?php endforeach; ?>
        </div>

        <!-- RIGHT-SIDE SLIDE-OVER DETAIL EDITOR DRAWER (No Mascot, 5 Structured Sections) -->
        <div id="catalogDrawer" class="gsc-drawer">
            <!-- Drawer Header -->
            <div class="gsc-drawer-header">
                <div>
                    <h4 style="margin:0; font-size:16px; font-weight:700; color:var(--gsc-text);" id="drawerTitle">Manage Hotel Service</h4>
                    <p style="margin:2px 0 0; font-size:12px; color:var(--gsc-text-muted);">Configure service type, department SLA, priority, and visibility.</p>
                </div>
                <button type="button" onclick="closeCatalogDrawer()" class="gsc-modal-close-btn">✕</button>
            </div>

            <!-- Form divided into 5 Clearly Labeled Sections -->
            <form method="POST" class="gsc-drawer-form">
                <input type="hidden" name="catalog_action" id="drawerAction" value="add">
                <input type="hidden" name="catalog_id" id="drawerId" value="">

                <!-- SECTION 1: SERVICE INFORMATION -->
                <div class="drawer-section">
                    <div class="drawer-section-title">1. Service Information</div>
                    
                    <div>
                        <label style="font-size:11px; font-weight:600; color:var(--gsc-text-muted); display:block; margin-bottom:5px;">Category Selection</label>
                        <input type="hidden" name="category" id="drawerCategory" value="housekeeping">
                        
                        <div class="admin-cat-pill-grid">
                            <div class="admin-cat-pill active" data-cat="housekeeping" onclick="selectAdminCatPill('housekeeping')">
                                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 3l1.91 5.81a2 2 0 0 0 1.28 1.28L21 12l-5.81 1.91a2 2 0 0 0-1.28 1.28L12 21l-1.91-5.81a2 2 0 0 0-1.28-1.28L3 12l5.81-1.91a2 2 0 0 0 1.28-1.28L12 3z"/></svg>
                                <span>Housekeeping</span>
                            </div>
                            <div class="admin-cat-pill" data-cat="maintenance" onclick="selectAdminCatPill('maintenance')">
                                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M14.7 6.3a1 1 0 0 0 0 1.4l1.6 1.6a1 1 0 0 0 1.4 0l3.77-3.77a6 6 0 0 1-7.94 7.94l-6.91 6.91a2.12 2.12 0 0 1-3-3l6.91-6.91a6 6 0 0 1 7.94-7.94l-3.76 3.76z"/></svg>
                                <span>Maintenance</span>
                            </div>
                            <div class="admin-cat-pill" data-cat="concierge" onclick="selectAdminCatPill('concierge')">
                                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/></svg>
                                <span>Concierge</span>
                            </div>
                            <div class="admin-cat-pill" data-cat="room_service" onclick="selectAdminCatPill('room_service')">
                                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9"/><path d="M13.73 21a2 2 0 0 1-3.46 0"/></svg>
                                <span>Room Service</span>
                            </div>
                            <div class="admin-cat-pill" data-cat="frontdesk" onclick="selectAdminCatPill('frontdesk')">
                                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M22 16.92v3a2 2 0 0 1-2.18 2 19.79 19.79 0 0 1-8.63-3.07 19.5 19.5 0 0 1-6-6 19.79 19.79 0 0 1-3.07-8.67A2 2 0 0 1 4.11 2h3a2 2 0 0 1 2 1.72 12.84 12.84 0 0 0 .7 2.81 2 2 0 0 1-.45 2.11L8.09 9.91a16 16 0 0 0 6 6l1.27-1.27a2 2 0 0 1 2.11-.45 12.84 12.84 0 0 0 2.81.7A2 2 0 0 1 22 16.92z"/></svg>
                                <span>Front Desk</span>
                            </div>
                            <div class="admin-cat-pill" data-cat="other" onclick="selectAdminCatPill('other')">
                                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
                                <span>Other</span>
                            </div>
                        </div>
                    </div>

                    <div>
                        <label style="font-size:11px; font-weight:600; color:var(--gsc-text-muted); display:block; margin-bottom:4px;">Service Name / Request Type</label>
                        <input type="text" name="request_type" id="drawerTitleInput" class="gsc-search-input" placeholder="e.g. Full Room Cleaning, Extra Towels" oninput="updateLivePreview()" style="font-size:13px;" required>
                    </div>

                    <div>
                        <label style="font-size:11px; font-weight:600; color:var(--gsc-text-muted); display:block; margin-bottom:4px;">Description &amp; Guest Instructions</label>
                        <textarea name="description" id="drawerDesc" class="gsc-search-input" rows="2" placeholder="Brief notes or instructions for guests..." oninput="updateLivePreview()" style="font-size:12px; resize:vertical; font-family:inherit;"></textarea>
                    </div>
                </div>

                <!-- SECTION 2: OPERATIONS & SLA ROUTING -->
                <div class="drawer-section">
                    <div class="drawer-section-title">2. Operations &amp; SLA Routing</div>

                    <div style="display:grid; grid-template-columns: 1fr 1fr; gap:10px;">
                        <div>
                            <label style="font-size:11px; font-weight:600; color:var(--gsc-text-muted); display:block; margin-bottom:4px;">Department</label>
                            <select name="department" id="drawerDept" class="gsc-select" style="width:100%;">
                                <option value="housekeeping">Housekeeping</option>
                                <option value="engineering">Engineering</option>
                                <option value="concierge">Concierge</option>
                                <option value="kitchen">Kitchen / Dining</option>
                            </select>
                        </div>
                        <div>
                            <label style="font-size:11px; font-weight:600; color:var(--gsc-text-muted); display:block; margin-bottom:4px;">Target Response SLA</label>
                            <div style="display:flex; align-items:center; gap:4px;">
                                <input type="number" name="estimated_response_mins" id="drawerSla" class="gsc-search-input" value="15" min="1" max="240" oninput="updateLivePreview()" style="width:100%; font-size:12px;" required>
                                <span style="font-size:11px; color:var(--gsc-text-muted); font-weight:500;">mins</span>
                            </div>
                        </div>
                    </div>

                    <div>
                        <label style="font-size:11px; font-weight:600; color:var(--gsc-text-muted); display:block; margin-bottom:4px;">Default Priority</label>
                        <select name="default_priority" id="drawerPrio" class="gsc-select" style="width:100%;" onchange="updateLivePreview()">
                            <option value="normal">Normal Priority</option>
                            <option value="urgent">Urgent Priority (~10m response)</option>
                            <option value="emergency">Emergency Priority (~5m response)</option>
                        </select>
                    </div>
                </div>

                <!-- SECTION 3: VISIBILITY & STATUS TOGGLES -->
                <div class="drawer-section">
                    <div class="drawer-section-title">3. Visibility &amp; Status Toggles</div>

                    <div style="display:flex; align-items:center; justify-content:space-between; gap:12px;">
                        <div>
                            <div style="font-size:13px; font-weight:600; color:var(--gsc-text);">Guest Visibility</div>
                            <div style="font-size:11px; color:var(--gsc-text-muted);">Show in guest request catalog modal</div>
                        </div>
                        <label class="modern-switch">
                            <input type="checkbox" name="guest_visibility" id="drawerVisibility" value="1" checked onchange="updateLivePreview()">
                            <span class="modern-slider"></span>
                        </label>
                    </div>

                    <div style="display:flex; align-items:center; justify-content:space-between; gap:12px; padding-top:8px; border-top:1px solid var(--gsc-border);">
                        <div>
                            <div style="font-size:13px; font-weight:600; color:var(--gsc-text);">Active Status</div>
                            <div style="font-size:11px; color:var(--gsc-text-muted);">Enable service for operational routing</div>
                        </div>
                        <label class="modern-switch">
                            <input type="checkbox" name="is_active" id="drawerActive" value="1" checked onchange="updateLivePreview()">
                            <span class="modern-slider"></span>
                        </label>
                    </div>
                </div>

                <!-- SECTION 4: LIVE GUEST MODAL PREVIEW -->
                <div class="drawer-section" style="background:var(--gsc-gold-light); border-color:rgba(200, 169, 81, 0.3);">
                    <div style="display:flex; align-items:center; justify-content:space-between;">
                        <span class="drawer-section-title" style="color:var(--gsc-gold);">4. Live Guest Modal Preview</span>
                        <span style="font-size:10px; font-weight:600; color:var(--gsc-text-muted);">Guest View</span>
                    </div>

                    <!-- Mini Live Card Replica -->
                    <div style="padding:12px; border-radius:8px; background:var(--gsc-card); border:1px solid var(--gsc-border); box-shadow:var(--shadow-sm);">
                        <div style="display:flex; align-items:center; justify-content:space-between; margin-bottom:5px;">
                            <span id="prevCategoryPill" style="font-size:10px; font-weight:700; text-transform:uppercase; color:#7C3AED; background:rgba(124,58,237,0.08); padding:2px 6px; border-radius:4px;">Housekeeping</span>
                            <span id="prevPriorityPill" class="gsc-prio-tag prio-normal" style="font-size:9px;">Normal</span>
                        </div>
                        <div id="prevTitle" style="font-size:13px; font-weight:700; color:var(--gsc-text);">Full Room Cleaning</div>
                        <div id="prevDesc" style="font-size:11px; color:var(--gsc-text-muted); margin-top:2px;">Regular daily housekeeping & bedsheets refresh.</div>
                        <div style="display:flex; align-items:center; gap:4px; font-size:11px; font-weight:600; color:var(--gsc-gold); margin-top:6px;">
                            <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>
                            <span id="prevSlaText">Estimated ~15 mins response</span>
                        </div>
                    </div>
                </div>

                <!-- SECTION 5: AUTOMATED OPERATIONAL WORKFLOW -->
                <div class="drawer-section" style="flex-direction:row; align-items:center; gap:10px;">
                    <div style="width:28px; height:28px; border-radius:6px; background:rgba(var(--gsc-purple-rgb), 0.08); color:var(--gsc-purple); display:flex; align-items:center; justify-content:center; flex-shrink:0;">
                        <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><line x1="12" y1="16" x2="12" y2="12"/><line x1="12" y1="8" x2="12.01" y2="8"/></svg>
                    </div>
                    <div>
                        <div style="font-size:11px; font-weight:700; color:var(--gsc-text);">5. Automated Operational Workflow</div>
                        <div style="font-size:11px; color:var(--gsc-text-muted); margin-top:1px;">Guest requests are routed to department dispatch with active SLA response timers.</div>
                    </div>
                </div>

                <!-- Drawer Footer Actions -->
                <div style="margin-top:auto; padding-top:14px; border-top:1px solid var(--gsc-border); display:flex; gap:10px;">
                    <button type="button" class="gsc-btn gsc-btn-secondary" style="flex:1; justify-content:center;" onclick="closeCatalogDrawer()">Cancel</button>
                    <button type="submit" class="gsc-btn gsc-btn-gold" style="flex:1; justify-content:center;" id="drawerSubmitBtn">Save Changes</button>
                </div>
            </form>
        </div>
    </div>
</div>

<script>
// Service Catalog Modal Functions
function openCatalogModal() {
    document.getElementById('catalogModal').style.display = 'flex';
}
function closeCatalogModal() {
    document.getElementById('catalogModal').style.display = 'none';
    closeCatalogDrawer();
}

function selectAdminCatPill(catKey) {
    catKey = catKey || 'housekeeping';
    const input = document.getElementById('drawerCategory');
    if (input) input.value = catKey;
    
    document.querySelectorAll('.admin-cat-pill').forEach(pill => {
        if (pill.getAttribute('data-cat') === catKey) {
            pill.classList.add('active');
        } else {
            pill.classList.remove('active');
        }
    });
    
    autoAssignDepartment(catKey);
    updateLivePreview();
}

function openCatalogDrawer(mode = 'add', item = null, cardEl = null) {
    if (cardEl) {
        document.querySelectorAll('.catalog-service-card').forEach(c => c.classList.remove('selected'));
        cardEl.classList.add('selected');
    }

    const drawer = document.getElementById('catalogDrawer');
    drawer.style.right = '0px';

    if (mode === 'add') {
        document.getElementById('drawerTitle').textContent = 'New Service Offering';
        document.getElementById('drawerAction').value = 'add';
        document.getElementById('drawerId').value = '';
        selectAdminCatPill('housekeeping');
        document.getElementById('drawerTitleInput').value = '';
        document.getElementById('drawerDept').value = 'housekeeping';
        document.getElementById('drawerSla').value = 15;
        document.getElementById('drawerPrio').value = 'normal';
        document.getElementById('drawerDesc').value = '';
        document.getElementById('drawerVisibility').checked = true;
        document.getElementById('drawerActive').checked = true;
        document.getElementById('drawerSubmitBtn').textContent = '+ Create Service';
    } else if (mode === 'edit' && item) {
        document.getElementById('drawerTitle').textContent = 'Manage Hotel Service';
        document.getElementById('drawerAction').value = 'edit';
        document.getElementById('drawerId').value = item.id;
        selectAdminCatPill(item.category || 'housekeeping');
        document.getElementById('drawerTitleInput').value = item.request_type;
        document.getElementById('drawerDept').value = item.department;
        document.getElementById('drawerSla').value = item.estimated_response_mins || 15;
        document.getElementById('drawerPrio').value = item.default_priority;
        document.getElementById('drawerDesc').value = item.description || '';
        document.getElementById('drawerVisibility').checked = (item.guest_visibility == 1);
        document.getElementById('drawerActive').checked = (item.is_active == 1);
        document.getElementById('drawerSubmitBtn').textContent = 'Save Changes';
    }

    updateLivePreview();
}

function closeCatalogDrawer() {
    const drawer = document.getElementById('catalogDrawer');
    if (drawer) drawer.style.right = '-500px';
    document.querySelectorAll('.catalog-service-card').forEach(c => c.classList.remove('selected'));
}

function autoAssignDepartment(cat) {
    const deptSelect = document.getElementById('drawerDept');
    if (!deptSelect) return;

    const map = {
        housekeeping: 'housekeeping',
        laundry: 'housekeeping',
        maintenance: 'engineering',
        room_service: 'kitchen',
        concierge: 'concierge',
        transportation: 'concierge',
        frontdesk: 'concierge',
        other: 'concierge'
    };
    if (map[cat]) {
        deptSelect.value = map[cat];
    }
}

function updateLivePreview() {
    const cat = document.getElementById('drawerCategory')?.value || 'housekeeping';
    const title = document.getElementById('drawerTitleInput')?.value || 'New Service Offering';
    const sla = document.getElementById('drawerSla')?.value || '15';
    const prio = document.getElementById('drawerPrio')?.value || 'normal';
    const desc = document.getElementById('drawerDesc')?.value || 'Brief instructions displayed to guests...';

    const pTitle = document.getElementById('prevTitle');
    const pDesc = document.getElementById('prevDesc');
    const pCatPill = document.getElementById('prevCategoryPill');
    const pPrioPill = document.getElementById('prevPriorityPill');
    const pSlaText = document.getElementById('prevSlaText');

    if (pTitle) pTitle.textContent = title;
    if (pDesc) pDesc.textContent = desc;
    if (pCatPill) pCatPill.textContent = cat.replace('_', ' ').toUpperCase();
    if (pSlaText) pSlaText.textContent = `Estimated ~${sla} mins response`;

    if (pPrioPill) {
        pPrioPill.className = `gsc-prio-tag prio-${prio}`;
        pPrioPill.textContent = prio;
    }
}

function filterCatalogModuleCards() {
    const q = (document.getElementById('catSearchInput')?.value || '').toLowerCase();
    const cat = document.getElementById('catFilterCategory')?.value || 'all';
    const dept = document.getElementById('catFilterDept')?.value || 'all';
    const prio = document.getElementById('catFilterPriority')?.value || 'all';
    const vis = document.getElementById('catFilterVisibility')?.value || 'all';
    const st = document.getElementById('catFilterStatus')?.value || 'all';

    document.querySelectorAll('#catalogCardContainer .catalog-service-card').forEach(card => {
        const text = card.textContent.toLowerCase();
        const rCat = card.dataset.cat;
        const rDept = card.dataset.dept;
        const rPrio = card.dataset.prio;
        const rVis = card.dataset.vis;
        const rSt = card.dataset.status;

        const mQ = !q || text.includes(q);
        const mCat = (cat === 'all') || (rCat === cat);
        const mDept = (dept === 'all') || (rDept === dept);
        const mPrio = (prio === 'all') || (rPrio === prio);
        const mVis = (vis === 'all') || (rVis === vis);
        const mSt = (st === 'all') || (rSt === st);

        card.style.display = (mQ && mCat && mDept && mPrio && mVis && mSt) ? 'flex' : 'none';
    });
}

function toggleCatMenu(id, e) {
    if (e) e.stopPropagation();
    document.querySelectorAll('.gsc-dropdown-menu').forEach(m => {
        if (m.id !== 'catMenu_' + id) m.style.display = 'none';
    });
    const menu = document.getElementById('catMenu_' + id);
    if (menu) {
        menu.style.display = (menu.style.display === 'flex') ? 'none' : 'flex';
    }
}

document.addEventListener('click', function() {
    document.querySelectorAll('.gsc-dropdown-menu').forEach(m => m.style.display = 'none');
});
</script>
</body>
</html>
