<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Admin\Sources\UserSource;
use App\Repositories\ApiTokenRepository;
use App\Repositories\SignInRepository;
use App\Repositories\UserRepository;
use App\Tests\Support\TestSchema;
use Hydra\Admin\Contracts\SourceInterface;
use Hydra\Admin\DateRange;
use Hydra\Admin\Exceptions\WriteRejected;
use Hydra\Admin\Testing\WritableSourceContractTestCase;
use Hydra\Auth\Contracts\GuardInterface;
use Hydra\Auth\Testing\FakeGuard;
use Hydra\Auth\Testing\FakeHasher;
use Hydra\Auth\Testing\FakeUser;
use Hydra\Database\PdoConnection;
use PDO;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * The users table's read and write side, held to the framework's published
 * source contract — the whole ladder, since this source implements every write
 * interface the admin knows about.
 *
 * The signed-in account is somebody the fixture does not hold, so nothing here
 * runs into the source's refusal to delete it; that refusal is policy and has
 * its own test rather than being the contract's business.
 */
#[CoversClass(UserSource::class)]
final class UserSourceTest extends WritableSourceContractTestCase
{
    private PDO $pdo;
    private UserSource $source;

    protected function setUp(): void
    {
        $this->pdo = TestSchema::connect();

        // No name carries a %, a _ or a !, which is what lets the wildcard
        // cases read a match for one of those as the search term reaching the
        // LIKE unescaped rather than as the data really holding it.
        // Two roles rather than one: role is the column the source filters by,
        // and a fixture where every row holds the same value cannot tell a
        // filter that ran from a filter that was dropped.
        $users = ['ada' => 'admin', 'grace' => 'admin', 'alan' => 'user', 'edsger' => 'user', 'barbara' => 'user'];

        $day = 1;

        foreach ($users as $username => $role) {
            $this->pdo->prepare('INSERT INTO users (username, email, password_hash, role, created_at) VALUES (?, ?, ?, ?, ?)')
                ->execute([$username, "{$username}@example.com", 'hashed-secret', $role, sprintf('2026-10-0%d 12:00:00', $day++)]);
        }

        $db = new PdoConnection($this->pdo);
        $this->source = new UserSource($db, $this->guard(), new FakeHasher, new UserRepository($db), new ApiTokenRepository($db), new SignInRepository($db));
    }

    /** @return array<string, DateRange> */
    protected function rangeValues(): array
    {
        // One sign-up a day from the 1st, so the 2nd and 3rd hold two of five.
        return ['created_at' => $this->days('2026-10-02', '2026-10-03')];
    }

    protected function source(): SourceInterface
    {
        return $this->source;
    }

    protected function rowCount(): int
    {
        return 5;
    }

    protected function sortColumn(): string
    {
        return 'id';
    }

    protected function searchMatchingSomeRows(): string
    {
        return 'grace';
    }

    /** @return array<string, string> */
    protected function filterValues(): array
    {
        return ['role' => 'admin'];
    }

    protected function newRow(): array
    {
        return ['username' => 'linus', 'email' => 'linus@example.com', 'role' => 'user', 'password' => 'a-long-enough-secret'];
    }

    protected function editedRow(): array
    {
        return ['username' => 'ada-the-second', 'email' => 'ada2@example.com', 'role' => 'admin'];
    }

    protected function readBack(array $data): array
    {
        // The digest is written and never returned: COLUMNS does not name it,
        // and a case insisting the password came back would be asking the
        // source for the defect.
        unset($data['password']);

        return $data;
    }

    public function test_create_rejects_an_address_in_use_whatever_the_case(): void
    {
        $this->expectExceptionObject(WriteRejected::on('email', 'That email address is already in use.'));

        $this->source->create(['username' => 'linus', 'email' => 'ADA@example.com', 'password' => 'secret-enough']);
    }

    public function test_update_rejects_another_accounts_address(): void
    {
        $this->expectExceptionObject(WriteRejected::on('email', 'That email address is already in use.'));

        $this->source->update('1', ['username' => 'ada', 'email' => 'grace@example.com']);
    }

    public function test_an_unchanged_address_stays_verified(): void
    {
        $this->pdo->exec("UPDATE users SET email_verified_at = '2026-01-01 00:00:00' WHERE id = 1");

        $this->source->update('1', ['username' => 'ada-renamed', 'email' => 'ada@example.com', 'role' => 'admin']);

        $this->assertSame('2026-01-01 00:00:00', $this->verifiedAt(1));
    }

    public function test_a_changed_address_must_be_verified_again(): void
    {
        // Verification proved a mailbox, and this is a different one.
        $this->pdo->exec("UPDATE users SET email_verified_at = '2026-01-01 00:00:00' WHERE id = 1");

        $this->source->update('1', ['username' => 'ada', 'email' => 'ada@elsewhere.test', 'role' => 'admin']);

        $this->assertNull($this->verifiedAt(1));
    }

    public function test_an_admin_cannot_change_their_own_role(): void
    {
        $this->expectExceptionObject(WriteRejected::on('role', 'You cannot change your own role.'));

        $this->signedInAs(1)->update('1', ['username' => 'ada', 'email' => 'ada@example.com', 'role' => 'user']);
    }

    public function test_an_admin_can_edit_their_own_row_keeping_the_role(): void
    {
        $this->signedInAs(1)->update('1', ['username' => 'ada-renamed', 'email' => 'ada@example.com', 'role' => 'admin']);

        $this->assertSame('ada-renamed', $this->pdo->query('SELECT username FROM users WHERE id = 1')->fetchColumn());
    }

    public function test_an_admin_can_change_another_admin_s_role(): void
    {
        $this->signedInAs(1)->update('2', ['username' => 'grace', 'email' => 'grace@example.com', 'role' => 'user']);

        $this->assertSame('user', $this->pdo->query('SELECT role FROM users WHERE id = 2')->fetchColumn());
    }

    public function test_a_create_stores_the_avatar_key_it_was_handed(): void
    {
        $id = $this->source->create([
            'username' => 'linus', 'email' => 'linus@example.com', 'role' => 'user', 'password' => 'secret-enough',
            'avatar' => 'private:avatars/abc.png',
        ]);

        $this->assertSame('private:avatars/abc.png', $this->avatarOf((int) $id));
    }

    public function test_an_update_that_says_nothing_about_the_avatar_keeps_it(): void
    {
        $this->pdo->exec("UPDATE users SET avatar = 'private:avatars/abc.png' WHERE id = 3");

        $this->source->update('3', ['username' => 'alan', 'email' => 'alan@example.com', 'role' => 'user']);

        $this->assertSame('private:avatars/abc.png', $this->avatarOf(3));
    }

    public function test_an_update_can_replace_or_clear_the_avatar(): void
    {
        $this->pdo->exec("UPDATE users SET avatar = 'private:avatars/abc.png' WHERE id = 3");
        $row = ['username' => 'alan', 'email' => 'alan@example.com', 'role' => 'user'];

        $this->source->update('3', [...$row, 'avatar' => 'private:avatars/def.png']);
        $this->assertSame('private:avatars/def.png', $this->avatarOf(3));

        $this->source->update('3', [...$row, 'avatar' => null]);
        $this->assertNull($this->avatarOf(3));
    }

    public function test_the_avatar_s_name_is_written_beside_its_key(): void
    {
        $id = $this->source->create([
            'username' => 'linus', 'email' => 'linus@example.com', 'role' => 'user', 'password' => 'secret-enough',
            'avatar' => 'private:avatars/abc.png', 'avatar_name' => 'Linus.png',
        ]);
        $this->assertSame('Linus.png', $this->avatarNameOf((int) $id));

        $row = ['username' => 'linus', 'email' => 'linus@example.com', 'role' => 'user'];
        $this->source->update($id, [...$row, 'avatar' => 'private:avatars/def.png', 'avatar_name' => 'New.png']);
        $this->assertSame('New.png', $this->avatarNameOf((int) $id));

        $this->source->update($id, [...$row, 'avatar' => null, 'avatar_name' => null]);
        $this->assertNull($this->avatarNameOf((int) $id));
    }

    public function test_a_name_is_never_kept_without_a_key(): void
    {
        $this->source->update('3', [
            'username' => 'alan', 'email' => 'alan@example.com', 'role' => 'user',
            'avatar' => null, 'avatar_name' => 'orphan.png',
        ]);

        $this->assertNull($this->avatarNameOf(3));
    }

    private function signedInAs(int $id): UserSource
    {
        $db = new PdoConnection($this->pdo);

        return new UserSource($db, FakeGuard::signedInAs(new FakeUser($id)), new FakeHasher, new UserRepository($db), new ApiTokenRepository($db), new SignInRepository($db));
    }

    private function avatarOf(int $id): ?string
    {
        $statement = $this->pdo->prepare('SELECT avatar FROM users WHERE id = ?');
        $statement->execute([$id]);

        return $statement->fetchColumn() ?: null;
    }

    private function verifiedAt(int $id): ?string
    {
        $statement = $this->pdo->prepare('SELECT email_verified_at FROM users WHERE id = ?');
        $statement->execute([$id]);

        return $statement->fetchColumn() ?: null;
    }

    /** Signed in as an id the fixture does not hold, so no row here is protected. */
    private function guard(): GuardInterface
    {
        return FakeGuard::signedInAs(new FakeUser(99));
    }

    private function avatarNameOf(int $id): ?string
    {
        $statement = $this->pdo->prepare('SELECT avatar_name FROM users WHERE id = ?');
        $statement->execute([$id]);

        return $statement->fetchColumn() ?: null;
    }
}
