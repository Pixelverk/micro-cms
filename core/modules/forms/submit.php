<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => theme_trans('form_error_method')]);
    exit;
}

// --------------------------------------------------
// Honeypot (bots)
// --------------------------------------------------
if (!empty($_POST['company'])) {
    // Pretend success to confuse bots
    echo json_encode(['success' => true]);
    exit;
}

// --------------------------------------------------
// Load the form definition
// --------------------------------------------------
$formType   = isset($_POST['form_type']) && is_string($_POST['form_type']) ? (string) $_POST['form_type'] : '';
$formConfig = form_definition($formType);

if ($formConfig === null) {
    http_response_code(400);
    echo json_encode(['error' => theme_trans('form_error_invalid_type')]);
    exit;
}

// --------------------------------------------------
// Signed token (cache-safe CSRF for public forms)
// --------------------------------------------------
$submittedToken = $_POST['_form_token'] ?? null;

if (!form_token_check((string) $formType, is_string($submittedToken) ? $submittedToken : null)) {
    http_response_code(419);
    echo json_encode([
        'error' => theme_trans('form_error_expired'),
        'stale' => true,
    ]);
    exit;
}

// --------------------------------------------------
// Simple per-IP rate limit
// --------------------------------------------------
if (!form_rate_limit_ok((string) $formType)) {
    http_response_code(429);
    echo json_encode(['error' => theme_trans('form_error_rate_limit')]);
    exit;
}

$fields = $formConfig['fields'] ?? [];

if (!$fields) {
    http_response_code(500);
    echo json_encode(['error' => theme_trans('form_error_no_fields')]);
    exit;
}

// --------------------------------------------------
// Validate fields
// --------------------------------------------------
// The rules come from the form definition: required, the declared type, any
// length bound, and the options a select or radio offers.
$validation = form_submission_validate($fields, $_POST, (string) $formType);
$data       = $validation['data'];
$errors     = $validation['errors'];

if ($errors) {
    http_response_code(422);
    echo json_encode([
        'error'  => theme_trans('form_error_validation'),
        'fields' => $errors,
    ]);
    exit;
}

// --------------------------------------------------
// Store submission
// --------------------------------------------------
$pdo = db();
$now = time();

if (($formConfig['store_submission'] ?? true) === true) {

    $pageId = isset($_POST['page_id']) && is_numeric($_POST['page_id'])
        ? (int) $_POST['page_id']
        : null;

    $ipAddress = $_SERVER['REMOTE_ADDR'] ?? null;
    $userAgent = $_SERVER['HTTP_USER_AGENT'] ?? null;

    $stmt = $pdo->prepare("
        INSERT INTO form_submissions (
            form_type,
            page_id,
            data,
            ip_address,
            user_agent,
            created_at,
            updated_at
        )
        VALUES (
            :form_type,
            :page_id,
            :data,
            :ip_address,
            :user_agent,
            :created_at,
            :updated_at
        )
    ");

    $stmt->execute([
        'form_type'  => $formType,
        'page_id'    => $pageId,
        'data'       => json_encode($data, JSON_THROW_ON_ERROR),
        'ip_address' => $ipAddress,
        'user_agent' => $userAgent,
        'created_at' => $now,
        'updated_at' => $now,
    ]);
}

// --------------------------------------------------
// Email notification (optional)
// --------------------------------------------------
$settings = load_settings();

$sent = true;

$recipients = [];

if ($formConfig['notifications_enabled'] ?? true) {
    // A form's own recipients override the site's contact address.
    $recipients = form_notification_recipients((string) ($formConfig['notification_emails'] ?? ''));

    if (!$recipients) {
        $recipients = form_notification_recipients((string) ($settings['contact_email'] ?? ''));
    }
}

if ($recipients) {

    $subject = "New {$formConfig['label']} submission";

    $body = '';
    foreach ($data as $key => $value) {
        $label = (string) ($fields[$key]['label'] ?? form_submission_field_label((string) $key));
        $body .= $label . ": {$value}\n";
    }

    $headers = [
        'Content-Type: text/plain; charset=UTF-8',
    ];

    // Prefer reply-to from the first email field, whatever the admin called it.
    foreach ($fields as $fieldName => $fieldRules) {
        if (!is_array($fieldRules)) {
            continue;
        }

        $fieldType = (string) ($fieldRules['type'] ?? (!empty($fieldRules['email']) ? 'email' : 'text'));
        $fieldValue = (string) ($data[(string) $fieldName] ?? '');

        if ($fieldType === 'email' && validate_email($fieldValue)) {
            $headers[] = 'Reply-To: ' . $fieldValue;
            break;
        }
    }

    // One message per address, so no recipient sees the others.
    foreach ($recipients as $recipient) {
        if (!mail_send($recipient, $subject, $body, $headers)) {
            $sent = false;
        }
    }
}

if (!$sent) {
    http_response_code(500);
    echo json_encode(['error' => theme_trans('form_error_notification')]);
    exit;
}

// --------------------------------------------------
// Success
// --------------------------------------------------
$redirect = $_POST['redirect_url'] ?? null;

$response = ['success' => true];

if ($redirect) {
    $response['redirect'] = $redirect;
}

echo json_encode($response);
exit;
