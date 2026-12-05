-- Migration: create_track_transcodes_table
-- Created: 2026-12-05
-- Forward-only. One logical change per migration — MariaDB has no transactional DDL.

-- What each cached Opus encode was made from. Echo judged a cache file by its
-- mtime alone, so a gain learned after the encode (Essentia loudness arrives
-- days later) never reached it, and a nightly "regain" job had to find those.
-- Here an encode is stale when the source's mtime or the gain it should carry
-- differs from what this row says it was made with.
--
-- needed = 0 records a probed container that holds a lossy codec (AAC in
-- .m4a), so it is not probed again; such a row has no encode and no file.
CREATE TABLE IF NOT EXISTS track_transcodes (
    track_id     BIGINT UNSIGNED NOT NULL,
    needed       TINYINT(1)      NOT NULL,
    source_mtime INT UNSIGNED    NOT NULL,
    gain_db      DECIMAL(5,2)    NULL,
    bytes        BIGINT UNSIGNED NULL,
    encoded_at   TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (track_id),
    CONSTRAINT fk_track_transcodes_track
        FOREIGN KEY (track_id) REFERENCES tracks (id) ON DELETE CASCADE
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4;
