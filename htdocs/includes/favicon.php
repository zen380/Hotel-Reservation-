<?php
/** Shared tab icon markup. Pass ../ from user/admin documents, or '' at root. */
function reservaFaviconLinks(string $base = ''): string {
    $png = htmlspecialchars($base . 'assets/img/favicon-32x32.png?v=20261024', ENT_QUOTES, 'UTF-8');
    $ico = htmlspecialchars($base . 'favicon.ico?v=20261024', ENT_QUOTES, 'UTF-8');
    $touch = htmlspecialchars($base . 'assets/img/logo.png?v=20261024', ENT_QUOTES, 'UTF-8');
    return '<link rel="icon" type="image/png" sizes="32x32" href="' . $png . '">' . "\n"
        . '<link rel="shortcut icon" type="image/x-icon" href="' . $ico . '">' . "\n"
        . '<link rel="apple-touch-icon" href="' . $touch . '">' . "\n";
}
