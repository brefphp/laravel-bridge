<?php

declare(strict_types=1);

namespace Bref\LaravelBridge\Tests\Http;

use Bref\Context\Context;
use Bref\Event\Http\HttpRequestEvent;
use Bref\LaravelBridge\Http\HttpHandler;
use Bref\LaravelBridge\Tests\TestCase;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

class ClientIpTest extends TestCase
{
    protected function setUp(): void
    {
        $_SERVER['LAMBDA_TASK_ROOT'] = __DIR__;

        parent::setUp();

        // Laravel 10 applications add it in their own HTTP kernel
        $kernel = $this->app->make(Kernel::class);
        if (! $kernel->hasMiddleware(TrustProxies::class)) {
            $kernel->prependMiddleware(TrustProxies::class);
        }

        Route::get('/ip', fn (Request $request) => $request->ip());
    }

    protected function tearDown(): void
    {
        unset($_SERVER['LAMBDA_TASK_ROOT']);

        if (method_exists(TrustProxies::class, 'flushState')) {
            TrustProxies::flushState();
        }

        parent::tearDown();
    }

    public function testClientsCannotChooseTheirIp(): void
    {
        $this->assertSame('203.0.113.10', $this->ip('203.0.113.10', '1.2.3.4, 203.0.113.10, 18.68.32.111'));
    }

    public function testClientsCannotChooseTheirIpInTheFunctionRuntime(): void
    {
        $response = (new HttpHandler($this->app->make(Kernel::class)))->handleRequest(new HttpRequestEvent([
            'version' => '2.0',
            'rawPath' => '/ip',
            'headers' => ['host' => 'app.example.com', 'x-forwarded-for' => '1.2.3.4, 203.0.113.10'],
            'requestContext' => [
                'http' => ['method' => 'GET', 'path' => '/ip', 'protocol' => 'HTTP/1.1', 'sourceIp' => '203.0.113.10'],
            ],
        ]), Context::fake());

        $this->assertSame('203.0.113.10', $response->toApiGatewayFormatV2()['body']);
    }

    public function testTheHeaderIsUsedWhenBrefDoesNotKnowTheClientIp(): void
    {
        $this->assertSame('203.0.113.10', $this->ip(null, '203.0.113.10'));
    }

    public function testApplicationsCanConfigureTheirTrustedProxies(): void
    {
        // Cloudflare in front of a custom domain on API Gateway, with PHP-FPM
        config()->set('trustedproxy.proxies', ['127.0.0.1', '173.245.48.0/20']);

        $this->assertSame('203.0.113.10', $this->ip('173.245.48.1', '1.2.3.4, 203.0.113.10, 173.245.48.1'));
    }

    private function ip(?string $brefClientIp, string $forwardedFor): string
    {
        $request = Request::create('https://app.example.com/ip', 'GET', [], [], [], array_filter([
            // Under PHP-FPM, Bref sets REMOTE_ADDR to 127.0.0.1
            'REMOTE_ADDR' => '127.0.0.1',
            'BREF_CLIENT_IP' => $brefClientIp,
            'HTTP_X_FORWARDED_FOR' => $forwardedFor,
        ]));

        return $this->app->make(Kernel::class)->handle($request)->getContent();
    }
}
