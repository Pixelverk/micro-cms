<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Installer
|--------------------------------------------------------------------------
|
| The web first-run path and bin/install.php share these functions. They do no
| output: setup_web_run() owns the browser response and the CLI owns stdout.
| setup.php is the schema source of truth for fresh installs.
|
*/

if (function_exists('setup_install')) {
    return;
}

require_once CORE_PATH . '/modules/platform/bootstrap.php';

/**
 * The local/demo profile: the three demo users and the active theme's demo.
 */
function setup_demo_profile(): array
{
    return [
        'mode'                   => 'demo',
        'site_url'               => '',
        'site_title'             => 'Awesome site',
        'site_language'          => 'en',
        'timezone'               => 'Europe/Stockholm',
        'contact_email'          => 'test-admin@domain.com',
        'admin_default_language' => 'en',
    ];
}

/**
 * Create every table and index a fresh install needs.
 */
function setup_schema(PDO $pdo): void
{
    $pdo->exec("
    CREATE TABLE content (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        type TEXT NOT NULL,
        slug TEXT NOT NULL,
        parent_id INTEGER NULL,
        title TEXT NOT NULL,
        status TEXT NOT NULL DEFAULT 'draft',
        layout TEXT,
        header TEXT,
        footer TEXT,
        meta JSON,
        body JSON NOT NULL,
        published_at INTEGER,
        scheduled_at INTEGER,
        created_by INTEGER NULL,
        updated_by INTEGER NULL,
        search_text TEXT NULL,
        created_at INTEGER NOT NULL,
        updated_at INTEGER NOT NULL,
        deleted_at INTEGER NULL,
        UNIQUE(type, parent_id, slug)
    );
    ");

    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_content_visibility ON content (type, status, published_at)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_content_parent ON content (parent_id)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_content_search ON content (search_text)");

    $pdo->exec("
    CREATE TABLE content_versions (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        content_id INTEGER NOT NULL,
        version INTEGER NOT NULL,
        title TEXT NOT NULL,
        status TEXT NOT NULL,
        layout TEXT,
        header TEXT,
        footer TEXT,
        meta JSON,
        body JSON NOT NULL,
        published_at INTEGER,
        scheduled_at INTEGER,
        reason TEXT NOT NULL DEFAULT 'save',
        content_hash TEXT NOT NULL,
        created_by INTEGER NULL,
        created_at INTEGER NOT NULL,
        UNIQUE(content_id, version)
    );
    ");

    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_content_versions_item ON content_versions (content_id, version DESC)");

    // Translated fields for non-default locales. The base content row owns the
    // shared data and the default-language fields.
    $pdo->exec("
    CREATE TABLE content_translations (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        content_id INTEGER NOT NULL,
        locale TEXT NOT NULL,
        title TEXT NOT NULL,
        slug TEXT NOT NULL,
        meta JSON,
        body JSON NOT NULL,
        search_text TEXT NULL,
        created_at INTEGER NOT NULL,
        updated_at INTEGER NOT NULL,
        UNIQUE(content_id, locale)
    );
    ");

    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_content_translations_locale ON content_translations (locale, slug)");

    $pdo->exec("
    CREATE TABLE activity_log (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        user_id INTEGER NULL,
        username TEXT NULL,
        action TEXT NOT NULL,
        object_type TEXT NULL,
        object_id INTEGER NULL,
        summary TEXT NULL,
        meta JSON NULL,
        ip TEXT NULL,
        created_at INTEGER NOT NULL
    );
    ");

    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_activity_created ON activity_log (created_at DESC)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_activity_object ON activity_log (object_type, object_id)");

    // Traffic counting. No IP addresses are stored; the only visitor-level value
    // is a per-day hash (see core/modules/platform/analytics.php).
    $pdo->exec("
    CREATE TABLE page_views (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        path TEXT NOT NULL,
        content_id INTEGER NULL,
        referrer_host TEXT NULL,
        ua_hash TEXT NULL,
        visitor_hash TEXT NOT NULL,
        is_bot INTEGER NOT NULL DEFAULT 0,
        cache_hit INTEGER NOT NULL DEFAULT 0,
        status INTEGER NOT NULL DEFAULT 200,
        viewed_at INTEGER NOT NULL
    );
    ");

    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_page_views_time ON page_views (viewed_at)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_page_views_path ON page_views (path, viewed_at)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_page_views_visitor ON page_views (visitor_hash, viewed_at)");

    // Old URLs that must keep working (see core/modules/content/redirects.php).
    $pdo->exec("
    CREATE TABLE redirects (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        from_path TEXT NOT NULL UNIQUE,
        to_path TEXT NOT NULL,
        status INTEGER NOT NULL DEFAULT 301,
        hits INTEGER NOT NULL DEFAULT 0,
        created_at INTEGER NOT NULL
    );
    ");

    $pdo->exec("
    CREATE TABLE users (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        username TEXT NOT NULL UNIQUE,
        first_name TEXT,
        last_name TEXT,
        email TEXT NOT NULL UNIQUE,
        password_hash TEXT NOT NULL,
        role TEXT NOT NULL DEFAULT 'admin',
        ui_language TEXT NULL,
        created_at INTEGER NOT NULL,
        last_login INTEGER
    );
    ");

    $pdo->exec("
    CREATE TABLE settings (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        `key` TEXT NOT NULL UNIQUE,
        `value` TEXT NOT NULL,
        updated_at INTEGER NOT NULL
    );
    ");

    $pdo->exec("
    CREATE TABLE menus (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        label TEXT NOT NULL,
        slug TEXT NOT NULL UNIQUE,
        items JSON NOT NULL,
        updated_at INTEGER NOT NULL
    );
    ");

    $pdo->exec("
    CREATE TABLE form_submissions (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        form_type TEXT NOT NULL,
        page_id INTEGER NULL,
        data TEXT NOT NULL,
        status TEXT NOT NULL DEFAULT 'new',
        notification_sent_at INTEGER NULL,
        notification_error TEXT NULL,
        auto_reply_sent_at INTEGER NULL,
        auto_reply_error TEXT NULL,
        ip_address TEXT NULL,
        user_agent TEXT NULL,
        created_at INTEGER NOT NULL,
        updated_at INTEGER NOT NULL
    );
    ");

    $pdo->exec("
    CREATE TABLE form_definitions (
        slug TEXT PRIMARY KEY,
        label TEXT NOT NULL,
        fields JSON NOT NULL,
        notification_emails TEXT NULL,
        notifications_enabled INTEGER NOT NULL DEFAULT 1,
        store_submission INTEGER NOT NULL DEFAULT 1,
        auto_reply_enabled INTEGER NOT NULL DEFAULT 0,
        auto_reply_subject TEXT NULL,
        auto_reply_body TEXT NULL,
        created_at INTEGER NOT NULL,
        updated_at INTEGER NOT NULL
    );
    ");

    $pdo->exec("
    CREATE TABLE media (
        id INTEGER PRIMARY KEY AUTOINCREMENT,

        original_name TEXT NOT NULL,
        base_path TEXT NOT NULL,
        source_path TEXT NULL,
        transform_json TEXT NULL,

        mime_type TEXT NOT NULL,
        original_size INTEGER NOT NULL,
        width INTEGER NOT NULL,
        height INTEGER NOT NULL,

        sizes_json TEXT NOT NULL,
        formats_json TEXT NOT NULL,
        lqip_base64 TEXT,

        alt_text TEXT,
        description TEXT,
        caption TEXT,

        created_at INTEGER NOT NULL,
        updated_at INTEGER NOT NULL
    );
    ");

    $pdo->exec("
    CREATE TABLE media_translations (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        media_id INTEGER NOT NULL,
        locale TEXT NOT NULL,
        alt_text TEXT,
        description TEXT,
        caption TEXT,
        created_at INTEGER NOT NULL,
        updated_at INTEGER NOT NULL,
        UNIQUE(media_id, locale)
    );
    ");

    $pdo->exec("CREATE INDEX idx_media_translations_locale ON media_translations (locale)");

    $pdo->exec("
    CREATE TABLE taxonomy (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        taxonomy_type TEXT NOT NULL,
        content_type TEXT NOT NULL,
        name TEXT NOT NULL,
        slug TEXT NOT NULL,
        description TEXT,
        created_at INTEGER NOT NULL,
        updated_at INTEGER NOT NULL,
        UNIQUE(taxonomy_type, slug)
    );
    ");

    $pdo->exec("
    CREATE TABLE taxonomy_translations (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        taxonomy_id INTEGER NOT NULL,
        locale TEXT NOT NULL,
        name TEXT NOT NULL,
        slug TEXT NOT NULL,
        description TEXT,
        created_at INTEGER NOT NULL,
        updated_at INTEGER NOT NULL,
        UNIQUE(taxonomy_id, locale)
    );
    ");

    $pdo->exec("
    CREATE INDEX idx_taxonomy_translations_locale_slug
    ON taxonomy_translations (locale, slug)
    ");

    $pdo->exec("
    CREATE TABLE taxonomy_term_relationships (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        content_type TEXT NOT NULL,
        content_id INTEGER NOT NULL,
        taxonomy_id INTEGER NOT NULL,
        UNIQUE(content_type, content_id, taxonomy_id)
    );
    ");

    // Rate limiting: login lockouts and public-form throttling.
    $pdo->exec("
    CREATE TABLE login_attempts (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        key_hash TEXT NOT NULL UNIQUE,
        ip TEXT NULL,
        attempts INTEGER NOT NULL DEFAULT 0,
        last_attempt INTEGER NOT NULL,
        locked_until INTEGER NULL
    );
    ");

    $pdo->exec("
    CREATE TABLE form_rate_limits (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        form_type TEXT NOT NULL,
        ip TEXT NOT NULL,
        created_at INTEGER NOT NULL
    );
    ");

    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_form_rate_limits_lookup ON form_rate_limits (form_type, ip, created_at)");

    // One-time password reset tokens: only the hash is stored, the row expires,
    // and completing a reset consumes it.
    $pdo->exec("
    CREATE TABLE password_resets (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        user_id INTEGER NOT NULL,
        token_hash TEXT NOT NULL UNIQUE,
        ip TEXT NULL,
        expires_at INTEGER NOT NULL,
        used_at INTEGER NULL,
        created_at INTEGER NOT NULL
    );
    ");

    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_password_resets_user ON password_resets (user_id)");

    // One-time SSO nonces. Only the hash is stored; the expiry bounds the table
    // because a successful token is consumed before it can be replayed.
    $pdo->exec("
    CREATE TABLE sso_nonces (
        nonce_hash TEXT PRIMARY KEY,
        expires_at INTEGER NOT NULL
    );
    ");

    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_sso_nonces_expires ON sso_nonces (expires_at)");

    // WAL lets a reader continue while another connection writes, the normal
    // PHP-FPM shape. Best effort: a filesystem that refuses it keeps the
    // rollback journal and the site stays usable.
    try {
        $pdo->query('PRAGMA journal_mode = WAL')->fetchColumn();
    } catch (Throwable $exception) {
        error_log('WAL not enabled: ' . $exception->getMessage());
    }
}

/**
 * Keep the database and its WAL sidecars writable by the shared group.
 *
 * SQLite creates the file 0644 regardless of the process umask, so the
 * installer has to set the group bit explicitly.
 */
function setup_chmod_database(string $dbPath): void
{
    foreach ([$dbPath, $dbPath . '-wal', $dbPath . '-shm'] as $file) {
        if (is_file($file)) {
            @chmod($file, 0664);
        }
    }
}

/**
 * Seed the settings every profile starts with. The theme demo, imported after
 * this, may override the content-facing ones.
 */
function setup_settings(PDO $pdo, array $profile): void
{
    $now   = time();
    $theme = theme_config();

    $defaults = $theme['defaults'] ?? [];
    $prefixes = [];

    foreach ($theme['content_types'] ?? [] as $type => $config) {
        $prefixes[(string) $type] = (string) ($config['url_prefix'] ?? '');
    }

    $settings = [
        'site_title'             => (string) ($profile['site_title'] ?? 'My Site'),
        'site_url'               => (string) ($profile['site_url'] ?? ''),
        'site_language'          => (string) ($profile['site_language'] ?? 'en'),
        'timezone'               => (string) ($profile['timezone'] ?? 'Europe/Stockholm'),
        'date_format'            => 'F j, Y',
        'admin_default_language' => (string) ($profile['admin_default_language'] ?? 'en'),
        'contact_email'          => (string) ($profile['contact_email'] ?? ''),
        'default_layout'         => (string) ($defaults['layout'] ?? 'default'),
        'default_header'         => (string) ($defaults['header'] ?? 'site-header'),
        'default_footer'         => (string) ($defaults['footer'] ?? 'site-footer'),
        'content_prefixes'       => $prefixes,
        'media_sizes'            => [400, 800, 1200, 2000],
        'generate_webp'          => true,
        'quality_webp'           => 80,
        'strip_metadata'         => true,
    ];

    $stmt = $pdo->prepare("
        INSERT INTO settings (`key`, `value`, updated_at)
        VALUES (:key, :value, :updated_at)
        ON CONFLICT(`key`) DO NOTHING
    ");

    foreach ($settings as $key => $value) {
        $stmt->execute([
            'key'        => $key,
            'value'      => is_array($value) ? json_encode($value, JSON_THROW_ON_ERROR) : $value,
            'updated_at' => $now,
        ]);
    }
}

/**
 * Seed the form definitions from the theme defaults. After installation the
 * table is the runtime source; the manifest's form_types is only this seed.
 */
function setup_forms(PDO $pdo): void
{
    $now  = time();
    $stmt = $pdo->prepare("
        INSERT INTO form_definitions
            (slug, label, fields, notification_emails, notifications_enabled, store_submission,
             auto_reply_enabled, auto_reply_subject, auto_reply_body, created_at, updated_at)
        VALUES
            (:slug, :label, :fields, NULL, :notifications_enabled, :store_submission,
             :auto_reply_enabled, :auto_reply_subject, :auto_reply_body, :created_at, :updated_at)
        ON CONFLICT(slug) DO NOTHING
    ");

    foreach ((array) (theme_config()['form_types'] ?? []) as $slug => $definition) {
        $slug = (string) $slug;

        if (!is_array($definition)) {
            throw new RuntimeException("Theme form defaults refused: form '{$slug}' is not a definition.", 6);
        }

        $problems = form_definition_problems($slug, $definition);

        if ($problems !== []) {
            throw new RuntimeException('Theme form defaults refused: ' . implode('; ', $problems), 6);
        }

        $storeSubmission = array_key_exists('store_submission', $definition)
            ? (bool) $definition['store_submission']
            : true;
        $notificationsEnabled = array_key_exists('notifications_enabled', $definition)
            ? (bool) $definition['notifications_enabled']
            : true;
        $autoReplyEnabled = !empty($definition['auto_reply_enabled']);

        $stmt->execute([
            'slug'                  => $slug,
            'label'                 => (string) $definition['label'],
            'fields'                => json_encode($definition['fields'], JSON_THROW_ON_ERROR),
            'notifications_enabled' => $notificationsEnabled ? 1 : 0,
            'store_submission'      => $storeSubmission ? 1 : 0,
            'auto_reply_enabled'    => $autoReplyEnabled ? 1 : 0,
            'auto_reply_subject'    => trim((string) ($definition['auto_reply_subject'] ?? '')),
            'auto_reply_body'       => trim((string) ($definition['auto_reply_body'] ?? '')),
            'created_at'            => $now,
            'updated_at'            => $now,
        ]);
    }
}

/**
 * Create the profile's accounts.
 *
 * @return list<array{username: string, password: string, role: string}>
 */
function setup_users(PDO $pdo, array $profile): array
{
    $now  = time();
    $mode = (string) ($profile['mode'] ?? 'standard');
    $users = [];

    if ($mode === 'demo') {
        $users = [
            ['username' => 'admin',  'first_name' => 'Albert', 'last_name' => 'Administrator', 'email' => 'admin@example.com',  'role' => 'admin',  'password' => 'admin',  'last_login' => $now],
            ['username' => 'editor', 'first_name' => 'Edith',  'last_name' => 'Editor',        'email' => 'editor@example.com', 'role' => 'editor', 'password' => 'editor', 'last_login' => $now],
            ['username' => 'author', 'first_name' => 'Anna',   'last_name' => 'Author',        'email' => 'author@example.com', 'role' => 'author', 'password' => 'author', 'last_login' => $now],
        ];
    } else {
        $accounts = [
            ['editor', $profile['editor'] ?? [], 'editor'],
            ['admin',  $profile['admin'] ?? [],  'admin'],
        ];

        foreach ($accounts as [$label, $account, $role]) {
            $username = trim((string) ($account['username'] ?? ''));
            $email    = trim((string) ($account['email'] ?? ''));
            $password = (string) ($account['password'] ?? '');

            if ($username === '' || $email === '' || $password === '') {
                throw new RuntimeException("The {$label} account is incomplete.", 5);
            }

            $users[] = [
                'username'   => $username,
                'first_name' => null,
                'last_name'  => null,
                'email'      => $email,
                'role'       => $role,
                'password'   => $password,
                'last_login' => null,
            ];
        }
    }

    $stmt = $pdo->prepare("
        INSERT INTO users (username, first_name, last_name, email, password_hash, role, created_at, last_login)
        VALUES (:username, :first_name, :last_name, :email, :password_hash, :role, :created_at, :last_login)
    ");

    $created = [];

    foreach ($users as $user) {
        $stmt->execute([
            'username'      => $user['username'],
            'first_name'    => $user['first_name'],
            'last_name'     => $user['last_name'],
            'email'         => $user['email'],
            'password_hash' => password_hash($user['password'], PASSWORD_DEFAULT),
            'role'          => $user['role'],
            'created_at'    => $now,
            'last_login'    => $user['last_login'],
        ]);

        $created[] = [
            'username' => $user['username'],
            'password' => $user['password'],
            'role'     => $user['role'],
        ];
    }

    return $created;
}

/**
 * Import the active theme's demo. A broken demo is fatal; no demo is a warning.
 *
 * @return array{imported: bool, summary: ?array, warnings: list<string>}
 */
function setup_import_demo(): array
{
    $demo = content_package_theme_demo();

    if ($demo['errors']) {
        throw new RuntimeException('Theme demo refused: ' . implode('; ', $demo['errors']), 6);
    }

    if (!$demo['documents']) {
        return [
            'imported' => false,
            'summary'  => null,
            'warnings' => ['No theme demo files found; the site was installed empty.'],
        ];
    }

    try {
        $merged   = content_package_merge($demo['documents']);
        $plan     = content_package_plan($merged['package']);
        $problems = array_merge($demo['errors'], $merged['problems'], $plan['problems']);

        if ($problems) {
            throw new RuntimeException('Theme demo refused: ' . implode('; ', $problems), 6);
        }

        // No sitemap: a fresh install has no configured origin yet, so it would
        // fill up with localhost URLs. The first save or Utilities run writes it.
        $summary  = content_package_import($merged['package'], ['sitemap' => false]);
        $warnings = array_merge($plan['warnings'] ?? [], $summary['warnings'] ?? []);

        return ['imported' => true, 'summary' => $summary, 'warnings' => $warnings];
    } catch (RuntimeException $exception) {
        if ($exception->getCode() === 6) {
            throw $exception;
        }

        throw new RuntimeException('Theme demo import failed: ' . $exception->getMessage(), 6, $exception);
    } catch (Throwable $exception) {
        throw new RuntimeException('Theme demo import failed: ' . $exception->getMessage(), 6, $exception);
    }
}

/**
 * Mark setup_completed in the config that was actually loaded.
 */
function setup_mark_completed(string $configFile): bool
{
    // Test runs must never rewrite the tracked config file.
    if (defined('CMS_SETUP_READONLY') && CMS_SETUP_READONLY) {
        return false;
    }

    if (!is_file($configFile) || !is_writable($configFile)) {
        return false;
    }

    $contents = file_get_contents($configFile);
    if ($contents === false) {
        return false;
    }

    $pattern     = "/(['\"]setup_completed['\"]\s*=>\s*)([^,]+),/";
    $replacement = '$1true,';

    $updated = preg_replace($pattern, $replacement, $contents, 1, $count);

    if ($count !== 1) {
        return false;
    }

    if (file_put_contents($configFile, $updated, LOCK_EX) === false) {
        return false;
    }

    // The file is required at the top of the request, so OPcache may still hold
    // the old bytecode. Invalidate it before reading the value back.
    if (function_exists('opcache_invalidate')) {
        @opcache_invalidate($configFile, true);
    }

    $loaded = require $configFile;

    return is_array($loaded)
        && array_key_exists('setup_completed', $loaded)
        && $loaded['setup_completed'] === true;
}

/**
 * Run one install.
 *
 * Modes:
 *   standard  theme demo + editor and admin accounts; CLI settings win after the demo
 *   empty     no demo, no homepage; editor and admin accounts
 *   demo      theme demo + the three local demo users
 *
 * @return array<string, mixed>
 */
function setup_install(array $profile): array
{
    $mode = (string) ($profile['mode'] ?? 'standard');

    if (!in_array($mode, ['standard', 'empty', 'demo'], true)) {
        throw new RuntimeException("Unknown install profile '{$mode}'.", 2);
    }

    $dbPath = STORAGE_PATH . '/data.sqlite';

    if (is_file($dbPath)) {
        throw new RuntimeException('A database already exists at ' . $dbPath . '. Remove it or set setup_completed to true.', 3);
    }

    umask(0002);

    foreach (['', '/cache', '/media', '/logs', '/sessions', '/imports', '/backups'] as $dir) {
        $full = STORAGE_PATH . $dir;

        if (!is_dir($full) && !mkdir($full, 0775, true) && !is_dir($full)) {
            throw new RuntimeException('Could not create ' . $full, 4);
        }
    }

    $pdo     = null;
    $created = true;

    try {
        $pdo = new PDO('sqlite:' . $dbPath);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

        setup_schema($pdo);

        // The settings need the theme manifest, and the demo needs the content
        // package; both live in the module set.
        bootstrap_core();

        setup_settings($pdo, $profile);
        setup_forms($pdo);
        $users = setup_users($pdo, $profile);

        $import   = null;
        $warnings = [];

        if ($mode !== 'empty') {
            $import   = setup_import_demo();
            $warnings = $import['warnings'];
        }

        if ($mode === 'standard') {
            // The demo's site title is "Awesome site"; the installed site's
            // environment settings win.
            save_settings([
                'site_title'             => (string) ($profile['site_title'] ?? ''),
                'site_url'               => (string) ($profile['site_url'] ?? ''),
                'site_language'          => (string) ($profile['site_language'] ?? 'en'),
                'timezone'               => (string) ($profile['timezone'] ?? 'Europe/Stockholm'),
                'contact_email'          => (string) ($profile['contact_email'] ?? ''),
                'admin_default_language' => (string) ($profile['admin_default_language'] ?? 'en'),
            ]);
        }

        if (!setup_mark_completed(config_file_path())
            && !(defined('CMS_SETUP_READONLY') && CMS_SETUP_READONLY)
        ) {
            throw new RuntimeException('The loaded config file could not be updated.', 4);
        }

        setup_chmod_database($dbPath);

        return [
            'ok'       => true,
            'mode'     => $mode,
            'site_url' => (string) ($profile['site_url'] ?? ''),
            'users'    => $users,
            'content'  => (int) ($import['summary']['content'] ?? 0),
            'homepage' => (string) ($import['summary']['homepage'] ?? ''),
            'warnings' => $warnings,
            'version'  => is_file(CMS_PATH . '/VERSION')
                ? trim((string) file_get_contents(CMS_PATH . '/VERSION'))
                : null,
        ];
    } catch (Throwable $exception) {
        if ($pdo instanceof PDO) {
            $pdo = null;
        }

        if ($created) {
            foreach ([$dbPath, $dbPath . '-wal', $dbPath . '-shm'] as $file) {
                if (is_file($file)) {
                    @unlink($file);
                }
            }
        }

        if ($exception instanceof RuntimeException
            && in_array($exception->getCode(), [2, 3, 4, 6], true)
        ) {
            throw $exception;
        }

        throw new RuntimeException($exception->getMessage(), 5, $exception);
    }
}

/**
 * The browser first-run path. Local/demo only; index.php never calls this in
 * production.
 */
function setup_web_run(): void
{
    try {
        setup_install(setup_demo_profile());
    } catch (RuntimeException $exception) {
        if ($exception->getCode() === 3) {
            echo 'First setup tried to run, but there is already a file at /storage/data.sqlite <br>';
            echo 'Either remove the file or set the value of "setup_completed" in config.php to "true" <br>';
            exit;
        }

        http_response_code(500);
        echo 'Setup failed: ' . htmlspecialchars($exception->getMessage(), ENT_QUOTES, 'UTF-8');
        exit;
    }

    header('Refresh: 3');
    echo('Initial setup completed, the page will now refresh.');
    exit;
}
