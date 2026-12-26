<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Manual code updates
|--------------------------------------------------------------------------
|
| An update archive is validated before anything live is touched. Applying one
| replaces only the runtime paths, keeps config/theme/storage, writes a safety
| backup, holds the restore lock and maintenance mode during the swap, and
| rolls the old runtime back when a move fails.
|
*/

require __DIR__ . '/bootstrap.php';
test_fresh_database();

function update_test_dir(string $name): string
{
    $dir = test_tmp_root() . '/update-' . $name . '-' . bin2hex(random_bytes(4));

    if (!mkdir($dir, 0775, true) && !is_dir($dir)) {
        throw new RuntimeException('Could not create the update fixture.');
    }

    return $dir;
}

/**
 * @param array<string, string> $files
 */
function update_test_write_files(string $root, array $files): void
{
    foreach ($files as $name => $content) {
        $path = $root . '/' . $name;
        $dir  = dirname($path);

        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new RuntimeException('Could not create the update fixture directories.');
        }

        file_put_contents($path, $content);
    }
}

function update_test_zip(array $files, array $symlinks = [], array $modes = []): string
{
    $path = test_tmp_root() . '/update-test-' . bin2hex(random_bytes(4)) . '.zip';
    $zip  = new ZipArchive();

    if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        throw new RuntimeException('Could not create the update test archive.');
    }

    foreach ($files as $name => $content) {
        $name = (string) $name;
        $zip->addFromString($name, (string) $content);

        if (isset($modes[$name])) {
            $zip->setExternalAttributesName(
                $name,
                ZipArchive::OPSYS_UNIX,
                (0100000 | (int) $modes[$name]) << 16
            );
        }
    }

    foreach ($symlinks as $name => $target) {
        $zip->addFromString((string) $name, (string) $target);
        $zip->setExternalAttributesName((string) $name, ZipArchive::OPSYS_UNIX, 0120000 << 16);
    }

    $zip->close();

    return $path;
}

/**
 * A minimal stored zip, used to include duplicate entry names.
 *
 * @param list<array{0: string, 1: string}> $entries
 */
function update_test_raw_zip(array $entries): string
{
    $body    = '';
    $central = '';

    foreach ($entries as [$name, $data]) {
        $name = (string) $name;
        $data = (string) $data;
        $crc  = crc32($data);
        $size = strlen($data);
        $at   = strlen($body);
        $body .= pack('VvvvvvVVVvv', 0x04034b50, 20, 0, 0, 0, 0, $crc, $size, $size, strlen($name), 0)
            . $name . $data;
        $central .= pack('VvvvvvvVVVvvvvvVV', 0x02014b50, 20, 20, 0, 0, 0, 0, $crc, $size, $size, strlen($name), 0, 0, 0, 0, 0, $at)
            . $name;
    }

    $count = count($entries);

    return $body . $central . pack('VvvvvVVv', 0x06054b50, 0, 0, $count, $count, strlen($central), strlen($body), 0);
}

/**
 * @return array<string, string>
 */
function update_test_archive(string $prefix = '', string $version = '0.2.0'): array
{
    return [
        $prefix . 'index.php'                  => "<?php // new index\n",
        $prefix . 'core/runtime.php'           => "<?php // new core\n",
        $prefix . 'admin/runtime.php'          => "<?php // new admin\n",
        $prefix . 'bin/runner.php'             => "<?php // new runner\n",
        $prefix . 'config.example.php'         => "<?php return [];\n",
        $prefix . 'VERSION'                    => $version . "\n",
        $prefix . '.htaccess'                  => "RewriteEngine On\n",
        $prefix . 'deploy/caddy/site.caddy'    => "# new caddy\n",
        $prefix . 'deploy/nginx/micro-cms.nginx' => "# new nginx\n",
    ];
}

function update_test_site(string $name): string
{
    $dir = update_test_dir($name);

    update_test_write_files($dir, [
        'index.php'               => "<?php // old index\n",
        'core/old.php'            => "<?php // old core\n",
        'admin/old.php'           => "<?php // old admin\n",
        'bin/runner.php'          => "<?php // old runner\n",
        'config.example.php'      => "<?php // old example\n",
        'VERSION'                 => "0.0.0\n",
        '.htaccess'               => "RewriteEngine On\n# old\n",
        'deploy/caddy/site.caddy' => "# old caddy\n",
        'deploy/nginx/micro-cms.nginx' => "# old nginx\n",
        'theme/theme.php'         => "<?php // kept theme\n",
        'config.php'              => "<?php // kept config\n",
        'storage/marker.txt'      => "kept storage\n",
        'extra-root.txt'          => "kept root file\n",
    ]);

    return $dir;
}

function update_test_error(callable $callback): string
{
    try {
        $callback();
    } catch (Throwable $exception) {
        return $exception->getMessage();
    }

    return '';
}

function update_test_clean_backups(): void
{
    foreach (backup_local_list() as $backup) {
        @unlink($backup['path']);
    }
}

function update_test_cleanup(string $dir, array $files = []): void
{
    foreach ($files as $file) {
        @unlink((string) $file);
    }

    if (is_dir($dir)) {
        restore_remove_path($dir);
    }

    update_test_clean_backups();
    set_setting('maintenance_mode', false);
}

t('root and repository source archives validate and list the runtime paths', function () {
    $rootFiles = update_test_archive('');
    $rootFiles['README.md'] = 'docs';
    $rootZip = update_test_zip($rootFiles);

    $folderFiles = array_merge(
        update_test_archive('micro-cms-0.2.0/'),
        [
            'micro-cms-0.2.0/README.md'              => 'docs',
            'micro-cms-0.2.0/tests/demo.test.php'    => "<?php\n",
            'micro-cms-0.2.0/.github/workflows/ci.yml' => "name: ci\n",
            'micro-cms-0.2.0/theme/theme.php'        => "<?php // upstream theme\n",
        ]
    );
    $folderZip = update_test_zip($folderFiles);

    $noDeploy = update_test_archive('');
    unset($noDeploy['deploy/caddy/site.caddy'], $noDeploy['deploy/nginx/micro-cms.nginx']);
    $noDeployZip = update_test_zip($noDeploy);

    try {
        $plan = update_archive_plan($rootZip);
        assert_eq('0.2.0', $plan['version']);
        assert_eq('', $plan['prefix']);
        assert_eq(
            ['index.php', 'core', 'admin', 'bin', 'config.example.php', 'VERSION', '.htaccess', 'deploy/caddy', 'deploy/nginx'],
            $plan['replace']
        );
        assert_true(isset($plan['entries']['index.php']), 'the runtime files are selected');
        assert_false(isset($plan['entries']['README.md']), 'repository extras are ignored');

        $plan = update_archive_plan($folderZip);
        assert_eq('0.2.0', $plan['version']);
        assert_eq('micro-cms-0.2.0/', $plan['prefix']);
        assert_true(isset($plan['entries']['core/runtime.php']), 'the folder is stripped before validation');
        assert_false(isset($plan['entries']['README.md']));
        assert_false(isset($plan['entries']['theme/theme.php']));
        assert_false(isset($plan['entries']['.github/workflows/ci.yml']));

        $plan = update_archive_plan($noDeployZip);
        assert_false(in_array('deploy/caddy', $plan['replace'], true), 'Caddy files are replaced only when present');
        assert_false(in_array('deploy/nginx', $plan['replace'], true), 'Nginx files are replaced only when present');
    } finally {
        @unlink($rootZip);
        @unlink($folderZip);
        @unlink($noDeployZip);
    }
});

t('update archive validation refuses missing or invalid VERSION, unsafe paths, links, duplicates and conflicts', function () {
    $files = update_test_archive('');
    $zips  = [];

    try {
        $noVersion = $files;
        unset($noVersion['VERSION']);
        $zip = update_test_zip($noVersion);
        $zips[] = $zip;
        assert_contains('no VERSION', update_test_error(fn() => update_archive_plan($zip)));

        $badVersion = $files;
        $badVersion['VERSION'] = "not-a-version\n";
        $zip = update_test_zip($badVersion);
        $zips[] = $zip;
        assert_contains('invalid VERSION', update_test_error(fn() => update_archive_plan($zip)));

        $missing = $files;
        unset($missing['index.php']);
        $zip = update_test_zip($missing);
        $zips[] = $zip;
        $missingError = update_test_error(fn() => update_archive_plan($zip));
        assert_contains('missing required files', $missingError);
        assert_contains('index.php', $missingError);

        $zip = update_test_zip($files + ['../evil.php' => 'x']);
        $zips[] = $zip;
        assert_contains('unsafe path', update_test_error(fn() => update_archive_plan($zip)));

        $zip = update_test_zip($files, ['core/link.php' => 'index.php']);
        $zips[] = $zip;
        assert_contains('symbolic link', update_test_error(fn() => update_archive_plan($zip)));

        $entries = [];

        foreach ($files as $name => $content) {
            $entries[] = [$name, $content];
        }

        $entries[] = ['index.php', "<?php // duplicate\n"];
        $zip = test_tmp_root() . '/update-duplicate-' . bin2hex(random_bytes(4)) . '.zip';
        file_put_contents($zip, update_test_raw_zip($entries));
        $zips[] = $zip;
        assert_contains('duplicate', update_test_error(fn() => update_archive_plan($zip)));

        $zip = update_test_zip($files + ['core/runtime.php/inside.php' => 'x']);
        $zips[] = $zip;
        assert_contains('conflicting entries', update_test_error(fn() => update_archive_plan($zip)));
    } finally {
        foreach ($zips as $zip) {
            @unlink($zip);
        }
    }
});

t('an update replaces only the runtime paths and records the outcome', function () {
    $site = update_test_site('apply');
    $now  = strtotime('2026-12-26 16:00:00 UTC');
    $zip  = update_test_zip(
        array_merge(
            update_test_archive('micro-cms-0.2.0/'),
            [
                'micro-cms-0.2.0/README.md'       => 'docs',
                'micro-cms-0.2.0/theme/theme.php' => "<?php // upstream theme\n",
            ]
        ),
        [],
        ['micro-cms-0.2.0/bin/runner.php' => 0755]
    );

    update_test_clean_backups();
    set_setting('maintenance_mode', false);

    $cacheFile = STORAGE_PATH . '/cache/update-test.html';
    file_put_contents($cacheFile, 'cached page');

    $during = [];
    $mover  = static function (string $from, string $to) use (&$during): bool {
        $during[] = maintenance_mode_enabled();

        return @rename($from, $to);
    };

    try {
        $result = update_apply($zip, 'GitHub v0.2.0', $now, $site, $mover);

        assert_eq('0.0.0', $result['old']);
        assert_eq('0.2.0', $result['new']);
        assert_eq(backup_local_filename($now), $result['safety']);
        assert_true(backup_local_path(backup_local_filename($now)) !== null, 'the safety backup is in Local backups');

        assert_eq("<?php // new index\n", file_get_contents($site . '/index.php'));
        assert_eq("0.2.0\n", file_get_contents($site . '/VERSION'));
        assert_true(is_file($site . '/core/runtime.php'), 'the new core files are in place');
        assert_false(is_file($site . '/core/old.php'), 'the old core directory was replaced');
        assert_true(is_file($site . '/admin/runtime.php'));
        assert_false(is_file($site . '/admin/old.php'));
        assert_true(is_executable($site . '/bin/runner.php'), 'the new file keeps its executable bit');
        assert_eq("# new caddy\n", file_get_contents($site . '/deploy/caddy/site.caddy'));
        assert_eq("# new nginx\n", file_get_contents($site . '/deploy/nginx/micro-cms.nginx'));

        assert_eq("<?php // kept config\n", file_get_contents($site . '/config.php'), 'config.php is kept');
        assert_eq("kept storage\n", file_get_contents($site . '/storage/marker.txt'), 'storage/ is kept');
        assert_eq("<?php // kept theme\n", file_get_contents($site . '/theme/theme.php'), 'theme/ is kept');
        assert_eq("kept root file\n", file_get_contents($site . '/extra-root.txt'), 'unrelated root files are kept');
        assert_false(is_file($site . '/README.md'), 'repository extras are not written');

        assert_true($during !== [] && !in_array(false, $during, true), 'maintenance mode covered the swap');
        assert_false(maintenance_mode_enabled(), 'the previous maintenance state is restored');
        assert_false(is_file($cacheFile), 'the HTML cache is cleared');
        assert_eq([], glob($site . '/.update-*') ?: [], 'the staging workspace is removed');

        $row = db()->query("
            SELECT summary, meta
            FROM activity_log
            WHERE action = 'update.applied'
            ORDER BY id DESC
            LIMIT 1
        ")->fetch(PDO::FETCH_ASSOC);

        assert_true(is_array($row), 'the update is audited');
        assert_contains('0.0.0', (string) $row['summary']);
        assert_contains('0.2.0', (string) $row['summary']);
    } finally {
        update_test_cleanup($site, [$zip, $cacheFile]);
    }
});

t('a failed move puts the old runtime back', function () {
    $site = update_test_site('rollback');
    $now  = strtotime('2026-12-26 17:00:00 UTC');
    $zip  = update_test_zip(update_test_archive(''));

    update_test_clean_backups();
    set_setting('maintenance_mode', false);

    $calls = 0;
    $mover = static function (string $from, string $to) use (&$calls): bool {
        $calls++;

        if ($calls === 10) {
            return false;
        }

        return @rename($from, $to);
    };

    try {
        $error = update_test_error(fn() => update_apply($zip, 'Uploaded archive', $now, $site, $mover));

        assert_contains('could not be placed', $error);
        assert_contains('old index', file_get_contents($site . '/index.php'));
        assert_true(is_file($site . '/core/old.php'), 'the old core files are back');
        assert_false(is_file($site . '/core/runtime.php'), 'the new core files were removed');
        assert_contains('old caddy', file_get_contents($site . '/deploy/caddy/site.caddy'));
        assert_contains('old nginx', file_get_contents($site . '/deploy/nginx/micro-cms.nginx'));
        assert_false(maintenance_mode_enabled(), 'maintenance mode is restored after a rollback');
        assert_true(backup_local_path(backup_local_filename($now)) !== null, 'the safety backup remains available');
        assert_eq([], glob($site . '/.update-*') ?: [], 'the workspace is cleaned after a successful rollback');
    } finally {
        update_test_cleanup($site, [$zip]);
    }
});

t('a failed rollback keeps the old files and names the recovery paths', function () {
    $site = update_test_site('rollback-fail');
    $now  = strtotime('2026-12-26 17:30:00 UTC');
    $zip  = update_test_zip(update_test_archive(''));

    update_test_clean_backups();
    set_setting('maintenance_mode', false);

    $calls = 0;
    $mover = static function (string $from, string $to) use (&$calls): bool {
        $calls++;

        if ($calls === 10 || $calls === 11) {
            return false;
        }

        return @rename($from, $to);
    };

    try {
        $error = update_test_error(fn() => update_apply($zip, 'Uploaded archive', $now, $site, $mover));

        assert_contains('could not be fully restored', $error);
        assert_contains('safety backup', $error);
        assert_contains('maintenance mode is still on', $error);
        assert_true(maintenance_mode_enabled(), 'the site stays closed for manual recovery');
        assert_true(backup_local_path(backup_local_filename($now)) !== null, 'the safety backup is kept');

        $work = glob($site . '/.update-*') ?: [];
        assert_true($work !== [], 'the workspace with the old files is kept');
        assert_true(is_file($work[0] . '/old/deploy/nginx/micro-cms.nginx'), 'an unrestored Nginx path is still there');
    } finally {
        update_test_cleanup($site, [$zip]);
    }
});

t('an update cannot overlap a restore', function () {
    $site = update_test_site('locked');
    $now  = strtotime('2026-12-26 18:00:00 UTC');
    $zip  = update_test_zip(update_test_archive(''));

    update_test_clean_backups();
    set_setting('maintenance_mode', false);

    $lock = restore_lock_acquire();

    try {
        assert_true(is_resource($lock), 'the test holds the restore lock');

        $error = update_test_error(fn() => update_apply($zip, 'Uploaded archive', $now, $site));

        assert_contains('Another update or restore', $error);
        assert_contains('old index', file_get_contents($site . '/index.php'));
        assert_true(backup_local_path(backup_local_filename($now)) === null, 'no safety backup was started');
        assert_false(maintenance_mode_enabled());
    } finally {
        restore_lock_release($lock);
        update_test_cleanup($site, [$zip]);
    }
});

t('an invalid update archive never touches the live site', function () {
    $site = update_test_site('invalid');
    $now  = strtotime('2026-12-26 19:00:00 UTC');
    $zip  = update_test_zip(['VERSION' => "0.2.0\n"]);

    update_test_clean_backups();
    set_setting('maintenance_mode', false);

    try {
        $error = update_test_error(fn() => update_apply($zip, 'Uploaded archive', $now, $site));

        assert_contains('missing required files', $error);
        assert_contains('old index', file_get_contents($site . '/index.php'));
        assert_true(is_file($site . '/core/old.php'));
        assert_false(maintenance_mode_enabled());
        assert_true(backup_local_path(backup_local_filename($now)) === null, 'no backup was made before validation');
        assert_eq([], glob($site . '/.update-*') ?: []);
    } finally {
        update_test_cleanup($site, [$zip]);
    }
});

t('the GitHub tag resolver keeps only version tags, newest first', function () {
    $tags = update_github_version_tags([
        ['name' => 'v0.2.0'],
        ['name' => 'main'],
        ['name' => 'v0.10.0'],
        ['name' => '0.1.0'],
        ['name' => 'v1.0.0-beta.1'],
        ['name' => 'v0.2.0'],
        ['name' => 'nightly'],
        'v0.3.0',
    ]);

    assert_eq(['v1.0.0-beta.1', 'v0.10.0', 'v0.3.0', 'v0.2.0', '0.1.0'], $tags);
    assert_true(update_version_tag_valid('v1.2.3'));
    assert_false(update_version_tag_valid('main'));
    assert_false(update_version_tag_valid('v1.2'));

    assert_contains(
        'not valid',
        update_test_error(fn() => update_github_download('main', test_tmp_root() . '/update-invalid-tag.zip')),
        'a non-version tag is refused before any download'
    );
});

t('update upload tokens cannot escape the import stash', function () {
    assert_eq(null, update_stash_path('../../config.php'));

    $stash = update_stash_new();

    try {
        file_put_contents($stash['dir'] . '/update.zip', 'not a zip');
        update_stash_write_meta($stash['token'], ['source' => 'Demo archive', 'tag' => '', 'version' => '0.2.0']);

        assert_eq($stash['dir'] . '/update.zip', update_stash_path($stash['token']));
        assert_eq('Demo archive', update_stash_meta($stash['token'])['source']);
    } finally {
        update_stash_forget($stash['token']);
    }

    assert_eq(null, update_stash_path($stash['token']), 'a forgotten stash is gone');
});

exit(test_summary());
