<?php

namespace App\Services\Atlas;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Attributes rows of `failed_jobs` to Atlas modules by the job's CLASS, not by queue name.
 *
 * Production runs just two queues ("default" and "bulk"), so tagging a module with a queue made every failed
 * job on that queue count against one module and left the rest invisible. Each module in
 * config/atlas-modules.php instead lists `job_classes`: a trailing backslash means "any class in this
 * namespace" (App\Jobs\Meetings\), a `*` is a wildcard (App\Mail\GatePass*), otherwise it is an exact class
 * name. The first module in registry order that matches wins. Queued mailables are matched by the
 * mailable class carried inside the payload (SendQueuedMailable is only a wrapper).
 */
class AtlasFailedJobService
{
    private const CACHE_KEY = 'atlas.failed_jobs.summary';
    private const CACHE_TTL = 300;

    /** Wrapper jobs whose real subject is the class serialised inside the payload. */
    private const WRAPPERS = [
        'Illuminate\Mail\SendQueuedMailable',
        'Illuminate\Notifications\SendQueuedNotifications',
    ];

    /** Cap on wrapper payloads we scan, so a flood of failures cannot make this slow. */
    private const WRAPPER_SCAN_LIMIT = 500;

    /**
     * @param  array<int, array{key: string, job_classes?: array<int, string>}>  $modules
     * @return array{by_module: array<string,int>, unattributed: int, total: int, unattributed_classes: array<string,int>}
     */
    public function summarize(array $modules): array
    {
        return Cache::remember(self::CACHE_KEY, self::CACHE_TTL, fn () => $this->compute($modules));
    }

    public function clearCache(): void
    {
        Cache::forget(self::CACHE_KEY);
    }

    /** Which module (key) owns this job/mailable class, or null. */
    public function moduleFor(string $class, array $modules): ?string
    {
        $class = ltrim($class, '\\');
        foreach ($modules as $module) {
            foreach ($module['job_classes'] ?? [] as $pattern) {
                $pattern = ltrim($pattern, '\\');
                $hit = match (true) {
                    str_ends_with($pattern, '\\') => str_starts_with($class, $pattern),
                    str_contains($pattern, '*')    => fnmatch($pattern, $class, FNM_NOESCAPE),
                    default                        => $class === $pattern,
                };
                if ($hit) {
                    return $module['key'];
                }
            }
        }

        return null;
    }

    private function compute(array $modules): array
    {
        $empty = ['by_module' => [], 'unattributed' => 0, 'total' => 0, 'unattributed_classes' => []];

        try {
            $rows = DB::table('failed_jobs')
                ->selectRaw("COALESCE(JSON_UNQUOTE(JSON_EXTRACT(payload, '$.displayName')), 'unknown') as job, COUNT(*) as n")
                ->groupBy('job')
                ->get();
        } catch (\Throwable) {
            // Table missing / tablespace damaged (e.g. a broken dev database): nothing to attribute.
            return $empty;
        }

        $byModule = [];
        $unattributed = [];
        $total = 0;
        $wrapperTotals = [];

        foreach ($rows as $row) {
            $job = (string) $row->job;
            $n = (int) $row->n;
            $total += $n;

            if (in_array($job, self::WRAPPERS, true)) {
                $wrapperTotals[$job] = $n;

                continue;
            }

            $this->tally(trim(explode('@', $job)[0]), $n, $modules, $byModule, $unattributed);
        }

        foreach ($this->resolveWrapped($wrapperTotals) as $class => $n) {
            $this->tally($class, $n, $modules, $byModule, $unattributed);
        }

        arsort($unattributed);

        return [
            'by_module' => $byModule,
            'unattributed' => array_sum($unattributed),
            'total' => $total,
            'unattributed_classes' => array_slice($unattributed, 0, 10, true),
        ];
    }

    private function tally(string $class, int $n, array $modules, array &$byModule, array &$unattributed): void
    {
        $key = $this->moduleFor($class, $modules);
        if ($key !== null) {
            $byModule[$key] = ($byModule[$key] ?? 0) + $n;
        } else {
            $unattributed[$class] = ($unattributed[$class] ?? 0) + $n;
        }
    }

    /**
     * Counts the real mailable / notification classes behind SendQueuedMailable & friends.
     * Rows past the scan limit (or unreadable) stay under the wrapper's own name.
     *
     * @param  array<string,int>  $wrapperTotals
     * @return array<string,int> class => count
     */
    private function resolveWrapped(array $wrapperTotals): array
    {
        if ($wrapperTotals === []) {
            return [];
        }

        $out = [];
        $seen = array_fill_keys(array_keys($wrapperTotals), 0);

        try {
            $payloads = DB::table('failed_jobs')
                ->whereIn(DB::raw("JSON_UNQUOTE(JSON_EXTRACT(payload, '$.displayName'))"), array_keys($wrapperTotals))
                ->limit(self::WRAPPER_SCAN_LIMIT)
                ->get(['payload']);
        } catch (\Throwable) {
            return $wrapperTotals;
        }

        foreach ($payloads as $row) {
            $decoded = json_decode((string) $row->payload, true);
            $wrapper = $decoded['displayName'] ?? null;
            $command = (string) ($decoded['data']['command'] ?? '');
            $class = preg_match('/O:\d+:"(App\\\\(?:Mail|Notifications)\\\\[^"]+)"/', $command, $m) ? $m[1] : null;

            if ($wrapper !== null && isset($seen[$wrapper])) {
                $seen[$wrapper]++;
            }
            $label = $class ?? ($wrapper ?? 'unknown');
            $out[$label] = ($out[$label] ?? 0) + 1;
        }

        foreach ($wrapperTotals as $wrapper => $n) {
            $rest = $n - ($seen[$wrapper] ?? 0);
            if ($rest > 0) {
                $out[$wrapper] = ($out[$wrapper] ?? 0) + $rest;
            }
        }

        return $out;
    }
}
