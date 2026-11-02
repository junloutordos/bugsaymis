<?php

namespace App\Console\Commands;

use App\Models\EmployeeFunction;
use App\Services\FunctionWeightBalancer;
use Illuminate\Console\Command;

class AuditFunctionWeights extends Command
{
    protected $signature = 'functions:audit-weights {--apply : Rebalance the listed employees (default is a dry run that changes nothing)}';

    protected $description = 'List employees whose Core or Support function weights do not total 100%';

    public function handle(): int
    {
        $userIds = EmployeeFunction::query()->distinct()->pluck('user_id');
        $rows = [];

        foreach ($userIds as $userId) {
            foreach (['core', 'support'] as $type) {
                $pool = FunctionWeightBalancer::poolRows($userId, $type);
                if ($pool->isEmpty()) {
                    continue;
                }
                $total = round((float) $pool->sum('weight_percent'), 2);
                if (abs($total - 100) > 0.005) {
                    $rows[] = [$userId, $type, $pool->count(), $total, FunctionWeightBalancer::lockedTotal($pool)];
                }
            }
        }

        $this->table(['User', 'Pool', 'Functions', 'Total %', 'Fixed %'], $rows);
        $this->info(count($rows) . ' pool(s) not at 100%.');

        if ($this->option('apply')) {
            collect($rows)->pluck(0)->unique()->each(fn ($id) => FunctionWeightBalancer::rebalance($id));
            $this->info('Rebalanced. Pools whose fixed weights alone are under or over 100% stay as they are.');
        } else {
            $this->line('Dry run only. Re-run with --apply to rebalance.');
        }

        return self::SUCCESS;
    }
}
