# User guide

For the people who run the site: editors, authors and administrators. It covers
signing in, writing and publishing content, media, menus, forms, taxonomies,
settings, updates, going live, moving the site and the utilities — the same
material as the in-app **Editor guide** (`/admin/docs`), with the operator
pages added. For building a theme, see `THEME_DEVELOPERS.md`.

---

## 1. Signing in

Open `/admin/`. An administrator creates your account under **Users** and tells
you the username and password; change the password from your account menu the
first time.

A production setup, a standard CLI install and promotion all create two
accounts: the **editor** account (role editor, for the site owner) and the
**administrator** account (role administrator, for the operator). The setup
page, installer or promotion result reports their generated passwords once;
change them when the site is handed over. A local development setup (the
browser wizard's Local development option or `--demo`) instead ships the three
demo users `admin`/`admin`, `editor`/`editor` and `author`/`author`; never keep
those on a public site.

If the site offers SSO, use the provider's sign-in link. It signs you into your
**existing** CMS account, and your CMS role stays what it is — the provider
cannot make an author an administrator. Your CMS password still works as the
fallback if the provider is unavailable or the link has expired. An SSO failure
never creates a session; use the normal login or ask the operator.

* Forgot your password? **Forgot password** emails a one-time reset link. The
  link expires, works once, and a limited number of requests per address is
  allowed.
* Repeated failed logins lock the account for a short while, so guessing is
  slow.

### Roles at a glance

| Role | Can do |
| --- | --- |
| **Administrator** | Everything: content, media, taxonomies, menus, forms, users, settings, activity. Created by production setup, the standard CLI install and promotion. |
| **Editor** | All content including publishing and deletion, plus media, taxonomies, menus, form management and the forms inbox. Created by production setup, the standard CLI install and promotion. |
| **Author** | Their own content: write, save drafts and preview. Cannot publish, delete, or manage media. Part of the local demo profile. |

The last remaining administrator cannot be demoted or deleted. An SSO login
does not change any of this: the CMS account's stored role is used unchanged.

---

## 2. Getting around

The sidebar is the map of the admin: **Welcome**, **Content**, **Collections**
(your taxonomies — Categories and Tags by default), **Forms**, **Site** (media,
menus, redirects), **Reports** (analytics, activity, health), **System**
(settings, users, utilities, updates, and Go live while the site is local) and
**Help** (documentation). Anything your role
cannot use is hidden, and a group disappears when it has nothing to show.

The top bar names the page you are on. On the right: a link to the live site,
the help button (per-page notes), the light/dark switch, and your account. On a
narrow screen the sidebar becomes a drawer.

---

## 3. Creating and editing content

Open **Content**, choose the type (Page, Blog Post, Portfolio Item), then
**Add**. The editor is a live canvas of the page with a sidebar menu:

* **Page** — title, slug, parent, status and schedule, layout/header/footer,
  the type's Details and Images, and the Pre-publish checklist.
* **SEO** — the search/social fields and their previews.
* **Versions** — the existing history page.
* **Sections** — the ordered list of sections. Select one to edit it, or drag
  the handle to reorder.
* **Content** — for Blog Posts and Portfolio Items, the one rich-text field.
* **Add section** — opens the section library. A section is inserted after the
  selected one, or last when nothing is selected.

Page, SEO and Sections open as panels, with the back link at the bottom.

The menu's page card shows the title, path, status and a visit link; **Versions** opens history. **Back to content** is at the bottom of the menu.

The canvas updates from the form after a short pause, so you can see the real
theme without saving. Use **Desktop / Tablet / Mobile** and the scale menu in
the canvas bar to check the layout. On a phone, open the sidebar with
**Edit page**; the canvas gets the full width when it is closed.

### Assembled pages

Pages are assembled from sections.

* **Select** a section by clicking it on the canvas or in the Sections list.
* Its fields appear in the sidebar. **Content** edits the component fields;
  **Design** sets an optional theme variant, extra CSS classes and an HTML id.
* The section toolbar on the canvas has edit, move up/down, duplicate and
  remove. Dragging the handle in that toolbar, or the handle in the Sections
  list, reorders sections. Up/down buttons remain available for the keyboard.
* **Add section** opens the library dialog: search, choose a card, then press
  **Add section**. Choosing a card only selects it; it is not inserted until
  you press Add. The dialog says whether the section goes after the selected
  one or last on the page.
* Children are added into the parent section's inner area, as before.

### Written types

Blog Posts and Portfolio Items are one rich-text field, not a section list.
Their editor opens on **Content**; **Page** holds the title, slug, status,
Details and Images, and **SEO** holds the metadata.

The rich-text toolbar's image button opens the media library. Choosing an image
inserts it at the caret with its alt text and dimensions; it remains ordinary
editable HTML in the text.

**Link to content** searches the content you can edit and inserts a link to its
current-language URL. The ordinary link button still handles external URLs.

A **variant** is whatever the theme declares for that component — for example
Light and Dark for the CTA section. CSS classes and an HTML id are optional; an
id must be unique on the page. **Theme default** means no variant class. If a
theme later removes a variant you used, the page renders as the default and the
next save clears it.

Save at any time. Nothing is public until the status is **Published**.

---

## 4. Taxonomies

Taxonomies are the site's classifications — **Categories** and **Tags** by
default, and a theme may declare more (Topics, Formats, whatever it needs).
Manage them from **Collections**: one link per taxonomy, each with its own term
list. Which content types use a taxonomy is shown on its page ("Used by …").

* A taxonomy either allows **one term per item** (Category) or **many** (Tags);
  the editor shows the matching control.
* Terms are **shared**: a term can be used by every content type that offers its
  taxonomy.
* A term has a name, a slug (its archive URL) and an optional description. When
  the site has more than one language, language tabs (including the default
  language) switch between each language's fields; an untranslated language
  shows the default term at its locale URL and marks the page noindex.
* The archive page for a term lives at the taxonomy's URL prefix, e.g.
  `/category/news/` for the default language and `/sv/kategori/nyheter/` for a
  Swedish prefix and term slug. Themes supply a default prefix per language;
  **Settings → URL prefixes** can override it for each enabled language.
* The term's description appears above the item list in the stock archive
  layouts, in that language.
* Renaming a term's slug keeps the old archive URL working with a redirect.
* Deleting a language's taxonomy translation returns its archive to the base
  slug and redirects the old archive URL.
* Deleting a term never deletes content: the items are kept and simply lose the
  term.

---

## 5. Statuses, scheduling and preview

| Status | Who sees it |
| --- | --- |
| **Draft** | Only signed-in editors, and anyone with a preview link. |
| **Scheduled** | Hidden until the date and time you choose, then published automatically. |
| **Published** | Live on the site. |
| **Archived** | Kept in the admin, hidden from visitors. |

* **Preview** opens the real page as it will look, including unpublished
  changes. Preview pages are never cached and never indexed, so the link is
  safe to share with a colleague.
* While you edit, the CMS **autosaves** a draft about once a minute. If the tab
  closes, the next visit offers that draft back into the editor; only a normal
  save updates the page.
* Publishing is **blocked** while a required component field is empty: the save
  is kept as a draft and the **Pre-publish checklist** says what is missing.
  Missing image descriptions, dead links and a missing meta description only
  warn.
* An **Author** can write and preview but cannot publish or delete.

---

## 6. Versions and undo

Every meaningful save stores the previous version. **History** in the editor
shows what changed, compares any two versions (or a version with the current
state) as a line-by-line diff, and restores one. A restore is itself undoable:
the state you replace is saved to history first.

---

## 7. Deleting and restoring

Deleting moves an item to the **trash** instead of removing it. It leaves the
site and the Content list but keeps its version history and can be brought back
from the **Trash** tab. Trashing a page also trashes the pages nested under it.

* Trashed items are purged automatically after `trash.retention_days` (30 days
  by default).
* **Delete permanently** in the Trash tab removes one item now; **Utilities →
  Clear Trash** empties the whole trash. Neither can be undone.
* **Utilities → Media library** and **Broken links** are read-only scans: they
  report files with no row, rows with no file, and internal links that no longer
  resolve. Only the media scan offers a repair, and it keeps a folder that any
  content, setting or menu still references.

---

## 8. Media

Upload images, PDFs or video in **Media**. Give each image **alt text** so it is
accessible and searchable, plus an optional description and caption.

* Uploads are resized into several widths and converted to WebP where possible,
  with a JPEG or PNG fallback. The untouched original is kept as the editable
  source.
* Selecting a file opens an inspector with the preview, name, size, upload date,
  alt text, description, caption, crop/rotate/flip controls with a focal point,
  and an optional replacement file. Saving an edit regenerates every width and
  format and the placeholder; replacing the file resets the crop and rotation.
  When more than one language is enabled, language tabs (including the default
  language) switch between the shared alt text/description/caption and each
  translation; leave a translation blank to use the shared value.
* Rendered image alt text follows the page's language; a language without an
  override falls back to the shared alt text.
* A caption is shown only where the theme opts in. The stock theme shows it
  under the blog featured image and in the portfolio gallery.
* **Choose size/format** lists every stored variant with its pixel dimensions,
  and **Copy URL** puts the chosen one on your clipboard.
* Deleting a file that content still uses would break that content, so the
  confirmation names what uses it — content, settings and menus — first.
* Media has a search box (name, alt text, description or caption).
* **Authors** may pick from the library but cannot upload or delete.

---

## 9. Bulk actions

Tick the boxes on the left of a list to reveal a toolbar.

* **Content:** publish, draft, archive, delete (to trash), clear cache, or add
  or remove a taxonomy term across the whole selection.
* **Media:** delete several files at once (permanent, so it confirms first).
* **Taxonomies:** delete several terms at once; content that used them is kept.
* Authors can only bulk-edit their own items; anything else is skipped and
  reported.

---

## 10. Finding things

The public **site search** covers titles and body text. In the admin, the
content list has its own search box, and the status tabs filter by draft,
scheduled, published, archived or trashed. Media has a search box; the activity
log filters by action, object, author, period and free text; the redirect list
searches both the old and the new path; and Documentation has a filter that
hides sections which do not match.

---

## 11. Menus

A menu is a list of links — your content, a taxonomy archive, or a custom URL —
that the theme prints in a location such as the main navigation or the footer.

* Open **Menus** and pick a menu from the dropdown, or choose "New menu" and
  name it in the Menu Label field.
* Tick the **locations** the menu should fill. A location holds one menu at a
  time: ticking a location another menu holds moves it here, unticking releases
  it.
* **Add items** from the sidebar: choose a kind (pages, blog posts, portfolio
  items, taxonomy archives) then the item, or type a custom URL. Each row has a
  label, a target (same tab or new tab) and an eye button that hides it and its
  children from the site. Drag a row by anything except its fields and buttons
  to reorder, and use the child action to nest one level deep.
* A content link follows a rename, so moving a page does not break its menu
  link. A link whose page was deleted, trashed or unpublished is marked broken
  and renders as plain text rather than a dead link.
* The menu structure is shared, but each item can have a label per site
  language. With more than one language, the **Label language** tabs above the
  list switch which label each item shows; the default label is used when a
  language has none. Taxonomy links follow the language's prefix and term slug.
* Deleting a menu leaves its locations empty until another menu is assigned.

---

## 12. Forms and submissions

Forms are managed under **Forms → Manage forms**. The theme controls where a
form appears and how it looks; you control the fields. A fresh install starts
with the theme's seed forms, and they can be edited like any other form.

* **New form** asks for a name and a form key. The key is lowercase letters,
  numbers and hyphens, and is fixed once saved. A new form's key is generated
  from its name, but you can type your own before saving.
* Add, remove and reorder fields. Each field has a label, a type, an optional
  required switch, optional help text shown under the field, and options for
  dropdown and radio fields. Options are one per line as `value: Label`; a line
  without a colon uses its text as the label.
* Field keys are generated from labels and stay fixed, so earlier submissions
  keep their data. Supported field types are text, text area, email, phone, URL,
  number, dropdown, radio buttons and checkbox.
* **Email notifications** controls whether the form sends email. Uncheck it to
  send nothing for this form; submissions can still be stored.
* **Send notifications to** sets one or more comma-separated recipients for the
  form. Leave it blank to use the contact email in Settings. These addresses are
  only used when email notifications are on.
* **Store submissions** controls whether messages appear in the Forms inbox.
* **Send an auto-reply** emails a confirmation to the first email address in a
  valid submission. Set its subject and message per form; it is sent from the
  site's from address and replies go to the form's notification address. The
  outcome is recorded on the stored submission.
* The theme still owns placement, layout, styling and success and error
  wording. A form section that offers a form selector lists every saved form.
  In the shipped theme, the contact section offers every saved form; the
  newsletter signup is fixed to the `newsletter` form.
* Deleting a form keeps its submissions. Pages that use the deleted form stop
  showing a form until another one is chosen.
* Theme language files can supply translations for a form's field labels and
  option labels; otherwise the saved labels are used. The inbox and CSV export
  use the saved labels.

Submissions for every form appear under **Forms** in the sidebar (one entry per
form type).

* Filter by form, by status and by free text. Click a row to read the submitted
  answers.
* Each submission has a workflow **status**: `new`, `waiting`, `handled` or
  `spam`. Change it from the row's select, or apply one status to several ticked
  rows at once.
* **Export CSV** downloads every submission, or just the current filtered view.
* Deleting submissions is permanent and can be done in bulk.
* Notifications are only sent when the form's **Email notifications** option is
  on. They go to the form's recipients; if that is blank, they go to the contact
  email in **Settings**.
* Each submission shows whether its notification was **sent**, **failed** or
  **not sent**. A failed or missing notification can be resent from the
  submission's details. Submissions are stored before the email is sent, so a
  mail failure does not lose the message.
* Public validation and error messages follow the page's language. Notification
  emails and the admin inbox use the form's field labels.

---

## 13. SEO and sharing

The **SEO & Social** panel on each item controls the browser title, the
description search engines show, the canonical URL, and the image and text used
when the page is shared. Leave a field blank to inherit a sensible default. The
panel previews itself — a search result and a social card — and follows the
fields as you type.

* **Author** is the writer shown on a post and in the article metadata.
* **Twitter/X creator** is the writer's own handle, when it differs from the
  site account.
* Site-wide defaults (title suffix, social image, handle) live under
  **Settings → SEO and social**; anything set on an item overrides them.
* The site title, site description, title suffix and default social image live
  under **Settings → Site title and SEO**. With more than one language, the
  group has a tab for the default language and one for each translation; leave
  a translation field blank to use the shared value. The global web app
  manifest uses the default language's values.

---

## 14. Redirects

Redirects keep old URLs working when a page moves.

* Add one row: the old path, the new path, and whether it is permanent (301) or
  temporary (302).
* The **recent 404s** list shows paths visitors asked for that do not exist;
  "Redirect this" fills the form for you.
* Renaming the slug of a **published** page creates its 301 automatically.
  Renaming a page back removes the entry that would now hide it, and publishing
  a page on a redirected path clears that redirect, so a live path is never
  shadowed.
* A redirect is refused when it would take a working URL away — a path the CMS
  serves (admin, media, search, the form endpoints, `sitemap.xml`,
  `robots.txt`), a live page or archive, a path that already redirects, or one
  that would make a loop.
* **Check redirects** finds chains, loops, self-targets and entries that cannot
  work, and can remove them together. Saving a redirect clears its cached page,
  so it applies immediately.

---

## 15. Users and your account

Administrators manage accounts under **Users**: add a user with a username,
email, role and password; edit details, role or password; or remove a user. The
last administrator is protected.

Your own account is the **account menu → Profile**, which opens your user page:
change your name, email, password and admin language there. A password change
signs out any session opened with the old password.

---

## 16. Settings

**Settings** is grouped by what you are changing: Site, Email, Languages, Site
title and SEO, Editor account, Layout, SEO and social, Business details, Media
uploads, Backups, Custom code, Consent, Maintenance, and URL prefixes (content
types and taxonomies, with per-language overrides). Related fields sit side by
side, with the Save button at the top right. Saving settings clears the page
cache.

* **Site URL** matters most: set it to the site's real address so canonical
  URLs, the sitemap and social sharing are correct. Leave it blank and the CMS
  works it out from the request.
* **Contact email** is the fallback for form notifications and the From
  address. Each form can turn notifications on or off and set its own recipients
  under Forms → Manage forms.
* **Email** — choose the host's PHP `mail()` transport or SMTP, then fill in the
  SMTP host, port, encryption and optional username and password. The From
  address falls back to the contact email setting and then to no-reply at the
  site host; the From name falls back to the site title. **Send test email**
  checks the saved setup. The SMTP password is stored in the database and is
  included in a full backup, so treat backups as sensitive.
* **URL prefixes** — change one only on a site that is not yet public, or with
  redirects ready: links to the old paths will otherwise break. With more than
  one language the group has language tabs: the default-language tab holds the
  shared content-type prefixes, and each language tab can override a content-type
  prefix and set that language's taxonomy prefixes. A blank content-type field
  serves that type at the language root; a blank taxonomy field uses the theme
  default.
* **Site title and SEO** — the site title, description, title suffix and default
  social image. With more than one language, tabs switch between the default
  (shared) values and each language's overrides. A blank translation field
  falls back to the shared value; changing the default language is refused
  while these overrides exist.
* **Business details** — the public phone, postal address, profile URLs and
  opening hours that feed the site's structured data (the homepage site entity
  and article publishers). Leave a field blank when the business does not
  publish it. Profile URLs are one per line. Opening hours are one range per
  line, e.g. `Mo-Fr 09:00-17:00`; the days are `Mo`, `Tu`, `We`, `Th`, `Fr`,
  `Sa` and `Su`. The theme decides whether the site entity is `Organization` or
  a `LocalBusiness` type; opening hours are emitted only for the latter.
* **Custom code and custom CSS** are written into every public page exactly as
  typed, so treat them as trusted-administrator-only input.
* **Consent** — the second pair of script fields loads only after a visitor
  accepts the consent bar. Put third-party tracking or marketing there; the
  Header and Footer scripts above still load unconditionally. The rest of the
  group holds the bar's message, Accept and Decline labels, policy link text
  and URL, the Cookie settings link label, and the Show consent bar switch. The
  bar is active only when a gated field is non-empty and the switch is on;
  turning it off stops those scripts loading. Accept and Decline set a
  one-year first-party cookie, the bar appears when no choice has been made,
  and the footer's Cookie settings link reopens it so a visitor can change
  their mind. All of this wording is shared by the site languages.
* **Maintenance mode** closes the public site (a 503 for visitors) while
  signed-in editors keep working, so the site can be finished or fixed while it
  is down.
* **Backups** — choose a local backup schedule (`off`, `daily` or `weekly`) and
  how many local backups to keep. Backups run when the site receives public
  traffic, so a busy site triggers them and a dormant site waits for a request;
  there is no cron requirement. Only the newest configured number are kept.

---

## 17. Updates

**System → Updates** replaces the CMS code itself from an uploaded source
archive or a version tag of the public GitHub repository.

* **Source archive** — upload a zip of the CMS source, such as a GitHub tag
  download. The code may sit at the archive root or under one top-level folder;
  tests and docs are ignored.
* **GitHub tags** — **Check GitHub** lists the public repository's version
  tags; choose one and download it for the same confirmation. Only version tags
  are listed, the default branch is never followed, and no GitHub token is
  used. If the host has no working HTTPS client, file updates still work.
* The confirmation names the source, the installed and target `VERSION`, and
  what is replaced and kept. Only `index.php`, `core/`, `admin/`, `bin/`,
  `config.example.php`, `VERSION`, `.htaccess`, `deploy/caddy/` and
  `deploy/nginx/` (when present) are replaced. `config.php`, `storage/`
  (including the database and media), `theme/` and unrelated root files stay.
  The database is not replaced
  and migrations do not run during the update.
* A full safety backup is written to **Utilities → Local backups** before the
  swap. The site is briefly in maintenance mode while the code is replaced, and
  **Restore Data** cannot run at the same time. A failed swap puts the old code
  back.
* Reload Caddy, Nginx or PHP-FPM yourself when the update is done. Migrations run on
  the next admin request or from **Utilities → Run Migrations**.
* A version tag (for example `v1.2.3`) is needed to appear in the GitHub list.
  The updater needs the PHP `zip` or `phar` extension; the GitHub source also
  needs a working HTTPS client. The PHP user must be able to write the site root
  and the update paths; otherwise the update stops before swapping.

---

## 18. Going live and moving the site

### Going live from local development

If you started with local development, **System → Go live** converts the same
install to production. It is offered only while the site is local
(`env => local` in `config.php`). It writes a full safety backup, switches to
production, sets the canonical site URL, regenerates the signing secrets,
creates real editor and administrator accounts, removes demo accounts that
still use their default passwords, reassigns their content and signs you out.
Save the new passwords, sign in again and take a backup. The CLI equivalent is
`bin/promote.php`; `README.md` has the command.

### Moving the site to another server

A backup archive contains the runtime code, database, media library, sitemap
and a `config.php` with the signing secrets removed. It does not contain the
CLI scripts, the `deploy/` server contracts, `VERSION` or
`config.example.php`; keep a source archive alongside it for a complete tree.

Unzip the backup into the new host's web root, make `storage/` writable by the
web server user, leave `config.php`'s `url` empty on a domain root (or set the
subfolder path), set `env` to `production` and leave `setup_completed` true.
Set new `security.form_secret` and `security.sso_secret` values if forms or SSO
are used. Point the virtual host at the folder using the request contract for
that host: `.htaccess` for Apache, or the Caddy/Nginx files from the source.
Then set **Settings → Site URL** to the new origin (or run
`bin/set-site-url.php` with an absolute `CMS_CONFIG_FILE` set, if the CLI
scripts are present).

The archive's `BACKUP-README.txt` repeats these steps. Local backups under
`storage/backups/` are not included; download any you want to keep separately.
Utilities → Restore Data can restore the data from a local backup or an
uploaded backup archive. It replaces only the database, media, sitemap and
migration marker; code, theme and `config.php` stay on the site, and the
current administrator is signed out after the safety backup is made. To
move content rather than an installation, use the content package.

---

## 19. Utilities

Utilities groups its actions by what they touch. Red buttons act on data that
cannot be brought back.

**Maintenance** (reversible)

* *Clear Cache* — removes all cached pages; they rebuild on the next visit.
* *Warm Cache* — renders every published page into the cache ahead of visitors.
* *Regenerate Sitemap* — rebuilds `sitemap.xml` (including taxonomy archives).

**Content and data**

* *Publish Due Content* — publishes anything past its scheduled time (the site
  also does this automatically from time to time).
* *Clear Trash* — permanently deletes everything in the trash. **Not
  reversible.**
* *Reset Analytics* — deletes all recorded page views. **Not reversible.**
* *Media library*, *Broken links* — read-only scans (§7).
* *Rebuild Search Index* — reindexes search text, useful after an upgrade.

**Export and system**

* *Export Static Site* — downloads the cached pages, theme assets and media as a
  zip, for static hosting.
* *Download Full Backup* — downloads the runtime code, database, media library,
  sitemap and a `config.php` with the signing secrets removed as a zip. It does
  not include the CLI scripts, the `deploy/` server contracts, `VERSION` or
  `config.example.php`; keep a source archive with it for a complete tree.
* *Local backups* — scheduled copies saved on this server, listed with their
  date and size. Download one to keep it off-site, or delete it from this
  server. Configure the schedule and retention in Settings → Backups.
* *Restore Data* — restores the database, media library, sitemap and migration
  marker from a local backup or an uploaded backup archive. Code, theme and
  `config.php` are never replaced. The archive is validated first, a full
  safety backup is created, and you are signed out afterwards. For code updates
  use **System → Updates** or deploy a new source tree; edit `config.php` on
  the server when configuration must change.
* *Run Migrations* — applies schema updates after upgrading the code.
* *Content package → Export/Import* — moves content between sites: a
  `content.json` (pages, posts, portfolio items, taxonomy terms, menus and
  forms) and a `settings.json` (the settings that describe the content). Import previews
  exactly what would change before you confirm, and can load the theme's demo
  content.

Actions that create or read archives need the PHP `zip` extension; without it
the CMS falls back to Phar, and if neither is available those buttons are
disabled. Scheduled backups and Restore Data need the same support; Health
reports a failed scheduled attempt.

---

## 20. Reports

* **Analytics** shows page views, unique visitors and the share served from the
  HTML cache, each compared with the period before it. Switch the range between
  30 days, 6 months and 1 year; the chart, top pages and top referrers follow.
  Bot traffic is not counted, and no IP addresses are stored — visitors are
  counted through a hash that changes every day.
* **Activity log** shows who changed what, when. Entries are written
  automatically and cannot be edited.
* **Health** checks PHP and its extensions, that storage is writable, that the
  schema is current, that production settings are safe, and that the theme
  manifest resolves. It only reads; fix what it flags before it becomes a blank
  page or a silently uncached site.

---

## 21. Documentation

**Help → Documentation** is the in-app guide, split into an **Editor guide**, a
**Theme developer guide** and a **Reference** of statuses, roles and
configuration. The filter at the top hides sections that do not match. The same
material, written for reading offline, is in `THEME_DEVELOPERS.md` (building a
theme) and this file.

---

## 22. Things worth knowing

* **Nothing is public until it is Published** (or Scheduled and due).
* **Delete means trash**, not gone — until you empty the trash.
* **Renaming a slug** keeps the old URL working with a redirect, once the page
  has been public.
* **Changing a URL prefix** in Settings breaks existing links unless redirects
  are ready. Content-type and taxonomy prefixes can differ by language. Changing
  a term's translated slug records redirects for that language's archive URL.
* **Deleting a content translation** returns that language to the default page
  and redirects its old locale URL; **deleting a taxonomy translation** does
  the same for the archive.
* **An Author cannot publish**; ask an Editor or Administrator.
* **Required component fields block publishing**; the checklist says which.
* **Preview links are safe to share** — they are not cached or indexed — but
  they need a signed-in editor with the matching token.
* **Third-party tracking belongs in Consent** — the Header and Footer scripts
  load for every visitor before any acceptance; the Consent-gated scripts wait
  for the visitor's choice.
* **Right-to-left languages** mirror the public theme and the admin layout,
  including the sidebar, drawers and form controls.
