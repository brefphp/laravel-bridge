<?php

declare(strict_types=1);

namespace Bref\LaravelBridge\Tests\Http;

use Bref\Context\Context;
use Bref\Event\Http\HttpRequestEvent;
use Bref\LaravelBridge\Http\OctaneHandler;
use Illuminate\Foundation\Application;
use Laravel\Octane\OctaneServiceProvider;
use Laravel\Octane\Worker;
use RuntimeException;
use Symfony\Component\HttpFoundation\Cookie;
use Illuminate\Foundation\Bootstrap\HandleExceptions;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Orchestra\Testbench\TestCase as Testbench;
use PHPUnit\Framework\TestCase;

class OctaneHandlerTest extends TestCase
{
    private int $outputBufferLevel;

    protected function setUp(): void
    {
        parent::setUp();

        $this->outputBufferLevel = ob_get_level();
        // The Testbench skeleton the handler boots has no .env, and Octane warms the encrypter
        $_SERVER['APP_KEY'] = 'base64:' . base64_encode(random_bytes(32));
    }

    protected function tearDown(): void
    {
        unset($_SERVER['APP_KEY']);
        // The application booted by the handler registers its error handlers and output buffers.
        // flushState() exists since Laravel 11; older versions run on PHPUnit versions that do not check the handlers.
        if (method_exists(HandleExceptions::class, 'flushState')) {
            HandleExceptions::flushState($this);
        }
        while (ob_get_level() > $this->outputBufferLevel) {
            ob_end_clean();
        }

        parent::tearDown();
    }

    /**
     * The handler boots a whole Laravel application, whose static state (Artisan bootstrappers, facades) would leak
     * into the next tests.
     *
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testFilesUploadedWithAPreviousRequestAreDeleted(): void
    {
        // Named like Bref names uploads
        $previousUpload = sys_get_temp_dir() . '/bref_upload_' . bin2hex(random_bytes(3));
        touch($previousUpload);

        $handler = new OctaneHandler(Testbench::applicationBasePath());
        $handler->handleRequest(new HttpRequestEvent([
            'version' => '2.0',
            'rawPath' => '/',
            'requestContext' => [
                'http' => ['method' => 'GET', 'path' => '/', 'protocol' => 'HTTP/1.1', 'sourceIp' => '127.0.0.1'],
            ],
        ]), Context::fake());

        $this->assertFileDoesNotExist($previousUpload);
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testStreamedResponsesAreBuffered(): void
    {
        $handler = $this->handlerWithRoutes(function (Application $app) {
            // Laravel echoes each chunk, then calls ob_flush() and flush()
            $app['router']->get('/generator', fn () => response()->stream(function () {
                yield 'Hello';
                yield ' world';
            }, 201, ['X-Custom' => 'value']));
            $app['router']->get('/callback', fn () => response()->stream(function () {
                echo 'Hello';
                flush();
                echo ' world';
            }));
            $app['router']->get('/json', fn () => response()->streamJson(['hello' => 'world']));
            $app['router']->get('/cookie', function () {
                $response = response()->stream(fn () => print('Hello'));
                $response->headers->setCookie(Cookie::create('name', 'value'));

                return $response;
            });
        });

        $response = $handler->handle($this->event('/generator'), Context::fake());
        $this->assertSame(201, $response['statusCode']);
        $this->assertSame('value', $response['headers']['X-Custom']);
        $this->assertSame('Hello world', $response['body']);

        $this->assertSame('Hello world', $handler->handle($this->event('/callback'), Context::fake())['body']);
        $this->assertSame('{"hello":"world"}', $handler->handle($this->event('/json'), Context::fake())['body']);

        $response = $handler->handle($this->event('/cookie'), Context::fake());
        $this->assertSame('Hello', $response['body']);
        $this->assertStringStartsWith('name=value;', $response['cookies'][0]);
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testFilesAreBuffered(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'bref-');
        file_put_contents($file, 'File content');
        $handler = $this->handlerWithRoutes(function (Application $app) use ($file) {
            $app['router']->get('/download', fn () => response()->download($file)->deleteFileAfterSend());
        });

        $response = $handler->handle($this->event('/download'), Context::fake());

        $this->assertSame('File content', $response['body']);
        $this->assertFileDoesNotExist($file);
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testExceptionsInStreamedResponsesGiveTheErrorPage(): void
    {
        $handler = $this->handlerWithRoutes(function (Application $app) {
            $app['router']->get('/stream', fn () => response()->stream(function () {
                echo 'Hello';
                throw new RuntimeException('Failure in the middle');
            }, 200, ['X-Custom' => 'value']));
            $app['router']->get('/plain', fn () => 'Plain');
        });

        $response = $handler->handle($this->event('/stream'), Context::fake());

        $this->assertSame(500, $response['statusCode']);
        $this->assertStringContainsString('Server Error', $response['body']);
        $this->assertStringNotContainsString('Hello', $response['body']);
        $this->assertArrayNotHasKey('X-Custom', $response['headers']);

        // The next request is handled normally
        $this->assertSame('Plain', $handler->handle($this->event('/plain'), Context::fake())['body']);
    }

    private function handlerWithRoutes(callable $routes): OctaneHandler
    {
        $handler = new OctaneHandler(Testbench::applicationBasePath());
        // The application Octane clones for each request
        $client = (fn () => $this->octaneClient)->call($handler);
        $worker = (fn (): Worker => $this->worker)->call($client);
        // A real application registers it (package discovery), the Testbench skeleton does not
        $worker->application()->register(OctaneServiceProvider::class);
        $routes($worker->application());

        return $handler;
    }

    private function event(string $path): array
    {
        return [
            'version' => '2.0',
            'rawPath' => $path,
            'requestContext' => [
                'http' => ['method' => 'GET', 'path' => $path, 'protocol' => 'HTTP/1.1', 'sourceIp' => '127.0.0.1'],
            ],
        ];
    }
}
