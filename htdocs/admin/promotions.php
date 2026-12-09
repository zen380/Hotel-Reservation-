<?php
require_once '../config/db.php';
require_once '../includes/auth.php';
requireLogin(); requireAdmin();

// Ensure optional columns exist in reserva_promotions
$promoCols = $pdo->query("SHOW COLUMNS FROM reserva_promotions")->fetchAll(PDO::FETCH_COLUMN);
if (!in_array('name', $promoCols)) {
    $pdo->exec("ALTER TABLE reserva_promotions ADD COLUMN name VARCHAR(100) DEFAULT NULL");
}
if (!in_array('description', $promoCols)) {
    $pdo->exec("ALTER TABLE reserva_promotions ADD COLUMN description TEXT DEFAULT NULL");
}
if (!in_array('min_spend', $promoCols)) {
    $pdo->exec("ALTER TABLE reserva_promotions ADD COLUMN min_spend DECIMAL(10,2) DEFAULT NULL");
}

// Handle Form Submissions
$error = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    
    if ($action === 'create') {
        $code = strtoupper(trim($_POST['code'] ?? ''));
        $name = trim($_POST['name'] ?? '');
        $desc = trim($_POST['description'] ?? '');
        $type = in_array($_POST['discount_type'] ?? '', ['percentage', 'fixed']) ? $_POST['discount_type'] : 'percentage';
        $value = max(0, floatval($_POST['discount_value'] ?? 0));
        $start = !empty($_POST['start_date']) ? $_POST['start_date'] : null;
        $end = !empty($_POST['end_date']) ? $_POST['end_date'] : null;
        $limit = !empty($_POST['usage_limit']) ? max(1, intval($_POST['usage_limit'])) : null;
        $minSpend = !empty($_POST['min_spend']) ? max(0, floatval($_POST['min_spend'])) : null;
        $status = in_array($_POST['status'] ?? '', ['active', 'inactive']) ? $_POST['status'] : 'active';
        
        try {
            $stmt = $pdo->prepare("INSERT INTO reserva_promotions (code, name, description, discount_type, discount_value, start_date, end_date, usage_limit, min_spend, status) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
            $stmt->execute([$code, $name ?: null, $desc ?: null, $type, $value, $start, $end, $limit, $minSpend, $status]);
            header('Location: promotions.php?msg=created');
            exit;
        } catch (PDOException $e) {
            $error = "Failed to create promotion. Promo code '$code' might already exist.";
        }
    } elseif ($action === 'edit') {
        $id = intval($_POST['id'] ?? 0);
        $code = strtoupper(trim($_POST['code'] ?? ''));
        $name = trim($_POST['name'] ?? '');
        $desc = trim($_POST['description'] ?? '');
        $type = in_array($_POST['discount_type'] ?? '', ['percentage', 'fixed']) ? $_POST['discount_type'] : 'percentage';
        $value = max(0, floatval($_POST['discount_value'] ?? 0));
        $start = !empty($_POST['start_date']) ? $_POST['start_date'] : null;
        $end = !empty($_POST['end_date']) ? $_POST['end_date'] : null;
        $limit = !empty($_POST['usage_limit']) ? max(1, intval($_POST['usage_limit'])) : null;
        $minSpend = !empty($_POST['min_spend']) ? max(0, floatval($_POST['min_spend'])) : null;
        $status = in_array($_POST['status'] ?? '', ['active', 'inactive']) ? $_POST['status'] : 'active';
        
        try {
            $stmt = $pdo->prepare("UPDATE reserva_promotions SET code = ?, name = ?, description = ?, discount_type = ?, discount_value = ?, start_date = ?, end_date = ?, usage_limit = ?, min_spend = ?, status = ? WHERE id = ?");
            $stmt->execute([$code, $name ?: null, $desc ?: null, $type, $value, $start, $end, $limit, $minSpend, $status, $id]);
            header('Location: promotions.php?msg=updated');
            exit;
        } catch (PDOException $e) {
            $error = "Failed to update promotion. Promo code '$code' might conflict with another.";
        }
    } elseif ($action === 'toggle') {
        $id = intval($_POST['id'] ?? 0);
        $current = $_POST['current_status'] ?? 'active';
        $new = $current === 'active' ? 'inactive' : 'active';
        $pdo->prepare("UPDATE reserva_promotions SET status = ? WHERE id = ?")->execute([$new, $id]);
        header('Location: promotions.php?msg=toggled');
        exit;
    } elseif ($action === 'delete') {
        $id = intval($_POST['id'] ?? 0);
        $pdo->prepare("DELETE FROM reserva_promotions WHERE id = ?")->execute([$id]);
        header('Location: promotions.php?msg=deleted');
        exit;
    }
}

// Fetch promotions
$promos = $pdo->query("SELECT * FROM reserva_promotions ORDER BY created_at DESC")->fetchAll();

// Dynamic Status Computation & Metric Tallies
$today = date('Y-m-d');
$activeCount = 0;
$scheduledCount = 0;
$expiredCount = 0;
$disabledCount = 0;
$totalRedemptions = 0;
$computedPromos = [];

foreach ($promos as $p) {
    $totalRedemptions += intval($p['used_count'] ?? 0);
    $isInactive = ($p['status'] === 'inactive');
    
    $isExpired = false;
    if (!empty($p['end_date']) && $p['end_date'] < $today) {
        $isExpired = true;
    }
    if (!empty($p['usage_limit']) && intval($p['used_count']) >= intval($p['usage_limit'])) {
        $isExpired = true;
    }
    
    $isScheduled = false;
    if (!empty($p['start_date']) && $p['start_date'] > $today && !$isInactive) {
        $isScheduled = true;
    }

    if ($isInactive) {
        $cStatus = 'disabled';
        $cLabel = 'Disabled';
        $disabledCount++;
    } elseif ($isExpired) {
        $cStatus = 'expired';
        $cLabel = 'Expired';
        $expiredCount++;
    } elseif ($isScheduled) {
        $cStatus = 'scheduled';
        $cLabel = 'Scheduled';
        $scheduledCount++;
    } else {
        $cStatus = 'active';
        $cLabel = 'Active';
        $activeCount++;
    }

    $p['computed_status'] = $cStatus;
    $p['computed_label'] = $cLabel;
    $computedPromos[] = $p;
}
$totalCount = count($computedPromos);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <?php require_once __DIR__ . '/../includes/favicon.php'; echo reservaFaviconLinks('../'); ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Promotions - RESERVA Admin</title>
    <link rel="stylesheet" href="../assets/css/style.css?v=<?= time() ?>">
    <link rel="stylesheet" href="../assets/css/promotions.css?v=<?= time() ?>">
</head>
<body>
<div class="admin-layout">
    <?php include 'sidebar.php'; ?>
    <div class="admin-content" id="admin-main">
        <div class="promo-page-header">
            <div class="promo-header-text">
                <div class="admin-eyebrow" style="color: #C8A951 !important;">HOTEL OPERATIONS</div>
                <h1>Promotions</h1>
                <p>Manage custom discount codes and seasonal offers.</p>
            </div>
            <div class="promo-header-actions">
                <div data-admin-enter class="promo-header-stat" title="Total times promotions have been redeemed by guests">
                    <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="color: #7C3AED;"><path d="M20.59 13.41l-7.17 7.17a2 2 0 0 1-2.83 0L2 12V2h10l8.59 8.59a2 2 0 0 1 0 2.82z"/><line x1="7" y1="7" x2="7.01" y2="7"/></svg>
                    <span class="stat-label">Total Redemptions:</span>
                    <strong class="stat-val"><span data-admin-count="<?= (float) ($totalRedemptions) ?>" data-admin-format="number" data-admin-decimals="0" data-admin-grouping="true"><?= number_format($totalRedemptions) ?></span></strong>
                </div>
                <div class="admin-desktop-notif-host" id="adminDesktopNotifHost">
                    <?php include '../includes/notifications_dropdown.php'; ?>
                </div>
            </div>
        </div>

        <?php if ($error): ?>
            <div class="promo-alert promo-alert-error"><?= htmlspecialchars($error) ?></div>
        <?php endif; ?>
        <?php if (isset($_GET['msg'])): ?>
            <div class="promo-alert">
                <?php 
                    echo match($_GET['msg']) {
                        'created' => 'Promotion created successfully.',
                        'updated' => 'Promotion updated successfully.',
                        'toggled' => 'Promotion status changed.',
                        'deleted' => 'Promotion deleted successfully.',
                        default => 'Changes saved successfully.'
                    };
                ?>
            </div>
        <?php endif; ?>

        <!-- Quick Filters & Toolbar -->
        <div class="promo-toolbar">
            <div class="promo-tabs" id="promoTabs">
                <button type="button" class="promo-tab active" data-filter="all">
                    All <span class="promo-tab-count"><?= $totalCount ?></span>
                </button>
                <button type="button" class="promo-tab" data-filter="active">
                    Active <span class="promo-tab-count"><?= $activeCount ?></span>
                </button>
                <button type="button" class="promo-tab" data-filter="scheduled">
                    Scheduled <span class="promo-tab-count"><?= $scheduledCount ?></span>
                </button>
                <button type="button" class="promo-tab" data-filter="expired">
                    Expired <span class="promo-tab-count"><?= $expiredCount ?></span>
                </button>
                <button type="button" class="promo-tab" data-filter="disabled">
                    Disabled <span class="promo-tab-count"><?= $disabledCount ?></span>
                </button>
            </div>
            
            <div class="promo-toolbar-right">
                <input type="text" id="promoSearch" class="promo-search" placeholder="Search code, title...">
                <button type="button" class="btn-primary" onclick="openCreateModal()">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
                    <span>New Promo Code</span>
                </button>
            </div>
        </div>

        <!-- Table Card Container -->
        <div data-admin-enter class="promo-card-wrapper">
            <?php if (empty($computedPromos)): ?>
                <div class="promo-empty">
                    <svg width="44" height="44" viewBox="0 0 24 24" fill="none" stroke="#94A3B8" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><path d="M20.59 13.41l-7.17 7.17a2 2 0 0 1-2.83 0L2 12V2h10l8.59 8.59a2 2 0 0 1 0 2.82z"/><line x1="7" y1="7" x2="7.01" y2="7"/></svg>
                    <h3>No promotions yet</h3>
                    <p>Create a promo code to offer seasonal discounts or special booking incentives.</p>
                    <button type="button" class="btn-primary" onclick="openCreateModal()">
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
                        New Promo Code
                    </button>
                </div>
            <?php else: ?>
                <div class="promo-table-responsive">
                    <table class="promo-table" id="promoTable">
                        <thead>
                            <tr>
                                <th>Promo Code</th>
                                <th>Discount</th>
                                <th>Validity</th>
                                <th>Usage</th>
                                <th>Conditions</th>
                                <th>Status</th>
                                <th style="text-align: right;">Actions</th>
                            </tr>
                        </thead>
                        <tbody id="promoTableBody">
                            <?php foreach ($computedPromos as $p): 
                                $cStat = $p['computed_status'];
                                $cLabel = $p['computed_label'];
                                $used = intval($p['used_count'] ?? 0);
                                $limit = !empty($p['usage_limit']) ? intval($p['usage_limit']) : null;
                                $pct = $limit ? min(100, round(($used / $limit) * 100)) : 0;
                                $barColor = $limit && $used >= $limit ? '#EF4444' : ($pct >= 75 ? '#F59E0B' : '#7C3AED');
                            ?>
                            <tr class="promo-row" 
                                data-status="<?= $cStat ?>" 
                                data-code="<?= htmlspecialchars(strtolower($p['code'])) ?>"
                                data-name="<?= htmlspecialchars(strtolower($p['name'] ?? '')) ?>"
                                data-desc="<?= htmlspecialchars(strtolower($p['description'] ?? '')) ?>">
                                
                                <!-- Promo Code & Details -->
                                <td data-label="Promo Code">
                                    <div class="promo-code-wrap">
                                        <span class="promo-code-badge"><?= htmlspecialchars($p['code']) ?></span>
                                        <?php if (!empty($p['name'])): ?>
                                            <span class="promo-name-text"><?= htmlspecialchars($p['name']) ?></span>
                                        <?php endif; ?>
                                        <?php if (!empty($p['description'])): ?>
                                            <span class="promo-desc-text"><?= htmlspecialchars($p['description']) ?></span>
                                        <?php endif; ?>
                                    </div>
                                </td>

                                <!-- Discount -->
                                <td data-label="Discount">
                                    <span class="discount-tag">
                                        <?= $p['discount_type'] === 'percentage' ? floatval($p['discount_value']).'% OFF' : '&#8369;'.number_format($p['discount_value'], 2).' OFF' ?>
                                    </span>
                                    <span class="discount-sub">
                                        <?= $p['discount_type'] === 'percentage' ? 'Percentage discount' : 'Fixed deduction' ?>
                                    </span>
                                </td>

                                <!-- Validity -->
                                <td data-label="Validity">
                                    <div class="validity-text">
                                        <?php 
                                            if ($p['start_date'] && $p['end_date']) {
                                                echo date('M j, Y', strtotime($p['start_date'])) . ' &rarr; ' . date('M j, Y', strtotime($p['end_date']));
                                            } elseif ($p['start_date']) {
                                                echo 'From ' . date('M j, Y', strtotime($p['start_date']));
                                            } elseif ($p['end_date']) {
                                                echo 'Until ' . date('M j, Y', strtotime($p['end_date']));
                                            } else {
                                                echo 'Ongoing / No Expiry';
                                            }
                                        ?>
                                    </div>
                                    <div class="validity-sub">
                                        <?php
                                            if ($cStat === 'active') echo 'Available for bookings';
                                             elseif ($cStat === 'scheduled') echo 'Starts ' . date('M j, Y', strtotime($p['start_date']));
                                            elseif ($cStat === 'expired') echo 'Window closed';
                                            else echo 'Temporarily deactivated';
                                        ?>
                                    </div>
                                </td>

                                <!-- Usage -->
                                <td data-label="Usage">
                                    <div class="usage-wrap">
                                        <div class="usage-bar-bg">
                                            <div class="usage-bar-fill" style="width: <?= $limit ? $pct : ($used > 0 ? 100 : 0) ?>%; background: <?= $barColor ?>;"></div>
                                        </div>
                                        <span class="usage-label">
                                            <?= $used ?> <?= $limit ? ' / ' . $limit : 'uses' ?>
                                        </span>
                                    </div>
                                </td>

                                <!-- Conditions -->
                                <td data-label="Conditions">
                                    <?php if (!empty($p['min_spend']) && $p['min_spend'] > 0): ?>
                                        <span class="condition-badge">Min. &#8369;<?= number_format($p['min_spend'], 2) ?></span>
                                    <?php else: ?>
                                        <span class="condition-badge">All room types &bull; No min.</span>
                                    <?php endif; ?>
                                </td>

                                <!-- Status (SCOPED CLASS PREVENTS TOP-RIGHT FLOATING BUG) -->
                                <td data-label="Status">
                                    <span class="promo-status-badge st-<?= $cStat ?>">
                                        <span class="dot"></span>
                                        <?= $cLabel ?>
                                    </span>
                                </td>

                                <!-- Actions -->
                                <td data-label="Actions" style="text-align: right;">
                                    <div class="dropdown">
                                        <button type="button" class="btn-action-trigger" onclick="toggleDropdown(this)">
                                            Actions
                                            <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="m6 9 6 6 6-6"/></svg>
                                        </button>
                                        <div class="dropdown-menu">
                                            <button type="button" class="dropdown-item" onclick='openEditModal(<?= json_encode($p) ?>)'>
                                                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"/><path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"/></svg>
                                                Edit Promo
                                            </button>
                                            <form method="POST" style="margin:0;">
                                                <input type="hidden" name="action" value="toggle">
                                                <input type="hidden" name="id" value="<?= $p['id'] ?>">
                                                <input type="hidden" name="current_status" value="<?= $p['status'] ?>">
                                                <button type="submit" class="dropdown-item">
                                                    <?php if ($p['status'] === 'active'): ?>
                                                        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><line x1="4.93" y1="4.93" x2="19.07" y2="19.07"/></svg>
                                                        Disable Promotion
                                                    <?php else: ?>
                                                        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/></svg>
                                                        Enable Promotion
                                                    <?php endif; ?>
                                                </button>
                                            </form>
                                            <div class="dropdown-divider"></div>
                                            <form method="POST" style="margin:0;" onsubmit="return confirm('Are you sure you want to delete promo <?= htmlspecialchars($p['code']) ?>?');">
                                                <input type="hidden" name="action" value="delete">
                                                <input type="hidden" name="id" value="<?= $p['id'] ?>">
                                                <button type="submit" class="dropdown-item danger">
                                                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="3 6 5 6 21 6"/><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/></svg>
                                                    Delete
                                                </button>
                                            </form>
                                        </div>
                                    </div>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                    <div class="promo-table-footer">
                        <span class="promo-footer-count">Showing <strong id="visiblePromoCount"><?= $totalCount ?></strong> of <?= $totalCount ?> promotions</span>
                        <span class="promo-footer-hint">Guests enter and apply an active promo code during online booking.</span>
                    </div>
                </div>

                <!-- Empty filter search result -->
                <div id="noFilterResults" style="display:none;" class="promo-empty">
                    <svg width="40" height="40" viewBox="0 0 24 24" fill="none" stroke="#94A3B8" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
                    <h3>No promotions match the selected filters.</h3>
                    <p>Try clearing your search keyword or switching to another filter status.</p>
                    <button type="button" class="btn-secondary" onclick="clearFilters()">Clear Filters</button>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<!-- Promo Code Create / Edit Modal -->
<div class="modal" id="promoModal">
    <div class="modal-content">
        <h2 class="modal-title" id="promoModalTitle">New Promo Code</h2>
        <form method="POST" id="promoForm">
            <input type="hidden" name="action" id="modalAction" value="create">
            <input type="hidden" name="id" id="modalId" value="">
            
            <!-- PROMOTION DETAILS -->
            <div class="form-section-title">Promotion Details</div>
            <div class="form-group">
                <label class="form-label">Promo Code *</label>
                <input type="text" name="code" id="modalCode" class="form-control" required placeholder="e.g. SUMMER2026" style="text-transform: uppercase; font-family: 'Outfit', 'Inter', monospace; letter-spacing: 0.8px;">
                <div class="form-hint">Guests will type this code during checkout.</div>
            </div>
            <div class="form-group">
                <label class="form-label">Promotion Name</label>
                <input type="text" name="name" id="modalName" class="form-control" placeholder="e.g. Summer Getaway Special">
            </div>
            <div class="form-group">
                <label class="form-label">Description</label>
                <textarea name="description" id="modalDesc" class="form-control" style="resize:vertical; min-height:60px;" placeholder="Optional notes or promo description..."></textarea>
            </div>

            <!-- DISCOUNT -->
            <div class="form-section-title">Discount</div>
            <div class="form-grid-2">
                <div class="form-group">
                    <label class="form-label">Discount Type *</label>
                    <select name="discount_type" id="modalType" class="form-control" required>
                        <option value="percentage">Percentage (%)</option>
                        <option value="fixed">Fixed Amount (₱)</option>
                    </select>
                </div>
                <div class="form-group">
                    <label class="form-label">Discount Value *</label>
                    <input type="number" name="discount_value" id="modalValue" class="form-control" required min="0.01" step="0.01" placeholder="e.g. 10 or 500">
                </div>
            </div>

            <!-- VALIDITY -->
            <div class="form-section-title">Validity Window</div>
            <div class="form-grid-2">
                <div class="form-group">
                    <label class="form-label">Start Date</label>
                    <input type="date" name="start_date" id="modalStart" class="form-control">
                    <div class="form-hint">Leave blank to activate immediately.</div>
                </div>
                <div class="form-group">
                    <label class="form-label">End Date</label>
                    <input type="date" name="end_date" id="modalEnd" class="form-control">
                    <div class="form-hint">Leave blank for no expiration.</div>
                </div>
            </div>

            <!-- CONDITIONS -->
            <div class="form-section-title">Conditions & Limits</div>
            <div class="form-grid-2">
                <div class="form-group">
                    <label class="form-label">Minimum Booking (₱)</label>
                    <input type="number" name="min_spend" id="modalMinSpend" class="form-control" min="0" step="0.01" placeholder="Optional min spend">
                </div>
                <div class="form-group">
                    <label class="form-label">Usage Limit</label>
                    <input type="number" name="usage_limit" id="modalLimit" class="form-control" min="1" placeholder="Unlimited if blank">
                </div>
            </div>

            <!-- STATUS -->
            <div class="form-section-title">Status</div>
            <div class="form-group">
                <label class="form-label">Promotion Status</label>
                <select name="status" id="modalStatus" class="form-control">
                    <option value="active">Active (Available when within dates)</option>
                    <option value="inactive">Disabled (Turned off manually)</option>
                </select>
            </div>
            
            <div class="modal-footer">
                <button type="button" class="btn-secondary" onclick="closePromoModal()">Cancel</button>
                <button type="submit" class="btn-primary" id="modalSubmitBtn">Save Promotion</button>
            </div>
        </form>
    </div>
</div>

<script>
// â”€â”€ Filter & Search Logic â”€â”€
const promoSearch = document.getElementById('promoSearch');
const promoRows = Array.from(document.querySelectorAll('.promo-row'));
const noFilterResults = document.getElementById('noFilterResults');
const promoTabs = document.querySelectorAll('.promo-tab');
let currentFilter = 'all';

function applyFilters() {
    const term = (promoSearch ? promoSearch.value.toLowerCase().trim() : '');
    let visibleCount = 0;

    promoRows.forEach(row => {
        const rowStatus = row.getAttribute('data-status');
        const code = row.getAttribute('data-code') || '';
        const name = row.getAttribute('data-name') || '';
        const desc = row.getAttribute('data-desc') || '';

        const matchesStatus = (currentFilter === 'all' || currentFilter === rowStatus);
        const matchesSearch = !term || code.includes(term) || name.includes(term) || desc.includes(term);

        if (matchesStatus && matchesSearch) {
            row.style.display = '';
            visibleCount++;
        } else {
            row.style.display = 'none';
        }
    });

    const countEl = document.getElementById('visiblePromoCount');
    if (countEl) {
        countEl.textContent = visibleCount;
    }

    if (noFilterResults) {
        noFilterResults.style.display = visibleCount === 0 ? 'block' : 'none';
    }
}

promoTabs.forEach(tab => {
    tab.addEventListener('click', () => {
        promoTabs.forEach(t => t.classList.remove('active'));
        tab.classList.add('active');
        currentFilter = tab.getAttribute('data-filter');
        applyFilters();
    });
});

if (promoSearch) {
    promoSearch.addEventListener('input', applyFilters);
}

function clearFilters() {
    if (promoSearch) promoSearch.value = '';
    currentFilter = 'all';
    promoTabs.forEach(t => {
        t.classList.toggle('active', t.getAttribute('data-filter') === 'all');
    });
    applyFilters();
}

// â”€â”€ Dropdowns â”€â”€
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

// â”€â”€ Modal Logic â”€â”€
const promoModal = document.getElementById('promoModal');

function openCreateModal() {
    document.getElementById('promoModalTitle').textContent = 'New Promo Code';
    document.getElementById('modalAction').value = 'create';
    document.getElementById('modalId').value = '';
    document.getElementById('promoForm').reset();
    document.getElementById('modalStatus').value = 'active';
    document.getElementById('modalSubmitBtn').textContent = 'Create Promo Code';
    promoModal.classList.add('active');
}

function openEditModal(promo) {
    document.getElementById('promoModalTitle').textContent = 'Edit Promotion';
    document.getElementById('modalAction').value = 'edit';
    document.getElementById('modalId').value = promo.id;
    document.getElementById('modalCode').value = promo.code;
    document.getElementById('modalName').value = promo.name || '';
    document.getElementById('modalDesc').value = promo.description || '';
    document.getElementById('modalType').value = promo.discount_type;
    document.getElementById('modalValue').value = promo.discount_value;
    document.getElementById('modalStart').value = promo.start_date || '';
    document.getElementById('modalEnd').value = promo.end_date || '';
    document.getElementById('modalMinSpend').value = promo.min_spend || '';
    document.getElementById('modalLimit').value = promo.usage_limit || '';
    document.getElementById('modalStatus').value = promo.status || 'active';
    document.getElementById('modalSubmitBtn').textContent = 'Save Changes';
    promoModal.classList.add('active');
}

function closePromoModal() {
    promoModal.classList.remove('active');
}

promoModal.addEventListener('click', (e) => {
    if (e.target === promoModal) closePromoModal();
});
</script>
</body>
</html>
