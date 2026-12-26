# Micro CMS — developer guide

Orientation for someone about to change this codebase. It describes how the
pieces fit and where to put a change; `README.md` is the product view and
carries the planned note, and `AGENTS.md` is the short rulebook.

---

## 1. What this is, and the constraints that shape it

A small, procedural PHP CMS on SQLite. One install per site, one theme.

The constraints are deliberate and are not an invitation to modernise:

* **PHP 8.0+**, no classes, no namespaces, no autoloader, no composer.
* **SQLite** through PDO. No ORM.
* **Apache** with `.htaccess`, **Caddy** with `deploy/caddy/site.caddy`, and
  **Nginx** with `deploy/nginx/micro-cms.nginx`; every request routes through
  `index.php`. Caddy + PHP-FPM and Nginx + PHP-FPM are supported targets;
  Apache remains supported.
* **No build step, no bundler, no CDN.** Assets are plain files shipped in the
  repo.
* All functions are **global** and grouped by area. A new helper gets a
  distinct, prefixed name.
* **Imagick** is a real requirement (image variants and LQIP placeholders).
  The `zip` extension is optional; a Phar fallback covers it.

Target runtime is PHP 8.0+. Apache shared hosting, Caddy + PHP-FPM and Nginx +
PHP-FPM are supported. The suite is still `php tests/run.php`.

---

## 2. The 60-second mental model

```
request
  └─ .htaccess / deploy/caddy/site.caddy / deploy/nginx/micro-cms.nginx ────► index.php
       index.php: installer? cache hit? media? admin? front?
         front: route_request()  builds a $page array
                render_page($page) → render_layout() → component()…
                the HTML is echoed and, if cacheable, written to storage/cache/
```

Two ideas carry most of the design:

1. **A page is a plain array.** `route_request()` returns an array with `title`,
   `layout`, `components`, `meta`, etc. Layouts and components render from it.
2. **A component is a PHP file that returns a spec** (schema, css, js, render
   closure). Assembled pages are a list of those specs in the content `body`
   JSON.

---

## 3. Directory map

```text
index.php                 front controller (installer, cache firebreak, dispatch)
config.php                env, url, session/security, cache lifetime, retention
                          (created by setup; site-specific, gitignored)
config.example.php        full config template
VERSION                   installed version marker
.htaccess                 Apache request contract (see §4)
bin/                      install.php, promote.php, set-site-url.php
deploy/caddy/             Caddy request contract + notes
deploy/nginx/             Nginx request contract + notes

core/
  router.php              route_request(), route_admin_request(), 404 fallback
  bootstrap/              per-entry-point wiring + the installer
    front.php             check_cache(), serve_cached(), serve_fresh()
    admin.php             serve_admin(): session, CSRF, dispatch
    media.php             serve_media(): files under storage/media
    setup.php             first-run schema + demo import (source of truth)
    setup-web.php         browser first-run wizard
  components/             fallback components (404, quill-editor, sample)
  modules/
    platform/             foundation: bootstrap, http, db, settings, cache, consent, auth,
                          sso, access (capabilities), i18n, preview, migrate,
                          validate, throttle, csrf, activity, analytics,
                          pagination, maintenance, theme, taxonomies
                          (declarations), mail, datetime, zip, perf
    media/                media.php (rows/URLs), upload.php (Imagick variants)
    seo/                  seo.php (head), manifest.php (icons/manifest),
                          sitemap.php, robots.php
    content/              content.php, taxonomy.php, trash.php, components.php
                          (schemas/rich-text), meta.php, checklist.php,
                          versions.php, publishing.php, search.php,
                          redirects.php, menus.php
    render/               render.php, consent.php, images.php, theme.php (logo/favicon), icons.php
    forms/                definitions.php (registry/validation), submissions.php,
                          submit.php, token.php (endpoints)
    admin/                admin.php (asset stamping, 403), nav.php, media-usage.php
    operations/           export.php, backup.php, restore.php, update.php,
                          promote.php, content-package.php, health.php

admin/                    server-rendered admin area (see §8)
  partials/               layout.php, header.php, sidebar.php, pickers, templates
  lang/{en,sv}.php        every admin string
  assets/                 style.css, main.js, content-editor.js, menu-editor.js,
                          form-editor.js, icons/*.svg, vendor/{quill,sortable}
  auth/, content/, taxonomy/, media/, menu/, forms/, user/ one dir per area

theme/                    the active theme (see §7)
  theme.php               the manifest
  layouts/, components/, partials/, assets/, demo/
theme/demo/               content.json + settings.json imported on install

tests/                    dependency-free harness (see §10)
storage/                  SQLite DB, cache, logs, sessions, media, imports, backups, sitemap (gitignored)
```

### Modules only depend downward

```
platform → media → seo → content → render / forms / admin → operations
```

A module may call its own functions or a lower module's, never a higher one.
Entry points (`core/router.php`, `core/bootstrap/`, `admin/` pages, `theme/`)
are top layer and may call anything. `tests/design.test.php` enforces this with
a source-level test, so a reach-back fails the suite. There is one allowlisted
edge: `platform/access.php` renders the admin 403 page.

**Where does a new function go?** In the module that owns the concept. Config,
HTTP, auth, caching and validation are `platform`; content, taxonomy, menus,
search and redirects are `content`; anything that turns a page into HTML is
`render`; a feature an operator runs (export, backup, health) is `operations`.
The loader is one explicit list in `core/modules/platform/bootstrap.php` —
there are no manifests, discovery or autoloading, so **every new file needs a
`require_once` line there**.

---

## 4. Request lifecycle

### Routing contract (`.htaccess`, Caddy and Nginx)

`.htaccess`, `deploy/caddy/site.caddy`, `deploy/nginx/micro-cms.nginx` and
`tests/router.php` express one contract:

* `theme/assets/`, `admin/assets/` and `/favicon.ico` are served directly, with
  no directory listing.
* `core/`, `storage/`, `bin/`, `deploy/`, `tests/`, `config.php`,
  `config.example.php` and dotfiles are blocked.
* `.php` files under the asset directories are blocked. Caddy and Nginx block
  every `.php` except `/index.php`; Apache rewrites the rest through `index.php`.
* A real file under `theme/` or `admin/` is blocked (only assets are public).
* Everything else goes to `index.php`, preserving the query string.

Caddy and Nginx answer blocked paths with 404, Apache with 403, and
`tests/router.php` with 403. Apache allows `/.well-known/` for Certbot; Caddy's
TLS is configured in the site block. The Nginx snippet blocks dotfiles and
expects the server block to own ACME if HTTP-01 is used.

The Caddy site block and Nginx server block own the host, TLS, `root`, access
logs and reloads; the imported Caddy fragment and included Nginx snippet own
only this contract. Caddy's fragment sets `HTTPS` for PHP, keeps `REMOTE_ADDR`
as provided, and uses `resolve_root_symlink` for a `current` symlink;
`PHP_FPM_SOCKET` is a Caddy environment value. The Nginx snippet relies on the
standard `fastcgi_params` for `HTTPS` and expects an upstream named
`micro_cms_php`. It deliberately uses plain asset prefixes rather than `^~`, so
the PHP-under-assets regex can still block PHP inside them.

`php -S` ignores `.htaccess`, so local development uses `tests/router.php`,
which mirrors the Apache, Caddy and Nginx contracts.

### `index.php`

1. Defines `CMS_PATH`, `CORE_PATH`; loads config through `config_file_path()`
   (`CMS_CONFIG_FILE` must be absolute when set), falling back to
   `config.example.php` while setup has not created `config.php` yet; defines
   `STORAGE_PATH`; loads the platform bootstrap and sends security headers.
2. **Installer / readiness.** `database_file_state()` classifies the DB as
   `missing`, `empty`, `partial`, `stale` or `ready`. Setup is open while
   `config.php` is missing, `setup_completed` is false, or a local site has a
   missing, empty or partial database. The browser wizard
   (`core/bootstrap/setup-web.php`)
   creates config and secrets, offers local demo or production, installs the
   chosen profile and marks setup complete. Once complete, a production site
   with a missing/empty/partial database is 503 and nothing is deleted; a local
   site can still reopen setup. A database with core tables is `stale` and goes
   through `migrate_before_read()` instead. `bin/install.php` installs a fresh
   site from the CLI.
3. **Cache firebreak.** An anonymous `GET` with no session cookie, no
   `?preview`, not `/admin` or `/media`, not search, page ≤ 1, and no publish
   check due is served straight from `storage/cache/<path>.html` if it is
   fresh. The consent candidate is chosen from the `cms_consent` cookie so an
   accepted visitor can use the `.consent-accepted.html` variant. This branch
   intentionally avoids `bootstrap_core()` and loads only `cache.php`,
   `consent.php`, the platform helper file and `analytics.php` so a hit is
   cheap.
4. **`/media`** → `core/bootstrap/media.php`. Serves a file under
   `storage/media/`, rejecting `..`.
5. **`/admin`** → `core/bootstrap/admin.php`: `session_boot()`,
   `session_timeout_check()`, `migrate_run()`, `session_validate_identity()`,
   CSRF assertion on every POST except login, then `route_admin_request()`.
   `/admin/sso` is the exception to the session and CSRF steps: it runs
   `migrate_run()` and the handler, which starts the session only after a valid
   token succeeds.
6. **Front end** → `core/bootstrap/front.php`: `bootstrap_core()`, start the
   session only if the request carries a session cookie, `migrate_before_read()`,
   ingest buffered analytics, maintenance-mode check, `check_cache()`, else
   `serve_fresh()`.
   `serve_fresh()` resolves a redirect first, then routes, renders, writes the
   cache when allowed, and records the view.
   Both `serve_cached()` and `serve_fresh()` register shutdown housekeeping:
   scheduled publishing, trash cleanup and the request-triggered local backup
   schedule.

### `bootstrap_core()`

Loaded once per request (guarded by `$GLOBALS['cms_boot_loaded']`). It requires
every module file in dependency order. Tests call it too, so the two never
drift. `perf.php` is the one file loaded on demand (only when
`perf_logging` is on).

### Installer, profiles and permissions

`core/bootstrap/setup.php` is both the schema source for fresh installs and the
implementation behind the web and CLI entry points. The shared functions are
`setup_schema()`, `setup_settings()`, `setup_users()`, `setup_import_demo()`,
`setup_mark_completed()` and `setup_install()`. The browser wizard lives in
`core/bootstrap/setup-web.php`; `config_file_update()` in
`core/modules/platform/bootstrap.php` owns config creation and secret
generation.

* `setup_install()` takes a profile:
  * `standard` — the active theme's demo, then the CLI environment settings last
    (site title/URL/language/timezone/contact/admin language, so they override
    the demo title); two accounts: `editor` (role editor) and `admin` (role
    administrator).
  * `empty` — the baseline from the theme manifest, no demo and no homepage;
    the two accounts.
  * `demo` — the theme demo and the three local demo users.
* The theme demo is imported as a content package with no sitemap (a fresh
  install has no canonical origin yet). A theme with no demo is a warning and
  installs empty; a broken demo fails the install (exit 6) and removes the
  database, so there is no half-install.
* Accounts get random passwords (returned only in the CLI JSON), distinct
  usernames/emails, and `last_login = NULL` for the standard profile. The demo
  profile uses the username as the password and marks them
  `last_login = now`.
* The browser wizard offers the demo profile (`env => local`) or a production
  profile (`standard`/`empty` with generated editor and administrator
  passwords). It writes config before installing, replaces only
  `missing`/`empty`/`partial` databases, and renders the generated passwords
  once on the success page. A completed install locks the wizard behind
  `setup_completed`.
* `config_file_update()` creates `config.php` from `config.example.php` when it
  is missing, generates missing or short `form_secret`/`sso_secret`, updates
  `env` and `setup_completed`, and keeps other config values. When both secret
  keys are present it updates them in place, keeping the example's comments;
  otherwise it rewrites the security array to add the missing keys.
  `config_file_current()` falls back to the example while config is absent.
* `setup_mark_completed()` uses the loaded config path, rewrites only the
  `setup_completed` value, invalidates OPcache and verifies the value by
  `require`-ing the file again. It uses `CMS_SETUP_READONLY` for the test seed.
* The installer creates `storage/`'s directories `0775` under `umask 0002`,
  marks `data.sqlite` and its WAL/SHM files `0664`, and keeps `config.php`
  `0640`. PHP-FPM needs `UMask=0002` plus setgid site directories for files it
  creates later; Health reports the modes and journal mode.
* On a failure after the database exists, `setup_install()` closes the PDO
  handle, removes `data.sqlite`, `-wal` and `-shm`, and rethrows. Exit codes:
  2 usage/validation, 3 existing database, 4 config/permissions, 5
  database/schema, 6 theme demo.
* `bin/install.php` requires an absolute `CMS_CONFIG_FILE`; it can create a
  missing config from the example, generate both secrets, choose/keep the
  environment (`--env=local|production`; `--demo` is always local), generate
  the passwords, call `setup_install()`, and print one JSON object. It refuses
  an existing database. `bin/promote.php` uses the same config lookup path and
  the shared promotion core in `core/modules/operations/promote.php`.

### Deployment and updates

There is no build step. Deploy the CMS source itself (a clone or an extracted
source archive) into the site root and run setup.

The **System → Updates** page (`admin/updates.php`) updates the runtime paths
from an uploaded source archive or a version tag of the public GitHub
repository. `update_archive_plan()` validates the archive, accepts the source
at the archive root or under one top-level folder, and ignores repository-only
extras such as tests and docs. `update_apply()` writes a local safety backup,
shares `storage/.restore.lock` with Restore Data, briefly turns maintenance mode
on, swaps the runtime paths with rollback on failure, clears the HTML cache and
records the old and new `VERSION` in the activity log. It never touches the
database, runs migrations or calls a shell. Publish a version tag for each
version so the GitHub source can list it.

The canonical origin is `site_url`; `config.url` remains the path prefix for a
subfolder install. `bin/set-site-url.php` validates the origin, saves the
setting, clears the HTML cache and regenerates the sitemap; it never rewrites
`config.php`. Settings performs the same validation and sitemap refresh.

### SSO handoff

A trusted provider POSTs a signed token to `/admin/sso`; the CMS does not call
the provider.

Token format, all base64url without padding:

```text
base64url(payload JSON) . "." . base64url(HMAC-SHA256(payload JSON, security.sso_secret))
```

The HMAC is over the exact JSON bytes. The payload must contain:

| Claim | Rule |
| --- | --- |
| `sub` | The exact CMS username; 1–190 chars. No email/name matching. |
| `exp` | Unix seconds; must be after now and at most 300 seconds ahead. |
| `nonce` | 8–200 chars; single use. |

`iat` is optional; unknown extra claims are ignored. The token is at most 4096
characters. The provider should use a 60-second `exp`; the handoff is single-use
and the account's stored role is authoritative (a token cannot promote an
author).

`POST /admin/sso` with `Content-Type: application/x-www-form-urlencoded` and a
field named `token` is CSRF-exempt because the HMAC is the authenticator. The
handler verifies the token, checks the failure-only rate limit (10 failures per
10 minutes per IP), looks up `sub`, consumes the nonce (SHA-256 hash in
`sso_nonces`) and calls `login_user($user, 'sso')` only on success. A GET or a
disabled secret returns 404. Failure creates **no** session and returns a
generic 400/403 page with `Cache-Control: no-store`, `Referrer-Policy:
no-referrer` and `X-Robots-Tag: noindex`; success returns the same headers and
redirects to the dashboard. HTTPS is required except on localhost. An empty or
sub-32-character `security.sso_secret` disables the endpoint. The token is never
logged; `/admin/sso` is logged without its query string.

`login_user()` owns session regeneration, identity/fingerprint, the preview
cookie, CSRF reset, `last_login` and the single `user.login` activity row with
`method` (`password` or `sso`). Password login and SSO share it.

---

## 5. Data model

Schema source of truth for **fresh installs** is `core/bootstrap/setup.php`;
**upgrades** run keyed, idempotent closures from `migrate_registry()` in
`core/modules/platform/migrate.php`. When you add a schema change, change
**both**. A marker file (`storage/.migrations`) skips the registry when it is
current, so a normal request does no migration work.

| Table | Holds |
| --- | --- |
| `content` | Every page/post/portfolio item. `type`, `slug`, `parent_id`, `title`, `status`, `layout`/`header`/`footer`, `meta` JSON, `body` JSON, `published_at`, `scheduled_at`, `created_by`/`updated_by`, `search_text`, timestamps, `deleted_at`. Unique on `(type, parent_id, slug)`. |
| `content_versions` | Snapshots for history/restore: title/status/layout/body/meta, a `reason`, and a content hash. |
| `activity_log` | Audit trail (who did what), with retention. |
| `page_views` | Built-in analytics. No IPs; a per-day `visitor_hash`, plus `cache_hit`, `status`, referrer host. |
| `redirects` | `from_path` → `to_path`, status, hit count. |
| `users` | `username`, name, `email`, `password_hash`, `role`, `ui_language`. |
| `settings` | Key/value; arrays are JSON-encoded. `localized_site_settings` holds per-locale site text overrides; `localized_default_og_images` holds per-locale default social images and stays site-local. |
| `menus` | `slug`, `label`, `items` JSON. Item labels can carry a per-locale `labels` map. |
| `form_definitions` | Site-managed forms: `slug`, `label`, `fields` JSON, optional notification addresses, notification and store-submission flags, auto-reply switch, subject and body, and timestamps. Theme `form_types` seeds it on install. |
| `form_submissions` | Public form entries plus workflow `status`, notification outcome (`notification_sent_at`, `notification_error`) and auto-reply outcome (`auto_reply_sent_at`, `auto_reply_error`). |
| `media` | One row per upload: `base_path` (`YYYY/MM/random`), optional `source_path` for the untouched image, `transform_json` for crop/rotation/flip/focal, mime, dimensions, `formats_json` (variant paths), `sizes_json`, `lqip_base64`, shared alt text, description and caption. |
| `media_translations` | Optional per-locale alt text, description and caption overrides; a blank field falls back to the shared media value. |
| `taxonomy`, `taxonomy_translations`, `taxonomy_term_relationships` | Taxonomy terms (Categories and Tags by default), their per-locale name/description/slug rows, and their links to content. `taxonomy.content_type` is a retired column and is never read. |
| `login_attempts`, `form_rate_limits` | Throttling; SSO failures use `form_type = 'sso'`. |
| `password_resets` | Hashed, expiring, single-use reset tokens. |
| `sso_nonces` | SHA-256 hashes of consumed SSO nonces and their expiry. |

### The content `body`

A list of component nodes, recursively:

```php
[
    ['type' => 'hero-section', 'props' => [...], 'children' => []],
    ['type' => 'quill-editor', 'props' => ['content' => '<p>…</p>'], 'children' => []],
]
```

`meta` is a flat map. Which keys exist is decided by the theme manifest: the
`images` declaration (featured image, gallery) and the `fields` declaration
(per-type meta fields such as `excerpt`, `author_role`, `project_url`).

### Statuses

`draft`, `scheduled`, `published`, `archived` (plus `deleted_at` for the trash).
`resolve_content_status()` is the rule: publishing with a future
`scheduled_at` becomes `scheduled`; only `published` carries a `published_at`.
Front-end reads always AND `content_visibility_sql()`.

---

## 6. Rendering

### The page array

Built by `route_request()`, `load_taxonomy_archive()` or
`route_search_request()`. Common keys:

```php
[
  'id' => int|null, 'type' => 'page', 'slug' => 'about', 'path' => 'about',
  'title' => 'About', 'status' => 'published',
  'layout' => 'default', 'header' => 'site-header', 'footer' => 'site-footer',
  'meta' => [...], 'components' => [ ... body nodes ... ],
  'updated_at' => int,
]
```

Archives add `taxonomy`, `items`, `pagination`; search adds `query`, `filters`,
`results`, `no_cache`.

### `render_page()`

1. `render_layout()` in an output buffer (this is where component CSS/JS and
   component `structured_data` are collected).
2. Assembles `<head>`: charset/viewport, `seo_head_tags()`, `seo_json_ld()`
   (the page schema plus collected component nodes), pagination
   `rel=prev/next`, favicon, app/manifest tags, the core image placeholder CSS,
   theme stylesheets, theme scripts, collected component CSS, Settings custom
   CSS, collected component JS (wrapped in a `DOMContentLoaded` handler).
3. Builds the document: skip link, the token-preview bar, the layout body.
4. In `production`, `minify_html()`; then header/footer snippets from Settings
   are injected **after** minification (they are code, not markup).

### Structured data

`seo_json_ld()` emits the page node, with the theme's content-type/layout
mapping choosing its type. Article-like types also carry `headline`,
`publisher`, `mainEntityOfPage`, author, dates, `articleSection` and `keywords`.
On the homepage it adds a `WebSite` node and the site entity (`Organization` or
the theme's `site_type`), filled from Settings: title, description, logo,
contact email, business phone, postal address, profile URLs and — for a
non-`Organization` type — opening hours.

Component `structured_data` callbacks are collected during `render_page()` and
emitted with the page's JSON-LD. The stock breadcrumbs component uses
`theme_breadcrumb_trail()` in `render/theme.php` to build Home, a content type's
prefix landing page when one exists, nested ancestors and the current page; its
own callback contributes the matching `BreadcrumbList`.

### `render_layout()` and `component()`

A layout is `theme/layouts/<name>.php` and receives `$page`,
`$headerComponent`, `$footerComponent`, and `&$collectedJs` / `&$collectedCss`.
It renders the header/footer with `component()` and the body with
`render_components()`.

`component($name, $props, $page, ...)` resolves `theme/components/<name>.php`
first, then `core/components/<name>.php`. It collects the component's `css`/`js`
(de-duplicated by name), fills empty image props from the schema's `default`,
and calls the spec's `render` closure. When the spec has a `structured_data`
closure, the resolved props and page are passed to it after rendering and its
nodes join the page's JSON-LD. Every layout marks its `<main>` with
`id="main-content"` for the skip link.

### Asset versioning

`asset('style.css')` returns `…/theme/assets/style.css?v=<filemtime>`, so
editing a stylesheet or script needs no version bump. Admin assets use
`admin_asset()` the same way.

---

## 7. Theme development

`theme/theme.php` is the manifest. It declares:

| Key | Meaning |
| --- | --- |
| `layouts`, `headers`, `footers` | Names offered to the editor |
| `defaults` | Last-resort layout/header/footer (page → type → settings → here) |
| `menu_locations` | Named menu positions |
| `content_types` | The content model (below) |
| `form_types` | Starting form definitions copied into the admin on install (below) |
| `meta` | viewport, charset, `theme_color`/`background_color` (+ dark) |
| `icons` | `favicon`, and `app` square PNGs for the manifest |
| `styles`, `scripts` | Global assets, in order |
| `schema` | JSON-LD; `true` for defaults, an array mapping `site_type`/`content_types`/`layouts`, or `false` to disable |

A content type declares `label`, `default_layout`/`default_header`/
`default_footer`, `available_components`, `url_prefix`, `taxonomies` (the
classifications its editor offers), `images` (editor image slots), `fields`
(editor meta fields), and `editor` (`'components'` — the default — or
`'rich-text'`). `url_prefix` is the shared fallback for the type's path
segment; the `localized_content_prefixes` setting overrides it per non-default
locale.

### Taxonomies

Core ships `category` and `tag`; the manifest's `taxonomies` key overrides,
removes (`'tag' => false`) or adds to them:

```php
'taxonomies' => [
    'topic' => [
        'label'         => 'Topic',
        'url_prefix'    => 'topic',
        'url_prefixes'  => ['sv' => 'amne'],
        'multiple'      => true,
        'layout'        => 'taxonomy',
    ],
],
```

`url_prefix` is the fallback archive path segment; `url_prefixes` can give
per-locale theme defaults, and the `taxonomy_prefixes` setting overrides either.
`multiple` decides whether an item carries one term or many, and `layout` is the
archive layout (falling back to `taxonomy`). Terms have a per-locale name,
description and slug in `taxonomy_translations`; an untranslated locale renders
the base term with `noindex`. A content type lists the taxonomies it offers
under `taxonomies`; terms are shared, so every type that lists one can pick any
of its terms. `content_taxonomies($page)[name]` reads an item's localized terms
and `taxonomy_url(name, slug, locale)` links a term's archive. Health reports a
bad or colliding prefix, an undeclared name, and a declared taxonomy no content
type offers.

### A component

```php
<?php
return [
    'label'       => 'Hero',
    'description' => 'One line the Add section dialog shows.',
    'schema'      => [
        'title' => ['type' => 'text', 'label' => 'Title', 'default' => '', 'span' => 'full'],
        'image' => ['type' => 'image', 'label' => 'Image'],
    ],
    'children'         => 'any' | 'none' | 'some',
    'allowed_children' => [...],   // only when children === 'some'
    'css' => '…',
    'js'  => '…',
    'structured_data' => function (array $props, array $page): ?array {
        return ['@type' => 'Product', 'name' => (string) ($props['name'] ?? '')];
    },
    'render' => function (array $props, array $page, array &$collectedJs = [], array &$collectedCss = []) {
        extract($props, EXTR_SKIP);
        // echo markup with e() around output
    },
];
```

Schema field types (templates in
`admin/partials/content-editor-templates.php`): `text`, `textarea`, `number`,
`color`, `checkbox`, `url`, `email`, `select` (with `options`), `quill`, `icon`,
`image`. A field may declare `span` (`full` | `half` | `third`); anything
unknown falls back to full width.

`core/components/sample-component.php` is the commented contract. Add a
component to a type's `available_components` and, optionally, a preview image
at `theme/assets/previews/<name>.<ext>`.

`structured_data` is optional and returns one schema.org node, a list of them,
or null; core adds `@context`. It runs only when the component is rendered
outside the editor, and its nodes are emitted with the page's JSON-LD.

### Form seed defaults

```php
// theme/theme.php: starting definitions for a fresh install
'contact' => [
    'label' => 'Contact',
    'fields' => ['name' => ['type' => 'text', 'label' => 'Name', 'required' => true], …],
    'notifications_enabled' => true,
    'store_submission' => true,
],
```

The runtime source is the `form_definitions` table, managed under
`admin/forms/` and read with `form_definition_map()`, `form_definition()` and
`form_type_options()` from `core/modules/forms/definitions.php`. The installer
seeds that table from the theme's `form_types`; theme edits do not change an
installed form. `theme/partials/form.php` resolves the slug against the table
and renders the fields and help text; `core/modules/forms/submit.php` validates,
stores and notifies. Field validation types live in
`form_submission_field_types()`, and `form_definition_problems()` validates a
definition before it is saved or imported.

---

## 8. The admin area

### Routing and layout

`route_admin_request()` maps `/admin/<page>` to `admin/<page>.php` or
`admin/<page>/index.php`. `login`, `forgot-password`, `reset-password` and
`sso` are public; everything else runs `require_login()` and then
`admin_guard($page)`, which checks the page capability from
`admin_page_capabilities()`.

`/admin/sso` is special: `serve_admin()` skips session boot, timeout, identity
validation and the central CSRF check, and dispatches to
`admin/auth/sso.php`. That handler starts the session only after
`login_user(..., 'sso')`.

A page sets `$pageTitle`, builds `$content` in an output buffer, sets
`$pageHelp`, then includes `admin/partials/layout.php`. The layout adds the
sidebar, header, toasts and confirm dialog. Optional `$pageStyles` /
`$pageScripts` arrays load page-specific assets.

### Capabilities

Three flat roles (`admin`, `editor`, `author`) and string capabilities
(`content.publish`, `media.manage`, `settings.manage`, …) in
`core/modules/platform/access.php`.

* `admin_can('x')` — does the current user hold it?
* `require_capability('x')` — stop with a 403 if not.
* `admin_can_open('page')` — may the sidebar link be shown?
* `admin_guard($page)` — the per-page check.

Content-level rules add on top: an author edits only their own content and
cannot publish or delete (`can_edit_content()`), and the last administrator
cannot be removed.

### Editing content

`admin/content/edit.php` is the big one, and both editor modes use the same
shell: a sidebar of panels beside a same-origin iframe of the rendered page.

* `admin/assets/editor-panels.js` opens the sidebar on its root menu, moves
  the server-rendered groups into the pushed Page, SEO, Sections and rich-text
  Content panels, and owns the mobile drawer and the add dialog's selection
  state. The section panel hosts the real component container and shows only
  the selected card.
* `admin/assets/editor-canvas.js` posts the form to
  `admin/content/preview.php` after a 500 ms debounce, loads the response into
  the iframe, and owns device/zoom, section selection, the toolbar and drag
  ordering. Device/zoom, Preview and Save live in the canvas bar.
* `admin/assets/content-editor.js` builds component cards, Quill fields,
  pickers, autosave and the narrow `window.cmsEditor` API the canvas uses.
  Rich-text picks media from `window.mediaImages` and links content through the
  authenticated, read-only `admin/content/link-search` endpoint, which builds
  each URL with `content_url()` for the editor's locale.

A type with `'editor' => 'rich-text'` shows one Content field; every other type
shows the menu, section list and add action. Adding is a dialog
(`admin/partials/component-picker.php`): a card selects, then **Add section**
inserts after the current section or at the end. There are no layout/block tabs
— the CMS inserts complete sections only. Assembled pages have **Content** and
**Design** tabs: Design stores optional `variant`, `class` and `html_id` on the
top-level node. The design values are validated in the shared builder and
render a public `cms-section` wrapper only when set.

The body is saved in the same shape either way, so the front end, search,
versions, media usage and export do not care which editor was used. Also in the
editor: per-type Details fields, the Images card, the SEO cards, the publish
checklist, autosave, and token-based preview.

The request-to-content builder lives in `core/modules/content/editor.php`.
`admin/content/save.php` uses it and then applies permissions, the checklist,
versions and persistence. `admin/content/preview.php` uses the same builder
without writing, sets the public `path` and taxonomy shape, renders in editor
mode and returns `no-store`, `noindex` HTML.

### Admin conventions the suite enforces

* Every `admin_trans('key')` literal exists in **both** `admin/lang/en.php` and
  `admin/lang/sv.php`; keys are `area_element`, never a sentence.
* No inline `<style>` in admin pages; classes used in markup exist in
  `admin/assets/style.css`.
* Every page that includes the layout sets `$pageHelp`.
* Every admin POST is CSRF-checked centrally; the password login and
  `/admin/sso` are the exceptions (the login has its own throttle; SSO has the
  single-use HMAC token).

---

## 9. Cross-cutting systems

* **Settings** (`platform/settings.php`) — `get_setting()`/`load_settings()`
  memoise for the request; `set_setting()`/`save_settings()` clear that cache
  and call `invalidate_cache()`. Arrays are stored as JSON. Some keys control
  the site (homepage, prefixes, timezone, date format, logo, favicon, custom
  CSS, header/footer scripts, maintenance, media quality/sizes, backup
  schedule/retention, admin language). The structured-data business details
  are `business_phone`, `business_street`, `business_locality`,
  `business_region`, `business_postal_code`, `business_country`,
  `business_same_as` and `business_opening_hours`.
* **Mail** (`platform/mail.php`) — one `mail_send()` helper for form
  notifications, password resets and the Settings test message. The `mail`
  transport uses PHP `mail()` (non-production installs log it to
  `storage/logs/forms.log` instead); the `smtp` transport is a small
  stream-socket client with STARTTLS/TLS and AUTH PLAIN or LOGIN. The settings
  keys are `mail_transport`, `mail_host`, `mail_port`, `mail_encryption`,
  `mail_username`, `mail_password`, `mail_from_address` and `mail_from_name`;
  the password is stored in the settings table and therefore in a full backup.
  Non-ASCII subjects are RFC 2047 encoded before they are logged or sent. A
  password-reset delivery failure is logged rather than shown to the requester.
* **Cache** (`platform/cache.php`) — one file per request path under
  `storage/cache/`. `invalidate_cache()` clears one page (or all). Only
  anonymous, non-preview GETs of published 200 pages are cached; search and
  paged listings never are. HTML is minified only in `production`. Any write
  path that changes public output must call `invalidate_cache()`. While consent
  gating is active, an accepted cookie uses a `.consent-accepted.html` variant;
  lookup, write and the firebreak choose it, and invalidation removes both.
* **Consent** (`platform/consent.php`, `render/consent.php`) — the
  `cms_consent` cookie holds `accepted` or `declined`. `consent_gating_active()`
  requires a non-empty consent-gated header/footer script and the Show consent
  bar setting. `inject_site_scripts()` adds the gated code after the
  unconditional code only when accepted. `render_page()` renders the bar after
  the layout through `theme/partials/consent-bar.php` or a core fallback; the
  footer's `consent_preferences_button()` reopens it. Health warns when
  unconditional scripts bypass the gate. Cache warming and static export
  render the base variant without the admin's consent cookie.
* **Preview** (`platform/preview.php`) — signing in changes nothing on its own.
  Only `?preview=<token>` with the matching `cms_preview` cookie relaxes
  visibility and disables caching. The token is issued on login.
* **Redirects** (`content/redirects.php`) — 301/302 lookups run before routing;
  slug changes can be recorded; there is an audit/repair tool.
* **Versions** (`content/versions.php`) — a snapshot per save, keep-N retention,
  restore and a textual diff.
* **Search** (`content/search.php`) — indexes a plain-text copy of each body in
  `content.search_text`; LIKE by default, with optional FTS5 when SQLite
  provides it. Always AND-ed with the visibility rule.
* **Media** (`media/`) — uploads are stored under `storage/media/YYYY/MM/<id>/`
  with resized variants and an LQIP. Images keep an untouched source and a
  non-destructive transform; `media_regenerate_image()` rebuilds the ladder and
  LQIP from them, and older rows without a source use their largest file.
  `media_caption()` resolves a media id to its locale-aware caption.
  `render_image()` turns a media id or an
  absolute URL into a responsive `<picture>`, and anything else into the core
  placeholder box. `media_url()` and `media_url_from_row()` build the public URL
  through `url()`, so the rich-text image action works in a subfolder install;
  the editor also sends the current locale's alt text and the image dimensions.
  Serving is `core/bootstrap/media.php`.
* **Forms** (`forms/`) — `definitions.php` is the registry for the
  `form_definitions` table (read, lookup, option list and validation);
  `submit.php` validates, stores and emails (in dev it logs instead). A stored
  submission is reported as successful even when its notification fails; the
  outcome is recorded on the row and can be resent from the inbox; a form that
  does not store submissions still treats a failed notification as an error;
  an enabled auto-reply is sent to the first submitted email address after a
  valid submission and its outcome is recorded the same way; rejected and
  spam submissions never get an auto-reply;
  `token.php` refreshes the signed token that cached pages embed; there is a
  honeypot and a per-IP rate limit. Management is `admin/forms/`, the inbox is
  `admin/messages/`, and the theme renders fields through
  `theme/partials/form.php`. The installer seeds the table from
  `theme/theme.php` `form_types`. Content packages carry forms with content,
  and replacing forms keeps their submissions. A form's notifications can be
  turned off in the admin, and a blank recipient list falls back to the contact
  email in Settings when they are on.
* **Analytics** (`platform/analytics.php`) — views are buffered to a file and
  batched; a per-day visitor hash stands in for an IP.
* **Activity log** (`platform/activity.php`) — audit entries with retention.
* **Maintenance mode** (`platform/maintenance.php`) — a 503 for visitors while
  the admin and previews keep working.
* **Sitemap / robots / manifest** (`seo/`) — `sitemap.xml` is generated into
  storage; `robots.txt` and `site.webmanifest` are virtual routes.
* **Migrations** (`platform/migrate.php`) — see §5.
* **Backups** (`operations/backup.php`) — `backup_build()` writes the site
  backup zip to the manual download path by default, or to a supplied path.
  `backup_schedule_check()` runs after public requests (at most once a minute
  via `storage/.backup-check`) and creates a timestamped archive under
  `storage/backups/` when `backup_schedule` is `daily` or `weekly` and the last
  attempt is old enough. `backup_keep` bounds the retained files;
  `storage/backups/.last-attempt.json` records success or failure for Health.
  Utilities resolves download/delete requests by generated basename only, via
  `backup_local_path()`. The archive includes the runtime code, database,
  media, sitemap and a `config.php` without the signing secrets; it omits
  `bin/`, `deploy/`, `config.example.php` and `VERSION`. Local backups are
  excluded.
* **Restore** (`operations/restore.php`) — `restore_archive_entries()` reads the
  zip central directory itself, so traversal, symlinks, encrypted entries and
  unsupported compression are refused before extraction. Extracted entries are
  checked against the archive's recorded CRC and size, and the preview step
  validates every data entry. Only data entries are extracted; code/theme/config
  entries are ignored. `restore_apply()` takes
  `storage/.restore.lock`, extracts to a temporary workspace, validates the
  SQLite snapshot, builds a safety local backup, drops the request connection
  with `db_disconnect()`, then swaps the database, media, sitemap and migration
  marker with rollback on failure. It clears the page cache and session files;
  the Utilities action then signs the administrator out. Uploaded restore
  archives are stashed under `storage/imports/<token>/restore.zip`.
* **Updates** (`operations/update.php`) — `update_archive_plan()` validates an
  update archive (required runtime paths, `VERSION`, safe entry names, no
  symlinks or duplicates) and extracts it to a temporary workspace before
  reporting what it would replace. `update_github_tags()` resolves version tags from the
  public repository; nothing calls GitHub on a page load. `update_prepare_upload()`
  and `update_prepare_github()` stash the archive under
  `storage/imports/<token>/update.zip` between preview and confirmation.
  `update_apply()` takes the restore lock, writes a safety backup, enables
  maintenance mode for the swap, rolls back on a failed move, restores the
  previous maintenance state, clears the cache and audits the installed and
  target versions. Only `index.php`, `core/`, `admin/`, `bin/`,
  `config.example.php`, `VERSION`, `.htaccess` and the `deploy/caddy/` and
  `deploy/nginx/` contracts are replaced (the deploy contracts only when present
  in the archive).
* **Promotion** (`operations/promote.php`) — `promote_site()` converts an
  `env => local` install in place. Under the restore lock it writes a safety
  local backup, removes demo accounts that still use their default passwords,
  creates real editor and administrator accounts, reassigns content and version
  ownership to the new administrator, sets `site_url`, regenerates both signing
  secrets and switches config to production. It clears the cache and refreshes
  the sitemap and search index. The admin page (`admin/promote.php`) signs out
  after the change; `bin/promote.php` prints the generated passwords.

### Security model

* Escape all output with `e()`. Raw HTML is only ever deliberate: component and
  layout render bodies, and admin-authored custom CSS / header / footer scripts.
* CSRF: a session token for admin POSTs (`csrf_assert()`), a signed time-boxed
  token for public forms rendered into cached pages. Login and `/admin/sso` are
  the two POST exceptions.
* Authorization: capabilities plus per-content ownership rules. SSO links to an
  existing account and never carries a role claim.
* Login throttling, a per-address password-reset limit and a failure-only SSO
  rate limit; reset tokens and SSO nonces are hashed, expiring and single-use.
* SSO tokens are HMAC-SHA256, base64url, accepted for at most 300 seconds,
  single-use, and disabled by an empty/short `security.sso_secret`. A failure
  creates no session and reveals nothing about which check failed.
* Security headers (nosniff, frame policy, referrer policy, HSTS over TLS) on
  every response. Admin responses add a nonce-based `Content-Security-Policy`
  (`script-src 'self' 'nonce-…'`, `object-src 'none'`, `base-uri 'self'`,
  `frame-ancestors 'self'`); inline admin scripts carry the nonce and inline
  event handlers are not used. Public pages have no CSP because their cached
  HTML and raw header/footer snippets cannot use per-request nonces. The editor
  preview reuses the editor page's nonce because its `srcdoc` iframe inherits
  that page's policy.
* Uploads are checked against an extension/mime allowlist and processed with
  Imagick; media paths are resolved and traversal-checked before any delete.

---

## 10. Testing

```bash
php tests/run.php              # every suite
php tests/run.php content      # suites whose filename matches
```

* Every `tests/*.test.php` runs in its own PHP process, so per-request statics
  cannot leak between suites.
* `tests/bootstrap.php` boots against a throwaway storage under `tests/.tmp/`
  and refuses to run if that resolves inside the real `storage/`.
* `test_fresh_database()` restores a seeded template DB; suites that mutate
  shared tables call it first.
* `tests/helpers.php` has the assertions (`assert_eq`, `assert_contains`,
  `assert_count`, `t()`, `test_summary()`).
* `tests/http.test.php` drives `index.php` end to end on a real PHP server.
* `tests/sso.test.php` covers token verification, nonces, account/role lookup,
  rate limiting, HTTPS, the session `login_user()` creates, and the disabled
  endpoint.
* `tests/sso-http.test.php` drives the real `/admin/sso` POST/GET routes,
  CSRF exemption, replay, failure sessions and the disabled 404.
* `tests/design.test.php` is source-level: it enforces the admin conventions in
  §8, the module direction in §3, and a few structural invariants.

Add a suite for new behaviour. Anything the suite cannot see — theme CSS/JS,
admin layout, rendered markup — check through the local server:

```bash
php -S 127.0.0.1:8080 tests/router.php
```

---

## 11. Common changes (short version)

Full steps are in `AGENTS.md`; the essentials:

* **Add a helper** — put it in the owning module and add a `require_once` to
  `bootstrap_core()`. Keep the module direction.
* **Add a theme component** — a file in `theme/components/`, listed in the
  type's `available_components`, optional preview image.
* **Add an admin page** — `admin/<page>.php` (or `admin/<page>/index.php`), add
  a capability in `admin_page_capabilities()` if it needs more than "signed in",
  a sidebar link, both language keys, and a `$pageHelp` block.
* **Add a schema change** — `migrate_registry()` **and** `setup.php`.
* **Add a language** — copy `admin/lang/en.php`, translate the values, add it to
  `admin_languages()`. RTL codes such as `ar` or `he` automatically set
  `dir="rtl"` through `language_direction()`; uncommon RTL codes can be added to
  that list.

---

## 12. Gotchas

* **A new file under the web root must be world-readable (`644`).** Apache runs
  as another user; a file created `600` produces a blank 500 with no message.
  Check with `find admin core theme *.php -type f ! -perm -o=r`.
* **`storage/` must be writable by the web server user**, or SQLite fails every
  write ("readonly database"). Admin → Health reports it. The installer uses
  `umask 0002`, directories `0775`, the database `0664` and `config.php`
  `0640`; PHP-FPM needs `UMask=0002` and setgid site directories for WAL, cache
  and session files it creates later. The config's other secrets belong to the
  operator, not the installer.
* **`url()` reads the global `$config`**, not `config()`. `index.php` sets it;
  prefer `config()` for new config reads.
* **Cache decisions live in more than one place.** A new query-driven view must
  be excluded from both the `index.php` firebreak and `check_cache()`.
* **A signed-in user must not see different public output without a preview
  token**, or editor traffic leaks into the shared cache.
* **Removing a component from `available_components` strands existing content**
  (an unknown type becomes an HTML comment and is dropped on the next save).
* **Do not prune conditional CSS** just because a static grep finds no users;
  `.status-*`, `.notice*`, `.field-error` and friends only render in their state.
* **Keep the module direction** — the design test fails on an upward call.

---

## 13. Where to read more

| File | What |
| --- | --- |
| `README.md` | Product description, requirements, shipped features |
| `AGENTS.md` | The rules and step-by-step for common changes |
| `tests/README.md` | Test isolation and the local-server recipe |
| `/admin/docs` | In-app guide, with separate editor and theme-developer tabs |
