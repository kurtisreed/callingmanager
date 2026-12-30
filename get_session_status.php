<?php
// Lets the frontend check for an existing valid session on page load
// (e.g. after a refresh) without forcing a login prompt. Unlike other
// protected endpoints, an unauthenticated request here is not an error —
// skip the auto-401 behavior and report status instead.
$skip_auto_auth = true;
require_once __DIR__ . '/auth_required.php';

header('Content-Type: application/json');

// The ward's name is shown on the login screen too. It isn't sensitive: the
// subdomain already says which ward this is.
if (!isAuthenticated()) {
    echo json_encode([
        'authenticated' => false,
        'ward_name'     => current_tenant()['display_name'],
    ]);
    exit;
}

echo json_encode([
    'authenticated' => true,
    'username'      => $_SESSION['username'] ?? null,
    'display_name'  => $_SESSION['display_name'] ?? null,
    'role'          => $_SESSION['role'] ?? null,
    'csrf_token'    => csrf_token(),
    'ward_name'     => current_tenant()['display_name'],
]);
?>
