# AGENTS.md

Project-specific guidance for this repo. The general instructions still apply;
this file only records what is true *here*.

## What this is

A procedural PHP CMS. No classes, no composer, no framework, no build step, no
bundler, no CDN, no ORM. Apache `.htaccess` and Caddy
`deploy/caddy/site.caddy` route everything through `index.php`; the front end
renders database content through theme components and layouts, and `admin/` is
a separate server-rendered admin area. Caddy + PHP-FPM is the fleet target;
Apache remains supported.

Editors manage content. Design and structure live in `theme/`.

## Plan of record

`plan.md` is the single plan of record for what is next: scope, phase order, the
verification bar and the non-goals. The completed programmes are kept as history:
`old-plan-2.md` is the previous plan and `old-plan.md` is the programme before
it — extend `plan.md` rather than adding another `*plan*.md`, never add phases to
either old plan, and update `plan.md` when a phase ships.

## Commands

```bash
# Whole suite (each test file runs in its own PHP process)
php tests/run.php

# One or more suites (matches test filenames)
php tests/run.php content
php tests/run.php csrf

# Local site, using the built-in server (php -S ignores .htaccess)
CMS_CONFIG_FILE="$PWD/tests/config.server.php" \
  php -S 127.0.0.1:8080 tests/router.php

# Fleet: install, cut over, release and upgrade (CMS_CONFIG_FILE is absolute)
CMS_CONFIG_FILE=/srv/site/config.php php bin/install.php --site-url=... ...
CMS_CONFIG_FILE=/srv/site/config.php php bin/set-site-url.php https://example.com
CMS_TEMPLATE_DIR=/srv/release ./deploy/build-release.sh
CMS_TEMPLATE_DIR=/srv/release bin/upgrade.sh /srv/site
```

There is no linter, formatter, or asset build. Do not introduce one.

Target runtime is PHP 8.0+. Apache shared hosting is supported; the fleet runs
Caddy + PHP-FPM. Local dev currently runs PHP 8.5 with `pdo_sqlite` and
`imagick`; `zip` is **not** installed.
`pdo_sqlite` and `imagick` are real requirements — image variants and LQIP
generation depend on Imagick.

First run: a fleet site is installed with `bin/install.php` (theme demo + the
`client` editor and `staff` admin accounts; `--empty` for no content; `--demo`
for the three local demo users). The local web installer still runs when
`config.php` has `setup_completed => false`; it imports the theme demo and the
three demo users `admin`/`admin`, `editor`/`editor`, `author`/`author`.
Never use those demo passwords on a public site.

## Where things are

| Path | Role |
| --- | --- |
| `index.php` | Single front controller: installer check, then media / admin / front |
| `config.example.php` | Provisioner's full config template |
| `VERSION` | Release version |
| `.htaccess` / `deploy/caddy/site.caddy` | Apache and Caddy request contracts |
| `bin/` | `install.php`, `set-site-url.php`, `upgrade.sh` |
| `deploy/caddy/` | Caddy fragment + the PHP-FPM/manual-matrix notes |
| `core/modules/platform/` | Foundation: config, HTTP, sessions, db, cache, settings, auth, SSO, access, i18n, migrations, validation |
| `core/modules/media/` | Media rows, URLs, image value resolution, upload processing |
| `core/modules/seo/` | Head metadata, manifest, sitemap, robots |
| `core/modules/content/` | The data model: content, taxonomy, trash, versions, search, redirects, menus, checklist |
| `core/modules/render/` | Layout + component rendering, `<head>` assembly, images, icons |
| `core/modules/forms/` | Form definition registry and validation, public submissions, and the `/form-submit` / `/form-token` endpoints |
| `core/modules/admin/` | The admin shell: asset stamping, the 403 page, nav state, media-usage scan |
| `core/modules/operations/` | Static export, backup, restore, content package, manual updates, Health |
| `core/modules/platform/bootstrap.php` | `bootstrap_core()` — the one loader for every module file |
| `core/router.php` | Front-end routing, admin dispatch |
| `core/bootstrap/` | Per-entry-point bootstraps (`front`, `admin`, `media`) and the installer (`setup.php`) |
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
2. An incomplete install is 503 in production and never deleted. Locally the
   web installer (`setup_web_run()`) creates the demo; a database with core
   tables goes through migrations instead. The fleet uses `bin/install.php`.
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
`allowed_children`, `css`, `js`, and `render`. Add the name
to `theme.php` under the relevant `content_types[...]['available_components']`,
and a preview image at `theme/assets/previews/<name>.<ext>` if the library tile
should show one — that folder is read for core components too. Schema input types
are listed in `admin/partials/content-editor-templates.php`. `core/components/`
is the fallback when the theme has no file of that name.

Component CSS/JS is collected per request, de-duplicated by component name, and
injected after the theme stylesheets. Theme and admin asset URLs are stamped
with the file's modification time (`asset()`, `admin_asset()`), so editing a
stylesheet or script needs no version bump.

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
* **The request contract is three files**: `.htaccess`,
  `deploy/caddy/site.caddy` and `tests/router.php`. Keep them in step. They
  block `core/`, `storage/`, `bin/`, `deploy/`, `tests/`, `config.php`,
  `config.example.php`, dotfiles and `.php` under `theme/assets/` or
  `admin/assets/`; serve `theme/assets/`, `admin/assets/` and `/favicon.ico`
  directly; and send everything else through `index.php`. Caddy returns 404 for
  blocked paths, Apache 403; Apache allows `/.well-known/` for Certbot. The
  app's Caddy site block owns host, TLS and `root`; the imported CMS fragment
  owns the request contract.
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

## Fleet notes

* The provisioner writes `config.php` from `config.example.php`, including both
  signing secrets, and keeps `CMS_CONFIG_FILE` absolute. The installer only
  flips `setup_completed`; it does not rewrite the rest of the config.
* The default install is the theme demo + `client` (editor) and `staff` (admin).
  `--empty` is a deliberate headless start; `--demo` is local-only. A broken
  theme demo fails the install; no theme demo is a warning and installs empty.
* `deploy/build-release.sh` copies only the runtime manifest and writes
  `VERSION`; `bin/upgrade.sh` preserves `config.php`, `storage/` and `theme/`
  and does not reload Caddy/PHP-FPM.
* System → Updates is the self-hosted code-update path. It replaces only the
  release-owned runtime paths, backs up and rolls back with the restore lock,
  and never runs migrations or reloads. Fleet installs keep the control-plane
  path. Publish a `vX.Y.Z` tag for each release; the GitHub source lists tags,
  not the default branch. The PHP-FPM user needs write access to the site root
  and the release-owned paths; an update that cannot write must leave the
  runtime unchanged.
* `site_url` is the canonical origin; `config.url` is only a path prefix.
  `bin/set-site-url.php` and Settings update the setting, clear the cache and
  regenerate the sitemap. The app updates its own `cms_url` at the same time;
  set both before exposing the public host.
* SSO is optional. `/admin/sso` is POST-only, HMAC-authenticated, single-use,
  CSRF-exempt, and sessionless until success. `sub` is an existing CMS username;
  the stored role is authoritative. An empty or sub-32-character
  `security.sso_secret` disables it.
* PHP-FPM needs `UMask=0002` and setgid site directories; the installer marks
  the database `0664`, and Health reports the database/WAL/SHM group bits and
  the journal mode. The app owns Caddy's host/TLS/root/logs and reloads; the
  imported `deploy/caddy/site.caddy` owns only the request contract.
* No multi-site, theme switching, CMS API, client role or write access to the
  app database.

## Verification bar

Run `php tests/run.php` before calling anything done — it must pass. Add or
extend a `tests/<name>.test.php` suite for new behavior; `tests/README.md`
shows the three-line pattern and `tests/helpers.php` has the assertions.

Tests never touch `storage/`: `tests/bootstrap.php` refuses to run if the test
storage resolves inside it, and every artefact lands in `tests/.tmp/`.

Anything the suite cannot check — theme CSS/JS, admin layout, rendered markup —
verify through the local server above rather than assuming it works.
