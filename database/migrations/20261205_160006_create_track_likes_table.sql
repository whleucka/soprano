-- Migration: create_track_likes_table
-- Created: 2026-12-05
-- Forward-only. One logical change per migration — MariaDB has no transactional DDL.

CREATE TABLE IF NOT EXISTS track_likes (
    user_id    BIGINT UNSIGNED NOT NULL,
    track_id   BIGINT UNSIGNED NOT NULL,
    created_at TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (user_id, track_id),
    KEY idx_track_likes_track (track_id),
    CONSTRAINT fk_track_likes_user
        FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT fk_track_likes_track
        FOREIGN KEY (track_id) REFERENCES tracks (id) ON DELETE CASCADE
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4;
