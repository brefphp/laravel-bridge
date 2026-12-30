# Changelog
All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]
### Added
* `BREF_QUEUE_TRIES` and `BREF_QUEUE_BACKOFF` environment variables: the attempts and the backoff of the queued jobs that do not set `$tries` or `$backoff`, like `queue:work --tries` and `--backoff` (e.g. `BREF_QUEUE_BACKOFF=10,60`). Set them on the worker function. Defaults are unchanged: 3 attempts, no backoff.

### Changed
* PHP 8.3 or later is now required, like Bref 4.
* Laravel 11 or later is now required (Laravel 10 no longer receives security fixes), with Laravel Octane 2.
* A queued job that runs past its timeout is now retried like a job that throws an exception: it is sent again to the queue after its backoff, and fails (e.g. into the `failed_jobs` table) on its last attempt. It was only failed with `$failOnTimeout`: otherwise SQS delivered it again after the visibility timeout of the queue, and moved it to the dead letter queue after a few timeouts, without failing it.
* On Lambda, MySQL, MariaDB and PostgreSQL connections give up connecting after 20 seconds (`PDO::ATTR_TIMEOUT`), unless their `options` set `PDO::ATTR_TIMEOUT`. An unreachable database (for example RDS outside the function's VPC) now throws a connection error instead of waiting about 2 minutes and making the Lambda invocation time out. With PostgreSQL, the 20 seconds include the authentication.
* Bref 4 is now required (`bref/bref: ^4.0`).
* Octane: streamed responses and files (`response()->stream()`, `response()->download()`) are sent to the client as Laravel produces them, with Function URLs in `RESPONSE_STREAM` mode and REST APIs in `STREAM` mode. Other invokers get the whole response at once.
* Octane: the client gets the response before Octane's terminate work runs (`defer()`, terminating callbacks, jobs dispatched with `afterResponse()`).
* Octane: what the application prints (`echo`, `dump()`) is now written before the content of the response, like with PHP-FPM and Octane's other servers. It was discarded. It is still discarded for streamed responses and files.
* Octane: an exception thrown after the response started (e.g. in the callback of a streamed response) is now reported as a failed Lambda invocation. When no part of the response was sent (the invoker does not stream the response), the client gets the error page instead.

### Removed
* `Bref\LaravelBridge\Http\HttpHandler` (the Laravel kernel run without Octane, undocumented): use PHP-FPM or Octane. It could not send streamed responses or files (`response()->stream()`, `response()->download()`).

### Security
* A client could choose the IP address returned by `$request->ip()` by sending an `X-Forwarded-For` header, for example to bypass Laravel's login rate limiting or an IP allowlist. When Bref's default trusted proxies apply, `X-Forwarded-For` is now replaced with the client IP address that AWS provides, with and without CloudFront. On Function URLs, anyone who calls the AWS domain of the application directly, instead of CloudFront, can still choose their IP address: set [`BREF_ORIGIN_SECRET`](https://bref.sh/docs/use-cases/websites#blocking-requests-that-bypass-cloudfront) to block these requests.
* If another proxy (e.g. Cloudflare) calls API Gateway or a Function URL, `$request->ip()` now returns the IP address of that proxy, because anyone can pretend to be the proxy: configure your trusted proxies (with PHP-FPM, the list must also include `127.0.0.1`). It also returns the IP address of CloudFront behind a CloudFront distribution that calls an edge-optimized REST API, or that calls a Function URL without forwarding the `CloudFront-Viewer-Address` header (Lift forwards it).
* Applications that configure their trusted proxies themselves are not affected by this change. If they trust every IP address, clients can still choose their IP address.

### Fixed
* Failed jobs are stored again (e.g. in the `failed_jobs` table) when `bref.log_jobs` is `false`.
* A queued job that ran past its timeout was failed with `MaxAttemptsExceededException` ("has been attempted too many times"), even on its first attempt. Like Laravel's own worker, it is now failed with `TimeoutExceededException` ("has timed out"), which extends it.

## [v3.1.7]
### Security
* On a custom domain configured on API Gateway, a client could choose the domain and path of generated URLs with the `X-Forwarded-Host` and `X-Forwarded-Prefix` headers (or `Forwarded`, when the application trusts it), for example to send password reset links to their own site ([GHSA-qmwm-25jf-8mpw](https://github.com/brefphp/laravel-bridge/security/advisories/GHSA-qmwm-25jf-8mpw)). These headers are now ignored on custom domains when Bref's default trusted proxies apply. They are still used on AWS domains, because the CloudFront distribution created by Lift relies on them: anyone who knows the AWS domain of an application can still set them. To protect against that, use `URL::useOrigin()` (`URL::forceRootUrl()` on Laravel 10).
* Applications that configure their trusted proxies themselves (`config/trustedproxy.php`, `TrustProxies::at()`, or the `$proxies` property of their `TrustProxies` middleware): Bref removes no header for them. If they trust every proxy, for example with `'*'`, clients can still set these headers: use `URL::useOrigin()` (`URL::forceRootUrl()` on Laravel 10).
* If your own CloudFront distribution calls a custom domain on API Gateway and sets `X-Forwarded-Host`, generated URLs now use the domain of API Gateway: use `URL::useOrigin()` (`URL::forceRootUrl()` on Laravel 10), or configure your trusted proxies.

### Fixed
* The trusted proxies configured in `config/trustedproxy.php` are no longer replaced. If this file lists IP addresses, they now apply: with PHP-FPM, the list must include `127.0.0.1` (in the function runtime and with Octane, no IP address list can match: use `'*'`), otherwise the `X-Forwarded-*` headers are ignored, generated URLs use the AWS domain behind CloudFront, and `$request->ip()` returns `127.0.0.1`. Bref 3.0.16 is now required: it tells PHP which requests use HTTPS, so detecting HTTPS no longer depends on the trusted proxies.

### Changed
* `riverline/multipart-parser` 2.3 is now required. It limits a multipart body to 1000 parts: above that, the body is ignored.

## [v3.1.4]
### Deprecated
* The `bref.request_context` config option: it adds the `X-Request-ID` header to the shared log context, and API Gateway does not send that header (only the Octane and function runtimes of this package set it), so the option did nothing with PHP-FPM. On Lambda, Bref's log formatter now starts every log line with the request ID: [documentation](https://bref.sh/docs/environment/logs#logs-of-a-single-request). The option will be removed in the next major version.

### Fixed
* The Octane handler and `Bref\LaravelBridge\Http\HttpHandler` never deleted the files uploaded with a request: they stayed in the reused Lambda instance's `/tmp` until it was full. Like Bref's PSR-15 handler, they now delete the previous request's uploads when a request starts. Bref 3.0.13 is now required: before it, Bref's cleanup missed every upload on PHP 8.4 and up.
* When a failed job could not be stored (for example with the default `database-uuids` failed job driver in an application without a database), the error replaced the job's own exception, which was never logged or reported. Both errors are now reported.

## [v3.1.3]
### Changed
* Allow `bref/monolog-bridge` 2.0: on Lambda, log lines start with the request ID of the invocation, so that all the logs of a request can be found with it: [documentation](https://bref.sh/docs/environment/logs#logs-of-a-single-request). To keep the previous log format, require `bref/monolog-bridge: ^1.0` in your application.

## [v3.1.2]
### Changed
* The `serverless-lift` plugin is commented out in the `serverless.yml` stub, like the constructs: the first deployment of a new application no longer fails when Lift is not installed. Install Lift and uncomment the plugin to use constructs.

## [v3.1.1]
### Added
* `bref.stack_name` config value: the name of the CloudFormation stack (`BREF_STACK_NAME` environment variable, set by Bref when deploying with `serverless.yml`). It lets applications forward queue names to Lift queues: [documentation](https://bref.sh/docs/laravel/queues#multiple-queues).

## [v3.1.0]
### Added
* Simple large file uploads via presigned S3 uploads: [documentation](https://bref.sh/docs/laravel/file-storage#large-files).
  This registers `POST /signed-upload-url` by default, protected by authentication and the `uploadFiles` gate. Set `bref.uploads.route` to `null` to disable the route.

## [v3.0.0]
* Support [Bref v3](https://bref.sh/news/03-bref-3.0)
* Improve the default `serverless.yml` config

### Breaking Changes
* Drop support for PHP 8.1, by @mnapoli
* The JSON CloudWatch formatter is now enabled by default, by @mnapoli in https://github.com/brefphp/laravel-bridge/pull/193

## [v2.1.0] - 2023-03-20
### Added
* Allow running Tinker commands on Lambda by @mnapoli in https://github.com/brefphp/laravel-bridge/pull/104

### Changed
* Fix default branch in CI by @szepeviktor in https://github.com/brefphp/laravel-bridge/pull/97
* Don't unset AWS key and secrets by @georgeboot in https://github.com/brefphp/laravel-bridge/pull/98
* Fix the creation of `serverless.yml` to the correct directory by @mnapoli in https://github.com/brefphp/laravel-bridge/pull/99
* Fix service provider running order by @georgeboot in https://github.com/brefphp/laravel-bridge/pull/102
* Improve the default `serverless.yml` config by @mnapoli in https://github.com/brefphp/laravel-bridge/pull/100

## [v2.0.0]
### Breaking Changes
- Logs are now written in plain text by default instead of JSON. To enable JSON logs, set `channels.stderr.formatter` to `Monolog\Formatter\JsonFormatter::class` in `config/logging.php`.
- The automatic population of environment variables via `APP_SSM_PREFIX` and `APP_SSM_PARAMETERS` has been removed. The native Bref 2.0 feature to load SSM parameters into environment variables can be used instead ([#36](https://github.com/cachewerk/bref-laravel-bridge/pull/36))
- If you use Octane, remove the `bref/runtime.php` file, remove the `APP_RUNTIME` environment variable (in `serverless.yml`) and set your Octane function handler to: `handler: CacheWerk\BrefLaravelBridge\Http\OctaneHandler`.
- If you use Laravel Queues, remove the `bref/runtime.php` file, remove the `APP_RUNTIME` environment variable (in `serverless.yml`) and set your Octane function handler to: `handler: CacheWerk\BrefLaravelBridge\Queue\QueueHandler`.

## [v0.3.0] - 2022-11-15
### Changed
- Use Laravel-native queue handler ([#13](https://github.com/cachewerk/bref-laravel-bridge/pull/13))

## [v0.2.0] - 2022-11-07
### Added
- Added maintenance mode support ([#7](https://github.com/cachewerk/bref-laravel-bridge/pull/7))
- Support persistent PostgreSQL sessions with Octane ([#9](https://github.com/cachewerk/bref-laravel-bridge/pull/9))
- Parse `Authorization: Basic` header into `PHP_AUTH_*` variables ([#10](https://github.com/cachewerk/bref-laravel-bridge/pull/10))
- Prepare Octane responses without `Content-Type` ([08ab941](08ab941ab734d636697847b036cd9ed5e31a30ad))

### Changed 
- Made `ServeStaticAssets` configurable ([19fb1ac](19fb1ac21fd7245a8bd529eb6325cea2308ffbf2))
- Made shared `X-Request-ID` log context configurable ([bfbc249](bfbc2498d3b418f149aba3d3fe795073dfcb7b48))
- Log SQS job events ([#11](https://github.com/cachewerk/bref-laravel-bridge/pull/11))
- Collapse `Secrets` log message into single line ([#11](https://github.com/cachewerk/bref-laravel-bridge/pull/11))

## [v0.1.0] - 2022-05-18
### Added
- Initial release

[Unreleased]: https://github.com/cachewerk/bref-laravel-bridge/compare/v0.3.0...HEAD
[v0.3.0]: https://github.com/cachewerk/bref-laravel-bridge/compare/v0.2.0...v0.3.0
[v0.2.0]: https://github.com/cachewerk/bref-laravel-bridge/compare/v0.1.0...v0.2.0
[v0.1.0]: https://github.com/cachewerk/bref-laravel-bridge/releases/tag/v0.1.0
