<?php
/**
 * Building and updating ward databases.
 *
 * A ward database is always: schema/ward_schema.sql (the frozen baseline),
 * then every file in schema/migrations/ in name order. New wards get the
 * baseline, the starter data and then all migrations; existing wards get
 * whichever migrations they haven't had yet. ward_schema.sql is never
 * edited after this, so there is one way a ward's schema can be reached.
 *
 * Migration files: schema/migrations/NNN_short_description.sql, e.g.
 * 001_add_members_email.sql. Each runs once per ward and is recorded in
 * that ward's schema_migrations table. MySQL commits each schema change as
 * it goes, so a migration that fails halfway can't be rolled back: keep
 * each one small, and prefer statements that are safe to re-run
 * (CREATE TABLE IF NOT EXISTS, ADD COLUMN IF NOT EXISTS) so a fixed
 * migration can simply be applied again.
 */

require_once __DIR__ . '/tenant.php';

const WARD_SCHEMA_DIR = __DIR__ . '/schema';

/** Discard any results still queued on the connection after a failed multi_query. */
function ward_drain_results(mysqli $conn) {
    try {
        while ($conn->more_results() && $conn->next_result()) {
            if ($r = $conn->store_result()) {
                $r->free();
            }
        }
    } catch (Throwable $e) {
        // The batch stops at its first error; nothing further to drain.
    }
}

/** Run every statement in an .sql file. Throws with the failing statement's error. */
function ward_run_sql_file(mysqli $conn, $path) {
    $sql = file_get_contents($path);
    if ($sql === false) {
        throw new RuntimeException('Cannot read ' . basename($path));
    }
    $sql = preg_replace('/^\s*--.*$/m', '', $sql);
    if (trim($sql) === '') {
        return;
    }

    try {
        $ok = $conn->multi_query($sql);
        do {
            if ($result = $conn->store_result()) {
                $result->free();
            }
        } while ($ok && $conn->more_results() && ($ok = $conn->next_result()));
    } catch (mysqli_sql_exception $e) {
        ward_drain_results($conn);
        throw new RuntimeException(basename($path) . ': ' . $e->getMessage(), 0, $e);
    }
    if (!$ok || $conn->errno) {
        $error = $conn->error;
        ward_drain_results($conn);
        throw new RuntimeException(basename($path) . ': ' . $error);
    }
}

/** Migration file names, in the order they apply. */
function ward_migration_files() {
    $dir = WARD_SCHEMA_DIR . '/migrations';
    if (!is_dir($dir)) {
        return [];
    }
    $files = array_values(array_filter(scandir($dir), function ($f) {
        return preg_match('/^\d{3,}_[a-z0-9_]+\.sql$/', $f) === 1;
    }));
    sort($files, SORT_STRING);
    return $files;
}

function ward_ensure_migrations_table(mysqli $conn) {
    $conn->query("CREATE TABLE IF NOT EXISTS schema_migrations (
        migration  VARCHAR(190) NOT NULL PRIMARY KEY,
        applied_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

function ward_applied_migrations(mysqli $conn) {
    ward_ensure_migrations_table($conn);
    $applied = [];
    $result = $conn->query("SELECT migration FROM schema_migrations");
    while ($row = $result->fetch_row()) {
        $applied[$row[0]] = true;
    }
    return $applied;
}

/** Migrations this ward hasn't had yet. */
function ward_pending_migrations(mysqli $conn) {
    $applied = ward_applied_migrations($conn);
    return array_values(array_filter(ward_migration_files(), function ($f) use ($applied) {
        return !isset($applied[$f]);
    }));
}

/**
 * Apply this ward's pending migrations in order, stopping at the first
 * failure so later migrations never run on top of a broken one.
 *
 * @return array ['applied' => [names], 'failed' => name|null, 'error' => message|null]
 */
function ward_apply_pending_migrations(mysqli $conn) {
    $out = ['applied' => [], 'failed' => null, 'error' => null];

    // One run at a time per ward database (e.g. a double-clicked button).
    $lockName = 'wm_migrate_' . substr(md5($conn->query("SELECT DATABASE()")->fetch_row()[0]), 0, 24);
    $lock = $conn->query("SELECT GET_LOCK('" . $conn->real_escape_string($lockName) . "', 0)")->fetch_row()[0];
    if ((int) $lock !== 1) {
        $out['error'] = 'An update is already running for this ward.';
        return $out;
    }

    try {
        foreach (ward_pending_migrations($conn) as $file) {
            try {
                ward_run_sql_file($conn, WARD_SCHEMA_DIR . '/migrations/' . $file);
            } catch (Throwable $e) {
                $out['failed'] = $file;
                $out['error'] = $e->getMessage();
                break;
            }
            $stmt = $conn->prepare("INSERT INTO schema_migrations (migration) VALUES (?)");
            $stmt->bind_param('s', $file);
            $stmt->execute();
            $stmt->close();
            $out['applied'][] = $file;
        }
    } finally {
        $conn->query("SELECT RELEASE_LOCK('" . $conn->real_escape_string($lockName) . "')");
    }
    return $out;
}

function ward_database_is_empty(mysqli $conn) {
    return $conn->query("SHOW TABLES")->num_rows === 0;
}

/**
 * Build a brand-new ward database: baseline schema, starter calling list,
 * then every migration. The database must be empty.
 */
function ward_provision_new(mysqli $conn) {
    if (!ward_database_is_empty($conn)) {
        throw new RuntimeException('The ward database is not empty. Use a new, empty database for a new ward.');
    }
    try {
        ward_run_sql_file($conn, WARD_SCHEMA_DIR . '/ward_schema.sql');
        ward_run_sql_file($conn, WARD_SCHEMA_DIR . '/seed_callings.sql');
        $result = ward_apply_pending_migrations($conn);
        if ($result['error']) {
            throw new RuntimeException('Migration ' . $result['failed'] . ' failed: ' . $result['error']);
        }
    } catch (Throwable $e) {
        // The database was empty when we started, so clear out the partial
        // build: the ward can then simply be added again once it's fixed.
        ward_drop_all_tables($conn);
        throw $e;
    }
}

/** Drop every table in the connection's database. Only for a build that just failed. */
function ward_drop_all_tables(mysqli $conn) {
    try {
        $conn->query("SET FOREIGN_KEY_CHECKS = 0");
        foreach ($conn->query("SHOW TABLES")->fetch_all() as $row) {
            $conn->query("DROP TABLE `" . str_replace('`', '``', $row[0]) . "`");
        }
        $conn->query("SET FOREIGN_KEY_CHECKS = 1");
    } catch (Throwable $e) {
        error_log('Could not clear a failed ward build: ' . $e->getMessage());
    }
}

/** Connect to a ward's database from its row in the control database's wards table. */
function ward_connect_row(array $ward) {
    $conn = new mysqli(
        Config::get('DB_HOST', 'localhost'),
        $ward['db_user'],
        tenant_decrypt_secret($ward['db_password_enc']),
        $ward['db_name']
    );
    if ($conn->connect_error) {
        throw new RuntimeException($conn->connect_error);
    }
    $conn->set_charset('utf8mb4');
    return $conn;
}

/**
 * Apply pending migrations to every ward, whatever its status (a disabled
 * ward stays current, so it works when it's turned back on). One ward's
 * failure doesn't stop the others.
 *
 * @return array slug => ['applied' => [...], 'failed' => ..., 'error' => ...]
 */
function wards_migrate_all() {
    $control = tenant_control_connection();
    $wards = $control->query("SELECT slug, db_name, db_user, db_password_enc FROM wards ORDER BY slug")->fetch_all(MYSQLI_ASSOC);
    $control->close();

    $results = [];
    foreach ($wards as $ward) {
        try {
            $conn = ward_connect_row($ward);
            $results[$ward['slug']] = ward_apply_pending_migrations($conn);
            $conn->close();
        } catch (Throwable $e) {
            $results[$ward['slug']] = ['applied' => [], 'failed' => null, 'error' => 'Could not connect: ' . $e->getMessage()];
        }
    }
    return $results;
}
