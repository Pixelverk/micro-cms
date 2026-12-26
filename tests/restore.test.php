<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Restore data
|--------------------------------------------------------------------------
|
| The archive is inspected before any live file is touched. Only the database,
| media library, sitemap and migration marker are swapped; code, theme and
| config.php stay untouched. A safety backup is made first, and a lock stops a
| second restore from running at the same time.
|
*/

require __DIR__ . '/bootstrap.php';
test_fresh_database();

function restore_test_clean(): void
{
    foreach (backup_local_list() as $backup) {
        @unlink($backup['path']);
    }

    @unlink(backup_state_path());
    @unlink(STORAGE_PATH . '/.backup-check');
    @unlink(restore_lock_path());

    foreach (glob(STORAGE_PATH . '/.restore-*') ?: [] as $path) {
        if (is_dir($path) && !is_link($path)) {
            restore_remove_path($path);
        } else {
            @unlink($path);
        }
    }
}

function restore_test_zip(array $files, array $symlinks = []): string
{
    $path = test_tmp_root() . '/restore-test-' . bin2hex(random_bytes(4)) . '.zip';
    $zip  = new ZipArchive();

    if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        throw new RuntimeException('Could not create the test archive.');
    }

    foreach ($files as $name => $content) {
        $zip->addFromString((string) $name, (string) $content);
    }

    foreach ($symlinks as $name => $target) {
        $zip->addFromString((string) $name, (string) $target);
        $zip->setExternalAttributesName((string) $name, ZipArchive::OPSYS_UNIX, 0120000 << 16);
    }

    $zip->close();

    return $path;
}

function restore_test_error(callable $callback): string
{
    try {
        $callback();
    } catch (Throwable $exception) {
        return $exception->getMessage();
    }

    return '';
}

t('restore archive validation refuses malformed, traversal and unsupported entries', function () {
    if (!class_exists('ZipArchive')) {
        return;
    }

    restore_test_clean();
    $tempFiles = [];
    $backup    = '';

    try {
        $name   = backup_local_create(strtotime('2026-12-26 15:00:00 UTC'));
        $backup = backup_local_path($name);

        assert_true($backup !== null, 'a real backup is created');
        $plan = restore_archive_plan($backup);
        assert_eq('storage/data.sqlite', $plan['database']);
        assert_true(count($plan['media']) > 0, 'the backup media files are part of the plan');
        restore_validate_archive($backup);

        $text = test_tmp_root() . '/restore-test-' . bin2hex(random_bytes(4)) . '.txt';
        file_put_contents($text, 'not a zip');
        $tempFiles[] = $text;
        assert_contains('readable backup archive', restore_test_error(fn() => restore_archive_plan($text)));

        $missing = restore_test_zip(['theme/layouts/default.php' => '<?php']);
        $tempFiles[] = $missing;
        assert_contains(
            'no readable database snapshot',
            restore_test_error(fn() => restore_archive_plan($missing))
        );

        $badDb = restore_test_zip(['storage/data.sqlite' => 'not a database']);
        $tempFiles[] = $badDb;
        assert_contains(
            'no readable database snapshot',
            restore_test_error(fn() => restore_validate_archive($badDb))
        );

        $corrupt = test_tmp_root() . '/restore-corrupt-' . bin2hex(random_bytes(4)) . '.zip';
        $tempFiles[] = $corrupt;
        $zip = new ZipArchive();

        if ($zip->open($corrupt, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('could not create the corrupt test archive');
        }

        $mediaContent = bin2hex(random_bytes(64));
        $zip->addFile(STORAGE_PATH . '/data.sqlite', 'storage/data.sqlite');
        $zip->addFromString('storage/media/corrupt.jpg', $mediaContent);

        if ($zip->setCompressionName('storage/media/corrupt.jpg', ZipArchive::CM_STORE) !== true) {
            throw new RuntimeException('could not store the corrupt test media entry');
        }

        $zip->close();
        $raw = file_get_contents($corrupt);
        $position = is_string($raw) ? strpos($raw, $mediaContent) : false;

        if ($position === false) {
            throw new RuntimeException('could not locate the stored test media entry');
        }

        $raw[$position] = $raw[$position] === '0' ? '1' : '0';
        file_put_contents($corrupt, $raw);
        assert_contains(
            'could not be extracted',
            restore_test_error(fn() => restore_validate_archive($corrupt))
        );

        $verify = test_tmp_root() . '/restore-verify-' . bin2hex(random_bytes(4)) . '.bin';
        $tempFiles[] = $verify;
        $verifyContent = 'verify-me';
        file_put_contents($verify, $verifyContent);
        assert_contains(
            'malformed or incomplete',
            restore_test_error(fn() => restore_verify_extracted($verify, 0, strlen($verifyContent)))
        );
        assert_contains(
            'malformed or incomplete',
            restore_test_error(fn() => restore_verify_extracted($verify, crc32($verifyContent), strlen($verifyContent) + 1))
        );
        restore_verify_extracted($verify, crc32($verifyContent), strlen($verifyContent));

        $unsafe = restore_test_zip(['storage/data.sqlite' => 'x', '../evil.txt' => 'x']);
        $tempFiles[] = $unsafe;
        assert_contains(
            'unsafe path',
            restore_test_error(fn() => restore_archive_plan($unsafe))
        );

        $link = restore_test_zip(
            ['storage/data.sqlite' => 'x'],
            ['storage/media/link.jpg' => 'target']
        );
        $tempFiles[] = $link;
        assert_contains(
            'symbolic link',
            restore_test_error(fn() => restore_archive_plan($link))
        );

        $storage = restore_test_zip([
            'storage/data.sqlite' => 'x',
            'storage/cache/evil.html' => 'x',
        ]);
        $tempFiles[] = $storage;
        assert_contains(
            'unsupported storage',
            restore_test_error(fn() => restore_archive_plan($storage))
        );

        $media = restore_test_zip([
            'storage/data.sqlite' => 'x',
            'storage/media/evil.php' => 'x',
        ]);
        $tempFiles[] = $media;
        assert_contains(
            'unsupported media',
            restore_test_error(fn() => restore_archive_plan($media))
        );

        $root = restore_test_zip(['storage/data.sqlite' => 'x', 'evil.php' => 'x']);
        $tempFiles[] = $root;
        assert_contains(
            'unsupported entry',
            restore_test_error(fn() => restore_archive_plan($root))
        );
    } finally {
        foreach ($tempFiles as $file) {
            @unlink($file);
        }

        if ($backup !== '') {
            @unlink($backup);
        }

        restore_test_clean();
    }
});

t('restore_apply() returns the data and media and leaves code and config alone', function () {
    if (!zip_available()) {
        return;
    }

    restore_test_clean();

    $contentId = 0;
    $source    = '';
    $tampered  = '';
    $evilName  = 'restore-evil-' . bin2hex(random_bytes(4)) . '.php';
    $evilPath  = CMS_PATH . '/core/' . $evilName;
    $mediaPath = STORAGE_PATH . '/media/restore-test.jpg';
    $newMedia  = STORAGE_PATH . '/media/restore-new.jpg';
    $cacheFile = cache_file_for('restore-test');
    $sessionDir = defined('CMS_SESSION_PATH') ? CMS_SESSION_PATH : STORAGE_PATH . '/sessions';
    $sessionFile = $sessionDir . '/sess_restoretest';
    $sitemapPath = STORAGE_PATH . '/sitemap.xml';
    $markerPath  = STORAGE_PATH . '/.migrations';
    $oldSitemap  = is_file($sitemapPath) ? file_get_contents($sitemapPath) : null;
    $oldMarker   = is_file($markerPath) ? file_get_contents($markerPath) : null;
    $themeHash   = md5_file(CMS_PATH . '/theme/layouts/default.php');
    $configHash  = md5_file(config_file_path());

    try {
        $contentId = seed_content([
            'slug'         => 'restore-original',
            'title'        => 'Original restore content',
            'status'       => 'published',
            'published_at' => time() - 10,
        ]);
        file_put_contents($mediaPath, 'original-media');

        $backupTs = strtotime('2026-12-26 16:00:00 UTC');
        $name     = backup_local_create($backupTs);
        $source   = backup_local_path($name);
        $archive  = $source;

        if (class_exists('ZipArchive')) {
            $tampered = test_tmp_root() . '/restore-tampered-' . bin2hex(random_bytes(4)) . '.zip';
            copy($source, $tampered);
            $zip = new ZipArchive();

            if ($zip->open($tampered) === true) {
                $zip->addFromString('core/' . $evilName, '<?php // archive-only code');
                $zip->close();
                $archive = $tampered;
            }
        }

        db()->prepare('UPDATE content SET title = ? WHERE id = ?')->execute(['Changed title', $contentId]);
        file_put_contents($mediaPath, 'changed-media');
        file_put_contents($newMedia, 'new-media');
        file_put_contents($sitemapPath, 'changed-sitemap');
        file_put_contents($markerPath, 'changed-marker');
        file_put_contents($cacheFile, 'cached');
        file_put_contents($sessionFile, 'session');

        $restoreTs = $backupTs + 3600;
        $result    = restore_apply($archive, $restoreTs);

        assert_true(
            is_file(backup_directory() . '/' . backup_local_filename($restoreTs)),
            'a local safety backup is kept'
        );
        assert_true(is_file($source), 'the source backup is still there');
        assert_true(isset($result['safety']), 'the safety backup is reported');

        assert_false(is_file(STORAGE_PATH . '/data.sqlite-wal'), 'the restored database has no old WAL');
        assert_false(is_file(STORAGE_PATH . '/data.sqlite-shm'), 'the restored database has no old SHM');
        assert_false(is_file($cacheFile), 'the page cache is cleared');
        assert_false(is_file($sessionFile), 'session files are cleared');
        assert_eq('original-media', file_get_contents($mediaPath), 'the media file is restored');
        assert_false(is_file($newMedia), 'a post-backup media file is removed');
        assert_eq($oldSitemap, is_file($sitemapPath) ? file_get_contents($sitemapPath) : null, 'the sitemap is restored');
        assert_eq($oldMarker, is_file($markerPath) ? file_get_contents($markerPath) : null, 'the migration marker is restored');
        assert_eq($themeHash, md5_file(CMS_PATH . '/theme/layouts/default.php'), 'theme files are untouched');
        assert_eq($configHash, md5_file(config_file_path()), 'config.php is untouched');
        assert_false(is_file($evilPath), 'a code entry in the archive is not written');

        assert_eq(
            'Original restore content',
            db()->query('SELECT title FROM content WHERE id = ' . (int) $contentId)->fetchColumn(),
            'the database is restored'
        );
        assert_eq([], glob(STORAGE_PATH . '/.restore-*') ?: [], 'temporary workspaces are removed');
    } finally {
        if ($contentId > 0) {
            try {
                db()->prepare('DELETE FROM content WHERE id = ?')->execute([$contentId]);
            } catch (Throwable $exception) {
            }
        }

        @unlink($mediaPath);
        @unlink($newMedia);
        @unlink($cacheFile);
        @unlink($sessionFile);
        @unlink($evilPath);

        if ($oldSitemap === null) {
            @unlink($sitemapPath);
        } else {
            file_put_contents($sitemapPath, $oldSitemap);
        }

        if ($oldMarker === null) {
            @unlink($markerPath);
        } else {
            file_put_contents($markerPath, $oldMarker);
        }

        if ($tampered !== '') {
            @unlink($tampered);
        }

        restore_test_clean();
    }
});

t('restore_apply() refuses a second restore while the lock is held', function () {
    if (!zip_available()) {
        return;
    }

    restore_test_clean();
    $lock = restore_lock_acquire();
    $backup = '';

    try {
        assert_true(is_resource($lock), 'the test can take the restore lock');
        $name   = backup_local_create(strtotime('2026-12-26 17:00:00 UTC'));
        $backup = backup_local_path($name);
        assert_true($backup !== null);

        $message = restore_test_error(fn() => restore_apply($backup));
        assert_contains('Another restore', $message);
    } finally {
        restore_lock_release($lock);
        if ($backup !== '') {
            @unlink($backup);
        }
        restore_test_clean();
    }
});

t('restore upload tokens resolve only inside the imports stash', function () {
    restore_test_clean();
    $token = bin2hex(random_bytes(12));
    $dir   = STORAGE_PATH . '/imports/' . $token;

    @mkdir($dir, 0775, true);
    file_put_contents($dir . '/restore.zip', 'zip');

    try {
        assert_eq($dir . '/restore.zip', restore_stash_path($token), 'the stashed archive resolves');
        assert_eq(null, restore_stash_path('../' . $token), 'a path is not a token');
        restore_stash_forget($token);
        assert_false(is_dir($dir), 'forgetting removes the stash');
    } finally {
        @unlink($dir . '/restore.zip');
        @rmdir($dir);
        restore_test_clean();
    }
});

exit(test_summary());
