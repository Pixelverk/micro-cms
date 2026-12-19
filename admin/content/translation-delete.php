<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Delete a content translation
|--------------------------------------------------------------------------
*/

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit(admin_trans('error_method'));
}

$rawId   = $_POST['id'] ?? null;
$id      = ($rawId === null || $rawId === '') ? 0 : (int) $rawId;
$type    = (string) ($_POST['type'] ?? 'page');
$rawLocale = $_POST['locale'] ?? null;
$locale  = content_editor_requested_locale(is_string($rawLocale) ? $rawLocale : null);

$theme        = theme_config();
$contentTypes = $theme['content_types'] ?? [];

if ($id < 1) {
    redirect_with_toast('content', 'error', admin_trans('content_error_missing_id'));
}

if (!isset($contentTypes[$type])) {
    redirect_with_toast('content', 'error', admin_trans('content_error_type'));
}

if ($locale === null) {
    redirect_with_toast('content/edit', 'error', admin_trans('content_error_locale'), [
        'id'   => $id,
        'type' => $type,
    ]);
}

$existing = load_content_by_id_admin($id);

if (!$existing || (string) $existing['type'] !== $type) {
    redirect_with_toast('content', 'error', admin_trans('content_error_not_found', [
        'type' => (string) ($contentTypes[$type]['label'] ?? $type),
    ]), ['type' => $type]);
}

if (!can_edit_content($existing)) {
    log_activity('security.forbidden', 'content', $id, 'content.edit', []);
    http_response_code(403);
    render_admin_forbidden('content.edit.own');
    exit;
}

if (!delete_content_translation($id, $locale)) {
    redirect_with_toast('content/edit', 'error', admin_trans('content_translation_not_found'), [
        'id'   => $id,
        'type' => $type,
    ]);
}

log_activity('content.translation_deleted', 'content', $id, (string) ($existing['title'] ?? ''), [
    'type'   => $type,
    'locale' => $locale,
]);

redirect_with_toast('content/edit', 'success', admin_trans('content_translation_deleted'), [
    'id'   => $id,
    'type' => $type,
]);
