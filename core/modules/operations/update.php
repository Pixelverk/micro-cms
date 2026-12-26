<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Manual code updates
|--------------------------------------------------------------------------
|
| An administrator replaces the CMS runtime from an uploaded source archive
| or a version tag of the public repository. Only the update paths are
| replaced; config.php, storage/, theme/ and unrelated root files stay. The
| archive is validated and extracted before anything live changes, a safety
| backup is written, the swap runs under the restore lock and a brief
| maintenance window, and a failed swap puts the old runtime back.
|
| Nothing here checks GitHub or installs on its own. The admin page calls
| these helpers only from explicit, CSRF-checked POST actions.
|
*/

/**
 * The public repository whose version tags the GitHub source lists.
 */
function update_repository(): string
{
    return 'Pixelverk/micro-cms';
}


/**
 * The VERSION installed at a site root, or an empty string.
 */
function update_installed_version(?string $siteRoot = null): string
{
    $siteRoot ??= CMS_PATH;
    $file      = rtrim($siteRoot, '/\\') . '/VERSION';

    if (!is_file($file)) {
        return '';
    }

    return trim((string) @file_get_contents($file));
}


/**
 * Is this a valid VERSION string (semantic version with an optional suffix)?
 */
function update_version_valid(string $version): bool
{
    return preg_match('/^\d+\.\d+\.\d+(?:[-+][0-9A-Za-z.-]+)?$/', $version) === 1;
}


/**
 * Is this a version tag? Accepts v1.2.3 and 1.2.3.
 */
function update_version_tag_valid(string $tag): bool
{
    return preg_match('/^v?\d+\.\d+\.\d+(?:[-+][0-9A-Za-z.-]+)?$/', $tag) === 1;
}


/**
 * The repository's version tags from the GitHub API, newest first.
 *
 * The API returns objects with a name field; passing plain names keeps the
 * resolver easy to test without a network.
 *
 * @param list<array<string, mixed>|string> $tags
 * @return list<string>
 */
function update_github_version_tags(array $tags): array
{
    $versions = [];

    foreach ($tags as $tag) {
        $name = is_array($tag) ? (string) ($tag['name'] ?? '') : (string) $tag;
        $name = trim($name);

        if ($name !== '' && update_version_tag_valid($name) && !in_array($name, $versions, true)) {
            $versions[] = $name;
        }
    }

    usort($versions, static fn(string $a, string $b): int => version_compare(ltrim($b, 'v'), ltrim($a, 'v')));

    return $versions;
}


function update_github_api_url(): string
{
    return 'https://api.github.com/repos/' . update_repository() . '/tags?per_page=100';
}


function update_github_archive_url(string $tag): string
{
    return 'https://github.com/' . update_repository() . '/archive/refs/tags/' . rawurlencode($tag) . '.zip';
}


/**
 * Which transport can reach HTTPS, or null when this host has none.
 */
function update_https_transport(): ?string
{
    if (function_exists('curl_init')) {
        $version = function_exists('curl_version') ? curl_version() : null;

        if (is_array($version) && !empty($version['ssl_version'])) {
            return 'curl';
        }
    }

    if (filter_var(ini_get('allow_url_fopen'), FILTER_VALIDATE_BOOLEAN) && extension_loaded('openssl')) {
        return 'stream';
    }

    return null;
}


function update_https_available(): bool
{
    return update_https_transport() !== null;
}


/**
 * Fetch an HTTPS URL, either as a string or straight into a file.
 */
function update_http_fetch(string $url, ?string $destination = null): string
{
    if (!str_starts_with($url, 'https://')) {
        throw new RuntimeException('Update downloads must use HTTPS.');
    }

    $transport = update_https_transport();

    if ($transport === null) {
        throw new RuntimeException('This host has no working HTTPS client. Upload a source archive instead.');
    }

    return $transport === 'curl'
        ? update_http_fetch_curl($url, $destination)
        : update_http_fetch_stream($url, $destination);
}


function update_http_fetch_curl(string $url, ?string $destination): string
{
    $channel = curl_init($url);

    if ($channel === false) {
        throw new RuntimeException('Could not contact the update server.');
    }

    $options = [
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS      => 5,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT        => 60,
        CURLOPT_USERAGENT      => 'Micro CMS ' . (update_installed_version() ?: 'updater'),
        CURLOPT_HTTPHEADER     => [
            'Accept: application/vnd.github+json',
            'X-GitHub-Api-Version: 2022-11-28',
        ],
    ];

    $file = null;

    if ($destination === null) {
        $options[CURLOPT_RETURNTRANSFER] = true;
    } else {
        $file = @fopen($destination, 'wb');

        if ($file === false) {
            curl_close($channel);

            throw new RuntimeException('The update workspace could not be written.');
        }

        $options[CURLOPT_FILE] = $file;
    }

    curl_setopt_array($channel, $options);

    $result = curl_exec($channel);
    $status = (int) curl_getinfo($channel, CURLINFO_RESPONSE_CODE);
    $error  = curl_error($channel);
    curl_close($channel);

    if (is_resource($file)) {
        fclose($file);
    }

    if ($result === false) {
        if ($destination !== null) {
            @unlink($destination);
        }

        throw new RuntimeException('Could not contact the update server' . ($error !== '' ? ': ' . $error : '.'));
    }

    if ($status < 200 || $status >= 300) {
        if ($destination !== null) {
            @unlink($destination);
        }

        throw new RuntimeException('The update server returned HTTP ' . $status . '.');
    }

    return $destination === null ? (string) $result : '';
}


function update_http_fetch_stream(string $url, ?string $destination): string
{
    $context = stream_context_create([
        'http' => [
            'method'          => 'GET',
            'header'          => "User-Agent: Micro CMS updater\r\nAccept: application/vnd.github+json\r\n",
            'timeout'         => 60,
            'follow_location' => 1,
            'max_redirects'   => 5,
        ],
        'ssl' => [
            'verify_peer'      => true,
            'verify_peer_name' => true,
        ],
    ]);

    if ($destination === null) {
        $body = @file_get_contents($url, false, $context);

        if ($body === false) {
            throw new RuntimeException('Could not contact the update server.');
        }

        update_http_check_status($http_response_header ?? []);

        return $body;
    }

    $input = @fopen($url, 'rb', false, $context);

    if ($input === false) {
        throw new RuntimeException('Could not contact the update server.');
    }

    try {
        update_http_check_status($http_response_header ?? []);

        $output = @fopen($destination, 'wb');

        if ($output === false) {
            throw new RuntimeException('The update workspace could not be written.');
        }

        $copied = @stream_copy_to_stream($input, $output);
        fclose($output);

        if ($copied === false) {
            @unlink($destination);

            throw new RuntimeException('The update download could not be saved.');
        }
    } finally {
        fclose($input);
    }

    return '';
}


/**
 * Throw when the last HTTP response was not a 2xx.
 *
 * @param list<string> $headers
 */
function update_http_check_status(array $headers): void
{
    $status = 0;

    foreach ($headers as $line) {
        if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $matches)) {
            $status = (int) $matches[1];
        }
    }

    if ($status < 200 || $status >= 300) {
        throw new RuntimeException('The update server returned HTTP ' . ($status ?: 'error') . '.');
    }
}


function update_github_tags(): array
{
    $body    = update_http_fetch(update_github_api_url());
    $decoded = json_decode($body, true);

    if (!is_array($decoded)) {
        throw new RuntimeException('GitHub returned an unreadable tag list.');
    }

    $tags = update_github_version_tags($decoded);

    if (!$tags) {
        throw new RuntimeException('The public repository has no version tags.');
    }

    return $tags;
}


function update_github_download(string $tag, string $destination): void
{
    if (!update_version_tag_valid($tag)) {
        throw new RuntimeException('That version tag is not valid.');
    }

    update_http_fetch(update_github_archive_url($tag), $destination);
}


/**
 * The root files every update archive must contain.
 *
 * @return list<string>
 */
function update_runtime_files(): array
{
    return ['index.php', 'config.example.php', 'VERSION', '.htaccess'];
}


/**
 * The directories every update archive must contain.
 *
 * @return list<string>
 */
function update_runtime_directories(): array
{
    return ['core', 'admin', 'bin'];
}


/**
 * The runtime paths replaced by an update, in the order they are moved.
 *
 * @param list<string> $optional Deploy directories present in the update archive.
 * @return list<string>
 */
function update_replacement_paths(array $optional = []): array
{
    $paths = ['index.php', 'core', 'admin', 'bin', 'config.example.php', 'VERSION', '.htaccess'];

    foreach (update_optional_deploy_paths() as $directory) {
        if (in_array($directory, $optional, true)) {
            $paths[] = $directory;
        }
    }

    return $paths;
}


/**
 * Host-owned request-contract directories that an update archive may include.
 *
 * @return list<string>
 */
function update_optional_deploy_paths(): array
{
    return ['deploy/caddy', 'deploy/nginx'];
}


/**
 * A temporary directory for validating an archive, inside storage.
 */
function update_temp_workspace(): string
{
    $directory = STORAGE_PATH . '/.update-' . bin2hex(random_bytes(8));

    if (!@mkdir($directory, 0775, true) && !is_dir($directory)) {
        throw new RuntimeException('The update workspace could not be created.');
    }

    return $directory;
}


/**
 * Validate an update archive and describe what it would replace.
 *
 * Accepts the CMS source at the archive root or under one top-level folder.
 * Repository extras such as tests and docs are ignored; every entry name is
 * still checked for traversal, symlinks, duplicates and unsupported types
 * before extraction.
 *
 * @return array{version: string, prefix: string, entries: array<string, array{name: string, mode: int}>, replace: list<string>}
 */
function update_archive_plan(string $archive): array
{
    if (!zip_available()) {
        throw new RuntimeException('Updates need the PHP zip or phar extension, and neither is available.');
    }

    if (!is_file($archive) || !is_readable($archive)) {
        throw new RuntimeException('The update archive could not be read.');
    }

    try {
        $entries = restore_archive_entries($archive);
    } catch (Throwable $exception) {
        throw new RuntimeException('The update archive could not be read.');
    }

    $seen      = [];
    $fileNames = [];

    foreach ($entries as $entry) {
        $name = (string) ($entry['name'] ?? '');

        if ($name === '' || isset($seen[$name])) {
            throw new RuntimeException('The update archive contains duplicate or empty entries.');
        }

        $seen[$name] = true;

        if ($entry['is_link']) {
            throw new RuntimeException('The update archive contains a symbolic link and was refused.');
        }

        if (!$entry['is_regular'] && !$entry['is_dir']) {
            throw new RuntimeException('The update archive contains an unsupported file type.');
        }

        if ($entry['encrypted']) {
            throw new RuntimeException('The update archive contains an encrypted entry and was refused.');
        }

        if (!in_array((int) $entry['method'], [0, 8], true)) {
            throw new RuntimeException('The update archive uses an unsupported compression method.');
        }

        $isDir = false;

        if (!restore_safe_entry_name($name, $isDir)) {
            throw new RuntimeException('The update archive contains an unsafe path and was refused.');
        }

        if ($isDir !== (bool) $entry['is_dir']) {
            throw new RuntimeException('The update archive contains an unsupported entry.');
        }

        if (!$isDir) {
            $fileNames[$name] = true;
        }
    }

    $prefix = '';

    if (!isset($fileNames['VERSION'])) {
        $folders = [];

        foreach (array_keys($fileNames) as $name) {
            if (preg_match('#^([^/]+)/VERSION$#', $name, $matches)) {
                $folders[$matches[1]] = true;
            }
        }

        if (count($folders) !== 1) {
            throw new RuntimeException('The update archive has no VERSION at its root or under one top-level folder.');
        }

        $prefix = (string) array_key_first($folders) . '/';
    }

        $files = [];
        $optionalDeploy = [];

    foreach ($entries as $entry) {
        if ($entry['is_dir']) {
            continue;
        }

        $name = (string) $entry['name'];

        if ($prefix !== '') {
            if (!str_starts_with($name, $prefix)) {
                continue;
            }

            $name = substr($name, strlen($prefix));
        }

        if ($name === '') {
            continue;
        }

        $selected = in_array($name, update_runtime_files(), true);

        foreach (update_runtime_directories() as $directory) {
            if (str_starts_with($name, $directory . '/')) {
                $selected = true;
            }
        }

        foreach (update_optional_deploy_paths() as $directory) {
            if (str_starts_with($name, $directory . '/')) {
                $selected = true;
                $optionalDeploy[$directory] = true;
            }
        }

        if ($selected) {
            $files[$name] = [
                'name' => (string) $entry['name'],
                'mode' => (int) ($entry['mode'] ?? 0),
            ];
        }
    }

    $missing = [];

    foreach (update_runtime_files() as $file) {
        if (!isset($files[$file])) {
            $missing[] = $file;
        }
    }

    foreach (update_runtime_directories() as $directory) {
        $found = false;

        foreach (array_keys($files) as $relative) {
            if (str_starts_with($relative, $directory . '/')) {
                $found = true;
                break;
            }
        }

        if (!$found) {
            $missing[] = $directory . '/';
        }
    }

    if ($missing) {
        throw new RuntimeException('The update archive is missing required files: ' . implode(', ', $missing) . '.');
    }

    foreach (array_keys($files) as $relative) {
        $parts = explode('/', $relative);
        array_pop($parts);

        while ($parts) {
            $ancestor = implode('/', $parts);

            if (isset($files[$ancestor])) {
                throw new RuntimeException('The update archive contains conflicting entries.');
            }

            array_pop($parts);
        }
    }

    $plan = [
        'version' => '',
        'prefix'  => $prefix,
        'entries' => $files,
            'replace' => update_replacement_paths(array_keys($optionalDeploy)),
    ];

    $work = update_temp_workspace();

    try {
        $root    = update_extract_runtime($archive, $plan, $work);
        $version = trim((string) @file_get_contents($root . '/VERSION'));

        if (!update_version_valid($version)) {
            throw new RuntimeException('The update archive has an invalid VERSION file.');
        }
    } finally {
        restore_remove_path($work);
    }

    $plan['version'] = $version;

    return $plan;
}


/**
 * Extract the selected runtime entries into a directory and return its root.
 *
 * @param array{version: string, prefix: string, entries: array<string, array{name: string, mode: int}>, replace: list<string>} $plan
 */
function update_extract_runtime(string $archive, array $plan, string $targetDirectory): string
{
    $entries = [];

    foreach ($plan['entries'] as $entry) {
        $entries[] = $entry['name'];
    }

    try {
        restore_extract_archive($archive, $entries, $targetDirectory);
    } catch (Throwable $exception) {
        throw new RuntimeException('The update archive could not be extracted.');
    }

    foreach ($plan['entries'] as $entry) {
        $path = $targetDirectory . '/' . $entry['name'];

        if ($entry['mode'] > 0 && is_file($path) && !is_link($path)) {
            @chmod($path, $entry['mode'] & 0777);
        }
    }

    $root = rtrim($targetDirectory, '/\\');

    if ($plan['prefix'] !== '') {
        $root .= '/' . rtrim($plan['prefix'], '/');
    }

    if (!is_dir($root)) {
        throw new RuntimeException('The update archive could not be extracted.');
    }

    return $root;
}


/**
 * Create a directory and any missing parents, recording what was created.
 *
 * @param list<string> $created
 */
function update_create_directories(string $directory, array &$created = []): bool
{
    if (is_dir($directory)) {
        return true;
    }

    $missing = [];
    $cursor  = $directory;

    while (!is_dir($cursor) && $cursor !== dirname($cursor)) {
        $missing[] = $cursor;
        $cursor    = dirname($cursor);
    }

    foreach (array_reverse($missing) as $path) {
        if (!@mkdir($path, 0775) && !is_dir($path)) {
            return false;
        }

        $created[] = $path;
    }

    return is_dir($directory);
}


/**
 * Swap the runtime paths from $newRoot into $siteRoot, rolling back on failure.
 *
 * The mover is injectable so a failed move can be exercised without relying on
 * filesystem permissions.
 *
 * @param list<string> $paths
 * @return array{ok: bool, error: string, rollback_ok: bool}
 */
function update_swap_runtime(
    string $siteRoot,
    string $newRoot,
    string $oldRoot,
    array $paths,
    ?callable $mover = null
): array {
    $siteRoot = rtrim($siteRoot, '/\\');
    $newRoot  = rtrim($newRoot, '/\\');
    $oldRoot  = rtrim($oldRoot, '/\\');
    $move     = $mover ?? static fn(string $from, string $to): bool => @rename($from, $to);
    $live     = static fn(string $path): string => $siteRoot . '/' . $path;

    $movedOld = [];
    $movedNew = [];
    $created  = [];

    try {
        foreach ($paths as $path) {
            $active = $live($path);

            if (!file_exists($active) && !is_link($active)) {
                continue;
            }

            $old = $oldRoot . '/' . $path;

            if (!update_create_directories(dirname($old))) {
                throw new RuntimeException('The update workspace could not be created.');
            }

            if (!$move($active, $old)) {
                throw new RuntimeException('The current ' . $path . ' could not be moved.');
            }

            $movedOld[] = $path;
        }

        foreach ($paths as $path) {
            $source = $newRoot . '/' . $path;

            if (!file_exists($source) && !is_link($source)) {
                throw new RuntimeException('The update archive is missing ' . $path . '.');
            }

            $active = $live($path);

            if (!update_create_directories(dirname($active), $created)) {
                throw new RuntimeException('The update could not be placed.');
            }

            if (!$move($source, $active)) {
                throw new RuntimeException('The new ' . $path . ' could not be placed.');
            }

            $movedNew[] = $path;
        }
    } catch (Throwable $exception) {
        $rollbackOk = true;

        foreach (array_reverse($movedNew) as $path) {
            if (!restore_remove_path($live($path))) {
                $rollbackOk = false;
            }
        }

        foreach (array_reverse($created) as $directory) {
            @rmdir($directory);
        }

        foreach (array_reverse($movedOld) as $path) {
            $old = $oldRoot . '/' . $path;

            if (!file_exists($old) && !is_link($old)) {
                continue;
            }

            $active = $live($path);

            if (!update_create_directories(dirname($active)) || !$move($old, $active)) {
                $rollbackOk = false;
            }
        }

        return ['ok' => false, 'error' => $exception->getMessage(), 'rollback_ok' => $rollbackOk];
    }

    return ['ok' => true, 'error' => '', 'rollback_ok' => true];
}


/**
 * Apply a validated update archive to a site.
 *
 * @return array{old: string, new: string, safety: string, source: string}
 */
function update_apply(
    string $archive,
    ?string $source = null,
    ?int $now = null,
    ?string $siteRoot = null,
    ?callable $mover = null
): array {
    $siteRoot   = rtrim($siteRoot ?? CMS_PATH, '/\\');
    $lock       = restore_lock_acquire();

    if ($lock === false) {
        throw new RuntimeException('Another update or restore is already running. Try again when it finishes.');
    }

    $work                = '';
    $keepWork            = false;
    $safety              = '';
    $maintenanceBefore   = maintenance_mode_enabled();
    $maintenanceChanged  = false;
    $rollbackFailed      = false;

    try {
        $plan    = update_archive_plan($archive);
        $version = $plan['version'];
        $old     = update_installed_version($siteRoot);

        $work = update_apply_workspace($siteRoot);
        $new  = update_extract_runtime($archive, $plan, $work . '/extract');

        if (trim((string) @file_get_contents($new . '/VERSION')) !== $version) {
            throw new RuntimeException('The update archive changed while it was being applied.');
        }

        $safety = backup_local_create($now);

        $oldRoot = $work . '/old';

        if (!@mkdir($oldRoot, 0775, true) && !is_dir($oldRoot)) {
            throw new RuntimeException('The update workspace could not be created.');
        }

        if (!$maintenanceBefore) {
            set_setting('maintenance_mode', true);
            invalidate_cache();
            $maintenanceChanged = true;
        }

        $swap = update_swap_runtime($siteRoot, $new, $oldRoot, $plan['replace'], $mover);

        if (!$swap['ok']) {
            if (!$swap['rollback_ok']) {
                $rollbackFailed = true;
                $keepWork       = true;

                throw new RuntimeException(
                    $swap['error'] . ' The previous runtime could not be fully restored. The old files are in '
                    . $oldRoot . ', the safety backup is ' . $safety . ', and maintenance mode is still on. '
                    . 'Restore the old files manually before reopening the site.'
                );
            }

            throw new RuntimeException($swap['error']);
        }

        if ($maintenanceChanged) {
            set_setting('maintenance_mode', false);
            $maintenanceChanged = false;
        }

        invalidate_cache();

        log_activity(
            'update.applied',
            'update',
            null,
            'Updated the CMS from ' . ($old !== '' ? $old : 'unknown') . ' to ' . $version,
            [
                'old'    => $old,
                'new'    => $version,
                'source' => (string) ($source ?? ''),
                'safety' => $safety,
            ]
        );

        return ['old' => $old, 'new' => $version, 'safety' => $safety, 'source' => (string) ($source ?? '')];
    } finally {
        if ($maintenanceChanged && !$rollbackFailed) {
            set_setting('maintenance_mode', false);
        }

        if ($work !== '' && is_dir($work) && !$keepWork) {
            restore_remove_path($work);
        }

        restore_lock_release($lock);
    }
}


/**
 * The workspace for an apply swap, inside the site root so moves stay on one
 * filesystem. The request contract blocks dotfiles, so the directory is never
 * part of the public surface.
 */
function update_apply_workspace(string $siteRoot): string
{
    $directory = rtrim($siteRoot, '/\\') . '/.update-' . bin2hex(random_bytes(8));

    if (!@mkdir($directory, 0775, true) && !is_dir($directory)) {
        throw new RuntimeException('The update workspace could not be created.');
    }

    return $directory;
}


/*
|--------------------------------------------------------------------------
| Upload stash
|--------------------------------------------------------------------------
|
| A file or download has to survive between preview and confirmation. It is
| stored under storage/imports/<token>/update.zip, the same stash area the
| content package and data restore use. The token is the only value the
| browser sends back.
|
*/

function update_stash_token_valid(string $token): bool
{
    return preg_match('/^[a-f0-9]{24}$/', $token) === 1;
}


function update_stash_directory(string $token): ?string
{
    if (!update_stash_token_valid($token)) {
        return null;
    }

    $root = realpath(STORAGE_PATH . '/imports');
    $dir  = STORAGE_PATH . '/imports/' . $token;
    $real = realpath($dir);

    if ($root === false || $real === false || is_link($dir) || !is_dir($dir)) {
        return null;
    }

    if (!str_starts_with($real, $root . DIRECTORY_SEPARATOR)) {
        return null;
    }

    return $dir;
}


function update_stash_path(string $token): ?string
{
    $dir  = update_stash_directory($token);
    $root = realpath(STORAGE_PATH . '/imports');

    if ($dir === null || $root === false) {
        return null;
    }

    $path = $dir . '/update.zip';
    $real = realpath($path);

    if ($real === false || !is_file($path) || is_link($path)) {
        return null;
    }

    if (!str_starts_with($real, $root . DIRECTORY_SEPARATOR)) {
        return null;
    }

    return $path;
}


/**
 * @return array{token: string, dir: string}
 */
function update_stash_new(): array
{
    $token = bin2hex(random_bytes(12));
    $root  = STORAGE_PATH . '/imports';
    $dir   = $root . '/' . $token;

    if (!is_dir($root) && !@mkdir($root, 0775, true) && !is_dir($root)) {
        throw new RuntimeException('The update workspace could not be created.');
    }

    if (!@mkdir($dir, 0775) && !is_dir($dir)) {
        throw new RuntimeException('The update workspace could not be created.');
    }

    return ['token' => $token, 'dir' => $dir];
}


/**
 * @param array<string, mixed> $meta
 */
function update_stash_write_meta(string $token, array $meta): void
{
    $dir = update_stash_directory($token);

    if ($dir === null) {
        throw new RuntimeException('The update upload could not be stored.');
    }

    $data = [
        'source'  => (string) ($meta['source'] ?? ''),
        'tag'     => (string) ($meta['tag'] ?? ''),
        'version' => (string) ($meta['version'] ?? ''),
    ];

    if (!@file_put_contents($dir . '/update.json', json_encode($data, JSON_UNESCAPED_SLASHES))) {
        throw new RuntimeException('The update upload could not be stored.');
    }
}


/**
 * @return array{source: string, tag: string, version: string}
 */
function update_stash_meta(string $token): array
{
    $dir  = update_stash_directory($token);
    $file = $dir !== null ? $dir . '/update.json' : '';
    $data = $file !== '' && is_file($file) ? json_decode((string) @file_get_contents($file), true) : null;

    if (!is_array($data)) {
        return ['source' => '', 'tag' => '', 'version' => ''];
    }

    return [
        'source'  => (string) ($data['source'] ?? ''),
        'tag'     => (string) ($data['tag'] ?? ''),
        'version' => (string) ($data['version'] ?? ''),
    ];
}


function update_stash_forget(string $token): void
{
    if (!update_stash_token_valid($token)) {
        return;
    }

    $root = realpath(STORAGE_PATH . '/imports');
    $dir  = STORAGE_PATH . '/imports/' . $token;
    $real = realpath($dir);

    if ($root === false || $real === false || is_link($dir) || !is_dir($dir)) {
        return;
    }

    if (!str_starts_with($real, $root . DIRECTORY_SEPARATOR)) {
        return;
    }

    restore_remove_path($dir);
}


function update_stash_prune(int $olderThan = 3600): void
{
    foreach (glob(STORAGE_PATH . '/imports/*', GLOB_ONLYDIR) ?: [] as $dir) {
        if (is_link($dir)) {
            continue;
        }

        $file = $dir . '/update.zip';

        if (is_file($file) && filemtime($file) < time() - $olderThan) {
            update_stash_forget(basename($dir));
        }
    }
}


/**
 * Store an uploaded update archive and validate it.
 *
 * @param array<string, mixed> $upload one entry from $_FILES
 * @return array{token: string, source: string, tag: string, plan: array<string, mixed>}
 */
function update_prepare_upload(array $upload): array
{
    $name = basename((string) ($upload['name'] ?? ''));

    if (strtolower((string) pathinfo($name, PATHINFO_EXTENSION)) !== 'zip') {
        throw new RuntimeException('Upload a .zip source archive.');
    }

    if (($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK
        || !is_uploaded_file((string) ($upload['tmp_name'] ?? ''))
    ) {
        throw new RuntimeException('The update archive upload failed.');
    }

    $stash = update_stash_new();

    try {
        if (!move_uploaded_file((string) $upload['tmp_name'], $stash['dir'] . '/update.zip')) {
            throw new RuntimeException('The update archive could not be stored.');
        }

        $plan = update_archive_plan($stash['dir'] . '/update.zip');
        update_stash_write_meta($stash['token'], ['source' => $name, 'tag' => '', 'version' => $plan['version']]);
    } catch (Throwable $exception) {
        update_stash_forget($stash['token']);

        throw $exception;
    }

    return ['token' => $stash['token'], 'source' => $name, 'tag' => '', 'plan' => $plan];
}


/**
 * Download and validate one GitHub version tag.
 *
 * @return array{token: string, source: string, tag: string, plan: array<string, mixed>}
 */
function update_prepare_github(string $tag): array
{
    if (!update_version_tag_valid($tag)) {
        throw new RuntimeException('That version tag is not valid.');
    }

    $stash = update_stash_new();

    try {
        update_github_download($tag, $stash['dir'] . '/update.zip');
        $plan   = update_archive_plan($stash['dir'] . '/update.zip');
        $source = 'GitHub ' . $tag;
        update_stash_write_meta($stash['token'], ['source' => $source, 'tag' => $tag, 'version' => $plan['version']]);
    } catch (Throwable $exception) {
        update_stash_forget($stash['token']);

        throw $exception;
    }

    return ['token' => $stash['token'], 'source' => $source, 'tag' => $tag, 'plan' => $plan];
}
