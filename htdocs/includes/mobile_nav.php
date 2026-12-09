<?php
// Only show bottom navigation for logged-in users
if (!isset($_SESSION['user_id'])) return;

$currentPage = basename($_SERVER['SCRIPT_NAME']);
$isRoot = !str_contains($_SERVER['SCRIPT_NAME'], '/admin/') && !str_contains($_SERVER['SCRIPT_NAME'], '/user/');
$prefix = $isRoot ? '' : '../';

$navItems = [
    [
        'label' => 'Home',
        'url' => $prefix . 'index.php',
        'icon' => '<path d="M3 9l9-7 9 7v11a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/>',
        'active' => ($currentPage === 'index.php')
    ],
    [
        'label' => 'Rooms',
        'url' => $prefix . 'index.php#rooms',
        'icon' => '<rect x="3" y="3" width="7" height="7"/><rect x="14" y="3" width="7" height="7"/><rect x="14" y="14" width="7" height="7"/><rect x="3" y="14" width="7" height="7"/>',
        'active' => false // Typically handled via JS scroll spy, but we leave it inactive by default
    ],
    [
        'label' => 'Bookings',
        'url' => ($isRoot ? 'user/' : '') . 'dashboard.php',
        'icon' => '<path d="M4 19.5A2.5 2.5 0 0 1 6.5 17H20"/><path d="M6.5 2H20v20H6.5A2.5 2.5 0 0 1 4 19.5v-15A2.5 2.5 0 0 1 6.5 2z"/>',
        'active' => ($currentPage === 'dashboard.php')
    ],
    [
        'label' => 'Alerts',
        'url' => '#',
        'onclick' => "document.getElementById('notifBtn').click(); return false;",
        'icon' => '<path d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9"/><path d="M13.73 21a2 2 0 0 1-3.46 0"/>',
        'active' => false
    ],
    [
        'label' => 'Account',
        'url' => ($isRoot ? 'user/' : '') . 'profile.php',
        'icon' => '<path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/>',
        'active' => ($currentPage === 'profile.php' || $currentPage === 'transactions.php')
    ]
];
?>
<nav class="gp-bottom-nav">
    <?php foreach ($navItems as $item): ?>
    <a href="<?= htmlspecialchars($item['url']) ?>" 
       class="gp-bnav-item <?= $item['active'] ? 'active' : '' ?>" 
       <?= isset($item['onclick']) ? 'onclick="'.htmlspecialchars($item['onclick']).'"' : '' ?>>
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><?= $item['icon'] ?></svg>
        <span><?= htmlspecialchars($item['label']) ?></span>
    </a>
    <?php endforeach; ?>
</nav>
