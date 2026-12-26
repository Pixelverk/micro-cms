<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Config and settings caching
|--------------------------------------------------------------------------
|
| config.php and the settings table are memoised for the request. These
| tests pin that behaviour, because a regression here quietly multiplies
| database queries on every page.
|
*/

require __DIR__ . '/bootstrap.php';
test_fresh_database();

t('config() parses the config file exactly once per request', function () {
    $marker = STORAGE_PATH . '/config-loads.txt';
    @unlink($marker);

    // A config file that records each time it is parsed.
    $configFile = STORAGE_PATH . '/config-counter.php';
    $base = var_export(require CMS_PATH . '/config.example.php', true);

    file_put_contents($configFile, "<?php\nfile_put_contents(" . var_export($marker, true) . ", 'x', FILE_APPEND);\nreturn {$base};\n");

    [$output, $exitCode] = test_php([
        'putenv("CMS_CONFIG_FILE=" . ' . var_export($configFile, true) . ');',
        'config("url");',
        'config("env");',
        'config("cache_lifetime");',
        'url("admin/dashboard");',
        'asset("style.css");',
        'echo "DONE";',
    ]);

    assert_eq(0, $exitCode, 'subprocess should succeed: ' . implode("\n", $output));
    assert_contains('DONE', implode("\n", $output));

    $loads = is_file($marker) ? strlen(trim((string) file_get_contents($marker))) : 0;
    assert_eq(1, $loads, 'config.php should be read once, not once per call');

    @unlink($marker);
    @unlink($configFile);
});

t('load_settings() reads the whole table in one pass', function () {
    $settings = load_settings(true);

    assert_true(isset($settings['site_title']), 'seeded settings are present');
    assert_eq(config('security.login_max_attempts', 5) > 0, true, 'config still readable');
});

t('get_setting() reads the memoised map, not the database', function () {
    load_settings(true);
    $original = get_setting('site_title');

    // Change the row behind the cache's back. A plain read must not notice it;
    // a forced refresh must.
    db()->prepare("UPDATE settings SET value = :value WHERE `key` = 'site_title'")
        ->execute(['value' => 'Changed Behind The Cache']);

    assert_eq($original, get_setting('site_title'), 'a plain read must use the memoised map');
    assert_eq('Changed Behind The Cache', load_settings(true)['site_title'], 'a refresh must re-read the row');

    db()->prepare("UPDATE settings SET value = :value WHERE `key` = 'site_title'")
        ->execute(['value' => $original]);
    load_settings(true);
});

t('set_setting/get_setting round-trip arrays', function () {
    set_setting('test_array', ['a' => 1, 'b' => [2, 3]]);
    assert_eq(['a' => 1, 'b' => [2, 3]], get_setting('test_array'));

    db()->exec("DELETE FROM settings WHERE `key` = 'test_array'");
    load_settings(true);
});

t('set_setting() makes the new value visible immediately', function () {
    set_setting('site_title', 'Changed Title');

    assert_eq('Changed Title', get_setting('site_title'), 'get_setting must not serve a stale cache');
    assert_eq('Changed Title', load_settings()['site_title'], 'load_settings must agree');

    set_setting('site_title', 'Micro CMS Demo');
});

t('theme_config() is parsed once per request', function () {
    $first  = theme_config();
    $second = theme_config();

    assert_eq($first, $second);
    assert_true(isset($first['content_types']['page']), 'theme manifest is loaded');
});

t('setting_value_changed() ignores type-only differences', function () {
    // The settings form submits strings, but stored values keep their type
    // (booleans, integers, arrays). Only a real change should count.
    $unchanged = [
        [true, true], [true, '1'], [false, false], [false, ''], [false, '0'],
        [10, '10'], [0, '0'], [1.5, '1.5'],
        ['en', 'en'], ['', ''],
        [null, null], [null, ''],
        [[400, 800], [400, 800]],
        [['page' => ''], ['page' => '']],
    ];

    foreach ($unchanged as $pair) {
        assert_false(
            setting_value_changed($pair[0], $pair[1]),
            var_export($pair[0], true) . ' vs ' . var_export($pair[1], true) . ' should read as unchanged'
        );
    }
});

t('setting_value_changed() detects real changes', function () {
    $changed = [
        [true, false], [true, '0'], [false, true], [false, '1'],
        [10, '20'], [0, 1],
        ['en', 'sv'], ['site', 'Site'], ['', 'value'],
        [null, 'value'],
        [[400, 800], [400, 1200]],
        [['page' => ''], ['page' => 'pages']],
    ];

    foreach ($changed as $pair) {
        assert_true(
            setting_value_changed($pair[0], $pair[1]),
            var_export($pair[0], true) . ' vs ' . var_export($pair[1], true) . ' should read as a change'
        );
    }
});

// ---------------------------------------------------------------------------
// Appearance and locale settings
// ---------------------------------------------------------------------------

t('site_timezone() falls back to the shipped default', function () {
    set_setting('timezone', 'Europe/Stockholm');
    assert_eq('Europe/Stockholm', site_timezone());

    set_setting('timezone', 'America/New_York');
    assert_eq('America/New_York', site_timezone());

    // An invalid value never reaches DateTimeZone.
    set_setting('timezone', 'Not/AZone');
    assert_eq('Europe/Stockholm', site_timezone());

    set_setting('timezone', 'Europe/Stockholm');
});

t('format_date() uses the date format and timezone settings', function () {
    set_setting('date_format', 'Y-m-d');
    set_setting('timezone', 'UTC');

    $timestamp = gmmktime(9, 0, 0, 3, 1, 2026);

    assert_eq('2026-03-01', format_date($timestamp));
    assert_eq('01.03.2026', format_date($timestamp, 'd.m.Y'), 'an explicit format wins');
    assert_eq('', format_date(null), 'a missing date is empty');

    // The site timezone shifts the rendered date.
    $evening = gmmktime(23, 0, 0, 2, 28, 2026);
    assert_eq('2026-02-28', format_date($evening));

    set_setting('timezone', 'Pacific/Auckland');
    assert_eq('2026-03-01', format_date($evening), 'the same instant is the next day in Auckland');

    set_setting('timezone', 'Europe/Stockholm');
    set_setting('date_format', 'F j, Y');
});

t('a localized date format overrides the shared date format', function () {
    $oldLocales   = get_setting('locales');
    $oldLocalized = get_setting('localized_site_settings');
    $oldFormat    = get_setting('date_format');
    $oldTimezone  = get_setting('timezone');
    $localeWasSet = array_key_exists('cms_current_locale', $GLOBALS);
    $oldLocale    = current_locale();

    set_setting('locales', [
        ['code' => 'en', 'label' => 'English'],
        ['code' => 'sv', 'label' => 'Svenska'],
    ]);
    set_setting('timezone', 'UTC');
    set_setting('date_format', 'F j, Y');
    set_setting('localized_site_settings', [
        'sv' => ['date_format' => 'Y-m-d'],
    ]);
    locale_set_current('en');

    try {
        $timestamp = gmmktime(9, 0, 0, 3, 1, 2026);

        assert_eq('March 1, 2026', format_date($timestamp), 'the default language uses the shared format');

        locale_set_current('sv');
        assert_eq('2026-03-01', format_date($timestamp), 'the translated language uses its own format');

        set_setting('localized_site_settings', [
            'sv' => ['date_format' => ''],
        ]);
        assert_eq('March 1, 2026', format_date($timestamp), 'a blank translation falls back to the shared format');
    } finally {
        if ($oldLocales === null) {
            db()->prepare("DELETE FROM settings WHERE `key` = 'locales'")->execute();
        } else {
            set_setting('locales', $oldLocales);
        }

        if ($oldLocalized === null) {
            db()->prepare("DELETE FROM settings WHERE `key` = 'localized_site_settings'")->execute();
        } else {
            set_setting('localized_site_settings', $oldLocalized);
        }

        if ($oldFormat === null) {
            db()->prepare("DELETE FROM settings WHERE `key` = 'date_format'")->execute();
        } else {
            set_setting('date_format', $oldFormat);
        }

        if ($oldTimezone === null) {
            db()->prepare("DELETE FROM settings WHERE `key` = 'timezone'")->execute();
        } else {
            set_setting('timezone', $oldTimezone);
        }

        if ($localeWasSet) {
            locale_set_current($oldLocale);
        } else {
            unset($GLOBALS['cms_current_locale']);
        }

        settings_cache_clear();
    }
});

t('image settings resolve media ids and URLs', function () {
    set_setting('logo', 'https://cdn.test/logo.svg');
    assert_eq('https://cdn.test/logo.svg', site_logo_url());

    // A theme filename is not an image: the theme ships no content pictures,
    // so nothing renders.
    set_setting('logo', 'icon-512.png');
    assert_eq('', site_logo_url());

    // A blank setting falls back to the theme manifest, then to nothing.
    set_setting('logo', '');
    assert_eq('', site_logo_url(), 'the demo theme declares no logo');

    assert_contains('theme/assets/favicon.ico', site_favicon_url(), 'the theme manifest favicon is the fallback');

    set_setting('favicon', 'https://cdn.test/icon.png');
    assert_contains('https://cdn.test/icon.png', site_favicon_url(), 'the setting wins over the manifest');

    set_setting('favicon', '');
});

t('validate_image_reference() accepts the documented shapes', function () {
    assert_true(validate_image_reference(''), 'blank is allowed by default');
    assert_true(validate_image_reference('42'), 'a media id');
    assert_true(validate_image_reference('https://example.com/logo.png'));

    assert_false(validate_image_reference('logo.png'), 'a bare filename is not an image');
    assert_false(validate_image_reference('favicon.ico'));
    assert_false(validate_image_reference('logo.txt'));
    assert_false(validate_image_reference('javascript:alert(1)'));
    assert_false(validate_image_reference('', false), 'blank is refused when required');
});

t('site locales default to site_language and parse the ordered list', function () {
    $oldLocales  = get_setting('locales');
    $oldLanguage = get_setting('site_language');

    db()->prepare("DELETE FROM settings WHERE `key` = 'locales'")->execute();
    set_setting('site_language', 'sv');
    load_settings(true);

    assert_eq([['code' => 'sv', 'label' => 'sv']], locale_setting_entries(), 'an absent list is the legacy default');
    assert_eq(['sv' => 'sv'], site_locales());
    assert_eq('sv', default_locale());
    assert_eq('sv', current_locale(), 'outside a locale route the default is current');
    assert_eq('de', locale_label('de'), 'an unknown label falls back to the code');

    $entries = locale_parse_lines("en:English\n\nsv:Svenska\nfr\n");

    assert_eq([
        ['code' => 'en', 'label' => 'English'],
        ['code' => 'sv', 'label' => 'Svenska'],
        ['code' => 'fr', 'label' => 'fr'],
    ], $entries, 'blank lines are skipped and a missing label falls back to the code');
    assert_eq("en:English\nsv:Svenska\nfr", locale_lines($entries));

    set_setting('locales', $entries);
    load_settings(true);

    assert_eq(['en' => 'English', 'sv' => 'Svenska', 'fr' => 'fr'], site_locales());
    assert_eq('en', default_locale());
    assert_eq('Svenska', locale_label('sv'));
    assert_contains(
        "<html lang='en'>",
        render_page(load_content_by_slug('about'))['body'],
        'the default locale drives the html lang attribute'
    );

    if ($oldLocales === null) {
        db()->prepare("DELETE FROM settings WHERE `key` = 'locales'")->execute();
    } else {
        set_setting('locales', $oldLocales);
    }

    if ($oldLanguage === null) {
        db()->prepare("DELETE FROM settings WHERE `key` = 'site_language'")->execute();
    } else {
        set_setting('site_language', $oldLanguage);
    }

    load_settings(true);
});

t('locale validation rejects invalid, duplicate and colliding codes', function () {
    $settings = ['content_prefixes' => ['page' => 'se'], 'site_language' => 'en'];

    assert_eq(
        [['problem' => 'invalid', 'code' => 'not-a-code']],
        locale_problems(locale_parse_lines("en\nnot-a-code"), $settings),
        'a malformed code is reported'
    );
    assert_eq(
        [['problem' => 'duplicate', 'code' => 'sv']],
        locale_problems(locale_parse_lines("en\nsv\nsv"), $settings),
        'a repeated code is reported'
    );

    $collision = locale_problems(locale_parse_lines("en\nse"), $settings);
    assert_eq('collision', $collision[0]['problem'] ?? null, 'a content prefix is reserved');
    assert_contains('content type prefix', $collision[0]['what'] ?? '', 'and the collision names the prefix');

    assert_eq([], locale_problems(locale_parse_lines("en\nfr"), $settings), 'valid distinct codes pass');
    assert_eq([['problem' => 'empty']], locale_problems([], $settings), 'an empty list is refused');
});

t('content type prefixes can be localized per locale', function () {
    $settings = [
        'locales'         => [
            ['code' => 'en', 'label' => 'English'],
            ['code' => 'sv', 'label' => 'Svenska'],
        ],
        'content_prefixes' => ['blog_post' => 'blog'],
        'localized_content_prefixes' => ['blog_post' => ['sv' => 'blogg']],
    ];

    assert_eq('blog', content_url_prefix_for_settings('blog_post', 'en', $settings), 'the default locale uses the shared prefix');
    assert_eq('blogg', content_url_prefix_for_settings('blog_post', 'sv', $settings), 'another locale uses its override');
    assert_eq('blog', content_url_prefix_for_settings('blog_post', 'de', $settings), 'a missing locale falls back to shared');

    $settings['localized_content_prefixes']['blog_post']['sv'] = '';
    assert_eq('', content_url_prefix_for_settings('blog_post', 'sv', $settings), 'an empty override serves the type at the locale root');
    $settings['localized_content_prefixes']['blog_post']['sv'] = 'blogg';

    $bad = $settings;
    $bad['content_prefixes']['page'] = 'blog';
    assert_contains(
        "share the URL prefix 'blog'",
        implode('; ', content_prefix_problems($bad)),
        'two content types cannot share a prefix in one locale'
    );

    $bad = $settings;
    $bad['taxonomy_prefixes'] = ['category' => ['sv' => 'blogg']];
    assert_contains(
        "collides with the 'blog_post' content type in locale 'sv'",
        implode('; ', taxonomy_prefix_problems($bad)),
        'a taxonomy prefix cannot collide with a localized content-type prefix'
    );
});

t('an additional locale code cannot shadow a root content slug', function () {
    $id = seed_content(['type' => 'page', 'slug' => 'se', 'title' => 'Colliding page']);

    try {
        $settings = ['content_prefixes' => []];
        $row = content_locale_root_collision('se', $settings);

        assert_true(is_array($row), 'the root page is found');
        assert_eq('Colliding page', (string) ($row['title'] ?? ''));
        assert_true(content_locale_root_collision('fr', $settings) === null, 'a non-colliding locale is fine');
    } finally {
        db()->prepare("DELETE FROM content WHERE id = :id")->execute(['id' => $id]);
    }
});

t('localized site settings follow the locale and fall back to shared values', function () {
    load_settings(true);

    $oldLocales      = get_setting('locales');
    $oldLocale       = current_locale();
    $oldTitle        = get_setting('site_title');
    $oldDescription  = get_setting('site_description');
    $oldSuffix       = get_setting('seo_title_suffix');
    $oldSharedImage  = get_setting('default_og_image');
    $oldLocalized    = get_setting('localized_site_settings');
    $oldLocalizedImg = get_setting('localized_default_og_images');

    set_setting('locales', [
        ['code' => 'en', 'label' => 'English'],
        ['code' => 'sv', 'label' => 'Svenska'],
    ]);
    set_setting('site_title', 'Shared title');
    set_setting('site_description', 'Shared description');
    set_setting('seo_title_suffix', '| Shared');
    set_setting('default_og_image', 'https://example.com/shared.jpg');
    set_setting('localized_site_settings', [
        'sv' => [
            'site_title'       => 'Delad titel',
            'seo_title_suffix' => '| Svensk',
        ],
    ]);
    set_setting('localized_default_og_images', [
        'sv' => 'https://example.com/svensk.jpg',
    ]);
    locale_set_current('en');

    try {
        assert_eq('Shared title', localized_setting('site_title', 'en'), 'the default locale uses the shared value');
        assert_eq('Delad titel', localized_setting('site_title', 'sv'), 'another locale uses its override');
        assert_eq('Shared description', localized_setting('site_description', 'sv'), 'a missing field falls back to shared');
        assert_eq('| Svensk', localized_setting('seo_title_suffix', 'sv'));
        assert_eq('https://example.com/svensk.jpg', localized_setting('default_og_image', 'sv'));
        assert_eq('https://example.com/shared.jpg', localized_setting('default_og_image', 'en'));

        locale_set_current('sv');
        $html = render_page(load_content_by_slug('about', null, 'sv'))['body'];
        assert_contains('Delad titel', $html, 'the front header uses the localized site title');
        locale_set_current('en');

        set_setting('localized_site_settings', [
            'sv' => ['site_title' => ''],
        ]);
        assert_eq('Shared title', localized_setting('site_title', 'sv'), 'a blank override does not erase the shared value');
    } finally {
        foreach ([
            'locales'                     => $oldLocales,
            'site_title'                  => $oldTitle,
            'site_description'            => $oldDescription,
            'seo_title_suffix'            => $oldSuffix,
            'default_og_image'            => $oldSharedImage,
            'localized_site_settings'     => $oldLocalized,
            'localized_default_og_images' => $oldLocalizedImg,
        ] as $key => $value) {
            if ($value === null) {
                db()->prepare("DELETE FROM settings WHERE `key` = :key")->execute(['key' => $key]);
            } else {
                set_setting($key, $value);
            }
        }

        locale_set_current($oldLocale);
        settings_cache_clear();
    }
});

exit(test_summary());
