<?php
function stayManagePackage(PDO $pdo,array $input): void {
    if(!stayReady($pdo)) throw new RuntimeException('Run the short-stay migration before configuring packages.');
    if(!is_string($input['package_name']??''))throw new RuntimeException('Enter a valid package name.');
    $name=trim($input['package_name']??'');$hours=filter_var($input['duration_hours']??null,FILTER_VALIDATE_INT);
    if($name==='' || mb_strlen($name)>100 || $hours===false || $hours<1 || $hours>24) throw new RuntimeException('Enter a package name and a whole-hour duration between 1 and 24.');
    $types=$pdo->query('SELECT DISTINCT room_type FROM reserva_rooms ORDER BY room_type')->fetchAll(PDO::FETCH_COLUMN);$rates=[];
    $explicit=($input['rate_selection']??'')==='explicit';
    $enabled=$input['enabled_types']??[];
    if(!is_array($enabled) || !is_array($input['rates']??[]) || count(array_filter($enabled,'is_string'))!==count($enabled))throw new RuntimeException('Choose valid room types and package prices.');
    if($explicit && array_diff($enabled,$types))throw new RuntimeException('A selected room type is no longer available. Refresh the page.');
    foreach($types as $type){
        if($explicit && !in_array($type,$enabled,true))continue;
        if(!is_scalar($input['rates'][$type]??''))throw new RuntimeException('Enter a valid package price.');
        $value=trim((string)($input['rates'][$type]??''));
        if($value===''){if($explicit)throw new RuntimeException('Enter a total package price for '.$type.'.');continue;}
        if(!preg_match('/^\d{1,8}(\.\d{1,2})?$/',$value) || (float)$value<=0)throw new RuntimeException('Package prices must be positive amounts with up to two decimal places.');
        $rates[$type]=$value;
    }
    $active=isset($input['is_active'])?1:0;if($active && !$rates)throw new RuntimeException('Configure a room-type price before enabling this package.');
    $id=(int)($input['package_id']??0);$pdo->beginTransaction();
    try{
        if($id){$s=$pdo->prepare('SELECT id FROM reserva_stay_packages WHERE id=? FOR UPDATE');$s->execute([$id]);if(!$s->fetchColumn())throw new RuntimeException('Package not found.');$pdo->prepare('UPDATE reserva_stay_packages SET name=?,duration_hours=?,is_active=? WHERE id=?')->execute([$name,$hours,$active,$id]);}
        else{$pdo->prepare('INSERT INTO reserva_stay_packages(name,duration_hours,is_active) VALUES (?,?,?)')->execute([$name,$hours,$active]);$id=(int)$pdo->lastInsertId();}
        $pdo->prepare('DELETE FROM reserva_stay_package_rates WHERE package_id=?')->execute([$id]);
        foreach($rates as $type=>$price)$pdo->prepare('INSERT INTO reserva_stay_package_rates(package_id,room_type,price) VALUES (?,?,?)')->execute([$id,$type,$price]);
        $pdo->commit();
    }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
}
function stayPackagePanel(PDO $pdo, string $csrf): void {
    $esc=fn($v)=>htmlspecialchars((string)$v,ENT_QUOTES,'UTF-8');
    ?>
    <link rel="stylesheet" href="../assets/css/stays.css?v=3">
    <link rel="stylesheet" href="../assets/css/stays-workspace.css?v=2">
    <section class="stay-package-panel" id="shortStayPackages" aria-labelledby="stay-packages-heading">
        <header class="stay-package-heading">
            <div><h3 id="stay-packages-heading">Short-stay packages</h3>
            <p>Create stays lasting 1–24 hours. Choose eligible room types and set the total package price. Active packages can be booked online or at the front desk, subject to room availability.</p></div>
            <?php if(stayReady($pdo)): ?><button type="button" class="stay-primary" data-package-new>Add package</button><?php endif; ?>
        </header>
    <?php
    if(!stayReady($pdo)){echo '<p>Install the short-stay database migration to configure packages.</p></section>';return;}
    $packages=$pdo->query('SELECT * FROM reserva_stay_packages ORDER BY duration_hours,name')->fetchAll(PDO::FETCH_ASSOC);
    $types=$pdo->query('SELECT DISTINCT room_type FROM reserva_rooms ORDER BY room_type')->fetchAll(PDO::FETCH_COLUMN);
    $allRates=[];
    foreach($pdo->query('SELECT package_id,room_type,price FROM reserva_stay_package_rates')->fetchAll(PDO::FETCH_ASSOC) as $rate){
        if(in_array($rate['room_type'],$types,true))$allRates[(int)$rate['package_id']][$rate['room_type']]=$rate['price'];
    }
    foreach($packages as &$package)$package['rates']=$allRates[(int)$package['id']]??[];
    unset($package);
    $draft=$_SESSION['stay_package_draft']??null;$draftError=$_SESSION['stay_package_draft_error']??'';
    unset($_SESSION['stay_package_draft'],$_SESSION['stay_package_draft_error']);
    ?>
        <?php if(!$packages): ?>
            <div class="stay-package-empty"><strong>No short-stay packages yet</strong><p>Add a duration and room prices to get started. Packages stay inactive until you enable them.</p></div>
        <?php else: ?>
            <ul class="stay-package-list">
            <?php foreach($packages as $p): ?>
                <li class="stay-package-row">
                    <div class="stay-package-identity"><strong><?= $esc($p['name']) ?></strong><span><?= (int)$p['duration_hours'] ?> <?= (int)$p['duration_hours']===1?'hour':'hours' ?></span></div>
                    <div class="stay-package-rooms"><span><?= count($p['rates']) ?> eligible room <?= count($p['rates'])===1?'type':'types' ?></span><small><?= $esc(implode(', ',array_keys($p['rates']))) ?: 'No room prices configured' ?></small></div>
                    <span class="stay-package-badge <?= $p['is_active']?'is-active':'' ?>"><?= $p['is_active']?'Active':'Inactive' ?></span>
                    <button type="button" class="stay-secondary" data-package-edit="<?= (int)$p['id'] ?>" aria-label="Edit <?= $esc($p['name']) ?>">Edit</button>
                </li>
            <?php endforeach; ?>
            </ul>
        <?php endif; ?>
        <p class="stay-package-note">Booking is available 24/7. Existing reservations keep their saved package and price.</p>
        <noscript><p>Enable JavaScript to add or edit packages.</p></noscript>
        <script type="application/json" id="stay-package-data"><?= json_encode(['packages'=>$packages,'draft'=>$draft,'error'=>$draftError],JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?></script>
    </section>
    <dialog class="stay-package-dialog" id="stayPackageDialog" aria-labelledby="stayPackageDialogTitle">
        <form method="post" action="settings.php?section=policies" id="stayPackageEditor">
            <header class="stay-editor-header"><div><h3 id="stayPackageDialogTitle">Add package</h3><p>One duration, with a total price for each eligible room type.</p></div><button type="button" class="stay-secondary" data-package-close aria-label="Close package editor">Close</button></header>
            <div class="stay-editor-body">
                <p class="stay-editor-error" id="stayPackageError" role="alert" hidden></p>
                <input type="hidden" name="csrf" value="<?= $esc($csrf) ?>">
                <input type="hidden" name="action" value="save_stay_package">
                <input type="hidden" name="package_id" value="0">
                <input type="hidden" name="rate_selection" value="explicit">
                <div class="stay-package-basics">
                    <label class="stay-package-field" for="packageName"><span>Package name</span><input id="packageName" name="package_name" maxlength="100" placeholder="e.g. 3-Hour Stay" required></label>
                    <label class="stay-package-field" for="packageHours"><span>Duration (hours)</span><input id="packageHours" name="duration_hours" type="number" min="1" max="24" step="1" value="3" required aria-describedby="packageHoursHelp"><small id="packageHoursHelp">Whole hours, from 1 to 24.</small></label>
                </div>
                <fieldset class="stay-package-pricing"><legend>Eligible room types &amp; prices</legend><p id="packagePriceHelp">Choose the room types that offer this package. Enter the full package price, not an hourly rate.</p>
                    <div class="stay-package-rates">
                    <?php foreach($types as $index=>$type): ?>
                        <div class="stay-package-rate" data-rate-type="<?= $esc($type) ?>">
                            <label class="stay-room-toggle"><input type="checkbox" name="enabled_types[]" value="<?= $esc($type) ?>" aria-controls="packageRate<?= $index ?>"><span><?= $esc($type) ?></span></label>
                            <label class="stay-package-field" for="packageRate<?= $index ?>"><span>Total price (PHP)</span><input id="packageRate<?= $index ?>" type="number" inputmode="decimal" name="rates[<?= $esc($type) ?>]" min="0.01" max="99999999.99" step="0.01" placeholder="0.00" disabled aria-describedby="packagePriceHelp"></label>
                        </div>
                    <?php endforeach; ?>
                    </div>
                </fieldset>
                <label class="stay-package-activation"><input type="checkbox" role="switch" name="is_active" value="1"><span><strong>Active</strong><small>Offer this package online and at the front desk for eligible room types.</small></span></label>
                <section class="stay-package-preview" aria-labelledby="packagePreviewHeading"><h4 id="packagePreviewHeading">Guest preview</h4><strong id="packagePreviewName">Package name</strong><p id="packagePreviewDuration">3-hour stay</p><ul id="packagePreviewPrices"></ul><p id="packagePreviewStatus">Inactive — unavailable for new bookings.</p></section>
            </div>
            <footer class="stay-editor-footer"><button type="button" class="stay-secondary" data-package-close>Cancel</button><button type="submit" class="stay-primary">Save package</button></footer>
        </form>
    </dialog>
    <script src="../assets/js/stay-packages-admin.js?v=1" defer></script>
    <?php
}
