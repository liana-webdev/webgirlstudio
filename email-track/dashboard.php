<?php
declare(strict_types=1);
require dirname(__DIR__) . '/lib/email_tracking.php';

header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, noarchive, nosnippet');
header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');

[$expectedUser, $expectedPassword] = wgs_tracking_dashboard_credentials();
if ($expectedUser === '' || $expectedPassword === '') {
    http_response_code(503);
    header('Content-Type: text/plain; charset=UTF-8');
    echo "Email tracking dashboard is not configured.\n";
    exit;
}

[$providedUser, $providedPassword] = wgs_tracking_basic_credentials($_SERVER);
if (!hash_equals($expectedUser, $providedUser) || !hash_equals($expectedPassword, $providedPassword)) {
    http_response_code(401);
    header('WWW-Authenticate: Basic realm="WGS email tracking", charset="UTF-8"');
    header('Content-Type: text/plain; charset=UTF-8');
    echo "Authentication required.\n";
    exit;
}

$rows = wgs_tracking_summarize(wgs_tracking_read_events());
$columns = [
    'email' => ['Email', 'asc'],
    'signal' => ['Open signal', 'asc'],
    'requests' => ['Image requests', 'desc'],
    'date' => ['Last activity', 'desc'],
];
$requestedSort = $_GET['sort'] ?? null;
$sort = is_string($requestedSort) && isset($columns[$requestedSort]) ? $requestedSort : 'date';
$requestedDirection = $_GET['direction'] ?? null;
$direction = in_array($requestedDirection, ['asc', 'desc'], true) ? $requestedDirection : $columns[$sort][1];
$directionLabels = ['asc' => 'ascending', 'desc' => 'descending'];
$sydney = new DateTimeZone('Australia/Sydney');

foreach ($rows as &$row) {
    $id = $row['recipient_id'];
    if (preg_match('/^wgs-b([0-9]{1,6})-([0-9]{1,6})$/', $id, $match) === 1) {
        $row['email'] = sprintf('Outreach batch %d · Email %d', (int) $match[1], (int) $match[2]);
    } elseif (str_starts_with($id, 'wgs-diagnostic-')) {
        $row['email'] = 'Diagnostic test';
    } else {
        $row['email'] = $id;
    }

    $sources = explode(', ', $row['clients']);
    $row['signal'] = match (true) {
        in_array('Gmail image proxy', $sources, true) => 'Gmail proxy detected',
        in_array('Outlook', $sources, true), in_array('Thunderbird', $sources, true) => 'Mail app reported',
        default => 'Source unclear',
    };
    $row['requests'] = $row['open_count'];
    $row['date'] = strtotime($row['last_opened_at_utc']);
}
unset($row);

usort($rows, static function (array $a, array $b) use ($sort, $direction): int {
    $primary = match ($sort) {
        'email' => strnatcasecmp($a['email'], $b['email']),
        'signal' => strcmp($a['signal'], $b['signal']),
        default => $a[$sort] <=> $b[$sort],
    };
    if ($primary !== 0) {
        return $direction === 'asc' ? $primary : -$primary;
    }
    return ($b['date'] <=> $a['date']) ?: strnatcasecmp($a['recipient_id'], $b['recipient_id']);
});

$escape = static fn(mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="robots" content="noindex,nofollow,noarchive">
  <title>Email opens | Web Girl Studio</title>
  <style>
    :root { color-scheme: light; font-family: system-ui, sans-serif; }
    body { margin: 0; padding: clamp(.75rem, 4vw, 2rem); color: #171717; background: #f5f2ee; line-height: 1.5; }
    main { max-width: 72rem; margin: 0 auto; }
    h1 { margin-bottom: .35rem; }
    .note { max-width: 46rem; color: #504b47; }
    .table-wrap { overflow-x: auto; margin-top: 1.25rem; background: #fff; border: 1px solid #d8d2cb; border-radius: .75rem; }
    table { width: 100%; min-width: 30rem; border-collapse: collapse; }
    th, td { padding: .75rem 1rem; text-align: left; vertical-align: top; border-bottom: 1px solid #e5e0da; }
    thead th { font-size: .875rem; background: #f0ebe5; }
    thead a { display: inline-block; color: #292521; text-underline-offset: .18em; }
    a:focus-visible, .table-wrap:focus-visible { outline: 2px solid #6c3b5f; outline-offset: 3px; }
    tbody tr:nth-child(even) { background: #faf8f5; }
    tbody tr:last-child > * { border-bottom: 0; }
    .email { width: 32%; font-weight: 600; overflow-wrap: anywhere; }
    .signal { width: 28%; }
    .detail { display: block; margin-top: .125rem; color: #59534e; font-size: .8125rem; font-weight: 400; }
    .number { font-variant-numeric: tabular-nums; }
    time { white-space: nowrap; }
    .empty { padding: 1rem; background: #fff; border: 1px solid #d8d2cb; border-radius: .75rem; }
    @media (max-width: 40rem) {
      th, td { padding-inline: .65rem; }
    }
  </style>
</head>
<body>
<main>
  <h1>Email opens</h1>
  <p class="note"><strong>Human reads can’t be verified.</strong> An image request counts each time the tracking image is fetched. Mail apps, privacy proxies, and security scanners can fetch it automatically. Forwarding can add requests, and image blocking can hide activity.</p>
<?php if ($rows === []): ?>
  <p class="empty">No image requests recorded yet.</p>
<?php else: ?>
  <p class="note" id="table-help">Select a column heading to sort. Use the tracking ID to match the email in your outreach list. Dates are shown in Sydney time.</p>
  <div class="table-wrap" role="region" aria-label="Email opens table" tabindex="0">
    <table aria-describedby="table-help">
      <thead>
        <tr>
<?php foreach ($columns as $key => [$label, $defaultDirection]): ?>
<?php
    $active = $key === $sort;
    $nextDirection = $active ? ($direction === 'asc' ? 'desc' : 'asc') : $defaultDirection;
    $href = '?' . http_build_query(['sort' => $key, 'direction' => $nextDirection]);
?>
          <th scope="col"<?= $active ? ' aria-sort="' . $directionLabels[$direction] . '"' : '' ?>>
            <a href="<?= $escape($href) ?>" aria-label="<?= $escape($label . ': sort ' . $directionLabels[$nextDirection]) ?>">
              <?= $escape($label) ?> <span aria-hidden="true"><?= $active ? ($direction === 'asc' ? '↑' : '↓') : '↕' ?></span>
            </a>
          </th>
<?php endforeach; ?>
        </tr>
      </thead>
      <tbody>
<?php foreach ($rows as $row): ?>
<?php $date = (new DateTimeImmutable('@' . $row['date']))->setTimezone($sydney); ?>
        <tr>
          <th scope="row" class="email">
            <?= $escape($row['email']) ?>
<?php if ($row['email'] !== $row['recipient_id']): ?>
            <span class="detail"><?= $escape($row['recipient_id']) ?></span>
<?php endif; ?>
          </th>
          <td class="signal">
            <?= $escape($row['signal']) ?>
            <span class="detail"><?= $escape($row['clients']) ?></span>
          </td>
          <td class="number"><?= $escape($row['requests']) ?></td>
          <td><time datetime="<?= $escape($date->format('Y-m-d')) ?>"><?= $escape($date->format('j M Y')) ?></time></td>
        </tr>
<?php endforeach; ?>
      </tbody>
    </table>
  </div>
<?php endif; ?>
</main>
</body>
</html>
