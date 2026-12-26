# Micro CMS

A lightweight PHP CMS, using components for modular design and page editor for content management.

Ideal for small websites, demos, or projects where speed, simplicity, and maintainability matter.

The goal is to have a good user experience, for both developers and editors, with very few moving parts.

Developers set up a theme with design and structure, cms users add and edit content (not design!).

---

## Coding style

This CMS is built in a procedural style, without any classes or objects.

Effort has been made to avoid the complexity of the modern web ecosystems.

There is no build-step, no asset bundling, no ORM, no framework, not even composer packages. 

We want to present the user with html whenever they visit an url, it's not rocket surgery.

---

## Project Structure

* `theme/components/` – Custom PHP components for your pages
* `theme/layouts/` – Page wrappers (default, landing, blog, portfolio, policy, archives)
* `theme/partials/` – Shared includes, such as the public form renderer
* `theme/demo/` – The demo content package a fresh install imports
* `theme/assets/` – Global CSS, JavaScript, and images
* `storage/` – Cache, logs, media uploads, SQLlite file, sitemap.xml.
* `admin/` – Admin panel for creating/editing content and managing users
* `core/modules/` – The engine, one folder per module: `platform` (config, db,
  auth, access, cache, settings, migrations, validation), `media`, `seo`,
  `content`, `render`, `forms`, `admin` and `operations`
* `core/bootstrap/` – Per-entry-point bootstraps and the installer
* `core/router.php` – Front-end and admin dispatch

---

## Documentation

This file is the overview. Each audience has its own guide with the detail:

* [`USERS.md`](USERS.md) – for editors and administrators: publishing, media,
  menus, forms, taxonomies, settings and the utilities.
* [`THEME_DEVELOPERS.md`](THEME_DEVELOPERS.md) – for building a theme: the
  manifest, components, layouts, taxonomies, forms, menus, images and styling.
* [`DEVELOPERS.md`](DEVELOPERS.md) – for working on the CMS itself: the request
  lifecycle, modules, data model, admin and testing.
* [`AGENTS.md`](AGENTS.md) – the rules and conventions a change must respect.
* [`plan.md`](plan.md) – the plan of record: what is next.

The same editor and theme-developer material is available inside the CMS at
**Help → Documentation** (`/admin/docs`).

---

## Workflow

1. Build your components and place them in `theme/components/`.
2. Add global CSS and assets in `theme/assets/`.
3. Open the editor at `/admin/` to add or edit content and components.
4. Save changes and pages should update instantly.

**Example:** create a `hero-section` component, then add it to the homepage in the editor.

---

## Components

A component is a single file with a render function and specific css, js and editable fields.

These parts files will be parsed and combined when a page renders.

The CSS ends up in a style tag within the page head.

The JS ends up in a script tag that runs after DOMContentLoaded.

The componentName.php basically decides:
* how the component html is rendered
* which attributes are editable in the CMS
* which child elements are allowed (if any)
* CSS and JS to load only if component is on page

---

## Requirements

* PHP 8.0 or higher
* PDO module (for using SQLite)
* Imagick module (for image conversions)
* Zip support for the static export and backups: the `zip` extension (preferred) or `phar`
* File write permissions for `storage/`
* Apache 2.4 with `.htaccess`, or Caddy 2 + PHP-FPM. Caddy is the fleet target;
  its request contract is `deploy/caddy/site.caddy`. In the fleet, the app's
  Caddy site block owns hosts, TLS and `root`; the CMS fragment owns only the
  request contract.

---

## Local Development

Download the repo, have php installed, and use Apache/XAMPP, Caddy, or the
built-in server with `tests/router.php`:

```bash
CMS_CONFIG_FILE="$PWD/tests/config.server.php" \
  php -S 127.0.0.1:8080 tests/router.php
```

All requests go through `index.php`; `.htaccess`, `deploy/caddy/site.caddy` and
`tests/router.php` are the three matching request contracts.

Make sure there are sufficient permissions to write files in `storage`.

The storage folder will be created automatically if no `storage/data.sqlite` file exists.

When logged in, you can run one of the utility tools to fill the site with demo-data from the default theme.

Check the config.php file to make sure `setup_completed` is set to `false` for the first visit.

Access the editor at `/admin/` to manage content and users.

Demo accounts, one per role. The password is the username:

* `admin`  / `admin`  — administrator
* `editor` / `editor` — editor
* `author` / `author` — author

These three belong to `--demo` and the local web installer. A fleet install
(`bin/install.php` without `--demo`) creates the two real accounts instead.

---

## Install and deploy

The fleet path is a headless install from a prepared release. The app owns the
host block, TLS, `root` and reloads; the CMS ships the request contract.

### Build a release

```bash
CMS_TEMPLATE_DIR=/srv/micro-cms/templates/0.1.0 \
  ./deploy/build-release.sh
```

The output must be empty or new. `CMS_RELEASE_VERSION` can stamp a different
`VERSION`; otherwise the repo's `VERSION` is copied. The manifest is
`index.php`, `admin/`, `core/`, `theme/`, `bin/`, `config.example.php`,
`VERSION`, `.htaccess` and `deploy/caddy/`. Tests, `storage/`, `config.php`,
docs, references, `.git` and the build script never enter the release.

Tag every published release with its version (for example `v0.2.0`). The
self-hosted **System → Updates** page lists those tags from the public
repository; untagged commits and the default branch are never offered.

Write the site's `config.php` from `config.example.php` (the app owns this,
including both signing secrets), then run the installer with an absolute
`CMS_CONFIG_FILE`:

```bash
CMS_CONFIG_FILE=/srv/micro-cms/site/config.php \
php /srv/micro-cms/site/bin/install.php \
  --site-url=https://example.com \
  --site-title='Example site' \
  --language=sv \
  --timezone=Europe/Stockholm \
  --contact-email=hello@example.com \
  --client-user=client --client-email=client@example.com \
  --staff-user=staff   --staff-email=staff@example.com
```

The default profile imports the active theme's demo, sets the CLI environment
settings last, and creates the two fleet accounts — `client` (editor, the site
owner) and `staff` (admin, the operator). It prints one JSON object with the
generated passwords. Store them securely and change them when handing over.

* `--empty` installs the baseline with no demo and no homepage. `/` remains the
  404 fallback until the first page is published and set in Settings.
* `--demo` is the local profile: the theme demo plus the three demo users.
  Do not use it for a fleet site.
* A theme with no demo installs empty with a warning; a broken demo fails the
  install and leaves no half-installed database.
* The installer refuses an existing database (exit 3) and leaves no database
  after a failed install. Other exits are 2 (usage/validation), 4
  (config/permissions), 5 (database/schema) and 6 (theme demo).

The PHP-FPM user needs write access to the site's `storage/`. The installer
creates the directories `0775` with `umask 0002`, marks the database `0664`,
and the app writes `config.php` `0640`. Set the FPM pool's `UMask=0002` and make
the site directories setgid so the database, cache, sessions and WAL files stay
group-writable. Health reports the modes it can see.

### Upgrade

```bash
CMS_TEMPLATE_DIR=/srv/micro-cms/templates/0.2.0 \
  bin/upgrade.sh /srv/micro-cms/site
```

The script rsyncs the prepared release into the site with `--delete`, keeping
`config.php`, `storage/` and `theme/`, prints the old and new VERSION, and does
**not** reload Caddy or PHP-FPM. Reload them from the app. If OPcache has
`validate_timestamps=0`, reload FPM after writing config as well.

### Self-hosted updates

An administrator can install a release from **System → Updates** in the admin:
upload a release zip (built by `deploy/build-release.sh`, or a tagged
repository archive) or choose a version tag from the public GitHub repository.
Every check, download and install is an explicit POST.

The updater replaces only `index.php`, `core/`, `admin/`, `bin/`,
`config.example.php`, `VERSION`, `.htaccess` and `deploy/caddy/` when present.
It keeps `config.php`, `storage/` (including the database and media), `theme/`
and unrelated root files, writes a full safety backup to Local backups, takes
the restore lock, and puts the site into maintenance mode for the swap. It
never touches the database, runs migrations or executes a shell command.
Reload Caddy and PHP-FPM yourself; migrations run on the next admin request or
from Utilities.

This path needs the PHP `zip` or `phar` extension; the GitHub source also needs
a working HTTPS client. The PHP user must be able to write the site root and
the release-owned paths; if it cannot, the update fails before swapping.
Fleet installs keep using the control-plane release path.

### Canonical origin

`site_url` is the canonical origin; `config.url` is only the path prefix for a
subfolder install. At cutover:

```bash
CMS_CONFIG_FILE=/srv/micro-cms/site/config.php \
  php /srv/micro-cms/site/bin/set-site-url.php https://example.com
```

The command validates the origin, saves `site_url`, clears the HTML cache and
regenerates the sitemap; it does not rewrite `config.php`. The app must update
its own `cms_url` at the same time and set both before exposing the public host.
The Settings page uses the same validation and refresh.

### Caddy + PHP-FPM

[`deploy/caddy/README.md`](deploy/caddy/README.md) has the interface, the app
fragment example, the PHP-FPM contract and the curl matrix.
[`deploy/caddy/site.caddy`](deploy/caddy/site.caddy) assumes the app block sets
`root` and that `PHP_FPM_SOCKET` is in Caddy's environment. It blocks `core/`,
`storage/`, `bin/`, `deploy/`, `tests/`, both config files, dotfiles and asset
PHP, serves only the public assets and routes everything else to `index.php`.
Apache with `.htaccess` remains supported.

### SSO

An SSO provider signs a short-lived token and POSTs it to `/admin/sso` in a
form field named `token`. The CMS links the token's `sub` to an existing CMS
username; the stored role is authoritative, so a token cannot elevate an
author. The provider adds the handoff form; no GET, no CSRF token and no
provider-specific integration is required.

Set `security.sso_secret` to a random string of at least 32 characters. An empty
or short secret disables the endpoint (404). Tokens are single-use and accepted
for at most five minutes. A failure creates no session and shows a generic page;
the normal password login remains the fallback. The exact token format is in
[`DEVELOPERS.md`](DEVELOPERS.md#sso-handoff).

### First-run and launch checklist

1. Build the release, write `config.php` from `config.example.php`, and install
   with the theme demo (default) or `--empty`.
2. Sign in and replace the demo Home/pages, media, menus and taxonomies with the
   client's content. Publish the homepage and confirm it in Settings.
3. Check `/`, `/admin/login`, the menus, forms, `/sitemap.xml` and
   `/robots.txt` on the staging origin.
4. Run `bin/set-site-url.php https://public.example` and update the app's
   `cms_url` while still on staging.
5. Point DNS and TLS at the site; reload Caddy/PHP-FPM; re-run the Caddy or
   Apache matrix from `deploy/caddy/README.md`.
6. Remove any `--demo` users, change the two fleet passwords after handover,
   and take a backup.

---

## Features & Roadmap

### Implemented

* Content CRUD for pages, blog posts and portfolio items
* Taxonomies (Categories and Tags by default, more declared by the theme), with archive layouts
* Nested pages
* Visual page editor: live rendered canvas, sidebar menu, section selection, add-section dialog, drag ordering, device/zoom
* Assembled section pages with nested components, rich text for written content with media-library images and internal content links
* Section Design tab: theme variants, extra CSS classes and an HTML id
* User CRUD with three roles (administrator, editor, author) and capability checks
* Login/logout, password reset by emailed link, login throttling, CSRF protection on every admin POST
* Menu CRUD with drag-and-drop items
* Media manager: resized variants, WebP with JPEG/PNG fallback, LQIP placeholders, alt text, non-destructive crop/rotate/flip and focal point
* Per-language media alt text, descriptions and captions, falling back to the shared value
* Media captions in the stock blog featured image and portfolio gallery where a caption is set
* Theme image rendering (`render_image()`): media ids become responsive `<picture>` elements, while theme filenames and URLs stay plain images
* Featured image and ordered gallery fields on the content types that render them, plus a media picker for the social image
* Site settings (homepage, per-language content-type and taxonomy URL prefixes, timezone, date format, site description, logo, favicon, custom CSS, image quality, admin language)
* Outgoing email through the host's `mail()` or SMTP, configured in Settings with a test message
* Per-language site title, description, SEO title suffix and default social image overrides
* Right-to-left support for the public theme and admin layout, including mirrored controls
* Header and footer script fields and custom CSS (raw, administrators only)
* Maintenance mode: a 503 for visitors while the admin keeps working
* Draft, scheduled, published and archived statuses
* Token-based preview of unpublished content
* Content version history with restore
* Editor autosave every minute, with an unsaved-changes warning
* Pre-publish checklist: required component fields block, accessibility and SEO gaps warn
* Security headers on every response (nosniff, frame policy, referrer policy, HSTS), plus a nonce-based Content-Security-Policy on admin pages
* Trash: deleting keeps content recoverable, with restore and permanent delete
* Activity log (audit trail) with configurable retention
* Built-in analytics: page views, unique visitors, top pages and referrers, cache-hit ratio (no IPs stored)
* Front-end search over titles and body text
* SEO metadata: description, canonical, Open Graph, Twitter, JSON-LD
* XML sitemap generator
* HTML page cache, minified in production
* Consent-gated header/footer scripts with an editable Accept/Decline bar, a footer Cookie settings link, and consent-aware page cache variants
* Admin-managed forms with typed fields, help text, options, per-form notification toggles and recipients, per-form auto-replies, a searchable submissions inbox, and notification delivery state with resend
* Manual in-admin updates from a release file or a tagged GitHub release, with archive validation, a safety backup, a shared restore lock, maintenance mode and rollback
* Bulk actions on the content list
* Utilities page: clear or warm the cache, reset analytics, regenerate sitemap, publish due content, run migrations, restore data
* Static-site export: download the cached pages, theme assets and media as a zip
* Full backup download: the whole site — code, database, media library and sitemap — as a zip, for moving it to another server
* Scheduled local backups with retention, listed under Utilities with download and delete, plus Health reporting of the last attempt
* Restore Data from a local backup or uploaded archive, with archive validation, a safety backup, a restore lock and a forced sign-out
* Headless CLI installer with the theme-demo, `--empty` and `--demo` profiles, plus two fleet accounts
* Prepared releases, `bin/upgrade.sh` and the `site_url` cutover command
* Optional POST SSO for existing accounts, with a single-use HMAC token and local passwords as the fallback
* Caddy + PHP-FPM request contract, with Apache `.htaccess` parity
* In-app documentation for editors and theme developers
* Admin interface in English and Swedish

### Planned

The plan of record is [`plan.md`](plan.md). The previous completed plan is [`old-plan-2.md`](old-plan-2.md); the original programme, including the deferred multi-language design, is [`old-plan.md`](old-plan.md).

### Maybe

Unscheduled ideas are listed under Backlog in [`plan.md`](plan.md).

---

## Contributing

Feel free to open issues, submit pull requests, or create new components to enhance the CMS.

---

## License

Do what you want
