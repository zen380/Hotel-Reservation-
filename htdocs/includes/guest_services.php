<?php
// Guest requests reuse the existing catalog and request tables; no schema changes.
function guestServiceCatalog(PDO $pdo): array
{
    return $pdo->query("SELECT id, category, request_type, department, default_priority, estimated_response_mins, description FROM reserva_service_catalog WHERE is_active = 1 AND guest_visibility = 1 AND is_archived = 0 ORDER BY sort_order, id")->fetchAll(PDO::FETCH_ASSOC);
}

function submitGuestService(PDO $pdo, int $userId, int $reservationId, int $serviceId, string $priority, string $notes): int
{
    if (!in_array($priority, ['normal', 'urgent', 'emergency'], true)) {
        throw new InvalidArgumentException('Choose a valid priority.');
    }
    if (mb_strlen($notes) > 2000) {
        throw new InvalidArgumentException('Please keep request notes within 2,000 characters.');
    }
    $pdo->beginTransaction();
    try {
        // Serialize against staff checkout so a guest cannot request after checkout.
        $stmt = $pdo->prepare("SELECT res.status, r.room_number, u.name FROM reserva_reservations res JOIN reserva_rooms r ON r.id = res.room_id JOIN reserva_users u ON u.id = res.user_id WHERE res.id = ? AND res.user_id = ? FOR UPDATE");
        $stmt->execute([$reservationId, $userId]);
        $stay = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$stay || $stay['status'] !== 'checked_in') {
            throw new InvalidArgumentException('Service requests are available only for your checked-in stay. Please contact the hotel for other bookings.');
        }
        $stmt = $pdo->prepare("SELECT * FROM reserva_service_catalog WHERE id = ? AND is_active = 1 AND guest_visibility = 1 AND is_archived = 0 FOR UPDATE");
        $stmt->execute([$serviceId]);
        $service = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$service) {
            throw new InvalidArgumentException('That service is no longer available. Please choose another service.');
        }
        $estimate = match ($priority) {
            'urgent' => 10,
            'emergency' => 5,
            default => max(1, (int)$service['estimated_response_mins'])
        };
        $pdo->prepare("INSERT INTO reserva_guest_requests (reservation_id, user_id, department, category, request_type, title, description, priority, target_response_mins) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)")
            ->execute([$reservationId, $userId, $service['department'], $service['category'], $service['request_type'], $service['request_type'], $notes, $priority, $estimate]);
        $requestId = (int)$pdo->lastInsertId();
        $category = match ($service['department']) {
            'engineering' => 'maintenance',
            'housekeeping' => 'housekeeping',
            default => 'guest_request'
        };
        $pdo->prepare("INSERT INTO reserva_notifications (target_role, category, title, message, room_number, guest_name, priority, action_url, action_label, is_read, sent_at) VALUES ('admin', ?, ?, ?, ?, ?, ?, 'requests.php', 'View Details', 0, NOW())")
            ->execute([$category, $service['request_type'], $notes ?: 'Guest submitted ' . $service['request_type'] . ' request.', 'RM ' . $stay['room_number'], $stay['name'], $priority]);
        $pdo->commit();
        return $requestId;
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $error;
    }
}
