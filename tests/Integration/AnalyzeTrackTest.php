<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Config\LibraryConfig;
use App\Jobs\AnalyzeTrack;
use App\Jobs\EncodeTrack;
use App\Library\Essentia;
use App\Library\TracksAdded;
use App\Listeners\QueueEnrichmentListener;
use App\Repositories\ArtistRepository;
use App\Repositories\TrackFeatureRepository;
use App\Repositories\TrackRepository;
use App\Tests\Support\TestSchema;
use Hydra\Database\PdoConnection;
use Hydra\Queue\Testing\FakeQueue;
use Hydra\Queue\Testing\QueuedJob;
use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(AnalyzeTrack::class)]
#[CoversClass(Essentia::class)]
#[CoversClass(TrackFeatureRepository::class)]
final class AnalyzeTrackTest extends TestCase
{
    private PDO $pdo;

    private TrackFeatureRepository $features;

    private FakeQueue $queue;

    private string $library;

    protected function setUp(): void
    {
        $this->pdo = TestSchema::connect();
        $this->features = new TrackFeatureRepository(new PdoConnection($this->pdo));
        $this->queue = new FakeQueue();
        $this->library = sys_get_temp_dir() . '/soprano-analyze-' . bin2hex(random_bytes(4));
        mkdir($this->library);

        $this->pdo->exec("INSERT INTO artists (id, hash, name) VALUES (1, 'a', 'A')");
        $this->pdo->exec("INSERT INTO albums (id, hash, artist_id, title) VALUES (1, 'b', 1, 'B')");
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob("{$this->library}/*") ?: []);
        rmdir($this->library);
    }

    public function test_features_are_recorded_and_an_untagged_track_queues_its_encode(): void
    {
        $this->track(1, 'song.flac', null);

        $this->job()->handle(['track' => 1]);

        $row = $this->features->find(1);
        $this->assertSame(-10.0, (float) ($row['avg_loudness_db'] ?? 0));
        $this->assertSame('minor', $row['key_scale'] ?? null);
        $this->assertNotNull($row);
        $this->assertNull($row['error']);
        $this->assertSame([[EncodeTrack::class, ['track' => 1]]], $this->pushed());
    }

    public function test_a_tagged_track_keeps_its_encode(): void
    {
        $this->track(1, 'song.flac', -6.5);

        $this->job()->handle(['track' => 1]);

        $this->assertTrue($this->features->analysed(1));
        $this->assertSame([], $this->pushed(), 'the tag is the gain, so the features change nothing');
    }

    public function test_an_undecodable_file_is_recorded_and_not_tried_again(): void
    {
        $this->track(1, 'undecodable.mp3', null);

        $this->job()->handle(['track' => 1]);

        $row = $this->features->find(1);
        $this->assertSame('empty audio stream', $row['error'] ?? null);
        $this->assertNull($row['bpm'] ?? null);
        $this->assertSame([], $this->features->missing(10));
    }

    public function test_an_extractor_crash_throws_for_a_retry_and_records_nothing(): void
    {
        $this->track(1, 'crash.flac', null);

        try {
            $this->job()->handle(['track' => 1]);
            $this->fail('expected the crash to reach the queue');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('essentia blew up', $e->getMessage());
        }

        $this->assertFalse($this->features->analysed(1));
    }

    public function test_without_essentia_the_job_says_how_to_get_it_and_the_listener_skips_it(): void
    {
        $missing = Essentia::at('/nowhere/python');
        $this->track(1, 'song.flac', null);

        $listener = new QueueEnrichmentListener($this->queue, new ArtistRepository(new PdoConnection($this->pdo)), $missing);
        $listener(new TracksAdded([1]));
        $this->assertNotContains(AnalyzeTrack::class, array_column($this->pushed(), 0));

        $this->expectExceptionMessage('set ESSENTIA_PYTHON');
        $this->job($missing)->handle(['track' => 1]);
    }

    public function test_the_listener_queues_the_analysis_before_the_encode(): void
    {
        $listener = new QueueEnrichmentListener($this->queue, new ArtistRepository(new PdoConnection($this->pdo)), $this->essentia());

        $listener(new TracksAdded([5]));

        $jobs = array_column($this->pushed(), 0);
        $this->assertLessThan(array_search(EncodeTrack::class, $jobs, true), array_search(AnalyzeTrack::class, $jobs, true));
    }

    private function job(?Essentia $essentia = null): AnalyzeTrack
    {
        return new AnalyzeTrack(
            new TrackRepository(new PdoConnection($this->pdo)),
            $this->features,
            $essentia ?? $this->essentia(),
            new LibraryConfig($this->library),
            $this->queue,
        );
    }

    private function essentia(): Essentia
    {
        return new Essentia([PHP_BINARY, dirname(__DIR__) . '/Fixtures/fake-essentia.php']);
    }

    private function track(int $id, string $path, ?float $gain): void
    {
        file_put_contents("{$this->library}/{$path}", 'audio');
        $this->pdo->prepare("INSERT INTO tracks (id, hash, album_id, artist_id, path, file_size, file_mtime, mime_type, title, replaygain_gain) VALUES (?, ?, 1, 1, ?, 5, 1, 'audio/x', 'T', ?)")
            ->execute([$id, "t{$id}", $path, $gain]);
    }

    /** @return list<array{0: string, 1: array<string, mixed>}> */
    private function pushed(): array
    {
        return array_map(static fn (QueuedJob $job): array => [$job->job, $job->payload], $this->queue->pushed());
    }
}
