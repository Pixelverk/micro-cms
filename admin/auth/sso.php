<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| SSO handoff
|--------------------------------------------------------------------------
|
| POST-only. GET is 404 and creates no session. A failure is deliberately
| generic: no redirect to login, no session, and no detail about which check
| failed. The token is never logged and never appears in a URL.
|
*/

sso_send_headers();

function sso_render_failure(int $status): void
{
    http_response_code($status);
    ?>
<!DOCTYPE html>
<html lang="<?= e(admin_locale()) ?>"<?= admin_direction() === 'rtl' ? ' dir="rtl"' : '' ?>>
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex">
    <title><?= e(admin_trans('sso_error_title')) ?> - Micro CMS</title>
    <link rel="stylesheet" href="<?= admin_asset('admin/assets/style.css') ?>">
    <link rel="icon" href="<?= admin_asset('admin/assets/favicon.png') ?>">
</head>
<body class="auth-page">
<main id="main-content">
    <div class="login-card">
        <h1><?= e(admin_trans('sso_error_title')) ?></h1>
        <p><?= e(admin_trans('sso_error_message')) ?></p>
        <p class="field-note">
            <a href="<?= e(url('admin/login')) ?>"><?= e(admin_trans('auth_login')) ?></a>
        </p>
    </div>
</main>
</body>
</html>
    <?php
    exit;
}

if (!sso_is_enabled()) {
    http_response_code(404);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    http_response_code(404);
    exit;
}

$token = $_POST['token'] ?? null;

if (!is_string($token) || trim($token) === '') {
    sso_render_failure(400);
}

$result = sso_handle($token);

if (!($result['ok'] ?? false)) {
    sso_render_failure(403);
}

// Only now does the handoff get a session. login_user owns the session id,
// identity, preview cookie, last_login and the single user.login activity row.
session_boot();
login_user($result['user'], 'sso');

redirect('dashboard');
