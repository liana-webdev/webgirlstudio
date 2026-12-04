<?php
declare(strict_types=1);

if (!defined('WGS_PREVIEW_APP')) {
    http_response_code(404);
    exit;
}
const WGS_PREVIEW_ASSET_PATTERN = '/\{\{asset:([a-zA-Z0-9][a-zA-Z0-9_.-]{0,127})\}\}/';

function preview_register_template(PreviewStore $store, string $slug, string $name, string $file, ?string $images = null): string
{
    if (!preg_match('/\A[a-z][a-z0-9-]{0,63}\z/', $slug) || trim($name) === '' || strlen($name) > 140) {
        throw new InvalidArgumentException('Provide a valid template slug and name.');
    }
    $html = @file_get_contents($file, false, null, 0, 2_000_001);
    if ($html === false || strlen($html) > 2_000_000 || substr_count($html, '<!--EXPIRY-->') !== 1 ||
        stripos($html, '</body>') === false) {
        throw new InvalidArgumentException('Provide an HTML template with one expiry marker and closing body tag.');
    }
    preg_match_all(WGS_PREVIEW_ASSET_PATTERN, $html, $matches);
    $assetNames = array_unique($matches[1]);
    sort($assetNames);
    $files = [];
    foreach ($assetNames as $asset) {
        $root = $images === null ? false : realpath($images);
        $path = $root === false ? false : realpath($root . '/' . $asset);
        if ($path === false || dirname($path) !== $root || !is_file($path)) {
            throw new InvalidArgumentException('A referenced image is missing from the supplied asset directory.');
        }
        [$mime, $body] = preview_optimize_image($path);
        $digest = hash('sha256', $body);
        $store->write('INSERT OR IGNORE INTO assets (digest, mime, body) VALUES (:digest, :mime, :body)',
            ['digest' => $digest, 'mime' => $mime, 'body' => [$body]]);
        $files[$asset] = $digest;
    }
    $id = hash('sha256', $html . "\0" . json_encode($files, JSON_THROW_ON_ERROR));
    $body = gzencode($html, 6);
    if ($body === false) {
        throw new RuntimeException('Could not compress the preview template.');
    }
    $store->write('INSERT OR IGNORE INTO contents (id, html) VALUES (:id, :html)', ['id' => $id, 'html' => [$body]]);
    foreach ($files as $asset => $digest) {
        $store->write(
            'INSERT OR IGNORE INTO content_assets (content_id, name, digest) VALUES (:id, :name, :digest)',
            ['id' => $id, 'name' => $asset, 'digest' => $digest]
        );
    }
    $store->write(
        'INSERT INTO templates (slug, name, content_id) VALUES (:slug, :name, :content)
         ON CONFLICT(slug) DO UPDATE SET name = excluded.name, content_id = excluded.content_id',
        ['slug' => $slug, 'name' => $name, 'content' => $id]
    );
    return $id;
}

function preview_optimize_image(string $path): array
{
    $original = file_get_contents($path, false, null, 0, 12_000_001);
    $size = $original === false ? false : @getimagesizefromstring($original);
    if ($size === false || strlen($original) > 12_000_000 ||
        !in_array($size['mime'], ['image/jpeg', 'image/png', 'image/webp', 'image/gif', 'image/avif'], true) ||
        $size[0] * $size[1] > 16_000_000) {
        throw new InvalidArgumentException('Provide a supported image up to 12 MB and 16 megapixels.');
    }
    $mime = $size['mime'];
    if (!function_exists('imagewebp') || !in_array($mime, ['image/jpeg', 'image/png'], true) ||
        ($mime === 'image/png' && str_contains($original, 'acTL'))) {
        return [$mime, $original];
    }
    // GD drops orientation metadata. Keep JPEGs with EXIF intact when orientation is unknown or nonstandard.
    if ($mime === 'image/jpeg' && str_contains($original, "Exif\x00\x00")) {
        $orientation = function_exists('exif_read_data') ? (@exif_read_data($path)['Orientation'] ?? null) : null;
        if ($orientation !== 1) {
            return [$mime, $original];
        }
    }
    $image = @imagecreatefromstring($original);
    if ($image === false) {
        return [$mime, $original];
    }
    if (!imageistruecolor($image)) {
        imagepalettetotruecolor($image);
    }
    imagesavealpha($image, true);
    ob_start();
    try {
        $written = imagewebp($image, null, $mime === 'image/png' ? IMG_WEBP_LOSSLESS : 85);
    } finally {
        $compressed = ob_get_clean();
    }
    return $written && is_string($compressed) && strlen($compressed) < strlen($original) &&
        @getimagesizefromstring($compressed) !== false ? ['image/webp', $compressed] : [$mime, $original];
}

function preview_content_html(PreviewStore $store, string $id): string
{
    $row = $store->rows('SELECT html FROM contents WHERE id = :id', ['id' => $id])[0] ?? null;
    $html = $row === null ? false : gzdecode($row['html']);
    if ($html === false) {
        throw new RuntimeException('Preview content is missing or invalid.');
    }
    return $html;
}

function preview_serve_asset(PreviewStore $store, array $campaign, mixed $name, string $method, string $nonce): never
{
    if (!is_string($name) || !preg_match('/\A[a-zA-Z0-9][a-zA-Z0-9_.-]{0,127}\z/', $name)) {
        preview_message(404, $nonce);
    }
    $row = $store->rows(
        'SELECT a.mime, a.body FROM content_assets ca JOIN assets a ON a.digest = ca.digest
         WHERE ca.content_id = :id AND ca.name = :name',
        ['id' => $campaign['content_id'], 'name' => $name]
    )[0] ?? null;
    if ($row === null) {
        preview_message(404, $nonce);
    }
    header('Content-Type: ' . $row['mime']);
    if ($method !== 'HEAD') {
        echo $row['body'];
    }
    exit;
}
