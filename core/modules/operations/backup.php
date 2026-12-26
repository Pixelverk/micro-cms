<?php
declare(strict_types=1);



/*
|--------------------------------------------------------------------------
| Backup
|--------------------------------------------------------------------------
|
| A zip of the site's runtime code and data, laid out the way the install is,
| so the archive can be unzipped into a new web root and run: the code, the
| consistent database snapshot, the media library, the sitemap and the
| migration marker. The cache is excluded because it is regenerable; logs,
| sessions, the import stash, the test suite and docs are not included. The CLI
| scripts, the Caddy/Nginx server contracts, config.example.php and VERSION are
| also kept outside this archive; keep a source tree alongside it when those
| are needed. config.php travels with both signing secrets removed, and
| BACKUP-README.txt explains the restore. Utilities → Restore Data can restore
| the data into a running site.
|
| Scheduled local backups reuse the same builder and write timestamped archives
| under storage/backups/, keeping only the newest configured number.
|
*/

/**
 * The files a site backup contains.
 *
 * Split from backup_build() so the list can be verified without the zip
 * extension, the way static_export_entries() is.
 *
 * @param string $dbSnapshot path of the consistent database copy to include
 * @return list<array{name: string, content?: string, source?: string}>
 */
function backup_entries(string $dbSnapshot): array
{
    $entries = [];

    // The code, laid out as it sits on disk. A stray log or editor file from a
    // development machine is not part of the site.
    foreach (['core', 'admin', 'theme'] as $directory) {
        $root = CMS_PATH . '/' . $directory;

        foreach (export_directory_files($root) as $file) {
            if (preg_match('#(?:/\.DS_Store$|/Thumbs\.db$|\.(?:log|tmp)$)#i', $file)) {
                continue;
            }

            $entries[] = [
                'name'   => $directory . '/' . substr($file, strlen($root) + 1),
                'source' => $file,
            ];
        }
    }

    // The front controller and the Apache routing contract.
    foreach (['index.php', '.htaccess'] as $file) {
        if (is_file(CMS_PATH . '/' . $file)) {
            $entries[] = ['name' => $file, 'source' => CMS_PATH . '/' . $file];
        }
    }

    // The loaded config may live outside the web root (CMS_CONFIG_FILE). The
    // archive still carries it as config.php, but the secret scrub must read
    // the file the CMS actually uses.
    $configFile = config_file_path();

    if (is_file($configFile)) {
        $entries[] = [
            'name'    => 'config.php',
            'content' => backup_config_contents($configFile),
        ];
    }

    // The data: the database snapshot, the media library, the sitemap, and the
    // marker that says which migrations the restored database has already run.
    $entries[] = ['name' => 'storage/data.sqlite', 'source' => $dbSnapshot];

    foreach (export_directory_files(STORAGE_PATH . '/media') as $file) {
        $entries[] = [
            'name'   => 'storage/media/' . substr($file, strlen(STORAGE_PATH . '/media') + 1),
            'source' => $file,
        ];
    }

    foreach (['sitemap.xml', '.migrations'] as $file) {
        if (is_file(STORAGE_PATH . '/' . $file)) {
            $entries[] = ['name' => 'storage/' . $file, 'source' => STORAGE_PATH . '/' . $file];
        }
    }

    $entries[] = ['name' => 'BACKUP-README.txt', 'content' => backup_readme()];

    return $entries;
}


/**
 * config.php as it goes into the archive, with the signing secrets taken out.
 *
 * An archive is a download that ends up on other people's disks, and the
 * secrets sign public form tokens and SSO handoffs. Only a literal in the file
 * can leak: a secret read from the environment or built at runtime is not in
 * there at all. If a configured secret is still in the text after the rewrite,
 * the file is refused rather than shipped.
 *
 * @param string $path the config file to read, so the rewrite can be tested
 *                     without touching the install's own config.php
 */
function backup_config_contents(string $path): string
{
    $contents = (string) file_get_contents($path);
    $secrets  = [];

    foreach (['form_secret', 'sso_secret'] as $key) {
        $value = config('security.' . $key);

        if (is_string($value) && $value !== '') {
            $secrets[$key] = $value;
        }

        // The key's value, whatever it was set to, becomes null.
        $contents = (string) preg_replace(
            "/(['\"]{$key}['\"]\s*=>\s*)(?:null|'[^']*'|\"[^\"]*\")/",
            '$1null',
            $contents
        );
    }

    if (!$secrets) {
        return $contents; // Nothing configured, so nothing to remove.
    }

    foreach ($secrets as $secret) {
        if (str_contains($contents, $secret)) {
            throw new RuntimeException(
                'The form secret or SSO secret still appears in config.php in a place this backup cannot remove (a comment, or a value built from it). Remove it there, or set security.form_secret and security.sso_secret to null, and try again.'
            );
        }
    }

    return $contents;
}


/**
 * The note that travels inside the archive: what it is, and how to put it back.
 */
function backup_readme(): string
{
    $title = trim((string) get_setting('site_title', ''));
    $url   = site_origin();
    $when  = format_date(time(), 'Y-m-d H:i');

    return <<<TXT
Micro CMS - site backup

Site:     {$title}
Address:  {$url}
Created:  {$when}

What is in here
  The PHP code (index.php, .htaccess, core/, admin/, theme/), the database
  (storage/data.sqlite), the media library, the sitemap and the migration
  marker. config.php is included with security.form_secret and
  security.sso_secret removed.

Putting it back
  To restore only the data into an existing site, use Utilities -> Restore Data
  in the running CMS. The steps below are how to move the installation to a
  new host.

  1. Unzip the archive into the web root, so index.php and core/ land where the
     site should run.
  2. Make storage/ writable by the web server user.
  3. In config.php leave "url" empty on a domain root (or set the subfolder
     path), set "env" to "production" and keep "setup_completed" true.
  4. Set the canonical site URL in Settings -> Site URL (or with
     bin/set-site-url.php and an absolute CMS_CONFIG_FILE when the CLI scripts
     are present).
  5. Set new security.form_secret and security.sso_secret values if forms or
     SSO are used; see below.
  6. Point the virtual host at the folder using the request contract for that
     host: .htaccess with AllowOverride All for Apache, or the Caddy/Nginx
     files from the source.

What is not in here
  The page cache, logs, sessions, the import stash and the local scheduled
  backups. The test suite, docs, CLI scripts (bin/), Caddy/Nginx server
  contracts (deploy/), config.example.php and VERSION are also outside this
  archive; keep a source tree alongside it when you need a complete one. The
  cache rebuilds on the next visit; the rest belongs to the old host or is a
  copy kept separately on purpose.

The signing secrets
  security.form_secret and security.sso_secret were removed. Public form tokens
  fall back to a value derived from the install path; SSO is disabled until a
  new security.sso_secret of at least 32 characters is set. Set new random
  secrets in config.php if forms or SSO are in use.
TXT;
}


/**
 * Build a site backup zip. Returns its path.
 *
 * The manual download path is the default. Scheduled local backups pass their
 * timestamped destination, so both outputs use the same builder.
 */
function backup_build(?string $archive = null): string
{
    if (!zip_available()) {
        throw new RuntimeException('Backups need the PHP zip or phar extension, and neither is available.');
    }

    $dbPath  = STORAGE_PATH . '/data.sqlite';
    $dbCopy  = STORAGE_PATH . '/backup-data.sqlite';
    $archive ??= STORAGE_PATH . '/backup.zip';

    if (!is_file($dbPath)) {
        throw new RuntimeException('The database file is missing.');
    }

    @unlink($dbCopy);

    // VACUUM INTO gives a consistent snapshot even while the site is writing.
    try {
        $pdo = db();
        $pdo->exec('VACUUM INTO ' . $pdo->quote($dbCopy));
    } catch (Throwable $exception) {
        // Older SQLite builds: a plain copy is better than no backup.
        if (!@copy($dbPath, $dbCopy)) {
            throw new RuntimeException('Could not copy the database for the backup.');
        }
    }

    // The snapshot is a working file, wherever the archive ends up.
    try {
        try {
            zip_write($archive, backup_entries($dbCopy));
        } catch (Throwable $exception) {
            @unlink($archive);
            throw $exception;
        }
    } finally {
        @unlink($dbCopy);
    }

    return $archive;
}


/**
 * Directory holding scheduled local backups.
 */
function backup_directory(): string
{
    return STORAGE_PATH . '/backups';
}


/**
 * The filename for a local backup made at a timestamp (UTC).
 */
function backup_local_filename(int $timestamp): string
{
    return 'site-backup-' . gmdate('Ymd-His', $timestamp) . '.zip';
}


/**
 * Resolve a posted backup basename to a safe file, or null.
 *
 * Requests name a file only by its basename; paths, traversal and symlinks are
 * refused rather than resolved. The name must be one this feature creates.
 */
function backup_local_path(string $name): ?string
{
    if ($name === '' || basename($name) !== $name || !preg_match('/^site-backup-\d{8}-\d{6}\.zip$/', $name)) {
        return null;
    }

    $directory = realpath(backup_directory());
    $path      = backup_directory() . '/' . $name;

    if ($directory === false || !is_file($path) || is_link($path)) {
        return null;
    }

    $real = realpath($path);

    if ($real === false || !str_starts_with($real, $directory . DIRECTORY_SEPARATOR)) {
        return null;
    }

    return $path;
}


/**
 * Local backups, newest first.
 *
 * @return list<array{name: string, path: string, size: int, modified: int}>
 */
function backup_local_list(): array
{
    $directory = backup_directory();

    if (!is_dir($directory)) {
        return [];
    }

    $backups = [];

    foreach (scandir($directory) ?: [] as $name) {
        $path = backup_local_path($name);

        if ($path === null) {
            continue;
        }

        $backups[] = [
            'name'     => $name,
            'path'     => $path,
            'size'     => (int) filesize($path),
            'modified' => (int) filemtime($path),
        ];
    }

    usort($backups, static fn(array $a, array $b): int => strcmp($b['name'], $a['name']));

    return $backups;
}


function backup_state_path(): string
{
    return backup_directory() . '/.last-attempt.json';
}


/**
 * The last scheduled-backup attempt, or an empty array before the first one.
 *
 * @return array{attempt_at?: int, ok?: bool, file?: string, error?: string}
 */
function backup_state_read(): array
{
    $path = backup_state_path();

    if (!is_file($path) || is_link($path)) {
        return [];
    }

    $state = json_decode((string) @file_get_contents($path), true);

    return is_array($state) ? $state : [];
}


/**
 * Record a scheduled-backup attempt so Health can report it.
 */
function backup_state_write(array $state): bool
{
    $directory = backup_directory();

    if (!is_dir($directory) && !@mkdir($directory, 0775, true) && !is_dir($directory)) {
        return false;
    }

    $json = json_encode($state, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);

    if ($json === false) {
        return false;
    }

    return @file_put_contents(backup_state_path(), $json, LOCK_EX) !== false;
}


function backup_schedule_setting(): string
{
    $schedule = (string) get_setting('backup_schedule', 'off');

    return in_array($schedule, ['off', 'daily', 'weekly'], true) ? $schedule : 'off';
}


function backup_schedule_interval(string $schedule): int
{
    return match ($schedule) {
        'daily'  => 86400,
        'weekly' => 604800,
        default  => 0,
    };
}


/**
 * Is a scheduled backup due at a given time?
 */
function backup_schedule_due(array $state, int $now, ?string $schedule = null): bool
{
    $schedule ??= backup_schedule_setting();
    $interval = backup_schedule_interval($schedule);

    if ($interval <= 0) {
        return false;
    }

    $last = (int) ($state['attempt_at'] ?? 0);

    return $last <= 0 || ($now - $last) >= $interval;
}


function backup_local_keep(): int
{
    return max(1, min(30, (int) get_setting('backup_keep', 7)));
}


/**
 * Delete local backups beyond the newest N. Returns the removed filenames.
 *
 * @return list<string>
 */
function backup_local_prune(int $keep): array
{
    $keep    = max(1, $keep);
    $removed = [];

    foreach (array_slice(backup_local_list(), $keep) as $backup) {
        if (@unlink($backup['path'])) {
            $removed[] = $backup['name'];
        }
    }

    return $removed;
}


/**
 * Build one timestamped local backup and prune to the configured retention.
 */
function backup_local_create(?int $now = null): string
{
    $now       = $now ?? time();
    $directory = backup_directory();

    if (!is_dir($directory) && !@mkdir($directory, 0775, true) && !is_dir($directory)) {
        throw new RuntimeException('Could not create the local backup directory.');
    }

    $name   = backup_local_filename($now);
    $target = $directory . '/' . $name;

    if (is_file($target)) {
        throw new RuntimeException('A local backup for that time already exists.');
    }

    backup_build($target);
    backup_local_prune(backup_local_keep());

    return $name;
}


/**
 * Create a scheduled backup when one is due. Returns its filename, or null.
 *
 * The clock is an argument so the schedule can be tested without waiting.
 */
function backup_schedule_run(?int $now = null): ?string
{
    $now      = $now ?? time();
    $schedule = backup_schedule_setting();

    if (!backup_schedule_due(backup_state_read(), $now, $schedule)) {
        return null;
    }

    try {
        $file = backup_local_create($now);
    } catch (Throwable $exception) {
        debug_log('scheduled backup failed: ' . $exception->getMessage());

        backup_state_write([
            'attempt_at' => $now,
            'ok'         => false,
            'file'       => '',
            'error'      => $exception->getMessage(),
        ]);

        return null;
    }

    backup_state_write([
        'attempt_at' => $now,
        'ok'         => true,
        'file'       => $file,
        'error'      => '',
    ]);

    return $file;
}


/**
 * Request-triggered pass, run after a public page at most once a minute.
 *
 * A busy site eventually serves a full request, so the schedule runs there; a
 * dormant site has no requests, so no backup is due until one arrives.
 */
function backup_schedule_check(?int $now = null): void
{
    $now = $now ?? time();

    if (backup_schedule_setting() === 'off') {
        return;
    }

    $marker = STORAGE_PATH . '/.backup-check';

    if (is_file($marker) && ($now - (int) filemtime($marker)) < 60) {
        return;
    }

    @touch($marker, $now);

    try {
        backup_schedule_run($now);
    } catch (Throwable $exception) {
        debug_log('backup schedule check failed: ' . $exception->getMessage());
    }
}
