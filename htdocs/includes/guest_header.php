<?php
$guestRoot = !str_contains($_SERVER['SCRIPT_NAME'], '/user/');
$guestBase = $guestRoot ? '' : '../';
$guestAccount = $guestRoot ? 'user/' : '';

if (isLoggedIn() && (empty($_SESSION['name']) || empty($_SESSION['role']))) {
    hydrateSessionUser();
}
$guestInitials = mb_strtoupper(mb_substr(trim($_SESSION['name'] ?? 'Guest'), 0, 2));

$isGuestAdmin = (($_SESSION['role'] ?? '') === 'admin');
$guestAvatarUrl = !empty($_SESSION['avatar']) ? getAvatarUrl($_SESSION['avatar'], $guestBase) : '';
?>
<link rel="stylesheet" href="<?= $guestBase ?>assets/css/guest-ui.css?v=1">
<link rel="stylesheet" href="<?= $guestBase ?>assets/css/guest-glass.css?v=2">
<?php include __DIR__.'/guest_glass_filters.php'; ?>
<script src="<?= $guestBase ?>assets/js/guest-glass.js?v=1" defer></script>
<script src="<?= $guestBase ?>assets/js/guest-ui.js?v=1" defer></script>
<a class="guest-skip" href="#guest-main">Skip to content</a>
<header class="guest-header">
    <a class="guest-brand" href="<?= $guestBase ?>index.php" aria-label="RESERVA home">
        <img src="<?= $guestBase ?>assets/img/logo.png" alt="" width="36" height="36">
        <span class="guest-brand-name"><?= htmlspecialchars(HOTEL_NAME) ?></span>
    </a>
    <nav class="guest-destinations" aria-label="Hotel">
        <a href="<?= $guestBase ?>index.php#rooms">Rooms</a>
        <a href="<?= $guestBase ?>index.php#amenities">Features</a>
        <details class="guest-explore">
            <summary>Explore</summary>
            <div class="guest-explore-panel">
                <a href="<?= $guestBase ?>index.php#reviews">Reviews</a>
                <a href="<?= $guestBase ?>index.php#about">About Us</a>
                <a href="<?= $guestBase ?>index.php#faq">FAQ</a>
                <a href="<?= $guestBase ?>index.php#contact">Contact Us</a>
            </div>
        </details>
        <a href="<?= $guestAccount ?>dashboard.php">My Bookings</a>
    </nav>
    <div class="guest-header-actions">
        <a class="guest-tour-link" id="startTourBtn" data-start-tour href="<?= $guestBase ?>?tour=1" aria-label="Take a Tour" title="Take a Tour">
            <span class="guest-tour-label-full" aria-hidden="true">Take a Tour</span>
            <span class="guest-tour-label-short" aria-hidden="true">Tour</span>
        </a>
        <?php if (isLoggedIn()): ?>
            <?php include __DIR__ . '/notifications_dropdown.php'; ?>
            <details class="guest-menu guest-menu-authenticated">
                <summary aria-label="Open navigation and account menu">
                    <span class="guest-account-avatar" aria-hidden="true">
                        <?php if (!empty($guestAvatarUrl)): ?>
                            <img src="<?= htmlspecialchars($guestAvatarUrl) ?>" alt="" onerror="this.hidden=true"><span class="guest-avatar-fallback"><?= htmlspecialchars($guestInitials ?: 'G') ?></span>
                        <?php else: ?>
                            <?= htmlspecialchars($guestInitials ?: 'G') ?>
                        <?php endif; ?>
                    </span>
                </summary>
                <nav class="guest-menu-panel" aria-label="Guest account and navigation">
                    <!-- User Profile Card -->
                    <div class="gmp-user-card">
                        <div class="gmp-user-avatar">
                            <?php if (!empty($guestAvatarUrl)): ?>
                                <img src="<?= htmlspecialchars($guestAvatarUrl) ?>" alt="" onerror="this.hidden=true"><span class="guest-avatar-fallback"><?= htmlspecialchars($guestInitials ?: 'G') ?></span>
                            <?php else: ?>
                                <span><?= htmlspecialchars($guestInitials ?: 'G') ?></span>
                            <?php endif; ?>
                        </div>
                        <div class="gmp-user-info">
                            <div class="gmp-user-name" title="<?= htmlspecialchars($_SESSION['name'] ?? 'Guest') ?>"><?= htmlspecialchars($_SESSION['name'] ?? 'Guest') ?></div>
                            <?php if (!empty($_SESSION['email'])): ?>
                                <div class="gmp-user-email" title="<?= htmlspecialchars($_SESSION['email']) ?>"><?= htmlspecialchars($_SESSION['email']) ?></div>
                            <?php endif; ?>
                            <?php if ($isGuestAdmin): ?>
                            <div class="gmp-badge-wrap">
                                    <span class="gmp-badge gmp-badge-admin">
                                        <svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/></svg>
                                        Administrator
                                    </span>
                            </div>
                            <?php endif; ?>
                        </div>
                    </div>

                    <div class="gmp-divider"></div>

                    <a class="gmp-item guest-mobile-tour" data-start-tour href="<?= $guestBase ?>?tour=1">Take a tour</a>

                    <!-- Navigation Items -->
                    <div class="gmp-nav-group">
                        <?php if ($isGuestAdmin): ?>
                            <a href="<?= $guestBase ?>admin/dashboard.php" class="gmp-item gmp-item-admin">
                                <span class="gmp-item-icon">
                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                        <rect x="3" y="3" width="7" height="7" rx="1"></rect>
                                        <rect x="14" y="3" width="7" height="7" rx="1"></rect>
                                        <rect x="3" y="14" width="7" height="7" rx="1"></rect>
                                        <rect x="14" y="14" width="7" height="7" rx="1"></rect>
                                    </svg>
                                </span>
                                <span class="gmp-item-label">Admin Dashboard</span>
                                <span class="gmp-tag-pill">Staff</span>
                            </a>
                        <?php endif; ?>

                        <a href="<?= $guestAccount ?>dashboard.php" class="gmp-item">
                            <span class="gmp-item-icon">
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                    <path d="M3 9l9-7 9 7v11a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"></path>
                                    <polyline points="9 22 9 12 15 12 15 22"></polyline>
                                </svg>
                            </span>
                            <span class="gmp-item-label">Guest Hub</span>
                        </a>

                        <a href="<?= $guestAccount ?>dashboard.php#my-bookings" class="gmp-item">
                            <span class="gmp-item-icon">
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                    <rect x="3" y="4" width="18" height="18" rx="2" ry="2"></rect>
                                    <line x1="16" y1="2" x2="16" y2="6"></line>
                                    <line x1="8" y1="2" x2="8" y2="6"></line>
                                    <line x1="3" y1="10" x2="21" y2="10"></line>
                                </svg>
                            </span>
                            <span class="gmp-item-label">My Bookings</span>
                        </a>

                        <a href="<?= $guestAccount ?>dashboard.php#guest-services" class="gmp-item">
                            <span class="gmp-item-icon">
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                    <path d="M18 8.5V6a2 2 0 0 0-2-2H8a2 2 0 0 0-2 2v2.5"></path>
                                    <path d="M3 17h18"></path>
                                    <path d="M4 17a8 8 0 0 1 16 0"></path>
                                    <circle cx="12" cy="4" r="1.5"></circle>
                                </svg>
                            </span>
                            <span class="gmp-item-label">Guest Requests</span>
                        </a>

                        <a href="<?= $guestAccount ?>transactions.php" class="gmp-item">
                            <span class="gmp-item-icon">
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                    <rect x="2" y="5" width="20" height="14" rx="2"></rect>
                                    <line x1="2" y1="10" x2="22" y2="10"></line>
                                </svg>
                            </span>
                            <span class="gmp-item-label">Transaction History</span>
                        </a>

                        <a href="<?= $guestAccount ?>profile.php" class="gmp-item">
                            <span class="gmp-item-icon">
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                    <path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"></path>
                                    <circle cx="12" cy="7" r="4"></circle>
                                </svg>
                            </span>
                            <span class="gmp-item-label">Profile &amp; Settings</span>
                        </a>

                        <a href="<?= $guestBase ?>index.php#rooms" class="gmp-item">
                            <span class="gmp-item-icon">
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                    <path d="M2 4v16"></path>
                                    <path d="M2 8h18a2 2 0 0 1 2 2v10"></path>
                                    <path d="M2 17h20"></path>
                                    <path d="M6 8v9"></path>
                                </svg>
                            </span>
                            <span class="gmp-item-label">Book a Stay</span>
                        </a>

                        <a data-start-tour href="<?= $guestBase ?>?tour=1" class="gmp-item">
                            <span class="gmp-item-icon">
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                    <circle cx="12" cy="12" r="10"></circle>
                                    <polygon points="16.24 7.76 14.12 14.12 7.76 16.24 9.88 9.88 16.24 7.76"></polygon>
                                </svg>
                            </span>
                            <span class="gmp-item-label">Take a Tour</span>
                        </a>
                    </div>

                    <div class="guest-menu-hotel">
                        <div class="gmp-hotel-title">Hotel Directory</div>
                        <div class="gmp-hotel-grid">
                            <a href="<?= $guestBase ?>index.php#rooms">Rooms</a>
                            <a href="<?= $guestBase ?>index.php#amenities">Features</a>
                            <a href="<?= $guestBase ?>index.php#reviews">Reviews</a>
                            <a href="<?= $guestBase ?>index.php#about">About Us</a>
                            <a href="<?= $guestBase ?>index.php#faq">FAQ</a>
                            <a href="<?= $guestBase ?>index.php#contact">Contact Us</a>
                        </div>
                    </div>

                    <div class="gmp-divider"></div>

                    <!-- Theme Toggle Switch -->
                    <div class="gmp-theme-row">
                        <div class="gmp-theme-info">
                            <span class="gmp-item-icon">
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                    <path d="M21 12.79A9 9 0 1 1 11.21 3 7 7 0 0 0 21 12.79z"></path>
                                </svg>
                            </span>
                            <span class="gmp-theme-label">Dark Appearance</span>
                        </div>
                        <label class="gmp-switch" for="themeToggle">
                            <input id="themeToggle" type="checkbox" class="gmp-switch-input">
                            <span class="gmp-switch-slider"></span>
                        </label>
                    </div>

                    <div class="gmp-divider"></div>

                    <!-- Sign Out -->
                    <a href="<?= $guestBase ?>logout.php" class="gmp-item gmp-logout-item">
                        <span class="gmp-item-icon">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                <path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"></path>
                                <polyline points="16 17 21 12 16 7"></polyline>
                                <line x1="21" y1="12" x2="9" y2="12"></line>
                            </svg>
                        </span>
                        <span class="gmp-item-label">Sign out</span>
                    </a>
                </nav>
            </details>
        <?php else: ?>
            <a class="guest-bookings-link" href="<?= $guestBase ?>login.php">Login</a>
        <?php endif; ?>
    </div>
</header>
