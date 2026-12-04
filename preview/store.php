<?php
declare(strict_types=1);

if (!defined('WGS_PREVIEW_APP')) {
    http_response_code(404);
    exit;
}

final class PreviewStore
{
    private SQLite3 $db;

    public function __construct(string $directory, bool $initialize = false, bool $allowSnapshotOfPrevious = false)
    {
        $path = $directory . '/preview.sqlite3';
        if (!$initialize && !is_file($path)) {
            throw new RuntimeException('Preview database is missing. Run setup or migration first.');
        }
        $mask = umask(0077);
        try {
            $this->db = new SQLite3($path, $initialize ? SQLITE3_OPEN_READWRITE | SQLITE3_OPEN_CREATE : SQLITE3_OPEN_READWRITE);
        } finally {
            umask($mask);
        }
        $this->db->enableExceptions(true);
        $this->db->busyTimeout(5000);
        $this->db->exec('PRAGMA foreign_keys = ON');
        $version = $this->db->querySingle('PRAGMA user_version');
        if ($initialize && in_array($version, [0, 1], true)) {
            $this->transaction(function (): void {
                $version = $this->db->querySingle('PRAGMA user_version');
                if ($version === 0) {
                    $this->db->exec(file_get_contents(__DIR__ . '/schema-001.sql'));
                    $version = 1;
                }
                if ($version === 1) {
                    $this->db->exec(file_get_contents(__DIR__ . '/schema-002.sql'));
                }
            });
            $version = $this->db->querySingle('PRAGMA user_version');
        }
        if ($version !== 2 && !($allowSnapshotOfPrevious && $version === 1)) {
            throw new RuntimeException('Unsupported preview database version. Run the upgrade command.');
        }
    }

    public function transaction(callable $run): mixed
    {
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            $result = $run();
            $this->db->exec('COMMIT');
            return $result;
        } catch (Throwable $error) {
            $this->db->exec('ROLLBACK');
            throw $error;
        }
    }

    private function statement(string $sql, array $parameters): SQLite3Stmt
    {
        $statement = $this->db->prepare($sql);
        foreach ($parameters as $name => $value) {
            if (is_array($value)) {
                $statement->bindValue(':' . $name, $value[0], SQLITE3_BLOB);
            } else {
                $statement->bindValue(':' . $name, $value, match (true) {
                    is_int($value) => SQLITE3_INTEGER,
                    $value === null => SQLITE3_NULL,
                    default => SQLITE3_TEXT,
                });
            }
        }
        return $statement;
    }

    public function rows(string $sql, array $parameters = []): array
    {
        $statement = $this->statement($sql, $parameters);
        $result = $statement->execute();
        try {
            $rows = [];
            while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
                $rows[] = $row;
            }
            return $rows;
        } finally {
            $result->finalize();
            $statement->close();
        }
    }

    public function write(string $sql, array $parameters = []): int
    {
        $statement = $this->statement($sql, $parameters);
        try {
            $statement->execute()->finalize();
            return $this->db->changes();
        } finally {
            $statement->close();
        }
    }

    public function campaign(string $id): ?array
    {
        return $this->rows('SELECT * FROM campaigns WHERE id = :id', ['id' => $id])[0] ?? null;
    }

    public function page(string $filter, int $cursor, bool $previous, int $now, int $limit = 30, ?int $prospect = null): array
    {
        $condition = match ($filter) {
            'draft' => 'c.archived_at IS NULL AND c.revoked_at IS NULL AND c.activated_at IS NULL',
            'active' => 'c.archived_at IS NULL AND c.revoked_at IS NULL AND c.activated_at IS NOT NULL AND c.expires_at > :now',
            'expired' => 'c.archived_at IS NULL AND c.revoked_at IS NULL AND c.activated_at IS NOT NULL AND c.expires_at <= :now',
            'revoked' => 'c.archived_at IS NULL AND c.revoked_at IS NOT NULL',
            'archived' => 'c.archived_at IS NOT NULL',
            default => '1 = 1',
        };
        $parameters = ['limit' => $limit + 1];
        if (in_array($filter, ['active', 'expired'], true)) {
            $parameters['now'] = $now;
        }
        if ($cursor > 0) {
            $condition .= $previous ? ' AND c.row_id > :cursor' : ' AND c.row_id < :cursor';
            $parameters['cursor'] = $cursor;
        }
        if ($prospect !== null) {
            $condition .= ' AND c.prospect_id = :prospect';
            $parameters['prospect'] = $prospect;
        }
        $direction = $previous ? 'ASC' : 'DESC';
        $rows = $this->rows(
            "SELECT c.*, p.crm_key, p.engagement_id, (SELECT r.result FROM send_receipts r
                WHERE r.campaign_id = c.id ORDER BY r.occurred_at DESC, r.rowid DESC LIMIT 1) AS delivery
             FROM campaigns c JOIN prospects p ON c.prospect_id = p.id
             WHERE $condition ORDER BY c.row_id $direction LIMIT :limit",
            $parameters
        );
        $more = count($rows) > $limit;
        if ($more) {
            array_pop($rows);
        }
        return [
            'rows' => $previous ? array_reverse($rows) : $rows,
            'previous' => $previous ? $more : $cursor > 0,
            'next' => $previous ? $cursor > 0 : $more,
        ];
    }

    public function catalog(): array
    {
        return array_column($this->rows('SELECT slug, name FROM templates ORDER BY name'), 'name', 'slug');
    }

    public function addCampaign(string $crmKey, string $name, ?string $recipientHash, string $slug,
        string $campaignKey, int $now, ?string $legacyId = null): bool
    {
        $template = $this->rows('SELECT content_id FROM templates WHERE slug = :slug', ['slug' => $slug])[0] ?? null;
        if ($template === null) {
            throw new InvalidArgumentException('Choose a registered template.');
        }
        $this->write(
            'INSERT INTO prospects (crm_key, name, recipient_hash, engagement_id)
             VALUES (:key, :name, :hash, lower(hex(randomblob(16))))
             ON CONFLICT(crm_key) DO UPDATE SET name = excluded.name,
                recipient_hash = COALESCE(excluded.recipient_hash, prospects.recipient_hash)',
            ['key' => $crmKey, 'name' => $name, 'hash' => $recipientHash]
        );
        $prospect = $this->rows('SELECT id FROM prospects WHERE crm_key = :key', ['key' => $crmKey])[0]['id'];
        if ($legacyId !== null) {
            $updated = $this->write(
                "UPDATE campaigns SET prospect_id = :prospect, campaign_key = :key
                 WHERE id = :id AND prospect_id IN (SELECT id FROM prospects WHERE crm_key LIKE 'legacy:%' OR crm_key LIKE 'catalog:%')
                   AND NOT EXISTS (SELECT 1 FROM campaigns WHERE prospect_id = :prospect AND campaign_key = :key)",
                ['prospect' => $prospect, 'key' => $campaignKey, 'id' => $legacyId]
            );
            if ($updated === 0) {
                $current = $this->campaign($legacyId);
                if ($current === null || $current['prospect_id'] !== $prospect || $current['campaign_key'] !== $campaignKey) {
                    throw new InvalidArgumentException('The existing preview could not be matched to this lead and campaign.');
                }
            }
            return false;
        }
        return $this->write(
            'INSERT INTO campaigns (id, prospect_id, campaign_key, content_id, label, created_at)
             VALUES (:id, :prospect, :key, :content, :label, :now)
             ON CONFLICT(prospect_id, campaign_key) DO NOTHING',
            ['id' => bin2hex(random_bytes(16)), 'prospect' => $prospect, 'key' => $campaignKey,
             'content' => $template['content_id'], 'label' => $name, 'now' => $now]
        ) > 0;
    }

    public function manage(string $id, string $action, int $now, int $hours = 0): bool
    {
        $available = 'archived_at IS NULL AND revoked_at IS NULL';
        [$update, $condition, $extra] = match ($action) {
            'activate' => ['activated_at = :now, expires_at = :deadline', "$available AND activated_at IS NULL",
                ['deadline' => $now + WGS_PREVIEW_WINDOW]],
            'expire' => ['expires_at = :now', "$available AND expires_at > :now", []],
            'revoke' => ['revoked_at = :now, generation = generation + 1', "$available AND activated_at IS NOT NULL", []],
            'archive' => ['archived_at = :now, generation = generation + 1', 'archived_at IS NULL', []],
            'extend' => ['expires_at = MAX(expires_at, :now) + :duration', "$available AND activated_at IS NOT NULL",
                ['duration' => $hours * 3600]],
            'reactivate' => ['activated_at = :now, expires_at = :deadline, revoked_at = NULL, archived_at = NULL',
                '(archived_at IS NOT NULL OR revoked_at IS NOT NULL OR expires_at <= :now)',
                ['deadline' => $now + WGS_PREVIEW_WINDOW]],
        };
        return $this->write(
            "UPDATE campaigns SET $update WHERE id = :id AND $condition",
            ['id' => $id, 'now' => $now] + $extra
        ) > 0;
    }

    public function prospectEngagement(string $id): ?array
    {
        return $this->rows(
            'SELECT p.id, p.name, p.engagement_id, COUNT(c.id) AS preview_count, MIN(c.first_visit_at) AS first_visit_at,
                MAX(c.last_visit_at) AS last_visit_at, SUM(c.session_count) AS session_count,
                SUM(MAX(c.session_count - 1, 0)) AS repeat_sessions, SUM(c.active_seconds) AS active_seconds,
                MAX(c.scroll_depth) AS scroll_depth, SUM(c.visit) AS visit, SUM(c.details) AS details,
                SUM(c.contact) AS contact, SUM(c.selector) AS selector, SUM(c.source) AS source
             FROM prospects p JOIN campaigns c ON c.prospect_id = p.id
             WHERE p.engagement_id = :id GROUP BY p.id',
            ['id' => $id]
        )[0] ?? null;
    }

    public function sendReceipt(array $event, string $linkKey): int
    {
        return $this->transaction(function () use ($event, $linkKey): int {
            $campaign = $this->rows(
                'SELECT c.*, p.recipient_hash FROM campaigns c JOIN prospects p ON p.id = c.prospect_id WHERE c.id = :id',
                ['id' => $event['campaign_id']]
            )[0] ?? null;
            if ($campaign === null || !hash_equals(preview_token($campaign['id'], $linkKey, $campaign['generation']), $event['proof']) ||
                ($campaign['recipient_hash'] !== null &&
                    !hash_equals($campaign['recipient_hash'], $event['recipient_hash']))) {
                return 404;
            }
            $key = ['source' => $event['source'], 'event' => $event['event_id']];
            $prior = $this->rows(
                'SELECT campaign_id, result, occurred_at FROM send_receipts WHERE source = :source AND event_id = :event',
                $key
            )[0] ?? null;
            $receipt = ['campaign_id' => $campaign['id'], 'result' => $event['result'], 'occurred_at' => $event['occurred_at']];
            if ($prior !== null) {
                return $prior === $receipt ? 204 : 409;
            }
            if ($event['result'] === 'sent' && $campaign['activated_at'] === null && $campaign['archived_at'] === null &&
                $campaign['revoked_at'] === null && $event['occurred_at'] < $campaign['created_at']) {
                return 422;
            }
            $this->write(
                'INSERT INTO send_receipts (source, event_id, campaign_id, result, occurred_at)
                 VALUES (:source, :event, :campaign_id, :result, :occurred_at)', $key + $receipt
            );
            if ($event['result'] === 'sent') {
                // A later receipt can neither reopen a campaign nor move its deadline.
                $this->manage($campaign['id'], 'activate', $event['occurred_at']);
            }
            return 204;
        });
    }

    public function login(mixed $password, string $hash, int $now): int
    {
        return $this->transaction(function () use ($password, $hash, $now): int {
            $login = $this->rows('SELECT failures, until_at FROM login_limit WHERE id = 1')[0];
            if ($login['until_at'] <= $now) {
                $login = ['failures' => 0, 'until_at' => $now + 300];
            }
            if ($login['failures'] >= 10) {
                return 429;
            }
            $valid = is_string($password) && strlen($password) <= 72 && password_verify($password, $hash);
            $this->write('UPDATE login_limit SET failures = :failures, until_at = :until WHERE id = 1',
                ['failures' => $valid ? 0 : $login['failures'] + 1, 'until' => $valid ? 0 : $login['until_at']]);
            return $valid ? 200 : 401;
        });
    }

    public function snapshot(string $path): void
    {
        $copy = new SQLite3($path);
        try {
            if (!$this->db->backup($copy) || $copy->querySingle('PRAGMA quick_check') !== 'ok') {
                throw new RuntimeException('Could not create a verified database snapshot.');
            }
        } finally {
            $copy->close();
        }
    }

    public function maintain(): void
    {
        $now = time();
        $this->write('DELETE FROM engagement_views WHERE issued_at < :cutoff', ['cutoff' => $now - WGS_ENGAGEMENT_GRANT_TTL]);
        $this->write('DELETE FROM engagement_sessions WHERE touched_at < :cutoff', ['cutoff' => $now - WGS_ENGAGEMENT_GRANT_TTL - 86400]);
        $this->db->exec('PRAGMA optimize = 0x10002');
    }

    public function close(): void
    {
        $this->db->close();
    }
}
