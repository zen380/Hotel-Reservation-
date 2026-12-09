<?php
// Shared guest-only filter resources. This file is included after guestBase is set.
if(!isset($guestBase)){http_response_code(404);return;}
if(empty($guestGlassFiltersPrinted)):
$guestGlassFiltersPrinted=true;
$guestGlassMap=htmlspecialchars($guestBase.'assets/img/guest-glass-displacement.svg',ENT_QUOTES,'UTF-8');
?>
<svg id="guestGlassFilters" class="guest-glass-filters" xmlns="http://www.w3.org/2000/svg" width="0" height="0" aria-hidden="true" focusable="false" data-displacement-map="<?= $guestGlassMap ?>">
    <defs>
        <?php foreach(['reserva-glass-controls'=>[-6,-7,-8,.7],'reserva-glass-popup'=>[-20,-24,-28,3]] as $guestFilterId=>$guestFilterValues): ?>
        <filter id="<?= $guestFilterId ?>" color-interpolation-filters="sRGB" x="0%" y="0%" width="100%" height="100%">
            <feImage x="0" y="0" width="100%" height="100%" preserveAspectRatio="none" result="map" href="<?= $guestGlassMap ?>"/>
            <feDisplacementMap in="SourceGraphic" in2="map" result="dispRed" scale="<?= $guestFilterValues[0] ?>" xChannelSelector="R" yChannelSelector="G"/>
            <feColorMatrix in="dispRed" type="matrix" values="1 0 0 0 0 0 0 0 0 0 0 0 0 0 0 0 0 0 1 0" result="red"/>
            <feDisplacementMap in="SourceGraphic" in2="map" result="dispGreen" scale="<?= $guestFilterValues[1] ?>" xChannelSelector="R" yChannelSelector="G"/>
            <feColorMatrix in="dispGreen" type="matrix" values="0 0 0 0 0 0 1 0 0 0 0 0 0 0 0 0 0 0 1 0" result="green"/>
            <feDisplacementMap in="SourceGraphic" in2="map" result="dispBlue" scale="<?= $guestFilterValues[2] ?>" xChannelSelector="R" yChannelSelector="G"/>
            <feColorMatrix in="dispBlue" type="matrix" values="0 0 0 0 0 0 0 0 0 0 0 0 1 0 0 0 0 0 1 0" result="blue"/>
            <feBlend in="red" in2="green" mode="screen" result="rg"/>
            <feBlend in="rg" in2="blue" mode="screen" result="output"/>
            <feGaussianBlur in="output" stdDeviation="<?= $guestFilterValues[3] ?>"/>
        </filter>
        <?php endforeach; ?>
    </defs>
</svg>
<?php endif; ?>
