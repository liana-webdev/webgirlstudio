<?php
declare(strict_types=1);

if (!defined('WGS_PREVIEW_APP') || PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

function preview_private_directory(string $path): string
{
    $directory = $path === '' ? false : realpath($path);
    $public = rtrim(dirname(__DIR__), '/');
    if ($directory === false || !is_dir($directory) || !is_writable($directory) ||
        $directory === $public || str_starts_with($directory, $public . '/') ||
        in_array('public_html', explode('/', $directory), true)) {
        throw new InvalidArgumentException('Supply a writable private directory outside the web root.');
    }
    return $directory;
}

function preview_with_lock(string $file, callable $callback): mixed
{
    $lock = fopen($file, 'c');
    if ($lock === false) {
        throw new RuntimeException('Could not open the maintenance lock.');
    }
    try {
        if (!flock($lock, LOCK_EX)) {
            throw new RuntimeException('Could not acquire the maintenance lock.');
        }
        return $callback();
    } finally {
        fclose($lock);
    }
}

function preview_install(string $private, string $url): void
{
    if (!chmod($private, 0700)) {
        throw new RuntimeException('Could not restrict the private directory.');
    }
    preview_with_lock($private . '/maintenance.lock', function () use ($private, $url): void {
        if (is_file($private . '/config.json') || is_file($private . '/state.json') ||
            is_file($private . '/preview.sqlite3')) {
            throw new RuntimeException('An installation already exists. Use the migration command for a JSON installation.');
        }
        $password = bin2hex(random_bytes(20));
        $url = rtrim($url, '/') . '/';
        $config = [
            'base_url' => $url,
            'link_key' => bin2hex(random_bytes(32)),
            'send_key' => bin2hex(random_bytes(32)),
            'password_hash' => password_hash($password, PASSWORD_DEFAULT),
        ];
        $count = preview_initialize_database($private, $config, null);
        echo 'Admin: ', $url, "?admin=1\n";
        echo 'Password: ', $password, "\n";
        echo $count, " draft campaigns created.\n";
    });
}

function preview_migrate(string $private, bool $local): void
{
    preview_with_lock($private . '/maintenance.lock', function () use ($private, $local): void {
        preview_config($private, $local);
        if (is_file($private . '/preview.sqlite3')) {
            $store = new PreviewStore($private, true);
            $store->close();
            echo "Preview database already initialized.\n";
            return;
        }
        $config = preview_json_file($private . '/config.json');
        $config['send_key'] ??= bin2hex(random_bytes(32));
        $count = preview_with_lock($private . '/state.lock', function () use ($private, $config): int {
            $legacy = preview_json_file($private . '/state.json');
            if (!is_array($legacy['campaigns'] ?? null)) {
                throw new RuntimeException('Invalid legacy campaign registry.');
            }
            return preview_initialize_database($private, $config, $legacy['campaigns']);
        });
        echo $count, " legacy campaigns migrated. The JSON registry remains available for rollback.\n";
    });
}

function preview_initialize_database(string $private, array $config, ?array $legacy): int
{
    $stage = preview_stage($private);
    $configPath = $private . '/config.json';
    $fresh = $legacy === null;
    try {
        preview_write_json($stage . '/config.json', $config);
        preview_config($stage, getenv('WGS_PREVIEW_LOCAL') === '1');
        $store = new PreviewStore($stage, true);
        try {
            $catalog = preview_catalog($private);
            if ($catalog === [] && $fresh) {
                throw new RuntimeException('The private catalog must contain a concept.');
            }
            $count = $store->transaction(function () use ($store, $private, $catalog, $legacy): int {
                $templates = [];
                foreach ($catalog as $slug => $name) {
                    $templates[$slug] = preview_register_template($store, $slug, $name, $private . '/concepts/' . $slug . '.html');
                }
                if ($legacy === null) {
                    foreach ($catalog as $slug => $name) {
                        $store->addCampaign('catalog:' . $slug, $name, null, $slug, 'initial', time());
                    }
                    return count($catalog);
                }
                foreach ($legacy as $id => $record) {
                    preview_migrate_campaign($store, $id, $record, $templates);
                }
                return count($legacy);
            });
        } finally {
            $store->close();
        }
        preview_write_json($configPath, $config);
        if (!rename($stage . '/preview.sqlite3', $private . '/preview.sqlite3')) {
            if ($fresh) {
                unlink($configPath);
            }
            throw new RuntimeException('Could not publish the preview database.');
        }
        return $count;
    } finally {
        preview_remove_snapshot($stage);
    }
}

function preview_migrate_campaign(PreviewStore $store, string|int $id, mixed $record, array $templates): void
{
    if (!is_string($id) || !preg_match('/\A[a-f0-9]{32}\z/', $id) || !is_array($record) ||
        !is_string($record['slug'] ?? null) || !isset($templates[$record['slug']]) ||
        !is_string($record['label'] ?? null) || !is_array($record['counts'] ?? null)) {
        throw new RuntimeException('A legacy campaign has no matching concept or is malformed.');
    }
    $data = ['id' => $id, 'label' => $record['label'], 'content' => $templates[$record['slug']]];
    foreach (['activated_at', 'expires_at', 'revoked_at'] as $field) {
        if (!array_key_exists($field, $record) || ($record[$field] !== null && !is_int($record[$field]))) {
            throw new RuntimeException('A legacy timestamp is malformed.');
        }
        $data[$field] = $record[$field];
    }
    foreach (WGS_PREVIEW_EVENTS as $event) {
        if (!is_int($record['counts'][$event] ?? null) || $record['counts'][$event] < 0) {
            throw new RuntimeException('A legacy campaign count is malformed.');
        }
        $data[$event] = $record['counts'][$event];
    }
    $key = 'legacy:' . $id;
    $store->write('INSERT INTO prospects (crm_key, name, engagement_id) VALUES (:key, :label, lower(hex(randomblob(16))))', ['key' => $key, 'label' => $record['label']]);
    $data['prospect'] = $store->rows('SELECT id FROM prospects WHERE crm_key = :key', ['key' => $key])[0]['id'];
    $data['created'] = $record['activated_at'] ?? 0;
    $store->write(
        "INSERT INTO campaigns (id, prospect_id, campaign_key, content_id, label, created_at, activated_at,
         expires_at, revoked_at, visit, details, contact, selector, source)
         VALUES (:id, :prospect, 'initial', :content, :label, :created, :activated_at, :expires_at,
         :revoked_at, :visit, :details, :contact, :selector, :source)", $data
    );
}

const WGS_PREVIEW_SNAPSHOT_FILES = ['config.json', 'preview.sqlite3', 'sent-mail.json'];

function preview_stage(string $parent): string
{
    $path = $parent . '/.preview-' . bin2hex(random_bytes(8));
    if (!mkdir($path, 0700)) {
        throw new RuntimeException('Could not create a private staging directory.');
    }
    return $path;
}

function preview_remove_snapshot(string $path): void
{
    foreach (['manifest.json', ...WGS_PREVIEW_SNAPSHOT_FILES] as $file) {
        if (is_file($path . '/' . $file)) {
            unlink($path . '/' . $file);
        }
    }
    if (is_dir($path) && !rmdir($path)) {
        throw new RuntimeException('Could not remove the private staging directory.');
    }
}

function preview_backup(string $private, string $destination, bool $daily): void
{
    if ($private === $destination || !chmod($destination, 0700)) {
        throw new InvalidArgumentException('Use a separate restricted directory for backups.');
    }
    preview_with_lock($destination . '/backup.lock', function () use ($private, $destination, $daily): void {
        $store = new PreviewStore($private, allowSnapshotOfPrevious: !$daily);
        if ($daily) {
            $store->maintain();
        }
        if ($daily && glob($destination . '/preview-' . gmdate('Ymd') . 'T*Z-*')) {
            echo "Daily preview snapshot already exists.\n";
            return;
        }
        $stage = preview_stage($destination);
        try {
            $store->snapshot($stage . '/preview.sqlite3');
            foreach (['config.json', 'sent-mail.json'] as $file) {
                if ($file !== 'config.json' && !is_file($private . '/' . $file)) {
                    continue;
                }
                if (!copy($private . '/' . $file, $stage . '/' . $file)) {
                    throw new RuntimeException('Could not snapshot preview configuration.');
                }
            }
            $files = [];
            foreach (WGS_PREVIEW_SNAPSHOT_FILES as $file) {
                if (is_file($stage . '/' . $file)) {
                    $files[$file] = hash_file('sha256', $stage . '/' . $file);
                }
            }
            preview_write_json($stage . '/manifest.json', ['schema' => 1, 'created_at' => time(), 'files' => $files]);
            $name = 'preview-' . gmdate('Ymd\THis\Z') . '-' . bin2hex(random_bytes(4));
            if (!rename($stage, $destination . '/' . $name)) {
                throw new RuntimeException('Could not publish the verified preview snapshot.');
            }
            echo 'Backup created: ', $name, "\n";
            if ($daily) {
                $folders = glob($destination . '/preview-*', GLOB_ONLYDIR) ?: [];
                rsort($folders, SORT_STRING);
                foreach (array_slice($folders, 14) as $path) {
                    if (!is_link($path) && preg_match('/\Apreview-[0-9]{8}T[0-9]{6}Z-[0-9a-f]{8}\z/', basename($path)) &&
                        is_file($path . '/manifest.json')) {
                        preview_remove_snapshot($path);
                    }
                }
            }
        } finally {
            if (is_dir($stage)) {
                preview_remove_snapshot($stage);
            }
        }
    });
}

function preview_restore(string $destination, string $backup, bool $preserveLinks): void
{
    if (count(scandir($destination)) !== 2 || !chmod($destination, 0700)) {
        throw new InvalidArgumentException('Restore requires a new, empty, restricted directory.');
    }
    $manifest = preview_json_file($backup . '/manifest.json');
    $files = $manifest['files'] ?? [];
    if (($manifest['schema'] ?? null) !== 1 || !isset($files['config.json'], $files['preview.sqlite3']) ||
        array_diff(array_keys($files), WGS_PREVIEW_SNAPSHOT_FILES) !== []) {
        throw new RuntimeException('Unsupported or incomplete backup manifest.');
    }
    $stage = preview_stage($destination);
    try {
        foreach ($files as $file => $digest) {
            $path = $stage . '/' . $file;
            if (!copy($backup . '/' . $file, $path) || !hash_equals($digest, hash_file('sha256', $path))) {
                throw new RuntimeException('A backup file failed its checksum.');
            }
        }
        $check = new SQLite3($stage . '/preview.sqlite3', SQLITE3_OPEN_READONLY);
        $valid = $check->querySingle('PRAGMA integrity_check') === 'ok';
        $check->close();
        if (!$valid) {
            throw new RuntimeException('The restored database failed its integrity check.');
        }
        preview_config($stage, getenv('WGS_PREVIEW_LOCAL') === '1');
        $store = new PreviewStore($stage, true);
        if (!$preserveLinks) {
            // A snapshot may predate a revocation. Require deliberate review before granting any restored access.
            $store->write('UPDATE campaigns SET revoked_at = :now, generation = generation + 1
                WHERE revoked_at IS NULL AND archived_at IS NULL AND activated_at IS NOT NULL', ['now' => time()]);
            $raw = preview_json_file($stage . '/config.json');
            $raw['link_key'] = bin2hex(random_bytes(32));
            preview_write_json($stage . '/config.json', $raw);
        }
        $store->close();
        foreach (array_keys($files) as $file) {
            if (!rename($stage . '/' . $file, $destination . '/' . $file)) {
                throw new RuntimeException('Could not publish restored files. Use a fresh directory to retry.');
            }
        }
        echo $preserveLinks ? "Snapshot restored with its original links.\n" : "Snapshot restored with public access closed.\n";
    } finally {
        preview_remove_snapshot($stage);
    }
}
