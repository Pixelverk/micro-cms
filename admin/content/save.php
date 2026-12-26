<?php
// admin/content-save.php

declare(strict_types=1);

// ----------------------------
// Get POST data
// ----------------------------
$rawId       = $_POST['id'] ?? null;
$id          = ($rawId === null || $rawId === '') ? null : (int) $rawId;
$contentType = (string) ($_POST['type'] ?? 'page'); // default type

// ----------------------------
// Load existing content or create new
// ----------------------------
$existing = $id !== null ? load_content_by_id_admin($id) : null;

// ----------------------------
// Permissions
// ----------------------------
$existingForPermission = $existing;

if ($id === null) {
    require_capability('content.create');
} else {
    // Authors may only edit content they created.
    if (!$existingForPermission || !can_edit_content($existingForPermission)) {
        log_activity('security.forbidden', 'content', (int) $id, 'content.edit', []);
        http_response_code(403);
        render_admin_forbidden('content.edit.own');
        exit;
    }
}

// ----------------------------
// Locale
// ----------------------------
$locale = content_editor_requested_locale(isset($_POST['locale']) && is_string($_POST['locale']) ? $_POST['locale'] : null);

if ($locale === null) {
    $query = ['type' => $contentType];
    if ($id !== null) {
        $query['id'] = $id;
    }

    redirect_with_toast('content/edit', 'error', admin_trans('content_error_locale'), $query);
}

$isTranslation = $locale !== default_locale();

if ($isTranslation && $id === null) {
    // New content is created in the default locale; the switcher appears once
    // the item has an id.
    redirect_with_toast('content/edit', 'error', admin_trans('content_error_locale_new'), ['type' => $contentType]);
}

// Publishing is a separate capability from editing.
if ($locale === default_locale() && ($_POST['status'] ?? 'draft') === 'published' && !admin_can('content.publish')) {
    log_activity('security.forbidden', 'content', $id, 'content.publish', []);
    http_response_code(403);
    render_admin_forbidden('content.publish');
    exit;
}

// ----------------------------
// Validate the content type before building
// ----------------------------
$theme        = theme_config();
$contentTypes = $theme['content_types'] ?? [];

if (!isset($contentTypes[$contentType])) {
    redirect_with_toast('content', 'error', admin_trans('content_error_type'));
}

if ($isTranslation && $existing && (string) ($existing['type'] ?? '') !== $contentType) {
    redirect_with_toast('content/edit', 'error', admin_trans('content_error_type'), [
        'id'   => $id,
        'type' => $contentType,
    ]);
}

// ----------------------------
// Build the request into a content row; nothing is written yet
// ----------------------------
$payload = content_editor_payload($contentType, $_POST, $existing, $id, $locale);

$editorQuery = ['type' => $contentType];

if ($id !== null) {
    $editorQuery['id'] = (int) $id;
}

if ($locale !== default_locale()) {
    $editorQuery['locale'] = $locale;
}

if ($payload['errors']) {
    admin_form_fail(
        $payload['errors'],
        ['content' => $payload['content'], 'taxonomies' => $payload['taxonomies']],
        'content/edit',
        $editorQuery
    );
}

$contentData        = $payload['content'];
$slug               = $payload['slug'];
$title              = $payload['title'];
$status             = $payload['status'];
$selectedTaxonomies = $payload['taxonomies'];
$ctConfig           = $payload['config'];

$editorFail = static function (array $errors) use ($payload, $editorQuery): void {
    admin_form_fail(
        $errors,
        ['content' => $payload['content'], 'taxonomies' => $payload['taxonomies']],
        'content/edit',
        $editorQuery
    );
};

// ----------------------------
// Translation save
// ----------------------------
// Only the translation row changes; the shared base row and its taxonomies
// stay exactly as they were. Autosave and Versions are default-language work.
if ($isTranslation) {
    if (!empty($_POST['autosave'])) {
        header('Content-Type: application/json; charset=utf-8');
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => admin_trans('editor_error_translation_autosave')]);
        exit;
    }

    try {
        $translationId = save_content_translation((int) $id, $locale, [
            'title' => $title,
            'slug'  => $slug,
            'meta'  => $contentData['meta'],
            'body'  => $contentData['body'],
        ]);
    } catch (RuntimeException $exception) {
        $editorFail([$exception->getMessage()]);
    }

    if (!$translationId) {
        $editorFail([admin_trans('content_error_save', ['type' => $contentType])]);
    }

    log_activity('content.translated', 'content', (int) $id, $title, [
        'type'           => $contentType,
        'status'         => $status,
        'locale'         => $locale,
        'translation_id' => (int) $translationId,
    ]);

    redirect_with_toast('content/edit', 'success', admin_trans('content_translation_saved'), [
        'id'     => (int) $id,
        'type'   => $contentType,
        'saved'  => 1,
        'locale' => $locale,
    ]);
}

// ----------------------------
// Autosave
// ----------------------------
// The editor posts the same form with autosave=1 every minute. Everything
// above has already capability-checked and validated it, so the snapshot is
// exactly the state a real save would write — only the live row is left alone.
// It writes a version, not public content, so nothing needs invalidating.
if (!empty($_POST['autosave']) && $id !== null) {
    $versionId = save_content_version($id, $contentData, ['reason' => 'autosave']);

    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        'ok'       => true,
        'saved_at' => time(),
        'version'  => $versionId,
    ]);
    exit;
}

// ----------------------------
// Pre-publish checklist
// ----------------------------
// Blocking rules keep half-finished content off the live site. The save still
// goes ahead as a draft, so the editor's work is kept and it can show exactly
// what is missing when it reloads.
$blockedPublish = null;

$storedStatus = (string) ($existingForPermission['status'] ?? 'draft');

if ($status === 'published' && $storedStatus !== 'published') {
    $blockers = content_checklist_blockers(content_publish_checklist($contentData));

    if ($blockers) {
        $reasons = array_map(
            static fn(array $item): string => admin_trans('checklist_rule_' . $item['rule'])
                . ($item['detail'] !== '' ? ' (' . $item['detail'] . ')' : ''),
            $blockers
        );

        $blockedPublish = admin_trans('editor_publish_blocked', [
            'list' => implode('; ', array_slice($reasons, 0, 5)),
        ]);

        $status                      = 'draft';
        $contentData['status']       = 'draft';
        $contentData['published_at'] = null;
        $contentData['scheduled_at'] = null;
    }
}

// ----------------------------
// Save content
// ----------------------------
$isNew = $id === null;

try {
    $savedId = save_content($contentType, $slug, $contentData, $id, [
        // Publish/status transitions are worth labelling in the history.
        'reason' => $status === 'published' ? 'publish' : 'save',
    ]);
} catch (PDOException $exception) {
    // Most likely UNIQUE(type, parent_id, slug): a sibling already uses it.
    if (str_contains($exception->getMessage(), 'UNIQUE')) {
        $editorFail([
            admin_trans('content_error_slug_taken', [
                'slug' => $slug,
                'type' => strtolower($ctConfig['label'] ?? $contentType),
            ]),
        ]);
    }

    throw $exception;
} catch (RuntimeException $exception) {
    // e.g. the slug belongs to an item in the trash (see save_content()).
    $editorFail([$exception->getMessage()]);
}

if (!$savedId) {
    $editorFail([admin_trans('content_error_save', ['type' => $contentType])]);
}

$pdo = db();

// ----------------------------
// Taxonomy relationships
// ----------------------------
// Replace all links for this item in one pass.
$pdo->prepare("
    DELETE FROM taxonomy_term_relationships
    WHERE content_type = ?
    AND content_id = ?
")->execute([$contentType, $savedId]);

$linkTerm = $pdo->prepare("
    INSERT OR IGNORE INTO taxonomy_term_relationships
    (content_type, content_id, taxonomy_id)
    VALUES (?, ?, ?)
");

foreach ($selectedTaxonomies as $taxonomyIds) {
    foreach ($taxonomyIds as $taxonomyId) {
        $linkTerm->execute([$contentType, $savedId, $taxonomyId]);
    }
}

// ----------------------------
// Success redirect
// ----------------------------
log_activity(
    $isNew
        ? 'content.created'
        : ($status === 'published' ? 'content.published' : 'content.updated'),
    'content',
    (int) $savedId,
    $title,
    ['type' => $contentType, 'status' => $status]
);

redirect_with_toast(
    'content/edit',
    $blockedPublish !== null ? 'error' : 'success',
    $blockedPublish ?? admin_trans('content_saved', ['type' => ucfirst($contentType)]),
    [
        'id'    => $savedId,
        'type'  => $contentType,
        'saved' => 1,
    ]
);
