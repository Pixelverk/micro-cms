<?php
// theme/components/team-member.php

return [

'label' => 'Team Member',
'description' => "One person: portrait, name and role.",

'schema' => [
    'name' => [
        'type' => 'text',
        'label' => 'Name',
        'required' => true,
        'default' => 'Team Member'
    ],
    'role' => [
        'type' => 'text',
        'label' => 'Role',
        'required' => true,
        'default' => 'Role'
    ],
    'image' => [
        'type' => 'image',
        'label' => 'Portrait',
        'required' => true,
        'default' => ':placeholder'
    ],
    'image_alt' => [
        'type' => 'text',
        'label' => 'Image Description',
        'required' => false,
        'default' => ''
    ],
],

'children' => 'none',
'allowed_children' => [],
'css' => '',

'render' => function (array $props, array $page, array &$collectedJs = [], array &$collectedCss = []) {
    $imageValue = (string) ($props['image'] ?? '');
    $imageAlt = trim((string) ($props['image_alt'] ?? ''));

    // A library image carries its own alt text; a theme filename has none, so
    // fall back to the visible name.
    if ($imageAlt === '' && !ctype_digit($imageValue)) {
        $imageAlt = (string) ($props['name'] ?? '');
    }

    // Square: the portrait slot is a circle of the reference's 150px.
    $imageAttrs = ['class' => 'img-fluid rounded-circle mb-4', 'ratio' => '1'];

    if ($imageAlt !== '') {
        $imageAttrs['alt'] = $imageAlt;
    }
    ?>
    <div class="col mb-5 mb-xl-0">
        <div class="text-center">
            <div class="team-portrait"><?= render_image($imageValue, $imageAttrs) ?></div>
            <h2 class="h5 fw-bolder"><?= e($props['name'] ?? '') ?></h2>
            <div class="fst-italic text-muted"><?= e($props['role'] ?? '') ?></div>
        </div>
    </div>
    <?php
},

'structured_data' => function (array $props, array $page): ?array {
    $name = trim((string) ($props['name'] ?? ''));

    if ($name === '') {
        return null;
    }

    $person = [
        '@type' => 'Person',
        'name'  => $name,
    ];

    $role = trim((string) ($props['role'] ?? ''));

    if ($role !== '') {
        $person['jobTitle'] = $role;
    }

    $image = resolve_image_value((string) ($props['image'] ?? ''), 512);

    if ($image !== '') {
        $person['image'] = absolute_url($image);
    }

    return $person;
},

];
