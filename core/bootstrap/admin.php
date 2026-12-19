<?php

/*
|--------------------------------------------------------------------------
| Little Helpers
|--------------------------------------------------------------------------
*/
require_once CORE_PATH . '/modules/platform/bootstrap.php';
bootstrap_core();

/*
|--------------------------------------------------------------------------
| Core Systems
|--------------------------------------------------------------------------
*/
require_once CORE_PATH . '/modules/platform/auth.php';
require CORE_PATH . '/modules/render/render.php';
require CORE_PATH . '/router.php';


function serve_admin($request) {

    // Admin responses are not cached and carry no raw snippets, so every inline
    // script is stamped with this request's nonce. Public pages stay on the
    // baseline (see security_headers()).
    header('Content-Security-Policy: ' . admin_csp_header());

    $isSso = admin_is_sso_request();

    // The SSO handoff is intentionally sessionless until it succeeds. Starting
    // the session first would create a cookie (and a failure session) for every
    // bad token, which is exactly what the contract forbids.
    if (!$isSso) {
        // Start the session with hardened cookie/session settings
        session_boot();

        // Check session timeout
        session_timeout_check();
    }

    // Apply any pending schema migrations (cheap: a marker file when current).
    migrate_run();

    if (!$isSso) {
        // A password change (a completed reset, or an admin edit) ends sessions
        // that were opened with the old password.
        session_validate_identity();

        // Every admin POST must carry a valid token. The password login form
        // and the SSO handoff are the exceptions: neither relies on a session
        // token for authentication (the login has its own throttle; SSO has the
        // single-use HMAC token).
        if ($_SERVER['REQUEST_METHOD'] === 'POST' && !admin_is_login_request()) {
            csrf_assert();
        }
    }

    // Dispatch to admin router
    route_admin_request();

}

/**
 * Is this request the login form (or its own assets)?
 */
function admin_is_login_request(): bool
{
    $path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?? '/';

    return rtrim($path, '/') === '/admin/login';
}

/**
 * Is this the SSO handoff? It is POST-only, but a GET must reach the handler
 * (and return 404) rather than being diverted to the login page.
 */
function admin_is_sso_request(): bool
{
    $path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?? '/';

    return rtrim($path, '/') === '/admin/sso';
}