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
* [`plan.md`](plan.md) – the plan of record: what is next, and what shipped.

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

---

## Features & Roadmap

### Implemented

* Content CRUD for pages, blog posts and portfolio items
* Taxonomies (Categories and Tags by default, more declared by the theme), with archive layouts
* Nested pages
* Component editor: drag to reorder, nest, duplicate, clone
* Section components for assembled pages, rich text for written content
* User CRUD with three roles (administrator, editor, author) and capability checks
* Login/logout, password reset by emailed link, login throttling, CSRF protection on every admin POST
* Menu CRUD with drag-and-drop items
* Media manager: resized variants, WebP with JPEG/PNG fallback, LQIP placeholders, alt text
* Theme image rendering (`render_image()`): media ids become responsive `<picture>` elements, while theme filenames and URLs stay plain images
* Featured image and ordered gallery fields on the content types that render them, plus a media picker for the social image
* Site settings (homepage, per-type URL prefixes, timezone, date format, site description, logo, favicon, custom CSS, image quality, admin language)
* Header and footer script fields and custom CSS (raw, administrators only)
* Maintenance mode: a 503 for visitors while the admin keeps working
* Draft, scheduled, published and archived statuses
* Token-based preview of unpublished content
* Content version history with restore
* Editor autosave every minute, with an unsaved-changes warning
* Pre-publish checklist: required component fields block, accessibility and SEO gaps warn
* Security headers on every response (nosniff, frame policy, referrer policy, HSTS)
* Trash: deleting keeps content recoverable, with restore and permanent delete
* Activity log (audit trail) with configurable retention
* Built-in analytics: page views, unique visitors, top pages and referrers, cache-hit ratio (no IPs stored)
* Front-end search over titles and body text
* SEO metadata: description, canonical, Open Graph, Twitter, JSON-LD
* XML sitemap generator
* HTML page cache, minified in production
* Contact and newsletter forms with typed validation, select/radio fields, several notification addresses and a searchable submissions inbox
* Bulk actions on the content list
* Utilities page: clear or warm the cache, reset analytics, regenerate sitemap, publish due content, run migrations
* Static-site export: download the cached pages, theme assets and media as a zip
* Full backup download: the whole site — code, database, media library and sitemap — as a zip, for moving it to another server
* In-app documentation for editors and theme developers
* Admin interface in English and Swedish

### Planned

The plan of record is [`plan.md`](plan.md). The programme that built the CMS — including the deferred multi-language design — is kept as [`old-plan.md`](old-plan.md).

### Maybe

Unscheduled ideas are listed under Backlog in [`plan.md`](plan.md).

---

## Contributing

Feel free to open issues, submit pull requests, or create new components to enhance the CMS.

---

## License

Do what you want