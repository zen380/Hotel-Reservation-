<?php
/** Room fields plus the hotel-confirmed breakfast inclusion; bed sizes remain record-based. */
function reservaRoomPresentation(array $room): array {
    $labels = [
        'wifi'=>['Wi-Fi','wifi'], 'wi-fi'=>['Wi-Fi','wifi'], 'wi fi'=>['Wi-Fi','wifi'],
        'air conditioner'=>['Air conditioning','air'], 'air conditioning'=>['Air conditioning','air'], 'aircon'=>['Air conditioning','air'],
        'smart tv'=>['Smart TV','tv'], 'mini refrigerator'=>['Mini refrigerator','fridge'],
        'hot shower'=>['Hot shower','shower'], 'balcony'=>['Balcony','balcony'],
        'parking'=>['Parking','parking'], 'breakfast included'=>['Complimentary breakfast for 2','breakfast'],
    ];
    $amenities=[]; $seen=[];
    foreach(preg_split('/[,;\r\n]+/u',(string)($room['amenities']??''),-1,PREG_SPLIT_NO_EMPTY)?:[] as $raw){
        $value=trim($raw); if($value==='')continue;
        [$label,$icon]=$labels[mb_strtolower($value,'UTF-8')]??[$value,preg_match('/\bbeds?\b/iu',$value)?'bed':'feature'];
        $key=mb_strtolower($label,'UTF-8'); if(isset($seen[$key]))continue;
        $seen[$key]=true; $amenities[]=['label'=>$label,'icon'=>$icon];
    }
    // Hotel-wide inclusion confirmed by the property, independent of optional room amenities.
    $amenities=array_values(array_filter($amenities,static fn($a)=>$a['icon']!=='breakfast'));
    $amenities[]=['label'=>'Complimentary breakfast for 2','icon'=>'breakfast'];
    $capacity=max(0,(int)($room['capacity']??0));
    $features=$amenities;
    if($capacity>0)array_unshift($features,['label'=>$capacity.' '.($capacity===1?'guest':'guests'),'icon'=>'guests']);
    return ['capacity'=>$capacity,'amenities'=>$amenities,'features'=>$features];
}

function reservaRoomFeatureIcon(string $key): string {
    $paths=[
        'guests'=>'<circle cx="9" cy="8" r="3"/><path d="M3 21v-3a5 5 0 0 1 10 0v3m3-18a3 3 0 0 1 0 6m2 4a5 5 0 0 1 3 5v3"/>',
        'wifi'=>'<path d="M2 8a16 16 0 0 1 20 0M5 12a11 11 0 0 1 14 0m-11 4a6 6 0 0 1 8 0"/><circle cx="12" cy="20" r="1"/>',
        'air'=>'<path d="M12 2v20M3.3 7l17.4 10M3.3 17 20.7 7M9 4l3 3 3-3M9 20l3-3 3 3"/>',
        'tv'=>'<rect x="2" y="4" width="20" height="14" rx="2"/><path d="M8 22h8m-4-4v4"/>',
        'fridge'=>'<rect x="5" y="2" width="14" height="20" rx="2"/><path d="M5 9h14M8 5v1m0 7v3"/>',
        'shower'=>'<path d="M5 8V5a3 3 0 0 1 6 0v2m-4 4h8l-1-4H8l-1 4Zm1 4v2m4-2v2m4-2v2m-6 3v2m4-2v2"/>',
        'balcony'=>'<path d="M4 3h16v11H4zM2 14h20M4 14v8m5-8v8m6-8v8m5-8v8M2 22h20M12 3v11"/>',
        'parking'=>'<rect x="3" y="3" width="18" height="18" rx="3"/><path d="M9 17V7h4a3 3 0 0 1 0 6H9"/>',
        'breakfast'=>'<path d="M3 8h14v9a4 4 0 0 1-4 4H7a4 4 0 0 1-4-4V8Zm14 1h2a3 3 0 0 1 0 6h-2M7 2v3m5-3v3"/>',
        'feature'=>'<path d="m5 12 4 4L19 6"/>',
        'bed'=>'<path d="M3 5v16m18-12v12M3 17h18M3 9h15a3 3 0 0 1 3 3v5M7 9v8"/>',
    ];
    return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'.($paths[$key]??$paths['feature']).'</svg>';
}

function reservaFavoriteControl(int $roomId,string $name,bool $details=false): string {
    $label=htmlspecialchars('Favorite '.$name,ENT_QUOTES,'UTF-8');
    return '<label class="reserva-heart '.($details?'rd-heart':'rc-heart').'"><input '.($details?'id="rdFavorite" ':'').'type="checkbox" data-room-favorite="'.$roomId.'" aria-label="'.$label.'"'.($details?'':' onchange="toggleRoomFavorite('.$roomId.',this.checked)"').'><span class="heart-mark" aria-hidden="true"><svg viewBox="0 0 256 256"><rect fill="none" height="256" width="256"></rect><path d="M224.6,51.9a59.5,59.5,0,0,0-43-19.9,60.5,60.5,0,0,0-44,17.6L128,59.1l-7.5-7.4C97.2,28.3,59.2,26.3,35.9,47.4a59.9,59.9,0,0,0-2.3,87l83.1,83.1a15.9,15.9,0,0,0,22.6,0l81-81C243.7,113.2,245.6,75.2,224.6,51.9Z" stroke-width="20" stroke="currentColor" fill="none"></path></svg></span></label>';
}
