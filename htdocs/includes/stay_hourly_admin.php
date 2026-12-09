<?php
/** Rates use the existing settings store; reservation snapshots are never rewritten. */
function stayManageHourlyRates(PDO $pdo,array $input): void {
    if(!stayReady($pdo))throw new RuntimeException('Install the short-stay schema before configuring hourly rates.');
    $types=$pdo->query('SELECT DISTINCT room_type FROM reserva_rooms ORDER BY room_type')->fetchAll(PDO::FETCH_COLUMN);
    $enabled=$input['enabled_types']??[];$posted=$input['hourly_rates']??[];
    if(!is_array($enabled)||!is_array($posted)||count(array_filter($enabled,'is_string'))!==count($enabled)||array_diff($enabled,$types))throw new RuntimeException('Choose valid room types for hourly stays.');
    $rates=[];
    foreach($types as $type){
        if(!in_array($type,$enabled,true))continue;
        $value=$posted[$type]??'';
        if(!is_string($value)||!preg_match('/^\d{1,6}(\.\d{1,2})?$/',$value)||(float)$value<=0)throw new RuntimeException('Enter a positive hourly rate for '.$type.' (up to PHP 999,999.99).');
        $rates[$type]=number_format((float)$value,2,'.','');
    }
    $json=json_encode(['version'=>1,'rates'=>(object)$rates],JSON_THROW_ON_ERROR);
    $ownsTransaction=!$pdo->inTransaction();
    if($ownsTransaction)$pdo->beginTransaction();
    try{
        $s=$pdo->prepare('SELECT setting_value FROM reserva_settings WHERE setting_key=? FOR UPDATE');$s->execute(['short_stay_hourly_rates']);
        if($s->fetchColumn()===false)$pdo->prepare('INSERT INTO reserva_settings(setting_key,setting_value) VALUES (?,?)')->execute(['short_stay_hourly_rates',$json]);
        else $pdo->prepare('UPDATE reserva_settings SET setting_value=? WHERE setting_key=?')->execute([$json,'short_stay_hourly_rates']);
        if($ownsTransaction)$pdo->commit();
    }catch(Throwable $e){if($ownsTransaction&&$pdo->inTransaction())$pdo->rollBack();throw $e;}
}

function stayHourlyPanel(PDO $pdo,string $csrf): void {
    $esc=fn($v)=>htmlspecialchars((string)$v,ENT_QUOTES,'UTF-8');
    ?>
    <link rel="stylesheet" href="../assets/css/stays.css?v=3">
    <link rel="stylesheet" href="../assets/css/stays-workspace.css?v=3">
    <section class="stay-package-panel" id="shortStayRates" aria-labelledby="hourlyRatesHeading">
        <header class="stay-package-heading"><div><h3 id="hourlyRatesHeading">Short-stay hourly rates</h3><p>Walk-in only, available 24/7 subject to room availability. Set the hourly rate for each room type. Front-desk staff choose 1–24 whole hours; the room charge is hours × hourly rate.</p></div>
            <?php if(stayReady($pdo)): ?><button type="button" class="stay-primary" id="editHourlyRates">Edit hourly rates</button><?php endif; ?>
        </header>
    <?php
    if(!stayReady($pdo)){echo '<p>Install the short-stay database migration to configure hourly rates.</p></section>';return;}
    $types=$pdo->query('SELECT DISTINCT room_type FROM reserva_rooms ORDER BY room_type')->fetchAll(PDO::FETCH_COLUMN);$rates=stayHourlyRates($pdo);
    $draft=$_SESSION['stay_hourly_draft']??null;$error=$_SESSION['stay_hourly_error']??'';
    unset($_SESSION['stay_hourly_draft'],$_SESSION['stay_hourly_error']);
    ?>
        <div class="stay-hourly-summary">
        <?php foreach($types as $type): ?>
            <div class="stay-hourly-tile"><h4><?= $esc($type) ?></h4><strong><?= isset($rates[$type])?'₱'.number_format((float)$rates[$type],2).' / hour':'Not configured' ?></strong><small><?= isset($rates[$type])?'Available for new walk-in short stays.':'Short stays disabled for this room type.' ?></small></div>
        <?php endforeach; ?>
        </div>
        <?php if(!$rates): ?><p class="stay-package-note">Set and save hourly rates to enable short stays. Old package prices are not converted automatically.</p><?php endif; ?>
        <p class="stay-package-note">Rates are managed here by admins. Existing reservations keep their saved duration and price, including earlier package bookings.</p>
        <script type="application/json" id="stay-hourly-data"><?= json_encode(['rates'=>(object)$rates,'draft'=>$draft,'error'=>$error],JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?></script>
    </section>
    <dialog class="stay-package-dialog" id="stayHourlyDialog" aria-labelledby="stayHourlyDialogTitle">
        <form method="post" action="settings.php?section=policies" id="stayHourlyEditor">
            <header class="stay-editor-header"><div><h3 id="stayHourlyDialogTitle">Edit hourly rates</h3><p>These rates apply to new walk-in short stays.</p></div><button type="button" class="stay-secondary" data-hourly-close>Close</button></header>
            <div class="stay-editor-body">
                <p class="stay-editor-error" id="stayHourlyError" role="alert" hidden></p>
                <input type="hidden" name="csrf" value="<?= $esc($csrf) ?>"><input type="hidden" name="action" value="save_short_stay_hourly_rates">
                <fieldset class="stay-package-pricing"><legend>Room types &amp; hourly rates</legend><p>Enable a room type and enter its price for one hour. Disable it to stop new short-stay bookings for that room type.</p>
                    <div class="stay-package-rates">
                    <?php foreach($types as $index=>$type): ?>
                        <div class="stay-package-rate" data-hourly-type="<?= $esc($type) ?>">
                            <label class="stay-room-toggle"><input type="checkbox" name="enabled_types[]" value="<?= $esc($type) ?>" aria-controls="hourlyRate<?= $index ?>"><span><?= $esc($type) ?></span></label>
                            <label class="stay-package-field" for="hourlyRate<?= $index ?>"><span>Price per hour (PHP)</span><input id="hourlyRate<?= $index ?>" name="hourly_rates[<?= $esc($type) ?>]" type="number" inputmode="decimal" min="0.01" max="999999.99" step="0.01" placeholder="0.00" disabled></label>
                            <small data-hourly-example>Disabled for new short stays.</small>
                        </div>
                    <?php endforeach; ?>
                    </div>
                </fieldset>
                <p class="stay-package-note">Front-desk staff can choose the duration but cannot override the rate on a booking. Saved reservations keep their original prices.</p>
            </div>
            <footer class="stay-editor-footer"><button type="button" class="stay-secondary" data-hourly-close>Cancel</button><button type="submit" class="stay-primary">Save hourly rates</button></footer>
        </form>
    </dialog>
    <script src="../assets/js/stay-hourly-admin.js?v=1" defer></script>
    <?php
}
