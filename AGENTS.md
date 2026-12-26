# AGENTS.md

Project-specific guidance for this repo. The general instructions still apply;
this file only records what is true *here*.

## What this is

A procedural PHP CMS. No classes, no composer, no framework, no build step, no
bundler, no CDN, no ORM. Apache `.htaccess`, Caddy
`deploy/caddy/site.caddy` and Nginx `deploy/nginx/micro-cms.nginx` route
everything through `index.php`; the front end renders database content through
theme components and layouts, and `admin/` is a separate server-rendered admin
area. Caddy + PHP-FPM and Nginx + PHP-FPM are supported targets; Apache remains
supported.

Editors manage content. Design and structure live in `theme/`.

## Planning

There is no separate plan file. `README.md` lists the shipped features and the
short planned note; keep roadmap notes there rather than adding a new
`*plan*.md`.

## Commands

```bash
# Whole suite (each test file runs in its own PHP process)
php tests/run.php

# One or more suites (matches test filenames)
php tests/run.php content
php tests/run.php csrf

# Local site, using the built-in server (php -S ignores .htaccess)
php -S 127.0.0.1:8080 tests/router.php

# Install, promote and site URL (CMS_CONFIG_FILE is absolute)
CMS_CONFIG_FILE=/srv/site/config.php php bin/install.php --site-url=... ...
CMS_CONFIG_FILE=/srv/site/config.php php bin/promote.php --site-url=... ...
CMS_CONFIG_FILE=/srv/site/config.php php bin/set-site-url.php https://example.com
```

There is no linter, formatter, or asset build. Do not introduce one.

Target runtime is PHP 8.0+. Apache shared hosting, Caddy + PHP-FPM and Nginx +
PHP-FPM are supported. Local dev currently runs PHP 8.5 with `pdo_sqlite`,
`imagick` and `zip`.
`pdo_sqlite` and `imagick` are real requirements — image variants and LQIP
generation depend on Imagick.

First run: a browser wizard is available while the site is not set up. It
offers local development (theme demo and the three demo users `admin`/`admin`,
`editor`/`editor`, `author`/`author`) or production (real editor and
administrator accounts with generated passwords). It creates `config.php` from
`config.example.php` when missing, generates both signing secrets, creates the
database and marks setup complete. Setup is open until that first install
finishes; after completion it locks. Never use the demo passwords on a public
site. The CLI equivalent is `bin/install.php` (theme demo + editor and
administrator accounts; `--empty` for no content; `--demo` for local-only demo
users; `--env=local|production`).

## Where things are

| Path | Role |
| --- | --- |
| `index.php` | Single front controller: installer check, then media / admin / front |
| `config.example.php` | Full config template |
| `VERSION` | Installed version marker |
| `.htaccess` / `deploy/caddy/site.caddy` / `deploy/nginx/micro-cms.nginx` | Apache, Caddy and Nginx request contracts |
| `bin/` | `install.php`, `promote.php`, `set-site-url.php` |
| `deploy/caddy/` | Caddy fragment + the PHP-FPM/manual-matrix notes |
| `deploy/nginx/` | Nginx server-block snippet + assumptions and matrix notes |
| `core/modules/platform/` | Foundation: config, HTTP, sessions, db, cache, settings, auth, SSO, access, i18n, migrations, validation |
| `core/modules/media/` | Media rows, URLs, image value resolution, upload processing |
| `core/modules/seo/` | Head metadata, manifest, sitemap, robots |
| `core/modules/content/` | The data model: content, taxonomy, trash, versions, search, redirects, menus, checklist |
| `core/modules/render/` | Layout + component rendering, `<head>` assembly, images, icons |
| `core/modules/forms/` | Form definition registry and validation, public submissions, and the `/form-submit` / `/form-token` endpoints |
| `core/modules/admin/` | The admin shell: asset stamping, the 403 page, nav state, media-usage scan |
| `core/modules/operations/` | Static export, backup, restore, content package, manual updates, local-to-production promotion, Health |
| `core/modules/platform/bootstrap.php` | `bootstrap_core()` — the one loader for every module file |
| `core/router.php` | Front-end routing, admin dispatch |
| `core/bootstrap/` | Per-entry-point bootstraps (`front`, `admin`, `media`), the installer (`setup.php`) and the browser setup (`setup-web.php`) |
| `core/components/` | Fallback components; `sample-component.php` documents the contract |
| `admin/` | One file per page, or `<dir>/index.php`; wrapped by `admin/partials/layout.php` |
| `theme/theme.php` | Manifest: layouts, headers/footers, content types, form seed defaults, styles, scripts |
| `theme/components/`, `theme/layouts/` | The active theme |
| `tests/` | Dependency-free harness; `tests/README.md` explains isolation |
| `storage/` | SQLite DB, cache, logs, sessions, media, sitemap (gitignored) |

Modules are folders under `core/modules/`, loaded by one explicit list in
`bootstrap_core()` — no manifests, discovery, autoloader or namespaces. They
depend one way (`platform → media → seo → content → render/forms/admin →
operations`); `tests/design.test.php` enforces that, so do not reach back up.

## Request flow

1. `index.php` defines `CMS_PATH`, `CORE_PATH`, `STORAGE_PATH` and loads config
   through `config_file_path()` (`CMS_CONFIG_FILE` must be absolute when set).
   `database_file_state()` distinguishes missing/empty/partial/stale/ready.
2. Setup is open while `config.php` is missing, `setup_completed` is false, or
   a local site has a missing, empty or partial database. The browser wizard
   creates config/secrets, installs the chosen profile and locks itself. Once
   `setup_completed` is true, a production site with a missing/empty/partial
   database is 503 and nothing is deleted; a local site may still reopen setup.
   A database with core tables goes through migrations instead.
   `bin/install.php` installs a fresh site from the CLI.
3. `/media`, `/admin`, and front-end requests take their own bootstrap.
4. The front path boots the session, runs `migrate_before_read()`, checks the
   HTML cache, then renders fresh.

Cache rules (`core/bootstrap/front.php`): only anonymous, non-preview GETs of
published 200 pages are written to `storage/cache/`; cached HTML is never served
to a signed-in user, and search/taxonomy views are never cached.

Every admin POST is CSRF-checked centrally in `core/bootstrap/admin.php`. The
password login form and `/admin/sso` are the exceptions: login has its own
throttle, and SSO uses the single-use HMAC token. `/admin/sso` starts no session
until the token succeeds.

## Conventions the test suite enforces

These are checked by `tests/design.test.php`; a change that breaks one fails the suite:

* Every `admin_trans()` key exists in **both** `admin/lang/en.php` and
  `admin/lang/sv.php`. Keys are `area_element` (for example `nav_dashboard`,
  `trash_move`, `settings_site_title_help`), never a sentence; the value holds
  the text that is shown.
* No inline `<style>` blocks in the admin UI.
* Every inline admin `<script>` carries the CSP nonce and admin markup has no
  inline `on*=` event handlers; the admin CSP blocks both otherwise.
* Every CSS class used in admin markup exists in `admin/assets/style.css`.
* Every admin page that includes `admin/partials/layout.php` sets `$pageHelp`.

Beyond what tests check:

* Escape all output with `e()`. Raw HTML is only ever deliberate (component and
  layout render bodies).
* All functions are global; there is no namespace or autoloader. Give new
  helpers a distinct, prefixed name.
* Match the surrounding file's style. Most files start with
  `declare(strict_types=1);`.
* Keep conditional state and feedback CSS — error/success/info/warning colours,
  `.status-*` labels, empty states, `.field-error`, the `.notice*` callouts and
  the `.off-screen` accessibility helper. These only render in their matching
  state, so a static grep finding no uses is not evidence that they are dead.
  Only prune structural utilities that duplicate another rule.
* `theme/assets/icon-192.png` and `icon-512.png` are the placeholder app icons
  the web manifest falls back to (see `icons.app` in the manifest); keep them
  square PNGs. The theme's `favicon.ico` is a browser favicon only — an
  `.ico` is not a usable manifest or apple-touch icon.

## Common changes

### Add a theme component

`theme/components/<name>.php` returns an array with `label`, `description` (the
one line the Add section dialog shows), `schema`, optional `variants`
(`key => label`), `children` (`'any'` | `'none'` | `'some'`),
`allowed_children`, `css`, `js`, optional `structured_data` (receives resolved
props and the page, returns a schema.org node or list), and `render`. Add the name
to `theme.php` under the relevant `content_types[...]['available_components']`,
and a preview image at `theme/assets/previews/<name>.<ext>` if the library tile
should show one — that folder is read for core components too. Schema input types
are listed in `admin/partials/content-editor-templates.php`. `core/components/`
is the fallback when the theme has no file of that name.

Component CSS/JS is collected per request, de-duplicated by component name, and
injected after the theme stylesheets. Theme and admin asset URLs are stamped
with the file's modification time (`asset()`, `admin_asset()`), so editing a
stylesheet or script needs no version bump.

### Structured data

The manifest's `schema` key (a boolean or a map of site/content-type/layout
types) selects page and site JSON-LD; component `structured_data` callbacks add
embedded nodes. The homepage site entity reads the business details settings,
and the stock breadcrumbs component uses `theme_breadcrumb_trail()`.

### Content model

`theme/theme.php` decides which components each content type offers.
`blog_post` and `portfolio_item` are *written* with the `quill-editor`
rich-text component; `page` is *assembled* from components, so its palette is
the section library. Rich text is still offered on pages (and `policy-section`
allows `quill-editor` as its only child), so removing a component from a type's
`available_components` can strand existing content — see the note below.

An `available_components` change is a content-affecting change: the editor only
hydrates components it knows, and an unknown type becomes an HTML comment that
is dropped on the next save. Check seeded and existing content for the component
before removing it.

Top-level assembled components may also carry optional design values —
`variant`, `class` and `html_id` — outside `props`. `core/modules/content/editor.php`
validates them; `core/modules/render/render.php` adds the public `cms-section`
wrapper only when one is set. Nested components never store them.

**Taxonomies** are declared the same way. Core ships `category` and `tag`; the
manifest's `taxonomies` key adds, overrides or removes (`'tag' => false`) one,
and a content type lists the ones its editor offers under `taxonomies`. Terms
are shared across the types that offer a taxonomy. A taxonomy's `url_prefix` is
its archive path, `multiple` decides one-term vs many, and `layout` is its
archive layout. The declarations live in `core/modules/platform/taxonomies.php`;
the term reads and CRUD in `core/modules/content/taxonomy.php`. Health reports a
bad prefix or an undeclared name.

### Add a schema migration

Add a keyed closure to `migrate_registry()` in `core/modules/platform/migrate.php`,
**and** make the same change in `core/bootstrap/setup.php`. Fresh installs never
run migrations, so setup.php is the schema source of truth. Migrations must be
idempotent; a marker file (`storage/.migrations`) skips the registry when it is
current.

### Add an admin page

Create `admin/<page>.php` (or `admin/<page>/index.php`) — paths must be
lowercase `[a-z0-9/-]`. If the page needs more than "signed in", add its
capability to `admin_page_capabilities()` in `core/modules/platform/access.php` and gate
actions with `require_capability()`. Add navigation in
`admin/partials/sidebar.php`, strings to both language files, and a `$pageHelp`
block before including the layout.

## Gotchas

* **Cache invalidation.** Any write path that changes public output must call
  `invalidate_cache()`. `save_content()`, `save_setting()`, menu saves and the
  utilities page already do.
* **`url()` reads the global `$config`**, not `config()`. `index.php` sets it;
  a new entry point that skips that line will silently ignore `config['url']`
  (subfolder deployments). Prefer `config()` for new config reads.
* **Preview is token-based.** Merely being signed in must not change what a URL
  returns — only `?preview=<token>` with the matching `cms_preview` cookie
  relaxes visibility and disables caching.
* **The visual editor has two previews.** The canvas POSTs the form to
  `admin/content/preview.php`, which uses the same `content_editor_payload()`
  builder as save but writes nothing; keep it that way. Both editor modes use
  the same shell. Rich-text types have no sections, add action or Design tab.
* **The admin CSP is nonce-based, and the editor preview shares its page's
  nonce.** Admin responses send `admin_csp_header()` (`script-src 'self'` plus a
  per-request nonce, `object-src 'none'`, `base-uri 'self'`,
  `frame-ancestors 'self'`). Admin inline scripts need the nonce and inline
  event handlers are blocked. The canvas preview is fetched and inserted with
  `srcdoc`, so it inherits the editor page's CSP; the editor form posts the
  page's nonce (`csp_nonce`) and `preview.php` reuses it for the preview's
  inline component script and its own header. Public pages deliberately have no
  CSP because cached HTML and the raw header/footer snippets cannot use
  per-request nonces; do not add one there without solving that.
* **The request contract is four files**: `.htaccess`,
  `deploy/caddy/site.caddy`, `deploy/nginx/micro-cms.nginx` and
  `tests/router.php`. Keep them in step. They block `core/`, `storage/`,
  `bin/`, `deploy/`, `tests/`, `config.php`, `config.example.php`, dotfiles and
  `.php` under `theme/assets/` or `admin/assets/`; serve `theme/assets/`,
  `admin/assets/` and `/favicon.ico` directly; and send everything else through
  `index.php`. Caddy and Nginx return 404 for blocked paths, Apache 403; Apache
  allows `/.well-known/` for Certbot. The Caddy site block and Nginx server
  block own host, TLS, `root`, logs and reloads; the imported/included contract
  owns only the request contract. Nginx expects an upstream named
  `micro_cms_php`; Caddy's `PHP_FPM_SOCKET` is an environment value.
* **A new file under the web root must be world-readable (`644`).** Apache runs
  as `www-data`, which is not the developer's user, so a file created `600`
  cannot be read and a request touching it dies with a *blank 500* — no message,
  no stack trace. This has already cost two debugging sessions:
  `admin/content/duplicate.php` (a new admin page) and
  `core/modules/platform/pagination.php` (required by `bootstrap_core()` on every
  request, so it took the whole site down, not just one page).
  Editing an existing file preserves its mode, so this only bites files that are
  **created**. Check before finishing a change:

  ```bash
  # Empty output means Apache can read everything it serves.
  find admin core theme *.php -type f ! -perm -o=r
  ```

  Fix with `chmod 644 <file>`. Files under `tests/` are never served, so their
  mode does not matter.
* **`storage/` must be writable by the web server user.** SQLite refuses every
  write with "attempt to write a readonly database" otherwise, which surfaces as
  a failed login or a failed save rather than an obvious permissions error.
  Admin → Health reports this class directly; run it before blaming code.
* **HTML minification** only runs when `config('env') === 'production'`;
  component JS is collected and wrapped in a `DOMContentLoaded` handler.
* **The admin UI and the public theme may assume JavaScript.** A control that
  saves when it changes binds a change listener (the form inbox's status select
  and the media upload use `data-autosubmit`) and needs no submit-button
  fallback; the public navigation, menus and forms may use theme scripts to
  work. Inline `on*=` handlers do not work under the admin CSP.
* `config.php` controls `env`, `url`, `storage_path`, `perf_logging`,
  `setup_completed`, session timeout, `security.form_secret`,
  `security.sso_secret`, password/login throttling, `cache_lifetime`,
  activity-log retention and version retention (`versions.keep`).
* **Outgoing mail** is configured in Settings → Email, not `config.php`.
  `mail_send()` in `core/modules/platform/mail.php` is the only send path.
  The default `mail` transport uses PHP `mail()` and logs outside production;
  `smtp` is used as configured even outside production so a test message can
  verify it. The SMTP password lives in the settings table and therefore in a
  full backup. Never echo it in the admin or logs.
* **Form definitions are database rows.** `form_definitions` is the runtime
  source; `theme/theme.php` `form_types` only seeds a fresh install. The
  registry and validation live in `core/modules/forms/definitions.php`, the
  admin manages forms under `admin/forms/`, and theme sections offer forms via
  `form_type_options()`. Each definition carries `notification_emails` and
  `notifications_enabled`; a blank recipient list falls back to the contact
  email only when notifications are enabled. Saving or deleting a form must
  call `invalidate_cache()`.

## Deployment notes

* Setup and the installer create site-specific, gitignored `config.php` from
  `config.example.php` when it is missing and generate missing or short signing
  secrets. Keep `CMS_CONFIG_FILE` absolute. They update `env`,
  `setup_completed` and the security array; other config values stay as
  written. The browser setup is open until the first install completes, so
  complete it promptly; production is locked once `setup_completed` is true.
* The default CLI install is the theme demo + editor and administrator
  accounts. `--empty` is a deliberate headless start; `--demo` is local-only and
  always sets `env => local`; `--env=local|production` chooses the environment
  (a new config defaults to production). A broken theme demo fails the install;
  no theme demo is a warning and installs empty.
* System → Go live (only offered while `env => local`) and `bin/promote.php`
  convert a local site in place. Promotion writes a safety backup, switches to
  production, sets `site_url`, regenerates both signing secrets, creates real
  editor and administrator accounts, removes demo accounts still using their
  default passwords, reassigns their content to the new administrator, clears
  the HTML cache and refreshes the sitemap and search index. The admin page signs
  out; existing non-demo accounts are kept.
* There is no build step. Put the source in the site root (clone or source
  archive) and run setup. System → Updates is the admin code-update path: it
  takes a GitHub tag or uploaded source archive, replaces the runtime paths,
  preserves config/storage/theme, backs up and rolls back with the restore
  lock, and never runs migrations or reloads. Publish a `vX.Y.Z` tag for each
  version; the GitHub source lists tags, not the default branch. The PHP-FPM
  user needs write access to the site root and the update paths; an update that
  cannot write must leave the runtime unchanged.
* `site_url` is the canonical origin; `config.url` is only a path prefix.
  `bin/set-site-url.php` and Settings update the setting, clear the cache and
  regenerate the sitemap.
* SSO is optional. `/admin/sso` is POST-only, HMAC-authenticated, single-use,
  CSRF-exempt, and sessionless until success. `sub` is an existing CMS username;
  the stored role is authoritative. An empty or sub-32-character
  `security.sso_secret` disables it.
* PHP-FPM needs `UMask=0002` and setgid site directories; the installer marks
  the database `0664`, and Health reports the database/WAL/SHM group bits and
  the journal mode. The Caddy site block and Nginx server block own
  host/TLS/root/logs and reloads; the imported `deploy/caddy/site.caddy` and
  included `deploy/nginx/micro-cms.nginx` own only the request contract.
* No multi-site, theme switching or CMS API.

## Verification bar

Run `php tests/run.php` before calling anything done — it must pass. Add or
extend a `tests/<name>.test.php` suite for new behavior; `tests/README.md`
shows the three-line pattern and `tests/helpers.php` has the assertions.

Tests never touch `storage/`: `tests/bootstrap.php` refuses to run if the test
storage resolves inside it, and every artefact lands in `tests/.tmp/`.

Anything the suite cannot check — theme CSS/JS, admin layout, rendered markup —
verify through the local server above rather than assuming it works.
