<?php
/** Download responses only. Caller must first authorize the reservation owner/token. */
function receiptDownloadError(int $status, string $message, string $viewUrl, string $linkLabel = 'Open invoice'): void {
    require_once __DIR__ . '/favicon.php';
    http_response_code($status);
    header('Content-Type: text/html; charset=UTF-8');
    header('Cache-Control: private, no-store');
    header('X-Content-Type-Options: nosniff');
    $text = htmlspecialchars($message, ENT_QUOTES, 'UTF-8');
    $url = htmlspecialchars($viewUrl, ENT_QUOTES, 'UTF-8');
    $label = htmlspecialchars($linkLabel, ENT_QUOTES, 'UTF-8');
    echo '<!doctype html><html lang="en"><head>' . reservaFaviconLinks('../') . '<meta name="viewport" content="width=device-width,initial-scale=1"><title>Receipt download — RESERVA</title></head>'
        . '<main style="max-width:560px;margin:12vh auto;padding:24px;font:16px/1.6 system-ui,sans-serif"><h1 style="font-size:24px">Receipt download</h1><p>'
        . $text . '</p><a href="' . $url . '">' . $label . '</a></main></html>';
}

function sendReceiptPng(PDO $pdo, int $reservationId, string $viewUrl): void {
    $bufferLevel = ob_get_level();
    try {
        $paid = $pdo->prepare("SELECT COALESCE(SUM(amount), 0) FROM reserva_payments WHERE reservation_id = ? AND status='paid'");
        $paid->execute([$reservationId]);
        if ((float)$paid->fetchColumn() <= 0) {
            receiptDownloadError(409, 'No confirmed payment is recorded yet. Open your invoice to check the payment status before downloading a receipt.', $viewUrl);
            return;
        }
        // Keep warnings out of the image response; never fall through into HTML or printing.
        ob_start();
        require_once __DIR__ . '/../receipt_generator.php';
        $png = generateReceiptPng($pdo, $reservationId);
        while (ob_get_level() > $bufferLevel) ob_end_clean();
        if (!is_string($png) || substr($png, 0, 8) !== "\x89PNG\r\n\x1a\n") {
            throw new RuntimeException('Receipt renderer did not return a PNG.');
        }
    } catch (Throwable $error) {
        while (ob_get_level() > $bufferLevel) ob_end_clean();
        error_log('Receipt PNG generation failed for reservation ' . $reservationId);
        receiptDownloadError(503, 'The receipt image is temporarily unavailable. Please try the download again, or open your invoice and use Print / Save PDF.', $viewUrl);
        return;
    }
    $ref = (defined('RES_PREFIX') ? RES_PREFIX : 'RES-') . str_pad($reservationId, 6, '0', STR_PAD_LEFT);
    $filename = preg_replace('/[^A-Za-z0-9_-]/', '_', 'RESERVA_Receipt_' . $ref) . '.png';
    header('Content-Type: image/png');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Content-Length: ' . strlen($png));
    header('Cache-Control: private, no-store');
    header('Pragma: no-cache');
    header('X-Content-Type-Options: nosniff');
    echo $png;
}
