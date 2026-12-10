<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Deep health probe for the EXTERNAL status prober. Returns only ok/degraded/fail per
 * component — no error text, hostnames, versions or counts — and answers 404 to anyone
 * without the shared secret so its existence is not advertised.
 */
class ProbeController extends Controller
{
    private const FAILED_JOBS_DEGRADED_AT = 50;

    public function __invoke(Request $request): JsonResponse
    {
        $secret = (string) config('services.status_probe.secret');
        if ($secret === '' || ! hash_equals($secret, (string) $request->header('X-Atlas-Probe'))) {
            abort(404);
        }

        return response()->json([
            'database' => $this->check(fn () => DB::select('SELECT 1')),
            'redis' => $this->check(fn () => Cache::store('redis')->put('_probe_ping', 1, 5)),
            'queue' => $this->queue(),
            'storage' => $this->check(fn () => Storage::disk('s3')->put('_probe/ping', 'ok')),
        ]);
    }

    /** ok when the callback does not throw and does not return false. */
    private function check(callable $fn): string
    {
        try {
            return $fn() === false ? 'fail' : 'ok';
        } catch (\Throwable) {
            return 'fail';
        }
    }

    private function queue(): string
    {
        try {
            // Only failures from the last 24 hours: an old backlog is not an outage.
            return DB::table('failed_jobs')->where('failed_at', '>=', now()->subDay())->count() > self::FAILED_JOBS_DEGRADED_AT ? 'degraded' : 'ok';
        } catch (\Throwable) {
            return 'fail';
        }
    }
}
