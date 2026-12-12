<?php

declare(strict_types=1);

namespace Bref\LaravelBridge;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Foundation\Support\Providers\EventServiceProvider;
use RuntimeException;
use Throwable;

/**
 * Writes Laravel's configuration, routes and events caches from a booted application, like
 * `php artisan config:cache`, `route:cache` and `event:cache` do from a fresh one.
 *
 * Used during the cold start, when the application was deployed without these caches.
 *
 * @internal
 */
class CacheFiles
{
    /**
     * Caches are written at cold start only in Bref's storage directory, where `BrefSubscriber`
     * points Laravel when the application was deployed without them.
     */
    public static function mustCreate(string $path): bool
    {
        return str_starts_with($path, StorageDirectories::Path . '/') && ! file_exists($path);
    }

    public static function writeConfig(Application $app): void
    {
        self::write($app->getCachedConfigPath(), '<?php return ' . var_export($app['config']->all(), true) . ';' . PHP_EOL);
    }

    public static function writeRoutes(Application $app): void
    {
        $routes = $app['router']->getRoutes();
        if (count($routes) === 0) {
            throw new RuntimeException('the application has no routes');
        }
        $routes->refreshNameLookups();
        $routes->refreshActionLookups();
        foreach ($routes as $route) {
            $route->prepareForSerialization();
        }

        self::write($app->getCachedRoutesPath(), "<?php\n\napp('router')->setCompiledRoutes(\n    " . var_export($routes->compile(), true) . "\n);\n");
    }

    public static function writeEvents(Application $app): void
    {
        $events = [];
        foreach ($app->getProviders(EventServiceProvider::class) as $provider) {
            $providerEvents = array_merge_recursive($provider->shouldDiscoverEvents() ? $provider->discoverEvents() : [], $provider->listens());
            $events[get_class($provider)] = $providerEvents;
        }

        self::write($app->getCachedEventsPath(), '<?php return ' . var_export($events, true) . ';');
    }

    /**
     * Writes the file atomically, checks that it loads, and compiles it into opcache.
     */
    private static function write(string $path, string $content): void
    {
        $temporaryPath = $path . '.' . getmypid() . '.tmp';
        file_put_contents($temporaryPath, $content);
        try {
            require $temporaryPath;
        } catch (Throwable $e) {
            unlink($temporaryPath);
            throw $e;
        }

        // opcache does not cache files modified less than `opcache.file_update_protection`
        // (2 seconds) ago: the first requests would compile this file again and again
        touch($temporaryPath, time() - 10);
        rename($temporaryPath, $path);
        if (function_exists('opcache_compile_file')) {
            @opcache_compile_file($path);
        }
    }
}
