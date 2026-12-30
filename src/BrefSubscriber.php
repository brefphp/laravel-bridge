<?php

declare(strict_types=1);

namespace Bref\LaravelBridge;

use Bref\Listener\BrefEventSubscriber;

/**
 * @internal
 */
class BrefSubscriber extends BrefEventSubscriber
{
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
        $shouldCache = env('BREF_LARAVEL_CACHE_CONFIG', env('APP_ENV') !== 'local');

        if (! $shouldCache) {
            return;
        }

        $defaultConfigCachePath = $laravelRoot . '/bootstrap/cache/config.php';

        if (file_exists($defaultConfigCachePath)) {
            return;
        }

        // Move the location of the config cache to `/tmp` (because it is writable)
        $newConfigCachePath = StorageDirectories::Path . '/bootstrap/cache/config.php';

        // Automatically caches the configuration if it does not exist (only once)
        if (! file_exists($newConfigCachePath)) {
            $_SERVER['APP_CONFIG_CACHE'] = $_ENV['APP_CONFIG_CACHE'] = $newConfigCachePath;
            putenv("APP_CONFIG_CACHE={$newConfigCachePath}");

            $outputDestination = '> /dev/null';
            if (!getenv('BREF_LARAVEL_OMIT_INITLOG')) {
                fwrite(STDERR, "Running 'php artisan config:cache' to cache the Laravel configuration\n");
                // 1>&2 redirects the output to STDERR to avoid messing up HTTP responses with FPM
                $outputDestination = '1>&2';
            }

            // Part of the cold start, not a command of the application: APM extensions must not report it
            passthru("php -d tideways.auto_start=0 $laravelRoot/artisan config:cache {$outputDestination}");
        }
    }
}
