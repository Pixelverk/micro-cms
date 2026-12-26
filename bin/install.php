<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Headless installer
|--------------------------------------------------------------------------
|
| php bin/install.php with CMS_CONFIG_FILE pointing at the site's config.
|
| Default: the active theme's demo + an editor and an administrator account.
| --empty: no demo, no homepage.
| --demo: the demo + the three local demo users, always env local.
|
| The config file is created from config.example.php when it is missing, and
| missing or short signing secrets are generated. A new config defaults to
| production unless --env is passed.
|
| Success prints one JSON object to stdout. Errors go to stderr with a
| non-zero exit: 2 usage, 3 existing database, 4 config/write, 5 database,
| 6 theme demo.
|
*/

define('CMS_PATH', dirname(__DIR__));
define('CORE_PATH', CMS_PATH . '/core');

date_default_timezone_set('UTC');

require_once CORE_PATH . '/modules/platform/bootstrap.php';

function install_usage(): string
{
    return <<<TXT
Usage:
  php bin/install.php --site-url=URL --site-title=TITLE \\
      --editor-user=NAME --editor-email=EMAIL \\
      --admin-user=NAME --admin-email=EMAIL [options]

  php bin/install.php --empty [same site and account options]
  php bin/install.php --demo

Options:
  --site-url=URL          Canonical origin, e.g. https://example.com
  --site-title=TITLE      Site title
  --env=local|production  Environment (default: production; --demo is local)
  --language=CODE         Site language (default sv)
  --timezone=ZONE         IANA timezone (default Europe/Stockholm)
  --contact-email=EMAIL   Contact address (default: the administrator email)
  --admin-language=CODE   Admin language: en or sv (default: the site language
                          when it is supported, otherwise en)
  --editor-user=NAME      Editor account (role editor)
  --editor-email=EMAIL
  --admin-user=NAME       Administrator account (role admin)
  --admin-email=EMAIL
  --empty                 No theme demo; no homepage until one is set
  --demo                  Local demo: theme demo + admin/editor/author demo
                          users, env local and the local defaults
  --help                  This text

CMS_CONFIG_FILE must point at the install's config file (absolute).
TXT;
}

function install_fail(string $message, int $code = 2): void
{
    fwrite(STDERR, "install: {$message}\n");
    exit($code);
}

$options = [];
$flags   = [];

$valueOptions = [
    'site-url', 'site-title', 'env', 'language', 'timezone', 'contact-email',
    'editor-user', 'editor-email', 'admin-user', 'admin-email', 'admin-language',
];
$flagOptions = ['empty', 'demo', 'help'];

for ($i = 1; $i < $argc; $i++) {
    $arg = $argv[$i];

    if (!str_starts_with($arg, '--')) {
        install_fail("unexpected argument '{$arg}'");
    }

    $name  = substr($arg, 2);
    $value = null;

    if (str_contains($name, '=')) {
        [$name, $value] = explode('=', $name, 2);
    }

    if (in_array($name, $flagOptions, true)) {
        if ($value !== null) {
            install_fail("--{$name} takes no value");
        }

        $flags[$name] = true;
        continue;
    }

    if (!in_array($name, $valueOptions, true)) {
        install_fail("unknown option --{$name}");
    }

    if ($value === null) {
        $i++;

        if ($i >= $argc) {
            install_fail("--{$name} needs a value");
        }

        $value = $argv[$i];

        if (str_starts_with($value, '--')) {
            install_fail("--{$name} needs a value");
        }
    }

    if (array_key_exists($name, $options)) {
        install_fail("--{$name} was given more than once");
    }

    $options[$name] = $value;
}

if (isset($flags['help'])) {
    echo install_usage(), "\n";
    exit(0);
}

if (isset($flags['empty']) && isset($flags['demo'])) {
    install_fail('--empty and --demo are mutually exclusive');
}

$demo  = isset($flags['demo']);
$empty = isset($flags['empty']);

if ($demo && $options) {
    install_fail('--demo takes no site or account options');
}

// ------------------------------------------------------------------ config

if (getenv('CMS_CONFIG_FILE') === false || getenv('CMS_CONFIG_FILE') === '') {
    install_fail('CMS_CONFIG_FILE must point at the install config file (absolute)', 4);
}

try {
    $configFile = config_file_path();
} catch (Throwable $exception) {
    install_fail($exception->getMessage(), 4);
}

if (!config_file_writable()) {
    install_fail("the config file or its directory is not writable: {$configFile}", 4);
}

$configExists = is_file($configFile);

try {
    $config = config_file_current();
} catch (Throwable $exception) {
    install_fail('the config file could not be loaded: ' . $exception->getMessage(), 4);
}

define('STORAGE_PATH', $config['storage_path'] ?? CMS_PATH . '/storage');

try {
    bootstrap_core();
} catch (Throwable $exception) {
    install_fail('the module set could not be loaded: ' . $exception->getMessage(), 5);
}

require CORE_PATH . '/bootstrap/setup.php';

// ------------------------------------------------------------------ profile

if ($demo) {
    $profile = setup_demo_profile();
} else {
    foreach (['site-url', 'site-title', 'editor-user', 'editor-email', 'admin-user', 'admin-email'] as $required) {
        if (!isset($options[$required]) || trim((string) $options[$required]) === '') {
            install_fail("--{$required} is required");
        }
    }

    $siteUrl    = trim((string) $options['site-url']);
    $siteTitle  = trim((string) $options['site-title']);
    $language   = (string) ($options['language'] ?? 'sv');
    $timezone   = (string) ($options['timezone'] ?? 'Europe/Stockholm');
    $editorUser = trim((string) $options['editor-user']);
    $editorMail = trim((string) $options['editor-email']);
    $adminUser  = trim((string) $options['admin-user']);
    $adminMail  = trim((string) $options['admin-email']);
    $contact    = trim((string) ($options['contact-email'] ?? $adminMail));

    if (!validate_site_url($siteUrl)) {
        install_fail('--site-url must be an absolute origin such as https://example.com');
    }

    if (!validate_language_code($language)) {
        install_fail('--language must be a two-letter language code');
    }

    if (!in_array($timezone, timezone_identifiers_list(), true)) {
        install_fail('--timezone must be an IANA timezone');
    }

    if (!validate_email($editorMail) || !validate_email($adminMail) || !validate_email($contact)) {
        install_fail('the editor, administrator and contact emails must be valid');
    }

    if (!preg_match('/^[a-z0-9._-]{3,32}$/', $editorUser)
        || !preg_match('/^[a-z0-9._-]{3,32}$/', $adminUser)
    ) {
        install_fail('usernames must be 3-32 characters of a-z, 0-9, dot, underscore or dash');
    }

    if ($editorUser === $adminUser) {
        install_fail('the editor and administrator usernames must differ');
    }

    if (strtolower($editorMail) === strtolower($adminMail)) {
        install_fail('the editor and administrator emails must differ');
    }

    $adminLanguage = (string) ($options['admin-language']
        ?? (array_key_exists($language, admin_languages()) ? $language : 'en'));

    if (!array_key_exists($adminLanguage, admin_languages())) {
        install_fail('--admin-language must be en or sv');
    }

    $editorPassword = bin2hex(random_bytes(16));
    $adminPassword  = bin2hex(random_bytes(16));

    $profile = [
        'mode'                   => $empty ? 'empty' : 'standard',
        'site_url'               => $siteUrl,
        'site_title'             => $siteTitle,
        'site_language'          => $language,
        'timezone'               => $timezone,
        'contact_email'          => $contact,
        'admin_default_language' => $adminLanguage,
        'editor' => [
            'username' => $editorUser,
            'email'    => $editorMail,
            'password' => $editorPassword,
        ],
        'admin' => [
            'username' => $adminUser,
            'email'    => $adminMail,
            'password' => $adminPassword,
        ],
    ];
}

$envOption = isset($options['env']) ? trim((string) $options['env']) : '';

if ($envOption !== '' && !in_array($envOption, ['local', 'production'], true)) {
    install_fail('--env must be local or production');
}

if ($envOption !== '') {
    $targetEnv = $envOption;
} elseif ($demo) {
    $targetEnv = 'local';
} elseif (!$configExists) {
    $targetEnv = 'production';
} else {
    $targetEnv = ($config['env'] ?? 'production') === 'local' ? 'local' : 'production';
}

try {
    config_file_update(['env' => $targetEnv]);
} catch (Throwable $exception) {
    install_fail($exception->getMessage(), 4);
}

// ------------------------------------------------------------------ storage

if (!is_dir(STORAGE_PATH) && !is_writable(dirname(STORAGE_PATH))) {
    install_fail("the storage directory's parent is not writable: " . dirname(STORAGE_PATH), 4);
}

if (is_dir(STORAGE_PATH) && !is_writable(STORAGE_PATH)) {
    install_fail('the storage directory is not writable: ' . STORAGE_PATH, 4);
}

if (is_file(STORAGE_PATH . '/data.sqlite')) {
    install_fail('a database already exists at ' . STORAGE_PATH . '/data.sqlite', 3);
}

// ------------------------------------------------------------------ install

try {
    $result = setup_install($profile);
} catch (RuntimeException $exception) {
    $code = (int) $exception->getCode();

    install_fail($exception->getMessage(), in_array($code, [2, 3, 4, 5, 6], true) ? $code : 5);
} catch (Throwable $exception) {
    install_fail('install failed: ' . $exception->getMessage(), 5);
}

$result['env'] = $targetEnv;

echo json_encode(
    $result,
    JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT
), "\n";
