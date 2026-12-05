# P5: Controllers

Parent: `SPEC.md` §6. Status: **plan, for review**, 2026-12-05.

Echo has 14 listener-facing controllers and about 90 routes (`Soprano/*`,
`Api/StatusController`). P5 gives each route a new one, or a written reason
it is gone. The pages are on Bootstrap (§9.2). Echo's player, queue page and
sidebar are P6.

## Proposed decisions (for your OK)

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

### P5a: Library pages and likes

- **Layout:**
  - A signed-in shell on `layouts/base`: a Bootstrap navbar (Home, Search,
    Playlists, Radio, Podcasts), and the account menu.
  - The home page's Hydra placeholder is replaced.
- **Pages:**
  - **Album:** the cover, the year, the artist link, and the tracks in
    disc and track order. Each track has a heart and a play button. The
    play button POSTs to P4's `/player/play/album/{hash}`.
  - **Artist:** the image (P3's lookup), the discography, the top 10 tracks
    by plays, and stats (tracks, albums, plays).
  - **Track:** title, album, artist, duration and lyrics (P3).
- **Likes:**
  - `POST /track/{hash}/like`, `/album/{hash}/like` and `/artist/{hash}/like`
    toggle the like.
  - They live in a `TrackLikeRepository`: `toggle`, `toggleMany`, `liked`,
    and `allLiked` for a hash list.
- **Covers:**
  - Served from the public disk by URL, with a placeholder when an album
    has none.
  - The image package's sizes and `srcset` stay P6's, as CoverArt's comment
    says.
- **Tests:**
  - One flow per page: a guest is sent to sign in, an unknown hash is a
    404, and the page shows what it should.
  - Like toggles, with a like on another user left alone.
  - An album heart that fills only when every track is liked.
- **Route ledger:** starts in this file's appendix, filled in as each slice
  lands.

### P5b: Home and search

- **Home:**
  - Sections: recently added, recently played, top played (all time and
    this month), recently liked, rediscover, continue listening (podcasts)
    and favourite radio.
  - One repository method per section, each with a limit. A section with
    no rows is left out.
  - `/` sends a signed-in listener to `/home`.
- **Search:**
  - `/search?q=` matches with `LIKE` on normalised title, artist and album
    (§9.5). Results are grouped into artists, albums and tracks, each with
    a cap.
  - An empty query shows browse instead: genres, and decades from the
    album year.
  - `/search/genre/{genre}` and `/search/decade/{decade}` list tracks.
  - Echo's `/search/feed`, `/hero`, `/top`, `/results` and `/clear` are
    fragments, and fold into the page.
- **Tests:**
  - Each home section on seeded plays and likes.
  - Search matches case and accents, and `%` and `_` in a query are taken
    literally.
  - Genres and decades are listed.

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
