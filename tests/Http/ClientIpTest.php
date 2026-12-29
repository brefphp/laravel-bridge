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

/**
 * The headers of these tests were recorded on AWS, with a client that sends `X-Forwarded-For: 1.2.3.4`.
 */
class ClientIpTest extends TestCase
{
    private const CLIENT = '203.0.113.10';
    private const CLIENT_IPV6 = '2001:db8:1:2:3:4:5:6';
    private const CLOUDFRONT = '18.68.32.111';
    private const EDGE = '3.172.97.67';
    private const VIA = '1.1 9b182b915a79bd3b98c9603148227f9e.cloudfront.net (CloudFront)';

    private const API_GATEWAY = 'abc123.execute-api.eu-west-1.amazonaws.com';
    private const FUNCTION_URL = 'abc123.lambda-url.eu-west-1.on.aws';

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

    public function testHttpApi(): void
    {
        foreach ([self::API_GATEWAY, 'app.example.com'] as $host) {
            $this->assertSame(self::CLIENT, $this->ip($host, self::CLIENT, '1.2.3.4, ' . self::CLIENT));
        }
    }

    public function testApiGatewayBehindCloudFront(): void
    {
        foreach ([self::CLIENT, self::CLIENT_IPV6] as $client) {
            $forwardedFor = "1.2.3.4, $client, " . self::CLOUDFRONT;

            // The second one is a client that also forges the Via header
            foreach ([self::VIA, '1.1 a (CloudFront), ' . self::VIA] as $via) {
                $this->assertSame($client, $this->ip(self::API_GATEWAY, $client, $forwardedFor, $via, "$client:52827"));
                $this->assertSame($client, $this->restIp($client, $forwardedFor, $via, "$client:52827"));
            }
        }
    }

    public function testClientsCannotPretendToBeCloudFrontOnAnHttpApi(): void
    {
        $this->assertSame(self::CLIENT, $this->ip(self::API_GATEWAY, self::CLIENT, '1.2.3.4, ' . self::CLIENT, self::VIA . ', ' . self::VIA, '1.2.3.4:52827'));
    }

    public function testRestApi(): void
    {
        $this->assertSame(self::CLIENT, $this->restIp(self::CLIENT, '1.2.3.4, ' . self::CLIENT));
        // The client forges everything that CloudFront and an edge-optimized API would add
        $this->assertSame(self::CLIENT, $this->restIp(self::CLIENT, '1.2.3.4, ' . self::CLIENT . ', ' . self::CLIENT, self::VIA . ', ' . self::VIA));
    }

    public function testEdgeOptimizedRestApi(): void
    {
        $this->assertSame(self::CLIENT, $this->restIp(self::CLIENT, '1.2.3.4, ' . self::CLIENT . ', ' . self::EDGE, self::VIA));
    }

    public function testEdgeOptimizedRestApiBehindCloudFront(): void
    {
        $forwardedFor = '1.2.3.4, ' . self::CLIENT . ', ' . self::CLOUDFRONT . ', ' . self::EDGE;

        $this->assertSame(self::CLIENT, $this->restIp(self::CLOUDFRONT, $forwardedFor, self::VIA . ', ' . self::VIA));
        // The client also forges the Via header
        $this->assertSame(self::CLIENT, $this->restIp(self::CLOUDFRONT, $forwardedFor, '1.1 a (CloudFront), ' . self::VIA . ', ' . self::VIA));
    }

    public function testFunctionUrl(): void
    {
        $this->assertSame(self::CLIENT, $this->ip(self::FUNCTION_URL, self::CLIENT, '1.2.3.4'));
    }

    public function testFunctionUrlBehindCloudFront(): void
    {
        foreach ([self::CLIENT, self::CLIENT_IPV6] as $client) {
            $this->assertSame($client, $this->ip(self::FUNCTION_URL, self::CLOUDFRONT, '1.2.3.4', self::VIA, "$client:52827"));
        }

        // A distribution that doesn't forward CloudFront-Viewer-Address: better than the IP of CloudFront for everyone
        $this->assertSame(self::CLIENT, $this->ip(self::FUNCTION_URL, self::CLOUDFRONT, self::CLIENT, self::VIA));
    }

    public function testClientsCannotPretendToBeCloudFrontOnACustomDomain(): void
    {
        $this->assertSame(self::CLIENT, $this->ip('app.example.com', self::CLIENT, '1.2.3.4, ' . self::CLIENT, self::VIA . ', ' . self::VIA, '1.2.3.4:52827'));
    }

    public function testFunctionRuntime(): void
    {
        $response = (new HttpHandler($this->app->make(Kernel::class)))->handleRequest(new HttpRequestEvent([
            'version' => '2.0',
            'rawPath' => '/ip',
            'headers' => ['host' => self::FUNCTION_URL, 'x-forwarded-for' => '1.2.3.4'],
            'requestContext' => [
                'http' => ['method' => 'GET', 'path' => '/ip', 'protocol' => 'HTTP/1.1', 'sourceIp' => self::CLIENT],
            ],
        ]), Context::fake());

        $this->assertSame(self::CLIENT, $response->toApiGatewayFormatV2()['body']);
    }

    public function testTheHeaderIsKeptWithoutASourceIp(): void
    {
        $this->assertSame(self::CLIENT, $this->send('app.example.com', ['elb' => []], self::CLIENT));
    }

    public function testApplicationsCanConfigureTheirTrustedProxies(): void
    {
        // Cloudflare in front of a custom domain on API Gateway, with PHP-FPM
        config()->set('trustedproxy.proxies', ['127.0.0.1', '173.245.48.0/20']);

        $this->assertSame(self::CLIENT, $this->ip('app.example.com', '173.245.48.1', '1.2.3.4, ' . self::CLIENT . ', 173.245.48.1'));
    }

    private function ip(string $host, string $sourceIp, string $forwardedFor, ?string $via = null, ?string $viewerAddress = null): string
    {
        return $this->send($host, ['http' => ['sourceIp' => $sourceIp]], $forwardedFor, $via, $viewerAddress);
    }

    private function restIp(string $sourceIp, string $forwardedFor, ?string $via = null, ?string $viewerAddress = null): string
    {
        return $this->send(self::API_GATEWAY, ['identity' => ['sourceIp' => $sourceIp]], $forwardedFor, $via, $viewerAddress);
    }

    private function send(string $host, array $requestContext, string $forwardedFor, ?string $via = null, ?string $viewerAddress = null): string
    {
        $request = Request::create("https://$host/ip", 'GET', [], [], [], array_filter([
            // Under PHP-FPM, Bref sets REMOTE_ADDR to 127.0.0.1
            'REMOTE_ADDR' => '127.0.0.1',
            'LAMBDA_REQUEST_CONTEXT' => json_encode($requestContext),
            'HTTP_X_FORWARDED_FOR' => $forwardedFor,
            'HTTP_VIA' => $via,
            'HTTP_CLOUDFRONT_VIEWER_ADDRESS' => $viewerAddress,
        ]));

        return $this->app->make(Kernel::class)->handle($request)->getContent();
    }
}
