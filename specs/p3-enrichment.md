# P3 — Enrichment

Parent: `SPEC.md` §6. Status: **done**, 2026-12-05.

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
| P3c | Opus transcode cache; ReplayGain re-encode | ✅ |
| P3d | Essentia audio features | ✅ |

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

## P3c — Opus cache ✅

- `EncodeTrack(track)` encodes a lossless source (FLAC, WAV, AIFF, APE, WV,
  and ALAC or PCM inside MP4, which ffprobe tells apart from AAC) to 128k
  Opus at 48 kHz stereo, with the track's gain baked in. The file goes to
  `storage/transcode/{hash}.opus`, which is private: P4 hands it to nginx.
  The encode is written to a temporary name and renamed into place.
- `track_transcodes` records what each encode was made from: the source's
  mtime and the gain. An encode is due when it is missing, the source has
  changed, or the gain differs. One rule covers what Echo needed three for:
  mtime freshness, `--force`, and the nightly `regain` job for gains learned
  after the encode.
- A compressed track is recorded as `needed = 0`, so an .m4a is probed once.
- Gain is the ReplayGain tag, else Essentia's loudness mapped onto the tag
  scale (−24.2 dB reference), held to +6/−24 dB (`App\Library\Loudness`).
  P4's player uses the same rule for files that stream as they are.
- The listener queues an encode check for each new track. `RefreshTranscodes`
  runs at 03:00, queues up to 500 due tracks, and deletes encodes whose track
  is gone. `./hydra soprano:transcode` queues everything that is due now.
- **Left for P4:** encoding on demand when a stream asks before the worker
  has, data saver (shrinking big lossy files for slow clients), and the
  per-client opt-out. All three are decisions about one request.
- **Changed from Echo:**
  - A failed encode throws and is retried; Echo logged it and moved on.
  - A retag is caught by the nightly run rather than at play time.
  - No flock: two encodes of one track at once each write a whole file, and
    the second rename wins.
- **Real run:** 80 tracks checked in 46 seconds. The 12 FLACs, 352 MB, became
  44 MB of Opus; the 68 MP3s need no encode. A second run finds nothing due.
  None of the 12 has a gain yet: the FLACs carry no ReplayGain tag, and
  Essentia comes in P3d, after which the nightly run re-encodes them.

## P3d — Audio features ✅

- `AnalyzeTrack(track)` runs `bin/essentia_extract.py` (Echo's extractor,
  unchanged) in the venv the php image builds, one file per process, and
  records tempo, danceability, key, energy, loudness, dynamic complexity and
  zero-crossing rate in `track_features`. A file Essentia cannot decode is
  recorded with its error and not tried again. An extractor that crashes
  throws, and the queue retries it.
- An untagged track's loudness is its gain, so the job queues the track's
  encode check straight after. That is the case Echo's nightly `regain` job
  existed for, and it no longer waits for the night.
- The listener queues the analysis before the encode check. With the queue
  taken in order, a new untagged FLAC is encoded once, with its gain.
- `QueueMissingFeatures` (02:00, 200 a night) is the backstop, and runs
  before `RefreshTranscodes` (03:00). `./hydra soprano:features` queues
  every track never analysed.
- Where Essentia is not installed (outside Docker, CI), the listener and the
  nightly task leave it out, and the command and job say to set
  `ESSENTIA_PYTHON`.
- **Changed from Echo:** one process per track instead of one batch per run.
  That costs about a second of Essentia loading per track, against ten or
  more for the analysis, and in return each track is its own job: retried
  alone and never holding the worker for 25 minutes.

- **Real run:** 80 tracks analysed in 5½ minutes, about 3.3 seconds each on
  this machine (Echo's server took about 15), with no errors and no failed
  jobs. Tempos ran from 76 to 172 BPM. Each of the 12 FLACs, untagged, had
  its encode check queued by the job and was re-encoded with its new gain
  (−11.4 to +0.9 dB). A `soprano:transcode` afterwards finds nothing due.
