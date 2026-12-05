<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Config\LibraryConfig;
use App\Config\TranscodeConfig;
use App\Jobs\EncodeTrack;
use App\Library\Transcoder;
use App\Repositories\TrackTranscodeRepository;
use App\Tests\Support\TestSchema;
use Hydra\Database\PdoConnection;
use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/** Real ffmpeg on the fixture library; skipped where there is none. */
#[CoversClass(EncodeTrack::class)]
#[CoversClass(Transcoder::class)]
#[CoversClass(TrackTranscodeRepository::class)]
final class EncodeTrackTest extends TestCase
{
    private const FLAC = 'Comp/01 Song X.flac';
    private const MP3 = 'Artist One/Album A/02 Second.mp3';

    private PDO $pdo;

    private TrackTranscodeRepository $transcodes;

    private Transcoder $transcoder;

    /** Empty until setUp gets past the ffmpeg check; tearDown runs after a skip too. */
    private string $cache = '';

    protected function setUp(): void
    {
        if (trim((string) shell_exec('command -v ffmpeg')) === '') {
            $this->markTestSkipped('ffmpeg is not installed here; the php image has it.');
        }

        $this->pdo = TestSchema::connect();
        $this->transcodes = new TrackTranscodeRepository(new PdoConnection($this->pdo));
        $this->cache = sys_get_temp_dir() . '/soprano-transcode-' . bin2hex(random_bytes(4));
        $this->transcoder = new Transcoder(new TranscodeConfig($this->cache, '64k'));

        $this->pdo->exec("INSERT INTO artists (id, hash, name) VALUES (1, 'a', 'A')");
        $this->pdo->exec("INSERT INTO albums (id, hash, artist_id, title) VALUES (1, 'b', 1, 'B')");
        $this->track(1, 'flac1', self::FLAC);
        $this->track(2, 'mp3', self::MP3);
    }

    protected function tearDown(): void
    {
        if ($this->cache === '') {
            return;
        }

        array_map('unlink', glob("{$this->cache}/*") ?: []);
        @rmdir($this->cache);
    }

    public function test_a_lossless_track_is_encoded_once(): void
    {
        $this->assertSame([1, 2], $this->transcodes->due(10));

        $this->job()->handle(['track' => 1]);

        $file = $this->transcoder->file('flac1');
        $this->assertFileExists($file);
        $this->assertSame('opus', trim((string) shell_exec('ffprobe -v error -select_streams a:0 -show_entries stream=codec_name -of default=nokey=1:noprint_wrappers=1 ' . escapeshellarg($file))));
        $this->assertSame(['needed' => true, 'mtime' => $this->mtime(self::FLAC), 'gain' => null, 'bytes' => filesize($file)], $this->transcodes->find(1));

        $before = filemtime($file);
        clearstatcache();
        $this->job()->handle(['track' => 1]);
        $this->assertSame($before, filemtime($file), 'a fresh encode is left alone');
        $this->assertSame([2], $this->transcodes->due(10));
    }

    public function test_a_compressed_track_is_recorded_as_needing_none(): void
    {
        $this->job()->handle(['track' => 2]);

        $this->assertFileDoesNotExist($this->transcoder->file('mp3'));
        $this->assertFalse($this->transcodes->find(2)['needed'] ?? null);
        $this->assertSame([1], $this->transcodes->due(10));
    }

    public function test_shrink_encodes_a_lossy_track_without_calling_it_needed(): void
    {
        $this->job()->handle(['track' => 2]);
        $this->job()->handle(['track' => 2, 'shrink' => true]);

        $this->assertFileExists($this->transcoder->file('mp3'));
        $state = $this->transcodes->find(2);
        $this->assertFalse($state['needed'] ?? null);
        $this->assertNotNull($state['bytes'] ?? null);
        $this->assertSame([1], $this->transcodes->due(10), 'a shrunk encode is not the nightly run\'s to redo');

        $this->job()->handle(['track' => 2]);
        $this->assertFileExists($this->transcoder->file('mp3'), 'a plain check of the same file keeps it');

        $this->pdo->exec('UPDATE tracks SET file_mtime = file_mtime + 1 WHERE id = 2');
        $this->job()->handle(['track' => 2]);
        $this->assertFileDoesNotExist($this->transcoder->file('mp3'), 'a retag clears it');
    }

    public function test_a_gain_learned_after_the_encode_makes_it_due_again(): void
    {
        $this->job()->handle(['track' => 1]);
        $this->pdo->exec("INSERT INTO track_features (track_id, extractor, avg_loudness_db) VALUES (1, 'test', -14.2)");

        $this->assertContains(1, $this->transcodes->due(10));

        $this->job()->handle(['track' => 1]);

        $this->assertSame(-10.0, $this->transcodes->find(1)['gain'] ?? null);
        $this->assertNotContains(1, $this->transcodes->due(10));
    }

    public function test_a_retagged_source_makes_it_due_again(): void
    {
        $this->job()->handle(['track' => 1]);
        $this->pdo->exec('UPDATE tracks SET file_mtime = file_mtime + 1 WHERE id = 1');

        $this->assertContains(1, $this->transcodes->due(10));
    }

    public function test_a_source_ffmpeg_cannot_read_throws_for_a_retry(): void
    {
        $bad = sys_get_temp_dir() . '/soprano-bad-' . bin2hex(random_bytes(4));
        mkdir($bad);
        file_put_contents("{$bad}/broken.flac", 'not audio');
        $this->pdo->exec("UPDATE tracks SET path = 'broken.flac' WHERE id = 1");

        try {
            $this->expectExceptionMessage('ffmpeg could not encode broken.flac');
            (new EncodeTrack($this->transcodes, $this->transcoder, new LibraryConfig($bad)))->handle(['track' => 1]);
        } finally {
            $this->assertNull($this->transcodes->find(1));
            $this->assertSame([], glob("{$this->cache}/*") ?: [], 'no half-written file is left');
            unlink("{$bad}/broken.flac");
            rmdir($bad);
        }
    }

    private function job(): EncodeTrack
    {
        return new EncodeTrack($this->transcodes, $this->transcoder, new LibraryConfig(dirname(__DIR__) . '/Fixtures/music'));
    }

    private function track(int $id, string $hash, string $path): void
    {
        $this->pdo->prepare("INSERT INTO tracks (id, hash, album_id, artist_id, path, file_size, file_mtime, mime_type, title) VALUES (?, ?, 1, 1, ?, 1, ?, 'audio/x', 'T')")
            ->execute([$id, $hash, $path, $this->mtime($path)]);
    }

    private function mtime(string $path): int
    {
        return (int) filemtime(dirname(__DIR__) . "/Fixtures/music/{$path}");
    }
}
