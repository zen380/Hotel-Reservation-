<?php
/** Paid amenity requests are a separate, immutable quoted ledger.
 * All money is calculated in cents; existing room/discount/payment records stay intact.
 */
require_once __DIR__.'/stays.php';

function amenityBreakfast(): string { return 'Complimentary breakfast for 2 included per room'; }

function amenityReady(PDO $pdo): bool {
    try { $pdo->query('SELECT id FROM reserva_amenity_requests LIMIT 0'); return true; }
    catch (PDOException $e) { if (in_array($e->getCode(), ['42S02','42S22'], true)) return false; throw $e; }
}

/** Installs only the bundled paid-add-ons table, from the authorized setup action. */
function amenityInstall(PDO $pdo): void {
    if (amenityReady($pdo)) return;
    $path=__DIR__.'/../migrations/20261106_paid_amenities.sql';
    $sql=is_readable($path)?file_get_contents($path):false;
    if ($sql===false) throw new RuntimeException('Setup file missing. Upload the full update ZIP, then try again.');
    $sql=trim(preg_replace('/^--[^\r\n]*(?:\R|$)/m','',$sql));
    if (!preg_match('/\ACREATE TABLE IF NOT EXISTS reserva_amenity_requests\s*\([^;]+\)\s+ENGINE=InnoDB\s+DEFAULT CHARSET=utf8mb4;?\z/i',$sql)) {
        throw new RuntimeException('Setup file is invalid. Upload the full update ZIP, then try again.');
    }
    if ($pdo->exec($sql)===false || !amenityReady($pdo)) throw new RuntimeException('The add-ons table could not be created. Use the manual setup below.');
}

function amenityCatalog(PDO $pdo): array {
    return $pdo->query('SELECT * FROM reserva_addons WHERE is_available=1 AND price>0 AND (stock_quantity IS NULL OR stock_quantity=-1 OR stock_quantity>0) ORDER BY category,name')->fetchAll(PDO::FETCH_ASSOC);
}

function amenityQuantity($value): int {
    $q=(is_string($value)||is_int($value))?filter_var($value,FILTER_VALIDATE_INT):false;
    if ($q===false || $q<1 || $q>10) throw new InvalidArgumentException('Choose a whole quantity from 1 to 10.');
    return $q;
}

function amenityPeriods(array $addon, array $stay, bool $atBooking=false): int {
    $unit=strtolower(trim((string)($addon['price_unit']??'per item')));
    $recurring=str_contains($unit,'night') || $unit==='per day';
    if (!$recurring || ($stay['stay_type']??'overnight')==='short') return 1;
    if ($atBooking) return max(1,(int)$stay['nights']);
    // Daily items cover the remaining scheduled nights, never nights already elapsed.
    [, $end]=stayBounds($stay);
    return max(1,(int)round(($end->setTime(0,0)->getTimestamp()-stayNow()->setTime(0,0)->getTimestamp())/86400));
}

function amenityQuote(array $addon,array $stay,$quantity): array {
    $qty=amenityQuantity($quantity);
    $price=(int)round((float)$addon['price']*100);
    if (empty($addon['is_available']) || $price<=0) throw new InvalidArgumentException('This paid extra is not available. Ask the front desk to configure its price.');
    if (isset($addon['stock_quantity']) && (int)$addon['stock_quantity']!==-1 && (int)$addon['stock_quantity']<$qty) throw new InvalidArgumentException('There is not enough stock for that quantity.');
    $periods=amenityPeriods($addon,$stay);
    $subtotal=$price*$qty*$periods;
    $tax=in_array($stay['booking_type']??'online',['walkin','admin'],true)?0:(defined('TAX_RATE')?(float)TAX_RATE:12);
    $taxCents=(int)round($subtotal*$tax/100);
    return ['quantity'=>$qty,'periods'=>$periods,'unit_price'=>(float)($price/100),'subtotal'=>(float)($subtotal/100),'tax_rate'=>$tax,'tax_amount'=>(float)($taxCents/100),'total_amount'=>(float)(($subtotal+$taxCents)/100)];
}

function amenityPaid(PDO $pdo,int $id): float {
    $s=$pdo->prepare("SELECT COALESCE(SUM(amount),0) FROM reserva_payments WHERE reservation_id=? AND status='paid'");$s->execute([$id]);return (float)$s->fetchColumn();
}

/** Caller transaction must lock the room before the reservation, as booking/check-out do. */
function amenityLockStay(PDO $pdo,int $id): array {
    $s=$pdo->prepare('SELECT room_id FROM reserva_reservations WHERE id=?');$s->execute([$id]);$room=$s->fetchColumn();
    if (!$room) throw new InvalidArgumentException('Reservation not found.');
    $s=$pdo->prepare('SELECT id FROM reserva_rooms WHERE id=? FOR UPDATE');$s->execute([$room]);
    $s=$pdo->prepare('SELECT * FROM reserva_reservations WHERE id=? FOR UPDATE');$s->execute([$id]);$r=$s->fetch(PDO::FETCH_ASSOC);
    if (!$r) throw new InvalidArgumentException('Reservation not found.');
    return $r;
}

function amenityRequireCheckedIn(array $stay): void {
    if (($stay['status']??'')!=='checked_in' || !empty($stay['needs_review'])) throw new InvalidArgumentException('Paid extras can only be requested or accepted for a checked-in stay.');
}

function amenityNotify(PDO $pdo,array $stay,string $role,string $message): void {
    $s=$pdo->prepare('INSERT INTO reserva_notifications (user_id,target_role,reservation_id,message,type) VALUES (?,?,?,?,?)');
    // Reuse the legacy notification enum value; no notification-schema migration is needed.
    $s->execute([$role==='user'?$stay['user_id']:null,$role,$stay['id'],$message,'confirmation']);
}

/** Review price is required; stale/tampered totals never become surprise charges. */
function amenityRequest(PDO $pdo,int $user,int $rid,int $addonId,$qty,string $notes,string $token,int $expectedCents,?int $staffActor=null): int {
    if (!amenityReady($pdo)) throw new InvalidArgumentException('Paid extras are not installed yet. Please contact the front desk.');
    if (strlen($token)<24 || strlen($token)>128 || mb_strlen($notes)>2000) throw new InvalidArgumentException('Please reopen the request form and keep notes within 2,000 characters.');
    $qty=amenityQuantity($qty);$key=hash('sha256',($staffActor===null ? (string)$user : 'staff:'.$staffActor).':'.$token);
    // Direct charges check the retry key after locking the booking. Read committed
    // keeps that read current without locking gaps for unrelated new requests.
    if ($staffActor!==null) $pdo->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
    $pdo->beginTransaction();
    try {
        $r=amenityLockStay($pdo,$rid);
        if ($staffActor!==null) $user=(int)$r['user_id']; // Staff identity is supplied only by the authorized admin controller.
        if ((int)$r['user_id']!==$user) throw new InvalidArgumentException('That booking does not belong to your account.');
        $s=$pdo->prepare('SELECT * FROM reserva_amenity_requests WHERE request_key=?'.($staffActor!==null?' FOR UPDATE':''));
        $s->execute([$key]);$prior=$s->fetch(PDO::FETCH_ASSOC);
        if ($prior) {
            if ((int)$prior['reservation_id']!==$rid) throw new InvalidArgumentException('This request has already been submitted for another booking.');
            if ($staffActor!==null && ($prior['status']==='cancelled' || (int)$prior['addon_id']!==$addonId || (int)$prior['quantity']!==$qty || (int)round((float)$prior['total_amount']*100)!==$expectedCents)) {
                throw new InvalidArgumentException('This form was already used. Open the booking again to add another charge.');
            }
            $pdo->commit();return (int)$prior['id'];
        }
        amenityRequireCheckedIn($r);
        $s=$pdo->prepare('SELECT * FROM reserva_addons WHERE id=? FOR UPDATE');$s->execute([$addonId]);$a=$s->fetch(PDO::FETCH_ASSOC);
        if (!$a) throw new InvalidArgumentException('This item no longer exists. Choose another extra.');
        $q=amenityQuote($a,$r,$qty);
        if ((int)round($q['total_amount']*100)!==$expectedCents) throw new InvalidArgumentException('The price or remaining stay has changed. Review the updated total before submitting again.');
        $s=$pdo->prepare('INSERT INTO reserva_amenity_requests (reservation_id,user_id,addon_id,item_name,price_unit,quantity,periods,unit_price,subtotal,tax_amount,total_amount,notes,request_key) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)');
        $s->execute([$rid,$user,$addonId,$a['name'],$a['price_unit']??'per item',$qty,$q['periods'],$q['unit_price'],$q['subtotal'],$q['tax_amount'],$q['total_amount'],$notes,$key]);
        $id=(int)$pdo->lastInsertId();
        if ($staffActor!==null) {
            // Charge and ledger creation succeed or roll back together.
            amenityApplyCharge($pdo,$r,['id'=>$id,'addon_id'=>$addonId]+$q,$a,$staffActor);
            amenityNotify($pdo,$r,'user',$a['name'].' × '.$qty.' — PHP '.number_format($q['total_amount'],2).' added to your booking balance by the front desk.');
        } else {
            amenityNotify($pdo,$r,'admin','Paid extra requested: '.$a['name'].' × '.$qty.'. Review in Paid Amenities for booking #'.$rid.'.');
        }
        $pdo->commit();return $id;
    } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack();throw $e; }
}

function amenityRefreshPaymentStatus(PDO $pdo,array $stay): void {
    $paid=amenityPaid($pdo,(int)$stay['id']);$total=(float)$stay['total_amount'];
    $status=$paid+0.001>=$total?'paid':($paid>0?'partial':'pending');
    $pdo->prepare('UPDATE reserva_reservations SET payment_status=? WHERE id=?')->execute([$status,$stay['id']]);
}

/** Apply a reviewed charge within the existing room, stay and item locks. */
function amenityApplyCharge(PDO $pdo,array $stay,array $r,$a,int $actor): void {
    if (!$a || !$a['is_available'] || (isset($a['stock_quantity']) && (int)$a['stock_quantity']!==-1 && (int)$a['stock_quantity']<(int)$r['quantity'])) throw new InvalidArgumentException('This item is unavailable or has insufficient stock. Cancel the request or replenish stock.');
    $pdo->prepare('UPDATE reserva_addons SET stock_quantity=stock_quantity-? WHERE id=? AND stock_quantity IS NOT NULL AND stock_quantity<>-1')->execute([$r['quantity'],$r['addon_id']]);
    $pdo->prepare('UPDATE reserva_reservations SET total_amount=total_amount+? WHERE id=?')->execute([$r['total_amount'],$stay['id']]);
    $stay['total_amount']=(float)$stay['total_amount']+(float)$r['total_amount'];
    $pdo->prepare("UPDATE reserva_amenity_requests SET status='accepted',accepted_by=?,updated_by=?,accepted_at=NOW() WHERE id=?")->execute([$actor,$actor,$r['id']]);
    amenityRefreshPaymentStatus($pdo,$stay);
}

function amenityTransition(PDO $pdo,int $id,string $action,int $actor,?int $guest=null): void {
    if (!in_array($action,['accept','deliver','cancel'],true) || ($guest!==null && $action!=='cancel')) throw new InvalidArgumentException('Invalid amenity action.');
    $s=$pdo->prepare('SELECT reservation_id FROM reserva_amenity_requests WHERE id=?');$s->execute([$id]);$rid=(int)$s->fetchColumn();
    if (!$rid) throw new InvalidArgumentException('Amenity request not found.');
    $pdo->beginTransaction();
    try {
        $stay=amenityLockStay($pdo,$rid);
        if ($guest!==null && (int)$stay['user_id']!==$guest) throw new InvalidArgumentException('This request does not belong to your account.');
        $s=$pdo->prepare('SELECT * FROM reserva_amenity_requests WHERE id=? FOR UPDATE');$s->execute([$id]);$r=$s->fetch(PDO::FETCH_ASSOC);
        $next=['accept'=>'accepted','deliver'=>'delivered','cancel'=>'cancelled'][$action];
        if ($r['status']===$next) {$pdo->commit();return;}
        if ($action==='accept') {
            amenityRequireCheckedIn($stay);
            if ($r['status']!=='requested') throw new InvalidArgumentException('Only a requested item can be accepted.');
            $s=$pdo->prepare('SELECT * FROM reserva_addons WHERE id=? FOR UPDATE');$s->execute([$r['addon_id']]);$a=$s->fetch(PDO::FETCH_ASSOC);
            amenityApplyCharge($pdo,$stay,$r,$a,$actor);
        } elseif ($action==='deliver') {
            amenityRequireCheckedIn($stay);
            if ($r['status']!=='accepted') throw new InvalidArgumentException('Accept the item before marking it delivered.');
            $pdo->prepare("UPDATE reserva_amenity_requests SET status='delivered',updated_by=?,delivered_at=NOW() WHERE id=?")->execute([$actor,$id]);
        } else {
            if ($r['status']==='delivered' || ($guest!==null && $r['status']!=='requested')) throw new InvalidArgumentException('Only staff can review an accepted charge. Delivered items use the existing refund process.');
            if (!in_array($r['status'],['requested','accepted'],true)) throw new InvalidArgumentException('This request cannot be cancelled.');
            if ($r['status']==='accepted') {
                amenityRequireCheckedIn($stay);
                $newTotal=(float)$stay['total_amount']-(float)$r['total_amount'];
                if (amenityPaid($pdo,$rid)>$newTotal+0.001) throw new InvalidArgumentException('This charge has already been paid. Use the existing refund review process before removing it.');
                $pdo->prepare('UPDATE reserva_reservations SET total_amount=total_amount-? WHERE id=?')->execute([$r['total_amount'],$rid]);
                $pdo->prepare('UPDATE reserva_addons SET stock_quantity=stock_quantity+? WHERE id=? AND stock_quantity IS NOT NULL AND stock_quantity<>-1')->execute([$r['quantity'],$r['addon_id']]);
                $stay['total_amount']=$newTotal;amenityRefreshPaymentStatus($pdo,$stay);
            }
            $pdo->prepare("UPDATE reserva_amenity_requests SET status='cancelled',updated_by=?,cancelled_at=NOW() WHERE id=?")->execute([$actor,$id]);
        }
        if ($guest===null) amenityNotify($pdo,$stay,'user',$r['item_name'].' × '.$r['quantity'].' — '.$next.'. '.($next==='accepted'?'PHP '.number_format((float)$r['total_amount'],2).' added to your bill.':'View Manage Booking for details.'));
        $pdo->commit();
    } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack();throw $e; }
}

function amenityRecordPayment(PDO $pdo,int $rid,int $actor,string $amount,string $method,string $reference,string $token): void {
    if (!preg_match('/^\d{1,8}(?:\.\d{1,2})?$/',$amount) || (float)$amount<=0 || !in_array($method,['cash','card','front_desk'],true) || strlen($token)!==48) throw new InvalidArgumentException('Enter a valid payment amount and method.');
    if ($method!=='cash' && trim($reference)==='') throw new InvalidArgumentException('Enter the receipt or terminal reference for a non-cash payment.');
    if (mb_strlen($reference)>100) throw new InvalidArgumentException('Keep the payment reference within 100 characters.');
    $key='AMENITY-'.substr(hash('sha256',$actor.':'.$token),0,40);
    $pdo->beginTransaction();
    try {
        $stay=amenityLockStay($pdo,$rid);amenityRequireCheckedIn($stay);
        $s=$pdo->prepare('SELECT reservation_id FROM reserva_payments WHERE transaction_id=?');$s->execute([$key]);$prior=$s->fetchColumn();
        if ($prior!==false) {if ((int)$prior!==$rid) throw new InvalidArgumentException('Payment token belongs to another booking.');$pdo->commit();return;}
        $cents=(int)round((float)$amount*100);$balance=(int)round(((float)$stay['total_amount']-amenityPaid($pdo,$rid))*100);
        if ($cents>$balance) throw new InvalidArgumentException('Payment exceeds the current balance. Refresh before collecting payment.');
        $s=$pdo->prepare("INSERT INTO reserva_payments (reservation_id,amount,payment_method,status,transaction_id,invoice_id,paymongo_ref,payment_date) VALUES (?,?,?,'paid',?,?,?,NOW())");
        // Manual front-desk evidence never impersonates a verified PayMongo payment.
        $s->execute([$rid,$cents/100,$method,$key,'AM-'.date('Ymd').'-'.$rid,'STAFF-'.$actor.($reference!==''?':'.trim($reference):'')]);
        amenityRefreshPaymentStatus($pdo,$stay);
        amenityNotify($pdo,$stay,'user','Front desk recorded PHP '.number_format($cents/100,2).' against booking #'.$rid.'. View your updated receipt.');
        $pdo->commit();
    } catch (Throwable $e) {if ($pdo->inTransaction()) $pdo->rollBack();throw $e;}
}

function amenityRows(PDO $pdo,int $rid): array {
    if (!amenityReady($pdo)) return [];
    $s=$pdo->prepare('SELECT * FROM reserva_amenity_requests WHERE reservation_id=? ORDER BY id');$s->execute([$rid]);return $s->fetchAll(PDO::FETCH_ASSOC);
}
function amenityBilledRows(PDO $pdo,int $rid): array {
    $rows=[];
    foreach(amenityRows($pdo,$rid) as $r) if (in_array($r['status'],['accepted','delivered'],true)) $rows[]=['name'=>$r['item_name'].' (extra; '.$r['periods'].' charge period'.((int)$r['periods']===1?'':'s').')','quantity'=>$r['quantity'],'subtotal'=>$r['subtotal'],'tax_amount'=>$r['tax_amount'],'total_amount'=>$r['total_amount']];
    return $rows;
}

/** Called inside the existing room/reservation transaction before checkout. */
function amenityAssertCheckout(PDO $pdo,array $stay): void {
    $rows=amenityRows($pdo,(int)$stay['id']);if (!$rows) return;
    $billed=false;
    foreach ($rows as $r) if (in_array($r['status'],['requested','accepted'],true)) throw new InvalidArgumentException('Resolve pending paid extras: deliver accepted items or cancel unresolved requests before checkout.');
    foreach ($rows as $r) if ($r['status']==='delivered') $billed=true;
    if ($billed && amenityPaid($pdo,(int)$stay['id'])+0.001<(float)$stay['total_amount']) throw new InvalidArgumentException('Settle the remaining balance in Paid Amenities before checkout.');
}
