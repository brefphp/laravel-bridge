<?php

namespace Bref\LaravelBridge\Http\Middleware;

use Bref\LaravelBridge\BrefServiceProvider;
use Closure;

use Illuminate\Http\Request;

/**
 * Clients can send their own X-Forwarded-For header, and Bref trusts all proxies by default: without this,
 * Laravel would use the first address of that header, chosen by the client, as the IP address of the client.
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
        // Set by Bref, unless it doesn't know the IP address (e.g. behind a load balancer)
        $clientIp = $request->server->get('BREF_CLIENT_IP');

        // Applications that configure their trusted proxies decide how the IP address is found
        $usesDefaultTrustedProxies = Request::getTrustedProxies() === BrefServiceProvider::TRUSTED_PROXIES;

        if ($clientIp !== null && $usesDefaultTrustedProxies) {
            $request->headers->set('X-Forwarded-For', $clientIp);
        }

        return $next($request);
    }
}
