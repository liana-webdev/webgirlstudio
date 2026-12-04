ALTER TABLE prospects ADD COLUMN engagement_id TEXT;
UPDATE prospects SET engagement_id = lower(hex(randomblob(16)));
CREATE UNIQUE INDEX prospect_engagement_id ON prospects (engagement_id);

ALTER TABLE campaigns ADD COLUMN first_visit_at INTEGER;
ALTER TABLE campaigns ADD COLUMN last_visit_at INTEGER;
ALTER TABLE campaigns ADD COLUMN session_count INTEGER NOT NULL DEFAULT 0;
ALTER TABLE campaigns ADD COLUMN active_seconds INTEGER NOT NULL DEFAULT 0;
ALTER TABLE campaigns ADD COLUMN scroll_depth INTEGER NOT NULL DEFAULT 0;

CREATE TABLE engagement_sessions (
    campaign_id TEXT NOT NULL REFERENCES campaigns(id),
    session_key TEXT NOT NULL,
    touched_at INTEGER NOT NULL,
    PRIMARY KEY (campaign_id, session_key)
);
CREATE INDEX engagement_session_cleanup ON engagement_sessions (touched_at);

CREATE TABLE engagement_views (
    campaign_id TEXT NOT NULL REFERENCES campaigns(id),
    session_key TEXT NOT NULL,
    view_id TEXT NOT NULL,
    issued_at INTEGER NOT NULL,
    active_seconds INTEGER NOT NULL,
    scroll_depth INTEGER NOT NULL,
    details INTEGER NOT NULL,
    contact INTEGER NOT NULL,
    selector INTEGER NOT NULL,
    source INTEGER NOT NULL,
    PRIMARY KEY (campaign_id, session_key, view_id)
);
CREATE INDEX engagement_view_cleanup ON engagement_views (issued_at);
PRAGMA user_version = 2;
