<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Content translations
|--------------------------------------------------------------------------
|
| The base content row is the default-language record. A translation row
| holds the localized title, slug, meta and body for one non-default locale.
| This helper applies it to a page array.
*/

/**
 * Apply a locale to a content or page array.
 *
 * A missing translation leaves the default fields in place and sets
 * `locale_fallback`, which the front uses for robots and canonical handling.
 *
 * @param array<string, mixed> $row
 * @return array<string, mixed>
 */
function content_with_locale(array $row, ?string $locale = null): array
{
    $locale  ??= current_locale();
    $default = default_locale();

    $row['locale']          = $locale;
    $row['locale_fallback'] = false;

    if ($locale === $default || empty($row['id'])) {
        return $row;
    }

    $translation = content_translation((int) $row['id'], $locale);

    if ($translation === null) {
        $row['locale_fallback'] = true;

        return $row;
    }

    $row['title'] = $translation['title'];
    $row['slug']  = $translation['slug'];
    $row['meta']  = $translation['meta'];

    if (array_key_exists('components', $row)) {
        $row['components'] = $translation['body'];
    }

    if (array_key_exists('body', $row)) {
        $row['body'] = $translation['body'];
    }

    return $row;
}

/**
 * Locale codes that have a saved translation for each content id.
 *
 * @param list<int> $contentIds
 * @return array<int, list<string>>
 */
function content_translation_locales(array $contentIds): array
{
    $ids = array_values(array_unique(array_filter(
        array_map('intval', $contentIds),
        static fn(int $id): bool => $id > 0
    )));

    if ($ids === []) {
        return [];
    }

    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $stmt = db()->prepare("
        SELECT content_id, locale
        FROM content_translations
        WHERE content_id IN ({$placeholders})
        ORDER BY content_id, locale
    ");
    $stmt->execute($ids);

    $locales = [];

    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
        $locales[(int) $row['content_id']][] = (string) $row['locale'];
    }

    return $locales;
}

/**
 * Is this slug already the effective slug of another item in the locale?
 *
 * An untranslated item uses its base slug, so that fallback slug counts too.
 * Trashed items count, like the content table's own unique slug rule.
 */
function content_translation_slug_taken(
    string $type,
    ?int $parentId,
    string $locale,
    string $slug,
    ?int $ignoreContentId = null
): bool {
    $sql = "
        SELECT c.id
        FROM content c
        LEFT JOIN content_translations t
          ON t.content_id = c.id AND t.locale = :locale
        WHERE c.type = :type
          AND c.parent_id " . ($parentId === null ? 'IS NULL' : '= :parent_id') . "
          AND (CASE WHEN t.slug IS NOT NULL AND t.slug <> '' THEN t.slug ELSE c.slug END) = :slug
    ";
    $params = [
        'type'   => $type,
        'locale' => $locale,
        'slug'   => $slug,
    ];

    if ($parentId !== null) {
        $params['parent_id'] = $parentId;
    }

    if ($ignoreContentId !== null) {
        $sql .= ' AND c.id <> :ignore_id';
        $params['ignore_id'] = $ignoreContentId;
    }

    $stmt = db()->prepare($sql . ' LIMIT 1');
    $stmt->execute($params);

    return (bool) $stmt->fetchColumn();
}

/**
 * Save a non-default translation. The base content row is never changed.
 *
 * A published item keeps its old locale URL alive when a translation slug
 * changes, including the first save when it differs from the fallback slug.
 */
function save_content_translation(int $contentId, string $locale, array $data): ?int
{
    if ($contentId <= 0 || $locale === default_locale() || !isset(site_locales()[$locale])) {
        return null;
    }

    $row = load_content_by_id_admin($contentId);

    if ($row === null) {
        return null;
    }

    $title = trim((string) ($data['title'] ?? ''));
    $slug  = trim((string) ($data['slug'] ?? ''));

    if ($title === '' || $slug === '') {
        return null;
    }

    $type     = (string) $row['type'];
    $parentId = $row['parent_id'] !== null ? (int) $row['parent_id'] : null;

    if (content_translation_slug_taken($type, $parentId, $locale, $slug, $contentId)) {
        $typeLabel = strtolower((string) (theme_config()['content_types'][$type]['label'] ?? $type));

        throw new RuntimeException(admin_trans('content_error_slug_taken', [
            'slug' => $slug,
            'type' => $typeLabel,
        ]));
    }

    $pdo       = db();
    $now       = time();
    $published = (string) ($row['status'] ?? '') === 'published';
    $pathRow   = ['id' => $contentId, 'slug' => (string) $row['slug'], 'parent_id' => $parentId];
    $oldPath   = '';

    if ($published && function_exists('redirect_content_path')) {
        $oldPath = redirect_content_path($type, $pathRow, [], $locale);
    }

    $meta = is_array($data['meta'] ?? null) ? $data['meta'] : [];
    $body = is_array($data['body'] ?? null) ? $data['body'] : [];
    $metaJson = content_version_json($meta, '{}');
    $bodyJson = content_version_json($body, '[]');
    $existing = content_translation($contentId, $locale);

    if ($existing !== null) {
        $stmt = $pdo->prepare("
            UPDATE content_translations
            SET title = :title,
                slug = :slug,
                meta = :meta,
                body = :body,
                search_text = NULL,
                updated_at = :updated_at
            WHERE id = :id
        ");
        $stmt->execute([
            'title'      => $title,
            'slug'       => $slug,
            'meta'       => $metaJson,
            'body'       => $bodyJson,
            'updated_at' => $now,
            'id'         => (int) $existing['id'],
        ]);
        $translationId = (int) $existing['id'];
    } else {
        $stmt = $pdo->prepare("
            INSERT INTO content_translations
                (content_id, locale, title, slug, meta, body, search_text, created_at, updated_at)
            VALUES
                (:content_id, :locale, :title, :slug, :meta, :body, NULL, :created_at, :updated_at)
        ");
        $stmt->execute([
            'content_id' => $contentId,
            'locale'     => $locale,
            'title'      => $title,
            'slug'       => $slug,
            'meta'       => $metaJson,
            'body'       => $bodyJson,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $translationId = (int) $pdo->lastInsertId();
    }

    if ($published && function_exists('redirect_content_path')) {
        $newPath = redirect_content_path($type, $pathRow, [], $locale);

        if ($newPath !== '' && function_exists('redirect_forget_path')) {
            redirect_forget_path($newPath);
        }

        if ($oldPath !== '' && $oldPath !== $newPath
            && function_exists('redirect_save') && function_exists('redirect_is_reserved')
            && !redirect_is_reserved($oldPath)
        ) {
            try {
                redirect_save($oldPath, $newPath, 301);
            } catch (Throwable $exception) {
                debug_log('redirect not recorded for /' . $oldPath . '/: ' . $exception->getMessage());
            }
        }
    }

    if (function_exists('search_index_translation')) {
        search_index_translation($translationId);
    }

    invalidate_cache();
    save_sitemap();

    return $translationId;
}


/**
 * Delete a non-default content translation.
 *
 * A published item's old locale URL redirects to the fallback URL after the
 * translation row is gone. Search, cache and sitemap are refreshed here.
 */
function delete_content_translation(int $contentId, string $locale): bool
{
    if ($contentId <= 0 || $locale === default_locale() || !isset(site_locales()[$locale])) {
        return false;
    }

    $row = load_content_by_id_admin($contentId);

    if ($row === null) {
        return false;
    }

    $translation = content_translation($contentId, $locale);

    if ($translation === null) {
        return false;
    }

    $pdo       = db();
    $type      = (string) $row['type'];
    $parentId  = $row['parent_id'] !== null ? (int) $row['parent_id'] : null;
    $published = (string) ($row['status'] ?? '') === 'published';
    $isHome    = (int) (load_settings()['homepage_id'] ?? 0) === $contentId;
    $pathRow   = ['id' => $contentId, 'slug' => (string) $row['slug'], 'parent_id' => $parentId];
    $oldPath   = '';

    if ($published && !$isHome && function_exists('redirect_content_path')) {
        $oldPath = redirect_content_path($type, $pathRow, [], $locale);
    }

    $pdo->prepare("DELETE FROM content_translations WHERE id = ?")->execute([(int) $translation['id']]);

    if ($published && !$isHome && function_exists('redirect_content_path')) {
        $newPath = redirect_content_path($type, $pathRow, [], $locale);

        if ($newPath !== '' && function_exists('redirect_forget_path')) {
            redirect_forget_path($newPath);
        }

        if ($oldPath !== '' && $newPath !== '' && $oldPath !== $newPath
            && function_exists('redirect_save') && function_exists('redirect_is_reserved')
            && !redirect_is_reserved($oldPath)
        ) {
            try {
                redirect_save($oldPath, $newPath, 301);
            } catch (Throwable $exception) {
                debug_log('redirect not recorded for /' . $oldPath . '/: ' . $exception->getMessage());
            }
        }
    }

    if (function_exists('search_translation_index_remove')) {
        search_translation_index_remove((int) $translation['id']);
    }

    invalidate_cache();
    save_sitemap();

    return true;
}
