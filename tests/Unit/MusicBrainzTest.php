<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Library\MusicBrainz;
use App\Tests\Support\FakeHttp;
use Hydra\HttpClient\Testing\FakeClient;
use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(MusicBrainz::class)]
final class MusicBrainzTest extends TestCase
{
    private const TRIVIUM = '2a8a5ba5-6ebd-4ed4-bc53-4e9a2c2a1be4';

    private function mb(FakeClient $http): MusicBrainz
    {
        return new MusicBrainz($http, new Psr17Factory(), intervalUs: 0);
    }

    public function test_a_sure_search_hit_is_the_artist(): void
    {
        $http = FakeHttp::script([[200, json_encode(['artists' => [['id' => self::TRIVIUM, 'score' => 100]]])]]);

        $this->assertSame(self::TRIVIUM, $this->mb($http)->searchArtist('Trivium'));
        parse_str($http->sent()[0]->getUri()->getQuery(), $query);
        $this->assertSame('artist:"Trivium"', $query['query']);
    }

    public function test_an_unsure_hit_is_nobody(): void
    {
        $http = FakeHttp::script([[200, json_encode(['artists' => [['id' => self::TRIVIUM, 'score' => 80]]])]]);

        $this->assertNull($this->mb($http)->searchArtist('Trivium Tribute Band'));
    }

    public function test_links_are_grouped_by_type(): void
    {
        $http = FakeHttp::script([[200, json_encode(['relations' => [
            ['type' => 'wikidata', 'url' => ['resource' => 'https://www.wikidata.org/wiki/Q1338949']],
            ['type' => 'official homepage', 'url' => ['resource' => 'https://trivium.org/']],
        ]])]]);

        $this->assertSame([
            'wikidata' => ['https://www.wikidata.org/wiki/Q1338949'],
            'official homepage' => ['https://trivium.org/'],
        ], $this->mb($http)->links(self::TRIVIUM));
    }

    public function test_503_throws_so_the_job_backs_off(): void
    {
        $this->expectExceptionMessage('MusicBrainz answered 503');
        $this->mb(FakeHttp::script([[503, '']]))->links(self::TRIVIUM);
    }

    public function test_an_id_tag_is_its_first_uuid(): void
    {
        $this->assertSame(self::TRIVIUM, MusicBrainz::mbid(strtoupper(self::TRIVIUM) . '/' . self::TRIVIUM));
        $this->assertSame('', MusicBrainz::mbid('not an id'));
    }
}
