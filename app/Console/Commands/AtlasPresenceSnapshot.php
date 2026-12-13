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
        $this->info($history->capture().' rows updated');

        return self::SUCCESS;
    }
}
