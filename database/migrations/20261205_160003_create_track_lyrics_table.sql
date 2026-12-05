-- Migration: create_track_lyrics_table
-- Created: 2026-12-05
-- Forward-only. One logical change per migration — MariaDB has no transactional DDL.

-- A row means LRCLIB was asked. Both texts NULL is a checked miss, so the
-- backfill does not ask again. Kept off tracks so a track list never reads them.
CREATE TABLE IF NOT EXISTS track_lyrics (
    track_id   BIGINT UNSIGNED NOT NULL,
    plain      LONGTEXT        NULL,
    synced     LONGTEXT        NULL,
    checked_at TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (track_id),
    CONSTRAINT fk_track_lyrics_track
        FOREIGN KEY (track_id) REFERENCES tracks (id) ON DELETE CASCADE
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4;
