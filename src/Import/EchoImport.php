<?php

declare(strict_types=1);

namespace App\Import;

use App\Auth\AccountDeletion;
use App\Player\PlayerSettings;
use Hydra\Database\Contracts\ConnectionInterface;
use Hydra\Filesystem\Contracts\PublicStorageInterface;
use Psr\Clock\ClockInterface;
use Psr\Http\Message\StreamFactoryInterface;

/**
 * Echo's listeners and what they made, carried into this app: P8's one-shot
 * import. It reads a dump of Echo's database loaded beside this one (a schema
 * of its own on the same server, `echo_import` unless told otherwise) and
 * writes through the same connection.
 *
 * The library is not imported: the sync builds it from the files, and it has
 * to have run first. Echo's rows are joined to it by path (Echo hashed the
 * absolute path, this app the relative one), and artists and albums by hash,
 * which both apps make the same way. What is expensive to make again (audio
 * features, lyrics, artist images, MusicBrainz ids) fills what the library
 * does not have yet, and never replaces what it has.
 *
 * Accounts: each of Echo's clients becomes a user, with its password hash as
 * it was. The client marked is_admin is the owner, and takes the email of
 * Echo's admin user (whose own password is dropped); the others had no email,
 * and get <username>@soprano.invalid, unverified, until they set their own.
 */
final class EchoImport
{
    public const SCHEMA = 'echo_import';

    /** Where Echo's library was mounted; its paths start with this. */
    private const ROOT = '/music/';

    private const PLACEHOLDER_DOMAIN = 'soprano.invalid';

    private string $from = self::SCHEMA;

    private bool $dryRun = false;

    private ?string $echoPublic = null;

    /** @var array<int, int> Echo track id => this library's */
    private array $tracks = [];

    /** @var array<int, string> Echo track id => its path, for those not in the library */
    private array $unmatched = [];

    /** @var array<int, int> Echo client id => user id */
    private array $users = [];

    /** @var array<string, int> */
    private array $counts = [];

    /** @var array<string, true> Echo paths of tracks someone's data pointed at, but the library lacks */
    private array $missing = [];

    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly PlayerSettings $settings,
        private readonly AccountDeletion $deletion,
        private readonly PublicStorageInterface $disk,
        private readonly StreamFactoryInterface $streams,
        private readonly ClockInterface $clock,
    ) {}

    /**
     * @param string $from the schema the dump was loaded into
     * @param bool $replace delete every account here, and everything theirs, first
     * @param bool $dryRun do it all and roll it back, for the counts
     * @param string|null $echoPublic Echo's public/ directory, to copy covers and artist images from
     *
     * @throws ImportRefused when something has to be done first; nothing is written
     */
    public function run(string $from = self::SCHEMA, bool $replace = false, bool $dryRun = false, ?string $echoPublic = null): ImportReport
    {
        $this->from = $from;
        $this->dryRun = $dryRun;
        $this->echoPublic = $echoPublic === null ? null : rtrim($echoPublic, '/');
        $this->tracks = $this->unmatched = $this->users = $this->counts = $this->missing = [];

        $this->preflight($replace);

        try {
            $this->db->transaction(function () use ($replace): void {
                if ($replace) {
                    $this->deleteAccounts();
                }

                $this->mapTracks();
                $this->accounts();
                $this->playlists();
                $this->likesAndPlays();
                $this->radio();
                $this->podcasts();
                $this->features();
                $this->lyrics();
                $this->artists();
                $this->albums();

                if ($this->dryRun) {
                    throw new RolledBack();
                }
            });
        } catch (RolledBack) {
            // The dry run's way out: the transaction is undone, the counts kept.
        }

        return new ImportReport($this->counts, count($this->unmatched), array_keys($this->missing), $this->dryRun);
    }

    private function preflight(bool $replace): void
    {
        if (preg_match('/^[A-Za-z0-9_]{1,64}$/D', $this->from) !== 1) {
            throw new ImportRefused("\"{$this->from}\" is not a schema name: letters, digits and _ only.");
        }

        try {
            $this->db->selectOne("SELECT COUNT(*) AS n FROM {$this->from}.clients");
        } catch (\Throwable) {
            throw new ImportRefused("No Echo database in \"{$this->from}\". Load the dump there (CREATE DATABASE {$this->from}, then the .sql into it) and grant this app's database user SELECT on {$this->from}.*.");
        }

        if ((int) ($this->db->selectOne('SELECT COUNT(*) AS n FROM tracks')['n'] ?? 0) === 0) {
            throw new ImportRefused('The library is empty. Sync it first (soprano:sync): Echo\'s plays, likes and playlists are joined to its tracks.');
        }

        $accounts = (int) ($this->db->selectOne('SELECT COUNT(*) AS n FROM users')['n'] ?? 0);

        if ($accounts > 0 && !$replace) {
            throw new ImportRefused("{$accounts} account(s) exist here already. --replace deletes them, and everything theirs, before importing.");
        }

        if ($this->echoPublic !== null && !is_dir($this->echoPublic . '/covers')) {
            throw new ImportRefused("No covers/ in {$this->echoPublic}: give Echo's public directory, or leave --covers out and the nightly jobs fetch images again.");
        }
    }

    /**
     * Every account and everything theirs, plays too, and the plays with no
     * one's name on them (the last import's, or a deleted account's): the
     * import is the whole of Echo's history again, not a second copy of it.
     */
    private function deleteAccounts(): void
    {
        foreach ($this->db->select('SELECT id FROM users') as $user) {
            $this->db->execute('DELETE FROM track_plays WHERE user_id = ?', [(int) $user['id']]);
            $this->deletion->delete((int) $user['id']);
            $this->count('accounts replaced');
        }

        $this->db->execute('DELETE FROM track_plays WHERE user_id IS NULL');
    }

    private function mapTracks(): void
    {
        $here = [];

        foreach ($this->db->select('SELECT id, path FROM tracks') as $row) {
            $here[(string) $row['path']] = (int) $row['id'];
        }

        foreach ($this->db->select("SELECT id, pathname FROM {$this->from}.tracks") as $row) {
            $path = (string) $row['pathname'];
            $relative = str_starts_with($path, self::ROOT) ? substr($path, strlen(self::ROOT)) : null;

            if ($relative !== null && isset($here[$relative])) {
                $this->tracks[(int) $row['id']] = $here[$relative];
            } else {
                $this->unmatched[(int) $row['id']] = $path;
            }
        }

        $this->counts['tracks matched'] = count($this->tracks);
    }

    /** This library's id for an Echo track, noting it when someone's data needed it and it is gone. */
    private function track(int $echoId): ?int
    {
        if (isset($this->tracks[$echoId])) {
            return $this->tracks[$echoId];
        }

        $this->missing[$this->unmatched[$echoId] ?? "track #{$echoId}"] = true;

        return null;
    }

    private function accounts(): void
    {
        $owner = $this->db->selectOne("SELECT email FROM {$this->from}.users WHERE role = 'admin' ORDER BY id LIMIT 1");
        $ownerEmail = $owner === null || trim((string) $owner['email']) === '' ? null : trim((string) $owner['email']);
        $now = $this->clock->now()->format('Y-m-d H:i:s');

        foreach ($this->db->select("SELECT * FROM {$this->from}.clients ORDER BY id") as $client) {
            $username = (string) $client['username'];

            if (preg_match('/^[A-Za-z0-9_]{3,64}$/D', $username) !== 1) {
                throw new ImportRefused("Echo's client \"{$username}\" has a username this app does not take (3 to 64 of A-Z, a-z, 0-9, _). Rename it in Echo, dump again, and import.");
            }

            $owns = (bool) $client['is_admin'] && $ownerEmail !== null;
            $email = $owns ? $ownerEmail : strtolower($username) . '@' . self::PLACEHOLDER_DOMAIN;

            if ($owns) {
                $ownerEmail = null; // one owner takes the address
            }

            $this->db->execute(
                'INSERT INTO users (username, email, email_verified_at, password_hash, role, created_at) VALUES (?, ?, ?, ?, ?, ?)',
                [$username, $email, $owns ? $now : null, rtrim((string) $client['password'], "\0"), (bool) $client['is_admin'] ? 'admin' : 'user', $client['created_at']],
            );
            $id = (int) $this->db->lastInsertId();
            $this->users[(int) $client['id']] = $id;

            $this->settings->save(
                $id,
                (bool) $client['default_shuffle'],
                (string) $client['default_repeat'],
                (bool) $client['crossfade'],
                (bool) $client['data_saver'],
                (bool) $client['transcode'],
            );
            $this->count('accounts');
        }
    }

    private function playlists(): void
    {
        $playlists = [];

        foreach ($this->db->select("SELECT * FROM {$this->from}.playlists ORDER BY id") as $row) {
            $user = $this->users[(int) $row['client_id']] ?? null;

            if ($user === null) {
                continue;
            }

            $this->db->execute(
                'INSERT INTO playlists (hash, user_id, name, slot, invite_token, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?)',
                [$row['hash'], $user, $row['name'], $row['slot'], $row['invite_token'], $row['created_at'], $row['updated_at'] ?? $row['created_at']],
            );
            $playlists[(int) $row['id']] = (int) $this->db->lastInsertId();
            $this->count('playlists');
        }

        foreach ($this->db->select("SELECT * FROM {$this->from}.playlist_tracks ORDER BY id") as $row) {
            $playlist = $playlists[(int) $row['playlist_id']] ?? null;
            $track = $playlist === null ? null : $this->track((int) $row['track_id']);

            if ($playlist === null || $track === null) {
                $this->count('playlist entries skipped');

                continue;
            }

            $this->db->execute('INSERT INTO playlist_tracks (playlist_id, track_id, created_at) VALUES (?, ?, ?)', [$playlist, $track, $row['created_at']]);
            $this->count('playlist entries');
        }

        $seen = [];

        foreach ($this->db->select("SELECT * FROM {$this->from}.playlist_members ORDER BY id") as $row) {
            $playlist = $playlists[(int) $row['playlist_id']] ?? null;
            $user = $this->users[(int) $row['client_id']] ?? null;

            if ($playlist === null || $user === null || isset($seen["{$playlist}:{$user}"])) {
                continue;
            }

            $seen["{$playlist}:{$user}"] = true;
            $this->db->execute('INSERT INTO playlist_members (playlist_id, user_id, created_at) VALUES (?, ?, ?)', [$playlist, $user, $row['created_at']]);
            $this->count('playlist members');
        }
    }

    private function likesAndPlays(): void
    {
        $seen = [];

        foreach ($this->db->select("SELECT * FROM {$this->from}.track_likes ORDER BY id") as $row) {
            $user = $this->users[(int) $row['client_id']] ?? null;
            $track = $user === null ? null : $this->track((int) $row['track_id']);

            if ($user === null || $track === null) {
                $this->count('track likes skipped');

                continue;
            }

            if (isset($seen["{$user}:{$track}"])) {
                continue;
            }

            $seen["{$user}:{$track}"] = true;
            $this->db->execute('INSERT INTO track_likes (user_id, track_id, created_at) VALUES (?, ?, ?)', [$user, $track, $row['created_at']]);
            $this->count('track likes');
        }

        foreach ($this->db->select("SELECT * FROM {$this->from}.track_plays ORDER BY id") as $row) {
            $track = $this->track((int) $row['track_id']);

            if ($track === null) {
                $this->count('plays skipped');

                continue;
            }

            // A play with no client stays a play with no one's name on it.
            $user = $row['client_id'] === null ? null : ($this->users[(int) $row['client_id']] ?? null);
            $this->db->execute(
                'INSERT INTO track_plays (track_id, user_id, ms_played, skipped, source, created_at) VALUES (?, ?, ?, ?, ?, ?)',
                [$track, $user, $row['ms_played'], $row['skipped'], $row['source'], $row['created_at']],
            );
            $this->count('plays');
        }
    }

    private function radio(): void
    {
        $here = $this->ids('radio_stations');
        $stations = [];

        foreach ($this->db->select("SELECT * FROM {$this->from}.radio_stations ORDER BY id") as $row) {
            $hash = (string) $row['hash'];

            if (!isset($here[$hash])) {
                // One someone added to Echo's list by hand.
                $this->db->execute(
                    'INSERT INTO radio_stations (hash, name, cover, country, province, city, src, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
                    [$hash, $row['name'], $row['cover'], $row['country'], $row['province'], $row['city'], $row['src'], $row['created_at'], $row['updated_at'] ?? $row['created_at']],
                );
                $here[$hash] = (int) $this->db->lastInsertId();
                $this->count('stations added');
            }

            $stations[(int) $row['id']] = $here[$hash];
        }

        $seen = [];

        foreach ($this->db->select("SELECT * FROM {$this->from}.radio_station_likes ORDER BY id") as $row) {
            $user = $this->users[(int) $row['client_id']] ?? null;
            $station = $stations[(int) $row['radio_station_id']] ?? null;

            if ($user === null || $station === null || isset($seen["{$user}:{$station}"])) {
                continue;
            }

            $seen["{$user}:{$station}"] = true;
            $this->db->execute('INSERT INTO radio_station_likes (user_id, radio_station_id, created_at) VALUES (?, ?, ?)', [$user, $station, $row['created_at']]);
            $this->count('station likes');
        }
    }

    private function podcasts(): void
    {
        $here = $this->ids('podcasts');
        $podcasts = [];

        foreach ($this->db->select("SELECT * FROM {$this->from}.podcasts ORDER BY id") as $row) {
            $hash = (string) $row['hash'];

            if (!isset($here[$hash])) {
                $this->db->execute(
                    'INSERT INTO podcasts (hash, title, publisher, description, image, thumbnail, total_episodes, listennotes_url, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                    [$hash, $row['title'], $row['publisher'], $row['description'], $row['image'], $row['thumbnail'], $row['total_episodes'], $row['listennotes_url'], $row['created_at'], $row['updated_at'] ?? $row['created_at']],
                );
                $here[$hash] = (int) $this->db->lastInsertId();
                $this->count('podcasts');
            }

            $podcasts[(int) $row['id']] = $here[$hash];
        }

        $seen = [];

        foreach ($this->db->select("SELECT * FROM {$this->from}.podcast_likes ORDER BY id") as $row) {
            $user = $this->users[(int) $row['client_id']] ?? null;
            $podcast = $podcasts[(int) $row['podcast_id']] ?? null;

            if ($user === null || $podcast === null || isset($seen["{$user}:{$podcast}"])) {
                continue;
            }

            $seen["{$user}:{$podcast}"] = true;
            $this->db->execute('INSERT INTO podcast_likes (user_id, podcast_id, created_at) VALUES (?, ?, ?)', [$user, $podcast, $row['created_at']]);
            $this->count('podcast likes');
        }

        $seen = [];

        foreach ($this->db->select("SELECT * FROM {$this->from}.podcast_progress ORDER BY id") as $row) {
            $user = $this->users[(int) $row['client_id']] ?? null;
            $key = "{$user}:{$row['episode_id']}";

            if ($user === null || isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;
            $this->db->execute(
                'INSERT INTO podcast_progress (user_id, episode_id, podcast_hash, podcast_title, episode_title, image, duration_sec, position_ms, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [$user, $row['episode_id'], $row['podcast_hash'], $row['podcast_title'], $row['episode_title'], $row['image'], $row['duration_sec'], $row['position_ms'], $row['created_at'], $row['updated_at'] ?? $row['created_at']],
            );
            $this->count('episodes in progress');
        }
    }

    /** Essentia's numbers, for tracks the library has not analysed yet. */
    private function features(): void
    {
        $have = $this->trackIdsIn('track_features');

        foreach ($this->db->select("SELECT * FROM {$this->from}.track_features ORDER BY id") as $row) {
            $track = $this->tracks[(int) $row['track_id']] ?? null;

            if ($track === null || isset($have[$track])) {
                continue;
            }

            $have[$track] = true;
            $this->db->execute(
                'INSERT INTO track_features (track_id, bpm, danceability, energy, avg_loudness_db, dyn_complexity, key_root, key_scale, key_strength, zcr, extractor, error, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [$track, $row['bpm'], $row['danceability'], $row['energy'], $row['avg_loudness_db'], $row['dyn_complexity'], $row['key_root'], $row['key_scale'], $row['key_strength'], $row['zcr'], $row['extractor'], $row['error'], $row['created_at'], $row['updated_at'] ?? $row['created_at']],
            );
            $this->count('features');
        }
    }

    /** LRCLIB's answers, found or not: a track Echo asked about is not asked again. */
    private function lyrics(): void
    {
        $have = $this->trackIdsIn('track_lyrics');

        foreach ($this->db->select("SELECT track_id, lyrics, synced_lyrics, lyrics_checked_at FROM {$this->from}.track_meta WHERE lyrics_checked_at IS NOT NULL ORDER BY id") as $row) {
            $track = $this->tracks[(int) $row['track_id']] ?? null;

            if ($track === null || isset($have[$track])) {
                continue;
            }

            $have[$track] = true;
            $plain = trim((string) $row['lyrics']) === '' ? null : (string) $row['lyrics'];
            $synced = trim((string) $row['synced_lyrics']) === '' ? null : (string) $row['synced_lyrics'];
            $this->db->execute('INSERT INTO track_lyrics (track_id, plain, synced, checked_at) VALUES (?, ?, ?, ?)', [$track, $plain, $synced, $row['lyrics_checked_at']]);
            $this->count($plain === null ? 'lyrics looked up, none found' : 'lyrics');
        }
    }

    /** MusicBrainz ids and images, for artists that have neither yet. */
    private function artists(): void
    {
        $here = [];

        foreach ($this->db->select('SELECT id, hash, musicbrainz_id, image, image_checked_at FROM artists') as $row) {
            $here[(string) $row['hash']] = $row;
        }

        foreach ($this->db->select("SELECT hash, musicbrainz_artist_id, image, image_checked_at FROM {$this->from}.artists") as $row) {
            $artist = $here[(string) $row['hash']] ?? null;

            if ($artist === null) {
                continue;
            }

            $mbid = self::mbid((string) $row['musicbrainz_artist_id']);

            if ($artist['musicbrainz_id'] === null && $mbid !== null) {
                $this->db->execute('UPDATE artists SET musicbrainz_id = ? WHERE id = ?', [$mbid, $artist['id']]);
                $this->count('artist MusicBrainz ids');
            }

            if ($artist['image'] !== null || $artist['image_checked_at'] !== null || $row['image_checked_at'] === null) {
                continue;
            }

            if ($row['image'] === null) {
                // Echo looked and found nothing: not looked for again.
                $this->db->execute('UPDATE artists SET image_checked_at = ? WHERE id = ?', [$row['image_checked_at'], $artist['id']]);
                $this->count('artists looked up, no image');

                continue;
            }

            $key = $this->copy((string) $row['image'], 'artists');

            if ($key !== null) {
                $this->db->execute('UPDATE artists SET image = ?, image_checked_at = ? WHERE id = ?', [$key, $row['image_checked_at'], $artist['id']]);
                $this->count('artist images');
            }
        }
    }

    /** Covers (with their colour) for albums the sync found none for. */
    private function albums(): void
    {
        $here = [];

        foreach ($this->db->select('SELECT id, hash, cover FROM albums') as $row) {
            $here[(string) $row['hash']] = $row;
        }

        foreach ($this->db->select("SELECT hash, cover, dominant_color FROM {$this->from}.albums WHERE cover IS NOT NULL") as $row) {
            $album = $here[(string) $row['hash']] ?? null;

            if ($album === null || $album['cover'] !== null) {
                continue;
            }

            $key = $this->copy((string) $row['cover'], 'covers');

            if ($key !== null) {
                $this->db->execute('UPDATE albums SET cover = ?, dominant_color = ? WHERE id = ?', [$key, $row['dominant_color'], $album['id']]);
                $this->count('album covers');
            }
        }
    }

    /**
     * An image of Echo's (a path under its public/) put on this app's disk.
     * Null without --covers, or when the file is not there. A dry run counts
     * it without copying, and its key is never written.
     */
    private function copy(string $echoPath, string $directory): ?string
    {
        if ($this->echoPublic === null) {
            return null;
        }

        $file = realpath($this->echoPublic . '/' . ltrim($echoPath, '/'));

        if ($file === false || !is_file($file) || !str_starts_with($file, (string) realpath($this->echoPublic) . '/')) {
            $this->count('images not found');

            return null;
        }

        if ($this->dryRun) {
            return "{$directory}/(dry run)";
        }

        return $this->disk->put($directory, $this->streams->createStreamFromFile($file));
    }

    /** @return array<string, int> hash => id */
    private function ids(string $table): array
    {
        $ids = [];

        foreach ($this->db->select("SELECT id, hash FROM {$table}") as $row) {
            $ids[(string) $row['hash']] = (int) $row['id'];
        }

        return $ids;
    }

    /** @return array<int, true> */
    private function trackIdsIn(string $table): array
    {
        $ids = [];

        foreach ($this->db->select("SELECT track_id FROM {$table}") as $row) {
            $ids[(int) $row['track_id']] = true;
        }

        return $ids;
    }

    /** Echo sometimes kept "id/id" for an artist credited twice; the first is the artist. */
    private static function mbid(string $value): ?string
    {
        $first = strtolower(trim(explode('/', $value)[0]));

        return preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D', $first) === 1 ? $first : null;
    }

    private function count(string $what): void
    {
        $this->counts[$what] = ($this->counts[$what] ?? 0) + 1;
    }
}
