<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Cache Helpers
|--------------------------------------------------------------------------
|
| Usage:
| - cache_file_for('/about');              // Cache-file path for a request path
| - cache_file_for('/about', 'accepted');  // Consent variant
| - invalidate_cache();          // Clear all cached pages
| - invalidate_cache('/about'); // Clear one page by path
|
*/

/**
 * Path of the cache file for a request path.
 *
 * The single source of the cache-key rule. The reader (core/bootstrap/front.php)
 * and the invalidator below must agree on it, or an edit leaves a stale page
 * behind. The accepted consent variant gets a suffix so the base filename
 * (and every call that predates consent) stays unchanged.
 */
function cache_file_for(string $request, string $variant = ''): string
{
    $key = trim($request, '/') ?: 'home';
    $suffix = $variant === 'accepted' ? '.consent-accepted' : '';

    return STORAGE_PATH . '/cache/' . preg_replace('/[^a-zA-Z0-9_\-]/', '_', $key) . $suffix . '.html';
}

function invalidate_cache(string $path = '', string $type = ''): void
{
    $clearAll = $path === '/' || $path === '';

    // With more than one locale, a changed page can surface under several
    // locale URLs (and fallback copies), so the safe target is the whole cache.
    if (!$clearAll && function_exists('site_locales') && count(site_locales()) > 1) {
        $clearAll = true;
    }

    // If path is empty, delete all cache files
    if ($clearAll) {
        $files = glob(STORAGE_PATH . '/cache/*.html');
        if ($files) {
            foreach ($files as $file) {
                @unlink($file);
            }
        }
        return;
    }

    // Check for the type's prefix in the default locale. With more than one
    // locale the whole cache is cleared above, so this only matters for the
    // single-locale case.
    $prefix = $type !== '' ? content_url_prefix($type, default_locale()) : '';
    $cachePath = $prefix ? "{$prefix}/{$path}" : $path;

    foreach ([cache_file_for($cachePath), cache_file_for($cachePath, 'accepted')] as $cacheFile) {
        if (file_exists($cacheFile)) {
            @unlink($cacheFile);
        }
    }
}

/**
 * Write rendered HTML to the page cache for a request path.
 *
 * Written to a temporary file and renamed, so a visitor never reads a
 * half-written page. Shared by the front-end cache write and cache warm-up.
 *
 * @param string $variant the consent variant, empty for the default page
 * @return bool false when the cache directory is not writable.
 */
function cache_write(string $request, string $html, string $variant = ''): bool
{
    $file = cache_file_for($request, $variant);
    $temp = $file . '.tmp';

    if (file_put_contents($temp, $html) === false) {
        return false;
    }

    if (!rename($temp, $file)) {
        @unlink($temp);
        return false;
    }

    return true;
}

function minify_html(string $html): string {
    // Collapse whitespace everywhere except inside elements where it is
    // significant, so inline scripts and preformatted text survive intact.
    $protected = [];

    $html = preg_replace_callback(
        '#<(script|style|pre|textarea)\b[^>]*>.*?</\1>#is',
        function (array $match) use (&$protected) {
            $key = "\x00MINIFY" . count($protected) . "\x00";
            $protected[$key] = $match[0];

            return $key;
        },
        $html
    ) ?? $html;

    $html = preg_replace('/\s+/', ' ', $html) ?? $html;
    $html = preg_replace('/>\s+</', '><', $html) ?? $html;

    if ($protected) {
        $html = strtr($html, $protected);
    }

    return trim($html);
}
