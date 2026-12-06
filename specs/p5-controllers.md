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

### P5c: Playlists

- **Pages:** `/playlists` lists the listener's own playlists and the ones
  shared with them. `/playlists/{hash}` shows one, with the role it is seen
  in: owner or member.
- **Changes** (all POST):
  - create, rename, delete
  - add or remove a track (Echo's `/toggle` and `/remove/{trackHash}`)
  - turn the invite link on or off
  - remove a member, leave
- **Abilities:** `EditPlaylist` (the owner, and members for tracks only) and
  `ManagePlaylist` (the owner only), as P7's admin will want them too.
- **Invites:**
  - `/invite/{token}` shows the playlist and an accept button.
  - Accepting makes the listener a member.
  - The owner, an existing member, and a dead token each get their own
    answer.
- **Tests:** a flow per change, each refused for someone without the right,
  and the invite round trip.

### P5d: Mixes and radio

- **Ports:** Echo's `MixService`, `AutoPlaylistService` and
  `StationService`, about 1,300 lines, moved to `src/Mixes` with unit
  tests on fixed rows:
  - made for you
  - the per-user auto-playlists in `playlists.slot`
  - feature-based stations
  - artist radio
- **Building:** mixes are built by a scheduled task, not on page load, if
  Echo's timings say they are slow. I'll measure before choosing.
- **Radio:** `/radio` lists the seeded internet stations, with likes
  (`radio_station_likes`).
- **Tests:**
  - **MariaDB-only SQL:** `RAND()` and `DAYOFWEEK` become portable SQL or
    PHP, so they are tested on SQLite.
  - **The `mariadb` group:** gets what can't be made portable.

### P5e: Podcasts

- **Search and best of:** use ListenNotes, cached, and answer cleanly when
  the key is missing or the quota is spent.
- **Pages:**
  - **Show:** a show and its episodes.
  - **Liked:** liked shows.
  - **In progress:** episodes started but not finished (P4's
    `podcast_progress`), with dismiss (P4 has the POST).
- **Tests:** `FakeClient` scripts ListenNotes. One test checks a second
  search is answered from the cache.

### P5f: Settings, wrapped, status, cleanup

- **Settings:** a "Player" tab on the skeleton's settings for the five
  defaults. `/profile` redirects there.
- **Wrapped:**
  - `/wrapped` and `/wrapped/{year}`: a year's listening (top artists,
    albums and tracks, minutes, by month).
  - Echo's `WrappedService` is the most MariaDB-bound code (`HOUR()`,
    `DATE_FORMAT`). It is ported to portable SQL where it costs nothing;
    the rest is tested in the `mariadb` group.
- **API status:** Echo's `GET /api/v1/status` runs its system health
  checks for an API-token caller and answers `{status, timestamp, checks}`.
  It moves beside the skeleton's `/api/v1/me`, behind the same token auth,
  and answers from Hydra's health checks (database, Redis, the SSE hub,
  the scheduler) instead.
- **Old auth:** Soprano's own auth controllers are not ported; the
  skeleton's are the only ones. This checks nothing of Echo's was missed:
  registration rules and the sign-in throttle.
- **Exit:** the route ledger has no open row, and every controller has its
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
