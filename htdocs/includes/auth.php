<?php
require_once __DIR__ . '/account_deletion.php';
if (session_status() === PHP_SESSION_NONE) {
    session_start([
        'use_strict_mode' => true,
        'cookie_httponly' => true,
        'cookie_samesite' => 'Lax',
        'cookie_secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
    ]);
}

// A password reset increments reserva_users.session_version. Each session remembers the
// version it started with; once they differ, that session is logged out.
function enforceSessionVersion($db) {
    if (empty($_SESSION['user_id']) || !$db) {
        return;
    }
    try {
        $stmt = $db->prepare("SELECT session_version, email FROM reserva_users WHERE id = ?");
        $stmt->execute([$_SESSION['user_id']]);
        $account = $stmt->fetch(PDO::FETCH_ASSOC);
    } catch (\Throwable $t) {
        return; // Column missing until migrations/20261008_password_resets.php runs
    }
    if (!$account || accountIsDeleted($account)) {
        $_SESSION = [];
        session_regenerate_id(true);
        return;
    }
    $current = $account['session_version'];
    $seen = $_SESSION['session_version'] ?? null;
    if (!is_array($seen) || (string)$seen['user'] !== (string)$_SESSION['user_id']) {
        $_SESSION['session_version'] = ['user' => $_SESSION['user_id'], 'version' => (int)$current];
    } elseif ($seen['version'] !== (int)$current) {
        $_SESSION = [];
        session_regenerate_id(true);
    }
}

if (isset($pdo)) {
    enforceSessionVersion($pdo);
}

function hydrateSessionUser($db = null) {
    if (empty($_SESSION['user_id'])) {
        return null;
    }
    if (!$db) {
        global $pdo;
        $db = $pdo ?? null;
    }
    if (!$db) {
        return null;
    }
    try {
        $stmt = $db->prepare("SELECT id, name, email, role, avatar, loyalty_points FROM reserva_users WHERE id = ?");
        $stmt->execute([$_SESSION['user_id']]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($user) {
            if (empty($_SESSION['name'])) {
                $_SESSION['name'] = $user['name'] ?: 'Guest';
            }
            if (!isset($_SESSION['email'])) {
                $_SESSION['email'] = $user['email'] ?? '';
            }
            if (empty($_SESSION['role'])) {
                $_SESSION['role'] = $user['role'] ?? 'user';
            }
            if (!isset($_SESSION['avatar'])) {
                $_SESSION['avatar'] = $user['avatar'] ?? '';
            }
            if (!isset($_SESSION['loyalty_points']) && isset($user['loyalty_points'])) {
                $_SESSION['loyalty_points'] = $user['loyalty_points'];
            }
            return $user;
        }
    } catch (\Throwable $t) {
        // Suppress DB query errors
    }
    return null;
}

// Auto-hydrate immediately if DB is available and session fields are missing
if (!empty($_SESSION['user_id']) && (empty($_SESSION['name']) || empty($_SESSION['role']))) {
    global $pdo;
    if (isset($pdo)) {
        hydrateSessionUser($pdo);
    }
}

function isLoggedIn() {
    if (isset($_SESSION['user_id'])) {
        if (empty($_SESSION['name']) || empty($_SESSION['role'])) {
            hydrateSessionUser();
        }
        return true;
    }
    return false;
}

function isAdmin() {
    return isset($_SESSION['role']) && $_SESSION['role'] === 'admin';
}

function getAvatarUrl($avatar, $base = '') {
    if (empty($avatar)) {
        return '';
    }
    if (preg_match('#^https?://#i', $avatar)) {
        return $avatar;
    }
    return $base . 'assets/uploads/' . ltrim(basename($avatar), '/');
}

function requireLogin() {
    if (!isLoggedIn()) {
        header('Location: ' . SITE_URL . '/login.php');
        exit;
    }
}

function requireAdmin() {
    global $pdo;
    $current = isLoggedIn() && isset($pdo) ? getCurrentUser($pdo) : null;
    if (!$current || $current['role'] !== 'admin') {
        header('Location: ' . SITE_URL . '/index.php');
        exit;
    }
}

// Administrators must not edit their identity through guest profile endpoints.
function redirectAdminProfileEdits($pdo) {
    $current = getCurrentUser($pdo);
    if ($current && $current['role'] === 'admin') {
        header('Location: ' . SITE_URL . '/admin/profile.php', true, 303);
        exit;
    }
}

function getCurrentUser($pdo) {
    if (!isLoggedIn()) return null;
    $stmt = $pdo->prepare("SELECT * FROM reserva_users WHERE id = ?");
    $stmt->execute([$_SESSION['user_id']]);
    $user = $stmt->fetch();
    if ($user) {
        if (empty($_SESSION['name'])) $_SESSION['name'] = $user['name'] ?: 'Guest';
        if (!isset($_SESSION['email'])) $_SESSION['email'] = $user['email'];
        if (empty($_SESSION['role'])) $_SESSION['role'] = $user['role'];
        if (!isset($_SESSION['avatar'])) $_SESSION['avatar'] = $user['avatar'] ?? '';
    }
    return $user;
}
?>
