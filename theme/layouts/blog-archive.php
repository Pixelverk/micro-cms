<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Taxonomy Archive Layout (Enhanced)
|--------------------------------------------------------------------------
|
| Variables available:
| - $page (array) → includes 'taxonomy' and 'items'
| - $headerComponent
| - $footerComponent
| - &$collectedJs
| - &$collectedCss
|
*/
// Archive styling (injected as inline CSS, only on pages that need it)
require theme('partials/taxonomy-archive.css.php');

// Render header
component($headerComponent, [], $page, $collectedJs, $collectedCss);

// Main content
echo '<main id="main-content" class="taxonomy-archive-page blog-archive-page">';
component('breadcrumbs', [], $page, $collectedJs, $collectedCss);
echo '<div class="inner flex-column">';

$taxonomy = $page['taxonomy'] ?? null;
$items    = $page['items'] ?? [];

if (!$taxonomy) {
    echo '<p>' . e(theme_trans('taxonomy_not_found')) . '</p>';
} else {
    $typeName  = (string) ($taxonomy['taxonomy_type'] ?? '');
    $typeKey   = 'taxonomy_' . $typeName . '_label';
    $typeLabel = theme_trans($typeKey);

    if ($typeLabel === $typeKey) {
        $typeLabel = (string) ($page['taxonomy_config']['label'] ?? $typeName);
    }

    $description = trim((string) ($taxonomy['description'] ?? ''));

    echo '<header>';
    echo '<h1>' . e($taxonomy['name']) . '</h1>';
    echo '<p>' . e(theme_trans('taxonomy_type_label', ['type' => $typeLabel])) . '</p>';
    if ($description !== '') {
        echo '<p class="taxonomy-description">' . nl2br(e($description)) . '</p>';
    }
    echo '</header>';

    if (empty($items)) {
        echo '<p>' . e(theme_trans('taxonomy_empty', ['type' => $typeLabel])) . '</p>';
    } else {
        echo '<ul class="taxonomy-items">';
        foreach ($items as $item) {
            $title = e($item['title'] ?? theme_trans('untitled'));
            $url   = e(content_url($item));

            echo '<li class="taxonomy-item">';

            // Optional thumbnail
            if (!empty($item['meta']['thumbnail'])) {
                echo "<a href=\"{$url}\">" . render_image($item['meta']['thumbnail'], ['class' => 'taxonomy-item-thumb', 'alt' => $item['title'] ?? theme_trans('untitled')]) . '</a>';
            }

            // Title
            echo "<h2><a href=\"{$url}\">{$title}</a></h2>";

            // Published date
            if (!empty($item['published_at'])) {
                $date = format_date((int) $item['published_at']);
                echo '<p class="taxonomy-item-date">' . e(theme_trans('taxonomy_published', ['date' => $date])) . '</p>';
            }

            // Optional excerpt
            if (!empty($item['meta']['excerpt'])) {
                $excerpt = e($item['meta']['excerpt']);
                echo "<p class=\"taxonomy-item-excerpt\">{$excerpt}</p>";
            }

            // Categories & Tags
            $itemTaxonomies = content_taxonomies($item);
            $categories = array_column($itemTaxonomies['category'] ?? [], 'name');
            $tags       = array_column($itemTaxonomies['tag'] ?? [], 'name');

            if ($categories) {
                echo '<span class="taxonomy-categories">' . e(theme_trans('taxonomy_category_label')) . ': ' . implode(', ', array_map('e', $categories)) . '</span>';
            }
            if ($tags) {
                echo '<span class="taxonomy-tags">' . e(theme_trans('taxonomy_tags_label')) . ': ' . implode(', ', array_map('e', $tags)) . '</span>';
            }

            echo '</li>';
        }
        echo '</ul>';

        // Prev/next for this archive (only renders when there is more than one page).
        // The partial reads $pagination; the layout holds it under $page.
        $pagination = $page['pagination'] ?? null;
        $pagerUrl   = url($page['path'] ?? '');
        $pagerLabel = theme_trans('pager_blog_archive');
        require theme('partials/pager.php');
    }
}
echo '</div>';
echo '</main>';

// Render footer
component($footerComponent, [], $page, $collectedJs, $collectedCss);
