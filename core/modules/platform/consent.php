<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Optional script consent
|--------------------------------------------------------------------------
|
| The visitor's choice is a first-party cookie set by the public consent bar.
| The server reads it to decide whether the consent-gated snippets belong in
| the HTML, and the page cache stores one variant per accepted/unaccepted
| state when gating is active.
|
*/

function consent_cookie_name(): string
{
    return 'cms_consent';
}


/**
 * The visitor's stored choice, or an empty string when none is valid.
 */
function consent_choice(): string
{
    $value = $_COOKIE[consent_cookie_name()] ?? '';

    return is_string($value) && in_array($value, ['accepted', 'declined'], true) ? $value : '';
}


function consent_accepted(): bool
{
    return consent_choice() === 'accepted';
}


/**
 * Are any consent-gated script fields configured?
 */
function consent_gating_configured(): bool
{
    return trim((string) get_setting('consent_header_scripts', '')) !== ''
        || trim((string) get_setting('consent_footer_scripts', '')) !== '';
}


/**
 * Is the bar and gated-script mode active on the public site?
 */
function consent_gating_active(): bool
{
    return (bool) get_setting('consent_bar_enabled', true) && consent_gating_configured();
}


/**
 * The cache variant for a fully booted request.
 */
function consent_cache_variant(): string
{
    return consent_gating_active() && consent_accepted() ? 'accepted' : '';
}


/**
 * The cache candidate for the pre-boot firebreak.
 *
 * The firebreak cannot read settings, so it only narrows by the cookie. An
 * accepted cache file exists only when gating is active; if it does not exist
 * the request falls through to the full boot, which uses the real variant.
 */
function consent_candidate_variant(): string
{
    return consent_accepted() ? 'accepted' : '';
}


function consent_default_banner_text(): string
{
    return 'This site uses optional cookies. You can accept or decline them.';
}


function consent_default_accept_label(): string
{
    return 'Accept';
}


function consent_default_decline_label(): string
{
    return 'Decline';
}


function consent_default_policy_label(): string
{
    return 'Privacy policy';
}


function consent_default_settings_label(): string
{
    return 'Cookie settings';
}


function consent_banner_text(): string
{
    $value = trim((string) localized_setting('consent_banner_text', null, ''));

    return $value !== '' ? $value : consent_default_banner_text();
}


function consent_accept_label(): string
{
    $value = trim((string) localized_setting('consent_accept_label', null, ''));

    return $value !== '' ? $value : consent_default_accept_label();
}


function consent_decline_label(): string
{
    $value = trim((string) localized_setting('consent_decline_label', null, ''));

    return $value !== '' ? $value : consent_default_decline_label();
}


function consent_policy_label(): string
{
    $value = trim((string) localized_setting('consent_policy_label', null, ''));

    return $value !== '' ? $value : consent_default_policy_label();
}


function consent_settings_label(): string
{
    $value = trim((string) localized_setting('consent_settings_label', null, ''));

    return $value !== '' ? $value : consent_default_settings_label();
}


function consent_policy_url(): string
{
    return trim((string) localized_setting('consent_policy_url', null, ''));
}


/**
 * Render a callback as if the visitor had not chosen yet.
 *
 * Cache warming and static export render the visitor page from an admin
 * request. An admin who accepted on the public site must not warm an accepted
 * variant (or get their admin request state into export output).
 */
function consent_without_cookie(callable $callback): mixed
{
    $name = consent_cookie_name();
    $had = array_key_exists($name, $_COOKIE);
    $previous = $_COOKIE[$name] ?? null;

    unset($_COOKIE[$name]);

    try {
        return $callback();
    } finally {
        if ($had) {
            $_COOKIE[$name] = $previous;
        }
    }
}
