<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Taxonomies
|--------------------------------------------------------------------------
|
| The declaration layer: the core Category/Tag defaults, how a theme overrides
| or removes them, which content types offer which, and the read helpers the
| front end and theme use.
|
*/

require __DIR__ . '/bootstrap.php';
test_fresh_database();

t('the core defaults are category and tag', function () {
    $tax = theme_taxonomies([]);

    assert_true(isset($tax['category'], $tax['tag']), 'both defaults exist');
    assert_eq(false, $tax['category']['multiple'], 'a category is one term per item');
    assert_eq(true, $tax['tag']['multiple'], 'a tag is many');
    assert_eq('category', $tax['category']['url_prefix'], 'the prefix defaults to the name');
});

t('a theme can override, add and remove taxonomies', function () {
    $tax = theme_taxonomies([
        'category' => ['label_plural' => 'Sections', 'url_prefix' => 'section'],
        'tag'      => false,
        'topic'    => ['label' => 'Topic', 'url_prefix' => 'topic'],
    ]);

    assert_true(!isset($tax['tag']), 'false removes a default');
    assert_eq('section', $tax['category']['url_prefix'], 'an override wins');
    assert_eq('Sections', $tax['category']['label_plural'], 'the overridden label is kept');
    assert_eq('Category', $tax['category']['label'], 'an unmentioned default key survives');
    assert_eq(false, $tax['category']['multiple'], 'and so does its cardinality');
    assert_eq('Topic', $tax['topic']['label'], 'a new taxonomy is added');
    assert_eq(true, $tax['topic']['multiple'], 'and normalised to many by default');
});

t('each content type names the taxonomies it offers', function () {
    assert_eq(['category', 'tag'], content_type_taxonomies('blog_post'));
    assert_eq(['category'], content_type_taxonomies('portfolio_item'));
    assert_eq([], content_type_taxonomies('page'), 'a page offers none');
});

t('an unknown name in a content type is ignored', function () {
    // The shipped theme names only declared taxonomies; this pins the contract
    // that an undeclared one cannot leak into the editor.
    assert_eq([], content_type_taxonomies('does-not-exist'));
});

t('taxonomy_url() builds the archive URL from the declaration', function () {
    assert_eq('/category/news/', taxonomy_url('category', 'news'));
    assert_eq('/tag/web-design/', taxonomy_url('tag', 'web-design'));
});

t('the primary taxonomy is the single-term one by default', function () {
    assert_eq('category', taxonomy_primary_name());
});

t('a page carries its terms keyed by declared taxonomy name', function () {
    $page = load_content_by_slug('blog/welcome-to-our-blog');

    assert_true(is_array($page), 'the seeded post loads');

    $tax = content_taxonomies($page);

    assert_true(array_key_exists('category', $tax), 'category is a key');
    assert_true(array_key_exists('tag', $tax), 'tag is a key even when empty');
    assert_eq('News', $tax['category'][0]['name'] ?? null, 'the post carries its category');
    assert_eq('Web Design', $tax['tag'][0]['name'] ?? null, 'and its tag');
});

t('health reports the taxonomy declarations', function () {
    $byLabel = [];

    foreach (health_checks() as $check) {
        $byLabel[$check['label']] = $check['status'];
    }

    assert_eq('ok', $byLabel['Theme taxonomies'] ?? null, 'the shipped theme declares usable taxonomies');
});

t('a menu link can name a taxonomy', function () {
    $prepared = menu_items_prepare([
        ['type' => 'taxonomy', 'taxonomy' => 'category', 'label' => 'News', 'slug' => 'news', 'children' => []],
        ['type' => 'taxonomy', 'taxonomy' => 'topic', 'label' => 'Ghost', 'slug' => 'news', 'children' => []],
    ]);

    assert_eq(url('category/news'), $prepared[0]['url'], 'a declared taxonomy resolves to its archive');
    assert_eq(false, $prepared[0]['broken'], 'and the term exists');
    assert_eq(true, $prepared[1]['broken'], 'an undeclared taxonomy is broken');
});

t('the legacy category and tag menu kinds still resolve', function () {
    $prepared = menu_items_prepare([
        ['type' => 'category', 'label' => 'News', 'slug' => 'news', 'children' => []],
    ]);

    assert_eq(url('category/news'), $prepared[0]['url'], 'the legacy kind names its own taxonomy');
    assert_eq(false, $prepared[0]['broken'], 'and still resolves');
});

t('process_menu_items() keeps the taxonomy name', function () {
    $processed = process_menu_items([
        ['type' => 'taxonomy', 'taxonomy' => 'category', 'label' => 'News', 'slug' => 'news'],
    ]);

    assert_eq('taxonomy', $processed[0]['type'] ?? null, 'the kind survives a save');
    assert_eq('category', $processed[0]['taxonomy'] ?? null, 'and so does its taxonomy');
});

t('taxonomy prefixes can be localized by theme and settings', function () {
    $oldLocales      = get_setting('locales');
    $oldPrefixes     = get_setting('taxonomy_prefixes');
    $oldLocale       = current_locale();

    set_setting('locales', [
        ['code' => 'en', 'label' => 'English'],
        ['code' => 'sv', 'label' => 'Svenska'],
    ]);
    set_setting('taxonomy_prefixes', ['category' => ['sv' => 'kategori']]);
    locale_set_current('en');

    try {
        assert_eq('/category/news/', taxonomy_url('category', 'news'));
        assert_eq('/sv/kategori/news/', taxonomy_url('category', 'news', 'sv'));

        set_setting('taxonomy_prefixes', [
            'category' => ['en' => 'section', 'sv' => 'kategori'],
        ]);
        assert_eq('/section/news/', taxonomy_url('category', 'news'), 'a setting can move the default locale too');

        $tax = theme_taxonomies([
            'category' => ['url_prefixes' => ['sv' => 'kategori', 'de' => 'kategorie']],
        ]);
        assert_eq(
            ['sv' => 'kategori', 'de' => 'kategorie'],
            $tax['category']['url_prefixes'] ?? null,
            'the theme can declare per-locale defaults'
        );
        assert_eq('category', taxonomy_theme_prefix('category', 'de'), 'the base prefix remains the fallback');
    } finally {
        if ($oldLocales === null) {
            db()->prepare("DELETE FROM settings WHERE `key` = 'locales'")->execute();
        } else {
            set_setting('locales', $oldLocales);
        }

        if ($oldPrefixes === null) {
            db()->prepare("DELETE FROM settings WHERE `key` = 'taxonomy_prefixes'")->execute();
        } else {
            set_setting('taxonomy_prefixes', $oldPrefixes);
        }

        locale_set_current($oldLocale);
        load_settings(true);
    }
});

t('taxonomy prefix validation catches path collisions', function () {
    $locales = [
        ['code' => 'en', 'label' => 'English'],
        ['code' => 'sv', 'label' => 'Svenska'],
    ];
    $settings = [
        'locales'          => $locales,
        'content_prefixes' => ['blog_post' => 'blog'],
        'taxonomy_prefixes' => [],
    ];

    assert_eq([], taxonomy_prefix_problems($settings), 'the shipped defaults are clean');

    $bad = $settings;
    $bad['taxonomy_prefixes'] = [
        'category' => ['sv' => 'kategori'],
        'tag'      => ['sv' => 'kategori'],
    ];
    assert_contains("share the URL prefix 'kategori'", implode('; ', taxonomy_prefix_problems($bad)), 'duplicates are refused');

    $bad = $settings;
    $bad['taxonomy_prefixes'] = ['category' => ['sv' => 'search']];
    assert_contains("reserved URL prefix 'search'", implode('; ', taxonomy_prefix_problems($bad)), 'reserved paths are refused');

    $bad = $settings;
    $bad['taxonomy_prefixes'] = ['category' => ['sv' => 'blog']];
    assert_contains("collides with the 'blog_post' content type", implode('; ', taxonomy_prefix_problems($bad)), 'content prefixes are refused');

    $bad = $settings;
    $bad['taxonomy_prefixes'] = ['category' => ['sv' => 'Bad Prefix']];
    assert_contains("invalid URL prefix 'Bad Prefix'", implode('; ', taxonomy_prefix_problems($bad)), 'invalid prefixes are refused');

    $bad = $settings;
    $bad['taxonomy_prefixes'] = ['category' => ['en' => 'sv']];
    assert_contains("collides with the locale 'sv'", implode('; ', taxonomy_prefix_problems($bad)), 'a root prefix cannot equal a locale code');

    $localeProblems = locale_problems($locales, $bad);
    assert_true($localeProblems !== [], 'locale validation uses the effective taxonomy prefix');
});

t('deleting a taxonomy translation restores its fallback archive URL', function () {
    $oldLocales  = get_setting('locales');
    $oldPrefixes = get_setting('taxonomy_prefixes');
    $oldLocale   = current_locale();
    $termId      = 0;

    set_setting('locales', [
        ['code' => 'en', 'label' => 'English'],
        ['code' => 'sv', 'label' => 'Svenska'],
    ]);
    set_setting('taxonomy_prefixes', ['category' => ['sv' => 'kategori']]);
    locale_set_current('en');

    try {
        $now = time();
        db()->prepare("
            INSERT INTO taxonomy (taxonomy_type, content_type, name, slug, description, created_at, updated_at)
            VALUES ('category', '', 'D12 Delete Topic', 'd12-delete-topic', 'Base term', ?, ?)
        ")->execute([$now, $now]);
        $termId = (int) db()->lastInsertId();

        db()->prepare("
            INSERT INTO taxonomy_translations (taxonomy_id, locale, name, slug, description, created_at, updated_at)
            VALUES (?, 'sv', 'D12 Delete Ämne', 'd12-delete-amne', 'Svensk term', ?, ?)
        ")->execute([$termId, $now, $now]);

        db()->prepare("
            INSERT INTO redirects (from_path, to_path, status, hits, created_at)
            VALUES ('sv/kategori/d12-delete-topic', 'sv/kategori/d12-delete-amne', 301, 0, ?)
        ")->execute([$now]);

        assert_true(delete_taxonomy_translation('category', $termId, 'sv'), 'the translation is deleted');
        assert_eq(null, taxonomy_translation($termId, 'sv'), 'the translation row is gone');
        assert_eq(null, redirect_find('sv/kategori/d12-delete-topic'), 'the fallback archive is live again');
        assert_eq(
            'sv/kategori/d12-delete-topic',
            redirect_find('sv/kategori/d12-delete-amne')['to_path'] ?? null,
            'the old translated URL redirects to the fallback'
        );

        assert_false(delete_taxonomy_translation('category', $termId, 'sv'), 'deleting it again is a no-op');
        assert_false(delete_taxonomy_translation('category', $termId, default_locale()), 'the default row is not a translation');
    } finally {
        if ($termId > 0) {
            taxonomy_delete('category', $termId);
        }

        db()->prepare("
            DELETE FROM redirects
            WHERE from_path LIKE '%d12-delete%'
               OR to_path LIKE '%d12-delete%'
        ")->execute();

        if ($oldLocales === null) {
            db()->prepare("DELETE FROM settings WHERE `key` = 'locales'")->execute();
        } else {
            set_setting('locales', $oldLocales);
        }

        if ($oldPrefixes === null) {
            db()->prepare("DELETE FROM settings WHERE `key` = 'taxonomy_prefixes'")->execute();
        } else {
            set_setting('taxonomy_prefixes', $oldPrefixes);
        }

        locale_set_current($oldLocale);
        load_settings(true);
        test_clear_cache_files();
    }
});

t('taxonomy translations save, move URLs and keep fallbacks working', function () {
    $oldLocales      = get_setting('locales');
    $oldPrefixes     = get_setting('taxonomy_prefixes');
    $oldLocale       = current_locale();
    $termId          = 0;

    set_setting('locales', [
        ['code' => 'en', 'label' => 'English'],
        ['code' => 'sv', 'label' => 'Svenska'],
        ['code' => 'de', 'label' => 'Deutsch'],
    ]);
    set_setting('taxonomy_prefixes', ['category' => ['sv' => 'kategori']]);
    locale_set_current('en');

    try {
        save_taxonomy('category', [
            'name'        => 'D8 Topic',
            'slug'        => 'd8-topic',
            'description' => 'Base term',
        ]);

        $term = taxonomy_term_by_base_slug('category', 'd8-topic');
        assert_true($term !== null, 'the base term is created');
        $termId = (int) $term['id'];

        // Adding a translation moves the previously reachable fallback URL.
        save_taxonomy('category', [
            'id'           => $termId,
            'name'         => 'D8 Topic',
            'slug'         => 'd8-topic',
            'description'  => 'Base term',
            'translations' => [
                'sv' => ['name' => 'D8 Ämne', 'slug' => 'd8-amne', 'description' => 'Svensk term'],
            ],
        ]);

        $translation = taxonomy_translation($termId, 'sv');
        assert_true($translation !== null, 'the translation is saved');
        assert_eq('D8 Ämne', $translation['name'] ?? null);
        assert_eq('d8-amne', $translation['slug'] ?? null);

        $redirect = redirect_find('sv/kategori/d8-topic');
        assert_true($redirect !== null, 'the old fallback locale URL gets a redirect');
        assert_eq('sv/kategori/d8-amne', $redirect['to_path'] ?? null);

        save_taxonomy('category', [
            'id'           => $termId,
            'name'         => 'D8 Topic',
            'slug'         => 'd8-topic',
            'description'  => 'Base term',
            'translations' => [
                'sv' => ['name' => 'D8 Ämne', 'slug' => 'd8-amne-2', 'description' => 'Svensk term'],
            ],
        ]);

        $redirect = redirect_find('sv/kategori/d8-amne');
        assert_true($redirect !== null, 'changing a translation slug redirects its old URL');
        assert_eq('sv/kategori/d8-amne-2', $redirect['to_path'] ?? null);

        save_taxonomy('category', [
            'id'          => $termId,
            'name'        => 'D8 Topic',
            'slug'        => 'd8-topic-2',
            'description' => 'Base term',
        ]);

        $redirect = redirect_find('category/d8-topic');
        assert_true($redirect !== null, 'a base slug change redirects the default archive');
        assert_eq('category/d8-topic-2', $redirect['to_path'] ?? null);

        $redirect = redirect_find('de/category/d8-topic');
        assert_true($redirect !== null, 'a fallback locale also redirects');
        assert_eq('de/category/d8-topic-2', $redirect['to_path'] ?? null);

        assert_eq(
            $termId,
            (int) (taxonomy_term_by_effective_slug('category', 'd8-amne-2', 'sv')['id'] ?? 0),
            'the translated archive keeps its localized slug'
        );
        assert_eq(
            $termId,
            (int) (taxonomy_term_by_effective_slug('category', 'd8-topic-2', 'de')['id'] ?? 0),
            'an untranslated locale uses the base fallback'
        );
    } finally {
        if ($termId > 0) {
            taxonomy_delete('category', $termId);
        }

        db()->exec("
            DELETE FROM redirects
            WHERE from_path LIKE '%d8-topic%'
               OR from_path LIKE '%d8-amne%'
               OR to_path LIKE '%d8-topic%'
               OR to_path LIKE '%d8-amne%'
        ");

        if ($oldLocales === null) {
            db()->prepare("DELETE FROM settings WHERE `key` = 'locales'")->execute();
        } else {
            set_setting('locales', $oldLocales);
        }

        if ($oldPrefixes === null) {
            db()->prepare("DELETE FROM settings WHERE `key` = 'taxonomy_prefixes'")->execute();
        } else {
            set_setting('taxonomy_prefixes', $oldPrefixes);
        }

        locale_set_current($oldLocale);
        load_settings(true);
        test_clear_cache_files();
    }
});

t('menu item labels and taxonomy links follow the locale', function () {
    $oldLocales  = get_setting('locales');
    $oldPrefixes = get_setting('taxonomy_prefixes');
    $oldLocale   = current_locale();
    $term        = taxonomy_term_by_base_slug('category', 'news');
    $menuId      = 0;

    assert_true($term !== null, 'the demo category exists');
    $termId = (int) $term['id'];

    set_setting('locales', [
        ['code' => 'en', 'label' => 'English'],
        ['code' => 'sv', 'label' => 'Svenska'],
    ]);
    set_setting('taxonomy_prefixes', ['category' => ['sv' => 'kategori']]);

    db()->prepare("DELETE FROM taxonomy_translations WHERE taxonomy_id = :id AND locale = 'sv'")->execute(['id' => $termId]);
    db()->prepare("
        INSERT INTO taxonomy_translations (taxonomy_id, locale, name, slug, description, created_at, updated_at)
        VALUES (:id, 'sv', 'Nyheter', 'nyheter', 'Svenska nyheter', :now, :now)
    ")->execute(['id' => $termId, 'now' => time()]);

    try {
        locale_set_current('sv');

        $prepared = menu_items_prepare([
            [
                'type'     => 'taxonomy',
                'taxonomy' => 'category',
                'label'    => 'News',
                'slug'     => 'news',
                'labels'   => ['sv' => 'Nyheter'],
                'children' => [],
            ],
        ]);

        assert_eq('Nyheter', $prepared[0]['label'] ?? null, 'the menu label follows the locale');
        assert_eq(url('sv/kategori/nyheter'), $prepared[0]['url'] ?? null, 'the link uses the localized prefix and slug');
        assert_eq(false, $prepared[0]['broken'] ?? null);

        locale_set_current('en');

        $prepared = menu_items_prepare([
            [
                'type'     => 'taxonomy',
                'taxonomy' => 'category',
                'label'    => 'News',
                'slug'     => 'news',
                'labels'   => ['sv' => 'Nyheter'],
                'children' => [],
            ],
        ]);

        assert_eq('News', $prepared[0]['label'] ?? null, 'the default label is the fallback');
        assert_eq(url('category/news'), $prepared[0]['url'] ?? null, 'the default link stays unchanged');

        $processed = process_menu_items([
            [
                'type'     => 'taxonomy',
                'taxonomy' => 'category',
                'label'    => 'News',
                'slug'     => 'news',
                'labels'   => ['sv' => 'Nyheter'],
            ],
        ]);
        assert_eq(['sv' => 'Nyheter'], $processed[0]['labels'] ?? null, 'label translations survive menu processing');

        assert_false(menus_have_label_translations(), 'the seed carries no label translations');

        db()->prepare("
            INSERT INTO menus (label, slug, items, updated_at)
            VALUES ('D8 Label Check', 'd8-label-check', :items, :now)
        ")->execute([
            'items' => json_encode([[
                'type'     => 'url',
                'label'    => 'Search',
                'slug'     => '/search',
                'target'   => '_self',
                'children' => [],
                'labels'   => ['sv' => 'Sök'],
            ]], JSON_UNESCAPED_SLASHES),
            'now' => time(),
        ]);
        $menuId = (int) db()->lastInsertId();

        assert_true(menus_have_label_translations(), 'localized menu labels are detected for default-change protection');
    } finally {
        if ($menuId > 0) {
            db()->prepare("DELETE FROM menus WHERE id = :id")->execute(['id' => $menuId]);
        }

        db()->prepare("DELETE FROM taxonomy_translations WHERE taxonomy_id = :id AND locale = 'sv'")->execute(['id' => $termId]);

        if ($oldLocales === null) {
            db()->prepare("DELETE FROM settings WHERE `key` = 'locales'")->execute();
        } else {
            set_setting('locales', $oldLocales);
        }

        if ($oldPrefixes === null) {
            db()->prepare("DELETE FROM settings WHERE `key` = 'taxonomy_prefixes'")->execute();
        } else {
            set_setting('taxonomy_prefixes', $oldPrefixes);
        }

        locale_set_current($oldLocale);
        load_settings(true);
    }
});

exit(test_summary());
