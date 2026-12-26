<?php
// theme/components/breadcrumbs.php

return [

'label' => 'Breadcrumbs',
'description' => 'The page hierarchy trail.',

'schema' => [],
'children' => 'none',
'allowed_children' => [],

'render' => function (array $props, array $page, array &$collectedJs = [], array &$collectedCss = []) {
    $trail = theme_breadcrumb_trail($page);

    if (count($trail) < 2) {
        return;
    }
    ?>
    <nav class="breadcrumbs" aria-label="<?= e(theme_trans('breadcrumbs_label')) ?>">
        <div class="container">
            <ol class="breadcrumbs-list">
                <?php foreach ($trail as $crumb): ?>
                    <li>
                        <?php if (!empty($crumb['current'])): ?>
                            <span aria-current="page"><?= e((string) ($crumb['name'] ?? '')) ?></span>
                        <?php else: ?>
                            <a href="<?= e((string) ($crumb['url'] ?? '')) ?>"><?= e((string) ($crumb['name'] ?? '')) ?></a>
                        <?php endif; ?>
                    </li>
                <?php endforeach; ?>
            </ol>
        </div>
    </nav>
    <?php
},

'structured_data' => function (array $props, array $page): ?array {
    $trail = theme_breadcrumb_trail($page);

    if (count($trail) < 2) {
        return null;
    }

    $items = [];

    foreach ($trail as $index => $crumb) {
        $items[] = [
            '@type'    => 'ListItem',
            'position' => $index + 1,
            'name'     => (string) ($crumb['name'] ?? ''),
            'item'     => absolute_url((string) ($crumb['url'] ?? '')),
        ];
    }

    return [
        '@type'           => 'BreadcrumbList',
        'itemListElement' => $items,
    ];
},

];
