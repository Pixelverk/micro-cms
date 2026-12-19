<?php
declare(strict_types=1);

require __DIR__ . '/bootstrap.php';
test_fresh_database();

t('editor mode wraps only top-level components', function () {
    $page = load_content_by_slug('about');
    assert_true(is_array($page), 'the demo About page exists');

    $public = render_page($page)['body'];
    assert_not_contains('cms-editor-section', $public, 'public pages carry no editor wrapper');

    $editor = render_page($page + [
        'editor'     => true,
        'editor_css' => url('admin/assets/editor-canvas.css'),
    ])['body'];

    assert_eq(
        count($page['components']),
        substr_count($editor, 'class="cms-editor-section"'),
        'one wrapper per top-level component'
    );
    assert_contains('data-component-path="0"', $editor);
    assert_contains('data-component-label="About Hero Section"', $editor);
    assert_contains("href='" . url('admin/assets/editor-canvas.css') . "'", $editor);
    assert_not_contains('data-component-label="Team Member"', $editor, 'nested components are not wrapped');
});

t('a rich-text body is one wrapped top-level component', function () {
    $page = load_content_by_slug('blog/welcome-to-our-blog');
    assert_true(is_array($page), 'the demo blog post exists');

    $editor = render_page($page + ['editor' => true])['body'];

    assert_eq(1, substr_count($editor, 'class="cms-editor-section"'));
    assert_contains('data-component-label="Rich Text"', $editor);
});

t('editor mode skips the site raw scripts', function () {
    set_setting('header_scripts', '<script id="cms-test-raw-marker"></script>');

    try {
        $page = load_content_by_slug('about');
        assert_true(is_array($page));

        $public = render_page($page)['body'];
        assert_contains('cms-test-raw-marker', $public, 'public pages keep site scripts');

        $editor = render_page($page + ['editor' => true])['body'];
        assert_not_contains('cms-test-raw-marker', $editor, 'the editor canvas skips site scripts');
    } finally {
        set_setting('header_scripts', '');
    }
});

t('the CSP nonce is only added to the editor preview', function () {
    $page = load_content_by_slug('about');
    assert_true(is_array($page), 'the demo About page exists');

    $page['components'][] = [
        'type'     => 'sample-component',
        'props'    => ['title' => 'Nonce check'],
        'children' => [],
    ];

    $public = render_page($page)['body'];
    $editor = render_page($page + ['editor' => true])['body'];

    assert_contains('JS from component: sample-component', $public, 'the component JS is still on the public page');
    assert_not_contains('<script nonce=', $public, 'the public page carries no nonce');
    assert_contains('<script nonce="' . e(csp_nonce()) . '">', $editor, 'the editor preview carries the request nonce');
});

t('the preview page uses the public path rather than the admin endpoint', function () {
    $existing = load_content_by_slug('about');
    assert_true(is_array($existing));

    $payload = content_editor_payload('page', [
        'id'     => (string) $existing['id'],
        'type'   => 'page',
        'title'  => 'About Us',
        'slug'   => 'about',
        'status' => 'published',
    ], $existing, (int) $existing['id']);

    assert_eq([], $payload['errors'], 'a complete form has no errors');

    $page = content_editor_preview_page('page', $payload, $existing);

    assert_eq('about', $page['path']);
    assert_eq((int) $existing['id'], $page['id']);

    $html = render_page($page + ['editor' => true])['body'];
    assert_contains("rel='canonical'", $html);
    assert_not_contains('/admin/content/preview', $html);
});

t('the builder reports errors without throwing or writing', function () {
    $payload = content_editor_payload('page', [
        'title'  => '',
        'slug'   => '',
        'status' => 'not-a-status',
    ]);

    assert_true(isset($payload['errors']['title']));
    assert_true(isset($payload['errors']['slug']));
    assert_true(isset($payload['errors']['status']));
    assert_true(is_array($payload['content']['body']), 'a best-effort body is still returned');
});


t('design values validate and stay on top-level components', function () {
    $payload = content_editor_payload('page', [
        'title'  => 'Design validation',
        'slug'   => 'design-validation',
        'status' => 'draft',
        'components' => [
            '0' => [
                'type'     => 'cta-section',
                'variant'  => 'dark',
                'class'    => 'band band-feature',
                'html_id'  => 'band',
                'props'    => ['title' => 'CTA', 'text' => 'Text', 'url' => '#', 'linktext' => 'Go'],
                'children' => [
                    '0' => [
                        'type'    => 'cta-section',
                        'variant' => 'light',
                        'props'   => ['title' => 'Child', 'text' => 'Text', 'url' => '#', 'linktext' => 'Go'],
                    ],
                ],
            ],
        ],
    ]);

    assert_eq([], $payload['errors'], 'valid design values pass');

    $node = $payload['content']['body'][0];
    assert_eq('dark', $node['variant']);
    assert_eq('band band-feature', $node['class']);
    assert_eq('band', $node['html_id']);
    assert_false(isset($node['children'][0]['variant']), 'nested design values are not stored');
});

t('invalid design values are rejected', function () {
    $base = [
        'title'  => 'Design errors',
        'slug'   => 'design-errors',
        'status' => 'draft',
        'components' => [
            '0' => [
                'type'    => 'cta-section',
                'variant' => 'missing',
                'class'   => 'bad"class',
                'html_id' => 'duplicate-id',
                'props'   => ['title' => 'CTA'],
            ],
            '1' => [
                'type'    => 'cta-section',
                'html_id' => 'duplicate-id',
                'props'   => ['title' => 'CTA two'],
            ],
            '2' => [
                'type'    => 'cta-section',
                'html_id' => '1bad',
                'props'   => ['title' => 'CTA three'],
            ],
        ],
    ];

    $payload = content_editor_payload('page', $base);

    assert_true(isset($payload['errors']['design_variant']));
    assert_true(isset($payload['errors']['design_class']));
    assert_true(isset($payload['errors']['design_id']));
    assert_true(isset($payload['errors']['design_id_duplicate']));
});

t('the public wrapper appears only when design values are set', function () {
    $page = load_content_by_slug('about');
    assert_true(is_array($page));

    $plain = render_page($page)['body'];
    assert_not_contains('cms-section', $plain);

    $page['components'][0] = [
        'type'     => 'cta-section',
        'variant'  => 'dark',
        'class'    => 'band-feature',
        'html_id'  => 'about-band',
        'props'    => ['title' => 'CTA', 'text' => 'Text', 'url' => '#', 'linktext' => 'Go'],
        'children' => [],
    ];

    $designed = render_page($page)['body'];

    assert_contains('class="cms-section cms-variant-dark band-feature"', $designed);
    assert_contains('id="about-band"', $designed);
    assert_contains('data-variant="dark"', $designed);
    assert_eq(1, substr_count($designed, 'class="cms-section'), 'only the designed section is wrapped');

    $editor = render_page($page + ['editor' => true])['body'];
    assert_contains('class="cms-editor-section cms-section cms-variant-dark band-feature"', $editor);
});

t('the editor builds a translation without changing shared fields', function () {
    $oldLocales = get_setting('locales');
    $oldLocale  = current_locale();
    $id         = 0;

    set_setting('locales', [
        ['code' => 'en', 'label' => 'English'],
        ['code' => 'sv', 'label' => 'Svenska'],
    ]);
    locale_set_current('en');

    try {
        $id = seed_content([
            'slug'         => 'editor-translation-base',
            'title'        => 'Base page',
            'status'       => 'published',
            'layout'       => 'blog',
            'header'       => 'site-header',
            'footer'       => 'site-footer',
            'meta'         => ['description' => 'Base description'],
            'body'         => [[
                'type'     => 'hero-section',
                'props'    => ['title' => 'Base hero', 'subtitle' => 'Base subtitle'],
                'children' => [],
            ]],
            'published_at' => time() - 100,
        ]);

        $existing = load_content_by_id_admin($id);
        $payload  = content_editor_payload('page', [
            'title'            => 'Translated page',
            'slug'             => 'editor-translation-sv',
            'status'           => 'draft',
            'layout'           => 'landing',
            'header'           => 'not-a-header',
            'footer'           => 'not-a-footer',
            'parent_id'        => '1',
            'meta_description' => 'Translated description',
            'taxonomies'       => ['category' => ['999999']],
            'components'       => [[
                'type'     => 'hero-section',
                'props'    => ['title' => 'Translated hero', 'subtitle' => 'Translated subtitle'],
                'children' => [],
            ]],
        ], $existing, $id, 'sv');

        assert_eq([], $payload['errors'], 'the translation form validates');
        assert_eq('sv', $payload['locale']);

        $content = $payload['content'];
        assert_eq('Translated page', $content['title']);
        assert_eq('editor-translation-sv', $content['slug']);
        assert_eq('Translated description', $content['meta']['description']);
        assert_eq('Translated hero', $content['body'][0]['props']['title']);
        assert_eq('published', $content['status'], 'status is shared');
        assert_eq('blog', $content['layout'], 'layout is shared');
        assert_eq('site-header', $content['header'], 'header is shared');
        assert_eq('site-footer', $content['footer'], 'footer is shared');
        assert_eq(null, $content['parent_id'], 'parent is shared');
        assert_eq($existing['published_at'], $content['published_at'], 'publish date is shared');
        assert_eq([], $payload['taxonomies'], 'taxonomies are shared');

        $stored = load_content_by_id_admin($id);
        assert_eq('Base page', $stored['title'], 'the builder wrote nothing');
        assert_eq('editor-translation-base', $stored['slug']);

        $preview = content_editor_preview_page('page', $payload, $existing, 'sv');
        assert_eq('sv/editor-translation-sv', $preview['path']);
        assert_eq('sv', $preview['locale']);
        assert_eq(false, $preview['locale_fallback']);
        assert_eq('Translated page', $preview['title']);
        assert_eq('published', $preview['status']);
        assert_eq('blog', $preview['layout']);
    } finally {
        if ($id > 0) {
            db()->prepare("DELETE FROM content_translations WHERE content_id = :id")->execute(['id' => $id]);
            db()->prepare("DELETE FROM content WHERE id = :id")->execute(['id' => $id]);
        }

        if ($oldLocales === null) {
            db()->prepare("DELETE FROM settings WHERE `key` = 'locales'")->execute();
        } else {
            set_setting('locales', $oldLocales);
        }

        locale_set_current($oldLocale);
    }
});

t('translation slugs must be unique within the locale', function () {
    $oldLocales = get_setting('locales');
    $oldLocale  = current_locale();
    $firstId = 0;
    $secondId = 0;
    $thirdId = 0;
    $translationId = 0;

    set_setting('locales', [
        ['code' => 'en', 'label' => 'English'],
        ['code' => 'sv', 'label' => 'Svenska'],
    ]);
    locale_set_current('en');

    try {
        $firstId = seed_content([
            'slug'         => 'locale-slug-a',
            'title'        => 'Locale slug A',
            'status'       => 'published',
            'published_at' => time() - 10,
        ]);
        $secondId = seed_content([
            'slug'         => 'locale-slug-b',
            'title'        => 'Locale slug B',
            'status'       => 'published',
            'published_at' => time() - 10,
        ]);
        $thirdId = seed_content([
            'slug'         => 'locale-slug-c',
            'title'        => 'Locale slug C',
            'status'       => 'published',
            'published_at' => time() - 10,
        ]);
        $translationId = seed_content_translation($firstId, 'sv', [
            'title' => 'Locale slug A SV',
            'slug'  => 'locale-slug-a-sv',
        ]);

        $first  = load_content_by_id_admin($firstId);
        $second = load_content_by_id_admin($secondId);

        // The third item's untranslated fallback slug is live in Swedish too.
        $payload = content_editor_payload('page', [
            'title'      => 'Locale slug B SV',
            'slug'       => 'locale-slug-c',
            'components' => [],
        ], $second, $secondId, 'sv');
        assert_true(isset($payload['errors']['slug']), 'a fallback base slug is reserved');

        $payload = content_editor_payload('page', [
            'title'      => 'Locale slug B SV',
            'slug'       => 'locale-slug-a-sv',
            'components' => [],
        ], $second, $secondId, 'sv');
        assert_true(isset($payload['errors']['slug']), 'another translation slug is reserved');

        $own = content_editor_payload('page', [
            'title'      => 'Locale slug A SV',
            'slug'       => 'locale-slug-a-sv',
            'components' => [],
        ], $first, $firstId, 'sv');
        assert_eq([], $own['errors'], 'an item can update its own translation');

        $free = content_editor_payload('page', [
            'title'      => 'Locale slug B SV',
            'slug'       => 'locale-slug-b-sv',
            'components' => [],
        ], $second, $secondId, 'sv');
        assert_eq([], $free['errors'], 'a free translated slug is accepted');
    } finally {
        if ($translationId > 0) {
            db()->prepare("DELETE FROM content_translations WHERE id = :id")->execute(['id' => $translationId]);
        }

        foreach ([$thirdId, $secondId, $firstId] as $id) {
            if ($id > 0) {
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

t('a translation keeps the shared taxonomy terms', function () {
    $oldLocales = get_setting('locales');
    $oldLocale  = current_locale();

    set_setting('locales', [
        ['code' => 'en', 'label' => 'English'],
        ['code' => 'sv', 'label' => 'Svenska'],
    ]);
    locale_set_current('en');

    try {
        $post     = load_content_by_slug('blog/welcome-to-our-blog');
        assert_true(is_array($post), 'the demo blog post exists');

        $existing = load_content_by_id_admin((int) $post['id']);
        $expected = [];

        foreach (content_type_taxonomies('blog_post') as $taxonomyName) {
            $expected[$taxonomyName] = array_map(
                'intval',
                array_column($existing['taxonomies'][$taxonomyName] ?? [], 'id')
            );
        }

        $payload = content_editor_payload('blog_post', [
            'title'      => 'Translated post',
            'slug'       => 'translated-post-sv',
            'taxonomies' => ['category' => ['999999'], 'tag' => []],
            'components' => [[
                'type'     => 'quill-editor',
                'props'    => ['content' => '<p>Translated body</p>'],
                'children' => [],
            ]],
        ], $existing, (int) $post['id'], 'sv');

        assert_eq([], $payload['errors'], 'the translated post validates');
        assert_eq($expected, $payload['taxonomies'], 'crafted taxonomies are ignored and the base terms stay');

        $preview = content_editor_preview_page('blog_post', $payload, $existing, 'sv');

        foreach ($expected as $taxonomyName => $termIds) {
            assert_eq(
                $termIds,
                array_map('intval', array_column($preview['taxonomies'][$taxonomyName] ?? [], 'id')),
                "the preview keeps the shared {$taxonomyName} terms"
            );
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

exit(test_summary());
