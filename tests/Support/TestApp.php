<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Config\LibraryConfig;
use App\Entities\Role;
use App\Providers\AppServiceProvider;
use Hydra\Admin\AdminServiceProvider;
use Hydra\Admin\Testing\FakeReleaseFeed;
use Hydra\Admin\Updates\UpdateCheck;
use Hydra\Auth\AuthConfig;
use Hydra\Auth\AuthenticateMiddleware;
use Hydra\Auth\AuthServiceProvider;
use Hydra\Auth\Contracts\HasherInterface;
use Hydra\Auth\Contracts\SignInStoreInterface;
use Hydra\Auth\Contracts\UserProviderInterface;
use Hydra\Auth\SessionGuard;
use Hydra\Authorization\AuthorizationServiceProvider;
use Hydra\Broadcast\BroadcastServiceProvider;
use Hydra\Broadcast\Hub\HubStatus;
use Hydra\Broadcast\Testing\FakeBroadcastServiceProvider;
use Hydra\Broadcast\Testing\FakeHubStatus;
use Hydra\Cache\ArrayStore;
use Hydra\Cache\Testing\ArrayCacheServiceProvider;
use Hydra\CommonMark\CommonMarkServiceProvider;
use Hydra\Core\Application;
use Hydra\Core\Clock\ClockServiceProvider;
use Hydra\Core\Contracts\ContainerInterface;
use Hydra\Core\Environment;
use Hydra\Core\Testing\FixedSignerServiceProvider;
use Hydra\Csrf\Testing\CarriesCsrfToken;
use Hydra\Database\Contracts\ConnectionInterface;
use Hydra\Database\PdoConnection;
use Hydra\Event\EventServiceProvider;
use Hydra\Filesystem\FilesystemServiceProvider;
use Hydra\Http\Maintenance;
use Hydra\Http\Testing\Client;
use Hydra\Http\Testing\TestResponse;
use Hydra\Image\ImageServiceProvider;
use Hydra\Kernel\HttpServiceProvider;
use Hydra\Log\Testing\CapturingLogger;
use Hydra\Mail\MailServiceProvider;
use Hydra\Mail\Testing\FakeMailer;
use Hydra\Mail\Testing\FakeMailServiceProvider;
use Hydra\Nyholm\NyholmServiceProvider;
use Hydra\PhpDi\Container;
use Hydra\Queue\Worker;
use Hydra\Scheduler\SchedulerServiceProvider;
use Hydra\Seo\SiteMeta;
use Hydra\Session\Contracts\SessionInterface;
use Hydra\Session\Testing\ArraySessionServiceProvider;
use Hydra\Throttle\ThrottleServiceProvider;
use PDO;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * The application as {@see \App\Bootstrap} composes it, booted for a flow test.
 *
 * Kernel::application() and Bootstrap register the real providers in this
 * order; here each one that needs the outside world is swapped for its double
 * in the same slot — a session with no session_start(), a store with no Redis,
 * a signer with no APP_KEY, a mailer that sends nothing, and an in-memory
 * database — because the Environment deliberately has no .env to read.
 */
final class TestApp
{
    /** The password every seeded account holds. */
    public const PASSWORD = 'correct-horse-battery-staple';

    /** APP_URL for every test: the process environment's is rewritten by the config tests. */
    public const URL = 'http://hydra.test';

    private function __construct(
        private readonly Application $application,
        private readonly ContainerInterface $container,
        private readonly CapturingLogger $log,
        private readonly PDO $pdo,
    ) {}

    public static function boot(): self
    {
        $container = Container::create();
        $container->instance(ContainerInterface::class, $container);
        $container->instance(Environment::class, new Environment(__DIR__));

        $application = (new Application($container))
            ->register(new ClockServiceProvider)
            ->register(new ArraySessionServiceProvider)
            ->register(new EventServiceProvider)
            ->register(new AuthServiceProvider)
            ->register(new AuthorizationServiceProvider)
            ->register(new NyholmServiceProvider)
            ->register(new FixedSignerServiceProvider)
            ->register(new ArrayCacheServiceProvider)
            ->register(new MailServiceProvider)
            ->register(new FakeMailServiceProvider)
            ->register(new BroadcastServiceProvider)
            ->register(new FakeBroadcastServiceProvider)
            ->register(new ThrottleServiceProvider)
            ->register(new HttpServiceProvider(
                controllers: AppServiceProvider::CONTROLLERS,
                middleware: AppServiceProvider::MIDDLEWARE,
                // Scanned live and written nowhere: a cached route table is a
                // file two tests would share.
                routeCacheEnabled: false,
                routeCachePath: '/dev/null',
            ))
            ->register(new SchedulerServiceProvider(lockPath: sys_get_temp_dir() . '/hydra-app-locks-' . getmypid()))
            // A directory per boot: an upload one test makes is not a file
            // the next one finds.
            ->register(new FilesystemServiceProvider(
                storagePath: sys_get_temp_dir() . '/hydra-app-storage-' . getmypid() . '-' . bin2hex(random_bytes(4)),
                publicPath: sys_get_temp_dir() . '/hydra-app-public-' . getmypid(),
            ))
            ->register(new CommonMarkServiceProvider)
            ->register(new ImageServiceProvider(AppServiceProvider::images()))
            ->register(new AppServiceProvider)
            ->register(new AdminServiceProvider(
                modules: AppServiceProvider::MODULES,
                prefix: '/admin',
                middleware: [AuthenticateMiddleware::class],
            ));

        // Before boot(): the listeners are built with whatever LoggerInterface
        // resolves to then. In memory, because the pipeline logs a line per
        // request and on stderr those read as PHPUnit failures.
        $log = new CapturingLogger;
        $container->instance(LoggerInterface::class, $log);

        $application->boot();

        // Every flow that signs in pays the hash cost, and none is about bcrypt.
        $container->instance(AuthConfig::class, new AuthConfig(hashCost: 4));
        $container->instance(SiteMeta::class, AppServiceProvider::siteMeta(self::URL, 'Hydra'));

        // A flag of its own: `down` on the machine running the suite would
        // otherwise answer every flow in it with a 503.
        $container->instance(Maintenance::class, new Maintenance(
            sys_get_temp_dir() . '/hydra-app-maintenance-' . getmypid() . '-' . bin2hex(random_bytes(4)) . '.json',
        ));

        // An empty library of its own. The default is /music, which in the
        // php container is the real library: a scheduled tick on a multiple
        // of five minutes would sync it into the test database. A test that
        // wants tracks binds Fixtures/music itself.
        $library = sys_get_temp_dir() . '/hydra-app-library-' . getmypid() . '-' . bin2hex(random_bytes(4));
        mkdir($library);
        $container->instance(LibraryConfig::class, new LibraryConfig($library));

        // The admin footer asks the release feed, and a suite must not.
        $container->instance(UpdateCheck::class, new UpdateCheck(new FakeReleaseFeed, new ArrayStore, '0.0.0'));

        // The hub's status lives on Redis, which no test here has: this one
        // says nothing until a test writes a report into it.
        $hubStatus = new FakeHubStatus;
        $container->instance(FakeHubStatus::class, $hubStatus);
        $container->instance(HubStatus::class, $hubStatus);

        $pdo = TestSchema::connect();
        $container->instance(PDO::class, $pdo);
        $container->instance(ConnectionInterface::class, new PdoConnection($pdo));

        return new self($application, $container, $log, $pdo);
    }

    public function application(): Application
    {
        return $this->application;
    }

    public function container(): ContainerInterface
    {
        return $this->container;
    }

    /** @return mixed */
    public function get(string $id)
    {
        return $this->container->get($id);
    }

    public function db(): ConnectionInterface
    {
        return $this->container->get(ConnectionInterface::class);
    }

    public function pdo(): PDO
    {
        return $this->pdo;
    }

    public function log(): CapturingLogger
    {
        return $this->log;
    }

    public function mailer(): FakeMailer
    {
        return $this->container->get(FakeMailer::class);
    }

    /** Drains the queue as the scheduler would, and says how many jobs it took. */
    public function work(): int
    {
        $worker = $this->container->get(Worker::class);
        $total = 0;

        while (($handled = $worker->batch()) > 0) {
            $total += $handled;
        }

        return $total;
    }

    public function queued(): int
    {
        return count($this->db()->select('SELECT id FROM jobs'));
    }

    /**
     * The guard the next request would build over this session. The container's
     * own caches the user for the whole test, so it never re-checks a session.
     */
    public function nextGuard(): SessionGuard
    {
        $session = $this->container->get(SessionInterface::class);
        $session->start();

        // Built as AuthServiceProvider builds it, sign-in records included, so
        // a revoked sign-in reads as signed out here as it would in the app.
        return new SessionGuard(
            $session,
            $this->container->get(UserProviderInterface::class),
            $this->container->get(HasherInterface::class),
            null,
            $this->container->get(SignInStoreInterface::class),
            $this->container->get(ClockInterface::class),
        );
    }

    /** A client whose unsafe requests carry the session's CSRF token. */
    public function http(): Client
    {
        return Client::for($this->container, [CarriesCsrfToken::for($this->container)]);
    }

    /** Returns the id of the seeded user. */
    public function seed(string $username, Role $role = Role::DEFAULT): int
    {
        $this->pdo->prepare('INSERT INTO users (username, email, password_hash, role) VALUES (?, ?, ?, ?)')
            ->execute([
                $username,
                "{$username}@example.com",
                $this->container->get(HasherInterface::class)->hash(self::PASSWORD),
                $role->value,
            ]);

        return (int) $this->pdo->lastInsertId();
    }

    public function login(string $username, string $password = self::PASSWORD): TestResponse
    {
        return $this->http()->post('/login', ['username' => $username, 'password' => $password]);
    }
}
