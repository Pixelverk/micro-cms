<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Cache warm-up
|--------------------------------------------------------------------------
|
| The Utilities warm-up renders every published page into storage/cache.
| These checks pin that published pages (and the front page) land in the
| cache, and that drafts never do.
|
*/

require __DIR__ . '/bootstrap.php';
test_fresh_database();

/**
 * @param array<string, mixed> $fields
 */
function export_package_form_insert(
    string $slug,
    string $label,
    array $fields,
    ?string $notificationEmails,
    bool $storeSubmission,
    int $createdAt,
    int $updatedAt,
    bool $notificationsEnabled = true,
    bool $autoReplyEnabled = false,
    string $autoReplySubject = '',
    string $autoReplyBody = '',
    array $translations = []
): void {
    db()->prepare("
        INSERT INTO form_definitions
            (slug, label, fields, translations, notification_emails, notifications_enabled, store_submission,
             auto_reply_enabled, auto_reply_subject, auto_reply_body, created_at, updated_at)
        VALUES
            (:slug, :label, :fields, :translations, :notification_emails, :notifications_enabled, :store_submission,
             :auto_reply_enabled, :auto_reply_subject, :auto_reply_body, :created_at, :updated_at)
    ")->execute([
        'slug'                  => $slug,
        'label'                 => $label,
        'fields'                => json_encode($fields, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
        'translations'          => json_encode($translations, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
        'notification_emails'   => $notificationEmails,
        'notifications_enabled' => $notificationsEnabled ? 1 : 0,
        'store_submission'      => $storeSubmission ? 1 : 0,
        'auto_reply_enabled'    => $autoReplyEnabled ? 1 : 0,
        'auto_reply_subject'    => $autoReplySubject,
        'auto_reply_body'       => $autoReplyBody,
        'created_at'            => $createdAt,
        'updated_at'            => $updatedAt,
    ]);
}

/**
 * @param list<array<string, mixed>> $forms
 */
function export_package_restore_forms(array $forms): void
{
    db()->exec('DELETE FROM form_definitions');

    foreach ($forms as $form) {
        export_package_form_insert(
            (string) ($form['slug'] ?? ''),
            (string) ($form['label'] ?? ''),
            is_array($form['fields'] ?? null) ? $form['fields'] : [],
            is_string($form['notification_emails'] ?? null) ? $form['notification_emails'] : null,
            !empty($form['store_submission']),
            (int) ($form['created_at'] ?? time()),
            (int) ($form['updated_at'] ?? time()),
            (bool) ($form['notifications_enabled'] ?? true),
            !empty($form['auto_reply_enabled']),
            (string) ($form['auto_reply_subject'] ?? ''),
            (string) ($form['auto_reply_body'] ?? ''),
            is_array($form['translations'] ?? null) ? $form['translations'] : []
        );
    }
}

t('warm_cache() renders published pages and the front page', function () {
    test_clear_cache_files();

    $publishedId = seed_content([
        'slug'         => 'warm-published',
        'title'        => 'Warm Published',
        'status'       => 'published',
        'published_at' => time(),
    ]);

    $draftId = seed_content([
        'slug'   => 'warm-draft',
        'title'  => 'Warm Draft',
        'status' => 'draft',
    ]);

    $result = warm_cache();

    assert_true($result['rendered'] > 0, 'at least one page is warmed');
    assert_false(in_array('warm-published', $result['failed'], true), 'the published page renders');

    $cacheFile = STORAGE_PATH . '/cache/warm-published.html';
    assert_true(is_file($cacheFile), 'the published page is cached');
    assert_contains('Warm Published', (string) file_get_contents($cacheFile), 'the cache holds the rendered page');

    assert_false(is_file(STORAGE_PATH . '/cache/warm-draft.html'), 'a draft is never warmed');

    assert_true(is_file(STORAGE_PATH . '/cache/home.html'), 'the front page is warmed');

    db()->prepare("DELETE FROM content WHERE id = :id")->execute(['id' => $publishedId]);
    db()->prepare("DELETE FROM content WHERE id = :id")->execute(['id' => $draftId]);
});

t('warmed pages contain no response-only preview markup', function () {
    test_clear_cache_files();

    warm_cache();

    $html = (string) file_get_contents(STORAGE_PATH . '/cache/home.html');

    // warm_cache() runs inside an admin request; it must render the visitor
    // page, not an editor's preview.
    assert_not_contains('cms-preview-bar', $html);
});

t('static URLs are rewritten relative to the page depth', function () {
    $html = "<link href='/theme/assets/style.css'><img src='/media/7.webp'>";

    assert_contains("href='theme/assets/style.css'", static_rewrite_urls($html, '', ''));
    assert_contains("src='media/7.webp'", static_rewrite_urls($html, '', ''));

    $nested = static_rewrite_urls($html, '', 'blog/post-one');
    assert_contains("href='../../theme/assets/style.css'", $nested);
    assert_contains("src='../../media/7.webp'", $nested);

    // A subfolder install also strips its base path.
    assert_contains(
        "href='../theme/assets/style.css'",
        static_rewrite_urls("<link href='/cms/theme/assets/style.css'>", '/cms', 'about')
    );

    // Every entry after the first in a srcset is space-separated.
    assert_contains(
        "srcset='media/a.webp 320w, media/b.webp 640w'",
        static_rewrite_urls("<img srcset='/media/a.webp 320w, /media/b.webp 640w'>", '', '')
    );

    // Theme assets are stamped with their file mtime, so the rewritten URL
    // keeps its query string; the exported file has no query either way.
    assert_contains(
        "href='theme/assets/style.css?v=1700000000'",
        static_rewrite_urls("<link href='/theme/assets/style.css?v=1700000000'>", '', '')
    );

    // An external URL that merely contains /media/ must survive untouched.
    $external = "<img src='https://cdn.example.com/media/hero.webp'>";
    assert_contains("src='https://cdn.example.com/media/hero.webp'", static_rewrite_urls($external, '', ''));
});

t('static_export_entries() lays pages out as pretty paths with assets', function () {
    test_clear_cache_files();
    warm_cache();

    $entries = static_export_entries();
    $names   = array_column($entries, 'name');

    assert_true(in_array('index.html', $names, true), 'the front page is the root index.html');
    assert_true(in_array('about/index.html', $names, true), 'pages keep their URL path');
    assert_true(in_array('theme/assets/style.css', $names, true), 'theme assets are included');
    assert_false(in_array('home/index.html', $names, true), 'the front page is not duplicated under its slug');

    foreach ($entries as $entry) {
        if ($entry['name'] === 'index.html') {
            assert_contains("href='theme/assets/", $entry['content'], 'asset URLs are relative');
            assert_not_contains("href='/theme/assets/", $entry['content'], 'no absolute asset URLs remain');
        }
    }
});

t('export_static_site() refuses without a backend, or writes an archive', function () {
    test_clear_cache_files();

    if (!zip_available()) {
        try {
            export_static_site();
        } catch (RuntimeException $exception) {
            assert_contains('zip', strtolower($exception->getMessage()));
            return;
        }

        throw new RuntimeException('expected export_static_site() to refuse without a zip backend');
    }

    $archive = export_static_site();
    assert_true(is_file($archive), 'an archive is written');
    assert_true(in_array('index.html', zip_entry_names($archive), true), 'the archive contains the front page');

    @unlink($archive);
});

t('warm_cache() reports pages it could not write to the cache', function () {
    test_clear_cache_files();

    $directory = STORAGE_PATH . '/cache';
    $original  = fileperms($directory) & 0777;

    chmod($directory, 0555);

    // A privileged test user (root) ignores directory permissions.
    if (is_writable($directory)) {
        chmod($directory, $original);
        return;
    }

    try {
        $result = warm_cache();

        assert_eq(0, $result['rendered'], 'nothing is counted as written');
        assert_true(count($result['failed']) > 0, 'the failures are reported');
    } finally {
        chmod($directory, $original);
    }
});

t('warm cache and static export include translated and fallback locale URLs', function () {
    $oldLocales = get_setting('locales');
    $oldLocale  = current_locale();
    $translationIds = [];

    test_clear_cache_files();
    set_setting('locales', [
        ['code' => 'en', 'label' => 'English'],
        ['code' => 'sv', 'label' => 'Svenska'],
    ]);
    locale_set_current('en');

    try {
        $home  = load_content_by_slug('home');
        $about = load_content_by_slug('about');

        assert_true(is_array($home) && is_array($about), 'the demo pages resolve');

        $translationIds[] = seed_content_translation((int) $home['id'], 'sv', [
            'title' => 'Hem',
            'slug'  => 'hem',
            'meta'  => $home['meta'] ?? [],
            'body'  => $home['components'] ?? [],
        ]);
        $translationIds[] = seed_content_translation((int) $about['id'], 'sv', [
            'title' => 'Om oss',
            'slug'  => 'om-oss',
            'meta'  => $about['meta'] ?? [],
            'body'  => $about['components'] ?? [],
        ]);

        test_clear_cache_files();

        $paths = published_content_paths();
        assert_true(in_array('sv/om-oss', $paths, true), 'a translated locale URL is enumerated');
        assert_true(in_array('sv/faq', $paths, true), 'an untranslated fallback locale URL is enumerated');
        assert_false(in_array('sv/hem', $paths, true), 'the homepage slug is not duplicated');

        warm_cache();

        assert_eq($oldLocale, current_locale(), 'warming restores the request locale');

        $homeFile = cache_file_for('sv');
        assert_true(is_file($homeFile), 'the locale home is cached');
        $homeHtml = (string) file_get_contents($homeFile);
        assert_contains("<html lang='sv'>", $homeHtml);
        assert_contains('Hem', $homeHtml, 'the translated homepage is rendered');

        $aboutFile = cache_file_for('sv/om-oss');
        assert_true(is_file($aboutFile), 'the translated page is cached under its locale URL');
        assert_contains('Om oss', (string) file_get_contents($aboutFile));

        $fallbackFile = cache_file_for('sv/faq');
        assert_true(is_file($fallbackFile), 'the fallback page is cached under its locale URL');
        assert_contains("content='noindex, follow'", (string) file_get_contents($fallbackFile), 'the fallback keeps noindex');

        $entries = static_export_entries();
        $names   = array_column($entries, 'name');

        assert_true(in_array('sv/index.html', $names, true), 'the locale home exports as its own index');
        assert_true(in_array('sv/om-oss/index.html', $names, true), 'the translated page exports');
        assert_true(in_array('sv/faq/index.html', $names, true), 'the fallback locale page exports');

        foreach ($entries as $entry) {
            if ($entry['name'] === 'sv/index.html') {
                assert_contains("href='../theme/assets/", (string) $entry['content'], 'locale home assets are relative');
                assert_not_contains("href='/theme/assets/", (string) $entry['content']);
            }

            if ($entry['name'] === 'sv/om-oss/index.html') {
                assert_contains("href='../../theme/assets/", (string) $entry['content'], 'deeper locale page assets are relative');
            }
        }
    } finally {
        foreach ($translationIds as $translationId) {
            db()->prepare("DELETE FROM content_translations WHERE id = :id")->execute(['id' => $translationId]);
        }

        if ($oldLocales === null) {
            db()->prepare("DELETE FROM settings WHERE `key` = 'locales'")->execute();
        } else {
            set_setting('locales', $oldLocales);
        }

        locale_set_current($oldLocale);
        test_clear_cache_files();
    }
});

t('static export includes localized taxonomy archives and their fallbacks', function () {
    load_settings(true);

    $oldLocales  = get_setting('locales');
    $oldPrefixes = get_setting('taxonomy_prefixes');
    $oldLocale   = current_locale();
    $term        = taxonomy_term_by_base_slug('category', 'news');

    assert_true($term !== null, 'the demo category exists');
    $termId = (int) $term['id'];

    set_setting('locales', [
        ['code' => 'en', 'label' => 'English'],
        ['code' => 'sv', 'label' => 'Svenska'],
    ]);
    set_setting('taxonomy_prefixes', ['category' => ['sv' => 'kategori']]);
    locale_set_current('en');

    db()->prepare("DELETE FROM taxonomy_translations WHERE taxonomy_id = :id AND locale = 'sv'")->execute(['id' => $termId]);
    db()->prepare("
        INSERT INTO taxonomy_translations (taxonomy_id, locale, name, slug, description, created_at, updated_at)
        VALUES (:id, 'sv', 'Nyheter', 'nyheter', '', :now, :now)
    ")->execute(['id' => $termId, 'now' => time()]);

    try {
        $entries = static_export_entries();
        $byName = [];

        foreach ($entries as $entry) {
            $byName[$entry['name']] = $entry;
        }

        assert_true(isset($byName['category/news/index.html']), 'the default taxonomy archive exports');
        assert_true(isset($byName['sv/kategori/nyheter/index.html']), 'the localized term archive exports');
        assert_true(isset($byName['sv/kategori/design/index.html']), 'an untranslated term exports its fallback archive');
        assert_contains('Nyheter', (string) ($byName['sv/kategori/nyheter/index.html']['content'] ?? ''), 'the archive uses its translated term name');
        assert_contains("content='noindex, follow'", (string) ($byName['sv/kategori/design/index.html']['content'] ?? ''), 'the fallback archive is marked noindex');
        assert_contains("href='../../../theme/assets/", (string) ($byName['sv/kategori/nyheter/index.html']['content'] ?? ''), 'archive asset URLs are relative to their depth');
    } finally {
        db()->prepare("DELETE FROM taxonomy_translations WHERE taxonomy_id = :id AND locale = 'sv'")->execute(['id' => $termId]);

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
        test_clear_cache_files();
    }
});

/*
|--------------------------------------------------------------------------
| Content package
|--------------------------------------------------------------------------
| The theme's demo content ships as these two documents, and the same pair
| moves live content between installs. The round trip has to be exact, and a
| package this theme cannot render has to be refused rather than half-imported.
|
*/

t('the theme demo package loads and matches the installed demo', function () {
    $demo = content_package_theme_demo();

    assert_count(0, $demo['errors'], 'the shipped demo files parse: ' . implode('; ', $demo['errors']));

    $merged = content_package_merge($demo['documents']);
    assert_count(0, $merged['problems'], 'and merge: ' . implode('; ', $merged['problems']));

    $plan = content_package_plan($merged['package']);
    assert_count(0, $plan['problems'], 'and validate: ' . implode('; ', $plan['problems']));

    // The installer seeds from exactly these files, so the counts have to be
    // the ones a fresh install has.
    assert_eq(demo_content_count(), $plan['create']['content'], 'the demo ships every item');
    assert_eq(2, $plan['create']['menus'], 'and two menus');
    assert_eq(0, $plan['create']['forms'], 'the demo leaves the installer-seeded forms alone');
    assert_eq('page:home', $plan['homepage']['ref']);
    assert_true($plan['homepage']['resolves'], 'the homepage resolves inside the package');
});

t('the demo content exercises every layout the theme declares', function () {
    $theme   = theme_config();
    $merged  = content_package_merge(content_package_theme_demo()['documents']);
    $package = $merged['package'];

    // Page layouts: everything an editor can choose except search, which
    // belongs to the search route rather than to a page.
    $used = [];

    foreach ($package['content'] as $item) {
        $used[(string) ($item['layout'] ?? '')] = true;
    }

    $missing = [];

    foreach (array_keys($theme['layouts']) as $layout) {
        if ($layout !== 'search' && !isset($used[$layout])) {
            $missing[] = $layout;
        }
    }

    assert_count(0, $missing, 'layouts no demo page uses: ' . implode(', ', $missing));

    // Archive layouts are reached through terms, one per taxonomy: the blog's
    // own archive and the generic fallback both need demo terms.
    $taxonomyLayouts = [];

    foreach (theme_taxonomies() as $name => $config) {
        $taxonomyLayouts[$name] = ($config['layout'] ?? '') !== '' ? $config['layout'] : 'taxonomy';
    }

    $archives = [];

    foreach ($package['taxonomies'] as $term) {
        $archives[$taxonomyLayouts[$term['type']] ?? 'taxonomy'] = true;
    }

    assert_true(isset($archives['blog-archive']), 'a term renders the blog archive layout');
    assert_true(isset($archives['taxonomy']), 'and a term of another taxonomy renders the generic one');
});

t('a package round trip reproduces the site it came from', function () {
    $beforeContent  = content_package_export_content();
    $beforeSettings = content_package_export_settings();

    // Replace the content with something else, the way another site would.
    db()->exec("DELETE FROM taxonomy_term_relationships");
    db()->exec("DELETE FROM content");
    db()->exec("DELETE FROM menus");
    set_setting('site_title', 'Somewhere Else');
    settings_cache_clear();

    $merged = content_package_merge([$beforeContent, $beforeSettings]);
    $plan   = content_package_plan($merged['package']);

    assert_count(0, $plan['problems'], implode('; ', $plan['problems']));
    assert_eq(2, $plan['create']['settings'], 'the site title and effective locales differ before the import');
    assert_eq(demo_content_count(), $plan['create']['content']);

    $summary = content_package_import($merged['package']);

    assert_eq(demo_content_count(), $summary['content']);
    assert_eq(2, $summary['menus']);
    assert_eq('page:home', $summary['homepage']);

    // Timestamps travel with the package, so the documents come back identical.
    assert_eq($beforeContent, content_package_export_content(), 'content survives the round trip');
    assert_eq($beforeSettings, content_package_export_settings(), 'and so do settings');

    $indexed = db()->query("SELECT COUNT(*) FROM content WHERE search_text IS NOT NULL AND search_text != ''")->fetchColumn();
    assert_eq(demo_content_count(), (int) $indexed, 'the imported content is searchable');

    $homepageId = (int) (load_settings()['homepage_id'] ?? 0);
    $homepage   = load_content_by_id($homepageId);
    assert_eq('home', $homepage['slug'] ?? null, 'the homepage points at the imported home page');
});

t('content and settings import independently', function () {
    $contentDocument  = content_package_export_content();
    $settingsDocument = content_package_export_settings();

    // Settings only: the content stays as it is.
    set_setting('site_title', 'Keep Me');
    settings_cache_clear();

    $settingsOnly = content_package_merge([$settingsDocument]);
    assert_true($settingsOnly['package']['has_settings'], 'settings are recognised');
    assert_false($settingsOnly['package']['has_content'], 'and content is not implied');

    $countBefore = (int) db()->query("SELECT COUNT(*) FROM content")->fetchColumn();
    content_package_import($settingsOnly['package']);

    assert_eq($countBefore, (int) db()->query("SELECT COUNT(*) FROM content")->fetchColumn(), 'no content was touched');
    assert_eq('Awesome site', get_setting('site_title'), 'the setting was applied');

    // Content only: settings are left alone.
    set_setting('site_title', 'Keep Me Again');
    settings_cache_clear();

    $contentOnly = content_package_merge([$contentDocument]);
    $plan        = content_package_plan($contentOnly['package']);

    assert_count(0, $plan['problems'], implode('; ', $plan['problems']));
    assert_eq(0, $plan['create']['settings'], 'a content-only import changes no settings');

    content_package_import($contentOnly['package']);

    assert_eq('Keep Me Again', get_setting('site_title'), 'the setting survived a content import');
    assert_eq(demo_content_count(), (int) db()->query("SELECT COUNT(*) FROM content")->fetchColumn());
});

t('a package this theme cannot render is refused', function () {
    $document = content_package_export_content();

    // Three things the shipped theme does not have.
    $document['content'][1]['type'] = 'event';
    $document['content'][2]['layout'] = 'ghost-layout';
    $document['content'][3]['body'] = [
        ['type' => 'ghost-section', 'props' => [], 'children' => []],
    ];

    $merged = content_package_merge([$document]);
    $plan   = content_package_plan($merged['package']);
    $report = implode('; ', $plan['problems']);

    assert_contains("Unknown content type 'event'", $report, 'an unknown content type is named');
    assert_contains("undeclared layout 'ghost-layout'", $report, 'an undeclared layout is named');
    assert_contains("missing component 'ghost-section'", $report, 'a missing component is named');

    // A settings key that must never travel.
    $settings = content_package_export_settings();
    $settings['settings']['site_url'] = 'https://example.test';

    $settingsPlan = content_package_plan(content_package_merge([$settings])['package']);

    assert_contains("Setting 'site_url' cannot travel", implode('; ', $settingsPlan['problems']), 'an unportable setting is refused');

    // Nothing was written by any of that.
    assert_eq(demo_content_count(), (int) db()->query("SELECT COUNT(*) FROM content")->fetchColumn(), 'validation changes nothing');
});

t('two files defining the same section are refused', function () {
    $merged = content_package_merge([
        content_package_export_content(),
        content_package_export_content(),
    ]);

    assert_contains('Two files both define content', implode('; ', $merged['problems']));

    $settings = content_package_export_settings();
    $merged   = content_package_merge([$settings, $settings]);

    assert_contains('Two files both define settings', implode('; ', $merged['problems']));
});

t('a document that is not a package is rejected', function () {
    assert_contains('not JSON', content_package_parse('{oops')['error']);
    assert_contains('Unsupported package format', content_package_parse('{"content": []}')['error']);
    assert_contains('neither content nor settings', content_package_parse('{"format": 1}')['error']);
    assert_eq('', content_package_parse('{"format": 1, "settings": {}}')['error'], 'a settings-only file parses');
});

t('a homepage that cannot be resolved is skipped, not written', function () {
    $settings = content_package_export_settings();
    $settings['settings']['homepage'] = 'page:does-not-exist';

    // Settings only, so there is no content in the package to match against.
    $merged = content_package_merge([$settings]);
    $plan   = content_package_plan($merged['package']);

    assert_count(0, $plan['problems'], 'an unresolvable homepage is not fatal');
    assert_false($plan['homepage']['resolves']);
    assert_true($plan['warnings'] !== [], 'it is reported as a warning');

    $before = (int) (load_settings()['homepage_id'] ?? 0);
    content_package_import($merged['package']);

    assert_eq($before, (int) (load_settings()['homepage_id'] ?? 0), 'the homepage is left as it was');
});

t('the two package documents stay separate', function () {
    $content  = content_package_export_content();
    $settings = content_package_export_settings();

    assert_eq(CONTENT_PACKAGE_FORMAT, $content['format'] ?? null, 'the content document is versioned');
    assert_true(count($content['content'] ?? []) >= demo_content_count(), 'the content travels');
    assert_eq('page:home', $settings['settings']['homepage'] ?? null, 'and the homepage travels by slug');

    // One button downloads one document, so neither may smuggle in the other.
    assert_false(isset($content['settings']), 'content carries no settings');
    assert_false(isset($settings['content']), 'and settings carry no content');
});

t('a package round trip carries translations and effective locales', function () {
    $oldLocales      = get_setting('locales');
    $oldSiteLanguage = get_setting('site_language');
    $oldLocale       = current_locale();

    set_setting('locales', [
        ['code' => 'en', 'label' => 'English'],
        ['code' => 'sv', 'label' => 'Svenska'],
    ]);
    locale_set_current('en');

    try {
        $about = load_content_by_slug('about');
        $home  = load_content_by_slug('home');

        assert_true(is_array($about) && is_array($home), 'the demo pages resolve');

        $translationId = seed_content_translation((int) $about['id'], 'sv', [
            'title'      => 'Om oss',
            'slug'       => 'om-oss',
            'meta'       => ['description' => 'D7 translation meta'],
            'body'       => [[
                'type'     => 'quill-editor',
                'props'    => ['content' => '<p>D7TranslationBodyMarker</p>'],
                'children' => [],
            ]],
            'created_at' => 1_700_000_101,
            'updated_at' => 1_700_000_102,
        ]);

        $beforeContent  = content_package_export_content();
        $beforeSettings = content_package_export_settings();

        $aboutItem = null;

        foreach ($beforeContent['content'] as $item) {
            if (($item['type'] ?? '') === 'page' && ($item['path'] ?? '') === 'about') {
                $aboutItem = $item;
                break;
            }
        }

        assert_true(is_array($aboutItem), 'the page is in the content package');
        assert_true(isset($aboutItem['translations']['sv']), 'its translation travels with it');
        assert_eq('Om oss', $aboutItem['translations']['sv']['title'] ?? null);
        assert_eq('om-oss', $aboutItem['translations']['sv']['slug'] ?? null);
        assert_eq('D7 translation meta', $aboutItem['translations']['sv']['meta']['description'] ?? null);
        assert_eq(1_700_000_101, $aboutItem['translations']['sv']['created_at'] ?? null);
        assert_eq(1_700_000_102, $aboutItem['translations']['sv']['updated_at'] ?? null);
        assert_eq(
            [
                ['code' => 'en', 'label' => 'English'],
                ['code' => 'sv', 'label' => 'Svenska'],
            ],
            $beforeSettings['settings']['locales'] ?? null,
            'the settings document carries the effective locale list'
        );

        $merged = content_package_merge([$beforeContent, $beforeSettings]);
        $plan   = content_package_plan($merged['package']);

        assert_count(0, $plan['problems'], implode('; ', $plan['problems']));

        // A stale translation on the target must not survive the replacement.
        $extraTranslationId = seed_content_translation((int) $home['id'], 'de', [
            'title' => 'Versteckt',
            'slug'  => 'versteckt',
        ]);
        set_setting('site_language', 'sv');
        settings_cache_clear();

        $summary = content_package_import($merged['package']);

        assert_eq(1, $summary['translations'], 'the imported translation is counted');
        assert_eq('en', get_setting('site_language'), 'site_language follows the imported default locale');

        $importedAbout = load_content_by_slug('about', null, 'en');
        $imported      = content_translation((int) $importedAbout['id'], 'sv');

        assert_true($imported !== null, 'the translation is imported');
        assert_eq('Om oss', $imported['title'] ?? null);
        assert_eq('om-oss', $imported['slug'] ?? null);
        assert_contains('D7TranslationBodyMarker', (string) ($imported['search_text'] ?? ''), 'the imported translation is indexed');

        assert_eq(
            0,
            (int) db()->query("SELECT COUNT(*) FROM content_translations WHERE locale = 'de'")->fetchColumn(),
            'replaced translations are deleted'
        );
        assert_true($extraTranslationId > 0, 'the stale translation existed before the import');

        assert_eq($beforeContent, content_package_export_content(), 'content and translations survive the round trip');
        assert_eq($beforeSettings, content_package_export_settings(), 'settings and locales survive the round trip');
    } finally {
        db()->prepare("DELETE FROM content_translations WHERE (locale = 'sv' AND title = 'Om oss' AND slug = 'om-oss') OR (locale = 'de' AND title = 'Versteckt')")->execute();
        db()->prepare("DELETE FROM content_translations WHERE id = :id")->execute(['id' => $translationId ?? 0]);

        if ($oldLocales === null) {
            db()->prepare("DELETE FROM settings WHERE `key` = 'locales'")->execute();
        } else {
            set_setting('locales', $oldLocales);
        }

        if ($oldSiteLanguage === null) {
            db()->prepare("DELETE FROM settings WHERE `key` = 'site_language'")->execute();
        } else {
            set_setting('site_language', $oldSiteLanguage);
        }

        locale_set_current($oldLocale);
        test_clear_cache_files();
    }
});

t('the package planner validates locales and translated content', function () {
    $oldLocales = get_setting('locales');
    $oldLocale  = current_locale();
    $tempTranslationId = 0;

    set_setting('locales', [
        ['code' => 'en', 'label' => 'English'],
        ['code' => 'sv', 'label' => 'Svenska'],
    ]);
    locale_set_current('en');

    try {
        $content = content_package_export_content();
        $settings = content_package_export_settings();
        $aboutIndex = null;

        foreach ($content['content'] as $index => $item) {
            if (($item['type'] ?? '') === 'page' && ($item['path'] ?? '') === 'about') {
                $aboutIndex = $index;
                break;
            }
        }

        assert_true($aboutIndex !== null, 'the about page is in the package');

        $content['content'][$aboutIndex]['translations'] = [
            'sv' => [
                'title' => 'Om oss',
                'slug'  => 'om-oss',
                'meta'  => [],
                'body'  => [],
            ],
        ];
        $settings['settings']['locales'] = [
            ['code' => 'en', 'label' => 'English'],
            ['code' => 'sv', 'label' => 'Svenska'],
        ];

        $plan = content_package_plan(content_package_merge([$content, $settings])['package']);
        assert_count(0, $plan['problems'], implode('; ', $plan['problems']));

        $badSettings = $settings;
        $badSettings['settings']['locales'] = [['code' => 'english', 'label' => 'English']];
        $report = implode('; ', content_package_plan(content_package_merge([$content, $badSettings])['package'])['problems']);
        assert_contains("Locale 'english' is not a valid language code", $report);

        $badSettings['settings']['locales'] = [
            ['code' => 'en', 'label' => 'English'],
            ['code' => 'en', 'label' => 'Again'],
        ];
        $report = implode('; ', content_package_plan(content_package_merge([$content, $badSettings])['package'])['problems']);
        assert_contains("Locale 'en' appears twice", $report);

        $badSettings = $settings;
        $badSettings['settings']['locales'] = [
            ['code' => 'en', 'label' => 'English'],
            ['code' => 'sv', 'label' => 'Svenska'],
        ];
        $badSettings['settings']['content_prefixes']['page'] = 'sv';
        $report = implode('; ', content_package_plan(content_package_merge([$content, $badSettings])['package'])['problems']);
        assert_contains("Locale 'sv' collides with", $report);

        $badContent = $content;
        $badContent['content'][$aboutIndex]['translations']['en'] = [
            'title' => 'English', 'slug' => 'english-title', 'meta' => [], 'body' => [],
        ];
        $report = implode('; ', content_package_plan(content_package_merge([$badContent, $settings])['package'])['problems']);
        assert_contains("cannot store a translation for the default locale 'en'", $report);

        $badContent = $content;
        $badContent['content'][$aboutIndex]['translations']['english'] = [
            'title' => 'English', 'slug' => 'english-title', 'meta' => [], 'body' => [],
        ];
        $report = implode('; ', content_package_plan(content_package_merge([$badContent, $settings])['package'])['problems']);
        assert_contains("invalid locale 'english'", $report);

        $badContent = $content;
        $badContent['content'][$aboutIndex]['translations']['sv']['body'] = [[
            'type' => 'ghost-section', 'props' => [], 'children' => [],
        ]];
        $report = implode('; ', content_package_plan(content_package_merge([$badContent, $settings])['package'])['problems']);
        assert_contains("uses a missing component 'ghost-section'", $report);

        $badContent = $content;
        $badContent['content'][$aboutIndex]['translations']['sv']['slug'] = 'Bad Slug';
        $report = implode('; ', content_package_plan(content_package_merge([$badContent, $settings])['package'])['problems']);
        assert_contains('invalid slug', $report);

        $badContent = $content;
        $badContent['content'][$aboutIndex]['translations']['sv']['slug'] = 'home';
        $report = implode('; ', content_package_plan(content_package_merge([$badContent, $settings])['package'])['problems']);
        assert_contains("both use the effective slug 'home' in locale 'sv'", $report);

        $badContent = $content;
        $badContent['content'][] = [
            'type' => 'page', 'path' => 'sv', 'title' => 'Root collision', 'status' => 'published',
            'meta' => [], 'body' => [],
        ];
        $report = implode('; ', content_package_plan(content_package_merge([$badContent, $settings])['package'])['problems']);
        assert_contains("Locale 'sv' collides with the root content 'page:sv'", $report);

        $about = load_content_by_slug('about');
        $tempTranslationId = seed_content_translation((int) $about['id'], 'sv', [
            'title' => 'Temporary', 'slug' => 'temporary-d7',
        ]);
        $settingsOnly = content_package_export_settings();
        $settingsOnly['settings']['locales'] = [
            ['code' => 'sv', 'label' => 'Svenska'],
            ['code' => 'en', 'label' => 'English'],
        ];
        $report = implode('; ', content_package_plan(content_package_merge([$settingsOnly])['package'])['problems']);
        assert_contains('default locale cannot change while translations exist', $report);
    } finally {
        if ($tempTranslationId > 0) {
            db()->prepare("DELETE FROM content_translations WHERE id = :id")->execute(['id' => $tempTranslationId]);
        }

        if ($oldLocales === null) {
            db()->prepare("DELETE FROM settings WHERE `key` = 'locales'")->execute();
        } else {
            set_setting('locales', $oldLocales);
        }

        locale_set_current($oldLocale);
    }
});

t('a package round trip carries taxonomy translations, menu labels and prefix settings', function () {
    load_settings(true);

    $oldLocales  = get_setting('locales');
    $oldPrefixes = get_setting('taxonomy_prefixes');
    $oldLocale   = current_locale();
    $termId      = 0;
    $menuId      = 0;

    set_setting('locales', [
        ['code' => 'en', 'label' => 'English'],
        ['code' => 'sv', 'label' => 'Svenska'],
    ]);
    set_setting('taxonomy_prefixes', ['category' => ['sv' => 'kategori']]);
    locale_set_current('en');

    try {
        $term = taxonomy_term_by_base_slug('category', 'news');
        assert_true($term !== null, 'the demo category exists');
        $termId = (int) $term['id'];

        db()->prepare("DELETE FROM taxonomy_translations WHERE taxonomy_id = :id AND locale = 'sv'")->execute(['id' => $termId]);
        db()->prepare("
            INSERT INTO taxonomy_translations (taxonomy_id, locale, name, slug, description, created_at, updated_at)
            VALUES (:id, 'sv', 'Nyheter', 'nyheter', 'Svenska nyheter', 1700000201, 1700000202)
        ")->execute(['id' => $termId]);

        $items = [[
            'type'     => 'url',
            'label'    => 'D8 Search',
            'slug'     => '/search',
            'target'   => '_self',
            'children' => [],
            'labels'   => ['sv' => 'D8 Sök'],
        ]];
        db()->prepare("
            INSERT INTO menus (label, slug, items, updated_at)
            VALUES ('D8 Labels', 'd8-labels', :items, :now)
        ")->execute(['items' => json_encode($items, JSON_UNESCAPED_SLASHES), 'now' => time()]);
        $menuId = (int) db()->lastInsertId();

        $beforeContent  = content_package_export_content();
        $beforeSettings = content_package_export_settings();

        $termItem = null;
        foreach ($beforeContent['taxonomies'] as $item) {
            if (($item['type'] ?? '') === 'category' && ($item['slug'] ?? '') === 'news') {
                $termItem = $item;
                break;
            }
        }

        assert_true(is_array($termItem), 'the category is in the package');
        assert_eq('Nyheter', $termItem['translations']['sv']['name'] ?? null);
        assert_eq('nyheter', $termItem['translations']['sv']['slug'] ?? null);
        assert_eq('Svenska nyheter', $termItem['translations']['sv']['description'] ?? null);
        assert_eq(1700000201, $termItem['translations']['sv']['created_at'] ?? null);
        assert_eq(1700000202, $termItem['translations']['sv']['updated_at'] ?? null);

        $labelMenu = null;
        foreach ($beforeContent['menus'] as $menu) {
            if (($menu['slug'] ?? '') === 'd8-labels') {
                $labelMenu = $menu;
                break;
            }
        }

        assert_true(is_array($labelMenu), 'the label menu is in the package');
        assert_eq('D8 Sök', $labelMenu['items'][0]['labels']['sv'] ?? null);
        assert_eq(
            ['category' => ['sv' => 'kategori']],
            $beforeSettings['settings']['taxonomy_prefixes'] ?? null,
            'the prefix setting travels with the settings document'
        );

        $plan = content_package_plan(content_package_merge([$beforeContent, $beforeSettings])['package']);
        assert_count(0, $plan['problems'], implode('; ', $plan['problems']));

        $design = taxonomy_term_by_base_slug('category', 'design');
        $staleId = 0;

        if ($design !== null) {
            db()->prepare("DELETE FROM taxonomy_translations WHERE taxonomy_id = :id AND locale = 'de'")->execute(['id' => (int) $design['id']]);
            db()->prepare("
                INSERT INTO taxonomy_translations (taxonomy_id, locale, name, slug, description, created_at, updated_at)
                VALUES (:id, 'de', 'Versteckt', 'versteckt', '', :now, :now)
            ")->execute(['id' => (int) $design['id'], 'now' => time()]);
            $staleId = (int) db()->lastInsertId();
        }

        $summary = content_package_import(content_package_merge([$beforeContent, $beforeSettings])['package']);
        assert_true($summary['content'] > 0, 'content is imported');

        $newTerm = taxonomy_term_by_base_slug('category', 'news');
        assert_true($newTerm !== null, 'the term returns with a new id');
        $translation = taxonomy_translation((int) $newTerm['id'], 'sv');
        assert_true($translation !== null, 'the taxonomy translation is imported');
        assert_eq('Nyheter', $translation['name'] ?? null);
        assert_eq('nyheter', $translation['slug'] ?? null);
        assert_eq(1700000201, (int) ($translation['created_at'] ?? 0));
        assert_eq(1700000202, (int) ($translation['updated_at'] ?? 0));

        $importedMenu = get_menu('d8-labels');
        assert_eq('D8 Sök', $importedMenu['items'][0]['labels']['sv'] ?? null, 'the menu label survives the import');

        if ($staleId > 0) {
            assert_eq(0, (int) db()->query("SELECT COUNT(*) FROM taxonomy_translations WHERE id = {$staleId}")->fetchColumn(), 'stale taxonomy translations are deleted');
        }

        assert_eq($beforeContent, content_package_export_content(), 'taxonomy translations, menu labels and content survive the round trip');
        assert_eq($beforeSettings, content_package_export_settings(), 'prefix settings survive the round trip');
    } finally {
        if ($menuId > 0 || get_menu('d8-labels') !== null) {
            db()->prepare("DELETE FROM menus WHERE slug = 'd8-labels'")->execute();
        }

        $term = taxonomy_term_by_base_slug('category', 'news');

        if ($term !== null) {
            db()->prepare("DELETE FROM taxonomy_translations WHERE taxonomy_id = :id AND locale = 'sv'")->execute(['id' => (int) $term['id']]);
        }

        db()->prepare("DELETE FROM taxonomy_translations WHERE locale = 'de' AND name = 'Versteckt'")->execute();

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
        test_clear_cache_files();
    }
});

t('the package planner validates taxonomy translations, labels and prefixes', function () {
    load_settings(true);

    $oldLocales  = get_setting('locales');
    $oldPrefixes = get_setting('taxonomy_prefixes');
    $oldLocale   = current_locale();
    $termId      = 0;
    $menuId      = 0;

    set_setting('locales', [
        ['code' => 'en', 'label' => 'English'],
        ['code' => 'sv', 'label' => 'Svenska'],
    ]);
    set_setting('taxonomy_prefixes', ['category' => ['sv' => 'kategori']]);
    locale_set_current('en');

    try {
        $term = taxonomy_term_by_base_slug('category', 'news');
        assert_true($term !== null, 'the demo category exists');
        $termId = (int) $term['id'];

        db()->prepare("DELETE FROM taxonomy_translations WHERE taxonomy_id = :id AND locale = 'sv'")->execute(['id' => $termId]);
        db()->prepare("
            INSERT INTO taxonomy_translations (taxonomy_id, locale, name, slug, description, created_at, updated_at)
            VALUES (:id, 'sv', 'Nyheter', 'nyheter', '', 1700000301, 1700000302)
        ")->execute(['id' => $termId]);

        $content  = content_package_export_content();
        $settings = content_package_export_settings();

        $termIndex = null;
        foreach ($content['taxonomies'] as $index => $item) {
            if (($item['type'] ?? '') === 'category' && ($item['slug'] ?? '') === 'news') {
                $termIndex = $index;
                break;
            }
        }

        assert_true($termIndex !== null, 'the term is in the package');

        $bad = $content;
        $bad['taxonomies'][$termIndex]['translations']['en'] = [
            'name' => 'English', 'slug' => 'english', 'description' => '',
        ];
        $report = implode('; ', content_package_plan(content_package_merge([$bad, $settings])['package'])['problems']);
        assert_contains("cannot store a translation for the default locale 'en'", $report);

        $bad = $content;
        $bad['taxonomies'][$termIndex]['translations']['english'] = [
            'name' => 'English', 'slug' => 'english', 'description' => '',
        ];
        $report = implode('; ', content_package_plan(content_package_merge([$bad, $settings])['package'])['problems']);
        assert_contains("invalid locale 'english'", $report);

        $bad = $content;
        $bad['taxonomies'][$termIndex]['translations']['sv']['name'] = '';
        $report = implode('; ', content_package_plan(content_package_merge([$bad, $settings])['package'])['problems']);
        assert_contains("translation 'sv' has no name", $report);

        $bad = $content;
        $bad['taxonomies'][$termIndex]['translations']['sv']['slug'] = 'Bad Slug';
        $report = implode('; ', content_package_plan(content_package_merge([$bad, $settings])['package'])['problems']);
        assert_contains('invalid slug', $report);

        $bad = $content;
        $bad['taxonomies'][$termIndex]['translations']['sv']['slug'] = 'design';
        $report = implode('; ', content_package_plan(content_package_merge([$bad, $settings])['package'])['problems']);
        assert_contains("both use the effective slug 'design' in locale 'sv'", $report);

        $badContent = $content;
        $badContent['menus'][0]['items'][0]['labels'] = ['en' => 'Default label'];
        $report = implode('; ', content_package_plan(content_package_merge([$badContent, $settings])['package'])['problems']);
        assert_contains("cannot store a label for the default locale 'en'", $report);

        $badContent = $content;
        $badContent['menus'][0]['items'][0]['labels'] = ['sv' => ['not', 'text']];
        $report = implode('; ', content_package_plan(content_package_merge([$badContent, $settings])['package'])['problems']);
        assert_contains("has an empty or invalid 'sv' label", $report);

        $badSettings = $settings;
        $badSettings['settings']['taxonomy_prefixes'] = [
            'category' => ['sv' => 'kategori'],
            'tag'      => ['sv' => 'kategori'],
        ];
        $report = implode('; ', content_package_plan(content_package_merge([$content, $badSettings])['package'])['problems']);
        assert_contains("share the URL prefix 'kategori'", $report);

        $badSettings = $settings;
        $badSettings['settings']['taxonomy_prefixes'] = [
            'category' => ['en' => 'sv'],
        ];
        $report = implode('; ', content_package_plan(content_package_merge([$content, $badSettings])['package'])['problems']);
        assert_contains("collides with the locale 'sv'", $report);

        $badSettings = $settings;
        $badSettings['settings']['taxonomy_prefixes'] = [
            'category' => ['sv' => 'Bad Prefix'],
        ];
        $report = implode('; ', content_package_plan(content_package_merge([$content, $badSettings])['package'])['problems']);
        assert_contains('invalid', $report);

        $badSettings = $settings;
        $badSettings['settings']['taxonomy_prefixes'] = [
            'not-a-taxonomy' => ['sv' => 'x'],
        ];
        $report = implode('; ', content_package_plan(content_package_merge([$content, $badSettings])['package'])['problems']);
        assert_contains("names unknown taxonomy 'not-a-taxonomy'", $report);

        // A settings-only import cannot switch the default while localized
        // taxonomy rows exist.
        $settingsOnly = content_package_export_settings();
        $settingsOnly['settings']['locales'] = [
            ['code' => 'sv', 'label' => 'Svenska'],
            ['code' => 'en', 'label' => 'English'],
        ];
        $report = implode('; ', content_package_plan(content_package_merge([$settingsOnly])['package'])['problems']);
        assert_contains('default locale cannot change while translations exist', $report);
    } finally {
        if ($termId > 0) {
            db()->prepare("DELETE FROM taxonomy_translations WHERE taxonomy_id = :id AND locale = 'sv'")->execute(['id' => $termId]);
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
        test_clear_cache_files();
    }
});

t('the package carries localized content-type prefixes and validates them', function () {
    load_settings(true);

    $oldLocales = get_setting('locales');
    $oldLocalized = get_setting('localized_content_prefixes');
    $oldLocale = current_locale();

    set_setting('locales', [
        ['code' => 'en', 'label' => 'English'],
        ['code' => 'sv', 'label' => 'Svenska'],
    ]);
    set_setting('localized_content_prefixes', ['blog_post' => ['sv' => 'blogg']]);
    locale_set_current('en');

    try {
        $content = content_package_export_content();
        $settings = content_package_export_settings();

        assert_eq(
            ['blog_post' => ['sv' => 'blogg']],
            $settings['settings']['localized_content_prefixes'] ?? null,
            'the localized content-type prefixes travel'
        );

        $plan = content_package_plan(content_package_merge([$content, $settings])['package']);
        assert_count(0, $plan['problems'], implode('; ', $plan['problems']));

        $badSettings = $settings;
        $badSettings['settings']['localized_content_prefixes'] = ['blog_post' => ['en' => 'blogg']];
        $report = implode('; ', content_package_plan(content_package_merge([$content, $badSettings])['package'])['problems']);
        assert_contains("cannot store the default locale 'en'", $report);

        $badSettings = $settings;
        $badSettings['settings']['taxonomy_prefixes'] = ['category' => ['sv' => 'blogg']];
        $report = implode('; ', content_package_plan(content_package_merge([$content, $badSettings])['package'])['problems']);
        assert_contains("collides with the 'blog_post' content type in locale 'sv'", $report);
    } finally {
        if ($oldLocalized === null) {
            db()->prepare("DELETE FROM settings WHERE `key` = 'localized_content_prefixes'")->execute();
        } else {
            set_setting('localized_content_prefixes', $oldLocalized);
        }

        if ($oldLocales === null) {
            db()->prepare("DELETE FROM settings WHERE `key` = 'locales'")->execute();
        } else {
            set_setting('locales', $oldLocales);
        }

        locale_set_current($oldLocale);
        settings_cache_clear();
        test_clear_cache_files();
    }
});

t('localized site settings travel as text and images stay local', function () {
    load_settings(true);

    $oldLocales      = get_setting('locales');
    $oldLocale       = current_locale();
    $oldTitle        = get_setting('site_title');
    $oldDescription  = get_setting('site_description');
    $oldSuffix       = get_setting('seo_title_suffix');
    $oldLocalized    = get_setting('localized_site_settings');
    $oldLocalizedImg = get_setting('localized_default_og_images');

    set_setting('locales', [
        ['code' => 'en', 'label' => 'English'],
        ['code' => 'sv', 'label' => 'Svenska'],
    ]);
    set_setting('site_title', 'Shared Site');
    set_setting('site_description', 'Shared description');
    set_setting('seo_title_suffix', '| Shared');
    set_setting('localized_site_settings', [
        'sv' => [
            'site_title'             => 'Delad webbplats',
            'site_description'       => 'Svensk beskrivning',
            'seo_title_suffix'       => '| Svensk',
            'consent_banner_text'    => 'Svensk samtyckestext',
            'consent_accept_label'   => 'Acceptera',
            'consent_decline_label'  => 'Avböj',
            'consent_policy_label'   => 'Integritetspolicy',
            'consent_policy_url'     => '/sv/integritet/',
            'consent_settings_label' => 'Cookieval',
            'maintenance_message'    => 'Svensk underhållstext',
        ],
    ]);
    set_setting('localized_default_og_images', [
        'sv' => 'https://example.com/svensk-og.jpg',
    ]);
    locale_set_current('en');

    try {
        $settings = content_package_export_settings();

        assert_eq(
            [
                'sv' => [
                    'site_title'             => 'Delad webbplats',
                    'site_description'       => 'Svensk beskrivning',
                    'seo_title_suffix'       => '| Svensk',
                    'consent_banner_text'    => 'Svensk samtyckestext',
                    'consent_accept_label'   => 'Acceptera',
                    'consent_decline_label'  => 'Avböj',
                    'consent_policy_label'   => 'Integritetspolicy',
                    'consent_policy_url'     => '/sv/integritet/',
                    'consent_settings_label' => 'Cookieval',
                    'maintenance_message'    => 'Svensk underhållstext',
                ],
            ],
            $settings['settings']['localized_site_settings'] ?? null,
            'localized text settings travel'
        );
        assert_eq('| Shared', $settings['settings']['seo_title_suffix'] ?? null, 'the shared title suffix travels');
        assert_false(isset($settings['settings']['localized_default_og_images']), 'site-local media settings stay out');

        $plan = content_package_plan(content_package_merge([$settings])['package']);
        assert_count(0, $plan['problems'], implode('; ', $plan['problems']));

        $before = content_package_export_settings();
        content_package_import(content_package_merge([$settings])['package']);

        assert_eq($before, content_package_export_settings(), 'localized text settings survive a settings round trip');
        assert_eq(
            ['sv' => 'https://example.com/svensk-og.jpg'],
            get_setting('localized_default_og_images'),
            'the site-local image override is left alone'
        );

        $bad = $settings;
        $bad['settings']['localized_site_settings']['sv']['default_og_image'] = 'https://example.com/bad.jpg';
        $report = implode('; ', content_package_plan(content_package_merge([$bad])['package'])['problems']);
        assert_contains("cannot carry 'default_og_image'", $report);

        $bad = $settings;
        $bad['settings']['localized_site_settings']['en'] = ['site_title' => 'English'];
        $report = implode('; ', content_package_plan(content_package_merge([$bad])['package'])['problems']);
        assert_contains("cannot store values for the default locale 'en'", $report);

        $bad = $settings;
        $bad['settings']['localized_site_settings']['sv']['site_title'] = '';
        $report = implode('; ', content_package_plan(content_package_merge([$bad])['package'])['problems']);
        assert_contains("empty or invalid 'site_title'", $report);

        $bad = $settings;
        $bad['settings']['locales'] = [
            ['code' => 'sv', 'label' => 'Svenska'],
            ['code' => 'en', 'label' => 'English'],
        ];
        $report = implode('; ', content_package_plan(content_package_merge([$bad])['package'])['problems']);
        assert_contains('default locale cannot change while localized site settings exist', $report);

        $bad = $settings;
        $bad['settings']['localized_default_og_images'] = ['sv' => 'https://example.com/local.jpg'];
        $report = implode('; ', content_package_plan(content_package_merge([$bad])['package'])['problems']);
        assert_contains("Setting 'localized_default_og_images' cannot travel", $report);
    } finally {
        foreach ([
            'locales'                     => $oldLocales,
            'site_title'                  => $oldTitle,
            'site_description'            => $oldDescription,
            'seo_title_suffix'            => $oldSuffix,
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
        test_clear_cache_files();
    }
});

t('the package planner refuses a default locale change while media translations exist', function () {
    load_settings(true);

    $oldLocales = get_setting('locales');
    $oldLocale  = current_locale();
    $mediaId    = 0;

    set_setting('locales', [
        ['code' => 'en', 'label' => 'English'],
        ['code' => 'sv', 'label' => 'Svenska'],
    ]);
    locale_set_current('en');

    try {
        $now = time();
        db()->prepare("
            INSERT INTO media (original_name, base_path, mime_type, original_size, width, height,
                               sizes_json, formats_json, lqip_base64, alt_text, description,
                               created_at, updated_at)
            VALUES ('planner-localized.jpg', '2026/12/plannerloc', 'image/jpeg', 100, 10, 10,
                    '{}', '{}', NULL, 'Shared alt', NULL, ?, ?)
        ")->execute([$now, $now]);
        $mediaId = (int) db()->lastInsertId();
        db()->prepare("
            INSERT INTO media_translations (media_id, locale, alt_text, description, created_at, updated_at)
            VALUES (?, 'sv', 'Svensk alt', '', ?, ?)
        ")->execute([$mediaId, $now, $now]);

        $settings = content_package_export_settings();
        $settings['settings']['locales'] = [
            ['code' => 'sv', 'label' => 'Svenska'],
            ['code' => 'en', 'label' => 'English'],
        ];
        $report = implode('; ', content_package_plan(content_package_merge([$settings])['package'])['problems']);

        assert_contains('default locale cannot change while media translations exist', $report);
    } finally {
        if ($mediaId > 0) {
            db()->prepare("DELETE FROM media_translations WHERE media_id = ?")->execute([$mediaId]);
            db()->prepare("DELETE FROM media WHERE id = ?")->execute([$mediaId]);
        }

        if ($oldLocales === null) {
            db()->prepare("DELETE FROM settings WHERE `key` = 'locales'")->execute();
        } else {
            set_setting('locales', $oldLocales);
        }

        locale_set_current($oldLocale);
        settings_cache_clear();
        test_clear_cache_files();
    }
});

t('the shipped theme demo stays default-only', function () {
    $demo = content_package_theme_demo();

    foreach ($demo['documents'] as $document) {
        foreach (($document['content'] ?? []) as $item) {
            assert_true(empty($item['translations']), 'demo content does not ship translations');
        }
    }
});

t('a content-only import keeps the homepage pointing at the same page', function () {
    $before = (int) (load_settings()['homepage_id'] ?? 0);
    assert_true($before > 0, 'there is a homepage to begin with');

    // Replacing content replaces every id, so the homepage has to be
    // re-matched by path or '/' starts serving the 404 page.
    content_package_import(content_package_merge([content_package_export_content()])['package']);

    $after = (int) (load_settings()['homepage_id'] ?? 0);
    $page  = load_content_by_id($after);

    assert_true($after > 0, 'the homepage survived the import');
    assert_eq('home', $page['slug'] ?? null, 'and still points at the home page');

    // A package that has no such page clears the setting instead of leaving a
    // dangling id behind.
    $without = content_package_export_content();
    $without['content'] = array_values(array_filter(
        $without['content'],
        static fn(array $item): bool => ($item['path'] ?? '') !== 'home'
    ));

    $summary = content_package_import(content_package_merge([$without])['package']);

    assert_eq('', (string) (load_settings()['homepage_id'] ?? ''), 'the homepage is unset');
    assert_true($summary['warnings'] !== [], 'and the import says so');
});

t('the package planner validates form definitions', function () {
    $document = content_package_export_content();
    $forms    = [];

    foreach ($document['forms'] as $form) {
        $forms[$form['slug']] = $form;
    }

    assert_true(isset($forms['contact']), 'the content export carries forms');
    assert_true(isset($forms['contact']['fields']['name']), 'with their fields');

    $currentPlan = content_package_plan(content_package_merge([$document])['package']);
    assert_eq(count($document['forms']), $currentPlan['create']['forms'], 'the plan counts the forms it writes');
    assert_eq(count($document['forms']), $currentPlan['delete']['forms'], 'and the forms it replaces');

    $bad = $document;
    $bad['forms'][] = [
        'slug'                => 'bad form',
        'label'               => '',
        'fields'              => [
            'company'  => ['type' => 'wibble', 'label' => ''],
            'choice'   => ['type' => 'select', 'label' => 'Choice', 'options' => []],
            'Bad-Name' => ['type' => 'text', 'label' => 'Bad name'],
        ],
        'notification_emails' => 'not-an-email',
    ];
    $bad['forms'][] = $forms['contact'];

    $report = implode('; ', content_package_plan(content_package_merge([$bad])['package'])['problems']);

    assert_contains("Form definition: the form slug 'bad form' is invalid", $report);
    assert_contains("Form definition: form 'bad form' has no label", $report);
    assert_contains("field 'company' is reserved", $report);
    assert_contains("unknown type 'wibble'", $report);
    assert_contains("field 'choice' has no options", $report);
    assert_contains("invalid field name 'Bad-Name'", $report);
    assert_contains('invalid notification address list', $report);
    assert_contains("Form 'contact' appears twice", $report);

    $notList = $document;
    $notList['forms'] = 'not a list';

    assert_contains(
        'The package forms must be a list',
        implode('; ', content_package_merge([$notList])['problems'])
    );
});

t('a content package carries forms and removing one keeps its submissions', function () {
    $slug     = 'package-form';
    $oldForms = content_package_export_content()['forms'];

    try {
        export_package_form_insert(
            $slug,
            'Package form',
            [
                'email' => ['type' => 'email', 'label' => 'Email', 'required' => true, 'help' => 'We will reply.'],
                'topic' => ['type' => 'select', 'label' => 'Topic', 'required' => false, 'options' => ['a' => 'A', 'b' => 'B']],
            ],
            'forms@example.com',
            false,
            1700000101,
            1700000102,
            false,
            true,
            'Thanks for writing',
            'We received your message.',
            [
                'sv' => [
                    'label'  => 'Paketform',
                    'fields' => [
                        'email' => ['label' => 'E-post'],
                        'topic' => ['label' => 'Ämne', 'options' => ['a' => 'A']],
                    ],
                ],
            ]
        );

        $before = content_package_export_content();
        $exported = null;

        foreach ($before['forms'] as $form) {
            if (($form['slug'] ?? '') === $slug) {
                $exported = $form;
                break;
            }
        }

        assert_true(is_array($exported), 'the custom form is exported');
        assert_eq('forms@example.com', $exported['notification_emails'] ?? null);
        assert_eq(false, $exported['notifications_enabled'] ?? null);
        assert_eq(false, $exported['store_submission'] ?? null);
        assert_eq(true, $exported['auto_reply_enabled'] ?? null);
        assert_eq('Thanks for writing', $exported['auto_reply_subject'] ?? null);
        assert_eq('We received your message.', $exported['auto_reply_body'] ?? null);
        assert_eq(1700000101, $exported['created_at'] ?? null);
        assert_eq(1700000102, $exported['updated_at'] ?? null);
        assert_eq('We will reply.', $exported['fields']['email']['help'] ?? null);
        assert_eq('Paketform', $exported['translations']['sv']['label'] ?? null);

        db()->exec('DELETE FROM form_definitions');
        $summary = content_package_import(content_package_merge([$before])['package']);

        assert_eq(count($before['forms']), $summary['forms'], 'the import reports the forms it wrote');

        $imported = form_definition($slug);

        assert_true($imported !== null, 'the form is imported');
        assert_eq('Package form', $imported['label'] ?? null);
        assert_eq('forms@example.com', $imported['notification_emails'] ?? null);
        assert_true(($imported['notifications_enabled'] ?? true) === false, 'the notification flag survives');
        assert_true(($imported['store_submission'] ?? true) === false, 'the store flag survives');
        assert_true(($imported['auto_reply_enabled'] ?? false) === true, 'the auto-reply flag survives');
        assert_eq('Thanks for writing', $imported['auto_reply_subject'] ?? null);
        assert_eq('We received your message.', $imported['auto_reply_body'] ?? null);
        assert_eq('We will reply.', $imported['fields']['email']['help'] ?? null);
        assert_eq(['a' => 'A', 'b' => 'B'], $imported['fields']['topic']['options'] ?? null);
        assert_eq('Paketform', $imported['translations']['sv']['label'] ?? null);
        assert_eq(['a' => 'A'], $imported['translations']['sv']['fields']['topic']['options'] ?? null);
        assert_eq(
            $before['forms'],
            content_package_export_content()['forms'],
            'the form definitions survive the round trip exactly'
        );

        db()->prepare("
            INSERT INTO form_submissions (form_type, data, status, created_at, updated_at)
            VALUES (:type, '{}', 'new', :now, :now)
        ")->execute(['type' => $slug, 'now' => time()]);

        $without = content_package_export_content();
        $without['forms'] = array_values(array_filter(
            $without['forms'],
            static fn(array $form): bool => ($form['slug'] ?? '') !== $slug
        ));

        $summary = content_package_import(content_package_merge([$without])['package']);

        assert_eq(count($without['forms']), $summary['forms'], 'the form count follows the package');
        assert_eq(null, form_definition($slug), 'the form omitted from the package is removed');
        assert_eq(
            1,
            (int) db()->query("SELECT COUNT(*) FROM form_submissions WHERE form_type = 'package-form'")->fetchColumn(),
            'its submissions are kept'
        );
    } finally {
        db()->prepare("DELETE FROM form_submissions WHERE form_type = :type")->execute(['type' => $slug]);
        export_package_restore_forms($oldForms);
    }
});

t('a content package without forms leaves the saved forms alone', function () {
    $before   = form_definition_map();
    $document = content_package_export_content();
    unset($document['forms']);

    $merged = content_package_merge([$document]);
    assert_false($merged['package']['has_forms'], 'an older content package has no forms section');

    $plan = content_package_plan($merged['package']);
    assert_eq(0, $plan['create']['forms']);
    assert_eq(0, $plan['delete']['forms']);

    content_package_import($merged['package']);

    assert_eq($before, form_definition_map(), 'the forms already on the site stay');
});

exit(test_summary());
