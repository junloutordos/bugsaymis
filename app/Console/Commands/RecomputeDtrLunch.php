<?php

namespace App\Console\Commands;

use App\Models\HR\DtrRecord;
use App\Services\HR\DTRService;
use Illuminate\Console\Command;

/**
 * Corrects unlocked DTR records whose late/undertime/hours were computed
 * against a malformed or missing lunch window. Only the lunch-caused
 * difference is applied (new - old, on top of whatever is stored), so gate-pass
 * deductions and other adjustments on the record are preserved.
 * Dry-run by default.
 */
class RecomputeDtrLunch extends Command
{
    protected $signature = 'dtr:recompute-lunch {--from= : Start date (Y-m-d)} {--to= : End date (Y-m-d)} {--apply : Persist the changes}';

    protected $description = 'Correct unlocked DTR records affected by a malformed/missing lunch window (dry-run by default)';

    public function handle(DTRService $dtr): int
    {
        $from  = $this->option('from') ?: now()->startOfMonth()->toDateString();
        $to    = $this->option('to') ?: now()->toDateString();
        $apply = (bool) $this->option('apply');

        $rows = [];
        $users = [];

        DtrRecord::where('is_locked', false)
            ->whereBetween('work_date', [$from, $to])
            ->with(['schedule', 'user:id,name'])
            ->orderBy('user_id')->orderBy('work_date')
            ->chunk(200, function ($records) use ($dtr, $apply, &$rows, &$users) {
                foreach ($records as $record) {
                    $impact = $dtr->lunchImpact($record);
                    if (! $impact) {
                        continue;
                    }

                    $users[$record->user_id] = true;
                    $rows[] = [
                        $record->user_id,
                        $record->user?->name,
                        $record->work_date->toDateString(),
                        implode(' → ', $impact['late']),
                        implode(' → ', $impact['undertime']),
                        implode(' → ', $impact['hours']),
                    ];

                    if (! $apply) {
                        continue;
                    }

                    $late = max(0, round((float) $record->late_minutes + $impact['late'][1] - $impact['late'][0], 2));
                    $ut   = max(0, round((float) $record->undertime_minutes + $impact['undertime'][1] - $impact['undertime'][0], 2));
                    $hrs  = max(0, round((float) $record->hours_worked + $impact['hours'][1] - $impact['hours'][0], 2));

                    $update = ['late_minutes' => $late, 'undertime_minutes' => $ut, 'hours_worked' => $hrs];

                    // A phantom late charge can have pushed a full day to half_day.
                    $threshold = $record->schedule?->late_threshold_minutes ?? 240;
                    if ($record->attendance_status === 'half_day' && $record->time_in_am && $record->time_out_pm
                        && $late < $threshold) {
                        $update['attendance_status'] = 'present';
                    }

                    $record->update($update);
                }
            });

        $this->table(['User', 'Name', 'Date', 'Late', 'Undertime', 'Hours'], $rows);
        $this->info(count($rows) . ' record(s) across ' . count($users) . ' employee(s) affected; '
            . ($apply ? 'APPLIED.' : 'dry-run, nothing saved.'));

        return self::SUCCESS;
    }
}
