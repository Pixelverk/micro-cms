<?php
declare(strict_types=1);



/**
 * Resolve a media id or an absolute URL to a URL.
 *
 * The shape every image setting accepts. Callers that need an absolute URL
 * (Open Graph, JSON-LD) pass the result through absolute_url(). Anything
 * else — a filename, a stray value — is not an image and resolves to nothing;
 * render_image() is the entry point that shows the CMS placeholder for one.
 */
function resolve_image_value(string $value, ?int $width = null): string
{
    $value = trim($value);

    if ($value === '') {
        return '';
    }

    if (ctype_digit($value)) {
        return media_url((int) $value, $width);
    }

    if (preg_match('#^https?://#i', $value)) {
        return $value;
    }

    return '';
}


/**
 * Total bytes in a directory tree.
 */
function media_directory_size(string $dir): int
{
    $bytes = 0;

    foreach (scandir($dir) ?: [] as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }

        $path = $dir . '/' . $entry;

        if (is_dir($path)) {
            $bytes += media_directory_size($path);
        } elseif (is_file($path)) {
            $bytes += (int) filesize($path);
        }
    }

    return $bytes;
}


/**
 * Delete one media row and the folder holding its files.
 *
 * Returns 'deleted', 'not_found' or 'invalid_path'. The folder goes first: a
 * row left behind would render a broken image on the site, while a folder left
 * behind is only wasted bytes. The path is resolved against the media directory
 * so a crafted base_path can never reach outside storage.
 */
function media_delete(int $id): string
{
    $pdo = db();

    $stmt = $pdo->prepare("SELECT base_path FROM media WHERE id = ? LIMIT 1");
    $stmt->execute([$id]);
    $basePath = $stmt->fetchColumn();

    if ($basePath === false) {
        return 'not_found';
    }

    $mediaRoot = realpath(STORAGE_PATH . '/media');
    $folder    = $mediaRoot === false ? false : realpath($mediaRoot . '/' . $basePath);

    if ($folder === false || !str_starts_with($folder, $mediaRoot)) {
        return 'invalid_path';
    }

    delete_media_directory($folder);

    // The uploader creates YYYY/MM folders; remove them once they are empty.
    $dir = dirname($folder);
    while ($dir !== $mediaRoot && is_dir($dir) && count(scandir($dir)) === 2) {
        @rmdir($dir);
        $dir = dirname($dir);
    }

    $pdo->prepare("DELETE FROM media WHERE id = ?")->execute([$id]);
    $pdo->prepare("DELETE FROM media_translations WHERE media_id = ?")->execute([$id]);

    return 'deleted';
}


/**
 * Recursively delete a media folder and everything inside it.
 *
 * Used when media is removed and when a replacement upload supersedes an
 * existing file's folder. Callers validate the path first.
 */
function delete_media_directory(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }

    foreach (scandir($dir) ?: [] as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }

        $path = $dir . '/' . $entry;

        if (is_dir($path)) {
            delete_media_directory($path);
        } else {
            @unlink($path);
        }
    }

    @rmdir($dir);
}


/**
 * Load a media row once per request.
 */
function media_by_id(int $id): ?array
{
    if ($id <= 0) {
        return null;
    }

    static $cache = [];

    if (array_key_exists($id, $cache)) {
        return $cache[$id];
    }

    $stmt = db()->prepare("SELECT * FROM media WHERE id = ? LIMIT 1");
    $stmt->execute([$id]);

    return $cache[$id] = ($stmt->fetch(PDO::FETCH_ASSOC) ?: null);
}


/**
 * Decoded formats map: ['webp' => ['path1', ...], 'jpg' => [...]].
 *
 * @return array<string, list<string>>
 */
function media_formats(array $media): array
{
    $formats = json_decode((string) ($media['formats_json'] ?? ''), true);

    return is_array($formats) ? $formats : [];
}


/**
 * Public URL for a media row, optionally the variant nearest a width.
 *
 * Non-image media (PDF, MP4, …) only has the original, which formats_json
 * still records, so this works for every media type.
 */
function media_url(int $id, ?int $width = null, ?string $format = null): string
{
    $media = media_by_id($id);

    return $media ? media_url_from_row($media, $width, $format) : '';
}

/**
 * Public URL for a media row already loaded by the caller.
 *
 * @param array<string, mixed> $media
 */
function media_url_from_row(array $media, ?int $width = null, ?string $format = null): string
{
    $formats = media_formats($media);

    $chosen = null;

    if ($format !== null && !empty($formats[$format])) {
        $chosen = $formats[$format];
    } else {
        foreach (['webp', 'jpg', 'jpeg', 'png', 'gif'] as $candidate) {
            if (!empty($formats[$candidate])) {
                $chosen = $formats[$candidate];
                break;
            }
        }
    }

    // Fall back to whatever the first format recorded (covers pdf, mp4, …).
    if ($chosen === null) {
        foreach ($formats as $paths) {
            if (!empty($paths)) {
                $chosen = $paths;
                break;
            }
        }
    }

    // A row with no recorded variants at all: rebuild the original path.
    if ($chosen === null) {
        $original = (string) ($media['original_name'] ?? '');

        if ($original === '' || empty($media['base_path'])) {
            return '';
        }

        $base = sanitize_slug(pathinfo($original, PATHINFO_FILENAME));
        $ext  = strtolower(pathinfo($original, PATHINFO_EXTENSION));

        return $ext === '' ? '' : url("media/{$media['base_path']}/{$base}.{$ext}");
    }

    // Pick the variant whose width token is closest to the request.
    $best = null;
    $bestDistance = PHP_INT_MAX;

    foreach ($chosen as $path) {
        $variantWidth = null;

        if (preg_match('/-(\d+)\.[a-z0-9]+$/i', $path, $matches)) {
            $variantWidth = (int) $matches[1];
        }

        if ($width === null || $variantWidth === null) {
            $best = $best ?? $path;
            continue;
        }

        $distance = abs($variantWidth - $width);

        if ($distance < $bestDistance) {
            $best = $path;
            $bestDistance = $distance;
        }
    }

    $best = $best ?? reset($chosen);

    return $best ? url('media/' . $best) : '';
}

/**
 * Absolute path to a file inside storage/media, or null when it is unsafe or
 * missing.
 */
function media_absolute_path(string $relative): ?string
{
    $root = realpath(STORAGE_PATH . '/media');

    if ($root === false) {
        return null;
    }

    $relative = ltrim(str_replace('\\', '/', $relative), '/');

    if ($relative === '' || str_contains($relative, '..')) {
        return null;
    }

    $path = realpath($root . '/' . $relative);

    return $path !== false && str_starts_with($path, $root . '/') && is_file($path) ? $path : null;
}

/**
 * The absolute folder a media row's base_path names.
 */
function media_base_directory(string $basePath): ?string
{
    $root = realpath(STORAGE_PATH . '/media');

    if ($root === false) {
        return null;
    }

    $basePath = trim(str_replace('\\', '/', $basePath), '/');

    if ($basePath === '' || str_contains($basePath, '..')) {
        return null;
    }

    $directory = realpath($root . '/' . $basePath);

    return $directory !== false && str_starts_with($directory, $root . '/') && is_dir($directory)
        ? $directory
        : null;
}

/**
 * The largest generated file of a media row, relative to storage/media.
 */
function media_largest_variant_path(array $media): ?string
{
    $best      = null;
    $bestWidth = -1;

    foreach (media_formats($media) as $paths) {
        foreach ((array) $paths as $path) {
            if (!is_string($path) || $path === '') {
                continue;
            }

            $width = preg_match('/-(\d+)\.[a-z0-9]+$/i', $path, $matches)
                ? (int) $matches[1]
                : (int) ($media['width'] ?? 0);

            if ($width > $bestWidth) {
                $best      = $path;
                $bestWidth = $width;
            }
        }
    }

    if ($best !== null) {
        return $best;
    }

    // Rows from before the variant ladder only have their uploaded file.
    $original  = (string) ($media['original_name'] ?? '');
    $basePath  = trim((string) ($media['base_path'] ?? ''), '/');
    $baseName  = sanitize_slug(pathinfo($original, PATHINFO_FILENAME));
    $extension = strtolower(pathinfo($original, PATHINFO_EXTENSION));

    return $basePath !== '' && $baseName !== '' && $extension !== ''
        ? "{$basePath}/{$baseName}.{$extension}"
        : null;
}

/**
 * The image the inspector edits: the untouched source, or the largest existing
 * file when an older row has no source yet.
 */
function media_edit_source_url(array $media): string
{
    $source = trim((string) ($media['source_path'] ?? ''), '/');

    if ($source !== '' && media_absolute_path($source) !== null) {
        return url('media/' . $source);
    }

    $largest = media_largest_variant_path($media);

    return $largest !== null && media_absolute_path($largest) !== null
        ? url('media/' . $largest)
        : '';
}

/**
 * SVG stays an image for rendering, but it is not rasterized for editing.
 */
function media_is_editable_image(array $media): bool
{
    return media_is_image($media) && (string) ($media['mime_type'] ?? '') !== 'image/svg+xml';
}

/**
 * The canonical transform values for an image with no edits.
 *
 * The crop rectangle and the focal point are normalised to 0..1. Rotation is
 * clockwise in 90-degree steps, applied after the flips; the crop applies to
 * that oriented image.
 *
 * @return array{rotate: int, flip_h: bool, flip_v: bool, crop: array{x: float, y: float, width: float, height: float}, focal: array{x: float, y: float}}
 */
function media_transform_defaults(): array
{
    return [
        'rotate' => 0,
        'flip_h' => false,
        'flip_v' => false,
        'crop'   => ['x' => 0.0, 'y' => 0.0, 'width' => 1.0, 'height' => 1.0],
        'focal'  => ['x' => 0.5, 'y' => 0.5],
    ];
}

function media_transform_clamp(float $value, float $min, float $max): float
{
    return max($min, min($max, $value));
}

function media_transform_round(float $value): float
{
    return round($value, 6);
}

/**
 * Fill in defaults and bring stored transform values back into range.
 */
function media_transform_normalize(array $data): array
{
    $defaults = media_transform_defaults();

    $rotate = is_numeric($data['rotate'] ?? null) ? ((int) $data['rotate'] % 360 + 360) % 360 : 0;

    if (!in_array($rotate, [0, 90, 180, 270], true)) {
        $rotate = 0;
    }

    $cropData = is_array($data['crop'] ?? null) ? $data['crop'] : [];
    $x        = media_transform_clamp((float) ($cropData['x'] ?? 0), 0.0, 1.0);
    $y        = media_transform_clamp((float) ($cropData['y'] ?? 0), 0.0, 1.0);
    $width    = media_transform_clamp((float) ($cropData['width'] ?? 1), 0.0, 1.0);
    $height   = media_transform_clamp((float) ($cropData['height'] ?? 1), 0.0, 1.0);

    if ($width <= 0.0 || $height <= 0.0) {
        $x = $y = 0.0;
        $width = $height = 1.0;
    } else {
        $width  = min($width, 1.0 - $x);
        $height = min($height, 1.0 - $y);
    }

    $focalData = is_array($data['focal'] ?? null) ? $data['focal'] : [];

    return [
        'rotate' => $rotate,
        'flip_h' => !empty($data['flip_h']),
        'flip_v' => !empty($data['flip_v']),
        'crop'   => [
            'x'      => media_transform_round($x),
            'y'      => media_transform_round($y),
            'width'  => media_transform_round($width),
            'height' => media_transform_round($height),
        ],
        'focal' => [
            'x' => media_transform_round(media_transform_clamp((float) ($focalData['x'] ?? $defaults['focal']['x']), 0.0, 1.0)),
            'y' => media_transform_round(media_transform_clamp((float) ($focalData['y'] ?? $defaults['focal']['y']), 0.0, 1.0)),
        ],
    ];
}

/**
 * Decode a stored transform, tolerating old or missing values.
 */
function media_transform_decode(?string $json): array
{
    if ($json === null || trim($json) === '') {
        return media_transform_defaults();
    }

    $data = json_decode($json, true);

    return is_array($data) ? media_transform_normalize($data) : media_transform_defaults();
}

/**
 * Parse a transform posted by the editor, or null when it is malformed.
 */
function media_transform_from_json(string $json): ?array
{
    $data = json_decode($json, true);

    if (!is_array($data)) {
        return null;
    }

    if (array_key_exists('rotate', $data)) {
        $raw = $data['rotate'];

        if (!is_int($raw) && !(is_float($raw) && floor($raw) === $raw)) {
            return null;
        }

        $rotate = ((int) $raw % 360 + 360) % 360;

        if (!in_array($rotate, [0, 90, 180, 270], true)) {
            return null;
        }
    }

    foreach (['flip_h', 'flip_v'] as $flip) {
        if (array_key_exists($flip, $data) && !is_bool($data[$flip])) {
            return null;
        }
    }

    if (array_key_exists('crop', $data)) {
        if (!is_array($data['crop'])) {
            return null;
        }

        foreach (['x', 'y', 'width', 'height'] as $key) {
            if (!isset($data['crop'][$key]) || !is_numeric($data['crop'][$key])) {
                return null;
            }
        }

        $x = (float) $data['crop']['x'];
        $y = (float) $data['crop']['y'];
        $w = (float) $data['crop']['width'];
        $h = (float) $data['crop']['height'];

        if ($x < 0.0 || $y < 0.0 || $x > 1.0 || $y > 1.0 || $w <= 0.0 || $h <= 0.0
            || $x + $w > 1.000001 || $y + $h > 1.000001
        ) {
            return null;
        }
    }

    if (array_key_exists('focal', $data)) {
        if (!is_array($data['focal'])) {
            return null;
        }

        foreach (['x', 'y'] as $key) {
            if (!isset($data['focal'][$key]) || !is_numeric($data['focal'][$key])) {
                return null;
            }

            if ((float) $data['focal'][$key] < 0.0 || (float) $data['focal'][$key] > 1.0) {
                return null;
            }
        }
    }

    return media_transform_normalize($data);
}

/**
 * Store null for the untouched default so old rows and fresh images share one
 * representation.
 */
function media_transform_encode(array $transform): ?string
{
    $normalized = media_transform_normalize($transform);

    if (media_transform_is_default($normalized)) {
        return null;
    }

    $json = json_encode($normalized, JSON_UNESCAPED_SLASHES);

    return $json !== false ? $json : null;
}

function media_transform_is_default(array $transform): bool
{
    return $transform == media_transform_defaults();
}

/**
 * Only pixel-affecting edits need the variant ladder rebuilt.
 */
function media_transform_pixels_differ(array $before, array $after): bool
{
    return (int) $before['rotate'] !== (int) $after['rotate']
        || (bool) $before['flip_h'] !== (bool) $after['flip_h']
        || (bool) $before['flip_v'] !== (bool) $after['flip_v']
        || $before['crop'] != $after['crop'];
}

/**
 * Does this transform do more than store a focal point?
 */
function media_transform_changes_image(array $transform): bool
{
    return (int) $transform['rotate'] !== 0
        || !empty($transform['flip_h'])
        || !empty($transform['flip_v'])
        || $transform['crop'] != media_transform_defaults()['crop'];
}


/**
 * Is this media row renderable as an image?
 */
function media_is_image(array $media): bool
{
    return str_starts_with((string) ($media['mime_type'] ?? ''), 'image/');
}
