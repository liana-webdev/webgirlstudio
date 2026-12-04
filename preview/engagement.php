<?php
declare(strict_types=1);

if (!defined('WGS_PREVIEW_APP')) {
    http_response_code(404);
    exit;
}

const WGS_ENGAGEMENT_CLICKS = ['details', 'contact', 'selector', 'source'];

function preview_analytics_eligible(array $request): bool
{
    $agent = $request['HTTP_USER_AGENT'] ?? '';
    $purpose = implode(' ', [
        $request['HTTP_SEC_PURPOSE'] ?? '', $request['HTTP_PURPOSE'] ?? '', $request['HTTP_X_PURPOSE'] ?? '',
    ]);
    return $agent !== '' && !preg_match('/bot\b|crawler|spider|headless|slurp|scanner|proofpoint|mimecast|barracuda|safelinks|zscaler|urlscan|curl\/|wget\/|python-requests/i', $agent)
        && !preg_match('/prefetch|prerender|preview/i', $purpose);
}

function preview_engagement_signature(array $campaign, string $value, string $secret): string
{
    return hash_hmac('sha256', 'engagement:v1:' . $campaign['id'] . ':' . $campaign['generation'] . ':' . $value, $secret);
}

function preview_engagement_grant(array $campaign, int $now, string $secret): string
{
    $value = $now . '.' . bin2hex(random_bytes(16));
    return $value . '.' . preview_engagement_signature($campaign, $value, $secret);
}

function preview_ingest_engagement(PreviewStore $store, array $campaign, string $secret, int $now): int
{
    $status = preview_status($campaign, $now);
    if ($status !== 200) {
        return $status;
    }
    if (!preview_analytics_eligible($_SERVER)) {
        return 204;
    }
    $raw = file_get_contents('php://input', false, null, 0, 2049);
    if ($raw === false || strlen($raw) > 2048) {
        return 400;
    }
    $data = json_decode($raw, true);
    if (!is_array($data) ||
        !preg_match('/\A([0-9]{1,11})\.([a-f0-9]{32})\.([a-f0-9]{64})\z/', preview_string($data['grant'] ?? null), $grant) ||
        !preg_match('/\A[a-f0-9]{32}\z/', preview_string($data['session'] ?? null)) ||
        !is_int($data['seconds'] ?? null) || $data['seconds'] < 0 ||
        !is_int($data['depth'] ?? null) || $data['depth'] < 0 || $data['depth'] > 100 ||
        !is_array($data['clicks'] ?? null)) {
        return 400;
    }
    [, $issued, $view, $signature] = $grant;
    $age = $now - (int) $issued;
    if ($age < 0 || $age >= WGS_ENGAGEMENT_GRANT_TTL ||
        !hash_equals(preview_engagement_signature($campaign, $issued . '.' . $view, $secret), $signature)) {
        return 403;
    }
    $snapshot = ['active_seconds' => min($data['seconds'], $age), 'scroll_depth' => $data['depth']];
    foreach (WGS_ENGAGEMENT_CLICKS as $type) {
        $count = $data['clicks'][$type] ?? 0;
        if (!is_int($count) || $count < 0 || $count > 10000) {
            return 400;
        }
        $snapshot[$type] = $count;
    }
    if ($snapshot['active_seconds'] < 3 &&
        array_sum(array_intersect_key($snapshot, array_flip(WGS_ENGAGEMENT_CLICKS))) === 0) {
        return 204;
    }
    $session = hash_hmac('sha256', 'session:v1:' . $campaign['id'] . ':' . $data['session'], $secret);
    return preview_save_engagement($store, $campaign, $session, $view, (int) $issued, $snapshot);
}

function preview_save_engagement(PreviewStore $store, array $campaign, string $session, string $view,
    int $issued, array $snapshot): int
{
    return $store->transaction(static function () use ($store, $campaign, $session, $view, $issued, $snapshot): int {
        $now = time();
        $id = $campaign['id'];
        $current = $store->campaign($id);
        if ($current === null || $current['generation'] !== $campaign['generation'] ||
            ($current['activated_at'] !== null && $current['activated_at'] > $issued)) {
            return 404;
        }
        $status = preview_status($current, $now);
        if ($status !== 200) {
            return $status;
        }
        $key = ['id' => $id, 'session' => $session, 'view' => $view];
        $old = $store->rows(
            'SELECT active_seconds, scroll_depth, details, contact, selector, source FROM engagement_views
             WHERE campaign_id = :id AND session_key = :session AND view_id = :view', $key
        )[0] ?? null;
        $newView = $old === null;
        $change = [];
        foreach ($snapshot as $field => $value) {
            $previous = $old[$field] ?? 0;
            $snapshot[$field] = max($value, $previous);
            $change[$field] = $snapshot[$field] - $previous;
        }
        if (!$newView && array_sum($change) === 0) {
            return 204;
        }
        $newSession = $store->write(
            'INSERT INTO engagement_sessions (campaign_id, session_key, touched_at)
             VALUES (:id, :session, :now) ON CONFLICT DO NOTHING',
            ['id' => $id, 'session' => $session, 'now' => $now]
        );
        if ($newSession === 0) {
            $store->write('UPDATE engagement_sessions SET touched_at = :now WHERE campaign_id = :id AND session_key = :session',
                ['id' => $id, 'session' => $session, 'now' => $now]);
        }
        $store->write(
            'INSERT INTO engagement_views (campaign_id, session_key, view_id, issued_at, active_seconds, scroll_depth,
                details, contact, selector, source)
             VALUES (:id, :session, :view, :issued, :active_seconds, :scroll_depth, :details, :contact, :selector, :source)
             ON CONFLICT DO UPDATE SET active_seconds = excluded.active_seconds, scroll_depth = excluded.scroll_depth,
                details = excluded.details, contact = excluded.contact, selector = excluded.selector, source = excluded.source',
            $key + ['issued' => $issued] + $snapshot
        );
        $change['scroll_depth'] = $snapshot['scroll_depth'];
        $store->write(
            'UPDATE campaigns SET
                visit = visit + :visit, session_count = session_count + :sessions,
                first_visit_at = COALESCE(first_visit_at, :visit_at),
                last_visit_at = CASE WHEN :visit = 1 THEN :visit_at ELSE last_visit_at END,
                active_seconds = active_seconds + :active_seconds, scroll_depth = MAX(scroll_depth, :scroll_depth),
                details = details + :details, contact = contact + :contact, selector = selector + :selector, source = source + :source
             WHERE id = :id',
            $change + ['id' => $id, 'visit' => (int) $newView, 'sessions' => $newSession, 'visit_at' => $now]
        );
        return 204;
    });
}
