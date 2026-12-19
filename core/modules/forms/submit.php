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
// Load config
// --------------------------------------------------
$theme     = theme_config();
$formTypes = $theme['form_types'] ?? [];

$formType = $_POST['form_type'] ?? null;

if (!$formType || !isset($formTypes[$formType])) {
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

$formConfig = $formTypes[$formType];
$fields     = $formConfig['fields'] ?? [];

if (!$fields) {
    http_response_code(500);
    echo json_encode(['error' => theme_trans('form_error_no_fields')]);
    exit;
}

// --------------------------------------------------
// Validate fields
// --------------------------------------------------
// The rules come from the theme's field definitions: required, the declared
// type, any length bound, and the options a select or radio offers.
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
$env      = config('env') ?? 'production';

$sent = true;

$settingKey = $formConfig['notification_email_setting'] ?? null;
$recipients = $settingKey ? form_notification_recipients((string) ($settings[$settingKey] ?? '')) : [];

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

    // Prefer reply-to if email field exists
    if (!empty($data['email']) && filter_var($data['email'], FILTER_VALIDATE_EMAIL)) {
        $headers[] = 'Reply-To: ' . $data['email'];
        $headers[] = 'From: ' . $data['email'];
    }

    if ($env !== 'production') {
        // Log instead of send
        $log = [
            'to'      => implode(', ', $recipients),
            'subject' => $subject,
            'body'    => $body,
            'headers' => $headers,
            'time'    => date('c'),
        ];

        file_put_contents(
            STORAGE_PATH . '/logs/forms.log',
            json_encode($log, JSON_PRETTY_PRINT) . "\n\n",
            FILE_APPEND
        );
    } else {
        // One message per address, so no recipient sees the others.
        foreach ($recipients as $recipient) {
            if (!mail($recipient, $subject, $body, implode("\r\n", $headers))) {
                $sent = false;
            }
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
