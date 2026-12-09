<?php
function reservaRoomAmenityDefaults(): array { return ['WiFi','Air Conditioner','Smart TV','Mini Refrigerator','Hot Shower','Balcony','Parking','Breakfast Included']; }
function reservaRoomAmenitiesToStorage($values): string {
    if(!is_array($values)||count($values)>32)throw new InvalidArgumentException('Choose up to 32 amenities.');
    $result=[];$seen=[];
    foreach($values as $value){
        if(!is_string($value))throw new InvalidArgumentException('Enter a valid amenity name.');
        $value=trim($value);
        if($value===''||!mb_check_encoding($value,'UTF-8')||mb_strlen($value,'UTF-8')>60||preg_match('/[,;<>\x00-\x1F\x7F]/u',$value))throw new InvalidArgumentException('Amenity names must be 1–60 characters without commas, semicolons or HTML.');
        $key=mb_strtolower($value,'UTF-8');if(isset($seen[$key]))continue;
        $seen[$key]=true;$result[]=$value;
    }
    $stored=implode(',',$result);
    if(mb_strlen($stored,'UTF-8')>500)throw new InvalidArgumentException('Keep the combined amenity names within 500 characters.');
    return $stored;
}
function reservaRoomAmenityEditor(string $mode): void {
    $mode=$mode==='edit'?'edit':'add';
    ?>
    <div class="room-amenity-editor" data-amenity-editor="<?= $mode ?>">
        <p class="room-editor-help">Choose included amenities. Uncheck to remove one from this room, or use the pencil to rename it.</p>
        <div class="am-composer"><label for="<?= $mode ?>_amenity_name" class="am-input-label">Add an amenity</label><div class="am-composer-row"><input id="<?= $mode ?>_amenity_name" type="text" maxlength="60" class="form-input-std am-name" placeholder="e.g. Coffee maker" autocomplete="off"><button type="button" class="am-save">Add amenity</button><button type="button" class="am-cancel" hidden>Cancel</button></div></div>
        <p class="am-message" role="status" aria-live="polite"></p>
        <div class="amenity-chips-group am-options">
            <?php foreach(reservaRoomAmenityDefaults() as $name): ?><label class="amenity-chip-label"><input type="checkbox" name="amenities[]" value="<?= htmlspecialchars($name,ENT_QUOTES,'UTF-8') ?>"><span class="amenity-chip-pill"><?= htmlspecialchars($name) ?></span></label><?php endforeach; ?>
        </div>
        <p class="room-editor-help am-count"></p>
    </div>
    <?php
}
