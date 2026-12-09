<?php
require_once __DIR__.'/includes/policies.php';
require_once __DIR__.'/includes/room_presentation.php';
require_once 'config/db.php';
require_once 'includes/auth.php';

// Fetch available rooms with search filters
$type = $_GET['type'] ?? '';
$adults = intval($_GET['adults'] ?? 1);
$children = intval($_GET['children'] ?? 0);
$roomCount = intval($_GET['rooms'] ?? 1);

// Calculate required capacity per room (rough estimate)
$totalGuests = $adults + $children;
$requiredCapacity = ceil($totalGuests / max(1, $roomCount));

$where = ["r.status <> 'maintenance'"];
$params = [];

if ($type) {
    $where[] = "r.room_type = ?";
    $params[] = $type;
}

if ($requiredCapacity > 1) {
    $where[] = "r.capacity >= ?";
    $params[] = $requiredCapacity;
}

$whereSql = implode(' AND ', $where);
$stmt = $pdo->prepare("
    SELECT r.*, 
           COALESCE(AVG(rev.rating), 0) as avg_rating, 
           COUNT(rev.id) as review_count
    FROM reserva_rooms r
    LEFT JOIN reserva_reviews rev ON r.id = rev.room_id
    WHERE $whereSql
    GROUP BY r.id
    ORDER BY r.room_number ASC, r.id ASC
");
$stmt->execute($params);
$rooms = $stmt->fetchAll();

// Fetch gallery images for all rooms, ensuring front photo is first without duplicates
$galleryImages = [];
foreach ($rooms as $rm) {
    if (!empty($rm['image'])) {
        $galleryImages[$rm['id']][] = $rm['image'];
    }
}
$imgStmt = $pdo->query("SELECT room_id, image_url FROM reserva_room_images ORDER BY room_id, sort_order ASC, id ASC");
if ($imgStmt) {
    while ($img = $imgStmt->fetch(PDO::FETCH_ASSOC)) {
        $rid = $img['room_id'];
        if (!isset($galleryImages[$rid])) {
            $galleryImages[$rid] = [];
        }
        if (!in_array($img['image_url'], $galleryImages[$rid])) {
            $galleryImages[$rid][] = $img['image_url'];
        }
    }
}

// Fetch guest reviews for the landing page
$reviewsStmt = $pdo->query("
    SELECT rev.*, u.name, u.avatar, r.room_type, r.room_number
    FROM reserva_reviews rev
    JOIN reserva_users u ON rev.user_id = u.id
    JOIN reserva_rooms r ON rev.room_id = r.id
    ORDER BY rev.created_at DESC
    LIMIT 6
");
$guestReviews = $reviewsStmt->fetchAll(PDO::FETCH_ASSOC);

// Overall reviews summary
$statsStmt = $pdo->query("SELECT COALESCE(AVG(rating), 5.0) as avg_rating, COUNT(id) as total_reviews FROM reserva_reviews");
$reviewStats = $statsStmt->fetch(PDO::FETCH_ASSOC);
$hotelAvgRating = round(floatval($reviewStats['avg_rating'] ?? 5.0), 1);
$hotelTotalReviews = intval($reviewStats['total_reviews'] ?? 0);

// The tour remains available explicitly; it must not interrupt room booking.
unset($_SESSION['is_new_user']);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <?php require_once __DIR__ . '/includes/favicon.php'; echo reservaFaviconLinks(); ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="description" content="<?= htmlspecialchars(HOTEL_NAME) ?> — Hotel Reservation System. Experience luxury comfort and convenience. Book premium hotel rooms online with real-time availability.">
    <title><?= htmlspecialchars(HOTEL_NAME) ?></title>
    <!-- Favicon / Browser Tab Icon (Immediate Base64 + Fallback Links) -->
    <link rel="stylesheet" href="assets/css/style.css?v=<?= time() ?>">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/flatpickr/dist/flatpickr.min.css">
    <link rel="stylesheet" href="assets/vendor/driver/driver.css">
    <link rel="stylesheet" href="assets/css/guest.css?v=<?= time() ?>">
    <script src="assets/js/guest.js?v=4" defer></script>
    <link rel="stylesheet" href="assets/css/guest-reviews.css?v=1">
    <link rel="stylesheet" href="assets/css/room-cards.css?v=3">
    <link rel="stylesheet" href="assets/css/room-details.css?v=2">
    <link rel="stylesheet" href="assets/css/favorite-control.css?v=1">
    <script src="assets/js/room-details.js?v=2" defer></script>
    <script src="assets/js/guest-reviews.js?v=1" defer></script>
</head>
<body class="landing-page guest-page">

<?php include 'includes/guest_header.php'; ?>

<!-- Guest landing experience; the approved Rooms section below is unchanged. -->
<main id="guest-main">
<section class="guest-hero" aria-labelledby="guest-hero-title">
    <img class="guest-hero-photo" src="uploads/lobby.png" alt="RESERVA lobby with comfortable lounge seating" fetchpriority="high">
    <div class="guest-hero-content">
        <p class="guest-eyebrow">Boutique Hospitality</p>
        <h1 id="guest-hero-title">RESERVA</h1>
        <p class="guest-hero-heading">Experience the perfect blend<br>of comfort and elegance.</p>
        <p class="guest-hero-description">A welcoming place to slow down, settle in, and feel at home. Your next stay begins here.</p>
        <a href="#availability" class="guest-button guest-button-gold">Book Your Stay</a>
        <a href="#amenities" class="guest-hero-link">Explore Amenities</a>
    </div>
</section>

<!-- SEARCH BAR & TRUST GUARANTEE -->
<div class="container">
    <div class="search-bar reveal guest-availability" id="availability">
        <form method="GET" action="index.php">
            <div class="search-grid">
                <div class="form-group">
                    <label class="form-label" for="guest-check-in">Check-in Date</label>
                    <input type="date" id="guest-check-in" name="check_in" class="form-control" placeholder="MM/DD/YYYY" min="<?= date('Y-m-d') ?>" value="<?= $_GET['check_in'] ?? '' ?>">
                </div>
                <div class="form-group">
                    <label class="form-label" for="guest-check-out">Check-out Date</label>
                    <input type="date" id="guest-check-out" name="check_out" class="form-control" placeholder="MM/DD/YYYY" min="<?= date('Y-m-d', strtotime('+1 day')) ?>" value="<?= $_GET['check_out'] ?? '' ?>">
                </div>
                <div class="form-group">
                    <label class="form-label" for="guest-room-type">Room Type</label>
                    <select id="guest-room-type" name="type" class="form-control">
                        <option value="">All Types</option>
                        <option value="Standard" <?= ($_GET['type'] ?? '') === 'Standard' ? 'selected' : '' ?>>Standard</option>
                        <option value="Deluxe" <?= ($_GET['type'] ?? '') === 'Deluxe' ? 'selected' : '' ?>>Deluxe</option>
                        <option value="Suite" <?= ($_GET['type'] ?? '') === 'Suite' ? 'selected' : '' ?>>Suite</option>
                    </select>
                </div>
                <!-- GUESTS & ROOMS SELECTOR -->
                <div class="form-group guest-selector-wrap">
                    <label class="form-label">Guests & Rooms</label>
                    <div class="form-control guest-selector-trigger" id="guestSelectorTrigger" role="button" tabindex="0" aria-label="Choose guests and rooms" aria-expanded="false" aria-controls="guestPopover">
                        <div>
                            <div class="guest-summary-primary" id="guestSummaryAdults">1 adult</div>
                            <div class="guest-summary-secondary" id="guestSummaryRooms">1 room</div>
                        </div>
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"></polyline></svg>
                    </div>
                    
                    <div class="guest-popover card" id="guestPopover">
                        <div class="guest-row">
                            <div class="guest-label">
                                <strong>Room</strong>
                            </div>
                            <div class="guest-controls">
                                <button type="button" class="btn-guest-minus" data-target="rooms">-</button>
                                <span class="guest-count" id="count-rooms">1</span>
                                <button type="button" class="btn-guest-plus" data-target="rooms">+</button>
                            </div>
                        </div>
                        <div class="guest-row">
                            <div class="guest-label">
                                <strong>Adult</strong>
                                <span>Ages 18 or above</span>
                            </div>
                            <div class="guest-controls">
                                <button type="button" class="btn-guest-minus" data-target="adults">-</button>
                                <span class="guest-count" id="count-adults">1</span>
                                <button type="button" class="btn-guest-plus" data-target="adults">+</button>
                            </div>
                        </div>
                        <div class="guest-row">
                            <div class="guest-label">
                                <strong>Children</strong>
                                <span>Ages 0-17</span>
                            </div>
                            <div class="guest-controls">
                                <button type="button" class="btn-guest-minus" data-target="children">-</button>
                                <span class="guest-count" id="count-children">0</span>
                                <button type="button" class="btn-guest-plus" data-target="children">+</button>
                            </div>
                        </div>
                    </div>
                    <!-- Hidden inputs for form submission -->
                    <input type="hidden" name="rooms" id="input-rooms" value="<?= htmlspecialchars($_GET['rooms'] ?? '1') ?>">
                    <input type="hidden" name="adults" id="input-adults" value="<?= htmlspecialchars($_GET['adults'] ?? '1') ?>">
                    <input type="hidden" name="children" id="input-children" value="<?= htmlspecialchars($_GET['children'] ?? '0') ?>">
                </div>
                <button type="submit" class="btn-search">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
                    Search
                </button>
            </div>
        </form>
    </div>

</div>
<section class="guest-intro guest-band" id="experience">
    <div class="guest-container">
        <p class="guest-eyebrow">Experience RESERVA</p>
        <h2>A little more comfort.<br>A little more time for you.</h2>
        <p>Thoughtful spaces, welcoming service, and the freedom to enjoy your stay at your own pace. From your first reservation to your last morning, keep the details simple.</p>
    </div>
</section>

<!-- ROOMS -->
<div class="container section" id="rooms">
    <?php if (($_GET['booking_error'] ?? '') === 'room_unavailable'): ?>
        <p class="alert alert-info" role="alert">That room is no longer available for booking. Please choose another room below.</p>
    <?php endif; ?>
    <div class="section-header reveal rc-heading">
        <h2>Rooms for your stay</h2>
        <p><?= count($rooms) ?> room<?= count($rooms)===1?'':'s' ?> available for your stay</p>
    </div>
    
    <?php if (empty($rooms)): ?>
        <div class="alert alert-info text-center">No available rooms at the moment. Please check back later.</div>
    <?php else: ?>
    <div class="rooms-grid">
        <?php foreach ($rooms as $room):
            $roomId=(int)$room['id'];
            $roomTitle=(string)$room['room_type'].' Room';
            $roomView=reservaRoomPresentation($room);
            $imgCount=count($galleryImages[$roomId]??[]);
            $reviewCount=(int)$room['review_count'];
        ?>
        <div class="room-card-wrap reveal">
            <article class="card" aria-label="<?= htmlspecialchars($roomTitle.' '.$room['room_number'],ENT_QUOTES,'UTF-8') ?>">
                <div class="card-img">
                    <button type="button" class="rc-gallery-trigger" onclick="openGallery(<?= $roomId ?>)" aria-label="View photos of <?= htmlspecialchars($roomTitle.' '.$room['room_number'],ENT_QUOTES,'UTF-8') ?>">
                        <?php if(!empty($room['image'])): ?>
                        <img src="<?= htmlspecialchars($room['image'],ENT_QUOTES,'UTF-8') ?>" alt="<?= htmlspecialchars($roomTitle.' '.$room['room_number'],ENT_QUOTES,'UTF-8') ?>" loading="lazy" decoding="async" onload="this.classList.add('loaded')">
                        <?php else: ?>
                        <span class="room-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true"><path d="M3 21V7a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2v14M3 11h18M7 11V7m10 4V7M7 15h4m2 0h4"/></svg></span>
                        <?php endif; ?>
                        <?php if($imgCount>0): ?><span class="rc-photo-count"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M22 19V8a2 2 0 0 0-2-2h-4l-2-3h-4L8 6H4a2 2 0 0 0-2 2v11a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2Z"/><circle cx="12" cy="13" r="4"/></svg><?= $imgCount ?> photo<?= $imgCount===1?'':'s' ?></span><?php endif; ?>
                    </button>
                    <?= reservaFavoriteControl($roomId,$roomTitle.' '.$room['room_number']) ?>
                </div>
                <div class="card-body">
                    <div class="card-meta"><span class="room-number">Room <?= htmlspecialchars((string)$room['room_number']) ?></span><span class="availability-dot">Available</span></div>
                    <h3 class="card-title"><?= htmlspecialchars($roomTitle) ?></h3>
                    <div class="rc-review-row">
                        <?php if($reviewCount>0): ?>
                        <span class="room-reviews rc-review-button"><span class="rc-review-pill"><?= number_format((float)$room['avg_rating'],1) ?> · <?= $reviewCount ?> review<?= $reviewCount===1?'':'s' ?></span></span>
                        <?php else: ?><span class="rc-review-pill rc-unreviewed">Not yet reviewed</span><?php endif; ?>
                    </div>
                    <p class="card-desc"><?= htmlspecialchars((string)$room['description']) ?></p>
                    <p class="text-muted" style="font-size:13px;margin:8px 0">Complimentary breakfast for 2 included</p>
                    <div class="room-amenities" aria-label="Room features">
                        <ul class="rc-feature-list">
                            <?php foreach(array_slice($roomView['features'],0,3) as $feature): ?>
                            <li class="rc-feature"><?= reservaRoomFeatureIcon($feature['icon']) ?><span><?= htmlspecialchars($feature['label'],ENT_QUOTES,'UTF-8') ?></span></li>
                            <?php endforeach; ?>
                        </ul>
                        <?php if(count($roomView['features'])>3): ?><button type="button" class="rc-more-features" onclick="openRoomDetailsModal(<?= $roomId ?>)">+<?= count($roomView['features'])-3 ?> more features</button><?php endif; ?>
                    </div>
                    <div class="card-price-row">
                        <div class="card-price"><span class="rc-amount"><span class="currency"><?= CURRENCY_SYM ?></span><?= number_format((float)$room['price_per_night'],2) ?></span><span class="per-night">/ night</span></div>
                        <div class="card-actions-group"><button type="button" class="btn-card-details" onclick="openRoomDetailsModal(<?= $roomId ?>)" aria-label="View details of <?= htmlspecialchars($roomTitle.' '.$room['room_number'],ENT_QUOTES,'UTF-8') ?>">View details</button><a href="user/book.php?room_id=<?= $roomId ?>" class="btn-book" aria-label="Book <?= htmlspecialchars($roomTitle.' '.$room['room_number'],ENT_QUOTES,'UTF-8') ?>">Book now</a></div>
                    </div>
                </div>
            </article>
        </div>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>
</div>

<section class="guest-band guest-amenities" id="amenities">
    <div class="guest-container guest-editorial">
        <img src="assets/img/suite_room.png?v=1" alt="RESERVA Luxury Suite Room" loading="lazy" decoding="async">
        <div>
            <p class="guest-eyebrow">The comforts of your stay</p>
            <h2>Settle in.<br>We will take care of the details.</h2>
            <p>Make time for yourself, with hotel services close at hand.</p>
            <dl class="guest-amenity-list">
                <div><dt>Housekeeping</dt><dd>A fresh, comfortable space throughout your stay.</dd></div>
                <div><dt>Room service</dt><dd>Request service from the comfort of your room.</dd></div>
                <div><dt>Concierge &amp; front desk</dt><dd>A helping hand when you need it.</dd></div>
            </dl>
            <a class="guest-text-link" href="<?= isLoggedIn() ? 'user/dashboard.php#guest-services' : 'login.php' ?>">Manage your stay &rarr;</a>
        </div>
    </div>
</section>
<section class="guest-band guest-assurance" id="features">
    <div class="guest-container">
        <p class="guest-eyebrow">Stay with confidence</p>
        <h2>Simple from the very beginning.</h2>
        <div class="guest-assurance-grid">
            <div><h3>Find your room</h3><p>Explore available rooms and choose the right fit for your stay.</p></div>
            <div><h3>Pay securely</h3><p>Use the existing secure online checkout with your preferred payment option.</p></div>
            <div><h3>Keep everything together</h3><p>View reservations, payments, and service requests in your guest hub.</p></div>
        </div>
    </div>
</section>

<!-- GUEST REVIEWS -->
<?php include __DIR__ . '/includes/guest_reviews.php'; ?>
    </div>
</section>

<section class="guest-band guest-about" id="about">
    <div class="guest-container guest-about-layout">
        <p class="guest-eyebrow">About RESERVA</p>
        <div><h2>Hospitality that feels personal.</h2><p>At CIHM Hotel, a comfortable stay begins with a warm welcome. Whether you are visiting for a short break or a longer stay, RESERVA brings your room, reservation, and guest services together in one place.</p><a class="guest-text-link" href="#contact">Plan your visit &rarr;</a></div>
    </div>
</section>

<!-- FAQ -->
<section class="section guest-surround" id="faq" style="background:var(--card-bg);">
    <div class="container">
        <div class="section-header text-center">
            <h2>Frequently Asked Questions</h2>
            <p>Everything you need to know about your stay</p>
            <span class="gold-line centered"></span>
        </div>
        <div class="faq-container" style="max-width: 800px; margin: 0 auto;">
            <div class="faq-item reveal">
                <button class="faq-question">What are the check-in and check-out times? <span class="faq-icon">+</span></button>
                <div class="faq-answer">
                    <p>Standard check-in time is <?= date("g:i A", strtotime(CHECKIN_TIME)) ?>, and check-out is at <?= date("g:i A", strtotime(CHECKOUT_TIME)) ?>. Early check-in and late check-out are subject to availability.</p>
                </div>
            </div>
            <div class="faq-item reveal">
                <button class="faq-question">Can I request an early check-in or late check-out? <span class="faq-icon">+</span></button>
                <div class="faq-answer">
                    <p>Early check-in and late check-out are subject to room availability and may incur an additional fee. Please contact our front desk on the day of your arrival or departure to make a request.</p>
                </div>
            </div>
            <div class="faq-item reveal">
                <button class="faq-question">What is your cancellation policy? <span class="faq-icon">+</span></button>
                <div class="faq-answer">
                    <p><?= reservaPolicyEscape(reservaCancellationSummary()) ?></p>
                </div>
            </div>
            <div class="faq-item reveal">
                <button class="faq-question">What payment options are accepted? <span class="faq-icon">+</span></button>
                <div class="faq-answer">
                    <p>Payment options depend on the configured demonstration mode. Ask the project administrator to confirm the payment setup before continuing. Use sample information and provider test details only.</p>
                </div>
            </div>
            <div class="faq-item reveal">
                <button class="faq-question">Is complimentary breakfast included? <span class="faq-icon">+</span></button>
                <div class="faq-answer"><p>Yes. Complimentary breakfast for two is included with every room. Additional breakfast orders are charged separately.</p></div>
            </div>
            <div class="faq-item reveal">
                <button class="faq-question">Is parking available on-site? <span class="faq-icon">+</span></button>
                <div class="faq-answer">
                    <p>On-site parking is available. Please contact the front desk for availability and any applicable parking charges.</p>
                </div>
            </div>
        </div>
    </div>
</section>

<!-- FINAL CTA -->
<section class="final-cta guest-final" style="padding: 100px 0; background: url('assets/img/hero_bg.png') no-repeat center center; background-size: cover; position: relative; text-align: center; color: #fff;">
    <div style="position: absolute; inset: 0; background: rgba(15, 8, 30, 0.9);"></div>
    <div class="container" style="position: relative; z-index: 2; max-width: 800px;">
        <h2 style="font-family: var(--font-heading); font-size: clamp(36px, 5vw, 56px); margin-bottom: 24px; line-height: 1.1;">Ready for an Unforgettable Stay?</h2>
        <p style="color: rgba(255,255,255,0.8); font-size: 18px; margin-bottom: 48px; font-weight: 300;">Find your room, choose your dates, and look forward to a comfortable stay.</p>
        <a href="#rooms" class="guest-button guest-button-gold">Reserve Your Room Now</a>
    </div>
</section>

<!-- CONTACT US -->
<section class="section guest-surround" id="contact" style="background:var(--primary-bg);">
    <div class="container">
        <div class="section-header text-center">
            <h2>Contact Us</h2>
        
            <span class="gold-line centered"></span>
        </div>
        
        <div class="contact-grid">
            <div class="contact-info card reveal-left" style="padding: 40px;">
                <h3 style="color:var(--text-primary); margin-bottom:24px; font-family:var(--font-heading); font-size:28px;">Get in Touch</h3>
                <div style="display:flex; align-items:flex-start; gap:16px; margin-bottom:24px;">
                    <div style="background:var(--primary-soft); color:var(--accent); width:48px; height:48px; border-radius:50%; display:flex; align-items:center; justify-content:center; flex-shrink:0;">
                        <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M22 16.92v3a2 2 0 0 1-2.18 2 19.79 19.79 0 0 1-8.63-3.07 19.5 19.5 0 0 1-6-6 19.79 19.79 0 0 1-3.07-8.67A2 2 0 0 1 4.11 2h3a2 2 0 0 1 2 1.72 12.84 12.84 0 0 0 .7 2.81 2 2 0 0 1-.45 2.11L8.09 9.91a16 16 0 0 0 6 6l1.27-1.27a2 2 0 0 1 2.11-.45 12.84 12.84 0 0 0 2.81.7A2 2 0 0 1 22 16.92z"/></svg>
                    </div>
                    <div>
                        <strong style="display:block; color:var(--text-muted); font-size:14px; margin-bottom:4px;">Phone</strong>
                        <span style="color:var(--text-primary); font-size:16px; font-weight:500;"><?= htmlspecialchars(HOTEL_PHONE ?: 'Please contact us by email') ?></span>
                    </div>
                </div>
                <div style="display:flex; align-items:flex-start; gap:16px; margin-bottom:24px;">
                    <div style="background:var(--primary-soft); color:var(--accent); width:48px; height:48px; border-radius:50%; display:flex; align-items:center; justify-content:center; flex-shrink:0;">
                        <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M4 4h16c1.1 0 2 .9 2 2v12c0 1.1-.9 2-2 2H4c-1.1 0-2-.9-2-2V6c0-1.1.9-2 2-2z"/><polyline points="22,6 12,13 2,6"/></svg>
                    </div>
                    <div>
                        <strong style="display:block; color:var(--text-muted); font-size:14px; margin-bottom:4px;">Email</strong>
                        <span style="color:var(--text-primary); font-size:16px; font-weight:500;"><?= htmlspecialchars(HOTEL_EMAIL) ?></span>
                    </div>
                </div>
                <div style="display:flex; align-items:flex-start; gap:16px; margin-bottom:32px;">
                    <div style="background:var(--primary-soft); color:var(--accent); width:48px; height:48px; border-radius:50%; display:flex; align-items:center; justify-content:center; flex-shrink:0;">
                        <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 10c0 7-9 13-9 13s-9-6-9-13a9 9 0 0 1 18 0z"/><circle cx="12" cy="10" r="3"/></svg>
                    </div>
                    <div>
                        <strong style="display:block; color:var(--text-muted); font-size:14px; margin-bottom:4px;">Address</strong>
                        <span style="color:var(--text-primary); font-size:16px; font-weight:500; line-height:1.5;"><?= nl2br(htmlspecialchars(HOTEL_ADDRESS)) ?></span>
                    </div>
                </div></div>
            </div>
            
            <div class="contact-form card reveal-right" style="padding: 40px; display:flex; flex-direction:column; justify-content:center;">
                <h3 style="color:var(--text-primary); margin-bottom:8px; font-family:var(--font-heading); font-size:28px;">Send an Inquiry</h3>
                <p style="color:var(--text-muted); margin-bottom:32px; font-size:15px;">Need special arrangements or have questions about a reservation? Send us a message.</p>
                <form id="guest-inquiry" data-email="<?= htmlspecialchars(HOTEL_EMAIL) ?>">
                    <div class="form-group">
                        <label class="form-label" for="inquiry-name">Full Name</label>
                        <input id="inquiry-name" name="name" type="text" class="form-control" autocomplete="name" placeholder="E.g. John Doe" required>
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="inquiry-email">Email Address</label>
                        <input id="inquiry-email" name="email" type="email" class="form-control" autocomplete="email" placeholder="john@example.com" required>
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="inquiry-message">Message</label>
                        <textarea id="inquiry-message" name="message" class="form-control" placeholder="How can we help you?" rows="5" required style="resize: vertical;"></textarea>
                    </div>
                    <button type="submit" class="btn-primary" style="width: 100%; padding: 14px; font-size:16px; margin-top:8px;">Compose Email</button>
                    <p class="guest-inquiry-note">Opens a draft in your email app. Your message is sent when you send the email.</p>
                </form>
            </div>
        </div>
    </div>
</section>

</main>
<!-- FOOTER -->
<footer class="guest-footer">
    <div class="guest-container guest-footer-grid">
        <div><a class="guest-brand" href="index.php"><img src="assets/img/logo.png" alt="" width="36" height="36" loading="lazy" decoding="async"><?= htmlspecialchars(HOTEL_NAME) ?></a><p>Boutique hospitality. A comfortable stay, thoughtfully arranged.</p></div>
        <nav aria-label="Explore RESERVA"><h3>Explore</h3><a href="#rooms">Rooms</a><a href="#amenities">Amenities</a><a href="#about">About RESERVA</a><a href="#faq">Frequently Asked Questions</a></nav>
        <nav aria-label="Your stay"><h3>Your stay</h3><a href="user/dashboard.php">My Bookings</a><a href="user/dashboard.php#guest-services">Guest Requests</a><a href="user/transactions.php">Transaction History</a><a href="user/profile.php">My Account</a></nav>
        <div><h3>Contact</h3><p><?= nl2br(htmlspecialchars(HOTEL_ADDRESS)) ?></p><a href="mailto:<?= htmlspecialchars(HOTEL_EMAIL) ?>"><?= htmlspecialchars(HOTEL_EMAIL) ?></a><p><?= htmlspecialchars(HOTEL_PHONE) ?></p></div>
    </div>
    <div class="guest-container guest-footer-bottom rp-landing-footer"><span>&copy; <?= date('Y') ?> <?= htmlspecialchars(HOTEL_NAME) ?> · Academic demonstration.</span><?php reservaPolicyLinks(); ?></div>
</footer>

<!-- SCRIPTS -->
<script src="https://cdn.jsdelivr.net/npm/flatpickr"></script>
<script src="assets/vendor/driver/driver.js.iife.js"></script>
<script src="assets/js/guest-tour.js?v=1" defer></script>
<script src="assets/js/main.js?v=<?= time() ?>"></script>
<script>
    // Intersection Observer for feature cards fade-in
    (function() {
        const observer = new IntersectionObserver(function(entries) {
            entries.forEach(function(entry) {
                if (entry.isIntersecting) {
                    entry.target.classList.add('visible');
                    observer.unobserve(entry.target);
                }
            });
        }, { threshold: 0.15 });

        document.querySelectorAll('.feature-card').forEach(function(card) {
            observer.observe(card);
        });
    })();

    // Initialize premium date picker
    document.addEventListener('DOMContentLoaded', function() {
        if (typeof flatpickr === 'function') flatpickr("input[type=date]", {
            minDate: "today",
            altInput: true,
            altFormat: "F j, Y",
            dateFormat: "Y-m-d"
        });
        

    });
</script>

<!-- ROOM GALLERY MODAL -->
<div id="galleryModal" style="display:none;position:fixed;top:0;left:0;right:0;bottom:0;background:rgba(0,0,0,0.9);z-index:10000;align-items:center;justify-content:center;padding:20px;">
    <button onclick="closeGallery()" style="position:absolute;top:20px;right:24px;background:none;border:none;color:white;font-size:32px;cursor:pointer;z-index:10001;">&times;</button>
    <button id="galleryPrev" onclick="galleryNav(-1)" style="position:absolute;left:16px;top:50%;transform:translateY(-50%);background:rgba(255,255,255,0.15);border:none;color:white;font-size:28px;cursor:pointer;padding:12px 16px;border-radius:50%;backdrop-filter:blur(8px);z-index:10001;">&#8249;</button>
    <button id="galleryNext" onclick="galleryNav(1)" style="position:absolute;right:16px;top:50%;transform:translateY(-50%);background:rgba(255,255,255,0.15);border:none;color:white;font-size:28px;cursor:pointer;padding:12px 16px;border-radius:50%;backdrop-filter:blur(8px);z-index:10001;">&#8250;</button>
    <div style="text-align:center;max-width:900px;width:100%;">
        <img id="galleryImg" src="" alt="Room Photo" loading="lazy" decoding="async" style="max-width:100%;max-height:75vh;border-radius:12px;box-shadow:0 16px 48px rgba(0,0,0,0.4);">
        <div id="galleryCounter" style="color:rgba(255,255,255,0.7);margin-top:12px;font-size:14px;"></div>
    </div>
</div>

<!-- API-driven controls removed from this copy. -->

<?php
$clientRoomsData=[];
foreach($rooms as $r){
    $presentation=reservaRoomPresentation($r);
    $photos=array_values(array_filter($galleryImages[$r['id']]??[],fn($photo)=>is_string($photo)&&trim($photo)!==''));
    if(!empty($r['image'])){array_unshift($photos,$r['image']);$photos=array_values(array_unique($photos));}
    $clientRoomsData[(int)$r['id']]=[
        'id'=>(int)$r['id'],'room_number'=>(string)$r['room_number'],'room_type'=>(string)$r['room_type'],
        'price'=>number_format((float)$r['price_per_night'],2),'description'=>(string)($r['description']??''),
        'capacity'=>$presentation['capacity'],'amenities'=>$presentation['amenities'],'features'=>$presentation['features'],
        'photos'=>$photos,'avg_rating'=>number_format((float)($r['avg_rating']??0),1),'review_count'=>(int)($r['review_count']??0),
    ];
}
?>
<script type="application/json" id="roomDetailsData"><?= json_encode($clientRoomsData,JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_INVALID_UTF8_SUBSTITUTE) ?></script>

<!-- ROOM REVIEWS MODAL -->
<div id="roomReviewsModal" class="reserva-modal-backdrop" style="display:none; position:fixed; inset:0; background:rgba(0,0,0,0.65); backdrop-filter:blur(6px); z-index:9999; align-items:center; justify-content:center; padding:16px;">
    <div class="reserva-modal card" style="width:100%; max-width:580px; max-height:85vh; display:flex; flex-direction:column; border-radius:24px; overflow:hidden; box-shadow:0 24px 80px rgba(0,0,0,0.4); padding:0;">
        <div style="padding:22px 28px; border-bottom:1px solid var(--border); display:flex; align-items:center; justify-content:space-between; background:var(--card-bg);">
            <div>
                <h3 id="modalRoomTitle" style="font-family:var(--font-heading); font-size:22px; margin-bottom:4px; color:var(--text-primary);">Room Reviews</h3>
                <div id="modalRoomSubtitle" style="font-size:13px; color:var(--text-muted); display:flex; align-items:center; gap:8px;">
                    <!-- Avg score & count -->
                </div>
            </div>
            <button type="button" onclick="closeRoomReviewsModal()" style="background:none; border:none; color:var(--text-muted); cursor:pointer; padding:6px; border-radius:50%; display:flex; align-items:center; justify-content:center;" aria-label="Close modal">
                <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
            </button>
        </div>
        
        <div id="modalReviewsContent" style="padding:24px 28px; overflow-y:auto; flex:1; display:flex; flex-direction:column; gap:16px;">
            <div style="text-align:center; padding:40px 0; color:var(--text-muted);">Loading reviews...</div>
        </div>

        <div style="padding:16px 28px; border-top:1px solid var(--border); background:var(--card-bg); display:flex; justify-content:flex-end;">
            <button type="button" onclick="closeRoomReviewsModal()" class="btn-primary" style="padding:10px 24px; font-size:14px;">Close</button>
        </div>
    </div>
</div>

<?php include __DIR__.'/includes/room_details.php'; ?>
</body>
</html>
