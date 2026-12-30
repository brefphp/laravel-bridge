<?php

declare(strict_types=1);

namespace Bref\LaravelBridge\Tests\Http;

use Bref\Context\Context;
use Bref\Event\Http\HttpRequestEvent;
use Bref\LaravelBridge\BrefServiceProvider;
use Bref\LaravelBridge\Http\Middleware\IgnoreForwardedHostOnCustomDomains;
use Bref\LaravelBridge\Http\Middleware\UseVerifiedClientIp;
use Bref\LaravelBridge\Http\SymfonyRequestBridge;
use Bref\LaravelBridge\Tests\TestCase;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

class ForwardedHostTest extends TestCase
{
    protected function setUp(): void
    {
        $_SERVER['LAMBDA_TASK_ROOT'] = __DIR__;

        parent::setUp();

        Route::get('/url', fn () => url('/path'));
    }

    protected function tearDown(): void
    {
        unset($_SERVER['LAMBDA_TASK_ROOT']);

        TrustProxies::flushState();

        parent::tearDown();
    }

    public function testTheHeadersAreIgnoredOnACustomDomain(): void
    {
        foreach (['app.example.com', 'amazonaws.com.example.com', 'fakeamazonaws.com', 'example.on.aws.example.com'] as $host) {
            $this->assertSame("https://$host/path", $this->url($host));
        }
    }

    public function testTheHeadersAreIgnoredOnACustomDomainInTheFunctionRuntime(): void
    {
        // Like the Octane handler converts the event
        $request = SymfonyRequestBridge::convertRequest(new HttpRequestEvent([
            'version' => '2.0',
            'rawPath' => '/url',
            'headers' => [
                'host' => 'app.example.com',
                'x-forwarded-proto' => 'https',
                'x-forwarded-port' => '443',
                'x-forwarded-host' => 'attacker.example',
                'x-forwarded-prefix' => '/attacker',
            ],
            'requestContext' => [
                'http' => ['method' => 'GET', 'path' => '/url', 'protocol' => 'HTTP/1.1', 'sourceIp' => '203.0.113.10'],
            ],
        ]), Context::fake());

        $response = $this->app->make(Kernel::class)->handle(Request::createFromBase($request));
        $this->assertSame('https://app.example.com/path', $response->getContent());
    }

    public function testTheProtocolIsStillTrustedOnACustomDomain(): void
    {
        $this->assertSame('https://app.example.com/path', $this->url('app.example.com', 'http', ['HTTP_X_FORWARDED_PROTO' => 'https']));
    }

    public function testTheForwardedHeaderIsIgnoredOnACustomDomain(): void
    {
        TrustProxies::withHeaders(Request::HEADER_FORWARDED);

        $this->assertSame('https://app.example.com/path', $this->url('app.example.com', 'https', ['HTTP_FORWARDED' => 'host=attacker.example;proto=https']));
    }

    public function testTheHeadersAreUsedOnAnAwsDomain(): void
    {
        foreach (['abc123.execute-api.eu-west-1.amazonaws.com', 'abc123.lambda-url.eu-west-1.on.aws', 'abc123.lambda-url.eu-west-1.on.aws:8443'] as $host) {
            $this->assertSame('https://cdn.example.org/prefix/path', $this->url($host));
        }
    }

    public function testTheMiddlewareRunsRightAfterTrustProxies(): void
    {
        $kernel = $this->app->make(Kernel::class);

        $middleware = $kernel->getGlobalMiddleware();
        $position = array_search(TrustProxies::class, $middleware, true);

        $this->assertSame([IgnoreForwardedHostOnCustomDomains::class, UseVerifiedClientIp::class], array_slice($middleware, $position + 1, 2));
    }

    public function testTheTrustedProxiesOfTheConfigurationAreKept(): void
    {
        config()->set('trustedproxy.proxies', '*');
        (new BrefServiceProvider($this->app))->register();

        $this->assertSame('*', config('trustedproxy.proxies'));
        $this->assertSame('https://cdn.example.org/prefix/path', $this->url('app.example.com'));
    }

    public function testTheHeadersAreUsedWhenTheMiddlewareTrustsProxies(): void
    {
        $this->app->bind(TrustProxies::class, fn () => new class extends TrustProxies {
            protected $proxies = '*';
        });

        $this->assertSame('https://cdn.example.org/prefix/path', $this->url('app.example.com'));
    }

    public function testTheHeadersAreUsedWhenTheApplicationTrustsProxies(): void
    {
        TrustProxies::at('*');

        $this->assertSame('https://cdn.example.org/prefix/path', $this->url('app.example.com'));
    }

    public function testChoosingTheTrustedHeadersAloneDoesNotTrustTheHost(): void
    {
        TrustProxies::withHeaders(Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_HOST | Request::HEADER_X_FORWARDED_PROTO | Request::HEADER_X_FORWARDED_PREFIX);

        $this->assertSame('https://app.example.com/path', $this->url('app.example.com'));
    }

    private function url(string $host, string $scheme = 'https', array $server = []): string
    {
        // Under PHP-FPM, Bref sets REMOTE_ADDR to 127.0.0.1
        $request = Request::create("$scheme://$host/url", 'GET', [], [], [], $server + [
            'REMOTE_ADDR' => '127.0.0.1',
            'HTTP_X_FORWARDED_HOST' => 'cdn.example.org',
            'HTTP_X_FORWARDED_PREFIX' => '/prefix',
        ]);

        return $this->app->make(Kernel::class)->handle($request)->getContent();
    }
}
