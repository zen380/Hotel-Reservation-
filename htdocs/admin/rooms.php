<?php
require_once '../config/db.php';
require_once '../includes/auth.php';
require_once __DIR__.'/../includes/room_amenities.php';
requireLogin(); requireAdmin();
require_once __DIR__.'/../includes/admin_operations.php';

// Ensure gallery table exists (seamless compatibility for InfinityFree / local)
$pdo->exec("CREATE TABLE IF NOT EXISTS reserva_room_images (
    id INT(11) AUTO_INCREMENT PRIMARY KEY,
    room_id INT(11) NOT NULL,
    image_url VARCHAR(500) NOT NULL,
    sort_order INT DEFAULT 0,
    FOREIGN KEY (room_id) REFERENCES reserva_rooms(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

// Helper function to safely handle multi-file uploads (100% InfinityFree compatible)
function saveUploadedRoomPhotos($filesKey, $targetDir = '../uploads/rooms/') {
    if (!is_dir($targetDir)) {
        @mkdir($targetDir, 0777, true);
    }
    $uploadedPaths = [];
    if (!isset($_FILES[$filesKey])) {
        return $uploadedPaths;
    }

    $names = (array)$_FILES[$filesKey]['name'];
    $tmpNames = (array)$_FILES[$filesKey]['tmp_name'];
    $errors = (array)$_FILES[$filesKey]['error'];
    $allowedExts = ['jpg', 'jpeg', 'png', 'webp'];

    for ($i = 0; $i < count($names); $i++) {
        if (isset($errors[$i]) && $errors[$i] === UPLOAD_ERR_OK && !empty($tmpNames[$i]) && is_uploaded_file($tmpNames[$i])) {
            $ext = strtolower(pathinfo($names[$i], PATHINFO_EXTENSION));
            if (in_array($ext, $allowedExts)) {
                $filename = uniqid('room_') . '_' . bin2hex(random_bytes(3)) . '.' . $ext;
                $dest = $targetDir . $filename;
                if (@move_uploaded_file($tmpNames[$i], $dest)) {
                    $uploadedPaths[] = 'uploads/rooms/' . $filename;
                }
            }
        }
    }
    return $uploadedPaths;
}

// Handle Form Submissions
$errorMsg = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    if(in_array($action,['add','update'],true)){
        try{$validatedAmenities=reservaRoomAmenitiesToStorage($_POST['amenities']??[]);}
        catch(InvalidArgumentException $e){$_SESSION['room_amenity_error']=$e->getMessage();header('Location: rooms.php?error=amenities');exit;}
    }

    // 1. ADD ROOM
    if ($action === 'add') {
        // Support multi-photo upload
        $uploadedPhotos = saveUploadedRoomPhotos('room_photos');
        if (empty($uploadedPhotos) && isset($_FILES['room_image'])) {
            $uploadedPhotos = saveUploadedRoomPhotos('room_image');
        }

        $frontIndex = intval($_POST['front_photo_index'] ?? 0);
        if ($frontIndex < 0 || $frontIndex >= count($uploadedPhotos)) {
            $frontIndex = 0;
        }

        $frontImage = !empty($uploadedPhotos) ? $uploadedPhotos[$frontIndex] : null;

        $amenities = $validatedAmenities;
        $housekeeping = in_array($_POST['housekeeping_status'] ?? '', ['clean', 'used', 'dirty', 'in_progress']) ? $_POST['housekeeping_status'] : 'clean';
        if ($housekeeping === 'dirty') $housekeeping = 'used';
        $status = in_array($_POST['status'] ?? '', ['available', 'booked', 'maintenance']) ? $_POST['status'] : 'available';

        $stmt = $pdo->prepare("INSERT INTO reserva_rooms (room_number, room_type, floor, price_per_night, capacity, description, status, housekeeping_status, image, amenities) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
        $stmt->execute([
            trim($_POST['room_number']), 
            trim($_POST['room_type']), 
            trim($_POST['floor'] ?? '1st Floor'), 
            floatval($_POST['price']), 
            intval($_POST['capacity']), 
            trim($_POST['description'] ?? ''), 
            $status,
            $housekeeping,
            $frontImage,
            $amenities
        ]);
        $newRoomId = $pdo->lastInsertId();

        // Save all uploaded photos to reserva_room_images gallery
        if (!empty($uploadedPhotos) && $newRoomId) {
            $imgStmt = $pdo->prepare("INSERT INTO reserva_room_images (room_id, image_url, sort_order) VALUES (?, ?, ?)");
            $order = 1;
            foreach ($uploadedPhotos as $idx => $pUrl) {
                $sort = ($idx === $frontIndex) ? 0 : $order++;
                $imgStmt->execute([$newRoomId, $pUrl, $sort]);
            }
        }
        header('Location: rooms.php?msg=added');
        exit;
    }

    // 2. UPDATE ROOM
    if ($action === 'update') {
        $id = intval($_POST['id']);
        $roomNumber = trim($_POST['room_number']);
        $roomType = trim($_POST['room_type']);
        $floor = trim($_POST['floor'] ?? '1st Floor');
        $price = floatval($_POST['price']);
        $capacity = intval($_POST['capacity']);
        $status = in_array($_POST['status'] ?? '', ['available', 'booked', 'maintenance']) ? $_POST['status'] : 'available';
        $housekeeping = in_array($_POST['housekeeping_status'] ?? '', ['clean', 'used', 'dirty', 'in_progress']) ? $_POST['housekeeping_status'] : 'clean';
        if ($housekeeping === 'dirty') $housekeeping = 'used';
        $description = trim($_POST['description'] ?? '');
        $amenities = $validatedAmenities;

        // Upload any newly selected photos
        $newPhotos = saveUploadedRoomPhotos('room_photos');
        if (empty($newPhotos) && isset($_FILES['room_image'])) {
            $newPhotos = saveUploadedRoomPhotos('room_image');
        }

        // Add new photos to gallery
        if (!empty($newPhotos)) {
            $imgStmt = $pdo->prepare("INSERT INTO reserva_room_images (room_id, image_url, sort_order) VALUES (?, ?, ?)");
            $maxOrder = $pdo->query("SELECT COALESCE(MAX(sort_order), 0) FROM reserva_room_images WHERE room_id = $id")->fetchColumn();
            foreach ($newPhotos as $idx => $pUrl) {
                $imgStmt->execute([$id, $pUrl, intval($maxOrder) + $idx + 1]);
            }
        }

        // Determine target front photo:
        // 1) Chosen new upload index?
        // 2) Or chosen existing gallery photo?
        $chosenNewIndex = isset($_POST['chosen_new_front_index']) ? intval($_POST['chosen_new_front_index']) : -1;
        $chosenExisting = trim($_POST['chosen_front_image'] ?? '');

        $targetFrontImage = null;
        if ($chosenNewIndex >= 0 && isset($newPhotos[$chosenNewIndex])) {
            $targetFrontImage = $newPhotos[$chosenNewIndex];
        } elseif (!empty($chosenExisting)) {
            $targetFrontImage = $chosenExisting;
        } elseif (!empty($newPhotos)) {
            $curImg = $pdo->query("SELECT image FROM reserva_rooms WHERE id = $id")->fetchColumn();
            if (empty($curImg)) {
                $targetFrontImage = $newPhotos[0];
            }
        }

        if ($targetFrontImage !== null) {
            $stmt = $pdo->prepare("UPDATE reserva_rooms SET room_number=?, room_type=?, floor=?, price_per_night=?, capacity=?, description=?, status=?, housekeeping_status=?, amenities=?, image=? WHERE id=?");
            $stmt->execute([$roomNumber, $roomType, $floor, $price, $capacity, $description, $status, $housekeeping, $amenities, $targetFrontImage, $id]);
            
            // Ensure the front photo is in the gallery
            $chk = $pdo->prepare("SELECT COUNT(*) FROM reserva_room_images WHERE room_id = ? AND image_url = ?");
            $chk->execute([$id, $targetFrontImage]);
            if ($chk->fetchColumn() == 0) {
                $pdo->prepare("INSERT INTO reserva_room_images (room_id, image_url, sort_order) VALUES (?, ?, 0)")->execute([$id, $targetFrontImage]);
            }
        } else {
            $stmt = $pdo->prepare("UPDATE reserva_rooms SET room_number=?, room_type=?, floor=?, price_per_night=?, capacity=?, description=?, status=?, housekeeping_status=?, amenities=? WHERE id=?");
            $stmt->execute([$roomNumber, $roomType, $floor, $price, $capacity, $description, $status, $housekeeping, $amenities, $id]);
        }

        header('Location: rooms.php?msg=updated');
        exit;
    }

    // 3. QUICK STATUS CHANGE (Available / Maintenance)
    if ($action === 'set_status') {
        $id = intval($_POST['id']);
        $status = in_array($_POST['status'] ?? '', ['available', 'booked', 'maintenance']) ? $_POST['status'] : 'available';
        $pdo->prepare("UPDATE reserva_rooms SET status = ? WHERE id = ?")->execute([$status, $id]);
        header('Location: rooms.php?msg=saved');
        exit;
    }

    // 4. QUICK HOUSEKEEPING CHANGE (Clean / Needs Cleaning / Cleaning)
    if ($action === 'set_housekeeping') {
        $id = intval($_POST['id']);
        $hk = in_array($_POST['housekeeping_status'] ?? '', ['clean', 'used', 'dirty', 'in_progress']) ? $_POST['housekeeping_status'] : 'clean';
        if ($hk === 'dirty') $hk = 'used';
        $pdo->prepare("UPDATE reserva_rooms SET housekeeping_status = ? WHERE id = ?")->execute([$hk, $id]);
        header('Location: rooms.php?msg=saved');
        exit;
    }

    // 5. DELETE ROOM
    if ($action === 'delete') {
        $roomId = intval($_POST['id']);
        $check = $pdo->prepare("SELECT COUNT(*) FROM reserva_reservations WHERE room_id = ? AND status IN ('pending', 'confirmed', 'checked_in')");
        $check->execute([$roomId]);
        if ($check->fetchColumn() > 0) {
            header('Location: rooms.php?error=active_bookings');
            exit;
        } else {
            $pdo->prepare("DELETE FROM reserva_rooms WHERE id = ?")->execute([$roomId]);
            header('Location: rooms.php?msg=deleted');
            exit;
        }
    }
}

// Fetch all rooms with active booking details, current guest, and upcoming reservations
$adminRoomSnapshot=adminRoomSnapshot($pdo);
$rooms=adminApplyRoomSnapshot($adminRoomSnapshot['rooms'],$adminRoomSnapshot);
usort($rooms,fn($a,$b)=>strnatcmp($a['room_number'],$b['room_number']));

// Fetch all gallery images grouped by room_id and attach to each room
$galleryByRoom = [];
$gStmt = $pdo->query("SELECT id, room_id, image_url, sort_order FROM reserva_room_images ORDER BY room_id, sort_order ASC, id ASC");
if ($gStmt) {
    while ($row = $gStmt->fetch(PDO::FETCH_ASSOC)) {
        $galleryByRoom[$row['room_id']][] = $row;
    }
}

foreach ($rooms as &$r) {
    $gal = $galleryByRoom[$r['id']] ?? [];
    if (!empty($r['image'])) {
        $found = false;
        foreach ($gal as $item) {
            if ($item['image_url'] === $r['image']) {
                $found = true;
                break;
            }
        }
        if (!$found) {
            array_unshift($gal, [
                'id' => 0,
                'room_id' => $r['id'],
                'image_url' => $r['image'],
                'sort_order' => 0
            ]);
        }
    }
    $r['gallery'] = $gal;
}
unset($r);

// Counter totals and table rows share one inventory snapshot.
$totalRooms=$adminRoomSnapshot['total'];
$availableCount=$adminRoomSnapshot['counts']['vacant'];
$occupiedCount=$adminRoomSnapshot['counts']['occupied'];
$maintenanceCount=$adminRoomSnapshot['counts']['maintenance'];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <?php require_once __DIR__ . '/../includes/favicon.php'; echo reservaFaviconLinks('../'); ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Room Management - RESERVA Admin</title>
    <link rel="stylesheet" href="../assets/css/style.css?v=<?= time() ?>">
    <style>
        /* Design Tokens & Theme Variables */
        :root {
            --rm-surface: #FFFFFF;
            --rm-surface-subtle: #F8FAFC;
            --rm-bg: #F8FAFC;
            --rm-border: #E2E8F0;
            --rm-border-subtle: #F1F5F9;
            --rm-text-primary: #0F172A;
            --rm-text-secondary: #64748B;
            --rm-text-muted: #94A3B8;
            --rm-purple: #7C3AED;
            --rm-purple-hover: #6D28D9;
            --rm-gold: #C8A951;
            --rm-gold-hover: #B3933B;
            --rm-green: #059669;
            --rm-amber: #D97706;
            --rm-red: #DC2626;
            --rm-blue: #2563EB;
            --rm-hover-bg: #F8FAFC;
            --rm-card-shadow: 0 1px 3px rgba(0, 0, 0, 0.04), 0 1px 2px rgba(0, 0, 0, 0.02);
            --rm-card-shadow-hover: 0 8px 16px -2px rgba(0, 0, 0, 0.06), 0 4px 6px -2px rgba(0, 0, 0, 0.03);
            --radius: 14px;
        }

        [data-theme="dark"] {
            --rm-surface: #1E293B;
            --rm-surface-subtle: #172033;
            --rm-bg: #0F172A;
            --rm-border: #334155;
            --rm-border-subtle: #1E293B;
            --rm-text-primary: #F8FAFC;
            --rm-text-secondary: #94A3B8;
            --rm-text-muted: #64748B;
            --rm-purple: #A855F7;
            --rm-purple-hover: #9333EA;
            --rm-gold: #EAB308;
            --rm-gold-hover: #CA8A04;
            --rm-green: #34D399;
            --rm-amber: #FBBF24;
            --rm-red: #F87171;
            --rm-blue: #60A5FA;
            --rm-hover-bg: rgba(255, 255, 255, 0.03);
            --rm-card-shadow: 0 4px 6px -1px rgba(0,0,0,0.2);
            --rm-card-shadow-hover: 0 10px 20px -3px rgba(0,0,0,0.3);
        }

        /* Page Header */
        .rm-header-row {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 24px;
            gap: 16px;
            flex-wrap: wrap;
        }
        .rm-page-title {
            margin: 0 0 6px 0;
            font-size: 26px;
            font-weight: 700;
            color: var(--rm-text-primary);
            letter-spacing: -0.3px;
        }
        .rm-page-subtitle {
            margin: 0;
            font-size: 14px;
            color: var(--rm-text-secondary);
        }

        .btn-header-add {
            background: linear-gradient(135deg, #7C3AED 0%, #6D28D9 100%);
            color: #FFFFFF !important;
            font-weight: 600;
            font-size: 13.5px;
            padding: 10px 20px;
            border-radius: 10px;
            border: none;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            gap: 8px;
            box-shadow: 0 2px 8px rgba(124, 58, 237, 0.28);
            transition: all 0.2s ease;
            white-space: nowrap;
        }
        .btn-header-add:hover {
            transform: translateY(-1px);
            box-shadow: 0 4px 14px rgba(124, 58, 237, 0.38);
        }

        /* KPI Dashboard Cards */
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
            background: var(--rm-surface);
            border-radius: var(--radius);
            border: 1px solid var(--rm-border);
            padding: 20px 22px;
            box-shadow: var(--rm-card-shadow);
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
            box-shadow: var(--rm-card-shadow-hover);
            border-color: var(--rm-text-muted);
        }
        .kpi-card.active {
            border-color: var(--rm-purple);
            box-shadow: 0 0 0 2px rgba(124, 58, 237, 0.2), var(--rm-card-shadow-hover);
            background: var(--rm-surface);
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
            color: var(--rm-text-secondary);
            text-transform: uppercase;
            letter-spacing: 0.4px;
        }
        .kpi-icon-pill {
            width: 34px;
            height: 34px;
            border-radius: 9px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            flex-shrink: 0;
        }
        .kpi-icon-total { background: rgba(124, 58, 237, 0.1); color: var(--rm-purple); }
        .kpi-icon-available { background: rgba(16, 185, 129, 0.1); color: var(--rm-green); }
        .kpi-icon-occupied { background: rgba(37, 99, 235, 0.1); color: var(--rm-blue); }
        .kpi-icon-maintenance { background: rgba(245, 158, 11, 0.1); color: var(--rm-amber); }

        .kpi-value {
            font-size: 26px;
            font-weight: 700;
            color: var(--rm-text-primary);
            font-family: 'Playfair Display', Georgia, serif;
            line-height: 1.15;
            margin: 8px 0 4px;
            letter-spacing: -0.3px;
        }
        .kpi-desc {
            font-size: 12px;
            color: var(--rm-text-secondary);
            display: flex;
            align-items: center;
            gap: 4px;
        }

        /* Toolbar & Search Filters */
        .toolbar {
            display: flex;
            flex-wrap: wrap;
            gap: 12px;
            justify-content: space-between;
            align-items: center;
            background: var(--rm-surface);
            padding: 14px 18px;
            border-radius: var(--radius);
            border: 1px solid var(--rm-border);
            margin-bottom: 20px;
            box-shadow: var(--rm-card-shadow);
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
            min-width: 240px;
            flex: 1;
            max-width: 320px;
        }
        .search-box svg {
            position: absolute;
            left: 12px;
            top: 50%;
            transform: translateY(-50%);
            color: var(--rm-text-muted);
            pointer-events: none;
        }
        .search-input {
            width: 100%;
            height: 40px;
            box-sizing: border-box;
            padding: 8px 34px 8px 36px;
            border-radius: 9px;
            border: 1px solid var(--rm-border);
            font-family: 'Inter', sans-serif;
            font-size: 13px;
            outline: none;
            background: var(--rm-surface);
            color: var(--rm-text-primary);
            transition: all 0.18s ease;
        }
        .search-input:focus {
            border-color: var(--rm-purple);
            box-shadow: 0 0 0 2px rgba(124, 58, 237, 0.15);
        }
        .search-clear-btn {
            position: absolute;
            right: 10px;
            top: 50%;
            transform: translateY(-50%);
            background: none;
            border: none;
            color: var(--rm-text-muted);
            cursor: pointer;
            font-size: 16px;
            line-height: 1;
            padding: 2px 4px;
        }
        .search-clear-btn:hover { color: var(--rm-text-primary); }

        .filter-select {
            height: 40px;
            box-sizing: border-box;
            padding: 8px 12px;
            border-radius: 9px;
            border: 1px solid var(--rm-border);
            font-family: 'Inter', sans-serif;
            font-size: 13px;
            outline: none;
            background: var(--rm-surface);
            cursor: pointer;
            color: var(--rm-text-primary);
            font-weight: 500;
            transition: border 0.18s;
        }
        .filter-select:focus {
            border-color: var(--rm-purple);
        }
        [data-theme="dark"] .filter-select option {
            background: var(--rm-surface);
        }

        /* Segment Controls for Quick Housekeeping / Room Type Filters */
        .segment-control {
            display: inline-flex;
            background: var(--rm-surface-subtle);
            border-radius: 9px;
            padding: 3px;
            border: 1px solid var(--rm-border);
            gap: 3px;
            height: 40px;
            box-sizing: border-box;
            align-items: center;
        }
        .segment-btn {
            padding: 0 12px;
            height: 32px;
            font-size: 12.5px;
            font-weight: 600;
            color: var(--rm-text-secondary);
            border: none;
            background: transparent;
            border-radius: 7px;
            cursor: pointer;
            transition: all 0.18s;
            white-space: nowrap;
            display: inline-flex;
            align-items: center;
        }
        .segment-btn:hover {
            color: var(--rm-text-primary);
        }
        .segment-btn.active {
            background: var(--rm-surface);
            color: var(--rm-text-primary);
            box-shadow: 0 1px 3px rgba(0,0,0,0.06);
            border: 1px solid var(--rm-border);
        }

        /* Data Table */
        .table-container {
            background: var(--rm-surface);
            border-radius: var(--radius);
            border: 1px solid var(--rm-border);
            overflow: hidden;
            box-shadow: var(--rm-card-shadow);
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
            color: var(--rm-text-secondary);
            text-transform: uppercase;
            letter-spacing: 0.5px;
            border-bottom: 1px solid var(--rm-border);
            background: var(--rm-surface-subtle);
            position: sticky;
            top: 0;
            z-index: 5;
            white-space: nowrap;
        }
        .table td {
            padding: 14px 18px;
            font-size: 13.5px;
            color: var(--rm-text-primary);
            border-bottom: 1px solid var(--rm-border);
            vertical-align: middle;
        }
        .table tbody tr {
            transition: background 0.15s ease;
        }
        .table tbody tr:hover td {
            background: var(--rm-hover-bg);
        }
        .table tbody tr:last-child td {
            border-bottom: none;
        }

        /* Room Details Cell */
        .room-cell {
            display: flex;
            align-items: center;
            gap: 12px;
        }
        .room-thumb {
            width: 44px;
            height: 44px;
            border-radius: 9px;
            background: #0F172A;
            overflow: hidden;
            flex-shrink: 0;
            border: 1px solid var(--rm-border);
        }
        .room-thumb img {
            width: 100%;
            height: 100%;
            object-fit: cover;
        }
        .room-num-title {
            font-weight: 700;
            font-size: 14px;
            color: var(--rm-text-primary);
            line-height: 1.25;
        }
        .room-sub-info {
            font-size: 12px;
            color: var(--rm-text-secondary);
            margin-top: 2px;
        }

        .rate-main {
            font-weight: 700;
            font-size: 14.5px;
            color: var(--rm-text-primary);
            font-family: 'Outfit', sans-serif;
        }
        .rate-sub {
            font-size: 11px;
            color: var(--rm-text-secondary);
        }

        .capacity-badge {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            font-size: 12px;
            font-weight: 600;
            color: var(--rm-text-secondary);
            background: var(--rm-surface-subtle);
            padding: 4px 9px;
            border-radius: 7px;
            border: 1px solid var(--rm-border);
            white-space: nowrap;
        }

        /* Semantic Badges */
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

        /* Booking Status Badges */
        .badge-available {
            background: rgba(16, 185, 129, 0.1);
            color: var(--rm-green);
            border: 1px solid rgba(16, 185, 129, 0.25);
        }
        .badge-available .badge-dot { background: var(--rm-green); }

        .badge-reserved {
            background: rgba(245, 158, 11, 0.1);
            color: var(--rm-amber);
            border: 1px solid rgba(245, 158, 11, 0.25);
        }
        .badge-reserved .badge-dot { background: var(--rm-amber); }

        .badge-occupied {
            background: rgba(37, 99, 235, 0.1);
            color: var(--rm-blue);
            border: 1px solid rgba(37, 99, 235, 0.25);
        }
        .badge-occupied .badge-dot { background: var(--rm-blue); }

        .badge-maintenance {
            background: rgba(124, 58, 237, 0.1);
            color: var(--rm-purple);
            border: 1px solid rgba(124, 58, 237, 0.25);
        }
        .badge-maintenance .badge-dot { background: var(--rm-purple); }

        /* Housekeeping Status Badges */
        .badge-clean {
            background: rgba(16, 185, 129, 0.1);
            color: var(--rm-green);
            border: 1px solid rgba(16, 185, 129, 0.25);
        }
        .badge-used,
        .badge-dirty {
            background: rgba(239, 68, 68, 0.1);
            color: var(--rm-red);
            border: 1px solid rgba(239, 68, 68, 0.25);
        }
        .badge-cleaning {
            background: rgba(245, 158, 11, 0.1);
            color: var(--rm-amber);
            border: 1px solid rgba(245, 158, 11, 0.25);
        }

        /* Action Buttons & Overflow Dropdown */
        .actions-cell {
            display: flex;
            align-items: center;
            justify-content: flex-end;
            gap: 6px;
        }

        .btn-table-edit {
            height: 32px;
            padding: 0 12px;
            border-radius: 7px;
            background: var(--rm-surface);
            color: var(--rm-text-primary);
            border: 1px solid var(--rm-border);
            font-size: 12.5px;
            font-weight: 600;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            gap: 5px;
            transition: all 0.18s;
            white-space: nowrap;
        }
        .btn-table-edit:hover {
            border-color: var(--rm-purple);
            color: var(--rm-purple);
            background: rgba(124, 58, 237, 0.04);
        }

        .dropdown-wrapper {
            position: relative;
        }
        .btn-table-more {
            width: 32px;
            height: 32px;
            border-radius: 7px;
            background: var(--rm-surface);
            border: 1px solid var(--rm-border);
            color: var(--rm-text-secondary);
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            transition: all 0.18s;
        }
        .btn-table-more:hover {
            background: var(--rm-surface-subtle);
            color: var(--rm-text-primary);
        }

        .dropdown-menu {
            position: absolute;
            right: 0;
            top: 100%;
            margin-top: 4px;
            background: var(--rm-surface);
            border: 1px solid var(--rm-border);
            border-radius: 10px;
            box-shadow: 0 10px 25px rgba(0, 0, 0, 0.1);
            width: 200px;
            padding: 6px 0;
            z-index: 100;
            display: none;
            animation: menuPop 0.15s ease-out;
        }
        .dropdown-menu.show {
            display: block;
        }
        @keyframes menuPop {
            from { opacity: 0; transform: translateY(-6px); }
            to { opacity: 1; transform: translateY(0); }
        }
        .dropdown-item {
            display: flex;
            align-items: center;
            gap: 8px;
            padding: 8px 14px;
            font-size: 12.5px;
            font-weight: 500;
            color: var(--rm-text-primary);
            text-decoration: none;
            cursor: pointer;
            transition: background 0.15s;
        }
        .dropdown-item:hover {
            background: var(--rm-surface-subtle);
            color: var(--rm-purple);
        }
        .dropdown-item.danger {
            color: var(--rm-red);
        }
        .dropdown-item.danger:hover {
            background: rgba(239, 68, 68, 0.06);
            color: var(--rm-red);
        }
        .dropdown-divider {
            height: 1px;
            background: var(--rm-border);
            margin: 4px 0;
        }

        /* Empty State */
        .empty-state {
            text-align: center;
            padding: 48px 20px;
            color: var(--rm-text-secondary);
        }
        .empty-icon-wrap {
            width: 56px;
            height: 56px;
            border-radius: 50%;
            background: var(--rm-surface-subtle);
            border: 1px dashed var(--rm-border);
            color: var(--rm-text-muted);
            display: inline-flex;
            align-items: center;
            justify-content: center;
            margin-bottom: 12px;
        }
        .empty-title {
            font-size: 16px;
            font-weight: 700;
            color: var(--rm-text-primary);
            margin: 0 0 6px 0;
        }
        .empty-desc {
            font-size: 13px;
            color: var(--rm-text-secondary);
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
            border: 1px solid var(--rm-border);
            background: var(--rm-surface);
            color: var(--rm-text-primary);
            cursor: pointer;
            transition: all 0.18s;
        }
        .btn-clear-filters:hover {
            border-color: var(--rm-purple);
            color: var(--rm-purple);
            background: rgba(124, 58, 237, 0.04);
        }

        /* Unified Modal Styles */
        .modal-overlay {
            position: fixed;
            top: 0;
            left: 0;
            width: 100%;
            height: 100%;
            background: rgba(15, 23, 42, 0.5);
            backdrop-filter: blur(4px);
            z-index: 1000;
            display: none;
            align-items: center;
            justify-content: center;
            padding: 20px;
            box-sizing: border-box;
        }
        .modal-overlay.show {
            display: flex;
        }
        .modal-box-standard {
            background: var(--rm-surface);
            border-radius: 16px;
            border: 1px solid var(--rm-border);
            width: 100%;
            max-width: 680px;
            max-height: 90vh;
            display: flex;
            flex-direction: column;
            box-shadow: 0 20px 40px rgba(0, 0, 0, 0.15);
            overflow: hidden;
            animation: modalPop 0.22s cubic-bezier(0.16, 1, 0.3, 1);
        }

        .modal-header-standard {
            padding: 20px 28px;
            border-bottom: 1px solid var(--rm-border);
            display: flex;
            align-items: center;
            justify-content: space-between;
            background: var(--rm-surface);
        }
        .modal-title-standard {
            margin: 0;
            font-size: 18px;
            font-weight: 700;
            color: var(--rm-text-primary);
            letter-spacing: -0.2px;
        }
        .modal-sub-standard {
            margin: 2px 0 0;
            font-size: 12px;
            color: var(--rm-text-secondary);
        }
        .modal-close-standard {
            background: none;
            border: none;
            color: var(--rm-text-secondary);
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
        .modal-close-standard:hover {
            background: var(--rm-surface-subtle);
            color: var(--rm-text-primary);
        }

        .modal-body-scroll {
            padding: 24px 28px;
            overflow-y: auto;
            flex: 1;
            display: flex;
            flex-direction: column;
            gap: 20px;
        }

        .modal-footer-sticky {
            padding: 16px 28px;
            background: var(--rm-surface-subtle);
            border-top: 1px solid var(--rm-border);
            display: flex;
            align-items: center;
            justify-content: flex-end;
            gap: 12px;
        }

        /* Form Controls in Modal */
        .form-section-title {
            font-size: 11.5px;
            font-weight: 700;
            color: var(--rm-text-secondary);
            text-transform: uppercase;
            letter-spacing: 0.5px;
            margin-bottom: 12px;
            padding-bottom: 6px;
            border-bottom: 1px solid var(--rm-border-subtle);
        }
        .form-grid-2 {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 14px;
        }
        .form-group-std {
            display: flex;
            flex-direction: column;
            gap: 6px;
        }
        .form-label-std {
            font-size: 12px;
            font-weight: 600;
            color: var(--rm-text-primary);
        }
        .form-input-std {
            height: 40px;
            box-sizing: border-box;
            border-radius: 8px;
            border: 1px solid var(--rm-border);
            padding: 8px 12px;
            font-family: 'Inter', sans-serif;
            font-size: 13px;
            outline: none;
            background: var(--rm-surface);
            color: var(--rm-text-primary);
            transition: border 0.18s;
        }
        .form-input-std:focus {
            border-color: var(--rm-purple);
        }
        .form-textarea-std {
            border-radius: 8px;
            border: 1px solid var(--rm-border);
            padding: 10px 12px;
            font-family: 'Inter', sans-serif;
            font-size: 13px;
            outline: none;
            background: var(--rm-surface);
            color: var(--rm-text-primary);
            resize: none;
            height: 72px;
        }
        .form-textarea-std:focus {
            border-color: var(--rm-purple);
        }

        /* Dropzone Component */
        .dropzone-box {
            border: 2px dashed var(--rm-border);
            border-radius: 12px;
            padding: 20px 16px;
            text-align: center;
            cursor: pointer;
            position: relative;
            background: var(--rm-surface-subtle);
            transition: all 0.2s;
        }
        .dropzone-box:hover, .dropzone-box.dragover {
            border-color: var(--rm-purple);
            background: rgba(124, 58, 237, 0.04);
        }

        /* Multi-Photo Gallery & Front Photo Selector */
        .photo-gallery-grid {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(130px, 1fr));
            gap: 12px;
            margin-top: 8px;
        }
        .photo-gallery-card {
            position: relative;
            aspect-ratio: 4/3;
            border-radius: 10px;
            overflow: hidden;
            border: 2px solid var(--rm-border);
            background: #0F172A;
            box-sizing: border-box;
            transition: all 0.2s cubic-bezier(0.16, 1, 0.3, 1);
            box-shadow: 0 2px 6px rgba(0,0,0,0.06);
        }
        .photo-gallery-card:hover {
            border-color: var(--rm-purple);
            transform: translateY(-2px);
            box-shadow: 0 6px 14px rgba(0,0,0,0.14);
        }
        .photo-gallery-card.is-front {
            border-color: #F59E0B !important;
            box-shadow: 0 0 0 3px rgba(245, 158, 11, 0.28) !important;
        }
        .photo-gallery-card img {
            width: 100%;
            height: 100%;
            object-fit: cover;
            display: block;
        }
        .badge-front-photo {
            position: absolute;
            top: 6px;
            left: 6px;
            background: linear-gradient(135deg, #F59E0B, #D97706);
            color: #FFFFFF;
            font-size: 10px;
            font-weight: 700;
            padding: 3px 7px;
            border-radius: 5px;
            display: inline-flex;
            align-items: center;
            gap: 3px;
            box-shadow: 0 2px 6px rgba(0,0,0,0.35);
            z-index: 3;
            letter-spacing: 0.3px;
        }
        .photo-card-actions {
            position: absolute;
            bottom: 0;
            left: 0;
            right: 0;
            background: linear-gradient(to top, rgba(15, 23, 42, 0.95), rgba(15, 23, 42, 0.5) 75%, transparent);
            padding: 18px 6px 6px 6px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 4px;
            z-index: 2;
        }
        .btn-set-front {
            background: rgba(255, 255, 255, 0.95);
            color: #0F172A;
            border: none;
            border-radius: 5px;
            font-size: 10px;
            font-weight: 700;
            padding: 4px 7px;
            cursor: pointer;
            transition: all 0.15s;
            display: inline-flex;
            align-items: center;
            gap: 3px;
            white-space: nowrap;
        }
        .btn-set-front:hover {
            background: #F59E0B;
            color: #FFFFFF;
        }
        .btn-delete-card-photo {
            background: rgba(239, 68, 68, 0.88);
            color: #FFFFFF;
            border: none;
            border-radius: 5px;
            width: 24px;
            height: 24px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            cursor: pointer;
            transition: all 0.15s;
            flex-shrink: 0;
            font-size: 13px;
            line-height: 1;
        }
        .btn-delete-card-photo:hover {
            background: #DC2626;
            transform: scale(1.08);
        }
        .room-thumb-count {
            position: absolute;
            bottom: 2px;
            right: 2px;
            background: rgba(15, 23, 42, 0.85);
            color: #FFF;
            font-size: 9.5px;
            font-weight: 700;
            padding: 1px 4px;
            border-radius: 4px;
            line-height: 1.2;
            backdrop-filter: blur(2px);
            pointer-events: none;
        }

        /* Stepper */
        .stepper-wrap {
            display: flex;
            align-items: center;
            border: 1px solid var(--rm-border);
            border-radius: 8px;
            overflow: hidden;
            height: 40px;
            background: var(--rm-surface);
        }
        .stepper-btn {
            width: 38px;
            height: 100%;
            background: var(--rm-surface-subtle);
            border: none;
            font-size: 16px;
            font-weight: 600;
            color: var(--rm-text-primary);
            cursor: pointer;
            display: flex;
            align-items: center;
            justify-content: center;
            transition: background 0.15s;
        }
        .stepper-btn:hover { background: var(--rm-border); }
        .stepper-input {
            flex: 1;
            height: 100%;
            border: none;
            text-align: center;
            font-weight: 700;
            font-size: 14px;
            outline: none;
            background: transparent;
            color: var(--rm-text-primary);
        }

        /* Amenity Chips */
        .amenity-chips-group {
            display: flex;
            flex-wrap: wrap;
            gap: 8px;
        }
        .amenity-chip-label {
            cursor: pointer;
            display: inline-block;
        }
        .amenity-chip-label input {
            position: absolute;
            opacity: 0;
            width: 0;
            height: 0;
        }
        .amenity-chip-pill {
            display: inline-flex;
            align-items: center;
            gap: 5px;
            padding: 6px 12px;
            border: 1px solid var(--rm-border);
            border-radius: 20px;
            font-size: 12px;
            font-weight: 500;
            color: var(--rm-text-secondary);
            background: var(--rm-surface);
            cursor: pointer;
            transition: all 0.18s;
            user-select: none;
        }
        .amenity-chip-label input:checked + .amenity-chip-pill {
            background: rgba(124, 58, 237, 0.1);
            border-color: var(--rm-purple);
            color: var(--rm-purple);
            font-weight: 600;
        }

        /* Buttons */
        .btn-modal-cancel {
            height: 38px;
            padding: 0 16px;
            border-radius: 8px;
            background: transparent;
            color: var(--rm-text-secondary);
            border: 1px solid var(--rm-border);
            font-size: 13px;
            font-weight: 600;
            cursor: pointer;
            transition: all 0.18s;
        }
        .btn-modal-cancel:hover {
            background: var(--rm-surface);
            color: var(--rm-text-primary);
        }
        .btn-modal-submit {
            height: 38px;
            padding: 0 20px;
            border-radius: 8px;
            background: linear-gradient(135deg, #7C3AED 0%, #6D28D9 100%);
            color: #FFFFFF !important;
            border: none;
            font-size: 13px;
            font-weight: 600;
            cursor: pointer;
            box-shadow: 0 2px 6px rgba(124, 58, 237, 0.25);
            transition: all 0.18s;
        }
        .btn-modal-submit:hover:not(:disabled) {
            transform: translateY(-1px);
            box-shadow: 0 4px 10px rgba(124, 58, 237, 0.35);
        }
        .btn-modal-submit:disabled {
            opacity: 0.5;
            cursor: not-allowed;
        }

        /* Responsive Table to Cards on Mobile */
        @media (max-width: 768px) {
            .table-container { border: none; background: transparent; box-shadow: none; }
            .table thead { display: none; }
            .table, .table tbody, .table tr, .table td { display: block; width: 100%; box-sizing: border-box; }
            .table tbody tr {
                background: var(--rm-surface);
                border: 1px solid var(--rm-border);
                border-radius: 12px;
                padding: 16px;
                margin-bottom: 12px;
                box-shadow: var(--rm-card-shadow);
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
                color: var(--rm-text-secondary);
                text-transform: uppercase;
            }
            .table td:first-child {
                padding-bottom: 10px;
                border-bottom: 1px solid var(--rm-border);
                margin-bottom: 6px;
            }
            .table td:first-child::before { display: none; }
            .table td:last-child {
                padding-top: 10px;
                border-top: 1px solid var(--rm-border);
                margin-top: 6px;
            }
            .actions-cell { width: 100%; justify-content: flex-end; }
            .modal-box-standard { width: 95vw !important; max-width: 95vw !important; }
        }
    </style>
<link rel="stylesheet" href="../assets/css/admin-room-ui.css?v=1">
<script src="../assets/js/admin-room-ui.js?v=1" defer></script>
<link rel="stylesheet" href="../assets/css/room-amenities-admin.css?v=1">
<script src="../assets/js/room-amenities-admin.js?v=1" defer></script>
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
        
        <!-- Page Header -->
        <div class="rm-header-row">
            <div>
                <div class="admin-eyebrow" style="color: #C8A951 !important;">HOTEL OPERATIONS</div>
                <h1 class="rm-page-title">Room Management</h1>
                <p class="rm-page-subtitle">Monitor and manage your hotel's room inventory.</p>
            </div>
            <button type="button" class="btn-header-add" onclick="openAddModal()">
                <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
                <span>Add Room</span>
            </button>
        </div>



        <?php if (isset($_GET['error']) && $_GET['error'] === 'active_bookings'): ?>
            <div style="background: rgba(239, 68, 68, 0.1); color: var(--rm-red); border: 1px solid rgba(239, 68, 68, 0.25); padding: 12px 16px; border-radius: 10px; margin-bottom: 20px; font-weight: 600; font-size: 13.5px; display:flex; align-items:center; gap:8px;">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
                Cannot delete this room because it currently has active or confirmed reservations.
            </div>
        <?php endif; ?>

        <!-- Summary Cards (4 Interactive KPI Filter Cards) -->
        <div class="kpi-grid">
            <!-- Total Rooms -->
            <div data-admin-enter class="kpi-card" id="kpiCardTotal" onclick="filterByBookingStatus('all')" title="Click to show all rooms">
                <div class="kpi-card-top">
                    <span class="kpi-title">Total Rooms</span>
                    <div class="kpi-icon-pill kpi-icon-total">
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M2 4v16"/><path d="M2 8h18a2 2 0 0 1 2 2v10"/><path d="M2 17h20"/><path d="M6 8v9"/></svg>
                    </div>
                </div>
                <div>
                    <div class="kpi-value"><span data-admin-count="<?= (float) ($totalRooms) ?>" data-admin-format="number" data-admin-decimals="<?= strlen(explode('.', (string) ($totalRooms))[1] ?? '') ?>"><?= $totalRooms ?></span></div>
                    <div class="kpi-desc">Total configured inventory</div>
                </div>
            </div>

            <!-- Available -->
            <div data-admin-enter class="kpi-card" id="kpiCardAvailable" onclick="filterByBookingStatus('available')" title="Click to filter by Available rooms">
                <div class="kpi-card-top">
                    <span class="kpi-title">Available</span>
                    <div class="kpi-icon-pill kpi-icon-available">
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/></svg>
                    </div>
                </div>
                <div>
                    <div class="kpi-value"><span data-admin-count="<?= (float) ($availableCount) ?>" data-admin-format="number" data-admin-decimals="<?= strlen(explode('.', (string) ($availableCount))[1] ?? '') ?>"><?= $availableCount ?></span></div>
                    <div class="kpi-desc">Ready for booking</div>
                </div>
            </div>

            <!-- Occupied -->
            <div data-admin-enter class="kpi-card" id="kpiCardOccupied" onclick="filterByBookingStatus('occupied')" title="Click to filter by Occupied rooms">
                <div class="kpi-card-top">
                    <span class="kpi-title">Occupied</span>
                    <div class="kpi-icon-pill kpi-icon-occupied">
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>
                    </div>
                </div>
                <div>
                    <div class="kpi-value"><span data-admin-count="<?= (float) ($occupiedCount) ?>" data-admin-format="number" data-admin-decimals="<?= strlen(explode('.', (string) ($occupiedCount))[1] ?? '') ?>"><?= $occupiedCount ?></span></div>
                    <div class="kpi-desc">Currently checked-in</div>
                </div>
            </div>

            <!-- Maintenance -->
            <div data-admin-enter class="kpi-card" id="kpiCardMaintenance" onclick="filterByBookingStatus('maintenance')" title="Click to filter by Maintenance rooms">
                <div class="kpi-card-top">
                    <span class="kpi-title">Maintenance</span>
                    <div class="kpi-icon-pill kpi-icon-maintenance">
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M14.7 6.3a1 1 0 0 0 0 1.4l1.6 1.6a1 1 0 0 0 1.4 0l3.77-3.77a6 6 0 0 1-7.94 7.94l-6.91 6.91a2.12 2.12 0 0 1-3-3l6.91-6.91a6 6 0 0 1 7.94-7.94l-3.76 3.76z"/></svg>
                    </div>
                </div>
                <div>
                    <div class="kpi-value"><span data-admin-count="<?= (float) ($maintenanceCount) ?>" data-admin-format="number" data-admin-decimals="<?= strlen(explode('.', (string) ($maintenanceCount))[1] ?? '') ?>"><?= $maintenanceCount ?></span></div>
                    <div class="kpi-desc">Out of service / repairs</div>
                </div>
            </div>
        </div>

        <p class="admin-alert">Other room states: <strong><?= $adminRoomSnapshot['counts']['reserved'] ?></strong> reserved now · <strong><?= $adminRoomSnapshot['counts']['used'] ?></strong> need turnover · <strong><?= $adminRoomSnapshot['counts']['cleaning'] ?></strong> cleaning.</p>

        <!-- Search & Filter Bar -->
        <div class="toolbar">
            <div class="toolbar-left">
                <!-- Search -->
                <div class="search-box">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
                    <input type="text" id="roomSearch" class="search-input" placeholder="Search rooms...">
                    <button type="button" id="searchClearBtn" class="search-clear-btn" onclick="clearSearch()" style="display:none;" title="Clear search">×</button>
                </div>

                <!-- Room Type Filter -->
                <select id="typeFilter" class="filter-select">
                    <option value="all">All Types</option>
                    <option value="standard">Standard</option>
                    <option value="deluxe">Deluxe</option>
                    <option value="suite">Suite</option>
                    <option value="presidential">Presidential</option>
                </select>

                <!-- Housekeeping Filter -->
                <select id="hkFilter" class="filter-select">
                    <option value="all">All Housekeeping</option>
                    <option value="clean">Clean</option>
                    <option value="used">Used</option>
                    <option value="in_progress">Cleaning</option>
                </select>

                <!-- Booking Status Filter -->
                <select id="bookingStatusFilter" class="filter-select">
                    <option value="all">All Booking Statuses</option>
                    <option value="available">Available</option>
                    <option value="reserved">Reserved</option>
                    <option value="occupied">Occupied</option>
                    <option value="used">Turnover needed</option>
                                <option value="cleaning">Cleaning</option>
                                <option value="maintenance">Maintenance</option>
                </select>
            </div>
            
            <div class="toolbar-right">
                <!-- Sort -->
                <select id="sortFilter" class="filter-select">
                    <option value="num_asc">Sort: Room No. (A-Z)</option>
                    <option value="num_desc">Sort: Room No. (Z-A)</option>
                    <option value="price_asc">Sort: Price (Low to High)</option>
                    <option value="price_desc">Sort: Price (High to Low)</option>
                    <option value="cap_desc">Sort: Capacity (High to Low)</option>
                </select>
            </div>
        </div>

        <!-- Room Data Table -->
        <div class="table-container">
            <div style="overflow-x:auto;">
                <table class="table" id="roomTable">
                    <thead>
                        <tr>
                            <th>Room</th>
                            <th>Rate</th>
                            <th>Capacity</th>
                            <th>Booking Status</th>
                            <th>Housekeeping</th>
                            <th style="text-align:right; width:120px;">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($rooms as $r): ?>
                        <?php 
                            $bStatus=$r['operational_state']==='vacant'?'available':$r['operational_state'];
                            $bStatusLabel=['available'=>'Available now','occupied'=>'Occupied','reserved'=>'Reserved now','used'=>'Turnover needed','cleaning'=>'Cleaning','maintenance'=>'Maintenance'][$bStatus];
                            $bBadgeClass='badge-'.($bStatus==='cleaning'?'used':$bStatus);
                            // Housekeeping Lifecycle: clean -> Clean, used -> Used, in_progress -> Cleaning
                            $hkStatus = $r['housekeeping_status'] ?? 'clean';
                            if ($hkStatus === 'used' || $hkStatus === 'dirty') {
                                $hkLabel = 'Used';
                                $hkBadgeClass = 'badge-used';
                            } elseif ($hkStatus === 'in_progress') {
                                $hkLabel = 'Cleaning';
                                $hkBadgeClass = 'badge-cleaning';
                            } else {
                                $hkLabel = 'Clean';
                                $hkBadgeClass = 'badge-clean';
                            }

                            $roomImgSrc = !empty($r['image']) ? '../' . $r['image'] : '../assets/img/hero_bg.png';
                            $floorDisp = !empty($r['floor']) ? $r['floor'] : '1st Floor';
                        ?>
                        <tr class="room-row" 
                            data-num="<?= htmlspecialchars(strtolower($r['room_number'])) ?>" 
                            data-type="<?= htmlspecialchars(strtolower($r['room_type'])) ?>" 
                            data-floor="<?= htmlspecialchars(strtolower($floorDisp)) ?>"
                            data-hk="<?= htmlspecialchars($hkStatus) ?>"
                            data-booking-status="<?= htmlspecialchars($bStatus) ?>"
                            data-price="<?= $r['price_per_night'] ?>"
                            data-cap="<?= $r['capacity'] ?>">
                            
                            <!-- 1. Room Details -->
                            <td data-label="Room">
                                <div class="room-cell">
                                    <div class="room-thumb" style="position:relative;">
                                        <img src="<?= htmlspecialchars($roomImgSrc) ?>" alt="Room <?= htmlspecialchars($r['room_number']) ?>" onerror="this.src='../assets/img/hero_bg.png'">
                                        <?php $photoCount = count($r['gallery'] ?? []); if ($photoCount > 1): ?>
                                            <span class="room-thumb-count" title="<?= $photoCount ?> photos">📷 <?= $photoCount ?></span>
                                        <?php endif; ?>
                                    </div>
                                    <div>
                                        <div class="room-num-title">Room <?= htmlspecialchars($r['room_number']) ?></div>
                                        <div class="room-sub-info"><?= htmlspecialchars($r['room_type']) ?> · <?= htmlspecialchars($floorDisp) ?></div>
                                    </div>
                                </div>
                            </td>

                            <!-- 2. Rate -->
                            <td data-label="Rate">
                                <div class="rate-main">₱<?= number_format($r['price_per_night'], 2) ?></div>
                                <div class="rate-sub">/ night</div>
                            </td>

                            <!-- 3. Capacity -->
                            <td data-label="Capacity">
                                <div class="capacity-badge">
                                    <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>
                                    <span><?= $r['capacity'] ?> <?= $r['capacity'] == 1 ? 'Guest' : 'Guests' ?></span>
                                </div>
                            </td>

                            <!-- 4. Booking Status -->
                            <td data-label="Booking Status">
                                <span class="badge <?= $bBadgeClass ?>">
                                    <span class="badge-dot"></span>
                                    <?= $bStatusLabel ?>
                                </span>
                            </td>

                            <!-- 5. Housekeeping -->
                            <td data-label="Housekeeping">
                                <span class="badge <?= $hkBadgeClass ?>">
                                    <?php if ($hkStatus === 'clean'): ?>
                                        <svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3"><polyline points="20 6 9 17 4 12"/></svg>
                                    <?php elseif ($hkStatus === 'used' || $hkStatus === 'dirty'): ?>
                                        <svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
                                    <?php else: ?>
                                        <svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>
                                    <?php endif; ?>
                                    <?= $hkLabel ?>
                                </span>
                            </td>

                            <!-- 6. Actions (Edit button + Overflow menu) -->
                            <td data-label="Actions">
                                <div class="actions-cell">
                                    <button type="button" class="btn-table-edit" onclick='openEditModal(<?= json_encode($r, JSON_HEX_APOS | JSON_HEX_QUOT) ?>)'>
                                        <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"/><path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"/></svg>
                                        <span>Edit</span>
                                    </button>
                                    
                                    <div class="dropdown-wrapper">
                                        <button type="button" class="btn-table-more" onclick="toggleDropdown(event, 'menu_<?= $r['id'] ?>')" title="More options">
                                            <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><circle cx="12" cy="12" r="1"/><circle cx="19" cy="12" r="1"/><circle cx="5" cy="12" r="1"/></svg>
                                        </button>
                                        
                                        <div class="dropdown-menu" id="menu_<?= $r['id'] ?>">
                                            <a href="javascript:void(0)" class="dropdown-item" onclick='viewRoomDetails(<?= json_encode($r, JSON_HEX_APOS | JSON_HEX_QUOT) ?>)'>
                                                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><line x1="12" y1="16" x2="12" y2="12"/><line x1="12" y1="8" x2="12.01" y2="8"/></svg>
                                                <span>View Room Details</span>
                                            </a>
                                            <a href="javascript:void(0)" class="dropdown-item" onclick='openEditModal(<?= json_encode($r, JSON_HEX_APOS | JSON_HEX_QUOT) ?>)'>
                                                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"/><path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"/></svg>
                                                <span>Edit Room</span>
                                            </a>
                                            
                                            <div class="dropdown-divider"></div>
                                            
                                            <?php if ($r['status'] === 'maintenance'): ?>
                                                <a href="javascript:void(0)" class="dropdown-item" onclick="quickSetStatus(<?= $r['id'] ?>, 'available')">
                                                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="20 6 9 17 4 12"/></svg>
                                                    <span>Set as Available</span>
                                                </a>
                                            <?php else: ?>
                                                <a href="javascript:void(0)" class="dropdown-item" onclick="quickSetStatus(<?= $r['id'] ?>, 'maintenance')">
                                                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M14.7 6.3a1 1 0 0 0 0 1.4l1.6 1.6a1 1 0 0 0 1.4 0l3.77-3.77a6 6 0 0 1-7.94 7.94l-6.91 6.91a2.12 2.12 0 0 1-3-3l6.91-6.91a6 6 0 0 1 7.94-7.94l-3.76 3.76z"/></svg>
                                                    <span>Set to Maintenance</span>
                                                </a>
                                            <?php endif; ?>

                                            <div class="dropdown-divider"></div>

                                            <a href="javascript:void(0)" class="dropdown-item" onclick="quickSetHk(<?= $r['id'] ?>, 'clean')">
                                                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="20 6 9 17 4 12"/></svg>
                                                <span>Mark as Clean</span>
                                            </a>
                                            <a href="javascript:void(0)" class="dropdown-item" onclick="quickSetHk(<?= $r['id'] ?>, 'used')">
                                                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
                                                <span>Mark as Used</span>
                                            </a>
                                            <a href="javascript:void(0)" class="dropdown-item" onclick="quickSetHk(<?= $r['id'] ?>, 'in_progress')">
                                                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>
                                                <span>Mark as Cleaning</span>
                                            </a>

                                            <div class="dropdown-divider"></div>

                                            <a href="javascript:void(0)" class="dropdown-item danger" onclick='confirmDelete(<?= json_encode($r, JSON_HEX_APOS | JSON_HEX_QUOT) ?>)'>
                                                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="3 6 5 6 21 6"/><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/></svg>
                                                <span>Delete Room</span>
                                            </a>
                                        </div>
                                    </div>
                                </div>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <!-- Compact Empty State -->
            <div id="emptyState" class="empty-state" style="display: <?= empty($rooms) ? 'block' : 'none' ?>;">
                <div class="empty-icon-wrap">
                    <svg width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><circle cx="12" cy="12" r="10"/><path d="M8 12h8"/><path d="M12 8v8"/></svg>
                </div>
                <h4 class="empty-title">No rooms found</h4>
                <p class="empty-desc" id="emptyDesc">There are no rooms matching your current filters.</p>
                <button type="button" class="btn-clear-filters" id="emptyClearBtn" onclick="resetAllFilters()">
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M18 6L6 18M6 6l12 12"/></svg>
                    <span>Clear Filters</span>
                </button>
            </div>
        </div>
    </div>
</div>

<!-- ========================================================================= -->
<!-- 1. ADD ROOM MODAL (Clean, Structured, Consistent)                        -->
<!-- ========================================================================= -->
<div class="modal-overlay" id="addRoomModal" role="dialog" aria-modal="true" aria-label="Add new room">
    <div class="modal-box-standard">
        <div class="modal-header-standard">
            <div>
                <h3 class="modal-title-standard">Add New Room</h3>
                <p class="modal-sub-standard">Configure a new room and add it to hotel inventory</p>
            </div>
            <button type="button" class="modal-close-standard" onclick="closeAddModal()" title="Close">&times;</button>
        </div>
        
        <form id="addRoomForm" method="POST" action="rooms.php" enctype="multipart/form-data" style="display:contents;">
            <input type="hidden" name="action" value="add">
            
            <div class="modal-body-scroll">
                <!-- 1. Room Photos & Front Photo -->
                <div>
                    <div style="display:flex; justify-content:space-between; align-items:baseline; margin-bottom:4px;">
                        <div class="form-section-title" style="margin-bottom:0; border-bottom:none; padding-bottom:0;">1. Room Photos (Multi-Select)</div>
                        <span style="font-size:11.5px; color:var(--rm-text-secondary);">Select multiple photos · Click any photo to set as Front</span>
                    </div>
                    <div style="border-bottom:1px solid var(--rm-border-subtle); margin-bottom:12px;"></div>

                    <input type="hidden" name="front_photo_index" id="add_front_photo_index" value="0">
                    <input type="file" name="room_photos[]" id="add_room_photos" multiple accept=".jpg,.jpeg,.png,.webp" style="display:none;" onchange="handleMultiPhotoSelect(this, 'add')">
                    
                    <div id="addDropzone" class="dropzone-box" onclick="document.getElementById('add_room_photos').click()">
                        <div style="width: 44px; height: 44px; background: rgba(124, 58, 237, 0.1); color: var(--rm-purple); border-radius: 50%; display: flex; align-items: center; justify-content: center; margin: 0 auto 10px auto;">
                            <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="17 8 12 3 7 8"/><line x1="12" y1="3" x2="12" y2="15"/></svg>
                        </div>
                        <div style="font-weight: 600; font-size: 13.5px; color: var(--rm-text-primary); margin-bottom: 2px;">
                            Click to browse or drag & drop multiple photos
                        </div>
                        <div style="font-size: 12px; color: var(--rm-text-secondary);">
                            JPG, PNG, WEBP (Max 8MB each) · Multi-select enabled
                        </div>
                    </div>

                    <!-- Selected Photos Preview Grid -->
                    <div id="addPreviewWrapper" style="display:none; margin-top:14px;">
                        <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:8px;">
                            <span style="font-size:12px; font-weight:700; color:var(--rm-text-primary);" id="addPhotoCountBadge">Selected Photos</span>
                            <button type="button" class="btn-table-edit" style="font-size:11.5px; padding:3px 10px;" onclick="document.getElementById('add_room_photos').click()">+ Add More Photos</button>
                        </div>
                        <div id="addPhotosGrid" class="photo-gallery-grid"></div>
                    </div>
                </div>

                <!-- 2. Basic Information -->
                <div>
                    <div class="form-section-title">2. Basic Information</div>
                    <div class="form-grid-2">
                        <div class="form-group-std">
                            <label class="form-label-std" for="add_room_number">Room Number <span style="color:var(--rm-red);">*</span></label>
                            <input type="text" id="add_room_number" name="room_number" class="form-input-std" placeholder="e.g. 101" required oninput="validateAddForm()">
                            <div id="addRoomNumError" style="color: var(--rm-red); font-size: 11.5px; display: none;">Room number already exists in inventory.</div>
                        </div>

                        <div class="form-group-std">
                            <label class="form-label-std" for="add_room_type">Room Type <span style="color:var(--rm-red);">*</span></label>
                            <select id="add_room_type" name="room_type" class="form-input-std" required onchange="onRoomTypePreset(this.value, 'add')">
                                <option value="">Select Type...</option>
                                <option value="Standard">Standard (₱1,500.00)</option>
                                <option value="Deluxe">Deluxe (₱2,500.00)</option>
                                <option value="Suite">Suite (₱4,500.00)</option>
                                <option value="Presidential">Presidential (₱6,000.00)</option>
                            </select>
                        </div>

                        <div class="form-group-std">
                            <label class="form-label-std" for="add_floor">Floor</label>
                            <select id="add_floor" name="floor" class="form-input-std">
                                <option value="1st Floor">1st Floor</option>
                                <option value="2nd Floor">2nd Floor</option>
                                <option value="3rd Floor">3rd Floor</option>
                                <option value="4th Floor">4th Floor</option>
                                <option value="Penthouse">Penthouse</option>
                            </select>
                        </div>

                        <div class="form-group-std">
                            <label class="form-label-std" for="add_price">Price Per Night (₱) <span style="color:var(--rm-red);">*</span></label>
                            <input type="number" id="add_price" name="price" step="0.01" min="1" class="form-input-std" placeholder="0.00" required oninput="validateAddForm()">
                        </div>

                        <div class="form-group-std" style="grid-column: span 2;">
                            <label class="form-label-std">Capacity (Guests) <span style="color:var(--rm-red);">*</span></label>
                            <div class="stepper-wrap" style="max-width: 220px;">
                                <button type="button" class="stepper-btn" onclick="stepCapacity('add', -1)">-</button>
                                <input type="number" id="add_capacity" name="capacity" value="2" min="1" max="10" class="stepper-input" readonly>
                                <button type="button" class="stepper-btn" onclick="stepCapacity('add', 1)">+</button>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- 3. Room Configuration -->
                <div>
                    <div class="form-section-title">3. Room Configuration</div>
                    <div class="form-grid-2">
                        <div class="form-group-std">
                            <label class="form-label-std" for="add_status">Service status</label>
                            <select id="add_status" name="status" class="form-input-std">
                                <option value="available">Available</option>
                                <option value="maintenance">Maintenance</option>
                            </select>
                        </div>

                        <div class="form-group-std">
                            <label class="form-label-std" for="add_housekeeping">Housekeeping State</label>
                            <select id="add_housekeeping" name="housekeeping_status" class="form-input-std">
                                <option value="clean">Clean</option>
                                <option value="used">Used</option>
                                <option value="in_progress">Cleaning</option>
                            </select>
                        </div>
                    </div>
                </div>

                <!-- 4. Description -->
                <div>
                    <div class="form-section-title">4. Description</div>
                    <div class="form-group-std">
                        <textarea id="add_description" name="description" class="form-textarea-std" placeholder="A brief description of this room's features and views..."></textarea>
                    </div>
                </div>

                <!-- 5. Amenities -->
                <div>
                    <div class="form-section-title">5. Amenities</div>
                    <?php reservaRoomAmenityEditor('add'); ?>
                </div>
            </div>

            <!-- Sticky Footer -->
            <div class="modal-footer-sticky">
                <button type="button" class="btn-modal-cancel" onclick="closeAddModal()">Cancel</button>
                <button type="submit" id="addSubmitBtn" class="btn-modal-submit" disabled>Create Room</button>
            </div>
        </form>
    </div>
</div>

<!-- ========================================================================= -->
<!-- 2. EDIT ROOM MODAL (Same Structure & Fields as Add Modal)                 -->
<!-- ========================================================================= -->
<div class="modal-overlay" id="editRoomModal" role="dialog" aria-modal="true" aria-label="Edit room">
    <div class="modal-box-standard">
        <div class="modal-header-standard">
            <div>
                <h3 class="modal-title-standard">Edit Room <span id="editRoomHeaderNum" style="color:var(--rm-purple);"></span></h3>
                <p class="modal-sub-standard">Manage room details, photos, and included amenities.</p>
            </div>
            <button type="button" class="modal-close-standard" onclick="closeEditModal()" title="Close">&times;</button>
        </div>
        
        <div class="room-editor-tabs" role="tablist" aria-label="Room settings">
            <button type="button" class="room-editor-tab" id="room-tab-details" role="tab" aria-controls="room-panel-details" aria-selected="true" tabindex="0">Room details</button>
            <button type="button" class="room-editor-tab" id="room-tab-photos" role="tab" aria-controls="room-panel-photos" aria-selected="false" tabindex="-1">Photos</button>
            <button type="button" class="room-editor-tab" id="room-tab-amenities" role="tab" aria-controls="room-panel-amenities" aria-selected="false" tabindex="-1">Amenities</button>
        </div>
        <form id="editRoomForm" method="POST" action="rooms.php" enctype="multipart/form-data" style="display:contents;">
            <input type="hidden" name="action" value="update">
            <input type="hidden" name="id" id="edit_room_id">
            
            <div class="modal-body-scroll">
                <div id="room-panel-details" role="tabpanel" aria-labelledby="room-tab-details">
                <!-- Room details -->
                <div class="room-detail-section">
                    <div class="form-section-title">Room details</div>
                    <div class="form-grid-2">
                        <div class="form-group-std">
                            <label class="form-label-std" for="edit_room_number">Room Number <span style="color:var(--rm-red);">*</span></label>
                            <input type="text" id="edit_room_number" name="room_number" class="form-input-std" required>
                        </div>

                        <div class="form-group-std">
                            <label class="form-label-std" for="edit_room_type">Room Type <span style="color:var(--rm-red);">*</span></label>
                            <select id="edit_room_type" name="room_type" class="form-input-std" required onchange="onRoomTypePreset(this.value, 'edit')">
                                <option value="Standard">Standard (₱1,500.00)</option>
                                <option value="Deluxe">Deluxe (₱2,500.00)</option>
                                <option value="Suite">Suite (₱4,500.00)</option>
                                <option value="Presidential">Presidential (₱6,000.00)</option>
                            </select>
                        </div>

                        <div class="form-group-std">
                            <label class="form-label-std" for="edit_floor">Floor</label>
                            <select id="edit_floor" name="floor" class="form-input-std">
                                <option value="1st Floor">1st Floor</option>
                                <option value="2nd Floor">2nd Floor</option>
                                <option value="3rd Floor">3rd Floor</option>
                                <option value="4th Floor">4th Floor</option>
                                <option value="Penthouse">Penthouse</option>
                            </select>
                        </div>

                        <div class="form-group-std">
                            <label class="form-label-std" for="edit_price">Price Per Night (₱) <span style="color:var(--rm-red);">*</span></label>
                            <input type="number" id="edit_price" name="price" step="0.01" min="1" class="form-input-std" required>
                        </div>

                        <div class="form-group-std" style="grid-column: span 2;">
                            <label class="form-label-std">Capacity (Guests) <span style="color:var(--rm-red);">*</span></label>
                            <div class="stepper-wrap" style="max-width: 220px;">
                                <button type="button" class="stepper-btn" onclick="stepCapacity('edit', -1)">-</button>
                                <input type="number" id="edit_capacity" name="capacity" min="1" max="10" class="stepper-input" readonly>
                                <button type="button" class="stepper-btn" onclick="stepCapacity('edit', 1)">+</button>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Availability & housekeeping -->
                <div class="room-detail-section">
                    <div class="form-section-title">Availability & housekeeping</div>
                    <div class="form-grid-2">
                        <div class="form-group-std">
                            <label class="form-label-std" for="edit_status">Service status</label>
                            <select id="edit_status" name="status" class="form-input-std">
                                <option value="available">Available</option>
                                
                                <option value="maintenance">Maintenance</option>
                            </select>
                            <div id="editOccupiedWarning" style="color: var(--rm-blue); font-size: 11.5px; display:none; margin-top:3px;">
                                Note: This room currently has a checked-in guest.
                            </div>
                        </div>

                        <div class="form-group-std">
                            <label class="form-label-std" for="edit_housekeeping">Housekeeping State</label>
                            <select id="edit_housekeeping" name="housekeeping_status" class="form-input-std">
                                <option value="clean">Clean</option>
                                <option value="used">Used</option>
                                <option value="in_progress">Cleaning</option>
                            </select>
                        </div>
                    </div>
                </div>

                <!-- Description -->
                <div class="room-detail-section">
                    <div class="form-section-title">Description</div>
                    <div class="form-group-std">
                        <textarea id="edit_description" name="description" class="form-textarea-std" placeholder="Room description..."></textarea>
                    </div>
                </div>

                </div>
                <div id="room-panel-photos" role="tabpanel" aria-labelledby="room-tab-photos" hidden>
                <!-- 1. Room Photo -->
                <!-- Room photos -->
                <div>
                    <div class="room-photo-heading">
                        <div class="form-section-title" style="margin-bottom:0; border-bottom:none; padding-bottom:0;">Room photos</div>
                        <span style="font-size:11.5px; color:var(--rm-text-secondary);">Choose a cover photo for guest room cards.</span>
                    </div>
                    <div style="border-bottom:1px solid var(--rm-border-subtle); margin-bottom:12px;"></div>

                    <input type="hidden" name="chosen_front_image" id="edit_chosen_front_image" value="">
                    <input type="hidden" name="chosen_new_front_index" id="edit_chosen_new_front_index" value="-1">
                    <input type="file" name="room_photos[]" id="edit_room_photos" multiple accept=".jpg,.jpeg,.png,.webp" style="display:none;" onchange="handleMultiPhotoSelect(this, 'edit')">

                    <p class="room-editor-help">Cover photo changes and photo deletions apply immediately. New uploads are added when you select Save changes.</p>
                    <!-- Current Room Photos -->
                    <div style="margin-bottom:16px;">
                        <div class="room-photo-heading">
                            <span style="font-size:12px; font-weight:700; color:var(--rm-text-primary);" id="editCurrentPhotoCount">Current Photos</span>
                            <span style="font-size:11px; color:#F59E0B; font-weight:600;">Cover photo appears on room cards</span>
                        </div>
                        <div id="editCurrentGalleryGrid" class="photo-gallery-grid"></div>
                        <div id="editNoPhotosMsg" style="display:none; text-align:center; padding:16px; background:var(--rm-surface-subtle); border-radius:10px; font-size:12px; color:var(--rm-text-secondary); border:1px dashed var(--rm-border);">
                            No photos uploaded yet for this room. Upload some below!
                        </div>
                    </div>

                    <!-- Upload More Photos Dropzone -->
                    <div>
                        <div id="editDropzone" class="dropzone-box" onclick="document.getElementById('edit_room_photos').click()">
                            <div style="width: 38px; height: 38px; background: rgba(124, 58, 237, 0.1); color: var(--rm-purple); border-radius: 50%; display: flex; align-items: center; justify-content: center; margin: 0 auto 8px auto;">
                                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="17 8 12 3 7 8"/><line x1="12" y1="3" x2="12" y2="15"/></svg>
                            </div>
                            <div style="font-weight: 600; font-size: 13px; color: var(--rm-text-primary); margin-bottom: 2px;">
                                Upload More Photos (Multi-Select)
                            </div>
                            <div style="font-size: 11.5px; color: var(--rm-text-secondary);">
                                Click to browse or drag & drop multiple files (JPG, PNG, WEBP)
                            </div>
                        </div>

                        <!-- Newly selected files preview -->
                        <div id="editNewPreviewsWrapper" style="display:none; margin-top:12px;">
                            <div class="room-photo-heading">
                                <span style="font-size:12px; font-weight:700; color:var(--rm-text-primary);" id="editNewPhotosCount">Newly Selected Photos (Pending Save)</span>
                                <button type="button" class="btn-table-edit" style="font-size:11px; padding:2px 8px; color:var(--rm-red); border-color:var(--rm-red);" onclick="clearNewSelectedPhotos('edit')">Cancel New</button>
                            </div>
                            <div id="editNewPhotosGrid" class="photo-gallery-grid"></div>
                        </div>
                    </div>
                </div>

                </div>
                <div id="room-panel-amenities" role="tabpanel" aria-labelledby="room-tab-amenities" hidden>
                <!-- Included amenities -->
                <div>
                    <div class="form-section-title">Included amenities</div>
                    <p class="room-editor-help">Select amenities already included in this room. Paid extras are managed in Add-on Amenities.</p>
                    <?php reservaRoomAmenityEditor('edit'); ?>
                </div>
                </div>
            </div>

            <!-- Sticky Footer -->
            <div class="modal-footer-sticky">
                <button type="button" class="btn-modal-cancel" onclick="closeEditModal()">Cancel</button>
                <button type="submit" class="btn-modal-submit">Save changes</button>
            </div>
        </form>
    </div>
</div>

<!-- ========================================================================= -->
<!-- 3. VIEW ROOM DETAILS MODAL                                                -->
<!-- ========================================================================= -->
<div class="modal-overlay" id="roomDetailsModal">
    <div class="modal-box-standard" style="max-width: 580px;">
        <div class="modal-header-standard">
            <div>
                <h3 class="modal-title-standard" id="detModalTitle">Room 101 Details</h3>
                <p class="modal-sub-standard" id="detModalSub">Standard · 1st Floor</p>
            </div>
            <button type="button" class="modal-close-standard" onclick="closeDetailsModal()" title="Close">&times;</button>
        </div>

        <div class="modal-body-scroll" id="detModalBody">
            <!-- Loaded dynamically via JavaScript -->
        </div>

        <div class="modal-footer-sticky">
            <button type="button" class="btn-modal-cancel" onclick="closeDetailsModal()">Close</button>
            <button type="button" class="btn-modal-submit" id="detEditBtn" onclick="switchToEditFromDetails()">Edit Room</button>
        </div>
    </div>
</div>

<!-- ========================================================================= -->
<!-- 4. DELETE CONFIRMATION MODAL                                              -->
<!-- ========================================================================= -->
<div class="modal-overlay" id="deleteModal">
    <div class="modal-box-standard" style="max-width: 460px;">
        <div class="modal-header-standard" style="border-bottom:none; padding-bottom: 0;">
            <div>
                <h3 class="modal-title-standard">Delete Room <span id="delRoomTitleNum"></span>?</h3>
            </div>
            <button type="button" class="modal-close-standard" onclick="closeDeleteModal()">&times;</button>
        </div>

        <div class="modal-body-scroll" style="padding-top: 14px;">
            <p style="color: var(--rm-text-secondary); font-size: 13.5px; margin: 0 0 16px; line-height: 1.5;">
                This action will remove the room from hotel inventory and availability searches.
            </p>

            <div style="background: var(--rm-surface-subtle); border: 1px solid var(--rm-border); border-radius: 10px; padding: 14px 16px; margin-bottom: 16px;">
                <div style="display: flex; justify-content: space-between; font-size: 13px; margin-bottom: 6px;">
                    <span style="color:var(--rm-text-secondary);">Room Type:</span>
                    <span style="font-weight:600; color:var(--rm-text-primary);" id="delRoomType">-</span>
                </div>
                <div style="display: flex; justify-content: space-between; font-size: 13px; margin-bottom: 6px;">
                    <span style="color:var(--rm-text-secondary);">Nightly Rate:</span>
                    <span style="font-weight:600; color:var(--rm-text-primary);" id="delRoomRate">-</span>
                </div>
                <div style="display: flex; justify-content: space-between; font-size: 13px;">
                    <span style="color:var(--rm-text-secondary);">Active Bookings:</span>
                    <span style="font-weight:700;" id="delRoomBookings">-</span>
                </div>
            </div>

            <div id="delWarningContainer"></div>
        </div>

        <div class="modal-footer-sticky" id="delFooterContainer">
            <!-- Dynamically populated buttons -->
        </div>
    </div>
</div>

<!-- ========================================================================= -->
<!-- 5. DELETE PHOTO CONFIRMATION MODAL (Custom Luxury Modal)                  -->
<!-- ========================================================================= -->
<div class="modal-overlay" id="confirmDeletePhotoModal" style="z-index: 10005;">
    <div class="modal-box-standard" style="max-width: 420px; text-align: center; overflow: visible;">
        <div style="padding: 28px 24px 24px 24px;">
            <!-- Danger Trash Icon -->
            <div style="width: 54px; height: 54px; border-radius: 50%; background: rgba(239, 68, 68, 0.12); color: var(--rm-red); display: flex; align-items: center; justify-content: center; margin: 0 auto 16px auto;">
                <svg width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
                    <polyline points="3 6 5 6 21 6"/>
                    <path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/>
                    <line x1="10" y1="11" x2="10" y2="17"/>
                    <line x1="14" y1="11" x2="14" y2="17"/>
                </svg>
            </div>

            <h3 style="margin: 0 0 6px 0; font-size: 18px; font-weight: 700; color: var(--rm-text-primary);">Delete Photo</h3>
            <p style="margin: 0 0 18px 0; font-size: 13px; color: var(--rm-text-secondary); line-height: 1.45;">
                Are you sure you want to delete this photo from this room? This action cannot be undone.
            </p>

            <!-- Preview Card of Photo to delete -->
            <div style="width: 140px; height: 100px; border-radius: 10px; overflow: hidden; margin: 0 auto 16px auto; border: 2px solid var(--rm-border); background: #0F172A; box-shadow: 0 4px 14px rgba(0,0,0,0.15); position: relative;">
                <img id="delPhotoThumb" src="" alt="Photo preview" style="width: 100%; height: 100%; object-fit: cover;">
                <span id="delPhotoFrontBadge" style="display:none; position: absolute; top: 5px; left: 5px; background: #F59E0B; color: #fff; font-size: 9px; font-weight: 700; padding: 2px 6px; border-radius: 4px;">FRONT</span>
            </div>

            <div id="delPhotoFrontNote" style="display:none; font-size: 12px; color: #D97706; background: rgba(245, 158, 11, 0.1); border: 1px solid rgba(245, 158, 11, 0.25); border-radius: 8px; padding: 8px 12px; margin-bottom: 18px; text-align: left; line-height: 1.4;">
                ★ <strong>Note:</strong> This is currently the Front Photo. If deleted, the next available photo in the gallery will automatically become the new Front Photo.
            </div>

            <!-- Action Buttons -->
            <div style="display: flex; gap: 10px; justify-content: center;">
                <button type="button" class="btn-modal-cancel" style="flex: 1; height: 42px; font-weight: 600;" onclick="closeConfirmDeletePhotoModal()">Cancel</button>
                <button type="button" id="btnConfirmDeletePhotoAction" class="btn-modal-submit" style="flex: 1; height: 42px; background: var(--rm-red); border: none; font-weight: 600; box-shadow: 0 4px 12px rgba(220, 38, 38, 0.35); display: flex; align-items: center; justify-content: center; gap: 6px;" onclick="executeConfirmedPhotoDelete()">
                    <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="3 6 5 6 21 6"/><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/></svg>
                    <span>Delete Photo</span>
                </button>
            </div>
        </div>
    </div>
</div>

<!-- API-driven controls removed from this copy. -->
</body>
</html>
