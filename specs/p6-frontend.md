# P6: Frontend

Parent: `SPEC.md` §6. Status: **in progress**. Decisions approved 2026-12-06.

P5 gave every page; P4 gave the player's JSON API. P6 joins them: a player
that keeps playing while the listener moves between pages, the play buttons
on every page, the queue page, radio and podcast audio, and a design pass
for desktop and phone.

## What Echo has

- `hx-boost` on the layout: a link or form swaps `#view` only, so the
  `<audio>` outside it keeps playing.
- `player.js` (1180 lines) is re-run in global scope each time the server
  swaps in the player partial, keeping state on `window.__…`. It holds:
  - play, pause, next, previous, seek, volume (kept in localStorage), and the
    lock screen controls (Media Session);
  - ReplayGain through WebAudio for local files;
  - buffering the next track near the end, and an opt-in crossfade;
  - auto-advance with retries that cannot skip a track twice (P4 kept the
    server half);
  - stall recovery, and the playback diagnostics log;
  - radio over HLS (`hls.js`), and podcast resume and progress.
- `playlist.js` and the `/playlist*` routes: the queue as a side panel
  (full screen on a phone).
- `sw.js`, a service worker caching CSS, JS, images and covers, registered
  on the live domain.
- No CSP, so radio and podcast audio loads from anywhere.

## Decisions (approved 2026-12-06)

1. **Navigation stays `hx-boost`.** The layout gets a `#view` region, and
   htmx swaps only that region, along with the title and history. Every
   page already works without JavaScript (P5's whole-page decision), so a
   failed swap is just an ordinary page load.
2. **The player becomes one long-lived module driven by P4's JSON**, not a
   server partial re-run on every track.
   - Echo's `window.__crossfade` and `window.__preload` existed because
     its script restarted on each swap. A module that stays loaded keeps
     that state in ordinary variables.
   - It is written as ES modules in `public/js/player/`, with no build
     step. The decision-making parts are pure functions with `node --test`
     tests: what to do at a track's end, retries, the crossfade curve,
     when to buffer the next track, what counts as a skip. The DOM wiring
     stays thin.
3. **Radio and podcast audio comes from other sites, so the CSP widens for
   audio only:**
   - `media-src 'self' blob: https:`
   - `connect-src 'self' https:` (hls.js fetches the playlist and its
     segments itself)
   - `img-src` stays `'self' data:`, and `script-src` stays nonce-locked.

   Why not a list of hosts: the 91 stations span 22 hosts, and HLS
   playlists redirect and point their segments at other CDNs (Akamai,
   StreamTheWorld), so a list breaks quietly. Podcast audio goes through
   tracking redirects to any host. Proxying through Soprano would hold a
   PHP or nginx connection per listener for hours, and would make the
   server fetch any URL a feed names.

   The cost: script that slipped past the nonce could send data to any
   HTTPS host. The nonce on `script-src` is what stops such a script from
   running in the first place.
4. **`hls.js` is vendored** as one file in `public/js/vendor/`, like htmx
   and Bootstrap (Echo did the same). It runs with its web worker off, so
   no `worker-src blob:` is needed. Safari plays HLS natively and skips it.
5. **No service worker.** Hashed asset names already let browsers keep
   files for a year, and Echo's offline cache was the source of its stale
   pages. Echo's worker is still installed in listeners' browsers on the
   live domain, though, so P6 ships a `/sw.js` that unregisters itself and
   empties its caches. At cutover it replaces Echo's worker.
6. **Bootstrap stays** (decided in P5). The design pass uses the theme from
   Settings › Appearance for light and dark, and moving to Hydra's CSS stays
   a later question.

## Slices

| Slice | What | Needs |
|---|---|---|
| P6a | Shell: `#view` and boost, title and history, theme, the bar the player lives in, the retiring `/sw.js` | none |
| P6b | The music player: play buttons everywhere, controls, Media Session, ReplayGain, play logging, auto-advance, stall recovery, diagnostics | P6a |
| P6c | The queue page; buffering the next track; crossfade | P6b |
| P6d | Radio over HLS and podcast episodes (resume, progress, "just listen"); the CSP change | P6b |
| P6e | Design pass for desktop and phone; keyboard shortcuts; the daily-driver week | the rest |

### P6a: Shell ✅ 2026-12-06

- **Boost:** `#shell` wraps `#view`. `#shell` carries the inherited boost
  (`swap:outerSync select:#view target:#view`) and the inherited nonce, and
  is never swapped. `#view` is the history element, so back and forward
  re-fetch the page and take only its `#view`. `#player` sits outside
  `#shell`.
- **`public/js/shell.js`:**
  - An answer with no `#view` (the sign-in page after the session ends,
    the admin, an error page) becomes a full page load rather than an
    empty screen. A refused POST stays with htmx's error handling.
  - A new page starts at its top; back and forward keep the browser's
    scroll.
- **`App\Http\Middleware\BoostedRedirectMiddleware`** lets a boosted form
  follow its redirect and swap where it lands. Hydra's
  `HtmxRedirectMiddleware` would turn the redirect into a full page load.
  Fragment requests still get Hydra's behaviour.
- **Theme:** the listener's pages wear the Settings › Appearance palette.
- **`public/sw.js`** empties every cache and unregisters, with no fetch
  handler. It replaces Echo's worker at cutover.
- **Checked in headless Chromium on dev (CDP):**
  - A marker on `window` survived boosted links (including a second hop
    from a swapped page), back and forward, a 422 form, and a form that
    redirects.
  - The admin, a 404 and an expired session were full page loads.
  - The console was clean.
  - `/sw.js` removed itself and Echo's cache.
- **Tests:** `ShellLayoutTest` (6), `tests/js/shell.test.mjs` (6),
  `tests/js/sw.test.mjs` (1).
- **For the upstream list:**
  - hx-csp's nonce rewrite matches `hx-nonce=` but not
    `hx-nonce:inherited=`, so an inherited nonce inside a swapped fragment
    keeps the response's value and is refused. That is why the boost sits
    on `#shell`.
  - `HtmxRedirectMiddleware` should pass boosted requests through.

### P6b: Music player ✅ 2026-12-06

- **One `<audio>` for the page's life**, in `#player` outside `#shell`,
  driven by `public/js/player/player.js` (an ES module) from the `/player`
  JSON. Nothing is rebuilt per track, so no state hangs on `window`
  (`window.SopranoPlayer` is a read-only handle for debugging).
- **`.js`, not `.mjs`:** nginx serves `.mjs` as `application/octet-stream`,
  which a browser refuses as a module, and changing `docker/` needs asking.
  Node reads the `.js` as ESM by its syntax.
- **Decisions in `public/js/player/logic.js`**, tested by
  `tests/js/player-logic.test.mjs` (13):
  - `Advance`: the end-of-track move, retried at 4 s up to 3 times, a slow
    answer waited for once before it is raced, recovered on `visible`,
    `resume`, `pageshow`, `focus` and the 5 s watchdog with a fresh budget.
    `Player::move` answers a retry naming the same play with the first
    answer, so a retry cannot skip a track.
  - `stallVerdict`: a playhead that neither moves nor buffers for 8 s is
    loaded again from where it was, up to 3 times per stall.
  - `levels`: a ReplayGain cut rides on the element's volume; only a boost
    wires WebAudio, because an element routed through a suspended
    AudioContext plays silent, which phones do on their own. (iOS ignores
    `volume`, so a cut is lost there.)
  - `LogBudget` and `logFields`: the diagnostics log, 300 lines a page and
    bursts collapsed, in `ClientLog`'s field names, sent by `sendBeacon`
    with `_token`.
- **Play buttons:** every track list (`partials/library/tracks`) remembers
  itself in the session (`App\Player\Listings`, the last 12, keyed by a
  hash of the list) and each row's button posts to
  `POST /player/play/list/{token}` with its `index`. One route covers an
  album, an artist's top tracks, a playlist, Liked, a station, artist radio,
  Random by seed, search, browse, the home rows and Wrapped's top tracks,
  each with its own `source` (`album:{hash}`, `station:{slug}`, …). A token
  this session was not shown is a 404, and the player reloads the page.
- **The state's `now.track.liked`** is asked on every answer, so the bar's
  heart follows a heart pressed on a page.
- **Counting:** the outgoing play's position goes with every move; progress
  is reported on pause, every 30 s, and by beacon on `pagehide`; the end of
  the queue reports `ended`.
- **On load** the bar shows the session's track, paused, with
  `preload="metadata"`: a reload never starts music or fetches the stream.
- **Checked in headless Chromium on dev:**
  - A row's button played from that row, and the row was marked.
  - Music kept playing across a boosted link, and back.
  - A natural end moved on (`skipped 0`); next, previous and restart worked
    (skips counted).
  - The heart, pause, a volume kept in `localStorage`, Wrapped's buttons,
    and the restore after a reload all worked.
  - The diagnostics reached `soprano.log`, and the console was clean.
- **Tests:** `PlayButtonsFlowTest` (5), and the Wrapped flow asserts its
  buttons.
- **Still to come:** radio stations and podcast episodes play in P6d.

### P6c: Queue page, buffering, crossfade ✅ 2026-12-06

- **Two `<audio>` elements take turns** (`data-deck`). The one playing is
  the player's `audio`; the other is idle, buffering, or fading out. Echo's
  `window.__preload` / `window.__crossfade` machinery existed because the
  player was rebuilt every track; here no element is ever replaced, so a
  fade is two elements playing and nothing has to survive a swap.
- **Buffering:** inside the last 45 s (`PRELOAD_SEC`) the idle deck loads
  `queue.next.src`. When the next play's source is what it holds, the
  player moves to that deck and the old one lets go of its source
  (`preload-adopted` in the log). Repeat one never buffers: it is the same
  file.
- **Crossfade** (Settings › Player; the state now carries `crossfade`):
  - Both decks are wired into WebAudio, each on its own gain node, only
    when it is on. That is the risk P6b avoided, so it stays opt-in.
  - In the last 6 s of a track of at least 12 s, with the context running,
    the early move to the next track is sent through `Advance` (`auto=1`,
    the same request a natural end sends).
  - When the answer lands, the next track starts on the other deck.
    Equal-power curves (`fadeCurve`, 24 straight segments) take each deck
    to its own ReplayGain over what is left of the outgoing track.
  - If the answer has not come with a second of tail left (`handoffWait`),
    the fade is called off (`crossfade-stalled`), and the outgoing track's
    own end moves on the ordinary way. `Player::move` answers the repeat
    with the first answer.
  - A pause, or any other move, mid-fade ends it at once.
- **Queue page `/queue`** (nav: Queue):
  - Now playing, Up next in playing order (the shuffle walk;
    `Queue::around`, the next 200), and Earlier (the last 50).
  - Jump, remove, shuffle, repeat, and Clear the rest
    (`POST /player/queue/clear`, `Queue::keepCurrent`).
  - The list redraws itself on `soprano:queue`, which the player sends
    after every answer.
- **Every track row** has Play next / Add to queue. Adding with nothing
  playing plays it; adding while sat at the end of the queue carries on
  into it.
- **Checked in headless Chromium on dev:**
  - Buffered with 40 s left (readyState 4), and moved onto it at the end.
  - Queue page: jump redrew in place without scrolling; remove, shuffle and
    clear worked.
  - With crossfade on, both decks played together mid-fade, then the old
    one was released; a manual next afterwards was clean.
  - The faded-from play counted complete, the others as skips; the
    console was clean.
- **Tests:** `QueuePageFlowTest` (6), `QueueTest` (+2), node (+4).

### P6d: Radio and podcasts, and the CSP ✅ 2026-12-06

- **The CSP widened for audio only**, as decided:
  - `media-src 'self' blob: https:`
  - `connect-src 'self' https:`
  - `img-src` and `script-src` are unchanged, and `RemotePlayFlowTest` pins
    all four.
- **A third `<audio data-remote>`** plays radio and episodes. Crossfade
  wires both music decks into WebAudio for good, and audio from another
  site routed that way plays silent, so remote audio never shares one.
- **Radio** (`POST /player/play/radio/{hash}`): all 91 stations are HTTPS
  HLS.
  - `hls.js` 1.7.4 (light build) is vendored as
    `public/js/vendor/hls.light.min.js`. It came from the npm tarball,
    checked against the registry's sha512, and is named `.js` for nginx.
    It is loaded by `import()` only when a station needs it.
  - It runs with its worker off. Its ID3/emsg metadata cues are off too:
    their `<track>` loads `data:,WEBVTT`, which the CSP refuses, and
    nothing shows song titles yet (a possible later feature).
  - Native HLS is used on Apple browsers only, where it keeps playing with
    the screen off. Chromium answers "maybe" to `canPlayType` and then
    fails the stream with error 4 (the diagnostics showed it). If native
    still fails that way, the player falls back to hls.js.
  - A station that ends, errors or stalls reconnects up to 5 times, waiting
    2, 4, 8… seconds.
  - The bar shows it live (no seek), with no heart and no next or previous.
- **Episodes** (`POST /player/play/episode/{id}`, and Echo's "just listen"
  at `POST /player/just-listen`; under `/play/` it would be taken for a
  track hash):
  - ListenNotes `/episodes/{id}` (cached an hour) and `/just_listen` (never
    cached).
  - `http://` audio is asked for over `https://`.
  - Starting an episode puts it in Continue listening.
  - Progress is reported every 15 s, on pause, by beacon on `pagehide`, and
    at the end; the server dismisses a finished episode.
  - The state takes the resume point from the saved progress on every
    answer. The session's copy dates from the start, so a reload went back
    to 0 until this was fixed.
  - ListenNotes off or down is a 503, and the button says so.
- **Either one lets go of the music queue**, as Echo did, so next and
  previous have nothing to move to. A radio play is not a track play.
- **Buttons:**
  - each station on `/radio`, and Favourite radio on home (a button on the
    card, beside its link);
  - each episode on a show's page, and Continue listening (home and
    `/podcasts`);
  - "Just listen" on `/podcasts`.
- **Checked in headless Chromium on dev, against a real station and real
  ListenNotes:**
  - A track, then a station through hls.js; pause and resume.
  - Just listen; pause at 95 s; reload; resume at 96 s.
  - Back to a track.
  - No CSP blocks, and a clean console.
- **Tests:** `RemotePlayFlowTest` (8).

### Play buttons

P4 starts a queue from a track, an album or an artist. P6b adds the rest of
what Echo could play:
- a playlist (and Liked, which is virtual);
- a station, artist radio, a made-for-you mix, and Random by its seed;
- a search's results;
- Wrapped's top tracks;
- a radio station, and a podcast episode.

Each stays a `POST` with CSRF, and answers the queue as JSON.

### P6e: the design pass (decided 2026-12-06)

The user shared screenshots of Echo on desktop and phone (Pixel 10,
412×924). Decisions:

- **Echo's layout, cleaned up.**
  - Carried over:
    - the left sidebar on desktop: nav, then New playlist, Liked, Random,
      and the playlists by name;
    - the search box across the top ("What do you want to play?"), with
      the account menu and a queue toggle;
    - pages in a rounded panel;
    - the queue as a right-hand panel on desktop and its own screen on a
      phone (now playing, large, with play/shuffle/repeat/clear, then the
      list);
    - Echo's bottom bar;
    - track rows: heart, thumbnail, title over artist, length, menu;
    - home's sideways-scrolling rows, with who played what and when, and
      Artist Radio circles;
    - Search's coloured genre tiles;
    - radio and podcast grids with a heart on each;
    - page headers: coloured icon, dotted rule, count.
  - Cleaned up, where Echo could be better:
    - one menu per row: play next, add to queue, add to playlist, go to
      album or artist;
    - on a phone, a tap on the bar opens a full-screen now-playing view;
    - no volume slider on a phone, where the hardware buttons do it;
    - shuffle and repeat on the desktop bar;
    - keyboard shortcuts.
- **A dark default.** `Themes::FALLBACK` becomes graphite, matched to
  Echo's near-black panels. The other palettes stay a choice under
  Settings › Appearance.
- **Planned for later: player themes, chosen from the profile**
  (Settings › Player, where `/profile` now leads). P6e builds for it
  without building it:
  - Every colour comes from a theme token; `ThemeContractTest` already
    refuses a hardcoded one.
  - The player's own pieces (bar, queue panel, track rows, now-playing
    view, sliders, play button) read their own tokens (`--player-*`),
    which default to the palette's.
  - The shell carries `data-player-theme`, so a player theme is one
    stylesheet that restyles those pieces and changes no template and no
    script. Echo's look is the first, and the default.

## Open with P6

- **The rate limit:** 120 requests a minute app-wide, against a player's
  requests (from P4). Measured during the daily-driver week.
- **Real data for the week**, decided 2026-12-06: a fresh account against
  the full library synced on dev. The importer stays in P8.
