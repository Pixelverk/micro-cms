<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Form definitions
|--------------------------------------------------------------------------
|
| Forms are site data: their labels and ordered fields live in the
| form_definitions table. A fresh install copies theme/theme.php's form_types
| into that table as seed data; runtime code reads only the database.
|
| A definition keeps the shape validation, the form inbox and the theme's form
| partial already use:
|
|   [
|       'label' => 'Contact',
|       'fields' => [
|           'name' => ['type' => 'text', 'label' => 'Your name', 'required' => true],
|       ],
|       'notification_emails' => '',
|       'notifications_enabled' => true,
|       'store_submission' => true,
|       'auto_reply_enabled' => false,
|       'auto_reply_subject' => '',
|       'auto_reply_body' => '',
|       'translations' => [
|           'sv' => [
|               'label' => 'Kontakt',
|               'auto_reply_subject' => 'Tack för ditt meddelande',
|               'auto_reply_body' => 'Vi återkommer snart.',
|               'fields' => [
|                   'name' => ['label' => 'Ditt namn', 'help' => '', 'options' => ['one' => 'Ett']],
|               ],
|           ],
|       ],
|   ]
|
*/

/**
 * Every saved form definition, keyed by slug.
 *
 * @return array<string, array{label: string, fields: array<string, mixed>, translations: array<string, mixed>, notification_emails: string, notifications_enabled: bool, store_submission: bool, auto_reply_enabled: bool, auto_reply_subject: string, auto_reply_body: string}>
 */
function form_definition_map(): array
{
    $rows = db()->query(
        'SELECT slug, label, fields, translations, notification_emails, notifications_enabled, store_submission,
                auto_reply_enabled, auto_reply_subject, auto_reply_body
         FROM form_definitions
         ORDER BY created_at ASC, slug ASC'
    )->fetchAll();

    $definitions = [];

    foreach ($rows as $row) {
        $slug = (string) ($row['slug'] ?? '');

        if ($slug === '') {
            continue;
        }

        $fields       = json_decode((string) ($row['fields'] ?? ''), true);
        $translations = json_decode((string) ($row['translations'] ?? ''), true);

        $definitions[$slug] = [
            'label'                 => (string) ($row['label'] ?? ''),
            'fields'                => is_array($fields) ? $fields : [],
            'translations'          => is_array($translations) ? $translations : [],
            'notification_emails'   => (string) ($row['notification_emails'] ?? ''),
            'notifications_enabled' => (bool) ($row['notifications_enabled'] ?? true),
            'store_submission'      => (bool) ($row['store_submission'] ?? true),
            'auto_reply_enabled'    => (bool) ($row['auto_reply_enabled'] ?? false),
            'auto_reply_subject'    => (string) ($row['auto_reply_subject'] ?? ''),
            'auto_reply_body'       => (string) ($row['auto_reply_body'] ?? ''),
        ];
    }

    return $definitions;
}

/**
 * One saved form definition, or null for an unknown slug.
 *
 * @return array{label: string, fields: array<string, mixed>, translations: array<string, mixed>, notification_emails: string, notifications_enabled: bool, store_submission: bool, auto_reply_enabled: bool, auto_reply_subject: string, auto_reply_body: string}|null
 */
function form_definition(string $slug): ?array
{
    if ($slug === '') {
        return null;
    }

    return form_definition_map()[$slug] ?? null;
}

/**
 * A form definition's translations for one locale.
 *
 * The default language has no separate translation map; its values live in the
 * base definition.
 *
 * @param array<string, mixed> $definition
 * @return array<string, mixed>
 */
function form_definition_locale_translations(array $definition, ?string $locale = null): array
{
    $locale = $locale ?? current_locale();

    if ($locale === default_locale()) {
        return [];
    }

    $translations = $definition['translations'][$locale] ?? null;

    return is_array($translations) ? $translations : [];
}

/**
 * A form definition with its strings replaced by a locale's translations.
 *
 * Missing or blank translations fall back to the default-language value. The
 * original translations map stays on the returned definition so editors and
 * packages can keep writing it.
 *
 * @param array<string, mixed> $definition
 * @return array<string, mixed>
 */
function form_definition_localized(array $definition, ?string $locale = null): array
{
    $translations = form_definition_locale_translations($definition, $locale);

    if ($translations === []) {
        return $definition;
    }

    $label = $translations['label'] ?? '';

    if (is_scalar($label) && trim((string) $label) !== '') {
        $definition['label'] = trim((string) $label);
    }

    foreach (['auto_reply_subject', 'auto_reply_body'] as $key) {
        $value = $translations[$key] ?? '';

        if (is_scalar($value) && trim((string) $value) !== '') {
            $definition[$key] = trim((string) $value);
        }
    }

    $fieldTranslations = is_array($translations['fields'] ?? null) ? $translations['fields'] : [];

    foreach ($definition['fields'] as $name => &$field) {
        if (!is_array($field)) {
            continue;
        }

        $translation = $fieldTranslations[(string) $name] ?? null;

        if (!is_array($translation)) {
            continue;
        }

        foreach (['label', 'help'] as $key) {
            $value = $translation[$key] ?? '';

            if (is_scalar($value) && trim((string) $value) !== '') {
                $field[$key] = trim((string) $value);
            }
        }

        if (isset($field['options']) && is_array($field['options']) && is_array($translation['options'] ?? null)) {
            foreach ($field['options'] as $optionValue => $optionLabel) {
                $translatedLabel = $translation['options'][$optionValue] ?? null;

                if (is_scalar($translatedLabel) && trim((string) $translatedLabel) !== '') {
                    $field['options'][$optionValue] = trim((string) $translatedLabel);
                }
            }
        }
    }
    unset($field);

    return $definition;
}

/**
 * The form slugs and labels a theme component can offer in a Form selector.
 *
 * @return array<string, string>
 */
function form_type_options(): array
{
    $options = [];

    foreach (form_definition_map() as $slug => $definition) {
        $label = trim($definition['label']);

        $options[$slug] = $label !== '' ? $label : ucfirst(str_replace('_', ' ', $slug));
    }

    return $options;
}

/**
 * Field names the form pipeline reserves for its own hidden controls.
 *
 * @return list<string>
 */
function form_reserved_field_names(): array
{
    return ['company', 'form_type', 'page_id', 'redirect_url', '_form_token', '_token'];
}

/**
 * Turn a human label into an identifier using $separator. Used for field
 * names and form slugs; existing identifiers are never rewritten.
 */
function form_identifier_from_label(string $label, string $fallback = 'field', string $separator = '_'): string
{
    $label = trim($label);
    $ascii = $label;

    if (function_exists('iconv')) {
        $converted = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $label);

        if (is_string($converted) && $converted !== '') {
            $ascii = $converted;
        }
    }

    $key = strtolower($ascii);
    $key = preg_replace('/[^a-z0-9]+/', $separator, $key) ?? '';
    $key = trim($key, $separator);

    if ($key === '') {
        $key = $fallback;
    }

    if ($separator === '_' && !preg_match('/^[a-z]/', $key)) {
        $key = $fallback . '_' . $key;
    }

    return substr($key, 0, 60);
}

/**
 * An unused identifier for a new field or option. $taken is keyed by the
 * identifiers already in use; $reserved lists names that may never be used.
 *
 * @param array<string, mixed> $taken
 * @param list<string> $reserved
 */
function form_unique_identifier(
    string $label,
    array $taken = [],
    string $fallback = 'field',
    array $reserved = []
): string {
    $base = form_identifier_from_label($label, $fallback);
    $key  = $base;
    $next = 2;

    while (isset($taken[$key]) || in_array($key, $reserved, true)) {
        $suffix = '_' . $next;
        $key    = substr($base, 0, 60 - strlen($suffix)) . $suffix;
        $next++;
    }

    return $key;
}

/**
 * Turn a form label into a slug. An explicit slug is normalized the same way.
 */
function form_slug_from_label(string $label): string
{
    return form_identifier_from_label($label, 'form', '-');
}

/**
 * Display saved options as the editor's one-per-line "value: Label" text.
 *
 * @param array<string, mixed> $options
 */
function form_field_options_text(array $options): string
{
    $lines = [];

    foreach ($options as $value => $label) {
        $lines[] = (string) $value . ': ' . (string) $label;
    }

    return implode("\n", $lines);
}

/**
 * Parse one option per line. A line without a colon uses its text as the
 * label and generates a value; duplicate explicit values get a suffix.
 *
 * @return array<string, string>
 */
function form_field_options_from_text(string $text): array
{
    $options = [];
    $taken   = [];

    foreach (preg_split('/\R/u', $text) ?: [] as $line) {
        $line = trim($line);

        if ($line === '') {
            continue;
        }

        $colon = strpos($line, ':');

        if ($colon === false) {
            $value = '';
            $label = $line;
        } else {
            $value = trim(substr($line, 0, $colon));
            $label = trim(substr($line, $colon + 1));
        }

        if ($label === '') {
            continue;
        }

        if ($value === '') {
            $value = form_unique_identifier($label, $taken, 'option');
        } elseif (isset($taken[$value])) {
            $base = $value;
            $next = 2;

            while (isset($taken[$value])) {
                $value = $base . '_' . $next;
                $next++;
            }
        }

        $options[$value] = $label;
        $taken[$value]   = true;
    }

    return $options;
}

/**
 * Problems with one form definition, as readable messages. An empty list means
 * the definition can be saved and used.
 *
 * @param array<string, mixed> $definition
 * @return list<string>
 */
function form_definition_problems(string $slug, array $definition): array
{
    $problems = [];
    $label    = $definition['label'] ?? '';
    $fields   = $definition['fields'] ?? null;

    if (!validate_slug($slug)) {
        $problems[] = "the form slug '{$slug}' is invalid";
    }

    if (!is_string($label) || trim($label) === '') {
        $problems[] = "form '{$slug}' has no label";
    }

    if (!is_array($fields) || $fields === []) {
        $problems[] = "form '{$slug}' has no fields";
        $fields = [];
    }

    $knownTypes = form_submission_field_types();
    $reserved   = form_reserved_field_names();

    foreach ($fields as $name => $rules) {
        $name = (string) $name;

        if ($name === '' || strlen($name) > 64 || !preg_match('/^[a-z][a-z0-9_]*$/', $name)) {
            $problems[] = "form '{$slug}' has an invalid field name '{$name}'";
        }

        if (in_array($name, $reserved, true)) {
            $problems[] = "form '{$slug}' field '{$name}' is reserved";
        }

        if (!is_array($rules)) {
            $problems[] = "form '{$slug}' field '{$name}' is not a field definition";
            continue;
        }

        $type = (string) ($rules['type'] ?? '');

        if (!in_array($type, $knownTypes, true)) {
            $problems[] = "form '{$slug}' field '{$name}' uses an unknown type '{$type}'";
        }

        $fieldLabel = $rules['label'] ?? '';

        if (!is_string($fieldLabel) || trim($fieldLabel) === '') {
            $problems[] = "form '{$slug}' field '{$name}' has no label";
        }

        if (in_array($type, ['select', 'radio'], true)) {
            $options = $rules['options'] ?? null;

            if (!is_array($options) || $options === []) {
                $problems[] = "form '{$slug}' field '{$name}' has no options";
                continue;
            }

            foreach ($options as $value => $optionLabel) {
                if ((string) $value === '' || !is_string($optionLabel) || trim($optionLabel) === '') {
                    $problems[] = "form '{$slug}' field '{$name}' has an invalid option";
                    break;
                }
            }
        }
    }

    $translations = $definition['translations'] ?? null;

    if ($translations !== null && !is_array($translations)) {
        $problems[] = "form '{$slug}' has an invalid translations map";
        $translations = [];
    }

    foreach (is_array($translations) ? $translations : [] as $localeCode => $translation) {
        $localeCode = (string) $localeCode;

        if (!validate_language_code($localeCode)) {
            $problems[] = "form '{$slug}' has an invalid translation locale '{$localeCode}'";
            continue;
        }

        if (!is_array($translation)) {
            $problems[] = "form '{$slug}' translation '{$localeCode}' is not a translation";
            continue;
        }

        foreach (['label', 'auto_reply_subject', 'auto_reply_body'] as $key) {
            if (array_key_exists($key, $translation) && !is_string($translation[$key])) {
                $problems[] = "form '{$slug}' translation '{$localeCode}' has an invalid {$key}";
            }
        }

        $subject = $translation['auto_reply_subject'] ?? '';

        if (is_string($subject) && strpbrk($subject, "\r\n") !== false) {
            $problems[] = "form '{$slug}' translation '{$localeCode}' has an auto-reply subject with a line break";
        }

        $translatedFields = $translation['fields'] ?? null;

        if ($translatedFields !== null && !is_array($translatedFields)) {
            $problems[] = "form '{$slug}' translation '{$localeCode}' has invalid fields";
            continue;
        }

        foreach (is_array($translatedFields) ? $translatedFields : [] as $name => $fieldTranslation) {
            $name = (string) $name;

            if (!isset($fields[$name])) {
                $problems[] = "form '{$slug}' translation '{$localeCode}' names an unknown field '{$name}'";
                continue;
            }

            if (!is_array($fieldTranslation)) {
                $problems[] = "form '{$slug}' translation '{$localeCode}' field '{$name}' is not a translation";
                continue;
            }

            foreach (['label', 'help'] as $key) {
                if (array_key_exists($key, $fieldTranslation) && !is_string($fieldTranslation[$key])) {
                    $problems[] = "form '{$slug}' translation '{$localeCode}' field '{$name}' has an invalid {$key}";
                }
            }

            if (!array_key_exists('options', $fieldTranslation)) {
                continue;
            }

            $baseField = is_array($fields[$name] ?? null) ? $fields[$name] : [];
            $baseOptions = is_array($baseField['options'] ?? null) ? $baseField['options'] : [];
            $translatedOptions = $fieldTranslation['options'];

            if (!is_array($translatedOptions)) {
                $problems[] = "form '{$slug}' translation '{$localeCode}' field '{$name}' has invalid options";
                continue;
            }

            if ($translatedOptions !== []
                && !in_array((string) ($baseField['type'] ?? ''), ['select', 'radio'], true)
            ) {
                $problems[] = "form '{$slug}' translation '{$localeCode}' field '{$name}' has options for a field without options";
                continue;
            }

            foreach ($translatedOptions as $value => $optionLabel) {
                if (!array_key_exists($value, $baseOptions)) {
                    $problems[] = "form '{$slug}' translation '{$localeCode}' field '{$name}' has an unknown option '{$value}'";
                } elseif (!is_string($optionLabel) || trim($optionLabel) === '') {
                    $problems[] = "form '{$slug}' translation '{$localeCode}' field '{$name}' has an invalid option";
                }
            }
        }
    }

    $notification = $definition['notification_emails'] ?? '';

    if ($notification !== null && !is_string($notification)) {
        $problems[] = "form '{$slug}' has an invalid notification address list";
    } elseif (is_string($notification) && trim($notification) !== '' && !validate_email_list($notification)) {
        $problems[] = "form '{$slug}' has an invalid notification address list";
    }

    if (!empty($definition['auto_reply_enabled'])) {
        $autoReplySubject = $definition['auto_reply_subject'] ?? '';
        $autoReplyBody    = $definition['auto_reply_body'] ?? '';

        if (!is_string($autoReplySubject) || trim($autoReplySubject) === '') {
            $problems[] = "form '{$slug}' has no auto-reply subject";
        } elseif (strpbrk($autoReplySubject, "\r\n") !== false) {
            $problems[] = "form '{$slug}' has an auto-reply subject with a line break";
        }

        if (!is_string($autoReplyBody) || trim($autoReplyBody) === '') {
            $problems[] = "form '{$slug}' has no auto-reply message";
        }
    }

    return $problems;
}
