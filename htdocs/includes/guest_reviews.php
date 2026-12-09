<?php
// Presentation only. Use the landing page's existing review query and summary.
if (!isset($guestReviews, $hotelTotalReviews, $hotelAvgRating) || !is_array($guestReviews) || !function_exists('isLoggedIn')) { http_response_code(404); return; }
require_once __DIR__ . '/review_identity.php';
$rrHasReviews = $hotelTotalReviews > 0 && !empty($guestReviews);
$rrAccountUrl = isLoggedIn() ? 'user/dashboard#my-bookings' : 'login.php';
$rrAccountLabel = isLoggedIn() ? 'Go to My Bookings' : 'Sign in to view bookings';
$rrRecentCount = count($guestReviews);
$rrTypes = [];
foreach ($guestReviews as $rrReview) {
    $rrType = trim((string)($rrReview['room_type'] ?? '')) ?: 'Room';
    $rrTypes[$rrType] = ($rrTypes[$rrType] ?? 0) + 1;
}
?>
<section class="section reserva-reviews" id="reviews" aria-labelledby="guest-reviews-title">
    <div class="rr-container">
        <div class="rr-heading">
            <div>
                <h2 id="guest-reviews-title">Guest reviews</h2>
                <p>Feedback from guests who have stayed with us.</p>
            </div>
            <?php if ($rrHasReviews): ?>
            <div class="rr-summary" role="img" aria-label="<?= htmlspecialchars(number_format($hotelAvgRating, 1) . ' out of 5, ' . $hotelTotalReviews . ' guest review' . ($hotelTotalReviews === 1 ? '' : 's')) ?>">
                <span class="rr-summary-score" aria-hidden="true"><svg width="19" height="19" viewBox="0 0 24 24" fill="currentColor"><path d="m12 3 2.8 5.7 6.3.9-4.6 4.5 1.1 6.3-5.6-3-5.6 3 1.1-6.3L3 9.6l6.2-.9L12 3Z"/></svg><strong><?= number_format($hotelAvgRating, 1) ?></strong><span>/ 5</span></span>
                <span class="rr-summary-count" aria-hidden="true"><?= number_format($hotelTotalReviews) ?> guest review<?= $hotelTotalReviews === 1 ? '' : 's' ?></span>
            </div>
            <?php endif; ?>
        </div>

        <?php if (!$rrHasReviews): ?>
        <div class="rr-empty">
            <span class="rr-empty-icon" aria-hidden="true"><svg width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><path d="M21 11.5a8.5 8.5 0 0 1-8.5 8.5H4l-3 2V11.5a10 10 0 0 1 20 0Z"/><path d="M7 10h8m-8 4h5"/></svg></span>
            <h3>No guest reviews yet</h3>
            <p>After your stay, share your experience from My Bookings.<br class="rr-desktop-break"> Your feedback will help future guests plan their visit.</p>
            <a class="rr-button" href="<?= $rrAccountUrl ?>"><?= $rrAccountLabel ?><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12h14m-6-6 6 6-6 6"/></svg></a>
        </div>
        <?php else: ?>
        <div class="rr-toolbar">
            <?php if (count($rrTypes) > 1): ?>
            <div class="rr-filters" role="group" aria-label="Filter recent reviews by room type">
                <button type="button" class="rr-filter" data-review-filter="all" data-review-label="all rooms" aria-pressed="true">All rooms <span><?= $rrRecentCount ?></span></button>
                <?php foreach ($rrTypes as $rrType => $rrCount): ?>
                <button type="button" class="rr-filter" data-review-filter="<?= htmlspecialchars(mb_strtolower((string)$rrType), ENT_QUOTES, 'UTF-8') ?>" data-review-label="<?= htmlspecialchars((string)$rrType, ENT_QUOTES, 'UTF-8') ?>" aria-pressed="false"><?= htmlspecialchars((string)$rrType) ?> <span><?= $rrCount ?></span></button>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>
            <p class="rr-list-note" role="status" aria-live="polite" aria-atomic="true"><?= $hotelTotalReviews > $rrRecentCount ? 'Showing the ' . $rrRecentCount . ' most recent reviews' : $rrRecentCount . ' guest review' . ($rrRecentCount === 1 ? '' : 's') ?></p>
        </div>
        <div class="rr-grid">
            <?php foreach ($guestReviews as $rrReview):
                $rrIdentity = publicReviewIdentity($rrReview['name'] ?? null);
                $rrName = $rrIdentity['name'];
                $rrInitials = $rrIdentity['initials'];
                $rrType = trim((string)($rrReview['room_type'] ?? '')) ?: 'Room';
                $rrComment = (string)($rrReview['comment'] ?? '');
                $rrTags = [];
                if (preg_match('/\[Tags:\s*(.*?)\]/s', $rrComment, $rrTagMatch)) {
                    $rrTags = array_filter(array_map('trim', explode(',', $rrTagMatch[1])));
                    $rrComment = str_replace($rrTagMatch[0], '', $rrComment);
                }
                $rrComment = trim($rrComment);
                $rrDate = !empty($rrReview['created_at']) ? strtotime($rrReview['created_at']) : false;
                $rrRating = (float)($rrReview['rating'] ?? 0);
            ?>
            <article class="rr-card" data-review-room="<?= htmlspecialchars(mb_strtolower($rrType), ENT_QUOTES, 'UTF-8') ?>">
                <div class="rr-card-top">
                    <span class="rr-avatar" aria-hidden="true"><?= htmlspecialchars($rrInitials) ?></span>
                    <div class="rr-author"><h3><?= htmlspecialchars($rrName) ?></h3><span><?= htmlspecialchars($rrType) ?></span></div>
                    <span class="rr-rating" role="img" aria-label="<?= htmlspecialchars(number_format($rrRating, 1)) ?> out of 5"><svg width="13" height="13" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="m12 3 2.8 5.7 6.3.9-4.6 4.5 1.1 6.3-5.6-3-5.6 3 1.1-6.3L3 9.6l6.2-.9L12 3Z"/></svg><span aria-hidden="true"><?= number_format($rrRating, 1) ?></span></span>
                </div>
                <?php if ($rrComment === ''): ?>
                    <p class="rr-comment rr-comment-empty">This guest left a rating without a written review.</p>
                <?php elseif (mb_strlen($rrComment) > 220): ?>
                    <details class="rr-long-comment">
                        <summary><span class="rr-comment rr-comment-preview"><?= htmlspecialchars(mb_substr($rrComment, 0, 220)) ?>&hellip;</span><span class="rr-read-more">Read full review</span><span class="rr-read-less">Show less</span></summary>
                        <p class="rr-comment"><?= htmlspecialchars($rrComment) ?></p>
                    </details>
                <?php else: ?>
                    <p class="rr-comment"><?= htmlspecialchars($rrComment) ?></p>
                <?php endif; ?>
                <?php if (!empty($rrTags)): ?>
                <div class="rr-tags" aria-label="Guest highlights"><?php foreach ($rrTags as $rrTag): ?><span><?= htmlspecialchars(html_entity_decode($rrTag, ENT_QUOTES, 'UTF-8')) ?></span><?php endforeach; ?></div>
                <?php endif; ?>
                <?php if ($rrDate !== false): ?><time class="rr-date" datetime="<?= date('Y-m-d', $rrDate) ?>">Reviewed <?= date('M j, Y', $rrDate) ?></time><?php endif; ?>
            </article>
            <?php endforeach; ?>
        </div>
        <div class="rr-footer"><p>Stayed with us? Share your experience from My Bookings.</p><a class="rr-text-link" href="<?= $rrAccountUrl ?>"><?= $rrAccountLabel ?> <span aria-hidden="true">&rarr;</span></a></div>
        <?php endif; ?>
    </div>
</section>
