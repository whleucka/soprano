-- Migration: create_playlist_members_table
-- Created: 2026-12-05
-- Forward-only. One logical change per migration — MariaDB has no transactional DDL.

-- Collaborators on someone else's playlist. The owner is playlists.user_id and
-- never has a row here. A member adds and removes tracks; only the owner
-- renames, deletes or manages who is in.
CREATE TABLE IF NOT EXISTS playlist_members (
    playlist_id BIGINT UNSIGNED NOT NULL,
    user_id     BIGINT UNSIGNED NOT NULL,
    created_at  TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (playlist_id, user_id),
    KEY idx_playlist_members_user (user_id),
    CONSTRAINT fk_playlist_members_playlist
        FOREIGN KEY (playlist_id) REFERENCES playlists (id) ON DELETE CASCADE,
    CONSTRAINT fk_playlist_members_user
        FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4;
