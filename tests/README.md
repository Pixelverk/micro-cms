# Tests

A tiny, dependency-free test harness — no composer, no PHPUnit, consistent with
the rest of this project.

## Run everything

```bash
php tests/run.php
```

## Run one suite

```bash
php tests/run.php csrf
php tests/run.php http
```

## What each suite covers

The suite name is the area under test; `php tests/run.php <name>` runs one.

| Area | Suites |
| --- | --- |
| Auth and access | `auth`, `admin`, `csrf`, `sso`, `sso-http`, `validate`, `settings` |
| Content | `content`, `editor`, `editor-http`, `trash`, `duplicate`, `versions`, `menus`, `redirects`, `search`, `pagination`, `pagination-http`, `taxonomy` |
| Media and SEO | `media`, `seo` |
| Forms and mail | `forms`, `forms-definitions`, `forms-http`, `mail` |
| Site and rendering | `theme`, `design`, `http`, `guard`, `consent`, `scripts` |
| Operations | `activity`, `analytics`, `backup`, `export`, `health`, `install`, `migrate`, `restore`, `setup`, `site-url`, `update` |

## How isolation works

* Every test file runs in its own PHP process, so module-level statics (database
  handle, config, settings, current user) cannot leak between files.
* All artefacts live in `tests/.tmp/` (gitignored). A test run **never** touches
  `storage/` — the bootstrap refuses to start if the test storage resolves inside
  the real storage directory.
* `tests/run.php` holds an exclusive lock on `tests/.tmp/run.lock` for the whole
  run. Every suite shares `tests/.tmp/storage` and replaces `data.sqlite` before
  it starts, so two concurrent runs would delete the database out from under each
  other (the symptom is spurious `database is locked` / `attempt to write a
  readonly database` failures). A second run waits its turn instead.
* `tests/config.testing.php` points `storage_path` at `tests/.tmp/storage` and
  `tests/bootstrap.php` puts everything else in place. `CMS_CONFIG_FILE` and the
  optional `storage_path` config key are the only production hooks this needs.

## Running the site locally with the built-in server

`.htaccess` is not used by `php -S`, so use the router script:

```bash
CMS_CONFIG_FILE="$PWD/tests/config.server.php" \
  php -S 127.0.0.1:8080 tests/router.php
```

`tests/router.php` mirrors the Apache rules: `theme/assets/` and `admin/assets/`
are served directly, `core/` and `storage/` are blocked, everything else goes
through `index.php`.

## Adding a test

Create `tests/<name>.test.php`:

```php
<?php
declare(strict_types=1);

require __DIR__ . '/bootstrap.php';
test_fresh_database(); // optional: start from the seeded demo site

t('something is true', function () {
    assert_true(1 + 1 === 2);
});

exit(test_summary());
```
