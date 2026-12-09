<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Entities\Role;
use App\Entities\User;
use App\Http\Middleware\RecordActivityMiddleware;
use App\Repositories\ActivityRepository;
use App\Tests\Support\TestSchema;
use Hydra\Auth\Contracts\AuthenticatableInterface;
use Hydra\Auth\Contracts\GuardInterface;
use Hydra\Database\Contracts\ConnectionInterface;
use Hydra\Database\PdoConnection;
use Hydra\Http\ClientIpResolver;
use Hydra\Http\Exceptions\HttpException;
use Hydra\Http\RequestId;
use Hydra\Http\Testing\FakeHandler;
use Hydra\Http\TrustedProxies;
use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\NullLogger;
use RuntimeException;
use Throwable;

/**
 * The parts of the activity recorder that the end-to-end flow can't reach: whose
 * address gets written down, and what happens when the log itself fails.
 */
#[CoversClass(RecordActivityMiddleware::class)]
final class RecordActivityMiddlewareTest extends TestCase
{
    private ConnectionInterface $db;

    protected function setUp(): void
    {
        $this->db = new PdoConnection(TestSchema::connect());
    }

    public function test_the_socket_peer_is_recorded_by_default(): void
    {
        $this->middleware()->process(
            $this->request(['REMOTE_ADDR' => '10.0.0.8'])->withHeader('X-Forwarded-For', '203.0.113.5'),
            $this->handler(),
        );

        // The header is present but not trusted: a direct client could have
        // invented it, so the address PHP actually saw wins.
        $this->assertSame('10.0.0.8', $this->row()['ip']);
    }

    public function test_the_request_id_is_recorded_so_the_log_lines_can_be_found(): void
    {
        $this->middleware()->process(
            $this->request()->withAttribute(RequestId::ATTRIBUTE, 'f00dfeed'),
            $this->handler(),
        );

        $this->assertSame('f00dfeed', $this->row()['request_id']);
    }

    public function test_a_request_without_an_id_records_none(): void
    {
        $this->middleware()->process($this->request(), $this->handler());

        $this->assertNull($this->row()['request_id']);
    }

    public function test_a_trusted_forwarded_header_names_the_original_client(): void
    {
        $this->middleware(trustedProxies: ['10.0.0.0/8'])->process(
            $this->request(['REMOTE_ADDR' => '10.0.0.8'])
                ->withHeader('X-Forwarded-For', '203.0.113.5, 10.0.0.2'),
            $this->handler(),
        );

        $this->assertSame('203.0.113.5', $this->row()['ip']);
    }

    public function test_a_client_cannot_name_itself_by_prepending_a_hop(): void
    {
        // The recorded address is what a per-client limit would be keyed on, so
        // a caller that can choose it can choose a fresh budget every request.
        $this->middleware(trustedProxies: ['10.0.0.0/8'])->process(
            $this->request(['REMOTE_ADDR' => '10.0.0.8'])
                ->withHeader('X-Forwarded-For', '1.2.3.4, 203.0.113.5'),
            $this->handler(),
        );

        $this->assertSame('203.0.113.5', $this->row()['ip']);
    }

    public function test_a_trusted_proxy_that_sent_no_header_falls_back_to_the_peer(): void
    {
        $this->middleware(trustedProxies: ['10.0.0.0/8'])
            ->process($this->request(['REMOTE_ADDR' => '10.0.0.8']), $this->handler());

        $this->assertSame('10.0.0.8', $this->row()['ip']);
    }

    public function test_a_request_with_no_peer_records_no_address(): void
    {
        $this->middleware()->process($this->request(), $this->handler());

        $this->assertNull($this->row()['ip']);
    }

    public function test_an_http_exception_is_recorded_at_its_status_and_rethrown(): void
    {
        try {
            $this->middleware()->process(
                $this->request(),
                $this->throwingHandler(new HttpException(403, 'nope')),
            );
            $this->fail('the exception must reach the error handler unchanged');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->status());
        }

        $this->assertSame(403, (int) $this->row()['status']);
    }

    public function test_any_other_failure_is_recorded_as_a_500(): void
    {
        try {
            $this->middleware()->process($this->request(), $this->throwingHandler(new RuntimeException('boom')));
        } catch (RuntimeException) {
        }

        $this->assertSame(500, (int) $this->row()['status']);
    }

    public function test_a_failing_log_does_not_fail_the_request(): void
    {
        $this->db->execute('DROP TABLE activity');

        $response = $this->middleware()->process($this->request(), $this->handler());

        $this->assertSame(200, $response->getStatusCode());
    }

    public function test_a_guard_that_cannot_answer_does_not_fail_the_request(): void
    {
        $middleware = new RecordActivityMiddleware(
            new ActivityRepository($this->db),
            $this->guard(throws: true),
            new NullLogger,
        );

        $this->assertSame(200, $middleware->process($this->request(), $this->handler())->getStatusCode());
        $this->assertNull($this->db->selectOne('SELECT * FROM activity'));
    }

    /**
     * Every signed-in user can read this table, and an admin looking up a
     * leaked token pastes it into the query string. The same search comes back
     * as the referer of whatever is clicked next.
     */
    public function test_a_token_in_the_query_or_the_referer_is_not_written_down(): void
    {
        $token = 'hyd_' . str_repeat('A', 43);

        $this->middleware()->process(
            $this->request(path: "/admin/access?q={$token}&sort=name")
                ->withHeader('Referer', "https://example.com/admin/access?q={$token}"),
            $this->handler(),
        );

        $row = $this->row();
        $this->assertSame('q=hyd_…&sort=name', $row['query']);
        $this->assertSame('https://example.com/admin/access?q=hyd_…', $row['referer']);
    }

    public function test_a_dashboard_card_polling_itself_is_not_recorded(): void
    {
        // One row a minute per open tab, all of them naming the card that draws
        // the traffic chart: the log would end up mostly about itself.
        $response = $this->middleware()
            ->process($this->request(path: '/admin/dashboard/w/traffic'), $this->handler());

        $this->assertSame(200, $response->getStatusCode());
        $this->assertNull($this->db->selectOne('SELECT * FROM activity'));
    }

    public function test_the_page_the_cards_sit_on_is_still_recorded(): void
    {
        // Only the fragments are noise. Someone opening the dashboard is a
        // visit like any other, and dropping it would hide real use.
        $this->middleware()->process($this->request(path: '/admin/dashboard'), $this->handler());

        $this->assertSame('/admin/dashboard', $this->row()['path']);
    }

    /** @param list<string> $trustedProxies */
    private function middleware(array $trustedProxies = []): RecordActivityMiddleware
    {
        return new RecordActivityMiddleware(
            new ActivityRepository($this->db),
            $this->guard(),
            new NullLogger,
            new ClientIpResolver(new TrustedProxies($trustedProxies)),
        );
    }

    private function guard(bool $throws = false): GuardInterface
    {
        return new class ($throws) implements GuardInterface {
            public function __construct(private readonly bool $throws) {}

            public function user(): AuthenticatableInterface
            {
                if ($this->throws) {
                    throw new RuntimeException('no session');
                }

                return new User(7, 'boss', 'boss@example.com', 'hash', Role::Admin, '2026-09-09 00:00:00');
            }

            public function check(): bool
            {
                return true;
            }
            public function id(): int
            {
                return 7;
            }
            public function attempt(string $username, string $password): bool
            {
                return false;
            }
            public function login(AuthenticatableInterface $user): void {}
            public function refresh(AuthenticatableInterface $user): void {}
            public function logout(): void {}
        };
    }

    /** @param array<string, mixed> $serverParams */
    private function request(array $serverParams = [], string $path = '/admin/users?page=2'): ServerRequestInterface
    {
        return (new Psr17Factory)->createServerRequest('GET', $path, $serverParams);
    }

    /** @return array<string, mixed> */
    private function row(): array
    {
        $row = $this->db->selectOne('SELECT * FROM activity ORDER BY id');
        $this->assertNotNull($row, 'the request should have been recorded');

        return $row;
    }

    private function handler(): FakeHandler
    {
        return FakeHandler::respondingWith((new Psr17Factory)->createResponse(200));
    }

    private function throwingHandler(Throwable $e): FakeHandler
    {
        return FakeHandler::throwing($e);
    }
}
