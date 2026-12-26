<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Promote a local site to production
|--------------------------------------------------------------------------
|
| php bin/promote.php --site-url=URL \
|     --editor-user=NAME --editor-email=EMAIL \
|     --admin-user=NAME --admin-email=EMAIL
|
| Reads the install from CMS_CONFIG_FILE, switches the config to production,
| creates real editor and administrator accounts, removes the demo accounts,
| reassigns their content and rebuilds the derived data. It prints one JSON
| object with the generated passwords.
|
*/

define('CMS_PATH', dirname(__DIR__));
define('CORE_PATH', CMS_PATH . '/core');

date_default_timezone_set('UTC');

require_once CORE_PATH . '/modules/platform/bootstrap.php';

function promote_usage(): string
{
    return <<<TXT
Usage:
  php bin/promote.php --site-url=URL \\
      --editor-user=NAME --editor-email=EMAIL \\
      --admin-user=NAME --admin-email=EMAIL

Options:
  --site-url=URL          The production origin, e.g. https://example.com
  --editor-user=NAME      Replacement editor account
  --editor-email=EMAIL
  --admin-user=NAME       Replacement administrator account
  --admin-email=EMAIL
  --help                  This text

CMS_CONFIG_FILE must point at the install's config file (absolute).
The site must be local; production sites refuse promotion.
TXT;
}

function promote_fail(string $message, int $code = 2): void
{
    fwrite(STDERR, "promote: {$message}\n");
    exit($code);
}

$options = [];
$valueOptions = ['site-url', 'editor-user', 'editor-email', 'admin-user', 'admin-email'];

for ($i = 1; $i < $argc; $i++) {
    $arg = $argv[$i];

    if (!str_starts_with($arg, '--')) {
        promote_fail("unexpected argument '{$arg}'");
    }

    $name  = substr($arg, 2);
    $value = null;

    if (str_contains($name, '=')) {
        [$name, $value] = explode('=', $name, 2);
    }

    if ($name === 'help') {
        echo promote_usage(), "\n";
        exit(0);
    }

    if (!in_array($name, $valueOptions, true)) {
        promote_fail("unknown option --{$name}");
    }

    if ($value === null) {
        $i++;

        if ($i >= $argc || str_starts_with($argv[$i], '--')) {
            promote_fail("--{$name} needs a value");
        }

        $value = $argv[$i];
    }

    if (array_key_exists($name, $options)) {
        promote_fail("--{$name} was given more than once");
    }

    $options[$name] = $value;
}

foreach (['site-url', 'editor-user', 'editor-email', 'admin-user', 'admin-email'] as $required) {
    if (!isset($options[$required]) || trim((string) $options[$required]) === '') {
        promote_fail("--{$required} is required");
    }
}

if (getenv('CMS_CONFIG_FILE') === false || getenv('CMS_CONFIG_FILE') === '') {
    promote_fail('CMS_CONFIG_FILE must point at the install config file (absolute)', 4);
}

try {
    $configFile = config_file_path();
} catch (Throwable $exception) {
    promote_fail($exception->getMessage(), 4);
}

if (!is_file($configFile)) {
    promote_fail("the config file does not exist: {$configFile}", 4);
}

try {
    $config = config_file_current();
} catch (Throwable $exception) {
    promote_fail('the config file could not be loaded: ' . $exception->getMessage(), 4);
}

define('STORAGE_PATH', $config['storage_path'] ?? CMS_PATH . '/storage');

try {
    bootstrap_core();
} catch (Throwable $exception) {
    promote_fail('the module set could not be loaded: ' . $exception->getMessage(), 1);
}

$input = [
    'site_url'     => trim((string) $options['site-url']),
    'editor_user'  => trim((string) $options['editor-user']),
    'editor_email' => trim((string) $options['editor-email']),
    'admin_user'   => trim((string) $options['admin-user']),
    'admin_email'  => trim((string) $options['admin-email']),
];

$problems = promote_problems($input);

if ($problems) {
    promote_fail(implode(' ', $problems));
}

try {
    $result = promote_site($input);
} catch (Throwable $exception) {
    promote_fail($exception->getMessage(), 1);
}

echo json_encode($result, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), "\n";
