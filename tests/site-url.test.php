<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Site URL command
|--------------------------------------------------------------------------
|
| Runs bin/set-site-url.php against a temp install to check the canonical
| origin, cache invalidation and sitemap refresh.
|
*/

require __DIR__ . '/bootstrap.php';

function site_url_dir(string $name): string
{
    $dir = test_tmp_root() . '/site-url-' . $name . '-' . bin2hex(random_bytes(4));

    if (!mkdir($dir, 0775, true) && !is_dir($dir)) {
        throw new RuntimeException('Could not create the site URL fixture.');
    }

    return $dir;
}

/**
 * @return array{0: int, 1: string}
 */
function site_url_exec(string $command): array
{
    $output = [];
    $code = 0;
    exec($command . ' 2>&1', $output, $code);

    return [$code, implode("\n", $output)];
}

function site_url_config(string $dir): string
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

function site_url_db(string $dir): PDO
{
    $pdo = new PDO('sqlite:' . $dir . '/storage/data.sqlite');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

    return $pdo;
}

function site_url_setting(PDO $pdo, string $key): ?string
{
    $stmt = $pdo->prepare("SELECT `value` FROM settings WHERE `key` = :key");
    $stmt->execute(['key' => $key]);
    $value = $stmt->fetchColumn();

    return $value === false ? null : (string) $value;
}

t('set-site-url updates the canonical origin, cache and sitemap', function () {
    $dir        = site_url_dir('seturl');
    mkdir($dir . '/storage', 0775, true);
    $configFile = site_url_config($dir);

    [, $installOutput] = site_url_exec(
        'CMS_CONFIG_FILE=' . escapeshellarg($configFile)
        . ' ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(CMS_PATH . '/bin/install.php')
        . ' ' . escapeshellarg('--site-url=https://staging.test')
        . ' ' . escapeshellarg('--site-title=Test site')
        . ' ' . escapeshellarg('--editor-user=editor')
        . ' ' . escapeshellarg('--editor-email=editor@example.test')
        . ' ' . escapeshellarg('--admin-user=admin')
        . ' ' . escapeshellarg('--admin-email=admin@example.test')
    );

    assert_true(is_file($dir . '/storage/data.sqlite'), 'the install created a database: ' . $installOutput);

    $before = hash_file('sha256', $configFile);

    if (!is_dir($dir . '/storage/cache')) {
        mkdir($dir . '/storage/cache', 0775, true);
    }

    file_put_contents($dir . '/storage/cache/home.html', 'cached page');

    [$code, $output] = site_url_exec(
        'CMS_CONFIG_FILE=' . escapeshellarg($configFile)
        . ' ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(CMS_PATH . '/bin/set-site-url.php')
        . ' https://public.test'
    );

    assert_eq(0, $code, 'set-site-url exits 0: ' . $output);
    $result = json_decode($output, true);
    assert_true(is_array($result) && ($result['ok'] ?? false) === true, 'set-site-url returns success JSON');

    $pdo = site_url_db($dir);
    assert_eq('https://public.test', site_url_setting($pdo, 'site_url'));
    assert_false(is_file($dir . '/storage/cache/home.html'), 'the HTML cache is cleared');

    $sitemap = (string) file_get_contents($dir . '/storage/sitemap.xml');
    assert_contains('https://public.test', $sitemap, 'the sitemap uses the new origin');

    assert_eq($before, hash_file('sha256', $configFile), 'config.php is not rewritten');

    [$badCode, $badOutput] = site_url_exec(
        'CMS_CONFIG_FILE=' . escapeshellarg($configFile)
        . ' ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(CMS_PATH . '/bin/set-site-url.php')
        . ' https://public.test/path'
    );

    assert_eq(2, $badCode, 'a path is rejected: ' . $badOutput);
    assert_eq('https://public.test', site_url_setting($pdo, 'site_url'), 'the setting is unchanged after a bad URL');
    assert_contains('https://public.test', (string) file_get_contents($dir . '/storage/sitemap.xml'), 'the sitemap is unchanged');
    assert_eq($before, hash_file('sha256', $configFile), 'config.php is still untouched');
});

t('set-site-url refuses a missing or empty database', function () {
    $dir = site_url_dir('seturl-missing');
    mkdir($dir . '/storage', 0775, true);
    $configFile = site_url_config($dir);

    $run = static fn(): array => site_url_exec(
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
