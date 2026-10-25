<?php

namespace App\Console\Commands;

use App\Services\Atlas\AtlasFailedJobService;
use App\Services\Atlas\AtlasMetricsService;
use Illuminate\Console\Command;

/**
 * Keeps the Module Monitor's shared system-wide snapshot warm so nobody waits for it.
 *
 * Opening a module in the monitor used to trigger audit_logs / notifications scans that took 26–43 s in
 * production on a cold cache. They are computed once here (every 10 minutes, cache TTL 15) and shared by every module.
 */
class WarmAtlasModuleMetrics extends Command
{
    protected $signature = 'atlas:modules:warm-metrics';

    protected $description = 'Recompute the Module Monitor system-wide metrics snapshot and failed-job attribution so module details open instantly.';

    public function handle(AtlasMetricsService $metrics, AtlasFailedJobService $failedJobs): int
    {
        $started = microtime(true);

        $metrics->warmGlobals();
        $failedJobs->clearCache();
        $failedJobs->summarize(config('atlas-modules.modules', []));

        $this->info(sprintf('Module Monitor metrics warmed in %.1fs.', microtime(true) - $started));

        return self::SUCCESS;
    }
}
