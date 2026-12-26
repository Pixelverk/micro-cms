<?php
// theme/components/services-section.php

return [

'label' => 'Services Section',
'description' => "A heading beside a grid of service cards.",

'schema' => [
    'title' => [
        'type' => 'string',
        'label' => 'Services left title',
        'required' => true,
        'default' => 'Our Services'
    ],
],

'children' => 'some',
'allowed_children' => ['feature-card'],

'render' => function (array $props, array $page, array &$collectedJs = [], array &$collectedCss = []) {
    $id = 'services-' . uniqid();

    extract($props, EXTR_SKIP);

    // Optional prop: instances saved before the schema gained a title.
    $title = $title ?? '';

    ?>
    <section class="py-5" id="<?= $id ?>">
        <div class="container px-5 my-5">
            <div class="row gx-5">
                <div class="col-lg-4 mb-5 mb-lg-0"><h2 class="fw-bolder mb-0"><?= e($title) ?></h2></div>
                <div class="col-lg-8">
                    <div class="row gx-5 row-cols-1 row-cols-md-2">
                        <?php if (!empty($children)) { render_components($children, $page, $collectedJs, $collectedCss); } ?>
                    </div>
                </div>
            </div>
        </div>
    </section>
    <?php
},

'structured_data' => function (array $props, array $page): ?array {
    $services = [];

    foreach (($props['children'] ?? []) as $child) {
        if (!is_array($child) || ($child['type'] ?? '') !== 'feature-card') {
            continue;
        }

        $name = trim((string) ($child['props']['title'] ?? ''));

        if ($name === '') {
            continue;
        }

        $service = [
            '@type' => 'Service',
            'name'  => $name,
        ];

        $description = trim((string) ($child['props']['text'] ?? ''));

        if ($description !== '') {
            $service['description'] = $description;
        }

        $services[] = $service;
    }

    return $services === [] ? null : $services;
},

];
