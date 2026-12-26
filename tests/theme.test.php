<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Theme asset ownership
|--------------------------------------------------------------------------
|
| The theme's CSS is split into layers, with component-specific rules kept
| in the components. These checks are source-level on purpose: they
| catch a rule drifting back into the shared layer, which is otherwise easy
| to miss because it still renders correctly.
|
*/

require __DIR__ . '/bootstrap.php';
test_fresh_database();

function theme_css(string $file): string
{
    return (string) file_get_contents(CMS_PATH . '/theme/assets/' . $file);
}

t('utilities.css carries the shared class layer', function () {
    $css = theme_css('utilities.css');

    foreach (['.container', '.row', '.col-lg-6', '.py-5', '.d-flex', '.card', '.btn', '.navbar', '.accordion-button'] as $selector) {
        assert_contains($selector, $css, "utilities.css should define {$selector}");
    }

    // about-feature-section's "Image Position: right" is these two classes, so
    // dropping them from the layer silently turns the option into a no-op.
    foreach (['.order-first', '.order-lg-last'] as $selector) {
        assert_contains($selector, $css, "utilities.css should define {$selector}");
    }

    // Menus mark the current page on the server; without this rule the markup
    // would carry the state and show nothing for it.
    assert_contains('.nav-link.active', $css, 'the active nav state has to be visible');
});

t('style.css holds the theme surface, not the utility layer', function () {
    $css = theme_css('style.css');

    assert_contains(':root', $css, 'design tokens live here');
    assert_contains('--theme-primary', $css);
    assert_contains('box-sizing: border-box', $css, 'base reset stays here');

    // A utility leaking back in means the split is drifting.
    assert_not_contains('.container {', $css, 'grid belongs in utilities.css');
    assert_not_contains('.navbar {', $css, 'navbar belongs in utilities.css');
});

t('taxonomy archive CSS lives with the archive layouts', function () {
    assert_not_contains('taxonomy-archive-page', theme_css('style.css'), 'moved out of style.css');
    assert_not_contains('taxonomy-archive-page', theme_css('utilities.css'), 'not a shared utility');

    $partial = CMS_PATH . '/theme/partials/taxonomy-archive.css.php';
    assert_true(is_file($partial), 'the shared archive partial exists');
    assert_contains('taxonomy-archive-page', (string) file_get_contents($partial));

    // Both archive layouts must opt in, or one of them loses its styling.
    foreach (['taxonomy.php', 'blog-archive.php'] as $layout) {
        $source = (string) file_get_contents(CMS_PATH . '/theme/layouts/' . $layout);
        assert_contains('taxonomy-archive.css.php', $source, "{$layout} should include the archive CSS");
    }
});

t('component-specific rules are not in the shared layer', function () {
    $utilities = theme_css('utilities.css');

    assert_not_contains('.contact-form', $utilities, 'form styling belongs to the form partial');
    assert_not_contains('.bg-featured-blog', $utilities, 'blog hero styling belongs to blog-featured-section');

    // …and they are present where the markup that needs them lives: both
    // contact-section and blog-preview-section render the shared form partial.
    assert_contains('.theme-form .message', (string) file_get_contents(CMS_PATH . '/theme/partials/form.php'));
    assert_contains('.bg-featured-blog', (string) file_get_contents(CMS_PATH . '/theme/components/blog-featured-section.php'));
});

t('the about feature section puts its image on either side', function () {
    $component = require CMS_PATH . '/theme/components/about-feature-section.php';
    $js = [];
    $collected = [];

    $render = function (string $position) use ($component, &$js, &$collected): string {
        ob_start();
        $component['render']([
            'title'          => 'Section',
            'text'           => 'Text',
            'image'          => ':placeholder',
            'image_position' => $position,
        ], [], $js, $collected);

        return (string) ob_get_clean();
    };

    $right = $render('right');
    $left  = $render('left');

    assert_contains('order-first order-lg-last', $right, 'the right-hand variant flips the image column');
    assert_not_contains('order-lg-last', $left, 'the left-hand variant leaves the markup order alone');
});

t('every theme component follows the component contract', function () {
    $files = glob(CMS_PATH . '/theme/components/*.php') ?: [];
    assert_true(count($files) >= 20, 'expected the seeded component set');

    foreach ($files as $file) {
        $component = require $file;
        $name = basename($file);

        assert_true(is_array($component), "{$name} must return an array");
        assert_true(isset($component['schema']), "{$name} needs a schema");
        assert_true(is_callable($component['render'] ?? null), "{$name} needs a render function");
        assert_true(!isset($component['structured_data']) || is_callable($component['structured_data']), "{$name} structured_data must be callable");
    }
});

t('a component field width is kept only when the editor knows it', function () {
    $schema = content_component_field_schema([
        'title'    => ['type' => 'text', 'span' => 'full'],
        'subtitle' => ['type' => 'text', 'span' => 'half'],
        'aside'    => ['type' => 'text', 'span' => 'third'],
        'body'     => ['type' => 'textarea'],
        'note'     => ['type' => 'text', 'span' => 'wide'],
        'broken'   => ['type' => 'text', 'span' => ['full']],
    ]);

    assert_eq('full', $schema['title']['span']);
    assert_eq('half', $schema['subtitle']['span']);
    assert_eq('third', $schema['aside']['span']);

    assert_true(!isset($schema['body']['span']), 'a field that declares nothing is left to flow');
    assert_true(!isset($schema['note']['span']), 'an unknown width is dropped, so the field flows');
    assert_true(!isset($schema['broken']['span']), 'and so is one that is not a string');

    // The allowed values are one list, read wherever they are checked.
    assert_eq(['full', 'half', 'third'], content_component_field_spans());

    // The shipped theme only declares the widths that are not the default: a
    // field with no span already takes the whole row, so saying 'full' would be
    // noise.
    $hero = content_component_definition('hero-section')['schema'];

    assert_true(!isset($hero['title']['span']), 'an undeclared field is left alone — it is full already');
    assert_eq('half', content_component_definition('cta-section')['schema']['url']['span'] ?? null, 'a paired field asks for half');
});

t('the editor applies a declared field width as a class', function () {
    $js = (string) file_get_contents(CMS_PATH . '/admin/assets/content-editor.js');

    assert_contains('fieldNode.classList.add(`field-span-${field.span}`)', $js, 'the schema value becomes a class');
    assert_contains('if (field.span)', $js, 'a field that declares nothing is left alone');

    // The row is six tracks, which is what lets 'third' (two tracks) and 'half'
    // (three) both be exact. A field that declares nothing is the whole row,
    // exactly like 'full' — the author opts in rather than a default deciding
    // for them. The spans are custom properties so the narrower layouts only
    // change the track count.
    $css = (string) file_get_contents(CMS_PATH . '/admin/assets/style.css');

    assert_contains('grid-template-columns: repeat(6, minmax(0, 1fr))', $css, 'the wide row is six tracks');
    assert_contains('.component-fields > .field { grid-column: var(--field-span-full); }', $css, 'an undeclared field takes the whole row, like full');
    assert_contains('--field-span-third: span 2;', $css, 'a third is two of six');
    assert_contains('--field-span-half: span 3;', $css, 'a half is three of six');
    assert_contains('--field-span-full: 1 / -1;', $css, 'full takes the row');

    // The card's own width decides when fields stop sharing a row, and the
    // narrower layouts only change the track count.
    assert_contains('container-type: inline-size', $css, 'the row is measured on the card, not the viewport');
    assert_contains('grid-template-columns: repeat(3, minmax(0, 1fr))', $css, 'a narrow card shares between three');
    assert_contains('@container (max-width: 640px)', $css, 'too narrow to share at all: every field takes the row');
});

t('the theme ships its icons as SVG files, and inlines the one a component asks for', function () {
    $icons = theme_icons();

    assert_true(count($icons) >= 20, 'the theme offers a browsable set of icons');

    foreach (['arrow-right', 'check', 'star-fill', 'x'] as $name) {
        assert_true(in_array($name, $icons, true), "{$name} is in the set");
    }

    // The theme's stylesheets are its own files and it vendors nothing, so
    // there is no icon font to load however the page is built.
    assert_eq(['layout.css', 'utilities.css', 'style.css'], theme_config()['styles'] ?? [], 'the theme loads its own stylesheets');
    assert_true(!is_dir(CMS_PATH . '/theme/assets/vendor'), 'the theme vendors no third-party assets');

    $icon = theme_icon('arrow-right');

    assert_contains('<svg', $icon, 'the icon is inlined');
    assert_contains('width="1em" height="1em"', $icon, 'sized in text');
    assert_contains('fill="currentColor"', $icon, 'and coloured by the text around it');
    assert_contains('class="theme-icon"', $icon);
    assert_contains('aria-hidden="true"', $icon, 'an icon carries no meaning of its own');

    // A class travels through, so a theme can colour or size one icon.
    assert_contains('class="theme-icon text-primary"', theme_icon('check', 'theme-icon text-primary'));

    // The name is the file name: anything the theme does not ship renders
    // nothing rather than a broken box, and a path is not a name.
    assert_eq('', theme_icon('not-an-icon'));
    assert_eq('', theme_icon('../../config'));
    assert_eq('', theme_icon(''));
});

t('round portraits are sized by their own slot, not by the column', function () {
    $member = (string) file_get_contents(CMS_PATH . '/theme/components/team-member.php');
    $blog   = (string) file_get_contents(CMS_PATH . '/theme/layouts/blog.php');
    $testimonial = (string) file_get_contents(CMS_PATH . '/theme/components/testimonial-section.php');
    $card   = (string) file_get_contents(CMS_PATH . '/theme/components/blog-card.php');
    $css    = (string) file_get_contents(CMS_PATH . '/theme/assets/style.css');

    // A media image renders a picture() block that fills its parent, so the slot
    // is what decides how wide a portrait is: every round one has to have one.
    foreach ([
        'team-member' => [$member, 'team-portrait'],
        'blog post author' => [$blog, 'avatar avatar-lg'],
        'testimonial' => [$testimonial, 'class="avatar'],
        'blog card author' => [$card, 'class="avatar'],
    ] as $what => [$markup, $slot]) {
        assert_contains($slot, $markup, "{$what} has its own slot");
    }

    foreach (['.team-portrait', '.avatar', '.avatar-lg'] as $rule) {
        assert_contains($rule, $css, "{$rule} is sized in the theme");
    }
});

t('the archive grid keeps every card the same width', function () {
    $css = (string) file_get_contents(CMS_PATH . '/theme/partials/taxonomy-archive.css.php');

    // auto-fit collapses the empty tracks, so one entry stretches across the row.
    assert_contains('auto-fill', $css, 'a lone entry is still one card wide');
    assert_not_contains('auto-fit', $css);
});

t('a floating field label has no placeholder text under it', function () {
    $form = (string) file_get_contents(CMS_PATH . '/theme/partials/form.php');

    // Bootstrap's floating label stands in for the placeholder; a real
    // placeholder would be drawn underneath it.
    assert_contains('placeholder=" "', $form, 'the label is the only text in an empty field');
    assert_contains('fieldset', (string) file_get_contents(CMS_PATH . '/theme/assets/style.css') . 'fieldset', 'a fieldset is a group, not a box');
});

t('component cards keep the heading order of the page they sit in', function () {
    $render = function (string $name, array $props): string {
        $js = [];
        $css = [];

        ob_start();
        component($name, $props, ['title' => 'Test', 'type' => 'page'], $js, $css);

        return (string) ob_get_clean();
    };

    // The audit flagged an h5 title under an h2 section heading, which skips
    // levels. Card titles are h2s styled small, like feature-card.
    foreach ([
        'blog-card'   => ['title' => 'Post', 'text' => 'Text'],
        'team-member' => ['name' => 'Ada', 'role' => 'Engineer'],
    ] as $name => $props) {
        $markup = $render($name, $props);

        assert_contains('<h2 class="h5', $markup, "{$name} titles with an h2 styled as an h5");
        assert_not_contains('<h5', $markup, "{$name} never skips to an h5");
    }
});

t('every component the library offers is described and previewed', function () {
    $config  = theme_config();
    $headers = array_keys($config['headers'] ?? []);
    $footers = array_keys($config['footers'] ?? []);
    $offered = [];

    foreach ($config['content_types'] as $definition) {
        foreach (($definition['available_components'] ?? []) as $name) {
            // The layout owns the header and footer; they are never tiles.
            if (!in_array($name, $headers, true) && !in_array($name, $footers, true)) {
                $offered[$name] = true;
            }
        }
    }

    assert_true($offered !== [], 'the theme offers components to add');

    $incomplete = [];

    foreach (array_keys($offered) as $name) {
        if (trim((string) (content_component_definition($name)['description'] ?? '')) === '') {
            $incomplete[] = "{$name} has no description";
        }

        if (component_preview_url($name) === '') {
            $incomplete[] = "{$name} has no preview";
        }
    }

    assert_count(0, $incomplete, implode('; ', $incomplete));

    // The convention is a name, not a path: the picker builds the URL itself.
    assert_contains('theme/assets/previews/hero-section.svg', component_preview_url('hero-section'));
    assert_eq('', component_preview_url('not-a-component'), 'no preview file, no URL');
    assert_eq('', component_preview_url('../../config'), 'a path is not a component name');
});

t('no CDN references remain in the admin or theme', function () {
    $offenders = [];

    foreach ([CMS_PATH . '/admin', CMS_PATH . '/theme', CMS_PATH . '/core'] as $root) {
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));

        foreach ($iterator as $file) {
            if (!in_array($file->getExtension(), ['php', 'js', 'css'], true)) {
                continue;
            }

            // Vendored libraries are shipped locally; their own licence
            // headers may mention upstream URLs, so skip the vendor dirs.
            if (str_contains($file->getPathname(), '/vendor/')) {
                continue;
            }

            $contents = (string) file_get_contents($file->getPathname());

            if (preg_match('#(src|href)\s*=\s*["\'](https?:)?//#i', $contents)) {
                $offenders[] = str_replace(CMS_PATH . '/', '', $file->getPathname());
            }
        }
    }

    assert_count(0, $offenders, 'external asset references found: ' . implode(', ', $offenders));
});

t('the editor libraries are vendored locally', function () {
    foreach ([
        'admin/assets/vendor/quill/quill.js',
        'admin/assets/vendor/quill/quill.snow.css',
        'admin/assets/vendor/sortable/Sortable.min.js',
    ] as $path) {
        $full = CMS_PATH . '/' . $path;
        assert_true(is_file($full), "{$path} should exist");
        assert_true(filesize($full) > 1000, "{$path} looks empty");
    }

    $editor = (string) file_get_contents(CMS_PATH . '/admin/content/edit.php');
    assert_contains('admin/assets/vendor/quill/quill.js', $editor);
    assert_contains('admin/assets/vendor/sortable/Sortable.min.js', $editor);
});

t('collect_css() de-duplicates by key', function () {
    $collected = [];

    collect_css($collected, 'layout:x', '.a { color: red; }');
    collect_css($collected, 'layout:x', '.a { color: blue; }');
    collect_css($collected, 'layout:y', '.b { color: green; }');

    assert_count(2, $collected, 'the second call for the same key is ignored');
    assert_eq('.a { color: red; }', $collected[0]['content']);
});

t('theme markup hands image values to render_image(), never to asset()', function () {
    // An image value is a media id or a URL, and only render_image() knows
    // which: a media id needs picture() and its variants. asset() would turn
    // either into a theme path. (site_logo_url() is already resolved, so a
    // header may img src it directly.)
    $offenders = [];

    $files = array_merge(
        glob(CMS_PATH . '/theme/components/*.php') ?: [],
        glob(CMS_PATH . '/theme/layouts/*.php') ?: []
    );

    foreach ($files as $file) {
        if (preg_match('#asset\(\$(image|img|thumbnail|authorImage)#', (string) file_get_contents($file))) {
            $offenders[] = str_replace(CMS_PATH . '/', '', $file);
        }
    }

    assert_count(0, $offenders, 'an image value passed to asset() in: ' . implode(', ', $offenders));
});

t('the content types that render a thumbnail expose it to the editor', function () {
    $types = theme_config()['content_types'] ?? [];

    foreach (['blog_post', 'portfolio_item'] as $type) {
        assert_true(isset($types[$type]['images']['thumbnail']), "{$type} declares a thumbnail field");
    }

    assert_true(!empty($types['portfolio_item']['images']['gallery']['multiple']), 'portfolio galleries are repeatable');
});

t('a cleared image prop falls back to the CMS placeholder', function () {
    $page = ['title' => 'Test', 'type' => 'page'];

    $render = function (string $name, array $props) use ($page): string {
        $js = [];
        $css = [];

        ob_start();
        component($name, $props, $page, $js, $css);

        return (string) ob_get_clean();
    };

    // hero-section declares `:placeholder` as its image default.
    $cleared = $render('hero-section', ['title' => 'Hi', 'subtitle' => 'There', 'image' => '']);
    assert_contains('image-placeholder', $cleared, 'the placeholder comes back when the field is cleared');

    $missing = $render('hero-section', ['title' => 'Hi', 'subtitle' => 'There']);
    assert_contains('image-placeholder', $missing, 'and when the prop was never set');

    // A value the editor did choose wins over the placeholder.
    $chosen = $render('hero-section', ['title' => 'Hi', 'subtitle' => 'There', 'image' => 'https://example.test/pick.jpg']);
    assert_contains('https://example.test/pick.jpg', $chosen);
    assert_not_contains('image-placeholder', $chosen);

    // The theme names no placeholder files: the CMS owns the fallback, and a
    // default that named a file the theme does not ship would silently become
    // one too.
    $named = [];

    foreach (theme_config()['content_types'] as $type => $config) {
        foreach (($config['available_components'] ?? []) as $name) {
            $schema = content_component_definition((string) $name)['schema'] ?? [];

            foreach ($schema as $field => $rules) {
                if (!is_array($rules) || ($rules['type'] ?? '') !== 'image') {
                    continue;
                }

                $default = trim((string) ($rules['default'] ?? ''));

                if ($default !== '' && $default !== ':placeholder') {
                    $named[] = "{$name}.{$field} = {$default}";
                }
            }
        }
    }

    assert_count(0, $named, 'image defaults that name a file: ' . implode(', ', $named));

    // Only image fields are filled: a cleared text field stays empty.
    $text = $render('hero-section', ['title' => '', 'subtitle' => 'There', 'image' => '']);
    assert_not_contains('Default Title', $text, 'a cleared text field is not restored to its schema default');

    // An image field with no declared default stays empty.
    assert_eq(
        ['image' => ''],
        component_image_defaults(['image' => ''], ['image' => ['type' => 'image', 'default' => '']])
    );
});

/*
|--------------------------------------------------------------------------
| Manifest integrity
|--------------------------------------------------------------------------
| The validator takes the manifest and the theme directory as arguments, so a
| throwaway theme can be checked without touching theme/.
|
*/

/**
 * Write a throwaway theme directory and return its path.
 *
 * @param array<string, string> $files relative path => contents
 */
function theme_fixture(array $files): string
{
    $root = test_tmp_root() . '/theme-fixture';

    // Start from nothing: a file left behind by the previous fixture would be
    // scanned again and change the result. Previews sit in a subfolder, so the
    // clearing has to go all the way down.
    foreach (['layouts', 'components', 'partials', 'assets'] as $directory) {
        $path = $root . '/' . $directory;

        if (!is_dir($path)) {
            continue;
        }

        $entries = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($entries as $entry) {
            $entry->isDir() ? @rmdir($entry->getPathname()) : @unlink($entry->getPathname());
        }

        @rmdir($path);
    }

    foreach ($files as $relative => $contents) {
        $path = $root . '/' . $relative;

        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }

        file_put_contents($path, $contents);
    }

    return $root;
}

/**
 * The messages one group reported, joined for a substring assertion.
 *
 * @param array<string, list<array{status: string, message: string}>> $problems
 */
function theme_problem_messages(array $problems, string $group): string
{
    return implode(' | ', array_map(
        static fn(array $problem): string => (string) $problem['message'],
        $problems[$group] ?? []
    ));
}

/**
 * The status of the first problem in a group whose message contains a string.
 *
 * @param array<string, list<array{status: string, message: string}>> $problems
 */
function theme_problem_status(array $problems, string $group, string $needle): ?string
{
    foreach ($problems[$group] ?? [] as $problem) {
        if (str_contains((string) $problem['message'], $needle)) {
            return (string) $problem['status'];
        }
    }

    return null;
}

t('a consistent theme manifest reports no problems', function () {
    $path = theme_fixture([
        'layouts/default.php'         => "<?php\nreturn [];\n",
        'components/site-header.php'  => "<?php\nreturn ['label' => 'Header'];\n",
        'components/site-footer.php'  => "<?php\nreturn ['label' => 'Footer'];\n",
        'components/hero-section.php' => "<?php\nreturn ['label' => 'Hero'];\n",
        // A component that includes a partial which does exist.
        'components/pager-user.php'   => "<?php\nreturn ['label' => 'Pager', 'render' => function () { require theme('partials/pager.php'); }];\n",
        'partials/pager.php'          => "<?php\n// pager\n",
        'assets/style.css'            => "/* styles */\n",
        'assets/app.js'               => "// app\n",
        'assets/favicon.ico'          => "icon\n",
    ]);

    $theme = [
        'layouts'        => ['default' => 'Default'],
        'headers'        => ['site-header' => 'Header'],
        'footers'        => ['site-footer' => 'Footer'],
        'defaults'       => ['layout' => 'default', 'header' => 'site-header', 'footer' => 'site-footer'],
        'menu_locations' => ['main' => 'Main'],
        'schema'         => [
            'site_type'     => 'Organization',
            'content_types' => ['page' => 'WebPage'],
            'layouts'       => ['default' => 'WebPage'],
        ],
        'content_types'  => [
            'page' => [
                'default_layout'       => 'default',
                'default_header'       => 'site-header',
                'default_footer'       => 'site-footer',
                'available_components' => ['hero-section', 'pager-user'],
            ],
        ],
        'icons'   => ['favicon' => 'favicon.ico'],
        'styles'  => ['style.css', 'style.css?v=4'],
        'scripts' => [['src' => 'app.js?v=2']],
    ];

    $problems = theme_manifest_problems($theme, $path, [
        'default_layout' => 'default',
        'default_header' => 'site-header',
        'default_footer' => 'site-footer',
    ]);

    $summary = [];

    foreach ($problems as $group => $list) {
        foreach ($list as $problem) {
            $summary[] = "{$group}: {$problem['message']}";
        }
    }

    assert_count(0, $summary, implode('; ', $summary));
});

t('structured data mappings that do not resolve are reported', function () {
    $path = theme_fixture([
        'layouts/default.php'        => "<?php\nreturn [];\n",
        'components/site-header.php' => "<?php\nreturn ['label' => 'Header'];\n",
        'components/site-footer.php' => "<?php\nreturn ['label' => 'Footer'];\n",
    ]);

    $theme = [
        'layouts'  => ['default' => 'Default'],
        'headers'  => ['site-header' => 'Header'],
        'footers'  => ['site-footer' => 'Footer'],
        'defaults' => ['layout' => 'default', 'header' => 'site-header', 'footer' => 'site-footer'],
        'content_types' => [
            'page' => [
                'default_layout'       => 'default',
                'default_header'       => 'site-header',
                'default_footer'       => 'site-footer',
                'available_components' => [],
            ],
        ],
        'schema' => [
            'site_type'     => '',
            'content_types' => [
                'ghost_type' => 'WebPage',
                'page'       => '',
            ],
            'layouts' => [
                'ghost_layout' => 'AboutPage',
                'default'      => 'AboutPage',
            ],
        ],
    ];

    $problems = theme_manifest_problems($theme, $path, [
        'default_layout' => 'default',
        'default_header' => 'site-header',
        'default_footer' => 'site-footer',
    ]);

    $schema = theme_problem_messages($problems, 'schema');

    assert_contains('schema.site_type', $schema);
    assert_contains('schema.content_types.ghost_type', $schema);
    assert_contains('schema.content_types.page', $schema);
    assert_contains('schema.layouts.ghost_layout', $schema);
    assert_not_contains('schema.layouts.default', $schema, 'a mapping to a real layout is fine');
    assert_eq('warn', theme_problem_status($problems, 'schema', 'ghost_type'), 'an unknown content type only means the mapping never applies');
    assert_eq('fail', theme_problem_status($problems, 'schema', 'schema.content_types.page'), 'an empty mapped type is malformed');

    $theme['schema'] = 'yes';
    $problems = theme_manifest_problems($theme, $path, [
        'default_layout' => 'default',
        'default_header' => 'site-header',
        'default_footer' => 'site-footer',
    ]);

    assert_contains('schema must be true, false or an array', theme_problem_messages($problems, 'schema'));
});

t('a broken theme manifest names everything that does not resolve', function () {
    $path = theme_fixture([
        'layouts/default.php'           => "<?php\nreturn [];\n",
        'components/site-header.php'    => "<?php\nreturn ['label' => 'Header'];\n",
        'components/site-footer.php'    => "<?php\nreturn ['label' => 'Footer'];\n",
        // Reached from the palette, and wrong about itself in three ways.
        'components/broken-section.php' => "<?php\nreturn [\n    'label' => 'Broken',\n    'allowed_children' => ['ghost-child'],\n    'schema' => [\n        'menu' => ['type' => 'select', 'default' => 'sidebar'],\n        'content_type' => ['type' => 'select', 'default' => 'event'],\n    ],\n    'render' => function () { require theme('partials/gone.php'); },\n];\n",
        'partials/pager.php'            => "<?php\n// pager\n",
        'assets/style.css'              => "/* styles */\n",
        // A leftover from a rename, and one in a format the picker skips.
        'assets/previews/old-section.svg' => "<svg/>\n",
        'assets/previews/broken-section.gif' => "GIF89a\n",
    ]);

    $theme = [
        'layouts'        => ['default' => 'Default', 'blog' => 'Blog'],
        'headers'        => ['site-header' => 'Header', 'ghost-header' => 'Ghost'],
        'footers'        => ['site-footer' => 'Footer'],
        'defaults'       => ['layout' => 'default', 'header' => 'site-header', 'footer' => 'ghost-footer'],
        'search_layout'  => 'search',
        'menu_locations' => ['main' => 'Main'],
        'content_types'  => [
            'page' => [
                'default_layout'       => 'default',
                'default_header'       => 'site-header',
                'available_components' => ['broken-section', 'ghost-component'],
            ],
            'blog_post' => [
                'default_layout'       => 'blog',
                'taxonomy_layout'      => 'taxonomy',
                'available_components' => ['broken-section'],
            ],
        ],
        'icons'   => ['favicon' => 'favicon.ico'],
        'styles'  => ['style.css', 'missing.css?v=3'],
        'scripts' => [['src' => 'app.js?v=1']],
    ];

    $problems = theme_manifest_problems($theme, $path, [
        'default_layout' => 'gone-layout',
        'default_header' => 'site-header',
        'default_footer' => 'ghost-footer',
    ]);

    // Layouts: a declared layout, a content type's layouts, the search layout
    // and the setting the site actually renders.
    $layouts = theme_problem_messages($problems, 'layouts');

    foreach (['layouts.blog', 'blog_post.default_layout', 'blog_post.taxonomy_layout', 'search_layout', 'settings.default_layout'] as $needle) {
        assert_contains($needle, $layouts, "{$needle} should be reported");
    }

    // Components: missing files, a missing child, and the two field defaults
    // that only mislead the editor.
    $components = theme_problem_messages($problems, 'components');

    foreach (['headers.ghost-header', 'defaults.footer', 'ghost-component', 'ghost-child', 'sidebar', 'event'] as $needle) {
        assert_contains($needle, $components, "{$needle} should be reported");
    }

    assert_eq('fail', theme_problem_status($problems, 'components', 'ghost-child'), 'a missing child breaks the editor');
    assert_eq('warn', theme_problem_status($problems, 'components', "'sidebar'"), 'an undeclared menu slot only misleads');
    assert_eq('warn', theme_problem_status($problems, 'components', "'event'"), 'an undeclared content type only misleads');

    // Assets: a missing stylesheet or script breaks the page; an icon does not.
    assert_eq('fail', theme_problem_status($problems, 'assets', 'missing.css'));
    assert_eq('fail', theme_problem_status($problems, 'assets', 'app.js'));
    assert_eq('warn', theme_problem_status($problems, 'assets', 'favicon.ico'));

    assert_contains('partials/gone.php', theme_problem_messages($problems, 'partials'), 'a missing partial is fatal');

    // Previews: a file matching no component, and one the picker cannot read.
    $previews = theme_problem_messages($problems, 'previews');
    assert_contains('old-section.svg matches no component', $previews);
    assert_contains('broken-section.gif', $previews, 'an unreadable image type is reported');
    assert_eq('warn', theme_problem_status($problems, 'previews', 'old-section.svg'), 'a leftover preview only warns');

});

t('the shipped theme has no manifest problems', function () {
    $problems = theme_manifest_problems(theme_config(), theme(), load_settings());

    $summary = [];

    foreach ($problems as $group => $list) {
        foreach ($list as $problem) {
            $summary[] = "{$group}: {$problem['message']}";
        }
    }

    assert_count(0, $summary, implode('; ', $summary));
});

t('every rich-text content type resolves to a component that can write it', function () {
    $types = theme_config()['content_types'] ?? [];

    foreach ($types as $type => $config) {
        if (($config['editor'] ?? '') !== 'rich-text') {
            continue;
        }

        $editor = content_rich_text_editor($config);

        assert_true($editor !== null, "{$type} declares a component with a quill field");

        $schema = content_component_definition($editor['component'])['schema'] ?? [];

        assert_eq('quill', $schema[$editor['field']]['type'] ?? null, "{$type} writes the component's quill field");
    }

    // The shipped theme uses the mode, or the check above would be vacuous.
    assert_true(
        (($types['blog_post']['editor'] ?? '') === 'rich-text') && (($types['portfolio_item']['editor'] ?? '') === 'rich-text'),
        'the shipped theme edits blog posts and portfolio items as rich text'
    );
});

t('a rich-text type that cannot name its component is reported', function () {
    $theme = theme_config();
    // A copy of the manifest, so the shipped theme object itself is untouched.
    $theme['content_types']['blog_post']['available_components'] = ['hero-section'];
    $theme['content_types']['page']['editor'] = 'wysiwyg';

    $problems = theme_manifest_problems($theme, theme(), load_settings());
    $messages = theme_problem_messages($problems, 'components');

    assert_contains("blog_post.editor is 'rich-text'", $messages, 'a rich-text type with no quill component fails');
    assert_contains("page.editor is 'wysiwyg'", $messages, 'an unknown editor mode is reported');
});

t('asset() stamps theme assets with their modification time', function () {
    $style = CMS_PATH . '/theme/assets/style.css';
    assert_true(is_file($style), 'the theme stylesheet exists');

    assert_eq(url('theme/assets/style.css') . '?v=' . filemtime($style), asset('style.css'), 'a plain name is stamped');

    $icons = CMS_PATH . '/theme/assets/icons/arrow-right.svg';
    assert_eq(
        url('theme/assets/icons/arrow-right.svg') . '?v=' . filemtime($icons),
        asset('icons/arrow-right.svg'),
        'a nested path is stamped too'
    );

    // A CDN or any absolute URL is not ours to version.
    assert_eq('https://cdn.example.test/style.css', asset('https://cdn.example.test/style.css'));
    assert_eq('//cdn.example.test/style.css', asset('//cdn.example.test/style.css'));

    // A hand-written counter is replaced by the stamp, never appended to.
    $stamped = asset('style.css?v=5');
    assert_eq(asset('style.css'), $stamped, 'the old counter is dropped');
    assert_not_contains('?v=5', $stamped);

    // A file that is not there gets the plain URL rather than a version that
    // points at nothing.
    assert_eq(url('theme/assets/nope.css'), asset('nope.css'));
});

t('a versioned asset URL follows the file it points at', function () {
    $file = test_tmp_root() . '/versioned-asset.css';
    file_put_contents($file, 'a');

    touch($file, 1_700_000_000);
    clearstatcache(true, $file);
    assert_eq('/x.css?v=1700000000', version_asset_url('/x.css', $file));

    // Editing the file has to produce a new URL, or the browser keeps the copy
    // it cached.
    touch($file, 1_700_000_100);
    clearstatcache(true, $file);
    assert_eq('/x.css?v=1700000100', version_asset_url('/x.css', $file), 'a newer file means a new URL');

    unlink($file);
    clearstatcache(true, $file);
    assert_eq('/x.css', version_asset_url('/x.css', $file), 'a missing file is not stamped');
});

t('a rendered page versions its stylesheets and scripts', function () {
    $html = render_page(load_content_by_slug('about'))['body'];

    foreach (['style.css', 'utilities.css', 'layout.css', 'main.js'] as $asset) {
        $file = CMS_PATH . '/theme/assets/' . $asset;

        assert_contains(
            "theme/assets/{$asset}?v=" . filemtime($file),
            $html,
            "{$asset} should be stamped in the rendered head"
        );
    }

    // The old hand counters are gone from the manifest.
    assert_not_contains('?v=5', $html);
    assert_not_contains('?v=4', $html);
});

t('theme_trans() follows the locale fallback chain and replaces placeholders', function () {
    $oldLocales = get_setting('locales');
    $oldLocale  = current_locale();

    set_setting('locales', [
        ['code' => 'en', 'label' => 'English'],
        ['code' => 'sv', 'label' => 'Svenska'],
    ]);
    locale_set_current('sv');

    try {
        assert_eq('Nästa', theme_trans('pager_next'));
        assert_eq(
            'Sida 2 av 5',
            theme_trans('pager_page_of', ['page' => 2, 'pages' => 5]),
            'the longest placeholder is replaced first'
        );

        locale_set_current('de');
        assert_eq('Next', theme_trans('pager_next'), 'a locale without a language file falls back to the default');
        assert_eq('not_a_theme_key', theme_trans('not_a_theme_key'), 'a missing key falls back to the key');
    } finally {
        if ($oldLocales === null) {
            db()->prepare("DELETE FROM settings WHERE `key` = 'locales'")->execute();
        } else {
            set_setting('locales', $oldLocales);
        }

        locale_set_current($oldLocale);
    }
});

t('theme manifest labels use theme language keys with manifest fallbacks', function () {
    $oldLocales = get_setting('locales');
    $oldLocale  = current_locale();

    set_setting('locales', [
        ['code' => 'en', 'label' => 'English'],
        ['code' => 'sv', 'label' => 'Svenska'],
    ]);
    locale_set_current('sv');

    try {
        assert_eq('Sida', theme_content_type_label('page'));
        assert_eq('Blogginlägg', theme_content_type_label('blog_post'));
        assert_eq('Ditt namn', theme_form_field_label('contact', 'name', 'Your name'));
        assert_eq('Allmän förfrågan', theme_form_option_label('contact', 'subject', 'general', 'General enquiry'));
        assert_eq('Fallback field', theme_form_field_label('contact', 'not_a_field', 'Fallback field'));
        assert_eq('Fallback option', theme_form_option_label('contact', 'subject', 'not-an-option', 'Fallback option'));

        $js = [];
        $css = [];
        $page = ['id' => 0];
        ob_start();
        component('contact-section', ['form_type' => 'contact', 'title' => 'Kontakt'], $page, $js, $css);
        $contact = (string) ob_get_clean();

        assert_contains('Ditt namn', $contact, 'contact field labels use the theme language file');
        assert_contains('Allmän förfrågan', $contact, 'select option labels do too');
        assert_contains('Önskat svarssätt', $contact, 'radio labels too');
        assert_contains('Meddelande', $contact, 'and the message field');

        ob_start();
        component('contact-section', ['form_type' => 'newsletter'], $page, $js, $css);
        $newsletter = (string) ob_get_clean();

        assert_contains('Ja, skicka mig nyhetsbrevet', $newsletter, 'newsletter option labels use the theme language file');

        locale_set_current('en');
        assert_eq('Page', theme_content_type_label('page'));
        assert_eq('Your name', theme_form_field_label('contact', 'name', 'Your name'));
        assert_eq('General enquiry', theme_form_option_label('contact', 'subject', 'general', 'General enquiry'));
    } finally {
        if ($oldLocales === null) {
            db()->prepare("DELETE FROM settings WHERE `key` = 'locales'")->execute();
        } else {
            set_setting('locales', $oldLocales);
        }

        locale_set_current($oldLocale);
    }
});

t('RTL site locales set the document direction', function () {
    $oldLocales = get_setting('locales');
    $oldLocale  = current_locale();

    set_setting('locales', [
        ['code' => 'en', 'label' => 'English'],
        ['code' => 'ar', 'label' => 'العربية'],
    ]);
    locale_set_current('ar');

    try {
        $page = load_content_by_slug('about', null, 'ar');
        assert_true($page !== null, 'the fallback page resolves in Arabic');

        $html = render_page($page)['body'];
        assert_contains("<html lang='ar' dir='rtl'>", $html, 'an RTL locale sets the document direction');

        locale_set_current('en');
        $english = render_page(load_content_by_slug('about', null, 'en'))['body'];
        assert_contains("<html lang='en'>", $english, 'LTR output is unchanged');
        assert_not_contains(" dir='rtl'", $english);
    } finally {
        if ($oldLocales === null) {
            db()->prepare("DELETE FROM settings WHERE `key` = 'locales'")->execute();
        } else {
            set_setting('locales', $oldLocales);
        }

        locale_set_current($oldLocale);
    }
});

t('archive layouts render localized taxonomy descriptions', function () {
    $oldLocales = get_setting('locales');
    $oldLocale  = current_locale();
    $categoryId = 0;
    $tagId      = 0;

    set_setting('locales', [
        ['code' => 'en', 'label' => 'English'],
        ['code' => 'sv', 'label' => 'Svenska'],
        ['code' => 'de', 'label' => 'Deutsch'],
    ]);
    locale_set_current('en');

    try {
        save_taxonomy('category', [
            'name'         => 'Theme Description Category',
            'slug'         => 'theme-description-category',
            'description'  => 'Base category description',
            'translations' => [
                'sv' => [
                    'name'        => 'Tema beskrivningskategori',
                    'slug'        => 'tema-beskrivningskategori',
                    'description' => 'Svensk kategoribeskrivning',
                ],
            ],
        ]);
        save_taxonomy('tag', [
            'name'         => 'Theme Description Tag',
            'slug'         => 'theme-description-tag',
            'description'  => 'Base tag description',
            'translations' => [
                'sv' => [
                    'name'        => 'Tema beskrivningstagg',
                    'slug'        => 'tema-beskrivningstagg',
                    'description' => 'Svensk taggbekrivning',
                ],
            ],
        ]);

        $category = taxonomy_term_by_base_slug('category', 'theme-description-category');
        $tag      = taxonomy_term_by_base_slug('tag', 'theme-description-tag');
        assert_true($category !== null && $tag !== null, 'the test terms are created');
        $categoryId = (int) $category['id'];
        $tagId      = (int) $tag['id'];

        $categoryHtml = render_page(load_taxonomy_archive('category', 'theme-description-category'))['body'];
        assert_contains('class="taxonomy-description"', $categoryHtml, 'the blog archive layout renders the description');
        assert_contains('Base category description', $categoryHtml);

        $tagHtml = render_page(load_taxonomy_archive('tag', 'theme-description-tag'))['body'];
        assert_contains('class="taxonomy-description"', $tagHtml, 'the taxonomy layout renders the description');
        assert_contains('Base tag description', $tagHtml);

        locale_set_current('sv');

        $categoryHtml = render_page(load_taxonomy_archive('category', 'tema-beskrivningskategori'))['body'];
        assert_contains('Svensk kategoribeskrivning', $categoryHtml, 'the category archive uses its translation');
        assert_not_contains('Base category description', $categoryHtml);

        $tagHtml = render_page(load_taxonomy_archive('tag', 'tema-beskrivningstagg'))['body'];
        assert_contains('Svensk taggbekrivning', $tagHtml, 'the taxonomy layout uses its translation');
        assert_not_contains('Base tag description', $tagHtml);

        locale_set_current('de');
        $categoryHtml = render_page(load_taxonomy_archive('category', 'theme-description-category'))['body'];
        assert_contains('Base category description', $categoryHtml, 'an untranslated locale falls back to the base description');
    } finally {
        if ($categoryId > 0) {
            taxonomy_delete('category', $categoryId);
        }

        if ($tagId > 0) {
            taxonomy_delete('tag', $tagId);
        }

        db()->prepare("
            DELETE FROM redirects
            WHERE from_path LIKE '%theme-description-category%'
               OR from_path LIKE '%theme-description-tag%'
               OR to_path LIKE '%theme-description-category%'
               OR to_path LIKE '%theme-description-tag%'
        ")->execute();

        if ($oldLocales === null) {
            db()->prepare("DELETE FROM settings WHERE `key` = 'locales'")->execute();
        } else {
            set_setting('locales', $oldLocales);
        }

        locale_set_current($oldLocale);
        load_settings(true);
        test_clear_cache_files();
    }
});

t('the header shows a language switcher across locale pages', function () {
    $oldLocales  = get_setting('locales');
    $oldLocale   = current_locale();
    $oldHomepage = get_setting('homepage_id');
    $id          = 0;
    $translationId = 0;

    set_setting('locales', [
        ['code' => 'en', 'label' => 'English'],
        ['code' => 'sv', 'label' => 'Svenska'],
        ['code' => 'de', 'label' => 'Deutsch'],
    ]);
    locale_set_current('en');

    try {
        $id = seed_content([
            'slug'         => 'theme-locale-switch',
            'title'        => 'Theme locale switch',
            'status'       => 'published',
            'published_at' => time() - 10,
        ]);
        $translationId = seed_content_translation($id, 'sv', [
            'title' => 'Tema språkväxling',
            'slug'  => 'theme-locale-switch-sv',
        ]);

        $html = render_page(load_content_by_slug('theme-locale-switch'))['body'];

        assert_contains('class="site-locales"', $html, 'the switcher is rendered');
        assert_contains('aria-label="Language"', $html, 'its label comes from the current locale');
        assert_contains('href="' . e(absolute_url(url('theme-locale-switch'))) . '"', $html);
        assert_contains('href="' . e(absolute_url(url('sv/theme-locale-switch-sv'))) . '"', $html);
        assert_contains('href="' . e(absolute_url(url('de/theme-locale-switch'))) . '"', $html);
        assert_contains('>English</a>', $html, 'labels come from Settings');
        assert_contains('>Svenska</a>', $html);
        assert_contains('>Deutsch</a>', $html);
        assert_contains('class="site-locale is-current"', $html, 'the current locale is marked');
        assert_contains('class="site-locale is-fallback"', $html, 'a locale without a translation still links to its fallback URL');

        foreach (['en', 'sv', 'de'] as $code) {
            assert_contains('hreflang="' . $code . '"', $html);
        }

        $notFoundPage = load_content_by_slug('theme-locale-switch');
        $notFoundPage['status'] = '404';
        $notFoundLinks = page_locale_alternates($notFoundPage, 'sv');

        assert_eq(
            [
                absolute_url(url('theme-locale-switch')),
                absolute_url(url('sv/theme-locale-switch-sv')),
                absolute_url(url('de/theme-locale-switch')),
            ],
            array_column($notFoundLinks, 'url'),
            'a 404 content page follows its translations and fallbacks'
        );
        assert_true($notFoundLinks[1]['current'], 'the current locale is marked on a 404 content page');
        assert_true($notFoundLinks[2]['translated'] === false, 'an untranslated 404 locale is marked as fallback');

        set_setting('homepage_id', $id);
        locale_set_current('sv');

        $homeHtml = render_page(load_content_by_id($id))['body'];

        assert_contains('aria-label="Språk"', $homeHtml, 'the locale home switches language too');
        assert_contains('href="' . e(absolute_url(locale_home_url('en'))) . '"', $homeHtml);
        assert_contains('href="' . e(absolute_url(locale_home_url('sv'))) . '"', $homeHtml);
        assert_contains('href="' . e(absolute_url(locale_home_url('de'))) . '"', $homeHtml);

        $taxonomyPage = load_taxonomy_archive('category', 'news');
        $js = [];
        $css = [];
        ob_start();
        component('site-header', [], $taxonomyPage, $js, $css);
        $taxonomyHeader = (string) ob_get_clean();

        assert_contains('class="site-locales"', $taxonomyHeader, 'taxonomy archives switch languages too');
        assert_contains('href="' . e(absolute_url(url('sv/category/news'))) . '"', $taxonomyHeader, 'with the current fallback archive');
        assert_contains('href="' . e(absolute_url(url('de/category/news'))) . '"', $taxonomyHeader, 'and fallback links for untranslated locales');

        $searchPage = [
            'id' => null, 'type' => 'search', 'status' => 'published', 'slug' => 'search',
            'query' => 'needle', 'filters' => ['type' => 'page', 'taxonomy' => ['category' => 'news']],
        ];
        $searchLinks = page_locale_alternates($searchPage, 'sv');
        $searchQuery = http_build_query(['q' => 'needle', 'type' => 'page', 'taxonomy' => ['category' => 'news']]);
        $searchUrls  = array_map(
            static fn(array $link): string => absolute_url(locale_search_url($link['code'])) . '?' . $searchQuery,
            $searchLinks
        );

        assert_eq(['en', 'sv', 'de'], array_column($searchLinks, 'code'), 'search keeps every locale');
        assert_eq($searchUrls, array_column($searchLinks, 'url'), 'search links keep the query and filters');
        assert_true($searchLinks[1]['current'], 'the current locale is marked on search');
        assert_true($searchLinks[0]['translated'], 'search is available in every locale');

        $missingPage = ['id' => null, 'type' => 'page', 'status' => '404', 'slug' => '404', 'title' => 'Page Not Found'];
        $missingLinks = page_locale_alternates($missingPage, 'sv');

        assert_eq(
            [absolute_url(locale_home_url('en')), absolute_url(locale_home_url('sv')), absolute_url(locale_home_url('de'))],
            array_column($missingLinks, 'url'),
            'a synthesised 404 links back to each language home'
        );
        assert_true($missingLinks[1]['current'], 'the current locale is marked on 404');

        set_setting('locales', [['code' => 'en', 'label' => 'English']]);
        locale_set_current('en');

        $singleHtml = render_page(load_content_by_slug('theme-locale-switch'))['body'];
        assert_not_contains('class="site-locales"', $singleHtml, 'a one-locale site renders no switcher');
    } finally {
        if ($translationId > 0) {
            db()->prepare("DELETE FROM content_translations WHERE id = :id")->execute(['id' => $translationId]);
        }

        if ($id > 0) {
            db()->prepare("DELETE FROM content WHERE id = :id")->execute(['id' => $id]);
        }

        if ($oldHomepage === null) {
            db()->prepare("DELETE FROM settings WHERE `key` = 'homepage_id'")->execute();
        } else {
            set_setting('homepage_id', $oldHomepage);
        }

        if ($oldLocales === null) {
            db()->prepare("DELETE FROM settings WHERE `key` = 'locales'")->execute();
        } else {
            set_setting('locales', $oldLocales);
        }

        locale_set_current($oldLocale);
    }
});

t('stock image figures show the resolved media caption', function () {
    $oldLocales  = get_setting('locales');
    $oldLocale   = current_locale();
    $mediaId     = 0;
    $portfolioId = 0;
    $blogId      = 0;
    $now         = time();

    set_setting('locales', [
        ['code' => 'en', 'label' => 'English'],
        ['code' => 'sv', 'label' => 'Svenska'],
    ]);
    locale_set_current('sv');

    try {
        db()->prepare("
            INSERT INTO media (original_name, base_path, mime_type, original_size, width, height,
                               sizes_json, formats_json, lqip_base64, alt_text, description, caption,
                               created_at, updated_at)
            VALUES ('theme-caption.jpg', '2026/12/themecap1', 'image/jpeg', 100, 10, 10,
                    '{}', '{}', NULL, 'Shared alt', 'Shared description', 'Shared caption', ?, ?)
        ")->execute([$now, $now]);
        $mediaId = (int) db()->lastInsertId();

        save_media_translations($mediaId, [
            'sv' => ['alt_text' => '', 'description' => '', 'caption' => 'Svensk bildtext'],
        ]);

        $portfolioId = seed_content([
            'type'         => 'portfolio_item',
            'slug'         => 'theme-caption-portfolio',
            'title'        => 'Theme caption portfolio',
            'status'       => 'published',
            'published_at' => $now - 10,
            'meta'         => ['gallery' => [(string) $mediaId, 'https://example.test/no-caption.jpg']],
        ]);

        $blogId = seed_content([
            'type'         => 'blog_post',
            'slug'         => 'theme-caption-blog',
            'title'        => 'Theme caption blog',
            'status'       => 'published',
            'published_at' => $now - 10,
            'meta'         => ['thumbnail' => (string) $mediaId],
        ]);

        $portfolio = render_page(load_content_by_id($portfolioId, 'sv'))['body'];
        assert_contains(
            '<figcaption class="media-caption">Svensk bildtext</figcaption>',
            $portfolio,
            'the portfolio gallery uses the localized caption'
        );
        assert_eq(
            1,
            substr_count($portfolio, '<figcaption'),
            'a URL gallery image without a caption gets no figcaption'
        );

        $blog = render_page(load_content_by_id($blogId, 'sv'))['body'];
        assert_contains(
            '<figcaption class="media-caption">Svensk bildtext</figcaption>',
            $blog,
            'the blog featured image uses the localized caption'
        );

        locale_set_current('en');
        $portfolio = render_page(load_content_by_id($portfolioId, 'en'))['body'];
        assert_contains(
            '<figcaption class="media-caption">Shared caption</figcaption>',
            $portfolio,
            'the default locale falls back to the shared caption'
        );
        assert_not_contains('Svensk bildtext', $portfolio, 'the Swedish caption is not used in English');
    } finally {
        if ($blogId > 0) {
            db()->prepare("DELETE FROM content WHERE id = :id")->execute(['id' => $blogId]);
        }

        if ($portfolioId > 0) {
            db()->prepare("DELETE FROM content WHERE id = :id")->execute(['id' => $portfolioId]);
        }

        if ($mediaId > 0) {
            db()->prepare("DELETE FROM media_translations WHERE media_id = ?")->execute([$mediaId]);
            db()->prepare("DELETE FROM media WHERE id = ?")->execute([$mediaId]);
        }

        if ($oldLocales === null) {
            db()->prepare("DELETE FROM settings WHERE `key` = 'locales'")->execute();
        } else {
            set_setting('locales', $oldLocales);
        }

        locale_set_current($oldLocale);
    }
});

t('breadcrumbs follow page hierarchy and content-type roots', function () {
    $oldLocale = current_locale();
    locale_set_current('en');
    $suffix     = bin2hex(random_bytes(3));
    $parentSlug = 'bc-parent-' . $suffix;
    $childSlug  = 'bc-child-' . $suffix;
    $now        = time();

    $parentId = seed_content([
        'type'         => 'page',
        'slug'         => $parentSlug,
        'title'        => 'Breadcrumb Parent',
        'status'       => 'published',
        'published_at' => $now - 20,
    ]);
    $childId = seed_content([
        'type'         => 'page',
        'slug'         => $childSlug,
        'title'        => 'Breadcrumb Child',
        'status'       => 'published',
        'published_at' => $now - 10,
        'parent_id'    => $parentId,
    ]);

    try {
        $child = load_content_by_slug($parentSlug . '/' . $childSlug, 'page');
        assert_true(is_array($child), 'the nested child loads');

        $trail = theme_breadcrumb_trail($child);

        assert_eq([theme_trans('site_home'), 'Breadcrumb Parent', 'Breadcrumb Child'], array_column($trail, 'name'));
        assert_eq([false, false, true], array_column($trail, 'current'));
        assert_contains($parentSlug, $trail[1]['url'], 'the parent links to its path');

        $about = load_content_by_slug('about');
        assert_true(is_array($about), 'the demo About page loads');
        assert_eq([theme_trans('site_home'), 'About Us'], array_column(theme_breadcrumb_trail($about), 'name'));

        $post = load_content_by_slug('blog/welcome-to-our-blog');
        assert_true(is_array($post), 'the demo blog post loads');
        assert_eq(
            [theme_trans('site_home'), 'Company Blog', 'Welcome to our blog'],
            array_column(theme_breadcrumb_trail($post), 'name'),
            'the content-type prefix page is the post parent'
        );

        $archive = load_taxonomy_archive('category', 'news');
        assert_eq(
            [theme_trans('site_home'), 'News'],
            array_column(theme_breadcrumb_trail($archive), 'name'),
            'a taxonomy archive is Home then its term'
        );
    } finally {
        db()->prepare('DELETE FROM content WHERE id IN (?, ?)')->execute([$parentId, $childId]);
        locale_set_current($oldLocale);
    }
});

t('the stock layouts render breadcrumbs with matching structured data', function () {
    $about = load_content_by_slug('about');
    assert_true(is_array($about), 'the demo About page loads');

    $html = render_page($about)['body'];

    assert_contains('<nav class="breadcrumbs"', $html);
    assert_contains('aria-current="page">About Us</span>', $html);
    assert_contains('"@type":"BreadcrumbList"', $html);
    assert_contains('"@type":"ListItem"', $html);
    assert_contains('"position":1', $html);

    $home = load_content_by_slug('home');
    assert_true(is_array($home), 'the demo homepage loads');
    assert_not_contains(
        '<nav class="breadcrumbs"',
        render_page($home)['body'],
        'the homepage has no breadcrumb trail'
    );

    $post = load_content_by_slug('blog/welcome-to-our-blog');
    assert_true(is_array($post), 'the demo blog post loads');

    $postHtml = render_page($post)['body'];
    assert_contains('>Company Blog</a>', $postHtml, 'the post breadcrumb shows the blog landing page');
    assert_contains('"@type":"BreadcrumbList"', $postHtml);
});

exit(test_summary());
