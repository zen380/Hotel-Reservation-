<?php
require_once __DIR__.'/amenities.php';
function amenityGuestHistory(PDO $pdo,int $user,string $csrf): void {
    if (!amenityReady($pdo)) return;
    $s=$pdo->prepare('SELECT a.*,rm.room_number FROM reserva_amenity_requests a JOIN reserva_reservations r ON r.id=a.reservation_id JOIN reserva_rooms rm ON rm.id=r.room_id WHERE r.user_id=? ORDER BY a.id DESC LIMIT 100');$s->execute([$user]);$rows=$s->fetchAll(PDO::FETCH_ASSOC);
    if (!$rows) return;
    $e=static fn($v)=>htmlspecialchars((string)$v,ENT_QUOTES,'UTF-8');
    echo '<h3>Paid extras</h3><p>Requested items are charged only after the hotel accepts them. Settle additional balances at the front desk.</p>';
    foreach ($rows as $r) {
        $charged=in_array($r['status'],['accepted','delivered'],true);
        echo '<article class="amenity-guest-row"><strong>'.$e($r['item_name']).' × '.(int)$r['quantity'].'</strong><p>Room '.$e($r['room_number']).' · RES-'.str_pad($r['reservation_id'],6,'0',STR_PAD_LEFT).' · '.$e(ucfirst($r['status'])).'</p><p>Total ₱'.number_format($r['total_amount'],2).' (includes tax ₱'.number_format($r['tax_amount'],2).') · '.($charged?'Added to your bill':'Not charged').'</p>';
        if ($r['status']==='requested') echo '<form method="post"><input type="hidden" name="amenity_csrf" value="'.$e($csrf).'"><input type="hidden" name="amenity_id" value="'.(int)$r['id'].'"><button type="submit" name="cancel_amenity" value="1" class="guest-button guest-button-secondary">Cancel extra request</button></form>';
        echo '</article>';
    }
}
