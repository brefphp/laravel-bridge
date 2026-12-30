<?php

namespace Bref\LaravelBridge;

use Bref\LaravelBridge\Console\Commands\BrefTinkerCommand;
use Bref\LaravelBridge\Console\Commands\QueueFailedJobsCountCommand;
use Bref\LaravelBridge\Console\Commands\QueueFailedJobsListCommand;
use Bref\LaravelBridge\Console\Commands\QueueFailedJobsShowCommand;
use Bref\LaravelBridge\Queue\QueueHandler;
use Bref\LaravelBridge\Upload\SignedUploadUrlController;

use Bref\Monolog\CloudWatchFormatter;
use Illuminate\Console\Events\ScheduledTaskStarting;

use Illuminate\Log\LogManager;

use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Debug\ExceptionHandler;

use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Failed\FailedJobProviderInterface;
use Illuminate\Routing\Events\RouteMatched;

use Throwable;
use Tideways\Profiler;

class BrefServiceProvider extends ServiceProvider
{
    /**
     * Trusted when the application doesn't configure its trusted proxies:
     * the IP addresses of API Gateway and CloudFront are not known in advance.
     */
    public const TRUSTED_PROXIES = ['0.0.0.0/0', '2000:0:0:0:0:0:0:0/3'];

    /**
     * Seconds, for MySQL, MariaDB and Postgres connections that don't set `PDO::ATTR_TIMEOUT` in their `options`.
     */
    public const DATABASE_CONNECT_TIMEOUT = 20;

    /**
     * Set up Bref integration.
     *
     * @return void
     */
    public function register()
    {
        $this->mergeConfigFrom(__DIR__ . '/../config/bref.php', 'bref');
        $this->shareRequestContext();

        if (! isset($_SERVER['LAMBDA_TASK_ROOT'])) {
            return;
        }

        $defaultEmergencyLogPath = $this->app->storagePath('logs/laravel.log');

        $this->app->useStoragePath(StorageDirectories::Path);

        $this->fixDefaultConfiguration($defaultEmergencyLogPath);

        Config::set('app.mix_url', Config::get('app.asset_url'));

        if (empty(Config::get('trustedproxy.proxies'))) {
            Config::set('trustedproxy.proxies', self::TRUSTED_PROXIES);
        }

        // If the views were not compiled yet, move them to a writable directory
        $currentCompiledPath = Config::get('view.compiled');
        if (! is_string($currentCompiledPath) || ! is_dir($currentCompiledPath)) {
            Config::set('view.compiled', StorageDirectories::Path . '/framework/views');
        }

        Config::set('cache.stores.file.path', StorageDirectories::Path . '/framework/cache');

        $this->fixAwsCredentialsConfig();

        $this->app->when(QueueHandler::class)
            ->needs('$connection')
            ->giveConfig('queue.default');
    }

    /**
     * Bootstrap package services.
     *
     * @return void
     */
    public function boot(Dispatcher $dispatcher, LogManager $logManager, FailedJobProviderInterface $queueFailer)
    {
        $this->app[Kernel::class]->pushMiddleware(Http\Middleware\ServeStaticAssets::class);

        if (isset($_SERVER['LAMBDA_TASK_ROOT'])) {
            $this->registerForwardedHeadersMiddleware($this->app[Kernel::class]);
        }

        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__ . '/../stubs/serverless.yml' => base_path('serverless.yml'),
            ], 'serverless-config');

            $this->publishes([
                __DIR__ . '/../config/bref.php' => config_path('bref.php'),
            ], 'bref-config');

            $this->publishes([
                __DIR__ . '/../resources/js/bref-upload.js' => resource_path('js/bref-upload.js'),
                __DIR__ . '/../resources/js/bref-upload.d.ts' => resource_path('js/bref-upload.d.ts'),
            ], 'bref-upload');
        }

        $this->registerUploadRoute();

        $this->storeFailedJobs($dispatcher, $queueFailer);

        $this->nameTidewaysTransactions($dispatcher);

        if (config('bref.log_jobs', true)) {
            $this->enableDetailedJobLogging($dispatcher, $logManager);
        }

        if (file_exists('/proc/1/fd/1')) {
            $dispatcher->listen(
                ScheduledTaskStarting::class,
                fn(ScheduledTaskStarting $task) => $task->task->appendOutputTo('/proc/1/fd/1'),
            );
        }

        if ($this->app->runningInConsole()) {
            $this->commands([
                QueueFailedJobsCountCommand::class,
                QueueFailedJobsListCommand::class,
                QueueFailedJobsShowCommand::class,
            ]);
        }

        if (isset($_SERVER['AWS_LAMBDA_RUNTIME_API'])) {
            $this->commands([
                BrefTinkerCommand::class,
            ]);
        }
    }

    /**
     * Register the route that returns presigned S3 upload URLs.
     */
    private function registerUploadRoute(): void
    {
        $path = Config::get('bref.uploads.route', '/signed-upload-url');
        if (! is_string($path)) {
            return;
        }

        // When routes are cached, the route is already part of the cache
        if ($this->app->routesAreCached()) {
            return;
        }

        $route = Route::post($path, SignedUploadUrlController::class)
            ->middleware(Config::get('bref.uploads.middleware', ['web', 'auth']))
            ->name('bref.uploads.signed-url');

        $throttle = Config::get('bref.uploads.throttle');
        if (is_string($throttle) && $throttle !== '') {
            $route->middleware('throttle:' . $throttle);
        }
    }

    /**
     * Laravel stores failed jobs in `queue:work` only, which the SQS handler doesn't use.
     */
    private function storeFailedJobs(Dispatcher $dispatcher, FailedJobProviderInterface $queueFailer): void
    {
        $dispatcher->listen(function (JobFailed $event) use ($queueFailer) {
            try {
                $queueFailer->log(
                    $event->connectionName,
                    $event->job->getQueue(),
                    $event->job->getRawBody(),
                    $event->exception
                );
            } catch (Throwable $e) {
                // Report the error instead of throwing it: a thrown exception would replace
                // the job's own exception, which would then never be reported.
                $this->app->make(ExceptionHandler::class)->report($e);
            }
        });
    }

    /**
     * Tideways names transactions from the controller with PHP-FPM, but not with Bref's Octane handler and
     * queue handler, where Bref starts a transaction for each invocation: name them from the route and the job.
     */
    private function nameTidewaysTransactions(Dispatcher $dispatcher): void
    {
        if (! class_exists(Profiler::class, false) || ! isset($_SERVER['LAMBDA_TASK_ROOT'])) {
            return;
        }

        $dispatcher->listen(
            fn (JobProcessing $event) => Profiler::setTransactionName($event->job->resolveName())
        );

        if (getenv('_HANDLER') === Http\OctaneHandler::class) {
            $dispatcher->listen(function (RouteMatched $event): void {
                $action = $event->route->getActionName();
                // Like Tideways with PHP-FPM: `App\Http\Controllers\UserController::show`
                // Closures are named after the route: `GET users/{user}`
                Profiler::setTransactionName($action === 'Closure'
                    ? implode('|', $event->route->methods()) . ' ' . $event->route->uri()
                    : str_replace('@', '::', $action));
            });
        }
    }

    private function enableDetailedJobLogging(Dispatcher $dispatcher, LogManager $logManager): void
    {
        $dispatcher->listen(
            fn (JobProcessing $event) => $logManager->info(
                "Processing job {$event->job->getJobId()}",
                ['name' => $event->job->resolveName()]
            )
        );

        $dispatcher->listen(
            fn (JobProcessed $event) => $logManager->info(
                "Processed job {$event->job->getJobId()}",
                ['name' => $event->job->resolveName()]
            )
        );

        $dispatcher->listen(
            fn (JobExceptionOccurred $event) => $logManager->error(
                "Job failed {$event->job->getJobId()}",
                ['name' => $event->job->resolveName()]
            )
        );
    }

    /**
     * Add the request identifier to the shared log context.
     *
     * @deprecated The `bref.request_context` option will be removed in the next major version.
     * @return void
     */
    protected function shareRequestContext()
    {
        if (! Config::get('bref.request_context')) {
            return;
        }

        $this->app->rebinding('request', function ($app, $request) {
            if ($request->hasHeader('X-Request-ID')) {
                $app->make(LogManager::class)->shareContext([
                    'requestId' => $request->header('X-Request-ID'),
                ]);
            }
        });
    }

    /**
     * Prevent the default Laravel configuration from causing errors.
     *
     * @return void
     */
    protected function fixDefaultConfiguration(string $defaultEmergencyLogPath)
    {
        if (Config::get('session.driver') === 'file') {
            Config::set('session.driver', 'cookie');
        }

        if (Config::get('logging.default') === 'stack') {
            Config::set('logging.default', 'stderr');
        }

        if (Config::get('logging.channels.stderr.formatter') === null) {
            Config::set('logging.channels.stderr.formatter', CloudWatchFormatter::class);
        }

        if (Config::get('logging.channels.emergency.path') === $defaultEmergencyLogPath) {
            Config::set('logging.channels.emergency', Config::get('logging.channels.stderr'));
        }

        $this->setDatabaseConnectTimeout();
    }

    /**
     * Connecting to an unreachable database (e.g. RDS from outside its VPC) waits for about 2 minutes by default:
     * the Lambda invocation times out without any error. Fail with a connection error instead.
     */
    private function setDatabaseConnectTimeout(): void
    {
        foreach (Config::get('database.connections', []) as $name => $connection) {
            if (! in_array($connection['driver'] ?? null, ['mysql', 'mariadb', 'pgsql'], true)) {
                continue;
            }
            if (isset($connection['options'][\PDO::ATTR_TIMEOUT])) {
                continue;
            }

            Config::set("database.connections.$name.options", ($connection['options'] ?? []) + [
                // Postgres also includes the authentication: this stays above the ~15 seconds an Aurora Serverless v2 database takes to resume
                \PDO::ATTR_TIMEOUT => self::DATABASE_CONNECT_TIMEOUT,
            ]);
        }
    }

    private function fixAwsCredentialsConfig(): void
    {
        $accessKeyId = $_SERVER['AWS_ACCESS_KEY_ID'] ?? null;
        $sessionToken = $_SERVER['AWS_SESSION_TOKEN'] ?? null;
        // If we are not in a Lambda environment, we don't need to do anything
        if (!$accessKeyId || ! $sessionToken) {
            return;
        }

        // Patch SQS config
        foreach (Config::get('queue.connections') as $name => $connection) {
            if ($connection['driver'] !== 'sqs') {
                continue;
            }
            // If a different key is in the config than in the environment variables
            if (isset($connection['key']) && $connection['key'] !== $accessKeyId) {
                continue;
            }

            Config::set("queue.connections.$name.token", $sessionToken);
        }

        // Patch SQS failed jobs config when using DynamoDB
        $failedConfig = Config::get('queue.failed');
        if (isset($failedConfig['driver']) && $failedConfig['driver'] === 'dynamodb' && $failedConfig['key'] === $accessKeyId) {
            Config::set('queue.failed.token', $sessionToken);
        }

        // Patch S3 config
        foreach (Config::get('filesystems.disks') as $name => $disk) {
            if ($disk['driver'] !== 's3') {
                continue;
            }
            // If a different key is in the config than in the environment variables
            if (isset($disk['key']) && $disk['key'] !== $accessKeyId) {
                continue;
            }

            Config::set("filesystems.disks.$name.token", $sessionToken);
        }

        // Patch DynamoDB config
        foreach (Config::get('cache.stores') as $name => $store) {
            if ($store['driver'] !== 'dynamodb') {
                continue;
            }
            // If a different key is in the config than in the environment variables
            if (isset($store['key']) && $store['key'] !== $accessKeyId) {
                continue;
            }

            Config::set("cache.stores.$name.token", $sessionToken);
        }

        // Patch SES config
        if (Config::get('services.ses.key') === $accessKeyId) {
            Config::set('services.ses.token', $sessionToken);
        }
    }

    /**
     * Right after TrustProxies: the middlewares need the proxies it trusted,
     * and the global middleware of the application must not see the headers they remove or replace.
     */
    private function registerForwardedHeadersMiddleware(Kernel $kernel): void
    {
        $forwardedHeadersMiddleware = [
            Http\Middleware\IgnoreForwardedHostOnCustomDomains::class,
            Http\Middleware\UseVerifiedClientIp::class,
        ];
        $middleware = method_exists($kernel, 'getGlobalMiddleware') ? $kernel->getGlobalMiddleware() : [];

        foreach ($middleware as $index => $class) {
            if (is_a($class, TrustProxies::class, true) && method_exists($kernel, 'setGlobalMiddleware')) {
                array_splice($middleware, $index + 1, 0, $forwardedHeadersMiddleware);
                $kernel->setGlobalMiddleware($middleware);

                return;
            }
        }

        // TrustProxies is not a global middleware of the application
        foreach ($forwardedHeadersMiddleware as $class) {
            $kernel->pushMiddleware($class);
        }
    }
}
