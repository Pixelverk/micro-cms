<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Media translations
|--------------------------------------------------------------------------
|
| The media row carries the shared alt text, description and caption. A
| translation row holds optional overrides for one non-default locale; a blank
| field falls back to the shared value.
*/

/**
 * One media row's translation, or null for the default or a missing locale.
 */
function media_translation(int $mediaId, string $locale): ?array
{
    if ($mediaId <= 0 || $locale === '' || $locale === default_locale()) {
        return null;
    }

    $stmt = db()->prepare("
        SELECT *
        FROM media_translations
        WHERE media_id = :id
          AND locale = :locale
        LIMIT 1
    ");
    $stmt->execute(['id' => $mediaId, 'locale' => $locale]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    return $row ?: null;
}


/**
 * A media row with the current locale's alt text, description and caption
 * overlaid.
 *
 * Each field falls back separately to the shared value.
 */
function media_with_locale(array $media, ?string $locale = null): array
{
    $locale ??= current_locale();

    if (empty($media['id']) || $locale === default_locale()) {
        return $media;
    }

    $translation = media_translation((int) $media['id'], $locale);

    if ($translation === null) {
        return $media;
    }

    $alt = trim((string) ($translation['alt_text'] ?? ''));
    $description = trim((string) ($translation['description'] ?? ''));
    $caption = trim((string) ($translation['caption'] ?? ''));

    if ($alt !== '') {
        $media['alt_text'] = $alt;
    }

    if ($description !== '') {
        $media['description'] = $description;
    }

    if ($caption !== '') {
        $media['caption'] = $caption;
    }

    return $media;
}

/**
 * Resolved caption for a media id, in the current or supplied locale.
 *
 * This takes the same image value render_image() accepts. A locale override
 * wins when it is set; a blank override falls back to the shared caption, and
 * URLs or missing media have no caption.
 */
function media_caption(mixed $value, ?string $locale = null): string
{
    $value = is_scalar($value) ? trim((string) $value) : '';

    if ($value === '' || !ctype_digit($value)) {
        return '';
    }

    $media = media_by_id((int) $value);

    if ($media === null) {
        return '';
    }

    $media = media_with_locale($media, $locale);

    return trim((string) ($media['caption'] ?? ''));
}


/**
 * Translations for a set of media ids, keyed by media id and locale.
 *
 * @param list<int> $mediaIds
 * @return array<int, array<string, array{alt_text: string, description: string, caption: string}>>
 */
function media_translation_map(array $mediaIds): array
{
    $ids = array_values(array_unique(array_filter(
        array_map('intval', $mediaIds),
        static fn(int $id): bool => $id > 0
    )));

    if ($ids === []) {
        return [];
    }

    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $stmt = db()->prepare("
        SELECT media_id, locale, alt_text, description, caption
        FROM media_translations
        WHERE media_id IN ({$placeholders})
        ORDER BY media_id, locale
    ");
    $stmt->execute($ids);

    $translations = [];

    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
        $translations[(int) $row['media_id']][(string) $row['locale']] = [
            'alt_text'    => (string) ($row['alt_text'] ?? ''),
            'description' => (string) ($row['description'] ?? ''),
            'caption'     => (string) ($row['caption'] ?? ''),
        ];
    }

    return $translations;
}


/**
 * Save per-locale overrides for one media row.
 *
 * Only enabled non-default locales are accepted. Clearing all three fields
 * removes that locale's row, returning it to the shared values.
 */
function save_media_translations(int $mediaId, array $translations): void
{
    if ($mediaId <= 0 || $translations === []) {
        return;
    }

    $locales = site_locales();
    $default = default_locale();
    $existing = media_translation_map([$mediaId])[$mediaId] ?? [];
    $pdo = db();
    $now = time();

    foreach ($translations as $locale => $fields) {
        $locale = (string) $locale;

        if ($locale === $default || !isset($locales[$locale]) || !is_array($fields)) {
            continue;
        }

        $alt = trim((string) ($fields['alt_text'] ?? ''));
        $description = trim((string) ($fields['description'] ?? ''));
        $caption = trim((string) ($fields['caption'] ?? ''));

        if (isset($existing[$locale])) {
            if ($alt === '' && $description === '' && $caption === '') {
                $pdo->prepare("DELETE FROM media_translations WHERE media_id = ? AND locale = ?")
                    ->execute([$mediaId, $locale]);
            } else {
                $pdo->prepare("
                    UPDATE media_translations
                    SET alt_text = ?, description = ?, caption = ?, updated_at = ?
                    WHERE media_id = ? AND locale = ?
                ")->execute([$alt, $description, $caption, $now, $mediaId, $locale]);
            }

            continue;
        }

        if ($alt === '' && $description === '' && $caption === '') {
            continue;
        }

        $pdo->prepare("
            INSERT INTO media_translations
                (media_id, locale, alt_text, description, caption, created_at, updated_at)
            VALUES (?, ?, ?, ?, ?, ?, ?)
        ")->execute([$mediaId, $locale, $alt, $description, $caption, $now, $now]);
    }
}
