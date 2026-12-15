-- Migration: add_public_to_playlists
-- Created: 2026-12-15 13:00:01
-- Forward-only. One logical change per migration — MariaDB has no transactional DDL.

-- A playlist its owner shows on their profile, which any listener may then
-- open and play, read-only. Off for every playlist that exists: none turns
-- visible because profiles shipped (specs/people.md).
ALTER TABLE playlists
    ADD COLUMN public TINYINT(1) NOT NULL DEFAULT 0 AFTER invite_token;
