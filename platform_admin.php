<?php
/**
 * Stake Admin: add wards, hand out setup links, enable or disable wards,
 * and apply schema updates to every ward.
 *
 * Served only at admin.<APP_BASE_DOMAIN>. It sees counts about each ward
 * (members, users, last login), never ward records themselves.
 */

require_once __DIR__ . '/session_bootstrap.php';
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/ward_schema_lib.php';
require_once __DIR__ . '/RateLimiter.php';

header('X-Frame-Options: DENY');
header('X-Robots-Tag: noindex');
header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store');

if (!tenant_is_multi_ward() || !tenant_is_admin_host()) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    exit('Not found');
}

const SETUP_LINK_DAYS = 7;

function h($s) { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }

function flash($type, $message) {
    $_SESSION['pa_flash'][] = ['type' => $type, 'message' => $message];
}

function redirect_back() {
    header('Location: ' . strtok($_SERVER['REQUEST_URI'], '?'), true, 303);
    exit;
}

/** https://<slug>.<base>, keeping the port and scheme of this request (for local testing). */
function ward_url($slug) {
    $https = !empty($_SERVER['HTTPS']) && strtolower($_SERVER['HTTPS']) !== 'off'
        || strtolower($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
    $port = '';
    if (preg_match('/:(\d+)$/', (string) $_SERVER['HTTP_HOST'], $m)) {
        $port = ':' . $m[1];
    }
    return ($https ? 'https' : 'http') . '://' . $slug . '.' . trim(Config::get('APP_BASE_DOMAIN'), '.') . $port;
}

/** A new single-use setup token: returns [raw token for the link, hash to store]. */
function new_setup_token() {
    $raw = bin2hex(random_bytes(32));
    return [$raw, hash('sha256', $raw)];
}

/**
 * The expiry the database just stored for this ward's link. Expiry is set
 * and checked with MySQL's clock only, so PHP's timezone can't shift it.
 */
function setup_link_expiry(mysqli $control, $slug) {
    $stmt = $control->prepare("SELECT setup_token_expires FROM wards WHERE slug = ?");
    $stmt->bind_param('s', $slug);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ? $row['setup_token_expires'] : null;
}

function load_ward(mysqli $control, $wardId) {
    $stmt = $control->prepare("SELECT * FROM wards WHERE ward_id = ?");
    $stmt->bind_param('i', $wardId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row;
}

function ward_user_count(array $ward) {
    $conn = ward_connect_row($ward);
    $n = (int) $conn->query("SELECT COUNT(*) FROM users")->fetch_row()[0];
    $conn->close();
    return $n;
}

try {
    $control = tenant_control_connection();
} catch (Throwable $e) {
    error_log('platform_admin.php: ' . $e->getMessage());
    http_response_code(500);
    exit('The control database is unavailable.');
}

// --- Who is signed in -------------------------------------------------------

$timeout = (int) Config::get('SESSION_TIMEOUT_MINUTES', 60) * 60;
$adminId = null;
if (!empty($_SESSION['pa_admin_id'])) {
    $fresh = time() - (int) ($_SESSION['pa_last'] ?? 0) <= $timeout;
    $sameIp = ($_SESSION['pa_ip'] ?? '') === ($_SERVER['REMOTE_ADDR'] ?? '');
    if ($fresh && $sameIp) {
        $adminId = (int) $_SESSION['pa_admin_id'];
        $_SESSION['pa_last'] = time();
    } else {
        unset($_SESSION['pa_admin_id'], $_SESSION['pa_username'], $_SESSION['pa_last'], $_SESSION['pa_ip']);
        if (!$fresh) {
            flash('error', 'You were signed out after a period of inactivity.');
        }
    }
}

// --- Actions ----------------------------------------------------------------

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string) ($_POST['action'] ?? '');

    if (!csrf_validate($_POST['csrf_token'] ?? '')) {
        flash('error', 'Your session expired. Please try again.');
        redirect_back();
    }

    if ($action === 'login') {
        $ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
        $limiter = new RateLimiter(
            $control,
            (int) Config::get('RATE_LIMIT_MAX_ATTEMPTS', 5),
            (int) Config::get('RATE_LIMIT_WINDOW_MINUTES', 15),
            (int) Config::get('RATE_LIMIT_LOCKOUT_MINUTES', 30)
        );
        $rate = $limiter->checkRateLimit($ip);
        if ($rate['blocked']) {
            flash('error', 'Too many failed sign-in attempts. Try again in ' . ceil($rate['remaining_lockout'] / 60) . ' minute(s).');
            redirect_back();
        }

        $username = (string) ($_POST['username'] ?? '');
        $password = (string) ($_POST['password'] ?? '');
        $stmt = $control->prepare("SELECT admin_id, username, password_hash FROM platform_admins WHERE username = ?");
        $stmt->bind_param('s', $username);
        $stmt->execute();
        $admin = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        // Same work whether or not the username exists.
        $dummy = '$2y$10$IbvrGTLHSLQJeH9DaF4RO.R7zY6Dieg5HlowyohUNGK47h105Sy7m';
        $ok = password_verify($password, $admin ? $admin['password_hash'] : $dummy) && $admin;

        if (!$ok) {
            $limiter->recordAttempt($ip, $_SERVER['HTTP_USER_AGENT'] ?? 'Unknown', false);
            error_log("Stake admin sign-in failed for '$username' from $ip");
            flash('error', 'Incorrect username or password.');
            redirect_back();
        }

        $limiter->resetAttempts($ip);
        session_regenerate_id(true);
        csrf_rotate();
        $_SESSION['pa_admin_id'] = (int) $admin['admin_id'];
        $_SESSION['pa_username'] = $admin['username'];
        $_SESSION['pa_last'] = time();
        $_SESSION['pa_ip'] = $ip;
        $stmt = $control->prepare("UPDATE platform_admins SET last_login = NOW() WHERE admin_id = ?");
        $stmt->bind_param('i', $admin['admin_id']);
        $stmt->execute();
        $stmt->close();
        error_log("Stake admin '{$admin['username']}' signed in from $ip");
        redirect_back();
    }

    if ($adminId === null) {
        flash('error', 'Please sign in.');
        redirect_back();
    }

    if ($action === 'logout') {
        unset($_SESSION['pa_admin_id'], $_SESSION['pa_username'], $_SESSION['pa_last'], $_SESSION['pa_ip']);
        session_regenerate_id(true);
        redirect_back();
    }

    if ($action === 'add_ward') {
        $f = [];
        foreach (['slug', 'display_name', 'unit_number', 'db_name', 'db_user'] as $k) {
            $f[$k] = trim((string) ($_POST[$k] ?? ''));
        }
        $f['slug'] = strtolower($f['slug']);
        $dbPassword = (string) ($_POST['db_password'] ?? '');
        $_SESSION['pa_add_form'] = $f; // refill the form if this fails

        $error = null;
        if (!tenant_valid_slug($f['slug'])) {
            $error = 'Address: lowercase letters, numbers and hyphens (not "admin" or "www").';
        } elseif ($f['display_name'] === '' || strlen($f['display_name']) > 120) {
            $error = 'Ward name is required (up to 120 characters).';
        } elseif ($f['unit_number'] !== '' && !preg_match('/^[0-9]{1,20}$/', $f['unit_number'])) {
            $error = 'Unit number should be digits only.';
        } elseif (!preg_match('/^[A-Za-z0-9_]{1,64}$/', $f['db_name']) || !preg_match('/^[A-Za-z0-9_]{1,64}$/', $f['db_user'])) {
            $error = 'Database name and user may only contain letters, numbers and underscores.';
        } elseif ($f['db_name'] === Config::get('CONTROL_DB_NAME')) {
            $error = 'That is the control database, not a ward database.';
        } else {
            $stmt = $control->prepare("SELECT slug, db_name FROM wards WHERE slug = ? OR db_name = ?");
            $stmt->bind_param('ss', $f['slug'], $f['db_name']);
            $stmt->execute();
            $clash = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if ($clash) {
                $error = $clash['slug'] === $f['slug']
                    ? 'A ward with that address already exists.'
                    : 'Ward "' . $clash['slug'] . '" already uses that database.';
            }
        }

        $ward = null;
        if (!$error) {
            try {
                $ward = new mysqli(Config::get('DB_HOST', 'localhost'), $f['db_user'], $dbPassword, $f['db_name']);
                if ($ward->connect_error) {
                    throw new RuntimeException($ward->connect_error);
                }
                $ward->set_charset('utf8mb4');
            } catch (Throwable $e) {
                $error = 'Could not connect with that database name, user and password: ' . $e->getMessage();
                $ward = null;
            }
        }

        // The ward's MySQL user must reach only its own database.
        if (!$error) {
            $others = array_column($control->query("SELECT db_name FROM wards")->fetch_all(MYSQLI_ASSOC), 'db_name');
            $others[] = Config::get('CONTROL_DB_NAME');
            foreach ($others as $db) {
                $reachable = false;
                try {
                    $reachable = $ward->select_db($db);
                } catch (Throwable $e) {
                    // Access denied: what we want.
                }
                if ($reachable) {
                    $error = 'The user ' . $f['db_user'] . ' can also open the database ' . $db
                        . '. In cPanel, give each ward its own MySQL user with access to its own database only.';
                    break;
                }
            }
            if (!$error) {
                $ward->select_db($f['db_name']);
            }
        }

        if (!$error) {
            try {
                ward_provision_new($ward);
            } catch (Throwable $e) {
                $error = 'Building the ward database failed: ' . $e->getMessage();
            }
        }

        if (!$error) {
            [$raw, $hash] = new_setup_token();
            try {
                $enc  = tenant_encrypt_secret($dbPassword);
                $unit = $f['unit_number'] === '' ? null : $f['unit_number'];
                $stmt = $control->prepare(
                    "INSERT INTO wards (slug, display_name, unit_number, db_name, db_user, db_password_enc,
                                        status, setup_token_hash, setup_token_expires)
                     VALUES (?, ?, ?, ?, ?, ?, 'pending_setup', ?, DATE_ADD(NOW(), INTERVAL " . SETUP_LINK_DAYS . " DAY))"
                );
                $stmt->bind_param('sssssss', $f['slug'], $f['display_name'], $unit, $f['db_name'], $f['db_user'], $enc, $hash);
                $stmt->execute();
                $stmt->close();
            } catch (Throwable $e) {
                ward_drop_all_tables($ward); // so the same database can be used on a retry
                $error = 'Saving the ward failed: ' . $e->getMessage();
            }
        }

        if ($ward) {
            $ward->close();
        }

        if ($error) {
            flash('error', $error);
        } else {
            unset($_SESSION['pa_add_form']);
            error_log("Stake admin '{$_SESSION['pa_username']}' added ward '{$f['slug']}'");
            flash('ok', $f['display_name'] . ' was added. Send this setup link to the ward\'s bishop.');
            $_SESSION['pa_link'] = ['ward' => $f['display_name'], 'url' => ward_url($f['slug']) . '/setup_first_user.php?token=' . $raw, 'expires' => setup_link_expiry($control, $f['slug'])];
        }
        redirect_back();
    }

    if ($action === 'new_setup_link') {
        $ward = load_ward($control, (int) ($_POST['ward_id'] ?? 0));
        if (!$ward || $ward['status'] !== 'pending_setup') {
            flash('error', 'A setup link is only for a ward that hasn\'t been set up yet.');
            redirect_back();
        }
        [$raw, $hash] = new_setup_token();
        $stmt = $control->prepare(
            "UPDATE wards SET setup_token_hash = ?, setup_token_expires = DATE_ADD(NOW(), INTERVAL " . SETUP_LINK_DAYS . " DAY)
             WHERE ward_id = ?"
        );
        $stmt->bind_param('si', $hash, $ward['ward_id']);
        $stmt->execute();
        $stmt->close();
        error_log("Stake admin '{$_SESSION['pa_username']}' issued a new setup link for '{$ward['slug']}'");
        flash('ok', 'New setup link for ' . $ward['display_name'] . '. Any earlier link no longer works.');
        $_SESSION['pa_link'] = ['ward' => $ward['display_name'], 'url' => ward_url($ward['slug']) . '/setup_first_user.php?token=' . $raw, 'expires' => setup_link_expiry($control, $ward['slug'])];
        redirect_back();
    }

    if ($action === 'set_status') {
        $ward = load_ward($control, (int) ($_POST['ward_id'] ?? 0));
        $to = (string) ($_POST['to'] ?? '');
        if (!$ward || !in_array($to, ['enable', 'disable'], true)) {
            flash('error', 'Unknown ward or action.');
            redirect_back();
        }
        if ($to === 'disable') {
            $status = 'disabled';
        } else {
            // Back to active if someone can sign in, otherwise it still needs setting up.
            try {
                $status = ward_user_count($ward) > 0 ? 'active' : 'pending_setup';
            } catch (Throwable $e) {
                flash('error', 'Could not reach ' . $ward['display_name'] . '\'s database: ' . $e->getMessage());
                redirect_back();
            }
        }
        $stmt = $control->prepare("UPDATE wards SET status = ? WHERE ward_id = ?");
        $stmt->bind_param('si', $status, $ward['ward_id']);
        $stmt->execute();
        $stmt->close();
        error_log("Stake admin '{$_SESSION['pa_username']}' set ward '{$ward['slug']}' to $status");
        flash('ok', $ward['display_name'] . ($status === 'disabled' ? ' is disabled.' : ' is enabled.'));
        redirect_back();
    }

    if ($action === 'migrate_all') {
        $results = wards_migrate_all();
        error_log("Stake admin '{$_SESSION['pa_username']}' applied schema updates");
        foreach ($results as $slug => $r) {
            if ($r['error']) {
                flash('error', $slug . ': ' . ($r['failed'] ? 'stopped at ' . $r['failed'] . ': ' : '') . $r['error']
                    . ($r['applied'] ? ' (applied first: ' . implode(', ', $r['applied']) . ')' : ''));
            } elseif ($r['applied']) {
                flash('ok', $slug . ': applied ' . implode(', ', $r['applied']));
            }
        }
        if (!array_filter($results, function ($r) { return $r['error'] || $r['applied']; })) {
            flash('ok', 'Every ward was already up to date.');
        }
        redirect_back();
    }

    flash('error', 'Unknown action.');
    redirect_back();
}

// --- Page data --------------------------------------------------------------

$flashes = $_SESSION['pa_flash'] ?? [];
$link = $_SESSION['pa_link'] ?? null;
$addForm = $_SESSION['pa_add_form'] ?? ['slug' => '', 'display_name' => '', 'unit_number' => '', 'db_name' => '', 'db_user' => ''];
unset($_SESSION['pa_flash'], $_SESSION['pa_link'], $_SESSION['pa_add_form']);

$wards = [];
$pendingTotal = 0;
if ($adminId !== null) {
    $sql = "SELECT *, (setup_token_expires IS NULL OR setup_token_expires <= NOW()) AS link_expired
            FROM wards ORDER BY display_name";
    foreach ($control->query($sql)->fetch_all(MYSQLI_ASSOC) as $w) {
        $w['stats'] = null;
        $w['stats_error'] = null;
        try {
            $conn = ward_connect_row($w);
            $w['stats'] = [
                'members'    => (int) $conn->query("SELECT COUNT(*) FROM members WHERE status NOT IN ('moved','deceased')")->fetch_row()[0],
                'users'      => (int) $conn->query("SELECT COUNT(*) FROM users")->fetch_row()[0],
                'last_login' => $conn->query("SELECT MAX(last_login) FROM users")->fetch_row()[0],
                'pending'    => count(ward_pending_migrations($conn)),
            ];
            $pendingTotal += $w['stats']['pending'];
            $conn->close();
        } catch (Throwable $e) {
            $w['stats_error'] = $e->getMessage();
        }
        $w['link_expired'] = $w['status'] === 'pending_setup' && (int) $w['link_expired'] === 1;
        $wards[] = $w;
    }
}
$control->close();
$base = trim(Config::get('APP_BASE_DOMAIN'), '.');
$statusLabel = ['active' => 'Active', 'pending_setup' => 'Waiting for setup', 'disabled' => 'Disabled'];
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Stake Admin — Ward Manager</title>
<style>
    body { margin: 0; background: #f0f4f8; font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Arial, sans-serif; color: #1e293b; }
    header { background: #0c2238; color: #fff; padding: 14px 24px; display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 12px; }
    header h1 { margin: 0; font-size: 20px; }
    header form { margin: 0; }
    main { max-width: 1100px; margin: 24px auto; padding: 0 16px; }
    section { background: #fff; border: 1px solid #e2e8f0; border-radius: 8px; padding: 20px 24px; margin-bottom: 20px; }
    h2 { margin: 0 0 12px; font-size: 17px; color: #0c2238; }
    p { line-height: 1.5; color: #475569; margin: 0 0 12px; }
    .table-wrap { overflow-x: auto; }
    table { border-collapse: collapse; width: 100%; font-size: 14px; }
    th, td { text-align: left; padding: 10px 8px; border-bottom: 1px solid #e2e8f0; vertical-align: top; }
    th { color: #475569; font-weight: 600; font-size: 13px; }
    .muted { color: #475569; font-size: 13px; }
    .badge { display: inline-block; border-radius: 999px; padding: 2px 10px; font-size: 12px; font-weight: 600; }
    .badge-active { background: #dcfce7; color: #166534; }
    .badge-pending_setup { background: #fef3c7; color: #92400e; }
    .badge-disabled { background: #e2e8f0; color: #334155; }
    label { display: block; font-weight: 600; font-size: 14px; margin: 12px 0 4px; }
    .hint { font-weight: 400; color: #475569; font-size: 13px; }
    input[type=text], input[type=password] { width: 100%; box-sizing: border-box; padding: 9px 10px; font-size: 15px; border: 1px solid #cbd5e1; border-radius: 6px; }
    .grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(240px, 1fr)); gap: 0 20px; }
    button { background: #0c2238; color: #fff; border: 0; border-radius: 6px; padding: 9px 16px; font-size: 14px; font-weight: 600; cursor: pointer; }
    button.secondary { background: #fff; color: #0c2238; border: 1px solid #0c2238; }
    header button { background: transparent; border: 1px solid #5b7391; }
    .row-actions { display: flex; flex-wrap: wrap; gap: 6px; }
    .row-actions form { margin: 0; }
    .row-actions button { padding: 6px 10px; font-size: 13px; }
    .msg { padding: 10px 12px; border-radius: 6px; margin-bottom: 10px; }
    .msg-ok { background: #f0fdf4; border: 1px solid #bbf7d0; color: #166534; }
    .msg-error { background: #fef2f2; border: 1px solid #fecaca; color: #991b1b; }
    .link-box { background: #f8fafc; border: 1px solid #cbd5e1; border-radius: 6px; padding: 12px; word-break: break-all; font-family: ui-monospace, Menlo, monospace; font-size: 13px; }
    ol { margin: 0 0 4px; padding-left: 20px; color: #475569; line-height: 1.6; }
    .login { max-width: 360px; margin: 64px auto; }
</style>
</head>
<body>
<?php if ($adminId === null): ?>
<main class="login">
    <section>
        <h1 style="margin:0 0 4px;font-size:22px;color:#0c2238">Stake Admin</h1>
        <p>Ward Manager administration</p>
        <?php foreach ($flashes as $f): ?><div class="msg msg-<?= h($f['type']) ?>" role="alert"><?= h($f['message']) ?></div><?php endforeach; ?>
        <form method="post">
            <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
            <input type="hidden" name="action" value="login">
            <label for="username">Username</label>
            <input type="text" id="username" name="username" required autocomplete="username" autofocus>
            <label for="password">Password</label>
            <input type="password" id="password" name="password" required autocomplete="current-password">
            <p style="margin-top:16px"><button type="submit">Sign in</button></p>
        </form>
    </section>
</main>
<?php else: ?>
<header>
    <h1>Ward Manager · Stake Admin</h1>
    <form method="post">
        <span class="muted" style="color:#cde2f4;margin-right:10px"><?= h($_SESSION['pa_username']) ?></span>
        <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
        <input type="hidden" name="action" value="logout">
        <button type="submit">Sign out</button>
    </form>
</header>
<main>
    <?php foreach ($flashes as $f): ?><div class="msg msg-<?= h($f['type']) ?>" role="<?= $f['type'] === 'error' ? 'alert' : 'status' ?>"><?= h($f['message']) ?></div><?php endforeach; ?>

    <?php if ($link): ?>
    <section>
        <h2>Setup link for <?= h($link['ward']) ?></h2>
        <p>This is the only time it's shown. It works once, and expires <?= h(date('M j, Y g:i A', strtotime($link['expires']))) ?>.</p>
        <div class="link-box"><?= h($link['url']) ?></div>
    </section>
    <?php endif; ?>

    <section>
        <h2>Wards</h2>
        <?php if (!$wards): ?>
            <p>No wards yet.</p>
        <?php else: ?>
        <div class="table-wrap">
        <table>
            <thead><tr><th>Ward</th><th>Status</th><th>Members</th><th>Users</th><th>Last sign-in</th><th>Actions</th></tr></thead>
            <tbody>
            <?php foreach ($wards as $w): ?>
                <tr>
                    <td>
                        <strong><?= h($w['display_name']) ?></strong><?= $w['unit_number'] ? ' <span class="muted">(' . h($w['unit_number']) . ')</span>' : '' ?><br>
                        <span class="muted"><?= h($w['slug']) ?>.<?= h($base) ?></span>
                    </td>
                    <td>
                        <span class="badge badge-<?= h($w['status']) ?>"><?= h($statusLabel[$w['status']]) ?></span>
                        <?php if ($w['status'] === 'pending_setup'): ?>
                            <br><span class="muted"><?= $w['link_expired'] ? 'No working setup link' : 'Link expires ' . h(date('M j', strtotime($w['setup_token_expires']))) ?></span>
                        <?php endif; ?>
                    </td>
                    <?php if ($w['stats_error']): ?>
                        <td colspan="3" class="muted" style="color:#991b1b">Database unreachable: <?= h($w['stats_error']) ?></td>
                    <?php else: ?>
                        <td><?= (int) $w['stats']['members'] ?></td>
                        <td><?= (int) $w['stats']['users'] ?></td>
                        <td class="muted"><?= $w['stats']['last_login'] ? h(date('M j, Y', strtotime($w['stats']['last_login']))) : 'Never' ?></td>
                    <?php endif; ?>
                    <td>
                        <div class="row-actions">
                            <?php if ($w['status'] === 'pending_setup'): ?>
                            <form method="post">
                                <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
                                <input type="hidden" name="action" value="new_setup_link">
                                <input type="hidden" name="ward_id" value="<?= (int) $w['ward_id'] ?>">
                                <button type="submit" class="secondary">New setup link</button>
                            </form>
                            <?php endif; ?>
                            <form method="post">
                                <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
                                <input type="hidden" name="action" value="set_status">
                                <input type="hidden" name="ward_id" value="<?= (int) $w['ward_id'] ?>">
                                <?php if ($w['status'] === 'disabled'): ?>
                                    <input type="hidden" name="to" value="enable">
                                    <button type="submit" class="secondary">Enable</button>
                                <?php else: ?>
                                    <input type="hidden" name="to" value="disable">
                                    <button type="submit" class="secondary" aria-label="Disable <?= h($w['display_name']) ?>">Disable</button>
                                <?php endif; ?>
                            </form>
                        </div>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
        <?php endif; ?>
    </section>

    <section>
        <h2>Schema updates</h2>
        <p><?= $pendingTotal
            ? h($pendingTotal) . ' pending update' . ($pendingTotal === 1 ? '' : 's') . ' across all wards.'
            : 'Every ward is up to date.' ?></p>
        <form method="post">
            <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
            <input type="hidden" name="action" value="migrate_all">
            <button type="submit"<?= $pendingTotal ? '' : ' class="secondary"' ?>>Apply schema updates to all wards</button>
        </form>
    </section>

    <section>
        <h2>Add a ward</h2>
        <p>First, in cPanel:</p>
        <ol>
            <li>Add the subdomain <strong><em>address</em>.<?= h($base) ?></strong>, pointing at the same folder as this app.</li>
            <li>Create a new, empty MySQL database and a new MySQL user, and give that user all privileges on that database only.</li>
        </ol>
        <form method="post" autocomplete="off">
            <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
            <input type="hidden" name="action" value="add_ward">
            <div class="grid">
                <div>
                    <label for="slug">Address <span class="hint">(before .<?= h($base) ?>)</span></label>
                    <input type="text" id="slug" name="slug" required pattern="[a-z0-9-]+" placeholder="burley2nd" value="<?= h($addForm['slug']) ?>">
                </div>
                <div>
                    <label for="display_name">Ward name</label>
                    <input type="text" id="display_name" name="display_name" required placeholder="Burley 2nd Ward" value="<?= h($addForm['display_name']) ?>">
                </div>
                <div>
                    <label for="unit_number">Unit number <span class="hint">(optional)</span></label>
                    <input type="text" id="unit_number" name="unit_number" inputmode="numeric" value="<?= h($addForm['unit_number']) ?>">
                </div>
                <div>
                    <label for="db_name">Database name</label>
                    <input type="text" id="db_name" name="db_name" required value="<?= h($addForm['db_name']) ?>">
                </div>
                <div>
                    <label for="db_user">Database user</label>
                    <input type="text" id="db_user" name="db_user" required value="<?= h($addForm['db_user']) ?>">
                </div>
                <div>
                    <label for="db_password">Database password</label>
                    <input type="password" id="db_password" name="db_password" required autocomplete="new-password">
                </div>
            </div>
            <p style="margin-top:16px"><button type="submit">Add ward and create setup link</button></p>
        </form>
    </section>
</main>
<?php endif; ?>
</body>
</html>
