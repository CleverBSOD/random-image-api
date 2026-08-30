CREATE TABLE IF NOT EXISTS random_media (
    object_hash CHAR(64) NOT NULL,
    object_key VARCHAR(1024) NOT NULL,
    content ENUM('image', 'video') NOT NULL,
    orientation ENUM('landscape', 'portrait', 'square') NULL,
    random_token INT UNSIGNED NOT NULL,
    sync_token CHAR(32) NOT NULL,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (object_hash),
    KEY idx_random_media_token (random_token),
    KEY idx_random_media_filter (content, orientation, object_key(191))
) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin;
