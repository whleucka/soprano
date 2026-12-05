-- Migration: create_podcast_likes_table
-- Created: 2026-12-05
-- Forward-only. One logical change per migration — MariaDB has no transactional DDL.

CREATE TABLE IF NOT EXISTS podcast_likes (
    user_id    BIGINT UNSIGNED NOT NULL,
    podcast_id BIGINT UNSIGNED NOT NULL,
    created_at TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (user_id, podcast_id),
    KEY idx_podcast_likes_podcast (podcast_id),
    CONSTRAINT fk_podcast_likes_user
        FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT fk_podcast_likes_podcast
        FOREIGN KEY (podcast_id) REFERENCES podcasts (id) ON DELETE CASCADE
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4;
