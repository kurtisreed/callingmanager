<?php
/**
 * One-time setup for multi-ward hosting.
 *
 * Creates the control database's tables, the first stake admin login, and
 * registers the first ward (normally your existing ward's database) as
 * active. Guarded the same way as setup_first_user.php:
 *   - it only runs on admin.<APP_BASE_DOMAIN>,
 *   - it needs PLATFORM_ADMIN_BOOTSTRAP_TOKEN from .env,
 *   - and it refuses for good once any stake admin exists.
 */

require_once __DIR__ . '/session_bootstrap.php';
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/tenant.php';

header('X-Robots-Tag: noindex');

function h($s) { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }

$error = null;
$notice = null;
$done = false;
$warnings = [];
$form = [
    'admin_username' => '', 'ward_slug' => '', 'display_name' => '',
    'unit_number' => '', 'db_name' => '', 'db_user' => '',
];

$token = (string) Config::get('PLATFORM_ADMIN_BOOTSTRAP_TOKEN', '');
$control = null;

if (!tenant_is_multi_ward()) {
    $error = 'Multi-ward mode is off. Set CONTROL_DB_NAME and the other multi-ward settings in .env first.';
} elseif (!tenant_is_admin_host()) {
    http_response_code(404);
    $error = 'This page only runs on the stake admin address (admin.' . h(Config::get('APP_BASE_DOMAIN', '')) . ').';
} elseif (strlen($token) < 32) {
    $error = 'Set PLATFORM_ADMIN_BOOTSTRAP_TOKEN in .env to a random value of at least 32 characters.';
} else {
    try {
        tenant_key();
        $control = tenant_control_connection();
        $schema = file_get_contents(__DIR__ . '/schema/control_schema.sql');
        foreach (array_filter(array_map('trim', explode(';', preg_replace('/^--.*$/m', '', $schema)))) as $sql) {
            if (!$control->query($sql)) {
                throw new RuntimeException('Creating control tables failed: ' . $control->error);
            }
        }
        $count = (int) $control->query("SELECT COUNT(*) AS n FROM platform_admins")->fetch_assoc()['n'];
        if ($count > 0) {
            $error = 'Setup has already been completed. This page no longer does anything.';
        }
    } catch (Throwable $e) {
        error_log('bootstrap_control.php: ' . $e->getMessage());
        $error = 'Could not prepare the control database: ' . $e->getMessage();
    }
}

if (!$error && $_SERVER['REQUEST_METHOD'] === 'POST') {
    foreach ($form as $k => $_) {
        $form[$k] = trim((string) ($_POST[$k] ?? ''));
    }
    $adminPassword = (string) ($_POST['admin_password'] ?? '');
    $dbPassword    = (string) ($_POST['db_password'] ?? '');

    if (!csrf_validate($_POST['csrf_token'] ?? '')) {
        $error = 'Your session expired. Reload the page and try again.';
    } elseif (!hash_equals($token, (string) ($_POST['bootstrap_token'] ?? ''))) {
        $error = 'Incorrect bootstrap token.';
    } elseif (!preg_match('/^[A-Za-z0-9_.\-]{3,50}$/', $form['admin_username'])) {
        $error = 'Admin username: 3–50 letters, numbers, or . _ -';
    } elseif (strlen($adminPassword) < 12) {
        $error = 'Admin password must be at least 12 characters.';
    } elseif (!tenant_valid_slug($form['ward_slug'])) {
        $error = 'Ward address: lowercase letters, numbers and hyphens only (not "admin" or "www").';
    } elseif ($form['display_name'] === '' || strlen($form['display_name']) > 120) {
        $error = 'Ward name is required (up to 120 characters).';
    } elseif (!preg_match('/^[A-Za-z0-9_]{1,64}$/', $form['db_name']) || !preg_match('/^[A-Za-z0-9_]{1,64}$/', $form['db_user'])) {
        $error = 'Database name and user may only contain letters, numbers and underscores.';
    } elseif ($form['unit_number'] !== '' && !preg_match('/^[0-9]{1,20}$/', $form['unit_number'])) {
        $error = 'Unit number should be digits only.';
    } else {
        // Prove the ward's database login works and that it's an existing ward database.
        try {
            $ward = new mysqli(Config::get('DB_HOST', 'localhost'), $form['db_user'], $dbPassword, $form['db_name']);
            if ($ward->connect_error) {
                throw new RuntimeException($ward->connect_error);
            }
            $hasMembers = $ward->query("SHOW TABLES LIKE 'members'");
            if (!$hasMembers || $hasMembers->num_rows === 0) {
                $error = 'That database has no members table. Register your existing ward database here; new wards are added from the stake admin page.';
            }
            // The ward's login should only reach its own database.
            try {
                if (@$ward->select_db(Config::get('CONTROL_DB_NAME'))) {
                    $warnings[] = 'The ward database user can also open the control database. In cPanel, give each ward its own MySQL user with access to that ward\'s database only.';
                }
            } catch (Throwable $e) {
                // Access denied is what we want.
            }
            $ward->close();
        } catch (Throwable $e) {
            $error = 'Could not connect to the ward database with those details: ' . $e->getMessage();
        }

        if (!$error) {
            try {
                $control->begin_transaction();

                $hash = password_hash($adminPassword, PASSWORD_DEFAULT);
                $stmt = $control->prepare("INSERT INTO platform_admins (username, password_hash) VALUES (?, ?)");
                $stmt->bind_param('ss', $form['admin_username'], $hash);
                $stmt->execute();
                $stmt->close();

                $enc  = tenant_encrypt_secret($dbPassword);
                $unit = $form['unit_number'] === '' ? null : $form['unit_number'];
                $stmt = $control->prepare(
                    "INSERT INTO wards (slug, display_name, unit_number, db_name, db_user, db_password_enc, status)
                     VALUES (?, ?, ?, ?, ?, ?, 'active')"
                );
                $stmt->bind_param('ssssss', $form['ward_slug'], $form['display_name'], $unit, $form['db_name'], $form['db_user'], $enc);
                $stmt->execute();
                $stmt->close();

                $control->commit();
                $done = true;
                error_log("bootstrap_control.php: created stake admin '{$form['admin_username']}' and registered ward '{$form['ward_slug']}'");
            } catch (Throwable $e) {
                $control->rollback();
                error_log('bootstrap_control.php insert failed: ' . $e->getMessage());
                $error = 'Saving failed: ' . $e->getMessage();
            }
        }
    }
}

if ($control) {
    $control->close();
}
$base = (string) Config::get('APP_BASE_DOMAIN', '');
$showForm = !$done && ($error === null || $_SERVER['REQUEST_METHOD'] === 'POST') && $control !== null
    && strpos((string) $error, 'already been completed') === false;
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Ward Manager — Multi-ward setup</title>
<style>
    body { margin: 0; background: #f0f4f8; font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Arial, sans-serif; color: #1e293b; }
    main { max-width: 560px; margin: 32px auto; background: #fff; border: 1px solid #e2e8f0; border-radius: 8px; padding: 28px 32px; }
    h1 { margin: 0 0 6px; font-size: 22px; color: #0c2238; }
    h2 { margin: 24px 0 8px; font-size: 16px; color: #0c2238; }
    p { line-height: 1.5; color: #475569; margin: 0 0 12px; }
    label { display: block; font-weight: 600; font-size: 14px; margin: 12px 0 4px; }
    input { width: 100%; box-sizing: border-box; padding: 10px; font-size: 15px; border: 1px solid #cbd5e1; border-radius: 6px; }
    .hint { font-size: 13px; color: #475569; font-weight: 400; }
    button { margin-top: 20px; background: #0c2238; color: #fff; border: 0; border-radius: 6px; padding: 12px 18px; font-size: 15px; font-weight: 600; cursor: pointer; }
    .error { background: #fef2f2; border: 1px solid #fecaca; color: #991b1b; padding: 10px 12px; border-radius: 6px; margin: 12px 0; }
    .ok { background: #f0fdf4; border: 1px solid #bbf7d0; color: #166534; padding: 10px 12px; border-radius: 6px; margin: 12px 0; }
    .warn { background: #fffbeb; border: 1px solid #fde68a; color: #92400e; padding: 10px 12px; border-radius: 6px; margin: 12px 0; }
</style>
</head>
<body>
<main>
    <h1>Multi-ward setup</h1>
    <p>One-time setup: creates your stake admin login and registers your existing ward.</p>

    <?php if ($error): ?><div class="error" role="alert"><?= h($error) ?></div><?php endif; ?>
    <?php foreach ($warnings as $w): ?><div class="warn"><?= h($w) ?></div><?php endforeach; ?>

    <?php if ($done): ?>
        <div class="ok">Done. Your ward is now served at <strong>https://<?= h($form['ward_slug']) ?>.<?= h($base) ?></strong>.</div>
        <p>Next: remove <code>PLATFORM_ADMIN_BOOTSTRAP_TOKEN</code> from <code>.env</code>. This page has switched itself off.</p>
    <?php elseif ($showForm): ?>
        <form method="post" autocomplete="off">
            <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">

            <label for="bootstrap_token">Bootstrap token <span class="hint">(PLATFORM_ADMIN_BOOTSTRAP_TOKEN from .env)</span></label>
            <input type="password" id="bootstrap_token" name="bootstrap_token" required>

            <h2>Your stake admin login</h2>
            <label for="admin_username">Username</label>
            <input type="text" id="admin_username" name="admin_username" required value="<?= h($form['admin_username']) ?>">
            <label for="admin_password">Password <span class="hint">(at least 12 characters)</span></label>
            <input type="password" id="admin_password" name="admin_password" required minlength="12" autocomplete="new-password">

            <h2>Your existing ward</h2>
            <label for="ward_slug">Address <span class="hint">(the part before .<?= h($base) ?>, e.g. kimberly1st)</span></label>
            <input type="text" id="ward_slug" name="ward_slug" required pattern="[a-z0-9-]+" value="<?= h($form['ward_slug']) ?>">
            <label for="display_name">Ward name</label>
            <input type="text" id="display_name" name="display_name" required value="<?= h($form['display_name']) ?>">
            <label for="unit_number">Unit number <span class="hint">(optional)</span></label>
            <input type="text" id="unit_number" name="unit_number" inputmode="numeric" value="<?= h($form['unit_number']) ?>">
            <label for="db_name">Database name</label>
            <input type="text" id="db_name" name="db_name" required value="<?= h($form['db_name']) ?>">
            <label for="db_user">Database user <span class="hint">(with access to this database only)</span></label>
            <input type="text" id="db_user" name="db_user" required value="<?= h($form['db_user']) ?>">
            <label for="db_password">Database password</label>
            <input type="password" id="db_password" name="db_password" required>

            <button type="submit">Set up</button>
        </form>
    <?php endif; ?>
</main>
</body>
</html>
