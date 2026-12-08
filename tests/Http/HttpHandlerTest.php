<?php

declare(strict_types=1);

namespace Bref\LaravelBridge\Tests\Http;

use Bref\Context\Context;
use Bref\Event\Http\HttpRequestEvent;
use Bref\Event\Http\HttpResponse;
use Bref\LaravelBridge\Http\HttpHandler;
use Bref\LaravelBridge\Tests\TestCase;
use Illuminate\Contracts\Http\Kernel;
use RuntimeException;

class HttpHandlerTest extends TestCase
{
    public function testFilesUploadedWithAPreviousRequestAreDeleted(): void
    {
        // Named like Bref names uploads
        $previousUpload = sys_get_temp_dir() . '/bref_upload_' . bin2hex(random_bytes(3));
        touch($previousUpload);

        $handler = new HttpHandler($this->app->make(Kernel::class));
        $handler->handleRequest(new HttpRequestEvent([
            'version' => '2.0',
            'rawPath' => '/',
            'requestContext' => [
                'http' => ['method' => 'GET', 'path' => '/', 'protocol' => 'HTTP/1.1', 'sourceIp' => '127.0.0.1'],
            ],
        ]), Context::fake());

        $this->assertFileDoesNotExist($previousUpload);
    }

    public function testStreamedResponsesAreBuffered(): void
    {
        $this->app['router']->get('/stream', fn () => response()->stream(function () {
            yield 'Hello';
            yield ' world';
        }, 201));

        $response = $this->handle('/stream');

        $this->assertSame(201, $response->toApiGatewayFormatV2()['statusCode']);
        $this->assertSame('Hello world', $response->toApiGatewayFormatV2()['body']);
    }

    public function testFilesAreBuffered(): void
    {
        $this->app['router']->get('/file', fn () => response()->file(__FILE__));

        $this->assertSame(file_get_contents(__FILE__), $this->handle('/file')->toApiGatewayFormatV2()['body']);
    }

    public function testExceptionsInStreamedResponsesGiveTheErrorPage(): void
    {
        $this->app['router']->get('/stream', fn () => response()->stream(function () {
            echo 'Hello';
            throw new RuntimeException('Failure in the middle');
        }));

        $response = $this->handle('/stream')->toApiGatewayFormatV2();

        $this->assertSame(500, $response['statusCode']);
        $this->assertStringNotContainsString('Hello', $response['body']);
    }

    private function handle(string $path): HttpResponse
    {
        $handler = new HttpHandler($this->app->make(Kernel::class));

        return $handler->handleRequest(new HttpRequestEvent([
            'version' => '2.0',
            'rawPath' => $path,
            'requestContext' => [
                'http' => ['method' => 'GET', 'path' => $path, 'protocol' => 'HTTP/1.1', 'sourceIp' => '127.0.0.1'],
            ],
        ]), Context::fake());
    }
}
