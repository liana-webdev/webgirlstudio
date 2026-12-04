<?php
declare(strict_types=1);

if (!defined('WGS_PREVIEW_APP')) {
    http_response_code(404);
    exit;
}

function preview_shell_start(string $title, string $nonce, string $layout = ''): void
{
    ?><!doctype html>
<html lang="en-AU">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex,nofollow,noarchive,nosnippet">
    <title><?= preview_escape($title) ?> | Web Girl Studio</title>
    <link rel="stylesheet" href="studio.css">
    <script defer nonce="<?= preview_escape($nonce) ?>" src="preview.js"></script>
</head>
<body>
<main class="studio <?= preview_escape($layout) ?>">
    <p class="wordmark" aria-label="Web Girl Studio">WEB GIRL<span aria-hidden="true">✦</span> <i>studio</i></p>
    <?php
}

function preview_shell_end(): never
{
    echo '</main></body></html>';
    exit;
}

function preview_message(int $status, string $nonce, bool $landing = false): never
{
    http_response_code($status);
    $title = match ($status) {
        410 => 'This preview has expired.',
        503 => 'The preview is temporarily unavailable.',
        default => 'This private preview is unavailable.',
    };
    preview_shell_start('Private preview', $nonce, 'message');
    ?>
    <h1<?= $landing ? ' data-link-entry' : '' ?>><?= preview_escape($title) ?></h1>
    <p>Contact <a href="mailto:hello@webgirl.studio?subject=Private%20preview">Liana at Web Girl Studio</a> for access or to discuss the concept.</p>
    <?php if ($landing): ?>
        <noscript><p>Enable JavaScript to open a private preview link.</p></noscript>
    <?php endif;
    preview_shell_end();
}

function preview_concept(PreviewStore $store, array $campaign, array $config, string $nonce, ?int $now = null): never
{
    $body = preview_content_html($store, $campaign['content_id']);
    $assetBase = ($now === null ? '?review=' : '?p=') . $campaign['id'] . '&asset=';
    $body = preg_replace_callback(WGS_PREVIEW_ASSET_PATTERN,
        static fn (array $match): string => $assetBase . rawurlencode($match[1]), $body);
    $connection = $now === null ? "'none'" : $config['base_url'];
    header("Content-Security-Policy: form-action 'none'; connect-src $connection", false);
    $banner = 'Studio review';
    $grant = $now !== null && ($_SERVER['REQUEST_METHOD'] ?? '') === 'GET' && preview_analytics_eligible($_SERVER)
        ? preview_engagement_grant($campaign, $now, $config['link_key']) : '';
    if ($now !== null) {
        $expires = $campaign['expires_at'];
        $banner = '<span role="timer" data-remaining="' . ($expires - $now) .
            '" aria-label="Time left">Access ends <time datetime="' . gmdate('c', $expires) . '">' .
            preview_escape(preview_time($expires)) . '</time></span>';
    }
    $script = '<script defer src="preview.js" data-preview-concept data-engagement="' . preview_escape($grant) . '"></script>';
    $body = str_replace('<!--EXPIRY-->', $banner, $body);
    $body = str_ireplace('</body>', $script . '</body>', $body);
    // Templates are trusted, privately uploaded HTML. Keep their script policy scoped to this response.
    echo preg_replace('/<script(?=[\s>])/i', '<script nonce="' . preview_escape($nonce) . '"', $body);
    exit;
}

function preview_login(string $nonce, string $csrf, string $error): never
{
    preview_shell_start('Preview admin', $nonce, 'message');
    ?>
    <h1>Preview admin</h1>
    <?php if ($error !== ''): ?><p class="feedback" role="alert"><?= preview_escape($error) ?></p><?php endif; ?>
    <form method="post" action="?admin=1" class="login">
        <input type="hidden" name="csrf" value="<?= preview_escape($csrf) ?>">
        <input type="hidden" name="action" value="login">
        <label for="preview-password">Admin password</label>
        <input type="password" id="preview-password" name="password" autocomplete="current-password" required>
        <button class="primary">Sign in</button>
    </form>
    <?php preview_shell_end();
}

function preview_dashboard(string $nonce, string $csrf, string $notice, array $config, array $page,
    array $catalog, string $filter, ?array $prospect): never
{
    preview_shell_start('Preview campaigns', $nonce);
    $now = time();
    $base = '?admin=1' . ($prospect === null ? '' : '&prospect=' . $prospect['engagement_id']);
    $action = $base . ($filter === '' ? '' : '&state=' . $filter);
    $states = ['' => 'All', 'draft' => 'Draft', 'active' => 'Active', 'expired' => 'Expired',
        'revoked' => 'Revoked', 'archived' => 'Archived'];
    ?>
    <div class="heading">
        <h1>Preview campaigns</h1>
        <form method="post" action="?admin=1">
            <input type="hidden" name="csrf" value="<?= preview_escape($csrf) ?>">
            <button name="action" value="logout">Sign out</button>
        </form>
    </div>
    <p>Share draft links through your outreach workflow. A confirmed send opens access for 72 hours. Times are shown in Sydney time.</p>
    <?php if ($notice !== ''): ?><p class="feedback" role="status"><?= preview_escape($notice) ?></p><?php endif; ?>
    <?php if ($prospect !== null): ?>
        <section class="prospect-engagement" aria-labelledby="prospect-engagement-title">
            <p><a href="?admin=1">All campaigns</a></p>
            <h2 id="prospect-engagement-title"><?= preview_escape($prospect['name']) ?> · Website engagement</h2>
            <p><?= preview_escape($prospect['preview_count']) ?> previews</p>
            <?php preview_engagement_metrics($prospect); ?>
        </section>
    <?php endif; ?>
    <div class="new-campaign">
        <details>
            <summary>New campaign</summary>
            <form method="post" action="<?= preview_escape($action) ?>" class="new-form">
                <input type="hidden" name="csrf" value="<?= preview_escape($csrf) ?>">
                <label>Lead ID <input name="lead_id" maxlength="64" required></label>
                <label>Business <input name="label" maxlength="140" required></label>
                <label>Campaign key <input name="campaign" maxlength="64" required></label>
                <label>Recipient email <span>(optional)</span><input name="email" type="email" autocomplete="off"></label>
                <label>Concept
                    <select name="slug" required>
                        <?php foreach ($catalog as $slug => $name): ?>
                            <option value="<?= preview_escape($slug) ?>"><?= preview_escape($name) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <button class="primary" name="action" value="create">Create draft</button>
            </form>
        </details>
        <details>
            <summary>Import campaigns</summary>
            <form method="post" enctype="multipart/form-data" action="<?= preview_escape($action) ?>" class="new-form">
                <input type="hidden" name="csrf" value="<?= preview_escape($csrf) ?>">
                <label>CRM campaign CSV <input type="file" name="campaigns_csv" accept=".csv,text/csv" required></label>
                <button class="primary" name="action" value="import">Import drafts</button>
            </form>
        </details>
    </div>
    <nav class="state-nav" aria-label="Campaign status">
        <?php foreach ($states as $value => $label): ?>
            <a href="<?= preview_escape($base . ($value === '' ? '' : '&state=' . $value)) ?>" <?= $filter === $value ? 'aria-current="page"' : '' ?>><?= $label ?></a>
        <?php endforeach; ?>
    </nav>
    <?php if ($page['rows'] === []): ?><p>No campaigns match this view.</p><?php endif; ?>
    <?php if ($page['rows'] !== []): ?>
        <form method="post" action="<?= preview_escape($action) ?>" class="campaign-form bulk" id="bulk-campaigns">
            <input type="hidden" name="csrf" value="<?= preview_escape($csrf) ?>">
            <label class="selection"><input type="checkbox" data-select-page> Select page</label>
            <label>Bulk action
                <select name="operation" required>
                    <option value="">Choose an action</option>
                    <option value="export">Export share links</option>
                    <option value="activate">Activate for 72 hours</option>
                    <option value="extend">Extend access</option>
                    <option value="expire">Expire now</option>
                    <option value="revoke">Revoke links</option>
                    <option value="archive">Archive</option>
                    <option value="reactivate">Reactivate for 72 hours</option>
                </select>
            </label>
            <label>Hours to add <input class="hours" name="hours" type="number" min="1" max="168" value="24"></label>
            <button class="primary" name="action" value="bulk">Apply to selected</button>
        </form>
    <?php endif; ?>
    <?php foreach ($page['rows'] as $campaign):
        $id = $campaign['id'];
        $status = preview_state($campaign, $now);
        $shareable = in_array($status, ['Draft', 'Active'], true);
        ?>
        <section class="campaign" aria-labelledby="campaign-<?= preview_escape($id) ?>">
            <div>
                <label class="selection"><input type="checkbox" name="ids[]" value="<?= preview_escape($id) ?>" form="bulk-campaigns">
                    Select <span class="visually-hidden"><?= preview_escape($campaign['label'] . ' ' . $campaign['campaign_key']) ?></span>
                </label>
                <p class="state"><?= preview_escape($status) ?></p>
                <h2 id="campaign-<?= preview_escape($id) ?>"><?= preview_escape($campaign['label']) ?></h2>
                <p><?= preview_escape($campaign['crm_key']) ?> · <?= preview_escape($campaign['campaign_key']) ?></p>
                <?php if (in_array($status, ['Active', 'Expired'], true)): ?>
                    <p><?= $status === 'Expired' ? 'Ended' : 'Ends' ?> <?= preview_escape(preview_time($campaign['expires_at'])) ?></p>
                <?php endif; ?>
                <?php if ($campaign['delivery'] !== null): ?>
                    <p>Latest send confirmation <?= $campaign['delivery'] === 'sent' ? 'received' : 'failed' ?></p>
                <?php endif; ?>
                <p><a href="?review=<?= preview_escape($id) ?>" target="_blank" rel="noopener noreferrer">Review concept <span aria-hidden="true">↗</span></a></p>
                <?php if ($prospect === null): ?>
                    <a href="?admin=1&amp;prospect=<?= preview_escape($campaign['engagement_id']) ?>">Prospect engagement</a>
                <?php endif; ?>
            </div>
            <div class="campaign-controls">
                <form method="post" action="<?= preview_escape($action) ?>" class="campaign-form">
                    <input type="hidden" name="csrf" value="<?= preview_escape($csrf) ?>">
                    <input type="hidden" name="id" value="<?= preview_escape($id) ?>">
                    <?php if ($status === 'Draft'): ?>
                        <button class="primary" name="action" value="activate">Activate for 72 hours</button>
                    <?php elseif (in_array($status, ['Active', 'Expired'], true)): ?>
                        <label>Hours to add <input class="hours" name="hours" type="number" min="1" max="168" value="24" required></label>
                        <button name="action" value="extend">Extend access</button>
                        <button name="action" value="revoke" formnovalidate data-revoke>Revoke link</button>
                    <?php endif; ?>
                    <?php if (in_array($status, ['Expired', 'Revoked', 'Archived'], true)): ?>
                        <button name="action" value="reactivate" formnovalidate>Reactivate for 72 hours</button>
                    <?php endif; ?>
                    <?php if ($status !== 'Archived'): ?>
                        <button name="action" value="archive" formnovalidate>Archive</button>
                    <?php endif; ?>
                </form>
                <?php if ($shareable): ?>
                    <div class="copy">
                        <input aria-label="Share link for <?= preview_escape($campaign['label']) ?>" value="<?= preview_escape(preview_share_url($campaign, $config)) ?>" readonly spellcheck="false">
                        <button type="button" data-copy>Copy link</button>
                        <span class="copy-result" role="status"></span>
                    </div>
                <?php endif; ?>
                <?php preview_engagement_metrics($campaign); ?>
            </div>
        </section>
    <?php endforeach; ?>
    <?php if ($page['rows'] !== [] && ($page['previous'] || $page['next'])): ?>
        <nav class="state-nav" aria-label="Campaign pages">
            <?php if ($page['previous']): ?>
                <a href="<?= preview_escape($action . '&direction=previous&cursor=' . $page['rows'][0]['row_id']) ?>">Previous page</a>
            <?php endif; ?>
            <?php if ($page['next']): ?>
                <a href="<?= preview_escape($action . '&cursor=' . $page['rows'][array_key_last($page['rows'])]['row_id']) ?>">Next page</a>
            <?php endif; ?>
        </nav>
    <?php endif;
    preview_shell_end();
}


function preview_engagement_metrics(array $metrics): void
{
    $sessions = $metrics['session_count'];
    $seconds = $metrics['active_seconds'];
    $duration = $seconds < 60 ? $seconds . 's' : intdiv($seconds, 60) . 'm ' . ($seconds % 60) . 's';
    $clicks = $metrics['details'] + $metrics['contact'] + $metrics['selector'] + $metrics['source'];
    $values = [
        'First visit' => $metrics['first_visit_at'] === null ? '—' : preview_time($metrics['first_visit_at']),
        'Last visit' => $metrics['last_visit_at'] === null ? '—' : preview_time($metrics['last_visit_at']),
        'Visits' => $metrics['visit'],
        'Sessions' => $sessions,
        'Repeat sessions' => $metrics['repeat_sessions'] ?? max(0, $sessions - 1),
        'Active viewing' => $sessions === 0 ? '—' : $duration,
        'Deepest scroll' => $sessions === 0 ? '—' : $metrics['scroll_depth'] . '%',
        'CTA clicks' => $clicks,
        'Explore' => $metrics['details'],
        'WGS contact' => $metrics['contact'],
        'Selectors' => $metrics['selector'],
        'Source links' => $metrics['source'],
    ];
    ?>
    <dl class="counts" aria-label="Website engagement">
        <?php foreach ($values as $label => $value): ?>
            <div><dt><?= preview_escape($label) ?></dt><dd><?= preview_escape($value) ?></dd></div>
        <?php endforeach; ?>
    </dl>
    <?php
}
