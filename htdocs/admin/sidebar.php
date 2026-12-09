<?php
// Badge counts
if (!isset($sidebarResCount)) {
    $sidebarResCount = $pdo->query("SELECT COUNT(*) FROM reserva_reservations WHERE status='pending' AND COALESCE(needs_review,0)=0 AND ends_at>NOW() AND (hold_expires_at>NOW() OR EXISTS(SELECT 1 FROM reserva_payments p WHERE p.reservation_id=reserva_reservations.id AND p.status='paid'))")->fetchColumn();
}
if (!isset($sidebarRefundCount)) {
    $sidebarRefundCount = $pdo->query("SELECT COUNT(*) FROM reserva_refunds WHERE status = 'pending'")->fetchColumn();
}
if (!isset($sidebarHkCount)) {
    $sidebarHkCount = $pdo->query("SELECT COUNT(*) FROM reserva_rooms WHERE housekeeping_status IN ('used', 'dirty')")->fetchColumn();
}
$currentPage = basename($_SERVER['PHP_SELF']);
if ($currentPage === 'settings.php') $currentPage = 'profile.php';
if ($currentPage === 'discount_verification.php') $currentPage = 'reservations.php';
$adminName = htmlspecialchars($_SESSION['name'] ?? 'Administrator');
$adminInitials = strtoupper(substr($_SESSION['name'] ?? 'A', 0, 2));
$adminRole = ($_SESSION['role'] ?? '') === 'admin' ? 'System Administrator' : 'Staff';
$adminAvatar = $_SESSION['avatar'] ?? '';
$adminThemeUser = getCurrentUser($pdo);
$adminTheme = in_array($adminThemeUser['theme_pref'] ?? '', ['light','dark','system'], true) ? $adminThemeUser['theme_pref'] : 'light';
require_once __DIR__ . '/../includes/admin_security.php';
require_once __DIR__ . '/../includes/amenities.php';
$adminCsrfToken = adminCsrf();
?>
<link rel="stylesheet" href="../assets/css/admin.css?v=11">
<link rel="stylesheet" href="../assets/css/admin-workspace.css?v=4">
<link rel="stylesheet" href="../assets/css/admin-undo.css?v=1">
<link rel="stylesheet" href="../assets/css/admin-motion.css?v=1">
<script src="../assets/js/admin-motion.js?v=1" defer></script>
<script>
document.body.classList.add('admin-refresh');
document.body.dataset.adminTheme = <?= json_encode($adminTheme) ?>;
document.body.dataset.adminCsrf = <?= json_encode($adminCsrfToken) ?>;
(function() {
    var savedTheme = <?= json_encode($adminTheme) ?>;
    try { savedTheme=localStorage.getItem('reserva_admin_theme')||savedTheme; } catch(e) {}
    if (savedTheme === 'system') {
        savedTheme = window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light';
    }
    document.documentElement.setAttribute('data-theme', savedTheme);
})();
</script>
<script src="../assets/js/admin.js?v=9" defer></script>


<script>
// Execute BEFORE page renders to prevent layout shift & uncollapsing flash
(function() {
    if (window.innerWidth >= 1200 && localStorage.getItem('sidebarCollapsed') === 'true') {
        document.documentElement.classList.add('sidebar-collapsed');
        if (document.body) {
            document.body.classList.add('sidebar-collapsed');
        } else {
            document.addEventListener('DOMContentLoaded', function() {
                document.body.classList.add('sidebar-collapsed');
            });
        }
    }
})();
</script>

<!-- MOBILE BAR (Hamburger on Left, Brand in Center, Notifications on Right for iPad & Phone view) -->
<div class="admin-mobile-bar">
    <button class="admin-menu-toggle" aria-label="Open admin navigation" aria-controls="adminSidebar" aria-expanded="false" onclick="document.body.classList.toggle('sidebar-open')">
        <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="3" y1="12" x2="21" y2="12"></line><line x1="3" y1="6" x2="21" y2="6"></line><line x1="3" y1="18" x2="21" y2="18"></line></svg>
    </button>
    <a href="dashboard.php" class="admin-mobile-brand">RESERVA</a>
    <div class="admin-mobile-notif-host" id="adminMobileNotifHost"></div>
</div>
<div class="sidebar-backdrop" onclick="document.body.classList.remove('sidebar-open')"></div>

<aside class="sidebar" id="adminSidebar">
    <!-- Brand Header -->
    <div class="sb-header">
        <a href="dashboard.php" class="sb-brand">
            <img src="../assets/img/logo.png" alt="RESERVA" class="sb-logo">
            <span class="sb-brand-text">RESERVA</span>
        </a>
        <button type="button" class="admin-drawer-close" aria-label="Close navigation">×</button>
        <button class="sb-collapse-btn" id="sidebarCollapseBtn" title="Collapse sidebar" aria-label="Collapse sidebar">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="3" y1="12" x2="21" y2="12"/><line x1="3" y1="6" x2="21" y2="6"/><line x1="3" y1="18" x2="21" y2="18"/></svg>
        </button>
    </div>

    <!-- Scrollable Navigation -->
    <nav class="sb-nav" id="sidebarNav">

        <!-- OVERVIEW -->
        <div class="sb-section">
            <div class="sb-section-label">Overview</div>
            <a href="dashboard.php" class="sb-link <?= $currentPage === 'dashboard.php' ? 'active' : '' ?>" data-tooltip="Dashboard">
                <span class="sb-icon">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/><rect x="14" y="14" width="7" height="7" rx="1"/></svg>
                </span>
                <span class="sb-text">Dashboard</span>
            </a>
            <a href="room_board.php" class="sb-link <?= $currentPage === 'room_board.php' ? 'active' : '' ?>" data-tooltip="Room Availability">
                <span class="sb-icon">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="18" rx="2" ry="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg>
                </span>
                <span class="sb-text">Room Availability</span>
            </a>
        </div>

        <!-- FRONT DESK -->
        <div class="sb-section">
            <div class="sb-section-label">Front Desk</div>
            <a href="reservations.php" class="sb-link <?= $currentPage === 'reservations.php' ? 'active' : '' ?>" data-tooltip="Reservations">
                <span class="sb-icon">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="16" y1="13" x2="8" y2="13"/><line x1="16" y1="17" x2="8" y2="17"/></svg>
                </span>
                <span class="sb-text">Reservations</span>
                <?php if($sidebarResCount > 0): ?><span class="sb-badge"><?= $sidebarResCount ?></span><?php endif; ?>
            </a>
            <a href="walkin.php" class="sb-link <?= $currentPage === 'walkin.php' ? 'active' : '' ?>" data-tooltip="Walk-in check-in">
                <span class="sb-icon">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M16 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="8.5" cy="7" r="4"/><line x1="20" y1="8" x2="20" y2="14"/><line x1="23" y1="11" x2="17" y2="11"/></svg>
                </span>
                <span class="sb-text">Walk-in check-in</span>
            </a>
            <a href="requests.php" class="sb-link <?= $currentPage === 'requests.php' ? 'active' : '' ?>" data-tooltip="Guest Requests">
                <span class="sb-icon">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9"/><path d="M13.73 21a2 2 0 0 1-3.46 0"/></svg>
                </span>
                <span class="sb-text">Guest Requests</span>
                <?php
                if (!isset($sidebarReqCount)) {
                    $sidebarReqCount = $pdo->query("SELECT COUNT(*) FROM reserva_guest_requests WHERE status = 'pending'")->fetchColumn();
                }
                if ($sidebarReqCount > 0): ?><span class="sb-badge" style="background:var(--accent); color:#fff;"><?= $sidebarReqCount ?></span><?php endif; ?>
            </a>
            <a href="amenities.php" class="sb-link <?= $currentPage === 'amenities.php' ? 'active' : '' ?>" data-tooltip="Paid Amenities">
                <span class="sb-icon"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M12 3v18M3 12h18"/></svg></span><span class="sb-text">Paid Amenities</span>
                <?php $amenityPending=amenityReady($pdo)?(int)$pdo->query("SELECT COUNT(*) FROM reserva_amenity_requests WHERE status='requested'")->fetchColumn():0; if($amenityPending): ?><span class="sb-badge"><?= $amenityPending ?></span><?php endif; ?>
            </a>
            <a href="refunds.php" class="sb-link <?= $currentPage === 'refunds.php' ? 'active' : '' ?>" data-tooltip="Refunds">
                <span class="sb-icon">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="23 4 23 10 17 10"/><path d="M20.49 15a9 9 0 1 1-2.12-9.36L23 10"/></svg>
                </span>
                <span class="sb-text">Refunds</span>
                <?php if($sidebarRefundCount > 0): ?><span class="sb-badge"><?= $sidebarRefundCount ?></span><?php endif; ?>
            </a>
        </div>

        <!-- OPERATIONS -->
        <div class="sb-section">
            <div class="sb-section-label">Operations</div>
            <a href="rooms.php" class="sb-link <?= $currentPage === 'rooms.php' ? 'active' : '' ?>" data-tooltip="Rooms">
                <span class="sb-icon">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M2 4v16"/><path d="M2 8h18a2 2 0 0 1 2 2v10"/><path d="M2 17h20"/><path d="M6 8v9"/></svg>
                </span>
                <span class="sb-text">Rooms</span>
            </a>
            <a href="housekeeping.php" class="sb-link <?= $currentPage === 'housekeeping.php' ? 'active' : '' ?>" data-tooltip="Housekeeping">
                <span class="sb-icon">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 3l1.91 5.81a2 2 0 0 0 1.28 1.28L21 12l-5.81 1.91a2 2 0 0 0-1.28 1.28L12 21l-1.91-5.81a2 2 0 0 0-1.28-1.28L3 12l5.81-1.91a2 2 0 0 0 1.28-1.28L12 3z"/><path d="M5 3l1 3 3 1-3 1-1 3-1-3-3-1 3-1 1-3z"/></svg>
                </span>
                <span class="sb-text">Housekeeping</span>
                <?php if($sidebarHkCount > 0): ?><span class="sb-badge sb-badge-warn"><?= $sidebarHkCount ?></span><?php endif; ?>
            </a>
            <a href="addons.php" class="sb-link <?= $currentPage === 'addons.php' ? 'active' : '' ?>" data-tooltip="Add-ons">
                <span class="sb-icon">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="16"/><line x1="8" y1="12" x2="16" y2="12"/></svg>
                </span>
                <span class="sb-text">Add-ons</span>
            </a>
            <a href="promotions.php" class="sb-link <?= $currentPage === 'promotions.php' ? 'active' : '' ?>" data-tooltip="Promotions">
                <span class="sb-icon">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M20.59 13.41l-7.17 7.17a2 2 0 0 1-2.83 0L2 12V2h10l8.59 8.59a2 2 0 0 1 0 2.82z"/><line x1="7" y1="7" x2="7.01" y2="7"/></svg>
                </span>
                <span class="sb-text">Promotions</span>
            </a>
        </div>

        <!-- INSIGHTS & REPORTS -->
        <div class="sb-section">
            <div class="sb-section-label">Insights & Reports</div>
            <a href="analytics.php" class="sb-link <?= $currentPage === 'analytics.php' ? 'active' : '' ?>" data-tooltip="Analytics">
                <span class="sb-icon">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="18" y1="20" x2="18" y2="10"/><line x1="12" y1="20" x2="12" y2="4"/><line x1="6" y1="20" x2="6" y2="14"/></svg>
                </span>
                <span class="sb-text">Analytics</span>
            </a>
            <a href="occupancy.php" class="sb-link <?= $currentPage === 'occupancy.php' ? 'active' : '' ?>" data-tooltip="Occupancy">
                <span class="sb-icon">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21.21 15.89A10 10 0 1 1 8 2.83"/><path d="M22 12A10 10 0 0 0 12 2v10z"/></svg>
                </span>
                <span class="sb-text">Occupancy</span>
            </a>
            <a href="reports.php" class="sb-link <?= $currentPage === 'reports.php' ? 'active' : '' ?>" data-tooltip="Reports">
                <span class="sb-icon">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="16" y1="13" x2="8" y2="13"/><line x1="16" y1="17" x2="8" y2="17"/><polyline points="10 9 9 9 8 9"/></svg>
                </span>
                <span class="sb-text">Reports</span>
            </a>
        </div>

        <!-- SYSTEM -->
        <div class="sb-section sb-section-system">
            <div class="sb-section-label">System</div>
            <a href="settings.php" class="sb-link <?= in_array($currentPage, ['settings.php', 'profile.php']) ? 'active' : '' ?>" data-tooltip="Settings">
                <span class="sb-icon">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 0 1 0 2.83 2 2 0 0 1-2.83 0l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-2 2 2 2 0 0 1-2-2v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 0 1-2.83 0 2 2 0 0 1 0-2.83l.06-.06A1.65 1.65 0 0 0 4.68 15a1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1-2-2 2 2 0 0 1 2-2h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 0 1 0-2.83 2 2 0 0 1 2.83 0l.06.06A1.65 1.65 0 0 0 9 4.68a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 2-2 2 2 0 0 1 2 2v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 0 1 2.83 0 2 2 0 0 1 0 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 2 2 2 2 0 0 1-2 2h-.09a1.65 1.65 0 0 0-1.51 1z"/></svg>
                </span>
                <span class="sb-text">Settings</span>
            </a>
            <a href="../index.php" target="_blank" class="sb-link" data-tooltip="View Website">
                <span class="sb-icon">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><line x1="2" y1="12" x2="22" y2="12"/><path d="M12 2a15.3 15.3 0 0 1 4 10 15.3 15.3 0 0 1-4 10 15.3 15.3 0 0 1-4-10 15.3 15.3 0 0 1 4-10z"/></svg>
                </span>
                <span class="sb-text">View Website</span>
            </a>
        </div>
    </nav>

    <!-- Admin Profile Widget -->
    <div class="sb-profile" id="sidebarProfile" style="display:flex; align-items:center; justify-content:space-between; gap:8px;">
        <div class="sb-profile-info" style="display:flex; align-items:center; gap:10px; flex:1; min-width:0;">
            <div class="sb-avatar" style="flex-shrink:0;">
                <?php if (!empty($adminAvatar)): ?>
                    <img src="../assets/uploads/<?= htmlspecialchars($adminAvatar) ?>" alt="Avatar">
                <?php else: ?>
                    <?= $adminInitials ?>
                <?php endif; ?>
            </div>
            <div class="sb-profile-details" style="min-width:0; overflow:hidden;">
                <div class="sb-profile-name" style="white-space:nowrap; overflow:hidden; text-overflow:ellipsis;"><?= $adminName ?></div>
                <div class="sb-profile-role" style="white-space:nowrap; overflow:hidden; text-overflow:ellipsis;"><?= $adminRole ?></div>
            </div>
        </div>
        <a href="../logout.php" class="sb-logout-icon-btn" data-tooltip="Logout" title="Logout" style="display:inline-flex; align-items:center; justify-content:center; width:34px; height:34px; border-radius:8px; color:#EF4444; background:rgba(239,68,68,0.1); transition:all 0.2s; text-decoration:none; flex-shrink:0;">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><polyline points="16 17 21 12 16 7"/><line x1="21" y1="12" x2="9" y2="12"/></svg>
        </a>
    </div>
</aside>

<script>
document.addEventListener("DOMContentLoaded", function() {
    const collapseBtn = document.getElementById('sidebarCollapseBtn');
    
    if (collapseBtn) {
        collapseBtn.addEventListener('click', function() {
            const isCollapsed = document.body.classList.toggle('sidebar-collapsed');
            document.documentElement.classList.toggle('sidebar-collapsed', isCollapsed);
            localStorage.setItem('sidebarCollapsed', isCollapsed ? 'true' : 'false');
        });
    }

    // Restore scroll position
    const nav = document.getElementById('sidebarNav');
    if (nav) {
        const scrollPos = sessionStorage.getItem('sidebarScrollPos');
        if (scrollPos) nav.scrollTop = parseInt(scrollPos, 10);
        nav.addEventListener('scroll', function() {
            sessionStorage.setItem('sidebarScrollPos', nav.scrollTop);
        });
    }

    // Adaptive Notification Bell Docking (Mobile Bar vs Desktop Header Actions)
    function dockNotificationCenter() {
        var notif = document.getElementById('notifWrapper');
        if (!notif) return;
        var mobileHost = document.getElementById('adminMobileNotifHost');
        var desktopHost = document.getElementById('adminDesktopNotifHost');
        if (!desktopHost) {
            desktopHost = document.querySelector('.dh-actions, .bh-actions, .ph-actions, .page-header-actions, .admin-page-actions');
        }
        
        if (window.innerWidth < 1200) {
            if (mobileHost && notif.parentElement !== mobileHost) {
                mobileHost.appendChild(notif);
            }
        } else {
            if (desktopHost && notif.parentElement !== desktopHost) {
                desktopHost.appendChild(notif);
            }
        }
    }
    dockNotificationCenter();
    window.addEventListener('resize', dockNotificationCenter);
});
</script>
