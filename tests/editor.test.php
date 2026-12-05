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

exit(test_summary());
