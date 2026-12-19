<?php
declare(strict_types=1);

// Delete a translation of the taxonomy named by ?type=.
$type = (string) ($_GET['type'] ?? '');

if (taxonomy_config($type) === null) {
    redirect_with_toast('dashboard', 'error', admin_trans('taxonomy_error_not_found', ['label' => 'Taxonomy']));
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit(admin_trans('error_method'));
}

require_capability('taxonomy.manage');

$id     = (int) ($_POST['id'] ?? 0);
$locale = trim((string) ($_POST['locale'] ?? ''));

if ($id < 1) {
    redirect_with_toast('taxonomy/edit', 'error', admin_trans('taxonomy_translation_not_found'), [
        'type' => $type,
        'id'   => $id,
    ]);
}

$stmt = db()->prepare("SELECT name FROM taxonomy WHERE id = ? AND taxonomy_type = ? LIMIT 1");
$stmt->execute([$id, $type]);
$name = $stmt->fetchColumn();

if ($name === false) {
    redirect_with_toast('taxonomy/edit', 'error', admin_trans('taxonomy_error_not_found', [
        'label' => taxonomy_label($type),
    ]), ['type' => $type, 'id' => $id]);
}

if (!delete_taxonomy_translation($type, $id, $locale)) {
    redirect_with_toast('taxonomy/edit', 'error', admin_trans('taxonomy_translation_not_found'), [
        'type' => $type,
        'id'   => $id,
    ]);
}

log_activity('taxonomy.translation_deleted', 'taxonomy', $id, (string) $name, [
    'kind'   => $type,
    'locale' => $locale,
]);

redirect_with_toast('taxonomy/edit', 'success', admin_trans('taxonomy_translation_deleted'), [
    'type' => $type,
    'id'   => $id,
]);
