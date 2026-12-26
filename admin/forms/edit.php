<?php
declare(strict_types=1);

$editing = isset($_GET['slug']) && is_string($_GET['slug']) && $_GET['slug'] !== '';
$slug    = $editing ? (string) $_GET['slug'] : '';

$form = $editing ? form_definition($slug) : null;

if ($editing && $form === null) {
    redirect_with_toast('forms', 'error', admin_trans('forms_manage_error_not_found'));
}

if ($form === null) {
    $form = [
        'label'                 => '',
        'fields'                => ['' => ['type' => 'text', 'label' => '', 'required' => false]],
        'notification_emails'   => '',
        'notifications_enabled' => true,
        'store_submission'      => true,
        'auto_reply_enabled'    => false,
        'auto_reply_subject'    => '',
        'auto_reply_body'       => '',
        'translations'          => [],
    ];
}

$formState    = admin_form_state_from_request();
$formErrors   = $formState['errors'];
$postedForm   = $formState['values'];
$postedFields = null;

if ($postedForm !== []) {
    $form['label']                 = (string) ($postedForm['label'] ?? '');
    $form['slug']                  = (string) ($postedForm['slug'] ?? $slug);
    $form['notification_emails']   = (string) ($postedForm['notification_emails'] ?? '');
    $form['notifications_enabled'] = !empty($postedForm['notifications_enabled']);
    $form['store_submission']      = !empty($postedForm['store_submission']);
    $form['auto_reply_enabled']    = !empty($postedForm['auto_reply_enabled']);
    $form['auto_reply_subject']    = (string) ($postedForm['auto_reply_subject'] ?? '');
    $form['auto_reply_body']       = (string) ($postedForm['auto_reply_body'] ?? '');
    $form['translations']          = is_array($postedForm['translations'] ?? null) ? $postedForm['translations'] : [];
    $postedFields                  = is_array($postedForm['fields'] ?? null) ? $postedForm['fields'] : [];
}

$formLocales         = site_locales();
$formDefaultLocale   = default_locale();
$formHasLanguageTabs = count($formLocales) > 1;
$formTranslations    = is_array($form['translations'] ?? null) ? $form['translations'] : [];

$pageTitle = $editing
    ? admin_trans('forms_manage_edit_title', ['name' => $form['label'] !== '' ? $form['label'] : $slug])
    : admin_trans('forms_manage_add_title');

$fieldTypeLabels = [];

foreach (form_submission_field_types() as $type) {
    $fieldTypeLabels[$type] = admin_trans('forms_field_type_' . $type);
}

$formFields = [];

if ($postedFields !== null) {
    foreach ($postedFields as $postedField) {
        if (!is_array($postedField)) {
            continue;
        }

        // The textarea is what the user typed into, not the parsed map; keep it
        // verbatim so an option problem does not erase the rest of the row.
        $postedField['options_text'] = (string) ($postedField['options'] ?? '');
        $formFields[] = [
            'name'  => (string) ($postedField['name'] ?? ''),
            'field' => $postedField,
        ];
    }
} else {
    foreach (($form['fields'] ?? []) as $fieldName => $field) {
        if (!is_array($field)) {
            continue;
        }

        $field['translations'] = [];

        foreach ($formLocales as $localeCode => $localeLabel) {
            if ($localeCode === $formDefaultLocale) {
                continue;
            }

            $translation = $formTranslations[$localeCode]['fields'][$fieldName] ?? null;
            $field['translations'][$localeCode] = is_array($translation) ? $translation : [];
        }

        $formFields[] = [
            'name'  => (string) $fieldName,
            'field' => $field,
        ];
    }
}

$newFormSlug = $editing ? $slug : (string) ($form['slug'] ?? '');
$formLabelError = (string) ($formErrors['label'] ?? '');
$formSlugError = (string) ($formErrors['slug'] ?? '');
$formNotificationsError = (string) ($formErrors['notification_emails'] ?? '');
$formAutoReplyError = (string) ($formErrors['auto_reply'] ?? '');
$formFieldsError = (string) ($formErrors['fields'] ?? '');
$contactEmail = (string) get_setting('contact_email', '');

$renderField = static function (int|string $index, string $name, array $field) use ($fieldTypeLabels, $formLocales, $formDefaultLocale): void {
    $type              = (string) ($field['type'] ?? 'text');
    $baseLabel         = (string) ($field['label'] ?? '');
    $baseHelp          = (string) ($field['help'] ?? '');
    $required          = !empty($field['required']);
    $options           = is_array($field['options'] ?? null) ? $field['options'] : [];
    $baseOptionsText   = array_key_exists('options_text', $field)
        ? (string) $field['options_text']
        : form_field_options_text($options);
    $max               = is_scalar($field['max'] ?? null) ? (string) $field['max'] : '';
    $optionsOpen       = in_array($type, ['select', 'radio'], true);
    $idPrefix          = 'form-field-' . (string) $index;
    $number            = is_numeric($index) ? (string) ((int) $index + 1) : '';
    $typeOptions       = $fieldTypeLabels;
    $fieldTranslations = is_array($field['translations'] ?? null) ? $field['translations'] : [];

    if (!isset($typeOptions[$type])) {
        $typeOptions[$type] = $type;
    }
    ?>
    <fieldset class="form-field" data-form-field>
        <legend><?= e(admin_trans('forms_manage_field_number', ['number' => $number])) ?></legend>

        <div class="field-grid">
            <div class="field">
                <label class="field-label" for="<?= e($idPrefix) ?>-type"><?= e(admin_trans('forms_manage_field_type')) ?></label>
                <select class="field-input" id="<?= e($idPrefix) ?>-type"
                        name="fields[<?= e((string) $index) ?>][type]" data-field-type>
                    <?php foreach ($typeOptions as $optionType => $optionLabel): ?>
                        <option value="<?= e((string) $optionType) ?>" <?= $optionType === $type ? 'selected' : '' ?>>
                            <?= e((string) $optionLabel) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="field field-check">
                <input type="checkbox" id="<?= e($idPrefix) ?>-required"
                       name="fields[<?= e((string) $index) ?>][required]" value="1" <?= $required ? 'checked' : '' ?>>
                <label class="field-label" for="<?= e($idPrefix) ?>-required"><?= e(admin_trans('forms_manage_field_required')) ?></label>
            </div>
        </div>

        <?php foreach ($formLocales as $localeCode => $localeLabel): ?>
            <?php
            $isDefault         = $localeCode === $formDefaultLocale;
            $translation       = is_array($fieldTranslations[$localeCode] ?? null) ? $fieldTranslations[$localeCode] : [];
            $fieldLabel        = $isDefault ? $baseLabel : (string) ($translation['label'] ?? '');
            $fieldHelp         = $isDefault ? $baseHelp : (string) ($translation['help'] ?? '');
            $translatedOptions = $translation['options'] ?? '';

            if ($isDefault) {
                $fieldOptionsText = $baseOptionsText;
            } elseif (is_array($translatedOptions)) {
                $fieldOptionsText = form_field_options_text($translatedOptions);
            } elseif (is_scalar($translatedOptions)) {
                $fieldOptionsText = (string) $translatedOptions;
            } else {
                $fieldOptionsText = '';
            }

            $localePrefix = $idPrefix . '-' . $localeCode;
            $namePrefix   = 'fields[' . (string) $index . ']' . ($isDefault ? '' : '[translations][' . $localeCode . ']');
            ?>
            <div class="form-field-language" data-language-panel="<?= e($localeCode) ?>">
                <div class="field-grid field-grid-3">
                    <div class="field field-span">
                        <label class="field-label" for="<?= e($localePrefix) ?>-label"><?= e(admin_trans('common_label')) ?></label>
                        <input class="field-input" type="text" id="<?= e($localePrefix) ?>-label"
                               name="<?= e($namePrefix) ?>[label]" value="<?= e($fieldLabel) ?>"<?= $isDefault ? ' required' : ' placeholder="' . e($baseLabel) . '"' ?> data-field-label>
                    </div>

                    <div class="field field-span">
                        <label class="field-label" for="<?= e($localePrefix) ?>-help"><?= e(admin_trans('forms_manage_field_help')) ?></label>
                        <input class="field-input" type="text" id="<?= e($localePrefix) ?>-help"
                               name="<?= e($namePrefix) ?>[help]" value="<?= e($fieldHelp) ?>"<?= $isDefault ? '' : ' placeholder="' . e($baseHelp) . '"' ?>>
                    </div>

                    <div class="field field-span" data-options-field<?= $isDefault ? ' data-options-base="1"' : '' ?><?= $optionsOpen ? '' : ' hidden' ?>>
                        <label class="field-label" for="<?= e($localePrefix) ?>-options"><?= e(admin_trans('forms_manage_field_options')) ?></label>
                        <textarea class="field-input" id="<?= e($localePrefix) ?>-options"
                                  name="<?= e($namePrefix) ?>[options]" rows="3"<?= $optionsOpen ? '' : ' disabled' ?><?= $isDefault && $optionsOpen ? ' required' : '' ?><?= $isDefault ? '' : ' placeholder="' . e($baseOptionsText) . '"' ?>><?= e($fieldOptionsText) ?></textarea>
                        <small><?= e(admin_trans('forms_manage_field_options_help')) ?></small>
                    </div>
                </div>
            </div>
        <?php endforeach; ?>

        <input type="hidden" name="fields[<?= e((string) $index) ?>][name]" value="<?= e($name) ?>">
        <input type="hidden" name="fields[<?= e((string) $index) ?>][max]" value="<?= e($max) ?>">

        <div class="actions-right">
            <button type="button" class="move-up" title="<?= e(admin_trans('editor_move_up')) ?>">
                <?= icon('arrow-up', 16) ?>
                <span class="off-screen"><?= e(admin_trans('editor_move_up')) ?></span>
            </button>
            <button type="button" class="move-down" title="<?= e(admin_trans('editor_move_down')) ?>">
                <?= icon('arrow-down', 16) ?>
                <span class="off-screen"><?= e(admin_trans('editor_move_down')) ?></span>
            </button>
            <button type="button" class="remove-btn" title="<?= e(admin_trans('forms_manage_remove_field')) ?>">
                <?= icon('trash', 16) ?>
                <span class="off-screen"><?= e(admin_trans('forms_manage_remove_field')) ?></span>
            </button>
        </div>
    </fieldset>
    <?php
};

ob_start();
?>

<div class="page-header">
    <div class="page-title">
        <p><?= e(admin_trans('forms_manage_edit_intro')) ?></p>
    </div>

    <div class="page-actions">
        <?php if ($editing && admin_can_open('messages')): ?>
            <a class="btn-secondary" href="<?= e(url('admin/messages') . '?form=' . urlencode($slug)) ?>">
                <?= icon('mail-in', 16) ?><?= e(admin_trans('forms_manage_view_submissions')) ?>
            </a>
        <?php endif; ?>
        <a href="<?= e(url('admin/forms')) ?>" class="btn-muted"><?= e(admin_trans('common_cancel')) ?></a>
        <button type="submit" form="form-editor"><?= e(admin_trans('common_save')) ?></button>
    </div>
</div>

<?php include CMS_PATH . '/admin/partials/form-errors.php'; ?>

<form id="form-editor" method="post" action="<?= e(url('admin/forms/save')) ?>"<?= $formHasLanguageTabs ? ' data-language-tabs data-language-storage-key="forms-language"' : '' ?>>
    <?= csrf_field() ?>

    <?php if ($editing): ?>
        <input type="hidden" name="original_slug" value="<?= e($slug) ?>">
    <?php endif; ?>

    <?php if ($formHasLanguageTabs): ?>
        <?php
        $languageTabs = [
            'locales' => $formLocales,
            'default' => $formDefaultLocale,
            'active'  => $formDefaultLocale,
            'id'      => 'form-language',
            'label'   => admin_trans('forms_manage_language'),
            'mode'    => 'tabs',
        ];
        include CMS_PATH . '/admin/partials/language-tabs.php';
        ?>
        <p class="field-note"><?= e(admin_trans('forms_manage_translations_help')) ?></p>
    <?php endif; ?>

    <fieldset class="settings-group">
        <legend>
            <?= icon('settings', 18) ?>
            <?= e(admin_trans('forms_manage_details')) ?>
        </legend>

        <div class="field-grid card">
            <div class="field">
                <?php foreach ($formLocales as $localeCode => $localeLabel): ?>
                    <?php
                    $isDefault   = $localeCode === $formDefaultLocale;
                    $translation = is_array($formTranslations[$localeCode] ?? null) ? $formTranslations[$localeCode] : [];
                    $formName    = $isDefault ? (string) $form['label'] : (string) ($translation['label'] ?? '');
                    $labelId     = $isDefault ? 'form-label' : 'form-label-' . $localeCode;
                    ?>
                    <div data-language-panel="<?= e($localeCode) ?>">
                        <label class="field-label" for="<?= e($labelId) ?>"><?= e(admin_trans('forms_manage_label')) ?></label>
                        <input class="field-input<?= $isDefault && $formLabelError !== '' ? ' invalid' : '' ?>" type="text" id="<?= e($labelId) ?>"
                               name="<?= $isDefault ? 'label' : 'translations[' . e($localeCode) . '][label]' ?>"
                               <?= $isDefault && $formLabelError !== '' ? 'aria-invalid="true"' : '' ?>
                               value="<?= e($formName) ?>"<?= $isDefault ? ' required' : ' placeholder="' . e((string) $form['label']) . '"' ?>>
                        <?php if ($isDefault && $formLabelError !== ''): ?>
                            <p class="field-error"><?= e($formLabelError) ?></p>
                        <?php endif; ?>
                    </div>
                <?php endforeach; ?>
            </div>

            <div class="field">
                <label class="field-label" for="form-slug"><?= e(admin_trans('forms_manage_key')) ?></label>
                <?php if ($editing): ?>
                    <input class="field-input" type="text" id="form-slug" value="<?= e($slug) ?>" readonly>
                <?php else: ?>
                    <input class="field-input<?= $formSlugError !== '' ? ' invalid' : '' ?>" type="text" id="form-slug" name="slug"
                           <?= $formSlugError !== '' ? 'aria-invalid="true"' : '' ?>
                           value="<?= e($newFormSlug) ?>"<?= $newFormSlug === '' ? ' data-auto="1"' : '' ?>>
                <?php endif; ?>
                <small><?= e(admin_trans('forms_manage_key_help')) ?></small>
                <?php if ($formSlugError !== ''): ?>
                    <p class="field-error"><?= e($formSlugError) ?></p>
                <?php endif; ?>
            </div>

            <div class="field field-span">
                <label class="field-label" for="form-notifications"><?= e(admin_trans('forms_manage_notifications')) ?></label>
                <input class="field-input<?= $formNotificationsError !== '' ? ' invalid' : '' ?>" type="text" id="form-notifications" name="notification_emails"
                       <?= $formNotificationsError !== '' ? 'aria-invalid="true"' : '' ?>
                       value="<?= e((string) $form['notification_emails']) ?>" placeholder="<?= e($contactEmail) ?>">
                <small><?= e(admin_trans('forms_manage_notifications_help')) ?></small>
                <?php if ($formNotificationsError !== ''): ?>
                    <p class="field-error"><?= e($formNotificationsError) ?></p>
                <?php endif; ?>
            </div>

            <div class="field field-check">
                <input type="checkbox" id="form-notify" name="notifications_enabled" value="1"
                    <?= !empty($form['notifications_enabled']) ? 'checked' : '' ?>>
                <label class="field-label" for="form-notify"><?= e(admin_trans('forms_manage_email_notifications')) ?></label>
                <small><?= e(admin_trans('forms_manage_email_notifications_help')) ?></small>
            </div>

            <div class="field field-check">
                <input type="checkbox" id="form-store" name="store_submission" value="1"
                    <?= !empty($form['store_submission']) ? 'checked' : '' ?>>
                <label class="field-label" for="form-store"><?= e(admin_trans('forms_manage_store')) ?></label>
                <small><?= e(admin_trans('forms_manage_store_help')) ?></small>
            </div>

            <div class="field field-check">
                <input type="checkbox" id="form-auto-reply" name="auto_reply_enabled" value="1"
                    <?= !empty($form['auto_reply_enabled']) ? 'checked' : '' ?>>
                <label class="field-label" for="form-auto-reply"><?= e(admin_trans('forms_manage_auto_reply_enabled')) ?></label>
                <small><?= e(admin_trans('forms_manage_auto_reply_enabled_help')) ?></small>
            </div>

            <div class="field field-span">
                <?php foreach ($formLocales as $localeCode => $localeLabel): ?>
                    <?php
                    $isDefault   = $localeCode === $formDefaultLocale;
                    $translation = is_array($formTranslations[$localeCode] ?? null) ? $formTranslations[$localeCode] : [];
                    $subject     = $isDefault
                        ? (string) ($form['auto_reply_subject'] ?? '')
                        : (string) ($translation['auto_reply_subject'] ?? '');
                    $subjectId   = $isDefault ? 'form-auto-reply-subject' : 'form-auto-reply-subject-' . $localeCode;
                    ?>
                    <div data-language-panel="<?= e($localeCode) ?>">
                        <label class="field-label" for="<?= e($subjectId) ?>"><?= e(admin_trans('forms_manage_auto_reply_subject')) ?></label>
                        <input class="field-input" type="text" id="<?= e($subjectId) ?>"
                               name="<?= $isDefault ? 'auto_reply_subject' : 'translations[' . e($localeCode) . '][auto_reply_subject]' ?>"
                               value="<?= e($subject) ?>"<?= $isDefault ? '' : ' placeholder="' . e((string) ($form['auto_reply_subject'] ?? '')) . '"' ?>>
                    </div>
                <?php endforeach; ?>
            </div>

            <div class="field field-span">
                <?php foreach ($formLocales as $localeCode => $localeLabel): ?>
                    <?php
                    $isDefault   = $localeCode === $formDefaultLocale;
                    $translation = is_array($formTranslations[$localeCode] ?? null) ? $formTranslations[$localeCode] : [];
                    $body        = $isDefault
                        ? (string) ($form['auto_reply_body'] ?? '')
                        : (string) ($translation['auto_reply_body'] ?? '');
                    $bodyId      = $isDefault ? 'form-auto-reply-body' : 'form-auto-reply-body-' . $localeCode;
                    ?>
                    <div data-language-panel="<?= e($localeCode) ?>">
                        <label class="field-label" for="<?= e($bodyId) ?>"><?= e(admin_trans('forms_manage_auto_reply_body')) ?></label>
                        <textarea class="field-input" id="<?= e($bodyId) ?>"
                                  name="<?= $isDefault ? 'auto_reply_body' : 'translations[' . e($localeCode) . '][auto_reply_body]' ?>"
                                  rows="4"<?= $isDefault ? '' : ' placeholder="' . e((string) ($form['auto_reply_body'] ?? '')) . '"' ?>><?= e($body) ?></textarea>
                    </div>
                <?php endforeach; ?>
                <small><?= e(admin_trans('forms_manage_auto_reply_help')) ?></small>
                <?php if ($formAutoReplyError !== ''): ?>
                    <p class="field-error"><?= e($formAutoReplyError) ?></p>
                <?php endif; ?>
            </div>
        </div>
    </fieldset>

    <fieldset class="settings-group">
        <legend>
            <?= icon('menu', 18) ?>
            <?= e(admin_trans('forms_manage_fields')) ?>
        </legend>

        <p class="field-note"><?= e(admin_trans('forms_manage_fields_help')) ?></p>
        <?php if ($formFieldsError !== ''): ?>
            <p class="field-error"><?= e($formFieldsError) ?></p>
        <?php endif; ?>

        <div id="form-fields">
            <?php $fieldIndex = 0; ?>
            <?php foreach ($formFields as $formField): ?>
                <?php $renderField($fieldIndex, (string) $formField['name'], $formField['field']); ?>
                <?php $fieldIndex++; ?>
            <?php endforeach; ?>
        </div>

        <button type="button" class="btn-secondary" id="add-form-field">
            <?= icon('plus', 16) ?><?= e(admin_trans('forms_manage_add_field')) ?>
        </button>
    </fieldset>
</form>

<template id="form-field-template">
    <?php $renderField('__INDEX__', '', []); ?>
</template>

<?php
$pageScripts[] = ['src' => 'admin/assets/form-editor.js'];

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
