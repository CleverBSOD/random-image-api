CREATE TABLE IF NOT EXISTS random_media (
    object_hash TEXT PRIMARY KEY,
    object_key TEXT NOT NULL,
    content TEXT NOT NULL CHECK (content IN ('image', 'video')),
    orientation TEXT NULL CHECK (orientation IN ('landscape', 'portrait', 'square')),
    random_token INTEGER NOT NULL,
    sync_token TEXT NOT NULL,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE INDEX IF NOT EXISTS idx_random_media_token ON random_media (random_token);
CREATE INDEX IF NOT EXISTS idx_random_media_filter ON random_media (content, orientation, object_key);
