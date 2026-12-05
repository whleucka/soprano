# P4 — Streaming and the player API

Parent: `SPEC.md` §6. Status: **in progress**, 2026-12-05.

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
| P4c | The queue: play album/artist/track, next/prev, shuffle, repeat | |
| P4d | Podcast progress, the client playback log, data saver | |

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

