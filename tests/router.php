<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Router for PHP's built-in server
|--------------------------------------------------------------------------
|
|   php -S 127.0.0.1:8080 tests/router.php
|
| Mirrors .htaccess, deploy/caddy/site.caddy and deploy/nginx/micro-cms.nginx:
| PHP under assets is blocked, sensitive paths and dotfiles are blocked, public
| assets are served directly, and everything else goes through index.php.
|
*/

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?? '/';
$root = dirname(__DIR__);
$file = $root . $path;

// PHP under the public asset directories is never executable or served.
if (preg_match('#^/(theme|admin)/assets/.*\.php$#', $path)) {
    http_response_code(403);
    exit('Forbidden');
}

// Dotfiles are not part of the public surface.
if (preg_match('#(^|/)\.#', $path)) {
    http_response_code(403);
    exit('Forbidden');
}

// Block sensitive directories and entry points.
foreach (['/core/', '/storage/', '/bin/', '/deploy/', '/tests/'] as $prefix) {
    if (str_starts_with($path, $prefix)) {
        http_response_code(403);
        exit('Forbidden');
    }
}

if ($path === '/config.php' || $path === '/config.example.php') {
    http_response_code(403);
    exit('Forbidden');
}

// Serve real files for public asset paths only.
if (is_file($file)) {
    $public = str_starts_with($path, '/theme/assets/')
        || str_starts_with($path, '/admin/assets/')
        || $path === '/favicon.ico';

    if ($public) {
        return false; // let the built-in server handle it
    }

    http_response_code(403);
    exit('Forbidden');
}

require $root . '/index.php';
