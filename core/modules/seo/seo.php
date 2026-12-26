<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| SEO metadata
|--------------------------------------------------------------------------
|
| One place decides what goes in <head>: canonical URL, robots, description,
| Open Graph / Twitter tags and optional JSON-LD. Editors supply values per
| content item; anything they leave blank falls back to sensible defaults.
|
| All values live in the content `meta` JSON, so no schema change was needed.
|
| Recognised keys:
|   seo_title, description, canonical, robots_extra
|   og_title, og_description, og_image, og_type
|   twitter_card, twitter_site
|   excerpt, thumbnail, author, author_image   (theme/presentation keys)
*/

/**
 * The canonical path for the page being rendered.
 *
 * Taxonomy archives come from their term slug; content uses its own URL from
 * the router (which already accounts for prefixes and nesting).
 */
function seo_canonical_path(array $page): string
{
    $settings = load_settings();
    $locale   = (string) ($page['locale'] ?? current_locale());

    // Homepage renders at the site root.
    $homepageId = $settings['homepage_id'] ?? null;
    $isHome     = !empty($page['id']) && $homepageId && (int) $page['id'] === (int) $homepageId;

    if ($isHome) {
        if (!empty($page['locale_fallback']) || $locale === default_locale()) {
            return '/';
        }

        return '/' . trim($locale, '/') . '/';
    }

    if (!empty($page['taxonomy']['slug']) && !empty($page['taxonomy']['taxonomy_type'])) {
        $canonicalLocale = !empty($page['locale_fallback']) ? default_locale() : $locale;

        return '/' . taxonomy_archive_path(
            (string) $page['taxonomy']['taxonomy_type'],
            (string) $page['taxonomy']['slug'],
            $canonicalLocale
        ) . seo_page_suffix();
    }

    // A fallback locale page points at the default-language URL.
    if (!empty($page['locale_fallback']) && ($page['type'] ?? '') !== '') {
        $path = content_path_for_locale($page, default_locale());

        if ($path !== '') {
            return '/' . $path . seo_page_suffix();
        }
    }

    return '/' . trim((string) ($page['path'] ?? $page['slug'] ?? ''), '/') . seo_page_suffix();
}


/**
 * The `?page=N` part of a canonical URL, or '' on the first page.
 *
 * A paged listing is its own canonical URL: pointing pages 2+ at page 1 would
 * tell search engines to drop them from the index. The first page keeps its
 * clean URL.
 */
function seo_page_suffix(): string
{
    $current = pagination_current_page();

    return $current > 1 ? '?page=' . $current : '';
}

/**
 * Open Graph locale values use an underscore between language and region.
 */
function seo_og_locale(string $code): string
{
    return str_replace('-', '_', $code);
}


/**
 * Resolve every SEO value for a page, applying defaults and fallbacks.
 *
 * @return array<string, mixed>
 */
function seo_metadata(array $page): array
{
    $meta      = is_array($page['meta'] ?? null) ? $page['meta'] : [];
    $settings  = load_settings();
    $locale    = (string) ($page['locale'] ?? current_locale());

    $siteTitle = trim((string) localized_setting('site_title', $locale, 'My Site'));
    $pageTitle = trim((string) ($page['title'] ?? ''));

    $suffix = trim((string) localized_setting('seo_title_suffix', $locale, ''));

    // Title: item override, else "Page - Site" (or just the site on the home page).
    $title = trim((string) ($meta['seo_title'] ?? ''));

    if ($title === '') {
        if ($suffix !== '') {
            $title = $pageTitle !== '' ? $pageTitle . ' ' . $suffix : $suffix;
        } else {
            $isHome = empty($page['slug'])
                || (!empty($settings['homepage_id']) && (int) ($page['id'] ?? 0) === (int) $settings['homepage_id']);
            $title  = $isHome || $pageTitle === '' ? $siteTitle : $pageTitle . ' - ' . $siteTitle;
        }
    }

    $description = trim((string) ($meta['description'] ?? $meta['excerpt'] ?? ''));

    // A page with no description of its own borrows the site description.
    if ($description === '') {
        $description = trim((string) localized_setting('site_description', $locale, ''));
    }

    $canonical = trim((string) ($meta['canonical'] ?? ''));

    if ($canonical === '') {
        $canonical = seo_canonical_path($page);
    }

    // og:type by content type, with an override.
    $ogType = trim((string) ($meta['og_type'] ?? ''));

    if ($ogType === '') {
        $ogType = ($page['type'] ?? '') === 'blog_post' ? 'article' : 'website';
    }

    $ogImage = trim((string) ($meta['og_image'] ?? ''));

    if ($ogImage === '') {
        // A media id (integer) or a theme image filename may be configured.
        $defaultImage = trim((string) localized_setting('default_og_image', $locale, ''));
        $ogImage = $defaultImage;
    }

    // An article says when it was published and who wrote it. The page array
    // already carries both, so this needs no extra query.
    $isArticle   = $ogType === 'article';
    $publishedAt = (int) ($page['published_at'] ?? 0);
    $updatedAt   = (int) ($page['updated_at'] ?? 0);
    // The page array carries the item's terms, keyed by taxonomy name.
    $taxonomies  = is_array($page['taxonomies'] ?? null) ? $page['taxonomies'] : [];
    $primaryName = taxonomy_primary_name();

    $section    = '';
    $articleTags = [];

    if ($isArticle) {
        // The primary taxonomy (a category, by default) names the section.
        $section = $primaryName === null ? '' : trim((string) ($taxonomies[$primaryName][0]['name'] ?? ''));

        // A tag-like taxonomy allows several terms per item; its terms become
        // the article's tags.
        foreach (theme_taxonomies() as $name => $config) {
            if (empty($config['multiple'])) {
                continue;
            }

            foreach ($taxonomies[$name] ?? [] as $term) {
                $termName = trim((string) ($term['name'] ?? ''));

                if ($termName !== '') {
                    $articleTags[] = $termName;
                }
            }
        }
    }

    $robots          = seo_robots($page);
    $hreflang        = [];
    $ogLocaleAlternates = [];
    $alternates      = page_locale_alternates($page, $locale);

    // A noindex page, including a fallback page, does not advertise alternates.
    if (!str_contains($robots, 'noindex') && empty($page['locale_fallback'])) {
        $translated = array_values(array_filter(
            $alternates,
            static fn(array $alternate): bool => $alternate['translated']
        ));

        if (count($translated) > 1) {
            foreach ($translated as $alternate) {
                $hreflang[] = ['hreflang' => $alternate['code'], 'href' => $alternate['url']];

                if (!$alternate['current']) {
                    $ogLocaleAlternates[] = seo_og_locale($alternate['code']);
                }
            }

            foreach ($translated as $alternate) {
                if ($alternate['code'] === default_locale()) {
                    $hreflang[] = ['hreflang' => 'x-default', 'href' => $alternate['url']];
                    break;
                }
            }
        }
    }

    return [
        'locale'            => $locale,
        'og_locale'         => seo_og_locale($locale),
        'og_locale_alternates' => $ogLocaleAlternates,
        'hreflang'          => $hreflang,
        'title'             => $title,
        'description'       => $description,
        'canonical'         => absolute_url($canonical),
        'canonical_override'=> trim((string) ($meta['canonical'] ?? '')) !== '' ? '1' : '',
        'robots'            => $robots,
        'og_type'           => $ogType,
        'og_title'          => trim((string) ($meta['og_title'] ?? '')) ?: $title,
        'og_description'    => trim((string) ($meta['og_description'] ?? '')) ?: $description,
        'og_image'          => seo_resolve_image($ogImage),
        'twitter_card'      => trim((string) ($meta['twitter_card'] ?? '')) ?: 'summary_large_image',
        'twitter_site'      => trim((string) ($meta['twitter_site'] ?? $settings['twitter_site'] ?? '')),
        // The creator is the person; the site handle is the fallback.
        'twitter_creator'   => trim((string) ($meta['twitter_creator'] ?? $settings['twitter_site'] ?? '')),
        'site_name'         => $siteTitle,
        'author'            => trim((string) ($meta['author'] ?? '')),
        'article_section'   => $section,
        'article_tags'      => $articleTags,
        'published_time'    => $isArticle && $publishedAt > 0 ? gmdate('c', $publishedAt) : '',
        'modified_time'     => $isArticle && $updatedAt > 0 ? gmdate('c', $updatedAt) : '',
    ];
}


/**
 * Robots directive for a page.
 *
 * Unpublished states are always noindex — an editor cannot override that,
 * because a draft must never be indexed even if it is previewed publicly.
 */
function seo_robots(array $page): string
{
    $status = (string) ($page['status'] ?? 'published');

    if (in_array($status, ['draft', 'scheduled', 'archived'], true)) {
        return 'noindex, nofollow';
    }

    // A not-found response must never be indexed. Its links are still worth
    // following, so this is noindex rather than nofollow.
    if ($status === '404') {
        return 'noindex, follow';
    }

    // A locale page without its own translation mirrors the default-language
    // content; let crawlers follow it but not index it as a separate page.
    if (!empty($page['locale_fallback'])) {
        return 'noindex, follow';
    }

    $meta = is_array($page['meta'] ?? null) ? $page['meta'] : [];
    $extra = trim((string) ($meta['robots_extra'] ?? ''));

    // Allow "noindex" style overrides, but keep the value safe.
    if ($extra !== '' && preg_match('/^[a-z]+(,\s*[a-z]+)*$/', $extra)) {
        return $extra;
    }

    return 'index, follow';
}


/**
 * Turn an og:image value into an absolute URL. Accepts a media id, an
 * absolute URL, or a theme image filename.
 */
function seo_resolve_image(string $value): string
{
    $url = resolve_image_value($value);

    return $url === '' ? '' : absolute_url($url);
}


/**
 * Render the SEO head block.
 */
function seo_head_tags(array $page): string
{
    $seo = seo_metadata($page);

    $head = '';

    $head .= "<title>" . e($seo['title']) . "</title>\n";

    if ($seo['description'] !== '') {
        $head .= "<meta name='description' content='" . e($seo['description']) . "'>\n";
    }

    $head .= "<link rel='canonical' href='" . e($seo['canonical']) . "'>\n";
    $head .= "<meta name='robots' content='" . e($seo['robots']) . "'>\n";

    foreach ($seo['hreflang'] as $alternate) {
        $head .= "<link rel='alternate' hreflang='" . e($alternate['hreflang']) . "' href='" . e($alternate['href']) . "'>\n";
    }

    // Open Graph
    $head .= "<meta property='og:site_name' content='" . e($seo['site_name']) . "'>\n";
    $head .= "<meta property='og:locale' content='" . e($seo['og_locale']) . "'>\n";

    foreach ($seo['og_locale_alternates'] as $alternate) {
        $head .= "<meta property='og:locale:alternate' content='" . e($alternate) . "'>\n";
    }

    $head .= "<meta property='og:type' content='" . e($seo['og_type']) . "'>\n";
    $head .= "<meta property='og:title' content='" . e($seo['og_title']) . "'>\n";
    $head .= "<meta property='og:url' content='" . e($seo['canonical']) . "'>\n";

    if ($seo['og_description'] !== '') {
        $head .= "<meta property='og:description' content='" . e($seo['og_description']) . "'>\n";
    }

    if ($seo['og_image'] !== '') {
        $head .= "<meta property='og:image' content='" . e($seo['og_image']) . "'>\n";
    }

    // Article metadata, for anything a crawler should read as an article.
    if ($seo['og_type'] === 'article') {
        if ($seo['published_time'] !== '') {
            $head .= "<meta property='article:published_time' content='" . e($seo['published_time']) . "'>\n";
        }

        if ($seo['modified_time'] !== '') {
            $head .= "<meta property='article:modified_time' content='" . e($seo['modified_time']) . "'>\n";
        }

        if ($seo['author'] !== '') {
            $head .= "<meta property='article:author' content='" . e($seo['author']) . "'>\n";
        }

        if ($seo['article_section'] !== '') {
            $head .= "<meta property='article:section' content='" . e($seo['article_section']) . "'>\n";
        }

        foreach ($seo['article_tags'] as $tag) {
            $head .= "<meta property='article:tag' content='" . e($tag) . "'>\n";
        }
    }

    // Twitter
    $head .= "<meta name='twitter:card' content='" . e($seo['twitter_card']) . "'>\n";
    $head .= "<meta name='twitter:title' content='" . e($seo['og_title']) . "'>\n";

    if ($seo['og_description'] !== '') {
        $head .= "<meta name='twitter:description' content='" . e($seo['og_description']) . "'>\n";
    }

    if ($seo['og_image'] !== '') {
        $head .= "<meta name='twitter:image' content='" . e($seo['og_image']) . "'>\n";
    }

    if ($seo['twitter_site'] !== '') {
        $head .= "<meta name='twitter:site' content='" . e($seo['twitter_site']) . "'>\n";
    }

    if ($seo['twitter_creator'] !== '') {
        $head .= "<meta name='twitter:creator' content='" . e($seo['twitter_creator']) . "'>\n";
    }

    return $head;
}


/**
 * The JSON-LD declaration from the theme manifest, normalised.
 *
 * `schema => true` keeps the defaults. An array enables JSON-LD and can name
 * the site entity type and page types for content types and layouts. Any
 * other value disables it.
 *
 * @return array{enabled: bool, site_type: string, content_types: array<string, string>, layouts: array<string, string>}
 */
function seo_schema_config(?array $theme = null): array
{
    $theme ??= theme_config();
    $value = $theme['schema'] ?? false;

    $config = [
        'enabled'       => false,
        'site_type'     => 'Organization',
        'content_types' => [],
        'layouts'       => [],
    ];

    if ($value === true) {
        $config['enabled'] = true;

        return $config;
    }

    if (!is_array($value)) {
        return $config;
    }

    $config['enabled'] = true;

    $siteType = $value['site_type'] ?? null;

    if (is_string($siteType) && trim($siteType) !== '') {
        $config['site_type'] = trim($siteType);
    }

    foreach (['content_types', 'layouts'] as $scope) {
        $map = $value[$scope] ?? null;

        if (!is_array($map)) {
            continue;
        }

        foreach ($map as $name => $type) {
            $name = trim((string) $name);
            $type = is_string($type) ? trim($type) : '';

            if ($name !== '' && $type !== '') {
                $config[$scope][$name] = $type;
            }
        }
    }

    return $config;
}


/**
 * The page-level schema.org type, from the theme's content-type/layout map.
 *
 * A layout mapping wins over a content-type mapping. Without a mapping the
 * previous defaults remain: Article for blog posts, WebPage otherwise.
 */
function seo_page_schema_type(array $page, ?array $theme = null): string
{
    $theme ??= theme_config();
    $config = seo_schema_config($theme);
    $layout = theme_page_layout($page, $theme);

    if ($layout !== '' && isset($config['layouts'][$layout])) {
        return $config['layouts'][$layout];
    }

    $contentType = (string) ($page['type'] ?? '');

    if ($contentType !== '' && isset($config['content_types'][$contentType])) {
        return $config['content_types'][$contentType];
    }

    return $contentType === 'blog_post' ? 'Article' : 'WebPage';
}


/**
 * Article-like schema.org types carry author and date properties.
 */
function seo_schema_is_article_type(string $type): bool
{
    return in_array($type, [
        'Article',
        'BlogPosting',
        'NewsArticle',
        'TechArticle',
        'ScholarlyArticle',
        'Report',
        'SocialMediaPosting',
    ], true);
}


/**
 * Component structured data collected for the page being rendered.
 *
 * @return list<array<string, mixed>>
 */
function seo_structured_data_nodes(): array
{
    $nodes = $GLOBALS['cms_structured_data'] ?? [];

    if (!is_array($nodes)) {
        return [];
    }

    return array_values(array_filter($nodes, static fn($node): bool => is_array($node)));
}


/**
 * Clear the component structured data before rendering a page.
 */
function seo_structured_data_reset(): void
{
    $GLOBALS['cms_structured_data'] = [];
}


/**
 * Collect one rendered component's JSON-LD definition.
 *
 * The component's optional `structured_data` closure returns a schema.org
 * node, a list of nodes, or null. Core drops entries without a type and adds
 * @context when it writes the head. Editor previews never contribute.
 *
 * @param array<string, mixed> $component the component spec
 * @param array<string, mixed> $props the resolved props, children included
 * @param array<string, mixed> $page the page being rendered
 */
function seo_collect_component_structured_data(string $name, array $component, array $props, array $page): void
{
    if (!empty($page['editor']) || !seo_schema_config()['enabled']) {
        return;
    }

    $builder = $component['structured_data'] ?? null;

    if ($builder === null) {
        return;
    }

    if (!is_callable($builder)) {
        trigger_error("Component '{$name}' has a structured_data value that is not callable.", E_USER_WARNING);
        return;
    }

    $result = $builder($props, $page);

    if (!is_array($result) || $result === []) {
        return;
    }

    $nodes = isset($result['@type']) || isset($result['@graph']) ? [$result] : $result;

    if (!is_array($GLOBALS['cms_structured_data'] ?? null)) {
        $GLOBALS['cms_structured_data'] = [];
    }

    foreach ($nodes as $node) {
        if (!is_array($node) || (!isset($node['@type']) && !isset($node['@graph']))) {
            continue;
        }

        $GLOBALS['cms_structured_data'][] = $node;
    }
}


/**
 * One JSON-LD script element, with a context when the node has none.
 *
 * @param array<string, mixed> $data
 */
function seo_json_ld_script(array $data): string
{
    if (!isset($data['@context'])) {
        $data = ['@context' => 'https://schema.org'] + $data;
    }

    return "<script type='application/ld+json'>"
        . json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP)
        . "</script>\n";
}


/**
 * The site logo as an absolute URL, from Settings then the manifest fallback.
 */
function seo_site_logo_url(): string
{
    $value = trim((string) get_setting('logo', ''));

    if ($value !== '') {
        return seo_resolve_image($value);
    }

    $fallback = trim((string) (theme_config()['icons']['logo'] ?? ''));

    return $fallback !== '' ? absolute_url(asset($fallback)) : '';
}


/**
 * The postal address configured in Settings, or [] when it is empty.
 *
 * @return array<string, mixed>
 */
function seo_postal_address(): array
{
    $fields = [
        'streetAddress'   => 'business_street',
        'addressLocality' => 'business_locality',
        'addressRegion'   => 'business_region',
        'postalCode'      => 'business_postal_code',
        'addressCountry'  => 'business_country',
    ];
    $address = [];

    foreach ($fields as $property => $setting) {
        $value = trim((string) get_setting($setting, ''));

        if ($value !== '') {
            $address[$property] = $value;
        }
    }

    return $address === [] ? [] : ['@type' => 'PostalAddress'] + $address;
}


/**
 * Profile URLs for sameAs: the configured list plus the site's X handle.
 *
 * @return list<string>
 */
function seo_same_as_urls(): array
{
    $urls = validate_url_lines((string) get_setting('business_same_as', '')) ?? [];
    $handle = ltrim(trim((string) get_setting('twitter_site', '')), '@');

    if ($handle !== '' && preg_match('/^[A-Za-z0-9_]{1,30}$/', $handle)) {
        $urls[] = 'https://x.com/' . $handle;
    }

    return array_values(array_unique($urls));
}


/**
 * OpeningHoursSpecification nodes from the configured opening-hours lines.
 *
 * @return list<array<string, mixed>>
 */
function seo_opening_hours_specification(): array
{
    $entries = opening_hours_parse((string) get_setting('business_opening_hours', ''));

    if ($entries === null || $entries === []) {
        return [];
    }

    $dayNames = [
        'Mo' => 'Monday',
        'Tu' => 'Tuesday',
        'We' => 'Wednesday',
        'Th' => 'Thursday',
        'Fr' => 'Friday',
        'Sa' => 'Saturday',
        'Su' => 'Sunday',
    ];
    $specifications = [];

    foreach ($entries as $entry) {
        $daysOfWeek = [];

        foreach ($entry['days'] as $day) {
            if (isset($dayNames[$day])) {
                $daysOfWeek[] = 'https://schema.org/' . $dayNames[$day];
            }
        }

        if ($daysOfWeek === []) {
            continue;
        }

        $specifications[] = [
            '@type'    => 'OpeningHoursSpecification',
            'dayOfWeek' => $daysOfWeek,
            'opens'    => $entry['opens'],
            'closes'   => $entry['closes'],
        ];
    }

    return $specifications;
}


function seo_organization_id(): string
{
    return site_origin() . '/#organization';
}


function seo_website_id(): string
{
    return site_origin() . '/#website';
}


/**
 * The homepage's site entity, with the details configured in Settings.
 *
 * @return array<string, mixed>
 */
function seo_site_entity_node(array $seo, array $schema): array
{
    $node = [
        '@context' => 'https://schema.org',
        '@type'    => $schema['site_type'],
        '@id'      => seo_organization_id(),
        'name'     => $seo['site_name'],
        'url'      => site_origin() . '/',
    ];

    $description = trim((string) localized_setting('site_description', (string) ($seo['locale'] ?? current_locale()), ''));

    if ($description !== '') {
        $node['description'] = $description;
    }

    $logo = seo_site_logo_url();

    if ($logo !== '') {
        $node['logo'] = ['@type' => 'ImageObject', 'url' => $logo];
    }

    $emails = trim((string) get_setting('contact_email', ''));

    if ($emails !== '') {
        $email = trim(explode(',', $emails)[0]);

        if (validate_email($email)) {
            $node['email'] = $email;
        }
    }

    $phone = trim((string) get_setting('business_phone', ''));

    if ($phone !== '') {
        $node['telephone'] = $phone;
    }

    $address = seo_postal_address();

    if ($address !== []) {
        $node['address'] = $address;
    }

    $sameAs = seo_same_as_urls();

    if ($sameAs !== []) {
        $node['sameAs'] = $sameAs;
    }

    if ($schema['site_type'] !== 'Organization') {
        $hours = seo_opening_hours_specification();

        if ($hours !== []) {
            $node['openingHoursSpecification'] = $hours;
        }
    }

    return $node;
}


/**
 * The WebSite entity for the homepage.
 *
 * @return array<string, mixed>
 */
function seo_website_node(array $seo): array
{
    return [
        '@context'  => 'https://schema.org',
        '@type'     => 'WebSite',
        '@id'       => seo_website_id(),
        'name'      => $seo['site_name'],
        'url'       => site_origin() . '/',
        'inLanguage' => $seo['locale'],
        'publisher' => ['@id' => seo_organization_id()],
    ];
}


/**
 * The publisher reference embedded in an Article.
 *
 * @return array<string, mixed>
 */
function seo_publisher_node(array $seo, array $schema): array
{
    $node = [
        '@type' => $schema['site_type'],
        '@id'   => seo_organization_id(),
        'name'  => $seo['site_name'],
        'url'   => site_origin() . '/',
    ];

    $logo = seo_site_logo_url();

    if ($logo !== '') {
        $node['logo'] = ['@type' => 'ImageObject', 'url' => $logo];
    }

    return $node;
}


/**
 * Optional JSON-LD structured data for a page.
 *
 * Only emitted when the theme enables it (`'schema' => true` in theme.php, or
 * an array with page-type and site-type mappings).
 */
function seo_json_ld(array $page, ?array $theme = null): string
{
    $theme ??= theme_config();
    $schema = seo_schema_config($theme);

    if (!$schema['enabled']) {
        return '';
    }

    $seo  = seo_metadata($page);
    $type = seo_page_schema_type($page, $theme);

    $data = [
        '@context' => 'https://schema.org',
        '@type'    => $type,
        'name'     => $seo['title'],
        'url'      => $seo['canonical'],
        'inLanguage' => $seo['locale'],
    ];

    if ($seo['description'] !== '') {
        $data['description'] = $seo['description'];
    }

    if ($seo['og_image'] !== '') {
        $data['image'] = $seo['og_image'];
    }

    $meta = is_array($page['meta'] ?? null) ? $page['meta'] : [];

    if (seo_schema_is_article_type($type)) {
        $headline = trim((string) ($page['title'] ?? ''));

        $data['headline'] = $headline !== '' ? $headline : $seo['title'];
        $data['publisher'] = seo_publisher_node($seo, $schema);
        $data['mainEntityOfPage'] = [
            '@type' => 'WebPage',
            '@id'   => $seo['canonical'],
        ];

        if ($seo['article_section'] !== '') {
            $data['articleSection'] = $seo['article_section'];
        }

        if (!empty($seo['article_tags'])) {
            $data['keywords'] = implode(', ', $seo['article_tags']);
        }

        if (!empty($meta['author'])) {
            $data['author'] = ['@type' => 'Person', 'name' => (string) $meta['author']];
        }

        if (!empty($page['published_at'])) {
            $data['datePublished'] = gmdate('c', (int) $page['published_at']);
        }

        if (!empty($page['updated_at'])) {
            $data['dateModified'] = gmdate('c', (int) $page['updated_at']);
        }
    }

    $out = seo_json_ld_script($data);

    foreach (seo_structured_data_nodes() as $node) {
        $out .= seo_json_ld_script($node);
    }

    // The homepage also identifies the organisation behind the site, which is
    // what a brochure site's structured data is mostly for.
    $settings = load_settings();

    if (!empty($settings['homepage_id']) && (int) ($page['id'] ?? 0) === (int) $settings['homepage_id']) {
        $out .= seo_json_ld_script(seo_website_node($seo));
        $out .= seo_json_ld_script(seo_site_entity_node($seo, $schema));
    }

    return $out;
}


/*
|--------------------------------------------------------------------------
| Editor input
|--------------------------------------------------------------------------
*/

/**
 * Every SEO/social field the editor can set, with its input type and limits.
 *
 * @return array<string, array{type: string, label: string, max?: int, help?: string}>
 */
function seo_editable_fields(): array
{
    return [
        'seo_title'       => ['type' => 'text',     'label' => 'SEO title',        'max' => 70,  'help' => 'Shown in the browser tab and search results. Falls back to the title.', 'group' => 'search'],
        'description'     => ['type' => 'textarea', 'label' => 'Meta description', 'max' => 160, 'help' => 'Roughly 160 characters.', 'group' => 'search'],
        'canonical'       => ['type' => 'text',     'label' => 'Canonical URL',    'help' => 'Only needed when this content duplicates another URL.', 'group' => 'search'],
        'og_title'        => ['type' => 'text',     'label' => 'Social title',     'max' => 70, 'group' => 'social'],
        'og_description'  => ['type' => 'textarea', 'label' => 'Social description', 'max' => 200, 'group' => 'social'],
        'og_image'        => ['type' => 'media',    'label' => 'Social image',     'help' => 'Used for Open Graph and Twitter cards.', 'group' => 'social'],
        'author'          => ['type' => 'text',     'label' => 'Author',           'max' => 70, 'help' => 'Shown on the post and in article metadata.', 'group' => 'social'],
        'twitter_site'    => ['type' => 'text',     'label' => 'Twitter/X handle', 'max' => 30, 'help' => 'Optional, e.g. @example. Falls back to the site handle in Settings.', 'group' => 'social'],
        'twitter_creator' => ['type' => 'text',     'label' => 'Twitter/X creator', 'max' => 30, 'help' => 'The writer, when that is not the site account. e.g. @example.', 'group' => 'social'],
    ];
}


/**
 * The editor's fields grouped into the cards it shows, in order.
 *
 * `group` on a field is which card it belongs to; this is the one place that
 * decides what those cards are called and how they are ordered. A field with
 * no group — or one this does not know — joins the last card, so a field in
 * seo_editable_fields() can never be silently dropped from the form.
 *
 * @return list<array{key: string, label: string, fields: array<string, array<string, mixed>>}>
 */
function seo_editable_field_groups(): array
{
    $grouped = [
        'search' => ['key' => 'search', 'label' => 'Search', 'fields' => []],
        'social' => ['key' => 'social', 'label' => 'Social', 'fields' => []],
    ];

    foreach (seo_editable_fields() as $name => $field) {
        $group = (string) ($field['group'] ?? '');

        if (!isset($grouped[$group])) {
            $group = array_key_last($grouped);
        }

        $grouped[$group]['fields'][$name] = $field;
    }

    return array_values($grouped);
}


/**
 * Normalise the posted SEO fields into the content meta array.
 *
 * @param array<string, mixed> $post  Typically $_POST
 * @param array<string, mixed> $meta  Existing meta (updated in place and returned)
 * @return array<string, mixed>
 */
function seo_collect_meta(array $post, array $meta): array
{
    foreach (seo_editable_fields() as $key => $field) {
        $value = $post['meta_' . $key] ?? null;

        // Fields the form did not submit are left untouched (e.g. partial saves).
        if ($value === null) {
            continue;
        }

        $value = is_string($value) ? trim($value) : '';

        if ($value === '') {
            unset($meta[$key]);
            continue;
        }

        $max = (int) ($field['max'] ?? 0);

        if ($max > 0 && mb_strlen($value) > $max) {
            $value = mb_substr($value, 0, $max);
        }

        $meta[$key] = $value;
    }

    return $meta;
}


/**
 * Canonical URLs must be absolute http(s); anything else is rejected.
 */
function seo_validate_canonical(string $value): bool
{
    if ($value === '') {
        return true;
    }

    if (!validate_url($value)) {
        return false;
    }

    // Same-origin only: a canonical pointing at a different domain is almost
    // always a mistake for a single-site CMS.
    $host = parse_url($value, PHP_URL_HOST);
    $siteHost = parse_url(site_origin(), PHP_URL_HOST);

    return $host !== null && $siteHost !== null && strcasecmp($host, $siteHost) === 0;
}
