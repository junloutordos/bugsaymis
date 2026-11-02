<?php

namespace App\Console\Commands;

use App\Services\Payroll\Workbench\PayrollLoanService;
use Illuminate\Console\Command;

class PayrollImportLoans extends Command
{
    protected $signature = 'payroll:import-loans {year : e.g. 2026} {month : 1-12} {--apply : Write the loans (dry-run otherwise)}';

    protected $description = 'Create employee loans from the loan columns of a month\'s uploaded payroll items (balances start unknown)';

    public function handle(PayrollLoanService $svc): int
    {
        $apply = (bool) $this->option('apply');
        $r = $svc->importFromPayrollItems((int) $this->argument('year'), (int) $this->argument('month'), $apply, null);

        $this->info(($apply ? 'APPLIED' : 'DRY RUN')." — would create {$r['would_create']}, created {$r['created']}, skipped {$r['skipped']} (already recorded)");
        foreach (array_slice($r['rows'], 0, 100) as $row) {
            $this->line(sprintf('  #%d %s  %s  ₱%s', $row['user_id'], $row['name'], $row['component'], number_format($row['amount'], 2)));
        }
        if (! $apply) {
            $this->comment('Re-run with --apply to write.');
        }

        return self::SUCCESS;
    }
}
