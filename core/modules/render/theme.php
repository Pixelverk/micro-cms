<?php
declare(strict_types=1);



/**
 * Translate a theme interface string.
 *
 * The current locale's theme/lang file wins, then the default locale's file,
 * then the key itself. ':name' placeholders are replaced longest-name first,
 * as admin_trans() does.
 */
function theme_trans(string $key, array $replace = []): string
{
    static $files = [];

    $load = static function (string $locale) use (&$files): array {
        if (!array_key_exists($locale, $files)) {
            $file = theme('lang/' . $locale . '.php');
            $texts = is_file($file) ? require $file : [];
            $files[$locale] = is_array($texts) ? $texts : [];
        }

        return $files[$locale];
    };

    $text = $load(current_locale())[$key] ?? $load(default_locale())[$key] ?? $key;

    $names = array_keys($replace);
    usort($names, static fn($a, $b): int => strlen((string) $b) <=> strlen((string) $a));

    foreach ($names as $name) {
        $text = str_replace(':' . $name, (string) $replace[$name], (string) $text);
    }

    return (string) $text;
}


/**
 * A theme string when the locale provides one, else the manifest label.
 */
function theme_label(string $key, string $fallback): string
{
    $text = theme_trans($key);

    return $text === $key ? $fallback : $text;
}


/**
 * The public label of a content type, with a theme-language override.
 */
function theme_content_type_label(string $type): string
{
    $config   = theme_config()['content_types'][$type] ?? [];
    $fallback = (string) ($config['label'] ?? ucfirst(str_replace('_', ' ', $type)));

    return theme_label('content_type_' . $type . '_label', $fallback);
}


/**
 * Public form field label, with a theme-language override.
 */
function theme_form_field_label(string $formType, string $field, string $fallback): string
{
    if ($formType === '' || $field === '') {
        return $fallback;
    }

    return theme_label('form_' . $formType . '_' . $field . '_label', $fallback);
}


/**
 * Public form option label, with a theme-language override.
 */
function theme_form_option_label(string $formType, string $field, string $option, string $fallback): string
{
    if ($formType === '' || $field === '') {
        return $fallback;
    }

    return theme_label('form_' . $formType . '_' . $field . '_' . $option . '_label', $fallback);
}


/**
 * The site logo: the Settings value, else the theme manifest, else nothing.
 */
function site_logo_url(): string
{
    $value = trim((string) get_setting('logo', ''));

    if ($value !== '') {
        return resolve_image_value($value);
    }

    $fallback = (string) (theme_config()['icons']['logo'] ?? '');

    return $fallback !== '' ? asset($fallback) : '';
}


/**
 * The favicon: the Settings value, else the theme manifest, else nothing.
 */
function site_favicon_url(): string
{
    $value = trim((string) get_setting('favicon', ''));

    if ($value !== '') {
        return resolve_image_value($value);
    }

    $fallback = (string) (theme_config()['icons']['favicon'] ?? '');

    return $fallback !== '' ? asset($fallback) : '';
}


/**
 * The breadcrumb trail for a page or taxonomy archive, top-down.
 *
 * The last item is the current page. The homepage, search and 404 pages have
 * no trail. A content type with a URL prefix gets its landing page as a parent
 * when a published page exists at that path.
 *
 * @return list<array{name: string, url: string, current: bool}>
 */
function theme_breadcrumb_trail(array $page, ?string $locale = null): array
{
    $locale     = $locale ?? current_locale();
    $settings   = load_settings();
    $id         = (int) ($page['id'] ?? 0);
    $homepageId = (int) ($settings['homepage_id'] ?? 0);
    $status     = (string) ($page['status'] ?? '');
    $type       = (string) ($page['type'] ?? '');

    if ($status === '404' || $type === 'search') {
        return [];
    }

    if ($id > 0 && $homepageId > 0 && $id === $homepageId) {
        return [];
    }

    $currentUrl = url((string) ($page['path'] ?? ''));

    if (isset($page['pagination']) && (int) ($page['pagination']['page'] ?? 1) > 1) {
        $currentUrl = pagination_url($currentUrl, (int) $page['pagination']['page']);
    }

    $home = [
        'name'    => theme_trans('site_home'),
        'url'     => locale_home_url($locale),
        'current' => false,
    ];

    if (!empty($page['taxonomy']['slug']) && !empty($page['taxonomy']['taxonomy_type'])) {
        $term = trim((string) ($page['taxonomy']['name'] ?? $page['title'] ?? $page['taxonomy']['slug'] ?? ''));

        return [
            $home,
            [
                'name'    => $term !== '' ? $term : theme_trans('untitled'),
                'url'     => $currentUrl,
                'current' => true,
            ],
        ];
    }

    if ($id <= 0 || $type === '' || !isset(theme_config()['content_types'][$type])) {
        return [];
    }

    $rows = content_path_rows($type, $locale);
    $byId = [];

    foreach ($rows as $row) {
        $byId[(int) ($row['id'] ?? 0)] = $row;
    }

    $parentId  = (int) ($page['parent_id'] ?? 0);
    $ancestors = [];
    $seen      = [];

    while ($parentId > 0 && !isset($seen[$parentId]) && isset($byId[$parentId])) {
        $seen[$parentId] = true;
        array_unshift($ancestors, $parentId);
        $parentId = (int) ($byId[$parentId]['parent_id'] ?? 0);
    }

    $prefix = content_url_prefix($type, $locale);
    $root   = null;

    if ($prefix !== '') {
        $candidate = load_content_by_slug($prefix, null, $locale);

        if (is_array($candidate)
            && (int) ($candidate['id'] ?? 0) !== $id
            && !in_array((int) ($candidate['id'] ?? 0), $ancestors, true)) {
            $root = $candidate;
        }
    }

    $trail = [$home];

    if ($root !== null) {
        $name = trim((string) ($root['title'] ?? ''));
        $trail[] = [
            'name'    => $name !== '' ? $name : theme_trans('untitled'),
            'url'     => url((string) ($root['path'] ?? '')),
            'current' => false,
        ];
    }

    foreach ($ancestors as $ancestorId) {
        $ancestor = load_content_by_id($ancestorId, $locale);

        if ($ancestor === null) {
            continue;
        }

        $row  = $byId[$ancestorId];
        $name = trim((string) ($ancestor['title'] ?? ''));
        $trail[] = [
            'name'    => $name !== '' ? $name : theme_trans('untitled'),
            'url'     => url(content_path_for_locale([
                'id'        => $ancestorId,
                'type'      => $type,
                'slug'      => (string) ($row['slug'] ?? ''),
                'parent_id' => $row['parent_id'] ?? null,
            ], $locale, $rows)),
            'current' => false,
        ];
    }

    $title = trim((string) ($page['title'] ?? ''));

    $trail[] = [
        'name'    => $title !== '' ? $title : theme_trans('untitled'),
        'url'     => $currentUrl,
        'current' => true,
    ];

    return $trail;
}
