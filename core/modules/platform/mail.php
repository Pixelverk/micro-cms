<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Outgoing mail
|--------------------------------------------------------------------------
|
| One send helper for form notifications, password resets and the Settings
| test action. Settings → Email chooses the host's mail() or a small SMTP
| client. A non-production install logs the mail() transport to
| storage/logs/forms.log; SMTP is used as configured so a test message can
| verify it.
|
*/

/**
 * Read the mail configuration, filling defaults from the site.
 *
 * @param array<string, mixed>|null $settings
 * @return array{transport: string, host: string, port: int, encryption: string, username: string, password: string, from_address: string, from_name: string}
 */
function mail_config(?array $settings = null): array
{
    $settings ??= load_settings();

    $transport = (string) ($settings['mail_transport'] ?? 'mail');
    $host      = trim((string) ($settings['mail_host'] ?? ''));
    $portValue = $settings['mail_port'] ?? 587;
    $port      = is_numeric($portValue) ? (int) $portValue : 0;
    $encryption = (string) ($settings['mail_encryption'] ?? 'starttls');
    $username   = trim((string) ($settings['mail_username'] ?? ''));
    $password   = (string) ($settings['mail_password'] ?? '');

    $fromAddress = trim((string) ($settings['mail_from_address'] ?? ''));

    if ($fromAddress === '') {
        $fromAddress = mail_default_from_address($settings);
    }

    $fromName = trim((string) ($settings['mail_from_name'] ?? ''));

    if ($fromName === '') {
        $fromName = trim((string) ($settings['site_title'] ?? ''));
    }

    return [
        'transport'    => $transport,
        'host'         => $host,
        'port'         => $port,
        'encryption'   => $encryption,
        'username'     => $username,
        'password'     => $password,
        'from_address' => $fromAddress,
        'from_name'    => $fromName,
    ];
}

/**
 * The fallback From address: the contact address, then no-reply at the site host.
 *
 * @param array<string, mixed> $settings
 */
function mail_default_from_address(array $settings): string
{
    $contact = trim((string) ($settings['contact_email'] ?? ''));

    foreach (preg_split('/\s*,\s*/', $contact) ?: [] as $candidate) {
        if (validate_email($candidate)) {
            return $candidate;
        }
    }

    $origin = trim((string) ($settings['site_url'] ?? ''));

    if ($origin === '') {
        $origin = site_origin();
    }

    $host = parse_url($origin, PHP_URL_HOST);

    if (!is_string($host) || $host === '') {
        $host = 'localhost';
    }

    return 'no-reply@' . $host;
}

/**
 * Problems with the current mail configuration, as short codes.
 *
 * The settings page turns the codes into translated messages; Health only needs
 * to know whether the transport is ready. No secret is ever returned.
 *
 * @param array<string, mixed> $settings
 * @return list<string>
 */
function mail_config_problems(array $settings): array
{
    $config   = mail_config($settings);
    $problems = [];

    if (!in_array($config['transport'], ['mail', 'smtp'], true)) {
        $problems[] = 'transport';
    }

    if ($config['transport'] === 'smtp') {
        if ($config['host'] === '' || preg_match('/\s/', $config['host'])) {
            $problems[] = 'host';
        }

        if ($config['port'] < 1 || $config['port'] > 65535) {
            $problems[] = 'port';
        }

        if (!in_array($config['encryption'], ['none', 'starttls', 'tls'], true)) {
            $problems[] = 'encryption';
        }

        if ($config['username'] !== '' && $config['password'] === '') {
            $problems[] = 'auth';
        }
    }

    $rawFrom = is_scalar($settings['mail_from_address'] ?? null) ? (string) $settings['mail_from_address'] : '';

    if (trim($rawFrom) !== '' && !validate_email(trim($rawFrom))) {
        $problems[] = 'from_address';
    }

    $rawName = is_scalar($settings['mail_from_name'] ?? null) ? (string) $settings['mail_from_name'] : '';

    if (strpbrk($rawName, "\r\n") !== false) {
        $problems[] = 'from_name';
    }

    return array_values(array_unique($problems));
}

/**
 * The last send error, or an empty string after a successful send.
 *
 * Passing a value replaces the stored error.
 */
function mail_last_error(?string $set = null): string
{
    static $error = '';

    if ($set !== null) {
        $error = $set;
    }

    return $error;
}

/**
 * RFC 2047 encode a non-ASCII subject.
 *
 * The encoded words are joined with spaces rather than folded lines, so the
 * value carries no line breaks into mail() or the SMTP message builder.
 */
function mail_encode_subject(string $subject): string
{
    if (!preg_match('/[\x80-\xFF]/', $subject)) {
        return $subject;
    }

    return mb_encode_mimeheader($subject, 'UTF-8', 'B', '');
}

/**
 * Send one plain-text email using the configured transport.
 *
 * Additional headers are caller-supplied lines without line breaks. A From
 * header from the caller is ignored: the configured From address and name
 * always win, and a submitter's address belongs in Reply-To.
 *
 * @param list<string> $headers
 */
function mail_send(string $to, string $subject, string $body, array $headers = []): bool
{
    mail_last_error('');

    $settings = load_settings();
    $problems = mail_config_problems($settings);

    if ($problems !== []) {
        mail_last_error('Invalid mail configuration: ' . implode(', ', $problems) . '.');

        return false;
    }

    $config = mail_config($settings);
    $to     = trim($to);

    if (!validate_email($to)) {
        mail_last_error('The recipient address is not valid.');

        return false;
    }

    if (strpbrk($subject, "\r\n") !== false) {
        mail_last_error('The subject contains a line break.');

        return false;
    }

    $subject = mail_encode_subject($subject);

    $cleanHeaders = [];

    foreach ($headers as $header) {
        if (!is_string($header) || strpbrk($header, "\r\n") !== false) {
            mail_last_error('An email header contains a line break.');

            return false;
        }

        if (stripos(ltrim($header), 'from:') === 0) {
            continue;
        }

        $cleanHeaders[] = $header;
    }

    $fromAddress = $config['from_address'];

    if (!validate_email($fromAddress)) {
        mail_last_error('The From address is not valid.');

        return false;
    }

    if (strpbrk($config['from_name'], "\r\n") !== false) {
        mail_last_error('The From name contains a line break.');

        return false;
    }

    $fromHeader = $config['from_name'] !== ''
        ? 'From: ' . $config['from_name'] . ' <' . $fromAddress . '>'
        : 'From: ' . $fromAddress;

    $allHeaders = array_merge(['Date: ' . date('r'), $fromHeader], $cleanHeaders);
    $env        = config('env') ?? 'production';

    if ($config['transport'] === 'mail' && $env !== 'production') {
        $logDir = STORAGE_PATH . '/logs';

        if (!is_dir($logDir)) {
            @mkdir($logDir, 0775, true);
        }

        $log = [
            'to'      => $to,
            'subject' => $subject,
            'body'    => $body,
            'headers' => $allHeaders,
            'time'    => date('c'),
        ];

        file_put_contents($logDir . '/forms.log', json_encode($log, JSON_PRETTY_PRINT) . "\n\n", FILE_APPEND);

        return true;
    }

    if ($config['transport'] === 'mail') {
        $headersString = implode("\r\n", $allHeaders);

        if (!mail($to, $subject, $body, $headersString)) {
            mail_last_error('PHP mail() returned false.');

            return false;
        }

        return true;
    }

    $message = 'To: ' . $to . "\r\n"
        . 'Subject: ' . $subject . "\r\n"
        . implode("\r\n", $allHeaders) . "\r\n\r\n"
        . $body;

    return mail_smtp_send($config, $to, $fromAddress, $message);
}

/**
 * Send a prepared message through SMTP.
 *
 * @param array{transport: string, host: string, port: int, encryption: string, username: string, password: string, from_address: string, from_name: string} $config
 */
function mail_smtp_send(array $config, string $to, string $from, string $message): bool
{
    $host       = $config['host'];
    $port       = $config['port'];
    $encryption = $config['encryption'];
    $scheme     = $encryption === 'tls' ? 'tls' : 'tcp';
    $context    = stream_context_create([
        'ssl' => [
            'verify_peer'      => true,
            'verify_peer_name' => true,
            'peer_name'        => $host,
        ],
    ]);

    $errno  = 0;
    $errstr = '';
    $socket = @stream_socket_client(
        $scheme . '://' . $host . ':' . $port,
        $errno,
        $errstr,
        10,
        STREAM_CLIENT_CONNECT,
        $context
    );

    if (!is_resource($socket)) {
        mail_last_error('Could not connect to the SMTP server: ' . ($errstr !== '' ? $errstr : 'connection failed'));

        return false;
    }

    stream_set_timeout($socket, 10);

    $greeting = mail_smtp_read($socket);

    if ($greeting['code'] !== 220) {
        mail_last_error('The SMTP server did not greet with 220: ' . $greeting['text']);
        fclose($socket);

        return false;
    }

    $helloName = parse_url(site_origin(), PHP_URL_HOST);

    if (!is_string($helloName) || $helloName === '') {
        $helloName = 'localhost';
    }

    $ehlo = mail_smtp_command($socket, 'EHLO ' . $helloName);

    if ($ehlo === null || $ehlo['code'] !== 250) {
        mail_last_error('The SMTP server did not accept EHLO: ' . ($ehlo['text'] ?? 'no response'));
        fclose($socket);

        return false;
    }

    $capabilities = $ehlo['text'];

    if ($encryption === 'starttls') {
        if (stripos($capabilities, 'STARTTLS') === false) {
            mail_last_error('The SMTP server does not advertise STARTTLS.');
            fclose($socket);

            return false;
        }

        $starttls = mail_smtp_command($socket, 'STARTTLS');

        if ($starttls === null || $starttls['code'] !== 220) {
            mail_last_error('The SMTP server refused STARTTLS: ' . ($starttls['text'] ?? 'no response'));
            fclose($socket);

            return false;
        }

        if (!@stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
            mail_last_error('Could not start TLS with the SMTP server.');
            fclose($socket);

            return false;
        }

        $ehlo = mail_smtp_command($socket, 'EHLO ' . $helloName);

        if ($ehlo === null || $ehlo['code'] !== 250) {
            mail_last_error('The SMTP server did not accept EHLO after STARTTLS: ' . ($ehlo['text'] ?? 'no response'));
            fclose($socket);

            return false;
        }

        $capabilities = $ehlo['text'];
    }

    if ($config['username'] !== '') {
        $mechanisms = mail_smtp_auth_mechanisms($capabilities);

        if (in_array('PLAIN', $mechanisms, true)) {
            $token = base64_encode("\0" . $config['username'] . "\0" . $config['password']);
            $auth  = mail_smtp_command($socket, 'AUTH PLAIN ' . $token);

            if ($auth === null || $auth['code'] !== 235) {
                mail_last_error('SMTP authentication failed: ' . ($auth['text'] ?? 'no response'));
                fclose($socket);

                return false;
            }
        } elseif (in_array('LOGIN', $mechanisms, true)) {
            $auth = mail_smtp_command($socket, 'AUTH LOGIN');

            if ($auth === null || $auth['code'] !== 334) {
                mail_last_error('SMTP authentication failed: ' . ($auth['text'] ?? 'no response'));
                fclose($socket);

                return false;
            }

            $user = mail_smtp_command($socket, base64_encode($config['username']));

            if ($user === null || $user['code'] !== 334) {
                mail_last_error('SMTP authentication failed: ' . ($user['text'] ?? 'no response'));
                fclose($socket);

                return false;
            }

            $pass = mail_smtp_command($socket, base64_encode($config['password']));

            if ($pass === null || $pass['code'] !== 235) {
                mail_last_error('SMTP authentication failed: ' . ($pass['text'] ?? 'no response'));
                fclose($socket);

                return false;
            }
        } else {
            mail_last_error('The SMTP server does not advertise AUTH PLAIN or AUTH LOGIN.');
            fclose($socket);

            return false;
        }
    }

    $mailFrom = mail_smtp_command($socket, 'MAIL FROM:<' . $from . '>');

    if ($mailFrom === null || $mailFrom['code'] !== 250) {
        mail_last_error('The SMTP server refused MAIL FROM: ' . ($mailFrom['text'] ?? 'no response'));
        fclose($socket);

        return false;
    }

    $rcpt = mail_smtp_command($socket, 'RCPT TO:<' . $to . '>');

    if ($rcpt === null || !in_array($rcpt['code'], [250, 251], true)) {
        mail_last_error('The SMTP server refused RCPT TO: ' . ($rcpt['text'] ?? 'no response'));
        fclose($socket);

        return false;
    }

    $data = mail_smtp_command($socket, 'DATA');

    if ($data === null || $data['code'] !== 354) {
        mail_last_error('The SMTP server refused DATA: ' . ($data['text'] ?? 'no response'));
        fclose($socket);

        return false;
    }

    $normalized = preg_replace("/\r\n|\r|\n/", "\r\n", $message) ?? $message;
    $lines      = explode("\r\n", rtrim($normalized, "\r\n"));

    foreach ($lines as $line) {
        if ($line !== '' && $line[0] === '.') {
            $line = '.' . $line;
        }

        if (!mail_smtp_write($socket, $line . "\r\n")) {
            fclose($socket);

            return false;
        }
    }

    if (!mail_smtp_write($socket, ".\r\n")) {
        fclose($socket);

        return false;
    }

    $accepted = mail_smtp_read($socket);

    if ($accepted['code'] !== 250) {
        mail_last_error('The SMTP server refused the message: ' . $accepted['text']);
        fclose($socket);

        return false;
    }

    @fwrite($socket, "QUIT\r\n");
    fclose($socket);

    return true;
}

/**
 * Run one SMTP command and return its response, or null when writing failed.
 *
 * @param resource $socket
 * @return array{code: int, text: string}|null
 */
function mail_smtp_command($socket, string $command): ?array
{
    if (!mail_smtp_write($socket, $command . "\r\n")) {
        return null;
    }

    return mail_smtp_read($socket);
}

/**
 * Read one complete SMTP response, so multi-line capabilities are included.
 *
 * @param resource $socket
 * @return array{code: int, text: string}
 */
function mail_smtp_read($socket): array
{
    $text = '';
    $code = 0;

    while (true) {
        $line = fgets($socket, 4096);

        if ($line === false) {
            mail_last_error('The SMTP server closed the connection.');

            return ['code' => 0, 'text' => $text];
        }

        $line = rtrim($line, "\r\n");
        $text .= ($text === '' ? '' : "\n") . $line;

        if ($code === 0) {
            $code = (int) substr($line, 0, 3);
        }

        if (strlen($line) < 4 || $line[3] !== '-') {
            break;
        }
    }

    return ['code' => $code, 'text' => $text];
}

/**
 * Write a complete SMTP line, retrying a short socket write.
 *
 * @param resource $socket
 */
function mail_smtp_write($socket, string $data): bool
{
    $length  = strlen($data);
    $written = 0;

    while ($written < $length) {
        $bytes = @fwrite($socket, substr($data, $written));

        if ($bytes === false || $bytes === 0) {
            mail_last_error('Could not write to the SMTP server.');

            return false;
        }

        $written += $bytes;
    }

    return true;
}

/**
 * The AUTH mechanisms an SMTP server advertises on its EHLO response.
 *
 * @return list<string>
 */
function mail_smtp_auth_mechanisms(string $ehlo): array
{
    $mechanisms = [];

    foreach (explode("\n", $ehlo) as $line) {
        if (preg_match('/^250[- ]AUTH[ =](.*)$/i', trim($line), $matches)) {
            foreach (preg_split('/\s+/', trim($matches[1])) ?: [] as $mechanism) {
                if ($mechanism !== '') {
                    $mechanisms[] = strtoupper($mechanism);
                }
            }
        }
    }

    return array_values(array_unique($mechanisms));
}
