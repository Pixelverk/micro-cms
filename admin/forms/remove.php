<?php
declare(strict_types=1);

require_capability('forms.manage');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit(admin_trans('error_method'));
}

$slug = trim((string) ($_POST['slug'] ?? ''));
$form = form_definition($slug);

if ($form === null) {
    redirect_with_toast('forms', 'error', admin_trans('forms_manage_error_not_found'));
}

db()->prepare('DELETE FROM form_definitions WHERE slug = :slug')->execute(['slug' => $slug]);

log_activity('form.deleted', 'form', null, (string) $form['label'], ['slug' => $slug]);
invalidate_cache();

redirect_with_toast('forms', 'success', admin_trans('forms_manage_deleted', ['name' => $form['label']]));
