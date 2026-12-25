<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Editor preview endpoint (end-to-end)
|--------------------------------------------------------------------------
|
| The editor canvas posts the real form to /admin/content/preview and renders
| the response. This suite checks the permissions, CSRF, no-write contract and
| the two layouts the editor serves: an assembled page and a rich-text post.
|
| Like http.test.php, this file re-executes itself in a child process so the
| server starts after the seeded database is in place.
|
*/

if (getenv('CMS_TEST_EDITOR_HTTP') !== '1') {
    $child = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__);

    $output = [];
    $exitCode = 0;
    exec('CMS_TEST_EDITOR_HTTP=1 ' . $child . ' 2>&1', $output, $exitCode);

    echo implode("\n", $output), "\n";
    exit($exitCode);
}

require __DIR__ . '/bootstrap.php';

if (!extension_loaded('curl')) {
    echo "FAIL editor HTTP suite — the curl extension is required\n";
    exit(1);
}

$port = 8523 + random_int(0, 400);
$base = "http://127.0.0.1:{$port}";
$cookieJar = test_tmp_root() . '/editor-cookies.txt';

test_fresh_database();
test_clear_cache_files();

$server = proc_open(
    [PHP_BINARY, '-S', "127.0.0.1:{$port}", __DIR__ . '/router.php'],
    [0 => ['pipe', 'r'], 1 => ['file', test_tmp_root() . '/editor-http-server.log', 'a'], 2 => ['file', test_tmp_root() . '/editor-http-server.log', 'a']],
    $pipes,
    CMS_PATH,
    ['CMS_CONFIG_FILE' => CMS_PATH . '/tests/config.server.php'] + $_ENV
);

if (!is_resource($server)) {
    echo "FAIL editor HTTP suite — could not start the test server\n";
    exit(1);
}

/**
 * Wait for the server to accept connections.
 */
function editor_http_ready(string $base): bool
{
    for ($i = 0; $i < 60; $i++) {
        $ch = curl_init($base . '/');
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 2]);
        curl_exec($ch);
        $status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        if ($status > 0) {
            return true;
        }

        usleep(100000);
    }

    return false;
}

/**
 * Perform a request and return [status, body, headers].
 */
function editor_http(string $method, string $url, bool $useCookies = true, array $post = [], array $headers = []): array
{
    global $cookieJar;

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_TIMEOUT        => 10,
        CURLOPT_CUSTOMREQUEST  => strtoupper($method),
        CURLOPT_HEADER         => true,
    ]);

    if ($useCookies) {
        curl_setopt($ch, CURLOPT_COOKIEJAR, $cookieJar);
        curl_setopt($ch, CURLOPT_COOKIEFILE, $cookieJar);
    }

    if ($headers) {
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
    }

    if ($post) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post));
    }

    $response  = curl_exec($ch);
    $headerSize = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    $status    = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $error     = curl_error($ch);
    curl_close($ch);

    if ($response === false) {
        throw new RuntimeException("request failed: {$error}");
    }

    return [$status, substr($response, $headerSize), substr($response, 0, $headerSize)];
}

function editor_http_login(string $base, string $username = 'admin', string $password = 'admin'): void
{
    global $cookieJar;

    file_put_contents($cookieJar, '');

    [, $loginPage] = editor_http('GET', $base . '/admin/login');

    if (!preg_match('/name="_token" value="([^"]+)"/', $loginPage, $matches)) {
        throw new RuntimeException('login page did not contain a CSRF token');
    }

    [$status] = editor_http('POST', $base . '/admin/login', true, [
        'username' => $username,
        'password' => $password,
        '_token'   => $matches[1],
    ]);

    if ($status !== 302) {
        throw new RuntimeException("login failed with status {$status}");
    }
}

function editor_http_token(string $base, int $id, string $type, string $locale = ''): string
{
    $path = '/admin/content/edit?id=' . $id . '&type=' . $type
        . ($locale !== '' ? '&locale=' . urlencode($locale) : '');

    [, $editor] = editor_http('GET', $base . $path);

    if (!preg_match('/name="_token" value="([^"]+)"/', $editor, $matches)) {
        throw new RuntimeException('editor page did not contain a CSRF token');
    }

    return $matches[1];
}

/**
 * Insert an image media row for the editor's picker.
 */
function editor_seed_image(array $overrides = []): int
{
    $now      = time();
    $basePath = (string) ($overrides['base_path'] ?? '2026/12/' . bin2hex(random_bytes(4)));
    $row      = array_merge([
        'original_name' => 'editor-photo.jpg',
        'base_path'     => $basePath,
        'mime_type'     => 'image/jpeg',
        'original_size' => 12345,
        'width'         => 640,
        'height'        => 480,
        'sizes_json'    => '{}',
        'formats_json'  => json_encode(['webp' => ["{$basePath}/photo-640.webp"]]),
        'lqip_base64'   => null,
        'alt_text'      => 'Shared editor alt',
        'description'   => null,
        'created_at'    => $now,
        'updated_at'    => $now,
    ], $overrides);

    db()->prepare("
        INSERT INTO media (original_name, base_path, mime_type, original_size, width, height,
                           sizes_json, formats_json, lqip_base64, alt_text, description,
                           created_at, updated_at)
        VALUES (:original_name, :base_path, :mime_type, :original_size, :width, :height,
                :sizes_json, :formats_json, :lqip_base64, :alt_text, :description,
                :created_at, :updated_at)
    ")->execute($row);

    return (int) db()->lastInsertId();
}

/**
 * The media list embedded in an editor page.
 *
 * @return list<array<string, mixed>>
 */
function editor_media_images(string $page): array
{
    if (!preg_match('/window\.mediaImages = (\[.*?\]);\s*\nwindow\.csrfToken/s', $page, $matches)) {
        throw new RuntimeException('editor page did not expose window.mediaImages');
    }

    $images = json_decode($matches[1], true);

    if (!is_array($images)) {
        throw new RuntimeException('window.mediaImages was not valid JSON');
    }

    return $images;
}

/**
 * The items in a content-link search response.
 *
 * @return list<array<string, mixed>>
 */
function editor_link_items(string $body): array
{
    $data = json_decode($body, true);

    if (!is_array($data) || !is_array($data['items'] ?? null)) {
        throw new RuntimeException('the content link endpoint did not return items');
    }

    return $data['items'];
}

/**
 * @param list<array<string, mixed>> $items
 * @return array<string, mixed>|null
 */
function editor_link_item(array $items, int $id): ?array
{
    foreach ($items as $item) {
        if ((int) ($item['id'] ?? 0) === $id) {
            return $item;
        }
    }

    return null;
}

if (!editor_http_ready($base)) {
    proc_terminate($server);
    echo "FAIL editor HTTP suite — server never became ready\n";
    exit(1);
}

t('the preview endpoint refuses anonymous and unauthorized requests', function () use ($base) {
    [$anonymous] = editor_http('POST', $base . '/admin/content/preview', false, [
        'id'   => '2',
        'type' => 'page',
    ]);
    assert_eq(302, $anonymous, 'an anonymous request is sent to login');

    // The demo pages are unattributed, and unattributed content is editable by
    // every author. Attribute one so the ownership check is exercised.
    db()->prepare('UPDATE content SET created_by = 1 WHERE id = 2')->execute();

    editor_http_login($base, 'author', 'author');

    [$csrf] = editor_http('POST', $base . '/admin/content/preview', true, [
        'id'   => '2',
        'type' => 'page',
    ], ['X-Requested-With: XMLHttpRequest']);
    assert_eq(419, $csrf, 'the endpoint requires a CSRF token');

    $token = editor_http_token($base, 2, 'page');

    [$forbidden] = editor_http('POST', $base . '/admin/content/preview', true, [
        '_token' => $token,
        'id'     => '2',
        'type'   => 'page',
        'title'  => 'Nope',
        'slug'   => 'about',
        'status' => 'draft',
    ]);
    assert_eq(403, $forbidden, 'an author cannot preview content they cannot edit');
});

t('an assembled page previews the posted form without writing', function () use ($base) {
    editor_http_login($base);

    $before = content_row_state(2);
    $beforeActivity = (int) db()->query('SELECT COUNT(*) FROM activity_log')->fetchColumn();
    $beforeCache = count(test_cache_files());

    $token = editor_http_token($base, 2, 'page');

    [$status, $body, $headers] = editor_http('POST', $base . '/admin/content/preview', true, [
        '_token' => $token,
        'id'     => '2',
        'type'   => 'page',
        'title'  => 'Preview title marker',
        'slug'   => 'about',
        'status' => 'published',
        'components' => [
            '0' => [
                'type'  => 'hero-section',
                'props' => [
                    'title'    => 'Preview title marker',
                    'subtitle' => 'Preview subtitle marker',
                ],
            ],
        ],
    ], ['X-Requested-With: XMLHttpRequest']);

    assert_eq(200, $status, 'a valid preview renders');
    assert_contains('Preview title marker', $body);
    assert_contains('data-component-label="Hero Section"', $body);
    assert_contains("rel='canonical'", $body);
    assert_not_contains('/admin/content/preview', $body);
    assert_contains('no-store', $headers);
    assert_contains('noindex', $headers);

    assert_eq($before, content_row_state(2), 'preview does not change the content row');
    assert_eq($beforeActivity, (int) db()->query('SELECT COUNT(*) FROM activity_log')->fetchColumn(), 'preview does not log activity');
    assert_eq($beforeCache, count(test_cache_files()), 'preview does not write the page cache');
});

t('the preview reuses the editor page nonce for its inline component script', function () use ($base) {
    editor_http_login($base);

    $token = editor_http_token($base, 2, 'page');
    $nonce = base64_encode(random_bytes(16));

    [$status, $body, $headers] = editor_http('POST', $base . '/admin/content/preview', true, [
        '_token'    => $token,
        'csp_nonce' => $nonce,
        'id'        => '2',
        'type'      => 'page',
        'title'     => 'Preview nonce marker',
        'slug'      => 'about',
        'status'    => 'published',
        'components' => [
            '0' => [
                'type'  => 'sample-component',
                'props' => ['title' => 'Preview nonce marker'],
            ],
        ],
    ], ['X-Requested-With: XMLHttpRequest']);

    assert_eq(200, $status, 'the preview renders');
    assert_contains("'nonce-{$nonce}'", $headers, 'the preview response carries the editor nonce');
    assert_contains('<script nonce="' . $nonce . '">', $body, 'the inline component script uses the editor nonce');
    assert_contains('/* JS from component: sample-component */', $body, 'the script is the component JS');
});


t('a new page previews before it is saved', function () use ($base) {
    editor_http_login($base);

    $before = (int) db()->query('SELECT COUNT(*) FROM content')->fetchColumn();

    [, $editor] = editor_http('GET', $base . '/admin/content/edit?type=page');

    if (!preg_match('/name="_token" value="([^"]+)"/', $editor, $matches)) {
        throw new RuntimeException('new-page editor did not contain a CSRF token');
    }

    [$status, $body] = editor_http('POST', $base . '/admin/content/preview', true, [
        '_token' => $matches[1],
        'type'   => 'page',
        'title'  => 'New page preview marker',
        'slug'   => 'new-preview-page',
        'status' => 'draft',
        'components' => [
            '0' => [
                'type'  => 'hero-section',
                'props' => [
                    'title'    => 'New page preview marker',
                    'subtitle' => 'Still a draft',
                ],
            ],
        ],
    ], ['X-Requested-With: XMLHttpRequest']);

    assert_eq(200, $status, 'an unsaved page previews');
    assert_contains('New page preview marker', $body);
    assert_contains('data-component-label="Hero Section"', $body);
    assert_eq($before, (int) db()->query('SELECT COUNT(*) FROM content')->fetchColumn(), 'preview creates no row');
});

t('a blog post previews its rich-text body and taxonomy badges', function () use ($base) {
    editor_http_login($base);

    $post = load_content_by_slug('blog/welcome-to-our-blog');
    assert_true(is_array($post), 'the demo blog post exists');

    $terms = load_taxonomies_for_content('blog_post', (int) $post['id']);
    $category = $terms['category'][0] ?? null;
    $tag = $terms['tag'][0] ?? null;
    assert_true(is_array($category), 'the demo post has a category');
    assert_true(is_array($tag), 'the demo post has a tag');

    $before = content_row_state((int) $post['id']);
    $token = editor_http_token($base, (int) $post['id'], 'blog_post');

    [$status, $body] = editor_http('POST', $base . '/admin/content/preview', true, [
        '_token' => $token,
        'id'     => (string) $post['id'],
        'type'   => 'blog_post',
        'title'  => 'Blog preview marker',
        'slug'   => (string) $post['slug'],
        'status' => 'draft',
        'taxonomies' => [
            'category' => (string) $category['id'],
            'tag'      => [(string) $tag['id']],
        ],
        'components' => [
            '0' => [
                'type'  => 'quill-editor',
                'props' => ['content' => '<p>Blog body marker</p>'],
            ],
        ],
    ], ['X-Requested-With: XMLHttpRequest']);

    assert_eq(200, $status, 'a blog post previews');
    assert_contains('Blog preview marker', $body);
    assert_contains('Blog body marker', $body);
    assert_contains('data-component-label="Rich Text"', $body);
    assert_contains((string) $category['name'], $body);
    assert_contains((string) $tag['name'], $body);
    assert_eq($before, content_row_state((int) $post['id']), 'the blog row is unchanged');
});

t('a translation preview renders its draft in the selected locale without writing', function () use ($base) {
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
            'slug'         => 'preview-translation-base',
            'title'        => 'Preview translation base',
            'status'       => 'published',
            'published_at' => time() - 10,
            'body'         => [],
        ]);

        editor_http_login($base);
        $token = editor_http_token($base, $id, 'page', 'sv');

        $beforeRow        = content_row_state($id);
        $beforeTranslations = (int) db()->query("SELECT COUNT(*) FROM content_translations WHERE content_id = {$id}")->fetchColumn();
        $beforeActivity   = (int) db()->query('SELECT COUNT(*) FROM activity_log')->fetchColumn();
        $beforeCache      = count(test_cache_files());

        [$status, $body, $headers] = editor_http('POST', $base . '/admin/content/preview', true, [
            '_token'           => $token,
            'id'               => (string) $id,
            'type'             => 'page',
            'locale'           => 'sv',
            'title'            => 'Preview translation SV',
            'slug'             => 'preview-translation-sv',
            'status'           => 'draft',
            'layout'           => 'landing',
            'parent_id'        => '1',
            'meta_description' => 'Preview translated description',
            'components'       => [[
                'type'     => 'hero-section',
                'props'    => ['title' => 'Preview translation SV', 'subtitle' => 'Draft preview'],
                'children' => [],
            ]],
        ], ['X-Requested-With: XMLHttpRequest']);

        assert_eq(200, $status, 'the translation preview renders');
        assert_contains("<html lang='sv'>", $body);
        assert_contains('Preview translation SV', $body);
        assert_contains("rel='canonical' href='" . $base . "/sv/preview-translation-sv'", $body);
        assert_contains("name='robots' content='index, follow'", $body, 'the shared published status is used');
        assert_contains('"inLanguage":"sv"', $body);
        assert_contains('no-store', $headers);
        assert_contains('noindex', $headers);

        assert_eq($beforeRow, content_row_state($id), 'preview does not change the base row');
        assert_eq(
            $beforeTranslations,
            (int) db()->query("SELECT COUNT(*) FROM content_translations WHERE content_id = {$id}")->fetchColumn(),
            'preview creates no translation row'
        );
        assert_eq($beforeActivity, (int) db()->query('SELECT COUNT(*) FROM activity_log')->fetchColumn(), 'preview logs nothing');
        assert_eq($beforeCache, count(test_cache_files()), 'preview writes no cache');

        [$invalidLocale] = editor_http('POST', $base . '/admin/content/preview', true, [
            '_token' => $token,
            'id'     => (string) $id,
            'type'   => 'page',
            'locale' => 'zz',
            'title'  => 'Unknown locale',
            'slug'   => 'unknown-locale',
        ], ['X-Requested-With: XMLHttpRequest']);
        assert_eq(400, $invalidLocale, 'an unknown locale is refused');

        [$newTranslation] = editor_http('POST', $base . '/admin/content/preview', true, [
            '_token' => $token,
            'type'   => 'page',
            'locale' => 'sv',
            'title'  => 'Unsaved translation',
            'slug'   => 'unsaved-translation',
        ], ['X-Requested-With: XMLHttpRequest']);
        assert_eq(400, $newTranslation, 'new content cannot be translated before it exists');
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

t('the editor exposes server-built media URLs and the locale alt text', function () use ($base) {
    $oldLocales = get_setting('locales');
    $oldLocale  = current_locale();
    $mediaId    = 0;

    set_setting('locales', [
        ['code' => 'en', 'label' => 'English'],
        ['code' => 'sv', 'label' => 'Svenska'],
    ]);
    locale_set_current('en');

    try {
        $post = load_content_by_slug('blog/welcome-to-our-blog');
        assert_true(is_array($post), 'the demo blog post exists');

        $mediaId = editor_seed_image([
            'alt_text' => 'Shared alt',
            'width'    => 640,
            'height'   => 480,
        ]);

        db()->prepare("
            INSERT INTO media_translations (media_id, locale, alt_text, description, created_at, updated_at)
            VALUES (:media_id, 'sv', :alt, NULL, :now, :now)
        ")->execute(['media_id' => $mediaId, 'alt' => 'Svensk alt', 'now' => time()]);

        editor_http_login($base);

        [, $defaultPage] = editor_http(
            'GET',
            $base . '/admin/content/edit?id=' . (int) $post['id'] . '&type=blog_post'
        );

        assert_true(
            (bool) preg_match('/<script nonce="[^"]+">\s*window\.availableComponents/', $defaultPage),
            'the editor data ships in a nonced script'
        );

        $images = editor_media_images($defaultPage);
        $found  = null;

        foreach ($images as $image) {
            if ((int) ($image['id'] ?? 0) === $mediaId) {
                $found = $image;
                break;
            }
        }

        assert_true(is_array($found), 'the image appears in the picker data');
        assert_eq(media_url($mediaId), $found['url'], 'the server builds the public URL');
        assert_eq('Shared alt', $found['alt'], 'the default locale uses the shared alt');
        assert_eq(640, $found['width']);
        assert_eq(480, $found['height']);

        [, $swedishPage] = editor_http(
            'GET',
            $base . '/admin/content/edit?id=' . (int) $post['id'] . '&type=blog_post&locale=sv'
        );

        $swedish = null;

        foreach (editor_media_images($swedishPage) as $image) {
            if ((int) ($image['id'] ?? 0) === $mediaId) {
                $swedish = $image;
                break;
            }
        }

        assert_true(is_array($swedish), 'the image is in the translated editor data');
        assert_eq('Svensk alt', $swedish['alt'], 'the current locale alt overrides the shared one');
    } finally {
        if ($mediaId > 0) {
            db()->prepare('DELETE FROM media_translations WHERE media_id = ?')->execute([$mediaId]);
            db()->prepare('DELETE FROM media WHERE id = ?')->execute([$mediaId]);
        }

        if ($oldLocales === null) {
            db()->prepare("DELETE FROM settings WHERE `key` = 'locales'")->execute();
        } else {
            set_setting('locales', $oldLocales);
        }

        locale_set_current($oldLocale);
    }
});

t('a saved rich-text image renders and counts as media usage', function () use ($base) {
    editor_http_login($base);

    $mediaId   = 0;
    $contentId = 0;

    try {
        $mediaId = editor_seed_image(['alt_text' => 'In-text alt']);

        $contentId = seed_content([
            'type'  => 'blog_post',
            'slug'  => 'rich-text-image',
            'title' => 'Rich text image',
            'status' => 'draft',
            'body'  => [[
                'type'     => 'quill-editor',
                'props'    => ['content' => '<p>Before image</p>'],
                'children' => [],
            ]],
        ]);

        $imageHtml = '<img src="' . media_url($mediaId) . '" alt="In-text alt" width="640" height="480">';
        $token     = editor_http_token($base, $contentId, 'blog_post');

        [$status] = editor_http('POST', $base . '/admin/content/save', true, [
            '_token'       => $token,
            'id'           => $contentId,
            'type'         => 'blog_post',
            'title'        => 'Rich text image',
            'slug'         => 'rich-text-image',
            'status'       => 'published',
            'published_at' => time() - 10,
            'components'   => [
                0 => [
                    'type'  => 'quill-editor',
                    'props' => ['content' => '<p>Before image</p>' . $imageHtml],
                ],
            ],
        ]);

        assert_eq(302, $status, 'the editor save redirects');

        $stored = load_content_by_id($contentId);
        assert_true(is_array($stored), 'the post is stored');
        assert_contains($imageHtml, (string) ($stored['body'][0]['props']['content'] ?? ''), 'the image HTML is kept');

        [$pageStatus, $page] = editor_http('GET', $base . '/blog/rich-text-image/', false);

        assert_eq(200, $pageStatus);
        assert_contains($imageHtml, $page, 'the public page renders the inserted image');

        $usedBy = media_usage_map()[$mediaId] ?? [];
        assert_true(
            in_array('Blog Post “Rich text image”', $usedBy, true),
            'the inserted image counts as media usage'
        );
    } finally {
        if ($contentId > 0) {
            delete_content_versions($contentId);
            db()->prepare('DELETE FROM content WHERE id = ?')->execute([$contentId]);
        }

        if ($mediaId > 0) {
            db()->prepare('DELETE FROM media_translations WHERE media_id = ?')->execute([$mediaId]);
            db()->prepare('DELETE FROM media WHERE id = ?')->execute([$mediaId]);
        }
    }
});

t('the content link search returns localized URLs', function () use ($base) {
    $oldLocales = get_setting('locales');
    $oldLocale  = current_locale();
    $targetId   = 0;
    $fallbackId = 0;

    set_setting('locales', [
        ['code' => 'en', 'label' => 'English'],
        ['code' => 'sv', 'label' => 'Svenska'],
    ]);
    locale_set_current('en');

    try {
        $now = time();

        $targetId = seed_content([
            'slug'         => 'link-target',
            'title'        => 'Link target',
            'status'       => 'published',
            'published_at' => $now - 30,
        ]);
        seed_content_translation($targetId, 'sv', [
            'title' => 'Länkmål',
            'slug'  => 'lankmal',
            'meta'  => [],
            'body'  => [],
        ]);

        $fallbackId = seed_content([
            'slug'         => 'link-fallback',
            'title'        => 'Fallback page',
            'status'       => 'published',
            'published_at' => $now - 20,
        ]);

        editor_http_login($base);

        [, $editor] = editor_http(
            'GET',
            $base . '/admin/content/edit?id=' . $targetId . '&type=page&locale=sv'
        );

        assert_contains('id="content-link-modal"', $editor, 'the editor includes the link dialog');
        assert_contains('data-search-url="' . url('admin/content/link-search') . '"', $editor);
        assert_contains('data-locale="sv"', $editor, 'the dialog knows the editor locale');

        [$status, $body, $headers] = editor_http(
            'GET',
            $base . '/admin/content/link-search?' . http_build_query(['locale' => 'sv'])
        );

        assert_eq(200, $status);
        assert_contains('application/json', $headers);

        $items    = editor_link_items($body);
        $target   = editor_link_item($items, $targetId);
        $fallback = editor_link_item($items, $fallbackId);

        assert_true(is_array($target), 'the translated item is listed');
        assert_eq('Länkmål', $target['title']);
        assert_eq('Page', $target['type_label']);
        assert_eq('/sv/lankmal/', $target['url'], 'the translated slug is used');
        assert_true(content_link_resolves($target['url']), 'the inserted URL resolves');

        assert_true(is_array($fallback), 'the untranslated item is listed too');
        assert_eq('Fallback page', $fallback['title']);
        assert_eq('/sv/link-fallback/', $fallback['url'], 'a fallback uses the base slug under the locale');
        assert_true(content_link_resolves($fallback['url']), 'the fallback URL resolves');

        foreach ($items as $item) {
            assert_true(str_starts_with((string) $item['url'], '/'), 'content links stay internal');
        }

        [$status, $body] = editor_http(
            'GET',
            $base . '/admin/content/link-search?' . http_build_query(['locale' => 'sv', 'q' => 'Länk'])
        );

        assert_eq(200, $status);

        $ids = array_map(static fn(array $item): int => (int) $item['id'], editor_link_items($body));

        assert_true(in_array($targetId, $ids, true), 'search finds the translated title');
        assert_false(in_array($fallbackId, $ids, true), 'search excludes non-matching items');

        [$anonymous] = editor_http('GET', $base . '/admin/content/link-search?locale=en', false);
        assert_eq(302, $anonymous, 'the search endpoint requires a session');

        [$invalid] = editor_http('GET', $base . '/admin/content/link-search?locale=zz', true);
        assert_eq(400, $invalid, 'an unknown locale is refused');

        [$status, $body] = editor_http(
            'GET',
            $base . '/admin/content/link-search?' . http_build_query([
                'locale' => 'en',
                'url'    => 'https://evil.example/',
            ])
        );

        assert_eq(200, $status);
        assert_not_contains('evil.example', $body, 'the endpoint only returns content URLs');
    } finally {
        foreach ([$targetId, $fallbackId] as $id) {
            if ($id > 0) {
                db()->prepare('DELETE FROM content_translations WHERE content_id = ?')->execute([$id]);
                db()->prepare('DELETE FROM content WHERE id = ?')->execute([$id]);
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

t('the content link search respects author ownership', function () use ($base) {
    $adminId  = (int) db()->query("SELECT id FROM users WHERE username = 'admin'")->fetchColumn();
    $authorId = (int) db()->query("SELECT id FROM users WHERE username = 'author'")->fetchColumn();
    $ids      = [0, 0, 0];

    try {
        $ids[0] = seed_content([
            'slug'  => 'link-admin-owned',
            'title' => 'Admin owned target',
        ]);
        db()->prepare('UPDATE content SET created_by = ? WHERE id = ?')->execute([$adminId, $ids[0]]);

        $ids[1] = seed_content([
            'slug'  => 'link-author-owned',
            'title' => 'Author owned target',
        ]);
        db()->prepare('UPDATE content SET created_by = ? WHERE id = ?')->execute([$authorId, $ids[1]]);

        $ids[2] = seed_content([
            'slug'  => 'link-unowned',
            'title' => 'Unowned target',
        ]);

        editor_http_login($base, 'author', 'author');

        [$status, $body] = editor_http(
            'GET',
            $base . '/admin/content/link-search?' . http_build_query(['locale' => 'en', 'q' => 'target'])
        );

        assert_eq(200, $status);

        $found = array_map(static fn(array $item): int => (int) $item['id'], editor_link_items($body));

        assert_true(in_array($ids[1], $found, true), 'the author sees their own content');
        assert_true(in_array($ids[2], $found, true), 'unattributed content stays reachable');
        assert_false(in_array($ids[0], $found, true), 'another user\'s content stays hidden');
    } finally {
        foreach ($ids as $id) {
            if ($id > 0) {
                db()->prepare('DELETE FROM content WHERE id = ?')->execute([$id]);
            }
        }

        editor_http_login($base);
    }
});

/**
 * The fields a preview must not touch.
 */
function content_row_state(int $id): array
{
    $stmt = db()->prepare('SELECT updated_at, slug, title, status, body FROM content WHERE id = :id');
    $stmt->execute(['id' => $id]);

    return $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
}

proc_terminate($server);
proc_close($server);

exit(test_summary());
