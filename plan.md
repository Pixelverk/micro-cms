# Micro CMS — plan

The next round of work for the same CMS: procedural PHP over SQLite, no build
step, no composer, no framework and no plugins. This file is the **single plan of
record** for what is left to do. The programme that built the CMS — phases 1–24,
its dropped items and the deferred multi-language design — is kept as
[`old-plan.md`](old-plan.md). The shipped features are listed in `README.md`.

## Document map

| File | Role |
| --- | --- |
| `plan.md` | This file. The single plan of record for what is next. |
| `old-plan.md` | The completed programme (phases 1–24), the dropped items and the deferred multi-language design. History; do not extend it. |
| `README.md` | Product description, requirements and the shipped-feature list. |
| `AGENTS.md` | The constraints and conventions every phase must respect. |

## Fixed constraints

These are not up for renegotiation inside a phase:

* Procedural PHP 8.0+, SQLite, one theme at `theme/`, Imagick; `zip` optional
  with a Phar fallback. Apache shared hosting stays supported; the fleet target
  is Caddy + PHP-FPM.
* No composer, framework, ORM, build step, bundler, CDN dependency or test
  framework.
* One install per client site. No multisite, no theme switching.
* Developers own structure and design in `theme/`; editors own content.
* Install is hosted on cheap shared hosting and delivered by `git pull`, or
  provisioned by an external control-plane app from a prepared release. Both
  paths run `php tests/run.php`.
* The fleet path adds a headless installer with three profiles, a prepared
  release/upgrade, `site_url` cutover and optional POST SSO. It does not add a
  CMS API, multi-site, theme switching, a client role or write access to the
  app's database.

## Tracks

* **A — the CMS core** (data model, admin, helpers).
* **B — building themes** (the developer-facing side).
* **C — running a site** (the editor/operator side).
* **D — multi-language front end** (site locales in Settings, a translation per
  content item, non-default locale URL prefixes and the editor's locale
  switcher; default URLs unchanged). Phases D1–D17, all shipped, in the track at
  the end of this file. No localization follow-ups are currently planned.
* **E — structure refactor** (organisational only: `core/` grouped into modules
  plus the boundary fixes that make the modules point one way; no behaviour
  change). Phases M1–M8, then optional M9, in the track at the end of this file.
  Shipped.
* **F — taxonomies** (one general concept; a theme declares any number, the CMS
  ships Category and Tag, each content type lists the ones it offers). Phases
  F1–F6, in the track at the end of this file. Shipped; decisions confirmed.
* **G — visual page editor** (the rendered page as the editing canvas, a
  contextual sidebar, drag ordering and a design tab, modelled on the Laravel
  Pixelverk editor). Phases G1–G6, in the track at the end of this file.
  Shipped; decisions confirmed.
* **H — Caddy + PHP-FPM fleet deployment** (headless install, theme-demo profile
  with an explicit empty option, prepared release, Caddy request contract,
  `site_url` cutover and SSO for one install per client site). Phases H0–H5, in
  the track at the end of this file. Shipped; decisions confirmed.
* **I — Laravel-style editor sidebar** (root sidebar menu, pushed panels, the
  add-section dialog and the mobile drawer). Phases I1–I3, in the track at the
  end of this file. Shipped; decisions confirmed.
* **J — admin Content Security Policy** (a per-request nonce-based script policy
  for the admin shell and editor preview; public pages keep the current headers
  and no CSP). Phases J1–J2, in the track at the end of this file. Shipped;
  decisions confirmed.

## Rules every phase follows

1. **One phase at a time.** Implement, verify, report, stop. Do not start the
   next phase speculatively. A phase ships alone; a phase with ordered steps
   ships each step alone.
2. **Verification bar at the end of every phase:**
   * `php tests/run.php` passes. Extend the existing suite nearest the change;
     add no new harness. Suites must call `test_fresh_database()` because
     `tests/admin.test.php` mutates the shared user table.
   * Anything the suite cannot see (theme CSS/JS, admin layout, rendered markup)
     is checked through the local server:
     `CMS_CONFIG_FILE="$PWD/tests/config.server.php" php -S 127.0.0.1:8080 tests/router.php`.
   * Any new admin page gets a capability in `admin_page_capabilities()`,
     sidebar entry, both language keys and a `$pageHelp` block.
   * Any write path that changes public output calls `invalidate_cache()`.
   * **New file under the web root must be world-readable:** `find admin core
     theme *.php -type f ! -perm -o=r` must print nothing (`chmod 644`). A file
     created `600` returns a blank 500.
   * `storage/` must be writable by the web server user.
   * Schema changes go in **both** `core/bootstrap/setup.php` (fresh installs) and
     `migrate_registry()` (upgrades), and migrations are idempotent.
   * Removing a component from `available_components` is a content-affecting
     change: check existing content first (an unknown type becomes an HTML
     comment and is dropped on the next save).
3. **Admin UI and public theme may assume JavaScript.** Public navigation, menus and forms can use theme scripts to work.
4. No phase may introduce a new concept unless its Why says why.

## Phase table

Track E (the structure refactor) has shipped, phase by phase; the track at the
end of this file is now a record of it. Everything the last tables held has
shipped too: small fixes and tidy-ups, media fallbacks without theme
placeholder files, component previews with the Add component dialog, and the
whole-site backup download.

**Shipped:** rich-text-only content types — a content type can declare
`'editor' => 'rich-text'` and be edited as one rich text field; content-type
meta fields — a content type can declare its own meta keys under `'fields'`;
and component field widths — a component schema field can declare
`'span' => 'full' | 'half' | 'third'`.
See both below. **Tracks G, H, I and J are shipped.** What is left is **Track D
— multi-language front end**, planned at the end of this file, and the Backlog,
which is unscheduled: confirm an item before starting it.

---

## Rich-text-only content types

**Status:** shipped.

### Why

`blog_post` and `portfolio_item` already store exactly one `quill-editor`
component, so the component machinery adds nothing for them: the editor shows a
collapsed Rich Text component wrapped in a details/summary, with move, duplicate
and remove controls, and an "Add component" area whose only tile is the same
Rich Text block. The theme developer should be able to say a content type is
just rich text, and the editor then shows one rich text field with none of that.

### How it stays simple

**The stored body does not change.** It stays `[{type, props, children}]` like
every other content type, so the front end (`render_components()` in the blog
and portfolio layouts), `search_text`, media usage, the publish checklist,
versions, autosave and the content export all carry on untouched. Only the
editor presents that one component differently.

**The manifest says it once.** A content type adds:

```php
'editor' => 'rich-text',
```

It is an editor mode, not a schema change, and it defaults to `'components'`
when absent — so `page`, every component type and every other theme in the wild
are unaffected. `editor` follows `layout`/`header`/`footer`: a plain string the
theme owns. The editor stays honest if it is misspelled: an unknown value falls
back to the component editor (and Health reports it).

**Which rich text is not a new key.** The type's `available_components` names
it; the editor takes the first listed component whose schema has a `quill`
field. `theme/theme.php` declares `[... 'available_components' => ['quill-editor'], 'editor' => 'rich-text']`,
so no component name is repeated and no second source of truth is introduced.

### Editor (`admin/content/edit.php`)

* `content_rich_text_editor($ctConfig)` (new, in `core/modules/content/components.php`)
  returns `['component' => name, 'field' => key]` when the type declares the
  mode and one of its named components exists with a `quill` field; `null`
  otherwise. `save.php` and `health.php` use the same helper.
* In rich-text mode the main column is one card holding a single field: the
  label from the component's schema and
  `<input type="hidden" name="components[0][props][<field>]">` beside the Quill
  host. The component is built from the existing `quill-editor-template` by the
  editor script, which also names the posted `components[0][type]`, so the form
  posts the same shape a component editor posts.
* The card's legend is the component's own label ("Rich Text"), not the generic
  "Components", and no `#components-container`, add zone or details wrapper is
  rendered — there is nothing to add, move or remove.
* Prefill: the value of the body's first component whose type is the declared
  one; otherwise the first `quill` field anywhere in the body. If neither
  exists (a type switched to rich text while its items still hold other
  components) the field starts empty and the first save writes the rich-text
  shape; the component being dropped is the documented consequence of the
  declaration, and the change log keeps the old version.
* Quill assets load whenever `content_rich_text_editor()` returns a component —
  not only when a palette contains a `quill` field.
* The image and icon picker partials stay (the sidebar and SEO panel use them).
  The component picker dialog is not included in this mode.
* The field markup shares the `quill-editor-template` shape that already exists
  (a `.quill-editor` host next to a hidden `.quill-hidden` input), so it looks
  identical to a component rich-text field.

### Editor script (`admin/assets/content-editor.js`)

* Component creation, renumbering, sorting and the add dialog are guarded on the
  container: `renumberComponents()` becomes a no-op without it, as
  `attachImagePicker()` already is.
* One generic Quill bootstrap initialises every `.quill-editor` that is not yet
  initialised, wiring it to its sibling hidden input. Both a component rich-text
  field and the new single field go through it; `createComponent()` keeps no
  Quill branch of its own.
* `window.initialComponents` stays: it is empty or unused in rich-text mode, and
  the other payloads are unchanged.

### Save (`admin/content/save.php`)

The editor posts the component's type and its one field, and a guard replaces the
rebuilt body with exactly the component the manifest names, carrying only its
declared field values. That keeps the editor's contract (one component), stops a
hand-made POST with extra components from stranding content, and is where the
component type is resolved from the manifest. Any other type is otherwise the
present behaviour.

One thing the implementation had to fix on the way: the rebuild dropped every
component that did not post a `type`, which is exactly the shape a rich-text
field has, so a save (and an autosave) stored an empty body. The filter now keeps
an entry that carries props even without a type. `tests/http.test.php` covers
both the normal save and a field-only request.

### Health and docs

* `theme_manifest_problems()` gains a `components`-group check: every type whose
  `editor` is `rich-text` must declare and resolve a component with a `quill`
  field. A typo in `editor` is reported the same way, instead of silently
  falling back.
* `theme/theme.php` documents the key where content types are declared, and the
  theme developer guide's manifest code block (`admin/partials/docs-content.php`)
  shows it. `README.md` needs no change.

### Verification

* `php tests/run.php` passes. Extend `tests/content.test.php`:
  `content_rich_text_editor()` returns `quill-editor`/`content` for a
  `rich-text` type, `null` for `page`, prefill reads the body's rich text and
  ignores other components, and `save_content()` keeps the single-component body
  a rich-text save produces. Extend `tests/theme.test.php` so every rich-text
  declaration resolves to a component with a `quill` field (the theme's own
  declaration included).
* Manual check through the local server with an admin login, which is the part
  the suite cannot see:
  * `admin/content/edit?type=blog_post&id=<id>` shows one rich text toolbar and
    its saved HTML, and no `.component-add-zone`, `.component-title` or
    component picker; saving it changes nothing in the stored body.
  * `admin/content/edit?type=page&id=<id>` still shows the component editor and
    the Add component dialog.
  * A blog post whose body held two components before the switch loads its rich
    text and leaves one component after a save.

### Non-goals

* No second rich-text library, no toolbar change, no media insert into rich text
  (both were dropped deliberately).
* No new editor mode beyond `components` and `rich-text`.
* No change to the component editor, the body shape, or how the front end
  renders a rich-text component.

---

## Content-type meta fields

**Status:** shipped.

### Why

`theme/layouts/portfolio.php` reads `$meta['project_url']` for its "View
project" link, but nothing declared it, so the editor had no field for it. The
same held for `excerpt` (read by the blog archive, taxonomy pages and the blog
sections) and `author_role` (read by the blog layout): meta keys the theme can
read but cannot ask an editor to fill in. Only two things could reach meta
before this — the `images` declaration and the core-owned SEO panel — and
everything else a theme needed was unreachable.

### How it works

**The declaration.** A content type adds `fields`, its own meta keys:

```php
'fields' => [
    'project_url' => ['type' => 'url', 'label' => 'Project link', 'help' => 'Where "View project" points.'],
],
```

It uses the same vocabulary as a component schema, so a theme author learns one
set of names: `text`, `textarea`, `url`, `email`, `number`, `checkbox`, `select`
(with `options`) and `media` (one media-library image). A field takes `label`,
`help`, `max`, `default` and `required` where they mean something. An entry with
no `type` is text, and no `label` falls back to the key.

**`images` stays separate.** The user asked for it: the two are different cards
in the editor (Images, and Details for `fields`), and the existing image
mechanism with its galleries is untouched. `content_meta_fields()` reads only
`fields`.

**Where things happen.**

* `core/modules/content/meta.php` — `content_meta_fields()` normalises the
  declaration, `content_meta_field_value()` picks the value the form shows, and
  `content_collect_meta_fields()` shapes what was posted (trimmed, capped at
  `max`, blank clears the key, a checkbox is true/false, an unposted field is
  left alone so partial saves keep it).
* `content_meta_field_error()` in the same file is the type rule the save handler
  runs: an absolute `http(s)` URL, an email, a number, or one of a select's
  options. Text, textarea, media and checkbox are not judged.
* `admin/partials/content-meta-field.php` renders one field — the same markup
  patterns the SEO panel and the image picker already use, so the media picker
  in `content-editor.js` picks a `media` field up with no new JavaScript.
* `admin/content/edit.php` renders a Details card in the sidebar, after Layout
  and before Images.
* `admin/content/save.php` collects the fields and adds each type failure to the
  error list, so an invalid value is refused before anything is written.
* `core/modules/admin/media-usage.php` counts a `media` field among the keys
  `media_usage_map()` scans, so an image held in one is not "unused".
* Validation messages are `content_error_meta_url`, `..._email`, `..._number`
  and `..._select` in both language files. `content_broken_links()` already
  treats any `*_url` meta key as a link, so a dead project link is reported with
  no further work.

### The shipped theme

* `portfolio_item` declares `project_url` as a `url` field. Because a `url` field
  has to be absolute, the demo's placeholder value `"#"` was changed to
  `https://example.com/project-one` and `.../project-two` in
  `theme/demo/content.json`; a fresh install seeds those.
* `blog_post` declares `excerpt` (textarea, 200) and `author_role` (text, 70),
  closing the same gap for the blog archive, taxonomy pages and blog sections.
* Note for an existing install: content seeded before this change still holds
  `"#"` for a project link, which the field now rejects. Editing the value is a
  one-field fix; nothing migrates it.

### Health and docs

* A new **Theme meta fields** group in the report fails on an unknown field type
  or a `select` with no options — a typo would otherwise silently render a text
  input.
* The developer guide documents `fields` beside `images`.

### Verification

* `php tests/run.php` passes. `tests/content.test.php` covers normalising a
  declaration, the value fallback, collecting (trim, cap, clear, checkbox,
  unposted) and each type rule. `tests/http.test.php` covers the editor card and
  the save path: a `#` value is refused and leaves the stored URL alone, a valid
  one is saved and rendered by the layout. `tests/health.test.php` expects the
  new group.
* Manual check through the local server: the portfolio editor shows the Details
  card with a `type="url"` input holding the saved value, the Images card is
  unchanged, and the published page renders the link.

### Non-goals

* Folding `images` into `fields` (the user chose to keep them separate).
* Repeatable `media` fields: a gallery stays the `images` mechanism, and
  `content_meta_fields()` ignores `multiple`.
* Per-field required-field blocking in the publish checklist, and per-type form
  error rendering beside a field: a failed field reports through the existing
  save-error path.
* Loosening `validate_url()` for relative, `mailto:` or `tel:` links.

---

## Component field widths

**Status:** shipped.

### Why

Component fields used to take a whole row each, which is wasteful on a wide
card. They now share a row, but a flow decides the pairings by width rather than
by what the fields are, and a theme had no way to say "this one wants the row".

### The declaration

A schema field may add one key:

```php
'title' => ['type' => 'text', 'label' => 'Title', 'span' => 'full'],
```

`full`, `half` or `third`. Omitted — or a value the editor does not know — means
the field takes the whole row, exactly as if `full` had been written. That is
deliberate: the author sees the field at full width and opts into `third` or
`half`, rather than a silent middle value deciding for them, and a field added
to an existing schema keeps the width it always had.

### How it works

* The row is six tracks, which is what lets `third` (two tracks) and `half`
  (three) both be exact. A field that declares nothing is the whole row (see
  above); `third` and `half` are the only reasons to declare anything. Each span
  is a custom property, so the narrower layouts change only the track count.
  The grid is switched by the card's own width (`@container`), not the viewport:
  six tracks, then three on a card under 1040px, then one field per row under
  640px.
* `core/modules/content/components.php` owns the allowed values and normalises the schema
  once, so the editor script only applies the class it is handed and there is
  one list to change. The shipped theme declares a span only where it is not the
  default — the hero's and CTA's paired fields.
* Health reports a `span` that is not one of the three, because a typo would
  otherwise be silently ignored — the same reasoning as the meta field types.
* Components only. The meta fields and the SEO fields use their own grids and
  are unchanged; the same hint could be added to them later.

### Verification

`php tests/run.php` passes with a test for the schema normalisation (known
values kept, an unknown one dropped) and for the editor applying the class.
Through the local server: a component whose schema declares spans renders those
classes, and one that declares none keeps the automatic flow.

---

# Track E — structure refactor (module-oriented)

**Status:** shipped. Organisational only: files, folders, and where functions live.
No behaviour change, no new concept beyond the module folders themselves, no
class, namespace, autoloader, build step or dependency. `core/` is grouped into
**modules** — one folder per concern, with the single explicit loader grouped to
match — and the few genuine boundary inversions are fixed so the modules point
one way.

## Why

* **Three helpers mix unrelated concerns and are too big to navigate.**
  `core/helpers/common.php` (1293 lines) holds config, security headers,
  sessions, the loader, theme, escaping, URLs, asset stamping, image rendering,
  media, dates and auth state. `core/helpers/content.php` (2299 lines) holds
  CRUD, preview, trash, taxonomy, component schema, meta fields and the publish
  checklist. `core/helpers/export.php` (1472 lines) holds three features:
  static-site export, full-site backup and the content package.
* **Several functions sit in a file that does not own their concept.**
  `load_taxonomy_archive()`/`taxonomy_per_page()` are in `core/db.php` (a
  connection file); `maintenance_*()` is in `settings.php`; `form_rate_limit_ok()`
  is at the bottom of the `core/form-submit.php` endpoint; `processMenuItems()`,
  `setNestedComponent()`, `reindexRecursive()`, `sanitizeFilename()`,
  `media_usage_map()` and the `is_active()` family live in the page or partial
  that happens to call them, leaking generic globals (`is_active`, `showToast`).
* **The boundaries are undefined, and the code compensates with guards.** With
  comments stripped, the real cross-file graph shows the cost: **30+
  `function_exists()` checks** used as availability workarounds
  (`auth.php` guards `preview_token_*`, `throttle_*`, `log_activity`;
  `content.php` guards half its collaborators; `validate.php`/`csrf.php` guard
  `redirect_with_toast`), and genuine inversions where low-level code reaches
  upward (`settings.php → load_content_by_id()`, `auth.php → seo_absolute_url()`
  and `admin_roles()`, `admin.php → activity/settings`).
* **The test bootstrap duplicates the loader.** `tests/bootstrap.php` hand-lists
  23 `require`s that `bootstrap_core()` already owns, so the two lists drift.
* **A handful of PHP functions are camelCase** (`checkCache`, `serveFresh`,
  `showToast`, `sanitizeFilename`, …) where the convention is snake_case.
* **Comments and docs name paths that will move**, and `tests/README.md`
  documents 4 of the 30 suites.
* Two pieces of dead code ride along: `bootstrap_core(bool $withContent)` is
  never called with `false`, and `load_settings()` sets `homepage_title`, which
  nothing reads.

## What "module" means here — and what it does not

A **module** is a folder under `core/modules/` plus its lines in the one
explicit loader. That is the whole contract.

* **No manifests, no discovery, no registry, no autoloader, no namespaces, no
  classes, no per-module `init.php`.** Functions stay global and keep their
  prefixes; `bootstrap_core()` keeps one explicit, grouped `require` list.
* **Modules are an organising contract, not a plugin system.** Nothing is
  registered, loaded on demand, or swappable. Adding a file to a module still
  means adding one line to the loader — the same discipline as today.
* The theme already works this way (`theme/` is a folder with a manifest and a
  fixed contract); this gives `core/` the same shape without inventing a plugin
  layer the project's fixed constraints rule out.

## Fixed constraints for this track

* **Output and behaviour are identical.** Same URLs, stored data, markup, CSS
  classes, language keys and component contract. A move never renames a function
  unless the phase says so.
* **`admin/`, `theme/`, `tests/` and `storage/` keep their shape**, except the
  in-code comment paths a phase updates. No admin page changes URL.
* **The architectural contract is preserved.** No classes, namespaces,
  autoloader, composer, build step or dependency. `index.php` still requires the
  one early file before `send_security_headers()`; `bootstrap_core()` still loads
  the rest. `.htaccess` blocks `core/` wholesale, so module depth is invisible to
  it.
* New or moved files under the web root are world-readable (`644`).
* One phase ships alone; `php tests/run.php` passes before the next starts.

## Target layout for `core/`

```text
core/
├── router.php            dispatch: route_request(), route_admin_request(),
│                         route_search_request(), load_fallback_404()
├── bootstrap/            front.php, admin.php, media.php  (entry wiring)
│                         setup.php — the installer, moved here from helpers/
├── components/           404.php, quill-editor.php, sample-component.php
└── modules/
    ├── platform/         foundation; depends on nothing above it
    │   ├── bootstrap.php   config(), security headers, session_boot(), bootstrap_core()
    │   ├── http.php        e(), url(), sanitize_slug(), like_escape(),
    │   │                   request_wants_json(), debug_log(), redirect(),
    │   │                   redirect_with_toast(), site_origin(), absolute_url()
    │   ├── theme.php       theme(), theme_config(), asset(), version_asset_url()
    │   ├── datetime.php    site_timezone(), format_date(), format_local_datetime()
    │   ├── db.php          db()
    │   ├── settings.php    load/get/set/save settings, settings_cache_clear()
    │   ├── cache.php       cache_file_for(), invalidate_cache(), cache_write(), minify_html()
    │   ├── migrate.php     migrations + database_is_ready() + database_is_writable()
    │   ├── validate.php    validate_*()
    │   ├── throttle.php    throttle_*()
    │   ├── csrf.php        csrf_*(), form_token_*()
    │   ├── access.php      roles, capabilities, admin_guard(), can_edit_content()
    │   ├── i18n.php        admin_languages(), admin_locale(), admin_trans()
    │   ├── auth.php        users, login/logout, session, is_logged_in(), require_login()
    │   ├── preview.php     can_preview_content(), preview_token*, is_preview_request()
    │   ├── activity.php    audit log
    │   ├── analytics.php   page views
    │   ├── pagination.php  pagination_*()
    │   ├── maintenance.php maintenance mode + the 503 response
    │   ├── zip.php
    │   └── perf.php        (required on demand by index.php, as today)
    ├── media/            depends on platform only — a leaf
    │   ├── media.php       media_by_id/formats/url/is_image, resolve_image_value(),
    │   │                   media_delete(), delete_media_directory(), media_directory_size()
    │   └── upload.php      sanitize_filename(), save_resized_image(), generate_lqip()
    ├── seo/              depends on platform, media
    │   ├── seo.php         canonical, metadata, robots, head tags, JSON-LD, editable fields
    │   ├── manifest.php    icons, app icons, manifest, theme colour
    │   ├── sitemap.php
    │   └── robots.php
    ├── content/          depends on platform, media, seo
    │   ├── content.php     visibility, load/list, status, save, URLs, links
    │   ├── taxonomy.php    terms + archive loading (incl. from db.php)
    │   ├── trash.php
    │   ├── versions.php
    │   ├── publishing.php
    │   ├── search.php
    │   ├── redirects.php
    │   ├── menus.php       + process_menu_items()
    │   ├── components.php  component definitions, schema, spans, rich-text mode
    │   ├── meta.php        meta fields + image collection
    │   └── checklist.php   publish checklist
    ├── render/           depends on platform, media, seo, content
    │   ├── render.php      page/layout/component rendering
    │   ├── images.php      render_image(), picture(), image_placeholder*()
    │   ├── theme.php       site_logo_url(), site_favicon_url()
    │   └── icons.php
    ├── forms/            depends on platform
    │   ├── submissions.php form_submission_*(), form_rate_limit_ok()
    │   ├── submit.php      the /form-submit endpoint (from core/form-submit.php)
    │   └── token.php       the /form-token endpoint (from core/form-token.php)
    ├── admin/            depends on platform, media, seo, content
    │   ├── admin.php       admin_asset(), render_admin_forbidden()
    │   ├── nav.php         admin_nav_active() family (from admin/partials/sidebar.php)
    │   └── media-usage.php media_usage_map(), media_referenced_paths(),
    │                       media_orphans(), media_delete_orphans(),
    │                       media_delete_missing_rows()
    └── operations/       operator tools; depends on platform, media, seo, content, render
        ├── export.php        static-site export + warm_cache()
        ├── backup.php
        ├── content-package.php  content_package_*(), utilities_package_*()
        └── health.php
```

## Dependency direction

The target is one-way, low to high:

```text
platform  →  media  →  seo  →  content  →  render
                                       →  forms (platform only)
                                       →  admin
                                       →  operations
```

| Module | Owns | May depend on |
| --- | --- | --- |
| `platform` | app plumbing and cross-cutting primitives | — |
| `media` | media rows, URLs, uploads, value resolution | platform |
| `seo` | head metadata, manifest, sitemap, robots | platform, media |
| `content` | the data model and everything that reads/writes it | platform, media, seo |
| `render` | turning a page array into HTML | platform, media, seo, content |
| `forms` | public submissions and their two endpoints | platform |
| `admin` | the admin shell and operator-facing helpers | platform, media, seo, content |
| `operations` | export, backup, content package, health | platform, media, seo, content, render |

`core/router.php`, `core/bootstrap/*` and the admin pages under `admin/` are the
**top layer**: they may call anything. Within `platform`, `cache ⇄ settings` and,
within `content`, the `content ⇄ redirects/search/versions/menus` pairs stay
mutually dependent; those are internal to one module and deliberately not
untangled (see Non-goals).

## Boundary fixes (the cheap inversions)

These are the fixes that make the direction above true. Each is a move of
existing code plus the removal of guards that only existed because the boundary
was undefined.

| # | Symptom today | Fix | Functions / sites |
| --- | --- | --- | --- |
| B1 | `validate.php`, `csrf.php`, `auth.php`, `content.php` guard calls that are always present on a booted request | move the callee down; delete the guard | `redirect_with_toast` → `platform/http.php` and drop the guard in `validate.php:39`, `csrf.php:82`; `preview_token_*` → `platform/preview.php` and drop the guards in `auth.php:136,165,335` |
| B2 | `router.php` owns `redirect()`/`redirect_with_toast()`, so five files point at the dispatcher | move both to `platform/http.php`; `router.php` keeps only routing | `redirect`, `redirect_with_toast` |
| B3 | `settings.php → load_content_by_id()` for two convenience keys | resolve the homepage where it is shown; drop the dead key | `load_settings()` no longer sets `homepage_slug`/`homepage_title`; add `content_homepage_slug()` in `content/`; update `seo.php:142`, `admin/content/edit.php:410,416`, `admin/content/index.php:21` |
| B4 | `admin.php` is a single file mixing authorization, i18n and the admin shell, so `content → admin` and `auth → admin` | split it by layer | `access.php` + `i18n.php` → `platform/`; `admin_asset()`, `render_admin_forbidden()` → `admin/admin.php`; nav helpers → `admin/nav.php` |
| B5 | `auth.php ⇄ content.php` via preview tokens | move preview to `platform/preview.php` | `can_preview_content`, `preview_cookie_name`, `preview_token*`, `is_preview_request`, `preview_url` |
| B6 | `common.php` scans content and menus to map media usage | move the scanning out; leave media read a leaf | `media_usage_map`, `media_referenced_paths`, `media_orphans`, `media_delete_orphans`, `media_delete_missing_rows` → `admin/media-usage.php` (only admin pages call them) |
| B7 | `common.php` mixes theme, images, media and HTTP | split it into its modules | `http.php`, `theme.php`, `datetime.php` → `platform/`; `media.php` → `media/`; `images.php` → `render/` |
| B8 | `db.php` loads taxonomy archives | move to `content/taxonomy.php` | `taxonomy_per_page`, `load_taxonomy_archive` |
| B9 | `auth.php → seo_absolute_url()` for a password-reset link | move generic URL builders to platform | `seo_site_url` → `site_origin()`, `seo_absolute_url` → `absolute_url()` in `platform/http.php`; update `seo.php`, `auth.php` |
| B10 | `setup.php` is an installer that imports the demo package, so it sits above every module | classify it as entry wiring | move to `core/bootstrap/setup.php`; it still calls `bootstrap_core()` itself |
| B11 | dead parameter and dead key | remove | `bootstrap_core(bool $withContent)`; `homepage_title` (covered by B3) |

B1–B5 are the ones that remove real coupling; B6–B11 are placement and dead-code
cleanup that fall out of the same pass.

## Verification bar for every phase

1. `php tests/run.php` passes.
2. **The function inventory is unchanged** except for names a phase deliberately
   changes. Before the phase, save
   `grep -rhoP '^function \K[a-zA-Z0-9_]+' core admin theme | sort` to
   `tests/.tmp/`; diff it after. A phase that moves code loses no function.
3. **Rendered output is unchanged.** With the local server running, capture the
   body of a fixed URL set before and after and diff it: `/`, one page, one blog
   post, a taxonomy archive, `/search?q=…`, a missing URL (404), and each admin
   page the phase touches. The suite does not see markup; this does.
4. `git status` / `git diff --stat` are reviewed. Pure moves use `git mv`; the
   diff should be a move plus loader lines plus the comments naming the path.
5. `find admin core theme *.php -type f ! -perm -o=r` prints nothing.
6. Anything the suite cannot see is checked in the browser through
   `CMS_CONFIG_FILE="$PWD/tests/config.server.php" php -S 127.0.0.1:8080 tests/router.php`.

From M8 on, once every module is in place, add one more:

7. **Module direction holds.** `tests/design.test.php` gains a source-level
   `t('modules only depend downward', …)` that maps every function to its module
   from the file that defines it, strips comments with
   `php_strip_whitespace()`, and asserts no call goes from a lower module to a
   higher one (layer order plus a short allowlist for the two deliberate
   intra-module cycles). It fails if a future change reaches back up.

## Phase table

| Phase | Change | Risk |
| --- | --- | --- |
| M1 | Create `core/modules/` and move **platform** (split `common.php`; db, settings, cache, migrate, validate, throttle, csrf, activity, analytics, pagination, maintenance, zip, perf, auth) | medium |
| M2 | Boundary fixes B1–B6, B9–B11 (guards, redirects, homepage, admin split, preview, media-usage, seo URLs, setup move, dead code) | medium |
| M3 | Move **content** (and split `content.php`; taxonomy out of `db.php`, B8) | medium |
| M4 | Move **media**, **seo** | low |
| M5 | Move **render** | low |
| M6 | Move **forms** (incl. the two endpoints) | low |
| M7 | Move **admin**, **operations** | low |
| M8 | Docs and stale references; add the direction test | low |
| M9 | Optional, confirmed separately | medium |

---

## M1 — Platform module

**Steps, each shippable alone.**

1. Create `core/modules/platform/` and split `common.php` into `bootstrap.php`
   (config, security headers, `session_boot()`, `bootstrap_core()`), `http.php`,
   `theme.php` and `datetime.php`. Keep `bootstrap.php` the single early file:
   it must still define what `index.php` uses before `bootstrap_core()`
   (`config()`, `send_security_headers()`, `debug_log()`, `theme()`,
   `bootstrap_core()`) — which `core/helpers/setup.php` also relies on.
2. The rest of `common.php` goes straight to its final home in the same step, so
   no function is ever parked: the media read helpers and `resolve_image_value()`
   → `media/media.php`; `render_image()`, `picture()` and the placeholder → 
   `render/images.php`; the usage/orphan scanners → `admin/media-usage.php`;
   `is_logged_in()`/`require_login()` → `platform/auth.php`. (This is B7.)
3. Move `db.php`, `settings.php`, `cache.php`, `migrate.php`, `validate.php`,
   `throttle.php`, `csrf.php`, `activity.php`, `analytics.php`,
   `pagination.php`, `maintenance.php`, `zip.php`, `perf.php` and `auth.php`
   into `platform/`.
4. Update the loader (`bootstrap_core()`), `index.php`, `core/bootstrap/admin.php`,
   `core/bootstrap/front.php`, `core/helpers/setup.php` and
   `tests/bootstrap.php`.
5. Fold in the E1 consolidation: `tests/bootstrap.php` calls `bootstrap_core()`
   instead of hand-listing helpers, then requires `render.php`/`router.php`.

**Verify.** Tests; function inventory; homepage and admin dashboard render;
`git mv` shows the platform files moving with their contents intact.

## M2 — Boundary fixes

Apply B1–B6 and B9–B11 (B7 landed with M1's split; B8 waits for M3, when the
content module exists). Do them as ordered steps, each shipping alone: B2 and B9
first (they are pure moves with call-site updates), then B1 (guard removal), B3,
B5, B4, B6, B10, B11.

**Verify.** Tests after each step; the function inventory changes only by the
three deliberate renames (`seo_site_url` → `site_origin`, `seo_absolute_url` →
`absolute_url`, plus any M8 naming); grep confirms no `function_exists('redirect_with_toast')`,
`function_exists('preview_token_` or `function_exists('throttle_` remains;
password reset still produces a working link (manual, via the log in dev);
Settings → Maintenance still toggles the 503.

## M3 — Content module

**Change.** Move the content helpers into `core/modules/content/`, splitting
`content.php` into `content.php` (load/list/save/status/URLs/links),
`trash.php`, `components.php`, `meta.php`, `checklist.php`, and adding
`taxonomy.php` (which also absorbs `taxonomy_per_page()` and
`load_taxonomy_archive()` from `db.php` — B8). Move `versions.php`, `publishing.php`,
`search.php`, `redirects.php` and `menus.php` in, and move `processMenuItems()`
from `admin/menu/save.php` into `menus.php`.

**Verify.** Tests (content, http, search, redirects, pagination, seo, versions,
trash, menus); golden diff includes a taxonomy archive and a token preview;
menu editor saves.

## M4 — Media and SEO modules

**Change.** Move `media.php` and `upload.php` into `core/modules/media/`
(media read, `resolve_image_value()`, `media_delete()`, `delete_media_directory()`,
`media_directory_size()`, and the upload helpers from `admin/media/save.php`).
Move the SEO helpers into `core/modules/seo/`, splitting `seo.php` into
`seo.php` and `manifest.php` (the `seo_icon_*`, `seo_app_icons*`,
`seo_manifest*`, `seo_theme_color`, `seo_app_head_tags` families), and move
`sitemap.php` and `robots.php` in.

**Verify.** Tests (media, seo, backup, export); a media upload still produces
variants; `robots.txt`, `sitemap.xml` and `site.webmanifest` still serve through
the local server; golden diff on a page with `<head>` metadata.

## M5 — Render module

**Change.** Move `core/render.php` → `core/modules/render/render.php`, the
image helpers (`resolve_image_value` stays in media; `render_image()`, `picture()`,
`image_placeholder()`, `image_placeholder_css()`) into `render/images.php`, the
logo/favicon resolvers (`site_logo_url()`, `site_favicon_url()`) into
`render/theme.php`, and `icons.php` in. Update
`core/bootstrap/front.php`, `core/bootstrap/admin.php` and `tests/bootstrap.php`
to the new `render.php` path.

**Verify.** Tests (theme, design, seo); the homepage and every layout render;
component CSS/JS collection and the image placeholder still appear in `<head>`.

## M6 — Forms module

**Change.** Move `forms.php` → `forms/submissions.php`; move
`core/form-submit.php` → `forms/submit.php` (with `form_rate_limit_ok()` moved
into `submissions.php`) and `core/form-token.php` → `forms/token.php`. Update the
two `require`s in `core/router.php` and the comments in `theme/partials/form.php`
and `platform/auth.php`.

**Verify.** Tests (forms, forms-http, csrf); a contact submission through the
local server stores a row and logs the notification in dev; a stale token is
refreshed by `/form-token`.

## M7 — Admin and operations modules

**Change.** Create `core/modules/admin/` (`admin.php`, `nav.php` — the
`admin_nav_active()` family from `admin/partials/sidebar.php` — and
`media-usage.php` from M2). Create `core/modules/operations/` with `export.php`,
`backup.php`, `content-package.php` (plus `utilities_package_sections()` /
`utilities_import_read()` from `admin/utilities.php`) and `health.php`.

**Verify.** Tests (admin, design, health, backup, export, settings); the sidebar
active state is correct on dashboard/content/category/messages; Utilities
export/backup/import preview all render; admin → Health loads; a fresh install
still seeds.

## M8 — Docs, names, and the direction test

**Change.**
* PHP function names to snake_case: `checkCache` → `check_cache`, `serveCached`
  → `serve_cached`, `serveFresh` → `serve_fresh`, `serveAdmin` → `serve_admin`,
  `serveMedia` → `serve_media`, `setNestedComponent` → `set_nested_component`,
  `reindexRecursive` → `reindex_recursive`, `processMenuItems` →
  `process_menu_items`, `sanitizeFilename` → `sanitize_filename`, `showToast` →
  `admin_toast`. Browser JavaScript keeps camelCase.
* Add the module-direction test to `tests/design.test.php` (verification point 7).
* Update `AGENTS.md` (the "Where things are" table and the `core/helpers/*`
  references), `README.md` (the `core/` line), `tests/README.md` (its suite table
  lists 4 of 30), this file's own `core/helpers/setup.php` reference under "Rules
  every phase follows", and in-code comments naming moved files
  (`theme/theme.php`, `admin/partials/docs-content.php`, `core/router.php`,
  `theme/partials/form.php`).

**Why the direction test belongs in the suite:** `tests/design.test.php` is
already source-level (it greps markup and translation keys), so a structural
assertion is in keeping, and it is what stops the next change from quietly
reaching back up out of `platform`.

**Verify.** `grep -rnP '^function [a-z]+[A-Z]' core admin` returns nothing
(JS excluded); a repo-wide grep for every old path returns nothing outside
`old-plan.md`; tests pass with the new suite.

## M9 — Optional, confirmed separately

* Split `platform/access.php` further if roles and capabilities outgrow one file.
* Deduplicate the category and tag admin pages: `bulk.php` is ~87% identical,
  `edit.php` ~78% and `index.php` ~63%. Extract the shared bulk routine first;
  treat the list and form pages as a larger job. URLs, markup and language keys
  stay identical.
* Factor the two identical `renumberContainer()` copies
  (`content-editor.js`, `menu-editor.js`) into one shared admin script.

## Non-goals

* No change to output, URLs, stored data, markup, CSS classes, schema, language
  keys or the component/theme contract.
* **No plugin system.** No manifests, discovery, registry, autoloader,
  namespaces or classes. The loader stays one explicit list.
* No reorganisation of `admin/`, `theme/` or `admin/assets/` (pages, partials,
  vendor, icons and previews are already grouped; moving admin pages would change
  URLs).
* Not untangling the two deliberate intra-module cycles (`cache ⇄ settings`,
  `content ⇄ redirects/search/versions/menus`), and not forcing `render` and
  `admin` apart from `content` — those are correct downward edges.
* No fix of `url()`'s `global $config` read (a real but separate behaviour
  change) and no cleanup unrelated to a phase.

---

# Track F — taxonomies

**Status:** shipped. One general taxonomy concept,
replacing the two hard-coded kinds. A theme declares any number of taxonomies in
`theme.php`; the CMS ships Category and Tag as the defaults, each content type
declares which ones it offers, and the admin manages them all the same way.

### Progress

* **F1 shipped** — the declaration layer (`platform/taxonomies.php`), the
  `$page['taxonomies']` read API, the manifest declarations, and the Health
  group.
* **F2 shipped** — routing resolves any declared `url_prefix`; redirects, the
  nested search filter (`?taxonomy[<name>]=`) and the menu taxonomy kind moved
  over.
* **F3 shipped** — one `admin/taxonomy/*` page set with `?type=`, a single
  `taxonomy` capability, one Collections link per declared taxonomy, generic
  `taxonomy_*` strings, and `/admin/category` + `/admin/tag` routed to it.
* **F4 shipped** — the editor renders one control per taxonomy the content type
  offers (single or multi per `multiple`), posts `taxonomies[<name>]`, enforces
  cardinality on save, and folds the legacy `category_id` / `tag_ids[]` fields
  into the generic shape. The content-list bulk action adds or removes a term
  from any many-per-item taxonomy the type offers.
* **F5 shipped** — `taxonomy.content_type` is retired: nothing reads or filters
  by it, `save_taxonomy()` and the content package write it empty, and the
  content-type tabs and field are gone from the taxonomy admin. The archive
  layout now comes from the taxonomy declaration (category → `blog-archive`,
  tag → `taxonomy`), the package keys terms by `taxonomy:slug`, the 54 unused
  `category_*` / `tag_*` language keys are gone, and the in-app, developer and
  project docs describe the model.
* **F6 shipped** — the sitemap lists every declared taxonomy archive that has at
  least one published item (priority `0.5`), and a term whose slug changes
  records a 301 from the old archive URL to the new one (`save_taxonomy()` calls
  `redirect_record_taxonomy_slug_change()`).
* **Two deviations recorded.** (a) The retired column is **not dropped**: SQLite
  can only `DROP COLUMN` on 3.35+, and a host that refused would then break every
  term save on a `NOT NULL` column. It is ignored and written empty instead; a
  later migration can drop it once the minimum SQLite is known. (b) Because an
  archive no longer claims a content type, its `og:type` is now `website` (not
  `article`) and its JSON-LD is `WebPage` — a deliberate, more correct change
  confined to taxonomy archive pages.

## Why

Category and tag are already the same thing in the data model — rows in
`taxonomy` with a free-text `taxonomy_type` — but the code treats them as two
fixed kinds:

* **Two near-duplicate admin page sets.** `admin/category/{index,edit,save,
  remove,bulk}.php` and `admin/tag/*` are the same screens with a different
  word; `bulk.php` is ~87% identical, `edit.php` ~78%, `index.php` ~63%.
* **A theme cannot declare a third.** There is no `taxonomies` key, so a
  "Topic", "Format" or "Location" classification cannot exist without core
  changes.
* **`category` and `tag` are special-cased in about a dozen places:** the
  router's archive prefixes and search filters, `redirects.php`,
  `menus.php` (item kinds), `seo.php` (article section), `content_from_row()`
  (`categories`/`tags` keys), the content editor's two controls and its save
  handler (`category_id` / `tag_ids[]`), the content list filter and bulk
  action, `content-package.php` (a term-type allowlist), the admin capability
  map, the sidebar, the menu picker, and the shipped theme's layouts.

The result is that adding a classification is a core change, and reading one in
a theme means knowing the two magic key names.

## The model

A **taxonomy** is a named classification declared by the theme. It owns terms;
content items link to terms. The CMS ships two defaults; a theme may override,
remove or add.

The taxonomy declaration owns the taxonomy's own identity and presentation:

```php
// theme/theme.php
'taxonomies' => [
    'category' => [
        'label'        => 'Category',
        'label_plural' => 'Categories',
        'url_prefix'   => 'category',
        'multiple'     => false,            // one term per item
        'layout'       => 'blog-archive',   // archive layout; 'taxonomy' when absent
    ],
    'tag' => [
        'label'        => 'Tag',
        'label_plural' => 'Tags',
        'url_prefix'   => 'tag',
        'multiple'     => true,             // many terms per item
        'layout'       => 'blog-archive',
    ],

    // A theme may add its own.
    'topic' => [
        'label'        => 'Topic',
        'label_plural' => 'Topics',
        'url_prefix'   => 'topic',
        'multiple'     => true,
    ],
],
```

| Key | Meaning |
| --- | --- |
| `label`, `label_plural` | Editor-facing names. Theme-declared text is shown as-is, like a content type's `label`; the built-in two resolve through `admin_trans()` so they stay bilingual. |
| `url_prefix` | First path segment of an archive (`/topic/design`). Defaults to the taxonomy name. Must be unique and not collide with a content type prefix or a reserved route. |
| `multiple` | `true` = many terms per item (tags), `false` = one (category). Drives the editor control and the save rule. Defaults to `true`. |
| `layout` | Archive layout. Falls back to `'taxonomy'`. |
| `primary` | Optional. Marks the taxonomy whose first term supplies the article `section` in SEO. Defaults to the first `multiple => false` taxonomy. |

**Which content types offer which taxonomies is declared on the content type**,
the same way it already declares `available_components`, `images` and `fields`:

```php
'content_types' => [
    'page' => [
        // no 'taxonomies' key → the page editor shows no taxonomy controls
    ],
    'blog_post' => [
        // …
        'taxonomies' => ['category', 'tag'],
    ],
    'portfolio_item' => [
        // …
        'taxonomies' => ['category'],
    ],
],
```

So the association is read in the direction the editor needs it (a type asks for
its taxonomies), while each taxonomy keeps its own label, prefix, cardinality
and layout. An absent key means none. A type listing an undeclared taxonomy is a
theme bug Health reports; a declared taxonomy no type lists is reported as a
warning (nothing can ever use it).

**Defaults and merge.** `taxonomy_defaults()` in core returns `category` and
`tag`. `theme_taxonomies()` merges the theme's `taxonomies` over them, keyed by
name:

* a theme entry with the same name overrides the default's keys;
* `'category' => false` removes a default;
* a new name adds a taxonomy;
* an absent `taxonomies` key leaves the two defaults, and an absent
  `content_types[...]['taxonomies']` leaves that type with none — so every
  existing theme keeps working unchanged.

**Terms are shared.** A term belongs to its taxonomy, not to one content type.
The current per-term `taxonomy.content_type` goes away: a "Topic" can apply to
blog posts and portfolio items at once, and one Category term is offered to both
`blog_post` and `portfolio_item`. The link table already records the item's own
type, so nothing else changes.

**One archive layout per taxonomy.** The taxonomy declares `layout`; the current
`taxonomy_layout` on a content type becomes a fallback only. A taxonomy shared
by several content types cannot vary its layout per type in this version (see
Non-goals).

## Where the concept lands

| Concern | Today | After |
| --- | --- | --- |
| Declaration | implied by the two literals | `theme.php` `taxonomies` + core defaults |
| Type ↔ taxonomy | implied by the term's `content_type` | content type declares `'taxonomies' => [...]` |
| Read API | `$page['categories']`, `$page['tags']` | `$page['taxonomies'][<name>]`, `content_taxonomies($page)` |
| Term admin | `admin/category/*`, `admin/tag/*` | `admin/taxonomy/*` with `?type=<name>` |
| Page capability | `category`, `tag` | `taxonomy` |
| Sidebar | two hard-coded links | one link per declared taxonomy, in the **Collections** group |
| Editor control | `category_id`, `tag_ids[]` | `taxonomies[<name>]` per the type's declaration |
| Archive route | `category/`, `tag/` literals | every declared `url_prefix` |
| Archive layout | content type's `taxonomy_layout` | taxonomy's `layout` |
| Search filter | `?category=`, `?tag=` | `?taxonomy[<name>]=` |
| Menu link kind | `type=category|tag` | `type=taxonomy` + `taxonomy=<name>` |
| Content package | allowlist `['category','tag']` | declared names |
| SEO `section` | `$page['categories'][0]` | the `primary` taxonomy's first term |
| Sitemap | content only | content plus taxonomy archives |
| Health | nothing | a new **Taxonomies** group |

## Theme-facing API

New helpers in `core/modules/content/taxonomy.php`:

```php
theme_taxonomies(): array                          // name => declaration, merged with defaults
taxonomy_config(string $name): ?array
content_type_taxonomies(string $type): array       // names the type offers, resolved
taxonomy_url(string $name, string $slug): string   // url('<prefix>/<slug>')
content_taxonomies(array $page): array             // name => list of term rows
```

A component or layout reads the one it means by name:

```php
<?php foreach (content_taxonomies($page)['topic'] ?? [] as $term): ?>
    <a href="<?= e(taxonomy_url('topic', $term['slug'])) ?>"><?= e($term['name']) ?></a>
<?php endforeach; ?>
```

`content_from_row()` sets `$page['taxonomies']` (keyed by declared name, each a
list — empty when the item has none). `$page['categories']` and `$page['tags']`
are kept as aliases for one release, then removed; the shipped theme moves to
the new key in phase F1.

An archive page keeps `$page['taxonomy']` (the term row, including its
`taxonomy_type` name) and `$page['items']`, and gains `$page['taxonomy_config']`
(its declaration) so a layout can title and style from the declaration rather
than a literal.

## Front-end routing

`route_request()` builds a prefix map from `theme_taxonomies()` and, when the
first path segment is a declared `url_prefix` and a slug follows, loads that
archive through the generalised `load_taxonomy_archive($name, $slug)`. Unknown
prefixes 404 as today. `/category/...` and `/tag/...` keep working because the
defaults declare those prefixes.

Collisions are a theme bug, not a runtime surprise: a `url_prefix` must not
duplicate another taxonomy's, a content type's `url_prefix`, or a reserved route
(`search`, `sitemap.xml`, `robots.txt`, `site.webmanifest`, `form-submit`,
`form-token`) or `admin` / `media`. Health reports each.

## Admin

One page set replaces the two:

```
admin/taxonomy/index.php    ?type=<name>          list, filter, bulk
admin/taxonomy/edit.php     ?type=<name>&id=…     add/edit a term
admin/taxonomy/save.php     POST                  save_taxonomy(<name>, $_POST)
admin/taxonomy/remove.php   POST                  remove_taxonomy(<name>, id)
admin/taxonomy/bulk.php     POST                  bulk_delete_taxonomies(<name>, ids)
```

* `admin_page_capabilities()` drops `category` and `tag` and gains
  `'taxonomy' => 'taxonomy.manage'`.
* The sidebar keeps its **Collections** group (`nav_collections`), positioned
  after the content-type links as today, and renders one link per declared
  taxonomy (`/admin/taxonomy?type=<name>`), each with its declaration's label.
  The group disappears when no taxonomies are declared. The active state is
  keyed on the `taxonomy` page plus `?type=`.
* The term form drops the content-type select (the content types decide where
  the taxonomy is offered) and keeps name, slug and description.
* **Old URLs keep working.** `admin/category.php` and `admin/tag.php` become
  three-line redirects to `/admin/taxonomy?type=category` (and `tag`), so
  bookmarks and muscle memory survive. They are removed once the redirects have
  served their purpose.
* Language: generic `taxonomy_*` keys in both files replace the used
  `category_*` / `tag_*` keys; the built-in labels still resolve through
  `admin_trans()` for the sidebar and page titles, while theme-declared labels
  are shown as written (confirmed: no translation keys for new taxonomies yet).

## Editor

The content editor renders one control per taxonomy the current content type
declares: a single `<select name="taxonomies[<name>]">` when `multiple` is
false, a multi-select (or checkbox list) `name="taxonomies[<name>][]"` when
true. A type with no `taxonomies` key — a Page, say — shows no controls at all.
`admin/content/save.php`:

* reads `taxonomies[<name>]`, drops ids whose term is not in that taxonomy, and
  enforces the cardinality (`multiple => false` keeps the first valid id);
* replaces the item's relationships for every declared taxonomy in one pass,
  inside the existing transaction;
* keeps `category_id` / `tag_ids[]` readable for one release so a stale form
  does not silently drop terms.

`admin/content/index.php`'s tag filter becomes a per-taxonomy filter, and the
bulk "add/remove tag" action gains a taxonomy selector (default the first
`multiple => true` taxonomy). `admin/content/bulk.php` and `duplicate.php`
switch from `taxonomy_type = 'tag'` to the selected taxonomy.

## Menus, redirects, package, SEO, sitemap

* **Menus.** A taxonomy link becomes `type = 'taxonomy'` plus a `taxonomy` name,
  added to the allowed kinds and offered by the picker for every declared
  taxonomy. Existing `type = 'category' | 'tag'` items are still resolved (read
  as taxonomy links) until re-saved.
* **Redirects.** `redirect_content_path()` and the reserved-path list recognise
  every declared `url_prefix`, not just the two.
* **Content package.** The term-type allowlist becomes "any declared taxonomy",
  so a package round-trips a Topic. Existing packages with `category`/`tag`
  terms import unchanged.
* **SEO.** The article `section` comes from the `primary` taxonomy's first term
  (category by default), not `$page['categories'][0]`.
* **Sitemap.** `generate_sitemap()` also lists every declared taxonomy archive
  that has at least one published item, with the term's `updated_at` as
  `lastmod` and the same `noindex`/visibility rules as content. Confirmed.

## Health

A new **Taxonomies** group in `theme_manifest_problems()`:

* every `url_prefix` is non-empty, lowercase `[a-z0-9-]`, and unique;
* no collision with a content type prefix or a reserved route;
* every content type's `taxonomies` names a declared taxonomy;
* a declared taxonomy that no content type lists is a warning;
* `multiple` is boolean and `layout` (when given) exists;
* at most one taxonomy is `primary`.

## Data and migration

The schema already carries what is needed: `taxonomy.taxonomy_type` is
free-text and `taxonomy_term_relationships` links terms to items. The one
change is retiring `taxonomy.content_type`:

* stop writing it in `save_taxonomy()` and stop reading it in the editor and the
  archive;
* a migration makes it nullable and leaves existing values in place (harmless),
  with a later migration free to drop it via `migrate_drop_column()`.

No new table, no data rewrite, and `UNIQUE(taxonomy_type, slug)` is unchanged.

## Phases

Each ships alone with the usual bar: `php tests/run.php` passes, the function
inventory moves only by the names the phase adds, and the golden-HTML set (the
Track E verification bar) is unchanged except where a phase deliberately changes
markup.

* **F1 — Declare and read.** `taxonomy_defaults()`, `theme_taxonomies()`,
  `taxonomy_config()`, `content_type_taxonomies()`, `taxonomy_url()`,
  `content_taxonomies()`; `$page` gains `taxonomies` (with
  `categories`/`tags` aliases); the shipped theme's layouts and `seo.php` move
  to the new API; `blog_post.taxonomy_layout` moves onto the category/tag
  declarations and the blog_post/portfolio_item `taxonomies` keys land; the
  Health group lands. No visible change.
* **F2 — Front end.** Router resolves any declared prefix; redirects, search
  filters (`?taxonomy[<name>]=`) and menus move over; `primary` drives SEO.
* **F3 — Admin unification.** `admin/taxonomy/*`, capability, the Collections
  links, language keys, alias redirects. No editor change yet, so the pages
  manage the same data the old ones did.
* **F4 — Editor.** Per-declaration controls, `taxonomies[<name>]` POST, save
  validation, content-list filter and bulk action.
* **F5 — Cleanup.** Stop writing/reading `taxonomy.content_type` (migration);
  content-package generalisation; remove the `category_*` / `tag_*` keys that
  are now unused; update `docs-content.php`, `DEVELOPERS.md`, `AGENTS.md` and
  `README.md`.
* **F6 — Sitemap and term slugs.** List taxonomy archives in the sitemap
  (confirmed); record a redirect when a term's slug changes, so the old archive
  URL keeps working.

## Test updates

`tests/` names category or tag in twelve suites. F1–F6 update them as the
behaviour changes: `content`, `http`, `search`, `menus`, `redirects`,
`duplicate`, `export`, `pagination`, `pagination-http`, `seo`, `theme`,
`admin`. New coverage: `theme_taxonomies()` merge/removal rules, a
theme-declared third taxonomy end to end (declare → type lists it → admin →
editor → archive → read in a layout), a type with no taxonomies showing no
controls, cardinality enforcement, prefix collision reporting, archive URLs in
the sitemap, and old `/admin/category` redirecting to the new page.

## Non-goals

* **Hierarchical taxonomies** (parent/child terms, a tree UI) — not asked for;
  the table has no `parent_id` and the admin has no tree.
* **Per-term custom fields**, term images or descriptions beyond the existing
  `description`.
* **Per-content-type archive layouts for a shared taxonomy** — one taxonomy has
  one `layout`; a theme that needs two looks declares two taxonomies.
* **A taxonomy manager in Settings** — taxonomies are structure, so the theme
  declares them in code, like content types and components.
* **Multi-language term names** — that is Track D.
* **Drag-ordering terms** — a `weight` key can wait until someone asks.
* **Changing how relationships are stored** — the existing link table stands.

## Decisions (confirmed)

1. **Shared terms** — a term can be used by every content type that offers its
   taxonomy. Confirmed.
2. **One admin page** at `/admin/taxonomy?type=<name>`, with a **Collections**
   sidebar group holding one link per taxonomy. Confirmed.
3. **Theme-declared labels are shown as written**, with no translation keys for
   them yet; the built-in Category and Tag stay bilingual. Confirmed.
4. **Search filters are nested**: `?taxonomy[<name>]=<slug>`. Confirmed.
5. **Taxonomy archives are added to the sitemap.** Confirmed.
6. **The type ↔ taxonomy association lives on the content type**
   (`'taxonomies' => [...]`), so a Page can offer none, a Blog Post Category and
   Tag, and a Portfolio Item Category. Confirmed as the requirement; the
   declaration direction follows the existing content-type pattern.

---

# Track G — visual page editor

**Status:** G1–G6 shipped. Track G complete. Decisions confirmed at the end of the track.

### Progress

* **G1 shipped** — editor render mode (`render_page()` / `render_components()`),
  top-level component wrappers, `admin/assets/editor-canvas.css`, the shared
  request-to-content builder in `core/modules/content/editor.php`, and the
  POST-only `admin/content/preview.php` endpoint. It builds the public path and
  taxonomy shape, writes nothing, skips raw site scripts, and renders both an
  assembled page and a rich-text post. Covered by `tests/editor.test.php` and
  `tests/editor-http.test.php`.
* **G2 shipped** — the editor shell for both modes: the admin navigation is
  hidden while the shared header (and its `main.js` controls) stays, Preview
  and Save move into a header-actions slot, and the page is a sidebar + canvas
  workspace. `admin/assets/editor-canvas.js` posts the form to the preview
  endpoint at a 500 ms debounce, loads the response into a same-origin iframe,
  restores scroll, and provides Desktop/Tablet/Mobile widths plus Auto/50–150 %
  scaling. The existing field source (component cards or the one rich-text
  field) remains in the sidebar for G3.
* **G3 shipped** — contextual sidebar panels (Page, SEO, Sections, Add section,
  Versions; Content for rich text) driven by `admin/assets/editor-panels.js`.
  The section panel hosts the real component container and shows only the
  selected card, so form order, Quill and nested children survive. The canvas
  gains section click-to-select, a hover/selected toolbar, and a section rail.
  The component library moved into the Add section panel; the old dialog is
  gone. `window.cmsEditor` exposes select/move/duplicate/remove/add/renumber,
  and selecting a disappearing card falls back to the first remaining one.
* **G4 shipped** — drag ordering from the **Sektioner** list and the canvas
  toolbar handle. Both use native HTML5 drag-and-drop, a drop line, and edge
  auto-scroll in the iframe; `cmsEditor.moveTo()` moves the real card and
  renumbers. New sections insert after the selected one instead of always at
  the end. Up/down toolbar buttons remain the keyboard path, and duplicate and
  remove stay on the existing confirm flow.
* **G5 shipped** — the section **Design** tab (Content / Design) and optional
  component `variants`. Top-level nodes carry `variant`, `class` and `html_id`;
  the builder validates declared variants, class tokens, unique safe ids, and
  renders a public `cms-section` wrapper only when a design value is set. The
  CTA component ships light/dark variants as the worked example. Duplicates
  keep the variant and classes but clear the id; an undeclared stored variant
  renders as the theme default and clears on the next save. Documented in
  `THEME_DEVELOPERS.md`.
* **G6 shipped** — below 1100 px the sidebar and canvas stack instead of
  squeezing; on phones the shared header keeps Save and the icon controls and
  drops the title/preview, while the panel toolbar still names the page. Coarse
  pointers get larger tabs, rows and canvas tools; focus rings, reduced motion
  and dark mode were checked. The old add zone and its insert-on-click
  bindings are gone; the picker partial is kept for Track I. `USERS.md`,
  `DEVELOPERS.md`, `THEME_DEVELOPERS.md`, `AGENTS.md`, `README.md` and the
  in-app help describe the new editor, preview endpoint and design values.

### Why

The content editor is a long form: component cards stacked in one column, page
settings in another, and **Preview** opens a separate tab. An editor cannot see
the page they are shaping, cannot select the section they mean, and gets no
feedback between saves.

The two Pixelverk builds already prove the interaction. The Laravel build is the
model: one **Save**, a canvas showing the rendered page, a sidebar that switches
to the selected section's fields, and a preview that follows edits. The Go build
confirms the same canvas, device switcher and drag ordering with a different
save model (block autosave). This track takes the Laravel interaction model; it
does **not** take its Livewire, Blade, Tailwind or Hugo architecture.

The pieces Micro CMS needs already exist: a PHP renderer that returns the whole
document, a token preview, a component editor that owns the form state, and
native drag-and-drop. The core new work is one server endpoint, an editor render
mode and a canvas/sidebar layer; the design tab is the one content-model
addition.

### What stays the same

* **The stored body keeps its shape.** A component node is still
  `{type, props, children}`, plus optional design keys (`variant`, `class`,
  `html_id`) on top-level nodes only. Paths (`0`, `0-1`) identify sections;
  existing content needs no migration.
* **One save path.** The form still posts to `admin/content/save.php`; the
  publish checklist, slug/taxonomy validation, versions and the one-minute
  autosave version stay. There is no per-block autosave.
* **Rich-text content types use the same shell, with one field.** `blog_post`
  and `portfolio_item` keep their one rich-text component; the canvas shows the
  real layout and the sidebar hosts the field in an **Innehåll** panel. They get
  no section list, add button, drag ordering or Design tab.
* **Public output is unchanged** unless a design field (variant, class, id) is
  set. The editor wrapper exists only in editor mode.
* **No new dependency, framework, bundler or build step.** The canvas and
  sidebar are plain JavaScript in `admin/assets/`.

### Compatibility notes

Checked against the current systems; these are the adjustments the track
depends on:

* **Admin shell.** Keep the shared header. `main.js` binds `#light-mode`,
  `#dark-mode`, `#sidebar-collapse` and `#sidebar-expand` without null checks;
  only the navigation sidebar is hidden.
* **CSRF and sessions.** Every admin POST is already CSRF-checked in
  `serve_admin()`. The preview fetch sends `X-Requested-With` so a failed check
  returns JSON, and the endpoint releases the session lock before rendering.
* **Render path.** `render_layout()` fills an unset path from `REQUEST_URI`; the
  preview builder sets the real path or canonical and active-nav output would
  point at `/admin/content/preview`.
* **Module direction.** `render` must not call `admin_asset()`; the admin
  endpoint passes the stamped editor stylesheet URL. `content-editor.js` is a
  module, so the canvas gets a narrow `window.cmsEditor` API. The new content
  file is registered in `bootstrap_core()`.
* **Preview is not a page.** No capability-map entry, sidebar link or
  `$pageHelp`; it returns a short 403/404 on failure.
* **Design is additive.** `variant`, `class` and `html_id` are optional
  top-level node keys; existing bodies stay valid and public output is
  unchanged when they are absent.
* **Rich-text field.** The one body field is built by `initRichTextField()` and
  posts as `components[0][props][<field>]`. Host `#rich-text-container` in the
  **Innehåll** panel and keep that name; `content_rich_text_body()` remains the
  save normalization.

### The model

**Editor render mode.** `render_page()` accepts an editor context. In it, each
top-level component is wrapped once:

```html
<div class="cms-editor-section"
     data-component-path="0"
     data-component-label="Hero Section">
  ...the component's own markup...
</div>
```

The wrapper is neutral in layout (`position: relative` only) and is the target
for selection outlines, labels and the section toolbar. A depth counter in
`render_components()` makes sure nested components are not wrapped. Editor mode
also loads `admin/assets/editor-canvas.css` into the document and skips the
site's raw header/footer scripts, so analytics snippets do not run on every
keystroke.

**The preview endpoint.** `admin/content/preview.php` is a POST-only endpoint.
It runs the same request-to-content builder as `save.php`, but **writes
nothing**. It checks the session, CSRF, `content.preview`, and
`can_edit_content()`/`content.create`, then renders the page and returns the
whole document with `Cache-Control: no-store` and
`X-Robots-Tag: noindex, nofollow`. `save.php` keeps permissions, autosave, the
checklist and persistence; the shared builder moves into
`core/modules/content/` so the two cannot drift.

**The canvas.** A same-origin iframe. The first render loads the document from
the preview endpoint; later edits debounce for about 500 ms, abort any in-flight
request, and write the new document into the iframe. Scroll position, the
selected section and the device/zoom settings are restored. Device widths are
1120 / 768 / 390 px; the scale is Auto, 50, 75, 100, 125 or 150 %. If the
document rewrite proves visibly janky, the fallback is to patch the body from
the same endpoint rather than add another mechanism.

**The shell.** Either editor mode sets `$editorShell = true`. The layout keeps
its shared header — help, theme switch, View site and the account menu — and
hides only the navigation sidebar. `admin/assets/main.js` binds the theme and sidebar
controls without null guards, so removing the header would throw at load and
take the rest of the admin's JavaScript with it. The header gets an
editor-actions slot for Preview and Save; the editor's own toolbar carries
back, the unsaved state and device/zoom. The editor content is a full-height
two-pane layout: a left sidebar and the canvas. Toasts and the shared confirm
dialog stay.

**The sidebar.** It has panels, not a second form:

* **Sida** — title, slug, parent, status/schedule, layout/header/footer, the
  content type's meta fields and images (excerpt, author, featured image,
  gallery, project link) and the checklist.
* **SEO** — the existing search/social fields and previews.
* **Versioner** — a link to the existing versions page with its count (the
  inline revision list is not part of this track).
* **Sektioner** — assembled pages only: the ordered top-level section list and
  **Lägg till sektion**.
* **Innehåll** — rich-text types only: the one Quill field, hosted in this
  panel instead of a section.
* **Section** — assembled pages only: when a section is selected, the page
  panels are replaced by that section's fields. The existing component container
  is hosted in this panel and only the selected top-level card is shown, so
  every card stays in the form in order, and names, Quill, media pickers,
  children and field state survive. **Tillbaka** returns to the page panel.

Nested components stay inside their parent's section panel exactly as they do
today. The canvas selects and reorders top-level sections only.

**Rich-text mode.** A content type with `editor => rich-text` uses the same
shell and canvas but a different sidebar: **Sida**, **SEO**, **Versioner** and
**Innehåll**. The canvas shows the real blog or portfolio layout — title,
author, featured image and the rendered body — so edits to the page meta update
it. There is one top-level component (the rich-text body); clicking it opens
**Innehåll**. The section list, add button, drag handles and Design tab are
absent, and the editor root carries `data-editor-mode="rich-text"` so the
canvas script does not render them.

**Ordering.** Assembled pages only. Native HTML5 drag-and-drop, no library. The
canvas toolbar and the **Sektioner** list both move the corresponding component
card in the form, call `renumberComponents()`, and refresh the preview. Delete
and duplicate reuse the existing component actions, including the confirm
dialog. Up/down buttons remain as the keyboard-accessible path. Rich-text types
hide the section list, add button and drag tools; their one body field cannot be
reordered or duplicated.

**The Design tab.** A component definition may declare variants:

```php
'variants' => [
    'dark'  => 'Dark band',
    'light' => 'Light band',
],
```

An empty value is the theme's own default and adds no class.

A top-level component node may carry `variant`, `class` and `html_id`. The
Design tab edits those three; **Innehåll** keeps the schema fields. It appears
on assembled pages only — a rich-text type has one body field and no section to
design. The values are validated on save (declared variant only, class tokens,
a safe id unique across the page) and rendered on the public wrapper only when
set. The tab follows the existing edit permission: every role that can edit the
page can use it, because Micro CMS has no external client role and authors can
already choose the layout, header and footer. There is no new capability.
Variants get `cms-variant-<key>` plus a `data-variant` attribute on the wrapper;
a theme styles them. This is the only content-model change in the track.

### Fixed constraints for this track

* No new dependency, library, framework or build step; no inline `<style>` in
  admin markup. Canvas-only CSS lives in `admin/assets/editor-canvas.css`.
* One explicit Save. The existing minute autosave (a version, not the live row)
  stays; per-block autosave does not.
* The preview endpoint never writes content, activity or cache.
* Paths, not stored ids, identify sections. The design keys are additive and
  optional; existing nodes stay valid without migration.
* Only top-level components are selectable, droppable and design-editable.
* Rich-text types share the shell and canvas but have one non-droppable content
  field and no Design tab.
* Every new admin string exists in both `admin/lang/en.php` and
  `admin/lang/sv.php`; every class used in admin markup exists in
  `admin/assets/style.css`; every editor page keeps its `$pageHelp` block.
* New files are world-readable (`644`); `storage/` stays writable.
* All interactions must have a non-pointer path: section select, reorder,
  duplicate, delete and add are reachable by keyboard.

### Phase table

| Phase | Delivers | Size |
| --- | --- | --- |
| **G1** | Editor render mode, top-level component wrappers, shared content builder, preview endpoint. No visible change. **Shipped.** | M |
| **G2** | Dedicated editor shell, live canvas, device/zoom, save/preview refresh, for assembled **and** rich-text types. Cards/fields stay in the sidebar for now. **Shipped.** | L |
| **G3** | Canvas selection, section overlay/toolbar, contextual sidebar panels, section list, add-section panel, rich-text **Innehåll** panel. **Shipped.** | L |
| **G4** | Assembled-page drag ordering, insert/duplicate/delete sync, keyboard ordering. **Shipped.** | M |
| **G5** | Design tab (assembled pages): variants declaration, `variant`/`class`/`html_id`, public wrapper. **Shipped.** | M |
| **G6** | Responsive/keyboard/dark polish, docs, dead-code cleanup, final verification. **Shipped.** | M |

### G1 — Editor render mode and preview endpoint

**Changes**

* Add the editor context to `render_page()` / `render_components()`: top-level
  wrapper with path and label, depth guard and no raw site scripts. The admin
  endpoint passes the stamped editor stylesheet URL; render only prints it, so
  the render module does not call `admin_asset()`.
* Add `admin/assets/editor-canvas.css` for the wrapper, outlines and toolbar
  (even though the toolbar is injected in G3).
* Move the request-to-content parsing out of `admin/content/save.php` into a
  shared function in `core/modules/content/` (register the new file in
  `bootstrap_core()`; there is no autoloader). `save.php` keeps permissions,
  autosave, checklist and persistence; the function returns the built content,
  selected taxonomy ids and validation errors without writing. Normalization
  and validation stay separate: the preview renders best-effort, while save
  keeps the strict errors.
* Build the preview `$page` with `id`, `type`, `slug`, `path`, `status`,
  `layout`/`header`/`footer`, `meta`, `components`, `taxonomies` and
  `updated_at`. The path must be set explicitly: `render_layout()` otherwise
  falls back to `REQUEST_URI` and the canonical URL and active nav would be
  `/admin/content/preview`.
* Resolve the posted taxonomy ids into the page's `taxonomies` /
  `categories` / `tags` shape, so blog and portfolio layouts render the same
  badges in the canvas that save would store.
* Add `admin/content/preview.php`: POST only, CSRF, `content.preview` plus
  ownership/create capability, no writes, editor render mode, no-store/noindex.
  It is an endpoint, not an admin page, so it gets no sidebar entry. Failures
  return a short 403/404 response, not the admin shell. After the permission
  checks, call `session_write_close()` before rendering so debounced previews do
  not serialize on the session lock or block the autosave POST.
* Keep the public render path byte-identical; editor-only markup never reaches
  it.

**Verify**

* `php tests/run.php` passes; existing save, preview-token, versions and
  content tests are unchanged.
* New `tests/editor.test.php`: editor mode wraps only top-level components;
  public mode has no wrapper; labels/paths match; nested components are not
  wrapped; a rich-text body is one wrapped top-level component and the
  `content_rich_text_body()` normalization is unchanged.
* New `tests/editor-http.test.php` (same child-server pattern as `http`):
  anonymous and wrong-user requests are refused; a valid request returns the
  posted title/body; a blog post's single rich-text body and its category/tag
  badges preview; CSRF is required; `content.updated_at`, `activity_log` and
  the cache directory are unchanged after a preview; headers are no-store and
  noindex; the canonical URL uses the page path, not the preview endpoint.
* Manual curl/server check that a draft, a new page and a blog post all render.

### G2 — Editor shell and live canvas

**Changes**

* Add the `$editorShell` flag for **both** editor modes: assembled and
  rich-text. Hide the admin navigation sidebar, keep the shared header
  (help/theme/account) and add a `$headerActions` slot for Preview/Save. Do not
  remove the header controls `main.js` expects. Hide the sidebar collapse/expand
  and mobile-menu buttons in the editor shell but leave them in the DOM.
* Widen and unpad `.main-container` for the editor and add the editor toolbar
  (back, unsaved state, device/zoom).
* Restructure the editor page into a sidebar + canvas region. Keep the existing
  page settings and the existing field source in the sidebar for this phase:
  component cards for assembled pages, the one rich-text field for written
  types. Put `data-editor-mode="components"|"rich-text"` on the editor root so
  the canvas script can branch.
* Add `admin/assets/editor-canvas.js`: fetch the preview endpoint with
  `X-Requested-With: XMLHttpRequest` (so a CSRF failure is JSON, not a redirect
  page), render into a same-origin iframe, debounce input/change at ~500 ms,
  abort stale requests, restore scroll and selection, and show loading/error
  state. A session expiry or non-HTML response must leave the last good canvas
  in place and tell the editor to reload. The endpoint URL comes from
  `url('admin/content/preview')` on the editor root, never a hardcoded
  `/admin/...` path, so subfolder installs keep working. Load the script after
  `content-editor.js`.
* Add device switching (1120/768/390), scale (Auto/50/75/100/125/150 %), Preview
  link and refresh after save.
* Add the language keys and admin CSS the shell needs.

**Verify**

* `php tests/run.php` passes; `design` sees every new class/key.
* Local server: edit title, a text field and an image; the canvas follows
  without saving. Save persists and the canvas reloads. Preview opens the token
  URL. Device widths and zoom behave. No console errors.
* Same check on a blog post and a portfolio item: the canvas shows their real
  layout and the one rich-text field still edits and saves.
* Draft, archived and new pages preview; a draft is not visible publicly.
* Screenshots at 1440 px and 1024 px; dark mode; no lost form state.

### G3 — Selection and contextual sidebar

**Changes**

* Inject a hover label, selected outline and section toolbar (edit, up, down,
  duplicate, delete) into the iframe; click a section to select it; Escape
  returns to the page panel. In rich-text mode, clicking the body opens
  **Innehåll** and the toolbar has no ordering, duplicate or delete actions.
* Add the section rail (dots) for jumping between sections, with the active dot
  following scroll. Rich-text mode has no rail.
* Add the sidebar panel system: **Sida**, **SEO**, **Versioner**, **Sektioner**,
  **Lägg till sektion**, the section panel and the rich-text **Innehåll**
  panel. Only the panels that apply to the editor mode are shown.
* Host the existing page settings, content-type meta fields/images and SEO
  fields and previews in **Sida**/**SEO**; keep their input names so
  `save.php` is unchanged.
* Host the existing component container in the section panel and show only the
  selected top-level card; the other cards stay in the form, hidden. Keep the
  container in form order so renumbering and saving are unchanged. Re-measure
  Quill when a hidden card becomes visible.
* For rich-text types, host `#rich-text-container` in **Innehåll** and make it
  the default panel; the hidden `components[0]` input keeps its current name and
  the save path is unchanged.
* Expose a narrow `window.cmsEditor` API from `content-editor.js` (select,
  move, duplicate, remove, add, renumber, refresh preview) for the separate
  canvas module; its functions are module-scoped today, not global.
* Reuse the component picker data/preview tiles in the add-section panel and
  remove the modal from the assembled-page editor. Remove or guard the old
  `component-picker` DOM bindings in `content-editor.js`; they assume the
  dialog exists.

**Verify**

* Select sections from the canvas and the list; fields match the section; edits
  update the preview; switching sections loses nothing.
* Quill, image/icon pickers, nested child cards and the remove confirm all work
  in the narrower panel.
* Blog post and portfolio item: **Innehåll** is the default panel, there is no
  section list/add/rail, clicking the body opens the field, and its edits reach
  the canvas and save.
* Sida/SEO/Versioner panels keep their fields and values; checklist state is
  unchanged. The shared header's help, theme and account controls still work
  and the console is clean.
* Keyboard: tab to the canvas, select a section, reach every toolbar action.
* Mobile/tablet fallback remains usable.

### G4 — Drag ordering

**Changes**

* Add drag handles to the canvas toolbar and the **Sektioner** list; drag a
  top-level section with a drop line, edge auto-scroll and a clear insert
  position. Rich-text mode has none of these controls.
* On drop, move the form card, call `renumberComponents()`, update selection and
  refresh the preview.
* Add insert-at-position for new sections, plus duplicate/delete from the
  toolbar with the existing confirm.
* Keep up/down buttons and the list as keyboard alternatives.

**Verify**

* Reorder from canvas and list; save, reload, and confirm both the editor and
  the public page use the new order.
* Nested children travel with their parent; paths stay unique; add/duplicate/
  delete produce the expected body.
* Dropping outside the canvas or on itself is a no-op; Escape cancels.
* `php tests/run.php` passes; no new console errors.

### G5 — Design tab (assembled pages)

**Changes**

* Show the Design tab only for assembled pages; a rich-text type has one body
  field and no section to design. Its editor root has no Design panel.
* Add optional `variants` to component definitions (key → label) and document
  the contract in `THEME_DEVELOPERS.md`. Include them in the editor's
  `availableComponents` payload so the Design tab can render the select.
* Store `variant`, `class`, `html_id` on the top-level component node. The
  shared builder validates them: declared variant, safe class tokens, a safe id
  unique across the page; a missing value stays empty.
* Carry those three through `initialComponents`, `createComponent`,
  `extractComponentData`, `renumberComponents` and `content_editor_set_component()`.
  Duplicate copies the variant and classes and clears the id (ids must stay
  unique). Keep them out of `props` so component schemas are unchanged; scope
  `extractComponentData()` to `.component-fields` so the node-level hidden
  inputs are not copied as props.
* Add the Design tab (variant select, CSS classes, HTML id), with the same
  counters/hints as other fields. It follows the existing edit permission; no
  new capability. The fields are normal form fields, so reorder keeps them and
  duplicate keeps the variant/classes (not the id).
* Render the public wrapper only when a design value is set:
  `cms-variant-<key>`, the custom classes and the id, all escaped.
* Add one or two variants to the shipped theme and the CSS that demonstrates
  them.

**Verify**

* `tests/content` and `tests/editor` cover validation, escaping and public
  rendering; `tests/design` covers keys/classes. Duplicate keeps variant/classes
  and clears the id; save tests assert the stored values.
* Invalid variant/class/id is rejected with a validation message; an author can
  set design values on their own draft, and the same validation applies.
* Public pages show the wrapper/variant only when set; existing pages are
  unchanged; every layout still renders correctly.
* A blog post or portfolio item shows no Design tab and no section tooling.
* Clear a design field and confirm the wrapper disappears.

### G6 — Polish, docs and cleanup

**Changes**

* Responsive behavior below 1100 px: the sidebar and canvas stack; on phones
  the shared header keeps Save and the icon controls, and controls keep
  touch-sized targets. A drawer/toggle was not needed for the stacked layout.
* Focus rings, iframe title, Escape/back behavior, reduced motion, dark mode.
* Update `DEVELOPERS.md`, `USERS.md`, `THEME_DEVELOPERS.md`, `AGENTS.md`,
  `README.md` and the in-app help for the new editor — assembled and rich-text
  — the preview endpoint and design fields.
* Remove the obsolete add zone and its bindings. Keep the component-picker
  partial for the Track I add dialog.
* Final screenshots of an assembled page, a selected section, the add panel, a
  blog post and a mobile width.

**Verify**

* Full suite; `find admin core theme *.php -type f ! -perm -o=r` prints nothing.
* All eight layouts render publicly and in the canvas; a saved page is visually
  identical whether opened normally or through the editor. A blog post and a
  portfolio item save and render identically through the new rich-text panel.
* Keyboard-only pass, 1024/1440 widths and dark mode.
* No cache files written by preview, no activity rows, no unsaved warning lost.

## Test updates

The PHP suite stays dependency-free. Add `tests/editor.test.php` for render
mode and design behavior, and `tests/editor-http.test.php` for the preview
endpoint, following the existing `http.test.php` child-server pattern. Cover a
blog post (one rich-text body, category/tag badges) as well as an assembled
page. Extend `content`, `theme`, `design`, `admin` and `http` only where the
behavior moves. Anything the suite cannot see — the iframe, drag-and-drop,
sidebar panels, device switching — is verified through the local server with
Chrome, and a screenshot is attached to the phase report.

Do not add Playwright, Puppeteer or another browser harness to the repository;
a temporary local script for verification is enough, as with the existing
screenshot work.

## Risks and checks

* **Wrapper layout.** A wrapper around every top-level component could change
  spacing in a theme. Check all eight layouts before G2; if one breaks, the
  fallback is to add the wrapper only in editor mode and apply design attributes
  through a narrower contract, not to rewrite the theme.
* **Admin header contract.** `main.js` assumes `#light-mode`, `#dark-mode`,
  `#sidebar-collapse` and `#sidebar-expand` exist and binds them without null
  checks. Keep the shared header (the plan now does) or guard `main.js` in the
  same phase; never remove the controls and leave the script as-is.
* **Render/module direction.** `admin_asset()` lives in the admin module. Pass
  the stamped editor stylesheet URL from the admin endpoint instead of calling
  it from render.
* **Preview URL in the SEO head.** Without an explicit page path, canonical,
  Open Graph and active-nav output use the admin endpoint URL. Set `path`, and
  keep the preview response out of search engines.
* **Design-field plumbing (resolved in G5).** `extractComponentData()` and
  `content_editor_set_component()` carried `variant`/`class`/`html_id`; duplicate
  and reorder keep them, and duplicate clears the id.
* **Removed variants.** Existing content may hold a variant the theme no longer
  declares. Render it as default (no variant class) rather than fatal; the
  editor shows the stored value as unavailable, and saving clears it unless a
  declared variant is chosen.
* **Quill and nested cards in a narrow panel.** Host the existing component
  container; never clone the fields. Test rich-text fields, media pickers and
  child cards before declaring G3 done.
* **Rich-text layout.** The body sits inside the blog/portfolio article header;
  the wrapper covers only the body. Title, author and featured image come from
  the page meta and update through the Sida/SEO panels, and clicking them does
  not select the body. That is expected, not a missing feature.
* **Validation feedback.** Save errors still follow the current toast-and-
  redirect path; this track does not add per-field error UI. Design and
  component validation use the same path.
* **Preview cost and flicker.** Full-document rendering on every debounce is
  the simple first version. If it flickers, patch the body instead; do not add
  a client-side renderer.
* **Preview/save drift.** Both must call the same builder. The G1 tests assert
  the previewed body equals the saved body for the same POST.
* **Draft fidelity.** The preview builds the page from the posted state; it
  does not read the stored row. An unsaved new page must preview too.
* **Security.** Preview is an authenticated write-shaped POST that performs no
  write. It still needs CSRF, capability and ownership checks, and no-store
  headers. When the CSP backlog item is picked up, it must allow the
  same-origin canvas iframe and the preview fetch.
* **Same-origin trust.** The canvas document runs with the admin origin, so
  content HTML and theme/component JavaScript can reach the parent. That matches
  the existing token preview (same origin, trusted editors and theme code); do
  not render untrusted HTML in it. A sandboxed canvas would need a
  `postMessage` bridge and is out of scope.

## Non-goals

* **Section tooling on rich-text types** — they have one body field; no add,
  reorder, duplicate, delete or Design tab.
* **Selecting or dragging nested children on the canvas** — children stay in
  their parent's sidebar panel.
* **Inline text editing** (contenteditable in the iframe) — clicking selects a
  section; fields stay in the sidebar.
* **Per-block autosave** — one Save remains the model.
* **Undo/redo beyond the version history** — revisions are the recovery path.
* **Design fields on nested components** — top-level sections only.
* **A freeform/Webflow-style builder**, arbitrary absolute positioning,
  multi-select, or drag from the palette into an arbitrary page position.
* **An inline revision list** — Versioner links to the existing page.
* **Theme switching, live style editing, or new theme APIs beyond `variants`.**
* **A browser-test dependency in the repo.**

## Decisions (confirmed)

1. **Laravel interaction model** — live preview, one Save, contextual sidebar.
   Confirmed.
2. **Live preview from unsaved form state**, via a POST endpoint. Confirmed.
3. **Dedicated full-height editor shell**, admin navigation hidden. Confirmed.
4. **All content types use the shell and canvas**; rich-text types get one
   **Innehåll** panel and no section list, ordering or Design tab. Confirmed.
5. **Top-level sections on the canvas**, nested children in the sidebar.
   Confirmed.
6. **Design tab included for every role that can edit the page**; variants
   declared by the component definition. No new capability, and no stable ids
   or signed design tokens. This is the simple option chosen during the
   compatibility review: authors already control layout/header/footer. If
   design is ever restricted to administrators, revisit this with stable
   per-section ids.
7. **Paths identify sections**; no stored ids or body migration. Confirmed.
8. **One save path**; the existing autosave version stays, per-block autosave
   does not. Confirmed.
9. **Preview never writes**; it uses the same builder as save. Confirmed.

---

# Track H — Caddy + PHP-FPM fleet deployment

**Status:** H0–H5 shipped. All six decisions are confirmed.

## Why

The CMS is one Apache install delivered by `git pull`. An external control-plane
app may want one Micro CMS install per client site on a VPS behind Caddy and
PHP-FPM: the app provisions the install, writes its config, hands a signed-in
user to an existing CMS account and owns the vhost. The CMS therefore needs a
headless installer, a theme-demo install profile with an explicit empty option,
a Caddy request contract, a prepared release, a cutover command and a generic
SSO endpoint. This track adds that deployment target; it does not replace Apache
or prescribe a particular control-plane.

This is not a general CMS CLI or API. The only new commands are provisioning and
cutover helpers (`bin/install.php`, `bin/set-site-url.php`); content, media and
settings stay in the admin UI. The "no CLI" non-goal still means no
general-purpose CLI.

## SSO integration contract (any provider)

SSO is a generic handoff, not a control-plane feature. Any trusted provider can
use it by sharing a per-site secret and linking an existing CMS account; the
provider's own user ids and roles do not enter the CMS.

* Put a per-site secret in `security.sso_secret` (at least 32 characters). An
  empty or shorter secret disables the endpoint.
* Link an existing CMS account. The token names that account by its CMS
  username; the endpoint never creates users.
* Sign a short-lived token with that secret and POST it to `/admin/sso` from a
  small auto-submitting form (a submit button is the no-JS fallback), over
  HTTPS. The endpoint accepts POST only; a GET returns 404.
* Serve the form with `Cache-Control: no-store` and
  `Referrer-Policy: no-referrer`. Do not log the token, the form or the response
  body, and do not put the token anywhere except the request that consumes it.
* The account's stored CMS role is authoritative. The token does not carry or
  grant a role; extra claims are ignored. A provider that needs a narrower
  account creates it with that role, or links a different account.
* One secret per site. A secret shared across sites would let a token from one
  site be replayed on another.

The wire format is:

```text
token   = base64url(payload_json) + "." +
          base64url(HMAC-SHA256(secret, payload_json))
payload = {"sub": "<cms username>", "exp": <unix seconds>, "nonce": "<random>"}
```

`base64url` is unpadded and uses `-` and `_`; the secret is used as the raw UTF-8
bytes of the `security.sso_secret` string (generate 32+ random bytes and store
them as text). `sub` is the exact CMS username; `nonce` is a fresh random string
per token (16–128 URL-safe characters); `exp` is 60 seconds ahead (the CMS
accepts up to 300). Extra claims are ignored, so a provider can add its own
(`email`, `name`, a site id) without changing the CMS. The CMS compares `exp`
with its own clock, so keep the provider and CMS hosts on NTP.

The provisioning contract (release, config, CLI, `site_url`) is in H1–H3; it is
independent of how a provider signs the SSO token.

## Fixed constraints for this track

* One install per client site; no multisite, no theme switching, no
  client-uploaded PHP.
* Procedural PHP 8.0+, SQLite, no composer, framework or test framework. The CLI
  is plain PHP. A packaging shell script is not a build step.
* Schema changes go in both `core/bootstrap/setup.php` and
  `migrate_registry()`, and are idempotent.
* Apache and Caddy express the same request contract. A change to one is a
  change to both.
* The app owns provisioning and Caddy vhosts. The CMS owns site-scoped state.
  The app never reads or writes the CMS database; the CMS never accepts
  configuration from a request.
* One SSO secret per site; no global secret, no rotation UI.
* Theme and custom code stay staff-owned. The site-owner account edits content,
  not design or settings.
* Every new web-root file is `644`; `storage/` stays writable by PHP-FPM.

## Phase table

| Phase | Delivers | Size |
| --- | --- | --- |
| **H0** | Database readiness and the production guard; `busy_timeout`; WAL; the config-path fix. | S |
| **H1** | Installer functions, `bin/install.php`, theme-demo/empty/demo profiles, accounts, settings, permissions. | L |
| **H2** | `config.example.php`, `VERSION`, release/upgrade scripts, `bin/set-site-url.php`. | M |
| **H3** | `deploy/caddy/site.caddy`, PHP-FPM contract, HTTPS/`REMOTE_ADDR` verification, docs. | M |
| **H4** | `sso_nonces`, `login_user()`, `/admin/sso`, the handler, backup/health, tests. | L |
| **H5** | Docs, Apache parity, final full-suite and manual Caddy verification. | M |

H0 ships first. H1–H3 can be reviewed independently; H4 depends on H1 (the two
accounts) and H2 (the config and secret). H5 is last.

### H0 — Database and installer safety

**Changes**

* `db()` in `core/modules/platform/db.php`: `PRAGMA busy_timeout = 5000` after
  connect. Do not change `journal_mode` on every request; set WAL at install and
  from a migration, and let a refused WAL attempt be logged rather than fail the
  request.
* Add migration `2026_12_05_000018_sqlite_wal` (after `000017`) and set WAL after
  the schema is created in the existing installer block; H1 moves that call into
  `setup_schema()`. Migrations are not wrapped in a transaction, so the pragma is
  safe there; a filesystem that refuses it leaves the install usable.
* `database_is_ready()` in `index.php`: add its own `busy_timeout`, and tell
  missing, zero-byte, partial (no core tables), present-but-stale and ready
  apart (a small `database_file_state()` or a richer return). A lock or an I/O
  error is not evidence that the database should be deleted.
* `index.php`: `env` defaults to `production` (`config('env') ?? 'production'`,
  the rule `db()` already uses). In production, if `setup_completed` is false,
  or the database is missing/zero-byte/partial, send `503` with `Retry-After`
  and stop. Never unlink in production. A database with core tables is never
  sent to the installer or deleted, even when readiness fails: let the normal
  `migrate_before_read()` path try to upgrade it (and report the existing
  database-problem page if it cannot). In local/demo, a missing/zero-byte/partial
  database runs the installer; a database with core tables follows the same
  migration path.
* The installer decision uses that file state, not raw readiness:
  `setup_completed !== true || state is missing/zero-byte/partial`. A stale
  database continues to the normal path.
* The cache firebreak still runs only with `setup_completed === true` and a
  non-empty database file. A cached page is the one path that does not re-check
  readiness; the app never exposes an unready site, so accept that rather than
  adding a database check to every cache hit.
* `update_config_value()`: use
  `getenv('CMS_CONFIG_FILE') ?: CMS_PATH . '/config.php'`; after writing,
  `require` the file and confirm `setup_completed === true`; return false
  otherwise. Keep `CMS_SETUP_READONLY`.
* `index.php` and `config()` resolve the same absolute default
  (`CMS_PATH . '/config.php'`); the relative `'config.php'` fallback in
  `index.php` goes away. When `CMS_CONFIG_FILE` is set it must be absolute.
* Remove `-wal`/`-shm` whenever a database is removed or replaced (the local
  reset path and `test_fresh_database()`), so a stale WAL is never applied to a
  new file.

**Verify**

* A temp-config test of the production 503: `setup_completed=false`, a missing
  database and a partial database each return 503; none is deleted; a valid
  install still serves.
* A database with core tables but a missing column is not deleted and is not
  sent to the installer; the migration path runs. A locked/unready database is
  never unlinked, and a zero-byte file is still recoverable in local.
* `php tests/run.php`.

### H1 — Installer functions and CLI

**Changes**

* Refactor `core/bootstrap/setup.php` into functions, keeping it the schema
  source of truth: `setup_schema(PDO)`, `setup_settings(PDO, array $profile)`,
  `setup_users(PDO, array $profile)`, `setup_import_demo(PDO)`,
  `setup_mark_completed(string $configFile)`,
  `setup_install(array $profile): array`, `setup_web_run(): void`. The shared
  functions do not `header()`, echo HTML or `exit`.
* `index.php` calls `setup_web_run()` when the installer is needed. The web
  installer keeps the demo profile. `tests/bootstrap.php` calls
  `setup_install(['demo' => true])` in its seed subprocess; keep
  `CMS_SETUP_READONLY`.
* Baseline settings, written for every profile:
  * `site_title`, `site_url`, `site_language`, `timezone`, `contact_email`,
    `admin_default_language` from the CLI.
  * `default_layout`, `default_header`, `default_footer` from
    `theme_config()['defaults']`.
  * `content_prefixes` from each content type's `url_prefix` in
    `theme/theme.php`.
  * `menu_locations`: omit for `--empty` (the theme declares the slots;
    `get_menu_for_location()` already falls back to a same-named menu). The
    theme demo supplies it otherwise.
  * Keep `media_sizes`, `generate_webp`, `quality_webp`, `strip_metadata`.
* The default profile (no flag) and `--demo` import the active theme's demo:
  * Call `content_package_theme_demo()`, `content_package_merge()`,
    `content_package_plan()` and `content_package_import()`. This replaces
    content, imports menus and taxonomies, applies the demo settings and
    resolves `homepage: page:home` into `homepage_id`. The shipped demo has a
    published Home, menus, taxonomies and a 404 page, so `/` is a real page.
  * Import after the baseline settings and accounts. The default profile then
    applies the CLI environment settings (`site_title`, `site_url`,
    `site_language`, `timezone`, `contact_email`, `admin_default_language`)
    last, so they win over the demo's `"Awesome site"`; `--demo` keeps the demo
    settings for local work. In both, keep `homepage_id`, `content_prefixes`,
    `menu_locations` and the layout/header/footer defaults from the demo.
  * A theme with no demo folder installs empty (warn). A demo that fails
    `content_package_plan()` fails the install; do not leave a half-install.
* `--empty` skips the demo. It has no homepage, so `/` is the 404 fallback
  until the first page is published and set in Settings.
* Accounts:
  * Default and `--empty`: client (`editor`) and staff (`admin`); distinct
    usernames and emails; random passwords (`bin2hex(random_bytes(16))`);
    `last_login` null. Validate emails case-insensitively.
  * `--demo`: the three demo users (`admin`/`admin`, `editor`/`editor`,
    `author`/`author`) for local work.
  * The fleet roles are fixed (editor and admin); there is no `--client-role`.
    SSO only requires an existing account, and any account can be linked.
* `bin/install.php`:
  * Define `CMS_PATH`, `CORE_PATH`; load the config from `CMS_CONFIG_FILE`
    (absolute); define `STORAGE_PATH`; load the platform bootstrap; call
    `setup_install()`.
  * Required for the default and `--empty`: `--site-url`, `--site-title`,
    `--client-user`, `--client-email`, `--staff-user`, `--staff-email`.
    Optional: `--language` (default `sv`), `--timezone` (default
    `Europe/Stockholm`), `--contact-email` (default the staff email),
    `--admin-language` (default the language when it is en/sv, otherwise
    `en`), `--empty`, `--demo`, `--help`. `--empty` and `--demo` are mutually
    exclusive.
  * Default (no flag): the active theme's demo plus the two fleet accounts.
  * `--empty`: baseline settings and the two accounts, no demo content.
  * `--demo`: the theme demo plus the three demo users, with the current local
    defaults (`Awesome site`, `en`, `Europe/Stockholm`); no account or site
    arguments; local work only. It still refuses an existing database.
  * Validate: an absolute origin with no path/query/fragment; language in
    `admin_languages()` for the admin default; a two-letter site language; a
    timezone in `timezone_identifiers_list()`; valid emails; distinct accounts;
    usernames `[a-z0-9._-]{3,32}`; the config file exists and is writable; the
    storage directory is writable; no existing `data.sqlite`.
  * `umask(0002)`; create `storage/`, `cache/`, `logs/`, `sessions/`,
    `imports/`, `media/` as `0775` (setgid where possible); database `0664`;
    config stays `0640`.
  * Refuse an existing `data.sqlite` with exit 3; usage errors exit 2;
    config/write failures exit 4; database/schema failures exit 5; theme demo
    import failures exit 6. Success prints one JSON object to stdout with `ok`,
    `site_url`, `users` (including the generated passwords) and `version`;
    errors go to stderr.
  * On failure after creating the database, close the connection and remove
    `data.sqlite`, `-wal` and `-shm`; leave no half-install. The app removes the
    folder on failure.
  * The app's worker passes `CMS_CONFIG_FILE`; it does not pass the SSO secret
    or passwords in argv.
* `setup_mark_completed()` writes the loaded config and verifies the result.

**Verify**

* New `tests/install.test.php` (subprocess, temp config/storage):
  * default install: 2 users (editor/admin), 0 demo users, theme demo content,
    a published Home, `homepage_id` set, menus/taxonomies/404, the CLI settings
    correct (and `site_title` not "Awesome site"), `setup_completed === true`,
    and the repo's `config.php` unchanged.
  * `--empty`: 2 users, 0 content rows, no homepage, the CLI settings.
  * `--demo`: 3 demo users and the theme content.
  * a second run refuses with exit 3 and leaves the database unchanged.
  * missing/invalid args exit 2; duplicate emails/usernames exit 2; invalid
    timezone/language exit 2; `--empty --demo` exits 2.
  * a demo package that fails `content_package_plan()` is refused (unit or
    fixture); the installer's failure path leaves no database.
  * `CMS_CONFIG_FILE` is honored.
  * `umask 002` leaves the database and WAL/SHM group-writable.
  * a forced failure leaves no database file.
  * `php tests/run.php` still seeds the demo database through the refactored
    installer.
* Manual: install into `tests/.tmp`; the default install shows the theme demo at
  `/`; `--empty` shows the 404; sign in with a generated password.

### H2 — Release, config and cutover

**Changes**

* `config.example.php`: every key the app writes, including `env`, `url`,
  `setup_completed`, `storage_path` if used, `security.form_secret`,
  `security.sso_secret` (null), `session`, `security.login_*`,
  `cache_lifetime`, `activity`, `versions`, `trash`. The app copies/renders it;
  the repo keeps `config.php` for local development.
* `VERSION`: one line, bumped by the release script; the app records it.
* `deploy/build-release.sh`: produce `CMS_TEMPLATE_DIR` from an explicit
  manifest (not a `git archive` that cannot be tested from the working tree).
  Include `index.php`, `admin/`, `core/`, `theme/`, `bin/`, `deploy/caddy/`,
  `config.example.php`, `VERSION` and `.htaccess`; exclude `tests/`, `storage/`,
  `config.php`, the docs and plans, `reference*`, `.git` and the build script
  itself. Fail if an included path is missing.
* `bin/upgrade.sh` (POSIX sh + `rsync`): re-sync the template into a site root
  with `--delete`, excluding `config.php`, `storage/` and `theme/`; print the
  old/new `VERSION`. It does not reload Caddy or PHP-FPM; the app owns that. If
  the app uses atomic releases instead, this script is not needed.
* `bin/set-site-url.php`: load the config, validate an absolute origin with no
  path/query/fragment through a shared `validate_site_url()` in
  `platform/validate.php`, call `save_settings(['site_url' => $url])` (which
  clears the HTML cache), call `save_sitemap()`, print JSON, exit non-zero on
  failure. Refuse a missing/unready database. Keep it narrow; no generic
  `set-setting.php`.
* `admin/settings.php` uses the same `validate_site_url()` and, when the save
  changes `site_url`, refreshes the sitemap after `save_settings()`. Refresh
  after the setting is written: `site_origin()` is memoised, so an earlier read
  would keep the old origin.
* The app's `cms_url` and the CMS `site_url` are updated together at cutover;
  `config.php` is not rewritten.

**Verify**

* New `tests/release.test.php`: build into `tests/.tmp/release`; assert the
  included/excluded paths, `config.php` absent, `config.example.php` and
  `VERSION` present, no `tests/`, `storage/`, docs or `.git`.
* `bin/upgrade.sh` on a temp copy: a changed `core/` file is updated;
  `config.php`, `storage/` and `theme/` are untouched; `VERSION` changes.
* `bin/set-site-url.php` on a temp install: the setting changes, cached HTML is
  cleared, `storage/sitemap.xml` contains the new origin; an invalid URL exits
  non-zero; the real `config.php` is not rewritten. Saving `site_url` in
  Settings refreshes the sitemap the same way.
* `php tests/run.php`.

### H3 — Caddy and PHP-FPM

**Changes**

* `deploy/caddy/site.caddy`: a request fragment that assumes `root` is set by
  the app fragment and `{$PHP_FPM_SOCKET}` is in Caddy's environment. It:
  * blocks `core/`, `storage/`, `config.php`, `config.example.php`, `bin/`,
    `deploy/`, `tests/`, dotfiles, and direct files under `admin/` and `theme/`
    except `admin/assets/` and `theme/assets/`;
  * blocks every `*.php` except `/index.php`;
  * serves `theme/assets/`, `admin/assets/` and `/favicon.ico` directly;
  * routes everything else to `/index.php`, preserving the query string;
  * has no directory listing;
  * passes `HTTPS` to PHP (`env HTTPS on`, or
    `header_up X-Forwarded-Proto {scheme}`) and leaves `REMOTE_ADDR` as Caddy
    provides it; uses `resolve_root_symlink` when the app serves a `current`
    symlink;
  * documents that the app keeps `/admin/sso` out of query-string access
    logging as defence in depth; the POST token is not in the URL.
* `deploy/caddy/README.md`: the interface (`root`, `PHP_FPM_SOCKET`), the app
  fragment example, `caddy validate`, and the manual curl matrix.
* `.htaccess`: add explicit blocks for `bin/`, `deploy/`, `tests/`,
  `config.php`, `config.example.php`, dotfiles (except `/.well-known/` for an
  Apache/Certbot host) and `.php` files under `theme/assets/` and
  `admin/assets/`, matching Caddy. `tests/router.php` already refuses real
  non-asset files; add the same asset-`.php` block and keep its comment in step.
* Update the routing sections of `README.md`, `DEVELOPERS.md` and `AGENTS.md`:
  Caddy is the fleet target, Apache is still supported. The app's fragment owns
  hosts, TLS and `root`; the CMS fragment owns the request contract.

**Verify**

* `caddy validate --config` on a test Caddyfile that imports the fragment.
* Manual Caddy + PHP-FPM matrix: `/` 200; `/admin/login` 200; `/admin/sso`
  reaches PHP (not a Caddy 404); `/core/...` 404; `/storage/...` 404;
  `/config.php` 404; `/bin/install.php` 404; `/deploy/caddy/site.caddy` 404;
  `/.git/config` 404; `/theme/assets/...` 200; `/admin/assets/...` 200; an
  unknown path reaches PHP; no directory listing.
* `tests/router.php` matrix through `php -S`: the same blocked paths, assets,
  unknown-to-index and asset-`.php` cases.
* If Apache is available, run the same matrix through Apache + `.htaccess`;
  otherwise make it a documented release check.
* Confirm `$_SERVER['HTTPS']` is on (the session cookie has `Secure`; canonical
  URLs are `https`) and `REMOTE_ADDR` is the client address.
* `php tests/run.php` unchanged.

### H4 — SSO

**Changes**

* `login_user(array $user, string $method = 'password'): void` in
  `core/modules/platform/auth.php`: session regeneration, identity, auth
  fingerprint, preview token, CSRF clear, `last_login`, one `user.login` activity
  entry with `method`. `login()` verifies the password and calls it.
* `sso_nonces` in `setup_schema()` and migration
  `2026_12_05_000019_sso_nonces`: `nonce_hash TEXT PRIMARY KEY`,
  `expires_at INTEGER NOT NULL`; an index on `expires_at`.
* `core/modules/platform/sso.php`, loaded by `bootstrap_core()`:
  * `sso_token_verify(string $token): array` — base64url decode; HMAC-SHA256
    with `security.sso_secret` over the raw JSON payload bytes; `hash_equals`;
    payload `{sub, exp, nonce}` with an optional `iat`; `exp > now` and
    `exp <= now + 300`; a maximum token length; malformed or missing fields
    rejected. Unknown extra claims are ignored, so providers can add their own
    (`email`, `name`, a site id) without changing the CMS.
  * `sso_nonce_consume(string $nonce, int $expiresAt): bool` — `INSERT` a
    SHA-256 hash; false on a duplicate; prune expired rows opportunistically.
  * `sso_account_for(array $payload): ?array` — an exact `sub` (CMS username)
    lookup; no role claim, no auto-creation. The account's stored role is used
    unchanged.
  * `sso_rate_limit_ok(): bool` — failure-only counter in `form_rate_limits`
    with `form_type='sso'`, e.g. 10 per 10 minutes per IP.
  * `sso_request_is_secure(): bool` — HTTPS, or local development on localhost.
  * `sso_handle(string $token): array` — verify, rate-limit, account, nonce;
    return the user row or a generic error code; never log the token. An empty
    or too-short secret disables the endpoint.
* `admin/auth/sso.php`: a thin POST-only handler. Read `$_POST['token']`; a GET
  returns 404 and creates no session. A POST with a missing token is a generic
  400/403 failure. On failure set `Cache-Control: no-store`,
  `Referrer-Policy: no-referrer` and `X-Robots-Tag: noindex`, return a generic
  400/403 page, create no session. On success call `session_boot()`,
  `login_user($user, 'sso')`, set the same headers and redirect to `dashboard`.
  A disabled endpoint returns 404, so it is not advertised.
* `core/bootstrap/admin.php`: add `admin_is_sso_request()`; for `/admin/sso`,
  skip `session_boot()`, `session_timeout_check()`,
  `session_validate_identity()` and the POST CSRF check (required for the POST
  handoff), but still run `migrate_run()` and `route_admin_request()`. The
  handler starts the session only on success.
* `core/router.php`: add `sso` to the public admin routes.
* `perf.php`: for `/admin/sso`, log the path without the query string.
* `backup.php`: scrub `security.sso_secret` as well as `form_secret`; read the
  loaded config path (`CMS_CONFIG_FILE`) when it is set; update the backup
  README text that names the removed secret.
* `health.php`: warn when `security.sso_secret` is empty or shorter than 32
  characters; report `journal_mode` and whether `data.sqlite`/`-wal`/`-shm` are
  group-writable.
* `config.example.php`: `security.sso_secret => null`; `tests/config.test.php`
  gets a test value.
* Language keys in both `admin/lang/en.php` and `admin/lang/sv.php` for the
  generic failure page and any new Health strings.
* No session, no token in activity, no redirect to login on failure.

**Verify**

* New `tests/sso.test.php`: valid token; expired; wrong secret; malformed
  base64/JSON; missing/empty `sub`; over-long expiry; reused nonce; unknown
  user; extra claims ignored; an author account stays an author after login
  (the token cannot elevate); a disabled endpoint (empty or short secret)
  returns 404; no session on failure; successful session (`user_id`,
  fingerprint, preview cookie, `last_login`, activity); rate limit; HTTPS
  enforcement.
* New `tests/sso-http.test.php` (the `http` child-server pattern): a valid POST
  token reaches the handler and returns 302 to the dashboard with a session
  cookie; a POST with a valid token but no CSRF token is accepted (the route is
  exempt), while a wrong HMAC is rejected; a GET with or without a token returns
  404 and creates no session; replay fails; other admin POSTs still require
  CSRF; `/admin/dashboard` still redirects to login.
* Extend `tests/backup.test.php`: the SSO secret is removed from the backup
  config.
* Extend `tests/migrate.test.php`: the `sso_nonces` migration is idempotent.
* Extend `tests/design.test.php`: the new language keys exist in both files.
* `php tests/run.php`; manual click-through with a locally generated token.

### H5 — Docs, parity and final verification

**Changes**

* `README.md`: Caddy + PHP-FPM requirements, the CLI install, the
  release/upgrade scripts, SSO, and that Apache remains supported.
* `DEVELOPERS.md`: the Caddy request lifecycle; the installer entry and profile;
  the exact SSO token format and POST handoff; the release manifest;
  permissions; the cutover command and order.
* `AGENTS.md`: target runtime, commands, routing contract and the fleet notes.
* `USERS.md`: the fleet's two accounts are an editor and an admin; SSO is an
  optional login for any existing account; local passwords remain a fallback.
* `plan.md`: this track's status and the widened fixed constraints.
* `.htaccess`/`tests/router.php`: confirm the Caddy and Apache contracts match.
* The first-run/launch checklist: provision with the theme demo, replace its
  content, verify the homepage and menus, then point the domain. `--empty` is
  for a deliberately headless start.
* Final checks: `php tests/run.php`;
  `find admin core theme *.php -type f ! -perm -o=r`; the Caddy matrix; the
  Apache/`.htaccess` matrix if available; a temp provisioning run; a
  backup/restore of a provisioned site.

## Test updates

* `tests/install.test.php` — theme-demo default, `--empty`, `--demo`, second
  run, config path, permissions, failure cleanup.
* `tests/sso.test.php` — token, nonce, account, session, rate limit, HTTPS.
* `tests/sso-http.test.php` — POST handoff, GET rejection, replay, CSRF
  exemption, other admin routes.
* `tests/release.test.php` — template manifest, upgrade preserve,
  `set-site-url`.
* `tests/backup.test.php` — both secrets scrubbed.
* `tests/migrate.test.php` — `sso_nonces` idempotent.
* `tests/admin.test.php` / `tests/http.test.php` — no regression in the login
  and admin route contract.
* `tests/design.test.php` — language keys; no new admin page without `$pageHelp`.
* `deploy/caddy/README.md` — the manual Caddy matrix; the Apache `.htaccess`
  matrix if available; not part of `php tests/run.php`.

## Risks and checks

* **Token in logs.** POST puts the token in the body, not the URL, so it is not
  in browser history or the normal access log. The residual is a body-inspecting
  proxy/WAF; do not log the form or the response body. Keep `/admin/sso` out of
  query logging anyway, so a stray GET carrying a token is not recorded.
* **Login CSRF.** The SSO POST is cross-site by design, so an attacker with a
  valid token for their own account can make a victim's browser land in that
  account. The victim is signed in as the attacker, not the reverse; the
  single-use 60-second token and the trusted-provider model bound the impact. A
  state cookie is not available across domains; do not add a CSRF token the
  provider cannot obtain.
* **SQLite concurrency.** `busy_timeout` does not solve a deferred transaction
  that upgrades to a write and hits `SQLITE_BUSY`; if that appears under FPM
  load, switch the write paths to `BEGIN IMMEDIATE`. WAL is unsupported on some
  network filesystems; the fleet is local disk, and `db()` must not fail the
  request if WAL is refused.
* **File modes.** The installer's umask is not enough: PHP-FPM needs
  `UMask=0002` and setgid site directories, or FPM-created WAL/cache/session
  files will not be group-writable. The app sets the group; Health reports it.
* **OPcache.** If `opcache.validate_timestamps=0`, a config written by the app
  may not be seen by FPM until the pool is reloaded. The provisioner should
  reload FPM or document the setting.
* **Cutover drift.** `site_url` (the canonical origin) and the app's `cms_url`
  must be updated together. If they diverge, canonical/SEO output points at one
  host while the SSO form and admin links point at the other. Set both before
  exposing the public host.
* **Routing drift.** `.htaccess`, `tests/router.php` and
  `deploy/caddy/site.caddy` must express the same blocks. A new directory or
  entry point goes into all three; the manual matrix is the end-to-end check.
* **Caddy directive order.** `php_fastcgi` will execute any existing `.php`
  unless the block runs before it. Implement the contract as a `route` with the
  block first, and test `/config.php` and `/bin/install.php`.
* **Theme demo is placeholder content.** The default install publishes the
  theme's demo Home and pages; the app must stage/noindex and replace them
  before launch. The demo copy is in the theme's language, not translated by
  `--language`. `--empty` still 404s at `/` until the first page is published.
* **Client permissions.** `editor` can publish, delete and manage media/menus.
  If that is too much for a client, the fourth role is a separate decision, not
  a silent change.
* **Theme upgrades.** Preserving `theme/` means theme fixes do not ship. If a
  site's theme is not app-owned, the upgrade script needs a separate theme
  version.

## Non-goals

* No fourth `client` role; no per-client capability editor.
* No GET SSO handoff (the endpoint is POST-only); no SSO secret rotation UI.
* No CMS API, no app database access, no general-purpose CLI.
* No multi-site CMS, no theme switching, no client-uploaded PHP.
* No Caddy reload or vhost management from the CMS; the app owns that.
* No content import/migration from Hugo; no fleet monitoring; no Apache removal.
* No bespoke content generation beyond the active theme's demo; the app and
  staff replace the demo before launch.

## Decisions

All six decisions are confirmed.

1. **Fleet account roles — confirmed.** The fleet profile's two accounts are an
   editor (site owner) and an admin (operator). No fourth role. An editor can
   publish and edit any content, manage media, menus, taxonomy, redirects and
   forms, but cannot reach settings, users, activity or utilities. That matches
   "the site owner owns content; the developer owns design." SSO does not
   require these labels or roles: any existing CMS account can be linked, and
   its stored role is what applies. If the site is later handed over to the
   client to run on their own hosting, promote that user to `admin` on that
   install (Users page); the installer and the SSO secret/token format do not
   change. If the site owner must be narrower while the site is hosted for
   them, a `client` role is a separate change (roles list, labels, user UI,
   tests).
2. **Config location — confirmed.** `config.php` stays in the site root;
   `CMS_CONFIG_FILE` is supported for tests and alternate paths. The app writes
   the whole config from `config.example.php`; the installer only flips
   `setup_completed`. The CLI reads the path from `CMS_CONFIG_FILE`, absolute.
   `index.php` and `config()` resolve the same absolute default
   (`CMS_PATH . '/config.php'`). Backup includes the file and the upgrade
   preserves it.
3. **SSO handoff — confirmed.** POST to `/admin/sso` with the token in the form
   body; the provider returns an auto-submitting form (a submit button is the
   no-JS fallback). A GET returns 404. Tokens are 60-second single-use, with
   `Cache-Control: no-store` and `Referrer-Policy: no-referrer`. The POST is
   CSRF-exempt because the HMAC token is the authenticator and the endpoint
   does not rely on a session; the route still creates no session on failure.
4. **Theme-demo install — confirmed.** The default profile imports the active
   theme's demo content and settings (a published Home, menus, taxonomies and a
   404 page) and creates the two fleet accounts; the CLI's environment settings
   override the demo's site title. `--empty` skips the demo, so it has no
   homepage and `/` is the 404 fallback until the first page is published and
   set in Settings. `--demo` adds the three demo users for local work. A theme
   with no demo installs empty; a broken demo fails the install.
5. **Canonical origin and cutover — confirmed.** `site_url` is the canonical
   origin; `config.url` remains a path prefix. The installer sets it at
   provisioning; `bin/set-site-url.php` validates an origin, saves the setting,
   clears the HTML cache and regenerates the sitemap at cutover. The Settings
   save uses the same validation and sitemap refresh. `config.php` is not
   rewritten. The app updates `cms_url` at the same time; the two must agree.
6. **Apache support — confirmed.** Apache remains supported; Caddy is the fleet
   target, but `.htaccess` and `tests/router.php` stay and must match the Caddy
   contract. The H3 parity work adds the missing blocks for `bin/`, `deploy/`,
   `tests/`, `config.php`, `config.example.php`, dotfiles (except
   `/.well-known/` on Apache) and `.php` under assets. Dropping Apache is a
   separate product decision.

---

# Track I — Laravel-style editor sidebar

**Status:** I1–I3 shipped. Track I complete. Track G shipped the canvas and panels,
but a side-by-side review of the Laravel builder shows that the sidebar
information architecture is still the weak part: a permanent tab strip mixes
navigation with actions, and **Add section** is a peer tab that inserts on one
click. Track I reworks the sidebar and add flow only; the canvas, preview
endpoint, content model and theme stay as they are.

## Scope

Assembled pages get a root menu and pushed panels. Rich-text pages keep the
existing shell, open on **Content**, and have no sections or add action. The
add dialog lists **sections only** — no Layout or Block tabs, because the CMS
only inserts complete sections.

## Phases

| Phase | Work | Size |
| --- | --- | --- |
| **I1** | Root sidebar menu, pushed Page/SEO/Sections/detail panels, section list, panel footer and back paths. **Shipped.** | M |
| **I2** | Add-section modal with search, preview grid, explicit selection and Add action, placement hint. **Shipped.** | M |
| **I3** | Mobile drawer, focus/Escape/touch polish, CSS/JS cleanup, tests, docs and browser verification. **Shipped.** | M |

### I1 — Root menu and pushed panels

**Shipped.** The sidebar now opens on a Page/SEO/Versions/Sections menu with the
page path, status badge, section count and Add section button. Page, SEO,
Sections, Add and section detail are pushed panels with back paths; the old
horizontal tab strip is gone. The section list has drag handles, labels and
chevrons, with Add section below the list. Edit and design are the section
detail's tabs rather than per-row actions. Rich text opens on Content and can
reach the menu from its back button.

* The sidebar opens on a **menu**, not the Page fields and not a tab strip:
  - compact page card: title, path, status badge and preview link;
  - rows: **Page**, **SEO**, **Versions**, **Sections**;
  - one primary **Add section** button.
* Remove the horizontal Page/SEO/Sections/Add/Versions bar. Only one panel is
  visible at a time.
* **Sections** is its own panel: count, drag handles, labels with occurrence
  numbers, per-row edit/design actions, and Add section at the bottom.
* Selecting a row opens the **section detail** panel: content/design segmented
  control, fields and remove at the bottom.
* Page and SEO become pushed panels with a footer back action to the menu.
  Versions remains a link to the existing history page, not a rebuilt panel.
* Rich text: open on Content as today; the menu is still reachable from the
  panel back/footer. No Sections or Add there.
* Keep the existing `data-editor-group` field hosts and the component container;
  this is a sidebar shell change, not a field rewrite.

### I2 — Add-section modal

**Shipped.** Add section now opens `admin/partials/component-picker.php` as a
modal with search, preview cards and the placement hint. A card only selects;
the footer **Add section** button stays disabled until selection. Add inserts
after the current section or at the end, closes the dialog and focuses the
section back action. Escape, the close button and the backdrop close without a
change and return focus to the opener. The old Add panel and its one-click tile
handler are gone; only sections are listed.

* Replace the Add section panel with a modal dialog that evolves
  `admin/partials/component-picker.php`, using the existing admin dialog
  conventions (focus trap, Escape, backdrop close, focus returned to the opener,
  mobile sheet).
* No tabs. The dialog is one list of sections with:
  - search;
  - preview, label and description per card;
  - a selected state;
  - placement hint: “Added after <section>” or “Added last on the page”;
  - an explicit **Add section** footer button, disabled until a card is
    selected.
* Clicking a card only selects it. Nothing is inserted until the Add button is
  pressed. The new section is inserted after the currently selected section, or
  at the end when none is selected, then selected and previewed.
* Closing or Escape makes no change; reopening keeps no stale card selection.
* Remove the Add panel, its tile markup and the insert-on-click handler.

### I3 — Responsive, cleanup and verification

**Follow-up shipped.** The selected-section panel now shows the component fields
directly: the Components fieldset/legend and the card summary are hidden, the
fieldset border is removed, and a section heading sits above Content/Design.
Every panel's back link is moved to the end of the panel in the DOM, pinned to
the bottom of the sidebar as a full-width, button-style action, so tab order ends at it.

The redundant sidebar header is gone. The menu page card now carries the title,
path, status and visit link; Versions carries the history count. Save state
moved to the canvas bar, and **Back to content** sits at the bottom of the menu.
The drawer keeps only a small close bar on phones. Preview and Save moved from
the shared header to the canvas bar's top-right; the preview-status and
"edit in the sidebar" text are gone. The Content/Design segment is intrinsic
width rather than a full-width bar. Canvas-bar controls share one height and
align on their centers; the section rail was removed, and the preview viewport
has 1rem gutters. The section hover toolbar is a tight segmented grid: no gaps,
shared borders, and a single six-dot drag icon instead of the two-column
`⋮⋮` text.

**Shipped.** Below 900 px the sidebar is an off-canvas drawer with a backdrop
and an **Edit page** toggle; the canvas takes the full viewport height. Device
and zoom controls moved to the canvas bar, so they remain reachable with the
drawer closed. The add dialog becomes a narrow sheet on phones. Drawer focus and
Escape are explicit and do not fight the modal; modal Escape no longer closes
the drawer underneath. Dead add-panel CSS and references are removed, and the
user/developer/in-app docs now describe the menu, dialog and drawer.

* Below 900 px the sidebar becomes an off-canvas drawer with overlay and a
  header toggle; the canvas takes the full width. Replaces the current stacked
  panel/canvas layout.
* The add dialog becomes a full-height sheet on phones; touch targets and focus
  rings cover the new rows, tiles and footer.
* Remove obsolete tab CSS/markup, add the new panel/modal strings to both
  languages, and update `USERS.md`, `DEVELOPERS.md`, `README.md` and the in-app
  editor help.
* Final screenshots at 1440, 1024 and 390: menu, sections list, section detail,
  design, add modal before/after selection, mobile drawer.

## Verification

* Full suite and design suite pass; static checks require the new CSS classes
  and translation keys.
* Browser: menu opens first; each row opens exactly one panel; back returns to
  the menu or list; section selection survives moving between panels.
* Add modal: search filters; card click does not insert; Add is disabled until
  selection; placement is correct after a selected section and at the end;
  Escape/backdrop leaves the page unchanged; focus returns to the opener.
* Section list drag, row selection, design toggle, remove confirm and preview
  refresh still work; rich text has no Sections/Add.
* 1440/1024/390 and dark mode; no console errors; preview performs no writes.

## Decisions

1. **Root menu, not tabs.** The tab strip is what makes Add look like a peer of
   Page and SEO. The menu separates navigation from the Add action.
2. **Two-step insertion.** Select a card, then press **Add section**. This is a
   deliberate improvement over the reference, which still inserts on one card
   click.
3. **Sections only.** No Layout or Block tabs. The CMS adds complete sections to
   pages; child components remain inside their parent section.
4. **Add after the selected section**, otherwise at the end. The dialog always
   says which one applies.
5. **Rich text stays simple.** It opens on Content and gets no sections,
   add action or design.
6. **Drawer on phones.** The current stacked layout is usable but does not match
   the reference; a drawer gives the canvas the full width.

## Non-goals

* No Layout/Block insertion, no reusable block library, no new component types.
* No Livewire, Alpine or a new frontend dependency; keep the plain JS and
  server-rendered fieldsets.
* No URL changes for editor panels; panel state stays client-side.
* No redesign of the canvas toolbar, preview endpoint, content model or theme.

---

# Track J — admin Content Security Policy

**Status:** shipped. Decisions confirmed. The admin carries a per-request
nonce-based `script-src` policy; public pages keep the current headers and no
CSP.

## Why

Escaping and the existing baseline headers are the primary defence. A CSP adds
defence-in-depth against a missed escape or a content/theme bug executing script
in a signed-in user's browser. The public front is deliberately out of scope for
now: its HTML is cached without headers and serves raw header/footer snippets,
so a per-request nonce would not match cached inline scripts and the snippets
would need a policy of their own. The admin has neither problem: it is not
cached, its scripts are app-owned, and it carries no raw snippets.

## Scope and policy

`serve_admin()` sends this header before any output:

```text
Content-Security-Policy: script-src 'self' 'nonce-<nonce>'; object-src 'none'; base-uri 'self'; frame-ancestors 'self'
```

* `csp_nonce()` in `core/modules/platform/bootstrap.php` returns one random,
  base64 nonce for the request. Every inline admin script and the header use it.
* The policy value is built in the admin module (`admin_csp_header()`), and
  `serve_admin()` sends it before the session or any output, so the login pages,
  redirects, the 403 page and the editor preview all carry it. Public responses
  do not.
* No `default-src`, `style-src`, `img-src`, `connect-src` or `frame-src` is set;
  inline styles, Quill, the preview fetch, images and same-origin frames keep
  working. No `'unsafe-inline'`, `'unsafe-eval'` or `'strict-dynamic'`.
* External admin scripts are same-origin files, so `'self'` covers them. Inline
  scripts carry `nonce="<?= e(csp_nonce()) ?>"`.
* Nonces do not cover inline event handlers. The two `onchange="this.form.submit()"`
  controls (media upload and the form-inbox status select) become `change`
  listeners.
* The editor preview is fetched and inserted with `srcdoc`, so it inherits the
  editor page's CSP. The editor form carries that page's nonce (`csp_nonce`), and
  `preview.php` reuses it for the preview's inline component JS and echoes it in
  its own response header. The `<script>` in `render.php` is nonced only when
  `$page['editor']` is set, so public cached HTML is unchanged. The JSON-LD data
  blocks were checked in the browser and need no nonce.
* Inline `<script>` blocks live in 12 admin templates:
  `admin/partials/{layout,header,help,toasts}.php` and the page scripts in
  `admin/utilities.php`, `admin/content/{index,edit}.php`,
  `admin/taxonomy/index.php`, `admin/media/index.php`, `admin/messages.php`,
  `admin/menu/edit.php` and `admin/docs.php`.

## Phases

| Phase | Work | Size |
| --- | --- | --- |
| **J1** | Nonce helper, nonces on every admin inline script and the preview's component JS, the two inline handlers replaced by listeners, design/forms test updates. No header is sent yet. **Shipped.** | S–M |
| **J2** | Send the admin policy, HTTP/preview tests, browser verification, docs and plan updates. **Shipped.** | M |

### J1 — Nonces and inline-handler cleanup (no header)

**Shipped.** Added `csp_nonce()` and a nonce attribute to every admin inline
script and to the editor preview's component-JS script (only when the page is
rendered for the editor, so public output is unchanged). The two inline
`onchange` controls now carry `data-autosubmit` and submit from `change`
listeners in their page scripts. `tests/design.test.php` guards the nonce and
bans inline handlers in admin markup, and `tests/forms-http.test.php` asserts
the new marker. No CSP header is sent yet.

* Add `csp_nonce()` to `core/modules/platform/bootstrap.php` and the nonce
  attribute to every admin inline `<script>` and the preview's component-JS
  script.
* Replace the two `onchange` handlers with `change` listeners in their pages'
  existing scripts.
* Extend `tests/design.test.php`: every admin PHP inline `<script>` (no `src`)
  must carry a nonce, and admin markup must contain no inline `on*=` handler.
* Update `tests/forms-http.test.php`'s handler assertion to the new marker
  rather than the removed `onchange`.
* Verify: `php tests/run.php`; the admin pages and the editor behave as before
  (no CSP is enforced yet); the grep checks for a nonce on every inline script
  and for no inline handlers.

### J2 — Enforce and verify

**Shipped.** `serve_admin()` sends `admin_csp_header()` before any output. The
editor form posts its page nonce and `preview.php` reuses it for the srcdoc
preview (and its own header). The HTTP tests cover the admin header, nonce
match, per-request nonce and public absence; the preview test covers the reused
nonce with a JS-bearing component; the editor test keeps public renders free of
nonces. Browser verification covered every admin page that carries inline
script, the editor canvas/dialog/picker/save controls, the media upload and
inbox status controls, and the srcdoc preview with component JS, with no CSP
violations and a hand-injected inline script refused. The docs and the bootstrap
comment describe the policy and the public-page exception.

* Add `admin_csp_header()` in `core/modules/admin/admin.php` and send it from
  `serve_admin()` before any output. The baseline `security_headers()` is
  unchanged.
* Extend `tests/http.test.php`: an admin response carries the policy directives
  and a nonce that matches an inline script in its HTML; two requests use
  different nonces; a public front response still has no CSP header.
* Extend `tests/editor-http.test.php` (or `tests/editor.test.php`) with a
  preview containing a JS-bearing component (the core fallback
  `sample-component`): the preview header's nonce matches its inline component
  script, and the public front's render carries no nonce.
* Browser through the local server: every admin page with an inline script
  (dashboard, content list and editor, taxonomy, media, messages, menu editor,
  utilities, docs); the editor's canvas refresh, add-section dialog, image/icon
  pickers and save; the media upload and inbox status controls; no CSP
  violations in the console; a hand-injected inline script without the nonce is
  refused; the public front has no CSP and its raw snippets are unchanged.
* Update the `security_headers()` comment, `README.md`'s security line,
  `DEVELOPERS.md`'s security model, and `AGENTS.md` (the inline-script nonce and
  no-inline-handler convention, plus the reason public pages have no CSP).
  Mark Track J shipped in this file.
* Verify: `php tests/run.php`; `find admin core theme *.php -type f ! -perm -o=r`
  prints nothing; the diff is reviewed.

## Verification

* `php tests/run.php` passes, including the new admin-CSP and preview assertions.
* Admin responses carry the policy; public responses do not; the nonce matches
  the inline scripts in the response; two admin requests do not share a nonce.
* In the browser, all admin screens and the editor preview work with no CSP
  violations, and an inline script without the nonce is blocked.
* Public cached HTML and the raw header/footer snippets are unchanged.

## Non-goals

* No CSP on public pages. The cached HTML and raw header/footer snippets need
  their own design first; that is not part of this track.
* No report-only mode or report collector; the admin policy is enforced
  directly.
* No style, image, connection, frame or default restrictions, and no
  `'unsafe-inline'`, `'unsafe-eval'` or `'strict-dynamic'`.
* No change to Quill, the editor UI, the caching, the theme contract or the raw
  header/footer/custom-CSS settings.

## Decisions (confirmed)

1. **Admin-only.** Public pages stay on the baseline; the caching and raw
   snippets make per-request nonces a separate problem there.
2. **Script-only policy.** `script-src 'self' 'nonce-…'` plus `object-src
   'none'`, `base-uri 'self'` and `frame-ancestors 'self'`; no `default-src` or
   style/image/connection restrictions, so inline styles and Quill keep working.
3. **Enforce directly.** No report-only step: the scope is testable and there is
   no report collector to make report-only useful.
4. **Nonces are per admin page request, and the preview reuses the page's
   nonce.** The header and the inline scripts in one response share it. The
   canvas preview is fetched and inserted with `srcdoc`, so it inherits the
   editor page's CSP; the editor form posts its nonce to `preview.php`, which
   uses it for the preview's inline component script and its own response
   header.
5. **No inline handlers.** The two existing `onchange` controls move to
   listeners rather than weakening the policy with `'unsafe-inline'`.

---

# Track D — multi-language front end

**Status:** D1–D17 shipped. Decisions confirmed; no localization follow-ups are
currently planned.
Revives the deferred design from `old-plan.md` and adapts it to the current
admin shell, generic taxonomies, content package, search, static export and
CSP.

## Why

A site may serve more than one public language. The site owner chooses the
locales in Settings, and an editor can open any page or content item in any
enabled locale from the same editor. The default language keeps every current
URL; each additional locale gets a prefix. A missing translation is not a 404:
the default content is served under the locale URL, marked `noindex, follow`
and canonical to the default, so language switching and internal links do not
break.

The current model is one content row per item. That row stays the
default-language record and owns the shared data; a new translation table holds
the localized fields. Default-language data, URLs, cached HTML and the output of
a one-locale site do not change.

## Model

### Locales

* A new ordered `locales` setting is the single list of enabled site locales.
  Settings → Languages edits it as one line per locale, `code` or
  `code:Label` (for example `en:English`, `sv:Svenska`). The first line is the
  default and labels fall back to the code. The order is the order of the
  editor tabs and the front language switcher.
* The first code is written to the existing `site_language` setting whenever
  the list is saved, so the installer, CLI and any remaining reader agree.
  When `locales` is absent (an upgraded site, or an install/CLI profile that
  only sets `site_language`), the list is that single default. The old single
  “Site language” field is replaced by the Languages group in Settings.
* Validation: at least one line; every code passes `validate_language_code()`
  and is unique; the default cannot change while any translation rows exist; a
  non-default code cannot equal a content-type prefix, a taxonomy prefix, a
  reserved front path (`search`, `form-submit`, `form-token`, `sitemap.xml`,
  `robots.txt`, `site.webmanifest`, `media`) or a root-level default content
  slug. Removing a locale hides it but keeps its translation rows.
* Saving the list clears the page cache and rebuilds the sitemap. Health gets a
  Languages group for invalid, duplicate or colliding entries and for
  translation rows whose locale is no longer enabled.
* Helpers: `site_locales()` returns the ordered locale entries, `default_locale()`
  is the first, `current_locale()` is request state (default outside a locale
  URL) and `locale_label()` gives the display label. The admin interface
  language stays the separate `admin_default_language`; site locales do not
  change the admin.

### Content and translations

* `content` stays the default-locale record and owns the shared fields: status,
  schedule and publish dates, layout, header, footer, parent_id, taxonomies,
  authorship and timestamps. Its title, slug, meta and body are the default
  language.
* New table, in `setup.php` and an idempotent migration:

  ```text
  content_translations(
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    content_id INTEGER NOT NULL,
    locale TEXT NOT NULL,
    title TEXT NOT NULL,
    slug TEXT NOT NULL,
    meta JSON,
    body JSON NOT NULL,
    search_text TEXT NULL,
    created_at INTEGER NOT NULL,
    updated_at INTEGER NOT NULL,
    UNIQUE(content_id, locale)
  )
  ```

  plus an index on `(locale, slug)`. A default-locale row is never stored.
  Purging content deletes its translation rows; the trash keeps them.
* Translated fields are title, slug, meta (SEO fields, content-type meta fields
  and declared images) and body/components. The top-level Design values live in
  body and travel with it. Everything shared stays on the base row.
* Slugs are localized. In locale L an item's slug is its translation's slug when
  a translation exists, else its default slug; a full path applies the same rule
  to every ancestor. The default locale's URLs are unchanged; locale L puts
  `/<L>/` before the type prefix (or at the root for a page). A locale URL
  renders the translation when one exists; otherwise it renders the default
  title, meta and body under the locale URL and is served `noindex, follow` with
  a canonical to the default URL.
* A translation exists once it is saved. Its title and slug are required and
  meta/body may be empty, so there is no per-field fallback. Translated pages
  are self-canonical; fallback pages are canonical to the default.
* The homepage is the configured content item in every locale: `/<L>/` is the
  locale home. Unknown paths under a locale keep that locale context for the
  404.

### Editor

* A locale switcher in the editor lists the default and every enabled locale.
  It is server-rendered links on the same edit URL with `locale=<code>` (the
  default omits the parameter), so changing locale reloads that version. The
  selected locale is a hidden form field, and save and preview keep it.
* Default locale: editing is today's editor, including shared fields, the
  publish checklist, autosave and Versions.
* Non-default locale: the editor edits only the translated fields — title,
  slug, Details/Images, SEO and the body sections — and notes that status,
  schedule, parent, layout/header/footer and taxonomies are shared and edited in
  the default language. The menu card shows the shared status and the translated
  title/path. Autosave and the Versions row are disabled or hidden.
* Opening a locale with no saved translation prefills the default title, slug,
  meta and body and marks the tab “not translated”; saving creates the row. An
  existing translation opens its saved fields.
* Translation saves use the same capability and ownership check as the base
  item. The shared content builder gains a locale branch, so save and preview
  share one validation path: title/slug required and unique within the locale,
  type and parent; meta and component validation reused; shared fields taken
  from the stored row. A translation save never changes the base row's shared
  fields or status. `preview.php` renders the current locale's draft, not the
  fallback.
* A translated slug change records a redirect from the old locale URL to the
  new one, including the first save when its slug differs from the fallback
  default slug. A base slug or parent change records redirects for every locale
  URL that moved (fallback paths follow the base slug). Translation saves
  invalidate cache and rebuild the sitemap.
* Content-list rows stay one per item and show language completeness when more
  than one locale is enabled (the saved locales and a count, with a link to open
  a missing locale in the editor).
* New content is created in the default locale; the switcher appears after the
  first save. There is no delete-translation action in this track; removing a
  locale from Settings hides its rows.
* Media usage and broken-link scans include translation meta/body (with the
  locale in the label/finding), so media used only in a translation is not
  reported orphan and translated links are checked.

### URLs, cache and SEO

* `current_locale()` is request state, default outside a locale URL. The front
  router recognizes a leading non-default locale segment, sets the locale and
  strips it before the existing type routing. Reserved endpoints (`form-submit`,
  `form-token`, `sitemap.xml`, `robots.txt`, `site.webmanifest`, `media`) stay
  global. The default locale is never a URL prefix.
* `content_url()` and the locale-aware loaders take an optional locale; null
  means the current locale. Admin and menu-editor calls keep the default; front
  theme calls, listing links and menu items pointing at content follow the
  current locale. `content_link_resolves()` understands locale paths.
* Taxonomy archives, taxonomy names and menu labels stay shared in the default
  language through D1–D7. D8 localizes menu labels, taxonomy terms and
  locale-prefixed taxonomy archives.
* The page cache key stays the request path (locale prefix included). While more
  than one locale is enabled, any content, translation, path or locale change
  clears the whole page cache, because a fallback page's body/canonical and
  ancestor slugs can change at several URLs; with one locale the current
  targeted invalidation stays. Preview remains no-store.
* SEO uses the current locale: `<html lang>`, `og:locale`/`og:locale:alternate`
  and JSON-LD `inLanguage`. Default and translated pages carry hreflang
  alternates for the default and every translated locale, with `x-default` at
  the default. Fallback pages are `noindex, follow`, canonical to the default
  and absent from the sitemap. The sitemap lists default and translated content
  URLs with alternates; D8 adds localized taxonomy archive entries.

## Phases

| Phase | Work | Size |
| --- | --- | --- |
| **D1** | Locale setting, validation/Health, translation table and migration, locale helpers and cleanup. No public URL or editor change yet. **Shipped.** | M |
| **D2** | Locale-aware front routing, loaders, content/menu URLs, fallback noindex, cache invalidation and path redirects. **Shipped.** | L |
| **D3** | Canonical, hreflang, `og:locale`, JSON-LD `inLanguage`, sitemap locale URLs and alternates. **Shipped.** | M |
| **D4** | Admin locale switcher, translation save/preview, completeness, media/link scans. **Shipped.** | L |
| **D5** | Theme UI translation files, front helper and language switcher. **Shipped.** | M |
| **D6** | Locale-aware search and translation index. **Shipped.** | M |
| **D7** | Content package, warm cache and static export for translations/locales. **Shipped.** | M |
| **D8** | Per-locale menu labels, taxonomy terms/slugs and taxonomy URL prefixes. **Shipped.** | L |
| **D9** | Per-locale site title/description/SEO/social-image settings, media usage and package text overrides. **Shipped.** | M |
| **D10** | Search and 404 language switchers, preserving search query/filters. **Shipped.** | S |
| **D11** | Theme-language overrides for content-type labels and form field/option labels. **Shipped.** | S |
| **D12** | Per-locale media alt text and descriptions with shared fallback. **Shipped.** | M |
| **D13** | Delete content and taxonomy translations, with redirects and refresh. **Shipped.** | M |
| **D14** | Render localized taxonomy descriptions in both stock archive layouts. **Shipped.** | S |
| **D15** | Localize public form validation and endpoint messages through theme language keys. **Shipped.** | S |
| **D16** | RTL direction for the public theme and admin, with logical CSS and mirrored controls. **Shipped.** | M |
| **D17** | Language tabs for admin language-aware forms, including the default language and no tabs on one-language sites. **Shipped.** | M |

### D1 — Locales, schema and locale context

**Shipped.** Added the ordered `locales` setting with the Settings → Languages
textarea, validation and `site_language` sync, a Languages Health group, and
the locale helpers (`site_locales()`, `default_locale()`, `current_locale()`,
`locale_label()`, line parsing/rendering and the collision checks). Added
`content_translations` to `setup.php`, the migration and purge cleanup, and
switched `<html lang>` and the maintenance page to `default_locale()`. Default
routes, HTML and the editor are unchanged. Tests cover the fallback, parsing,
collision validation, root-slug collision, Health and migration; the browser
check covered saving a valid locale list and the duplicate/default-change
refusals.

* Add the ordered `locales` setting and its Settings → Languages textarea
  (parsed in the same special-case style as `media_sizes`), validation,
  `site_language` sync, cache and sitemap refresh, and the Health group. Add the
  keys to both admin language files. Install and CLI need no new flag:
  `site_language` remains their default and the locale list starts as that one
  entry until it is edited in Settings.
* Add `site_locales()`, `default_locale()`, `current_locale()`, `locale_label()`
  and the collision helpers in platform. Replace direct `site_language` reads
  in render and maintenance with `default_locale()`.
* Add `content_translations` in `setup.php` and `migrate_registry()`; index it
  and delete translations when content is purged.
* Verify: settings validation, migration idempotence, locale helpers, Health;
  a one-locale site's HTML, URLs and cache behaviour are unchanged.

### D2 — Locale-aware front content and URLs

**Shipped.** The front router strips a non-default locale prefix, sets the
request locale and keeps reserved routes and 404s in context. Content, page and
listing loaders merge translations, walk localized parent slugs and mark
fallbacks; `content_url()` and the shipped menu, header and listing links follow
the current locale. Fallback pages are `noindex, follow`. With more than one
locale a content save clears the whole page cache, and base path changes record
redirects for default and fallback locale URLs. The default locale's URLs and
HTML are unchanged. Tests cover default/translated/fallback pages, the locale
home, nested paths, listings, menus, link resolution, cache invalidation,
fallback-path redirects and locale-aware redirect conflict checks; the browser
check covered the translated page, a fallback page, the locale home, the header
link and the untouched default page.

* Router: recognize and strip a non-default locale prefix, set the locale
  context, keep reserved endpoints global and keep 404s in the locale context.
  The locale home is the configured homepage in that locale.
* Loaders: merge a translation's title/slug/meta/body into the page, or set the
  fallback flag; walk localized slugs through parents. `content_url()` and the
  path helpers take an optional locale; front listings and menu content links
  follow the current locale, admin keeps the default.
* Set `<html lang>` from the current locale; mark fallback pages `noindex,
  follow`. `content_link_resolves()` understands locale paths.
* Content/base path changes invalidate cache for multiple locales and record
  redirects for every moved locale URL, including fallback paths.
* Verify: default URLs and HTML unchanged; `/<L>/` home; translated and fallback
  pages; nested localized paths; menus; cache refresh after a save; redirects.

### D3 — SEO, hreflang and sitemap

**Shipped.** Fallback locale pages canonical to the default URL and carry no
alternates; default and translated pages carry hreflang for the default plus
every translated locale and an `x-default` at the default. Head metadata adds
`og:locale` and `og:locale:alternate`, and JSON-LD carries `inLanguage`. The
shared `content_locale_alternates()` helper now lives in platform so SEO, the
sitemap and the later theme switcher use the same URL/translated/current data.
The sitemap lists default and translated content URLs with alternates and each
row's own lastmod; fallback and noindex entries stay out, and taxonomy archives
remain default. Tests cover head metadata, canonical/robots/hreflang,
`og:locale`, JSON-LD, the served sitemap and translation lastmods; the browser
check covered canonical, robots, hreflang, Open Graph and `inLanguage` on
default, translated, fallback and translated-home pages. The translation-save
call into `save_sitemap()` arrives with D4's translation save path.

* Fallback canonical to the default URL; hreflang alternates on default and
  translated pages for the default plus every translated locale; `x-default` at
  the default; fallback pages omit alternates and stay out of the sitemap.
* `og:locale`/`og:locale:alternate`, JSON-LD `inLanguage`; add the shared
  locale-alternates helper (code, label, URL, translated, current) for hreflang
  and the later theme switcher.
* Sitemap: default and translated content URLs with alternates and each row's
  own `lastmod`. Translation saves, base path changes and locale changes rebuild
  it. D8 adds localized taxonomy archive entries and alternates.
* Verify: `tests/seo.test.php` and `tests/http.test.php` head/sitemap checks;
  browser inspection of canonical, robots and hreflang.

### D4 — Admin translation editing

**Shipped.** The editor has server-rendered locale tabs (the default omits the
query parameter), a hidden locale field, a missing-translation marker and a
shared-fields note. An untranslated locale opens with the default title, slug,
meta and body prefilled; a saved translation opens its own fields. Non-default
editing hides status, schedule, parent, layout/header/footer and taxonomies,
disables autosave and the Versions row, and saves only the translation row. The
shared builder validates the translated title/slug/meta/body, reserves
effective locale slugs (including fallback base slugs), keeps the stored shared
fields and previews the locale draft rather than the fallback. Translation
saves log the locale, redirect moved locale URLs (including the first save from
a fallback slug), clear the page cache and rebuild the sitemap. The content
list shows saved/missing language badges and a count with links to the editor.
Media usage and broken-link scans include translations with their locale. Tests
cover the payload/preview/save paths, slug uniqueness, redirects, cache and
sitemap refresh, list completeness, scans and crafted shared-field posts; the
browser round-trip covered untranslated → save → preview → reload with no
console/CSP errors.

* Locale switcher in the editor, hidden locale field, locale-aware save and
  preview, translation loading (saved or copied from default) and the
  page-title/path updates. The shared builder gets a locale branch; save and
  preview stay in step.
* Translation validation, slug uniqueness, redirects on translated slug changes,
  cache/sitemap refresh, activity logging with the locale, and the new language
  keys and CSS for the switcher/indicator (both admin languages).
* Non-default editing hides shared fields, disables autosave and the Versions
  row; the content list shows a language-completeness indicator and links to a
  missing locale.
* Media usage and broken-link scans include translation meta/body with the
  locale in the label/finding.
* Verify: `tests/editor.test.php`, `tests/editor-http.test.php`,
  `tests/content.test.php`, `tests/media.test.php`, `tests/http.test.php`;
  browser round-trip of untranslated → save → preview → reload, and a crafted
  POST cannot change shared fields. No CSP regression (server-rendered links,
  nonce on any new inline script).

### D5 — Theme UI strings and language switcher

**Shipped.** Added `theme_trans()` with current-locale → default-locale → key
fallback and longest-first `:name` replacement, plus `theme/lang/en.php` and
`theme/lang/sv.php`. The shipped theme's search, pager, archive, card,
footer, form (including submit/default messages and the honeypot) and
accessible labels now use it; component labels, schema labels and default prop
values stay content/developer data. The header renders a language switcher
from `content_locale_alternates($page)` only when more than one locale is
enabled and the page has a locale version: content pages and the locale home.
Fallback links are valid, and taxonomy archives show no switcher. The in-app
theme guide and `THEME_DEVELOPERS.md` show the file and helper. Tests cover the
fallback chain, placeholder order, switcher markup, labels, fallback URLs and
the single-locale/taxonomy omissions. Browser checks covered the switcher and
content UI in English and Swedish, search and form labels in both, the Swedish
pager, the taxonomy archive's labels and missing switcher, and desktop and
mobile header layout.

* Add `theme/lang/<locale>.php` (key => text) and a front helper
  `theme_trans($key, $replace = [])` — named `theme_trans`, not `t()`, because
  the test harness already owns `t()`. Missing keys fall back to the default
  locale file, then the key; `:name` replacement follows `admin_trans()`.
* Move the shipped theme's user-facing literals (search, pager, archive empty
  states, form submit/default messages, accessible labels) into
  `theme/lang/en.php` and a `sv.php` translation. Component labels, schema
  labels and default prop values stay content/developer data.
* Render a language switcher in the shipped header when more than one locale is
  enabled, using the D3 alternates helper (labels from Settings); a fallback link
  is still a valid locale URL. It appears on content pages and the locale home;
  D8 adds taxonomy archives. Theme docs show the file and helper.
* Verify: `tests/theme.test.php` for the fallback chain and switcher markup;
  browser in each locale.

### D6 — Locale-aware search

**Shipped.** Translation saves compute `search_text` and update a separate
`content_translation_fts` index when it exists; the index is built on first
use, and the LIKE path works without FTS5. `search_reindex_all()` and
Utilities → Rebuild Search Index now reindex translations too, filling
pre-D6 translation rows and rebuilding both derived indexes. Non-default
search joins the translation row for that locale, searches its title and
search_text, and returns localized titles, slugs, excerpts and URLs while
excluding fallback pages. Content-type and shared-taxonomy filters and
taxonomy-name matching stay. The default `/search` remains unchanged; the
search page title/canonical and the header, search-form and pagination URLs
follow the locale. Tests cover both search backends, save/index/reindex/purge,
fallback exclusion, filters, localized URLs, pagination and form actions;
browser search checked both locales.

* Save translation search text on save (the column exists from D1) and add a
  translation index beside `content_fts`, using FTS5 when available and LIKE
  otherwise, like the current dual path. Rebuild the index once in this phase so
  translations saved before D6 become searchable.
* `/<locale>/search?q=` searches the translated title/search_text in that
  locale and returns localized titles, excerpts and URLs. The default `/search`
  is unchanged. Non-default search returns only items translated into that
  locale; fallback pages are noindex.
* Content-type and shared-taxonomy filters stay; the theme search form and
  links follow the current locale; UI strings come from D5.
* Verify: `tests/search.test.php` and `tests/http.test.php` for both query
  paths, result URLs and fallback exclusion; browser search.

### D7 — Content package and static export

**Shipped.** Content package items carry a locale-keyed `translations` map with
title, slug, meta, body and timestamps; settings documents always carry the
effective ordered `locales` list. The importer writes locales and keeps
`site_language` in sync, deletes and reimports translations with replaced
content, and old packages without translations still import. The planner
validates locale format, duplicates, collisions and default changes,
translation locales, slug validity and effective-slug uniqueness, component
references, and locale/root-content collisions. Warm cache and static export
enumerate the default and every enabled-locale URL for published content,
including fallback pages and locale homes, render each with its locale context,
and keep the relative asset rewriting working. The sitemap stays D3's
default-plus-translations set. The shipped theme demo remains default-only.
Tests cover translation/locale package round trips, replacement cleanup and
reindexing, planner validation, locale warm/export paths and asset rewriting;
the browser spot-checked a static default page, Swedish home and Swedish
translated page.

* Content package items carry their `translations` (localized title/slug/meta/
  body and timestamps); the settings document carries the `locales` list, which
  the importer writes and keeps `site_language` in sync. The package planner
  validates locales, translation slugs and references; importing replaces and
  deletes translations with the replaced content. Packages without translations
  import unchanged. The shipped theme demo can add translations but stays
  default-only.
* Warm cache and static export enumerate every accessible locale URL for
  published content (translated and fallback), render each with its locale
  context and keep the path/asset rewriting working. The sitemap remains D3's
  default-plus-translations set.
* Verify: `tests/export.test.php`, content package round-trip/plan tests, and a
  browser static-export spot check of a default and a locale page.

### D8 — Menu labels and taxonomy localisation

**Shipped.** Menu structure stays shared, with a label per enabled locale on
each item and the default label as fallback. Taxonomy terms carry a per-locale
name, description and slug. Archives use the locale's effective taxonomy prefix
and localized slug, with fallback pages, locale-prefixed taxonomy links,
searchable localized names/slugs, archive type labels, hreflang, the language
switcher, sitemap entries and static-export pages. Live taxonomy archives stay
outside the page cache by design; the export renders them directly.

Taxonomy prefixes use the theme's `url_prefix` as the fallback, optional
`url_prefixes` per locale, and Settings overrides per taxonomy and locale.
Health and Settings validate prefix syntax, per-locale uniqueness, content-type,
reserved-path and locale-code collisions. Prefix changes clear the cache and
rebuild the sitemap. Term slug changes record redirects for the affected default
and locale archive URLs.

The taxonomy editor saves per-locale term fields, the menu editor saves
per-locale item labels, and content packages carry taxonomy translations, menu
labels and taxonomy prefix overrides. Packages validate those translation
locales, effective slugs, label maps and prefix settings. Default-locale changes
are refused while taxonomy translations or menu labels exist, matching content
translations. The shipped theme demo stays default-only. Tests cover the
declaration, CRUD, routing, search, sitemap, static export, packages and admin
editor; browser checks covered Settings, the taxonomy editor, menu labels and a
static Swedish taxonomy archive with fallbacks.

### D9 — Per-locale site settings

**Shipped.** Site title, site description, SEO title suffix and default social
image can have non-default locale overrides under Settings → Localized site
settings, falling back to the shared value. The front header and SEO metadata
use the current page locale; the global web manifest uses the default locale.
Media usage scans localized social images.

Content packages carry localized text overrides (`localized_site_settings`) and
the shared title suffix; per-locale default social images stay site-local.
Package planning validates locale keys, allowed fields and default-locale
changes, and the shared package key now uses the real `seo_title_suffix` name.
Changing the default locale is refused while localized site settings exist.
Tests cover the helper, header, SEO, manifest, media usage, Settings rendering
and package round-trips; browser checks covered saving the Settings group and
the default-locale refusal.

### D10 — Search and 404 language switchers

**Shipped.** The header switcher now appears on search results and 404 pages.
Search links keep the current `q`, `type` and taxonomy filters; a 404 content
page follows its translations and fallbacks, while a synthesised 404 links to
each locale's home. Tests cover the switcher helper, header rendering, search
links and 404 responses.

### D11 — Theme-manifest labels

**Shipped.** Search result type labels and public form field and option labels
can be overridden from theme language files. The keys are
`content_type_<type>_label`, `form_<formType>_<field>_label` and
`form_<formType>_<field>_<option>_label`, falling back to the manifest label.
The stock language files carry the demo content types and forms. The shipped
search layout and shared form partial use the new helpers. Core validation and
generic submission message wording remains a separate follow-up.
Browser checks covered the Swedish contact form labels and search result type
label.

### D12 — Localized media metadata

**Shipped.** Media alt text and descriptions can have per-locale overrides for
enabled non-default languages in `media_translations`. Each field falls back
independently to the shared media row. The media inspector renders fields for
each other enabled language; clearing both removes that locale's override.
Image rendering uses the current locale's alt text, and the media save path
clears the page cache.

Deleting media and orphan-row cleanup remove translations too. The media
library search includes translated alt text and descriptions. Default-locale
changes are refused while media translations exist, in Settings and in the
content-package planner. Media metadata translations stay site-local, like
the media rows and default social images. Tests cover the helper, image rendering, deletion,
admin save, search and the package guard; browser checks covered saving in the
media inspector and the default-locale refusal.

### D13 — Translation deletion UI

**Shipped.** The content and taxonomy editors show a confirmed Delete
translation action for a saved non-default translation. Deleting a content
translation returns that locale to the fallback page, redirects the old locale
URL, removes its search-index entry and refreshes the cache and sitemap.
Deleting a taxonomy translation restores the base archive URL and redirects
the old archive. Homepage and unpublished content skip content redirects.

Deletion is logged and content packages export without the removed rows.
Tests cover both deletion functions, their redirects and outputs, the admin
forms and POST routes, and package export; browser checks covered both
confirmation flows.

### D14 — Taxonomy archive descriptions

**Shipped.** The stock `taxonomy` and `blog-archive` layouts render the term's
description under the archive header when present. The value is already
localized by `taxonomy_with_locale()` and falls back to the base description
when a language has no translation. Tests cover both layouts, a localized
description and the untranslated fallback; browser checks covered both layouts
and the fallback.

### D15 — Public form messages

**Shipped.** Public forms post to the locale endpoint
(`locale_form_submit_url()`), so validation and `/form-token` errors use the
page's language. Field labels, validation phrases and generic form endpoint
errors use theme language keys; the stock English and Swedish files carry
them. Notification emails and the admin inbox keep manifest/admin labels.
Tests cover localized validation, locale-prefixed endpoints and token errors;
browser checks covered the Swedish form action and visible validation message.

### D16 — RTL support

**Shipped.** `language_direction()` maps right-to-left language codes for site
locales and admin languages. Public pages, maintenance, admin pages and admin
authentication pages emit `dir="rtl"` for those locales. The web manifest
declares the default language and direction.

The theme and admin CSS use inline-start/end logical properties, with targeted
`[dir="rtl"]` overrides for off-canvas panels, editor transforms, floating
labels, form checks, Quill controls and directional icons. The admin direction
comes from the admin language, so adding an RTL admin language mirrors the
admin automatically. Tests cover the direction helper, RTL site HTML and
manifest; browser checks covered Arabic frontend layout, an RTL admin language
(temporary for verification), desktop and mobile off-canvas behavior.

### D17 — Language tabs in admin forms

**Shipped.** Settings, taxonomy, media and menu editors use a shared language
tab strip that includes the default language. A tab shows only that language's
fields; every panel stays in the form, so existing single-POST saves are
unchanged. The selected tab is remembered across reloads, and required fields
in hidden panels are relaxed client-side while server validation stays in
place.

The four site title, description, SEO suffix and social image fields now live
together under **Site title and SEO**, with a default-language tab and one for
each translation. Single-language sites render the fields directly with no
tabs; the content editor keeps its existing locale navigation tabs. Tests
cover the tab markup and single-language omission; browser checks cover tab
switching, required-field restoration, dynamically added menu rows and all
single-language screens.

## Verification

* `php tests/run.php` passes after every phase, with the suites named in each
  phase extended.
* A one-locale site keeps its current URLs, HTML, sitemap, cache files and
  editor; that is the regression bar.
* Browser through the local server: Settings → Languages (add, invalid, save,
  remove/re-add); the editor locale switcher (untranslated copy, save, preview,
  shared fields untouched); front default and locale URLs (translation,
  fallback, canonical, robots, hreflang); language switcher, locale-aware menu
  content links, search and static export output. D8 covers menu labels,
  taxonomy archives and their static-export pages; D9 covers the Site title and
  SEO save and the default-locale refusal; D10 covers search and 404
  switchers; D11 covers theme-language content and form labels; D12 covers
  localized media metadata; D13 covers content and taxonomy translation
  deletion; D14 covers archive descriptions; D15 covers public form messages;
  D16 covers RTL direction and mirrored layouts; D17 covers admin language tabs
  and single-language omission.
* Migration idempotence; purge cleanup; media/link scans; content package
  round-trip; `find admin core theme *.php -type f ! -perm -o=r` prints nothing.

## Risks and checks

* **Default output must not move.** The default locale is never prefixed; the
  old suites plus a default-URL/HTML check are the regression bar.
* **Stale cache.** With more than one locale, content/translation/locale writes
  clear the whole page cache; tests assert a fallback and a translated URL both
  refresh after a save.
* **Prefix collisions.** A locale code can shadow a content type, taxonomy
  prefix, reserved path or root page; validation and Health reject it.
* **Editor writes.** A translation save must never change status or shared
  fields; a crafted POST that includes them is ignored.
* **Data loss.** Media/link scans include translations, the package round-trip
  carries them, and purge deletes them; removing a locale keeps rows.
* **Preview/save drift.** Both use the same locale-aware builder, as today.
* **Search index.** FTS5 remains optional; the LIKE path must return the same
  locale results as FTS.
* **CSP.** New admin locale UI is server-rendered; any new inline script follows
  the admin nonce and no-inline-handler rules.

## Non-goals

* No automatic locale detection, Accept-Language negotiation, redirect or
  machine translation.
* No translation of the admin interface; site locales are content locales.
* Other site settings stay shared beyond D9's site title, description, title
  suffix and default social image.
* No locale-specific date or number formatting; the global date format and
  timezone stay.
* No translation version history or autosave; version history and autosave stay
  default-language only, and the editor disables them for non-default locales.
* No per-locale permissions, workflows, status, layouts, headers/footers,
  parent nesting or taxonomies.
* No separate content-list rows per locale; one row per item. Translation
  deletion is a planned localization follow-up; removing a locale still hides
  its rows.
* No per-locale content type URL prefixes; taxonomy prefixes are per-locale by
  D8.
* No change to default-locale URLs or data, and no new dependency.

## Decisions (confirmed)

1. **Locales setting.** One ordered list in Settings → Languages (`code` or
   `code:Label`), first is the default and writes `site_language`, labels
   optional; it replaces the old single Site-language field. Removing a locale
   keeps its rows; changing the default while translations exist is refused.
2. **Translated fields.** Title, slug, meta (SEO, content-type meta, images) and
   body for non-default locales; status, schedule, layout/header/footer, parent,
   taxonomies, authorship and dates shared; the default-locale row is unchanged.
3. **URLs and fallback.** Default URLs unchanged; non-default `/<locale>/...`;
   localized slugs with default-slug fallback; missing translation renders the
   default content at the locale URL, `noindex, follow`, canonical to the
   default; hreflang and sitemap include only the default and translated
   locales.
4. **Editor.** Locale switcher; an untranslated locale opens as a copy of the
   default and is marked untranslated; non-default edits translated fields only;
   preview follows the locale; autosave and version history stay default-only;
   translation deletion is handled by D13.
5. **Scope.** Theme UI strings and the switcher (D5), locale-aware search (D6),
   package/static export (D7) and menu/taxonomy localisation (D8) are in the
   track; media and broken-link scans include translations.
6. **Search.** Non-default search returns only content translated into that
   locale; default search is unchanged.
7. **Per-locale site settings (D9).** Site title, description, title suffix
   and default social image override per non-default locale with shared
   fallback. Front header/SEO use the page locale; the global manifest uses the
   default locale. Text overrides travel in packages, media references stay
   local, and changing the default locale while overrides exist is refused.
8. **Search and 404 switchers (D10).** Search links preserve `q`, `type` and
   taxonomy filters. A 404 content page uses its translations/fallbacks; a
   synthesised 404 links to each locale's home.
9. **Theme-manifest labels (D11).** Content type labels and form field/option
   labels use theme language keys with the manifest label as fallback. Core
   validation and generic form messages are D15.
10. **Localized media metadata (D12).** Media alt text and descriptions
    override per enabled non-default locale, each field falling back to the
    shared media row. Clearing both fields removes the override; changing the
    default locale is refused while media translations exist.
11. **Translation deletion UI (D13).** A saved non-default content or taxonomy
    translation can be deleted from its editor after confirmation. Content
    returns to fallback with a redirect, search cleanup and cache/sitemap
    refresh; taxonomy returns to its base archive URL with a redirect. Media
    overrides already clear by emptying both fields (D12).
12. **Taxonomy archive descriptions (D14).** Both stock archive layouts render
    the term's localized description when present; an untranslated language
    falls back to the base description.
13. **Public form messages (D15).** Forms post to their locale endpoint and
    public validation/endpoint errors use theme language keys. Notification
    emails and the admin inbox keep manifest/admin labels.
14. **RTL support (D16).** `language_direction()` drives document direction for
    site and admin languages. CSS uses inline logical properties with targeted
    RTL overrides; the manifest declares language and direction.
15. **Admin language tabs (D17).** Language-aware admin forms include the
    default language as a tab; single-language sites show no tabs. Every
    language panel stays in the form, so existing saves are unchanged.

---

# Localization follow-ups

All identified localization follow-ups are shipped through D17. No
localization follow-ups are currently planned.

---

# Backlog

Confirm each before starting; none is scheduled.

* **Theme developer guide outside the app** — publish the in-app guide as a
  standalone document for theme authors.
* **More admin languages** — a language file plus its strings; no mechanism work.
* **Media library cost at scale** — `media_usage_map()` makes one pass per library
  page and the tabs scan whole columns. Fine today; revisit if a library reaches
  tens of thousands of files.
* **One-time reindex on upgrade** — an install upgraded past old phase 20 needs
  Utilities → Rebuild search index before author names are searchable. A
  marker-guarded reindex would remove that manual step.

# Considered and not planned

* **Plugin/theme marketplace, visual builder, multisite, theme switching** — the
  product is one install, one theme; the theme's demo content and the integrity
  check cover the developer need.
* **REST/JSON API, headless, GraphQL, SDKs, general-purpose CLI** — a whole
  public surface to secure and version; static export covers simple static
  hosting. No general CMS CLI by design; migrations run on request and from
  Utilities. Track H adds only the narrow `bin/install.php` and
  `bin/set-site-url.php` provisioning/cutover commands.
* **E-commerce, membership, comments, front-end accounts** — a different product.
* **External CAPTCHA** — honeypot, signed token and per-IP rate limit are the
  dependency-free answer.
* **Scheduled expiry / auto-unpublish** — scheduling publishes; taking content
  down is a deliberate status change, not a timer.
* **2FA, per-resource ACLs, GDPR/consent suite** — effort out of proportion to
  the threat model of a small brochure site; the existing roles and audit log are
  the bar.
* **S3/CDN/file-storage adapters, offsite/scheduled backups, local backup retention** — hosting choices, not CMS features, and a backup is a download you keep rather than a pile on the server.
* **Publish webhooks and outbound integrations** — nothing should call out when
  content is published; the static export stays a command the operator runs.
* **RSS/Atom feeds** — a blog-era distribution channel with no audience for a
  brochure site, and the sitemap already covers crawler discovery.
* **Marketing/CRM integrations, maps, oEmbed, mega menus, custom taxonomies** —
  raw header/footer scripts are the integration point; the rest waits for a
  concrete requirement.
* **Download-and-restore backup button** — deliberately absent; a wrong database
  bricks the site. Restore stays a documented manual step.
* **Rich-text editor completion** (blockquote/table/HR buttons, a media-library
  insert for rich text, new-tab links, an internal page picker) — dropped.
* **Live style switch in preview** — dropped; the browser inspector is enough.
* **SMTP delivery** — dropped. Password reset keeps using the host's `mail()`,
  and a host that blocks it needs a relay at the host level, not in the CMS.
* **Reusable/global content** (a blocks or globals table for a shared CTA,
  banner, testimonials or FAQs) — dropped; a content-model addition only worth
  making if a client asks.
* **JavaScript-free public navigation and forms** — the admin UI and the public
  theme may both assume JavaScript, so no-script fallbacks are not a goal.

Content import/export, once listed as item 29, **shipped** as the content package
utility (old phase 15): `theme/demo/*.json`, `content_package_*` and the
Utilities Export/Import cards. It is not a non-goal.

# Open decisions

Track F's, Track H's, Track J's and Track D's D1–D17 decisions are settled and
recorded at the end of their tracks.

# Notes

* `old-plan.md` is history. It records how the shipped features were built and
  why; do not add new phases to it.
* Query-driven views and the page cache: the cache key is the path, so every
  cache decision point must know about query parameters (`index.php` firebreak,
  `checkCache()`, the write path). Pagination needed two guards, not one.
* One kind of content image, one owner: **media** are editor uploads in the
  `media` table, addressed by id (or by an absolute URL somewhere else).
  `render_image()` and `resolve_image_value()` accept those two and nothing else;
  a value that is neither renders the CMS placeholder box. The theme ships no
  content images — only its SVG icons, its component previews and the app icons
  the manifest falls back to — so there is no `img()` helper and no theme
  filename space to collide with a media id anymore.
* Scheduled publishing is request-triggered (at most once a minute via
  `storage/.publish-check`); there is no cron.
* `theme/theme.php` decides the component palette per content type; `setup.php`
  is the schema source of truth for fresh installs.
* Two permission traps have already cost debugging time: a new web-root file
  created `600` (blank 500) and a `storage/` directory the web user cannot write
  ("readonly database"). Admin → Health reports the second; the `find` command in
  the phase rules catches the first.
* Keep conditional state and feedback CSS (error/success colours, `.status-*`,
  empty states, `.field-error`, `.notice*`, `.off-screen`); a static grep finding
  no uses is not evidence they are dead.
