# Soprano

<img width="1400" height="788" alt="image" src="https://github.com/user-attachments/assets/269a3423-852d-4d31-add6-43b25c64f83c" />

Self-hosted music server with a web player. Music, radio, and podcasts.
Built on the [Hydra PHP framework](https://hydra.williamhleucka.com).

## Features

- Stream your own library, with Opus transcoding for lossless files
- Search across music, playlists, stations and podcasts
- Play queue with shuffle, repeat, crossfade and replay gain
- Playlists: liked tracks, public playlists, and collaborative ones by invite link
- Mood and activity stations, artist radio and nightly mixes, dealt from audio
  analysis (Essentia) and your listening history
- Curated internet radio
- Podcasts with saved progress (needs a ListenNotes API key)
- Synced lyrics via LRCLIB
- Artist images via MusicBrainz and Wikidata
- Profiles, following other listeners, and a year in review (Wrapped)
- Remember me, and two-factor sign-in
- Admin dashboard: users, activity, logs, jobs and scheduled tasks

## Stack

- PHP on Hydra, with plain PHP templates and htmx
- MariaDB, Redis, nginx and Docker Compose

## Requirements

- Docker and Docker Compose
- A music library on disk

## Quick start

```bash
git clone https://github.com/whleucka/soprano.git
cd soprano
cp .env.example .env
```

In `.env`, set `MUSIC_DIR` to your library, and `DB_USERNAME`, `DB_PASSWORD`
and `DB_ROOT_PASSWORD`. The library is mounted read-only. Then:

```bash
./bin/dev up -d --build
./bin/exec composer install
./hydra key:generate
./hydra migrate:run
./hydra make:user --role=admin
./hydra soprano:sync
./bin/dev restart
```

Open `http://localhost:8084` (the port is `APP_PORT` in `.env`) and sign in.
There is no sign-up page: accounts are made with `./hydra make:user` or in the
admin.

The scheduler keeps the library in step with the disk, and fills in audio
features, lyrics and images in the background.

## Production

`./bin/prod` runs the stack with nginx published on `127.0.0.1:APP_PORT`, for a
reverse proxy on the host to serve over https. In `.env`, set at least:

```ini
APP_URL=https://music.example.com
FORCE_HTTPS=true
SESSION_SECURE=true
REDIS_PASSWORD=a-long-random-password
```

The [Hydra deploy guide](https://hydra.williamhleucka.com/docs/deploy.html)
covers the path from an empty server to shipping a change.

## Console

`./hydra` runs the console inside the php container, and lists every command
when given none.

```bash
./hydra soprano:sync           # read the library: tracks, artists, albums, covers
./hydra soprano:lyrics         # backfill lyrics from LRCLIB
./hydra soprano:artist-images  # backfill artist images
./hydra soprano:features       # backfill audio features with Essentia
./hydra soprano:transcode      # warm the Opus cache
```

## Development

```bash
composer qa                        # static analysis, style, tests
node --test "tests/js/**/*.test.mjs"   # the browser scripts
```

`AGENTS.md` says where things go. `SPEC.md` is the record of the rebuild on
Hydra.

## License

MIT
