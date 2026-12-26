<?php
declare(strict_types=1);

$pageTitle = admin_trans('nav_utilities');

// ----------------------------
// Handle POST actions
// ----------------------------
$message = '';
$toastType = 'success';
$importPreview = null;
$restorePreview = null;
$restoreError = '';
$restoreLocalChoice = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $action = $_POST['utility_action'] ?? '';

    // Allow only known actions
    $allowedActions = ['clear_cache', 'warm_cache', 'export_static', 'export_backup', 'download_backup', 'delete_backup', 'restore_preview', 'restore_apply', 'reset_analytics', 'clear_trash', 'regenerate_sitemap', 'publish_due', 'run_migrations', 'search_reindex', 'export_package', 'import_preview', 'import_apply', 'clean_media'];

    if (in_array($action, $allowedActions, true)) {
        switch ($action) {

            case 'export_package':
                // One button, one document, so the request names what it wants.
                $section = (string) ($_POST['section'] ?? '');

                if ($section === 'content') {
                    $filename = 'content.json';
                    $json     = content_package_json(content_package_export_content());
                } elseif ($section === 'settings') {
                    $filename = 'settings.json';
                    $json     = content_package_json(content_package_export_settings());
                } else {
                    redirect_with_toast('utilities', 'error', admin_trans('utilities_export_none'));
                }

                log_activity('utility.content_export', 'utility', null, $filename, ['bytes' => strlen($json)]);

                header('Content-Type: application/json; charset=utf-8');
                header('Content-Disposition: attachment; filename="' . $filename . '"');
                header('Content-Length: ' . strlen($json));
                echo $json;
                exit;

            case 'import_preview':
                // The preview is page content, not a toast, so nothing is
                // redirected: the report renders below the form.
                content_package_stash_prune();
                $importPreview = utilities_import_read(utilities_package_sections());

                // A refused preview has nothing to apply, so its stash goes now
                // rather than waiting for the hourly prune.
                if ($importPreview['errors'] || $importPreview['plan']['problems']) {
                    content_package_stash_forget($importPreview['token']);
                    $importPreview['token'] = '';
                }
                break;

            case 'import_apply':
                $sections = utilities_package_sections();
                $stashed  = (string) ($_POST['token'] ?? '');

                // The token was checked when it was stashed, so a demo import
                // (no token) and a stashed one take the same path.
                $read    = utilities_import_read($sections, $stashed);
                $problem = array_merge($read['errors'], $read['plan']['problems']);

                if ($problem) {
                    if ($stashed !== '') {
                        content_package_stash_forget($stashed);
                    }

                    redirect_with_toast('utilities', 'error', admin_trans('utilities_import_refused') . ': ' . implode(' ', $problem));
                }

                try {
                    $summary = content_package_import($read['package']);
                } catch (Throwable $exception) {
                    debug_log('content import failed: ' . $exception->getMessage());

                    if ($stashed !== '') {
                        content_package_stash_forget($stashed);
                    }

                    redirect_with_toast('utilities', 'error', admin_trans('utilities_import_failed'));
                }

                if ($stashed !== '') {
                    content_package_stash_forget($stashed);
                }

                log_activity('utility.content_import', 'utility', null, $read['source'], $summary);

                $message = admin_trans('utilities_import_done', [
                    'content'    => $summary['content'],
                    'taxonomies' => $summary['taxonomies'],
                    'menus'      => $summary['menus'],
                    'forms'      => $summary['forms'],
                    'settings'   => $summary['settings'],
                ]);

                // Anything the import had to skip or reset matters as much as
                // the counts, so it rides along in the same toast.
                foreach ($summary['warnings'] as $warning) {
                    $message .= ' ' . $warning;
                    $toastType = 'error';
                }
                break;

            case 'clear_cache':
                invalidate_cache();
                log_activity('utility.cache_cleared', 'utility', null, admin_trans('utilities_log_cache_cleared'), []);
                $message = admin_trans('utilities_success_cache');
                break;

            case 'reset_analytics':
                $removed = analytics_clear();
                log_activity('utility.analytics_reset', 'utility', null, $removed . ' page view(s)', []);
                $message = admin_trans('utilities_success_analytics', ['count' => $removed]);
                break;

            case 'clear_trash':
                $purged = content_empty_trash();
                log_activity('utility.trash_cleared', 'utility', null, $purged . ' item(s)', []);
                $message = $purged
                    ? admin_trans('utilities_success_trash', ['count' => $purged])
                    : admin_trans('utilities_success_trash_empty');
                break;

            case 'warm_cache':
                $result = warm_cache();
                log_activity('utility.cache_warmed', 'utility', null, $result['rendered'] . ' page(s)', $result);
                $message = admin_trans('utilities_success_warm', ['count' => $result['rendered']]);

                if ($result['failed']) {
                    $toastType = 'error';
                    $message  .= ' ' . admin_trans('utilities_warm_failed', ['list' => implode(', ', $result['failed'])]);
                }
                break;

            case 'export_static':
                try {
                    $archive = export_static_site();
                } catch (Throwable $exception) {
                    redirect_with_toast('utilities', 'error', $exception->getMessage());
                }

                log_activity('utility.static_export', 'utility', null, basename($archive), ['bytes' => filesize($archive)]);

                // Stream the archive and discard it; a POST body is the one
                // response the browser can save without a download endpoint.
                header('Content-Type: application/zip');
                header('Content-Disposition: attachment; filename="static-site.zip"');
                header('Content-Length: ' . filesize($archive));
                readfile($archive);
                @unlink($archive);
                exit;

            case 'export_backup':
                try {
                    $archive = backup_build();
                } catch (Throwable $exception) {
                    redirect_with_toast('utilities', 'error', $exception->getMessage());
                }

                log_activity('utility.backup', 'utility', null, basename($archive), ['bytes' => filesize($archive)]);

                header('Content-Type: application/zip');
                header('Content-Disposition: attachment; filename="site-backup.zip"');
                header('Content-Length: ' . filesize($archive));
                readfile($archive);
                @unlink($archive);
                exit;

            case 'download_backup':
                $name = is_string($_POST['backup_file'] ?? null) ? $_POST['backup_file'] : '';
                $path = backup_local_path($name);

                if ($path === null) {
                    redirect_with_toast('utilities', 'error', admin_trans('utilities_backup_invalid'));
                }

                log_activity('utility.backup_download', 'utility', null, basename($path), ['bytes' => filesize($path)]);

                header('Content-Type: application/zip');
                header('Content-Disposition: attachment; filename="' . basename($path) . '"');
                header('Content-Length: ' . filesize($path));
                readfile($path);
                exit;

            case 'delete_backup':
                $name = is_string($_POST['backup_file'] ?? null) ? $_POST['backup_file'] : '';
                $path = backup_local_path($name);

                if ($path === null) {
                    redirect_with_toast('utilities', 'error', admin_trans('utilities_backup_invalid'));
                }

                if (!@unlink($path)) {
                    redirect_with_toast('utilities', 'error', admin_trans('utilities_backup_delete_failed'));
                }

                log_activity('utility.backup_deleted', 'utility', null, basename($path), []);
                $message = admin_trans('utilities_backup_deleted');
                break;

            case 'restore_preview':
                restore_stash_prune();

                $local  = is_string($_POST['restore_local'] ?? null) ? trim($_POST['restore_local']) : '';
                $upload = $_FILES['restore_file'] ?? null;
                $hasUpload = is_array($upload)
                    && ($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;
                $restoreLocalChoice = $local;
                $stashToken = '';

                try {
                    if ($local !== '' && $hasUpload) {
                        throw new RuntimeException(admin_trans('utilities_restore_one_source'));
                    }

                    if ($local === '' && !$hasUpload) {
                        throw new RuntimeException(admin_trans('utilities_restore_choose_source'));
                    }

                    if ($local !== '') {
                        $path = backup_local_path($local);

                        if ($path === null) {
                            throw new RuntimeException(admin_trans('utilities_restore_missing'));
                        }

                        restore_validate_archive($path);

                        $restorePreview = [
                            'source' => 'local',
                            'name'   => $local,
                            'local'  => $local,
                            'token'  => '',
                        ];
                    } else {
                        if (($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
                            throw new RuntimeException(admin_trans('utilities_restore_upload_failed'));
                        }

                        $uploadName = basename((string) ($upload['name'] ?? ''));

                        if ($uploadName === '' || strtolower(pathinfo($uploadName, PATHINFO_EXTENSION)) !== 'zip') {
                            throw new RuntimeException(admin_trans('utilities_restore_zip_only'));
                        }

                        if (!is_uploaded_file((string) ($upload['tmp_name'] ?? ''))) {
                            throw new RuntimeException(admin_trans('utilities_restore_upload_failed'));
                        }

                        restore_validate_archive((string) $upload['tmp_name']);
                        $stashToken = restore_stash_store($upload);

                        $restorePreview = [
                            'source' => 'upload',
                            'name'   => $uploadName,
                            'local'  => '',
                            'token'  => $stashToken,
                        ];
                    }
                } catch (Throwable $exception) {
                    if ($stashToken !== '') {
                        restore_stash_forget($stashToken);
                    }

                    $restorePreview = null;
                    $restoreError = $exception->getMessage();
                }

                break;

            case 'restore_apply':
                $source = is_string($_POST['restore_source'] ?? null) ? $_POST['restore_source'] : '';
                $local  = is_string($_POST['restore_local'] ?? null) ? trim($_POST['restore_local']) : '';
                $token  = is_string($_POST['restore_token'] ?? null) ? trim($_POST['restore_token']) : '';
                $stashToken = '';

                $restoreFailure = admin_trans('utilities_restore_failed');
                $restoreSuccess = admin_trans('utilities_restore_done');

                if ($source === 'local') {
                    $path = backup_local_path($local);

                    if ($path === null) {
                        redirect_with_toast('utilities', 'error', admin_trans('utilities_restore_missing'));
                    }
                } elseif ($source === 'upload') {
                    $stashToken = $token;
                    $path       = restore_stash_path($token);

                    if ($path === null) {
                        redirect_with_toast('utilities', 'error', admin_trans('utilities_restore_upload_expired'));
                    }
                } else {
                    redirect_with_toast('utilities', 'error', admin_trans('utilities_restore_choose_source'));
                }

                try {
                    restore_apply($path);
                } catch (Throwable $exception) {
                    if ($stashToken !== '') {
                        restore_stash_forget($stashToken);
                    }

                    redirect_with_toast('utilities', 'error', $restoreFailure . ' ' . $exception->getMessage());
                }

                if ($stashToken !== '') {
                    restore_stash_forget($stashToken);
                }

                session_forget_identity();
                // The restore removed every session file, including this
                // request's. Move to a fresh ID so the success toast can be
                // saved and the browser stops using the old admin session ID.
                if (session_status() === PHP_SESSION_ACTIVE) {
                    session_regenerate_id(true);
                }
                redirect_with_toast('login', 'success', $restoreSuccess);
                break;

            case 'regenerate_sitemap':
                save_sitemap();
                log_activity('utility.sitemap', 'utility', null, admin_trans('utilities_log_sitemap'), []);
                $message = admin_trans('utilities_success_sitemap');
                break;

            case 'publish_due':
                $published = publish_due_content();
                log_activity('utility.published_due', 'utility', null, count($published) . ' item(s)', []);
                $message = $published
                    ? admin_trans('utilities_success_published', ['count' => count($published)])
                    : admin_trans('utilities_success_nothing_due');
                break;

            case 'search_reindex':
                $indexed = search_reindex_all();
                log_activity('utility.search_reindex', 'utility', null, $indexed . ' item(s)', []);
                $message = admin_trans('utilities_success_search_reindex', ['count' => $indexed]);
                break;

            case 'clean_media':
                // Recompute rather than trust posted paths: the report is only a
                // view, and the repair decides again what is safe to remove.
                $orphans = media_orphans();
                $folders = media_delete_orphans(array_column($orphans['files'], 'path'));
                $rows    = media_delete_missing_rows(array_column($orphans['rows'], 'id'));

                log_activity('utility.media_clean', 'utility', null, $folders . ' folder(s), ' . $rows . ' row(s)', [
                    'folders' => $folders,
                    'rows'    => $rows,
                ]);

                redirect_with_toast('utilities', 'success', admin_trans('utilities_scan_media_cleaned', [
                    'folders' => $folders,
                    'rows'    => $rows,
                ]), ['scan' => 'media']);
                exit;

            case 'run_migrations':
                migrate_reset_marker();
                $ran = migrate_run();
                log_activity('utility.migrations', 'utility', null, count($ran) . ' migration(s)', ['ran' => $ran]);
                $message = $ran
                    ? admin_trans('utilities_success_migrations', ['count' => count($ran), 'list' => implode(', ', $ran)])
                    : admin_trans('utilities_success_up_to_date');
                break;
        }
    } else {
        $toastType = 'error';
        $message = admin_trans('utilities_error_unknown', ['action' => $action]);
    }

    if (!empty($message)) {
        // The toast partial escapes via json_encode, so pass the raw message.
        redirect_with_toast('utilities', $toastType, $message);
    }
}

$trashCount = content_trash_count();

// Read-only scans, triggered by ?scan= and rendered below the cards. Nothing is
// written; only the orphan repair posts.
$scan = (string) ($_GET['scan'] ?? '');
$scan = in_array($scan, ['media', 'links'], true) ? $scan : '';

$mediaScan = $scan === 'media' ? media_orphans() : null;
$linkScan  = $scan === 'links' ? content_broken_links() : null;
$localBackups = backup_local_list();

$humanBytes = static function (int $bytes): string {
    if ($bytes >= 1048576) {
        return round($bytes / 1048576, 1) . ' MB';
    }

    if ($bytes >= 1024) {
        return round($bytes / 1024, 1) . ' KB';
    }

    return $bytes . ' B';
};

ob_start();
?>

<div class="page-header">
    <div class="page-title">
        <p><?= e(admin_trans('utilities_intro')) ?></p>
    </div>
</div>

<form method="post" data-utilities-form>
    <?= csrf_field() ?>

    <fieldset class="settings-group">
        <legend>
            <?= icon('wrench', 18) ?>
            <?= e(admin_trans('utilities_group_maintenance')) ?>
        </legend>

        <div class="utility-grid">
            <div class="utility-action">
                <div class="utility-action-head">
                    <span class="tile-icon" aria-hidden="true"><?= icon('wrench', 20) ?></span>
                    <h3><?= e(admin_trans('utilities_clear_cache')) ?></h3>
                </div>
                <p><?= e(admin_trans('utilities_clear_cache_help')) ?></p>
                <button type="button" data-action="clear_cache" class="btn">
                    <?= icon('clock', 16) ?><?= e(admin_trans('utilities_clear_cache')) ?>
                </button>
            </div>

            <div class="utility-action">
                <div class="utility-action-head">
                    <span class="tile-icon" aria-hidden="true"><?= icon('clock', 20) ?></span>
                    <h3><?= e(admin_trans('utilities_warm_cache')) ?></h3>
                </div>
                <p><?= e(admin_trans('utilities_warm_cache_help')) ?></p>
                <button type="button" data-action="warm_cache" class="btn">
                    <?= icon('magic-wand', 16) ?><?= e(admin_trans('utilities_warm_cache')) ?>
                </button>
            </div>

            <div class="utility-action">
                <div class="utility-action-head">
                    <span class="tile-icon" aria-hidden="true"><?= icon('open-in-browser', 20) ?></span>
                    <h3><?= e(admin_trans('utilities_sitemap')) ?></h3>
                </div>
                <p><?= e(admin_trans('utilities_help_sitemap')) ?></p>
                <button type="button" data-action="regenerate_sitemap" class="btn">
                    <?= icon('page-star', 16) ?><?= e(admin_trans('utilities_sitemap')) ?>
                </button>
            </div>

            <div class="utility-action">
                <div class="utility-action-head">
                    <span class="tile-icon" aria-hidden="true"><?= icon('mail-in', 20) ?></span>
                    <h3><?= e(admin_trans('utilities_publish_due')) ?></h3>
                </div>
                <p><?= e(admin_trans('utilities_publish_due_help')) ?></p>
                <button type="button" data-action="publish_due" class="btn">
                    <?= icon('post', 16) ?><?= e(admin_trans('utilities_publish_due_button')) ?>
                </button>
            </div>

            <div class="utility-action">
                <div class="utility-action-head">
                    <span class="tile-icon" aria-hidden="true"><?= icon('search', 20) ?></span>
                    <h3><?= e(admin_trans('utilities_search_reindex')) ?></h3>
                </div>
                <p><?= e(admin_trans('utilities_search_reindex_help')) ?></p>
                <button type="button" data-action="search_reindex" class="btn">
                    <?= icon('search', 16) ?><?= e(admin_trans('utilities_search_reindex')) ?>
                </button>
            </div>
        </div>
    </fieldset>

    <fieldset class="settings-group">
        <legend>
            <?= icon('search', 18) ?>
            <?= e(admin_trans('utilities_group_checks')) ?>
        </legend>

        <div class="utility-grid">
            <?php /* Read-only scans: a link runs the scan and the request renders
                     the report in a dialog. */ ?>
            <div class="utility-action">
                <div class="utility-action-head">
                    <span class="tile-icon" aria-hidden="true"><?= icon('media-image', 20) ?></span>
                    <h3><?= e(admin_trans('utilities_scan_media')) ?></h3>
                </div>
                <p><?= e(admin_trans('utilities_scan_media_help')) ?></p>
                <a class="btn" href="<?= e(url('admin/utilities') . '?scan=media') ?>">
                    <?= icon('search', 16) ?><?= e(admin_trans('utilities_scan_media_button')) ?>
                </a>
            </div>

            <div class="utility-action">
                <div class="utility-action-head">
                    <span class="tile-icon" aria-hidden="true"><?= icon('open-in-browser', 20) ?></span>
                    <h3><?= e(admin_trans('utilities_scan_links')) ?></h3>
                </div>
                <p><?= e(admin_trans('utilities_scan_links_help')) ?></p>
                <a class="btn" href="<?= e(url('admin/utilities') . '?scan=links') ?>">
                    <?= icon('search', 16) ?><?= e(admin_trans('utilities_scan_links_button')) ?>
                </a>
            </div>
        </div>
    </fieldset>

    <fieldset class="settings-group">
        <legend>
            <?= icon('download', 18) ?>
            <?= e(admin_trans('utilities_group_backups')) ?>
        </legend>

        <div class="utility-grid">
            <div class="utility-action">
                <div class="utility-action-head">
                    <span class="tile-icon" aria-hidden="true"><?= icon('expand', 20) ?></span>
                    <h3><?= e(admin_trans('utilities_export_static')) ?></h3>
                </div>
                <p><?= e(admin_trans('utilities_export_static_help')) ?></p>
                <?php if (zip_available()): ?>
                    <button type="button" data-action="export_static" class="btn">
                        <?= icon('download', 16) ?><?= e(admin_trans('utilities_export_static')) ?>
                    </button>
                <?php else: ?>
                    <p class="text-muted text-small"><?= e(admin_trans('utilities_zip_required')) ?></p>
                    <button type="button" class="btn btn-muted" disabled>
                        <?= icon('download', 16) ?><?= e(admin_trans('utilities_export_static')) ?>
                    </button>
                <?php endif; ?>
            </div>

            <div class="utility-action">
                <div class="utility-action-head">
                    <span class="tile-icon" aria-hidden="true"><?= icon('book', 20) ?></span>
                    <h3><?= e(admin_trans('utilities_backup')) ?></h3>
                </div>
                <p><?= e(admin_trans('utilities_backup_help')) ?></p>
                <?php if (zip_available()): ?>
                    <button type="button" data-action="export_backup" class="btn">
                        <?= icon('download', 16) ?><?= e(admin_trans('utilities_backup')) ?>
                    </button>
                <?php else: ?>
                    <p class="text-muted text-small"><?= e(admin_trans('utilities_zip_required')) ?></p>
                    <button type="button" class="btn btn-muted" disabled>
                        <?= icon('download', 16) ?><?= e(admin_trans('utilities_backup')) ?>
                    </button>
                <?php endif; ?>
            </div>

            <div class="utility-action">
                <div class="utility-action-head">
                    <span class="tile-icon" aria-hidden="true"><?= icon('download', 20) ?></span>
                    <h3><?= e(admin_trans('utilities_export')) ?></h3>
                </div>
                <p><?= e(admin_trans('utilities_export_help')) ?></p>
                <button type="button" class="btn" data-modal="package-export">
                    <?= icon('download', 16) ?><?= e(admin_trans('utilities_export_open')) ?>
                </button>
            </div>
        </div>
    </fieldset>

    <!-- Hidden input for submitting the chosen action -->
    <input type="hidden" name="utility_action">
</form>

<fieldset class="settings-group">
    <legend>
        <?= icon('download', 18) ?>
        <?= e(admin_trans('utilities_local_backups')) ?>
    </legend>

    <p><?= e(admin_trans('utilities_local_backups_help')) ?></p>

    <?php if (!$localBackups): ?>
        <p class="text-muted"><?= e(admin_trans('utilities_local_backups_empty')) ?></p>
    <?php else: ?>
        <table class="admin-table">
            <thead>
                <tr>
                    <th><?= e(admin_trans('utilities_local_backup_file')) ?></th>
                    <th><?= e(admin_trans('utilities_local_backup_date')) ?></th>
                    <th><?= e(admin_trans('utilities_local_backup_size')) ?></th>
                    <th><?= e(admin_trans('common_actions')) ?></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($localBackups as $backup): ?>
                    <tr>
                        <td><code><?= e($backup['name']) ?></code></td>
                        <td><?= e(format_local_datetime((int) $backup['modified'], 'Y-m-d H:i')) ?></td>
                        <td><?= e($humanBytes((int) $backup['size'])) ?></td>
                        <td class="actions col-actions-icons">
                            <form method="post" class="inline-form">
                                <?= csrf_field() ?>
                                <input type="hidden" name="utility_action" value="download_backup">
                                <input type="hidden" name="backup_file" value="<?= e($backup['name']) ?>">
                                <button type="submit" class="btn-small btn-icon"
                                        title="<?= e(admin_trans('utilities_local_backup_download')) ?>"
                                        aria-label="<?= e(admin_trans('utilities_local_backup_download')) ?>">
                                    <?= icon('download', 16) ?>
                                </button>
                            </form>

                            <form method="post" class="inline-form js-confirm-form"
                                  data-confirm-title="<?= e(admin_trans('common_delete')) ?>"
                                  data-confirm="<?= e(admin_trans('utilities_local_backup_delete_confirm', ['name' => $backup['name']])) ?>">
                                <?= csrf_field() ?>
                                <input type="hidden" name="utility_action" value="delete_backup">
                                <input type="hidden" name="backup_file" value="<?= e($backup['name']) ?>">
                                <button type="submit" class="btn-delete btn-small btn-icon"
                                        title="<?= e(admin_trans('common_delete')) ?>"
                                        aria-label="<?= e(admin_trans('common_delete')) ?>">
                                    <?= icon('trash', 16) ?>
                                </button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</fieldset>

<form method="post" data-utilities-form>
    <?= csrf_field() ?>

    <fieldset class="settings-group">
        <legend>
            <?= icon('settings', 18) ?>
            <?= e(admin_trans('utilities_group_system')) ?>
        </legend>

        <div class="utility-grid">
            <div class="utility-action">
                <div class="utility-action-head">
                    <span class="tile-icon" aria-hidden="true"><?= icon('settings', 20) ?></span>
                    <h3><?= e(admin_trans('utilities_migrations')) ?></h3>
                </div>
                <p><?= e(admin_trans('utilities_migrations_help')) ?></p>
                <button type="button" data-action="run_migrations" class="btn">
                    <?= icon('wrench', 16) ?><?= e(admin_trans('utilities_migrations_button')) ?>
                </button>
            </div>
        </div>
    </fieldset>

    <fieldset class="settings-group utility-danger-zone">
        <legend>
            <?= icon('warning-triangle', 18) ?>
            <?= e(admin_trans('utilities_group_danger')) ?>
        </legend>
        <p class="utility-danger-note"><?= e(admin_trans('utilities_danger_help')) ?></p>

        <div class="utility-grid">
            <div class="utility-action">
                <div class="utility-action-head">
                    <span class="tile-icon" aria-hidden="true"><?= icon('post', 20) ?></span>
                    <h3><?= e(admin_trans('utilities_clear_trash')) ?></h3>
                </div>
                <?php if ($trashCount): ?>
                    <p><?= e(admin_trans('utilities_clear_trash_help', ['count' => $trashCount])) ?></p>
                    <button type="button" data-action="clear_trash" class="btn btn-danger">
                        <?= icon('warning-triangle', 16) ?><?= e(admin_trans('utilities_clear_trash')) ?>
                    </button>
                <?php else: ?>
                    <p><?= e(admin_trans('utilities_clear_trash_empty')) ?></p>
                    <button type="button" class="btn btn-muted" disabled>
                        <?= icon('warning-triangle', 16) ?><?= e(admin_trans('utilities_clear_trash')) ?>
                    </button>
                <?php endif; ?>
            </div>

            <div class="utility-action">
                <div class="utility-action-head">
                    <span class="tile-icon" aria-hidden="true"><?= icon('clipboard-check', 20) ?></span>
                    <h3><?= e(admin_trans('utilities_reset_analytics')) ?></h3>
                </div>
                <p><?= e(admin_trans('utilities_reset_analytics_help')) ?></p>
                <button type="button" data-action="reset_analytics" class="btn btn-danger">
                    <?= icon('warning-triangle', 16) ?><?= e(admin_trans('utilities_reset_analytics')) ?>
                </button>
            </div>

            <div class="utility-action">
                <div class="utility-action-head">
                    <span class="tile-icon" aria-hidden="true"><?= icon('open-in-browser', 20) ?></span>
                    <h3><?= e(admin_trans('utilities_import')) ?></h3>
                </div>
                <p><?= e(admin_trans('utilities_import_help')) ?></p>
                <button type="button" class="btn btn-danger" data-modal="package-import">
                    <?= icon('open-in-browser', 16) ?><?= e(admin_trans('utilities_import_open')) ?>
                </button>
            </div>

            <div class="utility-action">
                <div class="utility-action-head">
                    <span class="tile-icon" aria-hidden="true"><?= icon('restore', 20) ?></span>
                    <h3><?= e(admin_trans('utilities_restore')) ?></h3>
                </div>
                <p><?= e(admin_trans('utilities_restore_help')) ?></p>
                <?php if (zip_available()): ?>
                    <button type="button" class="btn btn-danger" data-modal="restore-data">
                        <?= icon('restore', 16) ?><?= e(admin_trans('utilities_restore_open')) ?>
                    </button>
                <?php else: ?>
                    <p class="text-muted text-small"><?= e(admin_trans('utilities_zip_required')) ?></p>
                    <button type="button" class="btn btn-muted" data-modal="restore-data" disabled>
                        <?= icon('restore', 16) ?><?= e(admin_trans('utilities_restore_open')) ?>
                    </button>
                <?php endif; ?>
            </div>
        </div>
    </fieldset>

    <input type="hidden" name="utility_action">
</form>

<?php $restoreOpen = $restorePreview !== null || $restoreError !== ''; ?>
<div id="restore-data" class="modal-backdrop" role="dialog" aria-modal="true" aria-labelledby="restore-data-title"<?= $restoreOpen ? ' style="display:flex"' : ' hidden' ?>>
    <div class="modal modal-lg" tabindex="-1">
        <div class="modal-header">
            <h3 id="restore-data-title"><?= e(admin_trans('utilities_restore_title')) ?></h3>
            <button type="button" class="close-modal" aria-label="<?= e(admin_trans('common_close')) ?>">&times;</button>
        </div>

        <div class="modal-body">
            <?php if ($restoreError !== ''): ?>
                <div class="notice notice-error">
                    <p><strong><?= e(admin_trans('utilities_restore_failed')) ?></strong></p>
                    <p><?= e($restoreError) ?></p>
                </div>
            <?php endif; ?>

            <?php if ($restorePreview === null): ?>
                <p><?= e(admin_trans('utilities_restore_intro')) ?></p>

                <form method="post" enctype="multipart/form-data">
                    <?= csrf_field() ?>
                    <input type="hidden" name="utility_action" value="restore_preview">

                    <div class="field">
                        <label class="field-label" for="restore-local"><?= e(admin_trans('utilities_restore_local')) ?></label>
                        <select class="field-input" id="restore-local" name="restore_local">
                            <option value=""><?= e(admin_trans('utilities_restore_choose_placeholder')) ?></option>
                            <?php foreach ($localBackups as $backup): ?>
                                <option value="<?= e($backup['name']) ?>"<?= $restoreLocalChoice === $backup['name'] ? ' selected' : '' ?>>
                                    <?= e($backup['name'] . ' — ' . format_local_datetime((int) $backup['modified'], 'Y-m-d H:i')) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <small><?= e(admin_trans('utilities_restore_local_help')) ?></small>
                        <?php if (!$localBackups): ?>
                            <p class="field-note"><?= e(admin_trans('utilities_restore_no_local')) ?></p>
                        <?php endif; ?>
                    </div>

                    <div class="field">
                        <label class="field-label" for="restore-file"><?= e(admin_trans('utilities_restore_upload')) ?></label>
                        <input class="field-input" type="file" id="restore-file" name="restore_file" accept=".zip,application/zip">
                        <small><?= e(admin_trans('utilities_restore_upload_help')) ?></small>
                    </div>

                    <div class="form-actions">
                        <button type="submit" class="btn-primary"><?= e(admin_trans('utilities_restore_review')) ?></button>
                    </div>
                </form>
            <?php else: ?>
                <p><strong><?= e(admin_trans('utilities_restore_source')) ?>:</strong> <?= e($restorePreview['name']) ?></p>

                <div class="notice notice-warning">
                    <p><strong><?= e(admin_trans('utilities_restore_confirm_title')) ?></strong></p>
                    <p><strong><?= e(admin_trans('utilities_restore_replaces')) ?></strong></p>
                    <ul>
                        <li><?= e(admin_trans('utilities_restore_replace_database')) ?></li>
                        <li><?= e(admin_trans('utilities_restore_replace_media')) ?></li>
                        <li><?= e(admin_trans('utilities_restore_replace_sitemap')) ?></li>
                        <li><?= e(admin_trans('utilities_restore_replace_marker')) ?></li>
                    </ul>
                    <p><strong><?= e(admin_trans('utilities_restore_keeps')) ?></strong></p>
                    <ul>
                        <li><?= e(admin_trans('utilities_restore_keep_code')) ?></li>
                        <li><?= e(admin_trans('utilities_restore_keep_config')) ?></li>
                        <li><?= e(admin_trans('utilities_restore_keep_backups')) ?></li>
                    </ul>
                    <p><?= e(admin_trans('utilities_restore_signout')) ?></p>
                </div>

                <form method="post" action="<?= e(url('admin/utilities')) ?>">
                    <?= csrf_field() ?>
                    <input type="hidden" name="utility_action" value="restore_apply">
                    <input type="hidden" name="restore_source" value="<?= e($restorePreview['source']) ?>">
                    <?php if ($restorePreview['source'] === 'local'): ?>
                        <input type="hidden" name="restore_local" value="<?= e($restorePreview['local']) ?>">
                    <?php endif; ?>
                    <?php if ($restorePreview['source'] === 'upload'): ?>
                        <input type="hidden" name="restore_token" value="<?= e($restorePreview['token']) ?>">
                    <?php endif; ?>

                    <div class="form-actions">
                        <button type="submit" class="btn-danger"><?= e(admin_trans('utilities_restore_confirm_button')) ?></button>
                        <a class="btn btn-muted" href="<?= e(url('admin/utilities')) ?>"><?= e(admin_trans('common_cancel')) ?></a>
                    </div>
                </form>
            <?php endif; ?>
        </div>
    </div>
</div>

<?php /* Export dialog: one document per button, so there is nothing to tick and
         nothing to zip. */ ?>
<div id="package-export" class="modal-backdrop" role="dialog" aria-modal="true" aria-labelledby="package-export-title" hidden>
    <div class="modal" tabindex="-1">
        <div class="modal-header">
            <h3 id="package-export-title"><?= e(admin_trans('utilities_export_title')) ?></h3>
            <button type="button" class="close-modal" aria-label="<?= e(admin_trans('common_close')) ?>">&times;</button>
        </div>

        <div class="modal-body">
            <form method="post">
                <?= csrf_field() ?>
                <input type="hidden" name="utility_action" value="export_package">

                <p><?= e(admin_trans('utilities_export_help')) ?></p>

                <div class="field">
                    <span class="field-label"><?= e(admin_trans('utilities_export_content')) ?></span>
                    <button type="submit" class="btn" name="section" value="content">
                        <?= icon('download', 16) ?><?= e(admin_trans('utilities_export_content_json')) ?>
                    </button>
                </div>

                <div class="field">
                    <span class="field-label"><?= e(admin_trans('utilities_export_settings')) ?></span>
                    <button type="submit" class="btn" name="section" value="settings">
                        <?= icon('download', 16) ?><?= e(admin_trans('utilities_export_settings_json')) ?>
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<?php
/* Import dialog. A preview is rendered by the same request that posted it, so
   the dialog is simply rendered open again — no JavaScript needed to show the
   report, and the form stays available when a package is refused. */
$importRefused = $importPreview && ($importPreview['errors'] || $importPreview['plan']['problems']);
$importReady   = $importPreview && !$importRefused;
?>
<div id="package-import" class="modal-backdrop" role="dialog" aria-modal="true" aria-labelledby="package-import-title"<?= $importPreview ? ' style="display:flex"' : ' hidden' ?>>
    <div class="modal modal-lg" tabindex="-1">
        <div class="modal-header">
            <h3 id="package-import-title"><?= e(admin_trans('utilities_import_title')) ?></h3>
            <button type="button" class="close-modal" aria-label="<?= e(admin_trans('common_close')) ?>">&times;</button>
        </div>

        <div class="modal-body">
            <?php if (!$importReady): ?>
                <form method="post" enctype="multipart/form-data">
                    <?= csrf_field() ?>
                    <input type="hidden" name="utility_action" value="import_preview">

                    <p class="field-note" id="package-import-source" hidden
                       data-demo="<?= e(admin_trans('utilities_import_source_demo_auto')) ?>"
                       data-files="<?= e(admin_trans('utilities_import_source_files')) ?>"></p>

                    <div class="field">
                        <span class="field-label"><?= e(admin_trans('utilities_import_sections')) ?></span>
                        <label class="field-check">
                            <input type="checkbox" name="sections[]" value="content" checked>
                            <span class="field-label"><?= e(admin_trans('utilities_import_section_content')) ?></span>
                        </label>
                        <label class="field-check">
                            <input type="checkbox" name="sections[]" value="settings" checked>
                            <span class="field-label"><?= e(admin_trans('utilities_import_section_settings')) ?></span>
                        </label>
                    </div>

                    <div class="field">
                        <label class="field-label" for="package-files"><?= e(admin_trans('utilities_import_files')) ?></label>
                        <input class="field-input" type="file" id="package-files" name="files[]" accept="application/json,.json" multiple>
                        <small><?= e(admin_trans('utilities_import_files_help')) ?></small>
                    </div>

                    <div class="form-actions">
                        <button type="submit" class="btn-primary"><?= e(admin_trans('utilities_import_preview')) ?></button>
                    </div>
                </form>

                <?php if ($importRefused): ?>
                    <div class="notice notice-error">
                        <p><strong><?= e(admin_trans('utilities_import_refused')) ?></strong></p>
                        <ul>
                            <?php foreach (array_merge($importPreview['errors'], $importPreview['plan']['problems']) as $problem): ?>
                                <li><?= e($problem) ?></li>
                            <?php endforeach; ?>
                        </ul>
                    </div>
                <?php endif; ?>
            <?php else: ?>
                <?php $previewPlan = $importPreview['plan']; ?>

                <div class="notice notice-info">
                    <p>
                        <?= $importPreview['source'] === 'files'
                            ? e(admin_trans('utilities_import_source_files', ['count' => $importPreview['files']]))
                            : e(admin_trans('utilities_import_source_demo')) ?>
                    </p>
                    <p>
                        <?= e(admin_trans('utilities_import_replaces', [
                            'delete'     => $previewPlan['delete']['content'] + $previewPlan['delete']['taxonomies'] + $previewPlan['delete']['menus'] + $previewPlan['delete']['forms'],
                            'content'    => $previewPlan['create']['content'],
                            'taxonomies' => $previewPlan['create']['taxonomies'],
                            'menus'      => $previewPlan['create']['menus'],
                            'forms'      => $previewPlan['create']['forms'],
                        ])) ?>
                    </p>
                    <p>
                        <?= e(admin_trans('utilities_import_homepage')) ?>:
                        <?= e($previewPlan['homepage']['ref'] !== '' ? $previewPlan['homepage']['ref'] . ' — ' . $previewPlan['homepage']['note'] : $previewPlan['homepage']['note']) ?>
                    </p>
                </div>

                <h3><?= e(admin_trans('utilities_import_settings_heading')) ?></h3>

                <?php if (!$previewPlan['settings']): ?>
                    <p class="field-note"><?= e(admin_trans('utilities_import_settings_none')) ?></p>
                <?php else: ?>
                    <table class="admin-table">
                        <thead>
                            <tr>
                                <th><?= e(admin_trans('utilities_import_settings_heading')) ?></th>
                                <th><?= e(admin_trans('common_updated')) ?></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($previewPlan['settings'] as $change): ?>
                                <tr>
                                    <td><?= e($change['key']) ?></td>
                                    <td><?= e($change['from']) ?> &rarr; <?= e($change['to']) ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                <?php endif; ?>

                <?php if ($previewPlan['warnings']): ?>
                    <div class="notice notice-warning">
                        <p><strong><?= e(admin_trans('utilities_import_warnings')) ?></strong></p>
                        <ul>
                            <?php foreach ($previewPlan['warnings'] as $warning): ?>
                                <li><?= e($warning) ?></li>
                            <?php endforeach; ?>
                        </ul>
                    </div>
                <?php endif; ?>

                <form method="post" class="form-actions">
                    <?= csrf_field() ?>
                    <input type="hidden" name="utility_action" value="import_apply">
                    <input type="hidden" name="token" value="<?= e($importPreview['token']) ?>">

                    <?php foreach (['content', 'settings'] as $section): ?>
                        <?php if ($importPreview['sections'][$section]): ?>
                            <input type="hidden" name="sections[]" value="<?= e($section) ?>">
                        <?php endif; ?>
                    <?php endforeach; ?>

                    <button type="submit" class="btn-danger"><?= e(admin_trans('utilities_import_now')) ?></button>
                    <a class="btn btn-muted" href="<?= e(url('admin/utilities')) ?>"><?= e(admin_trans('common_cancel')) ?></a>
                </form>
            <?php endif; ?>
        </div>
    </div>
</div>

<?php /* Scan reports. A scan is server-side work, so the dialog is rendered open
         by the request that ran it — the same shape as the import preview —
         while the card that ran it stays a plain link. */ ?>
<div id="scan-media" class="modal-backdrop" role="dialog" aria-modal="true" aria-labelledby="scan-media-title"<?= $mediaScan !== null ? ' style="display:flex"' : ' hidden' ?>>
    <div class="modal modal-lg" tabindex="-1">
        <div class="modal-header">
            <h3 id="scan-media-title"><?= e(admin_trans('utilities_scan_media')) ?></h3>
            <button type="button" class="close-modal" aria-label="<?= e(admin_trans('common_close')) ?>">&times;</button>
        </div>

        <div class="modal-body">
            <?php if ($mediaScan !== null): ?>
                <?php if (!$mediaScan['files'] && !$mediaScan['rows']): ?>
                    <p class="text-muted"><?= e(admin_trans('utilities_scan_media_clean')) ?></p>
                <?php else: ?>
                    <p><?= e(admin_trans('utilities_scan_media_summary', [
                        'files' => count($mediaScan['files']),
                        'rows'  => count($mediaScan['rows']),
                        'size'  => $humanBytes((int) array_sum(array_column($mediaScan['files'], 'bytes'))),
                    ])) ?></p>

                    <?php if ($mediaScan['files']): ?>
                        <h4><?= e(admin_trans('utilities_scan_media_files')) ?></h4>
                        <ul>
                            <?php foreach ($mediaScan['files'] as $file): ?>
                                <li>
                                    <code><?= e($file['path']) ?></code>
                                    <span class="text-muted"><?= e($humanBytes((int) $file['bytes'])) ?></span>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>

                    <?php if ($mediaScan['rows']): ?>
                        <h4><?= e(admin_trans('utilities_scan_media_rows')) ?></h4>
                        <ul>
                            <?php foreach ($mediaScan['rows'] as $row): ?>
                                <li>
                                    <code><?= e($row['base_path']) ?></code>
                                    <span class="text-muted"><?= e($row['original_name']) ?></span>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>

                    <form method="post" class="form-actions js-confirm-form"
                          data-confirm-title="<?= e(admin_trans('utilities_scan_media')) ?>"
                          data-confirm="<?= e(admin_trans('utilities_scan_media_confirm')) ?>">
                        <?= csrf_field() ?>
                        <input type="hidden" name="utility_action" value="clean_media">
                        <button type="submit" class="btn btn-delete">
                            <?= icon('trash', 16) ?><?= e(admin_trans('utilities_scan_media_clean_button', [
                                'count' => count($mediaScan['files']) + count($mediaScan['rows']),
                            ])) ?>
                        </button>
                    </form>
                <?php endif; ?>
            <?php endif; ?>
        </div>
    </div>
</div>

<div id="scan-links" class="modal-backdrop" role="dialog" aria-modal="true" aria-labelledby="scan-links-title"<?= $linkScan !== null ? ' style="display:flex"' : ' hidden' ?>>
    <div class="modal modal-lg" tabindex="-1">
        <div class="modal-header">
            <h3 id="scan-links-title"><?= e(admin_trans('utilities_scan_links')) ?></h3>
            <button type="button" class="close-modal" aria-label="<?= e(admin_trans('common_close')) ?>">&times;</button>
        </div>

        <div class="modal-body">
            <?php if ($linkScan !== null): ?>
                <?php if (!$linkScan): ?>
                    <p class="text-muted"><?= e(admin_trans('utilities_scan_links_clean')) ?></p>
                <?php else: ?>
                    <p><?= e(admin_trans('utilities_scan_links_summary', ['count' => count($linkScan)])) ?></p>

                    <table class="admin-table">
                        <thead>
                            <tr>
                                <th><?= e(admin_trans('content_title')) ?></th>
                                <th><?= e(admin_trans('utilities_scan_links_field')) ?></th>
                                <th><?= e(admin_trans('utilities_scan_links_target')) ?></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($linkScan as $finding): ?>
                                <?php $findingLocale = (string) ($finding['locale'] ?? ''); ?>
                                <tr>
                                    <td>
                                        <a href="<?= e(url('admin/content/edit') . '?id=' . (int) $finding['id'] . '&type=' . urlencode((string) $finding['type']) . ($findingLocale !== '' ? '&locale=' . urlencode($findingLocale) : '')) ?>">
                                            <?= e($finding['title']) ?>
                                            <?php if ($findingLocale !== ''): ?>
                                                <span class="badge"><?= e(locale_label($findingLocale)) ?></span>
                                            <?php endif; ?>
                                        </a>
                                    </td>
                                    <td><code><?= e($finding['field']) ?></code></td>
                                    <td><code><?= e($finding['href']) ?></code></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                <?php endif; ?>
            <?php endif; ?>
        </div>
    </div>
</div>

<script nonce="<?= e(csp_nonce()) ?>">
const utilityForms = document.querySelectorAll('form[data-utilities-form]');

const confirmations = <?= json_encode([
    'clear_cache'        => admin_trans('utilities_clear_cache_confirm'),
    'reset_analytics'    => admin_trans('utilities_confirm_reset_analytics'),
    'clear_trash'        => admin_trans('utilities_confirm_clear_trash'),
    'warm_cache'         => admin_trans('utilities_confirm_warm_cache'),
    'export_static'      => admin_trans('utilities_confirm_export_static'),
    'export_backup'      => admin_trans('utilities_confirm_backup'),
    'regenerate_sitemap' => admin_trans('utilities_sitemap_confirm'),
    'publish_due'        => admin_trans('utilities_confirm_publish_due'),
    'run_migrations'     => admin_trans('utilities_confirm_migrations'),
    'search_reindex'     => admin_trans('utilities_search_reindex_confirm'),
], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;

// Attach click handlers to buttons
utilityForms.forEach(form => {
    const actionInput = form.querySelector('input[name="utility_action"]');

    if (!actionInput) return;

    form.querySelectorAll('button[data-action]').forEach(btn => {
        btn.addEventListener('click', async (e) => {
            const action = btn.dataset.action;

            e.preventDefault();

            const ok = await confirmModal({
                title: window.adminTranslations?.common_confirm_action || 'Confirm action',
                message: confirmations[action] || window.adminTranslations?.common_are_you_sure || 'Are you sure?'
            });

            if (ok) {
                actionInput.value = action;
                form.submit();
            }
        });
    });
});

/* The dialogs on this page. The package ones are opened by a button; the scan
   ones are rendered open by the request that ran them, so they only need the
   close wiring. The shared dialog helper owns focus, Escape and focus return. */
(() => {
    const wireDialog = backdrop => {
        if (!backdrop) return;

        // Clicking the backdrop (but not the dialog) closes it.
        backdrop.addEventListener('click', event => {
            if (event.target === backdrop) closeDialog(backdrop);
        });

        backdrop.querySelectorAll('.close-modal').forEach(button => {
            button.addEventListener('click', () => closeDialog(backdrop));
        });
    };

    document.querySelectorAll('[data-modal]').forEach(opener => {
        const backdrop = document.getElementById(opener.dataset.modal);
        if (!backdrop) return;

        opener.addEventListener('click', (event) => openDialog(backdrop, event.currentTarget));
        wireDialog(backdrop);
    });

    wireDialog(document.getElementById('scan-media'));
    wireDialog(document.getElementById('scan-links'));

    /* Chosen files replace the demo rather than adding to it, and that has to
       be visible before the preview says which one it read. */
    const fileInput = document.getElementById('package-files');
    const sourceLine = document.getElementById('package-import-source');

    if (fileInput && sourceLine) {
        const paintSource = () => {
            const count = fileInput.files.length;
            const text = count ? sourceLine.dataset.files : sourceLine.dataset.demo;

            sourceLine.textContent = text.replace(':count', String(count));
            sourceLine.hidden = false;
        };

        fileInput.addEventListener('change', paintSource);
        paintSource();
    }
})();
</script>

<?php
$content = ob_get_clean();

ob_start();
?>
<h3><?= e(admin_trans('nav_utilities')) ?></h3>
<p><?= e(admin_trans('utilities_help')) ?></p>
<ul>
    <li><?= e(admin_trans('utilities_help_cache')) ?></li>
    <li><?= e(admin_trans('utilities_help_migrations')) ?></li>
    <li><?= e(admin_trans('utilities_help_backups')) ?></li>
    <li><?= e(admin_trans('utilities_help_restore')) ?></li>
</ul>
<?php
$pageHelp = ob_get_clean();
$docsLink = ['tab' => 'reference', 'section' => 'maintenance'];


include CMS_PATH . '/admin/partials/layout.php';
