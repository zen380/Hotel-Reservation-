<?php
// Keep only a validated room ID across authentication; never accept a redirect URL.
function bookingNavigationRoomId(mixed $value): int
{
    if (!is_string($value) && !is_int($value)) return 0;
    if (!preg_match('/^[1-9][0-9]*$/D', (string)$value)) return 0;
    return (int)(filter_var($value, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]) ?: 0);
}

function bookingRememberRoom(PDO $pdo, mixed $value): bool
{
    unset($_SESSION['booking_navigation']);
    $id = bookingNavigationRoomId($value);
    if (!$id) return false;
    $stmt = $pdo->prepare("SELECT id FROM reserva_rooms WHERE id=? AND status <> 'maintenance'");
    $stmt->execute([$id]);
    if (!$stmt->fetchColumn()) return false;
    $_SESSION['booking_navigation'] = ['room_id'=>$id, 'expires'=>time()+1800];
    return true;
}

function bookingAuthDestination(PDO $pdo, string $role, string $fallback = 'index.php'): string
{
    if (!in_array($fallback, ['index.php', 'index.php#rooms'], true)) $fallback = 'index.php';
    $selection = $_SESSION['booking_navigation'] ?? null;
    unset($_SESSION['booking_navigation']);
    if ($role === 'admin') return 'admin/dashboard.php';
    if (!is_array($selection) || (int)($selection['expires'] ?? 0) < time()) return $fallback;
    $id = bookingNavigationRoomId($selection['room_id'] ?? null);
    if (!$id) return $fallback;
    $stmt = $pdo->prepare("SELECT id FROM reserva_rooms WHERE id=? AND status <> 'maintenance'");
    $stmt->execute([$id]);
    return $stmt->fetchColumn() ? 'user/book.php?room_id=' . $id : 'index.php?booking_error=room_unavailable#rooms';
}
