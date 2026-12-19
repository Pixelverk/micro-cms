<?php
declare(strict_types=1);



/**
 * Translate a theme interface string.
 *
 * The current locale's theme/lang file wins, then the default locale's file,
 * then the key itself. ':name' placeholders are replaced longest-name first,
 * as admin_trans() does.
 */
function theme_trans(string $key, array $replace = []): string
{
    static $files = [];

    $load = static function (string $locale) use (&$files): array {
        if (!array_key_exists($locale, $files)) {
            $file = theme('lang/' . $locale . '.php');
            $texts = is_file($file) ? require $file : [];
            $files[$locale] = is_array($texts) ? $texts : [];
        }

        return $files[$locale];
    };

    $text = $load(current_locale())[$key] ?? $load(default_locale())[$key] ?? $key;

    $names = array_keys($replace);
    usort($names, static fn($a, $b): int => strlen((string) $b) <=> strlen((string) $a));

    foreach ($names as $name) {
        $text = str_replace(':' . $name, (string) $replace[$name], (string) $text);
    }

    return (string) $text;
}


/**
 * A theme string when the locale provides one, else the manifest label.
 */
function theme_label(string $key, string $fallback): string
{
    $text = theme_trans($key);

    return $text === $key ? $fallback : $text;
}


/**
 * The public label of a content type, with a theme-language override.
 */
function theme_content_type_label(string $type): string
{
    $config   = theme_config()['content_types'][$type] ?? [];
    $fallback = (string) ($config['label'] ?? ucfirst(str_replace('_', ' ', $type)));

    return theme_label('content_type_' . $type . '_label', $fallback);
}


/**
 * Public form field label, with a theme-language override.
 */
function theme_form_field_label(string $formType, string $field, string $fallback): string
{
    if ($formType === '' || $field === '') {
        return $fallback;
    }

    return theme_label('form_' . $formType . '_' . $field . '_label', $fallback);
}


/**
 * Public form option label, with a theme-language override.
 */
function theme_form_option_label(string $formType, string $field, string $option, string $fallback): string
{
    if ($formType === '' || $field === '') {
        return $fallback;
    }

    return theme_label('form_' . $formType . '_' . $field . '_' . $option . '_label', $fallback);
}


/**
 * The site logo: the Settings value, else the theme manifest, else nothing.
 */
function site_logo_url(): string
{
    $value = trim((string) get_setting('logo', ''));

    if ($value !== '') {
        return resolve_image_value($value);
    }

    $fallback = (string) (theme_config()['icons']['logo'] ?? '');

    return $fallback !== '' ? asset($fallback) : '';
}


/**
 * The favicon: the Settings value, else the theme manifest, else nothing.
 */
function site_favicon_url(): string
{
    $value = trim((string) get_setting('favicon', ''));

    if ($value !== '') {
        return resolve_image_value($value);
    }

    $fallback = (string) (theme_config()['icons']['favicon'] ?? '');

    return $fallback !== '' ? asset($fallback) : '';
}
