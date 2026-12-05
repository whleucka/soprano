-- Migration: create_podcast_progress_table
-- Created: 2026-12-05
-- Forward-only. One logical change per migration — MariaDB has no transactional DDL.

-- Episodes live at ListenNotes, so each row snapshots enough to draw
-- "Continue listening" without asking the API.
CREATE TABLE IF NOT EXISTS podcast_progress (
    user_id       BIGINT UNSIGNED NOT NULL,
    episode_id    CHAR(32)        NOT NULL,
    podcast_hash  CHAR(32)        NOT NULL,
    podcast_title VARCHAR(255)    NOT NULL,
    episode_title VARCHAR(255)    NOT NULL,
    image         VARCHAR(1024)   NULL,
    duration_sec  INT UNSIGNED    NULL,
    position_ms   INT UNSIGNED    NOT NULL DEFAULT 0,
    created_at    TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at    TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (user_id, episode_id),
    KEY idx_podcast_progress_user_updated (user_id, updated_at),
    CONSTRAINT fk_podcast_progress_user
        FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4;
