<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
define('WGS_PREVIEW_APP', true);
require __DIR__ . '/lib.php';
require __DIR__ . '/store.php';
require __DIR__ . '/content.php';
require __DIR__ . '/integrations.php';
require __DIR__ . '/maintenance.php';

umask(0077);
try {
    if (!class_exists(SQLite3::class)) {
        throw new RuntimeException('Enable the PHP SQLite3 extension.');
    }
    $command = $argv[1] ?? '';
    if ($argc === 3 && !in_array($command, ['migrate', 'upgrade', 'register', 'import', 'backup', 'restore', 'maintain'], true)) {
        $directory = preview_private_directory($command);
        preview_install($directory, $argv[2]);
        exit;
    }
    $directory = preview_private_directory($argv[2] ?? '');
    $local = getenv('WGS_PREVIEW_LOCAL') === '1';
    switch ($command) {
        case 'migrate':
            preview_migrate($directory, $local);
            break;
        case 'upgrade':
            if (!is_file($directory . '/preview.sqlite3')) {
                throw new RuntimeException('No preview database found. Use setup or migrate.');
            }
            (new PreviewStore($directory, true))->close();
            echo "Preview database is at the current schema.\n";
            break;
        case 'register':
            $store = new PreviewStore($directory);
            $store->transaction(fn () => preview_register_template($store, $argv[3] ?? '', $argv[4] ?? '', $argv[5] ?? '', $argv[6] ?? null));
            echo "Template registered. Existing campaigns retain their content version.\n";
            break;
        case 'import':
            $result = preview_import_csv(new PreviewStore($directory), preview_config($directory, $local), $argv[3] ?? '');
            echo $result['created'], ' draft campaigns created. ', $result['existing'], " existing records preserved.\n";
            break;
        case 'backup':
        case 'maintain':
            if ($argc !== 4) {
                throw new InvalidArgumentException('Supply a private backup directory.');
            }
            preview_backup($directory, preview_private_directory($argv[3]), $command === 'maintain');
            break;
        case 'restore':
            if ($argc < 4 || $argc > 5 || ($argc === 5 && $argv[4] !== '--preserve-links')) {
                throw new InvalidArgumentException('Supply a new empty destination and a backup snapshot directory.');
            }
            preview_restore($directory, preview_private_directory($argv[3]), $argc === 5);
            break;
        default:
            throw new InvalidArgumentException('Usage: php preview/setup.php PRIVATE_DIRECTORY HTTPS_PREVIEW_URL, or see the engine guide for subcommands.');
    }
} catch (Throwable $error) {
    fwrite(STDERR, preg_replace('/[\r\n]+/', ' ', $error->getMessage()) . "\n");
    exit(1);
}
