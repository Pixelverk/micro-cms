<?php
declare(strict_types=1);

// figure out where we are
define('CMS_PATH', __DIR__);
define('CORE_PATH', CMS_PATH . '/core');

// decide timezone
date_default_timezone_set('UTC');

// The platform bootstrap only defines functions, so it can be loaded before the
// config is chosen. config_file_path() is the single rule for CMS_CONFIG_FILE,
// shared with config(); it requires an absolute path.
require_once CORE_PATH . '/modules/platform/bootstrap.php';

// get some info
// A config may also relocate storage, which keeps test runs out of the real
// storage/ directory.
$configFile = config_file_path();
$config = require $configFile;

define('STORAGE_PATH', $config['storage_path'] ?? CMS_PATH . '/storage');

// The security baseline goes out before anything can echo. Loading the
// bootstrap above means the cache firebreak, media, redirects and error pages
// carry the headers too, not just the fully booted front end and admin.
send_security_headers();

$logging = ($config['perf_logging'] ?? false) === true;
$dbPath = STORAGE_PATH . '/data.sqlite';

/**
 * What is on disk at the database path?
 *
 * missing    no file
 * empty      a zero-byte file
 * partial    a file with none of the core tables (a failed install)
 * stale      the core tables exist but the expected columns do not, or the
 *            file cannot be read (a lock, permissions, corruption)
 * ready      the core tables and columns are present
 *
 * "stale" is deliberately not evidence that the file should be deleted: the
 * normal migration path owns an existing database. Only "missing", "empty" and
 * "partial" can be replaced.
 */
function database_file_state(string $path): string
{
    if (!is_file($path)) {
        return 'missing';
    }

    if (filesize($path) === 0) {
        return 'empty';
    }

    try {
        $pdo = new PDO('sqlite:' . $path);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('PRAGMA busy_timeout = 2000');

        $tables = $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table'")
            ->fetchAll(PDO::FETCH_COLUMN) ?: [];
        $core   = array_intersect(['content', 'settings', 'users', 'menus'], $tables);

        if (!$core) {
            return 'partial';
        }

        if (count($core) !== 4) {
            return 'stale';
        }

        $requiredColumns = [
            'content'  => ['id', 'type', 'slug', 'published_at', 'body'],
            'settings' => ['key', 'value'],
            'menus'    => ['label', 'slug', 'items'],
        ];

        foreach ($requiredColumns as $table => $columns) {
            $actual = $pdo->query("PRAGMA table_info({$table})")->fetchAll(PDO::FETCH_COLUMN, 1);
            if (count(array_diff($columns, $actual)) > 0) {
                return 'stale';
            }
        }

        return 'ready';
    } catch (Throwable $exception) {
        // A lock, a permissions problem or a damaged file must not turn into a
        // delete. Let the normal upgrade path report it.
        return 'stale';
    }
}

// 0. Begin request processing
$request = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?? '/';
$path = rtrim($request, '/');
$cacheLifetime = (int) ($config['cache_lifetime'] ?? 3600);

// check for performance logging (before the firebreak, so a hit is timed)
if ($logging) {
    require CORE_PATH . '/modules/platform/perf.php';
}

/*
|--------------------------------------------------------------------------
| 1. Front-end cache firebreak
|--------------------------------------------------------------------------
| A cached page is a file on disk, so an anonymous GET is served here before
| the installer check, the helper set, the session and the migrations.
|
| It only fires without a session cookie. Preview requires a signed-in user,
| and a signed-in user always has a session, so a cookie-less request can be
| neither. Anything with a session falls through to check_cache() below, which
| decides with the real session state after the full boot.
|--------------------------------------------------------------------------
*/
// Scheduled publishing is checked after a public request at most once a
// minute. Let that one request take the full path instead of skipping the check
// on a cache hit.
$publishMarker   = STORAGE_PATH . '/.publish-check';
$publishCheckDue = !is_file($publishMarker) || (time() - (int) filemtime($publishMarker)) >= 60;

if (!str_starts_with($path, '/admin')
    && !str_starts_with($path, '/media')
    && $_SERVER['REQUEST_METHOD'] === 'GET'
    && ($config['setup_completed'] ?? false) === true
    && empty($_COOKIE[session_name()])
    && !isset($_GET['preview'])
    && !str_starts_with(ltrim($path, '/'), 'search')
    // A paged listing carries its page in the query string, which the cache key
    // does not include, so it must render live. Checked inline rather than with
    // pagination_is_paged_request() to keep this branch free of the helper set.
    && (int) ($_GET['page'] ?? 1) <= 1
    && !$publishCheckDue
) {
    require_once CORE_PATH . '/modules/platform/cache.php';
    require_once CORE_PATH . '/modules/platform/consent.php';
    $cacheFile = cache_file_for($request, consent_candidate_variant());

    // The database only has to exist: a cache hit reads nothing from it, but a
    // missing or empty one means the installer still has to run.
    if (is_file($cacheFile)
        && (time() - filemtime($cacheFile) < $cacheLifetime)
        && is_file($dbPath) && filesize($dbPath) > 0
    ) {
        // Count the hit with the smallest boot that can do it: the view is
        // appended to a buffer file here and batched into the database later.
        require_once CORE_PATH . '/modules/platform/bootstrap.php';
        require_once CORE_PATH . '/modules/platform/analytics.php';
        analytics_record_view(null, true);

        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: public, max-age=' . $cacheLifetime);
        header('X-Cache: HIT');
        readfile($cacheFile);

        if ($logging) { stop_logging(true); }
        exit;
    }
}

// First-run installer and the database sanity check.
$dbState       = database_file_state($dbPath);
$setupComplete = ($config['setup_completed'] ?? false) === true;
$needsInstall  = in_array($dbState, ['missing', 'empty', 'partial'], true);
$production    = ($config['env'] ?? 'production') === 'production';

// A production request never installs, deletes or repairs the database. The
// app provisions the site and flips setup_completed through the CLI; until that
// has happened (or when the file is missing/empty/partial), this is a 503. A
// stale database continues below so migrate_before_read()/migrate_run() can
// upgrade it or show the database-problem page.
if ($production && (!$setupComplete || $needsInstall)) {
    http_response_code(503);
    header('Retry-After: 60');
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Service temporarily unavailable.';
    exit;
}

// Local/demo: a failed or empty install can be replaced. A database with any
// core table is never deleted; it belongs to the migration path.
if (!$production && $needsInstall && is_file($dbPath)) {
    foreach ([$dbPath, $dbPath . '-wal', $dbPath . '-shm'] as $file) {
        if (is_file($file)) {
            @unlink($file);
        }
    }
}

// check for first run setup
if ($needsInstall || !$setupComplete) {
    require CORE_PATH . '/bootstrap/setup.php';
    setup_web_run();
}

// 2. Media
if (str_starts_with($path, '/media')) {
    require CORE_PATH . '/bootstrap/media.php';
    serve_media($request);
    if ($logging) { stop_logging(); };
    exit;
}

// 3. Admin
if (str_starts_with($path, '/admin')) {
    require CORE_PATH . '/bootstrap/admin.php';
    serve_admin($request);
    if ($logging) { stop_logging(); };
    exit;
}

// 4. Frontend
require CORE_PATH . '/bootstrap/front.php';

// The front path's single boot point; serve_cached()/serve_fresh() assume it has
// run. Only a request that already carries a session cookie can be signed in
// or previewing, so only that request needs a session. Anonymous visitors stay
// sessionless: no cookie, no session file, and the firebreak above stays fast
// on every visit.
require_once CORE_PATH . '/modules/platform/bootstrap.php';
bootstrap_core();

if (isset($_COOKIE[session_name()])) {
    session_boot();
    session_validate_identity();
}

// Schema migrations must run before ANY query reads content: a database created
// by an older release lacks columns the current read paths select, and the
// cache check below already touches content (via the homepage setting). A
// database that cannot be upgraded fails loudly instead of 500-ing.
migrate_before_read();

// Move any views buffered since the last full-path request into the database.
analytics_maybe_ingest();

// 4.0 Maintenance mode
// The public site is closed, but signed-in editors (and therefore token
// previews) stay in so the site can be finished or fixed while it is down.
// Enabling maintenance clears the page cache and nothing writes to it while it
// is on, so the cookie-less firebreak above cannot serve a stale page.
if (maintenance_mode_enabled() && !is_logged_in()) {
    serve_maintenance_response();
}

// 4.1 Cached HTML
if ($file = check_cache($request, $config)) {
    serve_cached($file, $config);
    if ($logging) { stop_logging(true); };
    exit;
}

// 4.2 Database render
serve_fresh($request);
if ($logging) { stop_logging(); };
exit;
