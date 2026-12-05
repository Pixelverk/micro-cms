<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| SSO handoff (end-to-end through index.php)
|--------------------------------------------------------------------------
|
| Runs the real admin bootstrap and the POST-only /admin/sso handler. The
| route is CSRF-exempt because the HMAC token is the authenticator; every other
| protected admin POST still requires the session token.
|
| Like http.test.php, this file re-executes itself so only the child starts the
| server.
|
*/

if (getenv('CMS_TEST_SSO_HTTP') !== '1') {
    $child = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__);

    $output = [];
    $exitCode = 0;
    exec('CMS_TEST_SSO_HTTP=1 ' . $child . ' 2>&1', $output, $exitCode);

    echo implode("\n", $output), "\n";
    exit($exitCode);
}

require __DIR__ . '/bootstrap.php';

if (!extension_loaded('curl')) {
    echo "FAIL SSO HTTP suite — the curl extension is required\n";
    exit(1);
}

$port = 8700 + random_int(0, 300);
$base = "http://127.0.0.1:{$port}";

test_fresh_database();

$server = proc_open(
    [PHP_BINARY, '-S', "127.0.0.1:{$port}", __DIR__ . '/router.php'],
    [0 => ['pipe', 'r'], 1 => ['file', test_tmp_root() . '/sso-http-server.log', 'a'], 2 => ['file', test_tmp_root() . '/sso-http-server.log', 'a']],
    $pipes,
    CMS_PATH,
    ['CMS_CONFIG_FILE' => CMS_PATH . '/tests/config.server.php'] + $_ENV
);

if (!is_resource($server)) {
    echo "FAIL SSO HTTP suite — could not start the test server\n";
    exit(1);
}

function sso_http_ready(string $base): bool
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

if (!sso_http_ready($base)) {
    proc_terminate($server);
    proc_close($server);
    echo "FAIL SSO HTTP suite — the server did not become ready\n";
    exit(1);
}

// A second server with no sso_secret proves the endpoint is not advertised.
$disabledConfig = test_tmp_root() . '/sso-disabled-config.php';
file_put_contents($disabledConfig, "<?php\nreturn [\n"
    . "    'env' => 'local',\n"
    . "    'url' => '',\n"
    . "    'setup_completed' => true,\n"
    . "    'storage_path' => " . var_export(STORAGE_PATH, true) . ",\n"
    . "    'perf_logging' => false,\n"
    . "    'cache_lifetime' => 3600,\n"
    . "    'session' => ['timeout' => 3600],\n"
    . "    'security' => ['form_secret' => str_repeat('t', 32), 'login_max_attempts' => 3, 'login_lockout_seconds' => 60],\n"
    . "];\n");

$disabledPort = 9100 + random_int(0, 100);
$disabledBase = "http://127.0.0.1:{$disabledPort}";

$disabledServer = proc_open(
    [PHP_BINARY, '-S', "127.0.0.1:{$disabledPort}", __DIR__ . '/router.php'],
    [0 => ['pipe', 'r'], 1 => ['file', test_tmp_root() . '/sso-disabled-server.log', 'a'], 2 => ['file', test_tmp_root() . '/sso-disabled-server.log', 'a']],
    $pipes,
    CMS_PATH,
    ['CMS_CONFIG_FILE' => $disabledConfig] + $_ENV
);

if (!is_resource($disabledServer) || !sso_http_ready($disabledBase)) {
    if (is_resource($disabledServer)) {
        proc_terminate($disabledServer);
        proc_close($disabledServer);
    }

    proc_terminate($server);
    proc_close($server);
    @unlink($disabledConfig);
    echo "FAIL SSO HTTP suite — the disabled-secret server did not become ready\n";
    exit(1);
}

/**
 * @return array{0: int, 1: string, 2: string}
 */
function sso_http(string $method, string $url, ?string $cookieJar = null, array $post = []): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_TIMEOUT        => 10,
        CURLOPT_CUSTOMREQUEST  => strtoupper($method),
        CURLOPT_HEADER         => true,
    ]);

    if ($cookieJar !== null) {
        curl_setopt($ch, CURLOPT_COOKIEJAR, $cookieJar);
        curl_setopt($ch, CURLOPT_COOKIEFILE, $cookieJar);
    }

    if ($post) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post));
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

function sso_http_b64(string $value): string
{
    return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
}

function sso_http_token(array $payload, ?string $secret = null): string
{
    $json = (string) json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    $secret ??= (string) config('security.sso_secret');

    return sso_http_b64($json) . '.' . sso_http_b64(hash_hmac('sha256', $json, $secret, true));
}

function sso_http_payload(string $sub = 'admin', int $offset = 60): array
{
    return [
        'sub'   => $sub,
        'exp'   => time() + $offset,
        'nonce' => bin2hex(random_bytes(16)),
    ];
}

function sso_http_cookie_jar(string $name): string
{
    $path = test_tmp_root() . '/sso-' . $name . '-' . bin2hex(random_bytes(4)) . '.txt';
    @unlink($path);

    return $path;
}

function sso_http_login(string $base, string $jar): void
{
    [, $loginPage] = sso_http('GET', $base . '/admin/login', $jar);

    if (!preg_match('/name="_token" value="([^"]+)"/', $loginPage, $matches)) {
        throw new RuntimeException('login page did not contain a CSRF token');
    }

    [$status] = sso_http('POST', $base . '/admin/login', $jar, [
        'username' => 'admin',
        'password' => 'admin',
        '_token'   => $matches[1],
    ]);

    if ($status !== 302) {
        throw new RuntimeException("password login failed with status {$status}");
    }
}

t('a valid POST without CSRF logs in and redirects to the dashboard', function () use ($base) {
    $jar   = sso_http_cookie_jar('valid');
    $token = sso_http_token(sso_http_payload());

    [$status, $body, $headers] = sso_http('POST', $base . '/admin/sso', $jar, ['token' => $token]);

    assert_eq(302, $status, 'the handoff redirects');
    assert_contains('Location: /admin/dashboard/', $headers, 'it redirects to the dashboard');
    assert_contains('Cache-Control: no-store', $headers, 'the response is not cached');
    assert_true(stripos($headers, 'Set-Cookie: PHPSESSID=') !== false, 'a session cookie was issued');
    assert_true(stripos($headers, 'Set-Cookie: cms_preview=') !== false, 'the preview cookie was issued');

    [$dashStatus] = sso_http('GET', $base . '/admin/dashboard/', $jar);
    assert_eq(200, $dashStatus, 'the established session can open the dashboard');

    $activity = db()->query("SELECT action, meta FROM activity_log ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    assert_eq('user.login', $activity['action'] ?? null);
    $meta = json_decode((string) ($activity['meta'] ?? ''), true);
    assert_eq('sso', $meta['method'] ?? null, 'the activity row records the SSO method');

    $lastLogin = db()->query("SELECT last_login FROM users WHERE username = 'admin' LIMIT 1")->fetchColumn();
    assert_true((int) $lastLogin > 0, 'last_login was updated');
});

t('GET /admin/sso is 404 and creates no session', function () use ($base) {
    $jar = sso_http_cookie_jar('get');

    [$status, , $headers] = sso_http('GET', $base . '/admin/sso', $jar);
    assert_eq(404, $status);
    assert_true(stripos($headers, 'Set-Cookie: PHPSESSID=') === false, 'no session cookie is created');

    [$status, , $headers] = sso_http('GET', $base . '/admin/sso?token=ignored', $jar);
    assert_eq(404, $status);
    assert_true(stripos($headers, 'Set-Cookie: PHPSESSID=') === false, 'a query token does not create a session');
});

t('a disabled endpoint returns 404', function () use ($disabledBase) {
    $jar = sso_http_cookie_jar('disabled');

    [$status, , $headers] = sso_http('POST', $disabledBase . '/admin/sso', $jar, ['token' => 'anything']);
    assert_eq(404, $status, 'a POST is not advertised when SSO is disabled');
    assert_true(stripos($headers, 'Set-Cookie: PHPSESSID=') === false, 'no session is created');

    [$getStatus] = sso_http('GET', $disabledBase . '/admin/sso', $jar);
    assert_eq(404, $getStatus);
});

t('a wrong HMAC is rejected without a session', function () use ($base) {
    $jar   = sso_http_cookie_jar('wrong');
    $token = sso_http_token(sso_http_payload(), str_repeat('x', 32));

    [$status, $body, $headers] = sso_http('POST', $base . '/admin/sso', $jar, ['token' => $token]);

    assert_eq(403, $status);
    assert_contains('Sign-in failed', $body);
    assert_true(stripos($headers, 'Set-Cookie: PHPSESSID=') === false, 'the failure creates no session');
});

t('a replayed handoff fails', function () use ($base) {
    $token    = sso_http_token(sso_http_payload());
    $firstJar = sso_http_cookie_jar('replay-first');

    [$first] = sso_http('POST', $base . '/admin/sso', $firstJar, ['token' => $token]);
    assert_eq(302, $first, 'the first handoff succeeds');

    $secondJar = sso_http_cookie_jar('replay-second');
    [$second, , $headers] = sso_http('POST', $base . '/admin/sso', $secondJar, ['token' => $token]);
    assert_eq(403, $second, 'the replay is rejected');
    assert_true(stripos($headers, 'Set-Cookie: PHPSESSID=') === false, 'the replay creates no session');
});

t('other admin POSTs still require CSRF', function () use ($base) {
    $jar = sso_http_cookie_jar('csrf');
    sso_http_login($base, $jar);

    [$status] = sso_http('POST', $base . '/admin/auth/logout', $jar);
    assert_eq(302, $status, 'a tokenless logout is rejected with the CSRF redirect');

    [$dashboardStatus] = sso_http('GET', $base . '/admin/dashboard/', $jar);
    assert_eq(200, $dashboardStatus, 'the session was not ended by the rejected POST');
});

t('an anonymous dashboard request still redirects to login', function () use ($base) {
    [, , $headers] = sso_http('GET', $base . '/admin/dashboard/');
    assert_contains('Location: /admin/login/', $headers);
});

// ---------------------------------------------------------------------------
// Shut the server down
// ---------------------------------------------------------------------------
proc_terminate($server);
proc_close($server);

proc_terminate($disabledServer);
proc_close($disabledServer);
@unlink($disabledConfig);

exit(test_summary());
