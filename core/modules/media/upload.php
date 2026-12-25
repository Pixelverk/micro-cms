<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Media upload processing
|--------------------------------------------------------------------------
| Filename slugs, resized variants and the LQIP placeholder. The admin upload
| and replace handler posts files; the Imagick work lives here so the handler
| is request handling rather than image processing.
*/

function sanitize_filename(string $name): string {
    return preg_replace('/[^a-zA-Z0-9_\-]/', '-', strtolower($name));
}

function save_resized_image(string $sourcePath, string $destPath, int $targetWidth, string $format, int $quality = 80, bool $stripMeta = true): array {
    $img = new Imagick();
    try {
        $img->readImage($sourcePath);
        if ($stripMeta) $img->stripImage();
        if (method_exists($img, 'autoOrient')) $img->autoOrient();

        $origWidth = $img->getImageWidth();
        $origHeight = $img->getImageHeight();
        $width = min($targetWidth, $origWidth);
        $img->thumbnailImage($width, 0);

        switch ($format) {
            case 'webp':
            case 'jpeg':
            case 'jpg':
                $img->setImageCompressionQuality($quality);
                break;
            case 'png':
                $img->setImageCompressionQuality(9);
                break;
        }

        $img->setImageFormat($format);

        $dir = dirname($destPath);
        if (!is_dir($dir)) mkdir($dir, 0755, true);

        $img->writeImage($destPath);

        return [
            'path'   => $destPath,
            'width'  => $img->getImageWidth(),
            'height' => $img->getImageHeight(),
            'size'   => filesize($destPath)
        ];
    } finally {
        $img->clear();
        $img->destroy();
    }
}

function generate_lqip(string $sourcePath, int $width = 20): ?string {
    try {
        $img = new Imagick($sourcePath);
        $img->stripImage();
        if (method_exists($img, 'autoOrient')) $img->autoOrient();
        $img->thumbnailImage($width, 0);
        $img->setImageFormat('jpeg');
        $data = $img->getImageBlob();
        $img->clear();
        $img->destroy();
        return 'data:image/jpeg;base64,' . base64_encode($data);
    } catch (Exception $e) {
        error_log("LQIP FAILED: {$sourcePath} | error: " . $e->getMessage());
        return null;
    }
}

/**
 * Widths, quality and format choices for generated image variants.
 *
 * @return array{widths: list<int>, max_width: int, quality: int, strip_meta: bool, generate_webp: bool}
 */
function media_image_settings(?array $settings = null): array
{
    $settings ??= load_settings();

    $defaultWidths = [320, 640, 1280];
    $sizesSetting  = $settings['media_sizes'] ?? null;

    if (is_string($sizesSetting) && trim($sizesSetting) !== '') {
        $widths = array_map('intval', array_filter(array_map('trim', explode(',', $sizesSetting))));
    } elseif (is_array($sizesSetting) && $sizesSetting !== []) {
        $widths = array_map('intval', $sizesSetting);
    } else {
        $widths = $defaultWidths;
    }

    $widths = array_values(array_unique(array_filter($widths, static fn(int $width): bool => $width > 0)));

    if ($widths === []) {
        $widths = $defaultWidths;
    }

    return [
        'widths'        => $widths,
        'max_width'     => max($widths),
        'quality'       => (int) ($settings['quality_webp'] ?? 80),
        'strip_meta'    => (bool) ($settings['strip_metadata'] ?? true),
        'generate_webp' => (bool) ($settings['generate_webp'] ?? true),
    ];
}

/**
 * Oriented dimensions of an image file.
 *
 * @return array{width: int, height: int}|null
 */
function media_image_dimensions(string $path): ?array
{
    try {
        $image = new Imagick($path);

        if (method_exists($image, 'autoOrient')) {
            $image->autoOrient();
        }

        $width  = $image->getImageWidth();
        $height = $image->getImageHeight();
        $image->clear();
        $image->destroy();

        return $width > 0 && $height > 0
            ? ['width' => $width, 'height' => $height]
            : null;
    } catch (Throwable $exception) {
        return null;
    }
}

/**
 * Make sure a raster image row has a source file to edit.
 *
 * New uploads always have one. Older rows get a copy of their current largest
 * file, so the first edit does not lose the original.
 *
 * @return array{absolute: string, relative: string, created: bool}|null
 */
function media_ensure_source(array $media): ?array
{
    $sourceRelative = trim((string) ($media['source_path'] ?? ''), '/');

    if ($sourceRelative !== '') {
        $sourceAbsolute = media_absolute_path($sourceRelative);

        if ($sourceAbsolute !== null) {
            return ['absolute' => $sourceAbsolute, 'relative' => $sourceRelative, 'created' => false];
        }
    }

    $largest = media_largest_variant_path($media);

    if ($largest === null) {
        return null;
    }

    $largestAbsolute = media_absolute_path($largest);
    $baseDirectory   = media_base_directory((string) ($media['base_path'] ?? ''));

    if ($largestAbsolute === null || $baseDirectory === null) {
        return null;
    }

    $extension = strtolower(pathinfo($largest, PATHINFO_EXTENSION));

    if ($extension === '') {
        $extension = strtolower(pathinfo((string) ($media['original_name'] ?? ''), PATHINFO_EXTENSION));
    }

    if ($extension === '') {
        return null;
    }

    $baseName = sanitize_filename(pathinfo((string) ($media['original_name'] ?? ''), PATHINFO_FILENAME));

    if ($baseName === '') {
        $baseName = 'file';
    }

    $sourceRelative = trim((string) ($media['base_path'] ?? ''), '/') . '/source/' . $baseName . '.' . $extension;
    $sourceAbsolute = $baseDirectory . '/source/' . $baseName . '.' . $extension;
    $sourceFolder   = dirname($sourceAbsolute);

    if (!is_dir($sourceFolder) && !mkdir($sourceFolder, 0775, true)) {
        return null;
    }

    if (!@copy($largestAbsolute, $sourceAbsolute)) {
        return null;
    }

    return ['absolute' => $sourceAbsolute, 'relative' => $sourceRelative, 'created' => true];
}

/**
 * Apply the transform to a copy of the source and return a temporary image.
 *
 * @return array{path: string, width: int, height: int}|null
 */
function media_transform_to_temp(string $sourceAbsolute, array $transform, string $mimeType): ?array
{
    $temporary = null;
    $image     = null;

    try {
        $image = new Imagick($sourceAbsolute);

        if (method_exists($image, 'autoOrient')) {
            $image->autoOrient();
        }

        if ($image->getImageColorspace() === Imagick::COLORSPACE_CMYK) {
            $image->transformImageColorspace(Imagick::COLORSPACE_RGB);
        }

        if (!empty($transform['flip_h'])) {
            $image->flopImage();
        }

        if (!empty($transform['flip_v'])) {
            $image->flipImage();
        }

        $rotate = (int) ($transform['rotate'] ?? 0);

        if ($rotate !== 0) {
            $image->rotateImage(new ImagickPixel('transparent'), $rotate);
        }

        $crop = $transform['crop'] ?? null;

        if (is_array($crop)) {
            $width  = $image->getImageWidth();
            $height = $image->getImageHeight();
            $x      = (int) round((float) $crop['x'] * $width);
            $y      = (int) round((float) $crop['y'] * $height);
            $cropW  = (int) round((float) $crop['width'] * $width);
            $cropH  = (int) round((float) $crop['height'] * $height);

            $x     = max(0, min($x, $width - 1));
            $y     = max(0, min($y, $height - 1));
            $cropW = max(1, min($cropW, $width - $x));
            $cropH = max(1, min($cropH, $height - $y));

            if ($cropW !== $width || $cropH !== $height || $x !== 0 || $y !== 0) {
                $image->cropImage($cropW, $cropH, $x, $y);
            }
        }

        $image->setImagePage(0, 0, 0, 0);
        $image->setImageOrientation(Imagick::ORIENTATION_TOPLEFT);

        $temporary = tempnam(sys_get_temp_dir(), 'cms-media-');

        if ($temporary === false) {
            return null;
        }

        if (str_contains(strtolower($mimeType), 'jpeg') || str_contains(strtolower($mimeType), 'jpg')) {
            $image->setImageFormat('jpeg');
            $image->setImageCompressionQuality(100);
        } else {
            $image->setImageFormat('png');
        }

        $image->writeImage($temporary);

        return [
            'path'   => $temporary,
            'width'  => $image->getImageWidth(),
            'height' => $image->getImageHeight(),
        ];
    } catch (Throwable $exception) {
        if ($temporary !== null && is_file($temporary)) {
            @unlink($temporary);
        }

        debug_log('media transform failed: ' . $exception->getMessage());

        return null;
    } finally {
        if ($image !== null) {
            $image->clear();
            $image->destroy();
        }
    }
}

/**
 * Rebuild an image row's variants from its source and transform.
 *
 * The caller writes the returned fields to the row. Files that the old format
 * map listed but the new one does not are removed from the media folder.
 *
 * @return array{source_path: string, width: int, height: int, formats: array<string, list<string>>, sizes: array<int, array{width: int, height: int}>, lqip: ?string}
 */
function media_regenerate_image(array $media, ?array $settings = null): array
{
    $source = media_ensure_source($media);

    if ($source === null) {
        throw new RuntimeException('The image has no usable source file.');
    }

    $workPath  = $source['absolute'];
    $temporary = null;

    try {
        $transform = media_transform_decode(isset($media['transform_json']) ? (string) $media['transform_json'] : null);

        if (media_transform_changes_image($transform)) {
            $temporary = media_transform_to_temp($workPath, $transform, (string) ($media['mime_type'] ?? ''));

            if ($temporary === null) {
                throw new RuntimeException('The image could not be transformed.');
            }

            $workPath   = $temporary['path'];
            $workWidth  = $temporary['width'];
            $workHeight = $temporary['height'];
        } else {
            $dimensions = media_image_dimensions($workPath);

            if ($dimensions === null) {
                throw new RuntimeException('The image could not be read.');
            }

            $workWidth  = $dimensions['width'];
            $workHeight = $dimensions['height'];
        }

        $config   = media_image_settings($settings);
        $basePath = trim((string) ($media['base_path'] ?? ''), '/');
        $baseDir  = media_base_directory($basePath);

        if ($baseDir === null) {
            throw new RuntimeException('The media folder could not be found.');
        }

        $originalName = (string) ($media['original_name'] ?? '');
        $baseName     = sanitize_filename(pathinfo($originalName, PATHINFO_FILENAME));
        $extension    = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));

        if ($baseName === '') {
            $baseName = 'file';
        }

        if ($extension === '') {
            $extension = match (strtolower((string) ($media['mime_type'] ?? ''))) {
                'image/jpeg'  => 'jpg',
                'image/png'   => 'png',
                'image/webp'  => 'webp',
                'image/gif'   => 'gif',
                'image/svg+xml' => 'svg',
                default       => '',
            };
        }

        if ($extension === '') {
            throw new RuntimeException('The image has no usable file extension.');
        }

        $formatsToGenerate = $config['generate_webp']
            ? array_values(array_unique(['webp', $extension]))
            : [$extension];
        $displayWidth  = min($workWidth, $config['max_width']);
        $fullWidth     = $displayWidth;
        $fullHeight    = (int) round($workHeight * ($displayWidth / $workWidth));
        $formats       = [];
        $sizes         = [];

        foreach ($formatsToGenerate as $format) {
            $destination = $baseDir . '/' . $baseName . '.' . $format;
            $relative    = $basePath . '/' . $baseName . '.' . $format;

            try {
                $resized = save_resized_image(
                    $workPath,
                    $destination,
                    $displayWidth,
                    $format,
                    $config['quality'],
                    $config['strip_meta']
                );
                $formats[$format][]   = $relative;
                $sizes[$displayWidth] = [
                    'width'  => (int) $resized['width'],
                    'height' => (int) $resized['height'],
                ];
                $fullWidth  = (int) $resized['width'];
                $fullHeight = (int) $resized['height'];
            } catch (Throwable $exception) {
                debug_log("FORMAT FAILED: {$workPath} | format {$format} | " . $exception->getMessage());
            }

            foreach ($config['widths'] as $width) {
                if ($width >= $displayWidth) {
                    continue;
                }

                $destination = $baseDir . '/' . $baseName . '-' . $width . '.' . $format;
                $relative    = $basePath . '/' . $baseName . '-' . $width . '.' . $format;

                try {
                    $resized = save_resized_image(
                        $workPath,
                        $destination,
                        $width,
                        $format,
                        $config['quality'],
                        $config['strip_meta']
                    );
                    $formats[$format][] = $relative;
                    $sizes[$width]      = [
                        'width'  => (int) $resized['width'],
                        'height' => (int) $resized['height'],
                    ];
                } catch (Throwable $exception) {
                    debug_log("RESIZE FAILED: {$workPath} | width {$width} | format {$format} | " . $exception->getMessage());
                }
            }
        }

        $lqip = generate_lqip($workPath);

        $newPaths = [];

        foreach ($formats as $paths) {
            foreach ($paths as $path) {
                $newPaths[$path] = true;
            }
        }

        $oldPaths = [];

        foreach (media_formats($media) as $paths) {
            foreach ((array) $paths as $path) {
                if (is_string($path) && $path !== '') {
                    $oldPaths[$path] = true;
                }
            }
        }

        foreach (array_keys($oldPaths) as $oldPath) {
            if (isset($newPaths[$oldPath]) || $oldPath === $source['relative']) {
                continue;
            }

            if ($basePath !== '' && !str_starts_with($oldPath, $basePath . '/')) {
                continue;
            }

            $oldAbsolute = media_absolute_path($oldPath);

            if ($oldAbsolute !== null) {
                @unlink($oldAbsolute);
            }
        }

        return [
            'source_path' => $source['relative'],
            'width'       => $fullWidth,
            'height'      => $fullHeight,
            'formats'     => $formats,
            'sizes'       => $sizes,
            'lqip'        => $lqip,
        ];
    } finally {
        if ($temporary !== null && is_file($temporary['path'])) {
            @unlink($temporary['path']);
        }
    }
}
