<?php

namespace App\Services\Atlas\Threats;

use Aws\CloudWatchLogs\CloudWatchLogsClient;
use Illuminate\Support\Facades\Log;

/** The web server's refused and blocked requests from the last hour, read from its access log in CloudWatch. */
class AccessLogSignals
{
    public const WINDOW_SECONDS = 3600;

    private const MAX_PAGES = 8;

    /** @return string[]|null  null when the log could not be read */
    public function lines(): ?array
    {
        try {
            $client = new CloudWatchLogsClient(['version' => 'latest', 'region' => 'ap-southeast-1', 'http' => ['timeout' => 5, 'connect_timeout' => 3]]);
            $query = [
                'logGroupName' => config('watchtower.access_log_group'),
                'startTime' => (now()->timestamp - self::WINDOW_SECONDS) * 1000,
                'filterPattern' => '?" 429 " ?" 403 " ?" 404 "',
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
