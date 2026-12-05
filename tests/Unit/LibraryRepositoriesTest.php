<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Entities\Album;
use App\Entities\Artist;
use App\Entities\Track;
use App\Repositories\AlbumRepository;
use App\Repositories\ArtistRepository;
use App\Repositories\TrackRepository;
use App\Tests\Support\TestSchema;
use Hydra\Database\PdoConnection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ArtistRepository::class)]
#[CoversClass(AlbumRepository::class)]
#[CoversClass(TrackRepository::class)]
final class LibraryRepositoriesTest extends TestCase
{
    private ArtistRepository $artists;

    private AlbumRepository $albums;

    private TrackRepository $tracks;

    protected function setUp(): void
    {
        $db = new PdoConnection(TestSchema::connect());
        $this->artists = new ArtistRepository($db);
        $this->albums = new AlbumRepository($db);
        $this->tracks = new TrackRepository($db);
    }

    public function test_a_compilation_reads_back_with_album_and_track_artists_apart(): void
    {
        $various = $this->artists->create(new Artist(md5('various artists'), 'Various Artists', null, null, null));
        $prodigy = $this->artists->create(new Artist(md5('the prodigy'), 'The Prodigy', null, null, null));
        $album = $this->albums->create(new Album(
            md5('big shiny tunes 2'),
            $various,
            'Big Shiny Tunes 2',
            1997,
            'Alternative',
            null,
            null,
            -7.5,
            0.987654,
            null,
        ));
        $path = 'Big Shiny Tunes 2/01 Breathe.mp3';
        $id = $this->tracks->create(new Track(
            md5($path),
            $album,
            $prodigy,
            $path,
            8_123_456,
            1_733_400_000,
            'audio/mpeg',
            'Breathe',
            1,
            1,
            335_000,
            320_000,
            null,
            1997,
            -6.25,
            1.0,
        ));

        $track = $this->tracks->findByHash(md5($path));

        $this->assertNotNull($track);
        $this->assertSame($id, $track->id);
        $this->assertSame($prodigy, $track->artistId);
        $this->assertSame($various, $this->albums->find($track->albumId)?->artistId);
        $this->assertSame('Breathe', $track->title);
        $this->assertSame(335_000, $track->lengthMs);
        $this->assertNull($track->genre, 'unknown is NULL, not an empty string');
        $this->assertSame(-6.25, $track->replaygainGain);
        $this->assertNotNull($track->createdAt);
    }

    public function test_an_album_with_nothing_known_keeps_its_nulls(): void
    {
        $artist = $this->artists->create(new Artist(md5('trivium'), 'Trivium', null, null, null));
        $id = $this->albums->create(new Album(md5('x'), $artist, 'Crown in the Grave', null, null, null, null, null, null, null));

        $album = $this->albums->find($id);

        $this->assertNotNull($album);
        $this->assertNull($album->year);
        $this->assertNull($album->replaygainGain);
        $this->assertSame(md5('x'), $album->hash);
    }

    public function test_a_hash_is_unique(): void
    {
        $this->artists->create(new Artist(md5('trivium'), 'Trivium', null, null, null));

        $this->expectException(\PDOException::class);
        $this->artists->create(new Artist(md5('trivium'), 'TRIVIUM', null, null, null));
    }

    public function test_delete_says_whether_there_was_a_row(): void
    {
        $id = $this->artists->create(new Artist(md5('a'), 'A', null, null, null));

        $this->assertTrue($this->artists->delete($id));
        $this->assertFalse($this->artists->delete($id));
        $this->assertNull($this->artists->find($id));
        $this->assertNull($this->artists->findByHash(md5('a')));
    }
}
