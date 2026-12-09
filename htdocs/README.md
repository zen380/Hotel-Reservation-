# RESERVA local setup

This copy has no external service integrations or JSON/AJAX API endpoints. Google sign-in, online payments, email delivery, map embeds, and API-driven interactive controls have been disabled. Payments must be arranged at the front desk.

## Run with XAMPP

1. Copy the extracted folder into C:\xampp\htdocs.
2. Start Apache and MySQL in XAMPP.
3. Create a MySQL database named reserva. The database schema backup is not included in this ZIP; import your existing RESERVA schema backup through phpMyAdmin.
4. Set local database values in config/db.php if your XAMPP setup differs from localhost / root / blank password / reserva.
5. Open http://localhost/RESERVA/ in a browser.

Change sample/admin passwords before using real guest data.
