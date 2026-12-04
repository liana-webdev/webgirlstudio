CREATE TABLE prospects (
    id INTEGER PRIMARY KEY,
    crm_key TEXT NOT NULL UNIQUE,
    name TEXT NOT NULL,
    recipient_hash TEXT
);
CREATE TABLE contents (
    id TEXT PRIMARY KEY,
    html BLOB NOT NULL
);
CREATE TABLE assets (
    digest TEXT PRIMARY KEY,
    mime TEXT NOT NULL,
    body BLOB NOT NULL
);
CREATE TABLE content_assets (
    content_id TEXT NOT NULL REFERENCES contents(id),
    name TEXT NOT NULL,
    digest TEXT NOT NULL REFERENCES assets(digest),
    PRIMARY KEY (content_id, name)
);
CREATE TABLE templates (
    slug TEXT PRIMARY KEY,
    name TEXT NOT NULL,
    content_id TEXT NOT NULL REFERENCES contents(id)
);
CREATE TABLE campaigns (
    row_id INTEGER PRIMARY KEY,
    id TEXT NOT NULL UNIQUE,
    prospect_id INTEGER NOT NULL REFERENCES prospects(id),
    campaign_key TEXT NOT NULL,
    content_id TEXT NOT NULL REFERENCES contents(id),
    label TEXT NOT NULL,
    created_at INTEGER NOT NULL,
    activated_at INTEGER,
    expires_at INTEGER,
    revoked_at INTEGER,
    archived_at INTEGER,
    generation INTEGER NOT NULL DEFAULT 0,
    visit INTEGER NOT NULL DEFAULT 0,
    details INTEGER NOT NULL DEFAULT 0,
    contact INTEGER NOT NULL DEFAULT 0,
    selector INTEGER NOT NULL DEFAULT 0,
    source INTEGER NOT NULL DEFAULT 0,
    UNIQUE (prospect_id, campaign_key),
    CHECK ((activated_at IS NULL) = (expires_at IS NULL))
);
CREATE INDEX campaign_deadline ON campaigns (expires_at, row_id)
    WHERE archived_at IS NULL AND revoked_at IS NULL AND activated_at IS NOT NULL;
CREATE INDEX campaign_state ON campaigns (archived_at, revoked_at, activated_at, row_id);
CREATE TABLE send_receipts (
    source TEXT NOT NULL,
    event_id TEXT NOT NULL,
    campaign_id TEXT NOT NULL REFERENCES campaigns(id),
    result TEXT NOT NULL CHECK (result IN ('sent', 'failed')),
    occurred_at INTEGER NOT NULL,
    PRIMARY KEY (source, event_id)
);
CREATE TABLE login_limit (
    id INTEGER PRIMARY KEY CHECK (id = 1),
    failures INTEGER NOT NULL,
    until_at INTEGER NOT NULL
);
INSERT INTO login_limit (id, failures, until_at) VALUES (1, 0, 0);
PRAGMA user_version = 1;
CREATE INDEX send_receipts_by_campaign ON send_receipts (campaign_id, occurred_at DESC);
