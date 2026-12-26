<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Headless installer (bin/install.php)
|--------------------------------------------------------------------------
|
| Runs the real CLI in a subprocess against a temporary config and storage.
| The default profile is the theme demo + an editor and administrator account;
| --empty skips the demo; --demo keeps the local demo users.
|
*/

require __DIR__ . '/bootstrap.php';

function install_dir(string $name): string
{
    $dir = test_tmp_root() . '/install-' . $name . '-' . bin2hex(random_bytes(4));

    if (!mkdir($dir . '/storage', 0775, true) && !is_dir($dir . '/storage')) {
        throw new RuntimeException('Could not create the install fixture.');
    }

    return $dir;
}

function install_config(string $dir): string
{
    $file = $dir . '/config.php';

    $contents = "<?php\n\nreturn [\n"
        . "    'env' => 'production',\n"
        . "    'url' => '',\n"
        . "    'setup_completed' => false,\n"
        . "    'storage_path' => " . var_export($dir . '/storage', true) . ",\n"
        . "    'perf_logging' => false,\n"
        . "    'cache_lifetime' => 3600,\n"
        . "    'session' => ['timeout' => 3600],\n"
        . "    'security' => ['form_secret' => str_repeat('t', 32)],\n"
        . "];\n";

    file_put_contents($file, $contents);

    return $file;
}

/**
 * @return array{code: int, stdout: string, stderr: string}
 */
function install_run(string $configFile, array $args): array
{
    $errFile = dirname($configFile) . '/stderr-' . bin2hex(random_bytes(4)) . '.txt';

    $command = 'CMS_CONFIG_FILE=' . escapeshellarg($configFile)
        . ' ' . escapeshellarg(PHP_BINARY)
        . ' ' . escapeshellarg(CMS_PATH . '/bin/install.php');

    foreach ($args as $arg) {
        $command .= ' ' . escapeshellarg((string) $arg);
    }

    $command .= ' 2>' . escapeshellarg($errFile);

    $output = [];
    $code   = 0;
    exec($command, $output, $code);

    return [
        'code'   => $code,
        'stdout' => implode("\n", $output),
        'stderr' => is_file($errFile) ? (string) file_get_contents($errFile) : '',
    ];
}

function install_args(): array
{
    return [
        '--site-url=https://example.test',
        '--site-title=Test site',
        '--language=sv',
        '--timezone=Europe/Stockholm',
        '--contact-email=hello@example.test',
        '--editor-user=editor',
        '--editor-email=editor@example.test',
        '--admin-user=admin',
        '--admin-email=admin@example.test',
    ];
}

function install_config_array(string $configFile): array
{
    $config = require $configFile;

    return is_array($config) ? $config : [];
}

function install_db(string $dir): PDO
{
    $pdo = new PDO('sqlite:' . $dir . '/storage/data.sqlite');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

    return $pdo;
}

function install_setting(PDO $pdo, string $key): ?string
{
    $stmt = $pdo->prepare("SELECT `value` FROM settings WHERE `key` = :key");
    $stmt->execute(['key' => $key]);
    $value = $stmt->fetchColumn();

    return $value === false ? null : (string) $value;
}

t('the default install seeds the theme demo and the two accounts', function () {
    $repoConfig = CMS_PATH . '/config.example.php';
    $before     = hash_file('sha256', $repoConfig);
    $dir        = install_dir('standard');
    $configFile = install_config($dir);

    $run = install_run($configFile, install_args());

    assert_eq(0, $run['code'], 'install exits 0');
    assert_contains('"ok": true', $run['stdout'], 'the result is a success object');

    $result = json_decode($run['stdout'], true);
    assert_true(is_array($result), 'the result is JSON');
    assert_eq('standard', $result['mode']);
    assert_eq('https://example.test', $result['site_url']);
    assert_true((int) $result['content'] > 0, 'the theme demo was imported');
    assert_eq('page:home', $result['homepage']);

    $byUser = array_column($result['users'], null, 'username');
    assert_true(isset($byUser['editor'], $byUser['admin']), 'the two accounts are reported');
    assert_eq('editor', $byUser['editor']['role']);
    assert_eq('admin', $byUser['admin']['role']);
    assert_true(strlen((string) $byUser['editor']['password']) >= 16, 'the editor password is generated');
    assert_true(strlen((string) $byUser['admin']['password']) >= 16, 'the administrator password is generated');

    assert_eq(true, install_config_array($configFile)['setup_completed'] ?? null, 'the loaded config is marked complete');
    assert_eq('production', install_config_array($configFile)['env'] ?? null, 'the existing production environment is kept');
    assert_eq($before, hash_file('sha256', $repoConfig), 'the example config was not touched');

    $pdo = install_db($dir);
    assert_eq(2, (int) $pdo->query('SELECT COUNT(*) FROM users')->fetchColumn(), 'exactly two users');
    assert_eq(0, (int) $pdo->query("SELECT COUNT(*) FROM users WHERE username = 'author'")->fetchColumn(), 'no author demo user');
    assert_eq(0, (int) $pdo->query('SELECT COUNT(*) FROM users WHERE last_login IS NOT NULL')->fetchColumn(), 'the generated accounts are not pre-signed-in');

    $users = $pdo->query('SELECT username, role FROM users ORDER BY username')->fetchAll();
    assert_eq('admin', $users[0]['username']);
    assert_eq('admin', $users[0]['role']);
    assert_eq('editor', $users[1]['username']);
    assert_eq('editor', $users[1]['role']);

    $hashStmt = $pdo->prepare('SELECT password_hash FROM users WHERE username = :username');

    foreach (['admin', 'editor'] as $username) {
        $hashStmt->execute(['username' => $username]);
        assert_true(
            password_verify((string) $byUser[$username]['password'], (string) $hashStmt->fetchColumn()),
            "the generated {$username} password hashes correctly"
        );
    }

    assert_true((int) $pdo->query('SELECT COUNT(*) FROM content')->fetchColumn() > 0, 'demo content exists');
    assert_true((int) $pdo->query('SELECT COUNT(*) FROM menus')->fetchColumn() > 0, 'demo menus exist');
    assert_true((int) $pdo->query('SELECT COUNT(*) FROM taxonomy')->fetchColumn() > 0, 'demo taxonomies exist');
    assert_eq(1, (int) $pdo->query("SELECT COUNT(*) FROM content WHERE slug = '404'")->fetchColumn(), 'the demo 404 page exists');

    $homepageId = (int) install_setting($pdo, 'homepage_id');
    assert_true($homepageId > 0, 'the homepage is set');
    $home = $pdo->prepare('SELECT title, status FROM content WHERE id = :id');
    $home->execute(['id' => $homepageId]);
    $home = $home->fetch();
    assert_eq('Home', $home['title']);
    assert_eq('published', $home['status']);

    assert_eq('Test site', install_setting($pdo, 'site_title'), 'the CLI title wins over the demo title');
    assert_eq('https://example.test', install_setting($pdo, 'site_url'));
    assert_eq('sv', install_setting($pdo, 'site_language'));
    assert_eq('Europe/Stockholm', install_setting($pdo, 'timezone'));
    assert_eq('hello@example.test', install_setting($pdo, 'contact_email'));
    assert_eq('sv', install_setting($pdo, 'admin_default_language'));

    assert_eq('wal', strtolower((string) $pdo->query('PRAGMA journal_mode')->fetchColumn()), 'WAL is enabled');
    assert_true((fileperms($dir . '/storage/data.sqlite') & 0020) !== 0, 'the database is group-writable');
});

t('a second install refuses the existing database', function () {
    $dir        = install_dir('second');
    $configFile = install_config($dir);

    assert_eq(0, install_run($configFile, install_args())['code'], 'the first install succeeds');

    $pdo       = install_db($dir);
    $content   = (int) $pdo->query('SELECT COUNT(*) FROM content')->fetchColumn();
    $config    = install_config_array($configFile);
    $run       = install_run($configFile, install_args());

    assert_eq(3, $run['code'], 'the second install exits 3');
    assert_contains('already exists', $run['stderr']);
    assert_eq($content, (int) $pdo->query('SELECT COUNT(*) FROM content')->fetchColumn(), 'the database is unchanged');
    assert_eq(true, $config['setup_completed']);
});

t('--empty installs the baseline without content or a homepage', function () {
    $dir        = install_dir('empty');
    $configFile = install_config($dir);

    $run = install_run($configFile, array_merge(install_args(), ['--empty']));

    assert_eq(0, $run['code'], 'the empty install exits 0');
    $result = json_decode($run['stdout'], true);
    assert_eq('empty', $result['mode']);
    assert_eq(0, (int) $result['content']);
    assert_eq('', $result['homepage']);

    $pdo = install_db($dir);
    assert_eq(2, (int) $pdo->query('SELECT COUNT(*) FROM users')->fetchColumn());
    assert_eq(0, (int) $pdo->query('SELECT COUNT(*) FROM content')->fetchColumn());
    assert_eq(null, install_setting($pdo, 'homepage_id'), 'there is no homepage');
    assert_eq(null, install_setting($pdo, 'menu_locations'), 'there are no menu assignments');
    assert_eq('Test site', install_setting($pdo, 'site_title'));
    assert_eq('https://example.test', install_setting($pdo, 'site_url'));
    assert_eq(true, install_config_array($configFile)['setup_completed'] ?? null);
});

t('--demo installs the local demo and its three users', function () {
    $dir        = install_dir('demo');
    $configFile = install_config($dir);

    $run = install_run($configFile, ['--demo']);

    assert_eq(0, $run['code'], 'the demo install exits 0');
    $result = json_decode($run['stdout'], true);
    assert_eq('demo', $result['mode']);
    assert_eq(3, count($result['users']));
    assert_true((int) $result['content'] > 0, 'the theme demo was imported');

    $pdo = install_db($dir);
    assert_eq(3, (int) $pdo->query('SELECT COUNT(*) FROM users')->fetchColumn());
    $users = $pdo->query('SELECT username, role FROM users ORDER BY username')->fetchAll();
    assert_eq(['admin', 'author', 'editor'], array_column($users, 'username'));
    assert_eq('Awesome site', install_setting($pdo, 'site_title'));
    assert_true((int) install_setting($pdo, 'homepage_id') > 0);
    assert_eq(true, install_config_array($configFile)['setup_completed'] ?? null);
    assert_eq('local', install_config_array($configFile)['env'] ?? null, 'the demo install is local');
});

t('--env chooses the environment of a CLI install', function () {
    $dir        = install_dir('env');
    $configFile = install_config($dir);

    $run = install_run($configFile, array_merge(install_args(), ['--env=local']));

    assert_eq(0, $run['code'], 'the install exits 0');
    assert_eq('local', install_config_array($configFile)['env'] ?? null);
});

t('usage and account errors exit 2 without creating a database', function () {
    $dir        = install_dir('errors');
    $configFile = install_config($dir);

    $assertNoDatabase = static function () use ($dir): void {
        assert_false(is_file($dir . '/storage/data.sqlite'), 'no database was created');
    };

    $run = install_run($configFile, []);
    assert_eq(2, $run['code'], 'missing required options exit 2');
    $assertNoDatabase();

    $duplicate = array_map(
        static fn(string $arg): string => str_starts_with($arg, '--admin-email=')
            ? '--admin-email=editor@example.test'
            : $arg,
        install_args()
    );
    assert_eq(2, install_run($configFile, $duplicate)['code'], 'duplicate emails exit 2');
    $assertNoDatabase();

    $badTimezone = array_map(
        static fn(string $arg): string => str_starts_with($arg, '--timezone=')
            ? '--timezone=Not/AZone'
            : $arg,
        install_args()
    );
    assert_eq(2, install_run($configFile, $badTimezone)['code'], 'an invalid timezone exits 2');
    $assertNoDatabase();

    assert_eq(2, install_run($configFile, ['--empty', '--demo'])['code'], '--empty --demo exits 2');
    $assertNoDatabase();

    assert_eq(2, install_run($configFile, ['--demo', '--site-url=https://example.test'])['code'], '--demo rejects site options');
    $assertNoDatabase();

    assert_eq(2, install_run($configFile, array_merge(install_args(), ['--env=staging']))['code'], 'an invalid environment exits 2');
    $assertNoDatabase();

    assert_eq(0, install_run($configFile, ['--help'])['code'], '--help exits 0');
    $assertNoDatabase();
});

t('an unwritable config fails without creating a database', function () {
    $dir        = install_dir('readonly');
    $configFile = install_config($dir);

    chmod($configFile, 0444);

    try {
        $run = install_run($configFile, install_args());
    } finally {
        chmod($configFile, 0644);
    }

    assert_eq(4, $run['code'], 'a read-only config exits 4');
    assert_false(is_file($dir . '/storage/data.sqlite'), 'no database was created');
});

exit(test_summary());
