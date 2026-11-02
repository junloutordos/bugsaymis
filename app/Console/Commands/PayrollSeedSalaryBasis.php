<?php

namespace App\Console\Commands;

use App\Services\Payroll\Workbench\SalaryBasisService;
use Illuminate\Console\Command;

class PayrollSeedSalaryBasis extends Command
{
    protected $signature = 'payroll:seed-salary-basis {--apply : Write the rows (dry-run otherwise)}';

    protected $description = 'Seed Salary Basis for active Plantilla employees from their latest uploaded payroll salary';

    public function handle(SalaryBasisService $svc): int
    {
        $apply = (bool) $this->option('apply');
        $r = $svc->seedFromPayrollItems($apply);

        $this->info(($apply ? 'APPLIED' : 'DRY RUN')." — would create {$r['would_create']}, created {$r['created']}, skipped {$r['skipped']}");
        foreach (array_slice($r['rows'], 0, 100) as $row) {
            $this->line(sprintf('  #%d %s  ₱%s  from %s', $row['user_id'], $row['name'], number_format($row['monthly_rate'], 2), $row['effective_from']));
        }
        if (! $apply) {
            $this->comment('Re-run with --apply to write.');
        }

        return self::SUCCESS;
    }
}
