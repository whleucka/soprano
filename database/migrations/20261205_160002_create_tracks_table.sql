-- Migration: create_tracks_table
-- Created: 2026-12-05
-- Forward-only. One logical change per migration — MariaDB has no transactional DDL.

-- Echo's tracks + track_meta, which were always one row each. path is
-- relative to the library root (/music) and hash is md5(path), so a rename is
-- a delete and an insert, as it was. file_size and file_mtime let a rescan
-- skip the files that have not changed.
CREATE TABLE IF NOT EXISTS tracks (
    id              BIGINT UNSIGNED   NOT NULL AUTO_INCREMENT,
    hash            CHAR(32)          NOT NULL,
    album_id        BIGINT UNSIGNED   NOT NULL,
    artist_id       BIGINT UNSIGNED   NOT NULL,
    path            TEXT              NOT NULL,
    file_size       BIGINT UNSIGNED   NOT NULL,
    file_mtime      INT UNSIGNED      NOT NULL,
    mime_type       VARCHAR(64)       NOT NULL,
    title           VARCHAR(255)      NOT NULL,
    disc_number     SMALLINT UNSIGNED NULL,
    track_number    SMALLINT UNSIGNED NULL,
    length_ms       INT UNSIGNED      NULL,
    bitrate         INT UNSIGNED      NULL,
    genre           VARCHAR(255)      NULL,
    year            SMALLINT UNSIGNED NULL,
    replaygain_gain DECIMAL(6,2)      NULL,
    replaygain_peak DECIMAL(9,6)      NULL,
    created_at      TIMESTAMP         NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at      TIMESTAMP         NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uniq_tracks_hash (hash),
    KEY idx_tracks_album_order (album_id, disc_number, track_number),
    KEY idx_tracks_artist (artist_id),
    KEY idx_tracks_title (title),
    KEY idx_tracks_created (created_at),
    CONSTRAINT fk_tracks_album
        FOREIGN KEY (album_id) REFERENCES albums (id),
    CONSTRAINT fk_tracks_artist
        FOREIGN KEY (artist_id) REFERENCES artists (id)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4;
