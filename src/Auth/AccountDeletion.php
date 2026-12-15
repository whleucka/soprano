<?php

declare(strict_types=1);

namespace App\Auth;

use Hydra\Database\Contracts\ConnectionInterface;

/**
 * Deleting an account, by its owner. Everything that is theirs goes: likes,
 * playlists (and their tracks and members), memberships, podcast progress,
 * preferences, tokens, sign-ins, notifications, and follows either way. Their plays stay, with no
 * one's name on them, so the library's play counts do not drop; and the
 * request log and the audit keep their rows without the account.
 *
 * The migrations' foreign keys would do most of this on MariaDB; it is
 * written out so it is the same on any database, and so a new table with a
 * user_id is a decision here (AccountDeletionTest lists them all).
 */
final readonly class AccountDeletion
{
    /** Rows that are the account's and go with it. */
    public const DELETED = [
        'user_preferences', 'track_likes', 'playlist_members', 'radio_station_likes',
        'podcast_likes', 'podcast_progress', 'api_tokens', 'sign_ins', 'notifications',
        'user_recovery_codes',
    ];

    /** Rows that stay, with the account taken off them. */
    public const ANONYMISED = ['track_plays', 'audit', 'activity'];

    public function __construct(private ConnectionInterface $db) {}

    /** Whether deleting this account would leave no admin to run the place. */
    public function isLastAdmin(int $userId): bool
    {
        $admins = $this->db->select("SELECT id FROM users WHERE role = 'admin'");

        return count($admins) === 1 && (int) $admins[0]['id'] === $userId;
    }

    public function delete(int $userId): void
    {
        $this->db->transaction(function () use ($userId): void {
            // Their own playlists, with what is in them and who was invited.
            $this->db->execute('DELETE FROM playlist_tracks WHERE playlist_id IN (SELECT id FROM playlists WHERE user_id = ?)', [$userId]);
            $this->db->execute('DELETE FROM playlist_members WHERE playlist_id IN (SELECT id FROM playlists WHERE user_id = ?)', [$userId]);
            $this->db->execute('DELETE FROM playlists WHERE user_id = ?', [$userId]);

            // Keyed on two columns, not user_id: whom they followed, and who followed them.
            $this->db->execute('DELETE FROM follows WHERE follower_id = ? OR followed_id = ?', [$userId, $userId]);

            foreach (self::DELETED as $table) {
                $this->db->execute("DELETE FROM {$table} WHERE user_id = ?", [$userId]);
            }

            $this->db->execute('UPDATE track_plays SET user_id = NULL WHERE user_id = ?', [$userId]);
            $this->db->execute('UPDATE audit SET user_id = NULL WHERE user_id = ?', [$userId]);
            $this->db->execute('UPDATE activity SET user_id = NULL, username = NULL WHERE user_id = ?', [$userId]);
            $this->db->execute('DELETE FROM users WHERE id = ?', [$userId]);
        });
    }
}
