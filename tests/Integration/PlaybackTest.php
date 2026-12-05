<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Config\LibraryConfig;
use App\Config\TranscodeConfig;
use App\Library\Transcoder;
use App\Player\Playback;
use App\Player\Stream;
use App\Repositories\PreferenceRepository;
use App\Repositories\TrackRepository;
use App\Repositories\TrackTranscodeRepository;
use App\Tests\Support\TestSchema;
use Hydra\Database\PdoConnection;
use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(Playback::class)]
final class PlaybackTest extends TestCase
{
    private const FLAC = 'Comp/01 Song X.flac';

    private PDO $pdo;

    private Playback $playback;

    private TrackTranscodeRepository $transcodes;

    private TrackRepository $tracks;

    private string $cache;

    protected function setUp(): void
    {
        $this->pdo = TestSchema::connect();
        $db = new PdoConnection($this->pdo);
        $this->cache = sys_get_temp_dir() . '/soprano-playback-' . bin2hex(random_bytes(4));
        mkdir($this->cache);
        $this->transcodes = new TrackTranscodeRepository($db);
        $this->tracks = new TrackRepository($db);
        $this->playback = new Playback(
            new LibraryConfig(dirname(__DIR__) . '/Fixtures/music'),
            $this->transcodes,
            new Transcoder(new TranscodeConfig($this->cache)),
            new PreferenceRepository($db),
            new TranscodeConfig($this->cache, '128k'),
        );

        $this->pdo->exec("INSERT INTO users (id, username, email, password_hash) VALUES (1, 'u', 'u@example.com', 'x')");
        $this->pdo->exec("INSERT INTO artists (id, hash, name) VALUES (1, 'a', 'A')");
        $this->pdo->exec("INSERT INTO albums (id, hash, artist_id, title) VALUES (1, 'b', 1, 'B')");
        $this->pdo->prepare("INSERT INTO tracks (id, hash, album_id, artist_id, path, file_size, file_mtime, mime_type, title, replaygain_gain) VALUES (1, ?, 1, 1, ?, 1, ?, 'audio/flac', 'T', -7.5)")
            ->execute([str_repeat('f', 32), self::FLAC, filemtime(dirname(__DIR__) . '/Fixtures/music/' . self::FLAC)]);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob("{$this->cache}/*") ?: []);
        rmdir($this->cache);
    }

    public function test_before_its_encode_a_flac_plays_from_source_with_the_gain_on_the_player(): void
    {
        $stream = $this->choose();

        $this->assertSame(Stream::SOURCE, $stream->variant);
        $this->assertSame('audio/flac', $stream->contentType);
        $this->assertSame(-7.5, $stream->clientGain);
        $this->assertTrue($stream->encodePending);
    }

    public function test_with_its_encode_it_plays_the_opus_and_the_player_applies_nothing(): void
    {
        $this->encoded(-7.5);

        $stream = $this->choose();

        $this->assertSame(Stream::OPUS, $stream->variant);
        $this->assertSame('audio/ogg', $stream->contentType);
        $this->assertSame(0.0, $stream->clientGain);
        $this->assertFalse($stream->encodePending);
    }

    public function test_an_encode_made_with_an_older_gain_is_corrected_by_the_player(): void
    {
        $this->encoded(null);

        $this->assertSame(-7.5, $this->choose()->clientGain);
    }

    public function test_an_encode_of_an_older_file_is_not_sent(): void
    {
        $this->encoded(-7.5);
        $this->pdo->exec('UPDATE tracks SET file_mtime = file_mtime + 1');

        $stream = $this->choose();
        $this->assertSame(Stream::SOURCE, $stream->variant);
        $this->assertTrue($stream->encodePending);
    }

    public function test_someone_who_turned_encodes_off_always_gets_the_source(): void
    {
        $this->encoded(-7.5);
        (new PreferenceRepository(new PdoConnection($this->pdo)))->set(1, Playback::PREFERENCE, '0');

        $stream = $this->choose();
        $this->assertSame(Stream::SOURCE, $stream->variant);
        $this->assertSame(-7.5, $stream->clientGain);
        $this->assertFalse($stream->encodePending);
    }

    public function test_a_track_that_needs_no_encode_is_not_pending(): void
    {
        $track = $this->tracks->find(1);
        $this->assertNotNull($track);
        $this->transcodes->record(1, false, $track->fileMtime, null, null);

        $this->assertFalse($this->choose()->encodePending);
    }

    public function test_data_saver_shrinks_a_big_lossy_file_and_only_for_its_listener(): void
    {
        // A 320k MP3 of 100 s: 4 MB against an encode of 1.6 MB.
        $this->pdo->exec("UPDATE tracks SET mime_type = 'audio/mpeg', file_size = 4000000, length_ms = 100000");
        $track = $this->tracks->find(1);
        $this->assertNotNull($track);
        $this->transcodes->record(1, false, $track->fileMtime, null, null);
        $prefs = new PreferenceRepository(new PdoConnection($this->pdo));
        $prefs->set(1, Playback::DATA_SAVER, '1');

        $before = $this->choose();
        $this->assertSame(Stream::SOURCE, $before->variant);
        $this->assertTrue($before->encodePending);
        $this->assertTrue($before->shrink);

        file_put_contents("{$this->cache}/{$track->hash}.opus", 'opus');
        $this->transcodes->record(1, false, $track->fileMtime, -7.5, 4);
        $this->assertSame(Stream::OPUS, $this->choose()->variant);

        $prefs->set(1, Playback::DATA_SAVER, '0');
        $without = $this->choose();
        $this->assertSame(Stream::SOURCE, $without->variant, 'the encode is not for anyone else');
        $this->assertFalse($without->encodePending);
    }

    public function test_data_saver_leaves_a_small_lossy_file_alone(): void
    {
        // A 96k MP3 of 100 s is already smaller than a 128k encode.
        $this->pdo->exec("UPDATE tracks SET mime_type = 'audio/mpeg', file_size = 1200000, length_ms = 100000");
        $track = $this->tracks->find(1);
        $this->assertNotNull($track);
        $this->transcodes->record(1, false, $track->fileMtime, null, null);
        (new PreferenceRepository(new PdoConnection($this->pdo)))->set(1, Playback::DATA_SAVER, '1');

        $stream = $this->choose();
        $this->assertSame(Stream::SOURCE, $stream->variant);
        $this->assertFalse($stream->encodePending);
        $this->assertFalse($this->playback->worthShrinking($track));
    }

    private function choose(): Stream
    {
        $track = $this->tracks->find(1);
        $this->assertNotNull($track);
        $stream = $this->playback->choose($track, 1);
        $this->assertNotNull($stream);

        return $stream;
    }

    private function encoded(?float $gain): void
    {
        $track = $this->tracks->find(1);
        $this->assertNotNull($track);
        file_put_contents("{$this->cache}/{$track->hash}.opus", 'opus');
        $this->transcodes->record(1, true, $track->fileMtime, $gain, 4);
    }
}
