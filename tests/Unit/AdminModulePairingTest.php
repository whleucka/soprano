<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Config\LogConfig;
use App\Providers\AppServiceProvider;
use App\Repositories\ApiTokenRepository;
use App\Repositories\LockoutRepository;
use App\Repositories\SignInRepository;
use App\Tests\Support\Console;
use App\Tests\Support\TestSchema;
use DateTimeZone;
use Hydra\Admin\Console\AdminCheckCommand;
use Hydra\Admin\Contracts\DescribesColumnsInterface;
use Hydra\Admin\Files\FileReferences;
use Hydra\Admin\ModuleRegistry;
use Hydra\Auth\Contracts\ApiTokenStoreInterface;
use Hydra\Auth\Contracts\GuardInterface;
use Hydra\Auth\Contracts\HasherInterface;
use Hydra\Auth\Contracts\SignInStoreInterface;
use Hydra\Auth\Contracts\UserProviderInterface;
use Hydra\Auth\SessionGuard;
use Hydra\Auth\Testing\ArrayUserProvider;
use Hydra\Auth\Testing\FakeGuard;
use Hydra\Auth\Testing\FakeHasher;
use Hydra\Auth\Testing\FakeUser;
use Hydra\Cache\ArrayStore;
use Hydra\Console\ExitCode;
use Hydra\Core\Clock\SystemClock;
use Hydra\Core\Contracts\ContainerInterface;
use Hydra\Database\Contracts\ConnectionInterface;
use Hydra\Database\PdoConnection;
use Hydra\Filesystem\Disks;
use Hydra\Filesystem\LocalPublicStorage;
use Hydra\Filesystem\LocalStorage;
use Hydra\Http\ClientIpResolver;
use Hydra\PhpDi\Container;
use Hydra\Queue\DatabaseQueue;
use Hydra\Scheduler\DatabaseRunLog;
use Hydra\Scheduler\Schedule;
use Hydra\Scheduler\SchedulerConfig;
use Hydra\Session\Stores\ArraySessionStore;
use Hydra\Throttle\Contracts\LockoutStoreInterface;
use Hydra\Throttle\RateLimiter;
use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;

/**
 * Every module in `AppServiceProvider::MODULES` against the source it reads.
 *
 * This is `admin:check` run over the real module list, and it is here because
 * the command is not in `composer qa` and cannot be: it needs a booted
 * application and a database, and CI has neither at the point the suite runs.
 * What the command catches is silent — a `->filterable()` field the source does
 * not list builds no clause at all, so the screen answers a narrowed request
 * with the whole table and says nothing — so leaving it to be run by hand would
 * leave it not run.
 *
 * It replaces the per-module pairing assertions that used to sit in each source
 * test. Those checked one column each, by hand, and only for the modules
 * somebody remembered to write one for; this covers every field of every
 * module, including the ones added after it was written.
 */
#[CoversNothing]
final class AdminModulePairingTest extends TestCase
{
    private ModuleRegistry $registry;

    protected function setUp(): void
    {
        $this->registry = new ModuleRegistry($this->container(), AppServiceProvider::MODULES);
    }

    public function test_every_module_names_only_columns_its_source_offers(): void
    {
        $run = Console::run(new AdminCheckCommand($this->registry), []);

        $this->assertSame(ExitCode::Success, $run->code, $run->display());
    }

    public function test_every_module_that_declares_a_source_is_one_the_check_can_read(): void
    {
        // The check reports a source it cannot build as *unchecked*, which is
        // the right answer for a join or a remote service and the wrong one for
        // a source this harness simply failed to construct. Resolving each one
        // here turns that silence into a failure: without it, a module whose
        // source gained a dependency would go on passing the case above while
        // being checked against nothing at all.
        foreach ($this->registry->all() as $blueprint) {
            if ($blueprint->source === null) {
                continue;
            }

            $this->assertInstanceOf(
                DescribesColumnsInterface::class,
                $this->registry->source($blueprint),
                sprintf('The "%s" module\'s source cannot describe its columns.', $blueprint->slug),
            );
        }
    }

    private function container(): ContainerInterface
    {
        $container = Container::create();
        $container->instance(ContainerInterface::class, $container);
        $container->instance(ConnectionInterface::class, $db = new PdoConnection(TestSchema::connect()));
        $container->instance(DatabaseQueue::class, new DatabaseQueue($db, new SystemClock, 'sqlite'));
        $container->instance(LogConfig::class, new LogConfig('php://stderr'));
        $container->instance(Schedule::class, new Schedule(new DateTimeZone('UTC')));
        $container->instance(SchedulerConfig::class, new SchedulerConfig(new DateTimeZone('UTC'), sys_get_temp_dir()));
        $container->instance(DatabaseRunLog::class, new DatabaseRunLog($db, new SystemClock));
        $container->instance(ClockInterface::class, new SystemClock);
        $container->instance(HasherInterface::class, new FakeHasher);
        $container->instance(GuardInterface::class, $this->guard());
        $container->instance(ApiTokenStoreInterface::class, new ApiTokenRepository($db));
        $container->instance(SignInStoreInterface::class, new SignInRepository($db));
        $container->instance(LockoutStoreInterface::class, new LockoutRepository($db));
        $container->instance(RateLimiter::class, new RateLimiter(new ArrayStore, new ClientIpResolver));
        $container->instance(SessionGuard::class, new SessionGuard(new ArraySessionStore, new ArrayUserProvider, new FakeHasher));
        $container->instance(UserProviderInterface::class, new ArrayUserProvider);
        // Disks in a directory nobody writes to: listing one that does not
        // exist is empty, and nothing is left to clean up.
        $streams = new Psr17Factory;
        $root = sys_get_temp_dir() . '/hydra-pairing-' . bin2hex(random_bytes(4));
        $disks = new Disks(new LocalStorage($root . '/private', $streams), new LocalPublicStorage($root . '/public', '/storage', $streams));
        $container->instance(Disks::class, $disks);
        // Lazily: the registry is the one this container is being built for.
        $container->singleton(ModuleRegistry::class, fn () => $this->registry);
        $container->singleton(FileReferences::class, fn () => new FileReferences($this->registry, $disks, new SystemClock));

        return $container;
    }

    private function guard(): GuardInterface
    {
        return FakeGuard::signedInAs(new FakeUser(99));
    }
}
