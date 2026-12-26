<?php
// admin/partials/sidebar.php

$theme = theme_config();

// The current admin page, e.g. "content/edit" (query string stripped).
$currentPath = trim((string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH), '/');
$currentPath = (string) preg_replace('#^admin/?#', '', $currentPath);

// The content type shown by the current request (the content list defaults
// to the first type when none is chosen).
$currentType = (string) ($_GET['type'] ?? '');

$contentTypes = $theme['content_types'] ?? [];
if ($currentType === '') {
    $currentType = (string) (array_key_first($contentTypes) ?? 'page');
}

$formTypes = form_definition_map();
$taxonomies = theme_taxonomies();
$siteTitle = admin_site_title();

$sidebarSectionOpen = static function (string $key, string $label, int $linkCount, bool $open): void {
    if ($linkCount > 1) {
        echo '<details class="sidebar-section sidebar-group" data-sidebar-group="' . e($key) . '"' . ($open ? ' open' : '') . '>';
        echo '<summary class="sidebar-title">' . e($label) . '</summary>';

        return;
    }

    echo '<div class="sidebar-section"><div class="sidebar-title">' . e($label) . '</div>';
};

$sidebarSectionClose = static function (int $linkCount): void {
    echo $linkCount > 1 ? '</details>' : '</div>';
};

?>

<nav class="sidebar" id="admin-sidebar" aria-label="<?= e(admin_trans('nav_aria_main')) ?>">

    <div class="sidebar-header">
        <a class="sidebar-brand" href="<?= url('admin/dashboard') ?>" title="<?= e($siteTitle) ?>">
            <span class="sidebar-brand-mark" aria-hidden="true">MC</span>
            <span class="sidebar-brand-text">
                <span class="sidebar-brand-name"><?= e($siteTitle) ?></span>
                <?php if ($siteTitle !== 'Micro CMS'): ?>
                    <span class="sidebar-brand-product">Micro CMS</span>
                <?php endif; ?>
            </span>
        </a>
    </div>

    <div class="sidebar-section">
        <div class="sidebar-title"><?= e(admin_trans('nav_welcome')) ?></div>
        
        <a href="<?= url('admin/dashboard') ?>" <?= admin_nav_link_attributes(admin_nav_active('dashboard', $currentPath)) ?> data-label="Dashboard">
            <span class="sidebar-icon"><?= icon('view-grid', 20) ?></span>
            <?= e(admin_trans('nav_dashboard')) ?>
        </a>
    </div>

    <?php
    $contentLinkCount = count($contentTypes);
    $contentOpen = in_array($currentPath, ['content', 'content/edit'], true);
    $sidebarSectionOpen('content', admin_trans('nav_content'), $contentLinkCount, $contentOpen);
    ?>
        <?php foreach ($contentTypes as $type => $config): ?>
            <a href="<?= url('admin/content') . '?type=' . $type ?>"
               <?= admin_nav_link_attributes(admin_nav_content_type_active($type, $currentPath, $currentType)) ?>
               data-label="<?= e($config['label']) ?>"
               >
               <span class="sidebar-icon"><?= icon('post', 20) ?></span>
               <?= e($config['label'] ?? ucfirst($type)) . 's' ?>
            </a>
        <?php endforeach; ?>
    <?php $sidebarSectionClose($contentLinkCount); ?>

    <?php
    if ($taxonomies && admin_can_open('taxonomy')):
        $taxonomyLinkCount = count($taxonomies);
        $taxonomyOpen = in_array($currentPath, ['taxonomy', 'taxonomy/edit'], true);
        $sidebarSectionOpen('collections', admin_trans('nav_collections'), $taxonomyLinkCount, $taxonomyOpen);
    ?>

        <?php foreach ($taxonomies as $taxonomyName => $taxonomyConfig): ?>
        <a href="<?= url('admin/taxonomy') . '?type=' . urlencode($taxonomyName) ?>"
           <?= admin_nav_link_attributes(admin_nav_taxonomy_active($taxonomyName, $currentPath)) ?>
           data-label="<?= e(taxonomy_label($taxonomyName, true)) ?>">
            <span class="sidebar-icon"><?= icon(!empty($taxonomyConfig['multiple']) ? 'label' : 'bookmark-book', 20) ?></span>
            <?= e(taxonomy_label($taxonomyName, true)) ?>
        </a>
        <?php endforeach; ?>

    <?php
        $sidebarSectionClose($taxonomyLinkCount);
    endif;
    ?>

    <?php
    $formsLinkCount = (admin_can_open('forms') ? 1 : 0)
        + (admin_can_open('messages') ? count($formTypes) : 0);

    if ($formsLinkCount > 0):
        $formsOpen = admin_nav_active('forms', $currentPath) === 'active' || $currentPath === 'messages';
        $sidebarSectionOpen('forms', admin_trans('nav_forms'), $formsLinkCount, $formsOpen);
    ?>

        <?php if (admin_can_open('forms')): ?>
            <a href="<?= url('admin/forms') ?>"
               <?= admin_nav_link_attributes(admin_nav_active('forms', $currentPath)) ?>
               data-label="<?= e(admin_trans('nav_manage_forms')) ?>">
                <span class="sidebar-icon"><?= icon('edit', 20) ?></span>
                <?= e(admin_trans('nav_manage_forms')) ?>
            </a>
        <?php endif; ?>

        <?php if (admin_can_open('messages')): ?>
            <?php foreach ($formTypes as $type => $config): ?>
                <a href="<?= url('admin/messages') . '?form=' . e($type) ?>"
                <?= admin_nav_link_attributes(admin_nav_form_type_active($type, $currentPath, $formTypes)) ?>
                data-label="<?= e($config['label'] ?? ucfirst($type)) ?>"
                >
                    <span class="sidebar-icon"><?= icon('mail-in', 20) ?></span>
                    <?= e($config['label'] ?? ucfirst($type)) ?>
                </a>
            <?php endforeach; ?>
        <?php endif; ?>

    <?php
        $sidebarSectionClose($formsLinkCount);
    endif;
    ?>

    <?php
    $siteLinkCount = (int) admin_can_open('media')
        + (int) admin_can_open('menu')
        + (int) admin_can_open('redirects');

    if ($siteLinkCount > 0):
        $siteOpen = in_array($currentPath, ['media', 'menu', 'menu/edit', 'redirects'], true);
        $sidebarSectionOpen('site', admin_trans('nav_site'), $siteLinkCount, $siteOpen);
    ?>

        <?php if (admin_can_open('media')): ?>
        <a href="<?= url('admin/media') ?>" <?= admin_nav_link_attributes(admin_nav_active('media', $currentPath)) ?> data-label="Media">
            <span class="sidebar-icon"><?= icon('media-image', 20) ?></span>
            <?= e(admin_trans('nav_media')) ?>
        </a>
        <?php endif; ?>

        <?php if (admin_can_open('menu')): ?>
        <a href="<?= url('admin/menu/edit') ?>" <?= admin_nav_link_attributes(admin_nav_active('menu', $currentPath)) ?> data-label="Menus">
            <span class="sidebar-icon"><?= icon('menu', 20) ?></span>
            <?= e(admin_trans('nav_menus')) ?>
        </a>
        <?php endif; ?>

        <?php if (admin_can_open('redirects')): ?>
        <a href="<?= url('admin/redirects') ?>" <?= admin_nav_link_attributes(admin_nav_active('redirects', $currentPath)) ?> data-label="<?= e(admin_trans('nav_redirects')) ?>">
            <span class="sidebar-icon"><?= icon('open-in-browser', 20) ?></span>
            <?= e(admin_trans('nav_redirects')) ?>
        </a>
        <?php endif; ?>
    <?php
        $sidebarSectionClose($siteLinkCount);
    endif;
    ?>

    <?php
    $reportsLinkCount = 1
        + (int) admin_can_open('activity')
        + (int) admin_can_open('health');
    $reportsOpen = in_array($currentPath, ['analytics', 'activity', 'health'], true);
    $sidebarSectionOpen('reports', admin_trans('nav_reports'), $reportsLinkCount, $reportsOpen);
    ?>

        <a href="<?= url('admin/analytics') ?>" <?= admin_nav_link_attributes(admin_nav_active('analytics', $currentPath)) ?> data-label="Analytics">
            <span class="sidebar-icon"><?= icon('clipboard-check', 20) ?></span>
            <?= e(admin_trans('nav_analytics')) ?>
        </a>

        <?php if (admin_can_open('activity')): ?>
        <a href="<?= url('admin/activity') ?>" <?= admin_nav_link_attributes(admin_nav_active('activity', $currentPath)) ?> data-label="<?= e(admin_trans('nav_activity')) ?>">
            <span class="sidebar-icon"><?= icon('clock', 20) ?></span>
            <?= e(admin_trans('nav_activity')) ?>
        </a>
        <?php endif; ?>

        <?php if (admin_can_open('health')): ?>
        <a href="<?= url('admin/health') ?>" <?= admin_nav_link_attributes(admin_nav_active('health', $currentPath)) ?> data-label="<?= e(admin_trans('nav_health')) ?>">
            <span class="sidebar-icon"><?= icon('heart-pulse', 20) ?></span>
            <?= e(admin_trans('nav_health')) ?>
        </a>
        <?php endif; ?>
    <?php $sidebarSectionClose($reportsLinkCount); ?>

    <?php
    $systemLinkCount = (int) admin_can_open('settings')
        + (int) admin_can_open('user')
        + (int) admin_can_open('utilities')
        + (int) admin_can_open('updates')
        + (int) (admin_can_open('promote') && config('env') === 'local');

    if ($systemLinkCount > 0):
        $systemOpen = in_array($currentPath, ['settings', 'utilities', 'updates', 'promote'], true)
            || admin_nav_active('user', $currentPath) === 'active';
        $sidebarSectionOpen('system', admin_trans('nav_system'), $systemLinkCount, $systemOpen);
    ?>

        <?php if (admin_can_open('settings')): ?>
        <a href="<?= url('admin/settings') ?>" <?= admin_nav_link_attributes(admin_nav_active('settings', $currentPath)) ?> data-label="Settings">
            <span class="sidebar-icon"><?= icon('settings', 20) ?></span>
            <?= e(admin_trans('nav_settings')) ?>
        </a>
        <?php endif; ?>

        <?php if (admin_can_open('user')): ?>
        <a href="<?= url('admin/user') ?>" <?= admin_nav_link_attributes(admin_nav_active('user', $currentPath)) ?> data-label="Users">
            <span class="sidebar-icon"><?= icon('group', 20) ?></span>
            <?= e(admin_trans('nav_users')) ?>
        </a>
        <?php endif; ?>

        <?php if (admin_can_open('utilities')): ?>
        <a href="<?= url('admin/utilities') ?>" <?= admin_nav_link_attributes(admin_nav_active('utilities', $currentPath)) ?> data-label="Utilities">
            <span class="sidebar-icon"><?= icon('wrench', 20) ?></span>
            <?= e(admin_trans('nav_utilities')) ?>
        </a>
        <?php endif; ?>

        <?php if (admin_can_open('updates')): ?>
        <a href="<?= url('admin/updates') ?>" <?= admin_nav_link_attributes(admin_nav_active('updates', $currentPath)) ?> data-label="Updates">
            <span class="sidebar-icon"><?= icon('download', 20) ?></span>
            <?= e(admin_trans('nav_updates')) ?>
        </a>
        <?php endif; ?>

        <?php if (admin_can_open('promote') && config('env') === 'local'): ?>
        <a href="<?= url('admin/promote') ?>" <?= admin_nav_link_attributes(admin_nav_active('promote', $currentPath)) ?> data-label="<?= e(admin_trans('nav_go_live')) ?>">
            <span class="sidebar-icon"><?= icon('arrow-up', 20) ?></span>
            <?= e(admin_trans('nav_go_live')) ?>
        </a>
        <?php endif; ?>
    <?php
        $sidebarSectionClose($systemLinkCount);
    endif;
    ?>

    <div class="sidebar-section">
        <div class="sidebar-title"><?= e(admin_trans('nav_help')) ?></div>

        <a href="<?= url('admin/docs') ?>" <?= admin_nav_link_attributes(admin_nav_active('docs', $currentPath)) ?> data-label="<?= e(admin_trans('nav_docs')) ?>">
            <span class="sidebar-icon"><?= icon('book', 20) ?></span>
            <?= e(admin_trans('nav_docs')) ?>
        </a>
    </div>

    <div class="sidebar-section sidebar-footer">
        <form method="post" action="<?= url('admin/auth/logout') ?>">
            <?= csrf_field() ?>
            <button type="submit" class="sidebar-link danger sidebar-logout" data-label="Logout">
                <span class="sidebar-icon"><?= icon('log-out', 20, 'rtl-flip') ?></span>
                <?= e(admin_trans('nav_logout')) ?>
            </button>
        </form>
    </div>
</nav>
