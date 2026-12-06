-- Migration: add_image_to_radio_stations
-- Created: 2026-12-06 02:01:46
-- Forward-only. One logical change per migration — MariaDB has no transactional DDL.

-- cover stays the station's own address for its picture, on its own site.
-- image is our copy on the public disk, fetched by FetchStationCover, so a
-- listener's browser asks this site for it and nobody else's: the CSP's
-- img-src is 'self'. image_checked_at records that a fetch was tried, so a
-- cover that cannot be had is not asked for again every night.
ALTER TABLE radio_stations
    ADD COLUMN image VARCHAR(255) NULL AFTER cover,
    ADD COLUMN image_checked_at TIMESTAMP NULL AFTER image;
