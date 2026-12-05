<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Library\Wikimedia;
use App\Tests\Support\FakeHttp;
use Hydra\HttpClient\Testing\FakeClient;
use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(Wikimedia::class)]
final class WikimediaTest extends TestCase
{
    private function wiki(FakeClient $http): Wikimedia
    {
        return new Wikimedia($http, new Psr17Factory());
    }

    public function test_a_wikidata_p18_is_a_scaled_commons_url(): void
    {
        $http = FakeHttp::script([[200, json_encode(['entities' => ['Q1' => ['claims' => ['P18' => [
            ['mainsnak' => ['datavalue' => ['value' => 'Trivium live 2019.jpg']]],
        ]]]]])]]);

        $this->assertSame(
            'https://commons.wikimedia.org/wiki/Special:FilePath/Trivium%20live%202019.jpg?width=' . Wikimedia::WIDTH,
            $this->wiki($http)->wikidataImage('https://www.wikidata.org/wiki/Q1'),
        );
    }

    public function test_an_item_without_p18_has_no_image(): void
    {
        $http = FakeHttp::script([[200, json_encode(['entities' => ['Q1' => ['claims' => []]]])]]);

        $this->assertNull($this->wiki($http)->wikidataImage('https://www.wikidata.org/wiki/Q1'));
    }

    public function test_wikipedia_gives_the_original_unless_it_is_huge(): void
    {
        $small = ['originalimage' => ['source' => 'https://up/orig.jpg', 'width' => 800], 'thumbnail' => ['source' => 'https://up/thumb.jpg']];
        $huge = ['originalimage' => ['source' => 'https://up/orig.jpg', 'width' => 6000], 'thumbnail' => ['source' => 'https://up/thumb.jpg']];
        $http = FakeHttp::script([[200, (string) json_encode($small)], [200, (string) json_encode($huge)]]);
        $wiki = $this->wiki($http);

        $this->assertSame('https://up/orig.jpg', $wiki->wikipediaImage('https://en.wikipedia.org/wiki/Trivium_(band)'));
        $this->assertSame('https://up/thumb.jpg', $wiki->wikipediaImage('https://en.wikipedia.org/wiki/Trivium_(band)'));
        $this->assertSame('/api/rest_v1/page/summary/Trivium_(band)', $http->sent()[0]->getUri()->getPath());
    }

    public function test_a_download_too_big_to_want_is_refused(): void
    {
        $http = FakeHttp::script([[200, str_repeat('x', Wikimedia::MAX_BYTES + 1)], [404, '']]);

        $this->assertNull($this->wiki($http)->download('https://up/a.jpg'));
        $this->assertNull($this->wiki($http)->download('https://up/gone.jpg'));
    }
}
