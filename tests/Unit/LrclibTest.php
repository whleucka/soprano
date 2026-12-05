<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Library\Lrclib;
use App\Tests\Support\FakeHttp;
use Hydra\HttpClient\Testing\FakeClient;
use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(Lrclib::class)]
final class LrclibTest extends TestCase
{
    private function lrclib(FakeClient $http): Lrclib
    {
        return new Lrclib($http, new Psr17Factory(), intervalUs: 0);
    }

    public function test_it_asks_the_exact_endpoint_by_title_artist_album_and_duration(): void
    {
        $http = FakeHttp::script([[200, '{"plainLyrics":"la la","syncedLyrics":"[00:01.00] la la"}']]);

        $found = $this->lrclib($http)->find('Breathe', 'The Prodigy', 'Big Shiny Tunes 2', 335);

        $this->assertSame(['plain' => 'la la', 'synced' => '[00:01.00] la la'], $found);
        $uri = $http->sent()[0]->getUri();
        $this->assertSame('lrclib.net', $uri->getHost());
        $this->assertSame('/api/get', $uri->getPath());
        parse_str($uri->getQuery(), $query);
        $this->assertSame(['track_name' => 'Breathe', 'artist_name' => 'The Prodigy', 'album_name' => 'Big Shiny Tunes 2', 'duration' => '335'], $query);
    }

    public function test_a_404_is_a_miss(): void
    {
        $this->assertNull($this->lrclib(FakeHttp::script([[404, '{}']]))->find('x', 'y', null, 1));
    }

    public function test_synced_only_lyrics_get_plain_text_made_from_them(): void
    {
        $http = FakeHttp::script([[200, '{"plainLyrics":null,"syncedLyrics":"[00:01.00] one\n[00:02.50]\n[00:03.00] two"}']]);

        $this->assertSame("one\ntwo", $this->lrclib($http)->find('x', 'y', null, 1)['plain'] ?? null);
    }

    public function test_an_entry_with_no_text_at_all_is_a_miss(): void
    {
        $this->assertNull($this->lrclib(FakeHttp::script([[200, '{"plainLyrics":"  ","syncedLyrics":null}']]))->find('x', 'y', null, 1));
    }

    public function test_any_other_status_throws_so_the_job_is_retried(): void
    {
        $this->expectExceptionMessage('LRCLIB answered 503');
        $this->lrclib(FakeHttp::script([[503, '']]))->find('x', 'y', null, 1);
    }
}
