<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Form inbox end to end
|--------------------------------------------------------------------------
|
| The parts that only exist through a real request: the inbox renders with
| filters and paging, a status change actually persists, a tampered status is
| refused, and the CSV download returns a parseable attachment.
|
| Re-executes itself with CMS_TEST_FORMS=1, so only the child starts a server.
|
*/

if (getenv('CMS_TEST_FORMS') !== '1') {
    $child = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__);

    $output = [];
    $exitCode = 0;
    exec('CMS_TEST_FORMS=1 ' . $child . ' 2>&1', $output, $exitCode);

    echo implode("\n", $output), "\n";
    exit($exitCode);
}

require __DIR__ . '/bootstrap.php';

if (!extension_loaded('curl')) {
    echo "FAIL forms-http suite — the curl extension is required\n";
    exit(1);
}

$port      = 9000 + random_int(0, 300);
$base      = "http://127.0.0.1:{$port}";
$cookieJar = test_tmp_root() . '/cookies.txt';

test_fresh_database();

$server = proc_open(
    [PHP_BINARY, '-S', "127.0.0.1:{$port}", __DIR__ . '/router.php'],
    [0 => ['pipe', 'r'], 1 => ['file', test_tmp_root() . '/forms-http-server.log', 'a'], 2 => ['file', test_tmp_root() . '/forms-http-server.log', 'a']],
    $pipes,
    CMS_PATH,
    ['CMS_CONFIG_FILE' => CMS_PATH . '/tests/config.server.php'] + $_ENV
);

if (!is_resource($server)) {
    echo "FAIL forms-http suite — could not start the test server\n";
    exit(1);
}

function inbox_http(string $method, string $url, bool $useCookies = true, array $post = []): array
{
    global $cookieJar;

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_TIMEOUT        => 10,
        CURLOPT_CUSTOMREQUEST  => strtoupper($method),
        CURLOPT_HEADER         => true,
    ]);

    if ($useCookies) {
        curl_setopt($ch, CURLOPT_COOKIEJAR, $cookieJar);
        curl_setopt($ch, CURLOPT_COOKIEFILE, $cookieJar);
    }

    if ($post) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post));
    }

    $response = curl_exec($ch);
    $headerSize = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    $status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $error = curl_error($ch);
    curl_close($ch);

    if ($response === false) {
        throw new RuntimeException("request failed: {$error}");
    }

    return [$status, substr($response, $headerSize), substr($response, 0, $headerSize)];
}

function inbox_login(string $base, string $username = 'admin', string $password = 'admin'): void
{
    global $cookieJar;

    file_put_contents($cookieJar, '');

    [, $loginPage] = inbox_http('GET', $base . '/admin/login');

    if (!preg_match('/name="_token" value="([^"]+)"/', $loginPage, $matches)) {
        throw new RuntimeException('login page did not contain a CSRF token');
    }

    [$status] = inbox_http('POST', $base . '/admin/login', true, [
        'username' => $username,
        'password' => $password,
        '_token'   => $matches[1],
    ]);

    if ($status !== 302) {
        throw new RuntimeException("login failed with status {$status}");
    }
}

function inbox_csrf_token(string $base, string $path = '/admin/messages'): string
{
    [, $page] = inbox_http('GET', $base . $path);

    if (!preg_match('/name="_token" value="([^"]+)"/', $page, $matches)) {
        throw new RuntimeException("no CSRF token on {$path}");
    }

    return $matches[1];
}

/**
 * A fresh signed token for a public form.
 */
function inbox_form_token(string $base, string $formType): string
{
    [, $body] = inbox_http('GET', $base . '/form-token?form_type=' . urlencode($formType), false);

    return (string) (json_decode($body, true)['token'] ?? '');
}

/**
 * Insert a submission straight into the table.
 *
 * @param array<string, mixed> $data
 */
function inbox_seed(string $formType, array $data, string $status = 'new', ?int $createdAt = null): int
{
    $now = $createdAt ?? time();

    db()->prepare("
        INSERT INTO form_submissions (form_type, data, status, created_at, updated_at)
        VALUES (:form_type, :data, :status, :created_at, :updated_at)
    ")->execute([
        'form_type'  => $formType,
        'data'       => json_encode($data, JSON_THROW_ON_ERROR),
        'status'     => $status,
        'created_at' => $now,
        'updated_at' => $now,
    ]);

    return (int) db()->lastInsertId();
}

function inbox_status(int $id): string
{
    return (string) db()->query("SELECT status FROM form_submissions WHERE id = {$id}")->fetchColumn();
}

/**
 * The mail settings a test may change, and their current values.
 *
 * @return array<string, mixed>
 */
function inbox_mail_snapshot(): array
{
    $keys = [
        'mail_transport',
        'mail_host',
        'mail_port',
        'mail_encryption',
        'mail_username',
        'mail_password',
        'mail_from_address',
        'mail_from_name',
        'contact_email',
    ];
    $settings = load_settings();
    $snapshot = [];

    foreach ($keys as $key) {
        $snapshot[$key] = array_key_exists($key, $settings) ? $settings[$key] : null;
    }

    return $snapshot;
}

/**
 * @param array<string, mixed> $snapshot
 */
function inbox_mail_restore(array $snapshot): void
{
    foreach ($snapshot as $key => $value) {
        if ($value === null) {
            db()->prepare('DELETE FROM settings WHERE `key` = :key')->execute(['key' => $key]);
        } else {
            set_setting($key, $value);
        }
    }

    load_settings(true);
}

/**
 * Make the next send fail early, without opening a socket.
 */
function inbox_mail_fail(): void
{
    save_settings([
        'mail_transport' => 'smtp',
        'mail_host'      => '',
    ]);
}

/**
 * Turn on a form's auto-reply and return the definition values to restore.
 *
 * @return array<string, mixed>
 */
function inbox_auto_reply_enable(string $slug, string $subject, string $body): array
{
    $stmt = db()->prepare(
        "SELECT notifications_enabled, auto_reply_enabled, auto_reply_subject, auto_reply_body
         FROM form_definitions
         WHERE slug = :slug"
    );
    $stmt->execute(['slug' => $slug]);
    $original = $stmt->fetch(PDO::FETCH_ASSOC);

    db()->prepare("
        UPDATE form_definitions
        SET notifications_enabled = 1,
            auto_reply_enabled = 1,
            auto_reply_subject = :subject,
            auto_reply_body = :body
        WHERE slug = :slug
    ")->execute(['subject' => $subject, 'body' => $body, 'slug' => $slug]);

    return is_array($original) ? $original : [];
}

/**
 * @param array<string, mixed> $original
 */
function inbox_auto_reply_restore(string $slug, array $original): void
{
    db()->prepare("
        UPDATE form_definitions
        SET notifications_enabled = :notifications_enabled,
            auto_reply_enabled = :auto_reply_enabled,
            auto_reply_subject = :auto_reply_subject,
            auto_reply_body = :auto_reply_body
        WHERE slug = :slug
    ")->execute([
        'notifications_enabled' => $original['notifications_enabled'] ?? 1,
        'auto_reply_enabled'    => $original['auto_reply_enabled'] ?? 0,
        'auto_reply_subject'    => $original['auto_reply_subject'] ?? null,
        'auto_reply_body'       => $original['auto_reply_body'] ?? null,
        'slug'                  => $slug,
    ]);
}

// Wait for the server.
$ready = false;
for ($i = 0; $i < 60; $i++) {
    $ch = curl_init($base . '/');
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 2]);
    curl_exec($ch);
    $status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);

    if ($status > 0) {
        $ready = true;
        break;
    }

    usleep(100000);
}

if (!$ready) {
    proc_terminate($server);
    echo "FAIL forms-http suite — server never became ready\n";
    exit(1);
}

t('the inbox renders submissions with a status control', function () use ($base) {
    inbox_login($base);

    $id = inbox_seed('contact', ['name' => 'Inbox Render', 'email' => 'render@example.com', 'message' => 'Hello']);

    [$status, $body] = inbox_http('GET', $base . '/admin/messages');

    assert_eq(200, $status);
    assert_contains('Inbox Render', $body, 'the row is listed');
    assert_contains('render@example.com', $body, 'and its details are available');
    assert_contains('status-new', $body, 'the status badge renders');
    assert_contains('name="row_id" value="' . $id . '"', $body, 'a per-row status control exists');
    assert_contains('name="row_status"', $body);

    // The status must save from the control itself: no submit button, and the
    // select carries the marker the page script binds its change listener to.
    assert_contains('data-autosubmit', $body, 'choosing a status submits the row');
    assert_not_contains('js-row-status-save', $body, 'no submit button beside the select');
	assert_contains('messages-select-all', $body, 'and a bulk selector');
});

t('forms link to their inboxes and inboxes link back to the form', function () use ($base) {
    inbox_login($base);

    $id = inbox_seed('contact', ['name' => 'Navigation check']);

    try {
        [$status, $formsPage] = inbox_http('GET', $base . '/admin/forms', true);
        assert_eq(200, $status);
        assert_contains(
            'aria-label="' . admin_trans('forms_manage_submissions_for', ['name' => 'Contact']) . '"',
            $formsPage,
            'the submission count names the form inbox'
        );
        assert_contains(
            'href="' . url('admin/messages') . '?form=contact"',
            $formsPage,
            'the submission count links to the contact inbox'
        );

        [$status, $inbox] = inbox_http('GET', $base . '/admin/messages?form=contact', true);
        assert_eq(200, $status);
        assert_contains(
            'href="' . url('admin/forms/edit') . '?slug=contact"',
            $inbox,
            'the inbox links to the form editor'
        );
        assert_contains(admin_trans('forms_manage_edit_form'), $inbox, 'the inbox link is labelled');

        [$status, $edit] = inbox_http('GET', $base . '/admin/forms/edit?slug=contact', true);
        assert_eq(200, $status);
        assert_contains(
            'href="' . url('admin/messages') . '?form=contact"',
            $edit,
            'the form editor links to its inbox'
        );
        assert_contains(admin_trans('forms_manage_view_submissions'), $edit, 'the form editor link is labelled');
    } finally {
        db()->prepare('DELETE FROM form_submissions WHERE id = :id')->execute(['id' => $id]);
    }
});

t('filters narrow the list by form and status', function () use ($base) {
    inbox_login($base);
    db()->exec('DELETE FROM form_submissions');

    inbox_seed('contact', ['name' => 'Wanted'], 'new');
    inbox_seed('contact', ['name' => 'Handled One'], 'handled');
    inbox_seed('newsletter', ['email' => 'news@example.com'], 'new');

    [, $contacts] = inbox_http('GET', $base . '/admin/messages?form=contact');
    assert_contains('Wanted', $contacts);
    assert_contains('Handled One', $contacts);
    assert_not_contains('news@example.com', $contacts, 'the other form type is filtered out');

    [, $handled] = inbox_http('GET', $base . '/admin/messages?status=handled');
    assert_contains('Handled One', $handled);
    assert_not_contains('Wanted', $handled, 'a status filter excludes other statuses');

    [, $combo] = inbox_http('GET', $base . '/admin/messages?form=contact&status=new');
    assert_contains('Wanted', $combo);
    assert_not_contains('Handled One', $combo);
});

t('a per-row status change persists', function () use ($base) {
    inbox_login($base);

    $id = inbox_seed('contact', ['name' => 'Change Me']);

    [$status] = inbox_http('POST', $base . '/admin/messages/update', true, [
        '_token'     => inbox_csrf_token($base),
        'row_id'     => $id,
        'row_status' => 'waiting',
    ]);

    assert_eq(302, $status, 'the endpoint redirects back to the inbox');
    assert_eq('waiting', inbox_status($id));
});

t('several rows can be changed at once', function () use ($base) {
    inbox_login($base);

    $a = inbox_seed('contact', ['name' => 'Bulk A']);
    $b = inbox_seed('contact', ['name' => 'Bulk B']);
    $c = inbox_seed('contact', ['name' => 'Bulk C']);

    inbox_http('POST', $base . '/admin/messages/update', true, [
        '_token' => inbox_csrf_token($base),
        'ids'    => [$a, $b],
        'action' => 'handled',
    ]);

    assert_eq('handled', inbox_status($a));
    assert_eq('handled', inbox_status($b));
    assert_eq('new', inbox_status($c), 'an unticked row is untouched');
});

t('a tampered status is refused', function () use ($base) {
    inbox_login($base);

    $id = inbox_seed('contact', ['name' => 'Tamper']);

    inbox_http('POST', $base . '/admin/messages/update', true, [
        '_token'     => inbox_csrf_token($base),
        'row_id'     => $id,
        'row_status' => 'not-a-status',
    ]);

    assert_eq('new', inbox_status($id), 'an unknown status is never written');
});

t('a status change without a token is refused', function () use ($base) {
    inbox_login($base);

    $id = inbox_seed('contact', ['name' => 'No Token']);

    [$status] = inbox_http('POST', $base . '/admin/messages/update', true, [
        'row_id'     => $id,
        'row_status' => 'handled',
    ]);

    assert_eq(302, $status, 'the CSRF gate bounces it');
    assert_eq('new', inbox_status($id), 'nothing changed');
});

t('a bulk change with no selection is refused', function () use ($base) {
    inbox_login($base);

    $id = inbox_seed('contact', ['name' => 'Unselected']);

    inbox_http('POST', $base . '/admin/messages/update', true, [
        '_token' => inbox_csrf_token($base),
        'ids'    => [],
        'action' => 'handled',
    ]);

    assert_eq('new', inbox_status($id));
});

t('the CSV export downloads the filtered submissions', function () use ($base) {
    inbox_login($base);
    db()->exec('DELETE FROM form_submissions');

    inbox_seed('contact', ['name' => 'Ada Lovelace', 'email' => 'ada@example.com', 'message' => 'First'], 'handled', time() - 100);
    inbox_seed('contact', ['name' => 'Grace Hopper', 'email' => 'grace@example.com', 'message' => 'Second, with, commas'], 'new', time() - 50);
    inbox_seed('newsletter', ['email' => 'news@example.com'], 'new', time() - 10);

    [$status, $body, $headers] = inbox_http('GET', $base . '/admin/messages?form=contact&export=csv&scoped=1');

    assert_eq(200, $status);
    assert_contains('Content-Type: text/csv', $headers, 'served as CSV');
    assert_contains('Content-Disposition: attachment', $headers, 'and as a download');

    $lines = array_values(array_filter(explode("\n", trim($body))));
    assert_eq(3, count($lines), 'a header row plus the two contacts');

    $header = str_getcsv($lines[0]);
    assert_contains('Submitted At', $lines[0]);
    assert_contains('Status', $lines[0]);
    assert_true(in_array('Your name', $header, true), 'field labels become columns');
    assert_true(in_array('Email address', $header, true));
    assert_true(in_array('Message', $header, true));

    // Oldest first, and the newsletter submission is excluded by the filter.
    $rows = array_map('str_getcsv', array_slice($lines, 1));
    $nameColumn = array_search('Your name', $header, true);

    assert_eq('Ada Lovelace', $rows[0][$nameColumn]);
    assert_eq('Grace Hopper', $rows[1][$nameColumn]);

    $statusColumn = array_search('Status', $header, true);
    assert_eq('Handled', $rows[0][$statusColumn], 'the status is exported as its label');
    assert_eq('New', $rows[1][$statusColumn]);

    // A value containing commas survives a round trip through the CSV.
    $messageColumn = array_search('Message', $header, true);
    assert_eq('Second, with, commas', $rows[1][$messageColumn]);
});

t('a CSV export with no matching rows still returns its header', function () use ($base) {
    inbox_login($base);

    [$status, $body] = inbox_http('GET', $base . '/admin/messages?status=spam&export=csv&scoped=1');

    assert_eq(200, $status);
    assert_contains('Submitted At', $body, 'the header row is always present');

    $lines = array_values(array_filter(explode("\n", trim($body))));
    assert_eq(1, count($lines), 'and nothing else');
});

t('the inbox pages a long list', function () use ($base) {
    inbox_login($base);
    db()->exec('DELETE FROM form_submissions');

    // The page shows 20 at a time.
    foreach (range(1, 25) as $i) {
        inbox_seed('contact', ['name' => 'Paged ' . $i], 'new', time() - $i);
    }

    [$status, $page1] = inbox_http('GET', $base . '/admin/messages');
    assert_eq(200, $status);
    assert_contains('Page 1 of 2', $page1);
    assert_contains('Paged 1', $page1, 'newest first');
    assert_not_contains('Paged 25', $page1, 'the twenty-first row is not on page 1');

    [, $page2] = inbox_http('GET', $base . '/admin/messages?page=2');
    assert_contains('Page 2 of 2', $page2);
    assert_contains('Paged 25', $page2);
});

t('the top-right export ignores the filters, the scoped one does not', function () use ($base) {
    inbox_login($base);
    db()->exec('DELETE FROM form_submissions');

    inbox_seed('contact', ['name' => 'Contact Row'], 'new', time() - 20);
    inbox_seed('newsletter', ['email' => 'news@example.com'], 'new', time() - 10);

    // The link in the page header exports everything.
    [$status, $all] = inbox_http('GET', $base . '/admin/messages?export=csv');
    assert_eq(200, $status);
    assert_contains('Contact Row', $all);
    assert_contains('news@example.com', $all);

    // Adding scoped=1 narrows it to the view.
    [, $scoped] = inbox_http('GET', $base . '/admin/messages?form=contact&export=csv&scoped=1');
    assert_contains('Contact Row', $scoped);
    assert_not_contains('news@example.com', $scoped, 'the scoped export respects the filter');
});

t('the delete action removes a submission', function () use ($base) {
    inbox_login($base);

    $keep   = inbox_seed('contact', ['name' => 'Keep Me']);
    $remove = inbox_seed('contact', ['name' => 'Remove Me']);

    [$status] = inbox_http('POST', $base . '/admin/messages/update', true, [
        '_token' => inbox_csrf_token($base),
        'ids'    => [$remove],
        'action' => 'delete',
    ]);

    assert_eq(302, $status, 'the endpoint redirects back to the inbox');

    $remaining = db()->query('SELECT id FROM form_submissions')->fetchAll(PDO::FETCH_COLUMN);
    assert_true(in_array((string) $keep, array_map('strval', $remaining), true), 'the other row survives');
    assert_false(in_array((string) $remove, array_map('strval', $remaining), true), 'the deleted row is gone');

    $logged = (int) db()->query("SELECT COUNT(*) FROM activity_log WHERE action = 'form.deleted'")->fetchColumn();
    assert_eq(1, $logged, 'the deletion is audited');
});

t('deleting with no selection is refused', function () use ($base) {
    inbox_login($base);
    db()->exec('DELETE FROM form_submissions');

    $id = inbox_seed('contact', ['name' => 'Not Selected']);

    [$status] = inbox_http('POST', $base . '/admin/messages/update', true, [
        '_token' => inbox_csrf_token($base),
        'ids'    => [],
        'action' => 'delete',
    ]);

    assert_eq(302, $status);
    assert_eq(1, (int) db()->query('SELECT COUNT(*) FROM form_submissions')->fetchColumn(), 'nothing was deleted');
    assert_eq('new', inbox_status($id));
});

t('the bulk export returns exactly the selected rows', function () use ($base) {
    inbox_login($base);
    db()->exec('DELETE FROM form_submissions');

    $first  = inbox_seed('contact', ['name' => 'Selected One'], 'new', time() - 30);
    $second = inbox_seed('contact', ['name' => 'Selected Two'], 'new', time() - 20);
    inbox_seed('contact', ['name' => 'Left Behind'], 'new', time() - 10);

    [$status, $body, $headers] = inbox_http('POST', $base . '/admin/messages/update', true, [
        '_token' => inbox_csrf_token($base),
        'ids'    => [$first, $second],
        'action' => 'export',
    ]);

    assert_eq(200, $status);
    assert_contains('Content-Disposition: attachment', $headers);
    assert_contains('Selected One', $body);
    assert_contains('Selected Two', $body);
    assert_not_contains('Left Behind', $body, 'an unticked row is not exported');

    $lines = array_values(array_filter(explode("\n", trim($body))));
    assert_eq(3, count($lines), 'a header plus the two selected rows');
});

t('an unknown bulk action changes nothing', function () use ($base) {
    inbox_login($base);
    db()->exec('DELETE FROM form_submissions');

    $id = inbox_seed('contact', ['name' => 'Untouched']);

    inbox_http('POST', $base . '/admin/messages/update', true, [
        '_token' => inbox_csrf_token($base),
        'ids'    => [$id],
        'action' => 'explode',
    ]);

    assert_eq('new', inbox_status($id));
    assert_eq(1, (int) db()->query('SELECT COUNT(*) FROM form_submissions')->fetchColumn());
});

t('an anonymous visitor cannot reach the inbox or its export', function () use ($base) {
    // No cookies: the request is anonymous.
    [$inboxStatus] = inbox_http('GET', $base . '/admin/messages', false);
    [$exportStatus] = inbox_http('GET', $base . '/admin/messages?export=csv', false);
    [$updateStatus] = inbox_http('POST', $base . '/admin/messages/update', false, [
        'row_id'     => 1,
        'row_status' => 'handled',
    ]);
    [$resendStatus] = inbox_http('POST', $base . '/admin/messages/update', false, [
        'action' => 'resend',
        'row_id' => 1,
    ]);

    assert_eq(302, $inboxStatus, 'the inbox requires a session');
    assert_eq(302, $exportStatus, 'so does the export');
    assert_eq(302, $updateStatus, 'and so does a status change');
    assert_eq(302, $resendStatus, 'and so does a notification resend');
});

t('a submission is validated by its declared field type', function () use ($base) {
    $post = [
        'form_type'   => 'contact',
        '_form_token' => inbox_form_token($base, 'contact'),
        'name'        => 'Ada',
        'email'       => 'not-an-email',
        'phone'       => '555',
        'message'     => 'Hi',
    ];

    [$status, $body] = inbox_http('POST', $base . '/form-submit', false, $post);

    assert_eq(422, $status, 'an invalid email is refused');
    assert_contains('email', $body, 'the offending field is named');

    // Correct it, and post values from the declared select and radio options.
    $post['email']       = 'ada@example.com';
    $post['subject']     = 'support';
    $post['reply_by']    = 'email';
    $post['_form_token'] = inbox_form_token($base, 'contact');

    [$status] = inbox_http('POST', $base . '/form-submit', false, $post);
    assert_eq(200, $status, 'a well-formed submission is accepted');

    // A value outside the declared options is refused even though it is a string.
    $post['subject']     = 'not-an-option';
    $post['_form_token'] = inbox_form_token($base, 'contact');

    [$status, $body] = inbox_http('POST', $base . '/form-submit', false, $post);
    assert_eq(422, $status);
    assert_contains('subject', $body);
});

t('a notification goes to every configured address', function () use ($base) {
    save_settings(['contact_email' => 'first@example.com, second@example.com']);
    @unlink(STORAGE_PATH . '/logs/forms.log');
    $before = (int) db()->query('SELECT COALESCE(MAX(id), 0) FROM form_submissions')->fetchColumn();

    [$status] = inbox_http('POST', $base . '/form-submit', false, [
        'form_type'   => 'contact',
        '_form_token' => inbox_form_token($base, 'contact'),
        'name'        => 'Ada',
        'email'       => 'ada@example.com',
        'phone'       => '555',
        'message'     => 'Hi',
    ]);

    assert_eq(200, $status);

    $log = (string) @file_get_contents(STORAGE_PATH . '/logs/forms.log');
    assert_contains('first@example.com', $log);
    assert_contains('second@example.com', $log);

    $row = db()->query("
        SELECT notification_sent_at, notification_error
        FROM form_submissions
        WHERE id > {$before}
        ORDER BY id DESC
        LIMIT 1
    ")->fetch(PDO::FETCH_ASSOC);

    assert_true(is_array($row), 'the submission was stored');
    assert_true(!empty($row['notification_sent_at']), 'a successful notification is recorded');
    assert_eq(null, $row['notification_error'], 'and the error stays empty');

    save_settings(['contact_email' => 'test-admin@domain.com']);
});

t('a form auto-reply goes to the submitter and records success', function () use ($base) {
    $mail     = inbox_mail_snapshot();
    $original = inbox_auto_reply_enable('contact', 'We received your message', "Thanks for contacting us.\nWe will reply soon.");
    $before   = (int) db()->query('SELECT COALESCE(MAX(id), 0) FROM form_submissions')->fetchColumn();
    $logFile  = STORAGE_PATH . '/logs/forms.log';

    save_settings(['contact_email' => 'inbox@example.com']);
    @unlink($logFile);

    try {
        [$status, $body] = inbox_http('POST', $base . '/form-submit', false, [
            'form_type'   => 'contact',
            '_form_token' => inbox_form_token($base, 'contact'),
            'name'        => 'Ada',
            'email'       => 'ada@example.com',
            'phone'       => '555',
            'message'     => 'Hi',
        ]);

        assert_eq(200, $status, $body);
        assert_contains('"success":true', $body);

        $row = db()->query("
            SELECT auto_reply_sent_at, auto_reply_error
            FROM form_submissions
            WHERE id > {$before}
            ORDER BY id DESC
            LIMIT 1
        ")->fetch(PDO::FETCH_ASSOC);

        assert_true(is_array($row), 'the submission was stored');
        assert_true(!empty($row['auto_reply_sent_at']), 'the sent auto-reply is recorded');
        assert_eq(null, $row['auto_reply_error'], 'and the error stays empty');

        $entries = [];
        $log     = (string) @file_get_contents($logFile);

        foreach (preg_split('/\n\n+/', trim($log)) ?: [] as $block) {
            $entry = json_decode($block, true);

            if (is_array($entry)) {
                $entries[] = $entry;
            }
        }

        $autoReply    = null;
        $notification = null;

        foreach ($entries as $entry) {
            if (($entry['to'] ?? '') === 'ada@example.com') {
                $autoReply = $entry;
            }

            if (($entry['to'] ?? '') === 'inbox@example.com') {
                $notification = $entry;
            }
        }

        assert_true(is_array($autoReply), 'the auto-reply is logged');
        assert_eq('We received your message', $autoReply['subject'] ?? null);
        assert_contains('Thanks for contacting us.', (string) ($autoReply['body'] ?? ''));
        assert_contains(
            'Reply-To: inbox@example.com',
            implode("\n", (array) ($autoReply['headers'] ?? [])),
            'replies go to the notification address'
        );
        assert_true(is_array($notification), 'the site notification is still sent');
    } finally {
        inbox_auto_reply_restore('contact', $original);
        db()->prepare('DELETE FROM form_submissions WHERE id > :id')->execute(['id' => $before]);
        inbox_mail_restore($mail);
        @unlink($logFile);
    }
});

t('a failed auto-reply is recorded without failing the stored submission', function () use ($base) {
    $mail     = inbox_mail_snapshot();
    $original = inbox_auto_reply_enable('contact', 'We received your message', 'Thanks for contacting us.');
    $before   = (int) db()->query('SELECT COALESCE(MAX(id), 0) FROM form_submissions')->fetchColumn();
    $logFile  = STORAGE_PATH . '/logs/forms.log';

    save_settings(['contact_email' => 'inbox@example.com']);
    inbox_mail_fail();
    @unlink($logFile);

    try {
        [$status, $body] = inbox_http('POST', $base . '/form-submit', false, [
            'form_type'   => 'contact',
            '_form_token' => inbox_form_token($base, 'contact'),
            'name'        => 'Ada',
            'email'       => 'ada@example.com',
            'phone'       => '555',
            'message'     => 'Hi',
        ]);

        assert_eq(200, $status, 'the stored submission is still a success');
        assert_contains('"success":true', $body);

        $row = db()->query("
            SELECT auto_reply_sent_at, auto_reply_error
            FROM form_submissions
            WHERE id > {$before}
            ORDER BY id DESC
            LIMIT 1
        ")->fetch(PDO::FETCH_ASSOC);

        assert_true(is_array($row), 'the submission was stored');
        assert_eq(null, $row['auto_reply_sent_at'], 'the failed auto-reply is not marked sent');
        assert_contains('Invalid mail configuration', (string) $row['auto_reply_error']);
    } finally {
        inbox_auto_reply_restore('contact', $original);
        db()->prepare('DELETE FROM form_submissions WHERE id > :id')->execute(['id' => $before]);
        inbox_mail_restore($mail);
        @unlink($logFile);
    }
});

t('rejected and spam submissions get no auto-reply', function () use ($base) {
    $mail     = inbox_mail_snapshot();
    $original = inbox_auto_reply_enable('contact', 'We received your message', 'Thanks for contacting us.');
    $before   = (int) db()->query('SELECT COALESCE(MAX(id), 0) FROM form_submissions')->fetchColumn();
    $logFile  = STORAGE_PATH . '/logs/forms.log';

    @unlink($logFile);

    try {
        [$status] = inbox_http('POST', $base . '/form-submit', false, [
            'form_type'   => 'contact',
            '_form_token' => inbox_form_token($base, 'contact'),
            'name'        => 'Ada',
            'email'       => 'not-an-email',
            'phone'       => '555',
            'message'     => 'Hi',
        ]);

        assert_eq(422, $status, 'an invalid submission is rejected');
        assert_false(is_file($logFile), 'and gets no auto-reply');

        [$status, $body] = inbox_http('POST', $base . '/form-submit', false, [
            'form_type'   => 'contact',
            '_form_token' => inbox_form_token($base, 'contact'),
            'name'        => 'Bot',
            'email'       => 'bot@example.com',
            'phone'       => '555',
            'message'     => 'Buy something',
            'company'     => 'Bot Co',
        ]);

        assert_eq(200, $status);
        assert_contains('"success":true', $body, 'the honeypot still pretends success');
        assert_false(is_file($logFile), 'a spam submission gets no auto-reply');
        assert_eq(
            $before,
            (int) db()->query('SELECT COALESCE(MAX(id), 0) FROM form_submissions')->fetchColumn(),
            'neither submission was stored'
        );
    } finally {
        inbox_auto_reply_restore('contact', $original);
        db()->prepare('DELETE FROM form_submissions WHERE id > :id')->execute(['id' => $before]);
        inbox_mail_restore($mail);
        @unlink($logFile);
    }
});

t('a form can override the site notification address', function () use ($base) {
    $original = db()->query("SELECT notification_emails FROM form_definitions WHERE slug = 'newsletter'")->fetchColumn();
    $before   = (int) db()->query('SELECT COALESCE(MAX(id), 0) FROM form_submissions')->fetchColumn();

    db()->prepare("UPDATE form_definitions SET notification_emails = :emails WHERE slug = 'newsletter'")
        ->execute(['emails' => 'signup@example.com']);
    @unlink(STORAGE_PATH . '/logs/forms.log');

    try {
        [$status, $body] = inbox_http('POST', $base . '/form-submit', false, [
            'form_type'   => 'newsletter',
            '_form_token' => inbox_form_token($base, 'newsletter'),
            'email'       => 'override@example.com',
            'company'     => '',
        ]);

        assert_eq(200, $status, $body);

        $log    = (string) @file_get_contents(STORAGE_PATH . '/logs/forms.log');
        $blocks = array_values(array_filter(explode("\n\n", trim($log))));
        $entry  = json_decode($blocks[0] ?? '', true);

        assert_eq('signup@example.com', is_array($entry) ? ($entry['to'] ?? null) : null, 'the form override wins');
    } finally {
        db()->prepare("UPDATE form_definitions SET notification_emails = :emails WHERE slug = 'newsletter'")
            ->execute(['emails' => $original === false ? null : $original]);
        db()->prepare('DELETE FROM form_submissions WHERE id > :id')->execute(['id' => $before]);
        @unlink(STORAGE_PATH . '/logs/forms.log');
    }
});

t('a form can turn email notifications off', function () use ($base) {
    $original = db()->query(
        "SELECT notification_emails, notifications_enabled FROM form_definitions WHERE slug = 'newsletter'"
    )->fetch();
    $before   = (int) db()->query('SELECT COALESCE(MAX(id), 0) FROM form_submissions')->fetchColumn();
    $stored   = (int) db()->query(
        "SELECT COUNT(*) FROM form_submissions WHERE form_type = 'newsletter'"
    )->fetchColumn();

    db()->prepare("
        UPDATE form_definitions
        SET notification_emails = :emails, notifications_enabled = 0
        WHERE slug = 'newsletter'
    ")->execute(['emails' => 'disabled@example.com']);
    @unlink(STORAGE_PATH . '/logs/forms.log');

    try {
        [$status, $body] = inbox_http('POST', $base . '/form-submit', false, [
            'form_type'   => 'newsletter',
            '_form_token' => inbox_form_token($base, 'newsletter'),
            'email'       => 'quiet@example.com',
            'opt_in'      => '1',
            'company'     => '',
        ]);

        assert_eq(200, $status, $body);
        assert_contains('"success":true', $body, 'the submission is accepted without email');

        $log = @file_get_contents(STORAGE_PATH . '/logs/forms.log');
        assert_true($log === false || trim($log) === '', 'no notification email is sent');
        assert_eq(
            $stored + 1,
            (int) db()->query("SELECT COUNT(*) FROM form_submissions WHERE form_type = 'newsletter'")->fetchColumn(),
            'the submission is still stored'
        );
    } finally {
        db()->prepare("
            UPDATE form_definitions
            SET notification_emails = :emails, notifications_enabled = :enabled
            WHERE slug = 'newsletter'
        ")->execute([
            'emails'  => $original['notification_emails'] ?? null,
            'enabled' => (int) ($original['notifications_enabled'] ?? 1),
        ]);
        db()->prepare('DELETE FROM form_submissions WHERE id > :id')->execute(['id' => $before]);
        @unlink(STORAGE_PATH . '/logs/forms.log');
    }
});

t('a stored submission is accepted when its notification fails and records the error', function () use ($base) {
    $mail   = inbox_mail_snapshot();
    $before = (int) db()->query('SELECT COALESCE(MAX(id), 0) FROM form_submissions')->fetchColumn();

    inbox_mail_fail();

    try {
        [$status, $body] = inbox_http('POST', $base . '/form-submit', false, [
            'form_type'   => 'contact',
            '_form_token' => inbox_form_token($base, 'contact'),
            'name'        => 'Ada',
            'email'       => 'ada@example.com',
            'phone'       => '555',
            'message'     => 'Hi',
        ]);

        assert_eq(200, $status, 'the stored submission is still a success');
        assert_contains('"success":true', $body);

        $row = db()->query("
            SELECT id, notification_sent_at, notification_error
            FROM form_submissions
            WHERE id > {$before}
            ORDER BY id DESC
            LIMIT 1
        ")->fetch(PDO::FETCH_ASSOC);

        assert_true(is_array($row), 'the submission was stored');
        assert_eq(null, $row['notification_sent_at'], 'the failed notification is not marked sent');
        assert_contains('Invalid mail configuration', (string) $row['notification_error']);

        inbox_login($base);
        [$status, $inbox] = inbox_http('GET', $base . '/admin/messages?form=contact', true);

        assert_eq(200, $status);
        assert_contains('status-failed', $inbox, 'the failed notification is visible in the inbox');
        assert_contains('Invalid mail configuration', $inbox, 'the stored error is shown');
        assert_contains('name="action" value="resend"', $inbox, 'and a resend action is offered');
        assert_contains('name="row_id" value="' . (int) $row['id'] . '"', $inbox);
    } finally {
        db()->prepare('DELETE FROM form_submissions WHERE id > :id')->execute(['id' => $before]);
        inbox_mail_restore($mail);
    }
});

t('a failed or missing notification can be resent from the inbox', function () use ($base) {
    $mail = inbox_mail_snapshot();
    $id   = inbox_seed('contact', ['name' => 'Resend Me', 'email' => 'resend@example.com', 'message' => 'Hi']);
    $logFile = STORAGE_PATH . '/logs/forms.log';
    @unlink($logFile);

    try {
        inbox_login($base);

        // The permission and CSRF checks run on every admin POST.
        inbox_http('POST', $base . '/admin/messages/update', true, [
            'action' => 'resend',
            'row_id' => $id,
        ]);

        $row = db()->query(
            "SELECT notification_sent_at, notification_error FROM form_submissions WHERE id = {$id}"
        )->fetch(PDO::FETCH_ASSOC);

        assert_eq(null, $row['notification_sent_at'], 'a POST without a CSRF token sends nothing');

        $token = inbox_csrf_token($base);
        [$status] = inbox_http('POST', $base . '/admin/messages/update', true, [
            '_token'        => $token,
            'action'        => 'resend',
            'row_id'        => $id,
            'return_form'   => 'contact',
            'return_status' => 'new',
            'return_page'   => 1,
        ]);

        assert_eq(302, $status, 'the resend redirects back to the inbox');

        $row = db()->query(
            "SELECT notification_sent_at, notification_error FROM form_submissions WHERE id = {$id}"
        )->fetch(PDO::FETCH_ASSOC);

        assert_true(!empty($row['notification_sent_at']), 'the resend marks the notification sent');
        assert_eq(null, $row['notification_error'], 'and clears the old error');

        $log = (string) @file_get_contents($logFile);
        assert_contains('test-admin@domain.com', $log, 'the current contact address receives it');
        assert_contains('Resend Me', $log, 'the message is rebuilt from the stored submission');
    } finally {
        db()->prepare('DELETE FROM form_submissions WHERE id = :id')->execute(['id' => $id]);
        inbox_mail_restore($mail);
        @unlink($logFile);
    }
});

t('a form that does not store submissions still reports a failed notification', function () use ($base) {
    $mail     = inbox_mail_snapshot();
    $original = db()->query("SELECT store_submission FROM form_definitions WHERE slug = 'contact'")->fetchColumn();
    $before   = (int) db()->query('SELECT COALESCE(MAX(id), 0) FROM form_submissions')->fetchColumn();

    db()->exec("UPDATE form_definitions SET store_submission = 0 WHERE slug = 'contact'");
    inbox_mail_fail();

    try {
        [$status, $body] = inbox_http('POST', $base . '/form-submit', false, [
            'form_type'   => 'contact',
            '_form_token' => inbox_form_token($base, 'contact'),
            'name'        => 'No Store',
            'email'       => 'nostore@example.com',
            'phone'       => '555',
            'message'     => 'Hi',
        ]);

        assert_eq(500, $status, 'a failure without a stored copy is still an error');
        assert_contains('Failed to send notification', $body);
        assert_eq(
            $before,
            (int) db()->query('SELECT COALESCE(MAX(id), 0) FROM form_submissions')->fetchColumn(),
            'no submission was stored'
        );
    } finally {
        db()->prepare("UPDATE form_definitions SET store_submission = :store WHERE slug = 'contact'")
            ->execute(['store' => (int) $original]);
        inbox_mail_restore($mail);
    }
});

t('the theme newsletter signup posts to the newsletter form type', function () use ($base) {
    // The blog preview section used to ship a dead form with no action and no
    // token; it now renders the same partial as the contact section, so the
    // signup is validated and stored like any other submission.
    [$status, $home] = inbox_http('GET', $base . '/', false);

    assert_eq(200, $status);
    assert_contains('theme-form--inline', $home, 'the signup uses the inline variant');
    assert_contains('name="form_type" value="newsletter"', $home, 'and posts the newsletter type');
    assert_contains('name="_form_token"', $home, 'with a signed token');
    assert_contains('name="company"', $home, 'and the honeypot');
    assert_contains('name="opt_in"', $home, 'plus the declared fields');

    $before = (int) db()->query("SELECT COUNT(*) FROM form_submissions WHERE form_type = 'newsletter'")->fetchColumn();

    [$status, $body] = inbox_http('POST', $base . '/form-submit', false, [
        'form_type'   => 'newsletter',
        '_form_token' => inbox_form_token($base, 'newsletter'),
        'email'       => 'reader@example.com',
        'opt_in'      => '1',
        'company'     => '',
    ]);

    assert_eq(200, $status, $body);
    assert_contains('"success":true', $body, 'the signup is accepted');

    $after = (int) db()->query("SELECT COUNT(*) FROM form_submissions WHERE form_type = 'newsletter'")->fetchColumn();
    assert_eq($before + 1, $after, 'and the submission is stored');
});

t('a saved custom form gets a token and submits through the public endpoint', function () use ($base) {
    $slug = 'event-signup';
    $now  = time();

    db()->prepare("
        INSERT INTO form_definitions
            (slug, label, fields, notification_emails, store_submission, created_at, updated_at)
        VALUES
            (:slug, :label, :fields, :notification_emails, :store_submission, :created_at, :updated_at)
    ")->execute([
        'slug'                => $slug,
        'label'               => 'Event signup',
        'fields'              => json_encode([
            'email' => ['type' => 'email', 'label' => 'Work email', 'required' => true],
            'note'  => ['type' => 'textarea', 'label' => 'Anything else', 'required' => false],
        ], JSON_THROW_ON_ERROR),
        'notification_emails' => '',
        'store_submission'    => 1,
        'created_at'          => $now,
        'updated_at'          => $now,
    ]);

    try {
        $token = inbox_form_token($base, $slug);
        assert_true($token !== '', 'the token endpoint accepts the saved definition');

        [$status, $body] = inbox_http('POST', $base . '/form-submit', false, [
            'form_type'   => $slug,
            '_form_token' => $token,
            'email'       => 'member@example.com',
            'note'        => 'Please save me a seat.',
            'company'     => '',
        ]);

        assert_eq(200, $status, $body);
        assert_contains('"success":true', $body, 'the saved form is submitted');

        $count = (int) db()->query(
            "SELECT COUNT(*) FROM form_submissions WHERE form_type = 'event-signup'"
        )->fetchColumn();

        assert_eq(1, $count, 'the submission is stored against the saved form');
    } finally {
        db()->prepare("DELETE FROM form_submissions WHERE form_type = :slug")->execute(['slug' => $slug]);
        db()->prepare('DELETE FROM form_definitions WHERE slug = :slug')->execute(['slug' => $slug]);
    }
});

t('public form messages follow the locale-prefixed endpoint', function () use ($base) {
    $oldLocales = get_setting('locales');
    $oldLocale  = current_locale();

    set_setting('locales', [
        ['code' => 'en', 'label' => 'English'],
        ['code' => 'sv', 'label' => 'Svenska'],
    ]);
    locale_set_current('en');
    test_clear_cache_files();

    try {
        [$status, $page] = inbox_http('GET', $base . '/sv/contact/', false);

        assert_eq(200, $status);
        assert_contains('action="/sv/form-submit/"', $page, 'the form posts to its locale endpoint');

        $token = inbox_form_token($base, 'contact');
        [$status, $body] = inbox_http('POST', $base . '/sv/form-submit', false, [
            'form_type'   => 'contact',
            '_form_token' => $token,
            'email'       => 'not-an-email',
        ]);

        assert_eq(422, $status);
        $decoded = json_decode($body, true) ?: [];
        assert_eq('Validering misslyckades.', $decoded['error'] ?? null, 'the generic validation error is Swedish');
        assert_contains('Ditt namn är obligatoriskt.', $decoded['fields']['name'] ?? '', 'field labels use the theme language');
        assert_contains('E-postadress måste vara en giltig e-postadress.', $decoded['fields']['email'] ?? '');

        [$status, $body] = inbox_http('POST', $base . '/sv/form-submit', false, [
            'form_type' => 'contact',
        ]);

        assert_eq(419, $status);
        $decoded = json_decode($body, true) ?: [];
        assert_contains('Formuläret har gått ut', $decoded['error'] ?? '', 'the token error is Swedish');

        [$status, $body] = inbox_http('GET', $base . '/sv/form-token?form_type=bogus', false);

        assert_eq(400, $status);
        $decoded = json_decode($body, true) ?: [];
        assert_contains('Ogiltig formulärtyp', $decoded['error'] ?? '', 'the token endpoint error is Swedish');
    } finally {
        if ($oldLocales === null) {
            db()->prepare("DELETE FROM settings WHERE `key` = 'locales'")->execute();
        } else {
            set_setting('locales', $oldLocales);
        }

        locale_set_current($oldLocale);
        test_clear_cache_files();
    }
});

t('an admin can save form translations and the edit page shows them', function () use ($base) {
    $oldLocales   = get_setting('locales');
    $oldLocale    = current_locale();
    $localeWasSet = array_key_exists('cms_current_locale', $GLOBALS);
    $slug         = 'translated-' . bin2hex(random_bytes(3));
    $badSlug      = $slug . '-bad';

    set_setting('locales', [
        ['code' => 'en', 'label' => 'English'],
        ['code' => 'sv', 'label' => 'Svenska'],
    ]);
    locale_set_current('en');
    inbox_login($base);

    try {
        $token = inbox_csrf_token($base, '/admin/forms/edit');

        [$status, , $headers] = inbox_http('POST', $base . '/admin/forms/save', true, [
            '_token'                => $token,
            'label'                 => 'Translated form',
            'slug'                  => $slug,
            'notification_emails'   => '',
            'notifications_enabled' => '1',
            'store_submission'      => '1',
            'auto_reply_enabled'    => '1',
            'auto_reply_subject'    => 'Thanks',
            'auto_reply_body'       => 'We received it.',
            'translations'          => [
                'sv' => [
                    'label'              => 'Översatt formulär',
                    'auto_reply_subject' => 'Tack',
                    'auto_reply_body'    => 'Vi har tagit emot det.',
                ],
            ],
            'fields' => [
                [
                    'name'        => '',
                    'label'       => 'Full name',
                    'type'        => 'text',
                    'required'    => '1',
                    'help'        => 'Base help',
                    'options'     => '',
                    'max'         => '',
                    'translations' => [
                        'sv' => ['label' => 'Fullständigt namn', 'help' => 'Svensk hjälp'],
                    ],
                ],
                [
                    'name'        => '',
                    'label'       => 'Topic',
                    'type'        => 'select',
                    'required'    => '',
                    'help'        => '',
                    'options'     => "general: General\nsupport: Support",
                    'max'         => '',
                    'translations' => [
                        'sv' => [
                            'label'   => 'Ämne',
                            'options' => "general: Allmänt\nsupport: Support",
                        ],
                    ],
                ],
            ],
        ]);

        assert_eq(302, $status, 'saving a translated form redirects');
        assert_contains('/admin/forms/edit/?slug=' . $slug, $headers);

        $definition = form_definition($slug);

        assert_true($definition !== null, 'the translated form is saved');
        assert_eq('Translated form', $definition['label'] ?? null);
        assert_eq('Översatt formulär', $definition['translations']['sv']['label'] ?? null);
        assert_eq('Tack', $definition['translations']['sv']['auto_reply_subject'] ?? null);
        assert_eq('Vi har tagit emot det.', $definition['translations']['sv']['auto_reply_body'] ?? null);
        assert_eq(
            'Fullständigt namn',
            $definition['translations']['sv']['fields']['full_name']['label'] ?? null
        );
        assert_eq(
            'Svensk hjälp',
            $definition['translations']['sv']['fields']['full_name']['help'] ?? null
        );
        assert_eq(
            ['general' => 'Allmänt', 'support' => 'Support'],
            $definition['translations']['sv']['fields']['topic']['options'] ?? null
        );

        [$status, $edit] = inbox_http('GET', $base . '/admin/forms/edit?slug=' . $slug, true);

        assert_eq(200, $status);
        assert_contains('data-language-tab="sv"', $edit, 'the form editor has a language tab');
        assert_contains('name="translations[sv][label]"', $edit, 'the form name has a translated input');
        assert_contains('value="Översatt formulär"', $edit, 'the saved form name translation is shown');
        assert_contains('name="fields[0][translations][sv][label]"', $edit, 'field labels have translated inputs');
        assert_contains('value="Fullständigt namn"', $edit, 'the saved field label translation is shown');
        assert_contains('name="fields[0][translations][sv][help]"', $edit, 'field help has translated inputs');
        assert_contains('value="Svensk hjälp"', $edit, 'the saved help translation is shown');
        assert_contains('name="fields[1][translations][sv][options]"', $edit, 'field options have translated inputs');
        assert_contains('general: Allmänt', $edit, 'the saved option translation is shown');
        assert_contains('name="translations[sv][auto_reply_subject]"', $edit, 'the auto-reply subject has a translated input');
        assert_contains('value="Tack"', $edit, 'the saved auto-reply subject translation is shown');

        $publicToken = inbox_form_token($base, $slug);
        [$status, $body] = inbox_http('POST', $base . '/sv/form-submit', false, [
            'form_type'   => $slug,
            '_form_token' => $publicToken,
        ]);

        assert_eq(422, $status, 'the missing required field is rejected');
        $decoded = json_decode($body, true) ?: [];
        assert_contains(
            'Fullständigt namn',
            $decoded['fields']['full_name'] ?? '',
            'validation uses the translated field label'
        );

        [$status] = inbox_http('POST', $base . '/admin/forms/save', true, [
            '_token'                => $token,
            'label'                 => 'Broken translation',
            'slug'                  => $badSlug,
            'notifications_enabled' => '1',
            'store_submission'      => '1',
            'fields' => [
                [
                    'name'        => '',
                    'label'       => 'Choice',
                    'type'        => 'select',
                    'required'    => '',
                    'help'        => '',
                    'options'     => "a: A",
                    'max'         => '',
                    'translations' => [
                        'sv' => ['options' => "missing: Missing"],
                    ],
                ],
            ],
        ]);

        assert_eq(302, $status, 'an unknown translated option key redirects');
        assert_eq(null, form_definition($badSlug), 'a translated option key must exist in the default language');
    } finally {
        db()->prepare('DELETE FROM form_definitions WHERE slug = :slug OR slug = :bad')
            ->execute(['slug' => $slug, 'bad' => $badSlug]);

        if ($oldLocales === null) {
            db()->prepare("DELETE FROM settings WHERE `key` = 'locales'")->execute();
        } else {
            set_setting('locales', $oldLocales);
        }

        if ($localeWasSet) {
            locale_set_current($oldLocale);
        } else {
            unset($GLOBALS['cms_current_locale']);
        }

        settings_cache_clear();
        test_clear_cache_files();
    }
});

t('an admin can create, edit and delete a form', function () use ($base) {
    $slug = 'event-signup';

    inbox_login($base);

    try {
        $token = inbox_csrf_token($base, '/admin/forms/edit');

        [$status, , $headers] = inbox_http('POST', $base . '/admin/forms/save', true, [
            '_token'              => $token,
            'label'               => 'Event signup',
            'slug'                => $slug,
            'notification_emails' => 'events@example.com',
            'notifications_enabled' => '1',
            'store_submission'    => '1',
            'auto_reply_enabled'  => '1',
            'auto_reply_subject'  => 'Thanks for signing up',
            'auto_reply_body'     => "We'll reply soon.",
            'fields'              => [
                ['name' => '', 'label' => 'Work email', 'type' => 'email', 'required' => '1', 'help' => 'We will send details.', 'options' => '', 'max' => ''],
                ['name' => '', 'label' => 'Topic', 'type' => 'select', 'required' => '', 'help' => '', 'options' => "general: General question\ntravel: Travel plans", 'max' => ''],
                ['name' => '', 'label' => 'Updates', 'type' => 'checkbox', 'required' => '', 'help' => '', 'options' => '', 'max' => ''],
            ],
        ]);

        assert_eq(302, $status, 'saving a new form redirects');
        assert_contains('/admin/forms/edit/?slug=event-signup', $headers, 'the redirect returns to the new form');

        $definition = form_definition($slug);

        assert_true($definition !== null, 'the new form is saved');
        assert_eq('Event signup', $definition['label'] ?? null);
        assert_eq('events@example.com', $definition['notification_emails'] ?? null);
        assert_eq(
            ['work_email', 'topic', 'updates'],
            array_keys($definition['fields'] ?? []),
            'field keys are generated from labels and keep the posted order'
        );
        assert_eq('We will send details.', $definition['fields']['work_email']['help'] ?? null);
        assert_eq(
            ['general' => 'General question', 'travel' => 'Travel plans'],
            $definition['fields']['topic']['options'] ?? null,
            'the options text becomes the option map'
        );
        assert_true(($definition['notifications_enabled'] ?? false) === true, 'email notifications are on');
        assert_true(($definition['store_submission'] ?? false) === true, 'the store flag is saved');
        assert_true(($definition['auto_reply_enabled'] ?? false) === true, 'the auto-reply is saved');
        assert_eq('Thanks for signing up', $definition['auto_reply_subject'] ?? null);
        assert_eq("We'll reply soon.", $definition['auto_reply_body'] ?? null);

        [$status, $list] = inbox_http('GET', $base . '/admin/forms', true);
        assert_eq(200, $status);
        assert_contains('Event signup', $list, 'the saved form is listed');
        assert_contains($slug, $list);

        [$status, $edit] = inbox_http('GET', $base . '/admin/forms/edit?slug=' . $slug, true);
        assert_eq(200, $status);
        assert_contains('Event signup', $edit);
        assert_contains('Work email', $edit);
        assert_contains('general: General question', $edit);
        assert_contains('name="notifications_enabled"', $edit, 'the email notification checkbox is shown');
        assert_contains('name="auto_reply_enabled"', $edit, 'the auto-reply checkbox is shown');
        assert_contains('name="auto_reply_subject"', $edit, 'the auto-reply subject is shown');
        assert_contains('name="auto_reply_body"', $edit, 'the auto-reply message is shown');

        [$status] = inbox_http('POST', $base . '/admin/forms/save', true, [
            '_token'        => $token,
            'original_slug' => $slug,
            'slug'          => 'changed-slug',
            'label'         => 'Event signup form',
            'fields'        => [
                ['name' => 'work_email', 'label' => 'Email address', 'type' => 'email', 'required' => '1', 'help' => '', 'options' => '', 'max' => ''],
                ['name' => '', 'label' => 'How did you hear?', 'type' => 'text', 'required' => '', 'help' => '', 'options' => '', 'max' => ''],
            ],
        ]);

        assert_eq(302, $status, 'saving an existing form redirects');

        $definition = form_definition($slug);

        assert_eq('Event signup form', $definition['label'] ?? null);
        assert_eq(
            ['work_email', 'how_did_you_hear'],
            array_keys($definition['fields'] ?? []),
            'existing keys survive and a new key is generated'
        );
        assert_eq('Email address', $definition['fields']['work_email']['label'] ?? null, 'the existing label can change');
        assert_eq(null, form_definition('changed-slug'), 'an existing form key is fixed');
        assert_true(($definition['notifications_enabled'] ?? true) === false, 'unchecking email notifications turns them off');
        assert_true(($definition['store_submission'] ?? true) === false, 'unchecking the store flag turns it off');
        assert_eq('', $definition['notification_emails'] ?? null, 'clearing recipients removes them');
        assert_true(($definition['auto_reply_enabled'] ?? true) === false, 'unchecking auto-reply turns it off');
        assert_eq('', $definition['auto_reply_subject'] ?? null, 'clearing the auto-reply subject removes it');

        [$status] = inbox_http('POST', $base . '/admin/forms/save', true, [
            '_token' => $token,
            'label'  => 'Broken form',
            'slug'   => 'broken-form',
            'fields' => [
                ['name' => '', 'label' => 'Choice', 'type' => 'select', 'required' => '', 'help' => '', 'options' => '', 'max' => ''],
            ],
        ]);

        assert_eq(302, $status);
        assert_eq(null, form_definition('broken-form'), 'a select with no options is not saved');

        $now = time();
        db()->prepare("
            INSERT INTO form_submissions (form_type, data, status, created_at, updated_at)
            VALUES ('event-signup', :data, 'new', :now, :now)
        ")->execute([
            'data' => json_encode(['work_email' => 'person@example.com'], JSON_THROW_ON_ERROR),
            'now'  => $now,
        ]);

        [$status, $inbox] = inbox_http('GET', $base . '/admin/messages?form=event-signup', true);
        assert_eq(200, $status);
        assert_contains('Email address:', $inbox, 'the inbox uses the edited field label');

        $before = (int) db()->query(
            "SELECT COUNT(*) FROM form_submissions WHERE form_type = 'event-signup'"
        )->fetchColumn();

        [$status] = inbox_http('POST', $base . '/admin/forms/remove', true, [
            '_token' => $token,
            'slug'   => $slug,
        ]);

        assert_eq(302, $status, 'deleting a form redirects');
        assert_eq(null, form_definition($slug), 'the form is gone');

        $after = (int) db()->query(
            "SELECT COUNT(*) FROM form_submissions WHERE form_type = 'event-signup'"
        )->fetchColumn();

        assert_eq($before, $after, 'deleting a form keeps its submissions');
    } finally {
        db()->prepare("DELETE FROM form_submissions WHERE form_type = :slug")->execute(['slug' => $slug]);

        foreach ([$slug, 'changed-slug', 'broken-form'] as $cleanup) {
            db()->prepare('DELETE FROM form_definitions WHERE slug = :slug')->execute(['slug' => $cleanup]);
        }
    }
});

t('a form edit clears cached pages and the public form submits', function () use ($base) {
    $slug     = 'cache-form';
    $pageId   = 0;
    $pageSlug = 'form-cache-page';

    inbox_login($base);

    try {
        $token = inbox_csrf_token($base, '/admin/forms/edit');

        [$status] = inbox_http('POST', $base . '/admin/forms/save', true, [
            '_token'           => $token,
            'label'            => 'Cache form',
            'slug'             => $slug,
            'notifications_enabled' => '1',
            'store_submission' => '1',
            'fields'           => [
                ['name' => '', 'label' => 'Old email label', 'type' => 'email', 'required' => '1', 'help' => '', 'options' => '', 'max' => ''],
            ],
        ]);

        assert_eq(302, $status, 'the public test form is created');

        $definition = form_definition($slug);
        $fieldName  = (string) array_key_first($definition['fields'] ?? []);

        assert_true($fieldName !== '', 'the field has a generated key');

        test_clear_cache_files();

        $pageId = seed_content([
            'type'         => 'page',
            'slug'         => $pageSlug,
            'title'        => 'Form cache page',
            'status'       => 'published',
            'published_at' => time() - 10,
            'body'         => [
                ['type' => 'contact-section', 'props' => ['form_type' => $slug, 'title' => 'Contact us'], 'children' => []],
            ],
        ]);

        [$status, $first] = inbox_http('GET', $base . '/' . $pageSlug, false);

        assert_eq(200, $status);
        assert_contains('Old email label', $first, 'the public page renders the saved field');
        assert_true(glob(STORAGE_PATH . '/cache/*.html') !== [], 'the public page was cached');

        [$status] = inbox_http('POST', $base . '/admin/forms/save', true, [
            '_token'           => $token,
            'original_slug'    => $slug,
            'label'            => 'Cache form',
            'notifications_enabled' => '1',
            'store_submission' => '1',
            'fields'           => [
                ['name' => $fieldName, 'label' => 'New email label', 'type' => 'email', 'required' => '1', 'help' => '', 'options' => '', 'max' => ''],
            ],
        ]);

        assert_eq(302, $status, 'the form edit is saved');

        [$status, $second] = inbox_http('GET', $base . '/' . $pageSlug, false);

        assert_eq(200, $status);
        assert_contains('New email label', $second, 'the public page renders the edited field');
        assert_not_contains('Old email label', $second, 'the form save cleared the cached page');

        $formToken = inbox_form_token($base, $slug);
        [$status, $body] = inbox_http('POST', $base . '/form-submit', false, [
            'form_type'   => $slug,
            '_form_token' => $formToken,
            $fieldName    => 'reader@example.com',
            'company'     => '',
        ]);

        assert_eq(200, $status, $body);
        assert_contains('"success":true', $body);

        $count = (int) db()->query(
            "SELECT COUNT(*) FROM form_submissions WHERE form_type = 'cache-form'"
        )->fetchColumn();

        assert_eq(1, $count, 'the public submission is stored');
    } finally {
        if ($pageId > 0) {
            db()->prepare('DELETE FROM content WHERE id = :id')->execute(['id' => $pageId]);
        }

        db()->prepare("DELETE FROM form_submissions WHERE form_type = :slug")->execute(['slug' => $slug]);
        db()->prepare('DELETE FROM form_definitions WHERE slug = :slug')->execute(['slug' => $slug]);
        test_clear_cache_files();
    }
});

t('form management is limited to editors and administrators', function () use ($base) {
    inbox_login($base, 'editor', 'editor');
    [$status] = inbox_http('GET', $base . '/admin/forms', true);
    assert_eq(200, $status, 'an editor can manage forms');

    inbox_login($base, 'author', 'author');
    [$status] = inbox_http('GET', $base . '/admin/forms', true);
    assert_eq(403, $status, 'an author cannot open form management');

    [$status] = inbox_http('GET', $base . '/admin/forms/edit', true);
    assert_eq(403, $status, 'an author cannot open the form editor');

    inbox_login($base);
});

proc_terminate($server);
proc_close($server);

exit(test_summary());
