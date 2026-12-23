<?php
// Front door. Resolve the ward first, so an unknown or disabled subdomain
// gets the "not available" page rather than the app shell.
require_once __DIR__ . '/tenant.php';
current_tenant();

header('Content-Type: text/html; charset=utf-8');
readfile(__DIR__ . '/index.html');
