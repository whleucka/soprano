<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Library\Identity;
use App\Library\TagReader;
use App\Library\Tags;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Against tests/Fixtures/music, which tests/Fixtures/make-music.sh builds:
 * one file for each way a rip can be tagged that sync has to settle.
 */
#[CoversClass(TagReader::class)]
final class TagReaderTest extends TestCase
{
    private function read(string $path): Tags
    {
        $tags = (new TagReader())->read(dirname(__DIR__) . '/Fixtures/music/' . $path);
        $this->assertNotNull($tags, "getID3 read nothing from {$path}");

        return $tags;
    }

    public function test_an_ordinary_track(): void
    {
        $tags = $this->read('Artist One/Album A/01 First.mp3');

        $this->assertSame('Artist One', $tags->artist);
        $this->assertSame('Artist One', $tags->albumArtist);
        $this->assertSame('Album A', $tags->album);
        $this->assertSame('First', $tags->title);
        $this->assertSame(1, $tags->trackNumber, '"1/2" is track 1');
        $this->assertSame(1, $tags->discNumber);
        $this->assertSame(2001, $tags->year);
        $this->assertSame('Rock', $tags->genre);
        $this->assertSame('audio/mpeg', $tags->mimeType);
        $this->assertGreaterThan(0, $tags->lengthMs);
        $this->assertNotNull($tags->cover, 'the embedded picture');
    }

    public function test_replaygain_written_as_a_txxx_frame_is_read(): void
    {
        $tags = $this->read('Artist One/Album A/01 First.mp3');

        $this->assertSame(-6.25, $tags->trackGain);
        $this->assertSame(0.95, $tags->trackPeak);
    }

    public function test_the_compilation_flag_makes_the_album_artist_various_artists(): void
    {
        $tags = $this->read('Comp/01 Song X.flac');

        $this->assertSame('Band X', $tags->artist);
        $this->assertSame(Identity::VARIOUS_ARTISTS, $tags->albumArtist);
    }

    public function test_va_is_spelled_various_artists(): void
    {
        $tags = $this->read('Comp/02 Song Y.flac');

        $this->assertSame('Band Y', $tags->artist);
        $this->assertSame(Identity::VARIOUS_ARTISTS, $tags->albumArtist);
    }

    public function test_a_vorbis_date_is_the_year_but_not_the_hashed_year(): void
    {
        $tags = $this->read('Comp/01 Song X.flac');

        $this->assertSame(1997, $tags->year);
        $this->assertSame('', $tags->albumYearTag, 'Echo hashed YEAR alone; DATE must not move the hash');
    }

    public function test_an_untagged_file_falls_back_to_unknowns_and_its_name(): void
    {
        $tags = $this->read('Untagged/mystery.mp3');

        $this->assertSame(TagReader::UNKNOWN_ARTIST, $tags->artist);
        $this->assertSame(TagReader::UNKNOWN_ARTIST, $tags->albumArtist);
        $this->assertSame(TagReader::UNKNOWN_ALBUM, $tags->album);
        $this->assertSame('mystery', $tags->title);
        $this->assertNull($tags->year);
        $this->assertNull($tags->genre);
        $this->assertNull($tags->trackNumber);
    }

    public function test_a_file_that_is_not_audio_reads_as_nothing(): void
    {
        $this->assertNull((new TagReader())->read(dirname(__DIR__) . '/Fixtures/music/Comp/notes.txt'));
    }
}
