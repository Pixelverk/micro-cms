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

exit(test_summary());
