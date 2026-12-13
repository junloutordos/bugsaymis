<?php

namespace App\Console\Commands;

use App\Services\Atlas\LiveAccess\LiveAccessHistory;
use App\Services\Atlas\WatchTowerAccess;
use Illuminate\Console\Command;

class AtlasPresenceSnapshot extends Command
{
    protected $signature = 'atlas:presence-snapshot';

    protected $description = 'Add the current WatchTower Live Access counts to this hour\'s peaks (no names)';

    public function handle(LiveAccessHistory $history): int
    {
        if (! WatchTowerAccess::liveAccessCollecting()) {
            $history->trim(); // retention still applies while collection is off
            $this->info('Collection is off');

            return self::SUCCESS;
        }

        try {
            $this->info($history->capture().' rows updated');
        } catch (\Throwable $e) {
            // Redis down is shown on the tab itself; it must not raise an error every five minutes.
            $this->warn('Live data unavailable: '.$e->getMessage());
        }

        return self::SUCCESS;
    }
}
