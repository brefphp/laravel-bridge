<?php

declare(strict_types=1);

namespace Bref\LaravelBridge;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Foundation\Bootstrap\SetRequestForConsole;
use Throwable;

/**
 * Boots the Laravel application in PHP-FPM during the cold start, and caches its configuration,
 * routes and events when `BrefSubscriber` asked for it.
 *
 * Runs in PHP-FPM (see `fpm-warmup.php`), before the first invocation: the init phase of a Lambda
 * function runs with a full CPU, the first request does not. Booting the application here
 * compiles the files that every request loads into PHP-FPM's opcache, so the first request
 * does not compile them.
 *
 * @internal
 */
class FpmWarmUp
{
    /**
     * @return array{bool, string[]} whether the configuration could be cached (when asked), and what was done
     */
    public static function run(Application $app): array
    {
        // Like `php artisan`: service providers boot with a request for the URL of the application
        $app->afterBootstrapping(LoadConfiguration::class, static function (Application $app): void {
            (new SetRequestForConsole)->bootstrap($app);
        });

        $app->make(Kernel::class)->bootstrap();

        $configCached = true;
        $messages = [];

        if (CacheFiles::mustCreate($app->getCachedConfigPath())) {
            try {
                CacheFiles::writeConfig($app);
                $messages[] = 'configuration cached';
            } catch (Throwable $e) {
                $configCached = false;
                $messages[] = 'the configuration could not be cached: ' . $e->getMessage();
            }
        }

        if (CacheFiles::mustCreate($app->getCachedRoutesPath())) {
            try {
                CacheFiles::writeRoutes($app);
                $messages[] = 'routes cached';
            } catch (Throwable $e) {
                // The application keeps registering its routes at every request, as without cache
                $messages[] = 'the routes could not be cached: ' . $e->getMessage();
            }
        }

        if (CacheFiles::mustCreate($app->getCachedEventsPath())) {
            try {
                CacheFiles::writeEvents($app);
                $messages[] = 'events cached';
            } catch (Throwable $e) {
                $messages[] = 'the events could not be cached: ' . $e->getMessage();
            }
        }

        return [$configCached, $messages];
    }
}
