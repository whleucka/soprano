<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Entities\Artist;
use App\Jobs\FindArtistImage;
use App\Library\Identity;
use App\Library\MusicBrainz;
use App\Library\Wikimedia;
use App\Repositories\ArtistRepository;
use App\Tests\Support\FakeHttp;
use App\Tests\Support\TestSchema;
use Hydra\Database\PdoConnection;
use Hydra\Filesystem\LocalPublicStorage;
use Hydra\HttpClient\NetworkException;
use Hydra\HttpClient\Testing\FakeClient;
use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(FindArtistImage::class)]
final class FindArtistImageTest extends TestCase
{
    private const MBID = '2a8a5ba5-6ebd-4ed4-bc53-4e9a2c2a1be4';

    private ArtistRepository $artists;

    private string $disk;

    protected function setUp(): void
    {
        $this->artists = new ArtistRepository(new PdoConnection(TestSchema::connect()));
        $this->disk = sys_get_temp_dir() . '/soprano-artists-' . bin2hex(random_bytes(4));
        mkdir($this->disk);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob("{$this->disk}/*/*") ?: []);
        array_map('rmdir', glob("{$this->disk}/*") ?: []);
        rmdir($this->disk);
    }

    public function test_the_wikidata_image_is_stored_and_the_search_result_kept(): void
    {
        $id = $this->artist('Trivium');
        $http = FakeHttp::script([
            [200, (string) json_encode(['artists' => [['id' => self::MBID, 'score' => 100]]])],
            [200, (string) json_encode(['relations' => [['type' => 'wikidata', 'url' => ['resource' => 'https://www.wikidata.org/wiki/Q1']]]])],
            [200, (string) json_encode(['entities' => ['Q1' => ['claims' => ['P18' => [['mainsnak' => ['datavalue' => ['value' => 'T.jpg']]]]]]]])],
            [200, self::png()],
        ]);

        $this->job($http)->handle(['artist' => $id]);

        $artist = $this->artists->find($id);
        $this->assertNotNull($artist?->image);
        $this->assertStringStartsWith(FindArtistImage::DIRECTORY . '/', $artist->image);
        $this->assertFileExists("{$this->disk}/{$artist->image}");
        $this->assertSame(self::MBID, $artist->musicbrainzId);
        $this->assertNotNull($artist->imageCheckedAt);
    }

    public function test_an_id_from_the_tags_skips_the_search_and_falls_back_to_wikipedia(): void
    {
        $id = $this->artist('Trivium', self::MBID);
        $http = FakeHttp::script([
            [200, (string) json_encode(['relations' => [
                ['type' => 'wikidata', 'url' => ['resource' => 'https://www.wikidata.org/wiki/Q1']],
                ['type' => 'wikipedia', 'url' => ['resource' => 'https://en.wikipedia.org/wiki/Trivium']],
            ]])],
            [200, (string) json_encode(['entities' => ['Q1' => ['claims' => []]]])],
            [200, (string) json_encode(['thumbnail' => ['source' => 'https://up/t.jpg']])],
            [200, self::png()],
        ]);

        $this->job($http)->handle(['artist' => $id]);

        $this->assertStringContainsString('/artist/' . self::MBID, (string) $http->sent()[0]->getUri());
        $this->assertNotNull($this->artists->find($id)?->image);
    }

    public function test_bytes_that_are_not_an_image_are_a_miss(): void
    {
        $id = $this->artist('Trivium', self::MBID);
        $http = FakeHttp::script([
            [200, (string) json_encode(['relations' => [['type' => 'wikipedia', 'url' => ['resource' => 'https://en.wikipedia.org/wiki/T']]]])],
            [200, (string) json_encode(['thumbnail' => ['source' => 'https://up/t.jpg']])],
            [200, '<html>not an image</html>'],
        ]);

        $this->job($http)->handle(['artist' => $id]);

        $artist = $this->artists->find($id);
        $this->assertNull($artist?->image);
        $this->assertNotNull($artist?->imageCheckedAt, 'a miss is recorded');
    }

    public function test_an_artist_already_looked_for_is_not_asked_about_again(): void
    {
        $id = $this->artist('Nobody');
        $this->job(FakeHttp::script([[200, '{"artists":[]}']]))->handle(['artist' => $id]);

        $http = FakeHttp::script([]);
        $this->job($http)->handle(['artist' => $id]);

        $this->assertSame([], $http->sent());
    }

    public function test_various_artists_is_not_a_person(): void
    {
        $id = $this->artist(Identity::VARIOUS_ARTISTS);
        $http = FakeHttp::script([]);

        $this->job($http)->handle(['artist' => $id]);

        $this->assertSame([], $http->sent());
        $this->assertNotNull($this->artists->find($id)?->imageCheckedAt);
    }

    public function test_a_failed_request_leaves_the_artist_unchecked_for_the_retry(): void
    {
        $id = $this->artist('Trivium', self::MBID);

        try {
            $this->job(FakeHttp::script([null]))->handle(['artist' => $id]);
            $this->fail('expected the failure to reach the queue');
        } catch (NetworkException) {
        }

        $this->assertNull($this->artists->find($id)?->imageCheckedAt);
    }

    private function job(FakeClient $http): FindArtistImage
    {
        $factory = new Psr17Factory();

        return new FindArtistImage(
            $this->artists,
            new MusicBrainz($http, $factory, intervalUs: 0),
            new Wikimedia($http, $factory),
            new LocalPublicStorage($this->disk, '/storage', $factory),
            $factory,
        );
    }

    private function artist(string $name, ?string $mbid = null): int
    {
        return $this->artists->create(new Artist(Identity::artist($name), $name, $mbid, null, null));
    }

    private static function png(): string
    {
        $image = imagecreatetruecolor(4, 4);
        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }
}
