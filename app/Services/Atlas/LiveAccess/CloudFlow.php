<?php

namespace App\Services\Atlas\LiveAccess;

use App\Services\Atlas\AtlasWatchTowerInfraService;

/** What each stage of the cloud is doing right now. A stage without recent figures is "unknown", never "ok". */
class CloudFlow
{
    private const STALE_SECONDS = 600;

    /** The newest minute is still being counted by CloudWatch. */
    private const FILLING_SECONDS = 60;

    private const ERROR_WINDOW_SECONDS = 300;

    public function __construct(private readonly AtlasWatchTowerInfraService $infra) {}

    public function read(): array
    {
        $series = $this->infra->liveMetrics();

        $requests = $this->latest($series['requests'] ?? []);
        $p99 = $this->latest($series['latencyP99'] ?? []);
        $p99Ms = $p99 === null ? null : (int) round($p99 * 1000);
        // CloudWatch leaves out minutes with no errors, so "no points" is zero only while requests are arriving.
        $errors = $requests === null ? null : $this->sum($series['errors5xx'] ?? []);
        $served = $this->sum($series['requests'] ?? []);
        $appCpu = $this->latest($series['appCpu'] ?? []);
        $dbCpu = $this->latest($series['dbCpu'] ?? []);

        return [
            'available' => $series !== null,
            'requestsPerMin' => $requests === null ? null : (int) round($requests),
            'p99Ms' => $p99Ms,
            'errors5xx' => $errors === null ? null : (int) $errors,
            'appCpu' => $appCpu,
            'dbCpu' => $dbCpu,
            'dbConnections' => $this->latest($series['dbConnections'] ?? []),
            'status' => [
                'balancer' => $this->balancer($requests, $p99Ms, (float) $errors, $served),
                'app' => $this->load($appCpu),
                'database' => $this->load($dbCpu),
            ],
        ];
    }

    private function balancer(?float $requests, ?int $p99Ms, float $errors, float $served): string
    {
        return match (true) {
            $requests === null && $p99Ms === null => 'unknown',
            ($errors > 0 && $errors >= $served * 0.01) || $p99Ms >= 5000 => 'danger',
            $errors > 0 || $p99Ms >= 2000 => 'warn',
            default => 'ok',
        };
    }

    private function load(?float $cpu): string
    {
        return match (true) {
            $cpu === null => 'unknown',
            $cpu >= 90 => 'danger',
            $cpu >= 70 => 'warn',
            default => 'ok',
        };
    }

    private function latest(array $points): ?float
    {
        $now = now()->timestamp;
        $usable = array_filter($points, fn (array $p) => $p['timestamp'] >= $now - self::STALE_SECONDS && $p['timestamp'] <= $now - self::FILLING_SECONDS);

        return $usable === [] ? null : (float) end($usable)['value'];
    }

    private function sum(array $points): float
    {
        $from = now()->timestamp - self::ERROR_WINDOW_SECONDS;

        return (float) array_sum(array_column(array_filter($points, fn (array $p) => $p['timestamp'] >= $from), 'value'));
    }
}
