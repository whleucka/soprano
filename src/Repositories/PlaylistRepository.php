<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Entities\Playlist;
use Hydra\Database\Contracts\ConnectionInterface;
use Hydra\Database\Placeholders;

/**
 * Playlists, their tracks and their members.
 *
 * Someone sees a playlist they own or are a member of, and no other: to
 * anyone else it does not exist. The owner is playlists.user_id and never has
 * a playlist_members row. Tracks keep the order they were added in
 * (playlist_tracks.id).
 *
 * Deleting removes the tracks and members first, rather than trusting the
 * foreign keys' cascade, which the sqlite the tests run on does not have.
 */
final class PlaylistRepository
{
    private const COLUMNS = 'p.id, p.hash, p.user_id, p.name, p.slot, p.invite_token, p.public';

    public function __construct(private readonly ConnectionInterface $db) {}

    /** The playlist, when $userId owns it or is a member of it. */
    public function findVisible(string $hash, int $userId): ?Playlist
    {
        $row = $this->db->selectOne(
            'SELECT ' . self::COLUMNS . ' FROM playlists p
             WHERE p.hash = ? AND (p.user_id = ? OR EXISTS (SELECT 1 FROM playlist_members m WHERE m.playlist_id = p.id AND m.user_id = ?))',
            [$hash, $userId, $userId],
        );

        return $row === null ? null : Playlist::fromRow($row);
    }

    /**
     * The playlist, when $userId may open it: they own it or joined it, or
     * its owner shows it on their profile. Opening is not editing:
     * EditPlaylistTracks still asks findVisible()'s question.
     */
    public function findViewable(string $hash, int $userId): ?Playlist
    {
        $row = $this->db->selectOne(
            'SELECT ' . self::COLUMNS . ' FROM playlists p
             WHERE p.hash = ? AND ((p.public = 1 AND p.slot IS NULL) OR p.user_id = ? OR EXISTS (SELECT 1 FROM playlist_members m WHERE m.playlist_id = p.id AND m.user_id = ?))',
            [$hash, $userId, $userId],
        );

        return $row === null ? null : Playlist::fromRow($row);
    }

    /**
     * The playlists $userId shows on their profile, the most recently
     * changed first.
     *
     * @return list<array{hash: string, name: string, tracks: int, cover: ?string}>
     */
    public function publicOf(int $userId): array
    {
        $rows = $this->db->select(
            'SELECT p.hash, p.name,
                    (SELECT COUNT(*) FROM playlist_tracks pt WHERE pt.playlist_id = p.id) AS tracks,
                    (SELECT al.cover FROM playlist_tracks pt JOIN tracks t ON t.id = pt.track_id JOIN albums al ON al.id = t.album_id
                     WHERE pt.playlist_id = p.id ORDER BY pt.id LIMIT 1) AS cover
             FROM playlists p
             WHERE p.user_id = ? AND p.public = 1 AND p.slot IS NULL
             ORDER BY p.updated_at DESC, p.id DESC',
            [$userId],
        );

        return array_map(static fn (array $r): array => [
            'hash' => (string) $r['hash'],
            'name' => (string) $r['name'],
            'tracks' => (int) $r['tracks'],
            'cover' => $r['cover'] === null ? null : (string) $r['cover'],
        ], $rows);
    }

    /**
     * Playlists whose name has $query in it, of the ones search offers
     * $userId: their own, the ones they joined, and the ones people they
     * follow show on their profiles. Their own first, then by name.
     *
     * @return list<array{hash: string, name: string, owner: string, owned: bool, tracks: int, cover: ?string}>
     */
    public function search(int $userId, string $query, int $limit): array
    {
        $rows = $this->db->select(
            'SELECT p.hash, p.name, u.username AS owner, CASE WHEN p.user_id = ? THEN 1 ELSE 0 END AS owned,
                    (SELECT COUNT(*) FROM playlist_tracks pt WHERE pt.playlist_id = p.id) AS tracks,
                    (SELECT al.cover FROM playlist_tracks pt JOIN tracks t ON t.id = pt.track_id JOIN albums al ON al.id = t.album_id
                     WHERE pt.playlist_id = p.id ORDER BY pt.id LIMIT 1) AS cover
             FROM playlists p JOIN users u ON u.id = p.user_id
             WHERE p.slot IS NULL AND ' . Like::condition('p.name') . '
               AND (p.user_id = ?
                    OR EXISTS (SELECT 1 FROM playlist_members m WHERE m.playlist_id = p.id AND m.user_id = ?)
                    OR (p.public = 1 AND EXISTS (SELECT 1 FROM follows f WHERE f.follower_id = ? AND f.followed_id = p.user_id)))
             ORDER BY owned DESC, ' . Like::rank('p.name') . ', p.name
             LIMIT ' . max(1, $limit),
            [$userId, Like::contains($query), $userId, $userId, $userId, ...Like::rankParams($query)],
        );

        return array_map(static fn (array $r): array => [
            'hash' => (string) $r['hash'],
            'name' => (string) $r['name'],
            'owner' => (string) $r['owner'],
            'owned' => (bool) $r['owned'],
            'tracks' => (int) $r['tracks'],
            'cover' => $r['cover'] === null ? null : (string) $r['cover'],
        ], $rows);
    }

    public function setPublic(int $id, bool $public): void
    {
        $this->db->execute('UPDATE playlists SET public = ? WHERE id = ?', [$public ? 1 : 0, $id]);
    }

    public function findByInvite(string $token): ?Playlist
    {
        $row = $this->db->selectOne('SELECT ' . self::COLUMNS . ' FROM playlists p WHERE p.invite_token = ?', [$token]);

        return $row === null ? null : Playlist::fromRow($row);
    }

    /**
     * The playlists someone made or joined, the most recently changed first,
     * with what the list shows. Generated mixes are not here.
     *
     * @return list<array{hash: string, name: string, owned: bool, owner: string, shared: bool, tracks: int, cover: ?string}>
     */
    public function listFor(int $userId): array
    {
        $rows = $this->db->select(
            'SELECT p.hash, p.name, p.user_id = ? AS owned, u.username AS owner,
                    (p.invite_token IS NOT NULL OR EXISTS (SELECT 1 FROM playlist_members m WHERE m.playlist_id = p.id)) AS shared,
                    (SELECT COUNT(*) FROM playlist_tracks pt WHERE pt.playlist_id = p.id) AS tracks,
                    (SELECT al.cover FROM playlist_tracks pt JOIN tracks t ON t.id = pt.track_id JOIN albums al ON al.id = t.album_id
                     WHERE pt.playlist_id = p.id ORDER BY pt.id LIMIT 1) AS cover
             FROM playlists p JOIN users u ON u.id = p.user_id
             WHERE p.slot IS NULL
               AND (p.user_id = ? OR EXISTS (SELECT 1 FROM playlist_members m WHERE m.playlist_id = p.id AND m.user_id = ?))
             ORDER BY p.updated_at DESC, p.id DESC',
            [$userId, $userId, $userId],
        );

        return array_map(static fn (array $row): array => [
            'hash' => (string) $row['hash'],
            'name' => (string) $row['name'],
            'owned' => (bool) $row['owned'],
            'owner' => (string) $row['owner'],
            'shared' => (bool) $row['shared'],
            'tracks' => (int) $row['tracks'],
            'cover' => $row['cover'] === null ? null : (string) $row['cover'],
        ], $rows);
    }

    /**
     * The same playlists by name only, for the sidebar on every page: no
     * counts and no covers, which listFor() works out per playlist.
     *
     * @return list<array{hash: string, name: string, shared: bool}>
     */
    public function namesFor(int $userId): array
    {
        $rows = $this->db->select(
            'SELECT p.hash, p.name, (p.user_id <> ? OR p.invite_token IS NOT NULL) AS shared
             FROM playlists p
             WHERE p.slot IS NULL
               AND (p.user_id = ? OR EXISTS (SELECT 1 FROM playlist_members m WHERE m.playlist_id = p.id AND m.user_id = ?))
             ORDER BY p.updated_at DESC, p.id DESC',
            [$userId, $userId, $userId],
        );

        return array_map(static fn (array $row): array => [
            'hash' => (string) $row['hash'],
            'name' => (string) $row['name'],
            'shared' => (bool) $row['shared'],
        ], $rows);
    }

    /**
     * The playlists someone can add tracks to (made or joined, not
     * generated), each with how many of $trackIds it holds already.
     *
     * @param list<int> $trackIds
     * @return list<array{hash: string, name: string, owned: bool, holds: int}>
     */
    public function pickFor(int $userId, array $trackIds): array
    {
        $trackIds = array_values(array_unique($trackIds));
        $in = $trackIds === [] ? 'NULL' : Placeholders::list($trackIds);
        $rows = $this->db->select(
            "SELECT p.hash, p.name, p.user_id = ? AS owned,
                    (SELECT COUNT(*) FROM playlist_tracks pt WHERE pt.playlist_id = p.id AND pt.track_id IN ({$in})) AS holds
             FROM playlists p
             WHERE p.slot IS NULL
               AND (p.user_id = ? OR EXISTS (SELECT 1 FROM playlist_members m WHERE m.playlist_id = p.id AND m.user_id = ?))
             ORDER BY p.updated_at DESC, p.id DESC",
            [$userId, ...$trackIds, $userId, $userId],
        );

        return array_map(static fn (array $row): array => [
            'hash' => (string) $row['hash'],
            'name' => (string) $row['name'],
            'owned' => (bool) $row['owned'],
            'holds' => (int) $row['holds'],
        ], $rows);
    }

    /** A new playlist, owned by $userId. */
    public function create(int $userId, string $name): Playlist
    {
        $hash = bin2hex(random_bytes(16));
        $this->db->execute('INSERT INTO playlists (hash, user_id, name) VALUES (?, ?, ?)', [$hash, $userId, $name]);

        return new Playlist((int) $this->db->lastInsertId(), $hash, $userId, $name, null, null);
    }

    public function rename(int $id, string $name): void
    {
        $this->db->execute('UPDATE playlists SET name = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?', [$name, $id]);
    }

    public function delete(int $id): void
    {
        $this->db->transaction(function () use ($id): void {
            $this->db->execute('DELETE FROM playlist_tracks WHERE playlist_id = ?', [$id]);
            $this->db->execute('DELETE FROM playlist_members WHERE playlist_id = ?', [$id]);
            $this->db->execute('DELETE FROM playlists WHERE id = ?', [$id]);
        });
    }

    /**
     * The playlist's tracks, in the order they were added.
     *
     * @return list<int>
     */
    public function trackIds(int $id): array
    {
        $rows = $this->db->select('SELECT track_id FROM playlist_tracks WHERE playlist_id = ? ORDER BY id', [$id]);

        return array_map(static fn (array $row): int => (int) $row['track_id'], $rows);
    }

    /** The running time of every track on it, in ms. */
    public function runtime(int $id): int
    {
        $row = $this->db->selectOne(
            'SELECT COALESCE(SUM(t.length_ms), 0) AS ms FROM playlist_tracks pt JOIN tracks t ON t.id = pt.track_id WHERE pt.playlist_id = ?',
            [$id],
        );

        return (int) ($row['ms'] ?? 0);
    }

    /**
     * Adds every one of these tracks, or, when the playlist holds them all
     * already, takes them all out: the picker's click, as the heart's. A
     * track already there keeps its place. Returns whether they are in now.
     *
     * @param list<int> $trackIds
     */
    public function toggle(int $id, array $trackIds): bool
    {
        $trackIds = array_values(array_unique($trackIds));

        if ($trackIds === []) {
            return false;
        }

        return $this->db->transaction(function () use ($id, $trackIds): bool {
            $held = array_values(array_intersect($trackIds, $this->trackIds($id)));

            if (count($held) === count($trackIds)) {
                $this->remove($id, $trackIds);

                return false;
            }

            foreach (array_diff($trackIds, $held) as $trackId) {
                $this->db->execute('INSERT INTO playlist_tracks (playlist_id, track_id) VALUES (?, ?)', [$id, $trackId]);
            }

            $this->touch($id);

            return true;
        });
    }

    /** @param list<int> $trackIds */
    public function remove(int $id, array $trackIds): void
    {
        foreach (Placeholders::chunks($trackIds) as $chunk) {
            $in = Placeholders::list($chunk);
            $this->db->execute("DELETE FROM playlist_tracks WHERE playlist_id = ? AND track_id IN ({$in})", [$id, ...$chunk]);
        }

        $this->touch($id);
    }

    /**
     * A fresh invite link: any older one stops working. Null turns sharing
     * off; members who joined stay.
     */
    public function setInvite(int $id, ?string $token): void
    {
        $this->db->execute('UPDATE playlists SET invite_token = ? WHERE id = ?', [$token, $id]);
    }

    public function isMember(int $id, int $userId): bool
    {
        return $this->db->selectOne('SELECT 1 AS yes FROM playlist_members WHERE playlist_id = ? AND user_id = ?', [$id, $userId]) !== null;
    }

    /** Joining twice is joining once. */
    public function join(int $id, int $userId): void
    {
        if (!$this->isMember($id, $userId)) {
            $this->db->execute('INSERT INTO playlist_members (playlist_id, user_id) VALUES (?, ?)', [$id, $userId]);
        }
    }

    public function removeMember(int $id, int $userId): void
    {
        $this->db->execute('DELETE FROM playlist_members WHERE playlist_id = ? AND user_id = ?', [$id, $userId]);
    }

    /**
     * Who has joined, in the order they did.
     *
     * @return list<array{user_id: int, username: string, joined_at: string}>
     */
    public function members(int $id): array
    {
        $rows = $this->db->select(
            'SELECT u.id, u.username, m.created_at FROM playlist_members m JOIN users u ON u.id = m.user_id
             WHERE m.playlist_id = ? ORDER BY m.created_at, u.username',
            [$id],
        );

        return array_map(static fn (array $row): array => ['user_id' => (int) $row['id'], 'username' => (string) $row['username'], 'joined_at' => (string) $row['created_at']], $rows);
    }

    public function ownerName(Playlist $playlist): string
    {
        return (string) ($this->db->selectOne('SELECT username FROM users WHERE id = ?', [$playlist->userId])['username'] ?? '');
    }

    /**
     * A listener's generated mixes, in the order the home page shows them.
     *
     * @param list<string> $order slots, first to last
     * @return list<array{hash: string, name: string, slot: string, tracks: int, cover: ?string}>
     */
    public function generatedFor(int $userId, array $order): array
    {
        $rows = $this->db->select(
            'SELECT p.hash, p.name, p.slot,
                    (SELECT COUNT(*) FROM playlist_tracks pt WHERE pt.playlist_id = p.id) AS tracks,
                    (SELECT al.cover FROM playlist_tracks pt JOIN tracks t ON t.id = pt.track_id JOIN albums al ON al.id = t.album_id
                     WHERE pt.playlist_id = p.id ORDER BY pt.id LIMIT 1) AS cover
             FROM playlists p WHERE p.user_id = ? AND p.slot IS NOT NULL',
            [$userId],
        );

        $rank = array_flip($order);
        usort($rows, static fn (array $a, array $b): int => ($rank[$a['slot']] ?? PHP_INT_MAX) <=> ($rank[$b['slot']] ?? PHP_INT_MAX));

        return array_map(static fn (array $row): array => [
            'hash' => (string) $row['hash'],
            'name' => (string) $row['name'],
            'slot' => (string) $row['slot'],
            'tracks' => (int) $row['tracks'],
            'cover' => $row['cover'] === null ? null : (string) $row['cover'],
        ], $rows);
    }

    /**
     * Puts a generated mix's tracks in place, in this order, under the same
     * hash as before so a link to it keeps working, as a daily mix does. A
     * slot not there yet is made; null tracks takes the slot away.
     *
     * @param list<int>|null $trackIds
     */
    public function publishSlot(int $userId, string $slot, string $name, ?array $trackIds): void
    {
        $this->db->transaction(function () use ($userId, $slot, $name, $trackIds): void {
            $row = $this->db->selectOne('SELECT id FROM playlists WHERE user_id = ? AND slot = ?', [$userId, $slot]);
            $id = $row === null ? null : (int) $row['id'];

            if ($trackIds === null) {
                if ($id !== null) {
                    $this->delete($id);
                }

                return;
            }

            if ($id === null) {
                $this->db->execute('INSERT INTO playlists (hash, user_id, name, slot) VALUES (?, ?, ?, ?)', [bin2hex(random_bytes(16)), $userId, $name, $slot]);
                $id = (int) $this->db->lastInsertId();
            }

            $this->db->execute('DELETE FROM playlist_tracks WHERE playlist_id = ?', [$id]);

            // One row at a time keeps the ids, which are the order, in the
            // order given on any database.
            foreach (array_values(array_unique($trackIds)) as $trackId) {
                $this->db->execute('INSERT INTO playlist_tracks (playlist_id, track_id) VALUES (?, ?)', [$id, $trackId]);
            }

            $this->db->execute('UPDATE playlists SET name = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?', [$name, $id]);
        });
    }

    /** The list orders by updated_at, so a change to the tracks moves a playlist up. */
    private function touch(int $id): void
    {
        $this->db->execute('UPDATE playlists SET updated_at = CURRENT_TIMESTAMP WHERE id = ?', [$id]);
    }
}
