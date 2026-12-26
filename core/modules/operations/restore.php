<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Restore data
|--------------------------------------------------------------------------
|
| A backup can also be used to replace the site's data. Code, theme and
| config.php are never written: only the database, the media library, the
| sitemap and the migration marker are extracted. The archive is inspected
| before anything live is touched; the database and media are extracted into
| temporary paths and swapped in after a full safety backup has been built.
|
*/

/**
 * The lock file used while an apply is running.
 */
function restore_lock_path(): string
{
    return STORAGE_PATH . '/.restore.lock';
}


/**
 * Take the restore lock without waiting.
 *
 * @return resource|false
 */
function restore_lock_acquire()
{
    $handle = @fopen(restore_lock_path(), 'c');

    if ($handle === false) {
        return false;
    }

    if (!@flock($handle, LOCK_EX | LOCK_NB)) {
        fclose($handle);

        return false;
    }

    return $handle;
}


/**
 * Release the restore lock.
 *
 * @param resource|false|null $handle
 */
function restore_lock_release($handle): void
{
    if (is_resource($handle)) {
        @flock($handle, LOCK_UN);
        @fclose($handle);
    }
}


/**
 * Store an uploaded backup archive for the confirmation step.
 *
 * Uploads use the existing storage/imports stash area; a restore-specific
 * prune handles abandoned uploads.
 */
function restore_stash_store(array $upload): string
{
    if (($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK
        || !is_uploaded_file((string) ($upload['tmp_name'] ?? ''))
    ) {
        throw new RuntimeException('The backup upload failed.');
    }

    $token = bin2hex(random_bytes(12));
    $dir   = STORAGE_PATH . '/imports/' . $token;

    if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
        throw new RuntimeException('The backup upload could not be stored.');
    }

    if (!move_uploaded_file((string) $upload['tmp_name'], $dir . '/restore.zip')) {
        @rmdir($dir);

        throw new RuntimeException('The backup upload could not be stored.');
    }

    return $token;
}


/**
 * Resolve a restore-upload token to its stashed archive, or null.
 */
function restore_stash_path(string $token): ?string
{
    if (!preg_match('/^[a-f0-9]{24}$/', $token)) {
        return null;
    }

    $dir    = STORAGE_PATH . '/imports/' . $token;
    $path   = $dir . '/restore.zip';
    $inside = realpath($dir);
    $real   = realpath($path);

    if ($inside === false || $real === false || !is_file($path) || is_link($path)) {
        return null;
    }

    if (!str_starts_with($real, $inside . DIRECTORY_SEPARATOR)) {
        return null;
    }

    return $path;
}


/**
 * Throw an uploaded restore archive away.
 */
function restore_stash_forget(string $token): void
{
    if (!preg_match('/^[a-f0-9]{24}$/', $token)) {
        return;
    }

    $dir = STORAGE_PATH . '/imports/' . $token;

    @unlink($dir . '/restore.zip');
    @rmdir($dir);
}


/**
 * Drop abandoned restore uploads after an hour.
 */
function restore_stash_prune(int $olderThan = 3600): void
{
    foreach (glob(STORAGE_PATH . '/imports/*', GLOB_ONLYDIR) ?: [] as $dir) {
        $file = $dir . '/restore.zip';

        if (is_file($file) && filemtime($file) < time() - $olderThan) {
            @unlink($file);
            @rmdir($dir);
        }
    }
}


/**
 * Check one archive entry name for traversal and unsafe components.
 */
function restore_safe_entry_name(string $name, bool &$isDir): bool
{
    $isDir = str_ends_with($name, '/');
    $path  = $isDir ? rtrim($name, '/') : $name;

    if ($path === ''
        || str_contains($name, "\0")
        || str_contains($name, '\\')
        || str_contains($name, '//')
        || str_starts_with($name, '/')
        || preg_match('/^[a-zA-Z]:/', $name)
    ) {
        return false;
    }

    foreach (explode('/', $path) as $part) {
        if ($part === '' || $part === '.' || $part === '..') {
            return false;
        }
    }

    return true;
}


/**
 * Read a zip archive's central directory without extracting it.
 *
 * The backup writer supports ZipArchive and PharData; both produce a standard
 * central directory. Reading it directly lets restore reject traversal,
 * symlinks and unsupported entry types before either backend touches a file.
 *
 * @return list<array{name: string, is_dir: bool, is_link: bool, is_regular: bool, encrypted: bool, method: int, crc: int, size: int, mode: int}>
 */
function restore_archive_entries(string $archive): array
{
    if (!is_file($archive) || !is_readable($archive)) {
        throw new RuntimeException('The backup archive cannot be read.');
    }

    $handle = @fopen($archive, 'rb');

    if ($handle === false) {
        throw new RuntimeException('The backup archive cannot be read.');
    }

    try {
        $size = filesize($archive);

        if ($size === false || $size < 22) {
            throw new RuntimeException('The file is not a readable backup archive.');
        }

        $tailLength = min($size, 65557);

        if (@fseek($handle, $size - $tailLength) !== 0) {
            throw new RuntimeException('The backup archive cannot be read.');
        }

        $tail = @fread($handle, $tailLength);

        if (!is_string($tail) || strlen($tail) !== $tailLength) {
            throw new RuntimeException('The backup archive cannot be read.');
        }

        $position = strrpos($tail, "PK\x05\x06");

        if ($position === false) {
            throw new RuntimeException('The file is not a readable backup archive.');
        }

        $eocd       = substr($tail, $position);
        $eocdOffset = $size - $tailLength + $position;

        if (strlen($eocd) < 22) {
            throw new RuntimeException('The backup archive is malformed or unsupported.');
        }

        $record = unpack(
            'vdisk/vcd_disk/ventries_disk/ventries/Vcd_size/Vcd_offset/vcomment_length',
            substr($eocd, 4)
        );

        if ($record === false || strlen($eocd) < 22 + $record['comment_length']) {
            throw new RuntimeException('The backup archive is malformed or unsupported.');
        }

        if ($record['disk'] !== 0 || $record['cd_disk'] !== 0 || $record['entries_disk'] !== $record['entries']) {
            throw new RuntimeException('Multi-part backup archives are not supported.');
        }

        $total    = $record['entries'];
        $cdSize   = $record['cd_size'];
        $cdOffset = $record['cd_offset'];

        // Zip64 moves the directory index into a separate record.
        if ($total === 0xFFFF || $cdSize === 0xFFFFFFFF || $cdOffset === 0xFFFFFFFF) {
            if ($eocdOffset < 20) {
                throw new RuntimeException('The backup archive is malformed or unsupported.');
            }

            if (@fseek($handle, $eocdOffset - 20) !== 0) {
                throw new RuntimeException('The backup archive cannot be read.');
            }

            $locator = @fread($handle, 20);

            if (!is_string($locator) || strlen($locator) !== 20 || substr($locator, 0, 4) !== "PK\x06\x07") {
                throw new RuntimeException('The backup archive is malformed or unsupported.');
            }

            $location = unpack('Vdisk/Poffset/Vdisks', substr($locator, 4));

            if ($location === false || $location['disk'] !== 0 || $location['disks'] !== 1) {
                throw new RuntimeException('Multi-part backup archives are not supported.');
            }

            $zip64Offset = (int) $location['offset'];

            if ($zip64Offset < 0 || $zip64Offset + 56 > $size || @fseek($handle, $zip64Offset) !== 0) {
                throw new RuntimeException('The backup archive is malformed or unsupported.');
            }

            $zip64 = @fread($handle, 56);

            if (!is_string($zip64) || strlen($zip64) !== 56 || substr($zip64, 0, 4) !== "PK\x06\x06") {
                throw new RuntimeException('The backup archive is malformed or unsupported.');
            }

            $extra = unpack(
                'Psize/vmade/vneeded/Vdisk/Vcd_disk/Pentries_disk/Pentries/Pcd_size/Pcd_offset',
                substr($zip64, 4)
            );

            if ($extra === false
                || $extra['disk'] !== 0
                || $extra['cd_disk'] !== 0
                || $extra['entries_disk'] !== $extra['entries']
            ) {
                throw new RuntimeException('Multi-part backup archives are not supported.');
            }

            $total    = (int) $extra['entries'];
            $cdSize   = (int) $extra['cd_size'];
            $cdOffset = (int) $extra['cd_offset'];
        }

        if ($cdOffset < 0 || $cdSize < 0 || $cdOffset + $cdSize > $size) {
            throw new RuntimeException('The backup archive is malformed or unsupported.');
        }

        if (@fseek($handle, $cdOffset) !== 0) {
            throw new RuntimeException('The backup archive cannot be read.');
        }

        $central = $cdSize > 0 ? @fread($handle, $cdSize) : '';

        if (!is_string($central) || strlen($central) !== $cdSize) {
            throw new RuntimeException('The backup archive is malformed or unsupported.');
        }

        $entries = [];
        $cursor  = 0;

        for ($i = 0; $i < $total; $i++) {
            if (strlen($central) - $cursor < 46) {
                throw new RuntimeException('The backup archive is malformed or unsupported.');
            }

            $header = unpack(
                'Vsig/vmade/vneeded/vflags/vmethod/vmtime/vmdate/Vcrc/Vcompressed/Vuncompressed'
                . '/vname_length/vextra_length/vcomment_length/vdisk_start/vinternal/Vexternal/Voffset',
                substr($central, $cursor, 46)
            );

            if ($header === false || $header['sig'] !== 0x02014b50 || $header['disk_start'] !== 0) {
                throw new RuntimeException('The backup archive is malformed or unsupported.');
            }

            $cursor += 46;
            $length  = $header['name_length'] + $header['extra_length'] + $header['comment_length'];

            if ($length < 0 || strlen($central) - $cursor < $length) {
                throw new RuntimeException('The backup archive is malformed or unsupported.');
            }

            $name   = substr($central, $cursor, $header['name_length']);
            $cursor += $length;
            $os     = ($header['made'] >> 8) & 0xFF;
            $mode   = $os === 3 ? (($header['external'] >> 16) & 0xFFFF) : 0;
            $type   = $mode & 0170000;
            $isLink = $type === 0120000;
            $isDir  = str_ends_with($name, '/')
                || $type === 0040000
                || ($os !== 3 && ($header['external'] & 0x10) !== 0);

            $entries[] = [
                'name'       => $name,
                'is_dir'     => $isDir,
                'is_link'    => $isLink,
                'is_regular' => $type === 0 || $type === 0100000,
                'encrypted'  => ($header['flags'] & 1) === 1,
                'method'     => (int) $header['method'],
                'crc'        => (int) $header['crc'],
                'size'       => (int) $header['uncompressed'],
                'mode'       => (int) $mode,
            ];
        }

        return $entries;
    } finally {
        fclose($handle);
    }
}


/**
 * Is a file a readable SQLite database from this CMS?
 */
function restore_database_valid(string $path): bool
{
    if (!is_file($path) || filesize($path) === 0) {
        return false;
    }

    $header = @file_get_contents($path, false, null, 0, 16);

    if ($header !== "SQLite format 3\0") {
        return false;
    }

    $pdo = null;

    try {
        $pdo = new PDO('sqlite:' . $path);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        $tables = $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table'")->fetchAll(PDO::FETCH_COLUMN);

        if (!is_array($tables)) {
            return false;
        }

        foreach (['content', 'settings', 'users', 'menus'] as $table) {
            if (!in_array($table, $tables, true)) {
                return false;
            }
        }

        return $pdo->query('PRAGMA quick_check')->fetchColumn() === 'ok';
    } catch (Throwable $exception) {
        return false;
    } finally {
        $pdo = null;
    }
}


/**
 * Validate an archive without changing anything live.
 *
 * @return array{database: string, media: list<string>, sitemap: bool, migrations: bool}
 */
function restore_archive_plan(string $archive): array
{
    $entries = restore_archive_entries($archive);
    $plan    = ['database' => '', 'media' => [], 'sitemap' => false, 'migrations' => false];
    $seen    = [];
    $mediaExtensions = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'svg', 'pdf', 'mp4', 'webm'];

    foreach ($entries as $entry) {
        $name = $entry['name'];

        if (isset($seen[$name])) {
            throw new RuntimeException('The backup archive contains duplicate entries.');
        }

        $seen[$name] = true;

        if ($entry['is_link']) {
            throw new RuntimeException('The backup archive contains a symbolic link and was refused.');
        }

        if (!$entry['is_regular'] && !$entry['is_dir']) {
            throw new RuntimeException('The backup archive contains an unsupported file type.');
        }

        if ($entry['encrypted']) {
            throw new RuntimeException('The backup archive contains an encrypted entry and was refused.');
        }

        if (!in_array($entry['method'], [0, 8], true)) {
            throw new RuntimeException('The backup archive uses an unsupported compression method.');
        }

        $isDir = false;

        if (!restore_safe_entry_name($name, $isDir)) {
            throw new RuntimeException('The backup archive contains an unsafe path and was refused.');
        }

        if ($isDir !== (bool) $entry['is_dir']) {
            throw new RuntimeException('The backup archive contains an unsupported entry.');
        }

        if ($isDir) {
            $path = rtrim($name, '/');

            if (!in_array($path, ['core', 'admin', 'theme', 'storage', 'storage/media'], true)
                && !str_starts_with($path, 'core/')
                && !str_starts_with($path, 'admin/')
                && !str_starts_with($path, 'theme/')
                && !str_starts_with($path, 'storage/media/')
            ) {
                throw new RuntimeException('The backup archive contains an unsupported entry.');
            }

            continue;
        }

        if ($name === 'storage/data.sqlite') {
            $plan['database'] = $name;
            continue;
        }

        if ($name === 'storage/sitemap.xml') {
            $plan['sitemap'] = true;
            continue;
        }

        if ($name === 'storage/.migrations') {
            $plan['migrations'] = true;
            continue;
        }

        if (str_starts_with($name, 'storage/media/')) {
            $relative  = substr($name, strlen('storage/media/'));
            $extension = strtolower(pathinfo($relative, PATHINFO_EXTENSION));

            if ($relative === '' || !in_array($extension, $mediaExtensions, true)) {
                throw new RuntimeException('The backup archive contains an unsupported media file.');
            }

            $plan['media'][] = $name;
            continue;
        }

        if (str_starts_with($name, 'storage/')) {
            throw new RuntimeException('The backup archive contains an unsupported storage entry.');
        }

        $ignored = in_array($name, ['index.php', '.htaccess', 'config.php', 'BACKUP-README.txt'], true)
            || str_starts_with($name, 'core/')
            || str_starts_with($name, 'admin/')
            || str_starts_with($name, 'theme/');

        if (!$ignored) {
            throw new RuntimeException('The backup archive contains an unsupported entry.');
        }
    }

    if ($plan['database'] === '') {
        throw new RuntimeException('The backup archive has no readable database snapshot.');
    }

    return $plan;
}


/**
 * Check that an extracted file matches the archive's recorded CRC and size.
 */
function restore_verify_extracted(string $path, int $crc, int $size): void
{
    if (!is_file($path) || filesize($path) !== $size) {
        throw new RuntimeException('The backup archive is malformed or incomplete.');
    }

    $hash = hash_file('crc32b', $path);

    if ($hash === false || strtolower($hash) !== sprintf('%08x', $crc)) {
        throw new RuntimeException('The backup archive is malformed or incomplete.');
    }
}


/**
 * Extract only the data entries from an archive, preserving their paths.
 *
 * @param list<string> $entries
 */
function restore_extract_archive(string $archive, array $entries, string $targetDirectory): void
{
    if (!is_dir($targetDirectory) && !@mkdir($targetDirectory, 0775, true) && !is_dir($targetDirectory)) {
        throw new RuntimeException('The restore workspace could not be created.');
    }

    $integrity = [];

    foreach (restore_archive_entries($archive) as $entry) {
        $integrity[$entry['name']] = ['crc' => $entry['crc'], 'size' => $entry['size']];
    }

    $verify = static function (string $entry, string $destination) use ($integrity): void {
        if (!isset($integrity[$entry])) {
            throw new RuntimeException('The backup archive is malformed or incomplete.');
        }

        restore_verify_extracted($destination, $integrity[$entry]['crc'], $integrity[$entry]['size']);
    };

    $write = static function (string $destination, $input) use ($targetDirectory): void {
        $directory = dirname($destination);

        if (!is_dir($directory) && !@mkdir($directory, 0775, true) && !is_dir($directory)) {
            throw new RuntimeException('The restore workspace could not be created.');
        }

        $output = @fopen($destination, 'wb');

        if ($output === false) {
            if (is_resource($input)) {
                fclose($input);
            }

            throw new RuntimeException('The restore workspace could not be written.');
        }

        // ZipArchive may return the corrupt bytes while emitting a CRC warning;
        // the recorded CRC is checked below so the warning is not needed.
        $copied = @stream_copy_to_stream($input, $output);
        fclose($input);
        fclose($output);

        if ($copied === false) {
            throw new RuntimeException('The backup archive could not be extracted.');
        }
    };

    if (class_exists('ZipArchive')) {
        $zip = new ZipArchive();

        if ($zip->open($archive) !== true) {
            throw new RuntimeException('The backup archive cannot be read.');
        }

        try {
            foreach ($entries as $entry) {
                $isDir = false;

                if (!restore_safe_entry_name($entry, $isDir) || $isDir) {
                    throw new RuntimeException('The backup archive contains an unsafe path and was refused.');
                }

                $stream = $zip->getStream($entry);

                if ($stream === false) {
                    throw new RuntimeException('The backup archive could not be extracted.');
                }

                $write($targetDirectory . '/' . $entry, $stream);
                $verify($entry, $targetDirectory . '/' . $entry);
            }
        } finally {
            $zip->close();
        }

        return;
    }

    if (!class_exists('PharData')) {
        throw new RuntimeException('Reading backups needs the PHP zip or phar extension.');
    }

    $phar   = new PharData($archive);
    $prefix = 'phar://' . $archive . '/';
    $paths  = [];

    foreach (new RecursiveIteratorIterator($phar) as $file) {
        $path = str_replace('\\', '/', (string) $file->getPathname());
        $name = str_starts_with($path, $prefix) ? substr($path, strlen($prefix)) : $path;

        if (!$file->isDir()) {
            $paths[$name] = $path;
        }
    }

    foreach ($entries as $entry) {
        $isDir = false;

        if (!restore_safe_entry_name($entry, $isDir) || $isDir) {
            throw new RuntimeException('The backup archive contains an unsafe path and was refused.');
        }

        if (!isset($paths[$entry])) {
            throw new RuntimeException('The backup archive could not be extracted.');
        }

        $stream = @fopen($paths[$entry], 'rb');

        if ($stream === false) {
            throw new RuntimeException('The backup archive could not be extracted.');
        }

        $write($targetDirectory . '/' . $entry, $stream);
        $verify($entry, $targetDirectory . '/' . $entry);
    }
}


/**
 * Validate every data entry and the database snapshot.
 */
function restore_validate_archive(string $archive): array
{
    $plan = restore_archive_plan($archive);
    $work = restore_temp_directory();

    try {
        $entries = ['storage/data.sqlite'];

        foreach ($plan['media'] as $entry) {
            $entries[] = $entry;
        }

        if ($plan['sitemap']) {
            $entries[] = 'storage/sitemap.xml';
        }

        if ($plan['migrations']) {
            $entries[] = 'storage/.migrations';
        }

        restore_extract_archive($archive, $entries, $work);

        if (!restore_database_valid($work . '/storage/data.sqlite')) {
            throw new RuntimeException('The backup archive has no readable database snapshot.');
        }
    } finally {
        restore_remove_path($work);
    }

    return $plan;
}


/**
 * A temporary directory under storage.
 */
function restore_temp_directory(): string
{
    $directory = STORAGE_PATH . '/.restore-' . bin2hex(random_bytes(8));

    if (!@mkdir($directory, 0775, true)) {
        throw new RuntimeException('The restore workspace could not be created.');
    }

    return $directory;
}


/**
 * Recursively remove a path without following symbolic links.
 */
function restore_remove_path(string $path): bool
{
    if (is_link($path) || is_file($path)) {
        return @unlink($path);
    }

    if (!is_dir($path)) {
        return true;
    }

    foreach (scandir($path) ?: [] as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }

        restore_remove_path($path . '/' . $entry);
    }

    return @rmdir($path);
}


/**
 * Best-effort WAL mode for a restored database snapshot.
 *
 * VACUUM INTO (the snapshot in every backup) produces a delete-journal file.
 * The app's normal mode is WAL; preparing the extracted copy keeps Health and
 * uploads consistent after a restore while still allowing a filesystem that
 * refuses WAL.
 */
function restore_database_prepare(string $path): void
{
    $pdo = null;

    try {
        $pdo = new PDO('sqlite:' . $path);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->query('PRAGMA journal_mode = WAL')->fetchColumn();
    } catch (Throwable $exception) {
        // The site still runs with the database's existing journal mode.
    } finally {
        $pdo = null;
    }

    @unlink($path . '-wal');
    @unlink($path . '-shm');
    @unlink($path . '-journal');
}


/**
 * Move a prepared new slot into place, rolling back on failure.
 *
 * @param array<string, string|null> $newSlots slot name => extracted source
 * @return array{ok: bool, error: string, rollback_ok: bool}
 */
function restore_swap_slots(string $oldDir, array $newSlots): array
{
    $oldSlots = [
        'data.sqlite',
        'data.sqlite-wal',
        'data.sqlite-shm',
        'data.sqlite-journal',
        'media',
        'sitemap.xml',
        '.migrations',
    ];
    $movedOld = [];
    $movedNew = [];

    try {
        foreach ($oldSlots as $slot) {
            $active = STORAGE_PATH . '/' . $slot;

            if (!file_exists($active) && !is_link($active)) {
                continue;
            }

            if (!@rename($active, $oldDir . '/' . $slot)) {
                throw new RuntimeException('The current ' . $slot . ' could not be prepared for replacement.');
            }

            $movedOld[] = $slot;
        }

        foreach ($newSlots as $slot => $source) {
            if ($source === null) {
                continue;
            }

            if (!@rename($source, STORAGE_PATH . '/' . $slot)) {
                throw new RuntimeException('The restored ' . $slot . ' could not be placed.');
            }

            $movedNew[] = $slot;
        }

        return ['ok' => true, 'error' => '', 'rollback_ok' => true];
    } catch (Throwable $exception) {
        $rollbackOk = true;

        foreach (array_reverse($movedNew) as $slot) {
            if (!restore_remove_path(STORAGE_PATH . '/' . $slot)) {
                $rollbackOk = false;
            }
        }

        foreach (array_reverse($movedOld) as $slot) {
            $old = $oldDir . '/' . $slot;

            if (!file_exists($old) && !is_link($old)) {
                continue;
            }

            if (!@rename($old, STORAGE_PATH . '/' . $slot)) {
                $rollbackOk = false;
            }
        }

        return ['ok' => false, 'error' => $exception->getMessage(), 'rollback_ok' => $rollbackOk];
    }
}


/**
 * Remove the session files. Other users are signed out too.
 */
function restore_clear_sessions(): void
{
    $directory = defined('CMS_SESSION_PATH') ? CMS_SESSION_PATH : STORAGE_PATH . '/sessions';

    foreach (glob($directory . '/sess_*') ?: [] as $file) {
        @unlink($file);
    }
}


/**
 * Replace the live data with the data in an archive.
 *
 * @return array{safety: string, media: int}
 */
function restore_apply(string $archive, ?int $now = null): array
{
    $lock = restore_lock_acquire();

    if ($lock === false) {
        throw new RuntimeException('Another restore is already running. Try again when it finishes.');
    }

    $work       = '';
    $keepWork   = false;
    $safety     = '';

    try {
        $plan = restore_archive_plan($archive);
        $work = restore_temp_directory();
        $new  = $work . '/new';

        if (!@mkdir($new, 0775, true) && !is_dir($new)) {
            throw new RuntimeException('The restore workspace could not be created.');
        }

        $entries = ['storage/data.sqlite'];

        foreach ($plan['media'] as $entry) {
            $entries[] = $entry;
        }

        if ($plan['sitemap']) {
            $entries[] = 'storage/sitemap.xml';
        }

        if ($plan['migrations']) {
            $entries[] = 'storage/.migrations';
        }

        restore_extract_archive($archive, $entries, $new);

        if (!is_dir($new . '/storage/media') && !@mkdir($new . '/storage/media', 0775, true) && !is_dir($new . '/storage/media')) {
            throw new RuntimeException('The restore workspace could not be created.');
        }

        $newDb = $new . '/storage/data.sqlite';

        if (!restore_database_valid($newDb)) {
            throw new RuntimeException('The backup archive has no readable database snapshot.');
        }

        restore_database_prepare($newDb);

        $newSlots = [
            'data.sqlite' => $newDb,
            'media'       => $new . '/storage/media',
        ];

        if ($plan['sitemap']) {
            $newSlots['sitemap.xml'] = $new . '/storage/sitemap.xml';
        }

        if ($plan['migrations']) {
            $newSlots['.migrations'] = $new . '/storage/.migrations';
        }

        foreach ($newSlots as $slot => $source) {
            if (!file_exists($source)) {
                throw new RuntimeException('The backup archive did not produce the restored ' . $slot . '.');
            }
        }

        $safety = backup_local_create($now);

        $old = $work . '/old';

        if (!@mkdir($old, 0775, true) && !is_dir($old)) {
            throw new RuntimeException('The restore workspace could not be created.');
        }

        db_disconnect();

        $swap = restore_swap_slots($old, $newSlots);

        if (!$swap['ok']) {
            if (!$swap['rollback_ok']) {
                $keepWork = true;

                throw new RuntimeException(
                    $swap['error'] . ' The previous data could not be fully restored. Use the safety backup '
                    . $safety . ' in Local backups.'
                );
            }

            throw new RuntimeException($swap['error']);
        }

        invalidate_cache();
        restore_clear_sessions();

        if (is_dir($work)) {
            restore_remove_path($work);
        }

        $work = '';

        return ['safety' => $safety, 'media' => count($plan['media'])];
    } finally {
        if ($work !== '' && is_dir($work) && !$keepWork) {
            restore_remove_path($work);
        }

        restore_lock_release($lock);
    }
}
