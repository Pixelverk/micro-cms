<?php
declare(strict_types=1);

/**
 * Generate sitemap XML from database content.
 *
 * Only published, due content is listed — drafts, scheduled and archived
 * items must never be advertised to crawlers.
 */
function generate_sitemap(): string
{
    $theme     = theme_config();
    $settings  = load_settings();
    $types     = array_keys($theme['content_types'] ?? []);
    $homepageId = $settings['homepage_id'] ?? null;

    // Canonical origin, from the site_url setting or the current request.
    $baseUrl = site_origin();

    $pdo  = db();
    $urls = [];
    $now  = time();

    foreach ($types as $type) {
        $stmt = $pdo->prepare("
            SELECT id, type, slug, parent_id, meta, updated_at, published_at
            FROM content
            WHERE type = :type
              AND status = 'published'
              AND published_at IS NOT NULL
              AND published_at <= :now
              AND deleted_at IS NULL
        ");
        $stmt->execute(['type' => $type, 'now' => $now]);

        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $row['id']        = (int) $row['id'];
            $row['type']      = (string) $row['type'];
            $row['parent_id'] = $row['parent_id'] !== null ? (int) $row['parent_id'] : null;

            $meta = json_decode((string) ($row['meta'] ?? ''), true);
            $entries = [];

            // A page's own robots override decides whether its URL is listed.
            // The default row keeps the long-standing published-at lastmod.
            $robots = seo_robots(['status' => 'published', 'meta' => is_array($meta) ? $meta : []]);

            if (!str_contains($robots, 'noindex')) {
                $entries[default_locale()] = [
                    'loc'     => sitemap_content_url($row, default_locale(), (int) $homepageId, $baseUrl),
                    'lastmod' => date('Y-m-d', (int) ($row['published_at'] ?: $row['updated_at'])),
                ];
            }

            // Only real translations are listed; fallback locale URLs stay out.
            // Each translated row carries its own updated timestamp.
            foreach (site_locales() as $code => $label) {
                if ($code === default_locale()) {
                    continue;
                }

                $translation = content_translation((int) $row['id'], $code);

                if ($translation === null) {
                    continue;
                }

                $translatedRobots = seo_robots([
                    'status' => 'published',
                    'meta'   => $translation['meta'],
                ]);

                if (str_contains($translatedRobots, 'noindex')) {
                    continue;
                }

                $entries[$code] = [
                    'loc'     => sitemap_content_url($row, $code, (int) $homepageId, $baseUrl),
                    'lastmod' => date('Y-m-d', (int) ($translation['updated_at'] ?: $translation['created_at'])),
                ];
            }

            if ($entries === []) {
                continue;
            }

            $alternates = [];

            if (count($entries) > 1) {
                foreach ($entries as $code => $entry) {
                    $alternates[] = ['hreflang' => $code, 'href' => $entry['loc']];
                }

                if (isset($entries[default_locale()])) {
                    $alternates[] = ['hreflang' => 'x-default', 'href' => $entries[default_locale()]['loc']];
                }
            }

            foreach ($entries as $entry) {
                $urls[] = [
                    'loc'        => $entry['loc'],
                    'lastmod'    => $entry['lastmod'],
                    'changefreq' => 'weekly',
                    'priority'   => $type === 'page' ? '1.0' : '0.7',
                    'alternates' => $alternates,
                ];
            }
        }
    }

    // Taxonomy archives: a declared taxonomy's terms that have at least one
    // published item. An empty archive is not advertised.
    foreach (array_keys(theme_taxonomies()) as $taxonomyName) {
        $stmt = $pdo->prepare("
            SELECT t.id, t.slug, t.updated_at
            FROM taxonomy t
            WHERE t.taxonomy_type = :type
              AND EXISTS (
                  SELECT 1
                  FROM taxonomy_term_relationships r
                  INNER JOIN content c ON c.id = r.content_id AND c.type = r.content_type
                  WHERE r.taxonomy_id = t.id
                    AND c.status = 'published'
                    AND c.published_at IS NOT NULL
                    AND c.published_at <= :now
                    AND c.deleted_at IS NULL
              )
            ORDER BY t.slug
        ");
        $stmt->execute(['type' => $taxonomyName, 'now' => $now]);

        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $term) {
            $entries = [
                default_locale() => [
                    'loc'     => $baseUrl . '/' . taxonomy_archive_path($taxonomyName, (string) $term['slug'], default_locale()) . '/',
                    'lastmod' => date('Y-m-d', (int) $term['updated_at']),
                ],
            ];

            foreach (site_locales() as $code => $label) {
                if ($code === default_locale()) {
                    continue;
                }

                $translation = taxonomy_translation((int) $term['id'], (string) $code);

                if ($translation === null) {
                    continue;
                }

                $entries[(string) $code] = [
                    'loc'     => $baseUrl . '/' . taxonomy_archive_path($taxonomyName, (string) $translation['slug'], (string) $code) . '/',
                    'lastmod' => date('Y-m-d', (int) ($translation['updated_at'] ?: $translation['created_at'])),
                ];
            }

            $alternates = [];

            if (count($entries) > 1) {
                foreach ($entries as $code => $entry) {
                    $alternates[] = ['hreflang' => (string) $code, 'href' => $entry['loc']];
                }

                if (isset($entries[default_locale()])) {
                    $alternates[] = ['hreflang' => 'x-default', 'href' => $entries[default_locale()]['loc']];
                }
            }

            foreach ($entries as $entry) {
                $urls[] = [
                    'loc'        => $entry['loc'],
                    'lastmod'    => $entry['lastmod'],
                    'changefreq' => 'weekly',
                    'priority'   => '0.5',
                    'alternates' => $alternates,
                ];
            }
        }
    }

    $hasAlternates = false;

    foreach ($urls as $u) {
        if (!empty($u['alternates'])) {
            $hasAlternates = true;
            break;
        }
    }

    $namespaces = 'xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"';

    if ($hasAlternates) {
        $namespaces .= ' xmlns:xhtml="http://www.w3.org/1999/xhtml"';
    }

    $xml = new SimpleXMLElement('<?xml version="1.0" encoding="UTF-8"?><urlset ' . $namespaces . '/>');

    foreach ($urls as $u) {
        $url = $xml->addChild('url');
        $url->addChild('loc', htmlspecialchars($u['loc'], ENT_XML1));
        $url->addChild('lastmod', $u['lastmod']);
        $url->addChild('changefreq', $u['changefreq']);
        $url->addChild('priority', $u['priority']);

        foreach ($u['alternates'] ?? [] as $alternate) {
            $link = $url->addChild('xhtml:link', null, 'http://www.w3.org/1999/xhtml');
            $link->addAttribute('rel', 'alternate');
            $link->addAttribute('hreflang', (string) $alternate['hreflang']);
            $link->addAttribute('href', (string) $alternate['href']);
        }
    }

    return $xml->asXML() ?: '';
}

/**
 * The sitemap URL for a content row in one locale.
 *
 * The homepage is the locale root; everything else uses its localized path,
 * including type prefixes and localized ancestors.
 */
function sitemap_content_url(array $row, string $locale, int $homepageId, string $baseUrl): string
{
    if ($homepageId > 0 && (int) ($row['id'] ?? 0) === $homepageId) {
        return $baseUrl . '/' . ($locale === default_locale() ? '' : $locale . '/');
    }

    $path = content_path_for_locale($row, $locale);

    return $baseUrl . '/' . ($path !== '' ? $path . '/' : '');
}

/**
 * Save sitemap to storage.
 */
function save_sitemap(): void
{
    $xml = generate_sitemap();
    file_put_contents(STORAGE_PATH . '/sitemap.xml', $xml);
}
