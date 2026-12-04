<?php
declare(strict_types=1);

if (!defined('WGS_PREVIEW_APP')) {
    http_response_code(404);
    exit;
}

const WGS_ENGAGEMENT_GRANT_TTL = 86400;
const WGS_PREVIEW_WINDOW = 72 * 60 * 60;
const WGS_PREVIEW_EVENTS = ['visit', 'details', 'contact', 'selector', 'source'];

function preview_escape(string|int $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function preview_json_file(string $path): array
{
    $contents = @file_get_contents($path);
    $data = $contents === false ? null : json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($data)) {
        throw new RuntimeException('Preview data is missing or invalid.');
    }
    return $data;
}

function preview_write_json(string $path, array $data): void
{
    $contents = json_encode($data, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
    $temp = tempnam(dirname($path), '.preview-');
    if ($temp === false) {
        throw new RuntimeException('Could not create preview state file.');
    }
    try {
        if (!chmod($temp, 0600) || file_put_contents($temp, $contents) !== strlen($contents) || !rename($temp, $path)) {
            throw new RuntimeException('Could not write preview state.');
        }
    } finally {
        if (is_file($temp)) {
            unlink($temp);
        }
    }
}

function preview_catalog(string $private): array
{
    $catalog = [];
    foreach (preview_json_file($private . '/prospects.json') as $item) {
        $slug = $item['slug'] ?? '';
        $name = $item['name'] ?? '';
        if (!is_string($slug) || !preg_match('/\A[a-z][a-z0-9-]{0,63}\z/', $slug) ||
            !is_string($name) || trim($name) === '' || isset($catalog[$slug])) {
            throw new RuntimeException('Invalid preview catalog entry.');
        }
        $catalog[$slug] = $name;
    }
    return $catalog;
}

function preview_state(array $campaign, int $now): string
{
    if (($campaign['archived_at'] ?? null) !== null) {
        return 'Archived';
    }
    if ($campaign['revoked_at'] !== null) {
        return 'Revoked';
    }
    if ($campaign['activated_at'] === null) {
        return 'Draft';
    }
    return $now < $campaign['expires_at'] ? 'Active' : 'Expired';
}

function preview_token(string $id, string $secret, int $generation = 0): string
{
    $subject = $generation === 0 ? $id : $id . ':' . $generation;
    return hash_hmac('sha256', 'wgs-preview-v1:' . $subject, $secret);
}

function preview_share_url(array $campaign, array $config): string
{
    $id = $campaign['id'];
    return $config['base_url'] . '?open=1#access=' . $id . '.' .
        preview_token($id, $config['link_key'], $campaign['generation']);
}

function preview_status(?array $campaign, int $now): int
{
    return match ($campaign === null ? '' : preview_state($campaign, $now)) {
        'Active' => 200,
        'Expired' => 410,
        default => 404,
    };
}

function preview_time(int $timestamp): string
{
    return (new DateTimeImmutable('@' . $timestamp))
        ->setTimezone(new DateTimeZone('Australia/Sydney'))
        ->format('j M Y, g:i a T');
}

function preview_config(string $private, bool $local): array
{
    $config = preview_json_file($private . '/config.json');
    $url = $config['base_url'] ?? '';
    $parts = is_string($url) ? parse_url($url) : false;
    if (!is_array($parts) || !isset($parts['host'], $parts['path']) ||
        !preg_match('~\A/(?:[a-zA-Z0-9_-]+/)+\z~', $parts['path']) ||
        isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment']) ||
        !filter_var($url, FILTER_VALIDATE_URL) ||
        ($parts['scheme'] !== 'https' && !($local && $parts['scheme'] === 'http' &&
            in_array($parts['host'], ['127.0.0.1', 'localhost'], true))) ||
        !is_string($config['link_key'] ?? null) || !preg_match('/\A[a-f0-9]{64}\z/', $config['link_key']) ||
        (array_key_exists('send_key', $config) &&
            (!is_string($config['send_key']) || !preg_match('/\A[a-f0-9]{64}\z/', $config['send_key']))) ||
        empty(password_get_info($config['password_hash'] ?? '')['algo'])) {
        throw new RuntimeException('Invalid private preview configuration.');
    }
    $config['path'] = $parts['path'];
    $config['host'] = $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
    $config['origin'] = $parts['scheme'] . '://' . $config['host'];
    return $config;
}
