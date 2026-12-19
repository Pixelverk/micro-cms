<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Search Results Layout
|--------------------------------------------------------------------------
|
| Variables available:
| - $page (array) → includes 'query', 'filters' and 'results'
| - $headerComponent / $footerComponent
| - &$collectedJs / &$collectedCss
|
*/

// List-page styling (shared with the taxonomy archives)
require theme('partials/taxonomy-archive.css.php');

$results = $page['results'] ?? ['items' => [], 'total' => 0, 'query' => '', 'page' => 1, 'pages' => 1];
$query   = (string) ($results['query'] ?? '');
$filters = $page['filters'] ?? [];
$theme   = theme_config();

// Render header
component($headerComponent, [], $page, $collectedJs, $collectedCss);

$action = locale_search_url();

// Preserve filters in pagination links.
$pageUrl = function (int $pageNumber) use ($action, $query, $filters): string {
    $params = array_filter([
        'q'    => $query,
        'type' => $filters['type'] ?? '',
        'page' => $pageNumber > 1 ? $pageNumber : '',
    ], static fn($value) => $value !== '' && $value !== null);

    if (!empty($filters['taxonomy']) && is_array($filters['taxonomy'])) {
        $params['taxonomy'] = $filters['taxonomy'];
    }

    return $action . ($params ? '?' . http_build_query($params) : '');
};
?>
<main id="main-content" class="search-page">
    <div class="inner flex-column search-inner">

        <header class="search-header">
            <h1><?= e($query !== '' ? theme_trans('search_results_title') : theme_trans('search_title')) ?></h1>

            <?php if ($query !== ''): ?>
                <p class="text-muted">
                    <?= e(theme_trans(
                        (int) $results['total'] === 1 ? 'search_result_count_one' : 'search_result_count_other',
                        ['count' => (int) $results['total'], 'query' => $query]
                    )) ?>
                </p>
            <?php endif; ?>

            <form class="search-form" method="get" action="<?= e($action) ?>" role="search">
                <input type="search" name="q" value="<?= e($query) ?>"
                       placeholder="<?= e(theme_trans('search_placeholder')) ?>" aria-label="<?= e(theme_trans('search_label')) ?>" required>

                <?php if (!empty($filters['type'])): ?>
                    <input type="hidden" name="type" value="<?= e($filters['type']) ?>">
                <?php endif; ?>

                <button type="submit" class="btn btn-primary"><?= e(theme_trans('search_title')) ?></button>
            </form>
        </header>

        <?php if ($query !== '' && !search_query_is_valid($query)): ?>
            <p class="search-empty">
                <?= e(theme_trans('search_min_length', ['min' => (int) search_min_length()])) ?>
            </p>
        <?php elseif ($query === ''): ?>
            <p class="search-empty"><?= e(theme_trans('search_prompt')) ?></p>
        <?php elseif (empty($results['items'])): ?>
            <p class="search-empty">
                <?= e(theme_trans('search_no_results', ['query' => $query])) ?>
            </p>
        <?php else: ?>
            <ul class="search-results">
                <?php foreach ($results['items'] as $item): ?>
                    <li class="search-result">
                        <h2>
                            <a href="<?= e($item['url']) ?>">
                                <?= search_highlight(e($item['title']), $query) ?>
                            </a>
                        </h2>

                        <?php if (!empty($item['excerpt'])): ?>
                            <p class="search-excerpt">
                                <?= search_highlight(e($item['excerpt']), $query) ?>
                            </p>
                        <?php endif; ?>

                        <p class="search-meta text-muted">
                            <span class="search-type"><?= e($theme['content_types'][$item['type']]['label'] ?? ucfirst($item['type'])) ?></span>
                            <?php if (!empty($item['published_at'])): ?>
                                &middot; <?= e(format_date((int) $item['published_at'], 'j M Y')) ?>
                            <?php endif; ?>
                        </p>
                    </li>
                <?php endforeach; ?>
            </ul>

            <?php if ((int) $results['pages'] > 1): ?>
                <nav class="search-pagination" aria-label="<?= e(theme_trans('search_pagination_label')) ?>">
                    <?php if ((int) $results['page'] > 1): ?>
                        <a class="btn btn-outline-primary" href="<?= e($pageUrl((int) $results['page'] - 1)) ?>">&larr; <?= e(theme_trans('pager_previous')) ?></a>
                    <?php endif; ?>

                    <span class="text-muted">
                        <?= e(theme_trans('pager_page_of', ['page' => (int) $results['page'], 'pages' => (int) $results['pages']])) ?>
                    </span>

                    <?php if ((int) $results['page'] < (int) $results['pages']): ?>
                        <a class="btn btn-outline-primary" href="<?= e($pageUrl((int) $results['page'] + 1)) ?>"><?= e(theme_trans('pager_next')) ?> &rarr;</a>
                    <?php endif; ?>
                </nav>
            <?php endif; ?>
        <?php endif; ?>

    </div>
</main>
<?php
component($footerComponent, [], $page, $collectedJs, $collectedCss);
