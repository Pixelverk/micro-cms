<?php if (empty($formErrors)) return; ?>
<div class="notice notice-error" role="alert">
    <p><strong><?= e(admin_trans('common_form_errors_title')) ?></strong></p>
    <?php foreach ($formErrors as $error): ?>
        <p><?= e((string) $error) ?></p>
    <?php endforeach; ?>
</div>
