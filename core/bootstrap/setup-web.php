<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| First-run setup
|--------------------------------------------------------------------------
|
| A browser wizard for an uninstalled site. It is available while there is no
| usable database and setup_completed is false (or, in local development, when
| the database was removed). On completion it writes config.php, creates the
| database and locks the wizard behind setup_completed.
|
*/

function setup_web_dispatch(string $configFile, string $dbState): void
{
    require_once CORE_PATH . '/bootstrap/setup.php';

    bootstrap_core();
    session_boot();

    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate');

    $installable = in_array($dbState, ['missing', 'empty', 'partial'], true);
    $writable    = config_file_writable();
    $values      = setup_web_default_values();
    $error       = '';
    $result      = null;

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!$installable) {
            $error = 'A database already exists, so setup cannot run.';
        } elseif (!$writable) {
            $error = 'The config file cannot be written.';
        } elseif (!csrf_check()) {
            $error = 'The form expired. Reload the page and try again.';
        } else {
            $mode = is_string($_POST['setup_mode'] ?? null) ? (string) $_POST['setup_mode'] : '';

            try {
                if ($mode === 'local') {
                    $result = setup_web_install_local($dbState);
                } elseif ($mode === 'production') {
                    $values = setup_web_production_values($_POST);
                    $errors = setup_web_production_errors($values);

                    if ($errors) {
                        $error = implode(' ', $errors);
                    } else {
                        $result = setup_web_install_production($values, $dbState);
                    }
                } else {
                    $error = 'Choose a setup option.';
                }
            } catch (Throwable $exception) {
                $error = $exception->getMessage();
            }
        }
    }

    if ($result !== null) {
        setup_web_render_success($result);

        return;
    }

    setup_web_render_page($values, $error, $installable, $writable, $configFile);
}


/**
 * @return array<string, string|bool>
 */
function setup_web_default_values(): array
{
    return [
        'site_title'     => 'My Site',
        'site_url'       => setup_web_request_origin(),
        'site_language'  => 'en',
        'timezone'       => 'Europe/Stockholm',
        'contact_email'  => '',
        'editor_user'    => 'editor',
        'editor_email'   => '',
        'admin_user'     => 'admin',
        'admin_email'    => '',
        'admin_language' => 'en',
        'demo_content'   => true,
    ];
}


/**
 * @return array<string, string|bool>
 */
function setup_web_production_values(array $post): array
{
    $value = static function (string $key, string $default = '') use ($post): string {
        $raw = $post[$key] ?? $default;

        return is_scalar($raw) ? trim((string) $raw) : $default;
    };

    return [
        'site_title'     => $value('site_title'),
        'site_url'       => $value('site_url'),
        'site_language'  => $value('site_language', 'en'),
        'timezone'       => $value('timezone', 'Europe/Stockholm'),
        'contact_email'  => $value('contact_email'),
        'editor_user'    => $value('editor_user'),
        'editor_email'   => $value('editor_email'),
        'admin_user'     => $value('admin_user'),
        'admin_email'    => $value('admin_email'),
        'admin_language' => $value('admin_language', 'en'),
        'demo_content'   => !empty($post['demo_content']),
    ];
}


function setup_web_request_origin(): string
{
    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https')
        ? 'https'
        : 'http';
    $host = (string) ($_SERVER['HTTP_HOST'] ?? 'localhost');

    if (!preg_match('/^[a-z0-9.\-]+(:\d+)?$/i', $host)) {
        $host = 'localhost';
    }

    return $scheme . '://' . $host;
}


/**
 * @param array<string, string|bool> $values
 * @return list<string>
 */
function setup_web_production_errors(array $values): array
{
    $errors = [];

    if (trim((string) $values['site_title']) === '') {
        $errors[] = 'Enter a site title.';
    }

    if (!validate_site_url((string) $values['site_url'])) {
        $errors[] = 'Site URL must be an absolute origin such as https://example.com.';
    }

    if (!validate_language_code((string) $values['site_language'])) {
        $errors[] = 'Site language must be a two-letter code.';
    }

    if (!in_array((string) $values['timezone'], timezone_identifiers_list(), true)) {
        $errors[] = 'Choose a valid IANA timezone.';
    }

    if (!array_key_exists((string) $values['admin_language'], admin_languages())) {
        $errors[] = 'Choose a valid admin language.';
    }

    $editorUser = (string) $values['editor_user'];
    $adminUser  = (string) $values['admin_user'];

    if (!preg_match('/^[a-z0-9._-]{3,32}$/', $editorUser)
        || !preg_match('/^[a-z0-9._-]{3,32}$/', $adminUser)
    ) {
        $errors[] = 'Usernames must be 3-32 characters of a-z, 0-9, dot, underscore or dash.';
    }

    if ($editorUser === $adminUser) {
        $errors[] = 'The editor and administrator usernames must differ.';
    }

    $editorEmail = (string) $values['editor_email'];
    $adminEmail  = (string) $values['admin_email'];
    $contact     = (string) $values['contact_email'] !== '' ? (string) $values['contact_email'] : $adminEmail;

    if (!validate_email($editorEmail) || !validate_email($adminEmail) || !validate_email($contact)) {
        $errors[] = 'Enter valid editor, administrator and contact email addresses.';
    }

    if (strtolower($editorEmail) === strtolower($adminEmail)) {
        $errors[] = 'The editor and administrator emails must differ.';
    }

    return $errors;
}


/**
 * @return array<string, mixed>
 */
function setup_web_install_local(string $dbState): array
{
    config_file_update(['env' => 'local']);
    setup_web_prepare_database($dbState);

    $result = setup_install(setup_demo_profile());
    $result['setup_mode'] = 'local';
    setup_web_reload_config();

    return $result;
}


/**
 * @param array<string, string|bool> $values
 * @return array<string, mixed>
 */
function setup_web_install_production(array $values, string $dbState): array
{
    $editorPassword = bin2hex(random_bytes(16));
    $adminPassword  = bin2hex(random_bytes(16));
    $contact        = (string) $values['contact_email'] !== '' ? (string) $values['contact_email'] : (string) $values['admin_email'];

    $profile = [
        'mode'                   => !empty($values['demo_content']) ? 'standard' : 'empty',
        'site_url'               => (string) $values['site_url'],
        'site_title'             => (string) $values['site_title'],
        'site_language'          => (string) $values['site_language'],
        'timezone'               => (string) $values['timezone'],
        'contact_email'          => $contact,
        'admin_default_language' => (string) $values['admin_language'],
        'editor' => [
            'username' => (string) $values['editor_user'],
            'email'    => (string) $values['editor_email'],
            'password' => $editorPassword,
        ],
        'admin' => [
            'username' => (string) $values['admin_user'],
            'email'    => (string) $values['admin_email'],
            'password' => $adminPassword,
        ],
    ];

    config_file_update(['env' => 'production']);
    setup_web_prepare_database($dbState);

    $result = setup_install($profile);
    $result['setup_mode'] = 'production';
    setup_web_reload_config();

    return $result;
}


function setup_web_prepare_database(string $dbState): void
{
    if (!in_array($dbState, ['empty', 'partial'], true)) {
        return;
    }

    foreach ([
        STORAGE_PATH . '/data.sqlite',
        STORAGE_PATH . '/data.sqlite-wal',
        STORAGE_PATH . '/data.sqlite-shm',
    ] as $file) {
        if (is_file($file)) {
            @unlink($file);
        }
    }
}


function setup_web_reload_config(): void
{
    config_cache_clear();
    $config = config_file_current();
    $GLOBALS['config'] = $config;
}


function setup_web_head(string $title): void
{
    $title = e($title);
    ?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= $title ?></title>
    <style>
        :root { color-scheme: light; }
        * { box-sizing: border-box; }
        body { margin: 0; font: 16px/1.5 system-ui, sans-serif; color: #1f2937; background: #f4f5f7; }
        main { max-width: 46rem; margin: 3rem auto; padding: 0 1.25rem 3rem; }
        h1 { font-size: 1.7rem; margin: 0 0 .5rem; }
        h2 { font-size: 1.15rem; margin: 0 0 .35rem; }
        p { margin: .35rem 0; }
        .lead { color: #4b5563; }
        .card { background: #fff; border: 1px solid #d7dce2; border-radius: 8px; padding: 1.25rem; margin: 1rem 0; }
        .error { background: #fef2f2; border: 1px solid #f3b4b4; color: #8a1f1f; padding: .75rem 1rem; border-radius: 6px; margin: 1rem 0; }
        .notice { background: #f8fafc; border: 1px solid #d7dce2; padding: .75rem 1rem; border-radius: 6px; margin: 1rem 0; }
        .columns { display: grid; grid-template-columns: repeat(auto-fit, minmax(15rem, 1fr)); gap: 1rem; }
        label { display: block; font-weight: 600; margin-top: .8rem; }
        input[type=text], input[type=url], input[type=email], select {
            width: 100%; margin-top: .25rem; padding: .55rem .65rem; border: 1px solid #c5ccd5;
            border-radius: 6px; font: inherit; background: #fff;
        }
        input[type=checkbox] { margin-right: .4rem; }
        .check { display: flex; align-items: center; margin-top: .8rem; font-weight: 600; }
        .help { color: #6b7280; font-size: .9rem; margin-top: .2rem; }
        button { margin-top: 1rem; padding: .65rem 1rem; border: 0; border-radius: 6px; background: #1f6feb; color: #fff; font: inherit; font-weight: 600; cursor: pointer; }
        table { width: 100%; border-collapse: collapse; margin-top: 1rem; }
        th, td { text-align: left; padding: .5rem; border-bottom: 1px solid #e5e7eb; }
        code { background: #f1f3f5; padding: .1rem .3rem; border-radius: 4px; }
        .actions { margin-top: 1rem; }
    </style>
</head>
<body>
<main>
    <?php
}


function setup_web_foot(): void
{
    ?>
</main>
</body>
</html>
    <?php
}


/**
 * @param array<string, string|bool> $values
 */
function setup_web_render_page(
    array $values,
    string $error,
    bool $installable,
    bool $writable,
    string $configFile
): void {
    $action = (string) (parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?? '/');

    if ($action === '') {
        $action = '/';
    }

    setup_web_head('Set up Micro CMS');
    ?>
    <h1>Set up Micro CMS</h1>
    <p class="lead">This site is not set up yet. Choose how you want to start.</p>

    <?php if ($error !== ''): ?>
        <div class="error" role="alert"><?= e($error) ?></div>
    <?php endif; ?>

    <?php if (!$writable): ?>
        <div class="error">
            <p>Setup cannot save the configuration because <code><?= e($configFile) ?></code> is not writable.</p>
            <p>Make the file, or its directory when the file does not exist yet, writable by the web server user.</p>
        </div>
    <?php elseif (!$installable): ?>
        <div class="error">
            <p>Setup cannot run because a database already exists at <code><?= e(STORAGE_PATH . '/data.sqlite') ?></code>.</p>
            <p>If this site is already installed, set <code>'setup_completed' =&gt; true</code> in <code>config.php</code>.
                To reinstall, back up and remove the database first.</p>
        </div>
    <?php else: ?>
        <div class="card">
            <h2>Local development</h2>
            <p>Installs the theme demo and the three demo accounts:</p>
            <p><code>admin</code> / <code>admin</code> &middot; <code>editor</code> / <code>editor</code> &middot; <code>author</code> / <code>author</code></p>
            <p class="help">Use Go live before putting this site online.</p>
            <form method="post" action="<?= e($action) ?>">
                <?= csrf_field() ?>
                <input type="hidden" name="setup_mode" value="local">
                <button type="submit">Set up local site</button>
            </form>
        </div>

        <div class="card">
            <h2>Production</h2>
            <p>Installs a production site with generated editor and administrator passwords.
                The passwords are shown once after setup.</p>

            <form method="post" action="<?= e($action) ?>">
                <?= csrf_field() ?>
                <input type="hidden" name="setup_mode" value="production">

                <label for="setup-site-title">Site title</label>
                <input type="text" id="setup-site-title" name="site_title" value="<?= e((string) $values['site_title']) ?>" required>

                <label for="setup-site-url">Site URL</label>
                <input type="url" id="setup-site-url" name="site_url" value="<?= e((string) $values['site_url']) ?>" required>
                <p class="help">The canonical origin, for example https://example.com.</p>

                <div class="columns">
                    <div>
                        <label for="setup-site-language">Site language</label>
                        <input type="text" id="setup-site-language" name="site_language" value="<?= e((string) $values['site_language']) ?>" required>
                        <p class="help">A two-letter code such as en or sv.</p>
                    </div>
                    <div>
                        <label for="setup-admin-language">Admin language</label>
                        <select id="setup-admin-language" name="admin_language">
                            <?php foreach (admin_languages() as $code => $label): ?>
                                <option value="<?= e($code) ?>" <?= (string) $values['admin_language'] === $code ? 'selected' : '' ?>>
                                    <?= e($label) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>

                <div class="columns">
                    <div>
                        <label for="setup-timezone">Timezone</label>
                        <input type="text" id="setup-timezone" name="timezone" value="<?= e((string) $values['timezone']) ?>" required>
                        <p class="help">An IANA timezone, for example Europe/Stockholm.</p>
                    </div>
                    <div>
                        <label for="setup-contact-email">Contact email</label>
                        <input type="email" id="setup-contact-email" name="contact_email" value="<?= e((string) $values['contact_email']) ?>">
                        <p class="help">Defaults to the administrator email.</p>
                    </div>
                </div>

                <div class="columns">
                    <div>
                        <label for="setup-editor-user">Editor username</label>
                        <input type="text" id="setup-editor-user" name="editor_user" value="<?= e((string) $values['editor_user']) ?>" required>
                        <label for="setup-editor-email">Editor email</label>
                        <input type="email" id="setup-editor-email" name="editor_email" value="<?= e((string) $values['editor_email']) ?>" required>
                    </div>
                    <div>
                        <label for="setup-admin-user">Administrator username</label>
                        <input type="text" id="setup-admin-user" name="admin_user" value="<?= e((string) $values['admin_user']) ?>" required>
                        <label for="setup-admin-email">Administrator email</label>
                        <input type="email" id="setup-admin-email" name="admin_email" value="<?= e((string) $values['admin_email']) ?>" required>
                    </div>
                </div>

                <label class="check" for="setup-demo-content">
                    <input type="checkbox" id="setup-demo-content" name="demo_content" value="1" <?= !empty($values['demo_content']) ? 'checked' : '' ?>>
                    Install the theme demo content
                </label>

                <button type="submit">Set up production site</button>
            </form>
        </div>
    <?php endif; ?>
    <?php
    setup_web_foot();
}


/**
 * @param array<string, mixed> $result
 */
function setup_web_render_success(array $result): void
{
    $local = ($result['setup_mode'] ?? '') === 'local';
    $users = is_array($result['users'] ?? null) ? $result['users'] : [];

    setup_web_head($local ? 'Local site is ready' : 'Production site is ready');
    ?>
    <h1><?= $local ? 'Local development site is ready' : 'Production site is ready' ?></h1>

    <?php if ($local): ?>
        <p class="lead">The theme demo and demo accounts are installed. Sign in with one of these accounts:</p>
    <?php else: ?>
        <p class="lead">The site is installed. Save these account details now — the generated passwords are shown only once.</p>
    <?php endif; ?>

    <div class="card">
        <table>
            <thead>
                <tr><th>Username</th><th>Role</th><th>Password</th></tr>
            </thead>
            <tbody>
                <?php foreach ($users as $user): ?>
                    <tr>
                        <td><code><?= e((string) ($user['username'] ?? '')) ?></code></td>
                        <td><?= e((string) ($user['role'] ?? '')) ?></td>
                        <td><code><?= e((string) ($user['password'] ?? '')) ?></code></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>

    <?php if ($local): ?>
        <div class="notice">
            <p>These demo accounts use known passwords. Change or remove them before going live.</p>
        </div>
    <?php endif; ?>

    <?php if (!empty($result['warnings']) && is_array($result['warnings'])): ?>
        <div class="notice">
            <?php foreach ($result['warnings'] as $warning): ?>
                <p><?= e((string) $warning) ?></p>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>

    <p class="actions">
        <a href="<?= e(url('admin/login')) ?>">Sign in to the admin</a>
        <?php if ((string) ($result['homepage'] ?? '') !== ''): ?>
            &middot;
            <a href="<?= e(url('')) ?>">View the site</a>
        <?php endif; ?>
    </p>
    <?php
    setup_web_foot();
}
