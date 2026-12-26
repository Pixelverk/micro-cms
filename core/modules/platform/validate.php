<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Validation
|--------------------------------------------------------------------------
|
| Small, explicit helpers rather than a schema engine. Each function returns
| true/false (or a normalised value) so call sites stay readable:
|
|   $errors = [];
|   if (!validate_slug($slug)) { $errors['slug'] = 'Invalid slug.'; }
|   ...
|   validate_throw($errors);   // redirect/toast or 422 for JSON callers
|
*/


/**
 * Abort when validation failed. JSON callers get a 422 payload; admin form
 * posts get a toast and a redirect back.
 */
function validate_throw(array $errors, string $redirectPath = 'dashboard'): void
{
    if (!$errors) {
        return;
    }

    $message = implode(' ', array_values($errors));

    if (request_wants_json()) {
        http_response_code(422);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['error' => 'Validation failed', 'fields' => $errors]);
        exit;
    }

    // Always redirects (and exits); the JSON branch above is the only other shape.
    redirect_with_toast($redirectPath, 'error', $message);
}

/**
 * Store a failed admin form submission.
 *
 * The values live in the session under a one-time token carried in the redirect
 * query. That keeps the form usable after a validation failure without showing
 * old input again on a later, unrelated visit to the page.
 *
 * @param array<string, string> $errors
 * @param array<string, mixed>  $values
 * @return string the one-time token carried in the redirect query
 */
function admin_form_state_store(array $errors, array $values): string
{
    $token = bin2hex(random_bytes(16));
    $now   = time();
    $states = is_array($_SESSION['admin_form_states'] ?? null) ? $_SESSION['admin_form_states'] : [];

    foreach ($states as $key => $state) {
        if (!is_array($state) || (int) ($state['at'] ?? 0) < $now - 600) {
            unset($states[$key]);
        }
    }

    // Never keep credentials in the flash state. The password fields cannot be
    // refilled anyway and are expected to be entered again after a failure.
    unset(
        $values['_token'],
        $values['csp_nonce'],
        $values['password'],
        $values['password_confirm'],
        $values['mail_password']
    );

    $states[$token] = [
        'errors' => $errors,
        'values' => $values,
        'at'     => $now,
    ];

    $_SESSION['admin_form_states'] = $states;

    return $token;
}

/**
 * Take the form state named by the redirect token, if it is still fresh.
 */
function admin_form_state_take(?string $token): array
{
    $empty = ['errors' => [], 'values' => []];

    if (!is_string($token) || $token === '' || !is_array($_SESSION['admin_form_states'] ?? null)) {
        return $empty;
    }

    $state = $_SESSION['admin_form_states'][$token] ?? null;
    unset($_SESSION['admin_form_states'][$token]);

    if (!is_array($state) || (int) ($state['at'] ?? 0) < time() - 600) {
        return $empty;
    }

    return [
        'errors' => is_array($state['errors'] ?? null) ? $state['errors'] : [],
        'values' => is_array($state['values'] ?? null) ? $state['values'] : [],
    ];
}

/**
 * The failed form state carried by the current request, if any.
 */
function admin_form_state_from_request(): array
{
    return admin_form_state_take(
        isset($_GET['_form_state']) && is_string($_GET['_form_state']) ? $_GET['_form_state'] : null
    );
}

/**
 * Redirect an invalid admin form back to its page with its values preserved.
 *
 * @param array<string, string> $errors
 * @param array<string, mixed>  $values
 */
function admin_form_fail(array $errors, array $values, string $path, array $query = []): void
{
    if (request_wants_json()) {
        validate_throw($errors);
    }

    $query['_form_state'] = admin_form_state_store($errors, $values);
    redirect($path, $query);
}

/*
|--------------------------------------------------------------------------
| Individual rules
|--------------------------------------------------------------------------
*/

function validate_required(mixed $value): bool
{
    if (is_array($value)) {
        return $value !== [];
    }

    return trim((string) $value) !== '';
}

function validate_slug(string $slug, int $maxLength = 160): bool
{
    if ($slug === '' || strlen($slug) > $maxLength) {
        return false;
    }

    // Same shape the front-end router accepts.
    return (bool) preg_match('/^[a-z0-9\-]+$/', $slug);
}

function validate_url_prefix(string $prefix): bool
{
    if ($prefix === '') {
        return true;
    }

    return (bool) preg_match('#^[a-z0-9\-]+(/[a-z0-9\-]+)*$#', $prefix) && strlen($prefix) <= 120;
}

function validate_email(string $email, bool $allowEmpty = false): bool
{
    if ($email === '') {
        return $allowEmpty;
    }

    return filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
}

/**
 * A canonical origin: an http(s) origin with no path, query or fragment.
 * Blank is allowed when $allowEmpty (Settings treat blank as "work it out
 * from the request").
 */
function validate_site_url(string $url, bool $allowEmpty = false): bool
{
    $url = trim($url);

    if ($url === '') {
        return $allowEmpty;
    }

    return (bool) preg_match('#^https?://[a-z0-9.\-]+(:\d+)?$#i', $url);
}

/**
 * A comma-separated list of email addresses. Blank is allowed when $allowEmpty.
 */
function validate_email_list(string $value, bool $allowEmpty = true): bool
{
    $value = trim($value);

    if ($value === '') {
        return $allowEmpty;
    }

    foreach (preg_split('/\s*,\s*/', $value) ?: [] as $email) {
        if (!validate_email($email)) {
            return false;
        }
    }

    return true;
}

/**
 * A media id or an absolute URL.
 *
 * The shape every image setting accepts: the site's images are the ones its
 * editors uploaded, or somewhere else on the web. A bare filename is not one of
 * those — the theme ships icons and previews, not content pictures.
 */
function validate_image_reference(string $value, bool $allowEmpty = true): bool
{
    $value = trim($value);

    if ($value === '') {
        return $allowEmpty;
    }

    if (ctype_digit($value)) {
        return true;
    }

    return validate_url($value);
}

function validate_username(string $username): bool
{
    return (bool) preg_match('/^[a-z0-9._\-]{3,32}$/', strtolower($username));
}

/**
 * Two-letter language codes, optionally with a region (sv, en-GB).
 */
function validate_language_code(string $code): bool
{
    return (bool) preg_match('/^[a-z]{2}(-[A-Z]{2})?$/', $code);
}

function validate_enum(mixed $value, array $allowed): bool
{
    return in_array($value, $allowed, true);
}

function validate_int_range(mixed $value, int $min, int $max): bool
{
    if (!is_numeric($value)) {
        return false;
    }

    $int = (int) $value;

    return $int >= $min && $int <= $max;
}

/**
 * Absolute http(s) URL.
 */
function validate_url(string $url, bool $allowEmpty = false): bool
{
    if ($url === '') {
        return $allowEmpty;
    }

    if (filter_var($url, FILTER_VALIDATE_URL) === false) {
        return false;
    }

    return (bool) preg_match('#^https?://#i', $url);
}

/**
 * One absolute http(s) URL per line.
 *
 * @return list<string>|null null when any non-empty line is not a valid URL
 */
function validate_url_lines(string $value): ?array
{
    $urls = [];

    foreach (preg_split('/\R/', trim($value)) ?: [] as $line) {
        $line = trim($line);

        if ($line === '') {
            continue;
        }

        if (!validate_url($line)) {
            return null;
        }

        $urls[] = $line;
    }

    return array_values(array_unique($urls));
}

/**
 * Parse business opening hours.
 *
 * Lines look like "Mo-Fr 09:00-17:00" or "Sa,Su 10:00-14:00"; a day range may
 * not wrap around the week. Returns null for an invalid line, and [] for an
 * empty value.
 *
 * @return list<array{days: list<string>, opens: string, closes: string}>|null
 */
function opening_hours_parse(string $value): ?array
{
    $value = trim($value);

    if ($value === '') {
        return [];
    }

    $days = [
        'mo' => 'Mo',
        'tu' => 'Tu',
        'we' => 'We',
        'th' => 'Th',
        'fr' => 'Fr',
        'sa' => 'Sa',
        'su' => 'Su',
    ];
    $order  = array_values($days);
    $entries = [];

    foreach (preg_split('/\R/', $value) ?: [] as $line) {
        $line = trim($line);

        if ($line === '') {
            continue;
        }

        if (!preg_match('/^(.+?)\s+(\d{1,2}):(\d{2})\s*[-–]\s*(\d{1,2}):(\d{2})$/', $line, $match)) {
            return null;
        }

        $dayText = preg_replace('/\s+/', '', $match[1]) ?? '';
        $selected = [];

        foreach (explode(',', $dayText) as $range) {
            if ($range === '') {
                return null;
            }

            $parts = explode('-', $range);

            if (count($parts) === 1) {
                $day = $days[strtolower($parts[0])] ?? null;

                if ($day === null) {
                    return null;
                }

                $selected[] = $day;
                continue;
            }

            if (count($parts) !== 2) {
                return null;
            }

            $from = $days[strtolower($parts[0])] ?? null;
            $to   = $days[strtolower($parts[1])] ?? null;

            if ($from === null || $to === null) {
                return null;
            }

            $fromIndex = array_search($from, $order, true);
            $toIndex   = array_search($to, $order, true);

            if ($fromIndex === false || $toIndex === false || $fromIndex > $toIndex) {
                return null;
            }

            for ($i = $fromIndex; $i <= $toIndex; $i++) {
                $selected[] = $order[$i];
            }
        }

        $opensHour    = (int) $match[2];
        $opensMinute  = (int) $match[3];
        $closesHour   = (int) $match[4];
        $closesMinute = (int) $match[5];

        if (
            $selected === []
            || $opensHour > 23 || $opensMinute > 59
            || $closesHour > 23 || $closesMinute > 59
        ) {
            return null;
        }

        $entries[] = [
            'days'   => array_values(array_unique($selected)),
            'opens'  => sprintf('%02d:%02d', $opensHour, $opensMinute),
            'closes' => sprintf('%02d:%02d', $closesHour, $closesMinute),
        ];
    }

    return $entries;
}

/**
 * Parse and sanity-check a comma separated list of image widths.
 *
 * @return int[]|null null when the input is invalid
 */
function validate_sizes_csv(mixed $value): ?array
{
    $parts = is_array($value) ? $value : explode(',', (string) $value);

    $sizes = [];
    foreach ($parts as $part) {
        $part = trim((string) $part);
        if ($part === '') {
            continue;
        }

        if (!ctype_digit($part)) {
            return null;
        }

        $size = (int) $part;
        if ($size < 16 || $size > 4000) {
            return null;
        }

        $sizes[] = $size;
    }

    $sizes = array_values(array_unique($sizes));

    if (!$sizes || count($sizes) > 12) {
        return null;
    }

    sort($sizes);

    return $sizes;
}

/**
 * Normalise a datetime-local value ("2026-03-01T09:30") from the site
 * timezone into a UTC timestamp. Returns null when empty or unparseable.
 */
function validate_local_datetime(mixed $value, string $timezone = 'UTC'): ?int
{
    if (!is_string($value) || trim($value) === '') {
        return null;
    }

    try {
        $dt = new DateTime($value, new DateTimeZone($timezone));
    } catch (Throwable $exception) {
        return null;
    }

    return $dt->getTimestamp();
}

/**
 * Is a timestamp strictly in the future?
 */
function validate_future_timestamp(?int $timestamp): bool
{
    return $timestamp !== null && $timestamp > time();
}
