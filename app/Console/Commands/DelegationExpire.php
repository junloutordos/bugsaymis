<?php

namespace App\Console\Commands;

use App\Services\Delegation\DelegationRequestService;
use Illuminate\Console\Command;

class DelegationExpire extends Command
{
    protected $signature = 'delegation:expire';

    protected $description = 'Expire approved delegations whose end date has passed and warn about those ending in 3 days';

    public function handle(DelegationRequestService $svc): int
    {
        $this->info('Expired '.$svc->expireDue().' delegation(s); warned about '.$svc->expiryWarnings().' ending in 3 days.');

        return self::SUCCESS;
    }
}
