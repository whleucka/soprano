-- Migration: create_artists_table
-- Created: 2026-12-05
-- Forward-only. One logical change per migration — MariaDB has no transactional DDL.

-- hash is md5 of the normalised name, or of the MusicBrainz id when the tags
-- carry one: Echo's algorithm, kept so the P8 import joins on it.
CREATE TABLE IF NOT EXISTS artists (
    id               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    hash             CHAR(32)        NOT NULL,
    name             VARCHAR(255)    NOT NULL,
    musicbrainz_id   CHAR(36)        NULL,
    image            VARCHAR(255)    NULL,
    image_checked_at TIMESTAMP       NULL DEFAULT NULL,
    created_at       TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at       TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uniq_artists_hash (hash),
    KEY idx_artists_name (name)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4;
