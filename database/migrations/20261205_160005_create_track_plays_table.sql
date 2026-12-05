-- Migration: create_track_plays_table
-- Created: 2026-12-05
-- Forward-only. One logical change per migration — MariaDB has no transactional DDL.

-- A play outlives its listener (SET NULL): the dashboards still count it.
-- skipped: 1 abandoned early, 0 completed (natural end or >= 80%), NULL unknown.
-- source: where the play started (album, artist, search, liked, random,
-- playlist:<hash>), so generated playlists can be scored.
CREATE TABLE IF NOT EXISTS track_plays (
    id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    track_id   BIGINT UNSIGNED NOT NULL,
    user_id    BIGINT UNSIGNED NULL,
    ms_played  INT UNSIGNED    NULL,
    skipped    TINYINT(1)      NULL,
    source     VARCHAR(64)     NULL,
    created_at TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    -- created_at first: "recently played" is a range over a week, grouped by
    -- track, and MAX(id) per group comes off the index (measured in Echo).
    KEY idx_track_plays_created_track (created_at, track_id, id),
    KEY idx_track_plays_user_created (user_id, created_at),
    KEY idx_track_plays_track (track_id),
    CONSTRAINT fk_track_plays_track
        FOREIGN KEY (track_id) REFERENCES tracks (id) ON DELETE CASCADE,
    CONSTRAINT fk_track_plays_user
        FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE SET NULL
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4;
