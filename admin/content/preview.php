<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Editor canvas preview
|--------------------------------------------------------------------------
|
| The editor posts its form here and gets the rendered page back. Nothing is
| written: the shared builder in core/modules/content/editor.php produces the
| same content save.php would, and render_page() renders it in editor mode.
|
| POST only, no-store, noindex. It is an endpoint rather than an admin page, so
| it has no navigation or $pageHelp.
|
*/

function content_preview_fail(int $status, string $message): void
{
    http_response_code($status);
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: no-store, private');
    echo $message;
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    content_preview_fail(405, 'Method not allowed');
}

// The editor fetches this document and inserts it with srcdoc, so it inherits
// the editor page's CSP. Reuse the page's nonce for the preview's inline
// component JS (and its own header, in case the endpoint is loaded directly).
$previewNonce = null;
$postedNonce  = $_POST['csp_nonce'] ?? '';

if (is_string($postedNonce) && preg_match('/^[A-Za-z0-9+\/]{22}==$/', $postedNonce) === 1) {
    $previewNonce = $postedNonce;
    header('Content-Security-Policy: ' . admin_csp_header($previewNonce));
}

$rawId       = $_POST['id'] ?? null;
$id          = ($rawId === null || $rawId === '') ? null : (int) $rawId;
$contentType = (string) ($_POST['type'] ?? 'page');

$existing = $id !== null ? load_content_by_id_admin($id) : null;

if ($id !== null && !$existing) {
    content_preview_fail(404, 'Not found');
}

if (!admin_can('content.preview')) {
    content_preview_fail(403, 'Forbidden');
}

if ($id === null) {
    if (!admin_can('content.create')) {
        content_preview_fail(403, 'Forbidden');
    }
} elseif (!can_edit_content($existing)) {
    content_preview_fail(403, 'Forbidden');
}

$theme        = theme_config();
$contentTypes = $theme['content_types'] ?? [];

if (!isset($contentTypes[$contentType])) {
    content_preview_fail(400, 'Unknown content type');
}

$locale = content_editor_requested_locale(isset($_POST['locale']) && is_string($_POST['locale']) ? $_POST['locale'] : null);

if ($locale === null) {
    content_preview_fail(400, 'Unknown locale');
}

if ($locale !== default_locale() && $id === null) {
    content_preview_fail(400, 'Save the default language version first');
}

if ($locale !== default_locale() && $existing && (string) ($existing['type'] ?? '') !== $contentType) {
    content_preview_fail(400, 'Unknown content type');
}

locale_set_current($locale);

$payload = content_editor_payload($contentType, $_POST, $existing, $id, $locale);
$page    = content_editor_preview_page($contentType, $payload, $existing, $locale);

$page['editor']     = true;
$page['editor_css'] = admin_asset('admin/assets/editor-canvas.css');

if ($previewNonce !== null) {
    $page['csp_nonce'] = $previewNonce;
}

// Everything that needs the session has run. Release the lock before the
// render so debounced previews do not queue behind each other or the autosave.
session_write_close();

$response = render_page($page);

http_response_code(200);
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store, private');
header('X-Robots-Tag: noindex, nofollow');

echo $response['body'];
