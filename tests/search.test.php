<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Front-end search
|--------------------------------------------------------------------------
*/

require __DIR__ . '/bootstrap.php';
test_fresh_database();

/**
 * Create a published page with body text, index it, and return its id.
 */
function search_seed(string $slug, string $title, string $text, string $body = '', array $overrides = []): int
{
    $components = $body !== ''
        ? [['type' => 'quill-editor', 'props' => ['content' => $body], 'children' => []]]
        : [];

    $id = seed_content(array_merge([
        'slug'  => $slug,
        'title' => $title,
        'meta'  => ['description' => $text],
        'body'  => $components,
    ], $overrides));

    search_index_content($id);

    return $id;
}

/**
 * Run the same assertions under both backends, so a host with FTS5 and one
 * without are held to one contract.
 */
function search_each_backend(callable $body): void
{
    foreach ([false, true] as $fts5) {
        search_override_fts5($fts5);

        try {
            $body($fts5);
        } finally {
            search_override_fts5(null);
        }
    }
}

t('the installer builds the search index', function () {
    // test_fresh_database() restores a template built by the real installer,
    // so this asserts what a fresh install ships with.
    $unindexed = (int) db()->query("SELECT COUNT(*) FROM content WHERE search_text IS NULL OR search_text = ''")->fetchColumn();

    assert_eq(0, $unindexed, 'every seeded item has searchable text');
});

t('search_extract_text() turns components into prose', function () {
    $body = [
        ['type' => 'hero-section', 'props' => ['title' => 'Hello', 'text' => '<p>World</p>'], 'children' => []],
    ];

    $text = search_extract_text($body);

    assert_contains('Hello', $text);
    assert_contains('World', $text);
    assert_not_contains('hero-section', $text, 'component names are not indexed');
    assert_not_contains('<p>', $text, 'markup is not indexed');
});

t('search_extract_text() separates block elements', function () {
    // strip_tags() alone would produce "find.That".
    $text = search_extract_text('<p>easy to find.</p><p>That principle guides us.</p>');

    assert_contains('find. That', $text);
    assert_not_contains('find.That', $text);
});

t('search_extract_text() skips non-prose props', function () {
    $body = ['type' => 'hero-section', 'props' => ['image' => 'hero.png', 'icon' => 'star-glyph', 'title' => 'Real title']];

    $text = search_extract_text($body);

    assert_contains('Real title', $text);
    assert_not_contains('hero.png', $text, 'image references are not searchable');
    assert_not_contains('star-glyph', $text, 'icon names are not searchable');
});

t('search_build_text() includes the title, meta and body', function () {
    $text = search_build_text(
        [['type' => 'quill-editor', 'props' => ['content' => '<p>Body words</p>']]],
        ['description' => 'Description words', 'excerpt' => 'Excerpt words'],
        'Title words'
    );

    foreach (['Title words', 'Description words', 'Excerpt words', 'Body words'] as $expected) {
        assert_contains($expected, $text);
    }
});

t('saving content indexes it', function () {
    $id = search_seed('search-index', 'Indexed Page', 'A description', '<p>UniqueSearchableWord</p>');

    $stored = db()->prepare("SELECT search_text FROM content WHERE id = :id");
    $stored->execute(['id' => $id]);

    assert_contains('UniqueSearchableWord', (string) $stored->fetchColumn());
});

t('search_reindex_all() rebuilds the whole index', function () {
    db()->exec("UPDATE content SET search_text = NULL");

    $count = search_reindex_all();

    assert_true($count > 0, 'there is content to index');

    $unindexed = (int) db()->query("SELECT COUNT(*) FROM content WHERE search_text IS NULL OR search_text = ''")->fetchColumn();
    assert_eq(0, $unindexed, 'every item was rebuilt');

    assert_true(search_content('About Us')['total'] >= 1, 'seeded content is searchable after a rebuild');
});

t('search finds content by body text', function () {
    search_seed('search-body', 'Body Page', 'description', '<p>The quick brown fox jumps.</p>');

    $result = search_content('brown fox');

    assert_true($result['total'] >= 1, 'should match');
    assert_eq('Body Page', $result['items'][0]['title']);
});

t('search is case-insensitive and matches titles', function () {
    search_seed('search-case', 'Capitalised Title', 'nothing here');

    assert_true(search_content('capitalised')['total'] >= 1, 'lowercase query matches the title');
    assert_true(search_content('CAPITALISED')['total'] >= 1, 'uppercase query matches too');
});

t('short and empty queries are refused', function () {
    assert_false(search_query_is_valid(''));
    assert_false(search_query_is_valid('a'));
    assert_false(search_query_is_valid(' '));
    assert_true(search_query_is_valid('ab'));

    $result = search_content('a');
    assert_eq(0, $result['total'], 'a one-character query runs nothing');
});

t('unpublished content never appears in results', function () {
    $draft = search_seed('search-draft', 'Draft Unique', 'UniqueDraftDescription', '', [
        'status' => 'draft',
        'published_at' => null,
    ]);
    $archived = search_seed('search-archived', 'Archived Unique', 'UniqueArchivedDescription', '', [
        'status' => 'archived',
        'published_at' => null,
    ]);
    $future = search_seed('search-future', 'Future Unique', 'UniqueFutureDescription', '', [
        'published_at' => time() + 86400,
    ]);

    $_SESSION = [];

    assert_eq(0, search_content('UniqueDraftDescription')['total'], 'drafts are excluded');
    assert_eq(0, search_content('UniqueArchivedDescription')['total'], 'archived is excluded');
    assert_eq(0, search_content('UniqueFutureDescription')['total'], 'future-dated content is excluded');
});

t('an editor previewing can find unpublished content', function () {
    search_seed('search-preview-only', 'Preview Only', 'PreviewOnlyDescription', '', [
        'status' => 'draft',
        'published_at' => null,
    ]);

    test_preview_request();
    assert_true(search_content('PreviewOnlyDescription')['total'] >= 1, 'preview sees drafts');

    test_anonymous_request();
    assert_eq(0, search_content('PreviewOnlyDescription')['total'], 'visitors do not');
});

t('results can be filtered by content type', function () {
    search_seed('search-type-page', 'TypePageMarker', 'TypePageMarker', '');
    search_seed('search-type-post', 'TypePostMarker', 'TypePostMarker', '', ['type' => 'blog_post']);

    assert_true(search_content('TypePageMarker')['total'] >= 1);
    assert_eq(0, search_content('TypePageMarker', ['type' => 'blog_post'])['total'], 'type filter excludes pages');
    assert_true(search_content('TypePageMarker', ['type' => 'page'])['total'] >= 1);
});

t('results can be filtered by category and tag', function () {
    $pdo = db();
    $now = time();

    $pageId = search_seed('search-tax-page', 'TaxPageMarker', 'TaxPageMarker', '');

    // The demo seeds a 'news' blog category and a slug is unique per type, so
    // this fixture uses a slug of its own.
    $pdo->prepare("INSERT INTO taxonomy (taxonomy_type, content_type, name, slug, created_at, updated_at) VALUES ('category', 'page', 'News', 'page-news', :now, :now)")
        ->execute(['now' => $now]);
    $categoryId = (int) $pdo->lastInsertId();

    $pdo->prepare("INSERT INTO taxonomy (taxonomy_type, content_type, name, slug, created_at, updated_at) VALUES ('tag', 'page', 'Featured', 'featured', :now, :now)")
        ->execute(['now' => $now]);
    $tagId = (int) $pdo->lastInsertId();

    $pdo->prepare("INSERT INTO taxonomy_term_relationships (content_type, content_id, taxonomy_id) VALUES ('page', :id, :tax)")
        ->execute(['id' => $pageId, 'tax' => $categoryId]);
    $pdo->prepare("INSERT INTO taxonomy_term_relationships (content_type, content_id, taxonomy_id) VALUES ('page', :id, :tax)")
        ->execute(['id' => $pageId, 'tax' => $tagId]);

    assert_true(search_content('TaxPageMarker', ['taxonomy' => ['category' => 'page-news']])['total'] >= 1, 'category filter matches');
    assert_true(search_content('TaxPageMarker', ['taxonomy' => ['tag' => 'featured']])['total'] >= 1, 'tag filter matches');
    assert_eq(0, search_content('TaxPageMarker', ['taxonomy' => ['category' => 'missing']])['total'], 'unknown term matches nothing');
});

t('results paginate', function () {
    for ($i = 1; $i <= 15; $i++) {
        search_seed('search-page-' . $i, "Paged Marker {$i}", 'PagedMarkerText', '');
    }

    $first = search_content('PagedMarkerText', [], 1);

    assert_true($first['total'] >= 15, 'all items counted');
    assert_eq(search_per_page(), count($first['items']), 'first page is full');
    assert_true($first['pages'] >= 2, 'more than one page');

    $second = search_content('PagedMarkerText', [], 2);
    assert_true(count($second['items']) > 0, 'second page has items');

    // Pages must not repeat rows.
    $firstIds = array_column($first['items'], 'id');
    $secondIds = array_column($second['items'], 'id');
    assert_count(0, array_intersect($firstIds, $secondIds), 'pages do not overlap');
});

t('search_excerpt() centres the match and truncates', function () {
    $text = str_repeat('filler ', 40) . 'needle' . str_repeat(' filler', 40);

    $excerpt = search_excerpt($text, 'needle', 60);

    assert_contains('needle', $excerpt);
    assert_true(mb_strlen($excerpt) < 90, 'excerpt is trimmed');
    assert_contains('…', $excerpt, 'truncation is marked');

    // A term that is absent falls back to the beginning.
    $noMatch = search_excerpt('short text', 'absent');
    assert_eq('short text', $noMatch);
});

t('search_highlight() marks matches without breaking escaping', function () {
    $highlighted = search_highlight(e('A <script> design'), 'design');

    assert_contains('<mark>design</mark>', $highlighted);
    assert_contains('&lt;script&gt;', $highlighted, 'the text stays escaped');
    assert_not_contains('<script>', $highlighted, 'no raw markup leaks in');
});

t('search_item_url() honours URL prefixes and the homepage', function () {
    $settings = load_settings();
    $theme = theme_config();

    $page = ['id' => 999, 'slug' => 'about', 'type' => 'page'];
    assert_eq(url('about/'), search_item_url($page));

    $post = ['id' => 998, 'slug' => 'hello', 'type' => 'blog_post'];
    $prefix = $settings['content_prefixes']['blog_post'] ?? $theme['content_types']['blog_post']['url_prefix'] ?? '';
    assert_contains(trim((string) $prefix, '/') . '/hello', search_item_url($post));

    if (!empty($settings['homepage_id'])) {
        $home = ['id' => (int) $settings['homepage_id'], 'slug' => 'home', 'type' => 'page'];
        assert_eq(url(''), search_item_url($home), 'the homepage resolves to the site root');
    }
});

t('search results are never indexable', function () {
    assert_contains('noindex', search_robots());
});

t('like_escape() makes the LIKE wildcards literal', function () {
    assert_eq('100\\%', like_escape('100%'));
    assert_eq('a\\_b', like_escape('a_b'));
    assert_eq('c\\\\d', like_escape('c\\d'));
});

t('search_fts_query() quotes the query so FTS operators cannot run', function () {
    assert_eq('"brown fox"*', search_fts_query('brown fox'));
    assert_eq('"say ""hi"""*', search_fts_query('say "hi"'));
    assert_eq('"NEAR("*', search_fts_query('NEAR('));
});

t('the FTS5 probe can be forced either way', function () {
    search_override_fts5(false);
    assert_false(search_fts5_available());

    search_override_fts5(true);
    assert_true(search_fts5_available());

    search_override_fts5(null);
    assert_true(is_bool(search_fts5_available()), 'the real probe answers without error');
});

t('a query containing % or _ matches literally on both backends', function () {
    search_seed('wildcard-page', 'Wildcard Marker', 'Progress is 100% done, a_b naming');

    search_each_backend(function () {
        assert_true(search_content('100%')['total'] >= 1, 'a literal percent is found');
        assert_true(search_content('a_b')['total'] >= 1, 'a literal underscore is found');
        assert_eq(0, search_content('%%')['total'], '%% is not a match-everything wildcard');
        assert_eq(0, search_content('__')['total'], '__ is not a match-everything wildcard');
    });
});

t('an author name finds the post on both backends', function () {
    search_seed('author-page', 'Author Marker', 'byline', '', [
        'meta' => ['description' => 'byline', 'author' => 'Imelda Quist'],
    ]);

    search_each_backend(function () {
        assert_true(search_content('Imelda Quist')['total'] >= 1, 'the author is indexed');
    });
});

t('a category or tag name finds its item on both backends', function () {
    $pdo = db();
    $now = time();

    $id = search_seed('taxname-page', 'TaxName Marker', 'plain text', '');

    $pdo->prepare("INSERT INTO taxonomy (taxonomy_type, content_type, name, slug, created_at, updated_at) VALUES ('category', 'page', 'Procedural Zebra', 'proc-zebra', :now, :now)")
        ->execute(['now' => $now]);
    $category = (int) $pdo->lastInsertId();

    $pdo->prepare("INSERT INTO taxonomy (taxonomy_type, content_type, name, slug, created_at, updated_at) VALUES ('tag', 'page', 'Quiet Lighthouse', 'quiet-lighthouse', :now, :now)")
        ->execute(['now' => $now]);
    $tag = (int) $pdo->lastInsertId();

    $pdo->prepare("INSERT INTO taxonomy_term_relationships (content_type, content_id, taxonomy_id) VALUES ('page', :id, :tax)")
        ->execute(['id' => $id, 'tax' => $category]);
    $pdo->prepare("INSERT INTO taxonomy_term_relationships (content_type, content_id, taxonomy_id) VALUES ('page', :id, :tax)")
        ->execute(['id' => $id, 'tax' => $tag]);

    search_each_backend(function () {
        assert_true(search_content('Procedural Zebra')['total'] >= 1, 'the category name finds it');
        assert_true(search_content('Quiet Lighthouse')['total'] >= 1, 'the tag name finds it');
    });
});

t('LIKE still answers when the FTS index is present but FTS5 is not', function () {
    search_seed('nofts-page', 'NoFts Marker', 'NoFtsDescription', '');

    search_override_fts5(true);
    assert_true(search_content('NoFtsDescription')['total'] >= 1, 'the index answers first');

    search_override_fts5(false);
    assert_true(search_fts_table_exists(), 'the derived index is still in the database');
    assert_true(search_content('NoFtsDescription')['total'] >= 1, 'LIKE answers anyway');

    search_override_fts5(null);
});

t('the derived FTS index follows a save, a rebuild and a purge', function () {
    search_override_fts5(true);

    $id = search_seed('fts-lifecycle', 'Lifecycle Marker', 'LifecycleDescription', '');
    assert_true(search_content('LifecycleDescription')['total'] >= 1, 'a saved item is searchable');

    // Start from no index at all: a rebuild recreates and fills it.
    db()->exec('UPDATE content SET search_text = NULL');
    db()->exec('DROP TABLE IF EXISTS content_fts');
    search_reindex_all();

    assert_true(search_fts_table_exists(), 'the rebuild recreates the index');
    assert_true(search_content('LifecycleDescription')['total'] >= 1, 'and fills it');

    purge_content($id);
    $stmt = db()->prepare('SELECT COUNT(*) FROM content_fts WHERE rowid = :id');
    $stmt->execute(['id' => $id]);
    assert_eq(0, (int) $stmt->fetchColumn(), 'a purge drops the index row');

    search_override_fts5(null);
});

t('a translation save stores searchable text and indexes it', function () {
    $oldLocales = get_setting('locales');
    $oldLocale  = current_locale();
    $contentId  = 0;
    $translationId = 0;

    set_setting('locales', [
        ['code' => 'en', 'label' => 'English'],
        ['code' => 'sv', 'label' => 'Svenska'],
    ]);
    locale_set_current('en');

    try {
        $contentId = seed_content([
            'type'         => 'blog_post',
            'slug'         => 'd6-save-base',
            'title'        => 'D6 Save Base',
            'status'       => 'published',
            'published_at' => time() - 10,
            'body'         => [],
        ]);
        search_index_content($contentId);

        $translationId = save_content_translation($contentId, 'sv', [
            'title' => 'D6 Sök Titel',
            'slug'  => 'd6-sok-titel',
            'meta'  => ['description' => 'D6SvenskMetaMarker'],
            'body'  => [[
                'type'     => 'quill-editor',
                'props'    => ['content' => '<p>D6SvenskBodyMarker</p>'],
                'children' => [],
            ]],
        ]);

        assert_true($translationId > 0, 'the translation is saved');

        $stored = db()->prepare('SELECT search_text FROM content_translations WHERE id = :id');
        $stored->execute(['id' => $translationId]);
        $text = (string) $stored->fetchColumn();

        assert_contains('D6 Sök Titel', $text);
        assert_contains('D6SvenskMetaMarker', $text);
        assert_contains('D6SvenskBodyMarker', $text);

        search_each_backend(function () {
            $result = search_content('D6SvenskBodyMarker', [], 1, 'sv');

            assert_true($result['total'] >= 1, 'the translated body is searchable');
            assert_eq('D6 Sök Titel', $result['items'][0]['title'] ?? null);
            assert_eq('d6-sok-titel', $result['items'][0]['slug'] ?? null);
            assert_eq(url('sv/blog/d6-sok-titel/'), $result['items'][0]['url'] ?? null);
            assert_contains('D6SvenskBodyMarker', (string) ($result['items'][0]['excerpt'] ?? ''));

            assert_eq(0, search_content('D6SvenskBodyMarker')['total'], 'default search does not use the translation text');
        });
    } finally {
        db()->prepare("DELETE FROM redirects WHERE from_path LIKE 'sv/blog/d6-save-%'")->execute();

        if ($contentId > 0) {
            db()->prepare("DELETE FROM content_translations WHERE content_id = :id")->execute(['id' => $contentId]);
            db()->prepare("DELETE FROM content WHERE id = :id")->execute(['id' => $contentId]);
        }

        if ($oldLocales === null) {
            db()->prepare("DELETE FROM settings WHERE `key` = 'locales'")->execute();
        } else {
            set_setting('locales', $oldLocales);
        }

        locale_set_current($oldLocale);
    }
});

t('non-default search returns only translated results with localized URLs', function () {
    $oldLocales = get_setting('locales');
    $oldLocale  = current_locale();
    $translatedId = 0;
    $fallbackId   = 0;
    $taxonomyId   = 0;

    set_setting('locales', [
        ['code' => 'en', 'label' => 'English'],
        ['code' => 'sv', 'label' => 'Svenska'],
    ]);
    locale_set_current('en');

    try {
        db()->prepare("INSERT INTO taxonomy (taxonomy_type, content_type, name, slug, created_at, updated_at) VALUES ('category', 'page', 'D6 Category', 'd6-category', :now, :now)")
            ->execute(['now' => time()]);
        $taxonomyId = (int) db()->lastInsertId();

        $translatedId = seed_content([
            'type'         => 'blog_post',
            'slug'         => 'd6-result-base',
            'title'        => 'D6 Result Base',
            'status'       => 'published',
            'published_at' => time() - 20,
            'body'         => [[
                'type'     => 'quill-editor',
                'props'    => ['content' => '<p>D6BaseBodyMarker</p>'],
                'children' => [],
            ]],
        ]);
        search_index_content($translatedId);

        save_content_translation($translatedId, 'sv', [
            'title' => 'D6 Resultat Svensk',
            'slug'  => 'd6-resultat-svensk',
            'meta'  => ['description' => 'D6ResultatMeta'],
            'body'  => [[
                'type'     => 'quill-editor',
                'props'    => ['content' => '<p>D6TranslationBodyMarker</p>'],
                'children' => [],
            ]],
        ]);

        db()->prepare("INSERT INTO taxonomy_term_relationships (content_type, content_id, taxonomy_id) VALUES ('blog_post', :id, :tax)")
            ->execute(['id' => $translatedId, 'tax' => $taxonomyId]);

        $fallbackId = seed_content([
            'type'         => 'page',
            'slug'         => 'd6-fallback-page',
            'title'        => 'D6 Fallback Page',
            'status'       => 'published',
            'published_at' => time() - 20,
            'body'         => [[
                'type'     => 'quill-editor',
                'props'    => ['content' => '<p>D6FallbackBodyMarker</p>'],
                'children' => [],
            ]],
        ]);
        search_index_content($fallbackId);

        search_each_backend(function () {
            $translated = search_content('D6TranslationBodyMarker', [], 1, 'sv');

            assert_true($translated['total'] >= 1, 'the translation is found');
            assert_eq('D6 Resultat Svensk', $translated['items'][0]['title'] ?? null);
            assert_eq('d6-resultat-svensk', $translated['items'][0]['slug'] ?? null);
            assert_eq(url('sv/blog/d6-resultat-svensk/'), $translated['items'][0]['url'] ?? null);

            assert_eq(0, search_content('D6FallbackBodyMarker', [], 1, 'sv')['total'], 'fallback pages are excluded');
            assert_eq(0, search_content('D6BaseBodyMarker', [], 1, 'sv')['total'], 'only translated fields are searched');
            assert_true(search_content('D6BaseBodyMarker', [], 1, 'en')['total'] >= 1, 'default search still reads base fields');
            assert_true(search_content('D6FallbackBodyMarker', [], 1, 'en')['total'] >= 1, 'default search still finds fallback pages');

            $byTaxonomy = search_content('D6 Category', [], 1, 'sv');
            assert_true($byTaxonomy['total'] >= 1, 'a shared taxonomy name still finds translated content');
            assert_eq('D6 Resultat Svensk', $byTaxonomy['items'][0]['title'] ?? null);

            assert_true(
                search_content('D6TranslationBodyMarker', ['type' => 'blog_post', 'taxonomy' => ['category' => 'd6-category']], 1, 'sv')['total'] >= 1,
                'type and taxonomy filters still apply'
            );
            assert_eq(
                0,
                search_content('D6TranslationBodyMarker', ['type' => 'page'], 1, 'sv')['total'],
                'the type filter excludes the post'
            );
        });
    } finally {
        db()->prepare("DELETE FROM redirects WHERE from_path LIKE 'sv/blog/d6-result-%'")->execute();

        if ($translatedId > 0) {
            db()->prepare("DELETE FROM taxonomy_term_relationships WHERE content_id = :id")->execute(['id' => $translatedId]);
        }

        if ($taxonomyId > 0) {
            db()->prepare("DELETE FROM taxonomy WHERE id = :id")->execute(['id' => $taxonomyId]);
        }

        foreach ([$fallbackId, $translatedId] as $id) {
            if ($id > 0) {
                db()->prepare("DELETE FROM content_translations WHERE content_id = :id")->execute(['id' => $id]);
                db()->prepare("DELETE FROM content WHERE id = :id")->execute(['id' => $id]);
            }
        }

        if ($oldLocales === null) {
            db()->prepare("DELETE FROM settings WHERE `key` = 'locales'")->execute();
        } else {
            set_setting('locales', $oldLocales);
        }

        locale_set_current($oldLocale);
    }
});

t('the translation index follows a save, a rebuild and a purge', function () {
    $oldLocales = get_setting('locales');
    $oldLocale  = current_locale();
    $contentId  = 0;
    $translationId = 0;

    set_setting('locales', [
        ['code' => 'en', 'label' => 'English'],
        ['code' => 'sv', 'label' => 'Svenska'],
    ]);
    locale_set_current('en');
    search_override_fts5(true);

    try {
        $contentId = seed_content([
            'slug'         => 'd6-pre-d6-base',
            'title'        => 'D6 Pre D6 Base',
            'status'       => 'published',
            'published_at' => time() - 20,
            'body'         => [],
        ]);
        search_index_content($contentId);

        $translationId = seed_content_translation($contentId, 'sv', [
            'title' => 'D6 Pre D6 Title',
            'slug'  => 'd6-pre-d6-sv',
            'meta'  => ['description' => 'PreD6Meta'],
            'body'  => [[
                'type'     => 'quill-editor',
                'props'    => ['content' => '<p>PreD6BodyMarker</p>'],
                'children' => [],
            ]],
        ]);

        db()->prepare("UPDATE content_translations SET search_text = NULL WHERE id = :id")->execute(['id' => $translationId]);
        db()->exec('DROP TABLE IF EXISTS content_translation_fts');

        assert_eq(0, search_content('PreD6BodyMarker', [], 1, 'sv')['total'], 'pre-index text is missing before a rebuild');

        search_reindex_all();

        $stored = db()->prepare('SELECT search_text FROM content_translations WHERE id = :id');
        $stored->execute(['id' => $translationId]);
        assert_contains('PreD6BodyMarker', (string) $stored->fetchColumn());
        assert_true(search_fts_table_exists('content_translation_fts'), 'the rebuild creates the translation index');
        assert_true(search_content('PreD6BodyMarker', [], 1, 'sv')['total'] >= 1, 'the rebuilt translation is searchable');

        save_content_translation($contentId, 'sv', [
            'title' => 'D6 Post D6 Title',
            'slug'  => 'd6-post-d6-sv',
            'meta'  => ['description' => 'PostD6Meta'],
            'body'  => [[
                'type'     => 'quill-editor',
                'props'    => ['content' => '<p>PostD6BodyMarker</p>'],
                'children' => [],
            ]],
        ]);

        assert_eq(0, search_content('PreD6BodyMarker', [], 1, 'sv')['total'], 'the old text leaves the index');
        assert_true(search_content('PostD6BodyMarker', [], 1, 'sv')['total'] >= 1, 'the new text enters the index');

        $currentTranslationId = (int) db()->query("SELECT id FROM content_translations WHERE content_id = {$contentId} AND locale = 'sv'")->fetchColumn();

        purge_content($contentId);

        assert_eq(
            0,
            (int) db()->query("SELECT COUNT(*) FROM content_translation_fts WHERE rowid = {$currentTranslationId}")->fetchColumn(),
            'a purge drops the translation index row'
        );
    } finally {
        search_override_fts5(null);
        db()->prepare("DELETE FROM redirects WHERE from_path LIKE 'sv/d6-pre-d6-%' OR from_path LIKE 'sv/d6-post-d6-%'")->execute();

        if ($contentId > 0) {
            db()->prepare("DELETE FROM content_translations WHERE content_id = :id")->execute(['id' => $contentId]);
            db()->prepare("DELETE FROM content WHERE id = :id")->execute(['id' => $contentId]);
        }

        if ($oldLocales === null) {
            db()->prepare("DELETE FROM settings WHERE `key` = 'locales'")->execute();
        } else {
            set_setting('locales', $oldLocales);
        }

        locale_set_current($oldLocale);
    }
});

t('locale search URLs follow the locale', function () {
    $oldLocales = get_setting('locales');
    $oldLocale  = current_locale();
    $settings   = load_settings();

    set_setting('locales', [
        ['code' => 'en', 'label' => 'English'],
        ['code' => 'sv', 'label' => 'Svenska'],
    ]);
    locale_set_current('en');

    try {
        assert_eq(url('search'), locale_search_url(default_locale()), 'the default locale keeps /search');
        assert_eq(url('sv/search'), locale_search_url('sv'), 'another locale prefixes the search URL');
        assert_eq(url('sv/blog/hej'), search_item_url(['id' => 997, 'slug' => 'hej', 'type' => 'blog_post'], 'sv'));

        if (!empty($settings['homepage_id'])) {
            $home = ['id' => (int) $settings['homepage_id'], 'slug' => 'home', 'type' => 'page'];
            assert_eq(url('sv'), search_item_url($home, 'sv'), 'the homepage resolves to the locale home');
        }
    } finally {
        if ($oldLocales === null) {
            db()->prepare("DELETE FROM settings WHERE `key` = 'locales'")->execute();
        } else {
            set_setting('locales', $oldLocales);
        }

        locale_set_current($oldLocale);
    }
});

t('translated taxonomy names and slugs are searchable', function () {
    $oldLocales = get_setting('locales');
    $oldLocale  = current_locale();
    $termId     = 0;
    $contentId  = 0;

    set_setting('locales', [
        ['code' => 'en', 'label' => 'English'],
        ['code' => 'sv', 'label' => 'Svenska'],
    ]);
    locale_set_current('en');

    try {
        $now = time();
        db()->prepare("
            INSERT INTO taxonomy (taxonomy_type, content_type, name, slug, description, created_at, updated_at)
            VALUES ('category', '', 'D8 Search Category', 'd8-search-base', '', :now, :now)
        ")->execute(['now' => $now]);
        $termId = (int) db()->lastInsertId();

        db()->prepare("
            INSERT INTO taxonomy_translations (taxonomy_id, locale, name, slug, description, created_at, updated_at)
            VALUES (:id, 'sv', 'D8 Sök Kategori', 'd8-search-sv', '', :now, :now)
        ")->execute(['id' => $termId, 'now' => $now]);

        $contentId = seed_content([
            'type'         => 'blog_post',
            'slug'         => 'd8-search-base-post',
            'title'        => 'D8 Search Post',
            'status'       => 'published',
            'published_at' => $now - 20,
            'body'         => [],
        ]);
        $translationId = seed_content_translation($contentId, 'sv', [
            'title' => 'D8 Sök Inlägg',
            'slug'  => 'd8-search-sv-post',
            'meta'  => [],
            'body'  => [],
        ]);
        db()->prepare("
            INSERT INTO taxonomy_term_relationships (content_type, content_id, taxonomy_id)
            VALUES ('blog_post', :content_id, :taxonomy_id)
        ")->execute(['content_id' => $contentId, 'taxonomy_id' => $termId]);

        search_reindex_all();

        search_each_backend(function () use ($contentId) {
            $found = search_content('D8 Sök Kategori', [], 1, 'sv');
            assert_true($found['total'] >= 1, 'the localized taxonomy name finds translated content');
            assert_eq('D8 Sök Inlägg', $found['items'][0]['title'] ?? null);

            assert_eq(
                0,
                search_content('D8 Search Category', [], 1, 'sv')['total'],
                'the default term name is not used for a translated term in the non-default locale'
            );

            $filtered = search_content('D8 Sök Inlägg', [
                'type'     => 'blog_post',
                'taxonomy' => ['category' => 'd8-search-sv'],
            ], 1, 'sv');
            assert_true($filtered['total'] >= 1, 'a taxonomy filter accepts the localized slug');

            assert_eq(
                0,
                search_content('D8 Sök Inlägg', [
                    'type'     => 'blog_post',
                    'taxonomy' => ['category' => 'd8-search-base'],
                ], 1, 'sv')['total'],
                'the default slug no longer matches that locale when a translation exists'
            );

            assert_true(
                search_content('D8 Search Category', [], 1, 'en')['total'] >= 1,
                'default search still uses the default taxonomy name'
            );
        });
    } finally {
        if ($termId > 0) {
            db()->prepare("DELETE FROM taxonomy_term_relationships WHERE taxonomy_id = :id")->execute(['id' => $termId]);
            db()->prepare("DELETE FROM taxonomy_translations WHERE taxonomy_id = :id")->execute(['id' => $termId]);
            db()->prepare("DELETE FROM taxonomy WHERE id = :id")->execute(['id' => $termId]);
        }

        if ($contentId > 0) {
            db()->prepare("DELETE FROM content_translations WHERE content_id = :id")->execute(['id' => $contentId]);
            db()->prepare("DELETE FROM content WHERE id = :id")->execute(['id' => $contentId]);
        }

        if ($oldLocales === null) {
            db()->prepare("DELETE FROM settings WHERE `key` = 'locales'")->execute();
        } else {
            set_setting('locales', $oldLocales);
        }

        locale_set_current($oldLocale);
    }
});

exit(test_summary());
