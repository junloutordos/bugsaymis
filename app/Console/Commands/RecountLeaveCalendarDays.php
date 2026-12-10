<?php

namespace App\Console\Commands;

use App\Models\HR\LeaveApplication;
use App\Models\HR\LeaveType;
use App\Services\HR\LeaveDayCounter;
use Illuminate\Console\Command;

/**
 * Leave types that count calendar days (Maternity, Paternity) were stored with a Monday-to-Friday count. This lists
 * the applications whose days_applied differs from the calendar-day count and, with --apply, corrects days_applied.
 * It never touches days_deducted or leave credits, and it skips any type that deducts credits.
 */
class RecountLeaveCalendarDays extends Command
{
    protected $signature = 'leave:recount-calendar-days {--apply : Write the corrected counts (default is a dry run)}';

    protected $description = 'Recount days_applied of existing calendar-day leaves (Maternity, Paternity); dry run unless --apply';

    public function handle(LeaveDayCounter $counter): int
    {
        $apply = (bool) $this->option('apply');
        $types = LeaveType::where('counts_calendar_days', true)->where('is_deductible', false)->get();

        if ($types->isEmpty()) {
            $this->info('No non-deductible leave type counts calendar days.');

            return self::SUCCESS;
        }

        $rows = [];
        foreach ($types as $type) {
            LeaveApplication::where('leave_type_id', $type->id)->orderBy('id')->each(function (LeaveApplication $app) use ($counter, $type, $apply, &$rows) {
                $dates = $app->leaveDates();
                if ($dates === []) {
                    return;
                }
                $new = $counter->count($dates, $type);
                if (abs($new - (float) $app->days_applied) < 0.001) {
                    return;
                }
                $rows[] = [$app->id, $type->code, $app->status, (float) $app->days_applied, $new];
                if ($apply) {
                    $app->update(['days_applied' => $new]);
                }
            });
        }

        $rows ? $this->table(['id', 'type', 'status', 'was', 'now'], $rows) : $this->info('Nothing to recount.');
        $this->info(($apply ? 'Updated ' : 'Would update ').count($rows).' application(s).'.($apply ? '' : ' Run with --apply to write.'));

        return self::SUCCESS;
    }
}
