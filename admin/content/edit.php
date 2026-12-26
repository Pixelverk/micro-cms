<?php

$pageTitle = admin_trans('editor_title');

// ----------------------------
// Determine mode
// ----------------------------
$type = $_GET['type'] ?? 'page';
$slug = $_GET['slug'] ?? '';

// ----------------------------
// Load theme & settings
// ----------------------------
$theme    = theme_config();
$settings = load_settings();
$homepageId = (int) ($settings['homepage_id'] ?? 0);

$contentTypes = $theme['content_types'] ?? [];
$ctConfig     = $contentTypes[$type] ?? [];

$typeLabel = $ctConfig['label'] ?? ucfirst($type);

// ----------------------------
// Load content (edit mode)
// ----------------------------
$contentData = null;

$id = $_GET['id'] ?? null;
if ($id) {
    $contentData = load_content_by_id_admin((int)$id);

    if (!$contentData) {
        redirect_with_toast(
            "content/?type={$type}",
            'error',
            admin_trans('content_error_not_found', ['type' => $typeLabel])
        );
    }

    $slug = $contentData['slug']; // keep old $slug variable for form display
}

// if there is contentdata, we're editing existing page
$isEdit = !empty($contentData);

// ----------------------------
// Locale
// ----------------------------
$siteLocales    = site_locales();
$defaultLocale  = default_locale();
$requestedLocale = content_editor_requested_locale(
    isset($_GET['locale']) && is_string($_GET['locale']) ? $_GET['locale'] : null
);
$editorLocale   = $requestedLocale ?? $defaultLocale;
$isTranslationEditor = $isEdit && $editorLocale !== $defaultLocale;
$showSharedFields    = !$isTranslationEditor;
$savedTranslationLocales = [];
$currentTranslation = null;

if ($isEdit) {
    $savedTranslationLocales = content_translation_locales([(int) $contentData['id']])[(int) $contentData['id']] ?? [];
}

if ($isTranslationEditor) {
    $currentTranslation = content_translation((int) $contentData['id'], $editorLocale);

    if ($currentTranslation !== null) {
        $contentData['title']      = $currentTranslation['title'];
        $contentData['slug']       = $currentTranslation['slug'];
        $contentData['meta']       = $currentTranslation['meta'];
        $contentData['body']       = $currentTranslation['body'];
        $contentData['components'] = $currentTranslation['body'];
    }

    $slug = (string) $contentData['slug'];
}

$formState       = admin_form_state_from_request();
$editorErrors    = $formState['errors'];
$postedContent   = $formState['values']['content'] ?? null;
$postedTaxonomies = $formState['values']['taxonomies'] ?? null;
$editorTitleError = (string) ($editorErrors['title'] ?? '');
$editorSlugError = (string) ($editorErrors['slug'] ?? '');
$editorScheduleError = (string) ($editorErrors['scheduled_at'] ?? '');

if (is_array($postedContent)) {
    $contentData = $postedContent;
    $slug        = (string) ($contentData['slug'] ?? $slug);
}

$prefix = content_url_prefix($type, $editorLocale);
$url = '/' . ($editorLocale === $defaultLocale ? '' : $editorLocale . '/')
    . ($prefix !== '' ? $prefix . '/' : '')
    . $slug;

// ----------------------------
// Discard a pending autosave
// ----------------------------
// The notice's Dismiss button discards the draft rather than only hiding the
// notice, so a draft the editor does not want cannot linger forever.
if (!$isTranslationEditor && $_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'discard_autosave') {
    if (!$isEdit || !can_edit_content($contentData)) {
        log_activity('security.forbidden', 'content', $id !== null ? (int) $id : null, 'content.edit.own', []);
        http_response_code(403);
        render_admin_forbidden('content.edit.own');
        exit;
    }

    $versionId = (int) ($_POST['version_id'] ?? 0);
    $version   = load_content_version($versionId);

    // Only this item's own autosave can be dismissed.
    if ($version && (int) $version['content_id'] === (int) $contentData['id'] && $version['reason'] === 'autosave') {
        delete_content_version($versionId);

        log_activity('content.autosave_discarded', 'content', (int) $contentData['id'], (string) $contentData['title']);
    }

    redirect_with_toast('content/edit', 'success', admin_trans('editor_autosave_dismissed'), [
        'id'   => (int) $contentData['id'],
        'type' => $type,
    ]);
}

// An autosave newer than the stored row is unsaved work from a tab that went
// away. It is reviewed and restored through the normal version history.
$pendingAutosave = null;

if ($isEdit && !$isTranslationEditor) {
    $pendingAutosave = latest_content_autosave((int) $contentData['id']);

    if ($pendingAutosave && (int) $pendingAutosave['created_at'] <= (int) ($contentData['updated_at'] ?? 0)) {
        $pendingAutosave = null;
    }
}

// ----------------------------
// Load an autosave into the editor
// ----------------------------
// Restoring a draft only fills the form; it never writes the row. Writing it
// would save whatever status the form carried and could publish half-finished
// work. Saving is the explicit step that keeps it.
$restoringAutosave = null;

if ($pendingAutosave && (int) ($_GET['restore_version'] ?? 0) === (int) $pendingAutosave['id']) {
    $restoringAutosave = $pendingAutosave;

    $restoredMeta = json_decode((string) $restoringAutosave['meta'], true);
    $restoredBody = json_decode((string) $restoringAutosave['body'], true);

    $contentData['title']        = (string) $restoringAutosave['title'];
    $contentData['status']       = (string) $restoringAutosave['status'];
    $contentData['layout']       = $restoringAutosave['layout'];
    $contentData['header']       = $restoringAutosave['header'];
    $contentData['footer']       = $restoringAutosave['footer'];
    $contentData['meta']         = is_array($restoredMeta) ? $restoredMeta : [];
    $contentData['body']         = is_array($restoredBody) ? $restoredBody : [];
    $contentData['published_at'] = $restoringAutosave['published_at'];
    $contentData['scheduled_at'] = $restoringAutosave['scheduled_at'];
}

// Pre-publish checklist for whatever the editor is currently showing, so a
// loaded draft is checked as well as the saved row.
$publishChecklist = $isEdit && !$isTranslationEditor ? content_publish_checklist($contentData) : [];

// ----------------------------
// Content values
// ----------------------------
$title           = $contentData['title'] ?? '';
$status          = $contentData['status'] ?? 'draft';
$metaDescription = $contentData['meta']['description'] ?? '';
$components      = $contentData['body'] ?? [];

$headerMobileTitle = trim((string) $title);
if ($headerMobileTitle === '') {
    $headerMobileTitle = $isEdit
        ? $typeLabel
        : admin_trans('editor_create', ['type' => $typeLabel]);
}

// SEO panel: keep the existing meta array.
$meta = is_array($contentData['meta'] ?? null) ? $contentData['meta'] : [];

// Meta fields the content type declares (a project URL, an excerpt, …). The
// theme's own keys, stored beside the SEO ones in the same meta array.
$ctMetaFields = content_meta_fields($ctConfig);

$scheduledDate = '';
if (!empty($contentData['scheduled_at'])) {
    $dt = new DateTime(
        '@' . (int) $contentData['scheduled_at'] // force UTC
    );
    $dt->setTimezone(new DateTimeZone(site_timezone()));

    $scheduledDate = $dt->format('Y-m-d\TH:i');
}

// parent stuff
$allItems = list_content_admin($type);

if ($isEdit) {
    $pathRows = content_path_rows($type, $editorLocale);
    $fullSlug = build_full_slug([
        'id'        => (int) $contentData['id'],
        'slug'      => (string) $contentData['slug'],
        'parent_id' => $contentData['parent_id'] ?? null,
    ], $pathRows);
    $localePrefix = $editorLocale === $defaultLocale ? '' : $editorLocale . '/';
    $url = '/' . $localePrefix . ($prefix ? $prefix . '/' : '') . $fullSlug;
}

// Parent options
$allParents = $allItems;
$currentId = $contentData['id'] ?? null;
$currentParentId = $contentData['parent_id'] ?? null;

// exclude self and descendants from parent options
$excludeIds = $currentId ? array_merge([$currentId], content_descendant_ids($currentId, $allParents)) : [];
$parentOptions = array_filter($allParents, fn($p) => !in_array($p['id'], $excludeIds, true));

// ----------------------------
// Taxonomies this content type offers
// ----------------------------
$pdo = db();

$editorTaxonomies = [];

foreach (content_type_taxonomies($type) as $taxonomyName) {
    $taxonomyConfig = taxonomy_config($taxonomyName);

    $stmt = $pdo->prepare("
        SELECT *
        FROM taxonomy
        WHERE taxonomy_type = ?
        ORDER BY name
    ");
    $stmt->execute([$taxonomyName]);
    $terms = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $selected = [];

    if (is_array($postedTaxonomies)) {
        $selected = array_map('intval', (array) ($postedTaxonomies[$taxonomyName] ?? []));
    } elseif ($isEdit && !empty($contentData['id'])) {
        $stmt = $pdo->prepare("
            SELECT ttr.taxonomy_id
            FROM taxonomy_term_relationships ttr
            INNER JOIN taxonomy t ON t.id = ttr.taxonomy_id
            WHERE ttr.content_type = ?
              AND ttr.content_id = ?
              AND t.taxonomy_type = ?
        ");
        $stmt->execute([$type, $contentData['id'], $taxonomyName]);
        $selected = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    $editorTaxonomies[] = [
        'name'     => $taxonomyName,
        'label'    => taxonomy_label($taxonomyName, true),
        'multiple' => !empty($taxonomyConfig['multiple']),
        'terms'    => $terms,
        'selected' => $selected,
    ];
}

// image files
$stmt = $pdo->prepare("
    SELECT id, original_name, base_path, width, height, alt_text, formats_json
    FROM media
    WHERE mime_type LIKE 'image/%'
    ORDER BY created_at DESC
");
$stmt->execute();
$mediaImages = $stmt->fetchAll(PDO::FETCH_ASSOC);

// The current locale's alt text for the picker, resolved in one query rather
// than one per image. A blank translation falls back to the shared alt text.
$mediaImageTranslations = $editorLocale === $defaultLocale
    ? []
    : media_translation_map(array_map(static fn(array $row): int => (int) $row['id'], $mediaImages));

// Prepare JS-friendly array
$mediaImagesJs = array_map(function($row) use ($editorLocale, $mediaImageTranslations) {
    $alt = (string) ($row['alt_text'] ?? '');
    $translatedAlt = trim((string) ($mediaImageTranslations[(int) $row['id']][$editorLocale]['alt_text'] ?? ''));

    if ($translatedAlt !== '') {
        $alt = $translatedAlt;
    }

    return [
        'id'            => (int)$row['id'],
        'original_name' => $row['original_name'],
        'url'           => media_url_from_row($row),
        'alt'           => $alt,
        'width'         => (int) ($row['width'] ?? 0),
        'height'        => (int) ($row['height'] ?? 0),
    ];
}, $mediaImages);

// ----------------------------
// Layout / header / footer defaults
// ----------------------------
$availableLayouts = $theme['layouts'] ?? [];
$availableHeaders = $theme['headers'] ?? [];
$availableFooters = $theme['footers'] ?? [];

$pageLayout = trim((string) ($contentData['layout'] ?? ''));
$pageHeader = trim((string) ($contentData['header'] ?? ''));
$pageFooter = trim((string) ($contentData['footer'] ?? ''));

if ($pageLayout === '') {
    $pageLayout = $ctConfig['default_layout']
        ?? $settings['default_layout']
        ?? $theme['defaults']['layout'];
}

if ($pageHeader === '') {
    $pageHeader = $ctConfig['default_header']
        ?? $settings['default_header']
        ?? $theme['defaults']['header'];
}

if ($pageFooter === '') {
    $pageFooter = $ctConfig['default_footer']
        ?? $settings['default_footer']
        ?? $theme['defaults']['footer'];
}

// ----------------------------
// Load allowed components
// ----------------------------
// A content type that declares 'editor' => 'rich-text' in theme.php is written
// as one rich-text field: the component its palette names is resolved here, and
// the palette itself is not loaded because there is nothing to add.
$richTextEditor = content_rich_text_editor($ctConfig);

$allowedComponents = $ctConfig['available_components'] ?? [];

$availableComponents = [];

if ($richTextEditor === null) {
    $coreComponentFiles = glob(CORE_PATH . '/components/*.php');
    $themeComponentFiles = glob(CMS_PATH . '/theme/components/*.php');
    $componentFiles = array_merge($coreComponentFiles, $themeComponentFiles);

    foreach ($componentFiles as $file) {
        $name = basename($file, '.php');

        if (!empty($allowedComponents) && !in_array($name, $allowedComponents, true)) {
            continue;
        }

        $component = require $file;

        $schema = $component['schema'] ?? [];

        // A component's "menu" field points at one of the slots declared in
        // theme.php's menu_locations. The options are filled in here so the
        // manifest stays the single source of truth for what slots exist.
        if (isset($schema['menu']) && ($schema['menu']['type'] ?? '') === 'select') {
            $schema['menu']['options'] = $theme['menu_locations'] ?? [];
        }

        // A "content_type" field lets a listing choose which content type it
        // renders. Same rule: the theme manifest decides what can be listed.
        if (isset($schema['content_type']) && ($schema['content_type']['type'] ?? '') === 'select') {
            $schema['content_type']['options'] = array_map(
                static fn(array $config) => $config['label'] ?? 'Unnamed',
                $theme['content_types'] ?? []
            );
        }

        // A field may declare how wide it wants to be. The values are the
        // helper's, so a typo becomes automatic rather than a class the
        // stylesheet does not know.
        $schema = content_component_field_schema($schema);

        $availableComponents[$name] = [
            'label'            => $component['label'] ?? $name,
            'description'      => $component['description'] ?? '',
            'preview'          => component_preview_url($name),
            'schema'           => $schema,
            'variants'         => is_array($component['variants'] ?? null) ? $component['variants'] : [],
            'children'         => $component['children'] ?? 'any',
            'allowed_children' => $component['allowed_children'] ?? [],
        ];
    }

    // Exclude headers & footers
    $excludedComponents = array_unique(array_merge(
        array_keys($availableHeaders),
        array_keys($availableFooters)
    ));

    $availableComponents = array_filter(
        $availableComponents,
        fn ($c, $name) => !in_array($name, $excludedComponents, true),
        ARRAY_FILTER_USE_BOTH
    );

    ksort($availableComponents);
}

// ----------------------------
// The one rich-text field
// ----------------------------
// What it starts with: the rich text already in the body, so a type switched to
// this editor keeps what an editor wrote before the switch.
$richTextLabel = '';
$richTextValue = '';

if ($richTextEditor !== null) {
    $richTextLabel = (string) (content_component_definition($richTextEditor['component'])['label'] ?? $richTextEditor['component']);

    foreach ($components as $component) {
        if (!is_array($component)) {
            continue;
        }

        $props  = is_array($component['props'] ?? null) ? $component['props'] : [];
        $schema = content_component_definition((string) ($component['type'] ?? ''))['schema'] ?? [];

        // The declared component wins; any other component still holding rich
        // text is the fallback for a type whose rich-text component changed.
        if (($component['type'] ?? '') === $richTextEditor['component']
            || ($schema[$richTextEditor['field']]['type'] ?? '') === 'quill') {
            $richTextValue = (string) ($props[$richTextEditor['field']] ?? '');
            break;
        }
    }
}

// ----------------------------
// Render
// ----------------------------
// Editor libraries are vendored locally (no CDN, no build step) and must
// execute before the editor module at the bottom of the page. Sortable powers
// drag ordering in the section list and inside a parent; Quill comes with a
// rich-text field, whether that is a component's or the content type's only
// field.
if ($richTextEditor === null) {
    $pageScripts[] = ['src' => 'admin/assets/vendor/sortable/Sortable.min.js'];
}

$needsQuill = $richTextEditor !== null;

foreach ($availableComponents as $availableComponent) {
    foreach ($availableComponent['schema'] as $field) {
        if (($field['type'] ?? '') === 'quill') {
            $needsQuill = true;
            break 2;
        }
    }
}

if ($needsQuill) {
    $pageStyles[]  = ['href' => 'admin/assets/vendor/quill/quill.snow.css'];
    $pageScripts[] = ['src' => 'admin/assets/vendor/quill/quill.js'];
}

// ----------------------------
// Editor shell
// ----------------------------
// Both editor modes use the canvas shell. The server-rendered fields stay in
// the sidebar; admin/assets/editor-panels.js moves each group into its panel.
$editorShell = true;
$editorMode  = $richTextEditor === null ? 'components' : 'rich-text';

$isHomepage     = $isEdit && $homepageId > 0 && (int) $contentData['id'] === $homepageId;
$editorVisitUrl = $isEdit ? ($isHomepage ? locale_home_url($editorLocale) : url($url)) : '';
$editorPreviewUrl = $isEdit ? preview_url($editorVisitUrl) : '';
$historyCount     = $isEdit ? count_content_versions((int) $contentData['id']) : 0;

$localeTabs = [];

if ($isEdit && count($siteLocales) > 1) {
    foreach ($siteLocales as $code => $label) {
        $query = ['type' => $type, 'id' => (int) $contentData['id']];

        if ($code !== $defaultLocale) {
            $query['locale'] = $code;
        }

        $localeTabs[] = [
            'code'       => $code,
            'label'      => $label,
            'url'        => url('admin/content/edit') . '?' . http_build_query($query),
            'translated' => $code === $defaultLocale || in_array($code, $savedTranslationLocales, true),
            'current'    => $code === $editorLocale,
        ];
    }
}

ob_start();
?>
<div class="editor-workspace"
     data-editor-root
     data-editor-mode="<?= e($editorMode) ?>"
     data-preview-url="<?= e(url('admin/content/preview')) ?>"
     <?= $editorErrors ? 'data-editor-has-errors="1"' : '' ?>
     data-save-state-saved="<?= e(admin_trans('editor_save_state_saved')) ?>"
     data-save-state-dirty="<?= e(admin_trans('editor_save_state_dirty')) ?>">
    <aside class="editor-panel" id="editor-sidebar" aria-label="<?= e(admin_trans('editor_panel_nav')) ?>">
        <div class="editor-drawer-bar">
            <button type="button" class="editor-drawer-close" data-editor-drawer-close aria-label="<?= e(admin_trans('editor_drawer_close')) ?>">
                <?= icon('xmark', 16) ?>
            </button>
        </div>

<?php if ($restoringAutosave): ?>
    <div class="notice notice-info autosave-notice">
        <div class="autosave-notice-text">
            <p><strong><?= e(admin_trans('editor_autosave_viewing_title')) ?></strong></p>
            <p><?= e(admin_trans('editor_autosave_viewing')) ?></p>
        </div>
        <div class="autosave-notice-actions">
            <form method="post" class="inline-form js-confirm-form"
                  data-confirm-title="<?= e(admin_trans('editor_autosave_dismiss')) ?>"
                  data-confirm="<?= e(admin_trans('editor_autosave_discard_confirm')) ?>">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="discard_autosave">
                <input type="hidden" name="version_id" value="<?= (int) $restoringAutosave['id'] ?>">
                <button type="submit" class="btn-small btn-muted"><?= e(admin_trans('editor_autosave_dismiss')) ?></button>
            </form>
        </div>
    </div>
<?php elseif ($pendingAutosave): ?>
    <div class="notice notice-info autosave-notice">
        <div class="autosave-notice-text">
            <p><strong><?= e(admin_trans('editor_autosave_found_title')) ?></strong></p>
            <p><?= e(admin_trans('editor_autosave_found', ['time' => format_local_datetime((int) $pendingAutosave['created_at'], 'Y-m-d H:i')])) ?></p>
        </div>
        <div class="autosave-notice-actions">
            <a class="btn-small btn-primary" href="<?= e(url('admin/content/edit') . '?type=' . urlencode($type) . '&id=' . (int) $contentData['id'] . '&restore_version=' . (int) $pendingAutosave['id']) ?>"><?= e(admin_trans('editor_autosave_review')) ?></a>

            <form method="post" class="inline-form js-confirm-form"
                  data-confirm-title="<?= e(admin_trans('editor_autosave_dismiss')) ?>"
                  data-confirm="<?= e(admin_trans('editor_autosave_discard_confirm')) ?>">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="discard_autosave">
                <input type="hidden" name="version_id" value="<?= (int) $pendingAutosave['id'] ?>">
                <button type="submit" class="btn-small btn-muted"><?= e(admin_trans('editor_autosave_dismiss')) ?></button>
            </form>
        </div>
    </div>
<?php endif; ?>

<?php
/* What a crawler and a social card will show, resolved from seo_metadata() so
   an editor sees the fallbacks the form cannot show (site title, site
   description, default social image). The sidebar renders both previews and
   admin/assets/content-editor.js keeps them in step as the fields are typed. */
$previewPage = [
    'id'           => $contentData['id'] ?? 0,
    'type'         => $type,
    'title'        => (string) ($contentData['title'] ?? ''),
    'status'       => (string) ($contentData['status'] ?? 'draft'),
    'path'         => trim((string) ($url ?? ''), '/'),
    'meta'         => $meta,
    'locale'       => $editorLocale,
    'published_at' => $contentData['published_at'] ?? null,
    'updated_at'   => $contentData['updated_at'] ?? null,
];

$seoPreview    = seo_metadata($previewPage);
$seoPreviewUrl = $seoPreview['canonical'];

// The URL an unsaved item will get: everything before the slug.
$seoPreviewBase = $isEdit
    ? substr($url, 0, max(0, strlen($url) - strlen($fullSlug)))
    : '/' . ($prefix !== '' ? $prefix . '/' : '');

$seoSettings = load_settings();

// Both previews are driven from the same resolved values, so they carry the
// same data attributes and differ only in what they show.
$seoPreviewAttrs = 'data-seo-preview'
    . ' data-url-base="' . e($seoPreviewBase) . '"'
    . ' data-site-url="' . e(site_origin()) . '"'
    . ' data-site-title="' . e($seoPreview['site_name']) . '"'
    . ' data-title-suffix="' . e((string) localized_setting('seo_title_suffix', (string) ($seoPreview['locale'] ?? current_locale()), '')) . '"'
    . ' data-home="' . ((int) ($contentData['id'] ?? 0) > 0 && (int) ($contentData['id'] ?? 0) === (int) ($seoSettings['homepage_id'] ?? 0) ? '1' : '') . '"'
    . ' data-default-description="' . e($seoPreview['description']) . '"'
    . ' data-default-image="' . e($seoPreview['og_image']) . '"'
    . ' data-no-image="' . e(admin_trans('editor_seo_preview_no_image')) . '"'
    . ' data-canonical="' . e((string) ($meta['canonical'] ?? '')) . '"';
?>

<?php if ($isTranslationEditor && $currentTranslation !== null): ?>
    <form id="delete-translation" method="post" action="<?= e(url('admin/content/translation-delete')) ?>"
          class="js-confirm-form" hidden
          data-confirm-title="<?= e(admin_trans('content_translation_delete')) ?>"
          data-confirm="<?= e(admin_trans('content_translation_delete_confirm')) ?>">
        <?= csrf_field() ?>
        <input type="hidden" name="id" value="<?= (int) $contentData['id'] ?>">
        <input type="hidden" name="type" value="<?= e($type) ?>">
        <input type="hidden" name="locale" value="<?= e($editorLocale) ?>">
    </form>
<?php endif; ?>

<form class="flex flex-row content-editor-form gap-lg" id="save" method="post"
      action="<?= url('admin/content/save') ?>"
      data-autosave="<?= $isTranslationEditor ? 'off' : 'on' ?>">
    <?= csrf_field() ?>
    <?php /* The canvas preview is inserted with srcdoc, so it inherits this
             page's CSP; the preview endpoint stamps its inline scripts with this
             same nonce. */ ?>
    <input type="hidden" name="csp_nonce" value="<?= e(csp_nonce()) ?>">
    <input type="hidden" name="type" value="<?= e($type) ?>">
    <input type="hidden" name="locale" value="<?= e($editorLocale) ?>">
    <?php if ($isEdit): ?>
        <input type="hidden" name="id" value="<?= (int)$contentData['id'] ?>">
    <?php endif; ?>

    <?php if ($localeTabs): ?>
        <nav class="editor-locales" aria-label="<?= e(admin_trans('editor_locale_switcher')) ?>">
            <?php foreach ($localeTabs as $tab): ?>
                <a class="editor-locale<?= $tab['current'] ? ' is-active' : '' ?><?= $tab['translated'] ? '' : ' is-missing' ?>"
                   href="<?= e($tab['url']) ?>"<?= $tab['current'] ? ' aria-current="page"' : '' ?>>
                    <span class="editor-locale-label" lang="<?= e($tab['code']) ?>"><?= e($tab['label']) ?></span>
                    <?php if (!$tab['translated']): ?>
                        <span class="editor-locale-state"><?= e(admin_trans('editor_locale_not_translated')) ?></span>
                    <?php endif; ?>
                </a>
            <?php endforeach; ?>
        </nav>
    <?php endif; ?>

    <?php if ($isTranslationEditor): ?>
        <p class="editor-locale-note"><?= e(admin_trans('editor_locale_shared_note')) ?></p>
        <?php if ($currentTranslation !== null): ?>
            <div class="form-actions">
                <button type="submit" form="delete-translation" class="btn-small btn-text-danger">
                    <?= icon('trash', 16) ?>
                    <?= e(admin_trans('content_translation_delete')) ?>
                </button>
            </div>
        <?php endif; ?>
    <?php endif; ?>

    <!-- The editor's own navigation. Fields stay inside this one form; the
         panels only decide what is visible. -->
    <div class="editor-panel-views">
        <section class="editor-panel-view editor-menu" data-editor-panel="menu" hidden>
            <div class="editor-menu-title-row">
                <strong class="editor-menu-title"><?= e($isEdit ? $title : admin_trans('editor_create', ['type' => $typeLabel])) ?></strong>
                <?php if ($isEdit): ?>
                    <a class="editor-menu-visit" href="<?= e($editorVisitUrl) ?>" target="_blank" rel="noopener" title="<?= e(admin_trans('editor_visit', ['type' => $typeLabel])) ?>" aria-label="<?= e(admin_trans('editor_visit', ['type' => $typeLabel])) ?>">
                        <?= icon('open-in-browser', 16) ?>
                    </a>
                <?php endif; ?>
            </div>
            <p class="editor-menu-path"><?= e($url) ?></p>
            <div class="editor-menu-heading">
                <span class="editor-menu-eyebrow"><?= e($typeLabel) ?></span>
                <span class="status status-<?= e($status) ?>"><?= e(content_status_label($status)) ?></span>
            </div>

            <nav class="editor-menu-list" aria-label="<?= e(admin_trans('editor_panel_nav')) ?>">
                <button type="button" class="editor-menu-row" data-editor-panel-target="page">
                    <?= icon('settings', 16) ?>
                    <span><?= e(admin_trans('editor_panel_page')) ?></span>
                    <span class="editor-menu-chevron" aria-hidden="true">&rsaquo;</span>
                </button>
                <button type="button" class="editor-menu-row" data-editor-panel-target="seo">
                    <?= icon('search', 16) ?>
                    <span><?= e(admin_trans('editor_panel_seo')) ?></span>
                    <span class="editor-menu-chevron" aria-hidden="true">&rsaquo;</span>
                </button>
                <?php if ($isEdit && !$isTranslationEditor): ?>
                    <a class="editor-menu-row" href="<?= e(url('admin/content/versions') . '?type=' . urlencode($type) . '&id=' . (int) $contentData['id']) ?>">
                        <?= icon('clock', 16) ?>
                        <span><?= e(admin_trans('editor_panel_versions')) ?></span>
                        <span class="editor-menu-count"><?= (int) $historyCount ?></span>
                        <span class="editor-menu-chevron" aria-hidden="true">&rsaquo;</span>
                    </a>
                <?php endif; ?>
                <?php if ($richTextEditor === null): ?>
                    <button type="button" class="editor-menu-row" data-editor-panel-target="sections">
                        <?= icon('view-grid', 16) ?>
                        <span><?= e(admin_trans('editor_panel_sections')) ?></span>
                        <span class="editor-menu-count"><?= count($components) ?></span>
                        <span class="editor-menu-chevron" aria-hidden="true">&rsaquo;</span>
                    </button>
                <?php else: ?>
                    <button type="button" class="editor-menu-row" data-editor-panel-target="content">
                        <?= icon('post', 16) ?>
                        <span><?= e(admin_trans('editor_panel_content')) ?></span>
                        <span class="editor-menu-chevron" aria-hidden="true">&rsaquo;</span>
                    </button>
                <?php endif; ?>
            </nav>

            <?php if ($richTextEditor === null): ?>
                <button type="button" class="editor-menu-add" data-section-picker-open>
                    <?= icon('plus', 16) ?>
                    <?= e(admin_trans('editor_panel_add')) ?>
                </button>
            <?php endif; ?>

            <a class="editor-section-back" href="<?= e(url('content') . '?type=' . urlencode($type)) ?>">
                <span aria-hidden="true">&larr;</span>
                <?= e(admin_trans('editor_back')) ?>
            </a>
        </section>

        <section class="editor-panel-view" data-editor-panel="page" hidden>
            <button type="button" class="editor-section-back" data-editor-panel-target="menu">
                <span aria-hidden="true">&larr;</span>
                <?= e(admin_trans('editor_back_to_menu')) ?>
            </button>
        </section>
        <section class="editor-panel-view" data-editor-panel="seo" hidden>
            <button type="button" class="editor-section-back" data-editor-panel-target="menu">
                <span aria-hidden="true">&larr;</span>
                <?= e(admin_trans('editor_back_to_menu')) ?>
            </button>
        </section>

        <?php if ($richTextEditor === null): ?>
            <section class="editor-panel-view" data-editor-panel="sections" hidden>
                <button type="button" class="editor-section-back" data-editor-panel-target="menu">
                    <span aria-hidden="true">&larr;</span>
                    <?= e(admin_trans('editor_back_to_menu')) ?>
                </button>
                <div class="editor-panel-heading">
                    <h2><?= e(admin_trans('editor_panel_sections')) ?></h2>
                </div>
                <p class="editor-section-list-help"><?= e(admin_trans('editor_section_list_help')) ?></p>
                <p class="editor-section-list-empty" data-editor-section-empty><?= e(admin_trans('editor_section_list_empty')) ?></p>
                <div class="editor-section-list" data-editor-section-list></div>
                <button type="button" class="editor-menu-add" data-section-picker-open>
                    <?= icon('plus', 16) ?>
                    <?= e(admin_trans('editor_panel_add')) ?>
                </button>
            </section>

            <section class="editor-panel-view" data-editor-panel="section" data-section-view="content" hidden>
                <button type="button" class="editor-section-back" data-editor-panel-target="sections">
                    <span aria-hidden="true">&larr;</span>
                    <?= e(admin_trans('editor_section_back')) ?>
                </button>

                <h2 class="editor-section-heading" data-editor-section-heading></h2>

                <div class="editor-section-tabs" role="group" aria-label="<?= e(admin_trans('editor_section_tabs')) ?>">
                    <button type="button" class="is-active" data-editor-section-view="content" aria-pressed="true"><?= e(admin_trans('editor_panel_content')) ?></button>
                    <button type="button" data-editor-section-view="design" aria-pressed="false"><?= e(admin_trans('editor_design_tab')) ?></button>
                </div>
            </section>
        <?php else: ?>
            <section class="editor-panel-view" data-editor-panel="content" hidden>
                <button type="button" class="editor-section-back" data-editor-panel-target="menu">
                    <span aria-hidden="true">&larr;</span>
                    <?= e(admin_trans('editor_back_to_menu')) ?>
                </button>
            </section>
        <?php endif; ?>
    </div>

    <!-- The server-rendered fields. editor-panels.js moves each group into its
         panel before content-editor.js builds the component cards. -->
    <div class="editor-columns">

    <!-- What the editor is working on: the body card, the content type's own
         fields and its images. -->
    <div class="editor-main">

    <!-- The body: one rich-text card, or the component list. -->
    <?php if ($richTextEditor !== null): ?>
        <!-- This content type is written, not assembled: one rich text field,
             no component list and nothing to add. The field is created from
             #quill-editor-template by admin/assets/content-editor.js, which
             names the input and fills in the saved HTML. -->
        <fieldset class="card rich-text-container" data-editor-group="content">
            <legend><?= e($richTextLabel) ?></legend>
            <div id="rich-text-container"></div>
        </fieldset>
    <?php else: ?>
        <!-- Components -->
        <fieldset class="card components-container" data-editor-group="section">
            <legend><?= e(admin_trans('common_components')) ?></legend>
            <div id="components-container" class=""></div>
        </fieldset>
    <?php endif; ?>

    <!-- Content-type meta fields declared by the theme -->
    <?php if ($ctMetaFields): ?>
        <fieldset class="card" data-editor-group="page" data-editor-order="30">
            <legend><?= e(admin_trans('editor_details')) ?></legend>

            <div class="seo-fields">
                <?php foreach ($ctMetaFields as $metaFieldKey => $metaField): ?>
                    <?php
                    $metaFieldValue = content_meta_field_value($metaField, $meta[$metaFieldKey] ?? '');

                    include CMS_PATH . '/admin/partials/content-meta-field.php';
                    ?>
                <?php endforeach; ?>
            </div>
        </fieldset>
    <?php endif; ?>

    <!-- Presentation images declared by the content type -->
    <?php $ctImageFields = is_array($ctConfig['images'] ?? null) ? $ctConfig['images'] : []; ?>
    <?php if ($ctImageFields): ?>
        <fieldset class="card" data-editor-group="page" data-editor-order="40">
            <legend><?= e(admin_trans('editor_images')) ?></legend>

            <div class="seo-fields">
                <?php foreach ($ctImageFields as $imageKey => $imageField): ?>
                    <?php
                    $imageLabel = (string) ($imageField['label'] ?? $imageKey);
                    $imageValue = $meta[$imageKey] ?? '';

                    if (!empty($imageField['multiple'])) {
                        $imageValues = array_values(array_filter(
                            is_array($imageValue) ? $imageValue : [$imageValue],
                            static fn($item): bool => (string) $item !== ''
                        ));
                        $imageInputName = 'meta_' . $imageKey . '[]';
                    }
                    ?>

                    <?php if (empty($imageField['multiple'])): ?>
                        <label class="field" for="meta-<?= e($imageKey) ?>">
                            <span class="field-label"><?= e($imageLabel) ?></span>
                            <div class="image-picker-wrapper">
                                <input class="field-input" type="text" id="meta-<?= e($imageKey) ?>"
                                    name="meta_<?= e($imageKey) ?>" value="<?= e((string) $imageValue) ?>" data-image-picker>
                                <img class="image-preview" alt="<?= e(admin_trans('media_no_image')) ?>">
                                <div class="image-picker-actions">
                                    <button type="button" class="select-image-btn"><?= e(admin_trans('media_select_image')) ?></button>
                                    <button type="button" class="clear-image-btn"><?= e(admin_trans('common_clear')) ?></button>
                                </div>
                            </div>
                        </label>
                    <?php else: ?>
                        <div class="field">
                            <span class="field-label"><?= e($imageLabel) ?></span>
                            <div class="gallery-rows" id="gallery-<?= e($imageKey) ?>" data-gallery-name="<?= e($imageInputName) ?>">
                                <!-- Sentinel row: removing every image still submits the field, so it can be cleared. -->
                                <input type="hidden" name="<?= e($imageInputName) ?>" value="">
                                <?php foreach ($imageValues as $imageRow): ?>
                                    <div class="gallery-row">
                                        <div class="image-picker-wrapper">
                                            <input class="field-input" type="text"
                                                name="<?= e($imageInputName) ?>" value="<?= e((string) $imageRow) ?>" data-image-picker>
                                            <img class="image-preview" alt="<?= e(admin_trans('media_no_image')) ?>">
                                            <div class="image-picker-actions">
                                                <!-- This row's Remove control is the image's clear action. -->
                                                <button type="button" class="select-image-btn"><?= e(admin_trans('media_select_image')) ?></button>
                                            </div>
                                        </div>
                                        <button type="button" class="btn btn-small btn-muted remove-gallery-image"><?= e(admin_trans('editor_gallery_remove')) ?></button>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                            <button type="button" class="btn btn-small btn-secondary add-gallery-image" data-gallery="gallery-<?= e($imageKey) ?>"><?= e(admin_trans('editor_gallery_add')) ?></button>
                        </div>
                    <?php endif; ?>
                <?php endforeach; ?>
            </div>
        </fieldset>
    <?php endif; ?>

    <!-- SEO & social fields, in the cards seo_editable_field_groups() names.
         What they produce is previewed in the sidebar. -->
    <?php foreach (seo_editable_field_groups() as $seoGroup): ?>
        <fieldset class="card" data-editor-group="seo" data-editor-order="10">
            <legend><?= e($seoGroup['label']) ?></legend>

            <div class="seo-fields">
                <?php foreach ($seoGroup['fields'] as $key => $field): ?>
                    <?php
                    $fieldValue = (string) ($meta[$key] ?? '');
                    $inputName  = 'meta_' . $key;
                    $fieldId    = 'seo-' . $key;
                    ?>
                    <label class="field" for="<?= e($fieldId) ?>">
                        <span class="field-label"><?= e($field['label']) ?></span>

                        <?php if (($field['type'] ?? 'text') === 'textarea'): ?>
                            <textarea class="field-input" id="<?= e($fieldId) ?>" name="<?= e($inputName) ?>"
                                rows="2" <?= !empty($field['max']) ? 'maxlength="' . (int) $field['max'] . '"' : '' ?>
                            ><?= e($fieldValue) ?></textarea>
                        <?php elseif (($field['type'] ?? 'text') === 'media'): ?>
                            <div class="image-picker-wrapper">
                                <input class="field-input" type="text" id="<?= e($fieldId) ?>" name="<?= e($inputName) ?>"
                                    value="<?= e($fieldValue) ?>" data-image-picker>
                                <img class="image-preview" alt="<?= e(admin_trans('media_no_image')) ?>">
                                <div class="image-picker-actions">
                                    <button type="button" class="select-image-btn"><?= e(admin_trans('media_select_image')) ?></button>
                                    <button type="button" class="clear-image-btn"><?= e(admin_trans('common_clear')) ?></button>
                                </div>
                            </div>
                        <?php else: ?>
                            <input class="field-input" type="text" id="<?= e($fieldId) ?>" name="<?= e($inputName) ?>"
                                value="<?= e($fieldValue) ?>"
                                <?= !empty($field['max']) ? 'maxlength="' . (int) $field['max'] . '"' : '' ?>>
                        <?php endif; ?>

                        <?php if (!empty($field['help'])): ?>
                            <small><?= e($field['help']) ?></small>
                        <?php endif; ?>
                    </label>
                <?php endforeach; ?>
            </div>
        </fieldset>
    <?php endforeach; ?>

    </div>
    <!-- /editor-main -->

    <!-- Sidebar -->
    <div id="sidebar-container" class="sidebar-container">

        <!-- Content Info -->
        <fieldset class="card" data-editor-group="page" data-editor-order="10">
            <legend><?= e($typeLabel) ?> <?= e(admin_trans('editor_info')) ?></legend>

            <label>
                <?= e(admin_trans('content_title')) ?>:
                <input type="text" id="title" name="title" value="<?= e($title) ?>" required<?= $editorTitleError !== '' ? ' aria-invalid="true"' : '' ?>>
                <?php if ($editorTitleError !== ''): ?>
                    <span class="field-error"><?= e($editorTitleError) ?></span>
                <?php endif; ?>
            </label>

            <label>
                <?= e(admin_trans('common_slug')) ?>:
                <input type="text" id="slug" name="slug" value="<?= e($slug) ?>"<?= $editorSlugError !== '' ? ' aria-invalid="true"' : '' ?>>
                <?php if ($editorSlugError !== ''): ?>
                    <span class="field-error"><?= e($editorSlugError) ?></span>
                <?php endif; ?>
            </label>

            <?php if ($showSharedFields): ?>
            <?php foreach ($editorTaxonomies as $taxonomy): ?>
            <label>
                <?= e($taxonomy['label']) ?>
                <?php if ($taxonomy['multiple']): ?>
                    <select name="taxonomies[<?= e($taxonomy['name']) ?>][]" multiple size="6">
                        <?php foreach ($taxonomy['terms'] as $term): ?>
                            <option
                                value="<?= (int) $term['id'] ?>"
                                <?= in_array((int) $term['id'], $taxonomy['selected'], true) ? 'selected' : '' ?>>
                                <?= e($term['name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <small><?= e(admin_trans('editor_hold_ctrl')) ?></small>
                <?php else: ?>
                    <select name="taxonomies[<?= e($taxonomy['name']) ?>]">
                        <option value=""><?= e(admin_trans('common_none')) ?></option>
                        <?php foreach ($taxonomy['terms'] as $term): ?>
                            <option
                                value="<?= (int) $term['id'] ?>"
                                <?= in_array((int) $term['id'], $taxonomy['selected'], true) ? 'selected' : '' ?>>
                                <?= e($term['name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                <?php endif; ?>
            </label>
            <?php endforeach; ?>

            <label>
                <?= e(admin_trans('editor_parent')) ?>:
                <select name="parent_id">
                    <option value=""><?= e(admin_trans('editor_no_parent')) ?></option>
                    <?php foreach ($parentOptions as $p): ?>
                        <option
                            value="<?= (int) $p['id'] ?>"
                            <?= ($currentParentId === $p['id'] && $p['id'] !== null) ? 'selected' : '' ?>
                        >
                            <?= e($p['title']) ?> (<?= e($p['slug']) ?>)
                        </option>
                    <?php endforeach; ?>
                </select>
            </label>

            <label>
                <?= e(admin_trans('common_status')) ?>:
                <select name="status">
                    <?php foreach (content_statuses() as $statusOption): ?>
                        <?php
                        // Publishing is an editorial capability; authors may
                        // save drafts only. The server enforces this again.
                        $statusAllowed = $statusOption !== 'published' || admin_can('content.publish');

                        if (!$statusAllowed && $statusOption !== $status) {
                            continue;
                        }
                        ?>
                        <option value="<?= e($statusOption) ?>" <?= $status === $statusOption ? 'selected' : '' ?>>
                            <?= e(admin_trans('status_' . $statusOption)) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <?php if (!admin_can('content.publish')): ?>
                    <small><?= e(admin_trans('editor_author_cannot_publish')) ?></small>
                <?php endif; ?>
            </label>

            <label id="scheduled-container">
                <?= e(admin_trans('editor_scheduled_publish')) ?>:
                <input 
                    type="datetime-local" 
                    name="scheduled_at" 
                    value="<?= $scheduledDate ?>"
                    <?= $editorScheduleError !== '' ? 'aria-invalid="true"' : '' ?>
                >
                <small><?= e(admin_trans('editor_schedule_help')) ?></small>
                <?php if ($editorScheduleError !== ''): ?>
                    <span class="field-error"><?= e($editorScheduleError) ?></span>
                <?php endif; ?>
            </label>
            <?php endif; ?>

        </fieldset>

        <!-- Layout -->
        <?php if ($showSharedFields): ?>
        <fieldset class="card" data-editor-group="page" data-editor-order="20">
            <legend><?= e(admin_trans('editor_layout_theme')) ?></legend>

            <label>
                <?= e(admin_trans('editor_layout')) ?>:
                <select name="layout">
                    <?php foreach ($availableLayouts as $val => $label): ?>
                        <option value="<?= e($val) ?>" <?= $val === $pageLayout ? 'selected' : '' ?>>
                            <?= e($label) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </label>

            <label>
                <?= e(admin_trans('editor_header')) ?>:
                <select name="header">
                    <?php foreach ($availableHeaders as $val => $label): ?>
                        <option value="<?= e($val) ?>" <?= $val === $pageHeader ? 'selected' : '' ?>>
                            <?= e($label) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </label>

            <label>
                <?= e(admin_trans('editor_footer')) ?>:
                <select name="footer">
                    <?php foreach ($availableFooters as $val => $label): ?>
                        <option value="<?= e($val) ?>" <?= $val === $pageFooter ? 'selected' : '' ?>>
                            <?= e($label) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </label>
        </fieldset>
        <?php endif; ?>

        <?php if ($publishChecklist): ?>
            <!-- Pre-publish checklist -->
            <fieldset class="card" data-editor-group="page" data-editor-order="50">
                <legend><?= e(admin_trans('checklist_title')) ?></legend>
                <ul class="checklist">
                    <?php foreach ($publishChecklist as $item): ?>
                        <?php $state = $item['ok'] ? 'ok' : ($item['level'] === 'block' ? 'block' : 'warn'); ?>
                        <li class="checklist-item" data-state="<?= e($state) ?>">
                            <span class="checklist-mark" aria-hidden="true"><?= $item['ok'] ? '&#10003;' : '!' ?></span>
                            <span>
                                <?= e(admin_trans('checklist_rule_' . $item['rule'])) ?>
                                <?php if (!$item['ok'] && $item['detail'] !== ''): ?>
                                    <small><?= e($item['detail']) ?></small>
                                <?php endif; ?>
                                <?php if (!$item['ok'] && $item['level'] === 'block'): ?>
                                    <small><?= e(admin_trans('checklist_blocks')) ?></small>
                                <?php endif; ?>
                            </span>
                        </li>
                    <?php endforeach; ?>
                </ul>
            </fieldset>
        <?php endif; ?>

        <!-- What the SEO fields produce, beside the editor rather than in it. -->
        <fieldset class="card" data-editor-group="seo" data-editor-order="20">
            <legend><?= e(admin_trans('editor_seo_preview_search_card')) ?></legend>

            <div class="seo-preview" <?= $seoPreviewAttrs ?>>
                <div class="seo-snippet">
                    <span class="seo-snippet-url" data-preview-url><?= e((string) preg_replace('#^https?://#', '', $seoPreviewUrl)) ?></span>
                    <span class="seo-snippet-title" data-preview-title><?= e($seoPreview['title']) ?></span>
                    <span class="seo-snippet-text" data-preview-description><?= e($seoPreview['description']) ?></span>
                </div>
            </div>
        </fieldset>

        <fieldset class="card" data-editor-group="seo" data-editor-order="30">
            <legend><?= e(admin_trans('editor_seo_preview_social_card')) ?></legend>

            <div class="seo-preview" <?= $seoPreviewAttrs ?>>
                <div class="seo-card">
                    <div class="seo-card-image" data-preview-image>
                        <?php if ($seoPreview['og_image'] !== ''): ?>
                            <img src="<?= e($seoPreview['og_image']) ?>" alt="">
                        <?php else: ?>
                            <span class="seo-card-image-empty"><?= e(admin_trans('editor_seo_preview_no_image')) ?></span>
                        <?php endif; ?>
                    </div>

                    <div class="seo-card-body">
                        <span class="seo-card-domain" data-preview-domain><?= e((string) parse_url($seoPreviewUrl, PHP_URL_HOST)) ?></span>
                        <span class="seo-card-title" data-preview-card-title><?= e($seoPreview['og_title']) ?></span>
                        <span class="seo-card-text" data-preview-card-description><?= e($seoPreview['og_description']) ?></span>
                    </div>
                </div>
            </div>
        </fieldset>

        </div>
        <!-- /sidebar-container -->

    </div>
    <!-- /editor-columns -->

</form>

    </aside>

    <div class="editor-drawer-backdrop" data-editor-drawer-close hidden></div>

    <section class="editor-canvas" aria-label="<?= e(admin_trans('editor_canvas_title')) ?>">
        <?php if ($editorErrors): ?>
            <div class="editor-validation-errors">
                <?php
                $formErrors = $editorErrors;
                include CMS_PATH . '/admin/partials/form-errors.php';
                ?>
            </div>
        <?php endif; ?>

        <div class="editor-canvas-bar">
            <button type="button" class="editor-drawer-toggle" data-editor-drawer-toggle aria-controls="editor-sidebar" aria-expanded="false">
                <?= icon('menu', 16) ?>
                <?= e(admin_trans('editor_drawer_open')) ?>
            </button>

            <div class="editor-view-controls">
                <div class="editor-devices" role="group" aria-label="<?= e(admin_trans('editor_device_group')) ?>">
                    <button type="button" data-editor-device="desktop" aria-pressed="true"><?= e(admin_trans('editor_device_desktop')) ?></button>
                    <button type="button" data-editor-device="tablet" aria-pressed="false"><?= e(admin_trans('editor_device_tablet')) ?></button>
                    <button type="button" data-editor-device="mobile" aria-pressed="false"><?= e(admin_trans('editor_device_mobile')) ?></button>
                </div>

                <label class="editor-scale">
                    <span class="off-screen"><?= e(admin_trans('editor_scale')) ?></span>
                    <select data-editor-scale>
                        <option value="auto">Auto</option>
                        <option value="50">50 %</option>
                        <option value="75">75 %</option>
                        <option value="100">100 %</option>
                        <option value="125">125 %</option>
                        <option value="150">150 %</option>
                    </select>
                </label>
            </div>

            <div class="editor-canvas-actions">
                <span class="editor-save-state" data-editor-save-state role="status"><?= e(admin_trans('editor_save_state_saved')) ?></span>
                <?php if ($isEdit): ?>
                    <a class="btn-small btn-preview" href="<?= e($editorPreviewUrl) ?>" target="_blank" rel="noopener" title="<?= e(admin_trans('editor_preview_title')) ?>"><?= e(admin_trans('common_preview')) ?></a>
                <?php endif; ?>
                <button class="btn-small btn-primary" type="submit" form="save"><?= e(admin_trans('editor_save', ['type' => $typeLabel])) ?></button>
            </div>
        </div>

        <div class="editor-canvas-viewport" data-editor-viewport>
            <iframe class="editor-canvas-frame" data-editor-frame title="<?= e(admin_trans('editor_canvas_title')) ?>"></iframe>
        </div>
    </section>
</div>
<!-- /editor-workspace -->

<script nonce="<?= e(csp_nonce()) ?>">
window.availableComponents = <?= json_encode($availableComponents) ?>;
window.initialComponents   = <?= json_encode($components) ?>;
<?php /* The single field: which input the editor fills in, and what it holds. */ ?>
window.richTextField = <?= $richTextEditor === null ? 'null' : json_encode([
    'component' => $richTextEditor['component'],
    'name'      => 'components[0][props][' . $richTextEditor['field'] . ']',
    'value'     => $richTextValue,
]) ?>;
window.mediaImages = <?= json_encode($mediaImagesJs, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) ?>;
window.csrfToken = <?= json_encode(csrf_token()) ?>;
</script>

<?php include CMS_PATH . '/admin/partials/image-picker.php'; ?>
<?php include CMS_PATH . '/admin/partials/content-link-picker.php'; ?>
<?php include CMS_PATH . '/admin/partials/icon-picker.php'; ?>
<?php if ($richTextEditor === null): ?>
    <?php include CMS_PATH . '/admin/partials/component-picker.php'; ?>
<?php endif; ?>
<?php include CMS_PATH . '/admin/partials/content-editor-templates.php'; ?>
<script type="module" src="<?= admin_asset('admin/assets/editor-panels.js') ?>"></script>
<script type="module" src="<?= admin_asset('admin/assets/content-editor.js') ?>"></script>
<script type="module" src="<?= admin_asset('admin/assets/editor-canvas.js') ?>"></script>

<?php
$content = ob_get_clean();

ob_start();
?>
<h3><?= e(admin_trans('editor_title')) ?></h3>
<p><?= e(admin_trans('editor_help')) ?></p>
<ul>
    <li><?= e(admin_trans('editor_help_components')) ?></li>
    <li><?= e(admin_trans('editor_help_status')) ?></li>
    <li><?= e(admin_trans('editor_help_preview')) ?></li>
</ul>
<?php
$pageHelp = ob_get_clean();
$docsLink = ['tab' => 'editor', 'section' => 'drafts-scheduling-and-preview'];

include CMS_PATH . '/admin/partials/layout.php';
