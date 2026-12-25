<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Outgoing mail
|--------------------------------------------------------------------------
|
| Configuration defaults, the header guards and the SMTP dialogue. The SMTP
| checks start a tiny loopback server in a child process, the same pattern the
| HTTP suites use; the file is not loaded by that child.
|
*/

if (($argv[1] ?? '') === 'smtp-server') {
    $readyFile = (string) ($argv[2] ?? '');
    $mode      = (string) ($argv[3] ?? 'plain');

    $server = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);

    if (!$server) {
        fwrite(STDERR, "smtp test server: {$errstr}\n");
        exit(2);
    }

    $name = (string) stream_socket_get_name($server, false);
    $port = (int) substr($name, (int) strrpos($name, ':') + 1);
    file_put_contents($readyFile, (string) $port);

    $client = @stream_socket_accept($server, 10);

    if (!$client) {
        fclose($server);
        exit(3);
    }

    stream_set_timeout($client, 5);
    fwrite($client, "220 cms-test ESMTP\r\n");

    while (($line = fgets($client, 4096)) !== false) {
        $line  = rtrim($line, "\r\n");
        $upper = strtoupper($line);

        if (str_starts_with($upper, 'EHLO')) {
            if ($mode === 'login') {
                fwrite($client, "250-cms-test\r\n250 AUTH LOGIN\r\n");
            } else {
                fwrite($client, "250-cms-test\r\n250 AUTH PLAIN\r\n");
            }
        } elseif (str_starts_with($upper, 'AUTH PLAIN')) {
            if ($mode === 'reject') {
                fwrite($client, "535 5.7.8 Authentication credentials invalid\r\n");
            } else {
                fwrite($client, "235 2.7.0 Authentication successful\r\n");
            }
        } elseif (str_starts_with($upper, 'AUTH LOGIN')) {
            fwrite($client, "334 VXNlcm5hbWU6\r\n");

            if (fgets($client, 4096) === false) {
                break;
            }

            fwrite($client, "334 UGFzc3dvcmQ6\r\n");

            if (fgets($client, 4096) === false) {
                break;
            }

            fwrite($client, "235 2.7.0 Authentication successful\r\n");
        } elseif (str_starts_with($upper, 'MAIL FROM')) {
            fwrite($client, "250 2.1.0 OK\r\n");
        } elseif (str_starts_with($upper, 'RCPT TO')) {
            fwrite($client, "250 2.1.5 OK\r\n");
        } elseif ($upper === 'DATA') {
            fwrite($client, "354 End data with <CR><LF>.<CR><LF>\r\n");

            while (($dataLine = fgets($client, 4096)) !== false) {
                if (rtrim($dataLine, "\r\n") === '.') {
                    break;
                }
            }

            fwrite($client, "250 2.0.0 OK\r\n");
        } elseif ($upper === 'QUIT') {
            fwrite($client, "221 Bye\r\n");
            break;
        } else {
            fwrite($client, "502 Command not implemented\r\n");
        }
    }

    fclose($client);
    fclose($server);
    exit(0);
}

require __DIR__ . '/bootstrap.php';
test_fresh_database();

/**
 * The settings these tests may change, so every test restores them.
 *
 * @return list<string>
 */
function mail_test_setting_keys(): array
{
    return [
        'mail_transport',
        'mail_host',
        'mail_port',
        'mail_encryption',
        'mail_username',
        'mail_password',
        'mail_from_address',
        'mail_from_name',
        'site_title',
        'site_url',
        'contact_email',
    ];
}

/**
 * @param list<string> $keys
 * @return array<string, mixed>
 */
function mail_test_snapshot(array $keys): array
{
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
function mail_test_restore(array $snapshot): void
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
 * Start the loopback SMTP fixture and wait until it reports its port.
 *
 * @return array{proc: resource, port: int, ready: string}
 */
function mail_test_start_smtp(string $mode): array
{
    $dir   = test_tmp_root();
    $ready = $dir . '/smtp-ready-' . bin2hex(random_bytes(4));
    $log   = $dir . '/smtp-server-' . $mode . '-' . bin2hex(random_bytes(4)) . '.log';
    $proc  = proc_open(
        [PHP_BINARY, __FILE__, 'smtp-server', $ready, $mode],
        [0 => ['pipe', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']],
        $pipes
    );

    if (!is_resource($proc)) {
        throw new RuntimeException('Could not start the SMTP test server.');
    }

    if (isset($pipes[0]) && is_resource($pipes[0])) {
        fclose($pipes[0]);
    }

    $deadline = microtime(true) + 5;

    while (!is_file($ready) && microtime(true) < $deadline) {
        usleep(50000);
    }

    if (!is_file($ready)) {
        @proc_terminate($proc);
        @proc_close($proc);
        throw new RuntimeException('The SMTP test server did not start: ' . (string) @file_get_contents($log));
    }

    return [
        'proc'  => $proc,
        'port'  => (int) trim((string) file_get_contents($ready)),
        'ready' => $ready,
    ];
}

/**
 * @param array{proc: resource, port: int, ready: string} $server
 */
function mail_test_stop_smtp(array $server): void
{
    if (isset($server['proc']) && is_resource($server['proc'])) {
        @proc_terminate($server['proc']);
        @proc_close($server['proc']);
    }

    if (!empty($server['ready'])) {
        @unlink($server['ready']);
    }
}

t('mail settings default to PHP mail with sensible From fallbacks', function () {
    $settings = [
        'site_title'   => 'Example Site',
        'site_url'     => 'https://example.com',
        'contact_email' => 'hello@example.com',
    ];

    $config = mail_config($settings);

    assert_eq('mail', $config['transport'], 'mail() is the default transport');
    assert_eq(587, $config['port'], 'the SMTP port starts at the usual STARTTLS port');
    assert_eq('starttls', $config['encryption'], 'STARTTLS is the default encryption');
    assert_eq('hello@example.com', $config['from_address'], 'the contact address is the default From');
    assert_eq('Example Site', $config['from_name'], 'the site title is the default From name');
    assert_eq([], mail_config_problems($settings), 'the default email settings are complete');

    $fallback = mail_config([
        'site_title'    => '',
        'site_url'      => 'https://example.com',
        'contact_email' => '',
    ]);

    assert_eq('no-reply@example.com', $fallback['from_address'], 'the site host supplies the no-reply fallback');
});

t('mail validation reports missing SMTP pieces and bad sender values', function () {
    $smtp = [
        'mail_transport'  => 'smtp',
        'mail_host'       => '',
        'mail_port'       => 587,
        'mail_encryption' => 'starttls',
        'mail_username'   => 'user',
        'mail_password'   => '',
    ];

    assert_eq(['host', 'auth'], mail_config_problems($smtp), 'a missing host and password are reported');

    $smtp['mail_host']       = 'not a host';
    $smtp['mail_port']       = 70000;
    $smtp['mail_encryption'] = 'ssl';
    $smtp['mail_password']   = 'secret';

    assert_eq(
        ['host', 'port', 'encryption'],
        mail_config_problems($smtp),
        'a space in the host, an out-of-range port and an unknown encryption are reported'
    );

    assert_contains(
        'from_address',
        implode(',', mail_config_problems(['mail_from_address' => 'not-an-address'])),
        'an invalid From address is reported'
    );
    assert_contains(
        'from_name',
        implode(',', mail_config_problems(['mail_from_name' => "Bad\r\nName"])),
        'a line break in the From name is reported'
    );
});

t('Health reports whether the mail transport is ready', function () {
    $snapshot = mail_test_snapshot(mail_test_setting_keys());

    $mailStatus = static function (): ?string {
        foreach (health_checks() as $check) {
            if ($check['label'] === admin_trans('health_mail')) {
                return (string) $check['status'];
            }
        }

        return null;
    };

    try {
        save_settings([
            'mail_transport'    => 'mail',
            'mail_host'         => '',
            'mail_port'         => 587,
            'mail_encryption'   => 'starttls',
            'mail_username'     => '',
            'mail_password'     => '',
            'mail_from_address' => '',
            'mail_from_name'    => '',
        ]);
        assert_eq('ok', $mailStatus(), 'the default mail transport is reported as ready');

        save_settings([
            'mail_transport'  => 'smtp',
            'mail_host'       => '',
            'mail_port'       => 587,
            'mail_encryption' => 'starttls',
        ]);
        assert_eq('warn', $mailStatus(), 'an incomplete SMTP configuration is reported as a warning');
    } finally {
        mail_test_restore($snapshot);
    }
});

t('mail rejects line breaks before logging or sending anything', function () {
    $snapshot = mail_test_snapshot(mail_test_setting_keys());
    $logFile  = STORAGE_PATH . '/logs/forms.log';

    save_settings([
        'mail_transport'    => 'mail',
        'site_title'        => 'Test Site',
        'site_url'          => 'https://example.com',
        'contact_email'     => 'contact@example.com',
        'mail_from_address' => '',
        'mail_from_name'    => '',
    ]);
    @unlink($logFile);

    try {
        assert_false(
            mail_send('recipient@example.com', "Hi\r\nBcc: evil@example.com", 'Body'),
            'a subject with a line break is refused'
        );
        assert_contains('subject', strtolower(mail_last_error()), 'the error names the subject');

        assert_false(
            mail_send('recipient@example.com', 'Hi', 'Body', ["X-Test: ok\r\nBcc: evil@example.com"]),
            'a header with a line break is refused'
        );
        assert_contains('header', strtolower(mail_last_error()), 'the error names the header');

        assert_false(mail_send('not-an-address', 'Hi', 'Body'), 'an invalid recipient is refused');
        assert_false(is_file($logFile), 'nothing was logged');
    } finally {
        mail_test_restore($snapshot);
        @unlink($logFile);
    }
});

t('the mail helper logs the configured From and keeps the submitter in Reply-To', function () {
    $snapshot = mail_test_snapshot(mail_test_setting_keys());
    $logFile  = STORAGE_PATH . '/logs/forms.log';

    save_settings([
        'mail_transport'    => 'mail',
        'site_title'        => 'Test Site',
        'site_url'          => 'https://example.com',
        'contact_email'     => 'contact@example.com',
        'mail_from_address' => '',
        'mail_from_name'    => '',
    ]);
    @unlink($logFile);

    try {
        $sent = mail_send('recipient@example.com', 'Hello', 'Body', [
            'Reply-To: sender@example.com',
            'From: evil@example.com',
        ]);

        assert_true($sent, 'the message is accepted: ' . mail_last_error());

        $log = (string) @file_get_contents($logFile);

        assert_contains('From: Test Site <contact@example.com>', $log, 'the configured From wins');
        assert_contains('Reply-To: sender@example.com', $log, 'the submitter stays in Reply-To');
        assert_not_contains('evil@example.com', $log, 'a caller-supplied From header is ignored');
    } finally {
        mail_test_restore($snapshot);
        @unlink($logFile);
    }
});

t('a non-ASCII subject is MIME-encoded', function () {
    $snapshot = mail_test_snapshot(mail_test_setting_keys());
    $logFile  = STORAGE_PATH . '/logs/forms.log';

    save_settings([
        'mail_transport'    => 'mail',
        'site_title'        => 'Test Site',
        'site_url'          => 'https://example.com',
        'contact_email'     => 'contact@example.com',
        'mail_from_address' => '',
        'mail_from_name'    => '',
    ]);
    @unlink($logFile);

    try {
        $subject = 'New Kontaktformulär submission';

        assert_true(mail_send('recipient@example.com', $subject, 'Body'), 'the message is accepted: ' . mail_last_error());

        $log    = (string) @file_get_contents($logFile);
        $blocks = array_values(array_filter(explode("\n\n", trim($log))));
        $entry  = json_decode($blocks[0] ?? '', true);
        $logged = is_array($entry) ? (string) ($entry['subject'] ?? '') : '';

        assert_contains('=?UTF-8?', $logged, 'the subject is encoded');
        assert_eq($subject, mb_decode_mimeheader($logged), 'the encoded subject decodes to the original');
    } finally {
        mail_test_restore($snapshot);
        @unlink($logFile);
    }
});

t('the SMTP client authenticates with PLAIN and sends a message', function () {
    $snapshot = mail_test_snapshot(mail_test_setting_keys());
    $server   = mail_test_start_smtp('plain');

    try {
        save_settings([
            'mail_transport'    => 'smtp',
            'mail_host'         => '127.0.0.1',
            'mail_port'         => $server['port'],
            'mail_encryption'   => 'none',
            'mail_username'     => 'smtp-user',
            'mail_password'     => 'smtp-secret',
            'mail_from_address' => 'sender@example.com',
            'mail_from_name'    => 'Test Sender',
        ]);

        assert_true(
            mail_send('recipient@example.com', 'SMTP test', 'Hello from the SMTP test.'),
            'the SMTP send succeeds: ' . mail_last_error()
        );
        assert_eq('', mail_last_error(), 'no error remains after a successful send');
    } finally {
        mail_test_stop_smtp($server);
        mail_test_restore($snapshot);
    }
});

t('the SMTP client supports AUTH LOGIN', function () {
    $snapshot = mail_test_snapshot(mail_test_setting_keys());
    $server   = mail_test_start_smtp('login');

    try {
        save_settings([
            'mail_transport'    => 'smtp',
            'mail_host'         => '127.0.0.1',
            'mail_port'         => $server['port'],
            'mail_encryption'   => 'none',
            'mail_username'     => 'smtp-user',
            'mail_password'     => 'smtp-secret',
            'mail_from_address' => 'sender@example.com',
            'mail_from_name'    => 'Test Sender',
        ]);

        assert_true(
            mail_send('recipient@example.com', 'SMTP login test', 'Hello from AUTH LOGIN.'),
            'the AUTH LOGIN send succeeds: ' . mail_last_error()
        );
    } finally {
        mail_test_stop_smtp($server);
        mail_test_restore($snapshot);
    }
});

t('a rejected SMTP login fails with the response and no password', function () {
    $snapshot = mail_test_snapshot(mail_test_setting_keys());
    $server   = mail_test_start_smtp('reject');
    $password = 'super-secret-smtp-password';

    try {
        save_settings([
            'mail_transport'    => 'smtp',
            'mail_host'         => '127.0.0.1',
            'mail_port'         => $server['port'],
            'mail_encryption'   => 'none',
            'mail_username'     => 'smtp-user',
            'mail_password'     => $password,
            'mail_from_address' => 'sender@example.com',
            'mail_from_name'    => 'Test Sender',
        ]);

        assert_false(mail_send('recipient@example.com', 'SMTP reject test', 'Hello.'), 'the rejected login fails');

        $error = mail_last_error();

        assert_contains('535', $error, 'the server response is reported');
        assert_not_contains($password, $error, 'the password is not in the error');
    } finally {
        mail_test_stop_smtp($server);
        mail_test_restore($snapshot);
    }
});

t('an incomplete SMTP configuration fails cleanly', function () {
    $snapshot = mail_test_snapshot(mail_test_setting_keys());

    save_settings([
        'mail_transport'  => 'smtp',
        'mail_host'       => '',
        'mail_port'       => 587,
        'mail_encryption' => 'starttls',
        'mail_username'   => '',
        'mail_password'   => '',
    ]);

    try {
        assert_false(mail_send('recipient@example.com', 'Hello', 'Body'), 'the send fails without a host');
        assert_contains('configuration', strtolower(mail_last_error()), 'the failure names the configuration');
    } finally {
        mail_test_restore($snapshot);
    }
});

exit(test_summary());
