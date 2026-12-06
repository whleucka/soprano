<?php

declare(strict_types=1);

namespace App\Config;

use Hydra\Core\Environment;

/**
 * Podcasts come from ListenNotes, which needs a key. Without one podcast
 * search and discovery are off and say so; liked shows and episodes in
 * progress, which are kept here, still show. Echo sent a keyless request to
 * ListenNotes' mock server instead, which answered with made-up shows.
 */
final readonly class PodcastConfig
{
    public function __construct(public ?string $listenNotesKey) {}

    public static function fromEnvironment(Environment $env): self
    {
        $key = trim($env->string('LISTENNOTES_KEY'));

        return new self($key === '' ? null : $key);
    }

    public function enabled(): bool
    {
        return $this->listenNotesKey !== null;
    }
}
