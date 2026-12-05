# P2 — Library sync

Parent: `SPEC.md` §6. Status: **done**, 2026-12-05.

## What it is

`src/Library`:

| Class | Job |
|---|---|
| `TagReader` → `Tags` | getID3 → settled tags, with Echo's fallbacks (album artist, compilation flag, "VA" spellings, Unknown Artist/Album, title from file name) |
| `Identity` | track, artist and album hashes: Echo's for artists and albums, `md5(relative path)` for tracks |
| `CoverArt` | embedded art, then a folder image (`cover`/`folder`/`front`/…); stored on the public disk as the original bytes; dominant colour |
| `LibrarySync` | the pass: add, reread changed, skip unchanged, remove missing, prune empty albums/artists and their covers |

Run by `./hydra soprano:sync` (`--covers`, `--covers --all`) and by
`App\Tasks\SyncLibrary` every five minutes. The scheduler's lock replaces
Echo's stale-lock workaround.

## Changed from Echo

- **Change detection.** Size and mtime decide whether a file is read again.
  A changed file is rewritten in place and keeps its id, so a retag keeps
  plays, likes and playlists. This retires `soprano:refresh-meta`.
- **An unchanged library opens no files**: a tick over 80 tracks takes 5 ms.
- **Covers are stored as they came** (Echo re-encoded every one to PNG), and
  an album first seen through a track without art takes the cover of a later
  track. Echo kept the first track's answer, which depended on the order the
  filesystem listed files. Pruned albums delete their cover files.
- **Year falls back to `DATE`** (Vorbis files carry no `YEAR`, so Echo stored
  no year for any FLAC album). The album hash still uses `YEAR` alone, so
  hashes match Echo's.
- **ReplayGain from `TXXX:REPLAYGAIN_*`** frames, which getID3 does not parse.
- **Numbers are numbers**: "03/12" is track 3, "1997-05-12" is 1997,
  bitrate is bits per second.
- **A missing root is an error that says what to set**; an empty one removes
  nothing.
- Lyrics embedded in tags are no longer stored at sync: P3's lyrics backfill
  owns `track_lyrics`, and reads embedded lyrics first.

## Verified

- Real library (4 albums, 80 files, FLAC and MP3): 4 albums, 21 artists,
  *Big Shiny Tunes 2* as one album by Various Artists with 17 performers,
  two-disc numbering, 4 covers, ReplayGain on 17 tracks. A resync leaves all
  80 unchanged. The scheduler ran it at 16:00 UTC: `ran`, 5 ms.
- `tests/Fixtures/music` (built by `tests/Fixtures/make-music.sh`): the
  compilation flag, "VA", a folder cover, an embedded cover, an untagged
  file, a ticks-suffixed duplicate and a non-audio file. Tests:
  `TagReaderTest`, `IdentityTest`, `LibrarySyncTest` (retag keeps the id,
  removal prunes, an empty root removes nothing, cover order).

## Not done here

- **Comparing counts with the old database** (the original exit test) needs
  Echo's production data, which is not on this machine. It becomes the first
  step of P8's import: `soprano:compare-echo` against a dump.
