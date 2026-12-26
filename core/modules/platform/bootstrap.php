<?php
declare(strict_types=1);

// Entry points load this file with a plain require in places, so guard against
// being included twice (which would redeclare every function below).
if (function_exists('config')) {
    return;
}

/*
|--------------------------------------------------------------------------
| Config Access
|--------------------------------------------------------------------------
*/

/**
 * The config file to load.
 *
 * CMS_CONFIG_FILE lets tests and alternate environments point at their own
 * config. It must be absolute, so the web entry point, config() and the CLI
 * resolve the same file regardless of the working directory.
 */
function config_file_path(): string
{
    $path = getenv('CMS_CONFIG_FILE');

    if ($path === false || $path === '') {
        return CMS_PATH . '/config.php';
    }

    if (!preg_match('#^(?:/|[A-Za-z]:[\\\\/])#', $path)) {
        throw new RuntimeException('CMS_CONFIG_FILE must be an absolute path.');
    }

    return $path;
}


function config(string $key, mixed $default = null): mixed
{
    if (!is_array($GLOBALS['cms_config_cache'] ?? null)) {
        $loaded = require config_file_path();
        $GLOBALS['cms_config_cache'] = is_array($loaded) ? $loaded : [];
    }

    $config = $GLOBALS['cms_config_cache'];
    $segments = explode('.', $key);
    $value = $config;

    foreach ($segments as $segment) {
        if (!is_array($value) || !array_key_exists($segment, $value)) {
            return $default;
        }
        $value = $value[$segment];
    }

    return $value;
}

/**
 * Drop the memoised config after config.php is created or changed.
 */
function config_cache_clear(): void
{
    $GLOBALS['cms_config_cache'] = null;
}


/**
 * Is the config file, or the directory that would hold it, writable?
 */
function config_file_writable(): bool
{
    $file = config_file_path();

    if (is_file($file)) {
        return is_writable($file);
    }

    $directory = dirname($file);

    return is_dir($directory) && is_writable($directory);
}


/**
 * The current config array, falling back to config.example.php before setup.
 *
 * @return array<string, mixed>
 */
function config_file_current(): array
{
    $file   = config_file_path();
    $source = is_file($file) ? $file : CMS_PATH . '/config.example.php';
    $config = require $source;

    return is_array($config) ? $config : [];
}


/**
 * Update the values setup and promotion own, creating config.php from the
 * example when it does not exist yet.
 *
 * @param array{env?: string, setup_completed?: bool, force_secrets?: bool} $changes
 * @return array<string, mixed> the config now on disk
 */
function config_file_update(array $changes = []): array
{
    $file = config_file_path();

    if (!config_file_writable()) {
        throw new RuntimeException('The config file is not writable: ' . $file);
    }

    $exists = is_file($file);
    $source = $exists ? $file : CMS_PATH . '/config.example.php';
    $text   = @file_get_contents($source);

    if (!is_string($text)) {
        throw new RuntimeException('The config template could not be read: ' . $source);
    }

    $config = config_file_current();
    $env    = $changes['env'] ?? ($config['env'] ?? 'production');

    if (!in_array($env, ['local', 'production'], true)) {
        throw new RuntimeException('Unknown environment: ' . $env);
    }

    $config['env'] = $env;

    if (array_key_exists('setup_completed', $changes)) {
        $config['setup_completed'] = (bool) $changes['setup_completed'];
    } else {
        $config['setup_completed'] = ($config['setup_completed'] ?? false) === true;
    }

    $security = is_array($config['security'] ?? null) ? $config['security'] : [];
    $force    = !empty($changes['force_secrets']);

    foreach (['form_secret', 'sso_secret'] as $key) {
        $value = $security[$key] ?? null;

        if ($force || !is_string($value) || strlen($value) < 32) {
            $security[$key] = bin2hex(random_bytes(32));
        }
    }

    $config['security'] = $security;

    $text = config_file_replace_scalar($text, 'env', $config['env']);
    $text = config_file_replace_scalar($text, 'setup_completed', $config['setup_completed']);

    $hasFormSecret = preg_match('/[\'"]form_secret[\'"]\s*=>/', $text) === 1;
    $hasSsoSecret  = preg_match('/[\'"]sso_secret[\'"]\s*=>/', $text) === 1;

    if ($hasFormSecret && $hasSsoSecret) {
        // Keep the example's comments when both keys are already present.
        $text = config_file_replace_scalar($text, 'form_secret', $security['form_secret']);
        $text = config_file_replace_scalar($text, 'sso_secret', $security['sso_secret']);
    } else {
        $text = config_file_replace_security($text, $security);
    }

    if (@file_put_contents($file, $text, LOCK_EX) === false) {
        throw new RuntimeException('The config file could not be written: ' . $file);
    }

    if (!$exists) {
        @chmod($file, 0640);
    }

    if (function_exists('opcache_invalidate')) {
        @opcache_invalidate($file, true);
    }

    config_cache_clear();
    $GLOBALS['config'] = $config;

    return $config;
}


/**
 * Replace one scalar config value while keeping the file's comments and layout.
 */
function config_file_replace_scalar(string $text, string $key, string|bool $value): string
{
    $quoted  = preg_quote($key, '/');
    $pattern = "/(['\"]{$quoted}['\"]\s*=>\s*)(?:'[^']*'|\"[^\"]*\"|true|false|null)/";
    $updated = preg_replace_callback(
        $pattern,
        static fn(array $matches): string => $matches[1] . var_export($value, true),
        $text,
        1,
        $count
    );

    if (!is_string($updated) || $count !== 1) {
        throw new RuntimeException("config.php has no '{$key}' value to update.");
    }

    return $updated;
}


/**
 * Replace the security array with the effective values.
 *
 * @param array<string, mixed> $security
 */
function config_file_replace_security(string $text, array $security): string
{
    $pattern = '/(?m)^([ \t]*)([\'\"]security[\'\"]\s*=>\s*)\[[^\]]*\]/';
    $updated = preg_replace_callback(
        $pattern,
        static function (array $matches) use ($security): string {
            $indent = $matches[1];
            $lines  = [];

            foreach ($security as $key => $value) {
                $lines[] = $indent . '    ' . var_export((string) $key, true) . ' => ' . var_export($value, true) . ',';
            }

            return $indent . $matches[2] . "[\n" . implode("\n", $lines) . "\n" . $indent . ']';
        },
        $text,
        1,
        $count
    );

    if (!is_string($updated) || $count !== 1) {
        throw new RuntimeException("config.php has no 'security' array to update.");
    }

    return $updated;
}


/*
|--------------------------------------------------------------------------
| Security headers
|--------------------------------------------------------------------------
|
| A conservative baseline sent with every response. No Content-Security-Policy
| is set here: admin responses add their own nonce-based policy in
| serve_admin(), while public pages stay on the baseline because cached HTML
| and the deliberate raw header/footer snippets cannot use per-request nonces.
| See the security model in DEVELOPERS.md.
*/

/**
 * The security headers for this request, name => value.
 *
 * Split from the sending so the HTTPS-only HSTS rule can be tested without a
 * TLS server.
 *
 * @return array<string, string>
 */
function security_headers(): array
{
    $headers = [
        'X-Content-Type-Options' => 'nosniff',
        'X-Frame-Options'        => 'SAMEORIGIN',
        'Referrer-Policy'        => 'strict-origin-when-cross-origin',
    ];

    // HSTS is a one-year commitment for this host, so it is only sent over TLS.
    // includeSubDomains is deliberately omitted: a sibling host still on plain
    // HTTP would be broken by it.
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');

    if ($https) {
        $headers['Strict-Transport-Security'] = 'max-age=31536000';
    }

    return $headers;
}


/**
 * Send the baseline. Called from the entry point so every response (front,
 * admin, media, redirects, error pages) carries it.
 */
function send_security_headers(): void
{
    foreach (security_headers() as $name => $value) {
        header($name . ': ' . $value);
    }
}

/**
 * The per-request nonce shared by the admin CSP header and its inline scripts.
 *
 * One value per request; repeated calls return the same nonce.
 */
function csp_nonce(): string
{
    static $nonce = null;

    if ($nonce === null) {
        $nonce = base64_encode(random_bytes(16));
    }

    return $nonce;
}


/*
|--------------------------------------------------------------------------
| Session boot
|--------------------------------------------------------------------------
*/

/**
 * Start the session with hardened defaults.
 *
 * Session files live in storage/sessions so the CMS does not depend on the
 * host's (often read-only) PHP session directory. Tests point this elsewhere
 * by defining CMS_SESSION_PATH before boot.
 */
function session_boot(): void
{
    if (session_status() !== PHP_SESSION_NONE) {
        return;
    }

    $sessionPath = defined('CMS_SESSION_PATH')
        ? CMS_SESSION_PATH
        : STORAGE_PATH . '/sessions';

    if (!is_dir($sessionPath)) {
        @mkdir($sessionPath, 0775, true);
    }

    if (is_dir($sessionPath) && is_writable($sessionPath)) {
        session_save_path($sessionPath);
    }

    $secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');

    session_set_cookie_params([
        'httponly' => true,
        'samesite' => 'Lax',
        'secure'   => $secure,
    ]);

    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');

    session_start();
}


/*
|--------------------------------------------------------------------------
| Core bootstrap
|--------------------------------------------------------------------------
*/

/**
 * Load the shared helper set once per request.
 *
 * Safe to call from every entry point (admin, front, tests) — repeated calls
 * are a no-op. `$withContent` pulls in the heavier content/taxonomy helpers
 * that the admin area needs and the cached front-end path does not.
 */
function bootstrap_core(): void
{
    // Two flags, because this file can be included before bootstrap_core() runs:
    //  * cms_boot_started    — we are inside this function
    //  * cms_boot_loaded     — the helper set is actually on disk
    if (!empty($GLOBALS['cms_boot_loaded'])) {
        return;
    }

    $GLOBALS['cms_boot_started'] = true;

    // platform — the foundation every other module may call.
    require_once CORE_PATH . '/modules/platform/db.php';
    require_once CORE_PATH . '/modules/platform/settings.php';
    require_once CORE_PATH . '/modules/platform/consent.php';
    require_once CORE_PATH . '/modules/platform/maintenance.php';
    require_once CORE_PATH . '/modules/platform/cache.php';
    require_once CORE_PATH . '/modules/platform/migrate.php';
    require_once CORE_PATH . '/modules/platform/validate.php';
    require_once CORE_PATH . '/modules/platform/throttle.php';
    require_once CORE_PATH . '/modules/platform/csrf.php';
    require_once CORE_PATH . '/modules/platform/activity.php';
    require_once CORE_PATH . '/modules/platform/analytics.php';
    require_once CORE_PATH . '/modules/platform/pagination.php';
    require_once CORE_PATH . '/modules/platform/zip.php';
    require_once CORE_PATH . '/modules/platform/theme.php';
    require_once CORE_PATH . '/modules/platform/taxonomies.php';
    require_once CORE_PATH . '/modules/platform/locales.php';
    require_once CORE_PATH . '/modules/platform/http.php';
    require_once CORE_PATH . '/modules/platform/content-locales.php';
    require_once CORE_PATH . '/modules/platform/mail.php';
    require_once CORE_PATH . '/modules/platform/datetime.php';
    // User functions (current_user, is_logged_in) are needed by capability
    // checks on BOTH entry points. The front end used to omit this file, so
    // can_preview_content() could never resolve a signed-in user.
    require_once CORE_PATH . '/modules/platform/auth.php';
    require_once CORE_PATH . '/modules/platform/sso.php';
    require_once CORE_PATH . '/modules/platform/preview.php';
    require_once CORE_PATH . '/modules/platform/access.php';
    require_once CORE_PATH . '/modules/platform/i18n.php';

    // media
    require_once CORE_PATH . '/modules/media/media.php';
    require_once CORE_PATH . '/modules/media/translations.php';
    require_once CORE_PATH . '/modules/media/upload.php';

    // admin shell
    require_once CORE_PATH . '/modules/admin/admin.php';
    require_once CORE_PATH . '/modules/admin/nav.php';
    require_once CORE_PATH . '/modules/admin/media-usage.php';

    // content
    require_once CORE_PATH . '/modules/content/content.php';
    require_once CORE_PATH . '/modules/content/translations.php';
    require_once CORE_PATH . '/modules/content/taxonomy.php';
    require_once CORE_PATH . '/modules/content/trash.php';
    require_once CORE_PATH . '/modules/content/components.php';
    require_once CORE_PATH . '/modules/content/meta.php';
    require_once CORE_PATH . '/modules/content/checklist.php';
    require_once CORE_PATH . '/modules/content/versions.php';
    require_once CORE_PATH . '/modules/content/publishing.php';
    require_once CORE_PATH . '/modules/content/search.php';
    require_once CORE_PATH . '/modules/content/redirects.php';
    require_once CORE_PATH . '/modules/content/menus.php';
    require_once CORE_PATH . '/modules/content/editor.php';

    // render
    require_once CORE_PATH . '/modules/render/images.php';
    require_once CORE_PATH . '/modules/render/theme.php';
    require_once CORE_PATH . '/modules/render/icons.php';

    // seo
    require_once CORE_PATH . '/modules/seo/seo.php';
    require_once CORE_PATH . '/modules/seo/manifest.php';
    require_once CORE_PATH . '/modules/seo/sitemap.php';
    require_once CORE_PATH . '/modules/seo/robots.php';

    // forms
    require_once CORE_PATH . '/modules/forms/definitions.php';
    require_once CORE_PATH . '/modules/forms/submissions.php';

    // operations
    require_once CORE_PATH . '/modules/operations/export.php';
    require_once CORE_PATH . '/modules/operations/backup.php';
    require_once CORE_PATH . '/modules/operations/restore.php';
    require_once CORE_PATH . '/modules/operations/update.php';
    require_once CORE_PATH . '/modules/operations/promote.php';
    require_once CORE_PATH . '/modules/operations/content-package.php';
    require_once CORE_PATH . '/modules/operations/health.php';

    $GLOBALS['cms_boot_loaded'] = true;
}
