<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Jobs\FetchStationCover;
use App\Repositories\RadioRepository;
use App\Tasks\QueueMissingStationCovers;
use App\Tests\Support\FakeHttp;
use App\Tests\Support\TestApp;
use App\Tests\Support\TestSchema;
use Hydra\Database\PdoConnection;
use Hydra\Filesystem\LocalPublicStorage;
use Hydra\HttpClient\Testing\FakeClient;
use Nyholm\Psr7\Factory\Psr17Factory;
use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientExceptionInterface;

#[CoversClass(FetchStationCover::class)]
#[CoversClass(QueueMissingStationCovers::class)]
final class FetchStationCoverTest extends TestCase
{
    private PDO $pdo;

    private RadioRepository $radio;

    private string $disk;

    protected function setUp(): void
    {
        $this->pdo = TestSchema::connect();
        $this->radio = new RadioRepository(new PdoConnection($this->pdo));
        $this->disk = sys_get_temp_dir() . '/soprano-radio-' . bin2hex(random_bytes(4));
        mkdir($this->disk);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob("{$this->disk}/*/*") ?: []);
        array_map('rmdir', glob("{$this->disk}/*") ?: []);
        rmdir($this->disk);
    }

    public function test_the_cover_is_copied_to_the_public_disk(): void
    {
        $this->station(1, 'https://station.example/logo.png');
        $http = FakeHttp::script([[200, self::png()]]);

        $this->job($http)->handle(['station' => 1]);

        $image = $this->radio->coverOf(1)['image'] ?? null;
        $this->assertNotNull($image);
        $this->assertStringStartsWith(FetchStationCover::DIRECTORY . '/', $image);
        $this->assertFileExists("{$this->disk}/{$image}");
        $this->assertSame('https://station.example/logo.png', (string) $http->sent()[0]->getUri());
        $this->assertSame($image, $this->radio->all(0)[0]['cover'], 'pages show our copy, never the station\'s address');
    }

    public function test_a_gone_cover_or_one_that_is_not_an_image_is_a_miss_not_tried_again(): void
    {
        $this->station(1, 'https://station.example/gone.png');
        $this->station(2, 'https://station.example/page.html');
        $http = FakeHttp::script([[404, ''], [200, '<html>not a picture</html>']]);

        $this->job($http)->handle(['station' => 1]);
        $this->job($http)->handle(['station' => 2]);
        $this->job($http)->handle(['station' => 1]);

        $this->assertCount(2, $http->sent(), 'the third call asked nobody');
        $this->assertSame(['cover' => 'https://station.example/gone.png', 'image' => null, 'checked' => true], $this->radio->coverOf(1));
        $this->assertSame(['cover' => 'https://station.example/page.html', 'image' => null, 'checked' => true], $this->radio->coverOf(2));
        $this->assertSame([], $this->radio->withoutImage(10));
    }

    public function test_a_server_error_throws_for_the_queue_to_retry(): void
    {
        $this->station(1, 'https://station.example/logo.png');

        try {
            $this->job(FakeHttp::script([[503, '']]))->handle(['station' => 1]);
            $this->fail('a 503 should throw');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('503', $e->getMessage());
        }

        $this->assertFalse($this->radio->coverOf(1)['checked'] ?? true, 'not recorded, so it is tried again');
    }

    public function test_a_site_that_never_answers_is_a_miss_once_its_tries_are_spent(): void
    {
        $this->station(1, 'https://station.example/logo.png');
        $script = array_fill(0, FetchStationCover::TRIES, null);
        $script[0] = [503, ''];
        $http = FakeHttp::script($script);
        $thrown = 0;

        for ($try = 1; $try <= FetchStationCover::TRIES; $try++) {
            try {
                $this->job($http)->handle(['station' => 1]);
            } catch (\Throwable) {
                $thrown++;
            }
        }

        $this->assertSame(FetchStationCover::TRIES - 1, $thrown, 'the last try returns, so the job never lands in failed_jobs');
        $this->assertSame(['cover' => 'https://station.example/logo.png', 'image' => null, 'checked' => true], $this->radio->coverOf(1));
        $this->assertSame([], $this->radio->withoutImage(10), 'and the nightly task does not queue it again');
    }

    public function test_a_failure_before_an_answer_still_lets_the_cover_be_copied(): void
    {
        $this->station(1, 'https://station.example/logo.png');
        $http = FakeHttp::script([null, [200, self::png()]]);

        try {
            $this->job($http)->handle(['station' => 1]);
            $this->fail('a failed connection should throw');
        } catch (ClientExceptionInterface) {
        }

        $this->job($http)->handle(['station' => 1]);

        $this->assertNotNull($this->radio->coverOf(1)['image'] ?? null);
    }

    public function test_an_address_that_is_not_http_is_a_miss_without_a_request(): void
    {
        $this->station(1, 'file:///etc/passwd');
        $http = FakeHttp::script([]);

        $this->job($http)->handle(['station' => 1]);

        $this->assertSame([], $http->sent());
        $this->assertTrue($this->radio->coverOf(1)['checked'] ?? false);
    }

    public function test_the_task_queues_only_stations_not_tried(): void
    {
        $app = TestApp::boot();
        $pdo = $app->pdo();
        $pdo->exec("INSERT INTO radio_stations (id, hash, name, cover, image, image_checked_at, src) VALUES
            (1, '" . md5('1') . "', 'New', 'https://s/1.png', NULL, NULL, 'https://s/1'),
            (2, '" . md5('2') . "', 'Copied', 'https://s/2.png', 'radio/2.png', '2026-01-01 00:00:00', 'https://s/2'),
            (3, '" . md5('3') . "', 'Missed', 'https://s/3.png', NULL, '2026-01-01 00:00:00', 'https://s/3'),
            (4, '" . md5('4') . "', 'No cover', NULL, NULL, NULL, 'https://s/4')");

        $app->get(QueueMissingStationCovers::class)->run();

        $this->assertSame(1, $app->queued());
    }

    private function station(int $id, string $cover): void
    {
        $this->pdo->prepare('INSERT INTO radio_stations (id, hash, name, cover, src) VALUES (?, ?, ?, ?, ?)')
            ->execute([$id, md5("station{$id}"), "Station {$id}", $cover, "https://station.example/{$id}"]);
    }

    private function job(FakeClient $http): FetchStationCover
    {
        $factory = new Psr17Factory();

        return new FetchStationCover($this->radio, $http, $factory, new LocalPublicStorage($this->disk, '/storage', $factory), $factory);
    }

    private static function png(): string
    {
        $image = imagecreatetruecolor(4, 4);
        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }
}
