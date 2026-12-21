<?php

namespace App\Services\Atlas\Threats;

use Aws\CloudWatchLogs\CloudWatchLogsClient;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/** The web server's refused and blocked requests from the last hour, read from its access log in CloudWatch. */
class AccessLogSignals
{
    public const WINDOW_SECONDS = 3600;

    private const MAX_PAGES = 8;

    /**
     * CloudWatch strips the spaces inside a quoted term, so " 403 " matches nothing at all: the bare codes are
     * used, and ThreatBoard reads the real status out of each line (byte counts and timings match too).
     */
    public const FILTER = '?"403" ?"404" ?"429"';

    private const CACHE_KEY = 'atlas.watchtower.access_log_lines';

    private const CACHE_SECONDS = 120;

    /** @return string[]|null  null when the log could not be read */
    public function lines(): ?array
    {
        $cached = Cache::get(self::CACHE_KEY);
        if (is_array($cached)) {
            return $cached;
        }

        $lines = $this->fetch();
        if ($lines !== null) {
            Cache::put(self::CACHE_KEY, $lines, self::CACHE_SECONDS);
        }

        return $lines;
    }

    /** @return string[]|null */
    private function fetch(): ?array
    {
        try {
            $client = new CloudWatchLogsClient(['version' => 'latest', 'region' => 'ap-southeast-1', 'http' => ['timeout' => 5, 'connect_timeout' => 3]]);
            $query = [
                'logGroupName' => config('watchtower.access_log_group'),
                'startTime' => (now()->timestamp - self::WINDOW_SECONDS) * 1000,
                'filterPattern' => self::FILTER,
            ];
            $lines = [];
            $pages = 0;
            do {
                $page = $client->filterLogEvents($query);
                foreach ($page['events'] ?? [] as $event) {
                    $lines[] = $event['message'];
                }
                $query['nextToken'] = $page['nextToken'] ?? null;
            } while ($query['nextToken'] && ++$pages < self::MAX_PAGES);

            return $lines;
        } catch (\Throwable $e) {
            Log::warning('WatchTower access log read failed: '.$e->getMessage());

            return null;
        }
    }
}
