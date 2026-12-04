<?php
declare(strict_types=1);

if (!defined('WGS_PREVIEW_APP')) {
    http_response_code(404);
    exit;
}

function preview_recipient_hash(string $email, string $key): string
{
    return hash_hmac('sha256', 'recipient:' . strtolower(trim($email)), $key);
}

function preview_ingest_receipt(PreviewStore $store, array $config, string $method): never
{
    if ($method !== 'POST') {
        http_response_code(405);
        header('Allow: POST');
        exit;
    }
    $key = $config['send_key'] ?? null;
    $timestamp = $_SERVER['HTTP_X_WGS_TIMESTAMP'] ?? '';
    $signature = $_SERVER['HTTP_X_WGS_SIGNATURE'] ?? '';
    $now = time();
    $body = file_get_contents('php://input', false, null, 0, 8193);
    if (!is_string($key) || !preg_match('/\A[a-f0-9]{64}\z/', $key) ||
        !preg_match('/\A[0-9]{1,11}\z/', $timestamp) || abs($now - (int) $timestamp) > 300 ||
        $body === false || strlen($body) > 8192 ||
        !hash_equals(hash_hmac('sha256', $timestamp . '.' . $body, $key), $signature)) {
        http_response_code(403);
        exit;
    }
    $event = json_decode($body, true);
    if (!is_array($event) ||
        !preg_match('/\A[a-z][a-z0-9_-]{0,39}\z/', preview_string($event['source'] ?? null)) ||
        !preg_match('/\A[a-zA-Z0-9_.:-]{1,128}\z/', preview_string($event['event_id'] ?? null)) ||
        !preg_match('/\A[a-f0-9]{32}\z/', preview_string($event['campaign_id'] ?? null)) ||
        !in_array($event['result'] ?? null, ['sent', 'failed'], true) ||
        !preg_match('/\A[a-f0-9]{64}\z/', preview_string($event['proof'] ?? null)) ||
        !is_int($event['occurred_at'] ?? null) || $event['occurred_at'] < 1 || $event['occurred_at'] > $now ||
        !is_string($event['recipient_hash'] ?? null) ||
        !preg_match('/\A(?:[a-f0-9]{64})?\z/', $event['recipient_hash'])) {
        http_response_code(422);
        exit;
    }
    http_response_code($store->sendReceipt($event, $config['link_key']));
    exit;
}

function preview_string(mixed $value): string
{
    return is_string($value) ? $value : '';
}

function preview_import_csv(PreviewStore $store, array $config, string $file): array
{
    $stream = fopen($file, 'rb');
    if ($stream === false) {
        throw new InvalidArgumentException('Upload a readable CSV file.');
    }
    try {
        $header = fgetcsv($stream, 0, ',', '"', '');
        $header = $header === false ? [] : array_map(
            static fn ($field): string => strtolower(trim(ltrim((string) $field, "\xEF\xBB\xBF"))), $header);
        if (count($header) !== count(array_unique($header)) ||
            array_diff(['lead id', 'business', 'concept', 'campaign'], $header) !== []) {
            throw new InvalidArgumentException('CSV headers must include Lead ID, Business, Concept and Campaign.');
        }
        return $store->transaction(function () use ($store, $config, $stream, $header): array {
            $rows = 0;
            $created = 0;
            $line = 1;
            while (($fields = fgetcsv($stream, 0, ',', '"', '')) !== false) {
                $line++;
                if ($fields === [null]) {
                    continue;
                }
                if (++$rows > 5000 || count($fields) !== count($header)) {
                    throw new InvalidArgumentException("CSV record $line has an unexpected field count or exceeds the batch limit.");
                }
                $data = array_map(static fn ($field): string => trim((string) $field), array_combine($header, $fields));
                try {
                    $created += preview_create($store, $config, $data['lead id'], $data['business'], $data['email'] ?? '',
                        $data['concept'], $data['campaign'], $data['preview id'] ?? '');
                } catch (InvalidArgumentException $error) {
                    throw new InvalidArgumentException("CSV record $line. " . $error->getMessage());
                }
            }
            if ($rows === 0) {
                throw new InvalidArgumentException('The CSV contains no campaign records.');
            }
            return ['created' => $created, 'existing' => $rows - $created];
        });
    } finally {
        fclose($stream);
    }
}

function preview_create(PreviewStore $store, array $config, string $leadId, string $name, string $email,
    string $slug, string $campaign, string $legacyId = ''): bool
{
    $leadId = strtolower(trim($leadId));
    $campaign = strtolower(trim($campaign));
    if (!preg_match('/\A[a-z0-9][a-z0-9_-]{0,63}\z/', $leadId) ||
        !preg_match('/\A[a-z0-9][a-z0-9_-]{0,63}\z/', $campaign) || $name === '' || strlen($name) > 140 ||
        !preg_match('//u', $name) || ($legacyId !== '' && !preg_match('/\A[a-f0-9]{32}\z/', $legacyId))) {
        throw new InvalidArgumentException('Provide a Lead ID, business name and campaign key.');
    }
    if ($email !== '' && (!filter_var($email, FILTER_VALIDATE_EMAIL) || !isset($config['send_key']))) {
        throw new InvalidArgumentException('Supply a valid email and configure the send integration first.');
    }
    return $store->addCampaign($leadId, $name, $email === '' ? null : preview_recipient_hash($email, $config['send_key']),
        $slug, $campaign, time(), $legacyId === '' ? null : $legacyId);
}
