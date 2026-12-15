<?php

declare(strict_types=1);

namespace App\View;

use App\Entities\User;
use App\Repositories\FollowRepository;

/**
 * People as a list draws them (search, followers, following): the name,
 * the picture's address, and whether the one looking follows them, asked
 * once for the whole list. `partials/people` draws the cards.
 */
final readonly class People
{
    public function __construct(
        private Avatars $avatars,
        private FollowRepository $follows,
    ) {}

    /**
     * @param list<User> $users
     * @return list<array{username: string, avatar: ?string, followed: bool, me: bool}>
     */
    public function cards(array $users, int $viewerId): array
    {
        $followed = $this->follows->followedAmong($viewerId, array_map(static fn (User $user): int => $user->id, $users));

        return array_map(fn (User $user): array => [
            'username' => $user->username,
            'avatar' => $this->avatars->of($user),
            'followed' => isset($followed[$user->id]),
            'me' => $user->id === $viewerId,
        ], $users);
    }
}
