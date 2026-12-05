-- Migration: create_radio_stations_table
-- Created: 2026-12-05
-- Forward-only. One logical change per migration — MariaDB has no transactional DDL.

CREATE TABLE IF NOT EXISTS radio_stations (
    id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    hash       CHAR(32)        NOT NULL,
    name       VARCHAR(255)    NOT NULL,
    cover      VARCHAR(1024)   NULL,
    country    VARCHAR(64)     NULL,
    province   VARCHAR(64)     NULL,
    city       VARCHAR(128)    NULL,
    src        VARCHAR(1024)   NOT NULL,
    created_at TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uniq_radio_stations_hash (hash)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4;
