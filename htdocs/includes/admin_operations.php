<?php
/** Read-only admin inventory and metric contracts. Never changes booking history. */
require_once __DIR__.'/stays.php';

function adminActiveBookingSql(string $alias='r'): string {
    if(!preg_match('/^[a-zA-Z][a-zA-Z0-9_]*$/',$alias))throw new InvalidArgumentException('Invalid query alias.');
    return "($alias.status='checked_in' OR ($alias.status IN ('pending','confirmed') AND COALESCE($alias.needs_review,0)=0 AND $alias.ends_at>NOW()
        AND ($alias.status='confirmed' OR $alias.hold_expires_at>NOW() OR EXISTS(SELECT 1 FROM reserva_payments ap WHERE ap.reservation_id=$alias.id AND ap.status='paid'))))";
}

function adminBookingEligible(array $booking, DateTimeImmutable $now): bool {
    if (($booking['status'] ?? '') === 'checked_in') return true; // Physical occupancy survives an overdue checkout/review flag.
    if (!empty($booking['needs_review'])) return false;
    $status = $booking['status'] ?? '';
    if (in_array($status, ['completed','checked_out'], true)) return true;
    if (!in_array($status, ['confirmed','pending'], true)) return false;
    [, $end] = stayBounds($booking);
    if ($end <= $now) return false;
    if ($status === 'confirmed') return true;
    return (float)($booking['total_paid'] ?? 0) > 0 ||
        (!empty($booking['hold_expires_at']) && new DateTimeImmutable($booking['hold_expires_at'], $now->getTimezone()) > $now);
}

/** Pure classifier shared by counters, cards and the immediate-check-in selector. */
function adminClassifyRoom(array $room, array $bookings, DateTimeImmutable $now): array {
    $current = null; $next = null; $buffer = false;
    usort($bookings, fn($a,$b) => (($a['status']==='checked_in'?0:1) <=> ($b['status']==='checked_in'?0:1)) ?: ((int)$b['id'] <=> (int)$a['id']));
    foreach ($bookings as $booking) {
        if (!adminBookingEligible($booking, $now)) continue;
        [$start,$end] = stayBounds($booking);
        $status = $booking['status'];
        if ($status === 'checked_in') { $current ??= $booking; continue; }
        if (in_array($status,['completed','checked_out'],true)) {
            if (!empty($booking['checked_out_at'])) {
                $out = new DateTimeImmutable($booking['checked_out_at'], $now->getTimezone());
                if ($out <= $now && $out->modify('+'.max(0,(int)($booking['cleaning_minutes']??30)).' minutes') > $now) $buffer = true;
            }
            continue;
        }
        if ($start <= $now && $end > $now) $current ??= $booking;
        elseif ($start > $now && (!$next || $start < stayBounds($next)[0])) $next = $booking;
    }
    $hk = $room['housekeeping_status'] ?? 'clean';
    if (($current['status']??'') === 'checked_in') { $state='occupied'; $reason='Guest still checked in'; }
    elseif (($room['status']??'') === 'maintenance') { $state='maintenance'; $reason='Unavailable due to maintenance'; }
    elseif (in_array($hk,['used','dirty'],true)) { $state='used'; $reason='Awaiting housekeeping turnover'; }
    elseif ($hk === 'in_progress' || $buffer) { $state='cleaning'; $reason=$buffer?'Cleaning interval in progress':'Housekeeping in progress'; }
    elseif ($current) { $state='reserved'; $reason=$current['status']==='pending'?'Active reservation hold':'Reserved for this time'; }
    elseif ($hk !== 'clean') { $state='used'; $reason='Housekeeping condition needs review'; }
    else { $state='vacant'; $reason='Clean and available now'; }
    return ['state'=>$state,'available'=>$state==='vacant','occupied'=>$state==='occupied','reason'=>$reason,
        'reservation'=>$current,'next'=>$next,'overdue'=>$state==='occupied' && stayBounds($current)[1] < $now];
}

function adminRoomSnapshot(PDO $pdo, ?array $rooms=null, ?DateTimeImmutable $now=null): array {
    $now ??= stayNow();
    $rooms ??= $pdo->query('SELECT * FROM reserva_rooms ORDER BY room_number')->fetchAll(PDO::FETCH_ASSOC);
    $statement=$pdo->prepare("SELECT r.*, u.name AS guest_name, u.email, u.phone,
        (SELECT COALESCE(SUM(p.amount),0) FROM reserva_payments p WHERE p.reservation_id=r.id AND p.status='paid') AS total_paid
        FROM reserva_reservations r LEFT JOIN reserva_users u ON u.id=r.user_id
        WHERE r.status IN ('pending','confirmed','checked_in','completed','checked_out')
        AND (r.status NOT IN ('completed','checked_out') OR r.checked_out_at>=?)");
    $statement->execute([$now->modify('-1 day')->format('Y-m-d H:i:s')]);
    $byRoom=[];
    foreach($statement->fetchAll(PDO::FETCH_ASSOC) as $booking) $byRoom[(int)$booking['room_id']][]=$booking;
    $states=[]; $counts=array_fill_keys(['vacant','occupied','reserved','used','cleaning','maintenance'],0);
    foreach($rooms as $room) {
        $state=adminClassifyRoom($room,$byRoom[(int)$room['id']]??[],$now);
        $states[(int)$room['id']]=$state; $counts[$state['state']]++;
    }
    return ['rooms'=>$rooms,'states'=>$states,'counts'=>$counts,'total'=>count($rooms),'at'=>$now];
}

/** Overlay canonical reservation aliases without changing stored room status or gallery metadata. */
function adminApplyRoomSnapshot(array $rooms, array $snapshot): array {
    foreach($rooms as &$room) {
        $state=$snapshot['states'][(int)$room['id']]; $res=$state['reservation']; $next=$state['next'];
        $room['operational_state']=$state['state']; $room['operational_reason']=$state['reason'];
        $room['active_bookings']=($res?1:0)+($next?1:0);
        $room['current_res_status']=$room['res_status']=$res['status']??null;
        $room['current_res_id']=$room['reservation_id']=$res['id']??null;
        $room['current_guest_name']=$room['guest_name']=$res['guest_name']??null;
        foreach(['check_in','check_out','starts_at','ends_at','stay_type','duration_hours','checked_in_at','total_amount','total_paid','payment_status'] as $key) $room[$key]=$res[$key]??null;
        $room['current_check_in']=$res['check_in']??null; $room['current_check_out']=$res['check_out']??null;
        $room['current_total_amount']=$res['total_amount']??null;
        $room['next_guest_name']=$next['guest_name']??null; $room['next_check_in']=$next['check_in']??null; $room['next_check_out']=$next['check_out']??null;
    }
    unset($room); return $rooms;
}

function adminPeriodRange(string $period, ?DateTimeImmutable $now=null): array {
    $now ??= stayNow(); $to=$now->modify('tomorrow')->setTime(0,0);
    if(in_array($period,['6months','12months'],true)) $from=$now->modify('first day of this month')->setTime(0,0)->modify($period==='6months'?'-5 months':'-11 months');
    else $from=$to->modify('-'.(['today'=>1,'7days'=>7,'30days'=>30][$period]??30).' days');
    return [$from,$to];
}

/** Original contracted room revenue, excluding taxes/add-ons; no guessed historic room price. */
function adminRoomRevenue(array $row): float {
    if(isset($row['room_subtotal_snapshot'])) return max(0,(float)$row['room_subtotal_snapshot']-(float)($row['discount_amount']??0));
    return max(0,(float)($row['total_amount']??0)-(float)($row['tax_amount']??0)-(float)($row['addon_total']??0));
}

function adminBookingHealth(array $bookings, DateTimeImmutable $now): array {
    $booked=0.0; $collected=0.0; $overpaid=0.0; $roomRevenue=0.0; $nights=0; $stays=0;
    foreach($bookings as $row) {
        if(!empty($row['needs_review']) || !adminBookingEligible($row,$now) || $row['status']==='pending') continue;
        $amount=max(0,(float)$row['total_amount']); $paid=max(0,(float)($row['total_paid']??0));
        $booked+=$amount; $collected+=min($amount,$paid); $overpaid+=max(0,$paid-$amount);
        if(($row['stay_type']??'overnight')==='overnight' && in_array($row['status'],['checked_in','completed','checked_out'],true)) {
            $count=max(0,(int)(new DateTimeImmutable(substr($row['check_in'],0,10)))->diff(new DateTimeImmutable(substr($row['check_out'],0,10)))->days);
            if($count>0) { $roomRevenue+=adminRoomRevenue($row); $nights+=$count; $stays++; }
        }
    }
    return ['booked'=>$booked,'collected'=>$collected,'overpaid'=>$overpaid,'collection_rate'=>$booked>0?round(100*$collected/$booked,1):null,
        'adr'=>$nights>0?round($roomRevenue/$nights,2):0,'alos'=>$stays?round($nights/$stays,1):0];
}

/** Actual overnight room nights; forecast/confirmed bookings do not imply a guest checked in. */
function adminOccupancySeries(array $bookings, array $rooms, DateTimeImmutable $from, DateTimeImmutable $to, DateTimeImmutable $now): array {
    $days=[]; $occupied=[]; $typeByRoom=array_column($rooms,'room_type','id');
    for($date=$from;$date<$to;$date=$date->modify('+1 day')) $days[$date->format('Y-m-d')]=['occupied'=>0,'revenue'=>0.0,'by_type'=>[]];
    foreach($bookings as $row) {
        if(($row['stay_type']??'overnight')!=='overnight' || !in_array($row['status'],['checked_in','completed','checked_out'],true) || !adminBookingEligible($row,$now)) continue;
        if(!isset($typeByRoom[$row['room_id']])) continue; // Compare against the same configured inventory denominator.
        $scheduledStart=new DateTimeImmutable(substr($row['check_in'],0,10),$now->getTimezone());
        $scheduledEnd=new DateTimeImmutable(substr($row['check_out'],0,10),$now->getTimezone());
        $start=!empty($row['checked_in_at'])?new DateTimeImmutable(substr($row['checked_in_at'],0,10),$now->getTimezone()):$scheduledStart;
        $end=!empty($row['checked_out_at'])?new DateTimeImmutable(substr($row['checked_out_at'],0,10),$now->getTimezone()):$scheduledEnd;
        if($row['status']==='checked_in' && $end<=$now->setTime(0,0)) $end=$now->modify('tomorrow')->setTime(0,0);
        $nights=max(1,(int)$scheduledStart->diff($scheduledEnd)->days); $dailyRevenue=adminRoomRevenue($row)/$nights;
        $type=$typeByRoom[$row['room_id']]??'Other';
        foreach($days as $key=>&$day) {
            $date=new DateTimeImmutable($key,$now->getTimezone());
            if($date >= $start && $date < $end) $occupied[$key][$row['room_id']]=$type;
            // Extending physical occupancy never fabricates additional booked revenue.
            if($date >= $scheduledStart && $date < $scheduledEnd) $day['revenue']+=$dailyRevenue;
        }
        unset($day);
    }
    foreach($days as $key=>&$day) {
        $day['occupied']=count($occupied[$key]??[]);
        foreach($occupied[$key]??[] as $type) $day['by_type'][$type]=($day['by_type'][$type]??0)+1;
    }
    unset($day); return $days;
}

function adminMetricBookings(PDO $pdo): array {
    return $pdo->query("SELECT r.*, (SELECT COALESCE(SUM(p.amount),0) FROM reserva_payments p WHERE p.reservation_id=r.id AND p.status='paid') AS total_paid
        FROM reserva_reservations r WHERE r.status IN ('confirmed','checked_in','completed','checked_out')")->fetchAll(PDO::FETCH_ASSOC);
}
