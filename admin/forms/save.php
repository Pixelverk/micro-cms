<?php
declare(strict_types=1);

require_capability('forms.manage');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit(admin_trans('error_method'));
}

$originalSlug = trim((string) ($_POST['original_slug'] ?? ''));
$isEdit       = $originalSlug !== '';
$existing     = $isEdit ? form_definition($originalSlug) : null;

if ($isEdit && $existing === null) {
    redirect_with_toast('forms', 'error', admin_trans('forms_manage_error_not_found'));
}

$fail = static function (string $field, string $key) use ($originalSlug): void {
    admin_form_fail(
        [$field => admin_trans($key)],
        $_POST,
        'forms/edit',
        $originalSlug !== '' ? ['slug' => $originalSlug] : []
    );
};

$label = trim((string) ($_POST['label'] ?? ''));

if ($label === '') {
    $fail('label', 'forms_manage_error_label');
}

if ($isEdit) {
    $slug = $originalSlug;
} else {
    $slugInput = trim((string) ($_POST['slug'] ?? ''));
    $slug      = form_slug_from_label($slugInput !== '' ? $slugInput : $label);

    if ($slug === '' || !validate_slug($slug)) {
        $fail('slug', 'forms_manage_error_slug_required');
    }

    if (form_definition($slug) !== null) {
        $fail('slug', 'forms_manage_error_slug_taken');
    }
}

$notifications = trim((string) ($_POST['notification_emails'] ?? ''));

if ($notifications !== '' && !validate_email_list($notifications)) {
    $fail('notification_emails', 'forms_manage_error_notifications');
}

$autoReplyEnabled = !empty($_POST['auto_reply_enabled']);
$autoReplySubject = trim((string) ($_POST['auto_reply_subject'] ?? ''));
$autoReplyBody    = trim((string) ($_POST['auto_reply_body'] ?? ''));

if ($autoReplyEnabled && (
    $autoReplySubject === ''
    || $autoReplyBody === ''
    || strpbrk($autoReplySubject, "\r\n") !== false
)) {
    $fail('auto_reply', 'forms_manage_error_auto_reply');
}

$postedFields = $_POST['fields'] ?? [];

if (!is_array($postedFields)) {
    $postedFields = [];
}

$fields = [];
$taken  = [];

foreach ($postedFields as $row) {
    if (!is_array($row)) {
        continue;
    }

    $name        = trim((string) ($row['name'] ?? ''));
    $fieldLabel  = trim((string) ($row['label'] ?? ''));
    $type        = (string) ($row['type'] ?? 'text');
    $help        = trim((string) ($row['help'] ?? ''));
    $optionsText = (string) ($row['options'] ?? '');

    // An untouched row added in the editor is not a field yet.
    if ($name === '' && $fieldLabel === '' && $help === '' && trim($optionsText) === '') {
        continue;
    }

    if ($fieldLabel === '') {
        $fail('fields', 'forms_manage_error_field_label');
    }

    if (!in_array($type, form_submission_field_types(), true)) {
        $fail('fields', 'forms_manage_error_field_type');
    }

    if ($name === '') {
        $name = form_unique_identifier($fieldLabel, $taken, 'field', form_reserved_field_names());
    }

    if (isset($taken[$name])) {
        $fail('fields', 'forms_manage_error_invalid');
    }

    $rules = [
        'type'     => $type,
        'label'    => $fieldLabel,
        'required' => !empty($row['required']),
    ];

    if ($help !== '') {
        $rules['help'] = $help;
    }

    if (in_array($type, ['select', 'radio'], true)) {
        $options = form_field_options_from_text($optionsText);

        if ($options === []) {
            $fail('fields', 'forms_manage_error_field_options');
        }

        $rules['options'] = $options;
    }

    // The editor does not expose max today, but keeps a value that came with
    // an imported or older definition.
    if (isset($row['max'])) {
        $max = trim((string) $row['max']);

        if ($max !== '' && ctype_digit($max) && (int) $max > 0) {
            $rules['max'] = (int) $max;
        }
    }

    $fields[$name] = $rules;
    $taken[$name]   = true;
}

if ($fields === []) {
    $fail('fields', 'forms_manage_error_no_fields');
}

$storeSubmission      = !empty($_POST['store_submission']);
$notificationsEnabled = !empty($_POST['notifications_enabled']);
$definition = [
    'label'                 => $label,
    'fields'                => $fields,
    'notification_emails'   => $notifications,
    'notifications_enabled' => $notificationsEnabled,
    'store_submission'      => $storeSubmission,
    'auto_reply_enabled'    => $autoReplyEnabled,
    'auto_reply_subject'    => $autoReplySubject,
    'auto_reply_body'       => $autoReplyBody,
];

if (form_definition_problems($slug, $definition) !== []) {
    $fail('form', 'forms_manage_error_invalid');
}

$now = time();
$pdo = db();

if ($isEdit) {
    $pdo->prepare("
        UPDATE form_definitions
        SET label = :label,
            fields = :fields,
            notification_emails = :notification_emails,
            notifications_enabled = :notifications_enabled,
            store_submission = :store_submission,
            auto_reply_enabled = :auto_reply_enabled,
            auto_reply_subject = :auto_reply_subject,
            auto_reply_body = :auto_reply_body,
            updated_at = :updated_at
        WHERE slug = :slug
    ")->execute([
        'label'                 => $label,
        'fields'                => json_encode($fields, JSON_THROW_ON_ERROR),
        'notification_emails'   => $notifications !== '' ? $notifications : null,
        'notifications_enabled' => $notificationsEnabled ? 1 : 0,
        'store_submission'      => $storeSubmission ? 1 : 0,
        'auto_reply_enabled'    => $autoReplyEnabled ? 1 : 0,
        'auto_reply_subject'    => $autoReplySubject,
        'auto_reply_body'       => $autoReplyBody,
        'updated_at'            => $now,
        'slug'                  => $slug,
    ]);
} else {
    $pdo->prepare("
        INSERT INTO form_definitions
            (slug, label, fields, notification_emails, notifications_enabled, store_submission,
             auto_reply_enabled, auto_reply_subject, auto_reply_body, created_at, updated_at)
        VALUES
            (:slug, :label, :fields, :notification_emails, :notifications_enabled, :store_submission,
             :auto_reply_enabled, :auto_reply_subject, :auto_reply_body, :created_at, :updated_at)
    ")->execute([
        'slug'                  => $slug,
        'label'                 => $label,
        'fields'                => json_encode($fields, JSON_THROW_ON_ERROR),
        'notification_emails'   => $notifications !== '' ? $notifications : null,
        'notifications_enabled' => $notificationsEnabled ? 1 : 0,
        'store_submission'      => $storeSubmission ? 1 : 0,
        'auto_reply_enabled'    => $autoReplyEnabled ? 1 : 0,
        'auto_reply_subject'    => $autoReplySubject,
        'auto_reply_body'       => $autoReplyBody,
        'created_at'            => $now,
        'updated_at'            => $now,
    ]);
}

log_activity($isEdit ? 'form.updated' : 'form.created', 'form', null, $label, ['slug' => $slug]);
invalidate_cache();

redirect_with_toast(
    'forms/edit',
    'success',
    admin_trans('forms_manage_saved', ['name' => $label]),
    ['slug' => $slug]
);
