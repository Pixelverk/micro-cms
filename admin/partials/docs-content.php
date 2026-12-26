<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Documentation content
|--------------------------------------------------------------------------
| Plain PHP arrays: no build step, no markdown parser, no extra files to keep
| in sync. Each section is a title plus a list of blocks.
|
| Block shapes:
|   ['p'  => 'paragraph']
|   ['h'  => 'sub-heading']
|   ['ul' => ['item', 'item']]
|   ['code' => 'snippet']
|   ['table' => ['Heading' => 'cell', ...]]
|
| Rendered by admin/docs.php. Keep every entry short and task-shaped.
*/

function docs_content(): array
{
    return [
        'editor' => [
            'label' => 'Editor guide',
            'intro' => 'Everything you need to publish content, without touching code.',
            'sections' => [
                'Getting around' => [
                    ['p' => 'The sidebar is the map of the admin: Welcome, Content, Collections (your taxonomies — Categories and Tags by default), Forms, Site (media, menus, redirects), Reports (analytics, activity, health), System (settings, users, utilities, updates, and Go live while the site is local) and Help (documentation). Anything your role cannot use is hidden, and a group disappears when it has nothing left to show.'],
                    ['p' => 'The sidebar brand names the site you are editing, and the browser tab uses the same site title.'],
                    ['p' => 'The top bar names the page you are on. On the right are a link to the live site, the help button, the light/dark switch, and your account. In the content editor, Preview and Save sit at the top right of the canvas, above the preview.'],
                    ['p' => 'On a narrow screen the sidebar becomes a drawer: press Edit page above the canvas to open it. Device and zoom controls sit in the canvas bar.'],
                ],
                'Creating and editing content' => [
                    ['p' => 'Open Content, choose the type (Page, Blog Post, Portfolio Item), then Add. The editor is a live canvas of the page with a sidebar of panels. The canvas updates as you type; nothing is written until you save.'],
                    ['ul' => [
                        'The sidebar opens on a menu: Page, SEO, Versions, Sections and Add section for an assembled page. The page card carries the visit link and status, and Back to content sits at the bottom. A written type opens Content; the back link at the bottom of a panel reaches Page, SEO and Versions.',
                        'Title and Slug: the slug is the URL. It is generated from the title but you can adjust it.',
                        'Sections: click a section on the canvas or in the list, then edit its fields. Drag the handle in the list or on the section toolbar to reorder it; the up/down buttons do the same from the keyboard.',
                        'Add section opens the library dialog. Search or browse, choose a card, then press Add section. Choosing a card only selects it; it is not inserted until you press Add. The dialog says whether it goes after the selected section or last on the page.',
                        'Content and Design: Content edits the component fields. Design sets an optional theme variant; Advanced within Design holds extra CSS classes and an HTML id for developers; ids must be unique on the page.',
                        'Nested components: some components accept children. Add them in the parent section, as before.',
                        'Taxonomies: every taxonomy the theme offers this content type appears in the Page panel, by name. One may allow several terms (Tags) and another only one (Category).',
                        'Parent: nest a page under another to build a URL like /services/consulting/.',
                        'Images: a Blog Post has a Featured image, and a Portfolio Item also has a Gallery. Pick from the media library, or paste a full URL.',
                    ]],
                    ['p' => "Clear removes the selected image. A section image falls back to the placeholder box; a featured image or gallery row simply becomes empty. A gallery keeps the order you add images in, and removing a row takes that image out."],
                    ['p' => 'With more than one language enabled, the content, taxonomy, media and menu editors use language tabs. The default language is always one of the tabs. A saved translation can be removed with Delete translation after confirmation; its old URL redirects to the fallback page or archive.'],
                    ['p' => 'Save at any time. Nothing is live until the status is Published.'],
                ],
                'Drafts, scheduling and preview' => [
                    ['p' => 'The Status menu decides who can see the content:'],
                    ['table' => [
                        'Draft' => 'Only you and other signed-in editors.',
                        'Scheduled' => 'Hidden until the date and time you choose, then published automatically.',
                        'Published' => 'Live on the site.',
                        'Archived' => 'Kept in the admin but hidden from visitors.',
                    ]],
                    ['p' => 'Use Preview to see the real page as it will look, including unpublished changes. Preview pages are never cached and never indexed, so you can share the link with a colleague.'],
                    ['p' => 'While you edit, the CMS autosaves a draft about once a minute. If the tab closes, the next visit offers the draft back into the editor; saving is still what updates the page.'],
                    ['p' => 'Publishing is blocked while a required component field is empty: the save is kept as a draft and the Pre-publish checklist shows what is missing. Missing image descriptions, dead links and a missing meta description only warn.'],
                    ['p' => 'If your role is Author you can write and preview drafts, but an editor or administrator has to publish them.'],
                ],
                'Versions and undo' => [
                    ['p' => 'Every meaningful save stores the previous version. Open History from the editor to see what changed, compare any two versions — or a version with the current state — and restore one.'],
                    ['p' => 'The compare view shows a line-by-line diff of the title, status, layout, metadata and components, so you can see exactly which values changed before restoring.'],
                    ['p' => 'Restoring is safe: the state you replace is itself saved to history first, so a restore can be undone.'],
                ],
                'Deleting and restoring' => [
                    ['p' => 'Deleting moves an item to the trash instead of removing it. It leaves the site and the Content list, keeps its version history, and can be brought back from the Trash tab.'],
                    ['p' => 'Trashed items are purged automatically after a while — 30 days by default, see trash.retention_days in config.php. "Delete permanently" in the Trash tab removes one item immediately, and Utilities → Clear Trash empties the whole trash at once. Trashing a page also trashes the pages nested under it.'],
                    ['p' => 'Utilities → Clear Trash cannot be undone. Other site-wide actions that remove or replace data sit in the Danger zone with red buttons; per-row backup deletion and the media scan repair keep their own confirmations.'],
                    ['p' => 'Two Utilities cards, under Checks, check for rot without changing anything: Media library compares the library with the files on disk, and Broken links checks every internal link in published content against the site. Each opens its report in a dialog, and only the media scan offers a repair — it removes a folder only when no library row and no content reference it.'],
                ],
                'Media' => [
                    ['p' => 'Upload images, PDFs or video in Media. Give each image alt text so it is accessible and searchable, plus an optional caption for layouts that display one.'],
                    ['p' => 'Uploads are automatically resized into several widths and converted to WebP where possible, with a JPEG or PNG fallback. The original is kept as well.'],
                    ['p' => 'Selecting a file opens an inspector on the right: the preview, its name, size and upload date, crop/rotate/flip controls with a focal point, the shared alt text, description and caption, and an optional replacement file. Saving an edit rebuilds the generated variants; replacing the file resets the transform. With more than one language enabled, language tabs switch between the shared values and each translation; blank translation fields fall back to the shared value, and rendered image alt text and captions follow the current page language.'],
                    ['p' => 'Choose size/format lists every stored variant with its pixel dimensions, so you can pick the right one before pressing Copy URL. The URL goes on the clipboard ready to paste into content or a template.'],
                    ['p' => 'Deleting a file that content still uses would break that content, so the confirmation names what uses it — content, site settings and menus — before anything is removed. Media has a search box for finding a file by name, alt text, description or caption.'],
                    ['p' => 'Utilities → Media library compares the library with storage/media and reports files with no row and rows with no file. It is a scan, not a cleanup: only the repair button removes anything, and it keeps a folder that content, settings or a menu still references.'],
                    ['p' => 'Authors may pick from the media library but cannot upload or delete.'],
                ],
                'Bulk actions' => [
                    ['p' => 'Tick the boxes on the left of the content list to reveal a toolbar. You can publish, draft, archive, delete, clear cache, or add and remove a taxonomy term across the whole selection at once.'],
                    ['p' => 'The media library works the same way: tick files and delete them together. Deleting media is permanent, so it asks once before removing anything.'],
                    ['p' => 'Taxonomies are managed the same way, with delete as the only bulk action: tick the terms on their list and remove them together. The content that used them is kept and simply loses the term.'],
                    ['p' => 'Authors can only bulk-edit their own items; anything else is skipped and reported.'],
                ],
                'Finding things' => [
                    ['p' => 'The site search covers titles and body text. In the admin, the content list has its own search box, and the status tabs above it filter by draft, scheduled, published, archived or trashed.'],
                    ['p' => 'Media has a search box, and the activity log can be filtered by action, object, author, period and free text.'],
                    ['p' => 'Documentation has a filter of its own; typing in it hides every section that does not match.'],
                ],
                'Activity log' => [
                    ['p' => 'More → Activity log shows who changed what, when. Entries are written automatically and cannot be edited.'],
                ],
                'Menus' => [
                    ['p' => 'A menu is a list of links — your content, an archive, or a custom URL — that the theme can print in a location such as the main navigation or the footer.'],
                    ['p' => 'Open Menus and pick the menu you want from the dropdown at the top of the sidebar. Choosing "New menu" clears the selection so the next save creates one; name it in the Menu Label field.'],
                    ['p' => 'Tick the locations the menu should fill. A location holds one menu at a time, so ticking one that already has a menu moves it here, and unticking releases it.'],
                    ['p' => 'Add items from the sidebar: choose a type (pages, blog posts, portfolio items, taxonomy archives), then the item itself, and the row shows the URL it will use. Custom URLs are typed by hand instead. Every item has a label, a target (same tab or new tab) and an eye button that hides it — the eye is struck through while it is hidden. With more than one language, the Label language tabs above the list choose which language’s label each item shows. Drag a row anywhere except its fields and buttons to reorder, and use the child action to nest an item under the one above it — one level deep.'],
                    ['p' => 'A link to content is stored as a reference, so renaming a page moves its menu link with it. Hiding an item takes its children off the site too, while both stay in this editor. An item whose page was deleted, trashed or unpublished is marked as broken, and renders as plain text on the site rather than a dead link.'],
                    ['p' => 'Deleting a menu leaves its locations empty until another menu is assigned to them.'],
                ],
                'Forms' => [
                    ['p' => 'Forms are created and edited under Forms → Manage forms. The theme controls where a form appears and how it looks; you control its fields. A fresh install starts with the theme\'s seed forms, and they can be edited like any other form.'],
                    ['ul' => [
                        'Create a form, give it a name and a fixed key, then add, remove and order its fields.',
                        'Each field has a label, type, required switch, optional help text and, for dropdowns and radio buttons, options. Options are one per line as value: Label.',
                        'Field keys are generated from labels and stay fixed, so earlier submissions keep their data.',
                        'Email notifications can be turned off for a form. When it is on, Send notifications to sets the recipients; leave that blank to use the contact email in Settings.',
                        'Store submissions keeps messages in the Forms inbox. Deleting a form keeps its submissions.',
                        'Send an auto-reply emails a confirmation to the first email address in a valid submission. Set its subject and message per form; replies go to the form\'s notification address.',
                        'When more than one language is enabled, the form editor has language tabs for the form name, field labels, help text, option labels, and auto-reply subject and message. Blank translations fall back to the default language.',
                        'The theme owns the form section and its layout. In the shipped theme the contact section lists every saved form; the newsletter signup uses the newsletter form.',
                    ]],
                ],
                'Settings' => [
                    ['p' => 'Settings is grouped into Site, Email, Media and Advanced. The sticky section toolbar jumps to each group and keeps Save Changes visible while you scroll. With more than one language, Site, Site title and SEO, Consent and Maintenance use language tabs; blank overrides fall back to the shared value. URL prefixes also use language tabs and can differ by language.'],
                    ['p' => 'Site URL matters most: set it to the site\'s real address so canonical URLs, the sitemap and social sharing are correct. Leave it blank and the CMS works it out from the request.'],
                    ['p' => 'Business details holds the public phone, postal address, profile URLs and opening hours used in the homepage Organization/LocalBusiness entity and article publishers. Leave fields blank when the business does not publish them. Opening hours use one range per line, e.g. Mo-Fr 09:00-17:00 with Mo–Su day codes; they are emitted only when the theme chooses a LocalBusiness type.'],
                    ['p' => 'Change a URL prefix only on a site that is not yet public, or with redirects ready: existing links to the old paths will break.'],
                    ['p' => 'Email chooses between the host\'s PHP mail() and SMTP. The SMTP password is stored in the database and is included in a full backup, so keep backups safely. Send test email uses the saved settings.'],
                    ['p' => 'Backups sets a local backup schedule (off, daily or weekly) and how many to keep. Backups run on public requests, so a busy site triggers them and a dormant site waits; only the newest configured number are kept.'],
                    ['p' => 'Custom code and custom CSS are written into every public page exactly as typed, so treat them as trusted-admin-only input. Saving settings clears the page cache.'],
                    ['p' => 'Consent holds the scripts that load only after a visitor accepts, plus the bar message, Accept and Decline labels, policy link text and URL, Cookie settings link label, and the Show consent bar switch. Put third-party tracking or marketing in the consent-gated Header and Footer fields; the unconditional Header and Footer scripts above still load for everyone. The bar is active when a gated script exists and the switch is on. Accept and Decline set a one-year first-party cookie, and the footer Cookie settings link reopens the bar. The banner wording, labels and policy URL follow the page language, with the shared value as fallback; the gated scripts and Show consent bar switch are shared by all languages.'],
                ],
                'SEO and sharing' => [
                    ['p' => 'The SEO & Social panel on each item controls the browser title, the description search engines show, the canonical URL, and the image and text used when the page is shared. Leave a field blank to inherit a sensible default.'],
                    ['p' => 'The panel previews itself: a search result and a social card, showing the title, description and image a crawler would actually get, fallbacks included. It follows the fields as you type.'],
                    ['p' => "Author is the writer shown on a post and in the article metadata search engines read. Twitter/X creator is the writer's own handle, for when that is not the site account in Settings."],
                    ['p' => 'Site-wide defaults for the title suffix, the social image and the Twitter/X handle live under Settings → SEO and social. Anything set on an item overrides them. The site title, description, title suffix and default social image live under Settings → Site title and SEO, with tabs for each language and the default language as the shared fallback.'],
                ],
            ],
        ],

        'developer' => [
            'label' => 'Theme developer guide',
            'intro' => 'How to build a theme and its components for this CMS.',
            'sections' => [
                'The rules' => [
                    ['ul' => [
                        'Procedural PHP only. No classes, no framework, no composer.',
                        'No build step. No bundler, no npm, no CDN. Vendor anything third-party locally.',
                        'All output is HTML rendered from the database on request.',
                    ]],
                ],
                'Folder layout' => [
                    ['code' => "theme/\n  theme.php          manifest: layouts, content types, assets\n  layouts/           page wrappers (default, blog, search, …)\n  components/        one file per component\n  partials/          shared PHP/CSS includes\n  lang/              interface strings (one <locale>.php file per locale)\n  assets/            css, js, images, vendored libraries"],
                    ['p' => 'Content, users and settings live in SQLite under storage/. Core code is in core/ — you should rarely need to change it.'],
                ],
                'The theme manifest' => [
                    ['p' => 'theme/theme.php returns an array declaring what the theme supports:'],
                    ['code' => "return [
    'name' => 'My Theme',
    'schema' => true,
    'layouts' => ['default' => 'Default', 'blog' => 'Blog Post'],\n    'headers' => ['site-header' => 'Default Header'],\n    'footers' => ['site-footer' => 'Default Footer'],\n    'defaults' => ['layout' => 'default', 'header' => 'site-header', 'footer' => 'site-footer'],\n    'menu_locations' => ['main' => 'Main Menu', 'footer' => 'Footer Menu'],\n    'content_types' => [\n        'page' => [\n            'label' => 'Page',\n            'default_layout' => 'default',\n            'available_components' => ['hero-section', 'cta-section'],\n            'url_prefix' => '',\n        ],\n        'blog_post' => [\n            'label' => 'Blog Post',\n            'available_components' => ['quill-editor'],\n            'editor' => 'rich-text',\n            'url_prefix' => 'blog',\n        ],\n    ],\n    'form_types' => [ /* seed defaults for the admin */ ],\n    'styles' => ['utilities.css', 'style.css'],\n    'scripts' => [['src' => 'main.js', 'defer' => true]],\n    'icons' => ['favicon' => 'favicon.ico', 'app' => ['icon-192.png', 'icon-512.png']],\n];"],
                    ['p' => 'Content types drive the admin: the sidebar, the component library and URL prefixes all come from here. The type\'s url_prefix is the shared fallback; Settings → URL prefixes can override it for each enabled language.'],
                    ['p' => "A content type that is written rather than assembled adds 'editor' => 'rich-text'. The editor then shows the type's one rich-text component (the first in available_components whose schema has a quill field) as a single field, with no component list and nothing to add; the stored body is the same one-component list. The default when the key is absent is 'components', the component editor."],
                    ['p' => "schema => true emits JSON-LD structured data in the head; an array can map site_type, content_types and layouts to schema.org types (a layout mapping wins over a content type), and false or an omitted key emits none. The homepage also gets the site entity (Organization by default, or the declared site_type) and a WebSite node; its logo, description, contact data, address, profile URLs and LocalBusiness opening hours come from Settings. icons.favicon and icons.logo are the fallbacks for the matching Settings fields."],
                    ['p' => "meta.theme_color is the colour a phone browser tints its chrome with, and meta.background_color the splash colour an installed site starts from; Settings can override the first. meta.theme_color_dark adds a dark-scheme variant when set."],
                    ['p' => "icons.app lists the square PNGs an installed site uses: the manifest offers them and the largest is the apple touch icon. An uploaded logo or favicon takes their place when Settings has one, so a theme only needs these as its fallback."],
                    ['p' => "/site.webmanifest is served from the site title, description, language, direction, colours and icons, so there is no manifest file to keep in step with Settings. A static export writes it and robots.txt out as files."],
                    ['p' => "A content type can also declare the images an editor may set. Each key becomes a field in the editor's Images panel and is stored in the item's meta array, so a layout reads it back as \$page['meta'][key]:"],
                    ['code' => "'images' => [\n    'thumbnail' => ['label' => 'Featured image'],\n    'gallery'   => ['label' => 'Gallery', 'multiple' => true],\n],"],
                    ['p' => "A value is a media id or an absolute URL. Render it with render_image(), which turns a media id into a responsive picture() and anything else into a plain img."],
                    ['p' => "Other meta keys the layout reads are declared under fields, and appear in the editor's Details card. A field uses the same vocabulary as a component schema: text, textarea, url, email, number, checkbox, select (with options) and media (one media-library image). url, email, number and select values are checked on save."],
                    ['code' => "'fields' => [\n    'project_url' => ['type' => 'url', 'label' => 'Project link', 'help' => 'Where \"View project\" points.'],\n    'excerpt'     => ['type' => 'textarea', 'label' => 'Excerpt', 'max' => 200],\n],"],
                    ['p' => "Both land in the item's meta array, so a layout reads them the same way: \$page['meta']['project_url']."],
                    ['p' => "Taxonomies are declared at the top level under taxonomies. Core ships category and tag, so the key only needs the ones you add or override: url_prefix is the default archive path segment, url_prefixes can give per-locale theme defaults, multiple says whether an item may carry several terms, and layout is the archive layout (taxonomy when absent). Settings → URL prefixes can override the effective prefix for any enabled locale."],
                    ['p' => 'The stock archive layouts render a term\'s localized description under the archive header when it is set.'],
                    ['code' => "'taxonomies' => [\n    'topic' => ['label' => 'Topic', 'url_prefix' => 'topic', 'url_prefixes' => ['sv' => 'amne'], 'multiple' => true, 'layout' => 'taxonomy'],\n],"],
                    ['p' => "A content type lists the taxonomies its editor offers under taxonomies; a type with none shows no taxonomy controls. Terms are shared, so every type that lists a taxonomy can pick any of its terms. Read an item's terms with content_taxonomies(\$page)[name], and link a term with taxonomy_url(name, slug, locale). Terms carry name, description and slug per locale; an untranslated locale falls back to the base term with noindex."],
                    ['p' => "defaults is the last fallback for a page's layout, header and footer: the page's own value wins, then the content type, then the settings, then this. Everything the manifest names — layouts, headers, footers, components, child names, styles, scripts, icons, taxonomies, structured-data mappings and form fields — is checked on the Health page, which reports anything that does not resolve."],
                ],
                'Writing a component' => [
                    ['p' => 'A component is a single file in theme/components/ that returns an array. The render function receives props, the page, and the collected CSS/JS arrays.'],
                    ['code' => "<?php\nreturn [\n    'label' => 'Call To Action',\n    'description' => 'A closing call to action on a dark band.',\n    'schema' => [\n        'title' => ['type' => 'text', 'label' => 'Title', 'default' => 'Hello'],\n        'body'  => ['type' => 'quill', 'label' => 'Body'],\n    ],\n    'children' => 'none',\n    'allowed_children' => [],\n    'css' => <<<CSS\n.cta { padding: 3rem 2rem; text-align: center; }\nCSS,\n    'js' => <<<JS\n// runs after DOMContentLoaded\nJS,\n    'render' => function (array \$props, array \$page, array &\$collectedJs = [], array &\$collectedCss = []) {\n        \$title = \$props['title'] ?? '';\n        ?>\\n        <section class=\"cta\"><h2><?= e(\$title) ?></h2></section>\n        <?php\n    },\n];"],
                    ['ul' => [
                        "label is the component's name in the editor; description is the one line the Add section dialog shows under it",
                        "a preview image at theme/assets/previews/<component>.<ext> is what the Add section card shows; without one the card is a neutral placeholder",
                        "schema field types: text, textarea, number, color, checkbox, url, email, select, quill, image, icon",
                        "a field may declare 'span' => 'third' or 'half' to share the editor row; a field with no span takes the whole row, the same as 'span' => 'full'",
                        "an image field gets the media-library picker; render its value with render_image(\$props['image'] ?? '', ['class' => 'img-fluid']) so a media id and a URL both work",
                        "an icon field opens an icon browser built from theme/assets/icons/; render its value with theme_icon(\$props['icon'] ?? ''), which inlines the SVG and returns nothing for a name the theme does not ship",
                        "an image field's default fills a new component and comes back when the editor clears the field; ':placeholder' is the value that means the CMS's placeholder box, and 'ratio' in the attrs says what shape it is",
                        "a field named 'menu' is filled with the theme's menu_locations, so the editor picks a menu slot (see Menus below)",
                        "an optional 'variants' key (key => label) adds choices to the section's Design tab; style them through the public .cms-variant-<key> wrapper",
                        "children: 'none', 'any', or 'some' with allowed_children listing permitted types",
                        "css and js ship only on pages that use the component",
                        "an optional 'structured_data' closure adds this component's JSON-LD for each rendered instance",
                        'always escape output with e()',
                        'read optional props defensively: $props["x"] ?? ""',
                        'required => true is enforced when publishing: the missing value blocks the publish and the save is kept as a draft',
                    ]],
                ],
                'Structured data' => [
                    ['p' => 'theme/theme.php schema chooses the page-level types and the homepage entity type. A component adds embedded Product, Review, Offer, FAQ and similar markup by returning a structured_data closure from its component file.'],
                    ['p' => 'Article-like mapped types (Article, BlogPosting, NewsArticle and similar) also get headline, publisher, mainEntityOfPage, author, dates, articleSection and keywords from core.'],
                    ['code' => "'structured_data' => function (array \$props, array \$page): ?array {\n    return [\n        '@type' => 'Product',\n        'name'  => (string) (\$props['name'] ?? ''),\n        'offers' => [\n            '@type'         => 'Offer',\n            'price'         => (string) (\$props['price'] ?? ''),\n            'priceCurrency' => 'SEK',\n        ],\n    ];\n},"],
                    ['ul' => [
                        'returns one node, a list of nodes, or null; core adds @context and emits it with the page JSON-LD',
                        'runs only for components that render; editor previews never collect it',
                        'the stock breadcrumbs component reads theme_breadcrumb_trail() and contributes a BreadcrumbList only on layouts that render it',
                        'the stock theme marks blog posts as BlogPosting, portfolio items as CreativeWork, team members as Person, and services sections as one Service per card',
                        "only mark up visible content; reviews and ratings must be genuine, and Google does not show self-review snippets for a business's own Organization or LocalBusiness page",
                    ]],
                ],
                'Helpers available to themes' => [
                    ['table' => [
                        'e($text)' => 'Escape HTML output',
                        'url($path)' => 'Site URL honouring subfolder installs',
                        'asset($path)' => 'Theme asset URL',
                        'theme_icon($name)' => 'Inline SVG icon from theme/assets/icons/',
                        'theme_icons()' => 'Every icon the theme ships, sorted',
                        'theme_trans($key, $replace = [])' => 'Theme interface text; falls back to the default locale, then the key',
                        'theme_content_type_label($type)' => 'A content type label: theme-language key, then the manifest label',
                        'theme_form_field_label($formType, $field, $fallback)' => 'A form field label with the theme-language override',
                        'theme_form_option_label($formType, $field, $option, $fallback)' => 'A form option label with the theme-language override',
                        'load_content_by_slug($slug)' => 'Load a page by its URL path',
                        'load_content_by_id($id)' => 'Load a page by id',
                        'list_content($type, $filters)' => 'List items of a type',
                        'list_recent_content($type, $n)' => 'Recent published items for loops',
                        'picture($mediaId, $attrs)' => 'Responsive <picture> element',
                        'render_image($value, $attrs)' => 'An image: a media id or a URL',
                        'media_with_locale($media, $locale = null)' => 'A media row with the locale alt text, description and caption overlaid',
                        'media_caption($value, $locale = null)' => 'The resolved caption for an image value',
                        'resolve_image_value($value, $width)' => 'The same value as a URL, for og:image or a CSS background',
                        'media_url($id, $width)' => 'URL for any uploaded file',
                        'settings' => 'load_settings() / get_setting(key)',
                        'localized_setting($key, $locale = null, $default = null)' => 'A site setting in a locale, falling back to the shared value',
                        'locale_direction($locale = null)' => 'The current or given locale writing direction, rtl or ltr',
                        'format_date($ts, $format = null)' => 'Date using the locale date format and the site timezone',
                        'site_timezone()' => 'The timezone chosen in Settings',
                        'site_logo_url() / site_favicon_url()' => 'Logo and favicon: Settings value, then the theme manifest',
                        'component($name, $props, $page)' => 'Render one component',
                        'theme_breadcrumb_trail($page)' => 'The breadcrumb trail for the current page or archive',
                        'locale_form_submit_url($locale = null)' => 'The public form endpoint for a locale',
                    ]],
                ],
                'Forms' => [
                    ['p' => 'Forms are site data: Forms → Manage forms creates and edits them, and the runtime fields live in form_definitions. The installer copies the manifest\'s form_types into that table and validates each definition; after that, editing the manifest does not change an installed form. A theme still owns the form section and its layout.'],
                    ['p' => 'theme/partials/form.php resolves the slug with form_definition() and renders the saved fields, help text, honeypot, token and submit handling, in stacked (a card with floating labels) or inline (a signup row) variants. The contact section offers every saved form through form_type_options() in its form_type schema field; a theme section can offer that picker or hard-code a slug.'],
                    ['p' => 'Public forms post to the locale-prefixed endpoint, so validation and endpoint errors follow the page language. For a translated language, saved translations are used for field labels and options; without one, the theme\'s form_<formType>_<field>_label and form_<formType>_<field>_<option>_label keys apply, then the saved default-language label. Notification emails, the inbox and the CSV use the saved default-language labels.'],
                    ['code' => "// theme/theme.php: starting definitions for a fresh install\n'form_types' => [\n    'contact' => [\n        'label' => 'Contact',\n        'fields' => [\n            'name'    => ['type' => 'text', 'label' => 'Your name', 'required' => true],\n            'email'   => ['type' => 'email', 'label' => 'Email address', 'required' => true],\n            'message' => ['type' => 'textarea', 'label' => 'Message', 'required' => true],\n        ],\n        'store_submission' => true,\n    ],\n],\n\n// theme/components/contact-section.php\n'form_type' => [\n    'type' => 'select',\n    'label' => 'Form Type',\n    'options' => form_type_options(),\n],"],
                    ['ul' => [
                        'field types: text, textarea, email, tel, url, number, select, radio, checkbox',
                        'a field label is required when a form is saved, seeded or imported',
                        'select and radio require options as value => label',
                        'max bounds a text or textarea value (500 and 5000 by default)',
                        'notification recipients are set per form in the admin; a blank list falls back to the contact email in Settings. notifications_enabled => false turns email off for that form',
                        'store_submission => false validates and emails without keeping the submission',
                        'auto_reply_enabled, auto_reply_subject and auto_reply_body seed an auto-reply to the first submitted email address; absent fields leave it off',
                    ]],
                ],
                'Theme interface strings' => [
                    ['p' => 'theme/lang/<locale>.php returns an array of key => text. theme_trans($key, $replace = []) uses the current locale file, falls back to the default locale file and then the key, and replaces :name placeholders longest-name first. Keep component labels, schema labels and default prop values in the component.'],
                    ['code' => "<?php\n// theme/lang/en.php\nreturn [\n    'pager_next' => 'Next',\n    'pager_page_of' => 'Page :page of :pages',\n];"],
                    ['p' => 'Manifest labels can be localized with content_type_<type>_label, form_<formType>_<field>_label and form_<formType>_<field>_<option>_label; a content type falls back to its manifest label, and a form field or option falls back to its saved admin label. The search results layout and shared form partial use these keys; a saved form translation takes precedence for its language.'],
                    ['p' => 'The shipped header renders a language switcher with page_locale_alternates($page) when more than one locale is enabled. Labels come from Settings; a locale without a translation still links to its fallback URL. Content pages, the locale home, taxonomy archives, search results and 404 pages all get the switcher; search links keep the query and filters.'],
                ],
                'Consent bar' => [
                    ['p' => 'When consent gating is active, core renders a consent bar on public pages after the layout. The markup is part of both cache variants; the core script shows it when no valid choice is stored, and the optional scripts are inserted server-side only after acceptance.'],
                    ['p' => 'The shipped theme overrides the bar in theme/partials/consent-bar.php; core falls back to a minimal bar when the partial is missing. The partial receives $bannerText, $acceptLabel, $declineLabel, $policyLabel and $policyUrl from Settings. Keep data-cms-consent-bar, the hidden attribute and the data-consent-choice buttons; the core script uses them.'],
                    ['p' => 'The footer opener comes from consent_preferences_button(). It returns a button with data-cms-consent-open while gating is active and nothing otherwise; the core script reopens the bar. The shipped footer skips it in the editor preview. Bar CSS ships from core; the shipped theme adjustments are in theme/assets/style.css. Wording and labels are Settings values, not theme language strings.'],
                ],
                'Layouts' => [
                    ['p' => 'A layout receives $page, $headerComponent, $footerComponent and the CSS/JS arrays by reference. It renders the header, the main content, then the footer:'],
                    ['code' => "<?php\ncomponent(\$headerComponent, [], \$page, \$collectedJs, \$collectedCss);\n\necho '<main>';\nrender_components(\$page['components'], \$page, \$collectedJs, \$collectedCss);\necho '</main>';\n\ncomponent(\$footerComponent, [], \$page, \$collectedJs, \$collectedCss);\n\n// Add layout-specific CSS (shipped only on pages using this layout):\nrequire theme('partials/taxonomy-archive.css.php');"],
                ],
                'The default theme as an example' => [
                    ['p' => 'The theme that ships with the CMS is the worked example. It mirrors the Start Bootstrap "Modern Business" reference page for page, and its demo lives in theme/demo/content.json and theme/demo/settings.json rather than in code.'],
                    ['table' => [
                        'index.html' => '/ — home: hero, features, testimonial, blog preview',
                        'about.html' => '/about/ — hero, feature rows, team',
                        'pricing.html' => '/pricing/ — pricing plans',
                        'faq.html' => '/faq/ — FAQ accordion',
                        'contact.html' => '/contact/ — the contact form',
                        'blog-home.html' => '/blog/ — featured post, news list, stories',
                        'blog-post.html' => '/blog/welcome-to-our-blog/ — a written post',
                        'portfolio-overview.html' => '/portfolio/ — the project grid',
                        'portfolio-item.html' => '/portfolio/project-one/ — one project',
                    ]],
                    ['p' => 'The demo also carries pages the reference has no counterpart for: /services/, /privacy/, the 404 page, and /landing/, which is the only page using the landing layout — a page with no header or footer. Between them and the search route, every layout the manifest declares renders when the demo is installed, and the demo taxonomy terms are what make the blog archive and the generic taxonomy archive reachable: drop them and those two layouts have no page to appear on.'],
                    ['p' => 'A new install can import the demo; Utilities → Import with the file field left empty puts it back after experimenting. Both files are written by the package exporter, so a demo can never contain something an import could not reproduce.'],
                    ['p' => 'Blog comments are deliberately out of scope: the reference\'s post comments have no CMS counterpart, so nothing in this theme renders them. Do not go looking for the missing component.'],
                ],
                'Menus' => [
                    ['p' => 'menu_locations in the manifest declares every place a menu can appear. It is the single source of truth: the admin menu page lists these slots, and a component references one of them.'],
                    ['p' => 'A component declares a menu slot with a field named menu. The editor fills its options from menu_locations, so the theme author keeps only the default:'],
                    ['code' => "// theme/components/site-header.php\n'schema' => [\n    'menu' => ['type' => 'select', 'label' => 'Menu slot', 'default' => 'main'],\n],\n\n// in the render function\n\$menu = get_menu_for_location((string) (\$props['menu'] ?? 'main'));\nforeach (\$menu['items'] as \$item) { /* … */ }"],
                    ['p' => 'The editor can then point the component at any declared slot, and a slot nobody assigned renders nothing. Assign menus to slots under Menus in the admin.'],
                    ['p' => 'get_menu_for_location() hands back items that are ready to render. Each is type, label, slug, target, hidden and children, plus two keys the resolver adds: url (empty when the link no longer resolves) and broken. type is a content type key, url for a hand-written link, or taxonomy for an archive (with the taxonomy named in its own key). Items may also carry a labels map keyed by locale; the resolver puts the current locale label in label and falls back to the base label.'],
                    ['code' => "foreach (\$menu['items'] as \$item) {\n    echo '<a class=\"nav-link' . (!empty(\$item['active']) ? ' active' : '') . '\"'\n       . ' href=\"' . e(\$item['url']) . '\"'\n       . (!empty(\$item['current']) ? ' aria-current=\"page\"' : '') . '>'\n       . e(\$item['label']) . '</a>';\n}"],
                    ['ul' => [
                        'content_id is how a content link survives a rename: the id resolves to the row\'s current path, and the stored slug is the fallback for items written before ids existed',
                        'hidden prunes the whole branch before the items reach the component',
                        'active marks the page you are on and every item it sits under; current marks the exact page, which is what aria-current belongs on',
                        'an item with no url is broken — render it as text, not as a link',
                        'content_url(\$row) builds any content URL from its type prefix and parents; use it instead of assembling one by hand',
                        'a package never carries content_id: export strips it and import resolves it again from the slug, so a menu from another site points at this one\'s pages',
                        'menu item labels travel keyed by locale, and the resolver shows the current locale label',
                    ]],
                ],
                'Styling' => [
                    ['ul' => [
                        'utilities.css is the shared class layer (grid, spacing, cards, buttons). Its class names are a public API.',
                        'style.css holds design tokens and theme-wide rules.',
                        'Everything specific to one component belongs in that component\'s css block.',
                        'Component CSS is injected after the shared layer so it can override it; custom CSS from Settings comes after that, so an operator can override the theme without editing it.',
                    ]],
                ],
                'Caching' => [
                    ['p' => 'Rendered pages are cached as HTML under storage/cache. Saving content clears the cache for that item and regenerates the sitemap.'],
                    ['p' => 'Drafts, previews, search results, taxonomy archives and anything rendered for a signed-in user are never cached.'],
                ],
                'Responses the theme does not render' => [
                    ['p' => 'A few responses bypass the theme on purpose, so a theme cannot style them:'],
                    ['ul' => [
                        'Maintenance mode answers with a standalone 503 page while the public site is closed; its title and message follow the requested language.',
                        'A database the CMS cannot upgrade shows its own explanatory page.',
                        'When no 404 page exists, core/components/404.php renders. Override it with your own components/404.php, or by giving a page the slug 404.',
                    ]],
                ],
                'Adding an admin language' => [
                    ['p' => 'Admin strings live in admin/lang/. Copy en.php, translate the values, and add the language to admin_languages() in core/modules/platform/i18n.php. Every string is fetched with admin_trans(key). Right-to-left codes such as ar or he automatically get dir="rtl" on admin pages and mirror the admin layout; add an uncommon RTL code to language_direction() as well.'],
                    ['p' => 'Keys are short and descriptive: area_element, such as nav_dashboard, trash_move or settings_site_title_help. The area names the screen (nav, common, content, editor, versions, settings …) and the element names the string. Both files must carry the same keys; a missing one falls back to the key itself.'],
                ],
                'The admin UI' => [
                    ['p' => 'admin/assets/style.css is the only admin stylesheet, and it is the single source of styling. Two rules the test suite enforces: every class used in admin markup must be defined there, and nothing is styled inline — neither style blocks in a page nor style attributes on an element.'],
                    ['p' => 'Colour, spacing, radii and shadows are CSS custom properties in :root, with html.dark overriding the whole ramp. A component reads a token rather than a literal colour, so a palette change is a change in one block.'],
                    ['code' => ":root {\n    --surface: #ffffff;\n    --surface-muted: #f9fafb;\n    --text: #1f2937;\n    --text-muted: #626d7d;\n    --border: #e5e7eb;\n    --primary: #00796b;\n    --primary-contrast: #ffffff;\n    --radius-md: 8px;\n    --shadow-sm: 0 1px 2px rgba(15, 23, 42, 0.06);\n}\n\nhtml.dark {\n    --surface: #0f172a;\n    --text: #e5e7eb;\n    --primary: #14b8a6;\n    --primary-contrast: #04201d;\n}"],
                    ['p' => 'Buttons say what they do rather than what colour they are: btn-primary for the one main action, btn-secondary for an alternative, btn-muted for a quiet one, btn-info for export and system actions, btn-danger and btn-delete for anything that discards data, and btn-small as a size modifier that can go with any of them.'],
                    ['p' => 'Forms use .field-grid: two equal columns by default, .field-grid-3 for three, and .field-span for a field that needs the whole row. Set the column count per group rather than giving an individual input a width, so fields in a row stay the same size.'],
                    ['p' => 'States that only appear conditionally — the .notice-* callouts, .status-* labels, .field-error, .empty-state and the .off-screen helper — are kept even when a search for them finds nothing. They render in states a static check cannot see.'],
                    ['p' => 'Icons live in admin/assets/icons/ as single SVGs drawn with stroke="currentColor", so they take the colour of the text around them. icon($name, $size) inlines one.'],
                ],
            ],
        ],

        'reference' => [
            'label' => 'Reference',
            'intro' => 'Statuses, roles and where things live.',
            'sections' => [
                'Content statuses' => [
                    ['table' => [
                        'draft' => 'Hidden from visitors. Visible in the admin, or through a preview link. Never indexed.',
                        'scheduled' => 'Hidden until published_at passes; then published automatically.',
                        'published' => 'Public, indexed, listed in the sitemap.',
                        'archived' => 'Hidden from visitors, kept in the admin.',
                    ]],
                ],
                'Roles' => [
                    ['table' => [
                        'Administrator' => 'Everything: content, media, users, settings, activity.',
                        'Editor' => 'All content including publishing and deletion, media, taxonomies, menus, forms.',
                        'Author' => 'Their own content only. Can draft and preview, cannot publish or delete.',
                    ]],
                    ['p' => 'The last remaining administrator cannot be demoted or deleted.'],
                    ['p' => 'A local development install ships one account per role, so the difference between them can be seen side by side; README.md lists the demo logins. Production installs create editor and administrator accounts.'],
                ],
                'Form submissions' => [
                    ['p' => 'Forms are managed under Forms → Manage forms and their submissions appear under each form in the Forms section of the admin. The Forms page links each submission count to its inbox, and a single-form inbox links back to its form editor. Notifications only send when the form\'s email notifications are on; when on, they go to the form\'s recipients, falling back to the contact email in Settings. The inbox and CSV use the saved default-language field labels.'],
                ],
                'Configuration' => [
                    ['table' => [
                        'env' => 'local or production; production minifies HTML and suppresses verbose errors.',
                        'url' => 'Base path when installed in a subfolder.',
                        'cache_lifetime' => 'Seconds a rendered page stays cached.',
                        'security.form_secret' => 'Signs the tokens used by public forms.',
                        'security.login_max_attempts' => 'Failed logins before a lockout.',
                        'activity.retention_days' => 'How long audit entries are kept.',
                        'versions.keep' => 'How many versions of each item to keep.',
                        'trash.retention_days' => 'How long a trashed item is kept before it is purged.',
                        'robots_extra' => 'Extra lines appended to the generated robots.txt.',
                    ]],
                ],
                'Analytics' => [
                    ['p' => 'Reports → Analytics shows page views from the public site: views, unique visitors and the share served from the HTML cache, each compared with the period before it.'],
                    ['p' => 'Switch the range between 30 days, 6 months and 1 year. The chart, top pages and top referrers all follow it.'],
                    ['p' => 'Bot traffic is not counted. No IP addresses are stored; visitors are only counted through a hash that changes every day.'],
                ],
                'Redirects' => [
                    ['p' => 'Redirects keep old URLs working. Add one when a page moves, or use the recent-404s list to catch links that are already broken. Saving a redirect clears its cached page, so it applies immediately.'],
                    ['p' => 'The add form is one row: the old path, the new path, and whether the redirect is permanent (301) or temporary (302). Pressing "Redirect this" in the 404 list fills the form for you.'],
                    ['p' => 'A redirect is refused when it would take a working URL away: a path the CMS serves (the admin area, media, search, the form endpoints, sitemap.xml, robots.txt), a page or archive that is live, a path that already redirects (edit that entry instead), or one that would close a loop.'],
                    ['p' => 'Renaming the slug of a published page creates its 301 automatically. Drafts do not, because their URL was never public. Renaming a page back removes the entry that would now hide it, and publishing a page on a redirected path clears that redirect, so a live path is never shadowed.'],
                    ['p' => 'A target that is itself a redirect still works, but it costs the visitor a second hop; the list marks it, and Check redirects lists it as a chain. That check also finds entries that cannot work at all — loops, self-targets, routes and hidden pages — and can remove them in one go.'],
                    ['p' => 'Search above the list filters on both the old and the new path.'],
                ],
                'robots.txt' => [
                    ['p' => '/robots.txt is generated rather than stored, so it cannot go stale: it allows every crawler and points at the sitemap on the address set in Site URL. Add your own rules under Settings and they are appended exactly as written, which is where Disallow lines belong.'],
                ],
                'Site health' => [
                    ['p' => 'The health page checks PHP and its extensions, that storage is writable, that the schema is current and that production settings are safe. It only reads; fix what it flags before it turns into a blank page or a silently uncached site.'],
                ],
                'Maintenance' => [
                    ['p' => 'Utilities groups its actions by risk. The Routine maintenance group holds repeatable work, Checks holds read-only scans, Backups and exports contains the file-producing actions and local backups, System holds schema updates, and the Danger zone collects actions that remove or replace data. Danger actions use red buttons; Restore and Import still show a preview before anything changes.'],
                    ['ul' => [
                        'Routine maintenance → Clear Cache: removes all cached pages. They rebuild on the next visit.',
                        'Routine maintenance → Warm Cache: renders every published page into the cache, so the next visitor does not pay for it.',
                        'Routine maintenance → Regenerate Sitemap: rebuilds sitemap.xml.',
                        'Routine maintenance → Publish Due Content: publishes anything past its scheduled time. The site also does this automatically from time to time.',
                        'Routine maintenance → Rebuild Search Index: rebuilds the text the front-end search matches against. Safe to run more than once.',
                        'Checks → Media library and Broken links: read-only scans; each opens its report in a dialog.',
                        'Backups and exports → Export Static Site: downloads the cached pages, theme assets and media as a zip. The pages need no PHP, so this is how you publish to static hosting.',
                        'Backups and exports → Download Full Backup: downloads the runtime code, database, media library, sitemap and a config with the signing secrets removed as a zip. It does not include bin/, deploy/, VERSION or config.example.php; keep a source archive for those.',
                        'Backups and exports → Local backups: scheduled copies saved on this server, with download and delete. Set the schedule and retention in Settings → Backups.',
                        'Backups and exports → Export a package: opens a dialog with two downloads, content.json for the pages, posts, taxonomy terms and menus, and settings.json for the settings that describe them.',
                        'System → Run Migrations: applies schema updates after upgrading the code.',
                        'Danger zone → Clear Trash: permanently deletes everything in the trash. Not reversible.',
                        'Danger zone → Reset Analytics: deletes all recorded page views. Not reversible.',
                        'Danger zone → Restore Data: restores the database, media, sitemap and migration marker from a local backup or uploaded archive. Code, theme and config.php are kept; a safety backup is made first and the administrator is signed out.',
                        'Danger zone → Import a package: opens a dialog to choose the theme\'s demo files or upload your own, preview exactly what would change, then confirm.',
                    ]],
                    ['p' => 'Backup, export and restore actions need the PHP zip extension. Without it the CMS falls back to Phar; if neither is available those buttons are disabled and say so.'],
                    ['p' => 'Scheduled local backups run when the site receives public traffic; there is no cron requirement, and a dormant site waits for a request. Health reports the last backup attempt and free disk space.'],
                    ['p' => 'Restore Data validates the archive and database before changing anything, refuses a second restore while one is running, and builds a full safety backup first. It replaces only the database, media, sitemap and migration marker; code, theme and config.php stay. Cache and sessions are cleared and the current administrator is signed out.'],
                    ['h' => 'Moving content between sites'],
                    ['p' => 'A content package is JSON: content.json holds the pages, posts, portfolio items, taxonomy terms, menus and form definitions, and settings.json holds the settings that describe the content — site title, homepage, layout defaults, localized site text settings, content and taxonomy URL prefixes, and the menu assignments. Translated content, taxonomy terms, menu labels, form translations, localized content-type and taxonomy prefixes, and localized site text settings travel keyed by locale; media references, media metadata translations and site-local default social images stay on the site. Nothing carries a database id, so parents, taxonomy terms and the homepage are matched by slug when the package lands.'],
                    ['p' => 'Import reads either your uploaded files or, when you choose none, the theme\'s own demo files — an upload replaces the demo rather than adding to it. Environment settings — the site URL, timezone, media options, contact address, custom CSS and scripts — are deliberately never part of a package, so importing one cannot break the install it arrives at.'],
                    ['p' => 'Uploaded files are held in storage/imports/ until you confirm or cancel, and are removed as soon as the import runs or after an hour.'],
                    ['p' => 'Loading the theme\'s demo files is the quickest way to get a working demo back after experimenting: preview, then Import now.'],
                    ['h' => 'Moving the site to another server'],
                    ['p' => 'Unzip the backup into the web root of the new host: index.php, core/, admin/ and theme/ land where the site runs, and storage/ arrives with the database, the media library, the sitemap and the migration marker. Make storage/ writable by the web server user, leave config.php\'s url empty on a domain root (or set the subfolder path), set env to production and leave setup_completed true. Set the canonical site URL in Settings → Site URL (or with bin/set-site-url.php and an absolute CMS_CONFIG_FILE when the CLI scripts are present).'],
                    ['p' => 'The archive holds the runtime code, database, media, sitemap and a config.php with both signing secrets removed; it does not include bin/, deploy/, VERSION or config.example.php. Keep a source archive alongside it for a complete tree. Set new security.form_secret and security.sso_secret values if forms or SSO are used. Point the virtual host at the folder using the request contract for that host: .htaccess for Apache, or the Caddy/Nginx files from the source. BACKUP-README.txt repeats these steps. The page cache, logs, sessions, import stash, local backups, tests and docs are deliberately not in the archive.'],
                    ['p' => 'Utilities → Restore Data restores data from a local backup or uploaded archive, but keeps code, theme and config.php on the site. For code updates use System → Updates or deploy a new source tree; edit config.php on the server when configuration must change. To move content rather than an installation, use the content package.'],
                ],
                'Upgrading' => [
                    ['p' => 'System → Updates replaces the CMS code from an uploaded source archive or a version tag of the public GitHub repository.'],
                    ['ul' => [
                        'Source archive uploads a zip of the CMS source, such as a GitHub tag download. Check GitHub lists the repository\'s version tags. Both show a confirmation with the source, installed and target VERSION, and exactly what is replaced and kept.',
                        'Only index.php, core/, admin/, bin/, config.example.php, VERSION, .htaccess, deploy/caddy/ and deploy/nginx/ are replaced when present. config.php, storage/ (database and media), theme/ and unrelated root files stay. The database is not replaced and migrations do not run during the update.',
                        'A full safety backup is written to Local backups first, the site is briefly in maintenance mode, and Restore Data cannot run at the same time. A failed swap restores the old code.',
                        'Reload Caddy, Nginx or PHP-FPM yourself; then run migrations from Utilities or let the next admin request do it.',
                    ]],
                    ['p' => 'A version tag (for example v1.2.3) is needed to appear in the GitHub list. The updater needs PHP zip or Phar; GitHub needs a working HTTPS client.'],
                ],
                'Setting up and going live' => [
                    ['p' => 'A site that is not set up shows the setup page instead of the public site. Local development installs the theme demo and the three demo accounts. Production asks for the site title, URL, language, timezone and contact email, and creates real editor and administrator accounts with generated passwords. The setup page is open until the first install finishes, so complete it promptly; after that it is locked.'],
                    ['p' => 'Setup creates config.php from config.example.php when it is missing, generates both signing secrets and marks setup complete. The CLI equivalent is bin/install.php.'],
                    ['h' => 'Going live'],
                    ['p' => 'System → Go live is offered while config.php has env set to local. It converts the same install to production: it switches env, sets the site URL, regenerates both signing secrets, replaces the demo accounts with real editor and administrator accounts, reassigns their content, clears the cache and refreshes the sitemap and search index. A safety backup is written first and you are signed out.'],
                    ['p' => 'Demo accounts are only removed while they still use their default passwords. Other existing accounts are kept. The CLI equivalent is bin/promote.php; README.md has the command.'],
                ],
            ],
        ],
    ];
}
