<?php

namespace App\Console\Commands;

use App\Models\Atlas\AtlasUsageHourly;
use App\Services\Atlas\Usage\UsageBuffer;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

class AtlasUsageRollup extends Command
{
    protected $signature = 'atlas:usage-rollup';

    protected $description = 'Roll completed hours of buffered WatchTower usage counters into atlas_usage_hourly and trim old rows';

    public function handle(UsageBuffer $buffer): int
    {
        $current = now()->format('Y-m-d-H');
        $rolled = 0;

        foreach ($buffer->hourKeys() as $hourKey) {
            if ($hourKey >= $current) {
                continue; // current (still filling) hour stays buffered
            }

            $fields = $buffer->drain($hourKey);
            if ($fields === []) {
                continue;
            }

            try {
                DB::transaction(fn () => $this->write($hourKey, $fields));
                $rolled++;
            } catch (Throwable $e) {
                foreach ($fields as $field => $value) { // nothing lost: put the counters back for the next run
                    $buffer->increment($hourKey, $field, $value);
                }
                $this->error("Rollup of {$hourKey} failed: ".$e->getMessage());
            }
        }

        AtlasUsageHourly::where('hour_bucket', '<', now()->subMonths(13))->delete();
        $this->info("{$rolled} hours rolled up");

        return self::SUCCESS;
    }

    /** @param array<string,int> $fields keyed "{module}|{uid}|{role}|{metric}" */
    private function write(string $hourKey, array $fields): void
    {
        $bucket = Carbon::createFromFormat('Y-m-d-H', $hourKey)->startOfHour();
        $metricColumn = ['req' => 'requests', 'err' => 'error_count', 'ms' => 'total_ms', 'dbms' => 'db_ms'];

        $groups = [];
        foreach ($fields as $field => $value) {
            [$module, $uid, $role, $metric] = array_pad(explode('|', $field, 4), 4, null);
            if (! isset($metricColumn[$metric])) {
                continue;
            }
            $groups["{$module}|{$uid}|{$role}"][$metricColumn[$metric]] = (int) $value;
        }

        foreach ($groups as $key => $metrics) {
            [$module, $uid, $role] = explode('|', $key, 3);
            $userId = (int) $uid > 0 ? (int) $uid : null;

            $query = AtlasUsageHourly::where('hour_bucket', $bucket)
                ->where('module_key', $module)
                ->where('role_name', $role);
            $userId === null ? $query->whereNull('user_id') : $query->where('user_id', $userId);

            $existing = $query->lockForUpdate()->first();
            if ($existing) {
                foreach ($metrics as $column => $value) {
                    $existing->{$column} += $value;
                }
                $existing->save();
            } else {
                AtlasUsageHourly::create(array_merge(
                    ['hour_bucket' => $bucket, 'module_key' => $module, 'user_id' => $userId, 'role_name' => $role],
                    $metrics,
                ));
            }
        }
    }
}
