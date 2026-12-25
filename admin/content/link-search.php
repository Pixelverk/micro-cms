<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Content link search
|--------------------------------------------------------------------------
|
| Read-only JSON for the rich-text "Link to content" dialog. It lists the
| content the signed-in editor can reach in the editor's locale, with the
| public URL the inserted link should use.
|
*/

require_capability('content.view');

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    exit;
}

$locale = content_editor_requested_locale(
    isset($_GET['locale']) && is_string($_GET['locale']) ? $_GET['locale'] : null
);

if ($locale === null) {
    http_response_code(400);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['error' => 'Unknown locale']);
    exit;
}

$search = mb_strtolower(trim((string) ($_GET['q'] ?? '')));
$items  = [];

foreach (theme_config()['content_types'] ?? [] as $type => $config) {
    $rows     = list_content_admin((string) $type);
    $pathRows = content_path_rows((string) $type, $locale);
    $typeItems = [];

    foreach ($rows as $row) {
        if (!can_edit_content($row)) {
            continue;
        }

        $localized = content_with_locale($row, $locale);
        $title     = (string) ($localized['title'] ?? '');
        $typeLabel = (string) ($config['label'] ?? ucfirst((string) $type));
        $url       = content_url($row, $pathRows, $locale);

        if ($search !== '') {
            $haystack = mb_strtolower($title . "\n" . $url . "\n" . $typeLabel);

            if (!str_contains($haystack, $search)) {
                continue;
            }
        }

        $typeItems[] = [
            'id'         => (int) $row['id'],
            'type'       => (string) $type,
            'type_label' => $typeLabel,
            'title'      => $title !== '' ? $title : $url,
            'url'        => $url,
        ];
    }

    usort(
        $typeItems,
        static fn(array $a, array $b): int => strcmp(mb_strtolower($a['title']), mb_strtolower($b['title']))
    );

    foreach ($typeItems as $item) {
        $items[] = $item;
    }
}

header('Content-Type: application/json; charset=utf-8');
echo json_encode(['items' => $items], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
