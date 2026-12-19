<?php
/*
|--------------------------------------------------------------------------
| Language tabs
|--------------------------------------------------------------------------
| Shared tab strip for admin forms with one panel per language. The default
| language is always present and marked in its label. Callers pass:
|
| $languageTabs = [
|     'locales' => [code => label],
|     'default' => default code,
|     'active'  => active code,
|     'id'      => id prefix for tabs and panels,
|     'label'   => accessible label,
|     'mode'    => 'tabs' or 'group',
|     'states'  => [code => optional state text],
| ];
*/

$tabOptions = $languageTabs;
$tabMode = ($tabOptions['mode'] ?? 'tabs') === 'group' ? 'group' : 'tabs';
$tabDefault = (string) ($tabOptions['default'] ?? '');
$tabActive = (string) ($tabOptions['active'] ?? $tabDefault);
$tabId = (string) ($tabOptions['id'] ?? '');
$tabLabel = (string) ($tabOptions['label'] ?? '');
$tabStates = is_array($tabOptions['states'] ?? null) ? $tabOptions['states'] : [];
?>
<div class="language-tabs" role="<?= $tabMode === 'tabs' ? 'tablist' : 'group' ?>" aria-label="<?= e($tabLabel) ?>">
    <?php foreach ($tabOptions['locales'] as $tabCode => $tabLocaleLabel): ?>
        <?php
        $tabCode = (string) $tabCode;
        $tabIsDefault = $tabCode === $tabDefault;
        $tabIsActive = $tabCode === $tabActive;
        $tabDisplayLabel = $tabIsDefault
            ? admin_trans('common_default_language', ['locale' => (string) $tabLocaleLabel])
            : (string) $tabLocaleLabel;
        $tabState = (string) ($tabStates[$tabCode] ?? '');
        ?>
        <button
            type="button"
            class="language-tab<?= $tabIsActive ? ' is-active' : '' ?>"
            data-language-tab="<?= e($tabCode) ?>"
            <?php if ($tabMode === 'tabs'): ?>
                role="tab"
                id="<?= e($tabId . '-tab-' . $tabCode) ?>"
                aria-controls="<?= e($tabId . '-panel-' . $tabCode) ?>"
                aria-selected="<?= $tabIsActive ? 'true' : 'false' ?>"
                tabindex="<?= $tabIsActive ? '0' : '-1' ?>"
            <?php else: ?>
                aria-pressed="<?= $tabIsActive ? 'true' : 'false' ?>"
            <?php endif; ?>
        >
            <span class="language-tab-label" lang="<?= e($tabCode) ?>"><?= e($tabDisplayLabel) ?></span>
            <?php if ($tabState !== ''): ?>
                <span class="language-tab-state"><?= e($tabState) ?></span>
            <?php endif; ?>
        </button>
    <?php endforeach; ?>
</div>
