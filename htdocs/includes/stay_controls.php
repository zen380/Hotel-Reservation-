<?php
function stayControls(PDO $pdo,?array $room=null): void {
    $walkin=$room===null;$rates=$walkin&&stayReady($pdo)?stayHourlyRates($pdo):[];
    $type=$walkin&&$rates&&($_POST['stay_type']??'overnight')==='short'?'short':'overnight';
    $hours=filter_var($_POST['duration_hours']??3,FILTER_VALIDATE_INT);if($hours===false||$hours<1||$hours>24)$hours=3;
    $esc=fn($value)=>htmlspecialchars((string)$value,ENT_QUOTES,'UTF-8');
    $config=['walkin'=>$walkin,'roomId'=>(int)($room['id']??0),'hourlyRates'=>(object)$rates];
    ?>
    <link rel="stylesheet" href="../assets/css/stays.css?v=3">
    <link rel="stylesheet" href="../assets/css/stays-workspace.css?v=3">
    <div class="stay-controls" data-stay-config="<?= $esc(json_encode($config)) ?>">
        <input type="hidden" name="stay_type" id="stay_type" value="<?= $type ?>">
        <?php if($walkin): ?>
            <fieldset class="stay-choice-group"><legend>How will the guest stay?</legend>
                <div class="stay-type-grid">
                    <label class="stay-choice"><input type="radio" name="stay_choice" value="overnight" <?= $type==='overnight'?'checked':'' ?>><span class="stay-choice-body"><strong>Overnight</strong><span>Stay one or more nights</span><small>Choose check-in and check-out dates.</small></span></label>
                    <label class="stay-choice <?= !$rates?'stay-choice-unavailable':'' ?>"><input type="radio" name="stay_choice" value="short" <?= $type==='short'?'checked':'' ?> <?= !$rates?'disabled':'' ?>><span class="stay-choice-body"><strong>Short stay</strong><span>Walk-in · priced per hour</span><small><?= $rates?'Choose the hours. Starts at actual check-in.':'Ask an admin to set hourly rates in Stay Policies.' ?></small></span></label>
                </div>
            </fieldset>
            <fieldset class="stay-choice-group" data-short-field hidden><legend>How many hours?</legend>
                <div class="stay-hours-controls">
                    <label class="stay-field" for="stay_hours"><span>Duration (hours)</span><input id="stay_hours" type="number" name="duration_hours" inputmode="numeric" min="1" max="24" step="1" value="<?= $hours ?>" aria-describedby="stayHoursHelp"></label>
                    <div class="stay-hour-presets" role="group" aria-label="Common stay durations">
                        <?php foreach([2,3,6,12] as $preset): ?><button type="button" class="stay-secondary" data-stay-hours="<?= $preset ?>" aria-pressed="<?= $hours===$preset?'true':'false' ?>"><?= $preset ?> hours</button><?php endforeach; ?>
                    </div>
                </div>
                <p class="stay-help" id="stayHoursHelp">Choose 1–24 whole hours. Checkout is calculated from actual check-in, including stays across midnight.</p>
                <p class="stay-hourly-rate-info" id="stayHourlyRateInfo">Choose a room below to see its hourly rate.</p>
                <p class="stay-help">Hourly rates are set by an admin in Settings. Front-desk staff choose the duration.</p>
            </fieldset>
        <?php else: ?>
            <p class="stay-online-note">Online reservations are for overnight stays. For an hourly short stay, visit the front desk.</p>
        <?php endif; ?>
        <div class="stay-quote-status"><output id="stay_quote" aria-live="polite">Choose your stay details to check availability.</output><button type="button" class="stay-secondary" id="stayRetry" hidden>Retry</button></div>
        <section class="stay-quote-details" id="stay_quote_details" aria-label="Your stay quote" hidden>
            <div class="stay-quote-heading"><strong id="stayQuotePackage"></strong><span class="stay-next-day" id="stayNextDay" hidden>Next day checkout</span></div>
            <dl class="stay-quote-times"><div><dt>Arrival</dt><dd id="stayQuoteStart"></dd></div><div><dt>Checkout</dt><dd id="stayQuoteEnd"></dd></div></dl>
            <dl class="stay-quote-prices"><div><dt id="stayQuoteBaseLabel">Room charge</dt><dd id="stayQuoteBase"></dd></div><div id="stayQuoteDiscountRow" hidden><dt>Discount</dt><dd id="stayQuoteDiscount"></dd></div><div><dt>Extras</dt><dd id="stayQuoteExtras"></dd></div><div id="stayQuoteTaxRow" hidden><dt>Tax</dt><dd id="stayQuoteTax"></dd></div><div class="stay-quote-total"><dt>Total payable</dt><dd id="stayQuoteTotal"></dd></div></dl>
        </section>
        <noscript><p>Enable JavaScript to check room availability and continue booking.</p></noscript>
    </div>
    <?php
}
