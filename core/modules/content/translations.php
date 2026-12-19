<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Content translations
|--------------------------------------------------------------------------
|
| The base content row is the default-language record. A translation row
| holds the localized title, slug, meta and body for one non-default locale.
| These helpers read that row and apply it to a page array.
*/

/**
 * One content item's translation, or null when that locale has none.
 *
 * @return array{id: int, content_id: int, locale: string, title: string, slug: string, meta: array<string, mixed>, body: array<int, mixed>, search_text: string|null, created_at: int, updated_at: int}|null
 */
function content_translation(int $contentId, string $locale): ?array
{
    $stmt = db()->prepare("
        SELECT id, content_id, locale, title, slug, meta, body, search_text, created_at, updated_at
        FROM content_translations
        WHERE content_id = :content_id
          AND locale = :locale
        LIMIT 1
    ");
    $stmt->execute(['content_id' => $contentId, 'locale' => $locale]);

    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$row) {
        return null;
    }

    $meta = json_decode((string) ($row['meta'] ?? ''), true);
    $body = json_decode((string) ($row['body'] ?? ''), true);

    return [
        'id'          => (int) $row['id'],
        'content_id'  => (int) $row['content_id'],
        'locale'      => (string) $row['locale'],
        'title'       => (string) $row['title'],
        'slug'        => (string) $row['slug'],
        'meta'        => is_array($meta) ? $meta : [],
        'body'        => is_array($body) ? $body : [],
        'search_text' => $row['search_text'] !== null ? (string) $row['search_text'] : null,
        'created_at'  => (int) $row['created_at'],
        'updated_at'  => (int) $row['updated_at'],
    ];
}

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
