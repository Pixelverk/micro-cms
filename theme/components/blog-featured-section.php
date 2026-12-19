<?php
// theme/components/blog-featured-section.php

return [

'label' => 'Blog Featured Post Section',
'description' => "The newest or a chosen post, image beside the text.",
'schema' => [
    'title' => ['type' => 'text', 'label' => 'Section Title', 'required' => true, 'default' => 'Company Blog'],
    'post_id' => ['type' => 'text', 'label' => 'Featured Post ID (optional)', 'required' => false, 'default' => ''],
],
'children' => 'none',
'allowed_children' => [],
'css' => <<<CSS
.bg-featured-blog { min-height: 100%; background-position: center; background-size: cover; }
CSS,
'render' => function (array $props, array $page, array &$collectedJs = [], array &$collectedCss = []) {
    $id = 'blog-featured-' . uniqid();
    $posts = !empty($props['post_id']) ? [load_content_by_id((int) $props['post_id'])] : list_recent_content('blog_post', 1);
    $post = $posts[0] ?? null;
    if (!$post) return;

    $meta = $post['meta'] ?? [];
    $image = $meta['thumbnail'] ?? $meta['image'] ?? ':placeholder';
    $imageUrl = resolve_image_value((string) $image, 1200);
    $excerpt = $meta['excerpt'] ?? '';
    ?>
    <section id="<?= e($id) ?>" class="py-5">
        <div class="container px-5">
            <h2 class="fw-bolder fs-5 mb-4"><?= e($props['title'] ?? 'Company Blog') ?></h2>
            <div class="card border-0 shadow rounded-3 overflow-hidden">
                <div class="card-body p-0">
                    <div class="row gx-0">
                        <div class="col-lg-6 col-xl-5 py-lg-5">
                            <div class="p-4 p-md-5">
                                <div class="badge bg-primary bg-gradient rounded-pill mb-2"><?= e(theme_trans('badge_news')) ?></div>
                                <div class="h2 fw-bolder"><?= e($post['title']) ?></div>
                                <?php if ($excerpt): ?><p><?= e($excerpt) ?></p><?php endif; ?>
                                <a class="stretched-link text-decoration-none" href="<?= e(content_url($post)) ?>"><?= e(theme_trans('read_more')) ?> <?= theme_icon('arrow-right', 'theme-icon rtl-flip') ?></a>
                            </div>
                        </div>
                        <div class="col-lg-6 col-xl-7">
                            <?php if ($imageUrl !== ''): ?>
                                <div class="bg-featured-blog" style="background-image: url('<?= e($imageUrl) ?>')"></div>
                            <?php else: ?>
                                <div class="bg-featured-blog image-placeholder" aria-hidden="true"></div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </section>
    <?php
},
];