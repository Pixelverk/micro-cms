<?php
declare(strict_types=1);

// ----------------------------
// Only allow POST
// ----------------------------
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit(admin_trans('error_method'));
}

$pdo = db();
$now = time();
$settings = load_settings();

// ----------------------------
// Get POST data
// ----------------------------
$replaceId    = !empty($_POST['replace_id']) ? (int)$_POST['replace_id'] : null;
$altText      = trim($_POST['alt_text'] ?? '');
$description  = trim($_POST['description'] ?? '');
$caption      = trim($_POST['caption'] ?? '');
$translations = is_array($_POST['translations'] ?? null) ? $_POST['translations'] : [];
$file         = $_FILES['file'] ?? null;
$hasNewUpload = $file && $file['error'] === UPLOAD_ERR_OK;

// The image editor posts its crop/rotation state as one JSON field. Its
// absence means an older form that only edits alt text or replaces a file.
$transformInput  = isset($_POST['transform']) && is_string($_POST['transform']) ? trim($_POST['transform']) : '';
$postedTransform = null;

if ($transformInput !== '') {
    $postedTransform = media_transform_from_json($transformInput);

    if ($postedTransform === null) {
        redirect_with_toast('media', 'error', admin_trans('media_error_transform'));
    }
}

// ----------------------------
// Config from settings
// ----------------------------
$maxSize = 10 * 1024 * 1024; // 10MB
$allowedExtensions = ['jpg','jpeg','png','gif','webp','svg','pdf','mp4','webm'];

// Extension -> acceptable sniffed MIME types. Uploads that claim one type but
// contain another (a .png that is really PHP, say) are rejected.
$allowedMimeTypes = [
    'jpg'  => ['image/jpeg'],
    'jpeg' => ['image/jpeg'],
    'png'  => ['image/png', 'image/apng'],
    'gif'  => ['image/gif'],
    'webp' => ['image/webp'],
    'svg'  => ['image/svg+xml', 'text/plain', 'text/html', 'application/xml', 'text/xml'],
    'pdf'  => ['application/pdf'],
    'mp4'  => ['video/mp4'],
    'webm' => ['video/webm'],
];

// ----------------------------
// Initialize variables
// ----------------------------
$relativeBasePath = $originalName = $mimeType = null;
$originalSize = $width = $height = null;
$formats = [];
$sizes = [];
$lqip = null;
$sourcePath = null;
$transformJson = null;

// ----------------------------
// Handle file upload
// ----------------------------
if ($hasNewUpload) {
    if ($file['error'] !== UPLOAD_ERR_OK) redirect_with_toast('media', 'error', admin_trans('media_error_upload'));
    if ($file['size'] > $maxSize) redirect_with_toast('media', 'error', admin_trans('media_error_too_large'));
    if (!is_uploaded_file($file['tmp_name'])) redirect_with_toast('media', 'error', admin_trans('media_error_invalid_upload'));

    $originalName = $file['name'];
    $extension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
    if (!in_array($extension, $allowedExtensions, true)) redirect_with_toast('media', 'error', admin_trans('media_error_type'));

    // SVG can carry scripts, so it is opt-in rather than always allowed.
    if ($extension === 'svg' && ($settings['allow_svg'] ?? false) !== true) {
        redirect_with_toast('media', 'error', admin_trans('media_error_svg'));
    }

    // Sniff the real type before the file reaches storage, so a .png that is
    // really something else never lands on disk.
    $sniffedMime = null;

    if (function_exists('finfo_open')) {
        $finfo = finfo_open(FILEINFO_MIME_TYPE);

        if ($finfo) {
            $sniffedMime = finfo_file($finfo, $file['tmp_name']) ?: null;
            finfo_close($finfo);
        }
    } elseif (function_exists('mime_content_type')) {
        $sniffedMime = mime_content_type($file['tmp_name']) ?: null;
    }

    $expectedMimes = $allowedMimeTypes[$extension] ?? [];

    if ($sniffedMime !== null && $expectedMimes && !in_array($sniffedMime, $expectedMimes, true)) {
        debug_log("media upload rejected: {$originalName} sniffed as {$sniffedMime}");
        redirect_with_toast('media', 'error', admin_trans('media_error_not_real', ['extension' => strtoupper($extension)]));
    }

    // Build YYYY/MM/unique folder
    $year  = date('Y');
    $month = date('m');
    $uniqueFolder = bin2hex(random_bytes(6));
    $targetDir = STORAGE_PATH . "/media/{$year}/{$month}/{$uniqueFolder}";
    if (!is_dir($targetDir)) mkdir($targetDir, 0755, true);
    $relativeBasePath = "{$year}/{$month}/{$uniqueFolder}";

    // Move original file
    $baseName = sanitize_filename(pathinfo($originalName, PATHINFO_FILENAME));
    if ($baseName === '') $baseName = 'file';
    $targetOriginal = "{$targetDir}/{$baseName}.{$extension}";
    if (!move_uploaded_file($file['tmp_name'], $targetOriginal)) redirect_with_toast('media', 'error', admin_trans('media_error_move'));

    $mimeType = mime_content_type($targetOriginal) ?: ($sniffedMime ?? 'application/octet-stream');
    $originalSize = filesize($targetOriginal);

    // Determine if image
    $isImage = str_starts_with($mimeType, 'image/');

    if ($isImage) {
        // The untouched upload becomes the source, separate from the generated
        // variant ladder. The full-size variant still lands at the old path.
        $sourceRelative = "{$relativeBasePath}/source/{$baseName}.{$extension}";
        $sourceAbsolute = STORAGE_PATH . '/media/' . $sourceRelative;
        $sourceFolder   = dirname($sourceAbsolute);

        if (!is_dir($sourceFolder) && !mkdir($sourceFolder, 0775, true)) {
            redirect_with_toast('media', 'error', admin_trans('media_error_move'));
        }

        if (!@rename($targetOriginal, $sourceAbsolute)) {
            redirect_with_toast('media', 'error', admin_trans('media_error_move'));
        }

        $sourcePath = $sourceRelative;

        try {
            $generated = media_regenerate_image([
                'base_path'      => $relativeBasePath,
                'original_name'  => $originalName,
                'mime_type'      => $mimeType,
                'source_path'    => $sourcePath,
                'formats_json'   => '{}',
                'transform_json' => null,
            ], $settings);
        } catch (Throwable $exception) {
            debug_log('media upload generation failed: ' . $exception->getMessage());
            redirect_with_toast('media', 'error', admin_trans('media_error_image'));
        }

        $width        = $generated['width'];
        $height       = $generated['height'];
        $formats      = $generated['formats'];
        $sizes        = $generated['sizes'];
        $lqip         = $generated['lqip'];
        $sourcePath   = $generated['source_path'];
        $transformJson = null;
    } else {
        // Non-images: just store original
        $formats = [$extension => ["{$relativeBasePath}/{$baseName}.{$extension}"]];
        $sizes = [];
        $lqip = null;
        $width = 0;
        $height = 0;
    }
}

// ----------------------------
// Insert / Update DB
// ----------------------------
if ($replaceId) {
    $stmt = $pdo->prepare("SELECT * FROM media WHERE id = ?");
    $stmt->execute([$replaceId]);
    $existing = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$existing) redirect_with_toast('media', 'error', admin_trans('media_error_item_not_found'));

    if (!$hasNewUpload) {
        // Keep old file data
        $originalName = $existing['original_name'];
        $relativeBasePath = $existing['base_path'];
        $mimeType = $existing['mime_type'];
        $originalSize = $existing['original_size'];
        $width = $existing['width'];
        $height = $existing['height'];
        $formats = json_decode((string) $existing['formats_json'], true) ?? [];
        $sizes = json_decode((string) $existing['sizes_json'], true) ?? [];
        $lqip = $existing['lqip_base64'];
        $sourcePath = $existing['source_path'] ?? null;
        $transformJson = $existing['transform_json'] ?? null;

        if ($postedTransform !== null && media_is_editable_image($existing)) {
            $oldTransform = media_transform_decode($existing['transform_json'] ?? null);

            if ($oldTransform !== $postedTransform) {
                if (media_transform_pixels_differ($oldTransform, $postedTransform)) {
                    $row = $existing;
                    $row['transform_json'] = media_transform_encode($postedTransform);

                    try {
                        $generated = media_regenerate_image($row, $settings);
                    } catch (Throwable $exception) {
                        debug_log('media transform failed: ' . $exception->getMessage());
                        redirect_with_toast('media', 'error', admin_trans('media_error_image'));
                    }

                    $sourcePath = $generated['source_path'];
                    $width = $generated['width'];
                    $height = $generated['height'];
                    $formats = $generated['formats'];
                    $sizes = $generated['sizes'];
                    $lqip = $generated['lqip'];
                }

                $transformJson = media_transform_encode($postedTransform);
            }
        }
    } else {
        // Delete the old folder safely
        $oldFolder = realpath(STORAGE_PATH . '/media/' . $existing['base_path']);
        if ($oldFolder && is_dir($oldFolder)) {
            delete_media_directory($oldFolder);
        }
    }

    $stmt = $pdo->prepare("
        UPDATE media SET
            original_name = ?,
            base_path     = ?,
            mime_type     = ?,
            original_size = ?,
            width         = ?,
            height        = ?,
            formats_json  = ?,
            sizes_json    = ?,
            lqip_base64   = ?,
            source_path   = ?,
            transform_json = ?,
            alt_text      = ?,
            description   = ?,
            caption       = ?,
            updated_at    = ?
        WHERE id = ?
    ");

    $stmt->execute([
        $originalName,
        $relativeBasePath,
        $mimeType,
        $originalSize,
        $width,
        $height,
        json_encode($formats, JSON_UNESCAPED_SLASHES),
        json_encode($sizes, JSON_UNESCAPED_SLASHES),
        $lqip,
        $sourcePath,
        $transformJson,
        $altText,
        $description,
        $caption,
        $now,
        $replaceId
    ]);

    $msg = admin_trans('media_updated');
} else {
    $stmt = $pdo->prepare("
        INSERT INTO media (
            original_name,
            base_path,
            source_path,
            transform_json,
            mime_type,
            original_size,
            width,
            height,
            formats_json,
            sizes_json,
            lqip_base64,
            alt_text,
            description,
            caption,
            created_at,
            updated_at
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
    ");

    $stmt->execute([
        $originalName,
        $relativeBasePath,
        $sourcePath,
        $transformJson,
        $mimeType,
        $originalSize,
        $width,
        $height,
        json_encode($formats, JSON_UNESCAPED_SLASHES),
        json_encode($sizes, JSON_UNESCAPED_SLASHES),
        $lqip,
        $altText,
        $description,
        $caption,
        $now,
        $now
    ]);

    $newMediaId = (int) $pdo->lastInsertId();
    $msg = admin_trans('media_uploaded');
}

// ----------------------------
// Done
// ----------------------------
// Audit the upload/replace (the id differs per branch, so read it here).
$mediaId = $replaceId ?: ($newMediaId ?? null);

if ($mediaId !== null) {
    save_media_translations((int) $mediaId, $translations);
}

invalidate_cache();

log_activity(
    $replaceId ? 'media.replaced' : 'media.uploaded',
    'media',
    $mediaId !== null ? (int) $mediaId : null,
    (string) ($originalName ?? ''),
    []
);

redirect_with_toast('media', 'success', $msg);
