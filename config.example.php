<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Config template
|--------------------------------------------------------------------------
|
| Setup creates config.php from this file when it is missing and fills in
| missing signing secrets. It can also be copied by hand. It lists every key
| the CMS reads: env, url, setup_completed, storage_path, the two secrets and
| the runtime limits.
|
| Do not serve this file; the request contracts block every .php except
| index.php.
|
*/

return [

    // --------------------------------------------------
    // Environment
    // --------------------------------------------------
    'env' => 'production', // local | production

    // Base URL in root
    'url' => '',
    // Base URL in subfolder
    //'url' => '/micro-cms',

    // Debug switch: when true, request timings are appended to
    // storage/logs/perf.log. Leave it off in production.
    'perf_logging' => false,

    // Setup and the installer flip this to true once the database and config
    // are ready.
    'setup_completed' => false,

    // Optional: keep the database and uploads outside the release directory.
    'storage_path' => __DIR__ . '/storage',

    // --------------------------------------------------
    // Session & auth
    // --------------------------------------------------
    'session' => [
        'timeout' => 3600, // seconds
    ],

    'security' => [
        'password_min_length' => 10,

        // Signs the cache-safe tokens used by public forms (contact, newsletter).
        // Setup generates a random value per site when this is missing or short.
        'form_secret' => null,

        // Signs the one-click login handoff. Setup generates a random value per
        // site when this is missing or short; see the SSO contract in DEVELOPERS.md.
        'sso_secret' => null,

        // Login throttling
        'login_max_attempts' => 5,
        'login_lockout_seconds' => 900,
    ],

    'cache_lifetime' => 3600, // seconds

    // How long to keep audit-log entries (see core/modules/platform/activity.php).
    'activity' => [
        'retention_days' => 180,
    ],

    // How many revisions to keep per content item (see core/modules/content/versions.php).
    'versions' => [
        'keep' => 20,
    ],

    // How long trashed content is kept before it is purged automatically
    // (see core/modules/content/content.php).
    'trash' => [
        'retention_days' => 30,
    ],

];
