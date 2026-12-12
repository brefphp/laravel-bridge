<?php

declare(strict_types=1);

namespace Bref\LaravelBridge\Tests;

use Bref\LaravelBridge\FpmWarmUp;
use Bref\LaravelBridge\StorageDirectories;
use Illuminate\Support\Facades\Route;

class FpmWarmUpTest extends TestCase
{
    private const VARIABLES = [
        'APP_CONFIG_CACHE' => 'config.php',
        'APP_ROUTES_CACHE' => 'routes-v7.php',
        'APP_EVENTS_CACHE' => 'events.php',
    ];

    protected function tearDown(): void
    {
        foreach (self::VARIABLES as $variable => $file) {
            unset($_SERVER[$variable], $_ENV[$variable]);
            putenv($variable);
            @unlink(StorageDirectories::Path . '/bootstrap/cache/' . $file);
        }

        parent::tearDown();
    }

    public function testItCachesTheConfigurationRoutesAndEventsInBrefStorage(): void
    {
        $this->useStorageCaches();
        config()->set('app.name', 'Warm');
        Route::get('/hello', fn () => 'Hello')->name('hello');

        [$configCached, $messages] = FpmWarmUp::run($this->app);

        $this->assertTrue($configCached);
        $this->assertSame(['configuration cached', 'routes cached', 'events cached'], $messages);
        $config = require $this->cachePath('config.php');
        $this->assertSame('Warm', $config['app']['name']);
        $this->assertStringContainsString("'/hello'", file_get_contents($this->cachePath('routes-v7.php')));
        $this->assertIsArray(require $this->cachePath('events.php'));
        $this->assertLessThan(time() - 5, filemtime($this->cachePath('config.php')), 'opcache must be able to cache it right away');
    }

    public function testItDoesNotTouchCachesOutsideBrefStorage(): void
    {
        [$configCached, $messages] = FpmWarmUp::run($this->app);

        $this->assertTrue($configCached);
        $this->assertSame([], $messages);
    }

    public function testRoutesThatCannotBeCachedDoNotPreventCachingTheConfiguration(): void
    {
        $this->useStorageCaches();
        Route::get('/a', fn () => 'a')->name('same');
        Route::get('/b', fn () => 'b')->name('same');

        [$configCached, $messages] = FpmWarmUp::run($this->app);

        $this->assertTrue($configCached);
        $this->assertSame('configuration cached', $messages[0]);
        $this->assertStringStartsWith('the routes could not be cached: ', $messages[1]);
        $this->assertFileDoesNotExist($this->cachePath('routes-v7.php'));
    }

    public function testAConfigurationThatCannotBeCachedIsReported(): void
    {
        $this->useStorageCaches();
        config()->set('app.not_serializable', fn () => null);

        [$configCached, $messages] = FpmWarmUp::run($this->app);

        $this->assertFalse($configCached);
        $this->assertStringStartsWith('the configuration could not be cached: ', $messages[0]);
        $this->assertFileDoesNotExist($this->cachePath('config.php'));
    }

    private function useStorageCaches(): void
    {
        StorageDirectories::create();
        foreach (self::VARIABLES as $variable => $file) {
            $path = $this->cachePath($file);
            $_SERVER[$variable] = $_ENV[$variable] = $path;
            putenv("$variable=$path");
        }
    }

    private function cachePath(string $file): string
    {
        return StorageDirectories::Path . '/bootstrap/cache/' . $file;
    }
}
