# Micro CMS

A lightweight PHP CMS, using components for modular design and page editor for content management.

Ideal for small websites, demos, or projects where speed, simplicity, and maintainability matter.

The goal is to have a good user experience, for both developers and editors, with very few moving parts.

Developers set up a theme with design and structure, cms users add and edit content (not design!).

---

## Coding style

This CMS is built in a procedural style, without any classes or objects.

Effort has been made to avoid the complexity of the modern web ecosystems.

There is no build step, no asset bundling, no ORM, no framework, not even composer packages.

We want to present the user with html whenever they visit an url, it's not rocket surgery.

---

## Project Structure

* `theme/components/` – Custom PHP components for your pages
* `theme/layouts/` – Page wrappers (default, landing, blog, portfolio, policy, archives)
* `theme/partials/` – Shared includes, such as the public form renderer
* `theme/demo/` – The demo content package a new install can import
* `theme/assets/` – Global CSS, JavaScript, and images
* `storage/` – Cache, logs, media uploads, SQLite file, sitemap.xml.
* `admin/` – Admin panel for creating/editing content and managing users
* `core/modules/` – The engine, one folder per module: `platform` (config, db,
  auth, access, cache, settings, migrations, validation), `media`, `seo`,
  `content`, `render`, `forms`, `admin` and `operations`
* `core/bootstrap/` – Per-entry-point bootstraps and the installer
* `core/router.php` – Front-end and admin dispatch
* `bin/` – CLI install, promote and site URL commands
* `deploy/` – Caddy and Nginx request-contract files

---

## Documentation

This file is the overview. Each audience has its own guide with the detail:

* [`USERS.md`](USERS.md) – for editors and administrators: publishing, media,
  menus, forms, taxonomies, settings, updates, going live and the utilities.
* [`THEME_DEVELOPERS.md`](THEME_DEVELOPERS.md) – for building a theme: the
  manifest, components, layouts, taxonomies, forms, menus, images and styling.
* [`DEVELOPERS.md`](DEVELOPERS.md) – for working on the CMS itself: the request
  lifecycle, modules, data model, admin and testing.
* [`AGENTS.md`](AGENTS.md) – the rules and conventions a change must respect.

The editor and theme-developer guides, plus the Reference tab, are available
inside the CMS at **Help → Documentation** (`/admin/docs`).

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

Component files are parsed and combined when a page renders.

The CSS ends up in a style tag within the page head.

The JS ends up in a script tag that runs after DOMContentLoaded.

A component file decides:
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
* File write permissions for `storage/`, and for the site root or `config.php`
  while setup creates or updates it
* Apache 2.4 with `.htaccess`, Caddy 2 + PHP-FPM, or Nginx + PHP-FPM. The Caddy
  request contract is `deploy/caddy/site.caddy`; the Nginx contract is
  `deploy/nginx/micro-cms.nginx`. In Caddy or Nginx the enclosing site/server
  block owns the host, TLS, `root` and reloads; the imported/included contract
  owns only the request contract.

---

## Local Development

Clone or download the repo, ensure PHP 8 is installed, and use Apache/XAMPP,
Caddy, Nginx, or the built-in server with `tests/router.php`:

```bash
php -S 127.0.0.1:8080 tests/router.php
```

All requests go through `index.php`; `.htaccess`, `deploy/caddy/site.caddy`,
`deploy/nginx/micro-cms.nginx` and `tests/router.php` are the four matching
request contracts.

Open http://127.0.0.1:8080. A fresh site, or a local site whose
`storage/data.sqlite` was removed, shows the setup wizard. Choose **Local
development** to install the theme demo and these demo accounts (the password
is the username):

* `admin`  / `admin`  — administrator
* `editor` / `editor` — editor
* `author` / `author` — author

The wizard creates `config.php` from `config.example.php` when it is missing,
generates both signing secrets and marks setup complete. Setup is open until
the first install finishes, so complete it promptly on a public server.
`config.php` is site-specific and ignored by git; the checkout does not ship a
site config.

The same local profile is available from the command line:

```bash
CMS_CONFIG_FILE="$PWD/config.php" php bin/install.php --demo
```

The default CLI install without `--demo` creates an editor and an
administrator account instead. To reinstall a local site, remove
`storage/data.sqlite` (and its `-wal`/`-shm` sidecars); setup opens again. A
production site with `setup_completed => true` does not reopen and returns 503
if its database goes missing.

Use **System → Go live** or `bin/promote.php` before publishing a site that
started locally. Access the editor at `/admin/` to manage content and users.

---

## Install and deploy

There is no build step. Put the CMS files in the site root by cloning the
repository or extracting a source archive, then install from the browser or the
CLI. Make the repository root the web server's `root`; `index.php` must be
directly inside it. Your web server owns the host block, TLS, `root` and
reloads; the CMS ships the request contract.

If you clone the repository, `.git`, `tests/` and docs are present too. A
GitHub tag zip avoids `.git` but still contains tests and docs. None of these
are needed at runtime; the request contracts block or route them, and System →
Updates ignores them.

Give published versions a tag (for example `v1.2.3`). **System → Updates** lists
those tags from the public repository; untagged commits and the default branch
are never offered.

Open the site and choose **Production** in the setup wizard. The wizard creates
`config.php` from `config.example.php` when it is missing, generates both
signing secrets, writes a production site with real editor and administrator
accounts, and then locks itself. The wizard is open to anyone who can reach
the site until setup completes, so complete it promptly.

For a headless install, run the installer with an absolute `CMS_CONFIG_FILE`:

```bash
CMS_CONFIG_FILE=/srv/micro-cms/site/config.php \
php /srv/micro-cms/site/bin/install.php \
  --env=production \
  --site-url=https://example.com \
  --site-title='Example site' \
  --language=sv \
  --timezone=Europe/Stockholm \
  --contact-email=hello@example.com \
  --editor-user=editor --editor-email=editor@example.com \
  --admin-user=admin   --admin-email=admin@example.com
```

If `config.php` is missing, the installer creates it from
`config.example.php`; it never overwrites an existing file wholesale. It fills
missing or short signing secrets, uses or sets the environment and marks setup
complete.

The default profile imports the active theme's demo, sets the CLI environment
settings last, and creates an editor account (role editor) and an
administrator account (role administrator). It prints one JSON object with
the generated passwords. Store them securely and change them when handing
over.

* `--empty` installs the baseline with no demo and no homepage. `/` remains the
  404 fallback until the first page is published and set in Settings.
* `--demo` is the local profile: the theme demo plus the three demo users.
  It always uses `env => local`. Do not use it on a public site.
* `--env=local|production` sets the environment. A new config defaults to
  production; an existing config keeps its environment unless this is passed.
* A theme with no demo installs empty with a warning; a broken demo fails the
  install and leaves no half-installed database.
* The installer refuses an existing database (exit 3) and leaves no database
  after a failed install. Other exits are 2 (usage/validation), 4
  (config/permissions), 5 (database/schema) and 6 (theme demo).

The PHP-FPM user needs write access to the site's `storage/`. The installer
creates the directories `0775` with `umask 0002` and marks the database `0664`.
Set the FPM pool's `UMask=0002` and make the site directories setgid so the
database, cache, sessions and WAL files stay group-writable. Health reports the
modes it can see. Keep `config.php` readable only by the web server user (for
example `0640`).

### Promote a local site

A local site can be converted to production in place, without moving files to
another host:

* **System → Go live** in the admin. The page is only offered while
  `config.php` has `env => local`.
* `bin/promote.php` from the command line:

```bash
CMS_CONFIG_FILE=/srv/micro-cms/site/config.php \
php /srv/micro-cms/site/bin/promote.php \
  --site-url=https://example.com \
  --editor-user=editor --editor-email=editor@example.com \
  --admin-user=admin   --admin-email=admin@example.com
```

Promotion switches the same install to `env => production`, sets the
canonical `site_url`, generates fresh signing secrets, creates real editor and
administrator accounts, removes demo accounts that still use their default
passwords, reassigns their content to the new administrator, clears the HTML
cache, refreshes the search index and sitemap, and writes a safety backup.
Existing non-demo accounts are kept. The admin page shows the new passwords and
signs you out; the CLI prints them. Moving the converted site to another host
remains a separate backup/deployment step.

### Admin updates

An administrator can update the CMS code from **System → Updates** in the
admin: upload a source archive (for example a GitHub tag zip) or choose a
version tag from the public GitHub repository. Every check, download and
install is an explicit POST.

The updater replaces only `index.php`, `core/`, `admin/`, `bin/`,
`config.example.php`, `VERSION`, `.htaccess` and the `deploy/caddy/` and
`deploy/nginx/` contracts when present.
It keeps `config.php`, `storage/` (including the database and media), `theme/`
and unrelated root files, writes a full safety backup to Local backups, takes
the restore lock, and puts the site into maintenance mode for the swap. It
never touches the database, runs migrations or executes a shell command.
Reload Caddy, Nginx or PHP-FPM yourself; migrations run on the next admin
request or from Utilities.

This path needs the PHP `zip` or `phar` extension; the GitHub source also needs
a working HTTPS client. The PHP user must be able to write the site root and
the update paths; if it cannot, the update fails before swapping.

### Canonical origin

`site_url` is the canonical origin; `config.url` is only the path prefix for a
subfolder install. To set or change it:

```bash
CMS_CONFIG_FILE=/srv/micro-cms/site/config.php \
  php /srv/micro-cms/site/bin/set-site-url.php https://example.com
```

The command validates the origin, saves `site_url`, clears the HTML cache and
regenerates the sitemap; it does not rewrite `config.php`. The Settings page
uses the same validation and refresh.

### Caddy + PHP-FPM

[`deploy/caddy/README.md`](deploy/caddy/README.md) has the interface, the
site-block example, the PHP-FPM contract and the curl matrix.
[`deploy/caddy/site.caddy`](deploy/caddy/site.caddy) assumes your site block sets
`root` and that `PHP_FPM_SOCKET` is in Caddy's environment. It blocks `core/`,
`storage/`, `bin/`, `deploy/`, `tests/`, both config files, dotfiles and asset
PHP, serves only the public assets and routes everything else to `index.php`.
Apache with `.htaccess` and Nginx with `deploy/nginx/micro-cms.nginx` remain
supported.

### Nginx + PHP-FPM

[`deploy/nginx/README.md`](deploy/nginx/README.md) has the interface, an
example server block, the Nginx/PHP-FPM assumptions and the curl matrix.
[`deploy/nginx/micro-cms.nginx`](deploy/nginx/micro-cms.nginx) is a server-block
include. It expects an upstream named `micro_cms_php`, blocks `core/`,
`storage/`, `bin/`, `deploy/`, `tests/`, both config files, dotfiles and asset
PHP, serves only the public assets and routes everything else to `index.php`.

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

1. Deploy the CMS files (clone or source archive), then install from the
   browser wizard (choose **Production**) or the CLI. The theme demo is optional
   with either.
2. Sign in and set up the site's Home/pages, media, menus, taxonomies and
   Business details, replacing or extending the theme demo if it was installed.
   Publish the homepage and confirm it in Settings.
3. Check `/`, `/admin/login`, the menus, forms, `/sitemap.xml`, `/robots.txt`
   and the homepage JSON-LD on the staging origin.
4. While still on staging, set the canonical origin with:

   ```bash
   CMS_CONFIG_FILE=/srv/micro-cms/site/config.php \
     php /srv/micro-cms/site/bin/set-site-url.php https://public.example
   ```

5. Point DNS and TLS at the site; reload Caddy, Nginx or PHP-FPM; re-run the
   manual matrix for your server (`deploy/caddy/README.md` also covers Apache
   parity; `deploy/nginx/README.md` covers Nginx).
6. Change the generated account passwords after handover and take a backup.

---

## Features & Roadmap

### Implemented

* Content CRUD for pages, blog posts and portfolio items
* Taxonomies (Categories and Tags by default, more declared by the theme), with archive layouts
* Nested pages
* Visual page editor: live rendered canvas, sidebar menu, section selection, add-section dialog, drag ordering, device/zoom
* Assembled section pages with nested components, rich text for written content with media-library images and internal content links
* Section Design tab: theme variants, with extra CSS classes and an HTML id under Advanced
* User CRUD with three roles (administrator, editor, author) and capability checks
* Login/logout, password reset by emailed link, login throttling, CSRF protection on every admin POST
* Menu CRUD with drag-and-drop items
* Media manager: resized variants, WebP with JPEG/PNG fallback, LQIP placeholders, alt text, non-destructive crop/rotate/flip and focal point
* Per-language media alt text, descriptions and captions, falling back to the shared value
* Media captions in the stock blog featured image and portfolio gallery where a caption is set
* Theme image rendering (`render_image()`): media ids become responsive `<picture>` elements, while theme filenames and URLs stay plain images
* Featured image and ordered gallery fields on the content types that render them, plus a media picker for the social image
* Site settings (homepage, per-language content-type and taxonomy URL prefixes, timezone, per-language date format, site description, logo, favicon, contact email, business phone/address/profile URLs/opening hours, custom CSS, image quality, admin language)
* Outgoing email through the host's `mail()` or SMTP, configured in Settings with a test message
* Per-language site title, description, SEO title suffix and default social image overrides
* Per-language consent wording and policy URL, plus maintenance message overrides
* Per-language form labels, help text, option labels and auto-reply content, falling back to the default language
* Right-to-left support for the public theme and admin layout, including mirrored controls
* Header and footer script fields and custom CSS (raw, administrators only)
* Maintenance mode: a language-aware 503 for visitors while the admin keeps working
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
* SEO metadata: description, canonical, Open Graph, Twitter, JSON-LD (WebSite, Organization/LocalBusiness details, Article metadata, breadcrumbs, manifest page types and component structured data)
* XML sitemap generator
* HTML page cache, minified in production
* Consent-gated header/footer scripts with an editable Accept/Decline bar, a footer Cookie settings link, and consent-aware page cache variants
* Admin-managed forms with typed fields, help text, options, per-form notification toggles and recipients, per-form auto-replies, a searchable submissions inbox, and notification delivery state with resend
* Manual in-admin updates from an uploaded source archive or a GitHub version tag, with archive validation, a safety backup, a shared restore lock, maintenance mode and rollback
* Bulk actions on the content list
* Utilities page: clear or warm the cache, reset analytics, regenerate sitemap, publish due content, run migrations, restore data
* Static-site export: download the cached pages, theme assets and media as a zip
* Full backup download: runtime code, database, media library, sitemap and a config with signing secrets removed, as a zip; the CLI scripts, deploy contracts, `VERSION` and `config.example.php` are not included
* Scheduled local backups with retention, listed under Utilities with download and delete, plus Health reporting of the last attempt
* Restore Data from a local backup or uploaded archive, with archive validation, a safety backup, a restore lock and a forced sign-out
* Browser first-run setup with local development and production profiles; creates `config.php`, signing secrets and the database when missing
* Headless CLI installer with the theme-demo, `--empty` and `--demo` profiles, plus editor and administrator accounts
* Local-to-production promotion in the admin or from the CLI, with a safety backup, fresh signing secrets and demo-account replacement
* The `site_url` command
* Optional POST SSO for existing accounts, with a single-use HMAC token and local passwords as the fallback
* Caddy and Nginx + PHP-FPM request contracts, with Apache `.htaccess` parity
* In-app documentation for editors and theme developers
* Admin interface in English and Swedish

### Planned

* More admin languages, beyond English and Swedish
* Two-factor authentication (2FA) for admin login
* Newsletter form integration with external email providers

### Maybe

No separate backlog is tracked in the repository; open an issue to propose a change.

---

## Contributing

Feel free to open issues, submit pull requests, or create new components to enhance the CMS.

---

## License

Do what you want
