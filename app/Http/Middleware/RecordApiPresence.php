<?php

namespace App\Http\Middleware;

use App\Services\Atlas\LiveAccess\PresenceRecorder;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** WatchTower Live Access for the mobile app: runs after the response, so auth:sanctum has named the caller. */
class RecordApiPresence
{
    public function handle(Request $request, Closure $next): Response
    {
        return $next($request);
    }

    public function terminate(Request $request, Response $response): void
    {
        try {
            app(PresenceRecorder::class)->recordApi($request, $response);
        } catch (\Throwable) {
            // Never let monitoring break the app
        }
    }
}
