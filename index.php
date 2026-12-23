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
readfile(__DIR__ . '/index.html');
