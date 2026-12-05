-- Migration: create_track_features_table
-- Created: 2026-12-05
-- Forward-only. One logical change per migration — MariaDB has no transactional DDL.

-- Signal-level Essentia features. Every feature is NULL with error set when
-- extraction failed, so the backfill records the attempt and does not retry it.
CREATE TABLE IF NOT EXISTS track_features (
    track_id        BIGINT UNSIGNED NOT NULL,
    bpm             DECIMAL(6,2)    NULL,
    danceability    DECIMAL(6,3)    NULL,
    energy          DOUBLE          NULL,
    avg_loudness_db DECIMAL(6,2)    NULL,
    dyn_complexity  DECIMAL(6,3)    NULL,
    key_root        VARCHAR(3)      NULL,
    key_scale       VARCHAR(8)      NULL,
    key_strength    DECIMAL(5,3)    NULL,
    zcr             DECIMAL(7,5)    NULL,
    extractor       VARCHAR(32)     NOT NULL,
    error           VARCHAR(255)    NULL,
    created_at      TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at      TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (track_id),
    CONSTRAINT fk_track_features_track
        FOREIGN KEY (track_id) REFERENCES tracks (id) ON DELETE CASCADE
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4;
