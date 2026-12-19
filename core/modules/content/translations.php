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
