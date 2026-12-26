<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Content package import/export
|--------------------------------------------------------------------------
| The portable JSON document that carries content and settings between
| installs: the theme's demo files, the Utilities export/download, and the
| preview-then-apply import. The document shape is versioned by
| CONTENT_PACKAGE_FORMAT; the admin page orchestrates it through the two
| utilities_* helpers at the bottom.
*/

/** Format version of a content package document. */
const CONTENT_PACKAGE_FORMAT = 1;

/**
 * The sections the posted form asked for.
 *
 * @return array{content: bool, settings: bool}
 */
function utilities_package_sections(): array
{
    $wanted = (array) ($_POST['sections'] ?? []);

    return [
        'content'  => in_array('content', $wanted, true),
        'settings' => in_array('settings', $wanted, true),
    ];
}

/**
 * Read the chosen source and plan it, without writing anything.
 *
 * @param array{content: bool, settings: bool} $sections
 * @return array{errors: list<string>, plan: array<string, mixed>, package: array<string, mixed>, source: string, files: int, token: string, sections: array{content: bool, settings: bool}}
 */
function utilities_import_read(array $sections, string $stashedToken = ''): array
{
    $documents = [];
    $errors    = [];
    $source    = 'demo';
    $files     = 0;
    $token     = '';

    if ($stashedToken !== '') {
        $read   = content_package_stash_read($stashedToken);
        $source = 'files';
        $token  = $stashedToken;
        $files  = count($read['documents']);
        $documents = $read['documents'];
        $errors = $read['errors'];
    } else {
        // A fresh upload on the preview request.
        $uploads = content_package_uploads($_FILES['files'] ?? []);

        if (content_package_uploads_present($uploads)) {
            $stash     = content_package_stash_store($uploads);
            $read      = content_package_stash_read($stash['token']);
            $source    = 'files';
            $token     = $stash['token'];
            $files     = $stash['count'];
            $documents = $read['documents'];
            $errors    = array_merge($stash['errors'], $read['errors']);
        } else {
            $demo      = content_package_theme_demo();
            $documents = $demo['documents'];
            $errors    = $demo['errors'];
        }
    }

    $available = ['content' => false, 'settings' => false];

    foreach ($documents as $document) {
        foreach (['content', 'settings'] as $section) {
            if (isset($document[$section])) {
                $available[$section] = true;
            }
        }
    }

    if (!$sections['content'] && !$sections['settings']) {
        $errors[] = 'Choose content, settings, or both.';
    }

    foreach (['content', 'settings'] as $section) {
        if ($sections[$section] && !$available[$section]) {
            $errors[] = "The package carries no {$section}.";
        }
    }

    // Keep only what was asked for, then plan the result.
    $chosen = [];

    foreach ($documents as $document) {
        if (!$sections['content']) {
            unset($document['content'], $document['taxonomies'], $document['menus'], $document['forms']);
        }

        if (!$sections['settings']) {
            unset($document['settings']);
        }

        if (isset($document['content']) || isset($document['settings'])) {
            $chosen[] = $document;
        }
    }

    $merged = content_package_merge($chosen);
    $plan   = content_package_plan($merged['package']);

    return [
        'errors'   => array_merge($errors, $merged['problems']),
        'plan'     => $plan,
        'package'  => $merged['package'],
        'source'   => $source,
        'files'    => $files,
        'token'    => $token,
        // The apply form repeats these, so it imports what was previewed.
        'sections' => $sections,
    ];
}

/**
 * The settings a package may carry.
 *
 * Only what describes the site's content. Environment and operations settings
 * (site_url, timezone, admin language, media sizes, contact email) and raw
 * admin-only ones (custom CSS, header and footer scripts, robots rules,
 * maintenance) are excluded, because a package that carried site_url or
 * timezone would wreck the install it landed on.
 *
 * @return list<string>
 */
function content_package_setting_keys(): array
{
    return [
        'site_title',
        'site_description',
        'seo_title_suffix',
        'default_layout',
        'default_header',
        'default_footer',
        'content_prefixes',
        'localized_content_prefixes',
        'taxonomy_prefixes',
        'localized_site_settings',
        'menu_locations',
        'locales',
    ];
}


/**
 * Content rows with ids as integers and a full slug path each.
 *
 * @return array{rows: list<array<string, mixed>>, paths: array<int, string>}
 */
function content_package_rows(): array
{
    $rows = db()->query("SELECT * FROM content WHERE deleted_at IS NULL ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC) ?: [];

    foreach ($rows as $index => $row) {
        $rows[$index]['id']        = (int) $row['id'];
        $rows[$index]['parent_id'] = $row['parent_id'] !== null ? (int) $row['parent_id'] : null;
    }

    $paths = [];

    foreach ($rows as $row) {
        $paths[$row['id']] = build_full_slug($row, $rows);
    }

    return ['rows' => $rows, 'paths' => $paths];
}


/**
 * The theme's own demo package.
 *
 * A theme keeps its demo in theme/demo/content.json and theme/demo/settings.json,
 * so the content a theme developer works with lives beside their components and
 * the installer has no opinion about what a site contains.
 *
 * @return array{documents: list<array<string, mixed>>, errors: list<string>}
 */
function content_package_theme_demo(): array
{
    $documents = [];
    $errors    = [];

    foreach (['content', 'settings'] as $part) {
        $file = theme('demo/' . $part . '.json');

        if (!is_file($file)) {
            continue;
        }

        $parsed = content_package_parse((string) file_get_contents($file));

        if ($parsed['document'] === null) {
            $errors[] = basename($file) . ': ' . $parsed['error'];
            continue;
        }

        $documents[] = $parsed['document'];
    }

    return ['documents' => $documents, 'errors' => $errors];
}


/**
 * The content document: everything the editor owns except media.
 *
 * @return array<string, mixed>
 */
function content_package_export_content(): array
{
    $exported = content_package_rows();
    $rows     = $exported['rows'];
    $paths    = $exported['paths'];

    $byId = [];

    foreach ($rows as $row) {
        $byId[$row['id']] = $row;
    }

    $translationsByContent = [];

    foreach (db()->query("SELECT * FROM content_translations ORDER BY content_id ASC, locale ASC") as $translation) {
        $contentId = (int) $translation['content_id'];

        if (!isset($byId[$contentId])) {
            continue;
        }

        $translationsByContent[$contentId][(string) $translation['locale']] = [
            'title'      => (string) $translation['title'],
            'slug'       => (string) $translation['slug'],
            'meta'       => json_decode((string) $translation['meta'], true) ?: [],
            'body'       => json_decode((string) $translation['body'], true) ?: [],
            'created_at' => (int) $translation['created_at'],
            'updated_at' => (int) $translation['updated_at'],
        ];
    }

    $content = [];

    foreach ($rows as $row) {
        $item = [
            'type'  => (string) $row['type'],
            'path'  => $paths[$row['id']],
            'title' => (string) $row['title'],
            'status' => (string) $row['status'],
        ];

        // Optional when it matches what the theme would default to anyway.
        foreach (['layout', 'header', 'footer'] as $key) {
            if (!empty($row[$key])) {
                $item[$key] = (string) $row[$key];
            }
        }

        if ($row['parent_id'] !== null && isset($paths[$row['parent_id']])) {
            $parentType     = (string) ($byId[$row['parent_id']]['type'] ?? $row['type']);
            $item['parent'] = $parentType . ':' . $paths[$row['parent_id']];
        }

        $item['meta'] = json_decode((string) $row['meta'], true) ?: [];
        $item['body'] = json_decode((string) $row['body'], true) ?: [];

        foreach (['published_at', 'scheduled_at', 'created_at', 'updated_at'] as $key) {
            if ($row[$key] !== null) {
                $item[$key] = (int) $row[$key];
            }
        }

        if (!empty($translationsByContent[$row['id']])) {
            $item['translations'] = $translationsByContent[$row['id']];
        }

        $content[] = $item;
    }

    $taxonomies = [];
    $taxonomyTranslations = [];

    foreach (db()->query("SELECT * FROM taxonomy_translations ORDER BY taxonomy_id ASC, locale ASC") as $translation) {
        $taxonomyId = (int) $translation['taxonomy_id'];
        $taxonomyTranslations[$taxonomyId][(string) $translation['locale']] = [
            'name'        => (string) $translation['name'],
            'slug'        => (string) $translation['slug'],
            'description' => (string) ($translation['description'] ?? ''),
            'created_at'  => (int) $translation['created_at'],
            'updated_at'  => (int) $translation['updated_at'],
        ];
    }

    foreach (db()->query("SELECT * FROM taxonomy ORDER BY id ASC") as $term) {
        $item = [
            'type'        => (string) $term['taxonomy_type'],
            'name'        => (string) $term['name'],
            'slug'        => (string) $term['slug'],
            'description' => (string) ($term['description'] ?? ''),
            'content'     => [],
        ];

        if (!empty($taxonomyTranslations[(int) $term['id']])) {
            $item['translations'] = $taxonomyTranslations[(int) $term['id']];
        }

        $taxonomies[] = $item;
    }

    // Attach the content each term is used by, so the links travel with it.
    // Terms are shared, so the key is the taxonomy and slug; the relationship's
    // own content_type is the linked item's type.
    $termIndex = [];

    foreach ($taxonomies as $index => $term) {
        $termIndex[$term['type'] . ':' . $term['slug']] = $index;
    }

    $links = db()->query("
        SELECT r.taxonomy_id, r.content_id, r.content_type, t.taxonomy_type, t.slug
        FROM taxonomy_term_relationships r
        JOIN taxonomy t ON t.id = r.taxonomy_id
    ");

    foreach ($links as $link) {
        $key = $link['taxonomy_type'] . ':' . $link['slug'];
        $row = $byId[(int) $link['content_id']] ?? null;

        if ($row === null || $row['type'] !== $link['content_type'] || !isset($termIndex[$key])) {
            continue;
        }

        $taxonomies[$termIndex[$key]]['content'][] = $row['type'] . ':' . $paths[$row['id']];
    }

    $menus = [];

    foreach (list_menus() as $menu) {
        $menus[] = [
            'label' => (string) $menu['label'],
            'slug'  => (string) $menu['slug'],
            // Ids belong to the site that wrote them. The slug travels, and the
            // importer resolves it against the content it just landed.
            'items' => menu_items_strip_ids($menu['items']),
        ];
    }

    $forms = [];

    $formRows = db()->query("
        SELECT slug, label, fields, translations, notification_emails, notifications_enabled, store_submission,
               auto_reply_enabled, auto_reply_subject, auto_reply_body, created_at, updated_at
        FROM form_definitions
        ORDER BY created_at ASC, slug ASC
    ")->fetchAll();

    foreach ($formRows as $form) {
        $fields       = json_decode((string) $form['fields'], true);
        $translations = json_decode((string) ($form['translations'] ?? ''), true);

        $forms[] = [
            'slug'                  => (string) $form['slug'],
            'label'                 => (string) $form['label'],
            'fields'                => is_array($fields) ? $fields : [],
            'translations'          => is_array($translations) ? $translations : [],
            'notification_emails'   => $form['notification_emails'] !== null
                ? (string) $form['notification_emails']
                : null,
            'notifications_enabled' => (bool) $form['notifications_enabled'],
            'store_submission'      => (bool) $form['store_submission'],
            'auto_reply_enabled'    => (bool) $form['auto_reply_enabled'],
            'auto_reply_subject'    => (string) ($form['auto_reply_subject'] ?? ''),
            'auto_reply_body'       => (string) ($form['auto_reply_body'] ?? ''),
            'created_at'            => (int) $form['created_at'],
            'updated_at'            => (int) $form['updated_at'],
        ];
    }

    return [
        'format'     => CONTENT_PACKAGE_FORMAT,
        'content'    => $content,
        'taxonomies' => $taxonomies,
        'menus'      => $menus,
        'forms'      => $forms,
    ];
}


/**
 * The settings document, including the homepage as a content reference.
 *
 * @return array<string, mixed>
 */
function content_package_export_settings(): array
{
    $settings = load_settings();
    $values   = [];

    foreach (content_package_setting_keys() as $key) {
        if ($key === 'locales') {
            continue;
        }

        if ($key === 'localized_site_settings') {
            $localized = is_array($settings[$key] ?? null) ? $settings[$key] : [];
            $packaged  = [];

            foreach ($localized as $locale => $valuesInLocale) {
                if (!is_array($valuesInLocale)) {
                    continue;
                }

                $entry = [];

                foreach (localized_site_text_setting_keys() as $field) {
                    $value = $valuesInLocale[$field] ?? null;

                    if (is_scalar($value) && trim((string) $value) !== '') {
                        $entry[$field] = (string) $value;
                    }
                }

                if ($entry !== []) {
                    $packaged[(string) $locale] = $entry;
                }
            }

            if ($packaged !== []) {
                $values[$key] = $packaged;
            }

            continue;
        }

        if (array_key_exists($key, $settings)) {
            $values[$key] = $settings[$key];
        }
    }

    // The homepage is stored as an id; a package names it by slug instead.
    $homepageId = (int) ($settings['homepage_id'] ?? 0);

    if ($homepageId > 0) {
        $exported = content_package_rows();

        foreach ($exported['rows'] as $row) {
            if ($row['id'] === $homepageId) {
                $values['homepage'] = $row['type'] . ':' . $exported['paths'][$homepageId];
                break;
            }
        }
    }

    // Always carry the effective ordered list, even when the install still
    // uses the legacy site_language fallback and has no locales row yet.
    $values['locales'] = locale_setting_entries($settings);

    return [
        'format'   => CONTENT_PACKAGE_FORMAT,
        'settings' => $values,
    ];
}


/**
 * A document as the JSON a package file holds.
 */
function content_package_json(array $document): string
{
    return json_encode(
        $document,
        JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
    ) . "\n";
}


/**
 * Decode one uploaded package file.
 *
 * @return array{document: array<string, mixed>|null, error: string}
 */
function content_package_parse(string $json): array
{
    $document = json_decode($json, true);

    if (!is_array($document)) {
        return ['document' => null, 'error' => 'That file is not JSON.'];
    }

    $format = (int) ($document['format'] ?? 0);

    if ($format !== CONTENT_PACKAGE_FORMAT) {
        return ['document' => null, 'error' => 'Unsupported package format ' . ($format ?: 'none') . '.'];
    }

    if (!isset($document['content']) && !isset($document['settings'])) {
        return ['document' => null, 'error' => 'That file carries neither content nor settings.'];
    }

    return ['document' => $document, 'error' => ''];
}


/**
 * Merge parsed documents into one package.
 *
 * @param list<array<string, mixed>> $documents
 * @return array{package: array<string, mixed>, problems: list<string>}
 */
function content_package_merge(array $documents): array
{
    $package = [
        'content'    => [],
        'taxonomies' => [],
        'menus'      => [],
        'forms'      => [],
        'settings'   => [],
        'has_content'  => false,
        'has_forms'    => false,
        'has_settings' => false,
    ];

    $problems = [];

    foreach ($documents as $document) {
        if (isset($document['content'])) {
            if ($package['has_content']) {
                $problems[] = 'Two files both define content; import one at a time.';
            }

            $package['has_content']  = true;
            $package['content']      = is_array($document['content']) ? $document['content'] : [];
            $package['taxonomies']   = is_array($document['taxonomies'] ?? null) ? $document['taxonomies'] : [];
            $package['menus']        = is_array($document['menus'] ?? null) ? $document['menus'] : [];
            $package['has_forms']    = array_key_exists('forms', $document);

            if ($package['has_forms'] && !is_array($document['forms'])) {
                $problems[] = 'The package forms must be a list.';
                $package['forms'] = [];
            } else {
                $package['forms'] = $package['has_forms'] ? $document['forms'] : [];
            }
        }

        if (isset($document['settings'])) {
            if ($package['has_settings']) {
                $problems[] = 'Two files both define settings; import one at a time.';
            }

            $package['has_settings'] = true;
            $package['settings']     = is_array($document['settings']) ? $document['settings'] : [];
        }
    }

    if (!$package['has_content'] && !$package['has_settings']) {
        $problems[] = 'Nothing to import.';
    }

    return ['package' => $package, 'problems' => $problems];
}


/**
 * What an import would do, and everything wrong with the package.
 *
 * Problems are fatal: they are why an import is refused rather than applied in
 * part. Warnings are reported and skipped.
 *
 * @param array<string, mixed> $package
 * @return array<string, mixed>
 */
function content_package_plan(array $package): array
{
    $theme        = theme_config();
    $contentTypes = $theme['content_types'] ?? [];

    $problems = [];
    $warnings = [];

    $refs = [];

    // ------------------------------------------------------------- content
    if ($package['has_content']) {
        foreach ($package['content'] as $index => $item) {
            if (!is_array($item)) {
                $problems[] = "Content item {$index} is not an object.";
                continue;
            }

            $type = (string) ($item['type'] ?? '');
            $path = trim((string) ($item['path'] ?? ''), '/');

            if ($type === '' || $path === '') {
                $problems[] = "Content item {$index} has no type or path.";
                continue;
            }

            if (!isset($contentTypes[$type])) {
                $problems[] = "Unknown content type '{$type}' ({$type}:{$path}).";
                continue;
            }

            $ref = $type . ':' . $path;

            if (isset($refs[$ref])) {
                $problems[] = "{$ref} appears twice.";
                continue;
            }

            $refs[$ref] = true;

            foreach (['layout' => 'layouts', 'header' => 'headers', 'footer' => 'footers'] as $key => $declared) {
                $value = trim((string) ($item[$key] ?? ''));

                if ($value !== '' && !isset($theme[$declared][$value])) {
                    $problems[] = "{$ref} uses an undeclared {$key} '{$value}'.";
                }
            }

            foreach (content_package_component_types($item['body'] ?? []) as $component) {
                if (!content_package_component_exists($component)) {
                    $problems[] = "{$ref} uses a missing component '{$component}'.";
                } elseif (!in_array($component, $contentTypes[$type]['available_components'] ?? [], true)) {
                    // Renderable, but the editor would not offer it: worth
                    // saying, not worth refusing.
                    $warnings[] = "{$ref} uses '{$component}', which {$type} does not offer in the editor.";
                }
            }
        }

        // Parents and taxonomy links have to point at something in the package.
        foreach ($package['content'] as $item) {
            if (!is_array($item)) {
                continue;
            }

            $parent = trim((string) ($item['parent'] ?? ''));

            if ($parent !== '' && !isset($refs[$parent])) {
                $problems[] = ($item['type'] ?? '') . ':' . ($item['path'] ?? '') . " has a parent '{$parent}' that is not in the package.";
            }
        }

        foreach ($package['taxonomies'] as $term) {
            if (!is_array($term)) {
                continue;
            }

            $termType = (string) ($term['type'] ?? '');

            if (taxonomy_config($termType) === null) {
                $problems[] = "Taxonomy '{$term['slug']}' has unknown type '{$termType}'.";
            }

            foreach ((array) ($term['content'] ?? []) as $ref) {
                if (!isset($refs[(string) $ref])) {
                    $problems[] = "Taxonomy '{$term['slug']}' is attached to '{$ref}', which is not in the package.";
                }
            }
        }

        if (!empty($package['has_forms'])) {
            $formSlugs = [];

            foreach ((array) ($package['forms'] ?? []) as $index => $form) {
                if (!is_array($form)) {
                    $problems[] = "Form item {$index} is not an object.";
                    continue;
                }

                $formSlug = is_string($form['slug'] ?? null) ? trim($form['slug']) : '';

                if ($formSlug === '') {
                    $problems[] = "Form item {$index} has no slug.";
                    continue;
                }

                if (isset($formSlugs[$formSlug])) {
                    $problems[] = "Form '{$formSlug}' appears twice.";
                    continue;
                }

                $formSlugs[$formSlug] = true;

                $definition = [
                    'label'                 => $form['label'] ?? '',
                    'fields'                => $form['fields'] ?? [],
                    'translations'          => $form['translations'] ?? [],
                    'notification_emails'   => $form['notification_emails'] ?? '',
                    'notifications_enabled' => $form['notifications_enabled'] ?? true,
                    'store_submission'      => $form['store_submission'] ?? true,
                    'auto_reply_enabled'    => $form['auto_reply_enabled'] ?? false,
                    'auto_reply_subject'    => $form['auto_reply_subject'] ?? '',
                    'auto_reply_body'       => $form['auto_reply_body'] ?? '',
                ];

                foreach (form_definition_problems($formSlug, $definition) as $problem) {
                    $problems[] = 'Form definition: ' . $problem . '.';
                }
            }
        }
    }

    // ------------------------------------------------------------ settings
    if ($package['has_settings']) {
        $allowed = content_package_setting_keys();

        foreach (array_keys($package['settings']) as $key) {
            if ($key !== 'homepage' && !in_array((string) $key, $allowed, true)) {
                $problems[] = "Setting '{$key}' cannot travel in a package.";
            }
        }
    }

    // Locales and translated content are checked after the base content and
    // settings above, before any write can happen.
    $problems = array_merge($problems, content_package_locale_problems($package, $contentTypes, $warnings));

    // ------------------------------------------------- homepage resolution
    $homepage = ['ref' => '', 'resolves' => false, 'note' => ''];

    if ($package['has_settings'] && isset($package['settings']['homepage'])) {
        $ref  = (string) $package['settings']['homepage'];
        $homepage['ref'] = $ref;

        if (isset($refs[$ref])) {
            $homepage['resolves'] = true;
            $homepage['note']     = 'Taken from this package.';
        } else {
            $existing = content_package_find_ref($ref);

            if ($existing !== null) {
                $homepage['resolves'] = true;
                $homepage['note']     = 'Matched against the content already on this site.';
            } else {
                $homepage['note'] = 'Not in the package and not on this site: the homepage is left as it is.';
                $warnings[]       = "The homepage '{$ref}' could not be resolved, so it was left unchanged.";
            }
        }
    }

    // Content without a homepage setting still moves the homepage: it is
    // re-matched by path afterwards, so say so (and say what happens if not).
    if ($package['has_content'] && !isset($package['settings']['homepage'])) {
        $before = content_package_ref_of((int) (load_settings()['homepage_id'] ?? 0));

        if ($before !== '') {
            $warnings[] = isset($refs[$before])
                ? "The homepage '{$before}' is in the package and will follow it."
                : "The homepage '{$before}' is not in the package, so the homepage will be unset.";
        }
    }

    $settingsChanges = [];

    if ($package['has_settings']) {
        $current = load_settings();

        foreach ($package['settings'] as $key => $value) {
            if ($key === 'homepage') {
                continue;
            }

            $from = $current[$key] ?? null;

            if ($from !== $value) {
                $settingsChanges[] = [
                    'key'  => (string) $key,
                    'from' => is_scalar($from) ? (string) $from : json_encode($from),
                    'to'   => is_scalar($value) ? (string) $value : json_encode($value),
                ];
            }
        }
    }

    return [
        'problems'     => $problems,
        'warnings'     => $warnings,
        'has_content'  => (bool) $package['has_content'],
        'has_settings' => (bool) $package['has_settings'],
        'create'       => [
            'content'    => $package['has_content'] ? count($package['content']) : 0,
            'taxonomies' => $package['has_content'] ? count($package['taxonomies']) : 0,
            'menus'      => $package['has_content'] ? count($package['menus']) : 0,
            'forms'      => $package['has_content'] && !empty($package['has_forms'])
                ? count((array) ($package['forms'] ?? []))
                : 0,
            'settings'   => count($settingsChanges),
        ],
        'delete'       => [
            'content'    => $package['has_content'] ? content_package_count('content', 'deleted_at IS NULL') : 0,
            'taxonomies' => $package['has_content'] ? content_package_count('taxonomy') : 0,
            'menus'      => $package['has_content'] ? content_package_count('menus') : 0,
            'forms'      => $package['has_content'] && !empty($package['has_forms'])
                ? content_package_count('form_definitions')
                : 0,
        ],
        'settings'     => $settingsChanges,
        'homepage'     => $homepage,
    ];
}


/**
 * Validate package locales, locale/root collisions and translated content.
 *
 * @param array<string, mixed> $package
 * @param array<string, mixed> $contentTypes
 * @param list<string> $warnings
 * @return list<string>
 */
function content_package_locale_problems(array $package, array $contentTypes, array &$warnings): array
{
    $problems = [];
    $current  = load_settings();
    $packageSettings = $package['has_settings'] && is_array($package['settings'] ?? null)
        ? $package['settings']
        : [];
    $effectiveSettings = array_merge($current, $packageSettings);
    $packageLocales    = null;

    if ($package['has_settings'] && array_key_exists('locales', $package['settings'])) {
        $rawLocales = $package['settings']['locales'];

        if (!is_array($rawLocales)) {
            $problems[] = "Setting 'locales' must be a list of locale entries.";
            $packageLocales = [];
        } else {
            $packageLocales = [];

            foreach ($rawLocales as $index => $entry) {
                if (!is_array($entry)) {
                    $problems[] = "Locale entry {$index} is not an object.";
                    continue;
                }

                $code  = is_scalar($entry['code'] ?? null) ? trim((string) $entry['code']) : '';
                $label = is_scalar($entry['label'] ?? null) ? trim((string) $entry['label']) : '';

                $packageLocales[] = ['code' => $code, 'label' => $label !== '' ? $label : $code];
            }

            foreach (locale_problems($packageLocales, $effectiveSettings) as $issue) {
                $code = (string) ($issue['code'] ?? '');

                switch ($issue['problem'] ?? '') {
                    case 'empty':
                        $problems[] = 'The locales list cannot be empty.';
                        break;
                    case 'invalid':
                        $problems[] = "Locale '{$code}' is not a valid language code.";
                        break;
                    case 'duplicate':
                        $problems[] = "Locale '{$code}' appears twice.";
                        break;
                    case 'collision':
                        $problems[] = "Locale '{$code}' collides with " . (string) ($issue['what'] ?? 'another front path') . '.';
                        break;
                    default:
                        $problems[] = "The locales setting is invalid for '{$code}'.";
                }
            }

            $newDefault = (string) ($packageLocales[0]['code'] ?? '');

            if ($newDefault !== '' && $newDefault !== default_locale() && !$package['has_content']) {
                $hasTranslations = (int) db()->query('SELECT COUNT(*) FROM content_translations')->fetchColumn() > 0
                    || (int) db()->query('SELECT COUNT(*) FROM taxonomy_translations')->fetchColumn() > 0
                    || menus_have_label_translations();

                if ($hasTranslations) {
                    $problems[] = 'The default locale cannot change while translations exist; import content with the settings or remove the translations first.';
                }
            }

            if ($newDefault !== '' && $newDefault !== default_locale() && (
                !empty($current['localized_site_settings'])
                || !empty($current['localized_default_og_images'])
                || !empty($packageSettings['localized_site_settings'])
            )) {
                $problems[] = 'The default locale cannot change while localized site settings exist; remove them first.';
            }

            if ($newDefault !== '' && $newDefault !== default_locale() && (
                !empty($current['localized_content_prefixes'])
                || !empty($packageSettings['localized_content_prefixes'])
            )) {
                $problems[] = 'The default locale cannot change while localized content-type URL prefixes exist; remove them first.';
            }

            if ($newDefault !== '' && $newDefault !== default_locale()
                && (int) db()->query('SELECT COUNT(*) FROM media_translations')->fetchColumn() > 0
            ) {
                $problems[] = 'The default locale cannot change while media translations exist; remove them first.';
            }
        }
    }

    $effectiveLocales = ($packageLocales !== null && $packageLocales !== [])
        ? $packageLocales
        : locale_setting_entries($effectiveSettings);
    $effectiveDefault = (string) ($effectiveLocales[0]['code'] ?? default_locale());
    // A non-default locale is a first URL segment. A root-level content slug
    // that matches it would make one of the two URLs unreachable.
    if ($package['has_content']) {
        $roots = [];

        foreach ($package['content'] as $item) {
            if (!is_array($item)) {
                continue;
            }

            $type = (string) ($item['type'] ?? '');
            $path = trim((string) ($item['path'] ?? ''), '/');

            if ($type === '' || $path === '' || !isset($contentTypes[$type])
                || trim((string) ($item['parent'] ?? '')) !== ''
            ) {
                continue;
            }

            $prefix = content_prefix_default_for_settings($type, $effectiveSettings);

            if ($prefix !== '') {
                continue;
            }

            $segments = array_values(array_filter(explode('/', $path), 'strlen'));
            $slug     = (string) end($segments);

            if ($slug !== '') {
                $roots[] = ['ref' => $type . ':' . $path, 'slug' => $slug];
            }
        }

        foreach (array_slice($effectiveLocales, 1) as $locale) {
            $code = (string) ($locale['code'] ?? '');

            if ($code === '') {
                continue;
            }

            foreach ($roots as $root) {
                if (strcasecmp($root['slug'], $code) === 0) {
                    $problems[] = "Locale '{$code}' collides with the root content '{$root['ref']}'.";
                    break;
                }
            }
        }
    } else {
        foreach (array_slice($effectiveLocales, 1) as $locale) {
            $code = (string) ($locale['code'] ?? '');

            if ($code === '') {
                continue;
            }

            $row = content_locale_root_collision($code, $effectiveSettings);

            if ($row !== null) {
                $problems[] = "Locale '{$code}' collides with the root content '{$row['type']}:{$row['slug']}'.";
            }
        }
    }

    if ($package['has_content']) {
        $problems = array_merge(
            $problems,
            content_package_translation_problems($package['content'], $contentTypes, $effectiveDefault, $warnings)
        );
        $problems = array_merge(
            $problems,
            content_package_taxonomy_translation_problems($package['taxonomies'], $effectiveDefault)
        );
        $problems = array_merge(
            $problems,
            content_package_menu_label_problems($package['menus'], $effectiveDefault)
        );
    }

    if ($package['has_settings']) {
        $problems = array_merge(
            $problems,
            content_package_taxonomy_prefix_problems(
                $packageSettings['taxonomy_prefixes'] ?? null,
                array_key_exists('taxonomy_prefixes', $packageSettings),
                $effectiveSettings
            )
        );
        $problems = array_merge(
            $problems,
            content_package_localized_content_prefix_problems(
                $packageSettings['localized_content_prefixes'] ?? null,
                array_key_exists('localized_content_prefixes', $packageSettings),
                $effectiveDefault
            )
        );
        foreach (content_prefix_problems($effectiveSettings) as $problem) {
            $problems[] = ucfirst($problem) . '.';
        }
        $problems = array_merge(
            $problems,
            content_package_localized_site_setting_problems(
                $packageSettings['localized_site_settings'] ?? null,
                array_key_exists('localized_site_settings', $packageSettings),
                $effectiveDefault
            )
        );
    }

    return $problems;
}

/**
 * Validate the translations nested in package content items.
 *
 * @param list<mixed> $content
 * @param array<string, mixed> $contentTypes
 * @param list<string> $warnings
 * @return list<string>
 */
function content_package_translation_problems(array $content, array $contentTypes, string $defaultLocale, array &$warnings): array
{
    $problems = [];
    $items    = [];
    $translatedLocales = [];

    foreach ($content as $item) {
        if (!is_array($item)) {
            continue;
        }

        $type = (string) ($item['type'] ?? '');
        $path = trim((string) ($item['path'] ?? ''), '/');

        if ($type === '' || $path === '' || !isset($contentTypes[$type])) {
            continue;
        }

        $ref      = $type . ':' . $path;
        $segments = array_values(array_filter(explode('/', $path), 'strlen'));
        $baseSlug = (string) end($segments);

        if ($baseSlug === '') {
            continue;
        }

        $parent       = trim((string) ($item['parent'] ?? ''));
        $translations = $item['translations'] ?? [];

        if (!is_array($translations)) {
            $problems[] = "{$ref} translations must be an object keyed by locale.";
            $translations = [];
        }

        $validTranslations = [];

        foreach ($translations as $localeKey => $translation) {
            $locale = trim((string) $localeKey);

            if (!validate_language_code($locale)) {
                $problems[] = "{$ref} has a translation with an invalid locale '{$locale}'.";
                continue;
            }

            if ($locale === $defaultLocale) {
                $problems[] = "{$ref} cannot store a translation for the default locale '{$locale}'.";
                continue;
            }

            if (!is_array($translation)) {
                $problems[] = "{$ref} translation '{$locale}' is not an object.";
                continue;
            }

            $title = is_string($translation['title'] ?? null) ? trim($translation['title']) : '';

            if ($title === '') {
                $problems[] = "{$ref} translation '{$locale}' has no title.";
            }

            $slug = is_string($translation['slug'] ?? null) ? trim($translation['slug']) : '';

            if ($slug === '') {
                $problems[] = "{$ref} translation '{$locale}' has no slug.";
            } elseif (!validate_slug($slug)) {
                $problems[] = "{$ref} translation '{$locale}' has an invalid slug '{$slug}'.";
            }

            $meta = $translation['meta'] ?? [];

            if (!is_array($meta)) {
                $problems[] = "{$ref} translation '{$locale}' meta must be an object.";
                $meta = [];
            }

            $body = $translation['body'] ?? [];

            if (!is_array($body)) {
                $problems[] = "{$ref} translation '{$locale}' body must be a list.";
                $body = [];
            }

            foreach (content_package_component_types($body) as $component) {
                if (!content_package_component_exists($component)) {
                    $problems[] = "{$ref} translation '{$locale}' uses a missing component '{$component}'.";
                } elseif (!in_array($component, $contentTypes[$type]['available_components'] ?? [], true)) {
                    $warnings[] = "{$ref} translation '{$locale}' uses '{$component}', which {$type} does not offer in the editor.";
                }
            }

            if ($slug !== '' && validate_slug($slug)) {
                $validTranslations[$locale] = $slug;
                $translatedLocales[$locale] = true;
            }
        }

        $items[$ref] = [
            'type'         => $type,
            'parent'       => $parent,
            'slug'         => $baseSlug,
            'translations' => $validTranslations,
        ];
    }

    // In a locale an untranslated item still owns its base slug, so compare the
    // effective slug for every item, not only the translated rows.
    foreach (array_keys($translatedLocales) as $locale) {
        $seen = [];

        foreach ($items as $ref => $info) {
            $slug = $info['translations'][$locale] ?? $info['slug'];
            $key  = $info['type'] . '|' . $info['parent'] . '|' . $slug;

            if (isset($seen[$key])) {
                $problems[] = "Content '{$ref}' and '{$seen[$key]}' both use the effective slug '{$slug}' in locale '{$locale}'.";
            } else {
                $seen[$key] = $ref;
            }
        }
    }

    return $problems;
}

/**
 * Validate the translations nested in package taxonomy terms.
 *
 * @param list<mixed> $taxonomies
 * @return list<string>
 */
function content_package_taxonomy_translation_problems(array $taxonomies, string $defaultLocale): array
{
    $problems = [];
    $items    = [];
    $translatedLocales = [];

    foreach ($taxonomies as $index => $term) {
        if (!is_array($term)) {
            continue;
        }

        $type = (string) ($term['type'] ?? '');
        $base = trim((string) ($term['slug'] ?? ''));

        if ($type === '' || $base === '' || taxonomy_config($type) === null) {
            continue;
        }

        $ref          = $type . ':' . $base;
        $translations = $term['translations'] ?? [];

        if (!is_array($translations)) {
            $problems[] = "Taxonomy '{$ref}' translations must be an object keyed by locale.";
            $translations = [];
        }

        $valid = [];

        foreach ($translations as $localeKey => $translation) {
            $locale = trim((string) $localeKey);

            if (!validate_language_code($locale)) {
                $problems[] = "Taxonomy '{$ref}' has a translation with an invalid locale '{$locale}'.";
                continue;
            }

            if ($locale === $defaultLocale) {
                $problems[] = "Taxonomy '{$ref}' cannot store a translation for the default locale '{$locale}'.";
                continue;
            }

            if (!is_array($translation)) {
                $problems[] = "Taxonomy '{$ref}' translation '{$locale}' is not an object.";
                continue;
            }

            $name = is_string($translation['name'] ?? null) ? trim($translation['name']) : '';

            if ($name === '') {
                $problems[] = "Taxonomy '{$ref}' translation '{$locale}' has no name.";
            }

            $slug = is_string($translation['slug'] ?? null) ? trim($translation['slug']) : '';

            if ($slug === '') {
                $problems[] = "Taxonomy '{$ref}' translation '{$locale}' has no slug.";
            } elseif (!validate_slug($slug)) {
                $problems[] = "Taxonomy '{$ref}' translation '{$locale}' has an invalid slug '{$slug}'.";
            }

            $description = $translation['description'] ?? '';

            if ($description !== null && !is_scalar($description)) {
                $problems[] = "Taxonomy '{$ref}' translation '{$locale}' description must be text.";
            }

            if ($slug !== '' && validate_slug($slug)) {
                $valid[$locale] = $slug;
                $translatedLocales[$locale] = true;
            }
        }

        $items[$ref] = [
            'type'         => $type,
            'slug'         => $base,
            'translations' => $valid,
        ];
    }

    foreach (array_keys($translatedLocales) as $locale) {
        $seen = [];

        foreach ($items as $ref => $info) {
            $slug = $info['translations'][$locale] ?? $info['slug'];
            $key  = $info['type'] . '|' . $slug;

            if (isset($seen[$key])) {
                $problems[] = "Taxonomy terms '{$ref}' and '{$seen[$key]}' both use the effective slug '{$slug}' in locale '{$locale}'.";
            } else {
                $seen[$key] = $ref;
            }
        }
    }

    return $problems;
}

/**
 * Validate menu item labels carried by a content package.
 *
 * @param list<mixed> $menus
 * @return list<string>
 */
function content_package_menu_label_problems(array $menus, string $defaultLocale): array
{
    $problems = [];

    $walk = static function (array $items, string $menuRef) use (&$walk, &$problems, $defaultLocale): void {
        foreach ($items as $index => $item) {
            if (!is_array($item)) {
                continue;
            }

            if (array_key_exists('labels', $item)) {
                $labels = $item['labels'];

                if (!is_array($labels)) {
                    $problems[] = "Menu '{$menuRef}' item {$index} labels must be an object keyed by locale.";
                } else {
                    foreach ($labels as $localeKey => $label) {
                        $locale = trim((string) $localeKey);

                        if (!validate_language_code($locale)) {
                            $problems[] = "Menu '{$menuRef}' item {$index} has a label with an invalid locale '{$locale}'.";
                            continue;
                        }

                        if ($locale === $defaultLocale) {
                            $problems[] = "Menu '{$menuRef}' item {$index} cannot store a label for the default locale '{$locale}'.";
                            continue;
                        }

                        if (!is_scalar($label) || trim((string) $label) === '') {
                            $problems[] = "Menu '{$menuRef}' item {$index} has an empty or invalid '{$locale}' label.";
                        }
                    }
                }
            }

            $walk(is_array($item['children'] ?? null) ? $item['children'] : [], $menuRef);
        }
    };

    foreach ($menus as $index => $menu) {
        if (!is_array($menu)) {
            continue;
        }

        $menuRef = trim((string) ($menu['slug'] ?? ''));
        $menuRef = $menuRef !== '' ? $menuRef : (string) $index;
        $walk(is_array($menu['items'] ?? null) ? $menu['items'] : [], $menuRef);
    }

    return $problems;
}

/**
 * Validate the taxonomy prefix settings a package would write.
 *
 * @return list<string>
 */
function content_package_taxonomy_prefix_problems(mixed $prefixes, bool $present, array $settings): array
{
    $problems = [];

    if ($present) {
        if (!is_array($prefixes)) {
            $problems[] = "Setting 'taxonomy_prefixes' must be an object keyed by taxonomy.";
        } else {
            foreach ($prefixes as $taxonomyName => $localePrefixes) {
                $taxonomyName = (string) $taxonomyName;

                if (taxonomy_config($taxonomyName) === null) {
                    $problems[] = "Setting 'taxonomy_prefixes' names unknown taxonomy '{$taxonomyName}'.";
                    continue;
                }

                if (!is_array($localePrefixes)) {
                    $problems[] = "Setting 'taxonomy_prefixes' for '{$taxonomyName}' must be keyed by locale.";
                    continue;
                }

                foreach ($localePrefixes as $localeCode => $prefix) {
                    $localeCode = (string) $localeCode;

                    if (!validate_language_code($localeCode)) {
                        $problems[] = "Setting 'taxonomy_prefixes' for '{$taxonomyName}' has an invalid locale '{$localeCode}'.";
                        continue;
                    }

                    if (!is_string($prefix) || !taxonomy_prefix_valid($prefix)) {
                        $problems[] = "Setting 'taxonomy_prefixes' for '{$taxonomyName}' has an invalid '{$localeCode}' prefix.";
                    }
                }
            }
        }
    }

    foreach (taxonomy_prefix_problems($settings) as $problem) {
        $problems[] = ucfirst($problem) . '.';
    }

    return array_values(array_unique($problems));
}

/**
 * Validate the per-locale content-type prefix settings a package would write.
 *
 * @return list<string>
 */
function content_package_localized_content_prefix_problems(mixed $prefixes, bool $present, string $defaultLocale): array
{
    $problems = [];

    if (!$present) {
        return [];
    }

    if (!is_array($prefixes)) {
        return ["Setting 'localized_content_prefixes' must be an object keyed by content type."];
    }

    $contentTypes = theme_config()['content_types'] ?? [];

    foreach ($prefixes as $type => $localePrefixes) {
        $type = (string) $type;

        if (!isset($contentTypes[$type])) {
            $problems[] = "Setting 'localized_content_prefixes' names unknown content type '{$type}'.";
            continue;
        }

        if (!is_array($localePrefixes)) {
            $problems[] = "Setting 'localized_content_prefixes' for '{$type}' must be keyed by locale.";
            continue;
        }

        foreach ($localePrefixes as $localeCode => $prefix) {
            $localeCode = (string) $localeCode;

            if (!validate_language_code($localeCode)) {
                $problems[] = "Setting 'localized_content_prefixes' for '{$type}' has an invalid locale '{$localeCode}'.";
                continue;
            }

            if ($localeCode === $defaultLocale) {
                $problems[] = "Setting 'localized_content_prefixes' for '{$type}' cannot store the default locale '{$localeCode}'.";
                continue;
            }

            if (!is_string($prefix) || !validate_url_prefix($prefix)) {
                $problems[] = "Setting 'localized_content_prefixes' for '{$type}' has an invalid '{$localeCode}' prefix.";
            }
        }
    }

    return $problems;
}

/**
 * Validate the per-locale site text settings a package would write.
 *
 * Media references stay local, like the shared logo, favicon and default
 * social image, so only the text overrides travel.
 *
 * @return list<string>
 */
function content_package_localized_site_setting_problems(mixed $localized, bool $present, string $defaultLocale): array
{
    $problems = [];

    if (!$present) {
        return [];
    }

    if (!is_array($localized)) {
        return ["Setting 'localized_site_settings' must be an object keyed by locale."];
    }

    $allowed = localized_site_text_setting_keys();

    foreach ($localized as $localeCode => $values) {
        $localeCode = trim((string) $localeCode);

        if (!validate_language_code($localeCode)) {
            $problems[] = "Setting 'localized_site_settings' has an invalid locale '{$localeCode}'.";
            continue;
        }

        if ($localeCode === $defaultLocale) {
            $problems[] = "Setting 'localized_site_settings' cannot store values for the default locale '{$localeCode}'.";
            continue;
        }

        if (!is_array($values)) {
            $problems[] = "Setting 'localized_site_settings' for '{$localeCode}' must be an object.";
            continue;
        }

        foreach ($values as $field => $value) {
            $field = (string) $field;

            if (!in_array($field, $allowed, true)) {
                $problems[] = "Setting 'localized_site_settings' for '{$localeCode}' cannot carry '{$field}'.";
                continue;
            }

            if (!is_scalar($value) || trim((string) $value) === '') {
                $problems[] = "Setting 'localized_site_settings' for '{$localeCode}' has an empty or invalid '{$field}' value.";
            }
        }
    }

    return $problems;
}

/**
 * Every component type named in a component tree.
 *
 * @param mixed $components
 * @return list<string>
 */
function content_package_component_types(mixed $components): array
{
    $types = [];

    foreach ((array) $components as $component) {
        if (!is_array($component)) {
            continue;
        }

        $type = (string) ($component['type'] ?? '');

        if ($type !== '') {
            $types[] = $type;
        }

        $types = array_merge($types, content_package_component_types($component['children'] ?? []));
    }

    return array_values(array_unique($types));
}


/**
 * Does this theme (or core) have that component file?
 */
function content_package_component_exists(string $name): bool
{
    return is_file(theme("components/{$name}.php")) || is_file(CORE_PATH . "/components/{$name}.php");
}


/**
 * What a content id points at, as a "<type>:<path>" reference, or ''.
 */
function content_package_ref_of(int $id): string
{
    if ($id <= 0) {
        return '';
    }

    $exported = content_package_rows();

    foreach ($exported['rows'] as $row) {
        if ($row['id'] === $id) {
            return $row['type'] . ':' . $exported['paths'][$id];
        }
    }

    return '';
}


/**
 * Find existing content by "<type>:<path>", or null.
 *
 * @return array<string, mixed>|null
 */
function content_package_find_ref(string $ref): ?array
{
    $parts = explode(':', $ref, 2);

    if (count($parts) !== 2) {
        return null;
    }

    $exported = content_package_rows();

    foreach ($exported['rows'] as $row) {
        if ($row['type'] === $parts[0] && $exported['paths'][$row['id']] === trim($parts[1], '/')) {
            return $row;
        }
    }

    return null;
}


/**
 * Row count for one table, optionally filtered.
 */
function content_package_count(string $table, string $where = ''): int
{
    $sql = "SELECT COUNT(*) FROM {$table}" . ($where !== '' ? " WHERE {$where}" : '');

    return (int) db()->query($sql)->fetchColumn();
}


/**
 * Apply a validated package.
 *
 * Content, taxonomies, menus and forms move as one unit: a menu whose pages are
 * gone is worse than no menu. Settings move separately, so a content-only
 * import leaves the site's configuration alone.
 *
 * @param array<string, mixed> $package
 * @param array<string, mixed> $options 'sitemap' => false to skip writing it (a fresh install has no origin yet)
 * @return array{content: int, taxonomies: int, links: int, menus: int, forms: int, translations: int, settings: int, homepage: string, warnings: list<string>}
 */
function content_package_import(array $package, array $options = []): array
{
    $pdo     = db();
    $now     = time();
    $summary = ['content' => 0, 'taxonomies' => 0, 'links' => 0, 'menus' => 0, 'forms' => 0, 'translations' => 0, 'settings' => 0, 'homepage' => '', 'warnings' => []];

    // Replacing content replaces every id, so where the homepage points is
    // remembered as a reference before the rows go.
    $homepageBefore = '';

    if ($package['has_content'] && !isset($package['settings']['homepage'])) {
        $homepageBefore = content_package_ref_of((int) (load_settings()['homepage_id'] ?? 0));
    }

    $pdo->beginTransaction();

    try {
        if ($package['has_content']) {
            // Replace, not merge: a package is a site's content, and half of
            // two sites is nobody's site. Versions and relationships go with
            // it, or they would point at rows that no longer exist.
            $pdo->exec("DELETE FROM content_versions");
            $pdo->exec("DELETE FROM taxonomy_term_relationships");
            $pdo->exec("DELETE FROM content_translations");
            $pdo->exec("DELETE FROM content");
            $pdo->exec("DELETE FROM taxonomy_translations");
            $pdo->exec("DELETE FROM taxonomy");
            $pdo->exec("DELETE FROM menus");

            if (!empty($package['has_forms'])) {
                // Submissions are kept: a removed form's messages are still a
                // record of what visitors sent.
                $pdo->exec("DELETE FROM form_definitions");
            }

            $ids = [];

            $insert = $pdo->prepare("
                INSERT INTO content (type, slug, parent_id, title, status, layout, header, footer, meta, body,
                                     published_at, scheduled_at, created_at, updated_at)
                VALUES (:type, :slug, NULL, :title, :status, :layout, :header, :footer, :meta, :body,
                        :published_at, :scheduled_at, :created_at, :updated_at)
            ");
            $insertTranslation = $pdo->prepare("
                INSERT INTO content_translations
                    (content_id, locale, title, slug, meta, body, search_text, created_at, updated_at)
                VALUES
                    (:content_id, :locale, :title, :slug, :meta, :body, NULL, :created_at, :updated_at)
            ");

            foreach ($package['content'] as $item) {
                $path  = trim((string) $item['path'], '/');
                $parts = explode('/', $path);
                $slug  = (string) end($parts);
                $layout = trim((string) ($item['layout'] ?? ''));
                $header = trim((string) ($item['header'] ?? ''));
                $footer = trim((string) ($item['footer'] ?? ''));

                $insert->execute([
                    'type'         => (string) $item['type'],
                    'slug'         => $slug,
                    'title'        => (string) ($item['title'] ?? $slug),
                    'status'       => (string) ($item['status'] ?? 'draft'),
                    'layout'       => $layout !== '' ? $layout : null,
                    'header'       => $header !== '' ? $header : null,
                    'footer'       => $footer !== '' ? $footer : null,
                    'meta'         => json_encode($item['meta'] ?? [], JSON_UNESCAPED_SLASHES),
                    'body'         => json_encode($item['body'] ?? [], JSON_UNESCAPED_SLASHES),
                    'published_at' => isset($item['published_at']) ? (int) $item['published_at'] : null,
                    'scheduled_at' => isset($item['scheduled_at']) ? (int) $item['scheduled_at'] : null,
                    'created_at'   => isset($item['created_at']) ? (int) $item['created_at'] : $now,
                    'updated_at'   => isset($item['updated_at']) ? (int) $item['updated_at'] : $now,
                ]);

                $contentId = (int) $pdo->lastInsertId();
                $ids[(string) $item['type'] . ':' . $path] = $contentId;
                $summary['content']++;

                $translations = is_array($item['translations'] ?? null) ? $item['translations'] : [];

                foreach ($translations as $locale => $translation) {
                    if (!is_array($translation)) {
                        continue;
                    }

                    $insertTranslation->execute([
                        'content_id' => $contentId,
                        'locale'     => (string) $locale,
                        'title'      => (string) ($translation['title'] ?? ''),
                        'slug'       => (string) ($translation['slug'] ?? ''),
                        'meta'       => json_encode(is_array($translation['meta'] ?? null) ? $translation['meta'] : [], JSON_UNESCAPED_SLASHES),
                        'body'       => json_encode(is_array($translation['body'] ?? null) ? $translation['body'] : [], JSON_UNESCAPED_SLASHES),
                        'created_at' => isset($translation['created_at']) ? (int) $translation['created_at'] : $now,
                        'updated_at' => isset($translation['updated_at']) ? (int) $translation['updated_at'] : $now,
                    ]);

                    $summary['translations']++;
                }
            }

            // Parents second: every row exists by now.
            $setParent = $pdo->prepare("UPDATE content SET parent_id = :parent WHERE id = :id");

            foreach ($package['content'] as $item) {
                $parent = trim((string) ($item['parent'] ?? ''));

                if ($parent === '') {
                    continue;
                }

                $ref = (string) $item['type'] . ':' . trim((string) $item['path'], '/');

                if (isset($ids[$parent], $ids[$ref])) {
                    $setParent->execute(['parent' => $ids[$parent], 'id' => $ids[$ref]]);
                }
            }

            // Taxonomy terms, then the links between them and the content.
            $termIds = [];

            // content_type is written empty: terms are shared across content
            // types, so the column is a retired vestige.
            $insertTerm = $pdo->prepare("
                INSERT INTO taxonomy (taxonomy_type, content_type, name, slug, description, created_at, updated_at)
                VALUES (:taxonomy_type, '', :name, :slug, :description, :now, :now)
            ");

            foreach ($package['taxonomies'] as $term) {
                $insertTerm->execute([
                    'taxonomy_type' => (string) $term['type'],
                    'name'          => (string) ($term['name'] ?? $term['slug']),
                    'slug'          => (string) $term['slug'],
                    'description'   => (string) ($term['description'] ?? ''),
                    'now'           => $now,
                ]);

                $termIds[(string) $term['type'] . ':' . (string) $term['slug']] = (int) $pdo->lastInsertId();
                $summary['taxonomies']++;
            }

            $insertLink = $pdo->prepare("
                INSERT OR IGNORE INTO taxonomy_term_relationships (content_type, content_id, taxonomy_id)
                VALUES (:content_type, :content_id, :taxonomy_id)
            ");

            $insertTaxonomyTranslation = $pdo->prepare("
                INSERT INTO taxonomy_translations
                    (taxonomy_id, locale, name, slug, description, created_at, updated_at)
                VALUES
                    (:taxonomy_id, :locale, :name, :slug, :description, :created_at, :updated_at)
            ");

            foreach ($package['taxonomies'] as $term) {
                $termKey = (string) $term['type'] . ':' . (string) $term['slug'];
                $taxonomyId = $termIds[$termKey] ?? null;

                if ($taxonomyId === null || !is_array($term['translations'] ?? null)) {
                    continue;
                }

                foreach ($term['translations'] as $localeCode => $translation) {
                    if (!is_array($translation)) {
                        continue;
                    }

                    $insertTaxonomyTranslation->execute([
                        'taxonomy_id' => $taxonomyId,
                        'locale'      => (string) $localeCode,
                        'name'        => (string) ($translation['name'] ?? ''),
                        'slug'        => (string) ($translation['slug'] ?? ''),
                        'description' => (string) ($translation['description'] ?? ''),
                        'created_at'  => (int) ($translation['created_at'] ?? $now),
                        'updated_at'  => (int) ($translation['updated_at'] ?? $now),
                    ]);
                }
            }

            foreach ($package['taxonomies'] as $term) {
                $termKey = (string) $term['type'] . ':' . (string) $term['slug'];

                foreach ((array) ($term['content'] ?? []) as $ref) {
                    if (!isset($termIds[$termKey], $ids[(string) $ref])) {
                        continue;
                    }

                    // The relationship records the linked item's own type.
                    $itemType = explode(':', (string) $ref, 2)[0] ?? '';

                    $insertLink->execute([
                        'content_type' => $itemType,
                        'content_id'   => $ids[(string) $ref],
                        'taxonomy_id'  => $termIds[$termKey],
                    ]);
                    $summary['links']++;
                }
            }

            $insertMenu = $pdo->prepare("
                INSERT INTO menus (label, slug, items, updated_at) VALUES (:label, :slug, :items, :now)
            ");

            foreach ($package['menus'] as $menu) {
                $items = is_array($menu['items'] ?? null) ? $menu['items'] : [];

                $insertMenu->execute([
                    'label' => (string) $menu['label'],
                    'slug'  => (string) $menu['slug'],
                    // Content is in place by now, so menu links can point at this
                    // install's rows instead of the package's slugs alone.
                    'items' => json_encode(menu_items_attach_ids($items), JSON_UNESCAPED_SLASHES),
                    'now'   => $now,
                ]);
                $summary['menus']++;
            }

            if (!empty($package['has_forms'])) {
                $insertForm = $pdo->prepare("
                    INSERT INTO form_definitions
                        (slug, label, fields, translations, notification_emails, notifications_enabled, store_submission,
                         auto_reply_enabled, auto_reply_subject, auto_reply_body, created_at, updated_at)
                    VALUES
                        (:slug, :label, :fields, :translations, :notification_emails, :notifications_enabled, :store_submission,
                         :auto_reply_enabled, :auto_reply_subject, :auto_reply_body, :created_at, :updated_at)
                ");

                foreach ((array) ($package['forms'] ?? []) as $form) {
                    $fields = is_array($form['fields'] ?? null) ? $form['fields'] : [];
                    $translations = is_array($form['translations'] ?? null) ? $form['translations'] : [];
                    $notification = $form['notification_emails'] ?? null;

                    $insertForm->execute([
                        'slug'                  => (string) $form['slug'],
                        'label'                 => (string) $form['label'],
                        'fields'                => json_encode($fields, JSON_UNESCAPED_SLASHES),
                        'translations'          => json_encode($translations, JSON_UNESCAPED_SLASHES),
                        'notification_emails'   => is_string($notification) ? $notification : null,
                        'notifications_enabled' => ($form['notifications_enabled'] ?? true) ? 1 : 0,
                        'store_submission'      => !empty($form['store_submission']) ? 1 : 0,
                        'auto_reply_enabled'    => !empty($form['auto_reply_enabled']) ? 1 : 0,
                        'auto_reply_subject'    => (string) ($form['auto_reply_subject'] ?? ''),
                        'auto_reply_body'       => (string) ($form['auto_reply_body'] ?? ''),
                        'created_at'            => isset($form['created_at']) ? (int) $form['created_at'] : $now,
                        'updated_at'            => isset($form['updated_at']) ? (int) $form['updated_at'] : $now,
                    ]);
                    $summary['forms']++;
                }
            }
        }

        // The homepage the site already had, re-matched by path: importing the
        // same content back must not leave '/' serving the 404 page.
        if ($homepageBefore !== '') {
            if (isset($ids[$homepageBefore])) {
                save_settings(['homepage_id' => $ids[$homepageBefore]]);
                $summary['homepage'] = $homepageBefore;
            } else {
                // Nothing here matches it any more, so the setting is cleared
                // rather than left pointing at a row that is gone.
                $pdo->prepare("DELETE FROM settings WHERE `key` = 'homepage_id'")->execute();
                settings_cache_clear();
                $summary['warnings'][] = "The homepage '{$homepageBefore}' is not in this package, so the homepage is unset. Choose one in Settings.";
            }
        }

        if ($package['has_settings']) {
            $values = [];

            foreach ($package['settings'] as $key => $value) {
                if ($key === 'homepage') {
                    continue;
                }

                $values[(string) $key] = $value;
            }

            if (array_key_exists('locales', $values)) {
                $locales = locale_setting_entries(['locales' => $values['locales']]);

                if ($locales !== []) {
                    $values['locales'] = $locales;
                    $values['site_language'] = (string) ($locales[0]['code'] ?? '');
                }
            }

            // The homepage is an id again by the time it is stored; resolve the
            // package's reference against what now exists.
            if (isset($package['settings']['homepage'])) {
                $ref   = (string) $package['settings']['homepage'];
                $found = $package['has_content'] && isset($ids[$ref]) ? $ids[$ref] : null;
                $row   = $found === null ? content_package_find_ref($ref) : null;

                if ($found === null && $row !== null) {
                    $found = (int) $row['id'];
                }

                if ($found !== null) {
                    $values['homepage_id'] = $found;
                    $summary['homepage']   = $ref;
                }
            }

            if ($values) {
                save_settings($values);
                $summary['settings'] = count($values);
            }
        }

        $pdo->commit();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        throw $exception;
    }

    search_reindex_all();
    invalidate_cache();

    if (($options['sitemap'] ?? true) !== false) {
        save_sitemap();
    }

    return $summary;
}


/*
|--------------------------------------------------------------------------
| Uploaded package files
|--------------------------------------------------------------------------
|
| An import is two steps — preview, then apply — and the file has to survive
| between them, so an upload is stashed under storage/imports/<token>/ for an
| hour. The theme's own demo files need none of this; they are read twice.
|
| The token is the only thing the browser sends back, so it is matched against
| a strict pattern before it is used as a path.
|--------------------------------------------------------------------------
*/

/**
 * One entry per uploaded file, from $_FILES['files'].
 *
 * @param array<string, mixed> $files
 * @return list<array{name: string, tmp_name: string, error: int, size: int}>
 */
function content_package_uploads(array $files): array
{
    if (!isset($files['name'])) {
        return [];
    }

    $names = is_array($files['name']) ? array_keys($files['name']) : [0];
    $out   = [];

    foreach ($names as $index) {
        $out[] = [
            'name'     => (string) (is_array($files['name']) ? $files['name'][$index] : $files['name']),
            'tmp_name' => (string) (is_array($files['tmp_name'] ?? null) ? ($files['tmp_name'][$index] ?? '') : ($files['tmp_name'] ?? '')),
            'error'    => (int) (is_array($files['error'] ?? null) ? ($files['error'][$index] ?? UPLOAD_ERR_NO_FILE) : ($files['error'] ?? UPLOAD_ERR_NO_FILE)),
            'size'     => (int) (is_array($files['size'] ?? null) ? ($files['size'][$index] ?? 0) : ($files['size'] ?? 0)),
        ];
    }

    return $out;
}


/**
 * Were any files actually chosen?
 *
 * @param list<array{error: int}> $uploads
 */
function content_package_uploads_present(array $uploads): bool
{
    foreach ($uploads as $file) {
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            return true;
        }
    }

    return false;
}


/**
 * Store uploaded package files for the apply step.
 *
 * @param list<array{name: string, tmp_name: string, error: int, size: int}> $uploads
 * @return array{token: string, count: int, errors: list<string>}
 */
function content_package_stash_store(array $uploads): array
{
    $token   = bin2hex(random_bytes(12));
    $root    = STORAGE_PATH . '/imports';
    $dir     = $root . '/' . $token;
    $errors  = [];
    $stored  = 0;

    foreach ($uploads as $index => $file) {
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            continue;
        }

        if ($file['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) {
            $errors[] = $file['name'] . ': the upload failed.';
            continue;
        }

        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            $errors[] = 'The upload could not be stored.';
            break;
        }

        if (!move_uploaded_file($file['tmp_name'], $dir . '/' . $index . '.json')) {
            $errors[] = $file['name'] . ': the upload could not be stored.';
            continue;
        }

        $stored++;
    }

    if ($stored === 0) {
        @rmdir($dir);
        $token = '';
    }

    return ['token' => $token, 'count' => $stored, 'errors' => $errors];
}


/**
 * Read stashed documents back.
 *
 * @return array{documents: list<array<string, mixed>>, errors: list<string>}
 */
function content_package_stash_read(string $token): array
{
    if (!preg_match('/^[a-f0-9]{24}$/', $token)) {
        return ['documents' => [], 'errors' => ['That import could not be found.']];
    }

    $dir = STORAGE_PATH . '/imports/' . $token;

    if (!is_dir($dir)) {
        return ['documents' => [], 'errors' => ['That import has expired. Upload the files again.']];
    }

    $documents = [];
    $errors    = [];

    foreach (glob($dir . '/*.json') ?: [] as $file) {
        $parsed = content_package_parse((string) file_get_contents($file));

        if ($parsed['document'] === null) {
            $errors[] = basename($file) . ': ' . $parsed['error'];
            continue;
        }

        $documents[] = $parsed['document'];
    }

    return ['documents' => $documents, 'errors' => $errors];
}


/**
 * Throw a stash away.
 */
function content_package_stash_forget(string $token): void
{
    if (!preg_match('/^[a-f0-9]{24}$/', $token)) {
        return;
    }

    foreach (glob(STORAGE_PATH . '/imports/' . $token . '/*') ?: [] as $file) {
        @unlink($file);
    }

    @rmdir(STORAGE_PATH . '/imports/' . $token);
}


/**
 * Drop stashes nobody came back to.
 */
function content_package_stash_prune(int $olderThan = 3600): void
{
    foreach (glob(STORAGE_PATH . '/imports/*', GLOB_ONLYDIR) ?: [] as $dir) {
        if (filemtime($dir) >= time() - $olderThan) {
            continue;
        }

        foreach (glob($dir . '/*') ?: [] as $file) {
            @unlink($file);
        }

        @rmdir($dir);
    }
}
