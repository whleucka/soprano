<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Auth\AccountDeletion;
use App\Entities\Role;
use App\Tests\Support\LibraryRows;
use App\Tests\Support\TestApp;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

/** A listener deleting their own account from Settings › Account. */
#[CoversNothing]
final class AccountDeletionFlowTest extends TestCase
{
    private TestApp $app;

    private int $listener;

    private int $friend;

    protected function setUp(): void
    {
        $this->app = TestApp::boot();
        $this->app->seed('boss', Role::Admin);
        $this->listener = $this->app->seed('listener');
        $this->friend = $this->app->seed('friend');

        $rows = new LibraryRows($this->app->pdo());
        $rows->artist(1, 'Artist');
        $rows->album(1, 1, 'Album');
        $rows->track(1, 1, 1, 'Song');
        $rows->play(1, $this->listener, '2026-11-01 12:00:00');
        $rows->play(1, $this->friend, '2026-11-01 12:00:00');
        $rows->like(1, $this->listener, '2026-11-01 12:00:00');
        $rows->like(1, $this->friend, '2026-11-01 12:00:00');

        $pdo = $this->app->pdo();
        // The listener's playlist, which the friend joined; and the friend's, which the listener joined.
        $pdo->exec("INSERT INTO playlists (id, hash, user_id, name) VALUES (1, 'a1', {$this->listener}, 'Mine'), (2, 'b2', {$this->friend}, 'Theirs')");
        $pdo->exec('INSERT INTO playlist_tracks (playlist_id, track_id) VALUES (1, 1), (2, 1)');
        $pdo->exec("INSERT INTO playlist_members (playlist_id, user_id) VALUES (1, {$this->friend}), (2, {$this->listener})");
        // They follow each other, and the friend follows the admin.
        $pdo->exec("INSERT INTO follows (follower_id, followed_id) VALUES ({$this->listener}, {$this->friend}), ({$this->friend}, {$this->listener}), ({$this->friend}, 1)");
        $pdo->exec("INSERT INTO user_preferences (user_id, name, value) VALUES ({$this->listener}, 'default_shuffle', '1')");
        $pdo->exec("INSERT INTO activity (user_id, username, method, path, status, duration_ms) VALUES ({$this->listener}, 'listener', 'GET', '/home', 200, 5)");
    }

    public function test_a_wrong_password_deletes_nothing(): void
    {
        $this->app->login('listener');

        $this->app->http()->post('/admin/settings/account', ['intent' => 'delete', 'current_password' => 'wrong'])
            ->assertStatus(422)
            ->assertSee('your account was not deleted');
        $this->app->http()->post('/admin/settings/account', ['intent' => 'delete'])->assertStatus(422)->assertSee('Enter your password');

        $this->assertSame(1, $this->rowsOf('users', 'id', $this->listener));
    }

    public function test_the_only_admin_cannot_delete_themselves(): void
    {
        $this->app->login('boss');

        $this->app->http()->post('/admin/settings/account', ['intent' => 'delete', 'current_password' => TestApp::PASSWORD])
            ->assertStatus(422)
            ->assertSee('You are the only admin');
    }

    public function test_deleting_takes_what_is_theirs_and_keeps_the_plays_without_a_name(): void
    {
        $this->app->login('listener');

        $this->app->http()->post('/admin/settings/account', ['intent' => 'delete', 'current_password' => TestApp::PASSWORD])
            ->assertRedirect('/login');
        $this->app->http()->get('/login')->assertSee('Your account has been deleted.');
        $this->app->http()->get('/home')->assertRedirect('/login');

        $this->assertSame(0, $this->rowsOf('users', 'id', $this->listener));
        $this->assertSame(0, $this->rowsOf('track_likes', 'user_id', $this->listener));
        $this->assertSame(0, $this->rowsOf('user_preferences', 'user_id', $this->listener));
        $this->assertSame(0, $this->rowsOf('playlists', 'id', 1));
        $this->assertSame(0, $this->rowsOf('playlist_tracks', 'playlist_id', 1));
        $this->assertSame(0, $this->rowsOf('playlist_members', 'user_id', $this->listener));
        $this->assertSame(0, $this->rowsOf('activity', 'user_id', $this->listener));
        $this->assertSame(0, $this->rowsOf('follows', 'follower_id', $this->listener));
        $this->assertSame(0, $this->rowsOf('follows', 'followed_id', $this->listener));
        $this->assertSame(1, $this->rowsOf('follows', 'follower_id', $this->friend), 'the friend still follows the admin');
        $this->assertSame(1, (int) $this->app->db()->selectOne('SELECT COUNT(*) AS n FROM track_plays WHERE user_id IS NULL')['n'], 'their play stays, with no name');
        // The request log keeps its rows, with the name taken off.
        $this->assertSame(0, (int) $this->app->db()->selectOne("SELECT COUNT(*) AS n FROM activity WHERE username = 'listener'")['n']);
        $this->assertGreaterThan(0, (int) $this->app->db()->selectOne("SELECT COUNT(*) AS n FROM activity WHERE user_id IS NULL AND duration_ms = 5")['n']);

        // The friend's things are untouched, their own playlist included.
        $this->assertSame(1, $this->rowsOf('track_likes', 'user_id', $this->friend));
        $this->assertSame(1, $this->rowsOf('track_plays', 'user_id', $this->friend));
        $this->assertSame(1, $this->rowsOf('playlists', 'id', 2));
        $this->assertSame(1, $this->rowsOf('playlist_tracks', 'playlist_id', 2));
        $this->assertSame(1, (int) $this->app->db()->selectOne("SELECT COUNT(*) AS n FROM audit WHERE message = 'account.deleted'")['n']);
    }

    public function test_every_table_with_a_user_id_is_decided(): void
    {
        $pdo = $this->app->pdo();
        $tables = $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table'")->fetchAll(\PDO::FETCH_COLUMN);
        $withUser = [];

        foreach ($tables as $table) {
            foreach ($pdo->query("PRAGMA table_info({$table})")->fetchAll(\PDO::FETCH_ASSOC) as $column) {
                if ($column['name'] === 'user_id') {
                    $withUser[] = $table;
                }
            }
        }

        $decided = [...AccountDeletion::DELETED, ...AccountDeletion::ANONYMISED, 'playlists'];
        sort($withUser);
        sort($decided);

        $this->assertSame($decided, $withUser, 'a table with a user_id is missing from AccountDeletion (or one there is gone)');
    }

    /** @phpstan-impure */
    private function rowsOf(string $table, string $column, int $value): int
    {
        return (int) $this->app->db()->selectOne("SELECT COUNT(*) AS n FROM {$table} WHERE {$column} = ?", [$value])['n'];
    }
}
