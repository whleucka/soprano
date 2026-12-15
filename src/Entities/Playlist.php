<?php

declare(strict_types=1);

namespace App\Entities;

/**
 * A playlist row. `hash` is its public handle (random, not derived from
 * anything); `slot` names a generated mix and is null for one someone made;
 * `inviteToken` is the live collaborator link, null when sharing is off;
 * `public` shows it on its owner's profile, for anyone to open and play.
 */
final readonly class Playlist
{
    public function __construct(
        public int $id,
        public string $hash,
        public int $userId,
        public string $name,
        public ?string $slot,
        public ?string $inviteToken,
        public bool $public = false,
    ) {}

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        return new self(
            (int) $row['id'],
            (string) $row['hash'],
            (int) $row['user_id'],
            (string) $row['name'],
            $row['slot'] === null ? null : (string) $row['slot'],
            $row['invite_token'] === null ? null : (string) $row['invite_token'],
            (bool) ($row['public'] ?? false),
        );
    }

    public function isGenerated(): bool
    {
        return $this->slot !== null;
    }
}
