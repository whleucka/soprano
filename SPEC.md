# Soprano on Hydra — migration spec

Status: **draft**, 2026-12-05. Owner: William.
This file is the plan. Each phase below graduates to its own short spec in
`specs/` when work on it starts, and gets ticked off here when it ships.

## 1. Goal

Rebuild Soprano (self-hosted music server: library, player, radio, podcasts,
playlists, wrapped, admin) on the Hydra framework, phase by phase, ending in a
cutover that replaces the Echo-based app at `~/projects/soprano` with no lost
listening data.

Along the way, Soprano **changes where it made choices Hydra would not**
(ROADMAP › Ideas › "Port Soprano off Echo"), and Hydra **gains the building
blocks a second, much larger app proves it needs**.

### Non-goals

- A line-by-line port. Echo code is reference material, not source to copy.
- Feature work on old Soprano. It gets bug fixes only until cutover.
- Putting Soprano features in Hydra. Principle 1: if two unrelated apps would
  not build it the same way, it stays in this repo.

## 2. Where things live

| Path | What |
|---|---|
| `~/projects/soprano` | Old app (Echo). **Live tree** — docker mounts it. Read-only reference here. |
| `~/projects/hydra-foundation/soprano-hydra` | This repo. New app, started from the skeleton. |
| `~/projects/hydra-foundation/hydra` | Framework monorepo. Where framework changes are made. |
| `~/projects/hydra-foundation/app` | The skeleton. Never edited for Soprano's sake. |

This repo sits **beside** `hydra/` on purpose: `composer.dev.json` resolves
`hydrakit/*` from `../hydra/packages/*`, so framework edits are live here with
no reinstall. `williamhleucka.com` lives here too and shares the same
checkout, so a half-finished framework branch affects both apps; switch one
back to released mode when it needs to be stable.

Dev mode inside Docker also needs `docker-compose.local.yml` (copied from the
`.example`), which mounts `../hydra` so the `vendor/hydrakit/*` symlinks
resolve in the php, scheduler and sse containers.

### Remotes

- `upstream` → `hydra-foundation/app`, fetch only (push URL is `no-push`).
- `origin` → `whleucka/soprano`, on the long-lived **`hydra`** branch.

The `hydra` branch carries the *skeleton's* history, not Soprano's: the two
share no commit. That keeps `git merge <tag>` from `upstream` working. At
cutover, `main` is replaced by `hydra` (Echo's history stays reachable from a
`echo-final` tag), rather than merged with `--allow-unrelated-histories`.
CI runs on pushes and PRs to `hydra` as well as `main`.

### Pulling skeleton changes

Cheap to keep, so we keep it. Only merge **released tags**, never `main`:

```bash
git fetch upstream --tags
git merge v0.33.0        # resolve: ours for Soprano files, theirs for framework-shaped ones
composer update 'hydrakit/*'
composer qa
```

Expect conflicts in `AppServiceProvider`, `TestSchema`, `.env.example`,
`docker/` and `AGENTS.md`. If merges become more pain than value, stop doing
them and cherry-pick from `hydra/changes/*.md` notes instead.

## 3. Working on Hydra from here

Two modes, switched per checkout:

| Mode | Install | Use when |
|---|---|---|
| Released | `composer install` (`composer.json`, `^0.32`) | default; CI; production |
| Dev | `COMPOSER=composer.dev.json composer install` | building or fixing a framework block |

### Contributing back

1. Hit a gap → log it in **§7 Framework gaps** with the phase that needs it
   and the workaround, if any.
2. Check it against Hydra's principles and ROADMAP. A gap that is really a
   Soprano feature stays here.
3. In `hydra/`: branch, build the block **with** its generator (if it has
   boilerplate), contract test case (if apps implement it), wiki recipe, and a
   `changes/unreleased/` entry. Bugs: a failing test first.
4. Here: switch to dev mode, use it, prove it on real Soprano code.
5. PR to `hydra-foundation/hydra`; `bin/release.sh`; bump `^0.x` here and go
   back to released mode. Never ship Soprano to production on dev mode.

Rule of thumb: **Soprano never waits on a release.** Build the workaround in
`src/` first if the block is slow to land, and delete it when the release does.

## 4. Echo → Hydra mapping

| Echo (old Soprano) | Hydra (this repo) | Notes |
|---|---|---|
| `app/Models/*` (ORM, ~225 calls) + ~222 raw SQL | `src/Repositories` + `src/Entities` | SQL is what you read. No ORM, no builder. |
| `migrations/*.php` (Schema/Blueprint, 52 files) | `database/migrations/*.sql` + `tests/Support/TestSchema.php` | Fresh, squashed schema — not 52 replays. |
| Twig templates (135) | PHP views, `$this->e()` | |
| `#[Get]`/`#[Group]` routes | `#[Route]` controllers in `CONTROLLERS` | |
| `jobs/*.php` + `scheduler.php` (php-cron-scheduler) | `src/Tasks` (hydrakit/scheduler) + `src/Jobs` (queue) | `onlyOne` / stale lock → scheduler's own overlap handling. |
| `email_jobs` table | hydrakit/queue + mail | Sent mail module comes free. |
| `clients` + `users` + `clients.is_admin` | **one `users` table**, `Role` enum | Roadmap calls this out explicitly. |
| `client_remember_tokens` | auth "Remember me" | On the `sign_ins` row since hydrakit 0.33 (§7). |
| `user_permissions`, `modules` | Abilities + admin modules in code | Drop both tables. |
| `audits`, `activity` | skeleton's audit / activity | Drop Soprano's. |
| `api_tokens` | skeleton's API tokens | |
| `StreamResponse` (X-Accel-Redirect) | `Responder::file()` + `Sendfile` | hydrakit 0.33 (§7). |
| curl / `file_get_contents` to LRCLIB, MusicBrainz, Wikidata, ListenNotes | PSR-18 HTTP client | `hydrakit/http-client`, 0.33 (§7). |
| Admin widgets (15) | Dashboard widgets | |
| Hand-bumped `?v=` / `?d=` cache-busters + `sw.js` version | `$this->asset()` hashed names | Retires most of old CLAUDE.md. sw.js still needs a strategy. |
| HTMX + Bootstrap | Keep HTMX (persistent player across navigation needs it); restyle on Hydra's CSS/themes | Decide in P6. |
| Redis cache/session/rate-limit DBs | hydrakit cache/session/throttle | |
| GeoIP service | stays app code | |

## 5. Upgrades along the way

Things Soprano gets *because* it is on Hydra, folded into the phase that
touches them rather than done as separate projects:

- **Live sync / transcode progress** over SSE (long jobs with progress) —
  the admin sees a library scan move instead of tailing a log.
- **Live admin lists** via `ModuleChanges` (tracks, plays, listeners).
- **Two-factor, sign-in records, sign out everywhere, rate-limit lockouts** —
  free from the skeleton once users are merged.
- **Queued work instead of cron scripts** where the trigger is an event
  (new tracks synced → enqueue lyrics/images/transcode/features for those ids)
  rather than polling every N minutes.
- **SEO/meta** for the public pages (welcome, sign in, shared playlist invites).
- **Typed config** (`src/Config/SopranoConfig.php`) for `MUSIC_DIR`, covers
  path, transcode settings, ListenNotes key — replaces `config('soprano.*')`.

## 6. Phases

Each phase ends with `composer qa` green and something you can open or run.
Order is chosen so the riskiest, most data-shaped work is proved first.

### P0 — Bootstrap ✅ 2026-12-05
- Skeleton renamed: `APP_NAME`, DB `soprano`, Redis prefix `soprano:`,
  session cookie, log file. Dev ports: app **8084**, Mailpit **8026**, so it
  runs beside old Soprano (8083) and other Hydra apps (8080/8025).
- Docker: PHP image gains `ffmpeg` (7.1) and the Essentia venv at
  `/opt/essentia`; `MUSIC_DIR` is required and mounted **read-only** at
  `/music` in php, scheduler and nginx. (Old Soprano trashes duplicates; that
  becomes a deliberate, later feature.)
- `james-heinrich/getid3` **^1.9** (stable, global `getID3` class). Old Soprano
  ran `2.0.x-dev` (namespaced); the skeleton is `minimum-stability: stable`,
  so P2 adapts to 1.9 rather than loosening that.
- Agent note at the top of `AGENTS.md` (`CLAUDE.md` must stay exactly
  `@AGENTS.md`; a skeleton test pins it).
- **Exit met:** `./bin/dev up` builds, 16 migrations apply, `/` 200, `/admin`
  redirects to `/login`, `composer qa` green (883 tests). First admin user:
  `./hydra make:user`.

### P1 — Schema ✅ 2026-12-05 (`specs/p1-schema.md`)
- Squashed SQL migrations for the library: `artists`, `albums`, `tracks`,
  `track_meta`, `track_features`, `file_info`; listening: `track_plays`,
  `track_likes`, `playlists`, `playlist_tracks`, `playlist_members`;
  radio/podcasts: `radio_stations`, `radio_station_likes`, `podcasts`,
  `podcast_likes`, `podcast_progress`. Merge `clients` into `users`.
- Re-read each table: drop columns nothing reads, fix types, keep the stable
  **hash** keys (artist/album/track) — they are the join key for the P8 import.
- `TestSchema` mirror. Repositories + entities via `make:entity` /
  `make:repository`.
- **Exit:** migrate on empty DB; repository tests pass on sqlite.

### P2 — Library sync ✅ 2026-12-05 (`specs/p2-sync.md`)
- Port `SyncService` + `CoverArtService` as plain services; `./hydra
  soprano:sync` command and a scheduled task.
- Keep the Echo behaviour that is earned: Various Artists / track artist
  split, duplicate-suffix skip, orphan removal, cover extraction.
- **Exit:** sync the real library into the new DB; artist/album/track counts
  and a sample of 100 tracks match the old DB exactly (write the comparison
  as a console command, keep it for P8).

### P3 — Enrichment ✅ 2026-12-05 (`specs/p3-enrichment.md`)
- Lyrics (LRCLIB), artist images (MusicBrainz → Wikidata), transcode (Opus
  cache), regain, features (Essentia). Duplicates/trash waits on a writable
  library (§9); the stations report moved to P5.
- Triggered by sync as queued jobs per track id, plus a scheduled backstop.
- **Needs:** HTTP client, long jobs with progress (§7).
- **Exit:** a fresh library fully enriched with no cron scripts.

### P4 — Streaming + player API ✅ 2026-12-05 (`specs/p4-player.md`)
- Stream endpoint (original or transcoded), Range support, play logging,
  next/prev/queue, replay gain, podcast progress.
- **Needs:** sendfile (§7).
- **Exit:** integration tests for every `player.*` route; `curl -r` gets a 206.

### P5 — Controllers ✅ 2026-12-06 (`specs/p5-controllers.md`)
- Home, search (`LIKE`, §9.5), album, artist, playlists (+ invites,
  members), radio/stations, mixes & auto-playlists, podcasts, profile,
  wrapped, API status.
- Auth flows come from the skeleton; delete Soprano's own.
- **Exit:** every old route has a new one (or a written reason it is gone);
  integration tests per controller.
- **Exit met:** the ledger has a row for every Echo route, and `composer qa`
  passes (1177 tests). Listeners can delete their own account. Self-sign-up
  was not carried over: accounts are made with `make:user` for now.

### P6 — Frontend
- Layout + persistent player, HTMX, design pass on Hydra themes (light/dark),
  service worker reconsidered against hashed assets.
- Port `player.js` / `playlist.js` with node tests (`tests/js`).
- **Exit:** daily-driver usable on desktop and phone for a week, on the dev
  stack, against a copy of real data.

### P7 — Admin
- Modules over tracks/albums/artists/stations/podcasts; dashboard widgets
  (listening KPIs, trends, top lists, clock, map, sources, library growth).
- **Exit:** feature parity with old admin minus what the skeleton replaced.

### P8 — Data import & cutover
- **Brought forward (2026-12-06), before P7:** the old admin keeps working
  until the switch.
- `soprano:import-echo` (`src/Import/EchoImport.php`) reads a dump of Echo's
  database loaded into its own schema (`echo_import`) on the same server.
  Done, with its test:
  - Each Echo client becomes a user, with its argon2i hash carried as it
    was (NUL padding stripped; Hydra rehashes on the next sign-in). The
    is_admin client is the owner and takes Echo's admin email, verified.
    The admin user's own password is dropped. The other clients had no
    email and get `<username>@soprano.invalid`, unverified.
  - Player switches go to preferences. Echo's `dark` theme has no
    counterpart, so it is left out.
  - Tracks are joined **by path**: Echo hashed the absolute `/music/…`
    path, this app the relative one. Artists and albums are joined by
    hash, which both make the same way. The sync must have run first.
  - Playlists keep their hashes (shared links), and mixes their slots.
    Likes, plays, members, station likes (all 91 stations match by hash),
    podcasts, likes and progress all come across.
  - Features, lyrics (and "looked, none"), artist MusicBrainz ids and
    images, and album covers fill only what the library lacks. Images come
    with `--covers=<Echo's public/>`.
  - `--dry-run` does it all in a transaction and rolls back. A second run
    refuses; `--replace` deletes every account, their plays and the
    nameless ones first, so it is the whole history again, never twice.
  - Not carried: remember-me tokens (everyone signs in once), Echo's
    request log and audit, and email jobs.
- **Staging: `soprano-next.williamhleucka.com`, on elitedesk beside the
  live stack.** Elitedesk serves through **Traefik** (Docker labels on the
  `proxy` network; Let's Encrypt by Cloudflare DNS challenge), not Caddy.
  - A DNS-only Cloudflare record points to 192.168.0.103, LAN-only by an
    IP allow-list, and has a real certificate (the phone needs HTTPS).
  - The labels go in an untracked `docker-compose.local.yml` rather than
    in `docker-compose.prod.yml` (ask first: compose change).
- Runbook:
  1. Migrate and `soprano:sync` against the same `/music`.
  2. `mariadb-dump --single-transaction` of the live database, loaded into
     `echo_import`, with SELECT granted to the app's user.
  3. `soprano:import-echo --dry-run`, checking that nothing important is
     in the unmatched list.
  4. Import with `--covers`, then the daily-driver week. Re-import with
     `--replace` just before the switch.
  5. Move the `soprano.williamhleucka.com` labels to the new stack and
     stop the old one. Keep it, and the dump, for 30 days to roll back.
- **Exit:** old Soprano stopped; this repo becomes `soprano`.

## 7. Framework gaps

Known before writing a line. Most already sit in Hydra's ROADMAP backlog,
which names Soprano as the case for them.

| Gap | Package | Needed by | Workaround until released |
|---|---|---|---|
| Sendfile (`X-Accel-Redirect`, PHP 206 fallback) | http | P4 | **Done in 0.33.** `Sendfile` is bound with the two locations; `StreamController` answers with `Responder::file()`. `App\Http\Sendfile` is gone |
| `Emitter` echoes the whole body (`echo $response->getBody()`), so a large file is read into memory | http | P4 | **Done in 0.33** (chunked emitter, `FileSlice`). The 8 MiB range cap went with `App\Http\Sendfile` |
| HTTP client (PSR-18) | http-client | P3 | **Done in 0.33**: `hydrakit/http-client`. `ClientInterface` is bound in `AppServiceProvider` (its User-Agent needs `AppConfig`); tests script `Testing\FakeClient` through `tests/Support/FakeHttp.php` |
| `hydrakit/nyholm` binds no `RequestFactoryInterface` (nor `UriFactoryInterface`), which any outgoing client needs | nyholm | P3 | **Done in 0.33**; Soprano's own binding is deleted |
| Long jobs with progress over SSE | queue/broadcast | P3 | Log-only progress |
| Remember me | auth | P5 | **Done in 0.33**, merged in from the skeleton's v0.33.0 tag: the sign_ins migration, `SignInRepository::remember()` and the prune rule, the login checkbox, `RememberMeMiddleware` |
| SQL helpers: `IN (?)` lists, row→entity, load related for ids | database | P1–P5 | **`IN (?)` done in 0.33.1** (`Placeholders::list()` / `chunks()`, hydra#11); every repository uses it. Row→entity and related loads still open |
| A safe redirect back to the page a form names (`back`), and the check behind it | http | P5–P6 | **Done in 0.33.1** (`Responder::back()`, `LocalPath::is()`, hydra#11); `LibraryController::isLocalPath()` and the three hand-written redirects are gone |
| `HtmxRedirectMiddleware` turns a boosted request's redirect into an htmx directive, so a boosted form's redirect could not be followed as a page | http | P6 | `App\Http\Middleware\BoostedRedirectMiddleware` passes boosted requests through; upstream when the next Hydra change touches htmx |
| **MariaDB in tests**: integration tests run on SQLite. Soprano's MariaDB-only SQL is small: `RAND()`, `HOUR()`, `DAYOFWEEK`, `DATE_FORMAT`, `FIELD()`, 7 `REGEXP`. (No FULLTEXT: search is `LIKE`. Window functions work on SQLite.) | database / app testing | P5 | A `@group mariadb` suite run against the docker DB, or portable SQL where it costs nothing |
| **Portable upsert**: MariaDB `ON DUPLICATE KEY` vs SQLite `ON CONFLICT`. The skeleton's delete-and-insert cascades away child rows, so library tables can't use it | database (SQL helper) | P2 | Find by hash, then insert or update |
| **`make:entity` / `make:repository` read `hash` as a secret**, so a public route handle is left out | app skeleton | P1 | **Won't fix:** the skeleton's own `two_factor_recovery_codes.hash` is a secret, so `^hash$` is right. Added by hand, as the generator reports |
| **`make:entity` leaves out `id`**, but `find()` returns the entity | app skeleton | P1 | **Fixed upstream** (app#3: `?int $id = null`, last) |
| **`./hydra make:*` writes root-owned files** (it runs inside the container as root) | app skeleton | P1 | `./bin/exec chown` afterwards |
| Scheduled-run events (live Runs list) | scheduler | P7 | none needed |
| Skeleton lock carries `symfony/filesystem` and `symfony/yaml` with open advisories (`composer audit`) | app skeleton | — | bump in the skeleton, then merge the tag |
| App-wide rate limit (120/min) vs. a player that polls and prefetches | throttle (config) | P4 | raise `RATE_LIMIT` or exempt player routes; decide with real traffic |

Add to this table as gaps appear; link the hydra PR when one exists.

## 8. Testing

- Unit: services (sync tag parsing, mix generation, station pools, wrapped
  stats) with no DB.
- Integration: controllers on sqlite via `TestSchema`.
- MariaDB group: analytics and anything using the MariaDB-only functions in §7.
- `TestSchemaMirrorTest` fails when a migration creates a table that
  `TestSchema` does not have. Columns are not compared.
- Fixture library: a handful of tiny generated audio files (ffmpeg, tagged)
  under `tests/Fixtures/music`, covering VA compilations, missing tags,
  duplicate suffixes, embedded covers.
- `composer qa` before any phase is called done; CI random order.

## 9. Open questions

1. ~~Repo~~ — decided: `hydra` branch on `whleucka/soprano`.
2. ~~Frontend~~ — decided 2026-12-05: **keep Bootstrap for now.** P5's
   pages are written on Bootstrap. Moving to Hydra's CSS and themes can be
   revisited in P6.
3. **Schema freedom:** how far to rework tables in P1 vs. keep shapes close
   to make P8 trivial?
4. ~~Hosting~~: decided 2026-12-06. **The same box (elitedesk), side by
   side.** It has 11 GiB free; the new stack's limits come to about
   3.7 GB. See P8 for staging.

5. ~~Search~~ — decided 2026-12-05: **`LIKE` on normalised title, artist
   and album**, portable and tested on SQLite. FULLTEXT only if it proves
   slow on the real library in P8.
6. ~~Upstream pass~~ — decided 2026-12-05: between P4 and P5, send the
   proven pieces to Hydra, **one branch and PR per block**:
   - nyholm's missing PSR-17 bindings, and sendfile in `hydrakit/http`.
   - The HTTP client, as a **new `hydrakit/http-client` package**. The
     mirror repo and Packagist entry are the owner's to create.
   - **Remember me** in `hydrakit/auth`, built properly rather than worked
     around, since Soprano's listeners need it.
   - The skeleton's generator fixes (`hash`, `id`).

## Progress

- [x] Project folder from skeleton v0.32, `upstream` remote (fetch only)
- [x] P0 Bootstrap
- [x] P1 Schema
- [x] P2 Library sync
- [x] P3 Enrichment
- [x] P4 Streaming + player API
- [x] P5 Controllers
- [ ] P6 Frontend
- [ ] P7 Admin
- [ ] P8 Data import & cutover (importer done; staging next)
