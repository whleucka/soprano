<?php

declare(strict_types=1);

namespace App\View;

use App\Repositories\PlaylistRepository;
use Hydra\Auth\Contracts\GuardInterface;

/**
 * What the listener's sidebar lists under the navigation: their playlists,
 * made or joined. Shared with the layout and asked when drawn, as Avatars
 * is: building the view must not read the session.
 */
final class Sidebar
{
    /** @var list<array{hash: string, name: string, shared: bool}>|null */
    private ?array $playlists = null;

    public function __construct(
        private readonly GuardInterface $guard,
        private readonly PlaylistRepository $repository,
    ) {}

    /** @return list<array{hash: string, name: string, shared: bool}> */
    public function playlists(): array
    {
        $id = $this->guard->id();

        return $this->playlists ??= $id === null ? [] : $this->repository->namesFor((int) $id);
    }
}
