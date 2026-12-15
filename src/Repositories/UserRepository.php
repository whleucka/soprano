<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Entities\Role;
use App\Entities\User;
use Hydra\Admin\Live\ModuleChanges;
use Hydra\Auth\Contracts\EmailUserProviderInterface;
use Hydra\Auth\Contracts\UserProviderInterface;
use Hydra\Database\Contracts\ConnectionInterface;
use Hydra\Database\Placeholders;

/**
 * Every query against the users table, and the app's answer to the auth
 * package's user provider. Hands back a User rather than the bare contract the
 * interface promises, so code that knows about roles does not have to ask what
 * it just received.
 */
final class UserRepository implements UserProviderInterface, EmailUserProviderInterface
{
    private const COLUMNS = 'id, username, email, email_verified_at, password_hash, role, created_at, avatar, avatar_name';

    /**
     * @param ModuleChanges $changes tells open Users lists a row changed.
     *        Every write through here publishes, so a new way to change a
     *        user cannot forget to; the admin's own writes go through
     *        UserSource and are published by the admin.
     */
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly ModuleChanges $changes = new ModuleChanges,
    ) {}

    public function byIdentifier(int|string $id): ?User
    {
        $row = $this->db->selectOne(
            'SELECT ' . self::COLUMNS . ' FROM users WHERE id = ?',
            [(int) $id],
        );

        return $row === null ? null : User::fromRow($row);
    }

    public function byUsername(string $username): ?User
    {
        $row = $this->db->selectOne(
            'SELECT ' . self::COLUMNS . ' FROM users WHERE username = ?',
            [$username],
        );

        return $row === null ? null : User::fromRow($row);
    }

    /**
     * People whose username has $query in it: the name itself first, then
     * names that start with it, then the rest, alphabetically within each.
     * `_` is a LIKE wildcard and a character usernames have, so it and `%`
     * are matched as themselves.
     *
     * @return list<User>
     */
    public function search(string $query, int $limit): array
    {
        $escaped = strtr($query, ['!' => '!!', '%' => '!%', '_' => '!_']);
        $rows = $this->db->select(
            'SELECT ' . self::COLUMNS . " FROM users WHERE LOWER(username) LIKE LOWER(?) ESCAPE '!'
             ORDER BY CASE WHEN LOWER(username) = LOWER(?) THEN 0 WHEN LOWER(username) LIKE LOWER(?) ESCAPE '!' THEN 1 ELSE 2 END, username
             LIMIT " . max(1, $limit),
            ["%{$escaped}%", $query, "{$escaped}%"],
        );

        return array_map(User::fromRow(...), $rows);
    }

    /**
     * Accounts by id, in the order asked; an id with no account is left out.
     *
     * @param list<int> $ids
     * @return list<User>
     */
    public function byIds(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $found = [];

        foreach ($this->db->select('SELECT ' . self::COLUMNS . ' FROM users WHERE id IN (' . Placeholders::list($ids) . ')', $ids) as $row) {
            $found[(int) $row['id']] = User::fromRow($row);
        }

        return array_values(array_filter(array_map(static fn (int $id): ?User => $found[$id] ?? null, $ids)));
    }

    /** Case-insensitive under the column's collation, the same as the unique key. */
    public function byEmail(string $email): ?User
    {
        if ($email === '') {
            return null;
        }

        $row = $this->db->selectOne(
            'SELECT ' . self::COLUMNS . ' FROM users WHERE email = ?',
            [$email],
        );

        return $row === null ? null : User::fromRow($row);
    }

    /** Returns the id of the inserted row. */
    public function create(string $username, string $email, string $passwordHash, Role $role = Role::DEFAULT): int
    {
        $this->db->execute(
            'INSERT INTO users (username, email, password_hash, role) VALUES (?, ?, ?, ?)',
            [$username, $email, $passwordHash, $role->value],
        );

        $id = (int) $this->db->lastInsertId();
        $this->changed($id);

        return $id;
    }

    /** Spends every outstanding reset token for this user, since each is bound to the old hash. */
    public function updatePassword(int $id, string $passwordHash): void
    {
        $this->db->execute('UPDATE users SET password_hash = ? WHERE id = ?', [$passwordHash, $id]);
        $this->changed($id);
    }

    /**
     * A qualified storage key and the name it was uploaded under, or null to
     * clear both. The file itself is the caller's to store or delete.
     */
    public function updateAvatar(int $id, ?string $avatar, ?string $name = null): void
    {
        $this->db->execute(
            'UPDATE users SET avatar = ?, avatar_name = ? WHERE id = ?',
            [$avatar, $avatar === null ? null : $name, $id],
        );
        $this->changed($id);
    }

    /**
     * Only while the account still holds $from, so one link cannot apply twice.
     * The new address counts as verified: the link that got here was sent to it.
     */
    public function changeEmail(int $id, string $from, string $to): bool
    {
        return $this->changedIf($id, $this->db->execute(
            'UPDATE users SET email = ?, email_verified_at = CURRENT_TIMESTAMP WHERE id = ? AND email = ?',
            [$to, $id, $from],
        ) > 0);
    }

    /**
     * Only while the address is still the one the link was sent to, so an
     * address changed between opening the link and this write stays unverified.
     */
    public function markVerified(int $id, string $email): bool
    {
        return $this->changedIf($id, $this->db->execute(
            'UPDATE users SET email_verified_at = CURRENT_TIMESTAMP WHERE id = ? AND email = ? AND email_verified_at IS NULL',
            [$id, $email],
        ) > 0);
    }

    /** Open Users lists refetch. The id only: a broadcast never carries the row. */
    private function changed(int $id): void
    {
        $this->changes->publish('users', $id);
    }

    private function changedIf(int $id, bool $happened): bool
    {
        if ($happened) {
            $this->changed($id);
        }

        return $happened;
    }
}
