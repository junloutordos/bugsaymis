<?php

namespace App\Http\Middleware;

use Illuminate\Http\Middleware\TrustHosts;
use Illuminate\Http\Request;

/**
 * Refuses requests naming a host that is not ours, so a forged Host header can never end up in a link. Health checks
 * and biometric terminals are exempt: they may address the server by IP.
 */
class TrustKnownHosts extends TrustHosts
{
    private const UNCHECKED = ['health', 'up', '_status', 'iclock/*'];

    public function hosts()
    {
        return array_filter([
            '^mis\.crc\.pshs\.edu\.ph$',
            '^status\.bugsaymis\.online$',
            '^localhost$',
            '^127\.0\.0\.1$',
            ($own = parse_url((string) config('app.url'), PHP_URL_HOST)) ? '^'.preg_quote($own).'$' : null,
        ]);
    }

    public function handle(Request $request, $next)
    {
        // The list is static on Request, so it is cleared for exempt paths rather than left from earlier.
        if ($request->is(...self::UNCHECKED)) {
            Request::setTrustedHosts([]);

            return $next($request);
        }

        return parent::handle($request, $next);
    }
}
