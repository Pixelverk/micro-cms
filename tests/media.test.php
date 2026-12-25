<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Media rendering helpers
|--------------------------------------------------------------------------
| picture() and media_url() are the theme-facing image API. They must cope
| with every shape the uploader produces, including smaller-than-requested
| images and non-image files.
|
*/

require __DIR__ . '/bootstrap.php';
test_fresh_database();

/**
 * Insert a media row and return its id.
 */
function seed_media(array $overrides = []): int
{
    $now = time();

    $row = array_merge([
        'original_name' => 'photo.jpg',
        'base_path'     => '2026/03/' . bin2hex(random_bytes(4)),
        'mime_type'     => 'image/jpeg',
        'original_size' => 12345,
        'width'         => 1200,
        'height'        => 800,
        'sizes_json'    => '{}',
        'formats_json'  => '{}',
        'lqip_base64'   => null,
        'alt_text'      => 'A nice photo',
        'description'   => null,
        'caption'       => null,
        'created_at'    => $now,
        'updated_at'    => $now,
    ], $overrides);

    $stmt = db()->prepare("
        INSERT INTO media (original_name, base_path, mime_type, original_size, width, height,
                           sizes_json, formats_json, lqip_base64, alt_text, description, caption,
                           created_at, updated_at)
        VALUES (:original_name, :base_path, :mime_type, :original_size, :width, :height,
                :sizes_json, :formats_json, :lqip_base64, :alt_text, :description, :caption,
                :created_at, :updated_at)
    ");
    $stmt->execute($row);

    return (int) db()->lastInsertId();
}

/**
 * A small PNG with four coloured quadrants, so rotation and flips are
 * distinguishable by pixel.
 */
function media_test_quadrant_png(string $path, int $width = 40, int $height = 20): void
{
    $image = new Imagick();
    $image->newImage($width, $height, '#ff0000', 'png');

    $draw = new ImagickDraw();
    $halfWidth  = (int) ceil($width / 2);
    $halfHeight = (int) ceil($height / 2);

    $draw->setFillColor(new ImagickPixel('#00ff00'));
    $draw->rectangle($halfWidth, 0, $width - 1, $halfHeight - 1);
    $draw->setFillColor(new ImagickPixel('#0000ff'));
    $draw->rectangle(0, $halfHeight, $halfWidth - 1, $height - 1);
    $draw->setFillColor(new ImagickPixel('#ffff00'));
    $draw->rectangle($halfWidth, $halfHeight, $width - 1, $height - 1);

    $image->drawImage($draw);
    $image->setImageFormat('png');
    $image->writeImage($path);
    $image->clear();
    $image->destroy();
}

/**
 * The colour of one quadrant of an image, as R, G, B or Y.
 */
function media_test_colour_at(string $path, float $x, float $y): string
{
    $image = new Imagick($path);
    $width = $image->getImageWidth();
    $height = $image->getImageHeight();
    $pixel = $image->getImagePixelColor(
        (int) floor($x * ($width - 1)),
        (int) floor($y * ($height - 1))
    );

    $red   = $pixel->getColorValue(Imagick::COLOR_RED);
    $green = $pixel->getColorValue(Imagick::COLOR_GREEN);
    $blue  = $pixel->getColorValue(Imagick::COLOR_BLUE);

    $image->clear();
    $image->destroy();

    if ($red > 0.5 && $green < 0.5 && $blue < 0.5) {
        return 'R';
    }

    if ($red < 0.5 && $green > 0.5 && $blue < 0.5) {
        return 'G';
    }

    if ($red < 0.5 && $green < 0.5 && $blue > 0.5) {
        return 'B';
    }

    if ($red > 0.5 && $green > 0.5 && $blue < 0.5) {
        return 'Y';
    }

    return '?';
}

/**
 * @return array<string, mixed>
 */
function media_test_settings(array $overrides = []): array
{
    return array_merge([
        'media_sizes'    => [40, 80, 120],
        'quality_webp'   => 80,
        'strip_metadata' => true,
        'generate_webp'  => false,
    ], $overrides);
}

t('media_by_id() is null for unknown ids', function () {
    assert_eq(null, media_by_id(0));
    assert_eq(null, media_by_id(999999));
});

t('media_url() picks the variant nearest the requested width', function () {
    $base = '2026/03/abc123';
    $id = seed_media([
        'base_path'    => $base,
        'formats_json' => json_encode([
            'webp' => ["{$base}/photo-320.webp", "{$base}/photo-640.webp", "{$base}/photo-1280.webp"],
            'jpg'  => ["{$base}/photo-320.jpg", "{$base}/photo-640.jpg"],
        ]),
    ]);

    assert_contains('photo-1280.webp', media_url($id, 1280), 'closest webp variant');
    assert_contains('photo-320.webp', media_url($id, 100), 'smallest when below the range');
    assert_contains('photo-640.webp', media_url($id, 700), 'nearest when between variants');

    // Explicit format wins.
    assert_contains('photo-640.jpg', media_url($id, 640, 'jpg'));
});

t('media_url() supports non-image media', function () {
    $base = '2026/03/deadbeef';
    $id = seed_media([
        'original_name' => 'report.pdf',
        'base_path'     => $base,
        'mime_type'     => 'application/pdf',
        'width'         => 0,
        'height'        => 0,
        'formats_json'  => json_encode(['pdf' => ["{$base}/report.pdf"]]),
    ]);

    assert_contains('report.pdf', media_url($id));
    assert_contains('media/' . $base, media_url($id));
});

t('media_url() rebuilds the original path when no variants exist', function () {
    $base = '2026/03/nnnnnnnn';
    $id = seed_media([
        'original_name' => 'My Photo.JPG',
        'base_path'     => $base,
        'formats_json'  => '{}',
    ]);

    // sanitize_slug() lowercases and dashes the stem.
    assert_eq(url("media/{$base}/my-photo.jpg"), media_url($id));
});

t('media_url() returns empty for a missing row', function () {
    assert_eq('', media_url(999999));
});

t('media_url_from_row() uses the configured site prefix', function () {
    $base = '2026/03/prefix01';
    $id   = seed_media([
        'base_path'    => $base,
        'formats_json' => json_encode(['webp' => ["{$base}/photo-640.webp"]]),
    ]);
    $media = media_by_id($id);

    assert_true(is_array($media), 'the row is loaded');

    $oldConfig = $GLOBALS['config'] ?? null;
    $GLOBALS['config'] = ['url' => '/sub'];

    try {
        assert_eq(
            url('media/' . $base . '/photo-640.webp'),
            media_url_from_row($media),
            'the URL is built through url()'
        );
        assert_contains('/sub/media/', media_url_from_row($media), 'and keeps a subfolder install');
        assert_eq(media_url($id), media_url_from_row($media), 'the id wrapper and the row helper agree');
    } finally {
        if ($oldConfig === null) {
            unset($GLOBALS['config']);
        } else {
            $GLOBALS['config'] = $oldConfig;
        }
    }
});

t('picture() renders srcset, sizes, LQIP and alt text', function () {
    $base = '2026/03/pic00001';
    $id = seed_media([
        'base_path'    => $base,
        'alt_text'     => 'Sunset over water',
        'lqip_base64'  => 'data:image/gif;base64,R0lGOD',
        'formats_json' => json_encode([
            'webp' => ["{$base}/photo-640.webp"],
            'jpg'  => ["{$base}/photo-640.jpg"],
        ]),
    ]);

    $html = picture($id);

    assert_contains('<picture>', $html);
    assert_contains('type="image/webp"', $html);
    assert_contains('photo-640.webp 640w', $html);
    assert_contains('photo-640.jpg 640w', $html, 'the fallback format is the img srcset');
    assert_contains('alt="Sunset over water"', $html);
    assert_contains('loading="lazy"', $html);
    assert_contains('background-image:url(data:image/gif;base64,R0lGOD)', $html, 'LQIP becomes a background');
    assert_contains('width="1200"', $html);
    assert_contains('height="800"', $html);
});

t('picture() only uses the largest available variant for small images', function () {
    // The uploader skips targets above the source width, so a 500px upload may
    // only ever have a 320px variant. It must still render.
    $base = '2026/03/small001';
    $id = seed_media([
        'base_path'    => $base,
        'width'        => 500,
        'height'       => 300,
        'formats_json' => json_encode([
            'webp' => ["{$base}/photo-320.webp"],
            'jpg'  => ["{$base}/photo-320.jpg"],
        ]),
    ]);

    $html = picture($id);

    assert_contains('photo-320.jpg 320w', $html);
    assert_contains('photo-320.webp 320w', $html);
    assert_not_contains('1280', $html);
});

t('picture() keeps attribute overrides from the caller', function () {
    $base = '2026/03/ovr00001';
    $id = seed_media([
        'base_path'    => $base,
        'formats_json' => json_encode(['jpg' => ["{$base}/photo-640.jpg"]]),
    ]);

    $html = picture($id, ['alt' => 'Custom alt', 'loading' => 'eager', 'class' => 'hero-image']);

    assert_contains('alt="Custom alt"', $html);
    assert_contains('loading="eager"', $html);
    assert_contains('class="hero-image"', $html);
});

t('picture() returns empty for non-images and missing variants', function () {
    $pdf = seed_media([
        'original_name' => 'doc.pdf',
        'mime_type'     => 'application/pdf',
        'formats_json'  => json_encode(['pdf' => ['2026/03/x/doc.pdf']]),
    ]);

    assert_eq('', picture($pdf), 'non-images must use media_url()');

    $noVariants = seed_media(['formats_json' => '{}']);
    assert_eq('', picture($noVariants), 'no variants means no picture element');

    assert_eq('', picture(999999), 'missing row');
});

t('resolve_image_value() picks a media variant width', function () {
    $base = '2026/03/riv00001';
    $id = seed_media([
        'base_path'    => $base,
        'formats_json' => json_encode([
            'webp' => ["{$base}/photo-320.webp", "{$base}/photo-1280.webp"],
        ]),
    ]);

    assert_contains('photo-1280.webp', resolve_image_value((string) $id, 1200), 'closest variant to the requested width');
    assert_eq('', resolve_image_value('icon-512.png'), 'the theme ships icons, not content images');
    assert_eq('', resolve_image_value('gone.png'), 'and a value that is not an image resolves to nothing, not a 404');
    assert_eq('https://example.test/x.jpg', resolve_image_value('https://example.test/x.jpg'));
    assert_eq('', resolve_image_value(''));
});

t('render_image() uses picture() for media ids and a bare img otherwise', function () {
    $base = '2026/03/rim00001';
    $id = seed_media([
        'base_path'    => $base,
        'alt_text'     => 'From the library',
        'formats_json' => json_encode([
            'webp' => ["{$base}/photo-640.webp"],
            'jpg'  => ["{$base}/photo-640.jpg"],
        ]),
    ]);

    $media = render_image((string) $id, ['class' => 'card-img-top']);

    assert_contains('<picture>', $media);
    assert_contains('image-wrapper', $media);
    assert_contains('photo-640.webp 640w', $media);
    assert_contains('class="card-img-top"', $media);
    assert_contains('alt="From the library"', $media, 'the media row supplies the alt');

    // A URL must stay a bare <img>. main.js only reveals images inside
    // .image-wrapper picture, so wrapping one would leave it invisible.
    $asset = render_image('https://example.test/photo.jpg', ['class' => 'img-fluid', 'alt' => 'A photo']);

    assert_contains('<img', $asset);
    assert_contains('class="img-fluid"', $asset);
    assert_contains('alt="A photo"', $asset);
    assert_not_contains('image-wrapper', $asset);
    assert_not_contains('<picture>', $asset);

    // A value that is not a media id and not a URL — the `:placeholder` a
    // schema default uses, or anything else — is the CMS's placeholder box.
    $missing = render_image('gone.png', ['class' => 'img-fluid', 'alt' => 'Gone']);

    assert_contains('<span class="img-fluid image-placeholder"', $missing);
    assert_contains('aria-hidden="true"', $missing);
    assert_contains('aspect-ratio: 3 / 2', $missing, 'the default slot shape');
    assert_not_contains('<img', $missing);
    assert_not_contains('alt=', $missing, 'there is no image to describe');

    $square = render_image(':placeholder', ['class' => 'rounded-circle', 'ratio' => '1']);

    assert_contains('aspect-ratio: 1', $square, 'the caller says what shape the slot is');
    assert_not_contains('ratio=', $square, 'the ratio is never emitted as an attribute');

    // A real image never picks the ratio up either.
    assert_not_contains('ratio', render_image('https://example.test/photo.jpg', ['ratio' => '1']));

    assert_eq('', render_image(''));
    assert_eq('', render_image(null));
});

t('picture() renders an upload that was already webp', function () {
    // The uploader generates the webp ladder plus the source format; for a webp
    // source those are the same, so formats_json holds webp alone. It must still
    // render rather than returning nothing.
    $base = '2026/03/webponly';
    $id = seed_media([
        'original_name' => 'photo.webp',
        'base_path'     => $base,
        'mime_type'     => 'image/webp',
        'formats_json'  => json_encode([
            'webp' => ["{$base}/photo-320.webp", "{$base}/photo-640.webp"],
        ]),
    ]);

    $html = picture($id);

    assert_contains('<picture>', $html);
    assert_contains('src="/media/' . $base . '/photo-320.webp"', $html, 'the img falls back to a webp variant');
    assert_contains('photo-640.webp 640w', $html);
    assert_not_contains('type="image/webp"', $html, 'a webp source would repeat the same srcset');

    assert_contains('<picture>', render_image((string) $id), 'and it renders through the theme helper');
});

t('render_image() falls back to the original file when there are no variants', function () {
    // An image the generator could not encode keeps its original, and an editor
    // who chose it should still get an <img>.
    $base = '2026/03/origonly';
    $id = seed_media([
        'original_name' => 'My Photo.JPG',
        'base_path'     => $base,
        'formats_json'  => '{}',
    ]);

    assert_eq('', picture($id), 'picture() has nothing to build a srcset from');

    $html = render_image((string) $id, ['class' => 'img-fluid']);

    assert_contains('<img', $html);
    assert_contains('src="' . url("media/{$base}/my-photo.jpg") . '"', $html);
    assert_contains('class="img-fluid"', $html);

    // A non-image id is not an image, even with a fallback available.
    $pdf = seed_media([
        'original_name' => 'doc.pdf',
        'mime_type'     => 'application/pdf',
        'formats_json'  => json_encode(['pdf' => ['2026/03/x/doc.pdf']]),
    ]);

    assert_eq('', render_image((string) $pdf));
});

t('media_with_locale() overlays localized alt text, descriptions and captions', function () {
    $oldLocales = get_setting('locales');
    $oldLocale  = current_locale();
    $id         = 0;
    $fallbackId = 0;

    set_setting('locales', [
        ['code' => 'en', 'label' => 'English'],
        ['code' => 'sv', 'label' => 'Svenska'],
    ]);
    locale_set_current('sv');

    try {
        $base = '2026/03/loc00001';
        $id = seed_media([
            'base_path'    => $base,
            'alt_text'     => 'Shared alt',
            'description'  => 'Shared description',
            'caption'      => 'Shared caption',
            'formats_json' => json_encode([
                'webp' => ["{$base}/photo-640.webp"],
                'jpg'  => ["{$base}/photo-640.jpg"],
            ]),
        ]);

        save_media_translations($id, [
            'sv' => ['alt_text' => 'Svensk alt', 'description' => '', 'caption' => 'Svensk bildtext'],
        ]);

        $localized = media_with_locale(media_by_id($id));

        assert_eq('Svensk alt', $localized['alt_text']);
        assert_eq('Shared description', $localized['description'], 'a blank field falls back to the shared value');
        assert_eq('Svensk bildtext', $localized['caption']);
        assert_eq('Svensk bildtext', media_caption($id), 'the caption helper resolves the locale');
        assert_contains('alt="Svensk alt"', picture($id), 'rendered images use the localized alt text');
        assert_contains('alt="Svensk alt"', render_image((string) $id));
        assert_contains('alt="Custom alt"', picture($id, ['alt' => 'Custom alt']), 'a caller override still wins');

        save_media_translations($id, [
            'sv' => ['alt_text' => 'Svensk alt', 'description' => 'Svensk beskrivning', 'caption' => ''],
        ]);
        assert_eq('Svensk beskrivning', media_with_locale(media_by_id($id))['description']);
        assert_eq('Shared caption', media_caption($id), 'a blank caption falls back to the shared value');

        locale_set_current('en');
        assert_eq('Shared alt', media_with_locale(media_by_id($id))['alt_text']);
        assert_eq('Shared caption', media_caption($id), 'the default locale uses the shared caption');
        assert_contains('alt="Shared alt"', picture($id), 'the default locale uses the shared values');

        locale_set_current('sv');
        save_media_translations($id, [
            'sv' => ['alt_text' => '', 'description' => '', 'caption' => 'Svensk bildtext'],
        ]);
        assert_true(media_translation($id, 'sv') !== null, 'a caption keeps the translation row alive');
        assert_eq('Shared alt', media_with_locale(media_by_id($id))['alt_text']);
        assert_eq('Svensk bildtext', media_caption($id));

        save_media_translations($id, ['sv' => ['alt_text' => '', 'description' => '', 'caption' => '']]);
        assert_eq(null, media_translation($id, 'sv'), 'clearing all three fields removes the translation');
        assert_eq('Shared caption', media_caption($id));

        save_media_translations($id, ['en' => ['alt_text' => 'Not stored']]);
        assert_eq(null, media_translation($id, 'en'), 'the default locale is not stored as a translation');
        assert_eq('', media_caption('https://example.test/photo.jpg'), 'a URL has no media caption');
        assert_eq('', media_caption(999999), 'a missing media row has no caption');

        $fallbackBase = '2026/03/loc00002';
        $fallbackId = seed_media([
            'base_path'    => $fallbackBase,
            'alt_text'     => 'Shared fallback alt',
            'formats_json' => '{}',
        ]);
        save_media_translations($fallbackId, ['sv' => ['alt_text' => 'Svensk fallback alt']]);
        assert_contains(
            'alt="Svensk fallback alt"',
            render_image((string) $fallbackId),
            'the no-variant fallback reads localized alt text too'
        );
    } finally {
        foreach ([$id, $fallbackId] as $cleanupId) {
            if ($cleanupId > 0) {
                db()->prepare("DELETE FROM media_translations WHERE media_id = ?")->execute([$cleanupId]);
                db()->prepare("DELETE FROM media WHERE id = ?")->execute([$cleanupId]);
            }
        }

        if ($oldLocales === null) {
            db()->prepare("DELETE FROM settings WHERE `key` = 'locales'")->execute();
        } else {
            set_setting('locales', $oldLocales);
        }

        locale_set_current($oldLocale);
        settings_cache_clear();
    }
});

t('media_usage_map() finds where a file is referenced', function () {
    $base  = '2026/03/used0001';
    $spare = '2026/03/spare001';

    $id    = seed_media(['base_path' => $base, 'formats_json' => json_encode(['webp' => ["{$base}/photo-640.webp"]])]);
    $other = seed_media(['base_path' => $spare, 'formats_json' => '{}']);

    // A page that names $id in an image prop and in the logo setting, and
    // $other only by path — once pasted into rich text, once in a menu.
    $body = [
        ['type' => 'hero-section', 'props' => ['title' => 'Hi', 'subtitle' => 'There', 'image' => (string) $id], 'children' => []],
        // `limit` is a number too, but it is not an image field, so it must not
        // be read as a media id.
        ['type' => 'blog-stories-section', 'props' => ['title' => 'News', 'limit' => (string) $other], 'children' => []],
        ['type' => 'quill-editor', 'props' => ['content' => '<img src="/media/' . $spare . '/photo-640.jpg">'], 'children' => []],
    ];

    db()->prepare("
        INSERT INTO content (type, title, slug, status, meta, body, created_at, updated_at)
        VALUES ('page', 'Usage Page', 'usage-page', 'published', ?, ?, :now, :now)
    ")->execute([json_encode(['thumbnail' => (string) $id]), json_encode($body), 'now' => time()]);

    set_setting('logo', (string) $id);
    set_setting('localized_default_og_images', ['sv' => (string) $id]);
    // A numeric setting is not a media reference either.
    set_setting('quality_webp', (string) $id);
    settings_cache_clear();

    db()->prepare("INSERT INTO menus (label, slug, items, updated_at) VALUES ('Usage Menu', 'usage-menu', ?, :now)")
        ->execute([json_encode([['label' => 'File', 'url' => '/media/' . $spare . '/photo-640.jpg']]), 'now' => time()]);

    $map = media_usage_map();

    assert_eq(
        ['Page “Usage Page”', 'Site settings (logo)', 'Site title and SEO (sv, default_og_image)'],
        $map[$id] ?? [],
        'an image prop and a setting'
    );
    assert_eq(['Page “Usage Page”', 'Menu “Usage Menu”'], $map[$other] ?? [], 'a path in rich text and in a menu');

    // A file nothing points at is absent rather than listed with no places.
    $unused = seed_media(['base_path' => '2026/03/unused01']);
    assert_false(isset($map[$unused]));

    set_setting('localized_default_og_images', []);
});

t('media_delete() removes the row and the folder, and refuses bad input', function () {
    $now = time();

    $insert = db()->prepare("
        INSERT INTO media (original_name, base_path, mime_type, original_size, width, height,
                           sizes_json, formats_json, lqip_base64, alt_text, description,
                           created_at, updated_at)
        VALUES (:name, :base, 'image/jpeg', 100, 10, 10, '{}', '{}', NULL, '', NULL, :now, :now)
    ");

    // A real row with files on disk, in the YYYY/MM folders the uploader makes.
    $base   = '2026/03/del00001';
    $folder = STORAGE_PATH . '/media/' . $base;
    @mkdir($folder, 0777, true);
    file_put_contents($folder . '/photo-640.jpg', 'x');

    $insert->execute(['name' => 'delete-me.jpg', 'base' => $base, 'now' => $now]);
    $id = (int) db()->lastInsertId();
    db()->prepare("
        INSERT INTO media_translations (media_id, locale, alt_text, description, caption, created_at, updated_at)
        VALUES (?, 'sv', 'Svensk alt', '', 'Svensk bildtext', ?, ?)
    ")->execute([$id, $now, $now]);

    assert_eq('deleted', media_delete($id));
    assert_false(is_dir($folder), 'the folder is gone');

    $check = db()->prepare("SELECT COUNT(*) FROM media WHERE id = ?");
    $check->execute([$id]);
    assert_eq(0, (int) $check->fetchColumn(), 'the row is gone');

    $checkTranslation = db()->prepare("SELECT COUNT(*) FROM media_translations WHERE media_id = ?");
    $checkTranslation->execute([$id]);
    assert_eq(0, (int) $checkTranslation->fetchColumn(), 'the media translations are gone too');

    // Empty YYYY/MM parents are tidied up behind it.
    assert_false(is_dir(STORAGE_PATH . '/media/2026/03'), 'the month folder is removed too');

    assert_eq('not_found', media_delete(999999), 'an unknown id is reported, not deleted');
    assert_eq('not_found', media_delete($id), 'deleting twice is a no-op');

    // A base path that climbs out of the media directory must never be followed.
    $insert->execute(['name' => 'escape.jpg', 'base' => '../../storage', 'now' => $now]);
    $escapeId = (int) db()->lastInsertId();

    assert_eq('invalid_path', media_delete($escapeId), 'a traversal path is refused');
    $check->execute([$escapeId]);
    assert_eq(1, (int) $check->fetchColumn(), 'and its row is left alone');
});

t('media_orphans() reports both directions and the repair is careful', function () {
    $now = time();

    $insert = db()->prepare("
        INSERT INTO media (original_name, base_path, mime_type, original_size, width, height,
                           sizes_json, formats_json, lqip_base64, alt_text, description,
                           created_at, updated_at)
        VALUES (:name, :base, 'image/jpeg', 100, 10, 10, '{}', '{}', NULL, '', NULL, :now, :now)
    ");

    $mediaRoot = STORAGE_PATH . '/media';

    // A row and its folder: in step, so neither direction reports it.
    $paired = '2026/04/aaaa0001';
    @mkdir($mediaRoot . '/' . $paired, 0777, true);
    file_put_contents($mediaRoot . '/' . $paired . '/a.jpg', str_repeat('a', 100));
    $insert->execute(['name' => 'paired.jpg', 'base' => $paired, 'now' => $now]);

    // A folder with no row.
    $orphan = '2026/04/bbbb0002';
    @mkdir($mediaRoot . '/' . $orphan, 0777, true);
    file_put_contents($mediaRoot . '/' . $orphan . '/b.jpg', str_repeat('b', 2048));

    // A row with no folder — the class media_delete() cannot remove.
    $ghost = '2026/04/cccc0003';
    $insert->execute(['name' => 'ghost.jpg', 'base' => $ghost, 'now' => $now]);
    $ghostId = (int) db()->lastInsertId();
    db()->prepare("
        INSERT INTO media_translations (media_id, locale, alt_text, description, created_at, updated_at)
        VALUES (?, 'sv', 'Spöke', '', ?, ?)
    ")->execute([$ghostId, $now, $now]);

    $scan     = media_orphans();
    $fileList = array_column($scan['files'], 'path');
    $rowList  = array_column($scan['rows'], 'base_path');

    assert_true(in_array($orphan, $fileList, true), 'a folder with no row is reported');
    assert_false(in_array($paired, $fileList, true), 'a paired folder is not');
    assert_true(in_array($ghost, $rowList, true), 'a row with no folder is reported');
    assert_false(in_array($paired, $rowList, true), 'a paired row is not');

    // The reported size is the folder's, not a guess.
    $sizes = array_column($scan['files'], 'bytes', 'path');
    assert_eq(2048, (int) ($sizes[$orphan] ?? 0), 'the folder size is measured');

    // A path still referenced by content is never deleted.
    seed_content([
        'slug'         => 'orphan-reference',
        'title'        => 'Orphan reference',
        'status'       => 'published',
        'published_at' => $now,
        'meta'         => ['description' => 'd'],
        'body'         => [['type' => 'quill-editor', 'props' => ['content' => '<img src="/media/' . $orphan . '/b.jpg">'], 'children' => []]],
    ]);

    assert_true(in_array($orphan, media_referenced_paths(), true), 'the path reference is seen');
    assert_eq(0, media_delete_orphans([$orphan]), 'a referenced folder is kept');
    assert_true(is_dir($mediaRoot . '/' . $orphan), 'and stays on disk');

    // Once nothing references it, the repair removes it.
    db()->exec("DELETE FROM content WHERE slug = 'orphan-reference'");
    assert_eq(1, media_delete_orphans([$orphan]), 'an unreferenced folder is removed');
    assert_false(is_dir($mediaRoot . '/' . $orphan), 'and is gone');

    // A folder a row owns is never touched, even if asked for.
    assert_eq(0, media_delete_orphans([$paired]), 'a folder with a row is refused');
    assert_true(is_dir($mediaRoot . '/' . $paired), 'and stays');

    // A row with no folder cannot be removed through the library...
    assert_eq('invalid_path', media_delete($ghostId), 'media_delete() refuses it');
    assert_eq(1, (int) db()->query("SELECT COUNT(*) FROM media WHERE id = {$ghostId}")->fetchColumn(), 'and leaves the row');

    // ...but the scan repair can.
    assert_eq(1, media_delete_missing_rows([$ghostId]), 'the repair removes the row');
    assert_eq(0, (int) db()->query("SELECT COUNT(*) FROM media WHERE id = {$ghostId}")->fetchColumn(), 'and it is gone');
    assert_eq(
        0,
        (int) db()->query("SELECT COUNT(*) FROM media_translations WHERE media_id = {$ghostId}")->fetchColumn(),
        'and its translations go with it'
    );
});

t('media usage and referenced paths include translations with their locale', function () {
    $oldLocales = get_setting('locales');
    $oldLocale  = current_locale();
    $imageBase  = '2026/03/trans001';
    $pathBase   = '2026/03/trans002';
    $imageId    = 0;
    $pathId     = 0;
    $pageId     = 0;
    $translationId = 0;

    set_setting('locales', [
        ['code' => 'en', 'label' => 'English'],
        ['code' => 'sv', 'label' => 'Svenska'],
    ]);
    locale_set_current('en');

    try {
        $imageId = seed_media(['base_path' => $imageBase]);
        $pathId  = seed_media(['base_path' => $pathBase]);
        $pageId  = seed_content([
            'slug'         => 'translation-media-usage',
            'title'        => 'Translated media usage',
            'status'       => 'published',
            'published_at' => time() - 10,
            'meta'         => [],
            'body'         => [],
        ]);

        $translationId = seed_content_translation($pageId, 'sv', [
            'title' => 'Översatt media',
            'slug'  => 'translation-media-usage-sv',
            'meta'  => ['thumbnail' => (string) $imageId],
            'body'  => [[
                'type'     => 'quill-editor',
                'props'    => ['content' => '<img src="/media/' . $pathBase . '/photo.jpg">'],
                'children' => [],
            ]],
        ]);

        $map   = media_usage_map();
        $label = 'Page “Translated media usage” (Svenska)';

        assert_eq([$label], $map[$imageId] ?? [], 'an image used only in a translation is not orphaned');
        assert_eq([$label], $map[$pathId] ?? [], 'and a path only in a translation is attributed to it');
        assert_true(in_array($pathBase, media_referenced_paths(), true), 'translation references survive orphan cleanup');
    } finally {
        if ($translationId > 0) {
            db()->prepare("DELETE FROM content_translations WHERE id = :id")->execute(['id' => $translationId]);
        }

        if ($pageId > 0) {
            db()->prepare("DELETE FROM content WHERE id = :id")->execute(['id' => $pageId]);
        }

        foreach ([$imageId, $pathId] as $id) {
            if ($id > 0) {
                db()->prepare("DELETE FROM media WHERE id = :id")->execute(['id' => $id]);
            }
        }

        if ($oldLocales === null) {
            db()->prepare("DELETE FROM settings WHERE `key` = 'locales'")->execute();
        } else {
            set_setting('locales', $oldLocales);
        }

        locale_set_current($oldLocale);
    }
});

t('only raster images are editable', function () {
    assert_true(media_is_editable_image(['mime_type' => 'image/jpeg']), 'a JPEG can be edited');
    assert_false(media_is_editable_image(['mime_type' => 'image/svg+xml']), 'SVG is not rasterized for editing');
    assert_false(media_is_editable_image(['mime_type' => 'application/pdf']), 'non-images are not edited');
});

t('image transforms round-trip and reject malformed input', function () {
    $defaults = media_transform_defaults();

    assert_eq(null, media_transform_encode($defaults), 'the default transform stores as null');

    $transform = [
        'rotate' => 90,
        'flip_h' => true,
        'flip_v' => false,
        'crop'   => ['x' => 0.1, 'y' => 0.2, 'width' => 0.5, 'height' => 0.4],
        'focal'  => ['x' => 0.25, 'y' => 0.75],
    ];
    $encoded = media_transform_encode($transform);

    assert_true(is_string($encoded), 'a non-default transform is stored');
    assert_eq($transform, media_transform_from_json($encoded));

    assert_eq(null, media_transform_from_json('not json'));
    assert_eq(null, media_transform_from_json('{"rotate":45}'));
    assert_eq(
        null,
        media_transform_from_json('{"crop":{"x":0.8,"y":0,"width":0.3,"height":1}}'),
        'a crop outside the image is refused'
    );

    $focalOnly = $defaults;
    $focalOnly['focal'] = ['x' => 0.2, 'y' => 0.2];
    assert_false(
        media_transform_pixels_differ($defaults, $focalOnly),
        'moving only the focal point does not need the variants rebuilt'
    );

    $rotated = $defaults;
    $rotated['rotate'] = 90;
    assert_true(media_transform_pixels_differ($defaults, $rotated), 'rotation changes the pixels');
});

t('media_regenerate_image() crops the ladder and removes stale files', function () {
    $base = '2026/12/edit' . bin2hex(random_bytes(4));
    $dir  = STORAGE_PATH . '/media/' . $base;

    try {
        @mkdir($dir . '/source', 0775, true);

        $source = $dir . '/source/photo.png';
        media_test_quadrant_png($source, 200, 100);
        $sourceHash = md5_file($source);

        file_put_contents($dir . '/photo-999.png', 'stale');

        $media = [
            'base_path'      => $base,
            'original_name'  => 'photo.png',
            'mime_type'      => 'image/png',
            'source_path'    => $base . '/source/photo.png',
            'formats_json'   => json_encode(['png' => [$base . '/photo-999.png']]),
            'transform_json' => media_transform_encode([
                'rotate' => 0,
                'flip_h' => false,
                'flip_v' => false,
                'crop'   => ['x' => 0.25, 'y' => 0.25, 'width' => 0.5, 'height' => 0.5],
                'focal'  => ['x' => 0.5, 'y' => 0.5],
            ]),
        ];

        $result = media_regenerate_image($media, media_test_settings());

        assert_eq(100, $result['width']);
        assert_eq(50, $result['height']);
        assert_eq(
            [$base . '/photo.png', $base . '/photo-40.png', $base . '/photo-80.png'],
            $result['formats']['png'] ?? []
        );
        assert_eq(['width' => 100, 'height' => 50], $result['sizes'][100] ?? null);
        assert_eq(['width' => 40, 'height' => 20], $result['sizes'][40] ?? null);
        assert_eq(['width' => 80, 'height' => 40], $result['sizes'][80] ?? null);
        assert_true(str_starts_with((string) $result['lqip'], 'data:image/jpeg;base64,'));

        assert_true(is_file(STORAGE_PATH . '/media/' . $base . '/photo.png'));
        assert_true(is_file(STORAGE_PATH . '/media/' . $base . '/photo-40.png'));
        assert_true(is_file(STORAGE_PATH . '/media/' . $base . '/photo-80.png'));
        assert_false(is_file(STORAGE_PATH . '/media/' . $base . '/photo-999.png'), 'the stale file is removed');
        assert_eq($sourceHash, md5_file($source), 'the source file is untouched');
        assert_eq($base . '/source/photo.png', $result['source_path']);
    } finally {
        if (is_dir($dir)) {
            delete_media_directory($dir);
        }
    }
});

t('media_regenerate_image() applies rotation and flip orientation', function () {
    $cases = [
        'rot90' => [90, false, false, 20, 40, ['B', 'R', 'Y', 'G']],
        'rot180' => [180, false, false, 40, 20, ['Y', 'B', 'G', 'R']],
        'rot270' => [270, false, false, 20, 40, ['G', 'Y', 'R', 'B']],
        'flip-horizontal' => [0, true, false, 40, 20, ['G', 'R', 'Y', 'B']],
        'flip-vertical' => [0, false, true, 40, 20, ['B', 'Y', 'R', 'G']],
    ];

    foreach ($cases as $name => [$rotate, $flipH, $flipV, $expectWidth, $expectHeight, $colours]) {
        $base = '2026/12/' . preg_replace('/[^a-z0-9]/', '', $name) . bin2hex(random_bytes(3));
        $dir  = STORAGE_PATH . '/media/' . $base;

        try {
            @mkdir($dir . '/source', 0775, true);

            $source = $dir . '/source/quad.png';
            media_test_quadrant_png($source, 40, 20);

            $media = [
                'base_path'      => $base,
                'original_name'  => 'quad.png',
                'mime_type'      => 'image/png',
                'source_path'    => $base . '/source/quad.png',
                'formats_json'   => '{}',
                'transform_json' => media_transform_encode([
                    'rotate' => $rotate,
                    'flip_h' => $flipH,
                    'flip_v' => $flipV,
                    'crop'   => ['x' => 0, 'y' => 0, 'width' => 1, 'height' => 1],
                    'focal'  => ['x' => 0.5, 'y' => 0.5],
                ]),
            ];

            $result = media_regenerate_image($media, media_test_settings());
            $path   = STORAGE_PATH . '/media/' . $result['formats']['png'][0];

            assert_eq($expectWidth, $result['width'], "{$name} width");
            assert_eq($expectHeight, $result['height'], "{$name} height");
            assert_eq(
                $colours,
                [
                    media_test_colour_at($path, 0.25, 0.25),
                    media_test_colour_at($path, 0.75, 0.25),
                    media_test_colour_at($path, 0.25, 0.75),
                    media_test_colour_at($path, 0.75, 0.75),
                ],
                "{$name} orientation"
            );
        } finally {
            if (is_dir($dir)) {
                delete_media_directory($dir);
            }
        }
    }
});

t('media_ensure_source() copies the largest existing file for a legacy row', function () {
    $base = '2026/12/legacy' . bin2hex(random_bytes(4));
    $dir  = STORAGE_PATH . '/media/' . $base;

    try {
        @mkdir($dir, 0775, true);

        $largest = $dir . '/photo-640.png';
        media_test_quadrant_png($largest, 80, 40);
        $largestHash = md5_file($largest);

        $media = [
            'base_path'      => $base,
            'original_name'  => 'photo.png',
            'mime_type'      => 'image/png',
            'width'          => 80,
            'height'         => 40,
            'formats_json'   => json_encode(['png' => [$base . '/photo-640.png']]),
            'source_path'    => null,
            'transform_json' => null,
        ];

        $source = media_ensure_source($media);

        assert_true(is_array($source), 'a source is created');
        assert_eq($base . '/source/photo.png', $source['relative']);
        assert_true(is_file($source['absolute']));
        assert_eq($largestHash, md5_file($source['absolute']), 'the largest file is the source');

        $media['source_path']    = $source['relative'];
        $media['transform_json'] = media_transform_encode([
            'rotate' => 0,
            'flip_h' => false,
            'flip_v' => false,
            'crop'   => ['x' => 0, 'y' => 0, 'width' => 0.5, 'height' => 0.5],
            'focal'  => ['x' => 0.5, 'y' => 0.5],
        ]);

        $result = media_regenerate_image($media, media_test_settings());

        assert_eq(40, $result['width']);
        assert_eq(20, $result['height']);
        assert_true(is_file($source['absolute']), 'the source survives the rebuild');
    } finally {
        if (is_dir($dir)) {
            delete_media_directory($dir);
        }
    }
});

exit(test_summary());
