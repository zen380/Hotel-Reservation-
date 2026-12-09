<?php
require_once '../includes/auth.php';
requireLogin();
?>
<!doctype html>
<html lang="en">
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Payment Confirmation</title>
<link rel="stylesheet" href="../assets/css/style.css">
<body class="app-page">
  <main style="max-width:600px;margin:48px auto;padding:24px">
    <h1>Payment confirmation unavailable</h1>
    <p>This copy has no online payment service. Check your booking status or contact the hotel front desk.</p>
    <p><a href="dashboard.php#my-bookings">Back to My Bookings</a></p>
  </main>
</body>
</html>
