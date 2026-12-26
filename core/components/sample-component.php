<?php
// theme/components/component-name.php

return [

/** --------------------------------------------
 * User-facing name/label
 * -------------------------------------------- */
'label' => 'Sample Component',

/** --------------------------------------------
 * One line the component picker shows under the label (optional)
 * -------------------------------------------- */
'description' => 'What this component is for, in a sentence.',

/** --------------------------------------------
 * CMS-Editable Schema
 * -------------------------------------------- */
'schema' => [
    'title' => [
        'type' => 'text', // type of input field, text, textarea, checkbox, color, etc. Available ones listed in content-editor-templates.php
        'label' => 'Title',
        'default' => 'Default Title',
    ],
    // Add more fields here
],

/** --------------------------------------------
 * Child element options
 * -------------------------------------------- */
'children' => 'some', // 'any', 'none', or 'some'
'allowed_children' => ['child-component-name'], // only used if children='some'

/** --------------------------------------------
 * Component CSS (optional)
 * -------------------------------------------- */
'css' => <<<CSS
/* Component CSS here */
.component-name {
    padding: 2rem;
}
CSS,

/** --------------------------------------------
 * Component JS (optional)
 * -------------------------------------------- */
'js' => <<<JS
// Component JS here
console.log('Component loaded: component-name');
JS,

/** --------------------------------------------
 * Render function
 * -------------------------------------------- */
'render' => function (array $props, $page, array &$collectedJs = [], array &$collectedCss = []) {
    $id = 'component-' . uniqid();
    extract($props, EXTR_SKIP);
    ?>
    <div id="<?= $id ?>" class="component-name">
        <!-- Render dynamic content or children -->
        <?php if (!empty($children)) { render_components($children, $page, $collectedJs, $collectedCss); } ?>
    </div>
    <?php
},

/** --------------------------------------------
 * Structured data (optional)
 * -------------------------------------------- */
// Return one schema.org node or a list of them. Core adds @context and emits
// the result with the page's JSON-LD. Only mark up visible content.
'structured_data' => function (array $props, array $page): array {
    return [
        '@type' => 'CreativeWork',
        'name'  => (string) ($props['title'] ?? ''),
    ];
},

];
