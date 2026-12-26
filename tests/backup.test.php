<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Backup
|--------------------------------------------------------------------------
|
| backup_build() zips the whole site — the code, the database, the media
| library, the sitemap and the migration marker — laid out the way the install
| is, with config.php's form secret removed and the regenerable cache, the
| logs, the sessions, the import stash and the test suite left out. The backend
| is ZipArchive when present, otherwise the PharData fallback; neither exists on
| some hosts. Scheduled local backups reuse the builder and keep a bounded set
| of timestamped archives under storage/backups/.
|
*/

require __DIR__ . '/bootstrap.php';
test_fresh_database();

function backup_test_clear_local(): void
{
    foreach (backup_local_list() as $backup) {
        @unlink($backup['path']);
    }

    @unlink(backup_state_path());
    @unlink(STORAGE_PATH . '/.backup-check');
}

function backup_test_restore_setting(string $key, mixed $value): void
{
    if ($value === null) {
        db()->prepare("DELETE FROM settings WHERE `key` = :key")->execute(['key' => $key]);
    } else {
        set_setting($key, $value);
    }

    load_settings(true);
}

t('backup_build() refuses clearly when no zip backend is available', function () {
    if (zip_available()) {
        return; // a backend exists, so the guard does not apply
    }

    try {
        backup_build();
    } catch (RuntimeException $exception) {
        assert_contains('zip', strtolower($exception->getMessage()));
        return;
    }

    throw new RuntimeException('expected backup_build() to refuse without a zip backend');
});

t('the entry list is the install, without the host state', function () {
    file_put_contents(STORAGE_PATH . '/media/backup-test.txt', 'media file');
    @mkdir(backup_directory(), 0775, true);
    $localBackup = backup_directory() . '/site-backup-20260101-000000.zip';
    file_put_contents($localBackup, 'previous local backup');

    try {
        $entries = backup_entries(STORAGE_PATH . '/data.sqlite');
        $names   = array_column($entries, 'name');
        $all     = implode("\n", $names);

        // The code, so the archive runs on the new host.
        foreach ([
            'index.php',
            '.htaccess',
            'core/modules/operations/export.php',
            'admin/utilities.php',
            'admin/assets/style.css',
            'theme/components/hero-section.php',
        ] as $expected) {
            assert_true(in_array($expected, $names, true), "{$expected} is in the archive");
        }

        // The data and the readme.
        foreach (['storage/data.sqlite', 'storage/media/backup-test.txt', 'BACKUP-README.txt'] as $expected) {
            assert_true(in_array($expected, $names, true), "{$expected} is in the archive");
        }

        assert_contains('Micro CMS - whole-site backup', (string) end($entries)['content'], 'the readme travels with it');

        // Nothing that belongs to the host it came from.
        foreach (['tests/', '.git/', 'storage/cache/', 'storage/logs/', 'storage/sessions/', 'storage/imports/', 'storage/backups/'] as $absent) {
            assert_not_contains($absent, $all, "{$absent} is not in the archive");
        }

        assert_not_contains('backup-data.sqlite', $all, 'the temporary snapshot is not inside the archive');
    } finally {
        @unlink(STORAGE_PATH . '/media/backup-test.txt');
        @unlink($localBackup);
    }
});

t('config.php travels without its signing secrets and with nothing else changed', function () {
    $scratch = test_tmp_root() . '/backup-config';
    @mkdir($scratch, 0777, true);

    // The test config's secrets, written the way an install would hold them.
    $secret    = (string) config('security.form_secret');
    $ssoSecret = (string) config('security.sso_secret');

    assert_true($secret !== '', 'the test install configures a form secret');
    assert_true($ssoSecret !== '', 'the test install configures an SSO secret');

    $path = $scratch . '/config.php';
    file_put_contents($path, "<?php\nreturn [\n    // Kept comments stay.\n    'security' => [\n        'form_secret' => '{$secret}',\n        'sso_secret' => '{$ssoSecret}',\n        'login_max_attempts' => 5,\n    ],\n];\n");

    $scrubbed = backup_config_contents($path);

    assert_contains("'form_secret' => null", $scrubbed, 'the form secret is replaced with null');
    assert_contains("'sso_secret' => null", $scrubbed, 'the SSO secret is replaced with null');
    assert_contains('Kept comments stay', $scrubbed, 'everything else is left alone');
    assert_not_contains($secret, $scrubbed, 'the form secret is gone');
    assert_not_contains($ssoSecret, $scrubbed, 'the SSO secret is gone');

    // A secret that is not a literal in the file is not in the archive to begin
    // with, so the file passes through unchanged.
    $fromEnvironment = $scratch . '/config-env.php';
    file_put_contents($fromEnvironment, "<?php\nreturn ['security' => ['form_secret' => getenv('CMS_FORM_SECRET') ?: null]];\n");

    assert_eq(
        (string) file_get_contents($fromEnvironment),
        backup_config_contents($fromEnvironment),
        'a secret that is read, not written, is left alone'
    );

    // A secret left somewhere the rewrite cannot reach is refused rather than
    // shipped: an archive in a cloud folder must not carry it in a comment.
    $stubborn = $scratch . '/config-stubborn.php';
    file_put_contents($stubborn, "<?php\n// generated with the form secret '{$secret}'\nreturn ['security' => ['form_secret' => null]];\n");

    try {
        try {
            backup_config_contents($stubborn);
        } catch (RuntimeException $exception) {
            assert_contains('form secret', $exception->getMessage());
            return; // the cleanup below still runs
        }

        throw new RuntimeException('expected an unremovable secret to be refused');
    } finally {
        @unlink($path);
        @unlink($fromEnvironment);
        @unlink($stubborn);
        @rmdir($scratch);
    }
});

t('backup_build() packages the site and leaves the host state out', function () {
    if (!zip_available()) {
        return; // covered by the guard test above
    }

    // Give the archive something to carry, and host state it must ignore.
    file_put_contents(STORAGE_PATH . '/media/backup-test.txt', 'media file');
    file_put_contents(STORAGE_PATH . '/sitemap.xml', '<urlset></urlset>');
    cache_write('backup-test', '<html>cached</html>');
    @mkdir(STORAGE_PATH . '/imports', 0777, true);
    file_put_contents(STORAGE_PATH . '/imports/backup-test.json', '{}');
    @mkdir(backup_directory(), 0775, true);
    $localBackup = backup_directory() . '/site-backup-20260101-000000.zip';
    file_put_contents($localBackup, 'previous local backup');

    $archive = backup_build();

    assert_true(is_file($archive), 'an archive is written');

    $names = zip_entry_names($archive);
    $all   = implode("\n", $names);

    foreach ([
        'index.php',
        'core/modules/operations/export.php',
        'theme/components/hero-section.php',
        'storage/data.sqlite',
        'storage/media/backup-test.txt',
        'storage/sitemap.xml',
        'config.php',
        'BACKUP-README.txt',
    ] as $expected) {
        assert_true(in_array($expected, $names, true), "{$expected} is included");
    }

    foreach (['tests/', '.git/', 'storage/cache', 'storage/logs', 'storage/sessions', 'storage/imports', 'storage/backups'] as $absent) {
        assert_not_contains($absent, $all, "{$absent} is not included");
    }

    assert_not_contains('backup-data.sqlite', $all, 'the temporary copy is not inside the archive');

    @unlink($archive);
    @unlink(STORAGE_PATH . '/media/backup-test.txt');
    @unlink(STORAGE_PATH . '/sitemap.xml');
    @unlink(STORAGE_PATH . '/imports/backup-test.json');
    @rmdir(STORAGE_PATH . '/imports');
    @unlink($localBackup);
    @unlink(cache_file_for('backup-test'));
    @unlink(STORAGE_PATH . '/backup-data.sqlite');
});

t('scheduled backups run on their interval and stop when off', function () {
    if (!zip_available()) {
        return;
    }

    $oldSchedule = get_setting('backup_schedule');
    $oldKeep     = get_setting('backup_keep');
    backup_test_clear_local();
    $base = strtotime('2026-01-02 03:04:05 UTC');

    try {
        save_settings(['backup_schedule' => 'daily', 'backup_keep' => 7]);

        $first = backup_schedule_run($base);

        assert_eq('site-backup-20260102-030405.zip', $first, 'a due backup uses the timestamped name');
        assert_true(backup_local_path((string) $first) !== null, 'the local backup exists');

        $state = backup_state_read();
        assert_eq($base, (int) ($state['attempt_at'] ?? 0), 'the attempt time is recorded');
        assert_true(!empty($state['ok']), 'the attempt is recorded as successful');
        assert_eq($first, $state['file'] ?? null, 'the file is recorded');

        assert_eq(null, backup_schedule_run($base + 86399), 'a daily backup is not due early');
        assert_eq(1, count(backup_local_list()), 'still only one local backup');
        assert_eq(
            'site-backup-20260103-030405.zip',
            backup_schedule_run($base + 86400),
            'the next day is due'
        );

        assert_false(backup_schedule_due(['attempt_at' => $base], $base + 604799, 'weekly'));
        assert_true(backup_schedule_due(['attempt_at' => $base], $base + 604800, 'weekly'));

        save_settings(['backup_schedule' => 'off']);
        assert_eq(null, backup_schedule_run($base + 172800), 'off creates nothing');
        assert_eq(2, count(backup_local_list()), 'existing backups are left alone when off');
    } finally {
        backup_test_clear_local();
        backup_test_restore_setting('backup_schedule', $oldSchedule);
        backup_test_restore_setting('backup_keep', $oldKeep);
    }
});

t('local backups keep only the newest configured number', function () {
    if (!zip_available()) {
        return;
    }

    $oldSchedule = get_setting('backup_schedule');
    $oldKeep     = get_setting('backup_keep');
    backup_test_clear_local();
    $base = strtotime('2026-02-01 00:00:00 UTC');

    try {
        save_settings(['backup_schedule' => 'daily', 'backup_keep' => 2]);

        $first  = backup_schedule_run($base);
        $second = backup_schedule_run($base + 86400);
        $third  = backup_schedule_run($base + 172800);

        assert_true($first !== null && $second !== null && $third !== null, 'three due backups are made');
        assert_eq(
            [$third, $second],
            array_column(backup_local_list(), 'name'),
            'the newest two backups remain'
        );
        assert_eq(null, backup_local_path((string) $first), 'the oldest backup was pruned');
        assert_true(backup_local_path((string) $third) !== null, 'the newest backup is still there');
    } finally {
        backup_test_clear_local();
        backup_test_restore_setting('backup_schedule', $oldSchedule);
        backup_test_restore_setting('backup_keep', $oldKeep);
    }
});

t('the request-triggered backup check respects its marker', function () {
    if (!zip_available()) {
        return;
    }

    $oldSchedule = get_setting('backup_schedule');
    $oldKeep     = get_setting('backup_keep');
    backup_test_clear_local();
    $base = strtotime('2026-03-01 00:00:00 UTC');

    try {
        save_settings(['backup_schedule' => 'daily', 'backup_keep' => 7]);

        backup_schedule_check($base);
        assert_eq(1, count(backup_local_list()), 'the first check creates a backup');

        // Drop the attempt state so only the marker can stop the next pass.
        @unlink(backup_state_path());
        clearstatcache();
        backup_schedule_check($base + 30);
        assert_eq(1, count(backup_local_list()), 'the marker blocks a second check inside the minute');

        clearstatcache();
        backup_schedule_check($base + 60);
        assert_eq(2, count(backup_local_list()), 'the next minute can check again');
    } finally {
        backup_test_clear_local();
        backup_test_restore_setting('backup_schedule', $oldSchedule);
        backup_test_restore_setting('backup_keep', $oldKeep);
    }
});

t('local backup lookups accept only generated basenames', function () {
    backup_test_clear_local();
    @mkdir(backup_directory(), 0775, true);

    $name    = 'site-backup-20260101-000000.zip';
    $path    = backup_directory() . '/' . $name;
    $outside = STORAGE_PATH . '/backup-outside.txt';
    $link    = backup_directory() . '/site-backup-20260102-000000.zip';

    file_put_contents($path, 'zip');
    file_put_contents($outside, 'secret');
    @unlink($link);

    try {
        assert_true(backup_local_path($name) !== null, 'a generated basename resolves');

        foreach ([
            '',
            '../' . $name,
            'sub/' . $name,
            '/' . $name,
            'site-backup-20260101-000000.txt',
            'site-backup-20260101-000000.zip.bak',
            'site-backup-20260101-000000.zip/..',
        ] as $bad) {
            assert_eq(null, backup_local_path($bad), "refuses {$bad}");
        }

        assert_eq(null, backup_local_path('site-backup-20260101-000001.zip'), 'a missing file is not resolved');

        if (@symlink($outside, $link)) {
            assert_eq(null, backup_local_path(basename($link)), 'a symlink is not followed');
        }
    } finally {
        @unlink($path);
        @unlink($link);
        @unlink($outside);
        backup_test_clear_local();
    }
});

exit(test_summary());
