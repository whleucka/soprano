-- Migration: create_playlists_table
-- Created: 2026-12-05
-- Forward-only. One logical change per migration — MariaDB has no transactional DDL.

-- hash is 32 random hex chars, the public route handle. slot names a nightly
-- generated mix ('heavy-rotation', 'morning-mix', ...); NULL is a playlist
-- someone made. One mix per slot per user is a key now, not a job's promise:
-- MariaDB lets any number of NULL slots through. invite_token is the live
-- collaborator link, kept in the clear because the owner is shown it again.
CREATE TABLE IF NOT EXISTS playlists (
    id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    hash         CHAR(32)        NOT NULL,
    user_id      BIGINT UNSIGNED NOT NULL,
    name         VARCHAR(255)    NOT NULL,
    slot         VARCHAR(32)     NULL,
    invite_token CHAR(32)        NULL,
    created_at   TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at   TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uniq_playlists_hash (hash),
    UNIQUE KEY uniq_playlists_user_slot (user_id, slot),
    UNIQUE KEY uniq_playlists_invite_token (invite_token),
    CONSTRAINT fk_playlists_user
        FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4;
