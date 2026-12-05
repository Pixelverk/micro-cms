<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Set the canonical origin
|--------------------------------------------------------------------------
|
| php bin/set-site-url.php https://example.com
|
| Reads the install from CMS_CONFIG_FILE, updates the site_url setting, clears
| the HTML cache and regenerates the sitemap. config.php is not touched.
|
*/

define('CMS_PATH', dirname(__DIR__));
define('CORE_PATH', CMS_PATH . '/core');

date_default_timezone_set('UTC');

require_once CORE_PATH . '/modules/platform/bootstrap.php';

function set_site_url_fail(string $message, int $code = 1): void
{
    fwrite(STDERR, "set-site-url: {$message}\n");
    exit($code);
}

if ($argc !== 2) {
    set_site_url_fail('usage: php bin/set-site-url.php https://example.com', 2);
}

$url = trim((string) $argv[1]);

if (getenv('CMS_CONFIG_FILE') === false || getenv('CMS_CONFIG_FILE') === '') {
    set_site_url_fail('CMS_CONFIG_FILE must point at the install config file (absolute)', 2);
}

try {
    $configFile = config_file_path();
    $config     = require $configFile;
} catch (Throwable $exception) {
    set_site_url_fail($exception->getMessage(), 2);
}

define('STORAGE_PATH', $config['storage_path'] ?? CMS_PATH . '/storage');

try {
    bootstrap_core();
} catch (Throwable $exception) {
    set_site_url_fail('the module set could not be loaded: ' . $exception->getMessage(), 1);
}

if (!validate_site_url($url)) {
    set_site_url_fail('the URL must be an absolute origin such as https://example.com', 2);
}

$dbPath = STORAGE_PATH . '/data.sqlite';

if (!is_file($dbPath) || filesize($dbPath) === 0) {
    set_site_url_fail('the database is missing or empty; install the site first', 1);
}

try {
    save_settings(['site_url' => $url]);

    // site_origin() is memoised; force the new value before the sitemap read.
    site_origin(true);
    save_sitemap();
} catch (Throwable $exception) {
    set_site_url_fail($exception->getMessage(), 1);
}

echo json_encode(
    ['ok' => true, 'site_url' => $url],
    JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT
), "\n";
