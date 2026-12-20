<?php
declare(strict_types=1);






/*
|--------------------------------------------------------------------------
| Taxonomy declarations
|--------------------------------------------------------------------------
|
| A taxonomy is a named classification the theme declares. Core ships two
| (category and tag); a theme may override, remove or add to them under the
| manifest's `taxonomies` key. Which content types offer a taxonomy is the
| content type's business: it lists them under `taxonomies`.
|
| Terms are shared across the content types that offer the taxonomy; the link
| table records each item's own type.
*/

/**
 * The two taxonomies every install has unless the theme says otherwise.
 *
 * @return array<string, array<string, mixed>>
 */
function taxonomy_defaults(): array
{
    return [
        'category' => [
            'label'            => 'Category',
            'label_plural'     => 'Categories',
            // The built-in two keep translated labels; a theme-declared
            // taxonomy is shown as written.
            'label_key'        => 'taxonomy_category',
            'label_plural_key' => 'taxonomy_category_plural',
            'url_prefix'       => 'category',
            'multiple'         => false,
        ],
        'tag' => [
            'label'            => 'Tag',
            'label_plural'     => 'Tags',
            'label_key'        => 'taxonomy_tag',
            'label_plural_key' => 'taxonomy_tag_plural',
            'url_prefix'       => 'tag',
            'multiple'         => true,
        ],
    ];
}


/**
 * One declaration with every key filled in.
 *
 * @param array<string, mixed> $config
 * @return array<string, mixed>
 */
function taxonomy_normalize(string $name, array $config): array
{
    $label = (string) ($config['label'] ?? ucfirst($name));

    return [
        'name'             => $name,
        'label'            => $label,
        'label_plural'     => (string) ($config['label_plural'] ?? $label),
        'label_key'        => $config['label_key'] ?? null,
        'label_plural_key' => $config['label_plural_key'] ?? null,
        'url_prefix'       => (string) ($config['url_prefix'] ?? $name),
        'url_prefixes'     => is_array($config['url_prefixes'] ?? null) ? $config['url_prefixes'] : [],
        'multiple'         => (bool) ($config['multiple'] ?? true),
        'layout'           => (string) ($config['layout'] ?? ''),
        'primary'          => !empty($config['primary']),
    ];
}


/**
 * Every declared taxonomy, keyed by name, with the defaults merged in.
 *
 * Pass $declared (a manifest's `taxonomies` key) to resolve a specific manifest
 * rather than the active theme's; the tests use that seam.
 *
 * @param array<string, mixed>|null $declared
 * @return array<string, array<string, mixed>>
 */
function theme_taxonomies(?array $declared = null): array
{
    static $cache = null;

    if ($declared === null) {
        if (is_array($cache)) {
            return $cache;
        }

        $manifest = theme_config();
        $declared = is_array($manifest['taxonomies'] ?? null) ? $manifest['taxonomies'] : [];
    }

    $taxonomies = [];

    foreach (taxonomy_defaults() as $defaultName => $default) {
        if (array_key_exists($defaultName, $declared) && $declared[$defaultName] === false) {
            continue;
        }

        $override = is_array($declared[$defaultName] ?? null) ? $declared[$defaultName] : [];
        $taxonomies[$defaultName] = taxonomy_normalize($defaultName, array_merge($default, $override));
    }

    foreach ($declared as $name => $config) {
        $name = (string) $name;

        if ($config === false || !is_array($config) || isset($taxonomies[$name])) {
            continue;
        }

        $taxonomies[$name] = taxonomy_normalize($name, $config);
    }

    if (func_num_args() === 0) {
        $cache = $taxonomies;
    }

    return $taxonomies;
}


/**
 * One taxonomy's declaration, or null when it is not declared.
 *
 * @return array<string, mixed>|null
 */
function taxonomy_config(string $name): ?array
{
    return theme_taxonomies()[$name] ?? null;
}


/**
 * The label shown for a taxonomy; the built-in two stay translated.
 */
function taxonomy_label(string $name, bool $plural = false): string
{
    $config = taxonomy_config($name);

    if ($config === null) {
        return $name;
    }

    $key = $plural ? ($config['label_plural_key'] ?? null) : ($config['label_key'] ?? null);

    if (is_string($key) && $key !== '') {
        return (string) admin_trans($key);
    }

    return (string) ($plural ? $config['label_plural'] : $config['label']);
}


/**
 * The taxonomy names a content type offers, in declaration order.
 *
 * @return list<string>
 */
function content_type_taxonomies(string $type): array
{
    $manifest = theme_config();
    $declared = $manifest['content_types'][$type]['taxonomies'] ?? [];

    if (!is_array($declared)) {
        return [];
    }

    $known = theme_taxonomies();
    $names = [];

    foreach ($declared as $name) {
        $name = (string) $name;

        if (isset($known[$name]) && !in_array($name, $names, true)) {
            $names[] = $name;
        }
    }

    return $names;
}


/**
 * Whether a taxonomy URL prefix is one routable path segment.
 */
function taxonomy_prefix_valid(string $prefix): bool
{
    return $prefix !== '' && preg_match('/^[a-z0-9-]+$/', $prefix) === 1;
}


/**
 * The prefix a theme declares for a taxonomy and locale.
 *
 * `url_prefixes` supplies per-locale defaults; `url_prefix` remains the
 * fallback for every locale that has no more specific declaration.
 */
function taxonomy_theme_prefix(string $name, ?string $locale = null): string
{
    $locale = $locale ?? current_locale();
    $config = taxonomy_config($name) ?? [];
    $map    = is_array($config['url_prefixes'] ?? null) ? $config['url_prefixes'] : [];
    $prefix = $map[$locale] ?? '';

    if (is_scalar($prefix) && trim((string) $prefix) !== '') {
        return trim((string) $prefix, '/');
    }

    $prefix = trim((string) ($config['url_prefix'] ?? ''), '/');

    return $prefix !== '' ? $prefix : $name;
}


/**
 * A locale's effective taxonomy prefix from candidate settings.
 *
 * Settings override the theme for the same taxonomy and locale.
 */
function taxonomy_prefix_for_settings(string $name, string $locale, array $settings): string
{
    $prefixes = is_array($settings['taxonomy_prefixes'] ?? null) ? $settings['taxonomy_prefixes'] : [];
    $prefix   = is_array($prefixes[$name] ?? null) ? ($prefixes[$name][$locale] ?? '') : '';

    if (is_scalar($prefix) && trim((string) $prefix) !== '') {
        return trim((string) $prefix, '/');
    }

    return taxonomy_theme_prefix($name, $locale);
}


/**
 * The effective prefix for the current locale.
 */
function taxonomy_prefix(string $name, ?string $locale = null): string
{
    return taxonomy_prefix_for_settings($name, $locale ?? current_locale(), load_settings());
}


/**
 * Problems with the effective taxonomy prefixes of every enabled locale.
 *
 * The checks are per locale because one locale's archives can use a different
 * prefix from another's. At the root (the default locale) a taxonomy prefix
 * must also stay clear of every non-default locale code.
 *
 * @return list<string>
 */
function taxonomy_prefix_problems(array $settings): array
{
    $problems = [];
    $locales  = locale_setting_entries($settings);

    if ($locales === []) {
        return [];
    }

    $localeCodes = array_map(static fn(array $entry): string => (string) $entry['code'], $locales);
    $default     = $localeCodes[0] ?? default_locale();
    $theme       = theme_config();
    $reserved    = ['admin', 'media', 'search', 'sitemap.xml', 'robots.txt', 'site.webmanifest', 'form-submit', 'form-token'];
    $contentPrefixesByLocale = [];

    foreach ($localeCodes as $locale) {
        $contentPrefixes = [];

        foreach ($theme['content_types'] ?? [] as $type => $config) {
            $prefix = content_url_prefix_for_settings((string) $type, (string) $locale, $settings);

            if ($prefix !== '') {
                $contentPrefixes[$prefix] = (string) $type;
            }
        }

        $contentPrefixesByLocale[(string) $locale] = $contentPrefixes;
    }

    foreach ($localeCodes as $locale) {
        $seen = [];
        $contentPrefixes = $contentPrefixesByLocale[(string) $locale] ?? [];

        foreach (array_keys(theme_taxonomies()) as $name) {
            $prefix = taxonomy_prefix_for_settings((string) $name, $locale, $settings);

            if (!taxonomy_prefix_valid($prefix)) {
                $problems[] = "taxonomy '{$name}' has an invalid URL prefix '{$prefix}' for locale '{$locale}' (lowercase a-z, 0-9 and - only)";
                continue;
            }

            if (isset($seen[$prefix])) {
                $problems[] = "taxonomy '{$name}' and '{$seen[$prefix]}' share the URL prefix '{$prefix}' in locale '{$locale}'";
            } else {
                $seen[$prefix] = (string) $name;
            }

            if (in_array($prefix, $reserved, true)) {
                $problems[] = "taxonomy '{$name}' uses the reserved URL prefix '{$prefix}' in locale '{$locale}'";
            }

            if (isset($contentPrefixes[$prefix])) {
                $problems[] = "taxonomy '{$name}' URL prefix '{$prefix}' collides with the '{$contentPrefixes[$prefix]}' content type in locale '{$locale}'";
            }

            if ($locale === $default) {
                foreach ($localeCodes as $index => $code) {
                    if ($index > 0 && strcasecmp($code, $prefix) === 0) {
                        $problems[] = "taxonomy '{$name}' URL prefix '{$prefix}' collides with the locale '{$code}'";
                    }
                }
            }
        }
    }

    return array_values(array_unique($problems));
}


/**
 * The public URL of one term's archive.
 *
 * The caller supplies the term's effective slug for the locale.
 */
function taxonomy_url(string $name, string $slug, ?string $locale = null): string
{
    return url(taxonomy_archive_path($name, $slug, $locale));
}


/**
 * The site-relative path of a term's archive.
 */
function taxonomy_archive_path(string $name, string $slug, ?string $locale = null): string
{
    $locale = $locale ?? current_locale();
    $path   = trim(taxonomy_prefix($name, $locale) . '/' . trim($slug, '/'), '/');

    if ($locale !== default_locale()) {
        $path = trim($locale, '/') . '/' . $path;
    }

    return $path;
}


/**
 * One saved taxonomy translation, or null.
 */
function taxonomy_translation(int $taxonomyId, string $locale): ?array
{
    if ($taxonomyId <= 0 || $locale === '' || $locale === default_locale()) {
        return null;
    }

    $stmt = db()->prepare("
        SELECT *
        FROM taxonomy_translations
        WHERE taxonomy_id = :id
          AND locale = :locale
        LIMIT 1
    ");
    $stmt->execute(['id' => $taxonomyId, 'locale' => $locale]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    return $row ?: null;
}


/**
 * A term with its localized fields overlaid.
 *
 * A non-default locale without a translation falls back to the base term and
 * marks the result `locale_fallback`.
 */
function taxonomy_with_locale(array $term, ?string $locale = null): array
{
    $locale  = $locale ?? current_locale();
    $default = default_locale();

    $term['locale']          = $locale;
    $term['locale_fallback'] = false;
    $term['base_slug']       = (string) ($term['slug'] ?? '');

    if ($locale === $default || empty($term['id'])) {
        return $term;
    }

    $translation = taxonomy_translation((int) $term['id'], $locale);

    if ($translation === null) {
        $term['locale_fallback'] = true;

        return $term;
    }

    $term['name']        = (string) $translation['name'];
    $term['slug']        = (string) $translation['slug'];
    $term['description'] = $translation['description'];

    return $term;
}


/**
 * One term by its base slug, regardless of the current locale.
 *
 * @return array<string, mixed>|null
 */
function taxonomy_term_by_base_slug(string $kind, string $slug): ?array
{
    $stmt = db()->prepare("
        SELECT *
        FROM taxonomy
        WHERE taxonomy_type = :type
          AND slug = :slug
        LIMIT 1
    ");
    $stmt->execute(['type' => $kind, 'slug' => $slug]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    return $row ?: null;
}


/**
 * One term whose effective slug in a locale matches.
 *
 * @return array<string, mixed>|null
 */
function taxonomy_term_by_effective_slug(string $kind, string $slug, ?string $locale = null): ?array
{
    $locale = $locale ?? current_locale();

    if ($locale === default_locale()) {
        return taxonomy_term_by_base_slug($kind, $slug);
    }

    $stmt = db()->prepare("
        SELECT t.*
        FROM taxonomy t
        LEFT JOIN taxonomy_translations tt
            ON tt.taxonomy_id = t.id
           AND tt.locale = :locale
        WHERE t.taxonomy_type = :type
          AND COALESCE(NULLIF(tt.slug, ''), t.slug) = :slug
        LIMIT 1
    ");
    $stmt->execute(['type' => $kind, 'slug' => $slug, 'locale' => $locale]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    return $row ?: null;
}


/**
 * The language switcher entries for a taxonomy archive.
 *
 * An untranslated term still has a fallback archive in every locale; the
 * `translated` flag tells the switcher to dim that link.
 *
 * @return list<array{code: string, label: string, url: string, current: bool, translated: bool}>
 */
function taxonomy_locale_alternates(array $page, ?string $locale = null): array
{
    $term = is_array($page['taxonomy'] ?? null) ? $page['taxonomy'] : null;

    if ($term === null || empty($term['id']) || empty($term['taxonomy_type'])) {
        return [];
    }

    $stmt = db()->prepare("
        SELECT *
        FROM taxonomy
        WHERE id = :id
          AND taxonomy_type = :type
        LIMIT 1
    ");
    $stmt->execute(['id' => (int) $term['id'], 'type' => (string) $term['taxonomy_type']]);
    $base = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$base) {
        return [];
    }

    $current = $locale ?? current_locale();
    $links   = [];

    foreach (site_locales() as $code => $label) {
        $translation = taxonomy_translation((int) $base['id'], (string) $code);
        $slug        = $translation !== null ? (string) $translation['slug'] : (string) $base['slug'];

        $links[] = [
            'code'       => (string) $code,
            'label'      => (string) $label,
            'url'        => absolute_url(taxonomy_url((string) $base['taxonomy_type'], $slug, (string) $code)),
            'current'    => (string) $code === $current,
            'translated' => $code === default_locale() || $translation !== null,
        ];
    }

    return $links;
}


/**
 * The taxonomy whose first term is the article "section" in SEO, or null.
 *
 * An explicit `primary` wins; otherwise the first single-term taxonomy (a
 * category, by default).
 */
function taxonomy_primary_name(): ?string
{
    $taxonomies = theme_taxonomies();

    foreach ($taxonomies as $name => $config) {
        if (!empty($config['primary'])) {
            return $name;
        }
    }

    foreach ($taxonomies as $name => $config) {
        if (empty($config['multiple'])) {
            return $name;
        }
    }

    return null;
}
