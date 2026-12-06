<?php

declare(strict_types=1);

/**
 * Boots the Laravel application inside PHP-FPM during the cold start, see `Bref\LaravelBridge\FpmWarmUp`.
 *
 * Executed by PHP-FPM during the cold start, see `Bref\LaravelBridge\BrefSubscriber::warmUpFpm()`.
 * The parameters come from that FastCGI request, they are not HTTP input: Bref's PHP-FPM only
 * listens on a local Unix socket.
 */

if (PHP_SAPI !== 'fpm-fcgi' || ! isset($_SERVER['BREF_LARAVEL_ROOT'], $_SERVER['BREF_LARAVEL_AUTOLOADER'])) {
    http_response_code(404);
    return;
}

require $_SERVER['BREF_LARAVEL_AUTOLOADER'];

$app = require $_SERVER['BREF_LARAVEL_ROOT'] . '/bootstrap/app.php';

[$configCached, $messages] = Bref\LaravelBridge\FpmWarmUp::run($app);

header('X-Bref-Config-Cached: ' . ($configCached ? '1' : '0'));
echo 'Laravel booted in PHP-FPM' . ($messages ? ': ' . implode(', ', $messages) : '') . "\n";
