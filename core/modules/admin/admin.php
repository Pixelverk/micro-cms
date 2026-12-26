<?php
declare(strict_types=1);


/**
 * The Content-Security-Policy for admin responses.
 *
 * Admin pages are rendered per request and carry no raw snippets, so their
 * inline scripts can use a per-request nonce. Public pages keep the baseline
 * without a CSP: cached HTML and the raw snippets would not survive per-request
 * nonces.
 *
 * The preview endpoint may pass the embedding editor page's nonce so the
 * srcdoc iframe, which inherits that page's policy, can run its component JS.
 */
function admin_csp_header(?string $nonce = null): string
{
    return "script-src 'self' 'nonce-" . ($nonce ?? csp_nonce())
        . "'; object-src 'none'; base-uri 'self'; frame-ancestors 'self'";
}


/**
 * Minimal 403 page.
 */
function render_admin_forbidden(string $capability): void
{
    if (is_file(CMS_PATH . '/admin/partials/layout.php')) {
        ob_start();
        ?>
        <div class="page-header">
            <div class="page-title">
                <h2><?= e(admin_trans('error_not_allowed')) ?></h2>
                <p><?= e(admin_trans('error_not_allowed_help')) ?></p>
            </div>
            <div class="page-actions">
                <a class="btn-small" href="<?= e(url('admin/dashboard')) ?>"><?= e(admin_trans('nav_dashboard')) ?></a>
            </div>
        </div>
        <p class="text-muted text-small">
            <?= e(admin_trans('error_required_permission')) ?>: <code><?= e($capability) ?></code>
        </p>
        <?php
        $content = ob_get_clean();

        include CMS_PATH . '/admin/partials/layout.php';
        return;
    }

    exit('Not allowed');
}


/**
 * URL for an admin asset, stamped with its modification time.
 *
 * Without the stamp a browser happily serves a stale main.js against freshly
 * rendered HTML (which is exactly how a fixed confirm-dialog bug reappeared
 * from cache).
 */
function admin_asset(string $path): string
{
    $relative = ltrim($path, '/');

    return version_asset_url(url($relative), CMS_PATH . '/' . $relative);
}

/**
 * The site's title as shown in the admin shell.
 *
 * The product name is the fallback when the site title is blank.
 */
function admin_site_title(): string
{
    $title = trim((string) get_setting('site_title', ''));

    return $title !== '' ? $title : 'Micro CMS';
}
