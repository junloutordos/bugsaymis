<?php

namespace App\Console\Commands;

use App\Services\Delegation\DelegationRequestService;
use Illuminate\Console\Command;

class DelegationExpire extends Command
{
    protected $signature = 'delegation:expire';

    protected $description = 'Mark approved delegation requests whose end date has passed as expired';

    public function handle(DelegationRequestService $svc): int
    {
        $this->info('Expired '.$svc->expireDue().' delegation(s).');

        return self::SUCCESS;
    }
}
