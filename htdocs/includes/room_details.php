<?php
if(!function_exists('reservaRoomFeatureIcon')){http_response_code(404);return;}
?>
<div id="rdIconLibrary" hidden aria-hidden="true">
    <?php foreach(['guests','wifi','air','tv','fridge','shower','balcony','parking','breakfast','feature','bed'] as $icon): ?>
    <span data-room-icon="<?= $icon ?>"><?= reservaRoomFeatureIcon($icon) ?></span>
    <?php endforeach; ?>
</div>
<dialog id="roomDetailsModal" class="rd-dialog" aria-labelledby="modalDetailName">
    <button type="button" class="rd-close" id="rdClose" aria-label="Close room details" autofocus><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="m6 6 12 12M6 18 18 6"/></svg></button>
    <div class="rd-layout">
        <section class="rd-photo" aria-label="Room photos">
            <img id="modalDetailImg" alt="" hidden>
            <div class="rd-photo-placeholder" id="rdPhotoPlaceholder"><span>Room photos are not available yet.</span></div>
            <div class="rd-photo-controls" id="rdPhotoControls" hidden>
                <button type="button" id="rdPhotoPrev" aria-label="Previous room photo"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="m15 5-7 7 7 7"/></svg></button>
                <span id="rdPhotoCount" role="status" aria-live="polite" aria-atomic="true"></span>
                <button type="button" id="rdPhotoNext" aria-label="Next room photo"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="m9 5 7 7-7 7"/></svg></button>
            </div>
        </section>
        <section class="rd-info" aria-label="Room information"><div class="rd-content">
            <div class="rd-meta"><span id="modalDetailNumber"></span><span class="rd-available"><span aria-hidden="true"></span>Available</span></div>
            <div class="rd-title-row"><h2 id="modalDetailName"></h2><?= reservaFavoriteControl(0,'room',true) ?></div>
            <p class="rd-rating" id="modalDetailRating"></p>
            <ul class="rd-quick-features" id="modalDetailFeatures" aria-label="Room highlights"></ul>
            <section class="rd-description"><h3>About this room</h3><p id="modalDetailDesc"></p></section>
            <section class="rd-amenity-section"><h3>Included amenities</h3><ul class="rd-amenities" id="modalDetailAmenities"></ul><p class="rd-empty-note" id="rdAmenitiesEmpty" hidden>Ask the hotel about the amenities for this room.</p></section>
            <p class="rd-availability-note">Availability is checked when you book.</p>
        </div></section>
    </div>
    <footer class="rd-footer">
        <div class="rd-price"><span class="rd-rate-label">Nightly rate</span><strong><span class="rd-currency"><?= htmlspecialchars(CURRENCY_SYM,ENT_QUOTES,'UTF-8') ?></span><span id="modalDetailPrice"></span></strong><span class="rd-per-night">/ night</span></div>
        <a id="modalDetailBookBtn" class="rd-book" href="user/book.php">Book this room</a>
    </footer>
</dialog>
