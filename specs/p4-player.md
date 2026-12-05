# P4 — Streaming and the player API

Parent: `SPEC.md` §6. Status: **done**, 2026-12-05.

## Decisions (2026-12-05)

- **nginx sends the audio** (X-Accel-Redirect to `internal` locations), and
  PHP serves ranges itself as the fallback. Approved change to `docker/`.
- **The play queue lives in the session**, as in Echo: one queue per browser.
  A queue that follows the listener between devices can come later.
- **Sendfile is built in Soprano first** (`App\Http\Sendfile`), shaped as a
  Responder method, and proposed to `hydrakit/http` once P4 has used it.
- **The player API answers JSON.** How the player looks, and whether HTMX
  drives it, is P6's decision. Echo's routes answered with HTMX fragments
  and HX-Trigger events.

## Slices

| Slice | What | Status |
|---|---|---|
| P4a | Stream endpoint: Sendfile, the Opus-or-source choice, the gain | ✅ |
| P4b | Now playing and play logging (start, finish, skip) | ✅ |
| P4c | The queue: play album/artist/track, next/prev, shuffle, repeat | ✅ |
| P4d | Podcast progress, the client playback log, data saver | ✅ |

## P4a — Stream ✅

- `GET /player/stream/{hash}` for a signed-in listener. `?v=opus` or
  `?v=source` names the file. P4b's "now playing" will say which, together
  with the gain for that file, so the player never applies a gain twice.
- `App\Player\Playback` decides, for one listener and one track:
  - **Opus** when there is an encode of the file as it is now. The player
    applies only the difference between the gain now and the gain baked in.
    That is 0 normally, and exact when Essentia has moved it since.
  - **Source** otherwise, at the full gain on the player's side. If the
    track wants an encode it lacks, the choice says `encodePending`, and
    P4b's play queues one.
  - Someone with the `transcode` preference at `"0"` always gets the source.
- **Changed from Echo:** a stream never waits for ffmpeg. Echo encoded inside
  the request when the cache was cold, and a long FLAC could outlast nginx's
  30-second FastCGI timeout. Here the first play of a fresh FLAC streams the
  FLAC, and the encode follows on the queue.
- `App\Http\Sendfile`:
  - With `SENDFILE=nginx`, it answers with `X-Accel-Redirect: /_sendfile/...`.
    Paths are mapped from `LibraryConfig` and `TranscodeConfig`, and each
    segment is URL-encoded.
  - Without it, PHP answers one range per request (206, 416, `If-Range`), at
    most 8 MiB at a time. Hydra's emitter writes a body in one piece
    (SPEC §7), so the range is read into memory.
- `docker/nginx/default.conf`: `internal` aliases for `/music/` and
  `storage/transcode/`, with `nosniff`. A request for `/_sendfile/` from
  outside is a 404.
- **Real run, through nginx:**
  - **MP3:** a ranged request is a 206 with nginx's ETag, Last-Modified,
    `Content-Range` and `private, no-cache`.
  - **FLAC with an encode:** served as `audio/ogg` Opus. With `?v=source` it
    is the FLAC.
  - **Whole file:** without a Range header, the MP3 arrives byte for byte at
    its full size (10,138,901 bytes).
  - **Guests and `/_sendfile/`:** a guest is sent to `/login`, and
    `/_sendfile/` directly is a 404.

## P4b — Now playing and plays ✅

- `POST /player/play/{hash}` (`source` optional) logs a play and answers:
  - `play`: the play's id.
  - `track`: what to show (title, performer and album with their hashes,
    album artist, length, cover URL, colour).
  - `stream`: `src` with its file named, the `variant`, and the `gain` the
    player applies.
  - A track that wants an encode it lacks gets one queued.
- `POST /player/plays/{id}/progress` (`position`, `duration` in ms,
  `ended`) closes that play:
  - A natural end is never a skip.
  - Moving on under 80% of the track is a skip, measured against the
    track's length, else the reported duration, else unknown.
  - The position only grows, so a pagehide report followed by a finish
    becomes a completed play.
  - Another listener's play is a 404.
- `source` must look like `album` or `playlist:<hash>`; anything else is
  stored as null.
- **Changed from Echo:**
  - Writes are POSTs with the CSRF token; Echo used GETs so a rotated token
    could not drop telemetry, and Hydra's token lasts the session.
  - A play is closed by its id, not by "this listener's latest play of this
    hash", which picked the wrong row with a track open in two tabs.
- **Real run:**
  - A FLAC answered with its card, cover and colour, and an Opus stream at
    gain 0.
  - An MP3 answered with a source stream at its tag's −7.34 dB, and that
    `src` streams a 206.
  - Progress at 42 s of 267 s logged a skip, and a POST without the token is
    a 403.

## P4c — The queue ✅

- `App\Player\Queue` is Echo's `PlaylistService` as an immutable value
  over track ids, with its rules intact:
  - Repeat applies only to a natural end: `one` replays, `all` wraps, `off`
    stops. Pressing next or prev always moves, and wraps.
  - Shuffle is a walk dealt with the current track first, so prev is real
    history.
  - Jumping re-deals the walk.
  - A track from outside the queue goes in after the current one.
  - Adding, play-next and removing keep the walk pointing at the same
    tracks, and a walk that no longer fits is dealt again.
  - It is unit-tested without a session.
- `PlayerSession` keeps it in the session, and a first queue takes the
  `default_shuffle` and `default_repeat` preferences. `Player` runs each move:
  close the outgoing play, move the queue, start the next play, answer with
  the state.
- Routes, all under `/player`:
  - `GET` `/player` and `/player/queue` (which adds the cards).
  - `POST` `play/{hash}`, `play/album/{hash}` (`index`) and
    `play/artist/{hash}`.
  - `POST` `next` (`auto`), `prev` and `jump` (`index`).
  - `POST` `queue/add` (`track`, `next`), `queue/remove`, `shuffle` and
    `repeat`.
  - A move carries `from`, `position` and `duration`, which close the play
    being left.
- The state carries `queue.next` with its stream and gain, so the player can
  buffer the next track; Echo's `next_src` and `has_next`.
- **Changed from Echo:**
  - **Retries:** a retried end of track is recognised by its play id, not
    by the hash within eight seconds, so repeat-one on a short track can
    never be mistaken for a retry.
  - **Album order:** an album plays disc by disc; Echo sorted by track
    number alone, which interleaved the discs of a double album.
  - **Artist order:** albums come oldest first, and include tracks the
    artist performs on others' albums; Echo ordered albums by hash.
  - **The session** holds ids, not whole track rows.
  - **A track gone from the library** when the queue reaches it is logged,
    and nothing plays.
- **Left for P5,** each a `replace()` with a different list: radio, stations,
  playlists, liked, search results, collections, Wrapped, and the liked
  queue's mirroring of likes.
- **Real run:**
  - *Crown in the Grave* started at track 1, as Opus.
  - A natural end moved to track 2, and the same end sent again got the
    same answer and no extra play.
  - With shuffle on, the next track was the one `queue.next` had named.
  - The plays logged 186 s completed, and 3 s skipped.

## P4d — Data saver, podcast progress, the playback log ✅

- **Data saver** (the `data_saver` preference, `"1"` for on):
  - It shrinks a lossy file when the file is at least 1.3 times the size of
    its 128k encode. Size is measured from the file, not its tagged bitrate,
    which VBR files misstate.
  - The first play streams the source and queues `EncodeTrack` with
    `shrink`, which records the encode with `needed = 0` and its size.
  - Like Echo, whether the listener is entitled to the encode is decided
    before the cache is looked at, so a lossy track's encode never reaches
    a listener without data saver.
  - Turning encodes off (`transcode = "0"`) outranks it.
  - A shrunk encode with an older gain is kept, and the player makes up the
    difference: a third lossy generation is worse than a gain correction.
  - A retag clears the shrunk encode, as it clears any other.
- **Podcast progress** (`PodcastProgressRepository`, Echo's rules):
  - `touch` makes or refreshes an episode's row when it starts and answers
    where to resume.
  - Position reports only update a row, so a dismissed episode stays
    dismissed.
  - The last 30 seconds or 5% (whichever is longer) count as finished, and
    the row goes.
  - Continue listening starts at 30 seconds in.
  - Routes: `POST /player/podcast/progress` and `/player/podcast/dismiss`.
    Starting an episode needs ListenNotes, which comes in P5.
- **The playback log:**
  - `POST /player/log` takes the player's media and page events: a closed
    list of 26, with clamped numbers, a checked hash and a cleaned note. It
    always answers 204.
  - It is sent with `sendBeacon()`, so the CSRF token rides in the form as
    `_token`.
  - Lines go to the app log, carrying the request id whose access line has
    the IP and user agent. Echo copied both into every line, in a log of its
    own.
- **Real run:**
  - A 327 kbps MP3 (3.1 MB, 75 s) first played from source at −6.36 dB,
    with a shrink encode queued. The worker made a 1.28 MB Opus, and the
    next play was the Opus at gain 0.
  - A `stalled` event landed in the log with its request id, and with only
    the fields allowed.

## P4 exit

The routes have integration tests (`StreamFlowTest`, `PlayerFlowTest`,
`PlayQueueFlowTest`, `PlayerDiagnosticsFlowTest`), and a ranged request
through nginx is a 206. Still open in SPEC §7: the app-wide 120/min rate
limit against a player's requests. It is to be decided with real traffic,
once P6 gives the player a page.

