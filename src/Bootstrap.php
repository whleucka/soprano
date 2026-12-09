<?php

declare(strict_types=1);

namespace App;

use App\Config\RouteConfig;
use App\Providers\AppServiceProvider;
use Hydra\Admin\AdminServiceProvider;
use Hydra\Auth\AuthenticateMiddleware;
use Hydra\Broadcast\BroadcastServiceProvider;
use Hydra\Cache\CacheServiceProvider;
use Hydra\CommonMark\CommonMarkServiceProvider;
use Hydra\Core\Application;
use Hydra\Core\Environment;
use Hydra\Core\Security\SignerServiceProvider;
use Hydra\Filesystem\FilesystemServiceProvider;
use Hydra\Image\ImageServiceProvider;
use Hydra\Kernel\HttpServiceProvider;
use Hydra\Kernel\Kernel;
use Hydra\Mail\MailServiceProvider;
use Hydra\Nyholm\NyholmServiceProvider;
use Hydra\PhpDi\Container;
use Hydra\Scheduler\SchedulerServiceProvider;
use Hydra\Throttle\ThrottleServiceProvider;

/**
 * Configures application DI container and environment
 * Returns a Kernel application
 */
final class Bootstrap
{
    public static function application(string $basePath): Application
    {
        $container = Container::create();
        $environment = new Environment($basePath);
        $routeCacheEnabled = RouteConfig::fromEnvironment($environment)->cache;
        return Kernel::application($container, $environment)
            ->register(new NyholmServiceProvider)
            ->register(new SignerServiceProvider)
            ->register(new CacheServiceProvider)
            ->register(new MailServiceProvider)
            ->register(new BroadcastServiceProvider)
            // After the cache: the limiter counts into that store.
            ->register(new ThrottleServiceProvider)
            ->register(new HttpServiceProvider(
                controllers: AppServiceProvider::CONTROLLERS,
                middleware: AppServiceProvider::MIDDLEWARE,
                routeCacheEnabled: $routeCacheEnabled,
                routeCachePath: $basePath . '/bootstrap/cache/routes.php',
            ))
            ->register(new SchedulerServiceProvider(lockPath: $basePath . '/bootstrap/cache/scheduler'))
            ->register(new FilesystemServiceProvider(
                storagePath: $basePath . '/storage',
                publicPath: $basePath . '/public',
            ))
            ->register(new CommonMarkServiceProvider)
            ->register(new ImageServiceProvider(AppServiceProvider::images()))
            ->register(new AppServiceProvider)
            ->register(new AdminServiceProvider(
                modules: AppServiceProvider::MODULES,
                prefix: '/admin',
                middleware: [AuthenticateMiddleware::class],
            ));
    }
}
