<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Auth\AccountDeletion;
use App\Import\EchoImport;
use App\Import\ImportRefused;
use App\Player\PlayerSettings;
use App\Repositories\PreferenceRepository;
use App\Tests\Support\TestSchema;
use DateTimeImmutable;
use Hydra\Core\Testing\FrozenClock;
use Hydra\Database\PdoConnection;
use Hydra\Filesystem\LocalPublicStorage;
use Nyholm\Psr7\Factory\Psr17Factory;
use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The import over a small Echo: its tables in an attached schema, as the dump
 * sits beside the app's database on MariaDB, and a library of two artists
 * that the sync would have built.
 */
#[CoversClass(EchoImport::class)]
final class EchoImportTest extends TestCase
{
    private const ARTIST = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private const QUIET = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    private const ALBUM = 'cccccccccccccccccccccccccccccccc';

    private const MBID = '0383dadf-2a4e-4d10-a46a-e9e041da8eb3';

    private PDO $pdo;

    private EchoImport $import;

    private string $base;

    protected function setUp(): void
    {
        $this->base = sys_get_temp_dir() . '/soprano-echo-' . bin2hex(random_bytes(4));
        mkdir("{$this->base}/disk", 0o777, true);
        mkdir("{$this->base}/echo/covers/artists", 0o777, true);
        file_put_contents("{$this->base}/echo/covers/album.png", 'cover bytes');
        file_put_contents("{$this->base}/echo/covers/artists/artist.jpg", 'artist bytes');

        $this->pdo = TestSchema::connect();
        $db = new PdoConnection($this->pdo);
        $streams = new Psr17Factory();
        $this->import = new EchoImport(
            $db,
            new PlayerSettings(new PreferenceRepository($db)),
            new AccountDeletion($db),
            new LocalPublicStorage("{$this->base}/disk", '/storage', $streams),
            $streams,
            new FrozenClock(new DateTimeImmutable('2026-12-06 12:00:00')),
        );

        $this->library();
        $this->echo();
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->base));
    }

    public function test_listeners_come_across_with_their_passwords_and_settings(): void
    {
        $this->import->run();

        $users = $this->rows('SELECT id, username, email, email_verified_at, password_hash, role FROM users ORDER BY id');
        $this->assertSame(['will', 'Kara'], array_column($users, 'username'));

        // The owner takes Echo's admin address, verified; the others a placeholder.
        $this->assertSame('owner@example.test', $users[0]['email']);
        $this->assertSame('2026-12-06 12:00:00', $users[0]['email_verified_at']);
        $this->assertSame('admin', $users[0]['role']);
        $this->assertSame('kara@soprano.invalid', $users[1]['email']);
        $this->assertNull($users[1]['email_verified_at']);
        $this->assertSame('user', $users[1]['role']);

        // Echo's padding gone, the hash as it was: the old password works.
        $this->assertTrue(password_verify('player secret', (string) $users[0]['password_hash']));

        $kara = new PlayerSettings(new PreferenceRepository(new PdoConnection($this->pdo)));
        $this->assertSame(['shuffle' => true, 'repeat' => 'all', 'crossfade' => false, 'data_saver' => true, 'transcode' => false, 'share_listening' => true], $kara->of((int) $users[1]['id']));
    }

    public function test_what_they_made_is_joined_to_the_library_by_path(): void
    {
        $report = $this->import->run();

        // Track 1 is in the library; track 2 was renamed away since.
        $this->assertSame(1, $report->count('tracks matched'));
        $this->assertSame(1, $report->unmatched);
        $this->assertSame(['/music/Gone/02 Moved.mp3'], $report->missing);

        $this->assertSame([['track_id' => 501, 'user_id' => 1], ['track_id' => 501, 'user_id' => null]], $this->rows('SELECT track_id, user_id FROM track_plays ORDER BY id'));
        $this->assertSame(1, $report->count('plays skipped'));
        $this->assertSame([['user_id' => 1, 'track_id' => 501]], $this->rows('SELECT user_id, track_id FROM track_likes'), 'liked twice in Echo, once here');

        $this->assertSame([['hash' => 'p1', 'user_id' => 1, 'name' => 'Road trip', 'slot' => null]], $this->rows('SELECT hash, user_id, name, slot FROM playlists'));
        $this->assertSame([['track_id' => 501]], $this->rows('SELECT track_id FROM playlist_tracks'));
        $this->assertSame([['user_id' => 2]], $this->rows('SELECT user_id FROM playlist_members'));

        $this->assertSame([['hash' => 's1', 'name' => 'CKUA']], $this->rows('SELECT hash, name FROM radio_stations'));
        $this->assertSame(1, $report->count('station likes'));
        $this->assertSame([['hash' => 'pod1']], $this->rows('SELECT hash FROM podcasts'));
        $this->assertSame([['user_id' => 2, 'episode_id' => 'ep1', 'position_ms' => 90000]], $this->rows('SELECT user_id, episode_id, position_ms FROM podcast_progress'));
    }

    public function test_enrichment_fills_only_what_the_library_lacks(): void
    {
        $report = $this->import->run(echoPublic: "{$this->base}/echo");

        $this->assertSame([['track_id' => 501, 'bpm' => 120.5]], $this->rows('SELECT track_id, bpm FROM track_features'));
        $this->assertSame([['track_id' => 501, 'plain' => 'la la la', 'synced' => null]], $this->rows('SELECT track_id, plain, synced FROM track_lyrics'));

        // The first of Echo's "id/id"; the image copied onto this app's disk.
        $artist = $this->rows('SELECT musicbrainz_id, image, image_checked_at FROM artists WHERE hash = ?', [self::ARTIST])[0];
        $this->assertSame(self::MBID, $artist['musicbrainz_id']);
        $this->assertStringStartsWith('artists/', (string) $artist['image']);
        $this->assertSame('artist bytes', file_get_contents("{$this->base}/disk/{$artist['image']}"));

        // Echo looked for this one and found nothing: it is not looked for again.
        $this->assertSame([['image' => null, 'image_checked_at' => '2026-10-01 00:00:00']], $this->rows('SELECT image, image_checked_at FROM artists WHERE hash = ?', [self::QUIET]));

        $album = $this->rows('SELECT cover, dominant_color FROM albums WHERE hash = ?', [self::ALBUM])[0];
        $this->assertSame('#336699', $album['dominant_color']);
        $this->assertSame('cover bytes', file_get_contents("{$this->base}/disk/{$album['cover']}"));
        $this->assertSame(1, $report->count('album covers'));
    }

    public function test_a_cover_the_sync_found_is_kept(): void
    {
        $this->pdo->exec("UPDATE albums SET cover = 'covers/own.jpg', dominant_color = '#000000'");

        $this->import->run(echoPublic: "{$this->base}/echo");

        $this->assertSame([['cover' => 'covers/own.jpg', 'dominant_color' => '#000000']], $this->rows('SELECT cover, dominant_color FROM albums'));
    }

    public function test_a_dry_run_counts_and_writes_nothing(): void
    {
        $report = $this->import->run(dryRun: true, echoPublic: "{$this->base}/echo");

        $this->assertTrue($report->dryRun);
        $this->assertSame(2, $report->count('accounts'));
        $this->assertSame(1, $report->count('plays skipped'));
        $this->assertSame([['n' => 0]], $this->rows('SELECT COUNT(*) AS n FROM users'));
        $this->assertSame([['n' => 0]], $this->rows('SELECT COUNT(*) AS n FROM track_plays'));
        $this->assertSame([], glob("{$this->base}/disk/*/*") ?: []);
    }

    public function test_a_second_import_refuses_unless_it_replaces(): void
    {
        $this->import->run();

        try {
            $this->import->run();
            $this->fail('A second import went ahead over the first.');
        } catch (ImportRefused $e) {
            $this->assertStringContainsString('--replace', $e->getMessage());
        }

        $report = $this->import->run(replace: true);

        $this->assertSame(2, $report->count('accounts replaced'));
        $this->assertSame([['n' => 2]], $this->rows('SELECT COUNT(*) AS n FROM users'));
        // The first import's plays went with its accounts, not left behind as anyone's.
        $this->assertSame([['n' => 2]], $this->rows('SELECT COUNT(*) AS n FROM track_plays'));
        $this->assertSame([['n' => 1]], $this->rows('SELECT COUNT(*) AS n FROM playlists'));
    }

    public function test_it_says_what_to_do_first(): void
    {
        foreach ([
            'No Echo database' => fn () => $this->import->run('nowhere'),
            'not a schema name' => fn () => $this->import->run('echo; DROP TABLE users'),
            'No covers/' => fn () => $this->import->run(echoPublic: "{$this->base}/missing"),
        ] as $says => $run) {
            try {
                $run();
                $this->fail("Ran where it should say \"{$says}\".");
            } catch (ImportRefused $e) {
                $this->assertStringContainsString($says, $e->getMessage());
            }
        }

        $this->pdo->exec('DELETE FROM tracks');

        $this->expectExceptionMessage('soprano:sync');
        $this->import->run();
    }

    private function library(): void
    {
        $now = "'2026-12-01 00:00:00'";
        $this->pdo->exec("INSERT INTO artists (id, hash, name, created_at, updated_at) VALUES (11, '" . self::ARTIST . "', 'The Band', {$now}, {$now}), (12, '" . self::QUIET . "', 'Nobody Pictured', {$now}, {$now})");
        $this->pdo->exec("INSERT INTO albums (id, hash, artist_id, title, created_at, updated_at) VALUES (21, '" . self::ALBUM . "', 11, 'First', {$now}, {$now})");
        $this->pdo->exec("INSERT INTO tracks (id, hash, album_id, artist_id, path, file_size, file_mtime, mime_type, title, created_at, updated_at) VALUES (501, 'dddddddddddddddddddddddddddddddd', 21, 11, 'The Band/First/01 Opening.flac', 1, 1, 'audio/flac', 'Opening', {$now}, {$now})");
    }

    /** Echo's tables, with the columns the import reads, in the attached schema. */
    private function echo(): void
    {
        $this->pdo->exec("ATTACH DATABASE ':memory:' AS echo_import");

        foreach ([
            'users (id INTEGER PRIMARY KEY, email TEXT, role TEXT, password BLOB)',
            'clients (id INTEGER PRIMARY KEY, username TEXT, password BLOB, created_at TEXT, default_shuffle INTEGER, default_repeat TEXT, crossfade INTEGER, data_saver INTEGER, transcode INTEGER, is_admin INTEGER)',
            'artists (id INTEGER PRIMARY KEY, hash TEXT, musicbrainz_artist_id TEXT, image TEXT, image_checked_at TEXT)',
            'albums (id INTEGER PRIMARY KEY, hash TEXT, cover TEXT, dominant_color TEXT)',
            'tracks (id INTEGER PRIMARY KEY, pathname TEXT)',
            'track_meta (id INTEGER PRIMARY KEY, track_id INTEGER, lyrics TEXT, synced_lyrics TEXT, lyrics_checked_at TEXT)',
            'track_features (id INTEGER PRIMARY KEY, track_id INTEGER, bpm REAL, danceability REAL, energy REAL, avg_loudness_db REAL, dyn_complexity REAL, key_root TEXT, key_scale TEXT, key_strength REAL, zcr REAL, extractor TEXT, error TEXT, created_at TEXT, updated_at TEXT)',
            'track_plays (id INTEGER PRIMARY KEY, track_id INTEGER, client_id INTEGER, created_at TEXT, ms_played INTEGER, skipped INTEGER, source TEXT)',
            'track_likes (id INTEGER PRIMARY KEY, track_id INTEGER, client_id INTEGER, created_at TEXT)',
            'playlists (id INTEGER PRIMARY KEY, hash TEXT, client_id INTEGER, name TEXT, created_at TEXT, updated_at TEXT, slot TEXT, invite_token TEXT)',
            'playlist_tracks (id INTEGER PRIMARY KEY, playlist_id INTEGER, track_id INTEGER, created_at TEXT)',
            'playlist_members (id INTEGER PRIMARY KEY, playlist_id INTEGER, client_id INTEGER, created_at TEXT)',
            'radio_stations (id INTEGER PRIMARY KEY, hash TEXT, cover TEXT, name TEXT, country TEXT, province TEXT, city TEXT, src TEXT, created_at TEXT, updated_at TEXT)',
            'radio_station_likes (id INTEGER PRIMARY KEY, radio_station_id INTEGER, client_id INTEGER, created_at TEXT)',
            'podcasts (id INTEGER PRIMARY KEY, hash TEXT, title TEXT, publisher TEXT, description TEXT, image TEXT, thumbnail TEXT, total_episodes INTEGER, listennotes_url TEXT, created_at TEXT, updated_at TEXT)',
            'podcast_likes (id INTEGER PRIMARY KEY, podcast_id INTEGER, client_id INTEGER, created_at TEXT)',
            'podcast_progress (id INTEGER PRIMARY KEY, client_id INTEGER, episode_id TEXT, podcast_hash TEXT, podcast_title TEXT, episode_title TEXT, image TEXT, duration_sec INTEGER, position_ms INTEGER, created_at TEXT, updated_at TEXT)',
        ] as $table) {
            $this->pdo->exec("CREATE TABLE echo_import.{$table}");
        }

        // Echo kept hashes in BINARY(96), padded with NULs.
        $pad = static fn (string $plain): string => str_pad(password_hash($plain, PASSWORD_ARGON2I), 96, "\0");
        $t = '2026-09-01 10:00:00';

        $this->insert('users', ['id' => 1, 'email' => 'owner@example.test', 'role' => 'admin', 'password' => $pad('admin secret')]);
        $this->insert('clients', ['id' => 1, 'username' => 'will', 'password' => $pad('player secret'), 'created_at' => $t, 'default_shuffle' => 0, 'default_repeat' => 'off', 'crossfade' => 1, 'data_saver' => 0, 'transcode' => 1, 'is_admin' => 1]);
        $this->insert('clients', ['id' => 2, 'username' => 'Kara', 'password' => $pad('kara secret'), 'created_at' => $t, 'default_shuffle' => 1, 'default_repeat' => 'all', 'crossfade' => 0, 'data_saver' => 1, 'transcode' => 0, 'is_admin' => 0]);

        $this->insert('artists', ['id' => 1, 'hash' => self::ARTIST, 'musicbrainz_artist_id' => self::MBID . '/7f2ea1a4-0000-4000-8000-000000000000', 'image' => '/covers/artists/artist.jpg', 'image_checked_at' => '2026-10-01 00:00:00']);
        $this->insert('artists', ['id' => 2, 'hash' => self::QUIET, 'musicbrainz_artist_id' => null, 'image' => null, 'image_checked_at' => '2026-10-01 00:00:00']);
        $this->insert('albums', ['id' => 1, 'hash' => self::ALBUM, 'cover' => '/covers/album.png', 'dominant_color' => '#336699']);

        $this->insert('tracks', ['id' => 1, 'pathname' => '/music/The Band/First/01 Opening.flac']);
        $this->insert('tracks', ['id' => 2, 'pathname' => '/music/Gone/02 Moved.mp3']);
        $this->insert('track_meta', ['id' => 1, 'track_id' => 1, 'lyrics' => 'la la la', 'synced_lyrics' => '', 'lyrics_checked_at' => $t]);
        $this->insert('track_meta', ['id' => 2, 'track_id' => 2, 'lyrics' => null, 'synced_lyrics' => null, 'lyrics_checked_at' => null]);
        $this->insert('track_features', ['id' => 1, 'track_id' => 1, 'bpm' => 120.5, 'danceability' => 1.1, 'energy' => 0.5, 'avg_loudness_db' => -9.0, 'dyn_complexity' => 3.2, 'key_root' => 'A', 'key_scale' => 'minor', 'key_strength' => 0.7, 'zcr' => 0.05, 'extractor' => 'essentia', 'error' => null, 'created_at' => $t, 'updated_at' => null]);

        $this->insert('track_plays', ['id' => 1, 'track_id' => 1, 'client_id' => 1, 'created_at' => $t, 'ms_played' => 200000, 'skipped' => 0, 'source' => 'album']);
        $this->insert('track_plays', ['id' => 2, 'track_id' => 2, 'client_id' => 2, 'created_at' => $t, 'ms_played' => 1000, 'skipped' => 1, 'source' => null]);
        $this->insert('track_plays', ['id' => 3, 'track_id' => 1, 'client_id' => null, 'created_at' => $t, 'ms_played' => null, 'skipped' => null, 'source' => null]);
        $this->insert('track_likes', ['id' => 1, 'track_id' => 1, 'client_id' => 1, 'created_at' => $t]);
        $this->insert('track_likes', ['id' => 2, 'track_id' => 1, 'client_id' => 1, 'created_at' => $t]);
        $this->insert('track_likes', ['id' => 3, 'track_id' => 2, 'client_id' => 2, 'created_at' => $t]);

        $this->insert('playlists', ['id' => 1, 'hash' => 'p1', 'client_id' => 1, 'name' => 'Road trip', 'created_at' => $t, 'updated_at' => null, 'slot' => null, 'invite_token' => null]);
        $this->insert('playlist_tracks', ['id' => 1, 'playlist_id' => 1, 'track_id' => 1, 'created_at' => $t]);
        $this->insert('playlist_tracks', ['id' => 2, 'playlist_id' => 1, 'track_id' => 2, 'created_at' => $t]);
        $this->insert('playlist_members', ['id' => 1, 'playlist_id' => 1, 'client_id' => 2, 'created_at' => $t]);

        $this->insert('radio_stations', ['id' => 1, 'hash' => 's1', 'cover' => null, 'name' => 'CKUA', 'country' => 'Canada', 'province' => 'AB', 'city' => 'Edmonton', 'src' => 'https://example.test/ckua', 'created_at' => $t, 'updated_at' => null]);
        $this->insert('radio_station_likes', ['id' => 1, 'radio_station_id' => 1, 'client_id' => 1, 'created_at' => $t]);
        $this->insert('podcasts', ['id' => 1, 'hash' => 'pod1', 'title' => 'A show', 'publisher' => null, 'description' => null, 'image' => null, 'thumbnail' => null, 'total_episodes' => 10, 'listennotes_url' => null, 'created_at' => $t, 'updated_at' => null]);
        $this->insert('podcast_likes', ['id' => 1, 'podcast_id' => 1, 'client_id' => 2, 'created_at' => $t]);
        $this->insert('podcast_progress', ['id' => 1, 'client_id' => 2, 'episode_id' => 'ep1', 'podcast_hash' => 'pod1', 'podcast_title' => 'A show', 'episode_title' => 'One', 'image' => null, 'duration_sec' => 1800, 'position_ms' => 90000, 'created_at' => $t, 'updated_at' => null]);
    }

    /** @param array<string, mixed> $row */
    private function insert(string $table, array $row): void
    {
        $this->pdo->prepare(sprintf('INSERT INTO echo_import.%s (%s) VALUES (%s)', $table, implode(', ', array_keys($row)), implode(', ', array_fill(0, count($row), '?'))))
            ->execute(array_values($row));
    }

    /**
     * @param list<mixed> $params
     *
     * @return list<array<string, mixed>>
     */
    private function rows(string $sql, array $params = []): array
    {
        $statement = $this->pdo->prepare($sql);
        $statement->execute($params);

        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }
}
