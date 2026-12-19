<?php
// theme/components/site-header.php

return [

/** --------------------------------------------
 * User-facing name/label
 * -------------------------------------------- */
'label' => 'Site Header',

/** --------------------------------------------
 * CMS-Editable Schema
 * -------------------------------------------- */
'schema' => [
    // The slot is one of the menu_locations declared in theme.php; the editor
    // lists them, so a theme author can point this header at any slot.
    'menu' => [
        'type' => 'select',
        'label' => 'Menu slot',
        'default' => 'main',
    ]
],

/** --------------------------------------------
 * Child element options
 * -------------------------------------------- */
'children' => 'none', // 'any', 'none', or 'some'
'allowed_children' => [], // only used if children='some'

/** --------------------------------------------
 * Component CSS (optional)
 * -------------------------------------------- */
'css' => <<<CSS
@media (min-width: 992px) {
    .site-header-menu .dropdown-menu .dropdown-menu {
        top: -0.5rem;
        inset-inline-start: 100%;
        margin-inline-start: 0.1rem;
    }
}

@media (max-width: 991.98px) {
    .site-header-menu .dropdown-menu .dropdown-menu {
        position: static;
        margin-inline-start: 1rem;
        border: 0;
    }
}
.navbar-search { display: flex; margin-inline-start: auto; margin-inline-end: 0.75rem; }
.navbar-search input[type="search"] {
    width: 12rem;
    padding: 0.35rem 0.6rem;
    border: 1px solid rgba(255, 255, 255, 0.35);
    border-radius: var(--theme-radius);
    background: rgba(255, 255, 255, 0.1);
    color: #fff;
    font: inherit;
    font-size: 0.9rem;
}
.navbar-search input::placeholder { color: rgba(255, 255, 255, 0.6); }
.site-locales { display: flex; align-items: center; gap: 0.4rem; margin-inline-end: 0.75rem; }
.site-locale { color: rgba(255, 255, 255, 0.65); font-size: 0.85rem; text-decoration: none; white-space: nowrap; }
.site-locale:hover, .site-locale:focus { color: #fff; }
.site-locale.is-current { color: #fff; font-weight: 600; }
.site-locale.is-fallback:not(.is-current) { color: rgba(255, 255, 255, 0.45); }
@media (max-width: 991.98px) { .navbar-search { margin-inline-start: 0; } .navbar-search input[type="search"] { width: 100%; } }
.navbar-brand img { height: 2rem; width: auto; }
CSS,

/** --------------------------------------------
 * Render function
 * -------------------------------------------- */
'render' => function (array $props, $page) {
    $id = 'header-' . uniqid();
    extract($props, EXTR_SKIP);

    // Items arrive resolved: URL, whether the link still points at something,
    // and which one is the page being served.
    $menu = get_menu_for_location((string) ($props['menu'] ?? 'main'));
    $localeLinks = page_locale_alternates($page);

    $renderItems = function (array $items, bool $nested = false) use (&$renderItems): void {
        foreach ($items as $index => $item) {
            $children = is_array($item['children'] ?? null) ? $item['children'] : [];
            $hasChildren = $children !== [];
            $itemId = 'menu-item-' . uniqid() . '-' . $index;
            $href = (string) ($item['url'] ?? '');
            $classes = $nested ? 'dropdown-submenu' : 'nav-item';
            if ($hasChildren) $classes .= ' dropdown';

            $linkClasses = ($nested ? 'dropdown-item' : 'nav-link')
                . (!empty($item['active']) ? ' active' : '')
                . ($hasChildren ? ' dropdown-toggle' : '');

            // A link that no longer resolves renders as text rather than as a
            // 404 — but a group still has to open its children.
            $isLink = $href !== '' || $hasChildren;
            ?>
            <li class="<?= e($classes) ?>">
                <?php if ($isLink): ?>
                    <a class="<?= e($linkClasses) ?>"
                       href="<?= e($href !== '' ? $href : '#') ?>"
                       target="<?= e($item['target'] ?? '_self') ?>"
                       <?php if (!empty($item['current'])): ?>aria-current="page"<?php endif; ?>
                       <?php if ($hasChildren): ?>id="<?= e($itemId) ?>" role="button" data-bs-toggle="dropdown" aria-expanded="false"<?php endif; ?>>
                        <?= e($item['label'] ?? '') ?>
                    </a>
                <?php else: ?>
                    <span class="<?= e($linkClasses) ?>"><?= e($item['label'] ?? '') ?></span>
                <?php endif; ?>
                <?php if ($hasChildren): ?>
                    <ul class="dropdown-menu"<?= $nested ? ' aria-labelledby="' . e($itemId) . '"' : '' ?>>
                        <?php $renderItems($children, true); ?>
                    </ul>
                <?php endif; ?>
            </li>
            <?php
        }
    };
    ?>
    <header id="<?= $id ?>" class="navbar navbar-expand-lg navbar-dark bg-dark">
        <div class="container px-5">
            <?php $brandLogo = site_logo_url(); ?>
            <a href="<?= e(locale_home_url()) ?>" class="navbar-brand">
                <?php if ($brandLogo !== ''): ?>
                    <img src="<?= e($brandLogo) ?>" alt="<?= e((string) localized_setting('site_title', current_locale(), theme_trans('site_home'))) ?>">
                <?php else: ?>
                    <?= e((string) localized_setting('site_title', current_locale(), 'Start Bootstrap')) ?>
                <?php endif; ?>
            </a>
            <form class="navbar-search" method="get" action="<?= e(locale_search_url()) ?>" role="search">
                <input type="search" name="q" value="<?= e($_GET['q'] ?? '') ?>"
                       placeholder="<?= e(theme_trans('search_header_placeholder')) ?>" aria-label="<?= e(theme_trans('search_label')) ?>">
            </form>

            <?php if (count($localeLinks) > 1): ?>
                <nav class="site-locales" aria-label="<?= e(theme_trans('language_switcher')) ?>">
                    <?php foreach ($localeLinks as $alternate): ?>
                        <a class="site-locale<?= $alternate['current'] ? ' is-current' : '' ?><?= $alternate['translated'] ? '' : ' is-fallback' ?>"
                           href="<?= e($alternate['url']) ?>"
                           hreflang="<?= e($alternate['code']) ?>"
                           lang="<?= e($alternate['code']) ?>"
                           <?php if ($alternate['current']): ?>aria-current="page"<?php endif; ?>><?= e($alternate['label']) ?></a>
                    <?php endforeach; ?>
                </nav>
            <?php endif; ?>

            <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#navbarSupportedContent" aria-controls="navbarSupportedContent" aria-expanded="false" aria-label="<?= e(theme_trans('toggle_navigation')) ?>"><span class="navbar-toggler-icon"></span></button>
            <nav class="collapse navbar-collapse site-header-menu" id="navbarSupportedContent" aria-label="<?= e(theme_trans('main_navigation')) ?>">
                <ul class="navbar-nav ms-auto mb-2 mb-lg-0">
                    <?php $renderItems($menu['items']); ?>
                </ul>
            </nav>
        </div>
    </header>
    <?php
},
];