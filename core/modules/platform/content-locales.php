<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Locale-aware content helpers
|--------------------------------------------------------------------------
|
| Localized content paths are needed by the content loaders, the SEO metadata,
| the sitemap and the theme language switcher. They live in platform, the
| lowest module, so every module above it can share them.
*/

/**
 * Build full slug path recursively for a single page
 */
function build_full_slug(array $item, array $allItems): string
{
    $path = [$item['slug']];
    $parentId = $item['parent_id'] ?? null;
    while ($parentId) {
        $found = false;
        foreach ($allItems as $p) {
            if ($p['id'] === $parentId) {
                array_unshift($path, $p['slug']);
                $parentId = $p['parent_id'];
                $found = true;
                break;
            }
        }
        if (!$found) break; // just in case
    }
    return implode('/', $path);
}

/**
 * The shared URL prefix for a content type from Settings, then the manifest.
 *
 * @param array<string, mixed> $settings
 */
function content_prefix_default_for_settings(string $type, array $settings): string
{
    $prefix = $settings['content_prefixes'][$type] ?? null;

    if (is_scalar($prefix)) {
        return trim((string) $prefix, '/');
    }

    $theme = theme_config();

    return trim((string) ($theme['content_types'][$type]['url_prefix'] ?? ''), '/');
}

/**
 * The URL prefix for a content type in one locale.
 *
 * A non-default locale can override the shared prefix. An empty override means
 * the type is served at the locale root; a locale with no override follows the
 * shared setting. The default locale always uses the shared setting.
 *
 * @param array<string, mixed> $settings
 */
function content_url_prefix_for_settings(string $type, string $locale, array $settings): string
{
    $entries = locale_setting_entries($settings);
    $default = (string) ($entries[0]['code'] ?? default_locale());

    if ($locale !== $default) {
        $localized = $settings['localized_content_prefixes'][$type] ?? null;
        $prefix    = is_array($localized) && array_key_exists($locale, $localized)
            ? $localized[$locale]
            : null;

        if (is_scalar($prefix)) {
            return trim((string) $prefix, '/');
        }
    }

    return content_prefix_default_for_settings($type, $settings);
}

/**
 * The URL prefix a content type is served under in the current locale.
 *
 * The Settings values win over the manifest, which is the same order the
 * router, the sitemap and the search index resolve it in.
 */
function content_url_prefix(string $type, ?string $locale = null): string
{
    $locale = $locale ?? current_locale();

    return content_url_prefix_for_settings($type, $locale, load_settings());
}

/**
 * Problems with the effective content-type prefixes of every enabled locale.
 *
 * The checks are per locale because one locale can use a different prefix from
 * another. At the root (the default locale) a content-type prefix must also
 * stay clear of every non-default locale code.
 *
 * @param array<string, mixed> $settings
 * @return list<string>
 */
function content_prefix_problems(array $settings): array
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

    foreach ($localeCodes as $locale) {
        $seen = [];

        foreach ($theme['content_types'] ?? [] as $type => $config) {
            $prefix = content_url_prefix_for_settings((string) $type, (string) $locale, $settings);

            if ($prefix === '') {
                continue;
            }

            if (!validate_url_prefix($prefix)) {
                $problems[] = "content type '{$type}' has an invalid URL prefix '{$prefix}' in locale '{$locale}' (lowercase a-z, 0-9 and - only)";
                continue;
            }

            if (isset($seen[$prefix])) {
                $problems[] = "content types '{$type}' and '{$seen[$prefix]}' share the URL prefix '{$prefix}' in locale '{$locale}'";
            } else {
                $seen[$prefix] = (string) $type;
            }

            if (in_array($prefix, $reserved, true)) {
                $problems[] = "content type '{$type}' uses the reserved URL prefix '{$prefix}' in locale '{$locale}'";
            }

            if ($locale === $default) {
                foreach ($localeCodes as $index => $code) {
                    if ($index > 0 && strcasecmp($code, $prefix) === 0) {
                        $problems[] = "content type '{$type}' URL prefix '{$prefix}' collides with the locale '{$code}'";
                    }
                }
            }
        }
    }

    return array_values(array_unique($problems));
}

/**
 * Rows of one content type, with just what building a full slug path needs.
 *
 * Trashed rows are excluded; drafts are not, because a published child still
 * lives under its parent's slug. A locale uses each translation's slug where
 * one exists, so a full path can be built for it; the default is the current
 * locale.
 *
 * @return list<array{id: int, type: string, slug: string, parent_id: int|null}>
 */
function content_path_rows(string $type, ?string $locale = null): array
{
    $locale    = $locale ?? current_locale();
    $localized = $locale !== default_locale();
    $pdo       = db();

    if ($localized) {
        $stmt = $pdo->prepare("
            SELECT c.id, c.type,
                   CASE WHEN t.slug IS NOT NULL AND t.slug <> '' THEN t.slug ELSE c.slug END AS slug,
                   c.parent_id
            FROM content c
            LEFT JOIN content_translations t
              ON t.content_id = c.id AND t.locale = :locale
            WHERE c.type = :type
              AND c.deleted_at IS NULL
            ORDER BY c.id ASC
        ");
        $stmt->execute(['type' => $type, 'locale' => $locale]);
    } else {
        $stmt = $pdo->prepare("
            SELECT id, type, slug, parent_id
            FROM content
            WHERE type = :type
              AND deleted_at IS NULL
            ORDER BY id ASC
        ");
        $stmt->execute(['type' => $type]);
    }

    $rows = [];

    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
        $row['id']        = (int) $row['id'];
        $row['parent_id'] = $row['parent_id'] !== null ? (int) $row['parent_id'] : null;
        $rows[]           = $row;
    }

    return $rows;
}

/**
 * One content item's translation, or null when that locale has none.
 *
 * @return array{id: int, content_id: int, locale: string, title: string, slug: string, meta: array<string, mixed>, body: array<int, mixed>, search_text: string|null, created_at: int, updated_at: int}|null
 */
function content_translation(int $contentId, string $locale): ?array
{
    $stmt = db()->prepare("
        SELECT id, content_id, locale, title, slug, meta, body, search_text, created_at, updated_at
        FROM content_translations
        WHERE content_id = :content_id
          AND locale = :locale
        LIMIT 1
    ");
    $stmt->execute(['content_id' => $contentId, 'locale' => $locale]);

    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$row) {
        return null;
    }

    $meta = json_decode((string) ($row['meta'] ?? ''), true);
    $body = json_decode((string) ($row['body'] ?? ''), true);

    return [
        'id'          => (int) $row['id'],
        'content_id'  => (int) $row['content_id'],
        'locale'      => (string) $row['locale'],
        'title'       => (string) $row['title'],
        'slug'        => (string) $row['slug'],
        'meta'        => is_array($meta) ? $meta : [],
        'body'        => is_array($body) ? $body : [],
        'search_text' => $row['search_text'] !== null ? (string) $row['search_text'] : null,
        'created_at'  => (int) $row['created_at'],
        'updated_at'  => (int) $row['updated_at'],
    ];
}

/**
 * A content row's path for a locale, without the site base or edge slashes.
 *
 * Includes the locale prefix for non-default locales, the type prefix and the
 * localized ancestors. This is what the canonical, hreflang and sitemap URLs
 * build on.
 *
 * @param array<string, mixed> $row A content row, or any array with type, slug and parent_id.
 * @param string|null $locale Defaults to the current locale.
 * @param list<array<string, mixed>> $allRows Rows of the same type for the same locale; loaded when omitted.
 */
function content_path_for_locale(array $row, ?string $locale = null, array $allRows = []): string
{
    $locale = $locale ?? current_locale();
    $type   = (string) ($row['type'] ?? '');
    $prefix = content_url_prefix($type, $locale);
    $rows   = $allRows !== [] ? $allRows : content_path_rows($type, $locale);
    $localized = $row;

    // A caller may hand us the base row (a menu target, for example). Use the
    // row's localized slug from the path rows when one is there.
    if (!empty($row['id'])) {
        foreach ($rows as $candidate) {
            if ((int) ($candidate['id'] ?? 0) === (int) $row['id']) {
                $localized['slug'] = (string) ($candidate['slug'] ?? $row['slug'] ?? '');
                break;
            }
        }
    }

    $path         = build_full_slug($localized, $rows);
    $localePrefix = $locale === default_locale() ? '' : trim($locale, '/') . '/';

    return trim($localePrefix . ($prefix !== '' ? $prefix . '/' : '') . $path, '/');
}

/**
 * Enabled locale versions of a content page.
 *
 * The entries follow the site's locale order. `translated` says whether the
 * item has content for that locale; a false entry still carries the valid
 * fallback URL for a language switcher. `current` marks the locale being
 * rendered. A 404 content page keeps the same useful links.
 *
 * @return list<array{code: string, label: string, url: string, translated: bool, current: bool}>
 */
function content_locale_alternates(array $page, ?string $locale = null): array
{
    $id   = (int) ($page['id'] ?? 0);
    $type = (string) ($page['type'] ?? '');

    if ($id <= 0 || $type === '' || !isset(theme_config()['content_types'][$type])) {
        return [];
    }

    $current = $locale ?? current_locale();
    $default = default_locale();
    $homepageId = (int) (load_settings()['homepage_id'] ?? 0);
    $isHome = $homepageId > 0 && $id === $homepageId;
    $alternates = [];

    foreach (site_locales() as $code => $label) {
        $translated = $code === $default || content_translation($id, $code) !== null;
        $url = $isHome
            ? locale_home_url($code)
            : url(content_path_for_locale($page, $code));

        $alternates[] = [
            'code'       => $code,
            'label'      => $label,
            'url'        => absolute_url($url),
            'translated' => $translated,
            'current'    => $code === $current,
        ];
    }

    return $alternates;
}


/**
 * Language links to one locale's search page, preserving its query and filters.
 */
function search_locale_alternates(array $page, ?string $locale = null): array
{
    $current = $locale ?? current_locale();
    $params  = [];
    $query   = (string) ($page['query'] ?? '');
    $filters = is_array($page['filters'] ?? null) ? $page['filters'] : [];

    if ($query !== '') {
        $params['q'] = $query;
    }

    if (($filters['type'] ?? '') !== '') {
        $params['type'] = (string) $filters['type'];
    }

    if (!empty($filters['taxonomy']) && is_array($filters['taxonomy'])) {
        $params['taxonomy'] = $filters['taxonomy'];
    }

    $suffix = $params !== [] ? '?' . http_build_query($params) : '';
    $links  = [];

    foreach (site_locales() as $code => $label) {
        $links[] = [
            'code'       => $code,
            'label'      => $label,
            'url'        => absolute_url(locale_search_url($code) . $suffix),
            'translated' => true,
            'current'    => $code === $current,
        ];
    }

    return $links;
}


/**
 * Language links to each locale's home, used when there is no translated page.
 */
function locale_home_alternates(?string $locale = null): array
{
    $current = $locale ?? current_locale();
    $links   = [];

    foreach (site_locales() as $code => $label) {
        $links[] = [
            'code'       => $code,
            'label'      => $label,
            'url'        => absolute_url(locale_home_url($code)),
            'translated' => true,
            'current'    => $code === $current,
        ];
    }

    return $links;
}


/**
 * Language switcher links for whichever kind of front page this is.
 *
 * Content pages have translated bodies; taxonomy archives have translated
 * terms; search pages keep the query and filters. They keep a locale URL even
 * without a translation, marked fallback.
 *
 * @return list<array{code: string, label: string, url: string, current: bool, translated: bool}>
 */
function page_locale_alternates(array $page, ?string $locale = null): array
{
    if (($page['type'] ?? '') === 'search') {
        return search_locale_alternates($page, $locale);
    }

    if (($page['status'] ?? '') === '404' && empty($page['id'])) {
        return locale_home_alternates($locale);
    }

    if (!empty($page['taxonomy']) && is_array($page['taxonomy'])) {
        return taxonomy_locale_alternates($page, $locale);
    }

    return content_locale_alternates($page, $locale);
}
