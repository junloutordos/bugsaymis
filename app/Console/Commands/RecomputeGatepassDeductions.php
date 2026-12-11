<?php

namespace App\Console\Commands;

use App\Models\GatePass;
use App\Models\HR\DtrRecord;
use App\Models\User;
use App\Services\HR\DTRService;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Brings unlocked DTR days with a gate pass dated from the cut-over up to the current deduction rules.
 * Dry-run by default; locked days are only listed.
 */
class RecomputeGatepassDeductions extends Command
{
    protected $signature = 'gatepass:recompute-deductions {--apply : Persist the changes}';

    protected $description = 'Recompute DTR days affected by the gate pass deduction rules (dry-run by default)';

    public function handle(DTRService $dtr): int
    {
        $passes = GatePass::whereIn('status', GatePass::FINAL_STATUSES)
            ->where('actual_timeout', '<>', '')
            ->where('gatepass_date', '>=', GatePass::APPROVED_DEDUCTS_FROM)
            ->get(['badgeNumber', 'gatepass_date']);
        $users = User::whereIn('badge_id', $passes->pluck('badgeNumber')->map(fn ($b) => (string) $b)->unique())
            ->get(['id', 'name', 'badge_id'])->keyBy(fn ($u) => (string) $u->badge_id);

        $changed = $locked = [];
        $seen = [];
        $apply = (bool) $this->option('apply');

        foreach ($passes as $pass) {
            $user = $users->get((string) $pass->badgeNumber);
            if (! $user) {
                continue;
            }
            $date = Carbon::parse($pass->gatepass_date)->toDateString();
            if (isset($seen[$user->id.'|'.$date])) {
                continue;
            }
            $seen[$user->id.'|'.$date] = true;

            $record = DtrRecord::where('user_id', $user->id)->whereDate('work_date', $date)->first();
            if (! $record) {
                continue;
            }
            if ($record->is_locked) {
                $locked[] = [$user->id, $user->name, $date];
                continue;
            }

            DB::beginTransaction();
            $before = $record->only(['late_minutes', 'undertime_minutes', 'hours_worked']);
            $dtr->recompute($record);
            $after = $record->fresh()->only(['late_minutes', 'undertime_minutes', 'hours_worked']);
            $apply ? DB::commit() : DB::rollBack();

            if (array_map('floatval', $before) !== array_map('floatval', $after)) {
                $changed[] = [
                    $user->id, $user->name, $date,
                    (float) $before['late_minutes'].' → '.(float) $after['late_minutes'],
                    (float) $before['undertime_minutes'].' → '.(float) $after['undertime_minutes'],
                    (float) $before['hours_worked'].' → '.(float) $after['hours_worked'],
                ];
            }
        }

        $this->table(['User', 'Name', 'Date', 'Late', 'Undertime', 'Hours'], $changed);
        if ($locked) {
            $this->warn('Locked days, not touched:');
            $this->table(['User', 'Name', 'Date'], $locked);
        }
        $this->info(count($changed).' day(s) '.($apply ? 'updated.' : 'would change. Re-run with --apply to save.'));

        return self::SUCCESS;
    }
}
