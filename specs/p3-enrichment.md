# P3 — Enrichment

Parent: `SPEC.md` §6. Status: **in progress**, 2026-12-05.

## Shape

The sync only reads tags. When it adds tracks it dispatches `TracksAdded`
once, and `QueueEnrichmentListener` queues one job per track for each kind of
enrichment. A nightly task per kind is the backstop for tracks the event
missed (a job out of tries, rows imported in P8). A failed request throws and
the queue retries it with backoff; Echo marked those as checked and never
asked again. A miss is recorded, and is not asked about again.

Outgoing HTTP goes through `App\Http\Client\HttpClientInterface`, which is
PSR-18 in all but name (SPEC §7), with a User-Agent naming the app.

## Slices

| Slice | What | Status |
|---|---|---|
| P3a | HTTP client; lyrics (embedded, then LRCLIB exact `/api/get`) | ✅ |
| P3b | Artist images: MusicBrainz → Wikidata/Wikipedia | ✅ |
| P3c | Opus transcode cache; ReplayGain re-encode | |
| P3d | Essentia audio features | |

Moved out of P3:

- **Duplicates and trash** need to write to the library, which is mounted
  read-only. That is a decision about the mount first (SPEC §9).
- **The stations report** describes stations, so it goes with them in P5.

## P3a — Lyrics ✅

- `LookUpLyrics(track)` reads lyrics embedded in the file's tags first, then
  asks LRCLIB by title, performer, album and duration, one request a second
  per process. It skips Various Artists and Unknown Artist, and tracks with no
  length.
- A `track_lyrics` row means "looked for". `QueueMissingLyrics` runs at 04:00
  and queues up to 1,000 tracks that have no row and are older than an hour.
- `./hydra soprano:lyrics` queues every track that has never been looked for.
- Dropped from Echo: `fillSynced`, the one-time upgrade for rows stored before
  synced lyrics existed. Every lookup now stores both.
- **Real run:** 80 tracks queued and drained by the scheduler's worker in
  about two minutes. 77 have lyrics, 72 of them synced; no failed jobs.

## P3b — Artist images ✅

- `FindArtistImage(artist)` gets the MusicBrainz id from the tags, or from a
  name search. It then follows MusicBrainz's URL relations to Wikidata's P18,
  scaled to 500px by Commons, with the Wikipedia article's lead image as the
  fallback. The image is stored on the public disk (`artists/`) as it came,
  once GD decodes it. A MusicBrainz id the search worked out is kept on the
  artist.
- The listener queues one lookup per artist of the new tracks, performers and
  album artists both, and only for artists never looked for.
  `QueueMissingArtistImages` (04:30, 500 a night) is the backstop.
  `./hydra soprano:artist-images [--missing]` queues them by hand.
- **Changed from Echo:**
  - Name searches need a MusicBrainz score of 95 or more; Echo took the first
    hit, whoever it was.
  - A failed request is retried; Echo marked the artist checked.
  - The image is kept as it came; Echo re-encoded every one to JPEG.
  - A Wikipedia original wider than 1200px is swapped for the thumbnail, and
    anything over 10 MB is refused.
  - MusicBrainz is held to one request a second per process.
- **Real run:** 21 artists, no failed jobs. 18 of the 20 real artists have a
  photo (500px JPEGs, about 54 KB each). The two misses:
  - "The Age of Electric" is known to MusicBrainz, but has no image on
    Wikidata or Wikipedia.
  - "Sugar Ray feat. Super Cat" is a joint credit, which no search matches.
    Splitting "feat." credits into their artists is a later improvement
    to the sync, not to images.

