-- Migration: create_radio_station_likes_table
-- Created: 2026-12-05
-- Forward-only. One logical change per migration — MariaDB has no transactional DDL.

CREATE TABLE IF NOT EXISTS radio_station_likes (
    user_id          BIGINT UNSIGNED NOT NULL,
    radio_station_id BIGINT UNSIGNED NOT NULL,
    created_at       TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (user_id, radio_station_id),
    KEY idx_radio_station_likes_station (radio_station_id),
    CONSTRAINT fk_radio_station_likes_user
        FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT fk_radio_station_likes_station
        FOREIGN KEY (radio_station_id) REFERENCES radio_stations (id) ON DELETE CASCADE
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4;
