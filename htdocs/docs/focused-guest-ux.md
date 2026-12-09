# RESERVA focused guest UX update

Implemented locally on October 23, 2026. The existing visual style, photographs,
admin pages, booking services and payment policies are retained.

## What changed

- Request Service uses the existing primary button in the current-stay card and
  at the top of Manage Booking. The selected reservation and room appear in the
  form. Upcoming bookings have Contact Hotel instead. The duplicate action in
  Documents has been removed.
- Guests must be checked in and own the reservation. The server rechecks this
  when submitting, locks the reservation during submission, and accepts only
  active, guest-visible, unarchived catalog services. Service routing and Normal
  response estimates come from the catalog. Urgent estimates are 10 minutes;
  Emergency estimates are 5 minutes. These are estimates, not guarantees.
- Requests start without a selected service. Review requires an explicit choice.
  Review/Edit retains selections and notes. The modal has one scrolling body,
  reachable Close and Review/Submit controls, keyboard focus containment, Escape,
  and focus restoration. Errors retain the draft; unavailable stays show a visible
  page error. Successful requests show their number and status. Session tokens
  prevent duplicate submission retries; notifications and requests save together.
- Hotel Directory now places its heading above the full-width two-column links.
  Failed avatar images show initials. Long hotel names fit narrow headers.
- The no-upcoming-stay card is shorter. Landing room-card padding, content gaps,
  wrapping, and action target sizes are consistent. Photos, badges, colors, fonts,
  card shapes and the landing booking flow have not been redesigned.
- Desktop Profile & Settings has section navigation and one existing card visible
  at a time. Mobile keeps the existing accordion. One form retains unsaved changes
  between sections; unchecked preferences and reverted changes are tracked.
  Validation reveals the relevant section. Focused inputs stay above the Save bar.
- Gender, Province/State and City were removed because the existing database does
  not save them. Selecting a photo previews it; Save Changes saves it with the
  profile. Uploads accept JPG, PNG and WebP up to 5 MB. Failed saves keep text edits.
  Appearance and the header use the same existing browser theme preference.
- The shared modal-profile script now intercepts only forms that declare its
  AJAX endpoint, allowing the full Profile page's Save Changes action to work.

## Exact application file list

Updated (9):

1. `assets/css/guest.css` — guest layout, menu, dialog and profile UX rules.
2. `assets/css/style.css` — scoped landing room-card spacing and touch targets.
3. `assets/js/guest.js` — service validation, review, retry guard and focus handling.
4. `assets/js/theme.js` — restrict the modal save handler to its intended form.
5. `includes/guest_header.php` — avatar fallback markup.
6. `index.php` — shared guest script cache version only.
7. `user/dashboard.php` — service entry points, server validation and request form.
8. `user/profile.php` — section structure, one save flow, removed fields, photo handling.
9. `user/transactions.php` — shared guest asset cache versions only.

Added (4):

10. `assets/js/guest-profile.js` — settings navigation, draft tracking, photo preview.
11. `includes/guest_services.php` — catalog filtering and transactional request service.
12. `tests/guest_services_test.php` — command-line-only isolated database checks.
13. `docs/focused-guest-ux.md` — this change, verification and installation report.

No application files were deleted. No database migration is required.

## Verification

- PHP syntax: all seven added/changed PHP files passed.
- JavaScript syntax: all three added/changed JavaScript files passed.
- Guest service tests: 24 checks passed against an isolated MySQL QA database,
  using connection-local temporary tables. Covered ownership, checked-in status,
  hidden/archived/inactive services, changed catalogs, estimates, routing, notes,
  rejected submissions and staff notifications.
- Browser tests: 107 checks passed in local Edge/Chromium with synthetic QA data.
  Covered submission and replay, stale-service errors, explicit service choice,
  priority estimates, Review/Edit, request numbers, drawer/modal focus, profile
  section navigation, retained edits, unchecked preferences, validation, saving,
  photo preview and upload, failed saves, shared theme, dark selection contrast, initials fallback, compact
  empty state, long names/amounts, menu scrolling, and focused-input visibility.
- Layout widths: 320, 375, 390, 430, 768, 820, 1024, 1180 and 1440 pixels.
  Additional tablet checks: 1024x768, 1180x820, 820x1180 and 768x1024. A 390x420
  reduced viewport verified dialog controls with limited vertical space.
- Existing short-stay regression tests: 43 passed, including overnight pricing,
  midnight crossing, cleaning boundaries, expired holds and payment retries.
- Existing real database concurrency tests: 2 passed.
- Main browser suite reported no JavaScript exceptions. No production database,
  production deployment, real payment or real guest account was used for testing.

Previews use synthetic QA records and existing fallback imagery. Physical iOS
Safari and real on-screen keyboards were not available; viewport checks use Edge.
The new service test can be rerun with PHP CLI and RESERVA_TEST_DSN pointing to an
isolated database whose name contains `_qa_`. Never run QA suites on production.

## Upload instructions

1. Keep a backup of the current website files.
2. In File Manager, open the actual website folder containing `index.php`, `admin`,
   `assets`, `includes` and `user` (normally the domain's `htdocs` folder).
3. Upload `reserva-focused-ux-update.zip` there using Zip & Extract. Leave
   “Extract to folder” blank. Merge existing folders and replace matching files.
4. This ZIP has no extra `htdocs` wrapper. Upload all its files together, including
   the two new JavaScript/PHP helpers. Do not replace the entire website directory.
5. Keep the existing `config/db.php`, uploads and other files. They are not in this
   update ZIP. No SQL import or database change is needed.
6. Refresh the browser cache, then check a checked-in booking's Request Service
   action and Profile & Settings. Current production files have not been changed
   by this local implementation.

To roll back, restore the nine overwritten files from the hosting backup. The
four added files can remain unused or be removed individually. No database
rollback is needed; saved guest requests and profile changes remain normal data.
