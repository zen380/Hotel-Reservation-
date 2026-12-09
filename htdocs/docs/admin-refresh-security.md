# Admin refresh and settings protection

## Scope
- Admin-only visual layer: `assets/css/admin.css`, `assets/js/admin.js`, tables, responsive navigation and existing modal accessibility. The original sidebar styling is preserved; the added Today at RESERVA dashboard band has been removed.
- `admin/profile.php` remains the settings URL and delegates to `admin/settings.php`.
- Six sections: My Account, Hotel Information, Stay Policies, Payments & Billing, Security and Change History.
- Appearance previews Light, Dark and System immediately. System follows operating-system changes; saving the preference still requires PIN verification, and Discard restores the saved preference.
- Password changes appear only in Security and use a password-only review. Current-password and PIN verification are still required before saving.
- Guest appearance, approved guest room cards, availability calculations, payment requests and reservation business rules are unchanged.
- Booking and walk-in identity updates now explicitly skip administrator accounts. Reservation processing still runs normally. Administrator identity edits must use protected settings.

## Installation and enrollment
Run `C:/xampp/php/php.exe migrations/20260919_admin_security.php` once per deployment. This was applied to the local XAMPP database. The migration is CLI-only and idempotent; no page executes schema changes.

Each administrator opens Settings > Security, confirms their existing password, and chooses a six-digit PIN. No default PIN is assigned. The recovery code is displayed once. Store it in a password manager. Reset requires the account password AND that code, and rotates both the PIN and recovery code. There is no password-only reset or shared master PIN.

A PIN is an additional knowledge secret, not MFA and not message encryption. Prefer stronger MFA/passkeys for production administrative access.

## Write protocol
1. POST Review Changes with a session CSRF token. Validate an allowlisted section and fields.
2. Store a ten-minute server-side draft bound to the administrator, session, security version, current password fingerprint and exact old/new values. New passwords are hashed before entering the draft; raw PINs and passwords are not persisted.
3. POST Verify & Save with the draft ID and PIN. Password/email changes also require the current password. Email changes require verification of the new address after authenticating with the existing PIN/password.
4. Lock security/account/settings records and check current database role, rate limit, draft expiry/version, and stale values. Save changes and audit record in a single transaction. No browser-provided replacement fields are accepted at commit.
5. Consume the draft, advance the security version, rotate session ID/CSRF token, and update current-session profile data.

Failed verification persists across sessions and new drafts. Five failures lock settings verification for 15 minutes. Email sends have a 60-second account cooldown, with five-minute codes; resends invalidate earlier codes and do not reset attempt limits. Test mail logging cannot expose verification codes because email verification refuses MAIL_TEST_MODE.

PIN and recovery secrets use PHP password hashing. Recovery codes contain 128 random bits. Audit entries omit passwords, PINs, recovery secrets and their hashes. Successful changes, PIN enrollment/change/recovery, failures and locks are recorded with UTC time and request IP. Audit history is viewable by administrators; the application provides no edit/delete action.

## Integration safeguards
- Administrator roles are rechecked against the database on each admin request.
- Existing guest profile and shared profile-update endpoints cannot modify an administrator account.
- Session cookies use HttpOnly, SameSite=Lax, strict session IDs, and Secure when directly served over HTTPS. Login rotates the session ID.
- Avatar drafts accept validated JPG/PNG images up to 2 MB and 4096 pixels; files are written with random names only after verification.
- Local Chart.js 4.4.8 is bundled with its license for reproducible admin charts.

## Verification
Correction checks: 37 isolated security assertions passed. Browser checks passed for theme previews, operating-system changes, discard, PIN-verified preference persistence, password-only Security forms, rejected incorrect passwords, verified password changes, and unchanged original sidebar styles. Settings and dashboard layouts were checked at 1440, 834, 390 and 320 pixels in dark mode, with the dashboard also checked in light mode; no horizontal overflow or JavaScript errors were found.

Local results: 31 isolated security assertions passed; 45 admin page/viewport combinations returned successfully without horizontal overflow or JavaScript/PHP errors, plus two HTTP bypass checks. Browser enrollment, incorrect-PIN rejection, verified account save, audit history and recovery passed. Dashboard canvases rendered nonblank at 1440, 834, 390 and 320 pixels; room add/edit dialogs and history search passed. Guest availability controls and the four-step tour also passed at four widths.

`C:/xampp/php/php.exe tests/admin_security_test.php` creates connection-local temporary tables that shadow production tables, then discards them automatically. It covers enrollment, CSRF, incorrect PIN, rate limiting, expiry/replay, account binding, payload tampering, concurrency conflicts, current-password requirements, email-code verification, recovery rotation, role checks and audit redaction.

Browser QA covers desktop/tablet/mobile pages, navigation, original room add/edit dialogs without submitting changes, chart rendering, and history filters. The full PIN setup/review/save/recovery workflow is tested with a temporary QA administrator that is removed afterward. No live reservation, refund, guest request or payment is submitted by these checks. New-address SMTP delivery is not exercised against a real inbox; the verification gate is covered with isolated test state.

## Deployment cautions
This is a settings-focused security change, not a complete penetration test or a production-security certification. Use HTTPS, protect session storage and database backups, replace the local root database connection with least-privilege credentials, and remove public development/migration utilities before deployment. Existing embedded mail/payment credentials should be moved to secure environment configuration and rotated through the provider; this change does not rotate them. Recovery without the saved code needs an independently documented identity-verification procedure handled by the system owner, not an application bypass.
