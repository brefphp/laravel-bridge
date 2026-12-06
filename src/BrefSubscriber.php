<?php

declare(strict_types=1);

namespace Bref\LaravelBridge;

use Bref\Listener\BrefEventSubscriber;
use Composer\Autoload\ClassLoader;
use hollodotme\FastCGI\Client;
use hollodotme\FastCGI\Requests\GetRequest;
use hollodotme\FastCGI\SocketConnections\UnixDomainSocket;
use Illuminate\Container\Container;
use Illuminate\Contracts\Foundation\Application;
use ReflectionClass;
use Throwable;

/**
 * @internal
 */
class BrefSubscriber extends BrefEventSubscriber
{
    /**
     * Socket of the PHP-FPM process started by Bref's FPM runtime (`Bref\FpmRuntime\FpmHandler`).
     */
    private const FPM_SOCKET = '/tmp/.bref/php-fpm.sock';

    /**
     * The root of the Laravel application to boot in PHP-FPM once PHP-FPM has started.
     */
    private ?string $warmUpPendingFor = null;

    private bool $configCachePending = false;

    /**
     * The root of the Laravel application whose configuration to cache once the handler booted it.
     */
    private ?string $configCacheFromHandlerPendingFor = null;

    public function beforeStartup(): void
    {
        $laravelRoot = LaravelPathFinder::root();

        StorageDirectories::create();

        MaintenanceMode::setUp();

        // Move the location of the PsySH config cache to `/tmp` (because it is writable)
        $xdgHome = StorageDirectories::Path . '/psysh';
        $_SERVER['XDG_CONFIG_HOME'] = $_ENV['XDG_CONFIG_HOME'] = $xdgHome;
        putenv("XDG_CONFIG_HOME=$xdgHome");

        // @phpstan-ignore-next-line
        $shouldCache = (bool) env('BREF_LARAVEL_CACHE_CONFIG', env('APP_ENV') !== 'local');

        // Automatically caches the configuration if it was not cached when deploying (only once)
        $cacheConfig = $shouldCache && self::useCacheInStorage('APP_CONFIG_CACHE', $laravelRoot . '/bootstrap/cache/config.php');

        if (self::isFpmRuntime()) {
            // With PHP-FPM, the routes and events are cached at cold start too (by PHP-FPM, see afterStartup()):
            // without a cache, Laravel registers them at every request
            // @phpstan-ignore-next-line
            if ((bool) env('BREF_LARAVEL_CACHE_ROUTES', $shouldCache)) {
                self::useCacheInStorage('APP_ROUTES_CACHE', $laravelRoot . '/bootstrap/cache/routes-v7.php');
            }
            if ($shouldCache) {
                self::useCacheInStorage('APP_EVENTS_CACHE', $laravelRoot . '/bootstrap/cache/events.php');
            }

            // PHP-FPM boots the application once it has started, still during the cold start
            $this->warmUpPendingFor = $laravelRoot;
            $this->configCachePending = $cacheConfig;
            return;
        }

        if ($cacheConfig && self::isFunctionRuntime()) {
            // The handler (Octane, queues...) boots the application in this process: its
            // configuration is cached from it, see afterStartup()
            $this->configCacheFromHandlerPendingFor = $laravelRoot;
            return;
        }

        if ($cacheConfig) {
            self::cacheConfigWithCli($laravelRoot);
        }
    }

    public function afterStartup(): void
    {
        if ($this->configCacheFromHandlerPendingFor !== null) {
            $laravelRoot = $this->configCacheFromHandlerPendingFor;
            $this->configCacheFromHandlerPendingFor = null;
            if (! self::cacheConfigFromHandler()) {
                self::cacheConfigWithCli($laravelRoot);
            }
        }

        if ($this->warmUpPendingFor === null) {
            return;
        }
        $laravelRoot = $this->warmUpPendingFor;
        $this->warmUpPendingFor = null;

        $configCached = self::warmUpFpm($laravelRoot);

        if ($this->configCachePending && ! $configCached) {
            self::cacheConfigWithCli($laravelRoot);
        }
    }

    private static function isFpmRuntime(): bool
    {
        $runtime = $_SERVER['BREF_RUNTIME'] ?? getenv('BREF_RUNTIME');

        return in_array($runtime, ['fpm', 'Bref\FpmRuntime\Main'], true);
    }

    private static function isFunctionRuntime(): bool
    {
        $runtime = $_SERVER['BREF_RUNTIME'] ?? getenv('BREF_RUNTIME');

        return in_array($runtime, ['function', 'Bref\\FunctionRuntime\\Main'], true);
    }

    /**
     * Caches the configuration of the application that the handler booted.
     *
     * With the function runtime, the handler (`OctaneHandler`, `QueueHandler`, or any handler
     * from Laravel's container) boots the application in the Bref process during the cold start.
     * Caching its configuration avoids booting Laravel a second time with `artisan config:cache`.
     * The cache serves the next PHP processes of this environment (`BREF_LOOP_MAX`).
     *
     * @return bool false if the handler did not boot Laravel, or if the configuration could not be cached
     */
    private static function cacheConfigFromHandler(): bool
    {
        $app = Container::getInstance();
        if (! $app instanceof Application || ! $app->hasBeenBootstrapped()) {
            return false;
        }
        if (! CacheFiles::mustCreate($app->getCachedConfigPath())) {
            return true;
        }

        try {
            CacheFiles::writeConfig($app);
        } catch (Throwable $e) {
            fwrite(STDERR, 'Could not cache the Laravel configuration of the handler: ' . $e->getMessage() . "\n");
            return false;
        }

        if (!getenv('BREF_LARAVEL_OMIT_INITLOG')) {
            fwrite(STDERR, "Laravel configuration cached\n");
        }

        return true;
    }

    /**
     * Points Laravel to a cache file in `/tmp` (because it is writable), unless the application
     * was deployed with that cache.
     *
     * Set before PHP-FPM starts, so that PHP-FPM inherits it.
     *
     * @return bool whether the cache must be created
     */
    private static function useCacheInStorage(string $variable, string $deployedCachePath): bool
    {
        if (file_exists($deployedCachePath)) {
            return false;
        }

        $path = StorageDirectories::Path . '/bootstrap/cache/' . basename($deployedCachePath);
        $_SERVER[$variable] = $_ENV[$variable] = $path;
        putenv("$variable=$path");

        return ! file_exists($path);
    }

    private static function cacheConfigWithCli(string $laravelRoot): void
    {
        $outputDestination = '> /dev/null';
        if (!getenv('BREF_LARAVEL_OMIT_INITLOG')) {
            fwrite(STDERR, "Running 'php artisan config:cache' to cache the Laravel configuration\n");
            // 1>&2 redirects the output to STDERR to avoid messing up HTTP responses with FPM
            $outputDestination = '1>&2';
        }

        passthru("php $laravelRoot/artisan config:cache {$outputDestination}");
    }

    /**
     * Boots the Laravel application in PHP-FPM, and caches its configuration, routes and events
     * if needed (see `FpmWarmUp`).
     *
     * The init phase of a Lambda function runs with a full CPU, the first invocation does not:
     * compiling the framework into PHP-FPM's opcache now makes the first request much faster.
     * It must be PHP-FPM: since PHP 8.4.28 and 8.5.13, PHP-FPM does not reuse the opcache file
     * cache of the `php` CLI (their system ID differs).
     *
     * @return bool whether the configuration was cached, if it had to be
     */
    private static function warmUpFpm(string $laravelRoot): bool
    {
        try {
            $request = new GetRequest(__DIR__ . '/fpm-warmup.php');
            $request->setCustomVar('BREF_LARAVEL_ROOT', $laravelRoot);
            $request->setCustomVar('BREF_LARAVEL_AUTOLOADER', dirname((new ReflectionClass(ClassLoader::class))->getFileName(), 2) . '/autoload.php');

            $response = (new Client)->sendRequest(new UnixDomainSocket(self::FPM_SOCKET, 1000, 30000), $request);
        } catch (Throwable $e) {
            fwrite(STDERR, 'Could not boot Laravel in PHP-FPM during the cold start: ' . get_class($e) . ' ' . $e->getMessage() . "\n");
            return false;
        }

        if ($response->getStatusCode() !== 200 || $response->getHeaderLine('X-Bref-Config-Cached') === '') {
            fwrite(STDERR, "Could not boot Laravel in PHP-FPM during the cold start (status {$response->getStatusCode()})\n" . $response->getBody() . "\n");
            return false;
        }

        if (!getenv('BREF_LARAVEL_OMIT_INITLOG')) {
            fwrite(STDERR, $response->getBody());
        }

        return $response->getHeaderLine('X-Bref-Config-Cached') === '1';
    }
}
