<?php
/**
 * Apply pending schema migrations to every ward database (command line).
 * On hosting without SSH, use the stake admin page's "Apply schema updates".
 *
 *   php migrate_wards.php
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('This script can only be run from the command line.');
}
require_once __DIR__ . '/ward_schema_lib.php';

if (!tenant_is_multi_ward()) {
    fwrite(STDERR, "Multi-ward mode is off (CONTROL_DB_NAME is not set).\n");
    exit(1);
}

$failed = false;
foreach (wards_migrate_all() as $slug => $r) {
    if ($r['error']) {
        $failed = true;
        echo "$slug: FAILED" . ($r['failed'] ? " at {$r['failed']}" : '') . " - {$r['error']}\n";
    } else {
        echo "$slug: " . ($r['applied'] ? 'applied ' . implode(', ', $r['applied']) : 'up to date') . "\n";
    }
    if ($r['error'] && $r['applied']) {
        echo "    (applied before the failure: " . implode(', ', $r['applied']) . ")\n";
    }
}
exit($failed ? 1 : 0);
