<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Config\TranscodeConfig;
use Hydra\Core\Environment;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(TranscodeConfig::class)]
final class TranscodeConfigTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/soprano-transcodeconfig-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        // Environment writes to putenv()/$_ENV; scrub so values don't leak.
        self::scrub();
        @unlink($this->dir . '/.env');
        rmdir($this->dir);
    }

    public function test_defaults_sit_under_the_app(): void
    {
        $config = $this->fromEnv('');

        $this->assertSame('/srv/app/storage/transcode', $config->path);
        $this->assertSame(128_000, $config->bitsPerSecond());
    }

    public function test_an_absolute_path_and_bitrate_are_taken_as_they_are(): void
    {
        $config = $this->fromEnv("TRANSCODE_PATH=/cache/opus/\nTRANSCODE_BITRATE=1.5M\n");

        $this->assertSame('/cache/opus', $config->path);
        $this->assertSame(1_500_000, $config->bitsPerSecond());
    }

    public function test_a_bitrate_ffmpeg_cannot_read_says_what_to_write(): void
    {
        $this->expectExceptionMessage('like 128k');
        $this->fromEnv("TRANSCODE_BITRATE=loud\n");
    }

    private static function scrub(): void
    {
        foreach (['TRANSCODE_PATH', 'TRANSCODE_BITRATE'] as $key) {
            putenv($key);
            unset($_ENV[$key]);
        }
    }

    private function fromEnv(string $contents): TranscodeConfig
    {
        self::scrub();
        file_put_contents($this->dir . '/.env', $contents);

        return TranscodeConfig::fromEnvironment(new Environment($this->dir), '/srv/app');
    }
}
