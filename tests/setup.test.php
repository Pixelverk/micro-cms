<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Setup, config creation and promotion
|--------------------------------------------------------------------------
|
| Copies the runtime files into temp sites without a config.php, promotes a
| site from the CLI, and exercises the admin Go live page.
|
*/

require __DIR__ . '/bootstrap.php';

function setup_site_dir(string $name): string
{
    $dir = test_tmp_root() . '/setup-' . $name . '-' . bin2hex(random_bytes(4));

    if (!mkdir($dir, 0775, true) && !is_dir($dir)) {
        throw new RuntimeException('Could not create the setup fixture.');
    }

    return $dir;
}

/**
 * Copy a file or directory, preserving basic permissions.
 */
function setup_copy_path(string $source, string $destination): void
{
    if (is_file($source)) {
        $parent = dirname($destination);

        if (!is_dir($parent) && !mkdir($parent, 0775, true) && !is_dir($parent)) {
            throw new RuntimeException('Could not create the setup destination.');
        }

        if (!copy($source, $destination)) {
            throw new RuntimeException('Could not copy ' . $source);
        }

        @chmod($destination, fileperms($source) & 0777);

        return;
    }

    if (!is_dir($destination) && !mkdir($destination, 0775, true) && !is_dir($destination)) {
        throw new RuntimeException('Could not create the setup directory.');
    }

    foreach (scandir($source) ?: [] as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }

        setup_copy_path($source . '/' . $entry, $destination . '/' . $entry);
    }
}

function setup_template(string $name): string
{
    $template = setup_site_dir($name);

    foreach (['index.php', 'admin', 'core', 'theme', 'bin', 'config.example.php', 'VERSION', '.htaccess', 'deploy/caddy', 'deploy/nginx'] as $path) {
        $source = CMS_PATH . '/' . $path;

        if (file_exists($source)) {
            setup_copy_path($source, $template . '/' . $path);
        }
    }

    return $template;
}

/**
 * @return array{code: int, stdout: string, stderr: string}
 */
function setup_cli(string $configFile, string $script, array $args): array
{
    $errFile = dirname($configFile) . '/stderr-' . bin2hex(random_bytes(4)) . '.txt';
    $command = 'CMS_CONFIG_FILE=' . escapeshellarg($configFile)
        . ' ' . escapeshellarg(PHP_BINARY)
        . ' ' . escapeshellarg($script);

    foreach ($args as $arg) {
        $command .= ' ' . escapeshellarg((string) $arg);
    }

    $command .= ' 2>' . escapeshellarg($errFile);
    $output = [];
    $code = 0;
    exec($command, $output, $code);

    return [
        'code'   => $code,
        'stdout' => implode("\n", $output),
        'stderr' => is_file($errFile) ? (string) file_get_contents($errFile) : '',
    ];
}

function setup_db(string $template): PDO
{
    $pdo = new PDO('sqlite:' . $template . '/storage/data.sqlite');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

    return $pdo;
}

function setup_setting(PDO $pdo, string $key): ?string
{
    $stmt = $pdo->prepare("SELECT `value` FROM settings WHERE `key` = :key");
    $stmt->execute(['key' => $key]);
    $value = $stmt->fetchColumn();

    return $value === false ? null : (string) $value;
}

function setup_orphan_users(PDO $pdo): int
{
    $queries = [
        'SELECT COUNT(*) FROM content c LEFT JOIN users u ON u.id = c.created_by WHERE c.created_by IS NOT NULL AND u.id IS NULL',
        'SELECT COUNT(*) FROM content c LEFT JOIN users u ON u.id = c.updated_by WHERE c.updated_by IS NOT NULL AND u.id IS NULL',
        'SELECT COUNT(*) FROM content_versions v LEFT JOIN users u ON u.id = v.created_by WHERE v.created_by IS NOT NULL AND u.id IS NULL',
    ];
    $orphans = 0;

    foreach ($queries as $query) {
        $orphans += (int) $pdo->query($query)->fetchColumn();
    }

    return $orphans;
}

$setupCookieJar = '';

/**
 * @return array{0: int, 1: string, 2: string}
 */
function setup_http(string $method, string $url, array $post = []): array
{
    global $setupCookieJar;

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER         => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_TIMEOUT        => 15,
        CURLOPT_COOKIEJAR      => $setupCookieJar,
        CURLOPT_COOKIEFILE     => $setupCookieJar,
        CURLOPT_CUSTOMREQUEST  => strtoupper($method),
    ]);

    if ($post) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post));
    }

    $response = curl_exec($ch);
    $headerSize = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);

    if ($response === false) {
        return [0, '', ''];
    }

    return [$status, substr($response, $headerSize), substr($response, 0, $headerSize)];
}

function setup_token(string $url): string
{
    [$status, $body] = setup_http('GET', $url);

    if ($status !== 200 || !preg_match('/name="_token" value="([^"]+)"/', $body, $matches)) {
        throw new RuntimeException("No form token on {$url}");
    }

    return $matches[1];
}

function setup_wait(string $base): void
{
    for ($i = 0; $i < 80; $i++) {
        $ch = curl_init($base . '/admin/login');
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 2]);
        curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        if ($status > 0) {
            return;
        }

        usleep(100000);
    }

    throw new RuntimeException('The temp site server did not answer.');
}

t('the CLI creates config.php and both secrets for a missing config', function (): void {
    $template = setup_template('config');
    $configFile = $template . '/config.php';

    assert_false(is_file($configFile), 'the copied site has no config.php');

    $run = setup_cli($configFile, $template . '/bin/install.php', ['--demo']);

    assert_eq(0, $run['code'], 'the install exits 0: ' . $run['stderr']);
    assert_true(is_file($configFile), 'config.php was created');
    assert_true(is_file($template . '/storage/data.sqlite'), 'the database was created');

    $config = require $configFile;
    $result = json_decode($run['stdout'], true);
    $configText = (string) file_get_contents($configFile);

    assert_eq('local', $config['env'] ?? null);
    assert_true(($config['setup_completed'] ?? false) === true, 'setup is marked complete');
    assert_true(strlen((string) ($config['security']['form_secret'] ?? '')) >= 32, 'the form secret was generated');
    assert_true(strlen((string) ($config['security']['sso_secret'] ?? '')) >= 32, 'the SSO secret was generated');
    assert_contains('Signs the cache-safe tokens used by public forms', $configText, 'the example comments are kept');
    assert_eq('local', $result['env'] ?? null, 'the CLI reports the environment');
    assert_eq(3, (int) setup_db($template)->query('SELECT COUNT(*) FROM users')->fetchColumn());
});

t('bin/promote.php validates input and converts a local site in place', function (): void {
    $template = setup_template('promote-cli');
    $configFile = $template . '/config.php';

    assert_eq(0, setup_cli($configFile, $template . '/bin/install.php', ['--demo'])['code'], 'the local install succeeds');

    $before = require $configFile;
    $args = [
        '--site-url=https://production.example.test',
        '--editor-user=production_editor',
        '--editor-email=editor@production.example.test',
        '--admin-user=production_admin',
        '--admin-email=admin@production.example.test',
    ];

    $invalid = $args;
    $invalid[2] = '--editor-email=admin@production.example.test';

    $run = setup_cli($configFile, $template . '/bin/promote.php', $invalid);

    assert_eq(2, $run['code'], 'duplicate emails exit 2');
    assert_contains('must differ', $run['stderr']);
    assert_eq('local', (require $configFile)['env'] ?? null, 'the invalid run changed nothing');

    $pdo = setup_db($template);
    $pdo->prepare("
        INSERT INTO users (username, first_name, last_name, email, password_hash, role, created_at, last_login)
        VALUES ('extra_editor', NULL, NULL, 'taken@production.example.test', :hash, 'editor', :created_at, NULL)
    ")->execute([
        'hash'       => password_hash('extra', PASSWORD_DEFAULT),
        'created_at' => time(),
    ]);

    $taken = $args;
    $taken[4] = '--admin-email=taken@production.example.test';
    $run = setup_cli($configFile, $template . '/bin/promote.php', $taken);

    assert_eq(1, $run['code'], 'an email used by a kept account is refused');
    assert_contains('email is already used', $run['stderr']);
    assert_eq('local', (require $configFile)['env'] ?? null, 'the refused promotion changed nothing');

    $pdo->exec("DELETE FROM users WHERE username = 'extra_editor'");
    $pdo = null;

    $run = setup_cli($configFile, $template . '/bin/promote.php', $args);

    assert_eq(0, $run['code'], 'the promotion exits 0: ' . $run['stderr']);

    $result = json_decode($run['stdout'], true);
    assert_true(is_array($result), 'the promotion result is JSON');
    assert_true(($result['ok'] ?? false) === true);
    assert_eq(3, $result['demo_removed'] ?? null, 'the three demo accounts were removed');

    $config = require $configFile;
    assert_eq('production', $config['env'] ?? null);
    assert_true(($config['setup_completed'] ?? false) === true);
    assert_true(($config['security']['form_secret'] ?? '') !== ($before['security']['form_secret'] ?? ''), 'the form secret was rotated');
    assert_true(($config['security']['sso_secret'] ?? '') !== ($before['security']['sso_secret'] ?? ''), 'the SSO secret was rotated');

    $safety = (string) ($result['safety'] ?? '');
    assert_true($safety !== '' && is_file($template . '/storage/backups/' . $safety), 'the safety backup exists');

    $pdo = setup_db($template);
    assert_eq('https://production.example.test', setup_setting($pdo, 'site_url'));
    assert_eq(2, (int) $pdo->query('SELECT COUNT(*) FROM users')->fetchColumn(), 'two production accounts remain');
    assert_eq(0, setup_orphan_users($pdo), 'content no longer points at removed users');

    $users = $pdo->query('SELECT username, role FROM users ORDER BY username')->fetchAll();
    assert_eq([
        ['username' => 'production_admin', 'role' => 'admin'],
        ['username' => 'production_editor', 'role' => 'editor'],
    ], $users);

    $byUser = array_column((array) $result['users'], null, 'username');
    $hashStmt = $pdo->prepare('SELECT password_hash FROM users WHERE username = :username');

    foreach ([$byUser['production_editor'], $byUser['production_admin']] as $account) {
        $hashStmt->execute(['username' => $account['username']]);
        assert_true(
            password_verify((string) $account['password'], (string) $hashStmt->fetchColumn()),
            "the generated {$account['username']} password works"
        );
    }

    $again = setup_cli($configFile, $template . '/bin/promote.php', $args);
    assert_true($again['code'] !== 0, 'a production site refuses promotion');
    assert_contains('already configured for production', $again['stderr']);
});

t('the browser setup creates config and the admin Go live page promotes', function (): void {
    $template = setup_template('promote-admin');
    $configFile = $template . '/config.php';

    assert_false(is_file($configFile), 'the copied site has no config.php');

    $routerDir = $template . '/tests';
    if (!is_dir($routerDir) && !mkdir($routerDir, 0775, true) && !is_dir($routerDir)) {
        throw new RuntimeException('Could not create the temp router directory.');
    }
    copy(CMS_PATH . '/tests/router.php', $routerDir . '/router.php');

    $port = 8500 + random_int(0, 300);
    $base = "http://127.0.0.1:{$port}";
    $log = $template . '/server.log';
    $server = proc_open(
        [PHP_BINARY, '-d', 'opcache.enable_cli=0', '-S', "127.0.0.1:{$port}", '-t', $template, $routerDir . '/router.php'],
        [0 => ['pipe', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']],
        $pipes,
        $template,
        ['CMS_CONFIG_FILE' => $configFile] + $_ENV
    );

    if (!is_resource($server)) {
        throw new RuntimeException('Could not start the temp site server.');
    }

    global $setupCookieJar;
    $setupCookieJar = $template . '/cookies.txt';

    try {
        setup_wait($base);
        file_put_contents($setupCookieJar, '');

        [$status, $setupPage] = setup_http('GET', $base . '/');
        assert_eq(200, $status, 'the browser setup opens');
        assert_contains('Set up Micro CMS', $setupPage);
        assert_false(is_file($configFile), 'opening setup did not create config');

        if (!preg_match('/name="_token" value="([^"]+)"/', $setupPage, $matches)) {
            throw new RuntimeException('The setup page did not offer a token.');
        }

        [$status, $localPage] = setup_http('POST', $base . '/', [
            '_token'     => $matches[1],
            'setup_mode' => 'local',
        ]);

        assert_eq(200, $status, 'the browser local setup completes');
        assert_contains('Local development site is ready', $localPage);
        assert_true(is_file($configFile), 'the browser setup created config.php');

        $localConfig = require $configFile;
        assert_eq('local', $localConfig['env'] ?? null);
        assert_true(($localConfig['setup_completed'] ?? false) === true);
        assert_true(strlen((string) ($localConfig['security']['form_secret'] ?? '')) >= 32);
        assert_true(strlen((string) ($localConfig['security']['sso_secret'] ?? '')) >= 32);

        file_put_contents($setupCookieJar, '');

        $loginToken = setup_token($base . '/admin/login');
        [$status, , $headers] = setup_http('POST', $base . '/admin/login', [
            '_token'   => $loginToken,
            'username' => 'admin',
            'password' => 'admin',
        ]);

        assert_eq(302, $status, 'the demo administrator signs in');
        assert_contains('admin/dashboard', $headers, 'login redirects to the dashboard');

        [$status, $dashboard] = setup_http('GET', $base . '/admin/dashboard');
        assert_eq(200, $status, 'the dashboard opens');
        assert_contains('/admin/promote', $dashboard, 'the local site offers Go live');

        $promoteToken = setup_token($base . '/admin/promote');
        [$status, $page] = setup_http('POST', $base . '/admin/promote', [
            '_token'       => $promoteToken,
            'site_url'     => 'https://production.example.test',
            'editor_user'  => 'editor',
            'editor_email' => 'editor@production.example.test',
            'admin_user'   => 'admin',
            'admin_email'  => 'admin@production.example.test',
        ]);

        assert_eq(200, $status, 'promotion returns the result page');
        assert_contains('Site promoted to production', $page, 'the result page is shown');
        assert_true(count(glob($template . '/storage/backups/*.zip') ?: []) > 0, 'a safety backup exists');

        $config = require $configFile;
        assert_eq('production', $config['env'] ?? null);
        assert_true(($config['setup_completed'] ?? false) === true);
        assert_true(strlen((string) ($config['security']['form_secret'] ?? '')) >= 32);
        assert_true(strlen((string) ($config['security']['sso_secret'] ?? '')) >= 32);

        $pdo = setup_db($template);
        assert_eq(2, (int) $pdo->query('SELECT COUNT(*) FROM users')->fetchColumn());
        assert_eq(0, setup_orphan_users($pdo));
        assert_eq('https://production.example.test', setup_setting($pdo, 'site_url'));
        assert_eq([
            ['username' => 'admin', 'role' => 'admin'],
            ['username' => 'editor', 'role' => 'editor'],
        ], $pdo->query('SELECT username, role FROM users ORDER BY username')->fetchAll());

        [$status, , $headers] = setup_http('GET', $base . '/admin/promote');
        assert_eq(302, $status, 'the promotion signs the administrator out');
        assert_contains('admin/login', $headers);

        $again = setup_cli($configFile, $template . '/bin/promote.php', [
            '--site-url=https://production.example.test',
            '--editor-user=editor',
            '--editor-email=editor@production.example.test',
            '--admin-user=admin',
            '--admin-email=admin@production.example.test',
        ]);
        assert_true($again['code'] !== 0, 'the CLI also sees a production site');
    } finally {
        proc_terminate($server);
        proc_close($server);
    }
});

exit(test_summary());
