<?php
/** Shared stay quoting, inventory locking and immutable booking snapshots. No schema writes. */
function stayNow(): DateTimeImmutable { return new DateTimeImmutable('now', new DateTimeZone('Asia/Manila')); }

function stayReady(PDO $pdo): bool {
    static $ready;
    $ready ??= new WeakMap();
    if(isset($ready[$pdo]))return $ready[$pdo];
    try { $pdo->query('SELECT stay_type FROM reserva_reservations LIMIT 0'); return $ready[$pdo]=true; }
    catch (PDOException $e) { return $ready[$pdo]=false; }
}

function stayCleaning(PDO $pdo): int {
    $s = $pdo->prepare("SELECT setting_value FROM reserva_settings WHERE setting_key='cleaning_minutes'");
    $s->execute(); $v = $s->fetchColumn();
    return $v === false ? 30 : max(0, min(1440, (int)$v));
}

function stayPackages(PDO $pdo, ?string $type = null): array {
    if (!stayReady($pdo)) return [];
    $sql = 'SELECT p.id,p.name,p.duration_hours,r.room_type,r.price FROM reserva_stay_packages p JOIN reserva_stay_package_rates r ON r.package_id=p.id WHERE p.is_active=1 AND r.price>0';
    $params = [];
    if ($type !== null) { $sql .= ' AND r.room_type=?'; $params[]=$type; }
    $s=$pdo->prepare($sql.' ORDER BY p.duration_hours,p.name,r.room_type'); $s->execute($params);
    return $s->fetchAll(PDO::FETCH_ASSOC);
}

/** Admin-configured PHP/hour rates. No fallback converts old package prices. */
function stayHourlyRates(PDO $pdo): array {
    $s=$pdo->prepare('SELECT setting_value FROM reserva_settings WHERE setting_key=?');
    $s->execute(['short_stay_hourly_rates']);$stored=$s->fetchColumn();
    $config=is_string($stored)?json_decode($stored,true):null;
    if(!is_array($config)||($config['version']??null)!==1||!is_array($config['rates']??null))return [];
    $rates=[];
    foreach($config['rates'] as $type=>$value){
        if((is_string($type)||is_int($type))&&is_string($value)&&preg_match('/^\d{1,6}\.\d{2}$/',$value)&&(float)$value>0)$rates[$type]=$value;
    }
    return $rates;
}

function stayIsHourly(array $stay): bool {
    return ($stay['stay_type']??'overnight')==='short' && empty($stay['package_id']) && ($stay['package_name']??'')==='Hourly short stay';
}

function stayParse(string $value, string $format): DateTimeImmutable {
    $d=DateTimeImmutable::createFromFormat('!'.$format,$value,new DateTimeZone('Asia/Manila'));
    if (!$d || $d->format($format)!==$value) throw new RuntimeException('Select a valid stay date and time.');
    return $d;
}

function stayBounds(array $r): array {
    $start=$r['starts_at'] ?? null; $end=$r['ends_at'] ?? null;
    $start=$start ?: substr($r['check_in'],0,10).' '.(defined('CHECKIN_TIME')?CHECKIN_TIME:'14:00');
    $end=$end ?: substr($r['check_out'],0,10).' '.(defined('CHECKOUT_TIME')?CHECKOUT_TIME:'12:00');
    return [new DateTimeImmutable($start,new DateTimeZone('Asia/Manila')),new DateTimeImmutable($end,new DateTimeZone('Asia/Manila'))];
}

function stayLabel(array $r): string {
    if (($r['stay_type']??'overnight')==='short') return (int)$r['duration_hours'].' hour'.((int)$r['duration_hours']===1?'':'s');
    return max(1,(int)(new DateTimeImmutable(substr($r['check_in'],0,10)))->diff(new DateTimeImmutable(substr($r['check_out'],0,10)))->days).' night(s)';
}

function stayChargeDescription(array $stay,string $currency='₱'): string {
    if(stayIsHourly($stay))return stayLabel($stay).' × '.$currency.number_format((float)$stay['room_rate_snapshot'],2).' / hour';
    if(($stay['stay_type']??'overnight')==='short')return stayLabel($stay).' package';
    $nights=max(1,(int)(new DateTimeImmutable(substr($stay['check_in'],0,10)))->diff(new DateTimeImmutable(substr($stay['check_out'],0,10)))->days);
    return $nights.' night(s) × '.$currency.number_format((float)($stay['room_rate_snapshot']??$stay['price_per_night']??0),2);
}

function stayDate(array $r, bool $end=false): string { return stayBounds($r)[$end?1:0]->format('M j, Y · g:i A'); }
function stayRoomTotal(array $r): float {
    if (isset($r['room_subtotal_snapshot'])) return (float)$r['room_subtotal_snapshot'];
    return (float)($r['price_per_night']??0)*max(1,(int)(new DateTimeImmutable(substr($r['check_in'],0,10)))->diff(new DateTimeImmutable(substr($r['check_out'],0,10)))->days);
}

function staySummary(PDO $pdo, int $days=30): array {
    $to=stayNow()->modify('tomorrow')->setTime(0,0);$from=$to->modify('-'.max(1,$days).' days');
    return staySummaryRange($pdo,$from,$to);
}

/** Exclusive end boundary; null boundaries support open-ended report filters. */
function staySummaryRange(PDO $pdo, ?DateTimeImmutable $from, ?DateTimeImmutable $to, ?array $reservationIds=null): array {
    $empty=['bookings'=>0,'hours'=>0.0,'revenue'=>0.0];
    if(!stayReady($pdo) || $reservationIds===[] || ($from && $to && $from >= $to)) return $empty;
    $where=["stay_type='short'", "status IN ('confirmed','checked_in','completed','checked_out')", 'needs_review=0'];
    $params=[];
    if($to) { $where[]='starts_at<?';$params[]=$to->format('Y-m-d H:i:s'); }
    if($from) { $where[]="(ends_at>? OR status='checked_in' OR checked_out_at>?)";$params[]=$from->format('Y-m-d H:i:s');$params[]=$from->format('Y-m-d H:i:s'); }
    // Reports already apply their own dates and filters. Select matching IDs in
    // bounded batches so all records contribute, independently of preview size.
    $rows=[];
    $batches=$reservationIds===null?[null]:array_chunk(array_values(array_unique(array_map('intval',$reservationIds))),500);
    foreach($batches as $ids) {
        $clauses=$where;$bindings=$params;
        if($ids!==null) { $clauses[]='id IN ('.implode(',',array_fill(0,count($ids),'?')).')';$bindings=array_merge($bindings,$ids); }
        $statement=$pdo->prepare('SELECT * FROM reserva_reservations WHERE '.implode(' AND ',$clauses));
        $statement->execute($bindings);
        $rows=array_merge($rows,$statement->fetchAll(PDO::FETCH_ASSOC));
    }
    return staySummaryRows($rows,$from,$to);
}

function staySummaryRows(array $rows, ?DateTimeImmutable $from, ?DateTimeImmutable $to, ?DateTimeImmutable $now=null): array {
    $summary=['bookings'=>0,'hours'=>0.0,'revenue'=>0.0];
    $now ??= stayNow();
    foreach($rows as $r){
        [$a,$z]=stayBounds($r);$summary['bookings']++;
        if($r['status']!=='confirmed') {
            $actualStart=!empty($r['checked_in_at'])?new DateTimeImmutable($r['checked_in_at'],new DateTimeZone('Asia/Manila')):$a;
            $actualEnd=$r['status']==='checked_in'?$now:(!empty($r['checked_out_at'])?new DateTimeImmutable($r['checked_out_at'],new DateTimeZone('Asia/Manila')):$z);
            $summary['hours']+=max(0,min($actualEnd->getTimestamp(),$now->getTimestamp(),$to?$to->getTimestamp():PHP_INT_MAX)-max($actualStart->getTimestamp(),$from?$from->getTimestamp():PHP_INT_MIN))/3600;
        }
        $summary['revenue']+=(float)$r['total_amount'];
    }
    $summary['hours']=round($summary['hours'],2);return $summary;
}

/** Presentation used only by Insights pages; legacy dashboard panel is unchanged. */
function stayInsightsPanel(PDO $pdo, DateTimeImmutable $from, DateTimeImmutable $to): void {
    stayInsightsMarkup(staySummaryRange($pdo,$from,$to), $from->format('M j, Y').' – '.$to->modify('-1 day')->format('M j, Y'));
}

function stayInsightsMarkup(array $summary, string $dateLabel, bool $dynamic=false): void {
    $empty=$summary['bookings']===0 && (float)$summary['hours']===0.0 && (float)$summary['revenue']===0.0;
    ?>
    <section data-admin-enter class="insights-short-stays <?= $empty?'is-empty':'' ?>" aria-label="Short-stay activity" <?= $dynamic?'id="reportShortStays" hidden':'' ?>>
        <div class="short-stay-heading"><h2>Short-stay activity</h2><span data-short-period><?= htmlspecialchars($dateLabel) ?></span></div>
        <p class="short-stay-empty" data-short-empty <?= !$empty?'hidden':'' ?>>No short stays in this period</p>
        <dl class="short-stay-metrics">
            <div><dt>Bookings</dt><dd data-short-bookings><span data-admin-count="<?= (int)$summary['bookings'] ?>" data-admin-format="number" data-admin-decimals="0"><?= (int)$summary['bookings'] ?></span></dd></div>
            <div><dt>Occupied hours</dt><dd data-short-hours><span data-admin-count="<?= (float)$summary['hours'] ?>" data-admin-format="number" data-admin-decimals="1" data-admin-grouping="true"><?= number_format($summary['hours'],1) ?></span></dd></div>
            <div><dt>Booked revenue</dt><dd data-short-revenue><span data-admin-count="<?= (float)$summary['revenue'] ?>" data-admin-format="currency" data-admin-decimals="2" data-admin-prefix="₱" data-admin-grouping="true">₱<?= number_format($summary['revenue'],2) ?></span></dd></div>
        </dl>
        <p class="short-stay-note">Short stays are reported separately from overnight room nights.</p>
    </section>
    <?php
}

/** The summary window is independent of the number of chart samples. */
function stayInsightsRange(string $period, ?DateTimeImmutable $now=null): array {
    $today=($now??stayNow())->setTime(0,0);
    $to=$today->modify('+1 day');
    $months=match($period){'6months'=>6,'12months'=>12,default=>0};
    if($months) {
        $month=$today->modify('first day of this month')->modify('-'.$months.' months');
        $day=min((int)$today->format('j'),(int)$month->format('t'));
        return [$month->setDate((int)$month->format('Y'),(int)$month->format('n'),$day),$to];
    }
    $from=match($period) {
        'today'=>$today,
        '7days'=>$today->modify('-6 days'),
        '30days'=>$today->modify('-29 days'),
        default=>$today->modify('-29 days')
    };
    return [$from,$to];
}

function staySummaryPanel(PDO $pdo,int $days=30): void {
    $s=staySummary($pdo,$days);
    echo '<section class="dash-card" style="margin:16px 0" aria-label="Short-stay activity"><h2>Short stays · last '.max(1,$days).' days</h2><p>'.(int)$s['bookings'].' bookings · '.number_format($s['hours'],1).' occupied hours · PHP '.number_format($s['revenue'],2).' booked revenue</p><p>Short stays are reported separately from overnight room nights.</p></section>';
}

function stayQuote(PDO $pdo, array $room, array $input, bool $walkin=false): array {
    $type=$input['stay_type']??'overnight';
    if (!in_array($type,['overnight','short'],true)) throw new RuntimeException('Select a valid stay type.');
    if($type==='short'&&!$walkin)throw new RuntimeException('Short stays are available at the front desk only. Online bookings are overnight stays.');
    $now=stayNow();
    $date=$type==='short'?$now->format('Y-m-d'):(string)($input['check_in']??''); $day=stayParse($date,'Y-m-d');
    if ($day->format('Y-m-d')<$now->format('Y-m-d')) throw new RuntimeException('Check-in cannot be in the past.');
    $q=['stay_type'=>$type,'package_id'=>null,'package_name'=>null,'duration_hours'=>null,'cleaning_minutes'=>stayCleaning($pdo)];
    if ($type==='short') {
        if (!stayReady($pdo)) throw new RuntimeException('Short stays are not installed yet. Contact the front desk.');
        $rawHours=$input['duration_hours']??null;
        $hours=(is_string($rawHours)||is_int($rawHours))?filter_var($rawHours,FILTER_VALIDATE_INT):false;
        if($hours===false||$hours<1||$hours>24)throw new RuntimeException('Choose a whole-hour duration from 1 to 24 hours.');
        $rate=stayHourlyRates($pdo)[(string)$room['room_type']]??null;
        if($rate===null)throw new RuntimeException('No short-stay hourly rate is configured for this room type. Ask an admin to set it in Stay Policies.');
        $start=$now;$end=$start->modify('+'.$hours.' hours');
        $q+=['nights'=>1,'room_rate_snapshot'=>(float)$rate,'room_subtotal_snapshot'=>round((int)round((float)$rate*100)*$hours/100,2),'billing_basis'=>'hourly'];
        $q['package_name']='Hourly short stay';$q['duration_hours']=$hours;
    } else {
        $departure=stayParse((string)($input['check_out']??''),'Y-m-d');
        if ($departure<=$day) throw new RuntimeException('Check-out must be after check-in.');
        $start=new DateTimeImmutable($date.' '.(defined('CHECKIN_TIME')?CHECKIN_TIME:'14:00'),new DateTimeZone('Asia/Manila'));
        $end=new DateTimeImmutable($departure->format('Y-m-d').' '.(defined('CHECKOUT_TIME')?CHECKOUT_TIME:'12:00'),new DateTimeZone('Asia/Manila'));
        $q['nights']=(int)$day->diff($departure)->days; $q['room_rate_snapshot']=(float)$room['price_per_night'];
        $q['room_subtotal_snapshot']=round($q['room_rate_snapshot']*$q['nights'],2);
    }
    $q['starts_at']=$start->format('Y-m-d H:i:s'); $q['ends_at']=$end->format('Y-m-d H:i:s');
    $q['check_in']=$start->format('Y-m-d'); $q['check_out']=$end->format('Y-m-d'); $q['label']=stayLabel($q);
    return $q;
}

function stayLockRoom(PDO $pdo, int $id): array {
    if (!$pdo->inTransaction()) throw new LogicException('Room inventory requires a transaction.');
    $s=$pdo->prepare('SELECT * FROM reserva_rooms WHERE id=? FOR UPDATE');$s->execute([$id]);$r=$s->fetch(PDO::FETCH_ASSOC);
    if (!$r || ($r['status']??'')==='maintenance') throw new RuntimeException('This room is unavailable.');
    return $r;
}

function stayConflict(PDO $pdo,int $roomId,array $quote,int $exclude=0): ?int {
    [$start,$end]=stayBounds($quote);$newEnd=$end->modify('+'.(int)($quote['cleaning_minutes']??30).' minutes');$now=stayNow();
    $s=$pdo->prepare("SELECT r.*, (SELECT COALESCE(SUM(p.amount),0) FROM reserva_payments p WHERE p.reservation_id=r.id AND p.status='paid') AS stay_paid FROM reserva_reservations r WHERE r.room_id=? AND r.id<>? AND r.status IN ('pending','confirmed','checked_in','completed','checked_out')");
    $s->execute([$roomId,$exclude]);
    foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $r) {
        if (!empty($r['needs_review'])) continue;
        if ($r['status']==='pending' && (float)$r['stay_paid']<=0 && (empty($r['hold_expires_at']) || new DateTimeImmutable($r['hold_expires_at'],new DateTimeZone('Asia/Manila'))<=$now)) continue;
        [$a,$z]=stayBounds($r);
        if(!empty($r['checked_in_at'])) {
            $actual=new DateTimeImmutable($r['checked_in_at'],new DateTimeZone('Asia/Manila'));
            if($actual<$a)$a=$actual;
        }
        if (in_array($r['status'],['completed','checked_out'],true)) {
            if (empty($r['checked_out_at'])) continue;
            $z=new DateTimeImmutable($r['checked_out_at'],new DateTimeZone('Asia/Manila'));
        }
        $z=$z->modify('+'.(int)($r['cleaning_minutes']??30).' minutes');
        // An overdue guest still occupies the room until staff checks them out.
        if ($r['status']==='checked_in' && $z<$now) $z=$now->modify('+'.(int)($r['cleaning_minutes']??30).' minutes');
        if ($a<$newEnd && $z>$start) return (int)$r['id'];
    }
    return null;
}

function stayAssertAvailable(PDO $pdo,int $roomId,array $quote,int $exclude=0,bool $immediate=false): void {
    $room=stayLockRoom($pdo,$roomId);
    if ($immediate && ($room['housekeeping_status']??'clean')!=='clean') throw new RuntimeException('The room must be marked clean before check-in.');
    if($immediate) {
        $s=$pdo->prepare("SELECT id FROM reserva_reservations WHERE room_id=? AND id<>? AND status='checked_in' LIMIT 1");$s->execute([$roomId,$exclude]);
        if($s->fetchColumn())throw new RuntimeException('Another guest is still checked in to this room.');
        if(stayBounds($quote)[1]<=stayNow())throw new RuntimeException('The reserved checkout time has passed. Review the booking before check-in.');
        $quote['starts_at']=stayNow()->format('Y-m-d H:i:s');
    }
    if (stayConflict($pdo,$roomId,$quote,$exclude)!==null) throw new RuntimeException('This room is unavailable for that time, including its cleaning interval. Select another time or room.');
}

function staySave(PDO $pdo,int $id,array $q,bool $hold=false): void {
    if (!stayReady($pdo)) return;
    $s=$pdo->prepare('UPDATE reserva_reservations SET stay_type=?,starts_at=?,ends_at=?,package_id=?,package_name=?,duration_hours=?,room_rate_snapshot=?,room_subtotal_snapshot=?,cleaning_minutes=?,hold_expires_at=? WHERE id=?');
    $s->execute([$q['stay_type'],$q['starts_at'],$q['ends_at'],$q['package_id'],$q['package_name'],$q['duration_hours'],$q['room_rate_snapshot'],$q['room_subtotal_snapshot'],$q['cleaning_minutes'],$hold?stayNow()->modify('+15 minutes')->format('Y-m-d H:i:s'):null,$id]);
}

/** Quote the same add-on units, discounts and channel tax policy as checkout. */
function stayAmounts(PDO $pdo,array $q,array $input,bool $walkin=false): array {
    $base=(float)$q['room_subtotal_snapshot'];$discount=0.0;$addons=0.0;$type=$input['discount_type']??'none';
    $rates=['none'=>0,'senior'=>defined('SENIOR_DISCOUNT')?SENIOR_DISCOUNT:0.2,'pwd'=>defined('PWD_DISCOUNT')?PWD_DISCOUNT:0.2,'child'=>defined('CHILD_DISCOUNT')?CHILD_DISCOUNT:0.1];
    if($type==='promo' && !$walkin){$s=$pdo->prepare("SELECT discount_type,discount_value FROM reserva_promotions WHERE code=? AND status='active'");$s->execute([trim((string)($input['promo_code']??''))]);$promo=$s->fetch(PDO::FETCH_ASSOC);if($promo)$discount=$promo['discount_type']==='percentage'?$base*(float)$promo['discount_value']/100:min($base,(float)$promo['discount_value']);}
    else $discount=$base*($rates[$type]??0);
    foreach(array_unique(array_map('intval',(array)($input['addons']??[]))) as $id){
        $s=$pdo->prepare('SELECT * FROM reserva_addons WHERE id=? AND is_available=1');$s->execute([$id]);$a=$s->fetch(PDO::FETCH_ASSOC);if(!$a)throw new RuntimeException('An add-on is no longer available.');
        $qty=max(1,(int)($input['addon_qty'][$id]??1));if($walkin)$qty=min(10,$qty);
        if(isset($a['stock_quantity']) && (int)$a['stock_quantity']!==-1 && (int)$a['stock_quantity']<$qty)throw new RuntimeException('An add-on has insufficient stock.');
        $unit=strtolower($a['price_unit']??'per item');$perNight=str_contains($unit,'night')||$unit==='per day';
        $mult=$q['stay_type']==='short'?1:($perNight?$q['nights']:1);$addons+=(float)$a['price']*$qty*$mult;
    }
    $tax=$walkin?0:(defined('TAX_RATE')?(float)TAX_RATE:12);
    return ['discount_amount'=>round($discount,2),'addon_total'=>round($addons,2),'total_amount'=>round(($base-$discount+$addons)*(1+$tax/100),2)];
}

/** Called only after gateway verification. Same room lock order on every booking/payment path. */
function staySettlePayment(PDO $pdo,int $id,array $payment,float $amount,string $checkoutId): array {
    $s=$pdo->prepare('SELECT * FROM reserva_reservations WHERE id=?');$s->execute([$id]);$initial=$s->fetch(PDO::FETCH_ASSOC);
    if (!$initial) throw new RuntimeException('Reservation not found.');
    $pdo->beginTransaction();
    try {
        stayLockRoom($pdo,(int)$initial['room_id']);
        $s=$pdo->prepare('SELECT * FROM reserva_reservations WHERE id=? FOR UPDATE');$s->execute([$id]);$r=$s->fetch(PDO::FETCH_ASSOC);
        $expected=!empty($r['is_advance_booking'])?(float)$r['downpayment_amount']:(float)$r['total_amount'];
        if (abs($amount-$expected)>0.001 || $amount<=0) throw new RuntimeException('The payment does not match this reservation.');
        $s=$pdo->prepare('SELECT reservation_id FROM reserva_payments WHERE transaction_id=? LIMIT 1');$s->execute([$payment['id']]);$previous=$s->fetchColumn();
        if ($previous!==false) {
            if ((int)$previous!==$id) throw new RuntimeException('Payment is already assigned to a different reservation.');
            $pdo->commit();return ['new'=>false,'review'=>!empty($r['needs_review'])];
        }
        $s=$pdo->prepare('INSERT INTO reserva_stay_payment_events (payment_id,reservation_id) VALUES (?,?)');$s->execute([$payment['id'],$id]);
        $review=!in_array($r['status'],['pending','confirmed'],true) || stayBounds($r)[1]<=stayNow() || stayConflict($pdo,(int)$r['room_id'],$r,$id)!==null;
        $s=$pdo->prepare("INSERT INTO reserva_payments (reservation_id,amount,payment_method,status,transaction_id,invoice_id,paymongo_ref) VALUES (?,?,?,'paid',?,?,?)");
        $s->execute([$id,$amount,$payment['method'],$payment['id'],(defined('INV_PREFIX')?INV_PREFIX:'INV-').date('Ymd').'-'.$id,$checkoutId]);
        $s=$pdo->prepare("SELECT COALESCE(SUM(amount),0) FROM reserva_payments WHERE reservation_id=? AND status='paid'");$s->execute([$id]);$paid=(float)$s->fetchColumn();
        $s=$pdo->prepare("UPDATE reserva_reservations SET status=?,needs_review=?,hold_expires_at=NULL,payment_status=?,downpayment_status=CASE WHEN is_advance_booking=1 THEN 'paid' ELSE 'not_required' END WHERE id=?");
        $s->execute([$review?'pending':'confirmed',$review?1:0,$paid>=(float)$r['total_amount']?'paid':'partial',$id]);
        if (!empty($r['promo_code'])) $pdo->prepare('UPDATE reserva_promotions SET used_count=used_count+1 WHERE code=?')->execute([$r['promo_code']]);
        if ($review) $pdo->prepare("INSERT INTO reserva_notifications (target_role,reservation_id,message,type) VALUES ('admin',?,?,'system')")->execute([$id,"Payment received for reservation #$id. Its slot is unavailable or expired. Review and arrange a room or refund; do not charge again."]);
        $pdo->commit();return ['new'=>true,'review'=>$review];
    } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack();throw $e; }
}
