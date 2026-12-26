<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| HTTP behaviour (end-to-end through index.php)
|--------------------------------------------------------------------------
|
| Runs the real request path against PHP's built-in server so routing,
| sessions, CSRF enforcement and the cache are exercised together.
|
| To avoid an endless chain of servers, this file re-executes itself in a
| child process with CMS_TEST_HTTP=1 and only that child starts a server.
|
*/

if (getenv('CMS_TEST_HTTP') !== '1') {
    $child = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__);

    $output = [];
    $exitCode = 0;
    exec('CMS_TEST_HTTP=1 ' . $child . ' 2>&1', $output, $exitCode);

    echo implode("\n", $output), "\n";
    exit($exitCode);
}

require __DIR__ . '/bootstrap.php';

if (!extension_loaded('curl')) {
    echo "FAIL HTTP suite — the curl extension is required\n";
    exit(1);
}

$port = 8123 + random_int(0, 400);
$base = "http://127.0.0.1:{$port}";
$cookieJar = test_tmp_root() . '/cookies.txt';

// Seed before the server opens the database.
test_fresh_database();

// The seeded 'demo' account is an administrator (users.role defaults to
// 'admin'), and test_fresh_database() just restored the pristine seed.

// Start from a cold cache: earlier suites may have left cached pages behind.
test_clear_cache_files();

$server = proc_open(
    [PHP_BINARY, '-S', "127.0.0.1:{$port}", __DIR__ . '/router.php'],
    [0 => ['pipe', 'r'], 1 => ['file', test_tmp_root() . '/http-server.log', 'a'], 2 => ['file', test_tmp_root() . '/http-server.log', 'a']],
    $pipes,
    CMS_PATH,
    ['CMS_CONFIG_FILE' => CMS_PATH . '/tests/config.server.php'] + $_ENV
);

if (!is_resource($server)) {
    echo "FAIL HTTP suite — could not start the test server\n";
    exit(1);
}

/**
 * Wait for the server to accept connections.
 */
function http_ready(string $base): bool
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
function http(string $method, string $url, bool $useCookies = true, array $post = []): array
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

    if ($post) {
        // A CURLFile means a multipart upload: curl builds the body from the
        // array itself, so the values must not be query-encoded first.
        $multipart = false;

        foreach ($post as $value) {
            if ($value instanceof CURLFile) {
                $multipart = true;
                break;
            }
        }

        curl_setopt($ch, CURLOPT_POSTFIELDS, $multipart ? $post : http_build_query($post));
    }

    $response = curl_exec($ch);
    $headerSize = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    $status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $error = curl_error($ch);
    curl_close($ch);

    if ($response === false) {
        throw new RuntimeException("request failed: {$error}");
    }

    return [$status, substr($response, $headerSize), substr($response, 0, $headerSize)];
}

function http_login(string $base, string $username = 'admin', string $password = 'admin'): void
{
    global $cookieJar;

    file_put_contents($cookieJar, '');

    [, $loginPage] = http('GET', $base . '/admin/login');

    if (!preg_match('/name="_token" value="([^"]+)"/', $loginPage, $matches)) {
        throw new RuntimeException('login page did not contain a CSRF token');
    }

    [$status] = http('POST', $base . '/admin/login', true, [
        'username' => $username,
        'password' => $password,
        '_token'   => $matches[1],
    ]);

    if ($status !== 302) {
        throw new RuntimeException("login failed with status {$status}");
    }
}

/**
 * The preview token issued at login, read from the cookie jar.
 *
 * The application exposes it as a cookie precisely so it is inspectable
 * outside the session file.
 */
function http_preview_token(): string
{
    global $cookieJar;

    $jar = (string) file_get_contents($cookieJar);

    if (!preg_match('/cms_preview\s+([a-f0-9]{32})/', $jar, $matches)) {
        throw new RuntimeException('no preview cookie in the jar');
    }

    return $matches[1];
}

/**
 * Request a public path with a temporary anonymous cookie jar.
 *
 * The jar holds the consent cookie only, with no session. A null choice sends
 * no cookie at all.
 */
function http_with_consent(string $base, ?string $choice, string $path): array
{
    global $cookieJar;

    $original = $cookieJar;
    $jar = test_tmp_root() . '/consent-cookies-' . bin2hex(random_bytes(4)) . '.txt';
    $lines = "# Netscape HTTP Cookie File\n";

    if ($choice !== null) {
        $lines .= "127.0.0.1\tFALSE\t/\tFALSE\t0\t" . consent_cookie_name() . "\t{$choice}\n";
    }

    file_put_contents($jar, $lines);
    $cookieJar = $jar;

    try {
        return http('GET', $base . $path, true);
    } finally {
        $cookieJar = $original;
        @unlink($jar);
    }
}

function http_content_status(int $id): string
{
    $stmt = db()->prepare("SELECT status FROM content WHERE id = :id");
    $stmt->execute(['id' => $id]);

    return (string) $stmt->fetchColumn();
}

/**
 * Create a content row with a given status, for HTTP routing tests.
 */
function http_seed_content(string $slug, string $status, ?int $publishedAt = null): int
{
    return seed_content([
        'slug'         => $slug,
        'title'        => ucfirst(str_replace('-', ' ', $slug)),
        'status'       => $status,
        'published_at' => $publishedAt,
    ]);
}

if (!http_ready($base)) {
    proc_terminate($server);
    echo "FAIL HTTP suite — server never became ready\n";
    exit(1);
}

t('a public page renders', function () use ($base) {
    test_clear_cache_files();

    [$status, $body] = http('GET', $base . '/');

    assert_eq(200, $status);
    assert_contains('<html', $body);
});

t('every layout the theme ships is reachable on the front end', function () use ($base) {
    // One seeded URL per layout file. The archive layouts come from the demo's
    // taxonomy terms; search has its own route and is never a page.
    $paths = [
        '/'                          => 'default',
        '/blog/welcome-to-our-blog/' => 'blog',
        '/portfolio/project-one/'    => 'portfolio',
        '/privacy/'                  => 'policy',
        '/landing/'                  => 'landing',
        '/category/news/'            => 'blog-archive',
        '/tag/web-design/'           => 'taxonomy',
        '/search?q=launch'           => 'search',
    ];

    foreach ($paths as $path => $layout) {
        [$status, $body] = http('GET', $base . $path, false);

        assert_eq(200, $status, "{$layout} renders at {$path}");
        assert_contains('<html', $body, "{$layout} returned a page");
    }

    // The two archive layouts share their body markup, so they are told apart
    // by the class the blog one adds to its main landmark. The layout now comes
    // from the taxonomy, not the content type.
    [, $blogArchive] = http('GET', $base . '/category/news/', false);
    assert_contains('blog-archive-page', $blogArchive, 'the blog archive layout renders the term');
    assert_contains('<h1>News</h1>', $blogArchive, 'as the page heading');

    [, $archive] = http('GET', $base . '/tag/web-design/', false);
    assert_contains('Type: Tag', $archive, 'so does the generic archive layout');
    assert_not_contains('blog-archive-page', $archive, 'which is not the blog one');

    // The landing layout deliberately leaves the site chrome out.
    [$status, $home]      = http('GET', $base . '/', false);
    [$status, $landing]   = http('GET', $base . '/landing/', false);

    assert_eq(200, $status);
    assert_contains('navbar', $home, 'a normal page carries the header');
    assert_not_contains('navbar', $landing, 'a landing page does not');
});

t('every page has one h1 and a skip link through to the main content', function () use ($base) {
    // Covers one URL per layout plus the pages that combine several sections,
    // which is where a second <h1> used to appear.
    $paths = [
        '/', '/about/', '/services/', '/pricing/', '/faq/', '/blog/',
        '/portfolio/', '/privacy/', '/contact/', '/landing/',
        '/blog/welcome-to-our-blog/', '/portfolio/project-one/',
        '/category/news/', '/category/design/', '/search?q=launch',
    ];

    foreach ($paths as $path) {
        [$status, $body] = http('GET', $base . $path, false);

        assert_eq(200, $status, "{$path} renders");
        assert_eq(1, substr_count($body, '<h1'), "{$path} has exactly one h1");
        assert_contains('class="skip-link" href="#main-content"', $body, "{$path} offers a skip link");
        assert_contains('<main id="main-content"', $body, "{$path} marks the skip target");

        assert_true(
            strpos($body, 'class="skip-link"') < strpos($body, '<main id="main-content"'),
            "{$path} puts the skip link before the main landmark"
        );
    }

    // The synthesised 404 renders through the same layouts.
    [$status, $missing] = http('GET', $base . '/definitely-not-a-page/', false);

    assert_eq(404, $status);
    assert_eq(1, substr_count($missing, '<h1'), 'the 404 page has exactly one h1');
});

t('the navigation marks the current page and its section', function () use ($base) {
    // Markup, not script: a visitor without JavaScript sees the same thing.
    [$status, $about] = http('GET', $base . '/about/', false);

    assert_eq(200, $status);
    assert_true(
        (bool) preg_match('/<a class="nav-link active"[^>]*>\s*About\s*</s', $about),
        'the current page is the active link'
    );
    assert_eq(1, preg_match_all('/<a\b[^>]*\baria-current="page"/i', $about), 'exactly one link is the current page');
    assert_not_contains('link.style.fontWeight', $about, 'the old inline-style script is gone');

    // The blog post marks itself and the section it sits in.
    [$status, $post] = http('GET', $base . '/blog/welcome-to-our-blog/', false);

    assert_eq(200, $status);
    assert_eq(1, preg_match_all('/<a\b[^>]*\baria-current="page"/i', $post), 'the post is the current page');
    assert_true(
        (bool) preg_match('/<a class="nav-link active dropdown-toggle"/', $post),
        'and Blog, the section it belongs to, is active'
    );

    // The footer carries the same state.
    [$status, $privacy] = http('GET', $base . '/privacy/', false);

    assert_eq(200, $status);
    assert_contains('class="link-light small active"', $privacy, 'the footer marks its own page too');
});

t('a hidden item leaves the menu and stays in the editor', function () use ($base) {
    $menu     = get_menu('main');
    $original = $menu['items'];

    $withHidden = static function (bool $hidden) use ($original): array {
        return array_merge($original, [[
            'type'     => 'page',
            'label'    => 'Parked Link',
            'slug'     => 'pricing',
            'hidden'   => $hidden,
            'children' => [],
        ]]);
    };

    save_menu(['label' => $menu['label'], 'slug' => 'main', 'items' => $withHidden(true)]);

    [, $page] = http('GET', $base . '/', false);
    assert_not_contains('Parked Link', $page, 'a hidden item is not rendered');

    // The editor keeps it, so a parked branch is still editable.
    http_login($base);
    [, $editor] = http('GET', $base . '/admin/menu/edit?menu=main', true);
    assert_contains('Parked Link', $editor, 'the editor still shows it');

    // Unhide, and it is back on the site.
    save_menu(['label' => $menu['label'], 'slug' => 'main', 'items' => $withHidden(false)]);
    [, $page] = http('GET', $base . '/', false);
    assert_contains('Parked Link', $page, 'unhiding brings it back');

    // Leave the demo menu exactly as it was found.
    save_menu(['label' => $menu['label'], 'slug' => 'main', 'items' => $original]);
});

t('the manifest is served and the pages link to it', function () use ($base) {
    [$status, $body, $headers] = http('GET', $base . '/site.webmanifest');

    assert_eq(200, $status, 'the manifest is served');
    assert_contains('application/manifest+json', $headers, 'with the manifest content type');

    $manifest = json_decode($body, true);

    assert_true(is_array($manifest), 'and it parses as JSON');
    assert_true(!empty($manifest['name']), 'it names the site');
    assert_eq('/', $manifest['start_url']);
    assert_eq('standalone', $manifest['display']);
    assert_true(!empty($manifest['icons']), 'and lists icons');

    // The icons it points at have to be reachable.
    foreach ($manifest['icons'] as $icon) {
        $path = parse_url($icon['src'], PHP_URL_PATH) ?: '';
        [$iconStatus] = http('GET', $base . $path);
        assert_eq(200, $iconStatus, 'icon ' . $path . ' loads');
    }

    // A rendered page and a post both link to it, and only a post has times.
    [, $page] = http('GET', $base . '/about');
    assert_contains("rel='manifest'", $page, 'the page links the manifest');
    assert_contains("rel='apple-touch-icon'", $page, 'and the apple icon');
    assert_contains("name='theme-color'", $page, 'and the browser colour');
    assert_not_contains('article:published_time', $page, 'a page has no publication time');

    [, $post] = http('GET', $base . '/blog/welcome-to-our-blog');
    assert_contains("property='article:published_time'", $post, 'a post says when it was published');
    assert_contains("property='article:section'", $post, 'and which section it is in');

    // Virtual documents never belong in the sitemap.
    [, $sitemap] = http('GET', $base . '/sitemap.xml');
    assert_not_contains('site.webmanifest', $sitemap, 'the manifest is not in the sitemap');
    assert_not_contains('robots.txt', $sitemap, 'nor is robots.txt');
});

t('categories and tags delete in bulk from their lists', function () use ($base) {
    http_login($base);

    $pdo = db();

    // Terms of this test's own, so the assertion does not depend on what the
    // package tests before it left in the table.
    $make = static function (string $kind, string $slug) use ($pdo): int {
        $pdo->prepare("
            INSERT INTO taxonomy (taxonomy_type, content_type, name, slug, created_at, updated_at)
            VALUES (:kind, 'blog_post', :name, :slug, :now, :now)
        ")->execute(['kind' => $kind, 'name' => ucfirst(str_replace('-', ' ', $slug)), 'slug' => $slug, 'now' => time()]);

        return (int) $pdo->lastInsertId();
    };

    $exists = static fn(int $id): bool => (bool) db()->query("SELECT COUNT(*) FROM taxonomy WHERE id = {$id}")->fetchColumn();

    $first  = $make('category', 'bulk-http-one');
    $second = $make('category', 'bulk-http-two');
    $tag    = $make('tag', 'bulk-http-tag');

    // The list offers the toolbar and a checkbox per row.
    [$status, $page] = http('GET', $base . '/admin/category', true);

    assert_eq(200, $status);
    assert_contains('id="bulk-form"', $page, 'the bulk toolbar is on the page');
    assert_contains('class="bulk-row" name="ids[]"', $page, 'every row offers a checkbox');
    assert_contains('form="bulk-form"', $page, 'which joins the toolbar form');

    // The unified page is the same list; the legacy URL is routed to it.
    [$status, $canonical] = http('GET', $base . '/admin/taxonomy?type=category', true);
    assert_eq(200, $status, 'the taxonomy page opens');
    assert_contains('Bulk http one', $canonical, 'and lists the same terms the legacy URL does');
    assert_contains('id="taxonomy-type-select"', $canonical, 'with a taxonomy switcher by the Add button');
    assert_contains('Used by', $canonical, 'and an indicator of the content types it serves');

    $token = http_csrf_token($base, '/admin/category');

    [$status] = http('GET', $base . '/admin/category/bulk', true);
    assert_eq(405, $status, 'the endpoint only answers POST');

    [$status] = http('POST', $base . '/admin/category/bulk', true, ['_token' => $token]);
    assert_eq(302, $status);
    assert_true($exists($first) && $exists($second), 'an empty selection deletes nothing');

    // Two categories go; an id that does not resolve is skipped, not fatal.
    [$status] = http('POST', $base . '/admin/category/bulk', true, [
        '_token' => $token,
        'ids'    => [$first, $second, 999999],
    ]);

    assert_eq(302, $status);
    assert_false($exists($first), 'the first category is gone');
    assert_false($exists($second), 'and the second');
    assert_true($exists($tag), 'the tag was not touched by the category endpoint');

    [, $page] = http('GET', $base . '/admin/category', true);
    $text = html_entity_decode($page, ENT_QUOTES);
    assert_contains('2 item(s) removed', $text, 'the toast reports how many went');
    assert_contains('1 skipped', $text, 'and what was skipped');

    // The single-row button still goes through the same delete.
    $row = $make('category', 'bulk-http-row');

    [$status] = http('POST', $base . '/admin/category/remove', true, [
        '_token' => $token,
        'id'     => $row,
    ]);

    assert_eq(302, $status);
    assert_false($exists($row), 'the row button deletes its own term');

    [, $page] = http('GET', $base . '/admin/category', true);
    assert_contains('deleted', html_entity_decode($page, ENT_QUOTES), 'and reports it');

    // The tag endpoint takes its own kind, and only its own.
    [$status] = http('POST', $base . '/admin/tag/bulk', true, [
        '_token' => http_csrf_token($base, '/admin/tag'),
        'ids'    => [$tag],
    ]);

    assert_eq(302, $status);
    assert_false($exists($tag), 'the tag is gone');
});

t('the taxonomy bulk endpoint needs the capability', function () use ($base, $cookieJar) {
    db()->exec("
        INSERT INTO taxonomy (taxonomy_type, content_type, name, slug, created_at, updated_at)
        VALUES ('category', 'blog_post', 'Bulk Guard', 'bulk-guard', " . time() . ", " . time() . ")
    ");

    $id = (int) db()->lastInsertId();

    db()->prepare("
        INSERT OR IGNORE INTO users (username, email, password_hash, role, created_at)
        VALUES ('http-author-tax', 'http-author-tax@example.com', :hash, 'author', :now)
    ")->execute(['hash' => password_hash('author-tax-pass', PASSWORD_DEFAULT), 'now' => time()]);

    file_put_contents($cookieJar, '');

    [, $loginPage] = http('GET', $base . '/admin/login');
    preg_match('/name="_token" value="([^"]+)"/', $loginPage, $matches);

    http('POST', $base . '/admin/login', true, [
        'username' => 'http-author-tax',
        'password' => 'author-tax-pass',
        '_token'   => $matches[1],
    ]);

    [$status, $page] = http('GET', $base . '/admin/category', true);

    assert_true($status !== 200, 'an author cannot open the categories page at all');
    assert_not_contains('id="bulk-form"', $page, 'so the toolbar is not reachable');

    http('POST', $base . '/admin/category/bulk', true, [
        '_token' => $base ? http_csrf_token($base, '/admin/dashboard') : '',
        'ids'    => [$id],
    ]);

    assert_true(
        (bool) db()->query("SELECT COUNT(*) FROM taxonomy WHERE id = {$id}")->fetchColumn(),
        'and cannot delete through it either'
    );

    db()->prepare("DELETE FROM taxonomy WHERE id = :id")->execute(['id' => $id]);
});

t('every response carries the security baseline', function () use ($base) {
    foreach (['/' => 'front page', '/admin/login' => 'admin page'] as $path => $label) {
        [, , $headers] = http('GET', $base . $path, false);

        assert_contains('X-Content-Type-Options: nosniff', $headers, $label);
        assert_contains('X-Frame-Options: SAMEORIGIN', $headers, $label);
        assert_contains('Referrer-Policy: strict-origin-when-cross-origin', $headers, $label);
    }
});

t('admin responses carry a nonce CSP while public pages do not', function () use ($base) {
    [, , $loginHeaders] = http('GET', $base . '/admin/login', false);
    assert_contains("Content-Security-Policy: script-src 'self' 'nonce-", $loginHeaders, 'the login page carries the admin policy');

    http_login($base);

    [$status, $editor, $headers] = http('GET', $base . '/admin/content/edit?type=page&id=2');

    assert_eq(200, $status);
    assert_contains("script-src 'self' 'nonce-", $headers, 'the admin page has the script policy');
    assert_contains("object-src 'none'", $headers, 'plugins are refused');
    assert_contains("base-uri 'self'", $headers, 'the base URL is pinned');
    assert_contains("frame-ancestors 'self'", $headers, 'only the same origin may frame admin pages');

    assert_true(
        preg_match("/'nonce-([A-Za-z0-9+\\/=]+)'/", $headers, $matches) === 1,
        'the admin CSP carries a nonce'
    );
    $nonce = $matches[1];

    assert_contains('name="csp_nonce" value="' . $nonce . '"', $editor, 'the editor posts its nonce to the preview endpoint');
    assert_contains('<script nonce="' . $nonce . '">', $editor, 'inline admin scripts carry the header nonce');

    [, , $secondHeaders] = http('GET', $base . '/admin');
    assert_true(
        preg_match("/'nonce-([A-Za-z0-9+\\/=]+)'/", $secondHeaders, $second) === 1
            && $second[1] !== $nonce,
        'each admin response gets a fresh nonce'
    );

    [, $public, $publicHeaders] = http('GET', $base . '/', false);
    assert_contains('X-Content-Type-Options: nosniff', $publicHeaders, 'the baseline still applies to public pages');
    assert_not_contains('Content-Security-Policy', $publicHeaders, 'public pages do not get the admin CSP');
    assert_not_contains('<script nonce=', $public, 'public markup carries no nonce');
});

t('the security baseline survives a cache hit', function () use ($base) {
    test_clear_cache_files();

    http('GET', $base . '/about/', false);
    [, , $headers] = http('GET', $base . '/about/', false);

    assert_contains('X-Cache: HIT', $headers, 'precondition: the page is cached');
    assert_contains('X-Content-Type-Options: nosniff', $headers, 'the firebreak carries the headers');
});

t('consent gating serves the right cache variant and never leaks gated scripts', function () use ($base) {
    $keys = [
        'consent_header_scripts',
        'consent_footer_scripts',
        'consent_banner_text',
        'consent_accept_label',
        'consent_decline_label',
        'consent_policy_label',
        'consent_policy_url',
        'consent_bar_enabled',
    ];
    $old = [];

    foreach ($keys as $key) {
        $old[$key] = get_setting($key);
    }

    try {
        save_settings([
            'consent_header_scripts' => '<script id="cms-http-gated-head"></script>',
            'consent_footer_scripts' => '<script id="cms-http-gated-foot"></script>',
            'consent_banner_text'    => 'HTTP consent message',
            'consent_accept_label'   => 'Allow optional',
            'consent_decline_label'  => 'Deny optional',
            'consent_policy_label'   => 'Policy',
            'consent_policy_url'     => '/privacy/',
            'consent_bar_enabled'    => true,
        ]);
        test_clear_cache_files();

        [$status, $body, $headers] = http_with_consent($base, null, '/about/');
        assert_eq(200, $status);
        assert_contains('data-cms-consent-bar', $body, 'the bar is rendered without a choice');
        assert_contains('HTTP consent message', $body, 'the configured wording is rendered');
        assert_not_contains('cms-http-gated-head', $body, 'a visitor without a choice gets no gated script');
        assert_not_contains('cms-http-gated-foot', $body, 'a visitor without a choice gets no gated footer script');
        assert_true(is_file(cache_file_for('about')), 'the base cache variant is written');
        assert_false(is_file(cache_file_for('about', 'accepted')), 'no accepted variant exists yet');
        assert_not_contains('Set-Cookie', $headers, 'anonymous consent visits stay sessionless');

        [$status, $body, $headers] = http_with_consent($base, null, '/about/');
        assert_eq(200, $status);
        assert_contains('X-Cache: HIT', $headers, 'the unaccepted variant is a cache hit');
        assert_not_contains('cms-http-gated-head', $body);

        [$status, $body] = http_with_consent($base, 'accepted', '/about/');
        assert_eq(200, $status);
        assert_contains('cms-http-gated-head', $body, 'an accepted visitor gets the gated header script');
        assert_contains('cms-http-gated-foot', $body, 'an accepted visitor gets the gated footer script');
        assert_true(is_file(cache_file_for('about', 'accepted')), 'the accepted cache variant is written');
        assert_not_contains(
            'cms-http-gated-head',
            (string) file_get_contents(cache_file_for('about')),
            'the base cache still has no gated script'
        );

        [$status, $body, $headers] = http_with_consent($base, 'accepted', '/about/');
        assert_eq(200, $status);
        assert_contains('X-Cache: HIT', $headers, 'the accepted variant is a cache hit');
        assert_contains('cms-http-gated-head', $body);

        [$status, $body] = http_with_consent($base, 'declined', '/about/');
        assert_eq(200, $status);
        assert_not_contains('cms-http-gated-head', $body, 'a declined visitor gets no gated script');
        assert_not_contains('cms-http-gated-foot', $body, 'a declined visitor gets no gated footer script');
        assert_contains(
            'data-cms-consent-bar',
            $body,
            'the base variant carries the bar markup, suppressed by its script for a declined choice'
        );

        http_login($base);
        [$status, $admin] = http('GET', $base . '/admin/');
        assert_eq(200, $status);
        assert_not_contains('data-cms-consent-bar', $admin, 'admin pages do not carry the public consent bar');
        assert_not_contains('cms-http-gated-head', $admin, 'admin pages do not carry gated public scripts');

        save_settings(['consent_header_scripts' => '', 'consent_footer_scripts' => '']);
        test_clear_cache_files();

        [$status, $body] = http_with_consent($base, 'accepted', '/about/');
        assert_eq(200, $status);
        assert_not_contains('cms-http-gated-head', $body, 'no gated script is emitted when no gated code is configured');
        assert_not_contains('data-cms-consent-bar', $body, 'no bar is rendered when no gated code is configured');
        assert_true(is_file(cache_file_for('about')), 'the base cache is written without gated scripts');
        assert_false(
            is_file(cache_file_for('about', 'accepted')),
            'an accepted cookie does not create a cache variant without gated scripts'
        );
    } finally {
        foreach ($old as $key => $value) {
            if ($value === null) {
                db()->prepare('DELETE FROM settings WHERE `key` = :key')->execute(['key' => $key]);
            } else {
                set_setting($key, $value);
            }
        }

        load_settings(true);
        test_clear_cache_files();
        http_login($base);
    }
});

t('uploaded media is served nosniff', function () use ($base) {
    $file = STORAGE_PATH . '/media/header-check.txt';
    file_put_contents($file, 'plain text, not a sniffable image');

    [$status, , $headers] = http('GET', $base . '/media/header-check.txt', false);

    assert_eq(200, $status);
    assert_contains('X-Content-Type-Options: nosniff', $headers);

    @unlink($file);
});

t('the media delete confirmation names what uses the file', function () use ($base) {
    $now = time();

    $used = db()->prepare("
        INSERT INTO media (original_name, base_path, mime_type, original_size, width, height,
                           sizes_json, formats_json, lqip_base64, alt_text, description, created_at, updated_at)
        VALUES ('used-photo.jpg', '2026/03/usedhttp1', 'image/jpeg', 1024, 640, 400,
                '{}', '{}', NULL, 'alt', NULL, :now, :now)
    ");
    $used->execute(['now' => $now]);
    $usedId = (int) db()->lastInsertId();

    db()->prepare("
        INSERT INTO media (original_name, base_path, mime_type, original_size, width, height,
                           sizes_json, formats_json, lqip_base64, alt_text, description, created_at, updated_at)
        VALUES ('spare-photo.jpg', '2026/03/sparehttp', 'image/jpeg', 1024, 640, 400,
                '{}', '{}', NULL, 'alt', NULL, :now, :now)
    ")->execute(['now' => $now]);

    // One page points at the first file, so deleting it would break the page.
    db()->prepare("
        INSERT INTO content (type, title, slug, status, meta, body, created_at, updated_at)
        VALUES ('page', 'Uses The Photo', 'uses-the-photo', 'published', ?, '[]', :now, :now)
    ")->execute([json_encode(['thumbnail' => (string) $usedId]), 'now' => $now]);

    http_login($base);
    [$status, $page] = http('GET', $base . '/admin/media');
    assert_eq(200, $status);

    assert_contains(
        admin_trans('media_delete_confirm_used', [
            'name'  => 'used-photo.jpg',
            'count' => 1,
            'list'  => 'Page “Uses The Photo”',
        ]),
        $page,
        'the confirmation names the page that would break'
    );

    // A file nothing points at keeps the plain confirmation.
    assert_contains(
        admin_trans('media_delete_confirm', ['name' => 'spare-photo.jpg']),
        $page,
        'an unused file is not warned about'
    );
});

t('the media library pages in the database and keeps its filters', function () use ($base) {
    // 27 PNGs, one named in upper case: enough for a second page, and proof
    // that the extension filter is case-insensitive like the tabs are.
    $insert = db()->prepare("
        INSERT INTO media (original_name, base_path, mime_type, original_size, width, height,
                           sizes_json, formats_json, lqip_base64, alt_text, description, created_at, updated_at)
        VALUES (:name, :base, 'image/png', 100, 10, 10, '{}', '{}', NULL, '', NULL, :now, :now)
    ");

    for ($i = 1; $i <= 27; $i++) {
        $insert->execute([
            'name' => sprintf('page-check-%02d.%s', $i, $i === 27 ? 'PNG' : 'png'),
            'base' => '2026/03/pagechk' . sprintf('%02d', $i),
            'now'  => time() + $i,
        ]);
    }

    http_login($base);

    $rowCount = static fn(string $html): int => substr_count($html, 'data-media=');

    [$status, $first] = http('GET', $base . '/admin/media?type=png');
    assert_eq(200, $status);
    assert_eq(24, $rowCount($first), 'one page of rows, not the whole library');
    assert_contains('Page 1 of 2', $first, 'the pager names the page, not "Page 1 of 1s"');
    assert_contains('type=png', $first, 'the pager keeps the type filter');

    [$status, $second] = http('GET', $base . '/admin/media?type=png&page=2');
    assert_eq(200, $status);
    assert_eq(3, $rowCount($second), 'the rest of the filtered rows');
    assert_contains('Page 2 of 2', $second);
});

t('bulk media delete removes only the selected files', function () use ($base) {
    $now = time();

    $insert = db()->prepare("
        INSERT INTO media (original_name, base_path, mime_type, original_size, width, height,
                           sizes_json, formats_json, lqip_base64, alt_text, description, created_at, updated_at)
        VALUES (:name, :base, 'image/jpeg', 100, 10, 10, '{}', '{}', NULL, '', NULL, :now, :now)
    ");

    $ids = [];

    foreach (['bulk-a.jpg', 'bulk-b.jpg', 'bulk-c.jpg'] as $index => $name) {
        $basePath = '2026/03/bulkdel' . $index;
        @mkdir(STORAGE_PATH . '/media/' . $basePath, 0777, true);
        file_put_contents(STORAGE_PATH . '/media/' . $basePath . '/photo.jpg', 'x');

        $insert->execute(['name' => $name, 'base' => $basePath, 'now' => $now + $index]);
        $ids[$name] = (int) db()->lastInsertId();
    }

    // Release the read lock before the server writes to the same database.
    $insert->closeCursor();

    http_login($base);

    [$status, $page] = http('GET', $base . '/admin/media?q=bulk-');
    assert_eq(200, $status);
    assert_contains('id="bulk-form"', $page, 'the toolbar is there to act on a selection');
    assert_eq(3, substr_count($page, 'name="ids[]"'), 'one checkbox per row');

    $token = http_csrf_token($base, '/admin/media?q=bulk-');

    [$status] = http('POST', $base . '/admin/media/bulk', true, [
        'ids'    => [$ids['bulk-a.jpg'], $ids['bulk-b.jpg']],
        '_token' => $token,
    ]);
    assert_eq(302, $status);

    $remaining = db()->query("
        SELECT original_name FROM media WHERE original_name LIKE 'bulk-%' ORDER BY original_name
    ")->fetchAll(PDO::FETCH_COLUMN);

    assert_eq(['bulk-c.jpg'], $remaining, 'the unselected file is left alone');
    assert_false(is_dir(STORAGE_PATH . '/media/2026/03/bulkdel0'), 'a deleted folder is gone');
    assert_true(is_dir(STORAGE_PATH . '/media/2026/03/bulkdel2'), 'the untouched folder stays');

    // An empty selection is refused rather than treated as "everything".
    [$status] = http('POST', $base . '/admin/media/bulk', true, ['ids' => [], '_token' => $token]);
    assert_eq(302, $status);
    assert_eq(1, (int) db()->query("SELECT COUNT(*) FROM media WHERE original_name LIKE 'bulk-%'")->fetchColumn());

    // Leave the scratch media directory as it was found.
    media_delete($ids['bulk-c.jpg']);
});

t('the media inspector reads variant dimensions from the stored sizes', function () use ($base) {
    // Deliberately no file on disk: the numbers below can only come from the
    // row, so a return to probing the filesystem would fail this.
    db()->prepare("
        INSERT INTO media (original_name, base_path, mime_type, original_size, width, height,
                           sizes_json, formats_json, lqip_base64, alt_text, description, created_at, updated_at)
        VALUES ('sizes-check.png', '2026/03/sizeschk', 'image/png', 100, 900, 500, ?, ?, NULL, '', NULL, :now, :now)
    ")->execute([
        json_encode([640 => ['width' => 641, 'height' => 361]]),
        json_encode(['webp' => ['2026/03/sizeschk/sizes-check-640.webp']]),
        'now' => time(),
    ]);

    http_login($base);
    [$status, $page] = http('GET', $base . '/admin/media?q=sizes-check');
    assert_eq(200, $status);
    assert_contains('&quot;width&quot;:641', $page, 'the stored size is used rather than the files on disk');
});

t('the media editor saves a transform, clears the cache and resets on replace', function () use ($base) {
    $settings = load_settings();
    $keys = ['media_sizes', 'generate_webp', 'quality_webp', 'strip_metadata'];
    $old = [];

    foreach ($keys as $key) {
        $old[$key] = array_key_exists($key, $settings) ? $settings[$key] : null;
    }

    $first  = test_tmp_root() . '/media-edit-' . bin2hex(random_bytes(4)) . '.png';
    $second = test_tmp_root() . '/media-edit-' . bin2hex(random_bytes(4)) . '.png';
    $cache  = STORAGE_PATH . '/cache/media-edit-test-' . bin2hex(random_bytes(4)) . '.html';
    $mediaId = 0;

    try {
        save_settings([
            'media_sizes'    => [40, 80, 120],
            'generate_webp'  => false,
            'quality_webp'   => 80,
            'strip_metadata' => true,
        ]);

        $makeImage = static function (string $path, int $width, int $height): void {
            $image = new Imagick();
            $image->newImage($width, $height, '#336699', 'png');
            $image->setImageFormat('png');
            $image->writeImage($path);
            $image->clear();
            $image->destroy();
        };

        $makeImage($first, 200, 100);
        $makeImage($second, 80, 40);

        $nameA = 'media-edit-' . bin2hex(random_bytes(3)) . '.png';
        $nameB = 'media-edit-' . bin2hex(random_bytes(3)) . '.png';

        http_login($base);
        $token = http_csrf_token($base, '/admin/media');

        [$status] = http('POST', $base . '/admin/media/save', true, [
            '_token'      => $token,
            'alt_text'    => 'Before edit',
            'description' => 'Original description',
            'file'        => new CURLFile($first, 'image/png', $nameA),
        ]);

        assert_eq(302, $status, 'the image uploads');

        $find = db()->prepare('SELECT * FROM media WHERE original_name = ? ORDER BY id DESC LIMIT 1');
        $find->execute([$nameA]);
        $row = $find->fetch(PDO::FETCH_ASSOC);

        assert_true(is_array($row), 'the media row is created');
        $mediaId = (int) $row['id'];

        assert_true(!empty($row['source_path']), 'the upload keeps a source');
        $source = STORAGE_PATH . '/media/' . $row['source_path'];
        assert_true(is_file($source), 'the source file exists');
        assert_eq(md5_file($first), md5_file($source), 'the source is the untouched upload');
        assert_eq(null, $row['transform_json']);
        assert_eq(120, (int) $row['width'], 'the full-size variant is capped at the largest width');
        assert_true(!empty($row['lqip_base64']), 'the upload has a placeholder');

        [$status, $mediaPage] = http('GET', $base . '/admin/media?q=' . rawurlencode($nameA), true);
        assert_eq(200, $status);
        assert_contains('id="media-edit"', $mediaPage, 'the inspector carries the image editor');
        assert_contains('name="transform"', $mediaPage, 'the transform field is present');
        assert_contains('name="file"', $mediaPage, 'the replacement file field is present');

        $sourceHash = md5_file($source);
        $oldBase    = (string) $row['base_path'];
        $transform  = [
            'rotate' => 0,
            'flip_h' => false,
            'flip_v' => false,
            'crop'   => ['x' => 0.25, 'y' => 0.25, 'width' => 0.5, 'height' => 0.5],
            'focal'  => ['x' => 0.4, 'y' => 0.6],
        ];

        @mkdir(STORAGE_PATH . '/cache', 0777, true);
        file_put_contents($cache, 'cached page');

        $token = http_csrf_token($base, '/admin/media');
        [$status] = http('POST', $base . '/admin/media/save', true, [
            '_token'       => $token,
            'replace_id'   => $mediaId,
            'alt_text'     => 'After edit',
            'description'  => 'Updated description',
            'transform'    => json_encode($transform, JSON_THROW_ON_ERROR),
        ]);

        assert_eq(302, $status, 'the transform save redirects back');

        $find->execute([$nameA]);
        $row = $find->fetch(PDO::FETCH_ASSOC);

        assert_eq(100, (int) $row['width']);
        assert_eq(50, (int) $row['height']);
        assert_true(!empty($row['transform_json']), 'the transform is stored');
        assert_eq(['x' => 0.4, 'y' => 0.6], json_decode((string) $row['transform_json'], true)['focal'] ?? null);
        assert_eq('After edit', $row['alt_text'], 'alt text is saved with the edit');
        assert_eq('Updated description', $row['description'], 'so is the description');
        assert_eq($sourceHash, md5_file($source), 'the source is still untouched');
        assert_true(!empty($row['lqip_base64']), 'the edit regenerates the placeholder');
        assert_false(is_file($cache), 'saving an edit clears the page cache');

        $sizes = json_decode((string) $row['sizes_json'], true);
        assert_eq(['width' => 100, 'height' => 50], $sizes[100] ?? null, 'the new full-size dimensions are stored');
        assert_eq(['width' => 40, 'height' => 20], $sizes[40] ?? null, 'the smaller variants are regenerated');

        $token = http_csrf_token($base, '/admin/media');
        [$status] = http('POST', $base . '/admin/media/save', true, [
            '_token'       => $token,
            'replace_id'   => $mediaId,
            'alt_text'     => 'Replaced',
            'description'  => 'Replaced description',
            'transform'    => $row['transform_json'],
            'file'         => new CURLFile($second, 'image/png', $nameB),
        ]);

        assert_eq(302, $status, 'the replacement upload redirects back');

        $find->execute([$nameB]);
        $row = $find->fetch(PDO::FETCH_ASSOC);

        assert_true(is_array($row), 'the replaced row is found');
        assert_eq($mediaId, (int) $row['id'], 'the replacement keeps the media id');
        assert_eq(null, $row['transform_json'], 'replacing the file resets the transform');
        assert_eq(80, (int) $row['width']);
        assert_eq(40, (int) $row['height']);
        assert_true((string) $row['base_path'] !== $oldBase, 'the replacement gets a new folder');
        assert_false(is_dir(STORAGE_PATH . '/media/' . $oldBase), 'the old folder is removed');
        assert_true(is_file(STORAGE_PATH . '/media/' . $row['source_path']), 'the new source exists');
        assert_eq(
            md5_file($second),
            md5_file(STORAGE_PATH . '/media/' . $row['source_path']),
            'the new source is the replacement upload'
        );
        assert_eq('Replaced', $row['alt_text']);
    } finally {
        if ($mediaId > 0) {
            media_delete($mediaId);
        }

        foreach ($keys as $key) {
            if ($old[$key] === null) {
                db()->prepare('DELETE FROM settings WHERE `key` = :key')->execute(['key' => $key]);
            } else {
                set_setting($key, $old[$key]);
            }
        }

        load_settings(true);
        test_clear_cache_files();
        @unlink($first);
        @unlink($second);
        @unlink($cache);
    }
});

t('HSTS is sent only over HTTPS', function () {
    unset($_SERVER['HTTPS'], $_SERVER['HTTP_X_FORWARDED_PROTO']);
    assert_false(array_key_exists('Strict-Transport-Security', security_headers()), 'plain HTTP gets no HSTS');

    $_SERVER['HTTPS'] = 'on';
    assert_contains('max-age=', security_headers()['Strict-Transport-Security'] ?? '', 'HTTPS gets HSTS');
    unset($_SERVER['HTTPS']);

    // A proxy that terminates TLS forwards the original scheme.
    $_SERVER['HTTP_X_FORWARDED_PROTO'] = 'https';
    assert_true(array_key_exists('Strict-Transport-Security', security_headers()), 'a TLS-terminating proxy counts');
    unset($_SERVER['HTTP_X_FORWARDED_PROTO']);
});

t('an anonymous cached page is served without starting a session', function () use ($base) {
    test_clear_cache_files();

    // Warm the cache as a visitor, then request it again.
    http('GET', $base . '/about/', false);
    [$status, , $headers] = http('GET', $base . '/about/', false);

    assert_eq(200, $status);
    assert_contains('X-Cache: HIT', $headers, 'the second request is served from the cache');
    assert_not_contains('Set-Cookie', $headers, 'anonymous visitors stay sessionless');
});

t('a redirect answers with 301 and its target', function () use ($base) {
    test_clear_cache_files();

    redirect_save('old-location', 'about', 301);

    [$status, , $headers] = http('GET', $base . '/old-location/', false);

    assert_eq(301, $status, 'a permanent redirect is sent');
    assert_contains('Location: /about/', $headers, 'it points at the new path');

    $hits = (int) db()->query("SELECT hits FROM redirects WHERE from_path = 'old-location'")->fetchColumn();
    assert_eq(1, $hits, 'the hit is counted');

    $id = (int) db()->query("SELECT id FROM redirects WHERE from_path = 'old-location'")->fetchColumn();
    redirect_delete($id);
});

t('a redirect that would hide a live page is refused, and the page still serves', function () use ($base) {
    test_clear_cache_files();

    // The admin's own check, and the storage layer behind it.
    assert_true(
        in_array('shadows', array_column(redirect_conflicts('about', 'contact'), 'rule'), true),
        'the conflict is detected'
    );

    $refused = false;

    try {
        redirect_save('about', 'contact');
    } catch (RuntimeException $exception) {
        $refused = true;
    }

    assert_true($refused, 'and the save is refused');

    [$status, $page] = http('GET', $base . '/about/', false);

    assert_eq(200, $status, 'the page answers for itself');
    assert_not_contains('X-Cache: HIT', (string) $page, 'and is rendered, not redirected');
    assert_not_contains('Location: /contact/', (string) $page);
});

t('robots.txt is generated with an absolute sitemap line and custom rules', function () use ($base) {
    save_settings(['robots_extra' => "Disallow: /private/\r\nDisallow: /drafts/"]);

    [$status, $body, $headers] = http('GET', $base . '/robots.txt', false);

    assert_eq(200, $status);
    assert_contains('Content-Type: text/plain', $headers, 'served as plain text');
    assert_contains('User-agent: *', $body);
    assert_contains('Allow: /', $body);
    assert_contains('Sitemap: ' . $base . '/sitemap.xml', $body, 'the sitemap line is absolute');
    assert_contains("Disallow: /private/\nDisallow: /drafts/", $body, 'extra lines are appended, CRLF normalised');
    assert_not_contains('<html', $body, 'no page shell leaks in');
    assert_false(is_file(cache_file_for('/robots.txt')), 'robots.txt is never written to the HTML cache');

    // Clearing the setting takes the extra lines away again.
    save_settings(['robots_extra' => '']);

    [, $plain] = http('GET', $base . '/robots.txt', false);
    assert_not_contains('Disallow', $plain, 'the default body is unchanged');
});

t('a redirect cannot capture the robots.txt route', function () use ($base) {
    // The admin refuses reserved paths, and the route answers regardless.
    assert_true(redirect_is_reserved('robots.txt'), 'robots.txt is reserved');

    [$status, $body] = http('GET', $base . '/robots.txt', false);
    assert_eq(200, $status);
    assert_contains('User-agent: *', $body);
});

t('the analytics refresh ingests buffered views', function () use ($base) {
    db()->exec("DELETE FROM page_views");
    @unlink(analytics_buffer_path());
    @unlink(STORAGE_PATH . '/.analytics-ingest');

    // An anonymous visit buffers a view instead of writing it immediately.
    http('GET', $base . '/about/', false);
    assert_true(is_file(analytics_buffer_path()), 'a view is buffered');

    http_login($base);
    $token = http_csrf_token($base, '/admin/analytics');

    [$status] = http('POST', $base . '/admin/analytics', true, ['_token' => $token]);

    assert_eq(302, $status, 'the refresh redirects back with a toast');
    assert_true((int) db()->query("SELECT COUNT(*) FROM page_views")->fetchColumn() > 0, 'the buffer reached the database');

    db()->exec("DELETE FROM page_views");
    @unlink(analytics_buffer_path());
    @unlink(STORAGE_PATH . '/.analytics-ingest');
});

t('unknown admin pages require login', function () use ($base) {
    [$status] = http('GET', $base . '/admin/dashboard', false);
    assert_eq(302, $status, 'anonymous admin access must redirect');
});

t('admin POST without a token is refused', function () use ($base, $cookieJar) {
    file_put_contents($cookieJar, '');
    [$status, , $headers] = http('POST', $base . '/admin/dashboard', true, ['x' => 1]);

    assert_eq(302, $status, 'must not process the request');
    assert_contains('Location: ' . '/admin/dashboard', $headers, 'must bounce back with an error toast');
});

t('admin POST with a wrong token is refused', function () use ($base, $cookieJar) {
    file_put_contents($cookieJar, '');
    http('GET', $base . '/admin/login');
    [$status] = http('POST', $base . '/admin/dashboard', true, ['_token' => 'nope']);

    assert_eq(302, $status);
});

t('login works through the real router', function () use ($base) {
    http_login($base);
    [$status, $body] = http('GET', $base . '/admin/content');

    assert_eq(200, $status, 'authenticated request should render');
    assert_contains('Micro CMS', $body);
});

t('destructive endpoints reject GET', function () use ($base) {
    http_login($base);

    foreach (['/admin/content/remove?id=1&type=page', '/admin/menu/remove?menu=main'] as $path) {
        [$status] = http('GET', $base . $path);
        assert_eq(405, $status, "{$path} must be POST only");
    }
});

t('destructive endpoints reject a tokenless POST', function () use ($base) {
    http_login($base);

    [$status] = http('POST', $base . '/admin/content/remove', true, ['id' => 1, 'type' => 'page']);
    assert_eq(302, $status, 'must redirect without deleting');
});

t('destructive endpoints trash, restore and purge', function () use ($base, $cookieJar) {
    http_login($base);

    // Create throwaway content to remove.
    $pdo = db();
    $now = time();
    $pdo->prepare("
        INSERT INTO content (type, slug, title, status, body, created_at, updated_at, published_at)
        VALUES ('page', 'throwaway-page', 'Throwaway', 'published', '[]', :now, :now, :now)
    ")->execute(['now' => $now]);
    $id = (int) $pdo->lastInsertId();

    [, $page] = http('GET', $base . '/admin/content?type=page');

    if (!preg_match('/name="_token" value="([^"]+)"/', $page, $matches)) {
        throw new RuntimeException('no CSRF token found on the content list');
    }

    $token = $matches[1];

    // Delete is a move to the trash, not a purge.
    [$status] = http('POST', $base . '/admin/content/remove', true, [
        'id'     => $id,
        'type'   => 'page',
        '_token' => $token,
    ]);

    assert_eq(302, $status);

    $state = db()->prepare("SELECT deleted_at FROM content WHERE id = :id");
    $state->execute(['id' => $id]);
    assert_true($state->fetchColumn() !== null, 'the item is trashed, not deleted');
    // Release the read lock: the server writes to the same database next.
    $state->closeCursor();

    // Restore brings it back.
    [$status] = http('POST', $base . '/admin/content/restore', true, [
        'id'     => $id,
        'type'   => 'page',
        '_token' => $token,
    ]);

    assert_eq(302, $status);

    $state->execute(['id' => $id]);
    assert_eq(null, $state->fetchColumn() ?: null, 'restore clears deleted_at');
    $state->closeCursor();

    // Trash it again and purge it from the trash — the realistic flow, and the
    // one where remove.php has to load a row the admin list no longer shows.
    http('POST', $base . '/admin/content/remove', true, [
        'id'     => $id,
        'type'   => 'page',
        '_token' => $token,
    ]);

    // Purge removes the row for good.
    http('POST', $base . '/admin/content/remove', true, [
        'id'      => $id,
        'type'    => 'page',
        'purge'   => 1,
        '_token'  => $token,
    ]);

    $exists = db()->prepare("SELECT COUNT(*) FROM content WHERE id = :id");
    $exists->execute(['id' => $id]);
    assert_eq(0, (int) $exists->fetchColumn(), 'purge removes the row');
});

t('the content list links live items out and drafts to a preview', function () use ($base, $cookieJar) {
    http_login($base);

    $pdo = db();
    $now = time();

    // Unique slugs so each row can be picked out of the list by id.
    $insert = $pdo->prepare("
        INSERT INTO content (type, slug, title, status, body, created_at, updated_at, published_at)
        VALUES ('page', :slug, :title, :status, '[]', :now, :now, :published)
    ");

    $insert->execute(['slug' => 'list-live', 'title' => 'List Live', 'status' => 'published', 'now' => $now, 'published' => $now]);
    $liveId = (int) $pdo->lastInsertId();

    $insert->execute(['slug' => 'list-draft', 'title' => 'List Draft', 'status' => 'draft', 'now' => $now, 'published' => null]);
    $draftId = (int) $pdo->lastInsertId();

    [, $page] = http('GET', $base . '/admin/content?type=page&q=list-');

    $rowFor = function (int $id) use ($page): string {
        if (!preg_match('#<tr data-content-id="' . $id . '">(.*?)</tr>#s', $page, $matches)) {
            throw new RuntimeException("row {$id} not found in the content list");
        }

        return $matches[1];
    };

    $liveRow  = $rowFor($liveId);
    $draftRow = $rowFor($draftId);

    // A published item opens the front end; an unpublished one needs the token.
    preg_match('#<a href="([^"]+)"[^>]*aria-label="View"#s', $liveRow, $viewMatch);
    assert_true(isset($viewMatch[1]), 'the published row has a view link');
    assert_false(str_contains($viewMatch[1], 'preview='), 'the live view link has no preview token');

    preg_match('#<a href="([^"]+)"[^>]*aria-label="Preview"#s', $draftRow, $previewMatch);
    assert_true(isset($previewMatch[1]), 'the draft row has a preview link');
    assert_true(str_contains($previewMatch[1], 'preview='), 'the preview link carries a token');

    // Actions run edit, view, duplicate, delete.
    $positions = array_map(
        static fn(string $needle) => strpos($liveRow, $needle),
        ['aria-label="Edit"', 'aria-label="View"', 'aria-label="Duplicate"', 'aria-label="Move to trash"']
    );

    assert_true(!in_array(false, $positions, true), 'an editable published row shows all four actions');
    assert_true(
        $positions[0] < $positions[1] && $positions[1] < $positions[2] && $positions[2] < $positions[3],
        'the actions are ordered edit, view, duplicate, delete'
    );
});

t('public forms require a signed token', function () use ($base) {
    [$status, $body] = http('POST', $base . '/form-submit', false, ['form_type' => 'contact']);

    assert_eq(419, $status);
    assert_contains('expired', $body);
});

t('fresh signed tokens are issued by /form-token', function () use ($base) {
    [$status, $body] = http('GET', $base . '/form-token?form_type=contact', false);

    assert_eq(200, $status);
    assert_contains('_form_token', $body);
    assert_contains('contact', $body);
});

t('a form POST with a fresh token is accepted', function () use ($base) {
    [, $tokenBody] = http('GET', $base . '/form-token?form_type=contact', false);
    $token = json_decode($tokenBody, true)['token'] ?? '';

    [$status, $body] = http('POST', $base . '/form-submit', false, [
        'form_type'   => 'contact',
        '_form_token' => $token,
        'name'        => 'Test Person',
        'email'       => 'test@example.com',
        'phone'       => '555',
        'message'     => 'Hello',
    ]);

    assert_eq(200, $status, 'valid submission must succeed: ' . $body);
});

t('no unpublished content leaks into cached HTML', function () use ($base) {
    // Hide a page from the public site.
    $pdo = db();
    $pdo->exec("UPDATE content SET status = 'draft' WHERE slug = 'about'");

    test_clear_cache_files();

    [$status] = http('GET', $base . '/about/', false);
    assert_eq(404, $status, 'a draft must 404 for anonymous visitors');

    $cached = glob(STORAGE_PATH . '/cache/about*.html') ?: [];
    assert_count(0, $cached, 'a draft must never be written to the public cache');

    $pdo->exec("UPDATE content SET status = 'published' WHERE slug = 'about'");
});

// ---------------------------------------------------------------------------
// Preview mode
// ---------------------------------------------------------------------------

t('being signed in without a token is not preview', function () use ($base) {
    http_login($base);


    $id = http_seed_content('signed-in-draft', 'draft');

    [$status] = http('GET', $base . '/signed-in-draft/');
    assert_eq(404, $status, 'a signed-in browse must behave like a visitor');

    // Signed-in traffic is also kept out of the shared cache: the cache is
    // keyed by path only, so an editor's render must never become the public
    // page for that URL.
    test_clear_cache_files();
    http('GET', $base . '/about/');
    assert_count(0, glob(STORAGE_PATH . '/cache/about*.html') ?: [], 'signed-in visits are not cached');

    db()->prepare("DELETE FROM content WHERE id = :id")->execute(['id' => $id]);
});

t('a preview token unlocks drafts and is marked as preview', function () use ($base, $cookieJar) {
    http_login($base);

    $token = http_preview_token();

    $id = http_seed_content('preview-draft-page', 'draft');

    [$status, $body, $headers] = http('GET', $base . '/preview-draft-page/?preview=' . $token);

    assert_eq(200, $status, 'preview must render the draft');
    assert_contains('cms-preview-bar', $body, 'the preview bar should be present');
    assert_contains('Draft', $body, 'the bar should name the status');
    assert_contains('X-Preview: 1', $headers, 'preview responses are labelled');
    assert_contains('no-store', $headers, 'preview responses are not cacheable');

    db()->prepare("DELETE FROM content WHERE id = :id")->execute(['id' => $id]);
});

t('a preview request is never written to the shared cache', function () use ($base) {
    http_login($base);
    $token = http_preview_token();

    test_clear_cache_files();

    [$status] = http('GET', $base . '/about/?preview=' . $token);
    assert_eq(200, $status);

    $cached = glob(STORAGE_PATH . '/cache/about*.html') ?: [];
    assert_count(0, $cached, 'preview output must stay out of the cache');

    // The public page is still the cached-free, anonymous version.
    [$anonStatus, $anonBody] = http('GET', $base . '/about/', false);
    assert_eq(200, $anonStatus);
    assert_not_contains('cms-preview-bar', $anonBody, 'visitors must never see the preview bar');
});

t('a wrong preview token is ignored', function () use ($base) {
    http_login($base);

    $id = http_seed_content('bad-token-draft', 'draft');

    [$status] = http('GET', $base . '/bad-token-draft/?preview=deadbeef');
    assert_eq(404, $status, 'a forged token must not unlock drafts');

    db()->prepare("DELETE FROM content WHERE id = :id")->execute(['id' => $id]);
});

t('a cached page is never served to a signed-in user', function () use ($base) {
    // Warm the cache as a visitor.
    test_clear_cache_files();
    http('GET', $base . '/about/', false);

    assert_count(1, glob(STORAGE_PATH . '/cache/about*.html') ?: [], 'precondition: the page is cached');

    // An editor's own request must bypass it (so their session/preview state
    // can never be fed a page rendered for someone else).
    [, , $headers] = http('GET', $base . '/about/?preview=' . http_preview_token());
    assert_not_contains('X-Cache: HIT', $headers, 'preview must not hit the cache');
});


// ---------------------------------------------------------------------------
// Bulk actions
// ---------------------------------------------------------------------------

/**
 * A CSRF token from any admin page, using the current session.
 */
function http_csrf_token(string $base, string $path = '/admin/content?type=page'): string
{
    [, $page] = http('GET', $base . $path);

    if (!preg_match('/name="_token" value="([^"]+)"/', $page, $matches)) {
        throw new RuntimeException("no CSRF token on {$path}");
    }

    return $matches[1];
}

/**
 * Follow the Location header of a redirect response and return the GET result.
 *
 * @return array{0: int, 1: string, 2: string}
 */
function http_follow_redirect(string $base, string $headers): array
{
    if (!preg_match('/^Location:\s*(.+)$/mi', $headers, $matches)) {
        throw new RuntimeException('the response has no Location header');
    }

    $location = trim($matches[1]);

    if (!str_starts_with($location, 'http')) {
        $location = $base . $location;
    }

    return http('GET', $location);
}

/**
 * Every field in the settings form, as it would be posted unchanged.
 *
 * @return array<string, string>
 */
function http_settings_form_fields(string $html): array
{
    $dom = new DOMDocument();
    @$dom->loadHTML($html);
    $xpath = new DOMXPath($dom);
    $form = $xpath->query('//form[@id="settings"]')->item(0);

    if (!$form) {
        throw new RuntimeException('settings form missing');
    }

    $fields = [];

    foreach ($xpath->query('.//input[@name]', $form) as $input) {
        $owner = $input->getAttribute('form');

        if ($owner !== '' && $owner !== 'settings') {
            continue;
        }

        $type = strtolower($input->getAttribute('type'));

        if (in_array($type, ['submit', 'button', 'reset', 'file'], true)) {
            continue;
        }

        if ($type === 'checkbox' && !$input->hasAttribute('checked')) {
            continue;
        }

        $fields[$input->getAttribute('name')] = $input->getAttribute('value');
    }

    foreach ($xpath->query('.//select[@name]', $form) as $select) {
        $owner = $select->getAttribute('form');

        if ($owner !== '' && $owner !== 'settings') {
            continue;
        }

        $selected = $xpath->query('.//option[@selected]', $select)->item(0)
            ?? $xpath->query('.//option', $select)->item(0);
        $fields[$select->getAttribute('name')] = $selected ? $selected->getAttribute('value') : '';
    }

    foreach ($xpath->query('.//textarea[@name]', $form) as $textarea) {
        $owner = $textarea->getAttribute('form');

        if ($owner !== '' && $owner !== 'settings') {
            continue;
        }

        $fields[$textarea->getAttribute('name')] = $textarea->textContent;
    }

    return $fields;
}

/**
 * Build a local backup in a child process.
 *
 * backup_build() reads the site origin into a per-request static cache. The
 * HTTP suite later sets site_url and calls save_sitemap() in this process, so
 * keep backup creation out of it.
 */
function http_local_backup(int $timestamp): string
{
    [$output, $exitCode] = test_php([
        '$name = backup_local_create(' . $timestamp . ');',
        'echo $name, "\n";',
    ]);

    if ($exitCode !== 0) {
        throw new RuntimeException('local backup child failed: ' . implode("\n", $output));
    }

    foreach ($output as $line) {
        $line = trim($line);

        if (preg_match('/^site-backup-\d{8}-\d{6}\.zip$/', $line)) {
            return $line;
        }
    }

    throw new RuntimeException('local backup child returned no filename: ' . implode("\n", $output));
}

t('bulk actions require a valid session', function () use ($base) {
    $id = http_seed_content('bulk-anon', 'draft');

    [$status] = http('POST', $base . '/admin/content/bulk', false, [
        'bulk_action' => 'publish',
        'type'        => 'page',
        'ids'         => [$id],
    ]);

    assert_eq(302, $status, 'anonymous requests are bounced to login');
    assert_eq('draft', http_content_status($id), 'nothing changed');
});

t('bulk actions reject a missing token', function () use ($base) {
    http_login($base);

    $id = http_seed_content('bulk-no-token', 'draft');

    [$status] = http('POST', $base . '/admin/content/bulk', true, [
        'bulk_action' => 'publish',
        'type'        => 'page',
        'ids'         => [$id],
    ]);

    assert_eq(302, $status, 'the CSRF gate stops it');
    assert_eq('draft', http_content_status($id), 'nothing changed');
});

t('publishing a selection sets every item live', function () use ($base) {
    http_login($base);

    $first  = http_seed_content('bulk-publish-one', 'draft');
    $second = http_seed_content('bulk-publish-two', 'draft');

    [$status, , $headers] = http('POST', $base . '/admin/content/bulk', true, [
        '_token'      => http_csrf_token($base),
        'bulk_action' => 'publish',
        'type'        => 'page',
        'ids'         => [$first, $second],
    ]);

    assert_eq(302, $status, 'the endpoint redirects back to the list');
    assert_eq('published', http_content_status($first));
    assert_eq('published', http_content_status($second));
});

t('drafting a selection clears the publish date and keeps history', function () use ($base) {
    http_login($base);

    $id = http_seed_content('bulk-draft-me', 'draft');

    // Publish first so there is a previous state worth snapshotting.
    http('POST', $base . '/admin/content/bulk', true, [
        '_token'      => http_csrf_token($base),
        'bulk_action' => 'publish',
        'type'        => 'page',
        'ids'         => [$id],
    ]);

    http('POST', $base . '/admin/content/bulk', true, [
        '_token'      => http_csrf_token($base),
        'bulk_action' => 'draft',
        'type'        => 'page',
        'ids'         => [$id],
    ]);

    assert_eq('draft', http_content_status($id));

    $row = db()->prepare("SELECT published_at FROM content WHERE id = :id");
    $row->execute(['id' => $id]);

    assert_eq(null, $row->fetchColumn(), 'a draft has no publish date');
    assert_true(count_content_versions($id) >= 1, 'the bulk edit is undoable');
});

t('bulk actions refuse an unknown action and an empty selection', function () use ($base) {
    http_login($base);

    $id = http_seed_content('bulk-refuse', 'draft');

    http('POST', $base . '/admin/content/bulk', true, [
        '_token'      => http_csrf_token($base),
        'bulk_action' => 'explode',
        'type'        => 'page',
        'ids'         => [$id],
    ]);

    assert_eq('draft', http_content_status($id), 'an unknown action changes nothing');

    [$status] = http('POST', $base . '/admin/content/bulk', true, [
        '_token'      => http_csrf_token($base),
        'bulk_action' => 'publish',
        'type'        => 'page',
        'ids'         => [],
    ]);

    assert_eq(302, $status, 'an empty selection is bounced back');
});

t('the bulk selection is capped', function () use ($base) {
    http_login($base);

    $id = http_seed_content('bulk-cap', 'draft');

    // 250 ids exceeds the documented limit of 200.
    $ids = array_merge([$id], range(100000, 100248));

    http('POST', $base . '/admin/content/bulk', true, [
        '_token'      => http_csrf_token($base),
        'bulk_action' => 'publish',
        'type'        => 'page',
        'ids'         => $ids,
    ]);

    assert_eq('draft', http_content_status($id), 'an oversized selection is refused');
});

t('an author cannot publish through bulk actions', function () use ($base, $cookieJar) {
    // Create an author with a known password.
    db()->prepare("
        INSERT OR IGNORE INTO users (username, email, password_hash, role, created_at)
        VALUES ('http-author', 'http-author@example.com', :hash, 'author', :now)
    ")->execute(['hash' => password_hash('author-pass-123', PASSWORD_DEFAULT), 'now' => time()]);

    $id = http_seed_content('bulk-author-draft', 'draft');

    // Sign in as the author (a fresh jar, then restore the admin session after).
    file_put_contents($cookieJar, '');

    [, $loginPage] = http('GET', $base . '/admin/login');
    preg_match('/name="_token" value="([^"]+)"/', $loginPage, $matches);

    http('POST', $base . '/admin/login', true, [
        'username' => 'http-author',
        'password' => 'author-pass-123',
        '_token'   => $matches[1],
    ]);

    http('POST', $base . '/admin/content/bulk', true, [
        '_token'      => http_csrf_token($base),
        'bulk_action' => 'publish',
        'type'        => 'page',
        'ids'         => [$id],
    ]);

    assert_eq('draft', http_content_status($id), 'authors may not publish, even in bulk');
});

t('bulk actions are audited', function () use ($base) {
    http_login($base);

    db()->exec("DELETE FROM activity_log");

    $id = http_seed_content('bulk-audited', 'draft');

    http('POST', $base . '/admin/content/bulk', true, [
        '_token'      => http_csrf_token($base),
        'bulk_action' => 'publish',
        'type'        => 'page',
        'ids'         => [$id],
    ]);

    $result = list_activity(['action' => 'content.bulk_publish']);

    assert_eq(1, $result['total'], 'one audit entry per bulk action');
    assert_contains('1 item(s)', (string) $result['items'][0]['summary']);
});

t('the admin renders in the language of the signed-in user', function () use ($base) {
    db()->prepare("UPDATE users SET ui_language = 'sv' WHERE username = 'admin'")->execute();

    http_login($base);

    [$status, $utilities] = http('GET', $base . '/admin/utilities');

    assert_eq(200, $status);
    assert_contains('Rensa cache', $utilities, 'utilities headings are translated');
    assert_not_contains('Clear Cache', $utilities, 'the English heading is gone');

    [, $editor] = http('GET', $base . '/admin/content/edit?type=page');
    assert_contains('Utkast', $editor, 'the status dropdown is translated');

    [, $list] = http('GET', $base . '/admin/content?type=page');
    assert_contains('Utkast', $list, 'status tabs use the translated label');

    // Messages follow too: an unknown utility action answers in Swedish.
    http('POST', $base . '/admin/utilities', true, [
        '_token'         => http_csrf_token($base),
        'utility_action' => 'nonsense',
    ]);

    [, $after] = http('GET', $base . '/admin/utilities');
    assert_contains('Okänd åtgärd', $after, 'toast messages are translated');

    db()->prepare("UPDATE users SET ui_language = 'en' WHERE username = 'admin'")->execute();
    http_login($base);
});

t('the utilities page can rebuild the search index', function () use ($base) {
    http_login($base);

    db()->exec("UPDATE content SET search_text = NULL");

    [$status] = http('POST', $base . '/admin/utilities', true, [
        '_token'         => http_csrf_token($base, '/admin/utilities'),
        'utility_action' => 'search_reindex',
    ]);

    assert_eq(302, $status);

    $unindexed = (int) db()->query("SELECT COUNT(*) FROM content WHERE search_text IS NULL OR search_text = ''")->fetchColumn();
    assert_eq(0, $unindexed, 'the action rebuilt the index');

    [, $page] = http('GET', $base . '/admin/utilities');
    assert_contains('Search index rebuilt', $page, 'the toast reports the result');
});

t('the utilities page separates routine actions from data-danger actions', function () use ($base) {
    http_login($base);

    [$status, $page] = http('GET', $base . '/admin/utilities', true);
    assert_eq(200, $status);

    $dom = new DOMDocument();
    @$dom->loadHTML($page);
    $xpath = new DOMXPath($dom);

    foreach ([
        'utilities_group_maintenance',
        'utilities_group_checks',
        'utilities_group_backups',
        'utilities_group_system',
        'utilities_group_danger',
    ] as $key) {
        assert_contains(admin_trans($key), $page, $key . ' is shown as a group');
    }

    $danger = $xpath->query('//fieldset[contains(@class,"utility-danger-zone")]')->item(0);
    assert_true($danger !== null, 'the danger zone is rendered');
    assert_contains(admin_trans('utilities_danger_help'), $danger->textContent, 'the danger zone explains the risk');

    foreach ([
        'utilities_clear_trash',
        'utilities_reset_analytics',
        'utilities_import',
        'utilities_restore',
    ] as $key) {
        assert_contains(admin_trans($key), $danger->textContent, $key . ' is in the danger zone');
    }

    assert_eq(1, $xpath->query('.//button[@data-action="reset_analytics"]', $danger)->length, 'Reset Analytics is in the danger zone');
    assert_eq(1, $xpath->query('.//button[@data-modal="package-import"]', $danger)->length, 'package import is in the danger zone');
    assert_eq(1, $xpath->query('.//button[@data-modal="restore-data"]', $danger)->length, 'restore is in the danger zone');

    foreach ([
        'clear_cache',
        'warm_cache',
        'regenerate_sitemap',
        'publish_due',
        'search_reindex',
        'export_static',
        'export_backup',
        'run_migrations',
    ] as $action) {
        assert_eq(0, $xpath->query('.//button[@data-action="' . $action . '"]', $danger)->length, $action . ' is not in the danger zone');
    }

    assert_eq(0, $xpath->query('.//button[@data-modal="package-export"]', $danger)->length, 'package export is not in the danger zone');

    $reset = $xpath->query('.//button[@data-action="reset_analytics"]', $danger)->item(0);
    assert_contains('btn-danger', $reset->getAttribute('class'), 'destructive actions use danger buttons');
    $import = $xpath->query('.//button[@data-modal="package-import"]', $danger)->item(0);
    assert_contains('btn-danger', $import->getAttribute('class'), 'package import uses a danger button');
    $restore = $xpath->query('.//button[@data-modal="restore-data"]', $danger)->item(0);
    if (!$restore->hasAttribute('disabled')) {
        assert_contains('btn-danger', $restore->getAttribute('class'), 'restore uses a danger button when available');
    }

    $forms = $xpath->query('//form[@data-utilities-form]');
    assert_eq(2, $forms->length, 'action cards are split around the local backups');
    assert_eq(0, $xpath->query('//form[@data-utilities-form]//form')->length, 'action forms are not nested');
    assert_eq(2, $xpath->query('//form[@data-utilities-form]//input[@name="utility_action"]')->length, 'each action form carries its hidden action');

    foreach ($xpath->query('//button[@data-action]') as $button) {
        assert_eq(1, $xpath->query('ancestor::form[@data-utilities-form]', $button)->length, 'every action button belongs to an action form');
    }
});

t('<html lang> falls back to the default when site_language is unset', function () use ($base) {
    $original = (string) get_setting('site_language', 'en');

    db()->prepare("DELETE FROM settings WHERE `key` = 'site_language'")->execute();
    settings_cache_clear();

    test_clear_cache_files();
    [$status, $body] = http('GET', $base . '/about/', false);

    assert_eq(200, $status);
    assert_contains("<html lang='en'>", $body);

    set_setting('site_language', $original);
    test_clear_cache_files();
});

t('a missing URL answers 404 with noindex and falls back to the core component', function () use ($base) {
    test_clear_cache_files();

    // The seeded 404 page answers first, and must not be indexable.
    [$status, $body] = http('GET', $base . '/no-such-page-xyz/', false);

    assert_eq(404, $status);
    assert_contains("name='robots' content='noindex, follow'", $body);

    // Without it the router synthesises a page whose only component is the
    // core fallback, so that file must render rather than warn.
    db()->exec("DELETE FROM content WHERE slug = '404' AND type = 'page'");

    test_clear_cache_files();
    [$status, $body] = http('GET', $base . '/no-such-page-xyz/', false);

    assert_eq(404, $status);
    assert_contains('cms-not-found', $body, 'the core 404 component renders');
    assert_not_contains('component not found', $body);
    assert_contains("name='robots' content='noindex, follow'", $body);
});

// ---------------------------------------------------------------------------
// Password reset
// ---------------------------------------------------------------------------

t('the forgot-password page answers the same for a known and an unknown address', function () use ($base, $cookieJar) {
    file_put_contents($cookieJar, '');
    db()->exec("DELETE FROM form_rate_limits");
    @unlink(STORAGE_PATH . '/logs/forms.log');

    [$status, $page] = http('GET', $base . '/admin/forgot-password', false);
    assert_eq(200, $status, 'the page is public');
    assert_contains('name="email"', $page);

    [, $login] = http('GET', $base . '/admin/login', false);
    assert_contains('forgot-password', $login, 'the login page links to it');

    // A known address ...
    $token = http_csrf_token($base, '/admin/forgot-password');
    [$status, $known] = http('POST', $base . '/admin/forgot-password', true, [
        '_token' => $token,
        'email'  => 'admin@example.com',
    ]);
    assert_eq(200, $status);
    assert_contains('reset link is on its way', $known);

    // ... and an unknown one render the same confirmation.
    $token = http_csrf_token($base, '/admin/forgot-password');
    [$status, $unknown] = http('POST', $base . '/admin/forgot-password', true, [
        '_token' => $token,
        'email'  => 'nobody@example.com',
    ]);
    assert_eq(200, $status);
    assert_contains('reset link is on its way', $unknown);

    $log = (string) @file_get_contents(STORAGE_PATH . '/logs/forms.log');
    assert_contains('admin@example.com', $log, 'the known address gets a logged mail');
    assert_not_contains('nobody@example.com', $log, 'the unknown one gets none');
});

t('a failed reset email still shows the generic confirmation', function () use ($base, $cookieJar) {
    file_put_contents($cookieJar, '');
    db()->exec("DELETE FROM form_rate_limits");

    $settings = load_settings();
    $old = [];

    foreach (['mail_transport', 'mail_host'] as $key) {
        $old[$key] = array_key_exists($key, $settings) ? $settings[$key] : null;
    }

    save_settings([
        'mail_transport' => 'smtp',
        'mail_host'      => '',
    ]);
    $debugLog = STORAGE_PATH . '/logs/debug.log';
    @unlink($debugLog);

    try {
        $token = http_csrf_token($base, '/admin/forgot-password');
        [$status, $page] = http('POST', $base . '/admin/forgot-password', true, [
            '_token' => $token,
            'email'  => 'admin@example.com',
        ]);

        assert_eq(200, $status);
        assert_contains('reset link is on its way', $page, 'the visitor sees the same confirmation');

        $log = (string) @file_get_contents($debugLog);
        assert_contains('password reset mail failed', $log);
        assert_contains('Invalid mail configuration', $log);
    } finally {
        foreach ($old as $key => $value) {
            if ($value === null) {
                db()->prepare('DELETE FROM settings WHERE `key` = :key')->execute(['key' => $key]);
            } else {
                set_setting($key, $value);
            }
        }

        load_settings(true);
        @unlink($debugLog);
        db()->exec("DELETE FROM form_rate_limits");
    }
});

t('an emailed reset link sets a new password exactly once', function () use ($base, $cookieJar) {
    file_put_contents($cookieJar, '');
    db()->exec("DELETE FROM form_rate_limits");
    @unlink(STORAGE_PATH . '/logs/forms.log');

    // A throwaway account, so the demo login other tests rely on is untouched.
    db()->prepare("
        INSERT INTO users (username, email, password_hash, role, created_at)
        VALUES ('reset-target', 'reset-target@example.com', :hash, 'author', :now)
    ")->execute(['hash' => password_hash('old-password-123', PASSWORD_DEFAULT), 'now' => time()]);

    $token = http_csrf_token($base, '/admin/forgot-password');
    http('POST', $base . '/admin/forgot-password', true, [
        '_token' => $token,
        'email'  => 'reset-target@example.com',
    ]);

    $log = (string) @file_get_contents(STORAGE_PATH . '/logs/forms.log');
    assert_true((bool) preg_match('#token=([a-f0-9]{64})#', $log, $matches), 'the log carries a link');
    $raw = $matches[1];

    // An invalid token is refused, and shows no form.
    [$status, $invalid] = http('GET', $base . '/admin/reset-password/?token=' . str_repeat('a', 64), false);
    assert_eq(200, $status);
    assert_contains('invalid or has expired', $invalid);
    assert_not_contains('name="password"', $invalid);

    // The real link shows the form.
    [$status, $page] = http('GET', $base . '/admin/reset-password/?token=' . $raw, true);
    assert_eq(200, $status);
    assert_contains('name="password"', $page);

    preg_match('/name="_token" value="([^"]+)"/', $page, $csrf);

    [$status] = http('POST', $base . '/admin/reset-password', true, [
        '_token'           => $csrf[1],
        'token'            => $raw,
        'password'         => 'new-password-456',
        'password_confirm' => 'new-password-456',
    ]);

    assert_eq(302, $status, 'a completed reset redirects to login');

    $hash = (string) db()->query("SELECT password_hash FROM users WHERE username = 'reset-target'")->fetchColumn();
    assert_true(password_verify('new-password-456', $hash), 'the new password is stored');

    // The link is spent.
    assert_eq(null, password_reset_find($raw), 'the link cannot be used twice');

    db()->exec("DELETE FROM users WHERE username = 'reset-target'");
});

t('an editor autosave stores a draft version without saving the content', function () use ($base) {
    http_login($base);

    $id = http_seed_content('editor-autosave', 'published', time());

    // Make the stored row clearly older than the autosave that follows, so the
    // "unsaved draft" comparison is unambiguous.
    db()->prepare("UPDATE content SET updated_at = :time WHERE id = :id")
        ->execute(['time' => time() - 120, 'id' => $id]);

    $token = http_csrf_token($base, '/admin/content/edit?id=' . $id . '&type=page');

    [$status, $body] = http('POST', $base . '/admin/content/save', true, [
        '_token'   => $token,
        'autosave' => '1',
        'id'       => $id,
        'type'     => 'page',
        'title'    => 'Autosaved work in progress',
        'slug'     => 'editor-autosave',
        'status'   => 'published',
    ]);

    assert_eq(200, $status);
    assert_contains('"ok":true', $body, 'the autosave answers JSON');

    $version = latest_content_autosave($id);
    assert_true($version !== null, 'an autosave version exists');
    assert_eq('autosave', $version['reason']);
    assert_eq('Autosaved work in progress', $version['title']);

    // The live row keeps the last real save.
    assert_eq('Editor autosave', load_content_by_id($id)['title']);

    // Reopening the editor offers the draft, linking into the editor with it
    // loaded. (The banner text alone would also appear in the translation JSON.)
    [, $editor] = http('GET', $base . '/admin/content/edit?id=' . $id . '&type=page');
    assert_contains('restore_version=' . $version['id'], $editor, 'the editor offers to open the draft');

    // A real save supersedes the draft, so the offer goes away.
    http('POST', $base . '/admin/content/save', true, [
        '_token' => $token,
        'id'     => $id,
        'type'   => 'page',
        'title'  => 'Now saved properly',
        'slug'   => 'editor-autosave',
        'status' => 'published',
    ]);

    [, $saved] = http('GET', $base . '/admin/content/edit?id=' . $id . '&type=page');
    assert_contains('Now saved properly', $saved);
    assert_not_contains('restore_version=' . $version['id'], $saved, 'saving clears the offer');

    delete_content_versions($id);
    db()->prepare("DELETE FROM content WHERE id = :id")->execute(['id' => $id]);
});

t('a rich-text content type saves the one component it declares', function () use ($base) {
    http_login($base);

    $id = seed_content([
        'type'   => 'blog_post',
        'slug'   => 'http-rich-text',
        'title'  => 'HTTP rich text',
        'status' => 'draft',
        'body'   => [['type' => 'quill-editor', 'props' => ['content' => '<p>First draft</p>'], 'children' => []]],
    ]);

    // The editor shows the one field and nothing to add, whatever the palette.
    [, $editor] = http('GET', $base . '/admin/content/edit?type=blog_post&id=' . $id);
    assert_not_contains('data-modal="component-picker"', $editor, 'there is no Add section dialog');
    assert_not_contains('class="component-add-zone"', $editor, 'and no Add area');
    assert_contains('id="rich-text-container"', $editor, 'the single field is the body');
    assert_contains('First draft', $editor, 'and it holds the saved rich text');

    // A save from that editor, which posts the one component.
    $token = http_csrf_token($base, '/admin/content/edit?id=' . $id . '&type=blog_post');

    http('POST', $base . '/admin/content/save', true, [
        '_token'             => $token,
        'id'                 => $id,
        'type'               => 'blog_post',
        'title'              => 'HTTP rich text',
        'slug'               => 'http-rich-text',
        'status'             => 'published',
        'published_at'       => time() - 10,
        'components'         => [
            0 => [
                'type'  => 'quill-editor',
                'props' => ['content' => '<p>Saved by the editor</p>'],
            ],
        ],
    ]);

    assert_eq(
        [['type' => 'quill-editor', 'props' => ['content' => '<p>Saved by the editor</p>'], 'children' => []]],
        load_content_by_id($id)['body'],
        'the stored body is exactly the one component'
    );

    // The published page renders it, so nothing in the render path depended on
    // the component being assembled anywhere else.
    [$status, $page] = http('GET', $base . '/blog/http-rich-text/');
    assert_eq(200, $status);
    assert_contains('Saved by the editor', $page);

    // A request whose body is just the field is still stored as the component,
    // so a stale editor cannot blank the content.
    http('POST', $base . '/admin/content/save', true, [
        '_token'       => $token,
        'id'           => $id,
        'type'         => 'blog_post',
        'title'        => 'HTTP rich text',
        'slug'         => 'http-rich-text',
        'status'       => 'published',
        'published_at' => time() - 10,
        'components'   => [0 => ['props' => ['content' => '<p>Still here</p>']]],
    ]);

    assert_eq(
        [['type' => 'quill-editor', 'props' => ['content' => '<p>Still here</p>'], 'children' => []]],
        load_content_by_id($id)['body'],
        'a field-only save keeps the declared component'
    );

    delete_content_versions($id);
    db()->prepare("DELETE FROM content WHERE id = :id")->execute(['id' => $id]);
});

t('a content type meta field is edited and validated', function () use ($base) {
    http_login($base);

    // An item of its own: other tests save and delete the demo portfolio page.
    $id = seed_content([
        'type'   => 'portfolio_item',
        'slug'   => 'http-project-url',
        'title'  => 'HTTP project url',
        'status' => 'draft',
        'meta'   => ['project_url' => 'https://example.com/stored'],
    ]);

    $token = http_csrf_token($base, '/admin/content/edit?id=' . $id . '&type=portfolio_item');

    [, $editor] = http('GET', $base . '/admin/content/edit?id=' . $id . '&type=portfolio_item');

    // The theme declares project_url as a url field, so the editor renders it
    // with the value the item holds.
    assert_contains('name="meta_project_url"', $editor, 'the declared meta field is in the form');
    assert_contains('type="url"', $editor, 'with the control its declared type asks for');
    assert_contains('https://example.com/stored', $editor, 'showing the saved value');

    $post = [
        '_token'           => $token,
        'id'               => $id,
        'type'             => 'portfolio_item',
        'title'            => 'HTTP project url',
        'slug'             => 'http-project-url',
        'status'           => 'published',
        'published_at'     => time() - 10,
        'meta_project_url' => 'https://example.com/one',
    ];

    // A value the field's type rejects never reaches the database.
    $invalid = ['meta_project_url' => '#'] + $post;
    [$status] = http('POST', $base . '/admin/content/save', true, $invalid);
    assert_eq(302, $status);
    assert_eq(
        'https://example.com/stored',
        load_content_by_id_admin($id)['meta']['project_url'],
        'an invalid url leaves the stored value alone'
    );

    http('POST', $base . '/admin/content/save', true, $post);

    $stored = load_content_by_id_admin($id);
    assert_eq('https://example.com/one', $stored['meta']['project_url'], 'a valid url is saved');

    // The layout renders the link from it.
    [$status, $page] = http('GET', $base . '/portfolio/http-project-url/');
    assert_eq(200, $status);
    assert_contains('href="https://example.com/one"', $page, 'the layout links to the saved project url');

    delete_content_versions($id);
    db()->prepare("DELETE FROM content WHERE id = :id")->execute(['id' => $id]);
});

t('the editor offers the section library as a dialog', function () use ($base) {
    http_login($base);

    [$status, $editor] = http('GET', $base . '/admin/content/edit?type=page');

    assert_eq(200, $status);

    // The Add section action opens the dialog rather than a sidebar panel.
    assert_contains('data-section-picker-open', $editor, 'the Add section action is present');
    assert_not_contains('data-editor-panel="add"', $editor, 'there is no add panel');

    assert_contains('id="component-picker"', $editor, 'the dialog is rendered');
    assert_contains('aria-labelledby="component-picker-title"', $editor);
    assert_contains('data-section-picker-search', $editor, 'the dialog searches sections');
    assert_contains('data-section-picker-card', $editor, 'section cards are selectable');
    assert_contains('data-editor-add-component="hero-section"', $editor, 'a card selects its section');
    assert_contains('data-section-picker-add disabled', $editor, 'Add is disabled until a card is selected');
    assert_contains('The opening band: heading, text, buttons and an image.', $editor, 'the card shows the description');
    assert_contains('theme/assets/previews/hero-section.svg', $editor, 'the card shows the preview');

    // The sidebar is a menu/drawer, and device controls sit with the canvas.
    assert_contains('id="editor-sidebar"', $editor, 'the pushed panels share one sidebar');
    assert_contains('data-editor-drawer-toggle', $editor, 'the mobile drawer has an opener');
    assert_contains('data-editor-drawer-close', $editor, 'the drawer can close');
    assert_contains('class="editor-canvas-actions"', $editor, 'the canvas bar owns Preview and Save');
    assert_contains('data-editor-save-state', $editor, 'the save state lives with the canvas');
    assert_contains('form="save"', $editor, 'the canvas Save button submits the editor form');
    assert_not_contains('editor-canvas-hint', $editor, 'the explanatory canvas hint is gone');
    assert_contains('class="editor-menu-title"', $editor, 'the menu carries the page title');
    assert_not_contains('class="editor-toolbar"', $editor, 'the redundant sidebar header is gone');

    // The name-only palette is still gone.
    assert_not_contains('draggable-component', $editor);

    // The icon browser ships with the editor, one tile per icon the theme has.
    assert_contains('id="icon-picker"', $editor, 'the icon browser is in the page');
    assert_contains('data-icon="collection"', $editor, 'with the theme\'s icons as tiles');
    assert_contains('data-icon-picker', $editor, 'and the field that stores the choice');
});

t('the editor keeps technical section design fields under Advanced', function () use ($base) {
    http_login($base);

    [$status, $editor] = http('GET', $base . '/admin/content/edit?type=page');
    assert_eq(200, $status);

    $dom = new DOMDocument();
    @$dom->loadHTML($editor);
    $xpath = new DOMXPath($dom);

    $details = $xpath->query('//template[@id="component-template"]//details[contains(@class,"design-advanced")]')->item(0);
    assert_true($details !== null, 'the advanced disclosure is in the component template');
    assert_false($details->hasAttribute('open'), 'the advanced fields start closed');
    assert_contains(admin_trans('editor_design_advanced'), $details->textContent, 'the disclosure is labelled');

    assert_eq(1, $xpath->query('.//input[contains(@class,"design-class")]', $details)->length, 'CSS classes are inside Advanced');
    assert_eq(1, $xpath->query('.//input[contains(@class,"design-html-id")]', $details)->length, 'the HTML id is inside Advanced');
    assert_eq(0, $xpath->query('.//select[contains(@class,"design-variant")]', $details)->length, 'the variant stays outside Advanced');
    assert_eq(1, $xpath->query('//template[@id="component-template"]//select[contains(@class,"design-variant")]')->length, 'the variant remains visible');
});

t('the editor exposes section view state and save feedback', function () use ($base) {
    http_login($base);

    [$status, $editor] = http('GET', $base . '/admin/content/edit?type=page');
    assert_eq(200, $status);

    $dom = new DOMDocument();
    @$dom->loadHTML($editor);
    $xpath = new DOMXPath($dom);

    $content = $xpath->query('//button[@data-editor-section-view="content"]')->item(0);
    $design  = $xpath->query('//button[@data-editor-section-view="design"]')->item(0);
    assert_true($content !== null && $design !== null, 'the Content and Design tabs are present');
    assert_eq('true', $content->getAttribute('aria-pressed'), 'Content starts selected');
    assert_eq('false', $design->getAttribute('aria-pressed'), 'Design starts unselected');

    $saveState = $xpath->query('//span[@data-editor-save-state]')->item(0);
    assert_true($saveState !== null, 'the editor save state is present');
    assert_eq('status', $saveState->getAttribute('role'), 'the save state is a live status region');
});

t('an autosave draft can be dismissed from the editor', function () use ($base) {
    http_login($base);

    $id = http_seed_content('editor-dismiss', 'published', time());

    db()->prepare("UPDATE content SET updated_at = :time WHERE id = :id")
        ->execute(['time' => time() - 120, 'id' => $id]);

    $token = http_csrf_token($base, '/admin/content/edit?id=' . $id . '&type=page');

    http('POST', $base . '/admin/content/save', true, [
        '_token'   => $token,
        'autosave' => '1',
        'id'       => $id,
        'type'     => 'page',
        'title'    => 'Dismiss me',
        'slug'     => 'editor-dismiss',
        'status'   => 'published',
    ]);

    $version = latest_content_autosave($id);
    assert_true($version !== null, 'a draft was stored');

    // Dismissing discards the draft instead of only hiding the notice.
    [$status] = http('POST', $base . '/admin/content/edit?id=' . $id . '&type=page', true, [
        '_token'     => $token,
        'action'     => 'discard_autosave',
        'version_id' => $version['id'],
    ]);

    assert_eq(302, $status, 'dismiss redirects back to the editor');
    assert_eq(null, latest_content_autosave($id), 'the draft is gone');

    [, $after] = http('GET', $base . '/admin/content/edit?id=' . $id . '&type=page');
    assert_not_contains('restore_version=' . $version['id'], $after, 'the offer is gone');

    db()->prepare("DELETE FROM content WHERE id = :id")->execute(['id' => $id]);
});

t('restoring an autosave loads it into the editor without touching the page', function () use ($base) {
    http_login($base);

    $id = http_seed_content('editor-load-draft', 'published', time());

    db()->prepare("UPDATE content SET updated_at = :time WHERE id = :id")
        ->execute(['time' => time() - 120, 'id' => $id]);

    $token = http_csrf_token($base, '/admin/content/edit?id=' . $id . '&type=page');

    http('POST', $base . '/admin/content/save', true, [
        '_token'   => $token,
        'autosave' => '1',
        'id'       => $id,
        'type'     => 'page',
        'title'    => 'Half finished draft',
        'slug'     => 'editor-load-draft',
        'status'   => 'published',
    ]);

    $version = latest_content_autosave($id);
    assert_true($version !== null);

    // Opening the draft fills the editor form...
    [$status, $editor] = http('GET', $base . '/admin/content/edit?id=' . $id . '&type=page&restore_version=' . $version['id']);
    assert_eq(200, $status);
    assert_contains('value="Half finished draft"', $editor, 'the draft is shown in the form');

    // ...and nothing is written or published.
    assert_eq('Editor load draft', load_content_by_id($id)['title'], 'the live row is unchanged');

    delete_content_versions($id);
    db()->prepare("DELETE FROM content WHERE id = :id")->execute(['id' => $id]);
});

t('the history restore for an autosave opens the editor instead of publishing', function () use ($base) {
    http_login($base);

    $id = http_seed_content('editor-history-load', 'published', time());

    db()->prepare("UPDATE content SET updated_at = :time WHERE id = :id")
        ->execute(['time' => time() - 120, 'id' => $id]);

    $token = http_csrf_token($base, '/admin/content/edit?id=' . $id . '&type=page');

    http('POST', $base . '/admin/content/save', true, [
        '_token'   => $token,
        'autosave' => '1',
        'id'       => $id,
        'type'     => 'page',
        'title'    => 'Never publish me',
        'slug'     => 'editor-history-load',
        'status'   => 'published',
    ]);

    $version = latest_content_autosave($id);
    assert_true($version !== null);

    [$status, , $headers] = http('POST', $base . '/admin/content/versions?type=page&id=' . $id, true, [
        '_token'     => $token,
        'version_id' => $version['id'],
    ]);

    assert_eq(302, $status);
    assert_contains('restore_version=' . $version['id'], $headers, 'it redirects into the editor');
    assert_eq('Editor history load', load_content_by_id($id)['title'], 'the live row is unchanged');

    delete_content_versions($id);
    db()->prepare("DELETE FROM content WHERE id = :id")->execute(['id' => $id]);
});

t('a blocked publish is saved as a draft and returns to the editor', function () use ($base) {
    http_login($base);

    $id = seed_content([
        'type'         => 'page',
        'slug'         => 'blocked-publish',
        'title'        => 'Blocked publish',
        'status'       => 'draft',
        'published_at' => null,
    ]);

    $token = http_csrf_token($base, '/admin/content/edit?id=' . $id . '&type=page');

    [$status] = http('POST', $base . '/admin/content/save', true, [
        '_token'     => $token,
        'id'         => $id,
        'type'       => 'page',
        'title'      => 'Blocked publish',
        'slug'       => 'blocked-publish',
        'status'     => 'published',
        'components' => [
            ['type' => 'hero-section', 'props' => ['title' => '', 'subtitle' => 'Sub']],
        ],
    ]);

    assert_eq(302, $status, 'the save redirects back to the editor');

    $row = db()->prepare("SELECT status, published_at FROM content WHERE id = :id");
    $row->execute(['id' => $id]);
    $saved = $row->fetch(PDO::FETCH_ASSOC);

    assert_eq('draft', $saved['status'], 'a blocked publish does not go live');
    assert_eq(null, $saved['published_at']);

    [, $editor] = http('GET', $base . '/admin/content/edit?id=' . $id . '&type=page');
    assert_contains('checklist-item', $editor, 'the checklist is shown in the editor');

    delete_content_versions($id);
    db()->prepare("DELETE FROM content WHERE id = :id")->execute(['id' => $id]);
});

t('bulk publish skips items that are missing required fields', function () use ($base) {
    http_login($base);

    $complete = seed_content([
        'type' => 'page', 'slug' => 'bulk-complete', 'title' => 'Complete', 'status' => 'draft',
        'published_at' => null,
        'body' => [['type' => 'hero-section', 'props' => ['title' => 'T', 'subtitle' => 'S'], 'children' => []]],
    ]);

    $incomplete = seed_content([
        'type' => 'page', 'slug' => 'bulk-incomplete', 'title' => 'Incomplete', 'status' => 'draft',
        'published_at' => null,
        'body' => [['type' => 'hero-section', 'props' => ['title' => '', 'subtitle' => 'S'], 'children' => []]],
    ]);

    [$status] = http('POST', $base . '/admin/content/bulk', true, [
        '_token'      => http_csrf_token($base),
        'bulk_action' => 'publish',
        'type'        => 'page',
        'ids'         => [$complete, $incomplete],
    ]);

    assert_eq(302, $status);
    assert_eq('published', http_content_status($complete), 'the complete item publishes');
    assert_eq('draft', http_content_status($incomplete), 'the incomplete item is skipped');

    delete_content_versions($complete);
    delete_content_versions($incomplete);
    db()->prepare("DELETE FROM content WHERE id IN (?, ?)")->execute([$complete, $incomplete]);
});

t('the appearance settings reach the rendered page', function () use ($base) {
    $id = seed_content([
        'type'         => 'page',
        'slug'         => 'appearance-check',
        'title'        => 'Appearance check',
        'status'       => 'published',
        'published_at' => time(),
        'meta'         => '{}',
        'body'         => '[]',
    ]);

    try {
        save_settings([
            'favicon'          => 'https://example.com/icon.png',
            'site_description' => 'A description from Settings.',
            'logo'             => 'https://example.com/logo.png',
            'custom_css'       => '.from-settings { color: red; }',
        ]);

        test_clear_cache_files();
        [$status, $body] = http('GET', $base . '/appearance-check/', false);

        assert_eq(200, $status);
        assert_contains("<link rel='icon' href='https://example.com/icon.png'>", $body, 'the favicon setting wins');
        assert_contains("name='description' content='A description from Settings.'", $body, 'the site description fills in');
        assert_contains('https://example.com/logo.png', $body, 'the logo renders in the header');
        assert_contains('.from-settings { color: red; }', $body, 'custom CSS is injected');
    } finally {
        save_settings([
            'favicon'          => '',
            'site_description' => '',
            'logo'             => '',
            'custom_css'       => '',
        ]);
        test_clear_cache_files();
        db()->prepare("DELETE FROM content WHERE id = :id")->execute(['id' => $id]);
    }
});

t('maintenance mode closes the public site but not the editor', function () use ($base) {
    try {
        save_settings(['maintenance_mode' => true, 'maintenance_message' => 'Back after lunch.']);
        test_clear_cache_files();

        // Visitors get a 503 with a retry hint, and nothing is cached.
        [$status, $body, $headers] = http('GET', $base . '/about/', false);

        assert_eq(503, $status, 'the public site is closed');
        assert_contains('Retry-After:', $headers);
        assert_contains('Back after lunch.', $body, 'the configured message is shown');
        assert_not_contains('Set-Cookie', $headers, 'visitors still get no session');
        assert_count(0, glob(STORAGE_PATH . '/cache/about*.html') ?: [], 'a 503 is never cached');

        // Warming the cache would recreate the files the 503 path avoids.
        assert_eq(0, warm_cache()['rendered'], 'cache warming is skipped while closed');

        // A signed-in editor keeps working, so the site can be finished.
        http_login($base);

        [$status] = http('GET', $base . '/about/');
        assert_eq(200, $status, 'a signed-in editor is not blocked');

        [$status] = http('GET', $base . '/admin/content?type=page');
        assert_eq(200, $status, 'the admin keeps working');

        // The dashboard reminds whoever is signed in that the site is closed.
        [, $dashboard] = http('GET', $base . '/admin/dashboard');
        assert_contains('notice-warning', $dashboard, 'the dashboard shows a maintenance reminder');

        // A token preview is signed in, so it gets through too.
        [$status, $preview] = http('GET', $base . '/about/?preview=' . http_preview_token());
        assert_eq(200, $status, 'a token preview is not blocked');
        assert_contains('cms-preview-bar', $preview);
    } finally {
        save_settings(['maintenance_mode' => false]);
        test_clear_cache_files();
    }
});

t('maintenance mode follows the language in the request path', function () use ($base) {
    $keys = ['locales', 'localized_site_settings', 'site_title', 'maintenance_mode', 'maintenance_message'];
    $old = [];

    foreach ($keys as $key) {
        $old[$key] = get_setting($key);
    }

    try {
        save_settings([
            'locales' => [
                ['code' => 'en', 'label' => 'English'],
                ['code' => 'sv', 'label' => 'Svenska'],
            ],
            'site_title' => 'Shared site title',
            'maintenance_mode' => true,
            'maintenance_message' => 'Shared maintenance message',
            'localized_site_settings' => [
                'sv' => [
                    'site_title' => 'Svensk webbplatstitel',
                    'maintenance_message' => 'Svenskt underhållsmeddelande',
                ],
            ],
        ]);
        test_clear_cache_files();

        [$status, $body] = http('GET', $base . '/about/', false);
        assert_eq(503, $status, 'the default site language is closed');
        assert_contains('<html lang="en">', $body, 'the default language is in the page');
        assert_contains('Shared site title', $body, 'the shared site title is used');
        assert_contains('Shared maintenance message', $body, 'the shared maintenance message is used');

        [$status, $body] = http('GET', $base . '/sv/about/', false);
        assert_eq(503, $status, 'the translated site is closed');
        assert_contains('<html lang="sv">', $body, 'the request language is in the page');
        assert_contains('Svensk webbplatstitel', $body, 'the localized site title is used');
        assert_contains('Svenskt underhållsmeddelande', $body, 'the localized maintenance message is used');
        assert_not_contains('Shared maintenance message', $body, 'the shared message is not used for Swedish');
    } finally {
        foreach ($old as $key => $value) {
            if ($value === null) {
                db()->prepare('DELETE FROM settings WHERE `key` = :key')->execute(['key' => $key]);
            } else {
                set_setting($key, $value);
            }
        }

        load_settings(true);
        test_clear_cache_files();
    }
});

t('the dashboard offers only what the signed-in role can open', function () use ($base) {
    // Something is waiting, so the tile would render for a role that may read it.
    db()->prepare("
        INSERT INTO form_submissions (form_type, data, status, created_at, updated_at)
        VALUES ('contact', '{}', 'new', :now, :now)
    ")->execute(['now' => time()]);

    // An author writes content but cannot open the forms inbox.
    db()->prepare("
        INSERT INTO users (username, email, password_hash, role, created_at)
        VALUES ('author-dashboard', 'author-dashboard@example.com', :hash, 'author', :now)
    ")->execute(['hash' => password_hash('secret-password', PASSWORD_DEFAULT), 'now' => time()]);

    // The tile, as opposed to the sidebar's per-form links.
    $inboxTile = 'href="' . url('admin/messages') . '"';

    http_login($base, 'author-dashboard', 'secret-password');
    [$status, $authorDashboard] = http('GET', $base . '/admin/dashboard');
    assert_eq(200, $status, 'the dashboard still opens for an author');
    assert_not_contains($inboxTile, $authorDashboard, 'an author is not offered an inbox that 403s');

    // The sidebar mirrors the page guard, so it lists nothing that 403s.
    $gatedLinks = [
        'admin/messages/?form='                 => 'the forms inbox',
        'href="' . url('admin/media') . '"'     => 'media',
        'href="' . url('admin/settings') . '"'  => 'settings',
        'href="' . url('admin/user') . '"'      => 'users',
        'href="' . url('admin/utilities') . '"' => 'utilities',
        'href="' . url('admin/taxonomy') . '?type=category"' => 'categories',
        'href="' . url('admin/taxonomy') . '?type=tag"'      => 'tags',
        'href="' . url('admin/activity') . '"'  => 'the activity log',
    ];

    foreach ($gatedLinks as $needle => $label) {
        assert_not_contains($needle, $authorDashboard, "an author sidebar must not link to {$label}");
    }

    // …and keeps the pages an author may open.
    assert_contains('href="' . url('admin/content') . '?type=', $authorDashboard, 'an author keeps the content links');
    assert_contains('href="' . url('admin/analytics') . '"', $authorDashboard, 'and analytics');

    // The same page for an administrator offers all of it, so the checks above
    // are not passing merely because nothing renders.
    http_login($base);
    [, $adminDashboard] = http('GET', $base . '/admin/dashboard');
    assert_contains($inboxTile, $adminDashboard, 'an administrator is offered the inbox');
    assert_contains('admin/messages/?form=', $adminDashboard, 'and the sidebar forms links');
    assert_contains('href="' . url('admin/settings') . '"', $adminDashboard, 'and settings');
    assert_contains('href="' . url('admin/media') . '"', $adminDashboard, 'and media');
    assert_contains('href="' . url('admin/user') . '"', $adminDashboard, 'and users');
});

t('a content package exports through Utilities', function () use ($base) {
    http_login($base);

    // The dialog is two download buttons and nothing else: no checkboxes, no zip.
    [$status, $dialog] = http('GET', $base . '/admin/utilities', true);

    assert_eq(200, $status);
    assert_contains('name="section" value="content"', $dialog, 'one button exports the content');
    assert_contains('name="section" value="settings"', $dialog, 'and one exports the settings');

    $token = http_csrf_token($base, '/admin/utilities');

    [$status, $body, $headers] = http('POST', $base . '/admin/utilities', true, [
        'utility_action' => 'export_package',
        '_token'         => $token,
        'section'        => 'content',
    ]);

    assert_eq(200, $status);
    assert_contains('Content-Disposition: attachment; filename="content.json"', $headers, 'the download is named for the format');

    $document = json_decode($body, true);
    assert_eq(1, $document['format'] ?? null, 'it is a versioned package');
    // Earlier tests add content of their own, so the demo is a floor, not the
    // exact total.
    assert_true(count($document['content'] ?? []) >= demo_content_count(), 'every content item travels');
    assert_true(is_array($document['forms'] ?? null), 'form definitions travel with the content');
    assert_contains('"slug": "contact"', $body, 'including the seeded forms');
    assert_contains('"path": "home"', $body, 'the demo pages are in there');
    assert_not_contains('"settings"', $body, 'and settings stay out of a content-only export');

    [$status, $settings, $settingsHeaders] = http('POST', $base . '/admin/utilities', true, [
        'utility_action' => 'export_package',
        '_token'         => $token,
        'section'        => 'settings',
    ]);

    assert_eq(200, $status);
    assert_contains('Content-Disposition: attachment; filename="settings.json"', $settingsHeaders);
    assert_contains('"site_title"', $settings);
    assert_contains('"homepage": "page:home"', $settings, 'the homepage travels by slug, not id');
    assert_not_contains('site_url', $settings, 'environment settings never travel');

    // A request that names neither document is refused rather than guessing.
    [$status] = http('POST', $base . '/admin/utilities', true, [
        'utility_action' => 'export_package',
        '_token'         => $token,
    ]);

    assert_eq(302, $status, 'an unnamed export lands back on the page');
});

t('the theme demo imports through the Utilities preview', function () use ($base) {
    http_login($base);

    // The dialog has to name its source before anything is previewed, because
    // uploading files replaces the demo rather than adding to it.
    [$status, $dialog] = http('GET', $base . '/admin/utilities', true);

    assert_eq(200, $status);
    assert_contains('id="package-import-source"', $dialog, 'the source is shown up front');
    assert_contains(
        'data-demo="' . e(admin_trans('utilities_import_source_demo_auto')) . '"',
        $dialog,
        'and the demo is the default source'
    );
    assert_contains(
        'data-files="' . e(admin_trans('utilities_import_source_files')) . '"',
        $dialog,
        'while chosen files are stated to replace it'
    );

    $token = http_csrf_token($base, '/admin/utilities');

    // Preview: the report renders on the page rather than redirecting.
    [$status, $page] = http('POST', $base . '/admin/utilities', true, [
        'utility_action' => 'import_preview',
        '_token'         => $token,
        'sections'       => ['content', 'settings'],
    ]);

    assert_eq(200, $status);
    // The report is admin markup, so compare decoded text. Every translation is
    // also embedded in the page as JSON, so the apply step is asserted by its
    // own markup rather than by its label.
    $text = html_entity_decode($page, ENT_QUOTES);
    assert_contains(admin_trans('utilities_import_source_demo'), $text, 'the source is named');
    assert_contains('Replaces ', $text, 'and the plan is spelled out');
    assert_contains('name="token"', $page, 'the apply step is offered');
    // The apply form repeats the sections, so it imports what was previewed.
    assert_contains('type="hidden" name="sections[]" value="content"', $page, 'the content section is carried over');
    assert_contains('type="hidden" name="sections[]" value="settings"', $page, 'and so is settings');

    // Settings are imported with content, so the site title is restored.
    db()->prepare("UPDATE settings SET value = 'Changed By Hand' WHERE key = 'site_title'")->execute();

    [$status] = http('POST', $base . '/admin/utilities', true, [
        'utility_action' => 'import_apply',
        '_token'         => $token,
        'sections'       => ['content', 'settings'],
        'token'          => '',
    ]);

    assert_eq(302, $status, 'applying lands back on the page with a toast');
    assert_eq('Awesome site', get_setting('site_title'), 'the package settings were applied');
    assert_eq(demo_content_count(), (int) db()->query("SELECT COUNT(*) FROM content")->fetchColumn(), 'and the content replaced');
});

t('an uploaded package is stashed, previewed and applied', function () use ($base) {
    http_login($base);

    // A one-page package, so the result is unmistakable.
    $upload = test_tmp_root() . '/package-upload.json';
    file_put_contents($upload, json_encode([
        'format'  => 1,
        'content' => [[
            'type'   => 'page',
            'path'   => 'from-the-upload',
            'title'  => 'From The Upload',
            'status' => 'published',
            'published_at' => time() - 10,
            'meta'   => ['description' => 'Uploaded through the Utilities page.'],
            'body'   => [],
        ]],
        'menus' => [],
    ], JSON_UNESCAPED_SLASHES));

    $token = http_csrf_token($base, '/admin/utilities');

    [$status, $page] = http('POST', $base . '/admin/utilities', true, [
        'utility_action' => 'import_preview',
        '_token'         => $token,
        'sections'       => ['content'],
        // The [] is what makes PHP build an array in $_FILES.
        'files[]'        => new CURLFile($upload, 'application/json', 'content.json'),
    ]);

    assert_eq(200, $status);
    $text = html_entity_decode($page, ENT_QUOTES);
    assert_contains(admin_trans('utilities_import_source_files', ['count' => 1]), $text, 'the upload is the source');

    if (!preg_match('/name="token" value="([a-f0-9]{24})"/', $page, $matches)) {
        throw new RuntimeException('the preview did not offer a token to apply');
    }

    assert_true((bool) glob(STORAGE_PATH . '/imports/' . $matches[1] . '/*.json'), 'the upload waits in storage/imports');

    [$status] = http('POST', $base . '/admin/utilities', true, [
        'utility_action' => 'import_apply',
        '_token'         => $token,
        'sections'       => ['content'],
        'token'          => $matches[1],
    ]);

    assert_eq(302, $status);

    $slugs = db()->query("SELECT slug FROM content ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
    assert_eq(['from-the-upload'], $slugs, 'the package replaced the content');

    $uploaded = db()->query("SELECT id, layout, header, footer FROM content WHERE slug = 'from-the-upload'")->fetch();

    assert_true(is_array($uploaded), 'the uploaded page exists');
    assert_true($uploaded['layout'] === null, 'an omitted layout is stored as null');
    assert_true($uploaded['header'] === null, 'an omitted header is stored as null');
    assert_true($uploaded['footer'] === null, 'an omitted footer is stored as null');

    $theme    = theme_config();
    $settings = load_settings();
    $type     = $theme['content_types']['page'] ?? [];
    $page     = load_content_by_id((int) $uploaded['id']);

    assert_eq(
        $type['default_layout'] ?? $settings['default_layout'] ?? $theme['defaults']['layout'],
        $page['layout'] ?? null,
        'the imported page resolves the default layout'
    );

    [$status, $uploadedPage] = http('GET', $base . '/from-the-upload', false);
    assert_eq(200, $status, 'a package page without a layout still renders');
    assert_contains('From The Upload', $uploadedPage);

    assert_true(form_definition('contact') !== null, 'a package without forms leaves the saved forms alone');
    assert_false(is_dir(STORAGE_PATH . '/imports/' . $matches[1]), 'and the stash was cleared');

    @unlink($upload);
});

t('a package this theme cannot render is refused in the preview', function () use ($base) {
    http_login($base);

    $upload = test_tmp_root() . '/package-bad.json';
    file_put_contents($upload, json_encode([
        'format'  => 1,
        'content' => [[
            'type'   => 'event',
            'path'   => 'launch-night',
            'title'  => 'Launch night',
            'status' => 'published',
            'meta'   => [],
            'body'   => [],
        ]],
    ]));

    $token = http_csrf_token($base, '/admin/utilities');

    [$status, $page] = http('POST', $base . '/admin/utilities', true, [
        'utility_action' => 'import_preview',
        '_token'         => $token,
        'sections'       => ['content'],
        'files[]'        => new CURLFile($upload, 'application/json', 'content.json'),
    ]);

    assert_eq(200, $status);
    $text = html_entity_decode($page, ENT_QUOTES);
    assert_contains(admin_trans('utilities_import_refused'), $text, 'the report refuses the import');
    assert_contains("Unknown content type 'event'", $text, 'and names what it does not have');
    assert_not_contains('name="token"', $page, 'so there is no apply step');
    assert_eq([], glob(STORAGE_PATH . '/imports/*/*.json') ?: [], 'and nothing is left stashed');

    @unlink($upload);
});

t('the history page diffs two versions and refuses another item\'s', function () use ($base) {
    http_login($base);

    $id = http_seed_content('history-diff-page', 'published', time());

    $snapshot = static fn(string $hero): array => [
        'title'        => 'Diff page',
        'status'       => 'published',
        'layout'       => null,
        'header'       => null,
        'footer'       => null,
        'meta'         => [],
        'body'         => [['type' => 'hero-section', 'props' => ['title' => $hero], 'children' => []]],
        'published_at' => null,
        'scheduled_at' => null,
    ];

    save_content_version($id, $snapshot('Old hero'), ['reason' => 'save', 'live' => false]);
    $older = list_content_versions($id)[0];

    save_content_version($id, $snapshot('New hero'), ['reason' => 'save', 'live' => false]);
    $newer = list_content_versions($id)[0];

    [$status, $body] = http(
        'GET',
        $base . '/admin/content/versions?type=page&id=' . $id . '&from=' . $older['id'] . '&to=' . $newer['id'],
        true
    );

    assert_eq(200, $status);
    assert_contains('diff-del', $body, 'removed lines are marked');
    assert_contains('diff-add', $body, 'added lines are marked');
    assert_contains('diff-same', $body, 'unchanged lines are shown muted');
    assert_contains('body[0] › title: Old hero', $body, 'the old value is shown');
    assert_contains('body[0] › title: New hero', $body, 'the new value is shown');
    assert_contains('name="from"', $body, 'the compare form lists both sides');

    // A version id belonging to another item is ignored, not resolved.
    $otherId = http_seed_content('history-diff-other', 'published', time());
    save_content_version($otherId, $snapshot('Other hero'), ['reason' => 'save', 'live' => false]);
    $otherVersion = list_content_versions($otherId)[0];

    [$status, $body] = http(
        'GET',
        $base . '/admin/content/versions?type=page&id=' . $id . '&from=' . $otherVersion['id'],
        true
    );

    assert_eq(200, $status);
    assert_not_contains('diff-del', $body, 'another item\'s version opens no diff');
    assert_not_contains('Other hero', $body, 'and its content never appears');

    delete_content_versions($id);
    delete_content_versions($otherId);
    db()->prepare('DELETE FROM content WHERE id = :id')->execute(['id' => $id]);
    db()->prepare('DELETE FROM content WHERE id = :id')->execute(['id' => $otherId]);
});

t('the utilities scans report orphaned media and dead links', function () use ($base) {
    http_login($base);

    $orphan = '2026/04/http0001';
    @mkdir(STORAGE_PATH . '/media/' . $orphan, 0777, true);
    file_put_contents(STORAGE_PATH . '/media/' . $orphan . '/x.jpg', 'xx');

    [$status, $body] = http('GET', $base . '/admin/utilities?scan=media', true);

    assert_eq(200, $status);
    assert_contains($orphan, $body, 'the orphan folder is listed');
    assert_contains('value="clean_media"', $body, 'and the repair is offered');

    $id = http_seed_content('http-broken-link', 'published', time());
    db()->prepare('UPDATE content SET body = :body WHERE id = :id')->execute([
        'body' => json_encode([['type' => 'cta-section', 'props' => ['title' => 'Go', 'text' => 't', 'url' => '/http-gone/', 'linktext' => 'Go'], 'children' => []]]),
        'id'   => $id,
    ]);

    [$status, $body] = http('GET', $base . '/admin/utilities?scan=links', true);

    assert_eq(200, $status);
    assert_contains('/http-gone/', $body, 'the dead link is listed');
    assert_contains('Http broken link', $body, 'with the content it lives in');

    // The repair removes the orphan folder and nothing else.
    $token = http_csrf_token($base, '/admin/utilities');
    http('POST', $base . '/admin/utilities', true, ['_token' => $token, 'utility_action' => 'clean_media']);

    assert_false(is_dir(STORAGE_PATH . '/media/' . $orphan), 'the orphan folder is gone');

    db()->prepare('DELETE FROM content WHERE id = :id')->execute(['id' => $id]);
});

t('the utilities page lists, downloads and deletes local backups', function () use ($base) {
    $timestamp = strtotime('2026-12-26 12:34:56 UTC');
    $name      = backup_local_filename($timestamp);
    $path      = backup_directory() . '/' . $name;
    $payload   = 'local-backup-payload';
    $outside   = STORAGE_PATH . '/backup-outside-test.txt';
    $editor    = 'backup-http-editor';

    @mkdir(backup_directory(), 0775, true);
    file_put_contents($path, $payload);
    touch($path, $timestamp);
    file_put_contents($outside, 'outside-secret');

    try {
        http_login($base);

        [$status, $page] = http('GET', $base . '/admin/utilities', true);
        assert_eq(200, $status);
        assert_contains($name, $page, 'the local backup is listed');
        assert_contains(format_local_datetime($timestamp, 'Y-m-d H:i'), $page, 'its date is shown');
        assert_contains(strlen($payload) . ' B', $page, 'its size is shown');
        assert_contains('name="backup_file" value="' . e($name) . '"', $page, 'the row posts the basename');

        [$status] = http('GET', $base . '/storage/backups/' . $name, false);
        assert_eq(403, $status, 'local backups are not publicly served');

        $token = http_csrf_token($base, '/admin/utilities');

        [$status, $body, $headers] = http('POST', $base . '/admin/utilities', true, [
            '_token'         => $token,
            'utility_action' => 'download_backup',
            'backup_file'    => $name,
        ]);
        assert_eq(200, $status, 'a local backup downloads');
        assert_contains('Content-Disposition: attachment; filename="' . $name . '"', $headers);
        assert_contains('Content-Type: application/zip', $headers);
        assert_eq($payload, $body, 'the download contains the stored file');

        // A posted path is never followed; only a generated basename resolves.
        $token = http_csrf_token($base, '/admin/utilities');
        [$status, $body] = http('POST', $base . '/admin/utilities', true, [
            '_token'         => $token,
            'utility_action' => 'download_backup',
            'backup_file'    => '../' . basename($outside),
        ]);
        assert_eq(302, $status, 'a traversal download is refused');
        assert_not_contains('outside-secret', $body);
        assert_true(is_file($outside), 'the traversal target is untouched');

        [$status] = http('POST', $base . '/admin/utilities', true, [
            '_token'         => $token,
            'utility_action' => 'delete_backup',
            'backup_file'    => '../' . basename($outside),
        ]);
        assert_eq(302, $status, 'a traversal delete is refused');
        assert_true(is_file($outside), 'the traversal target survives');

        $token = http_csrf_token($base, '/admin/utilities');
        [$status] = http('POST', $base . '/admin/utilities', true, [
            '_token'         => $token,
            'utility_action' => 'delete_backup',
            'backup_file'    => $name,
        ]);
        assert_eq(302, $status, 'deleting a local backup redirects back');
        assert_false(is_file($path), 'the local backup is deleted');

        // An editor may manage media but not Utilities, so neither action runs.
        file_put_contents($path, $payload);
        db()->prepare("
            INSERT OR IGNORE INTO users (username, email, password_hash, role, created_at)
            VALUES (:username, 'backup-http-editor@example.com', :hash, 'editor', :now)
        ")->execute([
            'username' => $editor,
            'hash'     => password_hash('backup-editor-pass', PASSWORD_DEFAULT),
            'now'      => time(),
        ]);

        http_login($base, $editor, 'backup-editor-pass');
        $token = http_csrf_token($base, '/admin/content?type=page');

        [$status] = http('POST', $base . '/admin/utilities', true, [
            '_token'         => $token,
            'utility_action' => 'download_backup',
            'backup_file'    => $name,
        ]);
        assert_eq(403, $status, 'an editor cannot download a local backup');
        assert_true(is_file($path), 'the refused download keeps the file');

        [$status] = http('POST', $base . '/admin/utilities', true, [
            '_token'         => $token,
            'utility_action' => 'delete_backup',
            'backup_file'    => $name,
        ]);
        assert_eq(403, $status, 'an editor cannot delete a local backup');
        assert_true(is_file($path), 'the refused delete keeps the file');
    } finally {
        http_login($base);
        @unlink($path);
        @unlink($outside);
        db()->prepare('DELETE FROM users WHERE username = :username')->execute(['username' => $editor]);
    }
});

t('the utilities restore flow restores data and signs the administrator out', function () use ($base) {
    if (!zip_available()) {
        return;
    }

    $oldKeep      = get_setting('backup_keep');
    $beforeNames  = array_column(backup_local_list(), 'name');
    $contentId    = 0;
    $mediaPath    = STORAGE_PATH . '/media/restore-http.jpg';
    $backupPath   = '';
    $slug         = 'restore-http-' . bin2hex(random_bytes(4));

    try {
        save_settings(['backup_keep' => 50]);

        $contentId = seed_content([
            'slug'         => $slug,
            'title'        => 'Restore HTTP original',
            'status'       => 'published',
            'published_at' => time() - 10,
        ]);
        file_put_contents($mediaPath, 'original-http-media');

        $backupTs   = time() + random_int(100000, 900000);
        $backupName = http_local_backup($backupTs);
        $backupPath = backup_local_path($backupName);

        assert_true($backupPath !== null, 'the source backup exists');

        db()->prepare('UPDATE content SET title = ? WHERE id = ?')
            ->execute(['Changed HTTP title', $contentId]);
        file_put_contents($mediaPath, 'changed-http-media');

        http_login($base);

        [$status, $page] = http('GET', $base . '/admin/utilities', true);
        assert_eq(200, $status);
        assert_contains('data-modal="restore-data"', $page, 'the restore dialog has an opener');
        assert_contains('id="restore-data"', $page, 'the restore dialog is rendered');

        $token = http_csrf_token($base, '/admin/utilities');
        [$status, $preview] = http('POST', $base . '/admin/utilities', true, [
            '_token'         => $token,
            'utility_action' => 'restore_preview',
            'restore_local'  => $backupName,
        ]);

        assert_eq(200, $status, 'the preview renders in the dialog');
        assert_contains(admin_trans('utilities_restore_confirm_title'), $preview, 'the confirmation is shown');
        assert_contains('value="restore_apply"', $preview, 'the confirmation posts the apply action');
        assert_contains('value="' . e($backupName) . '"', $preview, 'the selected backup travels in the form');
        assert_eq(
            'Changed HTTP title',
            db()->query('SELECT title FROM content WHERE id = ' . (int) $contentId)->fetchColumn(),
            'the preview changes nothing'
        );

        // Drop the test process connection before another process swaps the file.
        db_disconnect();

        $token = http_csrf_token($base, '/admin/utilities');
        [$status, , $headers] = http('POST', $base . '/admin/utilities', true, [
            '_token'         => $token,
            'utility_action' => 'restore_apply',
            'restore_source' => 'local',
            'restore_local'  => $backupName,
        ]);

        assert_eq(302, $status, 'the restore redirects to login');
        assert_contains('Location: ' . url('admin/login'), $headers, 'the redirect goes to the login page');

        [$status, $loginPage] = http('GET', $base . '/admin/login', true);
        assert_eq(200, $status, 'the login page loads after the restore');
        assert_contains(
            admin_trans('utilities_restore_done'),
            $loginPage,
            'the success toast is delivered to the login page'
        );

        [$status, , $headers] = http('GET', $base . '/admin/utilities', true);
        assert_eq(302, $status, 'the administrator is signed out');
        assert_contains('Location: ' . url('admin/login'), $headers);

        assert_eq(
            'Restore HTTP original',
            db()->query('SELECT title FROM content WHERE id = ' . (int) $contentId)->fetchColumn(),
            'the database returns to the backup'
        );
        assert_eq('original-http-media', file_get_contents($mediaPath), 'the media file returns');

        $afterNames = array_column(backup_local_list(), 'name');
        assert_true(
            count(array_diff($afterNames, $beforeNames)) >= 2,
            'the source and safety backups are in the local list'
        );
    } finally {
        http_login($base);
        db_disconnect();

        try {
            if ($contentId > 0) {
                db()->prepare('DELETE FROM content WHERE id = ?')->execute([$contentId]);
            }
        } catch (Throwable $exception) {
        }

        if ($oldKeep === null) {
            try {
                db()->prepare("DELETE FROM settings WHERE `key` = 'backup_keep'")->execute();
            } catch (Throwable $exception) {
            }
        } else {
            set_setting('backup_keep', $oldKeep);
        }

        load_settings(true);
        @unlink($mediaPath);
        @unlink(restore_lock_path());
        @unlink(backup_state_path());

        foreach (backup_local_list() as $backup) {
            if (!in_array($backup['name'], $beforeNames, true)) {
                @unlink($backup['path']);
            }
        }
    }
});

t('the utilities restore accepts an uploaded backup archive', function () use ($base) {
    if (!class_exists('ZipArchive') || !zip_available()) {
        return;
    }

    $beforeNames = array_column(backup_local_list(), 'name');
    $backupPath  = '';
    $token       = '';

    try {
        $backupTs   = time() + random_int(100000, 900000);
        $backupName = http_local_backup($backupTs);
        $backupPath = backup_local_path($backupName);

        assert_true($backupPath !== null, 'the source backup exists');

        http_login($base);
        $token = http_csrf_token($base, '/admin/utilities');
        [$status, $preview] = http('POST', $base . '/admin/utilities', true, [
            '_token'         => $token,
            'utility_action' => 'restore_preview',
            'restore_file'   => new CURLFile($backupPath, 'application/zip', 'restore-upload.zip'),
        ]);

        assert_eq(200, $status, 'the upload preview renders in the dialog');
        assert_contains(admin_trans('utilities_restore_confirm_title'), $preview, 'the confirmation is shown');
        assert_contains('restore-upload.zip', $preview, 'the uploaded name is shown');

        if (!preg_match('/name="restore_token" value="([a-f0-9]{24})"/', $preview, $matches)) {
            throw new RuntimeException('the upload confirmation did not include a restore token');
        }

        $token = $matches[1];
        assert_true(restore_stash_path($token) !== null, 'the uploaded archive waits for confirmation');
        assert_contains('value="upload"', $preview, 'the confirmation posts the upload source');
    } finally {
        if ($token !== '') {
            restore_stash_forget($token);
        }

        if ($backupPath !== '') {
            @unlink($backupPath);
        }

        foreach (backup_local_list() as $backup) {
            if (!in_array($backup['name'], $beforeNames, true)) {
                @unlink($backup['path']);
            }
        }
    }
});

t('the editor saves an item\'s taxonomy terms', function () use ($base) {
    http_login($base);

    $pdo = db();

    $term = static function (string $kind, string $slug) use ($pdo): int {
        $pdo->prepare("
            INSERT INTO taxonomy (taxonomy_type, content_type, name, slug, created_at, updated_at)
            VALUES (?, 'blog_post', ?, ?, ?, ?)
        ")->execute([$kind, ucfirst(str_replace('-', ' ', $slug)), $slug, time(), time()]);

        return (int) $pdo->lastInsertId();
    };

    $catA = $term('category', 'editor-term-a');
    $catB = $term('category', 'editor-term-b');
    $tag  = $term('tag', 'editor-term-tag');

    $pdo->prepare("
        INSERT INTO content (type, slug, title, status, body, meta, created_at, updated_at)
        VALUES ('blog_post', 'editor-term-post', 'Editor term post', 'published', '[]', '{}', ?, ?)
    ")->execute([time(), time()]);

    $id = (int) $pdo->lastInsertId();

    $token = http_csrf_token($base, '/admin/content/edit?id=' . $id . '&type=blog_post');

    // A category is one per item, so the second id is dropped; a tag keeps both.
    [$status] = http('POST', $base . '/admin/content/save', true, [
        '_token'     => $token,
        'id'         => $id,
        'type'       => 'blog_post',
        'title'      => 'Editor term post',
        'slug'       => 'editor-term-post',
        'status'     => 'published',
        'taxonomies' => [
            'category' => [$catA, $catB],
            'tag'      => [$tag],
        ],
    ]);

    assert_eq(302, $status, 'the save redirects');

    $links = $pdo->prepare("
        SELECT t.taxonomy_type, t.id
        FROM taxonomy_term_relationships r
        INNER JOIN taxonomy t ON t.id = r.taxonomy_id
        WHERE r.content_type = 'blog_post' AND r.content_id = ?
        ORDER BY t.taxonomy_type, t.id
    ");
    $links->execute([$id]);

    $byKind = [];

    foreach ($links->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $byKind[$row['taxonomy_type']][] = (int) $row['id'];
    }

    assert_eq([$catA], $byKind['category'] ?? [], 'a single-term taxonomy keeps only the first id');
    assert_eq([$tag], $byKind['tag'] ?? [], 'a many-term taxonomy keeps its terms');

    // The editor posts the generic field name for every declared taxonomy.
    [, $editor] = http('GET', $base . '/admin/content/edit?id=' . $id . '&type=blog_post');
    assert_contains('taxonomies[category]', $editor, 'the category control is generic');
    assert_contains('taxonomies[tag]', $editor, 'and so is the tag control');

    // A page offers no taxonomies, so the editor renders no control for it.
    [, $pageEditor] = http('GET', $base . '/admin/content/edit?type=page');
    assert_not_contains('name="taxonomies[', $pageEditor, 'a type with no taxonomies shows no controls');
});

t('taxonomy terms are shared across the content types that offer them', function () use ($base) {
    http_login($base);

    // A term with no content type at all: every type that offers the taxonomy
    // must be able to pick it. (Earlier tests replace the demo terms, so this
    // creates its own rather than relying on them.)
    $pdo = db();
    $pdo->prepare("
        INSERT INTO taxonomy (taxonomy_type, content_type, name, slug, created_at, updated_at)
        VALUES ('category', '', 'Shared Marker', 'shared-marker', ?, ?)
    ")->execute([time(), time()]);

    [, $portfolioEditor] = http('GET', $base . '/admin/content/edit?type=portfolio_item');
    assert_contains('Shared Marker', $portfolioEditor, 'a portfolio item is offered a shared category');

    [, $blogEditor] = http('GET', $base . '/admin/content/edit?type=blog_post');
    assert_contains('Shared Marker', $blogEditor, 'and so is a blog post');

    $pdo->prepare("DELETE FROM taxonomy WHERE slug = 'shared-marker'")->execute();
});

t('an editor saves a translation without changing the shared content', function () use ($base) {
    $oldLocales = get_setting('locales');
    $oldLocale  = current_locale();
    $id         = 0;

    set_setting('locales', [
        ['code' => 'en', 'label' => 'English'],
        ['code' => 'sv', 'label' => 'Svenska'],
    ]);
    locale_set_current('en');
    test_clear_cache_files();

    try {
        $id = seed_content([
            'slug'         => 'http-translation-base',
            'title'        => 'HTTP translation base',
            'status'       => 'published',
            'published_at' => time() - 20,
            'layout'       => 'blog',
            'meta'         => ['description' => 'Base description'],
            'body'         => [],
        ]);

        $before = load_content_by_id_admin($id);
        http_login($base);

        $editorPath = '/admin/content/edit?id=' . $id . '&type=page&locale=sv';
        $token      = http_csrf_token($base, $editorPath);

        [$status, $editor] = http('GET', $base . $editorPath, true);
        assert_eq(200, $status, 'the missing translation opens in the editor');
        assert_contains('name="locale" value="sv"', $editor);
        assert_contains('data-autosave="off"', $editor);
        assert_contains('value="HTTP translation base"', $editor, 'the default title is prefilled');
        assert_contains('value="http-translation-base"', $editor, 'and the default slug is prefilled');
        assert_contains('editor-locale-state', $editor, 'the missing tab is marked');
        assert_not_contains('admin/content/versions', $editor, 'Versions is hidden for a translation');
        assert_not_contains('<select name="status">', $editor, 'the shared status field is hidden');
        assert_not_contains('<select name="layout">', $editor, 'the shared layout field is hidden');
        assert_not_contains('<select name="parent_id">', $editor, 'the shared parent field is hidden');
        assert_not_contains('name="taxonomies[', $editor, 'shared taxonomies are hidden');

        $rowHtml = static function (string $html, int $contentId): string {
            $start = strpos($html, '<tr data-content-id="' . $contentId . '">');

            if ($start === false) {
                return '';
            }

            $end = strpos($html, '</tr>', $start);

            return $end === false ? '' : substr($html, $start, $end - $start);
        };

        $localeLink = url('admin/content/edit') . '?type=page&id=' . $id . '&locale=sv';

        [, $listBefore] = http('GET', $base . '/admin/content?type=page', true);
        $beforeRow = $rowHtml($listBefore, $id);

        assert_contains('badge-locale-missing', $beforeRow, 'the missing locale is marked in the list');
        assert_contains('1/2', $beforeRow, 'the list shows one of two languages complete');
        assert_contains('href="' . e($localeLink) . '"', $beforeRow, 'the missing locale links to its editor');

        [$status, $saveBody, $headers] = http('POST', $base . '/admin/content/save', true, [
            '_token'           => $token,
            'id'               => $id,
            'type'             => 'page',
            'locale'           => 'sv',
            'title'            => 'HTTP translation SV',
            'slug'             => 'http-translation-sv',
            'status'           => 'draft',
            'layout'           => 'landing',
            'parent_id'        => '1',
            'meta_description' => 'Translated description',
            'taxonomies'       => ['category' => ['999999']],
            'components'       => [[
                'type'     => 'hero-section',
                'props'    => ['title' => 'Translated hero', 'subtitle' => 'Translated subtitle'],
                'children' => [],
            ]],
        ]);

        assert_eq(302, $status, 'a translation save redirects');
        assert_contains('locale=sv', $headers, 'and returns to the same language');

        $translation = content_translation($id, 'sv');
        assert_true($translation !== null, 'the translation row is created');
        assert_eq('HTTP translation SV', $translation['title']);
        assert_eq('http-translation-sv', $translation['slug']);
        assert_eq('Translated description', $translation['meta']['description'] ?? null);

        $after = load_content_by_id_admin($id);

        foreach (['title', 'slug', 'status', 'layout', 'meta', 'body', 'published_at', 'updated_at'] as $field) {
            assert_eq($before[$field], $after[$field], "the shared {$field} is unchanged");
        }

        assert_eq(null, $after['parent_id'], 'the crafted parent did not change the shared parent');

        [$status, $editorAfter] = http('GET', $base . $editorPath, true);
        assert_eq(200, $status);
        assert_contains('value="HTTP translation SV"', $editorAfter, 'the saved translation reloads');
        assert_contains('value="http-translation-sv"', $editorAfter);
        assert_not_contains('editor-locale-state', $editorAfter, 'the tab is no longer marked missing');

        [$status, $page] = http('GET', $base . '/sv/http-translation-sv/', false);
        assert_eq(200, $status, 'the translation renders on the front end');
        assert_contains('HTTP translation SV', $page);
        assert_contains('Translated hero', $page);

        [$status, , $redirectHeaders] = http('GET', $base . '/sv/http-translation-base/', false);
        assert_eq(301, $status, 'the old fallback locale URL redirects');
        assert_contains('/sv/http-translation-sv/', $redirectHeaders);

        $sitemap = (string) @file_get_contents(STORAGE_PATH . '/sitemap.xml');
        assert_contains('sv/http-translation-sv', $sitemap, 'the translation save rebuilt the sitemap');

        $activity = db()->prepare("SELECT action, meta FROM activity_log WHERE action = 'content.translated' AND object_id = :id ORDER BY id DESC LIMIT 1");
        $activity->execute(['id' => $id]);
        $activityRow = $activity->fetch(PDO::FETCH_ASSOC) ?: [];

        assert_eq('content.translated', $activityRow['action'] ?? null);
        assert_contains('"locale":"sv"', (string) ($activityRow['meta'] ?? ''));

        [, $listAfter] = http('GET', $base . '/admin/content?type=page', true);
        $afterRow = $rowHtml($listAfter, $id);

        assert_contains('2/2', $afterRow, 'the list shows both languages complete');
        assert_not_contains('badge-locale-missing', $afterRow);
        assert_contains('href="' . e($localeLink) . '"', $afterRow);

        [$autosaveStatus, $autosaveBody] = http('POST', $base . '/admin/content/save', true, [
            '_token'   => $token,
            'autosave' => '1',
            'id'       => $id,
            'type'     => 'page',
            'locale'   => 'sv',
            'title'    => 'Should not autosave',
            'slug'     => 'http-translation-sv',
        ]);

        assert_eq(400, $autosaveStatus, 'translation autosave is refused');
        assert_not_contains('"ok":true', $autosaveBody);
        assert_eq('HTTP translation SV', content_translation($id, 'sv')['title'] ?? null, 'and changes nothing');
    } finally {
        db()->prepare("DELETE FROM redirects WHERE from_path LIKE 'sv/http-translation-%'")->execute();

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
        test_clear_cache_files();
    }
});

t('a locale URL renders its translation, falls back with noindex and leaves the default site alone', function () use ($base) {
    $oldLocales = get_setting('locales');
    $oldLocale  = current_locale();
    $oldHomepage = get_setting('homepage_id');
    $oldSiteUrl = get_setting('site_url');
    $translationId = 0;
    $homeTranslationId = 0;
    $pageId        = 0;
    $fallbackId    = 0;
    $homeId        = 0;

    test_clear_cache_files();

    set_setting('locales', [
        ['code' => 'en', 'label' => 'English'],
        ['code' => 'sv', 'label' => 'Svenska'],
    ]);
    locale_set_current('en');

    try {
        set_setting('site_url', 'https://example.com');

        $pageId = seed_content([
            'slug'         => 'locale-source',
            'title'        => 'Locale Source',
            'status'       => 'published',
            'published_at' => time() - 10,
        ]);
        $fallbackId = seed_content([
            'slug'         => 'locale-fallback',
            'title'        => 'Locale Fallback',
            'status'       => 'published',
            'published_at' => time() - 10,
        ]);
        $homeId = seed_content([
            'slug'         => 'locale-home',
            'title'        => 'Locale Home',
            'status'       => 'published',
            'published_at' => time() - 10,
        ]);
        set_setting('homepage_id', $homeId);

        $page = load_content_by_slug('locale-source');
        assert_true(is_array($page), 'the default source page resolves');

        $translationId = seed_content_translation((int) $page['id'], 'sv', [
            'title' => 'Locale Source SV',
            'slug'  => 'locale-source-sv',
            'meta'  => $page['meta'] ?? [],
            'body'  => $page['components'] ?? [],
        ]);

        test_clear_cache_files();

        [$status, $body] = http('GET', $base . '/sv/locale-source-sv/', false);
        assert_eq(200, $status, 'the translated URL serves');
        assert_contains("<html lang='sv'>", $body);
        assert_contains('Locale Source SV', $body);
        assert_not_contains("content='noindex, follow'", $body, 'an existing translation is indexable');
        assert_contains("rel='canonical' href='https://example.com/sv/locale-source-sv'", $body);
        assert_contains("link rel='alternate' hreflang='en' href='https://example.com/locale-source/'", $body);
        assert_contains("link rel='alternate' hreflang='sv' href='https://example.com/sv/locale-source-sv/'", $body);
        assert_contains("link rel='alternate' hreflang='x-default' href='https://example.com/locale-source/'", $body);
        assert_contains("<meta property='og:locale' content='sv'>", $body);
        assert_contains("<meta property='og:locale:alternate' content='en'>", $body);
        assert_contains('"inLanguage":"sv"', $body);

        [$status, $fallback] = http('GET', $base . '/sv/locale-fallback/', false);
        assert_eq(200, $status, 'a page without a translation still serves');
        assert_contains("<html lang='sv'>", $fallback);
        assert_contains('Locale Fallback', $fallback);
        assert_contains("<meta name='robots' content='noindex, follow'>", $fallback, 'fallback content is noindex');
        assert_contains("rel='canonical' href='https://example.com/locale-fallback'", $fallback, 'fallback canonical is the default URL');
        assert_not_contains("hreflang='", $fallback, 'fallback pages omit hreflang');
        assert_contains("<meta property='og:locale' content='sv'>", $fallback);
        assert_not_contains('og:locale:alternate', $fallback);

        [$status, $missing] = http('GET', $base . '/sv/locale-source/', false);
        assert_eq(404, $status, 'the default slug is not live under the locale when a translation slug exists');
        assert_contains("<html lang='sv'>", $missing, 'the 404 keeps the locale context');

        [$status, $home] = http('GET', $base . '/sv/', false);
        assert_eq(200, $status, 'the locale root serves the homepage');
        assert_contains("<html lang='sv'>", $home);
        assert_contains("<meta name='robots' content='noindex, follow'>", $home, 'a fallback homepage is noindex');
        assert_contains("rel='canonical' href='https://example.com/'", $home);

        $homeTranslationId = seed_content_translation($homeId, 'sv', [
            'title' => 'Locale Home SV',
            'slug'  => 'locale-home-sv',
        ]);
        test_clear_cache_files();

        [$status, $translatedHome] = http('GET', $base . '/sv/', false);
        assert_eq(200, $status, 'the translated locale root serves');
        assert_contains('Locale Home SV', $translatedHome);
        assert_not_contains("content='noindex, follow'", $translatedHome, 'a translated homepage is indexable');
        assert_contains("rel='canonical' href='https://example.com/sv/'", $translatedHome);
        assert_contains("link rel='alternate' hreflang='en' href='https://example.com/'", $translatedHome);
        assert_contains("link rel='alternate' hreflang='sv' href='https://example.com/sv/'", $translatedHome);
        assert_contains("link rel='alternate' hreflang='x-default' href='https://example.com/'", $translatedHome);
        assert_contains("<meta property='og:locale' content='sv'>", $translatedHome);
        assert_contains("<meta property='og:locale:alternate' content='en'>", $translatedHome);

        [$status, $default] = http('GET', $base . '/locale-source/', false);
        assert_eq(200, $status, 'the default URL is untouched');
        assert_contains("<html lang='en'>", $default);
        assert_contains('Locale Source', $default);
        assert_contains("rel='canonical' href='https://example.com/locale-source'", $default);
        assert_contains("link rel='alternate' hreflang='sv' href='https://example.com/sv/locale-source-sv/'", $default);
        assert_contains("<meta property='og:locale' content='en'>", $default);
        assert_contains("<meta property='og:locale:alternate' content='sv'>", $default);

        // Translation saves rebuild the stored sitemap; these seeded rows do
        // the same so the served XML is current.
        save_sitemap();

        [$status, $sitemap] = http('GET', $base . '/sitemap.xml', false);
        assert_eq(200, $status, 'the sitemap serves');
        assert_contains('<loc>https://example.com/sv/locale-source-sv/</loc>', $sitemap);
        assert_contains('<loc>https://example.com/sv/</loc>', $sitemap);
        assert_contains('hreflang="sv" href="https://example.com/sv/locale-source-sv/"', $sitemap);
        assert_not_contains('sv/locale-fallback', $sitemap, 'fallback locale URLs stay out of the sitemap');
    } finally {
        if ($translationId > 0) {
            db()->prepare("DELETE FROM content_translations WHERE id = :id")->execute(['id' => $translationId]);
        }
        if ($homeTranslationId > 0) {
            db()->prepare("DELETE FROM content_translations WHERE id = :id")->execute(['id' => $homeTranslationId]);
        }

        foreach ([$pageId, $fallbackId, $homeId] as $id) {
            if ($id > 0) {
                db()->prepare("DELETE FROM content WHERE id = :id")->execute(['id' => $id]);
            }
        }

        if ($oldHomepage === null) {
            db()->prepare("DELETE FROM settings WHERE `key` = 'homepage_id'")->execute();
        } else {
            set_setting('homepage_id', $oldHomepage);
        }

        if ($oldLocales === null) {
            db()->prepare("DELETE FROM settings WHERE `key` = 'locales'")->execute();
        } else {
            set_setting('locales', $oldLocales);
        }

        if ($oldSiteUrl === null) {
            db()->prepare("DELETE FROM settings WHERE `key` = 'site_url'")->execute();
        } else {
            set_setting('site_url', $oldSiteUrl);
        }

        locale_set_current($oldLocale);
        test_clear_cache_files();
    }
});

t('locale search returns translated results and excludes fallback pages', function () use ($base) {
    $oldLocales = get_setting('locales');
    $oldLocale  = current_locale();
    $postId     = 0;
    $fallbackId = 0;

    test_clear_cache_files();
    set_setting('locales', [
        ['code' => 'en', 'label' => 'English'],
        ['code' => 'sv', 'label' => 'Svenska'],
    ]);
    locale_set_current('en');

    try {
        $postId = seed_content([
            'type'         => 'blog_post',
            'slug'         => 'd6-search-base',
            'title'        => 'D6 Base Search Result',
            'status'       => 'published',
            'published_at' => time() - 20,
            'body'         => [[
                'type'     => 'quill-editor',
                'props'    => ['content' => '<p>D6BaseSearchMarker</p>'],
                'children' => [],
            ]],
        ]);
        search_index_content($postId);

        save_content_translation($postId, 'sv', [
            'title' => 'D6 Svensk Sökträff',
            'slug'  => 'd6-soktraff',
            'meta'  => ['description' => 'D6 Svensk Beskrivning'],
            'body'  => [[
                'type'     => 'quill-editor',
                'props'    => ['content' => '<p>D6TranslationSearchMarker</p>'],
                'children' => [],
            ]],
        ]);

        $fallbackId = seed_content([
            'type'         => 'page',
            'slug'         => 'd6-fallback-search',
            'title'        => 'D6 Fallback Search Result',
            'status'       => 'published',
            'published_at' => time() - 20,
            'body'         => [[
                'type'     => 'quill-editor',
                'props'    => ['content' => '<p>D6FallbackSearchMarker</p>'],
                'children' => [],
            ]],
        ]);
        search_index_content($fallbackId);

        [$status, $body] = http('GET', $base . '/sv/search?q=D6TranslationSearchMarker', false);
        assert_eq(200, $status, 'the locale search renders');
        assert_contains("<html lang='sv'>", $body);
        assert_contains('D6 Svensk Sökträff', $body, 'the translated title is shown');
        assert_contains('href="' . e(url('sv/blog/d6-soktraff')) . '"', $body, 'the translated result links to its locale URL');
        assert_not_contains('D6 Base Search Result', $body, 'the base title is not substituted');
        assert_not_contains('D6 Fallback Search Result', $body);
        assert_contains('action="' . e(locale_search_url('sv')) . '"', $body, 'the search form follows the locale');
        assert_contains("name='robots' content='noindex, follow'", $body, 'search pages stay out of the index');

        [, $headers] = http('GET', $base . '/sv/search?q=D6TranslationSearchMarker', false);
        assert_not_contains('X-Cache: HIT', $headers, 'locale search is not cached');

        [$status, $body] = http('GET', $base . '/sv/search?q=D6FallbackSearchMarker', false);
        assert_eq(200, $status);
        assert_not_contains('D6 Fallback Search Result', $body, 'a fallback page is absent from locale search');

        [$status, $body] = http('GET', $base . '/search?q=D6FallbackSearchMarker', false);
        assert_eq(200, $status, 'the default search is unchanged');
        assert_contains('D6 Fallback Search Result', $body, 'the default search still finds the page');
        assert_contains('href="' . e(url('d6-fallback-search')) . '"', $body, 'with its default URL');
        assert_contains('action="' . e(url('search')) . '"', $body, 'the default search form action is unchanged');
        assert_not_contains('D6 Svensk Sökträff', $body);

        [$status, $body] = http('GET', $base . '/search?q=D6TranslationSearchMarker', false);
        assert_eq(200, $status);
        assert_not_contains('D6 Svensk Sökträff', $body, 'default search does not use translated text');

        [$status, $page] = http('GET', $base . '/sv/blog/d6-soktraff/', false);
        assert_eq(200, $status);
        assert_contains('action="' . e(locale_search_url('sv')) . '"', $page, 'the header search form follows the locale');
    } finally {
        db()->prepare("DELETE FROM redirects WHERE from_path LIKE 'sv/blog/d6-search-%'")->execute();

        foreach ([$fallbackId, $postId] as $id) {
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
        test_clear_cache_files();
    }
});

t('locale search pagination links stay in the locale', function () use ($base) {
    $oldLocales = get_setting('locales');
    $oldLocale  = current_locale();
    $ids        = [];

    test_clear_cache_files();
    set_setting('locales', [
        ['code' => 'en', 'label' => 'English'],
        ['code' => 'sv', 'label' => 'Svenska'],
    ]);
    locale_set_current('en');

    try {
        for ($i = 1; $i <= 13; $i++) {
            $id = seed_content([
                'type'         => 'page',
                'slug'         => "d6-paged-base-{$i}",
                'title'        => "D6 Paged Base {$i}",
                'status'       => 'published',
                'published_at' => time() - 100 - $i,
                'body'         => [],
            ]);
            $ids[] = $id;

            $translationId = seed_content_translation($id, 'sv', [
                'title' => "D6 Paged Svensk {$i}",
                'slug'  => "d6-paged-sv-{$i}",
                'body'  => [[
                    'type'     => 'quill-editor',
                    'props'    => ['content' => '<p>D6PagedSearchMarker</p>'],
                    'children' => [],
                ]],
            ]);

            search_index_translation($translationId);
        }

        [$status, $body] = http('GET', $base . '/sv/search?q=D6PagedSearchMarker', false);
        assert_eq(200, $status);
        assert_contains('Sida 1 av 2', $body, 'the locale pager describes the page count');
        assert_contains(
            'href="' . e(locale_search_url('sv')) . '?q=D6PagedSearchMarker&amp;page=2"',
            $body,
            'the next page link stays under the locale search URL'
        );
    } finally {
        foreach ($ids as $id) {
            db()->prepare("DELETE FROM content_translations WHERE content_id = :id")->execute(['id' => $id]);
            db()->prepare("DELETE FROM content WHERE id = :id")->execute(['id' => $id]);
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

// D8: localized taxonomy prefixes, term slugs, archive content and fallbacks.
t('locale taxonomy archives use localized prefixes, slugs and fallbacks', function () use ($base) {
    $oldLocales  = get_setting('locales');
    $oldPrefixes = get_setting('taxonomy_prefixes');
    $oldSiteUrl  = get_setting('site_url');
    $oldLocale   = current_locale();
    $termId      = 0;
    $tagId       = 0;
    $postId      = 0;
    $translationId = 0;

    test_clear_cache_files();
    set_setting('locales', [
        ['code' => 'en', 'label' => 'English'],
        ['code' => 'sv', 'label' => 'Svenska'],
    ]);
    set_setting('taxonomy_prefixes', ['category' => ['sv' => 'kategori']]);
    set_setting('site_url', 'https://example.com');
    locale_set_current('en');

    try {
        $now = time();
        $pdo = db();
        $pdo->prepare("
            INSERT INTO taxonomy (taxonomy_type, content_type, name, slug, description, created_at, updated_at)
            VALUES ('category', '', 'D8 News', 'd8-news', '', :now, :now)
        ")->execute(['now' => $now]);
        $termId = (int) $pdo->lastInsertId();

        $pdo->prepare("
            INSERT INTO taxonomy (taxonomy_type, content_type, name, slug, description, created_at, updated_at)
            VALUES ('tag', '', 'D8 Tag', 'd8-tag', '', :now, :now)
        ")->execute(['now' => $now]);
        $tagId = (int) $pdo->lastInsertId();

        $postId = seed_content([
            'type'         => 'page',
            'slug'         => 'd8-news-post',
            'title'        => 'D8 Base Post',
            'status'       => 'published',
            'published_at' => $now - 100,
            'meta'         => ['description' => 'D8 archive page'],
            'body'         => [],
        ]);
        $pdo->prepare("
            INSERT OR IGNORE INTO taxonomy_term_relationships (content_type, content_id, taxonomy_id)
            VALUES ('page', :content_id, :taxonomy_id)
        ")->execute(['content_id' => $postId, 'taxonomy_id' => $termId]);

        $pdo->prepare("
            INSERT INTO taxonomy_translations (taxonomy_id, locale, name, slug, description, created_at, updated_at)
            VALUES (:id, 'sv', 'Nyheter', 'nyheter', 'Svenska nyheter', :now, :now)
        ")->execute(['id' => $termId, 'now' => time()]);

        $translationId = seed_content_translation($postId, 'sv', [
            'title' => 'D8 Nyheter Inlägg',
            'slug'  => 'd8-nyheter-inlagg',
            'meta'  => ['excerpt' => 'D8 archive excerpt'],
            'body'  => [],
        ]);

        [$status, $body] = http('GET', $base . '/sv/kategori/nyheter/', false);

        assert_eq(200, $status, 'the localized prefix and slug reach the archive');
        assert_contains('>Nyheter<', $body, 'the term name is localized');
        assert_contains('Typ: Kategori', $body, 'the taxonomy type uses the theme-localized label');
        assert_contains('D8 Nyheter Inlägg', $body, 'an item with a translation uses its localized title');
        assert_contains('class="site-locales"', $body, 'the archive gets a language switcher');
        assert_contains(
            'href="https://example.com/category/d8-news/"',
            $body,
            'the switcher links to the default archive'
        );
        assert_contains(
            'href="https://example.com/sv/kategori/nyheter/"',
            $body,
            'the current localized archive is in the switcher'
        );
        assert_contains("rel='canonical' href='https://example.com/sv/kategori/nyheter'", $body);
        assert_contains("link rel='alternate' hreflang='sv' href='https://example.com/sv/kategori/nyheter/'", $body);
        assert_contains("link rel='alternate' hreflang='en' href='https://example.com/category/d8-news/'", $body);
        assert_contains("link rel='alternate' hreflang='x-default' href='https://example.com/category/d8-news/'", $body);

        [$oldPrefixStatus] = http('GET', $base . '/sv/category/nyheter/', false);
        assert_eq(404, $oldPrefixStatus, 'the old shared prefix no longer reaches the archive');

        [$fallbackStatus, $fallback] = http('GET', $base . '/sv/tag/d8-tag/', false);

        assert_eq(200, $fallbackStatus, 'an untranslated term still has a fallback archive');
        assert_contains("content='noindex, follow'", $fallback, 'the fallback archive is noindex');
        assert_contains("rel='canonical' href='https://example.com/tag/d8-tag'", $fallback, 'it points at the default archive');
        assert_not_contains("hreflang='", $fallback, 'a fallback archive advertises no alternates');
        assert_contains('class="site-locales"', $fallback, 'the fallback archive switches languages too');
    } finally {
        if ($translationId > 0) {
            db()->prepare("DELETE FROM content_translations WHERE id = :id")->execute(['id' => $translationId]);
        }

        if ($termId > 0) {
            db()->prepare("DELETE FROM taxonomy_term_relationships WHERE taxonomy_id = :id")->execute(['id' => $termId]);
            db()->prepare("DELETE FROM taxonomy_translations WHERE taxonomy_id = :id AND locale = 'sv'")->execute(['id' => $termId]);
            db()->prepare("DELETE FROM taxonomy WHERE id = :id")->execute(['id' => $termId]);
        }

        if ($tagId > 0) {
            db()->prepare("DELETE FROM taxonomy_term_relationships WHERE taxonomy_id = :id")->execute(['id' => $tagId]);
            db()->prepare("DELETE FROM taxonomy WHERE id = :id")->execute(['id' => $tagId]);
        }

        if ($postId > 0) {
            db()->prepare("DELETE FROM taxonomy_term_relationships WHERE content_id = :id AND content_type = 'page'")->execute(['id' => $postId]);
            db()->prepare("DELETE FROM content WHERE id = :id")->execute(['id' => $postId]);
        }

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

        if ($oldSiteUrl === null) {
            db()->prepare("DELETE FROM settings WHERE `key` = 'site_url'")->execute();
        } else {
            set_setting('site_url', $oldSiteUrl);
        }

        locale_set_current($oldLocale);
        test_clear_cache_files();
    }
});

// Localized content-type prefixes, not just taxonomy prefixes.
t('content URLs use localized content-type prefixes', function () use ($base) {
    $oldLocales = get_setting('locales');
    $oldLocalizedPrefixes = get_setting('localized_content_prefixes');
    $oldSiteUrl = get_setting('site_url');
    $oldLocale  = current_locale();
    $postId = 0;
    $translationId = 0;

    test_clear_cache_files();
    set_setting('locales', [
        ['code' => 'en', 'label' => 'English'],
        ['code' => 'sv', 'label' => 'Svenska'],
    ]);
    set_setting('localized_content_prefixes', ['blog_post' => ['sv' => 'blogg']]);
    set_setting('site_url', 'https://example.com');
    site_origin(true);
    locale_set_current('en');

    try {
        $postId = seed_content([
            'type'         => 'blog_post',
            'slug'         => 'localized-prefix-post',
            'title'        => 'Localized Prefix Post',
            'status'       => 'published',
            'published_at' => time() - 50,
            'meta'         => ['excerpt' => 'Localized prefix excerpt'],
            'body'         => [],
        ]);
        $translationId = seed_content_translation($postId, 'sv', [
            'title' => 'Lokalt prefixinlägg',
            'slug'  => 'lokalt-prefix-inlagg',
            'meta'  => ['excerpt' => 'Svensk sammanfattning'],
            'body'  => [],
        ]);

        $baseRow = [
            'id'        => $postId,
            'type'      => 'blog_post',
            'slug'      => 'localized-prefix-post',
            'parent_id' => null,
        ];
        $translatedRow = [
            'id'        => $postId,
            'type'      => 'blog_post',
            'slug'      => 'lokalt-prefix-inlagg',
            'parent_id' => null,
        ];

        assert_eq(
            url('blog/localized-prefix-post'),
            content_url($baseRow, [], 'en'),
            'the default locale keeps the shared prefix'
        );
        assert_eq(
            url('sv/blogg/lokalt-prefix-inlagg'),
            content_url($translatedRow, [], 'sv'),
            'the Swedish URL uses the localized content-type prefix'
        );

        [$status, $body] = http('GET', $base . '/sv/blogg/lokalt-prefix-inlagg/', false);
        assert_eq(200, $status, 'the localized prefix resolves');
        assert_contains('Lokalt prefixinlägg', $body, 'the translation is served');

        [$oldPrefixStatus] = http('GET', $base . '/sv/blog/lokalt-prefix-inlagg/', false);
        assert_eq(404, $oldPrefixStatus, 'the shared prefix no longer reaches the item in Swedish');

        $sitemap = generate_sitemap();
        assert_contains('https://example.com/sv/blogg/lokalt-prefix-inlagg/', $sitemap, 'the sitemap uses the localized prefix');
        assert_contains('https://example.com/blog/localized-prefix-post/', $sitemap, 'the default URL is unchanged');

        assert_eq(
            url('sv/blogg/lokalt-prefix-inlagg'),
            search_item_url([
                'id'   => $postId,
                'type' => 'blog_post',
                'slug' => 'lokalt-prefix-inlagg',
            ], 'sv'),
            'search results use the localized content-type prefix'
        );
    } finally {
        if ($translationId > 0) {
            db()->prepare("DELETE FROM content_translations WHERE id = :id")->execute(['id' => $translationId]);
        }

        if ($postId > 0) {
            db()->prepare("DELETE FROM content WHERE id = :id")->execute(['id' => $postId]);
        }

        if ($oldLocalizedPrefixes === null) {
            db()->prepare("DELETE FROM settings WHERE `key` = 'localized_content_prefixes'")->execute();
        } else {
            set_setting('localized_content_prefixes', $oldLocalizedPrefixes);
        }

        if ($oldSiteUrl === null) {
            db()->prepare("DELETE FROM settings WHERE `key` = 'site_url'")->execute();
        } else {
            set_setting('site_url', $oldSiteUrl);
        }

        if ($oldLocales === null) {
            db()->prepare("DELETE FROM settings WHERE `key` = 'locales'")->execute();
        } else {
            set_setting('locales', $oldLocales);
        }

        locale_set_current($oldLocale);
        load_settings(true);
        test_clear_cache_files();
    }
});

t('the settings form saves a localized content-type prefix', function () use ($base) {
    $oldLocales = get_setting('locales');
    $oldLocalized = get_setting('localized_content_prefixes');
    $oldHomepage = get_setting('homepage_id');
    $oldLocale = current_locale();
    $pageId = 0;

    test_clear_cache_files();
    set_setting('locales', [
        ['code' => 'en', 'label' => 'English'],
        ['code' => 'sv', 'label' => 'Svenska'],
    ]);
    $pageId = seed_content([
        'type'         => 'page',
        'slug'         => 'settings-prefix-home',
        'title'        => 'Settings Prefix Home',
        'status'       => 'published',
        'published_at' => time() - 10,
    ]);
    set_setting('homepage_id', $pageId);
    locale_set_current('en');

    try {
        http_login($base);

        [$status, $page] = http('GET', $base . '/admin/settings', true);
        assert_eq(200, $status);

        $fields = http_settings_form_fields($page);
        assert_true(isset($fields['localized_prefix_blog_post_sv']), 'the localized content-type field is in the form');
        $fields['localized_prefix_blog_post_sv'] = 'blogg';

        [$status, , $headers] = http('POST', $base . '/admin/settings', true, $fields);
        assert_eq(302, $status, 'saving the settings redirects');
        assert_contains('Location:', $headers, 'the saved settings redirect back');

        load_settings(true);

        assert_eq(
            ['blog_post' => ['sv' => 'blogg']],
            get_setting('localized_content_prefixes'),
            'the localized content-type prefix is stored'
        );
        assert_eq(
            'sv/blogg/settings-post',
            content_path_for_locale([
                'id'        => 0,
                'type'      => 'blog_post',
                'slug'      => 'settings-post',
                'parent_id' => null,
            ], 'sv'),
            'the saved prefix is used in a Swedish content URL'
        );
    } finally {
        if ($oldLocalized === null) {
            db()->prepare("DELETE FROM settings WHERE `key` = 'localized_content_prefixes'")->execute();
        } else {
            set_setting('localized_content_prefixes', $oldLocalized);
        }

        if ($oldHomepage === null) {
            db()->prepare("DELETE FROM settings WHERE `key` = 'homepage_id'")->execute();
        } else {
            set_setting('homepage_id', $oldHomepage);
        }

        if ($pageId > 0) {
            db()->prepare("DELETE FROM content WHERE id = :id")->execute(['id' => $pageId]);
        }

        if ($oldLocales === null) {
            db()->prepare("DELETE FROM settings WHERE `key` = 'locales'")->execute();
        } else {
            set_setting('locales', $oldLocales);
        }

        locale_set_current($oldLocale);
        load_settings(true);
        test_clear_cache_files();
    }
});

t('the settings page saves the backup schedule and retention', function () use ($base) {
    $oldSchedule = get_setting('backup_schedule');
    $oldKeep     = get_setting('backup_keep');

    try {
        http_login($base);

        [$status, $page] = http('GET', $base . '/admin/settings', true);
        assert_eq(200, $status);
        assert_contains('name="backup_schedule"', $page, 'the backup schedule field is rendered');
        assert_contains('name="backup_keep"', $page, 'the backup retention field is rendered');
        assert_contains(admin_trans('settings_group_backups'), $page, 'the backups group is in the settings form');

        $fields = http_settings_form_fields($page);
        $fields['backup_schedule'] = 'daily';
        $fields['backup_keep']     = '3';

        [$status] = http('POST', $base . '/admin/settings', true, $fields);
        assert_eq(302, $status, 'saving the settings redirects');

        load_settings(true);
        assert_eq('daily', get_setting('backup_schedule'));
        assert_eq(3, get_setting('backup_keep'));
    } finally {
        foreach (['backup_schedule' => $oldSchedule, 'backup_keep' => $oldKeep] as $key => $value) {
            if ($value === null) {
                db()->prepare("DELETE FROM settings WHERE `key` = :key")->execute(['key' => $key]);
            } else {
                set_setting($key, $value);
            }
        }

        load_settings(true);
    }
});

t('the settings form does not echo or clear the saved SMTP password', function () use ($base) {
    $keys = [
        'mail_transport',
        'mail_host',
        'mail_port',
        'mail_encryption',
        'mail_username',
        'mail_password',
        'mail_from_address',
        'mail_from_name',
        'homepage_id',
    ];
    $settings = load_settings();
    $old = [];

    foreach ($keys as $key) {
        $old[$key] = array_key_exists($key, $settings) ? $settings[$key] : null;
    }

    $pageId = seed_content([
        'type'         => 'page',
        'slug'         => 'settings-mail-home',
        'title'        => 'Settings Mail Home',
        'status'       => 'published',
        'published_at' => time() - 10,
    ]);

    save_settings([
        'mail_transport'  => 'smtp',
        'mail_host'       => 'smtp.example.com',
        'mail_port'       => 587,
        'mail_encryption' => 'starttls',
        'mail_username'   => 'smtp-user',
        'mail_password'   => 'super-secret-smtp-password',
        'homepage_id'     => $pageId,
    ]);

    try {
        http_login($base);

        [$status, $page] = http('GET', $base . '/admin/settings', true);
        assert_eq(200, $status);
        assert_not_contains('super-secret-smtp-password', $page, 'the stored password is never rendered');
        assert_contains('name="mail_password"', $page, 'the password field is present');
        assert_contains('type="password"', $page, 'the password field uses a password input');
        assert_contains('name="mail_transport"', $page, 'the email transport field is rendered');
        assert_contains('name="mail_host"', $page, 'the SMTP host field is rendered');
        assert_contains('name="settings_action" value="mail_test"', $page, 'the test email action is offered');

        $fields = http_settings_form_fields($page);
        assert_eq('', $fields['mail_password'] ?? null, 'the password field is blank');

        [$status] = http('POST', $base . '/admin/settings', true, $fields);
        assert_eq(302, $status, 'the settings save redirects');

        load_settings(true);
        assert_eq('super-secret-smtp-password', get_setting('mail_password'), 'a blank password field keeps the saved value');
    } finally {
        foreach ($old as $key => $value) {
            if ($value === null) {
                db()->prepare('DELETE FROM settings WHERE `key` = :key')->execute(['key' => $key]);
            } else {
                set_setting($key, $value);
            }
        }

        if ($pageId > 0) {
            db()->prepare('DELETE FROM content WHERE id = :id')->execute(['id' => $pageId]);
        }

        load_settings(true);
        test_clear_cache_files();
    }
});

t('the settings page sends a test email with the saved settings', function () use ($base) {
    $keys = [
        'mail_transport',
        'mail_host',
        'mail_port',
        'mail_encryption',
        'mail_username',
        'mail_password',
        'mail_from_address',
        'mail_from_name',
        'site_title',
        'site_url',
        'contact_email',
    ];
    $settings = load_settings();
    $old = [];

    foreach ($keys as $key) {
        $old[$key] = array_key_exists($key, $settings) ? $settings[$key] : null;
    }

    save_settings([
        'mail_transport'    => 'mail',
        'mail_host'         => '',
        'mail_port'         => 587,
        'mail_encryption'   => 'starttls',
        'mail_username'     => '',
        'mail_password'     => '',
        'mail_from_address' => '',
        'mail_from_name'    => '',
        'site_title'        => 'Test Site',
        'site_url'          => 'https://example.com',
        'contact_email'     => 'contact@example.com',
    ]);
    $logFile = STORAGE_PATH . '/logs/forms.log';
    @unlink($logFile);

    try {
        http_login($base);
        $token = http_csrf_token($base, '/admin/settings');

        [$status] = http('POST', $base . '/admin/settings', true, [
            '_token'              => $token,
            'settings_action'     => 'mail_test',
            'mail_test_recipient' => 'not-an-address',
        ]);
        assert_eq(302, $status, 'an invalid recipient redirects with an error');
        assert_false(is_file($logFile), 'an invalid recipient sends nothing');

        [$status] = http('POST', $base . '/admin/settings', true, [
            '_token'              => $token,
            'settings_action'     => 'mail_test',
            'mail_test_recipient' => 'recipient@example.com',
        ]);
        assert_eq(302, $status, 'the test mail action redirects');

        $log = (string) @file_get_contents($logFile);
        assert_contains('recipient@example.com', $log, 'the test message goes to the recipient');
        assert_contains('From: Test Site <contact@example.com>', $log, 'the test uses the saved From address');
    } finally {
        foreach ($old as $key => $value) {
            if ($value === null) {
                db()->prepare('DELETE FROM settings WHERE `key` = :key')->execute(['key' => $key]);
            } else {
                set_setting($key, $value);
            }
        }

        load_settings(true);
        test_clear_cache_files();
        @unlink($logFile);
    }
});

// D8: the taxonomy editor exposes and saves per-locale term fields.
t('the taxonomy editor saves a translation', function () use ($base) {
    $oldLocales = get_setting('locales');
    $oldLocale  = current_locale();
    $termId     = 0;

    test_clear_cache_files();
    set_setting('locales', [
        ['code' => 'en', 'label' => 'English'],
        ['code' => 'sv', 'label' => 'Svenska'],
    ]);
    locale_set_current('en');

    try {
        db()->prepare("
            INSERT INTO taxonomy (taxonomy_type, content_type, name, slug, description, created_at, updated_at)
            VALUES ('category', '', 'D8 Admin Term', 'd8-admin-term', '', :now, :now)
        ")->execute(['now' => time()]);
        $termId = (int) db()->lastInsertId();

        http_login($base);

        [$status, $page] = http('GET', $base . '/admin/taxonomy/edit?type=category&id=' . $termId, true);
        assert_eq(200, $status);
        assert_contains('name="translations[sv][name]"', $page, 'the editor exposes the translation fields');
        assert_contains('name="translations[sv][slug]"', $page, 'including the localized slug');
        assert_contains('data-language-tab="en"', $page, 'the default language is a tab');
        assert_contains('data-language-tab="sv"', $page, 'the translation language is a tab');
        assert_contains('taxonomy-language-panel-sv', $page, 'the translation panel is present');

        if (!preg_match('/name="_token" value="([^"]+)"/', $page, $matches)) {
            throw new RuntimeException('the taxonomy editor did not contain a CSRF token');
        }

        [$status] = http('POST', $base . '/admin/taxonomy/save?type=category', true, [
            '_token'       => $matches[1],
            'id'           => $termId,
            'name'         => 'D8 Admin Term',
            'slug'         => 'd8-admin-term',
            'description'  => 'D8 admin description',
            'translations' => [
                'sv' => [
                    'name'        => 'D8 Admin Svensk',
                    'slug'        => 'd8-admin-sv',
                    'description' => 'Svensk beskrivning',
                ],
            ],
        ]);

        assert_eq(302, $status, 'the save redirects');

        $translation = taxonomy_translation($termId, 'sv');
        assert_true($translation !== null, 'the translation is stored');
        assert_eq('D8 Admin Svensk', $translation['name'] ?? null);
        assert_eq('d8-admin-sv', $translation['slug'] ?? null);
    } finally {
        db()->exec("DELETE FROM redirects WHERE from_path LIKE '%d8-admin%' OR to_path LIKE '%d8-admin%'");

        if ($termId > 0) {
            db()->prepare("DELETE FROM taxonomy_translations WHERE taxonomy_id = :id")->execute(['id' => $termId]);
            db()->prepare("DELETE FROM taxonomy WHERE id = :id")->execute(['id' => $termId]);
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

t('the settings page renders per-locale taxonomy prefix fields', function () use ($base) {
    $oldLocales  = get_setting('locales');
    $oldPrefixes = get_setting('taxonomy_prefixes');
    $oldLocalized = get_setting('localized_site_settings');
    $oldLocalizedImages = get_setting('localized_default_og_images');
    $oldLocale   = current_locale();

    set_setting('locales', [
        ['code' => 'en', 'label' => 'English'],
        ['code' => 'sv', 'label' => 'Svenska'],
    ]);
    set_setting('taxonomy_prefixes', ['category' => ['sv' => 'kategori']]);
    set_setting('localized_site_settings', [
        'sv' => [
            'site_title'       => 'Delad webbplats',
            'site_description' => 'Svensk beskrivning',
            'seo_title_suffix' => '| Svensk',
            'consent_banner_text' => 'Svensk samtyckestext',
            'consent_accept_label' => 'Acceptera',
            'consent_decline_label' => 'Avböj',
            'consent_policy_label' => 'Integritetspolicy',
            'consent_policy_url' => '/sv/integritet/',
            'consent_settings_label' => 'Cookieval',
            'maintenance_message' => 'Svensk underhållstext',
        ],
    ]);
    set_setting('localized_default_og_images', [
        'sv' => 'https://example.com/svensk-og.jpg',
    ]);
    locale_set_current('en');

    try {
        http_login($base);

        [$status, $page] = http('GET', $base . '/admin/settings', true);

        assert_eq(200, $status);
        assert_contains('name="taxonomy_prefix_category_sv"', $page, 'the taxonomy and locale have a field');
        assert_contains('value="kategori"', $page, 'the stored override is shown');
        assert_contains('Leave blank to use the theme default (category).', $page, 'the theme default is explained');
        assert_contains('name="localized_site_title_sv"', $page, 'the site title has a localized field');
        assert_contains('name="localized_site_description_sv"', $page, 'so does the site description');
        assert_contains('name="localized_seo_title_suffix_sv"', $page, 'the title suffix has one too');
        assert_contains('name="localized_default_og_image_sv"', $page, 'and the default social image');
        assert_contains('name="localized_consent_banner_text_sv"', $page, 'the consent banner has a localized field');
        assert_contains('name="localized_consent_accept_label_sv"', $page, 'the accept label has one too');
        assert_contains('name="localized_consent_policy_url_sv"', $page, 'the policy URL has one too');
        assert_contains('name="localized_maintenance_message_sv"', $page, 'the maintenance message has one too');
        assert_contains('value="Delad webbplats"', $page, 'the stored localized value is shown');
        assert_contains('Svensk samtyckestext', $page, 'the stored localized consent value is shown');
        assert_contains('Svensk underhållstext', $page, 'the stored localized maintenance message is shown');
        assert_contains('Site title and SEO', $page, 'the identity group is labelled');
        assert_contains('data-language-tab="en"', $page, 'the default language is a tab');
        assert_contains('data-language-tab="sv"', $page, 'the translated language is a tab');
        assert_contains('data-language-panel="sv"', $page, 'the Swedish panel is present');
        assert_contains('data-language-storage-key="settings-consent-language"', $page, 'Consent has its own language tabs');
        assert_contains('data-language-storage-key="settings-maintenance-language"', $page, 'Maintenance has its own language tabs');
        assert_contains('name="consent_header_scripts"', $page, 'the consent scripts are present');
        assert_eq(1, substr_count($page, 'name="consent_header_scripts"'), 'the shared consent scripts are rendered once');
        assert_eq(1, substr_count($page, 'name="maintenance_mode"'), 'the shared maintenance switch is rendered once');
        assert_contains('data-language-storage-key="settings-urls-language"', $page, 'the URL prefixes have their own language tabs');
        assert_contains('id="settings-urls-panel-en"', $page, 'the URL prefixes have a default-language panel');
        assert_contains('id="settings-urls-panel-sv"', $page, 'the URL prefixes have a Swedish panel');
        assert_eq(1, substr_count($page, 'name="prefix_page"'), 'shared content-type prefixes are rendered once');
        $urlPanelStart = strpos($page, 'id="settings-urls-panel-sv"');
        $urlPanelEnd = $urlPanelStart !== false ? strpos($page, '</fieldset>', $urlPanelStart) : false;
        assert_true($urlPanelStart !== false && $urlPanelEnd !== false, 'the Swedish URL prefix panel closes');
        $urlPanelHtml = substr($page, (int) $urlPanelStart, (int) $urlPanelEnd - (int) $urlPanelStart);
        assert_contains('name="localized_prefix_blog_post_sv"', $urlPanelHtml, 'the Swedish content-type prefix is in the Swedish panel');
        assert_contains('name="taxonomy_prefix_category_sv"', $urlPanelHtml, 'the Swedish taxonomy prefix is in the same panel');
        assert_not_contains('name="prefix_page"', $urlPanelHtml, 'the shared content-type prefix stays in the default panel');
        assert_contains('name="taxonomy_prefix_category_en"', $page, 'the default-locale taxonomy prefix is rendered');
        assert_contains('name="taxonomy_prefix_category_sv"', $page, 'the translated taxonomy prefix is rendered');
    } finally {
        if ($oldLocalizedImages === null) {
            db()->prepare("DELETE FROM settings WHERE `key` = 'localized_default_og_images'")->execute();
        } else {
            set_setting('localized_default_og_images', $oldLocalizedImages);
        }

        if ($oldLocalized === null) {
            db()->prepare("DELETE FROM settings WHERE `key` = 'localized_site_settings'")->execute();
        } else {
            set_setting('localized_site_settings', $oldLocalized);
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
    }
});

t('the settings page saves localized consent and maintenance text', function () use ($base) {
    $oldLocales   = get_setting('locales');
    $oldLocalized = get_setting('localized_site_settings');
    $oldLocale    = current_locale();

    set_setting('locales', [
        ['code' => 'en', 'label' => 'English'],
        ['code' => 'sv', 'label' => 'Svenska'],
    ]);
    set_setting('localized_site_settings', []);
    locale_set_current('en');
    load_settings(true);

    try {
        http_login($base);

        [$status, $page] = http('GET', $base . '/admin/settings', true);
        assert_eq(200, $status);

        $fields = http_settings_form_fields($page);
        $fields['localized_consent_banner_text_sv'] = 'Svensk samtyckestext';
        $fields['localized_consent_accept_label_sv'] = 'Acceptera';
        $fields['localized_consent_decline_label_sv'] = 'Avböj';
        $fields['localized_consent_policy_label_sv'] = 'Integritetspolicy';
        $fields['localized_consent_policy_url_sv'] = '/sv/integritet/';
        $fields['localized_consent_settings_label_sv'] = 'Cookieval';
        $fields['localized_maintenance_message_sv'] = 'Svensk underhållstext';

        [$status] = http('POST', $base . '/admin/settings', true, $fields);
        assert_eq(302, $status, 'saving the localized text redirects');

        load_settings(true);
        $localized = get_setting('localized_site_settings');

        assert_eq('Svensk samtyckestext', $localized['sv']['consent_banner_text'] ?? null);
        assert_eq('Acceptera', $localized['sv']['consent_accept_label'] ?? null);
        assert_eq('Avböj', $localized['sv']['consent_decline_label'] ?? null);
        assert_eq('Integritetspolicy', $localized['sv']['consent_policy_label'] ?? null);
        assert_eq('/sv/integritet/', $localized['sv']['consent_policy_url'] ?? null);
        assert_eq('Cookieval', $localized['sv']['consent_settings_label'] ?? null);
        assert_eq('Svensk underhållstext', $localized['sv']['maintenance_message'] ?? null);
    } finally {
        if ($oldLocalized === null) {
            db()->prepare("DELETE FROM settings WHERE `key` = 'localized_site_settings'")->execute();
        } else {
            set_setting('localized_site_settings', $oldLocalized);
        }

        if ($oldLocales === null) {
            db()->prepare("DELETE FROM settings WHERE `key` = 'locales'")->execute();
        } else {
            set_setting('locales', $oldLocales);
        }

        locale_set_current($oldLocale);

        load_settings(true);
        test_clear_cache_files();
    }
});

t('the settings page saves and validates a localized date format', function () use ($base) {
    $oldLocales   = get_setting('locales');
    $oldLocalized = get_setting('localized_site_settings');
    $oldFormat    = get_setting('date_format');
    $localeWasSet = array_key_exists('cms_current_locale', $GLOBALS);
    $oldLocale    = current_locale();

    set_setting('locales', [
        ['code' => 'en', 'label' => 'English'],
        ['code' => 'sv', 'label' => 'Svenska'],
    ]);
    set_setting('localized_site_settings', []);
    set_setting('date_format', 'F j, Y');
    locale_set_current('en');
    load_settings(true);

    try {
        http_login($base);

        [$status, $page] = http('GET', $base . '/admin/settings', true);
        assert_eq(200, $status);
        assert_contains('name="localized_date_format_sv"', $page, 'the date format has a localized field');

        $fields = http_settings_form_fields($page);
        $fields['localized_date_format_sv'] = 'Y.m.d';

        [$status] = http('POST', $base . '/admin/settings', true, $fields);
        assert_eq(302, $status, 'saving a localized date format redirects');

        load_settings(true);
        $localized = get_setting('localized_site_settings');
        assert_eq('Y.m.d', $localized['sv']['date_format'] ?? null, 'the localized date format is saved');

        [$status, $page] = http('GET', $base . '/admin/settings', true);
        assert_eq(200, $status);
        assert_contains('value="Y.m.d"', $page, 'the saved localized format is shown');

        $fields = http_settings_form_fields($page);
        $fields['localized_date_format_sv'] = str_repeat('Y', 41);

        [$status, , $headers] = http('POST', $base . '/admin/settings', true, $fields);
        assert_eq(302, $status, 'an invalid localized date format redirects');

        [$status, $retry] = http_follow_redirect($base, $headers);
        assert_eq(200, $status);
        assert_contains(admin_trans('settings_error_date_format'), $retry, 'the validation message is shown');

        load_settings(true);
        $localized = get_setting('localized_site_settings');
        assert_eq('Y.m.d', $localized['sv']['date_format'] ?? null, 'the invalid value is not saved');
    } finally {
        if ($oldLocalized === null) {
            db()->prepare("DELETE FROM settings WHERE `key` = 'localized_site_settings'")->execute();
        } else {
            set_setting('localized_site_settings', $oldLocalized);
        }

        if ($oldFormat === null) {
            db()->prepare("DELETE FROM settings WHERE `key` = 'date_format'")->execute();
        } else {
            set_setting('date_format', $oldFormat);
        }

        if ($oldLocales === null) {
            db()->prepare("DELETE FROM settings WHERE `key` = 'locales'")->execute();
        } else {
            set_setting('locales', $oldLocales);
        }

        if ($localeWasSet) {
            locale_set_current($oldLocale);
        } else {
            unset($GLOBALS['cms_current_locale']);
        }

        load_settings(true);
        test_clear_cache_files();
    }
});

t('search and 404 pages get language switchers', function () use ($base) {
    $oldLocales = get_setting('locales');
    $oldSiteUrl = get_setting('site_url');
    $oldLocale  = current_locale();

    test_clear_cache_files();
    set_setting('locales', [
        ['code' => 'en', 'label' => 'English'],
        ['code' => 'sv', 'label' => 'Svenska'],
    ]);
    set_setting('site_url', 'https://example.com');
    locale_set_current('en');

    try {
        $params = http_build_query([
            'q'        => 'needle',
            'type'     => 'page',
            'taxonomy' => ['category' => 'news'],
        ]);

        [$status, $search] = http('GET', $base . '/sv/search?' . $params, false);

        assert_eq(200, $status);
        assert_contains('class="site-locales"', $search, 'the search page has a language switcher');
        assert_contains(
            'href="' . e(absolute_url(locale_search_url('en')) . '?' . $params) . '"',
            $search,
            'the default-language search link keeps the query and filters'
        );
        assert_contains(
            'href="' . e(absolute_url(locale_search_url('sv')) . '?' . $params) . '"',
            $search,
            'the Swedish search link keeps them too'
        );

        [$status, $missing] = http('GET', $base . '/sv/no-such-page-d9/', false);

        assert_eq(404, $status);
        assert_contains('class="site-locales"', $missing, 'a 404 page has a language switcher');
    } finally {
        if ($oldSiteUrl === null) {
            db()->prepare("DELETE FROM settings WHERE `key` = 'site_url'")->execute();
        } else {
            set_setting('site_url', $oldSiteUrl);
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

t('search result type labels follow theme language keys', function () use ($base) {
    $oldLocales = get_setting('locales');
    $oldLocale  = current_locale();
    $contentId  = 0;

    set_setting('locales', [
        ['code' => 'en', 'label' => 'English'],
        ['code' => 'sv', 'label' => 'Svenska'],
    ]);
    locale_set_current('en');

    try {
        $contentId = seed_content([
            'type'         => 'page',
            'slug'         => 'd9-search-label',
            'title'        => 'D9 Search Label',
            'status'       => 'published',
            'published_at' => time() - 10,
            'body'         => [[
                'type'     => 'quill-editor',
                'props'    => ['content' => '<p>D9TypeLabelMarker</p>'],
                'children' => [],
            ]],
        ]);
        seed_content_translation($contentId, 'sv', [
            'title' => 'D9 Sök Etikett',
            'slug'  => 'd9-sok-etikett',
            'meta'  => [],
            'body'  => [[
                'type'     => 'quill-editor',
                'props'    => ['content' => '<p>D9TypeLabelMarker</p>'],
                'children' => [],
            ]],
        ]);
        search_reindex_all();
        test_clear_cache_files();

        [$status, $sv] = http('GET', $base . '/sv/search?q=D9TypeLabelMarker', false);
        assert_eq(200, $status);
        assert_contains('class="search-type">Sida</span>', $sv, 'the Swedish content type label is used');

        [$status, $en] = http('GET', $base . '/search?q=D9TypeLabelMarker', false);
        assert_eq(200, $status);
        assert_contains('class="search-type">Page</span>', $en, 'the default label is used in English');
    } finally {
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
        test_clear_cache_files();
        search_reindex_all();
    }
});

t('the media editor saves localized alt text, description and caption', function () use ($base) {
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
                               sizes_json, formats_json, lqip_base64, alt_text, description, caption,
                               created_at, updated_at)
            VALUES ('d11-localized.jpg', '2026/12/d11local', 'image/jpeg', 100, 10, 10,
                    '{}', '{}', NULL, 'Shared alt', 'Shared description', 'Shared caption', ?, ?)
        ")->execute([$now, $now]);
        $mediaId = (int) db()->lastInsertId();

        http_login($base);

        [$status, $page] = http('GET', $base . '/admin/media', true);

        assert_eq(200, $status);
        assert_contains('name="translations[sv][alt_text]"', $page, 'the localized alt field is rendered');
        assert_contains('name="translations[sv][description]"', $page, 'so is the localized description');
        assert_contains('name="translations[sv][caption]"', $page, 'so is the localized caption');
        assert_contains('name="caption"', $page, 'the shared caption field is rendered');
        assert_contains('data-language-tab="en"', $page, 'the default language is a tab');
        assert_contains('data-language-tab="sv"', $page, 'the translation language is a tab');
        assert_contains('media-language-panel-sv', $page, 'the translation panel is present');

        $token = http_csrf_token($base, '/admin/media');

        [$status] = http('POST', $base . '/admin/media/save', true, [
            '_token'      => $token,
            'replace_id'  => $mediaId,
            'alt_text'    => 'Shared alt',
            'description' => 'Shared description',
            'caption'     => 'Shared caption',
            'translations' => [
                'sv' => [
                    'alt_text'    => 'Svensk alt',
                    'description' => 'Svensk beskrivning',
                    'caption'     => 'Svensk bildtext',
                ],
            ],
        ]);

        assert_eq(302, $status, 'saving media metadata redirects back');
        $localized = media_with_locale(media_by_id($mediaId), 'sv');
        assert_eq('Svensk alt', $localized['alt_text']);
        assert_eq('Svensk beskrivning', $localized['description']);
        assert_eq('Svensk bildtext', $localized['caption']);

        [$status, $mediaPage] = http('GET', $base . '/admin/media?q=d11-localized', true);
        assert_eq(200, $status);
        assert_contains('Svensk bildtext', $mediaPage, 'the saved caption reaches the inspector data');

        [$status, $searchPage] = http('GET', $base . '/admin/media?q=' . rawurlencode('Svensk alt'), true);
        assert_eq(200, $status);
        assert_contains('d11-localized.jpg', $searchPage, 'media search finds a localized alt text');

        [$status, $searchPage] = http('GET', $base . '/admin/media?q=' . rawurlencode('Svensk bildtext'), true);
        assert_eq(200, $status);
        assert_contains('d11-localized.jpg', $searchPage, 'media search finds a localized caption');

        [$status, $searchPage] = http('GET', $base . '/admin/media?q=' . rawurlencode('Shared caption'), true);
        assert_eq(200, $status);
        assert_contains('d11-localized.jpg', $searchPage, 'media search finds the shared caption');

        $token = http_csrf_token($base, '/admin/media');

        [$status] = http('POST', $base . '/admin/media/save', true, [
            '_token'      => $token,
            'replace_id'  => $mediaId,
            'alt_text'    => 'Shared alt',
            'description' => 'Shared description',
            'caption'     => 'Shared caption',
            'translations' => [
                'sv' => ['alt_text' => '', 'description' => '', 'caption' => 'Svensk bildtext'],
            ],
        ]);

        assert_eq(302, $status);
        assert_true(media_translation($mediaId, 'sv') !== null, 'a caption keeps the translation row alive');
        assert_eq(
            'Svensk bildtext',
            media_with_locale(media_by_id($mediaId), 'sv')['caption'],
            'alt and description fall back while the caption stays localized'
        );

        $token = http_csrf_token($base, '/admin/media');

        [$status] = http('POST', $base . '/admin/media/save', true, [
            '_token'      => $token,
            'replace_id'  => $mediaId,
            'alt_text'    => 'Shared alt',
            'description' => 'Shared description',
            'caption'     => 'Shared caption',
            'translations' => [
                'sv' => ['alt_text' => '', 'description' => '', 'caption' => ''],
            ],
        ]);

        assert_eq(302, $status);
        assert_eq(null, media_translation($mediaId, 'sv'), 'clearing all translation fields removes the row');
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
    }
});

t('content and taxonomy translation delete actions remove the translation', function () use ($base) {
    $oldLocales = get_setting('locales');
    $oldLocale  = current_locale();
    $contentId  = 0;
    $taxonomyId = 0;

    set_setting('locales', [
        ['code' => 'en', 'label' => 'English'],
        ['code' => 'sv', 'label' => 'Svenska'],
    ]);
    locale_set_current('en');

    try {
        $contentId = seed_content([
            'slug'         => 'delete-translation-base',
            'title'        => 'Delete translation base',
            'status'       => 'published',
            'published_at' => time() - 10,
            'meta'         => [],
            'body'         => [],
        ]);
        seed_content_translation($contentId, 'sv', [
            'title' => 'Delete translation SV',
            'slug'  => 'delete-translation-sv',
        ]);

        $now = time();
        db()->prepare("
            INSERT INTO taxonomy (taxonomy_type, content_type, name, slug, description, created_at, updated_at)
            VALUES ('category', '', 'Delete taxonomy', 'delete-taxonomy-base', '', ?, ?)
        ")->execute([$now, $now]);
        $taxonomyId = (int) db()->lastInsertId();
        db()->prepare("
            INSERT INTO taxonomy_translations (taxonomy_id, locale, name, slug, description, created_at, updated_at)
            VALUES (?, 'sv', 'Ta bort taxonomi', 'delete-taxonomy-sv', '', ?, ?)
        ")->execute([$taxonomyId, $now, $now]);

        http_login($base);

        [$status, $contentEditor] = http(
            'GET',
            $base . '/admin/content/edit?type=page&id=' . $contentId . '&locale=sv',
            true
        );
        assert_eq(200, $status);
        assert_contains('id="delete-translation"', $contentEditor, 'the content editor renders the delete form');
        assert_contains('form="delete-translation"', $contentEditor, 'and its delete action');

        $token = http_csrf_token($base, '/admin/content/edit?type=page&id=' . $contentId . '&locale=sv');
        [$status] = http('POST', $base . '/admin/content/translation-delete', true, [
            '_token' => $token,
            'id'     => $contentId,
            'type'   => 'page',
            'locale' => 'sv',
        ]);
        assert_eq(302, $status);
        assert_eq(null, content_translation($contentId, 'sv'), 'the content translation is gone');

        [$status, $taxonomyEditor] = http(
            'GET',
            $base . '/admin/taxonomy/edit?type=category&id=' . $taxonomyId,
            true
        );
        assert_eq(200, $status);
        assert_contains('id="delete-taxonomy-translation-sv"', $taxonomyEditor, 'the taxonomy editor renders the delete form');
        assert_contains(
            'form="delete-taxonomy-translation-sv"',
            $taxonomyEditor,
            'and its delete action'
        );

        $token = http_csrf_token($base, '/admin/taxonomy/edit?type=category&id=' . $taxonomyId);
        [$status] = http('POST', $base . '/admin/taxonomy/translation-delete?type=category', true, [
            '_token' => $token,
            'id'     => $taxonomyId,
            'locale' => 'sv',
        ]);
        assert_eq(302, $status);
        assert_eq(null, taxonomy_translation($taxonomyId, 'sv'), 'the taxonomy translation is gone');
    } finally {
        if ($contentId > 0) {
            db()->prepare("DELETE FROM redirects WHERE from_path LIKE 'sv/delete-translation-%'")->execute();
            db()->prepare("DELETE FROM content_translations WHERE content_id = ?")->execute([$contentId]);
            db()->prepare("DELETE FROM content WHERE id = ?")->execute([$contentId]);
        }

        if ($taxonomyId > 0) {
            db()->prepare("DELETE FROM redirects WHERE from_path LIKE 'sv/category/delete-taxonomy-%'")->execute();
            db()->prepare("DELETE FROM taxonomy_translations WHERE taxonomy_id = ?")->execute([$taxonomyId]);
            db()->prepare("DELETE FROM taxonomy WHERE id = ?")->execute([$taxonomyId]);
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

t('the menu editor shows an empty state until items are added', function () use ($base) {
    http_login($base);

    [$status, $emptyPage] = http('GET', $base . '/admin/menu/edit?new=1', true);
    assert_eq(200, $status);
    assert_contains('data-menu-empty>', $emptyPage, 'a new menu shows the empty state');
    assert_not_contains('data-menu-empty hidden>', $emptyPage, 'the empty state is not hidden for a new menu');
    assert_contains(admin_trans('menu_empty_title'), $emptyPage, 'the empty state has a title');
    assert_contains(admin_trans('menu_empty_help'), $emptyPage, 'the empty state explains how to add items');

    save_menu([
        'label' => 'Empty state test',
        'slug'  => 'empty-state-test',
        'items' => [[
            'type'     => 'url',
            'label'    => 'Example',
            'slug'     => '/example',
            'children' => [],
        ]],
    ]);

    try {
        [$status, $menuPage] = http('GET', $base . '/admin/menu/edit?menu=empty-state-test', true);
        assert_eq(200, $status);
        assert_contains('data-menu-empty hidden>', $menuPage, 'a menu with items hides the empty state');
    } finally {
        delete_menu('empty-state-test');
    }

    $js = (string) file_get_contents(CMS_PATH . '/admin/assets/menu-editor.js');
    assert_contains('data-menu-empty', $js, 'the editor toggles the empty state as items change');
});

t('the menu editor shows one label panel per language', function () use ($base) {
    $oldLocales = get_setting('locales');
    $oldLocale  = current_locale();

    set_setting('locales', [
        ['code' => 'en', 'label' => 'English'],
        ['code' => 'sv', 'label' => 'Svenska'],
    ]);
    locale_set_current('en');
    test_clear_cache_files();

    try {
        http_login($base);

        [$status, $page] = http('GET', $base . '/admin/menu/edit?menu=main', true);
        assert_eq(200, $status);
        assert_contains('data-language-tab="en"', $page, 'the default language is a label tab');
        assert_contains('data-language-tab="sv"', $page, 'the translation language is a label tab');
        assert_contains('data-language-panel="en"', $page, 'the base label is in the default panel');
        assert_contains('data-label-locale="sv"', $page, 'the translation label input is still present');
    } finally {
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

t('language tabs are omitted on a single-language site', function () use ($base) {
    $oldLocales = get_setting('locales');
    $oldLocale  = current_locale();

    set_setting('locales', [
        ['code' => 'en', 'label' => 'English'],
    ]);
    locale_set_current('en');
    test_clear_cache_files();

    try {
        http_login($base);

        [$status, $menuPage] = http('GET', $base . '/admin/menu/edit?menu=main', true);
        assert_eq(200, $status);
        assert_not_contains('data-language-tab=', $menuPage, 'the menu editor has no label language tabs');
        assert_contains('data-language-panel="en"', $menuPage, 'the base label still carries its language panel marker');

        [$status, $settingsPage] = http('GET', $base . '/admin/settings', true);
        assert_eq(200, $status);
        assert_contains('name="site_title"', $settingsPage, 'the shared site title field is still rendered');
        assert_not_contains('data-language-tab=', $settingsPage, 'the settings page has no language tabs');

        [$status, $mediaPage] = http('GET', $base . '/admin/media', true);
        assert_eq(200, $status);
        assert_not_contains('data-language-tab=', $mediaPage, 'the media inspector has no language tabs');

        $termId = (int) db()->query("SELECT id FROM taxonomy WHERE taxonomy_type = 'category' LIMIT 1")->fetchColumn();

        if ($termId > 0) {
            [$status, $taxonomyPage] = http('GET', $base . '/admin/taxonomy/edit?type=category&id=' . $termId, true);
            assert_eq(200, $status);
            assert_not_contains('data-language-tab=', $taxonomyPage, 'the taxonomy editor has no language tabs');
        }

        $aboutId = (int) db()->query("SELECT id FROM content WHERE slug = 'about' LIMIT 1")->fetchColumn();

        if ($aboutId > 0) {
            [$status, $contentEditor] = http('GET', $base . '/admin/content/edit?type=page&id=' . $aboutId, true);
            assert_eq(200, $status);
            assert_not_contains('class="editor-locales"', $contentEditor, 'the content editor has no locale tabs');
        }
    } finally {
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

t('the updates page shows the installed version and previews an uploaded source archive', function () use ($base) {
    http_login($base);

    $versionBefore = trim((string) file_get_contents(CMS_PATH . '/VERSION'));
    [$status, $page] = http('GET', $base . '/admin/updates');

    assert_eq(200, $status);
    assert_contains($versionBefore, $page, 'the installed version is shown');
    assert_contains('name="update_file"', $page, 'the source archive is offered');
    assert_contains('name="update_action" value="file_preview"', $page);
    assert_contains('name="_token"', $page, 'the forms carry the CSRF token');

    if (update_https_available()) {
        assert_contains('name="update_action" value="github_check"', $page, 'GitHub is an explicit action');
    } else {
        assert_contains(admin_trans('updates_github_unavailable'), $page, 'the missing HTTPS client is explained');
    }

    $zipPath = test_tmp_root() . '/http-update-' . bin2hex(random_bytes(4)) . '.zip';
    $zip     = new ZipArchive();

    if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        throw new RuntimeException('could not create the update test archive');
    }

    foreach ([
        'index.php'           => "<?php\n",
        'core/runtime.php'    => "<?php\n",
        'admin/runtime.php'   => "<?php\n",
        'bin/install.php'     => "<?php\n",
        'config.example.php'  => "<?php return [];\n",
        'VERSION'             => "9.9.9\n",
        '.htaccess'           => "RewriteEngine On\n",
    ] as $name => $content) {
        $zip->addFromString($name, $content);
    }

    $zip->close();

    try {
        [$status, $preview] = http('POST', $base . '/admin/updates', true, [
            '_token'        => http_csrf_token($base, '/admin/updates'),
            'update_action' => 'file_preview',
            'update_file'   => new CURLFile($zipPath, 'application/zip', 'source.zip'),
        ]);

        assert_eq(200, $status);
        assert_contains(admin_trans('updates_confirm_title'), $preview, 'the confirmation is shown');
        assert_contains('9.9.9', $preview, 'the target version is named');
        assert_contains('source.zip', $preview, 'the uploaded file is named');
        assert_contains('name="update_action" value="apply"', $preview);
        assert_contains('name="token" value="', $preview);

        preg_match('/name="token" value="([a-f0-9]{24})"/', $preview, $matches);
        assert_true(isset($matches[1]), 'the confirmation carries a stash token');
        update_stash_forget((string) ($matches[1] ?? ''));

        assert_eq($versionBefore, trim((string) file_get_contents(CMS_PATH . '/VERSION')), 'previewing did not update the site');
    } finally {
        @unlink($zipPath);
    }
});

t('the admin shell names the site in the sidebar and browser title', function () use ($base) {
    http_login($base);

    $original = get_setting('site_title');
    set_setting('site_title', 'Northwind Studio');

    try {
        [$status, $page] = http('GET', $base . '/admin/dashboard');
        assert_eq(200, $status);

        $dom = new DOMDocument();
        @$dom->loadHTML($page);
        $xpath = new DOMXPath($dom);

        $brand = $xpath->query('//nav[@id="admin-sidebar"]//a[contains(@class,"sidebar-brand")]')->item(0);
        assert_true($brand !== null, 'the sidebar brand is present');

        $name = $xpath->query('.//span[contains(@class,"sidebar-brand-name")]', $brand)->item(0);
        assert_true($name !== null, 'the brand has a site name');
        assert_eq('Northwind Studio', trim($name->textContent), 'the sidebar shows the site name');

        assert_contains(' - Northwind Studio</title>', $page, 'the browser title shows the site name');
    } finally {
        set_setting('site_title', $original);
    }
});

t('multi-link sidebar sections are collapsible and open the active group', function () use ($base) {
    http_login($base);

    $xpath = static function (string $html): DOMXPath {
        $dom = new DOMDocument();
        @$dom->loadHTML($html);

        return new DOMXPath($dom);
    };

    [$status, $dashboard] = http('GET', $base . '/admin/dashboard');
    assert_eq(200, $status);

    $query = $xpath($dashboard);
    $groups = $query->query('//nav[contains(@class,"sidebar")]//details[contains(@class,"sidebar-group")]');
    assert_true($groups->length > 0, 'multi-link sidebar sections are details toggles');
    assert_eq(1, $query->query('//nav[contains(@class,"sidebar")]//details[@data-sidebar-group="content"]')->length, 'the content group has a stable state key');
    assert_eq(1, $query->query('//nav[contains(@class,"sidebar")]//details[@data-sidebar-group="collections"]')->length, 'the collections group has a stable state key');
    assert_eq(0, $query->query('//nav[contains(@class,"sidebar")]//details[contains(@class,"sidebar-group") and @open]')->length, 'no group is open on the dashboard');
    assert_eq(0, $query->query('//nav[contains(@class,"sidebar")]//details[contains(@class,"sidebar-group")]//a[contains(@class,"active")]')->length, 'the dashboard link stays in its single-link section');

    $current = $query->query('//nav[@id="admin-sidebar"]//a[@aria-current="page"]');
    assert_eq(1, $current->length, 'the sidebar marks the current admin page for assistive technology');
    assert_eq('Dashboard', $current->item(0)->getAttribute('data-label'), 'the Dashboard link is current');

    $mobileMenu = $query->query('//button[@id="mobile-menu"]')->item(0);
    assert_true($mobileMenu !== null, 'the mobile menu toggle is present');
    assert_eq('admin-sidebar', $mobileMenu->getAttribute('aria-controls'), 'the mobile toggle controls the sidebar');
    assert_eq('false', $mobileMenu->getAttribute('aria-expanded'), 'the mobile toggle starts closed');

    [$status, $utilities] = http('GET', $base . '/admin/utilities');
    assert_eq(200, $status);

    $query = $xpath($utilities);
    $active = $query->query('//nav[contains(@class,"sidebar")]//details[contains(@class,"sidebar-group") and @open]//a[contains(@class,"active")]')->item(0);

    assert_true($active !== null, 'the active link sits in the open group');
    assert_eq('Utilities', $active->getAttribute('data-label'), 'the active Utilities link is visible');
    assert_eq('page', $active->getAttribute('aria-current'), 'the active Utilities link is current');
});

t('top-level admin pages do not repeat the top-bar title in the page body', function () use ($base) {
    http_login($base);

    foreach (['/admin/settings', '/admin/utilities', '/admin/media', '/admin/health', '/admin/updates', '/admin/user/add'] as $path) {
        [$status, $html] = http('GET', $base . $path);
        assert_eq(200, $status, $path . ' opens');

        $dom = new DOMDocument();
        @$dom->loadHTML($html);
        $xpath = new DOMXPath($dom);

        assert_eq(0, $xpath->query('//div[contains(@class,"page-title")]/h2')->length, $path . ' does not repeat its top-bar title');
    }

    [$status, $list] = http('GET', $base . '/admin/content?type=page');
    assert_eq(200, $status);

    $dom = new DOMDocument();
    @$dom->loadHTML($list);
    $xpath = new DOMXPath($dom);

    assert_eq(1, $xpath->query('//div[contains(@class,"page-title")]/h2')->length, 'the content list keeps its descriptive heading');
});

t('the editor supplies the page name to the mobile top bar', function () use ($base) {
    http_login($base);

    $row = db()->query("SELECT id, type, title FROM content WHERE deleted_at IS NULL AND TRIM(title) <> '' ORDER BY id LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    assert_true(is_array($row), 'there is content to edit');

    [$status, $html] = http('GET', $base . '/admin/content/edit?type=' . urlencode((string) $row['type']) . '&id=' . (int) $row['id']);
    assert_eq(200, $status);

    $dom = new DOMDocument();
    @$dom->loadHTML($html);
    $xpath = new DOMXPath($dom);
    $title = $xpath->query('//span[contains(@class,"header-title-mobile")]')->item(0);

    assert_true($title !== null, 'the mobile title element is rendered');
    assert_eq(trim((string) $row['title']), trim($title->textContent), 'the mobile title names the page');
});

t('the settings page groups its sections and saves from a sticky toolbar', function () use ($base) {
    http_login($base);

    [$status, $page] = http('GET', $base . '/admin/settings', true);
    assert_eq(200, $status);

    $dom = new DOMDocument();
    @$dom->loadHTML($page);
    $xpath = new DOMXPath($dom);
    $toolbar = $xpath->query('//div[contains(@class,"settings-toolbar")]')->item(0);

    assert_true($toolbar !== null, 'the settings page has a group toolbar');

    $nav = $xpath->query('.//nav[contains(@class,"settings-toolbar-links")]', $toolbar)->item(0);
    assert_true($nav !== null, 'the toolbar has a labelled group navigation');
    assert_eq(admin_trans('settings_nav_label'), $nav->getAttribute('aria-label'), 'the group navigation is labelled');

    $links = $xpath->query('.//a', $nav);
    assert_eq(4, $links->length, 'the toolbar links to the four groups');
    $groupLinks = 0;

    foreach ($links as $link) {
        $href = $link->getAttribute('href');
        assert_true(str_starts_with($href, '#'), 'each toolbar link stays on the page');
        $targetId = substr($href, 1);
        assert_eq(1, $xpath->query('//*[@id="' . $targetId . '"]')->length, $targetId . ' is a real target');

        if (str_starts_with($href, '#settings-group-')) {
            $groupLinks++;
        }
    }

    assert_eq(4, $groupLinks, 'the toolbar links to four groups');
    assert_eq(0, $xpath->query('.//a[@href="#settings-mail-test"]', $nav)->length, 'the test email is not a separate toolbar link');

    $groups = $xpath->query('//form[@id="settings"]/div[contains(@class,"settings-cluster")]');
    $allSections = $xpath->query('//form[@id="settings"]//fieldset[contains(@class,"settings-section")]');
    $groupedSections = $xpath->query('//form[@id="settings"]/div[contains(@class,"settings-cluster")]//fieldset[contains(@class,"settings-section")]');

    assert_eq(4, $groups->length, 'the form has four section groups');
    assert_eq(15, $allSections->length, 'the form keeps every settings section and the test email');
    assert_eq($allSections->length, $groupedSections->length, 'every settings section is inside a group');
    assert_eq(1, $xpath->query('//div[@id="settings-group-email"]//fieldset[@id="settings-mail-test"]')->length, 'the test email sits in the Email group');
    assert_eq(1, $xpath->query('//fieldset[@id="settings-mail-test" and @form="mail-test-form"]')->length, 'the test email belongs to its own form');
    assert_eq(1, $xpath->query('//form[@id="mail-test-form"]')->length, 'the mail test form exists');
    assert_eq(0, $xpath->query('//form[@id="settings"]//form')->length, 'the settings form has no nested form');
    assert_eq('mail-test-form', $xpath->query('//input[@id="mail-test-recipient"]')->item(0)?->getAttribute('form'), 'the recipient belongs to the mail test form');

    $save = $xpath->query('.//button[@type="submit"]', $toolbar)->item(0);
    assert_true($save !== null, 'the toolbar carries the save action');
    assert_eq('settings', $save->getAttribute('form'), 'the toolbar button submits the settings form');
    assert_eq(trim(admin_trans('common_save')), trim($save->textContent), 'the save action keeps its label');
    assert_eq(0, $xpath->query('//div[contains(@class,"page-header")]//button')->length, 'the save action is not duplicated above the form');
});

t('a failed settings save keeps the submitted values', function () use ($base) {
    http_login($base);
    $before = load_settings(true);

    [$status, $page] = http('GET', $base . '/admin/settings', true);
    assert_eq(200, $status);

    $fields = http_settings_form_fields($page);
    $fields['site_url'] = 'not-a-url';
    $fields['date_format'] = 'Y.m.d';

    [$status, , $headers] = http('POST', $base . '/admin/settings', true, $fields);
    assert_eq(302, $status, 'an invalid settings save redirects');
    assert_contains('_form_state=', $headers, 'the redirect carries the one-time state token');

    [$status, $retry] = http_follow_redirect($base, $headers);
    assert_eq(200, $status);

    $dom = new DOMDocument();
    @$dom->loadHTML($retry);
    $xpath = new DOMXPath($dom);

    $siteUrl = $xpath->query('//form[@id="settings"]//input[@name="site_url"]')->item(0);
    $dateFormat = $xpath->query('//form[@id="settings"]//input[@name="date_format"]')->item(0);

    assert_true($siteUrl !== null, 'the site URL field is still there');
    assert_eq('not-a-url', $siteUrl->getAttribute('value'), 'the invalid value is preserved');
    assert_eq('Y.m.d', $dateFormat->getAttribute('value'), 'the other edited value is preserved');
    assert_eq('true', $siteUrl->getAttribute('aria-invalid'), 'the invalid field is marked');
    assert_contains(admin_trans('settings_error_site_url'), $retry, 'the validation message is shown');
    assert_contains('role="alert"', $retry, 'the error list is announced');

    $after = load_settings(true);
    assert_eq($before['site_url'] ?? '', $after['site_url'] ?? '', 'the invalid value is not saved');
    assert_eq($before['date_format'] ?? '', $after['date_format'] ?? '', 'the other value is not saved');
});

t('business details settings are shown, saved and validated', function () use ($base) {
    http_login($base);
    $before = load_settings(true);
    $keys = [
        'business_phone',
        'business_street',
        'business_locality',
        'business_region',
        'business_postal_code',
        'business_country',
        'business_same_as',
        'business_opening_hours',
    ];

    try {
        [$status, $page] = http('GET', $base . '/admin/settings', true);
        assert_eq(200, $status);
        assert_contains('Business details', $page);
        assert_contains('name="business_phone"', $page);
        assert_contains('name="business_street"', $page);
        assert_contains('name="business_same_as"', $page);
        assert_contains('name="business_opening_hours"', $page);

        $fields = http_settings_form_fields($page);
        $fields['business_phone'] = '+46 8 123 456';
        $fields['business_street'] = 'Main Street 1';
        $fields['business_locality'] = 'Stockholm';
        $fields['business_postal_code'] = '111 22';
        $fields['business_country'] = 'SE';
        $fields['business_same_as'] = "https://example.com/a\n\nhttps://example.com/b";
        $fields['business_opening_hours'] = "Mo-Fr 09:00-17:00\nSa 10:00-14:00";

        [$status, , $headers] = http('POST', $base . '/admin/settings', true, $fields);
        assert_eq(302, $status, 'a valid settings save redirects');
        [$status] = http_follow_redirect($base, $headers);
        assert_eq(200, $status);

        $after = load_settings(true);
        assert_eq('+46 8 123 456', $after['business_phone'] ?? null);
        assert_eq('Main Street 1', $after['business_street'] ?? null);
        assert_eq("https://example.com/a\nhttps://example.com/b", $after['business_same_as'] ?? null, 'blank lines are normalized away');
        assert_eq("Mo-Fr 09:00-17:00\nSa 10:00-14:00", $after['business_opening_hours'] ?? null);

        $fields['business_same_as'] = 'not-a-url';
        $fields['business_opening_hours'] = 'Mo-Fr 9-5';

        [$status, , $headers] = http('POST', $base . '/admin/settings', true, $fields);
        assert_eq(302, $status, 'an invalid business-details save redirects');
        [$status, $retry] = http_follow_redirect($base, $headers);
        assert_eq(200, $status);
        assert_contains(admin_trans('settings_error_profile_urls'), $retry);
        assert_contains(admin_trans('settings_error_opening_hours'), $retry);

        $after = load_settings(true);
        assert_eq("https://example.com/a\nhttps://example.com/b", $after['business_same_as'] ?? null, 'invalid values are not saved');
    } finally {
        foreach ($keys as $key) {
            if (array_key_exists($key, $before)) {
                set_setting($key, $before[$key]);
            } else {
                db()->prepare('DELETE FROM settings WHERE `key` = :key')->execute(['key' => $key]);
            }
        }

        settings_cache_clear();
    }
});

t('a failed form save keeps the builder values', function () use ($base) {
    http_login($base);

    $slug = 'preserve-form-' . bin2hex(random_bytes(3));
    $token = http_csrf_token($base, '/admin/forms/edit');

    [$status, , $headers] = http('POST', $base . '/admin/forms/save', true, [
        '_token'                => $token,
        'label'                 => 'Preserved form',
        'slug'                  => $slug,
        'notification_emails'   => 'not-an-address',
        'notifications_enabled' => '1',
        'store_submission'      => '1',
        'auto_reply_enabled'    => '',
        'auto_reply_subject'    => '',
        'auto_reply_body'       => '',
        'fields'                => [
            ['name' => '', 'label' => 'Preserved field', 'type' => 'select', 'required' => '', 'help' => '', 'options' => "one: One\ntwo: Two", 'max' => ''],
            ['name' => '', 'label' => 'Second field', 'type' => 'text', 'required' => '', 'help' => '', 'options' => '', 'max' => ''],
        ],
    ]);

    assert_eq(302, $status, 'an invalid form save redirects');
    assert_contains('_form_state=', $headers, 'the redirect carries the one-time state token');

    [$status, $retry] = http_follow_redirect($base, $headers);
    assert_eq(200, $status);

    $dom = new DOMDocument();
    @$dom->loadHTML($retry);
    $xpath = new DOMXPath($dom);

    $input = static function (string $name) use ($xpath): string {
        $node = $xpath->query('//form[@id="form-editor"]//*[@name="' . $name . '"]')->item(0);

        return $node instanceof DOMElement ? $node->getAttribute('value') : '';
    };

    $options = $xpath->query('//form[@id="form-editor"]//textarea[@name="fields[0][options]"]')->item(0);

    assert_eq('Preserved form', $input('label'), 'the name is preserved');
    assert_eq($slug, $input('slug'), 'the key is preserved');
    assert_eq('not-an-address', $input('notification_emails'), 'the notification address is preserved');
    assert_eq('Preserved field', $input('fields[0][label]'), 'the field label is preserved');
    assert_eq('Second field', $input('fields[1][label]'), 'all field rows are preserved');
    assert_true($options !== null, 'the select options textarea is preserved');
    assert_eq("one: One\ntwo: Two", trim($options->textContent), 'the options text is verbatim');
    assert_contains(admin_trans('forms_manage_error_notifications'), $retry, 'the validation message is shown');
    assert_true(form_definition($slug) === null, 'the rejected form was not stored');
});

t('a failed new-content save keeps the editor values', function () use ($base) {
    http_login($base);

    $slug = 'preserve-content-' . bin2hex(random_bytes(3));
    $token = http_csrf_token($base, '/admin/content/edit?type=page');

    try {
        [$status, , $headers] = http('POST', $base . '/admin/content/save', true, [
            '_token'         => $token,
            'type'           => 'page',
            'title'          => 'Preserved content title',
            'slug'           => $slug,
            'status'         => 'draft',
            'meta_canonical' => 'not-a-url',
            'components'     => [
                ['type' => 'quill-editor', 'props' => ['content' => '<p>Preserved body</p>'], 'children' => []],
            ],
        ]);

        assert_eq(302, $status, 'an invalid content save redirects');
        assert_contains('_form_state=', $headers, 'the redirect carries the one-time state token');

        [$status, $retry] = http_follow_redirect($base, $headers);
        assert_eq(200, $status);

        $dom = new DOMDocument();
        @$dom->loadHTML($retry);
        $xpath = new DOMXPath($dom);
        $title = $xpath->query('//input[@id="title"]')->item(0);

        assert_true($title !== null, 'the title field is still there');
        assert_eq('Preserved content title', $title->getAttribute('value'), 'the title is preserved');
        assert_contains('Preserved body', $retry, 'the component body is preserved');
        assert_contains(admin_trans('content_error_canonical'), $retry, 'the validation message is shown');
        assert_contains('data-editor-has-errors="1"', $retry, 'the editor marks the rejected state as unsaved');

        $stmt = db()->prepare("SELECT COUNT(*) FROM content WHERE type = 'page' AND slug = :slug");
        $stmt->execute(['slug' => $slug]);
        assert_eq(0, (int) $stmt->fetchColumn(), 'the rejected content was not created');
    } finally {
        $stmt = db()->prepare("SELECT id FROM content WHERE type = 'page' AND slug = :slug");
        $stmt->execute(['slug' => $slug]);
        $createdId = (int) $stmt->fetchColumn();

        if ($createdId > 0) {
            delete_content_versions($createdId);
            db()->prepare('DELETE FROM content WHERE id = :id')->execute(['id' => $createdId]);
        }
    }
});

t('a failed existing-content save keeps the editor values', function () use ($base) {
    http_login($base);

    $slug = 'preserve-existing-' . bin2hex(random_bytes(3));
    $id = seed_content([
        'type'   => 'page',
        'slug'   => $slug,
        'title'  => 'Stored content title',
        'status' => 'draft',
    ]);

    try {
        $token = http_csrf_token($base, '/admin/content/edit?type=page&id=' . $id);

        [$status, , $headers] = http('POST', $base . '/admin/content/save', true, [
            '_token'         => $token,
            'id'             => $id,
            'type'           => 'page',
            'title'          => 'Unsaved content title',
            'slug'           => $slug,
            'status'         => 'draft',
            'meta_canonical' => 'not-a-url',
            'components'     => [
                ['type' => 'quill-editor', 'props' => ['content' => '<p>Unsaved body</p>'], 'children' => []],
            ],
        ]);

        assert_eq(302, $status, 'an invalid content save redirects');

        [$status, $retry] = http_follow_redirect($base, $headers);
        assert_eq(200, $status);

        $dom = new DOMDocument();
        @$dom->loadHTML($retry);
        $xpath = new DOMXPath($dom);
        $title = $xpath->query('//input[@id="title"]')->item(0);

        assert_true($title !== null, 'the title field is still there');
        assert_eq('Unsaved content title', $title->getAttribute('value'), 'the edited title is preserved');
        assert_contains(admin_trans('content_error_canonical'), $retry, 'the validation message is shown');

        $stored = load_content_by_id_admin($id);
        assert_eq('Stored content title', (string) ($stored['title'] ?? ''), 'the rejected values were not saved');
    } finally {
        delete_content_versions($id);
        db()->prepare('DELETE FROM content WHERE id = :id')->execute(['id' => $id]);
    }
});

t('failed user forms keep their submitted values', function () use ($base) {
    http_login($base);

    $username = 'preserve-' . bin2hex(random_bytes(3));

    try {
        $token = http_csrf_token($base, '/admin/user/add');
        [$status, , $headers] = http('POST', $base . '/admin/user/save', true, [
            '_token'           => $token,
            'action'           => 'create',
            'username'         => $username,
            'role'             => 'editor',
            'first_name'       => 'Kept',
            'last_name'        => 'Name',
            'email'            => 'not-an-address',
            'password'         => 'secret-password',
            'password_confirm' => 'secret-password',
        ]);

        assert_eq(302, $status, 'an invalid user add redirects');
        assert_contains('_form_state=', $headers, 'the redirect carries the one-time state token');

        [$status, $retry] = http_follow_redirect($base, $headers);
        assert_eq(200, $status);

        $dom = new DOMDocument();
        @$dom->loadHTML($retry);
        $xpath = new DOMXPath($dom);

        assert_eq($username, $xpath->query('//input[@id="new-user-username"]')->item(0)?->getAttribute('value'));
        assert_eq('Kept', $xpath->query('//input[@id="new-user-first-name"]')->item(0)?->getAttribute('value'));
        assert_eq('Name', $xpath->query('//input[@id="new-user-last-name"]')->item(0)?->getAttribute('value'));
        assert_eq('not-an-address', $xpath->query('//input[@id="new-user-email"]')->item(0)?->getAttribute('value'));
        assert_eq('editor', $xpath->query('//select[@id="new-user-role"]/option[@selected]')->item(0)?->getAttribute('value'));
        assert_eq('', $xpath->query('//input[@id="new-user-password"]')->item(0)?->getAttribute('value'), 'the password is not echoed back');
        assert_contains(admin_trans('user_error_email'), $retry, 'the validation message is shown');

        $users = load_users();
        assert_false(isset($users[$username]), 'the rejected account was not created');
    } finally {
        db()->prepare('DELETE FROM users WHERE username = :username')->execute(['username' => $username]);
    }
});

t('a failed user edit keeps the values and the target username', function () use ($base) {
    http_login($base);

    $username = 'preserve-edit-' . bin2hex(random_bytes(3));
    create_user($username, 'secret-password', 'Old first', 'Old last', 'old-address@example.com', 'editor');

    try {
        $token = http_csrf_token($base, '/admin/user/edit?username=' . urlencode($username));
        [$status, , $headers] = http('POST', $base . '/admin/user/save', true, [
            '_token'            => $token,
            'action'            => 'update',
            'original_username' => $username,
            'username'          => $username,
            'role'              => 'editor',
            'first_name'        => 'Kept first',
            'last_name'         => 'Kept last',
            'email'             => 'not-an-address',
            'ui_language'       => 'en',
            'password'          => '',
            'password_confirm'  => '',
        ]);

        assert_eq(302, $status, 'an invalid user edit redirects');
        assert_contains('username=' . $username, $headers, 'the redirect keeps the target username');

        [$status, $retry] = http_follow_redirect($base, $headers);
        assert_eq(200, $status);

        $dom = new DOMDocument();
        @$dom->loadHTML($retry);
        $xpath = new DOMXPath($dom);

        assert_eq('Kept first', $xpath->query('//input[@id="user-first-name"]')->item(0)?->getAttribute('value'));
        assert_eq('Kept last', $xpath->query('//input[@id="user-last-name"]')->item(0)?->getAttribute('value'));
        assert_eq('not-an-address', $xpath->query('//input[@id="user-email"]')->item(0)?->getAttribute('value'));
        assert_contains(admin_trans('user_error_email'), $retry, 'the validation message is shown');

        $users = load_users();
        assert_eq('Old first', $users[$username]['first_name'] ?? '', 'the rejected values were not saved');
    } finally {
        db()->prepare('DELETE FROM users WHERE username = :username')->execute(['username' => $username]);
    }
});

// ---------------------------------------------------------------------------
// Shut the server down
// ---------------------------------------------------------------------------
proc_terminate($server);
proc_close($server);

exit(test_summary());
