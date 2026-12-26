<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Cache warm-up, static export and backup
|--------------------------------------------------------------------------
|
| The Utilities page can render every published page ahead of the first
| visitor, and package the warmed pages, theme assets and media into a zip.
| Cache files are written through cache_write() so the rename-into-place
| rule stays in one place.
|
*/

/**
 * Public request paths of every published, due content item, once per enabled
 * locale (translated and fallback).
 *
 * The front page is omitted: its paths are the locale roots added by callers,
 * and its own slug would collide with the root in the cache key.
 *
 * @return list<string>
 */
function published_content_paths(): array
{
    $theme      = theme_config();
    $settings   = load_settings();
    $homepageId = (int) ($settings['homepage_id'] ?? 0);
    $locales    = site_locales();
    $default    = default_locale();
    $pdo        = db();
    $now        = time();

    $paths = [];

    foreach (array_keys($theme['content_types'] ?? []) as $type) {
        $stmt = $pdo->prepare("
            SELECT id, slug, parent_id
            FROM content
            WHERE type = :type
              AND status = 'published'
              AND published_at IS NOT NULL
              AND published_at <= :now
              AND deleted_at IS NULL
        ");
        $stmt->execute(['type' => $type, 'now' => $now]);
        $items = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

        if (!$items) {
            continue;
        }

        $ids          = array_map(static fn(array $item): int => (int) $item['id'], $items);
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $translationStmt = $pdo->prepare("
            SELECT content_id, locale, slug
            FROM content_translations
            WHERE content_id IN ({$placeholders})
        ");
        $translationStmt->execute($ids);
        $translationSlugs = [];

        foreach ($translationStmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $translation) {
            $translationSlugs[(int) $translation['content_id']][(string) $translation['locale']] = (string) $translation['slug'];
        }

        foreach (array_keys($locales) as $locale) {
            $localizedRows = [];

            foreach ($items as $item) {
                $id = (int) $item['id'];

                $localizedRows[] = [
                    'id'        => $id,
                    'type'      => $type,
                    'slug'      => ($locale !== $default && isset($translationSlugs[$id][$locale]))
                        ? $translationSlugs[$id][$locale]
                        : (string) $item['slug'],
                    'parent_id' => $item['parent_id'] !== null ? (int) $item['parent_id'] : null,
                ];
            }

            foreach ($items as $item) {
                if ($homepageId > 0 && (int) $item['id'] === $homepageId) {
                    continue;
                }

                $row = [
                    'id'        => (int) $item['id'],
                    'type'      => $type,
                    'slug'      => (string) $item['slug'],
                    'parent_id' => $item['parent_id'] !== null ? (int) $item['parent_id'] : null,
                ];

                $path = content_path_for_locale($row, $locale, $localizedRows);

                if ($path !== '') {
                    $paths[] = $path;
                }
            }
        }
    }

    return array_values(array_unique(array_filter($paths, 'strlen')));
}


/**
 * Every taxonomy archive page, once per enabled locale.
 *
 * Terms with no translation still have a locale archive that falls back to
 * their base fields, so they are included here just like content fallbacks.
 *
 * @return list<array{type: string, slug: string, locale: string, request: string}>
 */
function static_taxonomy_archives(): array
{
    $pdo      = db();
    $locales  = array_keys(site_locales());
    $archives = [];

    foreach (array_keys(theme_taxonomies()) as $taxonomyName) {
        $stmt = $pdo->prepare("SELECT id, slug FROM taxonomy WHERE taxonomy_type = ? ORDER BY id ASC");
        $stmt->execute([(string) $taxonomyName]);
        $terms = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

        foreach ($terms as $term) {
            foreach ($locales as $locale) {
                $locale = (string) $locale;
                $translation = taxonomy_translation((int) $term['id'], $locale);
                $slug = $translation !== null ? (string) $translation['slug'] : (string) $term['slug'];
                $path = taxonomy_archive_path((string) $taxonomyName, $slug, $locale);

                if ($path === '') {
                    continue;
                }

                $archives[$path] = [
                    'type'    => (string) $taxonomyName,
                    'slug'    => $slug,
                    'locale'  => $locale,
                    'request' => $path,
                ];
            }
        }
    }

    return array_values($archives);
}


/**
 * Render and cache every published page, including the front page.
 *
 * A page that cannot be resolved or rendered is reported instead of
 * aborting the run, so one broken page does not stop the rest.
 *
 * @return array{rendered: int, failed: list<string>}
 */
function warm_cache(): array
{
    // Maintenance mode closes the public site. Warming it would recreate the
    // cache files that the 503 path relies on not existing.
    if (maintenance_mode_enabled()) {
        return ['rendered' => 0, 'failed' => []];
    }

    require_once CORE_PATH . '/modules/render/render.php';

    $homepageId = (int) (load_settings()['homepage_id'] ?? 0);
    $oldLocale  = current_locale();

    $requests = published_content_paths();

    // The front page is its own cache entry for every locale: the empty path
    // for the default and the locale code for the others.
    if ($homepageId > 0) {
        $homeRequests = [''];

        foreach (array_keys(site_locales()) as $locale) {
            if ($locale !== default_locale()) {
                $homeRequests[] = $locale;
            }
        }

        $requests = array_merge($homeRequests, $requests);
    }

    $rendered = 0;
    $failed   = [];

    consent_without_cookie(static function () use ($requests, $homepageId, &$rendered, &$failed): void {
        foreach ($requests as $request) {
            $label = $request === '' ? '/' : $request;

            try {
                ['path' => $path, 'locale' => $locale] = locale_path_split($request);
                locale_set_current($locale);

                $page = $path === ''
                    ? load_content_by_id($homepageId, $locale)
                    : load_content_by_slug($path, null, $locale);

                if (!$page || ($page['status'] ?? '') !== 'published') {
                    $failed[] = $label;
                    continue;
                }

                // The path drives canonical URLs; the default front page has none.
                $page['path'] = $request;

                $response = render_page($page);

                if (($response['status'] ?? 200) !== 200) {
                    $failed[] = $label;
                    continue;
                }

                if (!cache_write($request, (string) $response['body'], '')) {
                    $failed[] = $label;
                    continue;
                }

                $rendered++;
            } catch (Throwable $exception) {
                debug_log("cache warm failed for '{$label}': " . $exception->getMessage());
                $failed[] = $label;
            }
        }
    });

    locale_set_current($oldLocale);

    return ['rendered' => $rendered, 'failed' => $failed];
}


/*
|--------------------------------------------------------------------------
| Static export
|--------------------------------------------------------------------------
|
| A zip of the warmed pages, theme assets and media. Pages are written as
| <path>/index.html so the pretty URLs keep working, and asset/media URLs
| become relative to each page so the result runs without PHP.
|
*/

/**
 * Every file below a directory, recursively.
 *
 * @return list<string>
 */
function export_directory_files(string $directory): array
{
    if (!is_dir($directory)) {
        return [];
    }

    $files = [];
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS)
    );

    foreach ($iterator as $file) {
        if ($file->isFile()) {
            $files[] = $file->getPathname();
        }
    }

    return $files;
}


/**
 * Rewrite theme and media URLs relative to the page's own directory.
 *
 * Page-to-page links are already absolute paths and are left alone. The
 * lookbehind keeps an external URL that merely contains "/media/" intact.
 */
function static_rewrite_urls(string $html, string $base, string $request): string
{
    $depth  = count(array_filter(explode('/', trim($request, '/')), 'strlen'));
    $prefix = str_repeat('../', $depth);

    foreach (['/theme/assets/', '/media/'] as $path) {
        $pattern = "#(?<=['\"(\\s,])" . preg_quote($base . $path, '#') . '#';
        $html    = preg_replace($pattern, $prefix . ltrim($path, '/'), $html) ?? $html;
    }

    return $html;
}


/**
 * The files a static export contains: one index.html per published page
 * plus the theme assets and media library.
 *
 * Split from export_static_site() so the entry list can be verified without
 * the zip extension.
 *
 * @return list<array{name: string, content?: string, source?: string}>
 */
function static_export_entries(): array
{
    $base       = rtrim((string) config('url', ''), '/');
    $homepageId = (int) (load_settings()['homepage_id'] ?? 0);

    $requests = published_content_paths();

    // The front page is stored as the root index.html and each locale home as
    // <locale>/index.html.
    if ($homepageId > 0) {
        $homeRequests = [''];

        foreach (array_keys(site_locales()) as $locale) {
            if ($locale !== default_locale()) {
                $homeRequests[] = $locale;
            }
        }

        $requests = array_merge($homeRequests, $requests);
    }

    $entries = [];

    foreach ($requests as $request) {
        $cacheFile = cache_file_for($request);

        if (!is_file($cacheFile)) {
            continue;
        }

        $entries[] = [
            'name'    => $request === '' ? 'index.html' : trim($request, '/') . '/index.html',
            'content' => static_rewrite_urls((string) file_get_contents($cacheFile), $base, $request),
        ];
    }

    // Taxonomy archives are deliberately never cached by the front end, so
    // render them directly for the export. This keeps the live cache rules
    // intact while the static site still contains its archive pages.
    require_once CORE_PATH . '/modules/render/render.php';

    $oldLocale = current_locale();

    consent_without_cookie(static function () use ($base, &$entries): void {
        foreach (static_taxonomy_archives() as $archive) {
            try {
                locale_set_current($archive['locale']);

                $page = load_taxonomy_archive($archive['type'], $archive['slug']);

                if (!is_array($page) || ($page['status'] ?? '') !== 'published') {
                    continue;
                }

                $page['path'] = $archive['request'];
                $response = render_page($page);

                if (($response['status'] ?? 200) !== 200) {
                    continue;
                }

                $entries[] = [
                    'name'    => trim($archive['request'], '/') . '/index.html',
                    'content' => static_rewrite_urls((string) $response['body'], $base, $archive['request']),
                ];
            } catch (Throwable $exception) {
                debug_log("static export failed for taxonomy archive '{$archive['request']}': " . $exception->getMessage());
            }
        }
    });

    locale_set_current($oldLocale);

    foreach (export_directory_files(theme('assets')) as $file) {
        $entries[] = [
            'name'   => 'theme/assets/' . substr($file, strlen(theme('assets')) + 1),
            'source' => $file,
        ];
    }

    foreach (export_directory_files(STORAGE_PATH . '/media') as $file) {
        $entries[] = [
            'name'   => 'media/' . substr($file, strlen(STORAGE_PATH . '/media') + 1),
            'source' => $file,
        ];
    }

    // The virtual documents. Served per request on a live site, they would be
    // missing from an export unless they are written out with everything else.
    if (is_file(STORAGE_PATH . '/sitemap.xml')) {
        $entries[] = ['name' => 'sitemap.xml', 'source' => STORAGE_PATH . '/sitemap.xml'];
    }

    if (function_exists('robots_txt')) {
        $entries[] = ['name' => 'robots.txt', 'content' => robots_txt()];
    }

    if (function_exists('seo_manifest_json')) {
        $entries[] = ['name' => 'site.webmanifest', 'content' => seo_manifest_json()];
    }

    return $entries;
}


/**
 * Warm the cache and package it as a zip.
 *
 * @return string Absolute path of the created archive.
 */
function export_static_site(): string
{
    if (!zip_available()) {
        throw new RuntimeException('Static export needs the PHP zip or phar extension, and neither is available.');
    }

    warm_cache();

    $archive = STORAGE_PATH . '/static-site.zip';
    zip_write($archive, static_export_entries());

    return $archive;
}
