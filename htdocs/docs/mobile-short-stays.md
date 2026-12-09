# Mobile layouts and short-stay bookings

This update is implemented in the local source. The live website and production database have not been changed.

## Installation

1. Export a backup of the existing hotel database and keep a copy of the current website files.
2. Install the migration before replacing the application pages. Choose **one** method:
   - In phpMyAdmin, select the existing hotel database and import `migrations/20261023_short_stays.sql`.
   - With command-line PHP on the server, run `php migrations/20261023_short_stays.php` from the website root. It uses the existing database configuration.
3. Upload the changed and new application files into the corresponding folders in the existing website. Keep the existing `config/db.php`, uploads and vendor libraries. The update archive contains only changed/new files under `htdocs/`.
4. Sign in as an administrator and open **Settings → Stay Policies**. Create a package, enter its whole-hour duration and a price for each eligible room type, then activate it. No real prices or packages are enabled automatically.
5. The cleaning interval starts at 30 minutes and can be edited under Stay Policies. Housekeeping must also mark a room clean before check-in.
6. Check a guest booking, staff walk-in, room calendar and receipt on the deployed site. The migration and upload have not been run against production by this implementation.

Both migration formats can be rerun. They add tables/columns and fill missing overnight timestamps without rewriting existing reservation totals or payments. Keep the added schema when rolling back application files; retain the backup and do not remove short-stay records.

## Booking behavior

- Phone and tablet navigation uses a labeled drawer below 1200px. Phones show a compact operational overview; reservation details stay closed until opened.
- Short stays are available online and at the front desk, 24/7, including across midnight. Packages cover 1–24 whole hours, with explicit prices per room type.
- Online arrivals keep their reserved checkout time. Today's walk-ins start from actual check-in. Future staff bookings use the selected arrival time.
- Booking prices, package names, duration, start/end times and cleaning intervals are saved with the reservation. Later price/policy changes do not recalculate existing bookings.
- Availability checks include overnight bookings, short stays, cleaning intervals, physical occupancy and active unpaid checkout holds. Holds expire after 15 minutes. Expired pending records remain visible for staff review but do not reserve inventory.
- Online quotes include the existing guest tax/discount/add-on rules. Walk-in quotes preserve the existing walk-in tax treatment. Daily/nightly add-ons are charged once per short-stay package.
- A verified payment is recorded once. If its slot was taken or expired before payment returned, the paid booking stays pending with a staff-review flag. It does not confirm overlapping occupancy. Staff must arrange a suitable booking or use the existing refund process; guests are told not to pay again.
- Future reservations do not mark the room physically occupied. Actual check-in does. Staff checkout still marks the room used for housekeeping.
- Receipts, guest accounts, calendars and reservation details show exact times and hours. Short-stay booked revenue, bookings and occupied hours have a separate summary; overnight room-night measures exclude short stays.
- Automatic extensions are not included.

## Verification

Run automated checks only against a separate local QA database, never the live database. The MySQL tests require `RESERVA_TEST_DSN` containing a database name with `_qa_`, plus optional `RESERVA_TEST_USER` and `RESERVA_TEST_PASSWORD`.

```text
php tests/short_stays_test.php
php tests/stay_concurrency_test.php
php tests/admin_security_test.php
php tests/password_reset_test.php
php tests/discount_verification_test.php
```

The short-stay tests use connection-local temporary fixtures. The concurrency test requires migrated permanent QA tables and synthetic guest/room records. It uses two database connections to verify room locking and competing-booking rejection.

The browser suite requires Playwright and a local QA copy with synthetic `admin@qa.test` and `guest@qa.test` accounts. `RESERVA_TEST_URL` defaults to `http://127.0.0.1:8810`; external/production URLs are rejected. `RESERVA_QA_PASSWORD` supplies the test account password. Reset synthetic booking fixtures before rerunning the complete suite. `RESERVA_QA_LAYOUT_ONLY=1` runs layout checks without creating new bookings.

```text
node tests/mobile_layout.cjs
```

The browser suite checks 320, 375, 390, 430, 768, 820, 1024, 1180 and 1366px widths, including tablet portrait and landscape. It exercises a midnight-crossing guest short stay, an overnight booking, an immediate walk-in, collapsed reservation panels, drawer focus and page overflow. These are Chromium/Edge touch simulations, not physical Safari/iPhone/iPad tests. Live PayMongo charging and production email delivery are not exercised; settlement is covered with verified-payment fixtures.

PNG receipt generation requires the PHP GD extension, as the existing receipt feature did. It was enabled for the local PNG render check.

The existing discount-verification test fails at `Missing claimant rejected` in both the original and updated source: the current system's `discountNeedsVerification()` always returns false. This update preserves that existing policy rather than re-enabling it. Security and password-reset regression suites are checked separately.

The complete changed/added file inventory is in `changed-files-mobile-short-stays.md`.


## Completed local verification

- 43 short-stay and quote checks passed.
- Two real MySQL connection/locking checks passed.
- Existing admin-security suite: 37 checks passed. Password-reset suite: 28 checks passed.
- Browser suite: 17 scenarios passed across the nine listed screen sizes.
- Additional checks verified drawer labels after a saved collapsed desktop preference, 16px/44px mobile fields, paid-review account/receipt messaging and receipt ownership checks.
- PHP and SQL migrations were rerun against isolated legacy-schema fixtures; existing dates, totals and custom overnight times were preserved.
- A short-stay PNG receipt was rendered and visually reviewed; its confirmation email was generated in local log-only mode.
- Project syntax checks passed for PHP and JavaScript sources. The pre-existing discount-suite failure described above remains unchanged.
