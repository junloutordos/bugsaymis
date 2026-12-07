<?php

namespace App\Console\Commands;

use App\Services\Digest\DigestDispatcher;
use Illuminate\Console\Command;

class DispatchDigests extends Command
{
    protected $signature = 'digests:dispatch';

    protected $description = 'Create and queue any digest editions that are due (idempotent; scheduled every 15 minutes)';

    public function handle(DigestDispatcher $dispatcher): int
    {
        $editions = $dispatcher->dispatchDue();

        foreach ($editions as $edition) {
            $this->info("Dispatched {$edition->type->name} — {$edition->label} (status: {$edition->status})");
        }
        if ($editions === []) {
            $this->line('No digest is due.');
        }

        return self::SUCCESS;
    }
}
