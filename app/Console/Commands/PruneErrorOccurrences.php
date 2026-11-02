<?php

namespace App\Console\Commands;

use App\Models\ErrorOccurrence;
use Illuminate\Console\Command;

class PruneErrorOccurrences extends Command
{
    protected $signature = 'error-reports:prune-occurrences';

    protected $description = 'Delete recorded server errors older than 90 days';

    public function handle(): int
    {
        $deleted = ErrorOccurrence::where('created_at', '<', now()->subDays(90))->delete();
        $this->info("Pruned {$deleted} error occurrence(s).");

        return self::SUCCESS;
    }
}
