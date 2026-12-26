<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Site locales
|--------------------------------------------------------------------------
|
| The ordered `locales` setting is the list of public languages. Its first
| entry is the default locale, which keeps the unprefixed URLs. A site that
| has never saved the setting has one locale: the legacy `site_language`.
| Everything that needs a locale reads these helpers instead of the setting.
*/

/**
 * The stored locale entries, in order, as code => label pairs.
 *
 * Falls back to the legacy site_language setting when no `locales` row exists
 * yet, so installs, the installer and the CLI keep working.
 *
 * @param array<string, mixed>|null $settings
 * @return list<array{code: string, label: string}>
 */
function locale_setting_entries(?array $settings = null): array
{
    $settings ??= load_settings();

    $entries = [];
    $stored  = $settings['locales'] ?? null;

    if (is_array($stored)) {
        foreach ($stored as $entry) {
            if (!is_array($entry)) {
                continue;
            }

            $code  = trim((string) ($entry['code'] ?? ''));
            $label = trim((string) ($entry['label'] ?? ''));

            $entries[] = ['code' => $code, 'label' => $label !== '' ? $label : $code];
        }
    }

    if ($entries !== []) {
        return $entries;
    }

    $legacy = trim((string) ($settings['site_language'] ?? ''));
    $legacy = $legacy !== '' ? $legacy : 'en';

    return [['code' => $legacy, 'label' => $legacy]];
}

/**
 * The enabled locales, in order, as code => label.
 *
 * @param array<string, mixed>|null $settings
 * @return array<string, string>
 */
function site_locales(?array $settings = null): array
{
    $locales = [];

    foreach (locale_setting_entries($settings) as $entry) {
        if ($entry['code'] !== '') {
            $locales[$entry['code']] = $entry['label'];
        }
    }

    if ($locales === []) {
        $legacy = trim((string) (($settings ?? load_settings())['site_language'] ?? ''));
        $legacy = $legacy !== '' ? $legacy : 'en';

        return [$legacy => $legacy];
    }

    return $locales;
}

/**
 * The default locale: the first enabled entry, falling back to the legacy
 * setting and then to English if the stored value is unusable.
 */
function default_locale(): string
{
    $entries = locale_setting_entries();
    $code    = (string) ($entries[0]['code'] ?? '');

    if ($code !== '' && validate_language_code($code)) {
        return $code;
    }

    $legacy = trim((string) get_setting('site_language', ''));

    return validate_language_code($legacy) ? $legacy : 'en';
}

/**
 * The locale for the current front request. The router sets the request state;
 * outside a locale URL this is the default.
 */
function current_locale(): string
{
    $current = $GLOBALS['cms_current_locale'] ?? '';

    return is_string($current) && $current !== '' ? $current : default_locale();
}

/**
 * Point the request at a locale. The front router calls this once per request.
 */
function locale_set_current(string $locale): void
{
    $GLOBALS['cms_current_locale'] = $locale;
}


/**
 * The text settings that can have a value per site language.
 *
 * @return list<string>
 */
function localized_site_text_setting_keys(): array
{
    return [
        'site_title',
        'site_description',
        'seo_title_suffix',
        'consent_banner_text',
        'consent_accept_label',
        'consent_decline_label',
        'consent_policy_label',
        'consent_policy_url',
        'consent_settings_label',
        'maintenance_message',
        'date_format',
    ];
}


/**
 * Every site setting that can have a value per site language.
 *
 * The default social image is included here but stored separately from the
 * text values, because media references do not travel in content packages.
 *
 * @return list<string>
 */
function localized_site_setting_keys(): array
{
    return array_merge(localized_site_text_setting_keys(), ['default_og_image']);
}


/**
 * A site setting in a locale, falling back to the shared value.
 *
 * The shared setting is the default language's value. A blank override does
 * not erase it; removing the override restores the shared value.
 */
function localized_setting(string $key, ?string $locale = null, mixed $default = null): mixed
{
    $settings = load_settings();
    $locale   = $locale ?? current_locale();

    if ($locale !== default_locale()) {
        $value = null;

        if ($key === 'default_og_image') {
            $images = is_array($settings['localized_default_og_images'] ?? null)
                ? $settings['localized_default_og_images']
                : [];
            $value = $images[$locale] ?? null;
        } elseif (in_array($key, localized_site_text_setting_keys(), true)) {
            $values = is_array($settings['localized_site_settings'][$locale] ?? null)
                ? $settings['localized_site_settings'][$locale]
                : [];
            $value = $values[$key] ?? null;
        }

        if (is_scalar($value) && trim((string) $value) !== '') {
            return $value;
        }
    }

    return array_key_exists($key, $settings) ? $settings[$key] : $default;
}

/**
 * Split a normalized front path into its locale and the remaining path.
 *
 * The default locale has no prefix, so its path is unchanged.
 *
 * @return array{path: string, locale: string}
 */
function locale_path_split(string $path): array
{
    $path   = trim($path, '/');
    $locale = default_locale();

    if ($path === '') {
        return ['path' => '', 'locale' => $locale];
    }

    $parts     = explode('/', $path, 2);
    $candidate = $parts[0];

    if ($candidate !== $locale && isset(site_locales()[$candidate])) {
        return ['path' => $parts[1] ?? '', 'locale' => $candidate];
    }

    return ['path' => $path, 'locale' => $locale];
}

/**
 * The display label for a locale code, or the code itself when unknown.
 */
function locale_label(string $code): string
{
    $locales = site_locales();

    return isset($locales[$code]) ? (string) $locales[$code] : $code;
}

/**
 * The home URL for a locale: the site root for the default, /<L>/ otherwise.
 */
function locale_home_url(?string $locale = null): string
{
    $locale ??= current_locale();

    return $locale === default_locale() ? url('') : url($locale);
}

/**
 * The search URL for a locale: /search for the default, /<L>/search otherwise.
 */
function locale_search_url(?string $locale = null): string
{
    $locale ??= current_locale();

    return $locale === default_locale()
        ? url('search')
        : url(trim($locale, '/') . '/search');
}

/**
 * The public form endpoint for a locale: /form-submit or /<L>/form-submit.
 */
function locale_form_submit_url(?string $locale = null): string
{
    $locale ??= current_locale();

    return $locale === default_locale()
        ? url('form-submit')
        : url(trim($locale, '/') . '/form-submit');
}

/**
 * Parse the Settings textarea: one `code` or `code:Label` per line.
 *
 * @return list<array{code: string, label: string}>
 */
function locale_parse_lines(string $text): array
{
    $locales = [];

    foreach (preg_split('/\r\n|\r|\n/', $text) ?: [] as $line) {
        $line = trim($line);

        if ($line === '') {
            continue;
        }

        $parts = explode(':', $line, 2);
        $code  = trim($parts[0]);
        $label = trim($parts[1] ?? '');

        $locales[] = ['code' => $code, 'label' => $label !== '' ? $label : $code];
    }

    return $locales;
}

/**
 * Render locale entries back to the Settings textarea.
 *
 * @param list<array{code: string, label: string}> $locales
 */
function locale_lines(array $locales): string
{
    $lines = [];

    foreach ($locales as $locale) {
        $code  = (string) ($locale['code'] ?? '');
        $label = trim((string) ($locale['label'] ?? ''));

        if ($code === '') {
            continue;
        }

        $lines[] = $label !== '' && $label !== $code ? $code . ':' . $label : $code;
    }

    return implode("\n", $lines);
}

/**
 * Problems with an ordered locale list.
 *
 * A non-default code is a URL prefix, so it cannot collide with a content
 * type prefix, a taxonomy prefix or a reserved front path. The default has no
 * prefix and is checked only for being a valid, unique code.
 *
 * @param list<array{code: string, label: string}> $locales
 * @param array<string, mixed>                    $settings
 * @return list<array{problem: string, code?: string, what?: string}>
 */
function locale_problems(array $locales, array $settings): array
{
    if ($locales === []) {
        return [['problem' => 'empty']];
    }

    $problems = [];
    $seen     = [];

    foreach ($locales as $index => $locale) {
        $code = (string) ($locale['code'] ?? '');

        if (!validate_language_code($code)) {
            $problems[] = ['problem' => 'invalid', 'code' => $code];
            continue;
        }

        if (isset($seen[$code])) {
            $problems[] = ['problem' => 'duplicate', 'code' => $code];
            continue;
        }

        $seen[$code] = true;

        if ($index > 0) {
            $what = locale_prefix_collision($code, $settings);

            if ($what !== '') {
                $problems[] = ['problem' => 'collision', 'code' => $code, 'what' => $what];
            }
        }
    }

    return $problems;
}

/**
 * What an additional locale code would collide with as a first URL segment.
 */
function locale_prefix_collision(string $code, array $settings): string
{
    $reserved = ['admin', 'media', 'search', 'form-submit', 'form-token', 'sitemap.xml', 'robots.txt', 'site.webmanifest'];

    foreach ($reserved as $path) {
        if (strcasecmp($code, $path) === 0) {
            return "the reserved path '{$path}'";
        }
    }

    $theme = theme_config();
    $entries = locale_setting_entries($settings);
    $default = (string) ($entries[0]['code'] ?? default_locale());

    foreach ($theme['content_types'] ?? [] as $type => $config) {
        $prefix = content_url_prefix_for_settings((string) $type, $default, $settings);

        if ($prefix !== '' && strcasecmp($prefix, $code) === 0) {
            return "the '{$type}' content type prefix";
        }
    }

    $locales = locale_setting_entries($settings);
    $default = (string) ($locales[0]['code'] ?? default_locale());

    foreach (theme_taxonomies() as $name => $config) {
        $prefix = taxonomy_prefix_for_settings((string) $name, $default, $settings);

        if ($prefix !== '' && strcasecmp($prefix, $code) === 0) {
            return "the '{$name}' taxonomy prefix";
        }
    }

    return '';
}
