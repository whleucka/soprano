<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Http\Sendfile;
use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(Sendfile::class)]
final class SendfileTest extends TestCase
{
    private string $dir;

    private string $file;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/soprano-sendfile-' . bin2hex(random_bytes(4));
        mkdir("{$this->dir}/Some Artist", 0777, true);
        $this->file = "{$this->dir}/Some Artist/01 Song #1.mp3";
        file_put_contents($this->file, implode('', range('a', 'z')) . implode('', range('A', 'Z')));
    }

    protected function tearDown(): void
    {
        unlink($this->file);
        rmdir("{$this->dir}/Some Artist");
        rmdir($this->dir);
    }

    /** @return iterable<string, array{string, int, array{0: int, 1: int}|false|null}> */
    public static function ranges(): iterable
    {
        yield 'from the start' => ['bytes=0-', 1000, [0, 999]];
        yield 'closed' => ['bytes=10-19', 1000, [10, 19]];
        yield 'past the end is clamped' => ['bytes=990-5000', 1000, [990, 999]];
        yield 'the last n bytes' => ['bytes=-100', 1000, [900, 999]];
        yield 'more than the file from the end' => ['bytes=-5000', 1000, [0, 999]];
        yield 'starting past the end' => ['bytes=1000-', 1000, false];
        yield 'backwards' => ['bytes=20-10', 1000, false];
        yield 'none' => ['', 1000, null];
        yield 'several' => ['bytes=0-1,5-6', 1000, null];
        yield 'another unit' => ['items=0-1', 1000, null];
        yield 'big open range is capped' => ['bytes=0-', 50_000_000, [0, Sendfile::MAX_RANGE - 1]];
    }

    /** @param array{0: int, 1: int}|false|null $expected */
    #[DataProvider('ranges')]
    public function test_a_range_header_is_read_as_browsers_send_it(string $header, int $size, array|false|null $expected): void
    {
        $this->assertSame($expected, Sendfile::range($header, $size));
    }

    public function test_php_answers_a_range_with_206_and_just_those_bytes(): void
    {
        $response = $this->sendfile(false)->respond($this->request('bytes=2-5'), $this->file, 'audio/mpeg');

        $this->assertSame(206, $response->getStatusCode());
        $this->assertSame('cdef', (string) $response->getBody());
        $this->assertSame('bytes 2-5/52', $response->getHeaderLine('Content-Range'));
        $this->assertSame('4', $response->getHeaderLine('Content-Length'));
        $this->assertSame('bytes', $response->getHeaderLine('Accept-Ranges'));
        $this->assertSame('audio/mpeg', $response->getHeaderLine('Content-Type'));
    }

    public function test_no_range_is_the_whole_file_and_a_bad_one_is_416(): void
    {
        $whole = $this->sendfile(false)->respond($this->request(), $this->file, 'audio/mpeg');
        $this->assertSame(200, $whole->getStatusCode());
        $this->assertSame(52, strlen((string) $whole->getBody()));

        $past = $this->sendfile(false)->respond($this->request('bytes=52-'), $this->file, 'audio/mpeg');
        $this->assertSame(416, $past->getStatusCode());
        $this->assertSame('bytes */52', $past->getHeaderLine('Content-Range'));
    }

    public function test_a_range_on_a_file_that_has_changed_since_gets_the_whole_new_file(): void
    {
        $request = $this->request('bytes=2-5')->withHeader('If-Range', '"stale"');

        $this->assertSame(200, $this->sendfile(false)->respond($request, $this->file, 'audio/mpeg')->getStatusCode());
    }

    public function test_nginx_gets_an_internal_uri_with_each_segment_encoded(): void
    {
        $response = $this->sendfile(true)->respond($this->request('bytes=2-5'), $this->file, 'audio/mpeg');

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('/_sendfile/music/Some%20Artist/01%20Song%20%231.mp3', $response->getHeaderLine('X-Accel-Redirect'));
        $this->assertSame('', (string) $response->getBody());
    }

    public function test_a_file_outside_every_location_is_sent_by_php_even_behind_nginx(): void
    {
        $sendfile = new Sendfile(new Psr17Factory(), new Psr17Factory(), true, ['/elsewhere' => '/_sendfile/music']);
        $response = $sendfile->respond($this->request('bytes=0-0'), $this->file, 'audio/mpeg');

        $this->assertFalse($response->hasHeader('X-Accel-Redirect'));
        $this->assertSame('a', (string) $response->getBody());
    }

    private function sendfile(bool $nginx): Sendfile
    {
        return new Sendfile(new Psr17Factory(), new Psr17Factory(), $nginx, [$this->dir => '/_sendfile/music/']);
    }

    private function request(string $range = ''): \Psr\Http\Message\ServerRequestInterface
    {
        $request = (new Psr17Factory())->createServerRequest('GET', '/player/stream/x');

        return $range === '' ? $request : $request->withHeader('Range', $range);
    }
}
