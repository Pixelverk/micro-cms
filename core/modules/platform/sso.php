<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| SSO handoff
|--------------------------------------------------------------------------
|
| A trusted provider signs a short-lived JSON payload and POSTs it to
| /admin/sso. The CMS verifies the HMAC, consumes the nonce, and starts a
| normal session for the existing account named by `sub`.
|
| Token:
|   base64url(payload JSON) . "." . base64url(HMAC-SHA256(payload JSON))
|
| The HMAC is over the exact JSON bytes, not the re-encoded array. The
| payload must contain `sub`, `exp` and `nonce`; `iat` and extra claims are
| allowed and ignored by the CMS.
|
| The stored role is authoritative. A token cannot carry a role claim.
|
*/

/**
 * The configured signing secret, or '' when SSO is disabled.
 *
 * The 32-character floor is deliberate: a short HMAC key is not a useful
 * credential, and an empty/short value makes the endpoint 404 rather than
 * advertising a broken handoff.
 */
function sso_secret(): string
{
    $secret = config('security.sso_secret');

    return is_string($secret) && strlen($secret) >= 32 ? $secret : '';
}

function sso_is_enabled(): bool
{
    return sso_secret() !== '';
}

/**
 * Decode one unpadded base64url value. Returns null for anything that is not
 * valid base64url or does not decode.
 */
function sso_base64url_decode(string $value): ?string
{
    if ($value === '' || !preg_match('/^[A-Za-z0-9_-]+$/', $value)) {
        return null;
    }

    $padded = strtr($value, '-_', '+/');
    $padded .= str_repeat('=', (4 - (strlen($padded) % 4)) % 4);

    $decoded = base64_decode($padded, true);

    return $decoded === false ? null : $decoded;
}

/**
 * Verify a handoff token. Returns the payload on success and [] on any
 * failure; callers must not expose which check failed.
 *
 * @return array<string, mixed>
 */
function sso_token_verify(string $token): array
{
    $secret = sso_secret();

    if ($secret === '' || $token === '' || strlen($token) > 4096 || substr_count($token, '.') !== 1) {
        return [];
    }

    [$payloadPart, $macPart] = explode('.', $token, 2);

    $payloadJson = sso_base64url_decode($payloadPart);
    $providedMac = sso_base64url_decode($macPart);

    if ($payloadJson === null || $providedMac === null || strlen($providedMac) !== 32) {
        return [];
    }

    $expectedMac = hash_hmac('sha256', $payloadJson, $secret, true);

    if (!hash_equals($expectedMac, $providedMac)) {
        return [];
    }

    try {
        $payload = json_decode($payloadJson, true, 16, JSON_THROW_ON_ERROR);
    } catch (JsonException $exception) {
        return [];
    }

    if (!is_array($payload)) {
        return [];
    }

    $sub   = $payload['sub'] ?? null;
    $exp   = $payload['exp'] ?? null;
    $nonce = $payload['nonce'] ?? null;

    if (!is_string($sub) || $sub === '' || strlen($sub) > 190) {
        return [];
    }

    if (!is_int($exp)) {
        return [];
    }

    if (!is_string($nonce) || strlen($nonce) < 8 || strlen($nonce) > 200) {
        return [];
    }

    if (array_key_exists('iat', $payload) && !is_int($payload['iat'])) {
        return [];
    }

    $now = time();

    if ($exp <= $now || $exp > $now + 300) {
        return [];
    }

    return $payload;
}

/**
 * Consume a nonce once. The stored value is a hash, so the table is not a
 * token store. Duplicate or unavailable writes fail closed.
 */
function sso_nonce_consume(string $nonce, int $expiresAt): bool
{
    if ($nonce === '' || $expiresAt <= 0) {
        return false;
    }

    try {
        $pdo = db();
        $pdo->prepare("
            INSERT INTO sso_nonces (nonce_hash, expires_at)
            VALUES (:nonce_hash, :expires_at)
        ")->execute([
            'nonce_hash' => hash('sha256', $nonce),
            'expires_at' => $expiresAt,
        ]);

        if (random_int(1, 20) === 1) {
            $pdo->prepare("DELETE FROM sso_nonces WHERE expires_at < :now")
                ->execute(['now' => time()]);
        }

        return true;
    } catch (Throwable $exception) {
        return false;
    }
}

/**
 * The existing account named by the token's `sub`, or null.
 *
 * No auto-creation and no role claim: the CMS username is the link, and the
 * stored role is what the session gets.
 */
function sso_account_for(array $payload): ?array
{
    $sub = $payload['sub'] ?? null;

    if (!is_string($sub) || $sub === '') {
        return null;
    }

    try {
        $stmt = db()->prepare("SELECT * FROM users WHERE username = :username LIMIT 1");
        $stmt->execute(['username' => $sub]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);
    } catch (Throwable $exception) {
        return null;
    }

    return $user ?: null;
}

/**
 * Record one failed handoff, unless this address has already failed too often.
 *
 * Only failures call this. A valid token is not blocked by earlier failures,
 * which lets a provider recover without waiting out the window.
 */
function sso_rate_limit_ok(): bool
{
    $maxPerWindow = 10;
    $window       = 600;
    $ip           = $_SERVER['REMOTE_ADDR'] ?? 'cli';
    $now          = time();
    $cutoff       = $now - $window;

    try {
        $pdo = db();

        $count = $pdo->prepare("
            SELECT COUNT(*) FROM form_rate_limits
            WHERE form_type = 'sso' AND ip = :ip AND created_at > :cutoff
        ");
        $count->execute(['ip' => $ip, 'cutoff' => $cutoff]);

        if ((int) $count->fetchColumn() >= $maxPerWindow) {
            return false;
        }

        $pdo->prepare("
            INSERT INTO form_rate_limits (form_type, ip, created_at)
            VALUES ('sso', :ip, :now)
        ")->execute(['ip' => $ip, 'now' => $now]);

        if (random_int(1, 20) === 1) {
            $pdo->prepare("DELETE FROM form_rate_limits WHERE created_at < :cutoff")
                ->execute(['cutoff' => $now - 86400]);
        }

        return true;
    } catch (Throwable $exception) {
        return true;
    }
}

/**
 * HTTPS is required in production. Localhost is the local-development
 * exception, so the same handler can be exercised without TLS.
 */
function sso_request_is_secure(): bool
{
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');

    if ($https) {
        return true;
    }

    $host = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
    $host = preg_replace('/:\d+$/', '', $host) ?? $host;

    return in_array($host, ['localhost', '127.0.0.1', '[::1]', '::1'], true);
}

/**
 * Verify and consume a handoff. Returns the user row or a generic error code.
 *
 * Failure paths never include the token or the reason in a log; the caller
 * renders the same page for every failure.
 *
 * @return array{ok: bool, user?: array, error?: string}
 */
function sso_handle(string $token): array
{
    if (!sso_is_enabled()) {
        return ['ok' => false, 'error' => 'disabled'];
    }

    if (!sso_request_is_secure()) {
        sso_rate_limit_ok();
        return ['ok' => false, 'error' => 'insecure'];
    }

    $payload = sso_token_verify($token);

    if (!$payload) {
        sso_rate_limit_ok();
        return ['ok' => false, 'error' => 'invalid'];
    }

    $user = sso_account_for($payload);

    if ($user === null) {
        sso_rate_limit_ok();
        return ['ok' => false, 'error' => 'invalid'];
    }

    if (!sso_nonce_consume((string) $payload['nonce'], (int) $payload['exp'])) {
        sso_rate_limit_ok();
        return ['ok' => false, 'error' => 'invalid'];
    }

    return ['ok' => true, 'user' => $user];
}

/**
 * Headers for every handoff response, success or failure.
 */
function sso_send_headers(): void
{
    header('Cache-Control: no-store, no-cache, must-revalidate');
    header('Referrer-Policy: no-referrer');
    header('X-Robots-Tag: noindex');
}
