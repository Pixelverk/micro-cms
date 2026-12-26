<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Consent bar
|--------------------------------------------------------------------------
|
| Rendered on public pages when consent gating is active. The bar is part of
| the cached page and stays hidden until its script finds no choice cookie;
| the gated snippets themselves are only inserted after the visitor accepts.
|
*/

/**
 * Render the public consent bar, or nothing when gating is not active.
 */
function render_consent_bar(array $page, array &$collectedJs = [], array &$collectedCss = []): string
{
    if (!empty($page['editor']) || !consent_gating_active()) {
        return '';
    }

    $bannerText  = consent_banner_text();
    $acceptLabel = consent_accept_label();
    $declineLabel = consent_decline_label();
    $policyLabel = consent_policy_label();
    $policyUrl   = consent_policy_url();

    collect_css($collectedCss, 'consent-bar', consent_bar_css());
    collect_js($collectedJs, 'consent-bar', consent_bar_js());

    $partial = theme('partials/consent-bar.php');

    if (is_file($partial)) {
        ob_start();
        include $partial;

        return (string) ob_get_clean();
    }

    return consent_bar_fallback($bannerText, $acceptLabel, $declineLabel, $policyLabel, $policyUrl);
}


/**
 * A theme-facing button that reopens the consent bar.
 */
function consent_preferences_button(): string
{
    if (!consent_gating_active()) {
        return '';
    }

    return '<button type="button" class="cms-consent-preferences" data-cms-consent-open>'
        . e(consent_settings_label()) . '</button>';
}


/**
 * The minimal fallback for themes without a consent-bar partial.
 */
function consent_bar_fallback(
    string $bannerText,
    string $acceptLabel,
    string $declineLabel,
    string $policyLabel,
    string $policyUrl
): string {
    ob_start();
    ?>
    <div class="cms-consent-bar" data-cms-consent-bar role="region" aria-labelledby="cms-consent-text" hidden>
        <div class="cms-consent-bar__inner">
            <p class="cms-consent-bar__text" id="cms-consent-text"><?= nl2br(e($bannerText)) ?></p>
            <div class="cms-consent-bar__actions">
                <button type="button" class="cms-consent-bar__accept" data-consent-choice="accepted"><?= e($acceptLabel) ?></button>
                <button type="button" class="cms-consent-bar__decline" data-consent-choice="declined"><?= e($declineLabel) ?></button>
                <?php if ($policyUrl !== ''): ?>
                    <a class="cms-consent-bar__policy" href="<?= e($policyUrl) ?>"><?= e($policyLabel) ?></a>
                <?php endif; ?>
            </div>
        </div>
    </div>
    <?php

    return (string) ob_get_clean();
}


function consent_bar_css(): string
{
    return <<<'CSS'
.cms-consent-bar {
    position: fixed;
    left: 0;
    right: 0;
    bottom: 0;
    z-index: 1080;
    display: flex;
    justify-content: center;
    padding: 1rem;
    background: var(--theme-dark, #212529);
    color: #fff;
    box-shadow: 0 -0.25rem 1rem rgba(0, 0, 0, 0.18);
}
.cms-consent-bar[hidden] { display: none; }
.cms-consent-bar__inner {
    width: 100%;
    max-width: 72rem;
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 1rem;
}
.cms-consent-bar__text {
    flex: 1 1 22rem;
    margin: 0;
    line-height: 1.5;
}
.cms-consent-bar__actions {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 0.5rem;
}
.cms-consent-bar__accept,
.cms-consent-bar__decline {
    padding: 0.4rem 0.9rem;
    border: 1px solid transparent;
    border-radius: var(--theme-radius, 0.375rem);
    font: inherit;
    line-height: 1.5;
    cursor: pointer;
}
.cms-consent-bar__accept {
    background: var(--theme-primary, #0d6efd);
    border-color: var(--theme-primary, #0d6efd);
    color: #fff;
}
.cms-consent-bar__decline {
    background: transparent;
    border-color: rgba(255, 255, 255, 0.6);
    color: #fff;
}
.cms-consent-bar__policy {
    color: #fff;
    text-decoration: underline;
}
.cms-consent-preferences {
    padding: 0;
    border: 0;
    background: none;
    color: inherit;
    font: inherit;
    text-decoration: underline;
    cursor: pointer;
}
CSS;
}


function consent_bar_js(): string
{
    $name = json_encode(consent_cookie_name(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);

    return <<<JS
(function () {
    var name = {$name};
    var bar = document.querySelector('[data-cms-consent-bar]');

    if (!bar) {
        return;
    }

    function choice() {
        var parts = document.cookie.split(';');
        var prefix = name + '=';

        for (var i = 0; i < parts.length; i++) {
            var part = parts[i].trim();

            if (part.indexOf(prefix) === 0) {
                var value = decodeURIComponent(part.substring(prefix.length));

                return value === 'accepted' || value === 'declined' ? value : '';
            }
        }

        return '';
    }

    if (choice() === '') {
        bar.hidden = false;
    }

    document.addEventListener('click', function (event) {
        var target = event.target;
        var opener = target && target.closest ? target.closest('[data-cms-consent-open]') : null;

        if (!opener) {
            return;
        }

        event.preventDefault();
        bar.hidden = false;

        var first = bar.querySelector('[data-consent-choice]');

        if (first) {
            first.focus();
        }
    });

    bar.addEventListener('click', function (event) {
        var target = event.target;
        var button = target && target.closest ? target.closest('[data-consent-choice]') : null;

        if (!button || !bar.contains(button)) {
            return;
        }

        var value = button.getAttribute('data-consent-choice');

        if (value !== 'accepted' && value !== 'declined') {
            return;
        }

        var cookie = name + '=' + value + '; Path=/; Max-Age=31536000; SameSite=Lax';

        if (location.protocol === 'https:') {
            cookie += '; Secure';
        }

        document.cookie = cookie;
        location.reload();
    });
})();
JS;
}
