<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| SEO metadata
|--------------------------------------------------------------------------
*/

require __DIR__ . '/bootstrap.php';
test_fresh_database();

/**
 * A page array shaped like the router's output.
 */
function seo_page(array $overrides = []): array
{
    return array_merge([
        'id'           => 100,
        'type'         => 'page',
        'slug'         => 'about',
        'path'         => 'about',
        'title'        => 'About Us',
        'status'       => 'published',
        'meta'         => [],
        'published_at' => 1_800_000_000,
        'updated_at'   => 1_800_000_000,
    ], $overrides);
}

function seo_reset_settings(): void
{
    foreach (['site_url', 'seo_title_suffix', 'default_og_image', 'twitter_site', 'site_title'] as $key) {
        db()->prepare("DELETE FROM settings WHERE `key` = :key")->execute(['key' => $key]);
    }

    set_setting('site_title', 'Micro CMS Demo');
    settings_cache_clear();
}

seo_reset_settings();

/**
 * Run a test with temporary settings, restoring every row afterwards.
 *
 * @param array<string, mixed> $values
 */
function seo_with_settings(array $values, callable $body): void
{
    $old = load_settings();

    try {
        foreach ($values as $key => $value) {
            set_setting((string) $key, $value);
        }

        settings_cache_clear();
        $body();
    } finally {
        foreach ($values as $key => $value) {
            if (array_key_exists($key, $old)) {
                set_setting((string) $key, $old[$key]);
            } else {
                db()->prepare('DELETE FROM settings WHERE `key` = :key')->execute(['key' => $key]);
            }
        }

        settings_cache_clear();
        site_origin(true);
    }
}

t('site_origin() prefers the setting, then the request', function () {
    set_setting('site_url', 'https://example.com/');
    assert_eq('https://example.com', site_origin(), 'trailing slash is trimmed');

    // Without the setting it falls back to the request. site_origin()
    // memoises per request, so each case needs its own process.
    [$plain] = test_php([
        'db()->prepare("DELETE FROM settings WHERE `key` = \'site_url\'")->execute();',
        'settings_cache_clear();',
        '$_SERVER["HTTP_HOST"] = "cms.test";',
        'unset($_SERVER["HTTPS"]);',
        'echo site_origin();',
    ]);
    assert_contains('http://cms.test', implode("\n", $plain), 'plain requests produce http URLs');

    [$secure] = test_php([
        'db()->prepare("DELETE FROM settings WHERE `key` = \'site_url\'")->execute();',
        'settings_cache_clear();',
        '$_SERVER["HTTP_HOST"] = "cms.test";',
        '$_SERVER["HTTPS"] = "on";',
        'echo site_origin();',
    ]);
    assert_contains('https://cms.test', implode("\n", $secure), 'HTTPS requests produce https URLs');

    set_setting('site_url', 'https://example.com');
    settings_cache_clear();
});

t('a hostile Host header cannot escape the site URL', function () {
    [$output] = test_php([
        '$_SERVER["HTTP_HOST"] = "evil.com/x?y";',
        'echo site_origin();',
    ]);

    assert_not_contains('evil.com/x?y', implode("\n", $output), 'host header is validated');
});

t('absolute_url() builds absolute URLs from paths', function () {
    set_setting('site_url', 'https://example.com');
    settings_cache_clear();

    assert_eq('https://example.com/about', absolute_url('/about'));
    assert_eq('https://example.com/about', absolute_url('about'));
    assert_eq('https://example.com/', absolute_url(''));
    assert_eq('https://other.test/x', absolute_url('https://other.test/x'), 'absolute URLs pass through');
});

t('titles fall back from SEO title to page title to site title', function () {
    seo_reset_settings();

    $seo = seo_metadata(seo_page());
    assert_eq('About Us - Micro CMS Demo', $seo['title']);

    // Item override wins.
    $seo = seo_metadata(seo_page(['meta' => ['seo_title' => 'Custom SEO Title']]));
    assert_eq('Custom SEO Title', $seo['title']);

    // A configured suffix replaces the "Page - Site" pattern.
    set_setting('seo_title_suffix', '| Acme');
    settings_cache_clear();
    $seo = seo_metadata(seo_page());
    assert_eq('About Us | Acme', $seo['title']);

    // The homepage uses the site title alone.
    $seo = seo_metadata(seo_page(['slug' => '', 'path' => '', 'title' => 'Home']));
    assert_true(str_contains($seo['title'], 'Acme'), 'homepage title carries the suffix');

    db()->prepare("DELETE FROM settings WHERE `key` = 'seo_title_suffix'")->execute();
    settings_cache_clear();
});

t('canonical URLs are absolute and derived from the page path', function () {
    set_setting('site_url', 'https://example.com');
    settings_cache_clear();

    assert_eq('https://example.com/about', seo_metadata(seo_page())['canonical']);

    // An explicit canonical wins.
    $seo = seo_metadata(seo_page(['meta' => ['canonical' => 'https://example.com/about-us']]));
    assert_eq('https://example.com/about-us', $seo['canonical']);

    // Taxonomy archives are addressable.
    $seo = seo_metadata(seo_page([
        'taxonomy' => ['taxonomy_type' => 'category', 'slug' => 'news'],
        'path'     => 'category/news',
    ]));
    assert_eq('https://example.com/category/news', $seo['canonical']);
});

t('the homepage canonical is the site root', function () {
    set_setting('site_url', 'https://example.com');
    settings_cache_clear();

    $homepageId = (int) get_setting('homepage_id', 0);
    assert_true($homepageId > 0, 'the demo site has a homepage');

    $seo = seo_metadata(seo_page(['id' => $homepageId, 'slug' => 'home', 'path' => 'home']));
    assert_eq('https://example.com/', $seo['canonical']);
});

t('locale pages carry canonical, hreflang, og locale and inLanguage metadata', function () {
    $oldLocales = get_setting('locales');
    $oldSiteUrl = get_setting('site_url');
    $oldLocale  = current_locale();
    $sourceId = 0;
    $fallbackId = 0;
    $translationId = 0;

    set_setting('site_url', 'https://example.com');
    set_setting('locales', [
        ['code' => 'en', 'label' => 'English'],
        ['code' => 'sv', 'label' => 'Svenska'],
    ]);
    locale_set_current('en');

    try {
        $sourceId = seed_content([
            'slug'         => 'seo-locale-source',
            'title'        => 'SEO Locale Source',
            'status'       => 'published',
            'published_at' => time() - 10,
        ]);
        $fallbackId = seed_content([
            'slug'         => 'seo-locale-fallback',
            'title'        => 'SEO Locale Fallback',
            'status'       => 'published',
            'published_at' => time() - 10,
        ]);
        $translationId = seed_content_translation($sourceId, 'sv', [
            'title' => 'SEO Locale Source SV',
            'slug'  => 'seo-locale-source-sv',
        ]);

        $default   = load_content_by_slug('seo-locale-source');
        $translated = load_content_by_slug('seo-locale-source-sv', null, 'sv');
        $fallback  = load_content_by_slug('seo-locale-fallback', null, 'sv');

        assert_true(is_array($default) && is_array($translated) && is_array($fallback), 'the fixture pages resolve');

        $seo = seo_metadata($default);
        assert_eq('https://example.com/seo-locale-source', $seo['canonical']);
        assert_eq([
            ['hreflang' => 'en', 'href' => 'https://example.com/seo-locale-source/'],
            ['hreflang' => 'sv', 'href' => 'https://example.com/sv/seo-locale-source-sv/'],
            ['hreflang' => 'x-default', 'href' => 'https://example.com/seo-locale-source/'],
        ], $seo['hreflang']);
        assert_eq('en', $seo['og_locale']);
        assert_eq(['sv'], $seo['og_locale_alternates']);
        assert_contains("link rel='alternate' hreflang='sv' href='https://example.com/sv/seo-locale-source-sv/'", seo_head_tags($default));
        assert_contains("<meta property='og:locale' content='en'>", seo_head_tags($default));
        assert_contains("<meta property='og:locale:alternate' content='sv'>", seo_head_tags($default));
        assert_contains('"inLanguage":"en"', seo_json_ld($default));

        $seoSv = seo_metadata($translated);
        assert_eq('https://example.com/sv/seo-locale-source-sv', $seoSv['canonical']);
        assert_eq('sv', $seoSv['og_locale']);
        assert_eq(['en'], $seoSv['og_locale_alternates']);
        assert_eq([
            ['hreflang' => 'en', 'href' => 'https://example.com/seo-locale-source/'],
            ['hreflang' => 'sv', 'href' => 'https://example.com/sv/seo-locale-source-sv/'],
            ['hreflang' => 'x-default', 'href' => 'https://example.com/seo-locale-source/'],
        ], $seoSv['hreflang']);
        assert_contains('"inLanguage":"sv"', seo_json_ld($translated));

        $seoFallback = seo_metadata($fallback);
        assert_eq('https://example.com/seo-locale-fallback', $seoFallback['canonical'], 'a fallback canonical is the default URL');
        assert_eq('noindex, follow', $seoFallback['robots']);
        assert_eq([], $seoFallback['hreflang'], 'fallback pages carry no hreflang set');
        assert_eq('sv', $seoFallback['og_locale']);
        assert_eq([], $seoFallback['og_locale_alternates']);
        assert_not_contains("hreflang='", seo_head_tags($fallback), 'fallback pages omit alternate links');
    } finally {
        if ($translationId > 0) {
            db()->prepare("DELETE FROM content_translations WHERE id = :id")->execute(['id' => $translationId]);
        }

        foreach ([$sourceId, $fallbackId] as $id) {
            if ($id > 0) {
                db()->prepare("DELETE FROM content WHERE id = :id")->execute(['id' => $id]);
            }
        }

        foreach (['locales' => $oldLocales, 'site_url' => $oldSiteUrl] as $key => $value) {
            if ($value === null) {
                db()->prepare("DELETE FROM settings WHERE `key` = :key")->execute(['key' => $key]);
            } else {
                set_setting($key, $value);
            }
        }

        locale_set_current($oldLocale);
    }
});

t('localized site settings drive SEO values and the manifest stays default-language', function () {
    load_settings(true);

    $oldLocales      = get_setting('locales');
    $oldLocale       = current_locale();
    $oldTitle        = get_setting('site_title');
    $oldDescription  = get_setting('site_description');
    $oldSuffix       = get_setting('seo_title_suffix');
    $oldSharedImage  = get_setting('default_og_image');
    $oldLocalized    = get_setting('localized_site_settings');
    $oldLocalizedImg = get_setting('localized_default_og_images');

    set_setting('locales', [
        ['code' => 'en', 'label' => 'English'],
        ['code' => 'sv', 'label' => 'Svenska'],
    ]);
    set_setting('site_title', 'Shared Site');
    set_setting('site_description', 'Shared description');
    set_setting('seo_title_suffix', '');
    set_setting('default_og_image', 'https://example.com/shared-og.jpg');
    set_setting('localized_site_settings', [
        'sv' => [
            'site_title'       => 'Delad webbplats',
            'site_description' => 'Svensk beskrivning',
        ],
    ]);
    set_setting('localized_default_og_images', [
        'sv' => 'https://example.com/svensk-og.jpg',
    ]);
    locale_set_current('en');

    try {
        $en = seo_metadata([
            'id' => 0, 'type' => 'page', 'slug' => 'd8-site-settings', 'path' => 'd8-site-settings',
            'title' => 'Sida', 'status' => 'published', 'meta' => [], 'locale' => 'en',
        ]);
        $sv = seo_metadata([
            'id' => 0, 'type' => 'page', 'slug' => 'd8-site-settings', 'path' => 'd8-site-settings',
            'title' => 'Sida', 'status' => 'published', 'meta' => [], 'locale' => 'sv',
        ]);

        assert_eq('Sida - Shared Site', $en['title'], 'the default locale uses the shared title');
        assert_eq('Sida - Delad webbplats', $sv['title'], 'the locale override replaces the site title');
        assert_eq('Shared Site', $en['site_name']);
        assert_eq('Delad webbplats', $sv['site_name']);
        assert_eq('Shared description', $en['description']);
        assert_eq('Svensk beskrivning', $sv['description']);
        assert_eq('https://example.com/shared-og.jpg', $en['og_image']);
        assert_eq('https://example.com/svensk-og.jpg', $sv['og_image']);

        set_setting('seo_title_suffix', '| Shared');
        set_setting('localized_site_settings', [
            'sv' => [
                'site_title'       => 'Delad webbplats',
                'site_description' => 'Svensk beskrivning',
                'seo_title_suffix' => '| Svensk',
            ],
        ]);

        $en = seo_metadata([
            'id' => 0, 'type' => 'page', 'slug' => 'd8-site-settings', 'path' => 'd8-site-settings',
            'title' => 'Sida', 'status' => 'published', 'meta' => [], 'locale' => 'en',
        ]);
        $sv = seo_metadata([
            'id' => 0, 'type' => 'page', 'slug' => 'd8-site-settings', 'path' => 'd8-site-settings',
            'title' => 'Sida', 'status' => 'published', 'meta' => [], 'locale' => 'sv',
        ]);

        assert_eq('Sida | Shared', $en['title'], 'the shared title suffix still applies');
        assert_eq('Sida | Svensk', $sv['title'], 'the localized title suffix applies to its locale');

        locale_set_current('sv');
        $manifest = seo_manifest();

        assert_eq('Shared Site', $manifest['name'], 'the global manifest uses the default language');
        assert_eq('Shared description', $manifest['description'], 'and its description');
    } finally {
        foreach ([
            'locales'                     => $oldLocales,
            'site_title'                  => $oldTitle,
            'site_description'            => $oldDescription,
            'seo_title_suffix'            => $oldSuffix,
            'default_og_image'            => $oldSharedImage,
            'localized_site_settings'     => $oldLocalized,
            'localized_default_og_images' => $oldLocalizedImg,
        ] as $key => $value) {
            if ($value === null) {
                db()->prepare("DELETE FROM settings WHERE `key` = :key")->execute(['key' => $key]);
            } else {
                set_setting($key, $value);
            }
        }

        locale_set_current($oldLocale);
        settings_cache_clear();
    }
});

t('unpublished states are always noindex', function () {
    foreach (['draft', 'scheduled', 'archived'] as $status) {
        assert_eq('noindex, nofollow', seo_metadata(seo_page(['status' => $status]))['robots']);
    }

    assert_eq('index, follow', seo_metadata(seo_page())['robots']);
});

t('a stored robots override is honoured but an editor cannot index a draft', function () {
    // The editor offers no robots field: this is meta an import or an older
    // save left behind. It is still honoured, and still kept safe.
    assert_true(!isset(seo_editable_fields()['robots_extra']), 'the editor does not offer the override');

    $seo = seo_metadata(seo_page(['meta' => ['robots_extra' => 'noindex, follow']]));
    assert_eq('noindex, follow', $seo['robots']);

    // Garbage is ignored rather than emitted into the head.
    $seo = seo_metadata(seo_page(['meta' => ['robots_extra' => 'index; DROP TABLE']]));
    assert_eq('index, follow', $seo['robots']);

    // A draft stays noindex whatever the override says.
    $seo = seo_metadata(seo_page(['status' => 'draft', 'meta' => ['robots_extra' => 'index, follow']]));
    assert_eq('noindex, nofollow', $seo['robots']);
});

t('a 404 response is noindex but followable', function () {
    $seo = seo_metadata(seo_page(['status' => '404']));

    assert_contains('noindex', $seo['robots']);
    assert_contains('follow', $seo['robots']);

    // A stored override cannot make a 404 indexable either.
    $seo = seo_metadata(seo_page(['status' => '404', 'meta' => ['robots_extra' => 'index, follow']]));
    assert_contains('noindex', $seo['robots']);
});

t('og:type follows the content type', function () {
    assert_eq('website', seo_metadata(seo_page())['og_type']);
    assert_eq('article', seo_metadata(seo_page(['type' => 'blog_post']))['og_type']);
    assert_eq('product', seo_metadata(seo_page(['meta' => ['og_type' => 'product']]))['og_type']);
});

t('social values fall back to the title and description', function () {
    $seo = seo_metadata(seo_page([
        'meta' => ['seo_title' => 'SEO Title', 'description' => 'A description'],
    ]));

    assert_eq('SEO Title', $seo['og_title'], 'og:title falls back to the SEO title');
    assert_eq('A description', $seo['og_description']);
    assert_eq('summary_large_image', $seo['twitter_card']);
});

t('the social image resolves from a media id or a URL', function () {
    set_setting('site_url', 'https://example.com');

    // A bare filename is not an image, so there is nothing to share
    assert_eq('', seo_resolve_image('hero.png'));

    // Absolute URL passes through
    assert_eq('https://cdn.test/x.jpg', seo_resolve_image('https://cdn.test/x.jpg'));

    // Media id resolves through media_url()
    $base = '2026/03/seo00001';
    $now = time();
    db()->prepare("
        INSERT INTO media (original_name, base_path, mime_type, original_size, width, height,
                           sizes_json, formats_json, created_at, updated_at)
        VALUES ('og.jpg', :base, 'image/jpeg', 100, 1200, 630, '{}', :formats, :now, :now)
    ")->execute([
        'base'    => $base,
        'formats' => json_encode(['jpg' => ["{$base}/og-1200.jpg"]]),
        'now'     => $now,
    ]);
    $mediaId = (int) db()->lastInsertId();

    assert_eq("https://example.com/media/{$base}/og-1200.jpg", seo_resolve_image((string) $mediaId));

    assert_eq('', seo_resolve_image(''), 'blank stays blank');
});

t('seo_head_tags() emits a complete, escaped head block', function () {
    set_setting('site_url', 'https://example.com');
    settings_cache_clear();

    $page = seo_page([
        'meta' => [
            'seo_title'   => 'About <Us>',
            'description' => 'All about "us" & more',
            'og_image'    => 'https://example.com/og.jpg',
        ],
    ]);

    $html = seo_head_tags($page);

    assert_contains('<title>About &lt;Us&gt;</title>', $html, 'titles are escaped');
    assert_contains("rel='canonical' href='https://example.com/about'", $html);
    assert_contains("name='robots' content='index, follow'", $html);
    assert_contains("property='og:title' content='About &lt;Us&gt;'", $html);
    assert_contains("property='og:url' content='https://example.com/about'", $html);
    assert_contains("property='og:image' content='https://example.com/og.jpg'", $html);
    assert_contains("name='twitter:card'", $html);
    assert_contains('&quot;us&quot; &amp; more', $html, 'descriptions are escaped');
    assert_not_contains('<Us>', $html, 'raw markup never leaks into an attribute');
});

t('empty optional fields are omitted rather than emitted blank', function () {
    seo_reset_settings();
    set_setting('site_url', 'https://example.com');
    settings_cache_clear();

    $html = seo_head_tags(seo_page());

    assert_not_contains("name='description'", $html, 'no empty description tag');
    assert_not_contains('og:image', $html, 'no empty og:image');
    assert_not_contains('twitter:site', $html, 'no empty handle');
});

t('JSON-LD is emitted for a page when the theme enables it', function () {
    set_setting('site_url', 'https://example.com');
    settings_cache_clear();

    $html = seo_json_ld(seo_page());

    assert_contains("type='application/ld+json'", $html);
    assert_contains('"@type":"WebPage"', $html);
    assert_contains('"url":"https://example.com/about"', $html);

    // A blog post is a BlogPosting carrying its author and dates.
    $article = seo_json_ld(seo_page([
        'type' => 'blog_post',
        'meta' => ['author' => 'Ada Lovelace'],
    ]));

    assert_contains('"@type":"BlogPosting"', $article);
    assert_contains('"@type":"Person"', $article);
    assert_contains('"name":"Ada Lovelace"', $article);
});

t('the homepage JSON-LD also identifies the organisation', function () {
    set_setting('site_url', 'https://example.com');
    settings_cache_clear();

    $homepageId = (int) get_setting('homepage_id', 0);
    assert_true($homepageId > 0, 'the demo site has a homepage');

    $html = seo_json_ld(seo_page(['id' => $homepageId, 'slug' => '', 'path' => '']));

    assert_contains('"@type":"Organization"', $html);
    assert_contains('"@type":"WebSite"', $html);
    assert_contains('"@id":"https://example.com/#website"', $html);
    assert_contains('"url":"https://example.com/"', $html);

    // Other pages do not repeat it.
    $other = seo_json_ld(seo_page(['id' => $homepageId + 1]));
    assert_not_contains('Organization', $other);
    assert_not_contains('WebSite', $other);
});

t('the homepage entity carries the configured business details', function () {
    $homepageId = (int) get_setting('homepage_id', 0);
    assert_true($homepageId > 0, 'the demo site has a homepage');

    $theme = theme_config();
    $theme['schema'] = ['site_type' => 'LocalBusiness'];
    $page = seo_page(['id' => $homepageId, 'slug' => '', 'path' => '', 'locale' => 'en']);

    seo_with_settings([
        'site_url'               => 'https://example.com',
        'logo'                   => 'https://example.com/logo.png',
        'site_description'       => 'A small studio.',
        'contact_email'          => 'hello@example.com, billing@example.com',
        'business_phone'         => '+46 8 123 456',
        'business_street'        => 'Main Street 1',
        'business_locality'      => 'Stockholm',
        'business_region'        => 'Stockholm',
        'business_postal_code'   => '111 22',
        'business_country'       => 'SE',
        'business_same_as'       => "https://www.linkedin.com/company/example\nhttps://github.com/example",
        'twitter_site'           => '@example',
        'business_opening_hours' => "Mo-Fr 09:00-17:00\nSa 10:00-14:00",
    ], function () use ($page, $theme) {
        $html = seo_json_ld($page, $theme);

        assert_contains('"@type":"LocalBusiness"', $html);
        assert_contains('"@type":"WebSite"', $html);
        assert_contains('"logo":{"@type":"ImageObject","url":"https://example.com/logo.png"}', $html);
        assert_contains('"description":"A small studio."', $html);
        assert_contains('"email":"hello@example.com"', $html, 'the first contact email is used');
        assert_contains('"telephone":"+46 8 123 456"', $html);
        assert_contains('"streetAddress":"Main Street 1"', $html);
        assert_contains('"addressLocality":"Stockholm"', $html);
        assert_contains('"postalCode":"111 22"', $html);
        assert_contains('"addressCountry":"SE"', $html);
        assert_contains('"sameAs":["https://www.linkedin.com/company/example","https://github.com/example","https://x.com/example"]', $html);
        assert_contains('"openingHoursSpecification":[', $html);
        assert_contains('"dayOfWeek":["https://schema.org/Monday"', $html);
        assert_contains('"opens":"09:00","closes":"17:00"', $html);

        // A plain Organization keeps its address and contact data, but not
        // LocalBusiness-only opening hours.
        $organization = seo_json_ld($page, ['schema' => true]);
        assert_contains('"@type":"Organization"', $organization);
        assert_not_contains('openingHoursSpecification', $organization);
    });
});

t('the Article node carries headline, publisher and article metadata', function () {
    $page = seo_page([
        'title'      => 'A <B> article',
        'type'       => 'blog_post',
        'meta'       => ['author' => 'Ada Lovelace'],
        'taxonomies' => [
            'category' => [['name' => 'News', 'slug' => 'news']],
            'tag'      => [['name' => 'Web Design', 'slug' => 'web-design']],
        ],
    ]);

    $theme = theme_config();
    $theme['schema'] = true;

    seo_with_settings([
        'site_url' => 'https://example.com',
        'logo'     => 'https://example.com/logo.png',
    ], function () use ($page, $theme) {
        $html = seo_json_ld($page, $theme);

        assert_contains('"headline":"A \u003CB\u003E article"', $html);
        assert_contains('"publisher":{"@type":"Organization","@id":"https://example.com/#organization"', $html);
        assert_contains('"logo":{"@type":"ImageObject","url":"https://example.com/logo.png"}', $html);
        assert_contains('"mainEntityOfPage":{"@type":"WebPage","@id":"https://example.com/about"}', $html);
        assert_contains('"articleSection":"News"', $html);
        assert_contains('"keywords":"Web Design"', $html);
    });
});

t('the manifest maps page schema types by content type and layout', function () {
    set_setting('site_url', 'https://example.com');
    settings_cache_clear();

    $theme = theme_config();
    $theme['schema'] = [
        'content_types' => ['blog_post' => 'BlogPosting'],
        'layouts'       => ['about-layout' => 'AboutPage'],
    ];

    $post = seo_json_ld(seo_page(['type' => 'blog_post']), $theme);
    assert_contains('"@type":"BlogPosting"', $post, 'a content type can override the page type');
    assert_contains('"datePublished"', $post, 'article-like types still carry their dates');

    $about = seo_json_ld(seo_page(['layout' => 'about-layout']), $theme);
    assert_contains('"@type":"AboutPage"', $about, 'a layout can override the page type');

    $mapped = seo_json_ld(seo_page(['type' => 'blog_post', 'layout' => 'about-layout']), $theme);
    assert_contains('"@type":"AboutPage"', $mapped, 'the layout mapping wins over the content type');
    assert_not_contains('"@type":"BlogPosting"', $mapped);
});

t('the manifest picks the site entity type', function () {
    set_setting('site_url', 'https://example.com');
    settings_cache_clear();

    $homepageId = (int) get_setting('homepage_id', 0);
    $home = seo_page(['id' => $homepageId, 'slug' => '', 'path' => '']);

    $theme = theme_config();
    $theme['schema'] = ['site_type' => 'LocalBusiness'];

    $html = seo_json_ld($home, $theme);

    assert_contains('"@type":"LocalBusiness"', $html);
    assert_not_contains('"@type":"Organization"', $html);
});

t('the manifest can disable JSON-LD', function () {
    $theme = theme_config();
    $theme['schema'] = false;

    assert_eq('', seo_json_ld(seo_page(), $theme));
});

t('render_page() emits structured data declared by its components', function () {
    set_setting('site_url', 'https://example.com');
    settings_cache_clear();

    $page = load_content_by_slug('about');
    assert_true(is_array($page), 'the demo About page exists');

    $page['components'][] = [
        'type' => 'sample-component',
        'props' => ['title' => 'A <B> & C'],
    ];

    $html = render_page($page)['body'];

    assert_contains('"@type":"CreativeWork"', $html, 'the component node joins the page schema');
    assert_contains('A \u003CB\u003E \u0026 C', $html, 'component values are JSON-escaped');
    assert_not_contains('A <B> & C', $html, 'the raw value never reaches the page');

    $editor = render_page($page + ['editor' => true])['body'];
    assert_not_contains('"@type":"CreativeWork"', $editor, 'editor previews do not collect component schema');

    seo_structured_data_reset();
});

t('a component builder may return several nodes', function () {
    seo_structured_data_reset();

    $page = seo_page();

    seo_collect_component_structured_data('test-component', [
        'structured_data' => static fn(array $props, array $page): array => [
            ['@type' => 'Product', 'name' => 'One'],
            ['@type' => 'Offer', 'price' => '10'],
        ],
    ], [], $page);

    $html = seo_json_ld($page);

    assert_contains('"@type":"Product"', $html);
    assert_contains('"@type":"Offer"', $html);

    seo_structured_data_reset();
    assert_not_contains('"@type":"Product"', seo_json_ld($page), 'nodes do not leak into the next page');
});

t('the stock theme adds its page and component schema', function () {
    set_setting('site_url', 'https://example.com');
    settings_cache_clear();

    $post = load_content_by_slug('blog/welcome-to-our-blog');
    assert_true(is_array($post), 'the demo blog post loads');
    assert_contains('"@type":"BlogPosting"', render_page($post)['body']);

    $project = load_content_by_slug('portfolio/project-one');
    assert_true(is_array($project), 'the demo portfolio item loads');
    assert_contains('"@type":"CreativeWork"', render_page($project)['body']);

    $about = load_content_by_slug('about');
    assert_true(is_array($about), 'the demo About page loads');
    $aboutHtml = render_page($about)['body'];
    assert_contains('"@type":"Person"', $aboutHtml);
    assert_contains('"name":"Ibbie Eckart"', $aboutHtml);
    assert_contains('"jobTitle":"Founder \u0026 CEO"', $aboutHtml);

    $services = load_content_by_slug('services');
    assert_true(is_array($services), 'the demo Services page loads');
    $servicesHtml = render_page($services)['body'];
    assert_contains('"@type":"Service"', $servicesHtml);
    assert_contains('"name":"Strategy \u0026 Planning"', $servicesHtml);
    assert_contains('"name":"Execution \u0026 Delivery"', $servicesHtml);

    $home = load_content_by_slug('home');
    assert_true(is_array($home), 'the demo homepage loads');
    assert_not_contains(
        '"@type":"Service"',
        render_page($home)['body'],
        'feature sections are not marked as services'
    );

    seo_structured_data_reset();
});

t('seo_validate_canonical() only accepts same-origin absolute URLs', function () {
    set_setting('site_url', 'https://example.com');
    settings_cache_clear();

    assert_true(seo_validate_canonical(''), 'blank is allowed');
    assert_true(seo_validate_canonical('https://example.com/about'));
    assert_true(seo_validate_canonical('http://example.com/about'), 'scheme may differ');

    assert_false(seo_validate_canonical('/about'), 'must be absolute');
    assert_false(seo_validate_canonical('https://other.test/about'), 'must be same origin');
    assert_false(seo_validate_canonical('javascript:alert(1)'), 'no javascript URLs');
});

t('seo_collect_meta() trims, caps and clears fields', function () {
    $meta = seo_collect_meta([
        'meta_seo_title' => '  Padded title  ',
        'meta_description' => str_repeat('x', 400),
        'meta_canonical' => 'https://example.com/about',
    ], ['thumbnail' => 'keep-me.png']);

    assert_eq('Padded title', $meta['seo_title'], 'trimmed');
    assert_eq(160, mb_strlen($meta['description']), 'capped at the documented limit');
    assert_eq('keep-me.png', $meta['thumbnail'], 'unrelated meta keys survive');

    // An empty submission removes the key rather than storing "".
    $meta = seo_collect_meta(['meta_seo_title' => '   '], $meta);
    assert_false(isset($meta['seo_title']), 'blank clears the field');

    // Fields the form did not post are left alone (partial saves).
    $meta = seo_collect_meta([], ['canonical' => 'https://example.com/about']);
    assert_eq('https://example.com/about', $meta['canonical']);
});

t('the SEO fields are grouped into the cards the editor shows', function () {
    $groups = seo_editable_field_groups();

    assert_eq(['search', 'social'], array_column($groups, 'key'), 'search comes first, then social');
    assert_eq('Search', $groups[0]['label']);
    assert_eq('Social', $groups[1]['label']);

    assert_eq(['seo_title', 'description', 'canonical'], array_keys($groups[0]['fields']));
    assert_eq(['og_title', 'og_description', 'og_image', 'author', 'twitter_site', 'twitter_creator'], array_keys($groups[1]['fields']));

    // Every editable field reaches exactly one card, so a new field cannot be
    // left out of the form.
    $grouped = array_merge(...array_column($groups, 'fields'));

    assert_eq(array_keys(seo_editable_fields()), array_keys($grouped), 'the cards hold every editable field, in order');
});

t('the sitemap lists published content on the configured origin', function () {
    set_setting('site_url', 'https://example.com');
    settings_cache_clear();

    // Hide one item and add a future-dated one.
    db()->exec("UPDATE content SET status = 'draft' WHERE slug = 'privacy'");

    $now = time();
    db()->prepare("
        INSERT INTO content (type, slug, title, status, body, published_at, created_at, updated_at)
        VALUES ('page', 'scheduled-seo', 'Scheduled', 'published', '[]', :future, :now, :now)
    ")->execute(['future' => $now + 86400, 'now' => $now]);

    $xml = generate_sitemap();

    assert_contains('https://example.com/', $xml, 'homepage present');
    assert_contains('https://example.com/about/', $xml, 'trailing-slash URLs match the router');
    assert_not_contains('privacy', $xml, 'drafts are excluded');
    assert_not_contains('scheduled-seo', $xml, 'future-dated content is excluded');
    assert_contains('<lastmod>', $xml);

    db()->exec("UPDATE content SET status = 'published' WHERE slug = 'privacy'");
    db()->exec("DELETE FROM content WHERE slug = 'scheduled-seo'");
});

t('the sitemap skips items whose robots override is noindex', function () {
    set_setting('site_url', 'https://example.com');
    settings_cache_clear();

    $now = time();
    db()->prepare("
        INSERT INTO content (type, slug, title, status, meta, body, published_at, created_at, updated_at)
        VALUES ('page', 'noindex-sitemap', 'Noindex Sitemap', 'published', :meta, '[]', :now, :now, :now)
    ")->execute(['meta' => json_encode(['robots_extra' => 'noindex, follow']), 'now' => $now]);

    $xml = generate_sitemap();

    assert_not_contains('noindex-sitemap', $xml, 'a noindex page is not advertised');
    assert_contains('https://example.com/about/', $xml, 'other pages are still listed');

    db()->exec("DELETE FROM content WHERE slug = 'noindex-sitemap'");
});

t('the sitemap lists translated URLs with locale alternates and each row own lastmod', function () {
    $oldLocales = get_setting('locales');
    $oldSiteUrl = get_setting('site_url');
    $oldLocale  = current_locale();
    $sourceId = 0;
    $fallbackId = 0;
    $translationId = 0;

    set_setting('site_url', 'https://example.com');
    set_setting('locales', [
        ['code' => 'en', 'label' => 'English'],
        ['code' => 'sv', 'label' => 'Svenska'],
    ]);
    locale_set_current('en');

    try {
        $sourceId = seed_content([
            'slug'         => 'sitemap-locale-source',
            'title'        => 'Sitemap Locale Source',
            'status'       => 'published',
            'published_at' => strtotime('2022-02-03 04:05:06'),
        ]);
        $fallbackId = seed_content([
            'slug'         => 'sitemap-locale-fallback',
            'title'        => 'Sitemap Locale Fallback',
            'status'       => 'published',
            'published_at' => strtotime('2022-02-03 04:05:06'),
        ]);
        $translationId = seed_content_translation($sourceId, 'sv', [
            'title'      => 'Sitemap Locale Source SV',
            'slug'       => 'sitemap-locale-source-sv',
            'created_at' => strtotime('2020-01-01 00:00:00'),
            'updated_at' => strtotime('2020-01-02 03:04:05'),
        ]);

        $xmlText = generate_sitemap();
        $xml = new SimpleXMLElement($xmlText);
        $xml->registerXPathNamespace('s', 'http://www.sitemaps.org/schemas/sitemap/0.9');

        $defaultNodes = $xml->xpath('//s:url[s:loc="https://example.com/sitemap-locale-source/"]');
        assert_count(1, $defaultNodes, 'the default URL is listed once');

        $defaultNode = $defaultNodes[0];
        assert_eq(
            '2022-02-03',
            (string) $defaultNode->children('http://www.sitemaps.org/schemas/sitemap/0.9')->lastmod,
            'the default URL keeps the base row date'
        );

        $links = [];
        foreach ($defaultNode->children('http://www.w3.org/1999/xhtml')->link as $link) {
            $links[(string) $link->attributes()->hreflang] = (string) $link->attributes()->href;
        }

        assert_eq([
            'en'        => 'https://example.com/sitemap-locale-source/',
            'sv'        => 'https://example.com/sv/sitemap-locale-source-sv/',
            'x-default' => 'https://example.com/sitemap-locale-source/',
        ], $links, 'the default entry carries the full alternate set');

        $translatedNodes = $xml->xpath('//s:url[s:loc="https://example.com/sv/sitemap-locale-source-sv/"]');
        assert_count(1, $translatedNodes, 'the translated URL is listed once');
        assert_eq(
            '2020-01-02',
            (string) $translatedNodes[0]->children('http://www.sitemaps.org/schemas/sitemap/0.9')->lastmod,
            'the translated URL uses its own row date'
        );

        $translatedLinks = [];
        foreach ($translatedNodes[0]->children('http://www.w3.org/1999/xhtml')->link as $link) {
            $translatedLinks[(string) $link->attributes()->hreflang] = (string) $link->attributes()->href;
        }

        assert_eq($links, $translatedLinks, 'both URL entries carry the same alternates');
        assert_contains('xmlns:xhtml="http://www.w3.org/1999/xhtml"', $xmlText);
        assert_not_contains('sv/sitemap-locale-fallback', $xmlText, 'a fallback locale URL stays out');
        assert_contains('https://example.com/sitemap-locale-fallback/', $xmlText, 'its default URL is still listed');
    } finally {
        if ($translationId > 0) {
            db()->prepare("DELETE FROM content_translations WHERE id = :id")->execute(['id' => $translationId]);
        }

        foreach ([$sourceId, $fallbackId] as $id) {
            if ($id > 0) {
                db()->prepare("DELETE FROM content WHERE id = :id")->execute(['id' => $id]);
            }
        }

        foreach (['locales' => $oldLocales, 'site_url' => $oldSiteUrl] as $key => $value) {
            if ($value === null) {
                db()->prepare("DELETE FROM settings WHERE `key` = :key")->execute(['key' => $key]);
            } else {
                set_setting($key, $value);
            }
        }

        locale_set_current($oldLocale);
    }
});

t('the rendered page carries the SEO tags end to end', function () {
    set_setting('site_url', 'https://example.com');
    settings_cache_clear();

    $page = load_content_by_slug('about');
    assert_true($page !== null, 'about page exists');

    $response = render_page($page);
    $html = $response['body'];

    assert_contains("rel='canonical' href='https://example.com/about'", $html);
    assert_contains('property=\'og:title\'', $html);
    assert_contains('name=\'robots\' content=\'index, follow\'', $html);
    assert_contains('<title>', $html);

    // A draft preview must not be indexable.
    $draft = $page;
    $draft['status'] = 'draft';
    assert_contains("name='robots' content='noindex, nofollow'", seo_head_tags($draft));
});

t('a saved SEO field survives a reload and renders', function () {
    set_setting('site_url', 'https://example.com');
    settings_cache_clear();

    $id = (int) db()->query("SELECT id FROM content WHERE slug = 'about' AND type = 'page'")->fetchColumn();
    assert_true($id > 0, 'the demo about page exists');

    // Simulate what admin/content/save.php does with posted SEO fields.
    $existing = load_content_by_id($id);
    $meta = seo_collect_meta([
        'meta_seo_title'   => 'Saved SEO Title',
        'meta_description' => 'Saved description.',
        'meta_og_image'    => 'https://example.com/saved.png',
    ], $existing['meta']);

    save_content('page', 'about', [
        'title'        => $existing['title'],
        'status'       => 'published',
        'meta'         => $meta,
        'body'         => $existing['body'],
        'published_at' => $existing['published_at'],
    ], $id);

    $reloaded = load_content_by_slug('about');

    assert_eq('Saved SEO Title', $reloaded['meta']['seo_title']);
    assert_eq('Saved description.', $reloaded['meta']['description']);

    $html = render_page($reloaded)['body'];
    assert_contains('<title>Saved SEO Title</title>', $html);
    assert_contains("content='Saved description.'", $html);
    assert_contains("content='https://example.com/saved.png'", $html);
    assert_contains("href='https://example.com/about'", $html);
});

t('the social image field is wired to the media picker', function () {
    assert_eq('media', seo_editable_fields()['og_image']['type']);

    // The SEO loop renders that type as a picker field, not a plain text input.
    $editor = (string) file_get_contents(CMS_PATH . '/admin/content/edit.php');

    assert_contains("=== 'media'", $editor, 'edit.php branches on the media field type');
    assert_contains("admin_trans('media_no_image')", $editor, 'the field renders a preview');
    assert_contains('data-image-picker', $editor, 'the field gets the picker behaviour hook');
});

// ---------------------------------------------------------------------------
// App icons, the manifest and article metadata
// ---------------------------------------------------------------------------

t('the theme provides the icons an installed site needs', function () {
    $icons = seo_icon_candidates();

    assert_true($icons !== [], 'the shipped theme offers icons');

    // Nothing generated: each one is a real file the theme ships.
    foreach ($icons as $icon) {
        assert_true($icon['width'] > 0 && $icon['height'] > 0, 'every icon knows its size');
        assert_contains('image/', $icon['type'], 'and its type');
        assert_contains('/theme/assets/', $icon['src'], 'and points at a theme file');
    }

    $app = seo_app_icons();

    assert_eq('192x192', $app[0]['sizes'], 'the first manifest icon is the 192 one');
    assert_eq('512x512', $app[1]['sizes'], 'and the second is the 512 one');

    $apple = seo_icon_at($icons, 180);
    assert_eq(192, $apple['width'], 'the apple icon is the smallest one big enough');
});

t('a manifest is built from the site settings and stays valid without icons', function () {
    set_setting('site_title', 'Manifest Site');
    set_setting('site_description', 'A site about manifests.');
    set_setting('theme_color', '#123456');
    settings_cache_clear();

    $manifest = seo_manifest();

    assert_eq('Manifest Site', $manifest['name']);
    assert_eq('A site about manifests.', $manifest['description']);
    assert_eq('#123456', $manifest['theme_color'], 'Settings wins over the theme colour');
    assert_eq('standalone', $manifest['display']);
    assert_eq('/', $manifest['start_url']);
    assert_true(!empty($manifest['icons']), 'the icons are listed');

    $decoded = json_decode(seo_manifest_json(), true);
    assert_true(is_array($decoded), 'the manifest is valid JSON');
    assert_eq($manifest['name'], $decoded['name'], 'and round-trips');

    // An empty setting falls back to the colour the theme declares.
    set_setting('theme_color', '');
    settings_cache_clear();

    $bare = seo_manifest();
    assert_eq('#212529', (string) ($bare['theme_color'] ?? ''), 'the theme colour is the fallback');
    assert_true(isset($bare['icons']), 'and the theme icons are still there');
});

t('the manifest declares the default language and direction', function () {
    $oldLocales = get_setting('locales');
    $oldLocale  = current_locale();

    set_setting('locales', [
        ['code' => 'ar', 'label' => 'العربية'],
        ['code' => 'en', 'label' => 'English'],
    ]);
    locale_set_current('en');

    try {
        $manifest = seo_manifest();

        assert_eq('ar', $manifest['lang'] ?? null);
        assert_eq('rtl', $manifest['dir'] ?? null);
    } finally {
        if ($oldLocales === null) {
            db()->prepare("DELETE FROM settings WHERE `key` = 'locales'")->execute();
        } else {
            set_setting('locales', $oldLocales);
        }

        locale_set_current($oldLocale);
    }
});

t('the head offers the manifest, the apple icon and the browser colour', function () {
    set_setting('site_url', 'https://example.com');
    set_setting('theme_color', '#0f172a');
    settings_cache_clear();

    $head = seo_app_head_tags();

    // url() is root-relative unless the deployment configures a base URL, which
    // is a valid href for a manifest link either way.
    assert_contains("rel='manifest'", $head);
    assert_contains("href='/site.webmanifest'", $head);
    assert_contains("rel='apple-touch-icon'", $head);
    assert_contains("<meta name='theme-color' content='#0f172a'>", $head);

    // A theme may declare a dark-mode colour; an empty one must not be emitted.
    assert_not_contains('prefers-color-scheme', $head, 'no dark tag until a theme asks for one');
});

t('articles carry their times, author, section and tags', function () {
    $post = load_content_by_slug('blog/welcome-to-our-blog');
    assert_true($post !== null, 'the demo post exists');

    $post['meta'] = array_merge($post['meta'] ?? [], ['author' => 'Ada Lovelace']);
    $head = seo_head_tags($post);

    assert_contains("property='article:published_time'", $head);
    assert_contains("property='article:modified_time'", $head);
    assert_contains("property='article:author' content='Ada Lovelace'", $head);
    assert_contains("property='article:section'", $head);
    assert_contains("property='article:tag'", $head);

    // The times are ISO 8601 in UTC.
    preg_match("/article:published_time' content='([^']+)'/", $head, $matches);
    assert_eq(gmdate('c', (int) $post['published_at']), $matches[1] ?? '', 'published time is ISO 8601 UTC');

    // A page is not an article, so none of it is emitted.
    $page = load_content_by_slug('about');
    $pageHead = seo_head_tags($page);

    assert_not_contains('article:published_time', $pageHead, 'a page has no publication time');
    assert_not_contains('article:tag', $pageHead, 'and no tags');
});

t('the creator falls back to the site handle, and is overridable per item', function () {
    set_setting('twitter_site', '@site');
    settings_cache_clear();

    $page = load_content_by_slug('about');
    $page['meta'] = array_diff_key($page['meta'] ?? [], ['twitter_creator' => '']);

    assert_contains("name='twitter:creator' content='@site'", seo_head_tags($page), 'the site handle is the fallback');

    $page['meta']['twitter_creator'] = '@writer';

    $head = seo_head_tags($page);
    assert_contains("name='twitter:creator' content='@writer'", $head, 'the item wins');
    assert_contains("name='twitter:site' content='@site'", $head, 'and the site handle stays');
});

t('the author field is editable and reaches the head', function () {
    assert_true(isset(seo_editable_fields()['author']), 'the editor offers an author');
    assert_true(isset(seo_editable_fields()['twitter_creator']), 'and a creator handle');

    $meta = seo_collect_meta(['meta_author' => 'Grace Hopper'], []);

    assert_eq('Grace Hopper', $meta['author'] ?? '', 'a posted author is kept');
});

t('the sitemap lists taxonomy archives that have published items', function () {
    set_setting('site_url', 'https://example.com');
    settings_cache_clear();

    $pdo = db();
    $now = time();

    $term = static function (string $slug) use ($pdo, $now): int {
        $pdo->prepare("
            INSERT INTO taxonomy (taxonomy_type, content_type, name, slug, created_at, updated_at)
            VALUES ('category', '', ?, ?, ?, ?)
        ")->execute([ucfirst(str_replace('-', ' ', $slug)), $slug, $now, $now]);

        return (int) $pdo->lastInsertId();
    };

    $linked = $term('sitemap-term');
    $empty  = $term('empty-term');

    $pageId = (int) $pdo->query("SELECT id FROM content WHERE slug = 'about' AND deleted_at IS NULL LIMIT 1")->fetchColumn();
    $pdo->prepare("
        INSERT OR IGNORE INTO taxonomy_term_relationships (content_type, content_id, taxonomy_id)
        VALUES ('page', :id, :term)
    ")->execute(['id' => $pageId, 'term' => $linked]);

    $xml = generate_sitemap();

    assert_contains('https://example.com/category/sitemap-term/', $xml, 'a term with a published item is advertised');
    assert_not_contains('empty-term', $xml, 'an empty archive is not');

    $pdo->prepare("DELETE FROM taxonomy WHERE id IN (?, ?)")->execute([$linked, $empty]);
});

t('the sitemap adds translated taxonomy archives with alternates', function () {
    $oldLocales  = get_setting('locales');
    $oldPrefixes = get_setting('taxonomy_prefixes');
    $oldSiteUrl  = get_setting('site_url');
    $oldLocale   = current_locale();
    $termId      = 0;

    set_setting('locales', [
        ['code' => 'en', 'label' => 'English'],
        ['code' => 'sv', 'label' => 'Svenska'],
    ]);
    set_setting('taxonomy_prefixes', ['category' => ['sv' => 'kategori']]);
    set_setting('site_url', 'https://example.com');
    locale_set_current('en');
    settings_cache_clear();

    try {
        $now = time();
        db()->prepare("
            INSERT INTO taxonomy (taxonomy_type, content_type, name, slug, description, created_at, updated_at)
            VALUES ('category', '', 'D8 Sitemap Base', 'd8-sitemap-base', '', :now, :now)
        ")->execute(['now' => $now]);
        $termId = (int) db()->lastInsertId();

        db()->prepare("
            INSERT INTO taxonomy_translations (taxonomy_id, locale, name, slug, description, created_at, updated_at)
            VALUES (:id, 'sv', 'D8 Sitemap Svensk', 'd8-sitemap-sv', '', :now, :now)
        ")->execute(['id' => $termId, 'now' => $now]);

        $pageId = (int) db()->query("SELECT id FROM content WHERE slug = 'about' AND deleted_at IS NULL LIMIT 1")->fetchColumn();
        db()->prepare("
            INSERT OR IGNORE INTO taxonomy_term_relationships (content_type, content_id, taxonomy_id)
            VALUES ('page', :content_id, :taxonomy_id)
        ")->execute(['content_id' => $pageId, 'taxonomy_id' => $termId]);

        $xml = generate_sitemap();

        assert_contains('https://example.com/category/d8-sitemap-base/', $xml, 'the default archive is listed');
        assert_contains('https://example.com/sv/kategori/d8-sitemap-sv/', $xml, 'the translated archive is listed');
        assert_contains(
            'hreflang="sv" href="https://example.com/sv/kategori/d8-sitemap-sv/"',
            $xml,
            'its translation is advertised as an alternate'
        );
        assert_contains(
            'hreflang="x-default" href="https://example.com/category/d8-sitemap-base/"',
            $xml,
            'the default archive is the x-default'
        );
        assert_not_contains(
            'https://example.com/sv/kategori/d8-sitemap-base/',
            $xml,
            'an untranslated locale has no extra sitemap URL'
        );
    } finally {
        if ($termId > 0) {
            db()->prepare("DELETE FROM taxonomy_term_relationships WHERE taxonomy_id = :id")->execute(['id' => $termId]);
            db()->prepare("DELETE FROM taxonomy_translations WHERE taxonomy_id = :id")->execute(['id' => $termId]);
            db()->prepare("DELETE FROM taxonomy WHERE id = :id")->execute(['id' => $termId]);
        }

        if ($oldSiteUrl === null) {
            db()->prepare("DELETE FROM settings WHERE `key` = 'site_url'")->execute();
        } else {
            set_setting('site_url', $oldSiteUrl);
        }

        if ($oldPrefixes === null) {
            db()->prepare("DELETE FROM settings WHERE `key` = 'taxonomy_prefixes'")->execute();
        } else {
            set_setting('taxonomy_prefixes', $oldPrefixes);
        }

        if ($oldLocales === null) {
            db()->prepare("DELETE FROM settings WHERE `key` = 'locales'")->execute();
        } else {
            set_setting('locales', $oldLocales);
        }

        locale_set_current($oldLocale);
        settings_cache_clear();
        site_origin(true);
    }
});

exit(test_summary());
