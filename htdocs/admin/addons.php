<?php
require_once '../config/db.php';
require_once '../includes/auth.php';
requireLogin(); requireAdmin();
require_once '../includes/amenities.php';

// Ensure category, stock_quantity, and price_unit columns exist in reserva_addons
$addonCols = $pdo->query("SHOW COLUMNS FROM reserva_addons")->fetchAll(PDO::FETCH_COLUMN);
if (!in_array('category', $addonCols)) {
    $pdo->exec("ALTER TABLE reserva_addons ADD COLUMN category VARCHAR(50) DEFAULT 'General'");
}
if (!in_array('stock_quantity', $addonCols)) {
    $pdo->exec("ALTER TABLE reserva_addons ADD COLUMN stock_quantity INT DEFAULT -1");
}
if (!in_array('price_unit', $addonCols)) {
    $pdo->exec("ALTER TABLE reserva_addons ADD COLUMN price_unit VARCHAR(30) DEFAULT 'per item'");
}

// Handle Form Submissions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    $id = intval($_POST['id'] ?? 0);
    
    $isUnlimited = isset($_POST['is_unlimited']) && $_POST['is_unlimited'] == '1';
    $stockQty = $isUnlimited ? -1 : (isset($_POST['stock_quantity']) && $_POST['stock_quantity'] !== '' ? max(0, intval($_POST['stock_quantity'])) : -1);
    $priceUnit = trim($_POST['price_unit'] ?? 'per item');
    if ($priceUnit === '') $priceUnit = 'per item';

    if ($action === 'add') {
        $pdo->prepare("INSERT INTO reserva_addons (name, category, price, price_unit, description, stock_quantity) VALUES (?, ?, ?, ?, ?, ?)")
            ->execute([trim($_POST['name']), trim($_POST['category'] ?? 'Breakfast & Dining'), floatval($_POST['price']), $priceUnit, trim($_POST['description']), $stockQty]);
    } elseif ($action === 'edit') {
        $pdo->prepare("UPDATE reserva_addons SET name=?, category=?, price=?, price_unit=?, description=?, stock_quantity=? WHERE id=?")
            ->execute([trim($_POST['name']), trim($_POST['category'] ?? 'Breakfast & Dining'), floatval($_POST['price']), $priceUnit, trim($_POST['description']), $stockQty, $id]);
    } elseif ($action === 'duplicate') {
        $pdo->prepare("INSERT INTO reserva_addons (name, category, price, price_unit, description, is_available, stock_quantity) SELECT CONCAT(name, ' (Copy)'), category, price, price_unit, description, is_available, stock_quantity FROM reserva_addons WHERE id=?")
            ->execute([$id]);
    } elseif ($action === 'toggle') {
        $pdo->prepare("UPDATE reserva_addons SET is_available = NOT is_available WHERE id = ?")->execute([$id]);
    } elseif ($action === 'adjust_stock') {
        $delta = intval($_POST['delta'] ?? 0);
        $pdo->prepare("UPDATE reserva_addons SET stock_quantity = GREATEST(0, stock_quantity + ?) WHERE id = ? AND stock_quantity != -1")
            ->execute([$delta, $id]);
    } elseif ($action === 'delete') {
        $pdo->prepare("DELETE FROM reserva_addons WHERE id = ?")->execute([$id]);
    }
    header('Location: addons.php?msg=saved');
    exit;
}

// Fetch all addons with total_sold joined
$amenitySalesSql=amenityReady($pdo)?"(SELECT COALESCE(SUM(ar.quantity),0) FROM reserva_amenity_requests ar WHERE ar.addon_id=a.id AND ar.status IN ('accepted','delivered'))":'0';
$addons = $pdo->query("SELECT a.*, COALESCE(SUM(ra.quantity), 0) + $amenitySalesSql AS total_sold 
                       FROM reserva_addons a 
                       LEFT JOIN reserva_reservation_addons ra ON a.id = ra.addon_id 
                       GROUP BY a.id 
                       ORDER BY FIELD(a.category, 'Breakfast & Dining', 'Refreshments', 'Bedding & In-Room Comfort', 'Housekeeping & Guest Essentials'), a.name ASC")->fetchAll();

// KPIs Calculations
$totalAddons = count($addons);
$activeAddons = count(array_filter($addons, fn($a) => $a['is_available'] == 1));
$inactiveAddons = $totalAddons - $activeAddons;
$avgPrice = $totalAddons > 0 ? array_sum(array_column($addons, 'price')) / $totalAddons : 0;

$outOfStockCount = count(array_filter($addons, fn($a) => $a['stock_quantity'] !== null && $a['stock_quantity'] == 0));
$lowStockCount = count(array_filter($addons, fn($a) => $a['stock_quantity'] !== null && $a['stock_quantity'] > 0 && $a['stock_quantity'] <= 5));
$trackedStockCount = count(array_filter($addons, fn($a) => $a['stock_quantity'] !== null && $a['stock_quantity'] >= 0));
$stockAlertCount = $lowStockCount + $outOfStockCount;

$popularQ = $pdo->query("SELECT a.name, SUM(ra.quantity) as total_sold FROM reserva_reservation_addons ra JOIN reserva_addons a ON ra.addon_id = a.id GROUP BY a.id ORDER BY total_sold DESC LIMIT 1")->fetch();
$mostPopular = $popularQ ? $popularQ['name'] : 'None yet';

// Base Categories for the dropdowns and tabs
$predefinedCategories = [
    'Breakfast & Dining',
    'Refreshments',
    'Bedding & In-Room Comfort',
    'Housekeeping & Guest Essentials'
];
$existingCategories = array_values(array_filter(array_unique(array_column($addons, 'category'))));
$allCategories = array_values(array_unique(array_merge($predefinedCategories, $existingCategories)));
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <?php require_once __DIR__ . '/../includes/favicon.php'; echo reservaFaviconLinks('../'); ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Add-ons - RESERVA Admin</title>
    <link rel="stylesheet" href="../assets/css/style.css?v=<?= time() ?>">
    <style>
        /* ── Summary Strip ── */
        .ao-summary {
            background: #F8FAFC;
            border: 1px solid #E2E8F0;
            border-radius: 10px;
            padding: 11px 20px;
            margin-bottom: 24px;
            display: flex;
            align-items: center;
            gap: 6px;
            flex-wrap: wrap;
            font-size: 13.5px;
            color: #64748B;
            line-height: 1.4;
        }
        .ao-summary strong { color: #0F172A; font-weight: 700; }
        .ao-summary-sep { color: #CBD5E1; margin: 0 2px; user-select: none; }
        .ao-summary-warn strong { color: #D97706; }
        .ao-summary-danger strong { color: #DC2626; }

        /* ── Toolbar ── */
        .ao-toolbar {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            margin-bottom: 24px;
            flex-wrap: wrap;
        }
        .ao-toolbar-filters {
            display: flex;
            align-items: center;
            gap: 10px;
            flex-wrap: wrap;
        }
        .ao-search {
            height: 38px;
            padding: 0 14px 0 36px;
            border: 1px solid #E2E8F0;
            border-radius: 8px;
            font-size: 14px;
            font-family: 'Inter', sans-serif;
            outline: none;
            min-width: 220px;
            background: #FFFFFF url('data:image/svg+xml;utf8,<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="%2394A3B8" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>') no-repeat 12px center;
            transition: border-color 0.15s;
        }
        .ao-search:focus { border-color: #7C3AED; }
        .ao-select {
            height: 38px;
            padding: 0 12px;
            border: 1px solid #E2E8F0;
            border-radius: 8px;
            font-size: 13px;
            font-family: 'Inter', sans-serif;
            outline: none;
            background: #FFFFFF;
            cursor: pointer;
            transition: border-color 0.15s;
        }
        .ao-select:focus { border-color: #7C3AED; }

        /* ── Category Segmented Tabs ── */
        .ao-tabs {
            display: flex;
            align-items: center;
            gap: 6px;
            background: #F1F5F9;
            border: 1px solid #E2E8F0;
            padding: 4px;
            border-radius: 10px;
            margin-bottom: 24px;
            overflow-x: auto;
            scrollbar-width: none;
        }
        .ao-tabs::-webkit-scrollbar { display: none; }
        .ao-tab {
            background: transparent;
            border: none;
            padding: 7px 14px;
            border-radius: 7px;
            font-size: 13px;
            font-weight: 600;
            color: #64748B;
            font-family: 'Inter', sans-serif;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            gap: 8px;
            white-space: nowrap;
            transition: all 0.15s ease;
        }
        .ao-tab:hover {
            color: #0F172A;
            background: rgba(255,255,255,0.6);
        }
        .ao-tab.active {
            background: #FFFFFF;
            color: #0F172A;
            font-weight: 700;
            box-shadow: 0 1px 3px rgba(0,0,0,0.08);
        }
        .ao-tab-count {
            font-size: 11px;
            font-weight: 700;
            padding: 1px 7px;
            border-radius: 10px;
            background: #E2E8F0;
            color: #475569;
            line-height: 1.3;
        }
        .ao-tab.active .ao-tab-count {
            background: #EDE9FE;
            color: #7C3AED;
        }

        /* ── Category Sections ── */
        .ao-category-section {
            margin-bottom: 32px;
        }
        .ao-section-header {
            display: flex;
            align-items: center;
            gap: 14px;
            margin-bottom: 16px;
        }
        .ao-section-title-wrap {
            display: flex;
            align-items: baseline;
            gap: 10px;
            white-space: nowrap;
        }
        .ao-section-title {
            font-family: 'Outfit', 'Inter', sans-serif;
            font-size: 14.5px;
            font-weight: 700;
            color: #0F172A;
            text-transform: uppercase;
            letter-spacing: 0.6px;
            margin: 0;
        }
        .ao-section-badge {
            font-size: 12px;
            font-weight: 600;
            color: #64748B;
            background: #F1F5F9;
            padding: 2px 8px;
            border-radius: 6px;
        }
        .ao-section-line {
            flex: 1;
            height: 1px;
            background: #E2E8F0;
        }

        /* ── Card Grid ── */
        .ao-grid {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(280px, 1fr));
            gap: 18px;
        }

        /* ── Card ── */
        .addon-card {
            background: #FFFFFF;
            border: 1px solid #E2E8F0;
            border-radius: 12px;
            padding: 20px;
            display: flex;
            flex-direction: column;
            min-height: 210px;
            transition: box-shadow 0.2s, border-color 0.2s, opacity 0.2s;
        }
        .addon-card:hover {
            box-shadow: 0 4px 12px rgba(0,0,0,0.05);
            border-color: #CBD5E1;
        }
        .addon-card[data-status="0"] { opacity: 0.55; }
        .addon-card[data-status="0"]:hover { opacity: 0.8; }

        /* Card Header */
        .addon-header {
            display: flex;
            justify-content: space-between;
            align-items: flex-start;
            gap: 8px;
            margin-bottom: 2px;
        }
        .addon-name {
            font-size: 15px;
            font-weight: 700;
            color: #0F172A;
            margin: 0;
            line-height: 1.35;
            font-family: 'Inter', sans-serif;
        }
        .addon-category {
            font-size: 12px;
            color: #94A3B8;
            font-weight: 500;
            margin-top: 2px;
            display: block;
        }

        /* Card Body */
        .addon-desc {
            font-size: 13px;
            color: #64748B;
            line-height: 1.55;
            margin: 10px 0 0;
            display: -webkit-box;
            -webkit-line-clamp: 2;
            -webkit-box-orient: vertical;
            overflow: hidden;
            flex-grow: 1;
        }

        /* Card Footer */
        .addon-footer {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 10px;
            border-top: 1px solid #F1F5F9;
            padding-top: 14px;
            margin-top: 14px;
        }
        .addon-price-col {}
        .addon-price {
            font-size: 17px;
            font-weight: 700;
            color: #0F172A;
            font-family: 'Outfit', 'Inter', sans-serif;
            line-height: 1;
        }
        .addon-price-unit {
            display: block;
            font-size: 11px;
            color: #94A3B8;
            font-weight: 500;
            margin-top: 2px;
        }

        /* ── Stock Labels ── */
        .addon-stock {
            display: flex;
            align-items: center;
            gap: 5px;
            font-size: 12px;
            font-weight: 600;
            white-space: nowrap;
        }
        .stock-dot {
            width: 6px;
            height: 6px;
            border-radius: 50%;
            flex-shrink: 0;
        }
        .stock-unlimited { color: #6366F1; }
        .stock-unlimited .stock-dot { background: #6366F1; }
        .stock-instock { color: #059669; }
        .stock-instock .stock-dot { background: #10B981; }
        .stock-low { color: #D97706; }
        .stock-low .stock-dot { background: #F59E0B; }
        .stock-out { color: #DC2626; }
        .stock-out .stock-dot { background: #EF4444; }

        /* ── Toggle ── */
        .addon-toggle-wrap {
            display: flex;
            align-items: center;
            gap: 7px;
            flex-shrink: 0;
        }
        .addon-toggle-label {
            font-size: 12px;
            font-weight: 600;
            color: #94A3B8;
        }
        .addon-card[data-status="1"] .addon-toggle-label { color: #059669; }
        .toggle-switch {
            position: relative;
            display: inline-block;
            width: 36px;
            height: 20px;
            flex-shrink: 0;
            cursor: pointer;
        }
        .toggle-switch input { opacity: 0; width: 0; height: 0; }
        .slider {
            position: absolute;
            cursor: pointer;
            inset: 0;
            background: #CBD5E1;
            border-radius: 20px;
            transition: background 0.25s;
        }
        .slider:before {
            content: "";
            position: absolute;
            width: 16px;
            height: 16px;
            left: 2px;
            bottom: 2px;
            background: #fff;
            border-radius: 50%;
            transition: transform 0.25s;
            box-shadow: 0 1px 3px rgba(0,0,0,0.12);
        }
        input:checked + .slider { background: #10B981; }
        input:checked + .slider:before { transform: translateX(16px); }

        /* ── Dropdown ── */
        .dropdown { position: relative; }
        .btn-icon {
            background: none;
            border: none;
            cursor: pointer;
            color: #94A3B8;
            padding: 4px;
            border-radius: 6px;
            transition: background 0.15s;
            display: flex;
            align-items: center;
            justify-content: center;
        }
        .btn-icon:hover { background: #F1F5F9; color: #475569; }
        .dropdown-menu {
            position: absolute;
            right: 0;
            top: calc(100% + 4px);
            background: #FFFFFF;
            border: 1px solid #E2E8F0;
            border-radius: 10px;
            min-width: 168px;
            box-shadow: 0 8px 24px rgba(0,0,0,0.08);
            z-index: 20;
            display: none;
            padding: 5px;
        }
        .dropdown.active .dropdown-menu { display: block; }
        .dropdown-item {
            display: flex;
            align-items: center;
            gap: 8px;
            width: 100%;
            padding: 7px 10px;
            border: none;
            background: none;
            text-align: left;
            font-size: 13px;
            cursor: pointer;
            border-radius: 6px;
            color: #475569;
            transition: background 0.15s;
            font-family: 'Inter', sans-serif;
        }
        .dropdown-item:hover { background: #F1F5F9; color: #0F172A; }
        .dropdown-item.danger { color: #EF4444; }
        .dropdown-item.danger:hover { background: #FEF2F2; color: #B91C1C; }
        .dropdown-divider { border: none; border-top: 1px solid #E2E8F0; margin: 4px 0; }

        /* ── Buttons ── */
        .btn-primary {
            background: #7C3AED;
            color: #fff;
            border: none;
            height: 38px;
            padding: 0 18px;
            border-radius: 8px;
            font-weight: 600;
            cursor: pointer;
            transition: background 0.15s;
            font-size: 14px;
            display: inline-flex;
            align-items: center;
            gap: 6px;
            font-family: 'Inter', sans-serif;
            white-space: nowrap;
        }
        .btn-primary:hover { background: #6D28D9; }
        .btn-secondary {
            background: #F1F5F9;
            color: #0F172A;
            border: none;
            height: 38px;
            padding: 0 18px;
            border-radius: 8px;
            font-weight: 600;
            cursor: pointer;
            font-size: 14px;
            font-family: 'Inter', sans-serif;
            transition: background 0.15s;
        }
        .btn-secondary:hover { background: #E2E8F0; }

        /* ── Modal ── */
        .modal {
            display: none;
            position: fixed;
            inset: 0;
            background: rgba(15,23,42,0.45);
            backdrop-filter: blur(4px);
            z-index: 50;
            align-items: center;
            justify-content: center;
        }
        .modal.active { display: flex; }
        .modal-content {
            background: #FFFFFF;
            width: 100%;
            max-width: 480px;
            border-radius: 14px;
            padding: 28px;
            box-shadow: 0 20px 40px rgba(0,0,0,0.12);
        }
        .modal-title {
            margin: 0 0 24px;
            font-family: 'Outfit', 'Inter', sans-serif;
            font-size: 20px;
            font-weight: 700;
            color: #0F172A;
        }
        .form-group { margin-bottom: 18px; }
        .form-label {
            display: block;
            margin-bottom: 6px;
            font-weight: 600;
            font-size: 13px;
            color: #0F172A;
        }
        .form-control {
            width: 100%;
            padding: 10px 14px;
            border-radius: 8px;
            border: 1px solid #E2E8F0;
            font-family: 'Inter', sans-serif;
            font-size: 14px;
            outline: none;
            transition: border-color 0.15s;
            background: #FFFFFF;
            box-sizing: border-box;
        }
        .form-control:focus { border-color: #7C3AED; }
        .form-hint {
            font-size: 11px;
            color: #94A3B8;
            margin-top: 4px;
        }
        .form-grid-2 {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 14px;
        }
        .form-section {
            padding: 14px;
            background: #F8FAFC;
            border-radius: 10px;
            border: 1px solid #E2E8F0;
            margin-bottom: 18px;
        }
        .form-section-header {
            display: flex;
            align-items: center;
            justify-content: space-between;
            margin-bottom: 8px;
        }
        .form-section-label {
            font-size: 12px;
            font-weight: 700;
            color: #64748B;
            text-transform: uppercase;
            letter-spacing: 0.4px;
            margin: 0;
        }
        .modal-footer {
            display: flex;
            justify-content: flex-end;
            gap: 10px;
            margin-top: 24px;
        }

        /* ── Empty & Alert States ── */
        .ao-empty {
            text-align: center;
            padding: 60px 20px;
            background: #FFFFFF;
            border-radius: 12px;
            border: 1px solid #E2E8F0;
        }
        .ao-empty svg { margin-bottom: 14px; }
        .ao-empty h3 { margin: 0 0 6px; font-family: 'Outfit', 'Inter', sans-serif; color: #0F172A; font-size: 17px; }
        .ao-empty p { color: #64748B; font-size: 14px; margin: 0; }
        .ao-alert {
            margin-bottom: 20px;
            border-radius: 8px;
            background: #F0FDF4;
            color: #166534;
            border: 1px solid #BBF7D0;
            padding: 12px 16px;
            font-size: 14px;
        }

        /* ── Dark Mode ── */
        [data-theme="dark"] .ao-summary { background: #1E293B; border-color: #334155; color: #94A3B8; }
        [data-theme="dark"] .ao-summary strong { color: #F1F5F9; }
        [data-theme="dark"] .ao-summary-sep { color: #475569; }
        [data-theme="dark"] .ao-summary-warn strong { color: #FBBF24; }
        [data-theme="dark"] .ao-summary-danger strong { color: #FCA5A5; }
        [data-theme="dark"] .ao-search,
        [data-theme="dark"] .ao-select { background-color: #1E293B; border-color: #334155; color: #F1F5F9; }
        [data-theme="dark"] .addon-card { background: #1E293B; border-color: #334155; }
        [data-theme="dark"] .addon-card:hover { box-shadow: 0 4px 12px rgba(0,0,0,0.25); border-color: #475569; }
        [data-theme="dark"] .addon-name { color: #F1F5F9; }
        [data-theme="dark"] .addon-category { color: #64748B; }
        [data-theme="dark"] .addon-desc { color: #94A3B8; }
        [data-theme="dark"] .addon-price { color: #F1F5F9; }
        [data-theme="dark"] .addon-footer { border-color: #334155; }
        [data-theme="dark"] .addon-toggle-label { color: #64748B; }
        [data-theme="dark"] .addon-card[data-status="1"] .addon-toggle-label { color: #34D399; }
        [data-theme="dark"] .btn-icon:hover { background: #334155; color: #F1F5F9; }
        [data-theme="dark"] .dropdown-menu { background: #1E293B; border-color: #334155; }
        [data-theme="dark"] .dropdown-item { color: #CBD5E1; }
        [data-theme="dark"] .dropdown-item:hover { background: #334155; color: #F1F5F9; }
        [data-theme="dark"] .dropdown-item.danger:hover { background: rgba(239,68,68,0.1); color: #FCA5A5; }
        [data-theme="dark"] .dropdown-divider { border-color: #334155; }
        [data-theme="dark"] .slider { background: #475569; }
        [data-theme="dark"] .modal-content { background: #1E293B; border: 1px solid #334155; }
        [data-theme="dark"] .modal-title { color: #F1F5F9; }
        [data-theme="dark"] .form-label { color: #F1F5F9; }
        [data-theme="dark"] .form-control { background: #0F172A; border-color: #334155; color: #F1F5F9; }
        [data-theme="dark"] .form-section { background: #0F172A; border-color: #334155; }
        [data-theme="dark"] .form-section-label { color: #94A3B8; }
        [data-theme="dark"] .btn-secondary { background: #334155; color: #F1F5F9; }
        [data-theme="dark"] .btn-secondary:hover { background: #475569; }
        [data-theme="dark"] .ao-empty { background: #1E293B; border-color: #334155; }
        [data-theme="dark"] .ao-empty h3 { color: #F1F5F9; }
        [data-theme="dark"] .ao-alert { background: rgba(16,185,129,0.1); color: #6EE7B7; border-color: rgba(16,185,129,0.2); }
        [data-theme="dark"] .ao-tabs { background: #0F172A; border-color: #334155; }
        [data-theme="dark"] .ao-tab { color: #94A3B8; }
        [data-theme="dark"] .ao-tab:hover { color: #F1F5F9; background: rgba(255,255,255,0.06); }
        [data-theme="dark"] .ao-tab.active { background: #1E293B; color: #F1F5F9; box-shadow: 0 1px 4px rgba(0,0,0,0.3); }
        [data-theme="dark"] .ao-tab-count { background: #334155; color: #CBD5E1; }
        [data-theme="dark"] .ao-tab.active .ao-tab-count { background: rgba(124,58,237,0.25); color: #C4B5FD; }
        [data-theme="dark"] .ao-section-title { color: #F1F5F9; }
        [data-theme="dark"] .ao-section-badge { background: #334155; color: #94A3B8; }
        [data-theme="dark"] .ao-section-line { background: #334155; }

        /* ── Responsive ── */
        @media (max-width: 768px) {
            .ao-toolbar { flex-direction: column; align-items: stretch; }
            .ao-toolbar-filters { flex-direction: column; }
            .ao-search { min-width: 100%; }
            .ao-grid { grid-template-columns: 1fr; }
            .addon-footer { flex-wrap: wrap; }
        }
        @media (min-width: 769px) and (max-width: 1100px) {
            .ao-grid { grid-template-columns: repeat(2, 1fr); }
        }
    </style>
<link rel="stylesheet" href="../assets/css/admin-room-ui.css?v=1">
</head>
<body class="amenities-page">
<div class="admin-layout">
    <?php include 'sidebar.php'; ?>
    <div class="admin-content">
        <div class="admin-topbar-floating">
            <div class="greeting-box">
                <div class="text-muted">Welcome back,</div>
                <div class="admin-name"><?= htmlspecialchars($_SESSION['name'] ?? 'Administrator') ?>!</div>
            </div>
            <?php include '../includes/notifications_dropdown.php'; ?>
        </div>
        
        <div class="page-header amenities-header" style="margin-bottom: 20px;">
            <div>
                <div class="admin-eyebrow" style="color: #C8A951 !important;">HOTEL OPERATIONS</div>
                <h1 style="margin-bottom: 6px;">Add-on Amenities</h1>
                <p style="color: #64748B; margin: 0; font-size: 14px;">Manage optional amenities and inventory available for reservations.</p>
            </div>
            <button type="button" class="btn-primary amenities-create" onclick="openAddModal()">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
                Add Amenity
            </button>
        </div>

        <p style="line-height:1.6;margin:12px 0">Breakfast for 2 is included per room. Use this catalog for additional breakfast servings and paid extras such as an extra blanket. Set the price, billing unit, availability, and stock here. <a href="amenities.php">Review paid amenity requests</a>.</p>
        <?php if (isset($_GET['msg'])): ?>
            <div class="ao-alert">✓ Changes saved successfully.</div>
        <?php endif; ?>

        <!-- Summary Strip -->
        <div data-admin-enter class="ao-summary">
            <span><strong><span data-admin-count="<?= (float) ($totalAddons) ?>" data-admin-format="number" data-admin-decimals="<?= strlen(explode('.', (string) ($totalAddons))[1] ?? '') ?>"><?= $totalAddons ?></span></strong> add-ons</span>
            <span class="ao-summary-sep">·</span>
            <span><strong><span data-admin-count="<?= (float) ($activeAddons) ?>" data-admin-format="number" data-admin-decimals="<?= strlen(explode('.', (string) ($activeAddons))[1] ?? '') ?>"><?= $activeAddons ?></span></strong> active</span>
            <?php if ($stockAlertCount > 0): ?>
                <span class="ao-summary-sep">·</span>
                <span class="<?= $outOfStockCount > 0 ? 'ao-summary-danger' : 'ao-summary-warn' ?>"><strong><span data-admin-count="<?= (float) ($stockAlertCount) ?>" data-admin-format="number" data-admin-decimals="<?= strlen(explode('.', (string) ($stockAlertCount))[1] ?? '') ?>"><?= $stockAlertCount ?></span></strong> <?= $stockAlertCount === 1 ? 'stock alert' : 'stock alerts' ?></span>
            <?php endif; ?>
            <span class="ao-summary-sep">·</span>
            <span>Avg <strong><span data-admin-count="<?= (float) ($avgPrice) ?>" data-admin-format="currency" data-admin-decimals="2" data-admin-prefix="₱" data-admin-grouping="true">₱<?= number_format($avgPrice, 2) ?></span></strong></span>
            <?php if ($mostPopular !== 'None yet'): ?>
                <span class="ao-summary-sep">·</span>
                <span>Most requested: <strong><?= htmlspecialchars($mostPopular) ?></strong></span>
            <?php endif; ?>
        </div>

        <!-- Toolbar -->
        <div class="ao-toolbar">
            <div class="ao-toolbar-filters">
                <input type="text" id="searchInput" class="ao-search" placeholder="Search amenities...">
                <select id="statusFilter" class="ao-select" aria-label="Status">
                    <option value="all">All Statuses</option>
                    <option value="1">Active Only</option>
                    <option value="0">Inactive Only</option>
                </select>
                <select id="stockFilter" class="ao-select" aria-label="Inventory Type">
                    <option value="all">All Inventory</option>
                    <option value="unlimited">Unlimited</option>
                    <option value="instock">In Stock (>5)</option>
                    <option value="low">Low Stock (1-5)</option>
                    <option value="out">Out of Stock</option>
                </select>
                <select id="categoryFilter" class="ao-select" aria-label="Category">
                    <option value="all">All Categories</option>
                    <?php foreach($allCategories as $cat): ?>
                        <option value="<?= htmlspecialchars(strtolower($cat)) ?>"><?= htmlspecialchars($cat) ?></option>
                    <?php endforeach; ?>
                </select>
                <select id="sortFilter" class="ao-select" aria-label="Sort By">
                    <option value="category_name" selected>Category + Name</option>
                    <option value="name_asc">Name (A-Z)</option>
                    <option value="price_asc">Price (Low to High)</option>
                    <option value="price_desc">Price (High to Low)</option>
                    <option value="stock_asc">Stock Level</option>
                    <option value="most_requested">Most Requested</option>
                    <option value="recently_updated">Recently Updated</option>
                </select>
            </div>

        </div>

        <!-- Category Tabs -->
        <div class="ao-tabs" id="categoryTabs">
            <button type="button" class="ao-tab active" data-cat="all">
                All
                <span class="ao-tab-count"><?= $totalAddons ?></span>
            </button>
            <?php foreach ($allCategories as $cat): 
                $countInCat = count(array_filter($addons, fn($a) => strcasecmp($a['category'] ?? '', $cat) === 0));
                if ($countInCat === 0) continue;
            ?>
            <button type="button" class="ao-tab" data-cat="<?= htmlspecialchars(strtolower($cat)) ?>">
                <?= htmlspecialchars($cat) ?>
                <span class="ao-tab-count"><?= $countInCat ?></span>
            </button>
            <?php endforeach; ?>
        </div>

        <!-- Cards Container -->
        <?php if (empty($addons)): ?>
            <div class="ao-empty">
                <svg width="40" height="40" viewBox="0 0 24 24" fill="none" stroke="#94A3B8" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="16"/><line x1="8" y1="12" x2="16" y2="12"/></svg>
                <h3>No Add-ons Yet</h3>
                <p>Create your first amenity to offer to guests.</p>
            </div>
        <?php else: ?>
            <div id="addonSectionsContainer">
                <?php 
                foreach ($allCategories as $catName):
                    $catAddons = array_values(array_filter($addons, fn($a) => strcasecmp($a['category'] ?? 'General', $catName) === 0));
                    if (empty($catAddons)) continue;
                ?>
                <section class="ao-category-section" data-section-cat="<?= htmlspecialchars(strtolower($catName)) ?>">
                    <div class="ao-section-header">
                        <div class="ao-section-title-wrap">
                            <h2 class="ao-section-title"><?= htmlspecialchars($catName) ?></h2>
                            <span class="ao-section-badge"><span class="ao-sec-count"><?= count($catAddons) ?></span> <?= count($catAddons) === 1 ? 'item' : 'items' ?></span>
                        </div>
                        <div class="ao-section-line"></div>
                    </div>
                    <div class="ao-grid ao-section-grid">
                        <?php foreach ($catAddons as $a): 
                            $st = $a['stock_quantity'];
                            $stockStatus = ($st === null || $st == -1) ? 'unlimited' : ($st == 0 ? 'out' : ($st <= 5 ? 'low' : 'instock'));
                        ?>
                            <div data-admin-enter class="addon-card" 
                                 data-id="<?= $a['id'] ?>"
                                 data-name="<?= htmlspecialchars(strtolower($a['name'])) ?>" 
                                 data-category="<?= htmlspecialchars(strtolower($a['category'] ?? 'General')) ?>" 
                                 data-price="<?= $a['price'] ?>" 
                                 data-status="<?= $a['is_available'] ?>"
                                 data-stocktype="<?= $stockStatus ?>"
                                 data-stockval="<?= ($st === null || $st == -1) ? 999999 : $st ?>"
                                 data-sold="<?= $a['total_sold'] ?? 0 ?>">
                                
                                <!-- Card Body -->
                                <div style="flex:1;">
                                    <div class="addon-header">
                                        <div style="min-width:0;">
                                            <h3 class="addon-name"><?= htmlspecialchars($a['name']) ?></h3>
                                            <span class="addon-category"><?= htmlspecialchars($a['category'] ?? 'General') ?></span>
                                        </div>
                                        <div class="dropdown">
                                            <button type="button" class="btn-icon" onclick="toggleDropdown(this)" aria-label="Actions">
                                                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="5" r="1"/><circle cx="12" cy="12" r="1"/><circle cx="12" cy="19" r="1"/></svg>
                                            </button>
                                            <div class="dropdown-menu">
                                                <button type="button" class="dropdown-item" onclick='openEditModal(<?= json_encode($a) ?>)'>
                                                    <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"/><path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"/></svg>
                                                    Edit Amenity
                                                </button>
                                                <?php if ($st !== null && $st != -1): ?>
                                                <button type="button" class="dropdown-item" onclick="adjustStock(<?= $a['id'] ?>, <?= $st ?>)">
                                                    <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 16V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16z"/><polyline points="3.27 6.96 12 12.01 20.73 6.96"/><line x1="12" y1="22.08" x2="12" y2="12"/></svg>
                                                    Adjust Stock
                                                </button>
                                                <?php endif; ?>
                                                <form method="POST" style="margin:0;">
                                                    <input type="hidden" name="action" value="duplicate">
                                                    <input type="hidden" name="id" value="<?= $a['id'] ?>">
                                                    <button type="submit" class="dropdown-item">
                                                        <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="9" y="9" width="13" height="13" rx="2" ry="2"/><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/></svg>
                                                        Duplicate
                                                    </button>
                                                </form>
                                                <div class="dropdown-divider"></div>
                                                <form method="POST" style="margin:0;" onsubmit="return confirm('Delete this amenity? This action cannot be undone.');">
                                                    <input type="hidden" name="action" value="delete">
                                                    <input type="hidden" name="id" value="<?= $a['id'] ?>">
                                                    <button type="submit" class="dropdown-item danger">
                                                        <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="3 6 5 6 21 6"/><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/></svg>
                                                        Delete
                                                    </button>
                                                </form>
                                            </div>
                                        </div>
                                    </div>
                                    <p class="addon-desc"><?= htmlspecialchars($a['description'] ?: 'No description provided.') ?></p>
                                </div>

                                <!-- Card Footer -->
                                <div class="addon-footer">
                                    <div class="addon-price-col">
                                        <span class="addon-price">₱<?= number_format($a['price'], 2) ?></span>
                                        <span class="addon-price-unit"><?= htmlspecialchars($a['price_unit'] ?? 'per item') ?></span>
                                    </div>
                                    <div class="addon-stock stock-<?= $stockStatus ?>">
                                        <span class="stock-dot"></span>
                                        <?php if ($stockStatus === 'unlimited'): ?>
                                            Unlimited
                                        <?php elseif ($stockStatus === 'out'): ?>
                                            Out of stock
                                        <?php elseif ($stockStatus === 'low'): ?>
                                            Low stock · <?= $st ?> left
                                        <?php else: ?>
                                            <?= $st ?> in stock
                                        <?php endif; ?>
                                    </div>
                                    <div class="addon-toggle-wrap">
                                        <span class="addon-toggle-label"><?= $a['is_available'] ? 'Active' : 'Inactive' ?></span>
                                        <form method="POST" style="margin:0;">
                                            <input type="hidden" name="action" value="toggle">
                                            <input type="hidden" name="id" value="<?= $a['id'] ?>">
                                            <label class="toggle-switch" title="<?= $a['is_available'] ? 'Deactivate' : 'Activate' ?> this amenity">
                                                <input type="checkbox" onchange="this.form.submit()" <?= $a['is_available'] ? 'checked' : '' ?>>
                                                <span class="slider"></span>
                                            </label>
                                        </form>
                                    </div>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </section>
                <?php endforeach; ?>
            </div>
            
            <!-- Empty search state -->
            <div id="noResults" style="display:none; text-align: center; padding: 60px 20px; color: #64748B;">
                No amenities found matching your filters.
            </div>
        <?php endif; ?>

    </div>
</div>

<!-- Add/Edit Amenity Modal -->
<div class="modal" id="amenityModal">
    <div class="modal-content">
        <h2 class="modal-title" id="modalTitle">Add Amenity</h2>
        <form method="POST" id="amenityForm">
            <input type="hidden" name="action" id="formAction" value="add">
            <input type="hidden" name="id" id="formId" value="">
            
            <div class="form-group">
                <label class="form-label">Name *</label>
                <input type="text" name="name" id="formName" class="form-control" required placeholder="e.g. Breakfast Buffet">
            </div>
            
            <div class="form-grid-2">
                <div class="form-group">
                    <label class="form-label">Category *</label>
                    <select name="category" id="formCategory" class="form-control" required>
                        <?php foreach($allCategories as $cat): ?>
                            <option value="<?= htmlspecialchars($cat) ?>"><?= htmlspecialchars($cat) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group">
                    <label class="form-label">Price (₱) *</label>
                    <input type="number" name="price" id="formPrice" class="form-control" required min="0" step="0.01" placeholder="0.00">
                </div>
            </div>

            <div class="form-group">
                <label class="form-label">Charging Unit *</label>
                <select name="price_unit" id="formPriceUnit" class="form-control" required>
                    <option value="per guest">per guest</option>
                    <option value="per set">per set</option>
                    <option value="per pack">per pack</option>
                    <option value="per item">per item</option>
                    <option value="per kit">per kit</option>
                    <option value="per pair">per pair</option>
                    <option value="per reservation">per reservation</option>
                    <option value="per night">per night</option>
                </select>
            </div>

            <!-- Stock Management Section -->
            <div class="form-section">
                <div class="form-section-header">
                    <span class="form-section-label">Inventory</span>
                    <label style="display:inline-flex; align-items:center; gap:6px; font-size:12px; font-weight:600; cursor:pointer; color:#475569;">
                        <input type="checkbox" id="formUnlimitedCheck" name="is_unlimited" value="1" checked onchange="toggleStockInput(this.checked)">
                        <span>Unlimited Stock</span>
                    </label>
                </div>
                <div id="stockInputGroup" style="display:none; margin-top:8px;">
                    <label class="form-label" style="font-size:12px; color:#64748B;">Quantity in Stock *</label>
                    <input type="number" name="stock_quantity" id="formStockQuantity" class="form-control" min="0" value="10" placeholder="e.g. 20">
                    <div class="form-hint">When stock reaches 0, the amenity is marked Out of Stock.</div>
                </div>
            </div>
            
            <div class="form-group">
                <label class="form-label">Short Description</label>
                <textarea name="description" id="formDesc" class="form-control" style="resize:vertical; min-height:72px;" placeholder="Describe what's included..."></textarea>
            </div>
            
            <div class="modal-footer">
                <button type="button" class="btn-secondary" onclick="closeModal()">Cancel</button>
                <button type="submit" class="btn-primary" id="submitBtn">Save Amenity</button>
            </div>
        </form>
    </div>
</div>

<script>
// ── Filter & Sort Logic ──
const searchInput = document.getElementById('searchInput');
const statusFilter = document.getElementById('statusFilter');
const stockFilter = document.getElementById('stockFilter');
const categoryFilter = document.getElementById('categoryFilter');
const sortFilter = document.getElementById('sortFilter');
const noResults = document.getElementById('noResults');

function updateView() {
    const term = (searchInput ? searchInput.value.toLowerCase().trim() : '');
    const status = statusFilter ? statusFilter.value : 'all';
    const stockType = stockFilter ? stockFilter.value : 'all';
    const cat = categoryFilter ? categoryFilter.value : 'all';
    const sort = sortFilter ? sortFilter.value : 'category_name';
    
    // Sync segmented tabs with categoryFilter
    document.querySelectorAll('.ao-tab').forEach(tab => {
        tab.classList.toggle('active', tab.getAttribute('data-cat') === cat);
    });

    let totalVisible = 0;
    const sections = document.querySelectorAll('.ao-category-section');

    sections.forEach(sec => {
        const secCat = sec.getAttribute('data-section-cat');
        const matchesCategory = (cat === 'all' || cat === secCat);

        if (!matchesCategory) {
            sec.style.display = 'none';
            return;
        }

        const cards = Array.from(sec.querySelectorAll('.addon-card'));
        let visibleInSec = 0;

        cards.forEach(card => {
            const name = card.getAttribute('data-name');
            const cardCat = card.getAttribute('data-category');
            const stat = card.getAttribute('data-status');
            const stType = card.getAttribute('data-stocktype');

            const matchSearch = !term || name.includes(term) || cardCat.includes(term);
            const matchStatus = (status === 'all' || status === stat);
            const matchStock = (stockType === 'all' || stockType === stType);

            if (matchSearch && matchStatus && matchStock) {
                card.style.display = 'flex';
                visibleInSec++;
                totalVisible++;
            } else {
                card.style.display = 'none';
            }
        });

        if (visibleInSec === 0) {
            sec.style.display = 'none';
        } else {
            sec.style.display = 'block';
            const countEl = sec.querySelector('.ao-sec-count');
            if (countEl) countEl.textContent = visibleInSec;

            // Sort visible cards inside this section
            const grid = sec.querySelector('.ao-section-grid');
            const visibleCards = cards.filter(c => c.style.display !== 'none');

            visibleCards.sort((a, b) => {
                if (sort === 'category_name' || sort === 'name_asc') {
                    return a.getAttribute('data-name').localeCompare(b.getAttribute('data-name'));
                } else if (sort === 'price_asc') {
                    return parseFloat(a.getAttribute('data-price')) - parseFloat(b.getAttribute('data-price'));
                } else if (sort === 'price_desc') {
                    return parseFloat(b.getAttribute('data-price')) - parseFloat(a.getAttribute('data-price'));
                } else if (sort === 'stock_asc') {
                    return parseInt(a.getAttribute('data-stockval')) - parseInt(b.getAttribute('data-stockval'));
                } else if (sort === 'most_requested') {
                    return parseInt(b.getAttribute('data-sold') || 0) - parseInt(a.getAttribute('data-sold') || 0);
                } else if (sort === 'recently_updated') {
                    return parseInt(b.getAttribute('data-id') || 0) - parseInt(a.getAttribute('data-id') || 0);
                }
                return 0;
            });

            visibleCards.forEach(c => grid.appendChild(c));
        }
    });

    if (noResults) {
        noResults.style.display = totalVisible === 0 ? 'block' : 'none';
    }
}

// Tab clicks
document.querySelectorAll('.ao-tab').forEach(tab => {
    tab.addEventListener('click', () => {
        const selectedCat = tab.getAttribute('data-cat');
        if (categoryFilter) categoryFilter.value = selectedCat;
        updateView();
    });
});

if (searchInput) {
    searchInput.addEventListener('input', updateView);
    statusFilter.addEventListener('change', updateView);
    stockFilter.addEventListener('change', updateView);
    categoryFilter.addEventListener('change', updateView);
    sortFilter.addEventListener('change', updateView);
}

// ── Dropdown Menus ──
function toggleDropdown(btn) {
    document.querySelectorAll('.dropdown.active').forEach(d => {
        if (d !== btn.parentElement) d.classList.remove('active');
    });
    btn.parentElement.classList.toggle('active');
}

document.addEventListener('click', (e) => {
    if (!e.target.closest('.dropdown')) {
        document.querySelectorAll('.dropdown.active').forEach(d => d.classList.remove('active'));
    }
});

// ── Adjust Stock (prompt-based) ──
function adjustStock(id, currentQty) {
    const input = prompt('Set new stock quantity (current: ' + currentQty + '):', currentQty);
    if (input === null) return;
    const parsed = parseInt(input, 10);
    if (isNaN(parsed) || parsed < 0) {
        alert('Please enter a valid non-negative number.');
        return;
    }
    const delta = parsed - currentQty;
    if (delta === 0) return;
    const f = document.createElement('form');
    f.method = 'POST';
    f.innerHTML = '<input type="hidden" name="action" value="adjust_stock">' +
                  '<input type="hidden" name="id" value="' + id + '">' +
                  '<input type="hidden" name="delta" value="' + delta + '">';
    document.body.appendChild(f);
    f.submit();
}

// ── Modal Logic ──
const modal = document.getElementById('amenityModal');

function toggleStockInput(isUnlimited) {
    const group = document.getElementById('stockInputGroup');
    const input = document.getElementById('formStockQuantity');
    if (group) {
        group.style.display = isUnlimited ? 'none' : 'block';
    }
    if (input) {
        input.required = !isUnlimited;
    }
}

function openAddModal() {
    document.getElementById('modalTitle').textContent = 'Add Amenity';
    document.getElementById('formAction').value = 'add';
    document.getElementById('formId').value = '';
    document.getElementById('amenityForm').reset();
    document.getElementById('formPriceUnit').value = 'per item';
    document.getElementById('formUnlimitedCheck').checked = true;
    toggleStockInput(true);
    document.getElementById('submitBtn').textContent = 'Add Amenity';
    modal.classList.add('active');
}

function openEditModal(addon) {
    document.getElementById('modalTitle').textContent = 'Edit Amenity';
    document.getElementById('formAction').value = 'edit';
    document.getElementById('formId').value = addon.id;
    document.getElementById('formName').value = addon.name;
    document.getElementById('formCategory').value = addon.category;
    document.getElementById('formPrice').value = addon.price;
    document.getElementById('formPriceUnit').value = addon.price_unit || 'per item';
    document.getElementById('formDesc').value = addon.description || '';
    
    const isUnlim = (addon.stock_quantity === null || addon.stock_quantity == -1);
    document.getElementById('formUnlimitedCheck').checked = isUnlim;
    document.getElementById('formStockQuantity').value = isUnlim ? 10 : addon.stock_quantity;
    toggleStockInput(isUnlim);

    document.getElementById('submitBtn').textContent = 'Save Changes';
    modal.classList.add('active');
}

function closeModal() {
    modal.classList.remove('active');
}

modal.addEventListener('click', (e) => {
    if (e.target === modal) closeModal();
});
</script>
</body>
</html>
