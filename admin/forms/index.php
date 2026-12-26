<?php
declare(strict_types=1);

$pageTitle = admin_trans('forms_manage_title');

$forms = form_definition_map();

$submissionCounts = [];

if ($forms) {
    $rows = db()->query('SELECT form_type, COUNT(*) AS total FROM form_submissions GROUP BY form_type')->fetchAll();

    foreach ($rows as $row) {
        $submissionCounts[(string) $row['form_type']] = (int) $row['total'];
    }
}

ob_start();
?>

<div class="page-header">
    <div class="page-title">
        <p><?= e(admin_trans('forms_manage_intro')) ?></p>
    </div>

    <div class="page-actions">
        <a href="<?= e(url('admin/forms/edit')) ?>" class="btn-primary">
            <?= icon('plus', 16) ?><?= e(admin_trans('forms_manage_new')) ?>
        </a>
    </div>
</div>

<?php if (!$forms): ?>
    <div class="empty-state">
        <span class="empty-state-icon" aria-hidden="true"><?= icon('mail-in', 24) ?></span>
        <p class="empty-state-title"><?= e(admin_trans('forms_manage_empty')) ?></p>
        <p><?= e(admin_trans('forms_manage_empty_help')) ?></p>
    </div>
<?php else: ?>
    <table class="content-table">
        <thead>
            <tr>
                <th><?= e(admin_trans('forms_manage_label')) ?></th>
                <th><?= e(admin_trans('forms_manage_key')) ?></th>
                <th><?= e(admin_trans('forms_manage_fields')) ?></th>
                <th><?= e(admin_trans('forms_manage_submissions')) ?></th>
                <th class="col-actions col-actions-icons"><?= e(admin_trans('common_actions')) ?></th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($forms as $slug => $definition): ?>
                <tr>
                    <td><?= e($definition['label']) ?></td>
                    <td><code><?= e($slug) ?></code></td>
                    <td><?= count($definition['fields']) ?></td>
                    <td>
                        <?php if (admin_can_open('messages')): ?>
                            <a class="inline-link" href="<?= e(url('admin/messages') . '?form=' . urlencode((string) $slug)) ?>"
                               aria-label="<?= e(admin_trans('forms_manage_submissions_for', ['name' => $definition['label']])) ?>">
                                <?= (int) ($submissionCounts[$slug] ?? 0) ?>
                            </a>
                        <?php else: ?>
                            <?= (int) ($submissionCounts[$slug] ?? 0) ?>
                        <?php endif; ?>
                    </td>
                    <td class="actions col-actions-icons">
                        <?php if (admin_can_open('messages')): ?>
                            <a href="<?= e(url('admin/messages') . '?form=' . urlencode((string) $slug)) ?>"
                               class="btn-small btn-icon"
                               title="<?= e(admin_trans('forms_manage_submissions')) ?>"
                               aria-label="<?= e(admin_trans('forms_manage_submissions')) ?>">
                                <?= icon('mail-in', 16) ?>
                            </a>
                        <?php endif; ?>

                        <a href="<?= e(url('admin/forms/edit') . '?slug=' . urlencode((string) $slug)) ?>"
                           class="btn-small btn-icon"
                           title="<?= e(admin_trans('common_edit')) ?>"
                           aria-label="<?= e(admin_trans('common_edit')) ?>">
                            <?= icon('edit', 16) ?>
                        </a>

                        <form method="post" action="<?= e(url('admin/forms/remove')) ?>"
                              class="js-confirm-form"
                              data-confirm-title="<?= e(admin_trans('common_delete')) ?>"
                              data-confirm="<?= e(admin_trans('forms_manage_delete_confirm', ['name' => $definition['label']])) ?>">
                            <?= csrf_field() ?>
                            <input type="hidden" name="slug" value="<?= e($slug) ?>">
                            <button type="submit" class="btn-small btn-icon btn-delete"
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

<?php
$content = ob_get_clean();

ob_start();
?>
<h3><?= e(admin_trans('forms_manage_title')) ?></h3>
<p><?= e(admin_trans('forms_manage_help')) ?></p>
<ul>
    <li><?= e(admin_trans('forms_manage_help_theme')) ?></li>
    <li><?= e(admin_trans('forms_manage_help_fields')) ?></li>
</ul>
<?php
$pageHelp = ob_get_clean();
$docsLink = ['tab' => 'reference', 'section' => 'form-submissions'];

include CMS_PATH . '/admin/partials/layout.php';
