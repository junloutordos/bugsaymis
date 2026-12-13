<?php

namespace App\Http\Middleware;

use App\Services\Atlas\AtlasModuleResolver;
use Closure;
use Illuminate\Cache\Events\CacheHit;
use Illuminate\Cache\Events\CacheMissed;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Redis;
use Symfony\Component\HttpFoundation\Response;

class AtlasRequestStatsMiddleware
{
    // Per-request accumulators (reset on each PHP-FPM request cycle)
    private static bool  $capturing   = false;
    private static bool  $initialized = false;
    private static int   $queryCount  = 0;
    private static float $totalQueryMs = 0.0;
    private static int   $cacheHits   = 0;
    private static int   $cacheMisses = 0;

    public function handle(Request $request, Closure $next): Response
    {
        // Reset per-request state
        self::$capturing    = false;
        self::$initialized  = false;
        self::$queryCount   = 0;
        self::$totalQueryMs = 0.0;
        self::$cacheHits    = 0;
        self::$cacheMisses  = 0;

        // Only instrument authenticated web requests with named routes
        if ($request->user() && !self::$initialized) {
            self::$initialized = true;
            self::$capturing   = true;

            // Accumulate DB query timing in-memory (no per-query DB write)
            DB::listen(static function ($query): void {
                if (! self::$capturing) {
                    return;
                }
                self::$queryCount++;
                self::$totalQueryMs += (float) $query->time; // Laravel gives time in ms
            });

            // Accumulate cache hit/miss in-memory
            Event::listen(CacheHit::class, static function (): void {
                if (self::$capturing) {
                    self::$cacheHits++;
                }
            });
            Event::listen(CacheMissed::class, static function (): void {
                if (self::$capturing) {
                    self::$cacheMisses++;
                }
            });

            // Redis heartbeat — works regardless of SESSION_DRIVER
            $this->recordActivityHeartbeat($request);

            // Set session started_at once per new session (1 UPDATE, then never again)
            $this->initSessionStart($request);
        }

        // Live Access needs a lasting id in the session, written while the session can still be saved.
        try {
            app(\App\Services\Atlas\LiveAccess\PresenceRecorder::class)->prepare($request);
        } catch (\Throwable) {
        }

        return $next($request);
    }

    public function terminate(Request $request, Response $response): void
    {
        // Disable capturing before any of our own DB work
        self::$capturing = false;

        // Live Access: before the signed-in check, because student portal sessions have no auth user.
        try {
            app(\App\Services\Atlas\LiveAccess\PresenceRecorder::class)->record($request, $response);
        } catch (\Throwable) {
        }

        $routeName = $request->route()?->getName();
        if (! $routeName || ! $request->user()) {
            return;
        }

        $this->recordModuleVisit($request, $response, $routeName);

        // LARAVEL_START is only defined by public/index.php for real HTTP
        // requests — absent under PHPUnit, which never boots through it.
        $startedAt   = defined('LARAVEL_START') ? LARAVEL_START : microtime(true);
        $durationMs  = (int) ((microtime(true) - $startedAt) * 1000);
        $isError     = $response->getStatusCode() >= 500;
        $hourBucket  = now()->startOfHour()->toDateTimeString();
        $route       = substr($routeName, 0, 200);
        $cacheHits   = self::$cacheHits;
        $cacheMisses = self::$cacheMisses;
        $queryCount  = self::$queryCount;
        $queryMs     = (int) self::$totalQueryMs;

        try {
            // Single UPSERT into hourly bucket — very low write volume
            DB::statement('
                INSERT INTO atlas_request_stats
                    (route_name, hour_bucket, request_count, error_count,
                     total_duration_ms, cache_hits, cache_misses, query_count, total_query_ms)
                VALUES (?, ?, 1, ?, ?, ?, ?, ?, ?)
                ON DUPLICATE KEY UPDATE
                    request_count     = request_count + 1,
                    error_count       = error_count     + VALUES(error_count),
                    total_duration_ms = total_duration_ms + VALUES(total_duration_ms),
                    cache_hits        = cache_hits      + VALUES(cache_hits),
                    cache_misses      = cache_misses    + VALUES(cache_misses),
                    query_count       = query_count     + VALUES(query_count),
                    total_query_ms    = total_query_ms  + VALUES(total_query_ms)
            ', [$route, $hourBucket, $isError ? 1 : 0, $durationMs, $cacheHits, $cacheMisses, $queryCount, $queryMs]);

            // Prune rows older than 7 days — runs on ~1% of requests to amortise cost
            if (random_int(1, 100) === 1) {
                DB::table('atlas_request_stats')
                    ->where('hour_bucket', '<', now()->subDays(7)->startOfHour())
                    ->delete();
            }
        } catch (\Throwable) {
            // Never let monitoring break the app
        }

        // Per-user/module usage counters (Redis buffer → hourly rollup). Own guard: never breaks the response.
        try {
            app(\App\Services\Atlas\Usage\AtlasUsageRecorder::class)->record($request, $response, $durationMs, $queryMs);
        } catch (\Throwable) {
        }
    }

    private function recordActivityHeartbeat(Request $request): void
    {
        try {
            $userId = $request->user()->id;
            $now    = time();

            // Sorted set: member=user_id, score=unix timestamp of last activity.
            // ZADD overwrites the score if the member already exists, so there is
            // always exactly one entry per user with their most-recent timestamp.
            Redis::zadd('atlas:active_users', $now, $userId);

            // Per-user metadata hash for the active-users panel (ip, browser, etc.)
            Redis::pipeline(function ($pipe) use ($userId, $now, $request) {
                $pipe->hset(
                    "atlas:user_meta:{$userId}",
                    'last_activity', $now,
                    'ip_address',    $request->ip(),
                    'user_agent',    $request->userAgent() ?? ''
                );
                $pipe->expire("atlas:user_meta:{$userId}", 1800); // 30 min TTL
            });

            // Prune entries older than 30 days on ~1% of requests
            if (random_int(1, 100) === 1) {
                Redis::zremrangebyscore('atlas:active_users', '-inf', now()->subDays(30)->timestamp);
            }
        } catch (\Throwable) {
            // Never let monitoring break the app — Redis may be unreachable
        }
    }

    /**
     * Remember which module a user just opened, for the WatchTower "recent
     * modules" chips. Page loads only — JSON/XHR polling is skipped so a
     * background poll can't push real visits out of the list.
     */
    private function recordModuleVisit(Request $request, Response $response, string $routeName): void
    {
        if (! $request->isMethod('GET') || $response->getStatusCode() >= 400) {
            return;
        }
        if ($request->ajax() && ! $request->header('X-Inertia')) {
            return;
        }

        try {
            $module = app(AtlasModuleResolver::class)->resolve($routeName);
            if (! $module) {
                return;
            }

            $key = "atlas:user_modules:{$request->user()->id}";
            Redis::pipeline(function ($pipe) use ($key, $module) {
                // member = module key|name, score = last visit; ZADD refreshes a repeat visit.
                $pipe->zadd($key, time(), $module['key'].'|'.$module['name']);
                $pipe->zremrangebyrank($key, 0, -11); // keep the 10 newest
                $pipe->expire($key, 86400);
            });
        } catch (\Throwable) {
            // Never let monitoring break the app
        }
    }

    private function initSessionStart(Request $request): void
    {
        // Guard: only run once per session lifetime
        if ($request->session()->has('_atlas_init')) {
            return;
        }

        try {
            DB::table('sessions')
                ->where('id', $request->session()->getId())
                ->whereNull('started_at')
                ->update(['started_at' => now()]);
        } catch (\Throwable) {
            // sessions.started_at column may not exist yet during migration window
        }

        $request->session()->put('_atlas_init', true);
    }
}
