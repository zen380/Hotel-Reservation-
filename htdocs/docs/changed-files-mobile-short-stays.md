# Files changed: mobile layouts and short stays

23 existing application files modified; 14 new files added. All paths below are relative to the website’s `htdocs/` folder.

The live website and production database were not changed. `config/db.php` is unchanged and is not included in the update archive.

## Modified files

| File | Change |
|---|---|
| `admin/ajax_get_room_calendar.php` | Exact stay times and multi-stay calendar cells. |
| `admin/ajax_reservations.php` | Stay times, package totals, review flags and reference search. |
| `admin/ajax_room_drawer.php` | Hour-based stay details and current availability context. |
| `admin/analytics.php` | Separate short-stay summaries and overnight room-night measures. |
| `admin/dashboard.php` | Compact overview, immediate availability, urgent actions and short-stay summary. |
| `admin/occupancy.php` | Short-stay revenue allocation, occupied hours and overnight metrics. |
| `admin/reports.php` | Time-aware reservation exports and duration labels. |
| `admin/reservations.php` | Collapsed details, responsive filters, time/price labels and locked staff actions. |
| `admin/room_board.php` | Timed stay displays and multiple short stays per day. |
| `admin/settings.php` | Package management and cleaning-interval configuration. |
| `admin/sidebar.php` | Drawer controls, shared asset versions and tablet notification docking. |
| `admin/walkin.php` | Short-stay booking, atomic room assignment, cash validation and native date fallback. |
| `assets/css/admin.css` | Responsive drawer, compact dashboard, touch controls, filters, cards and safe areas. |
| `assets/js/admin.js` | Drawer accessibility/focus, filter expansion and mobile table labels. |
| `includes/discount_verification.php` | Inventory locking and housekeeping/time checks at check-in; existing discount policy preserved. |
| `includes/mailer.php` | Package charges, exact times and the correct PNG receipt attachment path. |
| `index.php` | Future booking access for rooms without treating future reservations as current occupancy. |
| `receipt_generator.php` | Hour-based PNG receipts using saved charges and recorded payments. |
| `user/book.php` | Guest short stays, server quotes, inventory locking and checkout holds. |
| `user/dashboard.php` | Hour-based guest records, safe payment updates and paid-review messaging. |
| `user/invoice.php` | Shared payment settlement, exact stay/charge details and receipt ownership checks. |
| `user/payment_success.php` | Shared settlement, correct confirmation/review states and short-stay details. |
| `user/transactions.php` | Exact start/end times and durations in transaction history. |

## Added files

| File | Purpose |
|---|---|
| `assets/css/stays.css` | Guest/staff booking controls, quote states and safe-area styling. |
| `assets/js/stays.js` | Live server quotes, availability, checkout display and stale-response protection. |
| `docs/changed-files-mobile-short-stays.md` | This complete changed/added file inventory. |
| `docs/mobile-short-stays.md` | Installation, booking rules, migration choices and verification notes. |
| `includes/api_stays.php` | Authenticated availability and quote endpoint. |
| `includes/stay_controls.php` | Shared overnight/short-stay form controls. |
| `includes/stay_packages_admin.php` | Validated package creation/editing and room-type prices. |
| `includes/stay_payment_return.php` | Shared verified gateway-return handling; no fabricated fallback payments. |
| `includes/stays.php` | Shared quoting, immutable snapshots, interval conflicts, locking and idempotent settlement. |
| `migrations/20261023_short_stays.php` | Repeatable command-line migration. |
| `migrations/20261023_short_stays.sql` | Repeatable phpMyAdmin/MySQL migration. |
| `tests/mobile_layout.cjs` | Local-only booking and responsive browser scenarios. |
| `tests/short_stays_test.php` | 43 isolated stay/quote/payment regression checks. |
| `tests/stay_concurrency_test.php` | Two-connection inventory-locking checks. |

## Before uploading

Import the supplied database migration first, then upload the changed/new application files. Configure real package prices in Settings → Stay Policies; none are enabled automatically. Read `mobile-short-stays.md` for the steps and verification results.

The archive contains these application files only. Local QA databases, synthetic data, credentials, logs and baseline backups are excluded.
