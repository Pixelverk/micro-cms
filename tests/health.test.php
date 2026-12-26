<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Site health
|--------------------------------------------------------------------------
|
| health_checks() is the whole report as data, so it can be verified without
| rendering a page. These checks pin the shape, the required extensions and
| the read-only storage case that started this feature.
|
*/

require __DIR__ . '/bootstrap.php';
test_fresh_database();

t('health_checks() returns a well-formed report', function () {
    $checks = health_checks();

    assert_true(count($checks) > 0, 'there are checks');

    foreach ($checks as $check) {
        assert_true(isset($check['label'], $check['status'], $check['detail']), 'every row has label, status and detail');
        assert_true(in_array($check['status'], ['ok', 'warn', 'fail'], true), "{$check['label']} has a known status");
    }
});

t('the required extensions and writable storage are reported as ok', function () {
    $byLabel = [];

    foreach (health_checks() as $check) {
        $byLabel[$check['label']] = $check['status'];
    }

    assert_eq('ok', $byLabel['Extension: pdo_sqlite'] ?? null, 'pdo_sqlite is required');
    assert_eq('ok', $byLabel['Extension: imagick'] ?? null, 'imagick is required');
    assert_eq('ok', $byLabel['Database'] ?? null, 'the test database is writable');
    assert_eq('ok', $byLabel['storage/'] ?? null, 'the test storage is writable');
    assert_eq('ok', $byLabel['storage/cache/'] ?? null, 'the test cache is writable');
    assert_eq('ok', $byLabel['storage/backups/'] ?? null, 'the local backup directory is writable');
});

t('the theme manifest is reported as healthy', function () {
    $byLabel = [];

    foreach (health_checks() as $check) {
        $byLabel[$check['label']] = $check;
    }

    foreach (['Theme layouts', 'Structured data', 'Theme components', 'Theme meta fields', 'Theme assets', 'Theme partials', 'Form definitions', 'Theme taxonomies', 'URL prefixes', 'Languages'] as $label) {
        assert_true(isset($byLabel[$label]), "{$label} should be part of the report");
        assert_eq('ok', $byLabel[$label]['status'] ?? null, "{$label} should be ok for the shipped theme");
    }
});

t('health reports consent gating and unconditional script exposure', function () {
    $keys = [
        'header_scripts',
        'footer_scripts',
        'consent_header_scripts',
        'consent_footer_scripts',
        'consent_bar_enabled',
    ];
    $old = [];

    foreach ($keys as $key) {
        $old[$key] = get_setting($key);
    }

    $consentCheck = static function (): ?array {
        foreach (health_checks() as $check) {
            if ($check['label'] === admin_trans('health_consent')) {
                return $check;
            }
        }

        return null;
    };

    try {
        set_setting('header_scripts', '');
        set_setting('footer_scripts', '');
        set_setting('consent_header_scripts', '');
        set_setting('consent_footer_scripts', '');
        set_setting('consent_bar_enabled', true);

        $check = $consentCheck();
        assert_true($check !== null, 'the consent check is part of the report');
        assert_eq('ok', $check['status'] ?? null, 'no scripts is ok');
        assert_contains(admin_trans('health_consent_off_ok'), (string) ($check['detail'] ?? ''));

        set_setting('header_scripts', '<script>window.unconditional = true;</script>');
        $check = $consentCheck();
        assert_eq('warn', $check['status'] ?? null, 'unconditional code without a consent gate warns');
        assert_contains(admin_trans('health_consent_off_unconditional_warn'), (string) ($check['detail'] ?? ''));

        set_setting('header_scripts', '');
        set_setting('consent_header_scripts', '<script>window.gated = true;</script>');
        $check = $consentCheck();
        assert_eq('ok', $check['status'] ?? null, 'active gating is ok without unconditional scripts');
        assert_contains(admin_trans('health_consent_active_ok'), (string) ($check['detail'] ?? ''));

        set_setting('header_scripts', '<script>window.unconditional = true;</script>');
        $check = $consentCheck();
        assert_eq('warn', $check['status'] ?? null, 'unconditional code beside active gating warns');
        assert_contains(admin_trans('health_consent_unconditional_warn'), (string) ($check['detail'] ?? ''));

        set_setting('consent_bar_enabled', false);
        $check = $consentCheck();
        assert_eq('warn', $check['status'] ?? null, 'gated code with the bar off warns');
        assert_contains(admin_trans('health_consent_disabled_warn'), (string) ($check['detail'] ?? ''));
        assert_contains(admin_trans('health_consent_unconditional_warn'), (string) ($check['detail'] ?? ''));

        set_setting('header_scripts', '');
        $check = $consentCheck();
        assert_eq('warn', $check['status'] ?? null, 'gated code with the bar off still warns');
        assert_contains(admin_trans('health_consent_disabled_warn'), (string) ($check['detail'] ?? ''));
        assert_not_contains(admin_trans('health_consent_unconditional_warn'), (string) ($check['detail'] ?? ''));
    } finally {
        foreach ($old as $key => $value) {
            if ($value === null) {
                db()->prepare('DELETE FROM settings WHERE `key` = :key')->execute(['key' => $key]);
            } else {
                set_setting($key, $value);
            }
        }

        load_settings(true);
    }
});

t('the Languages check reports a broken locale list', function () {
    $old = get_setting('locales');
    $oldLanguage = get_setting('site_language');

    set_setting('locales', [
        ['code' => 'en', 'label' => 'English'],
        ['code' => 'en', 'label' => 'Again'],
    ]);

    try {
        $status = null;

        foreach (health_checks() as $check) {
            if ($check['label'] === 'Languages') {
                $status = $check['status'];
            }
        }

        assert_eq('fail', $status, 'a duplicate locale fails the check');
    } finally {
        if ($old === null) {
            db()->prepare("DELETE FROM settings WHERE `key` = 'locales'")->execute();
        } else {
            set_setting('locales', $old);
        }

        if ($oldLanguage === null) {
            db()->prepare("DELETE FROM settings WHERE `key` = 'site_language'")->execute();
        } else {
            set_setting('site_language', $oldLanguage);
        }

        load_settings(true);
    }
});

t('a read-only storage directory is reported as a problem', function () {
    $directory = STORAGE_PATH . '/cache';
    $original  = fileperms($directory) & 0777;

    chmod($directory, 0555);

    // A privileged test user (root) ignores the mode.
    if (is_writable($directory)) {
        chmod($directory, $original);
        return;
    }

    try {
        $status = null;

        foreach (health_checks() as $check) {
            if ($check['label'] === 'storage/cache/') {
                $status = $check['status'];
            }
        }

        assert_eq('fail', $status, 'an unwritable cache directory is a failure');
    } finally {
        chmod($directory, $original);
    }
});

t('health reports the last scheduled backup attempt', function () {
    $oldSchedule = get_setting('backup_schedule');
    $statePath   = backup_state_path();
    $oldState    = is_file($statePath) ? file_get_contents($statePath) : null;

    @unlink($statePath);

    $backupCheck = static function (): ?array {
        foreach (health_checks() as $check) {
            if ($check['label'] === admin_trans('health_backup')) {
                return $check;
            }
        }

        return null;
    };

    try {
        set_setting('backup_schedule', 'off');
        $check = $backupCheck();
        assert_true($check !== null, 'the backup check is part of the report');
        assert_eq('ok', $check['status'] ?? null, 'off with no attempt is not a problem');
        assert_contains(admin_trans('health_backup_off'), (string) ($check['detail'] ?? ''));

        set_setting('backup_schedule', 'daily');
        $check = $backupCheck();
        assert_eq('warn', $check['status'] ?? null, 'an enabled schedule with no attempt warns');
        assert_contains(admin_trans('health_backup_none'), (string) ($check['detail'] ?? ''));

        $successAt = strtotime('2026-01-02 03:04:05 UTC');
        $file      = 'site-backup-20260102-030405.zip';

        backup_state_write([
            'attempt_at' => $successAt,
            'ok'         => true,
            'file'       => $file,
            'error'      => '',
        ]);
        $check = $backupCheck();
        assert_eq('ok', $check['status'] ?? null);
        assert_contains($file, (string) ($check['detail'] ?? ''));
        assert_contains(format_local_datetime($successAt, 'Y-m-d H:i'), (string) ($check['detail'] ?? ''));

        backup_state_write([
            'attempt_at' => $successAt + 60,
            'ok'         => false,
            'file'       => '',
            'error'      => 'disk full',
        ]);
        $check = $backupCheck();
        assert_eq('warn', $check['status'] ?? null);
        assert_contains('disk full', (string) ($check['detail'] ?? ''));
    } finally {
        if ($oldSchedule === null) {
            db()->prepare("DELETE FROM settings WHERE `key` = 'backup_schedule'")->execute();
        } else {
            set_setting('backup_schedule', $oldSchedule);
        }

        load_settings(true);

        if ($oldState === null) {
            @unlink($statePath);
        } else {
            file_put_contents($statePath, $oldState);
        }
    }
});

t('health_summary() counts each status', function () {
    $summary = health_summary([
        ['status' => 'ok'],
        ['status' => 'ok'],
        ['status' => 'warn'],
        ['status' => 'fail'],
    ]);

    assert_eq(['ok' => 2, 'warn' => 1, 'fail' => 1], $summary);
});

exit(test_summary());
