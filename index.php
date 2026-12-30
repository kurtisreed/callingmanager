<?php
// Front door. Resolve the ward first, so an unknown or disabled subdomain
// gets the "not available" page rather than the app shell.
require_once __DIR__ . '/tenant.php';

if (tenant_is_multi_ward() && tenant_is_admin_host()) {
    header('Location: platform_admin.php', true, 302);
    exit;
}
current_tenant();

header('Content-Type: text/html; charset=utf-8');

// Security headers for the app page (also set in .htaccess for other files).
// The CSP limits scripts to this site and the two CDNs the page uses, and
// stops page scripts sending data anywhere but this site (connect-src,
// img-src). 'unsafe-inline' is still needed for the page's inline onclick
// handlers, so output escaping in script.js remains the main XSS defence.
header("Content-Security-Policy: default-src 'self'; "
    . "script-src 'self' 'unsafe-inline' https://cdn.jsdelivr.net https://cdnjs.cloudflare.com; "
    . "worker-src 'self' blob: https://cdnjs.cloudflare.com; "
    . "style-src 'self' 'unsafe-inline' https://fonts.googleapis.com; "
    . "font-src 'self' https://fonts.gstatic.com; "
    . "img-src 'self' data:; "
    . "connect-src 'self'; "
    . "object-src 'none'; base-uri 'self'; form-action 'self'; frame-ancestors 'none'");
header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
readfile(__DIR__ . '/index.html');
