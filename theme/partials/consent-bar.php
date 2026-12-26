<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Consent bar
|--------------------------------------------------------------------------
|
| Core renders this partial on public pages when consent gating is active.
| The wording, button labels and policy link are Settings values; the script
| that shows the bar and stores the cookie ships from core. Override the
| markup here when the theme needs a different layout.
|
*/

$bannerText   = $bannerText ?? '';
$acceptLabel  = $acceptLabel ?? '';
$declineLabel = $declineLabel ?? '';
$policyLabel  = $policyLabel ?? '';
$policyUrl    = $policyUrl ?? '';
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
