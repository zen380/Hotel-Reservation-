<?php
if(!isset($rawBookings)){http_response_code(404);return;}
$calendarToday=(new DateTimeImmutable('today',new DateTimeZone('Asia/Manila')))->format('Y-m-d');
// A user-requested reload after hosting verification can retain the range.
// These are display defaults only; the quote and booking still validate dates server-side.
$calendarValue=static function(string $field):string {
    $value=$_POST[$field]??$_GET[$field]??'';
    if(!is_string($value)||!preg_match('/^\d{4}-\d{2}-\d{2}$/D',$value))return '';
    $date=DateTimeImmutable::createFromFormat('!Y-m-d',$value,new DateTimeZone('Asia/Manila'));
    return $date&&$date->format('Y-m-d')===$value?$value:'';
};
$calendarCheckIn=$calendarValue('check_in');$calendarCheckOut=$calendarValue('check_out');
?>
<div class="bc-shell" data-overnight-dates>
    <div class="bc-native-dates" id="bcNativeDates"><label class="bk-label">Check-in<input type="date" id="check_in" name="check_in" class="bk-input" min="<?= $calendarToday ?>" value="<?= htmlspecialchars($calendarCheckIn,ENT_QUOTES,'UTF-8') ?>" required></label><label class="bk-label">Check-out<input type="date" id="check_out" name="check_out" class="bk-input" min="<?= $calendarToday ?>" value="<?= htmlspecialchars($calendarCheckOut,ENT_QUOTES,'UTF-8') ?>" required></label></div>
    <section class="booking-calendar" id="bookingDateCalendar" aria-label="Select your stay dates" hidden>
        <div class="bc-heading"><h3>Select dates</h3><button type="button" id="bcClear">Reset dates</button></div>
        <div class="bc-month-nav"><button type="button" id="bcPrev" aria-label="Previous month"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="m15 5-7 7 7 7"/></svg></button><strong id="bcMonth" aria-live="polite"></strong><button type="button" id="bcNext" aria-label="Next month"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="m9 5 7 7-7 7"/></svg></button></div>
        <div id="bcGrid" class="bc-grid" role="grid" aria-label="Choose check-in and check-out dates" aria-colcount="7" aria-rowcount="7"></div>
        <p id="bcStatus" class="bc-status" role="status" aria-live="polite"></p>
        <div class="bc-selection"><button type="button" class="bc-date-summary" id="bcStart" aria-pressed="true"><span>Check-in</span><strong id="bcStartDate">Select date</strong><small id="bcStartWeek">Arrival</small></button><svg class="bc-date-arrow" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M4 12h16m-6-6 6 6-6 6"/></svg><button type="button" class="bc-date-summary" id="bcEnd" aria-pressed="false"><span>Check-out</span><strong id="bcEndDate">Select date</strong><small id="bcEndWeek">Departure</small></button></div>
        <p class="bc-nights" id="bcNights"></p>
    </section>
</div>
<script type="application/json" id="bookingCalendarData"><?= json_encode(['today'=>$calendarToday,'bookings'=>$rawBookings],JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_QUOT|JSON_HEX_APOS) ?></script>
