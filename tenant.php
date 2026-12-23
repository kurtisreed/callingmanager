<?php
/**
 * Works out which ward a request belongs to, and which database to use.
 *
 * Two modes, chosen by .env:
 *   - Single ward (CONTROL_DB_NAME unset): the original setup. DB_NAME,
 *     DB_USERNAME and DB_PASSWORD from .env are the one ward's database.
 *   - Multi-ward (CONTROL_DB_NAME set): the ward comes from the subdomain
 *     (kimberly1st.<APP_BASE_DOMAIN>) and is looked up in the control
 *     database's `wards` table, which holds that ward's own database name
 *     and MySQL login. An unknown, disabled or malformed host is refused;
 *     there is never a fallback to some default ward.
 *
 * From the command line there is no host, so a script picks its ward with
 * the WARD_SLUG environment variable.
 */

require_once __DIR__ . '/config.php';

// Subdomains that are never a ward.
const TENANT_RESERVED_SLUGS = ['admin', 'www'];

function tenant_is_multi_ward() {
    return (string) Config::get('CONTROL_DB_NAME', '') !== '';
}

function tenant_valid_slug($slug) {
    return is_string($slug)
        && preg_match('/^[a-z0-9](?:[a-z0-9-]{0,38}[a-z0-9])?$/', $slug) === 1
        && !in_array($slug, TENANT_RESERVED_SLUGS, true);
}

/**
 * The first label of the request's host, if the host is
 * <label>.<APP_BASE_DOMAIN> and the label is a valid ward slug; else null.
 */
function tenant_slug_from_request() {
    if (PHP_SAPI === 'cli') {
        $slug = getenv('WARD_SLUG');
        return tenant_valid_slug($slug) ? $slug : null;
    }

    $host = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
    $host = preg_replace('/:\d+$/', '', $host);
    $base = strtolower(trim((string) Config::get('APP_BASE_DOMAIN', ''), '.'));
    if ($host === '' || $base === '') {
        return null;
    }

    $suffix = '.' . $base;
    if (strlen($host) <= strlen($suffix) || substr($host, -strlen($suffix)) !== $suffix) {
        return null;
    }

    $label = substr($host, 0, -strlen($suffix));
    return tenant_valid_slug($label) ? $label : null;
}

/** True when the request is for the stake admin host, admin.<APP_BASE_DOMAIN>. */
function tenant_is_admin_host() {
    if (PHP_SAPI === 'cli') {
        return false;
    }
    $host = strtolower(preg_replace('/:\d+$/', '', (string) ($_SERVER['HTTP_HOST'] ?? '')));
    $base = strtolower(trim((string) Config::get('APP_BASE_DOMAIN', ''), '.'));
    return $base !== '' && $host === 'admin.' . $base;
}

/** A connection to the control database. Throws on failure. */
function tenant_control_connection() {
    $conn = new mysqli(
        Config::get('DB_HOST', 'localhost'),
        Config::get('CONTROL_DB_USERNAME'),
        Config::get('CONTROL_DB_PASSWORD'),
        Config::get('CONTROL_DB_NAME')
    );
    if ($conn->connect_error) {
        throw new RuntimeException('Control database connection failed: ' . $conn->connect_error);
    }
    $conn->set_charset('utf8mb4');
    return $conn;
}

// --- Encryption of ward database passwords (AES-256-GCM, key = APP_KEY) ---

function tenant_key() {
    $key = base64_decode((string) Config::get('APP_KEY', ''), true);
    if ($key === false || strlen($key) !== 32) {
        throw new RuntimeException('APP_KEY must be 32 random bytes, base64-encoded.');
    }
    return $key;
}

function tenant_encrypt_secret($plain) {
    $iv  = random_bytes(12);
    $tag = '';
    $cipher = openssl_encrypt($plain, 'aes-256-gcm', tenant_key(), OPENSSL_RAW_DATA, $iv, $tag);
    if ($cipher === false) {
        throw new RuntimeException('Encryption failed.');
    }
    return base64_encode($iv . $tag . $cipher);
}

function tenant_decrypt_secret($encoded) {
    $raw = base64_decode((string) $encoded, true);
    if ($raw === false || strlen($raw) < 29) {
        throw new RuntimeException('Stored secret is malformed.');
    }
    $plain = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', tenant_key(), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
    if ($plain === false) {
        throw new RuntimeException('Stored secret could not be decrypted (wrong APP_KEY?).');
    }
    return $plain;
}

/** Stop the request: this host isn't an available ward. */
function tenant_unavailable() {
    if (PHP_SAPI === 'cli') {
        fwrite(STDERR, "No available ward. Set WARD_SLUG to an active ward's slug.\n");
        exit(1);
    }

    http_response_code(404);
    $script = basename((string) ($_SERVER['SCRIPT_NAME'] ?? ''));
    if ($script === 'index.php' || $script === 'setup_first_user.php') {
        header('Content-Type: text/html; charset=utf-8');
        readfile(__DIR__ . '/ward_unavailable.html');
    } else {
        header('Content-Type: application/json');
        echo json_encode(['error' => 'Ward not available', 'code' => 404]);
    }
    exit;
}

/**
 * The current ward: slug, display_name, status and its database login
 * (db_host, db_name, db_user, db_password). Resolved once per request.
 *
 * A ward that is still pending setup is only served to a page that defines
 * TENANT_ALLOW_PENDING_SETUP before including this file (the setup page).
 */
function current_tenant() {
    static $tenant = null;
    if ($tenant !== null) {
        return $tenant;
    }

    if (!tenant_is_multi_ward()) {
        $tenant = [
            'slug'         => null,
            'display_name' => Config::get('WARD_DISPLAY_NAME', '') ?: null,
            'status'       => 'active',
            'db_host'      => Config::get('DB_HOST', 'localhost'),
            'db_name'      => Config::get('DB_NAME'),
            'db_user'      => Config::get('DB_USERNAME'),
            'db_password'  => Config::get('DB_PASSWORD'),
        ];
        return $tenant;
    }

    $slug = tenant_slug_from_request();
    if ($slug === null) {
        tenant_unavailable();
    }

    try {
        $control = tenant_control_connection();
        $stmt = $control->prepare(
            "SELECT slug, display_name, status, db_name, db_user, db_password_enc
             FROM wards WHERE slug = ?"
        );
        $stmt->bind_param('s', $slug);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        $control->close();
    } catch (Throwable $e) {
        error_log('Ward lookup failed for "' . $slug . '": ' . $e->getMessage());
        tenant_unavailable();
    }

    $allowPending = defined('TENANT_ALLOW_PENDING_SETUP') && TENANT_ALLOW_PENDING_SETUP;
    if (!$row || !($row['status'] === 'active' || ($row['status'] === 'pending_setup' && $allowPending))) {
        tenant_unavailable();
    }

    try {
        $password = tenant_decrypt_secret($row['db_password_enc']);
    } catch (Throwable $e) {
        error_log('Ward "' . $slug . '" database password unreadable: ' . $e->getMessage());
        tenant_unavailable();
    }

    $tenant = [
        'slug'         => $row['slug'],
        'display_name' => $row['display_name'],
        'status'       => $row['status'],
        'db_host'      => Config::get('DB_HOST', 'localhost'),
        'db_name'      => $row['db_name'],
        'db_user'      => $row['db_user'],
        'db_password'  => $password,
    ];
    return $tenant;
}
?>
