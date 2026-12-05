<?php

declare(strict_types=1);

namespace App\Config;

use Hydra\Core\Environment;

/**
 * Where the music library is, as the app sees it.
 *
 * Inside Docker this is always /music: compose mounts MUSIC_DIR there,
 * read-only. LIBRARY_PATH exists for running the console outside a
 * container, and for tests, which point it at tests/Fixtures/music.
 */
final readonly class LibraryConfig
{
    public const DEFAULT_PATH = '/music';

    public function __construct(public string $path) {}

    public static function fromEnvironment(Environment $env): self
    {
        return new self(rtrim($env->string('LIBRARY_PATH') ?: self::DEFAULT_PATH, '/'));
    }
}
