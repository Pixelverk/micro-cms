<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Content editor request → content row
|--------------------------------------------------------------------------
|
| The editor form and the preview endpoint must build exactly the same
| content. This is that one builder. It normalises and reports errors but never
| writes, redirects or exits, so a preview can render a best-effort version of
| a form that is still being typed while save keeps the strict errors.
|
*/

/**
 * Resolve an editor locale from a query or form value.
 *
 * A blank value means the default locale. Null means the posted locale is not
 * currently enabled, so a caller can refuse it instead of writing hidden rows.
 */
function content_editor_requested_locale(?string $raw): ?string
{
    $locale = trim((string) $raw);

    if ($locale === '') {
        return default_locale();
    }

    return isset(site_locales()[$locale]) ? $locale : null;
}

/**
 * Build the content row from an editor form submission.
 *
 * @param string                    $contentType Content type key from the form.
 * @param array<string, mixed>      $post        The submitted fields.
 * @param array<string, mixed>|null $existing    Stored row when editing.
 * @param int|null                  $id          Stored id when editing.
 * @param string|null               $locale      Editor locale; defaults to the site default.
 *
 * @return array{
 *     type: string,
 *     config: array<string, mixed>,
 *     content: array<string, mixed>,
 *     slug: string,
 *     title: string,
 *     status: string,
 *     errors: array<string, string>,
 *     taxonomies: array<string, list<int>>,
 *     locale: string
 * }
 */
function content_editor_payload(
    string $contentType,
    array $post,
    ?array $existing = null,
    ?int $id = null,
    ?string $locale = null
): array
{
    $theme        = theme_config();
    $contentTypes = $theme['content_types'] ?? [];
    $ctConfig     = is_array($contentTypes[$contentType] ?? null) ? $contentTypes[$contentType] : [];
    $contentData  = is_array($existing) ? $existing : [];
    $errors       = [];
    $locale       = $locale ?? default_locale();

    if ($ctConfig === []) {
        return [
            'type'       => $contentType,
            'config'     => [],
            'content'    => $contentData,
            'slug'       => '',
            'title'      => '',
            'status'     => 'draft',
            'errors'     => ['type' => admin_trans('content_error_type')],
            'taxonomies' => [],
            'locale'     => $locale,
        ];
    }

    if (!isset(site_locales()[$locale])) {
        return [
            'type'       => $contentType,
            'config'     => $ctConfig,
            'content'    => $contentData,
            'slug'       => '',
            'title'      => '',
            'status'     => (string) ($contentData['status'] ?? 'draft'),
            'errors'     => ['locale' => admin_trans('content_error_locale')],
            'taxonomies' => [],
            'locale'     => $locale,
        ];
    }

    if ($locale !== default_locale()) {
        return content_editor_translation_payload($contentType, $post, $existing, $id, $locale, $ctConfig);
    }

    // ----------------------------
    // Slug and parent
    // ----------------------------
    $rawSlug = trim((string) ($post['slug'] ?? ''));

    if ($rawSlug === '') {
        $slug = '';
        $errors['slug'] = admin_trans('content_error_missing_slug', ['type' => $contentType]);
    } else {
        $slug = sanitize_slug($rawSlug);

        if ($slug === '') {
            $errors['slug'] = admin_trans('content_error_invalid_slug', ['type' => $contentType]);
        }
    }

    $contentData['slug'] = $slug;

    $parentId = $post['parent_id'] ?? null;
    $parentId = ($parentId === '' || $parentId === null) ? null : (int) $parentId;

    if ($id !== null && $parentId !== null) {
        // A page cannot move under itself or one of its own descendants.
        $allItems = list_content_admin($contentType);
        $invalidParents = array_merge([$id], content_descendant_ids($id, $allItems));

        if (in_array($parentId, $invalidParents, true)) {
            $parentId = null;
        }
    }

    if ($parentId !== null) {
        $parentStmt = db()->prepare("SELECT id FROM content WHERE id = :id AND type = :type AND deleted_at IS NULL LIMIT 1");
        $parentStmt->execute(['id' => $parentId, 'type' => $contentType]);

        if (!$parentStmt->fetchColumn()) {
            $errors['parent_id'] = admin_trans('content_error_parent');
        }
    }

    $contentData['parent_id'] = $parentId;

    // ----------------------------
    // Basic fields
    // ----------------------------
    $status = (string) ($post['status'] ?? ($contentData['status'] ?? 'draft'));

    if (!validate_enum($status, content_statuses())) {
        $errors['status'] = admin_trans('content_error_status');
        $status = 'draft';
    }

    $title = trim((string) ($post['title'] ?? ($contentData['title'] ?? '')));

    if ($title === '') {
        $errors['title'] = admin_trans('content_error_title');
    }

    $layout = (string) ($post['layout'] ?? '');

    if ($layout !== '' && !array_key_exists($layout, $theme['layouts'] ?? [])) {
        $errors['layout'] = admin_trans('content_error_layout');
        $layout = '';
    }

    $header = (string) ($post['header'] ?? '');

    if ($header !== '' && !array_key_exists($header, $theme['headers'] ?? [])) {
        $errors['header'] = admin_trans('content_error_header');
        $header = '';
    }

    $footer = (string) ($post['footer'] ?? '');

    if ($footer !== '' && !array_key_exists($footer, $theme['footers'] ?? [])) {
        $errors['footer'] = admin_trans('content_error_footer');
        $footer = '';
    }

    // The scheduled date is entered in the site timezone.
    $scheduledRaw = trim((string) ($post['scheduled_at'] ?? ''));
    $scheduledAt  = null;

    if ($status === 'scheduled') {
        if ($scheduledRaw === '') {
            $errors['scheduled_at'] = admin_trans('content_error_schedule_missing');
        } else {
            $scheduledAt = validate_local_datetime($scheduledRaw, site_timezone());

            if ($scheduledAt === null) {
                $errors['scheduled_at'] = admin_trans('content_error_schedule_invalid');
            } elseif (!validate_future_timestamp($scheduledAt)) {
                $errors['scheduled_at'] = admin_trans('content_error_schedule_past');
            }
        }
    }

    // ----------------------------
    // Taxonomies
    // ----------------------------
    // A stale form (or an older bookmark) posts the legacy field names; fold
    // them into the generic shape so one validation path covers both.
    $postedTaxonomies = $post['taxonomies'] ?? null;

    if (!is_array($postedTaxonomies)) {
        $offered = content_type_taxonomies($contentType);
        $legacy  = [];

        if (!empty($post['category_id']) && in_array('category', $offered, true)) {
            $legacy['category'] = [(int) $post['category_id']];
        }

        if (!empty($post['tag_ids']) && is_array($post['tag_ids']) && in_array('tag', $offered, true)) {
            $legacy['tag'] = $post['tag_ids'];
        }

        $postedTaxonomies = $legacy;
    }

    $selectedTaxonomies = [];

    foreach (content_type_taxonomies($contentType) as $taxonomyName) {
        $taxonomyConfig = taxonomy_config($taxonomyName);
        $posted         = (array) ($postedTaxonomies[$taxonomyName] ?? []);
        $ids            = array_values(array_unique(array_filter(
            array_map('intval', $posted),
            static fn(int $termId): bool => $termId > 0
        )));

        if (empty($taxonomyConfig['multiple'])) {
            $ids = array_slice($ids, 0, 1);
        }

        $valid = [];

        if ($ids) {
            $placeholders = implode(',', array_fill(0, count($ids), '?'));
            $stmt = db()->prepare("SELECT id FROM taxonomy WHERE taxonomy_type = ? AND id IN ({$placeholders})");
            $stmt->execute(array_merge([$taxonomyName], $ids));
            $valid = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));

            if (count($valid) !== count($ids)) {
                $errors['taxonomies'] = admin_trans('content_error_taxonomy');
            }
        }

        $selectedTaxonomies[$taxonomyName] = $valid;
    }

    // ----------------------------
    // Status and timestamps
    // ----------------------------
    $currentTime = time();

    $contentData['updated_at'] = $currentTime;
    $contentData['created_at'] ??= $currentTime;

    $resolved = resolve_content_status([
        'status'       => $status,
        'scheduled_at' => $scheduledAt,
        'published_at' => $contentData['published_at'] ?? null,
    ], $currentTime);

    $status                      = $resolved['status'];
    $contentData['status']       = $status;
    $contentData['published_at'] = $resolved['published_at'];
    $contentData['scheduled_at'] = $resolved['scheduled_at'];

    // ----------------------------
    // Page fields, SEO and meta
    // ----------------------------
    $contentData['type']  = $contentType;
    $contentData['title'] = $title;
    $contentData['meta']  = is_array($contentData['meta'] ?? null) ? $contentData['meta'] : [];
    $contentData['meta']  = content_editor_meta($ctConfig, $post, $contentData['meta'], $errors);

    // ----------------------------
    // Layout / header / footer
    // ----------------------------
    if ($layout !== '') {
        $contentData['layout'] = $layout;
    } else {
        unset($contentData['layout']);
    }

    if ($header !== '') {
        $contentData['header'] = $header;
    } else {
        unset($contentData['header']);
    }

    if ($footer !== '') {
        $contentData['footer'] = $footer;
    } else {
        unset($contentData['footer']);
    }

    // ----------------------------
    // Components
    // ----------------------------
    $contentData['body'] = content_editor_body($ctConfig, $post, $errors);

    return [
        'type'       => $contentType,
        'config'     => $ctConfig,
        'content'    => $contentData,
        'slug'       => $slug,
        'title'      => $title,
        'status'     => $status,
        'errors'     => $errors,
        'taxonomies' => $selectedTaxonomies,
        'locale'     => $locale,
    ];
}

/**
 * Build the translated fields for an existing item; shared fields stay as stored.
 */
function content_editor_translation_payload(
    string $contentType,
    array $post,
    ?array $existing,
    ?int $id,
    string $locale,
    array $ctConfig
): array {
    $errors      = [];
    $contentData = is_array($existing) ? $existing : [];
    $translation = null;

    if ($existing === null || $id === null) {
        $errors['locale'] = admin_trans('content_error_locale_new');
    } else {
        $translation = content_translation($id, $locale);
    }

    $rawSlug = trim((string) ($post['slug'] ?? ''));

    if ($rawSlug === '') {
        $slug = '';
        $errors['slug'] = admin_trans('content_error_missing_slug', ['type' => $contentType]);
    } else {
        $slug = sanitize_slug($rawSlug);

        if ($slug === '') {
            $errors['slug'] = admin_trans('content_error_invalid_slug', ['type' => $contentType]);
        }
    }

    $title = trim((string) ($post['title'] ?? ($translation['title'] ?? $contentData['title'] ?? '')));

    if ($title === '') {
        $errors['title'] = admin_trans('content_error_title');
    }

    $parentId = isset($contentData['parent_id']) && $contentData['parent_id'] !== null
        ? (int) $contentData['parent_id']
        : null;

    if ($id !== null && $existing !== null && $slug !== ''
        && content_translation_slug_taken($contentType, $parentId, $locale, $slug, $id)
    ) {
        $errors['slug'] = admin_trans('content_error_slug_taken', [
            'slug' => $slug,
            'type' => strtolower((string) ($ctConfig['label'] ?? $contentType)),
        ]);
    }

    $contentData['type']  = $contentType;
    $contentData['title'] = $title;
    $contentData['slug']  = $slug;

    $baseMeta = $translation !== null
        ? $translation['meta']
        : (is_array($contentData['meta'] ?? null) ? $contentData['meta'] : []);
    $contentData['meta'] = content_editor_meta($ctConfig, $post, $baseMeta, $errors);
    $contentData['body'] = content_editor_body($ctConfig, $post, $errors);
    $contentData['components'] = $contentData['body'];

    $selectedTaxonomies = [];

    foreach (content_type_taxonomies($contentType) as $taxonomyName) {
        $terms = is_array($contentData['taxonomies'][$taxonomyName] ?? null)
            ? $contentData['taxonomies'][$taxonomyName]
            : [];
        $selectedTaxonomies[$taxonomyName] = array_values(array_filter(
            array_map(
                static fn(array $term): int => (int) ($term['id'] ?? 0),
                $terms
            ),
            static fn(int $termId): bool => $termId > 0
        ));
    }

    return [
        'type'       => $contentType,
        'config'     => $ctConfig,
        'content'    => $contentData,
        'slug'       => $slug,
        'title'      => $title,
        'status'     => (string) ($contentData['status'] ?? 'draft'),
        'errors'     => $errors,
        'taxonomies' => $selectedTaxonomies,
        'locale'     => $locale,
    ];
}

/**
 * Collect the translated SEO, image and content-type meta fields.
 *
 * @param array<string, mixed> $post
 * @param array<string, mixed> $meta
 * @param array<string, string> $errors
 * @return array<string, mixed>
 */
function content_editor_meta(array $ctConfig, array $post, array $meta, array &$errors): array
{
    $meta['description'] = trim((string) (
        $post['meta_description'] ?? $meta['description'] ?? ''
    ));

    // SEO & social fields: trimmed, length-capped and validated.
    $meta = seo_collect_meta($post, $meta);

    // Presentation images (thumbnail, gallery) the content type declares.
    $meta = content_collect_images(
        $post,
        $meta,
        is_array($ctConfig['images'] ?? null) ? $ctConfig['images'] : []
    );

    // Meta fields the content type declares (a project URL, an excerpt, …).
    $ctMetaFields = content_meta_fields($ctConfig);
    $meta = content_collect_meta_fields($post, $meta, $ctMetaFields);

    foreach ($ctMetaFields as $metaFieldKey => $metaField) {
        $metaFieldError = content_meta_field_error($metaField, $meta[$metaFieldKey] ?? '');

        if ($metaFieldError !== '') {
            $errors['meta_' . $metaFieldKey] = $metaFieldError;
        }
    }

    $canonical = (string) ($meta['canonical'] ?? '');

    if ($canonical !== '' && !seo_validate_canonical($canonical)) {
        $errors['meta_canonical'] = admin_trans('content_error_canonical');
    }

    return $meta;
}

/**
 * Build and validate the body from the submitted components.
 *
 * @param array<string, mixed> $post
 * @param array<string, string> $errors
 * @return array<int, array<string, mixed>>
 */
function content_editor_body(array $ctConfig, array $post, array &$errors): array
{
    $postedComponents = is_array($post['components'] ?? null) ? $post['components'] : [];

    // A component is anything that names a type or carries props. A request from
    // a stale editor may post only a rich-text field, and dropping it here would
    // drop the one component there is.
    $postedComponents = array_filter(
        $postedComponents,
        static fn($component): bool => is_array($component)
            && ((string) ($component['type'] ?? '') !== '' || ($component['props'] ?? []) !== [])
    );

    $body = content_editor_reindex_components(
        content_editor_component_tree($postedComponents)
    );

    // A rich-text-only content type stores exactly the one component its
    // manifest names, whatever the request posted, so the editor's output and
    // the stored body cannot drift apart.
    $body = content_rich_text_body($ctConfig, $body);

    $errors = array_merge($errors, content_editor_design_errors($body));

    return $body;
}

/**
 * Rebuild the nested component tree from the editor's flattened paths.
 *
 * @param array<string|int, array<string, mixed>> $posted Path => component.
 * @return array<int, array<string, mixed>>
 */
function content_editor_component_tree(array $posted): array
{
    $tree = [];

    foreach ($posted as $path => $component) {
        content_editor_set_component($tree, explode('-', (string) $path), $component);
    }

    return $tree;
}

/**
 * @param array<int, array<string, mixed>> $tree
 * @param list<string>                     $parts
 * @param array<string, mixed>             $component
 */
function content_editor_set_component(array &$tree, array $parts, array $component): void
{
    $index = array_shift($parts);

    if ($index === null) {
        return;
    }

    if (!isset($tree[$index])) {
        $tree[$index] = [];
    }

    if (count($parts) === 0) {
        $node = [
            'type'     => (string) ($component['type'] ?? ''),
            'props'    => is_array($component['props'] ?? null) ? $component['props'] : [],
            'children' => [],
        ];

        // Section design values live on top-level nodes only.
        foreach (['variant', 'class', 'html_id'] as $key) {
            $value = is_string($component[$key] ?? null) ? trim($component[$key]) : '';

            if ($value !== '') {
                $node[$key] = $value;
            }
        }

        $tree[$index] = $node;

        return;
    }

    $tree[$index]['children'] ??= [];
    content_editor_set_component($tree[$index]['children'], $parts, $component);
}

/**
 * @param array<int|string, array<string, mixed>> $tree
 * @return array<int, array<string, mixed>>
 */
function content_editor_reindex_components(array $tree): array
{
    $result = [];

    foreach ($tree as $component) {
        if (isset($component['children'])) {
            $component['children'] = content_editor_reindex_components($component['children']);
        }

        $result[] = $component;
    }

    return $result;
}

/**
 * Validate the optional design values on top-level component nodes.
 *
 * @param array<int, array<string, mixed>> $body
 * @return array<string, string>
 */
function content_editor_design_errors(array $body): array
{
    $errors    = [];
    $usedIds   = [];

    foreach ($body as $component) {
        if (!is_array($component)) {
            continue;
        }

        $type       = (string) ($component['type'] ?? '');
        $definition = content_component_definition($type);
        $variants   = is_array($definition['variants'] ?? null) ? $definition['variants'] : [];
        $variant    = is_string($component['variant'] ?? null) ? trim($component['variant']) : '';
        $classes    = is_string($component['class'] ?? null) ? trim($component['class']) : '';
        $htmlId     = is_string($component['html_id'] ?? null) ? trim($component['html_id']) : '';

        if ($variant !== '' && !array_key_exists($variant, $variants)) {
            $errors['design_variant'] = admin_trans('content_error_design_variant');
        }

        $tokens = preg_split('/\s+/', $classes, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        if (strlen($classes) > 120 || count($tokens) > 8) {
            $errors['design_class'] = admin_trans('content_error_design_class');
        }

        foreach ($tokens as $token) {
            if (!preg_match('/^[A-Za-z_][A-Za-z0-9_-]*$/', $token)) {
                $errors['design_class'] = admin_trans('content_error_design_class');
                break;
            }
        }

        if ($htmlId !== '') {
            if (!preg_match('/^[A-Za-z][A-Za-z0-9_-]{0,63}$/', $htmlId)) {
                $errors['design_id'] = admin_trans('content_error_design_id');
            } elseif (isset($usedIds[$htmlId])) {
                $errors['design_id_duplicate'] = admin_trans('content_error_design_id_duplicate');
            } else {
                $usedIds[$htmlId] = true;
            }
        }
    }

    return $errors;
}

/**
 * Resolve posted term ids into the page's taxonomy shape.
 *
 * @param array<string, list<int>> $selected
 * @return array<string, list<array<string, mixed>>>
 */
function content_editor_taxonomy_terms(array $selected): array
{
    $out = [];

    foreach (array_keys(theme_taxonomies()) as $name) {
        $out[$name] = [];
    }

    foreach ($selected as $name => $ids) {
        if (!array_key_exists($name, $out) || $ids === []) {
            continue;
        }

        $ids = array_values(array_unique(array_map('intval', $ids)));
        $placeholders = implode(',', array_fill(0, count($ids), '?'));

        $stmt = db()->prepare("
            SELECT *
            FROM taxonomy
            WHERE taxonomy_type = ?
              AND id IN ({$placeholders})
            ORDER BY name
        ");
        $stmt->execute(array_merge([$name], $ids));

        $out[$name] = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    return $out;
}

/**
 * Build the page array the preview renderer expects.
 *
 * @param array<string, mixed>      $payload  From content_editor_payload().
 * @param array<string, mixed>|null $existing Stored row when editing.
 * @return array<string, mixed>
 */
function content_editor_preview_page(
    string $contentType,
    array $payload,
    ?array $existing = null,
    ?string $locale = null
): array
{
    $content = is_array($payload['content'] ?? null) ? $payload['content'] : [];
    $id      = isset($content['id'])
        ? (int) $content['id']
        : (isset($existing['id']) ? (int) $existing['id'] : null);
    $slug    = (string) ($payload['slug'] ?? '');
    $locale  = $locale ?? (string) ($payload['locale'] ?? current_locale());

    $parentId = $content['parent_id'] ?? null;
    $parentId = $parentId !== null ? (int) $parentId : null;

    $allRows = content_path_rows($contentType, $locale);
    $full    = build_full_slug([
        'id'        => $id,
        'slug'      => $slug,
        'parent_id' => $parentId,
    ], $allRows);

    $prefix = content_url_prefix($contentType, $locale);
    $path   = trim(
        ($locale === default_locale() ? '' : trim($locale, '/') . '/')
        . ($prefix !== '' ? $prefix . '/' : '')
        . $full,
        '/'
    );

    $taxonomies = content_editor_taxonomy_terms($payload['taxonomies'] ?? []);

    $page = $content;
    $page['id']         = $id;
    $page['parent_id']  = $parentId;
    $page['type']       = $contentType;
    $page['slug']       = $slug;
    $page['path']       = $path;
    $page['locale']     = $locale;
    $page['locale_fallback'] = false;
    $page['title']      = (string) ($payload['title'] ?? '');
    $page['status']     = (string) ($payload['status'] ?? 'draft');
    $page['components'] = is_array($content['body'] ?? null) ? $content['body'] : [];
    $page['body']       = $page['components'];
    $page['taxonomies'] = $taxonomies;
    $page['categories'] = $taxonomies['category'] ?? [];
    $page['tags']       = $taxonomies['tag'] ?? [];

    // Keep the timestamps the renderer uses for dates and structured data.
    $page['created_at']   ??= time();
    $page['updated_at']   ??= time();
    $page['published_at'] = $content['published_at'] ?? null;
    $page['scheduled_at'] = $content['scheduled_at'] ?? null;

    return $page;
}
