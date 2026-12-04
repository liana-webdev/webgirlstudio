<?php
declare(strict_types=1);

if (!defined('WGS_PREVIEW_APP')) {
    http_response_code(404);
    exit;
}

// Only the pre-approved configuration and database bytes can initialize this store.
function preview_provision(string $method, bool $local): never
{
    $root = realpath($_SERVER['DOCUMENT_ROOT'] ?? '');
    $pin = trim((string) @file_get_contents(__DIR__ . '/install.pin'));
    if (!$root || __DIR__ !== $root . '/preview' || dirname($root) === $root ||
        getenv('WGS_PREVIEW_PRIVATE') || !preg_match('/\A[a-f0-9]{64}\z/', $pin) ||
        (!$local && ($_SERVER['HTTP_HOST'] ?? '') !== 'webgirl.studio')) {
        http_response_code(404);
        exit;
    }

    $parent = dirname($root);
    $target = $parent . '/wgs-preview-private';
    if (file_exists($target) || is_link($target)) {
        http_response_code(409);
        exit;
    }
    if ($method === 'GET') {
        header('Content-Type: text/plain');
        echo $pin;
        exit;
    }

    $proof = $_SERVER['HTTP_X_WGS_INSTALL'] ?? '';
    if ($method !== 'POST' || !preg_match('/\A[a-f0-9]{64}\z/', $proof) ||
        !hash_equals($pin, hash('sha256', $proof))) {
        http_response_code(403);
        exit;
    }
    $limit = 2 * 1024 * 1024;
    $body = file_get_contents('php://input', false, null, 0, $limit + 1);
    if ($body === false || strlen($body) > $limit || !hash_equals($proof, hash('sha256', $body))) {
        http_response_code(422);
        exit;
    }

    $files = json_decode($body, true, 4, JSON_THROW_ON_ERROR);
    umask(0077);
    $stage = $parent . '/.wgs-install-' . bin2hex(random_bytes(16));
    if (!mkdir($stage, 0700)) {
        throw new RuntimeException('Could not stage private install.');
    }
    try {
        foreach (['config.json', 'preview.sqlite3'] as $name) {
            $bytes = base64_decode($files[$name], true);
            if ($bytes === false || file_put_contents($stage . '/' . $name, $bytes) !== strlen($bytes)) {
                throw new RuntimeException('Private install incomplete.');
            }
        }
        $config = preview_config($stage, $local);
        if ($config['host'] !== ($_SERVER['HTTP_HOST'] ?? '') || $config['path'] !== '/preview/') {
            throw new RuntimeException('Incorrect install destination.');
        }
        (new PreviewStore($stage))->close();
        clearstatcache();
        // rename publishes a complete directory and cannot replace a populated store.
        if (file_exists($target) || is_link($target) || !rename($stage, $target)) {
            http_response_code(409);
        } else {
            http_response_code(201);
        }
    } finally {
        if (is_dir($stage)) {
            foreach (scandir($stage) as $name) {
                if ($name !== '.' && $name !== '..') {
                    unlink($stage . '/' . $name);
                }
            }
            rmdir($stage);
        }
    }
    exit;
}
