<?php

namespace Bref\LaravelBridge\Http\Middleware;

use Bref\LaravelBridge\BrefServiceProvider;
use Closure;

use Illuminate\Http\Request;

/**
 * Clients can send their own X-Forwarded-For: AWS adds the real IP address after theirs (or drops it, with Function URLs).
 * Bref trusts all proxies by default, so Laravel would use the first address, chosen by the client, as the client's IP.
 *
 * This replaces X-Forwarded-For with the address that AWS saw.
 *
 * Runs right after the TrustProxies middleware, to know which proxies it trusted.
 */
class UseVerifiedClientIp
{
    /**
     * Handle an incoming request.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  \Closure  $next
     * @return mixed
     */
    public function handle(Request $request, Closure $next)
    {
        // Applications that configure their trusted proxies decide how the IP is found
        if (Request::getTrustedProxies() === BrefServiceProvider::TRUSTED_PROXIES) {
            $ip = $this->clientIp($request);

            if ($ip !== null) {
                $request->headers->set('X-Forwarded-For', $ip);
            }
        }

        return $next($request);
    }

    private function clientIp(Request $request): ?string
    {
        $context = json_decode((string) $request->server->get('LAMBDA_REQUEST_CONTEXT'), true);
        $sourceIp = $context['http']['sourceIp'] ?? $context['identity']['sourceIp'] ?? null;
        if (! is_string($sourceIp)) {
            // Application Load Balancers don't provide it
            return null;
        }

        // CloudFront distributions (e.g. created by Lift) call the application on its AWS domain.
        // On any other domain, a client could pretend to be CloudFront.
        $host = preg_replace('/:\d+$/', '', (string) $request->headers->get('Host'));
        $cloudFrontHops = substr_count((string) $request->headers->get('Via'), '(CloudFront)');
        $viewerAddress = $request->headers->get('CloudFront-Viewer-Address');

        // The source IP of API Gateway is the client, even behind CloudFront. But the one of Function URLs is CloudFront,
        // and they drop the address that CloudFront adds to a forged X-Forwarded-For.
        if ($cloudFrontHops > 0 && preg_match('/\.on\.aws$/iD', (string) $host) === 1) {
            // Format: "<ip>:<port>", also for IPv6
            $viewerIp = preg_replace('/:\d+$/D', '', (string) $viewerAddress);

            // Without that header, the only other address is CloudFront's: keep X-Forwarded-For as it is
            return filter_var($viewerIp, FILTER_VALIDATE_IP) ? $viewerIp : null;
        }

        // Edge-optimized REST APIs have their own CloudFront: behind another one, the source IP is that other CloudFront.
        // X-Forwarded-For is then "<sent by the client>, <client>, <source IP>, <CloudFront of the API>".
        // They never receive CloudFront-Viewer-Address, unlike regional APIs behind CloudFront.
        if (
            $cloudFrontHops > 1
            && $viewerAddress === null
            && isset($context['identity'])
            && preg_match('/\.amazonaws\.com$/iD', (string) $host) === 1
        ) {
            $addresses = array_map('trim', explode(',', (string) $request->headers->get('X-Forwarded-For')));
            [$client, $previous, $last] = array_pad(array_slice($addresses, -3), 3, null);

            // Regional APIs called directly always add the source IP last
            if ($previous === $sourceIp && $last !== $sourceIp && filter_var($client, FILTER_VALIDATE_IP)) {
                return $client;
            }
        }

        return $sourceIp;
    }
}
