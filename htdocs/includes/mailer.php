<?php
/**
 * External mail delivery is disabled in the API-free package.
 * Email-dependent actions return false so the application never contacts SMTP.
 */
function sendEmail($to, $toName, $subject, $body, $attachments = []): bool {
    error_log('Email delivery is disabled in this API-free copy.');
    return false;
}

function sendBookingConfirmation($pdo, $reservationId): bool {
    return false;
}

function sendCancellationEmail($pdo, $reservationId): bool {
    return false;
}
