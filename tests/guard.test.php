<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Installer guard (index.php)
|--------------------------------------------------------------------------
|
| A production request must never install, delete or repair the database. A
| local/demo request may replace a missing, empty or partial database, but a
| database with core tables belongs to the migration path.
|
| Runs a real server against a temporary config so the guard is exercised
| through index.php, not by calling its helper directly.
|
*/

require __DIR__ . '/bootstrap.php';

if (!extension_loaded('curl')) {
    echo "FAIL guard suite — the curl extension is required\n";
    exit(1);
}

test_fresh_database();

$dir         = test_tmp_root() . '/guard-' . bin2hex(random_bytes(4));
$storage     = $dir . '/storage';
$configFile  = $dir . '/config.php';
$dbPath      = $storage . '/data.sqlite';
$seedPath    = STORAGE_PATH . '/seed-template.sqlite';

foreach ([$dir, $storage] as $path) {
    if (!is_dir($path) && !mkdir($path, 0775, true) && !is_dir($path)) {
        echo "FAIL guard suite — could not create {$path}\n";
        exit(1);
    }
}

/**
 * Write the guard config. The server keeps the same CMS_CONFIG_FILE; only the
 * contents change between cases.
 */
function guard_config(string $configFile, string $storage, string $env, bool $complete): void
{
    $contents = "<?php\n\nreturn array_replace_recursive(\n"
        . "    require " . var_export(CMS_PATH . '/config.php', true) . ",\n"
        . "    [\n"
        . "        'env' => " . var_export($env, true) . ",\n"
        . "        'setup_completed' => " . ($complete ? 'true' : 'false') . ",\n"
        . "        'storage_path' => " . var_export($storage, true) . ",\n"
        . "        'perf_logging' => false,\n"
        . "        'cache_lifetime' => 3600,\n"
        . "    ]\n"
        . ");\n";

    file_put_contents($configFile, $contents);
}

function guard_status(string $base): int
{
    $ch = curl_init($base . '/');
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10]);
    $response = curl_exec($ch);
    $status   = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);

    return $response === false ? 0 : $status;
}

guard_config($configFile, $storage, 'production', false);
test_remove_database($dbPath);

$port   = 8300 + random_int(0, 300);
$base   = "http://127.0.0.1:{$port}";
$log    = $dir . '/server.log';
$server = proc_open(
    [PHP_BINARY, '-d', 'opcache.enable_cli=0', '-S', "127.0.0.1:{$port}", __DIR__ . '/router.php'],
    [0 => ['pipe', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']],
    $pipes,
    CMS_PATH,
    ['CMS_CONFIG_FILE' => $configFile] + $_ENV
);

if (!is_resource($server)) {
    echo "FAIL guard suite — could not start the test server\n";
    exit(1);
}

register_shutdown_function(static function () use (&$server): void {
    if (is_resource($server)) {
        proc_terminate($server);
        proc_close($server);
    }
});

$ready = false;

for ($i = 0; $i < 60; $i++) {
    if (guard_status($base) > 0) {
        $ready = true;
        break;
    }

    usleep(100000);
}

if (!$ready) {
    echo "FAIL guard suite — the test server did not answer\n";
    exit(1);
}

t('production never installs, deletes or replaces a database', function () use ($base, $dbPath, $configFile, $storage, $seedPath): void {
    guard_config($configFile, $storage, 'production', false);
    test_remove_database($dbPath);
    assert_eq(503, guard_status($base), 'setup_completed=false with no database is a 503');
    assert_false(is_file($dbPath), 'the production guard created no database');

    guard_config($configFile, $storage, 'production', true);
    assert_eq(503, guard_status($base), 'a missing database is a 503');
    assert_false(is_file($dbPath), 'the missing database was not created');

    file_put_contents($dbPath, '');
    assert_eq(503, guard_status($base), 'a zero-byte database is a 503');
    assert_true(is_file($dbPath), 'the zero-byte database was not deleted');

    test_remove_database($dbPath);
    $pdo = new PDO('sqlite:' . $dbPath);
    $pdo->exec('CREATE TABLE junk (id INTEGER)');
    $pdo = null;

    assert_eq(503, guard_status($base), 'a database with no core tables is a 503');
    assert_true(is_file($dbPath), 'the partial database was not deleted');

    // A database with core tables but an older/missing column is stale: the
    // guard must hand it to the migration path, never delete it.
    test_remove_database($dbPath);
    $pdo = new PDO('sqlite:' . $dbPath);
    $pdo->exec('CREATE TABLE content (id INTEGER, type TEXT, slug TEXT, body TEXT)');
    $pdo->exec('CREATE TABLE settings (`key` TEXT, `value` TEXT)');
    $pdo->exec('CREATE TABLE users (id INTEGER)');
    $pdo->exec('CREATE TABLE menus (label TEXT, slug TEXT, items TEXT)');
    $pdo = null;

    guard_status($base);
    assert_true(is_file($dbPath), 'a stale database was not deleted');

    test_remove_database($dbPath);
    if (!copy($seedPath, $dbPath)) {
        throw new RuntimeException('Could not copy the seed database for the ready case.');
    }

    assert_eq(200, guard_status($base), 'a ready database serves');
});

t('a local request installs a missing database and marks the config complete', function () use ($base, $dbPath, $configFile, $storage): void {
    guard_config($configFile, $storage, 'local', false);
    test_remove_database($dbPath);

    assert_eq(200, guard_status($base), 'the local installer runs');
    assert_true(is_file($dbPath), 'the local install created the database');
    assert_contains("'setup_completed' => true", (string) file_get_contents($configFile), 'the loaded config was updated');

    assert_eq(200, guard_status($base), 'the installed site serves');

    $pdo = new PDO('sqlite:' . $dbPath);
    assert_eq('wal', strtolower((string) $pdo->query('PRAGMA journal_mode')->fetchColumn()), 'the install enables WAL');

    $pdo = null;

    $code = "define('CMS_PATH', " . var_export(CMS_PATH, true) . ");\n"
        . "define('CORE_PATH', CMS_PATH . '/core');\n"
        . "define('STORAGE_PATH', " . var_export($storage, true) . ");\n"
        . "putenv('CMS_CONFIG_FILE=' . " . var_export($configFile, true) . ");\n"
        . "require CORE_PATH . '/modules/platform/bootstrap.php';\n"
        . "bootstrap_core();\n"
        . "echo db()->query('PRAGMA busy_timeout')->fetchColumn();\n";

    $output = [];
    $exit   = 0;
    exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($code) . ' 2>&1', $output, $exit);

    assert_eq(0, $exit, 'the db() probe runs');
    assert_contains('5000', implode("\n", $output), 'db() sets a busy timeout');
});

t('a local request replaces an empty or partial database', function () use ($base, $dbPath, $configFile, $storage): void {
    guard_config($configFile, $storage, 'local', true);

    $clearCache = static function () use ($storage): void {
        foreach (glob($storage . '/cache/*.html') ?: [] as $file) {
            @unlink($file);
        }
    };

    file_put_contents($dbPath, '');
    $clearCache();
    assert_eq(200, guard_status($base), 'a zero-byte database is replaced');

    $tables = (new PDO('sqlite:' . $dbPath))
        ->query("SELECT name FROM sqlite_master WHERE type = 'table'")
        ->fetchAll(PDO::FETCH_COLUMN);
    assert_true(in_array('content', $tables, true), 'the empty database was reinstalled');

    test_remove_database($dbPath);
    $pdo = new PDO('sqlite:' . $dbPath);
    $pdo->exec('CREATE TABLE junk (id INTEGER)');
    $pdo = null;

    $clearCache();
    assert_eq(200, guard_status($base), 'a partial database is replaced');

    $tables = (new PDO('sqlite:' . $dbPath))
        ->query("SELECT name FROM sqlite_master WHERE type = 'table'")
        ->fetchAll(PDO::FETCH_COLUMN);
    assert_true(in_array('content', $tables, true), 'the partial database was reinstalled');
});

exit(test_summary());
