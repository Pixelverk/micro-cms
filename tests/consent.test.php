<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Consent-gated scripts
|--------------------------------------------------------------------------
|
| The consent bar is part of the public page, but the optional snippets are
| only inserted after the server sees the accepted cookie. The cache stores
| separate accepted/unaccepted files while gating is active.
|
*/

require __DIR__ . '/bootstrap.php';
test_fresh_database();

function consent_test_clean(): void
{
    db()->exec("DELETE FROM settings WHERE `key` LIKE 'consent_%'");
    set_setting('header_scripts', '');
    set_setting('footer_scripts', '');
    load_settings(true);
    unset($_COOKIE[consent_cookie_name()]);
    test_clear_cache_files();
}

t('consent-gated scripts and the bar follow the visitor choice', function () {
    consent_test_clean();

    try {
        assert_false(consent_gating_active(), 'gating is inactive without gated scripts');
        assert_eq(consent_default_banner_text(), consent_banner_text(), 'the default banner text is available');
        assert_contains('cookies', consent_default_banner_text(), 'the default banner wording names cookies');
        assert_not_contains('scripts', consent_default_banner_text(), 'the default banner wording avoids scripts');
        assert_eq('Accept', consent_accept_label(), 'the default accept label is available');
        assert_eq('Decline', consent_decline_label(), 'the default decline label is available');
        assert_eq('Privacy policy', consent_policy_label(), 'the default policy label is available');
        assert_eq('Cookie settings', consent_settings_label(), 'the default cookie settings label is available');

        set_setting('header_scripts', '<script id="cms-unconditional-head"></script>');
        set_setting('footer_scripts', '<script id="cms-unconditional-foot"></script>');
        set_setting('consent_header_scripts', '<script id="cms-gated-head"></script>');
        set_setting('consent_footer_scripts', '<script id="cms-gated-foot"></script>');
        set_setting('consent_banner_text', 'Consent test message');
        set_setting('consent_accept_label', 'Yes, allow');
        set_setting('consent_decline_label', 'No, thanks');
        set_setting('consent_policy_label', 'Read the policy');
        set_setting('consent_policy_url', '/privacy/');
        set_setting('consent_settings_label', 'Cookie choices');

        assert_true(consent_gating_active(), 'the default bar setting is active when a gated script exists');

        $page = load_content_by_slug('about');
        assert_true(is_array($page), 'the test page exists');

        unset($_COOKIE[consent_cookie_name()]);
        $html = render_page($page)['body'];

        assert_contains('data-cms-consent-bar', $html, 'the consent bar is rendered');
        assert_contains('Consent test message', $html, 'the banner text comes from Settings');
        assert_contains('Yes, allow', $html, 'the accept label comes from Settings');
        assert_contains('No, thanks', $html, 'the decline label comes from Settings');
        assert_contains('Read the policy', $html, 'the policy label comes from Settings');
        assert_contains('/privacy/', $html, 'the policy URL comes from Settings');
        assert_contains('data-cms-consent-open', $html, 'the footer gets the cookie settings opener');
        assert_contains('Cookie choices', $html, 'the opener label comes from Settings');
        assert_contains('cms-unconditional-head', $html, 'the unconditional header script is still emitted');
        assert_contains('cms-unconditional-foot', $html, 'the unconditional footer script is still emitted');
        assert_not_contains('cms-gated-head', $html, 'an unaccepted page has no gated header script');
        assert_not_contains('cms-gated-foot', $html, 'an unaccepted page has no gated footer script');

        $_COOKIE[consent_cookie_name()] = 'accepted';
        $accepted = render_page($page)['body'];

        assert_contains('cms-gated-head', $accepted, 'an accepted page gets the gated header script');
        assert_contains('cms-gated-foot', $accepted, 'an accepted page gets the gated footer script');
        assert_true(
            strpos($accepted, 'cms-unconditional-head') < strpos($accepted, 'cms-gated-head'),
            'the gated header script follows the unconditional one'
        );
        assert_true(
            strpos($accepted, 'cms-unconditional-foot') < strpos($accepted, 'cms-gated-foot'),
            'the gated footer script follows the unconditional one'
        );
        assert_true(strpos($accepted, 'cms-gated-head') < strpos($accepted, '</head>'), 'the gated header stays in head');
        assert_true(strpos($accepted, 'cms-gated-foot') < strpos($accepted, '</body>'), 'the gated footer stays in body');

        $_COOKIE[consent_cookie_name()] = 'declined';
        $declined = render_page($page)['body'];

        assert_not_contains('cms-gated-head', $declined, 'a declined page has no gated header script');
        assert_not_contains('cms-gated-foot', $declined, 'a declined page has no gated footer script');
        assert_contains('cms-unconditional-head', $declined, 'the unconditional script remains');

        set_setting('consent_bar_enabled', false);
        $_COOKIE[consent_cookie_name()] = 'accepted';
        $disabled = render_page($page)['body'];

        assert_not_contains('data-cms-consent-bar', $disabled, 'the bar can be switched off');
        assert_not_contains('data-cms-consent-open', $disabled, 'the opener is absent when the bar is off');
        assert_not_contains('cms-gated-head', $disabled, 'disabled consent does not emit the gated header script');
        assert_not_contains('cms-gated-foot', $disabled, 'disabled consent does not emit the gated footer script');

        set_setting('consent_bar_enabled', true);
        $editorPage = $page;
        $editorPage['editor'] = true;
        $editor = render_page($editorPage)['body'];

        assert_not_contains('data-cms-consent-bar', $editor, 'the editor preview does not render the bar');
        assert_not_contains('data-cms-consent-open', $editor, 'the editor preview does not render the opener');
        assert_not_contains('cms-gated-head', $editor, 'the editor preview does not emit gated scripts');
    } finally {
        consent_test_clean();
    }
});

t('consent cache variants are created and removed together', function () {
    consent_test_clean();

    try {
        set_setting('consent_header_scripts', '<script id="cms-gated-cache"></script>');
        $page = load_content_by_slug('about');

        unset($_COOKIE[consent_cookie_name()]);
        $base = render_page($page)['body'];
        $baseFile = cache_file_for('about');
        $acceptedFile = cache_file_for('about', 'accepted');

        assert_true(cache_write('about', $base, consent_cache_variant()), 'the base variant writes');
        assert_true(is_file($baseFile), 'the base cache file exists');
        assert_false(is_file($acceptedFile), 'no accepted cache file exists without a choice');
        assert_not_contains('cms-gated-cache', (string) file_get_contents($baseFile));

        $_COOKIE[consent_cookie_name()] = 'accepted';
        $accepted = render_page($page)['body'];

        assert_eq('accepted', consent_cache_variant(), 'the accepted cookie selects the accepted variant');
        assert_true(cache_write('about', $accepted, consent_cache_variant()), 'the accepted variant writes');
        assert_true(is_file($acceptedFile), 'the accepted cache file exists');
        assert_contains('cms-gated-cache', (string) file_get_contents($acceptedFile));
        assert_not_contains('cms-gated-cache', (string) file_get_contents($baseFile));

        invalidate_cache('about');
        assert_false(is_file($baseFile), 'invalidation removes the base variant');
        assert_false(is_file($acceptedFile), 'invalidation removes the accepted variant');

        db()->exec("DELETE FROM settings WHERE `key` LIKE 'consent_%'");
        set_setting('header_scripts', '');
        set_setting('footer_scripts', '');
        load_settings(true);

        assert_eq('', consent_cache_variant(), 'the accepted cookie adds no variant without gated scripts');
        $plain = render_page($page)['body'];
        assert_true(cache_write('about', $plain), 'the default cache variant still writes');
        assert_true(is_file($baseFile), 'the base cache file exists without gated scripts');
        assert_false(is_file($acceptedFile), 'no accepted variant appears without gated scripts');
        assert_not_contains('data-cms-consent-bar', $plain, 'no bar is rendered without gated scripts');
        assert_not_contains('data-cms-consent-open', $plain, 'no opener is rendered without gated scripts');
    } finally {
        consent_test_clean();
    }
});

t('the consent cookie is first-party and safe for the public script to read', function () {
    $js = consent_bar_js();

    assert_contains('cms_consent', $js, 'the script knows the cookie name');
    assert_contains('Path=/', $js, 'the cookie is site-wide');
    assert_contains('Max-Age=31536000', $js, 'the cookie lasts one year');
    assert_contains('SameSite=Lax', $js, 'the cookie is Lax');
    assert_contains('Secure', $js, 'the cookie is Secure on HTTPS');
    assert_not_contains('HttpOnly', $js, 'the public script must be able to read the cookie');
    assert_contains('document.cookie', $js, 'the script reads and writes the cookie');
    assert_contains('location.reload()', $js, 'a choice reloads so the server can render the right variant');
    assert_contains('data-cms-consent-open', $js, 'the script handles the cookie settings opener');
    assert_contains('bar.hidden = false', $js, 'the opener reopens the bar');
});

t('the core consent fallback renders the bar contract', function () {
    $html = consent_bar_fallback('Fallback message', 'Allow', 'Deny', 'Privacy policy', '/privacy/');

    assert_contains('data-cms-consent-bar', $html);
    assert_contains('Fallback message', $html);
    assert_contains('data-consent-choice="accepted"', $html);
    assert_contains('data-consent-choice="declined"', $html);
    assert_contains('href="/privacy/"', $html);
    assert_contains('hidden', $html, 'the fallback bar starts hidden until the script decides');
});

t('consent wording follows the page language', function () {
    consent_test_clean();

    $oldLocales   = get_setting('locales');
    $oldLocalized = get_setting('localized_site_settings');
    $oldLocale    = current_locale();

    try {
        set_setting('locales', [
            ['code' => 'en', 'label' => 'English'],
            ['code' => 'sv', 'label' => 'Svenska'],
        ]);
        set_setting('consent_header_scripts', '<script id="cms-gated-language"></script>');
        set_setting('consent_banner_text', 'Shared consent message');
        set_setting('consent_accept_label', 'Shared accept');
        set_setting('consent_decline_label', 'Shared decline');
        set_setting('consent_policy_label', 'Shared policy');
        set_setting('consent_policy_url', '/shared-policy/');
        set_setting('consent_settings_label', 'Shared settings');
        set_setting('localized_site_settings', [
            'sv' => [
                'consent_banner_text' => 'Svensk samtyckestext',
                'consent_accept_label' => 'Acceptera',
                'consent_decline_label' => 'Avböj',
                'consent_policy_label' => 'Integritetspolicy',
                'consent_policy_url' => '/sv/integritet/',
                'consent_settings_label' => 'Cookieval',
            ],
        ]);
        load_settings(true);

        locale_set_current('en');
        $page = load_content_by_slug('about');
        assert_true(is_array($page), 'the test page exists');

        locale_set_current('sv');
        assert_eq('Svensk samtyckestext', consent_banner_text(), 'the banner uses the Swedish value');
        assert_eq('Acceptera', consent_accept_label(), 'the accept label uses the Swedish value');
        assert_eq('Avböj', consent_decline_label(), 'the decline label uses the Swedish value');
        assert_eq('Integritetspolicy', consent_policy_label(), 'the policy label uses the Swedish value');
        assert_eq('/sv/integritet/', consent_policy_url(), 'the policy URL uses the Swedish value');
        assert_eq('Cookieval', consent_settings_label(), 'the settings label uses the Swedish value');

        $html = render_page($page)['body'];
        assert_contains('Svensk samtyckestext', $html, 'the rendered consent bar uses Swedish');
        assert_contains('Acceptera', $html, 'the rendered accept button uses Swedish');
        assert_contains('/sv/integritet/', $html, 'the rendered policy link uses Swedish');
        assert_contains('Cookieval', $html, 'the rendered settings opener uses Swedish');

        locale_set_current('en');
        assert_eq('Shared consent message', consent_banner_text(), 'the default language uses the shared value');
        assert_eq('Shared accept', consent_accept_label(), 'the default language uses the shared label');
        $html = render_page($page)['body'];
        assert_contains('Shared consent message', $html, 'the rendered bar uses the shared value');
        assert_not_contains('Svensk samtyckestext', $html, 'the Swedish override does not leak to the default language');

        set_setting('localized_site_settings', [
            'sv' => ['consent_banner_text' => ''],
        ]);
        load_settings(true);
        locale_set_current('sv');
        assert_eq('Shared consent message', consent_banner_text(), 'a blank override falls back to the shared value');
        assert_eq('Shared accept', consent_accept_label(), 'a missing localized label falls back too');
    } finally {
        consent_test_clean();

        if ($oldLocalized === null) {
            db()->prepare("DELETE FROM settings WHERE `key` = 'localized_site_settings'")->execute();
        } else {
            set_setting('localized_site_settings', $oldLocalized);
        }

        if ($oldLocales === null) {
            db()->prepare("DELETE FROM settings WHERE `key` = 'locales'")->execute();
        } else {
            set_setting('locales', $oldLocales);
        }

        locale_set_current($oldLocale);
        load_settings(true);
        test_clear_cache_files();
    }
});

exit(test_summary());
