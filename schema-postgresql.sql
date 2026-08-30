CREATE TABLE IF NOT EXISTS random_media (
    object_hash CHAR(64) PRIMARY KEY,
    object_key TEXT NOT NULL,
    content VARCHAR(5) NOT NULL CHECK (content IN ('image', 'video')),
    orientation VARCHAR(9) NULL CHECK (orientation IN ('landscape', 'portrait', 'square')),
    random_token INTEGER NOT NULL CHECK (random_token >= 0),
    sync_token CHAR(32) NOT NULL,
    updated_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE INDEX IF NOT EXISTS idx_random_media_token ON random_media (random_token);
CREATE INDEX IF NOT EXISTS idx_random_media_filter ON random_media (content, orientation, object_key);
