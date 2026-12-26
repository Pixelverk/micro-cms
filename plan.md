# Micro CMS — plan

The next round of work for the same CMS: procedural PHP over SQLite, no build
step, no composer, no framework and no plugins. This file is the **single plan of
record** for what is left to do. The previous programme is kept as history:
[`old-plan-2.md`](old-plan-2.md) holds the plan completed through Tracks D–J and
the rich-text, meta-field and field-width additions; [`old-plan.md`](old-plan.md)
holds phases 1–24 and the deferred multi-language design. The shipped features
are listed in `README.md`.

## Why this round

A review against the project's purpose — a great CMS for brochure websites and a
simpler WordPress alternative without unnecessary complexity — found the core
feature set complete and seven gaps that users still notice. This round closes
those gaps without adding a plugin system, a second theme, a build step or a
framework.

| # | Gap | Track |
| --- | --- | --- |
| 1 | Outgoing mail depends on PHP `mail()`; no SMTP settings, test email or failure handling. | K |
| 2 | Form types, fields and options are theme-only; an administrator cannot edit or add a form. | L |
| 3 | Rich text cannot insert a media-library image or pick an internal page link. | N |
| 4 | The media library has no crop, rotate, flip, focal point or caption. | O |
| 5 | Restore is manual and there are no scheduled backups. | P |
| 6 | Header/footer scripts load unconditionally; there is no consent choice. | Q |
| 7 | No form auto-reply, newsletter opt-in/unsubscribe, manual CMS update from a file or the public repo, or WordPress import. | R |

## Document map

| File | Role |
| --- | --- |
| `plan.md` | This file. The single plan of record for what is next. |
| `old-plan-2.md` | The previous plan, completed. History; do not extend it. |
| `old-plan.md` | The original programme (phases 1–24). History; do not extend it. |
| `README.md` | Product description, requirements and the shipped-feature list. |
| `AGENTS.md` | The constraints and conventions every phase must respect. |
| `USERS.md`, `THEME_DEVELOPERS.md`, `DEVELOPERS.md` | Audience guides; update the relevant one when a phase changes what they document. |

## Fixed constraints

These are not up for renegotiation inside a phase:

* Procedural PHP 8.0+, SQLite, one theme at `theme/`, Imagick; `zip` optional
  with a Phar fallback. Apache shared hosting stays supported; the fleet target
  is Caddy + PHP-FPM.
* No composer, framework, ORM, build step, bundler, CDN dependency or test
  framework. No new dependency for SMTP, the consent bar, image editing, CMS
  updates or a WordPress import; use PHP and the extensions the CMS already
  needs.
* One install per client site. No multisite, no theme switching, no plugin
  system.
* Developers own structure and design in `theme/`; editors own content.
* Install is hosted on cheap shared hosting and delivered by `git pull`, or
  provisioned by an external control-plane app from a prepared release. Both
  paths run `php tests/run.php`.
* The fleet path adds a headless installer with three profiles, a prepared
  release/upgrade, `site_url` cutover and optional POST SSO. It does not add a
  CMS API, multi-site, theme switching, a client role or write access to the
  app's database.
* These tracks add the storage, endpoints and admin pages they need. They do not
  create a general extension mechanism.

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
   * New public endpoints or admin pages follow the existing request contract;
     every admin POST is CSRF-checked and admin inline scripts carry the CSP
     nonce. Public pages keep their no-CSP contract.
3. **Admin UI and public theme may assume JavaScript.** Public navigation, menus
   and forms can use theme scripts to work.
4. No phase may introduce a new concept unless its Why says why.
5. **Confirm the decisions listed for a track before starting its first phase.**
   The recommended choice is marked where a track offers alternatives.

## Tracks and order

The letters **K, L, N, O, P, Q and R** are used for this round; **M** is not
reused because `old-plan-2.md` names its structure-refactor phases M1–M9.

| Track | Gap | Notes |
| --- | --- | --- |
| **K — Reliable email** | 1 | First: form work and newsletter opt-in depend on a working transport. |
| **L — Admin-managed forms** | 2 | Early: R1 and R2 build on form definitions. |
| **N — Rich-text media and links** | 3 | Independent; editor-facing. |
| **O — Media image editing** | 4 | Independent; media-facing. |
| **P — Backup restore and scheduled backups** | 5 | Independent; operational safety. |
| **Q — Consent-aware scripts** | 6 | Independent; public-page and cache work. |
| **R — Remaining expectations** | 7 | Last; R1–R2 depend on K and L, R3–R4 are independent and larger. |

The order is a recommendation: K and L come first because R depends on them. N,
O, P and Q can be reordered to match the site work already underway. R3 and R4
are the largest single phases in the round; confirm their scope before starting
either.

## Phase table

| Track | Phase | Change | Size |
| --- | --- | --- | --- |
| K | K1 | Mail settings, SMTP transport and a test email | M |
| K | K2 | Notification and password-reset reliability, retry and logs | M |
| L | L1 | Form definitions in the database and one form registry | M |
| L | L2 | Admin form editor, rendering from the registry, placement helper | L |
| L | L3 | Form portability, Health and docs | S |
| N | N1 | Insert a media-library image in rich text | M |
| N | N2 | Pick an internal content link in rich text | M |
| O | O1 | Non-destructive crop, rotate, flip and focal point | L |
| O | O2 | Localized captions and stock-theme display | M |
| P | P1 | Scheduled local backups with retention | M |
| P | P2 | Restore data from a backup, with a safety copy | L |
| Q | Q1 | Consent choice, gated scripts and cache variants | L |
| Q | Q2 | Consent preferences link, docs and Health | S |
| R | R1 | Per-form auto-reply | S |
| R | R2 | Newsletter subscribers, double opt-in and unsubscribe | L |
| R | R3 | Manual CMS updates from a file or GitHub | L |
| R | R4 | WordPress WXR import | L |

---

# Track K — Reliable email

**Status:** K1 and K2 shipped.

## Why

Contact-form notifications and password-reset links both call PHP's `mail()`
directly (`core/modules/forms/submit.php`, `core/modules/platform/auth.php`).
There is no SMTP setting, no test email, and no record of a failed notification.
On a host where `mail()` fails, the contact endpoint returns an error after it has
already stored the submission. A brochure site's contact form and password reset
are too important to depend on that silently.

## Definition of done

An administrator can configure outgoing mail in Settings, send a test message,
and see whether it worked. Every application email uses one transport. A stored
form submission is reported as successful even if its notification email could
not be sent, and the failure is visible and retryable in the form inbox. The
password-reset path logs a delivery failure without telling an anonymous visitor
anything.

## K1 — Mail settings, transport and test email

**Changes**

* Add `core/modules/platform/mail.php`, loaded by `bootstrap_core()`, with one
  send helper used by every mail caller. It supports the host's `mail()` and an
  SMTP transport. SMTP support is a small stream-socket client in this file:
  host, port, `none` / `starttls` / `tls` encryption, and AUTH LOGIN or PLAIN.
  No library, no composer package.
* Add a Settings → **Email** group: transport (`mail` or `smtp`), host, port,
  encryption, username, password, from address and from name. The password field
  is never echoed; leaving it blank keeps the saved password. Validate the
  addresses, port, encryption choice and that an SMTP configuration is complete.
  The `mail` transport stays the default so existing sites do not change.
* Default the from address to `contact_email`, then to a no-reply address at the
  site's host; default the from name to the site title. Reject CR/LF in every
  header value. A submitter's address is `Reply-To`, never an unverified `From`.
* Add a **Send test email** action on the Settings page: a CSRF-checked,
  `settings.manage` POST that uses the saved configuration and shows success or
  the helper's failure message. It sends to a field defaulting to the signed-in
  administrator's address.
* Add a small Health line reporting whether the mail transport is ready, without
  ever exposing a password. Update both language files.
* Document the settings in `USERS.md`, the transport in `DEVELOPERS.md`, and the
  host relay / SMTP choices in `AGENTS.md` where runtime configuration is
  described.

**Verify**

* New `tests/mail.test.php`: defaults and validation; password-blank keeps the
  saved value; header values cannot inject lines; the SMTP dialogue is exercised
  against a loopback test server in a child process (the same pattern the HTTP
  tests use), including a rejected login; a missing configuration reports a
  useful failure rather than throwing a fatal error.
* `php tests/run.php`; manual: save a real SMTP configuration, use **Send test
  email**, and request a password reset. Confirm the message arrives with the
  site's from address and a working Reply-To.

**Decisions (confirmed)**

* Mail settings live in Settings, where a site administrator can change them,
  rather than in `config.php`. The password is stored in the settings table and
  therefore travels in a database backup; document that backups are sensitive.
  Recommended: Settings.
* `mail()` remains available as the default transport. Recommended: yes.

## K2 — Notification and password-reset reliability

**Changes**

* In `core/modules/forms/submit.php`, store the submission first and attempt the
  notification afterwards. Record the outcome on the submission (for example
  `notification_sent_at` and `notification_error`; add both columns to
  `setup.php` and an idempotent migration). If the submission was stored, the
  response is success even when the email failed; if a form is configured not to
  store submissions, a failed notification is still an error.
* Show the notification state in the form inbox and add a **Resend notification**
  action for a failed or missing notification. The resend rebuilds the message
  from the current form definition and uses the same transport. It is a
  CSRF-checked POST with the forms capability.
* Use the send helper in the password-reset path. A failure is logged, not
  shown to the requester, and never changes the generic "check your email"
  response.
* Encode non-ASCII subjects correctly and keep the existing plain-text message
  format. Add both language files for the inbox labels and retry feedback.

**Verify**

* Extend `tests/forms.test.php` / `tests/forms-http.test.php`: a submission is
  stored and returns success when the transport fails; the failure is recorded;
  resend marks it sent; a transport that works records success; a form with
  `store_submission` false still returns an error on failure. Extend the auth
  tests so a failing reset mail produces the same visitor-facing response and a
  log entry.
* `php tests/run.php`; browser: submit the contact form with SMTP deliberately
  misconfigured, see the stored row marked failed, fix the setting, resend it.

## Non-goals

* No HTML email templates, no bulk/newsletter sending (R2), no third-party mail
  provider API, no bounce processing, no background queue or cron, no mail
  analytics.
* No new dependency; no change to the form's public validation.

---

# Track L — Admin-managed forms

**Status:** L1, L2 and L3 shipped.

## Why

Every form type, field, option and validation rule used to be declared in
`theme/theme.php` (`form_types`), and Settings exposes only the contact address.
A site owner cannot add a field to the contact form, change a label or option, or
create a second form without a developer. That is the one part of "developers own
structure" that editors will ask to change regularly.

## The model

**The database is the source of truth.** Every runtime form is a row in a new
`form_definitions` table. Fresh installs copy the theme's `form_types` into it as
the starting set; after that the theme array is not read. The admin owns labels,
fields, notification recipients and the store-submission flag. There is no
runtime theme fallback and no override/reset layer.

**The field shape does not change.** A stored form keeps the same `fields` shape
the theme uses today: field name, `type` (`text`, `textarea`, `email`, `tel`,
`url`, `number`, `select`, `radio`, `checkbox`), `label`, `help`, `required`,
`max`, `options`. Validation and submission storage continue to use that shape.

**Where a form can be placed.** The shipped theme's form selectors call a
registry helper instead of hard-coded option arrays. The theme still decides
where a form appears; creating a form in the admin does not create a page
section. Theme developers can opt in by using the helper; a theme that still
hardcodes its options will not offer admin-created forms in its components until
it adopts the helper.

## L1 — Form definitions and one registry

**Changes**

* Add `form_definitions` to `setup.php` and an idempotent migration: slug
  (primary key), label, fields JSON, optional notification addresses, store
  submission flag and timestamps. Validate slugs, field names, field types,
  option maps and reserved field names (`company`, `form_type`, `page_id`,
  `redirect_url` and the token fields).
* On a fresh install, seed the table from `theme/theme.php`'s `form_types` and
  validate each seed definition. That array is the starting set only; nothing
  reads it at runtime.
* Add the registry in `core/modules/forms/`: all definitions, one lookup by
  slug, a helper for theme-schema select options and a validation function that
  returns problems. Replace every runtime read of `theme_config()['form_types']`
  with the registry: submit, token, submissions/inbox/export, messages,
  dashboard, sidebar and the theme form partial. Health validates the saved
  definitions rather than the theme seed.
* A form can turn email notifications off; when enabled, a stored recipient
  list overrides the site's `contact_email` and a blank list falls back to it.
* Verify: a fresh install has the seeded forms; a definition edited in the table
  is what the form renders, validates and exports; a form token for an unknown
  slug is refused; validation catches malformed definitions; existing form tests
  and `php tests/run.php` pass.

## L2 — Admin form editor and public rendering

**Changes**

* Add the **Manage forms** admin page set under `admin/forms/` (list, edit,
  save, delete) and a link in the Forms navigation group. Add a
  `forms.manage` capability granted to administrators and editors, with the page
  capability, sidebar entry, navigation state, `$pageHelp`, both language files
  and any CSS classes the design-system test requires. Authors keep no form
  management.
* The editor lists every saved form, lets the admin create a form, edit its
  label, fields, required flags, help text, options and order, notification
  addresses and whether submissions are stored. A slug is fixed after its first
  save so existing submissions and references do not break. Deleting a form keeps
  its submissions (the inbox shows the stored form type as the label).
* Use the existing reorder/field-row patterns; no new form-building library. A
  form save is a public-content change and must call `invalidate_cache()` because
  the rendered form fields are cached. A new form model is not added beyond
  the registry and table from L1.
* Update the shipped theme's form selectors to use the form-type options helper
  so custom forms appear in the editor's Form Type select. The theme still owns
  the markup, variant, success/error wording and placement.
* Verify: admin HTTP tests for create, edit, delete and permission denial; a
  custom form submitted through `/form-submit` validates and stores; the public
  form renders the admin-edited fields; cached pages refresh after a form save;
  browser: create a form, add it to a page through the shipped `contact-section`,
  submit it, see the inbox row.

## L3 — Portability and docs

**Changes**

* Content package export/import carries form definitions. The planner validates
  slugs, field types, field names and reserved names; removing a form during a
  replace follows the same keep-submissions rule as the admin delete.
* Update `USERS.md` (editing forms, roles, deleting, what stays in the
  theme), `THEME_DEVELOPERS.md` and the in-app theme guide (`form_types` is only
  the fresh-install seed; use the form options helper to offer admin-created
  forms), and `DEVELOPERS.md` (the table and registry). Add both language
  strings.

**Verify:** package round-trip/planner tests; `tests/design.test.php` language
keys and page-help requirements; `php tests/run.php`; browser import preview and
an imported custom form.

## Non-goals

* No drag-in-page form builder, no conditional logic, no payment or file-upload
  fields, no form-specific layout editor, no new field type without a concrete
  need.
* The theme still owns where a form appears and its visual variant.

## Decisions (confirmed)

* The database is the only runtime form source. Theme `form_types` is seed input
  for a fresh install only; there is no runtime fallback, override or reset.
* Editors (the site owner in the fleet) and administrators may manage forms.
  Authors keep no form management.
* A form with no explicit notification recipients falls back to the site's
  `contact_email`.

---

# Track N — Rich-text media and links

**Status:** N1 and N2 shipped.

## Why

The rich-text toolbar supports headings, emphasis, links and lists. A blog or
portfolio body cannot insert an image from the media library, and linking to an
existing page means manually typing its URL. Both are basic expectations for a
content author, while page sections already offer a media picker.

## N1 — Insert a media-library image

**Changes**

* Keep Quill, but give it an explicit toolbar that preserves the current buttons
  and adds a media image action. The action opens the existing image picker
  style dialog rather than Quill's file upload; no base64 uploads and no second
  image library.
* Expose the current locale's media alt text and public URL alongside the media
  list the editor already receives. On selection, insert an `<img>` at the caret
  with the media's public URL, alt text and image dimensions. The URL must be
  produced by the server (so a subfolder install works), not hard-coded as
  `/media/`.
* The chosen image is inserted at the caret and remains editable through the
  normal rich-text toolbar. Media usage already scans rich-text values for media
  paths; verify it counts an inserted image and that the broken-link/media scans
  behave. The body shape and the front end's raw-HTML rendering do not change.
* The image picker dialog follows the admin CSP rules: nonced inline script,
  no inline event handlers; no new dependency.

**Verify**

* Editor and HTTP tests: the editor page exposes the public media URL/alt data
  and a nonced script; saved rich text containing the inserted image renders;
  media usage reports the image as used. Manual browser: insert, move the caret,
  search the picker, save, preview and reload; the image uses the subfolder URL
  when configured.

## N2 — Pick an internal content link

**Changes**

* Add a **Link to content** action in the rich-text toolbar (leave the existing
  manual link tool in place for external URLs). It opens a dialog listing content
  the signed-in editor can reach: type, title, path and search. Selecting an item
  inserts a link at the caret.
* Build the inserted URL with the CMS URL helper for the editor's current
  locale, so a translation links to the matching locale URL and a fallback link
  still works. The dialog uses a small authenticated, read-only search endpoint
  or equivalent server data; it creates no write path and exposes nothing to an
  anonymous visitor.
* The broken-link scan already reads `<a href>` inside rich text; verify the
  inserted URL resolves and is reported when the target is removed. No stored
  content-id format is introduced.
* Keep links as ordinary HTML links; no block format, embed or new link storage.

**Verify**

* Content/link tests: an inserted locale content URL resolves, a moved target is
  reported by the broken-link scan, and a crafted external URL is still allowed
  only by the normal link tool. Manual browser: search and insert a page and a
  translated page, save, reload and follow the published link.

## Non-goals

* No block editor, no inline layouts, no image captions inside rich text (O2
  covers media captions), no new rich-text formatting buttons, no resizing or
  drag handles, no new editor library.
* No second rendering pipeline: rich text stays raw HTML rendered as it is.

## Decisions to confirm

* Media inserted into rich text uses a media-library image URL rather than a
  stored media id. Recommended: yes; keeps the body valid HTML and does not add a
  new rich-text field shape.
* Internal links are plain URLs resolved at insertion time, not live
  content-id references. Recommended: yes, matching menu/content-URL behavior.

---

# Track O — Media image editing

**Status:** O1 and O2 shipped.

## Why

The media library uploads, replaces, resizes and converts images, and stores
localized alt text and descriptions, but an editor cannot crop, rotate, flip or
set a focal point, and a media item has no caption. Brochure sites are
photo-heavy; preparing every crop before upload is an avoidable chore.

## O1 — Non-destructive crop, rotate, flip and focal point

**Changes**

* Keep an untouched source for each image separate from its generated variants.
  Add transform metadata to the media row (crop rectangle, rotation, flip, focal
  point) and regenerate the existing width/format variants and LQIP from the
  source plus the transform. The existing upload and replace path shares the
  generation helper; replacing the file resets the image transforms.
* Add the edit controls to the media inspector: rotate left/right, flip
  horizontal/vertical, a crop rectangle with the original ratio plus a few common
  ratios, and a draggable focal point. Use plain JavaScript and the existing
  dialog conventions; no image-editing dependency.
* Saving an edit updates `formats_json`/`sizes_json`, removes obsolete generated
  files, preserves alt/description content and clears the page cache. Existing
  media without a source still gets a usable source from its current largest
  file; do not break existing rows.
* Non-image uploads keep their current behavior; the controls are image-only.
  SVG remains opt-in and is not rasterized for editing.

**Verify**

* Tests with Imagick (a required extension): crop dimensions and rotation/flip
  output, regenerated variants and LQIP, original preserved, replacement resets
  transforms, generated stale files removed, cache invalidated. Manual browser:
  crop an image, check the page and all format variants, rotate, flip, undo by
  re-cropping, replace the image.

## O2 — Localized captions

**Changes**

* Add a caption to media, with per-locale overrides in the same translation table
  as alt text and description, falling back to the shared caption independently.
  The media inspector gains caption fields for the enabled site locales.
* Add a documented helper for the resolved caption and show it in the stock
  gallery/portfolio image output where a figure is already rendered. Do not
  force captions into every `render_image()` call or change existing layouts that
  do not display them.
* Deleting media continues to delete its translations; the media library search
  includes caption text. Both language files and the theme docs are updated.

**Verify**

* Media tests for caption fallback, locale resolution, save, delete and search;
  browser: set a caption in two locales and see the correct one in the stock
  layout. `php tests/run.php`.

## Non-goals

* No layer editor, filters, retouching, face detection or background removal, no
  freeform canvas, no new image library. No automatic cropping for every layout;
  the editor chooses a transform and the theme chooses the rendered sizes.
* No local editing of non-image media.

## Decisions to confirm

* Edits are non-destructive and regenerate the existing variants; the original
  upload is kept. Recommended: yes.
* Captions are localized like alt text and shown only where the theme opts in.
  Recommended: yes.

---

# Track P — Backup restore and scheduled backups

**Status:** P1 and P2 shipped.

## Why

A full backup is available as a download, but restoring means unzipping it by
hand, and nothing backs a site up on a schedule. Operators can handle a code
rollback, but a content mistake or a lost database needs a quick, safe restore.

## P1 — Scheduled local backups with retention

**Changes**

* Add a Settings → **Backups** group: schedule (`off`, `daily`, `weekly`) and
  how many local backups to keep. The schedule is request-triggered with a
  marker file, like scheduled publishing and analytics ingest; there is no cron
  requirement, and documentation says a busy or dormant site determines when a
  due backup runs.
* Reuse the existing whole-site backup builder, but let it write a timestamped
  file under `storage/backups/` as well as the current download path. Only the
  newest configured number of backups are kept when a new one is created. The
  directory is under `storage/` and stays blocked by the request contract.
* Utilities lists local backups with size and date, offering download and delete
  through capability-gated POSTs. Validation uses basenames only; never accept a
  path from a request. Health reports the last backup attempt and free disk space.
* Backups include the database snapshot, media, code and the scrubbed config
  exactly as the existing backup does; no new archive format.

**Verify**

* Backup tests: due/not due, the generated filename, retention pruning, off
  state, delete/download permission and path handling. Tests use a deterministic
  clock argument rather than waiting. Manual: set daily, run the due check, see
  one backup, download and delete it; check disk-space reporting.

## P2 — Restore data from a backup

**Changes**

* Add an admin **Restore data** flow on Utilities: choose a local backup or
  upload a backup archive. It restores the **data** only — `storage/data.sqlite`,
  `storage/media/`, `storage/sitemap.xml` and the migration marker — and never
  replaces code, `theme/`, `config.php`, `.htaccess` or `bin/`. Restoring code
  and config remains a deployment/manual operation.
* Validate the archive before changing anything: allowed paths only, no absolute
  paths or `..`, no symlinks, a readable database entry, and no unsupported
  entries treated as executable. Reject malformed archives with a clear error
  and no partial change.
* Before replacing anything, build a full safety backup and keep it in the
  local backup list. Restore into temporary paths, then swap the database and
  media into place; remove the WAL/SHM before the database swap. Enable a lock
  so a second restore cannot run concurrently; a failure restores the safety
  copy. Clear the page cache and session files afterwards, and sign the current
  administrator out because the user table may have changed.
* The confirmation screen states what is replaced and what is kept. Restored
  databases with an older migration marker run the normal migrations on the
  next request.

**Verify**

* Tests in a temp storage/config: create data, back it up, change it, restore
  it; assert data and media return, code/config/theme paths are untouched, the
  safety backup exists, cache is cleared, sessions are cleared, malformed and
  traversal archives are refused, and a second restore is refused while locked.
  Manual browser: restore a backup from Utilities, confirm the sign-out and
  the restored page.

## Non-goals

* No in-admin restore of code, theme or config; no offsite/cloud storage
  adapter, no scheduled upload to a remote service, no per-item or point-in-time
  restore. Those remain hosting/operator responsibilities.
* No change to the existing full backup format or manual restore steps.

## Decisions to confirm

* In-admin restore is data-only; code/theme/config stay with the deployment
  path. Recommended: yes; this is the safe option.
* Scheduled backups are local with retention; offsite copies are the operator's
  download responsibility. Recommended: yes for this round.

---

# Track Q — Consent-aware scripts

**Status:** Q1 and Q2 shipped.

## Why

The two custom-code fields are inserted into every public page without a
choice. The core's own analytics stores no IPs and sets no cookies, so it needs
no consent, but an administrator who pastes a third-party analytics or marketing
snippet gives visitors no way to accept or decline it. For a Swedish/EU brochure
site that is a routine requirement.

## The model

**Two places for code.** The existing header/footer script fields stay
unconditional (essential code). Two new fields hold code that loads only after
the visitor accepts. The help text must say plainly that third-party tracking
belongs in the consent-gated fields, not the unconditional ones.

**One optional choice, not a category manager.** The first version offers
**Accept** and **Decline** for all consent-gated code, not separate analytics
and marketing categories. That covers the common brochure-site snippet, fits
"without unnecessary complexity", and can be extended to categories only if a
real requirement appears.

**The server decides what to render.** The visitor's choice is a first-party
cookie. The page is rendered with the optional snippets only when that cookie
says accepted. No optional snippet is ever present in the HTML before consent.

## Q1 — Consent choice, gated scripts and cache variants

**Changes**

* Add the two consent-gated header/footer script settings and a Settings group
  for the consent bar: an enable/disable setting (default: active only when a
  gated field is non-empty), the policy-link URL and the banner wording next to
  the gated script inputs. The wording covers the message, the accept/decline
  labels and the policy link label, and is shared by all site languages. The
  existing header/footer fields and their behavior do not change. The new
  fields are labelled in both language files with help explaining the split.
* Add a first-party consent cookie with `accepted`/`declined` values, a
  one-year lifetime, `SameSite=Lax`, `Secure` on HTTPS and `Path=/`; it is
  readable by the public script so the bar can show only when needed. No
  third-party script is emitted before acceptance.
* Render a small consent bar on public pages when gated scripts are configured:
  the shipped theme gets a partial and a minimal core fallback covers themes
  without one. The message, button labels and policy link come from Settings.
  Accept sets the cookie and reloads so the server can emit the gated snippets;
  Decline sets the cookie and reloads so the bar is suppressed. This is the one
  reload a choice requires. Public pages already assume JavaScript.
* `inject_site_scripts()` checks the accepted state and inserts the gated
  snippets after the unconditional ones.
* **Cache:** the page cache gains a consent variant when gated scripts are
  configured (at most the default/unaccepted and accepted variants). Cache
  lookup, write, the firebreak and every invalidation path must use the same
  variant; invalidation removes both. With consent disabled or no gated scripts,
  the cache key and behavior are unchanged.
* Tests cover both cache variants, a cookie-less page has no gated snippet, an
  accepted page does, a declined page does not, invalidation clears both, and
  the admin/preview pages are unaffected.

## Q2 — Preferences link, docs and Health

**Changes**

* Add a **Cookie settings** link/button (theme helper/partial; shipped theme
  footer) that reopens the bar so a visitor can change their choice. Changing it
  updates the cookie and reloads; no account is involved. Its label is a
  Settings value alongside the other consent wording.
* Add the theme CSS for the consent bar and theme docs for the partial and the
  policy link. The banner wording is in Settings. Add the consent and privacy
  settings to `USERS.md`; the admin guide describes what belongs in each script
  field.
* Health reports whether consent gating is active and warns that the
  unconditional fields are still emitted before consent.
* Verify: consent tests for the preferences link, its label, the theme
  partial/fallback and Health; manual browser check of first visit, accept,
  refresh, decline, reopen, withdraw, and the no-gated-scripts case;
  `php tests/run.php`.

## Non-goals

* No consent categories, granular per-vendor controls, consent logging, iframe
  placeholders, age verification or a full GDPR suite. No server-side
  Accept-Language or consent-data analytics.
* No change to the unconditional header/footer fields or the public no-CSP
  contract. No third-party consent-service script.

## Decisions to confirm

* One Accept/Decline choice for all gated snippets. Recommended: yes for this
  round; categories remain a future extension.
* The consent bar is active when a gated field is non-empty, with an explicit
  disable setting if an operator wants to hide it. Recommended: active based on
  content, with a visible setting to turn it off.
* Banner wording and labels are shared site settings in the Consent group next
  to the gated script inputs. Per-language wording remains a future extension.

---

# Track R — Remaining expectations

**Status:** R1 shipped; R2–R4 planned.

## Why

The review also found lower-priority expectations: a contact form that never
confirms receipt, a newsletter form that stores addresses without opt-in or
unsubscribe, no manual in-admin update path for self-hosted installs from a
file or the public repository, and no way to bring a WordPress site's content
across. These are the questions a migrating WordPress user asks first. R3 and
R4 are larger than the rest of the round; confirm each scope before starting
it.

## R1 — Per-form auto-reply

**Changes**

* Add auto-reply fields to a form definition: enabled, subject and body. The
  admin form editor from L2 edits them; absent fields default to off.
* After a valid submission is stored, send the auto-reply to the first field of
  type `email` if it has a value. Use the K transport, the site's from address
  and a Reply-To at the notification address. Do not auto-reply when the
  submission is rejected or spam; record a failed auto-reply the same way K2
  records a failed notification.
* Verify: form tests for enabled/disabled, no email field, invalid address,
  failed transport and successful send; browser with the local log transport.

## R2 — Newsletter subscribers, double opt-in and unsubscribe

**Changes**

* Mark a form definition as a newsletter form (the shipped newsletter form
  opts in). A submission to that form becomes a subscriber in a new
  `subscribers` table: email, status (`pending`, `confirmed`, `unsubscribed`),
  source form, locale and timestamps. Re-submitting an existing address updates
  the pending record rather than duplicating it.
* Send a confirmation email with a single-use, expiring token. Add public
  confirmation and unsubscribe endpoints under the existing request contract
  (reserved paths, no cache, no session); they use the subscriber's stored
  locale for the theme-language message. Confirming sets the status; an
  unsubscribe link in the confirmation email and any later mail removes the
  address. Double opt-in means pending addresses are not exported as confirmed.
* Add a Forms → **Subscribers** admin page: list/filter by status, delete and
  export CSV. This is a subscriber list, not a campaign sender: no compose,
  send, open-rate or mailing-provider integration. Export is the handoff to an
  external sender. Confirm that scope before starting.
* Verify: double opt-in, duplicate submissions, expired/replayed token,
  unsubscribe, re-subscribe, locale messages, admin permission, CSV export,
  and cache/route behavior. Manual browser flow with the log transport.

## R3 — Manual CMS updates

**Changes**

* Add an administrator-only System → **Updates** page showing the installed
  `VERSION` and two explicit sources: a release file or the public GitHub
  repository. Every check, download and install is an explicit CSRF-checked
  POST. Nothing checks GitHub, downloads a release or installs anything on page
  load, on a schedule or without an administrator's confirmation. Fleet
  installs keep the control-plane release path; this page is for self-hosted
  sites.
* File source: upload a release zip or choose one already in the import stash.
  Accept a prepared release (a zip of the runtime template from
  `deploy/build-release.sh`) or a tagged repository archive. GitHub source: on
  an explicit **Check GitHub** action, list the public repository's version
  tags and download the selected tag's source archive. Do not track the default
  branch or arbitrary commits; no GitHub token is used. The release process
  must publish a version tag for each release. If the host has no working
  HTTPS client, say so and keep file updates available. Accept the release at
  the archive root or under one top-level GitHub-style folder, stripped before
  validation.
* Only the release-owned runtime paths are replaced: `index.php`, `core/`,
  `admin/`, `bin/`, `config.example.php`, `VERSION`, `.htaccess` and
  `deploy/caddy/` when present. Directories are replaced as a set so files
  removed upstream do not linger. `config.php`, `storage/`, `theme/` and
  unrelated root files are kept. Repository-only extras (tests, docs, `.github`
  and the like) are never written. The confirmation names the source, installed
  and target `VERSION`, and exactly what is replaced and kept.
* Validate before any live write: expected runtime paths and a valid `VERSION`,
  allowed paths only, no absolute paths, `..`, symlinks or duplicate entries.
  Use the existing zip/Phar support and extract to a temporary workspace.
  Download, upload or validation failures delete the workspace and leave the
  live site untouched.
* Build a full safety backup in Local backups and take an update lock shared
  with the restore flow, so an update and a data restore cannot overlap. After
  validation and backup, briefly put the site into maintenance mode for the
  swap and restore its previous state after success or rollback, so new public
  requests do not enter while the swap is in progress. Move the current runtime
  files to a temporary old directory and the validated new files into place.
  Any swap failure restores the old runtime; if rollback itself fails, stop,
  keep the backup and old files, and show manual recovery steps. On success,
  clear the HTML cache and record the old and new `VERSION` in the activity log.
* Do not replace the database, run migrations during the update or execute a
  shell command from the request. Tell the operator to reload Caddy or
  PHP-FPM when needed and leave migrations to the normal next request or
  Utilities. The guarantee is that the update operation fails safely; a release
  that installs but is functionally broken is recovered from the safety backup
  or the deploy path.

**Verify**

* Update fixture tests for both source types and the GitHub tag resolver: valid
  update, missing/invalid `VERSION`, traversal, symlinks, duplicates, repository
  extras ignored, preserve rules, safety backup, lock, rollback after an
  injected move failure, no live write after download or validation failure,
  maintenance state restored, cache cleared, and no GitHub request on page
  load. Manual update of a temp site from a file and from a GitHub tag, plus a
  failed-update check. `tests/release.test.php` stays the owner of the
  build/upgrade manifest checks.

## R4 — WordPress WXR import

**Changes**

* Add a Utilities → **Import WordPress** flow that reads a WXR export file,
  previews what will be imported, and imports on confirmation. Use PHP's XML
  support, not a new dependency; an unavailable XML extension disables the flow
  with a Health message.
* Import pages as pages with one rich-text section, posts as `blog_post`
  items, categories and tags as terms, and the WordPress status/date/slug
  fields into the CMS equivalents. Map authors to existing CMS users by email
  or username, falling back to the importing administrator and preserving the
  display name where the content model supports it. Record redirects from
  WordPress permalink paths to the new CMS paths when the old path is known.
* First scope is content and taxonomies. Media attachments referenced by URL,
  featured images, menus and shortcode/Gutenberg block conversion are reported
  in the preview as not imported; a follow-up phase downloads attachments safely
  and rewrites references. Comments, WordPress users/passwords, plugins, theme,
  widgets and revisions are not imported. Ignore custom post types unless a
  later decision names one.
* Verify: a fixture WXR with pages, posts, categories, tags, drafts, duplicate
  slugs and authors; preview makes no writes; confirm imports once; an invalid
  file changes nothing; redirects resolve; permission and CSRF checks; manual
  import through the local server.

## Non-goals

* No built-in newsletter campaign sender or provider-specific integration.
* No full WordPress feature parity: no shortcodes, Gutenberg block fidelity,
  comments, plugins, wp-json, users/passwords or theme/widget restoration.
* No automatic update checks, background downloads, scheduled installs or
  update notifications. GitHub is contacted only by an explicit administrator
  action, and no shell command runs from the request. No private-repository
  authentication, GitHub tokens, arbitrary remote archive URLs or updates from
  an untagged branch. No release signing or trust store in this round;
  provenance is the supplied file or the public repository.

## Decisions to confirm

* R2 is a subscriber list with double opt-in, unsubscribe and CSV export, not a
  campaign sender. Recommended: yes.
* R3 ships a manual System → Updates page for self-hosted sites while the fleet
  control plane remains the path for fleet installs. Recommended: yes, with the
  safety rules above; if it is not wanted, skip R3 and keep the documented
  deploy path.
* The GitHub source uses version tags from the public repository, not the
  default branch. Recommended: yes; file uploads cover untagged builds, and the
  release process publishes a tag per version.
* The apply step briefly switches maintenance mode on for the swap and restores
  the previous state afterward. Recommended: yes; tag checks and downloads
  never change maintenance mode. The updater replaces only release-owned runtime
  paths and leaves unrelated root files in place.
* R4 starts with content/taxonomy import and reports media/menus as not imported.
  Recommended: yes, followed by a media/menu phase if sites need it.

---

# Carried backlog

These are unscheduled and carry over from `old-plan-2.md`. Confirm an item before
starting it.

* **Theme developer guide outside the app** — publish the in-app guide as a
  standalone document for theme authors.
* **More admin languages** — a language file plus its strings; no mechanism work.
* **Media library cost at scale** — `media_usage_map()` makes one pass per
  library page and the tabs scan whole columns. Fine today; revisit if a library
  reaches tens of thousands of files.
* **One-time reindex on upgrade** — an install upgraded past old phase 20 needs
  Utilities → Rebuild search index before author names are searchable. A
  marker-guarded reindex would remove that manual step.

# Considered and not planned

* **Plugin/theme marketplace, multisite, theme switching** — the product is one
  install, one theme; the theme's demo content and the integrity check cover the
  developer need.
* **REST/JSON API, headless, GraphQL, SDKs, general-purpose CLI** — a whole
  public surface to secure and version; static export covers simple static
  hosting. The fleet path adds only the narrow provisioning/cutover commands.
* **E-commerce, membership, comments, front-end accounts** — a different
  product.
* **External CAPTCHA** — honeypot, signed token and per-IP rate limit are the
  dependency-free answer.
* **Scheduled expiry / auto-unpublish** — scheduling publishes; taking content
  down is a deliberate status change, not a timer.
* **2FA and per-resource ACLs** — effort out of proportion to the threat model
  of a small brochure site; the existing roles and audit log are the bar. Track
  Q is a minimal consent gate, not a general GDPR suite.
* **S3/CDN/file-storage adapters and offsite backup destinations** — hosting
  choices, not CMS features. Track P adds local scheduled backups and retention;
  the operator still takes a copy off the host.
* **Publish webhooks and outbound integrations** — nothing should call out when
  content is published; the static export stays a command the operator runs.
* **RSS/Atom feeds** — a blog-era distribution channel with no audience for a
  brochure site, and the sitemap already covers crawler discovery.
* **Marketing/CRM integrations, maps, oEmbed, mega menus, admin-defined content
  types or taxonomies** — raw header/footer scripts are the integration point;
  themes still declare content types and taxonomies.
* **Full code/theme restore from inside the admin** — the control plane or
  `bin/upgrade.sh` owns code and theme upgrades; Track P restores data only.
* **Newsletter campaign sending, provider-specific mailing integrations** — R2
  is a compliant subscriber list and export; a campaign sender is a different
  product.
* **Rich-text extras beyond media and internal links** — blockquote/table/HR
  buttons, new-tab links, embeds and a section-style block editor remain out of
  scope; Track N adds only the two obvious insert actions.
* **Full WordPress fidelity** — R4 imports content and taxonomies first; it
  does not reproduce shortcodes, blocks, plugins or WordPress themes.

# Open decisions

The per-track decisions are recorded where each track is described. They must be
confirmed before that track starts; the recommended choices are marked in each
list. No track is started speculatively.

# Notes

* `old-plan.md` and `old-plan-2.md` are history. They record how the shipped
  features were built and why; do not add new phases to either.
* Query-driven views and the page cache: the cache key is the path, so every
  cache decision point must know about query parameters (`index.php` firebreak,
  `checkCache()`, the write path). Track Q adds a consent variant to that key;
  it must be handled at every one of those points, and invalidation must clear
  all variants.
* One kind of content image, one owner: media are editor uploads in the `media`
  table, addressed by id (or by an absolute URL somewhere else).
  `render_image()` and `resolve_image_value()` accept those two and nothing else;
  a value that is neither renders the CMS placeholder box. Track N puts media
  URLs into rich-text HTML, so media usage scanning must continue to find them by
  path; Track O keeps the source image separate from generated variants.
* Scheduled publishing is request-triggered (at most once a minute via
  `storage/.publish-check`); there is no cron. Scheduled backups (Track P) use
  the same request-triggered pattern, and the docs say so.
* `theme/theme.php` decides the component palette per content type;
  `core/bootstrap/setup.php` is the schema source of truth for fresh installs.
* Two permission traps have already cost debugging time: a new web-root file
  created `600` (blank 500) and a `storage/` directory the web user cannot write
  ("readonly database"). Admin → Health reports the second; the `find` command in
  the phase rules catches the first.
* Keep conditional state and feedback CSS (error/success colours, `.status-*`,
  empty states, `.field-error`, `.notice*`, `.off-screen`); a static grep finding
  no uses is not evidence they are dead.
