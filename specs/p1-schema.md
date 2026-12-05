# P1 — Schema

Parent: `SPEC.md` §6. Status: **done**, 2026-12-05.

## Decisions

- **One `users` table**, the skeleton's, unchanged. Old `clients` and old
  admin `users` both import into it. `email` stays required: the P8 importer
  takes a username→email map for listeners. `clients.is_admin = 1` becomes
  `role = 'admin'`. Passwords carry over as they are (both use PHP
  `password_hash`).
- **Player settings are preferences, not columns.** `default_shuffle`,
  `default_repeat`, `crossfade`, `data_saver`, `transcode` go to the
  skeleton's `user_preferences` (name/value), next to `theme`.
- **Clean shapes.** `track_meta` merges into `tracks`. Lyrics move to
  `track_lyrics`, where a row means "checked". Numbers are numbers. Unknown is
  `NULL`, not `''` or `'Unknown'`; the view says "Unknown".
- **Album artist lives on the album.** `tracks.artist_id` is the *performing*
  artist (old `track_artist_id`). Old `tracks.artist_id` was always
  `albums.artist_id`, so a join replaces it.
- **Paths are relative to the library root** (`/music`), and
  `tracks.hash = md5(path)`. The importer maps old → new by stripping
  `/music/` from the old absolute `pathname`. Artist and album hashes keep
  Echo's algorithm, so they match directly.
- **Join tables lose their surrogate id**: likes and members are keyed by
  `(user_id, thing_id)`. `playlist_tracks` keeps `id`, because it is the
  insertion order.
- **Constraints the jobs used to enforce become keys**: one generated
  playlist per `(user_id, slot)`, unique `invite_token`, unique station
  `hash`.
- **Plays outlive their listener**: `track_plays.user_id` is
  `ON DELETE SET NULL`, so analytics keep the play.
- **Change detection for sync**: `tracks.file_size` and `file_mtime`, so a
  rescan rereads only the files that changed (Echo reread tags on a schedule).

## Dropped columns

Written by sync and never read: `track_meta.composer`,
`track_meta.musicbrainz_track_id`, `track_meta.bpm` (stations read Essentia's
`track_features.bpm`), and `track_meta.playtime_string` (derived from
`length_ms`).

## Dropped tables

Each is replaced by the skeleton's own:

| Echo | Replaced by |
|---|---|
| `clients`, `users` | `users` |
| `client_remember_tokens` | the "remember me" framework gap (SPEC §7) |
| `file_info` | `filesystem` |
| `modules`, `user_permissions` | admin modules + abilities, in code |
| `email_jobs` | `jobs` + `sent_mail` |
| `activity`, `audits`, `api_tokens` | the tables of the same name |

## Tables

`artists`, `albums`, `tracks`, `track_lyrics`, `track_features`,
`track_plays`, `track_likes`, `playlists`, `playlist_tracks`,
`playlist_members`, `radio_stations` (seeded), `radio_station_likes`,
`podcasts`, `podcast_likes`, `podcast_progress`.

## Exit

- `./hydra migrate:run` runs on an empty database, and every table is in
  `tests/Support/TestSchema.php`.
- Entities and repositories exist for artists, albums and tracks (the ones P2
  writes), and their tests pass on sqlite.
- `composer qa` passes.

## Outcome

- 16 migrations (`20261205_160000`–`160015`): 15 tables and a seed of the 91
  curated radio stations, taken from Echo's two seed migrations and checked
  for duplicate hashes first. Applied on MariaDB: 29 tables.
- The `TestSchema` mirror, plus `TestSchemaMirrorTest` to keep it complete.
- `Artist`, `Album`, `Track` entities and repositories (`find`, `findByHash`,
  `create`, `delete`), started from the generators and tightened by hand:
  `id` and `hash` added, nullability that matches the schema, decimals as
  floats. Tested on SQLite and round-tripped on MariaDB.
- Generator feedback for Hydra is logged in SPEC §7.

