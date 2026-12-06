# P5: Controllers

Parent: `SPEC.md` §6. Status: **in progress**, started 2026-12-05.

Echo has 14 listener-facing controllers and about 90 routes (`Soprano/*`,
`Api/StatusController`). P5 gives each route a new one, or a written reason
it is gone. The pages are on Bootstrap (§9.2). Echo's player, queue page and
sidebar are P6.

## Decisions (approved 2026-12-05)

1. **Whole pages, not HTMX fragments.** Echo builds a page from small GET
   fragments (`/album/{hash}/actions`, `/like`, `/tracks`, sixteen `/home/*`
   rails) that HTMX loads and reloads with `HX-Trigger` events. Here each
   page renders in one request. P6 decides where HTMX swaps a part of it
   back in. Most fragment routes are folded into their page, and the route
   ledger says so.
2. **A change is a POST.** Echo likes, toggles, removes and deletes with
   GETs, which a link preview or prefetch can fire. Here every change is a
   POST with CSRF:
   - From a form, it redirects back (POST, then redirect, then GET).
   - From the player's `fetch`, it answers JSON, as P4's `/player/*` does.
3. **Liking an album or artist likes its tracks**, as in Echo:
   - Its heart is filled only when every track is liked.
   - There is no `album_likes` or `artist_likes` table.
   - Echo's "liked" playlist sync with the live queue (`syncLiked`) waits
     for P6's player.
4. **The paths stay Echo's** where the page stays: `/album/{hash}`,
   `/artist/{hash}`, `/track/{hash}`, `/search`, `/playlists/{hash}`,
   `/invite/{token}`, `/radio`, `/podcasts/{hash}`, `/wrapped/{year}`. Old
   bookmarks and shared invite links keep working.
5. **The profile becomes the skeleton's settings.** Echo's `/profile`
   player defaults (shuffle, repeat, crossfade, data saver, transcode) go on
   a settings tab over `user_preferences`. Account deletion is the
   skeleton's. `/profile` redirects to it.
6. **Podcast search keeps ListenNotes**, through `hydrakit/http-client`, and
   caches answers as Echo did, since the free tier allows 30 searches a
   month:
   - The key goes in `.env` as `LISTENNOTES_KEY`.
   - With no key, podcast search says it is off, rather than calling
     ListenNotes' mock server as Echo did.

## Slices

| Slice | What | Needs |
|---|---|---|
| P5a | Layout shell; album, artist and track pages; likes; covers | none |
| P5b | Home and its rails; search; browse by genre and decade | P5a |
| P5c | Playlists: create, rename, delete, tracks, collaborators, invites, leave | P5a |
| P5d | Mixes and radio: made-for-you, auto-playlists, stations, artist radio, internet radio and its likes | P5b, track_features |
| P5e | Podcasts: search, best of, show, episodes, likes, in progress | P5a |
| P5f | Profile becomes settings; wrapped; API status; the old auth goes; the ledger closes | the rest |

Each slice lands as its own commit with integration tests and `composer qa`,
as in P4.

### P5a: Library pages and likes ✅ 2026-12-05

- **Layout:** `layouts/app` extends `layouts/base` with a Bootstrap navbar
  and the account menu (Settings, Admin for an admin, Sign out). The nav
  links only to pages that exist; each slice adds its own. The public front
  page, and signing in landing on `/admin`, change with `/home` in P5b.
- **Pages** (`LibraryController`), each one request:
  - **Album:** cover, artist link, year, track count, running time, and the
    tracks by disc then number, with a heading per disc when there are
    several. On a compilation each track names its performer.
  - **Artist:** picture, stats (albums, tracks performed, running time),
    most played (the top 10 by everyone's finished, unskipped plays), their
    albums newest first, then the albums they appear on.
  - **Track:** artist, album, year, length and lyrics. Plain lyrics are
    shown, or synced ones without timestamps, or why there are none.
- **Hearts:**
  - `POST /track/{hash}/like`, `/album/{hash}/like`, `/artist/{hash}/like`,
    with CSRF, through `TrackLikeRepository::toggle()`. A part-liked album
    fills up first. A like that was already there keeps its `created_at`,
    which "recently liked" will order by.
  - An artist's heart takes the tracks they perform, as Echo's did, not a
    compilation they are only the album artist of.
  - A form goes back to `back`, only when it is a path on this site; asked
    for JSON, the answer is `{"liked": bool}`.
- **Covers and pictures:** the public disk's URL through the shared
  `App\View\Media`, or a drawn, labelled square. Sizes and `srcset` stay P6's.
- **Not here:** the play buttons. They POST to the player API, which answers
  JSON, and until P6's player there is nothing to play into: a click would
  show the JSON. They come with the player.
- **Tests:** `LibraryFlowTest` (16: guests, 404s, each page, disc order,
  compilations, most played, lyrics, every heart, one listener's hearts not
  another's, escaping, the `back` path), `LocalPathTest`, `MediaTest`.
- **Real run, through nginx** on the dev library, as a throwaway user since
  deleted: the album, artist and track pages answer 200, the cover is
  served, the album heart likes its 17 tracks, and a POST without the CSRF
  token is a 403.

### P5b: Home and search ✅ 2026-12-06

- **Front door:** `/` is a public page with "Sign in" for a guest, and
  sends a listener to `/home`. Signing in, and passing two-factor, land on
  `/home` (`HomeController::PATH`); the admin is a menu item. The skeleton's
  live-update box is off the page; its `/stream/demo` fragment and
  `broadcast:demo` stay until P6's live parts replace them.
- **Home** (`ListeningRepository`): recently added (albums), recently
  played (the household's last week, one row per track at its latest play,
  with who played it; skips count), top this month, recently liked, top
  played, and rediscover (played through 3+ times, untouched for 30 days, a
  recent skip being a touch). Ten rows each, an empty section left out;
  each heading links to `/home/{section}` with up to 200. Continue
  listening and favourite radio come with P5e and P5d.
- **Search text:** `App\Library\SearchText` lower-cases, takes accents off
  (intl's Latin-ASCII) and makes punctuation single spaces. Migration
  `20261206_000000` adds `tracks.search_title`, `albums.search_title` and
  `artists.search_name`; the repositories write them with each row, and
  `SearchIndex` fills any still null on every sync tick (the dev library
  was caught up on the first one: 105 rows).
- **Search** (`SearchRepository`): `/search?q=` in the URL, so it can be
  bookmarked. Artists (12), albums (12), tracks (100; a band's name finds
  their tracks); equal, then starts with, then a word starts with, then
  contains. A query is normalised the same way, so it carries no LIKE
  wildcard.
- **Browse:** `/search` with no query lists genres (albums with one, the
  most used first) and decades by album year. Echo's query-string shape is
  kept, `/search/genre?genre=` and `/search/decade?decade=`, since a genre
  can hold a slash. Up to 500 tracks each. Echo also put an album titled
  "90s Hits" in the 1990s; a year tag does that now.
- **Tests:** `HomeFlowTest` (9), `SearchFlowTest` (12), `SearchTextTest`.
  Skeleton tests that expected `/admin` after signing in now expect
  `/home`.
- **Real run, through nginx** on the dev library, as a throwaway user since
  deleted: the front door, sign-in to `/home`, each section, search by name
  in any case, browse, a genre and a decade.

### P5c: Playlists ✅ 2026-12-05

- **Pages:** `/playlists` lists "Liked" and the listener's own and joined
  playlists, the most recently changed first. `/playlists/{hash}` shows one
  with the controls for the role it is seen in: an owner renames, deletes
  and shares; a member leaves. `/playlists/liked` is the likes as a
  playlist, newest first. Anyone else's playlist is a 404, as in Echo.
- **Adding:** Echo's picker modal is the page `/playlists/add?src=&ref=`
  (src is track, album or artist), reached from a + on every track row and
  an "Add to playlist" on the album and artist pages. Each playlist says
  whether it holds them; a click adds what is missing, or takes them all off
  when it holds them all (Echo's toggle), and goes back. "Or a new playlist"
  creates one starting with them.
- **Changes** (all POST, CSRF, redirect back): `/playlists` (create),
  `/{hash}/rename`, `/{hash}/delete`, `/{hash}/tracks` (the picker's
  toggle), `/{hash}/remove`, `/{hash}/invite` (a new link), `/{hash}/invite/off`,
  `/{hash}/members/remove`, `/{hash}/leave`. The name field is `title`: a
  field called `name` shadows `form.name` (AppViewsTest).
- **Abilities:** `EditPlaylistTracks` (owner and members) and
  `ManagePlaylist` (the owner, never on a generated mix); a refusal is a 403,
  since the member can see the playlist.
- **Invites:** `/invite/{token}` shows the playlist, its owner and its size
  with a Join button. The owner or a member goes straight to the playlist; a
  dead or malformed token gets "This invitation has ended" (404). A guest is
  sent to sign in and brought back to the link afterwards (`App\Auth\Intended`,
  which the password and two-factor steps both read).
- **Left for later:** Echo's virtual "Random" playlist and the generated
  mixes' list are P5d's; generated mixes already show, unmanageable, at their
  hash. Play buttons are P6.
- **Tests:** `PlaylistFlowTest` (22): each change, each refused for someone
  without the right, the picker's counts, the invite round trip and its
  three other answers, the guest's return, and Liked.
### P5d: Mixes and radio ✅ 2026-12-05

- **`src/Mixes`:** Echo's `MixService`, `AutoPlaylistService` and
  `StationService`, ported.
  - `Affinity`: a listener's score per track (likes +3, plays decayed over
    90 days, skips −2).
  - `Dealer`: weighted sampling for the stations, ranking with jitter for
    artist radio, both with a per-artist cap. The randomness is the
    container's `Randomizer`, which tests seed.
  - `Stations`: Echo's ten, thresholds and all.
  - `ArtistRadio`: genre-gated neighbours. Co-occurrence now counts only
    playlists the listener made, not the generated mixes, which only echo
    their plays.
  - `AutoPlaylists`: the six made-for-you slots, rebuilt in place by
    `GenerateMixes` at 04:15. The morning and evening mixes read the
    listener's own timezone; Echo's read the server's.
  - `RandomPlaylist`: a seeded shuffle.
- **Portable:** RAND, EXP, DATEDIFF, REGEXP, HOUR, INTERVAL and
  PERCENTILE_CONT became PHP or plain SQL. All of it is tested on sqlite,
  so no `mariadb` group was needed. The builders were also run by hand
  against the dev MariaDB.
- **Measured** on a synthetic 30,000-track library with 20,000 plays:
  - a station deal takes about 290 ms, artist radio 90 ms, and Random 15 ms;
  - the six nightly mixes take 0.6 s per listener;
  - counting every station's pool takes 0.57 s and is cached for 6 hours
    (Echo cached it for 1).
  - Deals stay on demand; only the made-for-you mixes are built ahead.
- **Pages:**
  - `/stations/{slug}` and `/artist/{hash}/radio` show a fresh deal with
    "Deal again". In Echo a click went straight to the queue; P6 adds play.
  - `/playlists/random?seed=` takes its seed from the address, where Echo
    kept it in the session; without one, it redirects to a fresh seed.
  - `/radio` lists the stations, liked first, then by country.
    `POST /radio/{hash}/like` answers as the library hearts do
    (`Controller::answerLike`).
  - Home gains Stations (the right-now pick, by the listener's clock),
    Made for you, Artist radio and Favourite radio.
- **Station covers** (decided 2026-12-05: copy them, don't widen the CSP):
  - Each station's cover lives on its own site, which `img-src 'self'`
    refuses.
  - `QueueMissingStationCovers` (04:45) queues a `FetchStationCover` job
    for each cover not yet tried. The job copies the cover to the public
    disk, into `radio_stations.image` (migration
    `20261206_020146_add_image_to_radio_stations`).
  - A listener's browser never asks a station's site for anything.
  - A cover that is gone or isn't an image is recorded as a miss and shows
    an icon; a server error is retried by the queue.
  - Playing the streams themselves will raise the same question for
    `media-src` in P6.
- **Left for later:** Echo's `soprano:stations` tuning report is not
  ported. Playing is P6.
- **Tests:** `MixesFlowTest` (13) and `FetchStationCoverTest` (5), plus
  unit tests for the dealer, the stations' thresholds, filters and hours,
  and the genre family (17).
### P5e: Podcasts ✅ 2026-12-05

- **ListenNotes** (`App\Podcasts\ListenNotes`) talks to API v2 directly
  through `hydrakit/http-client`; Echo used ListenNotes' SDK.
  - The key goes in an `X-ListenAPI-Key` header and is never logged.
  - Only good answers are cached: searches for 10 minutes, shows and best
    of for an hour, genres for a week.
  - With no `LISTENNOTES_KEY`, nothing is asked and the pages say podcast
    search is off. Echo called the mock server instead.
  - Each failure gets its own 503 message: quota spent (429), key refused
    (401/403), and down (no answer, 5xx, or not JSON).
  - The free plan's 30-result search limit ends the "More" links.
- **Pages:**
  - `/podcasts` has the search, genres for best of, Continue listening
    (with dismiss) and your liked shows.
  - `/podcasts/search?q=&offset=` and `/podcasts/best?genre=&page=` page
    on with a link, where Echo's htmx appended.
  - `/podcasts/{hash}?next=` shows a show and its episodes, each with a
    progress bar, and "Older episodes".
  - `POST /podcasts/{hash}/like` keeps a snapshot in `podcasts` (Echo did
    the same), so liked shows, and a liked show's page, still draw when
    ListenNotes is off or down. Unliking needs no API call.
  - `POST /podcasts/progress/{episode}/dismiss` redirects back, for the
    pages. P4's `/podcast/dismiss` stays for the player.
  - Home gains Continue listening and Your podcasts.
- **Artwork** (`App\Podcasts\Artwork`) follows the covers decision: the
  browser never asks another site for a picture.
  - Search results are too many and too short-lived to copy to disk, so a
    page's picture goes through `/podcasts/art/{token}`, fetched here and
    cached for a week.
  - It is not an open proxy. The token is the address signed with
    `APP_KEY`, the host must be on listennotes.com over HTTPS, and only
    JPEG, PNG, GIF and WebP are served (an SVG could carry script).
- **Left for later:** playing an episode, and Echo's "just listen", are P6.
- **Tests:** `PodcastFlowTest` (14). It scripts ListenNotes with
  `FakeClient`, and checks that a second search is answered from the cache,
  as is a second picture.
### P5f: Settings, wrapped, status, cleanup ✅ 2026-12-06

- **Settings:** the settings module has a Player screen
  (`/admin/settings/player`) with Echo's five profile switches: shuffle and
  repeat for a new queue, crossfade, Opus for lossless, data saver.
  - They are kept as preferences under the keys P4 already reads
    (`App\Player\PlayerSettings`).
  - Saving applies shuffle and repeat to the queue this browser is
    playing, as Echo did. Shuffle is only redealt when it changes.
  - `/profile` redirects there with a 301.
- **Wrapped:** `/wrapped` (this year, or last year all January) and
  `/wrapped/{year}`, back to 2000 (`App\Listening\Wrapped`).
  - Echo's `MONTH()`, `HOUR()` and `DATE()` are gone. The year's plays are
    fetched once and counted in PHP in the listener's timezone, and the year
    starts at their midnight. So the SQL is portable, and a play at 1 am in
    Halifax counts as night, not as 4 am on the server's clock.
  - 20,000 plays take 0.48 s on dev MariaDB.
  - Echo's profile stats are the page's "All time" foot, and year links
    run from the first play to now.
  - Home shows a banner from December 15 to January 15, as Echo did.
  - "Play your top tracks" plays, so it is P6.
- **API status:** `GET /api/v1/status` sits beside `/api/v1/me`, behind the
  same token auth.
  - It answers `{status, timestamp, checks}`, where `checks` covers the
    database, cache, SSE hub and scheduler.
  - It is 503 when any check is down. Why it is down goes to the log, as
    with `/up`.
  - The scheduler is down when nothing has run for 5 minutes. The queue
    worker runs, and is logged, every minute.
- **Old auth:** the skeleton's sign-in is the only one. Compared with Echo's:
  - Echo throttled sign-in to 10 a minute; the skeleton allows 5 in 10
    minutes per username and IP, and has two-factor and sign-in records.
  - **Not carried over, decided 2026-12-06:** listeners signing themselves
    up. Echo had `/register` (username of 3+ characters, password of 4+,
    behind `CLIENT_REGISTER_ENABLED`). Accounts are made with
    `./hydra make:user` or in the admin. Registration may come back as a
    feature later.
  - **Deleting your own account** came back (decided 2026-12-06) as a row
    on Settings › Account, where Echo had `POST /profile/delete`.
    - It needs your password, and the only admin cannot delete themselves.
    - `App\Auth\AccountDeletion` deletes what is the account's. Plays stay
      with no name on them, and so do the request log and the audit.
    - It is written out rather than left to the foreign keys, so it is the
      same on SQLite, and a test fails when a table with a `user_id` is not
      in its lists.
- **Tests:** `WrappedFlowTest` (5) and `WrappedTest` (6),
  `PlayerSettingsFlowTest` (4), `StatusFlowTest` (4), and
  `AccountDeletionFlowTest` (4).
- **Exit:** every Echo route has a row below, and every controller has an
  integration test.

## Out of P5

| What | Phase |
|---|---|
| The persistent player, the queue page (`/playlist*`), the sidebar | P6 |
| HTMX swaps and events (`HX-Trigger`), the service worker | P6 |
| Image sizes and `srcset` for covers | P6 |
| Admin modules over the library | P7 |

## Appendix: route ledger

Every Echo route is listed here with its new route, or the reason it is gone.
The rows are filled in as each slice lands.

| Echo route | Now | Slice |
|---|---|---|
| `GET /album/{hash}` | `GET /album/{hash}` | P5a |
| `GET /album/{hash}/actions` | Folded into the album page | P5a |
| `GET /album/{hash}/like` | Folded into the album page (the heart's state) | P5a |
| `GET /album/{hash}/like-toggle` | `POST /album/{hash}/like` | P5a |
| `GET /album/{hash}/tracks` | Folded into the album page | P5a |
| `GET /artist/{hash}` | `GET /artist/{hash}` | P5a |
| `GET /artist/{hash}/actions` | Folded into the artist page | P5a |
| `GET /artist/{hash}/like` | Folded into the artist page | P5a |
| `GET /artist/{hash}/like-toggle` | `POST /artist/{hash}/like` | P5a |
| `GET /artist/{hash}/discography` | Folded into the artist page | P5a |
| `GET /artist/{hash}/top-tracks` | Folded into the artist page | P5a |
| `GET /track/{hash}` | `GET /track/{hash}` | P5a |
| `GET /track/{hash}/actions` | Folded into the track page | P5a |
| `GET /track/{hash}/like` | Folded into the track page and every track list | P5a |
| `GET /track/{hash}/like-toggle` | `POST /track/{hash}/like` | P5a |
| `GET /` | `GET /`: the front door, or to `/home` | P5b |
| `GET /home` | `GET /home` | P5b |
| `GET /home/recently-added` | A section of `/home`, whole at `/home/recently-added` | P5b |
| `GET /home/recently-played` | A section of `/home`, whole at `/home/recently-played` | P5b |
| `GET /home/top-played` | A section of `/home`, whole at `/home/top-played` | P5b |
| `GET /home/top-played-month` | A section of `/home`, whole at `/home/top-played-month` | P5b |
| `GET /home/recently-liked` | A section of `/home`, whole at `/home/recently-liked` | P5b |
| `GET /home/rediscover` | A section of `/home`, whole at `/home/rediscover` | P5b |
| `GET /search` | `GET /search` (browse) and `GET /search?q=` (results) | P5b |
| `GET /search/feed/{feed}` | `GET /home/{section}` | P5b |
| `GET /search/genre` | `GET /search/genre?genre=` | P5b |
| `GET /search/decade` | `GET /search/decade?decade=` | P5b |
| `GET /search/browse` | Folded into `GET /search` | P5b |
| `GET /search/results` | Folded into `GET /search?q=` | P5b |
| `GET /search/hero`, `/search/top` | Folded into the search page | P5b |
| `GET /search/clear` | Gone: the search is in the URL, not the session | P5b |
| `GET /playlists` | `GET /playlists` | P5c |
| `GET /playlists/load` | Folded into `GET /playlists` | P5c |
| `GET /playlists/{hash}` | `GET /playlists/{hash}`; `liked` is `GET /playlists/liked`; `random` is P5d's | P5c |
| `GET /playlists/{hash}/actions` | Folded into the playlist page | P5c |
| `GET /playlists/{hash}/tracks` | Folded into the playlist page | P5c |
| `GET /playlists/modal` | `GET /playlists/add?src=&ref=` | P5c |
| `GET /playlists/{hash}/toggle` | `POST /playlists/{hash}/tracks` | P5c |
| `GET /playlists/{hash}/remove/{trackHash}` | `POST /playlists/{hash}/remove` | P5c |
| `POST /playlists` | `POST /playlists` | P5c |
| `GET /playlists/{hash}/rename` | Folded into the playlist page | P5c |
| `POST /playlists/{hash}/rename` | `POST /playlists/{hash}/rename` | P5c |
| `GET /playlists/{hash}/delete` | `POST /playlists/{hash}/delete` | P5c |
| `GET /playlists/{hash}/collaborators` | Folded into the playlist page (its Sharing section) | P5c |
| `POST /playlists/{hash}/invite` | `POST /playlists/{hash}/invite` | P5c |
| `POST /playlists/{hash}/invite/disable` | `POST /playlists/{hash}/invite/off` | P5c |
| `POST /playlists/{hash}/members/{uuid}/remove` | `POST /playlists/{hash}/members/remove` | P5c |
| `POST /playlists/{hash}/leave` | `POST /playlists/{hash}/leave` | P5c |
| `GET /invite/{token}` | `GET /invite/{token}` | P5c |
| `POST /invite/{token}` | `POST /invite/{token}` | P5c |
| `GET /home/stations` | A section of `/home`; each station at `GET /stations/{slug}` | P5d |
| `GET /home/artist-radio` | A section of `/home`; each at `GET /artist/{hash}/radio` | P5d |
| `GET /home/made-for-you` | A section of `/home`; each mix at `GET /playlists/{hash}` | P5d |
| `GET /home/favourite-radio` | A section of `/home` | P5d |
| `GET /radio` | `GET /radio` | P5d |
| `GET /radio/stations` | Folded into `GET /radio` | P5d |
| `GET /radio/{hash}/like` | Folded into `GET /radio` (the heart's state) | P5d |
| `GET /radio/{hash}/like-toggle` | `POST /radio/{hash}/like` | P5d |
| `GET /playlists/random` | `GET /playlists/random?seed=` | P5d |
| `GET /podcasts` | `GET /podcasts` | P5e |
| `GET /podcasts/search` | `GET /podcasts/search?q=&offset=` | P5e |
| `GET /podcasts/best` | `GET /podcasts/best?genre=&page=` | P5e |
| `GET /podcasts/liked` | Folded into `GET /podcasts` | P5e |
| `GET /podcasts/in-progress` | Folded into `GET /podcasts` | P5e |
| `GET /podcasts/progress/{episodeId}/dismiss` | `POST /podcasts/progress/{episode}/dismiss` | P5e |
| `GET /podcasts/{hash}` | `GET /podcasts/{hash}` | P5e |
| `GET /podcasts/{hash}/episodes` | `GET /podcasts/{hash}?next=` | P5e |
| `GET /podcasts/{hash}/like` | Folded into the show page (the heart's state) | P5e |
| `GET /podcasts/{hash}/like-toggle` | `POST /podcasts/{hash}/like` | P5e |
| `GET /home/my-podcasts` | A section of `/home` | P5e |
| `GET /home/continue-listening` | A section of `/home` | P5e |
| `GET /profile` | `GET /profile`: 301 to `/admin/settings/player` | P5f |
| `POST /profile/settings` | `POST /admin/settings/player` | P5f |
| `POST /profile/delete` | `POST /admin/settings/account` (`intent=delete`) | P5f |
| `GET /wrapped` | `GET /wrapped` | P5f |
| `GET /wrapped/{year}` | `GET /wrapped/{year}` | P5f |
| `GET /api/v1/status` | `GET /api/v1/status` | P5f |
| `GET /sign-in`, `POST /sign-in` | `GET /login`, `POST /login` (the skeleton's) | P5f |
| `POST /sign-out` | `POST /logout` (the skeleton's) | P5f |
| `GET /register`, `POST /register` | Gone: accounts are made with `./hydra make:user` or in the admin; registration may return as a feature | P5f |
| `GET /forgot-password`, `POST /forgot-password`, `GET /password-reset`, `POST /password-reset` | The skeleton's password reset | P5f |
| `GET /admin`, `/admin/*`: modules, dashboard widgets, health, audit, sidebar, theme | The Hydra admin; the library's modules are P7 | P7 |
| `GET /player`, `GET /player/*`: play, next, previous, progress, stream, client log | P4's player endpoints; the page and the rest are P6 | P6 |
| `GET /player/play/wrapped/{year}` | "Play your top tracks" | P6 |
| `GET /playlist`, `GET /playlist/*`: the queue, now playing, shuffle, repeat | The queue page | P6 |
| `GET /benchmark/*` | Gone: Echo's framework benchmarks | P5f |
| `GET /_debug/profiler`, `GET /_debug/profiler/{id}` | Gone: Echo's debug profiler | P5f |
