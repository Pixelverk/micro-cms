<?php
declare(strict_types=1);

$pageTitle = admin_trans('nav_updates');

$updateError    = '';
$updatePreview  = null;
$githubTags     = [];
$githubChecked  = false;

update_stash_prune();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = is_string($_POST['update_action'] ?? null) ? (string) $_POST['update_action'] : '';

    try {
        if ($action === 'file_preview') {
            $upload = $_FILES['update_file'] ?? null;

            if (!is_array($upload) || ($upload['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
                throw new RuntimeException(admin_trans('updates_file_required'));
            }

            $updatePreview = update_prepare_upload($upload);
        } elseif ($action === 'github_check') {
            $githubTags    = update_github_tags();
            $githubChecked = true;
        } elseif ($action === 'github_preview') {
            $tag           = trim((string) ($_POST['tag'] ?? ''));
            $updatePreview = update_prepare_github($tag);
        } elseif ($action === 'apply') {
            $token = trim((string) ($_POST['token'] ?? ''));
            $path  = update_stash_path($token);

            if ($path === null) {
                throw new RuntimeException(admin_trans('updates_stash_expired'));
            }

            $meta   = update_stash_meta($token);
            $source = (string) ($meta['source'] ?? '');

            try {
                $result = update_apply($path, $source);
            } finally {
                update_stash_forget($token);
            }

            redirect_with_toast('updates', 'success', admin_trans('updates_apply_done', [
                'old'    => $result['old'] !== '' ? $result['old'] : admin_trans('updates_unknown'),
                'new'    => $result['new'],
                'backup' => $result['safety'],
            ]));
        }
    } catch (Throwable $exception) {
        $updateError = $exception->getMessage();
    }
}

$installedVersion = update_installed_version();
$installedLabel   = $installedVersion !== '' ? $installedVersion : admin_trans('updates_unknown');
$httpsAvailable   = update_https_available();

ob_start();
?>

<div class="page-header">
    <div class="page-title">
        <h2><?= e(admin_trans('nav_updates')) ?></h2>
        <p><?= e(admin_trans('updates_intro')) ?></p>
    </div>
</div>

<div class="notice notice-info">
    <p><strong><?= e(admin_trans('updates_installed')) ?>:</strong> <code><?= e($installedLabel) ?></code></p>
    <p><?= e(admin_trans('updates_reload_note')) ?></p>
</div>

<?php if ($updateError !== ''): ?>
    <div class="notice notice-error">
        <p><strong><?= e(admin_trans('updates_error_title')) ?></strong></p>
        <p><?= e($updateError) ?></p>
    </div>
<?php endif; ?>

<?php if ($updatePreview !== null): ?>
    <fieldset class="settings-group">
        <legend>
            <?= icon('restore', 18) ?>
            <?= e(admin_trans('updates_confirm_title')) ?>
        </legend>

        <div class="card">
            <p><strong><?= e(admin_trans('updates_source')) ?>:</strong> <?= e((string) $updatePreview['source']) ?></p>
            <p>
                <strong><?= e(admin_trans('updates_installed')) ?>:</strong>
                <code><?= e($installedLabel) ?></code>
                &rarr;
                <strong><?= e(admin_trans('updates_target')) ?>:</strong>
                <code><?= e((string) $updatePreview['plan']['version']) ?></code>
            </p>

            <p><strong><?= e(admin_trans('updates_replaced')) ?>:</strong></p>
            <ul>
                <?php foreach ((array) $updatePreview['plan']['replace'] as $path): ?>
                    <li><code><?= e((string) $path) ?></code></li>
                <?php endforeach; ?>
            </ul>

            <p><strong><?= e(admin_trans('updates_kept')) ?>:</strong> <?= e(admin_trans('updates_kept_list')) ?></p>
            <p class="text-muted"><?= e(admin_trans('updates_confirm_note')) ?></p>

            <form method="post" action="<?= e(url('admin/updates')) ?>">
                <?= csrf_field() ?>
                <input type="hidden" name="update_action" value="apply">
                <input type="hidden" name="token" value="<?= e((string) $updatePreview['token']) ?>">

                <div class="form-actions">
                    <button type="submit" class="btn-primary"><?= e(admin_trans('updates_apply')) ?></button>
                    <a href="<?= e(url('admin/updates')) ?>" class="btn-muted"><?= e(admin_trans('common_cancel')) ?></a>
                </div>
            </form>
        </div>
    </fieldset>
<?php endif; ?>

<fieldset class="settings-group">
    <legend>
        <?= icon('download', 18) ?>
        <?= e(admin_trans('updates_file_heading')) ?>
    </legend>

    <form method="post" action="<?= e(url('admin/updates')) ?>" enctype="multipart/form-data" class="card">
        <?= csrf_field() ?>
        <input type="hidden" name="update_action" value="file_preview">

        <p><?= e(admin_trans('updates_file_help')) ?></p>

        <div class="field">
            <label class="field-label" for="update-file"><?= e(admin_trans('updates_file_label')) ?></label>
            <input class="field-input" type="file" id="update-file" name="update_file"
                   accept=".zip,application/zip" required>
        </div>

        <div class="form-actions">
            <button type="submit" class="btn-primary"><?= e(admin_trans('updates_file_check')) ?></button>
        </div>
    </form>
</fieldset>

<fieldset class="settings-group">
    <legend>
        <?= icon('open-in-browser', 18) ?>
        <?= e(admin_trans('updates_github_heading')) ?>
    </legend>

    <div class="card">
        <p><?= e(admin_trans('updates_github_help', ['repo' => update_repository()])) ?></p>

        <?php if (!$httpsAvailable): ?>
            <div class="notice notice-warning">
                <p><?= e(admin_trans('updates_github_unavailable')) ?></p>
            </div>
        <?php else: ?>
            <form method="post" action="<?= e(url('admin/updates')) ?>">
                <?= csrf_field() ?>
                <input type="hidden" name="update_action" value="github_check">
                <div class="form-actions">
                    <button type="submit" class="btn-primary"><?= e(admin_trans('updates_github_check')) ?></button>
                </div>
            </form>

            <?php if ($githubChecked): ?>
                <form method="post" action="<?= e(url('admin/updates')) ?>">
                    <?= csrf_field() ?>
                    <input type="hidden" name="update_action" value="github_preview">

                    <div class="field">
                        <label class="field-label" for="update-github-tag"><?= e(admin_trans('updates_github_tag')) ?></label>
                        <select class="field-input" id="update-github-tag" name="tag">
                            <?php foreach ($githubTags as $tag): ?>
                                <option value="<?= e($tag) ?>"><?= e($tag) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="form-actions">
                        <button type="submit" class="btn-primary"><?= e(admin_trans('updates_github_download')) ?></button>
                    </div>
                </form>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</fieldset>

<?php
$content = ob_get_clean();

ob_start();
?>
<h3><?= e(admin_trans('nav_updates')) ?></h3>
<p><?= e(admin_trans('updates_intro')) ?></p>
<ul>
    <li><?= e(admin_trans('updates_help_scope')) ?></li>
    <li><?= e(admin_trans('updates_help_backup')) ?></li>
    <li><?= e(admin_trans('updates_reload_note')) ?></li>
</ul>
<?php
$pageHelp = ob_get_clean();
$docsLink = ['tab' => 'reference', 'section' => 'upgrading'];

include CMS_PATH . '/admin/partials/layout.php';
