<?php
declare(strict_types=1);

define('WGS_PREVIEW_APP', true);
require __DIR__ . '/lib.php';
require __DIR__ . '/store.php';
require __DIR__ . '/content.php';
require __DIR__ . '/integrations.php';
require __DIR__ . '/engagement.php';
require __DIR__ . '/views.php';

ini_set('display_errors', '0');
header('Cache-Control: private, no-store, max-age=0');
header('X-Robots-Tag: noindex, nofollow, noarchive, nosnippet');
header('Referrer-Policy: no-referrer');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Content-Type: text/html; charset=UTF-8');
$nonce = base64_encode(random_bytes(18));
header("Content-Security-Policy: default-src 'none'; style-src 'self' 'unsafe-inline'; script-src 'nonce-$nonce'; img-src 'self' data:; connect-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");

$method = $_SERVER['REQUEST_METHOD'];
if (!in_array($method, ['GET', 'HEAD', 'POST'], true)) {
    header('Allow: GET, HEAD, POST');
    http_response_code(405);
    exit;
}

try {
    $local = PHP_SAPI === 'cli-server' && getenv('WGS_PREVIEW_LOCAL') === '1' &&
        in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true);
    if (!$local && !in_array(strtolower((string) ($_SERVER['HTTPS'] ?? '')), ['on', '1'], true) &&
        (string) ($_SERVER['SERVER_PORT'] ?? '') !== '443') {
        preview_message(404, $nonce);
    }
    if ($_GET === ['provision' => '1']) {
        require __DIR__ . '/provision.php';
        preview_provision($method, $local);
    }
    $root = realpath($_SERVER['DOCUMENT_ROOT'] ?? '');
    $private = realpath(getenv('WGS_PREVIEW_PRIVATE') ?: dirname(__DIR__, 2) . '/wgs-preview-private');
    if ($root === false || $private === false || basename($private) === 'public_html' ||
        $private === $root || str_starts_with($private, rtrim($root, '/') . '/')) {
        throw new RuntimeException('Preview files must be outside the document root.');
    }
    $config = preview_config($private, $local);
    if (strcasecmp($_SERVER['HTTP_HOST'] ?? '', $config['host']) !== 0) {
        preview_message(404, $nonce);
    }
    if ($_GET === ['receipt' => '1']) {
        preview_ingest_receipt(new PreviewStore($private), $config, $method);
    }
    if ($method === 'POST') {
        $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
        // Form navigations can send a null Origin under the no-referrer policy.
        $sameOriginNavigation = in_array($origin, ['', 'null'], true) &&
            ($_SERVER['HTTP_SEC_FETCH_SITE'] ?? '') === 'same-origin';
        if ($origin !== $config['origin'] && !$sameOriginNavigation) {
            http_response_code(403);
            exit;
        }
    }
    $store = new PreviewStore($private);
    if (isset($_GET['admin']) || isset($_GET['review'])) {
        preview_admin_request($store, $config, $method, $nonce);
    }
    if (isset($_GET['access']) && $method === 'POST') {
        preview_exchange($store, $config);
    }
    if ($method === 'GET' && $_GET === ['open' => '1']) {
        preview_message(200, $nonce, true);
    }
    $id = $_GET['p'] ?? '';
    if (!is_string($id) || !preg_match('/\A[a-f0-9]{32}\z/', $id)) {
        preview_message(404, $nonce);
    }
    $campaign = $store->campaign($id);
    $proof = $_COOKIE['wgsp_' . $id] ?? null;
    if ($campaign === null || !is_string($proof) ||
        !hash_equals(preview_token($id, $config['link_key'], $campaign['generation']), $proof)) {
        preview_message(404, $nonce);
    }
    $now = time();
    if ($method === 'POST') {
        http_response_code(preview_ingest_engagement($store, $campaign, $config['link_key'], $now));
        exit;
    }
    $status = preview_status($campaign, $now);
    if (isset($_GET['status'])) {
        if ($status === 200) {
            header('Content-Type: application/json; charset=UTF-8');
            echo json_encode(['remaining' => $campaign['expires_at'] - $now], JSON_THROW_ON_ERROR);
        }
        http_response_code($status);
        exit;
    }
    if ($status !== 200) {
        preview_message($status, $nonce);
    }
    if (isset($_GET['asset'])) {
        preview_serve_asset($store, $campaign, $_GET['asset'], $method, $nonce);
    }
    preview_concept($store, $campaign, $config, $nonce, $now);
} catch (Throwable $error) {
    error_log('WGS preview: ' . $error::class . ' at ' . basename($error->getFile()) . ':' . $error->getLine());
    preview_message(503, $nonce);
}

function preview_exchange(PreviewStore $store, array $config): never
{
    $access = $_POST['access'] ?? '';
    if (!is_string($access) || !preg_match('/\A([a-f0-9]{32})\.([a-f0-9]{64})\z/', $access, $matches)) {
        http_response_code(404);
        exit;
    }
    [, $id, $proof] = $matches;
    $campaign = $store->campaign($id);
    if ($campaign === null || !hash_equals(preview_token($id, $config['link_key'], $campaign['generation']), $proof)) {
        http_response_code(404);
        exit;
    }
    $status = preview_status($campaign, time());
    if ($status === 404) {
        http_response_code(404);
        exit;
    }
    if (!setcookie('wgsp_' . $id, $proof, [
        'path' => $config['path'],
        'secure' => true,
        'httponly' => true,
        'samesite' => 'Lax',
    ])) {
        throw new RuntimeException('Could not set the preview cookie.');
    }
    http_response_code(204);
    exit;
}

function preview_admin_request(PreviewStore $store, array $config, string $method, string $nonce): never
{
    session_cache_limiter('');
    session_name('wgs_preview_admin');
    if (!session_start([
        'use_strict_mode' => true,
        'use_only_cookies' => true,
        'cookie_path' => $config['path'],
        'cookie_secure' => true,
        'cookie_httponly' => true,
        'cookie_samesite' => 'Strict',
    ])) {
        throw new RuntimeException('Could not start the admin session.');
    }
    $now = time();
    $authenticated = ($_SESSION['admin_until'] ?? 0) > $now;
    $_SESSION['csrf'] ??= bin2hex(random_bytes(32));
    $csrf = $_SESSION['csrf'];
    if (isset($_GET['review'])) {
        session_write_close();
        $id = $_GET['review'];
        if ($method === 'POST' || !$authenticated || !is_string($id) || !preg_match('/\A[a-f0-9]{32}\z/', $id)) {
            preview_message(404, $nonce);
        }
        $campaign = $store->campaign($id);
        if ($campaign === null) {
            preview_message(404, $nonce);
        }
        if (isset($_GET['asset'])) {
            preview_serve_asset($store, $campaign, $_GET['asset'], $method, $nonce);
        }
        preview_concept($store, $campaign, $config, $nonce);
    }
    $error = '';
    if ($method === 'POST') {
        $submitted = $_POST['csrf'] ?? null;
        if (!is_string($submitted) || !hash_equals($csrf, $submitted)) {
            http_response_code(403);
            exit;
        }
        $action = $_POST['action'] ?? '';
        if (!$authenticated && $action === 'login') {
            $password = $_POST['password'] ?? null;
            $result = $store->login($password, $config['password_hash'], $now);
            if ($result === 200) {
                session_regenerate_id(true);
                $_SESSION = ['admin_until' => $now + 8 * 3600, 'csrf' => bin2hex(random_bytes(32))];
                preview_admin_redirect();
            }
            http_response_code($result);
            $error = $result === 429 ? 'Too many attempts. Try again in five minutes.' : 'That password did not match.';
        } elseif ($authenticated) {
            if ($action === 'logout') {
                $_SESSION = [];
                session_destroy();
                setcookie(session_name(), '', [
                    'expires' => 1, 'path' => $config['path'],
                    'secure' => true, 'httponly' => true, 'samesite' => 'Strict',
                ]);
                preview_admin_redirect();
            }
            try {
                $_SESSION['notice'] = preview_admin_change($store, $config, $action);
            } catch (InvalidArgumentException $error) {
                $_SESSION['notice'] = $error->getMessage();
            }
            preview_admin_redirect(preview_filter(), preview_prospect_filter());
        }
    }
    $notice = $_SESSION['notice'] ?? '';
    unset($_SESSION['notice']);
    session_write_close();
    if (!$authenticated) {
        preview_login($nonce, $csrf, $error);
    }
    $filter = preview_filter();
    $cursor = max(0, (int) preview_string($_GET['cursor'] ?? null));
    $prospectId = preview_prospect_filter();
    $prospect = $prospectId === '' ? null : $store->prospectEngagement($prospectId);
    if ($prospectId !== '' && $prospect === null) {
        preview_message(404, $nonce);
    }
    $page = $store->page($filter, $cursor, $cursor > 0 && ($_GET['direction'] ?? null) === 'previous', $now, 30,
        $prospect['id'] ?? null);
    preview_dashboard($nonce, $csrf, $notice, $config, $page, $store->catalog(), $filter, $prospect);
}

function preview_filter(): string
{
    $filter = $_GET['state'] ?? '';
    return in_array($filter, ['draft', 'active', 'expired', 'revoked', 'archived'], true) ? $filter : '';
}

function preview_prospect_filter(): string
{
    $id = preview_string($_GET['prospect'] ?? null);
    return preg_match('/\A[a-f0-9]{32}\z/', $id) ? $id : '';
}

function preview_admin_redirect(string $filter = '', string $prospect = ''): never
{
    header('Location: ?admin=1' . ($filter === '' ? '' : '&state=' . $filter) .
        ($prospect === '' ? '' : '&prospect=' . $prospect), true, 303);
    exit;
}

function preview_admin_change(PreviewStore $store, array $config, mixed $action): string
{
    if ($action === 'create') {
        $created = $store->transaction(static fn (): bool => preview_create(
            $store, $config, preview_string($_POST['lead_id'] ?? null), trim(preview_string($_POST['label'] ?? null)),
            preview_string($_POST['email'] ?? null), preview_string($_POST['slug'] ?? null),
            preview_string($_POST['campaign'] ?? null)
        ));
        return $created ? 'Draft created.' : 'This lead and campaign already have a preview.';
    }
    if ($action === 'import') {
        $file = $_FILES['campaigns_csv'] ?? [];
        if (($file['error'] ?? null) !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name']) || $file['size'] > 2_000_000) {
            throw new InvalidArgumentException('Upload a CSV file of up to 2 MB.');
        }
        $summary = preview_import_csv($store, $config, $file['tmp_name']);
        return $summary['created'] . ' drafts created. ' . $summary['existing'] . ' existing campaign records preserved.';
    }
    $bulk = $action === 'bulk';
    $ids = $bulk ? ($_POST['ids'] ?? []) : [$_POST['id'] ?? null];
    $operation = $bulk ? ($_POST['operation'] ?? null) : $action;
    if (!is_array($ids) || count($ids) < 1 || count($ids) > 100 ||
        !in_array($operation, ['activate', 'extend', 'expire', 'revoke', 'archive', 'reactivate', 'export'], true)) {
        throw new InvalidArgumentException('Select campaigns and an available action.');
    }
    foreach ($ids as $id) {
        if (!is_string($id) || !preg_match('/\A[a-f0-9]{32}\z/', $id)) {
            throw new InvalidArgumentException('Invalid campaign selection.');
        }
    }
    $ids = array_unique($ids);
    if ($operation === 'export') {
        preview_export($store, $config, $ids);
    }
    $hours = 0;
    if ($operation === 'extend') {
        $hours = filter_var($_POST['hours'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 168]]);
        if ($hours === false) {
            throw new InvalidArgumentException('Enter an extension between 1 and 168 hours.');
        }
    }
    $changed = $store->transaction(static function () use ($store, $ids, $operation, $hours): int {
        $changed = 0;
        $now = time();
        foreach ($ids as $id) {
            $changed += $store->manage($id, $operation, $now, $hours);
        }
        return $changed;
    });
    return $changed . ' campaigns updated. ' . (count($ids) - $changed) . ' skipped.';
}

function preview_export(PreviewStore $store, array $config, array $ids): never
{
    session_write_close();
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="wgs-preview-links.csv"');
    $out = fopen('php://output', 'wb');
    fputcsv($out, ['Lead ID', 'Campaign', 'Preview ID', 'Preview Link'], ',', '"', '');
    foreach ($ids as $id) {
        $row = $store->rows(
            'SELECT c.*, p.crm_key FROM campaigns c JOIN prospects p ON p.id = c.prospect_id WHERE c.id = :id',
            ['id' => $id]
        )[0] ?? null;
        if ($row !== null && in_array(preview_state($row, time()), ['Draft', 'Active'], true)) {
            fputcsv($out, [$row['crm_key'], $row['campaign_key'], $row['id'], preview_share_url($row, $config)], ',', '"', '');
        }
    }
    fclose($out);
    exit;
}
