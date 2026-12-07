<?php

namespace App\Console\Commands;

use App\Services\Atlas\AtlasWatchTowerCostSyncService;
use Illuminate\Console\Command;

class AtlasCostSync extends Command
{
    protected $signature = 'atlas:cost-sync {--days=14 : Days of history to (re)fetch}';

    protected $description = 'Copy AWS Cost Explorer daily cost by service into atlas_cost_daily';

    public function handle(AtlasWatchTowerCostSyncService $service): int
    {
        $result = $service->sync((int) $this->option('days'));

        if ($result['ok']) {
            $this->info("Synced {$result['rows']} cost rows");
        } else {
            // Exit 0 on purpose: a Cost Explorer outage / missing IAM must not fail the scheduler.
            $this->warn('Cost sync failed: '.$result['error']);
        }

        return self::SUCCESS;
    }
}
