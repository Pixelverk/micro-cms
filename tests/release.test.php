<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Release, upgrade and cutover
|--------------------------------------------------------------------------
|
| Builds a runtime template from the working tree, upgrades a temp site from
| it, and runs the site_url cutover command against a real temp install.
|
*/

require __DIR__ . '/bootstrap.php';

function release_dir(string $name): string
{
    $dir = test_tmp_root() . '/release-' . $name . '-' . bin2hex(random_bytes(4));

    if (!mkdir($dir, 0775, true) && !is_dir($dir)) {
        throw new RuntimeException('Could not create the release fixture.');
    }

    return $dir;
}

/**
 * @return array{0: int, 1: string}
 */
function release_exec(string $command): array
{
    $output = [];
    $code   = 0;

    exec($command . ' 2>&1', $output, $code);

    return [$code, implode("\n", $output)];
}

function release_config(string $dir): string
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

function release_db(string $dir): PDO
{
    $pdo = new PDO('sqlite:' . $dir . '/storage/data.sqlite');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

    return $pdo;
}

function release_setting(PDO $pdo, string $key): ?string
{
    $stmt = $pdo->prepare("SELECT `value` FROM settings WHERE `key` = :key");
    $stmt->execute(['key' => $key]);
    $value = $stmt->fetchColumn();

    return $value === false ? null : (string) $value;
}

t('the release contains the runtime and excludes the rest', function () {
    $template = release_dir('build');

    [$code, $output] = release_exec(
        'CMS_TEMPLATE_DIR=' . escapeshellarg($template)
        . ' sh ' . escapeshellarg(CMS_PATH . '/deploy/build-release.sh')
    );

    assert_eq(0, $code, 'build-release exits 0: ' . $output);

    foreach ([
        'index.php', 'admin', 'core', 'theme', 'bin', 'config.example.php',
        'VERSION', '.htaccess', 'bin/install.php', 'bin/set-site-url.php',
        'bin/upgrade.sh', 'theme/theme.php', 'core/bootstrap/setup.php',
        'admin/settings.php', 'deploy/caddy/site.caddy', 'deploy/caddy/README.md',
    ] as $path) {
        assert_true(file_exists($template . '/' . $path), "release contains {$path}");
    }

    foreach ([
        'config.php', 'tests', 'storage', 'plan.md', 'README.md', '.git',
        'deploy/build-release.sh',
    ] as $path) {
        assert_false(file_exists($template . '/' . $path), "release excludes {$path}");
    }

    assert_eq(
        trim((string) file_get_contents(CMS_PATH . '/VERSION')),
        trim((string) file_get_contents($template . '/VERSION')),
        'VERSION is copied'
    );

    assert_contains('sso_secret', (string) file_get_contents($template . '/config.example.php'), 'the config example has the SSO key');
    assert_true(is_executable($template . '/bin/upgrade.sh'), 'upgrade.sh stays executable');
});

t('upgrade.sh replaces code but preserves config, storage and theme', function () {
    $template = release_dir('upgrade-template');
    [, $buildOutput] = release_exec(
        'CMS_TEMPLATE_DIR=' . escapeshellarg($template)
        . ' sh ' . escapeshellarg(CMS_PATH . '/deploy/build-release.sh')
    );

    $site = release_dir('upgrade-site');
    mkdir($site . '/storage', 0775, true);
    mkdir($site . '/theme', 0775, true);

    file_put_contents($site . '/index.php', 'old index');
    file_put_contents($site . '/config.php', 'keep config');
    file_put_contents($site . '/storage/data.txt', 'keep data');
    file_put_contents($site . '/theme/theme.php', 'keep theme');
    file_put_contents($site . '/VERSION', "0.0.0\n");

    [$code, $output] = release_exec(
        'CMS_TEMPLATE_DIR=' . escapeshellarg($template)
        . ' sh ' . escapeshellarg(CMS_PATH . '/bin/upgrade.sh') . ' ' . escapeshellarg($site)
    );

    assert_eq(0, $code, 'upgrade exits 0: ' . $output . ' / ' . $buildOutput);
    assert_contains('0.0.0', $output, 'the old version is printed');
    assert_contains(trim((string) file_get_contents($template . '/VERSION')), $output, 'the new version is printed');

    assert_eq((string) file_get_contents($template . '/index.php'), (string) file_get_contents($site . '/index.php'), 'code is replaced');
    assert_eq(trim((string) file_get_contents($template . '/VERSION')), trim((string) file_get_contents($site . '/VERSION')), 'VERSION is updated');
    assert_eq('keep config', (string) file_get_contents($site . '/config.php'), 'config.php is preserved');
    assert_eq('keep data', (string) file_get_contents($site . '/storage/data.txt'), 'storage is preserved');
    assert_eq('keep theme', (string) file_get_contents($site . '/theme/theme.php'), 'theme is preserved');
});

t('set-site-url updates the canonical origin, cache and sitemap', function () {
    $dir        = release_dir('seturl');
    mkdir($dir . '/storage', 0775, true);
    $configFile = release_config($dir);

    [, $installOutput] = release_exec(
        'CMS_CONFIG_FILE=' . escapeshellarg($configFile)
        . ' ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(CMS_PATH . '/bin/install.php')
        . ' ' . escapeshellarg('--site-url=https://staging.test')
        . ' ' . escapeshellarg('--site-title=Release site')
        . ' ' . escapeshellarg('--client-user=client')
        . ' ' . escapeshellarg('--client-email=client@example.test')
        . ' ' . escapeshellarg('--staff-user=staff')
        . ' ' . escapeshellarg('--staff-email=staff@example.test')
    );

    assert_true(is_file($dir . '/storage/data.sqlite'), 'the install created a database: ' . $installOutput);

    $before = hash_file('sha256', $configFile);

    if (!is_dir($dir . '/storage/cache')) {
        mkdir($dir . '/storage/cache', 0775, true);
    }

    file_put_contents($dir . '/storage/cache/home.html', 'cached page');

    [$code, $output] = release_exec(
        'CMS_CONFIG_FILE=' . escapeshellarg($configFile)
        . ' ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(CMS_PATH . '/bin/set-site-url.php')
        . ' https://public.test'
    );

    assert_eq(0, $code, 'set-site-url exits 0: ' . $output);
    $result = json_decode($output, true);
    assert_true(is_array($result) && ($result['ok'] ?? false) === true, 'set-site-url returns success JSON');

    $pdo = release_db($dir);
    assert_eq('https://public.test', release_setting($pdo, 'site_url'));
    assert_false(is_file($dir . '/storage/cache/home.html'), 'the HTML cache is cleared');

    $sitemap = (string) file_get_contents($dir . '/storage/sitemap.xml');
    assert_contains('https://public.test', $sitemap, 'the sitemap uses the new origin');

    assert_eq($before, hash_file('sha256', $configFile), 'config.php is not rewritten');

    [$badCode, $badOutput] = release_exec(
        'CMS_CONFIG_FILE=' . escapeshellarg($configFile)
        . ' ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(CMS_PATH . '/bin/set-site-url.php')
        . ' https://public.test/path'
    );

    assert_eq(2, $badCode, 'a path is rejected: ' . $badOutput);
    assert_eq('https://public.test', release_setting($pdo, 'site_url'), 'the setting is unchanged after a bad URL');
    assert_contains('https://public.test', (string) file_get_contents($dir . '/storage/sitemap.xml'), 'the sitemap is unchanged');
    assert_eq($before, hash_file('sha256', $configFile), 'config.php is still untouched');
});

t('set-site-url refuses a missing or empty database', function () {
    $dir = release_dir('seturl-missing');
    mkdir($dir . '/storage', 0775, true);
    $configFile = release_config($dir);

    $run = static fn(): array => release_exec(
        'CMS_CONFIG_FILE=' . escapeshellarg($configFile)
        . ' ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(CMS_PATH . '/bin/set-site-url.php')
        . ' https://public.test'
    );

    [$code, $output] = $run();
    assert_eq(1, $code, 'a missing database exits 1: ' . $output);
    assert_contains('missing or empty', $output);

    file_put_contents($dir . '/storage/data.sqlite', '');

    [$code, $output] = $run();
    assert_eq(1, $code, 'an empty database exits 1: ' . $output);
    assert_contains('missing or empty', $output);
});

t('the shared site URL validator accepts origins and blank, not paths', function () {
    assert_true(validate_site_url('https://example.com'));
    assert_true(validate_site_url('http://example.com:8080'));
    assert_false(validate_site_url('https://example.com/path'));
    assert_false(validate_site_url('https://example.com/'));
    assert_false(validate_site_url(''));
    assert_true(validate_site_url('', true));
});

exit(test_summary());
