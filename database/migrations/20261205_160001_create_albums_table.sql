-- Migration: create_albums_table
-- Created: 2026-12-05
-- Forward-only. One logical change per migration — MariaDB has no transactional DDL.

-- artist_id is the album artist: "Various Artists" on a compilation. Who
-- performs each track is tracks.artist_id.
CREATE TABLE IF NOT EXISTS albums (
    id              BIGINT UNSIGNED   NOT NULL AUTO_INCREMENT,
    hash            CHAR(32)          NOT NULL,
    artist_id       BIGINT UNSIGNED   NOT NULL,
    title           VARCHAR(255)      NOT NULL,
    year            SMALLINT UNSIGNED NULL,
    genre           VARCHAR(255)      NULL,
    cover           VARCHAR(255)      NULL,
    dominant_color  CHAR(7)           NULL,
    replaygain_gain DECIMAL(6,2)      NULL,
    replaygain_peak DECIMAL(9,6)      NULL,
    musicbrainz_id  CHAR(36)          NULL,
    created_at      TIMESTAMP         NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at      TIMESTAMP         NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uniq_albums_hash (hash),
    KEY idx_albums_artist (artist_id),
    KEY idx_albums_title (title),
    CONSTRAINT fk_albums_artist
        FOREIGN KEY (artist_id) REFERENCES artists (id)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4;
