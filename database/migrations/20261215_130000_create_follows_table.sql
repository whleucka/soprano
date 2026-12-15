-- Migration: create_follows_table
-- Created: 2026-12-15 13:00:00
-- Forward-only. One logical change per migration — MariaDB has no transactional DDL.

-- Who follows whom: one-way, no approval (specs/people.md). The primary key
-- answers "whom does X follow"; the index on followed_id, "who follows X".
CREATE TABLE IF NOT EXISTS follows (
    follower_id BIGINT UNSIGNED NOT NULL,
    followed_id BIGINT UNSIGNED NOT NULL,
    created_at  TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (follower_id, followed_id),
    KEY idx_follows_followed (followed_id),
    CONSTRAINT fk_follows_follower
        FOREIGN KEY (follower_id) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT fk_follows_followed
        FOREIGN KEY (followed_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4;
