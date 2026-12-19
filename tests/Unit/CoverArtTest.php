<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Library\CoverArt;
use Hydra\Filesystem\LocalPublicStorage;
use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * A cover too big to decode inside the worker's memory_limit is still kept:
 * it only goes without a colour. One that is not an image at all is skipped.
 */
#[CoversClass(CoverArt::class)]
final class CoverArtTest extends TestCase
{
    private string $disk;

    private CoverArt $covers;

    protected function setUp(): void
    {
        $this->disk = sys_get_temp_dir() . '/cover-art-' . bin2hex(random_bytes(4));
        mkdir($this->disk);
        $streams = new Psr17Factory();
        $this->covers = new CoverArt(new LocalPublicStorage($this->disk, '/storage', $streams), $streams);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->disk));
    }

    public function testSmallCoverIsStoredWithItsColour(): void
    {
        $cover = $this->covers->store($this->png(64, 64, [200, 40, 40]), $this->disk);

        $this->assertNotNull($cover);
        $this->assertNotNull($cover['color']);
    }

    public function testOversizedCoverIsStoredWithoutBeingDecoded(): void
    {
        // A palette image is a byte a pixel to build here; the sync would
        // decode it truecolor, at four.
        $cover = $this->covers->store($this->png(4001, 4001, [200, 40, 40], palette: true), $this->disk);

        $this->assertNotNull($cover);
        $this->assertNull($cover['color']);
        $this->assertFileExists($this->disk . '/' . $cover['key']);
    }

    public function testBytesThatAreNotAnImageAreSkipped(): void
    {
        $this->assertNull($this->covers->store('not an image', $this->disk));
    }

    /** @param array{int, int, int} $rgb */
    private function png(int $width, int $height, array $rgb, bool $palette = false): string
    {
        $image = $palette ? imagecreate($width, $height) : imagecreatetruecolor($width, $height);
        $fill = (int) imagecolorallocate($image, ...$rgb);
        imagefilledrectangle($image, 0, 0, $width - 1, $height - 1, $fill);
        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }
}
