<?php

declare(strict_types=1);

namespace App\Authorization;

use App\Entities\Playlist;
use App\Entities\User;
use Hydra\Auth\Contracts\AuthenticatableInterface;
use Hydra\Authorization\Contracts\AbilityInterface;

/**
 * May this user rename the playlist, delete it, share it, or say who is in?
 * Only its owner, and only on one they made: a generated mix is rebuilt
 * every night under its slot, so its name and its life are the job's.
 */
final class ManagePlaylist implements AbilityInterface
{
    public function authorize(?AuthenticatableInterface $user, mixed $subject = null): bool
    {
        return $user instanceof User
            && $subject instanceof Playlist
            && $subject->userId === $user->id
            && !$subject->isGenerated();
    }
}
