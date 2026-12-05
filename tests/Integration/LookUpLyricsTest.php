<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Config\LibraryConfig;
use App\Entities\Album;
use App\Entities\Artist;
use App\Entities\Track;
use App\Jobs\LookUpLyrics;
use App\Library\Identity;
use App\Library\Lrclib;
use App\Library\TagReader;
use App\Repositories\AlbumRepository;
use App\Repositories\ArtistRepository;
use App\Repositories\TrackLyricsRepository;
use App\Repositories\TrackRepository;
use App\Tests\Support\FakeHttp;
use App\Tests\Support\TestSchema;
use Hydra\Database\PdoConnection;
use Hydra\HttpClient\NetworkException;
use Hydra\HttpClient\Testing\FakeClient;
use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(LookUpLyrics::class)]
#[CoversClass(TrackLyricsRepository::class)]
final class LookUpLyricsTest extends TestCase
{
    private PdoConnection $db;

    private TrackLyricsRepository $lyrics;

    protected function setUp(): void
    {
        $this->db = new PdoConnection(TestSchema::connect());
        $this->lyrics = new TrackLyricsRepository($this->db);
    }

    public function test_lyrics_found_at_lrclib_are_recorded(): void
    {
        $id = $this->track('Artist One', 'Artist One/Album A/01 First.mp3');
        $http = FakeHttp::script([[200, '{"plainLyrics":"words","syncedLyrics":"[00:00.10] words"}']]);

        $this->job($http)->handle(['track' => $id]);

        $this->assertSame(['plain' => 'words', 'synced' => '[00:00.10] words'], $this->lyrics->find($id));
    }

    public function test_a_miss_is_recorded_and_not_looked_for_again(): void
    {
        $id = $this->track('Artist One', 'Artist One/Album A/01 First.mp3');
        $http = FakeHttp::script([[404, '']]);

        $this->job($http)->handle(['track' => $id]);
        $this->job($http)->handle(['track' => $id]);

        $this->assertSame(['plain' => null, 'synced' => null], $this->lyrics->find($id));
        $this->assertCount(1, $http->sent());
        $this->assertSame([], $this->lyrics->unchecked(10));
    }

    public function test_various_artists_is_not_asked_about(): void
    {
        $id = $this->track(Identity::VARIOUS_ARTISTS, 'Comp/01 Song X.flac');
        $http = FakeHttp::script([]);

        $this->job($http)->handle(['track' => $id]);

        $this->assertSame([], $http->sent());
        $this->assertSame(['plain' => null, 'synced' => null], $this->lyrics->find($id));
    }

    public function test_a_failed_request_throws_and_records_nothing(): void
    {
        $id = $this->track('Artist One', 'Artist One/Album A/01 First.mp3');

        try {
            $this->job(FakeHttp::script([null]))->handle(['track' => $id]);
            $this->fail('expected the request failure to reach the queue');
        } catch (NetworkException) {
        }

        $this->assertNull($this->lyrics->find($id));
        $this->assertSame([$id], $this->lyrics->unchecked(10));
    }

    public function test_a_track_deleted_since_it_was_queued_is_skipped(): void
    {
        $this->job(FakeHttp::script([]))->handle(['track' => 999]);

        $this->assertNull($this->lyrics->find(999));
    }

    private function job(FakeClient $http): LookUpLyrics
    {
        return new LookUpLyrics(
            new TrackRepository($this->db),
            $this->lyrics,
            new TagReader(),
            new Lrclib($http, new Psr17Factory(), intervalUs: 0),
            new LibraryConfig(dirname(__DIR__) . '/Fixtures/music'),
        );
    }

    private function track(string $artist, string $path): int
    {
        $artistId = (new ArtistRepository($this->db))->create(new Artist(Identity::artist($artist), $artist, null, null, null));
        $albumId = (new AlbumRepository($this->db))->create(new Album(md5($path), $artistId, 'Album', null, null, null, null, null, null, null));

        return (new TrackRepository($this->db))->create(new Track(
            Identity::track($path),
            $albumId,
            $artistId,
            $path,
            1,
            1,
            'audio/mpeg',
            'Title',
            null,
            1,
            200_000,
            null,
            null,
            null,
            null,
            null,
        ));
    }
}
