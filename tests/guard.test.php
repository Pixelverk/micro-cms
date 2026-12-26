<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| First-run setup gate (index.php)
|--------------------------------------------------------------------------
|
| Production setup is open until the first install completes, then locked: a
| missing, empty or partial database is a 503 and is never deleted. A local
| development site may still open setup when its database is gone. The
| browser wizard creates config.php and secrets, installs the chosen profile
| and marks setup complete.
|
| Runs a real server against a temporary config so the gate is exercised
| through index.php, not by calling its helper directly.
|
*/

require __DIR__ . '/bootstrap.php';

if (!extension_loaded('curl')) {
    echo "FAIL guard suite — the curl extension is required\n";
    exit(1);
}

test_fresh_database();

$dir        = test_tmp_root() . '/guard-' . bin2hex(random_bytes(4));
$storage    = $dir . '/storage';
$configFile = $dir . '/config.php';
$dbPath     = $storage . '/data.sqlite';
$seedPath   = STORAGE_PATH . '/seed-template.sqlite';
$guardCookieJar = $dir . '/cookies.txt';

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
    $contents = "<?php\n\nreturn [\n"
        . "    'env' => " . var_export($env, true) . ",\n"
        . "    'url' => '',\n"
        . "    'setup_completed' => " . ($complete ? 'true' : 'false') . ",\n"
        . "    'storage_path' => " . var_export($storage, true) . ",\n"
        . "    'perf_logging' => false,\n"
        . "    'cache_lifetime' => 3600,\n"
        . "    'session' => ['timeout' => 3600],\n"
        . "    'security' => ['form_secret' => str_repeat('t', 32)],\n"
        . "];\n";

    file_put_contents($configFile, $contents);
}

/**
 * @return array{0: int, 1: string, 2: string}
 */
function guard_request(string $method, string $url, array $post = []): array
{
    global $guardCookieJar;

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER         => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_TIMEOUT        => 10,
        CURLOPT_COOKIEJAR      => $guardCookieJar,
        CURLOPT_COOKIEFILE     => $guardCookieJar,
        CURLOPT_CUSTOMREQUEST  => strtoupper($method),
    ]);

    if ($post) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post));
    }

    $response   = curl_exec($ch);
    $headerSize = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    $status     = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);

    if ($response === false) {
        return [0, '', ''];
    }

    return [$status, substr($response, $headerSize), substr($response, 0, $headerSize)];
}

function guard_status(string $base): int
{
    return guard_request('GET', $base . '/')[0];
}

/**
 * Start a fresh setup session, return its form token and the page body.
 *
 * @return array{0: string, 1: string}
 */
function guard_setup_session(string $base): array
{
    global $guardCookieJar;

    file_put_contents($guardCookieJar, '');

    [$status, $body] = guard_request('GET', $base . '/');

    if ($status !== 200 || !preg_match('/name="_token" value="([^"]+)"/', $body, $matches)) {
        throw new RuntimeException('the setup page did not offer a CSRF token');
    }

    return [$matches[1], $body];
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

t('a completed production site is locked against database repair', function () use ($base, $dbPath, $configFile, $storage, $seedPath): void {
    guard_config($configFile, $storage, 'production', true);
    test_remove_database($dbPath);

    assert_eq(503, guard_status($base), 'a missing database is a 503');
    assert_false(is_file($dbPath), 'the locked production site created no database');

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

t('production first-run opens setup but does not install on a GET', function () use ($base, $dbPath, $configFile, $storage): void {
    guard_config($configFile, $storage, 'production', false);
    test_remove_database($dbPath);

    [$token, $page] = guard_setup_session($base);

    assert_contains('Set up Micro CMS', $page, 'the setup wizard is shown');
    assert_contains('value="production"', $page, 'the production form is offered');
    assert_false(is_file($dbPath), 'opening setup did not create a database');
    assert_contains("'setup_completed' => false", (string) file_get_contents($configFile), 'setup is still open');

    $fields = [
        '_token'         => $token,
        'setup_mode'     => 'production',
        'site_title'     => 'Production Site',
        'site_url'       => $base,
        'site_language'  => 'en',
        'timezone'       => 'Europe/Stockholm',
        'contact_email'  => '',
        'editor_user'    => 'editor',
        'editor_email'   => 'editor@example.test',
        'admin_user'     => 'admin',
        'admin_email'    => 'admin@example.test',
        'admin_language' => 'en',
        'demo_content'   => '1',
    ];

    [$status, $body] = guard_request('POST', $base . '/', $fields);

    assert_eq(200, $status, 'the production setup completes');
    assert_contains('Production site is ready', $body, 'the success page is shown');
    assert_true(is_file($dbPath), 'the production setup created the database');

    $config = require $configFile;
    assert_eq('production', $config['env'] ?? null);
    assert_true(($config['setup_completed'] ?? false) === true, 'setup is marked complete');
    assert_true(strlen((string) ($config['security']['form_secret'] ?? '')) >= 32, 'a form secret was generated');
    assert_true(strlen((string) ($config['security']['sso_secret'] ?? '')) >= 32, 'an SSO secret was generated');

    $pdo = new PDO('sqlite:' . $dbPath);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $users = $pdo->query('SELECT username, role FROM users ORDER BY username')->fetchAll();
    assert_eq([
        ['username' => 'admin', 'role' => 'admin'],
        ['username' => 'editor', 'role' => 'editor'],
    ], $users, 'the production wizard created the two real accounts');
    assert_true((int) $pdo->query('SELECT COUNT(*) FROM content')->fetchColumn() > 0, 'the demo content was installed');
    $pdo = null;

    [$status, $site] = guard_request('GET', $base . '/');
    assert_eq(200, $status, 'the installed site serves');
    assert_not_contains('Set up Micro CMS', $site, 'setup is locked after completion');
});

t('a browser setup POST needs the session token', function () use ($base, $dbPath, $configFile, $storage): void {
    guard_config($configFile, $storage, 'local', false);
    test_remove_database($dbPath);

    guard_setup_session($base);

    [$status, $body] = guard_request('POST', $base . '/', ['setup_mode' => 'local']);

    assert_eq(200, $status);
    assert_contains('The form expired', $body, 'the missing token is explained');
    assert_false(is_file($dbPath), 'no database was installed without the token');
});

t('local setup installs the theme demo and marks the config complete', function () use ($base, $dbPath, $configFile, $storage): void {
    guard_config($configFile, $storage, 'local', false);
    test_remove_database($dbPath);

    [$token] = guard_setup_session($base);

    assert_false(is_file($dbPath), 'opening setup did not create a database');

    [$status, $body] = guard_request('POST', $base . '/', [
        '_token'     => $token,
        'setup_mode' => 'local',
    ]);

    assert_eq(200, $status, 'the local setup completes');
    assert_contains('Local development site is ready', $body);
    assert_true(is_file($dbPath), 'the local install created the database');
    assert_contains("'setup_completed' => true", (string) file_get_contents($configFile), 'the loaded config was updated');

    $config = require $configFile;
    assert_eq('local', $config['env'] ?? null);
    assert_true(($config['setup_completed'] ?? false) === true);

    $pdo = new PDO('sqlite:' . $dbPath);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $users = $pdo->query('SELECT username, role FROM users ORDER BY username')->fetchAll();
    assert_eq([
        ['username' => 'admin', 'role' => 'admin'],
        ['username' => 'author', 'role' => 'author'],
        ['username' => 'editor', 'role' => 'editor'],
    ], $users, 'the local wizard created the three demo accounts');
    assert_eq('wal', strtolower((string) $pdo->query('PRAGMA journal_mode')->fetchColumn()), 'the install enables WAL');
    $pdo = null;

    assert_eq(200, guard_status($base), 'the installed site serves');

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

t('local setup replaces an empty or partial database', function () use ($base, $dbPath, $configFile, $storage): void {
    guard_config($configFile, $storage, 'local', true);

    $clearCache = static function () use ($storage): void {
        foreach (glob($storage . '/cache/*.html') ?: [] as $file) {
            @unlink($file);
        }
    };

    file_put_contents($dbPath, '');
    $clearCache();
    [$token] = guard_setup_session($base);
    [$status] = guard_request('POST', $base . '/', ['_token' => $token, 'setup_mode' => 'local']);
    assert_eq(200, $status, 'a zero-byte database is replaced');

    $tables = (new PDO('sqlite:' . $dbPath))
        ->query("SELECT name FROM sqlite_master WHERE type = 'table'")
        ->fetchAll(PDO::FETCH_COLUMN);
    assert_true(in_array('content', $tables, true), 'the empty database was reinstalled');

    test_remove_database($dbPath);
    $pdo = new PDO('sqlite:' . $dbPath);
    $pdo->exec('CREATE TABLE junk (id INTEGER)');
    $pdo = null;

    $clearCache();
    [$token] = guard_setup_session($base);
    [$status] = guard_request('POST', $base . '/', ['_token' => $token, 'setup_mode' => 'local']);
    assert_eq(200, $status, 'a partial database is replaced');

    $tables = (new PDO('sqlite:' . $dbPath))
        ->query("SELECT name FROM sqlite_master WHERE type = 'table'")
        ->fetchAll(PDO::FETCH_COLUMN);
    assert_true(in_array('content', $tables, true), 'the partial database was reinstalled');
});

exit(test_summary());
