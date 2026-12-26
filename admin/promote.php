<?php
declare(strict_types=1);

$pageTitle = admin_trans('nav_go_live');

$promoteEnv = (string) (config('env') ?? 'production');
$promoteError = '';
$promoteResult = null;
$promoteDemo = [];
$promoteInput = [
    'site_url'     => (string) get_setting('site_url', ''),
    'editor_user'  => 'editor',
    'editor_email' => '',
    'admin_user'   => 'admin',
    'admin_email'  => '',
];

if ($promoteEnv === 'local') {
    $promoteDemo = promote_demo_accounts(db());

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $promoteInput = [
            'site_url'     => trim((string) ($_POST['site_url'] ?? '')),
            'editor_user'  => trim((string) ($_POST['editor_user'] ?? '')),
            'editor_email' => trim((string) ($_POST['editor_email'] ?? '')),
            'admin_user'   => trim((string) ($_POST['admin_user'] ?? '')),
            'admin_email'  => trim((string) ($_POST['admin_email'] ?? '')),
        ];

        $problems = promote_problems($promoteInput);

        if ($problems) {
            $promoteError = implode(' ', $problems);
        } else {
            try {
                $promoteResult = promote_site($promoteInput);
            } catch (Throwable $exception) {
                $promoteError = $exception->getMessage();
            }
        }
    }
}

if ($promoteResult !== null) {
    $result = $promoteResult;
    $pageLocale = admin_locale();
    $pageDirection = admin_direction();

    ob_start();
    ?>
<!DOCTYPE html>
<html lang="<?= e($pageLocale) ?>"<?= $pageDirection === 'rtl' ? ' dir="rtl"' : '' ?>>
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= e(admin_trans('promote_done_title')) ?> - Micro CMS</title>
    <link rel="stylesheet" href="<?= admin_asset('admin/assets/style.css') ?>">
    <link rel="icon" href="<?= admin_asset('admin/assets/favicon.png') ?>">
</head>
<body class="auth-page">
<a class="skip-link" href="#main-content"><?= e(admin_trans('nav_skip_to_content')) ?></a>
<header class="auth-header">
    <div class="auth-brand">
        <?= icon('arrow-up', 20) ?>
        <h1><?= e(admin_trans('nav_go_live')) ?></h1>
    </div>
</header>
<main id="main-content">
    <div class="card">
        <h2><?= e(admin_trans('promote_done_title')) ?></h2>
        <p><?= e(admin_trans('promote_done_intro')) ?></p>
        <p><?= e(admin_trans('promote_done_signed_out')) ?></p>

        <table class="content-table">
            <thead>
                <tr>
                    <th><?= e(admin_trans('promote_username')) ?></th>
                    <th><?= e(admin_trans('promote_role')) ?></th>
                    <th><?= e(admin_trans('promote_password')) ?></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ((array) ($result['users'] ?? []) as $user): ?>
                    <tr>
                        <td><code><?= e((string) ($user['username'] ?? '')) ?></code></td>
                        <td><?= e((string) ($user['role'] ?? '')) ?></td>
                        <td><code><?= e((string) ($user['password'] ?? '')) ?></code></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>

        <?php if (($result['safety'] ?? '') !== ''): ?>
            <p><?= e(admin_trans('promote_safety_backup')) ?>: <code><?= e((string) $result['safety']) ?></code></p>
        <?php endif; ?>

        <?php if (!empty($result['warnings']) && is_array($result['warnings'])): ?>
            <div class="notice notice-warning">
                <?php foreach ($result['warnings'] as $warning): ?>
                    <p><?= e((string) $warning) ?></p>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

        <p>
            <a class="btn-primary" href="<?= e(url('admin/login')) ?>"><?= e(admin_trans('promote_done_login')) ?></a>
        </p>
    </div>
</main>
</body>
</html>
    <?php
    $html = (string) ob_get_clean();

    header('Cache-Control: no-store, no-cache, must-revalidate');
    session_forget_identity();

    if (session_status() === PHP_SESSION_ACTIVE) {
        session_regenerate_id(true);
    }

    echo $html;
    exit;
}

ob_start();
?>
<?php if ($promoteError !== ''): ?>
    <div class="notice notice-error" role="alert">
        <p><strong><?= e(admin_trans('promote_error_title')) ?></strong></p>
        <p><?= e($promoteError) ?></p>
    </div>
<?php endif; ?>

<?php if ($promoteEnv !== 'local'): ?>
    <div class="notice notice-warning">
        <p><?= e(admin_trans('promote_already_production')) ?></p>
    </div>
<?php else: ?>
    <div class="notice notice-warning">
        <p><?= e(admin_trans('promote_warning')) ?></p>
    </div>

    <fieldset class="settings-group">
        <legend>
            <?= icon('trash', 18) ?>
            <?= e(admin_trans('promote_demo_heading')) ?>
        </legend>

        <div class="card">
            <?php if ($promoteDemo): ?>
                <p><?= e(admin_trans('promote_demo_help')) ?></p>
                <ul>
                    <?php foreach ($promoteDemo as $demo): ?>
                        <li><code><?= e((string) $demo['username']) ?></code></li>
                    <?php endforeach; ?>
                </ul>
            <?php else: ?>
                <p><?= e(admin_trans('promote_no_demo')) ?></p>
            <?php endif; ?>
        </div>
    </fieldset>

    <fieldset class="settings-group">
        <legend>
            <?= icon('arrow-up', 18) ?>
            <?= e(admin_trans('promote_heading')) ?>
        </legend>

        <form method="post" action="<?= e(url('admin/promote')) ?>" class="card">
            <?= csrf_field() ?>

            <div class="field">
                <label class="field-label" for="promote-site-url"><?= e(admin_trans('promote_site_url')) ?></label>
                <input class="field-input" type="url" id="promote-site-url" name="site_url"
                       value="<?= e((string) $promoteInput['site_url']) ?>" placeholder="https://example.com" required>
                <p class="field-note"><?= e(admin_trans('promote_site_url_help')) ?></p>
            </div>

            <div class="field-grid">
                <div class="field">
                    <label class="field-label" for="promote-editor-user"><?= e(admin_trans('promote_editor_user')) ?></label>
                    <input class="field-input" type="text" id="promote-editor-user" name="editor_user"
                           value="<?= e((string) $promoteInput['editor_user']) ?>" required>
                </div>
                <div class="field">
                    <label class="field-label" for="promote-editor-email"><?= e(admin_trans('promote_editor_email')) ?></label>
                    <input class="field-input" type="email" id="promote-editor-email" name="editor_email"
                           value="<?= e((string) $promoteInput['editor_email']) ?>" required>
                </div>
                <div class="field">
                    <label class="field-label" for="promote-admin-user"><?= e(admin_trans('promote_admin_user')) ?></label>
                    <input class="field-input" type="text" id="promote-admin-user" name="admin_user"
                           value="<?= e((string) $promoteInput['admin_user']) ?>" required>
                </div>
                <div class="field">
                    <label class="field-label" for="promote-admin-email"><?= e(admin_trans('promote_admin_email')) ?></label>
                    <input class="field-input" type="email" id="promote-admin-email" name="admin_email"
                           value="<?= e((string) $promoteInput['admin_email']) ?>" required>
                </div>
            </div>

            <div class="form-actions">
                <button type="submit" class="btn-primary"><?= e(admin_trans('promote_submit')) ?></button>
            </div>
        </form>
    </fieldset>
<?php endif; ?>
<?php
$content = ob_get_clean();

ob_start();
?>
<h3><?= e(admin_trans('nav_go_live')) ?></h3>
<p><?= e(admin_trans('promote_help')) ?></p>
<ul>
    <li><?= e(admin_trans('promote_help_backup')) ?></li>
    <li><?= e(admin_trans('promote_help_local')) ?></li>
</ul>
<?php
$pageHelp = ob_get_clean();
$docsLink = ['tab' => 'reference', 'section' => 'setting-up-and-going-live'];

include CMS_PATH . '/admin/partials/layout.php';
