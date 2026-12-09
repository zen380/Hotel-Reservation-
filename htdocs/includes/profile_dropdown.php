<?php
$initials = substr($_SESSION['name'] ?? 'U', 0, 2);
$role = isset($_SESSION['role']) && $_SESSION['role'] === 'admin' ? 'Administrator' : 'Guest';

$isRoot = !str_contains($_SERVER['SCRIPT_NAME'], '/admin/') && !str_contains($_SERVER['SCRIPT_NAME'], '/user/');
$logoutUrl = $isRoot ? 'logout.php' : '../logout.php';
$profileUrl = $isRoot ? 'user/profile.php' : 'profile.php';
$dashboardUrl = $isRoot ? 'user/dashboard.php' : 'dashboard.php';

// Loyalty tier from session or compute
$loyaltyTier = 'Explorer'; $loyaltyIcon = '🌱';
if (isset($_SESSION['loyalty_points'])) {
    $pts = intval($_SESSION['loyalty_points']);
    if ($pts >= 1000) { $loyaltyTier = 'Gold'; $loyaltyIcon = '👑'; }
    elseif ($pts >= 500) { $loyaltyTier = 'Silver'; $loyaltyIcon = '⭐'; }
    elseif ($pts >= 200) { $loyaltyTier = 'Bronze'; $loyaltyIcon = '🏅'; }
}
?>
<?php $profileAvatarUrl = !empty($_SESSION['avatar']) ? getAvatarUrl($_SESSION['avatar'], $isRoot ? '' : '../') : ''; ?>
<div class="profile-dropdown-wrapper" aria-expanded="false">
    <button class="profile-avatar-btn" aria-label="Account menu" onclick="if(window.innerWidth <= 991) { window.location.href='<?= $profileUrl ?>'; event.stopPropagation(); return false; }">
        <?php if (!empty($profileAvatarUrl)): ?>
            <img src="<?= htmlspecialchars($profileAvatarUrl) ?>" alt="Avatar" style="width:100%;height:100%;border-radius:50%;object-fit:cover;">
        <?php else: ?>
            <div class="avatar-circle"><?= htmlspecialchars(strtoupper($initials)) ?></div>
        <?php endif; ?>
    </button>
    <div class="profile-dropdown-menu">
        <!-- Profile Header Card -->
        <div class="dropdown-header" style="padding:18px 20px; gap:14px; display:flex; align-items:center;">
            <?php if (!empty($profileAvatarUrl)): ?>
                <div style="width:48px;height:48px;border-radius:50%;overflow:hidden;flex-shrink:0;box-shadow:0 2px 8px rgba(0,0,0,0.12);">
                    <img src="<?= htmlspecialchars($profileAvatarUrl) ?>" alt="Avatar" style="width:100%;height:100%;object-fit:cover;">
                </div>
            <?php else: ?>
                <div class="avatar-circle" style="width:48px;height:48px;font-size:18px;flex-shrink:0;"><?= htmlspecialchars(strtoupper($initials)) ?></div>
            <?php endif; ?>
            <div style="min-width:0; flex:1;">
                <div class="profile-name" style="font-size:15px; font-weight:700; white-space:nowrap; overflow:hidden; text-overflow:ellipsis;"><?= htmlspecialchars($_SESSION['name'] ?? 'User') ?></div>
                <div class="profile-role" style="font-size:12px; color:var(--text-muted); white-space:nowrap; overflow:hidden; text-overflow:ellipsis; margin-top:2px;"><?= htmlspecialchars($_SESSION['email'] ?? '') ?></div>
                <?php if (($_SESSION['role'] ?? '') === 'user'): ?>
                <div style="display:inline-flex;align-items:center;gap:4px;margin-top:6px;padding:3px 10px;border-radius:12px;background:rgba(200,169,81,0.12);color:#C8A951;font-size:11px;font-weight:700;border:1px solid rgba(200,169,81,0.25);">
                    <?= $loyaltyIcon ?> <?= $loyaltyTier ?>
                </div>
                <?php else: ?>
                <div style="display:inline-flex;align-items:center;gap:4px;margin-top:6px;padding:3px 10px;border-radius:12px;background:rgba(99,102,241,0.12);color:#6366F1;font-size:11px;font-weight:700;">
                    ⚙️ Administrator
                </div>
                <?php endif; ?>
            </div>
        </div>

        <div class="dropdown-divider" style="margin:4px 0;"></div>

        <!-- Menu Shortcuts -->
        <?php if (($_SESSION['role'] ?? '') === 'admin'): ?>
            <a href="<?= $isRoot ? 'admin/' : '' ?>profile.php" class="dropdown-item" style="text-decoration:none;color:inherit;padding:12px 20px;">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" width="18" height="18"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>
                <div>
                    <div style="font-weight:600; font-size:14px;">Profile & Settings</div>
                    <div style="font-size:11px; color:var(--text-muted); margin-top:1px;">Manage your account</div>
                </div>
            </a>
        <?php else: ?>
            <a href="<?= $profileUrl ?>" class="dropdown-item" style="text-decoration:none;color:inherit;padding:12px 20px;">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" width="18" height="18"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>
                <div>
                    <div style="font-weight:600; font-size:14px;">Profile & Settings</div>
                    <div style="font-size:11px; color:var(--text-muted); margin-top:1px;">Manage personal info & security</div>
                </div>
            </a>
        <?php endif; ?>

        <?php if (($_SESSION['role'] ?? '') === 'user'): ?>
        <a href="<?= $dashboardUrl ?>" class="dropdown-item" style="text-decoration:none;color:inherit;padding:12px 20px;">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" width="18" height="18"><path d="M4 19.5A2.5 2.5 0 0 1 6.5 17H20"/><path d="M6.5 2H20v20H6.5A2.5 2.5 0 0 1 4 19.5v-15A2.5 2.5 0 0 1 6.5 2z"/></svg>
            <div>
                <div style="font-weight:600; font-size:14px;">My Bookings</div>
                <div style="font-size:11px; color:var(--text-muted); margin-top:1px;">View stays & payment hub</div>
            </div>
        </a>
        <?php endif; ?>

        <div class="dropdown-divider" style="margin:4px 0;"></div>

        <!-- Theme Toggle with Selected Theme Indicator -->
        <div class="dropdown-item theme-row" onclick="event.stopPropagation()" style="padding:12px 20px; display:flex; align-items:center; justify-content:space-between;">
            <div style="display: flex; align-items: center; gap: 10px;">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" width="18" height="18"><circle cx="12" cy="12" r="5"/><line x1="12" y1="1" x2="12" y2="3"/><line x1="12" y1="21" x2="12" y2="23"/><line x1="4.22" y1="4.22" x2="5.64" y2="5.64"/><line x1="18.36" y1="18.36" x2="19.78" y2="19.78"/><line x1="1" y1="12" x2="3" y2="12"/><line x1="21" y1="12" x2="23" y2="12"/><line x1="4.22" y1="19.78" x2="5.64" y2="18.36"/><line x1="18.36" y1="5.64" x2="19.78" y2="4.22"/></svg>
                <div>
                    <div style="font-weight:600; font-size:14px;">Appearance</div>
                    <div style="font-size:11px; color:var(--text-muted); margin-top:1px;">Theme: <span id="currentThemeLabel" style="font-weight:700; color:var(--gp-gold, #C8A951);">Light</span></div>
                </div>
            </div>
            <label class="theme-switch">
                <input type="checkbox" id="themeToggle" class="theme-switch__checkbox" onchange="updateThemeLabelText(this)">
                <div class="theme-switch__container">
                    <div class="theme-switch__clouds"></div>
                    <div class="theme-switch__stars-container">
                        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 144 55" fill="none">
                            <path fill-rule="evenodd" clip-rule="evenodd" d="M135.831 3.00688C135.055 3.85027 134.111 4.29946 133 4.35447C134.111 4.40947 135.055 4.85867 135.831 5.71123C136.607 6.55462 136.996 7.56303 136.996 8.72727C136.996 7.95722 137.172 7.25134 137.525 6.59129C137.886 5.93124 138.372 5.39954 138.98 5.00535C139.598 4.60199 140.268 4.39114 141 4.35447C139.88 4.2903 138.936 3.85027 138.16 3.00688C137.384 2.16348 136.996 1.16425 136.996 0C136.996 1.16425 136.607 2.16348 135.831 3.00688ZM31 23.3545C32.1114 23.2995 33.0551 22.8503 33.8313 22.0069C34.6075 21.1635 34.9956 20.1642 34.9956 19C34.9956 20.1642 35.3837 21.1635 36.1599 22.0069C36.9361 22.8503 37.8798 23.2903 39 23.3545C38.2679 23.3911 37.5976 23.602 36.9802 24.0053C36.3716 24.3995 35.8864 24.9312 35.5248 25.5913C35.172 26.2513 34.9956 26.9572 34.9956 27.7273C34.9956 26.563 34.6075 25.5546 33.8313 24.7112C33.0551 23.8587 32.1114 23.4095 31 23.3545ZM0 36.3545C1.11136 36.2995 2.05513 35.8503 2.83131 35.0069C3.6075 34.1635 3.99559 33.1642 3.99559 32C3.99559 33.1642 4.38368 34.1635 5.15987 35.0069C5.93605 35.8503 6.87982 36.2903 8 36.3545C7.26792 36.3911 6.59757 36.602 5.98015 37.0053C5.37155 37.3995 4.88644 37.9312 4.52481 38.5913C4.172 39.2513 3.99559 39.9572 3.99559 40.7273C3.99559 39.563 3.6075 38.5546 2.83131 37.7112C2.05513 36.8587 1.11136 36.4095 0 36.3545ZM56.8313 24.0069C56.0551 24.8503 55.1114 25.2995 54 25.3545C55.1114 25.4095 56.0551 25.8587 56.8313 26.7112C57.6075 27.5546 57.9956 28.563 57.9956 29.7273C57.9956 28.9572 58.172 28.2513 58.5248 27.5913C58.8864 26.9312 59.3716 26.3995 59.9802 26.0053C60.5976 25.602 61.2679 25.3911 62 25.3545C60.8798 25.2903 59.9361 24.8503 59.1599 24.0069C58.3837 23.1635 57.9956 22.1642 57.9956 21C57.9956 22.1642 57.6075 23.1635 56.8313 24.0069ZM81 25.3545C82.1114 25.2995 83.0551 24.8503 83.8313 24.0069C84.6075 23.1635 84.9956 22.1642 84.9956 21C84.9956 22.1642 85.3837 23.1635 86.1599 24.0069C86.9361 24.8503 87.8798 25.2903 89 25.3545C88.2679 25.3911 87.5976 25.602 86.9802 26.0053C86.3716 26.3995 85.8864 26.9312 85.5248 27.5913C85.172 28.2513 84.9956 28.9572 84.9956 29.7273C84.9956 28.563 84.6075 27.5546 83.8313 26.7112C83.0551 25.8587 82.1114 25.4095 81 25.3545ZM136 36.3545C137.111 36.2995 138.055 35.8503 138.831 35.0069C139.607 34.1635 139.996 33.1642 139.996 32C139.996 33.1642 140.384 34.1635 141.16 35.0069C141.936 35.8503 142.88 36.2903 144 36.3545C143.268 36.3911 142.598 36.602 141.98 37.0053C141.372 37.3995 140.886 37.9312 140.525 38.5913C140.172 39.2513 139.996 39.9572 139.996 40.7273C139.996 39.563 139.607 38.5546 138.831 37.7112C138.055 36.8587 137.111 36.4095 136 36.3545ZM101.831 49.0069C101.055 49.8503 100.111 50.2995 99 50.3545C100.111 50.4095 101.055 50.8587 101.831 51.7112C102.607 52.5546 102.996 53.563 102.996 54.7273C102.996 53.9572 103.172 53.2513 103.525 52.5913C103.886 51.9312 104.372 51.3995 104.98 51.0053C105.598 50.602 106.268 50.3911 107 50.3545C105.88 50.2903 104.936 49.8503 104.16 49.0069C103.384 48.1635 102.996 47.1642 102.996 46C102.996 47.1642 102.607 48.1635 101.831 49.0069Z" fill="currentColor"></path>
                        </svg>
                    </div>
                    <div class="theme-switch__circle-container">
                        <div class="theme-switch__sun-moon-container">
                            <div class="theme-switch__moon">
                                <div class="theme-switch__spot"></div>
                                <div class="theme-switch__spot"></div>
                                <div class="theme-switch__spot"></div>
                            </div>
                        </div>
                    </div>
                </div>
            </label>
        </div>

        <div class="dropdown-divider" style="margin:4px 0;"></div>

        <!-- Log Out (Destructive action) -->
        <a href="<?= $logoutUrl ?>" class="dropdown-item text-danger" style="padding:12px 20px; color:#EF4444; font-weight:600; text-decoration:none;">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" width="18" height="18"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><polyline points="16 17 21 12 16 7"/><line x1="21" y1="12" x2="9" y2="12"/></svg>
            Log out
        </a>
    </div>
</div>

<script>
function updateThemeLabelText(checkbox) {
    const lbl = document.getElementById('currentThemeLabel');
    if (lbl) {
        lbl.textContent = checkbox.checked ? 'Dark' : 'Light';
    }
}
document.addEventListener('DOMContentLoaded', function() {
    const themeToggle = document.getElementById('themeToggle');
    const lbl = document.getElementById('currentThemeLabel');
    if (themeToggle && lbl) {
        const currentTheme = document.documentElement.getAttribute('data-theme') || (window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light');
        themeToggle.checked = (currentTheme === 'dark');
        lbl.textContent = themeToggle.checked ? 'Dark' : 'Light';
    }
});
</script>
