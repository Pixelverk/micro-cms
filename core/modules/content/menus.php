<?php
declare(strict_types=1);

/**
 * Return all menus with full info
 *
 * @return array Each menu: ['id', 'label', 'slug', 'items' => array, 'updated_at']
 */
function list_menus(): array
{
    $pdo = db();

    $stmt = $pdo->query("SELECT id, label, slug, items, updated_at FROM menus ORDER BY label ASC");
    $menus = [];

    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $menus[] = [
            'id'         => $row['id'],
            'label'      => $row['label'],
            'slug'       => $row['slug'],
            'items'      => json_decode($row['items'], true) ?? [],
            'updated_at' => (int)($row['updated_at'] ?? 0),
        ];
    }

    return $menus;
}

/**
 * Return menus keyed by slug
 *
 * @return array ['slug' => ['label' => ..., 'slug' => ..., 'items' => [...], 'updated_at' => ...]]
 */
function load_menus(): array
{
    $menus = [];
    foreach (list_menus() as $menu) {
        $menus[$menu['slug']] = $menu;
    }
    return $menus;
}

/**
 * Get a single menu by slug
 *
 * @param string $slug
 * @return array ['label' => '', 'slug' => '', 'items' => [], 'updated_at' => 0]
 */
function get_menu(string $slug): array
{
    $menus = load_menus();
    return $menus[$slug] ?? ['label' => '', 'slug' => $slug, 'items' => [], 'updated_at' => 0];
}

/**
 * Get the menu assigned to a theme location.
 *
 * The location is one of the menu_locations declared in theme.php. The admin's
 * assignment wins; with no assignment the slot falls back to a menu whose slug
 * matches the location, which is how the seeded main/footer menus work. A
 * location the theme does not declare, or one with neither an assignment nor a
 * same-named menu, resolves to an empty menu so the component renders nothing.
 *
 * Items come back ready to render: resolved URLs, hidden branches dropped, and
 * the active trail marked for the page being served.
 */
function get_menu_for_location(string $location): array
{
    $theme = theme_config();
    $locations = $theme['menu_locations'] ?? [];
    if (!array_key_exists($location, $locations)) {
        return ['label' => '', 'slug' => '', 'items' => [], 'updated_at' => 0];
    }

    $assignments = get_setting('menu_locations', []);
    $menuSlug = is_array($assignments) ? ($assignments[$location] ?? $location) : $location;

    $menu = get_menu((string) $menuSlug);
    $menu['items'] = menu_items_prepare($menu['items']);

    return $menu;
}

/*
|--------------------------------------------------------------------------
| Menu items
|--------------------------------------------------------------------------
|
| An item is {type, label, slug, target, hidden, children}. `type` is a content
| type key, 'url' for a hand-written link, or 'category'/'tag' for an archive.
| A content item also carries `content_id`, which is how a renamed page keeps
| its menu link: the id resolves to the row's *current* path. The stored slug is
| the fallback, so items written before ids existed — and packages, which never
| carry ids — still resolve.
|
*/

/**
 * Prepare a menu tree for rendering.
 *
 * @param list<array<string, mixed>> $items
 * @param string $currentPath Path being served; taken from the request when empty.
 * @return list<array<string, mixed>>
 */
function menu_items_prepare(array $items, string $currentPath = ''): array
{
    $context = ['rows' => [], 'terms' => []];

    $items = menu_items_resolve($items, $context);
    $items = menu_items_localize_labels($items);

    menu_items_mark_active($items, menu_path_normalise($currentPath !== '' ? $currentPath : menu_current_path()) ?? '');

    return $items;
}


/**
 * The label a menu item shows in a locale, falling back to its base label.
 */
function menu_item_label(array $item, ?string $locale = null): string
{
    $locale = $locale ?? current_locale();
    $labels = is_array($item['labels'] ?? null) ? $item['labels'] : [];

    if ($locale !== default_locale()) {
        $label = $labels[$locale] ?? '';

        if (is_scalar($label) && trim((string) $label) !== '') {
            return trim((string) $label);
        }
    }

    return (string) ($item['label'] ?? '');
}


/**
 * Replace each item's label with its current-locale variant for rendering.
 *
 * The stored labels map stays on the item for editors and packages.
 */
function menu_items_localize_labels(array $items): array
{
    foreach ($items as &$item) {
        if (!is_array($item)) {
            continue;
        }

        $item['label'] = menu_item_label($item);
        $item['children'] = menu_items_localize_labels(is_array($item['children'] ?? null) ? $item['children'] : []);
    }
    unset($item);

    return $items;
}


/**
 * Whether any menu item carries a label for another locale.
 */
function menus_have_label_translations(): bool
{
    $hasLabels = static function (array $items) use (&$hasLabels): bool {
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }

            if (!empty($item['labels']) && is_array($item['labels'])) {
                return true;
            }

            if ($hasLabels(is_array($item['children'] ?? null) ? $item['children'] : [])) {
                return true;
            }
        }

        return false;
    };

    foreach (list_menus() as $menu) {
        if ($hasLabels(is_array($menu['items'] ?? null) ? $menu['items'] : [])) {
            return true;
        }
    }

    return false;
}

/**
 * The path of the request being served, as a menu URL would name it.
 */
function menu_current_path(): string
{
    return (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
}

/**
 * Normalise a URL to the path two links can be compared by.
 *
 * Returns null when there is nothing to compare: absolute URLs, fragments and
 * non-http schemes are never the page you are on. A real path comes back
 * without its leading or trailing slash, so the site root is ''. The configured
 * base path is stripped, so a subfolder install compares its own paths.
 */
function menu_path_normalise(string $url): ?string
{
    $url = trim($url);

    if ($url === '' || $url === '#' || str_starts_with($url, '//')) {
        return null;
    }

    if (preg_match('#^[a-z][a-z0-9+.-]*:#i', $url)) {
        return null;
    }

    $path = (string) parse_url($url, PHP_URL_PATH);
    $base = rtrim((string) (config('url') ?? ''), '/');

    if ($base !== '' && str_starts_with($path, $base)) {
        $path = substr($path, strlen($base));
    }

    return trim($path, '/');
}

/**
 * Resolve every item's URL, dropping hidden items and their branches.
 *
 * @param list<array<string, mixed>> $items
 * @param array{rows: array<string, list<array<string, mixed>>>, terms: array<string, array<string, mixed>|false>} $context
 * @param bool $keepHidden Keep hidden items, as the admin editor needs to.
 * @return list<array<string, mixed>>
 */
function menu_items_resolve(array $items, array &$context, bool $keepHidden = false): array
{
    $resolved = [];

    foreach ($items as $item) {
        if (!is_array($item) || (!$keepHidden && !empty($item['hidden']))) {
            continue;
        }

        $children = is_array($item['children'] ?? null) ? $item['children'] : [];
        $target   = menu_item_target($item, $context);

        $item['children'] = menu_items_resolve($children, $context, $keepHidden);
        $item['url']      = $target['url'];
        $item['broken']   = $target['broken'];

        $resolved[] = $item;
    }

    return $resolved;
}

/**
 * What one item points at.
 *
 * @param array<string, mixed> $item
 * @param array{rows: array<string, list<array<string, mixed>>>, terms: array<string, array<string, mixed>|false>} $context
 * @return array{url: string, broken: bool}
 */
function menu_item_target(array $item, array &$context): array
{
    $type = (string) ($item['type'] ?? 'url');
    $slug = trim((string) ($item['slug'] ?? ''));

    if ($type === 'url') {
        return ['url' => $slug !== '' ? $slug : '#', 'broken' => false];
    }

    if ($type === 'category' || $type === 'tag' || $type === 'taxonomy') {
        // A taxonomy link names its taxonomy; the legacy category/tag kinds
        // name themselves.
        $taxonomyName = $type === 'taxonomy' ? trim((string) ($item['taxonomy'] ?? '')) : $type;

        if (taxonomy_config($taxonomyName) === null) {
            return ['url' => '', 'broken' => true];
        }

        $key = $taxonomyName . ':' . $slug;

        if (!isset($context['terms'][$key])) {
            $term = taxonomy_term_by_base_slug($taxonomyName, $slug);
            $context['terms'][$key] = $term ?? false;
        }

        $term = $context['terms'][$key];

        if ($term === false) {
            return ['url' => taxonomy_url($taxonomyName, $slug), 'broken' => true];
        }

        $term = taxonomy_with_locale($term);

        return ['url' => taxonomy_url($taxonomyName, (string) $term['slug']), 'broken' => false];
    }

    // Anything else has to be a content type the theme declares.
    if (!isset(theme_config()['content_types'][$type])) {
        return ['url' => '', 'broken' => true];
    }

    $locale        = current_locale();
    $defaultLocale = default_locale();
    $row           = null;
    $id            = (int) ($item['content_id'] ?? 0);

    if ($id > 0) {
        // Front visibility: a draft or trashed page is not something the public
        // navigation may link to.
        $row = load_content_by_id($id);

        if ($row !== null && (string) $row['type'] !== $type) {
            $row = null; // The id was reused by another type.
        }
    }

    if ($row === null && $slug !== '') {
        // Stored menu slugs are the default-language paths. Resolve them there,
        // then build the URL below for the locale being rendered.
        $defaultKey = $type . '|' . $defaultLocale;
        $context['rows'][$defaultKey] ??= content_path_rows($type, $defaultLocale);
        $candidate = menu_content_row_by_slug($type, $slug, $context['rows'][$defaultKey]);

        if ($candidate !== null) {
            $row = load_content_by_id((int) $candidate['id']);
        }
    }

    if ($row === null) {
        return ['url' => '', 'broken' => true];
    }

    $localeKey = $type . '|' . $locale;
    $context['rows'][$localeKey] ??= content_path_rows($type, $locale);

    return ['url' => content_url($row, $context['rows'][$localeKey], $locale), 'broken' => false];
}

/**
 * Find a content row by the slug an item stored: its own slug, or a full path.
 *
 * @param list<array<string, mixed>> $rows
 * @return array<string, mixed>|null
 */
function menu_content_row_by_slug(string $type, string $slug, array $rows): ?array
{
    $want = trim($slug, '/');

    if ($want === '') {
        return null;
    }

    foreach ($rows as $row) {
        if ((string) $row['slug'] === $want) {
            return $row;
        }
    }

    foreach ($rows as $row) {
        if (build_full_slug($row, $rows) === $want) {
            return $row;
        }
    }

    return null;
}

/**
 * Mark the active trail: the page's own link, and the items it sits under.
 *
 * An item owns its subpaths, so /blog/ is active while reading /blog/a-post/,
 * but the site root only ever matches itself.
 *
 * @param list<array<string, mixed>> $items
 * @return bool Whether anything in this branch is active.
 */
function menu_items_mark_active(array &$items, string $current): bool
{
    $active = false;

    foreach ($items as &$item) {
        $children = is_array($item['children'] ?? null) ? $item['children'] : [];
        $childActive = $children !== [] && menu_items_mark_active($children, $current);
        $item['children'] = $children;

        $target = menu_path_normalise((string) ($item['url'] ?? ''));

        // The root only ever matches itself; everything else also owns its
        // subpaths, so /blog/ is active while reading /blog/a-post/.
        $exact = $target !== null && $target === $current;
        $owns  = $target !== null && $target !== '' && str_starts_with($current, $target . '/');

        $item['current'] = $exact;
        $item['active']  = $exact || $owns || $childActive;

        $active = $active || $item['active'];
    }
    unset($item);

    return $active;
}

/**
 * Menu items without database ids, for a content package.
 *
 * Ids belong to the site that wrote them; the slug travels instead, and the
 * importer resolves it again on the other side.
 *
 * @param list<array<string, mixed>> $items
 * @return list<array<string, mixed>>
 */
function menu_items_strip_ids(array $items): array
{
    $clean = [];

    foreach ($items as $item) {
        if (!is_array($item)) {
            continue;
        }

        unset($item['content_id']);
        $item['children'] = menu_items_strip_ids(is_array($item['children'] ?? null) ? $item['children'] : []);

        $clean[] = $item;
    }

    return $clean;
}

/**
 * Re-resolve imported menu items to this install's ids.
 *
 * Called after the package's content is in place, so a menu keeps pointing at
 * its pages rather than at the ids of the site it came from.
 *
 * @param list<array<string, mixed>> $items
 * @return list<array<string, mixed>>
 */
function menu_items_attach_ids(array $items): array
{
    $types = array_keys(theme_config()['content_types'] ?? []);

    foreach ($items as &$item) {
        if (!is_array($item)) {
            continue;
        }

        $item['children'] = menu_items_attach_ids(is_array($item['children'] ?? null) ? $item['children'] : []);

        $type = (string) ($item['type'] ?? '');
        $slug = (string) ($item['slug'] ?? '');

        if ($slug !== '' && empty($item['content_id']) && in_array($type, $types, true)) {
            $row = menu_content_row_by_slug($type, $slug, content_path_rows($type));

            if ($row !== null) {
                $item['content_id'] = (int) $row['id'];
            }
        }
    }
    unset($item);

    return $items;
}

/**
 * Save or update a single menu
 *
 * @param array $menu ['label' => string, 'slug' => string, 'items' => array]
 * @return bool
 */
function save_menu(array $menu): bool
{
    $pdo = db();
    $now = time();

    $label = $menu['label'] ?? '';
    $slug  = $menu['slug'] ?? (sanitize_slug($label) ?: 'menu');
    $items = json_encode($menu['items'] ?? [], JSON_THROW_ON_ERROR);

    // Check existence
    $stmt = $pdo->prepare("SELECT id FROM menus WHERE slug = :slug LIMIT 1");
    $stmt->execute(['slug' => $slug]);
    $exists = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($exists) {
        // Update
        $stmt = $pdo->prepare("
            UPDATE menus
            SET label = :label, items = :items, updated_at = :updated_at
            WHERE slug = :slug
        ");
        $success = $stmt->execute([
            'label'      => $label,
            'items'      => $items,
            'updated_at' => $now,
            'slug'       => $slug,
        ]);
    } else {
        // Insert
        $stmt = $pdo->prepare("
            INSERT INTO menus (label, slug, items, updated_at)
            VALUES (:label, :slug, :items, :updated_at)
        ");
        $success = $stmt->execute([
            'label'      => $label,
            'slug'       => $slug,
            'items'      => $items,
            'updated_at' => $now,
        ]);
    }

    invalidate_cache();
    return $success;
}

/**
 * Delete a menu by slug
 *
 * @param string $slug
 * @return bool
 */
function delete_menu(string $slug): bool
{
    $pdo = db();
    $stmt = $pdo->prepare("DELETE FROM menus WHERE slug = :slug");
    $success = $stmt->execute(['slug' => $slug]);
    invalidate_cache();
    return $success;
}

/**
 * Normalise the posted menu item tree before it is saved.
 *
 * `type` is a content type key, 'url' for a hand-written link, or 'taxonomy'
 * for an archive (with a `taxonomy` name; the legacy 'category' / 'tag' kinds
 * still resolve). `content_id` is what lets a link follow a renamed page;
 * the slug beside it is the fallback. Neither `content_id` nor `hidden` is
 * written when it carries no information, so a plain item stays plain.
 */
function process_menu_items(array $items): array {
    $theme = theme_config();
    $kinds = array_merge(
        ['url', 'category', 'tag', 'taxonomy'],
        array_keys($theme['content_types'] ?? [])
    );

    $result = [];

    foreach ($items as $item) {
        if (!is_array($item)) {
            continue;
        }

        $type = (string) ($item['type'] ?? 'url');

        // An item whose kind this install does not know is treated as a custom
        // link rather than silently dropped.
        if (!in_array($type, $kinds, true)) {
            $type = 'url';
        }

        $entry = [
            'type'     => $type,
            'label'    => (string) ($item['label'] ?? ''),
            'slug'     => (string) ($item['slug'] ?? ''),
            'target'   => ($item['target'] ?? '_self') === '_blank' ? '_blank' : '_self',
            'children' => [],
        ];

        $contentId = (int) ($item['content_id'] ?? 0);

        if ($contentId > 0) {
            $entry['content_id'] = $contentId;
        }

        if ($type === 'taxonomy') {
            $taxonomyName = trim((string) ($item['taxonomy'] ?? ''));

            if ($taxonomyName !== '') {
                $entry['taxonomy'] = $taxonomyName;
            }
        }

        $labels = [];
        $rawLabels = is_array($item['labels'] ?? null) ? $item['labels'] : [];

        foreach ($rawLabels as $localeCode => $label) {
            $localeCode = (string) $localeCode;

            if ($localeCode === default_locale() || !validate_language_code($localeCode) || !is_scalar($label)) {
                continue;
            }

            $label = trim((string) $label);

            if ($label !== '') {
                $labels[$localeCode] = $label;
            }
        }

        if ($labels !== []) {
            $entry['labels'] = $labels;
        }

        if (!empty($item['hidden'])) {
            $entry['hidden'] = true;
        }

        if (!empty($item['children']) && is_array($item['children'])) {
            $entry['children'] = process_menu_items($item['children']);
        }

        $result[] = $entry;
    }
    return $result;
}