<?php
// admin/media/index.php

$pageTitle = admin_trans('media_title');

$pdo = db();

// ----------------------------
// Filters
// ----------------------------
$search = trim($_GET['q'] ?? '');

// File-type tabs, counted over every file so each tab keeps its own total
// while a search or a type filter is active.
$typeCounts = [];

foreach ($pdo->query("SELECT original_name FROM media") as $nameRow) {
    $extension = strtolower(pathinfo((string) $nameRow['original_name'], PATHINFO_EXTENSION));

    $typeCounts[$extension] = ($typeCounts[$extension] ?? 0) + 1;
}

ksort($typeCounts);

$totalCount = array_sum($typeCounts);

$type = strtolower(trim((string) ($_GET['type'] ?? '')));

if ($type !== '' && !isset($typeCounts[$type])) {
    $type = '';
}

// URL that preserves the current filters while changing one of them.
$filterUrl = function (array $overrides = []) use ($type, $search): string {
    $query = array_filter(array_merge([
        'type' => $type,
        'q'    => $search,
    ], $overrides), static fn($value) => $value !== '' && $value !== null);

    return url('admin/media') . ($query ? '?' . http_build_query($query) : '');
};

// ----------------------------
// Load one page of files
// ----------------------------
// A library grows without bound, so the list is paged and the filters are
// applied by the database rather than to a full result set in PHP.
$perPage = 24;
$page    = pagination_current_page();

$where  = [];
$params = [];

if ($search !== '') {
    $where[] = "(
        original_name LIKE :q ESCAPE '\\'
        OR alt_text LIKE :q ESCAPE '\\'
        OR description LIKE :q ESCAPE '\\'
        OR caption LIKE :q ESCAPE '\\'
        OR EXISTS (
            SELECT 1 FROM media_translations mt
            WHERE mt.media_id = media.id
              AND (
                  mt.alt_text LIKE :q ESCAPE '\\'
                  OR mt.description LIKE :q ESCAPE '\\'
                  OR mt.caption LIKE :q ESCAPE '\\'
              )
        )
    )";
    $params['q'] = '%' . like_escape($search) . '%';
}

if ($type !== '') {
    // The extension is whatever follows the last dot, and LIKE is
    // case-insensitive, so this matches the tab the editor clicked.
    $where[] = "original_name LIKE :ext";
    $params['ext'] = '%.' . $type;
}

$whereSql = $where ? ' WHERE ' . implode(' AND ', $where) : '';

$countStmt = $pdo->prepare("SELECT COUNT(*) FROM media{$whereSql}");
$countStmt->execute($params);
$total = (int) $countStmt->fetchColumn();

$stmt = $pdo->prepare(
    "SELECT * FROM media{$whereSql} ORDER BY created_at DESC LIMIT {$perPage} OFFSET "
    . pagination_offset($page, $perPage)
);
$stmt->execute($params);
$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

$result = pagination_result($rows, $total, $page, $perPage);

$mediaFiles = [];

// Where each file is used, so deleting one can say what it would break. Built
// in one pass for the whole library rather than a query per row.
$usage = $rows ? media_usage_map() : [];

$mediaTranslationLocales = site_locales();
unset($mediaTranslationLocales[default_locale()]);
$mediaDefaultLocaleCode = default_locale();
$mediaDefaultLocaleLabel = (string) (site_locales()[$mediaDefaultLocaleCode] ?? $mediaDefaultLocaleCode);

$mediaTranslations = $mediaTranslationLocales
    ? media_translation_map(array_map(static fn(array $row): int => (int) $row['id'], $rows))
    : [];

foreach ($rows as $row) {
    $formats = json_decode($row['formats_json'], true) ?? [];

    // Webp uploads made before the ladder stopped repeating its own format can
    // list the same variant twice; the file table only needs it once.
    foreach ($formats as $format => $paths) {
        $formats[$format] = array_values(array_unique((array) $paths));
    }

    $isImage = str_starts_with((string) $row['mime_type'], 'image/');
    $editSourceUrl = media_is_editable_image($row) ? media_edit_source_url($row) : '';

    // The webp variant is the lightest to load; otherwise the first format.
    // Kept relative to the media directory, like the entries in formats_json.
    $previewPath = null;

    if (!empty($formats['webp'])) {
        $previewPath = $formats['webp'][0];
    } elseif (!empty($formats)) {
        $firstFormat = reset($formats);
        if (!empty($firstFormat)) {
            $previewPath = $firstFormat[0];
        }
    }

    // Dimensions of each stored variant, so the picker can show what you are
    // about to copy. Read from the row's stored size map rather than the files:
    // probing every variant on disk cost one read per file per page view.
    $sizes = json_decode((string) $row['sizes_json'], true);
    $sizes = is_array($sizes) ? $sizes : [];

    $variantSizes = [];

    foreach ($formats as $format => $paths) {
        foreach ((array) $paths as $path) {
            // A variant's filename carries its width (`photo-640.webp`); the file
            // without one is the full-size copy.
            $variantWidth = preg_match('/-(\d+)\.[a-z0-9]+$/i', $path, $matches)
                ? (int) $matches[1]
                : (int) ($row['width'] ?? 0);

            $entry = $sizes[$variantWidth] ?? null;

            $variantSizes[$format][$path] = is_array($entry) && isset($entry['width'], $entry['height'])
                ? ['width' => (int) $entry['width'], 'height' => (int) $entry['height']]
                : null;
        }
    }

    $translations = [];

    foreach ($mediaTranslationLocales as $localeCode => $localeLabel) {
        $translation = $mediaTranslations[(int) $row['id']][$localeCode] ?? [];

        $translations[$localeCode] = [
            'alt'         => (string) ($translation['alt_text'] ?? ''),
            'description' => (string) ($translation['description'] ?? ''),
            'caption'     => (string) ($translation['caption'] ?? ''),
        ];
    }

    $mediaFiles[] = [
        'id'            => (int) $row['id'],
        'base_path'     => (string) $row['base_path'],
        'preview_path'  => $previewPath,
        'original_name' => (string) $row['original_name'],
        'mime'          => (string) $row['mime_type'],
        'size'          => round((int) $row['original_size'] / 1024, 1) . ' KB',
        'width'         => (int) ($row['width'] ?? 0),
        'height'        => (int) ($row['height'] ?? 0),
        'alt'           => (string) ($row['alt_text'] ?? ''),
        'description'   => (string) ($row['description'] ?? ''),
        'caption'       => (string) ($row['caption'] ?? ''),
        'created_at'    => format_local_datetime((int) $row['created_at'], 'Y-m-d H:i'),
        'formats'       => $formats,
        'variant_sizes' => $variantSizes,
        'is_image'      => $isImage,
        'extension'     => strtoupper(pathinfo((string) $row['original_name'], PATHINFO_EXTENSION)),
        'usage'         => $usage[(int) $row['id']] ?? [],
        'translations'  => $translations,
        'editable'      => $editSourceUrl !== '',
        'edit_url'      => $editSourceUrl,
        'transform'     => media_transform_decode($row['transform_json'] ?? null),
    ];
}

ob_start();
?>

<div class="page-header">
    <div class="page-title">
        <h2><?= e(admin_trans('media_title')) ?></h2>
        <p><?= e(admin_trans('media_intro')) ?></p>
    </div>

    <div class="page-actions">
        <?php /* The file input posts the form it is linked to by id, so the button
                 sits straight in the header like the page actions elsewhere. */ ?>
        <form id="media-upload" action="<?= url('admin/media/save') ?>" method="post"
              enctype="multipart/form-data" hidden>
            <?= csrf_field() ?>
        </form>

        <label class="btn-primary media-upload">
            <?= icon('plus', 16) ?><?= e(admin_trans('media_upload')) ?>
            <input type="file" name="file" form="media-upload" class="visually-hidden" required
                   data-autosubmit>
        </label>
    </div>
</div>

<div class="content-filters">
    <div class="status-tabs">
        <a href="<?= e($filterUrl(['type' => ''])) ?>"
           class="status-tab <?= $type === '' ? 'active' : '' ?>">
            <?= e(admin_trans('media_all_files')) ?>
            <span class="status-tab-count"><?= (int) $totalCount ?></span>
        </a>
        <?php foreach ($typeCounts as $extension => $count): ?>
            <?php if ($extension === '') continue; ?>
            <a href="<?= e($filterUrl(['type' => $extension])) ?>"
               class="status-tab <?= $type === $extension ? 'active' : '' ?>">
                <?= e(strtoupper($extension)) ?>
                <span class="status-tab-count"><?= (int) $count ?></span>
            </a>
        <?php endforeach; ?>
    </div>

    <form method="get" class="content-search">
        <?php if ($type !== ''): ?>
            <input type="hidden" name="type" value="<?= e($type) ?>">
        <?php endif; ?>
        <label class="off-screen" for="media-search"><?= e(admin_trans('media_search_files')) ?></label>
        <input type="search" id="media-search" name="q" value="<?= e($search) ?>"
               placeholder="<?= e(admin_trans('media_search_files')) ?>">
        <?php if ($search !== ''): ?>
            <a href="<?= e($filterUrl(['q' => ''])) ?>" class="btn-small btn-muted"><?= e(admin_trans('common_clear')) ?></a>
        <?php endif; ?>
    </form>
</div>

<?php if (!$mediaFiles): ?>
    <div class="empty-state">
        <span class="empty-state-icon" aria-hidden="true"><?= icon('media-image', 24) ?></span>
        <p class="empty-state-title">
            <?= $type !== '' || $search !== ''
                ? e(admin_trans('media_empty_filtered'))
                : e(admin_trans('media_empty')) ?>
        </p>
        <?php if ($type === '' && $search === ''): ?>
            <p><?= e(admin_trans('media_empty_help')) ?></p>
        <?php endif; ?>
    </div>
<?php else: ?>
    <?php /* Bulk actions live in their own form outside the table: every row
             already holds a delete form, and forms cannot nest. The row
             checkboxes join it with the form attribute. */ ?>
    <form id="bulk-form" method="post" action="<?= url('admin/media/bulk') ?>" class="bulk-toolbar js-confirm-form" hidden
          data-confirm-title="<?= e(admin_trans('media_delete_selected')) ?>"
          data-confirm="<?= e(admin_trans('media_bulk_confirm')) ?>">
        <?= csrf_field() ?>

        <span class="bulk-count"><strong id="bulk-count">0</strong> <?= e(admin_trans('bulk_selected')) ?></span>

        <button type="submit" class="btn-small btn-danger"><?= e(admin_trans('media_delete_selected')) ?></button>
        <button type="button" class="btn-small btn-muted" id="bulk-clear"><?= e(admin_trans('bulk_clear_selection')) ?></button>
    </form>

    <table class="content-table">
        <thead>
            <tr>
                <th class="col-select">
                    <input type="checkbox" id="bulk-select-all" aria-label="<?= e(admin_trans('bulk_select_all')) ?>">
                </th>
                <th class="media-thumb"><?= e(admin_trans('media_preview')) ?></th>
                <th><?= e(admin_trans('common_name')) ?></th>
                <th><?= e(admin_trans('common_type')) ?></th>
                <th><?= e(admin_trans('media_dimensions')) ?></th>
                <th><?= e(admin_trans('common_size')) ?></th>
                <th><?= e(admin_trans('common_created')) ?></th>
                <th class="col-actions-icons"><?= e(admin_trans('common_actions')) ?></th>
            </tr>
        </thead>
        <tbody>
        <?php foreach ($mediaFiles as $file): ?>
            <?php
            /* Deleting a file a page still uses breaks that page, so the
               confirmation names what uses it. Three is enough to make the
               point; the count says how many there really are. */
            $usageShown = array_slice($file['usage'], 0, 3);
            $deleteMessage = $file['usage']
                ? admin_trans('media_delete_confirm_used', [
                    'name'  => $file['original_name'],
                    'count' => count($file['usage']),
                    'list'  => implode('; ', $usageShown) . (count($usageShown) < count($file['usage']) ? ' …' : ''),
                ])
                : admin_trans('media_delete_confirm', ['name' => $file['original_name']]);
            ?>
            <?php /* The row carries its own record: both the name and the pencil
                       open the same dialog, and the payload is written once. */ ?>
            <tr data-media="<?= e(json_encode($file, JSON_HEX_APOS | JSON_HEX_QUOT)) ?>">
                <td>
                    <input type="checkbox" class="bulk-row" name="ids[]" value="<?= (int) $file['id'] ?>"
                           form="bulk-form" aria-label="<?= e($file['original_name']) ?>">
                </td>
                <td class="media-thumb">
                    <?php if ($file['is_image'] && $file['preview_path']): ?>
                        <picture>
                            <?php if (!empty($file['formats']['webp'])): ?>
                                <source type="image/webp" srcset="<?= e(url('media/' . $file['formats']['webp'][0])) ?>">
                            <?php endif; ?>
                            <img src="<?= e(url('media/' . ($file['formats']['jpg'][0] ?? $file['preview_path']))) ?>"
                                 loading="lazy" alt="">
                        </picture>
                    <?php else: ?>
                        <span class="media-thumb-ext"><?= e($file['extension'] !== '' ? $file['extension'] : 'FILE') ?></span>
                    <?php endif; ?>
                </td>
                <td>
                    <button type="button" class="btn-text js-media-view">
                        <span><?= e($file['original_name']) ?></span>
                    </button>
                </td>
                <td><?= e($file['mime']) ?></td>
                <td>
                    <?= $file['width'] > 0 && $file['height'] > 0
                        ? e($file['width'] . '×' . $file['height'])
                        : '—' ?>
                </td>
                <td><?= e($file['size']) ?></td>
                <td><?= e($file['created_at']) ?></td>
                <?php /* The buttons live in their own box: a flex cell would drop
                           out of the table's layout and its borders would sit
                           away from the row's. */ ?>
                <td class="col-actions-icons">
                    <div class="actions media-actions">
                        <button type="button" class="btn-text btn-icon js-media-view"
                                title="<?= e(admin_trans('common_details')) ?>"
                                aria-label="<?= e(admin_trans('common_details')) ?>">
                            <?= icon('edit', 16) ?>
                        </button>

                        <form method="post" action="<?= url('admin/media/remove') ?>"
                              class="inline-form js-confirm-form"
                              data-confirm-title="<?= e(admin_trans('media_delete')) ?>"
                              data-confirm="<?= e($deleteMessage) ?>">
                            <?= csrf_field() ?>
                            <input type="hidden" name="id" value="<?= (int) $file['id'] ?>">
                            <button type="submit" class="btn-delete btn-small btn-icon"
                                    title="<?= e(admin_trans('common_delete')) ?>"
                                    aria-label="<?= e(admin_trans('common_delete')) ?>">
                                <?= icon('trash', 16) ?>
                            </button>
                        </form>
                    </div>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
<?php endif; ?>

<?php
// Rendered outside the list so an out-of-range page still offers a way back.
if ((int) $result['pages'] > 1) {
    ?>
    <nav class="pagination" aria-label="<?= e(admin_trans('media_pages')) ?>">
        <?php if ((int) $result['page'] > 1): ?>
            <a class="btn-secondary btn-small" href="<?= e(pagination_url(url('admin/media'), (int) $result['page'] - 1, ['type' => $type, 'q' => $search])) ?>">&larr; <?= e(admin_trans('common_previous')) ?></a>
        <?php endif; ?>
        <span class="text-muted">
            <?= e(admin_trans('common_page_of', ['page' => (int) $result['page'], 'pages' => (int) $result['pages']])) ?>
        </span>
        <?php if ((int) $result['page'] < (int) $result['pages']): ?>
            <a class="btn-secondary btn-small" href="<?= e(pagination_url(url('admin/media'), (int) $result['page'] + 1, ['type' => $type, 'q' => $search])) ?>"><?= e(admin_trans('common_next')) ?> &rarr;</a>
        <?php endif; ?>
    </nav>
    <?php
}
?>

<?php /* One dialog, filled by whichever row's Details button was pressed. A
         modal per row would be simpler to read but would repeat this markup for
         every file in the library. The variant links are made absolute, so a
         copied one works wherever it is pasted. */ ?>
<div id="media-view" class="modal-backdrop" role="dialog" aria-modal="true" aria-labelledby="media-view-title" data-media-base="<?= e(absolute_url(url('media/'))) ?>" hidden>
    <div class="modal modal-lg media-modal" tabindex="-1">
        <div class="modal-header">
            <h3 id="media-view-title">
                <span id="media-view-name"></span>
                <span class="text-muted" id="media-view-meta"></span>
            </h3>
            <button type="button" class="close-modal js-media-close"
                    aria-label="<?= e(admin_trans('common_close')) ?>">&times;</button>
        </div>

        <div class="modal-body">
            <div class="media-preview-area">
                <div id="media-view-preview"></div>

                <div id="media-edit" class="media-edit" hidden>
                    <p class="field-label"><?= e(admin_trans('media_edit_heading')) ?></p>
                    <div id="media-edit-stage" class="media-edit-stage">
                        <canvas id="media-edit-canvas" class="media-edit-canvas"
                                aria-label="<?= e(admin_trans('media_preview')) ?>"></canvas>
                        <div id="media-edit-crop" class="media-crop-box">
                            <span id="media-edit-handle" class="media-crop-handle" aria-hidden="true"></span>
                            <span id="media-edit-focal" class="media-focal-point" aria-hidden="true"></span>
                        </div>
                    </div>

                    <div class="media-edit-controls">
                        <button type="button" class="btn-small btn-secondary" id="media-edit-rotate-left">
                            <?= e(admin_trans('media_edit_rotate_left')) ?>
                        </button>
                        <button type="button" class="btn-small btn-secondary" id="media-edit-rotate-right">
                            <?= e(admin_trans('media_edit_rotate_right')) ?>
                        </button>
                        <button type="button" class="btn-small btn-secondary" id="media-edit-flip-horizontal">
                            <?= e(admin_trans('media_edit_flip_horizontal')) ?>
                        </button>
                        <button type="button" class="btn-small btn-secondary" id="media-edit-flip-vertical">
                            <?= e(admin_trans('media_edit_flip_vertical')) ?>
                        </button>

                        <label class="flex items-center gap-sm mb-0">
                            <span class="nowrap"><?= e(admin_trans('media_edit_ratio')) ?></span>
                            <select id="media-edit-ratio" class="field-input">
                                <option value="original"><?= e(admin_trans('media_edit_ratio_original')) ?></option>
                                <option value="1:1">1:1</option>
                                <option value="4:3">4:3</option>
                                <option value="3:2">3:2</option>
                                <option value="16:9">16:9</option>
                                <option value="custom" disabled><?= e(admin_trans('media_edit_ratio_custom')) ?></option>
                            </select>
                        </label>
                    </div>

                    <p class="text-muted"><?= e(admin_trans('media_edit_help')) ?></p>
                </div>
            </div>

            <form method="post" enctype="multipart/form-data" action="<?= url('admin/media/save') ?>">
                <input type="hidden" name="_token" value="<?= e(csrf_token()) ?>">
                <input type="hidden" name="replace_id" id="media-view-id" value="">
                <input type="hidden" name="transform" id="media-view-transform" value="" disabled>

                <div class="field">
                    <label class="field-label" for="media-view-file"><?= e(admin_trans('media_replace_label')) ?></label>
                    <input class="field-input" type="file" id="media-view-file" name="file">
                    <small><?= e(admin_trans('media_replace_help')) ?></small>
                </div>

                <?php if ($mediaTranslationLocales): ?>
                    <?php
                    $languageTabs = [
                        'locales' => [$mediaDefaultLocaleCode => $mediaDefaultLocaleLabel] + $mediaTranslationLocales,
                        'default' => $mediaDefaultLocaleCode,
                        'active'  => $mediaDefaultLocaleCode,
                        'id'      => 'media-language',
                        'label'   => admin_trans('editor_locale_switcher'),
                    ];
                    ?>
                    <div data-language-tabs data-language-storage-key="media-inspector-language">
                        <?php include CMS_PATH . '/admin/partials/language-tabs.php'; ?>

                        <div class="language-panel"
                             id="media-language-panel-<?= e($mediaDefaultLocaleCode) ?>"
                             data-language-panel="<?= e($mediaDefaultLocaleCode) ?>"
                             role="tabpanel"
                             aria-labelledby="media-language-tab-<?= e($mediaDefaultLocaleCode) ?>">
                <?php endif; ?>

                <div class="field">
                    <label class="field-label" for="media-view-alt"><?= e(admin_trans('media_alt_label')) ?></label>
                    <input class="field-input" type="text" id="media-view-alt" name="alt_text" value="">
                </div>

                <div class="field">
                    <label class="field-label" for="media-view-description"><?= e(admin_trans('media_description_label')) ?></label>
                    <textarea class="field-input" id="media-view-description" name="description" rows="3"></textarea>
                </div>

                <div class="field">
                    <label class="field-label" for="media-view-caption"><?= e(admin_trans('media_caption_label')) ?></label>
                    <input class="field-input" type="text" id="media-view-caption" name="caption" value="">
                    <small><?= e(admin_trans('media_caption_help')) ?></small>
                </div>

                <?php if ($mediaTranslationLocales): ?>
                        </div>
                    <?php foreach (array_keys($mediaTranslationLocales) as $localeCode): ?>
                        <div class="language-panel"
                             id="media-language-panel-<?= e($localeCode) ?>"
                             data-language-panel="<?= e($localeCode) ?>"
                             role="tabpanel"
                             aria-labelledby="media-language-tab-<?= e($localeCode) ?>"
                             hidden>
                            <p class="text-muted"><?= e(admin_trans('media_translations_help')) ?></p>

                            <div class="field">
                                <label class="field-label" for="media-view-alt-<?= e($localeCode) ?>">
                                    <?= e(admin_trans('media_alt_label')) ?>
                                </label>
                                <input class="field-input" type="text" id="media-view-alt-<?= e($localeCode) ?>"
                                       name="translations[<?= e($localeCode) ?>][alt_text]" value=""
                                       data-media-translation-locale="<?= e($localeCode) ?>" data-media-translation-field="alt">
                            </div>

                            <div class="field">
                                <label class="field-label" for="media-view-description-<?= e($localeCode) ?>">
                                    <?= e(admin_trans('media_description_label')) ?>
                                </label>
                                <textarea class="field-input" id="media-view-description-<?= e($localeCode) ?>"
                                          name="translations[<?= e($localeCode) ?>][description]" rows="3"
                                          data-media-translation-locale="<?= e($localeCode) ?>" data-media-translation-field="description"></textarea>
                            </div>

                            <div class="field">
                                <label class="field-label" for="media-view-caption-<?= e($localeCode) ?>">
                                    <?= e(admin_trans('media_caption_label')) ?>
                                </label>
                                <input class="field-input" type="text" id="media-view-caption-<?= e($localeCode) ?>"
                                       name="translations[<?= e($localeCode) ?>][caption]" value=""
                                       data-media-translation-locale="<?= e($localeCode) ?>" data-media-translation-field="caption">
                            </div>
                        </div>
                    <?php endforeach; ?>
                    </div>
                <?php endif; ?>

                <div class="form-actions">
                    <button type="submit" class="btn-primary"><?= e(admin_trans('common_save')) ?></button>
                </div>
            </form>

            <div class="field">
                <label class="field-label" for="media-view-size"><?= e(admin_trans('media_variants_label')) ?></label>
                <div class="media-url-row">
                    <select class="field-input" id="media-view-size"></select>
                    <button type="button" class="btn-secondary" id="media-view-copy"><?= e(admin_trans('media_copy_url')) ?></button>
                </div>
            </div>

            <form method="post" action="<?= url('admin/media/remove') ?>"
                  class="media-delete js-confirm-form" id="media-view-delete"
                  data-confirm-title="<?= e(admin_trans('media_delete')) ?>"
                  data-confirm-template="<?= e(admin_trans('media_delete_confirm', ['name' => '__name__'])) ?>"
                  data-confirm-template-used="<?= e(admin_trans('media_delete_confirm_used', ['name' => '__name__', 'count' => '__count__', 'list' => '__list__'])) ?>">
                <?= csrf_field() ?>
                <input type="hidden" name="id" id="media-view-delete-id" value="">
                <button type="submit" class="btn-text btn-text-danger"><?= e(admin_trans('media_delete')) ?></button>
            </form>
        </div>
    </div>
</div>

<script nonce="<?= e(csp_nonce()) ?>">
/* Select-all and the bulk toolbar, mirroring the content list and the inbox. */
(() => {
    document.querySelectorAll('[data-autosubmit]').forEach((control) => {
        control.addEventListener('change', () => control.form?.submit());
    });

    const all = document.getElementById('bulk-select-all');
    if (!all) return;

    const boxes = Array.from(document.querySelectorAll('.bulk-row'));
    const toolbar = document.getElementById('bulk-form');
    const countEl = document.getElementById('bulk-count');
    const clearBtn = document.getElementById('bulk-clear');

    const selected = () => boxes.filter(box => box.checked);

    function sync() {
        const chosen = selected();

        if (toolbar) toolbar.hidden = chosen.length === 0;
        if (countEl) countEl.textContent = chosen.length;

        all.checked = chosen.length > 0 && chosen.length === boxes.length;
        all.indeterminate = chosen.length > 0 && chosen.length < boxes.length;
    }

    boxes.forEach(box => box.addEventListener('change', sync));

    all.addEventListener('change', () => {
        boxes.forEach(box => { box.checked = all.checked; });
        sync();
    });

    if (clearBtn) {
        clearBtn.addEventListener('click', () => {
            boxes.forEach(box => { box.checked = false; });
            all.checked = false;
            sync();
        });
    }

    sync();
})();

(() => {
    const backdrop = document.getElementById('media-view');
    const copyButton = document.getElementById('media-view-copy');
    const deleteForm = document.getElementById('media-view-delete');
    const sizeSelect = document.getElementById('media-view-size');
    const mediaBase = backdrop.dataset.mediaBase || '/media/';

    /* The dialog is filled with innerHTML, so every value that came from the
       database is escaped first. */
    const esc = value => String(value ?? '').replace(/[&<>"']/g, ch => (
        { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[ch]
    ));

    const copyText = text => navigator.clipboard?.writeText
        ? navigator.clipboard.writeText(text)
        : new Promise(resolve => {
            const input = document.createElement('input');
            input.value = text;
            document.body.appendChild(input);
            input.select();
            document.execCommand('copy');
            document.body.removeChild(input);
            resolve();
        });

    /* Image editor ------------------------------------------------------- */
    const editSection = document.getElementById('media-edit');
    const editStage = document.getElementById('media-edit-stage');
    const editCanvas = document.getElementById('media-edit-canvas');
    const editCrop = document.getElementById('media-edit-crop');
    const editHandle = document.getElementById('media-edit-handle');
    const editFocal = document.getElementById('media-edit-focal');
    const editRotateLeft = document.getElementById('media-edit-rotate-left');
    const editRotateRight = document.getElementById('media-edit-rotate-right');
    const editFlipHorizontal = document.getElementById('media-edit-flip-horizontal');
    const editFlipVertical = document.getElementById('media-edit-flip-vertical');
    const editRatio = document.getElementById('media-edit-ratio');
    const transformInput = document.getElementById('media-view-transform');
    const previewBox = document.getElementById('media-view-preview');

    const clamp = (value, min, max) => Math.min(max, Math.max(min, value));
    const round6 = value => Math.round(value * 1e6) / 1e6;
    const cloneTransform = source => ({
        rotate: Number(source?.rotate) || 0,
        flip_h: Boolean(source?.flip_h),
        flip_v: Boolean(source?.flip_v),
        crop: {
            x: round6(Number(source?.crop?.x ?? 0)),
            y: round6(Number(source?.crop?.y ?? 0)),
            width: round6(Number(source?.crop?.width ?? 1)),
            height: round6(Number(source?.crop?.height ?? 1)),
        },
        focal: {
            x: round6(Number(source?.focal?.x ?? 0.5)),
            y: round6(Number(source?.focal?.y ?? 0.5)),
        },
    });

    let editImage = null;
    let editImageReady = false;
    let editLoadId = 0;
    let editTransform = cloneTransform({});
    let editNaturalWidth = 0;
    let editNaturalHeight = 0;
    let editStageWidth = 0;
    let editStageHeight = 0;

    function orientedDimensions() {
        if (!editImageReady) return null;

        return editTransform.rotate === 90 || editTransform.rotate === 270
            ? { width: editNaturalHeight, height: editNaturalWidth }
            : { width: editNaturalWidth, height: editNaturalHeight };
    }

    function orientedAspect() {
        const dimensions = orientedDimensions();

        return dimensions && dimensions.height > 0 ? dimensions.width / dimensions.height : 1;
    }

    function cropPixelAspect() {
        const crop = editTransform.crop;

        return crop.height > 0 ? (crop.width * orientedAspect()) / crop.height : 1;
    }

    function stagePoint(event) {
        const rect = editStage.getBoundingClientRect();

        if (rect.width <= 0 || rect.height <= 0) {
            return { x: 0, y: 0 };
        }

        return {
            x: clamp((event.clientX - rect.left) / rect.width, 0, 1),
            y: clamp((event.clientY - rect.top) / rect.height, 0, 1),
        };
    }

    function orientationState(transform) {
        return {
            rotate: transform.rotate,
            flip_h: transform.flip_h,
            flip_v: transform.flip_v,
        };
    }

    // Source-normalised to oriented-normalised. Flips happen before rotation,
    // matching the server's Imagick order.
    function orientPoint(x, y, state) {
        let u = x;
        let v = y;

        if (state.flip_h) u = 1 - u;
        if (state.flip_v) v = 1 - v;

        switch (((state.rotate % 360) + 360) % 360) {
            case 90:
                return { x: 1 - v, y: u };
            case 180:
                return { x: 1 - u, y: 1 - v };
            case 270:
                return { x: v, y: 1 - u };
            default:
                return { x: u, y: v };
        }
    }

    function unorientPoint(x, y, state) {
        let u;
        let v;

        switch (((state.rotate % 360) + 360) % 360) {
            case 90:
                u = y;
                v = 1 - x;
                break;
            case 180:
                u = 1 - x;
                v = 1 - y;
                break;
            case 270:
                u = 1 - y;
                v = x;
                break;
            default:
                u = x;
                v = y;
        }

        if (state.flip_h) u = 1 - u;
        if (state.flip_v) v = 1 - v;

        return { x: u, y: v };
    }

    function clampCrop(crop) {
        const width = clamp(Number(crop.width) || 0, 0.02, 1);
        const height = clamp(Number(crop.height) || 0, 0.02, 1);

        return {
            x: round6(clamp(Number(crop.x) || 0, 0, 1 - width)),
            y: round6(clamp(Number(crop.y) || 0, 0, 1 - height)),
            width: round6(width),
            height: round6(height),
        };
    }

    function mapCropForOrientation(crop, oldState, newState) {
        const corners = [
            [crop.x, crop.y],
            [crop.x + crop.width, crop.y],
            [crop.x + crop.width, crop.y + crop.height],
            [crop.x, crop.y + crop.height],
        ];
        const points = corners.map(([x, y]) => {
            const source = unorientPoint(x, y, oldState);

            return orientPoint(source.x, source.y, newState);
        });
        const xs = points.map(point => point.x);
        const ys = points.map(point => point.y);
        const left = Math.min(...xs);
        const right = Math.max(...xs);
        const top = Math.min(...ys);
        const bottom = Math.max(...ys);

        return clampCrop({
            x: left,
            y: top,
            width: right - left,
            height: bottom - top,
        });
    }

    function mapFocalForOrientation(crop, focal, oldState, newCrop, newState) {
        const absoluteX = crop.x + focal.x * crop.width;
        const absoluteY = crop.y + focal.y * crop.height;
        const source = unorientPoint(absoluteX, absoluteY, oldState);
        const mapped = orientPoint(source.x, source.y, newState);

        return {
            x: round6(clamp((mapped.x - newCrop.x) / newCrop.width, 0, 1)),
            y: round6(clamp((mapped.y - newCrop.y) / newCrop.height, 0, 1)),
        };
    }

    function updateRatioSelect() {
        if (!editRatio || !editImageReady) return;

        const aspect = orientedAspect();
        const current = cropPixelAspect();
        const presets = [
            ['original', aspect],
            ['1:1', 1],
            ['4:3', 4 / 3],
            ['3:2', 3 / 2],
            ['16:9', 16 / 9],
        ];
        let value = 'custom';

        for (const [key, ratio] of presets) {
            if (Math.abs(current - ratio) < 0.005) {
                value = key;
                break;
            }
        }

        editRatio.value = value;
    }

    function syncTransformInput() {
        if (!transformInput || !editSection || editSection.hidden) return;

        transformInput.disabled = false;
        transformInput.value = JSON.stringify(editTransform);
    }

    function updateOverlay() {
        if (!editCrop || !editFocal) return;

        const crop = editTransform.crop;

        editCrop.style.left = (crop.x * 100) + '%';
        editCrop.style.top = (crop.y * 100) + '%';
        editCrop.style.width = (crop.width * 100) + '%';
        editCrop.style.height = (crop.height * 100) + '%';
        editFocal.style.left = (editTransform.focal.x * 100) + '%';
        editFocal.style.top = (editTransform.focal.y * 100) + '%';

        updateRatioSelect();
        syncTransformInput();
    }

    function drawPreview() {
        if (!editImageReady || !editCanvas) return;

        const dimensions = orientedDimensions();
        const context = editCanvas.getContext('2d');

        if (!dimensions || !context) return;

        const pixelRatio = window.devicePixelRatio || 1;
        const canvasWidth = Math.max(1, Math.round(editStageWidth * pixelRatio));
        const canvasHeight = Math.max(1, Math.round(editStageHeight * pixelRatio));

        editCanvas.width = canvasWidth;
        editCanvas.height = canvasHeight;
        editCanvas.style.width = editStageWidth + 'px';
        editCanvas.style.height = editStageHeight + 'px';

        context.setTransform(pixelRatio, 0, 0, pixelRatio, 0, 0);
        context.clearRect(0, 0, editStageWidth, editStageHeight);

        const scale = editStageWidth / dimensions.width;
        const drawWidth = editNaturalWidth * scale;
        const drawHeight = editNaturalHeight * scale;

        context.save();
        context.translate(editStageWidth / 2, editStageHeight / 2);
        context.rotate((editTransform.rotate % 360) * Math.PI / 180);
        context.scale(editTransform.flip_h ? -1 : 1, editTransform.flip_v ? -1 : 1);
        context.drawImage(editImage, -drawWidth / 2, -drawHeight / 2, drawWidth, drawHeight);
        context.restore();
    }

    function sizeStage() {
        if (!editImageReady || !editStage) return;

        const dimensions = orientedDimensions();

        if (!dimensions || dimensions.width <= 0 || dimensions.height <= 0) return;

        let available = editSection ? editSection.clientWidth : 0;

        if (available <= 0) available = 640;

        const maxHeight = 360;
        const scale = Math.min(available / dimensions.width, maxHeight / dimensions.height);

        editStageWidth = Math.max(1, Math.round(dimensions.width * scale));
        editStageHeight = Math.max(1, Math.round(dimensions.height * scale));
        editStage.style.width = editStageWidth + 'px';
        editStage.style.height = editStageHeight + 'px';

        drawPreview();
    }

    function redrawEditor() {
        if (!editImageReady) return;

        sizeStage();
        updateOverlay();
    }

    function setCrop(nextCrop) {
        const oldCrop = editTransform.crop;
        const crop = clampCrop(nextCrop);
        const absoluteX = oldCrop.x + editTransform.focal.x * oldCrop.width;
        const absoluteY = oldCrop.y + editTransform.focal.y * oldCrop.height;

        editTransform.crop = crop;
        editTransform.focal = {
            x: round6(clamp((absoluteX - crop.x) / crop.width, 0, 1)),
            y: round6(clamp((absoluteY - crop.y) / crop.height, 0, 1)),
        };

        updateOverlay();
    }

    function changeOrientation(nextState) {
        if (!editImageReady) return;

        const oldState = orientationState(editTransform);
        const oldCrop = editTransform.crop;
        const oldFocal = editTransform.focal;
        const crop = mapCropForOrientation(oldCrop, oldState, nextState);
        const focal = mapFocalForOrientation(oldCrop, oldFocal, oldState, crop, nextState);

        editTransform.rotate = nextState.rotate;
        editTransform.flip_h = nextState.flip_h;
        editTransform.flip_v = nextState.flip_v;
        editTransform.crop = crop;
        editTransform.focal = focal;

        redrawEditor();
    }

    function applyRatio(value) {
        if (!editImageReady || value === 'custom') return;

        const aspect = orientedAspect();
        const ratios = {
            '1:1': 1,
            '4:3': 4 / 3,
            '3:2': 3 / 2,
            '16:9': 16 / 9,
        };
        const ratio = value === 'original' ? aspect : ratios[value];

        if (!ratio) return;

        const quotient = ratio / aspect;
        let width;
        let height;

        if (quotient >= 1) {
            width = 1;
            height = 1 / quotient;
        } else {
            height = 1;
            width = quotient;
        }

        const centerX = editTransform.crop.x + editTransform.crop.width / 2;
        const centerY = editTransform.crop.y + editTransform.crop.height / 2;

        setCrop({
            x: centerX - width / 2,
            y: centerY - height / 2,
            width,
            height,
        });
    }

    function prepareMediaEditor(media) {
        if (!editSection || !previewBox) return;

        editLoadId++;
        editImageReady = false;
        editImage = null;

        if (transformInput) {
            transformInput.value = '';
            transformInput.disabled = true;
        }

        const editable = Boolean(media && media.editable && media.edit_url);

        editSection.hidden = !editable;
        previewBox.hidden = editable;

        if (!editable) {
            return;
        }

        if (editCanvas) {
            editCanvas.width = 0;
            editCanvas.height = 0;
        }

        if (editStage) {
            editStage.style.width = '0px';
            editStage.style.height = '0px';
        }

        editTransform = cloneTransform(media.transform);
        syncTransformInput();

        const loadId = editLoadId;
        const image = new Image();

        editImage = image;

        image.addEventListener('load', () => {
            if (loadId !== editLoadId) return;

            editImageReady = true;
            editNaturalWidth = image.naturalWidth;
            editNaturalHeight = image.naturalHeight;
            redrawEditor();
        });

        image.addEventListener('error', () => {
            if (loadId !== editLoadId) return;

            editSection.hidden = true;
            previewBox.hidden = false;

            if (transformInput) {
                transformInput.value = '';
                transformInput.disabled = true;
            }
        });

        image.src = media.edit_url;
    }

    function layoutMediaEditor() {
        if (!editImageReady || !editSection || editSection.hidden) return;

        redrawEditor();
    }

    function startDrag(event, onMove) {
        if (event.button !== undefined && event.button !== 0) return;

        event.preventDefault();
        event.stopPropagation();

        const move = moveEvent => onMove(moveEvent);
        const end = () => {
            window.removeEventListener('pointermove', move);
            window.removeEventListener('pointerup', end);
            window.removeEventListener('pointercancel', end);
        };

        window.addEventListener('pointermove', move);
        window.addEventListener('pointerup', end);
        window.addEventListener('pointercancel', end);
    }

    if (editRotateLeft) {
        editRotateLeft.addEventListener('click', () => {
            changeOrientation({
                rotate: (editTransform.rotate + 270) % 360,
                flip_h: editTransform.flip_h,
                flip_v: editTransform.flip_v,
            });
        });
    }

    if (editRotateRight) {
        editRotateRight.addEventListener('click', () => {
            changeOrientation({
                rotate: (editTransform.rotate + 90) % 360,
                flip_h: editTransform.flip_h,
                flip_v: editTransform.flip_v,
            });
        });
    }

    if (editFlipHorizontal) {
        editFlipHorizontal.addEventListener('click', () => {
            changeOrientation({
                rotate: (360 - editTransform.rotate) % 360,
                flip_h: !editTransform.flip_h,
                flip_v: editTransform.flip_v,
            });
        });
    }

    if (editFlipVertical) {
        editFlipVertical.addEventListener('click', () => {
            changeOrientation({
                rotate: (360 - editTransform.rotate) % 360,
                flip_h: editTransform.flip_h,
                flip_v: !editTransform.flip_v,
            });
        });
    }

    if (editRatio) {
        editRatio.addEventListener('change', () => applyRatio(editRatio.value));
    }

    if (editCrop) {
        editCrop.addEventListener('pointerdown', event => {
            if (!editImageReady || event.target !== editCrop) return;

            const startCrop = { ...editTransform.crop };
            const startPoint = stagePoint(event);

            startDrag(event, moveEvent => {
                const point = stagePoint(moveEvent);

                setCrop({
                    x: startCrop.x + (point.x - startPoint.x),
                    y: startCrop.y + (point.y - startPoint.y),
                    width: startCrop.width,
                    height: startCrop.height,
                });
            });
        });
    }

    if (editHandle) {
        editHandle.addEventListener('pointerdown', event => {
            if (!editImageReady) return;

            const startCrop = { ...editTransform.crop };
            const aspect = orientedAspect();
            const ratio = cropPixelAspect();
            const maxWidth = 1 - startCrop.x;
            const maxHeight = 1 - startCrop.y;

            startDrag(event, moveEvent => {
                const point = stagePoint(moveEvent);
                const fromX = point.x - startCrop.x;
                const fromY = (point.y - startCrop.y) * ratio / aspect;
                let width = clamp(Math.max(fromX, fromY), 0.02, maxWidth);
                let height = width * aspect / ratio;

                if (height > maxHeight) {
                    height = maxHeight;
                    width = height * ratio / aspect;
                }

                if (width < 0.02) {
                    width = 0.02;
                    height = width * aspect / ratio;
                }

                if (height > maxHeight) {
                    height = maxHeight;
                    width = height * ratio / aspect;
                }

                setCrop({
                    x: startCrop.x,
                    y: startCrop.y,
                    width,
                    height,
                });
            });
        });
    }

    if (editFocal) {
        editFocal.addEventListener('pointerdown', event => {
            if (!editImageReady) return;

            startDrag(event, moveEvent => {
                const point = stagePoint(moveEvent);
                const crop = editTransform.crop;

                editTransform.focal = {
                    x: round6(clamp((point.x - crop.x) / crop.width, 0, 1)),
                    y: round6(clamp((point.y - crop.y) / crop.height, 0, 1)),
                };

                updateOverlay();
            });
        });
    }

    document.querySelectorAll('.js-media-view').forEach(button => {
        button.addEventListener('click', () => {
            const media = JSON.parse(button.closest('tr').dataset.media);
            const formats = media.formats || {};

            document.getElementById('media-view-name').textContent = media.original_name;
            document.getElementById('media-view-meta').textContent = [
                media.mime,
                media.width > 0 && media.height > 0 ? media.width + '\u00d7' + media.height : '',
                media.size,
                media.created_at,
            ].filter(Boolean).join(' \u00b7 ');

            document.getElementById('media-view-id').value = media.id;
            document.getElementById('media-view-alt').value = media.alt;
            document.getElementById('media-view-description').value = media.description;
            document.getElementById('media-view-caption').value = media.caption;
            document.getElementById('media-view-delete-id').value = media.id;

            document.querySelectorAll('[data-media-translation-locale]').forEach(input => {
                const translation = (media.translations || {})[input.dataset.mediaTranslationLocale] || {};
                const field = input.dataset.mediaTranslationField;

                input.value = translation[field] || '';
            });

            deleteForm.dataset.confirm = (media.usage && media.usage.length
                ? (deleteForm.dataset.confirmTemplateUsed || '')
                    .replace('__count__', String(media.usage.length))
                    .replace('__list__', media.usage.slice(0, 3).join('; ') + (media.usage.length > 3 ? ' …' : ''))
                : (deleteForm.dataset.confirmTemplate || '')
            ).replace('__name__', media.original_name);

            document.getElementById('media-view-preview').innerHTML =
                media.is_image && media.preview_path
                    ? `<picture class="media-preview">
                           ${formats.webp ? `<source type="image/webp" srcset="/media/${esc(formats.webp[0])}">` : ''}
                           <img src="/media/${esc(formats.jpg ? formats.jpg[0] : media.preview_path)}" alt="${esc(media.alt)}">
                       </picture>`
                    : '';

            // One option per stored variant, so the link that gets copied is the
            // exact file wanted.
            let options = '';

            for (const format in formats) {
                formats[format].forEach(path => {
                    const dimensions = (media.variant_sizes[format] || {})[path];
                    const detail = dimensions ? ' ' + dimensions.width + '\u00d7' + dimensions.height : '';

                    options += `<option value="${esc(mediaBase + path)}">${esc(format.toUpperCase() + detail)}</option>`;
                });
            }

            // Files without generated variants still have their original.
            if (options === '') {
                options = `<option value="${esc(mediaBase + (media.preview_path || media.base_path))}">${esc(media.original_name)}</option>`;
            }

            sizeSelect.innerHTML = options;

            prepareMediaEditor(media);

            openDialog(backdrop, button);
            layoutMediaEditor();
            document.getElementById('media-view-alt').focus();
        });
    });

    backdrop.addEventListener('click', event => {
        if (event.target === backdrop) closeDialog(backdrop);
    });

    backdrop.querySelectorAll('.js-media-close').forEach(button => {
        button.addEventListener('click', () => closeDialog(backdrop));
    });

    copyButton.addEventListener('click', () => {
        copyText(sizeSelect.value).then(() => {
            const original = copyButton.textContent;

            copyButton.textContent = '<?= e(admin_trans('common_copied')) ?>';
            copyButton.disabled = true;

            setTimeout(() => {
                copyButton.textContent = original;
                copyButton.disabled = false;
            }, 1500);
        });
    });
})();
</script>

<?php
$content = ob_get_clean();

ob_start();
?>
<h3><?= e(admin_trans('media_title')) ?></h3>
<p><?= e(admin_trans('media_help')) ?></p>
<ul>
    <li><?= e(admin_trans('media_help_alt')) ?></li>
    <li><?= e(admin_trans('media_help_delete')) ?></li>
</ul>
<?php
$pageHelp = ob_get_clean();
$docsLink = ['tab' => 'editor', 'section' => 'media'];

include CMS_PATH . '/admin/partials/layout.php';
