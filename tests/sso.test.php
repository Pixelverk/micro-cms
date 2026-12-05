<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| SSO handoff
|--------------------------------------------------------------------------
|
| Token verification, single-use nonces, account lookup, failure rate
| limiting, HTTPS enforcement, and the session login_user() establishes.
|
*/

require __DIR__ . '/bootstrap.php';
test_fresh_database();

function sso_test_b64(string $value): string
{
    return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
}

function sso_test_token(array $payload, ?string $secret = null): string
{
    $json = (string) json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    $secret ??= (string) config('security.sso_secret');

    return sso_test_b64($json) . '.' . sso_test_b64(hash_hmac('sha256', $json, $secret, true));
}

function sso_test_payload(array $overrides = []): array
{
    return array_merge([
        'sub'   => 'admin',
        'exp'   => time() + 60,
        'nonce' => bin2hex(random_bytes(16)),
    ], $overrides);
}

function sso_test_set_secure(bool $secure): void
{
    if ($secure) {
        $_SERVER['HTTPS'] = 'on';
        unset($_SERVER['HTTP_X_FORWARDED_PROTO']);
        return;
    }

    unset($_SERVER['HTTPS'], $_SERVER['HTTP_X_FORWARDED_PROTO']);
}

t('a valid token verifies and extra claims are ignored', function () {
    sso_test_set_secure(true);

    $payload = sso_test_payload([
        'email' => 'admin@example.com',
        'name'  => 'Albert',
        'site'  => 'client.example',
        'iat'   => time(),
    ]);

    $verified = sso_token_verify(sso_test_token($payload));

    assert_eq('admin', $verified['sub'] ?? null);
    assert_eq('admin@example.com', $verified['email'] ?? null);
    assert_eq($payload['nonce'], $verified['nonce'] ?? null);
});

t('expired, over-long, wrong-key and malformed tokens are rejected', function () {
    sso_test_set_secure(true);
    $secret = (string) config('security.sso_secret');

    $tokens = [
        'expired'       => sso_test_token(sso_test_payload(['exp' => time() - 1])),
        'too far ahead' => sso_test_token(sso_test_payload(['exp' => time() + 301])),
        'wrong key'     => sso_test_token(sso_test_payload(), str_repeat('x', 32)),
        'bad base64'    => '!!!!.AAAA',
        'two dots'      => 'a.b.c',
        'too long'      => str_repeat('a', 4097),
    ];

    $missingSub = sso_test_payload();
    unset($missingSub['sub']);
    $tokens['missing sub'] = sso_test_token($missingSub);
    $tokens['empty sub']   = sso_test_token(sso_test_payload(['sub' => '']));

    $missingNonce = sso_test_payload();
    unset($missingNonce['nonce']);
    $tokens['missing nonce'] = sso_test_token($missingNonce);
    $tokens['short nonce']   = sso_test_token(sso_test_payload(['nonce' => 'short']));
    $tokens['string exp']    = sso_test_token(sso_test_payload(['exp' => (string) (time() + 60)]));

    $raw = 'not json at all';
    $tokens['malformed json'] = sso_test_b64($raw) . '.' . sso_test_b64(hash_hmac('sha256', $raw, $secret, true));

    foreach ($tokens as $label => $token) {
        assert_eq([], sso_token_verify($token), "{$label} is rejected");
    }
});

t('a nonce is consumed once', function () {
    $nonce = bin2hex(random_bytes(16));

    assert_true(sso_nonce_consume($nonce, time() + 60), 'the first use is accepted');
    assert_false(sso_nonce_consume($nonce, time() + 60), 'the second use is refused');
});

t('an existing account keeps its stored role', function () {
    $author = sso_account_for(['sub' => 'author', 'role' => 'admin']);

    assert_true(is_array($author), 'the author account exists');
    assert_eq('author', $author['role'], 'the token cannot elevate the stored role');
    assert_eq(null, sso_account_for(['sub' => 'does-not-exist']), 'unknown users are refused');
});

t('the failure rate limit records ten failures then refuses', function () {
    $ip = '198.51.100.42';

    db()->prepare("DELETE FROM form_rate_limits WHERE form_type = 'sso' AND ip = :ip")
        ->execute(['ip' => $ip]);

    $originalIp = $_SERVER['REMOTE_ADDR'] ?? null;
    $_SERVER['REMOTE_ADDR'] = $ip;

    try {
        for ($i = 1; $i <= 10; $i++) {
            assert_true(sso_rate_limit_ok(), "failure {$i} is within the limit");
        }

        assert_false(sso_rate_limit_ok(), 'the eleventh failure is over the limit');
    } finally {
        db()->prepare("DELETE FROM form_rate_limits WHERE form_type = 'sso' AND ip = :ip")
            ->execute(['ip' => $ip]);

        if ($originalIp === null) {
            unset($_SERVER['REMOTE_ADDR']);
        } else {
            $_SERVER['REMOTE_ADDR'] = $originalIp;
        }
    }
});

t('HTTPS is required except on localhost', function () {
    $saved = [
        'HTTPS'               => $_SERVER['HTTPS'] ?? null,
        'HTTP_HOST'           => $_SERVER['HTTP_HOST'] ?? null,
        'HTTP_X_FORWARDED_PROTO' => $_SERVER['HTTP_X_FORWARDED_PROTO'] ?? null,
    ];

    try {
        unset($_SERVER['HTTPS'], $_SERVER['HTTP_X_FORWARDED_PROTO']);
        $_SERVER['HTTP_HOST'] = 'example.test';
        assert_false(sso_request_is_secure(), 'plain HTTP on a public host is refused');

        $_SERVER['HTTP_HOST'] = 'localhost:8080';
        assert_true(sso_request_is_secure(), 'localhost is the local-development exception');

        $_SERVER['HTTPS'] = 'on';
        $_SERVER['HTTP_HOST'] = 'example.test';
        assert_true(sso_request_is_secure(), 'HTTPS is accepted');

        unset($_SERVER['HTTPS']);
        $_SERVER['HTTP_X_FORWARDED_PROTO'] = 'https';
        assert_true(sso_request_is_secure(), 'a trusted forwarded HTTPS signal is accepted');
    } finally {
        foreach ($saved as $key => $value) {
            if ($value === null) {
                unset($_SERVER[$key]);
            } else {
                $_SERVER[$key] = $value;
            }
        }
    }
});

t('a valid handoff is accepted once and then replayed no more', function () {
    sso_test_set_secure(true);

    $token  = sso_test_token(sso_test_payload(['sub' => 'admin']));
    $result = sso_handle($token);

    assert_true(($result['ok'] ?? false) === true, 'the first handoff succeeds');
    assert_eq('admin', $result['user']['username'] ?? null);
    assert_false(($sso = sso_handle($token))['ok'] ?? false, 'the replay fails');
    assert_eq('invalid', $sso['error'] ?? null);
});

t('an insecure handoff is refused before the nonce is consumed', function () {
    $payload = sso_test_payload(['sub' => 'admin']);
    $token   = sso_test_token($payload);

    sso_test_set_secure(false);
    $_SERVER['HTTP_HOST'] = 'example.test';

    $result = sso_handle($token);
    assert_false(($result['ok'] ?? false), 'plain HTTP is refused');
    assert_eq('insecure', $result['error'] ?? null);

    sso_test_set_secure(true);
    $result = sso_handle($token);
    assert_true(($result['ok'] ?? false), 'the unconsumed token is still usable once over HTTPS');
});

t('a successful SSO login establishes the normal session', function () {
    $payload = sso_test_payload(['sub' => 'author']);
    $token   = sso_test_token($payload);

    $code = '$_SERVER["HTTPS"] = "on";'
        . '$token = ' . var_export($token, true) . ';'
        . '$result = sso_handle($token);'
        . 'if (!($result["ok"] ?? false)) { echo "FAIL"; exit(1); }'
        . 'login_user($result["user"], "sso");'
        . '$user = current_user();'
        . '$activity = db()->query("SELECT action, meta FROM activity_log ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);'
        . 'echo json_encode(['
        . '"user_id" => $_SESSION["user_id"] ?? null,'
        . '"fingerprint" => $_SESSION["auth_fingerprint"] ?? null,'
        . '"preview" => $_COOKIE["cms_preview"] ?? null,'
        . '"role" => $user["role"] ?? null,'
        . '"last_login" => (int) ($user["last_login"] ?? 0),'
        . '"action" => $activity["action"] ?? null,'
        . '"meta" => $activity["meta"] ?? null,'
        . ']);';

    [$output, $exit] = test_php([$code]);
    $json = json_decode(implode("\n", $output), true);

    assert_eq(0, $exit, 'the child process exits cleanly: ' . implode("\n", $output));
    assert_true(is_array($json), 'the child returns session JSON');

    $author = db()->query("SELECT * FROM users WHERE username = 'author' LIMIT 1")->fetch(PDO::FETCH_ASSOC);

    assert_eq((int) $author['id'], $json['user_id'] ?? null);
    assert_eq('author', $json['role'] ?? null, 'the stored role is what the session gets');
    assert_eq(auth_password_fingerprint((string) $author['password_hash']), $json['fingerprint'] ?? null);
    assert_true((bool) preg_match('/^[a-f0-9]{32}$/', (string) ($json['preview'] ?? '')), 'a preview cookie was issued');
    assert_true((int) ($json['last_login'] ?? 0) > 0, 'last_login was updated');
    assert_eq('user.login', $json['action'] ?? null);

    $meta = json_decode((string) ($json['meta'] ?? ''), true);
    assert_eq('sso', $meta['method'] ?? null, 'the activity row records the login method');
});

t('an empty or short secret disables the endpoint', function () {
    $dir = test_tmp_root() . '/sso-disabled';
    @mkdir($dir, 0777, true);

    $configFile = $dir . '/config.php';
    file_put_contents($configFile, "<?php\nreturn [\n"
        . "    'storage_path' => " . var_export(STORAGE_PATH, true) . ",\n"
        . "    'security' => ['form_secret' => str_repeat('t', 32), 'sso_secret' => null],\n"
        . "];\n");

    $code = 'define("CMS_PATH", ' . var_export(CMS_PATH, true) . ');'
        . 'define("CORE_PATH", ' . var_export(CORE_PATH, true) . ');'
        . 'define("STORAGE_PATH", ' . var_export(STORAGE_PATH, true) . ');'
        . 'putenv(' . var_export('CMS_CONFIG_FILE=' . $configFile, true) . ');'
        . 'require CORE_PATH . "/modules/platform/bootstrap.php";'
        . 'bootstrap_core();'
        . 'echo json_encode(["enabled" => sso_is_enabled(), "handle" => sso_handle("x")]);';

    $output = [];
    $exit   = 0;
    exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($code) . ' 2>&1', $output, $exit);

    @unlink($configFile);
    @rmdir($dir);

    $json = json_decode(implode("\n", $output), true);

    assert_eq(0, $exit, 'the disabled child exits cleanly: ' . implode("\n", $output));
    assert_false(($json['enabled'] ?? true), 'SSO is reported disabled');
    assert_eq('disabled', $json['handle']['error'] ?? null);
});

exit(test_summary());
