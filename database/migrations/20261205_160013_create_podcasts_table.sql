-- Migration: create_podcasts_table
-- Created: 2026-12-05
-- Forward-only. One logical change per migration — MariaDB has no transactional DDL.

-- A podcast someone liked, cached from ListenNotes. hash is the ListenNotes
-- podcast id (32 hex chars), which doubles as the route handle.
CREATE TABLE IF NOT EXISTS podcasts (
    id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    hash            CHAR(32)        NOT NULL,
    title           VARCHAR(255)    NOT NULL,
    publisher       VARCHAR(255)    NULL,
    description     TEXT            NULL,
    image           VARCHAR(1024)   NULL,
    thumbnail       VARCHAR(1024)   NULL,
    total_episodes  INT UNSIGNED    NULL,
    listennotes_url VARCHAR(1024)   NULL,
    created_at      TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at      TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uniq_podcasts_hash (hash)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4;
