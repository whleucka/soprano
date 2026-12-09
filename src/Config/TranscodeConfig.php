<?php

declare(strict_types=1);

namespace App\Config;

use Hydra\Core\Environment;

/**
 * The Opus cache: where encodes live and at what bitrate. The directory is
 * private, under storage/: the stream hands a file to nginx with X-Accel-Redirect,
 * and nothing else serves it.
 */
final readonly class TranscodeConfig
{
    public const DEFAULT_PATH = 'storage/transcode';
    public const DEFAULT_BITRATE = '128k';

    public function __construct(
        public string $path,
        public string $bitrate = self::DEFAULT_BITRATE,
    ) {}

    /** @param string|null $root what a relative TRANSCODE_PATH is under; the app directory by default */
    public static function fromEnvironment(Environment $env, ?string $root = null): self
    {
        $path = $env->string('TRANSCODE_PATH') ?: self::DEFAULT_PATH;

        if (!str_starts_with($path, '/')) {
            $path = ($root ?? dirname(__DIR__, 2)) . '/' . $path;
        }

        $bitrate = $env->string('TRANSCODE_BITRATE') ?: self::DEFAULT_BITRATE;

        if (preg_match('/^\d+(\.\d+)?[kKmM]?$/D', $bitrate) !== 1) {
            throw new \InvalidArgumentException("TRANSCODE_BITRATE={$bitrate} is not a bitrate ffmpeg reads; use a number of bits per second, or one with k or M, like 128k.");
        }

        return new self(rtrim($path, '/'), $bitrate);
    }

    /** "128k" is 128000, "1.5M" is 1500000. */
    public function bitsPerSecond(): int
    {
        $value = strtolower($this->bitrate);
        $scale = match (substr($value, -1)) {
            'k' => 1_000,
            'm' => 1_000_000,
            default => 1,
        };

        return (int) round((float) rtrim($value, 'km') * $scale);
    }
}
