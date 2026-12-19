<?php
// theme/components/blog-card.php

return [

/** --------------------------------------------
 * User-facing name/label
 * -------------------------------------------- */
'label' => 'Blog Card',
'description' => "One post as a card: image, title, excerpt and author.",

/** --------------------------------------------
 * CMS-Editable Schema
 * -------------------------------------------- */
'schema' => [
    'title' => [
        'type' => 'string',
        'label' => 'Feature Title',
        'required' => true,
        'default' => 'Default Title'
    ],
    'text' => [
        'type' => 'string',
        'label' => 'Feature Text',
        'required' => true,
        'default' => 'Some quick example text to build on the card title and make up the bulk of the card content'
    ],
    'img' => [
        'type' => 'image',
        'label' => 'Blog image',
        'required' => false,
        'default' => ':placeholder'
    ],
    'img2' => [
        'type' => 'image',
        'label' => 'Author image',
        'required' => false,
        'default' => ':placeholder'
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
'css' => '',

/** --------------------------------------------
 * Render function
 * -------------------------------------------- */
'render' => function (array $props, array $page, array &$collectedJs = [], array &$collectedCss = []) {
    $id = 'blog-card-' . uniqid();

    extract($props, EXTR_SKIP);

    ?>
    <div id="<?= $id ?>" class="col-lg-4 mb-5">
        <div class="card h-100 shadow border-0">
            <?= render_image($img ?? '', ['class' => 'card-img-top', 'alt' => '...']) ?>
            <div class="card-body p-4">
                <div class="badge bg-primary bg-gradient rounded-pill mb-2"><?= e(theme_trans('badge_news')) ?></div>
                <a class="text-decoration-none link-dark stretched-link" href="#!"><h2 class="h5 card-title mb-3"><?= e($title)?></h2></a>
                <p class="card-text mb-0"><?= e($text)?></p>
            </div>
            <div class="card-footer p-4 pt-0 bg-transparent border-top-0">
                <div class="d-flex align-items-end justify-content-between">
                    <div class="d-flex align-items-center">
                        <div class="avatar me-3"><?= render_image($img2 ?? '', ['class' => 'rounded-circle', 'alt' => '...', 'ratio' => '1']) ?></div>
                        <div class="small">
                            <div class="fw-bold"><?= e(theme_trans('blog_card_author')) ?></div>
                            <div class="text-muted"><?= e(theme_trans('blog_card_meta')) ?></div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
    <?php
},

];