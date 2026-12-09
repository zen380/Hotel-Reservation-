# Guest UX refresh

## Scope

Updated the landing page, guest dashboard, account navigation, profile presentation,
and payment-history presentation. Admin pages, the shared style.css file, the approved
Rooms section, galleries, booking form, payment integration, database schema, and
backend request handlers are unchanged.

Guest-only presentation lives in assets/css/guest.css and assets/js/guest.js.
The four updated pages share includes/guest_header.php. Keep future guest overrides
scoped to these surfaces so they do not restyle the approved Rooms section or admin.

## Audit and changes

- Replaced the split hero, competing badges, and automatic introductory tour with
  an existing hotel photograph, a clear hotel name, and an availability CTA.
- Reused the existing availability form and its field names. Added accessible labels
  and keyboard support without changing its filtering or booking logic.
- Replaced guest statistics and the crowded sticky toolbar with the current or
  nearest upcoming stay, reservation/payment details, and four quick links.
- Preserved booking filters, reservation drawers, cancellation controls, invoices,
  and the service catalog. Added a frontend request review step and a visible request
  list using data already retrieved by the existing reservation drawers.
- Exposed account, payment history, guest requests, and notifications on mobile.
  Notifications reuse the existing API and read actions.
- Improved focus handling, modal keyboard behavior, touch targets, narrow layouts,
  dark-mode contrast, and reduced-motion support.
- Replaced the inquiry form's simulated success alert with a clearly labelled email
  draft. It opens the guest's email app; it does not claim a message was delivered.
- Removed footer links that had no destination and reused real account/contact links.

## Verification

- PHP syntax checks passed for every changed PHP file; guest.js syntax check passed.
- Browser checks covered landing, dashboard, profile, and transaction history at
  1440, 834, 390, and 320 pixel widths. No page overflow or JavaScript exceptions
  remained in these checks.
- Compared 447 elements in the Rooms section against the original at all four
  widths. Markup and checked computed styles were identical.
- Confirmed the original PHP backend preambles and shared stylesheet are unchanged.
- Exercised account menus, notifications, booking filters, reservation drawers,
  service request review/edit, keyboard guest selection, and reduced-motion mode.
- Confirmed unauthenticated account access redirects to login and the existing
  booking page opens from a room link.
- Checked the notification mark-all request with a browser interception so no
  existing notification state was changed.

No live booking, payment, cancellation, profile update, or guest request was submitted.
Payment completion and other database-writing flows were not end-to-end tested.
