<?php

declare(strict_types=1);

namespace App\Authorization;

use App\Entities\Playlist;
use App\Entities\User;
use App\Repositories\PlaylistRepository;
use Hydra\Auth\Contracts\AuthenticatableInterface;
use Hydra\Authorization\Contracts\AbilityInterface;

/**
 * May this user add tracks to the playlist, or take them out? Its owner may,
 * and so may anyone who joined it through an invite: that is what joining is for.
 */
final readonly class EditPlaylistTracks implements AbilityInterface
{
    public function __construct(private PlaylistRepository $playlists) {}

    public function authorize(?AuthenticatableInterface $user, mixed $subject = null): bool
    {
        if (!$user instanceof User || !$subject instanceof Playlist) {
            return false;
        }

        return $subject->userId === $user->id || $this->playlists->isMember($subject->id, $user->id);
    }
}
