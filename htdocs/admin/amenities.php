<?php
require_once '../config/db.php';
require_once '../includes/auth.php';
require_once '../includes/admin_security.php';
require_once '../includes/amenities.php';
requireLogin();requireAdmin();
$ready=amenityReady($pdo);$error='';$rid=max(0,(int)($_POST['reservation_id']??$_GET['reservation_id']??0));
$_SESSION['amenity_payment_tokens']??=[];
if ($_SERVER['REQUEST_METHOD']==='POST') {
    try {
        adminCheckCsrf($_POST);
        $action=(string)($_POST['amenity_action']??'');
        if ($action==='setup') {
            try { amenityInstall($pdo); }
            catch (PDOException $e) {
                error_log('Paid amenities setup: '.$e->getMessage());
                throw new RuntimeException('This connection could not create the add-ons table. Use the phpMyAdmin setup below.');
            }
            $_SESSION['amenity_notice']='Paid add-ons are ready.';
            header('Location: amenities.php'.($rid?'?reservation_id='.$rid:''),true,303);exit;
        }
        if (!$ready) throw new InvalidArgumentException('Set up paid add-ons before adding a charge.');
        $actor=(int)$_SESSION['user_id'];
        if ($action==='charge') {
            amenityRequest($pdo,0,$rid,(int)($_POST['addon_id']??0),$_POST['quantity']??1,trim((string)($_POST['notes']??'')),(string)($_POST['request_token']??''),(int)($_POST['quoted_cents']??-1),$actor);
            $message='Add-on charged to the booking. Record payment separately when you receive it.';
        } elseif ($action==='add') {
            $s=$pdo->prepare('SELECT user_id FROM reserva_reservations WHERE id=?');$s->execute([$rid]);$owner=(int)$s->fetchColumn();
            $id=amenityRequest($pdo,$owner,$rid,(int)($_POST['addon_id']??0),$_POST['quantity']??1,trim((string)($_POST['notes']??'')),(string)($_POST['request_token']??''),(int)($_POST['quoted_cents']??-1));
            // Staff adds enter the same review queue, so pricing is reviewed before acceptance.
            $message='Extra added to the request list. Review the price, then accept it to charge the guest.';
        } elseif ($action==='payment') {
            $token=(string)($_POST['payment_token']??'');
            if (!isset($_SESSION['amenity_payment_tokens'][$token])) throw new InvalidArgumentException('Payment form expired. Refresh and review the balance.');
            amenityRecordPayment($pdo,$rid,$actor,(string)($_POST['amount']??''),(string)($_POST['payment_method']??''),trim((string)($_POST['reference']??'')),$token);
            $message='Payment recorded. The original payment history has been retained.';
        } else {
            amenityTransition($pdo,(int)($_POST['amenity_id']??0),$action,$actor);$message='Amenity request updated.';
        }
        $_SESSION['amenity_notice']=$message;
        header('Location: amenities.php'.($rid?'?reservation_id='.$rid:''),true,303);exit;
    } catch (Throwable $e) {
        error_log('Paid amenities: '.$e->getMessage());
        $error=($e instanceof InvalidArgumentException || ($e instanceof RuntimeException && !($e instanceof PDOException)))?$e->getMessage():'The change could not be saved. Refresh and try again.';
    }
}
$notice=$_SESSION['amenity_notice']??'';unset($_SESSION['amenity_notice']);
$stays=$pdo->query("SELECT r.*,u.name AS guest,rm.room_number FROM reserva_reservations r JOIN reserva_users u ON u.id=r.user_id JOIN reserva_rooms rm ON rm.id=r.room_id WHERE r.status='checked_in' ORDER BY CASE WHEN r.booking_type='walkin' THEN 0 ELSE 1 END,rm.room_number,r.id")->fetchAll(PDO::FETCH_ASSOC);
$stays=array_values(array_filter($stays,static fn($r)=>empty($r['needs_review'])));
$eligible=array_column($stays,null,'id');$stay=$eligible[$rid]??null;
$items=$ready?amenityCatalog($pdo):[];$quotes=[];
if ($stay) foreach($items as $item){$q=amenityQuote($item,$stay,1);$quotes[$item['id']]=['subtotal_cents'=>(int)round($q['subtotal']*100),'tax_rate'=>$q['tax_rate']/100,'periods'=>$q['periods'],'unit_price'=>$q['unit_price'],'price_unit'=>$item['price_unit']??'per item','max_qty'=>isset($item['stock_quantity'])&&(int)$item['stock_quantity']!==-1?min(10,(int)$item['stock_quantity']):10];}
$requests=[];
if($ready){$s=$pdo->prepare('SELECT a.*,rm.room_number,u.name AS guest FROM reserva_amenity_requests a JOIN reserva_reservations r ON r.id=a.reservation_id JOIN reserva_rooms rm ON rm.id=r.room_id JOIN reserva_users u ON u.id=a.user_id '.($rid?'WHERE a.reservation_id=?':'')." ORDER BY FIELD(a.status,'requested','accepted','delivered','cancelled'),a.created_at DESC LIMIT 200");$s->execute($rid?[$rid]:[]);$requests=$s->fetchAll(PDO::FETCH_ASSOC);}
$token=bin2hex(random_bytes(24));$_SESSION['amenity_payment_tokens'][$token]=time();if(count($_SESSION['amenity_payment_tokens'])>40)$_SESSION['amenity_payment_tokens']=array_slice($_SESSION['amenity_payment_tokens'],-30,null,true);
$escape=static fn($s)=>htmlspecialchars((string)$s,ENT_QUOTES,'UTF-8');$csrf=adminCsrf();
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Paid Amenities — RESERVA</title>
<link rel="stylesheet" href="../assets/css/style.css"><link rel="stylesheet" href="../assets/css/amenities.css?v=2"></head>
<body><?php include 'sidebar.php'; ?><main class="amenities-workspace">
<header class="amenity-header"><a href="reservations.php">← Reservations</a><h1>Paid Amenities</h1><p>Add charges to a checked-in guest’s booking or review a guest request.</p></header>
<p class="amenity-included"><?= $escape(amenityBreakfast()) ?>. Additional breakfast orders are paid extras.</p>
<?php if($error): ?><p role="alert" class="amenity-error"><?= $escape($error) ?></p><?php endif; ?>
<?php if($notice): ?><p role="status" class="amenity-notice"><?= $escape($notice) ?></p><?php endif; ?>
<?php if(!$ready): ?>
<section class="amenity-panel amenity-setup" aria-labelledby="amenity-setup-title">
    <h2 id="amenity-setup-title">Set up paid add-ons</h2>
    <p>Enable add-on charges for checked-in guests. Setup creates one table and leaves existing bookings and payments unchanged.</p>
    <form method="post" class="amenity-form">
        <input type="hidden" name="csrf" value="<?= $escape($csrf) ?>">
        <input type="hidden" name="amenity_action" value="setup">
        <input type="hidden" name="reservation_id" value="<?= $rid ?>">
        <button type="submit">Set up paid add-ons</button>
    </form>
    <details><summary>Manual setup if your host blocks table creation</summary>
        <p>Open phpMyAdmin, select the website database, and import <strong>migrations/20261106_paid_amenities.sql</strong> from the update ZIP. Then reload this page.</p>
    </details>
</section>
<?php elseif(!$stays): ?>
<section class="amenity-panel">
    <h2>No eligible checked-in guests</h2>
    <p>Check in the walk-in guest first. Then open their booking here to add extras to their balance.</p>
    <a href="walkin.php">Open Walk-in Check-in</a>
</section>
<?php elseif(!$stay): ?>
<section class="amenity-panel amenity-picker">
    <h2>Find a checked-in booking</h2>
    <form method="get" class="amenity-form" data-amenity-picker>
        <label for="stay-search" hidden data-amenity-search-label>Search by room, guest, or booking
            <input id="stay-search" type="search" placeholder="e.g. Room 103 or Juan" autocomplete="off" data-amenity-search>
        </label>
        <label for="stay">Checked-in guest
            <select name="reservation_id" id="stay" required>
                <option value="">Select a checked-in guest</option>
                <?php foreach($stays as $r): ?>
                    <option value="<?= (int)$r['id'] ?>" <?= (int)$r['id']===$rid?'selected':'' ?>>Room <?= $escape($r['room_number']) ?> — <?= $escape($r['guest']) ?> · <?= $r['booking_type']==='walkin'?'Walk-in':'RESERVATION' ?> · RES-<?= str_pad($r['id'],6,'0',STR_PAD_LEFT) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <button>Open booking</button>
    </form>
    <p data-amenity-search-results role="status" hidden></p>
    <?php if($rid&&!$stay): ?><p role="status">This booking is no longer eligible for new charges. You can still review its history below.</p><?php endif; ?>
    <?php if($rid): ?><a href="amenities.php#amenity-requests">View all requests</a><?php endif; ?>
</section>
<?php endif; ?>
<?php if($ready && $stay): $paid=amenityPaid($pdo,$rid);$balance=max(0,(float)$stay['total_amount']-$paid); ?>
<section class="amenity-panel amenity-current" aria-label="Selected booking">
    <div><span class="amenity-context">Room <?= $escape($stay['room_number']) ?> · RES-<?= str_pad($rid,6,'0',STR_PAD_LEFT) ?></span>
    <h2><?= $escape($stay['guest']) ?></h2><p><?= $stay['booking_type']==='walkin'?'Walk-in · ':'' ?>Checked in</p>
    <a href="amenities.php">Choose another guest</a></div>
    <div><span class="amenity-context">Current balance</span><strong>₱<?= number_format($balance,2) ?></strong></div>
</section>
<div class="amenity-columns"><section class="amenity-panel"><h2>Charge an add-on</h2><p>Review the amount with the guest before adding it to this booking.</p>
<?php if(!$items): ?><p>No priced extras are available. <a href="addons.php">Configure add-on prices and stock</a>.</p><?php else: ?>
<form method="post" class="amenity-form" data-amenity-add data-current-balance="<?= (int)round($balance*100) ?>">
<input type="hidden" name="csrf" value="<?= $escape($csrf) ?>"><input type="hidden" name="amenity_action" value="charge"><input type="hidden" name="reservation_id" value="<?= $rid ?>"><input type="hidden" name="request_token" value="<?= bin2hex(random_bytes(24)) ?>"><input type="hidden" name="quoted_cents" value="" data-amenity-cents>
<label>Item<select name="addon_id" required data-amenity-item><option value="">Choose an extra</option><?php foreach($items as $a): ?><option value="<?= (int)$a['id'] ?>"><?= $escape($a['name']) ?> — ₱<?= number_format($a['price'],2) ?> <?= $escape($a['price_unit']) ?></option><?php endforeach; ?></select></label>
<label>Quantity<input type="number" name="quantity" min="1" max="10" step="1" value="1" required data-amenity-qty></label><label>Notes (optional)<textarea name="notes" maxlength="2000"></textarea></label>
<div class="amenity-quote" aria-live="polite" aria-atomic="true">
    <p data-amenity-total>Choose an item to see its total.</p>
    <p data-amenity-balance></p>
</div>
<button type="submit" data-amenity-charge disabled>Add charge to booking</button><noscript><p>Enable JavaScript to preview the charge before submitting.</p></noscript></form><?php endif; ?></section>
<section class="amenity-panel"><h2>Booking balance</h2><dl><dt>Total charges</dt><dd>₱<?= number_format($stay['total_amount'],2) ?></dd><dt>Already paid</dt><dd>₱<?= number_format($paid,2) ?></dd><dt>Remaining balance</dt><dd>₱<?= number_format($balance,2) ?></dd></dl>
<?php if($balance>0): ?><form method="post" class="amenity-form"><input type="hidden" name="csrf" value="<?= $escape($csrf) ?>"><input type="hidden" name="amenity_action" value="payment"><input type="hidden" name="reservation_id" value="<?= $rid ?>"><input type="hidden" name="payment_token" value="<?= $escape($token) ?>"><label>Payment received (PHP)<input type="number" name="amount" min="0.01" max="<?= $escape(number_format($balance,2,'.','')) ?>" step="0.01" required></label><label>Payment method<select name="payment_method"><option value="cash">Cash</option><option value="card">Card terminal</option><option value="front_desk">Other front-desk payment</option></select></label><label>Receipt / terminal reference (required for non-cash)<input name="reference" maxlength="100"></label><p>Record only funds already received and verified by staff. This does not initiate a PayMongo charge.</p><button type="submit">Record received payment</button></form><?php else: ?><p>Fully paid. Accepted extras will appear as an additional balance.</p><?php endif; ?></section></div>
<?php endif; ?>
<?php if($ready): ?>
<section class="amenity-panel" id="amenity-requests"><h2><?= $rid?'Booking add-ons and requests':'Guest requests and charge history' ?></h2><p>Guest requests require approval. Charges added by staff are ready to mark delivered.</p>
<?php if(!$requests): ?><p>No paid amenity requests yet.</p><?php endif; ?>
<div class="amenity-requests"><?php foreach($requests as $r): ?><article class="amenity-request"><div><strong><?= $escape($r['item_name']) ?> × <?= (int)$r['quantity'] ?></strong><p>Room <?= $escape($r['room_number']) ?> · <?= $escape($r['guest']) ?> · <a href="?reservation_id=<?= (int)$r['reservation_id'] ?>">RES-<?= str_pad($r['reservation_id'],6,'0',STR_PAD_LEFT) ?></a></p><p>₱<?= number_format($r['unit_price'],2) ?> × <?= (int)$r['quantity'] ?> × <?= (int)$r['periods'] ?> charge period(s); tax ₱<?= number_format($r['tax_amount'],2) ?> · <strong>Total ₱<?= number_format($r['total_amount'],2) ?></strong></p><?php if($r['notes']): ?><p><?= $escape($r['notes']) ?></p><?php endif; ?><p>Status: <strong><?= $escape(ucfirst($r['status'])) ?></strong> · <?= in_array($r['status'],['accepted','delivered'],true)?'Added to bill':'Not charged' ?></p></div>
<?php $activeStay=isset($eligible[(int)$r['reservation_id']]); ?>
<form method="post" class="amenity-actions"><input type="hidden" name="csrf" value="<?= $escape($csrf) ?>"><input type="hidden" name="amenity_id" value="<?= (int)$r['id'] ?>"><input type="hidden" name="reservation_id" value="<?= $rid ?>">
<?php if($activeStay && $r['status']==='requested'): ?><button name="amenity_action" value="accept">Accept &amp; charge ₱<?= number_format($r['total_amount'],2) ?></button><?php endif; ?>
<?php if($activeStay && $r['status']==='accepted'): ?><button name="amenity_action" value="deliver">Mark delivered</button><?php endif; ?>
<?php if($r['status']==='requested' || ($activeStay && $r['status']==='accepted')): ?><button name="amenity_action" value="cancel" class="amenity-secondary">Cancel request</button><?php endif; ?></form></article><?php endforeach; ?></div></section>
<?php endif; ?>
</main><script>const amenityQuotes=<?= json_encode($quotes,JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?>;</script><script src="../assets/js/amenities.js?v=2"></script></body></html>
