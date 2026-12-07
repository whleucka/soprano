<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Config\LibraryConfig;
use App\Library\CoverArt;
use App\Library\Identity;
use App\Library\LibrarySync;
use App\Library\TagReader;
use App\Library\TracksAdded;
use App\Repositories\AlbumRepository;
use App\Repositories\ArtistRepository;
use App\Repositories\TrackRepository;
use App\Tests\Support\TestSchema;
use Hydra\Database\PdoConnection;
use Hydra\Filesystem\LocalPublicStorage;
use Nyholm\Psr7\Factory\Psr17Factory;
use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\NullLogger;

/**
 * The sync over a copy of tests/Fixtures/music, so each test can change the
 * library under it: retag a file, delete one, empty the root.
 */
#[CoversClass(LibrarySync::class)]
#[CoversClass(CoverArt::class)]
final class LibrarySyncTest extends TestCase
{
    private string $root;

    private string $disk;

    private PDO $pdo;

    private LibrarySync $sync;

    /** What the sync dispatched, in order. */
    private RecordingDispatcher $events;

    protected function setUp(): void
    {
        $base = sys_get_temp_dir() . '/soprano-sync-' . bin2hex(random_bytes(4));
        $this->root = "{$base}/music";
        $this->disk = "{$base}/public";
        mkdir($this->disk, 0o777, true);
        self::copy(dirname(__DIR__) . '/Fixtures/music', $this->root);

        $this->events = new RecordingDispatcher();
        $this->pdo = TestSchema::connect();
        $db = new PdoConnection($this->pdo);
        $this->sync = $this->syncOver($this->root, $db);
    }

    protected function tearDown(): void
    {
        self::remove(dirname($this->root));
    }

    public function test_a_first_sync_adds_every_audio_file_once(): void
    {
        $result = $this->sync->sync();

        $this->assertTrue($result->ok());
        // Five audio files: the ticks-suffixed copy and notes.txt are not counted.
        $this->assertSame(5, $result->scanned);
        $this->assertSame(5, $result->added);
        $this->assertSame(0, $result->failed);
        $this->assertSame(
            ['Album A', 'Hits Comp', TagReader::UNKNOWN_ALBUM],
            $this->column('SELECT title FROM albums ORDER BY title'),
        );
        $this->assertSame(
            ['Artist One', 'Band X', 'Band Y', TagReader::UNKNOWN_ARTIST, Identity::VARIOUS_ARTISTS],
            $this->column('SELECT name FROM artists ORDER BY name'),
        );
    }

    public function test_added_tracks_are_announced_once_and_unchanged_ones_not_at_all(): void
    {
        $this->sync->sync();
        $this->sync->sync();

        $this->assertCount(1, $this->events->dispatched);
        $event = $this->events->dispatched[0];
        $this->assertInstanceOf(TracksAdded::class, $event);
        $this->assertSame(array_map('intval', $this->column('SELECT id FROM tracks ORDER BY id')), $event->trackIds);
    }

    public function test_a_compilation_is_one_album_by_various_artists_performed_by_each(): void
    {
        $this->sync->sync();

        $rows = $this->pdo->query(
            "SELECT aa.name AS album_artist, ar.name AS performer FROM tracks t
             JOIN albums al ON al.id = t.album_id JOIN artists aa ON aa.id = al.artist_id
             JOIN artists ar ON ar.id = t.artist_id WHERE al.title = 'Hits Comp' ORDER BY t.track_number",
        )->fetchAll();

        $this->assertSame([
            ['album_artist' => Identity::VARIOUS_ARTISTS, 'performer' => 'Band X'],
            ['album_artist' => Identity::VARIOUS_ARTISTS, 'performer' => 'Band Y'],
        ], $rows);
    }

    public function test_covers_come_from_the_file_or_the_folder_and_land_on_the_disk(): void
    {
        $this->sync->sync();

        $covers = $this->pdo->query('SELECT title, cover, dominant_color FROM albums ORDER BY title')->fetchAll(PDO::FETCH_UNIQUE);

        $this->assertStringEndsWith('.png', (string) $covers['Album A']['cover'], 'embedded, kept as the PNG it was');
        $this->assertSame('#bf2e20', $covers['Album A']['dominant_color'], 'the red the fixture embeds, as GD reads it');
        $this->assertStringEndsWith('.jpg', (string) $covers['Hits Comp']['cover'], 'the folder cover.jpg');
        $this->assertNull($covers[TagReader::UNKNOWN_ALBUM]['cover']);
        $this->assertFileExists("{$this->disk}/{$covers['Album A']['cover']}");
    }

    public function test_an_album_first_seen_without_art_takes_the_cover_a_later_track_has(): void
    {
        $first = "{$this->root}/Artist One/Album A/01 First.mp3";
        $aside = dirname($this->root) . '/first.mp3';
        rename($first, $aside);
        $this->sync->sync();
        $this->assertSame([null], $this->column("SELECT cover FROM albums WHERE title = 'Album A'"));

        rename($aside, $first);
        $this->sync->sync();

        $this->assertStringEndsWith('.png', (string) $this->column("SELECT cover FROM albums WHERE title = 'Album A'")[0]);
    }

    public function test_a_tag_with_two_musicbrainz_ids_keeps_the_first_and_its_hash(): void
    {
        // Picard joins the ids of a track credited to two artists with "/".
        mkdir("{$this->root}/Pair/Together", 0o777, true);
        copy(dirname(__DIR__) . '/Fixtures/mbid/01 Duet.flac', "{$this->root}/Pair/Together/01 Duet.flac");

        $this->sync->sync();

        $artist = $this->pdo->query("SELECT musicbrainz_id FROM artists WHERE name = 'Pair'")->fetch(PDO::FETCH_ASSOC);
        $album = $this->pdo->query("SELECT hash, musicbrainz_id FROM albums WHERE title = 'Together'")->fetch(PDO::FETCH_ASSOC);

        $this->assertSame('0383dadf-2a4e-4d10-a46a-e9e041da8eb3', $artist['musicbrainz_id']);
        $this->assertSame('11111111-2222-4333-8444-555555555555', $album['musicbrainz_id']);
        // The album's hash is the whole tag's, as Echo made it, so links and the import still join.
        $this->assertSame(md5('11111111-2222-4333-8444-555555555555/66666666-7777-4888-9999-aaaaaaaaaaaa'), $album['hash']);
    }

    public function test_an_unchanged_library_is_not_read_again(): void
    {
        $this->sync->sync();
        $result = $this->sync->sync();

        $this->assertSame(5, $result->unchanged);
        $this->assertSame(0, $result->added + $result->updated + $result->removed);
    }

    public function test_a_changed_file_is_reread_in_place_keeping_its_id(): void
    {
        $this->sync->sync();
        $path = 'Untagged/mystery.mp3';
        $id = $this->trackId($path);
        $this->pdo->exec("INSERT INTO track_likes (user_id, track_id) VALUES (1, {$id})");

        // Stands in for a retag: what sync sees of one is a new mtime.
        touch("{$this->root}/{$path}", time() + 60);
        $result = $this->sync->sync();

        $this->assertSame(1, $result->updated);
        $this->assertSame($id, $this->trackId($path));
        $this->assertSame([$id], array_map('intval', $this->column('SELECT track_id FROM track_likes')));
    }

    public function test_a_missing_file_is_removed_with_the_album_artist_and_cover_it_leaves_empty(): void
    {
        $this->sync->sync();
        $cover = (string) $this->column("SELECT cover FROM albums WHERE title = 'Hits Comp'")[0];

        unlink("{$this->root}/Comp/01 Song X.flac");
        unlink("{$this->root}/Comp/02 Song Y.flac");
        $result = $this->sync->sync();

        $this->assertSame(2, $result->removed);
        $this->assertSame([], $this->column("SELECT id FROM albums WHERE title = 'Hits Comp'"));
        $this->assertSame([], $this->column("SELECT id FROM artists WHERE name IN ('Band X', 'Band Y', 'Various Artists')"));
        $this->assertFileDoesNotExist("{$this->disk}/{$cover}");
    }

    public function test_an_empty_root_removes_nothing(): void
    {
        $this->sync->sync();
        $empty = dirname($this->root) . '/unmounted';
        mkdir($empty);

        $result = $this->syncOver($empty, new PdoConnection($this->pdo))->sync();

        $this->assertTrue($result->ok());
        $this->assertSame(0, $result->removed);
        $this->assertCount(5, $this->column('SELECT id FROM tracks'));
    }

    public function test_a_missing_root_is_an_error_that_says_what_to_set(): void
    {
        $result = $this->syncOver('/nowhere/at/all', new PdoConnection($this->pdo))->sync();

        $this->assertFalse($result->ok());
        $this->assertStringContainsString('MUSIC_DIR', (string) $result->error);
    }

    public function test_covers_can_be_read_again_for_albums_without_one(): void
    {
        $this->sync->sync();
        $this->pdo->exec("UPDATE albums SET cover = NULL, dominant_color = NULL WHERE title = 'Album A'");

        $covers = $this->sync->covers();

        $this->assertSame(['checked' => 2, 'updated' => 1], $covers, 'Album A again; Unknown Album still has none');
        $this->assertNotNull($this->column("SELECT cover FROM albums WHERE title = 'Album A'")[0]);
    }

    private function syncOver(string $root, PdoConnection $db): LibrarySync
    {
        $streams = new Psr17Factory();

        return new LibrarySync(
            new LibraryConfig($root),
            new TagReader(),
            new CoverArt(new LocalPublicStorage($this->disk, '/storage', $streams), $streams),
            new ArtistRepository($db),
            new AlbumRepository($db),
            new TrackRepository($db),
            new NullLogger(),
            $this->events,
        );
    }

    private function trackId(string $path): int
    {
        return (int) $this->column('SELECT id FROM tracks WHERE hash = ' . $this->pdo->quote(Identity::track($path)))[0];
    }

    /** @return list<mixed> */
    private function column(string $sql): array
    {
        return $this->pdo->query($sql)->fetchAll(PDO::FETCH_COLUMN);
    }

    private static function copy(string $from, string $to): void
    {
        mkdir($to, 0o777, true);

        foreach (new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($from, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST,
        ) as $item) {
            $target = $to . '/' . substr($item->getPathname(), strlen($from) + 1);
            $item->isDir() ? mkdir($target) : copy($item->getPathname(), $target);
        }
    }

    private static function remove(string $dir): void
    {
        foreach (new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        ) as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }

        rmdir($dir);
    }
}

final class RecordingDispatcher implements EventDispatcherInterface
{
    /** @var list<object> */
    public array $dispatched = [];

    public function dispatch(object $event): object
    {
        $this->dispatched[] = $event;

        return $event;
    }
}
