-- Migration: add_image_failures_to_radio_stations
-- Created: 2026-12-15 12:00:00
-- Forward-only. One logical change per migration — MariaDB has no transactional DDL.

-- How many times a station's cover fetch has failed without an answer (a
-- timeout, a refused connection, a 5xx). FetchStationCover gives up once
-- this reaches the queue's tries and records the station as checked;
-- without the count, a site that never answers was queued again every night
-- and landed in failed_jobs every night.
ALTER TABLE radio_stations
    ADD COLUMN image_failures TINYINT UNSIGNED NOT NULL DEFAULT 0 AFTER image_checked_at;
