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

        $host = preg_replace('/:\d+$/', '', (string) $request->headers->get('Host'));
        $cloudFrontHops = substr_count((string) $request->headers->get('Via'), '(CloudFront)');

        // CloudFront distributions (e.g. created by Lift) call the application on its AWS domain.
        // On any other domain, a client could pretend to be CloudFront.
        if ($cloudFrontHops === 0 || preg_match('/\.(amazonaws\.com|on\.aws)$/iD', (string) $host) !== 1) {
            return $sourceIp;
        }

        // Behind CloudFront, Function URLs drop the address that CloudFront adds to a forged X-Forwarded-For
        if (preg_match('/\.on\.aws$/iD', (string) $host) === 1) {
            // Format: "<ip>:<port>", also for IPv6
            $viewerIp = preg_replace('/:\d+$/D', '', (string) $request->headers->get('CloudFront-Viewer-Address'));

            // Without that header, the source IP is CloudFront's: keep X-Forwarded-For as it is
            return filter_var($viewerIp, FILTER_VALIDATE_IP) ? $viewerIp : null;
        }

        // API Gateway: "<sent by the client>, <client>, <CloudFront>"
        $addresses = array_map('trim', explode(',', (string) $request->headers->get('X-Forwarded-For')));
        $position = array_search($sourceIp, array_reverse($addresses, true), true);

        // The source IP is either the client or CloudFront. Each address after it was added for a CloudFront hop:
        // when there are more hops than that, one of them is the source IP, and the client is just before.
        // (edge-optimized REST APIs have a CloudFront hop of their own, even without a distribution in front)
        if (is_int($position) && $position > 0 && $cloudFrontHops > count($addresses) - 1 - $position) {
            $sourceIp = $addresses[$position - 1];
        }

        return $sourceIp;
    }
}
