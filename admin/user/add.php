<?php

$pageTitle = admin_trans('user_add_title');

$formState  = admin_form_state_from_request();
$formErrors = $formState['errors'];
$postedUser = $formState['values'];

$newUser = [
    'username'   => (string) ($postedUser['username'] ?? ''),
    'role'       => (string) ($postedUser['role'] ?? 'author'),
    'first_name' => (string) ($postedUser['first_name'] ?? ''),
    'last_name'  => (string) ($postedUser['last_name'] ?? ''),
    'email'      => (string) ($postedUser['email'] ?? ''),
];

$usernameError = (string) ($formErrors['username'] ?? '');
$roleError = (string) ($formErrors['role'] ?? '');
$emailError = (string) ($formErrors['email'] ?? '');
$passwordError = (string) ($formErrors['password'] ?? '');
$passwordConfirmError = (string) ($formErrors['password_confirm'] ?? '');

ob_start();
?>

<div class="page-header">
    <div class="page-title">
        <p><?= e(admin_trans('user_intro')) ?></p>
    </div>
    <div class="page-actions">
        <button type="submit" form="create-user"><?= e(admin_trans('user_create')) ?></button>
    </div>
</div>

<?php include CMS_PATH . '/admin/partials/form-errors.php'; ?>

<form id="create-user" method="post" action="<?= url('admin/user/save') ?>">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="create">

    <fieldset class="settings-group">
        <legend>
            <?= icon('profile-circle', 18) ?>
            <?= e(admin_trans('user_details')) ?>
        </legend>

        <div class="field-grid card">
            <div class="field">
                <label class="field-label" for="new-user-username"><?= e(admin_trans('user_username')) ?></label>
                <input class="field-input<?= $usernameError !== '' ? ' invalid' : '' ?>" type="text" id="new-user-username" name="username" required autocomplete="off" placeholder="<?= e(admin_trans('user_username_placeholder')) ?>" value="<?= e($newUser['username']) ?>"<?= $usernameError !== '' ? ' aria-invalid="true"' : '' ?>>
                <?php if ($usernameError !== ''): ?>
                    <p class="field-error"><?= e($usernameError) ?></p>
                <?php endif; ?>
            </div>

            <div class="field">
                <label class="field-label" for="new-user-role"><?= e(admin_trans('user_role')) ?></label>
                <select class="field-input<?= $roleError !== '' ? ' invalid' : '' ?>" id="new-user-role" name="role"<?= $roleError !== '' ? ' aria-invalid="true"' : '' ?>>
                    <?php foreach (admin_roles() as $roleCode): ?>
                        <option value="<?= e($roleCode) ?>" <?= $roleCode === $newUser['role'] ? 'selected' : '' ?>>
                            <?= e(admin_role_label($roleCode)) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <small><?= e(admin_trans('user_help_role')) ?></small>
                <?php if ($roleError !== ''): ?>
                    <p class="field-error"><?= e($roleError) ?></p>
                <?php endif; ?>
            </div>

            <div class="field">
                <label class="field-label" for="new-user-first-name"><?= e(admin_trans('user_first_name')) ?></label>
                <input class="field-input" type="text" id="new-user-first-name" name="first_name" placeholder="<?= e(admin_trans('common_optional')) ?>" value="<?= e($newUser['first_name']) ?>">
            </div>

            <div class="field">
                <label class="field-label" for="new-user-last-name"><?= e(admin_trans('user_last_name')) ?></label>
                <input class="field-input" type="text" id="new-user-last-name" name="last_name" placeholder="<?= e(admin_trans('common_optional')) ?>" value="<?= e($newUser['last_name']) ?>">
            </div>

            <div class="field">
                <label class="field-label" for="new-user-email"><?= e(admin_trans('user_email')) ?></label>
                <input class="field-input<?= $emailError !== '' ? ' invalid' : '' ?>" type="email" id="new-user-email" name="email" placeholder="<?= e(admin_trans('common_optional')) ?>" value="<?= e($newUser['email']) ?>"<?= $emailError !== '' ? ' aria-invalid="true"' : '' ?>>
                <?php if ($emailError !== ''): ?>
                    <p class="field-error"><?= e($emailError) ?></p>
                <?php endif; ?>
            </div>

        </div>
    </fieldset>

    <fieldset class="settings-group">
        <legend>
            <?= icon('settings', 18) ?>
            <?= e(admin_trans('user_password')) ?>
        </legend>

        <div class="field-grid card">
            <div class="field">
                <label class="field-label" for="new-user-password"><?= e(admin_trans('user_password')) ?></label>
                <input class="field-input<?= $passwordError !== '' ? ' invalid' : '' ?>" type="password" id="new-user-password" name="password" required placeholder="<?= e(admin_trans('user_password_placeholder')) ?>"<?= $passwordError !== '' ? ' aria-invalid="true"' : '' ?>>
                <?php if ($passwordError !== ''): ?>
                    <p class="field-error"><?= e($passwordError) ?></p>
                <?php endif; ?>
            </div>

            <div class="field">
                <label class="field-label" for="new-user-password-confirm"><?= e(admin_trans('user_confirm_password')) ?></label>
                <input class="field-input<?= $passwordConfirmError !== '' ? ' invalid' : '' ?>" type="password" id="new-user-password-confirm" name="password_confirm" required placeholder="<?= e(admin_trans('user_confirm_password_placeholder')) ?>"<?= $passwordConfirmError !== '' ? ' aria-invalid="true"' : '' ?>>
                <?php if ($passwordConfirmError !== ''): ?>
                    <p class="field-error"><?= e($passwordConfirmError) ?></p>
                <?php endif; ?>
            </div>
        </div>
    </fieldset>

</form>

<?php
$content = ob_get_clean();

ob_start();
?>
<h3><?= e(admin_trans('user_create')) ?></h3>
<p><?= e(admin_trans('user_help_form')) ?></p>
<p><?= e(admin_trans('user_help_role')) ?></p>
<?php
$pageHelp = ob_get_clean();
$docsLink = ['tab' => 'reference', 'section' => 'roles'];

include CMS_PATH . '/admin/partials/layout.php';
